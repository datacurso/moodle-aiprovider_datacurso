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

namespace aiprovider_datacurso\output;

/**
 * Tests for the Configuration tab of the provider reports.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\output\config_page
 */
final class config_page_test extends \advanced_testcase {
    /**
     * The tab only links to the Moodle settings page of the provider, in a new browser tab, and holds no form.
     */
    public function test_tab_links_only_to_the_provider_settings_in_a_new_tab(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);

        $html = $PAGE->get_renderer('core')->render(new config_page());

        $this->assertStringContainsString('/admin/settings.php?section=aiprovider_datacurso', $html);
        $this->assertMatchesRegularExpression(
            '~<a[^>]+href="[^"]*section=aiprovider_datacurso"[^>]*target="_blank"[^>]*rel="noopener noreferrer"~',
            $html
        );
        $this->assertStringNotContainsString('tab=pluginslist', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    /**
     * An enabled provider is reported as enabled, without the warning.
     */
    public function test_enabled_provider_shows_no_warning(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);

        $data = (new config_page())->export_for_template($GLOBALS['PAGE']->get_renderer('core'));
        $html = $GLOBALS['PAGE']->get_renderer('core')->render(new config_page());

        $this->assertTrue($data['providerenabled']);
        $this->assertStringContainsString(get_string('config_provider_enabled', 'aiprovider_datacurso'), $html);
        $this->assertStringNotContainsString('alert-warning', $html);
    }

    /**
     * A disabled provider shows a warning: the license is not enough, with a link to the AI providers page.
     */
    public function test_disabled_provider_shows_a_warning_with_the_providers_link(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 0);

        $data = (new config_page())->export_for_template($GLOBALS['PAGE']->get_renderer('core'));
        $html = $GLOBALS['PAGE']->get_renderer('core')->render(new config_page());

        $this->assertFalse($data['providerenabled']);
        $this->assertStringContainsString('alert-warning', $html);
        $this->assertStringContainsString('/admin/settings.php?section=aiprovider"', $html);
        $this->assertStringContainsString('license key alone is not enough', $html);
    }
    /**
     * A user who may manage the configuration but not the Moodle site settings is sent to the tenant settings page.
     */
    public function test_user_without_site_config_gets_the_tenant_settings_page(): void {
        global $PAGE;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        $data = (new config_page())->export_for_template($PAGE->get_renderer('core'));

        $this->assertStringContainsString('/ai/provider/datacurso/admin/settings_tenant.php', $data['settingsurl']);
    }
}
