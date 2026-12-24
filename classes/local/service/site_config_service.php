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
use aiprovider_datacurso\local\tenant_resolver;
use aiprovider_datacurso\local\transport_policy;

/**
 * Registers the configuration of the site with the token manager, signed with the signing secret of the site.
 *
 * The token manager enforces the request limits, so the limits the administrator chose have to reach it in a way it can
 * verify. On Moodle Workplace every licence in use (the site licence and the ones of the tenants) is registered, each
 * with the limits of the tenants that use it (see {@see site_config_body}), and keeps its own state. The first
 * registration of a license also delivers the signing secret (in the body, never in a header); later ones are only signed
 * with it. A failure never throws: it is returned as an error code (the same codes the request audit log uses), kept in
 * `siteconfig_lasterror`, and the caller carries on.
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

    /** @var string Config holding, as JSON, the error code of each license (by digest) whose last registration failed. */
    private const ERRORS = 'siteconfig_errors';

    /** @var array<string, true> Addresses that could not be reached during the current registration. */
    private array $unreachable = [];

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
     * @param int|null $tenantid A tenant registers only the license it uses; null or the site scope registers every one.
     * @return string|null Null when the token manager accepted it, otherwise the error code of the first refusal.
     */
    public function sync(?int $tenantid = null): ?string {
        $groups = site_licence::in_use();
        $full = $tenantid === null || $tenantid === tenant_resolver::NO_TENANT;
        if (!$full) {
            $licence = site_licence::get($tenantid);
            $groups = array_values(array_filter($groups, static fn(array $group): bool => $group['licence'] === $licence));
        }
        if ($groups === []) {
            return self::ERROR_NO_LICENSE;
        }
        if (!\core\plugininfo\aiprovider::is_plugin_enabled('datacurso')) {
            return self::ERROR_DISABLED;
        }

        $this->unreachable = [];
        $codes = [];
        foreach ($groups as $group) {
            $codes[hash('sha256', $group['licence'])] = $this->attempt($group['licence'], $group['tenantids']);
        }
        $this->record_outcome($codes, $full);
        return array_values(array_filter($codes))[0] ?? null;
    }

    /**
     * Register the configuration and, when it fails, show a notice that does not interrupt the page.
     *
     * Meant for the places an administrator saves settings: saving never fails because of the registration.
     *
     * @param int|null $tenantid See {@see sync()}.
     * @return void
     */
    public function sync_with_notice(?int $tenantid = null): void {
        $code = $this->sync($tenantid);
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
     * Send the registration of one license.
     *
     * @param string $licensekey License key.
     * @param int[] $tenantids Scopes that use it.
     * @return string|null Null on success, otherwise the error code.
     */
    private function attempt(string $licensekey, array $tenantids): ?string {
        $url = '';
        try {
            $secret = site_config_secret::get_or_create();
            $body = site_config_body::build($tenantids);
            if (!site_config_secret::is_registered($licensekey)) {
                $body['signing_secret'] = $secret;
            }
            if ($this->clientfactory !== null) {
                $client = ($this->clientfactory)($licensekey, $secret);
            } else {
                $url = self::base_url($tenantids[0], $licensekey);
                if (isset($this->unreachable[$url])) {
                    // Every further license would wait for the same timeout: the daily task tries them again.
                    return 'curlerror';
                }
                $client = new site_config_client($url, $licensekey, $secret, $tenantids[0]);
            }
            $client->register($body);
            site_config_secret::mark_registered($licensekey);
            return null;
        } catch (\Throwable $e) {
            $code = self::code_of($e);
            if (in_array($code, ['curlerror', 'emptyresponse'], true)) {
                $this->unreachable[$url] = true;
            }
            return $code;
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
     * Keep the outcome where an administrator can see it, license by license.
     *
     * @param array $codes Error code (null on success) by digest of each license attempted.
     * @param bool $full Whether every license in use was attempted, so that the others are forgotten.
     * @return void
     */
    private function record_outcome(array $codes, bool $full): void {
        $errors = $full ? [] : (array) json_decode((string) get_config(self::PLUGIN, self::ERRORS), true);
        foreach ($codes as $digest => $code) {
            if ($code === null) {
                unset($errors[$digest]);
                set_config(self::LAST_SYNC, time(), self::PLUGIN);
            } else {
                $errors[$digest] = $code;
            }
        }
        if ($errors === []) {
            unset_config(self::ERRORS, self::PLUGIN);
            unset_config(self::LAST_ERROR, self::PLUGIN);
            return;
        }
        set_config(self::ERRORS, json_encode($errors), self::PLUGIN);
        set_config(self::LAST_ERROR, reset($errors), self::PLUGIN);
    }

    /**
     * URL of the token manager: the one configured when the developer flag of config.php is on, otherwise the one of
     * the AI services of the region of the license.
     *
     * The setting receives the license key and the signing secret, so it is ignored on a site that is not in
     * development mode (`$CFG->aiprovider_datacurso_allow_insecure_transport`).
     *
     * @param int|null $tenantid Tenant that uses the license; null is the tenant of the current user.
     * @param string|null $licensekey License; null is the one of that tenant.
     * @return string
     */
    public static function base_url(?int $tenantid = null, ?string $licensekey = null): string {
        $configured = trim((string) get_config(self::PLUGIN, self::URL_SETTING));
        if ($configured !== '' && transport_policy::allows_insecure_transport()) {
            return $configured;
        }
        return ai_services_api::configured_base_url(license_region::is_european($tenantid, $licensekey));
    }
}
