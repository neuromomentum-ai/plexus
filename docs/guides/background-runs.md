# Background runs

This page describes how a flow runs in the background: `Plexus::queue()` and the queued run it stores, the console command that asks for one, the mail when a run fails, and the queue worker that plays that run and the evaluations started in the dashboard. It is for the developer who deploys an application that uses Plexus.

## Running a flow in the background

`Plexus::run()` plays a flow inside the process that calls it, and the caller waits for it. `Plexus::queue()` asks for the same play on your application's queue: it stores the run, hands one job to the queue and returns the row at once, and a worker plays it later. It is for work that nobody waits for. It needs the migration `2026_12_04_000001_add_queued_at_and_request_key_to_plexus_runs` (see [Requirements and install](../reference/installation.md)) and a worker (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)).

The dashboard's "Run now" (see [Running a flow now](dashboard.md)) is one more way of asking for the same thing: it stores a run of the flow's active version as `manual`, with the caller `dashboard:{name}` (`dashboard` when nobody is named), hands its job to the queue and goes to the run's page. The flow's own budget and limits stand in front of it as in front of any queued run, and the host's ceilings on chats do not apply to it. It needs a worker like any queued run, and a host whose queue would play the run inside the request is refused with a sentence, since the dashboard never plays a run inside its own request. It is asked for by one whom `runPlexus` allows, and a host can say it cannot be asked for now (see `Plexus::unableToQueue()` under [Extending](../reference/extending.md#extending)).

<!-- sample: queue-from-php -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;

$run = Plexus::queue('decide', ['text' => 'What do you build?'], caller: 'user-42', key: 'order-1042');
$run->status;              // 'queued', or 'refused' when a fence refused it (the run is then unsaved)
$run->wasRecentlyCreated;  // true: this call made the run

