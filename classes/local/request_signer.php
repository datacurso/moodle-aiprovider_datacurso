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

use aiprovider_datacurso\httpclient\datacurso_api_base;
use Firebase\JWT\JWT;

/**
 * Signs every request to the Datacurso services with a short lived token.
 *
 * The token is a JWT (HS256, always) in the header `X-Datacurso-Token`. Its key is the signing secret of the site (see
 * {@see site_config_secret}), taken as the UTF-8 text it is stored in. It binds the request to the site, the license,
 * the user, the plugin, the method, the path, the exact bytes of the body and the credit limit headers, and it lives 60
 * seconds. The services forward it to the token manager, which verifies it with the same secret; the secret itself
 * never leaves the site and is never put in a claim, a header or a message.
 *
 * Every request also carries `X-Request-Id`: the `jti` of the token, so a retry of the same request is not counted
 * twice, or a random identifier when the site has no secret yet and so sends no token.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class request_signer {
    /** @var string Header with the token. */
    public const HEADER_TOKEN = 'X-Datacurso-Token';

    /** @var string Header with the identifier of the request. */
    public const HEADER_REQUEST_ID = 'X-Request-Id';

    /** @var string Algorithm of the token; the verifier never reads it from the token. */
    private const ALGORITHM = 'HS256';

    /** @var int Seconds a token is valid. */
    public const LIFETIME = 60;

    /**
     * Headers that identify and sign a request.
     *
     * @param string $licensekey License key of the site.
     * @param string $component Plugin that makes the request (`local_socialcert`), or `aiprovider_datacurso`.
     * @param string $method HTTP method.
     * @param string $path Path of the URL called, with the query string when there is one.
     * @param string $body Exact bytes of the body that is sent, empty when there is none.
     * @param string $sub User as it travels in the body (the pseudonym), empty when there is none.
     * @param array<string, string> $ratelimit Credit limit headers actually sent (`X-RateLimit-*`), name => value.
     * @param int|null $now Current time, for tests.
     * @return array<string, string> Header name => value: `X-Request-Id` always, `X-Datacurso-Token` when the site
     *         has a signing secret.
     */
    public static function headers(
        string $licensekey,
        string $component,
        string $method,
        string $path,
        string $body,
        string $sub,
        array $ratelimit,
        ?int $now = null
    ): array {
        $secret = self::get_secret();
        if ($secret === null) {
            return [self::HEADER_REQUEST_ID => self::new_request_id()];
        }

        $now ??= time();
        $jti = self::new_request_id();
        $claims = [
            'iss' => datacurso_api_base::get_site_uuid(),
            'lh' => hash('sha256', $licensekey),
            'sub' => $sub,
            'cmp' => $component,
            'm' => strtoupper($method),
            'p' => $path,
            'bh' => hash('sha256', $body),
            'rl' => self::limit_hash($ratelimit),
            'iat' => $now,
            'exp' => $now + self::LIFETIME,
            'jti' => $jti,
        ];

        return [
            self::HEADER_TOKEN => JWT::encode($claims, $secret, self::ALGORITHM),
            self::HEADER_REQUEST_ID => $jti,
        ];
    }

    /**
     * Header lines of a signed request, for the plugins that send it with their own HTTP client.
     *
     * It is the same signature as the one of the provider client: the token covers the exact bytes of the body, the path
     * of the URL (with its prefix and query) and the component; `X-Request-Id` is always present; the identity headers
     * (`X-Plugin-Name`, version and build) are those of that same component, so they agree with the token.
     *
     * @param string $licensekey License key of the site.
     * @param string $component Plugin that makes the request (`local_dttutor`).
     * @param string $method HTTP method.
     * @param string $url Full URL that is called.
     * @param string $body Exact bytes of the body that is sent, empty when there is none.
     * @param string $sub User as it travels in the body (the pseudonym), empty when there is none.
     * @param string[] $ratelimitlines The `X-RateLimit-*` header lines that are sent with the request, if any.
     * @return string[] Header lines (`Name: value`) to add to the request.
     */
    public static function header_lines(
        string $licensekey,
        string $component,
        string $method,
        string $url,
        string $body,
        string $sub,
        array $ratelimitlines
    ): array {
        $ratelimit = [];
        foreach ($ratelimitlines as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $ratelimit[trim($name)] = trim($value);
            }
        }
        $query = parse_url($url, PHP_URL_QUERY);
        $path = (string) parse_url($url, PHP_URL_PATH) . ($query ? '?' . $query : '');
        $signed = self::headers($licensekey, $component, $method, $path, $body, $sub, $ratelimit);

        $lines = [];
        foreach ($signed as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        return array_merge($lines, (new \aiprovider_datacurso\httpclient\plugin_identity($component))->get_headers());
    }

    /**
     * Hash of the credit limit headers, in the order and form of the contract.
     *
     * @param array<string, string> $ratelimit Credit limit headers actually sent, name => value.
     * @return string SHA-256 in hexadecimal of `enable|limit|window|maxperaction`, or an empty string when none is sent.
     */
    private static function limit_hash(array $ratelimit): string {
        $names = ['X-RateLimit-Enable', 'X-RateLimit-Limit', 'X-RateLimit-WindowSeconds', 'X-RateLimit-MaxPerAction'];
        $values = [];
        foreach ($names as $name) {
            $values[] = (string) ($ratelimit[$name] ?? '');
        }
        if (implode('', $values) === '') {
            return '';
        }
        return hash('sha256', implode('|', $values));
    }

    /**
     * The signing secret of the site, or null when the site has none yet (it is created by its first registration).
     *
     * @return string|null
     */
    private static function get_secret(): ?string {
        if (!site_config_secret::exists()) {
            return null;
        }
        return (string) get_config('aiprovider_datacurso', site_config_secret::SECRET);
    }

    /**
     * A new identifier: 16 random bytes as 32 hexadecimal characters.
     *
     * @return string
     */
    private static function new_request_id(): string {
        return bin2hex(random_bytes(16));
    }
}
