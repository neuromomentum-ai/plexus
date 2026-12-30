<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\HandledFailures;
use NeuroMomentum\Plexus\Engine\Loops;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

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
                'kept' => ['x', 'y', 'z'],
            ],
            [
                'nodes' => ['7' => ['a' => 4], 'write' => ['list' => [2]]],
                'last' => ['list' => [2]],
                'asked' => ['write' => $prompt],
                'kept' => [1 => 'y', 2 => 'z'],
            ],
        ];
        $route = [];

        return array_map(function (int $i) use ($data, &$route) {
            $route[] = ['node' => "n{$i}", 'port' => 'error'];

            return ['place' => 'step', 'node_id' => "n{$i}", 'from_step' => $i + 1]
                + ['data' => $data[$i], 'route' => $route];
        }, array_keys($data));
    }

    /** The states of a run that enters a loop twice, each time over a list of its own, and skips two items of each. */
    private static function looped(string $loop = 'each_item'): array
    {
        $states = [];
        foreach (['one', 'two'] as $pass) {
            foreach ([1, 3] as $at) {
                $results = array_fill(0, $at - 1, ['text' => "gave in {$pass}"]);
                $place = ['at' => $at, 'of' => 3, 'results' => $results, 'list' => ["list of {$pass}", 2, 3]];
                $states[] = ['place' => 'step', 'node_id' => 'write', 'from_step' => count($states) + 1]
                    + ['data' => [Loops::KEY => ['counted' => 2, 'places' => [$loop => $place]]], 'route' => []];
            }
        }

        return $states;
    }

    /** The states held one after another, each stored and read again as a wait's context is. */
    private static function held(array $states): array
    {
        $held = null;
        foreach ($states as $i => $state) {
            $next = HandledFailures::with($state + ($held === null ? [] : ['handled' => $held]), $i);
            $held = json_decode(json_encode($next), true);
        }

        return $held;
    }

    /** The states given back one after another, from the last to the first. */
    private static function given(array $handled): array
    {
        $given = [];
        while ($handled !== null) {
            $state = HandledFailures::last($handled);
            $handled = $state['handled'] ?? null;
            unset($state['handled']);
            $given[] = $state;
        }

        return $given;
    }

    // Fails without: each state's own entries, keys and route given back over those of the state after it
    public function test_each_state_is_given_back_as_it_was_from_the_last_to_the_first(): void
    {
        $given = self::given(self::held(self::states()));

        $expected = array_map(
            fn (array $state, int $i) => ['failed_steps' => $i] + $state,
            self::states(),
            array_keys(self::states()),
        );
        $this->assertEquals(array_reverse($expected), $given);
        // The order of an output's keys, which a prompt that prints the output shows.
        $this->assertSame(['b', 'a'], array_keys($given[2]['data']['last']));
        // A list, given back in its order though a later step took an entry out of it.
        $this->assertSame(['x', 'y', 'z'], $given[1]['data']['kept']);
    }

    // Fails without: only the entries that differ held under a key that has one for each node
    public function test_what_no_later_step_changed_is_held_once(): void
    {
        $this->assertSame(100, substr_count(json_encode(self::held(self::states())), 'a long prompt '));
    }

    // Fails without: a loop's list held once in a pass, and given back to each state of that pass
    #[TestWith(['each_item'])]
    #[TestWith(['0'])]
    public function test_the_list_of_a_loop_is_held_once_in_each_pass(string $loop): void
    {
        $held = self::held(self::looped($loop));

        $this->assertSame(2, substr_count(json_encode($held), 'list of '));
        $this->assertSame(
            array_column(array_reverse(self::looped($loop)), 'data'),
            array_column(self::given($held), 'data'),
        );
    }
}
