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

namespace aiprovider_datacurso\httpclient;

use aiprovider_datacurso\local\site_config_signer;

/**
 * Client that registers the configuration of the site with the token manager (POST /site-config).
 *
 * It sends through the transport of {@see datacurso_api_base} (secure transport policy, timeouts, audit log), with two
 * differences: the body is exactly the one of the contract, without the identity fields the other clients add, and
 * each request carries `X-Config-Timestamp`, `X-Config-Nonce` and `X-Config-Signature`, the HMAC of the exact body
 * with the signing secret of the site (see {@see site_config_signer}).
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class site_config_client extends datacurso_api_base {
    /** @var string Route of the registration. */
    public const PATH = '/site-config';

    /**
     * @var \Closure Signs a request with the signing secret of the site.
     *
     * The secret lives only inside this closure, so no dump of the client (print_r, var_export, var_dump) shows it, and
     * it is never logged or sent in a header.
     */
    private \Closure $signer;

    /**
     * Constructor.
     *
     * @param string $baseurl URL of the token manager.
     * @param string $licensekey License key of the site.
     * @param string $signingsecret Signing secret of the site.
     */
    public function __construct(string $baseurl, string $licensekey, string $signingsecret) {
        parent::__construct($baseurl, $licensekey);
        $this->signer = static fn(int $timestamp, string $nonce, string $body): string =>
            site_config_signer::sign($signingsecret, $timestamp, $nonce, $body);
    }

    /**
     * Register the configuration of the site.
     *
     * @param array $body Body of the contract.
     * @return array|null Answer of the token manager.
     * @throws \moodle_exception When the request is refused or fails.
     */
    public function register(array $body): ?array {
        return $this->request('POST', self::PATH, $body);
    }

    /**
     * Keep the secret out of every dump of the client.
     *
     * @return array
     */
    public function __debugInfo(): array {
        return ['baseurl' => $this->baseurl];
    }

    #[\Override]
    protected function adds_identity_fields(string $path): bool {
        return false;
    }

    #[\Override]
    protected function get_body_headers(string $path, string $body): array {
        $timestamp = time();
        $nonce = site_config_signer::new_nonce();
        return [
            'X-Config-Timestamp: ' . $timestamp,
            'X-Config-Nonce: ' . $nonce,
            'X-Config-Signature: ' . ($this->signer)($timestamp, $nonce, $body),
        ];
    }
}
