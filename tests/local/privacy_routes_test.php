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

use aiprovider_datacurso\httpclient\fake_curl;
use aiprovider_datacurso\httpclient\fake_transport_client;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_transport_client.php');

/**
 * The one rule that says which routes are privacy routes.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\privacy_routes
 * @covers     \aiprovider_datacurso\local\request_limiter
 * @covers     \aiprovider_datacurso\local\request_inflight
 * @covers     \aiprovider_datacurso\httpclient\datacurso_api_base
 */
final class privacy_routes_test extends \advanced_testcase {
    /**
     * Paths and whether they are privacy routes.
     *
     * @return array
     */
    public static function paths_provider(): array {
        return [
            'exact erase' => ['/privacy/erase', true],
            'exact export' => ['/privacy/export', true],
            'chat purge' => ['/chat/sessions/purge', true],
            'no leading slash' => ['privacy/export', true],
            'query string' => ['/privacy/erase?x=1', true],
            'fragment' => ['/chat/sessions/purge#a', true],
            'trailing slash' => ['/chat/sessions/purge/', true],
            'service prefix' => ['/forum/privacy/delete', true],
            'future privacy route' => ['/privacy/other', true],
            'bare privacy' => ['/privacy', true],
            'chat start' => ['/chat/start/v2', false],
            'other chat session route' => ['/chat/sessions/list', false],
            'privacy in third segment' => ['/a/b/privacy/x', false],
            'privacy as a prefix of a word' => ['/privacyx/erase', false],
            'purge as a prefix' => ['/chat/sessions/purgeall', false],
            'empty' => ['', false],
            'dot dot segment' => ['/privacy/../certificate/answer', false],
            'dot dot after service' => ['/x/privacy/../certificate/answer', false],
            'dot segment' => ['/privacy/./x', false],
            'leading double slash' => ['//privacy/erase', false],
            'empty segment inside' => ['/privacy//erase', false],
            'dot dot before privacy' => ['/../privacy/erase', false],
            'encoded dots' => ['/privacy/%2e%2e/x', false],
            'encoded slash' => ['/privacy%2ferase', false],
            'backslash' => ['/privacy\\erase', false],
            'control character' => ["/privacy/erase\n", false],
            'purge with dot dot' => ['/chat/sessions/purge/../x', false],
        ];
    }

    /**
     * Each path is a privacy route or not, as the rule says.
     *
     * @dataProvider paths_provider
     * @param string $path Path.
     * @param bool $expected Whether it is a privacy route.
     */
    public function test_rule_decides_privacy_routes(string $path, bool $expected): void {
        $this->assertSame($expected, privacy_routes::is_privacy_path($path));
    }

    /**
     * The limiter never counts a privacy route, not even the chat purge of a counted service.
     */
    public function test_limiter_never_counts_a_privacy_route(): void {
        $this->assertNull(request_limiter::resolve_counter('/chat/sessions/purge', 'local_dttutor'));
        $this->assertNull(request_limiter::resolve_counter('/forum/privacy/delete'));
        $this->assertSame('local_dttutor', request_limiter::resolve_counter('/chat/start/v2'));
    }

    /**
     * A path with dot segments is refused before anything is sent: it could reach another route than the one it names.
     */
    public function test_dot_segments_are_refused_before_sending(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
        $curl = new fake_curl();
        $client = new fake_transport_client($curl);

        foreach (['/privacy/../provider/chat/completions', '/privacy/./x', '/chat/sessions/purge/../x'] as $path) {
            try {
                $client->request('POST', $path, []);
                $this->fail('A path with dot segments must be refused: ' . $path);
            } catch (\moodle_exception $e) {
                $this->assertSame('invalidrequestpath', $e->errorcode);
            }
        }
        $this->assertSame([], $curl->calls);
    }

    /**
     * A privacy route takes no turn, whichever counter would claim it.
     */
    public function test_inflight_takes_no_turn_on_a_privacy_route(): void {
        $this->resetAfterTest();
        $this->assertNull(request_inflight::enter('/chat/sessions/purge', 5, 'local_dttutor'));
        $this->assertNull(request_inflight::enter('/privacy/erase', 5));
    }

    /**
     * A privacy route under a service carries no credit limit headers and uses the short timeouts.
     */
    public function test_transport_treats_a_service_privacy_route_as_privacy(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
        set_config('ratelimit_local_forum_ai_enable', 1, 'aiprovider_datacurso');
        set_config('ratelimit_local_forum_ai_limit', 40, 'aiprovider_datacurso');
        set_config('ratelimit_local_forum_ai_window', json_encode(['value' => 1, 'unit' => 'hours']), 'aiprovider_datacurso');

        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $client = new fake_transport_client($curl);
        $client->request('POST', '/forum/chat/v2', []);
        $client->request('POST', '/forum/privacy/delete', []);

        $this->assertNotEmpty(preg_grep('/^X-RateLimit-/', $curl->calls[0]['options']['CURLOPT_HTTPHEADER']));
        $this->assertSame([], preg_grep('/^X-RateLimit-/', $curl->calls[1]['options']['CURLOPT_HTTPHEADER']));
        $this->assertSame(transport_policy::PRIVACY_TIMEOUT, $curl->calls[1]['options']['CURLOPT_TIMEOUT']);
    }
}
