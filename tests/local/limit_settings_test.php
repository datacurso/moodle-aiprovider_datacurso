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

/**
 * Tests for the credit limit and request limit settings of a service.
 *
 * The credit limit keeps the config names and encodings the former Configuration tab used, so existing sites keep
 * their values; the request limit is new and stays local.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\limit_settings
 */
final class limit_settings_test extends \advanced_testcase {
    /**
     * Fetch the config_log rows written by this plugin for a setting name, newest first.
     *
     * @param string $name
     * @return \stdClass[]
     */
    private function config_log_rows(string $name): array {
        global $DB;
        return array_values($DB->get_records('config_log', ['plugin' => 'aiprovider_datacurso', 'name' => $name], 'id DESC'));
    }

    /**
     * Without saved values the credit limit is off and shows the catalog defaults.
     */
    public function test_credit_settings_default_to_the_catalog(): void {
        $this->resetAfterTest();

        $settings = limit_settings::get_credit_settings('local_coursegen');

        $this->assertSame(0, $settings['enable']);
        $this->assertSame(2000, $settings['limit']);
        $this->assertSame(1, $settings['windowvalue']);
        $this->assertSame('hours', $settings['windowunit']);
        $this->assertSame(
            ['course_image' => 2000, 'course_noimage' => 1000, 'activity_image' => 100, 'activity_noimage' => 50],
            $settings['credit']
        );
    }

