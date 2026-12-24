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
 * them as a character of the value. Nothing on the row says which settings those were, so a value is read by all the
 * earlier settings that would store it exactly as it is, and rewritten only when they read the same characters in it.
 * Settings are remembered (`param4` of the field) while a value they may have stored is still in their shape,
 * whether the current settings reject it or read it differently ({@see self::is_settled()}): later settings may take it.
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
        $remembered = (string) $field->param4;
        $earlier = self::earlier_settings($fieldid, $previous, $remembered);
        $needed = [];
        $rewritten = 0;
        $rejected = 0;
        $rows = $DB->get_recordset('user_info_data', ['fieldid' => $fieldid], 'id', 'id, data');
        foreach ($rows as $row) {
            $stored = (string) $row->data;
            if (trim($stored) === '') {
                continue;
            }
            $readings = self::readings($earlier, $config, $stored);
            $normalised = self::new_shape($config, $stored, $readings);
            if ($normalised !== null && $normalised !== $stored) {
                $this->rewrite_value((int) $row->id, $stored, $normalised);
                $rewritten++;
                continue;
            }
            $rejected += $normalised === null ? 1 : 0;
            if ($normalised === null || !self::is_settled($config, $stored, $readings)) {
                $needed += $readings;
            }
        }
        $rows->close();

        $needed = array_values(array_intersect_key($earlier, $needed));
        $needed = $needed ? json_encode($needed) : '';
        if ($needed !== $remembered) {
            $DB->set_field('user_info_field', 'param4', $needed, ['id' => $fieldid]);
        }

        mtrace("Profile field {$field->shortname}: {$rewritten} values in another shape rewritten, unless saved meanwhile; " .
            "{$rejected} left as stored: the current settings reject them, or the earlier ones do not tell what they hold.");
    }

    /**
     * The settings the field's values may have been stored under
     *
     * Those remembered, those before the change, and those before each change whose task is still waiting: a value
     * saved between two changes was stored under the later one. Only the settings a value is read by are kept, once each.
     *
     * @param int $fieldid user_info_field id
     * @param array $previous the configuration before the change, empty when unknown
     * @param string $remembered the settings an earlier run found still needed, as JSON
     * @return array key => configuration, an empty one for settings without a mask
     */
    private static function earlier_settings(int $fieldid, array $previous, string $remembered): array {
        $configs = array_filter((array) json_decode($remembered, true), 'is_array');
        $configs[] = $previous;
        foreach (\core\task\manager::get_adhoc_tasks(self::class) as $task) {
            $data = $task->get_custom_data();
            if ((int) ($data->fieldid ?? 0) === $fieldid) {
                $configs[] = (array) ($data->previous ?? []);
            }
        }
        $earlier = [];
        foreach ($configs as $config) {
            $config = array_intersect_key($config, ['preset' => true, 'mask' => true, 'storeformat' => true]);
            $config = api::masks($config) ? $config : [];
            $earlier[json_encode($config)] = $config;
        }
        return $earlier;
    }

    /**
     * What each of the earlier settings that may have stored a value reads in it
     *
     * Without a mask a value was stored as it was typed, whatever it is: the current mask reads it as if it were typed
     * now. Where an earlier mask stores it exactly so, that mask says more, unless it is in a shape of the current one too.
     *
     * @param array $earlier see {@see self::earlier_settings()}
     * @param array $config the current configuration
     * @param string $stored the stored value
     * @return array key of the settings => the characters, null when settings without a mask do not tell them
     */
    private static function readings(array $earlier, array $config, string $stored): array {
        $readings = [];
        $free = null;
        foreach ($earlier as $key => $settings) {
            if (!api::masks($settings)) {
                $free = $key;
                continue;
            }
            $characters = self::characters($settings, $stored);
            if ($characters !== null) {
                $readings[$key] = $characters;
            }
        }
        if ($free !== null) {
            $readings[$free] = self::characters($config, $stored, $readings ? ['masked', 'raw'] : []);
        }
        return $readings;
    }

    /**
     * The characters that all readings of a value have in common
     *
     * The one place that compares readings: the case never tells two apart, since a `*` token changes it.
     *
     * @param array $readings see {@see self::readings()}
     * @return string|null null when there is none, or they differ in more than the case
     */
    private static function agreed(array $readings): ?string {
        $readings = array_filter($readings, 'is_string');
        if (count(array_unique(array_map('strtoupper', $readings))) !== 1) {
            return null;
        }
        // A `*` token reads a letter in upper case: a lower-case one is as it was stored.
        rsort($readings, SORT_STRING);
        return $readings[0];
    }

    /**
     * A stored value in the shape the current settings store
     *
     * A value the current settings would store as it is has nothing to change, whatever the earlier ones read in it:
     * it may have been saved after the change. Any other is taken apart by the settings it was stored under, and only
     * its characters are put in the new shape. Without a mask in the current settings any shape is theirs.
     *
     * @param array $config the current configuration
     * @param string $stored the stored value
     * @param array $readings see {@see self::readings()}
     * @return string|null null when the current settings reject the value, or the readings do not tell what it holds
     */
    private static function new_shape(array $config, string $stored, array $readings): ?string {
        $shown = api::format($config, $stored);
        $accepted = api::validate($config, $shown) === null;
        if (!api::masks($config) || ($accepted && api::normalise($config, $shown) === $stored)) {
            return $accepted ? $stored : null;
        }

        $characters = self::agreed($readings);
        if ($characters === null) {
            return null;
        }
        $shown = api::format(['storeformat' => 'raw'] + $config, $characters);
        if (api::validate($config, $shown) !== null) {
            return null;
        }
        $normalised = api::normalise($config, $shown);
        // A mask with alternatives may read its own shape in another way.
        $readback = self::characters($config, $normalised) ?? '';
        return self::agreed([$characters, $readback]) !== null ? $normalised : null;
    }

    /**
     * Whether a value the current settings store as it is belongs to them, so that no earlier ones are needed for it
     *
     * It does when the earlier settings read the same characters in it, and when the current ones show it unchanged and
     * take all its letters and digits for characters, none for a literal: whichever settings stored it, it is now what
     * they say it is. Never without a mask, which says nothing about the shape a value is in.
     *
     * @param array $config the current configuration
     * @param string $stored the stored value
     * @param array $readings see {@see self::readings()}
     * @return bool
     */
    private static function is_settled(array $config, string $stored, array $readings): bool {
        if (!api::masks($config)) {
            return false;
        }
        $characters = self::characters($config, $stored) ?? '';
        return self::agreed([...array_values($readings), $characters]) !== null
            || ($characters === preg_replace('/[^0-9A-Za-z]/', '', $stored) && api::format($config, $stored) === $stored);
    }

    /**
     * The characters some settings read in a value, without the literals of their mask
     *
     * Only a value in the one shape settings store, formatted or typed characters only, was stored under them.
     * Any other was stored under other settings, however well the mask can read it, and what it reads may be a
     * literal of the earlier mask.
     *
     * @param array $config a configuration with a mask
     * @param string $stored the stored value
     * @param array|null $storeformats the "Store as" values whose shape the value may be in, empty for whatever the mask
     *      takes, null for the one of the configuration
     * @return string|null null when the mask rejects the value, or it is in another shape
     */
    private static function characters(array $config, string $stored, ?array $storeformats = null): ?string {
        $mask = array_intersect_key($config, ['preset' => true, 'mask' => true]);
        $shown = api::format($config, $stored);
        if (api::validate($mask, $shown) !== null) {
            return null;
        }
        $formatted = api::normalise($mask, $shown);
        $characters = api::normalise(['storeformat' => 'raw'] + $mask, $formatted);
        $shapes = array_map(
            fn($storeformat): string => strtoupper(api::normalise(['storeformat' => $storeformat] + $mask, $formatted)),
            $storeformats ?? [$config['storeformat'] ?? '']
        );
        return $shapes === [] || in_array(strtoupper($stored), $shapes, true) ? $characters : null;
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
