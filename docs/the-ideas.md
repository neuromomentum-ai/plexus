# The ideas

This page names the parts a flow is made of and the two rules behind the design: the model decides and the graph acts, and an agent's instructions never change between calls. If you are new to Plexus, read it before the others.

Plexus is a Laravel package for building AI agent flows as graphs of nodes. A node can be an agent with tools and documents, a classifier, a condition, a guard or a judge. A flow is stored as versioned data in your database. It runs inside your Laravel application, with no second server, on top of the official `laravel/ai` SDK.

An agent library has you write an agent as a class. In Plexus an agent is one node of a flow. A visual workflow service runs beside your application. A Plexus flow runs inside your application.

What Plexus does with a flow:

- It imports the flow from a file, or you make it in the dashboard.
- It stores each version of the flow, hashed.
- It runs the flow in the process that calls it, or on the application's queue. A run can be started by a chat, a schedule, a webhook, a record that changes, a Laravel event, the end of a flow's run or a mail your application hands over (see [Triggers](guides/triggers.md)). An agent outside your application can start one too (see [Outside agents](guides/outside-agents.md)). Another flow can call it too (see [A flow that calls a flow](guides/building-a-flow.md#a-flow-that-calls-a-flow)).
- It records every step of a run, with what its node was given (the step's `input`).
- It evaluates a version that calls a model, and lets you activate the version that passed.
- It exports a version to a file again.

## The parts of a flow

A **flow** is a named thing you want done, such as answering a question in a chat or sorting an incoming request. It has a slug. A flow holds **versions**.

A **version** is one graph, together with:

- the documents that go with it;
- its own copies of the skills its agents name (see [Skills](guides/skills.md));
- the versions of the host components it relies on ([Extending](reference/extending.md#extending)).

A version is immutable. Its graph, documents, skills, host components, hash, number and flow cannot change after it is stored; changing one raises an exception. Its hash is the SHA-256 of that content, so importing the same content twice gives the same version, whatever its note.

Where the nodes are drawn is not content. A version keeps it apart, as its `layout`, outside the hash. Importing the same content with the nodes moved updates the layout of the version it already is.

An imported version is a draft. The flow runs its active version, which you choose with `plexus:activate`. A version that calls a model can be chosen only once an evaluation of it has passed. Deleting the active version is refused; activate another first.

A **node** is one step of the graph. It has a **type** (an agent, a condition, an output, and so on) and a **config** that belongs to that type.

An **edge** joins a **port** of one node to another node. A port is a named exit:

- most nodes have one port, `out`;
- a condition has one per case, and `else`;
- a judge has `pass`, `fail` and `exhausted`;
- a classifier has one per label of the class it routes by;
- a step that repeats others for each item of a list has `each` and `done`.

A run follows the single edge that leaves the port a node chose. It ends when that port has no edge, or the node has no ports.

A **run** is one walk through a version, from its trigger node. It gets an input (`['text' => '...']`). Each node's output is kept under the node's id, and the last node's output is the run's output.

A run can belong to a **thread**: a conversation whose earlier messages the agent nodes can read. A thread grows by two messages (the user's, and the answer) after each successful run in which neither the input text nor the output text is blank.

Nodes read the run through templates:

- `{{ input.text }}` is the run's input.
- `{{ nodes.decide.structured.text }}` is a key of the output of the node with the id `decide`.
- `{{ last.text }}` is a key of the output of the latest node that put something out. A node with no output, such as a condition, leaves `last` as it was, so an output node right after a condition still reads the node before it.

A list or an object becomes JSON, and a missing value becomes an empty string.

## Decide, then act

An agent that answers freely may say anything, and you cannot guarantee its exact words. Plexus is built so that a flow can split the work:

1. An agent node answers with a structured decision (a kind, a language, a text).
2. A condition node routes on that decision.
3. Whatever must be said word for word is said by an output node that holds fixed text, so the model cannot rephrase it.

In the [worked example](a-worked-example.md) the model decides whether to answer or to decline, and the refusal is a fixed sentence in an output node.

What a message is (its language, its intent, its kind) is decided the same way, by a model in a step of its own, the `classify` node. It chooses one label per class from the list you wrote, and its answer is checked against that list. Code then carries the decision out, by the port that the label names.

Plexus does not read what a message means with a keyword list, a count of letters or a regular expression. A `condition` acts on a value that an earlier node already put out, such as a decision's `kind` or a number. Its `matches` operator is for such values, not for working out what a user meant.

## The cache rule

An agent's instructions are the node's own `instructions`, followed by every document of the knowledge it names. They are the same on every call of a version, because nothing of a run is ever put into them. The conversation history, the run's input and a judge's feedback travel as messages instead, so a provider that caches the start of a request can reuse the instructions on every call.
