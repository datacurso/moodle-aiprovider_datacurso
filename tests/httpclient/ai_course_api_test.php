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
use aiprovider_datacurso\local\remote_privacy;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/fake_transport_client.php');

/**
 * The course service URL the provider uses is the one the generation requests of the site use.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Industria Elearning
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\httpclient\ai_course_api
 */
final class ai_course_api_test extends \advanced_testcase {
    /** @var string Development URL of the standard region. */
    private const DEV_URL = 'https://dev-course.example.invalid/api/v1';

    /** @var string Development URL of the European region. */
    private const DEV_URL_EU = 'https://dev-course-eu.example.invalid/api/v1';

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('test-key');
        outbound_privacy::get_pseudonym_secret();
        $this->set_region(false);
    }

    /**
     * Fix the region of the license.
     *
     * @param bool $european True for the European region.
     */
    private function set_region(bool $european): void {
        set_config(license_region::REGION, $european ? '1' : '0', 'aiprovider_datacurso');
        set_config(license_region::FINGERPRINT, license_region::fingerprint(), 'aiprovider_datacurso');
        set_config(license_region::CHECKED, time(), 'aiprovider_datacurso');
    }

    /**
     * Erase and export a user in the course service and return the URLs called.
     *
     * The client is built exactly as the provider builds it, only its transport is a double.
     *
     * @return string[]
     */
    private function privacy_urls(): array {
        $curl = new fake_curl();
        for ($i = 0; $i < 8; $i++) {
            $curl->enqueue('{"status":"exported","data":{"requests":[],"token_usage":[],"threads":[]}}');
        }
        $factory = fn() => new class ($curl) extends ai_course_api {
            /**
             * Constructor.
             *
             * @param fake_curl $fakecurl Transport double.
             */
            public function __construct(
                /** @var fake_curl Transport double. */
                private fake_curl $fakecurl
            ) {
                parent::__construct(null, null, null, 'aiprovider_datacurso');
            }

            #[\Override]
            protected function create_curl(): \curl {
                return $this->fakecurl;
            }
        };
        $services = new fake_curl();
        $services->enqueue('{"exported":true,"sessions":[]}');
        $services->enqueue('{"status":"exported","data":{}}');
        $operation = new remote_privacy($factory, fn() => new fake_transport_client($services));
        $user = $this->getDataGenerator()->create_user();
        $operation->erase_pseudonym(
            outbound_privacy::pseudonymise_userid_value($user->id),
            [remote_privacy::STORE_COURSE_SERVICE_COURSEGEN],
            false
        );
        $operation->export((int) $user->id);

        return array_column($curl->calls, 'url');
    }

    /**
     * Assert that both privacy routes were called under the given base URL and nowhere else.
     *
     * @param string $baseurl Base URL without trailing slash.
     */
    private function assert_privacy_calls_go_to(string $baseurl): void {
        $urls = $this->privacy_urls();
        $this->assertContains($baseurl . '/privacy/erase', $urls);
        $this->assertContains($baseurl . '/privacy/export', $urls);
        $this->assertSame([], array_values(array_filter($urls, fn($url) => !str_starts_with($url, $baseurl . '/'))));
    }

    /**
     * With a development course service URL configured, erase and export go to it.
     */
    public function test_privacy_calls_go_to_the_configured_course_service(): void {
        set_config('datacurso_service_url', self::DEV_URL, 'local_coursegen');

        $this->assert_privacy_calls_go_to(self::DEV_URL);
    }

    /**
     * Without a development URL they go to the public course service.
     */
    public function test_privacy_calls_go_to_the_public_course_service_by_default(): void {
        set_config('datacurso_service_url', '', 'local_coursegen');

        $this->assert_privacy_calls_go_to('https://course-ai-v2.datacurso.com/api/v1');
    }

    /**
     * A European site uses the European setting and never the standard development URL.
     */
    public function test_a_european_site_only_uses_the_european_url(): void {
        $this->set_region(true);
        set_config('datacurso_service_url', self::DEV_URL, 'local_coursegen');

        $this->assert_privacy_calls_go_to('https://eu.course-ai-v2.datacurso.com/api/v1');

        set_config('datacurso_service_url_eu', self::DEV_URL_EU, 'local_coursegen');
        $this->assert_privacy_calls_go_to(self::DEV_URL_EU);
    }

    /**
     * The course service setting does not move the AI services, which also carry the token manager routes.
     */
    public function test_the_ai_services_url_is_not_affected(): void {
        $expected = (new ai_services_api())->get_base_url();
        set_config('datacurso_service_url', self::DEV_URL, 'local_coursegen');
        set_config('datacurso_service_url_eu', self::DEV_URL_EU, 'local_coursegen');

        $this->assertSame($expected, (new ai_services_api())->get_base_url());
    }
}
