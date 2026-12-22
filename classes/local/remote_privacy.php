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

use aiprovider_datacurso\httpclient\ai_course_api;
use aiprovider_datacurso\httpclient\ai_services_api;
use aiprovider_datacurso\httpclient\datacurso_api_base;
use aiprovider_datacurso\task\erase_remote_privacy_task;

/**
 * Erases or exports, in the Datacurso services, what they keep about one Moodle user.
 *
 * This is the one remote privacy operation of the Datacurso suite. The provider calls it from its own
 * Privacy API, and any plugin of the suite may call it from its Privacy API too:
 *
 * ```php
 * $result = \core\di::get(\aiprovider_datacurso\local\remote_privacy::class)->erase($userid);
 * foreach ($result->get_stores() as $store => $outcome) {
 *     // $outcome['status'], $outcome['detail'], $outcome['error'], $outcome['confirmation'].
 * }
 * if ($result->has_failures()) {
 *     // Keep the request pending, or tell the administrator.
 * }
 * ```
 *
 * Calling it more than once for the same user is safe: an erasure that finds nothing reports STATUS_NOTHING.
 *
 * The stores, and what is done with each one:
 *  - STORE_COURSE_SERVICE_COURSEGEN and STORE_COURSE_SERVICE_SMARTRULES: the course service keeps the
 *    generation requests per site, pseudonym and plugin. Erase is POST /privacy/erase and export is
 *    POST /privacy/export, both with scope "user", once per plugin. The service runs them only with a
 *    valid signature of the site and only reaches data created with the license key of the request.
 *    An erasure is confirmed by a follow-up export that must be empty.
 *  - STORE_AI_SERVICES_CHAT: the AI services keep the AI tutor chat sessions. Erase is
 *    POST /chat/sessions/purge for the user on this site, confirmed by a second purge that must find no
 *    session. Export is POST /chat/sessions/export for the same user and site. Services without that route
 *    (404, 405) report STATUS_UNSUPPORTED.
 *  - STORE_TOKEN_MANAGER: the token manager keeps the credit and request counters and the consumption records.
 *    Erase is POST /privacy/erase and export is POST /privacy/export of the AI services, which forward them to
 *    it, with the site id, the pseudonym, the scope "user" and whether the Moodle account is deleted. An erasure
 *    is confirmed by a follow-up export that must hold no more than what the service declared retained (the
 *    counters of a window still open while the account exists).
 *  - STORE_SHOP: the shop is reached only through the token manager, which reports the outcome in the same
 *    answer. When it does not (older services, a shop without the route), it reports STATUS_UNSUPPORTED with
 *    the pseudonym to quote to Datacurso support.
 *
 * Services without a token manager route answer 404 or 405: both stores then report STATUS_UNSUPPORTED. An
 * erasure that leaves a store failed or skipped, or a course service store with files still on disk
 * (files_failed above 0), is retried by {@see erase_remote_privacy_task} and is never confirmed meanwhile.
 *
 * The user is identified by the pseudonym of {@see outbound_privacy}, computed read-only: when the site has no
 * pseudonym secret it never sent a pseudonym, every store reports STATUS_NOTHING and the secret is not created.
 * With the provider disabled or without a license key the stores that can be reached report STATUS_SKIPPED and
 * nothing is sent. The requests go through the provider's clients, so they follow the transport policy
 * (HTTPS, certificate verification, no redirects, timeouts) and each one is logged with the event
 * external_request_completed, without the license key, the pseudonym or the answer. Nothing is ever thrown:
 * a request that fails makes its store STATUS_FAILED with the error code.
 *
 * The privacy routes have short timeouts ({@see transport_policy::PRIVACY_TIMEOUT}) and a circuit breaker per
 * service: once the course service or the AI services fail with a transport error (no connection, timeout,
 * empty answer) or a server error (5xx), no other request is sent to that service in the same PHP process.
 * Its stores report STATUS_SKIPPED with the error ERROR_SERVICE_DOWN, so a bulk deletion of many users is not
 * stalled by a dead service. An answer that refuses the request (4xx, such as a license not allowed) does not
 * open the breaker. The breaker lives in a request cache, shared by every instance, and closes with the process.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remote_privacy {
    /** @var string Course service, requests of the course generator. */
    public const STORE_COURSE_SERVICE_COURSEGEN = 'course_service_local_coursegen';
    /** @var string Course service, requests of Smart Rules AI. */
    public const STORE_COURSE_SERVICE_SMARTRULES = 'course_service_local_coursedynamicrules';
    /** @var string AI services, AI tutor chat sessions. */
    public const STORE_AI_SERVICES_CHAT = 'ai_services_chat_sessions';
    /** @var string Token manager: counters and consumption records. */
    public const STORE_TOKEN_MANAGER = 'token_manager';
    /** @var string Shop: reached through the token manager. */
    public const STORE_SHOP = 'shop';

    /** @var string[] Every store, in the order they are handled. */
    public const STORES = [
        self::STORE_COURSE_SERVICE_COURSEGEN,
        self::STORE_COURSE_SERVICE_SMARTRULES,
        self::STORE_AI_SERVICES_CHAT,
        self::STORE_TOKEN_MANAGER,
        self::STORE_SHOP,
    ];

    /** @var string[] Stores this operation can reach. */
    public const SUPPORTED_STORES = [
        self::STORE_COURSE_SERVICE_COURSEGEN,
        self::STORE_COURSE_SERVICE_SMARTRULES,
        self::STORE_AI_SERVICES_CHAT,
        self::STORE_TOKEN_MANAGER,
    ];

    /** @var array<string, string> Plugin (service_id of the course service) of each course service store. */
    private const COURSE_SERVICE_IDS = [
        self::STORE_COURSE_SERVICE_COURSEGEN => 'local_coursegen',
        self::STORE_COURSE_SERVICE_SMARTRULES => 'local_coursedynamicrules',
    ];

    /** @var string Erase route of the course service, relative to its base URL. */
    public const PATH_COURSE_ERASE = '/privacy/erase';
    /** @var string Export route of the course service, relative to its base URL. */
    public const PATH_COURSE_EXPORT = '/privacy/export';
    /** @var string Chat session purge route of the AI services. */
    public const PATH_CHAT_PURGE = '/chat/sessions/purge';
    /** @var string Chat session export route of the AI services. */
    public const PATH_CHAT_EXPORT = '/chat/sessions/export';

    /** @var string Erase route of the token manager, forwarded by the AI services. */
    public const PATH_TM_ERASE = '/privacy/erase';
    /** @var string Export route of the token manager, forwarded by the AI services. */
    public const PATH_TM_EXPORT = '/privacy/export';

    /** @var string Error of a shop the token manager could not reach. */
    public const ERROR_SHOP = 'shopfailed';

    /** @var string Error of a refused signature on a site that has not registered its signing secret. */
    public const ERROR_UNREGISTERED = 'sitenotregistered';

    /** @var string Error of a store skipped because its service failed earlier in the same process. */
    public const ERROR_SERVICE_DOWN = 'servicedown';

    /** @var string Circuit breaker key of the course service. */
    private const SERVICE_COURSE = 'course';
    /** @var string Circuit breaker key of the AI services. */
    private const SERVICE_AI = 'aiservices';

    /** @var string Circuit breaker key of the token manager, reached through the AI services. */
    private const SERVICE_TOKEN = 'tokenmanager';

    /** @var string[] Optional counts of the course service erasure, about files on its disk. */
    private const COURSE_FILE_COUNTS = ['files', 'directories', 'provider_files', 'activity_reruns', 'files_failed'];

    /** @var string Where the stores without a privacy route are asked. */
    private const REQUEST_VIA_SUPPORT = 'datacurso_support';

    /** @var \Closure|null Builds the course service client; null builds the production one. */
    private ?\Closure $coursefactory;

    /** @var \Closure|null Builds the AI services client; null builds the production one. */
    private ?\Closure $servicesfactory;

    /**
     * Constructor.
     *
     * @param \Closure|null $coursefactory Returns the course service client (tests); null for production.
     * @param \Closure|null $servicesfactory Returns the AI services client (tests); null for production.
     */
    public function __construct(?\Closure $coursefactory = null, ?\Closure $servicesfactory = null) {
        $this->coursefactory = $coursefactory;
        $this->servicesfactory = $servicesfactory;
    }

    /**
     * Erase what the Datacurso services keep about a user. The stores left unhandled are retried later.
     *
     * @param int $userid Moodle user id; the user record may already be deleted.
     * @return remote_privacy_result Outcome per store.
     */
    public function erase(int $userid): remote_privacy_result {
        $result = $this->run(remote_privacy_result::OPERATION_ERASE, $userid);
        $pending = $result->get_unhandled_stores();
        if ($pending !== []) {
            try {
                erase_remote_privacy_task::queue(
                    outbound_privacy::pseudonymise_userid($userid),
                    $userid,
                    $pending,
                    false,
                    $result->get_unconfirmed_stores()
                );
            } catch (\Throwable $e) {
                debugging('The remote erasure could not be queued: ' . get_class($e), DEBUG_DEVELOPER);
            }
        }
        return $result;
    }

    /**
     * Erase what the given stores keep under a pseudonym, without queuing any retry.
     *
     * @param string $pseudonym Pseudonym of the user.
     * @param string[] $stores STORE_* constants to erase; the token manager and the shop go together.
     * @param bool $accountdeleted Whether the Moodle account is deleted, so nothing has to be retained.
     * @return remote_privacy_result Outcome of the stores asked.
     */
    public function erase_pseudonym(string $pseudonym, array $stores, bool $accountdeleted): remote_privacy_result {
        $result = new remote_privacy_result(remote_privacy_result::OPERATION_ERASE);
        $this->run_stores($result, $pseudonym, $stores, $accountdeleted);
        return $result;
    }

    /**
     * Export, read-only, what the Datacurso services keep about a user.
     *
     * @param int $userid Moodle user id; the user record may already be deleted.
     * @return remote_privacy_result Outcome per store.
     */
    public function export(int $userid): remote_privacy_result {
        return $this->run(remote_privacy_result::OPERATION_EXPORT, $userid);
    }

    /**
     * Run an operation on every store.
     *
     * @param string $operation remote_privacy_result::OPERATION_*.
     * @param int $userid Moodle user id.
     * @return remote_privacy_result
     */
    private function run(string $operation, int $userid): remote_privacy_result {
        $result = new remote_privacy_result($operation);

        $pseudonym = outbound_privacy::get_existing_pseudonym($userid);
        if ($pseudonym === null) {
            foreach (self::STORES as $store) {
                $result->set($store, remote_privacy_result::STATUS_NOTHING);
            }
            return $result;
        }

        $this->run_stores($result, $pseudonym, self::STORES, false);
        return $result;
    }

    /**
     * Run the operation of a result on the stores asked.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param string $pseudonym Pseudonym of the user.
     * @param string[] $stores STORE_* constants.
     * @param bool $accountdeleted Whether the Moodle account is deleted.
     */
    private function run_stores(
        remote_privacy_result $result,
        string $pseudonym,
        array $stores,
        bool $accountdeleted
    ): void {
        $erase = $result->get_operation() === remote_privacy_result::OPERATION_ERASE;
        $skipreason = self::skip_reason();
        foreach (self::COURSE_SERVICE_IDS as $store => $serviceid) {
            if (!in_array($store, $stores, true)) {
                continue;
            }
            if ($skipreason !== null) {
                $result->set($store, remote_privacy_result::STATUS_SKIPPED, [], $skipreason);
            } else if ($erase) {
                $this->erase_course_service($result, $store, $serviceid, $pseudonym);
            } else {
                $this->export_course_service($result, $store, $serviceid, $pseudonym);
            }
        }

        if (in_array(self::STORE_AI_SERVICES_CHAT, $stores, true)) {
            if ($skipreason !== null) {
                $result->set(self::STORE_AI_SERVICES_CHAT, remote_privacy_result::STATUS_SKIPPED, [], $skipreason);
            } else if ($erase) {
                $this->erase_chat_sessions($result, $pseudonym);
            } else {
                $this->export_chat_sessions($result, $pseudonym);
            }
        }

        if (array_intersect([self::STORE_TOKEN_MANAGER, self::STORE_SHOP], $stores) === []) {
            return;
        }
        if ($skipreason !== null) {
            $result->set(self::STORE_TOKEN_MANAGER, remote_privacy_result::STATUS_SKIPPED, [], $skipreason);
            self::set_unsupported($result, self::STORE_SHOP, $pseudonym);
            return;
        }
        $this->run_token_manager($result, $pseudonym, $accountdeleted);
    }

    /**
     * Report a store that has no route to be handled, with the support route.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param string $store Store name.
     * @param string $pseudonym Pseudonym of the user.
     */
    private static function set_unsupported(remote_privacy_result $result, string $store, string $pseudonym): void {
        $result->set($store, remote_privacy_result::STATUS_UNSUPPORTED, [
            'requestvia' => self::REQUEST_VIA_SUPPORT,
            'pseudonym' => $pseudonym,
        ]);
    }

    /**
     * Erase or export the token manager, and report the shop from the same answer.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param string $pseudonym Pseudonym of the user.
     * @param bool $accountdeleted Whether the Moodle account is deleted.
     */
    private function run_token_manager(remote_privacy_result $result, string $pseudonym, bool $accountdeleted): void {
        $store = self::STORE_TOKEN_MANAGER;
        // Both stay a known gap unless the answer says otherwise; the order of the stores is kept.
        self::set_unsupported($result, $store, $pseudonym);
        self::set_unsupported($result, self::STORE_SHOP, $pseudonym);
        if (self::is_service_down(self::SERVICE_TOKEN)) {
            $result->set($store, remote_privacy_result::STATUS_SKIPPED, [], self::ERROR_SERVICE_DOWN);
            return;
        }
        $erase = $result->get_operation() === remote_privacy_result::OPERATION_ERASE;
        $body = [
            'site_id' => datacurso_api_base::get_site_uuid(),
            'userid' => $pseudonym,
            'scope' => 'user',
            'account_deleted' => $accountdeleted,
        ];
        try {
            $client = $this->services_client()->send_bodies_as_given();
            $path = $erase ? self::PATH_TM_ERASE : self::PATH_TM_EXPORT;
            $response = self::send(self::SERVICE_TOKEN, $client, $path, $body);
        } catch (\Throwable $e) {
            if (self::is_missing_route($e)) {
                self::set_unsupported($result, $store, $pseudonym);
            } else {
                $result->set($store, remote_privacy_result::STATUS_FAILED, [], request_audit::error_code($e));
            }
            return;
        }
        if ($erase) {
            $this->report_token_manager_erasure($result, $client, $body, $response);
        } else {
            self::report_token_manager_export($result, $response);
        }
    }

    /**
     * Report the erasure of the token manager and the shop, confirming it with an export.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param datacurso_api_base $client AI services client that sends the body as given.
     * @param array $body Body of the erasure.
     * @param array|null $response Answer of the erasure.
     */
    private function report_token_manager_erasure(
        remote_privacy_result $result,
        datacurso_api_base $client,
        array $body,
        ?array $response
    ): void {
        if (($response['status'] ?? null) !== 'erased' || !is_array($response['stores'] ?? null)) {
            $result->set(self::STORE_TOKEN_MANAGER, remote_privacy_result::STATUS_FAILED, [], 'unexpectedresponse');
            return;
        }
        $counts = $response['stores'];
        $shop = $counts['shop'] ?? null;
        unset($counts['shop']);

        $detail = ['stores' => $counts];
        $left = null;
        $shopexport = null;
        try {
            $export = self::send(self::SERVICE_TOKEN, $client, self::PATH_TM_EXPORT, $body);
            if (($export['status'] ?? null) === 'exported' && is_array($export['data'] ?? null)) {
                $left = $export['data'];
                $shopexport = $export['stores']['shop']['status'] ?? null;
            }
        } catch (\Throwable $e) {
            $detail['confirmationerror'] = request_audit::error_code($e);
        }

        $touched = 0;
        foreach ($counts as $count) {
            foreach (['deleted', 'anonymised', 'retained'] as $key) {
                $touched += (int) ($count[$key] ?? 0);
            }
        }
        $result->set(
            self::STORE_TOKEN_MANAGER,
            $touched === 0 ? remote_privacy_result::STATUS_NOTHING : remote_privacy_result::STATUS_ERASED,
            $detail,
            null,
            self::only_retained_is_left($left, $counts)
                ? remote_privacy_result::CONFIRMATION_CONFIRMED
                : remote_privacy_result::CONFIRMATION_UNCONFIRMED
        );
        $shopleft = $shopexport === 'failed' ? false : ($left['shop'] ?? null);
        self::report_shop_erasure($result, is_array($shop) ? $shop : [], $shopleft);
    }

    /**
     * Whether an export holds nothing but the records the erasure declared retained.
     *
     * Each record left must be flagged retained, and there cannot be more of them than declared. Fewer is fine: a
     * window can end, and its counter expire, between the erasure and the export.
     *
     * The shop is judged apart, from what the token manager says about it.
     *
     * @param array|null $data The "data" of the export, null when it could not be read.
     * @param array $counts Counts per collection of the erasure.
     * @return bool
     */
    private static function only_retained_is_left(?array $data, array $counts): bool {
        if ($data === null) {
            return false;
        }
        unset($data['shop']);
        foreach ($data as $collection => $records) {
            if (!is_array($records) || count($records) > (int) ($counts[$collection]['retained'] ?? 0)) {
                return false;
            }
            foreach ($records as $record) {
                if (($record['retained'] ?? null) !== true) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Report the shop from the answer of the token manager; without one it stays unsupported.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param array $shop The "shop" of the erasure answer.
     * @param mixed $left Shop records of the follow-up export, null when it has none, false when it could not read them.
     */
    private static function report_shop_erasure(remote_privacy_result $result, array $shop, mixed $left): void {
        $status = $shop['status'] ?? null;
        if ($status === 'failed') {
            $result->set(self::STORE_SHOP, remote_privacy_result::STATUS_FAILED, [], self::ERROR_SHOP);
            return;
        }
        if ($status !== 'ok') {
            return;
        }
        $anonymised = (int) ($shop['anonymised'] ?? 0);
        $confirmation = null;
        if ($left !== null) {
            $confirmation = $left === []
                ? remote_privacy_result::CONFIRMATION_CONFIRMED
                : remote_privacy_result::CONFIRMATION_UNCONFIRMED;
        }
        $result->set(
            self::STORE_SHOP,
            $anonymised === 0 ? remote_privacy_result::STATUS_NOTHING : remote_privacy_result::STATUS_ERASED,
            ['anonymised' => $anonymised],
            null,
            $confirmation
        );
    }

    /**
     * Report the export of the token manager: counts per collection and the records, and the shop apart.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param array|null $response Answer of the export.
     */
    private static function report_token_manager_export(remote_privacy_result $result, ?array $response): void {
        if (($response['status'] ?? null) !== 'exported' || !is_array($response['data'] ?? null)) {
            $result->set(self::STORE_TOKEN_MANAGER, remote_privacy_result::STATUS_FAILED, [], 'unexpectedresponse');
            return;
        }
        $records = $response['data'];
        $shop = (array) ($records['shop'] ?? []);
        unset($records['shop']);
        // The shop list is empty when the shop was not asked too: only its status says what it holds.
        $shopstatus = $response['stores']['shop']['status'] ?? null;
        if ($shopstatus === 'failed') {
            $result->set(self::STORE_SHOP, remote_privacy_result::STATUS_FAILED, [], self::ERROR_SHOP);
        } else if ($shopstatus === 'ok') {
            $result->set(
                self::STORE_SHOP,
                $shop === [] ? remote_privacy_result::STATUS_NOTHING : remote_privacy_result::STATUS_EXPORTED,
                ['records' => $shop]
            );
        }
        $counts = array_map(static fn($items): int => count((array) $items), $records);
        $result->set(
            self::STORE_TOKEN_MANAGER,
            array_sum($counts) === 0 ? remote_privacy_result::STATUS_NOTHING : remote_privacy_result::STATUS_EXPORTED,
            ['counts' => $counts, 'records' => $records]
        );
    }

    /**
     * Whether an error is the answer of services that do not have the route yet.
     *
     * @param \Throwable $error Error of the client.
     * @return bool
     */
    private static function is_missing_route(\Throwable $error): bool {
        return $error instanceof \moodle_exception && $error->errorcode === 'httperror'
            && in_array((int) $error->a, [404, 405], true);
    }

    /**
     * Why nothing can be sent: the provider is disabled or has no license key.
     *
     * @return string|null The error code the clients would raise, or null when requests can be sent.
     */
    private static function skip_reason(): ?string {
        if (!\core\plugininfo\aiprovider::is_plugin_enabled('datacurso')) {
            return 'providerdisabled';
        }
        if (empty(get_config('aiprovider_datacurso', 'licensekey'))) {
            return 'invalidlicensekey';
        }
        return null;
    }

    /**
     * The error recorded for a course service request that did not succeed.
     *
     * The course service runs a privacy request only with a valid signature of the site, which it cannot verify before
     * the site registered its signing secret: repeating the request is of no use until then, and the error says so.
     * The store stays pending, so that the retry task reaches it once the site is registered.
     *
     * @param \Throwable $error Error of the client.
     * @return string
     */
    private static function course_error_code(\Throwable $error): string {
        $code = request_audit::error_code($error);
        if ($code !== service_refusal::REASON_SIGNATURE) {
            return $code;
        }
        if (site_config_secret::is_registered((string) get_config('aiprovider_datacurso', 'licensekey'))) {
            return $code;
        }
        return self::ERROR_UNREGISTERED;
    }

    /**
     * Erase the requests of one plugin in the course service, then confirm with an export.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param string $store Store name.
     * @param string $serviceid Plugin whose requests are erased.
     * @param string $pseudonym Pseudonym of the user.
     */
    private function erase_course_service(
        remote_privacy_result $result,
        string $store,
        string $serviceid,
        string $pseudonym
    ): void {
        if (self::is_service_down(self::SERVICE_COURSE)) {
            $result->set($store, remote_privacy_result::STATUS_SKIPPED, [], self::ERROR_SERVICE_DOWN);
            return;
        }
        try {
            $client = $this->course_client();
            $body = self::course_body($serviceid, $pseudonym);
            $response = self::send(self::SERVICE_COURSE, $client, self::PATH_COURSE_ERASE, $body);
        } catch (\Throwable $e) {
            $result->set($store, remote_privacy_result::STATUS_FAILED, [], self::course_error_code($e));
            return;
        }
        if (!is_array($response) || ($response['status'] ?? null) !== 'erased') {
            $result->set($store, remote_privacy_result::STATUS_FAILED, [], 'unexpectedresponse');
            return;
        }

        $detail = [
            'requests' => (int) ($response['requests'] ?? 0),
            'threads' => (int) ($response['threads'] ?? 0),
            'threadids' => array_values(array_map('strval', (array) ($response['erased_thread_ids'] ?? []))),
        ];
        foreach (self::COURSE_FILE_COUNTS as $count) {
            if (isset($response[$count])) {
                $detail[$count] = (int) $response[$count];
            }
        }
        $status = $detail['requests'] === 0 && $detail['threads'] === 0
            ? remote_privacy_result::STATUS_NOTHING
            : remote_privacy_result::STATUS_ERASED;

        // Verifiable confirmation: the export of the same user, site and plugin must now be empty.
        $confirmation = remote_privacy_result::CONFIRMATION_UNCONFIRMED;
        try {
            $left = self::send(self::SERVICE_COURSE, $client, self::PATH_COURSE_EXPORT, $body);
            if (
                empty($detail['files_failed']) && is_array($left) && ($left['status'] ?? null) === 'exported'
                && self::is_empty_export($left['data'] ?? null)
            ) {
                $confirmation = remote_privacy_result::CONFIRMATION_CONFIRMED;
            }
        } catch (\Throwable $e) {
            $detail['confirmationerror'] = request_audit::error_code($e);
        }

        $result->set($store, $status, $detail, null, $confirmation);
    }

    /**
     * Export the requests of one plugin from the course service.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param string $store Store name.
     * @param string $serviceid Plugin whose requests are exported.
     * @param string $pseudonym Pseudonym of the user.
     */
    private function export_course_service(
        remote_privacy_result $result,
        string $store,
        string $serviceid,
        string $pseudonym
    ): void {
        if (self::is_service_down(self::SERVICE_COURSE)) {
            $result->set($store, remote_privacy_result::STATUS_SKIPPED, [], self::ERROR_SERVICE_DOWN);
            return;
        }
        try {
            $response = self::send(
                self::SERVICE_COURSE,
                $this->course_client(),
                self::PATH_COURSE_EXPORT,
                self::course_body($serviceid, $pseudonym)
            );
        } catch (\Throwable $e) {
            $result->set($store, remote_privacy_result::STATUS_FAILED, [], self::course_error_code($e));
            return;
        }
        if (!is_array($response) || ($response['status'] ?? null) !== 'exported' || !is_array($response['data'] ?? null)) {
            $result->set($store, remote_privacy_result::STATUS_FAILED, [], 'unexpectedresponse');
            return;
        }

        $data = $response['data'];
        $status = self::is_empty_export($data) ? remote_privacy_result::STATUS_NOTHING : remote_privacy_result::STATUS_EXPORTED;
        $result->set($store, $status, $data);
    }

    /**
     * Purge the AI tutor chat sessions of the user, then confirm with a second purge that finds none.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param string $pseudonym Pseudonym of the user.
     */
    private function erase_chat_sessions(remote_privacy_result $result, string $pseudonym): void {
        $store = self::STORE_AI_SERVICES_CHAT;
        $body = ['userid' => $pseudonym, 'all_users' => false];
        if (self::is_service_down(self::SERVICE_AI)) {
            $result->set($store, remote_privacy_result::STATUS_SKIPPED, [], self::ERROR_SERVICE_DOWN);
            return;
        }
        try {
            $client = $this->services_client();
            $response = self::send(self::SERVICE_AI, $client, self::PATH_CHAT_PURGE, $body);
        } catch (\Throwable $e) {
            $result->set($store, remote_privacy_result::STATUS_FAILED, [], request_audit::error_code($e));
            return;
        }
        if (!is_array($response) || ($response['deleted'] ?? null) !== true) {
            $result->set($store, remote_privacy_result::STATUS_FAILED, [], 'unexpectedresponse');
            return;
        }

        $detail = [
            'sessions' => (int) ($response['deleted_sessions'] ?? 0),
            'messages' => (int) ($response['deleted_messages'] ?? 0),
        ];
        $status = $detail['sessions'] === 0 ? remote_privacy_result::STATUS_NOTHING : remote_privacy_result::STATUS_ERASED;

        // The purge is idempotent and the service has no export by user: a second purge must find no session.
        $confirmation = remote_privacy_result::CONFIRMATION_UNCONFIRMED;
        try {
            $again = self::send(self::SERVICE_AI, $client, self::PATH_CHAT_PURGE, $body);
            if (is_array($again) && ($again['deleted'] ?? null) === true && (int) ($again['deleted_sessions'] ?? -1) === 0) {
                $confirmation = remote_privacy_result::CONFIRMATION_CONFIRMED;
            }
        } catch (\Throwable $e) {
            $detail['confirmationerror'] = request_audit::error_code($e);
        }

        $result->set($store, $status, $detail, null, $confirmation);
    }

    /**
     * Export the AI tutor chat sessions of the user.
     *
     * @param remote_privacy_result $result Result to complete.
     * @param string $pseudonym Pseudonym of the user.
     */
    private function export_chat_sessions(remote_privacy_result $result, string $pseudonym): void {
        $store = self::STORE_AI_SERVICES_CHAT;
        if (self::is_service_down(self::SERVICE_AI)) {
            $result->set($store, remote_privacy_result::STATUS_SKIPPED, [], self::ERROR_SERVICE_DOWN);
            return;
        }
        try {
            $client = $this->services_client();
            $response = self::send(self::SERVICE_AI, $client, self::PATH_CHAT_EXPORT, ['userid' => $pseudonym]);
        } catch (\Throwable $e) {
            if (self::is_missing_route($e)) {
                // Older services export a conversation only by session id, which the AI tutor holds.
                $result->set($store, remote_privacy_result::STATUS_UNSUPPORTED, ['requestvia' => 'local_dttutor']);
                return;
            }
            $result->set($store, remote_privacy_result::STATUS_FAILED, [], request_audit::error_code($e));
            return;
        }
        if (($response['exported'] ?? null) !== true || !is_array($response['sessions'] ?? null)) {
            $result->set($store, remote_privacy_result::STATUS_FAILED, [], 'unexpectedresponse');
            return;
        }

        $sessions = array_values($response['sessions']);
        // Conversations of the user that another license key opened are counted, never returned.
        $omitted = (int) ($response['omitted_sessions'] ?? 0);
        $status = $sessions === [] && $omitted === 0
            ? remote_privacy_result::STATUS_NOTHING
            : remote_privacy_result::STATUS_EXPORTED;
        $result->set($store, $status, [
            'sessions' => count($sessions),
            'messages' => (int) array_sum(array_map(
                static fn($session): int => count((array) ($session['messages'] ?? [])),
                $sessions
            )),
            'omitted' => $omitted,
            'records' => $sessions,
        ]);
    }

    /**
     * Send a POST request, opening the circuit breaker of the service when it is down.
     *
     * @param string $service SERVICE_COURSE or SERVICE_AI.
     * @param datacurso_api_base $client Client of that service.
     * @param string $path Privacy route.
     * @param array $body Body of the request.
     * @return array|null Decoded answer.
     * @throws \Throwable The error of the client, unchanged.
     */
    private static function send(string $service, datacurso_api_base $client, string $path, array $body): ?array {
        try {
            return $client->request('POST', $path, $body);
        } catch (\Throwable $e) {
            if (self::is_service_down_error($e)) {
                self::circuit_breaker()->set($service, 1);
            }
            throw $e;
        }
    }

    /**
     * Whether an error shows the service is down or unreachable, rather than refusing this request.
     *
     * No connection, a timeout (an empty answer) and a server error (5xx) are; a 4xx answer, such as a license
     * not allowed, a redirect or a body that is not JSON are not.
     *
     * @param \Throwable $error Error of the client.
     * @return bool
     */
    private static function is_service_down_error(\Throwable $error): bool {
        if (!$error instanceof \moodle_exception || $error->module !== 'aiprovider_datacurso') {
            return false;
        }
        if (in_array($error->errorcode, ['curlerror', 'emptyresponse'], true)) {
            return true;
        }
        return $error->errorcode === 'httperror' && (int) $error->a >= 500;
    }

    /**
     * Whether the circuit breaker of a service is open in this process.
     *
     * @param string $service SERVICE_COURSE or SERVICE_AI.
     * @return bool
     */
    private static function is_service_down(string $service): bool {
        return (bool) self::circuit_breaker()->get($service);
    }

    /**
     * The circuit breakers, in a request cache so that every instance of this process shares them.
     *
     * @return \core_cache\cache
     */
    private static function circuit_breaker(): \core_cache\cache {
        return \core_cache\cache::make_from_params(\core_cache\store::MODE_REQUEST, 'aiprovider_datacurso', 'remoteprivacybreaker');
    }

    /**
     * Close the circuit breakers, so that the services are called again in this process.
     *
     * For tests, and for a long running process that wants to retry after a pause.
     */
    public static function reset_circuit_breaker(): void {
        self::circuit_breaker()->purge();
    }

    /**
     * Body of a course service privacy request; the client adds site_id and keeps the pseudonym as is.
     *
     * @param string $serviceid Plugin whose requests are meant.
     * @param string $pseudonym Pseudonym of the user.
     * @return array
     */
    private static function course_body(string $serviceid, string $pseudonym): array {
        return ['userid' => $pseudonym, 'service_id' => $serviceid, 'scope' => 'user'];
    }

    /**
     * Whether an export of the course service holds nothing.
     *
     * @param mixed $data The "data" of the answer.
     * @return bool False when it is not the expected shape.
     */
    private static function is_empty_export(mixed $data): bool {
        if (!is_array($data)) {
            return false;
        }
        foreach (['requests', 'token_usage', 'threads'] as $key) {
            if (!array_key_exists($key, $data) || !empty($data[$key])) {
                return false;
            }
        }
        return true;
    }

    /**
     * The course service client, which speaks for the provider itself.
     *
     * @return datacurso_api_base
     */
    private function course_client(): datacurso_api_base {
        if ($this->coursefactory !== null) {
            return ($this->coursefactory)();
        }
        return new ai_course_api(null, null, null, 'aiprovider_datacurso');
    }

    /**
     * The AI services client.
     *
     * @return datacurso_api_base
     */
    private function services_client(): datacurso_api_base {
        if ($this->servicesfactory !== null) {
            return ($this->servicesfactory)();
        }
        return new ai_services_api();
    }
}
