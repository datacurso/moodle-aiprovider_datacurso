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

namespace aiprovider_datacurso\local\service;

use aiprovider_datacurso\httpclient\ai_services_api;
use aiprovider_datacurso\httpclient\site_config_client;
use aiprovider_datacurso\local\license_region;
use aiprovider_datacurso\local\request_audit;
use aiprovider_datacurso\local\site_config_body;
use aiprovider_datacurso\local\site_config_secret;
use aiprovider_datacurso\local\site_licence;
use aiprovider_datacurso\local\transport_policy;

/**
 * Registers the configuration of the site with the token manager, signed with the signing secret of the site.
 *
 * The token manager enforces the request limits, so the limits the administrator chose have to reach it in a way it can
 * verify. The first registration of a license also delivers the signing secret (in the body, never in a header);
 * later ones are only signed with it. A failure never throws: it is returned as an error code (the same codes the
 * request audit log uses), kept in `siteconfig_lasterror`, and the caller carries on.
 *
 * It is resolved with \core\di::get(), so tests can replace it.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class site_config_service {
    /** @var string Plugin the configuration belongs to. */
    private const PLUGIN = 'aiprovider_datacurso';

    /** @var string Config holding the URL of the token manager, when it is not the one of the AI services. */
    public const URL_SETTING = 'tokenmanagerurl';

    /** @var string Config holding when the last registration succeeded. */
    public const LAST_SYNC = 'siteconfig_lastsync';

    /** @var string Config holding the error code of the last registration, empty when it succeeded. */
    public const LAST_ERROR = 'siteconfig_lasterror';

    /** @var string Result: the site has no license key, so there is nothing to register. */
    public const ERROR_NO_LICENSE = 'nolicense';

    /** @var string Result: the token manager already has another key for this site (HTTP 409). */
    public const ERROR_CONFLICT = 'siteconfigconflict';

    /** @var string Result: the token manager refused the license or the signature (HTTP 401). */
    public const ERROR_UNAUTHORIZED = 'siteconfigunauthorized';

    /** @var string Result: the provider is disabled, so nothing is sent. */
    public const ERROR_DISABLED = 'providerdisabled';

    /** @var \Closure|null Builds the client from the license key and the secret; tests replace it. */
    private ?\Closure $clientfactory;

    /**
     * Constructor.
     *
     * @param \Closure|null $clientfactory Builds a site_config_client from the license key and the signing secret.
     */
    public function __construct(?\Closure $clientfactory = null) {
        $this->clientfactory = $clientfactory;
    }

    /**
     * Register the current configuration of the site.
     *
     * @return string|null Null when the token manager accepted it, otherwise an error code.
     */
    public function sync(): ?string {
        $licensekey = site_licence::get();
        if ($licensekey === '') {
            // The key lives in the provider instance: with one only in a disabled instance, the provider is disabled.
            return site_licence::is_configured() ? self::ERROR_DISABLED : self::ERROR_NO_LICENSE;
        }

        $code = $this->attempt($licensekey);
        $this->record_outcome($code);
        return $code;
    }

    /**
     * Register the configuration and, when it fails, show a notice that does not interrupt the page.
     *
     * Meant for the places an administrator saves settings: saving never fails because of the registration.
     *
     * @return void
     */
    public function sync_with_notice(): void {
        $code = $this->sync();
        if ($code === null || $code === self::ERROR_NO_LICENSE || $code === self::ERROR_DISABLED) {
            return;
        }
        $message = 'siteconfig_syncfailed';
        if ($code === self::ERROR_CONFLICT) {
            $message = 'siteconfig_conflict';
        } else if ($code === self::ERROR_UNAUTHORIZED) {
            $message = 'siteconfig_unauthorized';
        }
        \core\notification::warning(get_string($message, self::PLUGIN));
    }

    /**
     * Send the registration.
     *
     * @param string $licensekey License key of the site.
     * @return string|null Null on success, otherwise the error code.
     */
    private function attempt(string $licensekey): ?string {
        try {
            $secret = site_config_secret::get_or_create();
            $body = site_config_body::build();
            if (!site_config_secret::is_registered($licensekey)) {
                $body['signing_secret'] = $secret;
            }
            $this->create_client($licensekey, $secret)->register($body);
            site_config_secret::mark_registered($licensekey);
            return null;
        } catch (\Throwable $e) {
            return self::code_of($e);
        }
    }

    /**
     * The error code of a failure; an HTTP 409 and an HTTP 401 have their own codes, because the administrator has to
     * act on them (support resets a conflict; a refused license or signature is not a passing failure).
     *
     * @param \Throwable $error What went wrong.
     * @return string
     */
    private static function code_of(\Throwable $error): string {
        $ishttperror = $error instanceof \moodle_exception && $error->errorcode === 'httperror';
        if ($ishttperror && (int) $error->a === 409) {
            return self::ERROR_CONFLICT;
        }
        if ($ishttperror && (int) $error->a === 401) {
            return self::ERROR_UNAUTHORIZED;
        }
        return request_audit::error_code($error);
    }

    /**
     * Keep the outcome where an administrator can see it.
     *
     * @param string|null $code Null on success, otherwise the error code.
     * @return void
     */
    private function record_outcome(?string $code): void {
        if ($code === null) {
            set_config(self::LAST_SYNC, time(), self::PLUGIN);
            unset_config(self::LAST_ERROR, self::PLUGIN);
            return;
        }
        set_config(self::LAST_ERROR, $code, self::PLUGIN);
    }

    /**
     * The client for the token manager.
     *
     * @param string $licensekey License key of the site.
     * @param string $secret Signing secret of the site.
     * @return site_config_client
     */
    private function create_client(string $licensekey, string $secret): site_config_client {
        if ($this->clientfactory !== null) {
            return ($this->clientfactory)($licensekey, $secret);
        }
        return new site_config_client(self::base_url(), $licensekey, $secret);
    }

    /**
     * URL of the token manager: the one configured when the developer flag of config.php is on, otherwise the one of
     * the AI services of the region of the license.
     *
     * The setting receives the license key and the signing secret, so it is ignored on a site that is not in
     * development mode (`$CFG->aiprovider_datacurso_allow_insecure_transport`).
     *
     * @return string
     */
    public static function base_url(): string {
        $configured = trim((string) get_config(self::PLUGIN, self::URL_SETTING));
        if ($configured !== '' && transport_policy::allows_insecure_transport()) {
            return $configured;
        }
        return ai_services_api::configured_base_url(license_region::is_european());
    }
}
