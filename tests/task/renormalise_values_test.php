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
use PHPUnit\Framework\Attributes\DataProvider;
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
     * Masks changed under a stored value that keeps its literals.
     *
     * @return array
     */
    public static function changed_mask_provider(): array {
        return [
            'one more digit' => ['0(99) 9999-9999', '0(99) 99999-9999', '0(11) 3333-4444', '0(11) 3333-4444'],
            'an alternative whose literal the value has' => ['99-99', '0999|9999', '01-23', '01-23'],
            'one more digit, no punctuation' => ['099999999', '0999999999', '011112222', '011112222'],
            'other punctuation, digits that begin as the literal' => ['0-999', '0-9-99', '0-012', '0-0-12'],
        ];
    }

    /**
     * The rewrite never takes a literal of the earlier mask for one of the value's own characters.
     *
     * @param string $before the mask the value was stored under
     * @param string $after the mask that replaces it
     * @param string $value the stored value
     * @param string $expected the value after the task
     */
    #[DataProvider('changed_mask_provider')]
    public function test_a_literal_never_becomes_part_of_the_value(
        string $before,
        string $after,
        string $value,
        string $expected
    ): void {
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'custom', 'mask' => $before]);
        $user = $this->store($field, $value);

        $this->define($field, ['preset' => 'custom', 'mask' => $after]);
        ob_start();
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame($expected, $this->stored($field, $user));
    }

    /**
     * Settings changed several times, each list of changes run by cron at once
     *
     * @return array
     */
    public static function several_changes_provider(): array {
        $old = '0(99) 9999-9999';
        $new = '(99) 99999-9999';
        $left = '0(62) 4502-2464';
        return [
            'another setting later' => [$old, [[['mask' => $new]], [['maxlength' => 90]]], $left, $left],
            'another setting later, no punctuation in the first mask' => [
                '09999999999', [[['mask' => $new]], [['maxlength' => 90]]], '06245022464', '06245022464',
            ],
            'another setting later, a formatted value where typed characters are stored' => [
                '0-99', [[['mask' => '9-99', 'storeformat' => 'raw']], [['maxlength' => 90]]], '0-62', '0-62',
            ],
            'a value in the shape the settings do not store' => [$new, [[['maxlength' => 90]]], '62945022464', '62945022464'],
            'control: the same, the storage changed and changed back' => [
                $new, [[['storeformat' => 'raw'], ['storeformat' => 'masked']]], '62945022464', '(62) 94502-2464',
            ],
            'the storage changed and changed back' => [
                $old, [[['mask' => $new]], [['storeformat' => 'raw'], ['storeformat' => 'masked']]], $left, $left,
            ],
            'two masks before one cron run' => [$old, [[['mask' => '(99) 9999-99999'], ['mask' => $new]]], $left, $left],
            'the format removed in between' => [
                $old, [[['preset' => 'none']], [['preset' => 'custom', 'mask' => $new]]], $left, $left,
            ],
            'the format removed for good' => [$old, [[['preset' => 'none']]], $left, $left],
            'a value the regular expression rejects' => ['99-99', [[['mask' => '9999', 'regex' => '1.*']]], '23-45', '23-45'],
            'control: one it accepts' => ['99-99', [[['mask' => '9999', 'regex' => '1.*']]], '13-45', '1345'],
            'a value the last mask already stores' => ['9999', [[['mask' => '0999'], ['mask' => '9999|999']]], '0123', '0123'],
            'the regular expression corrected after typed characters became formatted values' => [
                $new,
                [[['storeformat' => 'raw', 'regex' => '\d{11}']], [['storeformat' => 'masked']], [['regex' => '\(\d\d\) .*']]],
                '62945022464', '(62) 94502-2464',
            ],
            'the regular expression corrected after formatted values became typed characters' => [
                $new,
                [[['storeformat' => 'raw', 'regex' => '\(\d\d\) .*']], [['maxlength' => 90]], [['regex' => '\d{11}']]],
                '(62) 94502-2464', '62945022464',
            ],
            'a wrong mask corrected on a field that had no format' => [
                '9-9', [[['preset' => 'none']], [['preset' => 'custom', 'mask' => '9999']], [['mask' => $new]]],
                '62945022464', '(62) 94502-2464',
            ],
            'typed characters stored in between, no punctuation in the first mask' => [
                '09999999999', [[['mask' => $new]], [['storeformat' => 'raw']], [['storeformat' => 'masked']]],
                '06245022464', '06245022464',
            ],
            'the format removed in between, no punctuation in the first mask' => [
                '09999999999', [[['preset' => 'none']], [['preset' => 'custom', 'mask' => $new]]], '06245022464', '06245022464',
            ],
            'a value two masks changed before one cron run read differently' => [
                '0999', [[['mask' => '9999'], ['mask' => '9.99|99-99']]], '0123', '0123',
            ],
            'control: one only the first of them reads' => [
                '0-999', [[['mask' => '9999'], ['mask' => '9.99|99-99']]], '0-123', '1.23',
            ],
            'two masks that read it alike but for the case' => [
                '**-99', [[['mask' => 'AA-99'], ['mask' => 'AA99']]], 'ab-12', 'ab12',
            ],
            'a mask that stores upper case where the earlier one kept the case' => [
                'AAA-9999', [[['mask' => '***-9999']]], 'abc-1234', 'ABC-1234',
            ],
            'the same, typed characters only from now on' => [
                'AAA-9999', [[['mask' => '***-9999', 'storeformat' => 'raw']]], 'abc-1234', 'ABC1234',
            ],
            'the same, the format removed in between' => [
                'AAA-9999', [[['preset' => 'none']], [['preset' => 'custom', 'mask' => '***-9999']]], 'abc-1234', 'ABC-1234',
            ],
            'control: a mask that keeps the case too' => ['AAA-9999', [[['mask' => 'AAA 9999']]], 'abc-1234', 'abc 1234'],
            'a value the new mask stores as it is' => ['0999', [[['mask' => '9999|999']]], '0123', '0123'],
            'control: two masks that take the same characters' => [
                $old, [[['mask' => '0-99-9999-9999']], [['mask' => '99 9999 9999']]], $left, '62 4502 2464',
            ],
            'control: the same before one cron run' => [
                $old, [[['mask' => $new], ['mask' => '99 9999 9999']]], $left, '62 4502 2464',
            ],
            'a literal widened into tokens, then other punctuation' => [
                '2026/9999', [[['mask' => '9999/9999']], [['mask' => '9999-9999']]], '2026/0123', '2026-0123',
            ],
            'a prefix widened into tokens, then typed characters only' => [
                '+55 (99) 99999-9999', [[['mask' => '+99 (99) 99999-9999']], [['storeformat' => 'raw']]],
                '+55 (11) 99123-4567', '5511991234567',
            ],
            'control: a prefix both masks have' => [
                '+55 (99) 99999-9999', [[['mask' => '+55 99 99999 9999']], [['storeformat' => 'raw']]],
                '+55 (11) 99123-4567', '11991234567',
            ],
            'a value left behind by two masks before one cron run, after the mask that shows it unchanged' => [
                '2026/9999',
                [[['mask' => '9999/9999'], ['mask' => '9999-9999']], [['mask' => '9999/9999']], [['mask' => '9999-9999']]],
                '2026/0123', '2026-0123',
            ],
            'a formatted value where typed characters are stored, formatted values stored in between' => [
                '0-99', [[['mask' => '9-99', 'storeformat' => 'raw']], [['storeformat' => 'masked']], [['storeformat' => 'raw']]],
                '0-62', '062',
            ],
            'a value shown unchanged by a mask that takes its first digit for a literal' => [
                '9999', [[['mask' => '0999']], [['mask' => '9.99|99-99']]], '0123', '0123',
            ],
            'the format removed in between, a new mask that could take the literal for a digit' => [
                $old, [[['preset' => 'none']], [['preset' => 'phone_br']]], $left, '(62) 4502-2464',
            ],
            'the format removed in between, a new mask with a reading for either' => [
                '0999', [[['preset' => 'none']], [['preset' => 'custom', 'mask' => '9.99|99-99']]], '0123', '0123',
            ],
            'control: back to the first mask' => [$old, [[['mask' => $new]], [['mask' => $old]]], $left, $left],
            'the year of a mask replaced' => ['2026/9999', [[['mask' => '2027/9999']]], '2026/0123', '2026/0123'],
            'control: only its punctuation replaced' => ['2026/9999', [[['mask' => '2026-9999']]], '2026/0123', '2026-0123'],
            'control: the year taken out' => ['2026/9999', [[['mask' => '9999']]], '2026/0123', '0123'],
            'control: a year put in' => ['9999', [[['mask' => '2027/9999']]], '0123', '2027/0123'],
            'a value in the shape of a later alternative' => ['9-9-99', [[['mask' => '99-99|9-9-99']]], '1-2-34', '1-2-34'],
            'the format removed, punctuation at one end only' => ['#9999', [[['preset' => 'none']]], '#0123', '#0123'],
            'a mask that stores upper case, and puts punctuation in' => [
                'AAA9999', [[['mask' => '***-9999']]], 'abc1234', 'ABC-1234',
            ],
            'control: a year put in beside another literal' => [
                'PROC-9999', [[['mask' => 'PROC-9999/2027']]], 'PROC-0123', 'PROC-0123/2027',
            ],
            'control: one of two literals taken out' => [
                'PROC-9999/2027', [[['mask' => 'PROC 9999']]], 'PROC-0123/2027', 'PROC 0123',
            ],
            'a literal moved from the front to the end' => ['2026/9999', [[['mask' => '9999/2026']]], '2026/0123', '2026/0123'],
            'the country code of a mask replaced' => [
                '+55 (99) 99999-9999', [[['mask' => '+351 (99) 99999-9999']]], '+55 (11) 99123-4567', '+55 (11) 99123-4567',
            ],
            'a country code replaced by one that contains it' => [
                '+1 (999) 999-9999', [[['mask' => '+351 (999) 999-9999']]], '+1 (201) 555-0123', '+1 (201) 555-0123',
            ],
            'the same, a value that begins as the country code' => [
                '+1 (999) 999-9999', [[['mask' => '+351 (999) 999-9999']]], '+1 (120) 555-0123', '+1 (120) 555-0123',
            ],
            'typed characters shown with one year, formatted with another' => [
                '2026/9999',
                [[['mask' => '2026-9999', 'storeformat' => 'raw']], [['mask' => '2027/9999', 'storeformat' => 'masked']]],
                '2026/0123', '0123',
            ],
            'tokens narrowed to a prefix, typed characters only' => [
                '+99 (99) 99999-9999', [[['storeformat' => 'raw']], [['mask' => '+55 (99) 99999-9999']]],
                '+55 (11) 99123-4567', '11991234567',
            ],
            'control: another prefix' => [
                '+99 (99) 99999-9999', [[['storeformat' => 'raw']], [['mask' => '+55 (99) 99999-9999']]],
                '+35 (11) 99123-4567', '3511991234567',
            ],
            'tokens narrowed to a prefix, then typed characters only' => [
                '+99 (99) 99999-9999', [[['mask' => '+55 (99) 99999-9999']], [['storeformat' => 'raw']]],
                '+55 (11) 99123-4567', '11991234567',
            ],
            'a prefix widened by mistake and put back, then typed characters only' => [
                '+55 (99) 99999-9999',
                [[['mask' => '+99 (99) 99999-9999']], [['mask' => '+55 (99) 99999-9999']], [['storeformat' => 'raw']]],
                '+55 (11) 99123-4567', '11991234567',
            ],
            'letters narrowed to a prefix, then other punctuation' => [
                'AAA-9999', [[['mask' => 'CUR-9999']], [['mask' => 'CUR 9999']]], 'CUR-0123', 'CUR 0123',
            ],
            'a literal widened into tokens and the punctuation changed at once' => [
                '2026/9999', [[['mask' => '9999-9999']]], '2026/0123', '2026-0123',
            ],
        ];
    }

    /**
     * A value left as stored is still not misread when the settings change again.
     *
     * @param string $before the mask the value was stored under
     * @param array $runs per cron run, the changes made before it
     * @param string $value the stored value
     * @param string $expected the value after the last run
     */
    #[DataProvider('several_changes_provider')]
    public function test_a_value_is_not_misread_after_several_changes(
        string $before,
        array $runs,
        string $value,
        string $expected
    ): void {
        $this->resetAfterTest();
        $pattern = ['preset' => 'custom', 'mask' => $before];
        $field = $this->create_field($pattern);
        $user = $this->store($field, $value);

        ob_start();
        foreach ($runs as $changes) {
            foreach ($changes as $settings) {
                $columns = isset($settings['maxlength']) ? ['param2' => $settings['maxlength']] : [];
                $pattern = array_diff_key($settings, ['maxlength' => true]) + $pattern;
                $this->define($field, $pattern, $columns);
            }
            $this->runAdhocTasks(renormalise_values::class);
        }
        ob_end_clean();
        $this->assertSame($expected, $this->stored($field, $user));
    }

    /**
     * Text typed while the field had no format, and the format it gets.
     *
     * @return array
     */
    public static function free_text_provider(): array {
        $prefixed = ['preset' => 'custom', 'mask' => '+55 (99) 99999-9999'];
        return [
            'spaces for the punctuation' => [['preset' => 'cpf'], '529 982 247 25', '529.982.247-25'],
            'part of the punctuation' => [['preset' => 'cpf'], '529982247-25', '529.982.247-25'],
            'the same, typed characters only from now on' => [
                ['preset' => 'cpf', 'storeformat' => 'raw'], '529982247-25', '52998224725',
            ],
            'a phone number without parentheses' => [['preset' => 'phone_br'], '11 99123-4567', '(11) 99123-4567'],
            'a phone number without the space' => [['preset' => 'phone_br'], '(11)99123-4567', '(11) 99123-4567'],
            'the prefix typed, without punctuation' => [$prefixed, '5511991234567', '+55 (11) 99123-4567'],
            'the prefix left out' => [$prefixed, '(11) 99123-4567', '+55 (11) 99123-4567'],
            'one literal typed, another left out' => [['preset' => 'custom', 'mask' => '2026/99-X9'], '12-X3', '2026/12-X3'],
            'control: wrong check digits' => [['preset' => 'cpf'], '529 982 247 26', '529 982 247 26'],
            'control: a value that can be read in two ways' => [
                ['preset' => 'custom', 'mask' => '5599999999999'], '55119912345', '55119912345',
            ],
            'control: other text' => [['preset' => 'cpf'], 'not known', 'not known'],
        ];
    }

    /**
     * Text typed while the field had no format is read as if it were typed now.
     *
     * @param array $settings the format the field gets
     * @param string $value the stored value
     * @param string $expected the value after the task
     */
    #[DataProvider('free_text_provider')]
    public function test_text_typed_without_a_format(array $settings, string $value, string $expected): void {
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'none']);
        $user = $this->store($field, $value);

        $this->define($field, $settings);
        ob_start();
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame($expected, $this->stored($field, $user));
    }

    /**
     * Values of earlier settings are in use for the current ones: a unique field refuses them in the new shape.
     */
    public function test_a_value_of_earlier_settings_is_in_use_in_the_new_shape(): void {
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

        // One saved under a mask that took more characters than the one before it.
        $this->define($field, ['preset' => 'custom', 'mask' => '2026/9999']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->store($field, '2026/0123');
        $this->define($field, ['preset' => 'custom', 'mask' => '9999/9999']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->define($field, ['preset' => 'custom', 'mask' => '9999-9999']);
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame($inuse, $validate('2026-0123'));
        $this->assertSame([], $validate('2027-0123'), 'Control: another value is free');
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
    public function test_a_narrowed_mask_does_not_strand_the_values(): void {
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
     * Earlier settings are remembered while a value they stored is left behind, and no longer.
     */
    public function test_earlier_settings_are_forgotten_with_their_last_value(): void {
        global $DB;
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'custom', 'mask' => '0999']);
        $first = $this->store($field, '0123');
        $listed = fn() => array_column(json_decode(
            (string) $DB->get_field('user_info_field', 'param4', ['id' => $field->id]),
            true
        ) ?? [], 'mask');
        ob_start();
        $this->define($field, ['preset' => 'custom', 'mask' => '99.9']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->assertSame('12.3', $this->stored($field, $first));
        $this->assertSame([], $listed());

        // The first mask could read this one, but none of its values were left.
        $second = $this->store($field, '0456');
        $this->define($field, ['preset' => 'custom', 'mask' => '9999']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->assertSame(['99.9'], $listed());
        $this->define($field, ['preset' => 'custom', 'mask' => '99-99']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->assertSame('04-56', $this->stored($field, $second));
        $this->assertSame('12.3', $this->stored($field, $first));
        $this->assertSame(['99.9'], $listed());

        // Control: settings that take the value left behind end the list.
        $this->define($field, ['preset' => 'custom', 'mask' => '9-9-9|99-99']);
        $this->runAdhocTasks(renormalise_values::class);
        $this->assertSame('1-2-3', $this->stored($field, $first));
        $this->assertSame([], $listed());
        ob_end_clean();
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
     * A raw value that begins as the mask's literals is all its own: it gets them in front.
     */
    public function test_a_raw_value_that_begins_as_the_literals_is_rewritten(): void {
        $this->resetAfterTest();
        $pattern = ['preset' => 'custom', 'mask' => '+55 (99) 99999-9999', 'storeformat' => 'raw'];
        $field = $this->create_field($pattern);
        $user = $this->store($field, '55991234567');

        $this->define($field, ['storeformat' => 'masked'] + $pattern);
        ob_start();
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame('+55 (55) 99123-4567', $this->stored($field, $user));
    }

    /**
     * A raw value under a mask without punctuation, and the values other settings make of it.
     *
     * @return array
     */
    public static function raw_without_punctuation_provider(): array {
        return [
            'stored masked from now on' => ['5599999999999', ['storeformat' => 'masked'], '5555119912345'],
            'a mask two digits shorter' => ['5599999999999', ['mask' => '55999999999'], '55119912345'],
            'an alternative that could take the first digits for its literals' => [
                '99.999999999', ['storeformat' => 'masked', 'mask' => '5599999999999|55 999 999 999'], '5555119912345',
            ],
            'control: an alternative with other literals' => [
                '99.999999999', ['storeformat' => 'masked', 'mask' => '0099999999999|55 999 999 999'], '0055119912345',
            ],
        ];
    }

    /**
     * The first digits of a raw value stay its own, also where the mask has no punctuation to tell them by.
     *
     * @param string $before the mask the value was stored under
     * @param array $settings the settings that change
     * @param string $expected the value after the task
     */
    #[DataProvider('raw_without_punctuation_provider')]
    public function test_a_raw_value_without_punctuation(string $before, array $settings, string $expected): void {
        $this->resetAfterTest();
        $pattern = ['preset' => 'custom', 'mask' => $before, 'storeformat' => 'raw'];
        $field = $this->create_field($pattern);
        $user = $this->store($field, '55119912345');

        $this->define($field, $settings + $pattern);
        ob_start();
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame($expected, $this->stored($field, $user));
    }

    /**
     * Without a format, a raw value stays as it is: the settings accept it, and say nothing about another shape.
     */
    public function test_a_raw_value_stays_when_the_format_is_removed(): void {
        $this->resetAfterTest();
        $field = $this->create_field(['preset' => 'cpf', 'storeformat' => 'raw']);
        $user = $this->store($field, '52998224725');

        $this->define($field, ['preset' => 'none', 'storeformat' => 'raw']);
        ob_start();
        $this->runAdhocTasks(renormalise_values::class);
        $this->assertSame('52998224725', $this->stored($field, $user));

        // Control: a format that stores another shape rewrites it.
        $this->define($field, ['preset' => 'cpf', 'storeformat' => 'masked']);
        $this->runAdhocTasks(renormalise_values::class);
        ob_end_clean();
        $this->assertSame('529.982.247-25', $this->stored($field, $user));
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
