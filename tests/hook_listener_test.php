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

namespace aiprovider_datacurso;

use core_ai\hook\after_ai_provider_form_hook;

/**
 * Tests for the provider-instance form extension (hook_listener).
 *
 * The instance form keeps only the license key. The limits of each suite plugin, and the credit limit of the provider's
 * own text and image actions, are edited on their settings pages (plugins list), as on the 4.5 line; the instance form
 * points to them and only carries their saved values along so that saving the form does not drop them.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\aiprovider_datacurso\hook_listener::class)]
final class hook_listener_test extends \advanced_testcase {
    /** @var string Service id of the provider's own text and image actions. */
    private const OWN = 'aiprovider_datacurso';

    /** @var string[] Saved config keys of the credit limit of the provider's own actions. */
    private const OWN_KEYS = [
        'ratelimit_aiprovider_datacurso_enable',
        'ratelimit_aiprovider_datacurso_limit',
        'ratelimit_aiprovider_datacurso_window_value',
        'ratelimit_aiprovider_datacurso_window_unit',
        'ratelimit_aiprovider_datacurso_credit_text',
        'ratelimit_aiprovider_datacurso_credit_image',
    ];

    /**
     * Build a bare MoodleQuickForm and dispatch the hook handler on it directly
     * (no need for the full core_ai\form\ai_provider_form scaffolding).
     *
     * @return \MoodleQuickForm
     */
    private function dispatch(): \MoodleQuickForm {
        global $CFG;
        require_once($CFG->libdir . '/formslib.php');

        $mform = new \MoodleQuickForm('test_form', 'post', '');
        $hook = new after_ai_provider_form_hook(mform: $mform, plugin: 'aiprovider_datacurso');
        hook_listener::set_form_definition_for_aiprovider_datacurso($hook);

        return $mform;
    }

    /**
     * Build the form as ai/configure.php does when it edits the given provider instance.
     *
     * The hook does not receive the instance, so it reads the "id" parameter of the page.
     *
     * @param int $id Id of the edited provider instance.
     * @return \MoodleQuickForm
     */
    private function dispatch_for_instance(int $id): \MoodleQuickForm {
        $_GET['id'] = $id;
        try {
            return $this->dispatch();
        } finally {
            unset($_GET['id']);
        }
    }

    /**
     * Create a provider instance with the given config.
     *
     * @param array $config Instance config.
     * @param string $classname Provider class of the instance.
     * @return \core_ai\provider
     */
    private function create_instance(array $config, string $classname = provider::class): \core_ai\provider {
        global $DB;
        return (new \core_ai\manager($DB))->create_provider_instance(
            classname: $classname,
            name: 'test',
            enabled: true,
            config: $config,
        );
    }

    /**
     * The license key field survives the port.
     */
    public function test_licensekey_field_is_present(): void {
        $mform = $this->dispatch();

        $this->assertTrue($mform->elementExists('licensekey'));
    }

    /**
     * The credit limit of the provider's own actions is no longer in the instance form: it lives on the settings page
     * of the provider, as on the 4.5 line.
     */
    public function test_provider_limit_fields_are_not_in_the_instance_form(): void {
        $mform = $this->dispatch();

        foreach (['header', 'enable', 'limit', 'window', 'window_value', 'window_unit', 'creditperaction_head'] as $suffix) {
            $this->assertFalse($mform->elementExists('ratelimit_' . self::OWN . "_{$suffix}"), $suffix);
        }
        foreach (provider::get_actions_for_service(self::OWN) as $action) {
            $this->assertFalse($mform->elementExists('ratelimit_' . self::OWN . "_credit_{$action['key']}"), $action['key']);
        }
        $this->assertStringNotContainsString(
            get_string('ratelimit_creditperaction', 'aiprovider_datacurso'),
            $mform->toHtml()
        );
    }

    /**
     * The limits of the suite plugins are not in the instance form: they live on the settings page of each plugin.
     */
    public function test_suite_plugin_limits_are_not_in_the_instance_form(): void {
        $mform = $this->dispatch();

        foreach (\aiprovider_datacurso\local\suite_plugins::get_all() as $component => $plugin) {
            $suffixes = ['enable', 'limit', 'window', 'window_value', 'requests_enable', 'requests_limit', 'requests_window'];
            foreach ($suffixes as $suffix) {
                $this->assertFalse(
                    $mform->elementExists("ratelimit_{$component}_{$suffix}"),
                    "Field {$suffix} of {$component} must not be in the instance form"
                );
            }
            foreach (provider::get_actions_for_service($component) as $action) {
                $this->assertFalse($mform->elementExists("ratelimit_{$component}_credit_{$action['key']}"));
            }
        }
    }

    /**
     * A short note in the form points to the plugins list, where the limits of each plugin are edited.
     */
    public function test_the_form_points_to_the_plugins_list(): void {
        $mform = $this->dispatch();

        $this->assertTrue($mform->elementExists('ratelimits_moved'));
        $html = $mform->getElement('ratelimits_moved')->toHtml();
        $this->assertStringContainsString('tab=pluginslist', $html);
    }

    /**
     * Another note points to the settings page of the provider, where the credit limit of its own actions is edited.
     */
    public function test_the_form_points_to_the_provider_settings_page(): void {
        $mform = $this->dispatch();

        $this->assertTrue($mform->elementExists('providerlimits_moved'));
        $html = $mform->getElement('providerlimits_moved')->toHtml();
        $this->assertStringContainsString('/ai/provider/datacurso/admin/plugin_settings.php', $html);
        $this->assertStringContainsString('component=aiprovider_datacurso', $html);
    }

    /**
     * The saved limits of the suite plugins and of the provider's own actions travel in hidden fields, so that saving
     * the instance form (which stores exactly the submitted fields) does not erase what is edited on the settings pages.
     */
    public function test_saved_limits_are_kept_in_hidden_fields(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $instance = $this->create_instance([
            'licensekey' => 'k',
            'ratelimit_local_coursegen_enable' => 1,
            'ratelimit_local_coursegen_limit' => 900,
            'ratelimit_local_coursegen_credit_course_image' => 450,
            'ratelimit_local_socialcert_requests_limit' => 3,
            'ratelimit_local_jedomi_credit_default' => 7,
            'ratelimit_aiprovider_datacurso_enable' => 1,
            'ratelimit_aiprovider_datacurso_limit' => 12,
            'ratelimit_aiprovider_datacurso_window_value' => 2,
            'ratelimit_aiprovider_datacurso_window_unit' => 'days',
            'ratelimit_aiprovider_datacurso_credit_text' => 2,
            'ratelimit_aiprovider_datacurso_credit_image' => 31,
        ]);
        $mform = $this->dispatch_for_instance((int) $instance->id);

        $preserved = array_merge([
            'ratelimit_local_coursegen_enable', 'ratelimit_local_coursegen_limit',
            'ratelimit_local_coursegen_credit_course_image', 'ratelimit_local_socialcert_requests_limit',
            'ratelimit_local_jedomi_credit_default',
        ], self::OWN_KEYS);
        foreach ($preserved as $name) {
            $this->assertTrue($mform->elementExists($name), $name);
            $this->assertSame('hidden', $mform->getElement($name)->getType(), $name);
        }
        // Each field exists once.
        $html = $mform->toHtml();
        foreach (self::OWN_KEYS as $name) {
            $this->assertSame(1, substr_count($html, 'name="' . $name . '"'), $name);
        }
        // Nothing is invented for keys that were never saved.
        $this->assertFalse($mform->elementExists('ratelimit_local_forum_ai_limit'));
    }

    /**
     * Saving the instance form keeps the credit limit of the provider and the limits of the suite plugins.
     *
     * Simulates ai/configure.php: the form is filled with the saved config (set_data), the browser posts back every
     * field (the hidden ones included) with a new license key, and the submitted fields replace the instance config.
     */
    public function test_saving_the_instance_form_keeps_the_provider_limit(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $saved = [
            'licensekey' => 'old-key',
            'ratelimit_aiprovider_datacurso_enable' => 1,
            'ratelimit_aiprovider_datacurso_limit' => 45,
            'ratelimit_aiprovider_datacurso_window_value' => 2,
            'ratelimit_aiprovider_datacurso_window_unit' => 'days',
            'ratelimit_aiprovider_datacurso_credit_text' => 3,
            'ratelimit_aiprovider_datacurso_credit_image' => 40,
            'ratelimit_local_coursegen_limit' => 900,
            'ratelimit_local_socialcert_requests_limit' => 3,
        ];
        $instance = $this->create_instance($saved);
        $mform = $this->dispatch_for_instance((int) $instance->id);
        $mform->setDefaults($saved);

        // What the browser posts back: every field of the form, with the new license key.
        $submitted = array_merge($mform->exportValues(), ['licensekey' => 'new-key']);
        $manager = new \core_ai\manager($DB);
        $manager->update_provider_instance(provider: $instance, config: $submitted);

        $config = \aiprovider_datacurso\local\limit_settings::get_provider_instance()->config;
        $this->assertSame('new-key', $config['licensekey']);
        foreach (self::OWN_KEYS as $name) {
            $this->assertEquals($saved[$name], $config[$name] ?? null, $name);
        }
        $this->assertEquals(900, $config['ratelimit_local_coursegen_limit'] ?? null);
        $this->assertEquals(3, $config['ratelimit_local_socialcert_requests_limit'] ?? null);

        // The provider reads the same credit limit as before the license key changed.
        $credit = \aiprovider_datacurso\local\limit_settings::get_credit_settings(self::OWN);
        $this->assertSame(1, $credit['enable']);
        $this->assertSame(45, $credit['limit']);
        $this->assertSame(2, $credit['windowvalue']);
        $this->assertSame('days', $credit['windowunit']);
        $this->assertSame(['text' => 3, 'image' => 40], $credit['credit']);
    }

    /**
     * A new instance, or the instance of another provider, carries nothing: the catalogue defaults apply.
     */
    public function test_other_instances_carry_no_hidden_fields(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $other = $this->create_instance(
            ['apikey' => 'k', 'ratelimit_local_coursegen_limit' => 5, 'ratelimit_aiprovider_datacurso_limit' => 5],
            \aiprovider_openai\provider::class
        );

        foreach ([0, (int) $other->id, -1] as $id) {
            $mform = $this->dispatch_for_instance($id);
            $this->assertFalse($mform->elementExists('ratelimit_local_coursegen_limit'), (string) $id);
            $this->assertFalse($mform->elementExists('ratelimit_aiprovider_datacurso_limit'), (string) $id);
        }
    }

    /**
     * The instance form has no request limit fields: the request limit lives on the settings page of the plugin.
     */
    public function test_no_request_limit_fields_in_the_instance_form(): void {
        $mform = $this->dispatch();

        $this->assertFalse($mform->elementExists('ratelimit_local_socialcert_requests_enable'));
        $this->assertFalse($mform->elementExists('ratelimit_local_socialcert_requests_limit'));
    }
}
