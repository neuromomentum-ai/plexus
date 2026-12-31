# Outside agents

This page describes how an agent outside your application, such as an assistant in an editor, calls a flow as a tool over MCP (the Model Context Protocol): how a flow is offered, the address and its tokens, what the agent is told, and what a call costs your server. It is for the developer who opens a flow to such an agent.

## A flow as a tool

You offer a flow by a name and a text that says what it does. The agent reads both, decides when to call the flow, and gets what the run returned. Each call asks for a queued run of the flow's active version. The flow's fences hold for it, and the run is on the page Runs with its steps and its cost.

To open a flow to an agent:

1. Run the migrations (see [Installation](../reference/installation.md#installing)) and have a queue with a worker (see [A queue worker for Plexus](background-runs.md#a-queue-worker-for-plexus)).
2. Name a path for [the address](#the-address).
3. [Offer the flow](#offering-a-flow) on its page.
4. Make [a token](#tokens) on the page Triggers.
5. [Give the agent](#giving-them-to-an-agent) the address and the token.

Steps 3 and 4 are for one whom the gate `triggerPlexus` allows (see [Who may open it](dashboard.md#who-may-open-it)).

### The address

The address is off until your configuration names its path, in `plexus.mcp.path` or `PLEXUS_MCP_PATH`. In `config/plexus.php`, with a throttle:

<!-- sample: mcp-config -->
```php
<?php

return ['mcp' => ['path' => 'mcp', 'middleware' => ['throttle:10,1']]];
```

If your application caches its configuration or its routes, run `php artisan config:cache` and `php artisan route:cache` again after a change here.

`path`, `domain` and `middleware` follow the rules of a webhook's address (see [Webhooks](webhooks.md)). One rule more: `plexus.mcp.path may not be the hooks' path or lie under it.` That rule falls away where each of the two addresses names a domain and the domains differ. A path that breaks a rule turns the address off, and the box "Outside agents" on the page Triggers says which rule it was. The path must not be one that your application already answers at, such as that of its own MCP server.

The address knows an agent by its token alone. It has no session and none of the dashboard's gates. Call it over HTTPS, and check that your web server passes the `Authorization` header on to PHP. It does not offer OAuth, so an agent that can sign in only that way cannot use it.

A request that carries an `Origin` header, as one from a browser does, is checked by `laravel/mcp`. It lets through the origin of your `app.url` and those of the local machine, and answers any other with a 403. To allow more, publish the package's file with `php artisan vendor:publish --tag=mcp-config` and add a key to it: `'allowed_origins' => ['https://assistant.example.com']`.

### Offering a flow

On the flow's Versions page, the box "As a tool for outside agents" has the button "Offer as a tool". It asks for two things:

- **The tool's name:** 1 to 64 small letters, digits or underscores. One name is one flow's, so a name that another flow is offered by is refused. So is `run_result`, the name of [Plexus's own tool](#asking-for-a-run-again).
- **What it does:** up to 1000 characters. The agent decides by this text when to call the flow, so say what the flow does and what it gives back.

Any flow with an active version can be offered, whatever it starts at. What it starts at decides what the tool takes:

| The flow starts at | The tool takes |
| --- | --- |
| a chat | `text`, which is required, and the fields its trigger names. A call belongs to no conversation, so the flow remembers nothing of the calls before it. |
| a record | `event`, `key`, `fields` and `changed` |
| an event or a mail | `fields` |
| the end of a flow's run | `run`, `status`, `failure` and `fields` |
| any other trigger | the fields its trigger names, or `text` where it names none |

For a record, an event, a flow's end or a mail, Plexus writes the name of the record, the event, the flow or the mailbox itself, whatever the agent sends. Such a call starts a run also while the flow's trigger is off or only watches, and the trigger's conditions are not asked.

"Stop offering" ends the offer. The name and the text are then gone, and the tokens stay. An offered flow that has no active version stays offered, but agents are not shown it until it has one.

The offer is the key `tool` of the flow's settings, so it is in no version, and each change of it is in the settings' history. A flow file does not carry it. If you replace the settings with `plexus:settings` and a file, copy `tool` into the file, or the offer ends (see [Fences](fences.md#fences)).

### Tokens

The box "Outside agents" on the page Triggers lists the address, the flows offered and the tokens. "Make a token" asks for a name and for what the token may call:

- **Every flow that is offered,** those you offer later among them.
- **Only the flows chosen here.** The choice is of flows, so a tool that is renamed stays the token's.

A name is 1 to 64 letters, digits, `-` or `_`. No two tokens of outside agents have one name, whatever the case of its letters. There is no console command for these tokens, so outside the `local` environment your application must define `triggerPlexus` before anyone can make one. Give each agent a token of its own: its runs are named by the token, and one agent can then be shut out without the others.

The token is shown once, when it is made. Plexus stores a hash of it and its last four characters. What is said under "What never leaves" on [the webhooks' page](webhooks.md) about Telescope, Debugbar, logs and error reports holds for these tokens too.

A deleted token shuts its agent out at once. A call that waits at that moment is told `Unauthenticated.`, while its run goes on. A token you make later under the same name cannot ask for the runs of the deleted one.

### Giving them to an agent

Give the agent the address as that of a remote MCP server over HTTP, and the token as its bearer token. In Claude Code:

```bash
claude mcp add --transport http plexus https://example.com/mcp \
  --header "Authorization: Bearer <token>"
```

The agent then sees one tool for each offered flow that the token may call, and `run_result`. Each tool has the name and the text you gave, and says what it takes: the type of each field, its allowed values and whether it is required.

### What the agent is told

A call waits for its run to end, 50 seconds at most unless you set another time (see [The wait](#the-wait)). Then the agent is told what became of it:

| What happened | What the agent reads |
| --- | --- |
| The run is done. | The text it returned, or the whole output as JSON where it has no text, without its `ended_at` and `route`. An output that holds more than a text, and is not a list, is given as structured content too. |
| The run has not ended, or waits for a person. | `Run 412 is running. Ask run_result with the number 412 for what it gave.` The number and the status are structured content too, as `run` and `status`. |
| The run failed by a limit of steps or time, waited too long on the queue, was not taken by the queue, or was ended by a step "End as failed". | The run's own error. For the step, that is the message you wrote. |
| The run failed in another way. | The kind of failure in plain words, such as `The run failed: an error in a node.`, or `The run failed.` where the kind has no words. |
| A person stopped the run while it waited. | `The run was stopped.` |
| A fence refused the run. | The words of the flow's `refused` setting for that reason, or the sentence a webhook gives where it has none. |
| The arguments do not fit. | What is wrong with them, twenty sentences at most, as `The input does not fit what the flow takes. topic is required` |
| The queue would play the run inside the request. | `Nothing was started: this host's queue would play the run inside the request.` |
| Something else kept the run from starting. | `The run could not be asked for.` The cause goes to your application's error reporting. |
| What the agent asked for could not be read. | `The answer could not be read. Try again later.` The cause is reported too. |

Every row but the first two is an error to the agent. Plexus itself never tells an agent an exception's message or the name of the person who stopped a run. This holds for a flow that ended at a sub-flow's port `failed` too: the `error` in its output says why the called run failed in the words of the rows above. The message of a step "End as failed" goes to the agent as it is, though. If yours prints another step's error, as `{{ nodes.fetch.error }}` does, it may pass an exception's message on.

A flow that is no longer offered, or has no active version, is no tool any more: a call of it is answered as a call of a tool that is not there.

### Asking for a run again

`run_result` takes the number of a run, waits as a call does, and answers by the same table. It answers only for the runs that the same token started. For any other number it says `No run 412 was started with this token.`, and so it does once `plexus:prune` has deleted the run.

**A call sent twice is two runs.** There is no key for it, as a webhook has with `Idempotency-Key`. An agent that got no answer may call again. Keep this in mind before you offer a flow that sends or publishes something.

### The wait

`plexus.mcp.wait` is how many seconds a call waits for its run, from 0 to 120. Any other value reads as 50. With 0 the agent gets the run's number at once and asks `run_result` for the rest.

- **A waiting call holds a PHP worker** until the run ends or the time is up, also after the agent has hung up. A run that waits for a person holds it for the whole time. One token can hold as many workers as it opens calls, so name a throttle in `plexus.mcp.middleware`, and set a shorter wait where you have few workers. A throttle counts every request of a minute, also those that ask for the list of tools or for `run_result`, however many are open at once, so keep its number under the workers you can spare. It runs before the token is known, so Laravel's own counts by the address a request comes from.
- **Every time limit on the way must be longer than the wait:** PHP's, that of PHP-FPM, the web server's and a gateway's. If one of them cuts the call off, the run goes on, but the agent never learns its number and may start another.

### What to set up beside it

- **The queue.** Its connection must be one that a worker plays, so `sync` starts nothing. While no worker runs, each run stays `queued`, and the agent is told so, until the run expires (see `expire_minutes` in [Configuration](../reference/configuration.md)).
- **Limits and a budget.** The agent decides how often it calls. The caller of its runs is `agent:<the token's name>`, so a limit `by: caller` counts each token by itself. A run that a fence refuses as the call asks for it is not stored. See [Fences](fences.md).
- **The mail about failed runs.** Nobody in your application watches these runs, so one that fails is mailed to `failures.to`, and the flow's card counts it (see [A mail when a run fails](background-runs.md#a-mail-when-a-run-fails)).

In the runs' list these runs are those of `mcp`, the value of their `triggered_by`. They have no thread and no key.

A request may be 65536 bytes long (64 KB). This bound is fixed, and `hooks.max_bytes` does not change it. Too long a body, one that is not JSON and one that is no JSON object, such as a batch of messages, are answered as a webhook's are, and so is an unknown token (see the answers on [the webhooks' page](webhooks.md)).

What it does not do: send an answer in parts as it is written, or keep a conversation from one call to the next.
