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

use aiprovider_datacurso\privacy\provider;
use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use core_privacy\tests\provider_testcase;

/**
 * Privacy tests for the local request counters of the request limit.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\privacy\provider
 */
final class privacy_reqlimit_test extends provider_testcase {
    /** @var \stdClass User owning two counters. */
    private \stdClass $user;

    /** @var \stdClass Other user, to prove isolation. */
    private \stdClass $otheruser;

    #[\Override]
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();

        $this->user = $this->getDataGenerator()->create_user();
        $this->otheruser = $this->getDataGenerator()->create_user();
        foreach (['local_socialcert' => 2, 'local_forum_ai' => 5] as $service => $requests) {
            $DB->insert_record('aiprovider_datacurso_reqlimit', (object) [
                'userid' => $this->user->id,
                'service' => $service,
                'windowstart' => 1700000000,
                'requests' => $requests,
                'timemodified' => 1700000100,
            ]);
        }
        $DB->insert_record('aiprovider_datacurso_reqlimit', (object) [
            'userid' => $this->otheruser->id,
            'service' => 'local_socialcert',
            'windowstart' => 1700000000,
            'requests' => 1,
            'timemodified' => 1700000000,
        ]);
    }

    /**
     * The counters table is declared, with every column.
     */
    public function test_metadata_declares_the_counters_table(): void {
        $tables = [];
        foreach (provider::get_metadata(new collection('aiprovider_datacurso'))->get_collection() as $item) {
            if ($item instanceof database_table) {
                $tables[$item->get_name()] = $item;
            }
        }

        $this->assertArrayHasKey('aiprovider_datacurso_reqlimit', $tables);
        $this->assertEqualsCanonicalizing(
            ['userid', 'service', 'windowstart', 'requests', 'timemodified'],
            array_keys($tables['aiprovider_datacurso_reqlimit']->get_privacy_fields())
        );
        $stringmanager = get_string_manager();
        foreach ($tables['aiprovider_datacurso_reqlimit']->get_privacy_fields() as $stringid) {
            $this->assertTrue($stringmanager->string_exists($stringid, 'aiprovider_datacurso'), $stringid);
        }
    }

    /**
     * A user with only counters is found in the user context, other users are not mixed in.
     */
    public function test_user_with_only_counters_has_a_context(): void {
        global $DB;
        $DB->delete_records('aiprovider_datacurso_consumption');

        $contextlist = provider::get_contexts_for_userid((int) $this->user->id);
        $this->assertSame(
            [(int) \context_user::instance($this->user->id)->id],
            array_map('intval', $contextlist->get_contextids())
        );

        $userlist = new userlist(\context_user::instance($this->user->id), 'aiprovider_datacurso');
        provider::get_users_in_context($userlist);
        $this->assertSame([(int) $this->user->id], array_map('intval', $userlist->get_userids()));

        // Another user never gets this user's context (they get only their own, for the pseudonym).
        $stranger = $this->getDataGenerator()->create_user();
        $this->assertNotContains(
            (int) \context_user::instance($this->user->id)->id,
            array_map('intval', provider::get_contexts_for_userid((int) $stranger->id)->get_contextids())
        );
    }

    /**
     * The export has every counter of the user, with readable dates, and none of another user.
     */
    public function test_export_includes_every_counter_of_the_user(): void {
        $context = \context_user::instance($this->user->id);

        $this->export_context_data_for_user($this->user->id, $context, 'aiprovider_datacurso');

        $data = writer::with_context($context)->get_data([
            get_string('privacy:metadata:aiprovider_datacurso', 'aiprovider_datacurso'),
            get_string('privacy:metadata:aiprovider_datacurso_reqlimit', 'aiprovider_datacurso'),
        ]);
        $this->assertCount(2, $data->records);
        $byservice = array_column($data->records, null, 'service');
        $this->assertSame(2, (int) $byservice['local_socialcert']->requests);
        $this->assertSame(5, (int) $byservice['local_forum_ai']->requests);
        $this->assertSame(
            \core_privacy\local\request\transform::datetime(1700000000),
            $byservice['local_socialcert']->windowstart
        );
    }

    /**
     * Deleting one user removes their counters only.
     */
    public function test_delete_for_user_removes_only_their_counters(): void {
        global $DB;
        $context = \context_user::instance($this->user->id);

        provider::delete_data_for_user(new approved_contextlist($this->user, 'aiprovider_datacurso', [$context->id]));

        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $this->user->id]));
        $this->assertSame(1, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $this->otheruser->id]));
    }

    /**
     * Deleting all users of a user context removes the counters of that user.
     */
    public function test_delete_for_all_users_in_context(): void {
        global $DB;

        provider::delete_data_for_all_users_in_context(\context_user::instance($this->user->id));

        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $this->user->id]));
        $this->assertSame(1, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $this->otheruser->id]));
    }

    /**
     * Deleting an approved user list removes the counters of those users.
     */
    public function test_delete_for_approved_userlist(): void {
        global $DB;
        $context = \context_user::instance($this->user->id);

        provider::delete_data_for_users(new approved_userlist($context, 'aiprovider_datacurso', [$this->user->id]));

        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $this->user->id]));
        $this->assertSame(1, $DB->count_records('aiprovider_datacurso_reqlimit', ['userid' => $this->otheruser->id]));
    }
}
