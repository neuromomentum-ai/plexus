# Changelog

All notable changes to this package are written here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package follows [Semantic Versioning](https://semver.org/).

Versions before 0.3.0 were not tagged. Where a line of 0.3.0 says what changed, or what a row stored before holds, it compares with those untagged versions: an application that starts at 0.3.0 has nothing to change.

## [Unreleased]

- Documentation: the README says whom Plexus is for, what it does, what it does not do yet and who does not need it; a new page, [Why Plexus](docs/why-plexus.md), says why it was built and how it sits beside tools you may already have; Getting started, The ideas and A worked example say the same in plainer words. The README no longer says the fences stand in front of every run: an evaluation's plays do not ask them.
- `examples/decide.json` ships with the package: a flow that calls a model, with its example questions (cases). The README's quick start gains a step 4 that imports it and shows `plexus:activate` refusing it until an evaluation has passed, which needs no key and calls no model.

## [0.3.2] - 2026-12-11

After updating, run `php artisan plexus:install` to copy the dashboard's new files. There is no migration.

### Changed

- `plexus:prune` closes a run that has run exactly as long as the abandoned limit in that sweep, not the next one. The dashboard already showed such a run as abandoned.
- A refused run always has `triggered_by` and `input`, and a `thread_id` (null when no thread was involved). Before, some refusals lacked them. `input` is null if it cannot be stored as JSON. Whether a refused run is saved is unchanged.
- If your code logs or queues the refused run it gets back, the input it was asked with is now in it. Plexus itself sends it nowhere.

### Dashboard

- The page behind any open dialog no longer scrolls (before, only behind the New flow dialog and the wide text editor). Where the scrollbar takes room, as on most Windows and Linux desktops, the page moves sideways by its width while a dialog is open.
- The "Add a model" dialog's backdrop is as dark as the others'.

### Inside the package

- Statuses, failure codes and other names are written once, and every `plexus.*` setting is read in one place, at the moment it is needed. Nothing to change in your application.

## [0.3.1] - 2026-12-11

After updating, run `php artisan plexus:install` (it copies the dashboard's new files and leaves an edited `config/plexus.php` as it is) and `php artisan migrate` (one new index, no row changes).

### Added

- `Plexus::importWith($file, $carry = true, $author = null)`: every import now goes through it, from the dashboard, `plexus:import`, `Plexus::import()` and `Plexus::importReport()`. It answers what `importReport()` does, plus whether the call made the flow. If your application extends the `Plexus` class, override `importWith()` to catch every import: an override of only `import()` or `importReport()` does not catch the dashboard's.
- `NeuroMomentum\Plexus\Exceptions\NotReplayable`, a `RuntimeException` thrown when the evaluator refuses a replay: the evaluation did not end in an error, or the flow's cases changed since it played.
- A migration, `2026_12_10_000001_add_flow_trigger_status_index_to_plexus_runs`: one index on `plexus_runs` (`flow_id`, `triggered_by`, `status`), so the dashboard counts runs without reading them. It changes no column and no row. On a large table, run it at a quiet hour.

### Fixed

- `plexus:prune` no longer deletes the later failure of an overruled pass after the flow's cases are replaced or removed. Before, if the old cases came back, the pass counted again and could mark the version passed.
- `Overruling::overrule()` refuses a result that may not be overruled (`OverruleRefused`) with that reason, even when the note is empty or too long.
- A host check that throws while the cases are read for an evaluation, a replay or a replay's estimate is answered with the check's own sentence, not the exception's message, and reported: 409 for a start or a replay, 200 for the estimate, and 503 when it throws as the evaluation is handed to the queue, which closes it as an error. Before, a start answered 500 and a replay could say the exception's message. `plexus:eval --replay` lets the exception out, as a new evaluation does.
- A replay's other errors (a host node type that throws, a database error) are no longer shown as a refusal: they come out as errors, a 500 in the dialog.
- `plexus:eval` says why an evaluation it reports as `running` is still running: `It was reopened elsewhere while this command played: this command played no more of it.`
- Creating or editing a skill with a body that is not a JSON object answers 422 `The body must be a JSON object.`, where it said `The skill has problems.`. Its `problems` are unchanged.
- Deleting a skill (`DELETE api/skills/{name}`) with a body that cannot be read as JSON answers 422 `The body could not be read as JSON: nothing was deleted.` and deletes nothing. Before, it deleted the row without checking for a stale page.

### Dashboard

- "Overrule this play" checks again what it would change before it sends. If that changed, it sends nothing, keeps the note and says "This would now change something else. Nothing is recorded: read it above and press again." It also sends nothing when the play may no longer be overruled or another has overruled it meanwhile. A refused overrule is shown under the button that was pressed, and a refused withdrawal says "You may not withdraw an overrule.".
- An overrule or a withdrawal whose answer comes late is no longer lost: the page reads the evaluation again and says what came of it ("answering-1, play 3: Overruled.").
- Stopping an evaluation gives up after 30 seconds without an answer: "No answer came: the evaluation may have been stopped. This page reads it again.", and the page reads the evaluation again.
- An abandoned evaluation is shown as abandoned ("Evaluation 12 is abandoned", "No result has been stored for some time."), not as being played.
- An evaluation that ended in an error or is abandoned, with every play stored, offers "Settle the evaluation" to those who may evaluate and says "Every play is stored: nothing is played and nothing is spent.": it settles the evaluation by its gate, playing nothing and adding no cost. Before, the page offered nothing or "Replay what is missing".
- The evaluation's page tells a screen reader how the evaluation ended: "Evaluation 13 ended: it passed.", "Evaluation 13 ended: it did not pass.", "Evaluation 13 ended in an error." or "Evaluation 13 is abandoned: no result has been stored for some time."
- An import whose answer cannot be read says "The answer could not be read: the flow may have been imported. Look at the flows before you import it again."
- The list of flows (`GET api/flows`) and a flow's page (`GET api/flows/{slug}`) count their runs in one query, where each flow cost two. The numbers are the same.

### Documentation and tests

- The skills guide says to give an agent with skills one step more than the least that can work: a real model once spent a turn on a load that loaded nothing.
- Six journeys through the package (a queued run, a scheduled run, a hook call, "Run now", a skill kept over two turns and a skill given at once) run in the suite with Gemini faked, and on the real Gemini on request.

## [0.3.0] - 2026-12-09

- Flows are graphs of nodes, stored as versioned, hashed data, imported from a file or made in the dashboard, and exported again.
- Runs happen in the calling process or on the application's queue, and every step is recorded with the input its node was given.
- Fences stand in front of a run: rate limits, a day and a month budget, and a breaker that rests a flow while its provider keeps failing.
- Evaluation plays a flow's cases against a version, judges the result by a gate, and compares it with the live version.
- A version that calls a model goes live only after an evaluation of that exact version has passed.
- Component versions are taken by use, so a change to a host component changes only the flows that use it.
- The `classify` node lets a model decide what a message is, in a step of its own.
- Queued runs carry a key that makes one request one run, an expiry, and an event when the run ends.
- Schedules start a flow by the clock, with a time zone and a key that makes one minute one run.
- Webhooks start a flow from another service with a token made for it.
- Housekeeping prunes old rows and mails a weekly digest of what the model said.
- Skills are bodies of instructions that an agent's model loads when a task calls for one, read from a library of `SKILL.md` directories and database rows.
- Knowledge is documents an agent is given whole with its instructions, from a flow file, a source of the host's code or the library.
- The `read_feed` tool reads the RSS and Atom feeds a host names.
- The dashboard shows flows, versions, runs, evaluations, skills and knowledge, and edits flows, schedules, tokens, skills, knowledge, fences and settings.
- The suite runs on SQLite, MariaDB 11.4, MySQL 8.4 and PostgreSQL 18.
- A flow's settings, and the history of their changes, keep a whole number written `1.0` and store an empty `budget`, `breaker`, `refused`, entry of `limits` or `schedules`, and entry's `input` as `{}`; a number given over a stored one of the same value in the other type is a change. A stored row changes only at its next save that changes its settings, with no migration, so a host that reads the raw `settings` column or a settings change may see `{}` and `1.0` where it saw `[]` and `1`. A whole float given through the model for a setting that must be an integer is refused as the console and an import refuse it, where it was stored as an integer; and reading a flow's settings gives a float where a float was given.
- A flow's cases, an evaluation's gate, comparison and results, the catalog's prices and the options, with the history of the cases' and of the options' changes, keep a whole number written `1.0`; a group's threshold is always stored as a float, and an empty `judge.options`, an empty output in an example's `earlier` list and an empty `groups` of a gate are stored as `{}`. A stored row changes only at its next save that changes it, and no evaluation row is rewritten to keep a fraction, with no migration, so a host that reads the raw `cases`, `gate`, `compared`, `output`, `judge`, `value` or `prices` columns, or the `before` or `after` of a case change or of an option change, may see `1.0` and `{}` where it saw `1` and `[]`; the history of the cases' changes shows a threshold of exactly 1 of a set saved now as `1.0`, and the array `Plexus::export()` returns holds a `stdClass` under `cases` where `judge.options` or an `earlier` entry is empty, as it does for settings, node configs and knowledge. No hash moves, and a rewrite of a flow's cases that changes only a number's type records no change of them. A turn's `2.0` reaches a run as a float, so it does not meet a condition whose `equals` is `2`. A whole float is read as that number for `retention_days`, `abandoned_minutes` and `max_prompt_bytes`, so a config value of `90.0` for `retention_days` now prunes at 90, where it was no setting, and a prompt cap given as a string of digits with spaces around it is now a cap.
- A version stores a node's empty settings, an empty knowledge, an empty layout, an empty host (its components) and the empty `groups` of its mark's gate as `{}`; a position and the mark's copy of a gate keep `1.0`, while a number in a graph, in the knowledge or in a skill is stored as before, since a version's hash does not see a number's type. No stored version is rewritten, no hash moves and there is no migration, so a host that reads a version's raw columns may see `{}` where it saw `[]`, and `1.0` where it saw `1` in a `layout` or `evaluation` column written since.
- A run's and a step's `input` and `output`, a message's `tool_calls`, a thread's `meta` and an entry's `data` keep a whole number written `1.0` and store an empty `input` of a run, an empty `output` of a run or of a step, an empty `meta`, an empty `data` that a host writes into an entry, a tool call's empty `arguments` and a tool step's empty `arguments` as `{}` (a step that was given nothing stores no input), and an evaluation result's copy of a run's output stores a tool call's empty `arguments` as `{}` as the run's own output does; a skill's `tools` stays a list. A row stored before is not rewritten by the package, and there is no migration, so a host that reads these raw columns may see `{}` where it saw `[]` and `1.0` where it saw `1` in rows written since, and a table holds both forms. A host's code that reads `$run->output`, `$run->input`, a step, `$message->tool_calls`, `$thread->meta` or `$entry->data` by type gets a float where a whole float was given and it read an integer back; an integer stays an integer. A queued run plays its input as it was stored, which is now as it was given (a run queued before this release keeps what it was stored with), so a whole float in it (`10.0`) no longer matches a condition's whole number (`equals: 10`, `in`), as a direct run never did. The dashboard's JSON of a run and the request the package's own history builds for the next turn do not change; a host's own history builder that reads a run's `input` and `output` reads them as every reader now does (a whole float as a float, everything else as before).
- The run's page and the evaluation's page say, at the top, when reading again failed and when what they show was read; the run's clock for a step stops counting while that line stands. This holds for a read that fails fast and for a host that stops answering (see the line on a quiet read below).
- Activate (on the Versions page and on the canvas) and Run now (on the Versions page) open nothing, and say so, when the page could not be read again, instead of opening on what it read before.
- The evaluation's page waits for a read to come back before it reads again, so a slow read is no longer dropped by the next one; an answer that comes within 10 seconds is shown, and after that the page says reading failed and the next read brings the figures.
- A quiet read of the dashboard (the page reading itself again, not a page's first read) that gets no answer within 10 seconds counts as failed, so the run's and the evaluation's pages say when reading again failed for a host that stops answering as well, and Activate and Run now say after 10 seconds that the page could not be read, where they waited without end. A page's reading of what it shows that a newer reading replaced, or whose page was left, is aborted; the few single reads a page makes when a button is pressed (such as the estimate before an evaluation is played) are not.
- The library's pages read which versions hold a skill or a knowledge base from a new table, `plexus_version_copies`, which its migration fills from the versions there and `php artisan plexus:copies` writes again; what a source gives is kept for `source_cache_seconds` (60), and the versions list costs the same number of queries whatever its length, and one more only for a version whose pass stands on overrules.
- A check that throws while a write reads the stored cases of a flow, or while an imported file's own cases are read, no longer fails the write whole: the stored set reads as one that no longer validates here, and the console's overrule and import and the evaluate dialog say the check's sentence; a file with such cases is refused as a file with a problem; `plexus:eval` at a new evaluation's start, an evaluation's play, `plexus:cases <flow> <file>` and `Plexus::cases()` still let the exception out.

[Unreleased]: https://github.com/neuromomentum-ai/plexus/compare/v0.3.2...HEAD
[0.3.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.2
[0.3.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.1
[0.3.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.0
