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
     * Without an instance the request limit has the defaults, and it is on.
     */
    public function test_without_an_instance_the_limit_has_the_defaults(): void {
        $this->resetAfterTest();

        $this->assertNull(limit_settings::get_provider_instance());
        $this->assertSame([
            'enable' => 1,
            'limit' => 5,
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
        $this->assertSame(5, limit_settings::get_request_settings('local_coursegen')['limit']);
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
     * A stored choice wins over the default, value by value: an explicit "off" stays off and a stored limit keeps the
     * default window.
     */
    public function test_stored_request_settings_win_over_the_defaults(): void {
        $this->resetAfterTest();
        $instance = request_limit_config::get_instance();
        global $DB;
        (new \core_ai\manager($DB))->update_provider_instance($instance, [
            'ratelimit_local_socialcert_requests_enable' => 0,
            'ratelimit_local_forum_ai_requests_limit' => 7,
        ] + $instance->config);

        $this->assertSame(0, limit_settings::get_request_settings('local_socialcert')['enable']);
        $this->assertSame(
            ['enable' => 1, 'limit' => 7, 'windowvalue' => 1, 'windowunit' => 'days'],
            limit_settings::get_request_settings('local_forum_ai')
        );
    }

    /**
     * A counter that has no default stays off and nothing breaks.
     */
    public function test_a_counter_without_default_is_off(): void {
        $this->resetAfterTest();

        $this->assertSame(
            ['enable' => 0, 'limit' => limit_settings::DEFAULT_REQUEST_LIMIT, 'windowvalue' => 1, 'windowunit' => 'hours'],
            limit_settings::get_request_settings('local_unknown')
        );
    }

    /**
     * One request at a time is on by default, and the stored choice is kept in the instance with the license key.
     */
    public function test_single_request_is_kept_in_the_instance(): void {
        $this->resetAfterTest();
        request_limit_config::get_instance();

        $this->assertTrue(limit_settings::is_single_request_enabled('local_socialcert'));
        $this->assertFalse(limit_settings::is_single_request_enabled('local_unknown'));

        limit_settings::save_single_request('local_socialcert', false);

        $config = limit_settings::get_provider_instance()->config;
        $this->assertSame(0, $config['ratelimit_local_socialcert_requests_single']);
        $this->assertSame(request_limit_config::LICENSE_KEY, $config['licensekey']);
        $this->assertFalse(limit_settings::is_single_request_enabled('local_socialcert'));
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
        // Without an instance nothing stored applies: the default limit does.
        $this->assertSame(5, limit_settings::get_request_settings('local_socialcert')['limit']);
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
     * The credit limit has the defaults of the catalogue when nothing is saved, whether or not an instance exists.
     */
    public function test_credit_settings_default_to_the_catalogue(): void {
        $this->resetAfterTest();

        $expected = [
            'enable' => 0,
            'limit' => 2000,
            'windowvalue' => 1,
            'windowunit' => 'hours',
            'credit' => ['course_image' => 2000, 'course_noimage' => 1000, 'activity_image' => 100, 'activity_noimage' => 50],
        ];
        $this->assertSame($expected, limit_settings::get_credit_settings('local_coursegen'));

        request_limit_config::get_instance();
        $this->assertSame($expected, limit_settings::get_credit_settings('local_coursegen'));
    }

    /**
     * The credit limit is stored in the instance config with the flat names the limiter and the headers read.
     */
    public function test_credit_settings_are_saved_in_the_instance_config(): void {
        $this->resetAfterTest();
        $instance = request_limit_config::get_instance();

        limit_settings::save_credit_settings(
            'local_coursegen',
            true,
            500,
            2,
            'days',
            ['course_image' => 300, 'course_noimage' => 0, 'unknown' => 9]
        );

        $config = limit_settings::get_provider_instance()->config;
        $this->assertSame(request_limit_config::LICENSE_KEY, $config['licensekey']);
        $this->assertSame(1, $config['ratelimit_local_coursegen_enable']);
        $this->assertSame(500, $config['ratelimit_local_coursegen_limit']);
        $this->assertSame(2, $config['ratelimit_local_coursegen_window_value']);
        $this->assertSame('days', $config['ratelimit_local_coursegen_window_unit']);
        $this->assertSame(300, $config['ratelimit_local_coursegen_credit_course_image']);
        $this->assertSame(0, $config['ratelimit_local_coursegen_credit_course_noimage']);
        $this->assertArrayNotHasKey('ratelimit_local_coursegen_credit_unknown', $config);

        $this->assertSame([
            'enable' => 1,
            'limit' => 500,
            'windowvalue' => 2,
            'windowunit' => 'days',
            'credit' => ['course_image' => 300, 'course_noimage' => 0, 'activity_image' => 100, 'activity_noimage' => 50],
        ], limit_settings::get_credit_settings('local_coursegen'));
        $this->assertSame((int) $instance->id, (int) limit_settings::get_provider_instance()->id);
    }

    /**
     * Saving the request limit keeps the credit limit and the rest of the instance config.
     */
    public function test_saving_one_limit_keeps_the_rest_of_the_config(): void {
        $this->resetAfterTest();
        request_limit_config::get_instance();

        limit_settings::save_credit_settings('local_socialcert', true, 40, 1, 'hours', ['default' => 4]);
        limit_settings::save_request_settings('local_socialcert', true, 3, 30, 'minutes');

        $this->assertSame(40, limit_settings::get_credit_settings('local_socialcert')['limit']);
        $this->assertSame(3, limit_settings::get_request_settings('local_socialcert')['limit']);
        $this->assertSame(request_limit_config::LICENSE_KEY, limit_settings::get_provider_instance()->config['licensekey']);
    }

    /**
     * Invalid numbers and units are normalised on save, as on the 4.5 line.
     */
    public function test_save_normalises_invalid_values(): void {
        $this->resetAfterTest();
        request_limit_config::get_instance();

        limit_settings::save_credit_settings('local_socialcert', true, -3, 0, 'weeks', ['default' => -2]);
        limit_settings::save_request_settings('local_socialcert', true, 0, -1, 'weeks');

        $credit = limit_settings::get_credit_settings('local_socialcert');
        $this->assertSame(0, $credit['limit']);
        $this->assertSame(1, $credit['windowvalue']);
        $this->assertSame('hours', $credit['windowunit']);
        $this->assertSame(['default' => 0], $credit['credit']);

        $requests = limit_settings::get_request_settings('local_socialcert');
        $this->assertSame(1, $requests['limit']);
        $this->assertSame(1, $requests['windowvalue']);
        $this->assertSame('hours', $requests['windowunit']);
    }

    /**
     * The limits cannot be saved without an enabled provider instance.
     */
    public function test_saving_without_an_instance_is_refused(): void {
        $this->resetAfterTest();

        $this->expectException(\coding_exception::class);
        limit_settings::save_credit_settings('local_socialcert', true, 1, 1, 'hours', []);
    }

    /**
     * Windows the instance form of earlier versions allowed (seconds, months, years) are shown in the units of the form.
     */
    public function test_credit_window_units_of_earlier_versions_are_converted(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', false, 1, 1, 'days', [
            'ratelimit_local_socialcert_window_value' => 90,
            'ratelimit_local_socialcert_window_unit' => 'seconds',
        ]);
        $credit = limit_settings::get_credit_settings('local_socialcert');
        $this->assertSame([2, 'minutes'], [$credit['windowvalue'], $credit['windowunit']]);

        request_limit_config::save('local_socialcert', false, 1, 1, 'days', [
            'ratelimit_local_socialcert_window_value' => 2,
            'ratelimit_local_socialcert_window_unit' => 'months',
        ]);
        $credit = limit_settings::get_credit_settings('local_socialcert');
        $this->assertSame([60, 'days'], [$credit['windowvalue'], $credit['windowunit']]);

        request_limit_config::save('local_socialcert', false, 1, 1, 'days', [
            'ratelimit_local_socialcert_window_value' => 1,
            'ratelimit_local_socialcert_window_unit' => 'years',
        ]);
        $credit = limit_settings::get_credit_settings('local_socialcert');
        $this->assertSame([365, 'days'], [$credit['windowvalue'], $credit['windowunit']]);
    }

    /**
     * A Jedomi credit saved while it had a single action prefills every action, as the provider does.
     */
    public function test_jedomi_credit_default_prefills_every_action(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', false, 1, 1, 'days', [
            'ratelimit_local_jedomi_credit_default' => 7,
            'ratelimit_local_jedomi_credit_speech' => 1,
        ]);

        $this->assertSame(
            ['chat' => 7, 'speech' => 1, 'transcription' => 7, 'file_read' => 7],
            limit_settings::get_credit_settings('local_jedomi')['credit']
        );
        // A saved default does not prefill the actions of another service.
        request_limit_config::save('local_socialcert', false, 1, 1, 'days', [
            'ratelimit_local_coursegen_credit_default' => 5,
        ]);
        $this->assertSame(2000, limit_settings::get_credit_settings('local_coursegen')['credit']['course_image']);
    }
}
