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
 * A stored value may carry the literals of the mask it was stored under, and another mask may read one of
 * them as a character of the value. So a value is rewritten only when it is exactly what the settings before
 * the change store; one left behind by an earlier change is left again, until somebody corrects it. A mask that
 * stores typed characters only, or no mask, takes such a value for its own when it fits: nothing tells them apart.
 *
 * Custom data: `fieldid`, and `previous`, the settings before the change (absent in a task queued
 * by an earlier version).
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
     * @param array $previous the {@see api} configuration the values were stored under
     * @param int $nextruntime time before which it must not run, 0 for the next cron run
     * @return void
     */
    public static function queue(int $fieldid, array $previous, int $nextruntime = 0): void {
        $task = new self();
        $task->set_custom_data((object) ['fieldid' => $fieldid, 'previous' => (object) $previous]);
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
        $previous = (array) ($this->get_custom_data()->previous ?? []);
        $lock = \core\lock\lock_config::get_lock_factory(self::LOCK_TYPE)->get_lock((string) $fieldid, 0);
        if (!$lock) {
            mtrace("Profile field {$fieldid}: its values are being rewritten by another task, queued again.");
            self::queue($fieldid, $previous, time() + self::RETRY_DELAY);
            return;
        }
        try {
            $this->rewrite_values($fieldid, $previous);
        } finally {
            $lock->release();
        }
    }

    /**
     * Rewrite the values that the current settings accept but would store differently
     *
     * @param int $fieldid user_info_field id
     * @param array $previous the configuration before the change, empty when unknown
     * @return void
     */
    private function rewrite_values(int $fieldid, array $previous): void {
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
            $normalised = self::new_shape($previous, $config, $stored);
            if ($normalised === null) {
                $rejected++;
                continue;
            }
            if ($normalised !== $stored) {
                $this->rewrite_value((int) $row->id, $stored, $normalised);
                $rewritten++;
            }
        }
        $rows->close();

        mtrace("Profile field {$field->shortname}: {$rewritten} values in another shape rewritten, unless saved meanwhile; " .
            "{$rejected} left as stored: the current settings reject them, or the previous ones did not store them.");
    }

    /**
     * A stored value in the shape the current settings store
     *
     * A value the current settings would store as it is has nothing to change, whatever the previous ones read in it:
     * it may have been saved after the change. Any other is taken apart by the settings it was stored under, and only
     * its characters are put in the new shape. Without a mask in the current settings any shape is theirs.
     *
     * @param array $previous the configuration before the change
     * @param array $config the current configuration
     * @param string $stored the stored value
     * @return string|null null when the current settings reject the value, or it is not one the previous settings stored
     */
    private static function new_shape(array $previous, array $config, string $stored): ?string {
        $shown = api::format($config, $stored);
        $accepted = api::validate($config, $shown) === null;
        if (!api::masks($config) || ($accepted && api::normalise($config, $shown) === $stored)) {
            return $accepted ? $stored : null;
        }

        // Without a mask before the change, a value was stored as it was typed, in either shape of the new one.
        $characters = api::masks($previous)
            ? self::characters($previous, $stored)
            : self::characters($config, $stored, true);
        if ($characters === null) {
            return null;
        }
        $shown = api::format(['storeformat' => 'raw'] + $config, $characters);
        if (api::validate($config, $shown) !== null) {
            return null;
        }
        $normalised = api::normalise($config, $shown);
        // A mask with alternatives may read its own shape in another way.
        return self::characters($config, $normalised) === $characters ? $normalised : null;
    }

    /**
     * The characters some settings store of a value, without the literals of their mask
     *
     * Only a value in the one shape the settings store, formatted or typed characters only, was stored under them.
     * Any other was stored under other settings, however well the mask can read it, and what it reads may be a
     * literal of the earlier mask.
     *
     * @param array $config a configuration with a mask
     * @param string $stored the stored value
     * @param bool $eithershape whether to take both shapes of the mask, whichever the settings store
     * @return string|null null when the settings did not store the value
     */
    private static function characters(array $config, string $stored, bool $eithershape = false): ?string {
        $mask = array_intersect_key($config, ['preset' => true, 'mask' => true]);
        $shown = api::format($config, $stored);
        if (api::validate($mask, $shown) !== null) {
            return null;
        }
        $formatted = api::normalise($mask, $shown);
        $characters = api::normalise(['storeformat' => 'raw'] + $mask, $formatted);
        $shapes = $eithershape ? [$formatted, $characters] : [api::normalise($config, $formatted)];
        return in_array(strtoupper($stored), array_map('strtoupper', $shapes), true) ? $characters : null;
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
