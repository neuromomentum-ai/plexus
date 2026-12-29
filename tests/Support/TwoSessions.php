<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * A second PDO on the test's own database, and so a second session: its locks and its transaction are its own, and go
 * with the session when the connection is purged. It needs a database server, MariaDB or MySQL unless a test also
 * names another; on SQLite in memory a second connection is another, empty database.
 */
trait TwoSessions
{
    /** The second session, a copy of the testing connection under another name. */
    private function otherSession(): Connection
    {
        config(['database.connections.plexus_other' => config('database.connections.testing')]);

        return DB::connection('plexus_other');
    }

    /**
     * A script of tests/Support run as a process of its own, a third session that is not this one's: where the other
     * session must act while this one waits, which one process cannot do. Its first line, read at once, says it holds
     * what it holds. The process is closed by the caller.
     *
     * @return array{0: resource, 1: array<int, resource>, 2: string} the process, its pipes, the first line
     */
    private function startProcess(string $script, string ...$arguments): array
    {
        $connection = config('database.connections.testing');
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/'.$script, json_encode(array_intersect_key($connection, array_flip(['driver', 'host', 'port', 'database', 'username', 'password']))), ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        return [$process, $pipes, trim((string) fgets($pipes[1]))];
    }

    /** What the process has written to its standard error so far, for the message of a failure; never waits. */
    private function processErrors(array $pipes): string
    {
        stream_set_blocking($pipes[2], false);

        return trim((string) stream_get_contents($pipes[2]));
    }

    /** Ends the process if it is still going and closes it, so that nothing it holds outlives the test. */
    private function endProcess($process, array $pipes): void
    {
        proc_terminate($process);
        array_map('fclose', $pipes);
        proc_close($process);
    }

    private function twoSessionsOnly(string ...$also): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb', ...$also], true)) {
            $this->markTestSkipped('This test of two sessions of one database runs on another database server.');
        }
    }

    /**
     * Called by the test case's own trait hook (`tearDown` + the trait's name) before the application is destroyed, so
     * a class that declares its own tearDown() cannot replace it: the other session goes, and its locks and transaction
     * with it.
     */
    protected function tearDownTwoSessions(): void
    {
        DB::purge('plexus_other');
    }
}
