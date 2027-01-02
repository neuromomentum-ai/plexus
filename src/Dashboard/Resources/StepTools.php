<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Database\Eloquent\Collection;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\ToolCall;

/**
 * The tools the steps of a run called, as its page lists them.
 *
 * @phpstan-type Call array{name: string, arguments: mixed, result: ?string, failed: bool, refused: ?string, cost_usd: ?string, duration_ms: ?int, most_calls: ?int}
 */
final class StepTools
{
    /**
     * The calls of each step that made one, by the step's id, in the order made, all read by one query. An agent with
     * none written down, as before the calls were kept, lists what its output stored. One its last turn asked for, which no
     * tool was run for, comes after them.
     *
     * @param  Collection<int, Step>  $steps
     * @return array<int, list<Call>>
     */
    public static function of(Run $run, Collection $steps): array
    {
        $tools = [];
        $made = [];
        /** @var iterable<ToolCall> $calls */
        $calls = ToolCall::migrated() ? $run->toolCalls()->get() : [];
        foreach ($calls as $call) {
            $limit = $call->refused === ToolCall::LIMIT;
            $made[$call->tool] = ($made[$call->tool] ?? 0) + (int) ToolCall::counts($call->refused);
            $tools[$call->step_id][] = [
                'name' => $call->tool,
                'arguments' => $call->arguments,
                'result' => $call->result,
                'failed' => $call->failed,
                'refused' => $call->refused,
                'cost_usd' => $call->call_usd,
                'duration_ms' => $call->duration_ms,
                // The limit may have been changed since, so it is told by the calls the run had had.
                'most_calls' => $limit ? $made[$call->tool] : null,
            ];
        }
        foreach ($steps as $step) {
            $stored = $step->type === 'agent' ? self::stored($step->output) : [];
            $kept = $tools[$step->getKey()] ?? [];
            $listed = $kept === [] ? $stored : [...$kept, ...self::notRun($kept, $stored)];
            if ($listed !== []) {
                $tools[$step->getKey()] = $listed;
            }
        }

        return $tools;
    }

    /**
     * The calls at the end of what was stored that gave no result, save those that are kept as failed.
     *
     * @param  list<Call>  $kept
     * @param  list<Call>  $stored
     * @return list<Call>
     */
    private static function notRun(array $kept, array $stored): array
    {
        $silent = self::atTheEnd($stored, fn (array $call) => $call['result'] === null);
        $failed = self::atTheEnd($kept, fn (array $call) => $call['failed']);

        return array_slice($stored, count($stored) - max(0, $silent - $failed));
    }

    /**
     * How many calls at the end of the list are so.
     *
     * @param  list<Call>  $calls
     * @param  callable(Call): bool  $so
     */
    private static function atTheEnd(array $calls, callable $so): int
    {
        $count = 0;
        foreach (array_reverse($calls) as $call) {
            if (! $so($call)) {
                break;
            }
            $count++;
        }

        return $count;
    }

    /**
     * The calls an agent's output holds, without the loads of its skills, which the page says elsewhere. What is stored
     * is not trusted.
     *
     * @return list<Call>
     */
    private static function stored(mixed $output): array
    {
        $calls = is_array($output) ? ($output['tool_calls'] ?? null) : null;
        $loader = FlowAgent::loader();
        $listed = [];
        foreach (is_array($calls) ? $calls : [] as $call) {
            $name = is_array($call) ? ($call['name'] ?? null) : null;
            if (! is_string($name) || $name === $loader) {
                continue;
            }
            [$arguments, $result] = [$call['arguments'] ?? null, $call['result'] ?? null];
            $listed[] = [
                'name' => $name,
                'arguments' => is_array($arguments) ? $arguments : null,
                'result' => is_string($result) ? $result : null,
                'failed' => false, 'refused' => null, 'cost_usd' => null, 'duration_ms' => null, 'most_calls' => null,
            ];
        }

        return $listed;
    }
}
