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

namespace aiprovider_datacurso\task;

use aiprovider_datacurso\event\remote_privacy_incomplete;
use aiprovider_datacurso\local\remote_privacy;
use aiprovider_datacurso\local\remote_privacy_notice;

/**
 * Retries the remote erasure of a user's data that did not reach every store.
 *
 * The task data holds the pseudonym, the stores still pending and whether the account is deleted; the pseudonym is
 * kept nowhere else and goes with the task. Moodle retries a failed adhoc task with a delay that doubles from one
 * minute up to one day, so the attempts span a little over seven days. After the last one the task ends, the event
 * remote_privacy_incomplete is logged as final and the site administrators are notified.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class erase_remote_privacy_task extends \core\task\adhoc_task {
    /** @var int Attempts before the erasure is given up. */
    public const ATTEMPTS = 18;

    /**
     * Queue an erasure; the same pending erasure is queued once.
     *
     * @param string $pseudonym Pseudonym of the user.
     * @param int $userid Moodle id, to name the user in the event.
     * @param string[] $stores remote_privacy::STORE_* constants still pending.
     * @param bool $accountdeleted Whether the Moodle account is deleted.
     */
    public static function queue(string $pseudonym, int $userid, array $stores, bool $accountdeleted): void {
        $task = new self();
        $task->set_component('aiprovider_datacurso');
        $task->set_custom_data([
            'pseudonym' => $pseudonym,
            'userid' => $userid,
            'stores' => array_values($stores),
            'account_deleted' => $accountdeleted,
        ]);
        $task->set_attempts_available(self::ATTEMPTS);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    #[\Override]
    public function execute() {
        $data = $this->get_custom_data();
        // Every attempt really calls the services, whatever failed earlier in this cron process.
        remote_privacy::reset_circuit_breaker();
        $result = \core\di::get(remote_privacy::class)->erase_pseudonym(
            (string) $data->pseudonym,
            (array) $data->stores,
            (bool) $data->account_deleted
        );
        $pending = $result->get_unhandled_stores();
        $left = $this->get_attempts_available();

        if ($pending !== [] && $left > 1) {
            $data->stores = $pending;
            $this->set_custom_data($data);
            throw new \moodle_exception('remoteprivacypending', 'aiprovider_datacurso');
        }
        if ($result->has_failures()) {
            $attempt = self::ATTEMPTS - $left + 1;
            remote_privacy_incomplete::create_from_result((int) $data->userid, $result, $attempt, true)->trigger();
            remote_privacy_notice::send((int) $data->userid, $result);
        }
    }
}
