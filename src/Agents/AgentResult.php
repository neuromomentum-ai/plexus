<?php

namespace NeuroMomentum\Plexus\Agents;

use NeuroMomentum\Plexus\Engine\Usage;

final class AgentResult
{
    /**
     * @param  array<string, mixed>|null  $structured
     * @param  list<array{name: string, arguments: array<string, mixed>, result: ?string}>  $toolCalls
     * @param  string  $finish  'stop' | 'tool_calls' | 'length' | 'content_filter' | 'error' | 'unknown'
     * @param  int|null  $turns  how many model turns the call took, of the spec's maxSteps; null when the caller did not count them
     */
    public function __construct(
        public readonly string $text,
        public readonly ?array $structured,
        public readonly array $toolCalls,
        public readonly string $finish,
        public readonly Usage $usage,
        public readonly ?int $turns = null,
    ) {}
}
