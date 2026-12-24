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

namespace aiprovider_datacurso\form;

use aiprovider_datacurso\local\service\site_config_service;

/**
 * Tests for the tenant-aware configuration form.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Industria Elearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\form\settings_tenant_form
 */
final class settings_tenant_form_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        // Saving the page registers the limits with the token manager: no test may reach a real one.
        \core\di::set(site_config_service::class, $this->registrations());
    }

    /**
     * A registration service that only records what it was asked to register.
     *
     * @return site_config_service
     */
    private function registrations(): site_config_service {
        return new class extends site_config_service {
            /** @var array<int, int|null> Scope of every registration asked for. */
            public array $asked = [];

            #[\Override]
            public function sync_with_notice(?int $tenantid = null): void {
                $this->asked[] = $tenantid;
            }
        };
    }

    /**
     * Saving registers the licence of the tenant; a change of licence or of the switch registers every licence again.
     */
    public function test_saving_registers_the_limits_again(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!\aiprovider_datacurso\local\tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Needs Moodle Workplace tenancy.');
        }
        $tenantid = (int) $this->getDataGenerator()->get_plugin_generator('tool_tenant')->create_tenant()->id;
        $service = \core\di::get(site_config_service::class);

        settings_tenant_form::save((object) ['provider_enabled' => 1, 'licensekey' => 'TENANT-KEY'], $tenantid);
        settings_tenant_form::save((object) ['provider_enabled' => 1, 'licensekey' => 'TENANT-KEY'], $tenantid);
        settings_tenant_form::save((object) ['provider_enabled' => 0, 'licensekey' => 'TENANT-KEY'], $tenantid);

        $this->assertSame([null, $tenantid, null], $service->asked);
    }

    /**
     * A negative per-action credit cost is rejected.
     *
     * MDL-UNIT-004: validation of the per-action credit costs.
     */
    public function test_validation_rejects_negative_credit(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new settings_tenant_form();

        $errors = $form->validation(['credit' => ['aiprovider_datacurso' => ['image' => -1]]], []);

        $this->assertArrayHasKey('credit[aiprovider_datacurso][image]', $errors);
        $this->assertNotEmpty($errors['credit[aiprovider_datacurso][image]']);
    }

    /**
     * A valid (non-negative) per-action credit cost passes validation without error.
     *
     * MDL-UNIT-004: valid per-action credit costs produce no validation errors.
     */
    public function test_validation_accepts_non_negative_credit(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new settings_tenant_form();

        $errors = $form->validation(['credit' => ['aiprovider_datacurso' => ['image' => 30]]], []);

        $this->assertSame([], $errors);
    }

    /**
     * The page keeps only the limit of the provider's own actions: the limits of each suite plugin live on its own
     * settings page.
     */
    public function test_only_the_provider_own_limit_is_on_the_page(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new settings_tenant_form();
        $mform = (new \ReflectionProperty($form, '_form'))->getValue($form);

        $this->assertTrue($mform->elementExists('licensekey'));
        $this->assertTrue($mform->elementExists('ratelimit_aiprovider_datacurso_enable'));
        $this->assertTrue($mform->elementExists('credit[aiprovider_datacurso][image]'));
        $this->assertFalse($mform->elementExists('ratelimit_local_socialcert_enable'));
        $this->assertFalse($mform->elementExists('ratelimit_local_socialcert_requests_enable'));
        $this->assertFalse($mform->elementExists('credit[local_coursegen][course_image]'));
    }

    /**
     * The provider's own limit is prefilled and saved as the plugin settings pages read it, and saving the page
     * leaves the limits of the suite plugins as they are.
     */
    public function test_saving_keeps_the_limits_of_the_suite_plugins(): void {
        $this->resetAfterTest();
        $tenantid = $this->login_tenant_admin();
        \aiprovider_datacurso\local\limit_settings::save_credit_settings(
            'local_socialcert',
            true,
            50,
            2,
            'days',
            ['default' => 4],
            $tenantid
        );

        settings_tenant_form::save((object) [
            'licensekey' => '',
            'ratelimit_aiprovider_datacurso_enable' => 1,
            'ratelimit_aiprovider_datacurso_limit' => 300,
            'ratelimit_aiprovider_datacurso_window_value' => 3,
            'ratelimit_aiprovider_datacurso_window_unit' => 'minutes',
            'credit' => ['aiprovider_datacurso' => ['text' => 2, 'image' => 40]],
        ]);

        $own = \aiprovider_datacurso\local\limit_settings::get_credit_settings('aiprovider_datacurso', $tenantid);
        $this->assertSame(
            [
                'enable' => 1,
                'limit' => 300,
                'windowvalue' => 3,
                'windowunit' => 'minutes',
                'credit' => ['text' => 2, 'image' => 40],
            ],
            $own
        );
        $this->assertSame(
            ['enable' => 1, 'limit' => 50, 'windowvalue' => 2, 'windowunit' => 'days', 'credit' => ['default' => 4]],
            \aiprovider_datacurso\local\limit_settings::get_credit_settings('local_socialcert', $tenantid)
        );

        $form = new settings_tenant_form();
        $data = (new \ReflectionMethod($form, 'get_initial_data'))->invoke($form);
        $this->assertSame(300, $data->ratelimit_aiprovider_datacurso_limit);
        $this->assertSame('minutes', $data->ratelimit_aiprovider_datacurso_window_unit);
        $this->assertSame(['aiprovider_datacurso' => ['text' => 2, 'image' => 40]], $data->credit);
    }

    /**
     * Create a user who may change the configuration, in a new tenant when tenancy is available, and log in as them.
     *
     * @return int Tenant of the user.
     */
    private function login_tenant_admin(): int {
        $user = $this->getDataGenerator()->create_user();
        if (\aiprovider_datacurso\local\tenant_resolver::is_tenancy_available()) {
            $tenants = $this->getDataGenerator()->get_plugin_generator('tool_tenant');
            $tenants->allocate_user((int) $user->id, (int) $tenants->create_tenant()->id);
        }
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, \context_system::instance()->id);
        role_assign($roleid, $user->id, \context_system::instance()->id);
        $this->setUser($user);
        return \aiprovider_datacurso\local\tenant_resolver::get_tenant_id((int) $user->id);
    }

    /**
     * A site administrator acting on a tenant from the plugins list (scope selector) edits that tenant: its switch,
     * its license key and the limit of the provider's own actions. Their own tenant and the site keep their values.
     *
     * Workplace: the provider row of a tenant scope links to settings_tenant.php?tenantid=<tenant>.
     */
    public function test_site_admin_saves_the_tenant_asked_for(): void {
        $this->resetAfterTest();
        if (!\aiprovider_datacurso\local\tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Needs Moodle Workplace tenancy.');
        }
        $this->setAdminUser();
        $owntenant = \aiprovider_datacurso\local\tenant_resolver::get_tenant_id();
        $tenantid = (int) $this->getDataGenerator()->get_plugin_generator('tool_tenant')->create_tenant()->id;

        $saved = settings_tenant_form::save((object) [
            'provider_enabled' => 0,
            'licensekey' => 'TENANT-KEY',
            'ratelimit_aiprovider_datacurso_enable' => 1,
            'ratelimit_aiprovider_datacurso_limit' => 77,
        ], $tenantid);

        $this->assertSame($tenantid, $saved);
        $this->assertTrue(\aiprovider_datacurso\local\provider_status::is_tenant_disabled($tenantid));
        $this->assertFalse(\aiprovider_datacurso\local\provider_status::is_tenant_disabled($owntenant));
        $this->assertSame(
            'TENANT-KEY',
            \aiprovider_datacurso\local\tenant_config::get_stored('aiprovider_datacurso', $tenantid, 'licensekey')
        );
        $this->assertNull(\aiprovider_datacurso\local\tenant_config::get_stored('aiprovider_datacurso', $owntenant, 'licensekey'));
        $credit = \aiprovider_datacurso\local\limit_settings::get_credit_settings('aiprovider_datacurso', $tenantid);
        $this->assertSame(77, $credit['limit']);
        $this->assertFalse(get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_limit'));

        // The form opened for that tenant shows its values.
        $form = new settings_tenant_form(null, ['tenantid' => $tenantid]);
        $data = (new \ReflectionMethod($form, 'get_initial_data'))->invoke($form);
        $this->assertSame(0, $data->provider_enabled);
        $this->assertSame('TENANT-KEY', $data->licensekey);
        $this->assertSame(77, $data->ratelimit_aiprovider_datacurso_limit);
    }

    /**
     * A tenant manager cannot open or save the configuration of another tenant.
     */
    public function test_tenant_manager_cannot_save_another_tenant(): void {
        $this->resetAfterTest();
        if (!\aiprovider_datacurso\local\tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Needs Moodle Workplace tenancy.');
        }
        $this->login_tenant_admin();
        $other = (int) $this->getDataGenerator()->get_plugin_generator('tool_tenant')->create_tenant()->id;

        try {
            settings_tenant_form::save((object) ['provider_enabled' => 0, 'licensekey' => 'HIJACK'], $other);
            $this->fail('Another tenant must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
        }
        $this->assertFalse(\aiprovider_datacurso\local\provider_status::is_tenant_disabled($other));
        $this->assertNull(\aiprovider_datacurso\local\tenant_config::get_stored('aiprovider_datacurso', $other, 'licensekey'));

        $this->expectException(\moodle_exception::class);
        settings_tenant_form::resolve_scope($other);
    }
}
