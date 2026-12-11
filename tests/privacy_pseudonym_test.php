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

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;
use aiprovider_datacurso\local\outbound_privacy;
use aiprovider_datacurso\privacy\provider;

/**
 * Privacy tests for the user pseudonym held by the remote Datacurso services (AIP-PRIV-001-R1).
 *
 * The token manager and the shop have no privacy endpoint: their data is erased or exported by
 * Datacurso support from the pseudonym of the user. The privacy export of the provider gives the
 * user that pseudonym, even when no local row of the user is left.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\privacy\provider
 */
final class privacy_pseudonym_test extends provider_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Subcontext of the plugin in the user export.
     *
     * @return string[]
     */
    private function plugin_subcontext(): array {
        return [get_string('privacy:metadata:aiprovider_datacurso', 'aiprovider_datacurso')];
    }

    /**
     * A user without local rows is still found once the site has a secret: the remote services may hold
     * data under the pseudonym although the local rows were purged or never written.
     */
    public function test_user_without_local_rows_is_found_when_the_site_has_a_secret(): void {
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);

        $contextlist = provider::get_contexts_for_userid((int) $user->id);
        $this->assertSame([(int) $usercontext->id], array_map('intval', $contextlist->get_contextids()));

        $userlist = new userlist($usercontext, 'aiprovider_datacurso');
        provider::get_users_in_context($userlist);
        $this->assertSame([(int) $user->id], array_map('intval', $userlist->get_userids()));
    }

    /**
     * The export carries the pseudonym of the user, with a description saying what to do with it.
     */
    public function test_export_includes_the_pseudonym(): void {
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);

        $this->export_all_data_for_user((int) $user->id, 'aiprovider_datacurso');

        $metadata = writer::with_context($usercontext)->get_metadata($this->plugin_subcontext(), 'pseudonym', false);
        $this->assertNotNull($metadata);
        $this->assertSame(outbound_privacy::pseudonymise_userid($user->id), $metadata->value);
        $this->assertSame(get_string('privacy:export:pseudonym', 'aiprovider_datacurso'), $metadata->description);
    }

    /**
     * Without a secret no request ever left the site with a pseudonym: a user without local rows has no
     * context, and neither the lookup nor the export creates the secret.
     */
    public function test_without_a_secret_nothing_is_found_and_no_secret_is_created(): void {
        global $DB;
        unset_config('pseudonym_secret', 'aiprovider_datacurso');
        $user = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);

        $this->assertCount(0, provider::get_contexts_for_userid((int) $user->id));
        $userlist = new userlist($usercontext, 'aiprovider_datacurso');
        provider::get_users_in_context($userlist);
        $this->assertSame([], $userlist->get_userids());

        // With a local row the user is found, and the export still has no pseudonym.
        $DB->insert_record('aiprovider_datacurso_reqlimit', (object) [
            'userid' => $user->id,
            'service' => 'local_socialcert',
            'windowstart' => 1700000000,
            'requests' => 1,
            'timemodified' => 1700000000,
        ]);
        $this->export_all_data_for_user((int) $user->id, 'aiprovider_datacurso');

        $this->assertNull(writer::with_context($usercontext)->get_metadata($this->plugin_subcontext(), 'pseudonym'));
        $this->assertEmpty(get_config('aiprovider_datacurso', 'pseudonym_secret'));
    }

    /**
     * Deleting the data of a user found only through the pseudonym succeeds and leaves other users alone:
     * the pseudonym is derived, not stored, so there is nothing local to delete for it.
     */
    public function test_delete_paths_accept_a_user_without_local_rows(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $usercontext = \context_user::instance($user->id);
        $DB->insert_record('aiprovider_datacurso_reqlimit', (object) [
            'userid' => $other->id,
            'service' => 'local_socialcert',
            'windowstart' => 1700000000,
            'requests' => 1,
            'timemodified' => 1700000000,
        ]);

        provider::delete_data_for_user(new approved_contextlist($user, 'aiprovider_datacurso', [$usercontext->id]));
        provider::delete_data_for_users(new approved_userlist($usercontext, 'aiprovider_datacurso', [$user->id]));
        provider::delete_data_for_all_users_in_context($usercontext);

        $this->assertSame(1, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $other->id]));
        $this->assertNotEmpty(get_config('aiprovider_datacurso', 'pseudonym_secret'));
    }

    /**
     * The description of the exported pseudonym exists in every language of the plugin.
     */
    public function test_pseudonym_export_string_exists_in_every_language(): void {
        global $CFG;

        $files = glob($CFG->dirroot . '/ai/provider/datacurso/lang/*/aiprovider_datacurso.php');
        $this->assertCount(7, $files);
        foreach ($files as $file) {
            $string = [];
            include($file);
            foreach (['privacy:export:pseudonym', 'cli_pseudonym_help', 'cli_pseudonym_nosecret'] as $id) {
                $this->assertNotEmpty($string[$id] ?? '', basename(dirname($file)) . ': ' . $id);
            }
        }
    }
}
