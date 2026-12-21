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

use core_privacy\local\metadata\collection;
use core_privacy\local\metadata\types\database_table;
use core_privacy\local\metadata\types\external_location;
use core_privacy\tests\provider_testcase;
use aiprovider_datacurso\privacy\provider;

/**
 * Privacy provider tests for Datacurso AI provider.
 *
 * The plugin stores a local mirror of the per-user credit consumption (declared as a database
 * table and covered by tests/privacy_consumption_test.php) and sends request data to the
 * external Datacurso systems, each declared as its own external location.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2025 Wilber Narvaez <https://datacurso.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\privacy\provider
 */
final class privacy_provider_test extends provider_testcase {
    /**
     * Test setup.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Build the plugin metadata collection.
     *
     * @return collection
     */
    private function get_collection(): collection {
        return provider::get_metadata(new collection('aiprovider_datacurso'));
    }

    /**
     * Return the declared metadata items of a given type, indexed by name.
     *
     * @param string $class Metadata type class name.
     * @return array<string, \core_privacy\local\metadata\types\type>
     */
    private function get_items_by_type(string $class): array {
        $items = [];
        foreach ($this->get_collection()->get_collection() as $item) {
            if ($item instanceof $class) {
                $items[$item->get_name()] = $item;
            }
        }
        return $items;
    }

    /**
     * Metadata declares the local table and the external locations.
     */
    public function test_get_metadata(): void {
        $collection = $this->get_collection();
        $this->assertInstanceOf(collection::class, $collection);
        $this->assertNotEmpty($collection->get_collection());
    }

    /**
     * One external location is declared per remote Datacurso system, including the token manager.
     */
    public function test_declares_one_external_location_per_remote_system(): void {
        $locations = $this->get_items_by_type(external_location::class);

        $this->assertEqualsCanonicalizing(
            ['datacurso_ai_services', 'datacurso_course_service', 'datacurso_request_counter', 'datacurso_request_log',
                'datacurso_shop', 'datacurso_token_manager'],
            array_keys($locations)
        );
    }

    /**
     * The AI services location declares every field that actually travels in the requests.
     */
    public function test_ai_services_location_declares_transferred_fields(): void {
        $locations = $this->get_items_by_type(external_location::class);
        $fields = array_keys($locations['datacurso_ai_services']->get_privacy_fields());

        $expectedfields = ['prompt', 'messages', 'model', 'n', 'size', 'userid', 'site_id', 'site_url', 'timezone',
            'lang', 'file', 'licensekey', 'ratelimit'];
        foreach ($expectedfields as $expected) {
            $this->assertContains($expected, $fields, "Field {$expected} must be declared");
        }
        $this->assertNotContains('numberimages', $fields, 'The request field is n, not numberimages');
    }

    /**
     * The course service location declares the payload, file, site identification and rate-limit fields.
     */
    public function test_course_service_location_declares_transferred_fields(): void {
        $locations = $this->get_items_by_type(external_location::class);
        $fields = array_keys($locations['datacurso_course_service']->get_privacy_fields());

        $expectedfields = ['payload', 'file', 'userid', 'site_id', 'site_url', 'timezone', 'lang', 'licensekey', 'ratelimit'];
        foreach ($expectedfields as $expected) {
            $this->assertContains($expected, $fields, "Field {$expected} must be declared");
        }
    }

    /**
     * The shop location declares the license key and the fields of the per-user consumption ledger it keeps.
     */
    public function test_shop_location_declares_ledger_fields(): void {
        $locations = $this->get_items_by_type(external_location::class);

        $this->assertSame(
            ['licensekey', 'userid', 'service', 'action', 'credits', 'balance', 'timecreated'],
            array_keys($locations['datacurso_shop']->get_privacy_fields())
        );
    }

    /**
     * The token manager location declares what it keeps per license, site, pseudonym and service.
     */
    public function test_token_manager_location_declares_kept_fields(): void {
        $locations = $this->get_items_by_type(external_location::class);

        $this->assertArrayHasKey('datacurso_token_manager', $locations);
        $this->assertSame(
            ['licensekey', 'site_id', 'userid', 'service_id', 'ratelimit', 'consumption', 'siteconfig'],
            array_keys($locations['datacurso_token_manager']->get_privacy_fields())
        );
    }

    /**
     * The privacy strings of the remote stores exist in every language of the plugin.
     */
    public function test_remote_store_privacy_strings_exist_in_every_language(): void {
        global $CFG;

        $ids = ['privacy:metadata', 'privacy:metadata:datacurso_ai_services', 'privacy:metadata:datacurso_course_service'];
        $locations = $this->get_items_by_type(external_location::class);
        foreach (['datacurso_shop', 'datacurso_token_manager'] as $name) {
            $ids[] = $locations[$name]->get_summary();
            $ids = array_merge($ids, array_values($locations[$name]->get_privacy_fields()));
        }

        $files = glob($CFG->dirroot . '/ai/provider/datacurso/lang/*/aiprovider_datacurso.php');
        $this->assertCount(7, $files);
        foreach ($files as $file) {
            $string = [];
            include($file);
            foreach ($ids as $id) {
                $this->assertNotEmpty($string[$id] ?? '', basename(dirname($file)) . ': ' . $id);
            }
        }
    }

