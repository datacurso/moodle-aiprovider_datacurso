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
 * Signs the site configuration sent to the token manager.
 *
 * The signature is the HMAC-SHA256, in lowercase hexadecimal, of the timestamp, the nonce, the method, the path and the
 * exact body, joined by a newline each, so a signature is only valid for POST /site-config. The key is the UTF-8
 * bytes of the signing secret of the site (see {@see site_config_secret}).
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class site_config_signer {
    /** @var string Method bound to the signature. */
    private const METHOD = 'POST';

    /** @var string Path bound to the signature. */
    private const PATH = '/site-config';

    /**
     * Signature of a request.
     *
     * @param string $secret Signing secret of the site.
     * @param int $timestamp Unix time of the request.
     * @param string $nonce Value that is never sent twice.
     * @param string $body Exact bytes of the body of the request.
     * @return string 64 lowercase hexadecimal characters.
     */
    public static function sign(string $secret, int $timestamp, string $nonce, string $body): string {
        $message = $timestamp . "\n" . $nonce . "\n" . self::METHOD . "\n" . self::PATH . "\n" . $body;

        return hash_hmac('sha256', $message, $secret);
    }

    /**
     * A new nonce: 16 random bytes as 32 hexadecimal characters.
     *
     * @return string
     */
    public static function new_nonce(): string {
        return bin2hex(random_bytes(16));
    }
}
