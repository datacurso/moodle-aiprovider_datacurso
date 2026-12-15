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

use aiprovider_datacurso\httpclient\datacurso_api_base;
use aiprovider_datacurso\local\limit_settings;
use aiprovider_datacurso\local\request_limiter;
use core_ai\aiactions\generate_image;
use core_ai\aiactions\generate_text;
use core_ai\aiactions\summarise_text;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * The Moodle core AI processors identify the site to the service, and give back a use a 429 refused.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\abstract_processor
 */
final class process_site_and_refund_test extends \advanced_testcase {
    /** @var RequestInterface|null Last request that left the processor. */
    private ?RequestInterface $captured = null;

    /** @var \stdClass User that makes the requests. */
    private \stdClass $user;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->user = $this->getDataGenerator()->create_user();
        $this->setUser($this->user);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
    }

    /**
     * Install a mock HTTP client that returns the answers and keeps the last request.
     *
     * @param Response[] $responses Answers, in order.
     */
    private function mock_http(array $responses): void {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::tap(function (RequestInterface $request): void {
            $this->captured = $request;
        }));
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => $stack]));
    }

    /**
     * Run an action through its real processor, with a fixed endpoint so nothing resolves a host.
     *
     * @param string $name Which action: text, image or summary.
     * @return \core_ai\aiactions\responses\response_base
     */
    private function run_action(string $name): \core_ai\aiactions\responses\response_base {
        $contextid = \context_system::instance()->id;
        $userid = (int) $this->user->id;
        $provider = new provider();
        if ($name === 'image') {
            $action = new generate_image($contextid, $userid, 'a cat', 'hd', 'square', 1, 'vivid');
            $processor = new class ($provider, $action) extends process_generate_image {
                #[\Override]
                protected function get_endpoint(): UriInterface {
                    return new Uri('https://example.invalid/provider/images/generations');
                }
            };
            return $processor->process();
        }
        if ($name === 'summary') {
            $action = new summarise_text($contextid, $userid, 'a long text');
            $processor = new class ($provider, $action) extends process_summarise_text {
                #[\Override]
                protected function get_endpoint(): UriInterface {
                    return new Uri('https://example.invalid/provider/chat/completions');
                }
            };
            return $processor->process();
        }
        $action = new generate_text($contextid, $userid, 'hello');
        $processor = new class ($provider, $action) extends process_generate_text {
            #[\Override]
            protected function get_endpoint(): UriInterface {
                return new Uri('https://example.invalid/provider/chat/completions');
            }
        };
        return $processor->process();
    }

    /**
     * Every processor tells the service which site makes the request, in the headers the plugins service reads for
     * calls whose body does not carry it (and never inside the body, which is forwarded to the model).
     *
     * @dataProvider actions_provider
     * @param string $name Which action.
     */
    public function test_the_request_carries_the_site_headers(string $name): void {
        global $CFG;
        $body = '{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}';
        if ($name === 'image') {
            $body = '{"data":[]}';
        }
        $this->mock_http([new Response(200, [], $body)]);

        $this->run_action($name);
        $this->resetDebugging();

        $this->assertNotNull($this->captured);
        $this->assertSame(datacurso_api_base::get_site_uuid(), $this->captured->getHeaderLine('X-Site-Id'));
        $this->assertSame($CFG->wwwroot, $this->captured->getHeaderLine('X-Site-Url'));
        $body = json_decode((string) $this->captured->getBody(), true);
        $this->assertArrayNotHasKey('site_url', $body);
    }

    /**
     * The actions of the provider.
     *
     * @return array
     */
    public static function actions_provider(): array {
        return [
            'generate text' => ['text'],
            'generate image' => ['image'],
            'summarise text' => ['summary'],
        ];
    }

    /**
     * A 429 of the service gives back the use that Moodle counted before sending.
     *
     * @dataProvider refusals_provider
     * @param string $name Which action.
     * @param string $detail Reason of the 429.
     */
    public function test_a_429_refusal_gives_back_the_counted_use(string $name, string $detail): void {
        global $DB;
        $counter = 'aiprovider_datacurso';
        if ($name === 'image') {
            $counter = \aiprovider_datacurso\local\request_limit_defaults::COUNTER_PROVIDER_IMAGE;
        }
        limit_settings::save_request_settings($counter, true, 3, 1, 'days');
        $this->mock_http([new Response(429, [], json_encode(['detail' => $detail, 'reset_at' => time() + 60]))]);

        $response = $this->run_action($name);

        $this->assertFalse($response->get_success());
        $row = $DB->get_record(request_limiter::TABLE, ['userid' => $this->user->id, 'service' => $counter]);
        $this->assertSame(0, (int) $row->requests);
    }

    /**
     * Each action with each reason.
     *
     * @return array
     */
    public static function refusals_provider(): array {
        return [
            'text in progress' => ['text', 'request_in_progress'],
            'text limit' => ['text', 'request_limit_exceeded'],
            'image limit' => ['image', 'request_limit_exceeded'],
            'summary in progress' => ['summary', 'request_in_progress'],
        ];
    }

    /**
     * Any other answer keeps the use; a refusal of the limit of Moodle itself is not given back either.
     */
    public function test_other_answers_and_the_site_refusal_keep_the_counted_use(): void {
        global $DB;
        limit_settings::save_request_settings('aiprovider_datacurso', true, 1, 1, 'days');
        $this->mock_http([new Response(500, [], '{"detail":"boom"}')]);
        $this->run_action('text');
        $this->resetDebugging();

        $this->mock_http([new Response(429, [], '{"detail":"request_limit_exceeded"}')]);
        $second = $this->run_action('text');

        $row = $DB->get_record(request_limiter::TABLE, ['userid' => $this->user->id, 'service' => 'aiprovider_datacurso']);
        $this->assertSame(1, (int) $row->requests);
        $this->assertFalse($second->get_success());
    }

    /**
     * A 503 that says the request limit was unavailable gives back the use; a 503 of anything else keeps it.
     *
     * @dataProvider unavailable_answers_provider
     * @param string $body Body of the 503.
     * @param int $expected Uses that stay counted.
     */
    public function test_a_limit_unavailable_503_gives_back_the_counted_use(string $body, int $expected): void {
        global $DB;
        limit_settings::save_request_settings('aiprovider_datacurso', true, 3, 1, 'days');
        $this->mock_http([new Response(503, [], $body)]);

        $response = $this->run_action('text');
        $this->resetDebugging();

        $this->assertFalse($response->get_success());
        $row = $DB->get_record(request_limiter::TABLE, ['userid' => $this->user->id, 'service' => 'aiprovider_datacurso']);
        $this->assertSame($expected, (int) $row->requests);
    }

    /**
     * Answers of a 503.
     *
     * @return array
     */
    public static function unavailable_answers_provider(): array {
        return [
            'limit unavailable' => ['{"detail":"request_limit_unavailable"}', 0],
            'limit unavailable of the course service' => ['{"detail":"Request limit unavailable"}', 0],
            'upstream down after the model' => ['{"detail":"model overloaded"}', 1],
            'no body' => ['', 1],
        ];
    }
}
