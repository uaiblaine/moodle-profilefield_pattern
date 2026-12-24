moodle-profilefield_pattern
===========================

[![Moodle Plugin CI](https://github.com/uaiblaine/moodle-profilefield_pattern/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/uaiblaine/moodle-profilefield_pattern/actions/workflows/ci.yml?query=branch%3Amain)

A user profile field with an input mask and validation: CPF, CNPJ, CEP, Brazilian phone
numbers, or a mask and regular expression of your own.

The field behaves like core's "Text input" profile field, adds a mask that formats the value
while the user types, and validates the value on the server before it is stored. The rules are
those of the [Pattern custom field](https://github.com/uaiblaine/moodle-customfield_pattern)
(`customfield_pattern`), which this plugin requires: a profile field and a course custom field
with the same settings accept, store and show the same values. It owns no tables: values live in
core's `user_info_data`.


Requirements
------------

- Moodle 5.3 (branch `MOODLE_503_STABLE`, which `main` follows; releases `v5.3-rN`). Other Moodle versions have
  their own branches: `MOODLE_501_STABLE` (5.1), `MOODLE_502_STABLE` (5.2) and `MOODLE_503_STABLE` (5.3).
- [customfield_pattern](https://github.com/uaiblaine/moodle-customfield_pattern) 2026100501 or later,
  from its branch for the same Moodle version (`MOODLE_503_STABLE`), installed at `/customfield/field/pattern`.


Installation
------------

Install `customfield_pattern` first, then this plugin to folder `/user/profile/field/pattern`.

See http://docs.moodle.org/en/Installing_plugins for details on installing Moodle plugins.

Nothing needs configuring after installation: the type "Pattern" appears in the "Create a new
profile field" menu of Site administration > Users > User profile fields.


Usage
-----

### Settings of a field

Besides the settings every profile field has (short name, name, required, locked, unique,
signup, visibility):

- **Default value**: obeys the same rules as typed input, and is stored normalised.
- **Display size** and **Character limit**: as in "Text input". With a mask, the character limit
  must hold the longest value the mask stores.
- **Format**, **Custom mask**, **Regular expression**, **Regular expression error message** and
  **Store as**: as in the Pattern custom field; see its README for the presets, the mask syntax
  and how the regular expression is bounded.

### What users see

On their profile, on the signup form and on "Add a new user" / "Edit profile", the field is a
text input that formats the value as it is typed. On save the value is checked (mask, CPF/CNPJ
check digits, character limit, regular expression) and stored formatted or as the typed
characters only, per "Store as". It is shown formatted on the profile page, in report builder's
user profile field columns, in the `displayvalue` of the user web services and in a data export.
Places that read the stored value show it as stored, which with "Typed characters only" means
without the mask: the bulk user download, identity fields (participants, grader report), report
builder's filters and sorting, and `$USER->profile`.

A field locked for a user ("Is this field locked?") is not checked when that user saves the
profile: they cannot change it, and a value stored under earlier settings must not block the save.
The signup form does not freeze it, so there it is checked like any other field.

"Should the data be unique?" compares values as they are stored, so `529.982.247-25` and
`52998224725` are the same CPF.

### Where values are and are not checked

| Path | Checked |
|---|---|
| Profile forms, "Add a new user", signup (including `core_auth_signup_user`) | yes, with the error under the field |
| Upload users (`tool_uploaduser`) | yes: a value the pattern rejects marks the row invalid in the preview and is not saved. An upload reads every value as newly typed: leave out of the file a value shown in an earlier shape, or it is stored as the present mask reads it |
| User web services (`core_user_create_users`, `core_user_update_users`) and authentication plugins that map external attributes (`auth_db`, `auth_ldap`, `auth_oauth2`) | not reported: core calls no validation there, so the field refuses to store a value the pattern rejects and keeps the one it had; with developer debugging on, the refusal is reported through `debugging()`. Uniqueness is not checked on these paths, as for every core field type |
| `profile_save_custom_fields()` (authentication plugins' field mapping on `update_user_record()`) and direct writes to `user_info_data` | no: they bypass the field type entirely |


Capabilities
------------

The plugin defines no capabilities. Who may create and edit profile fields, and who may edit a
user's profile, is decided by core (`moodle/site:config`, `moodle/user:update`,
`moodle/user:editownprofile`).


Settings
--------

The plugin has no site settings. Each field is configured on its own definition form.


Data stored
-----------

The plugin owns no database tables. It uses two core tables:

- `user_info_field`: the field's settings, kept until an administrator deletes the field.
  `param1` holds the display size, `param2` the character limit (as for "Text input") and
  `param3` the pattern settings as a JSON object (format, mask, regular expression and its
  message, storage format); `param4` and `param5` are unused.
- `user_info_data`: one value per user and field, in `data`, as stored by "Store as". Core
  removes a user's values when the user is deleted, and every value of a field when the field is
  deleted.

The privacy provider declares `user_info_data`. A data request exports each value of a pattern
field, under the field's short name, with the field's name and description, as it is shown (mask
restored); a deletion request deletes the user's values of every pattern field.

Changing a field's format, mask, regular expression, storage format or character limit queues an adhoc
task that rewrites the field's stored values in the new shape on the next cron run.

A change of settings never changes what a value says. **A stored value is rewritten only when nothing people see in it changes but
what stands between its letters and digits** (upper and lower case aside, where the mask itself stores upper case):

- `2026/0123` becomes `2026-0123` when `2026/9999` becomes `2026-9999`, and `+55 (11) 99123-4567` becomes `11991234567` when "Store as"
  becomes "Typed characters only", which shows it as before;
- a year, a prefix or any other letter or digit of the mask itself is never put into, taken out of or replaced in a stored
  value: `2026/0123` stays as it is when `2026/9999` becomes `2027/9999`, `9999` or `9999/9999`, and `0123` when `9999` becomes
  `2026/9999`;
- a value stays as it is when the new mask reads other typed characters in it (`06245022464`, stored under `09999999999`, is not taken for
  a number of `(99) 99999-9999`), when the new settings reject it, when another value of the old mask would get the same new shape, and
  when the settings that were replaced are not the ones it was stored under;
- a value left behind with its punctuation is shown as stored, also when "Store as" is "Typed characters only", wherever the mask would
  group it in another way or add letters or digits to it: `0(62) 4502-2464` is not shown as `(06) 24502-2464`, nor stored so by a later change;
- text typed while the format was "None" gets the punctuation of the new mask when it fills it and has none of its own elsewhere:
  `529 982 247 25` and `529982247-25` both become `529.982.247-25` under CPF. When the format becomes "None", every value stays: a field that
  stored typed characters only then shows them without punctuation;
- a value saved while the task runs is kept, and so is one nobody touched when the profile is saved.

Changing the settings back brings every rewritten value back, but for letters a mask stored in upper case and for text typed under
"None", which keeps its new punctuation.

**A value that stays keeps its old shape, and a field marked unique can then accept the same number written in the new
shape.** The value is still shown, but when the new mask rejects it the next save of its form asks for another. So for a new year, or a new
prefix, add the new mask beside the old one (`2027/9999|2026/9999`) instead of replacing it: the earlier values stay valid
and in use. With "Store as" set to "Typed characters only" the letters and digits of the mask are not stored, so a value
without punctuation is shown as the mask in force reads it, with the new ones at once, and a later change to the formatted storage writes
that. This includes a value left behind that never had punctuation (`06245022464`), which nothing tells from typed characters. Create another
field instead of changing the letters and digits of such a mask.


Troubleshooting
---------------

- **"Pattern" is missing from the profile field menu**: `customfield_pattern` is not installed
  or is older than 2026100501 (from its 5.3 branch).
- **The mask does not format while typing**: the JavaScript comes from `customfield_pattern`;
  rebuild or reinstall it. The server still normalises and validates the value on save.
- **A value stored under an earlier mask shows unformatted, or is refused when the user saves the
  profile again**: after a change of settings the adhoc task rewrites the stored values whose letters and digits stay the
  same (run cron, or `admin/cli/adhoc_task.php --execute`). Any other is shown as stored, and one the new settings reject must be
  corrected on the next save of that profile, unless the field is locked.
- **Values keep an earlier shape after a change of settings**: "Data stored" says which values stay. When a setting was
  wrong, or the mask changed twice, put back the settings the values were stored under, run cron, then make the right change and run
  cron again.
- **Two users hold the same unique value in different shapes**: the settings were changed under a version older than
  2026100501. Change "Store as", save, change it back and save, then run cron. Typing the value again is not enough:
  the form shows it as it already is, and nothing is saved. Do not do this on a field whose mask changed under such a
  version, letters and digits included, before the values stored under the earlier mask are corrected: they could be
  rewritten as other values.


Translations
------------

The English strings and the Brazilian Portuguese translation (`lang/pt_br`) are
maintained in this repository and ship in its downloads and release zips. The
package in the Moodle plugins directory carries English only, as the directory
requires; sites that install from there get the translation through
[AMOS](https://lang.moodle.org/). The settings labels come from
`customfield_pattern`.


License
-------

This plugin is licensed under the [GNU GPL v3 or later](http://www.gnu.org/copyleft/gpl.html).
The full text ships in `LICENSE` and `COPYING.txt`.

Copyright: 2026 Anderson Blaine
