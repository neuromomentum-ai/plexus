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

### v0.5.0: Events start flows

- **A record's event starts a flow.** A record is an Eloquent model, and its events are created, updated and deleted.
- **Any Laravel event starts a flow.**
- **Sources are named in your code.** Your application registers which record or event may be listened to, and which fields may go into a run's input. The dashboard chooses among the registered names, and no other field goes into a run.
- **A new trigger only watches.** When a version with such a trigger first becomes active, the trigger is planned to record what it would have started, with the fields, and to start nothing until a person turns it on. It watches again when the trigger itself changes.
- **A run knows what started it.** A run that another run started is planned to hold its starter, also when a tool starts it from your code. A chain of runs is stopped at a set depth. A start that a trigger made and the depth stopped is stored as a refused run.

Every trigger is planned to keep the same rules:

- one event makes at most one run of a flow;
- a run starts only after the database transaction that raised the event has committed;
- only the fields you name go into the run's input;
- a trigger belongs to a version of the flow and goes live with it through the same gate;
- a flow cannot set itself off without end;
- an evaluation starts no run of another flow.

### v0.5.1: Conditions on a trigger

- **Conditions.** A trigger starts a run only when a field you name has changed, or holds a value you set.
- **Coalescing.** Several events of one record within a time you set make one run.

### v0.5.2: Every trigger on one page

- **A Triggers page** in the dashboard. For each flow that starts by a trigger it shows what the trigger listens to, whether it is on, when it last started a run, and how many runs it started and how many were refused in the last 24 hours.

### v0.5.3: Chains

- **A flow starts when another flow's run ends,** with the fields of that run's output that you name.
- **A chain on one page.** A run's page shows what started it and what it started.
- **A chain budget.** A bound on what a whole chain may spend, beside the bound on its depth.

### v0.5.4: Flows call flows

- **Sub-flow node.** One flow calls another flow and gets its output. The called flow's own fences apply, and the called run is a run of its own.
- **The called version is pinned.** The caller's version holds the exact version of the called flow and runs only that one. An evaluation of the caller plays the called version too, so the gate proves what runs. A new version of the called flow reaches a caller through a new version of the caller and its evaluation.
- **Who is affected.** Before a new version of a called flow is activated, the dashboard lists the flows that call it and the version each of them runs.

### v0.5.5: A mail starts a flow

- **An incoming mail starts a flow.** Your application receives the mail and hands it to Plexus with one call. The sender, the recipient, the subject and the text go into the run's input. Plexus itself is not planned to receive mail. The trigger keeps the triggers' rules.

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
