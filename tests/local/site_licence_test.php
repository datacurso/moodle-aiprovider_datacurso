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

use aiprovider_datacurso\httpclient\fake_curl;
use aiprovider_datacurso\httpclient\fake_site_config_client;
use aiprovider_datacurso\httpclient\fake_transport_client;
use aiprovider_datacurso\local\service\site_config_service;
use aiprovider_datacurso\resolved_region;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/fake_site_config_client.php');
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/fake_transport_client.php');
require_once($CFG->dirroot . '/ai/provider/datacurso/tests/fixtures/resolved_region.php');

/**
 * Licences per tenant: which ones are registered, with which limits, and which are asked by the privacy operations.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\site_licence
 * @covers     \aiprovider_datacurso\local\site_config_body
 * @covers     \aiprovider_datacurso\local\service\site_config_service
 * @covers     \aiprovider_datacurso\local\site_config_secret
 * @covers     \aiprovider_datacurso\local\remote_privacy
 */
final class site_licence_test extends \advanced_testcase {
    /** @var int Tenant with its own licence. */
    private int $owntenant;

    /** @var int Tenant that uses the site licence. */
    private int $sharingtenant;

    /** @var int Default tenant, which uses the site licence too. */
    private int $defaulttenant;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        if (!tenant_resolver::is_tenancy_available()) {
            $this->markTestSkipped('Needs Moodle Workplace tenancy.');
        }
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'site-key', 'aiprovider_datacurso');

        $this->defaulttenant = \tool_tenant\tenancy::get_default_tenant_id();
        $generator = $this->getDataGenerator()->get_plugin_generator('tool_tenant');
        $this->owntenant = (int) $generator->create_tenant()->id;
        $this->sharingtenant = (int) $generator->create_tenant()->id;
        tenant_config::set('aiprovider_datacurso', $this->owntenant, 'licensekey', 'tenant-key');
    }

    /**
     * The licence of a tenant is its own one, else the site licence.
     */
    public function test_get_returns_the_licence_of_the_tenant(): void {
        $this->assertSame('tenant-key', site_licence::get($this->owntenant));
        $this->assertSame('site-key', site_licence::get($this->sharingtenant));
        $this->assertSame('site-key', site_licence::get());

        unset_config('licensekey', 'aiprovider_datacurso');
        $this->assertSame('', site_licence::get($this->sharingtenant));
    }

    /**
     * Each distinct licence is listed once, with the tenants that use it; a disabled tenant is left out.
     */
    public function test_in_use_groups_the_tenants_by_licence(): void {
        $groups = array_column(site_licence::in_use(), 'tenantids', 'licence');

        $this->assertEqualsCanonicalizing(['site-key', 'tenant-key'], array_keys($groups));
        $this->assertSame([$this->owntenant], $groups['tenant-key']);
        $this->assertEqualsCanonicalizing([$this->defaulttenant, $this->sharingtenant], $groups['site-key']);

        provider_status::set_tenant_enabled($this->owntenant, false);
        $this->assertSame(['site-key'], array_column(site_licence::in_use(), 'licence'));
        // The licence may still hold data of its users.
        $this->assertSame(['site-key', 'tenant-key'], site_licence::all());
    }

    /**
     * Tenants that share a licence register the most restrictive combination; another licence keeps its own values.
     */
    public function test_shared_licence_registers_the_most_restrictive_limits(): void {
        limit_settings::save_request_settings('local_socialcert', true, 20, 1, 'hours', $this->defaulttenant);
        limit_settings::save_request_settings('local_socialcert', true, 3, 1, 'hours', $this->sharingtenant);
        limit_settings::save_request_settings('local_socialcert', true, 8, 2, 'days', $this->owntenant);
        limit_settings::save_single_request('local_socialcert', false, $this->defaulttenant);
        limit_settings::save_single_request('local_socialcert', true, $this->sharingtenant);

        $shared = site_config_body::build([$this->defaulttenant, $this->sharingtenant])['request_limits']['local_socialcert'];
        $this->assertSame(['enable' => true, 'limit' => 3, 'window_seconds' => 3600, 'single' => true], $shared);

        $own = site_config_body::build([$this->owntenant])['request_limits']['local_socialcert'];
        $this->assertSame(8, $own['limit']);
        $this->assertSame(2 * DAYSECS, $own['window_seconds']);
    }

    /**
     * The credit limit travels with each request, so a shared licence never tightens a tenant with another's.
     */
    public function test_shared_licence_registers_the_loosest_credit_limit(): void {
        $component = 'aiprovider_datacurso';
        limit_settings::save_credit_settings($component, true, 100, 1, 'days', [], $this->defaulttenant);
        limit_settings::save_credit_settings($component, true, 5, 2, 'days', [], $this->sharingtenant);

        $shared = site_config_body::build([$this->defaulttenant, $this->sharingtenant])['credit_limit'];
        $this->assertSame(['enable' => true, 'limit' => 100, 'window_seconds' => DAYSECS], $shared);

        limit_settings::save_credit_settings($component, false, 5, 1, 'days', [], $this->sharingtenant);
        $this->assertFalse(site_config_body::build([$this->defaulttenant, $this->sharingtenant])['credit_limit']['enable']);
    }

    /**
     * Every licence is registered with its own signature and keeps its own state.
     */
    public function test_each_licence_is_registered_and_keeps_its_own_state(): void {
        $curl = new fake_curl();
        $curl->enqueue('{"ok":true}');
        $curl->enqueue('{"ok":true}');
        $licences = [];
        $service = new site_config_service(
            function (string $licensekey, string $secret) use ($curl, &$licences) {
                $licences[] = $licensekey;
                return new fake_site_config_client($curl, $licensekey, $secret);
            }
        );

        $this->assertNull($service->sync());

        $this->assertEqualsCanonicalizing(['site-key', 'tenant-key'], $licences);
        $this->assertTrue(site_config_secret::is_registered('site-key'));
        $this->assertTrue(site_config_secret::is_registered('tenant-key'));

        // A tenant registers only its own licence, and a failure of it is kept until it succeeds.
        $licences = [];
        $curl->enqueue('{"detail":"nope"}', 409);
        $this->assertSame(site_config_service::ERROR_CONFLICT, $service->sync($this->owntenant));
        $this->resetDebugging();
        $this->assertSame(['tenant-key'], $licences);
        $this->assertSame(site_config_service::ERROR_CONFLICT, get_config('aiprovider_datacurso', 'siteconfig_lasterror'));

        $curl->enqueue('{"ok":true}');
        $this->assertNull($service->sync($this->sharingtenant));
        $this->assertSame(site_config_service::ERROR_CONFLICT, get_config('aiprovider_datacurso', 'siteconfig_lasterror'));
        $curl->enqueue('{"ok":true}');
        $this->assertNull($service->sync($this->owntenant));
        $this->assertFalse(get_config('aiprovider_datacurso', 'siteconfig_lasterror'));
    }

    /**
     * An erasure is sent with the licence of the user's tenant first and then with every other licence.
     */
    public function test_erasure_uses_every_licence_that_may_hold_the_data(): void {
        resolved_region::keep('site-key');
        outbound_privacy::get_pseudonym_secret();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->get_plugin_generator('tool_tenant')->allocate_user($user->id, $this->owntenant);

        $asked = [];
        $operation = new remote_privacy(
            function (string $licence, ?int $tenantid) use (&$asked) {
                $asked[] = [$licence, $tenantid];
                return new fake_transport_client(new fake_curl(), 'aiprovider_datacurso');
            },
            fn() => new fake_transport_client(new fake_curl())
        );
        remote_privacy::reset_circuit_breaker();

        $operation->erase_pseudonym(str_repeat('a', 32), [remote_privacy::STORE_COURSE_SERVICE_COURSEGEN], false, $this->owntenant);
        // The fake transports answer nothing, which the client reports.
        $this->resetDebugging();

        $this->assertSame([['tenant-key', $this->owntenant], ['site-key', $this->owntenant]], $asked);
        remote_privacy::reset_circuit_breaker();
    }
}
