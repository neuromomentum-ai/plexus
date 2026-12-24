<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What a chain of runs may spend: a start or a queued run of a chain that spent it is refused with `chain_budget`. */
class ChainBudgetTest extends TestCase
{
    use ClosureFlow;
    use RefreshDatabase;
    use WaitingFlow;
    use WithoutChainMigration;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    /** A stored run of the flow that spent $cost: the first of a chain, or one of the chain $first began. */
    private function ran(Flow $flow, float $cost, ?Run $first = null): Run
    {
        return Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'manual',
            'status' => 'done', 'input' => ['text' => 'Hi'], 'cost_usd' => $cost, 'started_at' => now(), 'finished_at' => now(),
        ] + ($first === null ? [] : ['origin_run_id' => $first->getKey(), 'origin_depth' => 1, 'chain_run_id' => $first->getKey()]));
    }

    /** What $start answers while $starter is played. */
    private function inside(Run $starter, Closure $start): mixed
    {
        return $this->app->make(Playing::class)->during($starter, $start);
    }

    private function queueInside(Run $starter, string $slug = 'plain'): Run
    {
        return $this->inside($starter, fn () => $this->plexus()->queue($slug, ['text' => 'Hi']));
    }

    private function sentence(string $budget, string $spent, string $bound): string
    {
        return "The chain this run would join may spend {$budget} USD and has spent {$spent} USD. The bound is {$bound}.";
    }

    private function assertRefusedByTheBudget(Run $run, ?string $sentence = null): void
    {
        $this->assertSame(['refused', 'chain_budget'], [$run->status, $run->failure]);
        if ($sentence !== null) {
            $this->assertSame(['text' => $sentence], $run->output);
        }
    }

    /** @return list<int> the three columns of the run's origin */
    private function originOf(Run $run): array
    {
        return array_map(fn (string $column) => (int) $run->getAttribute($column), ['origin_run_id', 'origin_depth', 'chain_run_id']);
    }

    /** A chain of the flow `plain`, whose first run spent $first and whose second spent $second. */
    private function chainOf(float $first, float $second, array $settings = ['chain_budget' => 0.5]): Run
    {
        $flow = $this->flowThat('plain', null, $settings);
        $began = $this->ran($flow, $first);

        return $this->ran($flow, $second, $began);
    }

    // Fails without: Chain::refusal() asking what the chain has spent, the first run included
    public function test_a_start_that_would_join_a_chain_that_spent_its_budget_is_refused(): void
    {
        Event::fake([RunEnded::class]);
        $second = $this->chainOf(0.3, 0.21);

        $refused = $this->queueInside($second);

        $this->assertFalse($refused->exists);
        $this->assertRefusedByTheBudget($refused, $this->sentence('0.50', '0.51', 'the chain budget of the flow plain'));
        $this->assertSame([$second->getKey(), 2, $second->chain_run_id], $this->originOf($refused));
        $this->assertSame(2, Run::count());
        Queue::assertNothingPushed();
        Event::assertNotDispatched(RunEnded::class);
    }

    // Fails without: the spend compared with the budget, so that a chain that spent less still starts runs
    public function test_under_the_budget_it_starts(): void
    {
        $this->assertSame('queued', $this->queueInside($this->chainOf(0.3, 0.19))->status);
    }

    // Fails without: the budget reached by a sum that is equal to it
    public function test_at_the_budget_it_is_refused(): void
    {
        $this->assertRefusedByTheBudget($this->queueInside($this->chainOf(0.3, 0.2)));
    }

    /** @return array<string, array{0: float, 1: float, 2: bool}> the sum, the budget, whether it is reached */
    public static function sums(): array
    {
        return [
            'a float sum a hair under' => [0.1 + 0.7, 0.8, true],
            'a millionth under' => [0.499999, 0.5, false],
            'over' => [0.500001, 0.5, true],
            'a budget too large for an int of millionths' => [0.5, 1e13, false],
        ];
    }

    // Fails without: Chain::reached() comparing in millionths of a dollar
    #[DataProvider('sums')]
    public function test_a_budget_is_reached_to_the_millionth(float $spent, float $budget, bool $reached): void
    {
        $this->assertSame($reached, Chain::reached($spent, $budget));
    }

    // Fails without: Chain::budget() reading the flow of the chain's first run, not that of the run asked for
    public function test_the_budget_is_the_one_of_the_flow_that_began_the_chain(): void
    {
        $strict = $this->flowThat('strict', null, ['chain_budget' => 0.01]);
        $free = $this->ran($this->flowThat('free'), 0.2);
        $this->assertSame('queued', $this->queueInside($free, 'strict')->status);

        $rich = $this->flowThat('rich', null, ['chain_budget' => 100]);
        $tight = $this->ran($strict, 0.2);
        $this->assertRefusedByTheBudget($this->queueInside($tight, 'rich'), $this->sentence('0.01', '0.20', 'the chain budget of the flow strict'));
    }

    // Fails without: PlexusConfig::chainBudget() where the first run's flow sets no chain budget
    public function test_the_applications_default_bounds_a_flow_that_sets_none(): void
    {
        config(['plexus.chain.budget' => 0.4]);

        $this->assertRefusedByTheBudget($this->queueInside($this->chainOf(0.3, 0.21, [])), $this->sentence('0.40', '0.51', 'plexus.chain.budget'));
    }

    // Fails without: the flow's own chain budget read before the application's default
    public function test_a_flows_own_sum_goes_before_the_default(): void
    {
        config(['plexus.chain.budget' => 0.01]);

        $this->assertSame('queued', $this->queueInside($this->chainOf(0.3, 0.1))->status);
    }

    /** @return array<string, array{0: string, 1: float, 2: string}> what is stored, the default, the status answered */
    public static function unsound(): array
    {
        return [
            'a string of a number' => ['{"chain_budget":"9"}', 0.4, 'refused'],
            'nothing' => ['{"chain_budget":0}', 5.0, 'queued'],
        ];
    }

    // Fails without: a stored chain budget read by Settings::aboveNothing(), else the default
    #[DataProvider('unsound')]
    public function test_a_chain_budget_stored_past_the_check_counts_as_none(string $settings, float $default, string $status): void
    {
        config(['plexus.chain.budget' => $default]);
        $second = $this->chainOf(0.3, 0.21, []);
        DB::table('plexus_flows')->where('slug', 'plain')->update(['settings' => $settings]);

        $this->assertSame($status, $this->queueInside($second)->status);
    }

    // Fails without: nothing summed where there is no budget, and the budget read in one statement
    public function test_with_no_budget_nowhere_nothing_is_summed(): void
    {
        $second = $this->chainOf(0.3, 0.21, []);
        $sent = [];
        DB::listen(function ($query) use (&$sent) {
            $sent[] = $query->sql;
        });

        $this->assertSame('queued', $this->queueInside($second)->status);

        $this->assertCount(1, preg_grep('/plexus_flows.*\(select.*plexus_runs/', $sent));
        $this->assertSame([], array_values(preg_grep('/sum\(/i', $sent)));
    }

    // Fails without: Chain::refusal() answering null for no origin
    public function test_a_run_nothing_started_is_asked_nothing(): void
    {
        config(['plexus.chain.budget' => 0.01]);
        $this->flowThat('plain', null, ['chain_budget' => 0.01]);
        $sent = [];
        DB::listen(function ($query) use (&$sent) {
            $sent[] = $query->sql;
        });

        $this->assertSame('done', $this->plexus()->run('plain', ['text' => 'Hi'])->status);
        $this->assertSame('queued', $this->plexus()->queue('plain', ['text' => 'Hi'])->status);

        $this->assertSame([], array_values(preg_grep('/chain_run_id|sum\(/i', $sent)));
    }

    // Fails without: the budget's refusal taking the way of the depth bound's in run(), which writes the thread's entry
    public function test_plexus_run_answers_the_refusal_unsaved_and_on_a_thread_keeps_a_refused_entry(): void
    {
        $talks = $this->flowThat('talks', null, ['chain_budget' => 0.5], 'trigger.chat');
        $began = $this->ran($talks, 0.5);

        $refused = $this->inside($began, fn () => $this->plexus()->run('talks', ['text' => 'Hi'], $this->plexus()->thread('talks', 't')));

        $this->assertFalse($refused->exists);
        $this->assertRefusedByTheBudget($refused);
        $this->assertSame([['refused', 'chain_budget']], ThreadEntry::query()->get()->map(fn (ThreadEntry $entry) => [$entry->kind, $entry->data['reason']])->all());
    }

    // Fails without: ask() giving the budget's refusal to refuse() where it is told to keep one
    public function test_a_start_kept_when_refused_is_stored_once_with_its_origin(): void
    {
        $raised = [];
        Event::listen(RunEnded::class, function (RunEnded $event) use (&$raised) {
            $raised[] = $event->run->getKey();
        });
        $flow = $this->flowThat('plain', null, ['chain_budget' => 0.5]);
        $began = $this->ran($flow, 0.5);

        $stored = $this->app->make(QueuedRuns::class)->ask($flow, ['text' => 'Hi'], keepRefused: true, origin: Origin::of($began));

        $this->assertRefusedByTheBudget($stored);
        $this->assertSame([$began->getKey(), 1, $began->getKey()], $this->originOf($stored));
        $this->assertSame(2, Run::count());
        $this->assertSame([$stored->getKey()], $raised);
    }

    // Fails without: the depth asked before the budget
    public function test_the_depth_bound_goes_first(): void
    {
        config(['plexus.chain.max_depth' => 1]);

        $this->assertSame('chain', $this->queueInside($this->chainOf(1.0, 1.0))->failure);
    }

    // Fails without: Chain::budget() answering the default alone, or null, where the first run's row is gone
    public function test_a_chain_whose_first_run_is_gone_is_bounded_by_the_default_alone(): void
    {
        $second = $this->chainOf(0.3, 0.21);
        Run::query()->whereKey($second->chain_run_id)->delete();

        $this->assertSame('queued', $this->queueInside($second)->status);

        config(['plexus.chain.budget' => 0.2]);
        $this->assertRefusedByTheBudget($this->queueInside($second), $this->sentence('0.20', '0.21', 'plexus.chain.budget'));
    }

    /** @return array<string, array{0: float, 1: string}> */
    public static function written(): array
    {
        return [
            'a half' => [0.5, '0.50'], 'four decimals' => [0.5021, '0.5021'], 'a whole' => [2.0, '2.00'],
            'three decimals' => [0.125, '0.125'], 'a small one' => [0.0142, '0.0142'],
            'six decimals' => [0.000001, '0.000001'], 'more than six' => [0.1234567, '0.123457'], 'nothing' => [0.0, '0.00'],
        ];
    }

    // Fails without: Chain::usd() trimming the zeros after the second decimal of six
    #[DataProvider('written')]
    public function test_sums_are_written_with_two_to_six_decimals(float $sum, string $text): void
    {
        $this->assertSame($text, Chain::usd($sum));
    }

    private function play(Run|int $run): Run
    {
        $id = $run instanceof Run ? $run->getKey() : $run;
        $this->app->make(QueuedRuns::class)->play($id, time(), 270);

        return Run::findOrFail($id);
    }

    // Fails without: play() asking Chain::again() of the run it takes
    public function test_sixty_runs_queued_before_any_spent_do_not_all_play(): void
    {
        $this->fake(...array_fill(0, 60, $this->answer('Yes.')));
        // One run of this flow costs 0.000002 USD, so five of them cost the budget.
        $this->decide(['chain_budget' => 0.00001]);
        $first = $this->ran($this->flow, 0);
        $this->inside($first, function () {
            for ($time = 0; $time < 60; $time++) {
                $this->plexus()->queue('decide', ['text' => 'Hi']);
            }
        });
        $queued = Run::query()->where('status', 'queued')->orderBy('id')->pluck('id');
        $this->assertCount(60, $queued);
        $raised = 0;
        Event::listen(RunEnded::class, function () use (&$raised) {
            $raised++;
        });

        $played = $queued->map(fn (int $id) => $this->play($id));

        $this->assertSame(
            [...array_fill(0, 5, ['done', null]), ...array_fill(0, 55, ['refused', 'chain_budget'])],
            $played->map(fn (Run $run) => [$run->status, $run->failure])->all(),
        );
        $this->assertSame(['text' => $this->sentence('0.00001', '0.00001', 'the chain budget of the flow decide')], $played->last()->output);
        $this->assertSame(60, $raised);
    }

    // Fails without: the budget asked where a run is taken, and nowhere while it is played
    public function test_a_run_being_played_is_not_cut(): void
    {
        $flow = $this->flowThat('plain', function () {
            Run::query()->whereNull('chain_run_id')->sole()->update(['cost_usd' => 1]);
        }, ['chain_budget' => 0.5]);
        $queued = $this->queueInside($this->ran($flow, 0.1));

        $this->assertSame('done', $this->play($queued)->status);
    }

    // Fails without: WaitingRuns::resume() asking the fences alone, and not the chain's budget
    public function test_a_run_that_waited_is_resumed_whatever_the_chain_spent(): void
    {
        $this->waits(['chain_budget' => 0.5]);
        $began = $this->ran($this->flow, 0.1);
        $waiting = $this->play($this->queueInside($began, 'waits'));
        $this->assertSame('waiting', $waiting->status);
        $began->update(['cost_usd' => 1]);

        $wait = $this->waitOf($waiting);
        $this->plexus()->answer($wait, true, 'ada');
        $this->app->make(WaitingRuns::class)->resume($wait->getKey(), 270);

        $this->assertSame('done', $waiting->refresh()->status);
    }

    // Fails without: Chain::again() answering null for a run with no chain_run_id
    public function test_a_queued_run_that_began_its_chain_is_never_asked(): void
    {
        $flow = $this->flowThat('plain', null, ['chain_budget' => 0.01]);
        $this->ran($flow, 1);

        $this->assertSame('done', $this->play($this->plexus()->queue('plain', ['text' => 'Hi']))->status);
    }

    // Fails without: Chain::again() reading chain_run_id from getAttributes(), since a strict model throws for a missing one
    public function test_without_the_chain_migration_a_queued_run_is_played(): void
    {
        config(['plexus.chain.budget' => 0.01]);
        $this->flowThat('plain');

        $this->withoutChainMigration(function () {
            $queued = $this->plexus()->queue('plain', ['text' => 'Hi']);
            Model::preventAccessingMissingAttributes();
            try {
                $this->assertSame('done', $this->play($queued)->status);
            } finally {
                Model::preventAccessingMissingAttributes(false);
            }
        });
    }

    // Fails without: Listener::migrated() deciding whether a start has an origin, so that none is summed
    public function test_without_the_chain_migration_a_start_inside_a_run_is_asked_nothing(): void
    {
        config(['plexus.chain.budget' => 0.01]);
        $this->flowThat('plain');

        $this->withoutChainMigration(function () {
            $starter = (new Run)->forceFill(['id' => 40]);

            $this->assertSame('queued', $this->queueInside($starter)->status);
        });
    }
}
