<?php

namespace NeuroMomentum\Plexus\Evaluation;

/** What moved between two evaluations of a flow, case by case. Pure. */
final class Compare
{
    /**
     * Each case's passes and countable results, by the gate's own rule: a pass or an overruled result is passed,
     * and an error is left out (it says nothing about the case, only about the run).
     *
     * @param  list<array{case_id: string, result: string, overruled?: bool}>  $results
     * @return array<string, array{passed: int, total: int}>
     */
    public static function rates(array $results): array
    {
        $rates = [];
        foreach ($results as $result) {
            $rates[$result['case_id']] ??= ['passed' => 0, 'total' => 0];
            if ($result['result'] === PlayResult::ERROR) {
                continue;
            }
            $rates[$result['case_id']]['total']++;
            if ($result['result'] === PlayResult::PASS || ($result['overruled'] ?? false) === true) {
                $rates[$result['case_id']]['passed']++;
            }
        }

        return $rates;
    }

    /**
     * Only cases in both, with something to count in both, and only those whose rate moved.
     *
     * @param  array<string, array{passed: int, total: int}>  $before
     * @param  array<string, array{passed: int, total: int}>  $after
     * @return array{better: list<array{id: string, before: string, after: string}>, worse: list<array{id: string, before: string, after: string}>}
     */
    public static function between(array $before, array $after): array
    {
        $ids = array_map('strval', array_keys(array_intersect_key($before, $after)));
        sort($ids, SORT_STRING);

        $better = [];
        $worse = [];
        foreach ($ids as $id) {
            $was = $before[$id];
            $is = $after[$id];
            if ($was['total'] === 0 || $is['total'] === 0) {
                continue;
            }

            // Cross-multiplied: thirds and fifths are not exact as floats.
            $moved = $is['passed'] * $was['total'] <=> $was['passed'] * $is['total'];
            if ($moved === 0) {
                continue;
            }
            $line = ['id' => $id, 'before' => "{$was['passed']}/{$was['total']}", 'after' => "{$is['passed']}/{$is['total']}"];
            if ($moved > 0) {
                $better[] = $line;
            } else {
                $worse[] = $line;
            }
        }

        return ['better' => $better, 'worse' => $worse];
    }
}
