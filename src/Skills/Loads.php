<?php

namespace NeuroMomentum\Plexus\Skills;

use NeuroMomentum\Plexus\Agents\FlowAgent;

/** What a stored list of an agent's tool calls says of the skills it loaded: one rule for the run's page and for a thread. */
final class Loads
{
    /**
     * The skills the calls loaded, in the order first loaded, each once: the calls of the loader whose result is the
     * line a successful load of the skill the call names is stored with. A load that failed keeps the loader's own
     * sentence, so it is not one. What is stored is not trusted: anything else loaded nothing, and nothing here throws.
     *
     * @return list<string>
     */
    public static function of(mixed $toolCalls): array
    {
        if (! is_array($toolCalls) || ! array_is_list($toolCalls) || $toolCalls === []) {
            return [];
        }

        $loader = FlowAgent::loader();
        $loaded = [];
        foreach ($toolCalls as $call) {
            $arguments = is_array($call) ? ($call['arguments'] ?? null) : null;
            $name = is_array($arguments) ? ($arguments['name'] ?? null) : null;
            if (is_string($name) && ($call['name'] ?? null) === $loader && ($call['result'] ?? null) === sprintf(FlowAgent::LOADED, $name)) {
                $loaded[$name] = true;
            }
        }

        return array_map('strval', array_keys($loaded));
    }
}
