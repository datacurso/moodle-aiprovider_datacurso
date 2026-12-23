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

namespace aiprovider_datacurso;

use aiprovider_datacurso\httpclient\fake_curl;
use aiprovider_datacurso\httpclient\fake_transport_client;
use aiprovider_datacurso\local\outbound_privacy;
use aiprovider_datacurso\local\remote_privacy;
use aiprovider_datacurso\local\remote_privacy_result;
use aiprovider_datacurso\privacy\provider;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/fixtures/site_licence_helper.php');
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/fake_transport_client.php');

/**
 * The privacy provider erases and exports the remote data of a user (AIP-PRIV-001-R1).
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\privacy\provider
 */
final class privacy_remote_test extends provider_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
        outbound_privacy::get_pseudonym_secret();
    }

    /**
     * Insert a request counter for a user.
     *
     * @param int $userid User id.
     */
    private function insert_counter(int $userid): void {
        global $DB;
        $DB->insert_record('aiprovider_datacurso_reqlimit', (object) [
            'userid' => $userid,
            'service' => 'local_socialcert',
            'windowstart' => 1700000000,
            'requests' => 1,
            'timemodified' => 1700000000,
        ]);
    }

    /**
     * Register a remote operation that records each erasure and the local rows left at that moment.
     *
     * @return remote_privacy The spy, whose public $erased lists [userid, local rows left].
     */
    private function register_spy(): remote_privacy {
        $spy = new class extends remote_privacy {
            /** @var array<int, array{int, int}> Erasures asked for, with the local rows left at that moment. */
            public array $erased = [];

            #[\Override]
            public function erase(int $userid): remote_privacy_result {
                global $DB;
                $this->erased[] = [$userid, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $userid])];
                return new remote_privacy_result(remote_privacy_result::OPERATION_ERASE);
            }
        };
        \core\di::set(remote_privacy::class, $spy);
        return $spy;
    }

    /**
     * Every delete path asks for the remote erasure of the user once the local rows are gone.
     */
    public function test_every_delete_path_erases_remotely_after_the_local_rows(): void {
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);
        $spy = $this->register_spy();

        $this->insert_counter((int) $user->id);
        provider::delete_data_for_user(new approved_contextlist($user, 'aiprovider_datacurso', [$usercontext->id]));
        $this->insert_counter((int) $user->id);
        provider::delete_data_for_users(new approved_userlist($usercontext, 'aiprovider_datacurso', [$user->id]));
        $this->insert_counter((int) $user->id);
        provider::delete_data_for_all_users_in_context($usercontext);

        $this->assertSame([[(int) $user->id, 0], [(int) $user->id, 0], [(int) $user->id, 0]], $spy->erased);
    }

    /**
     * A remote failure, even a thrown one, never stops the local deletion.
     */
    public function test_local_rows_are_deleted_when_the_remote_erasure_fails(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);
        $this->insert_counter((int) $user->id);

        $curl = new fake_curl();
        $curl->enqueue('{"detail":"down"}', 503);
        \core\di::set(remote_privacy::class, new remote_privacy(
            fn() => new fake_transport_client($curl, 'aiprovider_datacurso'),
            function () {
                throw new \RuntimeException('unreachable');
            }
        ));
        provider::delete_data_for_user(new approved_contextlist($user, 'aiprovider_datacurso', [$usercontext->id]));
        $this->resetDebugging();
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $user->id]));
        $this->assertNotEmpty($curl->calls);

        // Even an operation that throws does not reach the caller.
        $this->insert_counter((int) $user->id);
        \core\di::set(remote_privacy::class, new class extends remote_privacy {
            #[\Override]
            public function erase(int $userid): remote_privacy_result {
                throw new \RuntimeException('unexpected');
            }
        });
        provider::delete_data_for_all_users_in_context($usercontext);
        $this->assertDebuggingCalled('The remote erasure failed: RuntimeException');
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $user->id]));
    }

    /**
     * The export holds the remote result of every store, with the data of the stores that export it.
     */
    public function test_export_includes_the_remote_data_per_store(): void {
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);
        $request = ['thread_id' => 't1', 'request_type' => 'course', 'status' => 'completed'];
        $curl = new fake_curl();
        $curl->enqueue(json_encode(['status' => 'exported',
            'data' => ['requests' => [$request], 'token_usage' => [], 'threads' => []]]));
        $curl->enqueue('{"detail":"boom"}', 500);
        $servicescurl = new fake_curl();
        $session = ['session_id' => 's1', 'course_id' => '5', 'created_at' => 1790000000,
            'messages' => [['role' => 'user', 'content' => 'Hello']]];
        $servicescurl->enqueue(json_encode(['exported' => true, 'sessions' => [$session], 'omitted_sessions' => 0]));
        $servicescurl->enqueue(json_encode(['status' => 'exported', 'data' => ['ratelimit' => [['tokensused' => 5]]]]));
        \core\di::set(remote_privacy::class, new remote_privacy(
            fn() => new fake_transport_client($curl, 'aiprovider_datacurso'),
            fn() => new fake_transport_client($servicescurl)
        ));

        $this->export_all_data_for_user((int) $user->id, 'aiprovider_datacurso');
        $this->resetDebugging();

        $writer = writer::with_context($usercontext);
        $base = [
            get_string('privacy:metadata:aiprovider_datacurso', 'aiprovider_datacurso'),
            get_string('privacy:export:remote', 'aiprovider_datacurso'),
        ];
        $coursegen = $writer->get_data(array_merge($base, [remote_privacy::STORE_COURSE_SERVICE_COURSEGEN]));
        $this->assertSame(remote_privacy_result::STATUS_EXPORTED, $coursegen->status);
        $this->assertSame([$request], $coursegen->detail['requests']);
        $smartrules = $writer->get_data(array_merge($base, [remote_privacy::STORE_COURSE_SERVICE_SMARTRULES]));
        $this->assertSame(remote_privacy_result::STATUS_FAILED, $smartrules->status);
        $this->assertSame('httperror', $smartrules->error);
        $tokenmanager = $writer->get_data(array_merge($base, [remote_privacy::STORE_TOKEN_MANAGER]));
        $this->assertSame(remote_privacy_result::STATUS_EXPORTED, $tokenmanager->status);
        $this->assertSame(['ratelimit' => 1], $tokenmanager->detail['counts']);
        $this->assertSame([['tokensused' => 5]], $tokenmanager->detail['records']['ratelimit']);
        $chat = $writer->get_data(array_merge($base, [remote_privacy::STORE_AI_SERVICES_CHAT]));
        $this->assertSame(remote_privacy_result::STATUS_EXPORTED, $chat->status);
        $this->assertSame([$session], $chat->detail['records']);
        $shop = $writer->get_data(array_merge($base, [remote_privacy::STORE_SHOP]));
        $this->assertSame(remote_privacy_result::STATUS_UNSUPPORTED, $shop->status);
    }

    /**
     * The remote incomplete events among the captured ones.
     *
     * @param \phpunit_event_sink $sink Event sink.
     * @return \aiprovider_datacurso\event\remote_privacy_incomplete[]
     */
    private static function incomplete_events(\phpunit_event_sink $sink): array {
        return array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \aiprovider_datacurso\event\remote_privacy_incomplete
        ));
    }

    /**
     * Register the production operation on fake transports.
     *
     * @param fake_curl $coursecurl Transport of the course service.
     * @param fake_curl $servicescurl Transport of the AI services.
     */
    private static function register_fake_transports(fake_curl $coursecurl, fake_curl $servicescurl): void {
        \core\di::set(remote_privacy::class, new remote_privacy(
            fn() => new fake_transport_client($coursecurl, 'aiprovider_datacurso'),
            fn() => new fake_transport_client($servicescurl)
        ));
    }

    /**
     * An erasure that did not reach every store is logged for the administrator, without the pseudonym or any answer.
     */
    public function test_incomplete_remote_erasure_is_logged_for_the_administrator(): void {
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);
        $pseudonym = outbound_privacy::pseudonymise_userid($user->id);
        $coursecurl = new fake_curl();
        $coursecurl->enqueue('{"detail":"down"}', 503);
        $servicescurl = new fake_curl();
        $servicescurl->enqueue('{"deleted":true,"deleted_sessions":2,"deleted_messages":5}');
        $servicescurl->enqueue('{"deleted":true,"deleted_sessions":0,"deleted_messages":0}');
        $servicescurl->enqueue('{"status":"erased","stores":{"ratelimit":{"deleted":1}}}');
        $servicescurl->enqueue('{"status":"exported","data":{"ratelimit":[]}}');
        self::register_fake_transports($coursecurl, $servicescurl);
        $sink = $this->redirectEvents();

        provider::delete_data_for_user(new approved_contextlist($user, 'aiprovider_datacurso', [$usercontext->id]));
        $this->resetDebugging();
        $events = self::incomplete_events($sink);
        $sink->close();

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertSame((int) $user->id, (int) $event->relateduserid);
        $this->assertSame(\context_system::instance()->id, (int) $event->contextid);
        $this->assertSame('d', $event->crud);
        $this->assertSame(\core\event\base::LEVEL_OTHER, $event->edulevel);
        $this->assertSame(remote_privacy_result::OPERATION_ERASE, $event->other['operation']);
        $this->assertSame([
            remote_privacy::STORE_COURSE_SERVICE_COURSEGEN => [
                'status' => remote_privacy_result::STATUS_FAILED, 'error' => 'httperror', 'confirmation' => null],
            remote_privacy::STORE_COURSE_SERVICE_SMARTRULES => [
                'status' => remote_privacy_result::STATUS_SKIPPED, 'error' => remote_privacy::ERROR_SERVICE_DOWN,
                'confirmation' => null],
            remote_privacy::STORE_AI_SERVICES_CHAT => [
                'status' => remote_privacy_result::STATUS_ERASED, 'error' => null,
                'confirmation' => remote_privacy_result::CONFIRMATION_CONFIRMED],
            remote_privacy::STORE_TOKEN_MANAGER => [
                'status' => remote_privacy_result::STATUS_ERASED, 'error' => null,
                'confirmation' => remote_privacy_result::CONFIRMATION_CONFIRMED],
            remote_privacy::STORE_SHOP => [
                'status' => remote_privacy_result::STATUS_UNSUPPORTED, 'error' => null, 'confirmation' => null],
        ], $event->other['stores']);

        $logged = json_encode($event->get_data());
        $this->assertStringNotContainsString($pseudonym, $logged);
        $this->assertStringNotContainsString('test-key', $logged);
        $this->assertStringNotContainsString('deleted_messages', $logged);
        $this->assertStringContainsString((string) $user->id, $event->get_description());
        $this->assertNotEmpty($event::get_name());
    }

    /**
     * An erasure that reached and confirmed every supported store logs nothing, though the shop is unsupported.
     */
    public function test_complete_remote_erasure_is_not_logged(): void {
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);
        $coursecurl = new fake_curl();
        $empty = json_encode(['status' => 'exported', 'data' => ['requests' => [], 'token_usage' => [], 'threads' => []]]);
        foreach ([1, 2] as $unused) {
            $coursecurl->enqueue('{"status":"erased","requests":1,"threads":0,"erased_thread_ids":[]}');
            $coursecurl->enqueue($empty);
        }
        $servicescurl = new fake_curl();
        $servicescurl->enqueue('{"deleted":true,"deleted_sessions":0,"deleted_messages":0}');
        $servicescurl->enqueue('{"deleted":true,"deleted_sessions":0,"deleted_messages":0}');
        $servicescurl->enqueue('{"status":"erased","stores":{"ratelimit":{"deleted":1}}}');
        $servicescurl->enqueue('{"status":"exported","data":{"ratelimit":[]}}');
        self::register_fake_transports($coursecurl, $servicescurl);
        $sink = $this->redirectEvents();

        provider::delete_data_for_user(new approved_contextlist($user, 'aiprovider_datacurso', [$usercontext->id]));

        $this->assertSame([], self::incomplete_events($sink));
        $sink->close();
        $this->assertCount(4, $coursecurl->calls);
    }

    /**
     * Without a pseudonym secret nothing was ever sent, so nothing is incomplete.
     */
    public function test_erasure_without_secret_is_not_logged(): void {
        unset_config('pseudonym_secret', 'aiprovider_datacurso');
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);
        self::register_fake_transports(new fake_curl(), new fake_curl());
        $sink = $this->redirectEvents();

        provider::delete_data_for_user(new approved_contextlist($user, 'aiprovider_datacurso', [$usercontext->id]));

        $this->assertSame([], self::incomplete_events($sink));
        $sink->close();
    }

    /**
     * An export that could not read every supported store is logged too, with the export operation.
     */
    public function test_incomplete_remote_export_is_logged_for_the_administrator(): void {
        $user = $this->getDataGenerator()->create_user();
        $coursecurl = new fake_curl();
        $coursecurl->enqueue(json_encode(['status' => 'exported',
            'data' => ['requests' => [], 'token_usage' => [], 'threads' => []]]));
        $coursecurl->enqueue('{"detail":"license_not_allowed"}', 403);
        self::register_fake_transports($coursecurl, new fake_curl());
        $sink = $this->redirectEvents();

        $this->export_all_data_for_user((int) $user->id, 'aiprovider_datacurso');
        $this->resetDebugging();
        $events = self::incomplete_events($sink);
        $sink->close();

        $this->assertCount(1, $events);
        $this->assertSame(remote_privacy_result::OPERATION_EXPORT, $events[0]->other['operation']);
        $this->assertSame((int) $user->id, (int) $events[0]->relateduserid);
        $this->assertSame(
            ['status' => remote_privacy_result::STATUS_FAILED, 'error' => 'license_not_allowed', 'confirmation' => null],
            $events[0]->other['stores'][remote_privacy::STORE_COURSE_SERVICE_SMARTRULES]
        );
    }

    /**
     * The event refuses data beyond the per-store status, error code and confirmation.
     */
    public function test_incomplete_event_refuses_other_data(): void {
        $this->expectException(\coding_exception::class);
        \aiprovider_datacurso\event\remote_privacy_incomplete::create([
            'context' => \context_system::instance(),
            'relateduserid' => 2,
            'other' => [
                'operation' => remote_privacy_result::OPERATION_ERASE,
                'stores' => [remote_privacy::STORE_SHOP => ['status' => 'unsupported', 'error' => null,
                    'confirmation' => null, 'detail' => ['pseudonym' => 'abc']]],
            ],
        ]);
    }

    /**
     * The new export string exists in every language of the plugin.
     */
    public function test_remote_export_string_exists_in_every_language(): void {
        global $CFG;
        $files = glob($CFG->dirroot . '/ai/provider/datacurso/lang/*/aiprovider_datacurso.php');
        $this->assertCount(7, $files);
        foreach ($files as $file) {
            $string = [];
            include($file);
            $this->assertNotEmpty($string['privacy:export:remote'] ?? '', basename(dirname($file)));
            $this->assertNotEmpty($string['event_remote_privacy_incomplete'] ?? '', basename(dirname($file)));
        }
    }
}
