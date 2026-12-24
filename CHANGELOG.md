# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## Unreleased

### Fixed

- **A field that is both locked and on the signup page is checked at signup.** Nothing freezes it there, yet it was
  skipped as if it were frozen: an invalid value was dropped without an error and a value already in use was accepted
  into a unique field. The upload users tool, run by somebody without `moodle/user:update`, now reports a value in use
  too. Profile forms still leave a frozen field alone.
- **The task that rewrites stored values after a settings change keeps what a user saved meanwhile**, instead of
  putting back the value it had read.
- **Settings changed again while that task runs reach the stored values**: every change queues its own task, after the
  settings are saved, and one task at a time works on a field. A change of the character limit queues it too.
- **That task no longer takes a literal of an earlier mask for part of a value.** After `099999999` became
  `0999999999`, the stored `011112222` could be rewritten as `0011112222`; after `0(99) 9999-9999` became `(99) 99999-9999`, the next
  change of any setting could turn `0(62) 4502-2464` into `(06) 24502-2464`. A value is now rewritten when
  only its punctuation changes, or when the earlier settings that would store it exactly as it is all lead to the same new
  value. Letters and digits of the mask are put in or taken out, never replaced: `2026/0123` stays as it is when `2026/9999`
  becomes `2027/9999`. The earlier settings are remembered, in `param4` of the
  field, while such a value is left, so correcting a wrong setting still rewrites what the wrong one left. A value that the
  current mask shows unchanged, with all its letters and digits for typed characters, belongs to the current settings
  (`2026/0123` after `2026/9999` became `9999/9999`). Text typed while the format was "None" is read as if it were
  typed under the new mask.
- **Saving a profile does not rewrite a value nobody touched**, which the current mask could read as another one when it
  was stored under an earlier mask.
- **A value of only spaces no longer fails a unique field on MySQL or MariaDB**, where it compares equal to the empty
  value of other users.
- With `customfield_pattern` 2026100501, a value that begins with the same digits as the mask's own literals
  (`+55 (99) 99999-9999` and area code 51 or 55) is shown and saved again correctly.

### Changed

- One branch per Moodle version: `MOODLE_501_STABLE`, `MOODLE_502_STABLE` and `MOODLE_503_STABLE`
  (`main`). This branch supports Moodle 5.3 only and numbers its versions from 2026100500; a site that
  installed a development build (2026110301) must set the plugin's version row below 2026100500 before
  upgrading.
- Release zips and GitHub downloads now carry `lang/pt_br`, with every other language in the
  repository: many sites install straight from GitHub. The package for the Moodle plugins
  directory stays English-only and is built apart.

### Added

- The "Pattern" user profile field type: a text input with the mask and validation of
  `customfield_pattern` (CPF, CNPJ, CEP, Brazilian phone, custom masks, an optional regular
  expression), storing values formatted or raw and showing them formatted. Uniqueness compares
  stored values; the upload users tool reports rejected values; paths that skip validation
  never store a rejected value.
- Privacy provider for the field's values in `user_info_data`, one subcontext per field (a
  shared subcontext kept only the last field of a user with several).
- Changing a field's pattern settings queues an adhoc task that rewrites the stored values in the
  new shape, so uniqueness, report filters and the bulk download keep seeing one shape.
- A field locked for the user is not validated when they save their profile, so a value stored
  under earlier settings cannot block the save.
- A value refused on a path without validation (user web services, authentication sync) is
  reported through `debugging()` at developer level, unless it is the stored value: a locked
  field's frozen form submits the stored value, which may predate the current settings, and saving
  that profile no longer leaves a developer trace.
- Requires `customfield_pattern` 2026100500, its 5.3 branch, whose `api::element_type()` names the input
  element.
