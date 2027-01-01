# Waiting for a person or a time

This page describes how a run stops to wait for a person's yes or no, for a time, or for the end of a run it called, and goes on later. It covers the two nodes that wait, a call whose run waits, who may answer, what the dashboard shows, how the person is told, how a run is stopped, and what has to be running for a run to go on. It is for anyone who builds such a flow and for the developer who deploys the application it runs in.

## A run that waits

A run can stop at a node, be stored, and go on when a person has answered or a time has come. Meanwhile it is a row in your database with the status `waiting`. No worker and no request is held for it, so it can wait for days, and a deploy or a restart does not lose it.

`Plexus::run()` returns such a run as `waiting`. It has not ended, and its output is not there yet. `php artisan plexus:run` prints `Run <id> is waiting at the node <node>.` and succeeds. Once the wait is over, a job on your application's queue takes the run on from the node it stopped at. What is stored of a wait is listed in [What a run records](../reference/run-records.md).

### The two nodes

- [`approval`](../reference/node-types.md#approval) asks a person a question and shows them a text. It leaves by `yes`, by `no`, by `none` when nobody answered in time, or by `exhausted` when there have been too many noes.
- [`delay`](../reference/node-types.md#delay) waits a set time, from 1 minute to 30 days, and leaves by `out`.

This graph drafts a news item, asks whether to publish it, and goes on two hours after the yes. It is the graph alone; `plexus:import` takes a whole [flow file](../reference/flow-file.md), where the graph is under `version.graph`.

<!-- graph: news -->
```json
{
    "schema": 1,
    "nodes": [
        {"id": "start", "type": "trigger.manual"},
        {"id": "draft", "type": "agent", "config": {"instructions": "Write a short news item about the text you are given."}},
        {"id": "review", "type": "approval", "config": {
            "question": "Publish this?",
            "show": "{{ nodes.draft.text }}",
            "limit": "3 days",
            "rounds": 3,
            "feedback_for": "draft"
        }},
        {"id": "pause", "type": "delay", "config": {"for": "2 hours"}},
        {"id": "published", "type": "output", "config": {"text": "{{ nodes.draft.text }}"}},
        {"id": "unanswered", "type": "output", "config": {"text": "Nobody answered."}},
        {"id": "dropped", "type": "output", "config": {"text": "Dropped."}}
    ],
    "edges": [
        {"from": "start", "port": "out", "to": "draft"},
        {"from": "draft", "port": "out", "to": "review"},
        {"from": "review", "port": "yes", "to": "pause"},
        {"from": "pause", "port": "out", "to": "published"},
        {"from": "review", "port": "no", "to": "draft"},
        {"from": "review", "port": "none", "to": "unanswered"},
        {"from": "review", "port": "exhausted", "to": "dropped"}
    ]
}
```

A no needs a note that says what should change. Here it goes back to `draft`, and because `feedback_for` names that agent, the agent is given its turned-down text and the note and writes again. The new draft is a new wait, its round one higher. After three noes (`rounds`) the next one leaves by `exhausted`, so the loop always ends. In a flow of your own, the node after the yes would be a `tool` node that calls your code to publish.

The package ships a flow like this one as an example, `examples/news.json`, with more before the question and no pause after the yes. A schedule starts it, the tool `read_feed` reads the last 24 hours of the feed named `laravel`, and a judge checks the draft against the feed's items before the person sees it. A second no ends its run. A news item that a morning's run missed, because the run failed or came later than the day before, is not read the next morning: give the node `read` a larger `since_hours` if you would sooner read an item twice than miss one.

Before you import it, register the tool and name the feed (see [Tools Plexus gives](../reference/extending.md#tools-plexus-gives)); without the tool the import is refused with `read: no tool is registered as "read_feed"`, and without the feed the first real run fails. If a queue worker is running already, restart it then, since a worker keeps the code and the settings it started with. The file names no provider and no model, so the flow asks the default provider of `laravel/ai`, which is OpenAI unless your `config/ai.php` names another. Put its key in `.env` before you evaluate. Then import the file, or run `php artisan plexus:examples`, which brings in the other examples too where they are not there yet. Evaluate version 1 of `news` and activate it. Its three cases bring their own news and say what the person answers, so the evaluation reads no feed and waits for nobody. Its schedule, `morning`, is off in the file, and you switch it on on the Schedules page. [What has to be running](#what-has-to-be-running) names the scheduler and the worker it needs.

A node type you write can wait too: see [Extending](../reference/extending.md#extending).

### A run that waits for a run it called

A [`subflow`](../reference/node-types.md#subflow) node calls another flow. When the called run stops to wait, for a person, a time or a run it called itself, the run that called it waits as well, at that node. The wait has the kind `run`, and its `shown` is the id of the called run.

Nobody answers it, and Plexus mails nobody about it: a person answers the called run, on that run's own page. `RunWaiting` is raised for the calling run too, and `Plexus::waiting()` lists its wait beside the others.

Once the called run has ended, the wait is closed with the answer `ended`, and a job on the queue takes the calling run on. The node leaves by `out` when the called run is `done` and by `failed` when it failed or was stopped. If the called run has been deleted meanwhile, the node leaves by `failed` with the error `The called run is no longer stored.` If the calling run is not woken when the called run ends, `plexus:schedule` wakes it at its next tick.

`Plexus::stop()` on the calling run also stops the called run if that one waits, under the same name and with the same note. If the called run waits for a run of its own, that one is stopped the same way. A called run that a job is playing at that moment is left to play on. It may still stop and ask a person, though no run waits for it any more. Stopping only the called run ends its wait, and the run that called it goes on by `failed`.

When the calling run cannot wait, because it is on a thread for one, it fails and the called run is stopped.

### A wait in a loop

An [`approval`](../reference/node-types.md#approval) or a `delay` among the steps of a [loop](../reference/node-types.md#foreach) waits once for each item that comes to it. The run waits for one item at a time, and the next item starts when this one is done. When the wait is over, the run goes on in the same item with what the earlier items gave.

An approval asks anew for each item: its rounds begin at 1, and the noes given for an earlier item do not count. Its `feedback_for` may name an agent of the same loop. An approval outside the loop that names one is refused with `feedback_for names draft, a step of the loop each_story. No note passes into a loop.` Each wait for a person is mailed to the addresses of `waits.to`, so an approval in a loop over 20 items can send 20 mails or more. A run that is stopped in a loop and sent on goes back to wait in the same item.

The box of the wait on the run's page says which item it is about, as in `At item 3 of 12 of the loop each_story.` Under "Earlier rounds" the line of such a wait opens with its item: `Item 1 of 5 · Round 1 · Answered yes by editor@example.com, 13 Dec 09:12`.

### Who answers

In the dashboard, a person whom the gates `viewPlexus` and `approvePlexus` both allow answers a wait or stops a waiting run, on the run's page or over the API. A yes may start whatever the flow does next, so no other gate stands in for `approvePlexus`. Outside the `local` environment nobody can answer there until your application defines it (see [Who may open it](dashboard.md#who-may-open-it)). The routes are described in [What waits](dashboard.md#what-waits).

From PHP, `Plexus::waiting()` lists the open waits of one flow, or of all, oldest first, and `Plexus::answer()` answers one. It asks no gate: your code decides who may call it, and gives the name that is stored with the answer.

<!-- sample: answer-a-wait -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;

// A flow may also wait for a time or for a run it called, which nobody answers.
$wait = Plexus::waiting('news')->firstWhere('kind', 'person');

// Null when nothing waits for a person.
if ($wait !== null) {
    $run = Plexus::answer($wait, yes: false, by: 'editor@example.com', note: 'Shorter.');

    $run->status;  // 'waiting' until a job on the queue takes it on
}
```

A wait from `Plexus::waiting()` comes without its `context`, the run's stored state, and the JSON of any wait leaves it out.

The first answer wins. A yes after a yes, or a no after a no, returns the run as it stands by then and starts nothing twice; the second name and note are not kept. A different answer throws `NeuroMomentum\Plexus\Exceptions\WaitAnswered`, which says what closed the wait, who did it and when. The limit is applied by the scheduled command below, so an answer that comes after the limit is still taken until that command has closed the wait.

### In the dashboard

![A run's page with the box of a run that waits for a person: the question, the text to read, a note, Yes and No, and Stop this run.](../images/waiting.png)

The page of a run that waits for a person has a box with the question, the text to read and a field for a note. The text is read as any value on the page (see "How a value is read" in [The dashboard](dashboard.md)), but nothing in it is folded, and its box scrolls. Someone whom `approvePlexus` allows presses "Yes" or "No" there. A no needs the note; a yes may have one. A reader whom it does not allow sees the question and the text, no field and no button to answer or stop, and the line "You can read this, but only someone allowed to approve can answer or stop it."

"Round 2 of 4" says how often the run has stopped at this node. With `rounds` at 3, three noes lead back, so the fourth round is the last. "Earlier rounds", under the box, lists the answers already given and their notes.

"Stop this run" asks once, with room for a note you may leave empty. "Stop the run" then ends the run as failed, and "Keep waiting" goes back. After an answer the box says who gave it and "The run goes on within a minute." Until a job has taken the run on, you can still stop it from there.

The buttons do nothing for a second after the box is drawn, so a click meant for one draft cannot answer the next. For a minute after an answer the page reads the run every second, until it waits again or ends. It reads itself again every 10 seconds while nobody has answered the wait and its tab is visible, and at once when a hidden tab is shown again. If someone else gave a different answer before you, the page says so and keeps theirs.

A run that waits for a time has a smaller box, with the time and "Stop this run". The box of a run that waits for a called run is headed "Waiting for a run" and leads to that run. In any of these boxes, when the run should have gone on five minutes ago or more, a line says so and names `php artisan plexus:schedule` and the queue worker to check.

You can see that a run waits from other pages too:

- Beside Runs, at the top of every page, stands the number of runs that wait for a person. Everyone who may view the dashboard sees it. It leads to the runs list, filtered by the status "Waiting", where the runs that wait for a time or for a run they called are listed as well.
- In the runs list, a line under "Waiting" says what each run waits for and until when.
- On the Flows page, a flow's card says how many of its runs wait, with a link to them.
- A card in the corner says that a run has started to wait for a person, and links to it. Only people whom `approvePlexus` allows get the card, and only in a tab of the dashboard that is open and visible, which looks for new waits about every 30 seconds. The card stays until you close it or open the run, or until the wait is answered.

On the canvas, the approval and the delay are under "People and time" in the list of node types. In the form of a case, "What the person answers" holds the answers an evaluation uses (see [The case set](evaluating.md#the-case-set)). The addresses to mail are the Settings page's field "A wait for a person is mailed to", a row for each address.

The box, the count and the card are described in full under [What waits](dashboard.md#what-waits).

### Telling someone

When a run starts to wait for a person, Plexus mails the addresses of `waits.to`: `PLEXUS_WAITS_TO` in the environment, one address or several with commas between them, or the value set over it on the [Settings](settings.md) page. While it is empty, nobody is mailed. A wait for a time or for a called run is never mailed.

The subject is `Approval needed: <flow name>, answer by <time>`, as in `Approval needed: Morning news, answer by 27 Dec 09:00 UTC`, with the time in your application's time zone and that zone after it. A wait with no time limit has the subject `Approval needed: <flow name>`. The mail holds the flow's name, the time limit where there is one, the round after the first, the run's id, the question, the text shown to the person and a button to the run's page with the address under it. It also has a plain-text part.

The text is what the person is asked to judge, and it may hold personal data. The mail holds it whole up to 20,000 characters. A longer text is cut there, and a sentence under it says how many characters are shown. You change the limit with `waits.shown_characters` in `config/plexus.php`, or on the [Settings](settings.md) page in "The most a wait's mail shows, in characters". `plexus.redact_steps` does not change the text, so give `waits.to` only the addresses of people who may read it.

The mail is sent at once, inside the request or the job that played the run. Give your mailer a short `timeout`, or a slow mail server holds that request. A mail that cannot be sent is reported to your exception handler, and the run waits all the same.

The link opens the run's page. Nothing in the mail answers the wait by itself. Someone the dashboard's gates refuse gets a 403 from Plexus; sending a guest to a sign-in page is the job of your own middleware, listed in `plexus.middleware` (`['web']` by default). When a job or the console plays the run, the link's host comes from `app.url`. When a web request plays it, the link takes that request's host, so set your application's trusted hosts, as for any link you mail. With the dashboard turned off, the mail names the run and the flow and has no link.

To change how the mail looks, put a file of your own at `resources/views/vendor/plexus/waiting.blade.php`. The plain-text part is replaced at `resources/views/vendor/plexus/waiting_text.blade.php`, and the head and the foot that the HTML of all the package's mails shares at `resources/views/vendor/plexus/mail/layout.blade.php`. Begin each as a copy of the package's file of that name under `vendor/neuromomentum/plexus/resources/views/`, since `php artisan vendor:publish --tag=plexus-views` copies the digest's view alone. An HTML view of your own has to escape what it shows, since the question and the text came from a run.

A `waiting.blade.php` of your own written before 0.5.8 goes on working, and the mail has the package's plain-text part beside it. That view's `shown` is now the text cut at the limit with no mark inside. Its `cut` is null when the text is whole and `['shown' => 20000, 'of' => 48213]` when it was cut, so print your mark from `cut`.

The card in the corner of the dashboard reaches only someone who has the dashboard open (see [In the dashboard](#in-the-dashboard)). To tell people some other way, listen to `NeuroMomentum\Plexus\Events\RunWaiting`. It is raised each time a run starts to wait, after the wait is stored, for a time or a called run as well as for a person:

<!-- sample: run-waiting-listener -->
```php
<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use NeuroMomentum\Plexus\Events\RunWaiting;

Event::listen(function (RunWaiting $event) {
    if ($event->wait->kind !== 'person') {
        return;  // a time or a called run: there is nobody to tell
    }

    // Log it, or hand it to your chat or your ticket system.
    Log::info('A run waits for an answer', [
        'question' => $event->wait->question(),
        'link' => route('plexus.shell', ['view' => 'runs/'.$event->run->getKey()]),
    ]);
});
```

The route `plexus.shell` exists only while the dashboard is on.

A queued listener puts the whole event in the queue's payload, the run's stored state with it, so keep the listener plain and let it dispatch a job of your own with the run's id.

### Stopping a run that waits

`Plexus::stop($run, by: 'editor@example.com', note: 'No longer news.')` ends a waiting run, as "Stop this run" on the run's page (`POST api/runs/{id}/stop`) does for a person whom `approvePlexus` allows. The note is optional. The run becomes `failed` with the failure `stopped` and the error `The run was stopped by <name>.`, and `RunEnded` is raised, save for a draft's run from the editor and a run it called (see [Background runs](background-runs.md)). A run that waits for a time or for a run it called can be stopped too.

A run can also be stopped after its wait was answered, while no job has taken it on yet. The wait then keeps that answer, and the note of the stop is dropped, so the run's page asks for none. When the answer came after the page was read, the page still takes a note, and says once the run is stopped that the note was not kept.

`plexus:prune` never touches a run that waits. A stopped run is kept until `retention_days` after its stop, however long it waited.

### A stopped run goes on

A stopped run can be sent on with "Go on" on its page, by one whom `approvePlexus` allows, or with `Plexus::goOn()` (see [A failed run goes on](background-runs.md#a-failed-run-goes-on), which also says when a run cannot). It goes back to wait at the step it was stopped at, and the steps already done are not played again. For a run stopped in a loop the line under the button names the item, as in `Go on puts this run back to wait at the step approve_post at item 3 of 12, with version 10.`

It gets a new wait row and a new open step, made from the state its stop kept, and the old rows stay as the record of the stop. `RunWaiting` is raised, so an approval is mailed again, and a person has a new limit of the length the first had. The round stays the same. An answer given before the stop is not taken on: the question is asked again, and the old answer stays under "Earlier rounds". A `delay` keeps its time, and when that time has passed the run goes on at once. A node type of your own that waits is not run again: its `resume()` is called when the answer comes.

A called run that was stopped with its caller goes back to wait with it, where it can go on. When the called run has ended meanwhile, or cannot be sent on, the caller takes its ending at once. A called run can also be sent on alone, and its ending wakes nobody while its caller is stopped.

The fences are asked of it as [A run that goes on](fences.md#a-run-that-goes-on) says. The run needs a queue that plays a job later, since a job has to take it on.

### What has to be running

An answer hands the run to the queue by itself. A wait that ends by its limit or its time needs the scheduler for that, so both of these have to be running:

- `php artisan plexus:schedule`, every minute from your application's scheduler. It closes the waits whose limit or time has come and those for a called run that has ended, and hands over again an answer that no job took within `plexus.queued.expire_minutes`. Schedule it even if none of your flows has a schedule (see [Housekeeping](../reference/housekeeping.md#housekeeping)).
- A queue worker, on a connection that plays a job later, such as `database` or `redis` (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)). The connection is the one `PLEXUS_QUEUE_CONNECTION` names. Left out or set but empty, it is your application's default connection; left out, with a Laravel 13 queue route for the job, it is the one the route names. The job goes to the queue `plexus.queued.queue` names (`PLEXUS_RUNS_QUEUE`), or else the one `PLEXUS_QUEUE` names, so a worker has to listen to that one. The connection's `retry_after` must be longer than the flow's seconds (its `time_limit`, or `plexus.queued.time_limit`) plus 30 (see [Running a flow in the background](background-runs.md#running-a-flow-in-the-background)).

On a connection that would play the job at once or never, such as `sync`, a run fails when it reaches the wait: "A run cannot wait where no queue can take it on later."

When a run should have gone on five minutes ago or more and has not, the run's page says so and names the command and the worker to check, and the runs list says how many minutes late the run is. `GET api/runs/{id}` gives the page's sentence in `late`.

### The hour that comes twice in autumn

This concerns you only if your application's own timezone (`app.timezone`) changes its clocks. An application whose `app.timezone` is `UTC` has no such hour.

Plexus stores the limit of an answer, or the time waited for, as your application's clock shows it, with no offset. In the hour that comes twice, the same stored time stands for two moments, and `plexus:schedule` closes the wait at the first. In Vilnius on 25 October 2026 the hour from 03:00 to 04:00 comes twice. A wait that should end in the second pass ends in the first one, an hour early. A wait of an hour or less that also began in the first pass ends at once: an approval with a limit of one hour, asked at 03:30 in the first pass, is closed at the next minute, and the run goes on by `none` though nobody had time to answer. A `delay` of 30 minutes begun at 03:40 is cut short the same way.

If your application cannot run in UTC, give an approval a limit of at least two hours, so that a person has at least one. For a `delay` there is no such way round it. Do not change `app.timezone` for this alone on an application that already holds data: the times stored in its tables, Plexus's and your own, would be read in the new timezone.

### In a flow with a chat trigger

A chat turn is answered inside its request, so it cannot wait. Saving, importing or activating a graph with a chat trigger and a node that waits is refused with "a flow with a chat trigger may hold no node that waits". A run that your code starts on a thread fails if it reaches a wait, whatever its trigger: "A run on a thread cannot wait."

### In an evaluation

An evaluation never waits and mails nobody. A case says what the person answers at each `approval` in its key `approvals`, and a `delay` passes at once. The rules are under [The case set](evaluating.md#the-case-set).

### If your code reads a run's status

Code that shows statuses in words of its own needs two more: the status `waiting`, and the failure `stopped` of a run that was stopped. Code that retries every run that is not `done`, or reports it as a failure, has to let `waiting` through. Such a run may still end `done`, and a retry would start, and pay for, a second run while the first waits. A stopped run can be sent on, and then it waits again and ends again.

When a run goes on after a wait, the flow's budget, breaker and prices are checked again. If one of them refuses, the run ends `failed` with that reason (`budget`, `resting` or `unpriced`) as its failure.

### What it does not do

The mail to `waits.to` is the only one Plexus sends about a wait, and there is no reminder. No console command answers a wait or stops a run. Only a flow without a chat trigger can wait.
