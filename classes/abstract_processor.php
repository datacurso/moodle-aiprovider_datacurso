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
use aiprovider_datacurso\local\request_signer;
use aiprovider_datacurso\local\site_config_secret;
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
     * The licence the request is sent with: the one of the user's tenant, or the site licence.
     *
     * Resolved like the API clients and the region, so the credits are spent from the same licence
     * that decided the region serving the request.
     *
     * @param int $userid User the action runs for.
     * @return string
     */
    protected function get_license_key(int $userid): string {
        return \aiprovider_datacurso\local\site_licence::get(
            \aiprovider_datacurso\local\tenant_resolver::get_tenant_id($userid)
        );
    }

    /**
     * Tenant of the user the action runs for, or of the current user when the action names none.
     *
     * @return int
     */
    protected function get_action_tenant_id(): int {
        global $USER;

        $userid = (int) ($this->action->get_configuration('userid') ?? $USER->id);
        return \aiprovider_datacurso\local\tenant_resolver::get_tenant_id($userid);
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

        $userid = $this->action->get_configuration('userid') ?? $USER->id;
        // The licence follows the tenant of the local user.
        $licensekey = $this->get_license_key((int)$userid);
        // The single outbound path of the processors: the body builders receive the site-scoped
        // pseudonym of the user, so the raw Moodle id never reaches the AI service.
        $pseudonym = outbound_privacy::pseudonymise_userid_value($userid);
        $tenantid = \aiprovider_datacurso\local\tenant_resolver::get_tenant_id((int) $userid);

        // Forward the per-service rate-limit config so plugins-ai-server enforces the credit limit
        // for the provider's own actions (text/summary/image) and accumulates the window counter.
        // Returns an empty array when the limit is disabled for this service.
        $path = $this->resolve_endpoint()->getPath();
        $serviceid = \aiprovider_datacurso\local\ratelimiter::resolve_service_for_path($path);
        // Resolve the sub-action (text vs image) so the look-ahead credit estimate is correct.
        $actionkey = \aiprovider_datacurso\local\ratelimiter::resolve_action_key($serviceid, $path);
        $ratelimitheaders = (new \aiprovider_datacurso\local\ratelimiter($tenantid))
            ->get_rate_limit_header_map($serviceid, $actionkey);
        $audit = $this->create_request_audit('POST', $path, $serviceid);

        // Core AI only runs the actions of an enabled provider, so the site switch is already honoured here;
        // on Workplace the provider may still be switched off for the tenant of the user.
        if (\aiprovider_datacurso\local\provider_status::is_tenant_disabled($tenantid)) {
            $audit->refused(new \moodle_exception('providerdisabled_tenant', 'aiprovider_datacurso'));
            return [
                'success' => false,
                'errorcode' => 403,
                'errormessage' => get_string('providerdisabled_tenant', 'aiprovider_datacurso'),
            ];
        }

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

        return $this->send_to_service($licensekey, $pseudonym, $ratelimitheaders, $audit);
    }

    /**
     * Send the request to the AI service.
     *
     * The request limit is not counted here: the services hold the only counter.
     *
     * @param string $licensekey License key.
     * @param mixed $userid Pseudonym of the user sent to the service.
     * @param array $ratelimitheaders Credit limit headers for the service.
     * @param request_audit $audit Audit record of the request.
     * @return array Processed response data, either success or error.
     */
    private function send_to_service(string $licensekey, mixed $userid, array $ratelimitheaders, request_audit $audit): array {
        $client = \core\di::get(http_client::class);

        // The body is encoded here, once, so the token signs exactly the bytes that are sent.
        $body = \GuzzleHttp\Utils::jsonEncode($this->build_request_body($userid));
        $siteheaders = $this->get_site_headers($licensekey);
        $endpoint = $this->resolve_endpoint();

        try {
            // Verified HTTPS, no redirect (it would hand the license key to another host) and a total timeout.
            $response = $client->post(
                $endpoint,
                transport_policy::guzzle_options(transport_policy::AI_SERVICES_TIMEOUT) + [
                    RequestOptions::HEADERS => array_merge(
                        [
                            'Content-Type' => 'application/json',
                            'License-Key' => $licensekey,
                        ],
                        $siteheaders,
                        $ratelimitheaders,
                        request_signer::headers(
                            $licensekey,
                            'aiprovider_datacurso',
                            'POST',
                            $endpoint->getPath() . ($endpoint->getQuery() !== '' ? '?' . $endpoint->getQuery() : ''),
                            $body,
                            (string) $userid,
                            $ratelimitheaders
                        )
                    ),
                    RequestOptions::BODY => $body,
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
     * service reads (`X-Site-Id`, `X-Site-Url`) to find what the site registered. The site URL is sent only while the
     * site has not registered its signing secret: after that the registered configuration holds it.
     *
     * @param string $licensekey License key of the request.
     * @return array<string, string>
     */
    private function get_site_headers(string $licensekey): array {
        global $CFG;
        $headers = ['X-Site-Id' => datacurso_api_base::get_site_uuid()];
        if (!site_config_secret::is_registered($licensekey)) {
            $headers['X-Site-Url'] = $CFG->wwwroot;
        }
        return $headers;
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

        // The service refuses before running anything when the user reached the request limit (429), already has a
        // request running (429), when the limit could not decide (503) or when the signature of the request was not
        // accepted (401). The text and the error code are the ones the plugin clients show for the same refusals; the
        // 429 is reported as a 403, like the credit limit.
        $refusal = match (true) {
            $status === 429 => service_refusal::from_too_many_requests((string) $body),
            $status === 503 => service_refusal::from_unavailable((string) $body),
            $status === 401 => service_refusal::from_unauthorized((string) $body),
            default => null,
        };
        if ($refusal !== null) {
            $this->apierrorcode = $refusal->errorcode;
            return [
                'success' => false,
                'errorcode' => $status === 429 ? 403 : $status,
                'errormessage' => $refusal->getMessage(),
            ];
        }

        // Actionable 403 rejections (same handling as datacurso_api_base for the other plugins):
        // credit limit exceeded (with the retry time), credits exhausted and license not allowed.
        if ($status === 403 && isset($decoded->detail)) {
            $actionable = null;
            if ($decoded->detail === service_refusal::REASON_CREDIT_LIMIT) {
                $actionable = service_refusal::from_credit_limit((string) $body)->getMessage();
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
        // persists it. Developers only get the status and the size of the body, never the body itself,
        // which may contain the prompt or upstream internals.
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
