<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use PHPUnit\Framework\TestCase;

class RunContextTest extends TestCase
{
    public function test_a_node_with_no_output_is_recorded_and_leaves_last_as_it_was()
    {
        $context = new RunContext(['text' => 'hi']);
        $context->put('decide', ['text' => 'Two weeks.']);
        $context->put('route', []);

        $this->assertSame('Two weeks.', $context->get('last.text'));
        $this->assertSame([], $context->get('nodes.route'));
        $this->assertSame(['text' => 'Two weeks.'], $context->get('nodes.decide'));

        $context->put('end', ['text' => 'Done.']);
        $this->assertSame('Done.', $context->get('last.text'));
    }

    public function test_what_a_node_was_given_is_taken_once()
    {
        $context = new RunContext(['text' => 'hi']);
        $this->assertSame([], $context->taken());

        $context->given(['prompt' => 'hi']);
        $this->assertSame(['prompt' => 'hi'], $context->taken());
        $this->assertSame([], $context->taken());
    }

    public function test_set_makes_the_levels_on_the_way_and_forget_removes_one_key()
    {
        $context = new RunContext([]);

        $context->set('visits.check', 1);
        $context->set('feedback.write', ['reply' => 'A1', 'reason' => 'too wide']);
        $context->set('visits.check', 2);

        $this->assertSame(2, $context->get('visits.check'));
        $this->assertSame('A1', $context->get('feedback.write.reply'));

        $context->forget('feedback.write');
        $context->forget('nothing.here.at.all');

        $this->assertNull($context->get('feedback.write'));
        $this->assertSame([], $context->get('feedback'));
        $this->assertSame(2, $context->get('visits.check'));
    }

    public function test_set_replaces_a_scalar_on_the_way_with_a_level()
    {
        $context = new RunContext([]);
        $context->set('a', 'text');
        $context->set('a.b', 1);

        $this->assertSame(['b' => 1], $context->get('a'));
    }

    // Fails without: rewind()
    public function test_rewind_puts_back_what_all_gave_and_leaves_the_node_and_the_deadline()
    {
        $context = new RunContext(['text' => 'hi']);
        $context->nodeId = 'ask';
        $context->deadline = 5.0;
        $before = $context->all();
        $context->set('visits.ask', 1);
        $context->put('ask', ['text' => 'half']);

        $context->rewind($before);

        $this->assertSame($before, $context->all());
        $this->assertSame(['ask', 5.0], [$context->nodeId, $context->deadline]);
    }

    // Fails without: each wait of a node counted on top of those the run's data already holds, node by node.
    public function test_a_node_that_waits_again_is_in_its_next_round(): void
    {
        $context = new RunContext([]);

        $this->assertSame(1, $context->waited('a'));
        $this->assertSame(2, $context->waited('a'));
        $this->assertSame(1, $context->waited('b'));
        $this->assertSame(3, RunContext::restore($context->all())->waited('a'));
    }
}
