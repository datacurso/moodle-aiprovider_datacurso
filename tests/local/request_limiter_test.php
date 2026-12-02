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
require_once(__DIR__ . '/../fixtures/request_limit_config.php');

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
        request_limit_config::save($serviceid, true, $limit, $value, $unit);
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
        // A service without the limit enabled is unlimited.
        $this->assertSame(0, request_limiter::consume('local_dttutor', (int) $user->id, 1005));
    }

    /**
     * With the limit off (the default) nothing is counted.
     */
    public function test_disabled_limit_is_unlimited_and_stores_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();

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
     * Only Share Certificate AI offers the request limit; the outbound paths never limit another service, even when
     * its configuration says otherwise.
     */
    public function test_only_the_supported_services_are_limited_on_the_outbound_paths(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();

        $this->assertSame(['local_socialcert'], request_limiter::SUPPORTED_SERVICES);
        $this->assertTrue(request_limiter::is_supported('local_socialcert'));
        $this->assertFalse(request_limiter::is_supported('local_coursegen'));
        $this->assertFalse(request_limiter::is_supported(null));

        $this->enable_limit('local_coursegen', 1);
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(0, request_limiter::consume_for_path('/course/execute', (int) $user->id, 1000 + $i));
        }
    }
}
