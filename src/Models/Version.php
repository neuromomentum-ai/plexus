<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Exceptions\CannotActivate;
use NeuroMomentum\Plexus\Exceptions\CannotBeDrafted;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Exceptions\ImmutableVersion;
use NeuroMomentum\Plexus\Exceptions\SourceUnreadable;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Graph\NodeProblems;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Sources;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\VersionCopies;
use NeuroMomentum\Plexus\Versions\VersionState;

class Version extends Model
{
    use KeepsJson, UsesPlexusConnection;

    /** What a stored version may never change: an evaluation is tied to exactly this content. The layout is not behaviour and may change. */
    private const FROZEN = ['graph', 'knowledge', 'skills', 'host', 'hash', 'number', 'flow_id'];

    /**
     * Where a version's JSON holds a map, by column; a path is relative to the column. A node's `config` in the graph; the
     * layout, the knowledge, the skills and the host themselves (each is keyed by a name, a node id or a component); and
     * the mark's `gate.groups`, keyed by a group's name. Nothing deeper: an empty object inside a node's config stays [],
     * as the export and the dashboard's API write it, since its shape belongs to the node's type.
     */
    public const JSON_MAPS = [
        'graph' => ['nodes.*.config'],
        'layout' => ['$'],
        'knowledge' => ['$'],
        'skills' => ['$'],
        'host' => ['$'],
        'evaluation' => ['gate.groups'],
    ];

    /**
     * What the hash covers is stored as the hash reads it: a whole float is an integer there, since the hash does not see
     * a number's type and a condition does.
     */
    private const HASHED = ['graph', 'knowledge', 'skills', 'host'];

    /** What a version holds of a skill, under its name: nothing else may ride in a copy, since it enters the hash. */
    private const COPY = ['description', 'instructions', 'tools'];

    /** What draft() says of a version that would hold skills where the column that keeps them is not there. */
    public const SKILLS_UNMIGRATED = 'A version cannot hold skills here yet: run the migrations.';

    protected $table = 'plexus_versions';

    protected $guarded = [];

    protected static function booted(): void
    {
        static::updating(function (self $version) {
            $changed = array_values(array_intersect(self::FROZEN, array_keys($version->getDirty())));
            if ($changed !== []) {
                throw ImmutableVersion::changing($changed);
            }
        });

        // A version's copies are written with it, in draft()'s transaction, from the JSON as stored; a host that has not
        // run the migration writes none.
        static::created(fn (self $version) => VersionCopies::record($version));

        // The flow would point at nothing; activate another version first.
        static::deleting(function (self $version) {
            if (Flow::whereKey($version->flow_id)->where('active_version_id', $version->getKey())->exists()) {
                throw new \RuntimeException("Version {$version->number} is its flow's active version and cannot be deleted.");
            }
        });
    }

    /**
     * The knowledge each node names that is not held, by node id, worded without the id: what draft() refuses a
     * version for. Reads raw nodes and never throws: a node that is not an array with a string id and a config that
     * is an array, and a name that is not a string, are passed over (the graph's own check names them).
     *
     * @param  array  $nodes  each ['id' => ..., 'config' => ['knowledge' => list<string>]]
     * @param  array  $names  the names of the knowledge held
     * @return array<int|string, list<string>> a node id made only of digits is an integer key, as PHP's arrays make it, so a caller casts the key to a string
     */
    public static function unknownKnowledge(array $nodes, array $names): array
    {
        $held = array_map(fn ($name) => (string) $name, array_filter($names, fn ($name) => is_string($name) || is_int($name)));

        $unknown = [];
        foreach (self::knowledgeByNode($nodes) as $id => $asked) {
            foreach ($asked as $name) {
                if (is_string($name) && ! in_array($name, $held, true)) {
                    $unknown[$id][] = "knowledge \"{$name}\" is not in this version.";
                }
            }
        }

        return $unknown;
    }

    /**
     * Whether a stored base is a copy of the library's: its `library` is exactly true and it names no source. A base
     * that names a source (a non-empty string) is the source's, as it was before the library, whatever else it holds.
     */
    public static function fromLibrary(mixed $base): bool
    {
        if (! is_array($base) || ($base['library'] ?? null) !== true) {
            return false;
        }
        $source = $base['source'] ?? null;

        return ! (is_string($source) && $source !== '');
    }

