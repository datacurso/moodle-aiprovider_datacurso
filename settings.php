<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Plugin administration pages are defined here.
 *
 * @package     aiprovider_datacurso
 * @category    admin
 * @copyright   Josue <josue@datacurso.com>
 * @license     https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use core_ai\admin\admin_settingspage_provider;

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingspage_provider(
        'aiprovider_datacurso',
        new lang_string('pluginname', 'aiprovider_datacurso'),
        'moodle/site:config',
        true
    );

    // Build full settings only when the selected settings page is rendered.
    // This keeps the admin tree fast while loading per-service rate-limit
    // controls on demand.
    if ($ADMIN->fulltree) {
        // Settings general.
        $settings->add(new admin_setting_heading(
            'aiprovider_datacurso/general',
            new lang_string('settings', 'core'),
            ''
        ));

        // License key.
        $licensekey = new admin_setting_configpasswordunmask(
            'aiprovider_datacurso/licensekey',
            new lang_string('licensekey', 'aiprovider_datacurso'),
            new lang_string('licensekey_desc', 'aiprovider_datacurso'),
            ''
        );
        // The licence decides which region serves this site, and it is the only thing that does.
        // Saving a new one drops the region resolved for the old one, so the next request resolves
        // it again instead of answering for a licence that is no longer in force.
        $licensekey->set_updatedcallback(
            'aiprovider_datacurso\local\license_region::forget'
        );
        $settings->add($licensekey);

        // The limits of each suite plugin live on its own settings page (plugins list). Only the provider's own
        // text and image actions are limited here, next to the license key.
        $settings->add(new admin_setting_description(
            'aiprovider_datacurso/ratelimits_moved',
            new lang_string('ratelimits_heading', 'aiprovider_datacurso'),
            new lang_string('ratelimits_moved_desc', 'aiprovider_datacurso', (object) [
                'url' => (new moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'pluginslist']))->out(),
            ])
        ));

        $settings->add(new admin_setting_heading(
            'aiprovider_datacurso/providerlimits',
            new lang_string('providerlimits_heading', 'aiprovider_datacurso'),
            ''
        ));

        // Credit limit: counted by the Datacurso service after the AI answers.
        $settings->add(new admin_setting_heading(
            'aiprovider_datacurso/providercreditlimit',
            new lang_string('pluginsettings_creditlimit_heading', 'aiprovider_datacurso'),
            new lang_string('pluginsettings_creditlimit_desc', 'aiprovider_datacurso')
        ));
        $settings->add(new admin_setting_configcheckbox(
            'aiprovider_datacurso/ratelimit_aiprovider_datacurso_enable',
            new lang_string('ratelimit_enable', 'aiprovider_datacurso'),
            new lang_string('ratelimit_enable_help', 'aiprovider_datacurso'),
            0
        ));
        $settings->add(new admin_setting_configtext(
            'aiprovider_datacurso/ratelimit_aiprovider_datacurso_limit',
            new lang_string('ratelimit_limit', 'aiprovider_datacurso'),
            new lang_string('ratelimit_limit_help', 'aiprovider_datacurso'),
            \aiprovider_datacurso\provider::get_default_window_limit('aiprovider_datacurso'),
            PARAM_INT
        ));
        $settings->add(new \aiprovider_datacurso\admin_setting_ratelimit_window(
            'aiprovider_datacurso/ratelimit_aiprovider_datacurso_window',
            new lang_string('ratelimit_window', 'aiprovider_datacurso'),
            new lang_string('ratelimit_window_help', 'aiprovider_datacurso')
        ));
        $settings->add(new \aiprovider_datacurso\admin_setting_credit_per_action(
            'aiprovider_datacurso/ratelimit_aiprovider_datacurso_creditperaction',
            new lang_string('ratelimit_creditperaction', 'aiprovider_datacurso'),
            new lang_string('ratelimit_creditperaction_help', 'aiprovider_datacurso'),
            'aiprovider_datacurso'
        ));

        // Request limit: counted by Moodle before each request is sent.
        $settings->add(new admin_setting_heading(
            'aiprovider_datacurso/providerrequestlimit',
            new lang_string('pluginsettings_requestlimit_heading', 'aiprovider_datacurso'),
            new lang_string('pluginsettings_requestlimit_desc', 'aiprovider_datacurso')
        ));
        $settings->add(new admin_setting_configcheckbox(
            'aiprovider_datacurso/ratelimit_aiprovider_datacurso_requests_enable',
            new lang_string('requestlimit_enable', 'aiprovider_datacurso'),
            new lang_string('requestlimit_enable_help', 'aiprovider_datacurso'),
            0
        ));
        $settings->add(new \aiprovider_datacurso\admin_setting_min_int(
            'aiprovider_datacurso/ratelimit_aiprovider_datacurso_requests_limit',
            new lang_string('requestlimit_limit', 'aiprovider_datacurso'),
            new lang_string('requestlimit_limit_help', 'aiprovider_datacurso'),
            \aiprovider_datacurso\local\limit_settings::DEFAULT_REQUEST_LIMIT,
            1
        ));
        $settings->add(new \aiprovider_datacurso\admin_setting_ratelimit_window(
            'aiprovider_datacurso/ratelimit_aiprovider_datacurso_requests_window',
            new lang_string('requestlimit_window', 'aiprovider_datacurso'),
            new lang_string('requestlimit_window_help', 'aiprovider_datacurso')
        ));
    }

    $ADMIN->add('reports', new admin_externalpage(
        'aiprovider_datacurso_reports',
        get_string('link_generalreport_datacurso', 'aiprovider_datacurso'),
        new moodle_url('/ai/provider/datacurso/admin/report_sections.php'),
        'moodle/site:config'
    ));
}
