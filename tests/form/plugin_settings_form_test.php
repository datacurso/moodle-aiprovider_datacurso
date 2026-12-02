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
     * A component that is not a suite plugin is rejected.
     *
     * S3: the settings page only accepts listed components.
     */
    public function test_require_suite_plugin_rejects_components_outside_the_list(): void {
        plugin_settings_form::require_suite_plugin('local_forum_ai');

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
        $this->assertSame(0, $before['requestlimit_enable']);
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
     * Jedomi has the credit limit and no request limit; when Jedomi is installed, its extension fields stay next to them.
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
        $this->assertStringNotContainsString('requestlimit', $html);
        $this->assertStringContainsString('name="creditperaction[chat]"', $html);

        $current = plugin_settings_form::current_data('local_jedomi');
        $this->assertArrayHasKey('creditlimit_limit', $current);
        $this->assertArrayNotHasKey('requestlimit_limit', $current);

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
        // The request limit is only for the supported services: nothing of it is saved here.
        $this->assertArrayNotHasKey(
            'ratelimit_local_jedomi_requests_enable',
            limit_settings::get_provider_instance()->config
        );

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
            $this->assertSame(0, limit_settings::get_request_settings('local_socialcert')['enable']);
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
     * Only Share Certificate AI shows the request limit; the other plugins have the credit limit only.
     */
    public function test_request_limit_section_only_for_the_supported_service(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::get_instance();

        $html = (new plugin_settings_form(null, ['component' => 'local_coursegen']))->render();
        $this->assertStringContainsString('name="creditlimit_limit"', $html);
        $this->assertStringNotContainsString('requestlimit', $html);
        $this->assertArrayNotHasKey('requestlimit_enable', plugin_settings_form::current_data('local_coursegen'));

        plugin_settings_form::save('local_coursegen', (object) ['requestlimit_enable' => 1, 'requestlimit_limit' => 2]);
        $this->assertArrayNotHasKey(
            'ratelimit_local_coursegen_requests_enable',
            limit_settings::get_provider_instance()->config
        );

        $this->assertStringContainsString(
            'name="requestlimit_limit"',
            (new plugin_settings_form(null, ['component' => 'local_socialcert']))->render()
        );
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
     * On Moodle 5.x the provider itself has no settings form here: its settings live in its instance form, which the
     * plugins list links to, so the form refuses it like any component outside the list.
     */
    public function test_the_provider_itself_has_no_settings_form(): void {
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidsuiteplugin', 'aiprovider_datacurso', 'aiprovider_datacurso'));
        plugin_settings_form::require_suite_plugin('aiprovider_datacurso');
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
}
