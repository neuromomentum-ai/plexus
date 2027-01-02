# Tools

A tool is an action of your application that a flow can take: look an order up, send a message, write a row. This page takes one tool from its class to a run: how you write and register it, how it comes to stand on the page Tools, how a step and an agent use it, where its calls are read, and what happens when it is renamed or removed. Read it when a flow needs to do something your application does.

A tool is made in your code. The dashboard makes none: the page Tools lists what your code registers and sets the limits over it. The one tool that comes with Plexus, `read_feed`, is registered by the same line (see [Tools Plexus gives](../reference/extending.md#tools-plexus-gives)).

## Write the tool

A tool is a class of the `laravel/ai` SDK, with four methods:

<!-- sample: tools-guide-class -->
```php
<?php

namespace App\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class OrderStatus implements Tool
{
    public function name(): string
    {
        return 'order_status';
    }

    public function description(): string
    {
        return 'Says the state of an order by its number.';
    }

    public function handle(Request $request): string
    {
        return 'Order '.$request['order'].' is paid.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'order' => $schema->string()->description('The number of the order.')->required(),
        ];
    }
}
```

| Method | Who reads it |
| --- | --- |
| `name()` | The model: it calls the tool by this name. |
| `description()` | The model, to decide when to call it, and a person on the page Tools and in a step's form. Write one sentence that says what the tool does. |
| `schema()` | The model, the form of a tool step, and the page Tools. It names each argument with its type; an argument's own `description()` stands at its field in the form. |
| `handle()` | Nobody: it is what the tool does. It answers a text. |

A tool step gives each argument as the type the schema declares, and so does a model (see [`tool`](../reference/node-types.md#tool)).

## Register it

One line, in the `boot()` of a service provider of your application:

<!-- sample: tools-guide-register -->
```php
use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::tool('order_status', \App\Tools\OrderStatus::class, '1');
```

The first argument is the name flows refer to. Give the name the tool's own `name()` answers, so that a flow, the page and the model say the same word. The second is the class, which the container makes, or a closure that returns a tool. The third, which you may leave out, is the tool's version: a text of your choosing that enters the hash of every version that uses the tool. Change it when you change what the tool does, and a flow that uses it then needs a new evaluation (see [Extending](../reference/extending.md#extending)).

## Deploy it

Nothing of a tool is stored, so there is nothing to bring in: the page Tools, the forms and every run read the registered tools each time.

- **A web request** sees the tool from the first request after the deploy.
- **A queue worker** keeps the code it started with. Restart it as after any deploy (`php artisan queue:restart`), or queued runs go on with the tools it knew: a new tool is not there, and one you removed is still called.
- **The limits** need their tables. They came with v0.7.2 (`2027_01_01_000001_create_plexus_tool_limits` and `2027_01_01_000002_create_plexus_tool_calls`), so run `php artisan migrate` once after that upgrade. Until then every tool is called with no limit and the page says so.

## See it on the page Tools

"Tools" in the dashboard's head lists every registered tool by name, each with:

- its description;
- what it takes, from its schema, such as "Takes order. Gives a text.";
- its limits, or "No limit of its own.";
- the skills that bring it, where a skill does.

A tool whose class cannot be made, or whose schema cannot be read, is still listed, with what could be read of it.

## Set its limits

One whom the gate `configurePlexus` allows has "Edit" at each tool. It sets the most calls in one run, what a call counts as in the run's cost, and whether an evaluation calls the tool or is given a text you type instead. The limits hold in every flow, are kept in the database and not in your code, and every change is listed under "Changes". [The Tools page](dashboard.md#the-tools-page) says each field, what is counted and when a save is refused.

A tool that acts outside your application, such as one that sends a message, should not act while a flow is evaluated: take the tick off "Call it in evaluations" and type the text its step is given instead.

## Use it in a tool step

A step of the type `tool` calls the tool itself, with the arguments you fill, and asks no model. In the editor, add a Tool step, choose the tool, and fill its "Arguments", one field for each argument the schema names (see [Building a flow](building-a-flow.md)). As a flow file it is:

<!-- sample: tools-guide-flow -->
```json
{
    "plexus": 1,
    "flow": {"slug": "order-status", "name": "Order status"},
    "version": {
        "graph": {
            "schema": 1,
            "nodes": [
                {"id": "start", "type": "trigger.manual"},
                {"id": "look", "type": "tool", "config": {"tool": "order_status", "arguments": {"order": "{{ input.text }}"}}},
                {"id": "reply", "type": "output", "config": {"text": "{{ nodes.look.result }}"}}
            ],
            "edges": [
                {"from": "start", "port": "out", "to": "look"},
                {"from": "look", "port": "out", "to": "reply"}
            ]
        }
    }
}
```

The step gives what the tool answered as `result`. This flow calls no model, so it can be activated without an evaluation:

<!-- sample: tools-guide-run -->
```bash
php artisan plexus:import flows/order-status.json
php artisan plexus:activate order-status 1
php artisan plexus:run order-status --input="1042"
```

The last command prints "Order 1042 is paid."

A flow file that names a tool your application does not register is refused when it is imported, with `look: no tool is registered as "order_status"`.

## Give it to an agent

An agent is given tools by name and calls them as it sees fit. In the editor, tick the tool under "Tools" in the agent's form. In a flow file it is the agent's `tools`:

<!-- sample: tools-guide-agent -->
```json
{"id": "answer", "type": "agent", "config": {"instructions": "Say where the customer's order is.", "tools": ["order_status"], "max_steps": 3}}
```

Set `max_steps` above 1. The model asks for a call in one turn and reads the answer in the next, so with one turn the call is asked for and never made (see [`agent`](../reference/node-types.md#agent)).

A call past the tool's limit is not made. An agent is told so and goes on, and a tool step fails. The same holds for every call while the limits cannot be read from the database: no tool acts without its limits (see [The Tools page](dashboard.md#the-tools-page)).

## Read its calls

A run's page lists what an agent's step called under "Tools it called": the tool, how long the call took, what it counted as, what it was given and what it gave (see [The dashboard](dashboard.md)). A tool step shows its arguments as what the node was given and the tool's answer as what it returned. What is stored of each call is in [What a run records](../reference/run-records.md).

## Rename or remove it

A tool is known by the name it is registered under, so a new name is a new tool.

- **On the page Tools** the old name is no longer listed. The limits saved under it stay in the database and are not shown. Register a tool under that name again and they hold for it again, as they were, with the day they were set. A renamed tool starts with no limit: set its limits anew.
- **A version that names it** cannot be run by this application any more. Its card on the flow's Versions page says "This application cannot run this version: it is shown as stored.", with the problem under it, and it can be neither activated nor evaluated.
- **A run of such a version** fails at once, before any step, with `no tool is registered as "order_status"` in its error. This holds for the active version too: nothing deactivates it, so a flow that is started by a schedule or a trigger fails at each start until the tool is back or another version is active.

So before you remove or rename a tool, look for the versions that name it, save and activate versions that no longer do, and only then deploy the change. Restart the queue workers with it.
