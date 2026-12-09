<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\OutputNode;
use NeuroMomentum\Plexus\Tests\TestCase;

class OutputNodeTest extends TestCase
{
    public function test_a_text_without_a_placeholder_is_the_flows_own_words()
    {
        $outcome = (new OutputNode)->run(['text' => 'Sorry.'], new RunContext(['text' => 'hi']));

        $this->assertSame(['text' => 'Sorry.', 'fixed' => true], $outcome->output);
    }

    public function test_a_text_with_a_placeholder_is_not_fixed_even_when_it_renders_the_same()
    {
        $context = new RunContext(['text' => 'hi']);

        $this->assertFalse((new OutputNode)->run(['text' => '{{ input.text }}'], $context)->output['fixed']);
        $this->assertFalse((new OutputNode)->run([], $context)->output['fixed']);
    }

    public function test_data_is_kept_beside_the_flag()
    {
        $outcome = (new OutputNode)->run(['text' => 'Sorry.', 'data' => ['reason' => 'rude']], new RunContext([]));

        $this->assertSame(['text' => 'Sorry.', 'fixed' => true, 'reason' => 'rude'], $outcome->output);
    }

    public function test_rendered_data_makes_the_output_not_fixed()
    {
        $context = new RunContext(['text' => 'hi']);

        $this->assertFalse((new OutputNode)->run(['text' => 'Sorry.', 'data' => ['subject' => '{{ input.text }}']], $context)->output['fixed']);
        $this->assertTrue((new OutputNode)->run(['text' => 'Sorry.', 'data' => ['subject' => 'Hello']], $context)->output['fixed']);
    }

    public function test_route_is_a_name_the_output_writes_itself()
    {
        $this->assertContains('data.route is a name the output writes itself', (new OutputNode)->problems(['data' => ['route' => 'x']]));
    }

    public function test_a_data_key_the_output_writes_itself_is_a_problem()
    {
        foreach (['text', 'fixed', 'ended_at'] as $key) {
            $this->assertContains("data.{$key} is a name the output writes itself", (new OutputNode)->problems(['data' => [$key => 'x']]));
        }
        $this->assertSame([], (new OutputNode)->problems(['data' => ['subject' => 'x']]));
    }
}
