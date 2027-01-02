# Node types

The node types a flow's graph is made of: the rules a graph keeps, then each type's settings, ports and output. Read it when you write a flow file or choose what a node does.

## Node types

Every node has an `id` (letters, digits, `-` and `_`), a `type` and, for most types, a `config` object. A graph needs exactly one trigger, every node must be reachable from it, and at most one edge may leave a port. A cycle must leave a judge by its `fail` port, an approval by its `no` port or a `foreach` node by its `each` port, so that the cycle ends: the first two are counted, and the third runs out with its list. A cycle back through a judge's `pass` port, an approval's `yes` or a `foreach` node's `done`, or through none of the three, is refused. A graph with a `trigger.chat` may hold no `approval`, `delay` or other node that waits: each is named with "a flow with a chat trigger may hold no node that waits". A file that breaks any of these is refused, with every problem named, and nothing is stored.

| Type | Ports | Calls a model | Purpose |
| --- | --- | --- | --- |
| `trigger.manual` | `out` | no | Starts a run; passes the input on. |
| `trigger.chat` | `out` | no | Starts a run; passes the input on. For flows run on a thread. |
| `trigger.schedule` | `out` | no | Starts a run; passes the input on. Marks a flow as one its schedules start. |
| `trigger.webhook` | `out` | no | Starts a run; passes the input on. Marks a flow as one its hook starts: another service calls it by a token. |
| `trigger.record` | `out` | no | Starts a run; passes the input on. Marks a flow as one that starts at an event of a record your application registered. |
| `trigger.event` | `out` | no | Starts a run; passes the input on. Marks a flow as one that starts at a Laravel event your application registered. |
| `trigger.flow` | `out` | no | Starts a run; passes the input on. Marks a flow as one that starts when a run of another flow ends. |
| `trigger.mail` | `out` | no | Starts a run; puts out the mail's mailbox and fields. Marks a flow as one that starts at a mail for a mailbox your application registered. |
| `agent` | `out`, and each stop its config lists | yes | Asks a model, optionally for a structured answer, with tools and documents. |
| `judge` | `pass`, `fail`, `exhausted` | yes | Asks a model to check a reply against a rubric. |
| `classify` | one per label of the class it routes by, then each stop its config lists | yes | Asks a model what a message is, and routes on its answer. |
| `condition` | one per case, then `else` | no | Routes on a value of the run. |
| `guard` | `out` | no | Passes text through a registered guard. |
| `delay` | `out` | no | Waits a set time, then goes on. |
| `approval` | `yes`, `no`, `none`, `exhausted` | no | Waits for a person's yes or no. |
| `tool` | `out` | no | Runs a registered tool itself, outside any model call. |
| `subflow` | `out`, `failed`, `refused` | no | Calls another flow and goes on when its run has ended. |
| `transform` | `out` | no | Shapes values for the next steps. |
| `foreach` | `each`, `done` | no | Repeats steps for each item of a list. |
| `output` | none | no | Ends the run with text. |
| `fail` | none | no | Ends the run as failed with its author's message. |

### `trigger.manual`

Its output is the run's input. Its one setting, `input`, names the fields that input holds.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `input` | list of fields | none | The fields a run is given, in the order the forms ask for them. Left out, the trigger names none. |

A field is an object:

| Key | Holds |
| --- | --- |
| `name` | A letter or `_`, then letters, digits or `_`, 64 at most. Once at its level. |
| `type` | `string`, `number`, `integer`, `boolean` or `group`. |
| `list` | `true` for a list of the type. On a `group`, a list of groups: each item holds the group's fields. |
| `required` | `true` when the field must be given. |
| `one_of` | For a `string` that is no list: the texts it may be, 50 at most. |
| `fields` | For a `group`, a list of groups too: its own fields, by these same rules, none of them a group or a list of groups. At least one. |

A list holds at most 50 fields, and so does a group or a list of groups. A `list` or `required` that is not `true` counts as not set. The dashboard's save refuses a graph whose list cannot be read, and its live check names the problem on the trigger. An import notes it and imports the file. A run reads such a list as none.

**What a start is checked by.** Each start of a version whose trigger names fields is checked against them before anything runs: a call from your code, "Run now", a webhook, an outside agent, a time, and each turn of an evaluation. A required field must be given, and a field that is given must be of its type. A text may be empty, a whole number may come as `3.0`, and an empty list or group is a list or a group. A key that no field names passes, at the top and inside a group or an item. The check never changes the input: the run is given what was handed over. Each problem is a sentence that names the field by its path, and an item of a list of groups by its place counted from 0: `order is required`, `order must be a whole number`, `price must be a number`, `note must be a text`, `ready must be true or false`, `tags must be a list of texts` (or of numbers, whole numbers, true or false), `tone must be one of warm, plain`, `notice must be a group of fields`, `notice.title is required`, `items must be a list of groups`, `items.2.title is required`. Where a start does not fit, `Plexus::run()` and `Plexus::queue()` throw `InputDoesNotFit`, a webhook and "Run now" answer 422, an outside agent is told what does not fit, a time is stored as a refused run with the failure `input` (see [What a run records](run-records.md)), and an evaluation plays nothing. A run that goes on after a wait, or that a worker takes from the queue, is not checked again. A trigger at a record, an event, the end of a flow's run or a mail has no list, since Plexus makes its input itself. Where an outside agent calls a flow with such a trigger, its fields are checked against what the tool says it takes (see [Outside agents](../guides/outside-agents.md#offering-a-flow)). A list that cannot be read is said in these sentences: `input must be a list of fields`, `input names order twice`, `input has a field whose name is not a letter or _ and then letters, digits or _`, `input.order has no type`, `input.order may be one of some values only where it is a text`, `input.notice is a group and must hold fields that are no groups`, `input names more than 50 fields`, `input.tone may be one of 50 values at most`, and, on a chat trigger, `input names text, which a chat trigger always has`. Inside a group they name the group's path, as `input.notice names title twice`.

### `trigger.chat`

Its output is the run's input. The eight triggers behave alike, except that `trigger.mail` puts out an empty text for each of a mail's fields the input does not hold. The run's `triggered_by` column says how the run was started, whichever trigger node the graph has: `chat` when it ran on a thread, `schedule` when a schedule asked for it, `webhook` when a hook asked for it, `record` when a record's event asked for it, `event` when a Laravel event asked for it, `flow` when the end of a flow's run asked for it, `subflow` when a node of another flow called it, `mail` when a mail your application handed over asked for it, `mcp` when an outside agent called it, `draft` when a version that is not the active one was run from the editor, `manual` otherwise.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `input` | list of fields | none | As [`trigger.manual`](#triggermanual)'s. The list always begins with `text`, a required text, which is not stored, so no field of the list may be named `text`. |

### `trigger.schedule`

Its output is the run's input. A flow whose active version starts at this node is one its schedules start; held by a flow that starts elsewhere, they sleep (see [Schedules](../guides/schedules.md)).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `input` | list of fields | none | As [`trigger.manual`](#triggermanual)'s. |

### `trigger.webhook`

Its output is the run's input. A flow whose active version starts at this node is one its hook starts: another service calls the address of the flow with a token, and the run is queued with the body as its input; held by a flow that starts elsewhere, its tokens sleep and its address answers 409 (see [Webhooks](../guides/webhooks.md)).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `input` | list of fields | none | As [`trigger.manual`](#triggermanual)'s. |

### `trigger.record`

Output: the run's input, unchanged. This trigger starts a flow when a record is created, updated or deleted. A record is an Eloquent model that your application registered in its code with `Plexus::record()`. Only the fields the application registered are read, and only they are stored or sent. A new trigger only watches: it records what it would have started, and starts nothing until a person turns it on (see [Triggers](../guides/triggers.md)). The run's input looks like this:

```json
{ "record": "orders", "event": "updated", "key": "4711",
  "fields": { "id": 4711, "status": "paid", "total": 129.5 },
  "changed": ["status"] }
```

`event` is the event that started the run. `key` is the record's key. `changed` lists the registered columns that this save changed, never an accessor. It is empty for `created` and `deleted`. For `deleted` the fields are as the record held them. A template reads a field as `{{ input.fields.total }}`. The input has no `text`, so write an `agent` node's `prompt` and a `classify` node's `input`, which are `{{ input.text }}` unless you write them.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `record` | string, required | | The name of a registered record. A name that is not registered is a problem of the graph: `no record is registered as "orders"`. |
| `on` | list of names, required | | One to three of `created`, `updated` and `deleted`, each once. Anything else is a problem of the graph: `on must list one to three of created, updated and deleted, each once`. |
| `when` | list | none | 1 to 10 conditions, all of which must hold. An event that does not meet them starts no run and is not recorded. Left out, every event counts. Anything but such a list is a problem of the graph: `when must list one to ten conditions, or be left out`. |
| `coalesce_seconds` | int, from 1 to 3600 | none | Events of one record within this many seconds make one run, with the fields of the latest. The time counts from the first of them, and a newer version with a shorter window may end it sooner. Left out, each event makes a run. Anything else is a problem of the graph: `coalesce_seconds must be a whole number from 1 to 3600, or be left out`. |

