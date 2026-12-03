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
 * Tenant configuration page of the Datacurso AI Provider: the tenant switch of the provider, the tenant license key and
 * the credit limit of the provider's own text and image actions.
 *
 * It edits the tenant of the current user or, for a site administrator, the tenant named by `tenantid` (the provider
 * row of a tenant scope in the plugins list links here with it).
 *
 * @package    aiprovider_datacurso
 * @category   admin
 * @copyright  2025 Industria Elearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../../config.php');

use aiprovider_datacurso\form\settings_tenant_form;
use aiprovider_datacurso\local\provider_settings;
use aiprovider_datacurso\local\tenant_resolver;

// Tenant to edit: on Moodle Workplace a site administrator may name one (the provider row of a tenant scope in the
// plugins list does); anyone else edits their own tenant.
$tenantparam = optional_param('tenantid', null, PARAM_INT);

require_login();

$context = context_system::instance();
// AIP-SEC-003: viewing the reports is not enough to change the configuration, and a tenant administrator only edits
// their own tenant.
$tenantid = settings_tenant_form::resolve_scope($tenantparam);

// On Moodle Workplace the site scope is not a tenant: the provider of the site is configured on its own page.
if (tenant_resolver::is_tenancy_available() && provider_settings::is_site_scope($tenantid)) {
    redirect(provider_settings::settings_url($tenantid));
}

global $PAGE, $OUTPUT;

// Page setup.
$url = new moodle_url(
    '/ai/provider/datacurso/admin/settings_tenant.php',
    $tenantparam === null ? [] : ['tenantid' => $tenantid]
);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('link_provider_config', 'aiprovider_datacurso'));
$PAGE->set_heading(get_string('pluginname', 'aiprovider_datacurso'));

// Form.
$form = new settings_tenant_form($url, ['tenantid' => $tenantid]);

// Cancel.
if ($form->is_cancelled()) {
    redirect(
        new moodle_url('/ai/provider/datacurso/admin/report_sections.php')
    );
}

// Submit. The form saves for the tenant edited and checks the capability and the scope again.
if ($data = $form->get_data()) {
    settings_tenant_form::save($data, $tenantid);

    redirect(
        $url,
        get_string('changessaved'),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Initial display.
$form->set_data_for_dynamic_submission();

echo $OUTPUT->header();
// A site administrator acting on a tenant is told which tenant the page changes.
if (tenant_resolver::is_tenancy_available() && $tenantparam !== null) {
    echo $OUTPUT->notification(
        \aiprovider_datacurso\local\plugin_settings::describe_scope($tenantid),
        \core\output\notification::NOTIFY_INFO
    );
}
$form->display();
echo $OUTPUT->footer();
