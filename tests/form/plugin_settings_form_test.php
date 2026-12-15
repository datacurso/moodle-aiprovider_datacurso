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

use aiprovider_datacurso\local\license_region;
use aiprovider_datacurso\local\limit_settings;
use aiprovider_datacurso\local\plugin_settings;
use aiprovider_datacurso\local\provider_settings;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/fake_settings_extension.php');

/**
 * Tests for the per-plugin settings form of the provider.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\form\plugin_settings_form
 */
final class plugin_settings_form_test extends \advanced_testcase {
    /**
     * A component that is not a suite plugin is rejected.
     *
     * S3: the settings page only accepts listed components.
     */
    public function test_require_suite_plugin_rejects_components_outside_the_list(): void {
        plugin_settings_form::require_suite_plugin('local_forum_ai');
        // The provider itself has a settings page too; no other component outside the list does.
        plugin_settings_form::require_suite_plugin('aiprovider_datacurso');
        try {
            plugin_settings_form::require_suite_plugin('aiprovider_openai');
            $this->fail('Another AI provider must be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsuiteplugin', $e->errorcode);
        }

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidsuiteplugin', 'aiprovider_datacurso', 'mod_forum'));
        plugin_settings_form::require_suite_plugin('mod_forum');
    }

    /**
     * Saving refuses a component outside the list even for an administrator.
     *
     * S3: no setting is written for unknown components.
     */
    public function test_save_rejects_components_outside_the_list(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        try {
            plugin_settings_form::save('local_unknown', (object) ['enabled' => 0]);
            $this->fail('An unknown component must be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidsuiteplugin', $e->errorcode);
        }
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_local_unknown'));
    }

    /**
     * A user who can only view the reports cannot change the state of a plugin.
     *
     * S3: manageconfig is required.
     */
    public function test_save_requires_manageconfig(): void {
        $this->resetAfterTest();

        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('aiprovider/datacurso:viewreports', CAP_ALLOW, $roleid, \context_system::instance());
        role_assign($roleid, $user->id, \context_system::instance());
        $this->setUser($user);

        try {
            plugin_settings_form::save('local_forum_ai', (object) ['enabled' => 0]);
            $this->fail('A user without manageconfig must not change the state.');
        } catch (\required_capability_exception $e) {
            $this->assertSame('nopermissions', $e->errorcode);
            $this->assertStringContainsString(
                get_capability_string('aiprovider/datacurso:manageconfig'),
                $e->getMessage()
            );
        }
        $this->assertTrue(plugin_settings::is_enabled('local_forum_ai'));
    }

    /**
     * Saving the form changes the state of the plugin, leaves a config_log row and reloads the saved value.
     *
     * S3: saving changes the state and is audited.
     */
    public function test_save_changes_the_state_and_is_audited(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertSame(1, plugin_settings_form::current_data('local_dttutor')['enabled']);

        plugin_settings_form::save('local_dttutor', (object) ['enabled' => 0]);

        $this->assertFalse(plugin_settings::is_enabled('local_dttutor'));
        $this->assertSame(0, plugin_settings_form::current_data('local_dttutor')['enabled']);
        $rows = array_values($DB->get_records(
            'config_log',
            ['plugin' => 'aiprovider_datacurso', 'name' => 'plugin_enabled_local_dttutor'],
            'id DESC'
        ));
        $this->assertNotEmpty($rows);
        $this->assertSame('0', $rows[0]->value);
    }

    /**
     * The form shows "Enabled" for every plugin and the fields and validation of the plugin's extension.
     *
     * S5: the page uses the extension of the plugin when it exists.
     */
    public function test_form_adds_extension_fields_and_validation(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new plugin_settings_form(null, ['component' => 'local_fakesuite']);
        $html = $form->render();
        $this->assertStringContainsString('name="enabled"', $html);
        $this->assertStringContainsString('name="fakefield"', $html);

        $this->assertSame(['fakefield' => 'Bad value'], $form->validation(['fakefield' => 'bad'], []));
        $this->assertSame([], $form->validation(['fakefield' => 'good'], []));

        // A plugin without extension only has the "Enabled" field.
        $plain = new plugin_settings_form(null, ['component' => 'local_forum_ai']);
        $html = $plain->render();
        $this->assertStringContainsString('name="enabled"', $html);
        $this->assertStringNotContainsString('name="fakefield"', $html);
        $this->assertSame([], $plain->validation(['enabled' => 1], []));
    }

