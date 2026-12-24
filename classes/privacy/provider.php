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

namespace aiprovider_datacurso\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\metadata\provider as metadata_provider;
use core_privacy\local\request\core_userlist_provider;
use core_privacy\local\request\plugin\provider as plugin_provider;
use core_privacy\local\request\transform;
use core_privacy\local\request\writer;
use aiprovider_datacurso\local\outbound_privacy;
use aiprovider_datacurso\event\remote_privacy_incomplete;
use aiprovider_datacurso\local\remote_privacy;
use aiprovider_datacurso\local\remote_privacy_result;
use stdClass;

/**
 * Privacy Subsystem for aiprovider_datacurso implementing metadata provider.
 *
 * @package    aiprovider_datacurso
 * @copyright  2025 Wilber Narvaez <https://datacurso.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements core_userlist_provider, metadata_provider, plugin_provider {
    #[\Override]
    public static function get_metadata(collection $collection): collection {
        // AI services (plugins-ai / eu.plugins-ai): text, summary and image generation requests
        // sent by the processors, plus every request made through ai_services_api.
        $collection->add_external_location_link('datacurso_ai_services', [
            'prompt' => 'privacy:metadata:datacurso_ai_services:prompt',
            'messages' => 'privacy:metadata:datacurso_ai_services:messages',
            'model' => 'privacy:metadata:datacurso_ai_services:model',
            'n' => 'privacy:metadata:datacurso_ai_services:n',
            'size' => 'privacy:metadata:datacurso_ai_services:size',
            'userid' => 'privacy:metadata:datacurso_ai_services:userid',
            'site_id' => 'privacy:metadata:datacurso_ai_services:site_id',
            'site_url' => 'privacy:metadata:datacurso_ai_services:site_url',
            'lang' => 'privacy:metadata:datacurso_ai_services:lang',
            'tenant_id' => 'privacy:metadata:datacurso_ai_services:tenant_id',
            'file' => 'privacy:metadata:datacurso_ai_services:file',
            'licensekey' => 'privacy:metadata:datacurso_ai_services:licensekey',
            'ratelimit' => 'privacy:metadata:datacurso_ai_services:ratelimit',
        ], 'privacy:metadata:datacurso_ai_services');

        // Course creation service (course-ai-v2): requests made through ai_course_api.
        $collection->add_external_location_link('datacurso_course_service', [
            'payload' => 'privacy:metadata:datacurso_course_service:payload',
            'file' => 'privacy:metadata:datacurso_course_service:file',
            'userid' => 'privacy:metadata:datacurso_course_service:userid',
            'site_id' => 'privacy:metadata:datacurso_course_service:site_id',
            'site_url' => 'privacy:metadata:datacurso_course_service:site_url',
            'timezone' => 'privacy:metadata:datacurso_course_service:timezone',
            'lang' => 'privacy:metadata:datacurso_course_service:lang',
            'tenant_id' => 'privacy:metadata:datacurso_course_service:tenant_id',
            'licensekey' => 'privacy:metadata:datacurso_course_service:licensekey',
            'ratelimit' => 'privacy:metadata:datacurso_course_service:ratelimit',
        ], 'privacy:metadata:datacurso_course_service');

        // Datacurso shop: license validation, credit balance and the per-user consumption ledger
        // that is mirrored locally. Moodle sends it only the license key; the ledger rows are written
        // from the requests the Datacurso services charge and are returned to this site.
        $collection->add_external_location_link('datacurso_shop', [
            'licensekey' => 'privacy:metadata:datacurso_shop:licensekey',
            'userid' => 'privacy:metadata:datacurso_shop:userid',
            'service' => 'privacy:metadata:datacurso_shop:service',
            'action' => 'privacy:metadata:datacurso_shop:action',
            'credits' => 'privacy:metadata:datacurso_shop:credits',
            'balance' => 'privacy:metadata:datacurso_shop:balance',
            'timecreated' => 'privacy:metadata:datacurso_shop:timecreated',
        ], 'privacy:metadata:datacurso_shop');

        // Datacurso token manager: applies the per-user limits and records consumption. It receives the user data
        // from the AI services, which forward them from the requests sent by this site, and the privacy requests of
        // remote_privacy (POST /privacy/erase and /privacy/export). The configuration of the site (POST
        // /site-config) holds the site id and URL and no user data.
        $collection->add_external_location_link('datacurso_token_manager', [
            'licensekey' => 'privacy:metadata:datacurso_token_manager:licensekey',
            'site_id' => 'privacy:metadata:datacurso_token_manager:site_id',
            'site_url' => 'privacy:metadata:datacurso_token_manager:site_url',
            'userid' => 'privacy:metadata:datacurso_token_manager:userid',
            'service_id' => 'privacy:metadata:datacurso_token_manager:service_id',
            'ratelimit' => 'privacy:metadata:datacurso_token_manager:ratelimit',
            'consumption' => 'privacy:metadata:datacurso_token_manager:consumption',
            'siteconfig' => 'privacy:metadata:datacurso_token_manager:siteconfig',
        ], 'privacy:metadata:datacurso_token_manager');

        // Local mirror of the credit-consumption history used for the admin reports.
        $collection->add_database_table('aiprovider_datacurso_consumption', [
            'externalid' => 'privacy:metadata:aiprovider_datacurso_consumption:externalid',
            'userid' => 'privacy:metadata:aiprovider_datacurso_consumption:userid',
            'tenant_id' => 'privacy:metadata:aiprovider_datacurso_consumption:tenant_id',
            'service' => 'privacy:metadata:aiprovider_datacurso_consumption:service',
            'action' => 'privacy:metadata:aiprovider_datacurso_consumption:action',
            'credits' => 'privacy:metadata:aiprovider_datacurso_consumption:credits',
            'balance' => 'privacy:metadata:aiprovider_datacurso_consumption:balance',
            'timecreated' => 'privacy:metadata:aiprovider_datacurso_consumption:timecreated',
        ], 'privacy:metadata:aiprovider_datacurso_consumption');

        // Request limit v2: the single request counter lives in the Datacurso services, which keep, per site and
        // pseudonymous user, the counter of each window. The 90 day request log only records the requests whose
        // signature is not valid (accepted or refused); requests with a valid one are counted by hour without
        // personal data.
        $collection->add_external_location_link('datacurso_request_counter', [
            'userid' => 'privacy:metadata:datacurso_request_counter:userid',
            'site' => 'privacy:metadata:datacurso_request_counter:site',
            'counter' => 'privacy:metadata:datacurso_request_counter:counter',
            'window' => 'privacy:metadata:datacurso_request_counter:window',
        ], 'privacy:metadata:datacurso_request_counter');
        $collection->add_external_location_link('datacurso_request_log', [
            'site' => 'privacy:metadata:datacurso_request_log:site',
            'userid' => 'privacy:metadata:datacurso_request_log:userid',
            'route' => 'privacy:metadata:datacurso_request_log:route',
            'signatureresult' => 'privacy:metadata:datacurso_request_log:signatureresult',
            'plugin' => 'privacy:metadata:datacurso_request_log:plugin',
        ], 'privacy:metadata:datacurso_request_log');

        // The old local counter table is no longer written; it is kept declared until it is dropped.
        $collection->add_database_table('aiprovider_datacurso_reqlimit', [
            'userid' => 'privacy:metadata:aiprovider_datacurso_reqlimit:userid',
            'service' => 'privacy:metadata:aiprovider_datacurso_reqlimit:service',
            'windowstart' => 'privacy:metadata:aiprovider_datacurso_reqlimit:windowstart',
            'requests' => 'privacy:metadata:aiprovider_datacurso_reqlimit:requests',
            'timemodified' => 'privacy:metadata:aiprovider_datacurso_reqlimit:timemodified',
        ], 'privacy:metadata:aiprovider_datacurso_reqlimit');

        return $collection;
    }

    /**
     * The user context is returned when the user has local rows, and also whenever the site has a
     * pseudonym secret, even without local rows.
     *
     * The remote services (the token manager and the shop above all) keep data under the pseudonym of
     * the user, and the local rows say nothing reliable about it: the consumption mirror is synced on
     * demand, the request counters only exist when a request limit is configured, and the AI tutor
     * sessions leave no local row at all. The pseudonym itself is personal data the site can always
     * recompute, and it is what Datacurso support needs to erase or export the remote data, so every
     * export carries it (see {@see self::export_user_data()}). A site without a secret never sent a
     * pseudonym, so then only local rows count. {@see self::get_users_in_context()} applies the same
     * rule. The pseudonym is derived, not stored, so there is nothing local to delete for it; the delete
     * paths erase the remote data kept under it (see {@see self::delete_user_data()}).
     *
     * @param int $userid The user to search.
     * @return contextlist
     */
    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if (self::user_has_data($userid) || outbound_privacy::has_pseudonym_secret()) {
            $contextlist->add_user_context($userid);
        }
        return $contextlist;
    }

    /**
     * Same rule as {@see self::get_contexts_for_userid()}: local rows or a site pseudonym secret.
     *
     * @param userlist $userlist The userlist containing the list of users who have data in this context/plugin combination.
     */
    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_user) {
            return;
        }
        if (self::user_has_data($context->instanceid) || outbound_privacy::has_pseudonym_secret()) {
            $userlist->add_user($context->instanceid);
        }
    }

    /**
     * Export the user data held locally by this plugin, the pseudonym of the user and the remote data.
     *
     * Exports the rows of the user in aiprovider_datacurso_consumption and aiprovider_datacurso_reqlimit,
     * and, when the site has a pseudonym secret, the pseudonym the remote Datacurso services know the
     * user by, as metadata of the plugin subcontext. It is the value to quote to Datacurso support to
     * erase or export the data a service could not handle automatically. The secret is never created here.
     * It also exports the outcome of {@see remote_privacy::export()} per store, under the subfolder
     * "privacy:export:remote": the data of the stores that export it (the course service, the AI tutor chat
     * sessions and the token manager), or the status of the others (unsupported, failed, skipped or nothing).
     *
     * @param approved_contextlist $contextlist The approved contexts to export information for.
     */
    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        if (empty($contextlist->count())) {
            return;
        }
        $user = $contextlist->get_user();
        $context = \context_user::instance($user->id);
        $tables = static::get_table_user_map($user);

        $pseudonym = outbound_privacy::get_existing_pseudonym((int) $user->id);
        if ($pseudonym !== null) {
            writer::with_context($context)->export_metadata(
                [get_string('privacy:metadata:aiprovider_datacurso', 'aiprovider_datacurso')],
                'pseudonym',
                $pseudonym,
                get_string('privacy:export:pseudonym', 'aiprovider_datacurso')
            );
        }

        foreach ($tables as $table => $filterparams) {
            // Collect every row first and export them in a single call: export_data() writes to a
            // path derived from the subcontext, so calling it once per record would make each row
            // overwrite the previous one and only the last would survive in the export.
            $rows = [];
            $records = $DB->get_recordset($table, $filterparams);
            foreach ($records as $record) {
                foreach (['timecreated', 'windowstart', 'timemodified'] as $timefield) {
                    if (isset($record->{$timefield})) {
                        $record->{$timefield} = transform::datetime($record->{$timefield});
                    }
                }
                $rows[] = $record;
            }
            $records->close();

            if (empty($rows)) {
                continue;
            }

            writer::with_context($context)->export_data([
                get_string('privacy:metadata:aiprovider_datacurso', 'aiprovider_datacurso'),
                get_string('privacy:metadata:' . $table, 'aiprovider_datacurso'),
            ], (object) ['records' => $rows]);
        }

        self::export_remote_data($context, (int) $user->id);
    }

    /**
     * Export the outcome of the remote export, store by store. A remote problem never stops the export.
     *
     * @param \context_user $context Context of the user.
     * @param int $userid The user ID.
     */
    private static function export_remote_data(\context_user $context, int $userid): void {
        try {
            $result = \core\di::get(remote_privacy::class)->export($userid);
        } catch (\Throwable $e) {
            debugging('The remote export failed: ' . get_class($e), DEBUG_DEVELOPER);
            return;
        }
        self::report_incomplete($userid, $result);
        foreach ($result->get_stores() as $store => $outcome) {
            writer::with_context($context)->export_data([
                get_string('privacy:metadata:aiprovider_datacurso', 'aiprovider_datacurso'),
                get_string('privacy:export:remote', 'aiprovider_datacurso'),
                $store,
            ], (object) $outcome);
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context) {
        if ($context->contextlevel == CONTEXT_USER) {
            self::delete_user_data($context->instanceid);
        }
    }

    /**
     * Delete multiple users within a single context.
     *
     * @param approved_userlist $userlist The approved context and user information to delete information for.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof \context_user) {
            self::delete_user_data($context->instanceid);
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        if (empty($contextlist->count())) {
            return;
        }
        foreach ($contextlist->get_contexts() as $context) {
            if ($context->contextlevel == CONTEXT_USER) {
                self::delete_user_data($context->instanceid);
            }
        }
    }

    /**
     * Delete all user data of this plugin for a given user, locally and then in the Datacurso services.
     *
     * Deletes the rows of the user in aiprovider_datacurso_consumption and aiprovider_datacurso_reqlimit,
     * then asks {@see remote_privacy::erase()} to erase the data the course service (course generator and
     * Smart Rules AI requests), the AI services (AI tutor chat sessions) and the token manager (with the shop,
     * where it supports it) keep under the pseudonym of the user. The local deletion never depends on the
     * remote one: a remote failure is only reported to developers, in the log of external requests and, when a
     * store was not handled, with the event remote_privacy_incomplete; a failed or skipped store is retried by
     * an adhoc task. A store that cannot be reached automatically (a shop without the route, older services) is
     * requested from Datacurso support with the pseudonym of the user, which the privacy export carries and the
     * CLI script cli/pseudonym.php prints from the user id, also after the user is deleted.
     *
     * @param int $userid The user ID
     * @return void
     */
    private static function delete_user_data(int $userid) {
        global $DB;

        $userdata = new stdClass();
        $userdata->id = $userid;

        $tables = self::get_table_user_map($userdata);
        foreach ($tables as $table => $filterparams) {
            $DB->delete_records($table, $filterparams);
        }

        self::erase_remote_data($userid);
    }

    /**
     * Erase the remote data of a user, never letting a remote problem reach the caller.
     *
     * Each remote call is in the log of external requests (event external_request_completed). When a store failed,
     * was skipped or its erasure is unconfirmed, the event remote_privacy_incomplete is logged too, so the
     * administrator can rerun the data request or ask Datacurso support with the user's pseudonym.
     *
     * @param int $userid The user ID
     */
    private static function erase_remote_data(int $userid): void {
        try {
            $result = \core\di::get(remote_privacy::class)->erase($userid);
        } catch (\Throwable $e) {
            debugging('The remote erasure failed: ' . get_class($e), DEBUG_DEVELOPER);
            return;
        }
        self::report_incomplete($userid, $result);
    }

    /**
     * Log the event remote_privacy_incomplete when a reachable store was not handled; never throws.
     *
     * Unsupported stores (a shop or services without the route) are expected and alone do not count.
     *
     * @param int $userid The user ID
     * @param remote_privacy_result $result Outcome of the remote operation.
     */
    private static function report_incomplete(int $userid, remote_privacy_result $result): void {
        if (!$result->has_failures()) {
            return;
        }
        try {
            remote_privacy_incomplete::create_from_result($userid, $result)->trigger();
        } catch (\Throwable $e) {
            debugging('The remote privacy event could not be logged: ' . get_class($e), DEBUG_DEVELOPER);
        }
    }

    /**
     * Whether the user has data stored in this plugin tables.
     *
     * @param int $userid The user ID
     * @return bool
     */
    private static function user_has_data(int $userid): bool {
        global $DB;
        $userdata = new stdClass();
        $userdata->id = $userid;

        $tables = self::get_table_user_map($userdata);
        foreach ($tables as $table => $filterparams) {
            if ($DB->record_exists($table, $filterparams)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Map of tables containing user data and their filter params for a given user.
     *
     * @param stdClass $user The user
     * @return array<string,array<string,int>>
     */
    protected static function get_table_user_map(stdClass $user): array {
        return [
            'aiprovider_datacurso_consumption' => ['userid' => (int) $user->id],
            'aiprovider_datacurso_reqlimit' => ['userid' => (int) $user->id],
        ];
    }
}
