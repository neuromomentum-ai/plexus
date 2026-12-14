# Triggers

This page describes how a flow is started by something that happens in your application: a record is created, updated or deleted, or a Laravel event is raised. It covers how your code names what a flow may start at, what goes into the run, how a new trigger watches before it starts anything, and what is not heard. It is for the developer who connects a flow to the application and for the person who turns its trigger on.

## A flow started by a record or an event

A record is an Eloquent model. Plexus calls it a record, since a node's `model` is the AI model it calls. Your code names the record, or the Laravel event, and the fields that may go into a run. A flow's trigger picks that name, and each event then asks for one run of the flow on the queue.

A new trigger only watches. It records what it would have started, and starts nothing until a person turns it on (see [A new trigger only watches](#a-new-trigger-only-watches)).

You need a queue with a worker (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)) and the migration `2026_12_14_000001_create_plexus_listeners_and_firings_and_add_chain_run_id_to_plexus_runs` (see [Installing](../reference/installation.md#installing)). Until it has run, no event is heard, and a version that starts at one is not activated: `A version that starts at a record or an event cannot be activated here yet: run the migrations.`

### Naming a record and an event

Name them in a service provider's `boot()`:

<!-- sample: name-a-record -->
```php
<?php

use App\Models\Order;
use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::record('orders', Order::class, fields: ['id', 'status', 'total']);
```

<!-- sample: name-an-event -->
```php
<?php

use App\Events\OrderPaid;
use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::event('order-paid', OrderPaid::class, fn (OrderPaid $event) => [
    'order' => $event->order->id,
    'total' => $event->total,
], version: '1');
```

Both calls take the same four arguments:

- `name` is what a flow's trigger calls it: 1 to 64 letters, digits, `-` and `_`. The same name given again replaces the first. A record and an event may share a name.
- `class` is the class of the model or of the event. For an event it may also be an interface that your events implement. One class may have several names, each with its own fields.
- `fields` are, for a record, the names of its attributes and accessors, at least one. For an event it is a closure that is given the event and returns the fields as an array.
- `version` is a text of your own, and you may leave it out. Give every event one from the start: [When it watches again](#when-it-watches-again) says why, and one added later sends a trigger that is on back to watching.

A name or a field that does not fit throws `\InvalidArgumentException` with one of these sentences:

- `A source's name is 1 to 64 of A-Z, a-z, 0-9, _ and -: "paid orders".` A source is a record or an event that your code has named.
- `A record names at least one field.`
- `A field's name is a letter or _ and then letters, digits or _, 64 at most: "first name".`

Naming a source reads no database and loads no class. Keep the calls in a service provider, because a queue worker and the console boot it too, and what they save is then heard. A controller's code does not run there. A worker keeps the code it started with, so restart it after you name a source or change one.

### What goes into a run

Of a record, only the fields you named are read, stored and sent. This is the input of a run started by an update of order 4711:

<!-- input: record -->
```json
{ "record": "orders", "event": "updated", "key": "4711",
  "fields": { "id": 4711, "status": "paid", "total": 129.5 },
  "changed": ["status"] }
```

`key` is the record's key, always a text. `changed` lists the named columns that this save changed, and is empty for `created` and `deleted`. An accessor is never in it, also when its value has changed, so name the column it is computed from as well. The fields of a deleted record are as it held them.

Of an event, what your closure returns is the whole of `fields`:

<!-- input: event -->
```json
{ "event": "order-paid", "fields": { "order": 4711, "total": 129.5 } }
```

A record's field is read as your application reads it, with its casts and accessors. So an attribute with the `encrypted` cast goes out decrypted, and is stored so with the run and in what a watching trigger records. `$hidden` holds nothing back. A backed enum is written as its value, and a `decimal` cast as a text such as `"129.50"`.

A date is written as ISO 8601 in UTC. In an application on the timezone `Europe/Vilnius`, the date 14 December 2026 goes out as `2026-12-13T22:00:00.000000Z`. Where the day matters, name an accessor that gives it as a text.

Check these in the fields you name:

- A column that the database fills with a default is null in a `created` event, since the model does not hold the value yet. A name the record does not know is null too, so check what your spelling gives while the trigger watches.
- A relation is no value, and neither is a model or an Eloquent collection that an accessor returns. The event is reported and starts nothing: `The field customer of the record orders is a relation: only a value can go into a run.` Name an accessor that gives the value you need.
- An event's closure is given your application's own event, so what it loads stays loaded there. Name values in what it returns: a model there writes all its visible attributes into the run. Anything but an array, or an array that JSON cannot hold, is reported as `The event order-paid must answer its fields as an array.`

When something goes wrong while Plexus reads the fields, looks for the flows or asks for a run, the exception is passed to Laravel's `report()`. Where a database statement that may hold your record's values failed, the report holds its SQL and the error's code, and leaves out the values and the database's own message. Any other exception of an accessor, a cast or a closure of yours is reported as it is, with its message. Your save goes on, and so does your event.

### The trigger in a flow

A graph that starts at a record or an event holds one of these two nodes as its trigger:

<!-- node: record -->
```json
{"id": "start", "type": "trigger.record", "config": {"record": "orders", "on": ["created", "updated"]}}
```

<!-- node: event -->
```json
{"id": "start", "type": "trigger.event", "config": {"event": "order-paid"}}
```

`on` lists one to three of `created`, `updated` and `deleted`. The trigger passes the run's input on, so a later node reads a field as `{{ input.fields.total }}`. [Node types](../reference/node-types.md#triggerrecord) has every setting.

The run's input has no `text`. An `agent` node's `prompt` and a `classify` node's `input` are `{{ input.text }}` unless you write them, and the model would then be asked with an empty text. Write them, for example `Order {{ input.fields.id }} is {{ input.fields.status }}.` A `judge` node is always shown the input's `text` beside the reply, and here it is empty. Give a judge the fields in its `subject`: that example, and `{{ last.text }}` after it.

A graph whose trigger does not fit is refused:

- `no record is registered as "orders"`
- `no event is registered as "order-paid"`
- `on must list one to three of created, updated and deleted, each once`

Such a version goes live as any other does, evaluated first when it calls a model. In a case of its evaluation, write the turn as an object that holds the run's input beside an empty `text`:

<!-- turn: record -->
```json
{"text": "", "record": "orders", "event": "updated", "key": "4711",
 "fields": {"id": 4711, "status": "paid", "total": 129.5}, "changed": ["status"]}
```

Every turn must have a `text`. Leave it empty, since no run that a trigger starts has one, and the evaluation then asks what the live run will ask.

### When a run starts

A run is asked for after the commit. While a database transaction is open, the event waits for it. A rollback drops the event, and a transaction that Laravel tries again is heard once, for the attempt that committed. With no transaction open, the event is handled at once.

Each event asks for one run of every flow whose active version listens to it and whose trigger is on. Each save that changes the record is an event of its own: three of them in one transaction give three runs, each with the fields as that save left them.

An update is an event whichever column it changed. When it changed only columns you did not name, `changed` is empty and a run starts all the same.

The run is a queued run, so everything said of one in [Running a flow in the background](background-runs.md#running-a-flow-in-the-background) holds. Its `triggered_by` is `record` or `event`. Its `caller` names the source, `record:orders` or `event:order-paid`. It has no key, so two events are always two runs. Only a run refused as the trigger asked for it has one (see [What a run records](../reference/run-records.md#what-a-run-records)).

On a queue connection that no worker plays, such as `sync`, which would play the run inside your request, a trigger that is on starts nothing and stores nothing. [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus) names the drivers. A trigger that only watches records its events there too.

### What an event costs

Plexus does its part in the process that saved the record or raised the event, so your code waits for it. Each event sends one query for each name its class has, to find the flows that listen. It is sent also when none does. With the `database` cache store the first event of a request or a job sends one more, the read of the cache key `plexus:listeners-table`. For each flow it finds, Plexus reads the flow and its active version, two queries more. The rest depends on the trigger's mode (see [A new trigger only watches](#a-new-trigger-only-watches)):

- One that is off costs nothing more.
- One that only watches sends three or four statements more.
- One that is on asks the fences, stores the run and hands its job to the queue. Where the flow has `limits`, it may first wait for that flow's lock, at most one second. After that it goes on without the lock, and the fault is reported.

Plexus reads the fields at every event it hears, before it looks for the flows. So an accessor that sends a query costs that query also when no flow listens, when the trigger is off and before the migration has run.

An event that is recorded or that starts a run stores a row that names its flow, so it also waits while another process holds the flow's own row. An activation or a change of the settings holds that row for a moment. A save of a case in the dashboard holds it for as long as your checks take. The event's row names the active version too, and that version's row is held in the same way while an evaluation of it is started or played again in the dashboard, ends, or has its result changed by an overrule. Keep a check that calls a model out of a flow that listens, or save its cases and evaluate it while little happens. On PostgreSQL nothing ends this wait unless you set a timeout there, such as `lock_timeout`. MariaDB and MySQL give up after `innodb_lock_wait_timeout`, and the fault is then reported: the event starts no run and is not recorded.

When the queue or the database that Plexus uses cannot be reached, your code waits until the connection fails, which may take the whole of its timeout.

The wait for a lock comes again for each record saved and each such flow. A loop that saves a hundred orders while a lock is held may wait for a hundred seconds, so put an import inside `Plexus::withoutTriggers()` (see [What is not heard](#what-is-not-heard)).

While the queue cannot take a job, each event stores a run that has `failed` with the failure `queue`, and raises `RunEnded`. These runs are not held to one a minute, as refused ones are.

### A new trigger only watches

A trigger has one of three modes. One that nobody has set is in `trial`.

| Mode | What an event does |
| --- | --- |
| `trial` | It is recorded with the input its run would have had, decrypted values included, and the flow's count goes up by one. Nothing is started. |
| `on` | It asks for a run. |
| `off` | Nothing. It is not recorded either. |

The newest 100 recorded events of each flow are kept. Other pages, and what `plexus:prune` prints, call such an event a firing. The count says how many there were since the trigger was last set to watch or, where nobody has set it, since the flow went over to this trigger. A new version with the same trigger goes on with the count.

The flow's page in the dashboard shows the count and the recorded events, the newest first. It shows both only while the trigger watches and your code names the record or the event as it did when the version was made (see "What a watching trigger recorded" in [The dashboard](dashboard.md)). Read them before you turn the trigger on, to see what would go out and how often.

A trigger that is on spends money with nobody pressing anything. Each event then starts a run, and a run that calls a model costs money. Set a limit and a budget on the flow first (see [The fences and the chain](#the-fences-and-the-chain)).

On the flow's page the trigger is turned on, off or back to watching by those whom the gate `triggerPlexus` allows, the gate for a flow's times (see [Who may open it](dashboard.md#who-may-open-it)). The console does the same, here for the flow `follow-up`: `php artisan plexus:settings follow-up --trigger=on`. The new mode holds from the next event. No new version is made, and the change is kept in [the settings' history](fences.md#the-settings-history). Events recorded while the trigger watched are not played afterwards. They stay stored until `plexus:prune` deletes them after `retention_days`.

The mode is kept in the flow's settings, under `settings.trigger` (see [The flow file format](../reference/flow-file.md#the-flow-file-format)). Two things follow from that:

- Whoever saves the settings whole without `trigger` sends it back to watching. `php artisan plexus:settings <flow> <file>` does so with a file written before the trigger was turned on, and so does a seeder that calls `$flow->update(['settings' => [...]])`.
- A flow file carries the mode, and an import that makes the flow takes it. Where the file says `on` and the trigger is the same there, runs start as soon as the version is activated, with no watching first.

### When it watches again

A mode belongs to the trigger it was given to. A new version with the same trigger keeps it, so a trigger that is on stays on when you change an agent's instructions, and an earlier version whose trigger was on turns it on again as it goes live, which the dialog that activates it says. A new version whose trigger differs watches until a person turns it on, also when the earlier one was off. A trigger differs when:

- the node names another record or event, or lists other events in `on` (the same ones in another order too);
- your code names the record with another class, other fields or another `version`;
- your code names the event with another `version`.

Such a change in your code reaches the active version too, as soon as the code is deployed. A trigger that was on goes back to watching. A trigger that was off stays off and records nothing. Until the flow has a version made with the new code, its trigger can be turned off or set to watch, and turning it on is refused: `What the application registers now is not what this version was made with, so its trigger cannot be turned on: make a new version.` To go on, draft the flow again, evaluate it if it calls a model, activate it and turn its trigger on (see [Extending](../reference/extending.md#extending) on a component's version). If you change the code back instead, so that it names the record or the event as the active version was made with, a trigger that was on is on again as soon as that code is deployed, with no one pressing anything and no row in the settings' history.

An event is compared by its `version` alone. Plexus cannot see that you changed the closure or the class. If you change either and leave the `version` as it was, a trigger that is on stays on, and fields that no evaluation saw go into its runs. Give the event another version in the same change: `Plexus::event('order-paid', OrderPaid::class, $fields, version: '2')`.

The same goes for a record whose accessor or cast you rewrite. Its fields are compared by their names, so give `Plexus::record()` another `version`.

When you activate an earlier version again, its trigger has the mode it was given, unless another trigger of the flow has been set since.

### The fences and the chain

A run that a trigger asks for meets [the flow's fences](fences.md) as every queued run does. All the runs of one named record or event have the same `caller`, so a limit `by: caller` counts all orders together: with `max` 20 and `per_hours` 1, the next order within the hour starts nothing once 20 runs are counted, whichever orders they are for. A run that failed is not counted, though the model calls it made were paid for, so set a budget beside the limit.

A start that a fence refuses is stored as a run with the status `refused` and its reason in `failure`, at most one for each flow, reason and minute. `RunEnded` is raised for each one stored. Five hundred saves in a minute, all refused by a spent budget, leave one row, so the refused runs do not tell how many events were refused. A run that was queued and is refused as its job takes it is a row of its own each time.

A flow whose tool saves the record it listens to sets itself off again. The run it starts belongs to the same chain, and a chain may be 5 deep unless you set another bound. The start that would go deeper is stored as refused too, with the reason `chain`, at most once a minute. Only the depth is bounded: a run whose tool saves three records starts three runs. See [A tool that starts a flow](../reference/extending.md#a-tool-that-starts-a-flow) for the bound and [What a run records](../reference/run-records.md#what-a-run-records) for what a run stores of its chain.

A chain is followed only in the process that plays the run. A job that a tool or a listener puts on the queue, and that saves the record later in another process, begins a chain of its own at depth 0. The bound does not see a flow that sets itself off that way. Its limits and its budget still do.

Do not name the events that Laravel raises as it works, such as `QueryExecuted`, `MessageLogged`, `JobProcessing` or `JobProcessed`. The worker that plays the run raises them again, outside the run, so each run starts the next one in a chain of its own that no bound stops. The count of a trigger that only watches shows how often an event comes.

### What is not heard

- What happens inside `Plexus::withoutTriggers()`. Use it for a seeder or an import that touches many rows: `Plexus::withoutTriggers(fn () => $import->run())`. It returns what the closure returns. A job that the closure puts on the queue is heard when a worker plays it.
- A change for which Eloquent raises no event: one made inside `Order::withoutEvents()`, a quiet one such as `saveQuietly()`, a query's `update()`, `delete()` or `insert()`, rows that the database deletes or changes by a foreign key, and whatever another program writes to it.
- A subclass of the class you named. Name it as well when its events should start a flow.
- The events `restored` and `forceDeleted`. Restoring a record saves it and is heard as `updated`. Deleting one for good is heard as `deleted`, and so is a soft delete.
- What a run of an evaluation does while it is played. It may save a record, and no flow is started or recorded for it (see [Playing an evaluation](evaluating.md#playing-an-evaluation)). What a check of yours does while it is called is not heard either, wherever it is called. What a job that a tool or a check put on the queue does is heard when a worker plays it in another process, and so is an event that Laravel raises at a later commit (see [Rare cases](#rare-cases)). Each starts a real run of a flow that listens with its trigger on, and is recorded where the trigger only watches.

### Rare cases

When Plexus reads a field:

- Plexus reads a record from a copy, so your own model stays as it was. An accessor that uses a relation gets it from the database at that moment, which costs a query. A relation you changed and have not saved is not in it, and neither are rows that a later listener of the same save stores. Of a deleted record the query is sent after its row is gone.
- With `Model::preventLazyLoading()` on, such an accessor works for a record that your code created, or loaded alone with `find()` or `first()`. It is reported, and the event starts nothing, for a record loaded together with others, and when the accessor goes on to a relation of several related records. Newer versions of Laravel guard a record read by `cursor()` too, so it is reported there as well. Laravel 12 does not, and the accessor works.
- A record that your code loaded with some of its columns gives null for the others. With `Model::preventAccessingMissingAttributes()` on, its update or its soft delete is reported and starts nothing.
- A field that gives a plain array of models writes the visible attributes of each into the run.
- An accessor that keeps its answer in a static variable keeps the one Plexus read too.
- The copy of a pivot model has no parent. A field that reads the parent gives null, and a timestamp column that the parent names otherwise goes out as it is stored.
- On PostgreSQL a query that fails aborts the transaction it was sent in. When an accessor sends such a query while Plexus reads it, your open transaction cannot go on.

When Plexus hears an event:

- A record's key longer than 191 characters is cut in what a watching trigger records. The run's input holds it whole.
- Laravel asks the listeners of an event in order, and stops at one that throws or returns false. When a listener or an observer of yours does so before Plexus is asked, the event is not heard.
- A model may map `created`, `updated` or `deleted` to an event class of its own in `$dispatchesEvents`. When a listener of that class returns a value, Laravel does not raise the model's own event, and Plexus hears nothing. Name that class with `Plexus::event()` instead.
- When a `DB::afterCommit()` callback of yours throws, Laravel calls none of the callbacks after it, Plexus's included.
- With several database connections, a record waits for the transaction on its own connection and then for one open on the connection Plexus uses. When that second one rolls back, the event is dropped, though the record stays saved. An event waits for every transaction that was open when it was raised, and a rollback of any of them drops it. Once all of them have committed, it waits for one open on the connection Plexus uses, as a record does.
- An event marked `ShouldDispatchAfterCommit` is raised by Laravel at the commit. What counts for Plexus is then the moment of the commit. When it comes after the closure of `Plexus::withoutTriggers()` has ended, the event is heard, though it was raised inside. When it comes after the run that raised the event was played, the event belongs to no chain. When it comes after an evaluation has played the run, or after a check has answered, the event is heard and may start a real run. Plexus calls the checks inside a transaction of its own when it stores a changed case set, for example, or activates a version, so this happens to a check with no transaction of yours.
- What Plexus saves or raises as it handles an event is not heard. What a listener of yours saves at `RunEnded` is heard, and belongs to the chain of the run that ended.
- Under Laravel Octane, a source named while a request is handled, and not in a service provider, may get one more listener at each such request, and each listener asks for a run.

### What it does not do

A trigger asks nothing about the fields, and two events close together start two runs. Where only some events matter, put a [condition](../reference/node-types.md#condition) right after the trigger, so the other runs end before they call a model. This one lets a new order through by `new`, and an update by `changed` when a column you named has changed. Lead both ports to the next node:

<!-- node: changed -->
```json
{"id": "changed", "type": "condition", "config": {"cases": [
  {"port": "new", "path": "input.event", "equals": "created"},
  {"port": "changed", "path": "input.changed.0", "exists": true}
]}}
```

The first case is needed because `changed` is empty for `created`. It is empty for `deleted` too, so a trigger that listens to `deleted` needs a case for it as well.

A trigger does not catch up: an event that came while it was off starts no run later.
