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
use aiprovider_datacurso\local\request_in_progress;
use aiprovider_datacurso\local\request_inflight;
use aiprovider_datacurso\local\request_limit_exceeded;
use aiprovider_datacurso\local\request_limiter;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_curl.php');

/**
 * A user has one request in flight per plugin: a second one sent while the first is still running is refused.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\request_inflight
 * @covers     \aiprovider_datacurso\httpclient\datacurso_api_base
 */
final class request_inflight_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
    }

    /**
     * Client whose HTTP calls go to a fake transport.
     *
     * @param fake_curl $curl Fake transport.
     * @return datacurso_api_base
     */
    private function make_client(fake_curl $curl): datacurso_api_base {
        return new class ('https://example.invalid', 'test-key', $curl) extends datacurso_api_base {
            /**
             * Constructor.
             *
             * @param string $baseurl Service URL.
             * @param string $licensekey License key.
             * @param fake_curl $fakecurl Fake transport.
             */
            public function __construct(
                string $baseurl,
                string $licensekey,
                /** @var fake_curl Fake transport. */
                private fake_curl $fakecurl
            ) {
                parent::__construct($baseurl, $licensekey);
            }

            #[\Override]
            protected function create_curl(): \curl {
                return $this->fakecurl;
            }
        };
    }

    /**
     * Requests counted for a user in a counter.
     *
     * @param int $userid User.
     * @param string $counterid Counter.
     * @return int
     */
    private function counted(int $userid, string $counterid): int {
        global $DB;
        return (int) $DB->get_field(request_limiter::TABLE, 'requests', ['userid' => $userid, 'service' => $counterid]);
    }

    public function test_second_request_is_refused_while_the_first_is_in_flight_and_spends_nothing(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $client = $this->make_client($curl);

        // The first request of the user is still running.
        $first = request_inflight::enter('/certificate/answer', (int) $user->id);
        $this->assertNotNull($first);

        try {
            $client->request('POST', '/certificate/answer', ['prompt' => 'a']);
            $this->fail('A request sent while another one is in flight must be refused.');
        } catch (request_in_progress $e) {
            $this->assertSame('error_request_in_progress', $e->errorcode);
            $this->assertInstanceOf(request_limit_exceeded::class, $e);
            $this->assertGreaterThan(time(), $e->resetat);
        }
        $this->assertCount(0, $curl->calls, 'Nothing is sent to the service.');
        $this->assertSame(0, $this->counted((int) $user->id, 'local_socialcert'), 'The refusal does not spend the limit.');

        // Once the first one ends, the next request is sent.
        $first->release();
        $this->assertSame(['ok' => true], $client->request('POST', '/certificate/answer', ['prompt' => 'a']));
        $this->assertCount(1, $curl->calls);
        $this->assertSame(1, $this->counted((int) $user->id, 'local_socialcert'));
    }

    public function test_a_request_releases_its_turn_when_it_ends_or_fails(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('', 500);
        $curl->enqueue('{"ok":true}');
        $client = $this->make_client($curl);

        $this->assertSame(['ok' => true], $client->request('POST', '/certificate/answer', ['prompt' => 'a']));
        try {
            $client->request('POST', '/certificate/answer', ['prompt' => 'b']);
            $this->fail('The service failure must reach the caller.');
        } catch (\Throwable $e) {
            $this->assertFalse($e instanceof request_in_progress);
        }
        $this->resetDebugging();
        $this->assertSame(['ok' => true], $client->request('POST', '/certificate/answer', ['prompt' => 'c']));
        $this->assertCount(3, $curl->calls);
    }

    public function test_other_users_and_other_plugins_are_not_blocked(): void {
        $busy = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $held = request_inflight::enter('/certificate/answer', (int) $busy->id);
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $client = $this->make_client($curl);

        $this->setUser($other);
        $this->assertSame(['ok' => true], $client->request('POST', '/certificate/answer', ['prompt' => 'a']));

        // The busy user can still use another plugin: the turn is per user and plugin.
        $this->setUser($busy);
        $this->assertSame(['ok' => true], $client->request('POST', '/story/analysis', ['prompt' => 'a']));
        $this->assertCount(2, $curl->calls);
        $held->release();
    }

    public function test_the_administrator_can_allow_simultaneous_requests_of_a_plugin(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->assertTrue(limit_settings::is_single_request_enabled('local_socialcert'), 'It is on by default.');
        $held = request_inflight::enter('/certificate/answer', (int) $user->id);

        limit_settings::save_single_request('local_socialcert', false);
        $this->assertFalse(limit_settings::is_single_request_enabled('local_socialcert'));
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $this->assertSame(['ok' => true], $this->make_client($curl)->request('POST', '/certificate/answer', ['prompt' => 'a']));
        $held->release();
    }

    public function test_follow_ups_privacy_and_requests_without_a_user_take_no_turn(): void {
        $user = $this->getDataGenerator()->create_user();
        $held = request_inflight::enter('/certificate/answer', (int) $user->id);

        $this->assertNull(request_inflight::enter('/certificate/answer', (int) $user->id, null, true), 'Follow-up.');
        $this->assertNull(request_inflight::enter('/privacy/delete', (int) $user->id), 'Privacy path.');
        $this->assertNull(request_inflight::enter('/certificate/answer', 0), 'No user.');
        $this->assertNull(request_inflight::enter('/chat/history', (int) $user->id), 'A path no counter counts.');
        $held->release();
    }
}
