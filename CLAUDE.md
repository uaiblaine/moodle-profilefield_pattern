# Claude instructions for `profilefield_pattern`

This file is auto-loaded as context whenever Claude works in this plugin's
directory tree. **Fleet-wide standards live in `~/dev/CLAUDE.md`** (coding
style, CI gates, lang-string rules, the `mdl` environment, git rules) — do not
repeat them here. This file keeps only what is true for this plugin, as rules
with a one-line reason each; keep it under ~250 lines, because every session
and every subagent pays for it on every cache write. Measurements, incidents
and the long version of a gotcha go to `docs/` (export-ignored) with a pointer
from the rule.

Plugin context: a Moodle **user profile field type** plugin ("Pattern") that adds a single-line
text field with the input mask and validation of `customfield_pattern` (CPF, CNPJ numeric and
alphanumeric, CEP, Brazilian phone, custom masks, an optional anchored regex), shaped like core's
`profilefield_text`. It owns no tables: settings live in `user_info_field` (param1 size, param2
character limit, param3 the pattern settings as JSON) and values in `user_info_data.data`. Every
rule comes from `\customfield_pattern\api` (hard dependency in `version.php`); this plugin is the
adapter. **One branch per Moodle version**: `MOODLE_501_STABLE`, `MOODLE_502_STABLE` and
`MOODLE_503_STABLE` (`main` = `MOODLE_503_STABLE`), each with `$plugin->supported = [N, N]`; its
dependency has the same branches, and each branch requires, and installs in CI, the dependency's
branch of the same Moodle version.
CI is the reusable workflow of `uaiblaine/moodle-workflows` (the fork of MAH's), one job per supported
branch in `.github/workflows/ci.yml` — **update those jobs when `supported`
changes**. Development happens on `main` and the m503 stack. Checkouts, mounted at
`user/profile/field/pattern` by explicit `~/dev/moodle-dev/plugins.conf` lines:
`moodle-profilefield_pattern` (`main`, m503 and m503b), `-502` (m502 and m502b), `-501` (m501).

## Agent orchestration budget (fleet rule, repeated here on purpose)

Section 6 of `~/dev/CLAUDE.md` (`moodle-dev/CLAUDE.fleet.md`) is the authority and says why.
This short copy reaches sessions that do not load that file: cloud sessions and checkouts
outside `~/dev`. Every subagent gets the model and effort of its role from its agent
definition, and none runs on the session model.

| Role | model | effort | agent |
|---|---|---|---|
| Mechanical sweeps, greps, renames, counts, log reading | `haiku` | `medium` | `fleet-sweeper` |
| Checklists against evidence (handoff counts, spec lines against a sweep log, lang lockstep) | `haiku` | `high` | `fleet-checker` |
| Readers, measurers, graders | `sonnet` | `medium` | `fleet-reader` |
| Refuters and verifiers of a blocking finding | `sonnet` | `high` | `fleet-verifier` |
| Well-scoped implementation (established cause, settled design, written recipe) | `sonnet` | `medium` | `fleet-fixer` |
| Non-trivial implementation (open design, several files, long tasks) | `opus` | `medium`, `high` for tier 3 | `fleet-implementer` |
| Consolidators, critics, estimators, ADR and documentation drafters | `opus` | `medium` | `fleet-synthesist` |

- Launch the `Agent` tool with `subagent_type: "fleet-*"`; the definition carries the role's
  model and effort (`mdl claude-setup` installs them). Where they are not installed, pass
  `model` and `effort`. Aliases only; never `fable`; raise an implementer to `high` for a tier-3
  change (SQL, upgrade steps, privacy, web services, authentication, capabilities, file serving),
  to `xhigh` only for a long-horizon task whose prompt says why; never `xhigh`/`max` on Sonnet or
  Haiku.
- No long command inside a subagent: `mdl ci --matrix`, `mdl mutate` and Behat run from the
  main session in a background Bash command; a subagent runs the fast gate its prompt names and
  reports the command with its counts.
- Workflows only on the user's opt-in, every `agent()` with `agentType: 'fleet-*'`, under 10
  agents. Advisor off by default.
- Check once, in proportion: the tests of what you changed once, the tier's gate once on the
  final head, no benchmark or re-run of a passing test unless asked. Checks a rule requires
  (refusal tests, mutation sweep) stay, and a tier-3 change or a bug that is hard to reproduce
  gets as much checking as it needs.
- Do what was asked; list other work worth doing at the end and leave it alone. The same defect
  at a sibling is part of the fix.
- Think independently: another agent's finding or objection is a claim to check against the
  source, not an order, and only the owner authorises a commit, a push or a merge.

## Commands

```sh
mdl ci moodle-profilefield_pattern                      # full CI locally before any push
mdl phpunit m503 profilefield_pattern           # targeted tests
mdl behat m503 @profilefield_pattern            # Behat smoke tests
mdl purge m503                           # after PHP changes that affect output
```

In a Claude Code cloud session none of `mdl`, the stacks or `~/dev/CLAUDE.md` exist. The cloud
environment's setup script (`moodle-dev/cloud/setup.sh`) installs `moodle-plugin-ci` and the `mpci`
runner instead: `mpci` runs every gate on the highest branch in `ci.yml`, `mpci --branch <branch>`
another one, `mpci --reuse --only phpunit --filter <test>` iterates. It cannot run Behat, PHP 8.4 or
MariaDB, so the owner runs the gate the change's tier asks (fleet `CLAUDE.md` section 4; the
matrix, `mdl ci moodle-profilefield_pattern --matrix --behat`, for a tier-3 change) before merging: push a branch,
open the pull request, leave the merge to them. If `which mpci` prints nothing, the session was resumed on
a container that skipped the setup script: attach `moodle-dev` and run `bash cloud/setup.sh` from it.
See `moodle-dev/cloud/README.md`.