    /**
     * No privacy string claims that the course service or chat erasure goes through Datacurso support:
     * the provider erases them from its Privacy API (remote_privacy).
     */
    public function test_course_service_erasure_is_done_by_the_provider(): void {
        $summary = get_string('privacy:metadata:datacurso_course_service', 'aiprovider_datacurso');
        $this->assertStringNotContainsString('Datacurso support', $summary);
        $this->assertStringContainsString('The provider calls them', $summary);

        $services = get_string('privacy:metadata:datacurso_ai_services', 'aiprovider_datacurso');
        $this->assertStringNotContainsString('Datacurso support', $services);
        $this->assertStringContainsString('The provider erases them', $services);

        $statement = get_string('privacy:metadata', 'aiprovider_datacurso');
        $this->assertStringContainsString('The provider erases', $statement);
        $this->assertStringNotContainsString('erased and exported by the plugins that send it', $statement);
    }

    /**
     * The local consumption table declares every column, including the external record id.
     */
    public function test_consumption_table_declares_externalid(): void {
        $tables = $this->get_items_by_type(database_table::class);

        $this->assertArrayHasKey('aiprovider_datacurso_consumption', $tables);
        $fields = array_keys($tables['aiprovider_datacurso_consumption']->get_privacy_fields());
        $this->assertContains('externalid', $fields);
        $this->assertContains('userid', $fields);
    }

    /**
     * Every language string referenced by the metadata exists.
     */
    public function test_all_metadata_strings_exist(): void {
        $stringmanager = get_string_manager();

        foreach ($this->get_collection()->get_collection() as $item) {
            $this->assertTrue(
                $stringmanager->string_exists($item->get_summary(), 'aiprovider_datacurso'),
                "Missing summary string {$item->get_summary()}"
            );
            foreach ($item->get_privacy_fields() as $field => $identifier) {
                $this->assertTrue(
                    $stringmanager->string_exists($identifier, 'aiprovider_datacurso'),
                    "Missing string {$identifier} for field {$field}"
                );
            }
        }
    }

    /**
     * The top-level privacy statement no longer claims that nothing is stored locally.
     */
    public function test_privacy_statement_reflects_local_storage(): void {
        $statement = get_string('privacy:metadata', 'aiprovider_datacurso');

        $this->assertStringNotContainsString('does not store', $statement);
    }

    /**
     * The request counters and the request log now held by the Datacurso services are declared as external data,
     * and the unused local counter table stays declared.
     */
    public function test_services_request_counter_and_log_are_declared(): void {
        $items = [];
        foreach ($this->get_collection()->get_collection() as $item) {
            $items[$item->get_name()] = $item;
        }

        $this->assertArrayHasKey('datacurso_request_counter', $items);
        $this->assertArrayHasKey('datacurso_request_log', $items);
        $this->assertArrayHasKey('aiprovider_datacurso_reqlimit', $items);
        $counter = $items['datacurso_request_counter'];
        $this->assertInstanceOf(external_location::class, $counter);
        $this->assertEqualsCanonicalizing(['userid', 'site', 'counter', 'window'], array_keys($counter->get_privacy_fields()));
        $log = $items['datacurso_request_log'];
        $this->assertInstanceOf(external_location::class, $log);
        $this->assertEqualsCanonicalizing(
            ['site', 'userid', 'route', 'signatureresult', 'plugin'],
            array_keys($log->get_privacy_fields())
        );
        foreach ([$counter, $log] as $item) {
            foreach (array_merge([$item->get_summary()], $item->get_privacy_fields()) as $id) {
                foreach (['en', 'es'] as $lang) {
                    if ($lang === 'es' && !get_string_manager()->translation_exists('es')) {
                        continue;
                    }
                    $this->assertTrue(get_string_manager()->string_exists($id, 'aiprovider_datacurso'), $id);
                }
            }
        }
        $this->assertStringContainsString('90', get_string($log->get_summary(), 'aiprovider_datacurso'));
    }

    /**
     * Strings for the removed rate-limit table are gone.
     */
    public function test_rate_limit_table_strings_are_removed(): void {
        $stringmanager = get_string_manager();

        $this->assertFalse($stringmanager->string_exists('privacy:metadata:aiprovider_datacurso_rlimit', 'aiprovider_datacurso'));
        $this->assertFalse(
            $stringmanager->string_exists('privacy:metadata:aiprovider_datacurso_rlimit:userid', 'aiprovider_datacurso')
        );
    }

    /**
     * With no local data and no pseudonym secret (nothing ever sent), no user context is returned.
     * With a secret the user context is returned, see privacy_pseudonym_test.
     */
    public function test_get_contexts_for_userid_is_empty(): void {
        $this->resetAfterTest();
        unset_config('pseudonym_secret', 'aiprovider_datacurso');
        $user = $this->getDataGenerator()->create_user();
        $this->assertCount(0, provider::get_contexts_for_userid($user->id));
    }
}
