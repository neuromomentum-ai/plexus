# A worked example

This page shows one small flow from the file to a run: the flow file, importing it, and running it from the console and from PHP. Read it to see the parts of [the ideas](the-ideas.md) in a flow that works.

## A worked example

This flow file is `tests/fixtures/decide.json`. It starts at a chat trigger and asks an agent to decide. Then it routes on the decision. A decline ends at an output node with fixed text. Anything else ends at an output node that passes the agent's text on.

<!-- file: tests/fixtures/decide.json -->
```json
{
    "plexus": 1,
    "flow": {"slug": "decide", "name": "Decide, then act"},
    "version": {
        "note": "Decides whether to answer, then answers or declines.",
        "graph": {
            "schema": 1,
            "nodes": [
                {"id": "start", "type": "trigger.chat"},
                {"id": "decide", "type": "agent", "config": {
                    "instructions": "Decide whether to answer, using only the documents.",
                    "knowledge": ["site"],
                    "output": {"type": "object", "properties": {
                        "kind": {"type": "string", "enum": ["answer", "decline"]},
                        "lang": {"type": "string"},
                        "text": {"type": "string"}
                    }, "required": ["kind", "lang", "text"]}
                }},
                {"id": "route", "type": "condition", "config": {"cases": [
                    {"port": "declined", "path": "nodes.decide.structured.kind", "equals": "decline"}
                ]}},
                {"id": "declined", "type": "output", "config": {"text": "I cannot help with that."}},
                {"id": "answered", "type": "output", "config": {"text": "{{ nodes.decide.structured.text }}"}}
            ],
            "edges": [
                {"from": "start", "port": "out", "to": "decide"},
                {"from": "decide", "port": "out", "to": "route"},
                {"from": "route", "port": "declined", "to": "declined"},
                {"from": "route", "port": "else", "to": "answered"}
            ]
        },
        "knowledge": {
            "site": {"driver": "in_context", "documents": [
                {"name": "Services.txt", "text": "We build agent flows for Laravel."},
                {"name": "Contact.txt", "text": "Write to the owner by e-mail."}
            ]}
        }
    }
}
```

Import it as a draft from the console:

```bash
php artisan plexus:import flows/decide.json
```

The command prints the flow's slug, the version's number and its hash. Importing the same file again prints the same version.

The graph calls a model, so this version cannot be activated before it passes an evaluation (see [Evaluating a flow](guides/evaluating.md)). Until then, run the draft by its number:

```bash
php artisan plexus:run decide 1 --input="What do you build?"
```

The command prints the `text` of the run's output, or the whole output as JSON when it has no `text`. It exits with a failure status when the run failed. `--json` prints the whole run, with every step.

The same from PHP:

<!-- sample: run-from-php -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;

$file = json_decode(file_get_contents(base_path('flows/decide.json')), true);
$version = Plexus::import($file);

// A one-off run: no thread, so the agent sees no history.
$first = Plexus::run('decide', ['text' => 'What do you build?'], version: $version);
$first->status;          // 'done'
$first->output['text'];  // the agent's text, or the fixed sentence when it declined

// A chat: runs on the same thread see each other's messages.
$thread = Plexus::thread('decide', 'user-42');
$second = Plexus::run('decide', ['text' => 'Can you write my essay?'], $thread, $version);

foreach ($second->steps as $step) {
    $step->node_id;       // 'start', 'decide', 'route', 'declined'
    $step->port;          // the port the node left by
    $step->cost_usd;      // null when the model has no price
}
```

### What `Plexus::run()` takes

- The flow's slug and the input.
- An optional thread and an optional version.
- An optional `$caller`: whoever you count by, such as an address or a user id.
- An optional `$tag`: the sort of run, such as `draft`.

The caller and the tag are stored on the run. Without a version, `Plexus::run()` runs the flow's active one.

### What it throws, and what it does not

A flow is found by its slug exactly as stored, on every database. So `SUPPORT` does not find `support`, even where the collation ignores case.

Three exceptions are thrown before a run starts, all in `NeuroMomentum\Plexus\Exceptions`:

- `NoActiveVersion`, when no version is given and the flow has no active one;
- `UnknownFlow`, for an unknown slug (from `Plexus::flow()`, which names the slug);
- `NotOfThisFlow`, for a version or a thread that belongs to another flow.

A failed run never throws out of `Plexus::run()`. It comes back as a `Run` with status `failed` and the message in `error`, and it leaves its thread as it was.

A run a fence refuses does not throw either. It comes back unsaved, with status `refused` and the reason in `failure` (see [A refused run](guides/fences.md#a-refused-run)).
