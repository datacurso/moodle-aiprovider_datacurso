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

/**
 * Tests for the links of the provider's own entry in the plugins list (Moodle 5.x).
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(provider_settings::class)]
final class provider_settings_test extends \advanced_testcase {
    /**
     * The settings link of the provider always opens its own settings page, as on the 4.5 line, with or without an
     * instance.
     */
    public function test_settings_url_is_the_provider_settings_page(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $expected = new \moodle_url('/ai/provider/datacurso/admin/plugin_settings.php', ['component' => 'aiprovider_datacurso']);
        $this->assertSame($expected->out(false), provider_settings::get_settings_url()->out(false));

        (new \core_ai\manager($DB))->create_provider_instance(
            classname: \aiprovider_datacurso\provider::class,
            name: 'Datacurso',
            enabled: true,
            config: ['licensekey' => 'test-key'],
        );
        $this->assertSame($expected->out(false), provider_settings::get_settings_url()->out(false));
    }

    /**
     * The license key stays reachable: the instance URL opens the instance form, which returns to the settings page of
     * the provider, or the AI providers page when there is no instance.
     */
    public function test_instance_url_opens_the_instance_form(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();

        $providers = new \moodle_url('/admin/settings.php', ['section' => 'aiprovider']);
        $this->assertSame($providers->out(false), provider_settings::get_instance_url()->out(false));

        $instance = (new \core_ai\manager($DB))->create_provider_instance(
            classname: \aiprovider_datacurso\provider::class,
            name: 'Datacurso',
            enabled: false,
            config: ['licensekey' => 'test-key'],
        );

        $url = provider_settings::get_instance_url();
        $this->assertStringEndsWith('/ai/configure.php', $url->get_path(false));
        $this->assertEquals($instance->id, $url->get_param('id'));
        $this->assertSame(
            provider_settings::get_settings_url()->out_as_local_url(false),
            $url->get_param('returnurl')
        );
    }
}
