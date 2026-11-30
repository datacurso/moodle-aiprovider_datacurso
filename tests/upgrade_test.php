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

namespace aiprovider_datacurso;

use aiprovider_datacurso\local\plugin_settings;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/upgradelib.php');
require_once($CFG->dirroot . '/ai/provider/datacurso/db/upgrade.php');

/**
 * Tests for the provider upgrade steps.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers ::xmldb_aiprovider_datacurso_upgrade
 */
final class upgrade_test extends \advanced_testcase {
    /**
     * The 2026102900 step copies the current enabled flag of each plugin into the provider.
     *
     * S4: no site changes state when it upgrades.
     */
    public function test_upgrade_copies_the_enabled_flag_of_each_plugin(): void {
        $this->resetAfterTest();

        set_config('enableforumai', '0', 'local_forum_ai');
        set_config('enabled', '0', 'local_jedomi');
        set_config('enableai', '1', 'local_socialcert');
        set_config('version', 2026102800, 'aiprovider_datacurso');

        $this->assertTrue(xmldb_aiprovider_datacurso_upgrade(2026102800));
        // XMLDB warns about the empty default of licence, declared the same in db/install.xml.
        $this->resetDebugging();
        // The savepoints mark an upgrade as running; the next test would otherwise see it.
        unset_config('upgraderunning');

        $this->assertFalse(plugin_settings::is_enabled('local_forum_ai'));
        $this->assertFalse(plugin_settings::is_enabled('local_jedomi'));
        $this->assertTrue(plugin_settings::is_enabled('local_socialcert'));
        $this->assertTrue(plugin_settings::is_enabled('local_coursegen'));
        $this->assertSame('2026113001', get_config('aiprovider_datacurso', 'version'));
    }

    /**
     * A site coming from the provider of MOODLE_405_STABLE gets the tables and columns of Workplace.
     *
     * That branch has neither the settings per tenant nor the tenant and licence of each consumption
     * record, and its version (2026110400) is above the Workplace steps that create them.
     */
    public function test_a_site_from_the_moodle_branch_gets_the_workplace_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();

        // The schema of MOODLE_405_STABLE 1.7.0: no tenant settings, no tenant nor licence per record.
        $consumption = new \xmldb_table('aiprovider_datacurso_consumption');
        $this->use_the_moodle_branch_schema();
        $DB->insert_record('aiprovider_datacurso_consumption', (object)[
            'externalid' => 7, 'userid' => 0, 'service' => 'local_dttutor', 'action' => 'chat',
            'credits' => 1, 'balance' => 9, 'timecreated' => time(),
        ]);
        set_config('version', 2026110400, 'aiprovider_datacurso');

        $this->assertTrue(xmldb_aiprovider_datacurso_upgrade(2026110400));
        // XMLDB warns about the empty default of licence, declared the same in db/install.xml.
        $this->resetDebugging();
        // The savepoints mark an upgrade as running; the next test would otherwise see it.
        unset_config('upgraderunning');

