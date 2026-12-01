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

namespace aiprovider_datacurso\output;

use aiprovider_datacurso\local\limit_settings;
use aiprovider_datacurso\local\request_limit_config;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/request_limit_config.php');

/**
 * Tests for the Configuration tab of the provider reports.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(config_page::class)]
final class config_page_test extends \advanced_testcase {
    /**
     * Render the tab.
     *
     * @return string
     */
    private function render(): string {
        global $PAGE;
        return $PAGE->get_renderer('core')->render(new config_page());
    }

    /**
     * The tab only links to the instance page of the provider, in a new browser tab, and holds no form.
     */
    public function test_tab_links_only_to_the_provider_instance_in_a_new_tab(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $instance = request_limit_config::get_instance();

        $html = $this->render();

        $this->assertStringContainsString('/ai/configure.php?id=' . $instance->id, $html);
        $this->assertMatchesRegularExpression(
            '~<a[^>]+href="[^"]*/ai/configure\.php\?id=' . $instance->id . '"[^>]*target="_blank"[^>]*rel="noopener noreferrer"~',
            $html
        );
        $this->assertStringNotContainsString('tab=pluginslist', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    /**
     * An enabled provider is reported as enabled, without the warning.
     */
    public function test_enabled_provider_shows_no_warning(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        request_limit_config::get_instance();

        $data = (new config_page())->export_for_template($PAGE->get_renderer('core'));
        $html = $this->render();

        $this->assertTrue($data['providerenabled']);
        $this->assertStringContainsString(get_string('config_provider_enabled', 'aiprovider_datacurso'), $html);
        $this->assertStringNotContainsString('alert-warning', $html);
    }

    /**
     * A disabled instance shows a warning with a link to the AI providers page; the button still opens the instance.
     */
    public function test_disabled_provider_shows_a_warning_with_the_providers_link(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();
        $instance = request_limit_config::get_instance();
        (new \core_ai\manager($DB))->disable_provider_instance($instance);
        $this->assertNull(limit_settings::get_provider_instance());

        $data = (new config_page())->export_for_template($PAGE->get_renderer('core'));
        $html = $this->render();

        $this->assertFalse($data['providerenabled']);
        $this->assertStringContainsString('alert-warning', $html);
        $this->assertStringContainsString('/admin/settings.php?section=aiprovider"', $html);
        $this->assertStringContainsString('license key alone is not enough', $html);
        $this->assertStringContainsString('/ai/configure.php?id=' . $instance->id, $html);
    }

    /**
     * Without any instance the warning is shown and the button opens the AI providers page, where one is created.
     */
    public function test_without_an_instance_the_button_opens_the_providers_page(): void {
        global $PAGE;
        $this->resetAfterTest();
        $this->setAdminUser();

        $data = (new config_page())->export_for_template($PAGE->get_renderer('core'));

        $this->assertFalse($data['providerenabled']);
        $this->assertStringEndsWith('/admin/settings.php?section=aiprovider', $data['settingsurl']);
        $this->assertStringContainsString('alert-warning', $this->render());
    }
}
