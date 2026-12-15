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

defined('MOODLE_INTERNAL') || die();

use aiprovider_datacurso\local\license_region;
use aiprovider_datacurso\local\outbound_privacy;
use aiprovider_datacurso\local\ratelimiter;
use aiprovider_datacurso\local\request_audit;
use aiprovider_datacurso\local\privacy_routes;
use aiprovider_datacurso\local\request_in_progress;
use aiprovider_datacurso\local\request_inflight;
use aiprovider_datacurso\local\request_limit_exceeded;
use aiprovider_datacurso\local\request_limit_unavailable;
use aiprovider_datacurso\local\request_limiter;
use aiprovider_datacurso\local\request_use;
use aiprovider_datacurso\local\service_refusal;
use aiprovider_datacurso\local\transport_policy;

require_once($CFG->libdir . '/filelib.php');

/**
 * Class datacurso_api_base
 * Base class for interacting with Datacurso APIs.
 *
 * @package    aiprovider_datacurso
 * @copyright  2025 Industria Elearning <info@industriaelearning.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class datacurso_api_base {
    /**
     * Path prefixes on which each client sends the user's timezone; a client not listed sends it on every path.
     *
     * The AI services read the timezone only on their CV and job matching routes, so their other
     * requests leave it out. The course service uses it on every route.
     */
    private const TIMEZONE_PATH_PREFIXES = [
        request_audit::CLIENT_AI_SERVICES => ['/cv/', '/jobmatch/'],
    ];

    /** @var string $baseurl The base URL for Datacurso API requests */
    protected $baseurl;

    /** @var string|null $licensekey The license key obtained from Datacurso SHOP */
    protected $licensekey;

    /** @var plugin_identity Says which plugin makes the requests, and its release. */
    protected $pluginidentity;

    /** @var \context|null Context the requests are logged in; the system context when null. */
    protected $auditcontext = null;

    /** @var int|null User the requests are made for, when the consumer plugin names one. */
    protected $auditrelateduserid = null;

    /** @var bool Whether the requests of this client continue a flow that was already counted by the request limit. */
    private bool $followupofcountedflow = false;

    /**
     * Constructor.
     *
     * @param string $baseurl The base URL for Datacurso API requests.
     * @param string|null $licensekey The license key obtained from Datacurso SHOP.
     * @param string|null $callercomponent Frankenstyle name of the plugin that makes the requests, for example
     *        "local_coursegen". Left null, no X-Plugin-* header is sent (see plugin_identity).
     */
    public function __construct(string $baseurl, ?string $licensekey = null, ?string $callercomponent = null) {
        $this->baseurl = $baseurl;
        $this->licensekey = $licensekey ?? get_config('aiprovider_datacurso', 'licensekey');
        $this->pluginidentity = new plugin_identity($callercomponent);
    }

    /**
     * Whether a path is a privacy route, which no limit holds back (see {@see privacy_routes}).
     *
     * Privacy routes (see \aiprovider_datacurso\local\remote_privacy) are never held back by the request limit and
     * never carry the credit limit headers: the service would check the credit window of the user named in the
     * body, and a privacy request must not be refused because that user used up the limit of its service.
     *
     * @param string $path Endpoint path, relative to the base URL of the client.
     * @return bool
     */
    public static function is_privacy_path(string $path): bool {
        return privacy_routes::is_privacy_path($path);
    }

    /**
     * Returns the base URL for Datacurso API requests.
     * The URL is trimmed to remove any trailing slashes and a trailing slash is added.
     *
     * @return string The base URL for Datacurso API requests.
     */
    public function get_base_url(): string {
        return rtrim($this->baseurl, '/') . '/';
    }

    /**
     * Returns a persistent site UUID used to identify this Moodle site across the AI services.
     *
     * Unlike md5($CFG->wwwroot), this UUID is stable even if the site URL changes, and is what the
     * services use as `site_id` to isolate per-user rate-limit counters between sites that share the
     * same license (Moodle user ids are only unique within a site).
     *
     * @return string
     */
    public static function get_site_uuid(): string {
        $siteuuid = get_config('aiprovider_datacurso', 'site_uuid');
        if (!empty($siteuuid)) {
            return (string) $siteuuid;
        }

        $siteuuid = \core\uuid::generate();
        set_config('site_uuid', $siteuuid, 'aiprovider_datacurso');
        return $siteuuid;
    }

    /**
     * Build the headers that say which plugin makes the request and its release.
     *
     * @return string[] Header lines; empty when the client was not given a plugin.
     */
    public function get_plugin_headers(): array {
        return $this->pluginidentity->get_headers();
    }

    /**
     * Set the context, and optionally the user, the requests of this client are logged with.
     *
     * Every request is recorded with the event external_request_completed, in the system context
     * unless the plugin making it tells the client where the request comes from.
     *
     * @param \context $context Context the requests are made in, for example a course.
     * @param int|null $relateduserid Moodle id of the user the requests are made for, when not the current user.
     * @return static
     */
    public function set_audit_context(\context $context, ?int $relateduserid = null): static {
        $this->auditcontext = $context;
        $this->auditrelateduserid = $relateduserid;
        return $this;
    }

    /**
     * Say, from the server side, that the next requests of this client continue a flow the request limit already counted.
     *
     * A flow that needs several requests (for example the rounds an assistant makes to answer one question) must cost
     * one request of the limit, not one for each round. The plugin counts the first round normally and marks the
     * following ones with this method. The mark is only honoured while the user has a counted request in the current
     * window, so it can never open a flow for free. It must come from the plugin's own state (its loop, the role of
     * the last message) and never from a parameter the browser sends, because it lifts the limit for that request.
     *
     * @param bool $followup True to mark the following requests, false to count them again.
     * @return static
     */
    public function mark_follow_up_of_counted_flow(bool $followup = true): static {
        $this->followupofcountedflow = $followup;
        return $this;
    }

    /**
     * Name of this client in the audit log, which also decides the fields it sends.
     *
     * @return string One of the request_audit::CLIENT_* constants.
     */
    protected function get_client_name(): string {
        if ($this instanceof ai_services_api) {
            return request_audit::CLIENT_AI_SERVICES;
        }
        if ($this instanceof ai_course_api) {
            return request_audit::CLIENT_AI_COURSE;
        }
        return request_audit::CLIENT_OTHER;
    }

    /**
     * Describe a request for the audit log, before it is sent.
     *
     * @param string $method HTTP method, or UPLOAD.
     * @param string $path Endpoint path.
     * @param mixed $payload Data of the request, read only for the user id it is made for.
     * @return request_audit
     */
    private function create_request_audit(string $method, string $path, $payload): request_audit {
        $service = ratelimiter::resolve_service_for_path($path, $this->pluginidentity->get_component())
            ?? $this->pluginidentity->get_component() ?? 'unknown';
        $relateduserid = $this->auditrelateduserid
            ?? request_audit::related_userid(is_array($payload) ? ($payload['userid'] ?? null) : null);

        return new request_audit(
            $this->get_client_name(),
            $service,
            strtoupper($method),
            $path,
            $this->auditcontext,
            $relateduserid
        );
    }

    /**
     * Whether a request of this client to the given path carries the user's timezone.
     *
     * @param string $path Endpoint path, starting with "/".
     * @return bool
     */
    private function sends_timezone(string $path): bool {
        $prefixes = self::TIMEZONE_PATH_PREFIXES[$this->get_client_name()] ?? null;
        if ($prefixes === null) {
            return true;
        }
        foreach ($prefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Download a file from Datacurso API.
     *
     * @param string $endpoint Relative endpoint (starting with "/").
     * @param string $filename The name of the file to download.
     * @param array $filerecord File record options as accepted by create_file_from_url(); defaults to storing in draft user area.
     * @return \stored_file|null The downloaded file.
     * @throws \Exception If the file cannot be created.
     */
    public function download_file($endpoint, $filename, $filerecord = []): ?\stored_file {
        global $USER;

        $baseurl = $this->get_base_url();
        $packageurl = $baseurl . ltrim($endpoint, '/');

        $audit = $this->create_request_audit('GET', '/' . ltrim($endpoint, '/'), []);
        try {
            $this->require_sendable($packageurl);
        } catch (\moodle_exception $e) {
            $audit->refused($e);
            throw $e;
        }

        $userid = $USER->id;
        $draftid = file_get_unused_draft_itemid();

        // Store SCORM package in moodledata draft area directly from URL.
        $context = \context_user::instance($userid);
        $fileinfo = [
            'contextid' => $context->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftid,
            'filepath' => '/',
            'filename' => $filename,
        ];
        $fileinfo = array_merge($fileinfo, $filerecord);
        $options = [];
        $licenseheaders = ['License-Key: ' . $this->licensekey];
        $pluginheaders = $this->get_plugin_headers();
        $options['headers'] = array_merge($licenseheaders, $pluginheaders);

        try {
            $file = $this->fetch_file_from_url($fileinfo, $packageurl, $options);
        } catch (\Throwable $e) {
            $audit->failed($e);
            throw $e;
        }
        // The file storage API only stores the file when the service answered 200.
        $audit->succeeded(200);
        return $file;
    }

    /**
     * Fetch a file from a URL into the file storage.
     *
     * The file is downloaded with the same transport rules as the other requests (see
     * transport_policy): a redirect answer is not followed, so the license key never reaches
     * another host, and only an answer 200 is stored.
     *
     * @param array $fileinfo File record of the file to create.
     * @param string $url URL to fetch the file from.
     * @param array $options Options of the request, such as its headers.
     * @return \stored_file|null
     * @throws \file_exception When the file cannot be fetched or stored.
     */
    protected function fetch_file_from_url(array $fileinfo, string $url, array $options): ?\stored_file {
        $tempfile = make_request_directory() . DIRECTORY_SEPARATOR . 'download';
        $curl = $this->create_curl();
        $curloptions = transport_policy::curl_options(transport_policy::DOWNLOAD_TIMEOUT);
        $curloptions['CURLOPT_HTTPHEADER'] = $options['headers'] ?? [];
        $curloptions['filepath'] = $tempfile;

        $result = $curl->download_one($url, null, $curloptions);
        $httpstatus = (int)($curl->get_info()['http_code'] ?? 0);
        if ($result !== true || $curl->error || $httpstatus !== 200 || !file_exists($tempfile)) {
            debugging('Datacurso download failed: HTTP ' . $httpstatus . ', cURL errno ' . (int)$curl->errno, DEBUG_DEVELOPER);
            throw new \file_exception('storedfileproblem', 'Cannot fetch file from URL');
        }

        return get_file_storage()->create_file_from_pathname($fileinfo, $tempfile);
    }

    /**
     * Refuse a request that must not leave the site: provider disabled, no license key or no HTTPS.
     *
     * @param string $url Absolute URL of the request.
     * @throws \moodle_exception providerdisabled, invalidlicensekey or insecuretransport.
     */
    private function require_sendable(string $url): void {
        self::require_provider_enabled();
        if (empty($this->licensekey)) {
            debugging('Cannot make this request: invalid license key', DEBUG_DEVELOPER);
            throw new \moodle_exception('invalidlicensekey', 'aiprovider_datacurso');
        }
        transport_policy::require_secure_url($url);
    }

    /**
     * Refuse the request when the provider is disabled in Site administration > AI > AI providers.
     *
     * Every AI request goes through here before a connection is opened, so the "Enabled" switch
     * stops all the plugins that use these clients. The shop client (datacurso_api) does not extend
     * this class, so balance and consumption history keep working with the provider disabled.
     *
     * @throws \moodle_exception providerdisabled when the provider is disabled.
     */
    protected static function require_provider_enabled(): void {
        if (!\core\plugininfo\aiprovider::is_plugin_enabled('datacurso')) {
            throw new \moodle_exception('providerdisabled', 'aiprovider_datacurso');
        }
    }

    /**
     * Create the cURL wrapper used for the requests.
     *
     * Seam for tests, so the transport can be replaced without touching the network.
     *
     * @return \curl
     */
    protected function create_curl(): \curl {
        return new \curl();
    }

    /**
     * Generic handler for HTTP calls to Datacurso API.
     *
     * @param string $method HTTP method (GET, POST, PUT, DELETE, UPLOAD).
     * @param string $path   Relative endpoint (starting with "/").
     * @param mixed  $payload Data for request (array, string, or multipart).
     * @param array  $headers Extra headers if needed.
     * @return array|null
     * @throws \Exception
     */
    protected function send_request(string $method, string $path, $payload = [], array $headers = []): ?array {
        return $this->dispatch($method, $path, $payload, $headers, true);
    }

    /**
     * Send a request with every local check, header and identity field, and log it once with its outcome.
     *
     * Shared by the JSON calls (send_request) and the raw calls (request_raw), so both are built,
     * refused, rate limited and audited the same way; only the handling of a successful body differs.
     *
     * @param string $method HTTP method (GET, POST, PUT, DELETE, UPLOAD).
     * @param string $path Relative endpoint.
     * @param mixed $payload Data for request (array, string, or multipart).
     * @param array $headers Extra headers if needed.
     * @param bool $decode True to decode a successful body as JSON, false to return it unchanged.
     * @return array|string|null The decoded body, or the raw body when $decode is false.
     * @throws \Exception
     */
    private function dispatch(string $method, string $path, $payload, array $headers, bool $decode): array|string|null {
        if (!str_starts_with($path, '/')) {
            $path = '/' . $path;
        }

        // Every request is logged once with its outcome; refused means nothing left the site.
        $audit = $this->create_request_audit($method, $path, $payload);
        try {
            $this->require_plain_path($path);
            $this->require_sendable($this->baseurl . $path);
        } catch (\moodle_exception $e) {
            $audit->refused($e);
            throw $e;
        }

        // A user has one counted request in flight per plugin: a second one sent meanwhile is refused here, before
        // the request limit is counted, so it spends nothing and sends nothing. Privacy requests take no turn.
        $userid = $this->get_limited_userid($payload);
        $component = $this->pluginidentity->get_component();
        $privacy = self::is_privacy_path($path);
        try {
            $turn = request_inflight::enter($path, $userid, $component, $this->followupofcountedflow);
        } catch (request_in_progress $e) {
            $audit->refused($e);
            throw $e;
        }

        try {
            // The per-user request limit is counted before anything is sent, so a refusal sends nothing. It reaches
            // the caller as the same rate limit error the service gives when its credit limit is exceeded. A privacy
            // request is never counted.
            $use = request_use::uncounted();
            if (!$privacy) {
                $use = request_limiter::reserve_for_path($path, $userid, null, $component, $this->followupofcountedflow);
            }
            if ($use->resetat > 0) {
                $e = new request_limit_exceeded($use->resetat);
                $audit->refused($e);
                throw $e;
            }

            $httpstatus = 0;
            try {
                $response = $this->perform_request($method, $path, $payload, $headers, $httpstatus);
                $result = $decode ? self::decode_json_body($response) : $response;
            } catch (\Throwable $e) {
                $this->give_back_refused_use($use, $e, $httpstatus);
                $audit->failed($e, $httpstatus);
                throw $e;
            }
            $audit->succeeded($httpstatus);

            return $result;
        } finally {
            $turn?->release();
        }
    }

    /**
     * Give back the use the site counted when the service refused the request before running it: a 429 for the
     * request limit, or a 503 saying that the request limit was unavailable.
     *
     * The service did not count that request, so keeping the use would leave the counter of the site ahead of the one
     * of the service and block the retry of the user. Any other failure keeps the use, because the request may have
     * run (a 503 of an upstream after the model, a timeout after sending); so does a refusal of the limit of this
     * site, which counted nothing.
     *
     * @param request_use $use What the limit counted for the request.
     * @param \Throwable $failure What the request threw.
     * @param int $httpstatus HTTP status of the answer.
     * @return void
     */
    private function give_back_refused_use(request_use $use, \Throwable $failure, int $httpstatus): void {
        $refused = $httpstatus === 429 && $failure instanceof request_limit_exceeded;
        if ($refused || $failure instanceof request_limit_unavailable) {
            request_limiter::refund($use);
        }
    }

    /**
     * User whose requests the request limit counts: the numeric user a consumer plugin names in the payload, else
     * the current user. 0 when there is none (cli, cron), which is not limited.
     *
     * @param mixed $payload Data for request.
     * @return int
     */
    private function get_limited_userid($payload): int {
        global $USER;
        $named = is_array($payload) ? ($payload['userid'] ?? null) : null;
        if (is_numeric($named) && (int) $named > 0) {
            return (int) $named;
        }
        return (int) ($USER->id ?? 0);
    }

    /**
     * Decode the JSON body of a successful answer.
     *
     * @param string $response Body of the answer.
     * @return array|null
     * @throws \moodle_exception jsondecodeerror when the body is not JSON.
     */
    private static function decode_json_body(string $response): ?array {
        $decodedresponse = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            debugging('JSON decode error: ' . json_last_error_msg() . ' (' . strlen($response) . ' bytes)', DEBUG_DEVELOPER);
            throw new \moodle_exception('jsondecodeerror', 'aiprovider_datacurso', '', json_last_error_msg());
        }
        return $decodedresponse;
    }

    /**
     * Send a request that passed the local checks and return the body of a successful answer.
     *
     * Error answers (redirect, empty, cURL error, 403, 426 and any status from 400) raise here, so a
     * caller only ever sees the body of a successful answer, undecoded.
     *
     * @param string $method HTTP method (GET, POST, PUT, DELETE, UPLOAD).
     * @param string $path Relative endpoint, starting with "/".
     * @param mixed $payload Data for request (array, string, or multipart).
     * @param array $headers Extra headers if needed.
     * @param int $httpstatus Set to the HTTP status of the answer, 0 while there is none.
     * @return string Body of the successful answer.
     * @throws \Exception
     */
    private function perform_request(string $method, string $path, $payload, array $headers, int &$httpstatus): string {
        global $USER, $CFG;

        // Resolve the configured service for this path; null when the path is not mapped.
        $serviceid = ratelimiter::resolve_service_for_path($path, $this->pluginidentity->get_component());

        $curl = $this->create_curl();
        $licenseheaders = ['License-Key: ' . $this->licensekey];
        $pluginheaders = $this->get_plugin_headers();
        $baseheaders = array_merge($licenseheaders, $pluginheaders);

        // Forward the configured per-service rate limit to the Python service, which enforces it
        // centrally against the user's accumulated credit consumption within the window. The
        // resolved sub-action determines the look-ahead credit estimate (X-RateLimit-MaxPerAction).
        $actionkey = ratelimiter::resolve_action_key(
            $serviceid,
            $path,
            is_array($payload) ? $payload : []
        );
        if (!self::is_privacy_path($path)) {
            $ratelimiter = new ratelimiter();
            $baseheaders = array_merge($baseheaders, $ratelimiter->get_rate_limit_headers($serviceid, $actionkey));
        }

        $headers = array_merge($baseheaders, $headers);

        // A privacy route runs inside bulk user deletions: it gives up much sooner than a generation does.
        $options = (self::is_privacy_path($path)
            ? transport_policy::curl_options(transport_policy::PRIVACY_TIMEOUT, transport_policy::PRIVACY_CONNECT_TIMEOUT)
            : transport_policy::curl_options(transport_policy::AI_SERVICES_TIMEOUT)) + [
            'CURLOPT_RETURNTRANSFER' => true,
            'CURLOPT_HTTPHEADER' => $headers,
        ];

        $url = $this->baseurl . $path;
        $response = null;

        // The services key per-user accounting and rate limits by userid, so it must be a stable,
        // non-empty value per person and site; the raw Moodle id never leaves the site. The
        // default wins over the caller's value, so a numeric userid handed by a consumer plugin
        // is pseudonymised here and a pseudonym it already derived is kept as is.
        $defaultpayload = [
            'site_id' => self::get_site_uuid(),
            'userid' => outbound_privacy::pseudonymise_userid_value($payload['userid'] ?? $USER->id),
            'lang' => $payload['lang'] ?? current_language(),
            'site_url' => $CFG->wwwroot,
        ];
        // The timezone only goes to the routes that use it.
        if ($this->sends_timezone($path)) {
            $defaultpayload['timezone'] = \core_date::get_user_timezone();
        }
        if (!$this->adds_identity_fields($path)) {
            $defaultpayload = [];
        }
        switch (strtoupper($method)) {
            case 'GET':
                $response = $curl->get($url, $payload, $options);
                break;
            case 'POST':
                $payload = array_merge($payload, $defaultpayload);
                $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
                $options['CURLOPT_HTTPHEADER'] = array_merge($options['CURLOPT_HTTPHEADER'], $this->get_body_headers($path, $json));
                $response = $curl->post($url, $json, $options);
                break;
            case 'PUT':
                $payload = array_merge($payload, $defaultpayload);
                $response = $curl->put($url, $payload, $options);
                break;
            case 'DELETE':
                $response = $curl->delete($url, $payload, $options);
                break;
            case 'UPLOAD':
                $payload = array_merge($payload, $defaultpayload);
                $response = $curl->post($url, $payload, $options);
                break;
            default:
                throw new \coding_exception('Invalid HTTP method: ' . $method);
        }
        $httpstatus = (int)($curl->get_info()['http_code'] ?? 0);

        if (transport_policy::is_redirect($httpstatus)) {
            // A redirect is never followed: it would hand the license key and the payload to another host.
            debugging("Redirect answer {$httpstatus} from Datacurso API was not followed", DEBUG_DEVELOPER);
            throw new \moodle_exception('httperror', 'aiprovider_datacurso', '', $httpstatus);
        }

        if (!$response) {
            debugging('Empty response from Datacurso API', DEBUG_DEVELOPER);
            throw new \moodle_exception('emptyresponse', 'aiprovider_datacurso');
        }

        if ($curl->error) {
            // The raw libcurl text may contain hostnames: keep it for developers only.
            debugging('cURL error errno ' . $curl->errno . ' (' . $curl->error . ')', DEBUG_DEVELOPER);
            throw new \moodle_exception('curlerror', 'aiprovider_datacurso', '', (int)$curl->errno);
        }

        $httpcode = $httpstatus;
        if ($httpcode == 429) {
            $refusal = service_refusal::from_too_many_requests($response);
            if ($refusal !== null) {
                throw $refusal;
            }
        }

        if ($httpcode == 403) {
            $decodedresponse = json_decode($response, true);
            $detail = $decodedresponse['detail'] ?? '';
            if ($detail === 'rate_limit_exceeded') {
                $rawresetat = $decodedresponse['reset_at'] ?? 0;
                $resetat = service_refusal::bounded_reset_at($rawresetat);
                debugging('Rate limit exceeded for this service', DEBUG_DEVELOPER);
                if ($resetat > 0) {
                    throw new request_limit_exceeded($resetat);
                }
                throw new \moodle_exception('error_ratelimit_exceeded', 'aiprovider_datacurso', '', '');
            }
            if ($detail === 'tokens_not_sufficient') {
                debugging('Not enough tokens to make this request', DEBUG_DEVELOPER);
                throw new \moodle_exception('notenoughtokens', 'aiprovider_datacurso');
            }
            if ($detail === 'license_not_allowed') {
                debugging('License not allowed to make this request', DEBUG_DEVELOPER);
                throw new \moodle_exception('license_not_allowed', 'aiprovider_datacurso');
            }
            if ($detail === 'site_not_allowed') {
                debugging('License not bound to this site', DEBUG_DEVELOPER);
                throw new \moodle_exception('site_not_allowed', 'aiprovider_datacurso');
            }
            if ($detail === 'subscription_inactive') {
                debugging('Subscription of the license is not active', DEBUG_DEVELOPER);
                throw new \moodle_exception('subscription_inactive', 'aiprovider_datacurso');
            }

            debugging('Unknown error from Datacurso API', DEBUG_DEVELOPER);
            throw new \moodle_exception('forbidden', 'aiprovider_datacurso');
        }

        if ($httpcode == 426) {
            $upgrade = new upgrade_required_response($response);
            throw $upgrade->to_exception();
        }

        if ($httpcode == 503 && service_refusal::is_limit_unavailable($response)) {
            debugging('The request limit of the service is unavailable', DEBUG_DEVELOPER);
            throw new request_limit_unavailable();
        }

        if ($httpcode >= 400) {
            // Never log the body: it may contain upstream internals. Log its size instead.
            debugging("HTTP error {$httpcode} from Datacurso API (" . strlen($response) . ' bytes)', DEBUG_DEVELOPER);
            throw new \moodle_exception('httperror', 'aiprovider_datacurso', '', $httpcode);
        }

        return (string) $response;
    }

    /**
     * Refuse a path with dot segments: the URL that is really requested could be another route than the one it names,
     * for example one that no limit holds back.
     *
     * @param string $path Relative endpoint.
     * @throws \moodle_exception invalidrequestpath when the path has a `.` or `..` segment.
     */
    private function require_plain_path(string $path): void {
        if (privacy_routes::has_dot_segment($path)) {
            throw new \moodle_exception('invalidrequestpath', 'aiprovider_datacurso');
        }
    }

    /**
     * Whether the site, user, language and timezone fields are added to the body of a request to a path.
     *
     * True for every route. A client whose body is signed byte for byte, and fixed by its contract, turns it off.
     *
     * @param string $path Relative endpoint.
     * @return bool
     */
    protected function adds_identity_fields(string $path): bool {
        return true;
    }

    /**
     * Headers that depend on the exact body of a POST request, such as its signature.
     *
     * @param string $path Relative endpoint.
     * @param string $body Exact bytes of the body that is sent.
     * @return string[] Header lines, none by default.
     */
    protected function get_body_headers(string $path, string $body): array {
        return [];
    }

    /**
     * Standard JSON API call.
     *
     * @param string $method HTTP method (GET, POST, PUT, DELETE, UPLOAD).
     * @param string $path   Relative endpoint. Example: '/create-course'.
     * @param array $body Data for request.
     * @return array|null
     * @throws \Exception
     */
    public function request(string $method, string $path, array $body = []): ?array {
        $headers = ['Content-Type: application/json'];
        return $this->send_request($method, $path, $body, $headers);
    }

    /**
     * JSON API call whose successful answer is returned as is, for routes that answer a binary body.
     *
     * The request is the one request() sends: same headers (license, plugin, rate limit), same site,
     * pseudonymised user, language and timezone fields, same checks before sending, timeouts and audit
     * log. Error answers raise the same exceptions as request(), because they are JSON error bodies.
     * Only the body of a successful answer is not decoded, so audio or other binary content (for
     * example the audio/mpeg of POST /jedomi/v1/audio/speech) comes back byte for byte.
     *
     * @param string $method HTTP method (GET, POST, PUT, DELETE).
     * @param string $path Relative endpoint. Example: '/jedomi/v1/audio/speech'.
     * @param array $body Data for request.
     * @return string Body of the successful answer, unchanged.
     * @throws \Exception
     */
    public function request_raw(string $method, string $path, array $body = []): string {
        $headers = ['Content-Type: application/json'];
        return $this->dispatch($method, $path, $body, $headers, false);
    }

    /**
     * Upload a file using multipart/form-data.
     *
     * Takes a stored_file because that is what callers hold: Moodle keeps files in
     * the file storage API, not on disk. The temporary copy needed by cURL is made
     * and removed here so no caller has to manage it.
     *
     * @param string $path Relative endpoint. Example: '/upload-file'.
     * @param \stored_file $file File to upload, from the Moodle file storage API.
     * @param array $extraparams Extra POST parameters to include in the upload request.
     * @return array|null Decoded response from the API.
     * @throws \coding_exception If the temporary copy cannot be created.
     * @throws \Exception If the request fails.
     */
    public function upload_file(
        string $path,
        \stored_file $file,
        array $extraparams = []
    ): ?array {
        // Create a temporary copy of the file content on disk.
        $filepath = $file->copy_content_to_temp();
        $filename = $file->get_filename();
        $mimetype = $file->get_mimetype();

        if (!$filepath || !file_exists($filepath)) {
            throw new \coding_exception('Temporary file could not be created for upload.');
        }

        try {
            $postdata = array_merge($extraparams, [
                'file' => new \CURLFile($filepath, $mimetype, $filename),
            ]);

            return $this->send_request('UPLOAD', $path, $postdata);
        } finally {
            // Always clean up the temporary file, including when the request throws.
            if (file_exists($filepath)) {
                @unlink($filepath);
            }
        }
    }

    /**
     * Check if the license is for European Union.
     *
     * The answer is resolved once and kept, because it is a property of the licence and not of
     * the request. See license_region for what that means when the shop cannot be reached.
     *
     * @return bool
     * @throws \moodle_exception When the region is not known yet and the shop cannot be asked.
     */
    public function is_for_ue(): bool {
        return license_region::is_european();
    }
}
