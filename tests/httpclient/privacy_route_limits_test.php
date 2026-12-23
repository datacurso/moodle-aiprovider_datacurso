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

use aiprovider_datacurso\local\transport_policy;

/**
 * Privacy routes are never held back by the credit limit (AIP-PRIV-001-R1).
 *
 * The service checks the credit limit window of the user named in the body: an erasure or export of a
 * user's data must not be refused because that user used up the limit of the service the data belongs to.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\httpclient\datacurso_api_base
 */
final class privacy_route_limits_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
    }

    /**
     * The chat purge is sent without the credit limit headers of the tutor.
     */
    public function test_chat_purge_ignores_the_limits_of_the_tutor(): void {
        $this->setAdminUser();
        \aiprovider_datacurso\site_licence_helper::set_instance_config([
            'ratelimit_local_dttutor_enable' => 1,
            'ratelimit_local_dttutor_limit' => 40,
            'ratelimit_local_dttutor_window_value' => 1,
            'ratelimit_local_dttutor_window_unit' => 'hours',
        ]);

        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"deleted":true,"deleted_sessions":0}');
        $curl->enqueue('{"deleted":true,"deleted_sessions":0}');
        $client = new fake_transport_client($curl);

        // An ordinary tutor request carries the credit limit headers.
        $client->request('POST', '/chat/v2/start', []);
        $this->assertNotEmpty(preg_grep('/^X-RateLimit-/', $curl->calls[0]['options']['CURLOPT_HTTPHEADER']));

        $client->request('POST', '/chat/sessions/purge', ['userid' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']);
        $client->request('POST', '/chat/sessions/purge', ['userid' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']);

        $this->assertCount(3, $curl->calls);
        foreach ([1, 2] as $index) {
            $this->assertSame([], preg_grep('/^X-RateLimit-/', $curl->calls[$index]['options']['CURLOPT_HTTPHEADER']));
        }
    }

    /**
     * Privacy routes give up after the short privacy timeouts; every other route keeps its own timeouts.
     */
    public function test_privacy_routes_use_the_short_privacy_timeouts(): void {
        $this->setAdminUser();
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"deleted":true,"deleted_sessions":0}');
        $curl->enqueue('{"status":"erased"}');
        $curl->enqueue('{"status":"exported"}');
        $client = new fake_transport_client($curl);

        $client->request('POST', '/chat/v2/start', []);
        $client->request('POST', '/chat/sessions/purge', ['userid' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']);
        $client->request('POST', '/privacy/erase', ['userid' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']);
        $client->request('POST', '/privacy/export', ['userid' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']);

        $this->assertCount(4, $curl->calls);
        $this->assertSame(transport_policy::CONNECT_TIMEOUT, $curl->calls[0]['options']['CURLOPT_CONNECTTIMEOUT']);
        $this->assertSame(transport_policy::AI_SERVICES_TIMEOUT, $curl->calls[0]['options']['CURLOPT_TIMEOUT']);
        foreach ([1, 2, 3] as $index) {
            $options = $curl->calls[$index]['options'];
            $this->assertSame(transport_policy::PRIVACY_CONNECT_TIMEOUT, $options['CURLOPT_CONNECTTIMEOUT']);
            $this->assertSame(transport_policy::PRIVACY_TIMEOUT, $options['CURLOPT_TIMEOUT']);
            // Still hardened: certificates verified, no redirect followed.
            $this->assertTrue($options['CURLOPT_SSL_VERIFYPEER']);
            $this->assertFalse($options['CURLOPT_FOLLOWLOCATION']);
        }
        // Short enough that a dead service cannot stall a bulk deletion, longer than a normal answer.
        $this->assertLessThan(
            transport_policy::CONNECT_TIMEOUT,
            transport_policy::PRIVACY_CONNECT_TIMEOUT
        );
        $this->assertLessThan(
            transport_policy::AI_SERVICES_TIMEOUT,
            transport_policy::PRIVACY_TIMEOUT
        );
    }

    /**
     * The routes that count as privacy routes.
     */
    public function test_privacy_routes(): void {
        $this->assertTrue(datacurso_api_base::is_privacy_path('/chat/sessions/purge'));
        $this->assertTrue(datacurso_api_base::is_privacy_path('/privacy/erase'));
        $this->assertTrue(datacurso_api_base::is_privacy_path('privacy/export'));
        $this->assertFalse(datacurso_api_base::is_privacy_path('/chat/v2/start'));
        $this->assertTrue(datacurso_api_base::is_privacy_path('/forum/privacy/delete'));
    }
}
