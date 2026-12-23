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

use aiprovider_datacurso\httpclient\datacurso_api_base;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/request_limit_config.php');
require_once(__DIR__ . '/../fixtures/site_licence_helper.php');

/**
 * Body of the site configuration sent to the token manager.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\site_config_body
 */
final class site_config_body_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        request_limit_config::get_instance();
    }

    /**
     * The counters of the contract, in the names the token manager uses.
     */
    public function test_counters_use_the_names_of_the_contract(): void {
        $this->resetAfterTest();

        $body = site_config_body::build();

        $this->assertEqualsCanonicalizing([
            'local_socialcert', 'local_datacurso_ratings', 'report_lifestory', 'local_forum_ai', 'local_assign_ai',
            'local_dttutor', 'local_dttutor_messages', 'provider_text', 'provider_image', 'local_coursegen_course',
            'local_coursegen_activity', 'local_coursedynamicrules', 'local_jedomi',
        ], array_keys($body['request_limits']));
    }

    /**
     * The limit of Jedomi is registered: one question is one request, and the default is 100 a day.
     */
    public function test_the_jedomi_limit_is_sent(): void {
        $this->resetAfterTest();

        $this->assertSame(
            ['enable' => true, 'limit' => 100, 'window_seconds' => 86400, 'single' => true],
            site_config_body::build()['request_limits']['local_jedomi']
        );

        request_limit_config::save('local_jedomi', true, 7);
        $this->assertSame(7, site_config_body::build()['request_limits']['local_jedomi']['limit']);
    }

    /**
     * Identity of the site and shape of each counter, with the documented defaults when nothing is stored.
     */
    public function test_default_values_and_shape(): void {
        global $CFG;
        $this->resetAfterTest();

        $body = site_config_body::build();

        $this->assertSame(datacurso_api_base::get_site_uuid(), $body['site_id']);
        $this->assertSame($CFG->wwwroot, $body['site_url']);
        $this->assertSame(
            ['enable' => true, 'limit' => 5, 'window_seconds' => 3600, 'single' => true],
            $body['request_limits']['local_socialcert']
        );
        $this->assertSame(30, $body['request_limits']['local_forum_ai']['limit']);
        $this->assertSame(86400, $body['request_limits']['local_forum_ai']['window_seconds']);
        $this->assertSame(3, $body['request_limits']['provider_image']['limit']);
        $this->assertSame(10, $body['request_limits']['provider_text']['limit']);
    }

    /**
     * What the administrator saved is what is sent, for the counters whose name differs from the Moodle one.
     */
    public function test_saved_values_are_sent_under_the_contract_names(): void {
        $this->resetAfterTest();
        request_limit_config::get_instance();
        limit_settings::save_request_settings('local_coursegen', false, 9, 2, 'hours');
        limit_settings::save_single_request('local_coursegen', false);
        limit_settings::save_request_settings('aiprovider_datacurso', true, 7, 30, 'minutes');

        $limits = site_config_body::build()['request_limits'];

        $this->assertSame(
            ['enable' => false, 'limit' => 9, 'window_seconds' => 7200, 'single' => false],
            $limits['local_coursegen_course']
        );
        $this->assertSame(
            ['enable' => true, 'limit' => 7, 'window_seconds' => 1800, 'single' => true],
            $limits['provider_text']
        );
    }

    /**
     * The credit limit is the one of the provider settings.
     */
    public function test_credit_limit_comes_from_the_credit_settings(): void {
        $this->resetAfterTest();
        limit_settings::save_credit_settings('aiprovider_datacurso', true, 250, 2, 'days', []);

        $credit = site_config_body::build()['credit_limit'];

        $this->assertSame(['enable' => true, 'limit' => 250, 'window_seconds' => 172800], $credit);
    }

    /**
     * The body never carries the secret, the license key or a user.
     */
    public function test_body_has_no_secret_or_user(): void {
        $this->resetAfterTest();
        \aiprovider_datacurso\site_licence_helper::set_key('LICENSE-XYZ');
        $secret = site_config_secret::get_or_create();

        $json = json_encode(site_config_body::build());

        $this->assertStringNotContainsString($secret, $json);
        $this->assertStringNotContainsString('LICENSE-XYZ', $json);
        $this->assertArrayNotHasKey('userid', site_config_body::build());
        $this->assertArrayNotHasKey('signing_secret', site_config_body::build());
    }

    /**
     * A limit or window outside what the token manager accepts is clamped, so the rest still registers.
     */
    public function test_out_of_range_settings_are_clamped_to_the_server_range(): void {
        $this->resetAfterTest();
        limit_settings::save_request_settings('local_forum_ai', true, 50000000, 400, 'days');
        limit_settings::save_request_settings('local_assign_ai', true, 7, 2, 'hours');

        $body = site_config_body::build();

        $this->assertSame(10000000, $body['request_limits']['local_forum_ai']['limit']);
        $this->assertSame(366 * 86400, $body['request_limits']['local_forum_ai']['window_seconds']);
        $this->assertSame(7, $body['request_limits']['local_assign_ai']['limit']);
        $this->assertSame(7200, $body['request_limits']['local_assign_ai']['window_seconds']);
        $this->assertDebuggingCalledCount(1);
    }

    /**
     * The credit limit and its window are clamped to the range the token manager accepts, with a developer notice.
     */
    public function test_out_of_range_credit_limit_is_clamped_to_the_server_range(): void {
        $this->resetAfterTest();
        limit_settings::save_credit_settings('aiprovider_datacurso', true, 20000000000, 999, 'days', []);

        $credit = site_config_body::build()['credit_limit'];

        $this->assertSame(10000000000, $credit['limit']);
        $this->assertSame(366 * 86400, $credit['window_seconds']);
        $this->assertDebuggingCalledCount(1);
    }

    /**
     * A credit limit inside the range is sent as saved, with no notice.
     */
    public function test_credit_limit_inside_the_range_is_not_clamped(): void {
        $this->resetAfterTest();
        limit_settings::save_credit_settings('aiprovider_datacurso', true, 10000000000, 366, 'days', []);

        $credit = site_config_body::build()['credit_limit'];

        $this->assertSame(10000000000, $credit['limit']);
        $this->assertSame(366 * 86400, $credit['window_seconds']);
    }
}
