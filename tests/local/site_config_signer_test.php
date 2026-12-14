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
    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    /** @var string Body of the fixed vector. */
    private const BODY = '{"site_id":"abc","credit_limit":{"enable":false}}';

    /**
     * The signature is the HMAC-SHA256 in hexadecimal of "timestamp, newline, nonce, newline, body".
     *
     * The expected value was computed outside PHP (Python hmac with the same bytes), so it does not
     * depend on this plugin's code.
     */
    public function test_signature_matches_the_fixed_vector(): void {
        $this->assertSame(
            'e6deccd024911e65c8db7431f351a76f2de59f61540deab657f00d31ff6c138b',
            site_config_signer::sign(self::SECRET, 1765700000, 'nonce-0001', self::BODY)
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
