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
 */
final class erase_remote_privacy_task_test extends \advanced_testcase {
    /** @var fake_curl Transport of the AI services. */
    private fake_curl $curl;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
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
     * Deleting a user queues the erasure of the token manager with the deleted account.
     */
    public function test_deleting_a_user_queues_the_erasure_of_the_deleted_account(): void {
        $user = $this->getDataGenerator()->create_user();
        $pseudonym = outbound_privacy::pseudonymise_userid($user->id);

        delete_user($user);

        $tasks = array_values(\core\task\manager::get_adhoc_tasks(erase_remote_privacy_task::class));
        $this->assertCount(1, $tasks);
        $data = $tasks[0]->get_custom_data();
        $this->assertSame($pseudonym, $data->pseudonym);
        $this->assertSame([remote_privacy::STORE_TOKEN_MANAGER], $data->stores);
        $this->assertTrue($data->account_deleted);
        $this->assertSame([], $this->curl->calls, 'Nothing is sent from inside the event observer.');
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
