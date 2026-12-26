<?php

namespace NeuroMomentum\Plexus\Versions;

use Illuminate\Database\Eloquent\Collection;
use NeuroMomentum\Plexus\Dashboard\NewFlow;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\Returns;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * The versions of other flows a version calls: for `flow:<slug>` its `host` keeps the hash of the version called. The
 * flows and versions read are remembered for the request or the job. Bound scoped.
 */
final class Pins
{
    public const PREFIX = 'flow:';

    /** So many callers a read lists; the rest are counted. */
    public const SHOWN = 50;

    /** @var array<string, ?array{id: int, name: string, active: ?array{number: int, hash: string}}> by slug, its active version in `active`; null where no flow has it */
    private array $flows = [];

    /** @var array<string, ?Version> by `<flow id>:<hash>`; null where that version is not stored */
    private array $versions = [];

    public function __construct(private readonly Registry $registry) {}

    /**
     * @param  list<string>  $uses  components as `<kind>:<name>`
     * @return list<string> the slugs among them, each once, sorted
     */
    public static function slugs(array $uses): array
    {
        $slugs = [];
        foreach ($uses as $use) {
            if (str_starts_with($use, self::PREFIX) && $use !== self::PREFIX) {
                $slugs[] = substr($use, strlen(self::PREFIX));
            }
        }
        $slugs = array_values(array_unique($slugs, SORT_STRING));
        sort($slugs, SORT_STRING);

        return $slugs;
    }

    /**
     * The sub-flow nodes of a graph, in their order: the id of each, the slug it names, null where it names none, and its
     * `input`. Reads the raw nodes, stored or typed, and passes over what is not sound.
     *
     * @return list<array{node: string, flow: ?string, input: mixed}>
     */
    public static function calls(mixed $graph): array
    {
        $nodes = is_array($graph) ? ($graph['nodes'] ?? null) : null;
        $calls = [];
        foreach (is_array($nodes) ? $nodes : [] as $node) {
            if (is_array($node) && is_string($node['id'] ?? null) && ($node['type'] ?? null) === 'subflow') {
                $config = is_array($node['config'] ?? null) ? $node['config'] : [];
                $calls[] = ['node' => $node['id'], 'flow' => is_string($config['flow'] ?? null) ? $config['flow'] : null, 'input' => $config['input'] ?? []];
            }
        }

        return $calls;
    }

    /**
     * What this version pins, for the slugs its own sub-flow nodes name: a global a host named with the prefix is none.
     *
     * @return array<string, string> slug => hash; a slug of digits alone is an integer key
     */
    public static function of(Version $version): array
    {
        $slugs = array_filter(array_column(self::calls($version->graph), 'flow'), is_string(...));
        // The column is decoded on every read: not for a version that calls no flow.
        $host = $slugs === [] ? null : $version->host;

        $pins = [];
        foreach ($slugs as $slug) {
            $hash = is_array($host) ? ($host[self::PREFIX.$slug] ?? null) : null;
            if (is_string($hash)) {
                $pins[$slug] = $hash;
            }
        }

        return $pins;
    }

    /** The hash of the version $version pins of the flow $slug; null where it calls no such flow. */
    public static function hash(Version $version, string $slug): ?string
    {
        return self::of($version)[$slug] ?? null;
    }

    /**
     * What a draft pins: the hash of each flow's active version, for the slugs that have one. Each slug is read once a
     * request, those not yet known in one statement. Not seen until the next request: an activation not made by
     * Version::activate() in this process, and the undoing of one rolled back.
     *
     * @param  list<string>  $slugs
     * @return array<string, string> by component, `flow:<slug>`
     */
    public function now(array $slugs): array
    {
        $pins = [];
        foreach ($this->activeHashes($slugs) as $slug => $hash) {
            $pins[self::PREFIX.$slug] = $hash;
        }

        return $pins;
    }

    /** The version $caller calls for $slug, or null where the flow or that version is no longer stored. */
    public function called(Version $caller, string $slug): ?Version
    {
        $hash = self::hash($caller, $slug);

        return $hash === null ? null : $this->stored([$slug => $hash])[$slug] ?? null;
    }

