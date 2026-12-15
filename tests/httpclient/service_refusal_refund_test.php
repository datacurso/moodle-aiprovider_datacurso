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

namespace aiprovider_datacurso\httpclient;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_transport_client.php');

use aiprovider_datacurso\local\limit_settings;
use aiprovider_datacurso\local\request_limiter;

/**
 * A 429 of a service gives back the use that the site counted before sending, and nothing else does.
 *
 * Forum AI is the counter used: `/forum/chat/v2` belongs to `local_forum_ai`.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\httpclient\datacurso_api_base
 */
final class service_refusal_refund_test extends \advanced_testcase {
    /** @var string Counter of the path used by the tests. */
    private const COUNTER = 'local_forum_ai';

    /** @var \stdClass User that sends the requests. */
    private \stdClass $user;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->user = $this->getDataGenerator()->create_user();
        $this->setUser($this->user);
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
        limit_settings::save_request_settings(self::COUNTER, true, 3, 1, 'days');
    }

    /**
     * Send one request and return what the client threw.
     *
     * @param fake_curl $curl Transport double, with its answer queued.
     * @return \Throwable|null
     */
    private function send(fake_curl $curl): ?\Throwable {
        $client = new fake_transport_client($curl);
        try {
            $client->request('POST', '/forum/chat/v2', []);
        } catch (\Throwable $e) {
            return $e;
        }
        return null;
    }

    /**
     * Send one request the service answers with the given status and body.
     *
     * @param int $status HTTP status.
     * @param string $body Body of the answer.
     * @return \Throwable|null
     */
    private function send_answer(int $status, string $body): ?\Throwable {
        $curl = new fake_curl();
        $curl->enqueue($body, $status);
        return $this->send($curl);
    }

    /**
     * Uses the site counted for the user, null when there is no row.
     *
     * @return int|null
     */
    private function stored_requests(): ?int {
        global $DB;
        $row = $DB->get_record(request_limiter::TABLE, ['userid' => $this->user->id, 'service' => self::COUNTER]);
        if (!$row) {
            return null;
        }
        return (int) $row->requests;
    }

    /**
     * The service refuses a request that Moodle counted: the use is given back, so both counters agree.
     *
     * @dataProvider service_refusals_provider
     * @param string $detail Reason of the 429.
     */
    public function test_a_429_refusal_gives_back_the_counted_use(string $detail): void {
        $this->send_answer(429, json_encode(['detail' => $detail, 'reset_at' => time() + 60]));

        $this->assertSame(0, $this->stored_requests());
    }

    /**
     * The two reasons of a 429 the services give.
     *
     * @return array
     */
    public static function service_refusals_provider(): array {
        return [
            'request in progress' => ['request_in_progress'],
            'request limit exceeded' => ['request_limit_exceeded'],
        ];
    }

    /**
     * Only the use of the refused request is given back; the earlier ones stay counted.
     */
    public function test_a_429_refusal_gives_back_one_use_only(): void {
        $this->send_answer(200, '{"ok":true}');
        $this->send_answer(200, '{"ok":true}');
        $this->assertSame(2, $this->stored_requests());

        $this->send_answer(429, '{"detail":"request_in_progress"}');

        $this->assertSame(2, $this->stored_requests());
    }

    /**
     * A request the service accepts keeps its use.
     */
    public function test_a_successful_request_keeps_its_use(): void {
        $this->send_answer(200, '{"ok":true}');

        $this->assertSame(1, $this->stored_requests());
    }

    /**
     * A failure that is not a refusal of the request limit keeps the use: the request did run.
     *
     * @dataProvider other_failures_provider
     * @param int $status HTTP status.
     * @param string $body Body of the answer.
     */
    public function test_other_failures_keep_the_use(int $status, string $body): void {
        $this->send_answer($status, $body);
        $this->resetDebugging();

        $this->assertSame(1, $this->stored_requests());
    }

    /**
     * Answers that are not a 429 of the request limit.
     *
     * @return array
     */
    public static function other_failures_provider(): array {
        return [
            'unknown 429' => [429, '{"detail":"slow_down"}'],
            'credit limit (403)' => [403, '{"detail":"rate_limit_exceeded"}'],
            'server error' => [500, '{"detail":"boom"}'],
            'bad request' => [400, '{"detail":"bad"}'],
            '503 of an upstream that may have run' => [503, '{"detail":"model overloaded"}'],
            '503 without a body' => [503, '{}'],
            '502 with the unavailable reason' => [502, '{"detail":"request_limit_unavailable"}'],
        ];
    }

    /**
     * A refusal of the limit of Moodle itself counted nothing and is not given back.
     */
    public function test_a_refusal_of_the_site_limit_is_not_refunded(): void {
        limit_settings::save_request_settings(self::COUNTER, true, 1, 1, 'days');
        $this->send_answer(200, '{"ok":true}');
        $this->assertSame(1, $this->stored_requests());

        $curl = new fake_curl();
        $error = $this->send($curl);

        $this->assertInstanceOf(\aiprovider_datacurso\local\request_limit_exceeded::class, $error);
        $this->assertCount(0, $curl->calls);
        $this->assertSame(1, $this->stored_requests());
    }

    /**
     * A request that follows a flow already counted counted nothing, so a 429 gives nothing back.
     */
    public function test_a_followup_refused_by_the_service_gives_nothing_back(): void {
        $this->send_answer(200, '{"ok":true}');
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"request_limit_exceeded"}', 429);
        $client = new fake_transport_client($curl);
        $client->mark_follow_up_of_counted_flow(true);

        try {
            $client->request('POST', '/forum/chat/v2', []);
            $this->fail('The service refusal must reach the caller.');
        } catch (\aiprovider_datacurso\local\request_limit_exceeded) {
            $this->assertSame(1, $this->stored_requests());
        }
    }

    /**
     * A 503 that says the request limit could not decide is a refusal before any work: the use is given back, once.
     *
     * @dataProvider limit_unavailable_provider
     * @param string $body Body of the 503.
     */
    public function test_a_limit_unavailable_503_gives_back_the_counted_use(string $body): void {
        $error = $this->send_answer(503, $body);
        $this->resetDebugging();

        $this->assertSame(0, $this->stored_requests());
        $this->assertInstanceOf(\moodle_exception::class, $error);
        $this->assertSame('httperror', $error->errorcode);
        $this->assertSame('503', (string) $error->a);
    }

    /**
     * The two bodies the services send when the request limit is unavailable (plugins service and course service).
     *
     * @return array
     */
    public static function limit_unavailable_provider(): array {
        return [
            'plugins service' => ['{"detail":"request_limit_unavailable"}'],
            'course service' => ['{"detail":"Request limit unavailable"}'],
        ];
    }

    /**
     * Only the use of the refused request is given back when the limit is unavailable.
     */
    public function test_a_limit_unavailable_503_gives_back_one_use_only(): void {
        $this->send_answer(200, '{"ok":true}');
        $this->send_answer(503, '{"detail":"request_limit_unavailable"}');
        $this->resetDebugging();

        $this->assertSame(1, $this->stored_requests());
    }

    /**
     * A follow-up of a flow already counted counted nothing, so a limit unavailable 503 gives nothing back.
     */
    public function test_a_followup_with_a_limit_unavailable_503_gives_nothing_back(): void {
        $this->send_answer(200, '{"ok":true}');
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"request_limit_unavailable"}', 503);
        $client = new fake_transport_client($curl);
        $client->mark_follow_up_of_counted_flow(true);

        try {
            $client->request('POST', '/forum/chat/v2', []);
            $this->fail('The 503 must reach the caller.');
        } catch (\moodle_exception) {
            $this->resetDebugging();
            $this->assertSame(1, $this->stored_requests());
        }
    }
}
