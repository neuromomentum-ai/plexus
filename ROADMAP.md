# Roadmap

What comes next in Plexus, in the order it is built.

There are no dates here. A version is released when its tests pass and its review is done. Each version below is a [milestone](https://github.com/neuromomentum-ai/plexus/milestones) with its issues, where you can follow the work or comment on it.

Plexus is an engine for agent flows that must be trusted. Every new piece goes through the gates that exist today: versions are immutable and hashed, a version that calls a model goes live only after an evaluation of that exact version has passed, and fences stand in front of every run that an application, a schedule, a webhook or an event starts. An evaluation plays a flow outside the fences.

## Now

### v0.5.4: Every setting is a form

- **Forms for the other structured settings.** A classify node's classes, an agent's structured answer, the options of a guard and of a case's checks, a case's examples and the judge's settings are planned to be rows with choices in place of JSON. What rows cannot draw is shown as it is stored and is not typed. A JSON box stays only on a field that your application's own node type declares as JSON.
- **Choices in place of typed names.** The node that feedback goes to, a classify node's route, a provider, and a check's node and port are planned to be chosen from those there are. A model is chosen from those of Settings, and a new one is added there.
- **No key kept unread.** The boxes that took any key are planned to go from the package's own nodes, a case's checks and examples and the judge. A stored key that no field describes is shown and can be removed.
- **A model's temperature.** A temperature is planned as a field of a node that calls a model and of the judge, for the models that take one.
- **Fields for your own guards and checks.** Your application is planned to say the fields of its own guards and checks, so that the dashboard asks for each by its kind.
- **Unsaved edits are kept.** Unsaved edits are planned to be kept as a draft in the browser for 30 days, on the canvas and on every form that asks before you leave it. Reopening the page offers to continue them or discard them, and a list in the head shows what is kept.

## Next

Two versions add a trigger: the end of another flow's run, in v0.5.5 below, and an incoming mail, in v0.5.7 below. Each is planned to keep the rules that the triggers at a record and at a Laravel event keep today:

- one event makes at most one run of a flow;
- a run starts only after the database transaction that raised the event has committed;
- only the fields you name go into the run's input;
- a trigger belongs to a version of the flow and goes live with it through the same gate;
- a new trigger only watches until a person turns it on;
- a flow cannot set itself off without end;
- an evaluation starts no run of another flow.

### v0.5.5: Chains

- **A flow starts when another flow's run ends,** with the fields of that run's output that you name.
- **A chain on one page.** A run's page shows what started it and what it started.
- **A chain budget.** A bound on what a whole chain may spend, beside the bound on its depth.

### v0.5.6: Flows call flows

- **Sub-flow node.** One flow calls another flow and gets its output. The called flow's own fences apply, and the called run is a run of its own. The node is planned to draw the fields the called flow's trigger names as a form, with no JSON to type.
- **The called version is pinned.** The caller's version holds the exact version of the called flow and runs only that one. An evaluation of the caller plays the called version too, so the gate proves what runs. A new version of the called flow reaches a caller through a new version of the caller and its evaluation.
- **Who is affected.** Before a new version of a called flow is activated, the dashboard lists the flows that call it and the version each of them runs.

### v0.5.7: A mail starts a flow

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
- **A page for these tools.** A page of the dashboard is planned where the tools Plexus ships are switched on and their settings are kept. A line of your code that registers one of them today is planned to keep working unchanged.

### v0.8.0: A chat window

- **A chat window in the dashboard,** for a flow that starts at a chat trigger. You write to the flow as its user would, turn after turn on one thread. Beside each answer you see the route it took through the graph, what every step was given and returned, how long it took and what it cost. Today the dashboard shows a flow's conversations and cannot hold one.
- **A draft can be talked to.** The window is planned to run the version you choose, a draft among them, so a new version can be tried in a conversation before its evaluation. A version that calls a model still goes live only after an evaluation of it has passed.
- **A conversation becomes a case.** A conversation you tried is planned to be saved as one of the flow's cases, with all its turns, so that every later evaluation plays it.
- **Suggested replies.** An output node is planned to carry a list of replies that the flow suggests after its answer. The chat window shows them as buttons, and your application reads them from the run's output to draw its own. A reply that is chosen is sent as the user's next turn.

### v0.8.1: Replies as they are written

- **Streaming replies** for flows run on a thread (`trigger.chat`). The answer is planned to arrive as the model writes it, in the chat window and in your application's code.

## Later

Planned, with no version and no order yet:

- **A run started once,** at a day and hour you set.
- **Vector knowledge.** Search over many documents with pgvector, ingestion on the queue, and optional citations.
- **Tracing.** An OpenTelemetry export of each run and step, with redaction before anything leaves your application. Off by default.
- **An MCP server.** An outside agent lists flows, reads a version, drafts a new one, runs a draft and starts an evaluation, under the dashboard's gates.
- **An AI builder in the dashboard.** Describe a flow and get a draft version. The draft is held to the same evaluation gate as a flow a person built.
- **Developer conveniences.** Pin a node's output, replay a run with changed input, retry one failed step, and a fluent PHP builder for flows.
- **Extension points,** before v1.0: a scope resolver, pages added to the dashboard, events for what a person does, and a resolver for a provider's key.

## Have a say

Open an [issue](https://github.com/neuromomentum-ai/plexus/issues) to ask for something that is not here, or comment on an issue of a milestone. The order can change with what people ask for.

What each released version changed is in [CHANGELOG.md](CHANGELOG.md).
