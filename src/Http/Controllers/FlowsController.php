<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\Finite;
use NeuroMomentum\Plexus\Dashboard\NewFlow;
use NeuroMomentum\Plexus\Dashboard\Resources\CaseResource;
use NeuroMomentum\Plexus\Dashboard\Resources\FenceResource;
use NeuroMomentum\Plexus\Dashboard\Resources\FlowResource;
use NeuroMomentum\Plexus\Dashboard\Resources\ThreadResource;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\Resources\VersionResource;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Skills\Library;

/** The flows and their versions, for the dashboard: a read, except {@see store()}, which drafts a version as an import does. */
class FlowsController
{
    use ReadsGraphBodies;

    private const NOTE = 2000;

    public function index(Request $request, FlowResource $resource): JsonResponse
    {
        $flows = Flow::query()->orderBy('name')->orderBy('slug')->get();
        $since = FlowResource::unattendedSince();
        // One grouped count for the whole list, bounded as the runs list bounds `from`.
        $unwell = $resource->unattended($flows->modelKeys(), $since);
        // And one grouped count of every flow's runs.
        $runs = $resource->runs($flows->modelKeys());

        return response()->json([
            'flows' => $flows->map(fn (Flow $flow) => $resource->summary($flow, $runs[$flow->getKey()]) + ['unattended_unwell' => $unwell[$flow->getKey()] ?? 0])->all(),
            'can' => ['edit' => Abilities::allows($request, 'editPlexus')],
            'unattended_since' => $since->format('Y-m-d'),
        ]);
    }

    public function show(Request $request, string $slug, FlowResource $resource, TriggerResource $trigger, FenceResource $fences, CaseResource $cases, ThreadResource $threads): JsonResponse
    {
        $flow = Flow::bySlug($slug);

        if ($flow === null) {
            return $this->missing();
        }

        // Each asked once: a host's resolver or gate may look something up, and one that throws is reported once.
        $mayRun = Abilities::allows($request, 'runPlexus');
        // As the library's reads give it: a resolver that throws is reported and names nobody.
        $actor = Actor::shown($request);

        return response()->json([
            'flow' => $resource->summary($flow),
            'trigger' => $trigger->of($flow),
            // Asked by their own names; no other ability stands in for either.
            'can' => ['run' => $mayRun, 'trigger' => Abilities::allows($request, 'triggerPlexus'), 'fences' => Abilities::allows($request, 'fencePlexus')],
            'fences' => $fences->of($flow),
            'actor' => $actor,
            // What a press of "Run now" would meet, for one who may press it; nothing is reckoned for one who may not.
            'run_now' => $mayRun ? app(RunNow::class)->read($flow, $actor) : null,
            // Every reader's counts of the case set; the set itself is read by one whom `exportPlexus` or `casePlexus` allows.
            'cases_box' => $cases->box($flow, CaseResource::abilities($request), $resource->storedCases()),
            // The flow's conversations: how many, how many refused a turn, and the three newest; null until the entries' migration is run.
            'threads_box' => $threads->box($flow),
        ]);
    }

    /** The flow's settings' changes, fifty to a page, newest first; every reader of the dashboard may read them. */
    public function settingsChanges(Request $request, string $slug, FenceResource $fences): JsonResponse
    {
        $flow = Flow::bySlug($slug);

        if ($flow === null) {
            return $this->missing();
        }

        $given = $request->query('page');
        $page = 1;
        if ($given !== null && $given !== '') {
            $digits = is_string($given) ? ltrim($given, '0') : '';
            if (! is_string($given) || ! ctype_digit($given) || $digits === '') {
                return response()->json(['message' => 'page must be a whole number of 1 or more.'], 422);
            }
            // Past any page that could hold a row, yet an offset that stays an integer.
            $page = strlen($digits) > 9 ? 999999999 : (int) $digits;
        }

        return response()->json($fences->page($flow, $page));
    }

