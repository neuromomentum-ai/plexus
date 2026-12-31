<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Models\AgentCall;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Offers\Calls;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutAgentTokensMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;

class AgentTokensTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;
    use WithoutAgentTokensMigration;
    use WithoutForeignKeys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decide();
    }

    private function tokens(): Tokens
    {
        return $this->app->make(Tokens::class);
    }

    private function calls(): Calls
    {
        return $this->app->make(Calls::class);
    }

    // Fails without: the table of outside agents' tokens, a hash in it and the finding by that hash.
    public function test_a_token_is_found_by_its_clear_text_and_by_nothing_else(): void
    {
        $this->travelTo('2026-12-30 18:02:00');
        [$row, $token] = $this->tokens()->make('desk-agent', [7, '7', 9], '  ada@example.test ');

        $this->assertMatchesRegularExpression('/\Aplx_[0-9A-Za-z]{40}\z/', $token);
        $stored = (array) DB::table('plexus_agent_tokens')->sole();
        $this->assertSame(
            ['desk-agent', hash('sha256', $token), substr($token, -4), 'ada@example.test', '2026-12-30 18:02:00', null],
            [
                $stored['name'], $stored['token_hash'], $stored['last_four'], $stored['author'], $stored['created_at'],
                $stored['last_used_at'],
            ],
        );
        $this->assertSame([7, 9], $row->flows);
        $this->assertStringNotContainsString(substr($token, 0, 15), json_encode($stored));
        $this->assertArrayNotHasKey('token_hash', $row->toArray());

        $this->assertTrue($row->is($this->tokens()->find($token)));
        $others = ['', $token.' ', 'PLX_'.substr($token, 4), substr($token, 4), substr($token, 0, -1)];
        foreach ([...$others, Tokens::caller('desk-agent')] as $other) {
            $this->assertNull($this->tokens()->find($other), 'Another string finds nothing: '.strlen($other));
        }
        $never = 'plx_'.str_repeat('a', 40);
        $this->assertNull($this->tokens()->find($never), 'Nor does one of the shape that was never made.');
        $this->assertSame('agent:desk-agent', Tokens::caller('desk-agent'));
        $this->assertSame([$row->getKey()], $this->tokens()->all()->modelKeys());
    }

    // Fails without: the rule of a token's name, and one name among all the tokens whatever the case of its letters.
    public function test_a_name_is_sound_and_is_one_whatever_the_case_of_its_letters(): void
    {
        foreach (['', str_repeat('a', 65), 'a b', "a\n"] as $name) {
            $unsound = ['unsound', "A token's name must be 1 to 64 letters, digits, - or _."];
            $this->assertSame($unsound, $this->refusal($name), json_encode($name));
        }
        $this->tokens()->make('desk-agent', null);

        foreach (['desk-agent', 'Desk-Agent'] as $name) {
            $this->assertSame(
                ['taken', "An outside agent's token is already named {$name}, whatever the case of its letters."],
                $this->refusal($name),
            );
        }
        $this->tokens()->make('desk_agent', null);
        $this->assertSame(['desk-agent', 'desk_agent'], $this->tokens()->all()->pluck('name')->all());
    }

    /** @return array{0: string, 1: string} why the name was refused */
    private function refusal(string $name): array
    {
        try {
            $this->tokens()->make($name, null);
        } catch (HookTokenRefused $refused) {
            return [$refused->reason, $refused->getMessage()];
        }

        $this->fail('The name was made: '.json_encode($name));
    }

    // Fails without: the unique name, and its violation answered as taken in a savepoint of the caller's transaction.
    public function test_a_name_taken_at_the_same_moment_is_refused_as_taken(): void
    {
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced) {
            $read = str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_agent_tokens');
            if (! $raced && $read) {
                $raced = true;
                $hash = hash('sha256', 'the other maker');
                AgentToken::create(['name' => 'desk', 'token_hash' => $hash, 'last_four' => 'abcd']);
            }
        });

        DB::connection(config('plexus.connection'))->transaction(function () {
            $this->assertSame('taken', $this->refusal('desk')[0]);
            $this->assertSame(1, AgentToken::count(), 'A further query in the same transaction answers.');
        });
        $this->assertTrue($raced);
    }

    // Fails without: the write of last_used_at, at most once a minute.
    public function test_last_used_is_written_at_most_once_a_minute(): void
    {
        $this->travelTo('2026-12-30 18:02:00');
        [, $token] = $this->tokens()->make('desk', null);
        $row = $this->tokens()->find($token);

        foreach (['18:02:00' => '18:02:00', '18:02:59' => '18:02:00', '18:03:01' => '18:03:01'] as $now => $written) {
            $this->travelTo('2026-12-30 '.$now);
            $this->tokens()->used($row);
            $this->assertSame('2026-12-30 '.$written, DB::table('plexus_agent_tokens')->value('last_used_at'), $now);
        }
    }

    // Fails without: mayCall reading the token's list of flows, where no list is every flow and an empty one none.
    public function test_a_token_may_call_every_flow_or_those_of_its_list(): void
    {
        $other = Flow::create(['slug' => 'other', 'name' => 'Other']);
        $may = function (string $name, ?array $ids) use ($other) {
            $row = AgentToken::find($this->tokens()->make($name, $ids)[0]->getKey());

            return [$row->mayCall($this->flow), $row->mayCall($other)];
        };

        $this->assertSame([true, true], $may('all', null));
        $this->assertSame([true, false], $may('one', [(string) $this->flow->getKey()]));
        $this->assertSame([false, false], $may('none', []));
    }

    // Fails without: a call kept with its token and run, and read by both, never by the token's name.
    public function test_a_token_reaches_the_runs_it_started_and_no_others(): void
    {
        [$desk] = $this->tokens()->make('desk', null);
        [$other] = $this->tokens()->make('other', null);
        $run = $this->queued(['caller' => Tokens::caller('desk')]);
        $this->calls()->record($desk, $run);

        $this->assertTrue($run->is($this->calls()->startedBy($desk, $run->getKey())));
        $this->assertNull($this->calls()->startedBy($other, $run->getKey()), 'Another token\'s run.');
        $this->assertNull($this->calls()->startedBy($desk, $this->queued()->getKey()), 'A run no token started.');
        $this->assertNull($this->calls()->startedBy(new AgentToken, $run->getKey()), 'A token that was never stored.');
    }

    // Fails without: the calls of a deleted token left with no token, so that its name made again opens none of them.
    public function test_a_name_made_again_opens_no_run_of_the_deleted_token(): void
    {
        [$desk] = $this->tokens()->make('desk', null);
        $run = $this->queued(['caller' => Tokens::caller('desk')]);
        $this->calls()->record($desk, $run);

        $this->assertTrue($this->tokens()->delete($desk->getKey()));
        $this->assertFalse($this->tokens()->delete($desk->getKey()));
        [$again] = $this->tokens()->make('desk', null);

        $this->assertNull(AgentCall::sole()->token_id);
        $this->assertNull($this->calls()->startedBy($again, $run->getKey()));
        $this->assertNull($this->calls()->startedBy($desk, $run->getKey()), 'Nor the deleted row still in hand.');
    }

    // Fails without: delete() nulling the calls' token itself (proven on PostgreSQL, MySQL, MariaDB; not on SQLite).
    public function test_a_deleted_token_leaves_its_calls_with_no_token_where_no_foreign_key_acts(): void
    {
        [$desk] = $this->tokens()->make('desk', null);
        $this->calls()->record($desk, $this->queued());

        $this->withoutForeignKeys(fn () => $this->tokens()->delete($desk->getKey()));

        $this->assertNull(AgentCall::sole()->token_id);
    }

    // Fails without: prune's own delete of the calls (proven on PostgreSQL, MySQL, MariaDB; not on SQLite).
    public function test_pruned_runs_leave_no_call_where_no_foreign_key_acts(): void
    {
        config(['plexus.retention_days' => 30]);
        [$desk] = $this->tokens()->make('desk', null);
        $ended = ['status' => 'done', 'started_at' => now()->subDays(40), 'finished_at' => now()->subDays(40)];
        $this->calls()->record($desk, $this->queued($ended));
        $this->calls()->record($desk, $kept = $this->queued());

        $this->withoutForeignKeys(fn () => $this->artisan('plexus:prune')->assertExitCode(0)->run());

        $this->assertSame([$kept->getKey()], AgentCall::query()->pluck('run_id')->map(intval(...))->all());
    }

    // Fails without: the asking whether the calls' table is there before prune deletes from it.
    public function test_prune_deletes_runs_on_a_host_without_the_calls_table(): void
    {
        config(['plexus.retention_days' => 30]);

        $left = $this->withoutAgentTokensMigration(function () {
            $this->queued(['status' => 'done', 'started_at' => now()->subDays(40), 'finished_at' => now()->subDays(40)]);
            $this->artisan('plexus:prune')->assertExitCode(0)->run();

            return Run::count();
        });

        $this->assertSame(0, $left);
    }

    // Fails without: the counts by the run's flow of the calls of the last twenty-four hours.
    public function test_the_calls_of_the_last_day_are_counted_by_flow(): void
    {
        $other = Flow::create(['slug' => 'other', 'name' => 'Other']);
        [$desk] = $this->tokens()->make('desk', null);
        $this->assertSame([], $this->calls()->inTheLastDay());

        $this->travelTo('2026-12-29 11:59:00');
        $this->calls()->record($desk, $this->queued());
        $this->travelTo('2026-12-29 13:00:00');
        $this->calls()->record($desk, $this->queued());
        $this->travelTo('2026-12-30 12:00:00');
        $this->calls()->record($desk, $this->queued());
        $this->calls()->record($desk, $this->queued(['flow_id' => $other->getKey()]));

        $this->assertSame([$this->flow->getKey() => 2, $other->getKey() => 1], $this->calls()->inTheLastDay());
    }

    // Fails without: migrated() answering from the table of the calls, the later of the two.
    public function test_a_host_without_the_migrations_is_told_apart(): void
    {
        $this->assertTrue(Tokens::migrated());
        $this->assertFalse($this->withoutAgentTokensMigration(fn () => Tokens::migrated()));
    }
}
