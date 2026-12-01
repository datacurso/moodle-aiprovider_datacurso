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
            'timezone' => 'privacy:metadata:datacurso_ai_services:timezone',
            'lang' => 'privacy:metadata:datacurso_ai_services:lang',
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
            'licensekey' => 'privacy:metadata:datacurso_course_service:licensekey',
            'ratelimit' => 'privacy:metadata:datacurso_course_service:ratelimit',
        ], 'privacy:metadata:datacurso_course_service');

        // Datacurso shop: license validation, credit balance and the per-user consumption ledger
        // that is mirrored locally.
        $collection->add_external_location_link('datacurso_shop', [
            'licensekey' => 'privacy:metadata:datacurso_shop:licensekey',
        ], 'privacy:metadata:datacurso_shop');

        // The rate limit is enforced and accumulated by the external Datacurso service
        // (token-manager); the consumption mirror table below only stores a local, synced-on-demand
        // copy of that same external history for the Report Builder report.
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

        // Per-user request counters of the request limit. They stay in Moodle: nothing of them is sent to the services.
        $collection->add_database_table('aiprovider_datacurso_reqlimit', [
            'userid' => 'privacy:metadata:aiprovider_datacurso_reqlimit:userid',
            'service' => 'privacy:metadata:aiprovider_datacurso_reqlimit:service',
            'windowstart' => 'privacy:metadata:aiprovider_datacurso_reqlimit:windowstart',
            'requests' => 'privacy:metadata:aiprovider_datacurso_reqlimit:requests',
            'timemodified' => 'privacy:metadata:aiprovider_datacurso_reqlimit:timemodified',
        ], 'privacy:metadata:aiprovider_datacurso_reqlimit');

        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        if (self::user_has_data($userid)) {
            $contextlist->add_user_context($userid);
        }
        return $contextlist;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_user) {
            return;
        }
        if (self::user_has_data($context->instanceid)) {
            $userlist->add_user($context->instanceid);
        }
    }

    /**
     * Export the user data held locally by this plugin.
     *
     * Remote data (prompts and consumption ledger retained by the Datacurso services) is not
     * reachable from here yet: the services expose no privacy endpoints. Once they do
     * (GET /privacy/users/export on plugins-ai and course-ai-v2, GET tokens/usuario-datos on the
     * shop, authenticated by License-Key and keyed by (site_id, userid)), a
     * self::request_remote_export($userid) call should be added here, wrapped in
     * try/catch (\Throwable) + debugging() so a remote failure never breaks the Moodle export.
     * Until then, erasure and export requests for remote data are handled through Datacurso support.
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
     * Delete all user data from this plugin tables for a given user.
     *
     * Remote erasure is not implemented yet because the Datacurso services expose no privacy
     * endpoints. The intended contract, to be wired here once available, is
     * self::request_remote_erasure($userid) right after the local delete_records() loop:
     * DELETE /privacy/users on plugins-ai and course-ai-v2, DELETE tokens/usuario-datos on the shop;
     * authenticated by License-Key, keyed by (site_id, userid), idempotent, 204 on success. The
     * call must be wrapped in try/catch (\Throwable) + debugging() so a remote failure never blocks
     * the Moodle deletion. Until then, remote erasure requests are handled through Datacurso support.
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
