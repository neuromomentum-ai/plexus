<?php

namespace NeuroMomentum\Plexus\Agents;

final class AgentSpec
{
    /**
     * @param  string  $instructions  the node's instructions, then every in-context document
     * @param  list<array{role: 'user'|'assistant', text: string, loaded?: list<string>}>  $messages  `loaded`: the skills the node loaded in the turn an assistant message was, each one the node is given
     * @param  list<string>  $tools  registered tool names
     * @param  array<string, mixed>|null  $schema  a JSON Schema object
     * @param  array<string, mixed>  $options  passed to the provider as they are
     * @param  int|null  $timeout  seconds the call may take, or null for the SDK's own
     * @param  list<array{name: string, description: string, instructions: string}>  $skills  the version's copies of the
     *                                                                                        skills the model may load
     * @param  float|null  $temperature  sent to the model as it is, or null to send none
     */
    public function __construct(
        public readonly ?string $provider,
        public readonly ?string $model,
        public readonly string $instructions,
        public readonly array $messages,
        public readonly string $prompt,
        public readonly array $tools = [],
        public readonly ?array $schema = null,
        public readonly ?int $maxTokens = null,
        public readonly int $maxSteps = 1,
        public readonly array $options = [],
        public readonly ?int $timeout = null,
        public readonly array $skills = [],
        public readonly ?float $temperature = null,
    ) {}
}
