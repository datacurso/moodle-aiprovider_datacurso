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

require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
require_once(__DIR__ . '/../fixtures/fake_transport_client.php');

use aiprovider_datacurso\local\request_in_progress;
use aiprovider_datacurso\local\request_limit_exceeded;

/**
 * A 429 answer of a Datacurso service is the same refusal the request limit of the site gives.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\service_refusal
 * @covers     \aiprovider_datacurso\httpclient\datacurso_api_base
 */
final class service_rate_limit_answer_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
    }

    /**
     * Send a request that the service answers with a 429.
     *
     * @param string $body Body of the answer.
     * @param int $status HTTP status of the answer.
     * @return \Throwable|null What the client threw.
     */
    private function send_and_catch(string $body, int $status = 429): ?\Throwable {
        $curl = new fake_curl();
        $curl->enqueue($body, $status);
        $client = new fake_transport_client($curl);
        try {
            $client->request('POST', '/forum/chat/v2', []);
        } catch (\Throwable $e) {
            return $e;
        }
        return null;
    }

    /**
     * The service says the user reached the request limit.
     */
    public function test_request_limit_exceeded_carries_the_reset_time(): void {
        $resetat = time() + 1800;
        $e = $this->send_and_catch(json_encode(['detail' => 'request_limit_exceeded', 'reset_at' => $resetat]));

        $this->assertInstanceOf(request_limit_exceeded::class, $e);
        $this->assertNotInstanceOf(request_in_progress::class, $e);
        $this->assertSame($resetat, $e->resetat);
        $this->assertSame('error_ratelimit_exceeded', $e->errorcode);
        $this->assertStringContainsString(
            \aiprovider_datacurso\local\reset_time::format($resetat),
            $e->getMessage()
        );
    }

    /**
     * The service says the user already has a request running.
     */
    public function test_request_in_progress_carries_the_reset_time(): void {
        $resetat = time() + 7;
        $e = $this->send_and_catch(json_encode(['detail' => 'request_in_progress', 'reset_at' => $resetat]));

        $this->assertInstanceOf(request_in_progress::class, $e);
        $this->assertSame($resetat, $e->resetat);
        $this->assertSame('error_request_in_progress', $e->errorcode);
    }

    /**
     * Without a reset time the user is told to try again after the usual wait of a running request.
     */
    public function test_missing_reset_time_falls_back_to_a_short_wait(): void {
        $before = time();
        $e = $this->send_and_catch(json_encode(['detail' => 'request_in_progress']));

        $this->assertInstanceOf(request_in_progress::class, $e);
        $this->assertGreaterThanOrEqual($before + \aiprovider_datacurso\local\service_refusal::RETRY_AFTER, $e->resetat);
        $this->assertLessThanOrEqual(time() + \aiprovider_datacurso\local\service_refusal::RETRY_AFTER, $e->resetat);
    }

    /**
     * A reset time outside the next 24 hours is dropped and the usual wait is used, so a hostile or damaged value
     * cannot push the retry centuries ahead or into the past.
     *
     * @param string $resetatjson JSON text of the reset_at value.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostile_reset_times_provider')]
    public function test_out_of_range_reset_time_falls_back_to_the_default_wait(string $resetatjson): void {
        $before = time();
        $limit = $this->send_and_catch('{"detail":"request_limit_exceeded","reset_at":' . $resetatjson . '}');
        $progress = $this->send_and_catch('{"detail":"request_in_progress","reset_at":' . $resetatjson . '}');
        $old = $this->send_and_catch('{"detail":"rate_limit_exceeded","reset_at":' . $resetatjson . '}', 403);
        $this->resetDebugging();

        $this->assertInstanceOf(request_limit_exceeded::class, $limit);
        $this->assertGreaterThanOrEqual($before + \aiprovider_datacurso\local\service_refusal::RETRY_AFTER, $limit->resetat);
        $this->assertLessThanOrEqual(time() + \aiprovider_datacurso\local\service_refusal::RETRY_AFTER, $limit->resetat);
        $this->assertInstanceOf(request_in_progress::class, $progress);
        $this->assertGreaterThanOrEqual($before + \aiprovider_datacurso\local\service_refusal::RETRY_AFTER, $progress->resetat);
        $this->assertLessThanOrEqual(time() + \aiprovider_datacurso\local\service_refusal::RETRY_AFTER, $progress->resetat);
        $this->assertNotInstanceOf(request_limit_exceeded::class, $old);
        $this->assertSame('error_ratelimit_exceeded', $old->errorcode);
    }

    /**
     * Reset times that must be discarded.
     *
     * @return array
     */
    public static function hostile_reset_times_provider(): array {
        return [
            'PHP_INT_MAX' => ['9223372036854775807'],
            'float 1e30' => ['1e30'],
            'eleven digits' => ['99999999999'],
            'past' => ['1000000000'],
            'negative' => ['-5'],
            'text' => ['"tomorrow"'],
        ];
    }

    /**
     * A reset time within the next 24 hours is kept, up to the limit of one day.
     */
    public function test_reset_time_inside_one_day_is_kept(): void {
        $resetat = time() + 86000;
        $e = $this->send_and_catch(json_encode(['detail' => 'request_limit_exceeded', 'reset_at' => $resetat]));

        $this->assertInstanceOf(request_limit_exceeded::class, $e);
        $this->assertSame($resetat, $e->resetat);
    }

    /**
     * A 429 that is not one of the two reasons, or is not JSON, stays the generic HTTP error (Jedomi has its own 429).
     *
     * @param string $body Body of the answer.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unknown_bodies_provider')]
    public function test_unknown_429_stays_the_generic_http_error(string $body): void {
        $e = $this->send_and_catch($body);

        $this->assertInstanceOf(\moodle_exception::class, $e);
        $this->assertSame('httperror', $e->errorcode);
        $this->resetDebugging();
    }

    /**
     * Bodies a 429 may come with.
     *
     * @return array
     */
    public static function unknown_bodies_provider(): array {
        return [
            'other reason' => ['{"detail":"slow_down"}'],
            'not json' => ['Too Many Requests'],
            'detail is not a string' => ['{"detail":{"a":1}}'],
        ];
    }
}
