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
 * Tests for the warning shown when the credit limit and the request limit of a plugin contradict.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\limit_consistency
 */
final class limit_consistency_test extends \advanced_testcase {
    /**
     * The request limit always stops the user before the credit limit can be reached.
     */
    public function test_credit_limit_never_reached(): void {
        // 2 requests x 3 credits = 6 credits at most, below 10.
        $this->assertSame(
            limit_consistency::CREDIT_NEVER_REACHED,
            limit_consistency::analyse(10, HOURSECS, 2, HOURSECS, 3)
        );
    }

    /**
     * The request limit allows more credits than the credit limit: the credit limit can stop the user first.
     */
    public function test_credit_limit_can_apply_first(): void {
        // 10 requests x 3 credits = 30 credits at most, above 10.
        $this->assertSame(
            limit_consistency::CREDIT_APPLIES_FIRST,
            limit_consistency::analyse(10, HOURSECS, 10, HOURSECS, 3)
        );
    }

    /**
     * Equal maximum spend and credit limit is consistent.
     */
    public function test_equal_is_consistent(): void {
        $this->assertNull(limit_consistency::analyse(9, HOURSECS, 3, HOURSECS, 3));
    }

    /**
     * Windows are normalised: a longer credit window holds several request windows.
     */
    public function test_windows_are_normalised(): void {
        // 1 request per hour, credit window of one day: 24 requests x 1 credit = 24 credits at most, below 100.
        $this->assertSame(
            limit_consistency::CREDIT_NEVER_REACHED,
            limit_consistency::analyse(100, DAYSECS, 1, HOURSECS, 1)
        );
        // 5 requests per day, credit window of one hour: all 5 can fall in the credit window: 5 x 1 = 5 credits.
        $this->assertSame(
            limit_consistency::CREDIT_APPLIES_FIRST,
            limit_consistency::analyse(4, HOURSECS, 5, DAYSECS, 1)
        );
    }

    /**
     * A credit limit of 0 means unlimited: nothing contradicts.
     */
    public function test_unlimited_credit_limit_has_no_warning(): void {
        $this->assertNull(limit_consistency::analyse(0, HOURSECS, 1, HOURSECS, 5));
    }

    /**
     * The warning of a plugin needs both limits enabled.
     */
    public function test_warning_needs_both_limits_enabled(): void {
        $this->resetAfterTest();

        $credit = ['default' => 3];
        limit_settings::save_credit_settings('local_socialcert', true, 10, 1, 'hours', $credit, tenant_resolver::NO_TENANT);
        limit_settings::save_request_settings('local_socialcert', false, 2, 1, 'hours', tenant_resolver::NO_TENANT);
        $this->assertNull(limit_consistency::get_warning('local_socialcert', tenant_resolver::NO_TENANT));

        limit_settings::save_request_settings('local_socialcert', true, 2, 1, 'hours', tenant_resolver::NO_TENANT);
        $this->assertNotNull(limit_consistency::get_warning('local_socialcert', tenant_resolver::NO_TENANT));

        limit_settings::save_credit_settings(
            'local_socialcert',
            false,
            10,
            1,
            'hours',
            ['default' => 3],
            tenant_resolver::NO_TENANT
        );
        $this->assertNull(limit_consistency::get_warning('local_socialcert', tenant_resolver::NO_TENANT));
    }

    /**
     * The warning explains which limit applies first.
     */
    public function test_warning_texts(): void {
        $this->resetAfterTest();

        limit_settings::save_credit_settings(
            'local_socialcert',
            true,
            10,
            1,
            'hours',
            ['default' => 3],
            tenant_resolver::NO_TENANT
        );
        limit_settings::save_request_settings('local_socialcert', true, 2, 1, 'hours', tenant_resolver::NO_TENANT);
        $this->assertSame(
            get_string('limitconflict_creditneverreached', 'aiprovider_datacurso'),
            limit_consistency::get_warning('local_socialcert', tenant_resolver::NO_TENANT)
        );

        limit_settings::save_request_settings('local_socialcert', true, 10, 1, 'hours', tenant_resolver::NO_TENANT);
        $this->assertSame(
            get_string('limitconflict_creditappliesfirst', 'aiprovider_datacurso'),
            limit_consistency::get_warning('local_socialcert', tenant_resolver::NO_TENANT)
        );
    }

    /**
     * A service without the request limit never has a warning, even with the settings saved.
     */
    public function test_no_warning_for_a_service_without_the_request_limit(): void {
        $this->resetAfterTest();

        limit_settings::save_credit_settings(
            'local_coursegen',
            true,
            10,
            1,
            'hours',
            ['course_image' => 3],
            tenant_resolver::NO_TENANT
        );
        limit_settings::save_request_settings('local_coursegen', true, 2, 1, 'hours', tenant_resolver::NO_TENANT);

        $this->assertNull(limit_consistency::get_warning('local_coursegen', tenant_resolver::NO_TENANT));
    }
    /**
     * The warning is read for the scope asked for: a tenant with contradicting limits gets it, another tenant does not.
     */
    public function test_warning_is_scoped_to_the_tenant(): void {
        $this->resetAfterTest();

        limit_settings::save_credit_settings('local_socialcert', true, 10, 1, 'hours', ['default' => 3], 42);
        limit_settings::save_request_settings('local_socialcert', true, 2, 1, 'hours', 42);

        $this->assertSame(
            get_string('limitconflict_creditneverreached', 'aiprovider_datacurso'),
            limit_consistency::get_warning('local_socialcert', 42)
        );
        $this->assertNull(limit_consistency::get_warning('local_socialcert', 43));
        $this->assertNull(limit_consistency::get_warning('local_socialcert', tenant_resolver::NO_TENANT));
    }

    /**
     * A service that counts flows is never compared: the credits of one request do not say what a flow costs.
     */
    public function test_no_warning_for_services_that_count_flows(): void {
        $this->resetAfterTest();

        limit_settings::save_credit_settings('local_coursegen', true, 10, 1, 'hours', ['course_image' => 3]);
        limit_settings::save_request_settings('local_coursegen', true, 2, 1, 'hours');

        $this->assertNull(limit_consistency::get_warning('local_coursegen'));
    }
}
