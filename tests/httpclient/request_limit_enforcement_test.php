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
use aiprovider_datacurso\local\request_limit_exceeded;
use aiprovider_datacurso\local\request_limiter;
use core_ai\aiactions\generate_text;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_curl.php');

/**
 * Tests that the request limit is enforced before a request leaves Moodle, on both outbound paths.
 *
 * The path used by the plugins (datacurso_api_base, over cURL) and the path of the core AI actions
 * (abstract_processor, over Guzzle) must refuse with the rate limit message and send nothing.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\httpclient\datacurso_api_base
 * @covers \aiprovider_datacurso\abstract_processor
 */
final class request_limit_enforcement_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
    }

    /**
     * Build a plugin client whose transport is the given fake cURL wrapper.
     *
     * @param fake_curl $curl Transport double.
     * @param string|null $component Frankenstyle name of the plugin the client acts for.
     * @return datacurso_api_base
     */
    private function make_client(fake_curl $curl, ?string $component = null): datacurso_api_base {
        return new class ('https://example.invalid', 'test-key', $curl, $component) extends datacurso_api_base {
            /**
             * Constructor.
             *
             * @param string $baseurl Base URL.
             * @param string $licensekey License key.
             * @param fake_curl $fakecurl Transport double.
             * @param string|null $component Plugin the client acts for.
             */
            public function __construct(
                string $baseurl,
                string $licensekey,
                /** @var fake_curl Transport double. */
                private fake_curl $fakecurl,
                ?string $component
            ) {
                parent::__construct($baseurl, $licensekey, $component);
            }

            #[\Override]
            protected function create_curl(): \curl {
                return $this->fakecurl;
            }
        };
    }

    /**
     * Requests of a plugin go out up to the limit; the next one is refused with the rate limit message, sending nothing.
     */
    public function test_plugin_client_refuses_after_the_limit_without_calling_the_service(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        limit_settings::save_request_settings('local_socialcert', true, 2, 1, 'days');

        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $client = $this->make_client($curl);

        $this->assertSame(['ok' => true], $client->request('POST', '/certificate/generate', ['prompt' => 'a']));
        $this->assertSame(['ok' => true], $client->request('POST', '/certificate/generate', ['prompt' => 'b']));
        $this->assertCount(2, $curl->calls);

        try {
            $client->request('POST', '/certificate/generate', ['prompt' => 'c']);
            $this->fail('The third request must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_ratelimit_exceeded', $e->errorcode);
            $this->assertSame('aiprovider_datacurso', $e->module);
            $this->assertStringContainsString(userdate(time(), '%Y'), $e->getMessage());
        }
        $this->assertCount(2, $curl->calls, 'A refused request must not reach the transport.');
    }

    /**
     * With nothing configured the limit applies: the request after the documented limit is refused and never reaches the
     * transport.
     */
    public function test_default_limit_refuses_the_next_request_before_the_client_is_called(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertFalse(get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_enable'));

        $curl = new fake_curl();
        foreach (range(1, 5) as $unused) {
            $curl->enqueue('{"ok":true}');
        }
        $client = $this->make_client($curl);
        foreach (range(1, 5) as $unused) {
            $this->assertSame(['ok' => true], $client->request('POST', '/certificate/answer', []));
        }

        try {
            $client->request('POST', '/certificate/answer', []);
            $this->fail('The sixth request must be refused.');
        } catch (request_limit_exceeded $e) {
            $this->assertSame('error_ratelimit_exceeded', $e->errorcode);
            $this->assertGreaterThan(time(), $e->resetat);
        }
        $this->assertCount(5, $curl->calls, 'The refused request must not reach the transport.');
    }

    /**
     * Course Creator AI counts the start of a course only, and its activities and Smart Rules AI have counters of their
     * own although they share the `/activity/` routes.
     */
    public function test_flows_and_the_shared_activity_routes_are_counted_by_caller(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        limit_settings::save_request_settings('local_coursegen', true, 1, 1, 'days');
        limit_settings::save_request_settings('local_coursegen_activity', true, 1, 1, 'days');
        limit_settings::save_request_settings('local_coursedynamicrules', true, 1, 1, 'days');

        $curl = new fake_curl();
        foreach (range(1, 12) as $unused) {
            $curl->enqueue('{"ok":true}');
        }
        $coursegen = $this->make_client($curl, 'local_coursegen');
        $rules = $this->make_client($curl, 'local_coursedynamicrules');

        $coursegen->request('POST', '/course/init', []);
        $coursegen->request('POST', '/activity/init', []);
        $rules->request('POST', '/activity/init', []);
        // Reads, polls and feedback of started flows never consume.
        foreach (['/course/state/1', '/course/result/1', '/course/feedback'] as $path) {
            $coursegen->request('POST', $path, []);
        }
        $coursegen->request('POST', '/activity/feedback', []);
        $rules->request('POST', '/activity/result/1', []);
        $this->assertCount(8, $curl->calls);

        foreach ([[$coursegen, '/course/init'], [$coursegen, '/activity/init'], [$rules, '/activity/init']] as [$client, $path]) {
            try {
                $client->request('POST', $path, []);
                $this->fail("A second $path must be refused.");
            } catch (request_limit_exceeded $e) {
                $this->assertSame('error_ratelimit_exceeded', $e->errorcode);
            }
        }
        $this->assertCount(8, $curl->calls);
    }

    /**
     * A privacy request goes out even when the service limit is exhausted: a deletion is never blocked.
     */
    public function test_a_privacy_request_is_never_refused(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        limit_settings::save_request_settings('local_coursegen', true, 1, 1, 'days');
        $curl = new fake_curl();
        foreach (range(1, 4) as $unused) {
            $curl->enqueue('{"ok":true}');
        }
        $client = $this->make_client($curl, 'local_coursegen');
        $client->request('POST', '/course/init', []);

        $client->request('POST', '/privacy/delete', []);
        $client->request('POST', '/privacy/delete', []);
        $client->request('POST', '/privacy/export', []);
        $this->assertCount(4, $curl->calls);
    }

    /**
     * A plugin can mark the rounds that follow a counted request; they pass and cost nothing. The mark is only honoured
     * after something was counted.
     */
    public function test_a_marked_follow_up_does_not_consume(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        limit_settings::save_request_settings('local_jedomi', true, 1, 1, 'days');
        $curl = new fake_curl();
        foreach (range(1, 5) as $unused) {
            $curl->enqueue('{"ok":true}');
        }
        $client = $this->make_client($curl);

        $client->mark_follow_up_of_counted_flow();
        $client->request('POST', '/jedomi/v1/chat/completions', []);
        $client->request('POST', '/jedomi/v1/chat/completions', []);
        $client->request('POST', '/jedomi/v1/chat/completions', []);
        $this->assertCount(3, $curl->calls);

        $client->mark_follow_up_of_counted_flow(false);
        $this->expectException(request_limit_exceeded::class);
        $client->request('POST', '/jedomi/v1/chat/completions', []);
    }

    /**
     * The refusal uses the same message as the one the service gives when its credit limit is exceeded.
     */
    public function test_plugin_client_refusal_has_the_same_shape_as_the_service_refusal(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        limit_settings::save_request_settings('local_socialcert', true, 1, 1, 'days');
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = $this->make_client($curl);
        $client->request('POST', '/certificate/generate', []);

        $row = $DB->get_record('aiprovider_datacurso_reqlimit', ['userid' => $user->id]);
        $resetat = (int) $row->windowstart + DAYSECS;

        try {
            $client->request('POST', '/certificate/generate', []);
            $this->fail('Refusal expected.');
        } catch (\moodle_exception $e) {
            $this->assertSame(request_limiter::get_refusal_message($resetat), $e->getMessage());
        }
    }

    /**
     * Another service, another user and a request without a user are not affected.
     */
    public function test_plugin_client_limits_per_user_and_service_only(): void {
        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();
        limit_settings::save_request_settings('local_socialcert', true, 1, 1, 'days');
        $curl = new fake_curl();
        foreach (range(1, 5) as $unused) {
            $curl->enqueue('{"ok":true}');
        }
        $client = $this->make_client($curl);

        $this->setUser($first);
        $client->request('POST', '/certificate/generate', []);
        // Another service is not limited.
        $client->request('POST', '/forum/summary', []);
        $this->setUser($second);
        $client->request('POST', '/certificate/generate', []);
        // Without a user nothing is limited.
        $this->setUser(null);
        $client->request('POST', '/certificate/generate', []);
        $client->request('POST', '/certificate/generate', []);

        $this->assertCount(5, $curl->calls);
    }

    /**
     * The raw calls (binary answers) are limited like the JSON ones.
     */
    public function test_the_raw_path_is_limited_too(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        limit_settings::save_request_settings('local_socialcert', true, 1, 1, 'days');
        $curl = new fake_curl();
        $curl->enqueue('RAW');
        $client = $this->make_client($curl);

        $this->assertSame('RAW', $client->request_raw('POST', '/certificate/export', []));
        try {
            $client->request_raw('POST', '/certificate/export', []);
            $this->fail('The second raw request must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_ratelimit_exceeded', $e->errorcode);
        }
        $this->assertCount(1, $curl->calls);
    }

    /**
     * Install a Guzzle mock client that counts the requests that actually go out.
     *
     * @param array $responses Queue of responses.
     * @param int $sent Counter of requests sent, set by reference.
     */
    private function set_mock_http(array $responses, int &$sent): void {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::tap(function (RequestInterface $request) use (&$sent): void {
            $sent++;
        }));
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
    }

    /**
     * A successful answer of the text generation service (a new one each time: its body is read once).
     *
     * @return Response
     */
    private function ok_response(): Response {
        return new Response(200, [], json_encode([
            'choices' => [['message' => ['content' => 'HELLO'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]));
    }

    /**
     * Build a text processor for the current user with a fixed endpoint.
     *
     * @return \aiprovider_datacurso\process_generate_text
     */
    private function make_processor(): \aiprovider_datacurso\process_generate_text {
        global $USER;
        $action = new generate_text(\context_system::instance()->id, (int) $USER->id, 'hi');
        return new class (new \aiprovider_datacurso\provider(), $action) extends \aiprovider_datacurso\process_generate_text {
            #[\Override]
            protected function get_endpoint(): UriInterface {
                return new Uri('https://example.invalid/provider/chat/completions');
            }
        };
    }

    /**
     * The core AI actions are refused after the limit, without sending the request, and the user gets the limit
     * message with the moment to try again.
     */
    public function test_processor_refuses_after_the_limit_without_sending(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        limit_settings::save_request_settings('aiprovider_datacurso', true, 1, 1, 'days');
        $sent = 0;
        $this->set_mock_http([$this->ok_response(), $this->ok_response()], $sent);

        $first = $this->make_processor()->process();
        $this->assertTrue($first->get_success());
        $this->assertSame(1, $sent);

        $second = $this->make_processor()->process();
        $this->assertFalse($second->get_success());
        $this->assertSame(403, $second->get_errorcode());
        $this->assertStringContainsString('exceeded', $second->get_errormessage());
        $this->assertStringContainsString(userdate(time() + DAYSECS, '%Y'), $second->get_errormessage());
        $this->assertSame(1, $sent, 'A refused request must not be sent.');
    }

    /**
     * With nothing configured the core AI actions are limited by the documented default (10 an hour), and an explicit
     * "off" lifts it.
     */
    public function test_processor_uses_the_default_limit_and_honours_an_explicit_off(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $sent = 0;
        $this->set_mock_http(array_map(fn() => $this->ok_response(), range(1, 20)), $sent);

        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue($this->make_processor()->process()->get_success());
        }
        $this->assertSame(10, $sent);
        $refused = $this->make_processor()->process();
        $this->assertFalse($refused->get_success());
        $this->assertSame(403, $refused->get_errorcode());
        $this->assertSame(10, $sent, 'The request after the default limit must not be sent.');

        limit_settings::save_request_settings('aiprovider_datacurso', false, 10, 1, 'hours');
        $this->assertTrue($this->make_processor()->process()->get_success());
        $this->assertSame(11, $sent);
    }

    /**
     * A service whose limit the administrator turned off is not limited on either path.
     */
    public function test_an_explicit_off_is_not_limited_on_either_path(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        limit_settings::save_request_settings('local_coursegen', false, 1, 1, 'days');
        $curl = new fake_curl();
        foreach (range(1, 3) as $unused) {
            $curl->enqueue('{"ok":true}');
        }
        $client = $this->make_client($curl, 'local_coursegen');
        $client->request('POST', '/course/init', []);
        $client->request('POST', '/course/init', []);
        $client->request('POST', '/course/init', []);
        $this->assertCount(3, $curl->calls);
    }
}
