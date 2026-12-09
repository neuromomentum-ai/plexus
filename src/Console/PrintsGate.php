<?php

namespace NeuroMomentum\Plexus\Console;

/** The gate as a table, for the commands that show one. */
trait PrintsGate
{
    /** @param  array{passed: bool, errors: int, failed: int, groups: array}  $gate */
    private function gateTable(array $gate): void
    {
        $rows = [];
        foreach ($gate['groups'] as $name => $group) {
            $rows[] = [
                $name,
                $group['kind'],
                "{$group['passed']}/{$group['total']}",
                self::percent($group['rate']),
                self::percent($group['threshold']),
                $group['ok'] ? 'yes' : 'no',
            ];
        }

        $this->table(['group', 'kind', 'passed', 'rate', 'needs', 'ok'], $rows);
        $this->line(($gate['passed'] ? 'The gate passed' : 'The gate did not pass')." ({$gate['errors']} errors, {$gate['failed']} failures).");
    }

    private static function percent(float $share): string
    {
        return rtrim(rtrim(number_format($share * 100, 1, '.', ''), '0'), '.').'%';
    }
}
