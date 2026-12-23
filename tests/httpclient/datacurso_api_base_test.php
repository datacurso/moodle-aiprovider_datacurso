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

require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
require_once(__DIR__ . '/../fixtures/test_upload_client.php');
require_once(__DIR__ . '/../fixtures/test_header_client.php');
require_once(__DIR__ . '/../fixtures/fake_curl.php');
require_once(__DIR__ . '/../fixtures/fake_transport_client.php');

/**
 * Tests for the Datacurso API HTTP client: file upload and error reporting.
 *
 * The upload contract is shared with local_coursegen, which holds Moodle
 * stored_file objects and has no path on disk to give. That contract was lost
 * once in a branch merge, so these tests pin both the signature and the
 * behaviour that depends on it.
 *
 * The error-reporting tests (ported from the 4.5 security-hardening release, 1.5.1) pin the
 * same leak-free contract as the shop client (datacurso_api_test): cURL/HTTP/JSON failures must
 * never surface the request URL, the response body or the raw transport error text to the end
 * user, only to the developer debugging channel.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Industria Elearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversMethod(\aiprovider_datacurso\httpclient\datacurso_api_base::class, 'upload_file')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\aiprovider_datacurso\httpclient\datacurso_api_base::class, 'get_site_uuid')]
#[\PHPUnit\Framework\Attributes\CoversMethod(\aiprovider_datacurso\httpclient\datacurso_api_base::class, 'request')]
#[\PHPUnit\Framework\Attributes\CoversClass(\aiprovider_datacurso\local\outbound_privacy::class)]
final class datacurso_api_base_test extends \advanced_testcase {
    /**
     * Seed an enabled provider instance with a license key.
     *
     * datacurso_api_base::__construct() scans core_ai\manager::get_provider_instances() and
     * throws moodle_exception('instance_disabled') when none is enabled with a license key, so
     * every test that constructs a client needs one present in the DB.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();

        global $DB;
        $manager = new \core_ai\manager($DB);
        $manager->create_provider_instance(
            classname: \aiprovider_datacurso\provider::class,
            name: 'test',
            enabled: true,
            config: ['licensekey' => 'test-key'],
        );
    }

    /**
     * Build a client whose transport is the given fake cURL wrapper.
     *
     * @param fake_curl $curl
     * @return datacurso_api_base
     */
    private function make_client(fake_curl $curl): datacurso_api_base {
        return new class ('https://example.invalid', 'test-key', $curl) extends datacurso_api_base {
            /**
             * Constructor.
             *
             * @param string $baseurl Base URL.
             * @param string $licensekey License key.
             * @param fake_curl $fakecurl Transport double.
             */
            public function __construct(
                string $baseurl,
                string $licensekey,
                /** @var fake_curl Transport double. */
                private fake_curl $fakecurl
            ) {
                parent::__construct($baseurl, $licensekey);
            }

            #[\Override]
            protected function create_curl(): \curl {
                return $this->fakecurl;
            }
        };
    }

    /**
     * Run a GET expecting a moodle_exception, and return it for inspection.
     *
     * @param datacurso_api_base $client
     * @return \moodle_exception
     */
    private function get_expecting_exception(datacurso_api_base $client): \moodle_exception {
        try {
            $client->request('GET', '/status');
        } catch (\moodle_exception $e) {
            return $e;
        }
        $this->fail('Expected a moodle_exception.');
    }

    /**
     * An HTTP error is logged without the response body, and reported with the status code only.
     */
    public function test_http_error_debug_output_omits_response_body(): void {
        $curl = new fake_curl();
        $curl->enqueue('secret-body', 500);

        $e = $this->get_expecting_exception($this->make_client($curl));

        $this->assertSame('httperror', $e->errorcode);
        $this->assertSame(500, $e->a);
        $this->assertStringNotContainsString('secret-body', $e->getMessage());

        $debugmessages = $this->getDebuggingMessages();
        $this->assertNotEmpty($debugmessages);
        foreach ($debugmessages as $debug) {
            $this->assertStringNotContainsString('secret-body', $debug->message);
        }
        $this->resetDebugging();
    }

    /**
     * An invalid JSON response is logged without the response body.
     */
    public function test_invalid_json_debug_output_omits_response_body(): void {
        $curl = new fake_curl();
        $curl->enqueue('<html>secret-body</html>', 200);

        $e = $this->get_expecting_exception($this->make_client($curl));

        $this->assertSame('jsondecodeerror', $e->errorcode);
        $this->assertStringNotContainsString('secret-body', $e->getMessage());

        $debugmessages = $this->getDebuggingMessages();
        $this->assertNotEmpty($debugmessages);
        foreach ($debugmessages as $debug) {
            $this->assertStringNotContainsString('secret-body', $debug->message);
        }
        $this->resetDebugging();
    }

    /**
     * A transport failure is reported with the cURL error number only: the raw libcurl text
     * (which may contain hostnames) is confined to developer debugging output.
     */
    public function test_curl_failure_hides_transport_details(): void {
        $curl = new fake_curl();
        // Moodle's curl wrapper hands back the error text as the response body on transport failure.
        $errortext = 'Could not resolve host: course-ai-v2.datacurso.com';
        $curl->enqueue($errortext, 0, $errortext, 6);

        try {
            $this->make_client($curl)->request('POST', '/course/execute', ['prompt' => 'hello']);
            $this->fail('Expected a moodle_exception.');
        } catch (\moodle_exception $e) {
            $this->assertSame('curlerror', $e->errorcode);
            $this->assertSame(6, $e->a);
            $this->assertSame(get_string('curlerror', 'aiprovider_datacurso', 6), $e->getMessage());
            $this->assertStringNotContainsString('course-ai-v2', $e->getMessage());
        }

        $debugmessages = $this->getDebuggingMessages();
        $this->assertDebuggingCalledCount(1);
        $this->assertStringContainsString('6', $debugmessages[0]->message);
    }

    /**
     * Build a real stored_file in the draft area, as a caller would hold.
     *
     * @param string $content File content.
     * @param string $filename File name.
     * @param string $mimetype MIME type to record on the file.
     * @return \stored_file
     */
    private function make_stored_file(
        string $content = 'syllabus content',
        string $filename = 'syllabus.pdf',
        string $mimetype = 'application/pdf'
    ): \stored_file {
        $record = [
            'contextid' => \context_system::instance()->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => 1,
            'filepath' => '/',
            'filename' => $filename,
            'mimetype' => $mimetype,
        ];

        return get_file_storage()->create_file_from_string($record, $content);
    }

    /**
     * The second parameter must be a stored_file, which is what callers hold.
     *
     * Declaring it as a string path is what broke syllabus upload: Moodle keeps
     * files in the file storage API, so no caller has a path to pass.
     */
    public function test_upload_file_takes_a_stored_file(): void {
        $param = (new \ReflectionMethod(datacurso_api_base::class, 'upload_file'))->getParameters()[1];

        $this->assertSame('stored_file', $param->getType()->getName());
    }

    /**
     * Extra POST parameters are the third argument, not the fifth.
     *
     * Callers pass three positional arguments. Inserting parameters ahead of
     * this one silently lands the extras in the wrong slot.
     */
    public function test_extra_params_are_the_third_parameter(): void {
        $params = (new \ReflectionMethod(datacurso_api_base::class, 'upload_file'))->getParameters();

        $this->assertCount(3, $params);
        $this->assertSame('extraparams', $params[2]->getName());
        $this->assertSame('array', $params[2]->getType()->getName());
    }

    /**
     * A stored_file is uploaded with its own name and MIME type, plus the extras.
     */
    public function test_upload_file_sends_the_file_with_its_name_and_mimetype(): void {
        $this->resetAfterTest();

        $client = new test_upload_client('https://example.invalid');
        $file = $this->make_stored_file('report body', 'informe.pdf', 'application/pdf');

        $client->upload_file('/course/sillabus/upload', $file, ['thread_id' => 'abc123']);

        $this->assertSame('UPLOAD', $client->method);
        $this->assertSame('/course/sillabus/upload', $client->path);
        $this->assertSame('abc123', $client->payload['thread_id']);

        $curlfile = $client->payload['file'];
        $this->assertInstanceOf(\CURLFile::class, $curlfile);
        $this->assertSame('informe.pdf', $curlfile->getPostFilename());
        $this->assertSame('application/pdf', $curlfile->getMimeType());
    }

    /**
     * The temporary copy holds the file content while the request is in flight.
     */
    public function test_the_temporary_copy_holds_the_file_content(): void {
        $this->resetAfterTest();

        $client = new test_upload_client('https://example.invalid');
        $file = $this->make_stored_file('exact bytes to upload');

        $client->upload_file('/course/sillabus/upload', $file);

        $this->assertSame('exact bytes to upload', $client->contentatrequest);
    }

    /**
     * The temporary copy is removed once the request completes.
     */
    public function test_the_temporary_copy_is_removed_afterwards(): void {
        $this->resetAfterTest();

        $client = new test_upload_client('https://example.invalid');

        $client->upload_file('/course/sillabus/upload', $this->make_stored_file());

        $this->assertFileDoesNotExist($client->payload['file']->getFilename());
    }

    /**
     * The temporary copy is removed even when the request throws.
     *
     * Without the finally block a failed upload leaves the file behind, and a
     * syllabus is not small.
     */
    public function test_the_temporary_copy_is_removed_when_the_request_fails(): void {
        $this->resetAfterTest();

        $client = new test_upload_client('https://example.invalid');
        $client->failwith = new \moodle_exception('error');

        try {
            $client->upload_file('/course/sillabus/upload', $this->make_stored_file());
            $this->fail('Expected the request to throw.');
        } catch (\moodle_exception $e) {
            $this->assertFileDoesNotExist($client->temppath);
        }
    }

    /**
     * get_site_uuid() generates a UUID on first call and persists it in plugin config --
     * the only legitimate get_config()/set_config() survivor in this plugin (design's
     * removal-checklist grep gate: every other per-instance value moved to ai_providers.config).
     */
    public function test_get_site_uuid_generates_and_persists_a_uuid_on_first_call(): void {
        $this->resetAfterTest();

        $this->assertFalse((bool) get_config('aiprovider_datacurso', 'site_uuid'));

        $uuid = datacurso_api_base::get_site_uuid();

        $this->assertNotEmpty($uuid);
        $this->assertSame($uuid, get_config('aiprovider_datacurso', 'site_uuid'));
    }

    /**
     * Once generated, the same UUID is returned on every subsequent call (identifies the
     * site to the remote token-manager; a changing value would look like a different site).
     */
    public function test_get_site_uuid_is_stable_across_calls(): void {
        $this->resetAfterTest();

        $first = datacurso_api_base::get_site_uuid();
        $second = datacurso_api_base::get_site_uuid();

        $this->assertSame($first, $second);
    }

    /**
     * POST bodies must not \u-escape multibyte characters: the API receives raw UTF-8 (a
     * "ñ"/"á" in a course name, prompt, etc.), not "ñ"/"á" escape sequences.
     */
    public function test_post_body_does_not_escape_multibyte_characters(): void {
        $this->resetAfterTest();

        $client = new test_header_client('https://example.invalid', 'test-key');
        $client->request('POST', '/provider/text', ['prompt' => 'Descripción con ñ y á']);

        // Without JSON_UNESCAPED_UNICODE, json_encode() would emit the \u-escaped sequence for
        // each of these characters instead of the raw UTF-8 bytes.
        $escapedn = trim(json_encode('ñ'), '"');
        $escapeda = trim(json_encode('á'), '"');

        $this->assertIsString($client->capturedpayload);
        $this->assertStringContainsString('ñ', $client->capturedpayload);
        $this->assertStringContainsString('á', $client->capturedpayload);
        $this->assertStringNotContainsString($escapedn, $client->capturedpayload);
        $this->assertStringNotContainsString($escapeda, $client->capturedpayload);
    }

    /**
     * Decode the JSON body of the first request, which must be a POST.
     *
     * @param fake_curl $curl
     * @return array
     */
    private function posted_body(fake_curl $curl): array {
        $this->assertSame('POST', $curl->calls[0]['method']);
        return json_decode((string) $curl->calls[0]['params'], true);
    }

    /**
     * The outbound userid is the site-scoped pseudonym of the current user, never the raw id,
     * while the site and locale fields the services rely on are sent exactly as before.
     *
     * AIP-PRIV-001-R1: pseudonymous user identifier.
     */
    public function test_post_sends_pseudonymous_userid_and_keeps_site_fields(): void {
        global $CFG;

        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $curl = new fake_curl();
        $curl->enqueue(json_encode(['ok' => true]), 200);
        $this->make_client($curl)->request('POST', '/course/execute', ['prompt' => 'hello']);

        $body = $this->posted_body($curl);
        $expected = \aiprovider_datacurso\local\outbound_privacy::pseudonymise_userid($user->id);
        $this->assertSame($expected, $body['userid']);
        $this->assertNotSame((string) $user->id, $body['userid']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $body['userid']);

        // The HMAC secret behind the pseudonym stays on the site: not in the body, nor in the headers,
        // and it is not the site UUID the services receive as site_id.
        $secret = \aiprovider_datacurso\local\outbound_privacy::get_pseudonym_secret();
        $this->assertStringNotContainsString($secret, (string) $curl->calls[0]['params']);
        $this->assertStringNotContainsString($secret, implode("\n", $curl->calls[0]['options']['CURLOPT_HTTPHEADER']));
        $this->assertNotSame($secret, $body['site_id']);

        $this->assertSame(datacurso_api_base::get_site_uuid(), $body['site_id']);
        $this->assertSame($CFG->wwwroot, $body['site_url']);
        $this->assertSame(\core_date::get_user_timezone(), $body['timezone']);
        $this->assertSame(current_language(), $body['lang']);
        $this->assertSame('hello', $body['prompt']);
    }

    /**
     * A caller that passes a raw numeric userid gets it pseudonymised too.
     */
    public function test_post_pseudonymises_caller_provided_numeric_userid(): void {
        $this->setAdminUser();

        $curl = new fake_curl();
        $curl->enqueue(json_encode(['ok' => true]), 200);
        $this->make_client($curl)->request('POST', '/course/execute', ['userid' => 12345]);

        $body = $this->posted_body($curl);
        $this->assertSame(\aiprovider_datacurso\local\outbound_privacy::pseudonymise_userid(12345), $body['userid']);
        $this->assertNotSame('12345', (string) $body['userid']);
    }

    /**
     * A caller that already pseudonymised the userid (a consumer plugin) keeps its token.
     */
    public function test_post_keeps_caller_provided_pseudonym(): void {
        $this->setAdminUser();

        $token = \aiprovider_datacurso\local\outbound_privacy::pseudonymise_userid(777);
        $curl = new fake_curl();
        $curl->enqueue(json_encode(['ok' => true]), 200);
        $this->make_client($curl)->request('POST', '/course/execute', ['userid' => $token]);

        $this->assertSame($token, $this->posted_body($curl)['userid']);
    }

    /**
     * A file upload carries the pseudonym of the current user, never the raw id, also when the
     * caller passes the raw id among the extra parameters.
     */
    public function test_upload_sends_pseudonymous_userid(): void {
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $curl = new fake_curl();
        $curl->enqueue(json_encode(['ok' => true]), 200);
        $curl->enqueue(json_encode(['ok' => true]), 200);
        $client = $this->make_client($curl);
        $client->upload_file('/course/sillabus/upload', $this->make_stored_file('syllabus'));
        $client->upload_file('/course/sillabus/upload', $this->make_stored_file('syllabus', 'other.txt'), [
            'userid' => (int) $user->id,
        ]);

        $expected = \aiprovider_datacurso\local\outbound_privacy::pseudonymise_userid($user->id);
        foreach ($curl->calls as $call) {
            $this->assertSame('POST', $call['method']);
            $this->assertIsArray($call['params']);
            $this->assertSame($expected, $call['params']['userid']);
        }
    }

    /**
     * The body and the headers a component sends on a POST.
     *
     * @param string $component Plugin that makes the request.
     * @return array{array, string} Body, and the header lines joined.
     */
    private function post_as(string $component): array {
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => 'America/Bogota']));
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        (new fake_transport_client($curl, $component))->request('POST', '/activity/init', ['thread' => 1]);
        return [$this->posted_body($curl), implode("\n", $curl->calls[0]['options']['CURLOPT_HTTPHEADER'])];
    }

    /**
     * Smart Rules AI requests leave out the site URL and the timezone, in the body and in the headers.
     */
    public function test_smart_rules_requests_carry_no_site_url_or_timezone(): void {
        global $CFG;
        [$body, $headers] = $this->post_as('local_coursedynamicrules');

        $this->assertArrayNotHasKey('site_url', $body);
        $this->assertArrayNotHasKey('timezone', $body);
        $this->assertStringNotContainsString($CFG->wwwroot, $headers);
    }

    /**
     * The course generator keeps sending the site URL and the timezone.
     */
    public function test_coursegen_requests_keep_site_url_and_timezone(): void {
        global $CFG;
        [$body] = $this->post_as('local_coursegen');

        $this->assertSame(['thread', 'site_id', 'userid', 'lang', 'site_url', 'timezone'], array_keys($body));
        $this->assertSame($CFG->wwwroot, $body['site_url']);
        $this->assertSame('America/Bogota', $body['timezone']);
    }

    /**
     * The site id, the pseudonym and the language are still sent for Smart Rules AI.
     */
    public function test_site_id_and_pseudonym_are_still_sent(): void {
        global $USER;
        [$body] = $this->post_as('local_coursedynamicrules');

        $this->assertSame(['thread', 'site_id', 'userid', 'lang'], array_keys($body));
        $this->assertSame(datacurso_api_base::get_site_uuid(), $body['site_id']);
        $this->assertSame(\aiprovider_datacurso\local\outbound_privacy::pseudonymise_userid($USER->id), $body['userid']);
    }
}
