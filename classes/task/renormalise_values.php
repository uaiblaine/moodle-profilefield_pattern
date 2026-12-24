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
 * earlier settings that would store it exactly as it is, and rewritten only when all of them lead to the same new value
 * and people still see the same letters and digits in it ({@see self::shape_of()}).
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
            $normalised = self::new_shape($config, $stored, $earlier, $readings);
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
     * What several strings have in common, be they the characters read in a value or the new values they lead to
     *
     * The one place that compares them: the case never tells two apart, since a `*` token changes it.
     *
     * @param array $texts strings, null for one that is not known
     * @return string|null null when there is none, or they differ in more than the case
     */
    private static function agreed(array $texts): ?string {
        $texts = array_filter($texts, 'is_string');
        if (count(array_unique(array_map('strtoupper', $texts))) !== 1) {
            return null;
        }
        // A `*` token reads a letter in upper case: a lower-case one is as it was stored.
        rsort($texts, SORT_STRING);
        return $texts[0];
    }

    /**
     * A stored value in the shape the current settings store
     *
     * A value the current settings would store as it is has nothing to change, whatever the earlier ones read in it:
     * it may have been saved after the change. Nor is there anything to ask them when only the punctuation between its groups
     * of letters and digits changes. Any other becomes what all the settings that may have stored it make of it, and stays
     * when one of them says otherwise. Without a mask in the current settings any shape is theirs.
     *
     * @param array $config the current configuration
     * @param string $stored the stored value
     * @param array $earlier see {@see self::earlier_settings()}
     * @param array $readings see {@see self::readings()}
     * @return string|null null when the current settings reject the value, or the readings do not tell what it holds
     */
    private static function new_shape(array $config, string $stored, array $earlier, array $readings): ?string {
        $shown = api::format($config, $stored);
        $accepted = api::validate($config, $shown) === null;
        if (!api::masks($config) || ($accepted && api::normalise($config, $shown) === $stored)) {
            return $accepted ? $stored : null;
        }
        $typed = preg_replace('/[^0-9A-Za-z]+/', '', $stored);
        $normalised = api::normalise($config, $typed);
        if (api::validate($config, $typed) === null && self::groups($normalised) === self::groups($stored)) {
            return $normalised;
        }

        $shapes = [];
        foreach (array_filter($readings, 'is_string') as $key => $characters) {
            $shapes[] = self::shape_of($config, $stored, $earlier[$key], $characters);
        }
        return in_array(null, $shapes, true) ? null : self::agreed($shapes);
    }

    /**
     * The new shape of a value that some settings stored, when it still is the same value to the people who see it
     *
     * It is when it shows the same letters and digits in the same groups, whatever the masks take for a literal. With
     * other groups the current mask has to read the same characters in it, and the literals that are letters or digits may
     * have been put in or taken out, never replaced: `2026/0123` is not `2027/0123`.
     *
     * @param array $config the current configuration
     * @param string $stored the stored value
     * @param array $settings the settings that stored it, empty for settings without a mask
     * @param string $characters what they read in it
     * @return string|null null when the current settings reject it, or it would be another value
     */
    private static function shape_of(array $config, string $stored, array $settings, string $characters): ?string {
        $shown = api::format(['storeformat' => 'raw'] + $config, $characters);
        if (api::validate($config, $shown) !== null) {
            return null;
        }
        $normalised = api::normalise($config, $shown);
        $before = api::format($settings, $stored);
        $after = api::format($config, $normalised);
        if (self::groups($before) === self::groups($after)) {
            return $normalised;
        }
        // A mask with alternatives may read its own shape in another way.
        if (self::agreed([$characters, self::characters($config, $normalised) ?? '']) === null) {
            return null;
        }
        // What had no mask was read by the current one.
        return $settings === [] || self::keeps_literals(
            self::literals($settings, $before, $characters),
            self::literals($config, $after, $characters)
        ) ? $normalised : null;
    }

    /**
     * The letters and digits that a mask has before each character of a value and after the last
     *
     * @param array $config a configuration with a mask
     * @param string $shown the value as the configuration shows it
     * @param string $characters the characters the mask reads in it
     * @return array list of strings, one more than there are characters; empty when no alternative shows it so
     */
    private static function literals(array $config, string $shown, string $characters): array {
        foreach (api::masks($config) as $mask) {
            $runs = preg_split('/[9A*]/', $mask);
            $filled = '';
            foreach ($runs as $position => $run) {
                $filled .= $run . ($characters[$position] ?? '');
            }
            if (count($runs) === strlen($characters) + 1 && strcasecmp($filled, $shown) === 0) {
                return preg_replace('/[^0-9A-Z]+/', '', array_map('strtoupper', $runs));
            }
        }
        return [];
    }

    /**
     * Whether the literals of two masks are the same, or those of one with some put in: none is replaced
     *
     * @param array $before see {@see self::literals()}
     * @param array $after the same of the other mask
     * @return bool
     */
    private static function keeps_literals(array $before, array $after): bool {
        $gone = implode('', array_diff_assoc($before, $after));
        $new = implode('', array_diff_assoc($after, $before));
        return $before !== [] && $after !== [] && ($gone === '' || $new === '');
    }

    /**
     * The letters and digits of a value, in upper case, in the groups its punctuation makes
     *
     * @param string $value the value, as it is shown or stored
     * @return array list of strings
     */
    private static function groups(string $value): array {
        return preg_split('/[^0-9A-Z]+/', strtoupper($value), -1, PREG_SPLIT_NO_EMPTY);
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