A condition in `when` names one of the record's registered fields and exactly one of these operators:

| Operator | Example | The condition holds when |
| --- | --- | --- |
| `changed` | `{"field": "status", "changed": true}` | This save changed the field. Only an update is asked this: for a created or a deleted record the condition holds. `on` must list `updated`, and an accessor is never among the changed fields. |
| `equals` | `{"field": "status", "equals": "paid"}` | The field's value is this one. |
| `not_equals` | `{"field": "paid_at", "not_equals": null}` | The field's value is any other. |
| `in` | `{"field": "status", "in": ["paid", "sent"]}` | The field's value is one of the list's, which holds 1 to 50 values. |
| `contains` | `{"field": "status", "contains": "refund"}` | The field's value is a text that has this one in it, letter case ignored. |
| `not_contains` | `{"field": "status", "not_contains": "refund"}` | The field's value is a text that does not have this one in it, letter case ignored. |

A field that is not registered is a problem of the graph: `condition 1: "note" is not among the record's registered fields`.

A value is a string, a number, `true`, `false` or `null`. It is compared with the field as the run's input writes it, and a string never equals a number. A `decimal` cast's value is a string such as `"129.50"`, so write `"equals": "129.50"`. A date is an ISO 8601 string in UTC, such as `"2026-12-13T22:00:00.000000Z"`. Two numbers are compared by their value, so `129` equals `129.0`.

The value of `contains` and `not_contains` is a text of 1 to 255 characters. A field whose value is no text (a number, a boolean, a list or `null`) meets neither condition.

The dashboard rounds a whole number above 2^53, since the browser holds it as a float. A condition on a longer id that was typed or saved there is then met by another id or by none. Name an accessor that gives the id as a text, and write its value as a string.

A window needs `plexus:schedule` running every minute. Both settings are part of the version, so changing them needs a new version, and a trigger with other settings watches until a person turns it on. [Triggers](../guides/triggers.md) describes how a trigger watches.

### `trigger.event`

Output: the run's input, unchanged. This trigger starts a flow when a Laravel event is raised. Your application registers the event in its code with `Plexus::event()`. A new trigger only watches until a person turns it on (see [Triggers](../guides/triggers.md)). The run's input holds the name of the registered event and what the application's closure answered for it:

```json
{ "event": "order-paid", "fields": { "order": 4711, "total": 129.5 } }
```

A template reads a field as `{{ input.fields.total }}`, as it does for a record. This input has no `text` either, so write an `agent` node's `prompt` and a `classify` node's `input`.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `event` | string, required | | The name of a registered event. A name that is not registered is a problem of the graph: `no event is registered as "order-paid"`. |
| `when` | list | none | 1 to 10 conditions, all of which must hold, as for a record. An event that does not meet them starts no run and is not recorded. Left out, every event counts. Anything but such a list is a problem of the graph: `when must list one to ten conditions, or be left out`. |
| `coalesce_seconds` | int, from 1 to 3600 | none | Events with one subject within this many seconds make one run, with the fields of the latest. The time counts from the first of them, and a newer version with a shorter window may end it sooner. It works only when your application's code gives the event a subject. Without one, and when the setting is left out, each event makes a run. Anything else is a problem of the graph: `coalesce_seconds must be a whole number from 1 to 3600, or be left out`. |

A condition names a field that your application's closure answers and exactly one of `equals`, `not_equals`, `in`, `contains` and `not_contains`, as in `{"field": "total", "not_equals": 0}`, `{"field": "currency", "equals": "EUR"}`, `{"field": "total", "in": [100, 200]}`, `{"field": "note", "contains": "gift"}` or `{"field": "note", "not_contains": "test"}`. A list of `in` holds 1 to 50 values. The values are compared as for a [record](#triggerrecord). Plexus does not know the closure's fields when a graph is saved, so check their spelling yourself: a condition on a field the closure did not answer never holds, with `not_equals` too. An event has no earlier values, so `changed` is refused: `condition 1: changed needs a record whose events list updated`.

A window needs `plexus:schedule` running every minute. Both settings are part of the version here too, so changing them needs a new version, and a trigger with other settings watches until a person turns it on (see [Triggers](../guides/triggers.md)).

### `trigger.flow`

