<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\TestCase;

class BudgetTest extends TestCase
{
    use EndedRuns;
    use RefreshDatabase;

    private function imported(?array $budget, array $prices = ['m1' => ['input' => 1, 'output' => 1]], string $model = 'm1'): Version
    {
        config(['plexus.prices' => $prices]);
        $data = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $data['version']['graph']['nodes'][1]['config']['model'] = $model;
        $version = $this->app->make(Plexus::class)->import($data);
        $settings = ['refused' => ['budget' => 'Closed for today.', 'unpriced' => 'Not priced.']];
        if ($budget !== null) {
            $settings['budget'] = $budget;
        }
        $version->flow->update(['settings' => $settings, 'active_version_id' => $version->getKey()]);

        return $version->fresh('flow');
    }

    private function budget(array $over = []): array
    {
        return $over + ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0];
    }

    private function spent(Version $version, float $usd, string $by = 'api', string $status = 'done'): Run
    {
        $run = Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => $by,
            'status' => $status,
            'input' => [],
            'started_at' => now('UTC'),
        ]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => $usd, 'started_at' => now('UTC')]);

        return $run;
    }

    /** One run with one step that called $model, or no model, and cost $usd, or nothing known. */
    private function called(Version $version, ?float $usd, ?string $model, string $by = 'api', string $type = 'agent'): Run
    {
        $run = Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => $by,
            'status' => 'failed',
            'input' => [],
            'started_at' => now('UTC'),
        ]);
        $run->steps()->create([
            'sequence' => 1, 'node_id' => 'decide', 'type' => $type, 'model' => $model, 'cost_usd' => $usd,
            'failure' => 'provider', 'started_at' => now('UTC'),
        ]);

        return $run;
    }

    private function check(Version $version)
    {
        return $this->app->make(Fences::class)->check($version->flow, $version, null, 'a', null);
    }

    public function test_spend_under_the_day_limit_passes_and_at_it_refuses()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $this->spent($version, 0.9);
        $this->assertNull($this->check($version));

        $this->spent($version, 0.1);
        $refusal = $this->check($version);
        $this->assertSame('budget', $refusal->reason);
        $this->assertSame('Closed for today.', $refusal->text);
    }

    public function test_the_month_limit_counts_across_days()
    {
        $this->travelTo(now('UTC')->startOfMonth()->addDays(2)->addHours(12));
        $version = $this->imported($this->budget(['month' => 5.0]));
        $this->spent($version, 4.5);
        $this->travel(1)->days();
        $this->assertNull($this->check($version));

        $this->spent($version, 0.5);
        $this->travel(1)->days();
        $this->assertSame('budget', $this->check($version)->reason);
        $this->assertSame(5.0, round(Spend::of($version->flow, now('UTC')->startOfMonth()), 6));
        $this->assertSame(0.0, Spend::of($version->flow, now('UTC')->startOfDay()));
    }

    public function test_a_new_month_starts_with_nothing_spent()
    {
        $this->travelTo(now('UTC')->startOfMonth()->subHour());
        $version = $this->imported($this->budget(['month' => 1.0, 'day' => 5.0]));
        $this->spent($version, 2.0);
        $this->assertSame('budget', $this->check($version)->reason);

        $this->travel(2)->hours();
        $this->assertNull($this->check($version));
    }

    public function test_the_rate_converts_dollars_to_the_budgets_currency()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget(['day' => 1.0, 'usd_rate' => 0.9, 'currency' => 'EUR']));
        $this->spent($version, 1.0);
        $this->assertNull($this->check($version));

        $this->spent($version, 0.2);
        $this->assertSame('budget', $this->check($version)->reason);
    }

    public function test_an_evaluations_steps_are_not_in_the_spend()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $this->spent($version, 5.0, 'evaluation');

        $this->assertNull($this->check($version));
        $this->assertSame(0.0, Spend::of($version->flow, now('UTC')->startOfMonth()));
    }

    public function test_a_run_left_running_still_counts_what_its_steps_spent()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $this->spent($version, 1.5, 'api', 'running');

        $this->assertSame('budget', $this->check($version)->reason);
    }

    public function test_another_flows_spend_is_not_counted()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $data = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $data['flow']['slug'] = 'other';
        $other = $this->app->make(Plexus::class)->import($data);
        $this->spent($other, 5.0);

        $this->assertNull($this->check($version));
    }

    public function test_a_model_without_a_price_is_refused_only_when_there_is_a_budget()
    {
        $with = $this->imported($this->budget(), ['other' => ['input' => 1, 'output' => 1]]);
        $refusal = $this->check($with);
        $this->assertSame('unpriced', $refusal->reason);
        $this->assertSame('Not priced.', $refusal->text);

        $without = $this->imported(null, ['other' => ['input' => 1, 'output' => 1]]);
        $this->assertNull($this->check($without));
    }

    public function test_a_node_that_names_no_model_is_unpriced()
    {
        $version = $this->imported($this->budget());
        $graph = $version->graph;
        unset($graph['nodes'][1]['config']['model']);
        $version->graph = $graph;

        $this->assertSame('unpriced', $this->check($version)->reason);
    }

    public function test_unpriced_is_checked_before_the_budget()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget(), []);
        $this->spent($version, 5.0);

        $this->assertSame('unpriced', $this->check($version)->reason);
    }

    public function test_a_refused_run_makes_no_call_and_stores_no_row()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $fake = new FakeCaller;
        $this->app->instance(Caller::class, $fake);
        $version = $this->imported($this->budget());
        $this->spent($version, 2.0);
        $runs = Run::count();
        $steps = Step::count();

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'hi']);

        $this->assertSame('refused', $run->status);
        $this->assertSame('budget', $run->failure);
        $this->assertSame([], $fake->specs);
        $this->assertSame($runs, Run::count());
        $this->assertSame($steps, Step::count());
    }

    private function answered(string $model, ?string $requested = 'm1'): FakeCaller
    {
        $fake = new FakeCaller(new AgentResult('ok', ['kind' => 'answer', 'lang' => 'en', 'text' => 'Hi.'], [], 'stop', new Usage('anthropic', $model, 10, 5, 0, 0, $requested)));
        $this->app->instance(Caller::class, $fake);

        return $fake;
    }

    public function test_an_answered_model_with_no_price_fails_a_run_under_a_budget()
    {
        $this->imported($this->budget());
        $this->answered('mystery-1', null);

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'hi']);

        $this->assertSame('failed', $run->status);
        $this->assertSame('node', $run->failure);
        $this->assertStringContainsString('A model call could not be priced: mystery-1.', $run->error);
        $step = $run->steps()->where('node_id', 'decide')->first();
        $this->assertSame('node', $step->failure);
        $this->assertSame('mystery-1', $step->model);
        $this->assertSame(10, $step->input_tokens);
    }

    public function test_the_same_answer_without_a_budget_is_only_unpriced()
    {
        $this->imported(null);
        $this->answered('mystery-1', null);

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'hi']);

        $this->assertSame('done', $run->status);
        $this->assertNull($run->steps()->where('node_id', 'decide')->first()->cost_usd);
        $this->assertNull($run->cost_usd);
    }

    public function test_a_dated_answer_is_priced_by_the_requested_id_under_a_budget()
    {
        $this->imported($this->budget());
        $this->answered('m1-20261001', 'm1');

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'hi']);

        $this->assertSame('done', $run->status);
        $this->assertEqualsWithDelta(0.000015, (float) $run->cost_usd, 1e-12);
    }

    public function test_the_utc_day_is_the_window_whatever_the_application_time_zone()
    {
        config(['app.timezone' => 'Europe/Vilnius']);
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $midnight = now('UTC')->startOfDay();

        // One hour before UTC midnight: yesterday in UTC, though already today in Vilnius.
        $before = $this->spent($version, 5.0);
        $before->update(['started_at' => $midnight->copy()->subHour()->setTimezone('Europe/Vilnius')]);
        $before->steps()->update(['started_at' => $midnight->copy()->subHour()->setTimezone('Europe/Vilnius')]);
        $this->assertNull($this->check($version));
        $this->assertSame(0.0, Spend::of($version->flow, $midnight));

        // One hour after UTC midnight: today in UTC.
        $after = $this->spent($version, 5.0);
        $after->update(['started_at' => $midnight->copy()->addHour()->setTimezone('Europe/Vilnius')]);
        $after->steps()->update(['started_at' => $midnight->copy()->addHour()->setTimezone('Europe/Vilnius')]);
        $this->assertSame('budget', $this->check($version)->reason);
        $this->assertSame(5.0, Spend::of($version->flow, $midnight));
    }

    public function test_a_price_entry_of_null_is_unpriced_in_the_check_and_in_the_run_alike()
    {
        $version = $this->imported($this->budget(), ['m1' => null]);

        $this->assertSame('unpriced', $this->check($version)->reason);
    }

    public function test_a_stored_graph_that_no_longer_validates_is_a_failed_stored_run_under_a_budget_too()
    {
        $version = $this->imported($this->budget());
        $graph = $version->graph;
        $graph['nodes'][1]['type'] = 'gone';
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);

        $run = $this->app->make(Plexus::class)->run('decide', ['text' => 'hi']);

        $this->assertSame('failed', $run->status);
        $this->assertSame('node', $run->failure);
        $this->assertTrue($run->exists);
    }

    // Fails without: `return self::steps($flow, $from)->whereNotNull("{$steps}.model")->whereNull("{$steps}.cost_usd")->exists();` in Spend::partial (answered as `return false;`)
    public function test_a_failed_step_on_an_unpriced_model_adds_nothing_to_the_spend_and_marks_it_partial()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $this->spent($version, 1.5);
        $this->called($version, null, 'unpriced-model');

        $this->assertSame(1.5, round(Spend::of($version->flow, now('UTC')->startOfDay()), 6));
        $this->assertTrue(Spend::partial($version->flow, now('UTC')->startOfDay()));
    }

    // Fails without: `->whereNull("{$steps}.cost_usd")` in Spend::partial
    public function test_a_spend_of_priced_calls_only_is_not_partial()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $this->called($version, 0.25, 'm1');
        $this->called($version, 0.0, 'm1');

        $this->assertFalse(Spend::partial($version->flow, now('UTC')->startOfDay()));
    }

    // Fails without: `->whereNotNull("{$steps}.model")` in Spend::partial
    public function test_a_step_that_called_no_model_is_not_a_call_with_no_price()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $this->called($version, null, null, type: 'output');
        $this->called($version, null, null, type: 'tool');

        $this->assertFalse(Spend::partial($version->flow, now('UTC')->startOfDay()));
    }

    // Fails without: `->where("{$runs}.triggered_by", '!=', 'evaluation')` in Spend::steps
    public function test_an_evaluations_unpriced_step_does_not_make_the_spend_partial()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $this->called($version, null, 'unpriced-model', 'evaluation');

        $this->assertFalse(Spend::partial($version->flow, now('UTC')->startOfMonth()));
    }

    // Fails without: `->where("{$steps}.started_at", '>=', $from->copy()->setTimezone(config('app.timezone')))` in Spend::steps
    public function test_an_unpriced_step_before_the_period_does_not_make_it_partial()
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $run = $this->called($version, null, 'unpriced-model');
        $run->update(['started_at' => now('UTC')->subDay()]);
        $run->steps()->update(['started_at' => now('UTC')->subDay()]);

        $this->assertFalse(Spend::partial($version->flow, now('UTC')->startOfDay()));
        $this->assertTrue(Spend::partial($version->flow, now('UTC')->subDays(2)));
    }

    // Fails without: the steps' started_at, not the run's, as the day a step's cost counts to
    public function test_a_steps_cost_counts_to_the_day_the_step_started()
    {
        $this->travelTo('2026-12-15 12:00:00');
        $this->freezeSecond();
        $version = $this->imported($this->budget());
        $today = now('UTC')->startOfDay();
        $run = $this->spent($version, 0.4);
        $run->update(['started_at' => $today->copy()->subMinute()]);
        $run->steps()->update(['started_at' => $today->copy()->subMinute()]);
        $run->steps()->create(['sequence' => 2, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => 0.6, 'started_at' => $today->copy()->addSeconds(30)]);

        $this->assertSame(0.6, round(Spend::of($version->flow, $today), 6));
        $this->assertSame(1.0, round(Spend::of($version->flow, $today->copy()->subDay()), 6));
    }

    // Fails without: decision 7, a step's cost to the day the step started.
    public function test_what_a_run_spends_after_a_wait_counts_to_the_day_it_is_spent()
    {
        $this->travelTo('2026-12-15 12:00:00');
        $this->freezeSecond();
        $version = $this->imported($this->budget());
        $today = now('UTC')->startOfDay();
        $run = $this->spent($version, 0.5);
        $run->update(['started_at' => now('UTC')->subDays(3)]);
        $run->steps()->update(['started_at' => now('UTC')->subDays(3)]);
        Wait::create([
            'run_id' => $run->getKey(), 'flow_id' => $version->flow_id, 'node_id' => 'decide', 'step' => 1, 'kind' => 'person',
            'round' => 1, 'due_at' => $today->copy()->addDay(), 'answer' => 'yes', 'answered_by' => 'ada',
            'answered_at' => $today->copy()->addHours(8), 'resumed_at' => $today->copy()->addHours(8),
        ]);
        $run->steps()->create(['sequence' => 2, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => 0.7, 'started_at' => $today->copy()->addHours(8)]);

        $this->assertSame(0.7, round(Spend::of($version->flow, $today), 6));
        $this->assertSame(1.2, round(Spend::of($version->flow, now('UTC')->startOfMonth()), 6));
        $this->assertFalse(Spend::partial($version->flow, $today));

        $run->steps()->create(['sequence' => 3, 'node_id' => 'decide', 'type' => 'agent', 'model' => 'unpriced-model', 'cost_usd' => null, 'started_at' => $today->copy()->addHours(8)]);

        $this->assertTrue(Spend::partial($version->flow, $today));
    }

    /** A step's work that fails the first time it is done and afterwards spends 0.1 USD. */
    private static function spendsAtTheSecondTry(): \Closure
    {
        $tried = false;

        return function () use (&$tried) {
            if (! $tried) {
                $tried = true;
                throw new \RuntimeException('no');
            }

            return ClosureNode::spends()();
        };
    }

    // Fails without: the runs of the taken kept states among those Spend::resumed() reads
    public function test_the_steps_of_a_run_that_went_on_days_later_count_today(): void
    {
        $this->travelTo('2026-12-15 12:00:00');
        config(['plexus.queue.connection' => 'database', 'plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $run = $this->play($this->flow(['send' => self::spendsAtTheSecondTry()]));
        $this->travel(3)->days();

        $this->work($this->sentOn($run));

        $this->assertSame(0.1, round(Spend::of($run->flow, Spend::startOf('day', now('UTC'))), 6));
    }

    // Fails without: one set of run ids for the waits and the goings on, so that a run with both is summed once
    public function test_a_run_that_waited_and_went_on_is_summed_once(): void
    {
        $this->travelTo('2026-12-15 12:00:00');
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $this->waits();
        $this->app->make(Registry::class)->node(new ClosureNode('publish', self::spendsAtTheSecondTry()));
        $run = $this->plexus()->run('waits', ['text' => 'hi']);
        $this->travel(3)->days();
        $this->takenOn($run);

        $this->work($this->sentOn($run->fresh()));

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(0.1, round(Spend::of($run->flow, Spend::startOf('day', now('UTC'))), 6));
    }

    // Fails without: `$budget['usd_rate']` and `$budget[$period]` read as stored in Fences::budget, the day before the month
    public function test_an_odd_stored_budget_is_read_as_it_is_by_the_fence(): void
    {
        $this->travelTo(now('UTC')->startOfDay()->addHours(12));
        $version = $this->imported($this->budget());
        $this->spent($version, 1.0);
        $under = function (array $budget) use ($version) {
            // Past the model, which refuses such settings on save.
            DB::table('plexus_flows')->where('id', $version->flow_id)->update(['settings' => json_encode(['budget' => $budget])]);
            $version->flow->refresh();

            return $this->check($version);
        };

        $this->assertNull($under($this->budget(['usd_rate' => '0.9'])));
        $this->assertSame('day', $under($this->budget(['usd_rate' => '1.0']))->period);
        $this->assertNull($under($this->budget(['usd_rate' => 0])));
        $this->assertNull($under($this->budget(['usd_rate' => -1])));
        $this->assertSame('day', $under($this->budget(['usd_rate' => 0, 'day' => 0]))->period);
        $this->assertSame('day', $under($this->budget(['usd_rate' => -1, 'day' => -1]))->period);
        // A full day ends the check before the missing month is read.
        $this->assertSame('day', $under(['day' => 1, 'usd_rate' => 1])->period);

        $this->assertThrows(fn () => $under(['day' => 5, 'usd_rate' => 1]), \ErrorException::class);
        // Nor is a missing rate passed over.
        $this->assertThrows(fn () => $under(['day' => 5, 'month' => 50]), \ErrorException::class);
    }

    // Fails without: Spend::startOf(), the UTC day and month of the instant given, whatever its own zone
    public function test_the_day_and_the_month_begin_in_utc_whatever_the_instants_zone(): void
    {
        // 23:30 UTC on the last day of the year, already the next year in Vilnius.
        $now = Carbon::parse('2027-01-01 01:30:00', 'Europe/Vilnius');

        $this->assertSame('2026-12-31T00:00:00+00:00', Spend::startOf('day', $now)->toIso8601String());
        $this->assertSame('2026-12-01T00:00:00+00:00', Spend::startOf('month', $now)->toIso8601String());
        $this->assertSame('2027-01-01T01:30:00+02:00', $now->toIso8601String());
    }
}
