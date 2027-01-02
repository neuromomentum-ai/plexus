# Extending

How an application adds to Plexus in PHP: tools, guards, history builders, node types, components, the records, events and mailboxes a flow starts at, and the gates and closures a host sets. Read it when your application needs something of its own that a flow can name.

## Extending

Everything you add is registered by name, through the `Plexus` facade, in a service provider's `boot()`. A flow file refers to these names, and an import that names something not registered is refused.

The tool is a class of the `laravel/ai` SDK:

<!-- sample: tool-class -->
```php
<?php

namespace App\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class LookupTool implements Tool
{
    public function name(): string
    {
        return 'lookup';
    }

    public function description(): string
    {
        return 'Looks a word up.';
    }

    public function handle(Request $request): string
    {
        return 'found '.$request['q'];
    }

    public function schema(JsonSchema $schema): array
    {
        return ['q' => $schema->string()->required()];
    }
}
```

[Tools](../guides/tools.md) takes one tool from this class to a run. The tool's `schema()` names its arguments. A `tool` node that gives it an argument the schema does not name is refused by the dashboard's save and noted by an import. A tool that cannot be made there, or whose schema cannot be read or names no argument, has its arguments taken as they are. The schema also says the type of each argument, and a `tool` node turns its text into that type before it calls your tool, so `handle()` gets a number where the schema declares one, as it does from a model (see [`tool`](node-types.md#tool)).

**The limits over your tools.** The page Tools sets how often a run may call a tool, what a call counts as and whether an evaluation calls it (see [The Tools page](../guides/dashboard.md#the-tools-page)). For this Plexus hands the SDK a wrapper in the place of your tool, a `NeuroMomentum\Plexus\Tools\LimitedTool`. To the model it is your tool: it has its name, description and schema, and it asks for an approval where yours does. The SDK's events `InvokingTool`, `ToolInvoked` and `ToolFailed` carry the wrapper as their `tool`, and its `inner()` answers your tool. A listener that looks at the class of `$event->tool` has to ask `inner()` first.

If you bind a `Caller` of your own, it makes the tools it gives its model itself, so the limits hold for them only if it takes each through `LimitedTool::around($name, $tool, forAgent: true)`, with the name the tool is registered under. Otherwise an agent's calls are neither counted nor written down, and an evaluation calls every tool.

A node type is a class that extends `Node`. Extend it rather than implementing the `NodeType` interface directly: the interface may gain methods, and `Node` gives each a default. A node type names its type, its ports for a config, and runs:

<!-- sample: node-class -->
```php
<?php

namespace App\Plexus;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;

class ShoutNode extends Node
{
    public function type(): string
    {
        return 'shout';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $text = Template::render($config['text'] ?? '{{ last.text }}', $context);

        return new Outcome('out', ['text' => mb_strtoupper($text)]);
    }
}
```

A node type may also override `problems(array $config)` to name what is wrong with a config (the import then refuses the file), `uses(array $config)` to list the components a config names, as `tool:<name>`, `guard:<name>` or `history:<name>` (see "A component version"; like `ports()` and `problems()` it must not throw on a malformed config), `trigger()`, `callsModel()` (true keeps a version from activation until it has passed an evaluation) and `bounds()` (the list of the node's ports by which a cycle through it always ends; a judge returns `['fail']`). Make sure such a port does run out: the steps of a [`foreach`](node-types.md#foreach) loop do not count in `max_steps`, so in a loop a cycle whose port never runs out is stopped only by the run's time limit, if it has one. Return a `Usage` in the `Outcome` to have the step's tokens and cost recorded. Call `$context->given([...])` with what the node read from the run, before anything that can throw, to have it stored as the step's `input`.

A type that extends `Node` also overrides `reads(array $config): array` to answer the dot paths its `run()` reads from the run with that config (`nodes.ask.prompt`, `input.text`), as the built-in types do. The browser's check and an import's notes use them to name a reading of a node the graph does not hold, or of a key the node does not give (see `gives()` below), and the canvas shows them: the node's panel lists them under "Reads from the run", and the question before a node is deleted names the nodes that read it. A type that extends a built-in one inherits its readings; a type that does not say has none, and a rename or a delete that breaks what it reads is then not named. It must not throw: a type that throws there is skipped.

A type that extends `Node` may also override `gives(array $config): ?array` to say what its node puts out with that config. It returns a list of rows. Each row has a `path` under `nodes.<id>` and a `type`, one of `string`, `number`, `integer`, `boolean`, `group` and `any`. A row may also have `list`, which is `true`, `false` or left out: `true` says the value is a list of that type, and `false` says the same as leaving it out. A row of a list of groups may also have `fields`, the rows of one item, written as the rows of `gives()` are, with paths from the item down; a `transform` node's "Take one field of each item" offers them, and a loop over the list gives each as a path of its `item`. On any other row, or where it is no list of such rows, `fields` is left out. Name every key the node can put out, by any port and from `resume()` as well. The dashboard's save refuses a draft whose setting reads a key that `gives()` does not name, so a key left out there refuses a draft that would run. Return `[]` for a node that puts out nothing. The default answers null, which says nothing: a reading of such a node is never refused. A type that throws in `gives()`, or answers anything but a list of such rows, is read the same way. See [What a node gives](node-types.md#what-a-node-gives) for the built-in types.

<!-- sample: node-gives -->
```php
<?php

namespace App\Plexus;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;

class TallyNode extends Node
{
    public function type(): string
    {
        return 'tally';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function reads(array $config): array
    {
        return self::placeholders($config['text'] ?? null, '{{ input.text }}');
    }

    public function gives(array $config): ?array
    {
        return [
            ['path' => 'words', 'type' => 'integer'],
            ['path' => 'longest', 'type' => 'string'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $text = Template::render($config['text'] ?? '{{ input.text }}', $context);
        $words = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        usort($words, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        return new Outcome('out', ['words' => count($words), 'longest' => $words[0] ?? '']);
    }
}
```

A later node reads `{{ nodes.tally.words }}`. A setting that reads `{{ nodes.tally.lines }}` is refused by the save with `reads nodes.tally.lines, and tally gives no lines`.

**The keys of a failed step.** `try_again` and `on_failure` in a node's `config` belong to Plexus (see [When a step fails](node-types.md#when-a-step-fails)). Your type's `ports()`, `problems()`, `run()`, `resume()`, `reads()`, `gives()` and `uses()` are given the config without them, and so are a guard and its validator. A `form()` with a field of one of these names is refused as the type is registered, with `The fields of the node type <type>: try_again is a key of the step itself.`, and so is a guard whose fields or `requires` name one. A node type's `form()` therefore runs as the type is registered. Where a service provider registers it, that is on every request and every command of the application, and a `form()` that asks the database or the network does so there. A type that extends `Node` says with `canFail(): bool` whether its failed step can be left by `error`, which by default every type but a trigger can, and with `canTryAgain(): bool` whether it can be tried again, which by default holds for a type that can fail and calls a model. Where `canTryAgain()` answers true on a type that calls no model, whatever it threw is tried again. A class that extends `Node` and already has a method of either name for something else renames it. A type that implements `NodeType` without `Node` gets those two defaults. A type with a port `error` of its own cannot also be left by its failure.

A node type can make the run wait, as the built-in `approval` and `delay` do (see [Waiting for a person or a time](../guides/waiting.md)). It extends `Node` and implements `NeuroMomentum\Plexus\Nodes\Waits` too. Its `run()` returns `new Outcome(wait: WaitFor::person($shown, $until))` to wait for a person's answer until a limit, or `new Outcome(wait: WaitFor::time($until))` to wait for a time. `$until` may be in any time zone: the wait is due at that moment. When the wait is over, `resume()` is called instead of `run()`, with the config, the context as it was when the run stopped, and an `Answer`: its `answer` (`yes`, `no`, `none` when nobody answered in time, or `passed` for a time), `note`, `by`, `at`, `round` and `due`. It returns the `Outcome` the run goes on with. That outcome cannot wait again: to ask a second time, lead the graph back to the node. `resume()` can be called again with the same answer, when a run whose step failed in it goes on (see [A failed run goes on](../guides/background-runs.md#a-failed-run-goes-on)). A stopped run goes back to wait without `run()` being called again. A `question` in the node's config is what the mail and the dashboard's API show as the question. What `resume()` spends is added to the node's step and counts to the day that step started. A flow with a chat trigger may not hold a type that implements `Waits`, and a type that returns a wait without implementing it fails the run at that node. In an evaluation a person's answer comes from the case's `approvals`, and a time passes at once.

A node type that extends `Node` may describe its settings with `form()`, so that the dashboard shows them as a form to one who may edit. It returns a list of fields. A field is an array with a `key` (the setting's name in the config), a `label` and a `kind`, which is one of `text`, `long_text`, `number`, `choice`, `names`, `toggle`, `json`, `schema`, `fields`, `arguments`, `values`, `cases`, `conditions`, `list`, `duration`, `pattern`, `node`, `port`, `group`, `rows`, `classes`, `returns`, `given`, `shaped` and `value` (`schema` is a JSON Schema of an object, built as rows three levels deep, and shown as it is stored where the rows cannot draw it; `fields` is a list of named fields with their types, as a trigger's `input` holds it, edited as rows, see [`trigger.manual`](node-types.md#triggermanual); for both see [Editing a node's settings](../guides/building-a-flow.md)). `arguments`, `values`, `cases` and `conditions` hold what a built-in setting of the same shape holds: `arguments` a `tool` node's `arguments`, `values` an `output`'s `data`, `cases` a `condition`'s `cases` and `conditions` the `when` of a record, event, flow or mail trigger. The dashboard edits a field of these four kinds as rows, and shows a stored value that rows cannot draw as it is stored, with "Start with rows" (see [Editing a node's settings](../guides/building-a-flow.md)). The seven kinds from `list` to `rows`, and `returns`, are in the table below. `classes` draws the classes of a `classify` node as rows, and it is the package's own, not for a form of your application. So is `given`, the kind of a `subflow` node's `input`: what the node gives the flow it calls, field by field. Where that flow names no field, or its fields cannot be shown, the dashboard says so in place of the help. `shaped`, the kind of a `transform` node's `values`, is the package's own too. A field of the kind `json` stays a JSON field. A field may also have a `help` (one sentence, shown under the field), `options` and `also`. `options` belongs to a `choice` and a `names` field: it is the name of a list the application holds (`models`, `providers`, `tools`, `guards`, `histories`, `knowledge`, `skills`, `records`, `events`, `mailboxes` or `flows`, and `classes`, the package's own list of the node's own classes, which the built-in `classify` offers for its `route`), or a fixed list, given as strings or as a map of each value to its label. `also` goes beside such a name and lists, in the same two ways, values that are offered as well as the names it holds. A `long_text` field may carry `'template' => true`, which says its text is a template that takes values of the run, and beside it a `default`, the template the node reads when the setting is left empty: the built-in `agent` gives its `prompt` `'default' => '{{ input.text }}'`. The dashboard draws such a field as a text with values, in which a value of the run is chosen from a list and stands as one piece. A field of the kind `value` holds one value of the run, chosen from the same list. What is stored is the bare path without braces, such as `nodes.pick.stories`, so a type of your application names it in its `reads()`. Two keys belong to this kind alone. With `'only' => 'list'` the field takes only a list. With `'from' => 'loop'`, as in the built-in `foreach`, the list offers what the loop gives each item and what the loop's steps give. A `choice` with a fixed list may carry a `default` too, one of its values. The field then shows that value's words while the setting is absent, offers no "Not set", and stores nothing when that value is chosen. The `default` of an option that a guard or a check requires is not used so, since such an option must be stored. On a type of your application, a key that no field describes stays editable under "Other settings", and a type that has no `form()` is edited as one JSON field, "Settings". On the package's own types such a key is listed under "Also stored in this node", where it can only be removed (see [Editing a node's settings](../guides/building-a-flow.md)). A form changes how a config is filled in and nothing of how it is checked: `problems()` still decides.

A type that extends `Node` may also say what it does and put the fields of its form in groups. `says()` returns a sentence for the dashboard to show above the form, or null. `sections()` returns a list of groups, each an array with `name` (the short name a field gives as its `section`), `title`, `says` (a sentence about the group) and `when_empty` (the words a closed group shows when none of its fields is set), and `when_empty` may be left out. A field may carry `section`, the `name` of its group, and `when_empty`, what holds while the field is left empty, written as the field would store it, such as `'thread'`, `1` or `'3 days'`. All four (`says()`, `sections()`, `section` and `when_empty`) are optional, and a type with none of them has its fields open, with no sentence over them. The groups "When this step fails", where the step can fail, and "Name and connections" are the dashboard's own and stand last on every type. A closed group of your type says the values of its fields that are set; a toggle that is on, and a value such as rows, is said by the field's label up to its first comma, and a toggle that is off is left out. A field's `when_empty` goes into the answer of `GET api/registry`, and that line does not use it. A class that extends `Node` and already has a method `says()` or `sections()` with another signature renames it. A field with no `section` stands open before the groups, and a field whose `section` names no group is drawn as one with none. A sentence of your type's `problems()` that begins with a field's key and then a space or a full stop, such as `tone must be a text`, is shown at that field too, and opens the field's group. A type that implements `NodeType` without `Node` has no form, as before.

| Kind | What the dashboard draws | What is stored |
| --- | --- | --- |
| `list` | A row for each text, or with `'of' => 'pattern'` a row for each regular expression. `add` gives the words of the button that adds a row. | A list of strings. |
| `duration` | A number and its unit. `units` narrows the units to some of `minute`, `hour` and `day`, and `'required' => true` makes an empty number a fault. | A text such as `2 hours`, or `1 hour` for one. |
| `pattern` | A box for a regular expression with its delimiters. The live check and the save say `{label} does not compile` for one that does not. | The text. |
| `node` | A choice among the nodes of the graph. `types` narrows it to some node types, and `none` gives the words of choosing no node. | The node's id. |
| `port` | A choice among the ports of the node another field chose. `of` names that field, which is of the kind `node`. | The port's name. |
| `group` | The fields that `fields` names, drawn together and indented under the group's label. | An object. |
| `rows` | A row for each item, each with the fields that `fields` names. `add` gives the words of the button. | A list of objects. |
| `returns` | A box to tick for each path of what a flow returns. `of` names the field that chooses the flow. | A list of paths, such as `order.id`. |

A `group` and `rows` hold fields of the kinds `text`, `long_text`, `number`, `toggle`, `choice`, `list`, `duration`, `pattern`, `node` and `port`. A field of another kind inside them, a group or rows among them, gets no control, and a value stored under it is shown as it is stored. When a node is given a new id on the canvas, or is duplicated or pasted, each setting of the kind `node` that names it is changed with it, inside a group and in each row too.

<!-- sample: node-form -->
```php
<?php

namespace App\Plexus;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;

class StampNode extends Node
{
    public function type(): string
    {
        return 'stamp';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function says(): ?string
    {
        return 'Stamps a text with a mark of your own.';
    }

    public function sections(): array
    {
        return [['name' => 'mark', 'title' => 'The mark', 'says' => 'What is stamped and how often.']];
    }

    public function form(): array
    {
        return [
            ['key' => 'mark', 'label' => 'Mark', 'kind' => 'text', 'section' => 'mark', 'help' => 'The word put in front of the text.'],
            ['key' => 'style', 'label' => 'Style', 'kind' => 'choice', 'section' => 'mark', 'help' => 'How the mark is written.', 'options' => ['plain' => 'As it is', 'loud' => 'In capitals']],
            ['key' => 'times', 'label' => 'Times', 'kind' => 'number', 'section' => 'mark', 'when_empty' => 1, 'help' => 'How many times the mark is put.'],
            ['key' => 'after', 'label' => 'Words after', 'kind' => 'list', 'add' => 'Add a word', 'help' => 'Words put after the text.'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $mark = ($config['style'] ?? 'plain') === 'loud' ? mb_strtoupper($config['mark'] ?? '') : ($config['mark'] ?? '');
        $text = str_repeat($mark.' ', $config['times'] ?? 1).$context->get('last.text');

        return new Outcome('out', ['text' => trim($text.' '.implode(' ', $config['after'] ?? []))]);
    }
}
```

The registrations:

<!-- sample: provider -->
```php
<?php

namespace App\Providers;

use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Facades\Plexus;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Models\Thread;

class PlexusServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // A tool: a class name (made by the container) or a closure that returns a Tool.
        // The third argument, optional, is its component version (below).
        Plexus::tool('lookup', \App\Tools\LookupTool::class, '2026-11');

        // A guard: the text and the node's config in, the text to pass on out.
        // The third argument lists the options a guard node must give. The fifth, optional, is a validator:
        // it is given the node's whole config, `use` and `text` included, with the required options present, and answers a list of sentences, empty when they hold.
        // The sixth, optional, says the options as the fields the dashboard draws them by.
        Plexus::guard('max_length', function (string $text, array $config, RunContext $context): string {
            return mb_substr($text, 0, (int) $config['limit']);
        }, ['limit'], null, fn (array $config): array => is_int($config['limit']) ? [] : ['the limit must be a whole number'], [
            ['key' => 'limit', 'label' => 'Limit', 'kind' => 'number', 'help' => 'The most characters the text keeps.'],
        ]);

        // A source: the documents of a knowledge base, read once when a file is imported, and again on the
        // dashboard's reads, to say whether a version's documents are behind it: keep it quick, and let it change nothing.
        Plexus::source('handbook', function (): array {
            return collect(File::files(resource_path('handbook')))
                ->map(fn ($file) => ['name' => $file->getFilename(), 'text' => File::get($file->getPathname())])
                ->all();
        });

        // A history builder: the messages an agent node with "history": "last_four" sends.
        Plexus::history('last_four', function (Thread $thread, RunContext $context): array {
            return array_slice(History::thread($thread), -4);
        });

        // A node type.
        Plexus::node(new \App\Plexus\ShoutNode);

        // A global component version, below: something no graph names, which every version uses.
        Plexus::version('house_style', '2026-11');
    }
}
```

A history builder returns a list of `['role' => 'user' or 'assistant', 'text' => '...']`. `History::thread()` is the built-in `thread` builder.

A message of the role `assistant` may also hold `loaded`, a list of the names of the skills the node loaded on the turn that message answers: the agent is then sent those loads again before it (see [What a thread keeps](../guides/skills.md#running)). The built-in builder writes it; a builder of your own that returns only `role` and `text` keeps no skill. To keep them, ask `History::loaded($thread, $context)`: it answers, for the node now asking, the names each run of the thread loaded, by the run's id (`[12 => ['draft-message']]`), each name once in the order first loaded, with no entry for a run that loaded none, and nothing at all, without a query, when the answering version holds no skill. Put a run's names on the first assistant message you write for that run. The agent node keeps of them only the skills it is given, so a builder need not know a node's config; it keeps a name only on the first message that carries it, so a skill loaded on two turns is sent once; it drops the key from a message of any other role; and a name with no message to sit on is simply not kept. A builder that passes the built-in's messages on may call `History::thread($thread, $context)` instead and keep their `loaded` keys.

A guard's **validator** is optional. It is asked when a graph is imported, saved or drafted, and refuses the graph with its sentences led by the node's id; it is never asked when a stored version is read or run, so a version saved before the validator existed keeps running as it did. A guard registered without one is checked for its `requires` options alone, and a validator should not refuse a key it does not know: a host's guards add options of their own (the built-in validators look only at `pattern` and `fallback`). The built-in `not_empty` and `withhold` guards have one: their `fallback` must be a string and the `withhold` pattern must compile.

A guard's **fields** say its options the way `form()` says a node's settings. `Plexus::guard($name, $guard, $requires, $version, $validator, $fields)` and `Plexus::check($name, $check, $requires, $validator, $fields)` take them as the last argument, which may be left out. A field may be of the kinds `text`, `long_text`, `number`, `toggle`, `choice`, `list`, `duration`, `pattern`, `node`, `port`, `group` and `rows`. A `choice` has a list of its own, and no field is a template. An option that `requires` names must be given; a field for any other is an option the guard may be given. On the canvas a guard node's options stand under "Options of {guard}": the guard's fields first, then a row for each option that `requires` names and no field describes. Any other key the node holds is then listed under "Also stored in this node". A guard that says no fields has a row for each option the node holds, the required ones first, each asked as what is stored: a text, a number, a yes or no, or a list of texts. "Add an option" is drawn only for a guard that says no fields and has a validator, since the validator says whether it knows an option. The validator still decides which values hold. For a guard without one, the live check and the save say `{label} does not compile` of a pattern of its fields.

On a case, a check's fields are drawn as a guard's are on a node. The fields come first, and then a row for each option the case holds that no field describes, the required ones under "The options it must be given" and the rest under "Others it is given". A `node` field is a choice among the nodes of the flow's newest version, and a `port` field a choice among the ports of the node its `of` names. A key that no field and no row draws stays on the case and is listed under "Also stored in this check". A check that says no fields has a row for each option the case holds, and "Add an option" is drawn only where it has a validator, as for a guard.

A list of fields the dashboard cannot draw is refused where it is registered: `Plexus::guard()` and `Plexus::check()` throw an `InvalidArgumentException` with the first sentence of what is wrong. Such a sentence names a field of another kind, as `The fields of the guard max_length: limit is of the kind json, which a guard's or a check's field may not be.`, a field that is a template, a key named twice, a `choice` with no list of its own, a `port` whose `of` names no field of the kind `node`, a group or rows inside a group or rows, a field with no key, or an entry of the list that is not a field. A field may not take a key its owner holds for itself either: `use` and `text` on a guard, `use` on a check. That is refused with `The fields of the guard max_length: text is a key of the guard node itself.` or `The fields of the check mentions_price: use is a key of the check itself.`, and it is asked of the fields at the top of the list, not of those inside a group or rows.

A **component version** is a string of your own choosing that enters the hash of every version that uses the component. A tool, a guard, a history builder or a node type behaves as the code you wrote at the time; the flow file only names it. A component is named `<kind>:<name>`, of the kinds `node`, `tool`, `guard` and `history`, and its version is given where it is registered, as the last argument (a guard's before its optional validator and fields): `Plexus::node($type, $version)`, `Plexus::tool($name, $tool, $version)`, `Plexus::guard($name, $guard, $requires, $version, $validator, $fields)` and `Plexus::history($name, $builder, $version)`. `Plexus::version('tool:lookup', '2026-11')` says the same thing. A version uses the node types of its graph and what their configs name: an `agent` node its `tools` and its `history` builder (the built-in `thread` unless it says `none`), and the version the tools of the skills it holds (see [Skills](../guides/skills.md)), a `classify` node its `history`, a `tool` node its `tool`, a `guard` node the guard it `use`s, a `trigger.record` node its `record` and a `trigger.event` node its `event` (see [A record or an event that starts a flow](#a-record-or-an-event-that-starts-a-flow)). Only those enter its hash, so a component you add or change for one flow touches only the versions whose graphs name it. A component registered with no version enters no hash, nor does the built-in `thread` builder, and giving one a version later is a change for the versions that use it. Any other name given to `Plexus::version()` is a **global**, which every version uses: give one to what no graph names but everything depends on, such as a prompt library your tools share or the client of a service every tool calls. Knowledge sources and checks have no version: a version holds a copy of its documents, and a check is no part of a version.

When you change what a component does, change its version string, and an import of the same file then makes a new version with a new hash, which needs its own evaluation. A version made before the change is compared with the component versions registered now, the globals and those of the components its own graph uses, as its hash took them: it cannot be evaluated (`plexus:eval`, `Evaluator::play()` and `Evaluator::replay()` refuse it before anything is stored or called) nor activated, and both say "A component this version uses has changed since it was made: draft it again and evaluate it." The version that is active when you change a component stays active and runs: a change does not take it down. A version whose stored graph no longer validates here (a node type, tool or guard it names is no longer registered) cannot be compared at all: `Version::componentsChanged()`, and so `Evaluator::play()` and `Evaluator::replay()`, throw `InvalidGraph`, whose `problems()` names each one, and `plexus:eval` prints them, one to a line, and exits 1.

The package's own node types follow the same rule. A built-in type is given a version when what it sends a model changes. A type that waits is also given one when what it waits for or how it goes on changes. An upgrade that raises one makes every version that uses the type say the sentence above until it is drafted and evaluated again; the active version goes on running meanwhile. `node:agent` is at `2` (a schema's properties go out in the order of its `required` list), `node:classify` at `3` (`2`: its reason is asked for before its labels; `3`: the reason is asked for in the language of the message) and `node:judge` at `1` (the heading of the input in its prompt was reworded to "The input's text:"). The two that wait are `node:delay` at `1` and `node:approval` at `1`: a type that waits starts at `1`, since a change to what it waits for or how it goes on changes what a run does. `node:subflow` is at `1`: a change to how it builds what the called run is given, or to the port it leaves by, changes what a run does. The other built-in types have no version yet. One change was left out of this on purpose: when a thread began to keep a loaded skill (see [What a thread keeps](../guides/skills.md#running)), `node:agent` stayed at `2` and the `thread` history was given no version, since either would have asked every version that uses an agent to be evaluated again for a change that reaches only a version that holds skills, and only on a later turn of a thread. A version that holds skills and passed its evaluation before that upgrade keeps its mark, and answers such turns with the skill in front of it.

**`Plexus::unableToQueue()`.** A host that knows it cannot hand a run to its queue now, such as while no worker is running, says so with a closure beside `Plexus::unableToEvaluate()` (see [Evaluating from the browser](../guides/evaluating.md#evaluating-from-the-browser)). It is called with no argument, and a non-empty string it answers is the reason: "Run now" says it before every other reason, in the box and in the dialog, in place of its button, and a press is refused with it (503, `reason` `host`). A reason of only blanks (spaces, tabs, line breaks) is read as none, as an empty one is. A real reason is shown as the host wrote it. Anything else lets a press go on. It is asked by "Run now" (see [Running a flow now](../guides/dashboard.md)) and by "Go on" (see [A run that goes on](../guides/dashboard.md#a-run-that-goes-on)): at each read of a flow's page by one whom `runPlexus` allows (the canvas's read of it included), at each press of "Run version N" in the editor, before its window opens, at each read of the runs list or of a run's page that holds a run the reader could otherwise send on, and at each press. It is never asked by `Plexus::queue()`, `Plexus::goOn()`, `plexus:run --queue`, `plexus:schedule` or the webhooks' address, which ask the queue as they did. A closure that throws is reported at the read, where the page says `This host could not say whether a run can be queued now.`, and is not caught at a press: its exception is let out as any exception of a route is.

<!-- sample: unable-to-queue -->
```php
<?php

use Illuminate\Support\Facades\Cache;
use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::unableToQueue(fn () => Cache::get('queue-paused') ? 'The queue is paused for a deploy: run the flow once it is back.' : null);
```

### A thread's entries and its record

A thread holds its runs and its messages. It can also hold **entries**, turns that are no run: the refused turns of a run asked on it (see [A refused run](../guides/fences.md#a-refused-run)), and entries of your own. A host adds one with `Plexus::entry($thread, $kind, $asked, $answered, $data)`, to a thread that is stored (one `Plexus::thread()` made, or found). Each is written at once to `plexus_thread_entries`, after the thread's newest run (before its first, when it has none), and the call returns the `ThreadEntry`. The kind is 1 to 32 characters of `a-z`, `0-9`, `_` and `-`; `refused` and `run` are the package's own and are refused. `$asked` and `$answered` are texts, each optional, and `$data` is an object with keys, empty or not. A fault throws `\InvalidArgumentException` with a sentence, and nothing is stored.

`History::record($thread)` reads the whole record of a thread in the order it happened: its runs by id, and each entry right after the run that was its thread's newest when it was written (`after_run_id`); no clock is read. A turn is `{kind: 'run', run_id, status, asked, answered, at}` for a run, and `{kind, asked, answered, data, at}` for an entry (`data` is an empty array for none), `asked` and `answered` being the texts of the run's input and output, null when there is none. This sample adds an entry and makes a history builder that sends it as a message:

<!-- sample: thread-entries -->
```php
<?php

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Facades\Plexus;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Models\Thread;

// The application tells the user their order is ready: a turn of the conversation that is no run.
$thread = Plexus::thread('assistant', 'user-42');
Plexus::entry($thread, 'ready', answered: 'Your order is ready.', data: ['order' => 'A-1042']);

// A history builder that makes messages of the whole record, the application's entries too.
Plexus::history('with_entries', function (Thread $thread, RunContext $context): array {
    $messages = [];
    foreach (History::record($thread) as $turn) {
        if ($turn['kind'] === 'refused') {
            continue;
        }
        if ($turn['asked'] !== null) {
            $messages[] = ['role' => 'user', 'text' => $turn['asked']];
        }
        if ($turn['answered'] !== null) {
            $messages[] = ['role' => 'assistant', 'text' => $turn['answered']];
        }
    }

    return $messages;
});
```

An entry is never sent to a model by the package. The default `thread` history is unchanged: it is the thread's messages, as before, so a flow that names no builder sends what it always sent. A host's builder may read the record and make messages of it, as above, and then an agent that names it sees what the builder chose. The text of an entry is yours to keep free of what must not be shown: the dashboard shows it, to everyone who may view, on the conversation's page (see [Its conversations](../guides/dashboard.md)), and a builder like the one above sends it to a model. `plexus:prune` deletes an entry after `retention_days` (see [Housekeeping](housekeeping.md)). `$thread->entries()` lists them by id.

### A record or an event that starts a flow

`Plexus::record($name, $class, $fields, $version)` names an Eloquent model that a flow may start at, and the fields of it that may go into a run. Each field may name its type. `Plexus::event($name, $class, $fields, $version, $subject, $holds)` names a Laravel event, with a closure that returns the fields. Its `holds` names those fields for the dashboard, each with a type or none. `Plexus::mailbox($name)` names a mailbox whose mails may start a flow. Call all three in a service provider's `boot()`. `Plexus::received($mailbox, $from, $to, $subject, $text, $key)` hands over one mail your application has received, and returns the runs it asked for or found, at most one for each flow. `Plexus::withoutTriggers($work)` runs a closure and returns what it returns, and no record, no event, no end of a run and no mail starts a flow inside it. [Triggers](../guides/triggers.md) describes them all, and how a new trigger watches before it starts anything.

A flow's version holds the version of the record or event it listens to, as it holds a tool's. A record's is made of its class, the names of its fields and the `version` you give. The types of its fields are left out, so adding them moves no hash. Change any of the three, and the flow has to be drafted again before its trigger can start runs. An event's is the `version` you give and nothing else. Plexus does not see a change of its class or of its closure, so a trigger that is on goes on with fields that no evaluation saw. Give the event another `version` whenever you change either. A mailbox has no version, so a flow's version holds none for it.

**An event's subject.** A trigger may make one run of events that belong together and come within a few seconds (see `coalesce_seconds` of [`trigger.event`](node-types.md#triggerevent)). Events of a record belong together when they have the same record's key. For an event of your own, your code says it, with a closure given as `subject:`. The closure gets the event, and events with the same answer belong together:

<!-- sample: an-events-subject -->
```php
<?php

use App\Events\OrderPaid;
use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::event('order-paid', OrderPaid::class, fn (OrderPaid $event) => [
    'order' => $event->order->id,
    'total' => $event->total,
], version: '1', subject: fn (OrderPaid $event) => $event->order->id);
```

The closure is called once for each event, when it is raised. It may answer a string of 1 to 191 characters, a whole number or null. A whole number is kept as a string, so `7` and `'7'` are one subject. An event whose subject is null belongs with no other and makes a run of its own. Any other answer is reported to your application's exception handler as `The event order-paid must answer its subject as a string of 1 to 191 characters, a whole number or null.` An exception that the closure throws is reported too. In both cases the event starts no run and is not recorded, and it goes on to its other listeners.

Only a trigger with `coalesce_seconds` uses the subject. An event registered without `subject:` makes a run each time, also where the trigger has that setting. A trigger that watches stores the subject with each event it records, and everyone who may view the flow can read it (see [The dashboard](../guides/dashboard.md)). So do not give a secret as the subject. The subject does not go into a run's input. It is no part of the event's version either, so you can add one or change it, and a trigger that is on stays on.

### A tool that starts a flow

A tool of yours may start a flow with `Plexus::run()` or `Plexus::queue()`. The run it starts belongs to the chain of the run that called the tool: its row holds the starter, its depth and the first run of the chain (see [What a run records](run-records.md#what-a-run-records)). The same holds for a node type, a guard or a history builder of yours that starts one. It holds too when a tool saves a record, or raises an event, that a flow listens to, and for a run that a [`subflow`](node-types.md#subflow) node calls.

A run that no run started is at depth 0, and each run is one deeper than its starter. `plexus.chain.max_depth` is the deepest a run may be: 5 unless you set another number, from 1 to 20 (see [Configuration](configuration.md)). No bound counts runs: one run may start sixty others, and all sixty are at the same depth. A start that would go deeper is refused with the reason `chain`, and its `output['text']` is, where the bound is 5, "A chain of runs may be 5 deep here, and this run would be at depth 6. The bound is plexus.chain.max_depth."

A chain may also have a budget for what its runs spend together (see [A chain's budget](../guides/fences.md#a-chains-budget)). A start that would join a chain once it is spent is refused with the reason `chain_budget`, and a queued run is asked again when a worker takes it.

From both calls a refused run comes back unsaved and nothing is thrown, whether a fence, a bound of the chain or an evaluation refused it. So look at the `status` of the run you get before you use its `output`: when it is `refused`, the reason is in `failure`. While an evaluation plays the run that calls the tool, both calls are refused, and so they are while a check of a case (`Plexus::check()`) is called (see [Playing an evaluation](../guides/evaluating.md#playing-an-evaluation)).

### Tools Plexus gives

`read_feed` is the only tool Plexus ships. It reads the news feeds (RSS 2.0 and Atom 1.0) a host names and gives a model their newest items as plain text, so an agent can write about what happened today without a host writing a tool for it. A host registers it as it registers a tool of its own, with a version:

<!-- sample: read-feed -->
```php
<?php

use NeuroMomentum\Plexus\Facades\Plexus;

Plexus::tool('read_feed', \NeuroMomentum\Plexus\Tools\ReadFeed::class, '1');
```

The feeds it may read are the host's own, named under `feeds` in `config/plexus.php`, each by a name and an `https://` address. A model is given the names and never the addresses, so it cannot make the tool read a page it was not given. The key is read as `config('plexus.feeds', [])`: a host whose own `config/plexus.php` was published before the key existed has none, and every name is then the problem "no feed of that name" (and, as every feed failed, the tool throws) until the host adds it.

<!-- sample: read-feed-config -->
```php
<?php

return ['feeds' => [
    'hn' => 'https://hnrss.org/frontpage',
    'laravel' => 'https://laravel-news.com/feed',
]];
```

The tool takes four arguments, all of them strings, though `limit` and `since_hours` may also be numbers; any other kind of value is read as missing:

| Argument | Meaning |
| --- | --- |
| `feeds` | The names of the feeds to read, separated by commas. A name given twice is read once. |
| `limit` | The most items to take from each feed, 1 to 50. 20 when it is missing or is not a number; a number outside the bounds is brought to the nearest one. |
| `since_hours` | Leaves out an item published more than this many hours ago, 1 to 8760 (a year). 36 when it is missing, blank or not a number; a number outside the bounds is brought to the nearest one. An item with no date is kept. |
| `items` | A JSON list of items to use in place of any feed, each `{"feed", "title", "link", "published", "summary"}`. When it is given and not blank, no feed is fetched and `feeds` is not read. |

The answer is a JSON text with the items newest first, then `counts` and `problems`:

```json
{
  "items": [
    {
      "feed": "hn",
      "title": "A new release of the compiler",
      "link": "https://example.com/release",
      "published": "2026-12-05T08:30:00+00:00",
      "summary": "The release notes in plain text."
    }
  ],
  "counts": {"read": 41, "kept": 1},
  "problems": ["laravel: the answer was 503."]
}
```

An item holds the `feed` it came from, its `title`, its `link`, its `published` date and its `summary`. The title and the summary are plain text: only the first 100 000 bytes of each are read, the tags of known HTML elements are stripped, a script, a style or a comment with what it holds (one never closed, to the end), while any other `<…>` is kept as text (so `Vec<T>` stays as it is), entities are decoded, white space is folded to single spaces, and the title and the summary are each cut at 600 characters. `published` is ISO 8601 in UTC; a date with no timezone is read as UTC, and it is `null` when the date cannot be read, when it does not spell its year in four digits of their own (`1e2026` is no date), when its year is not 1970 to 9999, or when it is more than a day after now (a feed's wrong clock must not put its item first). An entry with no title, or with no link that is an absolute `http://` or `https://` address (a `javascript:` or a relative link is none), is not an item and is dropped; so is a given item. Of each feed the items newer than `since_hours` are taken, newest first, up to `limit`; the feeds are then merged, an item whose `link` an earlier one has is dropped, and the result is put newest first again, the items with no date last. `counts.read` is the number of items the feeds gave (those with a title and such a link) before `since_hours`, `limit` and duplicates, and `counts.kept` is the number in `items`.

A feed that fails does not fail the tool: it is a sentence in `problems`, and the other feeds are answered. The sentences, with the feed's name first:

- `hn: no feed of that name.`
- `hn: the address is not https.` (the address the host configured for it does not begin with `https://`; nothing is fetched)
- `hn: the answer was 503.` (the status the feed's server answered, when it was not a success)
- `hn: the answer is not an RSS or Atom feed.`
- `hn: the feed is larger than 2 MB.`
- `hn: the feed could not be reached.` (the connection failed or broke off, the feed took more than its 10 seconds in all, the feed sent the tool on to an address that is not `https://`, or reading it failed in any other way)

A problem is only ever one of these sentences: no feed's address and no library's message reaches the model.

The tool throws when it cannot answer at all: with "Name at least one feed." when no feed is named and no `items` are given, with "No feed could be read." and every problem when every named feed failed, and with an `InvalidArgumentException` that names `items` when `items` is not a JSON list of items.

Each feed is read within 10 seconds in all, from connecting to the last byte of its body, at most 2 MB of it counted after any compression is undone (a larger body is refused as it arrives, and no more is ever held), and only over `https://`. The package requires PHP's cURL extension, through which the HTTP client bounds the whole transfer, headers and body, by those 10 seconds. The tool caches nothing: every call reads the feeds again.

**Fixed news in a case.** A case that must not depend on the day's news gives the tool the items itself. A `tool` node passes on what the case's input holds, and the items are cleaned and counted as fetched ones are, each under the `feed` it names (`items` when it names none):

```json
{"id": "news", "type": "tool", "config": {"tool": "read_feed", "arguments": {"items": "{{ input.items }}"}}}
```

An `items` list in a case's input then reaches the tool as JSON text, and the flow plays the same news every time, with no network. The example flow `examples/news.json` is built this way: each of its cases carries three items, and a run that carries none reads the feed named `laravel`. Its trigger names what a run is given: a `text`, and `items`, a list of groups whose fields are `feed`, `title` (required), `link` (required), `published` and `summary`, each a text. So an item without a title or a link is refused before the run starts, and the dashboard draws a case's items as a form, an item to a box.
