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

/**
 * Tests for the text generation processor.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace aiprovider_datacurso;

use core_ai\aiactions\generate_text;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Tests for the text generation processor.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\process_generate_text
 */
final class process_generate_text_test extends \advanced_testcase {
    /** @var string|null Captured outgoing request body. */
    private ?string $capturedbody = null;

    /**
     * Install a Guzzle mock client (via core DI) that returns the queued responses and
     * captures the outgoing request body.
     *
     * @param array $responses Queue of Response/exception objects for the MockHandler.
     */
    private function set_mock_http(array $responses): void {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->capturedbody = (string) $request->getBody();
        }));
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
    }

    /**
     * Build a testable processor for a given prompt.
     *
     * The processor is an anonymous subclass returning a fixed endpoint, avoiding any
     * network at construction, and exposing the protected success parser for unit testing.
     *
     * @param string $prompt
     * @return process_generate_text
     */
    private function make_processor(string $prompt): process_generate_text {
        global $USER;
        $action = new generate_text(\context_system::instance()->id, (int) $USER->id, $prompt);
        return new class (new provider(), $action) extends process_generate_text {
            #[\Override]
            protected function get_endpoint(): UriInterface {
                return new Uri('https://example.invalid/provider/chat/completions');
            }

            /**
             * Public wrapper over the protected success parser, for direct unit testing.
             *
             * @param ResponseInterface $response
             * @return array
             */
            public function expose_handle_api_success(ResponseInterface $response): array {
                return $this->handle_api_success($response);
            }
        };
    }

    /**
     * A valid response with content yields the generated text and finish reason.
     *
     * MDL-UNIT-009: parsing of the text generation response (valid body).
     */
    public function test_parse_valid_response(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $response = new Response(200, [], json_encode([
            'id' => 'x',
            'system_fingerprint' => 'fp',
            'choices' => [['message' => ['content' => 'HELLO'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]));

        $result = $this->make_processor('hi')->expose_handle_api_success($response);

        $this->assertTrue($result['success']);
        $this->assertSame('HELLO', $result['generatedcontent']);
        $this->assertSame('stop', $result['finishreason']);
    }

    /**
     * An empty / content-less body yields the invalid-response error.
     *
     * MDL-UNIT-009: parsing of the text generation response (empty body).
     */
    public function test_parse_empty_response(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $response = new Response(200, [], json_encode([]));

        $result = $this->make_processor('hi')->expose_handle_api_success($response);

        $this->assertFalse($result['success']);
        $this->assertSame(get_string('responseinvalidai', 'aiprovider_datacurso'), $result['error']);
    }

    /**
     * A 403 rate-limit rejection surfaces a localized retry message.
     *
     * MDL-UNIT-011: error handling (rate limit exceeded).
     */
    public function test_rate_limit_error_is_localized(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->set_mock_http([
            new Response(403, [], json_encode(['detail' => 'rate_limit_exceeded', 'reset_at' => time() + 3600])),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertStringContainsString('exceeded', $response->get_errormessage());
    }

    /**
     * A reset time far in the future is not shown as a retry time.
     */
    public function test_rate_limit_error_ignores_an_out_of_range_reset_time(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->set_mock_http([
            new Response(403, [], '{"detail":"rate_limit_exceeded","reset_at":99999999999}'),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertStringNotContainsString(
            userdate(99999999999, get_string('strftimedatetime', 'langconfig')),
            $response->get_errormessage()
        );
    }

    /**
     * A 429 of the service for the request limit gives the same message as the limit counted on the site.
     */
    public function test_429_request_limit_gives_the_message_of_the_site_limit(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $resetat = time() + 3600;

        $this->set_mock_http([
            new Response(429, [], json_encode(['detail' => 'request_limit_exceeded', 'reset_at' => $resetat])),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(
            (new \aiprovider_datacurso\local\request_limit_exceeded($resetat))->getMessage(),
            $response->get_errormessage()
        );
    }

    /**
     * A 429 of the service for a request already running gives the message of the in-flight turn of the site.
     */
    public function test_429_request_in_progress_gives_the_message_of_the_site_turn(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $resetat = time() + 5;

        $this->set_mock_http([
            new Response(429, [], json_encode(['detail' => 'request_in_progress', 'reset_at' => $resetat])),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(
            (new \aiprovider_datacurso\local\request_in_progress($resetat))->getMessage(),
            $response->get_errormessage()
        );
    }

    /**
     * A 403 credit exhaustion rejection surfaces the actionable localized message.
     *
     * MDL-UNIT-011: error handling (insufficient credits).
     */
    public function test_403_insufficient_credits_is_actionable(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->set_mock_http([
            new Response(403, [], json_encode(['detail' => 'tokens_not_sufficient'])),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(get_string('notenoughtokens', 'aiprovider_datacurso'), $response->get_errormessage());
        $this->assertStringNotContainsString('tokens_not_sufficient', $response->get_errormessage());
    }

    /**
     * A 403 license rejection surfaces the actionable localized message.
     *
     * MDL-UNIT-011: error handling (license not allowed).
     */
    public function test_403_license_not_allowed_is_actionable(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->set_mock_http([
            new Response(403, [], json_encode(['detail' => 'license_not_allowed'])),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(403, $response->get_errorcode());
        $this->assertSame(get_string('license_not_allowed', 'aiprovider_datacurso'), $response->get_errormessage());
        $this->assertStringNotContainsString('license_not_allowed', $response->get_errormessage());
    }

    /**
     * A generic service error must not leak the upstream detail to the end user.
     *
     * The localized httperror string is returned instead, and the upstream body reaches nobody:
     * the developer debugging channel only gets the status and the body size (AIP-PRIV-002).
     *
     * MDL-UNIT-011: error handling (generic service error).
     */
    public function test_generic_service_error_is_sanitized(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->set_mock_http([
            new Response(500, [], json_encode(['error' => ['message' => 'boom']])),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(500, $response->get_errorcode());
        $this->assertSame(get_string('httperror', 'aiprovider_datacurso', 500), $response->get_errormessage());
        $this->assertStringNotContainsString('boom', $response->get_errormessage());

        $debugmessages = $this->getDebuggingMessages();
        $this->assertDebuggingCalledCount(1);
        $this->assertStringNotContainsString('boom', $debugmessages[0]->message);
        $this->assertStringContainsString('500', $debugmessages[0]->message);
    }

    /**
     * A non-JSON error body (e.g. a gateway HTML page) is never echoed to the end user.
     *
     * MDL-UNIT-011: error handling (non-JSON upstream body).
     */
    public function test_non_json_error_body_is_not_surfaced(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->set_mock_http([
            new Response(502, ['Content-Type' => 'text/html'], '<html>gateway secret</html>'),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(502, $response->get_errorcode());
        $this->assertSame(get_string('httperror', 'aiprovider_datacurso', 502), $response->get_errormessage());
        $this->assertStringNotContainsString('gateway secret', $response->get_errormessage());
        $this->assertStringNotContainsString('<html>', $response->get_errormessage());

        $debugmessages = $this->getDebuggingMessages();
        $this->assertDebuggingCalledCount(1);
        $this->assertStringNotContainsString('gateway secret', $debugmessages[0]->message);
        $this->assertStringContainsString('502', $debugmessages[0]->message);
    }

    /**
     * A network exception is caught and surfaced with a code and a localized message only.
     *
     * The raw transport message (which may contain hostnames) is confined to debugging output.
     *
     * MDL-UNIT-011: error handling (network failure).
     */
    public function test_network_error_is_sanitized(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // A real connection failure throws ConnectException (a sibling of RequestException, both
        // extending TransferException). The processor catches TransferException, so this proves the
        // connect failure is surfaced gracefully instead of bubbling up.
        $this->set_mock_http([
            new ConnectException('down', new GuzzleRequest('POST', 'https://example.invalid')),
        ]);

        $response = $this->make_processor('hi')->process();

        $this->assertFalse($response->get_success());
        $this->assertSame(500, $response->get_errorcode());
        $this->assertSame(get_string('serviceunavailable', 'aiprovider_datacurso'), $response->get_errormessage());
        $this->assertStringNotContainsString('down', $response->get_errormessage());

        $debugmessages = $this->getDebuggingMessages();
        $this->assertDebuggingCalledCount(1);
        $this->assertStringContainsString('down', $debugmessages[0]->message);
    }

    /**
     * The admin-configured system instruction must reach the payload.
     *
     * MDL-UNIT-012: [Pendiente:fail] the processor reads config key
     * 'action_generate_text_systeminstruction' while the admin form writes
     * 'action_generate_text_instruction', so the instruction never reaches the model.
     * This test asserts the correct behavior and is red by design until the defect is fixed.
     */
    public function test_configured_system_instruction_reaches_payload(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        // Key written by the provider admin settings form (provider::get_action_settings).
        set_config('action_generate_text_instruction', 'ADMIN_RULE', 'aiprovider_datacurso');

        $this->set_mock_http([
            new Response(200, [], json_encode([
                'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            ])),
        ]);

        $this->make_processor('Say hi')->process();

        $payload = json_decode((string) $this->capturedbody, true);
        $systemcontents = [];
        foreach ($payload['messages'] ?? [] as $message) {
            if (($message['role'] ?? '') === 'system') {
                $systemcontents[] = $message['content'];
            }
        }

        $this->assertContains('ADMIN_RULE', $systemcontents);
    }

    /**
     * The request body carries the system instruction then the user prompt, in order.
     *
     * API-CTR-002: [Pendiente:fail] payload ordering depends on the system-instruction defect
     * (see MDL-UNIT-012); the instruction arrives empty, so this test is red by design.
     */
    public function test_payload_has_system_then_user_message(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        set_config('action_generate_text_instruction', 'ADMIN_RULE', 'aiprovider_datacurso');

        $this->set_mock_http([
            new Response(200, [], json_encode([
                'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            ])),
        ]);

        $this->make_processor('Say hi')->process();

        $payload = json_decode((string) $this->capturedbody, true);
        $messages = $payload['messages'] ?? [];

        $this->assertSame('system', $messages[0]['role'] ?? null);
        $this->assertSame('ADMIN_RULE', $messages[0]['content'] ?? null);
        $this->assertSame('user', $messages[1]['role'] ?? null);
        $this->assertSame('Say hi', $messages[1]['content'] ?? null);
    }

    /**
     * The request body carries the site-scoped pseudonym of the user, never the raw Moodle id.
     *
     * AIP-PRIV-001 (partial): pseudonymous user identifier.
     */
    public function test_request_body_carries_pseudonymous_userid(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->set_mock_http([
            new Response(200, [], json_encode([
                'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            ])),
        ]);

        $this->make_processor('Say hi')->process();

        $payload = json_decode((string) $this->capturedbody, true);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $payload['userid']);
        $this->assertSame(\aiprovider_datacurso\local\outbound_privacy::pseudonymise_userid($user->id), $payload['userid']);
        $this->assertNotSame((string) $user->id, $payload['userid']);
    }

    /**
     * The developer debugging output of a failed call carries the HTTP status and the body size
     * only, never the remote body, which may contain prompts or upstream internals.
     *
     * AIP-PRIV-002: error logging without the remote body.
     */
    public function test_error_debugging_omits_remote_body(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $body = json_encode(['error' => 'upstream-secret-marker: the prompt was "Say hi"']);
        $this->set_mock_http([new Response(500, [], $body)]);

        $this->make_processor('Say hi')->process();

        $debugmessages = $this->getDebuggingMessages();
        $this->assertDebuggingCalledCount(1);
        $this->assertStringNotContainsString('upstream-secret-marker', $debugmessages[0]->message);
        $this->assertStringContainsString('500', $debugmessages[0]->message);
        $this->assertStringContainsString(strlen($body) . ' bytes', $debugmessages[0]->message);
    }
}
