<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Carbon\CarbonInterface;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Evaluation\Compare;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Models\Evaluation;

/**
 * One evaluation set against another, computed when a page asks and stored nowhere: the engine's own Compare, read
 * from the results as they are. Nothing here writes.
 */
final class EvaluationComparison
{
    /** Rows read at a time while the one before is looked for: the first is almost always it. */
    private const CHUNK = 20;

    /**
     * What moved from $base to $evaluation, case by case. `before` says whether $base had finished by the time
     * $evaluation began; null when either moment cannot be read. An overruled play counts as passed in the lists, so
     * each side says how many of its plays are overruled now (`with.overruled`, and `overruled` of $evaluation),
     * read with the lists, in one query: a count, no note.
     *
     * @return array{with: array<string, mixed>, same_version: bool, same_cases: bool|null, before: bool|null, better: list<array<string, string>>, worse: list<array<string, string>>, overruled: int}
     */
    public static function between(Evaluation $base, Evaluation $evaluation): array
    {
        $version = $base->version;
        $finished = EvaluationResource::moment($base, 'finished_at');
        $started = self::start($evaluation);
        $moved = Compare::between(
            Compare::rates($base->resultsForGate()),
            Compare::rates($evaluation->resultsForGate()),
        );
        $overruled = EvaluationResource::overruledOf([$base->getKey(), $evaluation->getKey()]);

        return [
            'with' => [
                'id' => $base->getKey(),
                'version' => ['id' => $version->getKey(), 'number' => $version->number],
                'status' => $base->status,
                'finished_at' => EvaluationResource::date($finished),
                'overruled' => $overruled[$base->getKey()],
            ],
            'same_version' => $base->version_id === $evaluation->version_id,
            'same_cases' => is_string($base->cases_hash) && is_string($evaluation->cases_hash)
                ? $base->cases_hash === $evaluation->cases_hash
                : null,
            'before' => $finished === null || $started === null ? null : self::precedes($finished, $base->getKey(), $started, $evaluation->getKey()),
            'better' => $moved['better'],
            'worse' => $moved['worse'],
            'overruled' => $overruled[$evaluation->getKey()],
        ];
    }

    /**
     * The one rule of "before": an evaluation is before another when it finished earlier than the other began, or in
     * that very second and began first. The columns keep whole seconds, and a row is made when its evaluation
     * starts, so at a tie the lower id began first.
     */
    private static function precedes(CarbonInterface $finished, int $id, CarbonInterface $started, int $of): bool
    {
        return $finished->getTimestamp() < $started->getTimestamp()
            || ($finished->getTimestamp() === $started->getTimestamp() && $id < $of);
    }

    /**
     * The evaluation to compare with when none is named: the flow's latest that ended passed or failed before this
     * one started ({@see self::precedes()}; its start, or when it was made if it holds none), of any version, ties to
     * the higher id. A row whose finish cannot be read is passed over: it is never the one before.
     */
    public static function before(Evaluation $evaluation): ?Evaluation
    {
        $started = self::start($evaluation);

        if ($started === null) {
            return null;
        }

        return Evaluation::query()
            ->with('version:id,number')
            ->where('flow_id', $evaluation->flow_id)
            ->whereIn('status', EvaluationStatus::JUDGED)
            ->whereNotNull('finished_at')
            ->where('finished_at', '<=', $started)
            ->where('id', '!=', $evaluation->getKey())
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->lazy(self::CHUNK)
            ->first(function (Evaluation $one) use ($started, $evaluation) {
                $finished = EvaluationResource::moment($one, 'finished_at');

                return $finished !== null && self::precedes($finished, $one->getKey(), $started, $evaluation->getKey());
            });
    }

    /** When an evaluation began: its start, else when it was made; null when neither can be read. */
    private static function start(Evaluation $evaluation): ?CarbonInterface
    {
        return EvaluationResource::moment($evaluation, 'started_at') ?? EvaluationResource::moment($evaluation, 'created_at');
    }
}