    /**
     * Saving persists enable, limit, window and credits with the historical keys and encodings, and reloads them.
     *
     * MDL-INT-001: persistence of the per-service credit limit.
     */
    public function test_credit_settings_round_trip(): void {
        $this->resetAfterTest();

        limit_settings::save_credit_settings('local_coursegen', true, 250, 3, 'days', ['course_image' => 1500]);

        $this->assertSame('1', get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_enable'));
        $this->assertSame('250', get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_limit'));
        $this->assertSame(
            ['value' => 3, 'unit' => 'days'],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_window'), true)
        );
        $this->assertSame(
            ['course_image' => 1500],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_creditperaction'), true)
        );

        $settings = limit_settings::get_credit_settings('local_coursegen');
        $this->assertSame(1, $settings['enable']);
        $this->assertSame(250, $settings['limit']);
        $this->assertSame(3, $settings['windowvalue']);
        $this->assertSame('days', $settings['windowunit']);
        $this->assertSame(1500, $settings['credit']['course_image']);
    }

    /**
     * Invalid values are normalised on save: negative numbers become 0, a window below 1 becomes 1, an unknown unit hours,
     * and keys that are not actions of the service are dropped.
     */
    public function test_credit_settings_are_normalised_on_save(): void {
        $this->resetAfterTest();

        limit_settings::save_credit_settings('local_coursegen', true, -5, 0, 'weeks', ['course_image' => -3, 'bogus' => 9]);

        $this->assertSame('0', get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_limit'));
        $this->assertSame(
            ['value' => 1, 'unit' => 'hours'],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_window'), true)
        );
        $this->assertSame(
            ['course_image' => 0],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_creditperaction'), true)
        );
    }

    /**
     * Jedomi prefills its four actions with a {"default": N} saved before the split.
     */
    public function test_jedomi_actions_prefill_from_a_saved_default(): void {
        $this->resetAfterTest();

        $this->assertSame(
            ['chat' => 2, 'speech' => 2, 'transcription' => 2, 'file_read' => 2],
            limit_settings::get_credit_settings('local_jedomi')['credit']
        );

        set_config('ratelimit_local_jedomi_creditperaction', json_encode(['default' => 7]), 'aiprovider_datacurso');
        $this->assertSame(
            ['chat' => 7, 'speech' => 7, 'transcription' => 7, 'file_read' => 7],
            limit_settings::get_credit_settings('local_jedomi')['credit']
        );
    }

    /**
     * A saved {"default": N} does not prefill the actions of a service other than Jedomi.
     */
    public function test_other_service_actions_do_not_prefill_from_a_saved_default(): void {
        $this->resetAfterTest();

        set_config('ratelimit_local_coursegen_creditperaction', json_encode(['default' => 5]), 'aiprovider_datacurso');

        $this->assertSame(
            ['course_image' => 2000, 'course_noimage' => 1000, 'activity_image' => 100, 'activity_noimage' => 50],
            limit_settings::get_credit_settings('local_coursegen')['credit']
        );
    }

    /**
     * Without saved values the request limit is on, with the documented default of the service.
     */
    public function test_request_settings_defaults(): void {
        $this->resetAfterTest();

        $this->assertSame(
            ['enable' => 1, 'limit' => 5, 'windowvalue' => 1, 'windowunit' => 'hours'],
            limit_settings::get_request_settings('local_socialcert')
        );
        $this->assertSame(
            ['enable' => 1, 'limit' => 30, 'windowvalue' => 1, 'windowunit' => 'days'],
            limit_settings::get_request_settings('local_forum_ai')
        );
    }

    /**
     * A stored choice wins over the default, value by value: an explicit "off" stays off and a stored limit keeps the
     * default window.
     */
    public function test_stored_request_settings_win_over_the_defaults(): void {
        $this->resetAfterTest();

        set_config('ratelimit_local_socialcert_requests_enable', 0, 'aiprovider_datacurso');
        $this->assertSame(0, limit_settings::get_request_settings('local_socialcert')['enable']);

        set_config('ratelimit_local_forum_ai_requests_limit', 7, 'aiprovider_datacurso');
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
            ['enable' => 0, 'limit' => 10, 'windowvalue' => 1, 'windowunit' => 'hours'],
            limit_settings::get_request_settings('local_unknown')
        );
    }

    /**
     * Saving the request limit stores it under the new config names and reloads it.
     */
    public function test_request_settings_round_trip(): void {
        $this->resetAfterTest();

        limit_settings::save_request_settings('local_socialcert', true, 4, 2, 'days');

        $this->assertSame('1', get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_enable'));
        $this->assertSame('4', get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_limit'));
        $this->assertSame(
            ['value' => 2, 'unit' => 'days'],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_window'), true)
        );
        $this->assertSame(
            ['enable' => 1, 'limit' => 4, 'windowvalue' => 2, 'windowunit' => 'days'],
            limit_settings::get_request_settings('local_socialcert')
        );
    }

    /**
     * The request limit is at least 1 and its window at least 1 unit, whatever is submitted.
     */
    public function test_request_settings_are_normalised_on_save(): void {
        $this->resetAfterTest();

        limit_settings::save_request_settings('local_socialcert', true, 0, 0, 'fortnights');

        $this->assertSame(
            ['enable' => 1, 'limit' => 1, 'windowvalue' => 1, 'windowunit' => 'hours'],
            limit_settings::get_request_settings('local_socialcert')
        );
    }

    /**
     * Window lengths in seconds.
     */
    public function test_window_seconds(): void {
        $this->assertSame(120, limit_settings::window_seconds(2, 'minutes'));
        $this->assertSame(3 * HOURSECS, limit_settings::window_seconds(3, 'hours'));
        $this->assertSame(DAYSECS, limit_settings::window_seconds(1, 'days'));
        $this->assertSame(HOURSECS, limit_settings::window_seconds(0, 'bogus'));
    }

    /**
     * Every limit setting saved is written to the config log, and saving the same values again adds no row.
     *
     * AIP-SEC-005 and REL-006: configuration change audit, only changes are audited.
     */
    public function test_changes_are_audited_and_unchanged_saves_are_not(): void {
        global $DB;
        $this->resetAfterTest();

        limit_settings::save_credit_settings('local_coursegen', true, 250, 3, 'days', ['course_image' => 1500]);
        limit_settings::save_request_settings('local_coursegen', true, 5, 2, 'hours');

        $this->assertSame('250', $this->config_log_rows('ratelimit_local_coursegen_limit')[0]->value ?? null);
        $this->assertSame('5', $this->config_log_rows('ratelimit_local_coursegen_requests_limit')[0]->value ?? null);
        $this->assertSame(
            json_encode(['value' => 2, 'unit' => 'hours']),
            $this->config_log_rows('ratelimit_local_coursegen_requests_window')[0]->value ?? null
        );

        $count = $DB->count_records('config_log', ['plugin' => 'aiprovider_datacurso']);
        limit_settings::save_credit_settings('local_coursegen', true, 250, 3, 'days', ['course_image' => 1500]);
        limit_settings::save_request_settings('local_coursegen', true, 5, 2, 'hours');
        $this->assertSame($count, $DB->count_records('config_log', ['plugin' => 'aiprovider_datacurso']));

        limit_settings::save_request_settings('local_coursegen', true, 6, 2, 'hours');
        $this->assertSame($count + 1, $DB->count_records('config_log', ['plugin' => 'aiprovider_datacurso']));
    }
}
