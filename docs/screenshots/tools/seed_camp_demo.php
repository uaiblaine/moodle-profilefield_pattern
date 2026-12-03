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

/**
 * Seed the demo data behind the CAMP listing screenshots (development sites only, CLI).
 *
 * Builds a profile field category "Staff records" with three Pattern profile fields (an
 * employee number, a phone extension and a Brazilian postal code) and four users holding valid
 * values. Every record is found again by a prefix: the category by its name, the fields by a
 * short name starting with "pfpdemo", the users by a username starting with "pfpdemo.".
 *
 * Idempotent and additive: a second run creates nothing and no record it did not create is
 * changed. It only sets the email of its own "pfpdemo." users to a name-based address.
 *
 * Usage, piped into the stack's webserver container:
 *   docker exec -i -u www-data m503-webserver-1 php < seed_camp_demo.php
 *
 * @package    profilefield_pattern
 * @copyright  2026 Anderson Blaine
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require('/var/www/html/config.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->dirroot . '/user/profile/lib.php');

use profilefield_pattern\local\config;

\core\session\manager::set_user(get_admin());
$gen = new testing_data_generator();

$category = $DB->get_record('user_info_category', ['name' => 'Staff records']);
if (!$category) {
    $category = (object) [
        'name' => 'Staff records',
        'sortorder' => (int) $DB->get_field_sql('SELECT MAX(sortorder) FROM {user_info_category}') + 1,
    ];
    $category->id = $DB->insert_record('user_info_category', $category);
    echo "created category: Staff records\n";
} else {
    echo "found category: Staff records\n";
}

$fielddefs = [
    'pfpdemoemployee' => [
        'name' => 'Employee number',
        'description' => '<p>The number printed on the staff badge, such as EMP-004217.</p>',
        'settings' => ['preset' => 'custom', 'mask' => 'EMP-999999', 'storeformat' => 'masked'],
    ],
    'pfpdemoextension' => [
        'name' => 'Phone extension',
        'description' => '<p>Four digits, dialled from any internal phone.</p>',
        'settings' => ['preset' => 'custom', 'mask' => 'x9999', 'storeformat' => 'raw'],
    ],
    'pfpdemopostcode' => [
        'name' => 'Office postal code (CEP)',
        'description' => '<p>The CEP of the campus where the person works.</p>',
        'settings' => ['preset' => 'cep', 'storeformat' => 'masked'],
    ],
];
$fields = [];
foreach ($fielddefs as $shortname => $def) {
    $field = $DB->get_record('user_info_field', ['shortname' => $shortname]);
    if (!$field) {
        $field = $gen->create_custom_profile_field([
            'datatype' => 'pattern',
            'shortname' => $shortname,
            'name' => $def['name'],
            'description' => $def['description'],
            'descriptionformat' => FORMAT_HTML,
            'categoryid' => $category->id,
            'param1' => 20,
            'param2' => 2048,
            'param3' => config::encode($def['settings']),
        ]);
        echo "created field: {$shortname}\n";
    } else {
        echo "found field: {$shortname}\n";
    }
    $fields[$shortname] = $field;
}

$people = [
    ['pfpdemo.maya', 'Maya', 'Chen', 'EMP-004217', '4102', '01310-100'],
    ['pfpdemo.daniel', 'Daniel', 'Okafor', 'EMP-003891', '4118', '20040-020'],
    ['pfpdemo.sofia', 'Sofia', 'Marin', 'EMP-005630', '4125', '30130-010'],
    ['pfpdemo.liam', 'Liam', 'Hartmann', 'EMP-002764', '4133', '80010-000'],
];
foreach ($people as [$username, $first, $last, $employee, $extension, $postcode]) {
    $email = strtolower($first . '.' . $last) . '@example.com';
    $user = $DB->get_record('user', ['username' => $username, 'mnethostid' => $CFG->mnet_localhost_id]);
    if (!$user) {
        $user = $gen->create_user([
            'username' => $username,
            'firstname' => $first,
            'lastname' => $last,
            'email' => $email,
            'city' => 'Sao Paulo',
            'country' => 'BR',
        ]);
        profile_save_data((object) [
            'id' => $user->id,
            'profile_field_pfpdemoemployee' => $employee,
            'profile_field_pfpdemoextension' => $extension,
            'profile_field_pfpdemopostcode' => $postcode,
        ]);
        echo "created user: {$username}\n";
    } else {
        if ($user->email !== $email) {
            // Only the four users this script created, found by the "pfpdemo." prefix.
            $DB->set_field('user', 'email', $email, ['id' => $user->id]);
            echo "updated email of user: {$username}\n";
        } else {
            echo "found user: {$username}\n";
        }
    }
}
