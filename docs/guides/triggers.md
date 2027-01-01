# Triggers

This page describes how a flow is started by something that happens in your application: a record is created, updated or deleted, a Laravel event is raised, a run of a flow ends, or your application hands over a mail. It covers how your code names what a flow may start at, what goes into the run, which events count and which of them make one run together, how a new trigger watches before it starts anything, and what is not heard. It is for the developer who connects a flow to the application and for the person who turns its trigger on.

## A flow started by a record, an event, a flow's end or a mail

A record is an Eloquent model. Plexus calls it a record, since a node's `model` is the AI model it calls. Your code names the record, or the Laravel event, and the fields that may go into a run. A flow's trigger picks that name, and each event then asks for one run of the flow on the queue. A trigger may also hold [conditions](#only-some-events-start-a-run), so that only some events count, and a [window](#one-run-for-several-events), so that the events of one record within a few seconds make one run.

The end of a flow's run can start a flow too. Your code names nothing for it: the trigger names the flow it listens to and the fields of its output that may go into a run (see [When a flow's run ends](#when-a-flows-run-ends)). Such an ending is an event like the others on this page, except that it has no window.

A mail can start a flow as well. Your application receives it and hands it over with `Plexus::received()`, and each flow that listens to its mailbox is asked. [When a mail arrives](#when-a-mail-arrives) says how, and where a mail differs from the events on this page.

A node of another flow can play a flow that starts at any of these, whether its trigger is on or only watches. Such a run's `triggered_by` is `subflow`, and its `caller` is `flow:<slug>`, the slug of the flow that calls (see [A flow that calls a flow](building-a-flow.md#a-flow-that-calls-a-flow)).

An agent outside your application can call such a flow as a tool too, once you offer it, whatever the mode of its trigger. The run's `triggered_by` is then `mcp` (see [Outside agents](outside-agents.md)).

A new trigger only watches. It records what it would have started, and starts nothing until a person turns it on (see [A new trigger only watches](#a-new-trigger-only-watches)).

You need a queue with a worker (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)) and the migration `2026_12_14_000001_create_plexus_listeners_and_firings_and_add_chain_run_id_to_plexus_runs` (see [Installing](../reference/installation.md#installing)). Until it has run, no event is heard, `Plexus::received()` answers an empty list, and a version with one of these triggers is not activated: `A version that starts at a record, an event, the end of a flow's run or a mail cannot be activated here yet: run the migrations.` A trigger with a window also needs your application's scheduler to run `plexus:schedule` every minute (see [Housekeeping](../reference/housekeeping.md#housekeeping)).

### Naming a record and an event

Name them in a service provider's `boot()`:

<!-- sample: name-a-record -->
```php
<?php

use App\Models\Order;
use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::record('orders', Order::class, fields: ['id' => 'integer', 'status' => 'string', 'total']);
```

<!-- sample: name-an-event -->
```php
<?php

use App\Events\OrderPaid;
use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::event('order-paid', OrderPaid::class, fn (OrderPaid $event) => [
    'order' => $event->order->id,
    'total' => $event->total,
], version: '1', holds: ['order' => 'integer', 'total' => 'number']);
```

Both calls take the same first four arguments, and an event may have two more:

- `name` is what a flow's trigger calls it: 1 to 64 letters, digits, `-` and `_`. The same name given again replaces the first. A record and an event may share a name.
- `class` is the class of the model or of the event. For an event it may also be an interface that your events implement. One class may have several names, each with its own fields.
- `fields` are, for a record, the names of its attributes and accessors, at least one. A name may come as a key with its type as the value: `string`, `number`, `integer` or `boolean`, or one of these with `[]` after it for a list. A name with no type is of any type. The types do not enter the record's version. For an event, `fields` is a closure that is given the event and returns the fields as an array.
- `version` is a text of your own, and you may leave it out. Give every event one from the start: [When it watches again](#when-it-watches-again) says why, and one added later sends a trigger that is on back to watching.
- `subject` is for an event alone, and you may leave it out. It is a closure that says which events belong together (see [A record or an event that starts a flow](../reference/extending.md#a-record-or-an-event-that-starts-a-flow)).
- `holds` is for an event alone, and you may leave it out. It names the fields your closure returns, as a record's `fields` do, each with a type or without one. It tells the dashboard what a run is given. Plexus does not check what the closure returns against it, and it does not enter the event's version.

A name, a field or a type that does not fit throws `\InvalidArgumentException` with one of these sentences:

- `A source's name is 1 to 64 of A-Z, a-z, 0-9, _ and -: "paid orders".` A source is a record, an event or a mailbox that your code has named.
- `A record names at least one field.`
- `A field's name is a letter or _ and then letters, digits or _, 64 at most: "first name".`
- `A field's type is string, number, integer or boolean, with [] after it for a list: "int" for id.`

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

A record's field is read as your application reads it, with its casts and accessors. So an attribute with the `encrypted` cast goes out decrypted, and is stored so with the run, in what a watching trigger records and in an event that waits for a window to end. `$hidden` holds nothing back. A backed enum is written as its value, and a `decimal` cast as a text such as `"129.50"`.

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

`on` lists one to three of `created`, `updated` and `deleted`. Both nodes also take `when` and `coalesce_seconds` (see [Only some events start a run](#only-some-events-start-a-run)). The trigger passes the run's input on, so a later node reads a field as `{{ input.fields.total }}`. [Node types](../reference/node-types.md#triggerrecord) has every setting.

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

Every turn must have a `text`. Leave it empty, since no run that a trigger starts has one, and the evaluation then asks what the live run will ask. For a flow trigger the rest of the turn is the input shown under [When a flow's run ends](#when-a-flows-run-ends), and for a mail trigger the one under [When a mail arrives](#when-a-mail-arrives).

### When a run starts

A run is asked for after the commit. While a database transaction is open, the event waits for it. A rollback drops the event, and a transaction that Laravel tries again is heard once, for the attempt that committed. With no transaction open, the event is handled at once.

Each event asks for one run of every flow whose active version listens to it and whose trigger is on, if the event meets the trigger's conditions. Each save that changes the record is an event of its own: three of them in one transaction give three runs, each with the fields as that save left them. A trigger with a window makes one run of the three.

An update is an event whichever column it changed. When it changed only columns you did not name, `changed` is empty, and a trigger without conditions starts a run all the same.

The run is a queued run, so everything said of one in [Running a flow in the background](background-runs.md#running-a-flow-in-the-background) holds. Its `triggered_by` is `record`, `event` or `flow`. Its `caller` names the source: `record:orders`, `event:order-paid` or, by the slug of the flow whose run ended, `flow:orders`. The run of a mail trigger has `mail` and `mailbox:support`, and its key is made from the mail's (see [When a mail arrives](#when-a-mail-arrives)). The run of another trigger without a window has no key, so two events are two runs. A run that a window gathered events for has the key `firing:{id}`, and a run refused as the trigger asked for it has a key too (see [What a run records](../reference/run-records.md#what-a-run-records)).

On a queue connection that no worker plays, such as `sync`, which would play the run inside your request, a trigger that is on starts nothing and stores nothing. A mail trigger still asks for its run there (see [When a mail arrives](#when-a-mail-arrives)). [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus) names the drivers. A trigger that only watches records its events there too.

### What an event costs

Plexus does its part in the process that saved the record or raised the event, so your code waits for it. Each event sends one query for each name its class has, to find the flows that listen. It is sent also when none does. With the `database` cache store the first event of a request or a job sends one more, the read of the cache key `plexus:listeners-table`. For each flow it finds, Plexus reads the flow and its active version, two queries more. The begin and the commit of a transaction are not counted here. The rest depends on the trigger's mode (see [A new trigger only watches](#a-new-trigger-only-watches)):

- One that is off costs nothing more. In any mode an event that does not meet the trigger's conditions costs nothing more either.
- One that only watches sends four or five statements more, on SQLite three or four. With a window it sends one more, which looks for an event of the same record recorded within the window. When it finds one it sends two in all.
- One that is on asks the fences, stores the run and hands its job to the queue. Where the flow has `limits`, it may first wait for that flow's lock, at most one second. After that it goes on without the lock, and the fault is reported. A start that joins a chain also reads the chain's budget, and its sum where there is one.
- One that is on and has a window keeps the event until the window ends. The first event of a window sends three statements, on SQLite two, and a later one two. On MariaDB and MySQL an event that is equal to the one that waits sends seven. For an event whose run would join a chain, Plexus also reads the chain's budget, and its sum where there is one, before it keeps the event. The fences and the queue are asked later, by `plexus:schedule`.

Plexus reads the fields at every event it hears, before it looks for the flows. It calls the closure of an event's subject then too, where you gave one. So an accessor or a closure that sends a query costs that query also when no flow listens, when the trigger is off and before the migration has run.

An event that is recorded, that waits for a window to end or that starts a run stores a row that names its flow, so it also waits while another process holds the flow's own row. An activation, a change of the settings and a save of a case in the dashboard each hold that row for a moment. The event's row names the active version too, and that version's row is held for a moment while an evaluation of it is started or played again in the dashboard, ends, or has its result changed by an overrule. The checks of a flow's cases are called before these rows are taken, so a check that calls a model does not usually make an event wait. It can when the cases change just as an evaluation is started or a version's mark is settled (see [The gate](evaluating.md#the-gate)): they are then read again, and their checks called again, while the version's row is held. An activation or an import inside a transaction of your own holds the flow's row until that transaction ends. On PostgreSQL nothing ends this wait unless you set a timeout there, such as `lock_timeout`. MariaDB and MySQL give up after `innodb_lock_wait_timeout`, and the fault is then reported: the event starts no run and is not recorded. When `plexus:schedule` records or starts an event of that flow that waited for its window, it waits for the flow's row as well.

When the queue or the database that Plexus uses cannot be reached, your code waits until the connection fails, which may take the whole of its timeout.

The wait for a lock comes again for each record saved and each such flow. A loop that saves a hundred orders while a lock is held may wait for a hundred seconds, so put an import inside `Plexus::withoutTriggers()` (see [What is not heard](#what-is-not-heard)).

While the queue cannot take a job, each event that asks for a run stores one that has `failed` with the failure `queue`, and raises `RunEnded`. These runs are not held to one a minute, as refused ones are.

### A new trigger only watches

A trigger has one of three modes. One that nobody has set is in `trial`. An event that does not meet the trigger's conditions does nothing in any of them.

| Mode | What an event does |
| --- | --- |
| `trial` | It is recorded with the input its run would have had, decrypted values included, and the flow's count goes up by one. With a window, the events of one record within it are recorded and counted once. Nothing is started. |
| `on` | It asks for a run. With a window, it waits until the window ends. |
| `off` | Nothing. It is not recorded either. |

The newest 100 recorded events of each flow are kept. Other pages, and what `plexus:prune` prints, call such an event a firing. The count says how many there were since the trigger was last set to watch or, where nobody has set it, since the flow went over to this trigger. A new version with the same trigger goes on with the count.

The flow's page in the dashboard shows the count and the recorded events, the newest first. It shows both only while the trigger watches and your code names the record or the event as it did when the version was made (see "What a watching trigger recorded" in [The dashboard](dashboard.md)). For a flow trigger it shows them while the flow it names is there, and for a mail trigger while its mailbox is registered. Read them before you turn the trigger on, to see what would go out and how often.

A trigger that is on spends money with nobody pressing anything. Its events then start runs, and a run that calls a model costs money. Set a limit and a budget on the flow first (see [The fences and the chain](#the-fences-and-the-chain)).

On the flow's page the trigger is turned on, off or back to watching by those whom the gate `triggerPlexus` allows, the gate for a flow's times (see [Who may open it](dashboard.md#who-may-open-it)). Every trigger is listed on the dashboard's Triggers page, with the same buttons (see [The Triggers page](dashboard.md#the-triggers-page)). The console does the same, here for the flow `follow-up`: `php artisan plexus:settings follow-up --trigger=on`. The new mode holds from the next event. An event that waits for a window to end is settled as you turn the trigger off or back to watching (see [One run for several events](#one-run-for-several-events)). No new version is made, and the change is kept in [the settings' history](fences.md#the-settings-history). Events recorded while the trigger watched are not played afterwards. They stay stored until `plexus:prune` deletes them after `retention_days`.

The mode is kept in the flow's settings, under `settings.trigger` (see [The flow file format](../reference/flow-file.md#the-flow-file-format)). Two things follow from that:

- Whoever saves the settings whole without `trigger` sends it back to watching. `php artisan plexus:settings <flow> <file>` does so with a file written before the trigger was turned on, and so does a seeder that calls `$flow->update(['settings' => [...]])`.
- A flow file carries the mode, and an import that makes the flow takes it. Where the file says `on` and the trigger is the same there, runs start as soon as the version is activated, with no watching first.

### When it watches again

A mode belongs to the trigger it was given to. A new version with the same trigger keeps it, so a trigger that is on stays on when you change an agent's instructions, and an earlier version whose trigger was on turns it on again as it goes live, which the dialog that activates it says. A new version whose trigger differs watches until a person turns it on, also when the earlier one was off. A trigger differs when:

- the node names another record, event, flow or mailbox, or lists other events or endings in `on` (the same ones in another order too);
- the node of a flow trigger lists other `fields` (the same ones in another order too);
- the node has other conditions (the same ones in another order too), or another window, or has gained or lost either;
- your code names the record with another class, other fields or another `version`;
- your code names the event with another `version`.

Such a change in your code reaches the active version too, as soon as the code is deployed. A trigger that was on goes back to watching. A trigger that was off stays off and records nothing. Until the flow has a version made with the new code, its trigger can be turned off or set to watch, and turning it on is refused: `What the application registers now is not what this version was made with, so its trigger cannot be turned on: make a new version.` To go on, draft the flow again, evaluate it if it calls a model, activate it and turn its trigger on (see [Extending](../reference/extending.md#extending) on a component's version). If you change the code back instead, so that it names the record or the event as the active version was made with, a trigger that was on is on again as soon as that code is deployed, with no one pressing anything and no row in the settings' history.

An event is compared by its `version` alone. Plexus cannot see that you changed the closure or the class. If you change either and leave the `version` as it was, a trigger that is on stays on, and fields that no evaluation saw go into its runs. Give the event another version in the same change: `Plexus::event('order-paid', OrderPaid::class, $fields, version: '2')`.

The same goes for a record whose accessor or cast you rewrite. Its fields are compared by their names, so give `Plexus::record()` another `version`.

A version whose conditions name a field needs your code to go on naming it. When `Plexus::record()` no longer does, that version can no longer be played at all: "Run now" fails, an evaluation is refused, and a run of it that waits at a node fails when it goes on. Make a version without that condition and activate it before you deploy such a change.

A flow trigger is compared by its settings alone. A new version of the flow it names does not send it back to watching, and a field that flow no longer returns is left out of the input. While no flow has the slug it names, a trigger that was on counts as watching, and turning it on is refused: `The flow this trigger listens to is no longer here, so it cannot be turned on.` Once a flow with that slug is made again, a trigger that was on is on again by itself.

A mail trigger is compared by its settings alone too, since a mailbox has no version. While your code does not register the mailbox, a trigger that was on counts as watching, and turning it on is refused with the sentence above that asks for a new version. No mail reaches it then, because `Plexus::received()` throws for that mailbox. Once your code registers the mailbox again, a trigger that was on is on again by itself.

When you activate an earlier version again, its trigger has the mode it was given, unless another trigger of the flow has been set since.

### Only some events start a run

A trigger's `when` lists 1 to 10 conditions, and all of them must hold. This trigger starts a run when an order's status has become `paid` or `sent`, and makes one run of such updates of one order within 30 seconds:

<!-- node: gathered -->
```json
{"id": "start", "type": "trigger.record", "config": {
  "record": "orders", "on": ["updated"],
  "when": [
    {"field": "status", "changed": true},
    {"field": "status", "in": ["paid", "sent"]}
  ],
  "coalesce_seconds": 30
}}
```

A condition names a field that your code gives and one of the operators `changed`, `equals`, `not_equals`, `in`, `contains` and `not_contains`. [Node types](../reference/node-types.md#triggerrecord) has an example of each.

An event that does not meet the conditions leaves nothing behind. It starts no run, and a trigger that only watches neither records nor counts it. So what a new trigger records while it watches shows you which events its conditions let through.

`changed` asks an update whether this save changed the field. For a created or a deleted record it always holds. It can stand only where `on` lists `updated`, and the trigger of a Laravel event cannot have it, since such an event has no earlier values. An accessor is never among the fields that a save changed, so name the column it is computed from.

A value is compared as the run's input writes it:

- A `decimal` cast gives a string such as `"129.50"`, and a string never equals a number. Write `"equals": "129.50"`.
- A date is a string too, in ISO 8601 and in UTC, such as `"2026-12-13T22:00:00.000000Z"`.
- Two numbers are compared by their value, so `129` and `129.0` are the same.
- `contains` holds when the value is a text with your text somewhere in it, and `not_contains` when it is a text without it. Your text has 1 to 255 characters. Letter case is ignored, in every alphabet. The characters must otherwise be the same. `ss` does not match `ß`, `i` does not match the Turkish `İ`, and your text is not found where the value writes an accented letter as a letter and a separate accent, has a no-break space where you wrote a space, or has a line break that a mail program put inside your text. `not_contains` holds for such a value, so a mail you meant to keep out can start a run. A part of a word is enough: `"contains": "paid"` holds for `unpaid` too. A value that is no text meets neither, whether it is a number, a list or null. Where the dashboard knows that a field's type is no text, it writes under such a condition that the condition never holds.

Two cases are easy to miss:

- A record that your code loaded with some of its columns gives null for the others, and `not_equals` then holds for any value but null.
- A field that the event does not give meets no condition, `not_equals` and `changed` among them. A record gives every field you registered, and a condition on any other is refused when the version is saved. The fields of a Laravel event are not known then, so a misspelt one is not refused, and no event meets the condition.

The conditions are asked of an event alone. "Run now" and an evaluation play the flow with the input they are given, whether it meets them or not.

### One run for several events

`coalesce_seconds` sets a window, a whole number of seconds from 1 to 3600. The events of one record within it make one run. For a Laravel event your code says which events belong together, with `subject:` (see [A record or an event that starts a flow](../reference/extending.md#a-record-or-an-event-that-starts-a-flow)). An event that has no subject makes a run of its own at once, as it would without a window. So does a record that has no key as it is saved, such as a row that `attach()` adds to a pivot table.

The first event opens the window and waits. A later event of the same record takes its place, and the time still counts from the first, so a record that keeps changing gets its run too. The run gets the latest event whole, with its fields and its `changed`. What changed in the earlier ones is not added to it, so leave the window out of a flow that must see every change.

Only an event that meets the conditions takes the place of the one that waits. In the example an order that is paid and then cancelled within 30 seconds still starts a run, with the status `paid`. A flow that needs the record as it stands when the run plays can read it again with a tool.

`plexus:schedule` asks for the run, within a minute after the window ends (it takes at most 500 such events a minute, of all flows, and the rest in the next). An event that comes before it has done so joins the same run. So the host's scheduler must run the command every minute (see [Housekeeping](../reference/housekeeping.md#housekeeping)). Where it does not, a trigger with a window starts no run. The flow's page warns of it while the trigger is on, and in the question before you turn it on (see "Conditions and a window" in [The dashboard](dashboard.md)). Its events wait, and once the command runs again it asks for one run for each record, with its latest event. `plexus:prune` deletes an event that has waited longer than `retention_days`.

The command looks up the names of your records and events in its own process, so name them in a service provider that the console boots too. Where the console does not know the name, the trigger counts as one that only watches. The command then records the events that waited and starts no run, while the flow's page goes on saying "On".

When a person turns the trigger off, on the flow's page or with `php artisan plexus:settings <flow> --trigger=off`, the events that wait are dropped at once. When a person sets it back to watching there, they are recorded and counted at once. No run starts for them, also when the trigger is turned on again before the window has ended.

An event that still waits when the window has ended is taken by the command. What becomes of it depends on the trigger at that moment:

- It is on: the fences are asked, and the active version plays the run.
- It is off: the event is dropped, and no run starts.
- It only watches, for example because your code now gives the record or the event otherwise: the event is recorded and counted, and no run starts.
- The active version has another trigger, or no version is active: the event is dropped, also when the other trigger is on. A new version with the same trigger plays the run.

Settings saved whole, from a file for example, leave the events waiting, whatever mode they give the trigger. If it is on again when the command takes such an event, a run starts.

An event that comes after an activation, under another trigger that is on, takes the place of the one that waits. When its window is shorter it brings the end forward, to that window counted from this event, where that is sooner.

When the queue cannot take the job, the run is stored as `failed` with the failure `queue`, and it is not asked for again. Where the queue's connection has become one that no worker plays, the events go on waiting and the command fails (see [The console](../reference/console.md)).

A gathered run belongs to the chain of the run that raised its latest event. An event whose run would be too deep there, or would join a chain that has spent its budget, does not wait: its run is refused at once, and an event of the same record that waits already keeps its place.

While a trigger with a window only watches, its count is the most runs it would have started, and the flow's page says "at most". When it is on, an event that comes after the window, and before the scheduler's next minute, joins the same run, while a trigger that watches counts that event apart.

### When a flow's run ends

A flow trigger starts a flow when a run of the flow it names ends. This one listens to the flow `orders`:

<!-- node: flow -->
```json
{"id": "start", "type": "trigger.flow", "config": {
  "flow": "orders", "on": ["done"], "fields": ["summary", "order.id"]
}}
```

`flow` is the slug of the flow it listens to. `on` lists one to three endings: `done`, `failed` and `refused`. A run that was stopped, or that waited on the queue past its minutes, has ended `failed`. A run in which a step failed and was left by its port `error` and that reached its end is `done`, so it starts a flow that listens for `done`, and the input says nothing of that step. A run that a step of the type `fail` ended is `failed`, with `ended` as its `failure`. A run that is sent on ends again, and the flow starts at each ending (see [A failed run goes on](background-runs.md#a-failed-run-goes-on)). `fields` lists what may go of the ended run's output, at most 20 paths. [Node types](../reference/node-types.md#triggerflow) has every setting.

This is the input of the run it starts:

<!-- input: flow -->
```json
{ "flow": "orders", "run": 812, "status": "done", "failure": null,
  "fields": { "summary": "Two items are late.", "order": { "id": 4711 } } }
```

`run` is the id of the run that ended, and `failure` says why it failed or was refused. `fields` holds the paths the trigger names, nested as they are written, so a later node reads `{{ input.fields.order.id }}`. Nothing else of the output goes into the run. A path the output does not hold is left out, and the run starts all the same. A failed run holds no output, so its `fields` is empty. A refused run holds only `text`, the words of its refusal. This input has no `text` of its own either, so write the prompts of the nodes as [the trigger in a flow](#the-trigger-in-a-flow) says.

On the canvas you tick these fields. The panel lists what the newest version of the named flow returns, also when an older one is active. The fields of a node type of your own are listed when the type says them with `gives()` (see [Extending](../reference/extending.md#extending)).

A condition of a flow trigger compares a path that `fields` lists, as `{"field": "order.id", "equals": 4711}` does. It takes `equals`, `not_equals`, `in`, `contains` or `not_contains`. A run that ended without that field does not meet it, whichever of the five it is, so a trigger with a condition starts nothing at a failed run.

Every stored run of the named flow counts when it ends, whatever started it: your code, a chat, a schedule, a webhook, another trigger, an outside agent or a call from another flow. A run that waits at a node has not ended. These start nothing and are not recorded:

- a run that an evaluation plays;
- a run of a draft tried from the editor, and a run it called (any version that is not the active one is such a draft: see "A draft's run" in [The dashboard](dashboard.md));
- a refusal that was not stored, such as that of a chat's turn (see [A refused run](fences.md#a-refused-run));
- a run of `Plexus::run()` that `plexus:prune` closes as abandoned, if it never waited and was never sent on;
- a run that ends inside `Plexus::withoutTriggers()`.

The other runs that `plexus:prune` closes, those of a queue, those taken on after a wait and those sent on, count as `failed`. The command can therefore start runs of a flow that listens to that ending.

A new flow trigger only watches until a person turns it on, as any trigger does (see [A new trigger only watches](#a-new-trigger-only-watches)). It may name a flow that is not here yet. A version with such a trigger can be activated, and its trigger can be turned on once a flow has that slug.

The run that ended is the one that started the new run, so both stand in one chain, and the bounds of a chain hold for them (see [The fences and the chain](#the-fences-and-the-chain)). A flow may listen to its own end. Each of its runs then starts the next, until the chain is as deep as it may be. With the bound as shipped, one start then plays up to six runs, each of which may be paid for. A chain budget bounds what they spend together (see [A chain's budget](fences.md#a-chains-budget)).

### What a flow's end costs a chat flow

The turn of a chat is a run that ends inside the request, and so is any run your code plays there with `Plexus::run()`. At its end Plexus looks for the flows that listen. That takes one read of the cache key `plexus:listeners-table` in a request, which is a statement where the default cache store is the database, and one statement for each run that ends. Where no flow listens, nothing more is asked.

Where one does, the rest happens inside the request too, before the person has the answer. Plexus reads the listening flow and its active version, and asks the trigger's conditions. A trigger that only watches records the ending there. One that is on asks the fences of its flow, stores the run and hands its job to the queue. The person may then wait for the lock of each listening flow that has `limits`, at most one second each, and for as long as the queue's connection takes. While another process holds a listening flow's row, as an activation or a change of its settings does for a moment, the person waits for that too, also when the trigger only watches. [What an event costs](#what-an-event-costs) counts the statements of each mode and names the other waits.

The answer to the person stays the same, and so does what is stored of the turn. When something goes wrong on the way it is reported, and the turn goes on. A worker plays the run that was started.

### When a mail arrives

Plexus receives no mail itself. Your application gets it, from a mail service's webhook for example, and hands it over. Name the mailbox in a service provider's `boot()`:

<!-- sample: name-a-mailbox -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::mailbox('support');
```

The name is 1 to 64 letters, digits, `-` and `_`. A record or an event may have the same name. Then hand over each mail as it comes, here from a `$mail` your own code has read:

<!-- sample: hand-a-mail-over -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;

$runs = Plexus::received(
    'support',
    from: $mail->from,
    to: $mail->to,
    subject: $mail->subject,
    text: $mail->text,
    key: $mail->messageId,
);
```

All five after the mailbox are texts. Any but `key` may be empty, so give `''` for a part the mail does not have. Plexus sets no length on `text`. A byte that is not valid UTF-8 is replaced. Join several recipients into one `to`. Headers, HTML and attachments have no place in the call.

This trigger listens to the mailbox and leaves out automatic replies:

<!-- node: mail -->
```json
{"id": "start", "type": "trigger.mail", "config": {
  "mailbox": "support",
  "when": [{"field": "subject", "not_contains": "out of office"}]
}}
```

`when` works as in [Only some events start a run](#only-some-events-start-a-run), on the fields `from`, `to`, `subject` and `text`. `changed` is not among its operators, and there is no window: each mail is a run of its own. [Node types](../reference/node-types.md#triggermail) has every setting.

This is the input of the run it starts:

<!-- input: mail -->
```json
{ "mailbox": "support",
  "fields": { "from": "ann@example.com", "to": "support@example.com",
              "subject": "Invoice 1042", "text": "The total is wrong." } }
```

All four fields always go in, so what a person wrote to you is stored with the run and reaches the model your prompts send it to. A reply often quotes the mails before it. Cut those from `text` in your application if they should stay out. With `plexus.redact_steps` on, addresses and phone numbers are masked in what the run's steps store of their input, and the run's own input stays as it was given (see [What a run records](../reference/run-records.md#what-a-run-records)). The input has no `text` beside `fields`, so write the prompts of the nodes as [the trigger in a flow](#the-trigger-in-a-flow) says, for example `{{ input.fields.text }}`.

A new mail trigger only watches until a person turns it on, as any trigger does (see [A new trigger only watches](#a-new-trigger-only-watches)). It records a mail with the same key once while it watches. Two calls at the same moment may both be recorded, and so may a mail whose record is no longer among the newest 100.

#### What the call answers

`Plexus::received()` returns a list of runs, at most one for each flow that listens. A run in it is one the call has queued, one that was refused before it was queued, or the one that already has this mail's key. A flow whose trigger is off or only watches adds nothing, and neither does one whose conditions the mail does not meet. So the list may be empty.

It may also be empty or shorter because something went wrong for a flow. That is passed to Laravel's `report()`, and the other flows are still asked. When Plexus cannot look up which flows listen, the exception reaches your code, no flow was asked, and you can hand the same mail over again. Two mistakes throw an `InvalidArgumentException`:

- `No mailbox sales is registered.`
- `A mail needs a key.`

#### The key of a mail

`key` is a text of any length that is the same each time you hand over the same mail, such as its Message-ID. The same key handed over twice is one run of a flow: as long as the first run is stored, the second call starts nothing. It returns that run if the flow's trigger is still on and the mail meets its conditions. The same key in another mailbox is another mail. If a mail has no id, make one.

A run that failed keeps the key, and so does one that the worker refused, that waited on the queue past its minutes or that never reached the queue. The mail handed over again returns that run. To play it once more, press "Run now" with the same fields or hand the mail over under a new key.

A fence may refuse a mail before its run is queued, and so may the depth or the budget of its chain. Then its key is still free, and you can hand it over again later. The refusal is stored as for any trigger, at most once for each flow, reason and minute. Every other mail that the flow's trigger is refused for that reason in that minute is answered with the run of the first, whose input is the first mail's.

#### The queue and transactions

A mail is asked for as `Plexus::queue()` asks for a run, on any queue connection. On `sync` the run plays inside your call, and the call returns when it has ended or waits. On `null` the job is dropped, and the run stays `queued` until it expires.

Hand a mail over outside a database transaction of yours. On PostgreSQL, where your transaction is on the connection Plexus stores on, a statement that fails for one flow can abort it, and with it the runs of the other flows and your own work. On a queue connection with `after_commit` the jobs are handed over at your commit, and one that fails there keeps those after it from being handed over (see [Running a flow in the background](background-runs.md#running-a-flow-in-the-background)).

A mail handed over inside `Plexus::withoutTriggers()`, while an evaluation plays a run or while a check is called starts nothing and is not recorded, and the call returns an empty list. One handed over while another run is played joins that run's chain (see [The fences and the chain](#the-fences-and-the-chain)).

### The fences and the chain

A run that a trigger asks for meets [the flow's fences](fences.md) as every queued run does. All the runs that one named record, one event, the ends of one flow's runs or the mails of one mailbox start have the same `caller`, so a limit `by: caller` counts all orders together: with `max` 20 and `per_hours` 1, the next order within the hour starts nothing once 20 runs are counted, whichever orders they are for. A run that failed is not counted, though the model calls it made were paid for, so set a budget beside the limit.

A start that a fence refuses is stored as a run with the status `refused` and its reason in `failure`, at most one for each flow, reason and minute. `RunEnded` is raised for each one stored. Five hundred saves in a minute, all refused by a spent budget, leave one row, so the refused runs do not tell how many events were refused. A run that was queued and is refused as its job takes it is a row of its own each time.

A flow whose tool saves the record it listens to sets itself off again, unless the save does not meet the trigger's conditions: with `changed` on the field `status`, an update that leaves the status alone starts nothing. The run it starts belongs to the same chain, and a chain may be 5 deep unless you set another bound. The start that would go deeper is stored as refused too, with the reason `chain`, at most once a minute. A chain may have a budget too: what its first run and every run in it may spend together, set by the `chain_budget` of the first run's flow or by `plexus.chain.budget` (see [A chain's budget](fences.md#a-chains-budget)). A start that would join a chain once that is spent is stored as refused with the reason `chain_budget`, at most once a minute. Neither bound counts runs: a run whose tool saves three records starts three runs. See [A tool that starts a flow](../reference/extending.md#a-tool-that-starts-a-flow) for the bound and [What a run records](../reference/run-records.md#what-a-run-records) for what a run stores of its chain.

A chain is followed only in the process that plays the run. A job that a tool or a listener puts on the queue, and that saves the record later in another process, begins a chain of its own at depth 0. Neither the depth bound nor a chain's budget sees a flow that sets itself off that way. The flow's limits and its own budget still do. The end of a flow's run needs no such process: what it starts joins the chain of the run that ended, whichever process ended it.

Do not name the events that Laravel raises as it works, such as `QueryExecuted`, `MessageLogged`, `JobProcessing` or `JobProcessed`. The worker that plays the run raises them again, outside the run, so each run starts the next one in a chain of its own that no bound stops. The count of a trigger that only watches shows how often an event comes.

### What is not heard

- What happens inside `Plexus::withoutTriggers()`. Use it for a seeder or an import that touches many rows: `Plexus::withoutTriggers(fn () => $import->run())`. It returns what the closure returns. A job that the closure puts on the queue is heard when a worker plays it. A mail handed over inside it starts nothing either.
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
- With several database connections, a record waits for the transaction on its own connection and then for one open on the connection Plexus uses. When that second one rolls back, the event is dropped, though the record stays saved. An event waits for every transaction that was open when it was raised, and a rollback of any of them drops it. Once all of them have committed, it waits for one open on the connection Plexus uses, as a record does. Without a window the run's job is then handed over at once, also on a queue connection with `after_commit`. On a `database` queue it goes into a transaction that is still open on that queue's database connection. When that one rolls back the job is gone, and the run is closed at once as `failed`, with the failure `queue` and the error `The run was not handed to the queue: a transaction open when it was asked for was rolled back.`
- An event marked `ShouldDispatchAfterCommit` is raised by Laravel at the commit. What counts for Plexus is then the moment of the commit. When it comes after the closure of `Plexus::withoutTriggers()` has ended, the event is heard, though it was raised inside. When it comes after the run that raised the event was played, the event belongs to no chain. When it comes after an evaluation has played the run, or after a check has answered, the event is heard and may start a real run. This happens to a check with no transaction of yours too, since Plexus calls the checks inside one of its own when your code changes a flow's cases, for example, or when a result is overruled. When the dashboard saves a case or a version is activated, they are called outside one, so such an event is raised while the check is called and starts nothing. [Playing an evaluation](evaluating.md#playing-an-evaluation) has the whole list.
- What Plexus saves or raises as it handles an event is not heard, except the end of a run. When a trigger's start is refused and that refusal is stored, a flow that listens to `refused` hears it. What a listener of yours saves at `RunEnded` is heard, and belongs to the chain of the run that ended.
- When the process dies after the end of a run is stored and before Plexus has started the flows that listen for it, those flows do not start, and nothing tries again.
- Under Laravel Octane, a source named while a request is handled, and not in a service provider, may get one more listener at each such request, and each listener asks for a run.

### What it does not do

A trigger's conditions must all hold, so they cannot say that one or another is enough, and they cannot match a text against a pattern. For that, put a [condition](../reference/node-types.md#condition) node right after the trigger. The other events then start runs that end before they call a model, and each of those runs counts in the flow's `limits`. This node lets a new order through by `new`, and an update by `changed` when any column you named has changed. Lead both ports to the next node:

<!-- node: changed -->
```json
{"id": "changed", "type": "condition", "config": {"cases": [
  {"port": "new", "path": "input.event", "equals": "created"},
  {"port": "changed", "path": "input.changed.0", "exists": true}
]}}
```

The first case is needed because `changed` is empty for `created`. It is empty for `deleted` too, so a trigger that listens to `deleted` needs a case for it as well.

A trigger does not catch up: an event that came while it was off starts no run later.
