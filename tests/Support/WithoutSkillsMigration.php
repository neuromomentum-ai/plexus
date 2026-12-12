<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of the skills and has not run their migration: no table plexus_skills, and with the whole
 * migration rolled back no column plexus_versions.skills either.
 *
 * On MariaDB and MySQL a dropped table or column commits at once: the test's transaction is gone, so what the test
 * wrote stays for every test after it, and the schema is migrated once per process. So each helper puts the schema
 * back and empties the package's tables after, whatever the result. A test reads what it needs inside the callback,
 * or keeps it in memory: the rows are gone once the helper returns.
 */
trait WithoutSkillsMigration
{
    /** The package's tables, each before those it refers to. */
    private const PLEXUS_TABLES = [
        'plexus_options', 'plexus_catalog_models', 'plexus_option_changes', 'plexus_hook_tokens', 'plexus_knowledge_changes', 'plexus_knowledge_documents', 'plexus_knowledge_bases',
        'plexus_thread_entries', 'plexus_messages', 'plexus_steps', 'plexus_waits', 'plexus_evaluation_results', 'plexus_evaluations', 'plexus_runs',
        'plexus_threads', 'plexus_settings_changes', 'plexus_case_changes', 'plexus_version_copies', 'plexus_versions', 'plexus_flows', 'plexus_skills',
    ];

    /** Runs the test with the skills migration rolled back: no table plexus_skills, no column plexus_versions.skills. */
    private function withoutSkillsMigration(callable $test): mixed
    {
        try {
            $this->skillsMigration()->down();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->putSkillsMigrationBack();
        }
    }

    /** Runs the test with the table plexus_skills dropped, the column plexus_versions.skills kept. */
    private function withoutSkillsTable(callable $test): mixed
    {
        try {
            Schema::connection(config('plexus.connection'))->drop('plexus_skills');
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->putSkillsMigrationBack();
        }
    }

    /**
     * On MariaDB and MySQL a dropped table or column committed the test's transaction, and the connection still counts
     * it as open: a transaction the code under test then opens would take a savepoint that is not there. The driver's
     * is opened again to match the count; where the DDL commits nothing (SQLite) nothing is done.
     */
    private function openATransactionAgain(): void
    {
        $connection = DB::connection(config('plexus.connection'));
        if ($connection->transactionLevel() > 0 && ! $connection->getPdo()->inTransaction()) {
            $connection->getPdo()->beginTransaction();
        }
    }

    /**
     * On PostgreSQL a statement that fails (the package's code meeting the missing column or table by design) aborts
     * the test's transaction, and DDL is transactional there. A savepoint taken before the migration is rolled back to
     * once the test is over: the transaction is usable again and the schema is as it was. Elsewhere nothing is done.
     */
    private function savepointBeforeDroppingOnPostgres(): bool
    {
        $connection = DB::connection(config('plexus.connection'));
        if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() === 0) {
            return false;
        }
        $connection->unprepared('SAVEPOINT plexus_without_migration');

        return true;
    }

    private function backToTheSavepoint(bool $taken): void
    {
        if ($taken) {
            $connection = DB::connection(config('plexus.connection'));
            $connection->unprepared('ROLLBACK TO SAVEPOINT plexus_without_migration');
            $connection->unprepared('RELEASE SAVEPOINT plexus_without_migration');
        }
    }

    /**
     * Runs what the test provokes to fail by design (the package's code meeting the missing table, which it catches
     * and reports) and leaves the transaction usable on PostgreSQL, where that failure aborts it: the savepoint is
     * rolled back to, so nothing the call wrote stays. Elsewhere the call is simply made.
     */
    private function failingByDesign(callable $call): mixed
    {
        $connection = DB::connection(config('plexus.connection'));
        if ($connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() === 0) {
            return $call();
        }
        $connection->unprepared('SAVEPOINT plexus_failing_by_design');
        try {
            return $call();
        } finally {
            $connection->unprepared('ROLLBACK TO SAVEPOINT plexus_failing_by_design');
            $connection->unprepared('RELEASE SAVEPOINT plexus_failing_by_design');
        }
    }

    private function skillsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_03_000001_create_plexus_skills_and_add_skills_to_plexus_versions.php';
    }

    /** The table and the column as the migration makes them, and the package's tables empty. Asserts nothing. */
    private function putSkillsMigrationBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        if (! $schema->hasTable('plexus_skills') || ! $schema->hasColumn('plexus_versions', 'skills')) {
            if ($schema->hasColumn('plexus_versions', 'skills')) {
                $schema->table('plexus_versions', fn ($table) => $table->dropColumn('skills'));
            }
            $schema->dropIfExists('plexus_skills');
            $this->skillsMigration()->up();
        }

        $connection = DB::connection(config('plexus.connection'));
        $connection->table('plexus_flows')->update(['active_version_id' => null]);
        foreach (self::PLEXUS_TABLES as $table) {
            $connection->table($table)->delete();
        }
    }
}
