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
 * Tells the moment a user may use the AI again, relative to now.
 *
 * It is the one place that words that moment: "today at 9:03 PM", "tomorrow at 8:00 AM" or "on Monday 21 December
 * at 8:00 AM" (and their Spanish forms). It is given in the time zone and language of the user and never shows the
 * year. The plugins that build a limit text of their own call it instead of formatting the date themselves.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class reset_time {
    /**
     * The moment to try again, as the user reads it.
     *
     * @param int $resetat Unix time of the moment.
     * @param string|null $lang Language of the text, the current one when null.
     * @param int|float|string $timezone Time zone, the one of the current user (99) by default.
     * @param int|null $now Unix time of now, the current time when null.
     * @return string
     */
    public static function format(int $resetat, ?string $lang = null, int|float|string $timezone = 99, ?int $now = null): string {
        $forced = null;
        if ($lang !== null && $lang !== '') {
            $forced = force_current_language($lang);
        }
        try {
            return self::tell($resetat, $timezone, $now ?? time());
        } finally {
            if ($forced !== null) {
                force_current_language($forced);
            }
        }
    }

    /**
     * Words the moment in the language that is current.
     *
     * @param int $resetat Unix time of the moment.
     * @param int|float|string $timezone Time zone.
     * @param int $now Unix time of now.
     * @return string
     */
    private static function tell(int $resetat, int|float|string $timezone, int $now): string {
        // Moodle writes the half of the day of a 12 hour clock as AM or PM in every language, so the plugin words it.
        $half = (int) userdate($resetat, '%H', $timezone, false) < 12 ? 'resettime_am' : 'resettime_pm';
        $time = trim(userdate($resetat, get_string('resettime_timeformat', 'aiprovider_datacurso'), $timezone)
            . ' ' . get_string($half, 'aiprovider_datacurso'));
        // A clock of one o'clock takes the singular in Spanish ("a la 1:05"), so it has its own string.
        $suffix = (int) userdate($resetat, '%I', $timezone) === 1 ? '_one' : '';

        $days = self::days_between($now, $resetat, $timezone);
        if ($days <= 0) {
            return get_string('resettime_today' . $suffix, 'aiprovider_datacurso', $time);
        }
        if ($days === 1) {
            return get_string('resettime_tomorrow' . $suffix, 'aiprovider_datacurso', $time);
        }
        $date = userdate($resetat, get_string('resettime_dateformat', 'aiprovider_datacurso'), $timezone);
        return get_string('resettime_later' . $suffix, 'aiprovider_datacurso', ['date' => $date, 'time' => $time]);
    }

    /**
     * Calendar days from one moment to another, in a time zone.
     *
     * @param int $from Unix time.
     * @param int $to Unix time.
     * @param int|float|string $timezone Time zone.
     * @return int
     */
    private static function days_between(int $from, int $to, int|float|string $timezone): int {
        $a = usergetdate($from, $timezone);
        $b = usergetdate($to, $timezone);
        $first = gmmktime(12, 0, 0, $a['mon'], $a['mday'], $a['year']);
        $second = gmmktime(12, 0, 0, $b['mon'], $b['mday'], $b['year']);
        return (int) round(($second - $first) / DAYSECS);
    }
}
