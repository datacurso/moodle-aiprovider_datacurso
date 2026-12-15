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

require_once(__DIR__ . '/../fixtures/racing_lock_factory.php');
require_once(__DIR__ . '/../fixtures/unavailable_lock_factory.php');

/**
 * The signing secret of the site: generated once, kept in the plugin configuration and never shown.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \aiprovider_datacurso\local\site_config_secret
 */
final class site_config_secret_test extends \advanced_testcase {
    /**
     * The first use creates 32 random bytes, kept as 64 hexadecimal characters.
     */
    public function test_first_use_generates_32_random_bytes(): void {
        $this->resetAfterTest();
        $this->assertFalse(site_config_secret::exists());

        $secret = site_config_secret::get_or_create();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        $this->assertSame($secret, get_config('aiprovider_datacurso', 'config_signing_secret'));
        $this->assertTrue(site_config_secret::exists());
    }

    /**
     * The secret is generated once: later uses return the same value.
     */
    public function test_secret_is_generated_once(): void {
        $this->resetAfterTest();

        $first = site_config_secret::get_or_create();
        $second = site_config_secret::get_or_create();

        $this->assertSame($first, $second);
    }

    /**
     * A stored value that is not a secret of the right shape is replaced instead of used.
     */
    public function test_a_malformed_stored_secret_is_replaced(): void {
        $this->resetAfterTest();
        set_config('config_signing_secret', 'short', 'aiprovider_datacurso');

        $secret = site_config_secret::get_or_create();

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        $this->assertFalse(site_config_secret::is_registered('key-a'));
    }

    /**
     * Registration is remembered per license: a new license has to receive the secret again.
     */
    public function test_registration_is_remembered_per_license(): void {
        $this->resetAfterTest();
        site_config_secret::get_or_create();
        $this->assertFalse(site_config_secret::is_registered('key-a'));

        site_config_secret::mark_registered('key-a');

        $this->assertTrue(site_config_secret::is_registered('key-a'));
        $this->assertFalse(site_config_secret::is_registered('key-b'));
        $this->assertStringNotContainsString(
            'key-a',
            (string) get_config('aiprovider_datacurso', 'config_signing_registered')
        );
    }

    /**
     * The secret is not written to the configuration log.
     */
    public function test_secret_is_not_logged(): void {
        global $DB;
        $this->resetAfterTest();

        $secret = site_config_secret::get_or_create();

        $this->assertFalse($DB->record_exists_select('config_log', $DB->sql_like('value', ':v'), ['v' => '%' . $secret . '%']));
        $this->assertFalse($DB->record_exists('config_log', ['name' => 'config_signing_secret']));
    }

    /**
     * The secret is created under a lock, so two first registrations take turns.
     */
    public function test_secret_is_created_under_a_lock(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\aiprovider_datacurso\local\racing_lock_factory';
        racing_lock_factory::$locked = [];

        site_config_secret::get_or_create();

        $this->assertSame(['site_config_secret'], racing_lock_factory::$locked);
    }

    /**
     * A secret created by another request while this one waited for the lock is used, not replaced.
     */
    public function test_secret_is_read_again_after_taking_the_lock(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\aiprovider_datacurso\local\racing_lock_factory';
        $other = str_repeat('ab', 32);
        racing_lock_factory::$whilewaiting = static function () use ($other): void {
            set_config('config_signing_secret', $other, 'aiprovider_datacurso');
        };

        $secret = site_config_secret::get_or_create();

        $this->assertSame($other, $secret);
        $this->assertSame($other, get_config('aiprovider_datacurso', 'config_signing_secret'));
    }

    /**
     * An existing secret needs no lock.
     */
    public function test_an_existing_secret_is_returned_without_a_lock(): void {
        global $CFG;
        $this->resetAfterTest();
        $first = site_config_secret::get_or_create();
        $CFG->lock_factory = '\aiprovider_datacurso\local\racing_lock_factory';
        racing_lock_factory::$locked = [];

        $this->assertSame($first, site_config_secret::get_or_create());
        $this->assertSame([], racing_lock_factory::$locked);
    }

    /**
     * When the lock cannot be obtained no secret is created and the caller gets an error, not a second secret.
     */
    public function test_no_secret_is_created_when_the_lock_is_not_obtained(): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->lock_factory = '\aiprovider_datacurso\local\unavailable_lock_factory';

        try {
            site_config_secret::get_or_create(1);
            $this->fail('The lock was not obtained, so there must be no secret.');
        } catch (\moodle_exception $e) {
            $this->assertSame('locktimeout', $e->errorcode);
        }
        $this->assertFalse(site_config_secret::exists());
    }
}