    /**
     * The form shows the credit limit and the request limit of every plugin, and never the license key.
     *
     * The license key lives only on the settings page of the provider itself.
     */
    public function test_form_shows_both_limits_and_no_license_key(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $html = (new plugin_settings_form(null, ['component' => 'local_socialcert']))->render();

        foreach (
            [
                'enabled',
                'creditlimit_enable', 'creditlimit_limit', 'creditlimit_windowvalue', 'creditlimit_windowunit',
                'creditperaction[default]',
                'requestlimit_enable', 'requestlimit_limit', 'requestlimit_windowvalue', 'requestlimit_windowunit',
            ] as $name
        ) {
            $this->assertStringContainsString('name="' . $name . '"', $html, $name);
        }
        $this->assertStringNotContainsString('licensekey', $html);
    }

    /**
     * The numbers of both limits are validated: credit values may be 0 (unlimited), requests and windows need 1 or more.
     */
    public function test_validation_of_both_limits(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $form = new plugin_settings_form(null, ['component' => 'local_socialcert']);

        $errors = $form->validation([
            'creditlimit_limit' => -5,
            'creditlimit_windowvalue' => 0,
            'creditperaction' => ['default' => -1],
            'requestlimit_limit' => 0,
            'requestlimit_windowvalue' => 0,
        ], []);

        foreach (
            [
                'creditlimit_limit', 'creditlimit_windowgroup', 'creditperaction[default]',
                'requestlimit_limit', 'requestlimit_windowgroup',
            ] as $name
        ) {
            $this->assertNotEmpty($errors[$name] ?? '', $name);
        }

        $this->assertSame([], $form->validation([
            'creditlimit_limit' => 0,
            'creditlimit_windowvalue' => 1,
            'creditperaction' => ['default' => 0],
            'requestlimit_limit' => 1,
            'requestlimit_windowvalue' => 1,
        ], []));
    }

