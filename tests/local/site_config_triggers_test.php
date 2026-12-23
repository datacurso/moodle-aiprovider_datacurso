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
use aiprovider_datacurso\task\sync_site_config_adhoc;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../fixtures/site_licence_helper.php');
require_once(__DIR__ . '/../fixtures/fake_site_config_client.php');

/**
 * What triggers the registration of the site configuration: saving settings, changing the provider instance and a daily task.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\form\plugin_settings_form
 * @covers     \aiprovider_datacurso\task\sync_site_config_adhoc
 * @covers     \aiprovider_datacurso\provider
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
            public function sync(): ?string {
                $this->syncs++;
                return null;
            }

            #[\Override]
            public function sync_with_notice(): void {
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
        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::set_key('key-a');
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
     * The registrations waiting for cron.
     *
     * @return int
     */
    private function queued(): int {
        return count(\core\task\manager::get_adhoc_tasks(sync_site_config_adhoc::class));
    }

    /**
     * Forget the queued registrations.
     */
    private function clear_queue(): void {
        global $DB;
        $DB->delete_records('task_adhoc', ['classname' => '\\' . sync_site_config_adhoc::class]);
    }

    /**
     * Creating, editing, disabling, enabling and deleting an instance with a license key queue one registration.
     */
    public function test_every_change_of_the_instance_queues_the_registration(): void {
        global $DB;
        $this->resetAfterTest();
        $manager = new \core_ai\manager($DB);

        $instance = $manager->create_provider_instance(
            classname: \aiprovider_datacurso\provider::class,
            name: 'test',
            enabled: true,
            config: ['licensekey' => 'key-a'],
        );
        $this->assertSame(1, $this->queued());
        $this->clear_queue();

        $instance = $manager->update_provider_instance($instance, ['licensekey' => 'key-b']);
        $this->assertSame(1, $this->queued());
        $this->clear_queue();

        $instance = $manager->disable_provider_instance($instance);
        $this->assertSame(1, $this->queued());
        $this->clear_queue();

        $instance = $manager->enable_provider_instance($instance);
        $this->assertSame(1, $this->queued());
        $this->clear_queue();

        $manager->delete_provider_instance($instance);
        $this->assertSame(1, $this->queued());
    }

    /**
     * Several changes before cron runs leave a single registration waiting.
     */
    public function test_several_changes_queue_one_registration(): void {
        $this->resetAfterTest();

        \aiprovider_datacurso\site_licence_helper::set_key('key-a');
        \aiprovider_datacurso\site_licence_helper::set_key('key-b');

        $this->assertSame(1, $this->queued());
    }

    /**
     * An instance without a license key has nothing to register.
     */
    public function test_an_instance_without_a_license_key_queues_nothing(): void {
        $this->resetAfterTest();

        \aiprovider_datacurso\site_licence_helper::enable(true);
        \aiprovider_datacurso\site_licence_helper::enable(false);

        $this->assertSame(0, $this->queued());
    }

    /**
     * The queued task registers the configuration.
     */
    public function test_the_adhoc_task_registers_the_site(): void {
        $this->resetAfterTest();
        $spy = $this->spy();
        \core\di::set(site_config_service::class, $spy);

        $this->expectOutputString("Site configuration registered.\n");
        (new sync_site_config_adhoc())->execute();

        $this->assertSame(1, $spy->syncs);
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
