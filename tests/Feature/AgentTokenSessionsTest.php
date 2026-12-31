<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * Two makers of an outside agent's token of one name. No RefreshDatabase: rows are committed. PostgreSQL's index holds
 * `Desk` and `desk` apart, so there the lock by the name is all that keeps them one.
 */
class AgentTokenSessionsTest extends TestCase
{
    use TwoSessions;
    use WithoutSkillsMigration;

    protected function setUp(): void
    {
        parent::setUp();

        $this->twoSessionsOnly('pgsql');
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        $connection = DB::connection(config('plexus.connection'));
        // A test skipped on SQLite migrated nothing.
        if ($connection->getDriverName() !== 'sqlite') {
            foreach (self::PLEXUS_TABLES as $table) {
                $connection->table($table)->delete();
            }
        }

        parent::tearDown();
    }

    // Fails without: the lock by the name in any case of its letters around the read of the names and the insert.
    public function test_a_maker_waits_for_another_maker_of_the_name_in_another_case(): void
    {
        $driver = DB::connection()->getDriverName();
        $take = $driver === 'pgsql' ? 'select pg_advisory_xact_lock(hashtextextended(?, 0))' : 'select GET_LOCK(?, 5)';
        $insert = 'insert into plexus_agent_tokens (name, token_hash, last_four) values (?, ?, ?)';
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([[$take, [Lock::name('agent-token:desk')]]]),
            json_encode([[$insert, ['Desk', str_repeat('a', 64), 'abcd']]]),
        );
        $reason = null;
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            try {
                $this->app->make(Tokens::class)->make('desk', null);
            } catch (HookTokenRefused $refused) {
                $reason = $refused->reason;
            }
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertSame('taken', $reason);
        $this->assertSame(['Desk'], AgentToken::pluck('name')->all());
    }
}
