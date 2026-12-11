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

use core\lock\lock;

/**
 * The turn of a user for one request of a plugin, to release when the request ends (see request_inflight).
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request_turn {
    /** @var bool Whether the turn was already released. */
    private bool $released = false;

    /**
     * Constructor.
     *
     * @param string $resource Name of the locked resource.
     * @param lock $lock Lock that holds the turn.
     */
    public function __construct(
        /** @var string Name of the locked resource. */
        private readonly string $resource,
        /** @var lock Lock that holds the turn. */
        private readonly lock $lock
    ) {
    }

    /**
     * Release the turn, so the next request of the user may be sent. Safe to call more than once.
     *
     * @return void
     */
    public function release(): void {
        if ($this->released) {
            return;
        }
        $this->released = true;
        request_inflight::forget($this->resource);
        $this->lock->release();
    }
}
