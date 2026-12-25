<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Dashboard\Resources\ChainResource;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The chain of runs that one run belongs to, as the key `chain` of that run's read. */
class RunChainEndpointTest extends TestCase
{
    use ClosureFlow;
    use RefreshDatabase;
    use WithoutChainMigration;
    use WithoutForeignKeys;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->travelTo('2026-12-13 10:42:30');
        // Whether the two tables are there is asked of the schema once and remembered, so it is asked before counting.
        Wait::migrated();
        Listener::migrated();
    }

    /**
     * The columns of a run of the flow, started by $starter or by no run.
     *
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    private function columns(Flow $flow, ?Run $starter = null, array $columns = []): array
    {
        return $columns + ($starter === null ? [] : Origin::of($starter)->columns()) + [
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'manual',
            'status' => 'done', 'input' => [], 'started_at' => '2026-12-13 10:42:00', 'finished_at' => '2026-12-13 10:42:02',
        ];
    }

    /** @param  array<string, mixed>  $columns */
    private function ran(Flow $flow, ?Run $starter = null, array $columns = []): Run
    {
        return Run::create($this->columns($flow, $starter, $columns));
    }

    /** So many runs that $starter started, stored past the model. */
    private function manyRan(Flow $flow, Run $starter, int $times): void
    {
        foreach (array_chunk(array_fill(0, $times, $this->columns($flow, $starter, ['input' => '{}'])), 500) as $rows) {
            Run::query()->insert($rows);
        }
    }

    /** @return array<string, mixed>|null */
    private function chain(Run $run): ?array
    {
        return $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('chain');
    }

    /** @return list<string> the statements that the chain of the run's read makes */
    private function statements(Run $run): array
    {
        $connection = $run->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $this->app->make(ChainResource::class)->of($run->fresh());
        $connection->disableQueryLog();

        // Without the read of the run itself.
        return array_slice(array_column($connection->getQueryLog(), 'query'), 1);
    }

    /** @return list<int> */
    private function idsOf(Run ...$runs): array
    {
        return array_map(fn (Run $run) => $run->getKey(), $runs);
    }

    // Fails without: null for a run alone, so that its page shows no chain; and the budget asked only of a chain
    public function test_a_run_nothing_started_that_started_nothing_has_no_chain_and_costs_one_statement(): void
    {
        $flow = $this->flowThat('plain', null, ['chain_budget' => 0.5]);
        $run = $this->ran($flow, null, ['triggered_by' => 'chat']);
        $this->ran($flow);

        $this->assertNull($this->chain($run));
        $this->assertCount(1, $this->statements($run));
    }

    // Fails without: the key `chain` of the run's read, each of its keys and each key of a row
    public function test_the_first_run_of_a_chain_reads_its_chain(): void
    {
        $order = $this->flowThat('order-follow-up', null, ['chain_budget' => 0.5]);
        $mail = $this->flowThat('mail');
        $first = $this->ran($order, null, [
            'triggered_by' => 'record', 'caller' => 'record:orders', 'queued_at' => '2026-12-13 10:41:58', 'duration_ms' => 2100, 'cost_usd' => 0.0031,
        ]);
        Step::create(['run_id' => $first->getKey(), 'sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'model' => 'm', 'started_at' => now()]);
        $second = $this->ran($mail, $first, ['cost_usd' => 0.0052]);
        $third = $this->ran($mail, $first, ['status' => 'failed', 'failure' => 'provider', 'cost_usd' => 0.0021]);
        $refused = $this->ran($order, $first, [
            'status' => 'refused', 'failure' => 'chain_budget', 'triggered_by' => 'event', 'caller' => 'event:order-paid',
            'queued_at' => '2026-12-13 10:42:03', 'started_at' => '2026-12-13 10:42:03', 'finished_at' => '2026-12-13 10:42:03',
        ]);
        $deep = $this->ran($order, $second, ['cost_usd' => 0.0038]);
        $playing = $this->ran($order, $second, ['status' => 'running', 'started_at' => '2026-12-13 10:42:05', 'finished_at' => null]);
        $queued = $this->ran($mail, $third, ['status' => 'queued', 'queued_at' => '2026-12-13 10:42:06', 'started_at' => '2026-12-13 10:42:06', 'finished_at' => null]);

        $chain = $this->chain($first);

        $rows = $chain['rows'];
        unset($chain['rows']);
        $this->assertSame([
            'first' => $first->getKey(),
            'began_at' => '2026-12-13T10:41:58+00:00',
            'read_at' => '2026-12-13T10:42:30+00:00',
            'starter' => null,
            'runs' => 7,
            'deepest' => 2,
            'unended' => 'running',
            'whole' => true,
            'more' => 0,
            'spent_usd' => '0.0142',
            'partial' => true,
            'budget' => ['usd' => '0.50', 'flow' => ['slug' => 'order-follow-up', 'name' => 'Order-follow-up'], 'default' => false],
            'reached' => false,
        ], $chain);
        $this->assertSame([
            'id' => $first->getKey(), 'origin' => null, 'depth' => 0, 'flow' => ['slug' => 'order-follow-up', 'name' => 'Order-follow-up'],
            'status' => 'done', 'failure' => null, 'expired' => false, 'triggered_by' => 'record', 'caller' => 'record:orders',
            'at' => '2026-12-13T10:41:58+00:00', 'started_at' => '2026-12-13T10:42:00+00:00', 'finished_at' => '2026-12-13T10:42:02+00:00',
            'duration_ms' => 2100, 'cost_usd' => '0.003100', 'called_model' => true,
        ], $rows[0]);
        $this->assertSame([
            'id' => $refused->getKey(), 'origin' => $first->getKey(), 'depth' => 1, 'flow' => ['slug' => 'order-follow-up', 'name' => 'Order-follow-up'],
            'status' => 'refused', 'failure' => 'chain_budget', 'expired' => false, 'triggered_by' => 'event', 'caller' => 'event:order-paid',
            'at' => '2026-12-13T10:42:03+00:00', 'started_at' => '2026-12-13T10:42:03+00:00', 'finished_at' => '2026-12-13T10:42:03+00:00',
            'duration_ms' => null, 'cost_usd' => null, 'called_model' => false,
        ], $rows[3]);
        $this->assertSame([
            [$first->getKey(), null, 0], [$second->getKey(), $first->getKey(), 1], [$third->getKey(), $first->getKey(), 1], [$refused->getKey(), $first->getKey(), 1],
            [$deep->getKey(), $second->getKey(), 2], [$playing->getKey(), $second->getKey(), 2], [$queued->getKey(), $third->getKey(), 2],
        ], array_map(fn (array $row) => [$row['id'], $row['origin'], $row['depth']], $rows));

        $inside = $this->chain($deep);
        $this->assertSame([$first->getKey(), $second->getKey(), $rows], [$inside['first'], $inside['starter'], $inside['rows']]);
    }

    /** @return array<string, array{0: list<array{0: string, 1: string}>, 1: ?string}> the runs' statuses and starts, what is said */
    public static function statuses(): array
    {
        $now = '2026-12-13 10:42:20';

        return [
            'played before all' => [[['queued', $now], ['waiting', $now], ['running', $now]], 'running'],
            'waiting before queued' => [[['queued', $now], ['waiting', $now], ['done', $now]], 'waiting'],
            'queued' => [[['queued', '2026-12-13 09:00:00'], ['queued', $now], ['failed', $now]], 'queued'],
            'queued past its minutes' => [[['queued', '2026-12-13 09:00:00'], ['done', $now]], null],
            'all ended' => [[['done', $now], ['failed', $now], ['refused', $now]], null],
        ];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $statuses
     */
    // Fails without: `unended`, or a run queued past its minutes counted as one that is still to be played
    #[DataProvider('statuses')]
    public function test_unended_names_the_first_of_running_waiting_and_queued(array $statuses, ?string $said): void
    {
        $flow = $this->flowThat('plain');
        $first = $this->ran($flow);
        foreach ($statuses as [$status, $at]) {
            $this->ran($flow, $first, ['status' => $status, 'started_at' => $at]);
        }

        $this->assertSame($said, $this->chain($first)['unended']);
    }

    // Fails without: the budget of the chain's first flow, the application's default in its place, and none
    public function test_the_budget_is_the_first_runs_flows(): void
    {
        $first = $this->ran($this->flowThat('strict', null, ['chain_budget' => 0.25]));
        $inside = $this->ran($this->flowThat('other', null, ['chain_budget' => 9]), $first);
        $strict = ['slug' => 'strict', 'name' => 'Strict'];
        $this->assertSame(['usd' => '0.25', 'flow' => $strict, 'default' => false], $this->chain($inside)['budget']);

        $first->flow->update(['settings' => []]);
        $this->assertNull($this->chain($inside)['budget']);

        config(['plexus.chain.budget' => 2]);
        $this->assertSame(['usd' => '2.00', 'flow' => $strict, 'default' => true], $this->chain($inside)['budget']);
    }

    // Fails without: `reached`, true at the budget, and false where nothing bounds the chain
    public function test_reached_says_when_the_chain_spent_its_budget(): void
    {
        $flow = $this->flowThat('plain', null, ['chain_budget' => 0.8]);
        $first = $this->ran($flow, null, ['cost_usd' => 0.1]);
        $this->ran($flow, $first, ['cost_usd' => 0.699999]);
        $this->assertFalse($this->chain($first)['reached']);

        $this->ran($flow, $first, ['cost_usd' => 0.000001]);
        $this->assertTrue($this->chain($first)['reached']);

        $flow->update(['settings' => []]);
        $this->assertFalse($this->chain($first)['reached']);
    }

    /** @return array<string, array{0: list<array{0: ?string, 1: ?float}>, 1: bool}> the steps of a run of the chain, each its model and its cost */
    public static function steps(): array
    {
        return [
            'a model with no price' => [[['priced', 0.1], ['unpriced', null]], true],
            'a step that called no model' => [[['priced', 0.1], [null, null]], false],
            'every model priced' => [[['priced', 0.1], ['priced', 0.0]], false],
        ];
    }

    /** @param  list<array{0: ?string, 1: ?float}>  $steps */
    // Fails without: `partial`, true where a step of any run of the chain holds a model and no cost, and of no other chain
    #[DataProvider('steps')]
    public function test_partial_says_that_a_model_call_of_the_chain_has_no_price(array $steps, bool $partial): void
    {
        $flow = $this->flowThat('plain');
        $first = $this->ran($flow);
        $started = $this->ran($flow, $first);
        foreach ($steps as $index => [$model, $cost]) {
            Step::create(['run_id' => $started->getKey(), 'sequence' => $index + 1, 'node_id' => 'decide', 'type' => 'agent', 'model' => $model, 'cost_usd' => $cost, 'started_at' => now()]);
        }
        $other = $this->ran($flow, $this->ran($flow));
        Step::create(['run_id' => $other->getKey(), 'sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'model' => 'unpriced', 'started_at' => now()]);

        $this->assertSame([$partial, $partial], [$this->chain($first)['partial'], $this->chain($started)['partial']]);
    }

    // Fails without: Chain::budget() naming the columns it reads: a flow's stored cases may be long
    public function test_the_flow_of_the_budget_is_not_read_whole(): void
    {
        $flow = $this->flowThat('plain', null, ['chain_budget' => 0.8]);
        $first = $this->ran($flow);
        $this->ran($flow, $first);

        $this->assertSame([], preg_grep('/^select \*/', $this->statements($first)));
    }

    // Fails without: the part of a big chain: the line from its first run to this one, 20 it started, and how many more
    public function test_a_chain_of_more_than_fifty_is_answered_in_part(): void
    {
        $flow = $this->flowThat('plain');
        $first = $this->ran($flow);
        $middle = $this->ran($flow, $first);
        $beside = $this->ran($flow, $first);
        $own = $this->ran($flow, $middle);
        $this->manyRan($flow, $own, 61);
        $started = Run::query()->where('origin_run_id', $own->getKey())->orderBy('id')->get();
        // What a run it started has started is no part of what is shown.
        $this->manyRan($flow, $started[0], 7);
        $this->manyRan($flow, $beside, 240);

        $chain = $this->chain($own);

        $this->assertSame([312, 4, false, 41], [$chain['runs'], $chain['deepest'], $chain['whole'], $chain['more']]);
        $this->assertSame([...$this->idsOf($first, $middle, $own), ...$started->take(20)->modelKeys()], array_column($chain['rows'], 'id'));
    }

    // Fails without: ChainResource::WHOLE as the size up to which a chain is whole, and `more` 0 where 20 or fewer were started
    public function test_fifty_is_whole_and_fifty_one_is_not(): void
    {
        $flow = $this->flowThat('plain');
        $first = $this->ran($flow);
        $second = $this->ran($flow, $first);
        $this->manyRan($flow, $second, 48);
        $of = function (Run $run) {
            $chain = $this->chain($run);

            return [$chain['whole'], $chain['more'], count($chain['rows'])];
        };
        $this->assertSame([true, 0, 50], $of($first));

        $this->manyRan($flow, $second, 1);
        $this->assertSame([[false, 0, 2], [false, 29, 22]], [$of($first), $of($second)]);
    }

    // Fails without: as many statements for a chain of thousands as for one of hundreds, and fewer for a small one
    public function test_the_read_of_a_big_chain_makes_as_many_statements_as_of_a_bigger_one(): void
    {
        $flow = $this->flowThat('plain');
        $first = $this->ran($flow);
        $own = $this->ran($flow, $this->ran($flow, $first));
        // The sums, the budget's flow, the unpriced call, the rows and their flows.
        $this->assertCount(5, $this->statements($own));

        $counts = [];
        foreach ([309, 2688] as $more) {
            $this->manyRan($flow, $own, $more);
            $counts[] = count($this->statements($own));
        }

        // And the run between the first and this one, and the runs it started.
        $this->assertSame([7, 7], $counts);
    }

    // Fails without: one statement for each run between the first and this one, and a walk that ends where a chain may not go
    public function test_the_walk_to_the_first_run_goes_as_far_as_a_chain_may_be_deep(): void
    {
        $flow = $this->flowThat('plain');
        $line = [$this->ran($flow)];
        $this->manyRan($flow, $line[0], 50);
        foreach (range(1, PlexusConfig::CHAIN_DEEPEST + 5) as $depth) {
            $line[$depth] = $this->ran($flow, $line[$depth - 1]);
        }
        $deepest = $line[PlexusConfig::CHAIN_DEEPEST];

        $rows = array_column($this->chain($deepest)['rows'], 'id');
        $this->assertSame($this->idsOf(...array_slice($line, 0, PlexusConfig::CHAIN_DEEPEST + 2)), $rows);
        // Beside the walk: the sums, the runs it started, the rows, their flows, the budget's flow and the unpriced call.
        $this->assertSame([6, 6, 7, 6 + 19, 6 + 20], array_map(fn (Run $run) => count($this->statements($run)), [$line[0], $line[1], $line[2], $deepest, end($line)]));
    }

    // Fails without: the rows of a big chain read among the runs of that chain alone
    public function test_a_run_of_another_chain_is_no_row_of_a_big_one(): void
    {
        $flow = $this->flowThat('plain');
        // Its starter is stored and its chain is not, so its chain begins with it.
        $first = $this->ran($flow, null, ['origin_run_id' => $this->ran($flow)->getKey(), 'origin_depth' => 1]);
        $this->manyRan($flow, $first, 60);

        $chain = $this->chain($first);

        $this->assertSame([61, $first->getKey(), 21], [$chain['runs'], $chain['rows'][0]['id'], count($chain['rows'])]);
    }

    // Fails without: `read_at` taken after the rows, so that no run in them started after it
    public function test_the_read_is_dated_after_its_rows(): void
    {
        $flow = $this->flowThat('plain');
        $first = $this->ran($flow);
        $this->ran($flow, $first);
        $first->getConnection()->listen(fn (QueryExecuted $query) => str_contains($query->sql, 'called_model') ? $this->travelTo('2026-12-13 10:42:33') : null);

        $this->assertSame('2026-12-13T10:42:33+00:00', $this->chain($first)['read_at']);
    }

    // Fails without: a chain that outlives its first run, bounded by the application's default alone
    public function test_a_chain_whose_first_run_is_gone_reads_what_remains(): void
    {
        config(['plexus.chain.budget' => 2]);
        $flow = $this->flowThat('plain', null, ['chain_budget' => 0.5]);
        $first = $this->ran($flow);
        $second = $this->ran($flow, $first, ['cost_usd' => 0.25]);
        $third = $this->ran($flow, $second);
        $id = $first->getKey();
        $first->delete();

        $chain = $this->chain($third);

        $this->assertSame([$id, null, 2, '0.25'], [$chain['first'], $chain['began_at'], $chain['runs'], $chain['spent_usd']]);
        $this->assertSame(['usd' => '2.00', 'flow' => null, 'default' => true], $chain['budget']);
        $this->assertSame([[$second->getKey(), $id], [$third->getKey(), $second->getKey()]], array_map(fn (array $row) => [$row['id'], $row['origin']], $chain['rows']));
    }

    // Fails without: a chain for a run that was started, though no other run of its chain is stored
    public function test_a_started_run_left_alone_has_a_chain(): void
    {
        $flow = $this->flowThat('plain');
        $first = $this->ran($flow);
        $second = $this->ran($flow, $first);
        $first->delete();

        $this->assertSame(1, $this->chain($second)['runs']);
    }

    // Fails without: the first run among the rows of a big chain, though a run on the way to it is no longer stored
    public function test_a_gap_in_a_big_chain_keeps_its_first_run_and_the_origin_in_the_row(): void
    {
        $flow = $this->flowThat('plain');
        $first = $this->ran($flow);
        $middle = $this->ran($flow, $first);
        $own = $this->ran($flow, $middle);
        $this->manyRan($flow, $first, 60);
        $middle->delete();

        $chain = $this->chain($own);

        $this->assertSame('2026-12-13T10:42:00+00:00', $chain['began_at']);
        $this->assertSame([[$first->getKey(), null], [$own->getKey(), $middle->getKey()]], array_map(fn (array $row) => [$row['id'], $row['origin']], $chain['rows']));
    }

    // Fails without: a row that reads no slug or name of a flow that is gone
    public function test_a_run_whose_flow_is_gone_has_no_flow_in_its_row(): void
    {
        $first = $this->ran($this->flowThat('plain'));
        // A flow takes its runs with it, so the run is stored with the id of no flow.
        $this->withoutForeignKeys(fn () => $this->ran($first->flow, $first, ['flow_id' => $first->flow_id + 1000]));

        $this->assertSame([['slug' => 'plain', 'name' => 'Plain'], null], array_column($this->chain($first)['rows'], 'flow'));
    }

    // Fails without: Listener::migrated() asked before the column is named
    public function test_before_the_migration_no_run_has_a_chain_and_no_statement_names_the_column(): void
    {
        $run = $this->ran($this->flowThat('plain'));

        $this->withoutChainMigration(function () use ($run) {
            $connection = $run->getConnection();
            $connection->flushQueryLog();
            $connection->enableQueryLog();

            $this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->assertJsonPath('chain', null);
            $this->assertStringNotContainsString('chain_run_id', implode("\n", array_column($connection->getQueryLog(), 'query')));
        });
    }
}
