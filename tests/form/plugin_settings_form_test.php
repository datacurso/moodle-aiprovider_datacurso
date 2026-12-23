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

use aiprovider_datacurso\local\limit_settings;
use aiprovider_datacurso\local\plugin_settings;
use aiprovider_datacurso\local\provider_settings;
use aiprovider_datacurso\local\request_limit_config;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/fake_settings_extension.php');
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/request_limit_config.php');

/**
 * Tests for the per-plugin settings form of the provider.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(plugin_settings_form::class)]
final class plugin_settings_form_test extends \advanced_testcase {
    /**
     * A component that is neither a suite plugin nor the provider itself is rejected.
     *
     * S3: the settings page only accepts listed components.
     */
    public function test_require_suite_plugin_rejects_components_outside_the_list(): void {
        plugin_settings_form::require_suite_plugin('local_forum_ai');
        // The provider itself has a settings page too, as on the 4.5 line; no other AI provider does.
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
        request_limit_config::get_instance();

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
     * Saving stores both limits and reopening the form prefills them, in the config of the provider instance.
     *
     * MDL-INT-001: persistence of the limits of a plugin.
     */
    public function test_save_and_reload_both_limits(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::get_instance();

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

        $config = limit_settings::get_provider_instance()->config;
        $this->assertSame(40, $config['ratelimit_local_socialcert_limit']);
        $this->assertSame(3, $config['ratelimit_local_socialcert_requests_limit']);
        $this->assertSame(request_limit_config::LICENSE_KEY, $config['licensekey']);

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
        request_limit_config::get_instance();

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
        request_limit_config::get_instance();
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
        // Jedomi is counted by the services too, so its request limit is saved with the rest.
        $this->assertSame(7, limit_settings::get_request_settings('local_jedomi')['limit']);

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
        request_limit_config::get_instance();
        $this->setUser($this->getDataGenerator()->create_user());

        try {
            plugin_settings_form::save('local_socialcert', (object) ['requestlimit_enable' => 1, 'requestlimit_limit' => 2]);
            $this->fail('A user without manageconfig must not change the limits.');
        } catch (\required_capability_exception $e) {
            $this->assertArrayNotHasKey(
                'ratelimit_local_socialcert_requests_enable',
                limit_settings::get_provider_instance()->config
            );
        }
    }

    /**
     * The settings page of a plugin warns when its two limits contradict, and saving is still allowed.
     */
    public function test_warning_when_the_limits_contradict(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::get_instance();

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
        $this->assertSame(2, limit_settings::get_request_settings('local_socialcert')['limit']);
    }

    /**
     * Every suite plugin shows the request limit; the provider and Course Creator AI show two sections, one for each
     * counter they have.
     */
    public function test_request_limit_section_for_every_service_and_extra_counters(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::get_instance();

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
        $config = limit_settings::get_provider_instance()->config;
        $this->assertSame(0, $config['ratelimit_aiprovider_datacurso_image_requests_enable']);
        $this->assertSame(2, $config['ratelimit_aiprovider_datacurso_image_requests_limit']);
        // The text counter was not submitted: it keeps its default, saved as the value that applies.
        $this->assertSame(1, limit_settings::get_request_settings('aiprovider_datacurso')['enable']);
    }

    /**
     * Without an enabled provider instance there is nowhere to keep the limits: the form only has "Enabled".
     */
    public function test_without_an_instance_the_form_has_no_limits_and_saving_keeps_the_state(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertFalse(plugin_settings_form::has_limit_settings());
        $html = (new plugin_settings_form(null, ['component' => 'local_socialcert']))->render();
        $this->assertStringContainsString('name="enabled"', $html);
        $this->assertStringNotContainsString('creditlimit', $html);
        $this->assertStringNotContainsString('requestlimit', $html);
        $this->assertSame(
            ['component' => 'local_socialcert', 'enabled' => 1],
            plugin_settings_form::current_data('local_socialcert')
        );

        plugin_settings_form::save('local_socialcert', (object) ['enabled' => 0, 'creditlimit_enable' => 1]);
        $this->assertFalse(plugin_settings::is_enabled('local_socialcert'));
        $this->assertNull(limit_settings::get_provider_instance());

        request_limit_config::get_instance();
        $this->assertTrue(plugin_settings_form::has_limit_settings());
    }

    /**
     * The form prefills the limits saved in the instance form of earlier versions, which used the same config names.
     */
    public function test_existing_instance_values_prefill_the_form(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::save('local_coursegen', false, 1, 1, 'days', [
            'ratelimit_local_coursegen_enable' => 1,
            'ratelimit_local_coursegen_limit' => 900,
            'ratelimit_local_coursegen_window_value' => 3,
            'ratelimit_local_coursegen_window_unit' => 'days',
            'ratelimit_local_coursegen_credit_course_image' => 450,
        ]);

        $current = plugin_settings_form::current_data('local_coursegen');
        $this->assertSame(1, $current['creditlimit_enable']);
        $this->assertSame(900, $current['creditlimit_limit']);
        $this->assertSame(3, $current['creditlimit_windowvalue']);
        $this->assertSame('days', $current['creditlimit_windowunit']);
        $this->assertSame(450, $current['creditperaction']['course_image']);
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
        request_limit_config::get_instance();

        $form = new plugin_settings_form(null, ['component' => 'local_fakesuite']);
        $headers = $this->header_of_each_element($form);

        $this->assertSame('extension_header', $headers['fakefield']);
        $this->assertSame('creditlimit_header', $headers['creditlimit_limit']);
        $order = $this->element_order($form);
        $this->assertGreaterThan(
            array_search('header:creditlimit_header', $order, true),
            array_search('header:extension_header', $order, true)
        );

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
     * The settings page of the provider holds its credit limit and its request limits (texts, images): no "Enabled",
     * no extension and no license key, which stays in the instance form.
     */
    public function test_provider_form_shows_its_two_limits_and_no_license_key(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::get_instance();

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
        $headers = array_values(array_filter(
            $order,
            static fn(string $name): bool => str_starts_with($name, 'header:')
        ));
        $this->assertSame(
            ['header:creditlimit_header', 'header:requestlimit_header', 'header:requestlimit_image_header'],
            $headers
        );
        $this->assertNotContains('licensekey', $order);
        $this->assertStringNotContainsString('licensekey', $html);
        $this->assertStringNotContainsString(request_limit_config::LICENSE_KEY, $html);
        $this->assertStringNotContainsString('name="enabled"', $html);
        $this->assertStringContainsString('name="requestlimit_image_limit"', $html);

        $current = plugin_settings_form::current_data(provider_settings::COMPONENT);
        $this->assertArrayNotHasKey('licensekey', $current);
        $this->assertArrayNotHasKey('enabled', $current);
        $this->assertSame(10, $current['requestlimit_limit']);
    }

    /**
     * The provider form is prefilled from the instance config and, for what is not saved, from the catalogue.
     */
    public function test_provider_form_prefills_from_the_instance_and_the_catalogue(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        request_limit_config::save('local_socialcert', false, 1, 1, 'days', [
            'ratelimit_aiprovider_datacurso_enable' => 1,
            'ratelimit_aiprovider_datacurso_limit' => 77,
            'ratelimit_aiprovider_datacurso_window_value' => 3,
            'ratelimit_aiprovider_datacurso_window_unit' => 'days',
            'ratelimit_aiprovider_datacurso_credit_image' => 44,
        ]);

        $current = plugin_settings_form::current_data(provider_settings::COMPONENT);
        $this->assertSame(1, $current['creditlimit_enable']);
        $this->assertSame(77, $current['creditlimit_limit']);
        $this->assertSame(3, $current['creditlimit_windowvalue']);
        $this->assertSame('days', $current['creditlimit_windowunit']);
        $this->assertSame(44, $current['creditperaction']['image']);
        $catalogue = array_column(
            \aiprovider_datacurso\provider::get_actions_for_service(provider_settings::COMPONENT),
            'default',
            'key'
        );
        $this->assertSame((int) $catalogue['text'], $current['creditperaction']['text']);
    }

    /**
     * Saving the provider form merges its credit limit into the instance config: the license key and every other key
     * stay, a submitted license key is ignored, and neither the state of the provider nor a suite plugin state changes.
     */
    public function test_saving_the_provider_form_writes_the_instance_config_and_keeps_the_rest(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::save('local_socialcert', true, 3, 1, 'hours', [
            'ratelimit_local_coursegen_limit' => 900,
            'someotherkey' => 'kept',
        ]);
        $wasenabled = provider_settings::is_enabled();

        plugin_settings_form::save(provider_settings::COMPONENT, (object) [
            'enabled' => 0,
            'licensekey' => 'DC-HIJACK',
            'creditlimit_enable' => 1,
            'creditlimit_limit' => 45,
            'creditlimit_windowvalue' => 2,
            'creditlimit_windowunit' => 'days',
            'creditperaction' => ['text' => 3, 'image' => 40],
            'requestlimit_enable' => 1,
            'requestlimit_limit' => 2,
        ]);

        $config = limit_settings::get_provider_instance()->config;
        $this->assertSame(1, $config['ratelimit_aiprovider_datacurso_enable']);
        $this->assertSame(45, $config['ratelimit_aiprovider_datacurso_limit']);
        $this->assertSame(2, $config['ratelimit_aiprovider_datacurso_window_value']);
        $this->assertSame('days', $config['ratelimit_aiprovider_datacurso_window_unit']);
        $this->assertSame(3, $config['ratelimit_aiprovider_datacurso_credit_text']);
        $this->assertSame(40, $config['ratelimit_aiprovider_datacurso_credit_image']);
        // Everything else is kept: the license key, the limits of the suite plugins and unrelated keys.
        $this->assertSame(request_limit_config::LICENSE_KEY, $config['licensekey']);
        $this->assertSame(900, $config['ratelimit_local_coursegen_limit']);
        $this->assertSame(3, $config['ratelimit_local_socialcert_requests_limit']);
        $this->assertSame('kept', $config['someotherkey']);
        // The request limit of the provider is saved with it; no state change, no suite plugin state for it.
        $this->assertSame(1, $config['ratelimit_aiprovider_datacurso_requests_enable']);
        $this->assertSame(2, $config['ratelimit_aiprovider_datacurso_requests_limit']);
        $this->assertSame($wasenabled, provider_settings::is_enabled());
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_aiprovider_datacurso'));

        // Reopening the form shows the saved values.
        $current = plugin_settings_form::current_data(provider_settings::COMPONENT);
        $this->assertSame(45, $current['creditlimit_limit']);
        $this->assertSame(['text' => 3, 'image' => 40], $current['creditperaction']);
    }

    /**
     * The provider form validates the credit limit as every plugin does.
     */
    public function test_provider_form_validates_the_credit_limit(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::get_instance();

        $form = new plugin_settings_form(null, ['component' => provider_settings::COMPONENT]);
        $errors = $form->validation([
            'creditlimit_limit' => -1,
            'creditlimit_windowvalue' => 0,
            'creditperaction' => ['image' => -2],
        ], []);

        $this->assertArrayHasKey('creditlimit_limit', $errors);
        $this->assertArrayHasKey('creditlimit_windowgroup', $errors);
        $this->assertArrayHasKey('creditperaction[image]', $errors);
        $this->assertSame([], $form->validation([
            'creditlimit_limit' => 0,
            'creditlimit_windowvalue' => 1,
            'creditperaction' => ['image' => 0],
        ], []));
    }

    /**
     * Without an enabled provider instance the provider form has nothing to edit, and saving writes nothing.
     */
    public function test_provider_form_without_an_instance_saves_nothing(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertFalse(plugin_settings_form::has_limit_settings());
        $form = new plugin_settings_form(null, ['component' => provider_settings::COMPONENT]);
        $html = $form->render();
        $this->assertStringNotContainsString('creditlimit', $html);
        $this->assertStringNotContainsString('name="enabled"', $html);
        $this->assertSame(
            ['component' => provider_settings::COMPONENT],
            plugin_settings_form::current_data(provider_settings::COMPONENT)
        );

        plugin_settings_form::save(provider_settings::COMPONENT, (object) ['creditlimit_enable' => 1, 'creditlimit_limit' => 5]);

        $this->assertNull(limit_settings::get_first_provider_instance());
        $this->assertFalse(get_config('aiprovider_datacurso', 'plugin_enabled_aiprovider_datacurso'));
    }

    /**
     * Saving the provider form needs the manageconfig capability, as for every plugin.
     */
    public function test_saving_the_provider_form_requires_manageconfig(): void {
        $this->resetAfterTest();
        request_limit_config::get_instance();
        $this->setUser($this->getDataGenerator()->create_user());

        try {
            plugin_settings_form::save(provider_settings::COMPONENT, (object) ['creditlimit_limit' => 2]);
            $this->fail('A user without manageconfig must not change the provider limit.');
        } catch (\required_capability_exception $e) {
            $this->assertArrayNotHasKey(
                'ratelimit_aiprovider_datacurso_limit',
                limit_settings::get_provider_instance()->config
            );
        }
    }

    /**
     * Every request limit explains that the service keeps its own maximum, so a higher value applies only in Moodle.
     */
    public function test_request_limit_explains_that_the_service_keeps_its_maximum(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::get_instance();

        $html = (new plugin_settings_form(null, ['component' => 'local_socialcert']))->render();

        $this->assertStringContainsString(get_string('pluginsettings_requestlimit_servicemax', 'aiprovider_datacurso'), $html);
    }
}
