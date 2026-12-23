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
 * The moment a user may use the AI again is told relative to now, in their language and time zone, never with the year.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\reset_time
 */
final class reset_time_test extends \advanced_testcase {
    /** @var string Time zone of the user in the tests, different from the one of the server. */
    private const ZONE = 'America/Bogota';

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setTimezone('UTC');
        foreach (['es' => 'es_ES.UTF-8', 'de' => 'de_DE.UTF-8', 'fr' => 'fr_FR.UTF-8'] as $lang => $locale) {
            $this->install_language_config($lang, $locale);
        }
    }

    /**
     * The test site has English only; the plugin ships its own strings, so the language only has to exist.
     *
     * @param string $lang Language code.
     * @param string $locale Locale of the language.
     */
    private function install_language_config(string $lang, string $locale): void {
        global $CFG;
        $langdir = $CFG->dataroot . '/lang/' . $lang;
        if (!is_dir($langdir)) {
            mkdir($langdir, $CFG->directorypermissions, true);
        }
        file_put_contents(
            $langdir . '/langconfig.php',
            "<?php\n\$string['thislanguage'] = '{$lang}';\n\$string['thislanguageint'] = '{$lang}';\n"
            . "\$string['locale'] = '{$locale}';\n"
        );
        get_string_manager()->reset_caches();
    }

    /**
     * Unix time of a wall clock moment in the time zone of the user.
     *
     * @param string $when Date and time, for example "2026-12-17 21:03".
     * @return int
     */
    private function moment(string $when): int {
        return (new \DateTimeImmutable($when, new \DateTimeZone(self::ZONE)))->getTimestamp();
    }

    /**
     * Cases of the reset time: now, the reset moment, the language and what is told.
     *
     * @return array
     */
    public static function reset_provider(): array {
        return [
            'es today' => ['2026-12-17 15:00', '2026-12-17 21:03', 'es', 'hoy a las 9:03 p. m.'],
            'es tomorrow' => ['2026-12-17 15:00', '2026-12-18 08:00', 'es', 'mañana a las 8:00 a. m.'],
            'es later' => ['2026-12-17 15:00', '2026-12-21 08:00', 'es', 'el lunes 21 de diciembre a las 8:00 a. m.'],
            'es one o clock' => ['2026-12-17 09:00', '2026-12-17 13:05', 'es', 'hoy a la 1:05 p. m.'],
            'de later on a 24 hour clock' => ['2026-12-17 15:00', '2026-12-21 08:00', 'de', 'am Montag, 21. Dezember um 08:00'],
            'de afternoon' => ['2026-12-17 15:00', '2026-12-17 21:03', 'de', 'heute um 21:03'],
            'fr tomorrow' => ['2026-12-17 15:00', '2026-12-18 13:00', 'fr', 'demain à 13:00'],
            'en today' => ['2026-12-17 15:00', '2026-12-17 21:03', 'en', 'today at 9:03 PM'],
            'en tomorrow' => ['2026-12-17 15:00', '2026-12-18 08:00', 'en', 'tomorrow at 8:00 AM'],
            'en later' => ['2026-12-17 15:00', '2026-12-21 08:00', 'en', 'on Monday 21 December at 8:00 AM'],
            'en in another year' => ['2026-12-30 15:00', '2027-01-04 08:00', 'en', 'on Monday 4 January at 8:00 AM'],
        ];
    }

    /**
     * The moment is told as today, tomorrow or a weekday and date, in the language of the user, without the year.
     *
     * @param string $now Now, in the time zone of the user.
     * @param string $reset Reset moment, in the time zone of the user.
     * @param string $lang Language.
     * @param string $expected What is told.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reset_provider')]
    public function test_the_reset_moment_is_told_relative_to_now(string $now, string $reset, string $lang, string $expected): void {
        $this->assertSame(
            $expected,
            reset_time::format($this->moment($reset), $lang, self::ZONE, $this->moment($now))
        );
    }

    /**
     * The day is the one of the user, not the one of the server: 23:30 in UTC is already tomorrow in Auckland.
     */
    public function test_today_is_the_day_of_the_time_zone_of_the_user(): void {
        $now = (new \DateTimeImmutable('2026-12-17 10:00', new \DateTimeZone('UTC')))->getTimestamp();
        $reset = (new \DateTimeImmutable('2026-12-17 20:30', new \DateTimeZone('UTC')))->getTimestamp();

        // In UTC both moments are on the 17th; in Auckland (UTC+13) the first is the 17th at 23:00 and the second the 18th at 09:30.
        $this->assertSame('tomorrow at 9:30 AM', reset_time::format($reset, 'en', 'Pacific/Auckland', $now));
        $this->assertSame('today at 8:30 PM', reset_time::format($reset, 'en', 'UTC', $now));
    }

    /**
     * Without a time zone, the one of the current user is used.
     */
    public function test_the_time_zone_of_the_current_user_is_the_default(): void {
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => self::ZONE]));

        $text = reset_time::format($this->moment('2026-12-17 21:03'), 'en', 99, $this->moment('2026-12-17 15:00'));

        $this->assertSame('today at 9:03 PM', $text);
    }

    /**
     * The language is the current one when none is given, and the text never has the year.
     */
    public function test_the_current_language_is_the_default_and_the_year_is_never_shown(): void {
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => self::ZONE, 'lang' => 'en']));

        $text = reset_time::format($this->moment('2026-12-28 08:00'), null, self::ZONE, $this->moment('2026-12-17 15:00'));

        $this->assertSame('on Monday 28 December at 8:00 AM', $text);
        $this->assertStringNotContainsString('2026', $text);
    }
}
