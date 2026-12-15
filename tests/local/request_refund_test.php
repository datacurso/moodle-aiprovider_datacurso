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

/**
 * Giving back the use that the request limit counted before a request was sent.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\request_limiter
 * @covers \aiprovider_datacurso\local\request_use
 */
final class request_refund_test extends \advanced_testcase {
    /** @var string Service used by the tests. */
    private const SERVICE = 'local_socialcert';

    /** @var int Moment the first use is counted. */
    private const NOW = 1000000;

    /**
     * Switch the request limit of the service on.
     *
     * @param int $limit Requests allowed per window.
     */
    private function enable_limit(int $limit): void {
        limit_settings::save_request_settings(self::SERVICE, true, $limit, 1, 'days');
    }

    /**
     * Number of uses stored for a user, null when the user has no row.
     *
     * @param int $userid Moodle user id.
     * @return int|null
     */
    private function stored_requests(int $userid): ?int {
        global $DB;
        $row = $DB->get_record(request_limiter::TABLE, ['userid' => $userid, 'service' => self::SERVICE]);
        if (!$row) {
            return null;
        }
        return (int) $row->requests;
    }

    /**
     * A counted use is given back, and the user can use it again.
     */
    public function test_refund_gives_back_the_counted_use(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(2);

        $first = request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW);
        $second = request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW + 1);
        $this->assertSame(2, $this->stored_requests((int) $user->id));

        request_limiter::refund($second);

        $this->assertSame(1, $this->stored_requests((int) $user->id));
        $this->assertTrue($first->counted);
        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, self::NOW + 2));
    }

    /**
     * Giving back the same use twice gives back one use only.
     */
    public function test_refund_is_idempotent(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(5);

        request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW);
        $second = request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW + 1);

        request_limiter::refund($second);
        request_limiter::refund($second);

        $this->assertSame(1, $this->stored_requests((int) $user->id));
    }

    /**
     * A refusal of the limit of the site counted nothing, so there is nothing to give back.
     */
    public function test_a_refusal_of_the_site_limit_is_not_refundable(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(1);
        request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW);

        $refused = request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW + 1);
        request_limiter::refund($refused);

        $this->assertFalse($refused->counted);
        $this->assertGreaterThan(0, $refused->resetat);
        $this->assertSame(1, $this->stored_requests((int) $user->id));
    }

    /**
     * A follow-up of a flow already counted counts nothing, so it gives nothing back.
     */
    public function test_a_followup_of_a_counted_flow_is_not_refundable(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(5);
        request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW);

        $followup = request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW + 1, followup: true);
        request_limiter::refund($followup);

        $this->assertFalse($followup->counted);
        $this->assertSame(1, $this->stored_requests((int) $user->id));
    }

    /**
     * The first use of a user is given back and leaves a row with no uses.
     */
    public function test_refund_of_the_first_use_leaves_no_uses(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(1);

        $first = request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW);
        request_limiter::refund($first);

        $this->assertSame(0, $this->stored_requests((int) $user->id));
        $this->assertSame(0, request_limiter::consume(self::SERVICE, (int) $user->id, self::NOW + 1));
    }

    /**
     * A use of a window that already ended is not taken from the next window.
     */
    public function test_refund_does_not_touch_a_later_window(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->enable_limit(5);

        $old = request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW);
        request_limiter::reserve(self::SERVICE, (int) $user->id, self::NOW + DAYSECS + 1);

        request_limiter::refund($old);

        $this->assertSame(1, $this->stored_requests((int) $user->id));
    }

    /**
     * A request that is not limited has nothing to give back.
     *
     * @dataProvider unlimited_requests_provider
     * @param string|null $serviceid Service id.
     * @param int $userid Moodle user id.
     */
    public function test_unlimited_requests_are_not_refundable(?string $serviceid, int $userid): void {
        $this->resetAfterTest();
        $this->enable_limit(1);

        $use = request_limiter::reserve($serviceid, $userid, self::NOW);
        request_limiter::refund($use);

        $this->assertFalse($use->counted);
        $this->assertSame(0, $use->resetat);
    }

    /**
     * Requests the limit does not count.
     *
     * @return array
     */
    public static function unlimited_requests_provider(): array {
        return [
            'no service' => [null, 5],
            'empty service' => ['', 5],
            'no user' => [self::SERVICE, 0],
        ];
    }

    /**
     * The path variant tells the counter, and a path no counter claims is not refundable.
     */
    public function test_reserve_for_path_counts_the_counter_of_the_path(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        limit_settings::save_request_settings('local_forum_ai', true, 5, 1, 'days');

        $counted = request_limiter::reserve_for_path('/forum/chat/v2', (int) $user->id, self::NOW);
        $unclaimed = request_limiter::reserve_for_path('/nobody/owns/this', (int) $user->id, self::NOW);

        $this->assertTrue($counted->counted);
        $this->assertSame('local_forum_ai', $counted->serviceid);
        $this->assertFalse($unclaimed->counted);
    }
}
