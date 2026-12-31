<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\AgentToken;

/**
 * A host that has the code of the outside agents' tokens and has not run their migrations: no table
 * plexus_agent_tokens or plexus_agent_calls. As in WithoutHookTokensMigration, the schema is put back after and the
 * package's tables emptied, since a dropped table commits at once on MariaDB and MySQL.
 */
trait WithoutAgentTokensMigration
{
    use WithoutSkillsMigration;

    /** Runs the test with both migrations rolled back. */
    private function withoutAgentTokensMigration(callable $test): mixed
    {
        $savepoint = $this->savepointBeforeDroppingOnPostgres();
        try {
            $this->agentCallsMigration()->down();
            $this->agentTokensMigration()->down();
            $this->forgetTheAgentTablesSeen();
            $this->openATransactionAgain();

            return $test();
        } finally {
            $this->backToTheSavepoint($savepoint);
            $this->putAgentTokensMigrationBack();
        }
    }

    private function agentTokensMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_31_000001_create_plexus_agent_tokens.php';
    }

    private function agentCallsMigration(): object
    {
        return require __DIR__.'/../../database/migrations/2026_12_31_000002_create_plexus_agent_calls.php';
    }

    /** The tables as the migrations make them, and the package's tables empty. Asserts nothing. */
    private function putAgentTokensMigrationBack(): void
    {
        $schema = Schema::connection(config('plexus.connection'));
        if (! $schema->hasTable('plexus_agent_tokens') || ! $schema->hasTable('plexus_agent_calls')) {
            $this->agentTokensMigration()->up();
            $this->agentCallsMigration()->up();
        }

        $this->forgetTheAgentTablesSeen();
        $this->putSkillsMigrationBack();
    }

    /** The cache's memory that the tables were seen and the request's answer of Tokens::migrated(). */
    private function forgetTheAgentTablesSeen(): void
    {
        Cache::forget('plexus:agent-calls-table');
        $this->app->forgetInstance(AgentToken::MIGRATED);
    }
}
