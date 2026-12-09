<?php

namespace NeuroMomentum\Plexus;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Dashboard\NewFlow;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Support\Canonical;

/** The flow file: what leaves one installation as JSON and enters another as a draft, never as an active version. */
class Portable
{
    public function __construct(private readonly Registry $registry) {}

    /**
     * The hash a flow file carries: its behaviour-form graph and its knowledge, and nothing of the
     * installation, so a file imports on any host. A version's own hash adds the host's components.
     *
     * A file that carries cases or an evaluation covers them too, so neither can be edited behind the hash's back;
     * one that carries neither is hashed over its graph and knowledge alone, as files always were. The keys are sorted
     * by bytes (Canonical); a file written before that, whose content holds two numeric keys at one level, carries
     * another hash, which import also accepts (see legacyHash()).
     *
     * @param  array  $graph  the behaviour form, Graph::toArray()
     * @param  array|null  $cases  the case set as the file carries it
     * @param  array|null  $evaluation  the evaluation as the file carries it
     * @param  array<string, array>  $skills  the copies the file carries, by name: in the hash only when there is one
     */
    public static function hash(array $graph, array $knowledge, ?array $cases = null, ?array $evaluation = null, array $skills = []): string
    {
        return hash('sha256', Canonical::json(self::hashed($graph, $knowledge, $cases, $evaluation, $skills)));
    }

