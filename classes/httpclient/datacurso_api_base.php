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

use aiprovider_datacurso\local\license_region;
use aiprovider_datacurso\local\outbound_privacy;
use aiprovider_datacurso\local\provider_status;
use aiprovider_datacurso\local\ratelimiter;
use aiprovider_datacurso\local\request_audit;
use aiprovider_datacurso\local\request_signer;
use aiprovider_datacurso\local\privacy_routes;
use aiprovider_datacurso\local\service_refusal;
use aiprovider_datacurso\local\site_config_secret;
use aiprovider_datacurso\local\site_licence;
use aiprovider_datacurso\local\tenant_resolver;
use aiprovider_datacurso\local\transport_policy;

defined('MOODLE_INTERNAL') || die();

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
     * Identity fields each client never sends; a client not listed leaves it to the component list below.
     *
     * No answer of the AI services depends on a timezone, and none of their schemas asks for it. The site URL is only
     * read by their license check, see get_omitted_identity_fields(). The course service uses both when it generates
     * content.
     */
    private const CLIENT_OMITTED_IDENTITY_FIELDS = [
        request_audit::CLIENT_AI_SERVICES => ['timezone'],
    ];

    /**
     * Identity fields each component leaves out of its requests; a component not listed sends them all.
     *
     * Smart Rules AI runs from scheduled tasks and needs neither the site URL nor a timezone: the site id, the
     * pseudonym and the language are enough.
     */
    private const OMITTED_IDENTITY_FIELDS = [
        'local_coursedynamicrules' => ['site_url', 'timezone'],
    ];

    /** @var bool True when the body of the requests travels exactly as the caller gave it. */
    private bool $bodyasgiven = false;

    /** @var string $baseurl The base URL for Datacurso API requests */
    protected $baseurl;

    /** @var string|null $licensekey The license key obtained from Datacurso SHOP */
    protected $licensekey;

    /** @var int|null $tenantid Current tenant id */
    protected $tenantid;

    /** @var plugin_identity Says which plugin makes the requests, and its release. */
    protected $pluginidentity;

    /** @var \context|null Context the requests are logged in; the system context when null. */
    protected $auditcontext = null;

    /** @var int|null User the requests are made for, when the consumer plugin names one. */
    protected $auditrelateduserid = null;

    /** @var string|null Service the requests declare in X-Service-Id, when the plugin names one. */
    private ?string $serviceid = null;

    /** @var string|null Request the following requests are a tool round of (X-Follow-Up-Of). */
    private ?string $followupof = null;

    /** @var array{requestid: string, serviceid: string|null}|null The last request this client sent. */
    private ?array $lastrequest = null;

    /**
     * Constructor.
     *
     * @param string $baseurl The base URL for Datacurso API requests.
     * @param string|null $licensekey The license key obtained from Datacurso SHOP.
     * @param int|null $tenantid Tenant id to use.
     * @param string|null $callercomponent Frankenstyle name of the plugin that makes the requests, for example
     *        "local_coursegen". Left null, no X-Plugin-* header is sent (see plugin_identity).
     */
    public function __construct(
        string $baseurl,
        ?string $licensekey = null,
        ?int $tenantid = null,
        ?string $callercomponent = null
    ) {
        global $USER;

        $resolvedtenantid = $tenantid ?? tenant_resolver::get_tenant_id((int) $USER->id);
        $this->baseurl = $baseurl;
        $this->licensekey = $licensekey ?? site_licence::get((int) $resolvedtenantid);
        $this->tenantid = (int)$resolvedtenantid;
        $this->pluginidentity = new plugin_identity($callercomponent);
    }

    /**
     * Make the following requests for a tenant, keeping the license and the address the client was built with.
     *
     * The privacy requests of a user are sent for the tenant of the user with every license that may hold data of
     * theirs, so the switch of the provider that applies, and the tenant named in the body, are the user's.
     *
     * @param int $tenantid Tenant id.
     * @return static
     */
    public function on_behalf_of_tenant(int $tenantid): static {
        $this->tenantid = $tenantid;
        return $this;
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
     * Declare, in X-Service-Id, the service the requests of this client are made for.
     *
     * @param string|null $serviceid Service id, null to send none.
     * @return static
     */
    public function set_service_id(?string $serviceid): static {
        $this->serviceid = self::is_safe_id($serviceid) ? $serviceid : null;
        return $this;
    }

    /**
     * The last request this client sent, so a later round of the same flow can follow it.
     *
     * @return array{requestid: string, serviceid: string|null}|null Id the request carried in X-Request-Id (the jti of
     *         its token when signed) and the service it declared; null before any request.
     */
    public function get_last_request(): ?array {
        return $this->lastrequest;
    }

    /**
     * Say that the next requests of this client are tool rounds of a flow whose first request was already counted.
     *
     * Each round keeps its own token and sends X-Follow-Up-Of with the id of the FIRST request and the same
     * X-Service-Id. The services decide whether the mark is honoured: it never opens a flow for free. It must come from
     * the server side of the plugin (its loop), never from a parameter of the browser.
     *
     * @param array|null $first What {@see get_last_request()} returned for the
     *        first request of the flow; null to count the following requests again.
     * @return static
     */
    public function mark_follow_up_of(?array $first): static {
        $this->followupof = null;
        if ($first !== null && self::is_safe_id($first['requestid'] ?? null)) {
            $this->followupof = $first['requestid'];
            if (self::is_safe_id($first['serviceid'] ?? null)) {
                $this->serviceid = $first['serviceid'];
            }
        }
        return $this;
    }

    /**
     * Whether a value can travel in a header as an identifier: short, letters, digits and . _ - only.
     *
     * @param mixed $value Value to check.
     * @return bool
     */
    private static function is_safe_id(mixed $value): bool {
        return is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $value) === 1;
    }

    /**
     * Send the body of the next requests exactly as given, without the identity fields.
     *
     * For routes whose body is fixed by their contract, such as the privacy routes of the token manager. The request
     * keeps its headers and signature.
     *
     * @return static
     */
    public function send_bodies_as_given(): static {
        $this->bodyasgiven = true;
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
     * The identity fields a request to a path must not carry, because of its route, its client or its component.
     *
     * A privacy route needs the site id and the pseudonym only, whoever calls it. The AI services get the site URL only
     * while the site has not registered its signing secret: their license check binds a free license by the URL the
     * site registered, and without one it could only match the site id.
     *
     * @param string $path Endpoint path, starting with "/".
     * @return string[] Field names.
     */
    private function get_omitted_identity_fields(string $path): array {
        $privacy = self::is_privacy_path($path) ? ['site_url', 'timezone'] : [];
        $client = self::CLIENT_OMITTED_IDENTITY_FIELDS[$this->get_client_name()] ?? [];
        $component = self::OMITTED_IDENTITY_FIELDS[$this->pluginidentity->get_component() ?? ''] ?? [];
        return array_merge($privacy, $client, $component, $this->get_registered_omissions());
    }

    /**
     * The fields the AI services no longer need once the site has registered its signing secret for this license.
     *
     * @return string[] Field names.
     */
    private function get_registered_omissions(): array {
        if ($this->get_client_name() !== request_audit::CLIENT_AI_SERVICES) {
            return [];
        }
        if (!site_config_secret::is_registered((string) $this->licensekey)) {
            return [];
        }
        return ['site_url'];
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
     * @throws \moodle_exception providerdisabled, providerdisabled_tenant, invalidlicensekey or insecuretransport.
     */
    private function require_sendable(string $url): void {
        $this->require_provider_enabled();
        if (empty($this->licensekey)) {
            debugging('Cannot make this request: invalid license key', DEBUG_DEVELOPER);
            throw new \moodle_exception('invalidlicensekey', 'aiprovider_datacurso');
        }
        transport_policy::require_secure_url($url);
    }

    /**
     * Refuse the request when the provider is switched off, for the site or for the tenant of the client.
     *
     * Every AI request, upload and download goes through here before a connection is opened, so the
     * "Enabled" switch of Site administration > AI > AI providers stops all the plugins that use these
     * clients, and on Moodle Workplace a tenant that switched the provider off stops the requests of its
     * users. The shop client (datacurso_api) does not extend this class, so balance and consumption
     * history keep working with the provider disabled.
     *
     * @throws \moodle_exception providerdisabled or providerdisabled_tenant when the provider is disabled.
     */
    protected function require_provider_enabled(): void {
        provider_status::require_enabled((int) $this->tenantid);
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
     * refused, signed and audited the same way; only the handling of a successful body differs.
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

        // The request limit is held by the services (one counter, reserved before the generation starts): this
        // site only sends the request, signed (see perform_request) and with the limits of the site.
        $httpstatus = 0;
        try {
            $response = $this->perform_request($method, $path, $payload, $headers, $httpstatus);
            $result = $decode ? self::decode_json_body($response) : $response;
        } catch (\Throwable $e) {
            $audit->failed($e, $httpstatus);
            throw $e;
        }
        $audit->succeeded($httpstatus);

        return $result;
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
        $ratelimit = [];
        if (!self::is_privacy_path($path)) {
            $ratelimit = (new ratelimiter((int) $this->tenantid))->get_rate_limit_header_map($serviceid, $actionkey);
            foreach ($ratelimit as $name => $value) {
                $baseheaders[] = $name . ': ' . $value;
            }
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
            'tenant_id' => (string)$this->tenantid,
            'site_url' => $CFG->wwwroot,
            'timezone' => \core_date::get_user_timezone(),
        ];
        if ($this->bodyasgiven || !$this->adds_identity_fields($path)) {
            $defaultpayload = [];
        }
        // What this request must not send is removed from the body, whoever put it there.
        $omittedfields = $this->get_omitted_identity_fields($path);
        $omitted = array_flip($omittedfields);
        $defaultpayload = array_diff_key($defaultpayload, $omitted);
        // Every request is signed over what is really sent (see request_signer): the body is the exact JSON of a
        // POST; the query is the one cURL appends to a GET; the body of a PUT is JSON too; a multipart
        // upload is not known byte for byte before cURL builds it, so it is signed as empty (the services accept that only
        // for multipart/form-data), as is a DELETE, which sends no body.
        switch (strtoupper($method)) {
            case 'GET':
                $query = empty($payload) ? '' : ((str_contains($url, '?') ? '&' : '?') . http_build_query($payload, '', '&'));
                $options['CURLOPT_HTTPHEADER'] = array_merge(
                    $options['CURLOPT_HTTPHEADER'],
                    $this->get_signature_headers('GET', $url . $query, '', $payload, $ratelimit)
                );
                $response = $curl->get($url, $payload, $options);
                break;
            case 'POST':
                $payload = array_merge(array_diff_key($payload, $omitted), $defaultpayload);
                $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
                $options['CURLOPT_HTTPHEADER'] = array_merge(
                    $options['CURLOPT_HTTPHEADER'],
                    $this->get_body_headers($path, $json),
                    $this->get_signature_headers('POST', $url, $json, $payload, $ratelimit)
                );
                $response = $curl->post($url, $json, $options);
                break;
            case 'PUT':
                // Sent as JSON, like a POST, so the token signs the real bytes of the body.
                $payload = array_merge(array_diff_key($payload, $omitted), $defaultpayload);
                $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
                $options['CURLOPT_HTTPHEADER'] = array_merge(
                    $options['CURLOPT_HTTPHEADER'],
                    $this->get_signature_headers('PUT', $url, $json, $payload, $ratelimit)
                );
                $response = $curl->put($url, $json, $options);
                break;
            case 'DELETE':
                $options['CURLOPT_HTTPHEADER'] = array_merge(
                    $options['CURLOPT_HTTPHEADER'],
                    $this->get_signature_headers('DELETE', $url, '', $payload, $ratelimit)
                );
                $response = $curl->delete($url, $payload, $options);
                break;
            case 'UPLOAD':
                $payload = array_merge(array_diff_key($payload, $omitted), $defaultpayload);
                $options['CURLOPT_HTTPHEADER'] = array_merge(
                    $options['CURLOPT_HTTPHEADER'],
                    $this->get_signature_headers('UPLOAD', $url, '', $payload, $ratelimit)
                );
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

        if ($httpcode == 401) {
            $refusal = service_refusal::from_unauthorized($response);
            if ($refusal !== null) {
                debugging('The signature of the request was not accepted', DEBUG_DEVELOPER);
                throw $refusal;
            }
        }

        if ($httpcode == 403) {
            $decodedresponse = json_decode($response, true);
            $detail = $decodedresponse['detail'] ?? '';
            if ($detail === service_refusal::REASON_CREDIT_LIMIT) {
                debugging('Rate limit exceeded for this service', DEBUG_DEVELOPER);
                throw service_refusal::from_credit_limit($response);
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

        if ($httpcode == 503) {
            $refusal = service_refusal::from_unavailable($response);
            if ($refusal !== null) {
                debugging('The request limit of the service is unavailable', DEBUG_DEVELOPER);
                throw $refusal;
            }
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
     * Whether the requests to a path carry the signature of the site (`X-Datacurso-Token`).
     *
     * True for every route. The registration of the site configuration is signed with its own HMAC and turns it off.
     *
     * @param string $path Path of the URL called, with the prefix of the base URL when it has one.
     * @return bool
     */
    protected function signs_requests(string $path): bool {
        return true;
    }

    /**
     * Header lines that identify and sign a request (see {@see request_signer}).
     *
     * @param string $method HTTP method, UPLOAD for a multipart upload (sent as POST).
     * @param string $url Absolute URL that is called, with the query string cURL appends.
     * @param string $body Exact bytes of the body that is sent, empty when none is known.
     * @param mixed $payload Data of the request, read only for the user it names.
     * @param array $ratelimit Credit limit headers sent with the request, name => value.
     * @return string[] Header lines.
     */
    private function get_signature_headers(string $method, string $url, string $body, $payload, array $ratelimit): array {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);
        $headers = request_signer::headers(
            (string) $this->licensekey,
            $this->pluginidentity->get_component() ?? 'aiprovider_datacurso',
            $method === 'UPLOAD' ? 'POST' : $method,
            $path . ($query ? '?' . $query : ''),
            $body,
            is_array($payload) ? (string) ($payload['userid'] ?? '') : '',
            $ratelimit,
            null,
            (string) $this->serviceid,
            (string) $this->followupof
        );
        if (!$this->signs_requests($path)) {
            unset($headers[request_signer::HEADER_TOKEN]);
        }
        $this->lastrequest = ['requestid' => $headers[request_signer::HEADER_REQUEST_ID], 'serviceid' => $this->serviceid];
        if ($this->serviceid !== null) {
            $headers[request_signer::HEADER_SERVICE_ID] = $this->serviceid;
        }
        if ($this->followupof !== null) {
            $headers[request_signer::HEADER_FOLLOW_UP] = $this->followupof;
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        return $lines;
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
        return self::is_license_for_ue($this->licensekey, $this->tenantid);
    }

    /**
     * Check if a given license (optionally scoped to tenant) is for EU.
     *
     * The region is resolved once per tenant and kept, see license_region.
     *
     * @param string|null $licensekey Explicit license key; defaults to the licence of the tenant.
     * @param int|null $tenantid Tenant to answer for; defaults to the tenant of the current user.
     * @return bool
     * @throws \moodle_exception When the region is not known yet and the shop cannot be asked.
     */
    public static function is_license_for_ue(?string $licensekey = null, ?int $tenantid = null): bool {
        return license_region::is_european($tenantid, $licensekey);
    }
}
