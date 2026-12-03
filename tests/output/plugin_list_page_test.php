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

use aiprovider_datacurso\local\plugin_settings;
use aiprovider_datacurso\local\provider_settings;
use aiprovider_datacurso\local\provider_status;
use aiprovider_datacurso\local\suite_plugins;
use aiprovider_datacurso\local\tenant_resolver;

/**
 * Tests for the plugins tab of the provider reports.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\output\plugin_list_page
 * @covers \aiprovider_datacurso\local\suite_plugins::get_overview
 * @covers \aiprovider_datacurso\local\provider_settings::get_overview_row
 */
final class plugin_list_page_test extends \advanced_testcase {
    /**
     * Each suite plugin is listed with its state; the settings link for every installed plugin.
     *
     * S1: the table lists the suite plugins with Enabled and Settings columns.
     */
    public function test_rows_show_state_and_settings_link_for_every_installed_plugin(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('plugin_enabled_local_forum_ai', '0', 'aiprovider_datacurso');
        // Forum AI is installed but ships no settings extension: it still has its limits page.
        set_config('version', 2026010100, 'local_forum_ai');
        // Pretend one plugin is not installed, whatever the test site has.
        $DB->delete_records('config_plugins', ['plugin' => 'local_coursegen']);

        $rows = array_column(suite_plugins::get_overview(), null, 'component');

        $this->assertCount(count(suite_plugins::get_all()), $rows);
        $this->assertSame(array_keys(suite_plugins::get_all()), array_keys($rows));

        $coursegen = $rows['local_coursegen'];
        $this->assertFalse($coursegen['installed']);
        $this->assertFalse($coursegen['hassettings']);
        $this->assertSame('', $coursegen['settingsurl']);

        $forumai = $rows['local_forum_ai'];
        $this->assertTrue($forumai['installed']);
        $this->assertFalse($forumai['enabled']);
        $this->assertTrue($forumai['hassettings']);
        $this->assertStringContainsString('plugin_settings.php', $forumai['settingsurl']);
        $this->assertStringContainsString('component=local_forum_ai', $forumai['settingsurl']);

        foreach ($rows as $component => $row) {
            $this->assertSame(get_string(suite_plugins::get($component)['namestring'], 'aiprovider_datacurso'), $row['name']);
            $this->assertSame('https://moodle.org/plugins/' . $component, $row['url']);
            $this->assertSame($component !== 'local_forum_ai', $row['enabled']);
            $this->assertSame($row['installed'], $row['hassettings']);
            if ($row['hassettings']) {
                $params = ['component' => $component];
                if (\aiprovider_datacurso\local\tenant_resolver::is_tenancy_available()) {
                    $params['tenantid'] = plugin_settings::resolve_tenant();
                }
                $expected = new \moodle_url('/ai/provider/datacurso/admin/plugin_settings.php', $params);
                $this->assertSame($expected->out(false), $row['settingsurl']);
            } else {
                $this->assertSame('', $row['settingsurl']);
            }
        }
    }

    /**
     * The renderable exports the rows with the switch context of installed plugins and the link title.
     *
     * S1: template context of the plugins table.
     */
    public function test_export_for_template(): void {
        global $PAGE;

        $installed = [
            'component' => 'local_jedomi',
            'name' => 'Jedomi',
            'description' => 'Desc',
            'url' => 'https://moodle.org/plugins/local_jedomi',
            'installed' => true,
            'enabled' => false,
            'hassettings' => true,
            'settingsurl' => 'https://example.com/settings',
        ];
        $missing = [
            'component' => 'report_lifestory',
            'name' => 'Life Story',
            'description' => 'Desc',
            'url' => 'https://moodle.org/plugins/report_lifestory',
            'installed' => false,
            'enabled' => true,
            'hassettings' => false,
            'settingsurl' => '',
        ];
        $page = new plugin_list_page(['local_jedomi' => $installed, 'report_lifestory' => $missing]);
        $data = $page->export_for_template($PAGE->get_renderer('core'));

        $this->assertTrue($data['hasplugins']);
        $this->assertCount(2, $data['plugins']);

        [$jedomi, $lifestory] = $data['plugins'];
        foreach ($installed as $key => $value) {
            $this->assertSame($value, $jedomi[$key]);
        }
        $this->assertSame(get_string('pluginlink_title', 'aiprovider_datacurso', 'Jedomi'), $jedomi['linktitle']);

        // An installed plugin gets a switch that carries what the JS needs to call the web service.
        $this->assertTrue($jedomi['hastoggle']);
        $toggle = $jedomi['toggle'];
        $this->assertSame('aiprovider_datacurso-plugin-toggle-local_jedomi', $toggle['id']);
        $this->assertFalse($toggle['checked']);
        $this->assertSame(get_string('enableplugin', 'core_admin', 'Jedomi'), $toggle['label']);
        $this->assertSame($toggle['label'], $toggle['title']);
        $this->assertSame('sr-only', $toggle['labelclasses']);
        $this->assertSame([
            ['name' => 'action', 'value' => 'aiprovider_datacurso/plugin_list/toggle-enabled'],
            ['name' => 'component', 'value' => 'local_jedomi'],
            ['name' => 'name', 'value' => 'Jedomi'],
            ['name' => 'state', 'value' => 0],
        ], $toggle['dataattributes']);

        // A plugin that is not installed has no switch.
        $this->assertFalse($lifestory['hastoggle']);
        $this->assertArrayNotHasKey('toggle', $lifestory);
        $this->assertSame(get_string('pluginlink_title', 'aiprovider_datacurso', 'Life Story'), $lifestory['linktitle']);

        $empty = (new plugin_list_page([]))->export_for_template($PAGE->get_renderer('core'));
        $this->assertFalse($empty['hasplugins']);
        $this->assertSame([], $empty['plugins']);
    }

