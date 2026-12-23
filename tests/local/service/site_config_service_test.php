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

use aiprovider_datacurso\httpclient\fake_curl;
use aiprovider_datacurso\httpclient\fake_site_config_client;
use aiprovider_datacurso\local\site_config_secret;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../../fixtures/site_licence_helper.php');
require_once(__DIR__ . '/../../fixtures/fake_site_config_client.php');

/**
 * Registration of the site configuration with the token manager.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\service\site_config_service
 * @covers     \aiprovider_datacurso\httpclient\site_config_client
 */
final class site_config_service_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('key-a');
    }

    /**
     * Service whose requests go to a fake transport.
     *
     * @param fake_curl $curl Fake transport.
     * @return site_config_service
     */
    private function make_service(fake_curl $curl): site_config_service {
        return new site_config_service(
            fn(string $licensekey, string $secret) => new fake_site_config_client($curl, $licensekey, $secret)
        );
    }

    /**
     * Headers of a recorded call as a map.
     *
     * @param array $call Call recorded by the fake transport.
     * @return array<string, string>
     */
    private function headers_of(array $call): array {
        $map = [];
        foreach ($call['options']['CURLOPT_HTTPHEADER'] as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $map[$name] = $value;
        }
        return $map;
    }

    /**
     * The first registration sends the secret in the body and a signature that verifies with it.
     */
    public function test_first_registration_sends_the_secret_and_a_valid_signature(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');

        $this->assertNull($this->make_service($curl)->sync());

        $this->assertCount(1, $curl->calls);
        $call = $curl->calls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame('https://example.invalid/site-config', $call['url']);
        $body = $call['params'];
        $decoded = json_decode($body, true);
        $secret = get_config('aiprovider_datacurso', 'config_signing_secret');
        $this->assertSame($secret, $decoded['signing_secret']);

        $headers = $this->headers_of($call);
        $this->assertSame('key-a', $headers['License-Key']);
        $expected = hash_hmac(
            'sha256',
            $headers['X-Config-Timestamp'] . "\n" . $headers['X-Config-Nonce'] . "\n" . "POST\n/site-config\n" . $body,
            $secret
        );
        $this->assertSame($expected, $headers['X-Config-Signature']);
        $this->assertEqualsWithDelta(time(), (int) $headers['X-Config-Timestamp'], 5);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $headers['X-Config-Nonce']);
    }

    /**
     * Only the fields of the contract are sent: no user, language or timezone of the request.
     */
    public function test_body_has_only_the_fields_of_the_contract(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');

        $this->make_service($curl)->sync();

        $decoded = json_decode($curl->calls[0]['params'], true);
        $this->assertEqualsCanonicalizing(
            ['site_id', 'site_url', 'request_limits', 'credit_limit', 'signing_secret'],
            array_keys($decoded)
        );
    }

    /**
     * Later registrations do not send the secret and are signed with it.
     */
    public function test_later_registrations_do_not_send_the_secret(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $service = $this->make_service($curl);

        $service->sync();
        $this->assertNull($service->sync());

        $secret = get_config('aiprovider_datacurso', 'config_signing_secret');
        $second = $curl->calls[1];
        $this->assertArrayNotHasKey('signing_secret', json_decode($second['params'], true));
        $this->assertStringNotContainsString($secret, $second['params']);
        $headers = $this->headers_of($second);
        $this->assertSame(
            hash_hmac(
                'sha256',
                $headers['X-Config-Timestamp'] . "\n" . $headers['X-Config-Nonce'] . "\n"
                    . "POST\n/site-config\n" . $second['params'],
                $secret
            ),
            $headers['X-Config-Signature']
        );
        $this->assertNotSame(
            $this->headers_of($curl->calls[0])['X-Config-Nonce'],
            $headers['X-Config-Nonce']
        );
    }

    /**
     * The secret is generated once, however many registrations are made.
     */
    public function test_secret_is_generated_once(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $service = $this->make_service($curl);

        $service->sync();
        $first = get_config('aiprovider_datacurso', 'config_signing_secret');
        $service->sync();

        $this->assertSame($first, get_config('aiprovider_datacurso', 'config_signing_secret'));
    }

    /**
     * A new license receives the secret again.
     */
    public function test_a_new_license_receives_the_secret_again(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $service = $this->make_service($curl);

        $service->sync();
        \aiprovider_datacurso\site_licence_helper::set_key('key-b');
        $service->sync();

        $this->assertArrayHasKey('signing_secret', json_decode($curl->calls[1]['params'], true));
        $this->assertSame('key-b', $this->headers_of($curl->calls[1])['License-Key']);
    }

    /**
     * A refused or failed registration returns its code, is not remembered and is sent with the secret again.
     *
     * @param string $body Body of the answer.
     * @param int $httpcode HTTP status.
     * @param string $error cURL error text.
     * @param string $code Expected error code.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failures_provider')]
    public function test_a_failure_is_returned_and_not_remembered(string $body, int $httpcode, string $error, string $code): void {
        $curl = new fake_curl();
        $curl->enqueue($body, $httpcode, $error, $error === '' ? 0 : 7);
        $curl->enqueue('{"ok":true}');
        $service = $this->make_service($curl);

        $this->assertSame($code, $service->sync());
        $this->resetDebugging();
        $this->assertSame($code, get_config('aiprovider_datacurso', 'siteconfig_lasterror'));
        $this->assertEmpty(get_config('aiprovider_datacurso', 'siteconfig_lastsync'));

        $this->assertNull($service->sync());
        $this->assertArrayHasKey('signing_secret', json_decode($curl->calls[1]['params'], true));
        $this->assertEmpty(get_config('aiprovider_datacurso', 'siteconfig_lasterror'));
        $this->assertNotEmpty(get_config('aiprovider_datacurso', 'siteconfig_lastsync'));
    }

    /**
     * Answers that make a registration fail.
     *
     * @return array
     */
    public static function failures_provider(): array {
        return [
            'signature refused' => ['{"detail":"invalid_signature"}', 401, '', 'siteconfigunauthorized'],
            'site already has a key' => ['{"detail":"conflict"}', 409, '', 'siteconfigconflict'],
            'server error' => ['{"detail":"boom"}', 500, '', 'httperror'],
            'no answer' => ['', 0, 'Could not resolve host', 'emptyresponse'],
        ];
    }

    /**
     * Whatever goes wrong while building the client is an error code, never an exception.
     */
    public function test_an_exception_is_an_error_code(): void {
        $service = new site_config_service(function (string $licensekey, string $secret) {
            throw new \RuntimeException('secret ' . $secret);
        });

        $code = $service->sync();

        $this->assertSame('RuntimeException', $code);
        $this->assertStringNotContainsString(
            (string) get_config('aiprovider_datacurso', 'config_signing_secret'),
            (string) get_config('aiprovider_datacurso', 'siteconfig_lasterror')
        );
    }

    /**
     * With the provider disabled nothing is sent.
     */
    public function test_with_the_provider_disabled_nothing_is_sent(): void {
        \aiprovider_datacurso\site_licence_helper::enable(false);
        $curl = new fake_curl();

        $code = $this->make_service($curl)->sync();

        $this->assertSame(site_config_service::ERROR_DISABLED, $code);
        $this->assertSame([], $curl->calls);
    }

    /**
     * Without a license key nothing is sent and no secret is created.
     */
    public function test_without_a_license_key_nothing_is_sent(): void {
        \aiprovider_datacurso\site_licence_helper::set_key('');
        $curl = new fake_curl();

        $code = $this->make_service($curl)->sync();

        $this->assertSame(site_config_service::ERROR_NO_LICENSE, $code);
        $this->assertSame([], $curl->calls);
        $this->assertFalse(site_config_secret::exists());
    }

    /**
     * The secret appears in no other configuration value and not in the export of the client.
     */
    public function test_the_secret_is_never_exposed(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $this->make_service($curl)->sync();
        $secret = get_config('aiprovider_datacurso', 'config_signing_secret');

        $others = get_config('aiprovider_datacurso');
        unset($others->config_signing_secret);
        $this->assertStringNotContainsString($secret, json_encode($others));

        $client = new fake_site_config_client(new fake_curl(), 'key-a', $secret);
        $this->assertStringNotContainsString($secret, var_export($client, true));
    }

    /**
     * The notice of a failed registration is shown and the caller is not interrupted.
     */
    public function test_a_failure_shows_a_non_blocking_notice(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"boom"}', 500);

        $this->make_service($curl)->sync_with_notice();
        $this->resetDebugging();

        $notifications = \core\notification::fetch();
        $this->assertCount(1, $notifications);
        $this->assertSame(
            get_string('siteconfig_syncfailed', 'aiprovider_datacurso'),
            $notifications[0]->get_message()
        );
    }

    /**
     * A successful registration, and a site without license, show no notice.
     */
    public function test_success_and_missing_license_show_no_notice(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $this->make_service($curl)->sync_with_notice();
        \aiprovider_datacurso\site_licence_helper::set_key('');
        $this->make_service($curl)->sync_with_notice();

        $this->assertCount(0, \core\notification::fetch());
    }

    /**
     * A 409 is kept as its own error code, the secret is not replaced and it is sent again unchanged.
     */
    public function test_a_conflict_is_kept_and_the_secret_is_never_regenerated(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"site_config_conflict"}', 409);
        $curl->enqueue('{"detail":"site_config_conflict"}', 409);
        $service = $this->make_service($curl);

        $this->assertSame(site_config_service::ERROR_CONFLICT, $service->sync());
        $secret = get_config('aiprovider_datacurso', 'config_signing_secret');
        $this->assertSame(site_config_service::ERROR_CONFLICT, get_config('aiprovider_datacurso', 'siteconfig_lasterror'));

        $this->assertSame(site_config_service::ERROR_CONFLICT, $service->sync());
        $this->resetDebugging();
        $this->assertSame($secret, get_config('aiprovider_datacurso', 'config_signing_secret'));
        $this->assertSame($secret, json_decode($curl->calls[1]['params'], true)['signing_secret']);
    }

    /**
     * Saving after a conflict shows the notice that says the site is registered with another key.
     */
    public function test_a_conflict_shows_the_registered_with_another_key_notice(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"site_config_conflict"}', 409);

        $this->make_service($curl)->sync_with_notice();
        $this->resetDebugging();

        $notifications = \core\notification::fetch();
        $this->assertCount(1, $notifications);
        $this->assertSame(get_string('siteconfig_conflict', 'aiprovider_datacurso'), $notifications[0]->get_message());
    }

    /**
     * The provider settings page keeps showing the notice until a registration succeeds.
     */
    public function test_the_provider_page_shows_the_conflict_until_it_is_solved(): void {
        $this->assertNull(\aiprovider_datacurso\form\plugin_settings_form::get_registration_notice('aiprovider_datacurso'));
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"site_config_conflict"}', 409);
        $curl->enqueue('{"ok":true}');
        $service = $this->make_service($curl);

        $service->sync();
        $this->resetDebugging();
        $this->assertSame(
            get_string('siteconfig_conflict', 'aiprovider_datacurso'),
            \aiprovider_datacurso\form\plugin_settings_form::get_registration_notice('aiprovider_datacurso')
        );
        $this->assertNull(\aiprovider_datacurso\form\plugin_settings_form::get_registration_notice('local_forum_ai'));

        $service->sync();
        $this->assertNull(\aiprovider_datacurso\form\plugin_settings_form::get_registration_notice('aiprovider_datacurso'));
    }

    /**
     * A refused signature or license has its own notice, so the administrator knows it is not a passing failure.
     */
    public function test_an_unauthorized_registration_shows_its_own_notice(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"invalid_signature"}', 401);

        $this->make_service($curl)->sync_with_notice();
        $this->resetDebugging();

        $notifications = \core\notification::fetch();
        $this->assertCount(1, $notifications);
        $this->assertSame(get_string('siteconfig_unauthorized', 'aiprovider_datacurso'), $notifications[0]->get_message());
        $this->assertSame(
            get_string('siteconfig_unauthorized', 'aiprovider_datacurso'),
            \aiprovider_datacurso\form\plugin_settings_form::get_registration_notice('aiprovider_datacurso')
        );
    }

    /**
     * Any other failure is shown on the provider page with its code, and the last success with its date.
     */
    public function test_the_provider_page_shows_the_last_error_and_the_last_sync(): void {
        $form = \aiprovider_datacurso\form\plugin_settings_form::class;
        $this->assertNull($form::get_registration_status('aiprovider_datacurso'));
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"boom"}', 500);
        $curl->enqueue('{"ok":true}');
        $service = $this->make_service($curl);

        $service->sync();
        $this->resetDebugging();
        $this->assertSame(
            get_string('siteconfig_lasterror', 'aiprovider_datacurso', 'httperror'),
            $form::get_registration_notice('aiprovider_datacurso')
        );
        $this->assertNull($form::get_registration_notice('local_forum_ai'));
        $this->assertNull($form::get_registration_status('aiprovider_datacurso'));

        $service->sync();
        $this->assertNull($form::get_registration_notice('aiprovider_datacurso'));
        $this->assertSame(
            get_string('siteconfig_lastsync', 'aiprovider_datacurso', userdate(
                (int) get_config('aiprovider_datacurso', 'siteconfig_lastsync'),
                get_string('strftimedatetime', 'langconfig')
            )),
            $form::get_registration_status('aiprovider_datacurso')
        );
        $this->assertNull($form::get_registration_status('local_forum_ai'));
    }

    /**
     * The token manager URL is used only with the developer flag of config.php; otherwise it is ignored.
     */
    public function test_the_token_manager_url_needs_the_developer_flag(): void {
        global $CFG;
        set_config('tokenmanagerurl', 'https://tm.example.com', 'aiprovider_datacurso');
        set_config('licenseregion', 0, 'aiprovider_datacurso');
        set_config('licenseregion_key', hash('sha256', 'key-a'), 'aiprovider_datacurso');
        set_config('licenseregion_checked', time(), 'aiprovider_datacurso');

        unset($CFG->aiprovider_datacurso_allow_insecure_transport);
        $this->assertNotSame('https://tm.example.com', site_config_service::base_url());

        $CFG->aiprovider_datacurso_allow_insecure_transport = true;
        $this->assertSame('https://tm.example.com', site_config_service::base_url());
    }
}
