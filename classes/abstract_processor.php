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

namespace aiprovider_datacurso;

use aiprovider_datacurso\httpclient\datacurso_api_base;
use aiprovider_datacurso\local\outbound_privacy;
use aiprovider_datacurso\local\request_audit;
use aiprovider_datacurso\local\request_in_progress;
use aiprovider_datacurso\local\request_inflight;
use aiprovider_datacurso\local\request_limiter;
use aiprovider_datacurso\local\request_use;
use aiprovider_datacurso\local\service_refusal;
use aiprovider_datacurso\local\transport_policy;
use core\http_client;
use core_ai\process_base;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use GuzzleHttp\Psr7\Uri;

/**
 * Abstract base class for Datacurso AI provider processors.
 *
 * Defines the common structure for sending requests and handling responses
 * from the external AI service.
 *
 * @package    aiprovider_datacurso
 * @copyright  Josue
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class abstract_processor extends process_base {
    /** @var UriInterface|null Endpoint resolved for this processor instance, see resolve_endpoint(). */
    private ?UriInterface $resolvedendpoint = null;

    /** @var string Error code of the last error answer, recorded in the audit log. */
    private string $apierrorcode = 'httperror';

    /** @var request_use|null What the request limit counted for the request being sent, see handle_api_error(). */
    private ?request_use $requestuse = null;

    /**
     * Returns the endpoint of the specific AI service.
     *
     * @return UriInterface
     */
    abstract protected function get_endpoint(): UriInterface;

    /**
     * Resolves the endpoint once per processor instance.
     *
     * Subclasses keep overriding get_endpoint(); resolving it may hit the network (license
     * check), so every call site in the request flow must go through this cached accessor.
     *
     * @return UriInterface
     */
    protected function resolve_endpoint(): UriInterface {
        return $this->resolvedendpoint ??= $this->get_endpoint();
    }

    /**
     * Builds the JSON body to be sent to the AI service.
     *
     * @param string $userid ID of the user making the request.
     * @return array Data structure to be sent as JSON.
     */
    abstract protected function build_request_body(string $userid): array;

    /**
     * Creates the HTTP Request object ready to be sent to the AI service.
     *
     * @param string $userid ID of the user.
     * @return RequestInterface HTTP request object.
     */
    abstract protected function create_request_object(string $userid): RequestInterface;

    /**
     * Handles a successful response from the AI service.
     *
     * @param ResponseInterface $response HTTP response.
     * @return array Structured data with the processed information.
     */
    abstract protected function handle_api_success(ResponseInterface $response): array;

    /**
     * Retrieves the system instruction defined for the current action.
     *
     * @return string System instruction text.
     */
    protected function get_system_instruction(): string {
        return $this->action::get_system_instruction();
    }

    /**
     * Describe a request of this action for the audit log, in the context of the action.
     *
     * @param string $method HTTP method.
     * @param string $endpoint Endpoint path; its query string is dropped.
     * @param string|null $serviceid Service the request belongs to, the provider itself when null.
     * @return request_audit
     */
    protected function create_request_audit(string $method, string $endpoint, ?string $serviceid = null): request_audit {
        $context = \context::instance_by_id((int) $this->action->get_configuration('contextid'), IGNORE_MISSING) ?: null;
        return new request_audit(
            request_audit::CLIENT_CORE_AI,
            $serviceid ?? 'aiprovider_datacurso',
            $method,
            $endpoint,
            $context,
            request_audit::related_userid($this->action->get_configuration('userid'))
        );
    }

    /**
     * Executes the HTTP request to the external Datacurso AI service.
     *
     * @return array Processed response data, either success or error.
     */
    #[\Override]
    protected function query_ai_api(): array {
        global $USER;

        $licensekey = (string) get_config('aiprovider_datacurso', 'licensekey');
        // The single outbound path of the processors: the body builders receive the site-scoped
        // pseudonym of the user, so the raw Moodle id never reaches the AI service.
        $userid = outbound_privacy::pseudonymise_userid_value($this->action->get_configuration('userid') ?? $USER->id);

        // Forward the per-service rate-limit config so plugins-ai-server enforces the credit limit
        // for the provider's own actions (text/summary/image) and accumulates the window counter.
        // Returns an empty array when the limit is disabled for this service.
        $path = $this->resolve_endpoint()->getPath();
        $serviceid = \aiprovider_datacurso\local\ratelimiter::resolve_service_for_path($path);
        // Resolve the sub-action (text vs image) so the look-ahead credit estimate is correct.
        $actionkey = \aiprovider_datacurso\local\ratelimiter::resolve_action_key($serviceid, $path);
        $ratelimitheaders = (new \aiprovider_datacurso\local\ratelimiter())
            ->get_rate_limit_header_map($serviceid, $actionkey);
        $audit = $this->create_request_audit('POST', $path, $serviceid);

        try {
            transport_policy::require_secure_url((string) $this->resolve_endpoint());
        } catch (\moodle_exception $e) {
            $audit->refused($e);
            return [
                'success' => false,
                'errorcode' => 500,
                'errormessage' => get_string('insecuretransport', 'aiprovider_datacurso'),
            ];
        }

        // A user has one counted request in flight: a second one sent meanwhile is refused before the request limit
        // is counted, so it spends nothing and nothing leaves Moodle.
        $limiteduserid = (int) ($this->action->get_configuration('userid') ?? $USER->id);
        try {
            $turn = request_inflight::enter($path, $limiteduserid);
        } catch (request_in_progress $e) {
            $audit->refused($e);
            $this->apierrorcode = $e->errorcode;
            return [
                'success' => false,
                'errorcode' => 403,
                'errormessage' => $e->getMessage(),
            ];
        }

        try {
            return $this->send_counted_request($path, $limiteduserid, $userid, $licensekey, $ratelimitheaders, $audit);
        } finally {
            $turn?->release();
        }
    }

    /**
     * Count the request against the request limit and, when it is allowed, send it to the AI service.
     *
     * @param string $path Path of the endpoint.
     * @param int $limiteduserid Moodle user the request limit counts.
     * @param mixed $userid Pseudonym of the user sent to the service.
     * @param string $licensekey License key.
     * @param array $ratelimitheaders Credit limit headers for the service.
     * @param request_audit $audit Audit record of the request.
     * @return array Processed response data, either success or error.
     */
    private function send_counted_request(
        string $path,
        int $limiteduserid,
        mixed $userid,
        string $licensekey,
        array $ratelimitheaders,
        request_audit $audit
    ): array {
        $client = \core\di::get(http_client::class);

        // The per-user request limit is counted here, before anything is sent: a refusal reaches the caller as the
        // same rate limit error the service gives, and nothing leaves Moodle.
        $this->requestuse = request_limiter::reserve_for_path($path, $limiteduserid);
        $resetat = $this->requestuse->resetat;
        if ($resetat > 0) {
            $message = request_limiter::get_refusal_message($resetat);
            $audit->refused(new \moodle_exception('error_ratelimit_exceeded', 'aiprovider_datacurso'));
            $this->apierrorcode = 'error_ratelimit_exceeded';
            return [
                'success' => false,
                'errorcode' => 403,
                'errormessage' => $message,
            ];
        }

        try {
            // Verified HTTPS, no redirect (it would hand the license key to another host) and a total timeout.
            $response = $client->post(
                $this->resolve_endpoint(),
                transport_policy::guzzle_options(transport_policy::AI_SERVICES_TIMEOUT) + [
                    RequestOptions::HEADERS => array_merge(
                        [
                            'Content-Type' => 'application/json',
                            'License-Key' => $licensekey,
                        ],
                        $this->get_site_headers(),
                        $ratelimitheaders
                    ),
                    RequestOptions::JSON => $this->build_request_body($userid),
                    RequestOptions::HTTP_ERRORS => false,
                ]
            );
        } catch (TransferException $e) {
            $audit->failed($e);
            // The transport message may contain hostnames or internal details: keep it for developers only.
            debugging('Datacurso AI transport error: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return [
                'success' => false,
                'errorcode' => (int)($e->getCode() ?: 500),
                'errormessage' => get_string('serviceunavailable', 'aiprovider_datacurso'),
            ];
        }

        $status = (int)$response->getStatusCode();

        if ($status === 200) {
            $audit->succeeded($status);
            return $this->handle_api_success($response);
        }

        $this->apierrorcode = 'httperror';
        $result = $this->handle_api_error($response);
        $audit->failed($this->apierrorcode, $status);
        return $result;
    }

    /**
     * Headers that tell the service which site makes the request.
     *
     * The text and image routes forward their body to the model, so the site travels in headers, which the plugins
     * service reads (`X-Site-Id` and `X-Site-Url`) to find the limits the site registered.
     *
     * @return array<string, string>
     */
    private function get_site_headers(): array {
        global $CFG;
        return [
            'X-Site-Id' => datacurso_api_base::get_site_uuid(),
            'X-Site-Url' => $CFG->wwwroot,
        ];
    }

    /**
     * Give back the use the site counted for the request being sent, when the service refused it.
     *
     * @return void
     */
    private function give_back_refused_use(): void {
        if ($this->requestuse !== null) {
            request_limiter::refund($this->requestuse);
        }
    }

    /**
     * Handles error responses returned by the AI service.
     *
     * @param ResponseInterface $response HTTP response from the service.
     * @return array Structured error data.
     */
    protected function handle_api_error(ResponseInterface $response): array {
        $status = (int)$response->getStatusCode();
        $body = $response->getBody()->getContents();

        $decoded = !empty($body) ? json_decode($body) : null;

        // The service refuses with 429 when the user reached its request limit or has a request running: the same
        // messages and error codes as the limit counted on this site (a 403 here, like those).
        $refusal = $status === 429 ? service_refusal::from_too_many_requests((string) $body) : null;
        if ($refusal !== null) {
            $this->give_back_refused_use();
            $this->apierrorcode = $refusal->errorcode;
            return [
                'success' => false,
                'errorcode' => 403,
                'errormessage' => $refusal->getMessage(),
            ];
        }

        // A 503 that says the request limit was unavailable is a refusal before any work: the use comes back, and the
        // user sees the generic HTTP error below. Any other 503 may come after the model ran and keeps the use.
        if ($status === 503 && service_refusal::is_limit_unavailable((string) $body)) {
            $this->give_back_refused_use();
        }

        // Actionable 403 rejections (same handling as datacurso_api_base for the other plugins):
        // rate limit exceeded (with the retry time), credits exhausted and license not allowed.
        if ($status === 403 && isset($decoded->detail)) {
            $actionable = null;
            if ($decoded->detail === 'rate_limit_exceeded') {
                $rawresetat = $decoded->reset_at ?? 0;
                $resetat = \aiprovider_datacurso\local\service_refusal::bounded_reset_at($rawresetat);
                $retryat = $resetat > 0
                    ? userdate($resetat, get_string('strftimedatetime', 'langconfig'))
                    : '';
                $actionable = get_string('error_ratelimit_exceeded', 'aiprovider_datacurso', $retryat);
                $this->apierrorcode = 'error_ratelimit_exceeded';
            } else if ($decoded->detail === 'tokens_not_sufficient') {
                $actionable = get_string('notenoughtokens', 'aiprovider_datacurso');
                $this->apierrorcode = 'notenoughtokens';
            } else if ($decoded->detail === 'license_not_allowed') {
                $actionable = get_string('license_not_allowed', 'aiprovider_datacurso');
                $this->apierrorcode = 'license_not_allowed';
            } else if ($decoded->detail === 'site_not_allowed') {
                $actionable = get_string('site_not_allowed', 'aiprovider_datacurso');
                $this->apierrorcode = 'site_not_allowed';
            } else if ($decoded->detail === 'subscription_inactive') {
                $actionable = get_string('subscription_inactive', 'aiprovider_datacurso');
                $this->apierrorcode = 'subscription_inactive';
            }
            if ($actionable !== null) {
                return [
                    'success' => false,
                    'errorcode' => 403,
                    'errormessage' => $actionable,
                ];
            }
        }

        // Never echo the upstream body to the end user: core_ai shows errormessage in the browser and
        // persists it. Nor to the logs: the body may carry the prompt or upstream internals, so the
        // developer debugging output gets the status and the body size only (as datacurso_api_base).
        $status = $status ?: 500;
        debugging(
            'Datacurso AI service returned HTTP ' . $status . ' (' . strlen((string) $body) . ' bytes)',
            DEBUG_DEVELOPER
        );

        return [
            'success' => false,
            'errorcode' => $status,
            'errormessage' => get_string('httperror', 'aiprovider_datacurso', $status),
        ];
    }
}