        $this->assertTrue($dbman->field_exists($consumption, 'tenant_id'));
        $this->assertTrue($dbman->field_exists($consumption, 'licence'));
        $this->assertTrue($dbman->index_exists($consumption, new \xmldb_index('tenant_id', XMLDB_INDEX_NOTUNIQUE, ['tenant_id'])));
        $this->assertTrue($dbman->table_exists('aiprovider_datacurso_tenant_config'));
        // The rows mirrored without a tenant cannot be attributed, so they are pulled again.
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_consumption'));
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_consumption', ['tenant_id' => 0, 'licence' => '']));
        $this->assertSame('2026113001', get_config('aiprovider_datacurso', 'version'));
    }

    /**
     * Turn the schema into the one of MOODLE_405_STABLE: no tenant settings, no tenant nor licence per record.
     */
    private function use_the_moodle_branch_schema(): void {
        global $DB;
        $dbman = $DB->get_manager();

        $consumption = new \xmldb_table('aiprovider_datacurso_consumption');
        foreach (['tenant_id', 'licence'] as $name) {
            $index = new \xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, [$name]);
            if ($dbman->index_exists($consumption, $index)) {
                $dbman->drop_index($consumption, $index);
            }
            $dbman->drop_field($consumption, new \xmldb_field($name));
        }
        $dbman->drop_table(new \xmldb_table('aiprovider_datacurso_tenant_config'));
    }

    /**
     * A site on MOODLE_405_STABLE 1.8.0 or 1.9.0 (2026111100 to 2026111900) gets the Workplace schema.
     *
     * Its version is above the 2026111001 repair, so the 2026112400 step creates what is missing.
     */
    public function test_a_site_from_the_moodle_branch_1_9_gets_the_workplace_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();

        $this->use_the_moodle_branch_schema();
        $DB->insert_record('aiprovider_datacurso_consumption', (object)[
            'externalid' => 9, 'userid' => 0, 'service' => 'local_jedomi', 'action' => '/jedomi/v1/audio/speech',
            'credits' => 2, 'balance' => 8, 'timecreated' => time(),
        ]);
        set_config('version', 2026111900, 'aiprovider_datacurso');

        $this->assertTrue(xmldb_aiprovider_datacurso_upgrade(2026111900));
        // XMLDB warns about the empty default of licence, declared the same in db/install.xml.
        $this->resetDebugging();
        // The savepoints mark an upgrade as running; the next test would otherwise see it.
        unset_config('upgraderunning');

        $consumption = new \xmldb_table('aiprovider_datacurso_consumption');
        $this->assertTrue($dbman->field_exists($consumption, 'tenant_id'));
        $this->assertTrue($dbman->field_exists($consumption, 'licence'));
        $this->assertTrue($dbman->index_exists($consumption, new \xmldb_index('tenant_id', XMLDB_INDEX_NOTUNIQUE, ['tenant_id'])));
        $this->assertTrue($dbman->index_exists($consumption, new \xmldb_index('licence', XMLDB_INDEX_NOTUNIQUE, ['licence'])));
        $this->assertTrue($dbman->table_exists('aiprovider_datacurso_tenant_config'));
        // The rows mirrored without a tenant cannot be attributed, so they are pulled again.
        $this->assertSame(0, $DB->count_records('aiprovider_datacurso_consumption'));
        $this->assertSame('2026113001', get_config('aiprovider_datacurso', 'version'));
    }

    /**
     * A site on MOODLE_405_STABLE 1.10.0 (2026113000) gets the Workplace schema and the request limit table.
     *
     * Its version is below the 2026113001 step, which creates the counters of the request limit and repairs the
     * Workplace schema once more.
     */
    public function test_a_site_from_the_moodle_branch_1_10_gets_the_workplace_schema(): void {
        global $DB;
        $this->resetAfterTest();
        $dbman = $DB->get_manager();

        $this->use_the_moodle_branch_schema();
        $dbman->drop_table(new \xmldb_table('aiprovider_datacurso_reqlimit'));
        set_config('version', 2026113000, 'aiprovider_datacurso');

        $this->assertTrue(xmldb_aiprovider_datacurso_upgrade(2026113000));
        // XMLDB warns about the empty default of licence, declared the same in db/install.xml.
        $this->resetDebugging();
        // The savepoints mark an upgrade as running; the next test would otherwise see it.
        unset_config('upgraderunning');

        $this->assertTrue($dbman->table_exists('aiprovider_datacurso_reqlimit'));
        $this->assertTrue($dbman->table_exists('aiprovider_datacurso_tenant_config'));
        $this->assertTrue($dbman->field_exists(new \xmldb_table('aiprovider_datacurso_consumption'), 'tenant_id'));
        $this->assertSame('2026113001', get_config('aiprovider_datacurso', 'version'));
    }

    /**
     * A Workplace site on 1.7.3-wp (2026111102) keeps its schema and records through the 2026112400 step.
     */
    public function test_a_workplace_1_7_3_site_keeps_its_records(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->insert_record('aiprovider_datacurso_consumption', (object)[
            'externalid' => 10, 'userid' => 0, 'tenant_id' => 4, 'licence' => sha1('DC-KEY'),
            'service' => 'local_jedomi', 'action' => 'chat', 'credits' => 2, 'balance' => 8, 'timecreated' => time(),
        ]);
        set_config('version', 2026111102, 'aiprovider_datacurso');

        $this->assertTrue(xmldb_aiprovider_datacurso_upgrade(2026111102));
        $this->resetDebugging();
        unset_config('upgraderunning');

        $this->assertSame(1, $DB->count_records('aiprovider_datacurso_consumption', ['externalid' => 10, 'tenant_id' => 4]));
        $this->assertSame('2026113001', get_config('aiprovider_datacurso', 'version'));
    }

    /**
     * A Workplace site that already has the schema keeps it and its consumption records.
     */
    public function test_a_workplace_site_keeps_its_schema_and_records(): void {
        global $DB;
        $this->resetAfterTest();
        $DB->insert_record('aiprovider_datacurso_consumption', (object)[
            'externalid' => 8, 'userid' => 0, 'tenant_id' => 3, 'licence' => sha1('DC-KEY'),
            'service' => 'local_dttutor', 'action' => 'chat', 'credits' => 1, 'balance' => 9, 'timecreated' => time(),
        ]);
        set_config('version', 2026110901, 'aiprovider_datacurso');

        $this->assertTrue(xmldb_aiprovider_datacurso_upgrade(2026110901));
        // XMLDB warns about the empty default of licence, declared the same in db/install.xml.
        $this->resetDebugging();
        // The savepoints mark an upgrade as running; the next test would otherwise see it.
        unset_config('upgraderunning');

        $this->assertSame(1, $DB->count_records('aiprovider_datacurso_consumption', ['externalid' => 8, 'tenant_id' => 3]));
        $this->assertSame('2026113001', get_config('aiprovider_datacurso', 'version'));
    }

    /**
     * Run the upgrade from 1.7.1-wp (2026111002).
     */
    private function upgrade_from_1_7_1(): void {
        set_config('version', 2026111002, 'aiprovider_datacurso');
        $this->assertTrue(xmldb_aiprovider_datacurso_upgrade(2026111002));
        // The 2026112400 step declares the licence field; xmldb warns about its empty default, as in install.xml.
        $this->resetDebugging();
        // The savepoints mark an upgrade as running; the next test would otherwise see it.
        unset_config('upgraderunning');
    }

    /**
     * Until 1.7.1-wp the AI clients did not read the provider switch, so a site whose switch nobody ever
     * touched sent its requests with the switch off. The 2026111101 step switches it on, so nothing stops.
     */
    public function test_upgrade_keeps_the_ai_clients_sending_when_nobody_touched_the_switch(): void {
        global $DB;
        $this->resetAfterTest();
        unset_config('enabled', 'aiprovider_datacurso');
        $DB->delete_records('config_log', ['plugin' => 'aiprovider_datacurso', 'name' => 'enabled']);

        $this->upgrade_from_1_7_1();

        $this->assertTrue(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
        $this->assertSame('2026113001', get_config('aiprovider_datacurso', 'version'));
    }

    /**
     * A switch an administrator turned off on purpose stays off: from now on it stops the AI clients too.
     */
    public function test_upgrade_keeps_the_provider_off_when_an_administrator_switched_it_off(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 0);

        $this->upgrade_from_1_7_1();

        $this->assertFalse(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
    }

    /**
     * A provider that is on stays on.
     */
    public function test_upgrade_keeps_an_enabled_provider_on(): void {
        $this->resetAfterTest();
        \core\plugininfo\aiprovider::enable_plugin('datacurso', 1);

        $this->upgrade_from_1_7_1();

        $this->assertTrue(\core\plugininfo\aiprovider::is_plugin_enabled('datacurso'));
    }
}
