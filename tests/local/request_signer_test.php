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

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

/**
 * Every request is signed with a short lived token (claims of the request limit contract, section 2.1).
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\request_signer
 */
final class request_signer_test extends \advanced_testcase {
    /** @var string Signing secret of the site used by the tests. */
    private const SECRET = 'a3f1c0de5b7a49e8b2d64f10c9e87a5d3b6c1f204e8d97ab5c3e1f0a2d4b6c8e';

    /** @var string License key used by the tests. */
    private const LICENSE = 'license-key-for-tests';

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config(site_config_secret::SECRET, self::SECRET, 'aiprovider_datacurso');
    }

    /**
     * Decode a token the way the verifier does: HS256 fixed, the key is the UTF-8 text of the secret.
     *
     * @param string $token Compact JWT.
     * @return array Claims.
     */
    private function decode(string $token): array {
        return (array) JWT::decode($token, new Key(self::SECRET, 'HS256'));
    }

    /**
     * The token carries exactly the claims of the contract.
     */
    public function test_the_token_carries_the_claims_of_the_contract(): void {
        $now = time();
        $body = '{"userid":"abc","q":"héllo"}';
        $ratelimit = [
            'X-RateLimit-Enable' => '1',
            'X-RateLimit-Limit' => '500',
            'X-RateLimit-WindowSeconds' => '3600',
            'X-RateLimit-MaxPerAction' => '20',
        ];

        $headers = request_signer::headers(
            self::LICENSE,
            'local_socialcert',
            'post',
            '/certificate/answer?x=1',
            $body,
            'abc',
            $ratelimit,
            $now
        );
        $claims = $this->decode($headers['X-Datacurso-Token']);

        $this->assertSame(
            ['iss', 'lh', 'sub', 'cmp', 'm', 'p', 'bh', 'rl', 'ver', 'svc', 'fu', 'iat', 'exp', 'jti'],
            array_keys($claims)
        );
        $this->assertSame(2, $claims['ver'], 'The version is the integer 2.');
        $this->assertSame('', $claims['svc'], 'Without the header the claim is empty.');
        $this->assertSame('', $claims['fu']);
        $this->assertSame(\aiprovider_datacurso\httpclient\datacurso_api_base::get_site_uuid(), $claims['iss']);
        $this->assertSame(hash('sha256', self::LICENSE), $claims['lh']);
        $this->assertSame('abc', $claims['sub']);
        $this->assertSame('local_socialcert', $claims['cmp']);
        $this->assertSame('POST', $claims['m']);
        $this->assertSame('/certificate/answer?x=1', $claims['p']);
        $this->assertSame(hash('sha256', $body), $claims['bh']);
        $this->assertSame(hash('sha256', '1|500|3600|20'), $claims['rl']);
        $this->assertSame($now, $claims['iat']);
        $this->assertSame($now + 60, $claims['exp']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $claims['jti']);
        $this->assertSame($claims['jti'], $headers['X-Request-Id']);
    }

    /**
     * The header of the token fixes HS256, and the token does not verify with another key.
     */
    public function test_the_algorithm_is_fixed_to_hs256(): void {
        $headers = request_signer::headers(self::LICENSE, 'aiprovider_datacurso', 'GET', '/x', '', '', []);
        [$encodedheader] = explode('.', $headers['X-Datacurso-Token']);
        $header = json_decode(JWT::urlsafeB64Decode($encodedheader), true);

        $this->assertSame(['typ' => 'JWT', 'alg' => 'HS256'], $header);
        $this->expectException(\Firebase\JWT\SignatureInvalidException::class);
        JWT::decode($headers['X-Datacurso-Token'], new Key(str_repeat('0', 64), 'HS256'));
    }

    /**
     * Without limit headers, without a body and without a user the claims are the empty values of the contract.
     */
    public function test_empty_values(): void {
        $headers = request_signer::headers(self::LICENSE, 'aiprovider_datacurso', 'GET', '/chat/history', '', '', []);
        $claims = $this->decode($headers['X-Datacurso-Token']);

        $this->assertSame('', $claims['rl']);
        $this->assertSame('', $claims['sub']);
        $this->assertSame(hash('sha256', ''), $claims['bh']);
        $this->assertEqualsWithDelta(time(), $claims['iat'], 5, 'The current time is used by default.');
    }

    /**
     * A limit header that is not sent counts as empty in the hash, in the order of the contract.
     */
    public function test_a_missing_limit_header_is_empty_in_the_hash(): void {
        $headers = request_signer::headers(
            self::LICENSE,
            'aiprovider_datacurso',
            'POST',
            '/x',
            '{}',
            '',
            ['X-RateLimit-Enable' => '1', 'X-RateLimit-Limit' => '7']
        );

        $this->assertSame(hash('sha256', '1|7||'), $this->decode($headers['X-Datacurso-Token'])['rl']);
    }

    /**
     * Each request has its own identifier.
     */
    public function test_each_token_has_its_own_jti(): void {
        $first = request_signer::headers(self::LICENSE, 'aiprovider_datacurso', 'GET', '/x', '', '', []);
        $second = request_signer::headers(self::LICENSE, 'aiprovider_datacurso', 'GET', '/x', '', '', []);

        $this->assertNotSame($first['X-Request-Id'], $second['X-Request-Id']);
    }

    /**
     * A site without a secret sends no token, but still identifies the request.
     */
    public function test_a_site_without_a_secret_sends_only_the_request_id(): void {
        unset_config(site_config_secret::SECRET, 'aiprovider_datacurso');

        $headers = request_signer::headers(self::LICENSE, 'aiprovider_datacurso', 'GET', '/x', '', '', []);

        $this->assertSame(['X-Request-Id'], array_keys($headers));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $headers['X-Request-Id']);
    }

    /**
     * The secret never appears in what is sent.
     */
    public function test_the_secret_is_never_sent(): void {
        $headers = request_signer::headers(self::LICENSE, 'aiprovider_datacurso', 'GET', '/x', '', '', []);

        $this->assertStringNotContainsString(self::SECRET, implode('|', $headers));
        $this->assertStringNotContainsString(self::SECRET, base64_decode(explode('.', $headers['X-Datacurso-Token'])[1]));
    }

    /**
     * Plugins with their own HTTP client get the header lines of a signed request: token over the exact bytes, path with
     * its prefix and query, the component, the request id and the identity headers of that same component.
     */
    public function test_header_lines_sign_a_request_of_a_plugin_with_its_own_client(): void {
        $body = '{"userid":"abc","q":"héllo"}';
        $lines = request_signer::header_lines(
            self::LICENSE,
            'local_dttutor',
            'POST',
            'https://ai.example.test/api/v1/provider/chat/completions?x=1',
            $body,
            'abc',
            ['X-RateLimit-Enable: 1', 'X-RateLimit-Limit: 500', 'X-RateLimit-WindowSeconds: 3600', 'X-RateLimit-MaxPerAction: 20']
        );

        $byname = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $byname[$name] = $value;
        }
        $claims = $this->decode($byname['X-Datacurso-Token']);
        $this->assertSame('local_dttutor', $claims['cmp']);
        $this->assertSame('local_dttutor', $byname['X-Plugin-Name']);
        $this->assertSame('/api/v1/provider/chat/completions?x=1', $claims['p']);
        $this->assertSame('POST', $claims['m']);
        $this->assertSame('abc', $claims['sub']);
        $this->assertSame(hash('sha256', $body), $claims['bh']);
        $this->assertSame(hash('sha256', '1|500|3600|20'), $claims['rl']);
        $this->assertSame($claims['jti'], $byname['X-Request-Id']);
    }

    /**
     * The activity progress stream, read by a plugin with its own HTTP client, can be signed as a GET without a body.
     */
    public function test_header_lines_sign_the_get_of_the_activity_stream(): void {
        $lines = request_signer::header_lines(
            self::LICENSE,
            'local_coursedynamicrules',
            'GET',
            'https://ai.example.test/api/v1/activity/stream/thread-1',
            '',
            '',
            []
        );

        $token = preg_grep('/^X-Datacurso-Token: /', $lines);
        $claims = $this->decode(substr(reset($token), strlen('X-Datacurso-Token: ')));
        $this->assertSame('GET', $claims['m']);
        $this->assertSame('/api/v1/activity/stream/thread-1', $claims['p']);
        $this->assertSame('local_coursedynamicrules', $claims['cmp']);
        $this->assertSame(hash('sha256', ''), $claims['bh']);
    }

    /**
     * Without a signing secret the request id is still sent, and there is no token.
     */
    public function test_header_lines_without_secret_still_carry_the_request_id(): void {
        unset_config(site_config_secret::SECRET, 'aiprovider_datacurso');

        $lines = request_signer::header_lines(self::LICENSE, 'local_dttutor', 'POST', 'https://a.test/x', '{}', '', []);

        $text = implode("\n", $lines);
        $this->assertStringContainsString('X-Request-Id: ', $text);
        $this->assertStringNotContainsString('X-Datacurso-Token', $text);
    }

    /**
     * The claims svc and fu carry the values the caller sends in X-Service-Id and X-Follow-Up-Of.
     */
    public function test_the_service_and_follow_up_headers_are_signed(): void {
        $headers = request_signer::headers(
            self::LICENSE,
            'local_jedomi',
            'POST',
            '/x',
            '{}',
            '',
            [],
            null,
            'local_jedomi',
            'abc-123'
        );
        $claims = $this->decode($headers['X-Datacurso-Token']);

        $this->assertSame('local_jedomi', $claims['svc']);
        $this->assertSame('abc-123', $claims['fu']);
    }

    /**
     * The claims of header lines, the headers the plugin sends with them included.
     *
     * @param string[] $lines Header lines.
     * @return array{0: array, 1: array} Claims and header values by name.
     */
    private function claims_of_lines(array $lines): array {
        $byname = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $byname[$name] = $value;
        }
        return [$this->decode($byname['X-Datacurso-Token']), $byname];
    }

    /**
     * The AI tutor adds `X-Service-Id: local_dttutor` to its own request, so that is what its header lines sign.
     */
    public function test_header_lines_of_the_tutor_sign_the_service_it_declares(): void {
        [$claims, $byname] = $this->claims_of_lines(
            request_signer::header_lines(self::LICENSE, 'local_dttutor', 'POST', 'https://a.test/x', '{}', '', [])
        );

        $this->assertSame(2, $claims['ver']);
        $this->assertSame('local_dttutor', $claims['svc']);
        $this->assertSame('', $claims['fu']);
        $this->assertArrayNotHasKey('X-Service-Id', $byname, 'The tutor sends it: it must not travel twice.');
    }

    /**
     * A plugin that declares no service signs an empty one, and one that names its values gets them as headers too.
     */
    public function test_header_lines_send_the_service_and_follow_up_they_are_given(): void {
        [$claims, $byname] = $this->claims_of_lines(
            request_signer::header_lines(self::LICENSE, 'local_coursedynamicrules', 'GET', 'https://a.test/x', '', '', [])
        );
        $this->assertSame('', $claims['svc']);
        $this->assertArrayNotHasKey('X-Service-Id', $byname);

        [$claims, $byname] = $this->claims_of_lines(request_signer::header_lines(
            self::LICENSE,
            'local_jedomi',
            'POST',
            'https://a.test/x',
            '{}',
            '',
            [],
            'local_jedomi',
            'abc-123'
        ));
        $this->assertSame('local_jedomi', $claims['svc']);
        $this->assertSame('abc-123', $claims['fu']);
        $this->assertSame('local_jedomi', $byname['X-Service-Id']);
        $this->assertSame('abc-123', $byname['X-Follow-Up-Of']);
    }

    /**
     * A value that could break out of its header line is neither sent nor signed.
     */
    public function test_header_lines_drop_a_value_that_is_not_an_identifier(): void {
        [$claims, $byname] = $this->claims_of_lines(request_signer::header_lines(
            self::LICENSE,
            'local_jedomi',
            'POST',
            'https://a.test/x',
            '{}',
            '',
            [],
            "local_jedomi\r\nX-Injected: 1",
            str_repeat('a', 65)
        ));

        $this->assertSame('', $claims['svc']);
        $this->assertSame('', $claims['fu']);
        $this->assertArrayNotHasKey('X-Service-Id', $byname);
        $this->assertArrayNotHasKey('X-Follow-Up-Of', $byname);
    }
}
