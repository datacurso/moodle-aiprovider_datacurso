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

require_once(__DIR__ . '/../fixtures/silent_site_config_service.php');

/**
 * Tests for the provider's own entry in the plugins list, per scope (Moodle Workplace).
 *
 * On the site scope the entry is the core AI provider (switch and credit limit of the site). On a tenant scope it is
 * the tenant switch of {@see provider_status} and the tenant configuration page, where the tenant license key, switch
 * and limit live.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\provider_settings
 */
final class provider_settings_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        \core\di::set(
            \aiprovider_datacurso\local\service\site_config_service::class,
            new \aiprovider_datacurso\silent_site_config_service()
        );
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
     * Only the provider's own component is the provider.
     */
    public function test_is_provider(): void {
        $this->assertTrue(provider_settings::is_provider('aiprovider_datacurso'));
        $this->assertFalse(provider_settings::is_provider('aiprovider_openai'));
        $this->assertFalse(provider_settings::is_provider('local_forum_ai'));
    }

    /**
     * The site scope is tenant 0; on a site without tenancy it is the only scope.
     */
    public function test_is_site_scope(): void {
        $this->assertTrue(provider_settings::is_site_scope(tenant_resolver::NO_TENANT));
        $this->assertFalse(provider_settings::is_site_scope(7));
    }

    /**
     * The settings link of the site scope opens the credit limit page of the provider; the one of a tenant opens the
     * tenant configuration page of that tenant.
     */
    public function test_settings_url_per_scope(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $site = provider_settings::settings_url(tenant_resolver::NO_TENANT);
        $this->assertStringContainsString('/ai/provider/datacurso/admin/plugin_settings.php', $site->out(false));
        $this->assertSame('aiprovider_datacurso', $site->get_param('component'));

        $tenant = provider_settings::settings_url(7);
        $this->assertStringContainsString('/ai/provider/datacurso/admin/settings_tenant.php', $tenant->out(false));
        $this->assertNull($tenant->get_param('component'));

        if (tenant_resolver::is_tenancy_available()) {
            $this->assertSame('0', (string) $site->get_param('tenantid'));
            $this->assertSame('7', (string) $tenant->get_param('tenantid'));
        } else {
            $this->assertNull($site->get_param('tenantid'));
        }
    }

    /**
     * The site row is the core AI provider: its state is the one of the AI providers page and it links to the credit
     * limit page of the provider.
     */
    public function test_site_row_follows_the_core_provider(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $row = provider_settings::get_overview_row(tenant_resolver::NO_TENANT);
        $this->assertSame('aiprovider_datacurso', $row['component']);
        $this->assertSame(get_string('pluginname', 'aiprovider_datacurso'), $row['name']);
        $this->assertSame(get_string('plugindesc_provider', 'aiprovider_datacurso'), $row['description']);
        $this->assertSame('https://moodle.org/plugins/aiprovider_datacurso', $row['url']);
        $this->assertTrue($row['installed']);
        $this->assertFalse($row['enabled']);
        $this->assertTrue($row['hassettings']);
        $this->assertTrue($row['canswitch']);
        $this->assertSame('', $row['statusnote']);
        $this->assertSame(provider_settings::settings_url(tenant_resolver::NO_TENANT)->out(false), $row['settingsurl']);

        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        $this->assertTrue(provider_settings::get_overview_row(tenant_resolver::NO_TENANT)['enabled']);

        // A tenant that switched the provider off does not change the site row.
        provider_status::set_tenant_enabled(7, false);
        $this->assertTrue(provider_settings::get_overview_row(tenant_resolver::NO_TENANT)['enabled']);
    }

    /**
     * The tenant row is the tenant switch of the provider: the same value the tenant configuration page saves.
     * While the provider is disabled for the whole site, the row shows it disabled, offers no switch and says why.
     */
    public function test_tenant_row_follows_the_tenant_switch_and_the_site_switch(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $tenantid = $this->create_tenant() ?? 7;
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);

        $row = provider_settings::get_overview_row($tenantid);
        $this->assertTrue($row['enabled']);
        $this->assertTrue($row['canswitch']);
        $this->assertSame('', $row['statusnote']);
        $this->assertSame(provider_settings::settings_url($tenantid)->out(false), $row['settingsurl']);

        provider_status::set_tenant_enabled($tenantid, false);
        $row = provider_settings::get_overview_row($tenantid);
        $this->assertFalse($row['enabled']);
        $this->assertTrue($row['canswitch']);

        provider_status::set_tenant_enabled($tenantid, true);
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 0);
        $row = provider_settings::get_overview_row($tenantid);
        $this->assertFalse($row['enabled']);
        $this->assertFalse($row['canswitch']);
        $this->assertSame(get_string('provider_sitedisabled_note', 'aiprovider_datacurso'), $row['statusnote']);
    }

    /**
     * The site switch needs moodle/site:config: a user who only manages the provider gets no switch on the site row.
     */
    public function test_site_row_offers_no_switch_without_site_config(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        $this->assertFalse(provider_settings::get_overview_row(tenant_resolver::NO_TENANT)['canswitch']);
    }

    /**
     * The credit limit page of the provider (plugins list) is for the site scope only; a tenant is sent to its
     * tenant configuration page.
     */
    public function test_require_site_scope(): void {
        provider_settings::require_site_scope(tenant_resolver::NO_TENANT);

        $this->expectException(\moodle_exception::class);
        provider_settings::require_site_scope(7);
    }

    /**
     * The site switch changes the core state only with moodle/site:config.
     */
    public function test_set_enabled_requires_site_config(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        try {
            provider_settings::set_enabled(true);
            $this->fail('The site switch must need moodle/site:config.');
        } catch (\required_capability_exception $e) {
            $this->assertStringContainsString(get_capability_string('moodle/site:config'), $e->getMessage());
        }
        $this->assertFalse(provider_settings::is_enabled());

        $this->setAdminUser();
        $this->assertTrue(provider_settings::set_enabled(true));
        $this->assertTrue(provider_settings::is_enabled());
    }
}
