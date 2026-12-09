# The ideas

This page names the parts a flow is made of and the two rules the design follows: the model decides and the graph acts, and the instructions of an agent never change between calls. Read it before the other pages if you are new to Plexus.

Plexus is a Laravel package for building AI agent flows as graphs of nodes: agents with tools and documents, classifiers, conditions, guards and judges. A flow is stored as versioned data in your database and runs inside your Laravel application, with no second server, on top of the official `laravel/ai` SDK. A flow version is immutable and hashed, and a version whose graph calls a model goes live only after an evaluation of that exact version has passed. It imports a flow from a file, or makes one in the dashboard; stores each version of it, hashed; runs it in the process that calls it or on the application's queue, started by a chat, a schedule or a webhook; records every step of a run with what its node was given (the step's `input`); evaluates a version that calls a model, activates the one that passed, and exports it again.

Its neighbours are different things. `redberry/synapse` is a development playground for agents written as classes, and n8n, Langflow and Flowise are separate services you run beside your application.

## The ideas

A **flow** is a named thing you want done, such as answering a question in a chat or sorting an incoming request. It has a slug. A flow holds **versions**.

A **version** is one graph, the documents that go with it, its own copies of the skills its agents name (see [Skills](guides/skills.md)), and the versions of the host components it relies on ([Extending](reference/extending.md#extending)). It is immutable: its graph, documents, skills, host components, hash, number and flow cannot change after it is stored, and changing one raises an exception. Its hash is the SHA-256 of that content, so importing the same content twice gives the same version, whatever its note. Where the nodes are drawn is not content: a version keeps it apart, as its `layout`, outside the hash, and importing the same content with the nodes moved updates the layout of the version it already is. A version is a draft when imported, and the flow runs its active version, which you choose with `plexus:activate`; a version that calls a model can be chosen only once an evaluation of it has passed. Deleting the active version is refused; activate another first.

A **node** is one step of the graph, of a **type** (an agent, a condition, an output, and so on) with a **config** that belongs to that type. An **edge** joins a **port** of one node to another node. A port is a named exit: most nodes have one, `out`; a condition has one per case and `else`; a judge has `pass`, `fail` and `exhausted`; a classifier has one per label of the class it routes by. A run follows the single edge that leaves the port a node chose, and ends when that port has no edge, or the node has no ports.

A **run** is one walk through a version, from its trigger node. It gets an input (`['text' => '...']`), each node's output is kept under its id, and the last node's output is the run's output. A run can belong to a **thread**, a conversation whose earlier messages the agent nodes can read and which grows by two messages (the user's, the answer) after each successful run whose input text and output text are both not blank.

Nodes read the run through templates. `{{ input.text }}` is the run's input, `{{ nodes.decide.structured.text }}` is a key of the output of the node with the id `decide`, and `{{ last.text }}` is a key of the output of the latest node that put something out: a node with no output, such as a condition, leaves `last` as it was, so an output node right after a condition still reads the node before it. A list or object becomes JSON, and a missing value becomes an empty string.

### Decide, then act

An agent that answers freely may say anything, and what it says word for word cannot be guaranteed. Plexus is built around a different shape. An agent node answers a structured decision (a kind, a language, a text). A condition node routes on that decision. Whatever must be said word for word is said by an output node that holds fixed text, so the model never has the chance to rephrase it. The model decides, and the graph acts.

The [worked example](a-worked-example.md) does exactly this: the model decides whether to answer or to decline, and the refusal is a fixed sentence in an output node.

What a message is (its language, its intent, its kind) is decided the same way: by a model, in a step of its own, the `classify` node, which chooses one label per class from the list you wrote and has its answer checked against that list. Code then carries the decision out, by the port that the label names. Plexus does not read what a message means with a keyword list, a count of letters or a regular expression. A `condition` acts on a value that an earlier node already put out (a decision's `kind`, a number); its `matches` operator is for such values, not for working out what a user meant.

### The cache rule

The instructions of an agent are the node's own `instructions` followed by every document of the knowledge it names. They are the same on every call of a version: nothing of a run is ever put into them. The conversation history, the run's input and a judge's feedback travel as messages. A provider that caches the start of a request can therefore reuse the instructions on every call.