// The same key again answers the run that holds it, and queues nothing.
$again = Plexus::queue('decide', ['text' => 'What do you build?'], caller: 'user-42', key: 'order-1042');
$again->getKey() === $run->getKey();  // true
$again->wasRecentlyCreated;           // false
```

**Asking.** `Plexus::queue()` takes the flow's slug, the input, an optional `$caller`, an optional `$tag` and an optional `$key`, and returns a `Run`. It takes no thread and no version: the run it asks for is on no thread (a chat stays inside its request), and it plays the flow's active version, which is fixed when the run is asked for, so a version activated while the run waits changes nothing. Its `triggered_by` is `manual`. An unknown slug throws `UnknownFlow` and a flow with no active version throws `NoActiveVersion`, both before anything is stored. Where the active version's trigger names the fields a run is given, the input is checked against them, and one that does not fit throws `InputDoesNotFit`, also before anything is stored. Its message is a sentence and then every problem: `The input does not fit what the flow takes. order is required`. Its `problems()` gives the sentences by the field's path, `sentences()` joins them with `; `, and `version` is the number of the version checked. A key that a run already holds answers that run before the check. `Plexus::run()` checks the same way, against the version it plays. The fences are asked as `Plexus::run()` asks them (see [Fences](fences.md)), and a run one of them refuses comes back unsaved, with status `refused` and the reason in `failure`, and nothing is queued. The same comes back, with the reason `evaluating`, `chain` or `chain_budget`, for a run asked for while an evaluation plays a run or a check of a case is called, for one that would be too deep in a chain of runs and for one that would join a chain that has spent its budget (see [What a run records](../reference/run-records.md#what-a-run-records)).

**The key.** `$key` is 1 to 191 characters (another length throws `InvalidArgumentException`, and nothing is stored). It names the request, so that the same request asked twice is one run: the pair of the flow and the key is unique, and keys are compared as the database compares them (under the usual collations of MySQL and MariaDB `Order-1` and `order-1` are one key, while SQLite counts them apart). Asking with a key that a run of the flow holds answers that run as it stands, with `wasRecentlyCreated` false, and asks neither for the version nor the fences, stores nothing and queues nothing; so it answers even while the flow rests. While an evaluation plays a run, or a check of a case is called, it is refused, as every asking is. Of two askings of one key at once, one row is stored and both are answered with it. A run keeps its key whatever becomes of it, a failed one too: to play a request again, ask under a new key. A run asked for without a key is its own, and so is one a fence refused, which is unsaved and holds no key. When the run that holds the key has waited longer than its minutes (see "Expiry") and nothing has closed it, it is closed as expired there and then, and answered closed.

**The states.** A queued run is a row of `plexus_runs`, with `queued_at`, the time it was asked for, and `request_key`. Its `status` is `queued` while it waits on the queue, `running` once a job has taken it, and then `done` or `failed`. A run that reaches a node that waits is `waiting` there. It is `running` again once a job takes it on after the wait, and it ends as any run does (see [What a run records](../reference/run-records.md)). A run may also be `refused`, stored: a run the fences refuse as a job takes it is stored so, with the reason in `failure` and the words of the flow's settings as `output['text']`, since it has been asked for and somebody is to find what became of it (a comment in the first migration says that a refused run is never stored; that held until now). A run refused when it is asked for is still not stored (see [A refused run](fences.md#a-refused-run)), unless a schedule asked for it, or a trigger at a record, an event, the end of a flow's run or a mail, whose refusals are stored at most once for each flow, reason and minute (see [Schedules](schedules.md) and [Triggers](triggers.md)). A run that a node of another flow calls is stored each time it is refused (see [A call from a flow](fences.md#a-call-from-a-flow)). While a queued run waits on the queue, its `started_at` is the time it was asked for; once a job takes it, it is the time its play began. Sending a run on leaves `started_at` as it was (see [A failed run goes on](#a-failed-run-goes-on)). So a limit counts a queued run that waits on the queue from its asking. A budget counts a run that was asked for before midnight and began after it in the new day, when it spends. `Run::inQueue()` is the scope of the runs that are `queued` and have not expired. The dashboard's list of runs and a run's page say of a run that it waits, and of a stored refused one why (of an overlap, the heading `Refused: the run before it had not ended (overlap)`; of a refusal with no words given, that none were); its filter by who triggered a run offers `manual`, `chat`, `evaluation`, `schedule`, `webhook`, `record`, `event`, `flow`, `subflow`, `mail` and `unattended` (a schedule, a webhook, a record, an event, a flow's end, a call from a flow or a mail), and its filter by status offers all nine, `queued`, `running`, `waiting`, `done`, `done_failed_step`, `failed`, `refused`, `expired` and `unwell` (did not end well), and a queued run past its minutes reads Expired there whether or not anything has closed its row (see [Statuses of runs](dashboard.md)). A flow's page says how the flow is started (see [How a flow is started](dashboard.md)).

**The fences, twice.** All four fences are asked when the run is asked for. When a job takes the run, the three that speak of the flow, `unpriced`, `resting` and `budget`, are asked again, since what they said may no longer hold. The rate is not asked again, because a queued run counts toward a limit while it waits on the queue (see [Rate limits](fences.md#rate-limits)). A run they now refuse is stored `refused` and played no further. A run that another run started is asked its chain's budget again too, ahead of those three, and is stored `refused` with the failure `chain_budget` where the chain has spent it (see [A chain's budget](fences.md#a-chains-budget)). A run taken on after a wait is not asked that. The same three are asked again, through `again()`, when a job takes a run on after a wait. A run they refuse there has begun, so it ends `failed`, with the fence's reason as its `failure` (see [What a run records](../reference/run-records.md)). This asking again is what keeps a burst of runs asked for at once inside a budget: each sees what the ones before it spent. The budget still holds only within the runs in flight (see [Budget](fences.md#budget)): a run already playing when the limit is reached is finished and counted. A host that binds its own subclass of `NeuroMomentum\Plexus\Fences\Fences` and overrides `check()` to add a fence of its own overrides `again()` too if that fence should also be asked when a queued run starts. `check()` is asked when `queue()` is called, and when a failed run is sent on. `again()` is asked when a job takes the run, and when a job takes a run on after a wait or after it was sent on (see [A run that goes on](fences.md#a-run-that-goes-on)). `check()` is asked through `Fences::admit()`, under the flow's lock when the flow has a limit: a fence of your own is asked inside it, so keep it quick.

**Expiry.** A run waits for a job for `plexus.queued.expire_minutes` (15; a value under 1 is read as 1). One that has waited so long is not played by its job. It can be sent on (see [A failed run goes on](#a-failed-run-goes-on)). It is closed as `failed`, failure `expired`, error `The run waited on the queue for more than 15 minutes and was not played.` (`1 minute` when the minutes are one), by the job when it comes late, by `plexus:prune` when no job comes (no worker is running, say; see [Housekeeping](../reference/housekeeping.md#housekeeping)), or by a key asked again. For a run that was sent on the error is `The run waited on the queue for more than 15 minutes and did not go on.` It is counted two ways. By the wall clock, a run has expired when the later of its `started_at` and its `resumed_at` is that many minutes old, which is what the limits and `plexus:prune` read. And by the seconds its job carries from the moment of asking, which the job reads before it takes the run, so that a change of the clock cannot make a job play a run late. Where the application's time zone has clock changes, in the repeated hour prune may close, and a limit may count, a waiting run up to an hour late; a run is never played late. Plexus does not start or watch a worker: with none running, every queued run expires.

**The play.** The job is `NeuroMomentum\Plexus\Jobs\RunQueued`, with one try. It takes the run in one conditional write, from `queued` to `running`, so a job delivered twice plays the run once: the second copy finds nothing to take and does nothing. It asks the fences again, plays the stored row from its trigger as `Plexus::run()` plays a run, ends it and tells the breaker its outcome. A run that fails comes to its row as `failed`, as ever, and nothing is thrown. A queued run plays its input as it was stored, which is now as it was given (a run queued before this release keeps what it was stored with), so a whole float in it (`10.0`) is a float there, as in a direct run, and a condition's `equals` or `in` of whole numbers does not hold for it (see [Condition](../reference/node-types.md#condition)).

**The deadline.** A queued run's deadline is the flow's `time_limit` setting, or `plexus.queued.time_limit` (240 seconds; a value under 1 is read as 1) when the flow sets none, as it is read when the run is played, and never later than the job's own timeout less 30 seconds. A run still going when it passes fails before its next step, failure `limit`, "The run did not end in time." The job's timeout is that deadline, as it was when the run was asked for, plus 30 seconds, since the deadline is read between steps and a step may be in a model call. The worker keeps the timeout when PHP has the `pcntl` extension (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)).

**One ending.** Every write that ends a queued run is conditional on the row being still `running` (or `queued`, for an expiry): the play's own ending, the queue giving the job up, and `plexus:prune`. The first to write wins. A play that finds its row closed leaves it closed: it stores nothing of its ending, raises no event and tells the breaker nothing, and its steps stay. When the queue gives a job up (its worker died, so the job stayed reserved until `retry_after` passed), it closes a run still `queued` or `running` as `failed`, failure `limit`, error `The run was abandoned.`, as `plexus:prune` does once `abandoned_minutes` have passed. A run taken on after a wait is left to the `ResumeRun` job that took it on, and a run sent on to its `GoOnRun` job. Each closes it the same way when the queue gives that job up. The connection's `retry_after` must be longer than the longest job, as it must be for an evaluation's: a flow whose `time_limit` is 300 seconds makes a job of 330, so a `retry_after` of 330 is too short for it. With one that is too short the queue gives a job up while its first copy is still playing, and the run may read "abandoned" though its steps went on to the end. Nothing is played twice. Set `abandoned_minutes` longer than the longest queued play too: with `plexus.queued.time_limit` set past it, prune would close plays that are still going and a limit would stop counting them.

**A queue that cannot take the job.** When the job cannot be handed to the queue, the run is closed at once as `failed`, failure `queue`, error `The run could not be handed to the queue.`, and the queue's own exception is the one `Plexus::queue()` lets out, even when a listener of the event throws. The queue's own message may name a host or a table, so the row never keeps it. The run keeps its key.

**A queue that plays at once.** `Plexus::queue()` does what the configured queue does. With a driver that plays a job in the process that hands it over (`sync`), the run has ended when `queue()` returns, and the run it returns has been read afresh. Nothing is refused for it, and the work is done inside the call, where the caller waits.

**Inside a transaction.** Call `Plexus::queue()` outside a transaction of your own, or use the database's own queue. On a queue connection that you set to hand jobs over after the commit (`after_commit`), a call made inside your transaction hands its job over after the last of the transactions open at that moment has committed, whichever database connections they are on. A failure to hand it over then surfaces at that commit, not in `queue()`, and the run is closed at once as one not handed over (`failed`, `queue`), its event raised, as outside a transaction; the run `queue()` returned is that same object, so a caller holding it sees it turn `failed`. When one of these transactions rolls back, the job is not handed over. A rollback on the connection Plexus stores on takes the run's row with it, so neither the row nor the job is left and no event is raised. After a rollback on another connection the row stays, and the run is closed at once as `failed`, failure `queue`, error `The run was not handed to the queue: a transaction open when it was asked for was rolled back.`, its event raised. While a transaction is still open on the connection Plexus stores on, this closing waits until it has ended. All this holds when the connection Plexus names (`plexus.queue.connection`, or the default connection when it names none) is the one that waits for the commit. A failover connection whose member waits, or a queue route to a connection that waits, is the queue's own waiting: a failure at the commit leaves the run to expire, and so does a rollback that leaves its row. A job that cannot be built closes its run. On a connection that hands a job over at once, a call made inside your transaction on a queue that is not the database's own may have its job come before the row is committed: the job finds nothing, and the run expires. A `database` queue there writes the job into the transaction open on its own database connection. A rollback of that transaction takes the job away, and where the run's row stays the run is closed in the same way, with the same error. Plexus does not watch for this on a failover connection, where a queue route sends the job to another connection, or with a queue driver of your own: a run that loses its job there stays `queued` until it expires. Inside a transaction of yours on MariaDB a key that another asking has just stored may not be readable yet; the database's exception is then let out and nothing is queued.

**The event.** `NeuroMomentum\Plexus\Events\RunEnded` carries a run at each ending of its row, so that the code that asked for it can act on the outcome. Its `run` is the row as the ending left it.

<!-- sample: run-ended -->
```php
<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use NeuroMomentum\Plexus\Events\RunEnded;