    public function versions(Request $request, string $slug, VersionResource $resource): JsonResponse
    {
        $flow = Flow::bySlug($slug);

        if ($flow === null) {
            return $this->missing();
        }

        $versions = $flow->versions()->orderByDesc('number')->get();

        return response()->json([
            'flow' => ['slug' => $flow->slug, 'name' => $flow->name],
            // Every version's evaluations, and the overrules of those they follow, in one query each, not one a version.
            'versions' => $resource->summaries($versions),
            // Asked once for the list: the page shows or hides every card's export link, edit, activate and evaluate by it.
            'can' => [
                'export' => Abilities::allows($request, 'exportPlexus'),
                'edit' => Abilities::allows($request, 'editPlexus'),
                'activate' => Abilities::allows($request, 'activatePlexus'),
                'evaluate' => Abilities::allows($request, 'evaluatePlexus'),
            ],
        ]);
    }

    /**
     * Drafts an edited graph as the flow's next version, as an import would: `Version::draft()` makes it, or finds the
     * version the flow already holds of that content. Its knowledge is that of the version it was edited from, whole, less each copy of the
     * library that no node names now, and with a copy of each library base a node names that the version does not
     * hold ({@see Version::knowledgeFor()}); a name neither holds is a problem under each node that names it.
     * Its skills are those its agents name, as {@see Version::copiesFor()} takes them: the library's current text, else
     * the copy of the version it was edited from; a skill neither has, or one whose tool is not registered, is a
     * problem under each node that names it, as a knowledge name not held is.
     */
    public function store(Request $request, Registry $registry, string $slug): JsonResponse
    {
        $flow = Flow::bySlug($slug);
        if ($flow === null) {
            return $this->missing();
        }

        $read = $this->readGraphBody($request);
        if ($read instanceof JsonResponse) {
            return $read;
        }
        [$body, $graph] = $read;

        $id = is_int($body->from ?? null) ? (string) $body->from : ($body->from ?? null);
        $from = is_string($id) ? $this->find($id, with: false) : null;
        if ($from === null || (int) $from->flow_id !== (int) $flow->getKey()) {
            return $this->refuse('from must be a version of this flow.');
        }

        $note = $body->note ?? null;
        if ($note !== null && (! is_string($note) || mb_strlen($note) > self::NOTE)) {
            return $this->refuse('note must be text of at most '.number_format(self::NOTE).' characters.');
        }
        // Blank by any Unicode space, a non-breaking one among them (PHP 8.3 has no mb_trim).
        $note = $note === null || preg_match('/^[\s\p{Z}]*$/u', $note) === 1 ? null : $note;

        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        $knowledge = Version::knowledgeFor($nodes, new KnowledgeLibrary, $from);

        $check = Graph::check($graph, $registry);
        $problems = [];
        foreach ($check['nodes'] as $nodeId => $list) {
            $problems[(string) $nodeId] = $list;
        }
        $unread = $this->unread($graph, $registry, $from);
        foreach ($unread['nodes'] as $nodeId => $list) {
            $problems[(string) $nodeId] = [...($problems[(string) $nodeId] ?? []), ...$list];
        }
        foreach (Version::unknownKnowledge($nodes, array_keys($knowledge)) as $nodeId => $list) {
            $problems[(string) $nodeId] = [...($problems[(string) $nodeId] ?? []), ...$list];
        }
        // The library's current text of each skill the agents name, else the copy of the version edited from. A graph
        // that names none reads nothing: no query, no directory.
        $copies = Version::copiesFor($nodes, new Library, $from);
        foreach ($copies['problems'] as $nodeId => $list) {
            $problems[(string) $nodeId] = [...($problems[(string) $nodeId] ?? []), ...$list];
        }
        $problems = array_filter($problems);
        $own = [...$check['graph'], ...$unread['graph']];
        if ($own !== [] || $problems !== []) {
            return $this->problems($own, $problems);
        }

        try {
            // Drafted without the positions: a version that exists is found and left as it is, not even its layout is
            // written. The positions sent go only to the version this save makes.
            $given = Graph::fromArray($graph, $registry)->layout();
            $version = Version::draft($flow, Graph::fromArray($this->withoutPositions($graph), $registry), $knowledge, $note, Actor::of($request), $copies['skills']);
        } catch (InvalidGraph $e) {
            // The check above does not ask what draft() asks of a graph alone (an agent's output the SDK cannot build, for
            // one); it is the graph's problem, told as the others are, and not a 500.
            return $this->problems($e->problems(), []);
        } catch (UniqueConstraintViolationException) {
            // Another save took the number (or the content) between this one's reading and its insert; the
            // transaction is rolled back, and saving again finds what the other made.
            return response()->json(['message' => 'Another version was saved at the same moment: save again.'], 409);
        }

        // `draft()` makes a row through Eloquent, and a model it made is the only one that was recently created.
        $created = $version->wasRecentlyCreated;
        if ($created) {
            $this->arrange($version, $given);
        }

        return response()->json([
            'version' => ['id' => $version->getKey(), 'number' => $version->number, 'hash' => $version->hash, 'state' => $version->state],
            'created' => $created,
        ], $created ? 201 : 200);
    }

