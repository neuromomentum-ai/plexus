# Changelog

All notable changes to this package are written here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package follows [Semantic Versioning](https://semver.org/).

Versions before 0.3.0 were not tagged. Where a line of 0.3.0 says what changed, or what a row stored before holds, it compares with those untagged versions: an application that starts at 0.3.0 has nothing to change.

## [Unreleased]

## [0.7.2] - 2027-01-02

The tools your application registers have a page of the dashboard, where each gets its limits, and a run's page lists the tools an agent called.

After the update run `php artisan migrate`, which adds two tables and changes no stored row, `php artisan plexus:install` to copy the dashboard's new files, and `php artisan queue:restart`, since a worker of the old code calls a tool without its limits and keeps none of its calls. If you cache your routes, run `php artisan route:cache` again too: with the old cache the page Tools cannot read or save. See [Going back to 0.7.1](docs/reference/installation.md#going-back-to-071) for the way back.

### Before you update

- A listener of the SDK's events `InvokingTool`, `ToolInvoked` or `ToolFailed` is given Plexus's wrapper as the `tool` of a flow's step, where it was given your tool. Its `inner()` answers your tool. See [Extending](docs/reference/extending.md#extending).
- With `plexus.redact_steps` on, an argument that a tool step gives as a number is stored in the step's input unmasked, since only texts are masked. Every argument was a text in 0.7.1, so a phone number given by a value of the run was masked there. Where it must stay masked, keep the argument a text. See [What a run records](docs/reference/run-records.md).
- If your application binds a `Caller` of its own, the limits of tools hold for an agent's calls only when it takes each tool through `LimitedTool::around()`. See [Extending](docs/reference/extending.md#extending).
- In the answer of `GET api/registry` a tool that names no argument has `arguments` as an empty list, where it had null. Null is left for a tool that cannot be made or whose schema cannot be read. Each argument has `type` and `required` beside its name and description.
- The dashboard's head has ten sections, and under 1048 px they are in the menu that "Menu" opens. It was 1000 px before. The list of tools is no longer on the page Components. It is on the page Tools.
- A version whose tool step has a list or a group filled by hand cannot run on 0.7.1. See [Going back to 0.7.1](docs/reference/installation.md#going-back-to-071).

### Added

- The page Tools lists the tools your application registers, with what each takes. One whom `configurePlexus` allows sets there how often a run may call a tool, what a call counts as in the run's cost, and whether an evaluation calls it or gives the step a text instead. Each change is listed with the changes of the settings. See [The Tools page](docs/guides/dashboard.md#the-tools-page).
- Where a tool's limits cannot be read from the database, the tool is not called: a tool step fails with a sentence that says so, an agent is told and goes on, and an evaluation calls no tool. Such a call is kept with `refused` as `unread`. A database without the limits' table is not this case: there every tool is called with no limit, as the page Tools says. See [The Tools page](docs/guides/dashboard.md#the-tools-page).
- Each call of a tool in a run is kept in the new table `plexus_tool_calls`. The panel of an agent's step lists the tools it called, each with its arguments, its result, its time and its price, and says which call failed or was not made.
- A tool step's arguments are filled by the types the tool declares: a number, a yes or no, a choice, a list value by value and a group field by field, each fixed or a value from the run. Under the choice of a tool, and under each tool an agent may be given, stand what it does and its limits. See [Building a flow](docs/guides/building-a-flow.md).
- A new page of the documentation, [Tools](docs/guides/tools.md), takes a tool of your application from its class to a run.
- The dashboard has two new routes, `GET api/tools` and `PUT api/tools/{tool}`. A step in a run's answer has `tools`, and a tool in the answer of `GET api/registry` has its `limits` and the type of each argument.

### Fixed

- The form of a time sent nothing useful right after a save was refused because another person had changed the flow's times. "Save the time" could be pressed before the page had read the times again. The save was then made from the old list and refused once more, under a sentence that said they had been read. The button now waits for that read.
- The head did not count a run that waits for a person for up to 30 seconds when the run's page was first read with the run already waiting. The page showed the question and the head showed no wait. The count is now read at once.

## [0.7.1] - 2027-01-01

The dashboard is easier to read, and a version can be run from the editor, a draft among them.

After the update run `php artisan plexus:install` to copy the dashboard's new files, and `php artisan queue:restart`, since a worker of the old code would tell your application of a draft's run. If you cache your routes, run `php artisan route:cache` again too: with the old cache "Run version N" cannot open its window. There is no migration. See [Going back to 0.7.0](docs/reference/installation.md#going-back-to-070) for the way back.

### Before you update

- `runPlexus` now allows running any version of a flow from the editor, a draft that has passed no evaluation and a retired version among them. Such a run is real: its tools act, and a model it calls is paid for. If people who should run only the active version have this gate, narrow it before you update.
- If a node type of yours extends `Node` and has a method named `says()` or `sections()`, rename that method before you update. Where its signature does not fit the new one of `Node`, PHP stops with a fatal error as it loads the class, and where it fits, the dashboard reads what it returns as the type's words or groups.
- A run of a version that is not the active one, started from the editor, and the runs it calls raise no `RunEnded`, start no flow that listens for a flow's end and do not count toward resting a flow. One that waits still raises `RunWaiting`, so code that opens something at a wait and closes it at `RunEnded` never hears of its end. Code that must know of these runs reads `plexus_runs`.
- A run's `triggered_by` may be `draft`, for such a run from the editor. Code that chooses by this value needs a branch for it.

### Added

- The form of an agent, a classifier or a judge stands in groups. The first is open, and a closed one says in a line what it holds. The panel of every built-in type begins with a sentence that says what a step of the type does. See [Building a flow](docs/guides/building-a-flow.md).
- A node type of your own that extends `Node` can say what it does with `says()` and name groups with `sections()`. A field of its `form()` can name its group with `section`, and say with `when_empty` what holds while it is left empty. All four are optional. See [Extending](docs/reference/extending.md#extending).
- In the answer of `GET api/registry` each node type has `says` and `sections`, and a field has `section` and `when_empty` where its type gives them.
- A problem the check finds in a setting is said at its field. The group that holds the field opens, and its head counts its problems.
- Pressing a problem under the drawing opens the group of its field and puts the focus on the field. Until now it only chose the node.
- A stored value on a run's page, in a play of an evaluation and in a case can be read by its fields or as JSON, and copied with "Copy". See [The dashboard](docs/guides/dashboard.md).
- A card on the canvas says in up to three lines what its step does, such as an agent's instructions, its model and the tools it can use. See [Building a flow](docs/guides/building-a-flow.md).
- The steps of a run that is played are shown one after another on its page, also where one reading brings several. Where the browser asks for reduced motion, each reading is shown whole at once.
- While a run is played, the panel of its page stays at a step whose values you use. "Follow the run" goes back to the newest step.
- "Run version N" in the editor runs the version that is open, for one whom `runPlexus` allows. A version that is not the active one is run as a draft's run: its tools act and its cost counts, and it is kept apart from what your application hears of. See [The dashboard](docs/guides/dashboard.md).
- A run started in the editor is shown there on the cards of its drawing, step by step, and a step's panel shows what it was given and what it returned.
- The runs' filter by who triggered a run has `draft`. Such a run's `caller` is `editor:` and the name of who pressed the button.
- The dashboard has a new route, `GET api/versions/{id}/run`, which says what a run of that version would meet and what the version takes. The body of `POST api/flows/{slug}/runs` may name a `version` by its number, and a version's answer has `can.run`.
- The Flows page has a search by name or slug and four buttons with counts, and lists twenty flows at a time.
- The Settings page has a row of links to its sections. Providers with no key and no model, and models Plexus brings that no node uses, are held back behind a button.

### Changed

- The lists of Skills and Knowledge stand two cards a row on a wide screen.
- On a wide screen, a flow's cases and a knowledge base are read as a main part and a side, and the two columns of a skill's page take the whole width.
- The forms of a case, of the set, of a flow's fences, of a skill, of a knowledge base and of a document, and a conversation, have a column at their right on a wide screen.
- On a wide screen, Settings shows its tables beside its fields. None of these layout changes asks anything of your application.
- Most of the help in a step's form is rewritten. It says what the setting does, when to change it and what holds while it is empty.
- The help under a field is darker in every form of the dashboard. In a step's form it is 14 px, where it was 13 px.
- A step's id, its ports and what it reads from the run stand in the last group of its panel, "Name and connections". The line above the form that named the provider and the model is gone, since the group "Model" says the model.
- A version that is only read shows a step's settings in the same groups, and an open group names in one line the fields that were left empty.
- Where the help of a field stands under it, a problem of the field stands between the two. At an option of a guard or a check, in the model of a judge of a case set and at a text with values it stood under the help.
- The head of a loop's item on a run's page has the mark of a form's group, a chevron, in place of the filled triangle.
- Cards that would stand closer than 16 px are shown apart, the lower one moved down. The stored places stay as they are.
- Dragging cards stores the places of those cards alone. Until now it stored the place of every card.
- A run's page reads a run that is queued or played every second in its first minute, and for a minute after you send the run on or answer its wait. It read every 10 seconds on the queue and every 2 seconds while played, and does so again after the minute.
- On the graph of a run that was sent on, the steps played only before that are paler.
- A value takes the width of its box.
- A text that is JSON is shown by its fields, and "Show the text as stored" is gone.
- The other folds that the browser drew with a triangle have the chevron too.

### Fixed

- A setting shown as it is stored because rows cannot draw it did not always say its problem beside it. The problem of a trigger's "Input" and that of a sub-flow's "Input" stood only at the top of the form and under the drawing. They now stand beside the setting too.

## [0.7.0] - 2026-12-31

A flow can be offered as a tool to an agent outside your application, which calls it over MCP.

An application that requires `^0.6` does not get this version from `composer update`: run `composer require neuromomentum/plexus:^0.7`. Then run `php artisan migrate`, which adds two new tables and changes no stored row, `php artisan plexus:install` to copy the dashboard's new files, and `php artisan queue:restart`, since a worker keeps the code it started with. If you cache your routes, run `php artisan route:cache` again too. See [Updating to 0.7.0](docs/reference/installation.md#updating-to-070).

### Before you update

- Plexus now needs `laravel/ai` 1.7 or later and a new package, `laravel/mcp` 1.4 or later. The service provider of `laravel/mcp` runs in your application whether you offer a flow or not. Among other things it loads the file `routes/ai.php` where there is one. See [The two packages](docs/reference/installation.md#the-two-packages).
- A `tool` step now gives your tool each argument as the type its `schema()` declares. It gave every argument as a text before. A text that is not of that type, or not among the values the tool allows, now fails the step. A tool that declares only texts, with no allowed values, gets what it got before. See [The arguments of a tool step](docs/reference/installation.md#the-arguments-of-a-tool-step).
- A run's `triggered_by` may be `mcp`, for a run that an outside agent's call started. Code that chooses by this value needs a branch for it.
- `triggerPlexus` now also allows offering a flow to outside agents and making their tokens. A call with such a token may start a run that is paid for, so check who has the gate.
- If you go back to 0.6.5 later, stop offering every flow first: 0.6.5 refuses each save of the settings of a flow that is offered. See [Going back to 0.6.5](docs/reference/installation.md#going-back-to-065).

### Added

- A flow can be offered as a tool to outside agents, by a name and a text that says what it does, in the new box "As a tool for outside agents" on its page. A call starts a run of the active version behind the flow's fences, waits for it, and gives the agent what it returned. See [Outside agents](docs/guides/outside-agents.md).
- The page Triggers has the box "Outside agents", with the address the agents call, the flows offered and the agents' tokens. A token may call every flow that is offered or only those chosen for it.
- The configuration group `mcp` names the address and says how long a call waits for its run, 50 seconds unless you set another time. No address answers until `PLEXUS_MCP_PATH` or `mcp.path` names one.
- The tool `run_result`, by which an agent asks for what a run it started gave, when the call did not wait long enough.
- The runs' filter by who triggered a run has `mcp`. A failed run of an outside agent is mailed to `failures.to`, as a webhook's is.
- The dashboard has three new routes, `PUT api/flows/{slug}/tool`, `POST api/agent-tokens` and `DELETE api/agent-tokens/{id}`. The answer of `GET api/flows/{slug}` has `tool`, and that of `GET api/triggers` has `agents`.

### Changed

- Saving, drafting or importing a graph refuses a fixed value of a `tool` step that does not fit the type or the allowed values the tool declares for it. A stored version that holds one still runs, and fails at that step.

## [0.6.5] - 2026-12-30

A step `For each` repeats steps for each item of a list.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. There is no migration.

### Before you update

- `foreach` is now one of Plexus's step types, as [Updating to 0.6.0](docs/reference/installation.md#updating-to-060) said it would be. A node type of your own registered as `foreach` goes on running in its place, and the dashboard shows it with the words and the mark of Plexus's step. Where it has a port `each`, the rules of a loop are asked of it at each run too, so a stored version that breaks one, such as a version whose steps after `each` do not come back to it, no longer runs, and a run of it that waits fails when it goes on. A setting that its `form()` does not describe can no longer be edited in the dashboard, only removed. So register the type under another name while the version you have now is still installed, by [the steps for a taken name](docs/reference/installation.md#the-versions-that-are-still-in-use).
- "Go on" and `Plexus::goOn()` now take a run in which a step failed, the run went on by the port `error`, and an "End as failed" step then ended it as the last step `max_steps` allows. They refused such a run before, and still refuse one that ended before the update. The run goes on from the step that failed, so that step and the ones after it are played again and may spend money.
- The steps of a loop do not count in `max_steps`. The `foreach` step counts once each time its loop begins. A run may then have more steps than `max_steps`, so code that reads a run's steps should not take that setting for their greatest number. What bounds a loop is its own limit of items and the run's time limit, where it has one. A budget does not stop a run that has started.
- Each item is stored as it came in the output of the loop's step, which `plexus.redact_steps` does not mask. A secret in the list is stored with it.
- The mail about a failed run names the item where the run failed in a loop. If your application has views of its own for that mail, copied from the package's, they go on working and leave the item out. To say it, hand the new variable `$at_item` to `FailedMail::lead()` as its fourth argument, as the package's views do.
- The dashboard's answers have new keys. A step of a run, also in `GET api/flows/{slug}/runs/{id}/case`, has `item` where it was played for an item, and `skipped` where its failure ended the item. A run has `loops`, how far each of its loops came, and its `go_on` and its waits have `item`. In the graph of a version and in the answer of the graph's check, a step of a loop has `loop`, and a row that only the loop's steps read has `inside`.
- If you go back to 0.6.4 later, first activate versions without a `foreach` step: 0.6.4 cannot run a version that holds one. See [Going back to 0.6.4](docs/reference/installation.md#going-back-to-064).

### Added

- The step `For each` plays the steps between its port `each` and itself once for each item of a list, one item after another, and leaves by `done` with a list of what each item gave. It takes up to 100 items, 20 unless you set another number, and an item that fails either ends the run or is skipped. See [`foreach`](docs/reference/node-types.md#foreach).
- A run's page puts the steps of each item in a group of their own, and says which item was skipped and why. A run that failed or waits in a loop names the item. See [The dashboard](docs/guides/dashboard.md).
- A run that failed in a loop goes on in the same item, with what the earlier items gave.
- A setting of your node type may have the kind `value`, one value of the run chosen from the list. See [Extending](docs/reference/extending.md#extending).

### Fixed

- On SQLite, saving a version while another process wrote to the same database, such as a queue worker storing a run, could fail with "database is locked" and save nothing. The save is tried again now.

## [0.6.4] - 2026-12-30

A step `Transform` gives the next steps named values, made from what earlier steps gave, without a model call.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. There is no migration.

### Before you update

- `transform` is now one of Plexus's step types, as [Updating to 0.6.0](docs/reference/installation.md#updating-to-060) said it would be. A node type of your own registered as `transform` goes on running in its place, and the dashboard shows it with the words and the mark of Plexus's step. A setting that its `form()` does not describe can no longer be edited in the dashboard, only removed. So register the type under another name while the version you have now is still installed, by [the steps for a taken name](docs/reference/installation.md#the-versions-that-are-still-in-use).
- A row of what a node gives may hold `fields`, the rows of one item of a list of groups. Code that reads such rows from the answer of the graph's check, a version's nodes or `GET api/flows/{slug}/returns` finds the key there. A key `fields` of another shape on a row of your own type's `gives()` is left out, as it was before.
- If you go back to 0.6.3 later, first activate versions without a `transform` step: 0.6.3 cannot run a version that holds one. See [Going back to 0.6.3](docs/reference/installation.md#going-back-to-063).

### Added

- The step `Transform` gives the next steps a value of an earlier step, as it is or shaped by list actions, a text with values or a fixed value. The actions take one field of each item, keep the first few, join the items into one text and count them. See [`transform`](docs/reference/node-types.md#transform).
- A list of groups in a model's structured answer, in a trigger's declared input, in what a called flow returns or in a Transform's values says the fields of one item. Your node type's `gives()` may say them too. The kind of field `shaped` is the package's own (see [Extending](docs/reference/extending.md#extending)). See [What a node gives](docs/reference/node-types.md#what-a-node-gives).

### Changed

- The skills a step loaded are shown on a run's page for a step of the type `agent` alone. A node type of your own that stored `tool_calls` as an agent does was shown them too.

### Fixed

- `plexus:run` stopped with "Array to string conversion" after a finished run whose output holds a list or a group under the name `text`. It prints the whole output as JSON now.
- The judge of an evaluation read a reply whose `text` is a list or a group as an empty one. It is shown that text among the reply's data now.

## [0.6.3] - 2026-12-29

A run can be saved as a case of its flow, from the run's page.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. If you cache your routes, run `php artisan route:cache` again too. There is no migration.

### Before you update

- `casePlexus` now also shows the button "Save as a case" on a run's page and allows one more read, `GET api/flows/{slug}/runs/{id}/case`. It gives a run's input, its answer, its steps with their failures, the answers and notes of the people who approved in it or in the runs it called, how its calls failed and the earlier turns of its conversation. Check that everyone you gave the gate may read these.
- If you go back to 0.6.2 later, first give a text to each turn of a case that gives nothing, or take the turn out. 0.6.2 refuses a case set that holds such a turn, and the flow cannot be evaluated until it is changed.

### Added

- A run can be saved as a case from its page. "Save as a case" opens the form of a new case filled from the run, with its answer for you to mark as a good or a bad example. See [A case made from a run](docs/guides/evaluating.md#a-case-made-from-a-run).
- A turn of a case may be an empty object. It gives the run nothing, as a schedule with no input does. It was refused before.

### Changed

- The dashboard's reads of a case set, `GET api/flows/{slug}/cases` and `GET api/flows/{slug}/case-changes?change=<id>`, answer an empty `judge.options` and an empty output in an example's `earlier` list as `{}`. They answered `[]`. A turn that gives nothing is `{}` there too, and a `stdClass` in the array `Plexus::export()` returns.

## [0.6.2] - 2026-12-29

Plexus can mail you when a run fails that nobody was watching.

After updating, run `php artisan migrate`, which adds one new table, `plexus_failure_mails`, and changes no stored row. Then run `php artisan plexus:install` to copy the dashboard's new files, and restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. No mail goes out until you set an address in `PLEXUS_FAILURES_TO` or on the Settings page. See [Updating to 0.6.2](docs/reference/installation.md#updating-to-062).

### Before you update

- Once you set an address in `failures.to`, the mail about a failed run holds the run's error, which may hold personal data. Give only the addresses of people who may read it. With `plexus.redact_steps` on, the error is masked first.
- With an address in `failures.to`, `plexus:schedule` has to run every minute, also on an application with no schedules, since it sends the mail of the failed runs that were held for an hour.
- With nothing due, `plexus:schedule` makes one database statement more than before, and one more again once `failures.to` holds an address. With the `database` cache store it makes two reads of the cache more.
- The built-in trigger classes and `SubflowNode` hold the name of their type in the constant `TYPE`, and `TriggerNode` has two new protected members, `NAMES_HELP` and `conditionsField()`. If a class of yours extends one of them and declares a member of the same name, rename yours.
- If you go back to 0.6.1 later, run `php artisan view:clear` afterwards, or the mail about a waiting run can fail. See [Going back to 0.6.1](docs/reference/installation.md#going-back-to-061).
- If your application erases a run's data itself, delete the run's rows in `plexus_halts` as well, a table 0.6.1 brought. They hold what the run held, unmasked. See [Housekeeping](docs/reference/housekeeping.md#housekeeping).

### Added

- A mail when a run fails that nobody was watching: one asked for by a schedule, a webhook, a record, an event, the end of a flow's run or a mail, or by your code with `Plexus::queue()`. A run that failed after it waited is mailed whoever started it, a run of `Plexus::run()` or "Run now" too. It names the flow, the step and what started the run, holds the error, and has a button to the run's page, where you press "Go on". The first failure of a flow is mailed at once, and the runs of that flow that fail in the hour after it come in one mail. See [A mail when a run fails](docs/guides/background-runs.md#a-mail-when-a-run-fails).
- The setting `failures.to` (`PLEXUS_FAILURES_TO`), with the field "A run that fails is mailed to" on the Settings page. It takes one address or several with commas between them.
- Two lines of `plexus:schedule`, `Sent N mail(s) of failures held for an hour.` and `The held mails of failures could not be sent: <error>`. After the second it exits 1.

## [0.6.1] - 2026-12-29

A run that failed, or was stopped while it waited, can be sent on from where it ended.

After updating, run `php artisan migrate`, which adds one new table, `plexus_halts`, and changes no stored row. Then run `php artisan plexus:install` to copy the dashboard's new files, and restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with.

### Before you update

The note of 0.6.0 below lists what versions 0.6.0 to 0.6.5 change. This is what an application sees from this version.

- A failed or stopped run can be continued with the button "Go on" on its page. A failed run that is continued can end `done`. `RunEnded` then arrives a second time, or a first time where the failed ending raised none, and a flow that started on the failure can start again on `done`. The run can also fail again: `RunEnded` with `failed` then comes more than once, also when the run expired or was refused before its job took it, and a flow that listens for `failed` starts again. A listener that must act once keeps the run's id. Each `RunEnded` carries the cost and time of the whole run, so a listener that adds them up counts the first part twice. Keep one figure for each run id instead. A run that broke off after it went on keeps the cost and time of its earlier ending.
- A stopped run can wait again. `RunWaiting` is raised again, an approval is mailed again, and the run ends a second time. A listener of `RunEnded` that must act once keeps the run's id.
- A failed or stopped run keeps its state in a new table until it is taken on again or is pruned; the note of 0.6.0 says "until it ends again", but the state is cleared as soon as the run is taken on. That state is not masked. With `plexus.redact_steps` on it still holds the failure sentences of handled steps and the text a stopped approval showed. If you must not keep these, prune sooner.
- The breaker counts a run again when its provider fails again after going on. Check the `failures` of a flow's `breaker`.
- There is `Plexus::goOn()` with a route of its own. Whoever may `runPlexus` can send a failed run on, which spends, and whoever may `approvePlexus` can send a stopped run back to wait. An application that gave a reason through `unableToQueue()` is asked for it at a press of "Go on" too. Look at who has these gates before you update.
- The row of a failed run that is continued changes back: `status` goes from `failed` to `queued` and `running`, `failure`, `error`, `finished_at` and `output` are cleared, and `failed_steps` is set back to its count at the step the run goes on from. A stopped run goes from `failed` to `waiting`, with the same columns cleared. Such a run can be `queued` with `queued_at` null, and `resumed_at` is set on a run that never waited. If you read the runs table or copy ended runs, read the row again at each ending.
- A step that is played again does its work again. An application's own type or tool is called again, and a Sub-flow step makes a second called run. A step that must do a thing once looks for it before doing it.
- A schedule's minute is refused as `overlap` while an earlier run of the same entry is queued or running again after it was sent on. If you have schedules, you can find such a refused run after it.
- A chat's answer can come late, as its conversation's last turn or after a turn that began and ended while the run played on. If you show a thread's messages, read them again when `RunEnded` arrives.
- If you go back to 0.6.0 later, let the queue finish first. See [Going back to 0.6.0](docs/reference/installation.md#going-back-to-060).

### Added

- "Go on" on a run's page, for a run that failed or was stopped. It says from which step the run goes on, or why it cannot. After a run went on, the page shows when it failed or was stopped and when it went on, and divides its steps there. See [A run that goes on](docs/guides/dashboard.md#a-run-that-goes-on).
- A box on each failed and stopped row of the Runs list, which sends several runs on at once, and `went on` beside the status of a run that did.
- `Plexus::goOn()`, the exception `CannotGoOn` and the route `POST api/runs/{id}/go-on`. See [A failed run goes on](docs/guides/background-runs.md#a-failed-run-goes-on) and [A stopped run goes on](docs/guides/waiting.md#a-stopped-run-goes-on).
- The table `plexus_halts`, which keeps what a run needs to go on, and the job `GoOnRun`.
- `GET api/runs` gives each run `go_on` and `went_on`. `GET api/runs/{id}` also gives `halts`, `can.goOn` and `undone` on each step.

### Changed

- While a run plays on after a wait, its page counts the time from when the run was last taken on. Until now it counted from the run's start, so it took in the wait.
- The question before a run is stopped says that the run can be sent on later, where it said that it cannot go on.
- `plexus:prune` keeps a run that was sent on until that time, its `resumed_at`, is older than `retention_days` too.
- Development: `make quality` checks the form of the code. No change in behaviour.

## [0.6.0] - 2026-12-28

A step that fails can be tried again and left by a port `error`, and a new step ends a run as failed.

If your application requires `^0.5`, update with `composer require neuromomentum/plexus:^0.6`, since `composer update` does not bring 0.6.0. After updating, run `php artisan migrate`, which adds one column with a default to `plexus_runs` and changes no stored row. Then run `php artisan plexus:install` to copy the dashboard's new files, and restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with.

### Before you update

Versions 0.6.0 to 0.6.5 change what an application sees. The list is given once, here.

1. A `done` run can hold failed steps, once a flow uses the port `error`. The new column `failed_steps` and `RunEnded::$failedSteps` say how many. Evaluations and flows that wait for `done` take such a run as done, and "Unwell" leaves it out. If your code treats `done` as "no step failed", read the number.
2. There is a new failure code, `ended`, and a new type name, `fail`. If your code switches over a run's `failure`, add `ended`.
3. `try_again` and `on_failure` are stored in a step's `config`. An absent key is the default, so stored flows keep their hashes. If your code reads a version's graph or a flow file, expect the two keys and edges from the port `error`.
4. From 0.6.1 a failed or stopped run can be continued with the button "Go on" on its page. A failed run that is continued can end `done`. `RunEnded` then arrives a second time, or a first time where the failed ending raised none, and a flow that started on the failure can start again on `done`. The run can also fail again: `RunEnded` with `failed` then comes more than once, and a flow that listens for `failed` starts again. A listener that must act once keeps the run's id. Each `RunEnded` carries the cost and time of the whole run, so a listener that adds them up counts the first part twice. Keep one figure for each run id instead.
5. From 0.6.1 a stopped run can wait again. `RunWaiting` is raised again, an approval is mailed again, and the run ends a second time. A listener of `RunEnded` that must act once keeps the run's id.
6. From 0.6.1 a failed or stopped run keeps its state in a new table until it ends again or is pruned. That state is not masked. With `plexus.redact_steps` on it still holds the failure sentences of handled steps and the text a stopped approval showed. If you must not keep these, prune sooner.
7. From 0.6.5 the steps of a loop do not count in `max_steps`, since the loop has a limit of its own. If you rely on `max_steps` to bound a run, look at the limit of each loop too.
8. The type names `fail`, `transform` and `foreach` and the config keys `try_again` and `on_failure` are taken, and `Node` now has `canFail(): bool` and `canTryAgain(): bool`. This affects an application with a node type or a guard of its own that uses one of these type names or keys, and a class of its own that extends `Node` and has a method of either name. Rename such a method before the update. For a type, a field or a key, before the update and in this order: register the new name beside the old one, draft and activate each flow with it, let the queued and the waiting runs end, and only then take the old name away and update. A `form()` or a guard with a field of one of the two keys otherwise stops the application as it starts, every command with it. See [Updating to 0.6.0](docs/reference/installation.md#updating-to-060). The `form()` of a node type of your own that extends `Node` now runs as the type is registered, so on every request and command where a service provider registers it. If it asks the database or the network, look at that before the update.
9. A step that is tried again has several rows in one visit. If your code counts rows as visits, count a row that has a `failure`, no `port` and a next row of the same node as a try of the same visit.
10. The breaker also counts a run whose provider failed and that went on, so a flow with a breaker can rest sooner. From 0.6.1 it counts a run again when its provider fails again after going on. Check the `failures` of a flow's `breaker` once the flow uses the port `error`.
11. From 0.6.1 there is `Plexus::goOn()` with a route of its own. Whoever may `runPlexus` can send a failed run on, which spends, and whoever may `approvePlexus` can send a stopped run back to wait. An application that gave a reason through `unableToQueue()` is asked for it at a press of "Go on" too. Look at who has these gates before you update to 0.6.1.
12. From 0.6.1 the row of a run that is continued changes back: `status` goes from `failed` to `queued` and `running`, and `failure`, `error`, `finished_at` and `output` are cleared. Such a run can be `queued` with `queued_at` null, and `resumed_at` is set on a run that never waited. If you read the runs table or copy ended runs, read the row again at each ending.
13. From 0.6.1 a step that is played again does its work again. An application's own type or tool is called again, and a Sub-flow step makes a second called run. A step that must do a thing once looks for it before doing it.
14. From 0.6.1 a schedule's minute is refused as `overlap` while an earlier run of the same entry is queued or running again after "Go on" was pressed. If you have schedules, you can find such a refused run after it.
15. From 0.6.1 a chat's answer can come late, as its conversation's last turn or after a turn that began and ended while the run played on. If you show a thread's messages, read them again when `RunEnded` arrives.

- If you go back to 0.5.9 later, take what 0.5.9 does not know out of your active versions first. See [Going back to 0.5.9](docs/reference/installation.md#going-back-to-059).

### Added

- Two settings of a step, "Try again" and "Then", under "When this step fails" in its form. "Try again" tries a failed step up to three more times. "Then" can leave the failed step by a new port `error`, and a later node reads what failed as `failure` and `error`, which "Insert a value" offers. A node type of your own gets the group too, unless its `canFail()` and `canTryAgain()` say otherwise. See [When a step fails](docs/reference/node-types.md#when-a-step-fails).
- The node `fail`, "End as failed" in the list of node types, which ends a run as failed with a message of your own. The run's `failure` is `ended`. See [`fail`](docs/reference/node-types.md#fail).
- The column `failed_steps` of `plexus_runs` and `RunEnded::$failedSteps`, how many failures of steps a run went on from. The Runs list shows `1 step failed` beside Done, and its status filter has `Done, a step failed` (`done_failed_step`).
- A run's page says which step failed and that the run went on, draws a triangle above the failed step on the graph, and for a run that `End as failed` ended names the step.
- `canFail()` and `canTryAgain()` on `Node`, for a node type of your own. See [Extending](docs/reference/extending.md#extending).
- `GET api/registry` gives each node type `failure`, the fields of the two settings that it shows. `GET api/runs` and `GET api/runs/{id}` give `failed_steps`, and each step of a run `tried_again`.

### Changed

- The row of a failed step on a run's page says the reason after the failure, as in `Failed: the model's provider. The provider answered 529.` A reason longer than 120 characters is cut there, and the step's panel has it whole.
- A flow's breaker counts a run whose step failed with the provider's failure and that was left by `error`, when the step failed within the breaker's window. It also counts a run that its limit of steps or of time ended before such a step could be tried again.
- The dashboard's answer to a wrong `status` of the runs list names `done_failed_step` among the values.
- A `choice` field with a fixed list whose `default` is one of its values is drawn with that default while nothing is stored. It offers no "Not set", and choosing the default stores nothing. This holds for a field of your own that already declared one. A field for an option that a guard or a check requires is as it was, since that option must be stored.
- A write from the dashboard that gets no answer, or only a fault of the server or of a proxy, says that it may have been made and where to look, as in `No answer came: the version may have been saved. Look at the flow's versions before saving it again.` Until now the dashboard said that such a write had failed, which was untrue when only the answer was lost. For a time and for a trigger's mode the page then reads again, and says that the change was made when it finds it there. While it reads after a time is switched or deleted, or a trigger is turned on, the page or its open question says so, as in `No answer came. Reading the times again…` Where the change is not found it says `No answer came, and the times read again do not show the change. Try it again.`, and where the reading failed `No answer came: the times may have been changed. Reload the page to see them.` An import whose file got no answer at all still says that the file could not be sent. A fault that the package tells in its own sentence is said as before.
- Under that sentence for the start of an evaluation stands a link, `Open the evaluations`, to the flow's evaluations.

### Fixed

- An agent whose model call fails after its first turn keeps the tokens of the turns that had ended. Until now they were counted nowhere, so the run's cost and the budget held less than the provider bills.
- A number of more than 309 digits in a box of the Settings page is refused under its field. Until now the page sent such a number as an empty value, and the setting went back to what the configuration file says.
- The skill's form names the field that holds half of a character (a lone surrogate, as a stray paste may leave), under that field and before anything is sent: `description must be valid UTF-8` or `instructions must be valid UTF-8`. Until now the form sent such a text, and the server, which could not read the body, named other fields as empty. A name that holds one shows the rule of names, `name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters`, and so do the form of a new knowledge base and the dialog that renames a base.

## [0.5.9] - 2026-12-27

The dashboard shows the Plexus mark while it reads, and the subject of the mail about a waiting run names the time zone.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Also run `php artisan view:clear`: until you do, Blade can go on using the page it compiled before, and the window stays blank while the dashboard's files load. `php artisan view:cache` and `php artisan optimize` already clear it. Then restart the queue's workers (`php artisan queue:restart`): a worker keeps the code it started with, and until it restarts the mails it sends have the subject without the zone. There is no migration.

### Before you update

- If you go back to 0.5.8 later, run `php artisan view:clear` right after it. See [Going back to 0.5.8](docs/reference/installation.md#going-back-to-058).

### Added

- A loading mark. Where the dashboard reads for longer than 0.3 seconds it draws the Plexus logo with a signal running along its three routes: alone on a page that reads, before the sentence where a part or a button reads, and with the name beside it while the dashboard's own files load. If they have not come after 10 seconds, the window also says `Still loading. If nothing changes, reload the page.` With reduced motion asked of the browser the mark stands still, and a page shows `Reading…` beside it.

### Changed

- The subject of the mail about a waiting run names the time zone after the time limit, as in `Approval needed: Morning news, answer by 27 Dec 09:00 UTC`. The time is in your application's time zone, as before.

## [0.5.8] - 2026-12-27

The mail about a run that waits for a person shows up to 20,000 characters of the text, and it and the weekly digest have a new look.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. Until they restart, a mail about a waiting run can fail, because an old worker has the old code and reads the new view. The error is reported once and the mail is not sent again. Also run `php artisan view:clear`. Blade compiles a view again only when its file is newer than the compiled copy, and Composer keeps the file dates of a release, so without this your application can go on showing the old look. `php artisan view:cache` and `php artisan optimize` already clear it. There is no migration.

### Before you update

- The subject of the mail about a waiting run changed from `A run of <flow name> waits for your answer` to `Approval needed: <flow name>, answer by <day month hour:minute>`, or `Approval needed: <flow name>` where the wait has no time limit. A mail filter on the old subject must change.
- The mail now holds up to 20,000 characters of the text, where it held 2,000. The text may hold personal data, and `plexus.redact_steps` does not change it. To send less, set "The most a wait's mail shows, in characters" on the Settings page, or `waits.shown_characters` in `config/plexus.php`. A published config file without this key gets 20,000, and you need not add it.
- A `waiting.blade.php` of your own goes on working. Its `shown` is now the text cut at the limit with no mark inside, so read the new `cut` to say that the text was cut. `cut` is null for a whole text and `['shown' => 20000, 'of' => 48213]` for a cut one. The view also gets `flow_name` and `app_name`.
- A `digest.blade.php` you published goes on working with its own look and still names each flow by its slug. It also gets `flow_name` in each row and `app_name`.
- A view of your own replaces the HTML of its mail alone. The plain-text part is the package's unless you [replace it too](docs/guides/waiting.md#telling-someone).
- A published config file that holds `digest.per_mail` keeps its own number. If yours has 200 there and you read the digest in Gmail, set `digest.per_mail` to 50 and `digest.mails` to 20.
- If you go back to 0.5.7 later, run `php artisan view:clear` right after it. Until then both mails can fail. See [Going back to 0.5.7](docs/reference/installation.md#going-back-to-057).

### Added

- The setting `waits.shown_characters`, "The most a wait's mail shows, in characters" on the Settings page under "Keeping and mail". See [Telling someone](docs/guides/waiting.md#telling-someone).
- The mail about a waiting run and the weekly digest each have a plain-text part.

### Changed

- Both mails wear the dashboard's look, with the Plexus mark at the head. The mail about a waiting run lists the flow, the time limit, the round and the run, and has a button to the run's page.
- The weekly digest names each flow by its name, where it named the slug. Its subject and its cut of 2000 characters are as they were.
- One digest mail now holds 50 exchanges where it held 200 (`digest.per_mail`), and one run of the command sends at most 20 mails where it sent 5 (`digest.mails`), so the most one run mails is still 1000. Gmail shows only the start of a mail larger than about 100 KB.

## [0.5.7] - 2026-12-26

A mail can start a flow, and a trigger's condition can ask whether a text contains another.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. The mail trigger uses the tables of the other triggers, so there is no migration.

### Before you update

- If your application replaces `NeuroMomentum\Plexus\Triggers\Firings` with a class of its own, change its `handle()`. It is now `public function handle(Fired $fired): array` and returns the list of the runs that were asked for or found. It returned `void`.
- If your application registers a node type of its own named `trigger.mail`, yours is the one that runs. Where it is a trigger and its config has a `mailbox` that holds a name, Plexus reads it as a mail trigger with a mode.
- If you go back to 0.5.6 later, first take `Plexus::mailbox()` and `Plexus::received()` out of your code, and activate a version without a `trigger.mail` node in every flow whose active version has one. See [Going back to 0.5.6](docs/reference/installation.md#going-back-to-056).

The rest happens only once one of your flows has a mail trigger or one of the two new operators.

- A run's `triggered_by` can be `mail`, with the caller `mailbox:<name>` and a key that starts with `mail:`. Let it through where your code reads this value.
- Runs that a mail asked for count among those of `triggered_by=unattended` in the list of runs, and in the number on a flow's card of runs that did not end well.
- A condition in a trigger's `when` can hold `contains` or `not_contains`. Let both through where your code reads stored conditions.

### Added

- The node `trigger.mail`, "Mail trigger" on the canvas, starts a flow with a mail. Your application names a mailbox with `Plexus::mailbox()` and hands over each mail it receives with `Plexus::received()`, which returns the runs it asked for. The sender, the recipient, the subject and the text go into the run's input. A mail has a key, and the same key handed over twice is one run of a flow. The trigger takes conditions, only watches until a person turns it on, and is listed on the Triggers page with the others. See [When a mail arrives](docs/guides/triggers.md#when-a-mail-arrives).
- A trigger's condition can compare with `contains` and `not_contains`, "contains" and "does not contain" on the canvas: whether a text field has a text of 1 to 255 characters in it. Letter case is ignored, and a value that is no text meets neither. The triggers at a record, an event, the end of a flow's run and a mail all take them. See [Only some events start a run](docs/guides/triggers.md#only-some-events-start-a-run).
- `GET api/registry` gives `mailboxes`, each registered mailbox with a mail's four fields, and the `registered` of `GET api/triggers` names the mailboxes too. A `choice` in a node type's `form()` may take its list from `mailboxes`.

### Changed

- The sentences that name what a trigger starts at now name a mail too, as `A version that starts at a record, an event, the end of a flow's run or a mail cannot be activated here yet: run the migrations.` and the refusals of `plexus:settings --trigger` and of a trigger's mode in the dashboard. Code of yours that compares them needs the new words.
- For `GET api/runs` an unknown trigger is refused with `triggered_by must be manual, chat, evaluation, schedule, webhook, record, event, flow, subflow, mail or unattended.`, and a condition with no operator, or with two, has the problem `condition 1 needs exactly one of changed, equals, not_equals, in, contains and not_contains`.
- The `InvalidArgumentException` for a run queued under any other trigger says `A queued run is manual, schedule, webhook, record, event, flow or mail.`
- On a host with no worker, `queue` of `GET api/triggers` is `null` where every listed trigger is a mail's, and reads `Only a mail trigger can start a run on this host: its queue would play any other trigger's run inside the process that asked for it.` where a mail trigger is listed beside a trigger of another kind.

## [0.5.6] - 2026-12-26

A flow can call another flow at one of its steps and go on with what that flow returned.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. If you cache your routes, run `php artisan route:cache` again too. There is no migration.

### Before you update

- A node type of your own named `subflow`, registered without a version, now gets version 1. The versions of your flows that use it then say "A component this version uses has changed since it was made." The active version goes on running. See [what to do](docs/reference/installation.md#a-node-type-of-your-own-named-approval-or-delay).
- If you go back to 0.5.5 later, first activate a version without a `subflow` node in every flow whose active version has one, and let the runs that are queued or wait there end. See [Going back to 0.5.5](docs/reference/installation.md#going-back-to-055).

The rest happens only once one of your flows has a `subflow` node of Plexus's own.

- A run that calls a flow waits while the called run waits. `RunWaiting` is raised for it, and `Plexus::waiting()` lists its wait, with the kind `run`. Nobody answers such a wait. Where your code mails or lists what waits for a person, pass over each wait whose `kind` is not `person`. When the called run has ended, the wait's answer is `ended`.
- `Plexus::stop()` on a run that waits for a run it called stops the called run too, unless a job is playing that one at the moment.
- Each refused call is stored as a run with the status `refused`, and `RunEnded` is raised for it, except in an evaluation. Its `failure` is `input` where the input did not fit the called version, or the reason of a fence or of the chain. A called run that is played and never waits raises no `RunEnded`.
- A run's `triggered_by` can be `subflow`, with the caller `flow:<slug>`, the slug of the flow that calls. Let it through where your code reads this value. A flow trigger's run has a caller of the same form, so a limit `by: caller` counts the two together where the slug is the same.
- Called runs count among those of `triggered_by=unattended` in the list of runs, and in the number on a flow's card of runs that did not end well.
- A version that calls a flow which calls a model needs a passed evaluation before it can be activated, also when its own nodes call none.
- `Version::delete()` throws for a version that an active or a passed version of another flow calls.
- With `plexus.redact_steps` on, a step's input and its error are masked, and its output is not. The error of a called run that failed stands in the output of the step that called it, under `error`, as it was written. See [Runs, steps and messages](docs/reference/run-records.md).

### Added

- The node `subflow`, "Sub-flow" on the canvas, plays another flow inside the run and leaves by `out`, `failed` or `refused`. Its `input` gives the called run each field as a text with templates, a value from the run, a fixed value or a group of these, and the canvas draws the fields that the called version names. The called flow's own fences and budget are asked, and its run is stored apart with its own steps and cost. See [A flow that calls a flow](docs/guides/building-a-flow.md#a-flow-that-calls-a-flow) and [`subflow`](docs/reference/node-types.md#subflow).
- A version calls the version that was active in the called flow when it was drafted, and goes on calling it when another is activated there. "Draft with the version active now", on a version's card and on its canvas, drafts it again with the versions active now. The route is `POST api/versions/{id}/calls`. `GET api/flows/{slug}/versions` and the answer of an activation say in `callers` which versions of other flows call this one, and the dialog that activates a version lists them.
- A step that called a flow names the called run on the page of a run, says how it ended and what it cost, and links to it. The box of a run that waits for a called run links to that run too. See [The dashboard](docs/guides/dashboard.md).
- An evaluation of a flow that calls another by a `subflow` node plays the called version for real and counts its cost. A case that needs a call to end `refused` or `failed` says so in its key `subflows`: the node's id and the results in order. See [The case set](docs/guides/evaluating.md#the-case-set).
- The form of a case has a part "What a called flow answers" for these results, and asks the approvals of the flows it calls under "What the person answers". The dialog before an evaluation names the flows the version itself calls, which are played for real unless a case says how the call ends.

### Changed

- Two refusals of the dashboard's API name the new words: `kind must be person, time or run.` for `GET api/waits`, and for `GET api/runs` `triggered_by must be manual, chat, evaluation, schedule, webhook, record, event, flow, subflow or unattended.` Code of yours that compares them needs the new words.
- The `wait` of a waiting run in `GET api/runs` and `GET api/runs/{id}`, and each row of `GET api/waits`, always has the key `run`. It is null where a person or a time is waited for.
- The read of a flow's versions and an activation in the dashboard ask which versions of other flows call this one. That is one database statement more where none does.

## [0.5.5] - 2026-12-25

The end of one flow's run can start another flow. The page of a run shows the chain of runs it belongs to, and a chain can have a budget.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. If you cache your routes, run `php artisan route:cache` again too. There is no migration.

### Before you update

- The end of a stored run now asks which flows listen to it: a run your code plays with `Plexus::run()`, a chat's turn too, and a run on the queue. A run that an evaluation plays, a run that ends inside `Plexus::withoutTriggers()` and a run of `Plexus::run()` that never waited and that `plexus:prune` closes as abandoned ask nothing. Each end that asks sends one statement of `plexus_listeners`, and one more, the read of the run's flow, for a run that something other than its own play closes, such as `plexus:prune`. Before the first, once in a request or a job, Plexus reads from the default cache store whether that table is there, which is a statement too where that store is the database.
- When you let a flow listen to a chat flow, a chat's turn does more inside its request, before the person has the answer. While the trigger only watches, the turn records its ending. Once the trigger is on, the turn asks the fences of the listening flow, stores the run and hands its job to the queue. The person may then wait for the lock of each listening flow that has `limits`, at most one second each, and for as long as the queue's connection takes. While another process holds a listening flow's row, as an activation or a change of its settings does for a moment, the person waits for that too, also when the trigger only watches. See [What a flow's end costs a chat flow](docs/guides/triggers.md#what-a-flows-end-costs-a-chat-flow).
- A run's `triggered_by` can be `flow`, and a refused run's `failure` can be `chain_budget`. Let both through where your code reads these values. Neither is written until a flow has the new trigger or a chain has a budget.
- A form of a flow's fences that was left open in the dashboard over the update is told once, as it is saved, that the fences have been changed since the page read them. Read them again there and save.
- What a chain spends has no bound until you set one, in a flow's fences or as `plexus.chain.budget`. In a published `config/plexus.php`, add `'budget'` under `chain` to set it. How deep a chain may be is bounded as before.
- If you go back to 0.5.4 later, first take the chain budget away from every flow that has one. 0.5.4 refuses every save of such a flow's settings. See [Going back to 0.5.4](docs/reference/installation.md#going-back-to-054).

### Added

- The node `trigger.flow`, "Flow trigger" on the canvas, starts a flow when a run of the flow it names ends `done`, `failed` or `refused`. The new run is given the ended run's flow, id, status and failure, and those fields of its output that the trigger names, at most 20. The trigger takes conditions, only watches until a person turns it on, and is listed on the Triggers page with the others. The runs it starts have the `triggered_by` `flow` and the caller `flow:<slug>`. Runs that `plexus:prune` closes count as `failed`, except those of `Plexus::run()` that never waited, so the command can start runs of a flow that listens to `failed`. See [When a flow's run ends](docs/guides/triggers.md#when-a-flows-run-ends).
- The page of a run that another run started, or that started one, has the box "Its chain". It draws the chain's runs as a tree and says what the chain has spent and of which budget, "at least" so much where a model call had no price. The list of runs can be narrowed to one chain with `?chain=<run>`, the id of the run that began it. `GET api/runs/{id}` carries the same under `chain`. See [The dashboard](docs/guides/dashboard.md).
- A chain of runs can have a budget in US dollars: `chain_budget` in a flow's settings and in the form of its fences, for the chains that a run of the flow begins, and `plexus.chain.budget` for every flow that sets none. It is asked when a run is asked for that would join the chain, and again when a worker takes a queued run. A start that comes after it is spent is refused with the reason `chain_budget`. See [A chain's budget](docs/guides/fences.md#a-chains-budget).
- `GET api/flows/{slug}/returns` answers what a flow returns, read from its newest version: each path of the output with its type and the endings that give it. A node type of your own is read through its `gives()`.
- A node type's `form()` may use the kind `returns`, ticks of what another flow returns, and a `choice` may take its list from `flows`, which `GET api/registry` now gives. See [Extending](docs/reference/extending.md).

### Changed

- The sentences that name what a trigger starts at now name the end of a flow's run too, as `A version that starts at a record, an event or the end of a flow's run cannot be activated here yet: run the migrations.` and the refusal of `plexus:settings --trigger`. Code of yours that compares them needs the new words.
- The runs a flow's end asked for count among those of `triggered_by=unattended` in the list of runs, and in the number on a flow's card of runs that did not end well.

### Fixed

- A failure of the provider was counted twice by a flow's breaker when a listener of `RunWaiting` played the waiting run on inside `Plexus::run()`. It counts once.

## [0.5.4] - 2026-12-24

On the canvas a node of the package's own types has no "Other settings" box, and its settings are fields, rows and choices. A classify node's classes are rows, a model and its provider are chosen from lists, a guard's options are fields or rows, a wait is a number and a unit, and feedback goes to an agent chosen from the graph. A temperature stored on a node is sent where the model takes one, and the Settings page sets the highest temperature each model takes.

The dashboard keeps a person's unsaved edits in their browser and offers them when the page is opened again.

After updating, run `php artisan plexus:install` to copy the dashboard's new files, and `php artisan migrate`. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. If you cache your routes, run `php artisan route:cache` again too.

The migration adds one nullable column, `temperature`, to `plexus_catalog_models`, for a model's highest temperature as set on the Settings page. It is purely additive: it changes no column and no row that exists, and touches no run, thread, version or hash. Until it has run, a model's highest temperature is what `config/plexus.php` and the SDK say of it, and the Settings page refuses to set one. [Installing](docs/reference/installation.md#installing) says what to do if you roll it back.

Some of this changes what an application sees with nothing changed on its side:

- From this release the text a person types on the canvas and the forms and does not save is written to their browser's storage, in clear, and kept 30 days from its last write, where whoever uses that browser profile can read it. One change stores the whole form or graph, what was not typed among it; the Settings page stores only the values changed or set back. The dashboard removes older drafts when it is next opened. Set `config('plexus.unsaved_edits')` to false to keep nothing: only the boolean `false` does, and a published config without the key keeps edits.
- A `temperature` stored on a node or on a case set's judge was never read. From this release it is sent where the model is said to take one. For a model of Anthropic it is not sent beside a thinking that is on. Look for one in your versions and case sets before you update.
- An application that sets Anthropic's API version to `2026-10-21` or later in `config/ai.php` (the provider's `version`) must hold no `temperature`, since every model refuses one from that version, as Anthropic's model deprecations page says.
- A model's id is no longer typed on a node, also on a node type of your own whose field takes its list from `models`. A model that Settings does not list is added there first, by one whom `configurePlexus` allows.
- A key that no field describes can no longer be added to a node of the package's types in the dashboard. It is written in code or in a flow file, and the dashboard lists it under "Also stored in this node", where it can be removed.
- An option that no field describes can no longer be added to a guard or a check that has no validator.
- A key that no field describes can no longer be added to a check that says fields, or to a case set's judge, in the dashboard. The dashboard lists it under "Also stored in this check" or "Also stored in the judge", where it can be removed, and a stored one is kept.
- A route in a case's example that the rows cannot draw, as one stored as a list of texts, is shown as it is stored and changed in code. The example's end, steps and values are chosen from the nodes of the flow's newest version, and a stored name that version lacks is kept and said.
- An empty fallback can no longer be made in the dashboard. A stored one is kept.
- Classes, or a `route`, that the rows cannot draw can no longer be edited as JSON. They are shown as they are stored, and are replaced in the form or changed in code.
- On a node type of your own, a `feedback_for` follows a node given a new id only where `form()` makes it a field of the kind `node`. Held as a text, it keeps the old id.
- An agent's structured answer can no longer be edited as JSON in the dashboard. A schema the rows cannot draw is shown as it is stored, and is replaced in the rows or changed in code or in a flow file.
- A draft that reads a name a group of an agent's answer does not hold, as `nodes.pick.structured.en.subtitle`, is refused at its save in the dashboard and named by its live check, and an import notes it. Before, it was saved and read nothing. A stored version runs as it ran.

### Added

- The canvas and the forms of a time, a case, a case set, the fences, a skill, a knowledge base, a knowledge document and the settings keep edits that are not saved, offer them with "Continue" and "Discard", and show a count in the head with a list at `/unsaved`. See [The dashboard](docs/guides/dashboard.md#edits-you-have-not-saved).
- `config('plexus.unsaved_edits')`, true by default, says whether the dashboard keeps unsaved edits in the browser. See [Configuration](docs/reference/configuration.md).
- A flow's cases and the Settings page hold no box of JSON. A check's options are fields and rows, an example's end, steps and values are chosen, the judge has a model chosen among those of Settings, a value of the flow chosen for what it is shown, and rules for the outputs it is not asked about, and the two lists of addresses are rows. A case or a set saved as it was read is stored as it was.
- `AgentNode::gives()` reads an answer's schema as deep as its groups go, so a condition and a text after the node can read a value inside a group, as `structured.en.title`. See [Node types](docs/reference/node-types.md#what-a-node-gives).
- A node type's `form()` may use seven new kinds of field: `list`, `duration`, `pattern`, `node`, `port`, `group` and `rows`. A `choice` may take its list from `providers`, the providers of `config/ai.php`. When a node is given a new id, duplicated or pasted, a field of the kind `node` that names it is changed with it, inside a group and rows too. See [Extending](docs/reference/extending.md).
- `Plexus::guard()` and `Plexus::check()` take `fields` as a last, optional argument: their options, written as `form()` writes fields. A list the dashboard cannot draw is refused where it is registered, and so is a field keyed `use` or `text` on a guard, or `use` on a check, with `The fields of the guard max_length: text is a key of the guard node itself.` or `The fields of the check mentions_price: use is a key of the check itself.` `Fields::problems($fields, $whose, $taken)` says why, where `$taken` is the keys the owner holds for itself. The package's guards and checks say their fields. See [Extending](docs/reference/extending.md).
- `config('plexus.temperatures')`, the highest temperature each model takes, and `config('plexus.model_settings')`, the settings of a model beyond its effort and its temperature, which a node's form draws under "Settings of {model}". Both are empty by default. See [Configuration](docs/reference/configuration.md).
- A model node's `temperature` is sent from 0 to the highest temperature its model takes: the one set on the Settings page, else the one `plexus.temperatures` names. For a model of Anthropic the SDK's own rule decides, and sends some of them a temperature up to 1 and the others none. A value out of that range or no number is not sent, nor is one beside a thinking that is on for a model the SDK decides for, and the run goes on. A node with no `model` sends none. `AgentSpec` takes `temperature` as a last, optional argument. See [`agent`](docs/reference/node-types.md#agent).
- The Settings page sets a model's highest temperature, from 0 to 2, in the dialog of a model, and its table of models has a column of it after the prices. For a model the SDK decides for, the dialog says what the SDK sends in the field's place. See [Settings](docs/guides/settings.md).
- `GET api/settings` gives each model's row `temperature`, `temperature_by_sdk` and `temperature_here`, and a write of a model takes `temperature`, a number from 0 to 2 or null. `GET api/registry` gives `guard_details`, `providers`, `model_details`, `model_settings` and `can` beside the keys it gave. `GET api/flows/{slug}/cases` gives each check's `fields` and `validates`, and `judge_fields`.

### Changed

- Where edits are kept, leaving a page with edits unsaved asks nothing. "Cancel" on a form, and Escape in a time's dialog, ask before they discard edits. Where they are kept, "Read them again" after a save refused as stale keeps what was typed and offers it over what is read.
- Unless `plexus.unsaved_edits` is false, the dashboard's page carries one more key in its data block, `person`, a hash of the signed-in user, or one hash for everyone where the request has no user. The page is answered `Cache-Control: private, no-store` whatever the setting.
- An agent's structured answer is built as rows three levels deep, with groups, lists of groups, a sentence for each field ("Add what it is") and "One of" on texts and numbers ("Add values"). "Paste a schema" reads a JSON Schema into the rows, and keys the rows do not draw are listed under "Also stored in this answer". A field of a trigger's "Input" shows "One of" only once it holds a value, with "Add values" to open it. Nothing stored changes.
- On the canvas a node of the package's types has no "Other settings" box. A classify node's classes are a box a class, with its labels and what each means, and its route is "Leaves by the labels of", a choice among them. A label of that class renamed takes its edge along, in the same step of Undo. A model is chosen among the models of Settings, grouped by provider, with "Add a model" under it, and a provider among those of `config/ai.php`. The effort, the temperature and your application's settings of the model stand under "Settings of {model}". A guard's options are its fields, then a row for each required option no field describes, and a guard that says no fields has a row for each option. An approval's limit and a delay's wait are a number and a unit. A judge's and an approval's feedback go to an agent chosen from the graph, or to "Nobody". What a node stores that no field draws is listed under "Also stored in this node", where it can only be removed. A node type of your application keeps its "Other settings" box, or its one "Settings" box where it has no form. See [Building a flow](docs/guides/building-a-flow.md).
- The dashboard's live check asks a guard's validator, as the save does, and says `{label} does not compile` of a pattern in a node's form, or in the fields of a guard with no validator, so a sentence the save would refuse with is said while it is typed.
- The dialog that edits a model is led by `Its provider, prices and highest temperature, whether it is the default for new nodes, and whether it is turned off.`
- The palette, the canvas menu and the list of values put what a search finds in order, best match first: a name that starts with the words typed, then a word of a name that does, then a name that holds them, then a type whose line alone holds them. Matches of one rank keep their order. The canvas menu ranks its types as one list across the groups, so Enter adds the best match of all, and the list of values ranks a path by its last segment.

### Fixed

- A set whose group has no threshold can be saved from the dashboard again, without one being asked for.
- A `temperature` stored on a node or on a case set's judge was never read. It is now sent where the model takes one.
- A text with values typed in and emptied no longer writes its default into the node.
- A note typed after "Save as version" was pressed is kept for the next save while the page stays open. It was cleared as the page opened the new version.

## [0.5.3] - 2026-12-20

A flow can say what a run of it is given. Its trigger names the fields of the input, each with a type, and every start is checked by them. The dashboard asks for those fields as a form wherever an input is given: in "Run now", in a time and in a case's turn. No JSON is typed there any more.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. If you cache your routes, run `php artisan route:cache` again too. There is no migration.

A version whose trigger names no field runs as before, and none of your versions names one until you add the setting. A version whose trigger names fields refuses a start that does not fit them. `Plexus::run()` and `Plexus::queue()` then throw `InputDoesNotFit`, so if your code catches exceptions by name around them, name this one too. A map given to `Plexus::record()` now reads its values as types where it read them as names. `['a' => 'id']` throws, since `id` is no type. `['qty' => 'integer']` registered a field named `integer` and now registers `qty` as a whole number, with no error, so read such a map again. A list of names reads as before.

The dashboard's save is stricter. It refuses a draft with a setting that reads a key its node does not give, or a field the record does not have, and a `tool` node that gives an argument the tool does not name. A stored version runs as before, and none is refused until a person saves a draft made from it. An import still imports it and notes each one. A graph you draft in code with `Version::draft()` is not checked for these.

An agent whose structured answer (`output`) has a `required` that is a string, or a list that holds anything but strings, used to fail its run, and a save or an import of it answered 500. It now runs, and only the string names in `required` are required. A string `required` requires nothing. In a list, the strings stay required and the rest is left out.

### Added

- The manual, chat, schedule and webhook triggers take `input`, a list of the fields a run is given. A field has a name and a type: a text, a number, a whole number, yes or no, a list of one of these, a group of fields, or a list of groups, one level deep. It may be required, and a text may be one of up to 50 values. A list that cannot be read is refused by the dashboard's save and its live check, noted by an import, and read as none by a run. See [`trigger.manual`](docs/reference/node-types.md#triggermanual).
- Every start of such a version is checked before anything runs. A required field must be given and a given field must be of its type. A key the list does not name passes, and the run is given its input unchanged. `Plexus::run()` and `Plexus::queue()` throw `InputDoesNotFit`, with the sentences by the field's path. A webhook answers 422 `The input does not fit what the flow takes.` with its `problems`, and so does "Run now", under `input.` and the path. `plexus:run` prints the sentence and fails. A time is stored as a refused run with the new failure `input`, and its run's page says "its input did not fit".
- An evaluation checks every turn of its cases first and plays nothing where one does not fit: `2 turns do not fit the input version 3 names, so nothing is played:`, then a line for each turn. `plexus:eval` and the dashboard's dialog say it. A replay is not checked again.
- In the dashboard, "Run now", a time's form and a case's turn draw a control for each field. A time and a case follow the flow's newest version and are saved only where they fit it. A time that fits the newest version and not the active one is saved with a warning, and the dialog that activates a version names each time that is switched on and whose input it does not take. A flow that starts at a record or an event is given the form of what its trigger gives, with "Fill it from a firing" above it. A case's turn of a flow started by hand, at a time or by a webhook has "Fill it from an earlier run". Keys of a stored input that no field shows are kept and named under it.
- On the canvas the list is edited as rows. A stored list that rows cannot draw is shown as it is stored, with "Start with rows". The record trigger's and the event trigger's panels say what a run is given, with each field's type.
- `Plexus::record()` takes each field as a name or as a name with its type, and `Plexus::event()` takes `holds`, the fields its closure gives with their types. Neither enters a version. See [Triggers](docs/guides/triggers.md).
- `GET api/flows/{slug}/starts` gives what a flow's trigger caught, or its earlier runs, with each input whole, for one whom `runPlexus` or `casePlexus` allows. `GET api/flows/{slug}/event-fields/{name}` gives the names and types of the fields of the newest start of an event the flow kept, for anyone `viewPlexus` allows. The read of "Run now" carries `takes`; the reads of the times and the cases carry `takes` and `runs_now`, a time carries `misfit` and a version `times_misfit`. The registry gives each record's `typed` fields and each event's `holds`.
- A node type's `form()` may use the kind `fields`, the list a trigger's `input` holds. See [Extending](docs/reference/extending.md).
- Each node type says what its node puts out, through the new `Node::gives()`. A type of your own may override it, and one that does not is read as saying nothing. See [What a node gives](docs/reference/node-types.md#what-a-node-gives).
- A node's `form()` may also use the kinds `arguments`, `values`, `cases` and `conditions`, which the dashboard edits as rows, and a `long_text` field may carry `template` and `default`. The built-in types use them. See [Extending](docs/reference/extending.md).
- In the dashboard a setting that reads the run is a text with values. A value of the run is put in by "Insert a value" or by typing `{{`, chosen from a list of what the trigger gives, what each node before this one gives and the step before, and it stands among the words as one piece. A version stores it as the placeholder it always held, so no hash moves. A piece is drawn plain, dashed or red by its state, and a gone one is named under its field. See [Building a flow](docs/guides/building-a-flow.md).
- A tool's arguments, an output's data, a condition's cases and a record or event trigger's conditions are filled as rows. A panel that is opened and left writes nothing, and a keyed `cases` map stays a map until a case is changed. A stored setting that rows cannot draw is shown as it is stored, with "Start with rows".
- A node given a new id takes every setting that reads it along, as one edit for Undo, and the edit bar's status line says how many settings now read the new id. Nodes pasted or duplicated together read each other by their new ids.
- The dashboard's script holds an editor library, CodeMirror 6: `@codemirror/state` 6.7.6 and `@codemirror/view` 6.44.3, which bring `@marijn/find-cluster-break` 1.0.4, `style-mod` 4.1.5, `w3c-keyname` 2.2.8 and `crelt` 1.0.7, all MIT (see [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md)). The bare editor added 65,561 bytes gzipped to the script when it came in. With the editor work of this release, the dashboard's main script is 458,072 bytes gzipped, where it was 370,367 before that work began.
- The registry gives each tool's `arguments`, as its schema names them. They are `null` where the tool cannot be made here, or its schema cannot be read or names none. Each node of a graph the dashboard reads carries `gives` and `states`, the state of each path it reads. The live check of a graph also gives `cases_name`, how many of the flow's cases name each node, and `cases_judge`, the path the cases' judge is shown.

### Changed

- A case's turn may be an object without a `text`, such as the fields of a record. It must not be empty, and a `text` it has must be a string.
- "Run now" and a time no longer offer "Give a JSON object instead". A flow whose trigger names no field is given a text, as before.
- The example flow `examples/news.json` names its input: a `text`, and `items`, a list of groups of which `title` and `link` are required.
- The dashboard's save and its live check name, among a node's problems, a setting that reads a key its node does not give (`reads nodes.sort.txt, and sort gives no txt`), a field the record does not have (`reads input.fields.colour, and the record order has no field colour`) and a tool's argument the tool does not name (`lookup takes no argument named limit`). The save refuses the draft until each is mended. A reading of `last`, of a trigger that passes its input on, or of a node whose type says nothing is never refused. Nor is an argument of a tool whose schema names none. An import notes each one. See [Building a flow](docs/guides/building-a-flow.md).
- In the dashboard, a field's error is marked by a triangle before its sentence, as a node's problems are. A bare exclamation mark stood there before.

## [0.5.2] - 2026-12-15

A new page of the dashboard, Triggers, lists every trigger at a record or an event, with its mode, its last run and its runs of the last 24 hours. A queued run that loses its job to a rollback now ends at once and says why, and your checks of a flow's cases no longer keep the flow's runs waiting while they are called.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. If you cache your routes, run `php artisan route:cache` again too. There is no migration.

### Added

- The dashboard's Triggers page, after Schedules in the head, lists every flow whose active version starts at a record or an event. Each row says what the trigger listens to and its mode, the last run it asked for, and how many runs it started and how many were refused in the last 24 hours. One whom `triggerPlexus` allows turns a trigger on or off there, or sets it to watch, as on the flow's page. The page reads the list again every minute. See [The Triggers page](docs/guides/dashboard.md#the-triggers-page).
- `GET api/triggers` answers the page's list in one read, behind `viewPlexus`. It writes nothing.

### Changed

- The dashboard's head folds its nine sections behind "Menu" in a window under 1000 px. It used to fold them under 768 px. The sections get their wider room from 1280 px, where they got it from 1024 px.
- On a queue connection with `after_commit`, a run asked for inside transactions on several database connections starts after the last of them commits. It used to start once the innermost one had committed. See [Running a flow in the background](docs/guides/background-runs.md#running-a-flow-in-the-background).
- When the dashboard saves a case, when an evaluation is started there or ends, and when a version is activated, your checks (`Plexus::check()`) are no longer called inside a transaction of Plexus's own. So an event marked `ShouldDispatchAfterCommit` that a check raises there, or a start that it puts off with `DB::afterCommit()`, comes while the check is called and starts nothing. It used to come at the commit and could start a real run. See [Playing an evaluation](docs/guides/evaluating.md#playing-an-evaluation) for when the checks are still called inside one.
- A run that a rollback closes (see "Fixed") calls your listener of `RunEnded` while the rollback is under way. A record that the listener then saves on the connection that rolled back starts the flows that listen to it, as any save does. What the listener puts off with `DB::afterCommit()` is done at once when no other transaction is open.
- The dashboard's API refuses a spending limit of an evaluation that is not written as a number before it calls your checks.
- An import inside a transaction of your own holds the flow's row for update until that transaction ends, so the flow's runs and events wait until then. It used to hold the row in share mode, and they went on beside it.

### Fixed

- When a transaction on another database connection than Plexus's rolled back, a queued run could be left with no job. It stayed `queued` until it expired, after 15 minutes unless you set another time. It is now closed at once as `failed`, with the failure `queue` and the error `The run was not handed to the queue: a transaction open when it was asked for was rolled back.`, and `RunEnded` is raised for it, also to a queued listener. This holds on a queue connection with `after_commit`, and on a `database` queue whose job went into the transaction that rolled back. See [Running a flow in the background](docs/guides/background-runs.md#running-a-flow-in-the-background).
- Plexus held the row of the flow or of its version while it called the checks of the flow's cases, so a check that calls a model could make a chat or an event of that flow wait for seconds. The checks are now called before any of these rows is held: when a case is saved in the dashboard, when an evaluation is started there or ends, and when a version is activated. Inside a transaction of your own an activation still calls them while it holds the version's row, and it holds the flow's row as well, from its start until that transaction ends. See [The gate](docs/guides/evaluating.md#the-gate).
- On MariaDB and MySQL, an event that a trigger records, or keeps until its window ends, could meet an activation of the same flow in a deadlock. The event now takes its rows in the order the activation does, so one waits for the other. On PostgreSQL, an import and an activation inside a transaction of your own could meet such an event in a deadlock. They now take the flow's row first and hold it until your transaction ends.
- The dashboard was sent every value whole of the events that a watching trigger recorded, so a record with a long text made the answers for the flow's page and the canvas large. A value longer than 255 characters is now cut there and ends with `…`, and the page says so under the event. In the API each such event has the new key `cut`, and a list or an object whose JSON is longer than that comes as a text. The stored event and a run's input keep every value whole. See "What a watching trigger recorded" in [The dashboard](docs/guides/dashboard.md).
- On MySQL, the Schedules page and a flow's page no longer read every stored run to find the last run of each time. The Schedules page did so for each flow with times, every minute while it was open. MariaDB did the same where a schedule had started many of the runs. The pages show what they showed.

## [0.5.1] - 2026-12-14

A trigger at a record or an event can hold conditions, so that only some events start a run, and can make one run of the events of one record that come within a time you set. There is a third example flow, and a command that brings in every example at once.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. Then restart the queue's workers (`php artisan queue:restart`): a worker that keeps the old code starts a run for each event it hears, whatever the trigger's conditions. There is no migration. A trigger that makes one run of several events starts it only where `plexus:schedule` runs every minute, so see that your scheduler has its line before you use one ([Housekeeping](docs/reference/housekeeping.md#housekeeping)).

Plexus 0.5.0 took any key in a trigger's settings and read only those it knew. If a version you made there holds a `when` or a `coalesce_seconds` of its own in its `trigger.record` or `trigger.event`, Plexus now reads it, and a trigger that is on stays on with it. Where such a setting breaks its rules, the version can no longer be played or evaluated. "Run now" and every other run of it ends with the failure `node` and a sentence such as `Invalid graph: start: when must list one to ten conditions, or be left out`. Runs of it that wait at a node fail when they go on, so let them end before you update, and put a new version in its place. Until you do, a list of conditions with one that Plexus cannot read is met by no event. Where `when` is empty or no list, or `coalesce_seconds` is no whole number from 1 to 3600, the trigger goes on without that setting: a trigger that is on asks for a run at each event, and each of those runs fails and is stored. If you go back to 0.5.0, the two settings are not read there, and a trigger that is on starts a run for every event. Turn such a trigger off first.

### Added

- A trigger at a record or an event takes up to 10 conditions in `when`, such as `{"field": "status", "equals": "paid"}`, all of which must hold. A condition asks whether a field changed, or whether its value is, is not, or is one of those you give. An event that does not meet them starts no run, and a trigger that only watches does not record it. See [Only some events start a run](docs/guides/triggers.md#only-some-events-start-a-run).
- A trigger's `coalesce_seconds`, from 1 to 3600, makes one run of the events of one record within that many seconds. The run gets the latest event whole, and `plexus:schedule` asks for it, within a minute after the time has passed. Its key is `firing:{id}`. The command prints what it did with the events that waited, and exits 1 when one of them could not be handled. When a person turns such a trigger off, the events that wait are dropped, and when a person sets it to watch, they are recorded. See [One run for several events](docs/guides/triggers.md#one-run-for-several-events).
- `Plexus::event()` takes a closure as `subject:`, which says which events of a Laravel event belong together. `coalesce_seconds` gathers the events of one subject, and an event without one makes a run of its own. See [A record or an event that starts a flow](docs/reference/extending.md#a-record-or-an-event-that-starts-a-flow).
- A flow's page shows the trigger's conditions under "Only when" and its time under "One run for", and says how many runs wait for their time. While the trigger is on, and in the question before it is turned on, the page warns when `plexus:schedule`, which asks for those runs, has never run on this host or last ran more than three minutes ago. On the canvas the forms of both triggers have the fields "Conditions" and "One run for the events of".
- In `GET api/flows/{slug}`, `trigger.listener` also holds `when`, `coalesce`, `pending`, the number of runs that wait, and `scheduler`, when `plexus:schedule` last ran, for a trigger with a window. A version in `GET api/flows/{slug}/versions` and `GET api/versions/{id}` also says in `trigger_off` whether its activation leaves its trigger off, and in `trigger_queue` why a trigger that its activation turns on can start no run on this host.
- `examples/news.json`, an example flow that a schedule starts. It reads a news feed with `read_feed`, an agent drafts a digest, a judge checks the draft against the feed's items, and the run waits for a person's yes. It comes with its cases, and its schedule is off until you switch it on. See [Waiting for a person or a time](docs/guides/waiting.md#the-two-nodes).
- `php artisan plexus:examples` brings in every example flow the package ships and activates the one that calls no model. A flow that is already there is left as it is. The README's quick start uses it.

### Fixed

- When an activation turns a trigger on and the host's queue would play the run inside the request, the dashboard's dialog, the canvas and `php artisan plexus:activate` now say that the trigger cannot start a run on this host. They used to say that it starts runs from then on. The trigger is on all the same, so it starts runs once the queue is mended.
- On the canvas, a version whose own trigger was turned off before now has "Off at once." beside its trigger, since the trigger stays off when the version is activated. It used to say "Watches first."
- The form of a case asks what the person answers at the `approval` nodes of the newest version too, so a case can have its answers before that version is evaluated. It used to show the nodes of the active version alone, and none when no version was active.

## [0.5.0] - 2026-12-14

Events start flows: a record of your application or a Laravel event can now start a run. A new trigger only watches until a person turns it on, and a chain of runs that start one another may be 5 deep unless you set another bound.

If your application requires `^0.4`, update with `composer require neuromomentum/plexus:^0.5`, since `composer update` does not bring 0.5.0. After updating, run `php artisan plexus:install` to copy the dashboard's new files, and `php artisan migrate`, at a quiet hour where `plexus_runs` holds many runs. Then restart the queue's workers (`php artisan queue:restart`), since a worker keeps the code it started with. If you cache your routes, run `php artisan route:cache` again too. [Updating to 0.5.0](docs/reference/installation.md#updating-to-050) has the steps in order.

The migration makes two tables, `plexus_listeners` and `plexus_firings`, and adds one nullable column with an index, `chain_run_id`, to `plexus_runs`. It changes no column and no row that exists. Until it has run, runs play as before: a run that another run starts stores no starter and meets no bound, and a version that starts at a record or an event cannot be activated. The refusal inside an evaluation, below, does not wait for the migration. While the migration runs, PostgreSQL holds every read and write of `plexus_runs`, and SQLite every write to the database. MariaDB and MySQL go on writing runs while the index is built, but adding the column and building the index each wait for the transactions open on the table, and every read and write of it waits behind them. The foreign keys of the two new tables lock `plexus_flows` and `plexus_versions` too. [Installing](docs/reference/installation.md#installing) says more of the locks, and what to do if you roll the migration back.

### Added

- A flow can start when a record is created, updated or deleted, or when a Laravel event is raised. A record is an Eloquent model. Your code names it with `Plexus::record()`, or an event with `Plexus::event()`, together with the fields that may go into a run, and a version starts at the node `trigger.record` or `trigger.event`. The run is asked for on the queue, after the commit. See [Triggers](docs/guides/triggers.md).
- A new trigger only watches. It keeps the newest 100 events with the input a run would have had, counts them all, and starts nothing until a person turns it on, on the flow's page or with `php artisan plexus:settings <flow> --trigger=on`. A trigger that is on goes back to watching when a new version changes it, when your code gives a record another class, other fields or another `version`, or when it gives an event another `version`. An event is compared by that `version` alone, so change it whenever you change the event's class or closure.
- A flow's page shows what its trigger listens to and whether it is on, off or only watching. A person whom `triggerPlexus` allows sets the mode there. "Turn on" asks first, and says how many runs the trigger would have started while it watched. While it watches, the page lists the five newest events it recorded, and "Show 20 more" adds older ones. Everyone who may view the dashboard sees the values of their fields, decrypted where your model casts them as `encrypted`. See "A trigger's mode" in [The dashboard](docs/guides/dashboard.md).
- The canvas offers a "Record trigger" and an "Event trigger". Their forms let you choose among the records or the events your code has named, and a record's form shows the fields that may go into a run. A line beside the trigger says what it listens to and its mode.
- The runs list can be filtered by `record` and `event`. Its last choice, "schedule, webhook, record or event", takes in both, and so does the count on a flow's card of the runs that did not end well. The reason of a run refused for the depth of its chain reads "the chain of runs reached its depth".
- The setting `trigger` of a flow keeps its trigger's mode: `on`, `off` or `trial`, which is watching only. It changes with no new version, and the history of the flow's settings says each change in words. A flow file carries the mode, so a flow imported with its trigger on can start runs as soon as its version is activated. See [The flow file format](docs/reference/flow-file.md#the-flow-file-format).
- `Plexus::withoutTriggers()` runs a closure in which no record and no event starts a flow, for an import or a seeder that touches many rows.
- `plexus:prune` also deletes the events that a watching trigger recorded longer ago than `retention_days`.
- A run that another run started stores its starter in `origin_run_id`, its depth in `origin_depth` and the first run of its chain in `chain_run_id`. A run that no run started, such as a user's chat turn, stores null, 0 and null. See [What a run records](docs/reference/run-records.md#what-a-run-records).
- `Plexus::evaluating()` tells your tool whether an evaluation is playing the run that called it, so that the tool can leave out a mail or answer from a fixture. It is true in a check of a case too.
- `GET api/flows/{slug}` answers with the trigger under `trigger.listener`, `GET api/flows/{slug}/firings` with what it recorded, and `PUT api/flows/{slug}/trigger` sets its mode, under `triggerPlexus`. `GET api/runs` takes `triggered_by=record` and `triggered_by=event`. A version in `GET api/flows/{slug}/versions` and `GET api/versions/{id}` says in `trigger_on` whether its activation turns its trigger on, and `GET api/registry` lists the `records` your code has named, with their fields, and the `events`.

### Changed

- A person whom the gate `triggerPlexus` allows could set a flow's times and make its webhook's tokens, and can now turn on a trigger at a record or an event too. Its events then start runs, which may be paid for. Two other gates reach such a trigger too: one whom `activatePlexus` allows turns it on by going back to a version whose trigger was turned on before, and one whom `editPlexus` allows can import a new flow whose file says `on`, which starts runs once its version is activated. Look at who has these gates before you update. See [Who may open it](docs/guides/dashboard.md#who-may-open-it).
- Activating a version can now start runs at once, and they may be paid for. A flow keeps the mode a person last set, with the trigger it was set for. So when you go back to a version whose trigger was turned on, it is on again at once, unless another trigger of the flow has been given a mode since or your code no longer gives the record or the event as it did when that version was made. Where the activation turns the trigger on, the dashboard's dialog, the canvas beside that version's trigger and `php artisan plexus:activate` all say so. To have it start nothing at first, turn off the trigger of the version you leave before you go back. If that version starts at anything but a record or an event, save the flow's settings from a file that leaves out `trigger`, which sets the trigger to watching, or turn it off right after you activate, though runs may start in between. See [When it watches again](docs/guides/triggers.md#when-it-watches-again).
- A run that your code asks for with `Plexus::run()` or `Plexus::queue()` while another run is being played, as a tool does, or in a listener of that run's `RunEnded` or `RunWaiting`, now belongs to that run's chain. The first run of a chain is at depth 0 and each other run is one deeper than its starter. A run that would be deeper than 5 is refused with the reason `chain`: it comes back unsaved, with the status `refused`. One that a trigger asks for is stored, at most one for each flow, reason and minute. If your runs start one another deeper than that, set `'chain' => ['max_depth' => 10]` in `config/plexus.php`, with a number up to 20. One run may still start as many runs as it did. See [A tool that starts a flow](docs/reference/extending.md#a-tool-that-starts-a-flow).
- While an evaluation plays a run, or a check of a case (`Plexus::check()`) is called, `Plexus::run()` and `Plexus::queue()` start nothing and answer a refused run with the reason `evaluating`. Such a call used to start a real run, which could spend money. A record saved or an event raised meanwhile starts no flow either. An event marked `ShouldDispatchAfterCommit` is an exception, since Laravel raises it at the commit: when that comes after the run was played or the check has answered, the event is heard and may start a real run. See [Playing an evaluation](docs/guides/evaluating.md#playing-an-evaluation).
- If a tool of yours uses the answer of the flow it starts, its evaluation may now go differently. Let the tool ask `Plexus::evaluating()` and answer from a fixture there.
- A check of yours that asks another flow for its verdict gets the refused run wherever it is called, also when a case set is read, tried or saved. Let the check call the model or your own code itself. A check that judges by the output of the refused run may miss or pass for the wrong reason, so look at the run's `status`.
- A run's `triggered_by` can be `record` or `event`, and a refused run's `failure` can be `chain` or `evaluating`. Let these words through where your code reads them.
- If your application checks a flow's settings with `Plexus::settingsCheck()`, the check is now called when a trigger's mode is set too, and may be given the key `trigger`. A check that refuses keys it does not know would refuse the mode: let `trigger` pass. See [A host's check](docs/guides/fences.md#a-hosts-check).
- Plexus 0.4.3 and older refuse settings and a flow file that hold `trigger`, so a flow whose trigger was given a mode cannot be imported there from its file. If you go back to 0.4.3 with such a flow, every save of its settings is refused there, also of its fences and its times, until you replace the settings with a file that leaves out `trigger`.
- On the canvas the second line beside a schedule's or a webhook's trigger is a little smaller, the size at which its link also fits beside the two new triggers.

### Fixed

- When you deleted a time or a webhook's token in the dashboard, the page said so while the question still stood over it, so a screen reader may not have read it out. It is now said once the question has closed.
- When the browser's history took you straight from one flow's page to another's, an open question to delete a time or a token stayed open over the new page, and the page could say there what was done to the times and tokens of the flow you had left. The question now closes, and nothing is said there of the other flow's times and tokens.

## [0.4.3] - 2026-12-13

The Schedules page keeps its table in a narrower window and says more plainly what is wrong with a time, and a time that this host cannot read can be switched off.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. There is no migration.

### Changed

- A time that this host cannot read can now be switched off, on the Schedules page and on its flow's page. Until now you could only edit or delete it. The setting `schedules` also takes a `timezone` or a `cron` that cannot be read while the time is off, from `plexus:settings` and from a flow file too. Switching it on is refused until both keep the setting's rules. While two times of one flow are on and break those rules, the dashboard can change neither, and only `plexus:settings` can. Plexus 0.4.2 and older refuse settings and a flow file that hold a time they cannot read, even one that is off. If your application checks the settings itself, its check may now be given such a time, and `new DateTimeZone()` throws for a timezone PHP does not know: see [A host's check](docs/guides/fences.md#a-hosts-check).
- In a window of about 950 to 1160 px the times on the Schedules page stay in a table, with the three buttons of each time in a menu behind one, "⋯". They used to turn into cards there.
- In a window of about 675 to 950 px the cards stand two beside each other. A card now always shows the time's cron expression.
- The Schedules page has clearer words. A missed time reads "A time came and started no run: 12 Dec 2026, 20:30." The reason a last run failed or was refused follows the run's date. A time that is on and cannot be read says only "None" for its next time, since the reason stands beside it. A line under the list says how it is ordered.
- On both pages, the sentence of a time that is on and cannot be read now ends "Edit it or switch it off." When the time is off or asleep it still ends "Edit it or delete it."
- The dashboard says "its budget was spent" of a run that a budget refused, on every page that gives the reason. It used to say "the budget".
- The form of a time, on the Schedules page and on a flow's page, has larger fields and text, and "Save the time" is a red button.

### Fixed

- Switching a time off in the dashboard no longer changes the numbers in its input. A whole number above 2^53 was rounded, and `1.0` was stored as `1`.
- On the Schedules page, when the window's width changed enough to turn the table into cards or back while a time was being switched on or off, the keyboard focus was left on the list. It now goes back to that time.
- In WebKit, the engine Safari uses, the next Tab skipped a list when a wider window had turned its rows into a table while the keyboard focus was in them. It now goes into the table.

## [0.4.2] - 2026-12-13

The dashboard fits a phone. Its sections fold into a menu, and the lists that had to be scrolled sideways are shown as rows.

After updating, run `php artisan plexus:install` to copy the dashboard's new files. There is no migration.

### Changed

- Under 768 px the dashboard's head is one row: the brand, the count of the runs that wait for a person and a "Menu" button that opens the sections. If you name a way back (`back` in `config/plexus.php`), it is the last row of the open menu.
- In a narrow window these are rows in place of a table scrolled sideways: the runs (under 1280 px), the evaluations, a flow's latest runs, the comparison of two versions (all under 768 px) and an evaluation's gate (where its box is too narrow for the table). Nothing a table says is left out.

### Fixed

- In the models on the Settings page, the times on the Schedules page, a flow's conversations and a flow's cases, the keyboard focus was lost when the window's width changed enough to turn the table into rows or back. The list now takes the focus.

## [0.4.1] - 2026-12-13

The dashboard has a Schedules page: the times of every flow in one list, and whether the scheduler that starts them runs.

After updating, run `php artisan plexus:install` and `php artisan migrate`. The first copies the dashboard's new files. The second makes one small table, `plexus_ticks`, and alters none. Until it has run, the page says that it cannot tell when the scheduler last ran. Everything else works, and `plexus:schedule` runs as before. If you cache your routes, run `php artisan route:cache` again too. [Updating to 0.4.1](docs/reference/installation.md#updating-to-041) says what to do if you roll the migration back.

### Added

- A Schedules page, after Runs in the dashboard's head. It lists the times of every flow with when each runs, its next time and its last run. Everyone who may view the dashboard can read it. A person whom `triggerPlexus` allows can also add, edit, switch and delete times there. A time that sleeps is still changed on its flow's page. See [The Schedules page](docs/guides/dashboard.md#the-schedules-page).
- The page says when the scheduler last ran, and warns when that was more than three minutes ago. A flow's page can only say that a time came and started no run.
- `plexus:schedule` records when it last started. If the record cannot be written, the fault is reported and the command goes on as before, with the same exit code.
- `GET api/schedules` answers with what the page shows, under `viewPlexus`.

### Changed

- A flow's page has new words for a time that sleeps: "Version 1 of this flow does not start at a schedule trigger, so this time starts nothing." It used to say that the flow holds a time that does not run, and how its active version is started.
- A time this host cannot read now says what is wrong with it, as in "This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or delete it." It used to say only that the time cannot be read and never runs.
- After a save, a switch or a delete, the buttons of the times on a flow's page do nothing until the page has read the times again.
- The dashboard's head has eight sections. On a phone they stand three to a row.

### Fixed

- On a flow's page, when two people changed the same flow's times, one could save over the other's change with no refusal. This happened when the form was opened while the page was still reading the times again, for example by pressing "Cancel" and then "Edit" right after a refused save. The form now saves from the times the page had when it opened, so such a save is refused. A delete could also take away a time that the other person had just changed, when the page read the times again while it asked you to confirm. Now such a delete is refused too, and the page shows the times as they are.
- On a flow's page, a refused switch or delete of a time was still said after a time had been saved. The message now goes when you save.

## [0.4.0] - 2026-12-12

A flow can now stop to wait for a person's yes or no, or for a time, and go on later.

### Before you update

1. This update can start runs that cost money. If `PLEXUS_QUEUE_CONNECTION` is set but empty, `false` or `0`, or you route Plexus's jobs with Laravel 13's queue routes, take away the schedules and the webhook tokens you do not want started: ones that were refused until now may start.
2. After updating, run `php artisan plexus:install` and `php artisan migrate`, at a quiet hour. The migration changes `plexus_runs`, the table every run writes to.
3. Define the gate `approvePlexus` if people are to answer or stop waiting runs from the dashboard. Until you do, nobody can outside the `local` environment.
4. Let the new status `waiting` through where your code reads a run's status. Code that retries every run that is not `done` would otherwise start, and pay for, a second run while the first still waits.

[Updating to 0.4.0](docs/reference/installation.md#updating-to-040) has the details, what the migration locks on each database, and how to roll it back.

### Added

- A run can wait at a node and go on later, on the queue. `Plexus::run()` returns such a run with the status `waiting`, before it has ended. This needs `plexus:schedule` every minute and a queue that a worker plays. See [Waiting for a person or a time](docs/guides/waiting.md).
- Two nodes wait. `approval` shows a person a text and waits up to 30 days for a yes or a no; a no needs a note, and can send the run back to be done again. `delay` waits a set time, from 1 minute to 30 days.
- A flow with a chat trigger cannot hold a node that waits: saving, importing or activating it is refused.
- `Plexus::waiting()` lists the open waits, `Plexus::answer()` answers one and `Plexus::stop()` stops a waiting run. The first answer or stop wins. A different answer after it throws `NeuroMomentum\Plexus\Exceptions\WaitAnswered`; a late stop throws either that or `InvalidArgumentException`, so catch both. See [Background runs](docs/guides/background-runs.md#running-a-flow-in-the-background).
- Plexus can mail a wait to the people who should answer. Nobody is mailed until you fill `waits.to` (`PLEXUS_WAITS_TO`, or the Settings page). The mail carries the text shown to the person, so read [Telling someone](docs/guides/waiting.md#telling-someone) first.
- The event `NeuroMomentum\Plexus\Events\RunWaiting` is raised each time a run starts to wait.
- A case of an evaluation can say what the person answers at each approval, in its key `approvals`. The evaluation takes the answers from there and never waits. See [The case set](docs/guides/evaluating.md#the-case-set).
- A node type of your own can wait: implement `NeuroMomentum\Plexus\Nodes\Waits` and its `resume()`. See [Extending](docs/reference/extending.md#extending).

### Changed

- A run's `status` can be `waiting`, and a failed run's `failure` can be `stopped`. After a wait the fences are asked again, and a run they refuse ends `failed`, with `unpriced`, `resting` or `budget`.
- `RunEnded` is now also raised for a run that ends after a wait, even one played by `Plexus::run()`, and for a run that is stopped.
- `plexus:schedule` also wakes the runs whose wait has ended, and exits 1 when it cannot. If your flows wait, run it every minute even without a schedule. See [Housekeeping](docs/reference/housekeeping.md).
- `plexus:run` says when a run waits, and succeeds.
- `plexus:prune` never closes or deletes a run that waits. A run stopped after a wait is kept until `retention_days` after its stop.
- A flow's budget now counts each step's cost to the day and the month the step started in. It used to count a run's whole cost to the day the run started, so a run that crosses midnight is now split between the two days. See [Budget](docs/guides/fences.md#budget).
- An empty `PLEXUS_QUEUE_CONNECTION`, or one set to `false` or `0`, now means your application's default queue connection everywhere. It used to mean that for a queued run alone, and the rest were refused.
- Where `PLEXUS_QUEUE_CONNECTION` is null and a Laravel 13 queue route names a connection for a job of Plexus, Plexus now asks that connection whether a worker plays the job. It used to ask the default one. A route to `sync` is now refused; the job used to play inside the request or the scheduler.
- A node type of your own named `approval` or `delay`, registered without a version, now gets version 1. The versions of your flows that use it then say "A component this version uses has changed since it was made." The active version goes on running. See [what to do](docs/reference/installation.md#a-node-type-of-your-own-named-approval-or-delay).

### Dashboard

- The page of a run that waits shows what it waits for, and a person whom `approvePlexus` allows answers or stops it there. See [In the dashboard](docs/guides/waiting.md#in-the-dashboard).
- The top of every page says how many runs wait for a person. A card in the corner tells those who may answer when a new one starts to wait.
- Each visible tab reads that count about every 30 seconds, whether or not a flow waits. The reads show in your access logs and keep a session with a sliding lifetime alive. If you rely on an idle sign-out, set an absolute limit too.
- The runs list can be filtered by Waiting, and a flow's card counts its waiting runs.
- The canvas has both nodes under "People and time", the form of a case asks "What the person answers", and the Settings page has the field "A wait for a person is mailed to".
- On a phone, a run's page shows how each step was left and its time without scrolling. The step's panel says its type and its cost.
- Fixed: a node you were dragging on the canvas could jump back, and lose its move, when the check of the graph answered before you let it go.
- Fixed: on a touch screen, the canvas could go on moving by itself after the node you were dragging was taken away.
- The API lists what waits (`GET api/waits`), answers a wait (`POST api/waits/{id}/answer`) and stops a waiting run (`POST api/runs/{id}/stop`). `GET api/runs` takes `status=waiting`, and the answers about runs and flows have new fields. See [What waits](docs/guides/dashboard.md#what-waits).

### Documentation

- A new guide, [Waiting for a person or a time](docs/guides/waiting.md).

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

[Unreleased]: https://github.com/neuromomentum-ai/plexus/compare/v0.7.2...HEAD
[0.7.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.7.2
[0.7.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.7.1
[0.7.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.7.0
[0.6.5]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.5
[0.6.4]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.4
[0.6.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.3
[0.6.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.2
[0.6.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.1
[0.6.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.0
[0.5.9]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.9
[0.5.8]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.8
[0.5.7]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.7
[0.5.6]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.6
[0.5.5]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.5
[0.5.4]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.4
[0.5.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.3
[0.5.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.2
[0.5.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.1
[0.5.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.0
[0.4.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.4.3
[0.4.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.4.2
[0.4.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.4.1
[0.4.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.4.0
[0.3.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.3
[0.3.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.2
[0.3.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.1
[0.3.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.0