    /**
     * The versions these pins name, read together, by slug; one that is not stored is left out.
     *
     * @param  array<string, string>  $pins  slug => hash
     * @return array<string, Version>
     */
    public function stored(array $pins): array
    {
        $read = $this->read(array_map(fn (string|int $slug, string $hash) => [(string) $slug, $hash], array_keys($pins), $pins));

        $stored = [];
        foreach ($pins as $slug => $hash) {
            $version = $read[($this->flows[$slug]['id'] ?? '').":{$hash}"] ?? null;
            if ($version !== null) {
                $stored[$slug] = $version;
            }
        }

        return $stored;
    }

    /**
     * What each of these flows is now, by slug: its name and its active version; null where no flow has the slug. What is
     * no slug is left out.
     *
     * @param  list<?string>  $slugs
     * @return array<string, ?array{id: int, name: string, active: ?array{number: int, hash: string}}>
     */
    public function flows(array $slugs): array
    {
        $slugs = array_values(array_filter($slugs, NewFlow::isSlug(...)));
        $this->readFlows($slugs);

        return array_intersect_key($this->flows, array_flip($slugs));
    }

    /**
     * The active and the passed versions of other flows that call a version of $flow: the active first, then by their
     * flow's name and their number, each with its flow, and without its knowledge and skills. One statement, and one
     * more for the flows where there are callers; nothing is remembered.
     *
     * @return Collection<int, Version>
     */
    public function callers(Flow $flow): Collection
    {
        // The key narrows. A component a host named with the prefix has it too, so the graph decides.
        return Version::query()->useWritePdo()
            ->whereIn('state', [VersionState::ACTIVE, VersionState::PASSED])
            ->where('flow_id', '!=', $flow->getKey())
            ->whereJsonContainsKey('host->'.self::PREFIX.$flow->slug)
            ->with(['flow' => fn ($flow) => $flow->useWritePdo()])
            ->get(['id', 'flow_id', 'number', 'state', 'graph', 'host', 'hash'])
            ->filter(fn (Version $version) => $version->flow !== null && self::hash($version, $flow->slug) !== null)
            ->sort(fn (Version $one, Version $other) => ($other->state === VersionState::ACTIVE) <=> ($one->state === VersionState::ACTIVE)
                ?: strcasecmp($one->flow->name, $other->flow->name)
                ?: strcmp($one->flow->slug, $other->flow->slug)
                ?: $one->number <=> $other->number)
            ->values();
    }

    /**
     * The problems judged() finds.
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return array<string, list<string>> by the id of each node that has one
     */
    public function problems(array $nodes, ?Flow $flow, bool $chat): array
    {
        return array_filter(array_map(fn (array $call) => $call['problems'], $this->judged($nodes, $flow, $chat)));
    }

    /**
     * What a draft of $flow would call by its sub-flow nodes: for each node the version, null where none can be called, and
     * what the draft is refused for, the first reason found or each required field with no entry. $flow is null for a graph
     * of no flow yet, $chat true where a chat trigger starts it. A node that names no flow is passed over.
     *
     * @param  list<array<string, mixed>>  $nodes  as a graph holds them, sound or not
     * @return array<string, array{version: ?Version, problems: list<string>}> by node id, each problem worded without it
     */
    public function judged(array $nodes, ?Flow $flow, bool $chat): array
    {
        $calls = [];
        foreach (self::calls(['nodes' => $nodes]) as $call) {
            if (NewFlow::isSlug($call['flow'])) {
                $calls[$call['node']] = [$call['flow'], $call['input']];
            }
        }
        if ($calls === []) {
            return [];
        }
        if (! Listener::migrated()) {
            return array_fill_keys(array_keys($calls), ['version' => null, 'problems' => ['a sub-flow cannot be used here yet: run the migrations']]);
        }

        // A flow not found before is looked for again: one may have been made since.
        $this->flows = array_filter($this->flows);
        $active = $this->stored($this->activeHashes(array_column($calls, 0)));
        if ($chat) {
            // Whether each waits asks for what all of them call.
            $this->know($active);
        }
        $judged = [];
        foreach ($calls as $id => [$slug, $input]) {
            $version = $active[$slug] ?? null;
            [$taken, $problems] = match (true) {
                $slug === $flow?->slug => [null, ['a flow cannot call itself']],
                $this->flows[$slug] === null => [null, ["no flow here is named {$slug}"]],
                $version === null => [null, ["the flow {$slug} has no active version to call"]],
                ($reached = app(Reach::class)->whole($version, $slug, $this->flows[$slug]['name'], $chat))->wait !== null && $chat => [$version, ["a flow with a chat trigger may call no version that waits, and version {$version->number} of {$slug} ".($reached->wait['own'] ? 'holds a node that waits' : 'calls a version that waits')]],
                $reached->unread !== null => [null, ["version {$reached->unread['number']} of {$reached->unread['slug']} cannot be run by this application"]],
                default => [$version, array_map(fn (string $field) => "the input of {$slug} needs {$field}", self::unfilled(InputFields::of($version->graph) ?? [], $input))],
            };
            $judged[$id] = ['version' => $taken, 'problems' => $problems];
        }

        return $judged;
    }

