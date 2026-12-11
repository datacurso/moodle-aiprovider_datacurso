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
 * Print the pseudonym the Datacurso services know a user by.
 *
 * Works from the user id alone, so it also serves deleted users. The value is the one to quote to
 * Datacurso support for the erasure or export of the token manager and shop data.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(
    ['userid' => '', 'help' => false],
    ['u' => 'userid', 'h' => 'help']
);

[$exitcode, $output] = \aiprovider_datacurso\local\pseudonym_cli::run($options, $unrecognized);
if ($exitcode !== 0) {
    cli_error($output, $exitcode);
}
echo $output . PHP_EOL;
exit(0);
