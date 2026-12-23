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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/fixtures/site_licence_helper.php');

/**
 * The Moodle core AI processors identify the site to the service.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\abstract_processor
 */
final class process_site_headers_test extends \advanced_testcase {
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
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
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
        $provider = \aiprovider_datacurso\site_licence_helper::get_provider();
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
     * Every processor tells the service which site makes the request by its id, in the header the plugins service reads
     * for calls whose body does not carry it (and never inside the body, which is forwarded to the model). The site URL
     * is not sent once the site has registered.
     *
     * @param string $name Which action.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('actions_provider')]
    public function test_the_request_carries_the_site_headers(string $name): void {
        $body = '{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}';
        if ($name === 'image') {
            $body = '{"data":[]}';
        }
        $this->mock_http([new Response(200, [], $body)]);
        \aiprovider_datacurso\local\site_config_secret::mark_registered('test-key');

        $this->run_action($name);
        $this->resetDebugging();

        $this->assertNotNull($this->captured);
        $this->assertSame(datacurso_api_base::get_site_uuid(), $this->captured->getHeaderLine('X-Site-Id'));
        $this->assertFalse($this->captured->hasHeader('X-Site-Url'));
        $body = json_decode((string) $this->captured->getBody(), true);
        $this->assertArrayNotHasKey('site_url', $body);
    }

    /**
     * A site that has not registered still sends its URL, which the license check of the service needs.
     *
     * @param string $name Which action.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('actions_provider')]
    public function test_an_unregistered_site_sends_its_url_in_a_header(string $name): void {
        global $CFG;
        $body = '{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}';
        if ($name === 'image') {
            $body = '{"data":[]}';
        }
        $this->mock_http([new Response(200, [], $body)]);

        $this->run_action($name);
        $this->resetDebugging();

        $this->assertSame($CFG->wwwroot, $this->captured->getHeaderLine('X-Site-Url'));
        $this->assertArrayNotHasKey('site_url', json_decode((string) $this->captured->getBody(), true));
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
}
