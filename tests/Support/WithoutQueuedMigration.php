<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Schema;

/**
 * A host that has the code of queued runs and has not run their migration: no column plexus_runs.queued_at, none
 * request_key, and no index on them. As for the skills' helper, a dropped column commits at once on MariaDB and MySQL,
 * so the schema is put back and the package's tables emptied whatever the result; the emptying is that helper's, which
 * holds the list of tables.
 */
trait WithoutQueuedMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with the queued migration rolled back: neither column of plexus_runs, nor the unique index. */
    private function withoutQueuedMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->queuedMigration()->down();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putQueuedMigrationBack();
        }
    }

    private function queuedMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_04_000001_add_queued_at_and_request_key_to_plexus_runs.php';
    }

    /** The columns and the index as the migration makes them, and the package's tables empty. Asserts nothing. */
    private function putQueuedMigrationBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        $indexed = in_array('plexus_runs_flow_request_key_unique', array_column($schema->getIndexes('plexus_runs'), 'name'), true);
        if (! $schema->hasColumns('plexus_runs', ['queued_at', 'request_key']) || ! $indexed) {
            // Whatever of the migration is left (a failed down() may have dropped the index and not the columns, or
            // the columns and not the index).
            if ($indexed) {
                $schema->table('plexus_runs', fn ($table) => $table->dropUnique('plexus_runs_flow_request_key_unique'));
            }
            $left = array_values(array_filter(['queued_at', 'request_key'], fn (string $column) => $schema->hasColumn('plexus_runs', $column)));
            if ($left !== []) {
                $schema->table('plexus_runs', fn ($table) => $table->dropColumn($left));
            }
            $this->queuedMigration()->up();
        }

        $this->putSkillsMigrationBack();
    }
}
