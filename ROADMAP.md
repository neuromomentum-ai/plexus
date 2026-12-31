# Roadmap

What comes next in Plexus, in the order it is built.

There are no dates here. A version is released when its tests pass and its review is done. Each version below is a [milestone](https://github.com/neuromomentum-ai/plexus/milestones) with its issues, where you can follow the work or comment on it.

Before v1.0.0 the second number names a stage of the work, and the third a part of that stage small enough to be built and reviewed at once. A part only adds to what is there. A change that asks something of your application comes with the first version of a stage, with an upgrade note. If a mend is needed in between, it takes the next free number and the parts after it move by one, so read the numbers within a stage as an order. From v1.0.0 the numbers follow semantic versioning.

Plexus is an engine for agent flows that must be trusted. Every new piece goes through the gates that exist today: versions are immutable and hashed, a version that calls a model goes live only after an evaluation of that exact version has passed, and fences stand in front of every run that an application, a schedule, a webhook or an event starts. An evaluation plays a flow outside the fences.

## v0.7: Tools and MCP

This stage opens flows to agents outside your application, makes the dashboard easier to read, and gives the tools a flow can use a page of their own. A tool will also be able to give back a picture, a sound or another file, for a later step or your application to use.

### v0.7.1: A dashboard that reads easier

This part is planned to make a flow and its runs easier to follow in the dashboard. It changes nothing in the versions you have stored.

- **A step's form in groups.** The form of a step is planned to be laid out in groups that open and close. A closed group says in one line what it holds. The help of a setting says what it does, when to change it and what holds when you leave it empty.
- **Cards that say what a step does.** A card in the editor is planned to show up to three lines about its step, such as what an agent is asked, which tool a step calls or what a trigger takes.
- **A run watched while it plays.** The page of a run is planned to show the steps one after another as they are played, and to mark the step at work. After a failed run goes on, the route played before is paler.
- **A run from the editor.** You are planned to run the version open in the editor, a draft among them, and to watch it on the cards, if your application allows you to run flows. A draft's run is real: its tools act and its cost counts. It starts no flow that listens for this flow's end, does not count toward resting the flow, and raises no `RunEnded` event. Your application can tell it by its kind of start, `draft`.
- **A value read as fields or as JSON.** What a run was asked, and what a step was given or returned, is planned to be shown by its fields, with the line breaks of its text and over the full width. You can switch it to JSON and back.
- **Shorter pages.** The list of flows is planned to get a search and a few filters. The Settings page is planned to hide the providers and models that are not in use until you ask for them.

### v0.7.2: A page for tools

One page of the dashboard is planned to list every tool a flow can use. Today a tool is registered by a line of your code, and Plexus ships one tool, `read_feed`.

- **Your application's tools.** The tools your application registers are planned to stand on that page. The code that registers a tool today is planned to keep working unchanged. The ready-made tools and the tools of MCP servers join the page in the two versions that follow.
- **Limits for each tool.** You are planned to set the most calls a tool may get in one run, and what a call counts as in the run's cost, so that a flow's budget holds for spending Plexus cannot see. You also choose whether an evaluation calls the tool.
- **An agent's calls on the run's page.** The page of a run is planned to list the tools an agent called, with what each was given and what it answered.

### v0.7.3: Ready-made tools

- **Ready-made tools.** Four tools are planned to ship with Plexus, beside `read_feed`. Each is planned to be off until you turn it on, and to act only within what its settings name:
  - **`http_request`:** https only, to the hosts you allow, with a bound on time and size.
  - **`send_mail`:** to the addresses you allow, not to an address a model invents.
  - **`notify`:** through your application's Laravel notifications, from a list your application gives.
  - **`dispatch_job`:** for the jobs you register.

### v0.7.4: Tools of MCP servers

- **Tools of MCP servers.** An MCP server is planned to be added on the page for tools by its address, with a key or a sign-in, or declared in your code. You choose one by one which of its tools a flow may use.
- **Files a tool gives back.** A picture, a sound or a document in a tool's answer is planned to be kept as a file with the run. The run's page shows it, a later step can take it, and your application reads it from the run's result.
- **Pictures for a model.** An agent, classify or judge step is planned to give its model pictures that earlier steps made, where the model takes pictures.

### v0.7.5: A person is asked before a call

- **A yes before each call.** A tool can be set so that a run is planned to wait before each call of it, as at an approval step, until a person says yes or no. After a no the model gets the person's note in place of the tool's answer, and goes on.

### v0.7.6: A file as a flow's input

- **A file as input.** A field of a flow's input is planned to take a picture, a sound or another file. You choose the file when you run the flow by hand, a webhook sends it or a link to it, and your code or a calling flow hands it over. A case keeps the file, so an evaluation runs with it.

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
