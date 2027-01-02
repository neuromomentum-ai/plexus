# Fences

This page describes the fences that stand in front of a run: locks, rate limits, a day and a month budget, a breaker, a check of the host's own, and the history of a flow's settings. It is for the developer who limits what a flow may do and the person who changes those limits.

![The fences form of a flow in the dashboard: three rate limits, each with its name, what it counts by, the tag of the runs it counts, the most it allows and the hours it counts over, and at the form's right its last changes.](../images/fences.png)

## Fences

A flow has settings, kept apart from its versions: they are operations, not behaviour, so they are in no hash and changing them makes no version. They are an object, and every key is optional: `limits`, `budget`, `chain_budget` (see [A chain's budget](#a-chains-budget)), `breaker`, `time_limit` (seconds a run triggered through a thread may take, each turn an evaluation plays, a run that a flow calls, and a queued run's deadline: see [Evaluating a flow](evaluating.md) and [Running a flow in the background](background-runs.md#running-a-flow-in-the-background)), `schedules` (the times that start the flow, which is no fence: see [Schedules](schedules.md); the dashboard writes it in a form of its own, see [Setting a flow's times](dashboard.md), while `limits`, `budget`, `chain_budget`, `breaker`, `time_limit` and `refused` are saved together, see [A flow's fences](dashboard.md)), `refused` (the words a refused run answers with, by reason), `trigger` (whether a trigger on a record, an event, the end of a flow's run or a mail starts runs, which is no fence: see [Triggers](triggers.md) and [The flow file format](../reference/flow-file.md#the-flow-file-format)) and `tool` (the flow's offer as a tool to outside agents, which is no fence and which a flow file does not carry: see [Outside agents](outside-agents.md)). Read and replace them with `plexus:settings <flow> [file]`; the file format carries them as `flow.settings`, and an import applies them only when it makes the flow. Settings written from PHP (`$flow->update(['settings' => ...])` in a seeder, say) are checked when the flow is saved, by the same rules: a fault throws `InvalidSettings`, whose `problems()` names each one, and nothing is stored. `null` settings are allowed and mean none.

The dashboard's form of the fences keeps what you have not saved in the browser (see [Edits you have not saved](dashboard.md#edits-you-have-not-saved)).

The fences are the rate limits, the budget and the breaker. `Plexus::run()` asks them before it starts a run, and `Plexus::queue()` when a run is asked for, as do a webhook's address, the address of outside agents and a trigger that is on (a queued run is asked again as it starts, see [Running a flow in the background](background-runs.md#running-a-flow-in-the-background)). This is the complete shape; leave out what the flow does not need:

<!-- settings: example -->
```json
{
  "limits": [
    {"name": "per address", "by": "caller", "max": 10, "per_hours": 24},
    {"name": "drafts per conversation", "by": "thread", "tag": "draft", "max": 3, "per_hours": 24}
  ],
  "budget": {"day": 1.0, "month": 10.0, "currency": "EUR", "usd_rate": 0.92},
  "chain_budget": 0.5,
  "breaker": {"failures": 5, "window_minutes": 5, "rest_minutes": 10},
  "time_limit": 30,
  "schedules": [
    {"name": "monday-morning", "cron": "0 8 * * 1", "timezone": "Europe/Vilnius", "input": {"text": "Summarise last week."}, "on": true}
  ],
  "refused": {
    "rate": "You have asked a lot today. Please try again tomorrow.",
    "budget": "We have reached today's limit. Please come back tomorrow.",
    "resting": "We are having trouble right now. Please try again in a few minutes.",
    "unpriced": "This flow is not set up to run."
  },
  "trigger": {"listens": "9f2c4b7a1e6d8035c4a7f19b2e5d6c8a0b3f7e1d4c9a6b2580e3d7f1a4c6b92e", "mode": "on"},
  "tool": {"name": "morning_stories", "text": "Tells the morning news.", "since": "2026-12-30T08:00:00Z", "by": null}
}
```

Save it as `settings.json` and apply it with `php artisan plexus:settings decide settings.json`. A file whose shape is wrong is refused with every fault printed.

Plexus makes the mark in `trigger.listens`, and the one above is only an example. To keep a trigger's mode when you replace the settings, copy `trigger` whole from what `php artisan plexus:settings decide` prints. Without it the trigger goes back to watching, and `php artisan plexus:settings <flow> --trigger=on` turns it on again. The same holds for `tool`: copy it whole too, since a file without it ends the offer.

### A refused run

The fences are checked in a fixed order, and the first to refuse gives the reason: `unpriced`, `resting`, `budget`, `rate`. A refused run makes no model call and stores no run, and nothing is counted, by a limit or the breaker, for it; on a thread it stores one entry in `plexus_thread_entries`, of the kind `refused`: what was asked and the words of the flow's refusal, as the run answered them (what was asked is the `text` of the input, null when it has none), and in `data` the `reason`, `period`, `caller` and `tag`, each null when there is none. What was asked is kept up to 4,000 characters, and a longer text is cut to them, with its full length in characters noted in the entry's data as `asked_cut`; a text of 4,000 characters or fewer is kept whole and has no `asked_cut`. A run asked for with no thread leaves nothing at all. The entry is no message, so a later turn's agent is not sent it; it is part of the thread's record (see [A thread's entries and its record](../reference/extending.md#a-threads-entries-and-its-record)). When the entry cannot be written, the error is reported with `report()` and the refusal is returned all the same. `Plexus::run()` returns an unsaved `Run` (it has no id, and `exists` is false) with status `refused`, the reason in `failure`, and the words `refused.<reason>` of the flow's settings as `output['text']`, or an empty text when the settings give none for that reason; `Plexus::queue()` does the same, and queues nothing. It does not throw. A run that is refused when it is asked for is therefore not in `plexus_runs`: to see how often it happens, count what `Plexus::run()` and `Plexus::queue()` returned, or, for a run asked on a thread, the `refused` entries of its threads (the dashboard does, see [Its conversations](dashboard.md)). Four exceptions. A queued run is asked again when a job takes it, and one that the fences or its chain's budget refuse then has its row already, so it is stored with status `refused`, the reason in `failure` and the words as `output['text']`. And a run a schedule asks for and a fence refuses is stored too, `refused` with its reason and the flow's words, since the time that asked for it is to be found (see [Schedules](schedules.md)). So is a schedule's time that comes while the run before it has not ended, with the reason `overlap`, which is no fence's and has no words in `refused`. And a run that a trigger asks for is stored when a fence, or the depth or the budget of its chain, refuses it, at most one for each flow, reason and minute (see [Triggers](triggers.md#the-fences-and-the-chain)). And a run that a node of another flow calls is stored each time it is refused (see [A call from a flow](#a-call-from-a-flow)). A run a webhook asks for and a fence refuses is no exception: nothing is stored, and the refusal is answered, with its reason and the flow's words, as a 429 or a 503 (see [Webhooks](webhooks.md)). The same holds for a call of an outside agent, which is told the flow's words as an error (see [What the agent is told](outside-agents.md#what-the-agent-is-told)).

Four refusals come before any fence is asked. The first is of a run asked for while an evaluation plays a run or a check of a case is called, with the reason `evaluating` (see [Playing an evaluation](evaluating.md#playing-an-evaluation)). The second is of a run that would be deeper in its chain than `plexus.chain.max_depth` allows, with the reason `chain` (see [A tool that starts a flow](../reference/extending.md#a-tool-that-starts-a-flow)). The third is of a run that would join a chain that has spent its budget, with the reason `chain_budget` (see [A chain's budget](#a-chains-budget)). The fourth is of a time, or of a call from another flow, whose input does not fit the fields the flow's trigger names, with the reason `input` (see [Schedules](schedules.md) and [`subflow`](../reference/node-types.md#subflow)). From your own code such an input is no refusal: `Plexus::run()` and `Plexus::queue()` throw `InputDoesNotFit`. Their `output['text']` is a sentence of the package's own, and the flow's `refused` takes no words for them. On a thread a `chain` or a `chain_budget` refusal leaves the entry that a fence's refusal leaves, and an `evaluating` refusal leaves none.

A mail that is refused as it is handed over is answered with the refused run, and its key stays free, so your code can hand it over again later. All the mails that one flow refuses for one reason in one minute are answered with the same stored run (see [When a mail arrives](triggers.md#when-a-mail-arrives)).

An evaluation is not asked: it plays a flow through the interpreter directly, so no fence refuses it, and its runs are counted by none of them (see [Evaluating a flow](evaluating.md)). The flows that the evaluated version calls are played by the same rule: their fences are not asked. The depth and the budget of the chain still bound these calls.

### A call from a flow

A [`subflow`](../reference/node-types.md#subflow) node asks the fences of the called flow, as any start of that flow does. The calling flow's own were asked when its run started. What the called run spends counts to the called flow's budget, and how it ends counts for the called flow's breaker.

The called run's caller is `flow:<slug>`, the slug of the flow that calls. A limit `by: caller` on the called flow therefore counts each calling flow apart. A run that a flow trigger starts at the end of that same flow has the same caller, so the limit counts the two together.

The called run also joins the chain of the run that calls it. `plexus.chain.max_depth` bounds how deep the calls may go, and a budget of the chain counts what both runs spend (see [A chain's budget](#a-chains-budget)). Both bounds are asked before the fences.

A refused call plays nothing and is stored, with the status `refused` and its reason in `failure`. The calling run goes on by the node's port `refused`.

### Asking before a run

`Plexus::admission($flow, $thread = null, $caller = null, $tag = null, $version = null)` asks the flow's fences what a run of that thread, caller and tag would be told now, without starting one. It takes the same thread, caller, tag and version as `Plexus::run()`, in this order (`admission($flow, $thread, $caller, $tag, $version)`), and no input; name them (`caller: 'user-42'`) rather than count the commas. It throws what `run()` throws before a run starts: `UnknownFlow`, `NoActiveVersion` (without a version it asks of the flow's active one) and `NotOfThisFlow`. It returns a `NeuroMomentum\Plexus\Fences\Admission` with five properties, which `toArray()` gives as an array of those keys for a host that answers it as JSON: `admitted` (a bool), `reason` (`unpriced`, `resting`, `budget` or `rate`, null when admitted), `period`, `text` (the words `refused.<reason>` of the flow's settings, empty when admitted or when the settings give none) and `limits`.

The verdict is `Fences::check()`'s, the same that a run is refused by, so `reason` and `text` are what `Plexus::run()` would return for it, and a host that binds its own `Fences` is heard here too. `Plexus::admission()` reads the flow's fences alone: it does not say that the bound on a chain of runs, a chain's budget, an evaluation that is playing a run or a check of a case that is being called would refuse the start. The `period` is `day` or `month` when the reason is `budget`, whichever of the two refused first, and null for every other reason and for an admission. It does not say how much of the budget is left, nor when a rest ends.

`limits` has one entry for each limit of the flow, in the order of the settings, whether or not it would hold this run, each with the keys `name`, `by`, `tag` (null for a limit with none), `max`, `per_hours`, `used`, `left` and `applies`. `used` is the runs the limit counts for this caller or thread, by the count a limit refuses by (see [Rate limits](#rate-limits)), and `left` is `max` less `used`, and never below 0. They are null when the run has no one the limit counts by: no caller for a limit `by: caller`, no thread for a limit `by: thread`. A host that has no thread yet passes null (`Plexus::thread()` makes the thread when there is none) and shows a thread limit's `max`. `applies` says whether the limit would hold this run: its `tag` is none or the one asked, and the run has someone it counts by. A limit of the tag `draft` is listed with its counts when the question is about an untagged run, with `applies` false.

<!-- sample: admission-from-php -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;

// A flow whose limits are `asks` (by caller, 3 an hour) and `drafts` (by thread, tag `draft`, 2 an hour),
// asked of an untagged run of a caller who has had one run this hour.
$thread = Plexus::thread('decide', 'user-42');
$admission = Plexus::admission('decide', $thread, 'user-42');

$admitted = $admission->admitted;   // true
$text = $admission->text;           // '': the flow's words for a refusal, none when admitted

$asks = $admission->limits[0];
$asks['used'];                      // 1
$left = $asks['left'];              // 2
$asks['applies'];                   // true

$drafts = $admission->limits[1];
$drafts['left'];                    // 2, counted all the same
$drafts['applies'];                 // false: this run has no tag `draft`
```

Asking stores nothing, takes no lock, touches no thread and tells the breaker nothing, and it holds no slot. The verdict and the counts are two reads, and a run stored between them can make them differ by one. A run asked for a moment later is asked again, under the flow's lock when it has a limit, and that answer is the one that holds.

### A run that goes on

A failed run that is sent on (see [A failed run goes on](background-runs.md#a-failed-run-goes-on)) is asked the four fences again at the press, for its own caller, thread and tag, and its chain's budget. A refusal there writes nothing. Its job asks the chain's budget and the three fences of the flow again as it takes the run, and a run they refuse ends `failed`, with the fence's reason as its `failure`, its state kept. A stopped run is asked nothing as it goes back to wait; the fences are asked when it is taken on, as after any wait.

### A draft's run

A version that is not the active one can be run from the editor (see [Running a version from the editor](dashboard.md)). The fences are asked for such a run as for "Run now", so a flow that rests or has spent its budget refuses it too. Its cost counts in the day's and the month's spend, and a limit counts the run. The breaker does not count it, so a draft whose provider fails does not rest the flow.

### Rate limits

`limits` is a list. Each limit counts the flow's runs started within the last `per_hours`, by `caller` or by `thread`:

- those that are `done`;
- those that wait at a node (`waiting`) for an answer, a time or a run they called, while their start is within the last `per_hours`: one that started longer ago holds no slot, though it still waits;
- those still `running` that started, or were taken on after a wait or sent on, within the last `abandoned_minutes`: a run in flight is being paid for, and one whose start and taking on were both that long ago or more is taken for dead and holds no slot.

It refuses a run, reason `rate`, once `max` are counted. The `caller` is the string given to `Plexus::run()`, and callers (and a limit's `tag`) are compared as the database compares them: under MySQL's and MariaDB's usual collations, which ignore case and trailing blanks, `Ann` and `ann` are one caller, while SQLite counts them apart. Pass a caller in the form you mean to count by; a run with no caller is not limited by a `caller` limit, and one with no thread is not limited by a `thread` limit. A queued run that waits on the queue counts as a running one does, from the time it was asked for (its `started_at` while it waits) until the minutes it may wait have passed (`plexus.queued.expire_minutes`, see [Running a flow in the background](background-runs.md#running-a-flow-in-the-background)): one that expired and was never closed holds no slot. A run that `Plexus::queue()` stores is on no thread, so a `thread` limit does not count it. A run that is sent on still counts by its `started_at`: one that started longer ago than a limit's `per_hours` holds no slot of it, so several old runs sent on at once can pass a limit that would refuse as many new ones, while one that started within them takes its slot again. A schedule's run has the caller `schedule:<name>`, so a limit `by: caller` counts each entry of the schedules apart (see [Schedules](schedules.md)). A hook's run has the caller `hook:<name>`, the name of the token, so a limit `by: caller` counts each token apart (see [Webhooks](webhooks.md)). A run a person asks for by "Run now" has the caller `dashboard:<name>`, and a draft's run from the editor `editor:<name>`, so such a limit counts one person's two kinds of run apart. An outside agent's run has the caller `agent:<name>`, the name of its token, and is counted the same way (see [Outside agents](outside-agents.md)). A trigger's run has the caller `record:<name>` or `event:<name>`, the name your code gave the record or the event, so a limit `by: caller` counts all the records of one name together (see [Triggers](triggers.md#the-fences-and-the-chain)). A flow trigger's run has the caller `flow:<name>`, the slug of the flow whose run ended. A mail trigger's run has the caller `mailbox:<name>`, the name your code gave the mailbox, so a limit `by: caller` counts all the mails of one mailbox together. A called run has the same caller, with the slug of the flow that calls (see [A call from a flow](#a-call-from-a-flow)).

A limit with a `tag` counts only runs of that tag, and speaks only of runs of that tag: a run with another tag, or with none, is not held back by it, however many runs of the tag are counted. A limit with no `tag` counts the runs of every tag and none. A failed or refused run is never counted, and neither is an evaluation's.

A run of a flow with a limit is counted and stored under a lock of the flow (`Fences::admit()`): the fences are asked and the run's row is stored while the lock is held, and it is let go once the row is stored, before anything is played, so of runs asked for at once each counts those stored before it, and a limit holds to the run. A queued run's row is stored the same way, and a flow with no limit takes no lock, since nothing else a run is asked counts runs being stored. The lock is the database's own and needs no table: `GET_LOCK` on MariaDB and MySQL, on PostgreSQL an advisory lock held by a transaction (`pg_advisory_xact_lock`, in a transaction the call opens, which nests in one of your own), none on SQLite, which has one writer. On MariaDB and MySQL a lock not had within 5 seconds is reported (to Laravel's `report()`) and the run goes on without it, as runs went before; so is a lock whose statement throws, and so is a release that throws, which changes no answer. The wait counts against the flow's `time_limit`: a chat's deadline is reckoned before the lock is asked. On PostgreSQL the wait has no bound of 5 seconds: it waits as a row lock does. A run that a trigger asks for at a saved record, an event or the end of a flow's run waits one second at most, on PostgreSQL too, since the code that saved the record or played the run waits with it; then the fault is reported and the run goes on without the lock. A mail's run waits as one of `Plexus::queue()` does. The count is read from the write connection. Ask for runs outside a transaction of your own: a run asked for inside one is committed with it, so it counts for others only once that transaction commits; on MariaDB, MySQL and SQLite the count reads that transaction's snapshot, so runs others stored after its first read are not counted; and on PostgreSQL the lock is held until your transaction commits. A limit counts the runs that still exist, so with `retention_days` shorter than a limit's window the runs that `plexus:prune` deleted are no longer counted.

### Budget

`budget` caps what a flow spends in a calendar day and a calendar month, both in UTC whatever the application's time zone: the day starts at midnight UTC and the month on its first day at midnight UTC. `day` and `month` are in `currency` (a label for you), and `usd_rate` is how many units of that currency one US dollar buys: the only conversion Plexus makes is multiplying the dollars spent by `usd_rate`, a rate you supply and keep up to date.

Spending is counted from the steps' `cost_usd`, in US dollars, of the runs of this flow, and converted by `usd_rate`. A run is refused, reason `budget`, once the day's or the month's spend times `usd_rate` is at or above its limit.

A run's cost is not counted whole to one day: each step counts to the day and the month it started in (UTC).

- A run that crosses midnight counts each side to its own day.
- A run that waits and goes on days later counts each step it takes after the wait to the day that step started.
- The step of the node it waited at started before the wait, so what that node spends as it goes on (its `resume()`) counts to the day its step started. No node type Plexus brings spends there.
- A queued run has spent nothing while it waits on the queue, so one asked for before midnight and played after it still spends in the new day.
- A run that goes on counts each new step to the day that step started.

So that it reads the runs' index, each count looks only at the runs that started, or were taken on after a wait or a going on, at most 24 hours before its day or its month began. A play that goes on for more than 24 hours without a wait may therefore not be counted whole. The day's count leaves out the steps it takes in a day that began more than 24 hours after it started (or was taken on), and the month's count leaves out those it takes in a month that began so.

A run that died while `running` still counts what its steps spent; an evaluation's runs are never counted.

A flow with a budget also needs every price known. A run is refused, reason `unpriced`, when a node of the graph calls a model that has no price (set on the Settings page, in `config('plexus.prices')` or in the catalog Plexus brings: see [What a run records](../reference/run-records.md#what-a-run-records)), or names no model at all. A stored graph that no longer validates here (a node type the host stopped registering) is not refused by this fence: the run fails on it, failure `node`, and is stored, as it is without a budget. A model call that answers with an id that has no price fails the run, failure `node`, with `A model call could not be priced: <id>.`, so nothing goes on with uncounted spend. That step, and any failed step whose usage could not be priced (a call that named no model, say), has a null `cost_usd` and is not in the spend. Nor is the step of a node type of your own that calls a model before its wait and again after it, when either call has no price. The spend is therefore what was priced, and a lower bound of what the provider billed. A period whose steps hold one with a model and no cost is marked as such (`partial`, in the fences' `spend` and in Run now's `spent`), and the dashboard says its sum as "at least" it. A model call that ended in an error (failure `provider`) is stored with the model the node named, or with an empty one when it named none (which a flow without a budget allows), so it is marked when that model has no price, and always when it named none. A step with no model call has no model and is not marked: a node that calls no model, a call refused for `size` before it was sent, and a node that threw an error of its own rather than a failed call's (failure `node`). Without a budget a model without a price is only a null `cost_usd`.

A tool can count as a price a call, which is set for it on the page Tools. The price is added to the cost of the step that called the tool, and to its run's, also when the tool threw or the model failed after the call, so the budgets of a flow and of a chain hold for it. A call that was not made, because the tool's limit was reached or because an evaluation answered in its place, costs nothing. A step whose model has no price keeps a null `cost_usd`, whatever its tools count as. A job that is killed writes no cost to the step it was in, neither its model's nor its tools'.

No lock helps the budget: a step's cost is written only when its model call returns, so a run being played has spent nothing the count can see. Every run already in flight when the limit is reached is let through and counted afterwards, and a budget can be passed by what all the runs in flight at that moment cost, chats and queued runs alike. A limit (see [Rate limits](#rate-limits)) bounds how many those can be. A budget does not stop a run that has started, however much it ends up costing.

### A chain's budget

A run that another run started belongs to its chain (see [A tool that starts a flow](../reference/extending.md#a-tool-that-starts-a-flow)). A flow's `chain_budget` is what a run of it and every run it starts, directly or through other runs, may spend together, the first run included. It is a number above 0 in US dollars, as a run's cost is kept, whatever currency the flow's `budget` is in.

A flow that sets none has the application's default, `plexus.chain.budget` (see [Configuration](../reference/configuration.md)). That is `null` as shipped, which is no chain budget. The budget of a chain is the one of the flow of its first run. Where that run is no longer stored, the application's default alone bounds the chain.

The sum is the cost in US dollars of the first run and of every run in its chain, as the rows hold it. A run that is being played holds what it had spent by its last wait or its last call of a flow, and no cost when it has had neither. One that waits holds what it spent before the wait. A run that was killed while it played, or that `plexus:prune` or the queue closed as abandoned, keeps the cost it held at that moment, and what it spent after that is not in the sum. A model call with no price adds nothing to it, and the page of a run in the chain then says "at least" before the sum. A flow's `budget` refuses a run whose model has no price (see [Budget](#budget)). A chain budget does not.

The budget is asked twice. It is asked first when a run is asked for that would join the chain, before any fence is asked. `Plexus::run()`, `Plexus::queue()`, a trigger that is on and a `subflow` node all ask it. A run that no run started begins a chain of its own and is asked nothing. It is asked again when a worker takes a queued run from the queue, so a run queued before anything was spent is refused where the chain has spent its budget by then. A run that is being played is not cut, and a run that waited is not asked again when it goes on.

No lock helps here either: a run's cost is written when it ends, when it stops to wait and just before a node of it calls another flow, so of a run being played the sum sees at most what it had spent by its last wait or its last call of a flow. Every run of the chain in flight when the budget is reached is let through and counted afterwards, and the budget can be passed by what all of them cost. With as many workers as queued runs, all of them can be taken before any holds a cost, and all of them play. A limit of a flow (see [Rate limits](#rate-limits)) bounds how many runs of one caller or thread are done or under way within its hours; a run that failed is not counted, so another may start in its place. The limit leaves a run with no one to count alone, such as one that a tool queues with no caller.

A start that is refused has the reason `chain_budget`, and its `output['text']` is a sentence of the package's own, which the flow's `refused` takes no words for: "The chain this run would join may spend 0.50 USD and has spent 0.51 USD. The bound is the chain budget of the flow {slug}." Where the budget is the application's default, the sentence ends "The bound is plexus.chain.budget." From `Plexus::run()` and `Plexus::queue()` the refused run comes back unsaved, and on a thread it leaves a `refused` entry. One that a trigger asked for is stored, at most one for each flow, reason and minute. A refused call from a flow is stored each time, and a queued run refused as a worker takes it is stored `refused` in its row.

The save of the fences in the dashboard treats this key differently from the others. A body that leaves `chain_budget` out keeps the stored sum, and `"chain_budget": null` takes it away.

### Breaker

`breaker` rests a flow that keeps failing: `failures` runs in which the provider failed (failure `provider`) within `window_minutes` rest the flow for `rest_minutes`. While it rests every run is refused, reason `resting`, and no model call is made. When the rest ends the count starts again. A run counts, once at each ending, when it failed with `provider`, or when it was played to its end, done or failed, and one of its steps failed with `provider` and was left by its port `error` less than `window_minutes` before that end. A step whose failure ended its item in a loop that skips a failed item is such a step. It also counts when a step failed with `provider` and was to be tried again, and the run's limit of steps or of time ended the run before the next try. A try that another try followed does not count by itself, so a run whose later try passed does not count for it. Any other run, one that failed another way (`structure`, `size`, `node`, `limit`) among them, neither counts nor resets the count: the count ends only when its failures leave the window or a rest ends. A run that finishes during a rest adds nothing and does not extend it. Of a run that went on, only the steps after it last went on are looked at, so a provider that fails again is counted again, and a failure counted before is not. A refused run never ran and is not reported to the breaker, and neither is an evaluation's, a draft's from the editor or that of a run such a draft called. A run that is stopped while it waits, closed as abandoned or given up by the queue, or refused as it goes on is not reported either, whatever its steps did.

What it does not guarantee. The count is one small entry per flow in the application's cache. Where the cache's store can lock (the `array`, `redis`, `database`, `file` and `memcached` stores can), a failure is counted under a lock of the flow; where it cannot, or the lock is not had within 5 seconds, or the lock fails otherwise (a `database` store with no `cache_locks` table, say: that is passed to Laravel's `report()` and the failure is still counted), two failures that land at the same moment may count as one, so the flow may need more than `failures` failures to rest. Under the lock a failure counted from an older read never erases a rest that was set since; without it, a rest set in the very narrow window between the count's last read and its write can still be erased, and a failure that reaches the threshold from an older read may start a fresh rest over a running one, which extends it. Runs already in flight when the rest begins are not stopped. A cache that is cleared forgets the count and the rest, and a store that processes do not share (the `array` store) gives each process a breaker of its own. A cache that throws, when the breaker reads it before a run or writes a failure after one, is passed to Laravel's `report()` and the run goes on as if the flow were not resting: the breaker fails open, while the budget and the limits, which read the database, still hold, and a finished run is always returned. A flow without a `breaker` has none.

### A host's check

The package's rules say what a flow's settings may look like; they cannot say what your application needs of them. A host adds a check of its own with `Plexus::settingsCheck()`. It is given the whole of the settings about to be stored (null read as `[]`) and the flow being saved, and answers a list of sentences: empty when it has nothing against them. This one keeps the `assistant` flow from being left with no limit that counts its question runs:

<!-- sample: settings-check -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;
use NeuroMomentum\Plexus\Models\Flow;

Plexus::settingsCheck(function (array $settings, Flow $flow): array {
    if ($flow->slug !== 'assistant') {
        return [];
    }

    // A limit with no tag counts every run, the question runs too.
    foreach ($settings['limits'] ?? [] as $limit) {
        if (! isset($limit['tag']) || $limit['tag'] === 'question') {
            return [];
        }
    }

    return ['The assistant needs a limit that counts its question runs.'];
});
```

Register a check once, in a service provider's `boot()`: every call adds one, and all are asked, in the order they were added, so a check registered twice runs twice. The check is asked whenever a flow's settings change and the package's own rules found nothing wrong with them: for a flow being made, settings that are neither null nor empty; for one that exists, settings that differ from the stored ones (the same settings written again, in another key order, are no change). That covers `plexus:settings`, the dashboard's writes (the fences, the times and a trigger's mode), an import that makes a flow and a host's own `$flow->update()` alike, so the console and a seeder cannot step around what the browser cannot. A write that goes around the `Flow` model (`DB::table()`, a query's `update()`) or saves without its events (`saveQuietly()`) asks no check, neither the package's rules nor the host's, and records no change. A flow made empty (the dashboard's "New flow") is not asked. Any sentence refuses the save by throwing `HostRefusedSettings`, a subclass of `InvalidSettings` whose `problems()` lists the sentences, and nothing is stored.

What a check is given:

- The check is always given a flow whose `slug` is set, even at an import that makes the flow, where it is a flow of the file's slug that is not stored yet. So a check may hold for one flow only, as the sample does, by its slug; it has no `id` to go by then, and for a flow that is stored `$flow->getOriginal('settings')` holds the settings before.
- A check should read its `$settings` argument, not `$flow->settings`: they are the same at a save, and they differ at an import's validation, where the flow is a new one that holds none.

What a check should know:

- It runs inside the save's transaction, and on the writes of the times, of the fences and of a trigger's mode while the flow's row is held for update: keep it quick, and make no call that waits on a network. An import's first ask, at its validation, is outside any transaction; only the ask at the flow's save is inside one.
- A check that throws is not caught: its exception goes out of the save, and nothing is stored. A check that answers anything but an array of strings is an `\UnexpectedValueException` that says what it answered, and nothing is stored either. A check that refuses every save locks the flow's settings, its times, its fences and its trigger's mode too, in the browser and the console alike, until the check is changed.
- The settings may hold `trigger`, the mode of the flow's trigger (see [Triggers](triggers.md#a-new-trigger-only-watches)), and the check is asked when that mode is set. A check that refuses keys it does not know would refuse the mode.
- A time that is off may hold a `timezone` or a `cron` that this host cannot read (see [Schedules](schedules.md)), and `new DateTimeZone()` throws for such a timezone. A check that reads the times should skip those whose `on` is false, or catch what is thrown. Those that are on have kept the package's own rules by the time a check is asked.
- An import that makes a flow asks the check twice: in its validation, before anything is written, and again at the flow's save, so that a check that lets the first through and refuses the second still stops the import. An import that does not make the flow stores no settings and asks nothing.

Where each path says it:

- `plexus:settings` prints the sentences as it prints the package's own faults, and fails. `Flow::settingsProblems()` stays the package's rules alone.
- The fences' save answers 422 `The application refused these fences.`, the times' save 422 `The application refused these times.` and the save of a trigger's mode 422 `The application refused this mode.`, each with `problems: {application: [...]}`; the dashboard shows the sentences above the form's fields, and the box of times says them after "The application refused these times." when a switch or a delete is refused. Those of a mode are said after "The application refused this mode.", in the question before a trigger is turned on or in the box.
- An import, from the dashboard or `plexus:import`, adds the sentences to its own problems as `flow.settings: <sentence>`, and writes nothing.

### The settings' history

Every change of a flow's settings saved through the `Flow` model is recorded in `plexus_settings_changes` (a write around it, such as `DB::table()`, a query's `update()` or `saveQuietly()`, records nothing): one row with the settings before (null for a flow just made) and after, when it was made, by whom and how. A save that writes the same settings records nothing. A row says `via`:

- `dashboard`: a write of the dashboard that may save a flow (the times, the trigger's mode, the fences, the offer to outside agents, "New flow" and an import). `actor` is the name `Plexus::actor()` gives (see [Who may open it](dashboard.md#who-may-open-it)), cut to at most 191 characters, or null when nobody is named.
- `console`: `plexus:settings` and `plexus:import`. `actor` is null.
- `code`: everything else, such as a host's seeder, its own `update()`, a job or a test. `actor` is null.

Whether the process runs in the console is not the test: a worker, the scheduler and a test run there too. The mark is held for the length of the save and is put back after it, even when it throws.

A change is kept as long as its flow: `plexus:prune` leaves it, and it goes only with the flow it belongs to. A save whose settings are dirty runs in a transaction, which nests as a savepoint in one already open, and the row is written inside it: the settings and their record are stored together or not at all, on every path, and a row that cannot be written fails the save it belongs to. Everyone who may view reads the history, on the flow's page and at `/flows/{slug}/settings-changes` (see [A flow's fences](dashboard.md)). Undoing a change from it is not offered: a reader copies the old value back by hand.

The settings are stored as JSON that keeps what was written. A whole number written `1.0` is stored `1.0`, and an empty `budget`, `breaker` or `refused`, an empty entry of `limits` or of `schedules`, an empty `input` of a time and settings with no key at all are stored as `{}`, in the `settings` column of the flow and in the `before` and `after` of each change; `limits` and `schedules` themselves are lists, and an empty one is stored `[]`; an empty object nested inside a filled `input` is stored `[]`. PHP reads them as it always did: `{}` is an empty array, and no hash moves. A stored row changes only at its next save that changes its settings, and there is no migration and no command. A number given over a stored number of the same value in the other type (`10` over `10.0`, or the reverse) is a change: the row is written, one change is recorded and the host's check is asked. A whole float (`30.0`) for a setting that must be an integer is refused by every way of writing, a save through the model included, with the check's own sentence, and nothing is stored. On MySQL's own JSON type that change is stored only in a later second than the row's last write (see [Requirements and install](../reference/installation.md#requirements-and-install)). A flow's cases and the history of their changes, an evaluation's gate, comparison and results, the catalog's prices, and the options and the history of their changes are kept the same way. A version keeps its empty maps the same way, and a whole float's fraction only in its layout and in its mark (see [The flow file](../reference/flow-file.md)). Runs, steps, the calls of tools, messages, threads and entries are kept the same way (see [What a run records](../reference/run-records.md#what-a-run-records)).
