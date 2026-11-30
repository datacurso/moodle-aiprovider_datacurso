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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/request_limit_config.php');

/**
 * Tests for the request limit settings read from the tenant configuration (Moodle Workplace).
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\limit_settings
 */
final class limit_settings_test extends \advanced_testcase {
    /**
     * Without anything saved the request limit is off and has the defaults.
     */
    public function test_nothing_saved_means_off_with_the_defaults(): void {
        $this->resetAfterTest();

        $this->assertSame([
            'enable' => 0,
            'limit' => limit_settings::DEFAULT_REQUEST_LIMIT,
            'windowvalue' => 1,
            'windowunit' => 'hours',
        ], limit_settings::get_request_settings('local_socialcert', 42));
    }

    /**
     * Each tenant keeps its own request limit.
     */
    public function test_the_limit_is_tenant_scoped(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', true, 7, 3, 'minutes', 42);

        $this->assertSame([
            'enable' => 1,
            'limit' => 7,
            'windowvalue' => 3,
            'windowunit' => 'minutes',
        ], limit_settings::get_request_settings('local_socialcert', 42));
        $this->assertSame(0, limit_settings::get_request_settings('local_socialcert', 43)['enable']);
        $this->assertSame(0, limit_settings::get_request_settings('local_coursegen', 42)['enable']);
    }

    /**
     * A tenant that saved nothing inherits the site-wide value.
     */
    public function test_a_tenant_without_its_own_value_inherits_the_site_value(): void {
        $this->resetAfterTest();
        set_config('ratelimit_local_socialcert_requests_enable', 1, 'aiprovider_datacurso');
        set_config('ratelimit_local_socialcert_requests_limit', 4, 'aiprovider_datacurso');

        $settings = limit_settings::get_request_settings('local_socialcert', 99);
        $this->assertSame(1, $settings['enable']);
        $this->assertSame(4, $settings['limit']);
    }

    /**
     * Invalid values are normalised when read.
     */
    public function test_invalid_values_are_normalised_when_read(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', true, -4, 0, 'weeks', 42);

        $settings = limit_settings::get_request_settings('local_socialcert', 42);
        $this->assertSame(1, $settings['limit']);
        $this->assertSame(1, $settings['windowvalue']);
        $this->assertSame('hours', $settings['windowunit']);
    }

    /**
     * Window lengths in seconds.
     */
    public function test_window_seconds(): void {
        $this->assertSame(2 * MINSECS, limit_settings::window_seconds(2, 'minutes'));
        $this->assertSame(3 * HOURSECS, limit_settings::window_seconds(3, 'hours'));
        $this->assertSame(DAYSECS, limit_settings::window_seconds(1, 'days'));
        $this->assertSame(HOURSECS, limit_settings::window_seconds(0, 'unknown'));
    }

    /**
     * The request limiter counts with the limit of the tenant of the user.
     */
    public function test_the_limiter_uses_the_limit_of_the_tenant_of_the_user(): void {
        $this->resetAfterTest();
        if (!tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Tenants exist only on Moodle Workplace.');
        }
        $tenants = $this->getDataGenerator()->get_plugin_generator('tool_tenant');
        $limited = (int) $tenants->create_tenant()->id;
        $free = (int) $tenants->create_tenant()->id;
        $limiteduser = $this->getDataGenerator()->create_user();
        $freeuser = $this->getDataGenerator()->create_user();
        $tenants->allocate_user((int) $limiteduser->id, $limited);
        $tenants->allocate_user((int) $freeuser->id, $free);
        request_limit_config::save('local_socialcert', true, 1, 1, 'days', $limited);

        $this->assertSame(0, request_limiter::consume('local_socialcert', (int) $limiteduser->id, 1000));
        $this->assertGreaterThan(0, request_limiter::consume('local_socialcert', (int) $limiteduser->id, 1001));
        $this->assertSame(0, request_limiter::consume('local_socialcert', (int) $freeuser->id, 1000));
        $this->assertSame(0, request_limiter::consume('local_socialcert', (int) $freeuser->id, 1001));
    }
}
