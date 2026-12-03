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

namespace aiprovider_datacurso\external;

use aiprovider_datacurso\local\plugin_settings;
use aiprovider_datacurso\local\provider_settings;
use aiprovider_datacurso\provider;

/**
 * Tests for the web service behind the "Enabled" switch of the plugins tab.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\external\set_plugin_enabled
 * @covers \aiprovider_datacurso\local\provider_settings
 */
final class set_plugin_enabled_test extends \advanced_testcase {
    /**
     * Mark a suite plugin as installed on the test site, whatever the site has.
     *
     * @param string $component Frankenstyle component name.
     * @return void
     */
    private function mark_installed(string $component): void {
        set_config('version', 2026010100, $component);
    }

    /**
     * The switch disables and enables an installed plugin, and the answer carries the new state.
     *
     * S6: the state changes without leaving the plugins tab.
     */
    public function test_execute_toggles_the_state_of_an_installed_plugin(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->mark_installed('local_forum_ai');

        $result = set_plugin_enabled::execute('local_forum_ai', false);
        $result = \core_external\external_api::clean_returnvalue(set_plugin_enabled::execute_returns(), $result);

        $this->assertFalse($result['enabled']);
        $this->assertFalse(plugin_settings::is_enabled('local_forum_ai'));
        $this->assertSame('0', get_config('aiprovider_datacurso', 'plugin_enabled_local_forum_ai'));

        $result = set_plugin_enabled::execute('local_forum_ai', true);
        $result = \core_external\external_api::clean_returnvalue(set_plugin_enabled::execute_returns(), $result);

        $this->assertTrue($result['enabled']);
        $this->assertTrue(plugin_settings::is_enabled('local_forum_ai'));

        // The change is confirmed with a notification, as the core AI tables do.
        $notifications = \core\notification::fetch();
        $this->assertCount(2, $notifications);
        $this->assertStringContainsString(
            get_string('plugin_disabled', 'core_admin', get_string('pluginname_forum_ai', 'aiprovider_datacurso')),
            $notifications[0]->get_message()
        );
        $this->assertStringContainsString(
            get_string('plugin_enabled', 'core_admin', get_string('pluginname_forum_ai', 'aiprovider_datacurso')),
            $notifications[1]->get_message()
        );
    }

    /**
     * A user who can only view the reports cannot flip the switch.
     *
     * S6: manageconfig is required.
     */
    public function test_execute_requires_manageconfig(): void {
        $this->resetAfterTest();
        $this->mark_installed('local_forum_ai');

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:viewreports', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        $this->expectException(\required_capability_exception::class);
        set_plugin_enabled::execute('local_forum_ai', false);
    }

    /**
     * A component outside the suite list is rejected and nothing is written.
     *
     * S6: only suite plugins can be switched.
     */
    public function test_execute_rejects_components_outside_the_list(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        try {
            set_plugin_enabled::execute('mod_forum', false);
            $this->fail('A component outside the suite must be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsuiteplugin', $e->errorcode);
        }
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_mod_forum'));
    }

    /**
     * A suite plugin that is not installed has no switch, so the service refuses it.
     *
     * S6: only installed plugins can be switched.
     */
    public function test_execute_rejects_plugins_that_are_not_installed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $DB->delete_records('config_plugins', ['plugin' => 'local_coursegen']);

        try {
            set_plugin_enabled::execute('local_coursegen', false);
            $this->fail('A plugin that is not installed must be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertSame('pluginnotinstalled', $e->errorcode);
        }
        $this->assertTrue(plugin_settings::is_enabled('local_coursegen'));
    }

    /**
     * Create a Datacurso provider instance on the test site.
     *
     * @param bool $enabled Whether the instance is enabled.
     * @return \core_ai\provider
     */
    private function create_instance(bool $enabled): \core_ai\provider {
        global $DB;
        return (new \core_ai\manager($DB))->create_provider_instance(
            classname: provider::class,
            name: 'Datacurso',
            enabled: $enabled,
            config: ['licensekey' => 'test-key'],
        );
    }

