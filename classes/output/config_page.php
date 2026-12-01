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
use renderable;
use renderer_base;
use templatable;

/**
 * Configuration tab of the provider reports: where each setting lives, and whether the provider is enabled.
 *
 * It holds no form. The license key and the limits of the provider's own actions are in the provider instance form,
 * which the tab opens in a new browser tab; the limits of each plugin are on its own settings page (plugins list).
 * The provider is enabled when an enabled Datacurso instance exists. Provides the context for the
 * aiprovider_datacurso/config_page template.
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

        // The instance page when the site has one (enabled or not), else the AI providers page where it is created.
        $instance = limit_settings::get_first_provider_instance();
        $settingsurl = $instance === null
            ? $providersurl
            : (new \moodle_url('/ai/configure.php', ['id' => $instance->id]))->out(false);

        return [
            'providerenabled' => limit_settings::get_provider_instance() !== null,
            'settingsurl' => $settingsurl,
            'providersurl' => $providersurl,
            'disabledmessage' => get_string(
                'config_provider_disabled',
                'aiprovider_datacurso',
                (object) ['url' => $providersurl]
            ),
        ];
    }
}
