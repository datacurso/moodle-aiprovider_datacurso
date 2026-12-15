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

namespace aiprovider_datacurso\local;

use aiprovider_datacurso\form\plugin_settings_form;

/**
 * The messages counter of the AI tutor: the site registers its limit, and the service enforces it.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\request_limit_defaults
 * @covers     \aiprovider_datacurso\local\site_config_body
 * @covers     \aiprovider_datacurso\form\plugin_settings_form
 */
final class tutor_messages_counter_test extends \advanced_testcase {
    /** @var string Counter of the messages of the tutor. */
    private const COUNTER = 'local_dttutor_messages';

    /**
     * The counter exists, belongs to the tutor and has the default of the service: 300 a day.
     */
    public function test_the_counter_has_the_default_of_the_service(): void {
        $this->assertTrue(request_limit_defaults::has_counter(self::COUNTER));
        $this->assertSame(
            ['component' => 'local_dttutor', 'limit' => 300, 'windowvalue' => 1, 'windowunit' => 'days'],
            request_limit_defaults::get(self::COUNTER)
        );
        $this->assertSame(['local_dttutor', self::COUNTER], request_limit_defaults::counters_of('local_dttutor'));
        $this->assertSame([], array_intersect([self::COUNTER], request_limit_defaults::counters_of('local_socialcert')));
    }

    /**
     * Moodle never counts a message itself: no path resolves to the counter, the service counts them.
     *
     * @dataProvider tutor_paths_provider
     * @param string $path Path of the tutor.
     * @param string|null $expected Counter the path is counted in.
     */
    public function test_no_path_counts_in_moodle_for_the_messages_counter(string $path, ?string $expected): void {
        $this->assertSame($expected, request_limiter::resolve_counter($path, 'local_dttutor'));
    }

    /**
     * Paths of the tutor.
     *
     * @return array
     */
    public static function tutor_paths_provider(): array {
        return [
            'start of a conversation' => ['/chat/start/v2', 'local_dttutor'],
            'a message' => ['/chat/v2', null],
            'a stream' => ['/chat/v2/stream', null],
        ];
    }

    /**
     * The registration carries the messages counter, with the default and with the saved values.
     */
    public function test_the_registration_body_carries_the_counter(): void {
        $this->resetAfterTest();

        $default = site_config_body::build()['request_limits'][self::COUNTER];
        $this->assertSame(['enable' => true, 'limit' => 300, 'window_seconds' => 86400, 'single' => true], $default);

        limit_settings::save_request_settings(self::COUNTER, true, 2, 1, 'days');
        limit_settings::save_single_request(self::COUNTER, false);
        $saved = site_config_body::build()['request_limits'][self::COUNTER];

        $this->assertSame(['enable' => true, 'limit' => 2, 'window_seconds' => 86400, 'single' => false], $saved);
    }

    /**
     * The settings page of the tutor has a section for the messages, apart from the one of the conversations.
     */
    public function test_the_tutor_form_shows_the_messages_section(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $tutor = (new plugin_settings_form(null, ['component' => 'local_dttutor']))->render();
        $other = (new plugin_settings_form(null, ['component' => 'local_socialcert']))->render();

        $this->assertStringContainsString('name="requestlimit_limit"', $tutor);
        $this->assertStringContainsString('name="requestlimit_messages_enable"', $tutor);
        $this->assertStringContainsString('name="requestlimit_messages_limit"', $tutor);
        $this->assertStringContainsString('name="requestlimit_messages_windowvalue"', $tutor);
        $this->assertStringContainsString('name="requestlimit_messages_single"', $tutor);
        $this->assertStringContainsString(
            get_string('pluginsettings_requestlimit_heading_messages', 'aiprovider_datacurso'),
            $tutor
        );
        $this->assertStringNotContainsString('requestlimit_messages', $other);
    }

    /**
     * The messages limit is saved apart from the conversations limit, and it is reloaded.
     */
    public function test_saving_the_messages_limit_does_not_touch_the_conversations_limit(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        plugin_settings_form::save('local_dttutor', (object) [
            'requestlimit_messages_enable' => 1,
            'requestlimit_messages_limit' => 7,
            'requestlimit_messages_windowvalue' => 2,
            'requestlimit_messages_windowunit' => 'hours',
        ]);

        $current = plugin_settings_form::current_data('local_dttutor');
        $this->assertSame(7, $current['requestlimit_messages_limit']);
        $this->assertSame(2, $current['requestlimit_messages_windowvalue']);
        $this->assertSame('hours', $current['requestlimit_messages_windowunit']);
        $this->assertSame(10, $current['requestlimit_limit']);
        $this->assertSame('7', get_config('aiprovider_datacurso', 'ratelimit_local_dttutor_messages_requests_limit'));
    }

    /**
     * The messages limit must be at least 1, like every request limit.
     */
    public function test_the_messages_limit_must_be_positive(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $form = new plugin_settings_form(null, ['component' => 'local_dttutor']);

        $errors = $form->validation([
            'requestlimit_messages_limit' => 0,
            'requestlimit_messages_windowvalue' => 0,
        ], []);

        $this->assertArrayHasKey('requestlimit_messages_limit', $errors);
        $this->assertArrayHasKey('requestlimit_messages_windowgroup', $errors);
    }

    /**
     * The messages counter does not make the consistency check warn: it counts messages, with no credit per action.
     */
    public function test_no_limit_conflict_warning_for_the_tutor_by_default(): void {
        $this->resetAfterTest();

        $this->assertNull(plugin_settings_form::get_limit_warning('local_dttutor'));
        $this->assertNull(limit_consistency::get_warning(self::COUNTER));
    }

    /**
     * Every language pack has the strings of the section: translated in English and Spanish, English in the others.
     *
     * @dataProvider language_packs_provider
     * @param string $language Language pack.
     */
    public function test_every_language_pack_has_the_strings(string $language): void {
        global $CFG;
        $string = [];
        include($CFG->dirroot . "/ai/provider/datacurso/lang/{$language}/aiprovider_datacurso.php");

        $this->assertArrayHasKey('pluginsettings_requestlimit_heading_messages', $string);
        $this->assertArrayHasKey('pluginsettings_requestlimit_servicecounted', $string);
        $this->assertNotSame('', $string['pluginsettings_requestlimit_heading_messages']);
    }

    /**
     * Language packs of the plugin.
     *
     * @return array
     */
    public static function language_packs_provider(): array {
        return [
            'en' => ['en'], 'es' => ['es'], 'de' => ['de'], 'fr' => ['fr'], 'id' => ['id'], 'pt_br' => ['pt_br'], 'ru' => ['ru'],
        ];
    }
}
