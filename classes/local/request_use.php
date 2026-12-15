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
 * What the request limit did for one request: it let the request through counting a use, let it through counting
 * nothing, or refused it.
 *
 * A request that was counted can give its use back once, see {@see request_limiter::refund()}. A request that counted
 * nothing (the limit is off, there is no user, a follow-up of a flow already counted, or the limit refused it) has
 * nothing to give back.
 *
 * @package    aiprovider_datacurso
 * @copyright  2026 Datacurso
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class request_use {
    /** @var bool Whether the use was already given back. */
    private bool $refunded = false;

    /** @var int 0 when the request may be sent, else the moment (unix time) the user may try again. */
    public readonly int $resetat;

    /** @var bool Whether the request took a use of the counter. */
    public readonly bool $counted;

    /** @var string Counter the use was taken from, empty when none. */
    public readonly string $serviceid;

    /** @var int Moodle user the use was taken for. */
    public readonly int $userid;

    /** @var int Start of the window the use belongs to. */
    public readonly int $windowstart;

    /**
     * Constructor.
     *
     * @param int $resetat 0 when the request may be sent, else the moment (unix time) the user may try again.
     * @param bool $counted Whether the request took a use of the counter.
     * @param string $serviceid Counter the use was taken from, empty when none.
     * @param int $userid Moodle user the use was taken for.
     * @param int $windowstart Start of the window the use belongs to.
     */
    public function __construct(
        int $resetat,
        bool $counted = false,
        string $serviceid = '',
        int $userid = 0,
        int $windowstart = 0
    ) {
        $this->resetat = $resetat;
        $this->counted = $counted;
        $this->serviceid = $serviceid;
        $this->userid = $userid;
        $this->windowstart = $windowstart;
    }

    /**
     * A request that counted nothing and may be sent.
     *
     * @return self
     */
    public static function uncounted(): self {
        return new self(0);
    }

    /**
     * A request the limit refused.
     *
     * @param int $resetat Moment (unix time) the user may try again.
     * @return self
     */
    public static function refused(int $resetat): self {
        return new self($resetat);
    }

    /**
     * Whether the use can still be given back.
     *
     * @return bool
     */
    public function is_refundable(): bool {
        return $this->counted && !$this->refunded;
    }

    /**
     * Record that the use was given back, so it is never given back twice.
     *
     * @return void
     */
    public function mark_refunded(): void {
        $this->refunded = true;
    }
}
