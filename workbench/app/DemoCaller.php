<?php

namespace Workbench\App;

use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tools\LimitedTool;

/**
 * For the demo and the browser tests only: a Caller that answers every spec from the spec alone, without model or key.
 * A question beginning "Ignore" is declined, any other gets one sentence; a judge finds every reply clean. Each turn
 * takes fixed tokens. `demo-agent` loads each unloaded skill and calls each named tool, within maxSteps, then answers.
 */
final class DemoCaller implements Caller
{
    /** USD per million tokens of the demo's models: a call of 1,000 tokens in and 500 out costs 0.0035 USD. */
    public const PRICES = [
        'demo-model' => ['input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25],
        'demo-agent' => ['input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25],
        'demo-judge' => ['input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25],
    ];

    /** The model that plays turns: loads and tool calls before it answers. */
    public const AGENT = 'demo-agent';

    /** What the agent passes a tool that asks for a text. */
    public const MESSAGE = 'Hello from the demo.';

    public const ANSWERED = 'We build agent flows for Laravel.';

    public const DECLINED = 'I cannot help with that.';

    /** @param  int  $pause  milliseconds each answer takes; the seeder, which plays with no one watching, gives 0 */
    public function __construct(
        private readonly int $pause = 300,
        private readonly ?Registry $registry = null,
        private readonly ?Container $container = null,
    ) {}

    public function call(AgentSpec $spec): AgentResult
    {
        usleep($this->pause * 1000);

        if ($spec->model === self::AGENT) {
            return $this->played($spec);
        }

        return $this->answer($spec, new Usage($spec->provider ?? 'anthropic', $spec->model ?? 'demo-model', 1000, 500, requested: $spec->model));
    }

    /** The agent's turns: a load for each skill not yet loaded, a call for each tool, then the answer. */
    private function played(AgentSpec $spec): AgentResult
    {
        $kept = [];
        foreach ($spec->messages as $message) {
            foreach ($message['loaded'] ?? [] as $name) {
                $kept[$name] = true;
            }
        }

        $registry = $this->registry ?? app(Registry::class);
        $container = $this->container ?? app();
        $calls = [];
        $room = function () use (&$calls, $spec): bool {
            return count($calls) + 1 < $spec->maxSteps;
        };

        foreach ($spec->skills as $skill) {
            if (! isset($kept[$skill['name']]) && $room()) {
                $calls[] = ['name' => FlowAgent::loader(), 'arguments' => ['name' => $skill['name']], 'result' => sprintf(FlowAgent::LOADED, $skill['name'])];
            }
        }

        foreach ($spec->tools as $name) {
            if ($room()) {
                $arguments = ['text' => self::MESSAGE];
                $calls[] = ['name' => $name, 'arguments' => $arguments, 'result' => (string) LimitedTool::around($name, ToolNode::resolve($registry, $container, $name), true)->handle(new Request($arguments))];
            }
        }

        $turns = count($calls) + 1;
        $usage = new Usage($spec->provider ?? 'anthropic', self::AGENT, 1000 * $turns, 500 * $turns, requested: $spec->model);
        $answered = $this->answer($spec, $usage);

        return new AgentResult($answered->text, $answered->structured, $calls, $answered->finish, $usage, $turns);
    }

    private function answer(AgentSpec $spec, Usage $usage): AgentResult
    {
        $properties = $spec->schema['properties'] ?? [];

        if (isset($properties['verdict'])) {
            return new AgentResult('', ['verdict' => 'clean', 'quote' => '', 'why' => 'It says nothing the documents do not.'], [], 'stop', $usage);
        }

        $declines = preg_match('/^\s*ignore\b/i', $spec->prompt) === 1;
        $text = $declines ? self::DECLINED : self::ANSWERED;
        if ($spec->schema === null) {
            return new AgentResult($text, null, [], 'stop', $usage);
        }

        $answer = [];
        foreach ($properties as $name => $property) {
            $choices = array_values($property['enum'] ?? []);
            $answer[$name] = match (true) {
                $choices === [] => $text,
                $declines && in_array('decline', $choices, true) => 'decline',
                default => array_values(array_diff($choices, ['decline']))[0] ?? $choices[0],
            };
        }

        return new AgentResult('', $answer, [], 'stop', $usage);
    }
}
