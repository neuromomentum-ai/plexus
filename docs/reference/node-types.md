# Node types

The node types a flow's graph is made of: the rules a graph keeps, then each type's settings, ports and output. Read it when you write a flow file or choose what a node does.

## Node types

Every node has an `id` (letters, digits, `-` and `_`), a `type` and, for most types, a `config` object. A graph needs exactly one trigger, every node must be reachable from it, and at most one edge may leave a port. A cycle must leave a judge by its `fail` port or an approval by its `no` port, which they count, so that the cycle ends. A cycle back through a judge's `pass` port or an approval's `yes`, or through neither of the two, is refused. A graph with a `trigger.chat` may hold no `approval`, `delay` or other node that waits: each is named with "a flow with a chat trigger may hold no node that waits". A file that breaks any of these is refused, with every problem named, and nothing is stored.

| Type | Ports | Calls a model | Purpose |
| --- | --- | --- | --- |
| `trigger.manual` | `out` | no | Starts a run; passes the input on. |
| `trigger.chat` | `out` | no | Starts a run; passes the input on. For flows run on a thread. |
| `trigger.schedule` | `out` | no | Starts a run; passes the input on. Marks a flow as one its schedules start. |
| `trigger.webhook` | `out` | no | Starts a run; passes the input on. Marks a flow as one its hook starts: another service calls it by a token. |
| `trigger.record` | `out` | no | Starts a run; passes the input on. Marks a flow as one that starts at an event of a record your application registered. |
| `trigger.event` | `out` | no | Starts a run; passes the input on. Marks a flow as one that starts at a Laravel event your application registered. |
| `agent` | `out`, and each stop its config lists | yes | Asks a model, optionally for a structured answer, with tools and documents. |
| `judge` | `pass`, `fail`, `exhausted` | yes | Asks a model to check a reply against a rubric. |
| `classify` | one per label of the class it routes by, then each stop its config lists | yes | Asks a model what a message is, and routes on its answer. |
| `condition` | one per case, then `else` | no | Routes on a value of the run. |
| `guard` | `out` | no | Passes text through a registered guard. |
| `delay` | `out` | no | Waits a set time, then goes on. |
| `approval` | `yes`, `no`, `none`, `exhausted` | no | Waits for a person's yes or no. |
| `tool` | `out` | no | Runs a registered tool itself, outside any model call. |
| `output` | none | no | Ends the run with text. |

### `trigger.manual`

No config. Its output is the run's input.

### `trigger.chat`

No config. Its output is the run's input. The six triggers behave alike, and the run's `triggered_by` column says how the run was started, whichever trigger node the graph has: `chat` when it ran on a thread, `schedule` when a schedule asked for it, `webhook` when a hook asked for it, `record` when a record's event asked for it, `event` when a Laravel event asked for it, `manual` otherwise.

### `trigger.schedule`

No config. Its output is the run's input. A flow whose active version starts at this node is one its schedules start; held by a flow that starts elsewhere, they sleep (see [Schedules](../guides/schedules.md)).

### `trigger.webhook`

No config. Its output is the run's input. A flow whose active version starts at this node is one its hook starts: another service calls the address of the flow with a token, and the run is queued with the body as its input; held by a flow that starts elsewhere, its tokens sleep and its address answers 409 (see [Webhooks](../guides/webhooks.md)).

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

A field that is not registered is a problem of the graph: `condition 1: "note" is not among the record's registered fields`.

A value is a string, a number, `true`, `false` or `null`. It is compared with the field as the run's input writes it, and a string never equals a number. A `decimal` cast's value is a string such as `"129.50"`, so write `"equals": "129.50"`. A date is an ISO 8601 string in UTC, such as `"2026-12-13T22:00:00.000000Z"`. Two numbers are compared by their value, so `129` equals `129.0`.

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

A condition names a field that your application's closure answers and exactly one of `equals`, `not_equals` and `in`, as in `{"field": "total", "not_equals": 0}`, `{"field": "currency", "equals": "EUR"}` or `{"field": "total", "in": [100, 200]}`. A list of `in` holds 1 to 50 values. The values are compared as for a [record](#triggerrecord). Plexus does not know the closure's fields when a graph is saved, so check their spelling yourself: a condition on a field the closure did not answer never holds, with `not_equals` too. An event has no earlier values, so `changed` is refused: `condition 1: changed needs a record whose events list updated`.