Event::listen(function (RunEnded $event) {
    $run = $event->run;

    Log::info("Run {$run->getKey()} ({$run->request_key}) ended: {$run->status}.", [
        'failure' => $run->failure,       // null for a run that is done
        'text' => $run->output['text'] ?? null,
    ]);
});
```

`$event->failedSteps` says how many failures of steps the run went on from by their port `error`, and is 0 where the migration that counts them has not run. A run that raises no event, such as one of `Plexus::run()` or a called run that never waited and was never sent on, has the number on its row alone, as `failed_steps`.

It is raised at each ending of a stored row that `Plexus::queue()` made, or that a schedule, a webhook or a trigger asked for, for each refused call from another flow outside an evaluation, and for each run that ends after a wait or after it was sent on, by the write that made the row final and by nobody else: `done` or `failed` by its play, `refused` as its job took it or as a schedule or a trigger asked for it, expired, abandoned, and not handed to the queue. `plexus:prune` therefore closes these rows one by one, each in its own conditional write, where it closes any other run in one; a listener that throws there is reported and the sweep goes on. A run played inside `Plexus::run()` that never waits raises none, since its caller holds it, a called run that is played and never waits raises none, since the run that called it goes on with its answer, and neither does a refused run that was never stored. The event is raised in the process that wrote the ending: a worker, the console, or the request that asked. A listener that throws when `Plexus::stop()` raises it is reported, and the call answers the stopped run.

`RunEnded` is raised for every run that ends after a wait, whoever started it, `Plexus::run()` included. The run may be `done` or `failed` by its play, or failed because its job found its flow or version gone or the fences refused it. It may also be abandoned, or stopped (`Plexus::stop()`, the failure `stopped`).

A run that stops at a wait has not ended and raises no `RunEnded`, so a listener that reads every status but `done` as a run that did not end well is not told of it. `NeuroMomentum\Plexus\Events\RunWaiting` is raised instead, once each time a run stops at a node that waits, or a stopped run is put back to wait, whoever started it. It is raised after the commit that stored the wait; inside a transaction of your own, once that commits. Its `run` is the row as it was left there, `waiting`, and its `wait` is the row of `plexus_waits` the run waits in (see [What a run records](../reference/run-records.md)). Plexus mails a wait for a person to the addresses of `waits.to`. To tell people some other way, write a listener of your own (see [Telling someone](waiting.md#telling-someone)).

`Plexus::waiting()` lists the waits still open. `Plexus::answer()` answers a person's wait yes or no, in the name of who answers. An answer may carry a note, and a no must. A name of blanks alone, a no without a note and a note longer than 2000 characters throw `InvalidArgumentException`, and nothing is stored. `Plexus::stop()` stops a run that waits, and with it the run it waits for, if that one waits too. It also stops a run whose wait is closed and which no job has taken on yet (no queue has played the job yet, or none plays it). Such a wait keeps its answer, and the stop's note is not kept.

When more than one of these comes for the same wait:

- The first answer or stop wins the wait.
- The first of the stop and the job that takes the run on wins the run. A job that comes after a stop takes nothing.
- The same answer given again returns the run as it stands.
- Another answer given once the wait was closed (by an answer, a stop, the limit, the time or the end of a called run) throws `NeuroMomentum\Plexus\Exceptions\WaitAnswered`, and so does a stop of a run whose wait was stopped already or taken on by a job. The exception says what closed the wait, who and when.
- A stop of a run that no longer waits throws `InvalidArgumentException`, "Only a run that waits can be stopped." Which of the two a late stop throws depends on when the `Run` you pass was read: one read while it still waited gives `WaitAnswered`. Catch both.

An answer hands the job that takes the run on to the queue once your transaction commits, so the run never goes on inside the call. When handing the job over fails, the answer is kept and the failure is reported. `plexus:schedule` then hands the job over again: at its next run when the job was never sent, and after `plexus.queued.expire_minutes` when the queue refused it.

The job is `NeuroMomentum\Plexus\Jobs\ResumeRun`, with one try, on the connection and the queue a queued run's job goes to. Its timeout is the flow's seconds (its `time_limit`, or `plexus.queued.time_limit`) plus 30. The connection's `retry_after` must be longer than that timeout, as for `RunQueued` (see "One ending" above).

**From a record, an event, a flow's end or a mail.** A trigger on a record of your application, or on a Laravel event, asks for a queued run too, after the commit (see [Triggers](triggers.md)). Its `triggered_by` is `record` or `event`, its `caller` is `record:<name>` or `event:<name>`, and it has no key, unless it was refused as the trigger asked for it or had waited for a window to end. A flow trigger asks for one at the end of a flow's run: its `triggered_by` is `flow` and its `caller` is `flow:<name>`, where `<name>` is the slug of the flow whose run ended (see [When a flow's run ends](triggers.md#when-a-flows-run-ends)). A mail trigger asks for one when your application hands over a mail: its `triggered_by` is `mail`, its `caller` is `mailbox:<name>`, and its key is made from the key your code gave the mail, so the same mail handed over twice is one run of the flow (see [When a mail arrives](triggers.md#when-a-mail-arrives)). A trigger with a window (`coalesce_seconds`) makes one run of several events: `plexus:schedule` asks for it, within a minute after the window ends, and its key is `firing:{id}` (see [One run for several events](triggers.md#one-run-for-several-events)). A run that a fence refuses as the trigger asks for it, or that the depth or the budget of its chain refuses, is stored `refused`, at most one for each flow, reason and minute. On a queue that would play the run where it is asked for, a trigger asks for none. A mail trigger does: a mail is asked for as `Plexus::queue()` asks, so on `sync` its run plays inside the call.

**From another flow.** A `subflow` node plays the flow it calls in the process of the run that calls it, a worker's job or your request. No job is queued for the called run. Its `triggered_by` is `subflow` and its `caller` is `flow:<slug>`, the slug of the flow that calls. It has at most the time the calling run has left, and at most its own flow's `time_limit`, or `plexus.queued.time_limit` where that flow sets none. When it waits, the run that called it waits too, and a job on the queue takes each of them on (see [A run that waits for a run it called](waiting.md#a-run-that-waits-for-a-run-it-called)).

**From the console.** `php artisan plexus:run <flow> --queue` asks for a queued run of the flow's active version, with the input `['text' => <input>]`, and prints its id (with `--json`, a JSON object holding `id` and `status`). It takes no version number: a queued run plays the active version, and giving one fails with "A queued run plays the active version: give no version with --queue." A run a fence refuses prints `The run was refused (<reason>)` and the words the settings give, stores nothing and fails. An input that does not fit the fields the flow's trigger names prints `The input does not fit what the flow takes.` with its problems, stores nothing and fails. The command gives a text alone, so a flow that requires another field cannot be asked for from it. With a driver that plays at once, the run has ended when the id is printed.

What it does not do: it asks for no run on a thread, does not try a run again by itself (a job has one try, and a run that failed stays failed until somebody sends it on), does not start or watch a worker, and tells nobody that a run ended except through the event and, for a run that failed, by the mail below.

### A mail when a run fails

Plexus mails the addresses of `failures.to` when a run that nobody was watching fails. Set them with `PLEXUS_FAILURES_TO` in the environment, one address or several with commas between them, or on the [Settings](settings.md) page, whose value is used instead. While there is no address, nobody is mailed. The mail needs the migration `2026_12_30_000001_create_plexus_failure_mails` (see [Installing](../reference/installation.md#installing)).

**Which runs are mailed.** A run that ended `failed` is mailed when it was asked for in one of these ways:

- By a schedule, a webhook, a record, an event, the end of a flow's run or a mail. Its `triggered_by` is then `schedule`, `webhook`, `record`, `event`, `flow` or `mail`.
- By your application's code with `Plexus::queue()`, or on the console with `php artisan plexus:run <flow> --queue`.

A run that failed after it waited is mailed too, whoever started it, so a run of `Plexus::run()` and one started with "Run now" are among them (see [Waiting for a person or a time](waiting.md)). By then the call has returned a run that waits, and the person may have left the page.

A run that another flow called (`subflow`) is mailed when the run at the top of the calls was asked for in one of these ways or has waited. When a called run fails and the run that called it then fails too, each is mailed as a run of its own flow.

A chat turn and a run of an evaluation are never mailed, since someone is there to see them fail. A run started with "Run now" and a run of `Plexus::run()` are not mailed when they fail without having waited: the person sees the failure on the page, and the call hands your code the failed run. No mail goes out for a refused run, for a run that a person stopped, or for a run that went on by the port `error` and ended `done`. A mailed run that is sent on and fails again counts as a new failure.

**One mail an hour for each flow.** The first failure of a flow is mailed at once. The runs of the flow that fail in the hour after that mail are held, and one mail lists them when the hour has ended. The next failure after the hour is mailed at once again. The hour is not a setting.

`php artisan plexus:schedule` sends the mail of the held runs, so a host with an address in `failures.to` runs `plexus:schedule` every minute even when it has no schedule (see [Housekeeping](../reference/housekeeping.md)). On a host that does not run it, the held runs are mailed when a run of the same flow next fails after the hour, and stay unmailed if none does. A held run that is no longer failed by then, since it was sent on, is left out, and no mail goes out when none is left.

A run that fails while `failures.to` is empty is not noted, so it is not mailed later either. Runs that were held before the address was taken away stay held, and the first `plexus:schedule` after an address is set again mails them.

**What the mails hold.** The mail of one run has a subject such as `Run failed: Morning news, at the step answer`, or `Run failed again:` for a run that had failed before and was sent on. It gives the flow's name, when the run failed, the step, the item where the step stood in a loop, as in `The step give_up ended it as failed at item 7 of 12 of the loop each_item.`, the failure, how many times the step was tried when that is more than once, what started the run, the run's id and its error. For a run started with "Run now" it says who pressed the button, by the name `Plexus::actor()` gives. Where your application registers no such name, that is the email, name or key of the signed-in user. When nobody is named, the mail says only that "Run now" started the run. The mail of the held runs has a subject such as `3 more runs of Morning news failed`. It is a table of the run, the step, the failure and the time of each, with at most `digest.per_mail` rows, and holds no error. Both have a plain-text part.

The error may hold personal data, such as what a provider or a tool of yours answered, so give `failures.to` only the addresses of people who may read it. With `plexus.redact_steps` on, the error is masked first, and a mail whose error could not be masked goes out without it. It is cut at 2,000 characters, and a sentence under it says how many are shown.

A button opens the run's page, or the flow's failed runs on the Runs page. Where the run can go on, the mail says `Nothing in this mail sends the run on. You press "Go on" on its page.` (see [A run that goes on](dashboard.md#a-run-that-goes-on)). The link's host is found as it is for the mail about a wait (see [Telling someone](waiting.md#telling-someone)). With the dashboard turned off, the mail says `This application's Plexus dashboard is off, so this mail has no link.`

