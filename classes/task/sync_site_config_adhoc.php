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

namespace aiprovider_datacurso\task;

use aiprovider_datacurso\local\service\site_config_service;

/**
 * Registers the configuration of the site after a provider instance changed.
 *
 * Core saves the instances (created, edited, enabled, disabled or deleted) without telling the plugin once the record
 * is written, so the registration is queued and runs with the next cron.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sync_site_config_adhoc extends \core\task\adhoc_task {
    /**
     * Queue the registration once, however many changes come before it runs.
     */
    public static function queue(): void {
        \core\task\manager::queue_adhoc_task(new self(), true);
    }

    /**
     * Hook callback: a provider instance is about to be deleted, which may change the licence of the site.
     *
     * @param \core_ai\hook\before_provider_deleted $hook
     */
    public static function before_provider_deleted(\core_ai\hook\before_provider_deleted $hook): void {
        if ($hook->provider instanceof \aiprovider_datacurso\provider && !empty($hook->provider->config['licensekey'])) {
            self::queue();
        }
    }

    #[\Override]
    public function execute(): void {
        $code = \core\di::get(site_config_service::class)->sync();
        if ($code === null) {
            mtrace('Site configuration registered.');
            return;
        }
        mtrace('Site configuration not registered: ' . $code);
    }
}
