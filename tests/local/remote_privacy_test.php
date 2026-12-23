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

use aiprovider_datacurso\httpclient\datacurso_api_base;
use aiprovider_datacurso\httpclient\fake_curl;
use aiprovider_datacurso\httpclient\fake_transport_client;
use aiprovider_datacurso\task\erase_remote_privacy_task;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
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
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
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
     * JSON answer of the chat export route.
     *
     * @param array $sessions Conversations returned.
     * @param int $omitted Conversations this license cannot be shown to own.
     * @return string
     */
    private static function chat_exported(array $sessions = [], int $omitted = 0): string {
        return json_encode([
            'exported' => true,
            'site_id' => 'site',
            'userid' => 'x',
            'total_sessions' => count($sessions),
            'total_messages' => array_sum(array_map(fn($session) => count($session['messages']), $sessions)),
            'omitted_sessions' => $omitted,
            'sessions' => $sessions,
        ]);
    }

    /**
     * JSON answer of the token manager erase route.
     *
     * @param array $stores Stores that differ from "nothing kept".
     * @return string
     */
    private static function tm_erased(array $stores = []): string {
        return json_encode(['status' => 'erased', 'stores' => $stores + [
            'ratelimit' => ['deleted' => 1],
            'request_windows' => ['deleted' => 2, 'retained' => 0, 'retained_until' => null],
            'request_decisions' => ['deleted' => 0],
            'request_log' => ['anonymised' => 3],
            'consumption_records' => ['anonymised' => 4],
        ]]);
    }

    /**
     * JSON answer of the token manager export route.
     *
     * @param array $data Records kept, by collection.
     * @param array $stores Statuses of the stores.
     * @return string
     */
    private static function tm_exported(array $data = [], array $stores = []): string {
        return json_encode(['status' => 'exported', 'data' => $data + [
            'ratelimit' => [], 'request_windows' => [], 'request_decisions' => [], 'request_log' => [],
            'consumption_records' => [],
        ], 'stores' => $stores]);
    }

    /**
     * Calls of the AI services transport to one route.
     *
     * @param string $path Route.
     * @return array
     */
    private function calls_to(string $path): array {
        return array_values(array_filter(
            $this->servicescurl->calls,
            fn($call) => $call['url'] === 'https://example.invalid' . $path
        ));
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
        // Token manager: erase, then the confirming export.
        $this->servicescurl->enqueue(self::tm_erased());
        $this->servicescurl->enqueue(self::tm_exported());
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
        $this->assertCount(4, $this->servicescurl->calls);
        $this->assertCount(2, $this->calls_to('/chat/sessions/purge'));
        foreach ($this->calls_to('/chat/sessions/purge') as $call) {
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
     * The token manager has a privacy route: it is supported, erased and confirmed.
     */
    public function test_token_manager_store_is_supported(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->queue_successful_erasure();

        $result = $this->make_operation()->erase((int) $user->id);

        $this->assertContains(remote_privacy::STORE_TOKEN_MANAGER, remote_privacy::SUPPORTED_STORES);
        $item = $result->get(remote_privacy::STORE_TOKEN_MANAGER);
        $this->assertSame(remote_privacy_result::STATUS_ERASED, $item['status']);
        $this->assertSame(remote_privacy_result::CONFIRMATION_CONFIRMED, $item['confirmation']);
        $this->assertSame(['anonymised' => 4], $item['detail']['stores']['consumption_records']);
        // An answer without the shop leaves it as a known gap, not a failure.
        $shop = $result->get(remote_privacy::STORE_SHOP);
        $this->assertSame(remote_privacy_result::STATUS_UNSUPPORTED, $shop['status']);
        $this->assertSame('datacurso_support', $shop['detail']['requestvia']);
        $this->assertFalse($result->has_failures());
    }

    /**
     * The token manager call carries exactly the contract body, signed for the pseudonym of another user.
     */
    public function test_erase_sends_the_pseudonym_and_account_flag_signed(): void {
        set_config(site_config_secret::SECRET, str_repeat('ab', 32), 'aiprovider_datacurso');
        $user = $this->getDataGenerator()->create_user();
        $this->setAdminUser();
        $pseudonym = outbound_privacy::pseudonymise_userid($user->id);
        $this->queue_successful_erasure();

        $this->make_operation()->erase((int) $user->id);

        foreach (['/privacy/erase', '/privacy/export'] as $path) {
            $calls = $this->calls_to($path);
            $this->assertCount(1, $calls, $path);
            $body = json_decode($calls[0]['params'], true);
            $this->assertSame(['site_id', 'userid', 'scope', 'account_deleted'], array_keys($body), $path);
            $this->assertSame(get_config('aiprovider_datacurso', 'site_uuid'), $body['site_id']);
            $this->assertSame($pseudonym, $body['userid']);
            $this->assertSame('user', $body['scope']);
            $this->assertFalse($body['account_deleted']);
            $headers = $calls[0]['options']['CURLOPT_HTTPHEADER'];
            $this->assertContains('License-Key: test-key', $headers);
            $this->assertStringNotContainsString('X-RateLimit', implode("\n", $headers));
            $token = preg_grep('/^X-Datacurso-Token: /', $headers);
            $this->assertCount(1, $token, $path);
            $claims = json_decode(base64_decode(strtr(explode('.', reset($token))[1], '-_', '+/')), true);
            $this->assertSame($pseudonym, $claims['sub']);
            $this->assertSame($path, $claims['p']);
            $this->assertSame(hash('sha256', $calls[0]['params']), $claims['bh']);
            $this->assertSame(
                transport_policy::PRIVACY_TIMEOUT,
                $calls[0]['options']['CURLOPT_TIMEOUT']
            );
        }
    }

    /**
     * A deleted account is declared by the retry task path, and only the asked stores are called.
     */
    public function test_erase_by_pseudonym_declares_the_deleted_account(): void {
        $this->servicescurl->enqueue(self::tm_erased());
        $this->servicescurl->enqueue(self::tm_exported());

        $result = $this->make_operation()->erase_pseudonym(
            str_repeat('a', 32),
            [remote_privacy::STORE_TOKEN_MANAGER],
            true
        );

        $this->assertSame(
            [remote_privacy::STORE_TOKEN_MANAGER, remote_privacy::STORE_SHOP],
            array_keys($result->get_stores())
        );
        $this->assertSame([], $this->coursecurl->calls);
        $this->assertCount(2, $this->servicescurl->calls);
        $this->assertTrue(json_decode($this->servicescurl->calls[0]['params'], true)['account_deleted']);
    }

    /**
     * Services without the route (404, 405) leave the store unsupported with the support route, never an exception.
     */
    public function test_404_from_the_service_reports_unsupported(): void {
        foreach ([404, 405] as $status) {
            remote_privacy::reset_circuit_breaker();
            $this->servicescurl->calls = [];
            $this->servicescurl->enqueue('{"detail":"Not Found"}', $status);

            $result = $this->make_operation()->erase_pseudonym(
                str_repeat('b', 32),
                [remote_privacy::STORE_TOKEN_MANAGER],
                false
            );
            $this->resetDebugging();

            foreach ([remote_privacy::STORE_TOKEN_MANAGER, remote_privacy::STORE_SHOP] as $store) {
                $item = $result->get($store);
                $this->assertSame(remote_privacy_result::STATUS_UNSUPPORTED, $item['status'], "$status $store");
                $this->assertSame('datacurso_support', $item['detail']['requestvia']);
            }
            $this->assertFalse($result->has_failures());
            $this->assertCount(1, $this->servicescurl->calls);
        }
    }

    /**
     * What remains after an erasure is confirmed only when it is flagged retained and was declared as such.
     */
    public function test_confirmation_ignores_what_the_service_declares_retained(): void {
        $kept = ['counter' => 'local_socialcert', 'count' => 1, 'retained' => true, 'retained_until' => 1900000000];
        $loose = ['retained' => false, 'retained_until' => null] + $kept;
        $one = ['deleted' => 0, 'retained' => 1, 'retained_until' => 1900000000];
        $erased = ['ratelimit' => $one, 'request_windows' => $one];
        $confirmed = remote_privacy_result::CONFIRMATION_CONFIRMED;
        $unconfirmed = remote_privacy_result::CONFIRMATION_UNCONFIRMED;
        $cases = [
            'both counters retained' => [['ratelimit' => [$kept], 'request_windows' => [$kept]], $confirmed],
            'more than declared' => [['request_windows' => [$kept, $kept]], $unconfirmed],
            'not flagged retained' => [['request_windows' => [$loose]], $unconfirmed],
            'a collection that retains nothing' => [['consumption_records' => [$kept]], $unconfirmed],
        ];
        foreach ($cases as $name => [$left, $expected]) {
            $this->servicescurl->enqueue(self::tm_erased($erased));
            $this->servicescurl->enqueue(self::tm_exported($left));
            $result = $this->make_operation()->erase_pseudonym(
                str_repeat('c', 32),
                [remote_privacy::STORE_TOKEN_MANAGER],
                false
            );
            $this->assertSame($expected, $result->get(remote_privacy::STORE_TOKEN_MANAGER)['confirmation'], $name);
        }
    }

    /**
     * On export the shop status comes from "stores": the token manager sends an empty shop list even without a shop.
     */
    public function test_export_reports_the_shop_from_its_status(): void {
        $record = ['fecha' => '2026-12-01', 'cantidad_tokens' => 3];
        $cases = [
            ['unsupported', [], remote_privacy_result::STATUS_UNSUPPORTED],
            ['failed', [], remote_privacy_result::STATUS_FAILED],
            ['ok', [], remote_privacy_result::STATUS_NOTHING],
            ['ok', [$record], remote_privacy_result::STATUS_EXPORTED],
        ];
        $user = $this->getDataGenerator()->create_user();
        foreach ($cases as [$status, $records, $expected]) {
            foreach ([1, 2] as $unused) {
                $this->coursecurl->enqueue(self::exported());
            }
            $this->servicescurl->enqueue(self::chat_exported());
            $this->servicescurl->enqueue(self::tm_exported(['shop' => $records], ['shop' => ['status' => $status]]));

            $result = $this->make_operation()->export((int) $user->id);

            $this->assertSame($expected, $result->get(remote_privacy::STORE_SHOP)['status'], $status);
            $this->assertArrayNotHasKey('shop', $result->get(remote_privacy::STORE_TOKEN_MANAGER)['detail']['counts']);
        }
    }

    /**
     * A shop that could not be read after its erasure leaves the shop unconfirmed.
     */
    public function test_shop_is_unconfirmed_when_its_export_failed(): void {
        $this->servicescurl->enqueue(self::tm_erased(['shop' => ['status' => 'ok', 'anonymised' => 1]]));
        $this->servicescurl->enqueue(self::tm_exported(['shop' => []], ['shop' => ['status' => 'failed']]));

        $result = $this->make_operation()->erase_pseudonym(str_repeat('f', 32), [remote_privacy::STORE_SHOP], false);

        $this->assertSame(
            remote_privacy_result::CONFIRMATION_UNCONFIRMED,
            $result->get(remote_privacy::STORE_SHOP)['confirmation']
        );
    }

    /**
     * A rate limited call is a failure to retry, not a missing route.
     */
    public function test_a_rate_limited_token_manager_is_retried(): void {
        $this->servicescurl->enqueue('{"detail":"privacy_rate_limited"}', 429);

        $result = $this->make_operation()->erase_pseudonym(
            str_repeat('a', 32),
            [remote_privacy::STORE_TOKEN_MANAGER],
            false
        );
        $this->resetDebugging();

        $this->assertSame([remote_privacy::STORE_TOKEN_MANAGER], $result->get_unhandled_stores());
    }

    /**
     * The shop is reported from the answer of the token manager.
     */
    public function test_shop_is_reported_from_the_token_manager_answer(): void {
        $cases = [
            [['status' => 'ok', 'anonymised' => 5], remote_privacy_result::STATUS_ERASED, null],
            [['status' => 'ok', 'anonymised' => 0], remote_privacy_result::STATUS_NOTHING, null],
            [['status' => 'unsupported', 'anonymised' => 0], remote_privacy_result::STATUS_UNSUPPORTED, null],
            [['status' => 'failed', 'anonymised' => 0], remote_privacy_result::STATUS_FAILED, 'shopfailed'],
        ];
        foreach ($cases as [$shop, $status, $error]) {
            $this->servicescurl->enqueue(self::tm_erased(['shop' => $shop]));
            $this->servicescurl->enqueue(self::tm_exported());
            $result = $this->make_operation()->erase_pseudonym(
                str_repeat('d', 32),
                [remote_privacy::STORE_SHOP],
                false
            );
            $item = $result->get(remote_privacy::STORE_SHOP);
            $this->assertSame($status, $item['status']);
            $this->assertSame($error, $item['error']);
        }
    }

    /**
     * The export of the token manager has the counts per collection and the records.
     */
    public function test_export_returns_the_token_manager_records(): void {
        $user = $this->getDataGenerator()->create_user();
        $record = ['service_id' => 'local_coursegen', 'tokensused' => 12];
        $this->coursecurl->enqueue(self::exported());
        $this->coursecurl->enqueue(self::exported());
        $this->servicescurl->enqueue(self::chat_exported());
        $this->servicescurl->enqueue(self::tm_exported(['ratelimit' => [$record]]));

        $result = $this->make_operation()->export((int) $user->id);

        $item = $result->get(remote_privacy::STORE_TOKEN_MANAGER);
        $this->assertSame(remote_privacy_result::STATUS_EXPORTED, $item['status']);
        $this->assertSame(1, $item['detail']['counts']['ratelimit']);
        $this->assertSame(0, $item['detail']['counts']['request_log']);
        $this->assertSame([$record], $item['detail']['records']['ratelimit']);
        $this->assertSame(
            remote_privacy_result::STATUS_UNSUPPORTED,
            $result->get(remote_privacy::STORE_SHOP)['status']
        );
    }

    /**
     * A store that fails or is skipped queues the retry task, with the pseudonym only in the task data.
     */
    public function test_failed_store_queues_the_retry_task(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->queue_successful_erasure();
        $this->make_operation()->erase((int) $user->id);
        $this->assertSame([], \core\task\manager::get_adhoc_tasks(erase_remote_privacy_task::class));

        $this->coursecurl->queue = [];
        foreach ([1, 2] as $unused) {
            $this->coursecurl->enqueue(self::erased(0, []));
            $this->coursecurl->enqueue(self::exported());
        }
        $this->servicescurl->queue = [];
        $this->servicescurl->enqueue(self::purged(0, 0));
        $this->servicescurl->enqueue(self::purged(0, 0));
        $this->servicescurl->enqueue('{"detail":"boom"}', 500);
        $this->make_operation()->erase((int) $user->id);
        $this->resetDebugging();

        $tasks = array_values(\core\task\manager::get_adhoc_tasks(erase_remote_privacy_task::class));
        $this->assertCount(1, $tasks);
        $data = $tasks[0]->get_custom_data();
        $this->assertSame(outbound_privacy::pseudonymise_userid($user->id), $data->pseudonym);
        $this->assertSame((int) $user->id, $data->userid);
        $this->assertSame([remote_privacy::STORE_TOKEN_MANAGER], $data->stores);
        $this->assertFalse($data->account_deleted);
        $this->assertSame(erase_remote_privacy_task::ATTEMPTS, $tasks[0]->get_attempts_available());
    }

    /**
     * The course service counts the files it removed; only files it could not remove leave the erasure unconfirmed.
     */
    public function test_course_service_files_are_reported_and_checked(): void {
        // The export lists no leftover files once the rows are gone, so the answer of the erasure decides.
        $listed = json_encode(['status' => 'exported', 'data' => [
            'requests' => [], 'token_usage' => [], 'threads' => [], 'files' => ['course_given_up/t1/a.png'],
        ]]);
        $counts = ['files' => 3, 'directories' => 2, 'provider_files' => 1, 'activity_reruns' => 1, 'files_failed' => 0];
        $this->coursecurl->enqueue(json_encode(['status' => 'erased', 'requests' => 1, 'threads' => 1,
            'erased_thread_ids' => ['t1']] + $counts));
        $this->coursecurl->enqueue($listed);
        $this->coursecurl->enqueue(json_encode(['status' => 'erased', 'requests' => 0, 'threads' => 0,
            'erased_thread_ids' => [], 'files_failed' => 1]));
        $this->coursecurl->enqueue(self::exported());

        $result = $this->make_operation()->erase_pseudonym(
            str_repeat('e', 32),
            [remote_privacy::STORE_COURSE_SERVICE_COURSEGEN, remote_privacy::STORE_COURSE_SERVICE_SMARTRULES],
            false
        );

        $coursegen = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(['requests' => 1, 'threads' => 1, 'threadids' => ['t1']] + $counts, $coursegen['detail']);
        $this->assertSame(remote_privacy_result::CONFIRMATION_CONFIRMED, $coursegen['confirmation']);
        $smartrules = $result->get(remote_privacy::STORE_COURSE_SERVICE_SMARTRULES);
        $this->assertSame(1, $smartrules['detail']['files_failed']);
        $this->assertSame(remote_privacy_result::CONFIRMATION_UNCONFIRMED, $smartrules['confirmation']);
    }
    /**
     * Exporting returns the course service data per plugin and never purges anything.
     */
    public function test_export_returns_the_course_service_data(): void {
        $user = $this->getDataGenerator()->create_user();
        $request = ['thread_id' => 't1', 'request_type' => 'course', 'status' => 'completed'];
        $this->coursecurl->enqueue(self::exported([$request]));
        $this->coursecurl->enqueue(self::exported());
        $this->servicescurl->enqueue(self::chat_exported());
        $this->servicescurl->enqueue(self::tm_exported());

        $result = $this->make_operation()->export((int) $user->id);

        $this->assertSame(remote_privacy_result::OPERATION_EXPORT, $result->get_operation());
        $coursegen = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(remote_privacy_result::STATUS_EXPORTED, $coursegen['status']);
        $this->assertSame([$request], $coursegen['detail']['requests']);
        $this->assertSame(
            remote_privacy_result::STATUS_NOTHING,
            $result->get(remote_privacy::STORE_COURSE_SERVICE_SMARTRULES)['status']
        );
        $this->assertSame([], $this->calls_to('/chat/sessions/purge'), 'Exporting never purges the chat sessions.');
        $this->assertSame('https://example.invalid/privacy/export', $this->coursecurl->calls[0]['url']);
    }

    /**
     * The tutor conversations of the user are asked by site and pseudonym, and exported with their messages.
     */
    public function test_export_returns_the_tutor_conversations(): void {
        $user = $this->getDataGenerator()->create_user();
        $pseudonym = outbound_privacy::pseudonymise_userid($user->id);
        $session = ['session_id' => 's1', 'course_id' => '5', 'created_at' => 1790000000, 'messages' => [
            ['role' => 'user', 'content' => 'What is a cell?'],
            ['role' => 'assistant', 'content' => 'The unit of life.'],
        ]];
        $this->coursecurl->enqueue(self::exported());
        $this->coursecurl->enqueue(self::exported());
        $this->servicescurl->enqueue(self::chat_exported([$session]));
        $this->servicescurl->enqueue(self::tm_exported());

        $result = $this->make_operation()->export((int) $user->id);

        $chat = $result->get(remote_privacy::STORE_AI_SERVICES_CHAT);
        $this->assertSame(remote_privacy_result::STATUS_EXPORTED, $chat['status']);
        $this->assertSame(['sessions' => 1, 'messages' => 2, 'omitted' => 0, 'records' => [$session]], $chat['detail']);
        $calls = $this->calls_to('/chat/sessions/export');
        $this->assertCount(1, $calls);
        $body = json_decode($calls[0]['params'], true);
        $this->assertSame($pseudonym, $body['userid']);
        $this->assertSame(datacurso_api_base::get_site_uuid(), $body['site_id']);
    }

    /**
     * A user without conversations has nothing; conversations of another license are only counted.
     */
    public function test_export_of_tutor_conversations_reports_nothing_and_the_omitted_ones(): void {
        $user = $this->getDataGenerator()->create_user();
        foreach ([[0, remote_privacy_result::STATUS_NOTHING], [2, remote_privacy_result::STATUS_EXPORTED]] as [$omitted, $status]) {
            $this->servicescurl->calls = [];
            $this->servicescurl->queue = [];
            $this->servicescurl->enqueue(self::chat_exported([], $omitted));

            $chat = $this->make_operation()->export((int) $user->id)->get(remote_privacy::STORE_AI_SERVICES_CHAT);
            $this->resetDebugging();

            $this->assertSame($status, $chat['status']);
            $this->assertSame($omitted, $chat['detail']['omitted']);
        }
    }

    /**
     * Services without the export route leave the store unsupported; a broken or failed answer is a failure.
     */
    public function test_export_of_tutor_conversations_handles_older_and_failing_services(): void {
        $user = $this->getDataGenerator()->create_user();
        $cases = [
            ['{"detail":"Not Found"}', 404, remote_privacy_result::STATUS_UNSUPPORTED, null],
            ['{"detail":"Method Not Allowed"}', 405, remote_privacy_result::STATUS_UNSUPPORTED, null],
            ['{"exported":true}', 200, remote_privacy_result::STATUS_FAILED, 'unexpectedresponse'],
            ['{"detail":"conversation_store_unavailable"}', 503, remote_privacy_result::STATUS_FAILED, 'httperror'],
        ];
        foreach ($cases as [$body, $code, $status, $error]) {
            remote_privacy::reset_circuit_breaker();
            $this->servicescurl->queue = [];
            $this->servicescurl->enqueue($body, $code);

            $chat = $this->make_operation()->export((int) $user->id)->get(remote_privacy::STORE_AI_SERVICES_CHAT);
            $this->resetDebugging();

            $this->assertSame($status, $chat['status'], "$code $body");
            $this->assertSame($error, $chat['error'], "$code $body");
        }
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

        \aiprovider_datacurso\site_licence_helper::enable(false);
        $result = $this->make_operation()->erase((int) $user->id);
        foreach (remote_privacy::SUPPORTED_STORES as $store) {
            $this->assertSame(remote_privacy_result::STATUS_SKIPPED, $result->get($store)['status'], $store);
            $this->assertSame('providerdisabled', $result->get($store)['error']);
        }
        $this->assertSame(
            remote_privacy_result::STATUS_SKIPPED,
            $result->get(remote_privacy::STORE_TOKEN_MANAGER)['status']
        );
        $this->assertSame(
            remote_privacy_result::STATUS_UNSUPPORTED,
            $result->get(remote_privacy::STORE_SHOP)['status']
        );
        $this->assertTrue($result->has_failures());

        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('');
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
        $this->assertCount(8, $events);
        $endpoints = array_map(fn($event) => $event->other['endpoint'], $events);
        $this->assertSame(['/privacy/erase', '/privacy/export', '/privacy/erase', '/privacy/export',
            '/chat/sessions/purge', '/chat/sessions/purge', '/privacy/erase', '/privacy/export'], $endpoints);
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
        foreach ([1, 2] as $unused) {
            $this->servicescurl->enqueue(self::purged(0, 0));
            $this->servicescurl->enqueue(self::purged(0, 0));
            $this->servicescurl->enqueue(self::tm_erased());
            $this->servicescurl->enqueue(self::tm_exported());
        }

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
        $this->assertCount(4, $this->calls_to('/chat/sessions/purge'));

        // The export is held back the same way.
        $this->servicescurl->enqueue(self::chat_exported());
        $this->servicescurl->enqueue(self::tm_exported());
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
        $this->assertCount(1, $this->calls_to('/chat/sessions/purge'));
        $this->assertCount(8, $this->coursecurl->calls, 'The course service is another service: still called.');

        remote_privacy::reset_circuit_breaker();
        $this->coursecurl->queue = [];
        $this->queue_successful_erasure();
        $result = $this->make_operation()->erase((int) $user->id);
        $this->assertFalse($result->has_failures());
        $this->assertCount(3, $this->calls_to('/chat/sessions/purge'));
    }

    /**
     * An answer that refuses the request (4xx, such as a license not allowed) is not a service down: the next calls go on.
     */
    public function test_refusal_does_not_stop_later_calls(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->coursecurl->enqueue('{"detail":"license_not_allowed"}', 403);
        $this->coursecurl->enqueue('{"detail":"not found"}', 404);
        $this->servicescurl->enqueue('{"detail":"license_not_allowed"}', 403);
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
        $this->assertCount(3, $this->calls_to('/chat/sessions/purge'));
    }

    /**
     * Files the course service could not delete leave the store pending, also on a retry that finds no thread left.
     */
    public function test_files_left_on_disk_keep_the_course_store_pending(): void {
        $left = '{"status":"erased","requests":0,"threads":0,"erased_thread_ids":[],"files_failed":1}';
        $this->coursecurl->enqueue($left);
        $this->coursecurl->enqueue(self::exported());

        $result = $this->make_operation()->erase_pseudonym(
            str_repeat('a', 32),
            [remote_privacy::STORE_COURSE_SERVICE_COURSEGEN],
            false
        );

        $this->assertSame([remote_privacy::STORE_COURSE_SERVICE_COURSEGEN], $result->get_unhandled_stores());
        $this->assertTrue($result->has_failures());
        $item = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(remote_privacy_result::CONFIRMATION_UNCONFIRMED, $item['confirmation']);
    }

    /**
     * Every privacy call to the course service is signed, and its body names the site as the service requires it: a
     * lower case, hyphenated UUID equal to the one of the token. Both plugins, erase, export and a deleted account.
     */
    public function test_every_course_privacy_call_is_signed_and_names_the_site_in_the_body(): void {
        set_config(site_config_secret::SECRET, str_repeat('ab', 32), 'aiprovider_datacurso');
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $this->queue_successful_erasure();
        $this->make_operation()->erase($userid);
        foreach ([1, 2] as $unused) {
            $this->coursecurl->enqueue(self::exported());
        }
        $this->servicescurl->enqueue(self::chat_exported());
        $this->servicescurl->enqueue(self::tm_exported());
        $this->make_operation()->export($userid);
        foreach ([1, 2] as $unused) {
            $this->coursecurl->enqueue(self::erased(0, []));
            $this->coursecurl->enqueue(self::exported());
        }
        $this->make_operation()->erase_pseudonym(str_repeat('d', 32), [
            remote_privacy::STORE_COURSE_SERVICE_COURSEGEN,
            remote_privacy::STORE_COURSE_SERVICE_SMARTRULES,
        ], true);

        $this->assertCount(10, $this->coursecurl->calls);
        foreach ($this->coursecurl->calls as $call) {
            $body = json_decode($call['params'], true);
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
                $body['site_id']
            );
            $token = preg_grep('/^X-Datacurso-Token: /', $call['options']['CURLOPT_HTTPHEADER']);
            $this->assertCount(1, $token, $call['url']);
            $claims = json_decode(base64_decode(strtr(explode('.', reset($token))[1], '-_', '+/')), true);
            $this->assertSame($body['site_id'], $claims['iss']);
            $this->assertSame($body['userid'], $claims['sub']);
            $this->assertSame(hash('sha256', $call['params']), $claims['bh']);
        }
    }

    /**
     * The answers of the course service to a privacy request it will not run, and the error each one is recorded with.
     *
     * @return array
     */
    public static function course_refusal_provider(): array {
        $unsigned = '{"detail":"request_signature_invalid"}';
        return [
            'signature of a site not registered' => [false, $unsigned, 401, 'sitenotregistered'],
            'signature of a registered site' => [true, $unsigned, 401, 'request_signature_invalid'],
            'licence check unavailable' => [true, '{"detail":"License check unavailable"}', 503, 'httperror'],
        ];
    }

    /**
     * A refusal is a failure that stays pending, and its error says whether the site still has to be registered.
     *
     * @param bool $registered Whether the site registered its signing secret.
     * @param string $body Body of the answer.
     * @param int $status HTTP status of the answer.
     * @param string $error Error code recorded.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('course_refusal_provider')]
    public function test_a_refused_course_privacy_call_stays_pending(
        bool $registered,
        string $body,
        int $status,
        string $error
    ): void {
        set_config(site_config_secret::SECRET, str_repeat('ab', 32), 'aiprovider_datacurso');
        if ($registered) {
            site_config_secret::mark_registered('test-key');
        }
        $this->coursecurl->enqueue($body, $status);

        $result = $this->make_operation()->erase_pseudonym(
            str_repeat('a', 32),
            [remote_privacy::STORE_COURSE_SERVICE_COURSEGEN],
            false
        );
        $this->resetDebugging();

        $item = $result->get(remote_privacy::STORE_COURSE_SERVICE_COURSEGEN);
        $this->assertSame(remote_privacy_result::STATUS_FAILED, $item['status']);
        $this->assertSame($error, $item['error']);
        $this->assertSame([remote_privacy::STORE_COURSE_SERVICE_COURSEGEN], $result->get_unhandled_stores());
    }
}