    /**
     * The names of the knowledge bases the nodes list, each once, sorted: every node whose config has a `knowledge` list
     * names them, whatever its type, as {@see unknownKnowledge()} reads them (a host's node type whose form offers
     * knowledge gives a base to a model too). Reads raw nodes and never throws, with the same tolerance: a node with no
     * string id, a config that is not an array and a name that is not a string name nothing.
     *
     * @return list<string>
     */
    public static function knowledgeNamed(array $nodes): array
    {
        $names = [];
        foreach (self::knowledgeByNode($nodes) as $asked) {
            foreach ($asked as $name) {
                if (is_string($name)) {
                    $names[$name] = true;
                }
            }
        }

        // Keys of digits are integers in PHP; a name is always a string.
        $names = array_map('strval', array_keys($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * The knowledge each node names, node by node in the order given: its string id and its config's `knowledge` as
     * written, when that is an array. A node that is not an array, has no string id or has a config that is not an
     * array is passed over. Yielded, not keyed into an array, so that two nodes of one id are both read, in their
     * places, as the raw nodes a check is given may hold them.
     *
     * @return iterable<string, array>
     */
    private static function knowledgeByNode(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            $id = is_array($node) ? ($node['id'] ?? null) : null;
            $config = is_array($node) ? ($node['config'] ?? null) : null;
            $asked = is_array($config) ? ($config['knowledge'] ?? null) : null;
            if (is_string($id) && is_array($asked)) {
                yield $id => $asked;
            }
        }
    }

    /**
     * The knowledge a version saved from `$from` holds: what `$from` holds as stored, without each copy of the library
     * that no node names, and with a copy of each library base a node names that it does not hold. A base held is
     * never asked of the library, so a graph that names nothing new makes no query, and a base that names a source is
     * never taken or left out for the library's.
     *
     * @return array<int|string, mixed>
     */
    public static function knowledgeFor(array $nodes, KnowledgeLibrary $library, ?self $from = null): array
    {
        $named = self::knowledgeNamed($nodes);
        $knowledge = self::knowledgeKept($named, $from);

        $held = array_map('strval', array_keys($knowledge));
        foreach ($named as $name) {
            if (! in_array($name, $held, true) && ($copy = $library->copy($name)) !== null) {
                $knowledge[$name] = $copy;
            }
        }

        return $knowledge;
    }

    /**
     * The names {@see knowledgeFor()} would hold, learned without a text: those of `$from` kept, and, for a name no
     * version holds, the library's bases that hold at least one document, which is what a copy needs. A check on every
     * edit of the canvas asks this, not for a copy of each base a node names.
     *
     * @return list<string>
     */
    public static function knowledgeNamesFor(array $nodes, KnowledgeLibrary $library, ?self $from = null): array
    {
        $named = self::knowledgeNamed($nodes);
        $names = array_map('strval', array_keys(self::knowledgeKept($named, $from)));

        $missing = array_values(array_diff($named, $names));
        if ($missing !== []) {
            $filled = [];
            foreach ($library->bases() as $base) {
                if ($base->documents > 0) {
                    $filled[$base->name] = true;
                }
            }
            foreach ($missing as $name) {
                if (isset($filled[$name])) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * What `$from` holds as stored, without each copy of the library that is not in `$named`.
     *
     * @param  list<string>  $named
     * @return array<int|string, mixed>
     */
    private static function knowledgeKept(array $named, ?self $from): array
    {
        $knowledge = $from !== null && is_array($from->knowledge) ? $from->knowledge : [];

        foreach ($knowledge as $name => $base) {
            if (self::fromLibrary($base) && ! in_array((string) $name, $named, true)) {
                unset($knowledge[$name]);
            }
        }

        return $knowledge;
    }

    /**
     * The next version of the flow for this content, or the one it already has:
     * the same graph, knowledge and host components are one version, whatever the note
     * and wherever its nodes are drawn; the version found takes the positions the graph gave over those it has.
     * A new version takes, for each node the graph gave no position, the one it has in the flow's previous version.
     * A graph whose every position is at 0, 0 gave none, as {@see positions()} reads a stored row: every file written
     * before positions were optional carries one at the origin for each node.
     *
     * The skills are the copies the graph's agents name, by name, already resolved ({@see copiesFor()}): draft() never
     * reads the library. They enter the hash only when there is one, so a version that holds none hashes as it always
     * has; the tools they bring count among the host's components as a node's own tools do.
     *
     * @param  array<string, array>  $knowledge
     * @param  array<string, array{description: string, instructions: string, tools: list<string>}>  $skills
     *
     * @throws InvalidGraph when a node names knowledge or a skill not held, a skill is held that no agent names, a
     *                      copy is not sound, a held skill brings a tool that is not registered, or skills are held
     *                      where the column that keeps them is not there (the migration has not run)
     */
    public static function draft(Flow $flow, Graph $graph, array $knowledge = [], ?string $note = null, ?string $author = null, array $skills = []): self
    {
        $missing = NodeProblems::lines(self::unknownKnowledge($graph->nodes(), array_keys($knowledge)));
        array_push($missing, ...self::skillProblems($graph->nodes(), $skills));
        // Asked here and not of a graph that is read: a stored version holding such a schema keeps running its other branches.
        array_push($missing, ...self::outputProblems($graph->nodes()));
        // And here too: a stored version with a guard whose options do not hold keeps running as before.
        array_push($missing, ...self::guardProblems($graph->nodes()));
        // And here: a stored version with a class named as a key the run writes over the output keeps its run as before.
        array_push($missing, ...self::classNameProblems($graph->nodes()));
        if ($missing !== []) {
            throw new InvalidGraph($missing);
        }
        // Asked only of a version that would hold a skill, and before the hash is reckoned.
        if ($skills !== [] && ! self::holdsSkillsHere($flow)) {
            throw new InvalidGraph([self::SKILLS_UNMIGRATED]);
        }

        $host = self::components($graph, $skills);
        $hash = hash('sha256', Canonical::json([
            'graph' => $graph->toArray(),
            'knowledge' => $knowledge,
            'host' => $host,
        ] + ($skills === [] ? [] : ['skills' => $skills])));

        return DB::connection($flow->getConnectionName())->transaction(function () use ($flow, $graph, $knowledge, $skills, $note, $author, $host, $hash) {
            $given = self::placed($graph->layout());
            $existing = $flow->versions()->where('hash', $hash)->first();
            if ($existing) {
                // Loose on purpose: a position read back from JSON may be 1.0 where 1 was given.
                $layout = self::sortedById($given + $existing->positions());
                if ($given !== [] && $existing->layout != $layout) {
                    $existing->update(['layout' => $layout]);
                }

                return $existing;
            }

            $previous = $flow->versions()->orderByDesc('number')->first();
            $carried = array_intersect_key($previous?->positions() ?? [], array_column($graph->nodes(), null, 'id'));

            return $flow->versions()->create([
                'number' => ((int) $flow->versions()->max('number')) + 1,
                'graph' => $graph->toArray(),
                'layout' => self::sortedById($given + $carried),
                'knowledge' => Canonical::sorted($knowledge),
                'host' => $host,
                'hash' => $hash,
                'state' => VersionState::DRAFT,
                'note' => $note,
                'author' => $author,
                // Written only when held: the column defaults to null, and a host that has not run the migration that
                // adds it can still save a graph that names no skill.
            ] + ($skills === [] ? [] : ['skills' => Canonical::sorted($skills)]));
        });
    }

    /**
     * For each agent node whose `output` has a property the SDK cannot build, one sentence per property, led by the
     * node's id as the node's other problems are. It builds each as a run does ({@see FlowAgent::unbuildable()}), so
     * it refuses only what would fail a run of the node. Reads raw nodes and never throws: an output that is not an
     * object with properties is the node's own problem and says nothing here.
     *
     * @return list<string>
     */
    private static function outputProblems(array $nodes): array
    {
        $problems = [];
        foreach ($nodes as $node) {
            $output = is_array($node) && ($node['type'] ?? null) === 'agent' && is_array($node['config'] ?? null) ? ($node['config']['output'] ?? null) : null;
            if (! is_string($node['id'] ?? null) || ! is_array($output) || ! is_array($output['properties'] ?? null)) {
                continue;
            }
            foreach (FlowAgent::unbuildable($output) as $sentence) {
                $problems[] = "{$node['id']}: {$sentence}";
            }
        }

        return $problems;
    }

    /**
     * For each classify node with a class named `route` or `ended_at`, the keys a run writes over the last node's
     * output, which would take the class's label away. Led by the node's id. Reads raw nodes and never throws.
     *
     * @return list<string>
     */
    private static function classNameProblems(array $nodes): array
    {
        $held = [
            'route' => 'the way the run went',
            'ended_at' => 'the node that ended the run',
        ];
        $problems = [];
        foreach ($nodes as $node) {
            $classes = is_array($node) && ($node['type'] ?? null) === 'classify' && is_array($node['config'] ?? null) ? ($node['config']['classes'] ?? null) : null;
            if (! is_string($node['id'] ?? null) || ! is_array($classes)) {
                continue;
            }
            foreach ($held as $name => $holds) {
                if (array_key_exists($name, $classes)) {
                    $problems[] = "{$node['id']}: a class may not be named {$name}, which holds {$holds}";
                }
            }
        }

        return $problems;
    }

    /**
     * For each guard node whose guard registered a validator, what the validator says of the node's options, led by the
     * node's id. A guard registered without one (every host guard so far) is never asked, and a key its validator does
     * not know is its own business. Reads raw nodes; a validator that throws is that node's problem, named by its class.
     *
     * @return list<string>
     */
    private static function guardProblems(array $nodes): array
    {
        $registry = app(Registry::class);
        $problems = [];
        foreach ($nodes as $node) {
            $config = is_array($node) && ($node['type'] ?? null) === 'guard' && is_array($node['config'] ?? null) ? $node['config'] : null;
            $use = $config['use'] ?? null;
            if (! is_string($node['id'] ?? null) || ! is_string($use) || ! $registry->hasGuard($use)) {
                continue;
            }
            try {
                $said = $registry->guardProblems($use, $config);
            } catch (\Throwable $e) {
                $problems[] = "{$node['id']}: the guard {$use} could not check its options (".(new \ReflectionClass($e))->getShortName().')';

                continue;
            }
            foreach ($said as $sentence) {
                if (is_string($sentence)) {
                    $problems[] = "{$node['id']}: {$sentence}";
                }
            }
        }

        return $problems;
    }

    /** Whether the column that keeps a version's skills is there: a host that has not run their migration has none. */
    private static function holdsSkillsHere(Flow $flow): bool
    {
        return $flow->getConnection()->getSchemaBuilder()->hasColumn((new self)->getTable(), 'skills');
    }

    /**
     * The names of skills the agent nodes list, each once, sorted. Reads raw nodes and never throws: a `skills` that
     * is not a list of strings names no skill here (the node's own check names it).
     *
     * @return list<string>
     */
    public static function skillsNamed(array $nodes): array
    {
        $names = array_values(array_unique(array_merge([], ...array_values(self::skillsByNode($nodes)))));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * The copies of the skills the agent nodes name, and what keeps a version from holding them, by node id as
     * {@see unknownKnowledge()} keys them. For each name: the library's copy; without one, that of `$from` (the
     * version saved from); without either, `skill "x" is not in the library.` under each node that names it. Then,
     * for each copy held, what {@see heldSkillProblems()} answers under each node that names the skill. Nodes
     * that name no skill never read the library: no query is made and no directory is read.
     *
     * @return array{skills: array<string, array{description: string, instructions: string, tools: list<string>}>, problems: array<int|string, list<string>>}
     */
    public static function copiesFor(array $nodes, Library $library, ?self $from = null): array
    {
        $names = self::skillsNamed($nodes);
        if ($names === []) {
            return ['skills' => [], 'problems' => []];
        }

        $saved = $from !== null && is_array($from->skills) ? $from->skills : [];
        $skills = [];
        foreach ($names as $name) {
            $copy = $library->find($name)?->copy();
            if ($copy === null && array_key_exists($name, $saved) && self::copyProblems($name, $saved[$name]) === []) {
                $copy = $saved[$name];
            }
            if ($copy !== null) {
                $skills[$name] = $copy;
            }
        }

        $problems = [];
        foreach (self::skillsByNode($nodes) as $id => $named) {
            foreach ($named as $name) {
                if (! isset($skills[$name])) {
                    $problems[$id][] = "skill \"{$name}\" is not in the library.";
                }
            }
        }
        $problems = NodeProblems::merged($problems, self::heldSkillProblems($nodes, $skills));

        return ['skills' => $skills, 'problems' => $problems];
    }

    /**
     * What keeps the copies held from serving the nodes that name them, by node id, worded without the id: each tool
     * one brings that is not registered ({@see unregisteredTools()}), then, for an agent whose max_steps is 2, each
     * skill it names, and does not give at once, that brings a tool, since the tool would be called on the last turn
     * and never run. A max_steps
     * left out, of 1 or of the wrong kind is the node's own check's to name. Reads raw nodes and copies, and never
     * throws.
     *
     * @param  array<string, array>  $skills  the copies held, by name
     * @return array<int|string, list<string>>
     */
    public static function heldSkillProblems(array $nodes, array $skills, ?Registry $registry = null): array
    {
        $problems = self::unregisteredTools($nodes, $skills, $registry);

        $steps = [];
        $given = [];
        foreach ($nodes as $node) {
            if (is_array($node) && is_string($node['id'] ?? null) && is_array($node['config'] ?? null)) {
                $steps[$node['id']] = $node['config']['max_steps'] ?? 1;
                // A skill given at once is never loaded, so it takes no turn; read as the run reads it, so that a
                // `preload` of an odd shape gives none here as there.
                $given[$node['id']] = AgentNode::preloadNames($node['config']['preload'] ?? null);
            }
        }
        foreach (self::skillsByNode($nodes) as $id => $named) {
            if (! is_int($steps[$id] ?? null) || $steps[$id] < 2 || $steps[$id] >= 3) {
                continue;
            }
            foreach (array_diff($named, $given[$id] ?? []) as $name) {
                $tools = is_array($skills[$name] ?? null) ? ($skills[$name]['tools'] ?? null) : null;
                if (is_array($tools) && $tools !== []) {
                    $problems[$id][] = "skill \"{$name}\" brings tools, so the agent needs max_steps of at least 3: a turn to load it, a turn to call a tool and a turn to answer.";
                }
            }
        }

        return $problems;
    }

    /**
     * Each tool a held copy brings that the host does not register, under each node that names the skill, by node
     * id, worded without the id. Reads raw nodes and copies, and never throws.
     *
     * @param  array<string, array>  $skills  the copies held, by name
     * @return array<int|string, list<string>>
     */
    public static function unregisteredTools(array $nodes, array $skills, ?Registry $registry = null): array
    {
        $registry ??= app(Registry::class);
        $problems = [];
        foreach (self::skillsByNode($nodes) as $id => $named) {
            foreach ($named as $name) {
                $tools = is_array($skills[$name] ?? null) ? ($skills[$name]['tools'] ?? null) : null;
                foreach (is_array($tools) ? $tools : [] as $tool) {
                    if (is_string($tool) && ! $registry->hasTool($tool)) {
                        $problems[$id][] = "skill \"{$name}\" brings the tool \"{$tool}\", which is not registered.";
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * What keeps a copy from being held under this name, each sentence naming the skill: the name and the copy
     * against the library's rule ({@see Library::problemsOf()}), with tools required, and nothing in it but
     * description, instructions and tools. Its size is not measured: the 256 KiB limit is the library's.
     *
     * @return list<string>
     */
    public static function copyProblems(int|string $name, mixed $copy): array
    {
        $name = (string) $name;
        if (! is_array($copy) || ($copy !== [] && array_is_list($copy))) {
            return ["skill \"{$name}\": a copy must be an object of description, instructions and tools"];
        }

        $sentences = array_map(fn (string $problem) => "skill \"{$name}\": {$problem}", Library::problemsOf([
            'name' => $name,
            'description' => $copy['description'] ?? null,
            'instructions' => $copy['instructions'] ?? null,
            'tools' => $copy['tools'] ?? null,
        ], measured: false));
        $other = array_values(array_diff(array_map('strval', array_keys($copy)), self::COPY));
        if ($other !== []) {
            $sentences[] = "skill \"{$name}\": a copy holds only description, instructions and tools, not ".implode(', ', $other);
        }

        return $sentences;
    }

    /**
     * What draft() refuses of the skills given against the graph's nodes, each a whole sentence: a copy that is not
     * sound, a name an agent lists that is not held, one held that no agent names; and, when those agree, what
     * {@see heldSkillProblems()} answers.
     *
     * @return list<string>
     */
    private static function skillProblems(array $nodes, array $skills): array
    {
        $problems = [];
        foreach ($skills as $name => $copy) {
            array_push($problems, ...self::copyProblems($name, $copy));
        }
        foreach (self::skillsByNode($nodes) as $id => $names) {
            foreach ($names as $name) {
                if (! array_key_exists($name, $skills)) {
                    $problems[] = "{$id}: skill \"{$name}\" is not held by this version.";
                }
            }
        }
        $named = self::skillsNamed($nodes);
        foreach (array_keys($skills) as $name) {
            if (! in_array((string) $name, $named, true)) {
                $problems[] = "skill \"{$name}\" is held by this version and no agent names it.";
            }
        }
        if ($problems !== []) {
            return $problems;
        }

        array_push($problems, ...NodeProblems::lines(self::heldSkillProblems($nodes, $skills)));

        return $problems;
    }

    /**
     * The skills each agent node lists, by node id, each once in the order listed; only the nodes that list one. A
     * `skills` that is not a list of strings lists none.
     *
     * @return array<int|string, list<string>>
     */
    private static function skillsByNode(array $nodes): array
    {
        $named = [];
        foreach ($nodes as $node) {
            if (! is_array($node) || ($node['type'] ?? null) !== 'agent' || ! is_string($node['id'] ?? null)) {
                continue;
            }
            $config = $node['config'] ?? null;
            $skills = is_array($config) ? ($config['skills'] ?? null) : null;
            if (! is_array($skills) || $skills === [] || ! array_is_list($skills) || array_filter($skills, fn ($name) => ! is_string($name)) !== []) {
                continue;
            }
            $named[$node['id']] = array_values(array_unique($skills));
        }

        return $named;
    }

    /**
     * The components the tools of the copies are, named as a graph's uses name them: `tool:<name>`. Reads the copies
     * tolerantly, as a stored column may hold anything.
     *
     * @return list<string>
     */
    private static function toolUses(mixed $skills): array
    {
        $uses = [];
        foreach (is_array($skills) ? $skills : [] as $copy) {
            $tools = is_array($copy) ? ($copy['tools'] ?? null) : null;
            foreach (is_array($tools) ? $tools : [] as $tool) {
                if (is_string($tool)) {
                    $uses[] = "tool:{$tool}";
                }
            }
        }

        return $uses;
    }

    /**
     * The host's components a version of this graph and these copies stands on, as its hash holds them: the graph's
     * uses, then the tools the copies bring. Reads the copies tolerantly, as {@see toolUses()} does.
     *
     * @return array<string, string>
     */
    private static function components(Graph $graph, mixed $skills): array
    {
        return app(Registry::class)->versionsFor([...$graph->uses(), ...self::toolUses($skills)]);
    }

    /**
     * Where this version's nodes are drawn, by id, sorted by id: only what somebody placed. An entry counts when its
     * key is a node of the stored graph and its x and y are finite numbers (a numeric string is read as one). A
     * layout every entry of which is at 0, 0 is what versions stored before positions were optional hold, for nodes
     * nobody placed, and reads as none. The stored columns may hold anything, and this never throws.
     *
     * @return array<string, array{x: int|float, y: int|float}>
     */
    public function positions(): array
    {
        $layout = $this->layout;
        $nodes = is_array($this->graph) ? ($this->graph['nodes'] ?? null) : null;
        if (! is_array($layout) || ! is_array($nodes)) {
            return [];
        }

        $ids = [];
        foreach ($nodes as $node) {
            if (is_array($node) && is_string($node['id'] ?? null)) {
                $ids[$node['id']] = true;
            }
        }

        $positions = [];
        $placed = false;
        foreach ($layout as $id => $position) {
            if (! isset($ids[$id]) || ! is_array($position)) {
                continue;
            }
            $x = Graph::coordinate($position['x'] ?? null);
            $y = Graph::coordinate($position['y'] ?? null);
            if ($x === null || $y === null) {
                continue;
            }
            $positions[(string) $id] = ['x' => $x, 'y' => $y];
            $placed = $placed || $x != 0 || $y != 0;
        }

        return $placed ? self::sortedById($positions) : [];
    }

    /** The layout given, whole, unless every entry of it is at 0, 0: then none. */
    private static function placed(array $layout): array
    {
        foreach ($layout as $position) {
            if ($position['x'] != 0 || $position['y'] != 0) {
                return $layout;
            }
        }

        return [];
    }

    /** strcmp, not <=>: numeric ids would compare as numbers. */
    private static function sortedById(array $positions): array
    {
        uksort($positions, fn ($a, $b) => strcmp((string) $a, (string) $b));

        return $positions;
    }

    /**
     * The type of the node the stored graph starts at: the one node whose type is registered and is a trigger. Null
     * when the stored graph holds none or more than one, or is not the shape of a graph. It reads the column as it is
     * and never throws (a type that throws when asked is no trigger), so a version whose graph no longer validates
     * here for another reason, a tool gone, still says what it starts at. It answers null for a version that does not carry
     * its graph (one loaded without the column), which on a host with strict models would throw when read.
     */
    public function startsAt(Registry $registry): ?string
    {
        try {
            $graph = $this->graph;
        } catch (\Throwable) {
            return null;
        }
        $nodes = is_array($graph) ? ($graph['nodes'] ?? null) : null;
        if (! is_array($nodes)) {
            return null;
        }

        $found = [];
        foreach ($nodes as $node) {
            $type = is_array($node) ? ($node['type'] ?? null) : null;
            if (! is_string($type) || ! $registry->has($type)) {
                continue;
            }
            try {
                $trigger = $registry->nodeType($type)->trigger();
            } catch (\Throwable) {
                continue;
            }
            if ($trigger) {
                $found[] = $type;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * The stored graph as this application reads it, and the one rule of whether it can run this version: besides a
     * graph that no longer validates here, a tool a held copy brings that the host no longer registers (every run
     * would fail at it, as at a node's own).
     *
     * @throws InvalidGraph when this application cannot run this version
     */
    public function graph(Registry $registry): Graph
    {
        $graph = Graph::fromArray($this->graph, $registry);
        // A graph whose agents name no skill holds none to check: the stored column, decoded on every read, is not read.
        if (self::skillsNamed($graph->nodes()) === []) {
            return $graph;
        }

        $gone = NodeProblems::lines(self::unregisteredTools($graph->nodes(), is_array($this->skills) ? $this->skills : [], $registry));
        if ($gone !== []) {
            throw new InvalidGraph($gone);
        }

        return $graph;
    }

    /**
     * The knowledge bases that name a source, by base name, sorted: those whose documents differ from what the source
     * gives now (`behind`: in order, by name and text alone), and those whose source cannot be read here. A base that
     * names no source is in neither. Reads the stored column as it is and never throws; each source is asked through
     * `$sources`, so once however many bases or versions name it.
     *
     * @return array{behind: list<string>, unreadable: list<string>}
     */
    public function documentsAgainst(Sources $sources): array
    {
        $found = ['behind' => [], 'unreadable' => []];
        foreach ($this->sourced() as [$name, $base, $source]) {
            $given = $sources->read($source);
            if ($given === null) {
                $found['unreadable'][] = $name;
            } elseif (! Sources::same($base['documents'] ?? null, $given)) {
                $found['behind'][] = $name;
            }
        }

        return $found;
    }

    /**
     * The copies of the library this version holds, by name, sorted: those whose documents differ from the library's
     * now (`behind`: in order, by name and text alone), and those the library no longer holds, or holds without a
     * document (`gone`). A base that is not the library's is in neither, and a version that holds none asks the
     * library nothing. Reads the stored column as it is and never throws.
     *
     * @return array{behind: list<string>, gone: list<string>}
     */
    public function againstLibrary(KnowledgeLibrary $library): array
    {
        $knowledge = is_array($this->knowledge) ? $this->knowledge : [];
        $found = ['behind' => [], 'gone' => []];
        foreach ($knowledge as $name => $base) {
            if (! self::fromLibrary($base)) {
                continue;
            }
            $given = $library->documents((string) $name);
            if ($given === null) {
                $found['gone'][] = (string) $name;
            } elseif (! Sources::same($base['documents'] ?? null, $given)) {
                $found['behind'][] = (string) $name;
            }
        }
        sort($found['behind'], SORT_STRING);
        sort($found['gone'], SORT_STRING);

        return $found;
    }

    /**
     * Who gives the documents a press puts in, as the note and the pages word it: how many sources give them, and
     * whether the library does.
     */
    public static function asNow(int $sources, bool $library): string
    {
        if (! $library) {
            return $sources === 1 ? 'as their source gives them now' : 'as their sources give them now';
        }
        if ($sources === 0) {
            return 'as the library holds them now';
        }

        return ($sources === 1 ? 'as their source gives' : 'as their sources give').' and the library holds them now';
    }

    /**
     * The draft of this version with the documents its sources give now: its own graph and positions, its knowledge
     * bases with every key kept, and for each base whose documents differ from its source's, the documents as the
     * source gives them. When no base is behind, nothing is new: this version is returned and nothing is made, whatever
     * the host's components have become since. Otherwise it is made by {@see draft()}, so the version the flow already
     * holds of that content is returned as it is, its layout untouched; a version it makes takes this one's positions.
     * It holds this version's own copies of its skills as they are stored, whatever the library holds now.
     *
     * A copy of the library's that is behind it is drawn the same way: it takes the library's documents and keeps
     * every other key. One the library no longer holds is left as it is and is no reason for a draft. A library left
     * out is made, and asks nothing when this version holds no copy.
     *
     * @throws InvalidGraph when this application cannot run the version (the rule of graph()), before any source is asked
     * @throws CannotBeDrafted when the version can be run and the rules of draft() refuse what it holds (a skill that is
     *                         not sound, held and not named or named and not held, knowledge named and not held, skills
     *                         held where their migration has not run): nothing is made
     * @throws SourceUnreadable when a source a base names cannot be read: nothing is made
     */
    public function draftWithCurrentDocuments(Sources $sources, ?string $author = null, ?KnowledgeLibrary $library = null): self
    {
        // Refused here, before any source is asked, when this application cannot run the version: graph() is that rule,
        // a tool its skills bring that is no longer registered among it.
        $graph = $this->graph(app(Registry::class));

        // This version's own copies, never the library's: the draft differs from it by its documents alone.
        $skills = is_array($this->skills) ? $this->skills : [];

        $against = $this->documentsAgainst($sources);
        if ($against['unreadable'] !== []) {
            throw new SourceUnreadable($against['unreadable']);
        }

        $library ??= new KnowledgeLibrary;
        $held = $this->againstLibrary($library);

        // Nothing new is nothing behind: draft() would hash with the host's components as they are now, and a version
        // whose components changed since it was made would be drafted again with the same documents.
        if ($against['behind'] === [] && $held['behind'] === []) {
            return $this;
        }

        $knowledge = is_array($this->knowledge) ? $this->knowledge : [];
        foreach ($against['behind'] as $name) {
            $knowledge[$name]['documents'] = $sources->read($knowledge[$name]['source']);
        }
        foreach ($held['behind'] as $name) {
            $knowledge[$name]['documents'] = $library->documents($name);
        }

        $behind = [...$against['behind'], ...$held['behind']];
        sort($behind, SORT_STRING);
        $note = "Version {$this->number} with the documents of ".Sources::named($behind).' '
            .self::asNow(count($against['behind']), $held['behind'] !== []).'.';

        $flow = Flow::query()->findOrFail($this->flow_id);

        // The row and its positions together or not at all: draft()'s own transaction is a savepoint within this one.
        try {
            return DB::connection($flow->getConnectionName())->transaction(function () use ($flow, $graph, $knowledge, $note, $author, $skills) {
                $draft = self::draft($flow, $graph, $knowledge, $note, $author, $skills);
                if ($draft->wasRecentlyCreated) {
                    // draft() carried the flow's latest version's positions; this version's own are the ones it is drawn with.
                    $draft->timestamps = false;
                    $draft->update(['layout' => $this->positions()]);
                    $draft->timestamps = true;
                }

                return $draft;
            });
        } catch (InvalidGraph $refused) {
            // A version graph() took that draft() refuses: rows from before a rule, or a write by query.
            throw new CannotBeDrafted($this->number, $refused->problems());
        }
    }

    /**
     * The bases that name a source (a non-empty string), sorted by name, each as its name, the base and that source. A
     * list, not a map by name: PHP makes a key of digits ("12") an integer, and a base's name is always a string.
     *
     * @return list<array{0: string, 1: array, 2: string}>
     */
    private function sourced(): array
    {
        $knowledge = is_array($this->knowledge) ? $this->knowledge : [];
        $sourced = [];
        foreach ($knowledge as $name => $base) {
            $source = is_array($base) ? ($base['source'] ?? null) : null;
            if (is_string($source) && $source !== '') {
                $sourced[] = [(string) $name, $base, $source];
            }
        }
        usort($sourced, fn (array $a, array $b) => strcmp($a[0], $b[0]));

        return $sourced;
    }

    /** @param  array{hash?: string, passed?: bool}  $evaluation */
    public function markPassed(array $evaluation): void
    {
        if (($evaluation['hash'] ?? null) !== $this->hash) {
            throw new CannotActivate('The evaluation is of another version: its hash is not this version\'s.');
        }
        if (($evaluation['passed'] ?? null) !== true) {
            throw new CannotActivate('The evaluation did not pass.');
        }

        // Only a draft becomes passed: an active or retired version evaluated again keeps its state.
        $this->update([
            'evaluation' => $evaluation,
            'passed_at' => now(),
        ] + ($this->state === VersionState::DRAFT ? ['state' => VersionState::PASSED] : []));
    }

    /**
     * The evaluation this version's stored mark names, so a host need not repeat the rule of the latest that counts;
     * null when the version is not marked, or when that evaluation is no longer here. Reads the mark as it stands:
     * {@see reconcile()} is what puts it right.
     */
    public function passedBy(): ?Evaluation
    {
        $id = $this->passedById();

        return $id === null ? null : Evaluation::find($id);
    }

    /** The id of the evaluation the stored mark names, read from the mark alone: what {@see passedBy()} finds. */
    public function passedById(): ?int
    {
        $id = is_array($this->evaluation) ? ($this->evaluation['evaluation'] ?? null) : null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }

    /**
     * What the last {@see reconcile()} changed, as one line for the console; null when it changed nothing. Not a
     * column: it speaks of the call, so plexus:activate can print what asking the rule did to the mark.
     */
    public ?string $reconciled = null;

    public const CASES_UNREADABLE = 'The flow\'s cases no longer validate here, so the version\'s mark was not checked against its evaluations.';

    /**
     * Puts the mark in line with the latest counting evaluation ({@see Evaluation::latestCounting()}), the one place
     * that decides whether a version is marked passed. When none counts nothing changes: a mark given under a case
     * set since replaced stays. A pass marks the version by it. A failure takes the mark: a passed version is a draft
     * again, a retired one stays retired, and the active one stays active (a change marks, it does not take down)
     * but loses its mark too, so once retired it needs a new pass. A pass a later evaluation contradicts does not stand.
     * Returns what it changed as one line, also kept in {@see $reconciled}; a mark given says nothing. When the
     * flow's cases no longer validate here nothing counts and nothing changes, and the line says the mark was not
     * checked: a case set that cannot be read is told, not blocked, as a replaced one is.
     *
     * It holds the version's row from its first read to its write, and decides from the row as stored, not from this
     * model: of two settles at once the second reads what the first wrote, and every evaluation committed before it
     * held the row. On SQLite the database's one writer is the lock. Called inside a transaction that has already
     * read, on MariaDB, MySQL and SQLite its reads of the evaluations are that transaction's snapshot. (On PostgreSQL's
     * default READ COMMITTED each statement reads afresh.)
     */
    public function reconcile(): ?string
    {
        // One read of the flow's stored set, under the row's lock, decides both the latest counting evaluation and,
        // when none counts, the line: read again for the line, a check that throws only some of the time could leave
        // a set that did not read unsaid.
        $read = [null, null];

        return $this->reconciling(function () use (&$read) {
            $flow = Flow::find($this->flow_id);
            $read = $flow?->caseSetOrProblems(app(Registry::class)) ?? [null, null];

            return $read[0] === null ? null : Evaluation::latestCountingUnder($this, $flow, $read[0]);
        }, function () use (&$read) {
            return $read[1] !== null;
        });
    }

    /**
     * {@see reconcile()} under the version's flow and what {@see Flow::caseSetOrProblems()} answered of it, read
     * once by a caller that decides more than one thing under that read (plexus:prune): the latest counting evaluation
     * is found under that set, and a set that did not read is told as reconcile() tells it, with no read of its own.
     *
     * @internal the flow must be the version's and the read must be of that flow; nothing here checks either.
     *
     * @param  array{0: ?CaseSet, 1: ?list<string>}  $read
     */
    public function reconcileUnder(Flow $flow, array $read): ?string
    {
        return $this->reconciling(
            fn () => $read[0] === null ? null : Evaluation::latestCountingUnder($this, $flow, $read[0]),
            fn () => $read[1] !== null,
        );
    }

    /**
     * The body of {@see reconcile()}: $find finds the latest counting evaluation, under the row's lock, and
     * $unreadable says, when none counts, whether that is because the flow's cases do not read here.
     *
     * @param  \Closure(): ?Evaluation  $find
     * @param  \Closure(): bool  $unreadable
     */
    private function reconciling(\Closure $find, \Closure $unreadable): ?string
    {
        return DB::connection($this->getConnectionName())->transaction(function () use ($find, $unreadable) {
            $row = static::query()->whereKey($this->getKey())->lockForUpdate()->first();

            // A row that is gone changes nothing.
            if ($row === null) {
                return $this->reconciled = null;
            }

            // The decision is the row's as stored: of two settles at once, the second reads what the first wrote.
            $this->setRawAttributes($row->getAttributes(), true);

            $latest = $find();

            if ($latest === null) {
                return $this->reconciled = $unreadable() ? self::CASES_UNREADABLE : null;
            }

            if ($latest->status === EvaluationStatus::PASSED) {
                if ($this->passed_at === null || (int) ($this->evaluation['evaluation'] ?? 0) !== (int) $latest->getKey()) {
                    $this->markPassed([
                        'hash' => $latest->version_hash,
                        'passed' => true,
                        'evaluation' => $latest->getKey(),
                        'cases_hash' => $latest->cases_hash,
                        'gate' => $latest->gate,
                        'runs' => $latest->runs,
                    ]);
                }

                return $this->reconciled = null;
            }

            if ($this->passed_at === null && $this->evaluation === null) {
                return $this->reconciled = null;
            }

            $active = (int) Flow::whereKey($this->flow_id)->value('active_version_id') === (int) $this->getKey();
            $wasPassed = $this->state === VersionState::PASSED;
            $this->update(['evaluation' => null, 'passed_at' => null] + ($wasPassed ? ['state' => VersionState::DRAFT] : []));

            return $this->reconciled = match (true) {
                $active => "The active version's latest evaluation failed; it stays active, and once retired it needs a new pass.",
                $wasPassed => 'The version was passed and is a draft again: its latest evaluation failed.',
                default => 'The version loses its pass: its latest evaluation failed.',
            };
        });
    }

    /**
     * Whether the host's components differ now from those this version was hashed with. Compared as the hash took
     * them: the globals and the declared versions of the components its own graph uses, so a component that only
     * another flow's graph names changes nothing here.
     *
     * @throws InvalidGraph when the stored graph no longer validates here: a node type, tool or guard it names is gone
     */
    public function componentsChanged(): bool
    {
        return $this->componentsChangedWith($this->graph(app(Registry::class)));
    }

    /**
     * The rule of {@see self::componentsChanged()} with this version's graph already built, so a reading that holds it
     * builds it once.
     */
    public function componentsChangedWith(Graph $graph): bool
    {
        return Canonical::json($this->host ?? []) !== Canonical::json(self::components($graph, $this->skills));
    }

    /**
     * Why this version may not be made the active one, or null when it may: the one rule activate() and
     * plexus:activate ask. The active version is never taken down by it: a change marks, it does not take down.
     *
     * It has a side effect: it calls {@see reconcile()} first, which may change the mark (and a passed version's
     * state), so a mark left stale (a process ended between closing an evaluation and settling it) or a pass that
     * marked nothing at the time is put right before the rule is asked. What it changed is in {@see $reconciled}.
     *
     * @throws InvalidGraph when the stored graph no longer validates here: a node type, tool or guard it names is gone
     */
    public function whyNotActivatable(): ?string
    {
        $this->reconcile();

        return $this->whyNotActivatableAsStored();
    }

    /**
     * The same rule asked of the row as it is stored: nothing is settled first and nothing is written, so a reading
     * can ask it. A mark left stale is read as it stands; whyNotActivatable() would put it right before answering.
     *
     * @throws InvalidGraph when the stored graph no longer validates here: a node type, tool or guard it names is gone
     */
    public function whyNotActivatableAsStored(): ?string
    {
        // Always rebuilt: a passed version whose node types, tools or builders the host no longer registers is not safe to run.
        $graph = $this->graph(app(Registry::class));
        $active = Flow::whereKey($this->flow_id)->value('active_version_id');

        return $this->whyNotActivatableAsStoredWith($graph, $active === null ? null : (int) $active);
    }

    /**
     * {@see whyNotActivatableAsStored()} with this version's graph already built and the id of its flow's active version
     * already read (null when it has none, or no flow), so a reading that holds them asks nothing more of either.
     */
    public function whyNotActivatableAsStoredWith(Graph $graph, ?int $activeId): ?string
    {
        if ($activeId !== null && $activeId === (int) $this->getKey()) {
            return null;
        }
        // First: evaluating such a version again would be refused too, so the way forward is a new draft.
        if ($this->componentsChangedWith($graph)) {
            return ComponentsChanged::SENTENCE;
        }
        if ($this->passed_at === null && $graph->callsModel()) {
            return 'A version that calls a model needs a passed evaluation.';
        }

        return null;
    }

    public function activate(): void
    {
        $why = $this->whyNotActivatable();
        if ($why !== null) {
            throw new CannotActivate($why);
        }

        DB::connection($this->getConnectionName())->transaction(function () {
            $flow = $this->flow()->lockForUpdate()->first();
            if ($flow->active_version_id !== null) {
                static::query()
                    ->whereKey($flow->active_version_id)
                    ->whereKeyNot($this->getKey())
                    ->update(['state' => VersionState::RETIRED]);
            }

            // Written by query, not by the model: a model read while this version was active still says so, and
            // would write nothing, leaving the flow pointing at a retired version.
            static::query()->whereKey($this->getKey())->update(['state' => VersionState::ACTIVE]);
            $this->setAttribute('state', VersionState::ACTIVE);
            $this->syncOriginalAttribute('state');
            $flow->update(['active_version_id' => $this->getKey()]);
        });
    }

    protected function casts(): array
    {
        return [
            'graph' => 'array',
            'layout' => 'array',
            'knowledge' => 'array',
            'skills' => 'array',
            'host' => 'array',
            'evaluation' => 'array',
            'passed_at' => 'datetime',
        ];
    }

    protected function keepsZeroFraction(string $key): bool
    {
        return ! in_array($key, self::HASHED, true);
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }
}
