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
 * Signature of the site configuration sent to the token manager.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\site_config_signer
 */
final class site_config_signer_test extends \basic_testcase {
    /** @var string Secret of the fixed vector. */
    private const SECRET = '00112233445566778899aabbccddeeff00112233445566778899aabbccddeeff';

    /** @var string Body of the fixed vector. */
    private const BODY = '{"site_id":"3f031e2f-a42d-4b37-9e80-5239629183f6","site_url":"https://moodle.example.com",'
        . '"request_limits":{"local_socialcert":{"enable":true,"limit":5,"window_seconds":3600,"single":true}}}';

    /**
     * The signature is the HMAC-SHA256 in hexadecimal of "timestamp, nonce, POST, /site-config, body", each followed
     * by a newline except the body.
     *
     * The expected value was computed outside PHP (Python hmac with the same bytes), so it does not
     * depend on this plugin's code.
     */
    public function test_signature_matches_the_fixed_vector(): void {
        $this->assertSame(
            '38ab0780526423ba00c6f3148df1e9626eda18c4b762375e9516f34e75effdad',
            site_config_signer::sign(self::SECRET, 1797300000, '0f1e2d3c4b5a69788796a5b4c3d2e1f0', self::BODY)
        );
    }

    /**
     * Any change of a signed part changes the signature.
     */
    public function test_every_signed_part_changes_the_signature(): void {
        $base = site_config_signer::sign(self::SECRET, 1765700000, 'nonce-0001', self::BODY);

        $this->assertNotSame($base, site_config_signer::sign(self::SECRET . 'x', 1765700000, 'nonce-0001', self::BODY));
        $this->assertNotSame($base, site_config_signer::sign(self::SECRET, 1765700001, 'nonce-0001', self::BODY));
        $this->assertNotSame($base, site_config_signer::sign(self::SECRET, 1765700000, 'nonce-0002', self::BODY));
        $this->assertNotSame($base, site_config_signer::sign(self::SECRET, 1765700000, 'nonce-0001', self::BODY . ' '));
    }

    /**
     * The newline separators are part of the message, so moving a character between parts changes it.
     */
    public function test_parts_cannot_be_shifted_across_the_separators(): void {
        $this->assertNotSame(
            site_config_signer::sign(self::SECRET, 1765700000, 'a', 'bc'),
            site_config_signer::sign(self::SECRET, 1765700000, 'ab', 'c')
        );
    }

    /**
     * A nonce is 32 hexadecimal characters and is never repeated.
     */
    public function test_nonce_is_random_hexadecimal(): void {
        $first = site_config_signer::new_nonce();
        $second = site_config_signer::new_nonce();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);
        $this->assertNotSame($first, $second);
    }
}
