<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Graph\Pieces;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Sources;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\NamedFlows;
use NeuroMomentum\Plexus\Triggers\Trigger;
use NeuroMomentum\Plexus\Versions\Pins;

/**
 * A version as the dashboard shows it. A read never writes: the mark is shown as stored (nothing here settles it),
 * and what this application cannot run is told, not thrown.
 */
final class VersionResource
{
    private const EVALUATIONS = 20;

    /** What the sources give, read once for every version this resource answers: one answer asks each source once. */
    private readonly Sources $sources;

    /**
     * The library, made the first time a version answered holds a skill and kept for every other: one answer reads it at
     * most once, and one whose versions hold none never.
     */
    private ?Library $library = null;

    /** @var array<string, int>|null the names the library lists, made with it, once for the answer */
    private ?array $listed = null;

    /** The library of knowledge, one for every version this resource answers: each base is read once, and a version that holds no copy asks it nothing. */
    private readonly KnowledgeLibrary $knowledge;

    /** The flows' stored case sets, each played once for every version and part of the answer that reads it. */
    private readonly StoredCases $cases;

    /** @var array<string, array{?string}> what {@see Mode::noRuns()} answers, by the kind of each trigger that came on */
    private array $noRuns = [];

    public function __construct(private readonly Registry $registry)
    {
        $this->sources = new Sources($registry);
        $this->knowledge = new KnowledgeLibrary;
        $this->cases = new StoredCases($registry);
    }

    /** The answer's reading of the flows' stored case sets, for a part of it that this resource does not give. */
    public function storedCases(): StoredCases
    {
        return $this->cases;
    }

