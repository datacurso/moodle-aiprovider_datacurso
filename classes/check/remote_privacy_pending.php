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

namespace aiprovider_datacurso\check;

use aiprovider_datacurso\task\erase_remote_privacy_task;
use core\check\check;
use core\check\result;

/**
 * Status check that counts the remote erasures still waiting to reach the Datacurso services.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remote_privacy_pending extends check {
    #[\Override]
    public function get_name(): string {
        return get_string('check_remote_privacy_pending', 'aiprovider_datacurso');
    }

    #[\Override]
    public function get_result(): result {
        $pending = count(\core\task\manager::get_adhoc_tasks(erase_remote_privacy_task::class));
        if ($pending === 0) {
            return new result(result::OK, get_string('check_remote_privacy_pending_ok', 'aiprovider_datacurso'));
        }
        return new result(
            result::WARNING,
            get_string('check_remote_privacy_pending_warning', 'aiprovider_datacurso', $pending)
        );
    }
}