    /**
     * Answers, for a slug, what the version of that flow in question returns, in the rows Node::gives() has: the version
     * $caller pins, or with null the one active now. Null where there is none, or where an ending of it does not say.
     *
     * @return \Closure(string): ?list<array{path: string, type: string, list?: true}>
     */
    public function returns(?Version $caller): \Closure
    {
        return function (string $slug) use ($caller): ?array {
            $version = match (true) {
                ! NewFlow::isSlug($slug) => null,
                $caller === null => $this->stored($this->activeHashes([$slug]))[$slug] ?? null,
                // All it calls at the first question: the others are then answered from memory.
                default => $this->stored(self::of($caller))[$slug] ?? null,
            };
            $returned = (new Returns($this->registry))->of($version?->graph);
            if ($returned['endings'] === [] || in_array(false, array_column($returned['endings'], 'says'), true)) {
                return null;
            }

            $rows = array_map(fn (array $row) => ['path' => $row['path'], 'type' => $row['type']] + ($row['list'] ? ['list' => true] : []), $returned['rows']);

            // The run's own two, which Returns leaves out.
            return [...$rows, ['path' => 'ended_at', 'type' => 'string'], ['path' => 'route', 'type' => 'group', 'list' => true]];
        };
    }

    /**
     * Reads what these versions call, and what those call, for called() to find: a statement for a level's flows and one
     * for its versions, each only where some are not yet known. As many levels as a chain of runs may be deep.
     *
     * @param  iterable<Version>  $versions
     */
    public function know(iterable $versions): void
    {
        iterator_count($this->levels($versions));
    }

    /**
     * What these versions call, then what those call, a level at a time, each version once: read as know() says. With
     * $follows, what a version calls is left out where it answers false for that version.
     *
     * @param  iterable<Version>  $versions
     * @param  ?\Closure(Version): bool  $follows
     * @return \Generator<int, list<array{slug: string, name: string, version: Version, by: Version}>> `by` is the version that calls it
     */
    public function levels(iterable $versions, ?\Closure $follows = null): \Generator
    {
        $walked = [];
        for ($level = 0; $level < PlexusConfig::CHAIN_DEEPEST; $level++) {
            $pins = [];
            foreach ($versions as $version) {
                foreach (self::of($version) as $slug => $hash) {
                    $pins[] = [(string) $slug, $hash, $version];
                }
            }
            if ($pins === []) {
                return;
            }

            $read = $this->read($pins);
            $called = [];
            foreach ($pins as [$slug, $hash, $by]) {
                $flow = $this->flows[$slug];
                $key = $flow === null ? '' : "{$flow['id']}:{$hash}";
                if (isset($read[$key]) && ! isset($walked[$key])) {
                    $walked[$key] = true;
                    $called[] = ['slug' => $slug, 'name' => $flow['name'], 'version' => $read[$key], 'by' => $by];
                }
            }
            yield $called;

            $versions = array_column($called, 'version');
            $versions = $follows === null ? $versions : array_filter($versions, $follows);
        }
    }

    /** Forgets what was read. */
    public function forget(): void
    {
        $this->flows = [];
        $this->versions = [];
    }

