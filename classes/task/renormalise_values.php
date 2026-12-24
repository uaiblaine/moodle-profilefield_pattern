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

namespace profilefield_pattern\task;

use customfield_pattern\api;
use profilefield_pattern\local\config;

/**
 * Rewrite the stored values of one pattern field in the shape its current settings store
 *
 * Queued after a field's settings change ({@see \profile_define_pattern::define_save()}), so
 * that uniqueness, report filters and the bulk download, which read the stored value, keep seeing
 * one shape.
 * A value the current settings reject is left as it is: it cannot be rewritten without guessing.
 *
 * Every change queues a task of its own, never "the one already there": that one may be running with
 * the settings it read before the change. The settings are read under a lock per field, so the last
 * task to run is the one that reads the last settings.
 *
 * Custom data: `fieldid`.
 *
 * @package    profilefield_pattern
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class renormalise_values extends \core\task\adhoc_task {
    /** @var string Lock type; the resource is the field id. */
    public const LOCK_TYPE = 'profilefield_pattern_renormalise';

    /** @var int Seconds to wait before trying again a field another task is rewriting. */
    private const RETRY_DELAY = 60;

    /**
     * Queue a task for a field
     *
     * @param int $fieldid user_info_field id
     * @param int $nextruntime time before which it must not run, 0 for the next cron run
     * @return void
     */
    public static function queue(int $fieldid, int $nextruntime = 0): void {
        $task = new self();
        $task->set_custom_data((object) ['fieldid' => $fieldid]);
        if ($nextruntime > 0) {
            $task->set_next_run_time($nextruntime);
        }
        \core\task\manager::queue_adhoc_task($task);
    }

    /**
     * Rewrite the field's values, unless another task is doing so: then try again later
     *
     * @return void
     */
    public function execute() {
        $fieldid = (int) ($this->get_custom_data()->fieldid ?? 0);
        $lock = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)->get_lock((string) $fieldid, 0);
        if (!$lock) {
            mtrace("Profile field {$fieldid}: its values are being rewritten by another task, queued again.");
            self::queue($fieldid, time() + self::RETRY_DELAY);
            return;
        }
        try {
            $this->rewrite_values($fieldid);
        } finally {
            $lock->release();
        }
    }

    /**
     * Rewrite the values that the current settings accept but would store differently
     *
     * @param int $fieldid user_info_field id
     * @return void
     */
    private function rewrite_values(int $fieldid): void {
        global $DB;
        $field = $DB->get_record('user_info_field', ['id' => $fieldid, 'datatype' => 'pattern']);
        if (!$field) {
            return;
        }

        $config = config::from_field($field);
        $rewritten = 0;
        $rejected = 0;
        $rows = $DB->get_recordset('user_info_data', ['fieldid' => $fieldid], 'id', 'id, data');
        foreach ($rows as $row) {
            $stored = (string) $row->data;
            if (trim($stored) === '') {
                continue;
            }
            if (api::validate($config, $stored) !== null) {
                $rejected++;
                continue;
            }
            $normalised = api::normalise($config, $stored);
            if ($normalised !== $stored) {
                $this->rewrite_value((int) $row->id, $stored, $normalised);
                $rewritten++;
            }
        }
        $rows->close();

        mtrace("Profile field {$field->shortname}: {$rewritten} values in another shape rewritten, unless saved meanwhile; " .
            "{$rejected} left as stored because the current settings reject them.");
    }

    /**
     * Write one value in its new shape, unless it changed after it was read
     *
     * The recordset is a snapshot that may be minutes old. A value saved meanwhile went through the
     * field class, so it already has the current shape. The comparison is case-sensitive: under
     * MySQL's default collations a correction of the case alone would read as no change.
     *
     * @param int $id user_info_data id
     * @param string $stored the value as it was read
     * @param string $normalised the value in its new shape
     * @return void
     */
    protected function rewrite_value(int $id, string $stored, string $normalised): void {
        global $DB;
        $DB->set_field_select(
            'user_info_data',
            'data',
            $normalised,
            'id = :id AND ' . $DB->sql_equal('data', ':stored'),
            ['id' => $id, 'stored' => $stored]
        );
    }
}
