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
 * The one rule that says which routes are privacy routes.
 *
 * A privacy route is never counted by the request limit, takes no in-flight turn, carries no credit limit headers
 * and uses the short privacy timeouts. Every place that needs to know asks this class, so there is no second list
 * to keep aligned. The service has to apply the same rule on its own router, by route, and never trust a field of
 * the request that declares "this is privacy".
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class privacy_routes {
    /** @var string Route that purges the chat sessions of a user, which is not under a privacy segment. */
    public const CHAT_PURGE = '/chat/sessions/purge';

    /** @var string Route that exports the chat sessions of a user, which is not under a privacy segment either. */
    public const CHAT_EXPORT = '/chat/sessions/export';

    /** @var string First or second segment of every other privacy route: `/privacy/...`, `/<service>/privacy/...`. */
    private const PATTERN = '#^/(?:[^/]+/)?privacy(?:/|$)#';

    /**
     * Whether a path is a privacy route.
     *
     * The query string and the fragment are ignored, and one slash before and one after the path are allowed. A path
     * with an empty segment (`//`), a dot segment (`.` or `..`), an encoded character (`%`), a backslash or a control
     * character is never a privacy route: the URL that is really requested could be a different one, so the route is
     * counted like any other.
     *
     * @param string $path Endpoint path, relative to the base URL of the client.
     * @return bool
     */
    public static function is_privacy_path(string $path): bool {
        $clean = (string) strtok($path, '?#');
        if (preg_match('#[%\\\\\x00-\x1f\x7f]#', $clean) === 1) {
            return false;
        }
        $clean = preg_replace('#^/#', '', $clean);
        $clean = preg_replace('#/$#', '', $clean);
        if ($clean === '' || self::has_unsafe_segment($clean)) {
            return false;
        }
        $clean = '/' . $clean;
        if ($clean === self::CHAT_PURGE || $clean === self::CHAT_EXPORT) {
            return true;
        }
        return preg_match(self::PATTERN, $clean) === 1;
    }

    /**
     * Whether a path has a dot segment (`.` or `..`), which could make the request reach another route.
     *
     * @param string $path Endpoint path; its query string and fragment are ignored.
     * @return bool
     */
    public static function has_dot_segment(string $path): bool {
        $segments = explode('/', (string) strtok($path, '?#'));
        return in_array('.', $segments, true) || in_array('..', $segments, true);
    }

    /**
     * Whether a path has an empty segment or a dot segment.
     *
     * @param string $path Path without its first and last slash.
     * @return bool
     */
    private static function has_unsafe_segment(string $path): bool {
        return in_array('', explode('/', $path), true)
            || in_array('.', explode('/', $path), true)
            || in_array('..', explode('/', $path), true);
    }
}
