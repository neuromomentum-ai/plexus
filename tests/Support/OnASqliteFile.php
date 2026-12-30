<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** A database two connections write, as a host's server and its queue worker do. */
trait OnASqliteFile
{
    /** Gives Plexus a SQLite file of its own, outside the test's transaction. Answers a second connection to it. */
    private function onAFile(): Connection
    {
        $file = tempnam(sys_get_temp_dir(), 'plexus');
        $sqlite = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true, 'journal_mode' => 'WAL', 'busy_timeout' => 1000];
        config(['database.connections.plexus_file' => $sqlite, 'database.connections.plexus_writer' => $sqlite, 'plexus.connection' => 'plexus_file']);
        $this->beforeApplicationDestroyed(function () use ($file) {
            DB::purge('plexus_file');
            DB::purge('plexus_writer');
            array_map('unlink', array_filter([$file, "{$file}-wal", "{$file}-shm"], 'is_file'));
        });
        $this->artisan('migrate', ['--database' => 'plexus_file'])->assertExitCode(0);

        return DB::connection('plexus_writer');
    }
}
