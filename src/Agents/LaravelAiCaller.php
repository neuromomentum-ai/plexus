<?php

namespace NeuroMomentum\Plexus\Agents;

use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\Data\FinishReason;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Laravel\Ai\Tools\LoadSkill;
use Laravel\Ai\Tools\ToolNameResolver;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tools\LimitedTool;

/** The one real Caller: a model call through laravel/ai. What the SDK does is written down in docs/laravel-ai-notes.md. */
final class LaravelAiCaller implements Caller
{
    public function __construct(private readonly Registry $registry, private readonly Container $container) {}

    public function call(AgentSpec $spec): AgentResult
    {
        // Outside the try: a tool registered wrongly is the host's mistake, not the model's, and says so by name.
        $tools = array_map(function (string $name) {
            $tool = self::notTheLoader($name, ToolNode::resolve($this->registry, $this->container, $name));

            return LimitedTool::around($name, $tool, forAgent: true);
        }, $spec->tools);

        $agent = new FlowAgent($spec, $tools);

        try {
            $response = $agent->prompt($spec->prompt, provider: $spec->provider, model: $spec->model, timeout: $spec->timeout);
        } catch (\Throwable $error) {
            // The node fails the step on an error finish; the engine must never see the SDK's exceptions.
            return new AgentResult($error->getMessage(), null, [], 'error', $this->usage($spec, $agent->used(), $agent->answeredBy()));
        }

        return new AgentResult(
            $response->text,
            $response instanceof StructuredAgentResponse && $response->structured !== [] ? $response->structured : null,
            $this->toolCalls($response, array_column($spec->skills, 'name')),
            $this->finish($response->steps->last()?->finishReason),
            $this->usage($spec, $response->usage, $response->meta),
            // One step of the SDK is one request to the model; a reply with none says no count.
            $response->steps->count() ?: null,
        );
    }

    private function usage(AgentSpec $spec, TextUsage $used, ?Meta $answeredBy): Usage
    {
        return new Usage(
            $answeredBy->provider ?? $spec->provider ?? '',
            $answeredBy->model ?? $spec->model ?? '',
            // Never below zero, so a provider that reports more cache than input cannot lower a cost.
            input: max(0, $used->uncachedInputTokens()),
            output: $used->outputTokens,
            cacheRead: $used->cacheReadInputTokens ?? 0,
            cacheWrite: $used->cacheWriteInputTokens ?? 0,
            requested: $spec->model,
        );
    }

    /**
     * The SDK gives an agent with skills its loader, so a tool the host registered must be neither the loader nor
     * one the model would take for it: the SDK would merge the skills into the first, and the model could not tell
     * the second from the loader.
     */
    private static function notTheLoader(string $name, Tool $tool): Tool
    {
        if ($tool instanceof LoadSkill) {
            throw new \UnexpectedValueException("The tool \"{$name}\" is laravel/ai's skill loader: Plexus gives an agent its skills itself, so it cannot be registered as a tool.");
        }
        if (ToolNameResolver::resolve($tool) === FlowAgent::loader()) {
            throw new \UnexpectedValueException("The tool \"{$name}\" is named ".FlowAgent::loader().', as the tool that loads a skill is: give it another name.');
        }

        return $tool;
    }

    /**
     * @param  list<string>  $skills  the names of the skills the model was given
     * @return list<array{name: string, arguments: array<string, mixed>, result: ?string}>
     */
    private function toolCalls(AgentResponse $response, array $skills): array
    {
        $results = $response->toolResults->keyBy('id');

        return $response->toolCalls->map(function ($call) use ($results, $skills) {
            $result = $results->get($call->id);

            // A failed result is either the tool's exception or the SDK's note that it never ran (maxSteps).
            $text = $result instanceof ToolResult && $result->successful() ? $result->text() : null;

            // A load of a skill the model was given answers its whole instructions, which are the version's and are
            // not stored again on every run. A name the loader does not know, or a file asked for, loaded nothing,
            // and keeps the loader's own sentence.
            $name = $call->arguments['name'] ?? null;
            if ($text !== null && $call->name === FlowAgent::loader() && is_string($name) && in_array($name, $skills, true)
                && blank($call->arguments['path'] ?? null)) {
                $text = sprintf(FlowAgent::LOADED, $name);
            }

            return ['name' => $call->name, 'arguments' => $call->arguments, 'result' => $text];
        })->values()->all();
    }

    private function finish(?FinishReason $reason): string
    {
        return match ($reason) {
            FinishReason::Stop => 'stop',
            FinishReason::ToolCalls => 'tool_calls',
            FinishReason::Length => 'length',
            FinishReason::ContentFilter => 'content_filter',
            FinishReason::Error => 'error',
            default => 'unknown',
        };
    }
}
