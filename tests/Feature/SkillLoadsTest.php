<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Skills\Loads;
use NeuroMomentum\Plexus\Tests\TestCase;

class SkillLoadsTest extends TestCase
{
    public function test_the_names_a_stored_call_list_loaded_are_its_successful_loads_in_the_order_first_loaded()
    {
        $loader = FlowAgent::loader();
        $load = fn (string $name, ?string $result = null, array $arguments = []) => [
            'name' => $loader, 'arguments' => ['name' => $name, ...$arguments], 'result' => $result ?? "Loaded the skill \"{$name}\".",
        ];

        $this->assertSame(['draft-message', 'old-pricing'], Loads::of([
            $load('draft-message'),
            ['name' => 'send_message', 'arguments' => ['name' => 'old-pricing'], 'result' => 'Loaded the skill "old-pricing".'],
            // The loader's own sentence for a name it does not know: nothing was loaded.
            $load('unknown', 'Skill [unknown] not found.'),
            // A result that names another skill than the call asked for is not this load.
            $load('services', 'Loaded the skill "draft-message".'),
            $load('old-pricing'),
            // Loaded twice, named once.
            $load('draft-message'),
        ]));
    }

    public function test_anything_that_is_not_a_list_of_calls_loaded_nothing_and_nothing_throws()
    {
        $loader = FlowAgent::loader();
        foreach ([
            null,
            'text',
            [],
            'a call',
            ['a call', 5, null],
            ['first' => ['name' => $loader, 'arguments' => ['name' => 'a'], 'result' => 'Loaded the skill "a".']],
            [['name' => $loader, 'arguments' => 'a', 'result' => 'Loaded the skill "a".']],
            [['name' => $loader, 'arguments' => ['name' => ['a']], 'result' => 'Loaded the skill "a".']],
            [['name' => $loader, 'arguments' => ['name' => 'a'], 'result' => null]],
            [['name' => ['x'], 'arguments' => ['name' => 'a'], 'result' => 'Loaded the skill "a".']],
        ] as $toolCalls) {
            $this->assertSame([], Loads::of($toolCalls), json_encode($toolCalls));
        }
    }
}
