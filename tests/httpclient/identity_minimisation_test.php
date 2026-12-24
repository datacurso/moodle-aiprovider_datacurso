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

use aiprovider_datacurso\local\site_config_secret;
use aiprovider_datacurso\resolved_region;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_curl.php');
require_once(__DIR__ . '/../fixtures/resolved_region.php');

/**
 * The site URL and the timezone of the user only reach the services that use them.
 *
 * AIP-PRIV-001-R1: no route of the AI services uses the timezone, the course service uses both when it generates
 * content, and no privacy route needs them. The license check of the AI services binds a free license to a site URL:
 * it takes it from the registered configuration, so the URL travels only while the site has not registered.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\httpclient\datacurso_api_base
 */
final class identity_minimisation_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'test-key', 'aiprovider_datacurso');
        // Resolve the region beforehand, so building a client does not ask the shop.
        resolved_region::keep('test-key');
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => 'America/Bogota']));
        site_config_secret::mark_registered('test-key');
    }

    /**
     * Build an AI services client whose transport is the given fake.
     *
     * @param fake_curl $curl Transport double.
     * @return ai_services_api
     */
    private function make_services_client(fake_curl $curl): ai_services_api {
        return new class ($curl) extends ai_services_api {
            /**
             * Constructor.
             *
             * @param fake_curl $fakecurl Transport double.
             */
            public function __construct(
                /** @var fake_curl Transport double. */
                private fake_curl $fakecurl
            ) {
                parent::__construct(null, 'https://ai.example.invalid', 'https://eu.ai.example.invalid');
            }

            #[\Override]
            protected function create_curl(): \curl {
                return $this->fakecurl;
            }
        };
    }

    /**
     * Build a course AI client whose transport is the given fake.
     *
     * @param fake_curl $curl Transport double.
     * @return ai_course_api
     */
    private function make_course_client(fake_curl $curl): ai_course_api {
        return new class ($curl) extends ai_course_api {
            /**
             * Constructor.
             *
             * @param fake_curl $fakecurl Transport double.
             */
            public function __construct(
                /** @var fake_curl Transport double. */
                private fake_curl $fakecurl
            ) {
                parent::__construct(null, 'https://course.example.invalid', 'https://eu.course.example.invalid');
            }

            #[\Override]
            protected function create_curl(): \curl {
                return $this->fakecurl;
            }
        };
    }

    /**
     * Decode the JSON body of the first call.
     *
     * @param fake_curl $curl Transport double.
     * @return array
     */
    private function posted_body(fake_curl $curl): array {
        return json_decode((string) $curl->calls[0]['params'], true);
    }

    /**
     * Routes of the AI services.
     *
     * @return array
     */
    public static function ai_services_path_provider(): array {
        return [
            'forum' => ['/forum/reply'],
            'assign' => ['/assign/review'],
            'jedomi' => ['/jedomi/v1/chat/completions'],
            'tutor' => ['/chat/message'],
            'cv' => ['/cv/analyse'],
            'job matching' => ['/jobmatch/score'],
            'chat purge' => ['/chat/sessions/purge'],
        ];
    }

    /**
     * A POST to the AI services carries neither field, even when the plugin put them in its body.
     *
     * @dataProvider ai_services_path_provider
     * @param string $path Route of the AI services.
     */
    public function test_ai_services_request_omits_site_url_and_timezone(string $path): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok": true}');

        $this->make_services_client($curl)->request('POST', $path, [
            'prompt' => 'hello',
            'site_url' => 'https://campus.example.com',
            'timezone' => 'America/Bogota',
        ]);

        $body = $this->posted_body($curl);
        $this->assertSame(['prompt', 'site_id', 'userid', 'lang', 'tenant_id'], array_keys($body));
        $this->assertSame(datacurso_api_base::get_site_uuid(), $body['site_id']);
    }

    /**
     * An upload to the AI services carries neither field either.
     */
    public function test_ai_services_upload_omits_site_url_and_timezone(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok": true}');
        $file = get_file_storage()->create_file_from_string([
            'contextid' => \context_system::instance()->id,
            'component' => 'aiprovider_datacurso',
            'filearea' => 'test',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'notes.txt',
        ], 'content');

        $this->make_services_client($curl)->upload_file('/forum/upload', $file);

        $this->assertArrayNotHasKey('timezone', $curl->calls[0]['params']);
        $this->assertArrayNotHasKey('site_url', $curl->calls[0]['params']);
        $this->assertArrayHasKey('site_id', $curl->calls[0]['params']);
    }

    /**
     * The generation requests of the course service keep both fields.
     */
    public function test_course_client_keeps_site_url_and_timezone(): void {
        global $CFG;
        $curl = new fake_curl();
        $curl->enqueue('{"ok": true}');

        $this->make_course_client($curl)->request('POST', '/course/execute', []);

        $body = $this->posted_body($curl);
        $this->assertSame('America/Bogota', $body['timezone']);
        $this->assertSame($CFG->wwwroot, $body['site_url']);
    }

    /**
     * The privacy routes of the course service carry neither field.
     */
    public function test_course_privacy_request_omits_site_url_and_timezone(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok": true}');

        $this->make_course_client($curl)->request('POST', '/privacy/erase', ['userid' => str_repeat('a', 32)]);

        $this->assertSame(['userid', 'site_id', 'lang', 'tenant_id'], array_keys($this->posted_body($curl)));
    }

    /**
     * States in which the services cannot know the URL of the site for this license.
     *
     * @return array
     */
    public static function unregistered_provider(): array {
        return [
            'never registered' => [null],
            'registered for another license' => ['previous-key'],
        ];
    }

    /**
     * Until the site registers, an AI request carries its URL, which the license check needs, and still no timezone.
     *
     * @dataProvider unregistered_provider
     * @param string|null $registeredfor License the site registered for, null for none.
     */
    public function test_an_unregistered_site_still_sends_its_url_to_the_ai_services(?string $registeredfor): void {
        global $CFG;
        unset_config(site_config_secret::REGISTERED, 'aiprovider_datacurso');
        if ($registeredfor !== null) {
            site_config_secret::mark_registered($registeredfor);
        }
        $curl = new fake_curl();
        $curl->enqueue('{"ok": true}');

        $this->make_services_client($curl)->request('POST', '/forum/reply', []);

        $body = $this->posted_body($curl);
        $this->assertSame($CFG->wwwroot, $body['site_url']);
        $this->assertArrayNotHasKey('timezone', $body);
    }

    /**
     * A privacy route carries neither field, registered or not.
     */
    public function test_a_privacy_request_of_an_unregistered_site_omits_site_url(): void {
        unset_config(site_config_secret::REGISTERED, 'aiprovider_datacurso');
        $curl = new fake_curl();
        $curl->enqueue('{"ok": true}');

        $this->make_services_client($curl)->request('POST', '/chat/sessions/purge', []);

        $this->assertSame(['site_id', 'userid', 'lang', 'tenant_id'], array_keys($this->posted_body($curl)));
    }

    /**
     * Every identity field a request really sends is declared by the privacy API for the service that receives it,
     * the tenant of Moodle Workplace included.
     */
    public function test_the_identity_fields_sent_are_declared(): void {
        $collection = \aiprovider_datacurso\privacy\provider::get_metadata(
            new \core_privacy\local\metadata\collection('aiprovider_datacurso')
        );
        $declared = [];
        foreach ($collection->get_collection() as $item) {
            $declared[$item->get_name()] = array_keys($item->get_privacy_fields() ?? []);
        }
        $clients = [
            'datacurso_ai_services' => [fn(fake_curl $curl) => $this->make_services_client($curl), '/forum/reply'],
            'datacurso_course_service' => [fn(fake_curl $curl) => $this->make_course_client($curl), '/course/execute'],
        ];

        foreach ($clients as $location => [$factory, $path]) {
            $curl = new fake_curl();
            $curl->enqueue('{"ok": true}');
            $factory($curl)->request('POST', $path, []);

            $sent = array_keys($this->posted_body($curl));
            $this->assertContains('tenant_id', $sent, $location);
            $this->assertSame([], array_values(array_diff($sent, $declared[$location])), $location);
        }
    }
}
