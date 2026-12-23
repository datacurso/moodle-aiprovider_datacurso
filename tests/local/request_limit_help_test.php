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
 * The help of the request limit says what the services really do with the switches.
 *
 * The services never switch a limit off because a site registered it as disabled: their default applies, one request at
 * a time included. Only Datacurso support loosens it.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class request_limit_help_test extends \basic_testcase {
    /**
     * Languages that ship the help, with the words that state each fact.
     *
     * @return array
     */
    public static function language_provider(): array {
        return [
            'english' => ['en', 'does not remove the limit', 'any limit', 'while Enable request limit is ticked'],
            'spanish' => ['es', 'no quita el límite', 'ningún límite', 'mientras Activar límite de solicitudes esté marcado'],
        ];
    }

    /**
     * Unticking the limit is not presented as a way to have no limit, and one at a time names its condition.
     *
     * @param string $lang Language of the pack.
     * @param string $stated What the help of the limit says about unticking it.
     * @param string $false What it must not say.
     * @param string $condition What the help of one request at a time says it depends on.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('language_provider')]
    public function test_the_help_does_not_promise_to_remove_the_limit(
        string $lang,
        string $stated,
        string $false,
        string $condition
    ): void {
        $string = [];
        require(__DIR__ . "/../../lang/{$lang}/aiprovider_datacurso.php");

        $this->assertStringContainsString($stated, $string['requestlimit_enable_help']);
        $this->assertStringNotContainsString($false, $string['requestlimit_enable_help']);
        $this->assertStringContainsString(
            str_replace('Activar límite de solicitudes', $string['requestlimit_enable'], $condition),
            $string['requestlimit_single_help']
        );
    }
}
