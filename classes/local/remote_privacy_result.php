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
 * Outcome of one remote privacy operation ({@see remote_privacy}), store by store.
 *
 * Each store has:
 *  - status: one of the STATUS_* constants;
 *  - detail: what the store answered (counts erased, exported data, the support route), never the license key;
 *  - error: the error code of a failed or skipped store (a Moodle error code or a short class name), else null;
 *  - confirmation: for an erasure, CONFIRMATION_CONFIRMED when a follow-up request found nothing left,
 *    CONFIRMATION_UNCONFIRMED when it found something or could not be made; null when not applicable.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class remote_privacy_result {
    /** @var string Erasure of the user's remote data. */
    public const OPERATION_ERASE = 'erase';
    /** @var string Export of the user's remote data. */
    public const OPERATION_EXPORT = 'export';

    /** @var string The store erased data of the user. */
    public const STATUS_ERASED = 'erased';
    /** @var string The store returned data of the user. */
    public const STATUS_EXPORTED = 'exported';
    /** @var string The store holds nothing of the user, or the site never sent anything. */
    public const STATUS_NOTHING = 'nothing';
    /** @var string The store has no privacy route this operation can call. */
    public const STATUS_UNSUPPORTED = 'unsupported';
    /** @var string The request was sent and did not succeed. */
    public const STATUS_FAILED = 'failed';
    /** @var string Nothing was sent: the provider is disabled or has no license key. */
    public const STATUS_SKIPPED = 'skipped';

    /** @var string A follow-up request found nothing left. */
    public const CONFIRMATION_CONFIRMED = 'confirmed';
    /** @var string A follow-up request found data left, or could not be made. */
    public const CONFIRMATION_UNCONFIRMED = 'unconfirmed';

    /** @var array<string, array{status: string, detail: array, error: ?string, confirmation: ?string}> Stores. */
    private array $stores = [];

    /**
     * Constructor.
     *
     * @param string $operation OPERATION_ERASE or OPERATION_EXPORT.
     */
    public function __construct(
        /** @var string OPERATION_ERASE or OPERATION_EXPORT. */
        private string $operation
    ) {
    }

    /**
     * The operation the result is for.
     *
     * @return string OPERATION_ERASE or OPERATION_EXPORT.
     */
    public function get_operation(): string {
        return $this->operation;
    }

    /**
     * Record the outcome of a store.
     *
     * @param string $store One of the remote_privacy::STORE_* constants.
     * @param string $status One of the STATUS_* constants.
     * @param array $detail What the store answered.
     * @param string|null $error Error code of a failed or skipped store.
     * @param string|null $confirmation One of the CONFIRMATION_* constants, or null.
     */
    public function set(
        string $store,
        string $status,
        array $detail = [],
        ?string $error = null,
        ?string $confirmation = null
    ): void {
        $this->stores[$store] = [
            'status' => $status,
            'detail' => $detail,
            'error' => $error,
            'confirmation' => $confirmation,
        ];
    }

    /**
     * The outcome of one store.
     *
     * @param string $store One of the remote_privacy::STORE_* constants.
     * @return array{status: string, detail: array, error: ?string, confirmation: ?string}|null Null when not recorded.
     */
    public function get(string $store): ?array {
        return $this->stores[$store] ?? null;
    }

    /**
     * The outcome of every store, keyed by store.
     *
     * @return array<string, array{status: string, detail: array, error: ?string, confirmation: ?string}>
     */
    public function get_stores(): array {
        return $this->stores;
    }

    /**
     * The stores worth retrying: the request failed or was not sent, or the store still holds files of the user.
     *
     * The course service remembers the files it could not delete, and sending the same erasure again retries them.
     *
     * @return string[] Store names.
     */
    public function get_unhandled_stores(): array {
        return array_keys(array_filter(
            $this->stores,
            static fn(array $item): bool => self::is_unhandled($item)
        ));
    }

    /**
     * The stores whose erasure was accepted but not confirmed, and that no retry is pending for.
     *
     * @return array<string, string> Store name => status.
     */
    public function get_unconfirmed_stores(): array {
        $unconfirmed = [];
        foreach ($this->stores as $store => $item) {
            if ($item['confirmation'] === self::CONFIRMATION_UNCONFIRMED && !self::is_unhandled($item)) {
                $unconfirmed[$store] = $item['status'];
            }
        }
        return $unconfirmed;
    }

    /**
     * Whether the erasure or export of one store is still to be done.
     *
     * @param array $item Outcome of the store.
     * @return bool
     */
    private static function is_unhandled(array $item): bool {
        if (in_array($item['status'], [self::STATUS_FAILED, self::STATUS_SKIPPED], true)) {
            return true;
        }
        return ($item['detail']['files_failed'] ?? 0) > 0;
    }

    /**
     * Whether a store that can be reached was not handled: failed, skipped, or erased without confirmation.
     *
     * Unsupported stores are a known gap, not a failure: they are requested from Datacurso support.
     *
     * @return bool
     */
    public function has_failures(): bool {
        foreach ($this->stores as $item) {
            if (self::is_unhandled($item)) {
                return true;
            }
            if ($item['confirmation'] === self::CONFIRMATION_UNCONFIRMED) {
                return true;
            }
        }
        return false;
    }

    /**
     * The result as plain data, for a caller's own export or record.
     *
     * @return array{operation: string, stores: array}
     */
    public function to_array(): array {
        return ['operation' => $this->operation, 'stores' => $this->stores];
    }
}
