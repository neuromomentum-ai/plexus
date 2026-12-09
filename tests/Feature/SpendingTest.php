<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Evaluation\Spending;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class SpendingTest extends TestCase
{
    use RefreshDatabase;

    private function spend(string $cost, string $started, array $change = []): Evaluation
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        return Evaluation::create($change + [
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(),
            'version_hash' => $version->hash, 'cases_hash' => str_repeat('a', 64),
            'status' => 'passed', 'runs' => 1, 'cost_usd' => $cost, 'started_at' => $started,
        ]);
    }

    public function test_the_month_counts_what_was_started_in_it_and_played_here_whatever_its_status()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $this->spend('9.000000', '2026-11-30 23:59:59');
        $this->spend('1.500000', '2026-12-01 00:00:00');
        $this->spend('2.400000', '2026-12-10 09:00:00', ['status' => 'error']);
        $this->spend('0.250000', '2026-12-11 09:00:00', ['status' => 'running']);
        $this->spend('7.000000', '2026-12-12 09:00:00', ['imported' => true]);

        $this->assertSame(['usd' => '4.15', 'evaluations' => 3, 'partial' => false], Spending::thisMonth());
    }

    // Fails without: `'partial' => self::month()->where('cost_partial', true)->exists(),` in Spending::thisMonth
    public function test_the_month_is_partial_when_an_evaluation_counted_in_it_had_a_call_with_no_price()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $this->spend('1.500000', '2026-12-01 00:00:00');
        // Not counted in this month: one of last month, and one imported.
        $this->spend('9.000000', '2026-11-30 23:59:59', ['cost_partial' => true]);
        $this->spend('7.000000', '2026-12-12 09:00:00', ['imported' => true, 'cost_partial' => true]);

        $this->assertSame(['usd' => '1.50', 'evaluations' => 1, 'partial' => false], Spending::thisMonth());

        $this->spend('0.400000', '2026-12-10 09:00:00', ['status' => 'error', 'cost_partial' => true]);

        $this->assertSame(['usd' => '1.90', 'evaluations' => 2, 'partial' => true], Spending::thisMonth());
    }

    public function test_an_empty_month_is_nothing_spent()
    {
        $this->assertSame(['usd' => '0.00', 'evaluations' => 0, 'partial' => false], Spending::thisMonth());
    }

    public function test_the_month_starts_in_the_applications_timezone()
    {
        config(['app.timezone' => 'Pacific/Auckland']);
        date_default_timezone_set('Pacific/Auckland');
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        // Started 1 December at 00:30 in Auckland: that is 30 November in UTC.
        $this->spend('1.000000', now()->startOfMonth()->addMinutes(30)->format('Y-m-d H:i:s'));
        $this->spend('5.000000', now()->startOfMonth()->subMinutes(30)->format('Y-m-d H:i:s'));

        try {
            $this->assertSame(1, Spending::thisMonth()['evaluations']);
        } finally {
            date_default_timezone_set('UTC');
            config(['app.timezone' => 'UTC']);
        }
    }

    public function test_nothing_or_an_empty_value_is_no_ceiling()
    {
        $this->assertNull(Spending::ceiling());
        foreach ([null, '', '   '] as $given) {
            config(['plexus.evaluations.monthly_limit_usd' => $given]);
            $this->assertNull(Spending::ceiling(), var_export($given, true));
            $this->assertNull(Spending::left(), var_export($given, true));
            $this->assertNull(Spending::ceilingProblem(), var_export($given, true));
        }
    }

    public function test_the_ceiling_is_a_plain_number_of_usd_as_two_decimals_rounded_down_to_the_cent()
    {
        $cases = [
            [10, '10.00'], ['10', '10.00'], ['12.5', '12.50'], [0.5, '0.50'], [' 10 ', '10.00'], ['10.559', '10.55'],
            ['007', '7.00'], [0.29, '0.29'], [12.999, '12.99'],
        ];
        foreach ($cases as [$given, $ceiling]) {
            config(['plexus.evaluations.monthly_limit_usd' => $given]);
            $this->assertSame($ceiling, Spending::ceiling(), var_export($given, true));
            $this->assertNull(Spending::ceilingProblem(), var_export($given, true));
        }
    }

    public function test_a_ceiling_of_nothing_spends_nothing_this_month()
    {
        foreach (['0', 0, '0.00', 0.0, -0.0] as $given) {
            config(['plexus.evaluations.monthly_limit_usd' => $given]);
            $this->assertSame('0.00', Spending::ceiling(), var_export($given, true));
            $this->assertSame('0.00', Spending::left(), var_export($given, true));
            $this->assertNull(Spending::ceilingProblem(), var_export($given, true));
        }
    }

    public function test_a_ceiling_nobody_can_read_is_a_problem_and_no_figure()
    {
        $sentence = "The month's ceiling for evaluations (plexus.evaluations.monthly_limit_usd) is not a number of USD, so none can be started from the dashboard.";
        foreach (['-5', 'abc', '10,00', '1e3', '.5', '5.', '+5', true, false, [], [10], INF, -INF, NAN, -1, -0.5] as $given) {
            config(['plexus.evaluations.monthly_limit_usd' => $given]);
            $this->assertSame($sentence, Spending::ceilingProblem(), var_export($given, true));
            $this->assertNull(Spending::ceiling(), var_export($given, true));
            $this->assertNull(Spending::left(), var_export($given, true));
        }
    }

    public function test_what_is_left_is_the_ceiling_less_the_month_and_never_below_nothing()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        config(['plexus.evaluations.monthly_limit_usd' => '10']);
        $this->assertSame('10.00', Spending::left());

        $this->spend('3.900000', '2026-12-02 10:00:00');
        $this->assertSame('6.10', Spending::left());

        $this->spend('8.000000', '2026-12-03 10:00:00');
        $this->assertSame('0.00', Spending::left());
    }

    public function test_an_evaluation_resumed_this_month_is_counted_in_it_whole_and_not_in_the_month_it_started()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $this->spend('2.000000', '2026-11-20 10:00:00', ['status' => 'error', 'resumed_at' => '2026-12-02 10:00:00']);
        $this->spend('9.000000', '2026-11-21 10:00:00', ['status' => 'error', 'resumed_at' => '2026-11-25 10:00:00']);

        $this->assertSame(['usd' => '2.00', 'evaluations' => 1, 'partial' => false], Spending::thisMonth());

        $this->travelTo(now()->setDate(2027, 1, 10)->setTime(12, 0));
        $this->assertSame(['usd' => '0.00', 'evaluations' => 0, 'partial' => false], Spending::thisMonth());
    }

    public function test_a_running_evaluation_holds_back_what_its_limit_may_still_spend()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        config(['plexus.evaluations.monthly_limit_usd' => '10']);
        $this->spend('2.400000', '2026-12-02 10:00:00');
        $this->spend('1.500000', '2026-12-15 11:55:00', ['status' => 'running', 'limit_usd' => '4.00']);

        $this->assertSame('2.50', Spending::reserved());
        $this->assertSame('3.90', Spending::thisMonth()['usd']);
        $this->assertSame('3.60', Spending::left());
    }

    public function test_an_abandoned_evaluation_holds_nothing_back_until_a_result_brings_it_back()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $quiet = $this->spend('1.500000', '2026-12-15 10:00:00', ['status' => 'running', 'limit_usd' => '4.00']);
        $this->assertTrue($quiet->isAbandoned());

        $this->assertSame('0.00', Spending::reserved());

        $quiet->results()->create(['case_id' => 'c', 'group' => 'g', 'run_index' => 1, 'result' => 'pass'])
            ->forceFill(['created_at' => now()->subMinute()])->save();
        $this->assertSame('2.50', Spending::reserved());
    }

    public function test_only_a_running_evaluation_under_a_limit_played_here_holds_anything_back_and_never_less_than_nothing()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        $this->assertSame('0.00', Spending::reserved());

        // No limit: nothing bounds it, so nothing is held.
        $this->spend('1.000000', '2026-12-15 11:55:00', ['status' => 'running']);
        // Past its limit: it holds nothing, not less than nothing.
        $this->spend('3.000000', '2026-12-15 11:55:00', ['status' => 'running', 'limit_usd' => '2.50']);
        // Ended, or imported: nothing.
        $this->spend('1.000000', '2026-12-03 10:00:00', ['status' => 'error', 'limit_usd' => '5.00']);
        $this->spend('1.000000', '2026-12-15 11:55:00', ['status' => 'running', 'limit_usd' => '5.00', 'imported' => true]);
        $this->assertSame('0.00', Spending::reserved());

        // Rounded up to the cent: 0.004 held is 0.01.
        $this->spend('0.996000', '2026-12-15 11:55:00', ['status' => 'running', 'limit_usd' => '1.00']);
        $this->assertSame('0.01', Spending::reserved());
    }

    public function test_what_is_left_is_rounded_down_from_the_unrounded_spending()
    {
        $this->travelTo(now()->setDate(2026, 12, 15)->setTime(12, 0));
        config(['plexus.evaluations.monthly_limit_usd' => '10']);
        $this->spend('3.904000', '2026-12-02 10:00:00');

        $this->assertSame('3.90', Spending::thisMonth()['usd']);
        $this->assertSame('6.09', Spending::left());
    }
}
