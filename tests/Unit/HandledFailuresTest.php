<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\HandledFailures;
use NeuroMomentum\Plexus\Tests\TestCase;

class HandledFailuresTest extends TestCase
{
    /** The states of a run that loops: outputs are written over, a key is dropped, a node is named by a number. */
    private static function states(): array
    {
        $prompt = str_repeat('a long prompt ', 100);
        $data = [
            ['nodes' => [], 'last' => []],
            [
                'nodes' => ['7' => ['b' => 1, 'a' => 2]],
                'last' => ['b' => 1, 'a' => 2],
                'asked' => ['write' => $prompt, 'check' => 'one'],
            ],
            [
                'nodes' => ['7' => ['a' => 3], 'write' => ['list' => [1, 2]]],
                'last' => ['a' => 3],
                'asked' => ['write' => $prompt, 'check' => 'two'],
                'kept' => ['x', 'y'],
            ],
            [
                'nodes' => ['7' => ['a' => 4], 'write' => ['list' => [2]]],
                'last' => ['list' => [2]],
                'asked' => ['write' => $prompt],
                'kept' => ['y'],
            ],
        ];
        $route = [];

        return array_map(function (int $i) use ($data, &$route) {
            $route[] = ['node' => "n{$i}", 'port' => 'error'];

            return ['place' => 'step', 'node_id' => "n{$i}", 'from_step' => $i + 1]
                + ['data' => $data[$i], 'route' => $route];
        }, array_keys($data));
    }

    /** The states held one after another, each stored and read again as a wait's context is. */
    private static function held(): array
    {
        $held = null;
        foreach (self::states() as $i => $state) {
            $next = HandledFailures::with($state + ($held === null ? [] : ['handled' => $held]), $i);
            $held = json_decode(json_encode($next), true);
        }

        return $held;
    }

    // Fails without: each state's own entries, keys and route given back over those of the state after it
    public function test_each_state_is_given_back_as_it_was_from_the_last_to_the_first(): void
    {
        $handled = self::held();
        $given = [];
        while ($handled !== null) {
            $state = HandledFailures::last($handled);
            $handled = $state['handled'] ?? null;
            unset($state['handled']);
            $given[] = $state;
        }

        $expected = array_map(
            fn (array $state, int $i) => ['failed_steps' => $i] + $state,
            self::states(),
            array_keys(self::states()),
        );
        $this->assertEquals(array_reverse($expected), $given);
        // The order of an output's keys, which a prompt that prints the output shows.
        $this->assertSame(['b', 'a'], array_keys($given[2]['data']['last']));
    }

    // Fails without: only the entries that differ held under a key that has one for each node
    public function test_what_no_later_step_changed_is_held_once(): void
    {
        $this->assertSame(100, substr_count(json_encode(self::held()), 'a long prompt '));
    }
}