    /**
     * Imports a flow file as the flow's draft, as `plexus:import` does, but never carrying its evaluation: a pass
     * that came in a browser's body is not one this installation played. The flow is made when the file's slug is
     * new, with its settings and cases; a flow that exists keeps its own. 201 when a version was made, 200 when the
     * flow already held it.
     *
     * Imported without the positions, as {@see store()} drafts: a version the flow holds of that content is found and
     * left as it is, not even its layout is written (a layout is otherwise saved only behind `changePlexus`). The
     * file's positions go only to the version this import makes; the file's hash does not cover them.
     */
    public function import(Request $request, Plexus $plexus, Registry $registry): JsonResponse
    {
        if (($notJson = $this->refuseUnlessJson($request)) !== null) {
            return $notJson;
        }

        // Decoded to objects first to tell a JSON object from a list, then to arrays, which is what the import is handed.
        $content = $request->getContent();
        if (! json_decode($content, false, self::DEPTH) instanceof \stdClass) {
            return $this->refuse('The file must be a JSON object.');
        }
        $file = json_decode($content, true, self::DEPTH);
        if (! Finite::holds($file)) {
            return $this->refuse('A number in the file is not finite.');
        }

        $raw = is_array($file['version'] ?? null) ? ($file['version']['graph'] ?? null) : null;
        if (is_array($raw)) {
            $file['version']['graph'] = $this->withoutPositions($raw);
        }

        try {
            [$version, $line, $notes, $made] = $plexus->importWith($file, false, Actor::of($request));
        } catch (InvalidGraph|InvalidCases $e) {
            return response()->json(['message' => 'The file was not imported.', 'problems' => $e->problems()], 422);
        } catch (UniqueConstraintViolationException) {
            // Another request made the flow or the version between this one's reading and its insert; the transaction is rolled back.
            return response()->json(['message' => 'Another import was made at the same moment: import again.'], 409);
        }

        // Only a model the import made is recently created; the state and the hash are read as stored.
        $created = $version->wasRecentlyCreated;
        if ($created && is_array($raw)) {
            // The import has read the graph whole, so it is one again with its positions.
            $this->arrange($version, Graph::fromArray($raw, $registry)->layout());
        }
        $version = $version->fresh();
        $flow = $version->flow;

        return response()->json([
            'flow' => ['slug' => $flow->slug, 'name' => $flow->name, 'created' => $made],
            'version' => ['id' => $version->getKey(), 'number' => $version->number, 'state' => $version->state, 'hash' => $version->hash],
            'created' => $created,
            'notes' => $notes,
            'evaluation' => $line,
        ], $created ? 201 : 200);
    }

