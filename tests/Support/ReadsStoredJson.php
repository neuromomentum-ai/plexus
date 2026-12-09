<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Reads what a JSON column holds as the database keeps it, writes a row as an earlier release did, and counts the
 * statements a step sends: the helpers of the tests that pin the stored JSON of the chat path.
 */
trait ReadsStoredJson
{
    /** The column as the database holds its text. */
    private function raw(string $table, int|string $id, string $column): ?string
    {
        $value = DB::table($table)->where('id', $id)->value($column);

        return $value === null ? null : (string) $value;
    }

    /** The column decoded with objects as objects, so a type can be read. */
    private function stored(string $table, int|string $id, string $column): mixed
    {
        $raw = $this->raw($table, $id, $column);

        return $raw === null ? null : json_decode($raw, false);
    }

    /** @return list<string> the statements a step sends */
    private function statementsOf(callable $step): array
    {
        $sent = [];
        DB::listen(function ($query) use (&$sent) {
            $sent[] = $query->sql;
        });
        $step();

        return $sent;
    }

    /** @param  list<string>  $statements @return list<string> the updates of the tables named */
    private function updatesOf(array $statements, string ...$tables): array
    {
        return array_values(array_filter($statements, fn (string $sql) => preg_match('/^\s*update\s+["`]?('.implode('|', $tables).')["`]?\s/i', $sql) === 1));
    }

    /**
     * The columns as an earlier release wrote them, past the cast: each decoded as arrays and encoded again by plain
     * json_encode with no flag, which is what the `array` cast did, so every empty object is [] and a whole float has no
     * fraction. Another value is written first, so that the earlier text is stored whatever the database compares as
     * equal (MySQL keeps a number's old type on an update that only changes it).
     *
     * @param  list<string>  $columns
     * @return list<string> the columns whose text an earlier release wrote differently
     */
    private function writeAsEarlier(string $table, int|string $id, array $columns): array
    {
        $differs = [];
        foreach ($columns as $column) {
            $now = $this->raw($table, $id, $column);
            $earlier = json_encode(json_decode((string) $now, true));
            if ($this->typesOf((string) $now) !== $this->typesOf($earlier)) {
                $differs[] = $column;
            }
            DB::table($table)->where('id', $id)->update([$column => '[0]']);
            DB::table($table)->where('id', $id)->update([$column => $earlier]);
        }

        return $differs;
    }

    /** The text with its objects and its numbers' types read: what a byte comparison would miss on MySQL. */
    private function typesOf(string $text): string
    {
        return serialize(json_decode($text, false));
    }
}
