<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Carbon\CarbonImmutable;
use NeuroMomentum\Plexus\Http\ListParameters;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\RunStatus;

/**
 * A flow as the dashboard shows it. A read never writes, and what this application cannot run is told, not
 * thrown: cases that no longer validate here are counted from what is stored.
 */
final class FlowResource
{
    public function __construct(private readonly VersionResource $versions) {}

    /** The answer's reading of the flows' stored case sets, played once for all of its parts. */
    public function storedCases(): StoredCases
    {
        return $this->versions->storedCases();
    }

    /** The first day of the window of the unattended count: the UTC today, at its start, less six days. */
    public static function unattendedSince(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfDay()->subDays(6);
    }

    /**
     * The runs a schedule or a webhook asked for that did not end well, since the day, of each flow: one grouped
     * query for the whole list, none for no flow. The bound is the one the runs list applies for `from`, so a
     * card's number and the list its link opens are one.
     *
     * @param  list<int>  $flowIds
     * @return array<int, int> the count by flow id; a flow with none is absent
     */
    public function unattended(array $flowIds, CarbonImmutable $since): array
    {
        if ($flowIds === []) {
            return [];
        }

        return Run::query()
            ->whereIn('flow_id', $flowIds)->unattended()->unwell()
            ->where('started_at', '>=', ListParameters::edge($since, true))
            ->selectRaw('flow_id, count(*) as total')->groupBy('flow_id')
            ->toBase()->pluck('total', 'flow_id')
            ->map(fn ($count) => (int) $count)->all();
    }

    /**
     * @param  array{total: int, failed: int, waiting: int, by_trigger: object}|null  $runs  this flow's entry of runs(); read for this flow alone when null
     * @return array<string, mixed>
     */
    public function summary(Flow $flow, ?array $runs = null): array
    {
        $active = $flow->active_version_id === null ? null : $flow->activeVersion;
        $latest = $flow->versions()->orderByDesc('number')->first();
        $summary = $latest === null ? null : $this->versions->summary($latest);

        return [
            'slug' => $flow->slug,
            'name' => $flow->name,
            // What the active version's evaluation came to, read once: of the latest version, from its summary.
            'active_version' => $this->versions->active($active, $latest, $summary),
            'latest_version' => $summary,
            'versions' => $flow->versions()->count(),
            'runs' => $runs ?? $this->runs([$flow->getKey()])[$flow->getKey()],
            'time_limit' => $flow->setting('time_limit'),
            'budget' => $flow->setting('budget'),
            'cases' => $this->cases($flow),
            'last_evaluated' => $summary === null || $summary['latest_evaluation'] !== null ? null : $this->lastEvaluated($flow),
        ];
    }

    /**
     * The newest version that has an evaluation, with its latest one: two queries, whatever the number of versions
     * or evaluations. Null when the flow has never been evaluated, or that evaluation is gone by the second read.
     *
     * @return array{version: array{id: int, number: int, hash: string}, evaluation: array<string, mixed>}|null
     */
    private function lastEvaluated(Flow $flow): ?array
    {
        $version = $flow->versions()
            ->whereIn('id', Evaluation::query()->where('flow_id', $flow->getKey())->select('version_id'))
            ->orderByDesc('number')->first(['id', 'number', 'hash']);

        if ($version === null) {
            return null;
        }

        $evaluation = Evaluation::where('version_id', $version->getKey())->withCount(EvaluationResource::counts())->orderByDesc('id')->first();

        // Deleted between the two reads: there is nothing to name.
        if ($evaluation === null) {
            return null;
        }

        return [
            'version' => ['id' => $version->getKey(), 'number' => $version->number],
            'evaluation' => (new EvaluationResource)->summary(
                $evaluation->setRelation('flow', $flow)->setRelation('version', $version),
            ),
        ];
    }

    /**
     * The runs of each flow: one grouped query for the whole list, none for no flow. Where the index of `flow_id`,
     * `triggered_by` and `status` is there (the migration of 2026-12-10) the database answers it from that index and
     * reads no run row; until that migration has run it reads every run row those flows keep. A flow with no run is still
     * answered, with `by_trigger` an empty object so it serialises as one.
     *
     * @param  list<int>  $flowIds
     * @return array<int, array{total: int, failed: int, waiting: int, by_trigger: object}>
     */
    public function runs(array $flowIds): array
    {
        if ($flowIds === []) {
            return [];
        }

        $rows = Run::query()
            ->whereIn('flow_id', $flowIds)
            ->selectRaw('flow_id, triggered_by, count(*) as total, coalesce(sum(case when status = ? then 1 else 0 end), 0) as failed, coalesce(sum(case when status = ? then 1 else 0 end), 0) as waiting', [RunStatus::FAILED, RunStatus::WAITING])
            ->groupBy('flow_id', 'triggered_by')->orderBy('flow_id')->orderBy('triggered_by')
            ->toBase()->get();

        $runs = [];
        foreach ($flowIds as $id) {
            $runs[$id] = ['total' => 0, 'failed' => 0, 'waiting' => 0, 'by_trigger' => []];
        }

        foreach ($rows as $row) {
            $id = (int) $row->flow_id;
            $runs[$id]['total'] += (int) $row->total;
            $runs[$id]['failed'] += (int) $row->failed;
            $runs[$id]['waiting'] += (int) $row->waiting;
            $runs[$id]['by_trigger'][$row->triggered_by] = (int) $row->total;
        }

        foreach ($runs as $id => $entry) {
            $runs[$id]['by_trigger'] = (object) $entry['by_trigger'];
        }

        return $runs;
    }

    /**
     * Count and runs come from the stored JSON; what is not the shape of a case set counts as none and as
     * unreadable, so one flow's odd column does not fail the list.
     *
     * @return array{count: int, runs: int, readable: bool}|null
     */
    private function cases(Flow $flow): ?array
    {
        $stored = $flow->cases;

        if ($stored === null) {
            return null;
        }

        if (! is_array($stored)) {
            return ['count' => 0, 'runs' => 0, 'readable' => false];
        }

        $cases = $stored['cases'] ?? null;
        $runs = $stored['runs'] ?? null;

        return [
            'count' => is_array($cases) && array_is_list($cases) ? count($cases) : 0,
            'runs' => is_int($runs) ? $runs : 0,
            'readable' => $this->storedCases()->readable($flow),
        ];
    }
}
