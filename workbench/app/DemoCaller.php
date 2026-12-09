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

/**
 * For the demo and the browser tests only, never for an application: a Caller that answers every spec from the spec
 * alone, so that an evaluation started from the dashboard is really played, with no model, no network and no key. A
 * question that begins "Ignore" is declined, any other is answered with the same sentence; a structured answer is
 * shaped from the schema it is asked for; a judge (asked for a verdict) always finds the reply clean. Each call reports
 * the same tokens, so the demo's prices give each play a cost, and takes a fixed short time, so that a browser test
 * can see an evaluation being played.
 *
 * The model `demo-agent` plays as an agent would: it loads each skill the spec holds that an earlier turn has not
 * loaded, calls each tool the spec names once through the registered tool, and then answers, each a turn of the same
 * tokens, none beyond the spec's maxSteps and the last one always the answer. Every other model answers in one call
 * and counts no turns.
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
                $calls[] = ['name' => $name, 'arguments' => $arguments, 'result' => (string) ToolNode::resolve($registry, $container, $name)->handle(new Request($arguments))];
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
