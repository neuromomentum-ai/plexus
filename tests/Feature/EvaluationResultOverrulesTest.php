<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Carbon\CarbonInterface;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Tests\TestCase;

class EvaluationResultOverrulesTest extends TestCase
{
    // Fails without: the list of overrules written once, for the model and the resource.
    public function test_results_come_in_play_order_and_each_overrule_has_one_shape(): void
    {
        // Whole seconds: the datetime cast keeps no fraction of one.
        $at = now()->startOfSecond();
        $results = collect([['b', 1], ['a', 2], ['a', 1]])->map(fn (array $pair) => (new EvaluationResult)->forceFill([
            'case_id' => $pair[0],
            'run_index' => $pair[1],
            'overruled_by' => 'Rūta',
            'overruled_at' => $at,
            'overrule_note' => 'The documents say it.',
        ]));

        $this->assertSame(
            [['a', 1], ['a', 2], ['b', 1]],
            EvaluationResult::inPlayOrder($results)->map(fn ($r) => [$r->case_id, $r->run_index])->values()->all(),
        );

        $overrule = $results[0]->overrule();
        $this->assertSame(['case_id', 'run_index', 'by', 'at', 'note'], array_keys($overrule));
        $this->assertSame('b', $overrule['case_id']);
        $this->assertSame(1, $overrule['run_index']);
        $this->assertSame('Rūta', $overrule['by']);
        $this->assertInstanceOf(CarbonInterface::class, $overrule['at']);
        $this->assertTrue($at->equalTo($overrule['at']));
        $this->assertSame('The documents say it.', $overrule['note']);
    }
}
