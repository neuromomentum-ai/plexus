<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\TestCase;

class ToolNodeTest extends TestCase
{
    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        LookupTool::$calls = 0;
    }

    private function node(): ToolNode
    {
        return $this->registry->nodeType('tool');
    }

    public function test_the_tool_runs_with_its_rendered_arguments_and_its_result_is_the_output()
    {
        $this->registry->tool('lookup', LookupTool::class);
        $context = new RunContext(['text' => 'hi']);
        $context->put('decide', ['structured' => ['word' => 'apple']]);

        $outcome = $this->node()->run(['tool' => 'lookup', 'arguments' => ['q' => '{{ nodes.decide.structured.word }}']], $context);

        $this->assertSame('out', $outcome->port);
        $this->assertSame(['result' => 'found apple'], $outcome->output);
        $this->assertNull($outcome->usage);
        $this->assertSame(1, LookupTool::$calls);
    }

    public function test_a_tool_registered_as_a_class_or_a_closure_resolves_and_anything_else_is_refused_by_name()
    {
        $this->registry->tool('by_class', LookupTool::class);
        $this->registry->tool('by_closure', fn () => new LookupTool);
        $this->registry->tool('not_a_tool', fn () => 'nothing');
        $this->registry->tool('no_class', 'App\\Tools\\Missing');

        $this->assertInstanceOf(LookupTool::class, ToolNode::resolve($this->registry, $this->app, 'by_class'));
        $this->assertInstanceOf(LookupTool::class, ToolNode::resolve($this->registry, $this->app, 'by_closure'));

        foreach (['not_a_tool', 'no_class'] as $name) {
            try {
                ToolNode::resolve($this->registry, $this->app, $name);
                $this->fail("{$name} should not resolve.");
            } catch (\UnexpectedValueException $error) {
                $this->assertStringContainsString("\"{$name}\"", $error->getMessage());
            }
        }
    }

    public function test_the_config_names_its_problems()
    {
        $this->registry->tool('lookup', LookupTool::class);
        $node = $this->node();

        $this->assertSame(['out'], $node->ports([]));
        $this->assertFalse($node->callsModel());
        $this->assertSame([], $node->problems(['tool' => 'lookup']));
        $this->assertSame([], $node->problems(['tool' => 'lookup', 'arguments' => ['q' => '{{ input.text }}']]));
        $this->assertNotSame([], $node->problems([]));
        $this->assertNotSame([], $node->problems(['tool' => 'ghost']));
        $this->assertNotSame([], $node->problems(['tool' => 'lookup', 'arguments' => 'q']));
        $this->assertNotSame([], $node->problems(['tool' => 'lookup', 'arguments' => ['q' => 1]]));
        $this->assertNotSame([], $node->problems(['tool' => 'lookup', 'arguments' => ['a', 'b']]));
    }
}
