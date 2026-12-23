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
use core_ai\aiactions\generate_text;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
require_once(__DIR__ . '/../fixtures/fake_transport_client.php');

/**
 * Moodle does not count requests any more: the services hold the only request counter.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\httpclient\datacurso_api_base
 * @covers     \aiprovider_datacurso\abstract_processor
 */
final class no_local_counter_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
        $this->setUser($this->getDataGenerator()->create_user());
    }

    /**
     * A plugin client sends every request: a limit of one and the one-at-a-time turn are enforced by the service.
     */
    public function test_plugin_client_sends_every_request_and_stores_no_counter(): void {
        global $DB;
        limit_settings::save_request_settings('local_socialcert', true, 1, 1, 'days');
        limit_settings::save_single_request('local_socialcert', true);

        $curl = new fake_curl();
        foreach (range(1, 3) as $unused) {
            $curl->enqueue('{"ok":true}');
        }
        $client = new fake_transport_client($curl);

        foreach (range(1, 3) as $unused) {
            $this->assertSame(['ok' => true], $client->request('POST', '/certificate/answer', []));
        }

        $this->assertCount(3, $curl->calls);
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit'));
    }

    /**
     * The processors of the core AI actions send every request too.
     */
    public function test_processor_sends_every_request_and_stores_no_counter(): void {
        global $DB, $USER;
        limit_settings::save_request_settings('aiprovider_datacurso', true, 1, 1, 'days');
        limit_settings::save_single_request('aiprovider_datacurso', true);
        $answer = '{"choices":[{"message":{"content":"ok"},"finish_reason":"stop"}]}';
        $mock = new MockHandler([new Response(200, [], $answer), new Response(200, [], $answer), new Response(200, [], $answer)]);
        \core\di::set(\core\http_client::class, new \core\http_client(['handler' => HandlerStack::create($mock)]));

        foreach (range(1, 3) as $unused) {
            $action = new generate_text(\context_system::instance()->id, (int) $USER->id, 'hi');
            $provider = \aiprovider_datacurso\site_licence_helper::get_provider();
            $processor = new class ($provider, $action) extends \aiprovider_datacurso\process_generate_text {
                #[\Override]
                protected function get_endpoint(): UriInterface {
                    return new Uri('https://example.invalid/provider/chat/completions');
                }
            };
            $this->assertTrue($processor->process()->get_success());
        }

        $this->assertSame(0, $mock->count());
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit'));
        $this->resetDebugging();
    }
}
