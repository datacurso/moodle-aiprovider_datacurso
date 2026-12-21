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
use core\lock\lock_factory;

/**
 * Lock factory that lets another process act while a request waits for the lock.
 *
 * It grants every lock, but first runs the callback set in $whilewaiting, which stands for the other request that held
 * the lock and finished its work before this one got it.
 *
 * @package    aiprovider_datacurso
 * @category   test
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class racing_lock_factory implements lock_factory {
    /** @var \Closure|null What the other process does before the lock is granted. */
    public static ?\Closure $whilewaiting = null;

    /** @var string[] Resources that were locked, in order. */
    public static array $locked = [];

    #[\Override]
    public function __construct($type) {
    }

    #[\Override]
    public function supports_timeout() {
        return true;
    }

    #[\Override]
    public function supports_auto_release() {
        return true;
    }

    #[\Override]
    public function is_available() {
        return true;
    }

    #[\Override]
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        self::$locked[] = $resource;
        if (self::$whilewaiting !== null) {
            (self::$whilewaiting)();
            self::$whilewaiting = null;
        }
        return new lock($resource, $this);
    }

    #[\Override]
    public function release_lock(lock $lock) {
        return true;
    }
}