    /**
     * The provider is disabled on a fresh site, which has no Datacurso instance, and nothing of this plugin enables it.
     */
    public function test_the_provider_is_disabled_on_a_fresh_site(): void {
        $this->resetAfterTest();

        $this->assertFalse(provider_settings::has_instance());
        $this->assertFalse(provider_settings::is_enabled());
    }

    /**
     * The switch of the provider changes the state of its instance through the core AI manager, the one of the AI
     * providers page, and it is never stored as a suite plugin state.
     */
    public function test_execute_toggles_the_provider_instance_through_core(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $instance = $this->create_instance(false);

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, true);
        $result = \core_external\external_api::clean_returnvalue(set_plugin_enabled::execute_returns(), $result);

        $this->assertTrue($result['enabled']);
        $this->assertTrue(provider_settings::is_enabled());
        $this->assertSame(1, (int) $DB->get_field('ai_providers', 'enabled', ['id' => $instance->id]));
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_aiprovider_datacurso'));

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, false);
        $result = \core_external\external_api::clean_returnvalue(set_plugin_enabled::execute_returns(), $result);

        $this->assertFalse($result['enabled']);
        $this->assertFalse(provider_settings::is_enabled());
        $this->assertSame(0, (int) $DB->get_field('ai_providers', 'enabled', ['id' => $instance->id]));

        $name = get_string('pluginname', 'aiprovider_datacurso');
        $notifications = \core\notification::fetch();
        $this->assertCount(2, $notifications);
        $this->assertStringContainsString(get_string('plugin_enabled', 'core_admin', $name), $notifications[0]->get_message());
        $this->assertStringContainsString(get_string('plugin_disabled', 'core_admin', $name), $notifications[1]->get_message());
    }

    /**
     * Disabling the provider disables every enabled Datacurso instance, so it is no longer enabled anywhere; enabling
     * it again enables only one.
     */
    public function test_disabling_the_provider_disables_every_enabled_instance(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $first = $this->create_instance(true);
        $second = $this->create_instance(true);

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, false);

        $this->assertFalse($result['enabled']);
        $this->assertSame(0, (int) $DB->get_field('ai_providers', 'enabled', ['id' => $first->id]));
        $this->assertSame(0, (int) $DB->get_field('ai_providers', 'enabled', ['id' => $second->id]));

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, true);

        $this->assertTrue($result['enabled']);
        $this->assertSame(1, $DB->count_records('ai_providers', ['provider' => provider::class, 'enabled' => 1]));
    }

    /**
     * Switching the provider to the state it already has changes nothing and queues no notification.
     */
    public function test_execute_on_the_current_provider_state_queues_nothing(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->create_instance(true);

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, true);

        $this->assertTrue($result['enabled']);
        $this->assertSame([], \core\notification::fetch());
    }

    /**
     * Without a Datacurso instance there is nothing to switch: the service says so and creates none.
     */
    public function test_execute_provider_without_an_instance_is_refused(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        try {
            set_plugin_enabled::execute(provider_settings::COMPONENT, true);
            $this->fail('The provider cannot be switched without an instance.');
        } catch (\moodle_exception $e) {
            $this->assertSame('provider_noinstance', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('ai_providers', ['provider' => provider::class]));
    }

    /**
     * Switching the provider also needs moodle/site:config, as on the core AI providers page.
     */
    public function test_execute_provider_requires_site_config(): void {
        $this->resetAfterTest();
        $this->create_instance(false);

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        try {
            set_plugin_enabled::execute(provider_settings::COMPONENT, true);
            $this->fail('The provider must not be switched without moodle/site:config.');
        } catch (\required_capability_exception $e) {
            $this->assertStringContainsString(get_capability_string('moodle/site:config'), $e->getMessage());
        }
        $this->assertFalse(provider_settings::is_enabled());
    }
}