    /**
     * The hash a file exported before byte order carries, taken as the code before it took it on import: the graph's
     * behaviour form built from the file's own order (nodes by id, edges sorted, each config as the file gives it) and
     * sorted as Graph::toArray() sorted it then, then the whole as Canonical::json() sorted it then, both with ksort()'s
     * default, which orders two numeric keys ("9" and "10", "2e1" and "1e3") as numbers. That order is not total (a
     * cycle: "2e1" before "1e3" as numbers, "1e3" before "1f" before "2e1" as text; a tie: "0e2" and "0e1" are equal),
     * so where a level holds such keys the result depends on the order sorted from: it is sorted from the file's own,
     * never from the graph's byte order. It differs from hash() only where a level holds two numeric keys; import
     * accepts either, and nothing else is checked against it.
     */
    private static function legacyHash(Graph $graph, array $knowledge, ?array $cases, ?array $evaluation, array $skills): string
    {
        // The edges hold only from, port and to, already sorted: no order of keys moves them.
        $form = Canonical::sorted(['schema' => 1, 'nodes' => $graph->nodes(), 'edges' => $graph->toArray()['edges']], SORT_REGULAR);

        return hash('sha256', json_encode(
            Canonical::sorted(self::hashed($form, $knowledge, $cases, $evaluation, $skills), SORT_REGULAR),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
    }

    /** What a file's hash is taken of. */
    private static function hashed(array $graph, array $knowledge, ?array $cases, ?array $evaluation, array $skills): array
    {
        return ['graph' => $graph, 'knowledge' => $knowledge]
            + ($cases === null ? [] : ['cases' => $cases])
            + ($evaluation === null ? [] : ['evaluation' => $evaluation])
            + ($skills === [] ? [] : ['skills' => $skills]);
    }

    /**
     * @throws InvalidGraph with every problem of the file; nothing is stored then
     * @throws InvalidCases when the file carries an evaluation and the cases the flow holds here no longer validate
     */
    public function import(array $file): Version
    {
        return $this->importReport($file)[0];
    }

    /**
     * Like import(), and also the one line that says why the file's evaluation did not count: null when the file
     * carried none, or when it counted, or when the version had already passed here. And a note for each setting that
     * reads a node the file's graph does not hold, as `<node id> reads nodes.<id>.<rest>, and the graph has no node
     * <id>.`, in the file's node order: such a file is imported as it is, and an empty list says it has none. Then,
     * of a flow that already exists here, a note that the file's settings, and one that the file's cases, differ
     * from the flow's and were not taken (a flow keeps its own; only the import that makes it takes them).
     *
     * @return array{0: Version, 1: ?string, 2: list<string>}
     *
     * @throws InvalidGraph with every problem of the file; nothing is stored then
     * @throws InvalidCases when the file carries an evaluation and the cases the flow holds here no longer validate
     */
    public function importReport(array $file): array
    {
        [$version, $line, $notes] = $this->importWith($file);

        return [$version, $line, $notes];
    }

    /**
     * Like importReport(), and a fourth item: whether this call made the flow. With `$carry` false the file's
     * evaluation is checked as ever (that it is an object, and the hash over it) and never stored, so no version is
     * marked passed by it: the second item is then the sentence that says it was not taken, when the file holds one
     * (of a version already passed here, that it is), and null otherwise. `$author` is the author of a version this call makes; one the flow held keeps its own.
     * The notes of the settings and of the cases come after those of the readings, the settings first.
     *
     * A carried evaluation that counts marks its version after the import's transaction commits: until then it counts
     * for no other settle. The mark is settled before this call returns; if settling it fails, the import is kept and
     * the exception is let out: a later settle, an activation among them, marks it.
     *
     * @return array{0: Version, 1: ?string, 2: list<string>, 3: bool}
     *
     * @throws InvalidGraph with every problem of the file; nothing is stored then
     * @throws InvalidCases when the file carries an evaluation and the cases the flow holds here no longer validate
     */
    public function importWith(array $file, bool $carry = true, ?string $author = null): array
    {
        // An export writes empty objects as objects; read back, they are arrays like everything else.
        $file = self::plain($file);
        $problems = [];

        if (($file['plexus'] ?? null) !== 1) {
            $problems[] = 'plexus must be 1';
        }

        $slug = $file['flow']['slug'] ?? null;
        $name = $file['flow']['name'] ?? null;
        $named = true;
        foreach (NewFlow::problems($slug, $name) as $problem) {
            if ($problem !== null) {
                $problems[] = "flow.{$problem}";
                $named = false;
            }
        }

        $settings = $file['flow']['settings'] ?? [];
        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            $problems[] = 'flow.settings must be an object';
            $settings = [];
        } else {
            $unsound = Flow::settingsProblems($settings);
            array_push($problems, ...$unsound);
            // The host's checks, asked as the flow's save would ask them: only of sound settings that make a flow, and
            // with a flow of the file's slug, which has no row yet. A flow that exists keeps its own settings.
            if ($unsound === [] && $named && $settings !== [] && Flow::bySlug($slug) === null) {
                foreach ((new Flow(['slug' => $slug, 'name' => $name]))->hostRefusals($settings) as $sentence) {
                    $problems[] = "flow.settings: {$sentence}";
                }
            }
        }

        $knowledge = $this->knowledge($file['version']['knowledge'] ?? [], $problems);
        $carried = $this->carriedSkills($file['version']['skills'] ?? [], $problems, $given);

        $cases = $file['cases'] ?? null;
        $set = null;
        if ($cases !== null) {
            if (! is_array($cases) || array_is_list($cases)) {
                $problems[] = 'cases must be an object';
                $cases = null;
            } else {
                try {
                    $set = CaseSet::fromArray($cases, $this->registry, true);
                } catch (InvalidCases $error) {
                    array_push($problems, ...array_map(fn (string $problem) => "cases: {$problem}", $error->problems()));
                } catch (CheckThrew $threw) {
                    report($threw->getPrevious());
                    $problems[] = "cases: {$threw->getMessage()}";
                }
            }
        }
        $evaluation = $file['evaluation'] ?? null;
        if ($evaluation !== null && ! is_array($evaluation)) {
            $problems[] = 'evaluation must be an object';
            $evaluation = null;
        }

        $graph = null;
        $raw = $file['version']['graph'] ?? null;
        if (! is_array($raw) || array_is_list($raw)) {
            $problems[] = 'version.graph must be an object';
        } else {
            try {
                $graph = Graph::fromArray($raw, $this->registry);
            } catch (InvalidGraph $error) {
                array_push($problems, ...$error->problems());
            }
        }

        if ($problems === [] && isset($file['hash'])
            && $file['hash'] !== self::hash($graph->toArray(), $knowledge, $cases, $evaluation, $carried)
            && $file['hash'] !== self::legacyHash($graph, $knowledge, $cases, $evaluation, $carried)) {
            $problems[] = "The file's hash is not its content's.";
        }

        // Skills a file carries that cannot be read are not looked for elsewhere: the file is refused for them already.
        $skills = $graph === null || $given === null ? [] : $this->skills($graph->nodes(), $carried, $given, $problems);

        if ($problems !== []) {
            throw new InvalidGraph($problems);
        }

        $note = $file['version']['note'] ?? null;
        $note = is_string($note) ? $note : null;

        // A setting that reads a node the file's graph does not hold is imported as it is, and told: a run reads it as nothing.
        $notes = [];
        $holdsSettings = is_array($file['flow'] ?? null) && array_key_exists('settings', $file['flow']);
        foreach (Graph::unread($raw, $this->registry) as $id => $sentences) {
            foreach ($sentences as $sentence) {
                $notes[] = "{$id} {$sentence}.";
            }
        }

        // Found before the transaction, so that the transaction's first read of the flow is the one that holds it.
        $known = Flow::query()->where('slug', $slug)->value('id');

        try {
            [$version, $line, $notes, $made, $settles] = DB::connection(config('plexus.connection'))->transaction(function () use ($known, $slug, $name, $settings, $graph, $knowledge, $skills, $note, $set, $evaluation, $notes, $holdsSettings, $carry, $author) {
                // The flow's row is held in share mode before any version's is written: an activation holds it for
                // update before it writes the flow's versions, so the two never deadlock (a moved layout writes this
                // version, and inserting a carried evaluation checks its foreign key against the flow's row). As the
                // transaction's first read of the flow, it also has every later read see the flow as it stands once
                // held; not so for a flow made by another after it was looked for above, which firstOrCreate() reads
                // first, nor when the host's own transaction read it before. Share mode lets a run of the flow be
                // stored meanwhile; a flow made here is this transaction's.
                $flow = $known === null ? null : Flow::query()->whereKey($known)->sharedLock()->first();
                if ($flow === null) {
                    // Settings belong to the installation: a file sets them only when it makes the flow, and so do its cases.
                    $flow = Flow::firstOrCreate(['slug' => $slug], ['name' => $name, 'settings' => $settings]);
                    if (! $flow->wasRecentlyCreated) {
                        Flow::query()->whereKey($flow->getKey())->sharedLock()->first();
                    }
                }
                if ($flow->wasRecentlyCreated && $set !== null) {
                    $flow->update(['cases' => $set->toArray(), 'cases_hash' => $set->hash()]);
                }

                // A flow that exists keeps its own; a file that holds others says they were not taken.
                if (! $flow->wasRecentlyCreated) {
                    if ($holdsSettings && self::differ($settings, $flow->settings ?? [])) {
                        $notes[] = "The flow {$slug} already exists here and keeps its own settings; the file's settings differ from them and were not taken.";
                    }
                    if ($set !== null && self::differ($set->toArray(), $flow->cases)) {
                        $notes[] = "The flow {$slug} already exists here and keeps its own cases; the file's cases differ from them and were not taken.";
                    }
                }

                $version = Version::draft($flow, $graph, $knowledge, $note, $author, $skills);

                // A version already passed here has its own evaluation; the carried one adds nothing, and an import that
                // does not carry says so of it, sending nobody to a console that would not store it either.
                $line = match (true) {
                    $evaluation === null => null,
                    ! $carry && $version->passed_at !== null => "The file's evaluation was not taken: the version is already passed here.",
                    ! $carry => "The file's evaluation was not taken: an import in the browser never carries one. Use plexus:import to carry it.",
                    $version->passed_at !== null => 'The version is already passed here, so the carried evaluation was not stored.',
                    default => $this->carry($evaluation, $flow->fresh(), $version),
                };
                // A carried evaluation that was stored and counts: the version is marked by it once this transaction has committed.
                $settles = $evaluation !== null && $carry && $version->passed_at === null && $line === null;

                return [$version, $line, $notes, $flow->wasRecentlyCreated, $settles];
            });
        } catch (HostRefusedSettings $refused) {
            // A check that let the validation through and refuses the flow's save: the import is refused as there.
            throw new InvalidGraph(array_map(fn (string $sentence) => "flow.settings: {$sentence}", $refused->problems()));
        }

        if ($settles) {
            $version->reconcile();
        }

        return [$version, $line, $notes, $made];
    }

    /** Whether two documents differ as the hash reads them: keys sorted at every level, lists in their order. What cannot be written so differs. */
    private static function differ(mixed $file, mixed $stored): bool
    {
        if (! is_array($file) || ! is_array($stored)) {
            return true;
        }

        try {
            return Canonical::json($file) !== Canonical::json($stored);
        } catch (\JsonException) {
            return true;
        }
    }

    /**
     * The flow file of a version. Its empty objects stay objects when it is written as JSON, so the array holds a
     * \stdClass there: in the graph (a node's empty config), in the knowledge, in the settings' empty maps and in the
     * cases' empty `judge.options` and empty `earlier` entries.
     */
    public function export(Version $version): array
    {
        $positions = $version->positions();
        $nodes = array_map(fn (array $node) => [
            'id' => $node['id'],
            'type' => $node['type'],
            'config' => $node['config'] === [] ? new \stdClass : $node['config'],
        ] + (isset($positions[$node['id']]) ? ['position' => $positions[$node['id']]] : []), $version->graph['nodes']);

        $cases = $version->flow->cases;
        $evaluation = $this->carriedEvaluation($version);
        $skills = is_array($version->skills) ? $version->skills : [];

        return [
            'plexus' => 1,
            'flow' => [
                'slug' => $version->flow->slug,
                'name' => $version->flow->name,
                'settings' => Settings::written($version->flow->settings),
            ],
            'version' => [
                'note' => $version->note,
                'graph' => ['schema' => $version->graph['schema'], 'nodes' => $nodes, 'edges' => $version->graph['edges']],
                'knowledge' => $version->knowledge === [] ? new \stdClass : $version->knowledge,
            ] + ($skills === [] ? [] : ['skills' => $skills]),
            'cases' => $cases === null ? null : CaseSet::written($cases),
            'evaluation' => $evaluation,
            'hash' => self::hash($version->graph, $version->knowledge, $cases, $evaluation, $skills),
        ];
    }

    /**
     * The evaluation that speaks for this version, without its outputs, its run ids or its threads: its latest
     * counting evaluation when that passed ({@see Evaluation::latestCounting()}), and nothing otherwise. A pass
     * that a later failure took back is not carried, so no file can bring it back.
     */
    private function carriedEvaluation(Version $version): ?array
    {
        $evaluation = Evaluation::latestCounting($version);
        if ($evaluation === null || $evaluation->status !== 'passed') {
            return null;
        }

        $results = [];
        foreach ($evaluation->results()->orderBy('id')->get() as $result) {
            $carried = [
                'case_id' => $result->case_id,
                'group' => $result->group,
                'run' => $result->run_index,
                'result' => $result->result,
                'checks_passed' => $result->checks_passed,
                'reasons' => [
                    'why' => $result->why,
                    'judge' => $result->judge === null ? null : array_intersect_key($result->judge, array_flip(['verdict', 'quote', 'why'])),
                ],
            ];
            if ($result->overruled_at !== null) {
                $carried['overruled'] = ['by' => $result->overruled_by, 'at' => $result->overruled_at->toIso8601String(), 'note' => $result->overrule_note];
            }
            $results[] = $carried;
        }

        return [
            'version_hash' => $evaluation->version_hash,
            'cases_hash' => $evaluation->cases_hash,
            'gate' => $evaluation->gate,
            'runs' => $evaluation->runs,
            'cost_usd' => (string) $evaluation->cost_usd,
            'cost_partial' => $evaluation->cost_partial,
            'finished_at' => ($evaluation->finished_at ?? $evaluation->started_at)->toIso8601String(),
            'results' => $results,
        ];
    }

    /**
     * Makes a carried evaluation count here, or says why it does not. Nothing in the file is believed: the gate is
     * computed again from the carried results and the cases stored here, and the one rule that marks a version
     * passed decides. A carried time well in the future is refused, one a little ahead is stored as now, and a pass
     * is refused when a counting failure held here is of the same second or later. When it does not count, no row is left behind and the version stays a
     * draft.
     */
    private function carry(array $carried, Flow $flow, Version $version): ?string
    {
        $no = fn (string $why) => "The carried evaluation does not count: {$why}.";

        [$set, $problems] = $flow->caseSetOrProblems($this->registry);
        if ($problems !== null) {
            throw new InvalidCases($problems);
        }
        // The shape first (without the cases), so the hashes can be read; the record against the cases after them.
        $malformed = $this->malformed($carried, null);
        if ($malformed !== null) {
            return $no("it is not shaped as an evaluation here ({$malformed})");
        }
        if ($carried['version_hash'] !== $version->hash) {
            return $no("a component's version differs here, so this is not the version that was evaluated");
        }
        if ($set === null || $carried['cases_hash'] !== $flow->cases_hash) {
            return $no("the cases it played are not this flow's cases");
        }
        $malformed = $this->malformed($carried, $set);
        if ($malformed !== null) {
            return $no("it is not a whole record of the cases here ({$malformed})");
        }

        $when = isset($carried['finished_at']) ? self::time($carried['finished_at']) : now();
        // A clock a little ahead elsewhere is forgiven; a time well ahead would outrank every evaluation played here.
        if ($when->greaterThan(now()->addSeconds(60))) {
            return $no('its finished_at is in the future');
        }
        // Forgiven, not believed: stored as now, so a carried pass never ends after a failure played here later.
        if ($when->greaterThan(now())) {
            $when = now();
        }
        // A failure here of the same second or later is the latest word on the version, and a tie goes against the pass.
        // Each is judged under the set read above: read again, a check that throws only some of the time could skip it.
        $failed = Evaluation::where('version_id', $version->getKey())->where('status', 'failed')
            ->where('finished_at', '>=', $when->copy()->startOfSecond())
            ->orderByDesc('finished_at')->orderByDesc('id')->get()
            ->first(fn (Evaluation $evaluation) => $evaluation->countsUnder($version, $flow, $set));
        if ($failed !== null) {
            return $no("this installation holds a later failed evaluation of the version (#{$failed->getKey()})");
        }

        $evaluation = Evaluation::create([
            'flow_id' => $flow->getKey(),
            'version_id' => $version->getKey(),
            'version_hash' => $carried['version_hash'],
            'cases_hash' => $carried['cases_hash'],
            'status' => 'failed',
            'runs' => $carried['runs'],
            'cost_usd' => (float) ($carried['cost_usd'] ?? 0),
            // A file from before the flag says nothing of prices: read as whole, as it was then.
            'cost_partial' => $carried['cost_partial'] ?? false,
            'imported' => true,
            'started_at' => $when,
            'finished_at' => $when,
        ]);
        foreach ($carried['results'] as $result) {
            $evaluation->results()->create([
                'case_id' => $result['case_id'],
                'group' => $result['group'],
                'run_index' => $result['run'],
                'result' => $result['result'],
                'why' => $result['reasons']['why'] ?? null,
                'judge' => $result['reasons']['judge'] ?? null,
                'checks_passed' => $result['checks_passed'],
                'overruled_at' => isset($result['overruled']) ? self::time($result['overruled']['at']) : null,
                'overruled_by' => $result['overruled']['by'] ?? null,
                'overrule_note' => $result['overruled']['note'] ?? null,
            ]);
        }

        $gate = $evaluation->regate($set);
        if (! $gate['passed']) {
            self::discard($evaluation);

            return $no('its gate does not pass when recomputed from its results here');
        }

        $evaluation->update(['status' => 'passed', 'gate' => $gate]);
        $why = $evaluation->whyNotCounted($version);
        if ($why !== null) {
            self::discard($evaluation);

            return $no($why);
        }

        // It counts, and no failure here is later: the import settles the version once its transaction has committed
        // (importWith()), so the mark is read from every evaluation stored, its own among them.
        return null;
    }

    /**
     * What is wrong with a carried evaluation, or null when it is a whole, sound record of the case set here: every
     * case with exactly the runs 1..runs, each result in its case's group, an overrule only where one is allowed.
     */
    private function malformed(array $carried, ?CaseSet $set): ?string
    {
        if (! is_string($carried['version_hash'] ?? null) || ! is_string($carried['cases_hash'] ?? null)) {
            return 'its hashes are missing';
        }
        if (! is_int($carried['runs'] ?? null) || $carried['runs'] < 1) {
            return 'its runs are not a whole number';
        }
        if (isset($carried['finished_at'])) {
            if (! is_string($carried['finished_at']) || ! self::parses($carried['finished_at'])) {
                return 'its finished_at is not a time';
            }
        }
        $cost = $carried['cost_usd'] ?? null;
        if ($cost !== null && (! is_numeric($cost) || ! is_finite((float) $cost) || $cost < 0 || (float) $cost > 999999.999999)) {
            return 'its cost_usd is not a number from 0 to 999999.999999';
        }
        if (isset($carried['cost_partial']) && ! is_bool($carried['cost_partial'])) {
            return 'its cost_partial is not true or false';
        }
        if (! is_array($carried['results'] ?? null) || ! array_is_list($carried['results'])) {
            return 'its results are not a list';
        }

        $groups = [];
        foreach ($set?->cases() ?? [] as $case) {
            $groups[$case['id']] = $case['group'];
        }

        $seen = [];
        foreach ($carried['results'] as $result) {
            if (! is_array($result)
                || ! is_string($result['case_id'] ?? null) || ! is_string($result['group'] ?? null)
                || ! is_int($result['run'] ?? null) || $result['run'] < 1
                || ! in_array($result['result'] ?? null, ['pass', 'warn', 'fail', 'error'], true)
                || ! is_bool($result['checks_passed'] ?? null)) {
                return 'a result is malformed';
            }
            $reasons = $result['reasons'] ?? [];
            if (! is_array($reasons) || (isset($reasons['why']) && ! is_string($reasons['why']))
                || (isset($reasons['judge']) && ! is_array($reasons['judge']))) {
                return 'a result has reasons that are not as an export writes them';
            }
            if (isset($result['overruled'])) {
                $over = $result['overruled'];
                // As plexus:overrule requires: a miss by the judge's flag alone, with who, when and why.
                if (! in_array($result['result'], ['warn', 'fail'], true) || $result['checks_passed'] !== true) {
                    return 'a result is overruled that plexus:overrule would refuse to overrule';
                }
                if (! is_array($over) || ! is_string($over['by'] ?? null) || trim($over['by']) === ''
                    || ! is_string($over['note'] ?? null) || trim($over['note']) === ''
                    || ! is_string($over['at'] ?? null) || ! self::parses($over['at'])) {
                    return 'an overrule lacks its who, its when or its note';
                }
            }
            if ($set !== null) {
                if (! array_key_exists($result['case_id'], $groups)) {
                    return "a result is of an unknown case, {$result['case_id']}";
                }
                if ($groups[$result['case_id']] !== $result['group']) {
                    return "{$result['case_id']} is in another group here than the result says";
                }
            }
            if (isset($seen[$result['case_id']][$result['run']])) {
                return "{$result['case_id']} run {$result['run']} is there twice";
            }
            $seen[$result['case_id']][$result['run']] = true;
        }

        if ($set !== null) {
            // The whole record: cases x runs results, each case holding exactly the runs 1..runs. The count comes
            // first and nothing is built from the file's own number of runs: it may be anything.
            $runs = $carried['runs'];
            if (count($carried['results']) !== count($groups) * $runs) {
                return 'the record is incomplete: it does not hold the cases x runs results the set asks for';
            }
            foreach ($groups as $id => $group) {
                $held = array_keys($seen[$id] ?? []);
                sort($held);
                foreach ($held as $position => $run) {
                    if ($run !== $position + 1) {
                        return "the record is incomplete: {$id} does not hold exactly runs 1 to {$runs}";
                    }
                }
                if (count($held) !== $runs) {
                    return "the record is incomplete: {$id} does not hold exactly runs 1 to {$runs}";
                }
            }
        }

        return null;
    }

    /** The results first, by hand: a database may have no cascading foreign key. */
    private static function discard(Evaluation $evaluation): void
    {
        $evaluation->results()->delete();
        $evaluation->delete();
    }

    /**
     * Whether a carried time is an ISO 8601 date-time, as an export writes it: a date, a time and an offset, and
     * a date that exists. Anything a parser would also take ("tomorrow", a date alone) is not one, and neither is a
     * time a timestamp column cannot hold: MySQL's and MariaDB's hold 1970-01-01 00:00:01 to 2038-01-19 03:14:07
     * UTC, and a time outside is named as malformed here rather than raised by the database.
     */
    private static function parses(string $time): bool
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:?\d{2})$/D', $time, $parts) !== 1) {
            return false;
        }
        try {
            $parsed = Carbon::parse($time);
        } catch (\Throwable) {
            return false;
        }

        // An impossible date (the 30th of February) would roll over into another; it is refused instead.
        return $parsed->format('Y-m-d') === $parts[1]
            && $parsed->getTimestamp() >= 1 && $parsed->getTimestamp() <= 2147483647;
    }

    /** A carried time in the application's own zone, the zone every other time is stored in. */
    private static function time(string $time): Carbon
    {
        return Carbon::parse($time)->setTimezone(config('app.timezone'));
    }

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }

    /**
     * Documents given in the file are kept as they are (an export names its source but carries what it held);
     * a source alone is read once, here, so the version holds the words it will be run with. An entry that holds the
     * key `library` (true, and no source beside it) is the library's: its documents when it carries them, as any
     * carried base's, and the library's own when it carries none. An entry without the key never reaches the library.
     *
     * @param  list<string>  $problems
     * @return array<string, array>
     */
    private function knowledge(mixed $entries, array &$problems): array
    {
        if (! is_array($entries) || ($entries !== [] && array_is_list($entries))) {
            $problems[] = 'version.knowledge must be an object';

            return [];
        }

        // Made when an entry first asks for it: a file that never does never constructs it.
        $library = null;
        $resolved = [];
        foreach ($entries as $key => $entry) {
            $name = (string) $key;
            if (! is_array($entry) || ($entry['driver'] ?? null) !== 'in_context') {
                $problems[] = "knowledge \"{$name}\": driver must be in_context";

                continue;
            }

            // The key is asked of an entry that holds it and of no other, so a file without it never reaches the library.
            $asks = array_key_exists('library', $entry);
            if ($asks && $entry['library'] !== true) {
                $problems[] = "knowledge \"{$name}\": library must be true";

                continue;
            }
            if ($asks && array_key_exists('source', $entry)) {
                $problems[] = "knowledge \"{$name}\" names a source and the library: a base is one or the other";

                continue;
            }

            $source = $entry['source'] ?? null;
            if (array_key_exists('documents', $entry)) {
                $documents = $entry['documents'];
            } elseif ($asks) {
                $documents = ($library ??= new KnowledgeLibrary)->documents($name);
                if ($documents === null) {
                    $problems[] = "knowledge \"{$name}\": the library has no documents under that name";

                    continue;
                }
            } elseif (is_string($source) && $source !== '') {
                if (! $this->registry->hasSource($source)) {
                    $problems[] = "knowledge \"{$name}\": source \"{$source}\" is not registered";

                    continue;
                }
                try {
                    $documents = $this->registry->documents($source);
                } catch (\Throwable $error) {
                    $problems[] = "knowledge \"{$name}\": source \"{$source}\" failed: {$error->getMessage()}";

                    continue;
                }
            } else {
                $problems[] = "knowledge \"{$name}\" needs documents or a source";

                continue;
            }

            if (! Sources::areDocuments($documents)) {
                $problems[] = "knowledge \"{$name}\": documents must be a list of objects with a string name and text";

                continue;
            }
            $resolved[$name] = ['documents' => $documents] + $entry;
        }

        return $resolved;
    }

    /**
     * The copies a file carries under `version.skills`, as given: each a sound `{description, instructions, tools}`
     * under a name of the rule ({@see Version::copyProblems()}), since a copy enters the hash.
     *
     * @param  list<string>  $problems
     * @param  list<string>|null  $given  set to every name the file carries, sound or not; null when it carries no object
     * @return array<string, array> the sound copies
     */
    private function carriedSkills(mixed $entries, array &$problems, ?array &$given): array
    {
        if (! is_array($entries) || ($entries !== [] && array_is_list($entries))) {
            $problems[] = 'version.skills must be an object';
            $given = null;

            return [];
        }

        $carried = [];
        $given = [];
        foreach ($entries as $name => $copy) {
            $given[] = (string) $name;
            $wrong = Version::copyProblems($name, $copy);
            if ($wrong === []) {
                $carried[$name] = $copy;
            } else {
                array_push($problems, ...$wrong);
            }
        }

        return $carried;
    }

    /**
     * The skills the version will hold: the copies the file carries, never replaced, and for each name a node lists
     * that the file does not carry, the library's, read once ({@see Version::copiesFor()}). A carried skill no agent
     * names, one in neither place, and what {@see Version::heldSkillProblems()} answers of a held skill are problems,
     * each said as a node's unknown knowledge is. A graph that names no skill never reads the library.
     *
     * @param  array<string, array>  $carried  the sound copies the file carries
     * @param  list<string>  $given  every name the file carries, sound or not: none of them is looked for in the library
     * @param  list<string>  $problems
     * @return array<string, array>
     */
    private function skills(array $nodes, array $carried, array $given, array &$problems): array
    {
        $named = Version::skillsNamed($nodes);
        foreach ($given as $name) {
            if (! in_array($name, $named, true)) {
                $problems[] = "skill \"{$name}\" is carried and no agent names it.";
            }
        }

        $missing = array_values(array_diff($named, $given));
        $found = Version::copiesFor(self::naming($nodes, $missing), app(Library::class));
        $skills = $carried + $found['skills'];

        $unknown = $found['problems'];
        foreach (Version::heldSkillProblems($nodes, $carried) as $id => $list) {
            foreach ($list as $problem) {
                $unknown[$id][] = $problem;
            }
        }
        foreach ($unknown as $id => $list) {
            foreach ($list as $problem) {
                $problems[] = "{$id}: {$problem}";
            }
        }

        return $skills;
    }

    /** The nodes with each agent's skills narrowed to the names given, so the library is asked for those alone. */
    private static function naming(array $nodes, array $names): array
    {
        return array_map(function ($node) use ($names) {
            // Only a node that names skills by the rule: any other names none, and must stay naming none.
            if (Version::skillsNamed([$node]) !== []) {
                $node['config']['skills'] = array_values(array_filter($node['config']['skills'], fn ($name) => in_array($name, $names, true)));
            }

            return $node;
        }, $nodes);
    }
}
