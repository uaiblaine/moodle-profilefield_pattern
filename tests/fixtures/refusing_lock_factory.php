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

namespace profilefield_pattern;

/**
 * A lock factory that answers as if another process held every lock
 *
 * One PHPUnit process cannot hold a lock against itself (a database connection may take its own
 * advisory lock twice). Install it with `$CFG->lock_factory = refusing_lock_factory::class`.
 *
 * @package    profilefield_pattern
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class refusing_lock_factory implements \core\lock\lock_factory {
    /** @var array Every lock asked for, as "type/resource". */
    public static array $asked = [];

    /** @var string The lock type. */
    private string $type;

    /**
     * A factory of one lock type
     *
     * @param string $type
     */
    public function __construct($type) {
        $this->type = $type;
    }

    /**
     * Whether a timeout is honoured
     *
     * @return bool
     */
    public function supports_timeout() {
        return true;
    }

    /**
     * Whether locks are released when the process ends
     *
     * @return bool
     */
    public function supports_auto_release() {
        return true;
    }

    /**
     * Whether the factory can be used
     *
     * @return bool
     */
    public function is_available() {
        return true;
    }

    /**
     * Refuse the lock
     *
     * @param string $resource
     * @param int $timeout
     * @param int $maxlifetime
     * @return bool always false
     */
    public function get_lock($resource, $timeout, $maxlifetime = 86400) {
        self::$asked[] = $this->type . '/' . $resource;
        return false;
    }

    /**
     * Release a lock, which this factory never grants
     *
     * @param \core\lock\lock $lock
     * @return bool
     */
    public function release_lock(\core\lock\lock $lock) {
        return true;
    }
}
