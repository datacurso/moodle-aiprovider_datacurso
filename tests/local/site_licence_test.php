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

use aiprovider_datacurso\provider;

/**
 * Tests for the license key of the site, read from the provider instances.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(site_licence::class)]
final class site_licence_test extends \advanced_testcase {
    /**
     * Create a provider instance.
     *
     * @param string $key License key, empty for none.
     * @param bool $enabled Whether it is enabled.
     * @return provider
     */
    private function instance(string $key, bool $enabled): provider {
        global $DB;

        return (new \core_ai\manager($DB))->create_provider_instance(
            classname: provider::class,
            name: 'test ' . $key,
            enabled: $enabled,
            config: $key === '' ? [] : ['licensekey' => $key],
        );
    }

    /**
     * A site without instances has no license.
     */
    public function test_a_site_without_instances_has_no_license(): void {
        $this->resetAfterTest();

        $this->assertSame('', site_licence::get());
        $this->assertNull(site_licence::get_instance());
        $this->assertNull(site_licence::get_enabled_instance());
        $this->assertFalse(site_licence::is_configured());
    }

    /**
     * The key of a disabled instance is not used, but the site counts as configured.
     */
    public function test_a_disabled_instance_gives_no_license(): void {
        $this->resetAfterTest();
        $this->instance('key-off', false);

        $this->assertSame('', site_licence::get());
        $this->assertTrue(site_licence::is_configured());
    }

    /**
     * The first enabled instance that holds a key is the one of the site.
     */
    public function test_the_first_enabled_instance_with_a_key_wins(): void {
        $this->resetAfterTest();
        $empty = $this->instance('', true);
        $this->instance('key-off', false);
        $first = $this->instance('key-a', true);
        $this->instance('key-b', true);

        $this->assertSame('key-a', site_licence::get());
        $this->assertSame($first->id, site_licence::get_instance()->id);
        $this->assertSame($empty->id, site_licence::get_enabled_instance()->id);
    }
}
