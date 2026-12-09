<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Facades\Plexus;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\DemoCaller;
use Workbench\App\SendMessageTool;

class DemoCallerTest extends TestCase
{
    private const SKILLS = [
        ['name' => 'draft-message', 'description' => 'Drafts.', 'instructions' => 'Draft it.'],
        ['name' => 'office-hours', 'description' => 'Hours.', 'instructions' => 'Say them.'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Plexus::tool('send_message', SendMessageTool::class);
    }

    /** @param  array<string, mixed>  $with */
    private function spec(string $model, array $with = []): AgentSpec
    {
        return new AgentSpec(...($with + [
            'provider' => 'anthropic',
            'model' => $model,
            'instructions' => 'Help.',
            'messages' => [],
            'prompt' => 'What do you do?',
        ]));
    }

    private function caller(): DemoCaller
    {
        return $this->app->make(DemoCaller::class, ['pause' => 0]);
    }

    private function load(string $name): array
    {
        return ['name' => FlowAgent::loader(), 'arguments' => ['name' => $name], 'result' => sprintf(FlowAgent::LOADED, $name)];
    }

    public function test_demo_model_plays_as_it_always_did_with_no_turns_and_no_calls(): void
    {
        $result = $this->caller()->call($this->spec('demo-model', ['skills' => self::SKILLS, 'tools' => ['send_message'], 'maxSteps' => 5]));

        $this->assertSame(DemoCaller::ANSWERED, $result->text);
        $this->assertNull($result->structured);
        $this->assertSame([], $result->toolCalls);
        $this->assertSame('stop', $result->finish);
        $this->assertNull($result->turns);
        $this->assertSame([1000, 500], [$result->usage->input, $result->usage->output]);
        $this->assertSame('demo-model', $result->usage->model);
    }

    public function test_demo_agent_loads_each_skill_calls_each_tool_and_answers_counting_each_turn(): void
    {
        $result = $this->caller()->call($this->spec('demo-agent', ['skills' => self::SKILLS, 'tools' => ['send_message'], 'maxSteps' => 5]));

        $this->assertSame(DemoCaller::ANSWERED, $result->text);
        $this->assertSame('stop', $result->finish);
        $this->assertSame([
            $this->load('draft-message'),
            $this->load('office-hours'),
            ['name' => 'send_message', 'arguments' => ['text' => DemoCaller::MESSAGE], 'result' => 'The demo sends nothing.'],
        ], $result->toolCalls);
        $this->assertSame(4, $result->turns);
        $this->assertSame([4000, 2000], [$result->usage->input, $result->usage->output]);
        $this->assertSame('demo-agent', $result->usage->model);
    }

    public function test_a_skill_an_earlier_turn_loaded_is_not_loaded_again(): void
    {
        $messages = [['role' => 'user', 'text' => 'Hi'], ['role' => 'assistant', 'text' => 'Hello', 'loaded' => ['draft-message']]];
        $result = $this->caller()->call($this->spec('demo-agent', ['messages' => $messages, 'skills' => self::SKILLS, 'maxSteps' => 5]));

        $this->assertSame([$this->load('office-hours')], $result->toolCalls);
        $this->assertSame(2, $result->turns);
        $this->assertSame([2000, 1000], [$result->usage->input, $result->usage->output]);
    }

    public function test_with_one_step_there_is_no_turn_for_a_tool(): void
    {
        $result = $this->caller()->call($this->spec('demo-agent', ['skills' => self::SKILLS, 'tools' => ['send_message'], 'maxSteps' => 1]));

        $this->assertSame([], $result->toolCalls);
        $this->assertSame(1, $result->turns);
        $this->assertSame(DemoCaller::ANSWERED, $result->text);
        $this->assertSame([1000, 500], [$result->usage->input, $result->usage->output]);
    }

    public function test_with_two_steps_and_two_skills_the_agent_loads_one_and_answers_with_no_tool_call(): void
    {
        $result = $this->caller()->call($this->spec('demo-agent', ['skills' => self::SKILLS, 'tools' => ['send_message'], 'maxSteps' => 2]));

        $this->assertSame([$this->load('draft-message')], $result->toolCalls);
        $this->assertSame(2, $result->turns);
        $this->assertSame([2000, 1000], [$result->usage->input, $result->usage->output]);
    }

    public function test_with_three_steps_and_two_skills_the_agent_loads_both_and_calls_no_tool(): void
    {
        $result = $this->caller()->call($this->spec('demo-agent', ['skills' => self::SKILLS, 'tools' => ['send_message'], 'maxSteps' => 3]));

        $this->assertSame([$this->load('draft-message'), $this->load('office-hours')], $result->toolCalls);
        $this->assertSame(3, $result->turns);
    }

    public function test_with_one_skill_one_tool_and_three_steps_the_agent_loads_calls_and_answers(): void
    {
        $result = $this->caller()->call($this->spec('demo-agent', ['skills' => [self::SKILLS[0]], 'tools' => ['send_message'], 'maxSteps' => 3]));

        $this->assertSame([
            $this->load('draft-message'),
            ['name' => 'send_message', 'arguments' => ['text' => DemoCaller::MESSAGE], 'result' => 'The demo sends nothing.'],
        ], $result->toolCalls);
        $this->assertSame(3, $result->turns);
    }
}