**When it is sent.** The mail goes out after the write that ended the run is committed, in the process that made it: a worker, a command or a request. Where `RunEnded` is raised for the run, the event comes first. If a listener sends the run on at once, the run is no longer failed when its mail would go, so that failure is not mailed.

A job that plays a run also plays the runs it calls. The mails about the called runs go out when the job has played its run to the end or to a wait, and has raised `RunEnded` if the run ended. The time they take does not count towards the run's time limit. When the queue stops a job at its timeout while the run is still being played, they are sent before the worker is killed. A worker killed at any other moment loses the mails it has not sent, the one about its own run too.

A slow mail server still holds the process, so give your mailer a short `timeout`. A mail that cannot be sent is reported to your exception handler and is not tried again, and the run stays as it ended. A run that no job came for, or whose process died, has not failed until something closes it. Most often that is `plexus:prune`, so its mail can come as late as the next prune. A called run whose process died is not mailed, unless it had waited or been sent on before; the run at the top of the calls is.

**A look of your own.** To change how the mails look, put a file of your own in place of the package's: `resources/views/vendor/plexus/failed.blade.php` for the mail of one run and `resources/views/vendor/plexus/failures.blade.php` for that of the held runs, with their plain-text parts `resources/views/vendor/plexus/failed_text.blade.php` and `resources/views/vendor/plexus/failures_text.blade.php`. Begin each as a copy of the package's file of that name under `vendor/neuromomentum/plexus/resources/views/`, since `php artisan vendor:publish --tag=plexus-views` copies the digest's view alone. A copy of the mail of one run made before 0.6.5 says no item: the package's views hand `$at_item` to `FailedMail::lead()` as its fourth argument, and yours can do the same. An HTML view of your own has to escape what it shows, since the error came from a run.

