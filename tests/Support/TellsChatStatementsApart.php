<?php

namespace NeuroMomentum\Plexus\Tests\Support;

/** Sorts the statements of a chat turn for the chat pins: those that name plexus_waits, the tables named, the budget's sums. */
trait TellsChatStatementsApart
{
    /**
     * The statements that name plexus_waits, the budget's apart; the sorted names of the package's tables in all the
     * others save plexus_waits; and the budget's sums of the steps' cost.
     *
     * @param  list<string>  $statements
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private function apart(array $statements): array
    {
        $waits = [];
        $names = [];
        $budget = [];
        foreach ($statements as $sql) {
            if (str_starts_with($sql, 'select sum(') && str_contains($sql, 'cost_usd') && str_contains($sql, 'plexus_steps')) {
                $budget[] = $sql;
                $sql = str_replace('plexus_waits', '', $sql);
            } elseif (str_contains($sql, 'plexus_waits')) {
                $waits[] = $sql;

                continue;
            }
            preg_match_all('/plexus_[a-z_]+/', $sql, $found);
            array_push($names, ...$found[0]);
        }
        $names = array_values(array_unique($names));
        sort($names);

        return [$waits, $names, $budget];
    }
}
