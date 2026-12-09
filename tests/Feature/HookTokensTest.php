<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use NeuroMomentum\Plexus\Exceptions\HookTokenRefused;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

class HookTokensTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->decide();
    }

    private function tokens(): Tokens
    {
        return $this->app->make(Tokens::class);
    }

    /** @return list<array{sql: string, bindings: array}> every statement run while $run runs */
    private function statements(callable $run): array
    {
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen) {
            $seen[] = ['sql' => $query->sql, 'bindings' => $query->bindings];
        });
        $run();

        return $seen;
    }

    private function other(): Flow
    {
        return Flow::create(['slug' => 'other', 'name' => 'Other']);
    }

    public function test_a_token_is_made_once_and_kept_only_as_its_hash_and_its_last_four_characters()
    {
        $this->travelTo('2026-12-04 18:02:00');
        [$row, $token] = $this->tokens()->make($this->flow, 'github', '  ada@example.test ');

        $this->assertMatchesRegularExpression('/\Aplx_[0-9A-Za-z]{40}\z/', $token);
        $this->assertSame(1, HookToken::count(), 'A row was stored.');
        $stored = (array) DB::table('plexus_hook_tokens')->sole();
        $this->assertSame(
            [$this->flow->getKey(), 'github', hash('sha256', $token), substr($token, -4), 'ada@example.test', '2026-12-04 18:02:00', null],
            [(int) $stored['flow_id'], $stored['name'], $stored['token_hash'], $stored['last_four'], $stored['author'], $stored['created_at'], $stored['last_used_at']],
        );
        $this->assertTrue($row->is(HookToken::sole()));
        // Nowhere in clear, and not in what the row says of itself.
        $this->assertStringNotContainsString($token, json_encode($stored));
        $this->assertStringNotContainsString(substr($token, 0, 15), json_encode($stored));
        $this->assertArrayNotHasKey('token_hash', $row->toArray());
        $this->assertSame('hook:github', Tokens::caller('github'));
    }

    public function test_a_token_is_drawn_from_the_systems_randomness_and_not_from_a_source_a_host_can_set()
    {
        Str::createRandomStringsUsing(fn (int $length) => str_repeat('a', $length));
        try {
            mt_srand(7);
            [, $first] = $this->tokens()->make($this->flow, 'one');
            // Asked before a second is made: two tokens of one source would be one hash, and the index would speak first.
            $this->assertStringNotContainsString(str_repeat('a', 8), $first);
            mt_srand(7);
            [, $second] = $this->tokens()->make($this->flow, 'two');
        } finally {
            Str::createRandomStringsNormally();
        }

        $this->assertNotSame($first, $second);

        // Every character of the alphabet is drawn, and no other: 2000 draws that miss thirteen of sixty-two do not happen.
        $drawn = '';
        foreach (range(1, 50) as $n) {
            $drawn .= substr($this->tokens()->make($this->flow, "n{$n}")[1], 4);
        }
        $this->assertSame('', trim($drawn, Tokens::ALPHABET));
        $this->assertGreaterThanOrEqual(50, count(array_unique(str_split($drawn))));
    }

    public function test_an_unsound_name_is_refused_before_anything_is_stored()
    {
        foreach (['', str_repeat('a', 65), 'a b', 'a.b', 'ą', "a\n"] as $name) {
            try {
                $this->tokens()->make($this->flow, $name);
                $this->fail('A name that is not 1 to 64 letters, digits, - or _ was made: '.json_encode($name));
            } catch (HookTokenRefused $refused) {
                $this->assertSame('unsound', $refused->reason);
                $this->assertSame("A token's name must be 1 to 64 letters, digits, - or _.", $refused->getMessage());
            }
        }
        $this->assertSame(0, HookToken::count(), 'Nothing was stored.');

        $this->tokens()->make($this->flow, str_repeat('a', 64));
        $this->tokens()->make($this->flow, 'Month_end-2');
        $this->assertSame(2, HookToken::count());
    }

    public function test_a_name_is_one_in_its_flow_whatever_the_case_of_its_letters()
    {
        $this->tokens()->make($this->flow, 'github');

        foreach (['github', 'GitHub', 'GITHUB'] as $name) {
            try {
                $this->tokens()->make($this->flow, $name);
                $this->fail("The name {$name} was made twice.");
            } catch (HookTokenRefused $refused) {
                $this->assertSame('taken', $refused->reason);
                $this->assertSame("The flow decide already has a token named {$name}, whatever the case of its letters.", $refused->getMessage());
            }
        }
        $this->assertSame(1, HookToken::count());

        $this->tokens()->make($this->other(), 'github');
        $this->tokens()->make($this->flow, 'a-b');
        $this->tokens()->make($this->flow, 'a_b');
        $this->assertSame(4, HookToken::count());
    }

    public function test_two_makers_at_once_the_loser_is_refused_as_taken_and_not_by_a_database_error()
    {
        $flow = $this->flow;
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced, $flow) {
            if (! $raced && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_hook_tokens')) {
                $raced = true;
                HookToken::create([
                    'flow_id' => $flow->getKey(), 'name' => 'github', 'token_hash' => hash('sha256', 'the other maker'),
                    'last_four' => 'abcd', 'author' => 'console', 'created_at' => now(),
                ]);
            }
        });

        try {
            $this->tokens()->make($flow, 'github');
            $this->fail('The second maker was let in.');
        } catch (HookTokenRefused $refused) {
            $this->assertSame('taken', $refused->reason);
        }

        $this->assertTrue($raced);
        $this->assertSame(1, HookToken::count(), 'Only the first maker\'s row is there.');
    }

    public function test_a_name_taken_at_the_same_moment_leaves_the_callers_transaction_usable()
    {
        $flow = $this->flow;
        $raced = false;
        DB::listen(function (QueryExecuted $query) use (&$raced, $flow) {
            if (! $raced && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'plexus_hook_tokens')) {
                $raced = true;
                HookToken::create([
                    'flow_id' => $flow->getKey(), 'name' => 'github', 'token_hash' => hash('sha256', 'the other maker'),
                    'last_four' => 'abcd', 'author' => 'console', 'created_at' => now(),
                ]);
            }
        });

        DB::connection(config('plexus.connection'))->transaction(function () use ($flow) {
            try {
                $this->tokens()->make($flow, 'github');
                $this->fail('The second maker was let in.');
            } catch (HookTokenRefused $refused) {
                $this->assertSame('taken', $refused->reason);
            }

            $this->assertSame(1, HookToken::count(), 'A further query in the same transaction answers.');
        });
    }

    public function test_a_token_is_revoked_by_the_name_as_stored_in_its_own_flow()
    {
        $this->tokens()->make($this->flow, 'github');
        $other = $this->other();
        $this->tokens()->make($other, 'stripe');

        $this->assertFalse($this->tokens()->revoke($this->flow, 'nobody'));
        $this->assertFalse($this->tokens()->revoke($this->flow, 'GitHub'), 'Another spelling is another name.');
        $this->assertFalse($this->tokens()->revoke($this->flow, 'stripe'), 'Another flow\'s token is not this flow\'s.');
        $this->assertSame(2, HookToken::count(), 'Nothing was deleted.');

        $this->assertTrue($this->tokens()->revoke($this->flow, 'github'));
        $this->assertSame(['stripe'], HookToken::pluck('name')->all());
        $this->assertFalse($this->tokens()->revoke($this->flow, 'github'));
    }

    public function test_a_token_finds_its_row_and_its_flows_slug_in_one_statement()
    {
        [$row, $token] = $this->tokens()->make($this->flow, 'github');

        $found = null;
        $statements = $this->statements(function () use (&$found, $token) {
            $found = $this->tokens()->find($token);
        });
        $this->assertNotNull($found, 'The token finds its row.');
        $this->assertTrue($row->is($found));
        $this->assertSame('decide', $found->flow_slug);
        $this->assertCount(1, $statements);
        $this->assertStringContainsString('plexus_hook_tokens', $statements[0]['sql']);
        $this->assertContains(hash('sha256', $token), $statements[0]['bindings']);
        $this->assertNotContains($token, $statements[0]['bindings']);

        // Of the right shape and never made: the same one statement, and nothing.
        $never = Tokens::PREFIX.str_repeat('a', 40);
        $found = 'unset';
        $statements = $this->statements(function () use (&$found, $never) {
            $found = $this->tokens()->find($never);
        });
        $this->assertNull($found);
        $this->assertCount(1, $statements);

        // Not of the shape: nothing, and no statement at all.
        $changed = substr($token, 0, 10).'-'.substr($token, 11);
        foreach (['plx_short', '', $token.' ', 'PLX_'.substr($token, 4), $changed, substr($token, 4), $token."\n"] as $misshapen) {
            $found = 'unset';
            $statements = $this->statements(function () use (&$found, $misshapen) {
                $found = $this->tokens()->find($misshapen);
            });
            $this->assertNull($found, 'A string of another shape finds nothing: '.strlen($misshapen));
            $this->assertSame([], $statements, 'And it asks the database nothing.');
        }

        $this->assertTrue($this->tokens()->revoke($this->flow, 'github'));
        $this->assertNull($this->tokens()->find($token), 'A revoked token finds nothing.');
    }

    public function test_last_used_is_written_at_most_once_a_minute_and_by_that_column_alone()
    {
        $this->travelTo('2026-12-04 18:02:00');
        [, $token] = $this->tokens()->make($this->flow, 'github');
        $row = $this->tokens()->find($token);
        $this->assertNotNull($row, 'The token finds its row.');

        $statements = $this->statements(fn () => $this->tokens()->used($row));
        $this->assertCount(1, $statements);
        $this->assertMatchesRegularExpression('/^update .plexus_hook_tokens. set .last_used_at. = \? where (.plexus_hook_tokens.\.)?.id. = \?$/i', $statements[0]['sql']);
        $this->assertSame('2026-12-04 18:02:00', DB::table('plexus_hook_tokens')->value('last_used_at'));

        $this->travelTo('2026-12-04 18:02:59');
        $this->assertSame([], $this->statements(fn () => $this->tokens()->used($row)), 'Fifty-nine seconds on, nothing is written.');

        $this->travelTo('2026-12-04 18:03:01');
        $this->assertCount(1, $this->statements(fn () => $this->tokens()->used($row)), 'Sixty-one seconds on, one write.');
        $this->assertSame('2026-12-04 18:03:01', DB::table('plexus_hook_tokens')->value('last_used_at'));

        // A row deleted since: no throw, and no row made.
        $this->tokens()->revoke($this->flow, 'github');
        $this->travelTo('2026-12-04 18:30:00');
        $this->tokens()->used($row);
        $this->assertSame(0, HookToken::count());
    }

    public function test_the_hash_is_the_sha_256_in_lower_hex_and_a_flows_tokens_are_listed_by_id()
    {
        $this->assertSame(hash('sha256', 'abc'), Tokens::hash('abc'));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', Tokens::hash('abc'));

        $this->tokens()->make($this->flow, 'zeta');
        $this->tokens()->make($this->other(), 'elsewhere');
        $this->tokens()->make($this->flow, 'alpha');

        $this->assertSame(['zeta', 'alpha'], $this->tokens()->of($this->flow)->pluck('name')->all());
    }
}
