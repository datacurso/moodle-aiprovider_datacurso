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

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

/**
 * Processor for generating text completions.
 * @copyright  Developer <developer@datacurso.com>
 * @package    aiprovider_datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_generate_text extends abstract_processor {
    /**
     * Returns the endpoint URI for this processor.
     */
    #[\Override]
    protected function get_endpoint(): UriInterface {
        // Use the provider's configured base URL (docker service in local, prod URL in production),
        // consistent with the dttutor proxy — no hardcoded host.
        $client = new \aiprovider_datacurso\httpclient\ai_services_api(null, $this->get_action_tenant_id());
        $baseurl = rtrim($client->get_base_url(), '/');
        return new Uri($baseurl . '/provider/chat/completions');
    }

    #[\Override]
    protected function get_system_instruction(): string {
        $class = get_class($this->action);
        $actionname = substr($class, strrpos($class, '\\') + 1);
        return (string) get_config('aiprovider_datacurso', "action_{$actionname}_instruction");
    }

    /**
     * Build the request body for the API call.
     *
     * @param string $userid Pseudonym of the user the request is made for.
     * @return array The request body.
     */
    #[\Override]
    protected function build_request_body(string $userid): array {
        global $USER;

        $finaluserid = $userid ?: $USER->id;

        $systeminstruction = $this->get_system_instruction();
        $prompt = $this->action->get_configuration('prompttext');

        $messages = [];

        if (!empty($systeminstruction)) {
            $messages[] = [
                'role' => 'system',
                'content' => $systeminstruction,
            ];
        }

        if (!empty($prompt)) {
            $messages[] = [
                'role' => 'user',
                'content' => $prompt,
            ];
        }

        return [
            'model' => 'gpt-4o-mini',
            'messages' => $messages,
            'userid' => (string)$finaluserid,
        ];
    }

    /**
     * Create HTTP request for send.
     *
     * @param string $userid Pseudonym of the user the request is made for.
     * @return RequestInterface The request.
     */
    #[\Override]
    protected function create_request_object(string $userid): RequestInterface {
        $body = json_encode($this->build_request_body($userid));

        $licensekey = \aiprovider_datacurso\local\site_licence::get($this->get_action_tenant_id());

        return new Request(
            'POST',
            $this->resolve_endpoint(),
            [
                'Content-Type' => 'application/json',
                'License-Key' => $licensekey,
            ],
            $body
        );
    }

    /**
     * Process response success API.
     *
     * @param ResponseInterface $response Response of the service.
     * @return array The generated content and its usage data.
     */
    #[\Override]
    protected function handle_api_success(ResponseInterface $response): array {
        $body = json_decode($response->getBody()->getContents());

        if (empty($body) || empty($body->choices[0]->message->content)) {
            return [
                'success' => false,
                'error' => get_string('responseinvalidai', 'aiprovider_datacurso'),
            ];
        }

        return [
            'success' => true,
            'id' => $body->id ?? null,
            'fingerprint' => $body->system_fingerprint ?? null,
            'generatedcontent' => $body->choices[0]->message->content,
            'finishreason' => $body->choices[0]->finish_reason ?? null,
            'prompttokens' => $body->usage->prompt_tokens ?? null,
            'completiontokens' => $body->usage->completion_tokens ?? null,
            'total_tokens' => $body->usage->total_tokens ?? null,
        ];
    }
}
