<?php

namespace NeuroMomentum\Plexus\Evaluation;

/**
 * Whether an evaluation passed, from its results alone: no database, no container.
 * One rule, so the evaluator, an overrule and a later reading of the gate cannot disagree.
 */
final class Gate
{
    /**
     * An evaluation passes when nothing errored, nothing failed (unless overruled), and every group that ran
     * has a pass rate at or above its threshold. An overruled miss (warn or fail) counts as a pass; overruling never clears an error.
     * An evaluation that played nothing proves nothing, so it has not passed.
     *
     * @param  list<array{group: string, result: string, overruled?: bool}>  $results
     * @param  array<string, array{kind: string, threshold: float}>  $groups
     * @return array{passed: bool, errors: int, failed: int, groups: array<string, array{kind: string, passed: int, total: int, rate: float, threshold: float, ok: bool}>}
     *
     * @throws \InvalidArgumentException when a result belongs to a group the case set does not have
     */
    public static function of(array $results, array $groups): array
    {
        $errors = 0;
        $failed = 0;
        $counts = [];

        foreach ($results as $result) {
            $group = $result['group'];
            if (! array_key_exists($group, $groups)) {
                throw new \InvalidArgumentException("A result belongs to the group {$group}, which the case set does not have.");
            }

            $counts[$group] ??= ['passed' => 0, 'total' => 0];
            $overruled = ($result['overruled'] ?? false) === true;

            if ($result['result'] === PlayResult::ERROR) {
                $errors++;

                continue;
            }
            if ($result['result'] === PlayResult::FAIL && ! $overruled) {
                $failed++;
            }

            $counts[$group]['total']++;
            if ($result['result'] === PlayResult::PASS || $overruled) {
                $counts[$group]['passed']++;
            }
        }

        ksort($counts);
        $listed = [];
        $allOk = true;
        foreach ($counts as $name => ['passed' => $passed, 'total' => $total]) {
            $threshold = (float) $groups[$name]['threshold'];
            // Compared in whole results: 9 of 10 against 0.9 must not lose to what 0.9 * 10 is in binary.
            $ok = $passed >= $threshold * $total - 1e-9;
            $allOk = $allOk && $ok;
            $listed[$name] = [
                'kind' => $groups[$name]['kind'],
                'passed' => $passed,
                'total' => $total,
                'rate' => $total === 0 ? 1.0 : (float) ($passed / $total),
                'threshold' => $threshold,
                'ok' => $ok,
            ];
        }

        return [
            'passed' => $results !== [] && $errors === 0 && $failed === 0 && $allOk,
            'errors' => $errors,
            'failed' => $failed,
            'groups' => $listed,
        ];
    }
}
