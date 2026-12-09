<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Listens for the queries that name a table of the library of knowledge. It reads a query's text and its bindings,
 * since a query may name a table either way (a question of the schema names it in the text on this Laravel).
 */
trait WatchesTheLibrary
{
    /**
     * Runs the callback and gives each query that names the library's tables, as its SQL and then its bindings.
     *
     * @return list<string>
     */
    private function queriesOnTheLibrary(callable $run): array
    {
        $seen = [];
        $watching = true;
        DB::listen(function ($query) use (&$seen, &$watching) {
            // A listener cannot be taken off: it falls silent when this run is over.
            if (! $watching) {
                return;
            }
            $text = $query->sql.' '.json_encode($query->bindings);
            if (str_contains($text, 'plexus_knowledge_bases') || str_contains($text, 'plexus_knowledge_documents')) {
                $seen[] = $text;
            }
        });
        try {
            $run();
        } finally {
            $watching = false;
        }

        return $seen;
    }

    /** Fails on any query that names a table of the library while the callback runs. */
    private function assertNoQueryOnTheLibrary(callable $run, string $message = ''): void
    {
        $this->assertSame([], $this->queriesOnTheLibrary($run), $message);
    }
}
