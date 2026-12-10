# Roadmap

What comes next in Plexus, in the order it is built.

There are no dates here. A version is released when its tests pass and its review is done. Each version below is a [milestone](https://github.com/neuromomentum-ai/plexus/milestones) with its issues, where you can follow the work or comment on it.

Plexus is an engine for agent flows that must be trusted. Every new piece goes through the gates that exist today: versions are immutable and hashed, a version that calls a model goes live only after an evaluation of that exact version has passed, and fences stand in front of every run that an application, a schedule or a webhook starts. An evaluation plays a flow outside the fences.

## Now

### v0.3.2: A run's names in one place

This release is planned to gather what the code writes by hand in many places, so that v0.4.0 can add its new status, its new failure and its two node types in one place each. A run's statuses, the codes a failed run ends with and its kinds of start will be named once in PHP and once in the dashboard, and so will an evaluation's statuses, the results of its cases and a version's states. The rule for when a run that no longer answers is read as abandoned will be written once, with its default. Every `plexus.*` setting will be read in one place each, at the moment of the call, so a setting changed at run time still takes. The limit of a person's note (2000 characters) and of a line the database keeps (255) will each be written once, and the dashboard's built-in node types will be one table.

It is planned to change only two small things your application can see. A run exactly as old as the limit after which a run is read as abandoned will be closed by that call of `php artisan plexus:prune`, where it was left to the next; the dashboard already showed it as abandoned. And a run that is refused will always carry `triggered_by` and `input`, where some refusals lacked them, and a `thread_id`, null where the refusal was not on a thread. `$run->status`, `$run->failure` and the like will give the same words, so a comparison with `'done'` keeps working; no setting will be renamed, and there will be no migration.

The dashboard's own code is planned to be gathered in the same way: its dialogs will share one piece of code, the canvas page's version bar will become a part of its own, and the page will no longer scroll, or shift sideways, behind an open dialog. These parts are planned for this release if they are ready with it, and for the next one otherwise.

### v0.4.0: A run can wait

- **Approval node.** A run stops and waits for a person. The dashboard and an API show what waits. A yes or a no, with a note and the person's name, resumes the run on the queue. A time limit sends the run down a branch for "no answer". An event tells your application that a run has started to wait, so that it can tell the person. It is planned for flows with a manual, a schedule or a webhook trigger, not for a flow with a chat trigger (`trigger.chat`).
- **Delay node.** A run waits ("wait three days") and then goes on, on the queue.

Both need one new ability, planned for this version: a run that stops at a node, keeps what its steps have produced, and goes on later.

Its design plans this: a run your application starts and waits for in the same call (`Plexus::run()`) will come back with the status `waiting` and go on later on the queue; neither node will be allowed in a flow with a chat trigger; a "no" may send the run back to be done again, a set number of times; it will be possible to stop a run that waits; and answering or stopping will need a gate of its own, `approvePlexus`. A run that waits will need a queue that plays a job later and `php artisan plexus:schedule` running every minute.

One change in this version is to be read before you update. Where `PLEXUS_QUEUE_CONNECTION` is set but empty, it will name your application's default queue connection, as it already does for a queued run. An evaluation, a schedule, a webhook or "Run now" that was refused because no queue worker could play it will then start, if the default connection is one a worker plays, and a flow that calls a model will spend money where it was refused before.

## Next

### v0.5.0: Flows start flows

- **Sub-flow node.** One flow calls another flow and gets its output. The called flow's own fences are to apply. Which version of the called flow runs, and how the evaluation gate covers it, are still open; both will be decided when v0.5.0 is designed.
- **A model event starts a flow:** created, updated or deleted.
- **Any Laravel event starts a flow.**
- **An incoming mail starts a flow.**

Every trigger is planned to keep the same rules:

- one event makes one run;
- a run starts only after the database transaction that raised the event has committed;
- only the fields you name go into the run's input;
- a trigger belongs to a version of the flow and goes live with it through the same gate;
- a flow cannot set itself off without end.

The last rule is planned to hold for a sub-flow too: a flow that calls a flow that calls the first is to be stopped at a set depth.

### v0.6.0: Flow control

- **Transform node.** It reshapes a step's output for the next step without a model call.
- **Loop over a list.** "Do this for each item", with an upper bound, so that a loop cannot spend without end. Today the one loop a graph has is a judge sending a reply back to its agent.
- **Error branch.** A branch taken when a node fails, instead of the whole run failing, beside the `refused` and `cut` ports an agent and a classify can have today.

### v0.7.0: Ready-made tools

Tools planned to ship with Plexus, beside `read_feed`, the one tool it ships today. Each is planned to act only within what your configuration names.

- **`http_request`:** https only, to the hosts you allow, with a bound on time and size.
- **`send_mail`:** to the addresses or roles you allow, not to an address a model invents.
- **`notify`:** through your application's Laravel notifications.
- **`dispatch_job`:** for the jobs you register.

## Later

Planned, with no version and no order yet:

- **Vector knowledge.** Search over many documents with pgvector, ingestion on the queue, and optional citations.
- **Tracing.** An OpenTelemetry export of each run and step, with redaction before anything leaves your application. Off by default.
- **Streaming replies** for flows run on a thread (`trigger.chat`).
- **An MCP server.** An outside agent lists flows, reads a version, drafts a new one, runs a draft and starts an evaluation, under the dashboard's gates.
- **An AI builder in the dashboard.** Describe a flow and get a draft version. The draft is held to the same evaluation gate as a flow a person built.
- **Developer conveniences.** Pin a node's output, replay a run with changed input, retry one failed step, and a fluent PHP builder for flows.
- **Extension points,** before v1.0: a scope resolver, pages added to the dashboard, events for what a person does, and a resolver for a provider's key.

## Have a say

Open an [issue](https://github.com/neuromomentum-ai/plexus/issues) to ask for something that is not here, or comment on an issue of a milestone. The order can change with what people ask for.

What each released version changed is in [CHANGELOG.md](CHANGELOG.md).
