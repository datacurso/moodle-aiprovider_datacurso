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
 * The instance form keeps the license key and the limits of the provider's own text and image actions (as the
 * settings page of the provider does on the 4.5 line). The limits of each suite plugin moved to the settings page of
 * the plugin; the instance form only carries their saved values along so that saving the form does not drop them.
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
     * The provider's own actions get a flat-keyed credit field each, like the 4.5 settings page of the provider.
     */
    public function test_own_actions_expose_a_credit_field(): void {
        $mform = $this->dispatch();

        $types = new \ReflectionProperty(\MoodleQuickForm::class, '_types');
        $types->setAccessible(true);
        $typemap = $types->getValue($mform);

        foreach (provider::get_actions_for_service(self::OWN) as $action) {
            $field = 'ratelimit_' . self::OWN . "_credit_{$action['key']}";
            $this->assertTrue($mform->elementExists($field), "Missing credit field {$field}");
            $this->assertSame(PARAM_INT, $typemap[$field] ?? null);
        }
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
     * The credit fields of the provider's own actions are prefilled from the catalogue default for the action.
     */
    public function test_credit_field_defaults_from_the_catalogue(): void {
        $mform = $this->dispatch();

        $action = provider::get_actions_for_service(self::OWN)[0];
        $field = 'ratelimit_' . self::OWN . "_credit_{$action['key']}";

        $this->assertEquals($action['default'], $mform->getElement($field)->getValue());
    }

    /**
     * The window value defaults to 1 (e.g. "1 hour"): the catalogue default is a credit budget, not a window length.
     */
    public function test_window_value_defaults_to_one(): void {
        $mform = $this->dispatch();

        $group = 'ratelimit_' . self::OWN . '_window';
        $this->assertTrue($mform->elementExists($group), "Missing time window group {$group}");

        $elements = [];
        foreach ($mform->getElement($group)->getElements() as $element) {
            $elements[$element->getName()] = $element;
        }

        $this->assertArrayHasKey('ratelimit_' . self::OWN . '_window_value', $elements);
        $this->assertArrayHasKey('ratelimit_' . self::OWN . '_window_unit', $elements);
        $this->assertEquals(1, $elements['ratelimit_' . self::OWN . '_window_value']->getValue());
        // HTML_QuickForm_select::getValue() always wraps the selected value(s) in an array.
        $this->assertSame(['hours'], $elements['ratelimit_' . self::OWN . '_window_unit']->getValue());
    }

    /**
     * The "limit" field is prefilled from the catalogue default (get_default_window_limit()).
     */
    public function test_limit_defaults_from_the_catalogue(): void {
        $mform = $this->dispatch();

        $field = 'ratelimit_' . self::OWN . '_limit';

        $this->assertTrue($mform->elementExists($field), "Missing limit field {$field}");
        $this->assertEquals(provider::get_default_window_limit(self::OWN), $mform->getElement($field)->getValue());
    }

    /**
     * The time window group and the credit fields carry a help button.
     */
    public function test_window_and_credit_fields_have_a_help_button(): void {
        $mform = $this->dispatch();

        $window = get_object_vars($mform->getElement('ratelimit_' . self::OWN . '_window'));
        $this->assertNotEmpty($window['_helpbutton'] ?? null);

        $action = provider::get_actions_for_service(self::OWN)[0];
        $credit = get_object_vars($mform->getElement('ratelimit_' . self::OWN . "_credit_{$action['key']}"));
        $this->assertNotEmpty($credit['_helpbutton'] ?? null);
    }

    /**
     * Credit fields carry a client-side positive-integer validation rule. There is no server-side validation() seam
     * on core_ai\form\ai_provider_form, so this must be a client rule registered via addRule().
     */
    public function test_credit_field_has_a_positive_integer_client_rule(): void {
        $mform = $this->dispatch();

        $action = provider::get_actions_for_service(self::OWN)[0];
        $field = 'ratelimit_' . self::OWN . "_credit_{$action['key']}";

        $reflection = new \ReflectionProperty(\MoodleQuickForm::class, '_rules');
        $reflection->setAccessible(true);
        $rules = $reflection->getValue($mform);
        $this->assertArrayHasKey($field, $rules, "Missing validation rule(s) for {$field}");

        $matching = array_filter(
            $rules[$field],
            static fn(array $rule): bool => $rule['type'] === 'regex' && $rule['validation'] === 'client'
        );
        $this->assertNotEmpty($matching, "Missing client-side regex rule for {$field}");

        $rule = reset($matching);
        $this->assertSame('/^[1-9]\d*$/', $rule['format']);
        $this->assertSame(1, preg_match($rule['format'], '4321'));
        $this->assertSame(0, preg_match($rule['format'], '0'));
        $this->assertSame(0, preg_match($rule['format'], 'abc'));
    }

    /**
     * Credit fields are hidden when the limit of the provider's own actions is disabled.
     */
    public function test_credit_fields_hide_when_the_limit_is_disabled(): void {
        $mform = $this->dispatch();

        $action = provider::get_actions_for_service(self::OWN)[0];
        $field = 'ratelimit_' . self::OWN . "_credit_{$action['key']}";

        $reflection = new \ReflectionProperty(\MoodleQuickForm::class, '_hideifs');
        $reflection->setAccessible(true);
        $hideifs = $reflection->getValue($mform);

        $this->assertContains($field, $hideifs['ratelimit_' . self::OWN . '_enable']['eq']['0'] ?? []);
    }

    /**
     * The saved limits of the suite plugins travel in hidden fields, so that saving the instance form (which stores
     * exactly the submitted fields) does not erase what is edited on the settings page of each plugin.
     */
    public function test_saved_limits_of_the_suite_plugins_are_kept_in_hidden_fields(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $instance = $this->create_instance([
            'licensekey' => 'k',
            'ratelimit_local_coursegen_enable' => 1,
            'ratelimit_local_coursegen_limit' => 900,
            'ratelimit_local_coursegen_credit_course_image' => 450,
            'ratelimit_local_socialcert_requests_limit' => 3,
            'ratelimit_local_jedomi_credit_default' => 7,
            'ratelimit_aiprovider_datacurso_limit' => 12,
            'ratelimit_aiprovider_datacurso_window_value' => 2,
            'ratelimit_aiprovider_datacurso_window_unit' => 'days',
            'ratelimit_aiprovider_datacurso_credit_image' => 31,
        ]);
        $mform = $this->dispatch_for_instance((int) $instance->id);

        foreach (
            [
                'ratelimit_local_coursegen_enable', 'ratelimit_local_coursegen_limit',
                'ratelimit_local_coursegen_credit_course_image', 'ratelimit_local_socialcert_requests_limit',
                'ratelimit_local_jedomi_credit_default',
            ] as $name
        ) {
            $this->assertTrue($mform->elementExists($name), $name);
            $this->assertSame('hidden', $mform->getElement($name)->getType(), $name);
        }
        // The visible field of the provider's own service stays visible, not hidden.
        $this->assertNotSame('hidden', $mform->getElement('ratelimit_aiprovider_datacurso_limit')->getType());
        // The fields of the provider's own actions, children of a group included, exist once and are not duplicated.
        $html = $mform->toHtml();
        foreach (['window_value', 'window_unit', 'credit_image', 'limit'] as $suffix) {
            $this->assertSame(1, substr_count($html, 'name="ratelimit_aiprovider_datacurso_' . $suffix . '"'), $suffix);
        }
        // Nothing is invented for keys that were never saved.
        $this->assertFalse($mform->elementExists('ratelimit_local_forum_ai_limit'));
    }

    /**
     * A new instance, or the instance of another provider, carries nothing: the catalogue defaults apply.
     */
    public function test_other_instances_carry_no_hidden_fields(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $other = $this->create_instance(
            ['apikey' => 'k', 'ratelimit_local_coursegen_limit' => 5],
            \aiprovider_openai\provider::class
        );

        foreach ([0, (int) $other->id, -1] as $id) {
            $mform = $this->dispatch_for_instance($id);
            $this->assertFalse($mform->elementExists('ratelimit_local_coursegen_limit'), (string) $id);
        }
    }

    /**
     * The credits of the provider's own actions are prefilled with the saved instance values.
     */
    public function test_own_credit_fields_prefill_from_the_saved_instance(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $instance = $this->create_instance(['licensekey' => 'k', 'ratelimit_aiprovider_datacurso_credit_image' => 44]);
        $mform = $this->dispatch_for_instance((int) $instance->id);

        $this->assertEquals(44, $mform->getElement('ratelimit_aiprovider_datacurso_credit_image')->getValue());
        $this->assertEquals(1, $mform->getElement('ratelimit_aiprovider_datacurso_credit_text')->getValue());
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
