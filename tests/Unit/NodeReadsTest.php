<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class NodeReadsTest extends TestCase
{
    private function reads(string $type, array $config): array
    {
        return $this->app->make(Registry::class)->nodeType($type)->reads($config);
    }

    public function test_a_type_that_says_nothing_reads_nothing()
    {
        $type = new class extends Node
        {
            public function type(): string
            {
                return 'quiet';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }
        };

        $this->assertSame([], $type->reads(['text' => '{{ nodes.a.b }}']));
    }

    public function test_the_triggers_read_nothing()
    {
        $this->assertSame([], $this->reads('trigger.manual', ['x' => '{{ nodes.a.b }}']));
        $this->assertSame([], $this->reads('trigger.chat', []));
    }

    public function test_an_agent_reads_the_placeholders_of_its_prompt()
    {
        $this->assertSame(['nodes.ask.prompt', 'input.text'], $this->reads('agent', ['instructions' => 'x', 'prompt' => '{{ nodes.ask.prompt }} / {{ input.text }}']));
    }

    public function test_an_agent_without_a_prompt_reads_what_its_default_prompt_does()
    {
        $this->assertSame(['input.text'], $this->reads('agent', ['instructions' => 'x']));
    }

    public function test_an_agents_instructions_are_not_read_from_the_run()
    {
        $this->assertSame(['input.text'], $this->reads('agent', ['instructions' => 'See {{ nodes.x.y }}']));
    }

    public function test_a_classifier_reads_its_input()
    {
        $this->assertSame(['nodes.ask.text'], $this->reads('classify', ['input' => '{{ nodes.ask.text }}', 'instructions' => '{{ nodes.x.y }}']));
        $this->assertSame(['input.text'], $this->reads('classify', ['classes' => ['{{ nodes.x.y }}' => ['labels' => []]]]));
    }

    public function test_a_judge_reads_its_subject_and_not_its_rubric()
    {
        $this->assertSame(['nodes.writer.text'], $this->reads('judge', ['subject' => '{{ nodes.writer.text }}', 'rubric' => '{{ nodes.x.y }}']));
        $this->assertSame(['last.text'], $this->reads('judge', ['rubric' => 'r']));
    }

    public function test_a_guard_reads_its_text()
    {
        $this->assertSame(['nodes.writer.text'], $this->reads('guard', ['use' => 'g', 'text' => '{{ nodes.writer.text }}']));
        $this->assertSame(['last.text'], $this->reads('guard', ['use' => 'g']));
    }

    public function test_a_tool_reads_each_of_its_arguments()
    {
        $this->assertSame(
            ['nodes.a.id', 'input.text', 'nodes.b.id'],
            $this->reads('tool', ['tool' => 't', 'arguments' => ['one' => '{{ nodes.a.id }}', 'two' => '{{ input.text }} {{ nodes.b.id }}', 'three' => 'plain']]),
        );
        $this->assertSame([], $this->reads('tool', ['tool' => 't']));
    }

    public function test_an_output_reads_its_text_and_each_data_value()
    {
        $this->assertSame(
            ['nodes.writer.text', 'nodes.a.subject'],
            $this->reads('output', ['text' => '{{ nodes.writer.text }}', 'data' => ['subject' => '{{ nodes.a.subject }}', 'fixed' => 'plain']]),
        );
    }

    public function test_an_output_without_a_text_reads_what_its_default_text_does()
    {
        $this->assertSame(['last.text'], $this->reads('output', []));
        $this->assertSame(['last.text', 'nodes.a.x'], $this->reads('output', ['data' => ['k' => '{{ nodes.a.x }}']]));
    }

    public function test_a_condition_reads_the_path_of_each_case()
    {
        $this->assertSame(
            ['nodes.decide.structured.kind', 'input.text'],
            $this->reads('condition', ['cases' => [
                ['port' => 'a', 'path' => 'nodes.decide.structured.kind', 'equals' => 'x'],
                'not a case',
                ['port' => 'b', 'equals' => 'x'],
                ['port' => 'c', 'path' => 5, 'exists' => true],
                ['port' => 'd', 'path' => 'input.text', 'exists' => true],
            ]]),
        );
        $this->assertSame([], $this->reads('condition', []));
    }

    /** @return array<string, array{0: string, 1: array}> */
    public static function malformed(): array
    {
        $types = ['agent' => 'prompt', 'classify' => 'input', 'judge' => 'subject', 'guard' => 'text', 'tool' => 'arguments', 'output' => 'text', 'condition' => 'cases', 'subflow' => 'input', 'transform' => 'values', 'foreach' => 'list'];
        $values = ['a string' => 'nodes.a.b', 'a number' => 7, 'a list of numbers' => [1, 2], 'a list' => ['{{ nodes.a.b }}'], 'a map of arrays' => ['k' => ['{{ nodes.a.b }}']], 'null' => null, 'true' => true];

        $cases = [];
        foreach ($types as $type => $key) {
            foreach ($values as $label => $value) {
                $cases["{$type} with {$key} as {$label}"] = [$type, [$key => $value]];
            }
        }
        $cases['output with data as a list of numbers'] = ['output', ['data' => [1, 2]]];
        $cases['output with data as a string'] = ['output', ['data' => 'nodes.a.b']];
        $cases['tool with arguments as a string'] = ['tool', ['arguments' => '{{ nodes.a.b }}']];
        $cases['subflow with a path that is a list and fields that are a string'] = ['subflow', ['input' => ['a' => ['path' => ['input.a']], 'b' => ['fields' => '{{ input.b }}']]]];

        return $cases;
    }

    #[DataProvider('malformed')]
    public function test_a_malformed_config_is_read_for_what_it_holds_and_never_throws(string $type, array $config)
    {
        $reads = $this->reads($type, $config);

        $this->assertTrue(array_is_list($reads));
        $this->assertContainsOnly('string', $reads);
    }

    public function test_a_malformed_setting_answers_what_can_be_read_beside_it()
    {
        $this->assertSame(['nodes.a.b'], $this->reads('output', ['text' => ['x'], 'data' => ['k' => '{{ nodes.a.b }}', 'n' => 3]]));
    }
}
