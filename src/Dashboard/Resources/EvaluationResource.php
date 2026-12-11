<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\EvaluationComparison;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Evaluation\PlayMark;
use NeuroMomentum\Plexus\Evaluation\PlayResult;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Registry;

/**
 * An evaluation as the dashboard shows it: what is stored, read and never written. Stored values are read as
 * they come, tolerantly: a gate, a judge's opinion or a flow's cases may lack keys or be of another shape.
 */
final class EvaluationResource
{
    /** The most evaluations the chooser offers: the latest. */
    private const OTHERS = 100;

    /** The most overrules a version's evaluation lists; the count beside them is of them all. */
    private const OVERRULES = 50;

    /**
     * A list that has asked which of its running evaluations are abandoned, in one query ({@see self::abandonedOf()}),
     * says so for each; otherwise it is asked here, of a running evaluation alone.
     *
     * @return array<string, mixed>
     */
    public function summary(Evaluation $evaluation, ?bool $abandoned = null): array
    {
        $flow = $evaluation->flow;
        $version = $evaluation->version;

        return [
            'id' => $evaluation->getKey(),
            'status' => $evaluation->status,
            'flow' => ['slug' => $flow->slug, 'name' => $flow->name],
            'version' => ['id' => $version->getKey(), 'number' => $version->number, 'hash' => $version->hash],
            'runs' => $evaluation->runs,
            // A list loads the counts with the evaluations ({@see self::counts()}); one evaluation asks for them.
            'results' => $evaluation->getAttribute('results_count') ?? $evaluation->results()->count(),
            'overruled' => $evaluation->getAttribute('overruled_count') ?? $evaluation->overruled(),
            'cost_usd' => $evaluation->cost_usd,
            'cost_partial' => (bool) $evaluation->cost_partial,
            'imported' => (bool) $evaluation->imported,
            'started_at' => self::date($evaluation->started_at),
            'finished_at' => self::date($evaluation->finished_at),
            'gate' => $this->gate($evaluation->gate),
            'limit_usd' => $evaluation->limit_usd === null ? null : self::cents($evaluation->limit_usd),
            'ended_because' => $evaluation->ended_because,
            // Read, never closed: a reading writes nothing, and the next start or replay closes it.
            'abandoned' => $evaluation->status === EvaluationStatus::RUNNING && ($abandoned ?? $evaluation->isAbandoned()),
        ];
    }

    /**
     * The counts a summary reads, for a query of evaluations to load with them (`withCount`), so a list asks for them in
     * its own query and not once a row: the plays, and those overruled now.
     *
     * @return array<int|string, mixed>
     */
    public static function counts(): array
    {
        return ['results', 'results as overruled_count' => fn (Builder $results) => $results->whereNotNull('overruled_at')];
    }

    /**
     * The overrules that stand on each of these evaluations, in one query whatever their number: how many, and the first
     * fifty in the order case, run, as {@see Evaluation::overrules()} gives them (the case ids compared here, not by the
     * database's collation), each with its date as the resources write dates.
     *
     * @param  list<int>  $ids
     * @return array<int, array{overruled: int, overrules: list<array{case_id: string, run_index: int, by: ?string, at: ?string, note: ?string}>}>
     */
    public static function overrulesOf(array $ids): array
    {
        $found = array_fill_keys($ids, ['overruled' => 0, 'overrules' => []]);
        if ($ids === []) {
            return $found;
        }

        $rows = EvaluationResult::inPlayOrder(EvaluationResult::query()->whereIn('evaluation_id', $ids)->whereNotNull('overruled_at')
            ->get(['evaluation_id', 'case_id', 'run_index', 'overruled_by', 'overruled_at', 'overrule_note']));

        foreach ($rows->groupBy('evaluation_id') as $id => $overrules) {
            $found[(int) $id] = [
                'overruled' => $overrules->count(),
                // The date written as the resources write dates, in its place among the keys.
                'overrules' => $overrules->take(self::OVERRULES)
                    ->map(fn (EvaluationResult $result) => [...$result->overrule(), 'at' => self::date($result->overruled_at)])->values()->all(),
            ];
        }

        return $found;
    }

