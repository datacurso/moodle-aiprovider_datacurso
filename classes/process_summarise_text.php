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

use GuzzleHttp\Psr7\Uri;
use Psr\Http\Message\UriInterface;

/**
 * Processor for summarising text via Datacurso AI provider.
 * @copyright  Developer <developer@datacurso.com>
 * @package    aiprovider_datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class process_summarise_text extends process_generate_text {
    /**
     * Endpoint of service(its like of generate text).
     */
    #[\Override]
    protected function get_endpoint(): UriInterface {
        // Use the provider's configured base URL (docker service in local, prod URL in production).
        $client = new \aiprovider_datacurso\httpclient\ai_services_api(null, $this->get_action_tenant_id());
        $baseurl = rtrim($client->get_base_url(), '/');
        return new Uri($baseurl . '/provider/chat/completions');
    }

    /**
     * System instructions specific for summarys.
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
}
