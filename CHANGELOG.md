# Changelog

All notable changes to this package are written here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package follows [Semantic Versioning](https://semver.org/).

Versions before 0.3.0 were not tagged. Where a line of 0.3.0 says what changed, or what a row stored before holds, it compares with those untagged versions: an application that starts at 0.3.0 has nothing to change.

## [Unreleased]

## [0.3.3] - 2026-12-12

This release adds an example flow and rewrites the documentation. The package runs as before, and there is nothing to run after updating.

### Added

- `examples/decide.json`, an example flow that calls a model, together with its test questions (cases). Step 4 of the README's quick start imports it and shows that `plexus:activate` refuses it until an evaluation has passed. You can try this without an API key, because no model is called.

### Documentation

- The README now says who Plexus is for, what it does, what it does not do yet and who does not need it. It no longer claims that the fences stand in front of every run: an evaluation's plays do not ask them.
- A new page, [Why Plexus](docs/why-plexus.md), explains why it was built and how it fits next to tools you may already have.
- Getting started, The ideas and A worked example use plainer words.

## [0.3.2] - 2026-12-11

After updating, run `php artisan plexus:install` to copy the dashboard's new files. There is no migration.

### Changed

- `plexus:prune` now closes a run that has been running for exactly the abandoned limit. It used to leave that run for the next sweep, although the dashboard already showed it as abandoned.
- A refused run always has `triggered_by` and `input`; some refusals used to lack one or both. It always has a `thread_id` too, which is null when no thread was involved. `input` is null if it cannot be stored as JSON. Whether a refused run is saved has not changed.
- The refused run your code gets back now contains the input it was asked with. If you log or queue that run, the input goes with it. Plexus does not send it anywhere.

### Dashboard

- The page behind an open dialog no longer scrolls. Previously only the New flow dialog and the wide text editor held it still. This has a side effect on most Windows and Linux desktops, where the scrollbar takes up space: a page long enough to scroll now shifts sideways by the scrollbar's width while any dialog is open.
- The "Add a model" dialog now has the same dark backdrop as the others.

### Inside the package

- Statuses, failure codes and similar names are now defined once, and every `plexus.*` setting is read in one place, when it is needed. You do not have to change anything in your application.

## [0.3.1] - 2026-12-11

After updating, run `php artisan plexus:install` and `php artisan migrate`. The first copies the dashboard's new files and leaves an edited `config/plexus.php` as it is. The second adds one index and changes no row.

### Added

- `Plexus::importWith($file, $carry = true, $author = null)`. Every import now goes through it: the dashboard's, `plexus:import`, `Plexus::import()` and `Plexus::importReport()`. It returns what `importReport()` returns, plus whether the call created the flow. If your application extends the `Plexus` class, override `importWith()` to catch every import. Overriding only `import()` or `importReport()` does not catch the dashboard's.
- `NeuroMomentum\Plexus\Exceptions\NotReplayable`, a `RuntimeException`. The evaluator throws it when it refuses a replay because the evaluation did not end in an error or the flow's cases have changed since it played.
- A migration, `2026_12_10_000001_add_flow_trigger_status_index_to_plexus_runs`. It adds one index to `plexus_runs` (`flow_id`, `triggered_by`, `status`), so the dashboard can count runs without reading their rows. It changes no column and no row. On a large table, run it at a quiet hour.

### Fixed

- `plexus:prune` no longer deletes the later failure of an overruled pass after the flow's cases are replaced or removed. Previously, if the old cases came back, the pass counted again and could mark the version as passed.
- When a result may not be overruled, `Overruling::overrule()` now gives that reason (`OverruleRefused`), even if the note is also empty or too long.
- When one of your checks throws while the cases are read, the evaluate dialog now gives the check's own sentence in place of the exception's message, and the exception is reported. A start or a replay returns 409 and a replay's estimate returns 200. If the check throws while the evaluation is handed to the queue, the answer is 503, also with the check's sentence, and the evaluation is closed as an error. Previously a start returned 500 and a replay could show the exception's message. `plexus:eval --replay` lets the exception out, as a new evaluation does.
- A replay no longer presents other errors, such as a host node type that throws or a database error, as a refusal. They come out as errors, a 500 in the dialog.
- `plexus:eval` now says why an evaluation it reports as `running` is still running: `It was reopened elsewhere while this command played: this command played no more of it.`
- Creating or editing a skill with a body that is not a JSON object now returns 422 with the message `The body must be a JSON object.`; it used to say `The skill has problems.`. The `problems` are the same as before.
- Deleting a skill (`DELETE api/skills/{name}`) with a body that cannot be read as JSON now returns 422 with `The body could not be read as JSON: nothing was deleted.` Previously the skill was deleted without the check for a stale page.

### Dashboard

- "Overrule this play" checks once more what the overrule would change before it sends it. If that has changed, it sends nothing, keeps your note in the form and says "This would now change something else. Nothing is recorded: read it above and press again." The form shows the new effect, and a second press sends. It also sends nothing when the play may no longer be overruled, when the effect cannot be read, or when someone else has overruled the play meanwhile. A refusal now appears under the button you pressed, and a refused withdrawal says "You may not withdraw an overrule."
- If you move to another play before the answer to an overrule or a withdrawal arrives, the page now reads the evaluation again and tells you what came of it, for example "answering-1, play 3: Overruled."
- Stopping an evaluation no longer waits for ever when the server does not answer. After 30 seconds the dialog says "No answer came: the evaluation may have been stopped. This page reads it again.", and the page reads the evaluation again.
- An abandoned evaluation now says that it is abandoned ("Evaluation 12 is abandoned", "No result has been stored for some time."). It used to be shown as still playing.
- An evaluation that ended in an error or was abandoned with every play already stored now offers "Settle the evaluation" to anyone who may evaluate, and says "Every play is stored: nothing is played and nothing is spent." Settling decides the evaluation by its gate and costs nothing. Previously the page offered nothing or "Replay what is missing".
- Screen readers now hear how the evaluation on the page ended: "Evaluation 13 ended: it passed.", "Evaluation 13 ended: it did not pass.", "Evaluation 13 ended in an error." or "Evaluation 13 is abandoned: no result has been stored for some time."
- If an import succeeds but its answer cannot be read, or is not the report of an imported flow (a proxy's `{}`, for example), the page now says "The answer could not be read: the flow may have been imported. Look at the flows before you import it again." It then reads its list of flows again. It used to say that the file could not be sent, or to show the flow as imported.
- The list of flows (`GET api/flows`) and a flow's page (`GET api/flows/{slug}`) now count runs in one query; each flow used to cost two. The numbers are the same.

### Documentation and tests

- The skills guide now advises giving an agent with skills one step more than the least that can work, because a real model once spent a turn on a load that loaded nothing.
- The test suite now plays six journeys through the package with Gemini faked: a queued run, a scheduled run, a webhook run, "Run now", a skill kept over two turns and a skill given at once. They can also be played on the real Gemini.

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

[Unreleased]: https://github.com/neuromomentum-ai/plexus/compare/v0.3.3...HEAD
[0.3.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.3
[0.3.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.2
[0.3.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.1
[0.3.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.0
