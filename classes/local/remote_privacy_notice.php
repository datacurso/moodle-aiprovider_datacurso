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
 * The notification names the user by Moodle id, then the stores not erased and, apart, those erased without
 * confirmation. It never carries the pseudonym or anything a service answered: the administrator prints the pseudonym
 * with cli/pseudonym.php when support asks for it.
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
        $data = (object) [
            'userid' => $userid,
            'notdeleted' => implode(', ', $result->get_unhandled_stores()),
            'unconfirmed' => implode(', ', array_keys($result->get_unconfirmed_stores())),
        ];
        foreach (get_admins() as $admin) {
            self::send_to($admin, $data);
        }
    }

    /**
     * Send the notification to one administrator, in their language.
     *
     * @param \stdClass $admin Administrator user record.
     * @param \stdClass $data Values of the message: userid, notdeleted and unconfirmed (each may be empty).
     */
    private static function send_to(\stdClass $admin, \stdClass $data): void {
        $strings = get_string_manager();
        $values = clone $data;
        foreach (['notdeleted', 'unconfirmed'] as $list) {
            if ($values->$list === '') {
                $values->$list = $strings->get_string('none', 'moodle', null, $admin->lang);
            }
        }
        $message = new \core\message\message();
        $message->component = 'aiprovider_datacurso';
        $message->name = 'remoteprivacyfailed';
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $admin;
        $message->notification = 1;
        $message->subject = $strings->get_string('remoteprivacyfailed_subject', 'aiprovider_datacurso', null, $admin->lang);
        $message->fullmessage = $strings->get_string('remoteprivacyfailed_body', 'aiprovider_datacurso', $values, $admin->lang);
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