To tell people some other way, or of runs this mail leaves out, listen to `RunEnded` as above.

### A failed run goes on

A run that failed, or was stopped while it waited, can be sent on from the state Plexus kept of it. It is the same row, with the version it started with, even when another version is active by then, and the steps before the point it goes on from are not played again. `Plexus::goOn(Run|int $run, string $by): Run` does it from PHP, as the button "Go on" does in the dashboard (see [A run that goes on](dashboard.md#a-run-that-goes-on)). `$by` names who asked, and a blank name throws `InvalidArgumentException`. It needs the migration `2026_12_29_000001_create_plexus_halts` (see [What a run records](../reference/run-records.md#what-a-run-records)).

It asks no gate, and it does not ask the closure of `Plexus::unableToQueue()`, so your code decides who may call it and when. It needs a queue that plays a job later: where `queue()` would play a run inside the call on `sync`, `goOn()` throws.

It returns the run as it then stands: `queued` for a failed run, `waiting` for a stopped one (see [A stopped run goes on](waiting.md#a-stopped-run-goes-on)). When a fence refuses, it returns an unsaved run with the status `refused` and the reason in `failure`, and the stored run is as it was. When the run cannot go on, it throws `NeuroMomentum\Plexus\Runs\CannotGoOn`, whose `reason` is a code and whose message is the sentence, and nothing is written. An id that names no run throws `ModelNotFoundException`. When the queue does not take the job, the run is closed as `failed`, failure `queue`, its state is kept, and the queue's exception is let out.

**What goes on, and from where.**

- A run that failed in a step plays on from that step, with what the run held before it.
- A run that failed in a step of a [loop](../reference/node-types.md#foreach) plays on from that step for the same item. What the earlier items gave is kept, and their steps are not played again.
- A run that reached its limit of steps or of time goes on from the next step, with a new deadline.
- A step that failed while it was resumed after a wait takes the same answer again: its `resume()` is called, and its `run()` is not.
- A run with no step row, such as one that waited too long on the queue or whose job the queue did not take, is played from its start.
- A run that a step of the type `fail` ended after a failure that was left by `error` goes on from the step that failed.
- A stopped run goes back to wait.

A run that is stored `queued` past its minutes counts as failed here. Where a run cannot go on, the first of these that holds is said:

| `reason` | What is said | When |
| --- | --- | --- |
| `not_migrated` | A run cannot go on until the migrations are run. | The migration of `plexus_halts` has not run. |
| `already` | This run has already gone on. | It was sent on and is queued, running or waiting, or another press or call sent it on first. |
| `not_failed` | Only a run that failed or was stopped can go on. | The run neither failed nor was stopped, a refused one among them. |
| `gone` | The flow or the version of the run no longer exists. | Its flow or version was deleted. |
| `evaluation` | This run was played by an evaluation, so it cannot go on. | An evaluation played it. |
| `taken` | This run was started by run 804, which already took its failure. It cannot go on. | A node of another flow called it. It can go on only while that run is stopped and still waits for it, and its ending then wakes nobody. |
| `conversation` | This run is a turn of a conversation that has later turns, so it cannot go on. | See "A chat run" below. |
| `broke_off` | This run broke off in the middle of a step and kept no state, so it cannot go on. Run the flow again. | It was closed as abandoned after it began, or a fault of Plexus's own ended it after its first step. |
| `kept_none` | This run failed before Plexus kept the state of a failed run, so it cannot go on. Run the flow again. | It failed before the migration ran, or it was ended by `fail` and the state of the failure it handled was not kept. |
| `kept_none_stopped` | This run was stopped before Plexus kept the state of a stopped run, so it cannot go on. Run the flow again. | It was stopped before the migration ran. |
| `ended` | No step failed in this run: the step give_up ended it. It cannot go on. | A step of the type `fail` ended it and no step had failed. |
| `limit` | This run reached the limit of 50 steps. Raise the limit in Settings and it can go on. | The steps that count, up to and with the one it failed or was stopped at, or all of them where the limit ended the run, are as many as `max_steps` allows now. The steps of a loop do not count, so a run that failed in one is not refused for this. |
| `queue` | Nothing can be run from here: this host's queue would play the run inside the request. | The queue would not play the job later. |

The numbers and the step's id in these sentences are the run's own.

**A failed run.** The call asks the fences, stores the run as `queued` and hands one job to the queue, `NeuroMomentum\Plexus\Jobs\GoOnRun`, with one try. It goes to the connection and the queue of `RunQueued`, but a route you gave `RunQueued` by its class does not hold for it, so name `GoOnRun` there too. Its timeout is the flow's seconds plus 30, so the connection's `retry_after` must be longer. The fences are asked at the call and again by the job (see [A run that goes on](fences.md#a-run-that-goes-on)). The run waits for its job for `plexus.queued.expire_minutes`, counted from the call. When it expires, when a fence refuses it as the job takes it, or when the job is given up before it took the run, the run is `failed` again with its state kept, and it can be sent on once more. When the job breaks off after it took the run, the run is closed as abandoned and cannot go on. The deadline is a new one, the run counts on toward `max_steps` from what was counted at the step it goes on from, so the steps played after that one do not count, and neither do those of a loop, and `cost_usd` and `duration_ms` are those of the whole run. A run that broke off keeps those of its earlier ending. Which columns change is listed in [What a run records](../reference/run-records.md#what-a-run-records).

**Work is done again.** A step that is played again does its work again. A tool or a node type of your own is called again, so a tool that sends a mail sends it again, and a Sub-flow step calls its flow again, while the called run of the first try stays as it ended. A step that must do a thing once looks for it before it does it.

**Late jobs and second calls.** Of two calls made at once, one sends the run on and the other is told `already`. A job that comes late does nothing: the `RunQueued` of the first start, a `GoOnRun` of an earlier going on, or a `ResumeRun` of an earlier wait.

**Events.** `RunEnded` is raised at each ending, also when the run expired or was refused before its job took it. For a run of `Plexus::run()` that never waited, this is the first `RunEnded` it raises. A flow that listens for `failed` starts again when the run fails again (see [When a flow's run ends](triggers.md#when-a-flows-run-ends)). The row an event carries has the cost and the time of the whole run, so a listener that adds them up counts the first part twice: keep one figure for each run id, and do the same with anything else that must happen once. The row of a run that broke off after it went on has the cost and the time of its earlier ending, and its steps hold what was spent after it. The digest mails the run once, when it is `done`.

**A chat run.** A run on a thread can go on only while its conversation has no later turn. A later turn is any later run of the same thread but a `refused` one: a failed one counts, and an entry your application added with `Plexus::entry()` is no run. This is asked when the dashboard reads the run, at the call, and again by the job before it takes the run, which closes a run with a later turn as `failed`, with the failure it had and the sentence of `conversation` as its `error`. The package holds no lock on a thread: a turn that starts while the old one plays on is written in the order the two end. A run that ends `done` writes its question and answer to the thread, so the answer can come late, as the conversation's last turn or after a turn that began and ended while the run played on. If you show a thread's messages, read them again when `RunEnded` arrives. A run whose thread was deleted goes on and writes to none.

### A queue worker for Plexus

An evaluation started in the browser is played by your application's queue, one play to a job: a job plays one play, stores its result and queues the next, so no request and no single job holds the whole of an evaluation that may take most of an hour. `plexus.queue.connection` (`PLEXUS_QUEUE_CONNECTION`) and `plexus.queue.name` (`PLEXUS_QUEUE`) say which connection and queue. `null`, or a variable set but empty (or set to `false` or `0`), is the application's default connection (`queue.default`) and that connection's default queue. Where the connection is `null`, a queue route may name another for a job's class, as below.

Everything that asks whether a queue plays later asks it of the connection its own job is about to go to, an empty `PLEXUS_QUEUE_CONNECTION` included. (Before v0.4.0 only a queued run's hand-over read an empty one so, and the rest refused.) So where the default connection is one a worker plays, an evaluation, a schedule, a webhook, a trigger that is on and "Run now" start, and a flow that calls a model spends money.

Your application may route a job's class (`NeuroMomentum\Plexus\Jobs\PlayEvaluation`, `RunQueued`, `ResumeRun` or `GoOnRun`), or the queue it goes to, with Laravel 13's `Queue::route()` or `Queue::forward()`. Where the setting is `null`, the connection asked for that job is then the one the route names.

A schedule, a webhook and a trigger that is on start runs with no one pressing anything. To keep them off, take the schedule or the webhook's tokens away, or turn the trigger off (see [Triggers](triggers.md#a-new-trigger-only-watches)). An evaluation and "Run now" start only when someone presses them.

Setting the variable to a connection no worker plays does not keep them off safely. The runs your own code asks for with `Plexus::queue()` go to that connection too:

- on `sync` they play inside the call;
- on the `null` driver they are dropped and expire;
- on a connection no worker listens to they wait until they expire.

A connection whose driver queues for later, such as `database`, lets a schedule, a webhook, a trigger that is on, an evaluation and "Run now" all start, whether or not a worker is running.

A connection whose driver is `sync` (which would play the whole evaluation inside the request), `null` (which drops every job), `deferred` or `background` (which run a job in the web process after its response, or in a process it spawns, on no worker), or that is not configured, plays nothing later: there the dialog shows "This application has no queue worker to play an evaluation. Run it from the console:" with the command, and no button to play.

A run asked for with `Plexus::queue()` (see [Running a flow in the background](#running-a-flow-in-the-background)), by a schedule, by a webhook or by a trigger is played by the same worker, on the same connection, and on the queue `plexus.queued.queue` names (`PLEXUS_RUNS_QUEUE`), or, when that is `null` or empty, on the evaluations' queue. Give runs a queue of their own, `PLEXUS_RUNS_QUEUE=plexus-runs`, and tell the worker to take it first: `--queue=plexus-runs,plexus`. An evaluation is one job for each play, hundreds in a row, and a run queued behind them on one queue would wait until they were done and expire unplayed; on a queue of its own that the worker takes first, a run waits for the play in hand at most. A webhook's address only asks, and a worker plays: on a connection whose driver would play the job inside the request it starts nothing and answers 503 (see [Webhooks](webhooks.md)).

Run a worker for that connection and queue:

```bash
php artisan queue:work {connection} --queue={runs-name},{name} --tries=1 --timeout={seconds}
```

`--tries=1`, since the queue must never try a play again: one that throws closes its evaluation as an `error`, and a replay plays it again. Each job carries its own timeout, which the worker keeps when PHP has the `pcntl` extension: the turns of the case that has the most, each at the flow's `time_limit` (60 seconds when the flow has none), plus the judge's `timeout` (60 seconds when it names none; nothing when the set has no judge), plus 30 seconds; a queued run's job is its flow's deadline (the `time_limit` of its settings, or `plexus.queued.time_limit`, 240 seconds) plus 30 seconds. Give `--timeout` at least the longest of these. The connection's `retry_after` must be longer than the job's timeout, or the queue hands a job that is still being played to a worker again: that second delivery has no attempt left, so the queue gives it up and the evaluation is closed while the first copy is still playing, "It stopped because its worker did not finish a play."; the first copy stores its play, finds the evaluation closed and queues nothing. Nothing is played twice, and a replay plays the rest. A queue that may deliver a job twice by itself (Amazon SQS's standard queues) is the same case. The `database` driver's default (`DB_QUEUE_RETRY_AFTER`, 90 seconds) is too short for a flow whose longest case has three turns, with a `time_limit` of 35 seconds and a judge whose `timeout` is 120: 3 × 35 + 120 + 30 = 255 seconds. It is too short for a queued run of a flow whose `time_limit` is 90, a job of 120. A flow whose `time_limit` is 300 makes a job of 330 seconds, for which a `retry_after` of 330 is too short as well, since it must be longer, not equal.

Nothing rests on a cache lock, so the cache store need not support locks. Each evaluation holds a turn, and a job carries the turn it is for and takes it, in one conditional write, before it plays. A job queued twice is two jobs: the second copy finds its turn taken by the first, and plays nothing and queues nothing, so only the job that takes the turn plays. A job the queue delivers again is another case: with one try, the redelivery never plays; the queue gives it up, and the evaluation is closed if it is still at that job's turn. That is why `retry_after` must be longer than a play.

`PLEXUS_QUEUE_CONNECTION`, `PLEXUS_QUEUE` and `PLEXUS_RUNS_QUEUE` belong to the application's environment (its `.env`), which every process of it shares, not to the worker alone: the web process queues the first play of an evaluation, and the worker queues each next one, so both must name the same connection and queue, and the worker must listen there. A worker started with `--queue=plexus` while the application has no `PLEXUS_QUEUE` never sees a play: the first one goes to the connection's default queue, and the evaluation stays "Being played" until it is abandoned; a worker that does not listen on `PLEXUS_RUNS_QUEUE` never sees a run, and every run expires. So does the connection's `retry_after` (`DB_QUEUE_RETRY_AFTER` for the `database` driver), which the worker reads.

A worker stopped in the middle of a play loses that play: its job stays reserved, the queue gives it up once `retry_after` has passed, and the evaluation is closed then, as an `error`, "It stopped because its worker did not finish a play." (a replay plays what is missing). So stop a worker gently: `queue:work` finishes the play in hand on SIGTERM when PHP has the `pcntl` extension, given the time. Give it at least the job's timeout: `stopwaitsecs` for Supervisor, and `stop_grace_period` for Docker Compose, as below. `queue:work` handles SIGTERM itself when PHP has `pcntl`; `init: true` passes the signal on when a shell or an entrypoint stands between Compose and PHP. Without PHP's `pcntl` extension `queue:work` has no handler for SIGTERM, so a gentle stop is a kill (the play in hand is lost and its job is given up after `retry_after`), and neither the worker's `--timeout` nor the job's timeout is kept; `php -m | grep pcntl` shows whether an image has it.

With Supervisor, run in the application's directory, whose `.env` holds `PLEXUS_QUEUE_CONNECTION=database`, `PLEXUS_QUEUE=plexus`, `PLEXUS_RUNS_QUEUE=plexus-runs` and `DB_QUEUE_RETRY_AFTER=360`, for jobs of 330 seconds at the longest (a flow whose `time_limit` is at most 300), which 360 is longer than:

```ini
[program:plexus-worker]
command=php /var/www/app/artisan queue:work database --queue=plexus-runs,plexus --tries=1 --timeout=330
directory=/var/www/app
user=www-data
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=330
redirect_stderr=true
stdout_logfile=/var/www/app/storage/logs/plexus-worker.log
```

With Docker Compose, the worker beside the application's own service, from the same image and with the same four variables:

```yaml
x-plexus-queue: &plexus-queue
  PLEXUS_QUEUE_CONNECTION: database
  PLEXUS_QUEUE: plexus
  PLEXUS_RUNS_QUEUE: plexus-runs
  DB_QUEUE_RETRY_AFTER: 360

services:
  app:
    image: your-application
    environment:
      <<: *plexus-queue

  plexus-worker:
    image: your-application
    command: php artisan queue:work database --queue=plexus-runs,plexus --tries=1 --timeout=330
    restart: unless-stopped
    init: true
    stop_grace_period: 330s
    environment:
      <<: *plexus-queue
```

A job that cannot be queued closes its evaluation at once. When a start or a replay cannot queue the first play, the dialog says the queue's message (the 503 of [Evaluating from the browser](evaluating.md#evaluating-from-the-browser)); when a play cannot queue the next one, the evaluation ends as an `error`, "It stopped because a play could not be handed to the queue.", and a replay plays the rest. The queue's message may name a host or a table, so the evaluation never keeps it, and everyone who may view reads only that sentence: the message is in the 503 of a start or a replay, said to the one who pressed, and in the application's log, where the route reports it and where the worker reports the job that failed (and among the failed jobs, where the application keeps them). A worker that dies mid-play leaves its evaluation "Being played" until the queue gives its job up, once `retry_after` has passed, and closes the evaluation, "It stopped because its worker did not finish a play.". Should that not come (a queue that keeps no reserved jobs, a worker that never runs again), the evaluation is abandoned once `abandoned_minutes` have passed without a new result, and closed by whichever comes first: a start or a replay of its version, a job of it that a worker takes only then (which plays nothing), the queue giving its job up, or `plexus:prune`. Set `abandoned_minutes` longer than the longest play may take, a queued run's included.

What it does not do: Plexus does not start, watch or restart a worker, and does not know whether one is running, only whether the connection's driver would play a job later; with none running, an evaluation waits as "Being played" until it is abandoned. The scheduler plays nothing: it asks for a run a schedule is due for (see [Schedules](schedules.md)), and a worker plays it.
