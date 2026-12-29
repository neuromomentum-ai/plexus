<?php

namespace NeuroMomentum\Plexus\Tests\Support;

/** Sorts the statements of a chat turn for the chat pins: those that name a held table, the tables named, the budget's sums. */
trait TellsChatStatementsApart
{
    /**
     * The statements that name each held table, the budget's apart; the sorted names of the package's tables in all the
     * others; and the budget's sums of the steps' cost.
     *
     * @param  list<string>  $statements
     * @param  list<string>  $tables  the held tables, whose names a turn may only ask the schema about
     * @return array{0: array<string, list<string>>, 1: list<string>, 2: list<string>}
     */
    private function apart(array $statements, array $tables = ['plexus_waits', 'plexus_halts']): array
    {
        $held = array_fill_keys($tables, []);
        $names = [];
        $budget = [];
        foreach ($statements as $sql) {
            if (str_starts_with($sql, 'select sum(') && str_contains($sql, 'cost_usd') && str_contains($sql, 'plexus_steps')) {
                $budget[] = $sql;
                $sql = str_replace($tables, '', $sql);
            } elseif ($named = array_filter($tables, fn (string $table) => str_contains($sql, $table))) {
                foreach ($named as $table) {
                    $held[$table][] = $sql;
                }

                continue;
            }
            preg_match_all('/plexus_[a-z_]+/', $sql, $found);
            array_push($names, ...$found[0]);
        }
        $names = array_values(array_unique($names));
        sort($names);

        return [$held, $names, $budget];
    }

    /**
     * One statement names each held table, and it is the schema's question whether the table is there.
     *
     * @param  array<string, list<string>>  $held  as apart() tells them
     */
    private function assertOnlyAskedOfTheSchema(array $held): void
    {
        foreach ($held as $table => $statements) {
            $this->assertCount(1, $statements, $table);
            $this->assertStringStartsWith('select exists (select 1 from ', $statements[0]);
            $this->assertStringContainsString("'{$table}'", $statements[0]);
        }
    }
}