A window needs `plexus:schedule` running every minute. Both settings are part of the version here too, so changing them needs a new version, and a trigger with other settings watches until a person turns it on (see [Triggers](../guides/triggers.md)).

### `agent`

Output: `text`, `structured` (the structured answer, or null), `tool_calls` and `finish`; and `turns`, how many model turns the call took of the node's `max_steps`, when the caller counted them. The caller that asks a real model counts them; a `FakeCaller` answers only what it was given, so its step has the key only when its `AgentResult` was given the count as its sixth argument, and a step stored before the count was recorded has none. The run fails if the model call ended in an error, or if `output` is set and the model neither answered in that structure nor called a tool other than the one that loads a skill: a load is not an answer (see [Skills](../guides/skills.md)). A call larger than `max_prompt_bytes` is not made, and fails the run with `size`.

With `stops` the node gains a port for each stop it lists, so a flow can answer these replies itself instead of failing. A reply the provider marks as a refusal (finish `content_filter`) leaves by `refused`. A reply that ended at the token limit (finish `length`) and gave neither the structure asked for nor a call of a tool other than the skill loader, or, with no `output`, gave only blank text and no such call, leaves by `cut`; one that still gave a whole structure leaves by `out`. Either leaves with the output `text` (empty) and `finish`, and `turns` when the caller counted them, and the step records its tokens and cost. A node that does not list a stop behaves as it would without `stops`. Neither port bounds a cycle.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `instructions` | string, required | | The system instructions. The documents of `knowledge` are appended. |
| `prompt` | template | `{{ input.text }}` | The message the model is asked. |
| `provider` | string | the SDK's default | A provider name from `config/ai.php`. |
| `model` | string | the provider's default | The model id. |
| `knowledge` | list of names | `[]` | Knowledge bases whose documents go after the instructions, whole, on every call: the version's own, and the library's, which a save copies into the version (see [Knowledge in the library](../guides/knowledge.md)). |
| `history` | string | `thread` | `thread` for every message of the run's thread, `none` for no history, or the name of a registered history builder. |
| `tools` | list of names | `[]` | Names of registered tools the model may call. |
| `skills` | list of names | `[]` | Skills of the library this agent may load when a task calls for one; the version holds its own copy of each (see [Skills](../guides/skills.md)). Each brings its own tools. Loading takes a turn: count one to load, one for each tool call and one to answer in `max_steps`, which must be at least 2 unless every skill is given at once. |
| `preload` | list of names | `[]` | Of the node's `skills`, those the agent is given at once: their instructions go after the node's own and the documents of its knowledge on every call, and the model is not offered them to load (see [A skill given at once](../guides/skills.md#running)). |
| `output` | JSON Schema | none | A structured answer. It must be an object schema with at least one property. |
| `max_steps` | int, 1 to 20 | `1` | How many model turns the SDK may take. See [Tools](#tools). |
| `max_tokens` | positive int | the SDK's default | An upper bound on the answer's length. |
| `timeout` | int, 1 to 600 | the SDK's default | Seconds the call may take. A run given a deadline passes the node the whole seconds left of it when that is fewer, and never fewer than 1. |
| `options` | object | `{}` | Provider options, passed on as they are (for example `thinking`, or `output_config.effort` for Anthropic and `reasoning.effort` for OpenAI). Where the catalog names a model's efforts, the node's form has an "Effort" choice that writes this key. |
| `stops` | list of `refused`, `cut` | `[]` | The ports a refusal and a reply cut short at the token limit leave by, each listed. |

Structured output goes through the SDK, which drops some JSON Schema constructs without a word and refuses others. `docs/laravel-ai-notes.md` lists which; it is not repeated here.

A draft whose `output` has a property the installed framework cannot build (tuple `items`, an unsupported `type`) is refused, in a save, an import or `Version::draft()`, with one problem for each such property. The problem is a sentence led by the node's id, `agent: output.properties.{name} cannot be built:` and the SDK's reason, and the dashboard's 422 lists it among the graph's problems. The check follows the installed framework: a general `anyOf` (not a nullable one) is refused on Laravel 12 and drafted on Laravel 13. A property that is not a JSON Schema object is refused as `output.properties.{name} must be a JSON Schema object`. When the framework raises an error rather than an exception, the problem is `output.properties.{name} cannot be built` with no reason. A version stored before the check still opens and runs, and fails only a run that reaches the node; saving it again, or drafting it anew with its documents, is refused the same way.

A model writes the fields of a structured answer in the order the request lists them, so the order is yours to choose, and you choose it with the schema's `required` list. A version stores every object's keys sorted, which would otherwise send `subject` before `text` whatever the file said; a list keeps its order everywhere, in the file, in the hash and in any database. The properties `required` names go first, in its order, and the properties it does not name follow as they are stored (sorted by name). The same holds for an object inside `properties` and for the object in an array's `items`. An optional property can therefore not stand before a required one: make it required and let the model leave it empty if its place matters. The dashboard's form shows `output` as a field of the kind `schema`, "Structured answer": a list of the properties in that order, required first, which one who may edit changes there (see [Editing a node's settings](../guides/building-a-flow.md)).

#### Tools

With `max_steps` at 1, the default, a tool the model calls is not executed. The node reports it in `tool_calls`, as its name and arguments with a null result, and finishes with `tool_calls`. A `tool` node, or a condition, can then act on it. From 2 up, the SDK runs the tool and sends the result back to the model, and `tool_calls` lists each call with its result, or with a null result when the tool failed. A call made on the last turn the node is allowed is not run either: the node finishes with `tool_calls`, its `turns` equal to its `max_steps`, and the run's page says so in the warning ink (see [A version's skills](../guides/dashboard.md)), which means `max_steps` is too low for what the model set out to do.

The name the model sees is the tool's own, its `name()` method or else its class name, and not the name it was registered under. `tool_calls` carries the model's name.

The tools the model is given are the node's own `tools`, followed by those its skills bring, each once. Two registered tools are refused for every agent, with skills or without, since the tool that loads a skill is Plexus's to give: see [Running](../guides/skills.md#running) under [Skills](../guides/skills.md).

### `judge`

A judge asks a model whether a reply passes a rubric. It sees the text of the run's input ("The input's text:") and the reply to check. Output: `verdict` (`pass` or `fail`), `reason` and `attempt`. A model that gives no verdict fails the run, since an opinion not given is never a pass.

A `fail` takes the `fail` port until the judge has failed `retries` times in the run; the next fail takes `exhausted`. If `feedback_for` names an agent node, that agent's next call carries its own refused turn as two messages, the prompt it was asked and the reply it gave, and is then asked a line saying the reply was not accepted and why: `That reply was not accepted: {reason} Write the reply again.` The roles alternate, as a provider requires, and the feedback is used once. The reply given back is what `subject` showed the judge, so where `subject` holds more than the reply, such as the sources it was written from, the agent gets all of that back as its reply. The judge is what lets a graph loop back to an agent.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `rubric` | string, required | | The judge's instructions. The documents of `knowledge` are appended. |
| `subject` | template | `{{ last.text }}` | The reply to check. |
| `retries` | int, 0 to 5 | `1` | How many failures go to `fail` before `exhausted`. |
| `feedback_for` | node id | none | The id of an agent node that gets the feedback. |
| `knowledge` | list of names | `[]` | Knowledge bases whose documents go after the rubric: the version's own, and the library's (see [Knowledge in the library](../guides/knowledge.md)). |
| `provider`, `model`, `max_tokens`, `timeout`, `options` | | | As for `agent`. |

### `classify`

A classify node asks a model, in a step of its own, what a message is. Each **class** of its config is one question (a language, an intent) with a list of **labels**, each label a name and a one-sentence meaning. In one call the model first gives a one-sentence `reason`, saying what the message is, and then chooses exactly one label for every class: it is asked for the reason before the labels, since a label written before the thought is a guess that the reason then excuses. It is asked to write the reason in the language of the message itself: a reason written in English about a Lithuanian message pulled a class that reads the message's surface, its language, towards English. The wording of that sentence is the node's own, and a line of yours in `instructions` does not do the same work: it stands before the generated text, and a message that speaks of languages itself then confuses the two. The run leaves by the port named after the label chosen for the class that `route` names, so the node has one port for each label of that class and no other. Output: one key for each class holding the label chosen, and `reason`; a later node reads `{{ nodes.<id>.<class> }}`.

An answer that is not one of the labels offered, written exactly, fails the run, failure `structure`, and so does an answer with no `reason`: a classification not given is an error, never a default, and there is no fallback port. A model call that ended in an error fails it with `provider`, and one larger than `max_prompt_bytes`, which is not made, with `size`.

`stops` works as for `agent`, and its ports come after the labels. A refusal (finish `content_filter`) leaves by `refused`. A reply that ended at the token limit (finish `length`) without a whole classification leaves by `cut`; one whose classification is whole leaves by its label. Either leaves with the output `text` (empty) and `finish`, and its tokens and cost are recorded. A label outside the ones offered, in a reply that was not cut short, still fails the run: a stop is not a fallback. A label of the routing class may not share a stop's name.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `classes` | object, required | | The classes, by name. Each is an object whose `labels` is an object of label to meaning (a non-empty string). At least one class; each class has 2 to 20 labels. |
| `route` | string | the only class | The name of the class whose labels are the ports. May be left out only when there is one class. |
| `input` | template | `{{ input.text }}` | The message to classify. |
| `instructions` | string | none | Your own instructions, placed before the ones Plexus writes from the classes. The documents of `knowledge` are appended. |
| `history` | string | `none` | `none` for no history, `thread` for every message of the run's thread, or the name of a registered history builder. Unlike an agent's, the default is no history. With history the model is told to classify only the last message and to use the earlier ones when it is too short to tell. |
| `knowledge` | list of names | `[]` | Knowledge bases whose documents go after the instructions: the version's own, and the library's (see [Knowledge in the library](../guides/knowledge.md)). |
| `provider`, `model`, `max_tokens`, `timeout`, `options` | | | As for `agent`. |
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
| any other key | | | Options of the guard; each guard names the ones it requires. |

Two guards are registered by Plexus. `not_empty` requires `fallback`, a string, and returns it when the text is empty or only white space. `withhold` requires `pattern` (a regular expression with delimiters that must compile) and `fallback` (a string), and returns the fallback when the text matches. Register your own as shown under [Extending](extending.md).

### `delay`

Waits a set time, then goes on by `out`. The run is `waiting` meanwhile and holds no worker. It goes on from the queue within a minute after its time. This needs `plexus:schedule` running every minute and a queue worker. Output: `until` (the time waited for, UTC, ISO 8601) and `waited_seconds` (how long the run waited, in whole seconds).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `for` | string, required | | How long to wait, a whole number and a unit: `30 minutes`, `2 hours`, `3 days`. From 1 minute to 30 days. |

### `approval`

Waits for a person's yes or no to what it shows. The run is `waiting` meanwhile and holds no worker. A person answers from the dashboard, if the gate `approvePlexus` allows it (see [Who may open it](../guides/dashboard.md#who-may-open-it)), or from PHP. If no one answers within `limit`, the run goes on by `none`. A `yes` leaves by `yes`. A `no` leaves by `no` and leads back, to an agent for instance, until the run has had `rounds` noes. The next one leaves by `exhausted`, so a loop of noes ends. If `feedback_for` names an agent node, that agent's next call is given the shown text as its reply that was turned down, and the note of the no as the reason, as for a judge: `That reply was not accepted: {note} Write the reply again.`

Output: `answer`, `note`, `by` (who answered; null when no one did), `at` (when, UTC, ISO 8601; null when no one did) and `round` (which wait of the node in this run, from 1).

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `question` | string, required | | What the person is asked. |
| `show` | template, required | | What the person reads before answering. |
| `limit` | string | `3 days` | How long it waits, a whole number and a unit: `5 hours`, `3 days`. From 1 hour to 30 days. |
| `rounds` | int, 1 to 10 | `3` | How many times a no leads back before `exhausted`. |
| `feedback_for` | node id | none | The id of an agent node that gets the shown text and the note as feedback. |

### `tool`

Runs a registered tool itself, with no model call. This is the "act" of "decide, then act". Output: `result`, the tool's answer as a string.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `tool` | string, required | | The name of a registered tool. |
| `arguments` | object | `{}` | The tool's arguments, each a template. They reach the tool as strings. |

### `output`

Ends the run. A run's output is the output of the last node that ran, so an output node decides what the caller gets: `text`, and a key for each entry of `data`.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `text` | template | `{{ last.text }}` | The text of the answer. |
| `data` | object | `{}` | Extra named values, each a template. |

The output also holds `fixed`, true when neither `text` nor any value of `data` has a `{{`, and the run adds `ended_at`, the id of the node it ended at, and `route`; see [`fixed` and `ended_at`](../guides/evaluating.md#fixed-and-ended_at). A `data` entry named `text`, `fixed`, `ended_at` or `route` is a problem of the graph, and the file is refused: the output writes those itself.
