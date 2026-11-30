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

/**
 * Tests for the settings page of the provider itself: the license key and the limits of its own actions.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\admin_setting_ratelimit_window
 * @covers \aiprovider_datacurso\admin_setting_credit_per_action
 */
final class settings_test extends \advanced_testcase {
    /**
     * Load the settings page of the provider as the admin tree builds it.
     *
     * @return \admin_settingpage
     */
    private function get_settings_page(): \admin_settingpage {
        $this->setAdminUser();
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        $root = \admin_get_root(true, true);
        $page = $root->locate('aiprovider_datacurso');
        $this->assertInstanceOf(\admin_settingpage::class, $page);
        return $page;
    }

    /**
     * Find a setting of the page by its short name.
     *
     * @param \admin_settingpage $page Settings page.
     * @param string $name Setting name without the plugin prefix.
     * @return \admin_setting
     */
    private function find(\admin_settingpage $page, string $name): \admin_setting {
        foreach ($page->settings as $key => $setting) {
            if ($key === 'aiprovider_datacurso' . $name) {
                return $setting;
            }
        }
        $this->fail("The settings page has no setting '{$name}'.");
    }

    /**
     * The page keeps the license key and adds the limits of the provider's own text and image actions.
     */
    public function test_page_has_the_license_key_and_the_own_action_limits(): void {
        $this->resetAfterTest();
        $page = $this->get_settings_page();

        $this->find($page, 'licensekey');
        foreach (
            [
                'ratelimit_aiprovider_datacurso_enable',
                'ratelimit_aiprovider_datacurso_limit',
                'ratelimit_aiprovider_datacurso_window',
                'ratelimit_aiprovider_datacurso_creditperaction',
                'ratelimit_aiprovider_datacurso_requests_enable',
                'ratelimit_aiprovider_datacurso_requests_limit',
                'ratelimit_aiprovider_datacurso_requests_window',
            ] as $name
        ) {
            $this->find($page, $name);
        }
    }

    /**
     * The limit settings write the same config names and encodings the former form used.
     */
    public function test_settings_write_the_historical_config_names(): void {
        $this->resetAfterTest();
        $page = $this->get_settings_page();

        $this->assertSame('', $this->find($page, 'ratelimit_aiprovider_datacurso_enable')->write_setting(1));
        $this->assertSame('', $this->find($page, 'ratelimit_aiprovider_datacurso_limit')->write_setting('45'));
        $this->assertSame('', $this->find($page, 'ratelimit_aiprovider_datacurso_window')
            ->write_setting(['value' => '2', 'unit' => 'days']));
        $this->assertSame('', $this->find($page, 'ratelimit_aiprovider_datacurso_creditperaction')
            ->write_setting(['text' => '3', 'image' => '40']));
        $this->assertSame('', $this->find($page, 'ratelimit_aiprovider_datacurso_requests_enable')->write_setting(1));
        $this->assertSame('', $this->find($page, 'ratelimit_aiprovider_datacurso_requests_limit')->write_setting('6'));
        $this->assertSame('', $this->find($page, 'ratelimit_aiprovider_datacurso_requests_window')
            ->write_setting(['value' => '30', 'unit' => 'minutes']));

        $this->assertSame('1', get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_enable'));
        $this->assertSame('45', get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_limit'));
        $this->assertSame(
            ['value' => 2, 'unit' => 'days'],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_window'), true)
        );
        $this->assertSame(
            ['text' => 3, 'image' => 40],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_creditperaction'), true)
        );
        $this->assertSame(
            ['enable' => 1, 'limit' => 6, 'windowvalue' => 30, 'windowunit' => 'minutes'],
            local\limit_settings::get_request_settings('aiprovider_datacurso')
        );
    }

    /**
     * Invalid values are rejected: a window below 1 or with an unknown unit, a negative credit.
     */
    public function test_settings_reject_invalid_values(): void {
        $this->resetAfterTest();
        $page = $this->get_settings_page();
        $window = $this->find($page, 'ratelimit_aiprovider_datacurso_requests_window');
        $credit = $this->find($page, 'ratelimit_aiprovider_datacurso_creditperaction');

        $this->assertNotSame('', $window->write_setting(['value' => '0', 'unit' => 'hours']));
        $this->assertNotSame('', $window->write_setting(['value' => '1', 'unit' => 'fortnights']));
        $this->assertNotSame('', $credit->write_setting(['text' => '-1', 'image' => '30']));
        $this->assertFalse(get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_requests_window'));
    }

    /**
     * The page shows the stored values, or the catalog defaults when nothing is saved.
     */
    public function test_settings_read_defaults_and_stored_values(): void {
        $this->resetAfterTest();
        $page = $this->get_settings_page();
        $credit = $this->find($page, 'ratelimit_aiprovider_datacurso_creditperaction');

        $this->assertSame(['text' => 1, 'image' => 30], $credit->get_setting());
        $this->assertSame(
            ['value' => 1, 'unit' => 'hours'],
            $this->find($page, 'ratelimit_aiprovider_datacurso_window')->get_setting()
        );

        local\limit_settings::save_credit_settings('aiprovider_datacurso', true, 9, 1, 'hours', ['text' => 2, 'image' => 5]);
        $this->assertSame(['text' => 2, 'image' => 5], $credit->get_setting());
    }

    /**
     * The page points to the plugins list for the limits of the other plugins, not to the removed tab.
     */
    public function test_page_links_to_the_plugins_list(): void {
        $this->resetAfterTest();
        $page = $this->get_settings_page();

        $html = $this->find($page, 'ratelimits_moved')->output_html('');

        $this->assertStringContainsString('tab=pluginslist', $html);
        $this->assertStringNotContainsString('tab=config', $html);
    }
}