    /**
     * Each skill the version holds a copy of, sorted by name: the tools its copy brings, and how it stands to the
     * skill an agent would be given by that name now: `same`, `changed` (description, instructions or tools differ),
     * `unusable` (the library lists the name but its skill has a problem) or `missing` (not listed).
     *
     * @return list<array{name: string, tools: list<string>, library: 'same'|'changed'|'unusable'|'missing'}>
     */
    public function heldSkills(Version $version): array
    {
        $copies = SkillResource::copiesOf($version->skills);
        if ($copies === []) {
            return [];
        }
        $this->library ??= new Library;
        $this->listed ??= array_flip(array_map(fn ($skill) => $skill->name, $this->library->all()));

        $held = [];
        foreach ($copies as $name => $copy) {
            // A key of digits is an integer once it is an array's key: the name is text.
            $name = (string) $name;
            $tools = is_array($copy) ? ($copy['tools'] ?? null) : null;
            $usable = $this->library->find($name);
            $held[] = [
                'name' => $name,
                'tools' => is_array($tools) && array_is_list($tools) && array_filter($tools, fn ($tool) => ! is_string($tool)) === [] ? $tools : [],
                'library' => match (true) {
                    $usable !== null => SkillResource::same($copy, $usable) ? 'same' : 'changed',
                    isset($this->listed[$name]) => 'unusable',
                    default => 'missing',
                },
            ];
        }
        usort($held, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return $held;
    }

    /**
     * Which of the version's knowledge bases hold other documents than their source gives now, and whose source
     * cannot be read here ({@see Version::documentsAgainst()}), and where its copies of the library stand
     * ({@see Version::againstLibrary()}, under `library`). Each source and each library base is asked once.
     *
     * @return array{behind: list<string>, unreadable: list<string>, library: array{behind: list<string>, gone: list<string>}}
     */
    public function documents(Version $version): array
    {
        return $version->documentsAgainst($this->sources) + ['library' => $version->againstLibrary($this->knowledge)];
    }

    /**
     * Each knowledge base the version holds, sorted by name: how many documents and bytes, and for a copy of the
     * library how it stands to it now (`same`, `behind`, `gone`), null for any other base. Stored data is read as it
     * is and never throws: an odd base holds none, and `knowledge` that decodes to a list names its bases by place.
     *
     * @return list<array{name: string, documents: int, bytes: int, library: 'same'|'behind'|'gone'|null}>
     */
    public function heldKnowledge(Version $version): array
    {
        $knowledge = $version->knowledge;
        // Read as Version::againstLibrary() reads it: a list is a map under the keys 0, 1…, so a base under 0 is "0".
        if (! is_array($knowledge)) {
            return [];
        }

        $against = $version->againstLibrary($this->knowledge);
        $held = [];
        foreach ($knowledge as $name => $base) {
            $name = (string) $name;
            $documents = is_array($base) && is_array($base['documents'] ?? null) && array_is_list($base['documents']) ? $base['documents'] : [];
            $bytes = 0;
            foreach ($documents as $document) {
                $text = is_array($document) ? ($document['text'] ?? null) : null;
                $bytes += is_string($text) ? strlen($text) : 0;
            }
            $held[] = [
                'name' => $name,
                'documents' => count($documents),
                'bytes' => $bytes,
                'library' => match (true) {
                    ! Version::fromLibrary($base) => null,
                    in_array($name, $against['gone'], true) => 'gone',
                    in_array($name, $against['behind'], true) => 'behind',
                    default => 'same',
                },
            ];
        }
        usort($held, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

        return $held;
    }

    /**
     * One version, its evaluations and how many plays of the evaluation it follows are overruled: no note is read, so
     * a flow's band says nothing of who overruled and why.
     *
     * @param  Graph|list<string>|null  $built  as {@see self::built()} answers it, or null to build it here
     * @return array<string, mixed>
     */
    public function summary(Version $version, Graph|array|null $built = null): array
    {
        $followed = $this->evaluation($version);

        return $this->summarised($version, $followed, EvaluationResource::overruledOf($followed[0] === null ? [] : [$followed[0]->getKey()]), null, self::activeId($followed[2]), null, $built ?? $this->built($version));
    }

    /**
     * The graph of the version, or the problems that say why it cannot be built. Each build validates the whole graph
     * again, so a read builds it once and hands it to all that ask of it.
     *
     * @return Graph|list<string>
     */
    private function built(Version $version): Graph|array
    {
        if (! is_array($version->graph)) {
            // The engine reads a graph as an object; a stored value of another shape is a problem to tell, not to throw.
            return ['graph must be an object'];
        }

        try {
            return $version->graph($this->registry);
        } catch (InvalidGraph $e) {
            return $e->problems();
        }
    }

    /**
     * Whether a component other than a called flow has changed; null where the version's summary cannot say of any.
     *
     * @param  array<string, mixed>  $summary
     * @param  Graph|list<string>  $built
     */
    private static function otherChanged(Version $version, array $summary, Graph|array $built): ?bool
    {
        return $built instanceof Graph && $summary['components_changed'] === true ? $version->otherComponentsChangedWith($built) : $summary['components_changed'];
    }

    /** The id of the flow's active version, as the flow read holds it: null with none, and when the flow is gone. */
    private static function activeId(?Flow $flow): ?int
    {
        $active = $flow?->active_version_id;

        return $active === null ? null : (int) $active;
    }

    /**
     * The versions of a list, each as {@see self::detail()} gives its summary and the pass it rests on, in a number of
     * queries that does not grow with the list, but for one query per pass with overrules and the reads of
     * {@see Evaluation::latestCounting()} where the database compares a hash more loosely than PHP.
     *
     * @param  iterable<Version>  $versions
     * @return list<array<string, mixed>>
     */
    public function summaries(iterable $versions): array
    {
        $list = [];
        foreach ($versions as $version) {
            $list[(int) $version->getKey()] = $version;
        }
        if ($list === []) {
            return [];
        }

        $followed = $this->followedOf($list);
        $this->knowNamed($list, $followed);
        app(Pins::class)->know($list);
        $calls = app(CallsResource::class);
        $latest = $this->latestOf($list, $followed);

        $evaluations = self::evaluationsOf(array_keys($list));
        $marked = array_values(array_unique(array_filter(array_map(fn (Version $version) => $version->passedById(), $list))));
        $passes = $marked === [] ? collect() : Evaluation::query()->whereKey($marked)->get(['id', 'status', 'imported', 'cases_hash'])->keyBy('id');
        $ids = array_values(array_unique([...array_filter(array_map(fn (array $found) => $found[0]?->getKey(), $followed)), ...$passes->keys()->all()]));
        $overrules = EvaluationResource::overrulesOf($ids);
        $counts = array_map(fn (array $read) => $read['overruled'], $overrules);

        // The flow each version's evaluation was found with is the one its pass is weighed against again.
        return array_values(array_map(function (Version $version) use ($followed, $counts, $evaluations, $latest, $passes, $overrules, $calls) {
            $built = $this->built($version);
            $row = $this->summarised($version, $followed[$version->getKey()], $counts, $evaluations[$version->getKey()], self::activeId($followed[$version->getKey()][2]), $latest[$version->getKey()], $built);

            return $row + [
                'passed_by' => $this->passedBy($passes->get($version->passedById() ?? 0), $overrules, $followed[$version->getKey()][2]),
                'held_skills' => $this->heldSkills($version),
                'calls' => $calls->of($version),
                'other_components_changed' => self::otherChanged($version, $row, $built),
            ];
        }, $list));
    }

    /**
     * The evaluation each version of a list follows, as {@see self::evaluation()} finds it for one: the versions' flows
     * in one query, then one windowed query a flow (and one for the versions whose flow is gone) that keeps the first
     * of each version by the rule's order. The evaluations found are loaded by {@see self::latestOf()}, with the latest.
     *
     * @param  array<int, Version>  $list  by id
     * @return array<int, array{0: ?int, 1: bool, 2: ?Flow, 3: ?CaseSet}> by version id: the id found, whether checked, the flow, its set
     */
    private function followedOf(array $list): array
    {
        $flows = Flow::query()->whereKey(array_values(array_unique(array_map(fn (Version $version) => (int) $version->flow_id, $list))))
            ->get()->keyBy(fn (Flow $flow) => (int) $flow->getKey());

        $groups = [];
        foreach ($list as $id => $version) {
            // The versions whose flow is gone are read together, under no flow.
            $groups[$flows->has((int) $version->flow_id) ? (int) $version->flow_id : 0][$id] = $version;
        }

        $followed = [];
        foreach ($groups as $flowId => $versions) {
            $flow = $flows->get($flowId);
            $checked = $flow !== null && $this->cases->readable($flow);
            $set = null;
            if ($checked) {
                try {
                    $set = $flow->caseSet($this->registry);
                } catch (InvalidCases) {
                    // As Evaluation::latestCounting() reads it: a set that does not validate here lets none count.
                }
            }

            $found = $checked && $set === null ? [] : $this->firstOf(array_keys($versions), $checked ? $flow : null, $set);
            foreach ($versions as $id => $version) {
                $followed[$id] = [$found[$id] ?? null, $checked, $flow, $set];
            }
        }

        return $followed;
    }

    /**
     * Has the flows that the list's flow triggers name read in one statement, where a trigger was given on and its
     * version is not the active one: whether it comes on asks for that flow.
     *
     * @param  array<int, Version>  $list  by id
     * @param  array<int, array{0: ?int, 1: bool, 2: ?Flow, 3: ?CaseSet}>  $followed  as {@see self::followedOf()} gives it
     */
    private function knowNamed(array $list, array $followed): void
    {
        $named = [];
        foreach ($list as $id => $version) {
            $flow = $followed[$id][2];
            $trigger = $flow === null || (int) $flow->active_version_id === $id ? null : Trigger::of($version);
            if ($trigger?->kind === StartedBy::FLOW && Mode::given($flow, $trigger) === Mode::ON) {
                $named[] = $trigger->source;
            }
        }

        app(NamedFlows::class)->know($named);
    }

    /**
     * The first evaluation of each of these versions by the rule's order, in one windowed query: with the flow's set,
     * {@see Evaluation::latestCounting()}'s filters (its hash the version's own, joined on the version's row) and its
     * order; without, {@see self::evaluation()}'s other filters and order. Ids only.
     *
     * @param  list<int>  $ids
     * @return array<int, int> the evaluation's id by the version's
     */
    private function firstOf(array $ids, ?Flow $flow, ?CaseSet $set): array
    {
        $evaluations = (new Evaluation)->getTable();
        $versions = (new Version)->getTable();
        $query = Evaluation::query()
            ->whereIn("{$evaluations}.version_id", $ids)
            ->whereIn("{$evaluations}.status", EvaluationStatus::JUDGED)
            ->whereNotNull("{$evaluations}.finished_at");
        $column = fn (string $name) => $query->getQuery()->getGrammar()->wrap("{$evaluations}.{$name}");

        if ($flow !== null && $set !== null) {
            $query->join($versions, fn ($join) => $join->on("{$versions}.id", '=', "{$evaluations}.version_id")->on("{$versions}.hash", '=', "{$evaluations}.version_hash"))
                ->where("{$evaluations}.cases_hash", $flow->cases_hash)
                ->where("{$evaluations}.runs", '>=', $set->runs());
            $order = "{$column('finished_at')} desc, {$column('imported')} asc, {$column('id')} desc";
        } else {
            $order = "{$column('finished_at')} desc, {$column('id')} desc";
        }

        $ranked = $query->selectRaw("{$column('id')} as id, {$column('version_id')} as version_id, row_number() over (partition by {$column('version_id')} order by {$order}) as position")
            ->toBase();

        return $ranked->newQuery()->fromSub($ranked, 'ranked')->where('position', 1)->get(['id', 'version_id'])
            ->mapWithKeys(fn ($row) => [(int) $row->version_id => (int) $row->id])->all();
    }

    /**
     * The evaluations the list's summaries show, read at once: the latest of each version (one query), then every
     * evaluation either names with its counts (one query), and whether the running latests are abandoned (once). An
     * evaluation followed where the cases read is checked again by {@see Evaluation::countsUnder()}.
     *
     * @param  array<int, Version>  $list  by id
     * @param  array<int, array{0: ?int, 1: bool, 2: ?Flow, 3: ?CaseSet}>  $followed  as {@see self::followedOf()} finds them; left as {@see self::evaluation()} answers, each id replaced by its evaluation
     * @return array<int, array{evaluation: ?Evaluation, abandoned: bool}> by version id
     */
    private function latestOf(array $list, array &$followed): array
    {
        $latestIds = Evaluation::query()->whereIn('version_id', array_keys($list))->groupBy('version_id')
            ->selectRaw('version_id, max(id) as latest')->toBase()->get()
            ->mapWithKeys(fn ($row) => [(int) $row->version_id => (int) $row->latest])->all();

        $wanted = array_values(array_unique([...array_filter(array_column($followed, 0)), ...array_values($latestIds)]));
        $loaded = $wanted === [] ? collect() : Evaluation::query()->whereKey($wanted)->withCount(EvaluationResource::counts())->get()
            ->keyBy(fn (Evaluation $evaluation) => (int) $evaluation->getKey());

        $latest = [];
        foreach ($list as $id => $version) {
            [$found, $checked, $flow, $set] = $followed[$id];
            $evaluation = $found === null ? null : $loaded->get($found);
            $last = $loaded->get($latestIds[$id] ?? 0);
            foreach ([$evaluation, $last] as $given) {
                if ($given !== null) {
                    if ($flow !== null) {
                        $given->setRelation('flow', $flow);
                    }
                    $given->setRelation('version', $version);
                }
            }
            // Where the database compares more loosely than PHP, the page's rule moves on to the next candidate, and so does the list.
            if ($evaluation !== null && $checked && ! $evaluation->countsUnder($version, $flow, $set)) {
                $evaluation = Evaluation::latestCounting($version);
            }
            $followed[$id] = [$evaluation, $checked, $flow];
            $latest[$id] = $last;
        }

        $abandoned = EvaluationResource::abandonedOf(array_filter($latest));

        return array_map(fn (?Evaluation $last) => ['evaluation' => $last, 'abandoned' => $last !== null && isset($abandoned[(int) $last->getKey()])], $latest);
    }

    /**
     * The pass the version's stored mark rests on ({@see Version::passedBy()}) with its overrules, given also when it
     * does not count under the flow's cases now. Null if unmarked or that evaluation is not passed.
     * `stands_without_overrules` is null with no overrule, and when it cannot be weighed again.
     *
     * @param  array<int, array{overruled: int, overrules: list<array<string, mixed>>}>  $overrules  as {@see EvaluationResource::overrulesOf()} reads them
     * @return array{id: int, overruled: int, imported: bool, overrules: list<array<string, mixed>>, stands_without_overrules: ?bool}|null
     */
    private function passedBy(?Evaluation $evaluation, array $overrules, ?Flow $flow): ?array
    {
        if ($evaluation === null || $evaluation->status !== EvaluationStatus::PASSED) {
            return null;
        }
        $read = $overrules[$evaluation->getKey()] ?? ['overruled' => 0, 'overrules' => []];

        return [
            'id' => $evaluation->getKey(),
            'overruled' => $read['overruled'],
            'imported' => (bool) $evaluation->imported,
            'overrules' => $read['overrules'],
            // Weighed again only against cases that read here: one whose check throws is no set to weigh by.
            'stands_without_overrules' => $read['overruled'] > 0 && $flow !== null && $this->cases->readable($flow) ? $evaluation->standsWithoutOverrules($flow) : null,
        ];
    }

    /**
     * @param  array{0: ?Evaluation, 1: bool, 2: ?Flow}  $followed  the evaluation the mark follows, as {@see self::evaluation()} finds it
     * @param  array<int, int>  $overruled  how many plays are overruled on each evaluation, the followed one's among them
     * @param  array{evaluations: list<array{id: int, status: string}>, evaluations_count: int}|null  $evaluations  read for a list, or null to read them here
     * @param  int|null  $activeId  the id of the flow's active version, as the flow the evaluation was found with holds it (null with none, or no flow)
     * @param  array{evaluation: ?Evaluation, abandoned: bool}|null  $latest  the version's latest evaluation and its abandoned mark, read for a list, or null to read it here
     * @param  Graph|list<string>  $built  as {@see self::built()} answers it
     * @return array<string, mixed>
     */
    private function summarised(Version $version, array $followed, array $overruled, ?array $evaluations, ?int $activeId, ?array $latest, Graph|array $built): array
    {
        $readable = true;
        $problems = [];
        $callsModel = null;
        $changed = null;
        $comesOn = false;
        $kind = null;
        $staysOff = false;
        // What a version this application cannot read is told; one it can read is asked below.
        $why = 'This application cannot run this version.';

        $graph = $version->graph;

        if (is_array($built)) {
            $readable = false;
            $problems = $built;
        } else {
            try {
                $callsModel = $version->callsModelWith($built);
                $changed = $version->componentsChangedWith($built);
                // Asked as stored: a reading settles no mark.
                $why = $version->whyNotActivatableAsStoredWith($built, $activeId);
                // The built graph's trigger first, so a version that starts elsewhere is not read for it.
                $kind = Trigger::KINDS[$built->trigger()['type']]['word'] ?? null;
                if ($followed[2] !== null && $kind !== null) {
                    $comesOn = Mode::comesOn($followed[2], $version, $this->registry);
                    $staysOff = Mode::staysOff($followed[2], $version);
                }
            } catch (InvalidGraph $e) {
                $readable = false;
                $problems = $e->problems();
                $callsModel = null;
                $changed = null;
            }
        }

        [$evaluation, $checked, $flow] = $followed;
        // The count read for many at once is the summary's, so it is not asked again.
        $shown = $evaluation === null ? null : (new EvaluationResource)->summary($evaluation->setAttribute('overruled_count', $overruled[$evaluation->getKey()] ?? 0));

        return [
            'id' => $version->getKey(),
            'number' => $version->number,
            'state' => $version->state,
            'note' => $version->note,
            'author' => $version->author,
            'hash' => $version->hash,
            'created_at' => EvaluationResource::date($version->created_at),
            'passed_at' => EvaluationResource::date($version->passed_at),
            'nodes' => is_array($graph) && is_array($graph['nodes'] ?? null) ? count($graph['nodes']) : 0,
            'readable' => $readable,
            'problems' => $problems,
            'calls_model' => $callsModel,
            'components_changed' => $changed,
            'why_not_activatable' => $why,
            'trigger_on' => $comesOn,
            'trigger_queue' => $comesOn ? ($this->noRuns[$kind] ??= [Mode::noRuns($kind)])[0] : null,
            'trigger_off' => $staysOff,
            'evaluation' => $shown,
            'evaluation_checked' => $checked,
            'latest_evaluation' => $this->latest($version, $flow, $shown, $latest),
            'documents' => $this->documents($version),
            'times_misfit' => is_array($graph) ? self::timesMisfit($version, $graph, $flow) : [],
        ] + ($evaluations ?? $this->evaluations($version));
    }

    /**
     * A sentence for each of the flow's times that is on and whose stored input does not fit what this version takes,
     * for the activation dialog; [] where the version names no field, or there is no flow.
     *
     * @return list<string>
     */
    private static function timesMisfit(Version $version, array $graph, ?Flow $flow): array
    {
        $fields = InputFields::of($graph);
        $stored = $flow !== null && is_array($flow->settings) ? ($flow->settings['schedules'] ?? null) : null;
        if ($fields === null || ! is_array($stored)) {
            return [];
        }

        $sentences = [];
        foreach ($stored as $entry) {
            $time = is_array($entry) ? TriggerResource::asRead($entry) : null;
            $problems = $time === null || ! $time['on'] ? [] : TriggerResource::misfit($fields, $time);
            if ($problems !== []) {
                $sentences[] = "The time {$time['name']} gives an input that version {$version->number} does not take: "
                    .InputFields::sentences($problems).'. Its runs are refused until the time is changed.';
            }
        }

        return $sentences;
    }

    /**
     * The evaluations of many versions in one query, each version's as {@see self::evaluations()} gives them: the
     * latest twenty oldest first, and how many there are. A list asks once, whatever the number of its versions.
     *
     * @param  list<int>  $ids
     * @return array<int, array{evaluations: list<array{id: int, status: string}>, evaluations_count: int}>
     */
    public static function evaluationsOf(array $ids): array
    {
        $found = array_fill_keys($ids, ['evaluations' => [], 'evaluations_count' => 0]);

        if ($ids === []) {
            return $found;
        }

        $ranked = Evaluation::query()->whereIn('version_id', $ids)
            ->selectRaw('id, version_id, status, row_number() over (partition by version_id order by id desc) as position, count(*) over (partition by version_id) as total')
            ->toBase();
        $rows = $ranked->newQuery()->fromSub($ranked, 'ranked')
            ->where('position', '<=', self::EVALUATIONS)
            ->orderBy('id')->get();

        foreach ($rows as $row) {
            $found[(int) $row->version_id]['evaluations'][] = ['id' => (int) $row->id, 'status' => $row->status];
            $found[(int) $row->version_id]['evaluations_count'] = (int) $row->total;
        }

        return $found;
    }

    /**
     * The evaluations the version has had, oldest first: the latest twenty, with how many there are, in one query
     * (the window counts before the limit is applied).
     *
     * @return array{evaluations: list<array{id: int, status: string}>, evaluations_count: int}
     */
    private function evaluations(Version $version): array
    {
        $rows = Evaluation::where('version_id', $version->getKey())
            ->selectRaw('id, status, count(*) over () as total')
            ->orderByDesc('id')->limit(self::EVALUATIONS)
            ->toBase()->get();

        return [
            'evaluations' => $rows->reverse()->map(fn ($row) => ['id' => (int) $row->id, 'status' => $row->status])->values()->all(),
            'evaluations_count' => (int) ($rows->first()->total ?? 0),
        ];
    }

    /**
     * A flow's active version as every answer that carries a flow gives it: its id, number, and what the evaluation
     * its state follows came to ({@see self::evaluation()}), so a page can say the answering version fails. For the
     * version `$read`, whose `$summary` is in hand, that summary's evaluation is used; otherwise it is looked for.
     *
     * @param  array<string, mixed>|null  $summary  {@see self::summary()} of `$read`
     * @return array{id: int, number: int, hash: string, evaluation: array{id: int, status: string}|null, documents: array{behind: list<string>, unreadable: list<string>, library: array{behind: list<string>, gone: list<string>}}}|null
     */
    public function active(?Version $active, ?Version $read = null, ?array $summary = null): ?array
    {
        if ($active === null) {
            return null;
        }

        if ($read !== null && $summary !== null && $read->is($active)) {
            $evaluation = $summary['evaluation'] === null ? null : ['id' => $summary['evaluation']['id'], 'status' => $summary['evaluation']['status']];
        } else {
            $found = $this->evaluation($active)[0];
            $evaluation = $found === null ? null : ['id' => $found->getKey(), 'status' => $found->status];
        }

        $documents = $read !== null && $summary !== null && $read->is($active) ? $summary['documents'] : $this->documents($active);

        return ['id' => $active->getKey(), 'number' => $active->number, 'hash' => $active->hash, 'evaluation' => $evaluation, 'documents' => $documents];
    }

    /**
     * The summary and the graph drawn from the stored JSON itself, so a version this application cannot run is
     * shown as stored. Nothing here settles a mark or saves.
     *
     * @return array<string, mixed>
     */
    public function detail(Version $version, Request $request): array
    {
        $flow = $version->flow;
        $active = $flow?->active_version_id === null ? null : $flow->activeVersion;
        $knowledge = $version->knowledge;
        $names = is_array($knowledge) ? array_values(array_filter(array_keys($knowledge), 'is_string')) : [];
        usort($names, 'strcmp');
        // The names of the skills it holds, as its knowledge is named: a map's keys, never a copy's text.
        /** @var mixed $skills */
        $skills = $version->skills;
        $held = Json::isObject($skills) ? array_map('strval', array_keys($skills)) : [];
        usort($held, 'strcmp');

        $passed = $version->passedBy();
        $built = $this->built($version);
        $summary = $this->summary($version, $built);
        $calls = app(CallsResource::class);

        return $summary + [
            // Who set a judge's flag aside on the pass the mark rests on, and why: what activating it stands on.
            'passed_by' => $this->passedBy($passed, EvaluationResource::overrulesOf($passed?->status === EvaluationStatus::PASSED ? [$passed->getKey()] : []), $flow),
            'flow' => [
                'slug' => $flow?->slug,
                'name' => $flow?->name,
                'active_version' => $this->active($active, $version, $summary),
            ],
            'graph' => GraphResource::of($version->graph, $this->registry, (new Pieces($this->registry, returns: app(Pins::class)->returns($version)))->of($version->graph)),
            'calls' => $calls->of($version, takes: true),
            'other_components_changed' => self::otherChanged($version, $summary, $built),
            'called_approvals' => $calls->approvals($version),
            // An empty map is an object in JSON.
            'positions' => (object) $version->positions(),
            'knowledge' => $names,
            'skills' => $held,
            // What each of them brings, and how its copy stands to the library now.
            'held_skills' => $this->heldSkills($version),
            // Which documents each base holds, and how a copy of the library stands to the library now.
            'held_knowledge' => $this->heldKnowledge($version),
            'can' => [
                'change' => Abilities::allows($request, 'changePlexus'),
                'export' => Abilities::allows($request, 'exportPlexus'),
                'edit' => Abilities::allows($request, 'editPlexus'),
                'activate' => Abilities::allows($request, 'activatePlexus'),
                'evaluate' => Abilities::allows($request, 'evaluatePlexus'),
            ],
        ];
    }

    /**
     * The version's latest evaluation of any status (the highest id), so a line can say that one exists when none
     * counts, or that one is being played. One query: its flow and version are the ones in hand. A list gives it read,
     * with whether it is abandoned, and nothing is asked.
     *
     * @param  array<string, mixed>|null  $shown  the summary of the evaluation the line follows, reused when it is the latest
     * @param  array{evaluation: ?Evaluation, abandoned: bool}|null  $read  the latest as a list read it, or null to read it here
     * @return array<string, mixed>|null
     */
    private function latest(Version $version, ?Flow $flow, ?array $shown, ?array $read): ?array
    {
        $latest = $read === null
            ? Evaluation::where('version_id', $version->getKey())->withCount(EvaluationResource::counts())->orderByDesc('id')->first()
            : $read['evaluation'];

        if ($latest === null) {
            return null;
        }

        if ($shown !== null && $shown['id'] === $latest->getKey()) {
            return $shown;
        }

        if ($flow !== null) {
            $latest->setRelation('flow', $flow);
        }

        return (new EvaluationResource)->summary($latest->setRelation('version', $version), $read === null ? null : $read['abandoned']);
    }

    /**
     * The evaluation the mark follows when the flow's cases can be read here; otherwise the latest one that ended
     * passed or failed, which nothing has checked against the version as it would be released. Cases whose check
     * throws while their examples are played do not read here: the answer stands, and says so.
     *
     * @return array{0: ?Evaluation, 1: bool, 2: ?Flow}
     */
    private function evaluation(Version $version): array
    {
        $flow = Flow::find($version->flow_id);

        if ($flow !== null && $this->cases->readable($flow)) {
            return [Evaluation::latestCounting($version), true, $flow];
        }

        $latest = Evaluation::where('version_id', $version->getKey())
            ->whereIn('status', EvaluationStatus::JUDGED)
            ->whereNotNull('finished_at')
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->first();

        return [$latest, false, $flow];
    }
}
