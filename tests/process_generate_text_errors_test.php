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

use core_ai\aiactions\generate_text;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;

/**
 * Tests for {@see abstract_processor::handle_api_error()} and the TransferException catch in
 * {@see abstract_processor::query_ai_api()}, as exercised through the concrete
 * {@see process_generate_text} processor.
 *
 * These tests assert the security-hardening contract: actionable 403 rejections (rate limit,
 * insufficient credits, license not allowed) surface a localized message, while every other
 * upstream error (generic HTTP error, non-JSON body, network failure) is sanitized before it
 * reaches the end user. The developer debugging channel gets the HTTP status and the size of the
 * upstream body, never the body itself (AIP-PRIV-002), and the raw transport error text.
 *
 * Ported from the 4.5 security-hardening release (1.5.1) and re-implemented against this
 * branch's harness: a real seeded provider instance (see {@see \core_ai\manager}) instead of
 * `new provider()`, since {@see provider} extends `\core_ai\provider`, whose constructor
 * requires a persisted instance record.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\aiprovider_datacurso\abstract_processor::class)]
final class process_generate_text_errors_test extends \advanced_testcase {
    /** @var provider The provider instance under test. */
    private provider $provider;

    /**
     * Seed an enabled provider instance with a license key.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        global $DB;
        $manager = new \core_ai\manager($DB);
        $this->provider = $manager->create_provider_instance(
            classname: provider::class,
            name: 'test',
            enabled: true,
            config: ['licensekey' => 'test-key'],
        );

        // Resolve the region of the licence beforehand, so building the client never asks the real shop.
        set_config(\aiprovider_datacurso\local\license_region::REGION, '0', 'aiprovider_datacurso');
        set_config(
            \aiprovider_datacurso\local\license_region::FINGERPRINT,
            \aiprovider_datacurso\local\license_region::fingerprint(),
            'aiprovider_datacurso'
        );
        set_config(\aiprovider_datacurso\local\license_region::CHECKED, time(), 'aiprovider_datacurso');
    }

    /**
     * Install a Guzzle mock client (via core DI) that returns the queued responses.
     *
     * @param array $responses Queue of Response/exception objects for the MockHandler.
     */
    private function set_mock_http(array $responses): void {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
    }

    /**
     * Build a testable processor for a fixed prompt.
     *
     * @return process_generate_text
     */
    private function make_processor(): process_generate_text {
        $action = new generate_text(contextid: 1, userid: 1, prompttext: 'hi');
        return new process_generate_text($this->provider, $action);
    }

    /**
     * A 403 credit exhaustion rejection surfaces the actionable localized message.
     */
    public function test_403_insufficient_credits_is_actionable(): void {
        $this->set_mock_http([
            new Response(403, [], json_encode(['detail' => 'tokens_not_sufficient'])),
        ]);

        $response = $this->make_processor()->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(get_string('notenoughtokens', 'aiprovider_datacurso'), $response->get_errormessage());
        $this->assertStringNotContainsString('tokens_not_sufficient', $response->get_errormessage());
    }

    /**
     * A 403 license rejection surfaces the actionable localized message.
     */
    public function test_403_license_not_allowed_is_actionable(): void {
        $this->set_mock_http([
            new Response(403, [], json_encode(['detail' => 'license_not_allowed'])),
        ]);

        $response = $this->make_processor()->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(get_string('license_not_allowed', 'aiprovider_datacurso'), $response->get_errormessage());
        $this->assertStringNotContainsString('license_not_allowed', $response->get_errormessage());
    }

    /**
     * A generic service error must not leak the upstream detail to the end user.
     *
     * The localized httperror string is returned instead, and the developer debugging channel
     * gets the status and the size of the upstream body only.
     */
    public function test_generic_service_error_is_sanitized(): void {
        $this->set_mock_http([
            new Response(500, [], 'boom'),
        ]);

        $response = $this->make_processor()->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(500, $response->get_errorcode());
        $this->assertSame(get_string('httperror', 'aiprovider_datacurso', 500), $response->get_errormessage());
        $this->assertStringNotContainsString('boom', $response->get_errormessage());

        // AIP-PRIV-002: the developer output carries the status and the body size, never the body.
        $debugmessages = $this->getDebuggingMessages();
        $this->assertDebuggingCalledCount(1);
        $this->assertStringNotContainsString('boom', $debugmessages[0]->message);
        $this->assertStringContainsString('HTTP 500 (4 bytes)', $debugmessages[0]->message);
    }

    /**
     * A non-JSON error body (e.g. a gateway HTML page) is never echoed to the end user.
     */
    public function test_non_json_error_body_is_not_surfaced(): void {
        $this->set_mock_http([
            new Response(502, ['Content-Type' => 'text/html'], '<html>gateway secret</html>'),
        ]);

        $response = $this->make_processor()->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(502, $response->get_errorcode());
        $this->assertSame(get_string('httperror', 'aiprovider_datacurso', 502), $response->get_errormessage());
        $this->assertStringNotContainsString('gateway secret', $response->get_errormessage());
        $this->assertStringNotContainsString('<html>', $response->get_errormessage());

        $debugmessages = $this->getDebuggingMessages();
        $this->assertDebuggingCalledCount(1);
        $this->assertStringNotContainsString('gateway secret', $debugmessages[0]->message);
        $bodysize = strlen('<html>gateway secret</html>');
        $this->assertStringContainsString('HTTP 502 (' . $bodysize . ' bytes)', $debugmessages[0]->message);
    }

    /**
     * A network exception is caught and surfaced with a code and a localized message only.
     *
     * The raw transport message (which may contain hostnames) is confined to debugging output.
     */
    public function test_network_error_is_sanitized(): void {
        $this->set_mock_http([
            new ConnectException('down', new GuzzleRequest('POST', 'https://example.invalid/provider/chat/completions')),
        ]);

        $response = $this->make_processor()->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(500, $response->get_errorcode());
        $this->assertSame(get_string('serviceunavailable', 'aiprovider_datacurso'), $response->get_errormessage());
        $this->assertStringNotContainsString('down', $response->get_errormessage());

        $debugmessages = $this->getDebuggingMessages();
        $this->assertDebuggingCalledCount(1);
        $this->assertStringContainsString('down', $debugmessages[0]->message);
    }

    /**
     * A reset time far in the future is not shown as a retry time.
     */
    public function test_rate_limit_error_ignores_an_out_of_range_reset_time(): void {
        $this->set_mock_http([
            new Response(403, [], '{"detail":"rate_limit_exceeded","reset_at":99999999999}'),
        ]);

        $response = $this->make_processor()->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertStringContainsString('usage limit', $response->get_errormessage());
        $this->assertStringNotContainsString(
            \aiprovider_datacurso\local\reset_time::format(99999999999),
            $response->get_errormessage()
        );
    }

    /**
     * A 429 of the service for the request limit is reported as a 403 with the message of the limit.
     */
    public function test_429_request_limit_gives_the_message_of_the_limit(): void {
        $resetat = time() + 3600;
        $this->set_mock_http([
            new Response(429, [], json_encode(['detail' => 'request_limit_exceeded', 'reset_at' => $resetat])),
        ]);

        $response = $this->make_processor()->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(
            (new \aiprovider_datacurso\local\request_limit_exceeded($resetat))->getMessage(),
            $response->get_errormessage()
        );
    }

    /**
     * A 429 of the service for a request already running gives the message of the request in progress.
     */
    public function test_429_request_in_progress_gives_its_message(): void {
        $resetat = time() + 5;
        $this->set_mock_http([
            new Response(429, [], json_encode(['detail' => 'request_in_progress', 'reset_at' => $resetat])),
        ]);

        $response = $this->make_processor()->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(
            (new \aiprovider_datacurso\local\request_in_progress($resetat))->getMessage(),
            $response->get_errormessage()
        );
    }
}
