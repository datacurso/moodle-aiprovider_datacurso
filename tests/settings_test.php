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
 * Tests for the settings page of the provider itself: the license key only, plus the Workplace link to the tenant
 * configuration page.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\provider_settings::create_license_key_setting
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
     * Settings of the page that belong to the provider's config, keyed by their short name.
     *
     * @param \admin_settingpage $page Settings page.
     * @return array<string, \admin_setting>
     */
    private function own_settings(\admin_settingpage $page): array {
        $settings = [];
        foreach ($page->settings as $setting) {
            if ($setting->plugin === 'aiprovider_datacurso') {
                $settings[$setting->name] = $setting;
            }
        }
        return $settings;
    }

    /**
     * The page holds only the license key and the Workplace link to the tenant configuration page: the limits live on
     * the provider entry of the plugins list (site) and on the tenant configuration page (tenants).
     */
    public function test_page_has_only_the_license_key(): void {
        $this->resetAfterTest();
        $settings = $this->own_settings($this->get_settings_page());

        // Core adds the save button, the actions heading and the actions table after the plugin's own settings.
        $own = array_values(array_diff(array_keys($settings), ['savebutton', 'generals']));
        $this->assertSame(['configlink', 'licensekey'], $own);
        $this->assertInstanceOf(\admin_setting_configpasswordunmask::class, $settings['licensekey']);
        $this->assertSame(
            'aiprovider_datacurso\\local\\provider_settings::on_license_key_updated',
            $settings['licensekey']->updatedcallback
        );
        $this->assertStringContainsString(
            '/ai/provider/datacurso/admin/settings_tenant.php',
            $settings['configlink']->description
        );
    }

    /**
     * Saving a new license key from the page forgets the region resolved for the former key.
     */
    public function test_saving_the_license_key_forgets_the_region(): void {
        $this->resetAfterTest();
        $page = $this->get_settings_page();
        set_config(local\license_region::REGION, 'eu', 'aiprovider_datacurso');

        $errors = \admin_write_settings((object) ['s_aiprovider_datacurso_licensekey' => 'DC-NEW']);

        $this->assertNotEmpty($page);
        $this->assertSame(1, $errors);
        $this->assertSame('DC-NEW', get_config('aiprovider_datacurso', 'licensekey'));
        $this->assertFalse(get_config('aiprovider_datacurso', local\license_region::REGION));
    }
}
