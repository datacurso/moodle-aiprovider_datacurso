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
 * Tests for the behaviour of cli/pseudonym.php (AIP-PRIV-001-R1).
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\pseudonym_cli
 */
final class pseudonym_cli_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * A valid user id prints the 32 hexadecimal pseudonym, also for a deleted user, and exits 0.
     */
    public function test_valid_userid_prints_the_pseudonym(): void {
        outbound_privacy::get_pseudonym_secret();
        $user = $this->getDataGenerator()->create_user();
        $expected = outbound_privacy::pseudonymise_userid($user->id);

        [$code, $output] = pseudonym_cli::run(['userid' => (string) $user->id, 'help' => false]);
        $this->assertSame(0, $code);
        $this->assertSame($expected, $output);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $output);

        delete_user($user);
        $this->assertSame([0, $expected], pseudonym_cli::run(['userid' => ' ' . $user->id . ' ', 'help' => false]));
    }

    /**
     * Provide user ids that are not valid.
     *
     * @return array
     */
    public static function invalid_userid_provider(): array {
        return [
            'missing' => [''],
            'not numeric' => ['abc'],
            'numeric prefix' => ['12abc'],
            'decimal' => ['1.5'],
            'zero' => ['0'],
            'negative' => ['-3'],
        ];
    }

    /**
     * A missing or invalid user id prints the help and exits 1.
     *
     * @param string $userid Value of --userid.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_userid_provider')]
    public function test_invalid_userid_prints_the_help_and_fails(string $userid): void {
        outbound_privacy::get_pseudonym_secret();

        $this->assertSame(
            [1, get_string('cli_pseudonym_help', 'aiprovider_datacurso')],
            pseudonym_cli::run(['userid' => $userid, 'help' => false])
        );
    }

    /**
     * Without a pseudonym secret the script says so, exits 1 and does not create the secret.
     */
    public function test_without_a_secret_it_fails_and_creates_no_secret(): void {
        unset_config('pseudonym_secret', 'aiprovider_datacurso');
        $user = $this->getDataGenerator()->create_user();

        $this->assertSame(
            [1, get_string('cli_pseudonym_nosecret', 'aiprovider_datacurso')],
            pseudonym_cli::run(['userid' => (string) $user->id, 'help' => false])
        );
        $this->assertEmpty(get_config('aiprovider_datacurso', 'pseudonym_secret'));
    }

    /**
     * --help prints the help and exits 0, whatever the other options.
     */
    public function test_help_prints_the_help(): void {
        $this->assertSame(
            [0, get_string('cli_pseudonym_help', 'aiprovider_datacurso')],
            pseudonym_cli::run(['userid' => 'abc', 'help' => true])
        );
    }

    /**
     * An unknown option is reported and exits 1.
     */
    public function test_unknown_option_fails(): void {
        [$code, $output] = pseudonym_cli::run(['userid' => '', 'help' => false], ['--foo']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--foo', $output);
    }
}
