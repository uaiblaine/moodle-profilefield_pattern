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
- [customfield_pattern](https://github.com/uaiblaine/moodle-customfield_pattern) 2026100500 or later,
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
| Upload users (`tool_uploaduser`) | yes: a value the pattern rejects marks the row invalid in the preview and is not saved |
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
  message, storage format). `param4` holds, while values are left in an earlier shape, the format, mask and storage
  format they may have been stored under; `param5` is unused.
- `user_info_data`: one value per user and field, in `data`, as stored by "Store as". Core
  removes a user's values when the user is deleted, and every value of a field when the field is
  deleted.

The privacy provider declares `user_info_data`. A data request exports each value of a pattern
field, under the field's short name, with the field's name and description, as it is shown (mask
restored); a deletion request deletes the user's values of every pattern field.

Changing a field's format, mask, regular expression, storage format or character limit queues an adhoc
task that rewrites the field's stored values in the new shape on the next cron run.

A value carries no mark of the settings it was stored under, so the task remembers the earlier settings that some value
may still be in the shape of. It rewrites a value in two cases:

- only the punctuation between its groups of letters and digits changes (`2026/0123` becomes `2026-0123`);
- it is exactly what some of those settings store, as "Store as" said, all of them lead to the same new value, upper or lower
  case aside (`abc-1234`, stored under `AAA-9999`, becomes `ABC-1234` under `***-9999`), and people still see the same value.

So a value that a wrong setting rejects is rewritten once the setting is corrected. Any other value is left as it is: one the
new settings reject, one a user saves while the task runs, one no remembered settings store, and one they do not agree on
(`06245022464`, stored under `09999999999`, is not taken for a number typed under `(99) 99999-9999`).

**Letters and digits of the mask itself are put in or taken out of the stored values, never replaced.** After `2026/9999`
became `2027/9999`, `2026/0123` stays as it is, and so does `+55 (11) 99123-4567` after the country code of the mask changed. The
new mask rejects such a value: it is still shown, but the next save of its form asks for another. To keep the earlier values
valid, add the new mask as an alternative (`2027/9999|2026/9999`) instead of replacing the old one. With "Store as" set to "Typed
characters only" the letters and digits of the mask are not stored, so every value is shown with the new ones at once: create
another field instead of changing the year or the prefix of such a mask.

Earlier settings are forgotten once their values belong to the current ones. A value does when both read the same
characters in it, and also when the current mask shows it unchanged and takes all its letters and digits for typed
characters. So widening a mask redefines its values: once cron has run after `2026/9999` became `9999/9999`,
`2026/0123` holds the characters `20260123`, and the next change of the punctuation or of "Store as" rewrites it like any other.

Every value the new settings accept is left as it is when the format is changed to
"None": a field that stored typed characters only then shows them without punctuation. When the format was "None" before,
a value no earlier mask stored is read as if it were typed under the new mask now: `529 982 247 25` and `529982247-25` both become
`529.982.247-25` under CPF. Saving a profile with a value nobody touched does not rewrite it either.

Settings changed under a version older than 2026100501 are not remembered: "Troubleshooting" says how to repair the
values they left.


Troubleshooting
---------------

- **"Pattern" is missing from the profile field menu**: `customfield_pattern` is not installed
  or is older than 2026100500 (its 5.3 branch).
- **The mask does not format while typing**: the JavaScript comes from `customfield_pattern`;
  rebuild or reinstall it. The server still normalises and validates the value on save.
- **A value stored under an earlier mask shows unformatted, or is refused when the user saves the
  profile again**: after a change of settings the adhoc task rewrites the stored values that the new ones accept (run
  cron, or `admin/cli/adhoc_task.php --execute`). When a setting was wrong, correct it and run cron again. Any other is
  shown as stored, and one they reject must be corrected on the next save of that profile, unless the field is locked.
- **Values keep an earlier shape after a mask changed twice before cron ran**: the masks may read different characters
  in them. Go back to the mask that shows them right, run cron, change the mask again and run cron.
- **Values keep an earlier shape after letters or digits of the mask became characters to type and "Store as" changed in the
  same save** (`2026/9999` to `9999/9999`, stored as typed characters only from then on): the earlier mask does not read enough
  characters in them, and a unique field accepts them again in the new shape. Change "Store as" back, run cron, change it again
  and run cron. Better, save the two changes one at a time, with a cron run in between.
- **Two users hold the same unique value in different shapes**: the settings were changed under a version that did not
  remember them. Change "Store as", save, change it back and save, then run cron. Typing the value again is not enough:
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
