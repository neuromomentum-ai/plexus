<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A `database` queue whose jobs are on a connection of the test's choosing. */
trait QueueOnAnotherDatabase
{
    /** A `database` queue connection that hands a job over after the commit. */
    private static function databaseQueue(): array
    {
        return ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90, 'after_commit' => true];
    }

    /** With no index: MariaDB and MySQL add one by an ALTER TABLE, which commits the test's transaction. */
    private static function jobsColumns(Blueprint $table): void
    {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    }

    /**
     * Sets a `database` queue that does not wait for the commit, `elsewhere`, with its jobs on $connection. Their table
     * is a temporary one: another session does not see it, and it goes with the connection.
     */
    private function jobsOn(string $connection = 'third'): void
    {
        config([
            'database.connections.third' => config('database.connections.'.config('database.default')),
            'queue.connections.elsewhere' => ['connection' => $connection, 'after_commit' => false] + self::databaseQueue(),
        ]);
        Schema::connection($connection)->create('jobs', function (Blueprint $table) {
            $table->temporary();
            self::jobsColumns($table);
        });
    }

    private function jobs(string $connection = 'third'): int
    {
        return DB::connection($connection)->table('jobs')->count();
    }
}
