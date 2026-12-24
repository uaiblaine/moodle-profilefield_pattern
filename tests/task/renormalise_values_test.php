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

use PHPUnit\Framework\Attributes\CoversClass;
use profilefield_pattern\local\config;
use profilefield_pattern\refusing_lock_factory;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/user/profile/definelib.php');
require_once($CFG->dirroot . '/user/profile/field/pattern/define.class.php');
require_once(__DIR__ . '/../fixtures/refusing_lock_factory.php');

/**
 * Tests for the task that rewrites stored values after a settings change, and its queueing
 *
 * @package    profilefield_pattern
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(renormalise_values::class)]
#[CoversClass(\profile_define_pattern::class)]
final class renormalise_values_test extends \advanced_testcase {
    /**
     * Create a pattern field.
     *
     * @param array $settings pattern settings for param3
     * @param string $shortname
     * @return \stdClass
     */
    private function create_field(array $settings, string $shortname = 'cpf'): \stdClass {
        return $this->getDataGenerator()->create_custom_profile_field([
            'datatype' => 'pattern', 'shortname' => $shortname, 'name' => $shortname,
            'param2' => 2048, 'param3' => config::encode($settings),
        ]);
    }

    /**
     * Store a value as it is, without the field type.
     *
     * @param \stdClass $field
     * @param string $value
     * @return int the user id
     */
    private function store(\stdClass $field, string $value): int {
        global $DB;
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $DB->insert_record('user_info_data', ['userid' => $userid, 'fieldid' => $field->id, 'data' => $value]);
        return $userid;
    }

    /**
     * Save a field's definition with some pattern settings, as the definition form does.
     *
     * @param \stdClass $field
     * @param array $pattern
     * @param array $columns other columns to change
     * @return void
     */
    private function define(\stdClass $field, array $pattern, array $columns = []): void {
        global $DB;
        $data = $DB->get_record('user_info_field', ['id' => $field->id], '*', MUST_EXIST);
        foreach ($columns as $name => $value) {
            $data->$name = $value;
        }
        $data->pattern = $pattern;
        (new \profile_define_pattern())->define_save($data);
    }

    /**
     * The adhoc tasks of this class waiting to run.
     *
     * @return array
     */
    private function queued(): array {
        return \core\task\manager::get_adhoc_tasks(renormalise_values::class);
    }

    /**
     * The stored value of a user.
     *
     * @param \stdClass $field
     * @param int $userid
     * @return string
     */
    private function stored(\stdClass $field, int $userid): string {
        global $DB;
        return $DB->get_field('user_info_data', 'data', ['fieldid' => $field->id, 'userid' => $userid], MUST_EXIST);
    }

    /**
     * Saving an existing field with changed pattern settings queues the task; unchanged settings
     * and a new field do not.
     */
    public function test_a_settings_change_queues_the_task(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'cpf']);

        $this->define($field, ['preset' => 'cpf'], ['name' => 'Renamed']);
        $this->assertSame([], $this->queued());
        $new = clone $field;
        unset($new->id);
        $new->shortname = 'new';
        $new->pattern = ['preset' => 'cpf', 'storeformat' => 'raw'];
        (new \profile_define_pattern())->define_save($new);
        $this->assertTrue($DB->record_exists('user_info_field', ['shortname' => 'new']));
        $this->assertSame([], $this->queued());

        $this->define($field, ['preset' => 'cpf', 'storeformat' => 'raw']);
        $tasks = $this->queued();
        $this->assertCount(1, $tasks);
        $this->assertSame((int) $field->id, (int) reset($tasks)->get_custom_data()->fieldid);

        // The first task may be running with the settings it read: the same change made again needs its own.
        $this->define($field, ['preset' => 'cpf']);
        $this->define($field, ['preset' => 'cpf', 'storeformat' => 'raw']);
        $this->assertCount(3, $this->queued());
    }

    /**
     * Nothing is queued before the settings are saved: a cron that ran the task then would read the old ones.
     */
    public function test_the_task_is_not_queued_before_the_settings_are_saved(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'cpf']);
        $data = $DB->get_record('user_info_field', ['id' => $field->id], '*', MUST_EXIST);
        $data->pattern = ['preset' => 'cpf', 'storeformat' => 'raw'];

        $define = new \profile_define_pattern();
        $define->define_save_preprocess(clone $data);
        $this->assertSame(['preset' => 'cpf'], config::decode($DB->get_field('user_info_field', 'param3', ['id' => $field->id])));
        $this->assertSame([], $this->queued());

        // Control: the whole save queues it.
        $define->define_save($data);
        $this->assertCount(1, $this->queued());
    }

    /**
     * Settings changed again while the task runs reach the stored values too.
     */
    public function test_a_change_made_while_the_task_runs_is_applied(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'cpf']);
        $first = $this->store($field, '529.982.247-25');
        $second = $this->store($field, '111.444.777-35');

        $this->define($field, ['preset' => 'cpf', 'storeformat' => 'raw']);
        [$running] = array_values($this->queued());
        $task = $this->hooked_task($field, fn() => $this->define($field, ['preset' => 'cpf', 'storeformat' => 'masked']));
        ob_start();
        $task->execute();
        // The first task goes on with the settings it read, and then cron deletes it.
        $this->assertSame('52998224725', $this->stored($field, $first));
        $DB->delete_records('task_adhoc', ['id' => $running->get_id()]);

        $this->assertCount(1, $this->queued(), 'The second change has a task of its own');
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame('529.982.247-25', $this->stored($field, $first));
        $this->assertSame('111.444.777-35', $this->stored($field, $second));
    }

    /**
     * Text typed while the field had no format is in use for the one it gets: a unique field refuses it in the new shape.
     */
    public function test_text_typed_without_a_format_is_in_use_in_the_new_shape(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'none']);
        $DB->set_field('user_info_field', 'forceunique', 1, ['id' => $field->id]);
        $this->store($field, '529 982 247 25');
        $other = $this->getDataGenerator()->create_user();
        $validate = fn(string $value) => profile_validation((object) ['id' => $other->id, 'profile_field_cpf' => $value], []);
        $inuse = ['profile_field_cpf' => get_string('valuealreadyused')];

        ob_start();
        $this->define($field, ['preset' => 'cpf']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->assertSame($inuse, $validate('529.982.247-25'));
        $this->assertSame([], $validate('111.444.777-35'), 'Control: another value is free');
        ob_end_clean();
    }

    /**
     * Two changes before one cron run: the values stored under each of the replaced settings reach the last ones.
     */
    public function test_two_changes_before_one_cron_run(): void {
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'custom', 'mask' => '+55 (99) 9999']);
        $first = $this->store($field, '+55 (55) 1234');
        $this->define($field, ['preset' => 'custom', 'mask' => '+55 (99) 9999', 'storeformat' => 'raw']);
        $second = $this->store($field, '551234');
        $this->define($field, ['preset' => 'custom', 'mask' => '+55 99 9999', 'storeformat' => 'masked']);
        $third = $this->store($field, '+55 11 1234');
        $this->assertCount(2, $this->queued());

        ob_start();
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame('+55 55 1234', $this->stored($field, $first));
        $this->assertSame('+55 55 1234', $this->stored($field, $second));
        $this->assertSame('+55 11 1234', $this->stored($field, $third), 'Control: one saved after the changes');
    }

    /**
     * A value a wrong mask left behind is rewritten once the right one follows the settings that stored it.
     */
    public function test_a_value_left_behind_follows_its_own_settings(): void {
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'custom', 'mask' => '0(99) 9999']);
        $user = $this->store($field, '0(62) 4502');
        $masks = [
            '(99) 99999' => '0(62) 4502',
            '99 99999' => '0(62) 4502',
            '0(99) 9999' => '0(62) 4502',
            '0 99 9999' => '0 62 4502',
        ];
        ob_start();
        foreach ($masks as $mask => $expected) {
            $this->define($field, ['preset' => 'custom', 'mask' => $mask]);
            $this->runAdhocTasks(renormalise_values::class);
            $this->assertSame($expected, $this->stored($field, $user), $mask);
        }
        ob_end_clean();
    }

    /**
     * "Typed characters only" does not show a value left behind as another one, nor does the next change store that one.
     */
    public function test_a_value_left_behind_is_shown_as_stored(): void {
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'custom', 'mask' => '0(99) 9999']);
        $user = $this->store($field, '0(62) 4502');
        $shown = fn(): string => (new \profile_field_pattern((int) $field->id, $user))->display_data();
        $wrong = ['preset' => 'custom', 'mask' => '(99) 99999'];
        ob_start();
        foreach (['raw', 'masked', 'raw'] as $storeformat) {
            $this->define($field, $wrong + ['storeformat' => $storeformat]);
            $this->runAdhocTasks(renormalise_values::class);
            $this->assertSame('0(62) 4502', $this->stored($field, $user), $storeformat);
            $this->assertSame('0(62) 4502', $shown(), $storeformat);
        }
        // Control: the settings that stored it, then their own typed characters.
        foreach (['masked' => '0(62) 4502', 'raw' => '624502'] as $storeformat => $expected) {
            $this->define($field, ['preset' => 'custom', 'mask' => '0(99) 9999', 'storeformat' => $storeformat]);
            $this->runAdhocTasks(renormalise_values::class);
            $this->assertSame($expected, $this->stored($field, $user), $storeformat);
            $this->assertSame('0(62) 4502', $shown(), $storeformat);
        }
        ob_end_clean();
    }

    /**
     * A new year in the mask leaves the values of the last one, so a unique field takes the same number again.
     */
    public function test_a_value_with_another_year_is_not_in_use(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'custom', 'mask' => '2026/9999']);
        $DB->set_field('user_info_field', 'forceunique', 1, ['id' => $field->id]);
        $owner = $this->store($field, '2026/0123');
        $other = $this->getDataGenerator()->create_user();
        $validate = fn(string $value) => profile_validation((object) ['id' => $other->id, 'profile_field_cpf' => $value], []);
        $inuse = ['profile_field_cpf' => get_string('valuealreadyused')];

        ob_start();
        $this->define($field, ['preset' => 'custom', 'mask' => '2027/9999']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->assertSame([], $validate('2027/0123'));
        $this->store($field, '2027/0123');

        // Back to the first year: the values of the two stay apart.
        $this->define($field, ['preset' => 'custom', 'mask' => '2026/9999']);
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame('2026/0123', $this->stored($field, $owner));
        $this->assertSame($inuse, $validate('2026/0123'), 'Control: a value in use');
        $this->assertSame([], $validate('2026/0124'));
    }

    /**
     * A mask that takes a literal for what was typed keeps its values in use, one that it rejects among them.
     */
    public function test_a_mask_narrowed_to_a_prefix_keeps_its_values_in_use(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'custom', 'mask' => '9999/9999']);
        $DB->set_field('user_info_field', 'forceunique', 1, ['id' => $field->id]);
        $rejected = $this->store($field, '2025/0009');
        $this->store($field, '2026/0123');
        $other = $this->getDataGenerator()->create_user();
        $validate = fn(string $value) => profile_validation((object) ['id' => $other->id, 'profile_field_cpf' => $value], []);
        $inuse = ['profile_field_cpf' => get_string('valuealreadyused')];

        ob_start();
        $this->define($field, ['preset' => 'custom', 'mask' => '2026/9999']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->store($field, '2026/0777');
        $this->define($field, ['preset' => 'custom', 'mask' => '2026-9999', 'storeformat' => 'raw']);
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame($inuse, $validate('2026-0123'));
        $this->assertSame($inuse, $validate('2026-0777'));
        $this->assertSame('2025/0009', $this->stored($field, $rejected));
        $this->assertSame([], $validate('2026-0009'), 'Control: another value is free');
    }

    /**
     * A profile saved with the value it was given keeps it, also when the current mask would read it as another one.
     */
    public function test_an_untouched_value_is_not_rewritten_by_a_save(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $field = $this->create_field(['preset' => 'custom', 'mask' => '0(99) 9999-9999']);
        $DB->set_field('user_info_field', 'forceunique', 1, ['id' => $field->id]);
        $userid = $this->store($field, '0(62) 4502-2464');
        $this->store($field, '(06) 24502-2464');
        $this->define($field, ['preset' => 'custom', 'mask' => '(99) 99999-9999']);
        $user = (object) ['id' => $userid];
        profile_load_data($user);
        $this->assertSame('0(62) 4502-2464', $user->profile_field_cpf);

        // Nor is it compared with the other users as the value it would be misread as.
        $this->assertSame([], profile_validation($user, []));
        profile_save_data($user);
        $this->assertSame('0(62) 4502-2464', $this->stored($field, $userid));

        // Control: a value somebody typed is compared and stored as the mask reads it.
        $user->profile_field_cpf = '06245022464';
        $this->assertArrayHasKey('profile_field_cpf', profile_validation($user, []));
        $user->profile_field_cpf = '62945022464';
        $this->assertSame([], profile_validation($user, []));
        profile_save_data($user);
        $this->assertSame('(62) 94502-2464', $this->stored($field, $userid));
    }

    /**
     * A value the task left is not taken for another one when the profile is saved again.
     */
    public function test_a_value_left_as_stored_is_not_misread_by_the_next_save(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $field = $this->create_field(['preset' => 'custom', 'mask' => '099999999']);
        $userid = $this->store($field, '011112222');
        $this->define($field, ['preset' => 'custom', 'mask' => '0999999999']);
        ob_start();
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame('011112222', $this->stored($field, $userid));

        // The form sends back the value it was given.
        $user = (object) ['id' => $userid];
        profile_load_data($user);
        $this->assertSame('011112222', $user->profile_field_cpf);
        $this->assertArrayHasKey('profile_field_cpf', profile_validation($user, []));
        profile_save_data($user);
        $this->assertSame('011112222', $this->stored($field, $userid));

        // Control: the number typed whole, with its new digit.
        $user->profile_field_cpf = '0911112222';
        $this->assertSame([], profile_validation($user, []));
        profile_save_data($user);
        $this->assertSame('0911112222', $this->stored($field, $userid));
    }

    /**
     * A value saved after the task read the old one stays, a change of the case alone included.
     */
    public function test_a_value_saved_meanwhile_is_kept(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'custom', 'mask' => 'AA-99', 'storeformat' => 'raw']);
        $first = $this->store($field, 'ab-12');
        $second = $this->store($field, 'cd-34');
        $case = $this->store($field, 'ef-56');

        $task = $this->hooked_task($field, function () use ($DB, $field, $second, $case): void {
            $DB->set_field('user_info_data', 'data', 'zz99', ['fieldid' => $field->id, 'userid' => $second]);
            $DB->set_field('user_info_data', 'data', 'EF-56', ['fieldid' => $field->id, 'userid' => $case]);
        });
        $this->expectOutputRegex('/unless saved meanwhile/');
        $task->execute();

        $this->assertSame('zz99', $this->stored($field, $second));
        $this->assertSame('EF-56', $this->stored($field, $case));
        // Control: a value nobody saved is rewritten.
        $this->assertSame('ab12', $this->stored($field, $first));
    }

    /**
     * The task of a field, with another request's work done right before its first write.
     *
     * @param \stdClass $field
     * @param callable $meanwhile
     * @return renormalise_values
     */
    private function hooked_task(\stdClass $field, callable $meanwhile): renormalise_values {
        $task = new class () extends renormalise_values {
            /** @var callable|null Run once, before the first write. */
            public $meanwhile;

            /**
             * Let the other request go first.
             *
             * @param int $id
             * @param string $stored
             * @param string $normalised
             * @return void
             */
            protected function rewrite_value(int $id, string $stored, string $normalised): void {
                if ($this->meanwhile) {
                    ($this->meanwhile)();
                    $this->meanwhile = null;
                }
                parent::rewrite_value($id, $stored, $normalised);
            }
        };
        $task->meanwhile = $meanwhile;
        $task->set_custom_data((object) ['fieldid' => $field->id]);
        return $task;
    }

    /**
     * A field another task is rewriting is left to it and tried again later.
     */
    public function test_a_field_being_rewritten_is_tried_again_later(): void {
        global $CFG;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'cpf', 'storeformat' => 'raw']);
        $user = $this->store($field, '529.982.247-25');
        $previous = (object) ['preset' => 'cpf'];
        $task = new renormalise_values();
        $task->set_custom_data((object) ['fieldid' => $field->id, 'previous' => $previous]);

        $CFG->lock_factory = refusing_lock_factory::class;
        refusing_lock_factory::$asked = [];
        ob_start();
        $task->execute();
        $this->assertSame([renormalise_values::LOCK_TYPE . '/' . $field->id], refusing_lock_factory::$asked);
        $this->assertSame('529.982.247-25', $this->stored($field, $user));
        $tasks = $this->queued();
        $this->assertCount(1, $tasks);
        $this->assertGreaterThan(time(), (int) reset($tasks)->get_next_run_time());
        $this->assertEquals($previous, reset($tasks)->get_custom_data()->previous);

        // Control: with the lock free the same task rewrites.
        unset($CFG->lock_factory);
        $task->execute();
        ob_end_clean();
        $this->assertSame('52998224725', $this->stored($field, $user));
    }

    /**
     * The task rewrites the values the current settings accept, leaves a rejected one and the
     * other fields' values as they are.
     */
    public function test_execute_rewrites_accepted_values_only(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'cpf', 'storeformat' => 'raw']);
        $other = $this->create_field(['preset' => 'cpf'], 'other');
        $masked = $this->store($field, '529.982.247-25');
        $raw = $this->store($field, '11144477735');
        $rejected = $this->store($field, '529.982.247-26');
        $empty = $this->store($field, '');
        $untouched = $this->store($other, '111.444.777-35');

        $task = new renormalise_values();
        $task->set_custom_data((object) ['fieldid' => $field->id]);
        $this->expectOutputRegex('/cpf: 1 values in another shape rewritten.* 1 left as stored/');
        $task->execute();

        $stored = fn(\stdClass $f, int $userid) =>
            $DB->get_field('user_info_data', 'data', ['fieldid' => $f->id, 'userid' => $userid]);
        $this->assertSame('52998224725', $stored($field, $masked));
        $this->assertSame('11144477735', $stored($field, $raw));
        $this->assertSame('529.982.247-26', $stored($field, $rejected));
        $this->assertSame('', $stored($field, $empty));
        $this->assertSame('111.444.777-35', $stored($other, $untouched));
    }

    /**
     * A field deleted, or no longer a pattern field, before the task runs is skipped.
     */
    public function test_execute_skips_a_missing_field(): void {
        global $DB;
        $this->resetAfterTest();
        $text = $this->getDataGenerator()->create_custom_profile_field([
            'datatype' => 'text', 'shortname' => 'nick', 'name' => 'Nick',
        ]);
        $DB->insert_record('user_info_data', ['userid' => 2, 'fieldid' => $text->id, 'data' => '529.982.247-25']);

        $task = new renormalise_values();
        $task->set_custom_data((object) ['fieldid' => $text->id]);
        $task->execute();

        $this->assertSame('529.982.247-25', $DB->get_field('user_info_data', 'data', ['fieldid' => $text->id]));
        $this->expectOutputString('');
    }
}
