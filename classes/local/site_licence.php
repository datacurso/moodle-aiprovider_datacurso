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
 * The licence of the site: it lives in the configuration of the Datacurso provider instance.
 *
 * The provider is meant to have a single instance. With several, the first enabled one that holds a license key is
 * the one of the site: the one the API clients send requests with and the one that keeps the limits.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class site_licence {
    /**
     * The license key of the site.
     *
     * @return string Empty when no enabled provider instance holds one.
     */
    public static function get(): string {
        return (string) (self::get_instance()?->config['licensekey'] ?? '');
    }

    /**
     * The first enabled Datacurso instance that holds a license key.
     *
     * @return provider|null
     */
    public static function get_instance(): ?provider {
        foreach (self::get_instances() as $instance) {
            if ($instance->enabled === true && !empty($instance->config['licensekey'])) {
                return $instance;
            }
        }
        return null;
    }

    /**
     * The first enabled Datacurso instance, with or without a license key.
     *
     * @return provider|null
     */
    public static function get_enabled_instance(): ?provider {
        foreach (self::get_instances() as $instance) {
            if ($instance->enabled === true) {
                return $instance;
            }
        }
        return null;
    }

    /**
     * Whether any Datacurso instance, enabled or not, holds a license key.
     *
     * @return bool
     */
    public static function is_configured(): bool {
        foreach (self::get_instances() as $instance) {
            if (!empty($instance->config['licensekey'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * The Datacurso provider instances of the site, enabled or not.
     *
     * @return provider[]
     */
    private static function get_instances(): array {
        global $DB;

        $instances = (new \core_ai\manager($DB))->get_provider_instances();
        return array_filter($instances, static fn($instance): bool => $instance->get_name() === 'aiprovider_datacurso');
    }
}
