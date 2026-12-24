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
use aiprovider_datacurso\local\provider_status;
use aiprovider_datacurso\local\tenant_config;
use aiprovider_datacurso\local\tenant_resolver;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/silent_site_config_service.php');

/**
 * Tests for the web service behind the "Enabled" switch of the plugins tab.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\external\set_plugin_enabled
 */
final class set_plugin_enabled_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        \core\di::set(
            \aiprovider_datacurso\local\service\site_config_service::class,
            new \aiprovider_datacurso\silent_site_config_service()
        );
    }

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
        // Without a tenant in the call the state is saved for the tenant of the current user, not for the site.
        // Without tenancy there is only the site value.
        $name = 'plugin_enabled_local_forum_ai';
        $stored = tenant_resolver::is_tenancy_available()
            ? tenant_config::get_stored('aiprovider_datacurso', tenant_resolver::get_tenant_id(), $name)
            : get_config('aiprovider_datacurso', $name);
        $this->assertSame('0', $stored);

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
     * A site administrator switches a plugin for one tenant only; the site default and other tenants keep theirs.
     *
     * Workplace: disabling a plugin in tenant A does not disable it in tenant B.
     */
    public function test_execute_changes_only_the_tenant_asked_for(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->mark_installed('local_forum_ai');

        $result = set_plugin_enabled::execute('local_forum_ai', false, 5);
        $result = \core_external\external_api::clean_returnvalue(set_plugin_enabled::execute_returns(), $result);

        $this->assertFalse($result['enabled']);
        $this->assertSame(5, $result['tenantid']);
        $this->assertFalse(plugin_settings::is_enabled('local_forum_ai', 5));
        $this->assertTrue(plugin_settings::is_enabled('local_forum_ai', 6));
        $this->assertTrue(plugin_settings::is_enabled('local_forum_ai', 0));
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_local_forum_ai'));
    }

    /**
     * A user who manages the plugins of their own tenant cannot change another tenant.
     *
     * Workplace: a tenant administrator only manages their own tenant.
     */
    public function test_execute_refuses_another_tenant_to_a_tenant_manager(): void {
        $this->resetAfterTest();
        $this->mark_installed('local_forum_ai');

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        // Their own tenant (the single implicit tenant of a site without tenancy) is allowed.
        $result = set_plugin_enabled::execute('local_forum_ai', false);
        $this->assertFalse($result['enabled']);

        try {
            set_plugin_enabled::execute('local_forum_ai', false, 5);
            $this->fail('Another tenant must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertNull(\aiprovider_datacurso\local\tenant_config::get_stored(
            'aiprovider_datacurso',
            5,
            'plugin_enabled_local_forum_ai'
        ));
    }

    /**
     * Create a tenant, or return null when the site has no tenancy.
     *
     * @return int|null
     */
    private function create_tenant(): ?int {
        if (!tenant_resolver::is_tenancy_available()) {
            return null;
        }
        return (int) $this->getDataGenerator()->get_plugin_generator('tool_tenant')->create_tenant()->id;
    }

    /**
     * Create a user who manages the provider (manageconfig, no moodle/site:config), in a tenant when tenancy exists.
     *
     * @param int|null $tenantid Tenant to put the user in; null leaves the default.
     * @return \stdClass
     */
    private function create_tenant_manager(?int $tenantid = null): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        if ($tenantid !== null) {
            $this->getDataGenerator()->get_plugin_generator('tool_tenant')->allocate_user((int) $user->id, $tenantid);
        }
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        return $user;
    }

    /**
     * The provider is disabled on a fresh site, like any other AI provider, and nothing of this plugin enables it.
     */
    public function test_the_provider_is_disabled_on_a_fresh_site(): void {
        $this->resetAfterTest();

        $this->assertFalse(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
        $this->assertFalse(provider_settings::is_enabled());
        $this->assertArrayNotHasKey('datacurso', \core\plugininfo\aiprovider::get_enabled_plugins());
    }

    /**
     * On the site scope the switch of the provider changes its real state through the core API, the one of the AI
     * providers page.
     */
    public function test_execute_toggles_the_provider_through_core_on_the_site_scope(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, true, tenant_resolver::NO_TENANT);
        $result = \core_external\external_api::clean_returnvalue(set_plugin_enabled::execute_returns(), $result);

        $this->assertTrue($result['enabled']);
        $this->assertSame(tenant_resolver::NO_TENANT, $result['tenantid']);
        $this->assertTrue(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
        $this->assertArrayHasKey('datacurso', \core\plugininfo\aiprovider::get_enabled_plugins());
        // Core logs the change; the provider is never stored as a suite plugin.
        $this->assertTrue($DB->record_exists('config_log', ['plugin' => 'aiprovider_datacurso', 'name' => 'enabled']));
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_aiprovider_datacurso'));

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, false, tenant_resolver::NO_TENANT);
        $result = \core_external\external_api::clean_returnvalue(set_plugin_enabled::execute_returns(), $result);

        $this->assertFalse($result['enabled']);
        $this->assertFalse(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));

        $name = get_string('pluginname', 'aiprovider_datacurso');
        $notifications = \core\notification::fetch();
        $this->assertCount(2, $notifications);
        $this->assertStringContainsString(get_string('plugin_enabled', 'core_admin', $name), $notifications[0]->get_message());
        $this->assertStringContainsString(get_string('plugin_disabled', 'core_admin', $name), $notifications[1]->get_message());
    }

    /**
     * A user who manages the provider but not the site configuration can never switch the core provider: on
     * Workplace the site scope is refused to them, and without tenancy moodle/site:config is required.
     */
    public function test_execute_refuses_the_core_provider_to_a_tenant_manager(): void {
        $this->resetAfterTest();
        $this->setUser($this->create_tenant_manager($this->create_tenant()));

        try {
            set_plugin_enabled::execute(provider_settings::COMPONENT, true, tenant_resolver::NO_TENANT);
            $this->fail('The core provider must not be switched without moodle/site:config.');
        } catch (\moodle_exception $e) {
            if (tenant_resolver::is_tenancy_available()) {
                $this->assertSame('nopermissions', $e->errorcode);
            } else {
                $this->assertInstanceOf(\required_capability_exception::class, $e);
            }
        }
        $this->assertFalse(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
    }

    /**
     * A tenant manager switches the provider for their own tenant only: the tenant switch the tenant configuration
     * page saves; the core provider and the other tenants keep their state.
     */
    public function test_execute_tenant_manager_toggles_only_their_tenant_switch(): void {
        global $DB;
        $this->resetAfterTest();
        if (!tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Needs Moodle Workplace tenancy.');
        }
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        $tenanta = $this->create_tenant();
        $tenantb = $this->create_tenant();
        $this->setUser($this->create_tenant_manager($tenanta));

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, false);
        $result = \core_external\external_api::clean_returnvalue(set_plugin_enabled::execute_returns(), $result);

        $this->assertFalse($result['enabled']);
        $this->assertSame($tenanta, $result['tenantid']);
        $this->assertTrue(provider_status::is_tenant_disabled($tenanta));
        $this->assertFalse(provider_status::is_tenant_disabled($tenantb));
        $this->assertTrue(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_aiprovider_datacurso'));
        $this->assertTrue($DB->record_exists('config_log', [
            'plugin' => 'aiprovider_datacurso',
            'name' => plugin_settings::tenant_log_name(provider_status::CONFIG_NAME, $tenanta),
        ]));

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, true, $tenanta);
        $this->assertTrue($result['enabled']);
        $this->assertFalse(provider_status::is_tenant_disabled($tenanta));

        try {
            set_plugin_enabled::execute(provider_settings::COMPONENT, false, $tenantb);
            $this->fail('Another tenant must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertFalse(provider_status::is_tenant_disabled($tenantb));
        $this->assertTrue(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
    }

    /**
     * A site administrator acting on a tenant (scope selector) switches that tenant only, never the core provider.
     */
    public function test_execute_site_admin_on_a_tenant_scope_toggles_that_tenant(): void {
        $this->resetAfterTest();
        if (!tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Needs Moodle Workplace tenancy.');
        }
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        $tenantid = $this->create_tenant();

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, false, $tenantid);

        $this->assertFalse($result['enabled']);
        $this->assertTrue(provider_status::is_tenant_disabled($tenantid));
        $this->assertTrue(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
    }

    /**
     * While the provider is disabled for the whole site, the tenant switch is still saved but the answer is the
     * effective state (provider_status::is_enabled()), which stays disabled.
     */
    public function test_execute_on_a_tenant_answers_disabled_while_the_site_is_disabled(): void {
        $this->resetAfterTest();
        if (!tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Needs Moodle Workplace tenancy.');
        }
        $tenantid = $this->create_tenant();
        $this->setUser($this->create_tenant_manager($tenantid));
        provider_status::set_tenant_enabled($tenantid, false);

        $result = set_plugin_enabled::execute(provider_settings::COMPONENT, true);

        $this->assertFalse($result['enabled']);
        $this->assertFalse(provider_status::is_tenant_disabled($tenantid));
        $this->assertFalse(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
    }
}
