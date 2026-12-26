# Roadmap

What comes next in Plexus, in the order it is built.

There are no dates here. A version is released when its tests pass and its review is done. Each version below is a [milestone](https://github.com/neuromomentum-ai/plexus/milestones) with its issues, where you can follow the work or comment on it.

Before v1.0.0 the second number names a stage of the work, and the third a part of that stage small enough to be built and reviewed at once. A part only adds to what is there. A change that asks something of your application comes with the first version of a stage, with an upgrade note. If a mend is needed in between, it takes the next free number and the parts after it move by one, so read the numbers within a stage as an order. From v1.0.0 the numbers follow semantic versioning.

Plexus is an engine for agent flows that must be trusted. Every new piece goes through the gates that exist today: versions are immutable and hashed, a version that calls a model goes live only after an evaluation of that exact version has passed, and fences stand in front of every run that an application, a schedule, a webhook or an event starts. An evaluation plays a flow outside the fences.

## Now

### v0.5.8: A better approval mail

- **The mail shows the whole text to approve.** Today it cuts the text at 2000 characters, and the rest is only in the dashboard.
- **It says what is asked.** The subject is planned to name the flow and the time limit. In the mail, the question and the text are planned to stand apart, with a button that opens the run in the dashboard, and a plain text part for mail programs that show no HTML. Your application can still replace the view with its own.

## Next

### v0.5.9: A loading mark

- **A page that is still reading shows a mark drawn from the logo.** Today it shows the word "Reading…" until its data arrives, and on a long list that word can stay on the screen for a while. The mark is planned to be the logo's three branches in motion.
- **One mark for every page.** Pages, long lists and the parts of a page that read on their own are planned to show the same one.

## v0.6: The flow's shape

This stage covers what happens when a step fails, and adds two nodes that shape the work between steps.

### v0.6.0: An error branch

- **Error branch.** A branch taken when a node fails, instead of the whole run failing, beside the `refused` and `cut` ports an agent and a classify can have today and the `failed` port of a sub-flow.

### v0.6.1: A failed run goes on

- **A failed run goes on from the step that failed.** Today a run that failed stays failed, and running the flow again repeats every step and its cost. A failed run is planned to be continued from the dashboard at the step that failed, with what the earlier steps returned kept.

### v0.6.2: A run becomes a case

- **A run becomes a case.** A run on the Runs page is planned to be saved as one of the flow's cases, with the input it was given, so that every later evaluation plays it. A fault seen once in a real run is then tested in every later version.

### v0.6.3: A transform node

- **Transform node.** It reshapes a step's output for the next step without a model call.

### v0.6.4: A loop over a list

- **Loop over a list.** "Do this for each item", with an upper bound, so that a loop cannot spend without end. Today a graph goes back only where a judge or an approval sends the work to be done again.

## v0.7: Tools and MCP

This stage opens flows to agents outside your application, and gives the tools a flow's agents use a page of their own.

### v0.7.0: Flows as MCP tools

- **An outside agent calls a flow.** A flow you choose is planned to be offered as a tool over MCP, so that an agent outside your application, or an assistant in an editor, can call it. Only the flows you name are offered, and a call runs the live version.
- **A call is a run like any other.** The fences stand in front of it, and the run is on the Runs page with its steps and its cost.

### v0.7.1: A page for tools

One page of the dashboard is planned for the tools a flow's agents can use. Today a tool is registered by a line of your code, and Plexus ships one tool, `read_feed`.

- **A page for tools.** Each tool is switched on there and its settings are kept there. A line of your code that registers a tool today is planned to keep working unchanged.
- **Your application's tools.** The tools your application registers are planned to stand on that page. The ready-made tools and the tools of MCP servers join them in the two versions that follow, so that every tool a flow can use is in one list.

### v0.7.2: Ready-made tools

- **Ready-made tools.** Four tools are planned to ship with Plexus, beside `read_feed`. Each is planned to act only within what your configuration names:
  - **`http_request`:** https only, to the hosts you allow, with a bound on time and size.
  - **`send_mail`:** to the addresses or roles you allow, not to an address a model invents.
  - **`notify`:** through your application's Laravel notifications.
  - **`dispatch_job`:** for the jobs you register.

### v0.7.3: Tools of MCP servers

- **Tools of MCP servers.** An MCP server you name is planned to be connected on the page, and the tools it offers chosen one by one.

## v0.8: A chat window

This stage puts a chat window into the dashboard, and then shows a reply while it is being written.

### v0.8.0: A chat window

- **A chat window in the dashboard,** for a flow that starts at a chat trigger. You write to the flow as its user would, turn after turn on one thread. Beside each answer you see the route it took through the graph, what every step was given and returned, how long it took and what it cost. Today the dashboard shows a flow's conversations and cannot hold one.
- **A draft can be talked to.** The window is planned to run the version you choose, a draft among them, so a new version can be tried in a conversation before its evaluation. A version that calls a model still goes live only after an evaluation of it has passed.
- **A conversation becomes a case.** A conversation you tried is planned to be saved as one of the flow's cases, with all its turns, so that every later evaluation plays it.
- **Suggested replies.** An output node is planned to carry a list of replies that the flow suggests after its answer. The chat window shows them as buttons, and your application reads them from the run's output to draw its own. A reply that is chosen is sent as the user's next turn.

### v0.8.1: Replies as they are written

- **Streaming replies** for flows run on a thread (`trigger.chat`). The answer is planned to arrive as the model writes it, in the chat window and in your application's code.

## v0.9: Vector knowledge

Today the documents of a knowledge base are given to the model whole, which suits a few documents. This stage adds search over many.

### v0.9.0: Search over many documents

- **Vector knowledge.** A knowledge base is planned to be searched: its documents are cut into chunks, each chunk gets an embedding, and a step is given only the chunks that fit the question. The vectors are planned to be kept in PostgreSQL with pgvector, on a database connection of their own, so that your application's main database stays what it is.

### v0.9.1: Sources read on the queue

- **Ingestion on the queue.** A source is planned to be read by a queued job: a file you upload, a URL read once, or a source class your application registers.

### v0.9.2: Citations

- **Citations.** An answer is planned to name the documents it drew on, where a flow asks for that.

## v0.10: Extension points

The last stage before v1.0.0 lets your application, or a package built on Plexus, add to it without a fork.

### v0.10.0: A scope resolver

- **A scope resolver.** Every read and write of flows, runs, knowledge, tokens and budgets is planned to pass a resolver your application can bind. By default there is one scope, as today.

### v0.10.1: Pages added to the dashboard

- **Pages added to the dashboard.** Your application, or a package, is planned to add a page of its own to the dashboard, with a place in the menu.

### v0.10.2: Events for what a person does

- **Events for what a person does.** Plexus is planned to fire a Laravel event when a person acts in the dashboard, such as making a version live or answering an approval, so that your application can keep its own record.

### v0.10.3: A resolver for a provider's key

- **A resolver for a provider's key.** Where a provider's key comes from is planned to be a resolver your application can bind. By default the key is read from your configuration, as today.

## v1.0

### v1.0.0: The first stable version

No new features are planned for it. The interface your application relies on is declared stable, the upgrade notes are gathered into one guide, and the documentation is read through once more. From this version the numbers follow semantic versioning.

## Later

Planned for after v1.0.0, with no version and no order yet:

- **A run started once,** at a day and hour you set.
- **Tracing.** An OpenTelemetry export of each run and step, with redaction before anything leaves your application. Off by default.
- **Flows built over MCP.** An outside agent lists flows, reads a version, drafts a new one, runs a draft and starts an evaluation, under the dashboard's gates.
- **An AI builder in the dashboard.** Describe a flow and get a draft version. The draft is held to the same evaluation gate as a flow a person built.
- **Developer conveniences.** Pin a node's output, replay a run with changed input, and a fluent PHP builder for flows.

## Have a say

Open an [issue](https://github.com/neuromomentum-ai/plexus/issues) to ask for something that is not here, or comment on an issue of a milestone. The order can change with what people ask for.

What each released version changed is in [CHANGELOG.md](CHANGELOG.md).