    /**
     * The hash of each flow's active version, by slug; a flow that is not here or has none is left out.
     *
     * @param  list<string>  $slugs
     * @return array<string, string>
     */
    private function activeHashes(array $slugs): array
    {
        $this->readFlows($slugs);

        $hashes = [];
        foreach ($slugs as $slug) {
            $active = $this->flows[$slug]['active']['hash'] ?? null;
            if ($active !== null) {
                $hashes[$slug] = $active;
            }
        }

        return $hashes;
    }

    /**
     * The required fields a sub-flow node's `input` has no entry for, by dot path. Only a group given by `fields` is
     * looked into, and one with nothing in it is no entry. An `input` that is no map names none: the node says so itself.
     *
     * @param  list<array<string, mixed>>  $fields  as InputFields::of() reads them
     * @return list<string>
     */
    private static function unfilled(array $fields, mixed $input, string $at = ''): array
    {
        if (! InputFields::isGroup($input)) {
            return [];
        }

        $unfilled = [];
        foreach ($fields as $field) {
            $name = $field['name'];
            if (! array_key_exists($name, $input) || self::isEmpty($input[$name])) {
                if (($field['required'] ?? false) === true) {
                    $unfilled[] = $at.$name;
                }

                continue;
            }
            $entry = $input[$name];
            if ($field['type'] === 'group' && ($field['list'] ?? false) !== true && is_array($entry) && array_key_exists('fields', $entry)) {
                array_push($unfilled, ...self::unfilled($field['fields'], $entry['fields'], "{$at}{$name}."));
            }
        }

        return $unfilled;
    }

    /** Whether an entry is a group that gives nothing, which a run leaves out. */
    private static function isEmpty(mixed $entry): bool
    {
        $fields = is_array($entry) ? ($entry['fields'] ?? null) : null;

        return is_array($fields) && array_filter($fields, fn (mixed $field) => ! self::isEmpty($field)) === [];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $pins  each a slug and a hash
     * @return array<string, Version> those stored, by `<flow id>:<hash>`
     */
    private function read(array $pins): array
    {
        $this->readFlows(array_column($pins, 0));

        $named = [];
        foreach ($pins as [$slug, $hash]) {
            $flow = $this->flows[$slug];
            if ($flow !== null) {
                $named["{$flow['id']}:{$hash}"] = [$flow['id'], $hash];
            }
        }

        $unknown = array_diff_key($named, $this->versions);
        if ($unknown !== []) {
            $this->versions += array_fill_keys(array_keys($unknown), null);
            // Two flows may hold versions of one hash: one that no pin here names is remembered beside the others.
            $found = Version::query()->useWritePdo()
                ->whereIn('flow_id', array_values(array_unique(array_column($unknown, 0))))
                ->whereIn('hash', array_values(array_unique(array_column($unknown, 1))))
                ->get();
            foreach ($found as $version) {
                $this->versions["{$version->flow_id}:{$version->hash}"] ??= $version;
            }
        }

        return array_filter(array_intersect_key($this->versions, $named));
    }

    /** @param  list<string>  $slugs */
    private function readFlows(array $slugs): void
    {
        $unknown = array_values(array_unique(array_filter($slugs, fn (string $slug) => ! array_key_exists($slug, $this->flows)), SORT_STRING));
        if ($unknown === []) {
            return;
        }

        $rows = Flow::query()->useWritePdo()
            ->leftJoin('plexus_versions', 'plexus_versions.id', '=', 'plexus_flows.active_version_id')
            ->whereIn('plexus_flows.slug', $unknown)
            ->toBase()
            ->get(['plexus_flows.id', 'plexus_flows.slug', 'plexus_flows.name', 'plexus_versions.number', 'plexus_versions.hash']);
        foreach ($rows as $row) {
            $this->flows[$row->slug] = ['id' => (int) $row->id, 'name' => $row->name, 'active' => $row->hash === null ? null : ['number' => (int) $row->number, 'hash' => $row->hash]];
        }
        // A collation that ignores case may answer another spelling: only the slug as stored is the flow's.
        foreach ($unknown as $slug) {
            $this->flows[$slug] ??= null;
        }
    }
}
