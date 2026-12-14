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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/unavailable_lock_factory.php');

/**
 * Tests for the per-user request limit enforced before a request leaves Moodle.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\request_limiter
 */
final class request_limiter_test extends \advanced_testcase {
    /** @var string Service used by most tests. */
    private const SERVICE = 'local_socialcert';

    /**
     * Switch the request limit of a service on.
     *
     * @param string $serviceid Service id.
     * @param int $limit Requests allowed per window.
     * @param int $value Window length.
     * @param string $unit Window unit.
     */
    private function enable_limit(string $serviceid, int $limit, int $value = 1, string $unit = 'days'): void {
        limit_settings::save_request_settings($serviceid, true, $limit, $value, $unit);
    }

    /**
     * The limit lets a user send up to the limit and refuses the next one.
     */
    public function test_allows_up_to_the_limit_then_refuses(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(self::SERVICE, 3);
        $now = 1000000;

        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now));
        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now + 1));
        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now + 2));
        $this->assertGreaterThan(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now + 3));
    }

    /**
     * The refusal carries the moment the window ends: window start plus window length.
     */
    public function test_refusal_reports_the_end_of_the_window(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(self::SERVICE, 1, 2, 'hours');
        $now = 1000000;

        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now));
        $this->assertSame(
            $now + 2 * HOURSECS,
            request_limiter::consume(self::SERVICE, (int) $user->id, $now + 600)
        );
        // Refused requests do not move the window.
        $this->assertSame(
            $now + 2 * HOURSECS,
            request_limiter::consume(self::SERVICE, (int) $user->id, $now + 900)
        );
    }

    /**
     * Once the window has passed the counter starts again.
     */
    public function test_window_expiry_resets_the_counter(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(self::SERVICE, 1, 1, 'hours');
        $now = 1000000;

        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now));
        $this->assertGreaterThan(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now + HOURSECS - 1));

        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now + HOURSECS));
        $row = $DB->get_record('aiprovider_datacurso_reqlimit', ['userid' => $user->id, 'service' => self::SERVICE]);
        $this->assertSame($now + HOURSECS, (int) $row->windowstart);
        $this->assertSame(1, (int) $row->requests);
        $this->assertGreaterThan(0, request_limiter::consume(self::SERVICE, (int) $user->id, $now + HOURSECS + 1));
    }

    /**
     * Each user has their own counter.
     */
    public function test_users_are_isolated(): void {
        $this->resetAfterTest();
        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();
        $this->enable_limit(self::SERVICE, 1);

        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $first->id, 1000));
        $this->assertGreaterThan(0, request_limiter::consume(self::SERVICE, (int) $first->id, 1001));
        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $second->id, 1002));
    }

    /**
     * Each service has its own counter and its own configuration.
     */
    public function test_services_are_isolated(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(self::SERVICE, 1);
        $this->enable_limit('local_forum_ai', 2);

        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, 1000));
        $this->assertGreaterThan(0, request_limiter::consume(self::SERVICE, (int) $user->id, 1001));
        $this->assertSame(0, request_limiter::consume('local_forum_ai', (int) $user->id, 1002));
        $this->assertSame(0, request_limiter::consume('local_forum_ai', (int) $user->id, 1003));
        $this->assertGreaterThan(0, request_limiter::consume('local_forum_ai', (int) $user->id, 1004));
        // Another service keeps its own counter, which is on by default with a higher limit.
        $this->assertSame(0, request_limiter::consume('local_dttutor', (int) $user->id, 1005));
    }

    /**
     * With the limit explicitly turned off nothing is counted.
     */
    public function test_disabled_limit_is_unlimited_and_stores_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        limit_settings::save_request_settings(self::SERVICE, false, 1, 1, 'hours');

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, 1000 + $i));
        }
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit'));
    }

    /**
     * Requests without a user (cli, cron, system) and requests to an unmapped path are not limited.
     */
    public function test_no_user_or_no_service_is_unlimited(): void {
        global $DB;
        $this->resetAfterTest();
        $this->enable_limit(self::SERVICE, 1);

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(0, request_limiter::consume(self::SERVICE, 0, 1000 + $i));
            $this->assertSame(0, request_limiter::consume(null, 5, 1000 + $i));
        }
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit'));
    }

    /**
     * The service is resolved from the request path, as the credit limit does.
     */
    public function test_consume_for_path_resolves_the_service(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(self::SERVICE, 1);

        $this->assertSame(0, request_limiter::consume_for_path('/certificate/generate', (int) $user->id, 1000));
        $this->assertGreaterThan(0, request_limiter::consume_for_path('/certificate/other', (int) $user->id, 1001));
        // Another service has its own counter, on by default with a higher limit.
        $this->assertSame(0, request_limiter::consume_for_path('/forum/summary', (int) $user->id, 1002));
        $this->assertSame(0, request_limiter::consume_for_path('/unmapped/path', (int) $user->id, 1003));
    }

    /**
     * Lowering the limit below what a user already sent refuses further requests until the window ends.
     */
    public function test_a_lowered_limit_applies_to_the_open_window(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(self::SERVICE, 5);
        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, 1000));
        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, 1001));

        $this->enable_limit(self::SERVICE, 1);
        $this->assertGreaterThan(0, request_limiter::consume(self::SERVICE, (int) $user->id, 1002));
    }

    /**
     * When the lock cannot be obtained the request is refused (fail closed) and nothing is counted.
     */
    public function test_refuses_when_the_lock_cannot_be_obtained(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(self::SERVICE, 5);

        // A factory that never grants the lock stands for a lock that stays held by another request.
        $CFG->lock_factory = '\aiprovider_datacurso\local\unavailable_lock_factory';

        $now = 1000;
        $resetat = request_limiter::consume(self::SERVICE, (int) $user->id, $now, 1);

        $this->assertGreaterThan($now, $resetat);
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_reqlimit'));
    }

    /**
     * The refusal message is the same text the service refusal shows, with the date to try again.
     */
    public function test_refusal_message_matches_the_service_refusal(): void {
        $resetat = 1700000000;

        $this->assertSame(
            get_string(
                'error_ratelimit_exceeded',
                'aiprovider_datacurso',
                userdate($resetat, get_string('strftimedatetime', 'langconfig'))
            ),
            request_limiter::get_refusal_message($resetat)
        );
    }

    /**
     * Every suite service is limited on the outbound paths, with its own default, even when nothing was configured.
     */
    public function test_every_suite_service_is_limited_by_default(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $now = 1000;

        $this->assertTrue(request_limiter::is_supported('local_socialcert'));
        $this->assertTrue(request_limiter::is_supported('local_coursegen'));
        $this->assertFalse(request_limiter::is_supported('local_unknown'));
        $this->assertFalse(request_limiter::is_supported(null));

        // Path of a request that counts, and the limit documented for its service.
        $cases = [
            'local_socialcert' => ['/certificate/answer', 5],
            'local_datacurso_ratings' => ['/rating/query', 10],
            'report_lifestory' => ['/story/analysis', 10],
            'local_forum_ai' => ['/forum/chat/v2', 30],
            'local_assign_ai' => ['/assign/answer', 100],
            'local_dttutor' => ['/chat/start/v2', 10],
            'local_coursegen' => ['/course/init', 5],
            'local_coursedynamicrules' => ['/activity/init', 200, 'local_coursedynamicrules'],
            'local_jedomi' => ['/jedomi/v1/chat/completions', 100],
            'aiprovider_datacurso' => ['/provider/chat/completions', 10],
        ];
        foreach ($cases as $service => $case) {
            [$path, $limit] = $case;
            $caller = $case[2] ?? null;
            for ($i = 0; $i < $limit; $i++) {
                $this->assertSame(
                    0,
                    request_limiter::consume_for_path($path, (int) $user->id, $now + $i, $caller),
                    "$service request " . ($i + 1)
                );
            }
            $this->assertGreaterThan(
                0,
                request_limiter::consume_for_path($path, (int) $user->id, $now + $limit, $caller),
                "$service must refuse the request after $limit"
            );
        }
    }

    /**
     * Nothing is stored when the administrator configured nothing, and an explicit "off" still turns the limit off.
     */
    public function test_default_on_without_config_and_explicit_off_is_honoured(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->assertFalse(get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_enable'));

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(0, request_limiter::consume_for_path('/certificate/answer', (int) $user->id, 1000 + $i));
        }
        $this->assertGreaterThan(0, request_limiter::consume_for_path('/certificate/answer', (int) $user->id, 1010));

        set_config('ratelimit_local_socialcert_requests_enable', 0, 'aiprovider_datacurso');
        for ($i = 0; $i < 20; $i++) {
            $this->assertSame(0, request_limiter::consume_for_path('/certificate/answer', (int) $user->id, 1020 + $i));
        }
    }

    /**
     * Only the start of a flow counts for Course Creator AI and Tutor AI; the other requests of the flow never do.
     */
    public function test_only_flow_starts_count_for_coursegen_and_dttutor(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        limit_settings::save_request_settings('local_coursegen', true, 1, 1, 'days');
        limit_settings::save_request_settings('local_dttutor', true, 1, 1, 'days');

        $this->assertSame(0, request_limiter::consume_for_path('/course/init', (int) $user->id, 1000, 'local_coursegen'));
        // Whatever else the flow asks for does not consume, and is never refused.
        $followups = [
            '/course/feedback', '/course/result/abc', '/course/state/abc', '/course/sillabus/upload',
            '/context/upload-model-context',
        ];
        foreach ($followups as $path) {
            for ($i = 0; $i < 3; $i++) {
                $refused = request_limiter::consume_for_path($path, (int) $user->id, 1001 + $i, 'local_coursegen');
                $this->assertSame(0, $refused, $path);
            }
        }
        // A second course is refused.
        $this->assertGreaterThan(0, request_limiter::consume_for_path('/course/init', (int) $user->id, 1010, 'local_coursegen'));

        $this->assertSame(0, request_limiter::consume_for_path('/chat/start/v2', (int) $user->id, 1000));
        foreach (['/chat/messages/append/v2', '/chat/session/abc', '/provider/chat/completions'] as $path) {
            for ($i = 0; $i < 3; $i++) {
                $refused = request_limiter::consume_for_path($path, (int) $user->id, 1001 + $i, 'local_dttutor');
                $this->assertSame(0, $refused, $path);
            }
        }
        $this->assertGreaterThan(0, request_limiter::consume_for_path('/chat/start/v2', (int) $user->id, 1010));
    }

    /**
     * The routes of `/activity/` belong to the plugin that calls them, and each one has its own counter.
     */
    public function test_activity_routes_are_split_by_the_calling_component(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        limit_settings::save_request_settings('local_coursegen_activity', true, 1, 1, 'days');
        limit_settings::save_request_settings('local_coursedynamicrules', true, 1, 1, 'days');
        $id = (int) $user->id;

        $this->assertSame('local_coursegen_activity', request_limiter::resolve_counter('/activity/init', 'local_coursegen'));
        $this->assertSame(
            'local_coursedynamicrules',
            request_limiter::resolve_counter('/activity/init', 'local_coursedynamicrules')
        );
        $this->assertNull(request_limiter::resolve_counter('/activity/init'));
        $this->assertNull(request_limiter::resolve_counter('/activity/init', 'local_forum_ai'));

        $this->assertSame(0, request_limiter::consume_for_path('/activity/init', $id, 1000, 'local_coursegen'));
        $this->assertGreaterThan(0, request_limiter::consume_for_path('/activity/init', $id, 1001, 'local_coursegen'));
        // Smart Rules AI is not affected by what Course Creator AI used, and the other way round.
        $this->assertSame(0, request_limiter::consume_for_path('/activity/init', $id, 1002, 'local_coursedynamicrules'));
        $this->assertGreaterThan(0, request_limiter::consume_for_path('/activity/init', $id, 1003, 'local_coursedynamicrules'));
        // The rest of an activity flow does not count for either.
        $this->assertSame(0, request_limiter::consume_for_path('/activity/feedback', $id, 1004, 'local_coursegen'));
        $this->assertSame(0, request_limiter::consume_for_path('/activity/result/x', $id, 1005, 'local_coursedynamicrules'));
    }

    /**
     * A privacy path is never limited, even when the limit of the service is exhausted.
     */
    public function test_privacy_paths_are_never_limited(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        limit_settings::save_request_settings('local_coursegen', true, 1, 1, 'days');
        limit_settings::save_request_settings('local_socialcert', true, 1, 1, 'days');
        $id = (int) $user->id;
        $this->assertSame(0, request_limiter::consume_for_path('/course/init', $id, 1000, 'local_coursegen'));
        $this->assertGreaterThan(0, request_limiter::consume_for_path('/course/init', $id, 1001, 'local_coursegen'));

        foreach (['/privacy/delete', '/privacy/export', '/course/privacy/delete', '/certificate/privacy/delete'] as $path) {
            $this->assertNull(request_limiter::resolve_counter($path, 'local_coursegen'), $path);
            for ($i = 0; $i < 3; $i++) {
                $this->assertSame(0, request_limiter::consume_for_path($path, $id, 1002 + $i, 'local_coursegen'), $path);
            }
        }
    }

    /**
     * The provider counts the images of the core AI actions apart from texts and summaries.
     */
    public function test_provider_images_have_their_own_counter(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $id = (int) $user->id;

        $this->assertSame('aiprovider_datacurso', request_limiter::resolve_counter('/provider/chat/completions'));
        $this->assertSame('aiprovider_datacurso_image', request_limiter::resolve_counter('/provider/images/generations'));

        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(0, request_limiter::consume_for_path('/provider/images/generations', $id, 1000 + $i));
        }
        $this->assertGreaterThan(0, request_limiter::consume_for_path('/provider/images/generations', $id, 1010));
        // Texts have their own, untouched, counter.
        $this->assertSame(0, request_limiter::consume_for_path('/provider/chat/completions', $id, 1011));
    }

    /**
     * A follow-up of a flow that was already counted does not count again, but only after something was counted: the
     * mark never opens a flow for free.
     */
    public function test_a_follow_up_does_not_count_but_never_starts_a_flow(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $id = (int) $user->id;
        limit_settings::save_request_settings('local_jedomi', true, 2, 1, 'days');
        $path = '/jedomi/v1/chat/completions';

        // The mark without a counted request counts as the start of a flow.
        $this->assertSame(0, request_limiter::consume_for_path($path, $id, 1000, null, true));
        $this->assertSame(1, (int) $DB->get_field('aiprovider_datacurso_reqlimit', 'requests', ['userid' => $id]));

        // The follow-up rounds of that question do not consume.
        for ($i = 0; $i < 6; $i++) {
            $this->assertSame(0, request_limiter::consume_for_path($path, $id, 1001 + $i, null, true));
        }
        $this->assertSame(1, (int) $DB->get_field('aiprovider_datacurso_reqlimit', 'requests', ['userid' => $id]));

        // A second question counts; the third is refused, and its rounds still go through only for the counted one.
        $this->assertSame(0, request_limiter::consume_for_path($path, $id, 1010));
        $this->assertGreaterThan(0, request_limiter::consume_for_path($path, $id, 1011));
        $this->assertSame(0, request_limiter::consume_for_path($path, $id, 1012, null, true));

        // Once the window ended, a follow-up has nothing counted before it and counts as a start.
        $this->assertSame(0, request_limiter::consume_for_path($path, $id, 1000 + DAYSECS + 5, null, true));
        $this->assertSame(1, (int) $DB->get_field('aiprovider_datacurso_reqlimit', 'requests', ['userid' => $id]));
    }
}