    /**
     * An enabled plugin gets a checked switch labelled "Disable ...".
     *
     * S1: the switch label follows the state, as in the core AI tables.
     */
    public function test_export_for_template_labels_an_enabled_plugin_switch_with_disable(): void {
        global $PAGE;

        $row = [
            'component' => 'local_forum_ai',
            'name' => 'Forum AI',
            'description' => 'Desc',
            'url' => 'https://moodle.org/plugins/local_forum_ai',
            'installed' => true,
            'enabled' => true,
            'hassettings' => false,
            'settingsurl' => '',
        ];
        $data = (new plugin_list_page([$row]))->export_for_template($PAGE->get_renderer('core'));
        $toggle = $data['plugins'][0]['toggle'];

        $this->assertTrue($toggle['checked']);
        $this->assertSame(get_string('disableplugin', 'core_admin', 'Forum AI'), $toggle['label']);
        $this->assertSame(['name' => 'state', 'value' => 1], $toggle['dataattributes'][3]);
    }

    /**
     * The rows show the state of the scope asked for and link to the settings of that scope.
     *
     * Workplace: the plugins tab shows the state of one tenant, or the site default.
     */
    public function test_rows_show_the_state_of_the_tenant_asked_for(): void {
        $this->resetAfterTest();

        set_config('version', 2026010100, 'local_forum_ai');
        plugin_settings::set_enabled('local_forum_ai', false);
        plugin_settings::set_enabled('local_forum_ai', true, 7);

        $site = array_column(suite_plugins::get_overview(0), null, 'component');
        $tenant = array_column(suite_plugins::get_overview(7), null, 'component');
        $other = array_column(suite_plugins::get_overview(8), null, 'component');

        $this->assertFalse($site['local_forum_ai']['enabled']);
        $this->assertTrue($tenant['local_forum_ai']['enabled']);
        $this->assertFalse($other['local_forum_ai']['enabled']);

        // The settings link of an installed plugin opens the page for the scope shown. Without Workplace tenancy
        // (plain Moodle, as in CI) there is a single scope and the link carries no tenant.
        $this->assertTrue($tenant['local_forum_ai']['hassettings']);
        if (!\aiprovider_datacurso\local\tenant_resolver::is_tenancy_available()) {
            $this->assertStringNotContainsString('tenantid=', $tenant['local_forum_ai']['settingsurl']);
            return;
        }
        $this->assertStringContainsString('tenantid=7', $tenant['local_forum_ai']['settingsurl']);
        $this->assertStringContainsString('tenantid=0', $site['local_forum_ai']['settingsurl']);
        $this->assertStringContainsString('tenantid=8', $other['local_forum_ai']['settingsurl']);
    }

    /**
     * The switch carries the scope it changes, and users who cannot manage the plugins get no switch.
     *
     * Workplace: the in-place switch changes the scope shown on the tab.
     */
    public function test_export_for_template_carries_the_scope_and_hides_switches_from_viewers(): void {
        global $PAGE;

        $row = [
            'component' => 'local_forum_ai',
            'name' => 'Forum AI',
            'description' => 'Desc',
            'url' => 'https://moodle.org/plugins/local_forum_ai',
            'installed' => true,
            'enabled' => true,
            'hassettings' => false,
            'settingsurl' => '',
        ];
        $data = (new plugin_list_page([$row], 7, 'Notice'))->export_for_template($PAGE->get_renderer('core'));
        $this->assertSame(['name' => 'tenantid', 'value' => 7], $data['plugins'][0]['toggle']['dataattributes'][4]);
        $this->assertSame('Notice', $data['scopenotice']);
        $this->assertSame('', $data['scopeselector']);

        $data = (new plugin_list_page([$row], 7, '', null, false))->export_for_template($PAGE->get_renderer('core'));
        $this->assertFalse($data['plugins'][0]['hastoggle']);
        $this->assertArrayNotHasKey('toggle', $data['plugins'][0]);
    }

