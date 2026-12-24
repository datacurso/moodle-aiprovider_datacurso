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
use aiprovider_datacurso\httpclient\fake_curl;
use aiprovider_datacurso\httpclient\fake_site_config_client;
use aiprovider_datacurso\local\service\site_config_service;
use aiprovider_datacurso\task\sync_site_config;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/fake_site_config_client.php');

/**
 * What triggers the registration of the site configuration: saving settings, changing the license key and a daily task.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\form\plugin_settings_form
 * @covers     \aiprovider_datacurso\local\provider_settings
 * @covers     \aiprovider_datacurso\task\sync_site_config
 */
final class site_config_triggers_test extends \advanced_testcase {
    /**
     * Service that only counts how many times it is asked to register.
     *
     * @return site_config_service
     */
    private function spy(): site_config_service {
        return new class extends site_config_service {
            /** @var int Registrations asked for through sync(). */
            public int $syncs = 0;

            /** @var int Registrations asked for through sync_with_notice(). */
            public int $noticed = 0;

            #[\Override]
            public function sync(?int $tenantid = null): ?string {
                $this->syncs++;
                return null;
            }

            #[\Override]
            public function sync_with_notice(?int $tenantid = null): void {
                $this->noticed++;
            }
        };
    }

    /**
     * Saving the settings of a plugin registers the configuration once.
     */
    public function test_saving_plugin_settings_registers_the_site(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $spy = $this->spy();
        \core\di::set(site_config_service::class, $spy);

        plugin_settings_form::save('local_forum_ai', (object) ['enabled' => 1]);

        $this->assertSame(1, $spy->noticed);
    }

    /**
     * A failed registration never breaks the save: the values are stored and a notice is shown.
     */
    public function test_a_failed_registration_does_not_break_saving(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        set_config('licensekey', 'key-a', 'aiprovider_datacurso');
        $curl = new fake_curl();
        $curl->enqueue('{"detail":"boom"}', 500);
        \core\di::set(site_config_service::class, new site_config_service(
            fn(string $licensekey, string $secret) => new fake_site_config_client($curl, $licensekey, $secret)
        ));

        plugin_settings_form::save('local_forum_ai', (object) [
            'enabled' => 1,
            'requestlimit_enable' => 1,
            'requestlimit_limit' => 12,
        ]);
        $this->resetDebugging();

        $this->assertTrue(plugin_settings::is_enabled('local_forum_ai'));
        $this->assertSame(12, limit_settings::get_request_settings('local_forum_ai')['limit']);
        $this->assertCount(1, $curl->calls);
        $this->assertSame(12, json_decode($curl->calls[0]['params'], true)['request_limits']['local_forum_ai']['limit']);
        $notifications = \core\notification::fetch();
        $this->assertCount(1, $notifications);
        $this->assertSame(
            get_string('siteconfig_syncfailed', 'aiprovider_datacurso'),
            $notifications[0]->get_message()
        );
    }

    /**
     * Changing the license key drops the resolved region and registers the configuration for the new license.
     */
    public function test_license_key_change_registers_the_site(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config(license_region::REGION, 1, 'aiprovider_datacurso');
        $spy = $this->spy();
        \core\di::set(site_config_service::class, $spy);

        provider_settings::on_license_key_updated();

        $this->assertFalse(get_config('aiprovider_datacurso', license_region::REGION));
        $this->assertSame(1, $spy->noticed);
    }

    /**
     * The license key setting calls it when it is saved.
     */
    public function test_license_key_setting_uses_the_callback(): void {
        $setting = provider_settings::create_license_key_setting();

        $this->assertSame(
            'aiprovider_datacurso\local\provider_settings::on_license_key_updated',
            $setting->updatedcallback
        );
    }

    /**
     * The daily task registers the configuration.
     */
    public function test_the_task_registers_the_site(): void {
        $this->resetAfterTest();
        $spy = $this->spy();
        \core\di::set(site_config_service::class, $spy);

        $this->expectOutputString("Site configuration registered.\n");
        (new sync_site_config())->execute();

        $this->assertSame(1, $spy->syncs);
        $this->assertNotEmpty((new sync_site_config())->get_name());
    }

    /**
     * The task is declared and runs once a day.
     */
    public function test_the_task_is_scheduled_daily(): void {
        $this->resetAfterTest();
        \core\task\manager::reset_scheduled_tasks_for_component('aiprovider_datacurso');

        $task = \core\task\manager::get_scheduled_task(sync_site_config::class);

        $this->assertNotNull($task);
        $this->assertSame('*', $task->get_day());
        $this->assertSame('*', $task->get_month());
        $this->assertSame('*', $task->get_day_of_week());
        $this->assertNotSame('*', $task->get_hour());
        $this->assertNotSame('*', $task->get_minute());
    }
}
