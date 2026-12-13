# Roadmap

What comes next in Plexus, in the order it is built.

There are no dates here. A version is released when its tests pass and its review is done. Each version below is a [milestone](https://github.com/neuromomentum-ai/plexus/milestones) with its issues, where you can follow the work or comment on it.

Plexus is an engine for agent flows that must be trusted. Every new piece goes through the gates that exist today: versions are immutable and hashed, a version that calls a model goes live only after an evaluation of that exact version has passed, and fences stand in front of every run that an application, a schedule or a webhook starts. An evaluation plays a flow outside the fences.

## Now

### v0.4.3: The Schedules page, easier to use

- **Three actions in one menu.** Editing a time, switching it and deleting it are three buttons in each row today. Where the list is too narrow for them, they are planned to stand in a menu behind one button, so that the times stay a table in a narrower window.
- **Cards side by side.** Where the table does not fit, each time is a card. Two cards are planned to stand beside each other where there is room.
- **Clearer words.** The page is planned to say more plainly that a time was missed, cannot be read or has no next run. A last run that failed or was refused is to say why.
- **A time that cannot be read can be switched off.** Today it can only be edited or deleted.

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
- **Loop over a list.** "Do this for each item", with an upper bound, so that a loop cannot spend without end. Today a graph goes back only where a judge or an approval sends the work to be done again.
- **Error branch.** A branch taken when a node fails, instead of the whole run failing, beside the `refused` and `cut` ports an agent and a classify can have today.

### v0.7.0: Ready-made tools

Tools planned to ship with Plexus, beside `read_feed`, the one tool it ships today. Each is planned to act only within what your configuration names.

- **`http_request`:** https only, to the hosts you allow, with a bound on time and size.
- **`send_mail`:** to the addresses or roles you allow, not to an address a model invents.
- **`notify`:** through your application's Laravel notifications.
- **`dispatch_job`:** for the jobs you register.

## Later

Planned, with no version and no order yet:

- **A run started once,** at a day and hour you set.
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
