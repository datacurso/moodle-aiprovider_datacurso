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
 * Tests for the request limit settings read from the provider instance config (Moodle 5.x).
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(limit_settings::class)]
final class limit_settings_test extends \advanced_testcase {
    /**
     * Without an instance the request limit is off and has the defaults.
     */
    public function test_without_an_instance_the_limit_is_off(): void {
        $this->resetAfterTest();

        $this->assertNull(limit_settings::get_provider_instance());
        $this->assertSame([
            'enable' => 0,
            'limit' => limit_settings::DEFAULT_REQUEST_LIMIT,
            'windowvalue' => 1,
            'windowunit' => 'hours',
        ], limit_settings::get_request_settings('local_socialcert'));
    }

    /**
     * The saved values are read back from the instance config.
     */
    public function test_saved_values_are_read_from_the_instance_config(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', true, 7, 3, 'minutes');

        $this->assertSame([
            'enable' => 1,
            'limit' => 7,
            'windowvalue' => 3,
            'windowunit' => 'minutes',
        ], limit_settings::get_request_settings('local_socialcert'));
        // Another service keeps the defaults.
        $this->assertSame(0, limit_settings::get_request_settings('local_coursegen')['enable']);
    }

    /**
     * The core instance form cannot validate on the server, so invalid values are normalised when read.
     */
    public function test_invalid_values_are_normalised_when_read(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', true, -4, 0, 'weeks');

        $settings = limit_settings::get_request_settings('local_socialcert');
        $this->assertSame(1, $settings['limit']);
        $this->assertSame(1, $settings['windowvalue']);
        $this->assertSame('hours', $settings['windowunit']);
    }

    /**
     * A disabled instance is not used.
     */
    public function test_a_disabled_instance_is_ignored(): void {
        global $DB;
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', true, 2);
        $instance = limit_settings::get_provider_instance();
        (new \core_ai\manager($DB))->disable_provider_instance($instance);

        $this->assertNull(limit_settings::get_provider_instance());
        $this->assertSame(0, limit_settings::get_request_settings('local_socialcert')['enable']);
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
}
