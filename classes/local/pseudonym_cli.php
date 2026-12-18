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
 * Behaviour of cli/pseudonym.php, kept apart from the script so it can be tested.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class pseudonym_cli {
    /**
     * Work out the output and exit code of the script from its options.
     *
     * Never creates the pseudonym secret.
     *
     * @param array $options Options from cli_get_params(): userid (string) and help (bool).
     * @param string[] $unrecognized Unknown options from cli_get_params().
     * @return array{0: int, 1: string} Exit code (0 success, 1 error) and the text to print.
     */
    public static function run(array $options, array $unrecognized = []): array {
        if ($unrecognized) {
            return [1, get_string('cliunknowoption', 'admin', implode(PHP_EOL . '  ', $unrecognized))];
        }

        $help = get_string('cli_pseudonym_help', 'aiprovider_datacurso');
        if (!empty($options['help'])) {
            return [0, $help];
        }

        $raw = trim((string) ($options['userid'] ?? ''));
        $userid = (int) clean_param($raw, PARAM_INT);
        if ((string) $userid !== $raw || $userid <= 0) {
            return [1, $help];
        }

        $pseudonym = outbound_privacy::get_existing_pseudonym($userid);
        if ($pseudonym === null) {
            return [1, get_string('cli_pseudonym_nosecret', 'aiprovider_datacurso')];
        }
        return [0, $pseudonym];
    }
}