    /**
     * Makes a flow and its first version, a draft of one chat trigger, in one transaction: a flow without a version
     * is never left behind. The trigger is hashed without its place, as a file without one would be, and placed off the
     * origin after, so its layout reads as one.
     */
    public function create(Request $request, Registry $registry): JsonResponse
    {
        $body = $this->readObjectBody($request, 'The body must be an object with a name and a slug.');
        if ($body instanceof JsonResponse) {
            return $body;
        }

        $fields = NewFlow::problems($body->slug ?? null, $body->name ?? null);
        if ($fields['slug'] !== null || $fields['name'] !== null) {
            // NewFlow's sentences are the import's too, where each follows `flow.`; the dialog's begin with a capital.
            return $this->refuseFields(array_map(fn (?string $problem) => $problem === null ? null : ucfirst($problem).'.', $fields));
        }
        $slug = $body->slug;

        // The database's own comparison, the one its unique index makes: a collation that ignores case holds Demo and
        // demo as one, and `Flow::bySlug()` (exact) would let the insert meet the index and call it a race.
        if (Flow::query()->where('slug', $slug)->exists()) {
            $sentence = "A flow with the slug {$slug} already exists.";

            return $this->refuseFields(['slug' => $sentence, 'name' => null]);
        }

        try {
            $version = DB::connection(config('plexus.connection'))->transaction(function () use ($body, $registry, $request) {
                $flow = Flow::create(['slug' => $body->slug, 'name' => $body->name]);
                $graph = ['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.chat']], 'edges' => []];
                $version = Version::draft($flow, Graph::fromArray($graph, $registry), [], null, Actor::of($request));
                $this->arrange($version, ['start' => ['x' => 0, 'y' => 80]]);

                return $version;
            });
        } catch (UniqueConstraintViolationException) {
            // Another request made the slug between the check and the insert; the transaction is rolled back.
            return response()->json(['message' => 'Another flow was made at the same moment: try again.'], 409);
        }

        return response()->json([
            'flow' => ['slug' => $body->slug, 'name' => $body->name],
            'version' => ['id' => $version->getKey(), 'number' => $version->number, 'state' => $version->state],
        ], 201);
    }

    /**
     * @param  array{slug: ?string, name: ?string}  $fields  each field's sentence with its full stop, or null
     */
    private function refuseFields(array $fields): JsonResponse
    {
        return response()->json(['message' => $fields['slug'] ?? $fields['name'], 'fields' => $fields], 422);
    }

    /** The graph without any node's `position`. */
    private function withoutPositions(array $graph): array
    {
        if (is_array($graph['nodes'] ?? null)) {
            foreach ($graph['nodes'] as $i => $node) {
                if (is_array($node)) {
                    unset($graph['nodes'][$i]['position']);
                }
            }
        }

        return $graph;
    }

    /**
     * Lays the positions sent over those the new version carried from the previous one, sorted by id as
     * `Version::draft()` sorts a layout, and writes them as the layout endpoint does: the date stays. A graph whose
     * every position is at 0, 0 gave none, as `draft()` reads it.
     *
     * @param  array<string, array{x: int|float, y: int|float}>  $given
     */
    private function arrange(Version $version, array $given): void
    {
        $placed = false;
        foreach ($given as $position) {
            $placed = $placed || $position['x'] != 0 || $position['y'] != 0;
        }
        if (! $placed) {
            return;
        }

        $layout = $given + (is_array($version->layout) ? $version->layout : []);
        uksort($layout, fn ($a, $b) => strcmp((string) $a, (string) $b));

        $version->timestamps = false;
        $version->update(['layout' => $layout]);
    }

    /**
     * @param  list<string>  $graph  the graph's own problems
     * @param  array<string, list<string>>  $nodes  a node's problems by its id
     */
    private function problems(array $graph, array $nodes): JsonResponse
    {
        // An object whatever the ids are: a PHP array of the keys 0 and 1, or of none, would be encoded as a list.
        return response()->json(['message' => 'The graph has problems.', 'problems' => $graph, 'nodes' => (object) $nodes], 422);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