    /**
     * Saving stores both limits and reopening the form prefills them, with the config names of before.
     *
     * MDL-INT-001: persistence of the limits of a plugin.
     */
    public function test_save_and_reload_both_limits(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $before = plugin_settings_form::current_data('local_socialcert');
        $this->assertSame(1, $before['requestlimit_enable'], 'The request limit is on by default.');
        $this->assertSame(5, $before['requestlimit_limit']);
        $this->assertSame(0, $before['creditlimit_enable']);

        plugin_settings_form::save('local_socialcert', (object) [
            'enabled' => 1,
            'creditlimit_enable' => 1,
            'creditlimit_limit' => 40,
            'creditlimit_windowvalue' => 2,
            'creditlimit_windowunit' => 'days',
            'creditperaction' => ['default' => 4],
            'requestlimit_enable' => 1,
            'requestlimit_limit' => 3,
            'requestlimit_windowvalue' => 30,
            'requestlimit_windowunit' => 'minutes',
        ]);

        $this->assertSame('40', get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_limit'));
        $this->assertSame('3', get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_limit'));

        $current = plugin_settings_form::current_data('local_socialcert');
        $this->assertSame(1, $current['creditlimit_enable']);
        $this->assertSame(40, $current['creditlimit_limit']);
        $this->assertSame(2, $current['creditlimit_windowvalue']);
        $this->assertSame('days', $current['creditlimit_windowunit']);
        $this->assertSame(['default' => 4], $current['creditperaction']);
        $this->assertSame(1, $current['requestlimit_enable']);
        $this->assertSame(3, $current['requestlimit_limit']);
        $this->assertSame(30, $current['requestlimit_windowvalue']);
        $this->assertSame('minutes', $current['requestlimit_windowunit']);
    }

    /**
     * "One request at a time" is on by default, is shown for every counter and keeps the administrator's choice.
     */
    public function test_one_request_at_a_time_is_on_by_default_and_can_be_turned_off(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertSame(1, plugin_settings_form::current_data('local_socialcert')['requestlimit_single']);
        $coursegen = plugin_settings_form::current_data('local_coursegen');
        $this->assertSame(1, $coursegen['requestlimit_single']);
        $this->assertSame(1, $coursegen['requestlimit_activity_single']);

        plugin_settings_form::save('local_socialcert', (object) ['enabled' => 1, 'requestlimit_single' => 0]);
        $this->assertSame(0, plugin_settings_form::current_data('local_socialcert')['requestlimit_single']);
        $this->assertSame(1, plugin_settings_form::current_data('local_socialcert')['requestlimit_enable']);

        // A save that does not carry the field keeps the stored choice.
        plugin_settings_form::save('local_socialcert', (object) ['enabled' => 1]);
        $this->assertSame(0, plugin_settings_form::current_data('local_socialcert')['requestlimit_single']);
    }

    /**
     * Jedomi has the credit limit and the request limit; when Jedomi is installed, its extension fields stay next to them.
     *
     * The fields of an extension are covered without Jedomi by test_form_adds_extension_fields_and_validation, so the
     * Jedomi specific checks only run on sites where its extension class exists (CI installs the provider alone).
     */
    public function test_jedomi_extension_fields_work_next_to_the_limits(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $hasjedomi = class_exists(\local_jedomi\aiprovider\settings_extension::class);

        $html = (new plugin_settings_form(null, ['component' => 'local_jedomi']))->render();
        $this->assertStringContainsString('name="requestlimit_limit"', $html);
        $this->assertStringContainsString('name="creditperaction[chat]"', $html);

        $current = plugin_settings_form::current_data('local_jedomi');
        $this->assertArrayHasKey('creditlimit_limit', $current);
        $this->assertSame(100, $current['requestlimit_limit']);
        $this->assertSame('days', $current['requestlimit_windowunit']);

        plugin_settings_form::save('local_jedomi', (object) [
            'enabled' => 1,
            'ai_timeout' => 45,
            'creditlimit_enable' => 1,
            'creditlimit_limit' => 7,
            'creditlimit_windowvalue' => 1,
            'creditlimit_windowunit' => 'hours',
            'requestlimit_enable' => 1,
            'requestlimit_limit' => 7,
        ]);

        $this->assertSame(7, limit_settings::get_credit_settings('local_jedomi')['limit']);
        $this->assertSame('7', get_config('aiprovider_datacurso', 'ratelimit_local_jedomi_requests_limit'));

        if ($hasjedomi) {
            $this->assertStringContainsString('name="ai_timeout"', $html);
            $this->assertStringContainsString('name="max_tokens"', $html);
            $this->assertArrayHasKey('ai_timeout', $current);
            $this->assertSame('45', get_config('local_jedomi', 'ai_timeout'));
        }
    }

    /**
     * Saving needs the manageconfig capability for the limits too, and writes nothing without it.
     */
    public function test_limits_are_not_saved_without_manageconfig(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());

        try {
            plugin_settings_form::save('local_socialcert', (object) ['requestlimit_enable' => 1, 'requestlimit_limit' => 2]);
            $this->fail('A user without manageconfig must not change the limits.');
        } catch (\required_capability_exception $e) {
            $this->assertFalse(get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_enable'));
        }
    }

    /**
     * The settings page of a plugin warns when its two limits contradict, and saving is still allowed.
     */
    public function test_warning_when_the_limits_contradict(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertNull(plugin_settings_form::get_limit_warning('local_socialcert'));

        plugin_settings_form::save('local_socialcert', (object) [
            'creditlimit_enable' => 1,
            'creditlimit_limit' => 10,
            'creditlimit_windowvalue' => 1,
            'creditlimit_windowunit' => 'hours',
            'creditperaction' => ['default' => 3],
            'requestlimit_enable' => 1,
            'requestlimit_limit' => 2,
            'requestlimit_windowvalue' => 1,
            'requestlimit_windowunit' => 'hours',
        ]);

        $this->assertSame(
            get_string('limitconflict_creditneverreached', 'aiprovider_datacurso'),
            plugin_settings_form::get_limit_warning('local_socialcert')
        );
        $this->assertSame('2', get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_limit'));
    }

    /**
     * Every suite plugin shows the request limit; the provider and Course Creator AI show two sections, one for each
     * counter they have.
     */
    public function test_request_limit_section_for_every_service_and_extra_counters(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        foreach (['local_coursegen', 'local_socialcert', 'local_dttutor', 'aiprovider_datacurso'] as $component) {
            $html = (new plugin_settings_form(null, ['component' => $component]))->render();
            $this->assertStringContainsString('name="creditlimit_limit"', $html, $component);
            $this->assertStringContainsString('name="requestlimit_limit"', $html, $component);
        }

        $images = (new plugin_settings_form(null, ['component' => 'aiprovider_datacurso']))->render();
        $this->assertStringContainsString('name="requestlimit_image_limit"', $images);
        $activities = (new plugin_settings_form(null, ['component' => 'local_coursegen']))->render();
        $this->assertStringContainsString('name="requestlimit_activity_limit"', $activities);
        $this->assertStringNotContainsString('requestlimit_image', $activities);

        $current = plugin_settings_form::current_data('aiprovider_datacurso');
        $this->assertSame(10, $current['requestlimit_limit']);
        $this->assertSame(3, $current['requestlimit_image_limit']);

        plugin_settings_form::save('aiprovider_datacurso', (object) [
            'requestlimit_image_enable' => 0,
            'requestlimit_image_limit' => 2,
        ]);
        $this->assertSame('0', get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_image_requests_enable'));
        $this->assertSame('2', get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_image_requests_limit'));
        // The text counter was not submitted: it keeps its default, saved as the value that applies.
        $this->assertSame(1, limit_settings::get_request_settings('aiprovider_datacurso')['enable']);
    }

    /**
     * Element names of the form in display order, with each header prefixed by "header:".
     *
     * @param plugin_settings_form $form Form to inspect.
     * @return string[]
     */
    private function element_order(plugin_settings_form $form): array {
        $property = new \ReflectionProperty(\moodleform::class, '_form');
        $mform = $property->getValue($form);
        $names = [];
        foreach ($mform->_elements as $element) {
            $prefix = $element->getType() === 'header' ? 'header:' : '';
            $names[] = $prefix . $element->getName();
        }
        return $names;
    }

    /**
     * Name of the header each element of the form belongs to, keyed by element name.
     *
     * @param plugin_settings_form $form Form to inspect.
     * @return array<string, string>
     */
    private function header_of_each_element(plugin_settings_form $form): array {
        $current = '';
        $headers = [];
        foreach ($this->element_order($form) as $name) {
            if (str_starts_with($name, 'header:')) {
                $current = substr($name, strlen('header:'));
                continue;
            }
            $headers[$name] = $current;
        }
        return $headers;
    }

    /**
     * The fields of a plugin extension get their own expanded section, after the limits and outside the credit limit.
     */
    public function test_extension_fields_live_under_their_own_header(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $form = new plugin_settings_form(null, ['component' => 'local_fakesuite']);
        $headers = $this->header_of_each_element($form);

        $this->assertSame('extension_header', $headers['fakefield']);
        $this->assertSame('creditlimit_header', $headers['creditlimit_limit']);
        $this->assertNotContains('fakefield', array_keys(array_filter(
            $headers,
            static fn(string $header): bool => $header === 'creditlimit_header'
        )));

        $html = $form->render();
        $this->assertStringContainsString(
            get_string('pluginsettings_extension_heading', 'aiprovider_datacurso', 'local_fakesuite'),
            $html
        );

        // A plugin without extension has no extension section.
        $plain = new plugin_settings_form(null, ['component' => 'local_forum_ai']);
        $this->assertNotContains('header:extension_header', $this->element_order($plain));
    }

    /**
     * The settings page of the provider holds its credit limit and its request limits (texts, images); the license key lives on
     * the main settings page.
     */
    public function test_provider_form_shows_its_two_limits_and_no_license_key(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('licensekey', 'DC-CURRENT', 'aiprovider_datacurso');

        $form = new plugin_settings_form(null, ['component' => provider_settings::COMPONENT]);
        $order = $this->element_order($form);
        $html = $form->render();

        foreach (
            [
                'creditlimit_enable', 'creditlimit_limit', 'creditlimit_windowvalue', 'creditlimit_windowunit',
                'creditperaction[text]', 'creditperaction[image]',
            ] as $name
        ) {
            $this->assertStringContainsString('name="' . $name . '"', $html, $name);
        }
        $this->assertContains('header:creditlimit_header', $order);
        $headers = array_values(array_filter(
            $order,
            static fn(string $name): bool => str_starts_with($name, 'header:')
        ));
        $this->assertSame(
            ['header:creditlimit_header', 'header:requestlimit_header', 'header:requestlimit_image_header'],
            $headers
        );
        $this->assertNotContains('licensekey', $order);
        $this->assertNotContains('licensekey_desc', $order);
        $this->assertStringNotContainsString('licensekey', $html);
        $this->assertStringNotContainsString('DC-CURRENT', $html);
        $this->assertStringNotContainsString('name="enabled"', $html);
        $this->assertStringContainsString('name="requestlimit_image_limit"', $html);

        $current = plugin_settings_form::current_data(provider_settings::COMPONENT);
        $this->assertArrayNotHasKey('licensekey', $current);
        $this->assertArrayNotHasKey('enabled', $current);
        $this->assertSame(10, $current['requestlimit_limit']);
    }

    /**
     * A submitted license key is ignored by the provider page: the key and the region resolved for it stay as they are,
     * for a site administrator and for a user who only manages the provider settings.
     */
    public function test_saving_the_provider_form_ignores_a_license_key(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('licensekey', 'DC-OLD', 'aiprovider_datacurso');
        set_config(license_region::REGION, 'eu', 'aiprovider_datacurso');
        $logged = $DB->count_records('config_log', ['plugin' => 'aiprovider_datacurso', 'name' => 'licensekey']);

        plugin_settings_form::save(provider_settings::COMPONENT, (object) [
            'licensekey' => 'DC-NEW',
            'creditlimit_enable' => 1,
            'creditlimit_limit' => 12,
        ]);

        $this->assertSame('DC-OLD', get_config('aiprovider_datacurso', 'licensekey'));
        $this->assertSame('eu', get_config('aiprovider_datacurso', license_region::REGION));
        $this->assertSame($logged, $DB->count_records('config_log', ['plugin' => 'aiprovider_datacurso', 'name' => 'licensekey']));
        $this->assertSame('12', get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_limit'));

        // Without moodle/site:config the key is ignored as well, and the credit limit is still saved.
        $this->setUser($this->manageconfig_user());
        plugin_settings_form::save(provider_settings::COMPONENT, (object) [
            'licensekey' => 'DC-HIJACK',
            'creditlimit_limit' => 20,
        ]);

        $this->assertSame('DC-OLD', get_config('aiprovider_datacurso', 'licensekey'));
        $this->assertSame('eu', get_config('aiprovider_datacurso', license_region::REGION));
        $this->assertSame('20', get_config('aiprovider_datacurso', 'ratelimit_aiprovider_datacurso_limit'));
    }

    /**
     * A user who may manage the provider settings but not the site configuration.
     *
     * @return \stdClass
     */
    private function manageconfig_user(): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        $context = \context_system::instance();
        assign_capability('aiprovider/datacurso:viewreports', CAP_ALLOW, $roleid, $context);
        assign_capability('aiprovider/datacurso:manageconfig', CAP_ALLOW, $roleid, $context);
        role_assign($roleid, $user->id, $context);
        return $user;
    }

    /**
     * The provider page saves its credit limit under the keys the main settings page used, and never touches the
     * enabled state of the provider nor writes a suite plugin state for it.
     */
    public function test_saving_the_provider_credit_limit_keeps_the_historical_keys(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $wasenabled = provider_settings::is_enabled();

        plugin_settings_form::save(provider_settings::COMPONENT, (object) [
            'enabled' => 0,
            'creditlimit_enable' => 1,
            'creditlimit_limit' => 45,
            'creditlimit_windowvalue' => 2,
            'creditlimit_windowunit' => 'days',
            'creditperaction' => ['text' => 3, 'image' => 40],
        ]);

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
        $this->assertSame($wasenabled, provider_settings::is_enabled());
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_aiprovider_datacurso'));

        // The credit validation is the one of every plugin.
        $form = new plugin_settings_form(null, ['component' => provider_settings::COMPONENT]);
        $errors = $form->validation(['creditlimit_limit' => -1, 'creditlimit_windowvalue' => 0], []);
        $this->assertArrayHasKey('creditlimit_limit', $errors);
        $this->assertArrayHasKey('creditlimit_windowgroup', $errors);
    }

    /**
     * Every request limit explains that the service keeps its own maximum, so a higher value applies only in Moodle.
     */
    public function test_request_limit_explains_that_the_service_keeps_its_maximum(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $html = (new plugin_settings_form(null, ['component' => 'local_socialcert']))->render();

        $this->assertStringContainsString(get_string('pluginsettings_requestlimit_servicemax', 'aiprovider_datacurso'), $html);
    }
}
