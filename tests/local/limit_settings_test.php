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

require_once(__DIR__ . '/../fixtures/request_limit_config.php');

/**
 * Tests for the credit limit and request limit settings of a service, kept per tenant (Moodle Workplace).
 *
 * The site scope (tenant_resolver::NO_TENANT) keeps the config names and encodings of the Moodle 4.5 line, which every
 * tenant without values of its own inherits; a tenant keeps its own flat values in the tenant configuration table.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \aiprovider_datacurso\local\limit_settings
 */
final class limit_settings_test extends \advanced_testcase {
    /**
     * Without anything saved a tenant gets the documented default, which is on.
     */
    public function test_nothing_saved_means_the_documented_default(): void {
        $this->resetAfterTest();

        $this->assertSame([
            'enable' => 1,
            'limit' => 5,
            'windowvalue' => 1,
            'windowunit' => 'hours',
        ], limit_settings::get_request_settings('local_socialcert', 42));
    }

    /**
     * Each tenant keeps its own request limit.
     */
    public function test_the_limit_is_tenant_scoped(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', true, 7, 3, 'minutes', 42);

        $this->assertSame([
            'enable' => 1,
            'limit' => 7,
            'windowvalue' => 3,
            'windowunit' => 'minutes',
        ], limit_settings::get_request_settings('local_socialcert', 42));
        $this->assertSame(5, limit_settings::get_request_settings('local_socialcert', 43)['limit']);
        $this->assertSame(5, limit_settings::get_request_settings('local_coursegen', 42)['limit']);
        $this->assertSame('days', limit_settings::get_request_settings('local_coursegen', 42)['windowunit']);
    }

    /**
     * A tenant that saved nothing inherits the site-wide value.
     */
    public function test_a_tenant_without_its_own_value_inherits_the_site_value(): void {
        $this->resetAfterTest();
        set_config('ratelimit_local_socialcert_requests_enable', 1, 'aiprovider_datacurso');
        set_config('ratelimit_local_socialcert_requests_limit', 4, 'aiprovider_datacurso');

        $settings = limit_settings::get_request_settings('local_socialcert', 99);
        $this->assertSame(1, $settings['enable']);
        $this->assertSame(4, $settings['limit']);
    }

    /**
     * Invalid values are normalised when read.
     */
    public function test_invalid_values_are_normalised_when_read(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', true, -4, 0, 'weeks', 42);

        $settings = limit_settings::get_request_settings('local_socialcert', 42);
        $this->assertSame(1, $settings['limit']);
        $this->assertSame(1, $settings['windowvalue']);
        $this->assertSame('hours', $settings['windowunit']);
    }

    /**
     * Window lengths in seconds.
     */
    public function test_window_seconds(): void {
        $this->assertSame(2 * MINSECS, limit_settings::window_seconds(2, 'minutes'));
        $this->assertSame(3 * HOURSECS, limit_settings::window_seconds(3, 'hours'));
        $this->assertSame(DAYSECS, limit_settings::window_seconds(1, 'days'));
        $this->assertSame(HOURSECS, limit_settings::window_seconds(0, 'unknown'));
    }

    /**
     * The limit registered for a licence is the one of the tenant that uses it.
     */
    public function test_the_registered_limit_is_the_one_of_the_tenant(): void {
        $this->resetAfterTest();
        if (!tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Tenants exist only on Moodle Workplace.');
        }
        $tenants = $this->getDataGenerator()->get_plugin_generator('tool_tenant');
        $limited = (int) $tenants->create_tenant()->id;
        $free = (int) $tenants->create_tenant()->id;
        request_limit_config::save('local_socialcert', true, 1, 1, 'days', $limited);

        $this->assertSame(1, site_config_body::build([$limited])['request_limits']['local_socialcert']['limit']);
        $this->assertSame(5, site_config_body::build([$free])['request_limits']['local_socialcert']['limit']);
    }

    /**
     * Fetch the config_log rows written by this plugin for a setting name, newest first.
     *
     * @param string $name
     * @return \stdClass[]
     */
    private function config_log_rows(string $name): array {
        global $DB;
        return array_values($DB->get_records('config_log', ['plugin' => 'aiprovider_datacurso', 'name' => $name], 'id DESC'));
    }