Output: the run's input, unchanged. This trigger starts a flow when a run of another flow ends `done`, `failed` or `refused`. Every stored run of the named flow counts, however it was started, but these start nothing: a run that an evaluation plays, a run of a draft tried from the editor and a run it called, a refusal that was not stored, a run of `Plexus::run()` that `plexus:prune` closes as abandoned, if it never waited and was never sent on, and a run that ends inside `Plexus::withoutTriggers()`. A new trigger only watches until a person turns it on (see [When a flow's run ends](../guides/triggers.md#when-a-flows-run-ends)). The run's input looks like this:

```json
{ "flow": "orders", "run": 812, "status": "done", "failure": null,
  "fields": { "summary": "Two items are late.", "order": { "id": 4711 } } }
```

`flow` is the slug of the flow whose run ended, `run` is that run's id and `status` is how it ended. `failure` says why a run failed or was refused, and is `null` for one that ended `done`. The ended run is the started run's origin.

`fields` holds the paths of the ended run's output that the trigger's `fields` names, nested as they are written, so the path `order.id` is read as `{{ input.fields.order.id }}`. Nothing else of the output goes into the run. An output may hold a text under `order` beside a key written `order.id`. When the trigger names both, the run gets the group with `id`, and the text is left out. A path the output does not hold is left out, and the run starts all the same. A failed run holds no output, so its `fields` is empty. A refused run holds only `text`, the refusal's words. This input has no `text` of its own, so write an `agent` node's `prompt` and a `classify` node's `input`.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `flow` | string, required | | The slug of the flow whose runs the trigger listens to. It may be this flow's own slug, or one that no flow has yet. A slug is at most 64 characters: lower-case letters and digits in words joined by single hyphens. Without a sound `flow` or `on` the graph has a problem: `a flow trigger needs a flow and at least one ending`. |
| `on` | list of names, required | | One to three of `done`, `failed` and `refused`, each once. Anything else is the same problem. |
| `fields` | list of paths | none | The trigger names at most 20 paths of the output, each once. A path is one or more names of letters, digits, `_` and `-` joined by dots, such as `order.id`, and is at most 190 characters. Anything else is a problem of the graph: `fields must list at most 20 paths of the output, each once, such as order.id`. |
| `when` | list | none | 1 to 10 conditions, all of which must hold. A run's end that does not meet them starts no run and is not recorded. Left out, every ending in `on` counts. Anything but such a list is a problem of the graph: `when must list one to ten conditions, or be left out`. |

A condition names one of the paths in `fields` and exactly one of `equals`, `not_equals`, `in`, `contains` and `not_contains`, as in `{"field": "summary", "not_equals": ""}`, `{"field": "order.id", "equals": 4711}` or `{"field": "order.id", "in": [4711, 4712]}`. A list of `in` holds 1 to 50 values. The values are compared as for a [record](#triggerrecord). A run that ended without the field meets no condition on it, with `not_equals` too, so a failed run meets none. A condition on a path that `fields` does not name is a problem of the graph, as `condition 1: "total" is not among the fields that may go`. A condition's `field` is at most 64 characters: a longer path can go into a run, and a condition cannot name it (`condition 1 needs a field`). An ending has no earlier values, so `changed` is refused: `condition 1: changed needs a record whose events list updated`.

A flow trigger takes no window. A config that holds `coalesce_seconds` is a problem of the graph: `a flow trigger gathers nothing: leave coalesce_seconds out`. The `flow`, `on`, `fields` and `when` of a trigger are part of the version, so changing them needs a new version.

### `trigger.mail`

Output: `mailbox` and `fields`, which holds `from`, `to`, `subject` and `text`. All four are texts, and each one the run was not given is put out empty. A value that is no text comes out empty. This trigger starts a flow with a mail for a mailbox your application registered in its code with `Plexus::mailbox()`. Your application receives the mail and hands it over with `Plexus::received()`. A new trigger only watches until a person turns it on (see [When a mail arrives](../guides/triggers.md#when-a-mail-arrives)). The run's input looks like this:

```json
{ "mailbox": "support", "fields": { "from": "ann@example.com", "to": "support@example.com", "subject": "Invoice 1042", "text": "The total is wrong." } }
```

A template reads a field as `{{ nodes.start.fields.subject }}`, where `start` is the trigger's id. That is always a text. A mail that is handed over gives all four fields, but `input.fields.subject` may be absent after "Run now", in a case or in a call from another flow. This input has no `text` of its own, so write an `agent` node's `prompt` and a `classify` node's `input`.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `mailbox` | string, required | | The name of a registered mailbox. A name that is not registered is a problem of the graph: `no mailbox is registered as "support"`. |
| `when` | list | none | 1 to 10 conditions on `from`, `to`, `subject` and `text`, all of which must hold. The values are compared as for a [record](#triggerrecord). A condition on any other field is a problem of the graph: `condition 1: "body" is not among the mail's fields`. A mail that does not meet them starts no run and is not recorded. Left out, every mail counts. |

### `agent`

Output: `text`, `structured` (the structured answer, or null), `tool_calls` and `finish`; and `turns`, how many model turns the call took of the node's `max_steps`, when the caller counted them. The caller that asks a real model counts them; a `FakeCaller` answers only what it was given, so its step has the key only when its `AgentResult` was given the count as its sixth argument, and a step stored before the count was recorded has none. The step fails if the model call ended in an error, or if `output` is set and the model neither answered in that structure nor called a tool other than the one that loads a skill: a load is not an answer (see [Skills](../guides/skills.md)). A call larger than `max_prompt_bytes` is not made, and fails the step with `size`. [When a step fails](#when-a-step-fails) says what becomes of the run.

With `stops` the node gains a port for each stop it lists, so a flow can answer these replies itself instead of failing. A reply the provider marks as a refusal (finish `content_filter`) leaves by `refused`. A reply that ended at the token limit (finish `length`) and gave neither the structure asked for nor a call of a tool other than the skill loader, or, with no `output`, gave only blank text and no such call, leaves by `cut`; one that still gave a whole structure leaves by `out`. Either leaves with the output `text` (empty) and `finish`, and `turns` when the caller counted them, and the step records its tokens and cost. A node that does not list a stop behaves as it would without `stops`. Neither port bounds a cycle.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `instructions` | string, required | | The system instructions. The documents of `knowledge` are appended. |
| `prompt` | template | `{{ input.text }}` | The message the model is asked. |
| `provider` | string | the SDK's default | A provider name from `config/ai.php`. The form offers them as a choice, and the provider follows the model where the catalog names the model's provider. |
| `model` | string | the provider's default | The model id. The form offers the models of Settings (see [Settings](../guides/settings.md)), grouped by provider. A stored id that Settings lacks stays chosen until another is. |
| `knowledge` | list of names | `[]` | Documents the model reads whole on every call, after its instructions. Tick a base when the answer must rest on your own texts. Each ticked base makes every call longer and dearer. A base of the library is copied into this version when you save. The bases are the version's own and the library's (see [Knowledge in the library](../guides/knowledge.md)). |
| `history` | string | `thread` | `thread` for every message of the run's thread, `none` for no history, or the name of a registered history builder. |
| `tools` | list of names | `[]` | What the model may do while it answers. Each ticked tool is an action of your application the model can call. Tick only what this step needs. The page Tools sets the limits of each. A tool is named as it is registered. |
| `skills` | list of names | `[]` | Instructions for one kind of task, which the model loads when it needs them. The tools a skill brings can be called from the start. Loading takes one turn, so count one more in Max steps for each skill it may load. The skills are the library's, and the version holds its own copy of each (see [Skills](../guides/skills.md)). `max_steps` must be at least 2 unless every skill is given at once. |
| `preload` | list of names | `[]` | Of the node's `skills`, those the agent is given at once: their instructions go after the node's own and the documents of its knowledge on every call, and the model is not offered them to load (see [A skill given at once](../guides/skills.md#running)). |
| `output` | JSON Schema | none | A structured answer. It must be an object schema with at least one property. The dashboard builds it as rows three levels deep, with groups and lists of groups (see [Editing a node's settings](../guides/building-a-flow.md)); a later node can read a value inside a group. |
| `max_steps` | int, 1 to 20 | `1` | How many model turns the SDK may take. See [Tools](#tools). |
| `max_tokens` | positive int | the SDK's default | An upper bound on the answer's length. |
| `timeout` | int, 1 to 600 | the SDK's default | Seconds the call may take. A run given a deadline passes the node the whole seconds left of it when that is fewer, and never fewer than 1. |
| `temperature` | number | none | The temperature sent to the model, from 0 to the highest the model takes. That highest is the one set on the Settings page (see [Settings](../guides/settings.md)), else the one [`plexus.temperatures`](configuration.md) names. For a model of Anthropic the SDK decides: it sends some of them a temperature up to 1 and the others none. A value the model does not take, or one that is no number, is not sent, and the run goes on. A model of Anthropic set to think in `options.thinking` is sent none. A node with no `model` sends none. The form has a "Temperature" field under "Settings of {model}" for a model that takes one. |
| `options` | object | `{}` | Provider options, passed on as they are (for example `thinking`, or `output_config.effort` for Anthropic and `reasoning.effort` for OpenAI). Where the catalog names a model's efforts, the node's form has an "Effort" choice under "Settings of {model}" that writes this key. A setting that [`plexus.model_settings`](configuration.md) names for the model is a field there too, written at its path. A key of `options` that no field draws is listed under "Also stored in this node" (see [Editing a node's settings](../guides/building-a-flow.md)). |
| `stops` | list of `refused`, `cut` | `[]` | Tick a case to give it a port of its own on the card: the model refused to answer, or its reply was cut at the token limit before it gave an answer. Connect that port to the step that should handle the case. |

Structured output goes through the SDK, which drops some JSON Schema constructs without a word and refuses others. `docs/laravel-ai-notes.md` lists which; it is not repeated here.

A draft whose `output` has a property the installed framework cannot build (tuple `items`, an unsupported `type`) is refused, in a save, an import or `Version::draft()`, with one problem for each such property. The problem is a sentence led by the node's id, `agent: output.properties.{name} cannot be built:` and the SDK's reason, and the dashboard's 422 lists it among the graph's problems. The check follows the installed framework: a general `anyOf` (not a nullable one) is refused on Laravel 12 and drafted on Laravel 13. A property that is not a JSON Schema object is refused as `output.properties.{name} must be a JSON Schema object`. When the framework raises an error rather than an exception, the problem is `output.properties.{name} cannot be built` with no reason. A version stored before the check still opens and runs, and fails only a run that reaches the node; saving it again, or drafting it anew with its documents, is refused the same way.

A model writes the fields of a structured answer in the order the request lists them, so the order is yours to choose, and you choose it with the schema's `required` list. A version stores every object's keys sorted, which would otherwise send `subject` before `text` whatever the file said; a list keeps its order everywhere, in the file, in the hash and in any database. The properties `required` names go first, in its order, and the properties it does not name follow as they are stored (sorted by name). The same holds for an object inside `properties` and for the object in an array's `items`. An optional property can therefore not stand before a required one: make it required and let the model leave it empty if its place matters. The dashboard's form shows `output` as a field of the kind `schema`, "Structured answer": a list of the properties in that order, required first, which one who may edit changes there (see [Editing a node's settings](../guides/building-a-flow.md)).

#### Tools

With `max_steps` at 1, the default, a tool the model calls is not executed. The node reports it in `tool_calls`, as its name and arguments with a null result, and finishes with `tool_calls`. A `tool` node, or a condition, can then act on it. From 2 up, the SDK runs the tool and sends the result back to the model, and `tool_calls` lists each call with its result, or with a null result when the tool failed. A call made on the last turn the node is allowed is not run either: the node finishes with `tool_calls`, its `turns` equal to its `max_steps`, and the run's page says so in the warning ink (see [A version's skills](../guides/dashboard.md)), which means `max_steps` is too low for what the model set out to do.

The name the model sees is the tool's own, its `name()` method or else its class name, and not the name it was registered under. `tool_calls` carries the model's name.

The page Tools sets how often a run may call a tool (see [The Tools page](../guides/dashboard.md#the-tools-page)). A call past the limit is not made, and the model reads in its place `Not called: this tool may be called at most 2 times in a run, and the limit is reached. Go on without it.` Such an answer takes a turn of `max_steps` as any other does.

The tools the model is given are the node's own `tools`, followed by those its skills bring, each once. Two registered tools are refused for every agent, with skills or without, since the tool that loads a skill is Plexus's to give: see [Running](../guides/skills.md#running) under [Skills](../guides/skills.md).

### `judge`

A judge asks a model whether a reply passes a rubric. It sees the text of the run's input ("The input's text:") and the reply to check. Output: `verdict` (`pass` or `fail`), `reason` and `attempt`. A model that gives no verdict fails the step, since an opinion not given is never a pass (see [When a step fails](#when-a-step-fails)).

A `fail` takes the `fail` port until the judge has failed `retries` times in the run; the next fail takes `exhausted`. If `feedback_for` names an agent node, that agent's next call carries its own refused turn as two messages, the prompt it was asked and the reply it gave, and is then asked a line saying the reply was not accepted and why: `That reply was not accepted: {reason} Write the reply again.` The roles alternate, as a provider requires, and the feedback is used once. The reply given back is what `subject` showed the judge, so where `subject` holds more than the reply, such as the sources it was written from, the agent gets all of that back as its reply. The judge is what lets a graph loop back to an agent.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `rubric` | string, required | | The judge's instructions. The documents of `knowledge` are appended. |
| `subject` | template | `{{ last.text }}` | The reply to check. |
| `retries` | int, 0 to 5 | `1` | How many failures go to `fail` before `exhausted`. |
| `feedback_for` | node id | none | The id of an agent node that gets the feedback. An agent in a [`foreach`](#foreach) loop can be named only by a step of the same loop. The form offers the graph's agent nodes, and "Nobody" for none. |
| `knowledge` | list of names | `[]` | Documents the model reads whole on every call, after its rubric. Tick a base when the answer must rest on your own texts. Each ticked base makes every call longer and dearer. A base of the library is copied into this version when you save. The bases are the version's own and the library's (see [Knowledge in the library](../guides/knowledge.md)). |
| `provider`, `model`, `max_tokens`, `timeout`, `temperature`, `options` | | | As for `agent`. |

### `classify`

A classify node asks a model, in a step of its own, what a message is. Each **class** of its config is one question (a language, an intent) with a list of **labels**, each label a name and a one-sentence meaning. In one call the model first gives a one-sentence `reason`, saying what the message is, and then chooses exactly one label for every class: it is asked for the reason before the labels, since a label written before the thought is a guess that the reason then excuses. It is asked to write the reason in the language of the message itself: a reason written in English about a Lithuanian message pulled a class that reads the message's surface, its language, towards English. The wording of that sentence is the node's own, and a line of yours in `instructions` does not do the same work: it stands before the generated text, and a message that speaks of languages itself then confuses the two. The run leaves by the port named after the label chosen for the class that `route` names, so the node has one port for each label of that class and no other. Output: one key for each class holding the label chosen, and `reason`; a later node reads `{{ nodes.<id>.<class> }}`.

An answer that is not one of the labels offered, written exactly, fails the step, failure `structure`, and so does an answer with no `reason`: a classification not given is an error, never a default, and there is no fallback port. A model call that ended in an error fails it with `provider`, and one larger than `max_prompt_bytes`, which is not made, with `size`. [When a step fails](#when-a-step-fails) says what becomes of the run.

`stops` works as for `agent`, and its ports come after the labels. A refusal (finish `content_filter`) leaves by `refused`. A reply that ended at the token limit (finish `length`) without a whole classification leaves by `cut`; one whose classification is whole leaves by its label. Either leaves with the output `text` (empty) and `finish`, and its tokens and cost are recorded. A label outside the ones offered, in a reply that was not cut short, still fails the step: a stop is not a fallback. A label of the routing class may not share a stop's name.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `classes` | object, required | | The classes, by name. Each is an object whose `labels` is an object of label to meaning (a non-empty string). At least one class; each class has 2 to 20 labels. The form draws each class as a box with its name and its labels, a label with what it means. |
| `route` | string | the only class | The name of the class whose labels are the ports. May be left out only when there is one class. The form calls it "Leaves by the labels of" and offers the node's classes. |
| `input` | template | `{{ input.text }}` | The message to classify. |
| `instructions` | string | none | Your own words to the model, placed before the instructions Plexus writes from the classes. Leave it empty when the labels say enough. The documents of `knowledge` are appended. |
| `history` | string | `none` | `none` for no history, `thread` for every message of the run's thread, or the name of a registered history builder. Unlike an agent's, the default is no history. With history the model is told to classify only the last message and to use the earlier ones when it is too short to tell. |
| `knowledge` | list of names | `[]` | Documents the model reads whole on every call, after its instructions. Tick a base when the answer must rest on your own texts. Each ticked base makes every call longer and dearer. A base of the library is copied into this version when you save. The bases are the version's own and the library's (see [Knowledge in the library](../guides/knowledge.md)). |
| `provider`, `model`, `max_tokens`, `timeout`, `temperature`, `options` | | | As for `agent`. |
| `stops` | list of `refused`, `cut` | `[]` | As for `agent`; its ports come after the labels. |

A class name and a label are made of `a-z`, `0-9` and `_` only, and may not be only digits: a PHP array turns a name of digits into a number, and the file would no longer say what the schema and the ports are. A class may not be named `reason`, which holds the model's reason. Nor may a class be named `route` or `ended_at`, which a run writes over the last node's output: a graph with such a class is refused in an import, a save and a draft, while a stored version that has one still opens and runs. The node asks for one call with no tools (`max_steps` is not a key of it), and its instructions are made from the config alone, so they are the same on every call of a version.

The worked example is `tests/fixtures/classify.json`:

<!-- file: tests/fixtures/classify.json -->
```json
{
    "plexus": 1,
    "flow": {"slug": "classify", "name": "Classify, then answer"},
    "version": {
        "note": "A model classifies the message first; a message in another language gets a fixed sentence, any other an answer. The intent only informs the answer: this flow sends nothing.",
        "graph": {
            "schema": 1,
            "nodes": [
                {"id": "start", "type": "trigger.chat"},
                {"id": "classify", "type": "classify", "config": {
                    "history": "thread",
                    "route": "language",
                    "classes": {
                        "language": {"labels": {
                            "en": "The message is written in English.",
                            "lt": "The message is written in Lithuanian.",
                            "other": "The message is written in any other language."
                        }},
                        "intent": {"labels": {
                            "question": "The message asks about the company or its work, other than how to get in touch.",
                            "contact": "The message asks how to get in touch with the company, or to leave it a message.",
                            "send": "The message asks for a message already written to be sent.",
                            "other": "The message is anything else."
                        }}
                    }
                }},
                {"id": "answer", "type": "agent", "config": {
                    "instructions": "Answer using only the documents, in the language named before the message: en is English, lt is Lithuanian. When the intent is contact or send, say how to get in touch with the company, since you cannot send anything yourself.",
                    "knowledge": ["site"],
                    "prompt": "Language: {{ nodes.classify.language }}\nIntent: {{ nodes.classify.intent }}\n\n{{ input.text }}"
                }},
                {"id": "other_language", "type": "output", "config": {"text": "I answer in English and Lithuanian only. Atsakau tik angliškai ir lietuviškai."}},
                {"id": "answered", "type": "output", "config": {"text": "{{ nodes.answer.text }}"}}
            ],
            "edges": [
                {"from": "start", "port": "out", "to": "classify"},
                {"from": "classify", "port": "en", "to": "answer"},
                {"from": "classify", "port": "lt", "to": "answer"},
                {"from": "classify", "port": "other", "to": "other_language"},
                {"from": "answer", "port": "out", "to": "answered"}
            ]
        },
        "knowledge": {
            "site": {"driver": "in_context", "documents": [
                {"name": "Services.txt", "text": "We build agent flows for Laravel."},
                {"name": "Contact.txt", "text": "Write to the office by e-mail."}
            ]}
        }
    }
}
```

The `classify` node asks two questions in one call. `language` is the class it routes by, so the node's ports are `en`, `lt` and `other`: `en` and `lt` both go to the `answer` agent, and `other` goes to an output node with fixed text, so a message in another language gets a sentence the model never writes. `intent` is not routed by; it is part of the node's output, and the agent's prompt reads it with `{{ nodes.classify.intent }}` beside `{{ nodes.classify.language }}`. The intent label `other` is unrelated to the port `other`: only the routing class makes ports. With `"history": "thread"`, a short reply such as "yes, please" is classified with the earlier turns in view. A message in another language costs one model call, any other message two.

### `condition`

Output: none (the node only chooses a port). The cases are tried in order and the first that holds wins; if none does, the port is `else`.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `cases` | list, required | | At least one case. |

A case is an object with a `port` (any name but `else`), a `path` into the run (`nodes.decide.structured.kind`), and exactly one of these:

| Operator | Value | The case holds when |
| --- | --- | --- |
| `equals` | string, number or boolean | The value at `path` is identical to it. |
| `in` | list | The value at `path` is one of the list's members. |
| `matches` | regular expression with delimiters | The value at `path`, as a string, matches. |
| `exists` | boolean | `true`: there is a value at `path`. `false`: there is none. |

A missing value fails every operator except `exists: false`.

A number is compared with its type: `1` is not `1.0`. A whole float written in a case (`"equals": 1.0`) is stored as the integer `1`, as everything a version's hash covers is (see [The flow file](flow-file.md)), so it holds for a value of `1` and not for `1.0`. A queued run plays the input as it was stored, and that is now as it was given (a run queued before this release keeps what it was stored with): a body's `10.0` is a float there, as it always was in a direct run, so a condition's `equals: 10` and its `in` of whole numbers do not hold for it, where `matches` and `exists` do not look at the number's type. A sender whose numbers may be whole floats routes by `matches`, or sends integers.

### `guard`

Output: `text` (what the guard returned) and `changed` (whether it differs from what went in). The graph is validated against the guard's required options, so a missing one is refused at import.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `use` | string, required | | The name of a registered guard. |
| `text` | template | `{{ last.text }}` | The text to guard. |
| any other key | | | Options of the guard; each guard names the ones it requires. The form draws them under "Options of {guard}", by the fields the guard is registered with (see [Extending](extending.md)). |

Two guards are registered by Plexus. `not_empty` requires `fallback`, a string, and returns it when the text is empty or only white space. `withhold` requires `pattern` (a regular expression with delimiters that must compile) and `fallback` (a string), and returns the fallback when the text matches. Register your own as shown under [Extending](extending.md).

### `delay`

Waits a set time, then goes on by `out`. The run is `waiting` meanwhile and holds no worker. It goes on from the queue within a minute after its time. This needs `plexus:schedule` running every minute and a queue worker. Output: `until` (the time waited for, UTC, ISO 8601) and `waited_seconds` (how long the run waited, in whole seconds).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `for` | string, required | | How long to wait, a whole number and a unit: `30 minutes`, `2 hours`, `3 days`. From 1 minute to 30 days. The form asks for a number and a unit: minutes, hours or days. |

### `approval`

Waits for a person's yes or no to what it shows. The run is `waiting` meanwhile and holds no worker. A person answers from the dashboard, if the gate `approvePlexus` allows it (see [Who may open it](../guides/dashboard.md#who-may-open-it)), or from PHP. If no one answers within `limit`, the run goes on by `none`. A `yes` leaves by `yes`. A `no` leaves by `no` and leads back, to an agent for instance, until the run has had `rounds` noes. The next one leaves by `exhausted`, so a loop of noes ends. If `feedback_for` names an agent node, that agent's next call is given the shown text as its reply that was turned down, and the note of the no as the reason, as for a judge: `That reply was not accepted: {note} Write the reply again.`

Output: `answer`, `note`, `by` (who answered; null when no one did), `at` (when, UTC, ISO 8601; null when no one did) and `round` (which wait of the node in this run, from 1).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `question` | string, required | | What the person is asked. |
| `show` | template, required | | What the person reads before answering. |
| `limit` | string | `3 days` | How long it waits, a whole number and a unit: `5 hours`, `3 days`. From 1 hour to 30 days. The form asks for a number and a unit: hours or days. |
| `rounds` | int, 1 to 10 | `3` | How many times a no leads back before `exhausted`. |
| `feedback_for` | node id | none | The id of an agent node that gets the shown text and the note as feedback. An agent in a loop can be named only by a step of the same loop, as for a judge. The form offers the graph's agent nodes, and "Nobody" for none. |

### `tool`

Runs a registered tool itself, with no model call. This is the "act" of "decide, then act". Output: `result`, the tool's answer as a string.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `tool` | string, required | | The name of a registered tool. |
| `arguments` | object | `{}` | The tool's arguments by name, each a template or an entry (below). Each reaches the tool as the type the tool's `schema()` declares (below). |

**How an argument is written.** A text is a template. A list and a group can also be written as an entry, a map of one key:

| Entry | What it gives |
| --- | --- |
| `{"path": "nodes.sort.structured.tags"}` | The value at the path, as it is. |
| `{"value": ["gift", "return"]}` | The fixed value. |
| `{"fields": {"from": "2026-12-01", "to": "{{ input.to }}"}}` | A group, each of its fields a template or an entry. |

The form on the dashboard writes an argument of any other type as a text, which an older version of Plexus reads too.

**An argument's type.** Each template is rendered to a text, and the text is turned into the declared type before the call:

| Declared | What the tool gets |
| --- | --- |
| a string with no allowed values, or an argument the schema does not name | The text, empty or not. |
| a string with allowed values | The text, if it is one of them. |
| an integer | The text, with spaces and line ends at both ends cut off, if it is a whole number that fits an integer of PHP. |
| a number | The text, cut in the same way, if PHP reads it as a finite number. |
| a boolean | True for `true`, `1` and `yes`, false for `false`, `0` and `no`, in any case. |
| an array | A list, from a template that is one placeholder and nothing else: the value at its path, as it is. |
| an object | A group of fields (a map), from such a template. |

A text is never read as JSON. An argument of any row but the first that is not required and renders to an empty text is left out of the call, unless the empty text is one of its allowed values. One that is required and may be null is sent as null then. A number or a boolean with allowed values must be one of them too. A nullable type is read as its type, of a union the first type named counts, and an `anyOf` is read as a string. Where the schema cannot be read, every argument is sent as its text.

An argument that does not fit fails the step, with one of these sentences:

- `The argument limit must be a whole number.`
- `The argument limit must be a number.`
- `The argument limit must be true or false.`
- `The argument limit must be one of small, large.`
- `The argument limit must be a list.`
- `The argument limit must be a group of fields.`

**The limits of a tool.** The page Tools sets how often a run may call a tool, what a call counts as and whether an evaluation calls it (see [The Tools page](../guides/dashboard.md#the-tools-page)). Past the limit the tool is not called, and the step fails with `The tool send_message may be called at most 1 time in a run, and this run has called it. The page Tools sets the limit.` An agent is told of its limit and goes on.

A fixed value, one that holds no placeholder, is also checked when a graph is imported, saved or drafted, and refuses the graph there. It is never asked when a stored version is read or run: such a version runs, and only the tool step fails.

### `subflow`

Calls another flow. The called flow's run is played inside this one, and the node goes on when that run has ended, by `out`, `failed` or `refused`. While the called run waits, this one waits for it (see [A run that waits for a run it called](../guides/waiting.md#a-run-that-waits-for-a-run-it-called)). The called flow may have any trigger. One with a chat trigger is played on no thread and writes to none. [A flow that calls a flow](../guides/building-a-flow.md#a-flow-that-calls-a-flow) says when to use it.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `flow` | string, required | | The slug of the flow to call. |
| `input` | object | `{}` | What the called run is given: the name of each field and its entry. A field with no entry is not given. |

An entry has one of four forms:

| Entry | What the field is given |
| --- | --- |
| a string | The text it renders to, as a template. |
| `{"path": "input.order"}` | The value at that path of this run, with its type. |
| `{"value": 12.5}` | That value as it is written: any JSON but null. |
| `{"fields": {"title": "..."}}` | A group, each of its fields an entry of these four forms. |

```json
{"id": "note", "type": "subflow", "config": {
    "flow": "customer-note",
    "input": {
        "name": "Dear {{ input.name }}",
        "order": {"path": "input.order"},
        "price": {"value": 12.5},
        "notice": {"fields": {"title": "Order {{ input.order }}", "lang": {"value": "en"}}}
    }
}}
```

- Where the called flow's field is a text, a value chosen by `path` is given as a template would write it: `true`, `12.5`, a list as JSON. A flow that names no field takes one text, `text`, so a value chosen for it is given as text.
- An entry that gives nothing is left out: a path with no value, a text that comes out empty, an empty value chosen for a text field, and a group given by `fields` with nothing in it. A fixed `{"value": ""}` is given, and so is an empty group chosen by `path`. An empty `text` is still given to a chat flow whose trigger names fields.
- A field the called flow does not name is given as it is read.
- To a flow that starts at a record, an event, another flow's end or a mail, the node gives the name of that record, event, flow or mailbox itself, as `record`, `event`, `flow` or `mailbox`. A field whose text comes out empty is left out of the input there.

The version called is pinned when a version of this flow is drafted: it is the one active in the called flow at that moment, and its hash is part of this version's own. When another version of the called flow is activated, the active version of this flow goes on calling the one it pinned. While that other version is active, no version of this flow that pins the old one can be evaluated, and none but the active one can be activated (see the component versions in [Extending](extending.md)). To lift this, draft this flow again, which then calls the new version, or activate the pinned version again. A version that an active or a passed version of another flow pins cannot be deleted: `Version::delete()` throws `Version 3 is called by a version of another flow and cannot be deleted.` If the pinned version is gone all the same (the called flow itself was deleted, only a draft or a retired version pinned it, or its row was deleted in the database), the run fails at this node with `The version of customer-note this node calls is no longer stored.`

The input is checked against the fields of the called version first, and then the [fences](../guides/fences.md#a-call-from-a-flow) of the called flow are asked. An evaluation asks none of them. The called run is stored as a run of its own, with its own steps and cost. The cost of the calling run holds only what its own nodes spent.

| Port | When | Output |
| --- | --- | --- |
| `out` | The called run is `done`. | `{"run": 42, "output": {"text": "Dear Ann."}}` |
| `failed` | The called run failed. | `{"run": 42, "failure": "node", "error": "RuntimeException: No paper."}` |
| `refused` | The input did not fit, or a fence of the called flow or a bound of the chain refused the run. | `{"run": 42, "failure": "input", "error": "order must be a whole number"}` |

`run` is the called run's id and `output` its whole output, so a later node reads `{{ nodes.note.output.text }}`. `failure` is the same word the called run holds (see [Runs, steps and messages](run-records.md)). After a refusal by a fence, `error` is what the called flow's settings say for it, or an empty text where they say nothing (see [A refused run](../guides/fences.md#a-refused-run)). After a refusal by a bound of the chain it is the package's own sentence.

The dashboard's live check, a save and an import judge a path under `output` by what the called flow's active version returns, together with `ended_at` and `route`, which every run's output holds. A save is refused with `reads nodes.note.output.text, and note gives no output.text` when that version does not give the path; an import goes through and reports it as a note. The page of a stored version goes by the version it pins. Where an ending of the called version does not say what it gives, no path under `output` is refused.

A config that breaks a rule is a problem of the graph:

- `a sub-flow needs a flow`: `flow` is missing or is no slug.
- `input must be a map of names to values`: `input` is a text or a list.
- `input.notice.title must be a text, a path, a value or fields`: the entry at that name has none of the four forms.

A draft is refused, by the live check, a save and an import alike, for what the called flow is at that moment. For each node the first of these that holds is said, and the last is said once for each such field:

- `a sub-flow cannot be used here yet: run the migrations`: the package's migrations have not all been run here.
- `a flow cannot call itself`: `flow` names the flow this node is in.
- `no flow here is named customer-note`: no flow here has that slug.
- `the flow customer-note has no active version to call`: the flow is here, and none of its versions is active.
- `version 1 of customer-note cannot be run by this application`: its active version's graph does not hold here, because a node type or a tool it names is not registered, for one. Where this flow starts with `trigger.chat`, the version named may also be one that the called version calls, at any depth.
- `a flow with a chat trigger may call no version that waits, and version 1 of customer-note holds a node that waits`: this flow starts with `trigger.chat`, and the active version of the called flow holds an `approval`, a `delay` or a node type of the host that waits.
- `a flow with a chat trigger may call no version that waits, and version 1 of customer-note calls a version that waits`: the same, where the node that waits is in a version it calls, at any depth.
- `the input of customer-note needs notice.title`: a required field has no entry. Any form of entry counts, so a group chosen whole by `path` is not looked into. An optional group that is left out needs nothing. A group given by `fields` with nothing in it counts as left out, since a run leaves it out.

A chat flow whose trigger names fields needs an entry for `text` too. A run calls the version its own version pins and does not look at the called flow's active version again. It still checks the input against the fields of the version it calls.

### `transform`

Shapes values for the next steps and calls no model. Its output holds each of its `values` under the value's name, unless the value is left out (below).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `values` | list | `[]` | The named values, each `{"name": ..., "from": ...}` and, where it shapes a list, `then`. |

A name is a letter or `_`, then letters, digits or `_`, 64 at most, and stands once in the step. Five names are taken: `failure` and `error`, which say how the step failed, and `fixed`, `ended_at` and `route`, which belong to a run's output (see [`fixed` and `ended_at`](../guides/evaluating.md#fixed-and-ended_at)). `text` is free, and a flow that ends at this step answers with it.

`from` has one of three forms: a string, which is rendered as a template; `{"path": "input.order"}`, the value at that path of the run, with its type; or `{"value": 12.5}`, a fixed text, number or yes or no, given as it is written. A fixed number is a number whether it is whole or not.

`then` is a list of actions for a value chosen by `path`, done in their order:

| Action | What it makes of the list |
| --- | --- |
| `{"take": "title"}` | That field of each item. The field is named as its source names it, and one inside a group by the names from the item down, joined by dots. An item that is no group, or has not the field, is left out of the list. A field that is a list, or stands under one, cannot be taken: the check says the items have no such field. One entry of the list can be, by its place (`tags.0`), which only a flow file can name. |
| `{"first": 10}` | The first items, a whole number of them from 1. |
| `{"join": ", "}` | One text, the items with this string between them. Each item is written as a text with values writes it, a group as JSON. |
| `{"count": true}` | The number of items. |

A field is taken once in a chain, and nothing follows `join` or `count`. An empty list goes through every action.

A value chosen by `path` that is not there is left out of what the step gives, whatever its actions. A value that is there, has actions and is no list fails the step. The run's `error` and the step's then read, for one, `RuntimeException: the value titles is no list, so its actions cannot be done` (see [When a step fails](#when-a-step-fails)). A step whose every value is left out gives nothing, and `last` stays what the step before gave. The step's stored input holds, under the value's name and before any action, what a `path` read and what a text with placeholders rendered to.

A config that breaks a rule is a problem of the graph:

- `values must be a list of named values`: `values` is no list, or a row of it is no object with a name.
- `values.my title is not a name of a letter or _ and then letters, digits or _`: a row's name is none.
- `values names titles twice`: two rows have one name.
- `values.error is a name the step writes itself`: a row is named `failure`, `error`, `fixed`, `ended_at` or `route`.
- `values.day must be a text, a path or a value`: `from` has none of the three forms.
- `values.tags is a fixed value that is no text, number or yes or no`: `value` holds a list or a group.
- `values.headline has actions, and only a value read from the run takes them`: `then` stands beside a text or a fixed value.
- `values.first has an action that is none of take with a field, first with a whole number from 1, join with a text and count`: an action is not one of the four as written above.
- `values.after has an action out of place: a field is taken once, and nothing follows join or count`: the chain's order breaks that rule.
- `values.language has no value chosen`: `from` is `{"path": ""}`, which the dashboard stores for a value not chosen yet.

[What a node gives](#what-a-node-gives) says how the values are typed and what else the check says of them.

### `foreach`

Repeats steps for each item of a list. The port `each` leads to the steps of the loop, and `done` to the steps after it.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `list` | string | none | The list, a path of the run without braces, as `nodes.pick_news.structured.stories`. It must be chosen. |
| `at_most` | integer | `20` | The most items the list may have, from 1 to 100. The steps of the loop do not count in the run's limit of steps. |
| `gives` | string | none | What each item gives: a value of the loop's steps, a path without braces, as `nodes.translate.text`. After the loop, `results` is the list of what each item gave. Left out, the loop collects nothing. |
| `item_fails` | string | none | What an item's failure does, for a step in the loop that has no `error` port of its own. `skip` skips the item and goes on. Left out, the run ends as failed. |

**The steps of a loop.** They are the steps a run can come to from `each` without passing the loop again. At least one of them leads back to the `foreach` node, which then starts the next item, and leaves by `done` after the last. Every port of a step in the loop leads to a step or back to the loop. No edge leads into the loop's steps from outside it. The loop may hold a condition, a judge with its rounds, an approval, a `delay` and a call of a flow. It may hold a `fail` node, which ends the run as failed, whatever `item_fails` says. It may not hold an `output` or another `foreach`. To repeat steps inside a loop, put the inner loop into a flow of its own and call that flow with a `subflow` node.

**What it gives.** Each time it leaves by `each`, the node gives `item`, the item as the list holds it, `number`, its place counted from 1, and `of`, how many items there are. A step in the loop reads them as `{{ nodes.each_story.item.title }}` and `{{ nodes.each_story.number }}`. `of` is for the run's page: no row of [What a node gives](#what-a-node-gives) names it, so the dashboard refuses a setting that reads it. By `done` the node gives `skipped`, the number of items that were skipped, and, where `gives` is set, `results`. An item whose way passed round the step that `gives` reads adds nothing to `results` and is not counted in `skipped`, so `results` may be shorter than the list.

An empty list leaves by `done` at once, with `skipped` 0 and, where `gives` is set, an empty `results`. A list with more items than `at_most` fails the `foreach` step before any item is played: `RuntimeException: The list has 25 items, more than the step's limit of 20.` A value that is not there or is no list fails it too: `RuntimeException: The value chosen as the list is no list.` These are failures of the `foreach` step itself, so its `on_failure` applies to them and `item_fails` does not (see [When a step fails](#when-a-step-fails)). The list may be read from `last`. It is then held as it was when the loop began, since the steps of the loop change what `last` holds.

**Each item starts anew.** When an item starts, the run forgets what the loop's steps gave and counted for the item before: their outputs, a judge's attempts and its feedback, an approval's rounds. So a step reads nothing of an earlier item from them, and only `gives` carries a value out of the loop. A loop that a cycle of the graph enters again starts from its first item, with nothing collected.

**When a step in the loop fails.** Its own settings come first: it is tried again as `try_again` says, and with `on_failure` set to `error` it is left by that port, inside the same item. A failure that remains ends the run, and the run can be sent on from that step of that item, with what the earlier items gave (see [A failed run goes on](../guides/background-runs.md#a-failed-run-goes-on)). With `item_fails` set to `skip`, the failure ends the item alone: the item gives nothing, `skipped` rises by one and the next item starts. The failed step's row has the port `error` though no edge leaves it there. A failure in the last second of the run's time is not skipped, since it may be the time's and no fault of the item. It ends the run, and "Go on" plays the item from that step. What ends a run whatever the step's settings say ends it in a loop that skips too (see [When a step fails](#when-a-step-fails)).

**What is counted.** The `foreach` step counts towards `max_steps` once each time the loop begins, however many items follow. Its later visits, the steps in the loop and their tries do not count, and the limit never stops a run inside a loop. What bounds a loop is `at_most` and the run's time limit, where it has one. A budget does not stop a run that has started (see [Budget](../guides/fences.md#budget)), so set `at_most` to the longest list you mean to pay for. A run can therefore have more step rows than `max_steps`.

**A wait in the loop.** An approval or a `delay` in a loop waits in each item that comes to it. The run then goes on in the same item, with what the earlier items gave.

**What is stored.** The step's row for each item holds the item as it came, in its output, which `plexus.redact_steps` does not mask. A secret in the list is stored with it (see [What a run records](run-records.md)).

A flow that ends at a `foreach` node returns `skipped` and, where `gives` is set, `results`. It has no `text`, so on a thread it says nothing.

A config that breaks a rule is a problem of the graph:

- `list has no value chosen`: `list` is left out or empty.
- `list must be a path of the run`: `list` is no path, or a path in braces.
- `at_most must be a whole number from 1 to 100`
- `gives must be a path of the run`
- `item_fails must be skip or left out`

So is a loop that cannot be played. The sentence stands after the id of the node it is about, for a loop `each_story`:

- `the port each leads nowhere`
- `the steps of the loop do not come back to it`
- `the port out leads nowhere. A step of the loop each_story leads on to a step or back to each_story.`
- `a loop cannot stand inside the loop each_story. Put it into a flow of its own and call that flow with a Sub-flow step.`
- `an Output step ends the run, so it cannot stand in the loop each_story. Put it after the loop.`
- `is reached both from inside the loop each_story and from outside it`
- `feedback_for names sum_up, a step of the loop each_story. No note passes into a loop.`: said of a `judge` or an `approval` that is not a step of that loop.

[What a node gives](#what-a-node-gives) says how an item and the results are typed, and what the check says of a path read on the wrong side of a loop.

### `output`

Ends the run. A run's output is the output of the last node that ran, so an output node decides what the caller gets: `text`, and a key for each entry of `data`.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `text` | template | `{{ last.text }}` | The text of the answer. |
| `data` | object | `{}` | Extra named values, each a template. |

The output also holds `fixed`, true when neither `text` nor any value of `data` has a `{{`, and the run adds `ended_at`, the id of the node it ended at, and `route`; see [`fixed` and `ended_at`](../guides/evaluating.md#fixed-and-ended_at). A `data` entry named `text`, `fixed`, `ended_at` or `route` is a problem of the graph, and the file is refused: the output writes those itself.

### `fail`

Ends the run as failed. The run's `failure` is `ended`, its `error` is the message, and it has no output. The step itself did its work, so it carries no `failure`. A flow gives nothing back by this node (see [A flow that calls a flow](../guides/building-a-flow.md#a-flow-that-calls-a-flow)).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `message` | template | empty | What the run says went wrong. |

A `message` that is no text is a problem of the graph: `message must be a template string`.

## When a step fails

A step whose own work can fail has two settings beside its type's, in its `config`. The dashboard draws them as the group "When this step fails", after the type's own settings and before the group "Name and connections", with the fields "Try again" and "Then". An absent key is the default, and choosing the default in the form takes the key away.

| Key | Values | Types that show it | Meaning |
| --- | --- | --- | --- |
| `try_again` | `1`, `2` or `3` | `agent`, `judge`, `classify`, `tool` | How many more times a failed step is tried. Absent: it is not tried again. |
| `on_failure` | `error` | `agent`, `judge`, `classify`, `guard`, `approval`, `tool`, `transform`, `foreach` | The failed step is left by the port `error` and the run goes on. Absent: the run ends as failed. |

A trigger, a `condition`, a `delay`, an `output` and a `fail` cannot fail, and a `subflow` node already leaves by `failed` when the run it called fails, so none of them shows either setting. A key on a type that does not show it does nothing. For a node type of your application, see [Extending](extending.md#extending).

**What is tried again.** A failure thrown while the step runs. In a step that calls a model, that is a provider's error (`provider`) or an answer not in the shape asked for (`structure`). A text too large to send (`size`) and any other error are not tried again. A tool's failure is tried again whatever it is, so a tool that already did part of its work does it again. An agent is asked again from its first turn, so a tool it had already called may be called again. Nothing is tried again once a wait is over. A try follows at once and starts from what the run held before the step. It is a step of its own: it counts towards `max_steps`, except in a loop, whose steps do not, and towards the run's deadline, and what it spends counts in the run's cost and budget. When the provider breaks a call off, the turns that had ended are counted with their tokens, and the turn that broke off is counted without any.

**What leaves by `error`.** A failure the step's type throws while it runs, after its last try, or as it goes on after a wait: `provider`, `structure`, `size` or `node`. The next node reads `{{ nodes.<id>.failure }}`, the code, and `{{ nodes.<id>.error }}`, the message without the name of the exception's class (the class name when the message is empty), and `last` holds the same two. An approval that no one answers in time still leaves by `none`, whatever `on_failure` says. In a loop whose `item_fails` is `skip`, the same failures end the item where the step's own `on_failure` is not set (see [`foreach`](#foreach)).

**What ends the run whatever the step's settings say.** A limit of steps or time, a model call that cannot be priced under a budget (a failed one is not tried again either), a wait that is refused or asked for a second time, a step that cannot be taken on after its wait, a wait in an evaluation that the case does not answer, a fault while Plexus writes the run, a stop, and a run that the queue gave up or that was abandoned.

**The port.** `error` comes after the type's own ports and must lead somewhere. A way back through `error` alone does not end a cycle: a cycle has to pass a port that bounds it, as above. A graph that breaks a rule of the two settings is refused, with the node's id before the sentence:

- `the port error is on and leads nowhere`
- `try_again must be 1, 2 or 3`
- `on_failure must be error`
- `this step already has a port error of its own, so a failure cannot leave by it`

A run that went on by `error`, or skipped an item of a loop, and reached its end is `done`, and `failed_steps` counts the failures it handled (see [What a run records](run-records.md#what-a-run-records)).

## What a node gives

Each type says what its node puts out, by its settings, through `Node::gives()`. The dashboard's save and its live check read it to judge each path a setting reads. A run never asks: it reads a path as it always has, and a key that is not there renders as nothing.

A path below is read as `nodes.<id>.<path>`. A trigger's paths are also the run's input, read as `input.<path>`, and the two are judged by one rule. A type is `string`, `number`, `integer`, `boolean`, `group` or `any`. "Not said" means the type says nothing of what it gives.

| Type | With no settings | By its settings |
| --- | --- | --- |
| `trigger.manual` | not said | each field of its `input` with its type, a group's fields each by its path, and a list of groups as one value with the `fields` of its items |
| `trigger.chat` | not said | `text` (string), then each field of its `input`, as `trigger.manual` gives them |
| `trigger.schedule` | not said | each field of its `input`, as `trigger.manual` gives them |
| `trigger.webhook` | not said | each field of its `input`, as `trigger.manual` gives them |
| `trigger.record` | not said | for a record registered here: `record`, `event` and `key` (string), `fields` (group), `fields.<name>` for each field the application registered, with its type or `any`, and `changed` (list of string) |
| `trigger.event` | not said | for an event registered here: `event` (string), `fields` (any), and `fields.<name>` for each field its `holds` names |
| `trigger.flow` | `flow` (string), `run` (integer), `status` (string), `failure` (string), `fields` (group) | `fields.<path>` (any) for each path its `fields` names, and before it a `group` for each name above that path, unless that name is a path of `fields` too |
| `trigger.mail` | not said | for a mailbox registered here: `mailbox` (string), `fields` (group), and `fields.from`, `fields.to`, `fields.subject` and `fields.text` (string) |
| `agent` | `text` (string), `finish` (string), `structured` (group), `tool_calls` (any), `turns` (integer) | `structured.<name>` for each property of its `output`, with its type, and `structured.<group>.<name>` for each field of a group, as deep as its groups go; an array of a simple type is a list, and a list of groups is one row, a `group` that is a list, with the `fields` of its items |
| `judge` | `verdict` (string), `reason` (string), `attempt` (integer) | nothing more |
| `classify` | `reason` (string), `text` (string), `finish` (string) | a `string` for each class, by its name, before these |
| `condition` | nothing | nothing |
| `guard` | `text` (string), `changed` (boolean) | nothing more |
| `delay` | `until` (string), `waited_seconds` (integer) | nothing more |
| `approval` | `answer` (string), `note` (string), `by` (string), `at` (string), `round` (integer) | nothing more |
| `tool` | `result` (string) | nothing more |
| `subflow` | `run` (integer), `output` (any), `failure` (string), `error` (string) | `output` as a `group` with `output.<path>` for each thing the called version returns, where it says so |
| `transform` | nothing | each of its `values` by its name, typed by what it reads and by its actions |
| `foreach` | `item` (any), `number` (integer), `skipped` (integer) | `results` (list of any) where its `gives` names a value |
| `output` | `text` (string), `fixed` (boolean) | a `string` for each name of its `data` |
| `fail` | `message` (string) | nothing more |

A row of a list of groups may also hold `fields`, the rows of one item, with their paths from the item down. An agent's structured answer and a trigger's `input` say them, and a called flow's return, a `transform` node's values and a loop's `results` pass them on. They make no path known, since a path past a list is not said.

A node may give less in one run than its row says: an agent that stopped gives `text` and `finish`, and `turns` where they were counted. The row is what a setting may read.

**Known, not said and gone.** Each path a node reads is in one of three states. A path is judged by its first part.

- Known: its node gives the path, or a path that begins with it (`nodes.sort.structured` where `structured.kind` is given). `input`, `last` and `nodes.<id>` alone are known, and so is `input.text` under a chat trigger, with a list or without one.
- Not said: nothing says whether the run will hold it. The node's type says nothing; the path goes on past a value of `any` or past a list (`nodes.sort.tool_calls.0.name`, `input.items.0.title`); it reads `last.<key>` and not every node before gives the key; or it reads the run's own state (`visits`, `feedback` and the like). A run reads it as it reads any path.
- Gone: the graph has no node of its id, or its node says what it gives and the path is none of it. This includes a path that goes on past a text, a number or a yes or no (`nodes.sort.text.x`).

The four triggers that pass their input on (`trigger.manual`, `trigger.chat`, `trigger.schedule` and `trigger.webhook`) never make a path gone. A key their list does not name is not said, since a start may give more than the list names. So the prompt an agent reads when its `prompt` is left empty, `{{ input.text }}`, is known under a chat trigger, and not said under the other three unless their list names `text`. A record trigger's firing is made by Plexus, and its keys, `record`, `event`, `key`, `fields` and `changed`, are judged. A field the application did not register is gone, read as `input.fields.<name>` or as `nodes.<id>.fields.<name>`. Its other keys, such as `input.text`, are not said, since such a flow can also be started by hand or from code with more than a firing holds. An event trigger's `event` and `fields` are judged. A field its `holds` does not name is not said, since `fields` is of `any`. A flow trigger's `flow`, `run`, `status`, `failure` and `fields` are judged. Under `input.fields`, a path that the trigger's `fields` names is known, and so is a path above it, such as `input.fields.order` where `order.id` is named. A path below a named one is not said, and any other path there is gone. The input's other keys, such as `input.text`, are not said. A mail trigger's `mailbox` and `fields` are judged too. A record, event or mail trigger whose source is not registered here says nothing.

`last.<key>` is judged by the step before. From the reading node, the edges are walked back. A node that gives nothing, as a condition, is passed through to the nodes before it, each once. The key is known only where every node the walk stops at gives it. It is never gone.

**The values of a `transform` node.** A value read by `path` has the type of what it reads, also where that is another `transform` node's value, and a list of groups keeps its `fields`. A text is a `string`, and a fixed value is what it holds. `take` gives a list of the field's type, `first` leaves the list's type, `join` gives a `string` and `count` an `integer`. Where nothing is said of what is read, as for `last.<key>` or a source of `any`, a value without actions is `any`, and after `take` or `first` it is a list of `any`. So it is for values that read each other. The check says two things of a value's actions, each a problem of the node that refuses a draft as a gone path does: the list is no list (`values.count has actions, and nodes.pick_news.text is no list`), or its items have no such field (`values.titles takes the field heading, and the items of nodes.pick_news.structured.stories have no field heading`). A source that is gone is said once, by the sentences below alone.

A value that passes on the `input` of a manual, chat, schedule or webhook trigger, or of a trigger type of your application, is judged as the input is. A key no field names is not said, never gone, and a `take` of such a field of a list of groups is no problem and gives a list of `any`. Over a list of texts, numbers or yes or no it is a problem.

A flow that ends in a `transform` node returns its values as the step's settings alone type them, so a value read from the run without actions returns as `any`. A type of your application that extends `TransformNode` keeps its own `gives()`: its values are typed by that method, and neither sentence is said of them.

**The values of a loop.** In a graph, a `foreach` node's `item` has the type of the list's items, and where these are groups with known `fields`, each field is a path of its own, `item.title`. A field of the items that nothing names is not said where the list may hold more than it names, and gone otherwise. Where the list's type is not known, `item` is `any`. `results` is a list of the type of the value `gives` reads, and a list of `any` where that value is itself a list or is not known.

`item` and `number` are for the steps of the loop, `results` and `skipped` for the steps after it, and what a loop's step gives is for the steps of the same loop. A path read on the wrong side is gone. A step after the loop also finds none of the loop's steps through `last`: `last` is then what the loop gives by `done`. The check says, for a loop `each_story`:

- `reads nodes.each_story.item.title, which only the steps of the loop each_story are given`, of a step outside the loop. The same is said of a value of any step in the loop.
- `reads nodes.each_story.results, which each_story gives when its loop has ended`, of a step in the loop.
- `list reads nodes.pick_news.text, which is no list`
- `list reads nodes.summarize.text, which only the steps of the loop each_story are given`, where a loop reads its list from its own steps.
- `gives reads nodes.pick_news.text, which no step of the loop each_story gives`

A flow that ends at a loop returns its values as the step's settings alone type them, so its `results` return as a list of `any`. A type of your application that extends `ForEachNode` keeps its own `gives()`.

**What is refused.** A gone path is one of a node's problems, said in one of these sentences or of those above:

- `reads nodes.answer.text, and the graph has no node answer`
- `reads nodes.sort.txt, and sort gives no txt`
- `reads input.fields.colour, and the record order has no field colour`

A `tool` node whose `arguments` hold a name the tool does not take has this problem too: `lookup takes no argument named limit`. A tool's arguments are the names its `schema()` gives. Where the tool cannot be made here, or its schema cannot be read or names no argument, its arguments are not judged.

The dashboard's live check names each such problem, and its save refuses a draft until each is mended (see [Building a flow](../guides/building-a-flow.md)). An import still imports the file and notes each one (see [The flow file](flow-file.md)). `Version::draft()` does not ask, and neither does a run, so a stored version runs as it ran. It meets the check when a person next saves a draft made from it.

**In the dashboard.** A setting that reads the run is a text in which each value of the run stands as one piece, and a version stores it as the placeholder, `{{ nodes.sort.text }}`. A tool's `arguments`, an output's `data`, a condition's `cases` and the `when` of a record, event, flow or mail trigger are filled as rows (see [Building a flow](../guides/building-a-flow.md)). A `transform` node's `values` are rows too, and a `foreach` node's `list` and `gives` are each one value chosen from the run (see [The dashboard](../guides/dashboard.md)). A setting drawn as rows is written only when a row is changed. So a keyed `cases` map stays a map until a case is changed, and is then written as a list in the order of the rows.
