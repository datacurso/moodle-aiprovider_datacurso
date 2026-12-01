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

use renderable;
use renderer_base;
use templatable;

/**
 * Configuration tab of the provider reports: where each setting lives, and whether the provider is enabled.
 *
 * It holds no form. The settings page of the provider in Moodle opens in a new browser tab; a user who may manage the
 * configuration but not the site settings (a tenant administrator) is sent to the tenant settings page instead.
 * Provides the context for the aiprovider_datacurso/config_page template.
 *
 * @package    aiprovider_datacurso
 * @category   output
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config_page implements renderable, templatable {
    /**
     * Export data for the Mustache template.
     *
     * @param renderer_base $output The renderer instance.
     * @return array{providerenabled: bool, settingsurl: string, providersurl: string,
     *     disabledmessage: string}
     */
    public function export_for_template(renderer_base $output): array {
        $providersurl = (new \moodle_url('/admin/settings.php', ['section' => 'aiprovider']))->out(false);

        return [
            'providerenabled' => \core\plugininfo\aiprovider::is_plugin_enabled('datacurso'),
            'settingsurl' => $this->get_settings_url(),
            'providersurl' => $providersurl,
            'disabledmessage' => get_string(
                'config_provider_disabled',
                'aiprovider_datacurso',
                (object) ['url' => $providersurl]
            ),
        ];
    }

    /**
     * Page the button opens: the provider settings in Moodle, or the tenant settings for who cannot see those.
     *
     * @return string
     */
    private function get_settings_url(): string {
        if (has_capability('moodle/site:config', \context_system::instance())) {
            return (new \moodle_url('/admin/settings.php', ['section' => 'aiprovider_datacurso']))->out(false);
        }
        return (new \moodle_url('/ai/provider/datacurso/admin/settings_tenant.php'))->out(false);
    }
}