    /**
     * Without saved values the credit limit is off and shows the catalog defaults.
     */
    public function test_credit_settings_default_to_the_catalog(): void {
        $this->resetAfterTest();

        $settings = limit_settings::get_credit_settings('local_coursegen', 42);

        $this->assertSame(0, $settings['enable']);
        $this->assertSame(2000, $settings['limit']);
        $this->assertSame(1, $settings['windowvalue']);
        $this->assertSame('hours', $settings['windowunit']);
        $this->assertSame(
            ['course_image' => 2000, 'course_noimage' => 1000, 'activity_image' => 100, 'activity_noimage' => 50],
            $settings['credit']
        );
    }

    /**
     * Saving the site scope writes the config names and encodings of the Moodle 4.5 line and reloads them.
     */
    public function test_site_credit_settings_round_trip_with_the_historical_names(): void {
        $this->resetAfterTest();

        limit_settings::save_credit_settings(
            'local_coursegen',
            true,
            250,
            3,
            'days',
            ['course_image' => 1500],
            tenant_resolver::NO_TENANT
        );

        $this->assertSame('1', get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_enable'));
        $this->assertSame('250', get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_limit'));
        $this->assertSame(
            ['value' => 3, 'unit' => 'days'],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_window'), true)
        );
        $this->assertSame(
            ['course_image' => 1500],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_creditperaction'), true)
        );

        $settings = limit_settings::get_credit_settings('local_coursegen', tenant_resolver::NO_TENANT);
        $this->assertSame(1, $settings['enable']);
        $this->assertSame(250, $settings['limit']);
        $this->assertSame(3, $settings['windowvalue']);
        $this->assertSame('days', $settings['windowunit']);
        $this->assertSame(1500, $settings['credit']['course_image']);
    }

    /**
     * A tenant keeps its own credit limit, in the flat names the limiter reads, and the site values stay untouched.
     */
    public function test_tenant_credit_settings_are_kept_per_tenant(): void {
        $this->resetAfterTest();
        limit_settings::save_credit_settings('local_coursegen', true, 100, 1, 'hours', [], tenant_resolver::NO_TENANT);

        limit_settings::save_credit_settings('local_coursegen', true, 250, 3, 'days', ['course_image' => 1500], 42);
        limit_settings::save_credit_settings('local_coursegen', false, 9, 2, 'minutes', ['course_image' => 7], 43);

        $this->assertSame('250', tenant_config::get_stored('aiprovider_datacurso', 42, 'ratelimit_local_coursegen_limit'));
        $this->assertSame('3', tenant_config::get_stored('aiprovider_datacurso', 42, 'ratelimit_local_coursegen_window_value'));
        $this->assertSame('days', tenant_config::get_stored('aiprovider_datacurso', 42, 'ratelimit_local_coursegen_window_unit'));
        $this->assertSame(
            ['course_image' => 1500],
            json_decode(tenant_config::get_stored('aiprovider_datacurso', 42, 'ratelimit_local_coursegen_creditperaction'), true)
        );

        $first = limit_settings::get_credit_settings('local_coursegen', 42);
        $this->assertSame([1, 250, 3, 'days', 1500], [
            $first['enable'], $first['limit'], $first['windowvalue'], $first['windowunit'], $first['credit']['course_image'],
        ]);
        $second = limit_settings::get_credit_settings('local_coursegen', 43);
        $this->assertSame([0, 9, 2, 'minutes', 7], [
            $second['enable'], $second['limit'], $second['windowvalue'], $second['windowunit'], $second['credit']['course_image'],
        ]);
        // The site default is not changed by saving a tenant.
        $this->assertSame('100', get_config('aiprovider_datacurso', 'ratelimit_local_coursegen_limit'));
    }

    /**
     * A tenant that saved nothing inherits the site-wide credit limit, including its JSON window and credits.
     */
    public function test_a_tenant_without_its_own_credit_values_inherits_the_site_ones(): void {
        $this->resetAfterTest();
        limit_settings::save_credit_settings(
            'local_coursegen',
            true,
            300,
            2,
            'days',
            ['course_image' => 1200],
            tenant_resolver::NO_TENANT
        );

        $settings = limit_settings::get_credit_settings('local_coursegen', 99);

        $this->assertSame(1, $settings['enable']);
        $this->assertSame(300, $settings['limit']);
        $this->assertSame(2, $settings['windowvalue']);
        $this->assertSame('days', $settings['windowunit']);
        $this->assertSame(1200, $settings['credit']['course_image']);
    }

    /**
     * Invalid credit values are normalised on save, for the site and for a tenant.
     *
     * @dataProvider scope_provider
     * @param int $tenantid Scope to save for.
     */
    public function test_credit_settings_are_normalised_on_save(int $tenantid): void {
        $this->resetAfterTest();

        limit_settings::save_credit_settings(
            'local_coursegen',
            true,
            -5,
            0,
            'weeks',
            ['course_image' => -3, 'bogus' => 9],
            $tenantid
        );

        $settings = limit_settings::get_credit_settings('local_coursegen', $tenantid);
        $this->assertSame(0, $settings['limit']);
        $this->assertSame(1, $settings['windowvalue']);
        $this->assertSame('hours', $settings['windowunit']);
        $this->assertSame(0, $settings['credit']['course_image']);
        $this->assertArrayNotHasKey('bogus', $settings['credit']);
    }

    /**
     * The scopes the settings are saved for: the site default and a tenant.
     *
     * @return array
     */
    public static function scope_provider(): array {
        return ['site default' => [tenant_resolver::NO_TENANT], 'tenant' => [42]];
    }

    /**
     * Jedomi prefills its four actions with a {"default": N} saved before the split, for the site and for a tenant.
     */
    public function test_jedomi_actions_prefill_from_a_saved_default(): void {
        $this->resetAfterTest();

        $this->assertSame(
            ['chat' => 2, 'speech' => 2, 'transcription' => 2, 'file_read' => 2],
            limit_settings::get_credit_settings('local_jedomi', 42)['credit']
        );

        set_config('ratelimit_local_jedomi_creditperaction', json_encode(['default' => 7]), 'aiprovider_datacurso');
        $this->assertSame(
            ['chat' => 7, 'speech' => 7, 'transcription' => 7, 'file_read' => 7],
            limit_settings::get_credit_settings('local_jedomi', 42)['credit']
        );

        tenant_config::set(
            'aiprovider_datacurso',
            42,
            'ratelimit_local_jedomi_creditperaction',
            json_encode(['default' => 5, 'chat' => 9])
        );
        $this->assertSame(
            ['chat' => 9, 'speech' => 5, 'transcription' => 5, 'file_read' => 5],
            limit_settings::get_credit_settings('local_jedomi', 42)['credit']
        );
    }

    /**
     * A saved {"default": N} does not prefill the actions of a service other than Jedomi.
     */
    public function test_other_service_actions_do_not_prefill_from_a_saved_default(): void {
        $this->resetAfterTest();
        tenant_config::set('aiprovider_datacurso', 42, 'ratelimit_local_coursegen_creditperaction', json_encode(['default' => 5]));

        $this->assertSame(
            ['course_image' => 2000, 'course_noimage' => 1000, 'activity_image' => 100, 'activity_noimage' => 50],
            limit_settings::get_credit_settings('local_coursegen', 42)['credit']
        );
    }

    /**
     * Without saved values the request limit is on, with the documented default of the service.
     */
    public function test_request_settings_defaults(): void {
        $this->resetAfterTest();

        $this->assertSame(
            ['enable' => 1, 'limit' => 5, 'windowvalue' => 1, 'windowunit' => 'hours'],
            limit_settings::get_request_settings('local_socialcert')
        );
        $this->assertSame(
            ['enable' => 1, 'limit' => 30, 'windowvalue' => 1, 'windowunit' => 'days'],
            limit_settings::get_request_settings('local_forum_ai')
        );
    }

    /**
     * A stored choice wins over the default, value by value: an explicit "off" stays off and a stored limit keeps the
     * default window.
     */
    public function test_stored_request_settings_win_over_the_defaults(): void {
        $this->resetAfterTest();

        set_config('ratelimit_local_socialcert_requests_enable', 0, 'aiprovider_datacurso');
        $this->assertSame(0, limit_settings::get_request_settings('local_socialcert')['enable']);

        set_config('ratelimit_local_forum_ai_requests_limit', 7, 'aiprovider_datacurso');
        $this->assertSame(
            ['enable' => 1, 'limit' => 7, 'windowvalue' => 1, 'windowunit' => 'days'],
            limit_settings::get_request_settings('local_forum_ai')
        );
    }

    /**
     * A counter that has no default stays off and nothing breaks.
     */
    public function test_a_counter_without_default_is_off(): void {
        $this->resetAfterTest();

        $this->assertSame(
            ['enable' => 0, 'limit' => 10, 'windowvalue' => 1, 'windowunit' => 'hours'],
            limit_settings::get_request_settings('local_unknown')
        );
    }

    /**
     * The credit window saved by the former tenant form (value and unit apart) is read before the JSON one.
     */
    public function test_credit_window_in_the_former_tenant_names_is_still_read(): void {
        $this->resetAfterTest();
        tenant_config::set('aiprovider_datacurso', 42, 'ratelimit_local_coursegen_window_value', 4);
        tenant_config::set('aiprovider_datacurso', 42, 'ratelimit_local_coursegen_window_unit', 'minutes');

        $settings = limit_settings::get_credit_settings('local_coursegen', 42);
        $this->assertSame(4, $settings['windowvalue']);
        $this->assertSame('minutes', $settings['windowunit']);
    }

    /**
     * Saving the request limit of the site stores it in the names of the Moodle 4.5 line, and tenants inherit it.
     */
    public function test_site_request_settings_round_trip_and_inheritance(): void {
        $this->resetAfterTest();

        limit_settings::save_request_settings('local_socialcert', true, 4, 2, 'days', tenant_resolver::NO_TENANT);

        $this->assertSame('1', get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_enable'));
        $this->assertSame('4', get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_limit'));
        $this->assertSame(
            ['value' => 2, 'unit' => 'days'],
            json_decode(get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_window'), true)
        );
        $expected = ['enable' => 1, 'limit' => 4, 'windowvalue' => 2, 'windowunit' => 'days'];
        $this->assertSame($expected, limit_settings::get_request_settings('local_socialcert', tenant_resolver::NO_TENANT));
        $this->assertSame($expected, limit_settings::get_request_settings('local_socialcert', 77));
    }

    /**
     * A tenant keeps its own request limit in the flat names, and the other tenants and the site are not affected.
     */
    public function test_tenant_request_settings_are_kept_per_tenant(): void {
        $this->resetAfterTest();
        limit_settings::save_request_settings('local_socialcert', false, 10, 1, 'hours', tenant_resolver::NO_TENANT);

        limit_settings::save_request_settings('local_socialcert', true, 3, 30, 'minutes', 42);

        $this->assertSame(
            ['enable' => 1, 'limit' => 3, 'windowvalue' => 30, 'windowunit' => 'minutes'],
            limit_settings::get_request_settings('local_socialcert', 42)
        );
        $this->assertSame(
            '30',
            tenant_config::get_stored('aiprovider_datacurso', 42, 'ratelimit_local_socialcert_requests_window_value')
        );
        $this->assertSame(0, limit_settings::get_request_settings('local_socialcert', 43)['enable']);
        $this->assertSame(0, limit_settings::get_request_settings('local_socialcert', tenant_resolver::NO_TENANT)['enable']);
        $this->assertSame('0', get_config('aiprovider_datacurso', 'ratelimit_local_socialcert_requests_enable'));
    }

    /**
     * Request values are at least 1 whatever is submitted.
     *
     * @dataProvider scope_provider
     * @param int $tenantid Scope to save for.
     */
    public function test_request_settings_are_normalised_on_save(int $tenantid): void {
        $this->resetAfterTest();

        limit_settings::save_request_settings('local_socialcert', true, 0, 0, 'fortnights', $tenantid);

        $this->assertSame(
            ['enable' => 1, 'limit' => 1, 'windowvalue' => 1, 'windowunit' => 'hours'],
            limit_settings::get_request_settings('local_socialcert', $tenantid)
        );
    }

    /**
     * Saving the site scope replaces what the former tenant form kept for the no-tenant scope, so it is not shadowed.
     */
    public function test_saving_the_site_scope_drops_stale_no_tenant_rows(): void {
        $this->resetAfterTest();
        request_limit_config::save('local_socialcert', true, 99, 5, 'days', tenant_resolver::NO_TENANT);
        tenant_config::set('aiprovider_datacurso', tenant_resolver::NO_TENANT, 'ratelimit_local_coursegen_limit', 5);
        tenant_config::set('aiprovider_datacurso', tenant_resolver::NO_TENANT, 'ratelimit_local_coursegen_window_value', 5);

        limit_settings::save_request_settings('local_socialcert', true, 4, 2, 'hours', tenant_resolver::NO_TENANT);
        limit_settings::save_credit_settings('local_coursegen', true, 60, 2, 'hours', [], tenant_resolver::NO_TENANT);

        $this->assertSame(4, limit_settings::get_request_settings('local_socialcert', tenant_resolver::NO_TENANT)['limit']);
        $this->assertSame(2, limit_settings::get_request_settings('local_socialcert', tenant_resolver::NO_TENANT)['windowvalue']);
        $this->assertSame(60, limit_settings::get_credit_settings('local_coursegen', tenant_resolver::NO_TENANT)['limit']);
        $this->assertSame(2, limit_settings::get_credit_settings('local_coursegen', tenant_resolver::NO_TENANT)['windowvalue']);
        $this->assertNull(
            tenant_config::get_stored('aiprovider_datacurso', tenant_resolver::NO_TENANT, 'ratelimit_local_coursegen_limit')
        );
    }

    /**
     * Changes are audited and an unchanged save adds no row; a tenant change names the tenant in the log.
     */
    public function test_changes_are_audited_and_unchanged_saves_are_not(): void {
        global $DB;
        $this->resetAfterTest();

        limit_settings::save_credit_settings(
            'local_coursegen',
            true,
            250,
            3,
            'days',
            ['course_image' => 1500],
            tenant_resolver::NO_TENANT
        );
        limit_settings::save_request_settings('local_socialcert', true, 5, 2, 'hours', tenant_resolver::NO_TENANT);
        limit_settings::save_credit_settings('local_coursegen', true, 80, 3, 'days', ['course_image' => 1500], 42);

        $this->assertSame('250', $this->config_log_rows('ratelimit_local_coursegen_limit')[0]->value ?? null);
        $this->assertSame('5', $this->config_log_rows('ratelimit_local_socialcert_requests_limit')[0]->value ?? null);
        $this->assertSame('80', $this->config_log_rows('ratelimit_local_coursegen_limit (tenant 42)')[0]->value ?? null);

        $count = $DB->count_records('config_log', ['plugin' => 'aiprovider_datacurso']);
        limit_settings::save_credit_settings(
            'local_coursegen',
            true,
            250,
            3,
            'days',
            ['course_image' => 1500],
            tenant_resolver::NO_TENANT
        );
        limit_settings::save_request_settings('local_socialcert', true, 5, 2, 'hours', tenant_resolver::NO_TENANT);
        limit_settings::save_credit_settings('local_coursegen', true, 80, 3, 'days', ['course_image' => 1500], 42);
        $this->assertSame($count, $DB->count_records('config_log', ['plugin' => 'aiprovider_datacurso']));

        limit_settings::save_credit_settings('local_coursegen', true, 81, 3, 'days', ['course_image' => 1500], 42);
        $this->assertSame($count + 1, $DB->count_records('config_log', ['plugin' => 'aiprovider_datacurso']));
    }
}
