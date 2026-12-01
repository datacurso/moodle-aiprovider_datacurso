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
}
