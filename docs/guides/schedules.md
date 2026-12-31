# Schedules

This page describes how a flow is started by the clock: the `schedules` setting, the command that the host's scheduler runs each minute, and what a schedule's run is. It is for the developer who wants a flow to run at set times.

![The box How this flow is started on a flow's page, by a schedule: two times, each in words with its timezone, whether it is on, its last run and its next time, and buttons to edit, switch and delete it.](../images/schedules.png)

## Schedules

A flow can be started by a clock. Its settings hold `schedules`, a list of entries, each with a name, a cron expression, a timezone, an input and a switch. The host's scheduler runs `php artisan plexus:schedule` every minute, and for each entry that is due in that minute the command asks for a queued run of the flow's active version, as `Plexus::queue()` does (see [Running a flow in the background](background-runs.md#running-a-flow-in-the-background)). It needs a scheduler that is running, a queue and a worker for it (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)), and the migration `2026_12_04_000001_add_queued_at_and_request_key_to_plexus_runs`.

**When a schedule fires.** A flow's schedules fire only while its active version starts at `trigger.schedule`: the one trigger its graph holds is of that type. Held by a flow whose active version starts elsewhere (or whose graph names no trigger the application registers), they are kept, asleep, and the command says so for each entry that is due (see "What the command prints"). A flow with no active version starts nothing. Nothing else is tightened: code (`Plexus::run()`, `Plexus::queue()`), the console and `plexus:run` play any flow whatever its trigger, as before, and so does a node of another flow that calls it (see [A flow that calls a flow](building-a-flow.md#a-flow-that-calls-a-flow)). Changing a flow to start at a schedule is a new version, evaluated and activated like any other.

**The setting.** `schedules` is a key of a flow's settings (see [Fences](fences.md)), a list of at most fifty entries. Each entry holds exactly these five keys, and is checked where the settings are checked, so a fault is named by its place (`settings.schedules.0.cron must be five fields with one space between them, at most 100 characters`) and nothing is stored:

<!-- settings: schedules -->
```json
{
  "schedules": [
    {"name": "monday-morning", "cron": "0 8 * * 1", "timezone": "Europe/Vilnius", "input": {"text": "Summarise last week."}, "on": true},
    {"name": "poll", "cron": "*/15 * * * *", "timezone": "UTC", "input": {}, "on": false}
  ]
}
```

- `name` is 1 to 64 letters, digits, `-` and `_`, and each name of a flow is its own. Two names that differ only by the case of their letters are one name and are refused, since the caller and the key of a run are compared as the database compares them, which on MySQL and MariaDB ignores case (see [The key](background-runs.md#running-a-flow-in-the-background)): a flow must read the same on every database. `a-b` and `a_b` are two names.
- `cron` is five fields with one space between them, at most 100 characters, that the cron library (`dragonmantank/cron-expression`) accepts. A macro such as `@daily` is one field and is refused, and so is a sixth. Nothing finer than a minute is asked for. An expression that is sound and never due, such as `0 0 31 2 *`, is kept and never fires.
- `timezone` is an identifier of PHP's own list (`DateTimeZone::listIdentifiers()`, written as listed: `Europe/Vilnius`, `UTC`), never an offset, which has no summer time. It is always stored and never implied, so a change of the application's own timezone moves no entry. If a later PHP drops an identifier an entry was stored with, the entry goes on firing, but while it is on the flow's settings cannot be saved or imported whole until the timezone is renamed or the entry is switched off, since settings are replaced and checked whole.
- `input` is an object, the run's input. `{}` is an input like another, and it is stored as `{}` and written back as `{}`; an empty object nested inside a filled input is stored as `[]` and comes out of an export and of `plexus:settings` as `[]`, as a run's input does (see [The flow file format](../reference/flow-file.md#the-flow-file-format)). Where the flow's trigger names fields, each time's input is checked by them (see "An input that does not fit" below).
- `on` is `true` or `false`. The rules above for `cron` and `timezone` hold for an entry that is on. One that is off starts nothing, so the command does not read its `cron` and `timezone`: each may be any UTF-8 text of at most 100 characters, and the entry cannot be switched on until both keep those rules. The dashboard asks more of a time typed there (see [Setting a flow's times](dashboard.md)).

Settings change at once, with no version and no evaluation (see [Fences](fences.md)). A flow file carries `schedules` with the rest of `flow.settings`, an import takes them only when it makes the flow, and a flow just imported has no active version, so an import alone starts nothing. The dashboard shows a flow's times, each in words with its last run and its next time, on the flow's page and beside the trigger on the canvas (see [How a flow is started](dashboard.md)), and one whom `triggerPlexus` allows adds, edits, switches and deletes them there, on a flow whose active version starts at a schedule trigger (see [Setting a flow's times](dashboard.md)). The Schedules page lists the times of every flow, and they are set there too (see [The Schedules page](dashboard.md#the-schedules-page)). A save from the dashboard changes the `schedules` key and nothing else of the flow's settings, and no version; a time the dashboard did not change is stored as it was, a number written `1.0` in its input kept, and so is the input of a time it only switched off; a time edited in its form or switched on is stored as the browser sends it, `1.0` as `1`. `php artisan plexus:settings <flow> <file>` and a flow file change them as before, and are the way to change the times of a flow whose active version starts elsewhere.

The dashboard's dialog of a time keeps what you have not saved in the browser (see [Edits you have not saved](dashboard.md#edits-you-have-not-saved)).

**The scheduler's line.** The tick is one line of the host's `routes/console.php`, `Schedule::command('plexus:schedule')->everyMinute();`, the first of the host's lines for Plexus (the sample in [Housekeeping](../reference/housekeeping.md#housekeeping) holds it with the other two). It comes first and runs in the foreground. The framework reckons which events are due once a minute and runs them one after another in the order they were defined, and `plexus:schedule` reads the minute it runs in, so behind a command that takes a minute it would read the next minute and lose the one it was meant for. `runInBackground()` does not mend that: it only helps the commands before it. It needs neither `withoutOverlapping()` nor `onOneServer()`: the key of a minute (below) is what makes a second tick, or a second scheduler, start nothing.

**What is lost, and what is skipped.** A minute in which the command did not run is lost: the scheduler was stopped, the application was in maintenance mode, or a tick came into the next minute. Nothing is caught up when it runs again. An entry is skipped when it is off, when its flow is asleep (above), and in a minute that already holds its run.

**What a schedule's run is.** A queued run, so everything said of one in [Running a flow in the background](background-runs.md#running-a-flow-in-the-background) holds: it is a row stored `queued`, a worker plays it on the runs' queue, it expires after `expire_minutes` when no worker takes it (which is why Monday's 08:00 run is not played at three in the afternoon after a worker was down), the fences that speak of the flow are asked a second time when the job takes it, it has the flow's deadline, and it raises `RunEnded`. Its `triggered_by` is `schedule`, its `caller` is `schedule:<name>` (so a limit `by: caller` counts each entry apart, see [Rate limits](fences.md#rate-limits)), its `input` is the entry's, and its version is the one active when it was asked for. Its key is `schedule:<name>:<the minute on the entry's own clock>`, as `schedule:monday-morning:2026-12-07T08:00`. The key is held by the unique index of [The key](background-runs.md#running-a-flow-in-the-background), so the same minute asked twice, by a second tick or by a second server, is one run. A key is at most 96 characters.

The key tells a minute by the entry's own clock, as cron does. When the hours field of the expression names hours (a number, a list or a range: `30 3 * * *`, `0 3,4 * * *`), the key is the local minute alone. When the hours field is `*` or begins with `*/` (`0 * * * *`, `*/5 * * * *`, `0 */2 * * *`), the key also carries the entry's offset at that instant: `schedule:poll:2026-10-25T03:30+03:00`.

**The two days the clocks change.** The cron library decides when an entry is due, in the entry's timezone, and the command asks the entry's own clock too. Vilnius in 2026 is the example, and both days were tested on `dragonmantank/cron-expression` 3.6.1.

- On 29 March 03:00 becomes 04:00. An entry inside the hour that is skipped runs once, an hour late by the wall clock: `30 3 * * *` runs at 04:30 summer time.
- On 25 October 04:00 becomes 03:00, and the hour from 03:00 to 04:00 comes twice. An entry that names an hour runs once, in the first pass: `30 3 * * *` runs at 03:30 summer time, and the second 03:30 finds the first one's key and starts nothing. An entry of the hour after the repeated one (`30 4 * * *`) runs once too, at its 04:30, though the library alone would call it due at 03:30 of the second pass as well. An entry of every hour or finer, one whose hours field is `*` or `*/n`, goes straight through both passes, as cron does: `0 * * * *` runs at both 03:00s, each under a key of its own offset.

Where the clocks go forward by other than one hour (Lord Howe Island by half an hour, Troll by two), the library does not call an entry inside the skipped time due at all, so it does not run that day: put an entry that must run every day outside the hours that change, or in UTC.

On the other days of the year the minute is one run. On a host whose own timezone changes its clocks, in the repeated hour a dead run may hold its entry up to an hour longer than its minutes, as it holds a limit (see [Expiry](background-runs.md#running-a-flow-in-the-background)).

**An overlap.** A time that comes while the entry's earlier run has not ended is stored as a refused run, `status` `refused`, `failure` `overlap`, with the same `triggered_by`, `caller`, key and input as a run that was asked for, and not played. It has no words: `settings.refused` has no such reason, and its `output['text']` is empty. A run's page in the dashboard heads it `Refused: the run before it had not ended (overlap)`. An earlier run is one of the same entry (the same flow and the same `schedule:<name>`). It is `queued` and has not expired, or it is `running` and started, or was taken on after a wait or sent on, within `abandoned_minutes`. So a time can be refused this way after an earlier run of the entry was sent on (see [A failed run goes on](background-runs.md#a-failed-run-goes-on)). A stopped run that went back to wait holds no time back. A run that expired on the queue holds nothing, as it holds no slot of a limit, and neither does one whose start and `resumed_at` were both `abandoned_minutes` ago or more. The holder of the minute is looked for first, so a second tick of the minute is told of the first one's run and never takes it for an earlier run of the entry.

**A refusal of a fence.** A fence's refusal of a run a schedule asks for (the four reasons of [A refused run](fences.md#a-refused-run)) is stored too, `refused`, the reason in `failure` and the flow's words in `output['text']`, where `Plexus::queue()` would return the refused run unsaved: nobody holds the returned run of a schedule, and somebody is to find what became of the time. Each stored refusal, an overlap too, raises `RunEnded`. A stored refusal holds its minute's key, so the same minute is not asked again.

**An input that does not fit.** A flow's trigger may name the fields a run is given (see [What a run is given](../reference/node-types.md#triggermanual)). A time is then checked against the fields of the version it would run, after the holder of its minute and an overlap are looked for and before any fence is asked. Where its input does not fit, the time is stored as a refused run: `status` `refused`, `failure` `input`, with the same `triggered_by`, `caller`, key and input as a run that was asked for. Nothing is played and nothing is spent. Its `output['text']` names the time, the version and each problem: `The time morning gave an input that version 2 does not take: order is required. Nothing was played and nothing was spent.` The flow's `settings.refused` gives no words for it. A run's page in the dashboard heads it `Refused: its input did not fit (input)`. It raises `RunEnded` and holds its minute's key, as a fence's refusal does. Each later time is refused the same way until the time's input or the active version changes. The dashboard says so earlier: a time's form opens with each problem under its field, and the dialog that activates a version names each time whose input that version does not take (see [Setting a flow's times](dashboard.md)).

**Money.** A scheduled run is inside the flow's own budget, limits and breaker, and outside any ceiling of your own that a host keeps for chats, since nothing of the host asks. With fifty entries a flow and an expression as tight as every minute, a schedule can start a run a minute for each of them, and the flow's budget is the fence to set before a schedule is switched on (see [Budget](fences.md#budget)).

**A queue that would play the run inside the scheduler.** On a connection whose driver plays a job in the process that hands it over (`sync`), or drops it (`null`), or plays it in the web process (`deferred`, `background`), or that is not configured, the command starts nothing: it prints `Nothing was started: the queue would play a run inside the scheduler. Set a queue connection a worker plays.` and fails. It asks this only when an entry of a flow that is awake is due. A host with the tick in its scheduler, nothing due and nothing that waits to hand over is told nothing. A wait closed or answered on such a queue is not handed over either. The tick prints `Left {n} wait(s) unsent: the queue would play a run inside the scheduler. Set a queue connection a worker plays.` and fails each minute until a queue a worker plays is set, even when no schedule is due. The scheduler plays nothing; it asks, and a worker plays.

**What the command prints.** One line for each entry that was due, or one about the minute. After these comes a line for each thing it did with the runs that wait, only when there was one. The quoted lines are the words of the command, with `{run}`, `{flow}` (the slug), `{schedule}` (the entry's name), `{n}` (a count) and `{error}` (the class of the exception, then the first line of its message, cut at 200 characters) in place of what varies:

- `Asked for run {run} of {flow} for the schedule {schedule}.` The run was asked for and queued.
- `Run {run} of {flow} already holds this minute of the schedule {schedule}.` A run of this minute exists: a second tick, or a second scheduler.
- `Stored run {run} of {flow} as refused ({reason}) for the schedule {schedule}.` The reason is `overlap`, `input` or a fence's.
- `Left the schedule {schedule} of {flow} asleep: its active version does not start at a schedule trigger.`
- `Nothing was started: the queue would play a run inside the scheduler. Set a queue connection a worker plays.`
- `The schedule {schedule} of {flow} failed: {error}` An entry that could not be read or started, such as an expression the library no longer accepts, a timezone PHP no longer lists, or a queue that threw. The exception is passed to Laravel's `report()` and the command goes on with the next entry and the next flow.
- `The schedules of {flow} could not be read: {error}` A flow whose `schedules` are not a list.
- `No schedule was due.` Printed when no entry was due in the minute and nothing failed.
- `Closed {n} wait(s) whose time had passed.` Waits whose limit or time came. Each is closed, `none` for a person's and `passed` for a time, and its run is handed to the queue to go on. A wait for a called run that has ended is closed here too, `ended`, when the end of that run did not close it.
- `Handed {n} wait(s) to the queue again.` Answered waits whose run still waits. No job took them within `plexus.queued.expire_minutes` of being handed over, or they were never handed over.
- `Left {n} wait(s) unsent: the queue would play a run inside the scheduler. Set a queue connection a worker plays.` Waits closed or answered that could not be handed over, for the reason above. A later tick hands them over once a queue a worker plays is set.
- `The waits could not be swept: {error}` The exception is passed to Laravel's `report()`. A wait that could not be closed or handed over costs that wait alone: the others are swept, and every exception is reported. The line is printed once and names the first. A wait closed and not handed over is handed over at a later tick.

After these it prints lines for the events that a trigger has gathered for a time. [The console](../reference/console.md) quotes them in the row of `plexus:schedule`. The last lines are of the failed runs that were held for an hour and are now mailed, and [Housekeeping](../reference/housekeeping.md) lists them.

An entry is named in a line by its name when that name is one the setting would take, and otherwise by `#` and its zero-based place in the list (`The schedule #0 of decide failed: …`). An entry that is on and whose expression or timezone can no longer be read is printed, reported and fails the command in every minute, not only the minutes it would have been due, until it is mended, switched off or deleted.

The exit code is 0. It is 1 only when something that was due could not be started (a queue that would play a run inside the scheduler, or the fault of an entry or of a flow), when a wait could not be handed over, when gathered events were left waiting, when the waits or the gathered events could not be swept, or when the mail of held failures could not be sent. The waits are swept after the schedules, the gathered events after the waits and the held mails last, whatever those before them did. A stored refusal and an asleep flow are no failure. The framework's scheduler reports a foreground command that exits non-zero as an exception, `Scheduled command […] failed with exit code [1].`, each minute it happens; on a host with no error reporter that is a line in the scheduler's log and tells nobody. The dashboard says the two things it can read of a schedule that cannot start: a queue that would play a run inside the scheduler, and an entry whose expression or timezone this host cannot read (see [How a flow is started](dashboard.md)).

**Whether the scheduler runs.** `php artisan plexus:schedule` records when it last started, in the table `plexus_ticks`. It does so at the start of the tick, before it reads any flow. The dashboard's Schedules page says when that was and warns when it was more than three minutes ago (see [The Schedules page](dashboard.md#the-schedules-page)), so you can see that the scheduler has stopped even when no time has been missed. A record that cannot be written is passed to Laravel's `report()`, and changes neither the lines nor the exit code. Until the migration `2026_12_12_000001_create_plexus_ticks` has run, the command records nothing and works as before, and the page says `This page cannot say when the scheduler last ran.`

Some faults the dashboard does not show, or shows late:

- A tick that starts and then fails is recorded like one that ends well. The page tells two such faults, the queue's and that of an entry that cannot be read. When something else fails at an entry's minute, such as the database, the page says that the time came and started no run. The reason is in the scheduler's log and in what your application reports.
- A fault in waking the runs that wait is not on the Schedules page. The page of such a run says how long ago it should have gone on (see [What waits](dashboard.md#what-waits)).
- A flow whose stored `schedules` are not a list, which only a write past the check can leave, shows no time on the Schedules page. The command names the flow each minute, if it has an active version.
- The note of a time that came and started no run (see [How a flow is started](dashboard.md)) has limits of its own. It comes more than two minutes after the time, and any save of the flow after a missed time hides it until the next one. After a queue problem is fixed it may tell an older time, and on the flow's page blame the scheduler. An entry with no run at all whose flow was last changed longer ago than `retention_days` (a positive whole number; anything else keeps every run) says nothing, as a pruned run cannot be told from none.

**Telling someone of a run that did not end well.** With an address in `failures.to`, Plexus mails it when a scheduled run fails (see [A mail when a run fails](background-runs.md#a-mail-when-a-run-fails)). A refused run is not mailed. To tell of those too, or some other way, use the event. Plexus raises `RunEnded` at each ending of a scheduled run's row (see [The event](background-runs.md)). A listener can tell someone; this one mails when a scheduled run failed or was refused:

<!-- sample: scheduled-run-unwell -->
```php
<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use NeuroMomentum\Plexus\Events\RunEnded;

Event::listen(function (RunEnded $event) {
    $run = $event->run;

    if ($run->triggered_by === 'schedule' && in_array($run->status, ['failed', 'refused'], true)) {
        $why = $run->error ?? $run->output['text'] ?? '';

        Mail::raw("Run {$run->getKey()} ({$run->caller}) ended {$run->status} ({$run->failure}): {$why}",
            fn ($message) => $message->to('ops@example.com')->subject('A scheduled run did not end well'));
    }
});
```

With an address in `failures.to` too, a failed run is told of twice: leave `'failed'` out of the sample's list then. A webhook's run is told the same way, with `'webhook'` for `'schedule'`. The Flows page also says, on the flow's card, how many runs a schedule, a webhook, a record, an event, a flow's end, a call from a flow, a mail or an outside agent asked for did not end well in the last seven days.

What it does not do: it does nothing finer than a minute, catches up no minute it missed, sends no mail about a scheduled run that was refused (see the sample above), and its dashboard sets the times only on a flow whose active version starts at a schedule trigger (see [Setting a flow's times](dashboard.md)).
