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
 * Turns a refusal of a Datacurso service into the exception the provider already raises for the same refusal.
 *
 * A service answers 429 with `{"detail": "request_limit_exceeded" | "request_in_progress", "reset_at": <epoch>}` when the
 * user reached the request limit that the token manager enforces, or already has a request running. The consumer
 * plugins handle {@see request_limit_exceeded} and {@see request_in_progress}, so they show their existing message.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class service_refusal {
    /** @var string Reason: the user reached the request limit. */
    public const REASON_LIMIT = 'request_limit_exceeded';

    /** @var string Reason: the user already has a request running. */
    public const REASON_IN_PROGRESS = 'request_in_progress';

    /** @var string Detail of a 429 when the license reached its maximum number of registered sites. */
    public const REASON_SITE_LIMIT = 'request_site_limit_reached';

    /** @var string Reason of a 503 of the plugins service: the request limit could not decide. */
    public const REASON_UNAVAILABLE = 'request_limit_unavailable';

    /** @var string Reason of a 503 of the course service: the request limit could not decide. */
    public const REASON_UNAVAILABLE_COURSE = 'Request limit unavailable';

    /** @var int Seconds to wait before trying again when the service gives no reset time. */
    public const RETRY_AFTER = 5;

    /** @var int Furthest ahead, in seconds, that a reset time of a service is believed. */
    public const MAX_RESET_AHEAD = DAYSECS;

    /**
     * A reset time of a service that can be trusted.
     *
     * The value comes from the network, so only a number between now and 24 hours ahead is kept; anything else
     * (a past time, a huge or non numeric value) is dropped.
     *
     * @param mixed $value The `reset_at` value of the answer, as decoded.
     * @return int Unix time, or 0 when the value is missing or out of range.
     */
    public static function bounded_reset_at(mixed $value): int {
        if (!is_int($value) && !is_float($value)) {
            return 0;
        }
        $now = time();
        if ($value <= $now || $value > $now + self::MAX_RESET_AHEAD) {
            return 0;
        }
        return (int) $value;
    }

    /** @var string Reason of a 403 of the credit limit. */
    public const REASON_CREDIT_LIMIT = 'rate_limit_exceeded';

    /** @var string Reason of a 401: the signature of the request was not accepted. */
    public const REASON_SIGNATURE = 'request_signature_invalid';

    /**
     * The strings of this plugin that a service may name in `message.string_id`, and the string that shows each.
     *
     * Only these are used: an id that is not here shows the text of the service instead, so a service can never make
     * the site print an arbitrary string of the plugin. The limit strings take the reset time, already formatted.
     */
    private const MESSAGE_STRINGS = [
        'request_site_limit_reached' => ['request_site_limit_reached', false],
        'request_limit_exceeded' => ['error_ratelimit_exceeded', true],
        'rate_limit_exceeded' => ['error_ratelimit_exceeded', true],
        'request_in_progress' => ['error_request_in_progress', false],
        'request_limit_unavailable' => ['request_limit_unavailable', false],
        'request_signature_invalid' => ['request_signature_invalid', false],
    ];

    /** @var int Longest fallback text of a service that is shown. */
    private const MAX_FALLBACK_LENGTH = 300;

    /**
     * The reset time of an answer: the one at the top of the body, else the one in the arguments of the message.
     *
     * The services send the arguments as text, so a numeric string is read as a number. The value is bounded.
     *
     * @param mixed $decoded Decoded body of the answer.
     * @return int Unix time, 0 when there is none that can be trusted.
     */
    private static function reset_at_of(mixed $decoded): int {
        if (!is_array($decoded)) {
            return 0;
        }
        $resetat = self::bounded_reset_at($decoded['reset_at'] ?? 0);
        if ($resetat > 0) {
            return $resetat;
        }
        $args = is_array($decoded['message'] ?? null) ? ($decoded['message']['string_args'] ?? null) : null;
        $fromargs = is_array($args) ? ($args['reset_at'] ?? null) : null;
        if (is_string($fromargs) && is_numeric($fromargs)) {
            $fromargs = (int) $fromargs;
        }
        return self::bounded_reset_at($fromargs);
    }

    /**
     * Exception for the body of a 429 answer.
     *
     * @param string $body Body of the answer; it is not trusted and may not be JSON.
     * @return \moodle_exception|null request_in_progress or request_limit_exceeded, null for any other 429 (such as the
     *         provider rate limit of Jedomi), which keeps the generic HTTP error.
     */
    public static function from_too_many_requests(string $body): ?\moodle_exception {
        $decoded = json_decode($body, true);
        $detail = is_array($decoded) ? ($decoded['detail'] ?? null) : null;
        $resetat = self::reset_at_of($decoded);

        if ($detail === self::REASON_IN_PROGRESS) {
            $resetat = self::reset_or_default($resetat);
            return new request_in_progress($resetat, self::get_message($body, $resetat));
        }
        if ($detail === self::REASON_SITE_LIMIT) {
            return new service_refusal_error(self::REASON_SITE_LIMIT, self::get_message($body, 0));
        }
        if ($detail === self::REASON_LIMIT) {
            $resetat = self::reset_or_default($resetat);
            return new request_limit_exceeded($resetat, 'error_ratelimit_exceeded', self::get_message($body, $resetat));
        }
        return null;
    }

    /**
     * Exception for the body of a 403 that says the credit limit of the user was exceeded.
     *
     * @param string $body Body of the answer; it is not trusted and may not be JSON.
     * @return \moodle_exception|null request_limit_exceeded with the reset time, a plain exception without it, or null
     *         when the body is not this refusal.
     */
    public static function from_credit_limit(string $body): ?\moodle_exception {
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || ($decoded['detail'] ?? null) !== self::REASON_CREDIT_LIMIT) {
            return null;
        }
        $resetat = self::reset_at_of($decoded);
        $message = self::get_message($body, $resetat);
        if ($resetat > 0) {
            return new request_limit_exceeded($resetat, 'error_ratelimit_exceeded', $message);
        }
        return new service_refusal_error('error_ratelimit_exceeded', $message, '');
    }

    /**
     * Exception for the body of a 401 that says the signature of the request was not accepted.
     *
     * @param string $body Body of the answer; it is not trusted and may not be JSON.
     * @return \moodle_exception|null The refusal, or null for any other 401, which keeps the generic HTTP error.
     */
    public static function from_unauthorized(string $body): ?\moodle_exception {
        $decoded = json_decode($body, true);
        if (!is_array($decoded) || ($decoded['detail'] ?? null) !== self::REASON_SIGNATURE) {
            return null;
        }
        return new service_refusal_error(self::REASON_SIGNATURE, self::get_message($body, 0));
    }

    /**
     * Exception for the body of a 503 that says the request limit could not decide.
     *
     * @param string $body Body of the answer; it is not trusted and may not be JSON.
     * @return request_limit_unavailable|null The refusal, or null for any other 503.
     */
    public static function from_unavailable(string $body): ?request_limit_unavailable {
        if (!self::is_limit_unavailable($body)) {
            return null;
        }
        return new request_limit_unavailable(self::get_message($body, 0));
    }

    /**
     * Whether the body of a 503 is the refusal of a service whose request limit could not decide.
     *
     * The plugins service answers `{"detail": "request_limit_unavailable"}` and the course service
     * `{"detail": "Request limit unavailable"}` when the token manager or its counter is down. Both refuse the
     * request before any work starts. Any other 503 (an upstream that failed after the model ran, a gateway) is not
     * this refusal: it carries another detail, or none, and the request may have run.
     *
     * @param string $body Body of the answer; it is not trusted and may not be JSON.
     * @return bool
     */
    public static function is_limit_unavailable(string $body): bool {
        $decoded = json_decode($body, true);
        $detail = is_array($decoded) ? ($decoded['detail'] ?? null) : null;
        return $detail === self::REASON_UNAVAILABLE || $detail === self::REASON_UNAVAILABLE_COURSE;
    }

    /**
     * The text a refusal shows, taken from the `message` of the answer of the service.
     *
     * The string of this plugin named by `message.string_id` is shown in the language of the user, with the reset time
     * in the time zone of the user. When the plugin has no such string, the text of the service (`message.string`) is
     * shown as plain text. The text of an answer is never trusted: no tag survives and its length is bounded.
     *
     * @param string $body Body of the answer; it is not trusted and may not be JSON.
     * @param int $resetat Reset time to show in a limit string, 0 when there is none.
     * @return string|null Text, null when the answer has no usable message, so the usual text applies.
     */
    public static function get_message(string $body, int $resetat): ?string {
        $decoded = json_decode($body, true);
        $message = is_array($decoded) ? ($decoded['message'] ?? null) : null;
        if (!is_array($message)) {
            return null;
        }

        $stringid = $message['string_id'] ?? null;
        if (is_string($stringid) && isset(self::MESSAGE_STRINGS[$stringid])) {
            [$key, $takesdate] = self::MESSAGE_STRINGS[$stringid];
            if ($takesdate && $resetat <= 0) {
                // A limit without a moment to try again cannot name one.
                $key = 'error_ratelimit_exceeded_later';
                $takesdate = false;
            }
            if (get_string_manager()->string_exists($key, 'aiprovider_datacurso')) {
                $a = $takesdate ? self::format_reset($resetat) : null;
                return get_string($key, 'aiprovider_datacurso', $a);
            }
        }

        $text = $message['string'] ?? null;
        if (!is_string($text)) {
            return null;
        }
        $text = str_replace(['<', '>'], '', strip_tags($text));
        $text = trim(\core_text::substr(clean_param($text, PARAM_TEXT), 0, self::MAX_FALLBACK_LENGTH));
        return $text === '' ? null : $text;
    }

    /**
     * A reset time as the user reads it, in the time zone of the user.
     *
     * @param int $resetat Unix time, 0 when there is none.
     * @return string
     */
    private static function format_reset(int $resetat): string {
        return reset_time::format($resetat);
    }

    /**
     * The moment to try again, or the usual wait of a running request when the service gave none.
     *
     * @param int $resetat Moment given by the service, 0 when none.
     * @return int
     */
    private static function reset_or_default(int $resetat): int {
        if ($resetat > 0) {
            return $resetat;
        }
        return time() + self::RETRY_AFTER;
    }
}
