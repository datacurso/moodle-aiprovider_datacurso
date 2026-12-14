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

namespace aiprovider_datacurso\local;

use aiprovider_datacurso\httpclient\fake_curl;
use aiprovider_datacurso\httpclient\fake_transport_client;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/fake_transport_client.php');

/**
 * Tests for the remote privacy operation of the Datacurso stores (AIP-PRIV-001-R1).
 *
 * No request leaves the test: every store is reached through a fake cURL transport.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\remote_privacy
 * @covers \aiprovider_datacurso\local\remote_privacy_result
 */
final class remote_privacy_test extends \advanced_testcase {
    /** @var fake_curl Transport of the course service. */
    private fake_curl $coursecurl;

    /** @var fake_curl Transport of the AI services. */
    private fake_curl $servicescurl;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
        outbound_privacy::get_pseudonym_secret();
        $this->coursecurl = new fake_curl();
        $this->servicescurl = new fake_curl();
    }

    /**
     * The operation, with both clients going through the fake transports.
     *
     * @return remote_privacy
     */
    private function make_operation(): remote_privacy {
        return new remote_privacy(
            fn() => new fake_transport_client($this->coursecurl, 'aiprovider_datacurso'),
            fn() => new fake_transport_client($this->servicescurl)
        );
    }

    /**
     * JSON answer of the course service erase route.
     *
     * @param int $requests Requests erased.
     * @param string[] $threadids Threads erased.
     * @return string
     */
    private static function erased(int $requests, array $threadids): string {
        return json_encode([
            'status' => 'erased',
            'requests' => $requests,
            'threads' => count($threadids),
            'erased_thread_ids' => $threadids,
        ]);
    }

    /**
     * JSON answer of the course service export route.
     *
     * @param array $requests Requests kept.
     * @return string
     */
    private static function exported(array $requests = []): string {
        return json_encode([
            'status' => 'exported',
            'data' => ['requests' => $requests, 'token_usage' => [], 'threads' => []],
        ]);
    }

    /**
     * JSON answer of the chat purge route.
     *
     * @param int $sessions Sessions deleted.
     * @param int $messages Messages deleted.
     * @return string
     */
    private static function purged(int $sessions, int $messages): string {
        return json_encode([
            'deleted' => true,
            'site_id' => 'site',
            'userid' => 'x',
            'course_id' => null,
            'all_users' => false,
            'deleted_sessions' => $sessions,
            'deleted_messages' => $messages,
        ]);
    }

    /**
     * Queue a fully successful erasure of every supported store.
     */
    private function queue_successful_erasure(): void {
        // Course generator: erase, then the confirming export.
        $this->coursecurl->enqueue(self::erased(2, ['t1', 't2']));
        $this->coursecurl->enqueue(self::exported());
        // Smart Rules AI: nothing there.
        $this->coursecurl->enqueue(self::erased(0, []));
        $this->coursecurl->enqueue(self::exported());
        // Chat sessions: purge, then the confirming purge.
        $this->servicescurl->enqueue(self::purged(3, 12));
        $this->servicescurl->enqueue(self::purged(0, 0));
    }

    /**
     * Erasing asks each course service plugin and the chat sessions by pseudonym, and confirms each erasure.
     */
    public function test_erase_reaches_every_supported_store_and_confirms_it(): void {
        $user = $this->getDataGenerator()->create_user();
        $pseudonym = outbound_privacy::pseudonymise_userid($user->id);
        $this->queue_successful_erasure();

        $result = $this->make_operation()->erase((int) $user->id);

        $this->assertSame(remote_privacy_result::OPERATION_ERASE, $result->get_operation());
        $coursegen = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(remote_privacy_result::STATUS_ERASED, $coursegen['status']);
        $this->assertSame(['requests' => 2, 'threads' => 2, 'threadids' => ['t1', 't2']], $coursegen['detail']);
        $this->assertSame(remote_privacy_result::CONFIRMATION_CONFIRMED, $coursegen['confirmation']);
        $this->assertNull($coursegen['error']);

        $smartrules = $result->get(remote_privacy::STORE_COURSE_SERVICE_SMARTRULES);
        $this->assertSame(remote_privacy_result::STATUS_NOTHING, $smartrules['status']);
        $this->assertSame(remote_privacy_result::CONFIRMATION_CONFIRMED, $smartrules['confirmation']);

        $chat = $result->get(remote_privacy::STORE_AI_SERVICES_CHAT);
        $this->assertSame(remote_privacy_result::STATUS_ERASED, $chat['status']);
        $this->assertSame(['sessions' => 3, 'messages' => 12], $chat['detail']);
        $this->assertSame(remote_privacy_result::CONFIRMATION_CONFIRMED, $chat['confirmation']);
        $this->assertFalse($result->has_failures());

        // The wire: the course routes by plugin and user scope, the chat purge by user, always the pseudonym.
        $this->assertCount(4, $this->coursecurl->calls);
        $sent = array_map(fn($call) => [$call['url'], json_decode($call['params'], true)], $this->coursecurl->calls);
        $this->assertSame('https://example.invalid/privacy/erase', $sent[0][0]);
        $this->assertSame('https://example.invalid/privacy/export', $sent[1][0]);
        $this->assertSame('https://example.invalid/privacy/erase', $sent[2][0]);
        $this->assertSame('https://example.invalid/privacy/export', $sent[3][0]);
        $this->assertSame(
            ['local_coursegen', 'local_coursegen', 'local_coursedynamicrules', 'local_coursedynamicrules'],
            array_map(fn($item) => $item[1]['service_id'], $sent)
        );
        foreach ($sent as [$url, $body]) {
            $this->assertSame('user', $body['scope']);
            $this->assertSame($pseudonym, $body['userid']);
            $this->assertSame(get_config('aiprovider_datacurso', 'site_uuid'), $body['site_id']);
        }
        $this->assertCount(2, $this->servicescurl->calls);
        foreach ($this->servicescurl->calls as $call) {
            $this->assertSame('https://example.invalid/chat/sessions/purge', $call['url']);
            $body = json_decode($call['params'], true);
            $this->assertSame($pseudonym, $body['userid']);
            $this->assertFalse($body['all_users']);
            $this->assertArrayNotHasKey('course_id', $body);
        }
    }

    /**
     * Data still exported after an erasure, or a chat purge that still finds sessions, leaves the erasure unconfirmed.
     */
    public function test_erase_is_unconfirmed_when_the_follow_up_still_finds_data(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->coursecurl->enqueue(self::erased(1, ['t1']));
        $this->coursecurl->enqueue(self::exported([['thread_id' => 't9', 'request_type' => 'course', 'status' => 'done']]));
        $this->coursecurl->enqueue(self::erased(0, []));
        $this->coursecurl->enqueue('{"detail":"boom"}', 500);
        $this->servicescurl->enqueue(self::purged(1, 2));
        $this->servicescurl->enqueue(self::purged(1, 1));

        $result = $this->make_operation()->erase((int) $user->id);
        // The client reports the HTTP error to developers.
        $this->resetDebugging();

        $coursegen = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(remote_privacy_result::STATUS_ERASED, $coursegen['status']);
        $this->assertSame(remote_privacy_result::CONFIRMATION_UNCONFIRMED, $coursegen['confirmation']);

        $smartrules = $result->get(remote_privacy::STORE_COURSE_SERVICE_SMARTRULES);
        $this->assertSame(remote_privacy_result::CONFIRMATION_UNCONFIRMED, $smartrules['confirmation']);
        $this->assertSame('httperror', $smartrules['detail']['confirmationerror']);

        $chat = $result->get(remote_privacy::STORE_AI_SERVICES_CHAT);
        $this->assertSame(remote_privacy_result::CONFIRMATION_UNCONFIRMED, $chat['confirmation']);
        $this->assertTrue($result->has_failures());
    }

    /**
     * HTTP errors, transport errors, unexpected answers and a client that cannot be built become failed results.
     */
    public function test_failures_become_failed_results_without_exception(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->coursecurl->enqueue('{"detail":"tokens_not_sufficient"}', 403);
        $this->coursecurl->enqueue('{"status":"something else"}');
        $this->servicescurl->enqueue('', 0, 'Could not resolve host', 6);

        $result = $this->make_operation()->erase((int) $user->id);
        // The client reports each failure to developers.
        $this->resetDebugging();

        $coursegen = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(remote_privacy_result::STATUS_FAILED, $coursegen['status']);
        $this->assertSame('notenoughtokens', $coursegen['error']);
        $this->assertNull($coursegen['confirmation']);
        $smartrules = $result->get(remote_privacy::STORE_COURSE_SERVICE_SMARTRULES);
        $this->assertSame(remote_privacy_result::STATUS_FAILED, $smartrules['status']);
        $this->assertSame('unexpectedresponse', $smartrules['error']);
        $chat = $result->get(remote_privacy::STORE_AI_SERVICES_CHAT);
        $this->assertSame(remote_privacy_result::STATUS_FAILED, $chat['status']);
        $this->assertSame('emptyresponse', $chat['error']);
        $this->assertTrue($result->has_failures());

        // A client that cannot be built (for example the region of the license is unknown) fails the same way.
        $broken = new remote_privacy(
            function () {
                throw new \moodle_exception('regionunknown', 'aiprovider_datacurso');
            },
            function () {
                throw new \RuntimeException('no client');
            }
        );
        $result = $broken->export((int) $user->id);
        $this->assertSame(
            remote_privacy_result::STATUS_FAILED,
            $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN)['status']
        );
        $this->assertSame('regionunknown', $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN)['error']);
    }

    /**
     * The token manager and the shop have no privacy endpoint: they are reported unsupported, with the support route.
     */
    public function test_token_manager_and_shop_are_unsupported(): void {
        $user = $this->getDataGenerator()->create_user();
        $pseudonym = outbound_privacy::pseudonymise_userid($user->id);
        $this->queue_successful_erasure();

        $result = $this->make_operation()->erase((int) $user->id);

        foreach ([remote_privacy::STORE_TOKEN_MANAGER, remote_privacy::STORE_SHOP] as $store) {
            $item = $result->get($store);
            $this->assertSame(remote_privacy_result::STATUS_UNSUPPORTED, $item['status'], $store);
            $this->assertSame(['requestvia' => 'datacurso_support', 'pseudonym' => $pseudonym], $item['detail']);
        }
        // Unsupported stores are known gaps, not failures of the operation.
        $this->assertFalse($result->has_failures());
    }

    /**
     * Exporting returns the course service data per plugin; the chat sessions have no export route.
     */
    public function test_export_returns_the_course_service_data(): void {
        $user = $this->getDataGenerator()->create_user();
        $request = ['thread_id' => 't1', 'request_type' => 'course', 'status' => 'completed'];
        $this->coursecurl->enqueue(self::exported([$request]));
        $this->coursecurl->enqueue(self::exported());

        $result = $this->make_operation()->export((int) $user->id);

        $this->assertSame(remote_privacy_result::OPERATION_EXPORT, $result->get_operation());
        $coursegen = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(remote_privacy_result::STATUS_EXPORTED, $coursegen['status']);
        $this->assertSame([$request], $coursegen['detail']['requests']);
        $this->assertSame(
            remote_privacy_result::STATUS_NOTHING,
            $result->get(remote_privacy::STORE_COURSE_SERVICE_SMARTRULES)['status']
        );
        $chat = $result->get(remote_privacy::STORE_AI_SERVICES_CHAT);
        $this->assertSame(remote_privacy_result::STATUS_UNSUPPORTED, $chat['status']);
        $this->assertSame([], $this->servicescurl->calls, 'Exporting never purges the chat sessions.');
        $this->assertSame('https://example.invalid/privacy/export', $this->coursecurl->calls[0]['url']);
    }

    /**
     * Without a pseudonym secret nothing was ever sent: nothing is called and the secret is not created.
     */
    public function test_without_a_secret_nothing_is_called_and_no_secret_is_created(): void {
        unset_config('pseudonym_secret', 'aiprovider_datacurso');
        $user = $this->getDataGenerator()->create_user();

        foreach (['erase', 'export'] as $operation) {
            $result = $this->make_operation()->{$operation}((int) $user->id);
            foreach (remote_privacy::STORES as $store) {
                $this->assertSame(remote_privacy_result::STATUS_NOTHING, $result->get($store)['status'], $store);
            }
            $this->assertFalse($result->has_failures());
        }
        $this->assertSame([], $this->coursecurl->calls);
        $this->assertSame([], $this->servicescurl->calls);
        $this->assertEmpty(get_config('aiprovider_datacurso', 'pseudonym_secret'));
    }

    /**
     * With the provider disabled or without a license key the supported stores are skipped and nothing is sent.
     */
    public function test_disabled_provider_or_missing_license_skips_the_stores(): void {
        $user = $this->getDataGenerator()->create_user();

        \core\plugininfo\aiprovider::enable_plugin('datacurso', 0);
        $result = $this->make_operation()->erase((int) $user->id);
        foreach (remote_privacy::SUPPORTED_STORES as $store) {
            $this->assertSame(remote_privacy_result::STATUS_SKIPPED, $result->get($store)['status'], $store);
            $this->assertSame('providerdisabled', $result->get($store)['error']);
        }
        $this->assertSame(
            remote_privacy_result::STATUS_UNSUPPORTED,
            $result->get(remote_privacy::STORE_SHOP)['status']
        );
        $this->assertTrue($result->has_failures());

        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', '', 'aiprovider_datacurso');
        $result = $this->make_operation()->export((int) $user->id);
        foreach (remote_privacy::SUPPORTED_STORES as $store) {
            $this->assertSame(remote_privacy_result::STATUS_SKIPPED, $result->get($store)['status'], $store);
            $this->assertSame('invalidlicensekey', $result->get($store)['error']);
        }

        $this->assertSame([], $this->coursecurl->calls);
        $this->assertSame([], $this->servicescurl->calls);
    }

    /**
     * Every remote call is logged, and the log holds neither the license key, the pseudonym nor any answer.
     */
    public function test_every_call_is_audited_without_secrets(): void {
        $user = $this->getDataGenerator()->create_user();
        $pseudonym = outbound_privacy::pseudonymise_userid($user->id);
        $this->queue_successful_erasure();
        $sink = $this->redirectEvents();

        $this->make_operation()->erase((int) $user->id);

        $events = array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \aiprovider_datacurso\event\external_request_completed
        ));
        $sink->close();
        $this->assertCount(6, $events);
        $endpoints = array_map(fn($event) => $event->other['endpoint'], $events);
        $this->assertSame(['/privacy/erase', '/privacy/export', '/privacy/erase', '/privacy/export',
            '/chat/sessions/purge', '/chat/sessions/purge'], $endpoints);
        foreach ($events as $event) {
            $this->assertSame('success', $event->other['result']);
            $logged = json_encode($event->get_data());
            $this->assertStringNotContainsString('test-key', $logged);
            $this->assertStringNotContainsString($pseudonym, $logged);
            $this->assertStringNotContainsString('deleted_sessions', $logged);
            $this->assertStringNotContainsString('erased_thread_ids', $logged);
            $this->assertStringNotContainsString(get_config('aiprovider_datacurso', 'pseudonym_secret'), $logged);
        }
    }

    /**
     * The result can be turned into plain data for a caller's own export or log.
     */
    public function test_result_to_array_lists_every_store(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->queue_successful_erasure();

        $data = $this->make_operation()->erase((int) $user->id)->to_array();

        $this->assertSame('erase', $data['operation']);
        $this->assertSame(remote_privacy::STORES, array_keys($data['stores']));
        foreach ($data['stores'] as $item) {
            $this->assertSame(['status', 'detail', 'error', 'confirmation'], array_keys($item));
        }
    }

    /**
     * The production operation can be resolved from the dependency container, as other plugins do.
     */
    public function test_operation_is_available_from_the_container(): void {
        $this->assertInstanceOf(remote_privacy::class, \core\di::get(remote_privacy::class));
    }

    /**
     * A transport failure of the course service stops every later call to it in the same process, for every user.
     */
    public function test_transport_failure_stops_later_calls_to_that_service(): void {
        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();
        // The course service does not answer (timeout or refused connection); the AI services do.
        $this->coursecurl->enqueue('', 0, 'Operation timed out', 28);
        $this->servicescurl->enqueue(self::purged(0, 0));
        $this->servicescurl->enqueue(self::purged(0, 0));
        $this->servicescurl->enqueue(self::purged(0, 0));
        $this->servicescurl->enqueue(self::purged(0, 0));

        $result = $this->make_operation()->erase((int) $first->id);
        $this->resetDebugging();

        $coursegen = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(remote_privacy_result::STATUS_FAILED, $coursegen['status']);
        $this->assertSame('emptyresponse', $coursegen['error']);
        $smartrules = $result->get(remote_privacy::STORE_COURSE_SERVICE_SMARTRULES);
        $this->assertSame(remote_privacy_result::STATUS_SKIPPED, $smartrules['status']);
        $this->assertSame(remote_privacy::ERROR_SERVICE_DOWN, $smartrules['error']);
        $this->assertSame(
            remote_privacy_result::STATUS_NOTHING,
            $result->get(remote_privacy::STORE_AI_SERVICES_CHAT)['status'],
            'The AI services are another service: their breaker stays closed.'
        );
        $this->assertCount(1, $this->coursecurl->calls);
        $this->assertTrue($result->has_failures());

        // The next user of the same bulk run, through a new instance: the course service is not called again.
        $result = $this->make_operation()->erase((int) $second->id);
        foreach ([remote_privacy::STORE_COURSE_SERVICE_COURSEGEN, remote_privacy::STORE_COURSE_SERVICE_SMARTRULES] as $store) {
            $this->assertSame(remote_privacy_result::STATUS_SKIPPED, $result->get($store)['status'], $store);
            $this->assertSame(remote_privacy::ERROR_SERVICE_DOWN, $result->get($store)['error'], $store);
        }
        $this->assertCount(1, $this->coursecurl->calls);
        $this->assertCount(4, $this->servicescurl->calls);

        // The export is held back the same way.
        $result = $this->make_operation()->export((int) $second->id);
        $this->assertSame(
            remote_privacy::ERROR_SERVICE_DOWN,
            $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN)['error']
        );
        $this->assertCount(1, $this->coursecurl->calls);
    }

    /**
     * A server error (5xx) of the AI services stops later calls to them; resetting the breaker sends them again.
     */
    public function test_server_error_stops_later_calls_until_the_breaker_is_reset(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->queue_successful_erasure();
        // Replace the chat answers with a gateway timeout.
        $this->servicescurl->queue = [];
        $this->servicescurl->enqueue('{"detail":"gateway timeout"}', 504);

        $result = $this->make_operation()->erase((int) $user->id);
        $this->resetDebugging();
        $chat = $result->get(remote_privacy::STORE_AI_SERVICES_CHAT);
        $this->assertSame(remote_privacy_result::STATUS_FAILED, $chat['status']);
        $this->assertSame('httperror', $chat['error']);

        $this->queue_successful_erasure();
        $result = $this->make_operation()->erase((int) $user->id);
        $chat = $result->get(remote_privacy::STORE_AI_SERVICES_CHAT);
        $this->assertSame(remote_privacy_result::STATUS_SKIPPED, $chat['status']);
        $this->assertSame(remote_privacy::ERROR_SERVICE_DOWN, $chat['error']);
        $this->assertCount(1, $this->servicescurl->calls);
        $this->assertCount(8, $this->coursecurl->calls, 'The course service is another service: still called.');

        remote_privacy::reset_circuit_breaker();
        $this->coursecurl->queue = [];
        $this->queue_successful_erasure();
        $result = $this->make_operation()->erase((int) $user->id);
        $this->assertFalse($result->has_failures());
        $this->assertCount(3, $this->servicescurl->calls);
    }

    /**
     * An answer that refuses the request (4xx, such as a license not allowed) is not a service down: the next calls go on.
     */
    public function test_refusal_does_not_stop_later_calls(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->coursecurl->enqueue('{"detail":"license_not_allowed"}', 403);
        $this->coursecurl->enqueue('{"detail":"not found"}', 404);
        $this->servicescurl->enqueue('{"detail":"license_not_allowed"}', 403);

        $result = $this->make_operation()->erase((int) $user->id);
        $this->resetDebugging();

        $this->assertSame('license_not_allowed', $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN)['error']);
        $this->assertSame('httperror', $result->get(remote_privacy::STORE_COURSE_SERVICE_SMARTRULES)['error']);
        $this->assertSame('license_not_allowed', $result->get(remote_privacy::STORE_AI_SERVICES_CHAT)['error']);
        $this->assertCount(2, $this->coursecurl->calls);

        $this->queue_successful_erasure();
        $result = $this->make_operation()->erase((int) $user->id);
        $this->assertFalse($result->has_failures());
        $this->assertCount(6, $this->coursecurl->calls);
        $this->assertCount(3, $this->servicescurl->calls);
    }
}
