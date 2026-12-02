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
use aiprovider_datacurso\local\suite_plugins;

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
     * Each suite plugin is listed with its state; every installed plugin has a settings link.
     *
     * S1: the table lists the nine plugins with Enabled and Settings columns.
     */
    public function test_rows_show_state_and_a_settings_link_for_every_installed_plugin(): void {
        global $DB;
        $this->resetAfterTest();

        set_config('plugin_enabled_local_forum_ai', '0', 'aiprovider_datacurso');
        // Forum AI is installed and ships no settings extension: it still has its limits page.
        set_config('version', 2026010100, 'local_forum_ai');
        // Pretend one plugin is not installed, whatever the test site has.
        $DB->delete_records('config_plugins', ['plugin' => 'local_coursegen']);

        $rows = array_column(suite_plugins::get_overview(), null, 'component');

        $this->assertCount(9, $rows);
        $this->assertSame(array_keys(suite_plugins::get_all()), array_keys($rows));

        $coursegen = $rows['local_coursegen'];
        $this->assertFalse($coursegen['installed']);
        $this->assertFalse($coursegen['hassettings']);
        $this->assertSame('', $coursegen['settingsurl']);

        $forumai = $rows['local_forum_ai'];
        $this->assertTrue($forumai['installed']);
        $this->assertFalse($forumai['enabled']);
        $this->assertTrue($forumai['hassettings']);
        $this->assertSame(
            (new \moodle_url('/ai/provider/datacurso/admin/plugin_settings.php', ['component' => 'local_forum_ai']))->out(false),
            $forumai['settingsurl']
        );

        foreach ($rows as $component => $row) {
            $this->assertSame(get_string(suite_plugins::get($component)['namestring'], 'aiprovider_datacurso'), $row['name']);
            $this->assertSame('https://moodle.org/plugins/' . $component, $row['url']);
            $this->assertSame($component !== 'local_forum_ai', $row['enabled']);
            $this->assertSame($row['installed'] && plugin_settings::has_settings($component), $row['hassettings']);
            if ($row['hassettings']) {
                $expected = new \moodle_url('/ai/provider/datacurso/admin/plugin_settings.php', ['component' => $component]);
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
     * The tab lists the provider first, always installed, followed by the nine suite plugins. Without a Datacurso
     * instance it is disabled, has no switch and its settings link leads to the AI providers page.
     */
    public function test_the_provider_is_the_first_row(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();

        $data = plugin_list_page::create()->export_for_template($PAGE->get_renderer('core'));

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
        $providersurl = new \moodle_url('/admin/settings.php', ['section' => 'aiprovider']);
        $this->assertSame($providersurl->out(false), $provider['settingsurl']);
        $this->assertFalse($provider['hastoggle']);
        $this->assertArrayNotHasKey('toggle', $provider);
        $this->assertArrayNotHasKey('toggleable', $provider);
    }

    /**
     * With a Datacurso instance the provider row has a switch that follows the instance state, and its settings link
     * opens the instance form, where its license key and the limits of its own actions are.
     */
    public function test_the_provider_row_follows_its_instance(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $manager = new \core_ai\manager($DB);
        $instance = $manager->create_provider_instance(
            classname: \aiprovider_datacurso\provider::class,
            name: 'Datacurso',
            enabled: false,
            config: ['licensekey' => 'test-key'],
        );
        $name = get_string('pluginname', 'aiprovider_datacurso');

        $provider = plugin_list_page::create()->export_for_template($PAGE->get_renderer('core'))['plugins'][0];

        $this->assertFalse($provider['enabled']);
        $this->assertTrue($provider['hastoggle']);
        $this->assertFalse($provider['toggle']['checked']);
        $this->assertSame(get_string('enableplugin', 'core_admin', $name), $provider['toggle']['label']);
        $returnurl = new \moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'pluginslist']);
        $settingsurl = new \moodle_url('/ai/configure.php', [
            'id' => $instance->id,
            'returnurl' => $returnurl->out_as_local_url(false),
        ]);
        $this->assertSame($settingsurl->out(false), $provider['settingsurl']);

        // The switch follows the state of the AI providers page.
        $manager->enable_provider_instance($instance);
        $provider = plugin_list_page::create()->export_for_template($PAGE->get_renderer('core'))['plugins'][0];
        $this->assertTrue($provider['enabled']);
        $this->assertTrue($provider['toggle']['checked']);
        $this->assertSame(get_string('disableplugin', 'core_admin', $name), $provider['toggle']['label']);
    }
}
