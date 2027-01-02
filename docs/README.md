# Plexus documentation

The pages of the documentation, by what you need: to start, to build, or to look up. If you are new to Plexus, begin with [Getting started](getting-started.md). The package's front page, with its requirements and installation, is [the README](../README.md).

## Start

- [Why Plexus](why-plexus.md): why we built it, how it sits beside tools you may already have, and when you do not need it.
- [Getting started](getting-started.md): from `composer require` to a run you can read in the dashboard, with no model and no key, and then a model.
- [The ideas](the-ideas.md): flows, versions, nodes, runs, and the two rules the design follows.
- [A worked example](a-worked-example.md): one flow from its file to a run, from the console and from PHP.

## Guides

- [The dashboard](guides/dashboard.md): the web interface, its pages, who may open it and where it lives.
- [Building a flow](guides/building-a-flow.md): a version's canvas, a node's settings and the graph's shape, edited and saved as a draft, the step that shapes values, the step that repeats steps for each item of a list, and a flow that calls another flow.
- [Evaluating a flow](guides/evaluating.md): the case set, the checks, the judge, the gate, playing and replaying an evaluation, overruling, and doing it from the browser.
- [Background runs](guides/background-runs.md): `Plexus::queue()` and the queued run, the console command, the mail when a run fails, and the queue worker that plays queued runs and evaluations.
- [Waiting for a person or a time](guides/waiting.md): the `approval` and `delay` nodes, a run that waits for a run it called, who may answer, the mail, stopping a run and what has to be running.
- [Schedules](guides/schedules.md): starting a flow by the clock, the scheduler's line and what a schedule's run is.
- [Webhooks](guides/webhooks.md): starting a flow from another service, a hook's address, tokens and answers.
- [Triggers](guides/triggers.md): starting a flow when a record changes, a Laravel event is raised, a flow's run ends or your application hands over a mail, what goes into the run, and how a new trigger watches first.
- [Outside agents](guides/outside-agents.md): a flow offered as a tool over MCP to an agent outside your application, the address and its tokens, and what the agent is told.
- [Settings](guides/settings.md): the dashboard's Settings page, its values and the catalog of models.
- [Skills](guides/skills.md): named bodies of instructions an agent loads, the library they are kept in, what a version holds of them and how a load runs.
- [Tools](guides/tools.md): a tool of your application from its class to a run: writing and registering it, the page Tools and its limits, a tool step, an agent, its calls, and renaming or removing it.
- [Knowledge in the library](guides/knowledge.md): documents kept in Plexus and given whole to an agent, written in the dashboard.
- [Fences](guides/fences.md): locks, rate limits, the day and month budget, the breaker, a host's check and the history of a flow's settings.

## Reference

- [Installation](reference/installation.md): what Plexus needs, its migrations and how to install it.
- [Configuration](reference/configuration.md): every key of `config/plexus.php`.
- [Node types](reference/node-types.md): the rules of a graph and every node type, with its settings, ports and output.
- [The flow file format](reference/flow-file.md): the JSON a version is exported to and imported from, key by key.
- [Extending](reference/extending.md): tools, guards, history builders, node types, components, records, events and mailboxes an application registers, a thread's entries, and the tools Plexus gives.
- [The console](reference/console.md): every Artisan command of Plexus.
- [What a run records](reference/run-records.md): the rows of a run, its steps, tokens and cost.
- [Housekeeping](reference/housekeeping.md): what the host schedules, what prune deletes, the weekly digest and the mail of held failures.
- [How it sits beside `laravel/ai`](reference/beside-laravel-ai.md): where Plexus ends and the SDK begins.
