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

use aiprovider_datacurso\local\limit_settings;
use aiprovider_datacurso\local\site_config_secret;
use core_ai\aiactions\generate_text;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
require_once(__DIR__ . '/../fixtures/fake_transport_client.php');

/**
 * Both outbound paths sign the exact request they send.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\httpclient\datacurso_api_base
 * @covers     \aiprovider_datacurso\httpclient\site_config_client
 * @covers     \aiprovider_datacurso\abstract_processor
 */
final class request_signing_test extends \advanced_testcase {
    /** @var string Signing secret of the site used by the tests. */
    private const SECRET = 'a3f1c0de5b7a49e8b2d64f10c9e87a5d3b6c1f204e8d97ab5c3e1f0a2d4b6c8e';

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
        set_config(site_config_secret::SECRET, self::SECRET, 'aiprovider_datacurso');
        $this->setUser($this->getDataGenerator()->create_user());
    }

    /**
     * Value of a header in the list of header lines given to cURL.
     *
     * @param array $lines Header lines ("Name: value").
     * @param string $name Header name.
     * @return string|null
     */
    private function header_of(array $lines, string $name): ?string {
        foreach ($lines as $line) {
            if (str_starts_with($line, $name . ': ')) {
                return substr($line, strlen($name) + 2);
            }
        }
        return null;
    }

    /**
     * Verify a token like the token manager does.
     *
     * @param string $token Compact JWT.
     * @return array Claims.
     */
    private function decode(string $token): array {
        return (array) JWT::decode($token, new Key(self::SECRET, 'HS256'));
    }

    /**
     * A POST of a plugin is signed over the exact JSON bytes that cURL sends.
     */
    public function test_a_plugin_post_is_signed_over_the_exact_body(): void {
        \aiprovider_datacurso\site_licence_helper::set_instance_config([
            'ratelimit_local_socialcert_enable' => 1,
            'ratelimit_local_socialcert_limit' => 250,
            'ratelimit_local_socialcert_window_value' => 1,
            'ratelimit_local_socialcert_window_unit' => 'hours',
        ]);
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = new fake_transport_client($curl, 'local_socialcert');

        $client->request('POST', '/certificate/answer', ['question' => 'héllo / wörld']);

        $call = $curl->calls[0];
        $lines = $call['options']['CURLOPT_HTTPHEADER'];
        $claims = $this->decode($this->header_of($lines, 'X-Datacurso-Token'));
        $sent = json_decode($call['params'], true);

        $this->assertIsString($call['params']);
        $this->assertSame(hash('sha256', $call['params']), $claims['bh']);
        $this->assertSame('POST', $claims['m']);
        $this->assertSame('/certificate/answer', $claims['p']);
        $this->assertSame('local_socialcert', $claims['cmp']);
        $this->assertSame($sent['site_id'], $claims['iss']);
        $this->assertSame($sent['userid'], $claims['sub']);
        $this->assertSame(hash('sha256', 'test-key'), $claims['lh']);
        $this->assertSame(
            hash('sha256', implode('|', [
                $this->header_of($lines, 'X-RateLimit-Enable'),
                $this->header_of($lines, 'X-RateLimit-Limit'),
                $this->header_of($lines, 'X-RateLimit-WindowSeconds'),
                $this->header_of($lines, 'X-RateLimit-MaxPerAction'),
            ])),
            $claims['rl']
        );
        $this->assertSame($claims['jti'], $this->header_of($lines, 'X-Request-Id'));
    }

    /**
     * The path of the claim is the path of the URL really called, prefix and query included.
     */
    public function test_a_get_is_signed_with_its_query_and_the_prefix_of_the_base_url(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = new fake_transport_client($curl, 'local_coursegen', 'https://example.invalid/api/v1');

        $client->request('GET', '/course/status', ['id' => 'a b', 'n' => 2]);

        $lines = $curl->calls[0]['options']['CURLOPT_HTTPHEADER'];
        $claims = $this->decode($this->header_of($lines, 'X-Datacurso-Token'));
        $this->assertSame('GET', $claims['m']);
        $this->assertSame('/api/v1/course/status?id=a+b&n=2', $claims['p']);
        $this->assertSame(hash('sha256', ''), $claims['bh']);
    }

    /**
     * Privacy routes are signed too: the services check every request.
     */
    public function test_a_privacy_route_is_signed_without_limit_headers(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"deleted":true}');
        $client = new fake_transport_client($curl, 'local_socialcert');

        $client->request('POST', '/privacy/delete', ['userid' => 'abc']);

        $lines = $curl->calls[0]['options']['CURLOPT_HTTPHEADER'];
        $claims = $this->decode($this->header_of($lines, 'X-Datacurso-Token'));
        $this->assertSame('', $claims['rl']);
        $this->assertSame(json_decode($curl->calls[0]['params'], true)['userid'], $claims['sub']);
        $this->assertNotSame('', $claims['sub']);
    }

    /**
     * What the client sends in X-Service-Id and X-Follow-Up-Of is what its token signs, on every round of a flow.
     */
    public function test_the_service_and_follow_up_sent_are_the_ones_signed(): void {
        $curl = new fake_curl();
        foreach ([1, 2, 3] as $unused) {
            $curl->enqueue('{"ok":true}');
        }
        $client = new fake_transport_client($curl, 'local_jedomi');

        $client->request('POST', '/provider/chat/completions', []);
        $client->set_service_id('local_jedomi')->request('POST', '/provider/chat/completions', []);
        $first = $client->get_last_request();
        $client->mark_follow_up_of($first)->request('POST', '/provider/chat/completions', []);

        foreach ($curl->calls as $call) {
            $lines = $call['options']['CURLOPT_HTTPHEADER'];
            $claims = $this->decode($this->header_of($lines, 'X-Datacurso-Token'));
            $this->assertSame(2, $claims['ver']);
            $this->assertSame((string) $this->header_of($lines, 'X-Service-Id'), $claims['svc']);
            $this->assertSame((string) $this->header_of($lines, 'X-Follow-Up-Of'), $claims['fu']);
        }
        $followup = $this->header_of($curl->calls[2]['options']['CURLOPT_HTTPHEADER'], 'X-Follow-Up-Of');
        $this->assertSame($first['requestid'], $followup);
    }

    /**
     * A value ending in a line break would split the headers: it is not sent.
     */
    public function test_a_service_id_with_a_trailing_line_break_is_not_sent(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = new fake_transport_client($curl, 'local_jedomi');

        $client->set_service_id("local_jedomi\n")->request('POST', '/provider/chat/completions', []);

        $this->assertNull($this->header_of($curl->calls[0]['options']['CURLOPT_HTTPHEADER'], 'X-Service-Id'));
    }

    /**
     * A site that has no secret yet still identifies each request but sends no token.
     */
    public function test_a_site_without_a_secret_sends_no_token(): void {
        unset_config(site_config_secret::SECRET, 'aiprovider_datacurso');
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = new fake_transport_client($curl, 'local_socialcert');

        $client->request('POST', '/certificate/answer', []);

        $lines = $curl->calls[0]['options']['CURLOPT_HTTPHEADER'];
        $this->assertNull($this->header_of($lines, 'X-Datacurso-Token'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->header_of($lines, 'X-Request-Id'));
    }

    /**
     * The registration of the site is signed by its own HMAC, not by the token.
     */
    public function test_the_site_registration_carries_no_token(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = new class ('https://example.invalid', 'test-key', self::SECRET, $curl) extends site_config_client {
            /** @var fake_curl Transport double. */
            private fake_curl $fakecurl;

            /**
             * Constructor.
             *
             * @param string $baseurl Base URL.
             * @param string $licensekey License key.
             * @param string $secret Signing secret.
             * @param fake_curl $fakecurl Transport double.
             */
            public function __construct(string $baseurl, string $licensekey, string $secret, fake_curl $fakecurl) {
                parent::__construct($baseurl, $licensekey, $secret);
                $this->fakecurl = $fakecurl;
            }

            #[\Override]
            protected function create_curl(): \curl {
                return $this->fakecurl;
            }
        };

        $client->register(['limits' => []]);

        $lines = $curl->calls[0]['options']['CURLOPT_HTTPHEADER'];
        $this->assertNull($this->header_of($lines, 'X-Datacurso-Token'));
        $this->assertNotNull($this->header_of($lines, 'X-Config-Signature'));
    }

    /**
     * The core AI processors sign the exact bytes they send, and the credit limit headers they send.
     */
    public function test_a_processor_request_is_signed_over_the_exact_body(): void {
        global $USER;
        limit_settings::save_credit_settings('aiprovider_datacurso', true, 300, 1, 'hours', []);
        $captured = null;
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], '{"choices":[{"message":{"content":"ok"}}]}')]));
        $stack->push(Middleware::tap(function (RequestInterface $request) use (&$captured): void {
            $captured = $request;
        }));
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
        $action = new generate_text(\context_system::instance()->id, (int) $USER->id, 'héllo');
        $provider = \aiprovider_datacurso\site_licence_helper::get_provider();
        $processor = new class ($provider, $action) extends \aiprovider_datacurso\process_generate_text {
            #[\Override]
            protected function get_endpoint(): UriInterface {
                return new Uri('https://example.invalid/provider/chat/completions');
            }
        };

        $processor->process();
        $this->resetDebugging();

        $this->assertNotNull($captured);
        $body = (string) $captured->getBody();
        $claims = $this->decode($captured->getHeaderLine('X-Datacurso-Token'));
        $sent = json_decode($body, true);
        $this->assertSame(hash('sha256', $body), $claims['bh']);
        $this->assertSame('POST', $claims['m']);
        $this->assertSame('/provider/chat/completions', $claims['p']);
        $this->assertSame('aiprovider_datacurso', $claims['cmp']);
        $this->assertSame($captured->getHeaderLine('X-Site-Id'), $claims['iss']);
        $this->assertSame($sent['userid'], $claims['sub']);
        $this->assertSame(
            hash('sha256', implode('|', [
                $captured->getHeaderLine('X-RateLimit-Enable'),
                $captured->getHeaderLine('X-RateLimit-Limit'),
                $captured->getHeaderLine('X-RateLimit-WindowSeconds'),
                $captured->getHeaderLine('X-RateLimit-MaxPerAction'),
            ])),
            $claims['rl']
        );
        $this->assertNotSame('', $claims['rl']);
        $this->assertSame($claims['jti'], $captured->getHeaderLine('X-Request-Id'));
    }

    /**
     * A PUT with data sends the JSON it signs, with the JSON content type, never a multipart body signed as empty.
     */
    public function test_a_put_is_sent_and_signed_as_json(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = new fake_transport_client($curl, 'local_socialcert');

        $client->request('PUT', '/certificate/answer', ['question' => 'héllo']);

        $call = $curl->calls[0];
        $lines = $call['options']['CURLOPT_HTTPHEADER'];
        $claims = $this->decode($this->header_of($lines, 'X-Datacurso-Token'));
        $this->assertIsString($call['params']);
        $this->assertSame('héllo', json_decode($call['params'], true)['question']);
        $this->assertSame(hash('sha256', $call['params']), $claims['bh']);
        $this->assertSame('PUT', $claims['m']);
        $this->assertSame('application/json', $this->header_of($lines, 'Content-Type'));
    }

    /**
     * The first call of a flow carries no follow-up header, and the client says which request it was.
     */
    public function test_the_first_call_of_a_flow_is_identified_and_follows_nothing(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = new fake_transport_client($curl, 'local_jedomi');

        $client->request('POST', '/provider/chat/completions', ['messages' => []]);

        $lines = $curl->calls[0]['options']['CURLOPT_HTTPHEADER'];
        $claims = $this->decode($this->header_of($lines, 'X-Datacurso-Token'));
        $this->assertNull($this->header_of($lines, 'X-Follow-Up-Of'));
        $this->assertSame($claims['jti'], $client->get_last_request()['requestid']);
    }

    /**
     * A tool round, made by another client object, follows the first call: its own token, the id of the first one in
     * X-Follow-Up-Of and the same X-Service-Id.
     */
    public function test_a_tool_round_follows_the_first_call(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $first = new fake_transport_client($curl, 'local_jedomi');
        $first->set_service_id('local_jedomi');
        $first->request('POST', '/provider/chat/completions', ['messages' => []]);
        $flow = $first->get_last_request();

        $second = new fake_transport_client($curl, 'local_jedomi');
        $second->mark_follow_up_of($flow);
        $second->request('POST', '/provider/chat/completions', ['messages' => [1]]);

        $firstlines = $curl->calls[0]['options']['CURLOPT_HTTPHEADER'];
        $lines = $curl->calls[1]['options']['CURLOPT_HTTPHEADER'];
        $firstclaims = $this->decode($this->header_of($firstlines, 'X-Datacurso-Token'));
        $claims = $this->decode($this->header_of($lines, 'X-Datacurso-Token'));
        $this->assertNotSame($firstclaims['jti'], $claims['jti']);
        $this->assertSame($firstclaims['jti'], $this->header_of($lines, 'X-Follow-Up-Of'));
        $this->assertSame('local_jedomi', $this->header_of($lines, 'X-Service-Id'));
        $this->assertSame($claims['jti'], $this->header_of($lines, 'X-Request-Id'));
    }

    /**
     * With no signing secret the id to follow is the X-Request-Id of the first call.
     */
    public function test_an_unsigned_flow_follows_the_request_id(): void {
        unset_config(site_config_secret::SECRET, 'aiprovider_datacurso');
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $first = new fake_transport_client($curl, 'local_jedomi');
        $first->request('POST', '/provider/chat/completions', []);
        $second = new fake_transport_client($curl, 'local_jedomi');
        $second->mark_follow_up_of($first->get_last_request());
        $second->request('POST', '/provider/chat/completions', []);

        $this->assertSame(
            $this->header_of($curl->calls[0]['options']['CURLOPT_HTTPHEADER'], 'X-Request-Id'),
            $this->header_of($curl->calls[1]['options']['CURLOPT_HTTPHEADER'], 'X-Follow-Up-Of')
        );
        $this->assertNull($this->header_of($curl->calls[0]['options']['CURLOPT_HTTPHEADER'], 'X-Service-Id'));
    }

    /**
     * An identifier that could split a header is never sent, and null clears the mark.
     */
    public function test_a_hostile_follow_up_id_is_ignored_and_null_clears_the_mark(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $client = new fake_transport_client($curl, 'local_jedomi');

        $client->mark_follow_up_of(['requestid' => "abc\r\nX-Evil: 1", 'serviceid' => null]);
        $client->request('POST', '/provider/chat/completions', []);
        $client->mark_follow_up_of(['requestid' => str_repeat('a', 32), 'serviceid' => null]);
        $client->mark_follow_up_of(null);
        $client->request('POST', '/provider/chat/completions', []);

        $this->assertNull($this->header_of($curl->calls[0]['options']['CURLOPT_HTTPHEADER'], 'X-Follow-Up-Of'));
        $this->assertNull($this->header_of($curl->calls[1]['options']['CURLOPT_HTTPHEADER'], 'X-Follow-Up-Of'));
    }
}