    /**
     * On the site scope the tab lists the provider first, always installed, with the state of the core AI provider,
     * its switch and the link to its credit limit page, followed by the nine suite plugins.
     */
    public function test_the_provider_is_the_first_row(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();

        $data = plugin_list_page::create(tenant_resolver::NO_TENANT)->export_for_template($PAGE->get_renderer('core'));

        $this->assertCount(10, $data['plugins']);
        $components = array_column($data['plugins'], 'component');
        $this->assertSame(provider_settings::COMPONENT, $components[0]);
        $this->assertSame(array_keys(suite_plugins::get_all()), array_slice($components, 1));

        $provider = $data['plugins'][0];
        $name = get_string('pluginname', 'aiprovider_datacurso');
        $this->assertSame($name, $provider['name']);
        $this->assertSame(get_string('plugindesc_provider', 'aiprovider_datacurso'), $provider['description']);
        $this->assertSame('https://moodle.org/plugins/aiprovider_datacurso', $provider['url']);
        $this->assertTrue($provider['installed']);
        $this->assertFalse($provider['enabled']);
        $this->assertTrue($provider['hassettings']);
        $this->assertStringContainsString('/ai/provider/datacurso/admin/plugin_settings.php', $provider['settingsurl']);
        $this->assertStringContainsString('component=aiprovider_datacurso', $provider['settingsurl']);
        $this->assertTrue($provider['hastoggle']);
        $this->assertSame(get_string('enableplugin', 'core_admin', $name), $provider['toggle']['label']);

        // The switch follows the state of the AI providers page.
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        $data = plugin_list_page::create(tenant_resolver::NO_TENANT)->export_for_template($PAGE->get_renderer('core'));
        $this->assertTrue($data['plugins'][0]['enabled']);
        $this->assertTrue($data['plugins'][0]['toggle']['checked']);
    }

    /**
     * On a tenant scope the provider row is the tenant switch: it carries the tenant, links to the tenant
     * configuration page and, while the provider is disabled for the whole site, offers no switch and says why.
     *
     * Workplace: a tenant manager sees and switches only the provider of their own tenant.
     */
    public function test_the_provider_row_of_a_tenant_manager(): void {
        global $PAGE;
        $this->resetAfterTest();
        if (!tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Needs Moodle Workplace tenancy.');
        }
        $tenants = $this->getDataGenerator()->get_plugin_generator('tool_tenant');
        $tenantid = (int) $tenants->create_tenant()->id;
        $user = $this->getDataGenerator()->create_user();
        $tenants->allocate_user((int) $user->id, $tenantid);
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);

        $provider = plugin_list_page::create($tenantid)->export_for_template($PAGE->get_renderer('core'))['plugins'][0];

        $this->assertSame(provider_settings::COMPONENT, $provider['component']);
        $this->assertTrue($provider['enabled']);
        $this->assertTrue($provider['hastoggle']);
        $this->assertContains(['name' => 'tenantid', 'value' => $tenantid], $provider['toggle']['dataattributes']);
        $this->assertStringContainsString('/ai/provider/datacurso/admin/settings_tenant.php', $provider['settingsurl']);
        $this->assertStringContainsString('tenantid=' . $tenantid, $provider['settingsurl']);

        provider_status::set_tenant_enabled($tenantid, false);
        $provider = plugin_list_page::create($tenantid)->export_for_template($PAGE->get_renderer('core'))['plugins'][0];
        $this->assertFalse($provider['enabled']);
        $this->assertTrue($provider['hastoggle']);

        \core\plugininfo\aiprovider::enable_plugin('datacurso', 0);
        provider_status::set_tenant_enabled($tenantid, true);
        $provider = plugin_list_page::create($tenantid)->export_for_template($PAGE->get_renderer('core'))['plugins'][0];
        $this->assertFalse($provider['enabled']);
        $this->assertFalse($provider['hastoggle']);
        $this->assertSame(get_string('provider_sitedisabled_note', 'aiprovider_datacurso'), $provider['statusnote']);

        // The site scope is not theirs: no switch at all.
        $provider = plugin_list_page::create(tenant_resolver::NO_TENANT)
            ->export_for_template($PAGE->get_renderer('core'))['plugins'][0];
        $this->assertFalse($provider['hastoggle']);
    }
}
