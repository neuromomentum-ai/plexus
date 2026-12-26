# What a run records

What Plexus stores of a run: the run, its steps, its tokens and cost, and what a thread keeps. Read it when you read the rows of a run or add up what it cost.

## What a run records

Every run is a row in `plexus_runs`: the flow and version, the thread, how it was triggered (`triggered_by`, `manual`, `chat`, `evaluation`, `schedule`, `webhook`, `record`, `event`, `flow` or `subflow`: `evaluation` is a run an evaluation played, which no fence or budget counts, `schedule` a run a schedule asked for, whose `caller` is `schedule:<name>` and whose key is `schedule:<name>:<the minute>`, see [Schedules](../guides/schedules.md), `webhook` a run a hook asked for, whose `caller` is `hook:<the token's name>` and whose key is `hook:<the token's id>:<the Idempotency-Key>` or none, see [Webhooks](../guides/webhooks.md), `record`, `event` and `flow` a run a trigger asked for, whose `caller` is `record:<name>`, `event:<name>` or `flow:<name>` and which has no key, unless it was refused as the trigger asked for it or was asked for once its events had waited their time (its key is then `firing:{id}`, with the id of the firing that waited), see [Triggers](../guides/triggers.md), and `subflow` a run a node of another flow called, whose `caller` is `flow:<that flow's slug>`), the input, the output, its `status` (`queued`, `running`, `waiting`, `done`, `failed` or `refused`; a run refused when it is asked for is returned with `refused` but not stored, and one refused as a queued run starts, or as a schedule, a trigger or a node of another flow asks for it, is stored: see [Running a flow in the background](../guides/background-runs.md#running-a-flow-in-the-background), [Schedules](../guides/schedules.md) and [Triggers](../guides/triggers.md); its `failure` is its reason: one of the four fences', `overlap`, `input`, `chain`, `chain_budget` or `evaluating`), the `error` of a failed run and its `failure` kind, `cost_usd`, when it started and finished, and `duration_ms`. A run that was asked for through the queue also has `queued_at`, the time it was asked for, and `request_key`, its key when it was given one; for such a run `started_at` is the time it was asked for while it waits on the queue, and the start of its play after that. Where the waits' migration has run, a run has three more columns. `resumed_at` is when it was last taken on after a wait, null for a run that never waited. `origin_run_id` and `origin_depth` say which run started it and how deep it is in its chain (see "A run that another run started" below). Every node that ran is a row in `plexus_steps`, in `sequence` order: the node's id and type, the port it left by, what the node was given (`input`) and what it put out (`output`), or its error and `failure` kind, its `duration_ms`, and for a step that called a model its provider, model and tokens:

| Column | Meaning |
| --- | --- |
| `input_tokens` | Input tokens that were not read from or written to a cache. |
| `output_tokens` | Output tokens. |
| `cache_read_tokens` | Input tokens read from the provider's cache. |
| `cache_write_tokens` | Input tokens written to the provider's cache. |
| `cost_usd` | The step's cost, or null. |

A call that failed keeps the tokens it was billed for when the provider reported them.

A refused run is stored when it is refused as a queued run starts, or as a schedule or a trigger asks for it: its row has the status `refused`, and its `failure` names the reason. So is a call that a `subflow` node of another flow makes, each time it is refused (see [A call from a flow](../guides/fences.md#a-call-from-a-flow)). Of what a trigger asks for, at most one refusal is stored for each flow, reason and minute, under a key that names them: `record:<name>:refused:<reason>:<the minute in UTC>`, or the same with `event` or `flow`. The comment of the first migration on the column `failure`, which says a refused run is never stored, stays as it was written, because a migration is not edited.

**A run that another run started.** A chain is a run and everything it started, directly or through other runs. Three columns of a run say where it stands in one:

| Column | Meaning |
| --- | --- |
| `origin_run_id` | The run that started this one, its starter. |
| `origin_depth` | One more than the starter's depth. |
| `chain_run_id` | The first run of the chain. |

A run that no run started holds null, 0 and null. The first run of a chain is such a run. `plexus:prune` deletes old runs, so `origin_run_id` and `chain_run_id` may name a run that is no longer there.

Your code starts a run from another when it calls `Plexus::run()` or `Plexus::queue()` while that other run is being played, as a tool does. It does so too when it calls them in a listener of that run's `RunEnded` or `RunWaiting`. Both hold only in the process that plays the run or raises the event. A job that a tool puts on the queue itself, and that asks for a run later in another process, is not linked. A tool may also put a start off until a transaction commits, with `DB::afterCommit()` or an observer with `$afterCommit`. When the commit comes after the run has been played, that start is not linked to the run, and the bound on the chain does not apply to it. A run asked for with `Plexus::queue()` is linked as soon as it is stored, and what it starts once a worker plays it goes on in the same chain. A run that a trigger asks for is linked too, when a tool or such a listener saves the record or raises the event that the trigger listens to. There the moment of the event counts, also when the commit comes after the run has been played (see [Triggers](../guides/triggers.md#the-fences-and-the-chain)). The run that a flow trigger asks for is always linked, to the run whose end it heard. That run's id also stands in its `input`, as `run`, beside `flow`, `status`, `failure` and `fields` (see [`trigger.flow`](node-types.md#triggerflow)). Its `triggered_by` is `flow` and its `caller` is `flow:<name>`, where `<name>` is the slug of the flow whose run ended. The run that a `subflow` node calls is always linked too, to the run that calls it.

These values are written only where the migration `2026_12_14_000001_create_plexus_listeners_and_firings_and_add_chain_run_id_to_plexus_runs` has run. Until then a run that another run started holds null and 0, and there is no `chain_run_id`. Runs stored before the migration stay as they were.

How deep a chain may be is bounded: see [A tool that starts a flow](extending.md#a-tool-that-starts-a-flow). What it may spend is bounded where a chain budget is set: see [A chain's budget](../guides/fences.md#a-chains-budget).

**A run that waits.** A run whose play reaches a node that says wait stops there and goes on later, on the queue. It can wait only off a thread, where a queue plays a job later, and on a database the waits' migration has reached. Elsewhere it fails at that node (see the failures below).

One transaction stores three things:

- The node's step is left open. It holds what its node was given and what it spent, and no port, no `finished_at` and no `duration_ms`.
- A row of `plexus_waits` keeps what the run held.
- The run's row is stored `waiting`. Its `duration_ms` is the time it has been played, and its `cost_usd` is what its steps have spent.

`Plexus::run()` returns such a run as it stands, `waiting`: it has not ended.

Once the wait is closed (a person's answer, the limit, the time it waited for, or the end of the run it called), a job on the queue takes the run on. The job sets the run's `resumed_at`, completes the open step and plays on from the node after it. The step's `duration_ms` is then its node's time before the wait and after it, and what the node spends as it goes on is added to what the step holds. A run that waits again makes a new wait, and `resumed_at` is its latest taking on.

What the rows hold at the end depends on how the run ended:

- A run ended by its play or by a stop has as its `duration_ms` the time it was played, never the time it waited, and its `cost_usd` is the whole run's.
- A run taken on after a wait may be closed with no ending of its play: abandoned, or failed because its job found its flow or version gone or the fences refused it. It keeps the `duration_ms` and `cost_usd` written at its wait, and its steps hold what it spent after.
- A run taken on after a wait may be closed before its step was completed: the queue gave its job up, or `plexus:prune` closed it as abandoned. That step is closed with the run's failure and error. Once the job has cleared the wait's snapshot, which held the step's time before the wait, the step's `duration_ms` is null.

**The waits.** Each time a run waits, a row of `plexus_waits` says what it waits for and how the wait ended:

| Column | Meaning |
| --- | --- |
| `id` | The wait's id. |
| `run_id` | The run that waits. A wait is deleted with its run, and with its flow. |
| `flow_id` | The run's flow, so that a flow's waits are listed without a join. |
| `node_id` | The node the run waits at. |
| `step` | The `sequence` of that node's step, which stays open while the run waits. |
| `kind` | `person`, a person's answer until a limit, `time`, a time, or `run`, the end of a run that this one called. |
| `round` | Which time the run waits at this node, from 1. |
| `shown` | What the person is shown, or the id of the called run; null for a time. With `plexus.redact_steps` on, a person's text goes through the redactor once the run no longer waits. The id is kept as it is. |
| `due_at` | When the limit of a person's answer passes, or the time waited for comes; for a called run, when the wait began. The limit is applied by `plexus:schedule`: until a tick closes the wait, an answer is still taken. |
| `context` | What the run held when it stopped, to go on from: its context, its route, the count of its steps, its costs and the time played. Null once the run no longer waits, whether it went on or not. |
| `answer` | Null while the wait is open; then `yes` or `no` (a person's answer), `none` (no one answered before the limit), `passed` (the time came), `ended` (the called run had ended) or `stopped` (the run was stopped while its wait was open). A run stopped once its wait was closed, before a job took it on, keeps that answer here. |
| `note` | The note of an answer or a stop, trimmed, at most 2000 characters; a `no` has one. A stop of a wait already closed keeps the answer's note, not its own. |
| `answered_by` | Who answered or stopped; null when the limit, the time or the end of the called run closed the wait. |
| `answered_at` | When the wait was closed. |
| `dispatched_at` | When the job that takes the run on was last handed to the queue. |
| `resumed_at` | When a job took the run on; null until then. |

An agent step's output holds its `tool_calls`, each with its name, its arguments and its result (null for a call the SDK did not run, or that failed). A skill's load is one of them, under the loader's name `LoadSkill`, with the result `Loaded the skill "draft-message".` and never the skill's instructions, which the version holds (see [Skills](../guides/skills.md)). Beside them it holds `turns`, the model turns the call took, when the caller counted them.

A step holds what its node was given and what it put out. What a node was given is what it read from the run, never what the version already holds: an agent or a classifier stores its `prompt` and the `messages` that went before it, a judge its `prompt`, a guard its `text`, a tool its `arguments`, a condition the `values` of the paths it read; a trigger and an output store null, and so does a node type of your own that does not call `$context->given()` itself. A step that failed keeps its input too, so a run can be read step by step to the one that broke. A user's words therefore lie in `plexus_steps` once for each node that read them, and again in the thread's messages. An agent or classify step stores the thread's history as its `messages`, so a user's first message is copied into that step of every later turn of the thread, and each copy lives until `retention_days` after the later run that made it, not after the run of the message itself: a conversation's first words are kept as long as its last turn. `plexus:prune` removes all of it after `retention_days`, by the run that holds it; a host that must not keep them shortens the retention.

**Privacy.** A step stores what its node was given (`input`) and, when it failed, its `error`, and `plexus:prune` removes them after `retention_days`. Words a person wrote are in them, so they are stored here as well as in the thread. With `plexus.redact_steps` on (off by default) every string of a step's input, at any depth, and its error go through a redactor before they are stored, except a message's `role` and the names in its `loaded`, which are never handed to one. The default, `PatternRedactor`, masks e-mail addresses as `[e-mail]` and phone numbers as `[phone]`, Lithuanian forms included (`+370 612 34567`, `8 612 34567`). It is a pattern and no more, and it misses: names; Lithuanian personal codes (11 digits); a number written without `+` or `00` in front (`370 612 34567`); an address written URL-encoded (`ada%40example.com`). Where that is not enough, register your own, a class that implements `NeuroMomentum\Plexus\Redaction\Redactor` (or just a callable that takes a text and answers it masked), with `Plexus::redactUsing(new YourRedactor)`, or bind `Redactor` to it in the container, and do it in a service provider's `boot()` or `register()`, not in a route or a controller: a queued worker boots the providers and a web request's code does not run there, so a redactor registered anywhere else masks the steps of a request and not of a queued run. A redactor that throws fails no run: that step keeps no input, its error is masked by the default, and the exception is reported. A text crafted to be 15 KB or so of a pattern's worst case can make the default throw (its regular expression reaches PHP's JIT limit), and then the step keeps no input; nothing leaks, and the run goes on. With the switch on, only the values are redacted: an object's keys are never handed to the redactor; an object in the input is taken as its JSON, a whole float's fraction kept, and is read as an array, so an empty object at a place nothing declares as an object is stored as `[]`, while a tool step's `arguments` are stored `{}` with the switch on as with it off; and the entries of a list under a key named `messages`, at any depth and in a tool's arguments too, are read as messages, so their `role` and `loaded` are kept as they are. A run's own `input` and `output`, a step's `output`, and a thread's messages are never redacted, because the next turn's model reads them and a masked word would change what it answers. Nor are these: a run's own `error`, since the message of a step that fails is written to `plexus_runs.error` as it is (the step's copy alone is redacted); the error of a called run that failed, which stands under `error` in the `output` of the step that called it, since a step's `output` is not redacted; the text of a refused turn, which its `refused` entry in `plexus_thread_entries` keeps as `asked`; what a watching trigger recorded, `plexus_firings.input`, which holds the fields decrypted (see [Triggers](../guides/triggers.md#what-goes-into-a-run)), and holds those of an event that waits for a window to end too; and the digest mail, which shows each run's input and output text as they are stored. A host that must keep them private keeps them out of the flow, or prunes sooner.

**What a run stores.** A run's `input` and `output`, a step's `input` and `output`, a message's `tool_calls`, a thread's `meta` and an entry's `data` are stored as JSON that keeps what was given: an empty `input` of a run, an empty `output` of a run or of a step and an empty `meta` and an empty `data` that a host writes into an entry are stored `{}` (an entry written through `Plexus::entry()` with no data stores null), a step that was given nothing stores no input (null), a tool call's empty `arguments` and a tool step's empty `arguments` are stored `{}`, and a whole float (`1.0`) is stored with its fraction. A message's `tool_calls` is a list, and an empty one is stored `[]`. Nothing else is declared (only the column itself where it is one object, a tool call's `arguments` and the `arguments` of a step's input are objects), so an empty array nested in a run's input, in a model's structured answer, in a tool's arguments, in a `meta` or in a `data` is stored `[]`, and that is what a nested `{}` of a request's body is by then. PHP reads them as it did, save that a whole float is read back as a float (`$run->output['structured']['score']` is `1.0` where it was `1`); an integer stays an integer. A row stored before is not rewritten: the package writes each of these columns once, so a table holds both forms. The dashboard's JSON of a run prints the same bytes as before.

A failed step and a failed run carry a `failure`, which says what kind of failure it was; it is null for one that did not fail. A refused run carries its reason there: a fence's (see [A refused run](../guides/fences.md#a-refused-run)), `overlap` (see [Schedules](../guides/schedules.md)), or one of the last three of this table:

| `failure` | Meaning |
| --- | --- |
| `provider` | The model call ended in an error. |
| `structure` | The model did not answer in the structure asked for, a judge gave no verdict, or a classify node got no label of a class or no reason. |
| `size` | The model was not called: what it would have been sent was larger than `max_prompt_bytes`. |
| `node` | Any other exception from a node, or from finishing the run. A run whose flow or version is gone when a job takes it to play, or takes it on after a wait, fails with "The flow or the version of the run no longer exists." A run that reaches a wait fails here where it cannot wait: on a thread, "A run on a thread cannot wait."; on a database the waits' migration has not reached, "A run cannot wait until the migrations are run." |
| `limit` | The run reached `max_steps` or its deadline (`Interpreter::run()` takes a `microtime(true)` deadline as its fifth argument; a run past it fails with "The run did not end in time." before its next step), or it was abandoned: `plexus:prune` or the queue closed it with "The run was abandoned." The queue does so when it gives up the job that played the run or took it on after a wait. |
| `expired` | A queued run waited on the queue longer than `expire_minutes` and was closed unplayed. |
| `queue` | A queued run's job could not be handed to the queue, or went with the rollback of one of your transactions (see [Running a flow in the background](../guides/background-runs.md#running-a-flow-in-the-background)). Or a run reached a wait where no queue plays a job later (`sync`, `null`, `deferred`, `background`, or a connection that is not configured): "A run cannot wait where no queue can take it on later." |
| `stopped` | The run waited and was stopped (`Plexus::stop()`): `The run was stopped by <name>.`, where `<name>` is who stopped it. The step it left open at its wait is closed with the same failure and error. |
| `chain` | The run was refused: it would have been deeper in its chain than `plexus.chain.max_depth` allows. From `Plexus::run()` and `Plexus::queue()` it comes back unsaved. One that a trigger asked for is stored, at most one for each flow, reason and minute. A run that a node of another flow called is stored each time it is refused. Its `output['text']` is, where the bound is 5, "A chain of runs may be 5 deep here, and this run would be at depth 6. The bound is plexus.chain.max_depth." See [A tool that starts a flow](extending.md#a-tool-that-starts-a-flow). |
| `chain_budget` | The run was refused: its chain had spent its budget. From `Plexus::run()` and `Plexus::queue()` it comes back unsaved. One that a trigger asked for is stored, at most one for each flow, reason and minute, and a queued run refused as a worker takes it is stored in its row. A run that a node of another flow called is stored each time it is refused. Its `output['text']` names the budget, the sum and the bound (see [A chain's budget](../guides/fences.md#a-chains-budget)). |
| `evaluating` | The run was refused: it was asked for while an evaluation played a run or a check of a case was called. It comes back unsaved. Its `output['text']` is "An evaluation starts no run: this call was made while an evaluation played a run or a check was called." See [Playing an evaluation](../guides/evaluating.md#playing-an-evaluation). |
| `input` | The run was refused: its input did not fit the fields its version's trigger names (see [`trigger.manual`](node-types.md#triggermanual)). A time's run is stored so, and its `output['text']` names the time, the version and each problem (see [Schedules](../guides/schedules.md)). A run that a node of another flow called is stored each time it is refused, and its `output['text']` names each problem. A run's page heads both `Refused: its input did not fit (input)`. `Plexus::run()` and `Plexus::queue()` store nothing for such an input: they throw `InputDoesNotFit`. |

A run taken on after a wait asks again the three fences that speak of its flow, `unpriced`, `resting` and `budget`, as a queued run's job does. A run they now refuse ends `failed`, not `refused`, since it had begun. Its `failure` is the fence's reason. Its `error` is the flow's words for that reason, or `The fences refused the run as it went on ({reason}).` when the flow gives none. The step it left open at its wait is closed with the same failure and error.

The cost comes from a model's prices in USD per million tokens, looked for by source: a price set on the Settings page (see [Settings](../guides/settings.md)), then `config('plexus.prices')`, a map from a model id to its prices, then the catalog Plexus brings, `resources/models/anthropic.php`: Anthropic's models, with Anthropic's prices as of the date written at the head of that file, and a release of Plexus updates the file and its date. A provider may answer with a dated id (`claude-haiku-5-5-20261001` where the flow named `claude-haiku-5-5`), so a step stores the id that answered as its `model`. Within each source the id that answered is looked for before the id that was asked for, and the next source is asked only when neither has an entry, so a config entry keyed by the id asked for is taken before the catalog's entry for the id that answered: the catalog never changes a price the config sets. Key an entry by either. An entry of `null` in `plexus.prices` keeps a model unpriced, though the catalog lists it. A model without a price has no cost, and `cost_usd` is null for its steps; a run's cost is the sum of its steps' costs, or null when no step has one. A missing key in an entry counts as zero.

<!-- sample: prices -->
```php
<?php

return [
    'prices' => [
        // Placeholder numbers: use your provider's current prices.
        'your-model-id' => [
            'input' => 1.00,
            'output' => 5.00,
            'cache_read' => 0.10,
            'cache_write' => 1.25,
        ],
    ],
];
```

A thread is a conversation of a flow, found or made by a key (`Plexus::thread('decide', 'user-42')`), or new every time without one. Keys are compared as the database's collation compares them, so on a case-insensitive collation `User-42` finds the same thread as `user-42`. After a successful run on a thread, two rows are added to `plexus_messages`: the input's text as the user, and the output's text as the assistant, with the tool calls the output carried. Both are written only when neither text is blank: a provider refuses an empty text block, and one stored in the thread would make every later turn of it fail. A run with a blank text on either side adds nothing to the thread, while the run and its steps still record everything. The run is marked done and the two messages are written in one database transaction; if that fails, the run is failed with the error and no message is stored. Thinking blocks of a model are never stored or replayed. A failed run adds nothing, so the thread is as it was.
