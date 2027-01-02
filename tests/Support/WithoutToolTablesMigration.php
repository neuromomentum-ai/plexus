<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\ToolLimit;

/**
 * A host that has the code of the tools' limits and has not run their migrations: no table plexus_tool_limits or
 * plexus_tool_calls. The schema is put back after and the package's tables emptied, as in WithoutAgentTokensMigration.
 */
trait WithoutToolTablesMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with both migrations rolled back. */
    private function withoutToolTablesMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->toolCallsMigration()->down();
            $this->toolLimitsMigration()->down();
            $this->forgetTheToolTablesSeen();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putToolTablesMigrationBack();
        }
    }

    private function toolLimitsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2027_01_01_000001_create_plexus_tool_limits.php';
    }

    private function toolCallsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2027_01_01_000002_create_plexus_tool_calls.php';
    }

    /** The tables as the migrations make them, and the package's tables empty. Asserts nothing. */
    private function putToolTablesMigrationBack(): void
    {
        $this->toolLimitsMigration()->up();
        $this->toolCallsMigration()->up();
        $this->forgetTheToolTablesSeen();
        $this->putSkillsMigrationBack();
    }

    /** The cache's memory that the tables were seen and the request's answers of migrated(). */
    private function forgetTheToolTablesSeen(): void
    {
        Cache::forget('plexus:tool-limits-table');
        Cache::forget('plexus:tool-calls-table');
        $this->app->forgetInstance(ToolLimit::MIGRATED);
        $this->app->forgetInstance(ToolCall::MIGRATED);
    }
}
