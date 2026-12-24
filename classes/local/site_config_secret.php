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
 * The signing secret of the site, shared once with the token manager to sign the configuration of the site.
 *
 * It is 32 random bytes kept as 64 hexadecimal characters in the plugin configuration (`config_signing_secret`),
 * created the first time it is needed. It travels once, in the first registration of a license (see
 * {@see site_config_body}), never in a header, and it is never logged, exported or printed: it is written with
 * set_config() without the audit trail and no message of this plugin includes it.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class site_config_secret {
    /** @var string Plugin the configuration belongs to. */
    private const PLUGIN = 'aiprovider_datacurso';

    /** @var string Config holding the secret. */
    public const SECRET = 'config_signing_secret';

    /** @var string Config holding the fingerprints of the licenses the secret was delivered for, separated by commas. */
    public const REGISTERED = 'config_signing_registered';

    /**
     * Whether the site already has a signing secret.
     *
     * @return bool
     */
    public static function exists(): bool {
        return self::is_well_formed(get_config(self::PLUGIN, self::SECRET));
    }

    /** @var int Seconds to wait for the lock that protects the creation of the secret. */
    public const LOCK_TIMEOUT = 10;

    /**
     * The secret of the site, created on first use.
     *
     * The secret is created under a Moodle lock and read again once the lock is held, so two first registrations that
     * run at the same time (cron and a save) end up with the same secret and never with two.
     *
     * @param int $locktimeout Seconds to wait for the lock.
     * @return string 64 lowercase hexadecimal characters.
     * @throws \moodle_exception locktimeout when the lock cannot be obtained; no secret is created then.
     */
    public static function get_or_create(int $locktimeout = self::LOCK_TIMEOUT): string {
        $stored = get_config(self::PLUGIN, self::SECRET);
        if (self::is_well_formed($stored)) {
            return (string) $stored;
        }

        $lock = \core\lock\lock_config::get_lock_factory(self::PLUGIN)->get_lock('site_config_secret', $locktimeout);
        if (!$lock) {
            throw new \moodle_exception('locktimeout');
        }
        try {
            return self::create_if_missing();
        } finally {
            $lock->release();
        }
    }

    /**
     * Create the secret unless another request created it while this one waited for the lock.
     *
     * @return string
     */
    private static function create_if_missing(): string {
        $stored = get_config(self::PLUGIN, self::SECRET);
        if (self::is_well_formed($stored)) {
            return (string) $stored;
        }
        $secret = bin2hex(random_bytes(32));
        set_config(self::SECRET, $secret, self::PLUGIN);
        unset_config(self::REGISTERED, self::PLUGIN);
        return $secret;
    }

    /**
     * Whether the token manager already has the secret for a license.
     *
     * @param string $licensekey License key.
     * @return bool
     */
    public static function is_registered(string $licensekey): bool {
        return in_array(self::fingerprint($licensekey), self::registered(), true);
    }

    /**
     * Remember that the token manager received the secret for a license. The other licenses keep their own state.
     *
     * @param string $licensekey License key.
     * @return void
     */
    public static function mark_registered(string $licensekey): void {
        $fingerprints = array_unique(array_merge(self::registered(), [self::fingerprint($licensekey)]));
        set_config(self::REGISTERED, implode(',', $fingerprints), self::PLUGIN);
    }

    /**
     * Fingerprints of the licenses already registered.
     *
     * @return string[]
     */
    private static function registered(): array {
        return array_values(array_filter(explode(',', (string) get_config(self::PLUGIN, self::REGISTERED))));
    }

    /**
     * Digest of a license key, so the key itself is not stored a second time.
     *
     * @param string $licensekey License key.
     * @return string
     */
    private static function fingerprint(string $licensekey): string {
        return hash('sha256', $licensekey);
    }

    /**
     * Whether a stored value has the shape of a secret.
     *
     * @param mixed $value Stored value.
     * @return bool
     */
    private static function is_well_formed(mixed $value): bool {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1;
    }
}
