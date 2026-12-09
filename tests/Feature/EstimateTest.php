<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Evaluation\Estimate;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;

class EstimateTest extends TestCase
{
    use RefreshDatabase;

    private function version(): Version
    {
        return $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    /** @param  array<string, mixed>  $change */
    private function evaluation(Version $version, string $cost, int $results, array $change = []): Evaluation
    {
        $evaluation = Evaluation::create($change + [
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(),
            'version_hash' => $version->hash, 'cases_hash' => str_repeat('a', 64),
            'status' => 'passed', 'runs' => 1, 'cost_usd' => $cost,
            'started_at' => '2026-11-20 10:00:00', 'finished_at' => '2026-11-20 10:05:00',
        ]);
        for ($index = 1; $index <= $results; $index++) {
            $evaluation->results()->create(['case_id' => 'x', 'group' => 'answering', 'run_index' => $index, 'result' => 'pass']);
        }

        return $evaluation;
    }

    public function test_the_limit_is_a_number_with_a_point_more_than_nothing_and_at_most_two_decimals()
    {
        foreach (['1,50', '1e3', '-1', '0', '0.00', '2.999', '', '.5', '2.', '3.', ' 3', ' 2.50', '100000.01', 2.999, NAN, INF, true, false, null, [], [2.5], 0, -2.5, 100001] as $given) {
            $this->assertNull(Estimate::limit($given), var_export($given, true));
        }
        foreach ([[2.5, '2.50'], ['2.50', '2.50'], [3, '3.00'], ['0.01', '0.01'], ['2.5', '2.50'], [0.1, '0.10'], [100000, '100000.00'], ['100000.00', '100000.00'], ['3', '3.00'], ['3.5', '3.50'], ['007', '7.00'], ['100000', '100000.00']] as [$given, $limit]) {
            $this->assertSame($limit, Estimate::limit($given), var_export($given, true));
        }
    }

    public function test_the_suggested_limit_is_the_spent_plus_one_and_a_half_times_the_estimate_up_to_the_cent()
    {
        $this->assertSame('2.93', Estimate::suggestedLimit(['usd' => 1.95, 'evaluation' => 1, 'on' => now()]));
        $this->assertSame('0.01', Estimate::suggestedLimit(['usd' => 0.001, 'evaluation' => 1, 'on' => now()]));
        $this->assertSame('2.30', Estimate::suggestedLimit(['usd' => 0.80, 'evaluation' => 1, 'on' => now()], '1.10'));
        $this->assertNull(Estimate::suggestedLimit(null));
        $this->assertNull(Estimate::suggestedLimit(null, '1.10'));
    }

    public function test_the_estimate_is_the_last_finished_cost_per_result_times_the_plays()
    {
        $version = $this->version();
        $flow = $version->flow()->first();
        $this->assertNull(Estimate::of($flow, 4));

        $this->evaluation($version, '1.000000', 4);
        $estimate = Estimate::of($flow, 8);

        $this->assertSame(2.0, $estimate['usd']);
        $this->assertSame('2026-11-20', $estimate['on']->format('Y-m-d'));
        $this->assertSame('about 2.00 USD, from the evaluation of 2026-11-20', Estimate::line($estimate));
        $this->assertSame('unknown: this flow has not been evaluated before', Estimate::line(null));
    }

    public function test_it_skips_an_imported_a_partial_an_errored_and_a_costless_evaluation_and_one_without_results()
    {
        $version = $this->version();
        $flow = $version->flow()->first();
        $this->evaluation($version, '9.000000', 2, ['imported' => true, 'finished_at' => '2026-11-21 10:00:00']);
        $this->evaluation($version, '9.000000', 2, ['cost_partial' => true, 'finished_at' => '2026-11-22 10:00:00']);
        $this->evaluation($version, '9.000000', 2, ['status' => 'error', 'finished_at' => '2026-11-23 10:00:00']);
        $this->evaluation($version, '0.000000', 2, ['finished_at' => '2026-11-24 10:00:00']);
        $this->evaluation($version, '9.000000', 0, ['finished_at' => '2026-11-25 10:00:00']);
        $this->assertNull(Estimate::of($flow, 2));

        $kept = $this->evaluation($version, '1.000000', 2, ['status' => 'failed']);
        $this->assertSame($kept->id, Estimate::of($flow, 2)['evaluation']);
    }

    public function test_elsewhere_reads_the_imported_evaluations_alone()
    {
        $version = $this->version();
        $flow = $version->flow()->first();
        $this->evaluation($version, '5.000000', 2);
        $this->assertNull(Estimate::elsewhere($flow, 10));

        $this->evaluation($version, '1.820000', 375, ['imported' => true]);
        $this->assertSame('1.82', Estimate::elsewhere($flow, 375));
        $this->assertSame('0.49', Estimate::elsewhere($flow, 100));
    }
}
