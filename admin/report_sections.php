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

/**
 * Admin report sections for Datacurso AI Provider plugin.
 *
 * This file manages the main administrative report sections of the
 * Datacurso AI Provider plugin. It renders tabs for:
 * - AI consumption history
 * - General usage report
 * - Installed plugins list (each plugin links to its own settings page)
 * - Datacurso AI settings (a pointer to the provider settings page, no form)
 *
 * @package    aiprovider_datacurso
 * @category   admin
 * @copyright  2025 Industria Elearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require('../../../../config.php');

// Ensure the user is logged in and has permission to access this page.
$context = context_system::instance();
require_login();
require_capability('aiprovider/datacurso:viewreports', $context);

// Get the current tab parameter. Consumption history is the default landing tab.
$tab = optional_param('tab', 'consumption', PARAM_ALPHAEXT);
// An unknown tab shows the consumption history.
if (!in_array($tab, ['consumption', 'generalreport', 'pluginslist', 'config'], true)) {
    $tab = 'consumption';
}

// Set up page context and layout.
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => $tab]));
$PAGE->set_pagelayout('report');
$PAGE->set_title(get_string('reportspagetitle', 'aiprovider_datacurso'));

// Viewing the reports is not enough to open the settings tab: it needs the write capability (AIP-SEC-003).
if ($tab === 'config') {
    \aiprovider_datacurso\local\plugin_settings::require_manage_capability();
}

// Define tabs for navigation.
$tabs = [];
$tabs[] = new tabobject(
    'consumption',
    new moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'consumption']),
    get_string('link_consumptionhistory', 'aiprovider_datacurso')
);

$tabs[] = new tabobject(
    'generalreport',
    new moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'generalreport']),
    get_string('link_generalreport', 'aiprovider_datacurso')
);

$tabs[] = new tabobject(
    'pluginslist',
    new moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'pluginslist']),
    get_string('link_listplugings', 'aiprovider_datacurso')
);

// AIP-SEC-003: only users who may change the configuration get its tab.
if (\aiprovider_datacurso\form\settings_tenant_form::can_manage()) {
    $tabs[] = new tabobject(
        'config',
        new moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'config']),
        get_string('link_provider_config', 'aiprovider_datacurso')
    );
}

// Render page header and navigation.
echo $OUTPUT->header();

// Render custom header logo output.
$headerlogo = new \aiprovider_datacurso\output\header_logo();
echo $OUTPUT->render($headerlogo);

// Render tab navigation.
echo $OUTPUT->tabtree($tabs, $tab);

// Load tab content.
switch ($tab) {
    case 'config':
        // No form: points to the settings page of the provider, which opens in a new browser tab.
        echo $OUTPUT->heading(get_string('link_provider_config', 'aiprovider_datacurso'));
        echo $OUTPUT->render(new \aiprovider_datacurso\output\config_page());
        break;

    case 'consumption':
        // Sync the local mirror from the external API, then render the Report Builder system report.
        \aiprovider_datacurso\local\sync\consumption_sync::sync();
        $report = \core_reportbuilder\system_report_factory::create(
            \aiprovider_datacurso\reportbuilder\local\systemreports\consumption_history::class,
            $context
        );
        echo $report->output();
        break;

    case 'generalreport':
        // Keep the local mirror fresh so the charts read up-to-date data from it (not the shop).
        \aiprovider_datacurso\local\sync\consumption_sync::sync();

        // Render general statistics and charts.
        $page = new \aiprovider_datacurso\output\report_page();
        echo $OUTPUT->render($page);
        $PAGE->requires->js_call_amd('aiprovider_datacurso/report_charts', 'init');
        break;

    case 'pluginslist':
        // The provider and the Datacurso suite plugins with their install status and their state. On Moodle
        // Workplace the state is kept per tenant, as the rate limits are: a tenant administrator sees and
        // switches the state of their own tenant, and a site administrator also manages the site default,
        // which every tenant without its own value inherits.
        $owntenant = \aiprovider_datacurso\local\tenant_resolver::get_tenant_id();
        $notenant = \aiprovider_datacurso\local\tenant_resolver::NO_TENANT;
        $scope = $owntenant;
        $scopenotice = '';
        $scopeselector = null;
        if (\aiprovider_datacurso\local\tenant_resolver::is_tenancy_available()) {
            if (is_siteadmin()) {
                $scope = optional_param('plugintenant', $notenant, PARAM_INT);
                $options = [
                    $notenant => get_string('pluginscope_site', 'aiprovider_datacurso'),
                    $owntenant => get_string('pluginscope_tenant', 'aiprovider_datacurso'),
                ];
                if (!array_key_exists($scope, $options)) {
                    $options[$scope] = get_string('pluginscope_othertenant', 'aiprovider_datacurso', $scope);
                }
                $scopeselector = new \core\output\single_select(
                    new moodle_url('/ai/provider/datacurso/admin/report_sections.php', ['tab' => 'pluginslist']),
                    'plugintenant',
                    $options,
                    $scope,
                    null
                );
                $scopeselector->set_label(get_string('pluginscope', 'aiprovider_datacurso'));
            }
            $scopenotice = get_string(
                $scope === $notenant ? 'pluginscope_site_desc' : 'pluginscope_tenant_desc',
                'aiprovider_datacurso'
            );
        }

        // The first row is the provider itself, acting on the same scope: on the site scope its switch is the core
        // AI provider; on a tenant scope it is the tenant switch of the provider.
        $page = \aiprovider_datacurso\output\plugin_list_page::create($scope, $scopenotice, $scopeselector);
        echo $OUTPUT->render($page);
        break;
}

// Render page footer.
echo $OUTPUT->footer();
