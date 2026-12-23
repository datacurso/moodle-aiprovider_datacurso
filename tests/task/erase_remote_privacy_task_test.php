<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace aiprovider_datacurso\task;

use aiprovider_datacurso\check\remote_privacy_pending;
use aiprovider_datacurso\event\remote_privacy_incomplete;
use aiprovider_datacurso\httpclient\fake_curl;
use aiprovider_datacurso\httpclient\fake_transport_client;
use aiprovider_datacurso\local\outbound_privacy;
use aiprovider_datacurso\local\remote_privacy;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/fake_transport_client.php');

/**
 * Tests for the retry of a remote erasure.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\task\erase_remote_privacy_task
 * @covers \aiprovider_datacurso\check\remote_privacy_pending
 * @covers \aiprovider_datacurso\local\remote_privacy_notice
 */
final class erase_remote_privacy_task_test extends \advanced_testcase {
    /** @var fake_curl Transport of the AI services. */
    private fake_curl $curl;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
        outbound_privacy::get_pseudonym_secret();
        $this->curl = new fake_curl();
        \core\di::set(remote_privacy::class, new remote_privacy(
            fn() => new fake_transport_client(new fake_curl(), 'aiprovider_datacurso'),
            fn() => new fake_transport_client($this->curl)
        ));
    }

    /**
     * A task for the token manager.
     *
     * @param int $attempts Attempts left, this run included.
     * @return erase_remote_privacy_task
     */
    private function make_task(int $attempts): erase_remote_privacy_task {
        $task = new erase_remote_privacy_task();
        $task->set_custom_data([
            'pseudonym' => str_repeat('a', 32),
            'userid' => 7,
            'stores' => [remote_privacy::STORE_TOKEN_MANAGER],
            'account_deleted' => true,
        ]);
        $task->set_attempts_available($attempts);
        return $task;
    }

    /**
     * Before the last attempt a failure throws, so Moodle retries later, and nothing final is logged.
     */
    public function test_a_failed_attempt_throws_to_be_retried(): void {
        $this->curl->enqueue('{"detail":"boom"}', 500);
        $sink = $this->redirectEvents();

        try {
            $this->make_task(erase_remote_privacy_task::ATTEMPTS)->execute();
            $this->fail('The task must fail to be retried.');
        } catch (\moodle_exception $e) {
            $this->assertSame('remoteprivacypending', $e->errorcode);
        }
        $this->resetDebugging();

        $events = array_filter($sink->get_events(), fn($event) => $event instanceof remote_privacy_incomplete);
        $sink->close();
        $this->assertSame([], $events);
    }

    /**
     * The last attempt ends the task and fires the event marked as final.
     */
    public function test_retry_stops_after_the_last_attempt_and_fires_the_final_event(): void {
        $this->curl->enqueue('{"detail":"boom"}', 500);
        $sink = $this->redirectEvents();

        $this->make_task(1)->execute();
        $this->resetDebugging();

        $events = array_values(array_filter($sink->get_events(), fn($event) => $event instanceof remote_privacy_incomplete));
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertSame(1, $events[0]->other['final']);
        $this->assertSame(erase_remote_privacy_task::ATTEMPTS, $events[0]->other['attempt']);
        $this->assertSame(7, (int) $events[0]->relateduserid);
        $this->assertStringNotContainsString(str_repeat('a', 32), json_encode($events[0]->get_data()));
    }

    /**
     * A successful attempt sends the deleted account and ends the task.
     */
    public function test_successful_retry_ends_the_task(): void {
        $this->curl->enqueue('{"status":"erased","stores":{"ratelimit":{"deleted":1}}}');
        $this->curl->enqueue('{"status":"exported","data":{"ratelimit":[]}}');
        $sink = $this->redirectEvents();

        $this->make_task(erase_remote_privacy_task::ATTEMPTS)->execute();

        $this->assertTrue(json_decode($this->curl->calls[0]['params'], true)['account_deleted']);
        $this->assertSame([], array_filter($sink->get_events(), fn($e) => $e instanceof remote_privacy_incomplete));
        $sink->close();
    }

    /**
     * Deleting a user queues the erasure of every store the provider can erase, with the deleted account.
     */
    public function test_deleting_a_user_queues_the_erasure_of_the_deleted_account(): void {
        $user = $this->getDataGenerator()->create_user();
        $pseudonym = outbound_privacy::pseudonymise_userid($user->id);

        delete_user($user);

        $tasks = array_values(\core\task\manager::get_adhoc_tasks(erase_remote_privacy_task::class));
        $this->assertCount(1, $tasks);
        $data = $tasks[0]->get_custom_data();
        $this->assertSame($pseudonym, $data->pseudonym);
        $this->assertSame([
            remote_privacy::STORE_COURSE_SERVICE_COURSEGEN,
            remote_privacy::STORE_COURSE_SERVICE_SMARTRULES,
            remote_privacy::STORE_AI_SERVICES_CHAT,
            remote_privacy::STORE_TOKEN_MANAGER,
        ], $data->stores);
        $this->assertTrue($data->account_deleted);
        $this->assertSame([], $this->curl->calls, 'Nothing is sent from inside the event observer.');
    }

    /**
     * Run by Moodle with its own backoff, a failing erasure is attempted 18 times over about seven days.
     */
    public function test_moodle_retries_a_failing_erasure_for_about_seven_days(): void {
        global $DB;
        $this->preventResetByRollback();
        $clock = $this->mock_clock_with_frozen();
        $started = $clock->time();
        // The instance of the site queued its registration: only the erasure runs here.
        $DB->delete_records('task_adhoc');
        erase_remote_privacy_task::queue(str_repeat('a', 32), 7, [remote_privacy::STORE_TOKEN_MANAGER], true);

        $runs = 0;
        $last = $started;
        while ($queued = \core\task\manager::get_adhoc_tasks(erase_remote_privacy_task::class)) {
            $clock->set_to(max($clock->time(), reset($queued)->get_next_run_time() + 1));
            $task = \core\task\manager::get_next_adhoc_task($clock->time());
            $runs++;
            $last = $clock->time();
            $this->curl->enqueue('{"detail":"boom"}', 500);
            $this->run_as_cron($task);
            $this->assertLessThan(40, $runs, 'The task never ends.');
        }
        $this->resetDebugging();

        $this->assertSame(18, erase_remote_privacy_task::ATTEMPTS);
        $this->assertSame(18, $runs);
        $this->assertGreaterThanOrEqual(7 * DAYSECS, $last - $started);
        $this->assertLessThan(8 * DAYSECS, $last - $started);
    }

    /**
     * Run a task and report its outcome to Moodle, as cron does.
     *
     * @param \core\task\adhoc_task $task Task taken from the queue.
     */
    private function run_as_cron(\core\task\adhoc_task $task): void {
        try {
            $task->execute();
        } catch (\moodle_exception $e) {
            \core\task\manager::adhoc_task_failed($task);
            return;
        }
        \core\task\manager::adhoc_task_complete($task);
    }

    /**
     * When the erasure is given up every site administrator is notified, without the pseudonym.
     */
    public function test_the_last_attempt_notifies_the_site_administrators(): void {
        $this->preventResetByRollback();
        message_update_providers('aiprovider_datacurso');
        $second = $this->getDataGenerator()->create_user();
        set_config('siteadmins', get_config('core', 'siteadmins') . ',' . $second->id);
        $this->curl->enqueue('{"detail":"boom"}', 500);
        $sink = $this->redirectMessages();

        $this->make_task(1)->execute();
        $this->resetDebugging();

        $messages = $sink->get_messages_by_component_and_type('aiprovider_datacurso', 'remoteprivacyfailed');
        $sink->close();
        $admins = array_map('intval', array_keys(get_admins()));
        $this->assertEqualsCanonicalizing($admins, array_map(fn($message) => (int) $message->useridto, $messages));
        $message = reset($messages);
        $this->assertSame(get_string('remoteprivacyfailed_subject', 'aiprovider_datacurso'), $message->subject);
        $this->assertStringContainsString('--userid=7', $message->fullmessage);
        $this->assertStringContainsString(remote_privacy::STORE_TOKEN_MANAGER, $message->fullmessage);
        $this->assertStringNotContainsString(str_repeat('a', 32), json_encode($message));
    }

    /**
     * Neither an attempt that will be retried nor a successful erasure notifies anybody.
     */
    public function test_retried_and_successful_attempts_notify_nobody(): void {
        $this->preventResetByRollback();
        message_update_providers('aiprovider_datacurso');
        $sink = $this->redirectMessages();

        $this->curl->enqueue('{"detail":"boom"}', 500);
        try {
            $this->make_task(2)->execute();
            $this->fail('The task must fail to be retried.');
        } catch (\moodle_exception $e) {
            $this->assertSame('remoteprivacypending', $e->errorcode);
        }
        $this->resetDebugging();
        remote_privacy::reset_circuit_breaker();
        $this->curl->enqueue('{"status":"erased","stores":{"ratelimit":{"deleted":1}}}');
        $this->curl->enqueue('{"status":"exported","data":{"ratelimit":[]}}');
        $this->make_task(1)->execute();

        $this->assertSame([], $sink->get_messages_by_component('aiprovider_datacurso'));
        $sink->close();
    }

    /**
     * The queued erasure of a deleted account asks the course service, the tutor chat and the token manager.
     */
    public function test_the_erasure_of_a_deleted_account_asks_every_service(): void {
        $course = new fake_curl();
        \core\di::set(remote_privacy::class, new remote_privacy(
            fn() => new fake_transport_client($course, 'aiprovider_datacurso'),
            fn() => new fake_transport_client($this->curl)
        ));
        foreach ([1, 2] as $unused) {
            $course->enqueue('{"status":"erased","requests":0,"threads":0,"erased_thread_ids":[]}');
            $course->enqueue('{"status":"exported","data":{"requests":[],"token_usage":[],"threads":[]}}');
            $this->curl->enqueue('{"deleted":true,"deleted_sessions":0,"deleted_messages":0}');
        }
        $this->curl->enqueue('{"status":"erased","stores":{"ratelimit":{"deleted":1}}}');
        $this->curl->enqueue('{"status":"exported","data":{"ratelimit":[]}}');
        delete_user($this->getDataGenerator()->create_user());

        $tasks = array_values(\core\task\manager::get_adhoc_tasks(erase_remote_privacy_task::class));
        $tasks[0]->set_attempts_available(erase_remote_privacy_task::ATTEMPTS);
        $tasks[0]->execute();

        $this->assertSame([
            'https://example.invalid/privacy/erase', 'https://example.invalid/privacy/export',
            'https://example.invalid/privacy/erase', 'https://example.invalid/privacy/export',
        ], array_column($course->calls, 'url'));
        $this->assertSame([
            'https://example.invalid/chat/sessions/purge', 'https://example.invalid/chat/sessions/purge',
            'https://example.invalid/privacy/erase', 'https://example.invalid/privacy/export',
        ], array_column($this->curl->calls, 'url'));
    }

    /**
     * The same erasure is sent again while the course service still holds files, until it reports none left.
     */
    public function test_files_left_on_disk_are_retried_until_none_is_left(): void {
        $course = new fake_curl();
        \core\di::set(remote_privacy::class, new remote_privacy(
            fn() => new fake_transport_client($course, 'aiprovider_datacurso'),
            fn() => new fake_transport_client($this->curl)
        ));
        $task = $this->make_task(erase_remote_privacy_task::ATTEMPTS);
        $data = $task->get_custom_data();
        $data->stores = [remote_privacy::STORE_COURSE_SERVICE_COURSEGEN];
        $task->set_custom_data($data);
        $empty = '{"status":"exported","data":{"requests":[],"token_usage":[],"threads":[]}}';
        $course->enqueue('{"status":"erased","requests":0,"threads":0,"erased_thread_ids":[],"files_failed":2}');
        $course->enqueue($empty);

        try {
            $task->execute();
            $this->fail('Files are left on disk: the task must be retried.');
        } catch (\moodle_exception $e) {
            $this->assertSame('remoteprivacypending', $e->errorcode);
        }
        $this->assertSame([remote_privacy::STORE_COURSE_SERVICE_COURSEGEN], $task->get_custom_data()->stores);

        $course->enqueue('{"status":"erased","requests":0,"threads":0,"erased_thread_ids":[],"files_failed":0}');
        $course->enqueue($empty);
        $task->execute();

        $this->assertSame($course->calls[0]['params'], $course->calls[2]['params'], 'The same erasure is sent again.');
    }

    /**
     * A task for the chat sessions and the token manager, with what the sinks of the notices need.
     *
     * @param int $attempts Attempts left, the next run included.
     * @return erase_remote_privacy_task
     */
    private function make_two_store_task(int $attempts): erase_remote_privacy_task {
        $this->preventResetByRollback();
        message_update_providers('aiprovider_datacurso');
        $task = $this->make_task($attempts);
        $data = $task->get_custom_data();
        $data->stores = [remote_privacy::STORE_AI_SERVICES_CHAT, remote_privacy::STORE_TOKEN_MANAGER];
        $task->set_custom_data($data);
        return $task;
    }

    /**
     * Queue a chat purge that the confirming purge contradicts, then a token manager that fails.
     */
    private function queue_unconfirmed_chat_and_failed_token_manager(): void {
        $this->curl->enqueue('{"deleted":true,"deleted_sessions":1,"deleted_messages":2}');
        $this->curl->enqueue('{"deleted":true,"deleted_sessions":1,"deleted_messages":1}');
        $this->curl->enqueue('{"detail":"boom"}', 500);
    }

    /**
     * Run an attempt that has to be retried.
     *
     * @param erase_remote_privacy_task $task Task.
     * @param int $left Attempts left after it.
     */
    private function run_retried_attempt(erase_remote_privacy_task $task, int $left): void {
        try {
            $task->execute();
            $this->fail('The task must fail to be retried.');
        } catch (\moodle_exception $e) {
            $this->assertSame('remoteprivacypending', $e->errorcode);
        }
        $this->resetDebugging();
        $task->set_attempts_available($left);
    }

    /**
     * The text of the notice for user 7.
     *
     * @param string $notdeleted Stores not erased.
     * @param string $unconfirmed Stores erased without confirmation.
     * @return string
     */
    private static function notice_body(string $notdeleted, string $unconfirmed): string {
        $data = (object) ['userid' => 7, 'notdeleted' => $notdeleted, 'unconfirmed' => $unconfirmed];
        return get_string('remoteprivacyfailed_body', 'aiprovider_datacurso', $data);
    }

    /**
     * A store erased without confirmation is still reported when the other store succeeds on a later attempt.
     */
    public function test_an_unconfirmed_store_is_reported_after_the_failed_one_succeeds(): void {
        $task = $this->make_two_store_task(erase_remote_privacy_task::ATTEMPTS);
        $events = $this->redirectEvents();
        $messages = $this->redirectMessages();
        $this->queue_unconfirmed_chat_and_failed_token_manager();
        $this->run_retried_attempt($task, erase_remote_privacy_task::ATTEMPTS - 1);

        $this->curl->enqueue('{"status":"erased","stores":{"ratelimit":{"deleted":1}}}');
        $this->curl->enqueue('{"status":"exported","data":{"ratelimit":[]}}');
        $task->execute();

        $final = array_values(array_filter($events->get_events(), fn($e) => $e instanceof remote_privacy_incomplete));
        $this->assertCount(1, $final);
        $this->assertSame(1, $final[0]->other['final']);
        $this->assertSame('unconfirmed', $final[0]->other['stores'][remote_privacy::STORE_AI_SERVICES_CHAT]['confirmation']);
        $this->assertSame(
            self::notice_body(get_string('none'), remote_privacy::STORE_AI_SERVICES_CHAT),
            $messages->get_messages()[0]->fullmessage
        );
    }

    /**
     * When the failed store is given up, the notice tells it apart from the unconfirmed one.
     */
    public function test_the_notice_tells_not_erased_from_not_confirmed(): void {
        $task = $this->make_two_store_task(2);
        $messages = $this->redirectMessages();
        $this->queue_unconfirmed_chat_and_failed_token_manager();
        $this->run_retried_attempt($task, 1);

        $this->curl->enqueue('{"detail":"boom"}', 500);
        $task->execute();
        $this->resetDebugging();

        $this->assertSame(
            self::notice_body(remote_privacy::STORE_TOKEN_MANAGER, remote_privacy::STORE_AI_SERVICES_CHAT),
            $messages->get_messages()[0]->fullmessage
        );
    }

    /**
     * A store a later attempt confirms is no longer reported.
     */
    public function test_a_store_confirmed_by_a_later_attempt_is_not_reported(): void {
        $task = $this->make_two_store_task(erase_remote_privacy_task::ATTEMPTS);
        $data = $task->get_custom_data();
        $data->stores = [remote_privacy::STORE_TOKEN_MANAGER, remote_privacy::STORE_SHOP];
        $task->set_custom_data($data);
        $events = $this->redirectEvents();
        $messages = $this->redirectMessages();
        // The token manager keeps a record, so it is unconfirmed, and the shop fails: both are asked again.
        $this->curl->enqueue('{"status":"erased","stores":{"ratelimit":{"deleted":1},"shop":{"status":"failed"}}}');
        $this->curl->enqueue('{"status":"exported","data":{"ratelimit":[{"retained":false}]}}');
        $this->run_retried_attempt($task, erase_remote_privacy_task::ATTEMPTS - 1);

        $this->curl->enqueue('{"status":"erased","stores":{"ratelimit":{"deleted":1},"shop":{"status":"ok","anonymised":1}}}');
        $this->curl->enqueue('{"status":"exported","data":{"ratelimit":[],"shop":[]}}');
        $task->execute();

        $this->assertSame([], array_filter($events->get_events(), fn($e) => $e instanceof remote_privacy_incomplete));
        $this->assertSame([], $messages->get_messages());
    }

    /**
     * The erasure asked by the data request carries its unconfirmed stores into the retry task.
     */
    public function test_the_queued_retry_remembers_what_the_first_erasure_left_unconfirmed(): void {
        outbound_privacy::get_pseudonym_secret();
        $course = new fake_curl();
        $operation = new remote_privacy(
            fn() => new fake_transport_client($course, 'aiprovider_datacurso'),
            fn() => new fake_transport_client($this->curl)
        );
        foreach ([1, 2] as $unused) {
            $course->enqueue('{"status":"erased","requests":0,"threads":0,"erased_thread_ids":[]}');
            $course->enqueue('{"status":"exported","data":{"requests":[],"token_usage":[],"threads":[]}}');
        }
        $this->queue_unconfirmed_chat_and_failed_token_manager();

        $operation->erase(7);
        $this->resetDebugging();

        $tasks = array_values(\core\task\manager::get_adhoc_tasks(erase_remote_privacy_task::class));
        $this->assertSame(
            [remote_privacy::STORE_AI_SERVICES_CHAT => 'erased'],
            (array) $tasks[0]->get_custom_data()->unconfirmed
        );
    }

    /**
     * The status check counts the pending erasures.
     */
    public function test_the_status_check_counts_the_pending_erasures(): void {
        global $CFG;
        require_once($CFG->dirroot . '/ai/provider/datacurso/lib.php');
        $checks = aiprovider_datacurso_status_checks();
        $this->assertInstanceOf(remote_privacy_pending::class, $checks[0]);
        $this->assertSame(\core\check\result::OK, $checks[0]->get_result()->get_status());

        erase_remote_privacy_task::queue(str_repeat('a', 32), 7, [remote_privacy::STORE_TOKEN_MANAGER], false);

        $result = $checks[0]->get_result();
        $this->assertSame(\core\check\result::WARNING, $result->get_status());
        $this->assertStringContainsString('1', $result->get_summary());
    }
}
