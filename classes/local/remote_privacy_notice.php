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

namespace aiprovider_datacurso\local;

/**
 * Tells the site administrators that a remote erasure was given up.
 *
 * The notification names the user by Moodle id and the stores by name. It never carries the pseudonym or anything a
 * service answered: the administrator prints the pseudonym with cli/pseudonym.php when support asks for it.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class remote_privacy_notice {
    /**
     * Notify every site administrator. A notification that cannot be sent is only reported to developers.
     *
     * @param int $userid Moodle id of the user whose erasure was given up.
     * @param remote_privacy_result $result Outcome of the last attempt.
     */
    public static function send(int $userid, remote_privacy_result $result): void {
        $stores = [];
        foreach ($result->get_stores() as $store => $outcome) {
            if (self::is_left_over($outcome)) {
                $stores[] = $store;
            }
        }
        $data = (object) ['userid' => $userid, 'stores' => implode(', ', $stores)];
        foreach (get_admins() as $admin) {
            self::send_to($admin, $data);
        }
    }

    /**
     * Whether a store was not erased, or its erasure could not be confirmed.
     *
     * @param array $outcome Outcome of the store.
     * @return bool
     */
    private static function is_left_over(array $outcome): bool {
        if (in_array($outcome['status'], [remote_privacy_result::STATUS_FAILED, remote_privacy_result::STATUS_SKIPPED], true)) {
            return true;
        }
        return $outcome['confirmation'] === remote_privacy_result::CONFIRMATION_UNCONFIRMED;
    }

    /**
     * Send the notification to one administrator, in their language.
     *
     * @param \stdClass $admin Administrator user record.
     * @param \stdClass $data Values of the message: userid and stores.
     */
    private static function send_to(\stdClass $admin, \stdClass $data): void {
        $strings = get_string_manager();
        $message = new \core\message\message();
        $message->component = 'aiprovider_datacurso';
        $message->name = 'remoteprivacyfailed';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $admin;
        $message->notification = 1;
        $message->subject = $strings->get_string('remoteprivacyfailed_subject', 'aiprovider_datacurso', null, $admin->lang);
        $message->fullmessage = $strings->get_string('remoteprivacyfailed_body', 'aiprovider_datacurso', $data, $admin->lang);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = '';
        $message->smallmessage = $message->subject;
        try {
            message_send($message);
        } catch (\Throwable $e) {
            debugging('The remote erasure notification could not be sent: ' . get_class($e), DEBUG_DEVELOPER);
        }
    }
}