## Code layout

```
define.class.php        definition form: pattern[<setting>] elements, packed into param3 on save
field.class.php         the field: masked input, validation, normalised save, formatted display
classes/local/config.php  where the settings live in user_info_field, param3 encode/decode
classes/privacy/        user_info_data rows of pattern fields, one subcontext per field
classes/task/           renormalise_values: rewrites stored values after a settings change
```

## Versions

Each branch numbers itself in the namespace of its Moodle version (`20251006XX` for 5.1,
`20260420XX` for 5.2, `20261005XX` for 5.3), starting at its `$plugin->requires` value and counting
up on that branch alone, because moodle.org needs a different number for each Moodle-specific
release; releases are tagged `v<major>.<minor>-r<N>`. A fix lands on `main` first and is
cherry-picked; each branch keeps its own `version.php`, `ci.yml` and README requirements line, then
bumps its own counter. The rule and its consequences for upgrade steps are in the fleet file
(`~/dev/CLAUDE.md`, "XMLDB, upgrades, privacy, versioning").

## Architecture gotchas

- **No rule of its own.** Validation, normalisation, display and the input's attributes all go
  through `\customfield_pattern\api`, never `customfield_pattern\local\*` (another plugin's
  internals): a course custom field and a profile field with the same settings must agree.
- **param3 reaches the form as a hidden element.** `core_user\form\profile_field_form` loads the
  field record with `set_data()` and gives the define class no hook before it, so
  `define_after_data()` spreads the hidden `param3` over the `pattern[...]` elements and
  `define_save_preprocess()` rewrites it from them. A `hideIf`-hidden element is not submitted
  (5.3), so a setting hidden at save time is dropped from param3, never given a `required` rule.
- **Uniqueness compares stored values.** Core's `edit_validate_field()` compares the submitted
  value with `user_info_data.data`; the override hands it the normalised value.
- **Not every write is validated.** `profile_save_data()` without `profile_validation()` (user web
  services, auth plugins' attribute mapping) reaches `edit_save_data()` unchecked: the override
  refuses to write a value the pattern rejects (with a developer `debugging()`).
  `profile_save_custom_fields()` bypasses the field class entirely. The README's "Where values
  are and are not checked" table is the contract.
- **A field locked for the user is not validated** (same condition as core's hard freeze), except for
  user 0 (signup, upload users), where core never freezes it; "Add a new user" is id -1 and does: the
  form submits the stored value, which may predate the current settings. `edit_save_data()` keeps
  it without a `debugging()` because it is the stored value, not because the field is locked: the
  login sync (`update_user_record_by_id()`) writes locked fields as a user without
  `moodle/user:update`.
- **A change of pattern settings queues `task\renormalise_values`** from `define_save()`, after the
  settings are saved, one task per change (a running one has read the earlier settings) under a lock
  per field. It writes only over the value it read. `previous` alone is not enough: a value an earlier change left
  behind belongs to older settings. So the task remembers every earlier setting that a value not settled yet may have
  been stored under (JSON in `param4`, written by the task alone), adds the `previous` of its own and of the waiting
  tasks, and rewrites a value only when all of them that would store it exactly so ("Store as" included) lead to the same new
  value, the case aside (`*` changes it), or when only the punctuation between its groups changes, which needs no earlier
  settings. Among the settings the results are compared (`agreed()`), not the
  characters read: a narrowed mask (`+99` to `+55`) reads fewer and leads to the same value. `shape_of()` accepts a result
  when people see the same groups of letters and digits, or when the current mask reads the same characters back and no literal was replaced
  (`keeps_literals()`, by position: a year of the mask is part of the value people see). Do not guess in another way: accepting the other shape too, or the last settings only, was tried and
  each misread or stranded values (`06245022464` of `09999999999` fits `(99) 99999-9999`). A value the current
  settings store as it is stays, and is settled (`is_settled()`: no earlier settings are needed for it) when no listed
  setting reads it differently, or when the current mask shows it unchanged and takes none of its letters or digits for a
  literal: a widened mask redefines its values, or every later one that begins as the old literal would be stranded.
  Both conditions are needed. Known limit: a literal widened and the storage format changed in one save strand the values
  (README, "Troubleshooting"); reading what was shown as if typed now ends it, and the second condition with it, but turns the
  case `0-62` of `several_changes_provider` into `062`, which is the owner's to decide. Settings without a mask are kept while any value is unsettled; what they stored is read as if
  typed now, whatever its punctuation, but where an earlier mask stores the value exactly so, only in the exact shapes of
  the current mask, or a prefix read as a digit strands the values of that mask. New settings without a mask
  leave every value they accept. For the same reason `edit_save_data()` writes nothing when the stored value is handed
  back; `$hasstored` tells it from the default core puts in `$data`.
  customfield_pattern has the same task: a fix to one goes to the other.
- **Shared constants and static helpers live in `classes/local/config.php`**, autoloaded, so the
  define and field classes (loaded by core through `require_once`) and the tests share one copy.

## Testing notes

- Fields are created with `create_custom_profile_field(['datatype' => 'pattern', 'param3' =>
  config::encode([...])])`; the definition form is exercised through
  `core_user\form\profile_field_form::mock_ajax_submit()`.

## When in doubt

Follow the patterns in existing files. The codebase is internally
consistent — if a new file feels like it matches no existing shape,
re-examine the approach.
