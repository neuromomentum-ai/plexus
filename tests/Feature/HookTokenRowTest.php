<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Tests\Support\QueuedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

class HookTokenRowTest extends TestCase
{
    use QueuedFlow;
    use RefreshDatabase;

    private function token(Flow $flow, string $name, ?string $secret = null): HookToken
    {
        return HookToken::create([
            'flow_id' => $flow->getKey(), 'name' => $name, 'token_hash' => hash('sha256', $secret ?? $flow->slug.$name),
            'last_four' => 'abcd', 'author' => 'console', 'created_at' => now(),
        ]);
    }

    /** A row made where a failure of the table is an assertion's, not an error: for the tests that hold the model's own shape. */
    private function madeOrFailed(Flow $flow, string $name): HookToken
    {
        try {
            return $this->token($flow, $name);
        } catch (QueryException $thrown) {
            $this->fail('The row could not be made: '.$thrown->getMessage());
        }
    }

    private function other(): Flow
    {
        return Flow::create(['slug' => 'other', 'name' => 'Other']);
    }

    public function test_a_flow_deleted_takes_its_tokens_with_it_and_another_flows_stay()
    {
        $this->decide();
        $other = $this->other();
        $this->token($this->flow, 'github');
        $this->token($this->flow, 'stripe');
        $kept = $this->token($other, 'github');
        $this->assertSame(3, HookToken::query()->count());

        try {
            $this->flow->delete();
        } catch (QueryException $thrown) {
            // Without the cascade the foreign key refuses the delete: the count below is what says so.
        }

        $this->assertSame([$kept->getKey()], HookToken::query()->pluck('id')->all(), 'The flow\'s tokens went with it.');
    }

    public function test_a_hash_is_held_once_and_a_name_once_in_its_flow()
    {
        $this->decide();
        $other = $this->other();
        $this->token($this->flow, 'github', 'one');

        $refused = function (callable $make) {
            try {
                DB::transaction($make);
            } catch (QueryException) {
                return true;
            }

            return false;
        };

        $this->assertTrue($refused(fn () => $this->token($this->flow, 'stripe', 'one')), 'One hash twice in a flow.');
        $this->assertTrue($refused(fn () => $this->token($other, 'github', 'one')), 'One hash in two flows.');
        $this->assertTrue($refused(fn () => $this->token($this->flow, 'github', 'two')), 'One name twice in a flow.');
        $this->assertFalse($refused(fn () => $this->token($other, 'github', 'two')), 'The same name in two flows is taken.');
        $this->assertSame(2, HookToken::query()->count());
    }

    public function test_an_id_is_never_given_twice()
    {
        // The key `hook:{id}:…` rests on it: a new token must never inherit a revoked one's keys.
        $this->decide();
        $this->token($this->flow, 'a');
        $this->token($this->flow, 'b');
        $last = $this->token($this->flow, 'c');
        $lastId = $last->getKey();
        $last->delete();

        $fourth = $this->token($this->flow, 'd');

        $this->assertGreaterThan($lastId, $fourth->getKey());
    }

    public function test_the_hash_is_hidden_the_dates_are_dates_and_a_use_writes_one_column()
    {
        $this->decide();
        $row = $this->madeOrFailed($this->flow, 'github');

        $this->assertArrayNotHasKey('token_hash', $row->toArray());
        $this->assertArrayNotHasKey('token_hash', $row->fresh()->toArray());
        $this->assertStringNotContainsString('token_hash', json_encode($row));
        $this->assertStringNotContainsString('token_hash', json_encode($row->fresh()));

        $row = $row->fresh();
        $this->assertInstanceOf(\DateTimeInterface::class, $row->created_at);
        $created = $row->created_at->toDateTimeString();
        $this->assertNull($row->last_used_at);

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $row->last_used_at = now();
        $row->save();

        $updates = array_values(array_filter($statements, fn (string $sql) => str_starts_with($sql, 'update')));
        $this->assertCount(1, $updates);
        $this->assertMatchesRegularExpression('/^update [`"]plexus_hook_tokens[`"] set [`"]last_used_at[`"] = \? where/', $updates[0]);
        $this->assertStringNotContainsString('updated_at', $updates[0]);

        $row = $row->fresh();
        $this->assertSame($created, $row->created_at->toDateTimeString());
        $this->assertInstanceOf(\DateTimeInterface::class, $row->last_used_at);
    }

    public function test_a_flows_tokens_are_read_by_id()
    {
        $this->decide();
        $other = $this->other();
        $b = $this->token($this->flow, 'b');
        $a = $this->token($this->flow, 'a');
        $this->token($other, 'c');

        $this->assertSame([$b->getKey(), $a->getKey()], $this->flow->hookTokens->pluck('id')->all());
        $this->assertTrue($a->flow->is($this->flow));
    }
}
