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

namespace aiprovider_datacurso\event;

use aiprovider_datacurso\local\remote_privacy_result;

/**
 * The remote erasure or export of a user's data did not reach every store the provider can reach.
 *
 * Triggered by the privacy API of the provider when {@see remote_privacy_result::has_failures()} is true: a store
 * failed, was skipped, or its erasure is unconfirmed. Stores without a privacy route (unsupported) alone never
 * trigger it. The administrator finds it in the logs and reruns the data request, or asks Datacurso support with
 * the pseudonym of the related user (cli/pseudonym.php). Its data is restricted to the operation and, per store,
 * the status, the error code and the confirmation: never the pseudonym, the license key or any answer.
 *
 * @property-read array $other {
 *      Extra information about the event.
 *
 *      - string operation: erase or export.
 *      - array stores: per store, ['status' => string, 'error' => ?string, 'confirmation' => ?string].
 *      - int attempt: attempt of the retry task that logged it, 0 when it is the data request itself.
 *      - int final: 1 when no other attempt will be made, else 0.
 * }
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class remote_privacy_incomplete extends \core\event\base {
    /** @var string[] Keys allowed for each store. */
    private const STORE_KEYS = ['status', 'error', 'confirmation'];

    /**
     * Build the event for an incomplete remote operation of a user.
     *
     * @param int $userid Moodle id of the user whose data it is; the user may already be deleted.
     * @param remote_privacy_result $result Outcome of the operation.
     * @param int $attempt Attempt of the retry task, 0 when it is the data request itself.
     * @param bool $final Whether no other attempt will be made.
     * @return self
     */
    public static function create_from_result(
        int $userid,
        remote_privacy_result $result,
        int $attempt = 0,
        bool $final = false
    ): self {
        $stores = [];
        foreach ($result->get_stores() as $store => $outcome) {
            $stores[$store] = [
                'status' => $outcome['status'],
                'error' => $outcome['error'],
                'confirmation' => $outcome['confirmation'],
            ];
        }
        return self::create([
            'context' => \context_system::instance(),
            'relateduserid' => $userid,
            'other' => [
                'operation' => $result->get_operation(),
                'stores' => $stores,
                'attempt' => $attempt,
                'final' => (int) $final,
            ],
        ]);
    }

    #[\Override]
    protected function init() {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_remote_privacy_incomplete', 'aiprovider_datacurso');
    }

    #[\Override]
    public function get_description() {
        $parts = [];
        foreach ($this->other['stores'] as $store => $outcome) {
            $part = "{$store}: {$outcome['status']}";
            if ($outcome['error'] !== null) {
                $part .= " ({$outcome['error']})";
            }
            if ($outcome['confirmation'] !== null) {
                $part .= ", {$outcome['confirmation']}";
            }
            $parts[] = $part;
        }
        return "The remote {$this->other['operation']} of the data of the user with id '{$this->relateduserid}' "
            . "in the Datacurso services is incomplete. Stores: " . implode('; ', $parts) . '.';
    }

    #[\Override]
    protected function validate_data() {
        parent::validate_data();

        if (empty($this->relateduserid)) {
            throw new \coding_exception('The relateduserid must be set.');
        }
        $other = is_array($this->other) ? $this->other : [];
        $allowed = ['operation', 'stores', 'attempt', 'final'];
        if (array_diff(array_keys($other), $allowed) || !isset($other['operation'], $other['stores'])) {
            throw new \coding_exception('The other data must hold operation, stores, attempt and final only.');
        }
        $operations = [remote_privacy_result::OPERATION_ERASE, remote_privacy_result::OPERATION_EXPORT];
        if (!in_array($other['operation'], $operations, true) || !is_array($other['stores'])) {
            throw new \coding_exception('Unknown operation, or stores is not an array.');
        }
        foreach ($other['stores'] as $outcome) {
            if (!is_array($outcome) || array_keys($outcome) !== self::STORE_KEYS) {
                throw new \coding_exception('Each store must hold exactly status, error and confirmation.');
            }
        }
    }

    #[\Override]
    public static function get_other_mapping() {
        // Nothing in other refers to a database record.
        return false;
    }
}