    /**
     * How many plays are overruled now on each of these evaluations, in one query that reads no note: what a summary
     * says, where who overruled and why are not said.
     *
     * @param  list<int>  $ids
     * @return array<int, int>
     */
    public static function overruledOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $counts = EvaluationResult::query()->whereIn('evaluation_id', $ids)->whereNotNull('overruled_at')
            ->groupBy('evaluation_id')->selectRaw('evaluation_id, count(*) as overruled')->toBase()->pluck('overruled', 'evaluation_id');

        return array_replace(array_fill_keys($ids, 0), $counts->map(fn ($count) => (int) $count)->all());
    }

    /**
     * How many plays the stored comparison counted as overruled on each side, `with` the evaluation it was made with and
     * `own` this one, as of the moment the comparison was drawn: its `drawn_at` (the end of the evaluation, or the last
     * overrule or withdrawal of one of its plays), and the finish of a row stored before that key was kept. An overrule
     * made by then counts and a withdrawal made by then is out (a withdrawn one is read from the play's history). One query; null when there is no stored comparison with an evaluation to read, or no finish.
     *
     * @return array{with: int, own: int}|null
     */
    private static function comparedOverruled(Evaluation $evaluation): ?array
    {
        $compared = $evaluation->compared;
        $with = is_array($compared) ? ($compared['with'] ?? null) : null;
        $drawn = is_array($compared) && is_string($compared['drawn_at'] ?? null) ? self::parsed($compared['drawn_at']) : null;
        $moment = $drawn ?? self::moment($evaluation, 'finished_at');
        if (! is_int($with) || $moment === null) {
            return null;
        }

        $rows = EvaluationResult::query()->whereIn('evaluation_id', [$with, $evaluation->getKey()])
            ->where(fn (Builder $rows) => $rows->whereNotNull('overruled_at')->orWhereNotNull('overrule_history'))
            ->get(['evaluation_id', 'overruled_at', 'overrule_history']);

        $stood = fn (EvaluationResult $row) => ($row->overruled_at !== null && $row->overruled_at <= $moment)
            || self::stoodIn($row->overrule_history, $moment);

        return [
            'with' => $rows->filter(fn (EvaluationResult $row) => (int) $row->evaluation_id === $with && $stood($row))->count(),
            'own' => $rows->filter(fn (EvaluationResult $row) => (int) $row->evaluation_id === (int) $evaluation->getKey() && $stood($row))->count(),
        ];
    }

    private static function parsed(string $at): ?CarbonInterface
    {
        try {
            return Carbon::parse($at);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Whether a withdrawn overrule of the play's history stood at that moment: made by then and withdrawn after it. */
    private static function stoodIn(mixed $history, CarbonInterface $moment): bool
    {
        foreach (self::history($history) as $entry) {
            try {
                $at = $entry['at'] === null ? null : Carbon::parse($entry['at']);
                $withdrawn = $entry['withdrawn_at'] === null ? null : Carbon::parse($entry['withdrawn_at']);
            } catch (\Throwable) {
                continue;
            }
            if ($at !== null && $withdrawn !== null && $at <= $moment && $withdrawn > $moment) {
                return true;
            }
        }

        return false;
    }

    /**
     * Which of these evaluations are running and abandoned, by id, in one query; none when no one of them is running.
     *
     * @param  iterable<Evaluation>  $evaluations
     * @return array<int, true>
     */
    public static function abandonedOf(iterable $evaluations): array
    {
        $running = [];
        foreach ($evaluations as $evaluation) {
            if ($evaluation->status === EvaluationStatus::RUNNING) {
                $running[] = $evaluation->getKey();
            }
        }

        return $running === [] ? [] : array_fill_keys(Evaluation::query()->whereKey($running)->abandoned()->pluck('id')->map(fn ($id) => (int) $id)->all(), true);
    }

    /** A decimal string of USD as two decimals, rounded to the cent. */
    public static function cents(string $usd): string
    {
        return number_format((float) $usd, 2, '.', '');
    }

    /**
     * The summary and every case played, worst first, in the one query that loads the results: no case asks for
     * anything of its own.
     *
     * $request is the one whose reader `can` speaks of: the current request when none is given.
     *
     * @return array<string, mixed>
     */
    public function detail(Evaluation $evaluation, ?Request $request = null): array
    {
        $results = $evaluation->results()
            ->select(['id', 'case_id', 'group', 'run_index', 'result', 'checks_passed', 'overruled_at', 'judge'])
            ->orderBy('id')->get();

        $judgeMicros = 0;
        $judgeModel = null;
        foreach ($results as $result) {
            $judge = $this->judge($result->judge);
            $judgeModel ??= is_string($judge['model'] ?? null) && $judge['model'] !== '' ? $judge['model'] : null;
            $judgeMicros += self::micros($judge['cost_usd'] ?? null);
        }
        // An imported evaluation may carry a total smaller than the judge's share: the flow's is then none.
        $flowMicros = max(0, self::micros($evaluation->cost_usd) - $judgeMicros);
        // Computed here, never stored.
        $before = self::before($evaluation);
        $due = self::due($evaluation);
        $summary = $this->summary($evaluation);

        return $summary + [
            'version_hash' => $evaluation->version_hash,
            'cases_hash' => $evaluation->cases_hash,
            'cases_current' => self::casesCurrent($evaluation),
            'judge_model' => $judgeModel,
            'flow_cost_usd' => self::dollars($flowMicros),
            'judge_cost_usd' => self::dollars($judgeMicros),
            'compared' => $evaluation->compared,
            'compared_overruled' => self::comparedOverruled($evaluation),
            'due' => $due,
            'missing' => $due === null ? null : self::missing($evaluation, $results->all()),
            // Of a pass with overrules, whether it would have passed without them; null for any other, and while the
            // flow's cases do not read here (a check they use throwing among the reasons), as there is no set to weigh by.
            'stands_without_overrules' => $evaluation->status === EvaluationStatus::PASSED && $summary['overruled'] > 0
                && $evaluation->flow !== null && (new StoredCases(app(Registry::class)))->readable($evaluation->flow)
                ? $evaluation->standsWithoutOverrules($evaluation->flow) : null,
            'against' => $before === null ? null : EvaluationComparison::between($before, $evaluation),
            'others' => $this->others($evaluation, $before),
            'cases' => $this->cases($results->all()),
            'can' => [
                'evaluate' => Abilities::allows($request ?? request(), 'evaluatePlexus'),
                'overrule' => Abilities::allows($request ?? request(), 'overrulePlexusJudge'),
            ],
        ];
    }

    private static function ended(Evaluation $evaluation): bool
    {
        return in_array($evaluation->status, EvaluationStatus::JUDGED, true);
    }

    /**
     * The plays the evaluation is to hold: its runs a case, for each case of the flow's stored set, while that set
     * is the one being played. Read from the stored JSON as it is: null for anything that is not a list of cases or
     * a positive number of runs.
     */
    private static function due(Evaluation $evaluation): ?int
    {
        $stored = $evaluation->flow?->cases;
        $cases = is_array($stored) ? ($stored['cases'] ?? null) : null;

        if (self::casesCurrent($evaluation) !== true || ! is_array($cases) || ! array_is_list($cases)) {
            return null;
        }

        return is_int($evaluation->runs) && $evaluation->runs > 0 ? $evaluation->runs * count($cases) : null;
    }

    /**
     * The plays of the due that have no result that stands, an error counting as none: what a replay would play,
     * counted from the results already loaded and the stored cases {@see self::due()} has read as a list.
     *
     * @param  list<EvaluationResult>  $results
     */
    private static function missing(Evaluation $evaluation, array $results): int
    {
        $standing = [];
        foreach ($results as $result) {
            if ($result->result !== PlayResult::ERROR) {
                $standing[$result->case_id."\0".$result->run_index] = true;
            }
        }

        $missing = 0;
        foreach ($evaluation->flow->cases['cases'] as $case) {
            $id = is_array($case) ? ($case['id'] ?? null) : null;
            for ($index = 1; $index <= $evaluation->runs; $index++) {
                if (! is_string($id) || ! isset($standing[$id."\0".$index])) {
                    $missing++;
                }
            }
        }

        return $missing;
    }

    /**
     * The evaluation to set this one against when none is named, once it has ended: while it runs, or if it closed
     * as an error, there is nothing to compare yet.
     */
    private static function before(Evaluation $evaluation): ?Evaluation
    {
        return self::ended($evaluation) ? EvaluationComparison::before($evaluation) : null;
    }

    /**
     * The flow's other evaluations that ended passed or failed, newest first, for the page's chooser: the hundred
     * latest, and the one compared with when it is older than they are, last. A finish that cannot be read is none.
     *
     * @return list<array<string, mixed>>
     */
    private function others(Evaluation $evaluation, ?Evaluation $before): array
    {
        $others = Evaluation::query()
            ->with('version:id,number')
            ->select(['id', 'version_id', 'status', 'finished_at'])
            ->where('flow_id', $evaluation->flow_id)
            ->whereIn('status', EvaluationStatus::JUDGED)
            ->whereNotNull('finished_at')
            ->where('id', '!=', $evaluation->getKey())
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->limit(self::OTHERS)
            ->get();

        if ($before !== null && ! $others->contains(fn (Evaluation $other) => $other->is($before))) {
            $others->push($before);
        }

        return $others->map(fn (Evaluation $other) => [
            'id' => $other->getKey(),
            'version' => ['number' => $other->version?->number],
            'status' => $other->status,
            'finished_at' => self::date(self::moment($other, 'finished_at')),
        ])->values()->all();
    }

    /** @return array<string, mixed> */
    public function result(EvaluationResult $result): array
    {
        $evaluation = $result->evaluation;
        // The column is nulled when a run is pruned; one that is gone all the same is no run to link to.
        $run = $result->plexus_run_id === null ? null : Run::query()->select(['id', 'thread_id'])
            ->withExists(['steps as called_model' => fn (Builder $steps) => $steps->whereNotNull('model')])
            ->find($result->plexus_run_id);

        return [
            'id' => $result->getKey(),
            'evaluation_id' => $result->evaluation_id,
            'case_id' => $result->case_id,
            'group' => $result->group,
            'run_index' => $result->run_index,
            'result' => $result->result,
            'mark' => self::mark($result),
            'why' => $result->why,
            'fixed' => (bool) $result->fixed,
            'checks_passed' => (bool) $result->checks_passed,
            'output' => $result->output,
            'judge' => $this->judge($result->judge),
            'run_id' => $run?->getKey(),
            // Asked in the run's own query: whether any of its steps called a model; null when the run is gone.
            'called_model' => $run === null ? null : (bool) $run->getAttribute('called_model'),
            // The runs of the play's own thread, found through its last turn's run, in order: the interface pairs them with turns.
            'runs' => $run?->thread_id === null ? [] : RunResource::ofThread($run->thread_id),
            'overruled' => $result->overruled_at === null ? null : [
                'by' => $result->overruled_by,
                'at' => self::date($result->overruled_at),
                'note' => $result->overrule_note,
            ],
            'overrule_history' => self::history($result->overrule_history),
            'turns' => $this->turns($evaluation->flow?->cases, $result->case_id),
            'cases_current' => self::casesCurrent($evaluation),
        ];
    }

    /**
     * The overrules of a play that were withdrawn, oldest first, as stored: anything that is not a list of entries is
     * none, and an entry's key that is missing or not a string is null.
     *
     * @return list<array{by: ?string, at: ?string, note: ?string, withdrawn_by: ?string, withdrawn_at: ?string}>
     */
    private static function history(mixed $stored): array
    {
        if (! is_array($stored) || ! array_is_list($stored) || array_filter($stored, fn ($entry) => ! is_array($entry)) !== []) {
            return [];
        }

        $text = fn (array $entry, string $key) => is_string($entry[$key] ?? null) ? $entry[$key] : null;

        return array_map(fn (array $entry) => [
            'by' => $text($entry, 'by'),
            'at' => $text($entry, 'at'),
            'note' => $text($entry, 'note'),
            'withdrawn_by' => $text($entry, 'withdrawn_by'),
            'withdrawn_at' => $text($entry, 'withdrawn_at'),
        ], $stored);
    }

    /**
     * Whether the case set played is the flow's now, so turns read from the flow's cases are what was asked: null
     * when either hash is not known.
     */
    private static function casesCurrent(Evaluation $evaluation): ?bool
    {
        $played = $evaluation->cases_hash;
        $now = $evaluation->flow?->cases_hash;

        return is_string($played) && is_string($now) ? $played === $now : null;
    }

    public static function date(?CarbonInterface $date): ?string
    {
        return $date?->copy()->utc()->toIso8601String();
    }

    /**
     * A date of an evaluation, or null when the stored value cannot be read as one: a row written by hand must not
     * fail the page of every evaluation of its flow. The cast is read as it is; only its refusal is caught.
     */
    public static function moment(Evaluation $evaluation, string $key): ?CarbonInterface
    {
        try {
            $value = $evaluation->getAttribute($key);
        } catch (\Throwable) {
            return null;
        }

        return $value instanceof CarbonInterface ? $value : null;
    }

    /**
     * The groups as a list, those not ok first, then by name (as text: "10" before "9"): an object has no order a
     * reader can rely on. Every key is read tolerantly, a missing one as nothing. Public so a gate that is not stored (a
     * foresight's) is shaped as a stored one is.
     *
     * @return array<string, mixed>|null
     */
    public function gate(mixed $gate): ?array
    {
        if (! is_array($gate)) {
            return null;
        }

        $groups = [];
        $stored = $gate['groups'] ?? [];
        foreach (is_array($stored) ? $stored : [] as $name => $group) {
            if (! is_array($group)) {
                continue;
            }
            $groups[] = [
                'name' => (string) $name,
                'kind' => is_string($group['kind'] ?? null) ? $group['kind'] : null,
                'passed' => self::number($group['passed'] ?? null),
                'total' => self::number($group['total'] ?? null),
                'rate' => self::number($group['rate'] ?? null),
                'threshold' => self::number($group['threshold'] ?? null),
                'ok' => ($group['ok'] ?? false) === true,
            ];
        }
        usort($groups, fn (array $a, array $b) => $a['ok'] <=> $b['ok'] ?: strcmp($a['name'], $b['name']));

        return [
            'passed' => ($gate['passed'] ?? false) === true,
            'errors' => is_int($gate['errors'] ?? null) ? $gate['errors'] : 0,
            'failed' => is_int($gate['failed'] ?? null) ? $gate['failed'] : 0,
            'groups' => $groups,
        ];
    }

    private static function number(mixed $value): int|float
    {
        return is_int($value) || is_float($value) ? $value : 0;
    }

    /**
     * What a miss stands for, by what decides it first: an overrule, a pass, an error, the judge's flag alone (the
     * checks passed), else the checks.
     */
    private static function mark(EvaluationResult $result): string
    {
        return match (true) {
            $result->overruled_at !== null => PlayMark::OVERRULED,
            $result->result === PlayResult::PASS => PlayMark::PASSED,
            $result->result === PlayResult::ERROR => PlayMark::ERROR,
            (bool) $result->checks_passed => PlayMark::JUDGE,
            default => PlayMark::CHECK,
        };
    }

    /**
     * The judge's opinion with the keys the page reads, each null when absent; null when none was asked.
     *
     * @return array{verdict: mixed, quote: mixed, why: mixed, model: mixed, cost_usd: mixed}|null
     */
    private function judge(mixed $stored): ?array
    {
        if (! is_array($stored)) {
            return null;
        }

        return [
            'verdict' => $stored['verdict'] ?? null,
            'quote' => $stored['quote'] ?? null,
            'why' => $stored['why'] ?? null,
            'model' => $stored['model'] ?? null,
            'cost_usd' => $stored['cost_usd'] ?? null,
        ];
    }

    /** Millionths of a dollar, so the sums are exact whatever the order. */
    private static function micros(mixed $dollars): int
    {
        return is_int($dollars) || is_float($dollars) || (is_string($dollars) && is_numeric($dollars))
            ? (int) round((float) $dollars * 1_000_000)
            : 0;
    }

    private static function dollars(int $micros): string
    {
        return sprintf('%d.%06d', intdiv($micros, 1_000_000), $micros % 1_000_000);
    }

    /**
     * Fewest passes first, then group, then case id; the plays of a case by run index.
     *
     * @param  list<EvaluationResult>  $results
     * @return list<array<string, mixed>>
     */
    private function cases(array $results): array
    {
        $byCase = [];
        foreach ($results as $result) {
            $byCase[(string) $result->case_id][] = $result;
        }

        $cases = [];
        foreach ($byCase as $id => $plays) {
            usort($plays, fn (EvaluationResult $a, EvaluationResult $b) => $a->run_index <=> $b->run_index);

            $cases[] = [
                'case_id' => (string) $id,
                'group' => $plays[0]->group,
                'passed' => count(array_filter($plays, fn (EvaluationResult $play) => $play->result === PlayResult::PASS || $play->overruled_at !== null)),
                'plays' => array_map(fn (EvaluationResult $play) => [
                    'result_id' => $play->getKey(),
                    'run_index' => $play->run_index,
                    'result' => $play->result,
                    'mark' => self::mark($play),
                    'overruled' => $play->overruled_at !== null,
                ], $plays),
            ];
        }

        usort($cases, fn (array $a, array $b) => $a['passed'] <=> $b['passed']
            ?: strcmp((string) $a['group'], (string) $b['group'])
            ?: strcmp($a['case_id'], $b['case_id']));

        return $cases;
    }

    /**
     * A case's turns as stored in the flow's cases, which are not validated: a case set this application cannot
     * run is still read. A turn that is a string is its text; one that is an object gives its text and the rest as
     * other input; anything else is left out. Null when the case is not there.
     *
     * @return list<array{text: string, other: array<string, mixed>}>|null
     */
    private function turns(mixed $stored, string $caseId): ?array
    {
        $cases = is_array($stored) ? ($stored['cases'] ?? null) : null;
        if (! is_array($cases) || ! array_is_list($cases)) {
            return null;
        }

        foreach ($cases as $case) {
            if (! is_array($case) || ($case['id'] ?? null) !== $caseId) {
                continue;
            }

            $turns = [];
            $given = $case['turns'] ?? null;
            foreach (is_array($given) ? $given : [] as $turn) {
                if (is_string($turn)) {
                    $turns[] = ['text' => $turn, 'other' => []];
                } elseif (is_array($turn)) {
                    $turns[] = [
                        'text' => is_string($turn['text'] ?? null) ? $turn['text'] : '',
                        'other' => array_diff_key($turn, ['text' => true]),
                    ];
                }
            }

            return $turns;
        }

        return null;
    }
}
