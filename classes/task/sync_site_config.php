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

use aiprovider_datacurso\local\service\site_config_service;

/**
 * Sends the limits of the site to the Datacurso services once a day.
 *
 * Saving the settings already sends them; this task covers a failed attempt and a change made by command line.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_site_config extends \core\task\scheduled_task {
    #[\Override]
    public function get_name(): string {
        return get_string('task_sync_site_config', 'aiprovider_datacurso');
    }

    #[\Override]
    public function execute(): void {
        $code = \core\di::get(site_config_service::class)->sync();
        if ($code === null) {
            mtrace('Site configuration registered.');
            return;
        }
        mtrace('Site configuration not registered: ' . $code);
    }
}
