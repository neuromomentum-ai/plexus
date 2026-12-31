# The flow file format

The JSON file a flow version is exported to and imported from, key by key. Read it when you write, read or check a flow file.

## The flow file format

A flow file is JSON. It is what `plexus:export` writes and `plexus:import` reads, and the [worked example](../a-worked-example.md) is one.

| Key | Meaning |
| --- | --- |
| `plexus` | The file format's number, `1`. |
| `flow.slug`, `flow.name` | The flow's slug and its name (at most 255 characters). The flow is made on the first import. |
| `flow.settings` | The flow's operating settings (see [Fences](../guides/fences.md)), an object, `{}` when there are none. An import applies them only when it makes the flow, and an existing flow keeps its own, saying so in a note when the file's differ: `The flow <slug> already exists here and keeps its own settings; the file's settings differ from them and were not taken.` They are not part of the hash. The offer of the flow to outside agents, the key `tool`, is never in the file: an export leaves it out, and an import drops one it finds (see [Outside agents](../guides/outside-agents.md)). |
| `version.note` | A free note. It is not part of the hash. |
| `version.graph.schema` | The graph format's number, `1`. |
| `version.graph.nodes` | A list of `{id, type, config, position}`. `position` (`x`, `y`) is optional; it is the version's layout, kept for an editor and not part of any hash. |
| `version.graph.edges` | A list of `{from, port, to}`. The order of nodes and of edges in the file is not part of the graph: a version stores them sorted. |
| `version.knowledge` | An object of named knowledge bases (below). Optional. |
| `version.skills` | The version's copies of its skills: an object of `{description, instructions, tools}` under each skill's name (see [What a version holds](../guides/skills.md#what-a-version-holds)). An export writes it only when the version holds a skill, and leaves the key out otherwise. An import stores the copies as given; a skill a node names that the file does not carry is taken from the library. Optional. |
| `cases` | The flow's case set (see [The case set](../guides/evaluating.md#the-case-set)), or `null`. An import stores it only when it makes the flow; an existing flow keeps its own cases, saying so in a note when the file's differ: `The flow <slug> already exists here and keeps its own cases; the file's cases differ from them and were not taken.` Optional. |
| `evaluation` | The exported version's latest counting evaluation when it passed, or `null` (see [Evaluations in a file](../guides/evaluating.md#evaluations-in-a-file)). Optional. |
| `hash` | Written by an export. If an import carries one that is not the content's, the import fails. |

An export writes a node's empty `config` and an empty `version.knowledge` as `{}`. An empty object or list nested inside a config is stored as an empty PHP array, which cannot tell the two apart, and is written as `[]`. It writes the empty maps of `flow.settings` (`budget`, `breaker`, `refused`, an entry of `limits` or of `schedules`, an entry's `input`) as `{}` too, and a number written `1.0` as `1`, so a flow made from the file stores `1`. It writes the empty `judge.options`, the turns that give nothing and the empty outputs of an example's `earlier` list of the cases as `{}` as well.

**What an import notes.** A setting that reads what the graph does not give is no reason to refuse a file. The file is imported as it is, and each such reading is a note. `plexus:import` prints the notes after the version's line, and the dashboard's import lists them. A note names the node that reads, then says what is gone, in the sentences of [What a node gives](node-types.md#what-a-node-gives):

- `Note: reply reads nodes.answer.text, and the graph has no node answer.`
- `Note: reply reads nodes.sort.txt, and sort gives no txt.`
- `Note: reply reads input.fields.colour, and the record order has no field colour.`
- `Note: look lookup takes no argument named limit.`

A run reads a path whose node is missing, or a key its node does not give, as null: a template renders it as an empty text, and a condition compares null. A tool's argument that the tool does not name is still rendered and handed to the tool with the others. The dashboard refuses to save a draft made from the version until each is mended.

**A flow that calls another.** The node [`subflow`](node-types.md#subflow) is written in the file like any other, with the slug of the called flow and the entries of `input` in their four forms. The file does not carry the called flow or name the version that was called. So import the called flow first and activate a version of it. Until then the import is refused, with `note: no flow here is named customer-note` or `note: the flow customer-note has no active version to call`. The imported version calls the version that is active there at the import. Where that is another version than the exporting application called, the file's evaluation does not count and the version is evaluated anew (see [Evaluations in a file](../guides/evaluating.md#evaluations-in-a-file)).

**A step that fails.** `try_again` and `on_failure` stand in a node's `config` beside the type's own keys, and an edge leaves the port `error` like any other. Leave a key out for its default. [When a step fails](node-types.md#when-a-step-fails) says which types take them. The sample below is a part of `version.graph`: the trigger and the connection that leads to `summarize` are left out.

```json
{
    "nodes": [
        {"id": "summarize", "type": "agent", "config": {"instructions": "Summarize the text in three sentences.", "prompt": "{{ input.text }}", "try_again": 2, "on_failure": "error"}},
        {"id": "give_up", "type": "fail", "config": {"message": "No summary: {{ nodes.summarize.error }}"}}
    ],
    "edges": [
        {"from": "summarize", "port": "error", "to": "give_up"}
    ]
}
```

**A step that shapes values.** A [`transform`](node-types.md#transform) node's `config` holds `values`, a list, so the order of its rows is kept. The node below gives the titles of the first ten stories and a fixed language:

```json
{"id": "digest", "type": "transform", "config": {"values": [
    {"name": "titles", "from": {"path": "nodes.pick_news.structured.stories"}, "then": [{"take": "title"}, {"first": 10}]},
    {"name": "language", "from": {"value": "en"}}
]}}
```

**A step that repeats steps.** The steps of a [`foreach`](node-types.md#foreach) node are written beside it like any others: the edges make the loop. One leaves by `each` to the first step, one comes back from the last, and `done` leads on. These are the nodes and the edges of a loop over a list of up to ten stories, which sums up each and passes over one that fails:

```json
{
    "nodes": [
        {"id": "each_story", "type": "foreach", "config": {
            "list": "nodes.pick_news.structured.stories",
            "at_most": 10,
            "gives": "nodes.summarize.text",
            "item_fails": "skip"
        }},
        {"id": "summarize", "type": "agent", "config": {
            "instructions": "Sum up the story in one sentence.",
            "prompt": "{{ nodes.each_story.item.title }}"
        }}
    ],
    "edges": [
        {"from": "pick_news", "port": "out", "to": "each_story"},
        {"from": "each_story", "port": "each", "to": "summarize"},
        {"from": "summarize", "port": "out", "to": "each_story"},
        {"from": "each_story", "port": "done", "to": "digest"}
    ]
}
```

**The trigger's mode.** `settings.trigger` says whether the flow's trigger on a record, an event, the end of a flow's run or a mail starts runs. `listens` is the mark of the trigger the mode was given to: 64 lower-case hexadecimal characters, a hash of the trigger node's config and of the source's version as the flow's version holds it. `mode` is `on` (a firing asks for a run), `off` (a firing does nothing) or `trial` (a firing is recorded with the input it would have given). A mode counts only for the trigger whose mark it holds, and any other trigger is on trial. So where an import makes the flow, `on` holds only where the active version's trigger has the same mark, which needs the same version of the source there. A record's version is made of the class and the fields given to `Plexus::record()`, and of the version when one is given with them. An event's version is only the one given to `Plexus::event()`: another class or another closure leaves the mark as it was, so give another version when you change either. A mailbox has no version. While the source is not registered, or its version is not the one the flow's version holds, a trigger that is on goes back to trial, and one that is off stays off. A fault is refused with its sentence: `settings.trigger must be an object`, `settings.trigger.<key> is not a known key`, `settings.trigger.listens must be 64 hexadecimal characters` or `settings.trigger.mode must be on, off or trial`.

Plexus makes the mark, and nobody writes it by hand. It is stored when a mode is set, on the flow's page in the dashboard or with `php artisan plexus:settings <flow> --trigger=<mode>`, and an export carries it with the settings. In a flow file that you write yourself, leave `trigger` out and set the mode once the version is active (see [Triggers](../guides/triggers.md#a-new-trigger-only-watches)).

**The chain budget.** `settings.chain_budget` is what a run of the flow and every run it starts, directly or through other runs, may spend together, the first run included, in US dollars. It is a number above 0, and a flow with none leaves the key out; `null` or anything else is refused with `settings.chain_budget must be a number above 0` (see [A chain's budget](../guides/fences.md#a-chains-budget)).

A version one of whose agents lists `"skills": ["draft-message"]` carries the copy in `version`, beside `graph` and `knowledge`:

```json
"skills": {
    "draft-message": {
        "description": "Drafts a short message to the reader and sends it when they ask for one.",
        "instructions": "When the reader asks for a message to be written for them, draft it in three sentences at most.",
        "tools": ["send_message"]
    }
}
```

A knowledge base is `{"driver": "in_context", "documents": [{"name": "...", "text": "..."}]}`. The driver `in_context` is the only one: every document is placed in the instructions of each agent that names the base. Instead of `documents`, a base may name a `source`, registered in PHP (see [Extending](extending.md)). A source is read once, at import, and the documents it returned are stored in the version, so the version holds the words it will run with, and an export carries them. A base that carries `documents` and names a `source` too (as an export writes it) is imported with the documents it carries, and the import never asks the source; the dashboard asks it later only to say whether the version is behind it (see [A version's documents and their source](../guides/dashboard.md)). A base a version took from the library carries `"library": true` beside its `driver` and `documents` (see [Knowledge in the library](../guides/knowledge.md)), and an export writes it so. An import takes the documents such a base carries as given and does not read the library; one that carries the key and no `documents` is read from this application's library once, and refused when the library has none (`knowledge "faq": the library has no documents under that name`). Two more refusals: `knowledge "faq": library must be true` for any other value of the key, and `knowledge "faq" names a source and the library: a base is one or the other`. A file whose bases do not hold the key is read as it always was.

There are two hashes, and they differ in one thing. The file's `hash` covers what the file carries: the graph without positions, the knowledge, and the `cases`, the `evaluation` and `version.skills` when there are any (a file written before they existed has the hash it had, and still imports and verifies; one whose version holds no skill is written and hashed as it was before skills existed). It does not cover the installation, so a file exported on one host imports on another. A version's own hash covers the same graph and knowledge, its skills when it holds any, and also the versions of the host components its graph uses and the tools its skills bring (see [A component version](extending.md#extending)), so the same file imported where one of those differs is a new version. Neither covers the note or the positions. Import never makes a version active.

**Key order.** A hash sorts the keys of every object by their bytes (`SORT_STRING`), so it no longer depends on the order the keys arrived in. A hash moves only for content with two or more number-like keys at one level (`"10"` beside `"9"`, or `5` beside `"1e3"`: both keys of the pair must read as numbers, and a number beside a word that begins with a digit, such as `5` beside `"1f"`, moves nothing), which is rare. A file written before still imports: besides the hash of today an import accepts the one the older order gave (checked at the file's `hash` only). For such content, and only for it: re-importing an affected version makes a new draft, since its `version_hash` differs, and an evaluation carried in the file does not count for it; saving an affected graph again from the canvas, unchanged, makes a new draft too, for the same reason; seeding an unchanged case set again moves `cases_hash`; a new draft stores its number-keyed maps in byte order; a settings stamp read before the update may be refused once as stale (409), to be read again; and on MySQL, which gives an object's keys back length-first, an affected version stored before is read back in byte order, so its `classify` prompt lists its classes in another order than it did.

**What a version stores.** A version stores a node's empty `config`, an empty `knowledge`, an empty `host`, an empty `layout` and the empty `groups` of its mark's gate as `{}`; an empty object deeper in a node's config (an agent's `options`, a schema's `properties`) is stored `[]`, as a file writes it. What the hash covers (the graph, the knowledge, the skills and the components) does not keep a number's type: a whole number written `1.0` is stored `1`, because the hash reads `1` and `1.0` as one and a version is found by its hash, so the same content in either form is the same version. A position (`100.0`) and the mark's copy of a gate (`rate` `1.0`) keep their fraction when the layout or the mark is written; a file's `100.0` over a stored `100` of a version the flow holds is no change and writes nothing, and on MySQL a save from the dashboard that changes only a number's type does not take (see [Requirements and install](installation.md#requirements-and-install)). A version stored before this is not rewritten: what its hash covers is never written again, and a layout or a mark only when it next changes. PHP reads them as it always did, and no hash moves.
