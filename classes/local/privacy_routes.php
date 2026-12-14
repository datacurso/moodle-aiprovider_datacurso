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

    /** @var string First or second segment of every other privacy route: `/privacy/...`, `/<service>/privacy/...`. */
    private const PATTERN = '#^/(?:[^/]+/)?privacy(?:/|$)#';

    /**
     * Whether a path is a privacy route.
     *
     * The query string and the fragment are ignored and the slashes around the path are normalised.
     *
     * @param string $path Endpoint path, relative to the base URL of the client.
     * @return bool
     */
    public static function is_privacy_path(string $path): bool {
        $clean = trim((string) strtok($path, '?#'), '/');
        if ($clean === '') {
            return false;
        }
        $clean = '/' . $clean;
        if ($clean === self::CHAT_PURGE) {
            return true;
        }
        return preg_match(self::PATTERN, $clean) === 1;
    }
}
