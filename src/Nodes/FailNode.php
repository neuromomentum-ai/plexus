<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;

/** Ends the run as failed, with the message its author wrote as the run's error. */
class FailNode extends Node
{
    public const string TYPE = 'fail';

    public function type(): string
    {
        return self::TYPE;
    }

    public function canFail(): bool
    {
        return false;
    }

    public function ports(array $config): array
    {
        return [];
    }

    public function problems(array $config): array
    {
        return isset($config['message']) && ! is_string($config['message']) ? ['message must be a template string'] : [];
    }

    /** @return list<array{key: string, label: string, kind: string, help: string, template: true}> */
    public function form(): array
    {
        return [['key' => 'message', 'label' => 'Message', 'kind' => 'long_text', 'help' => 'The run ends as failed with this text.', 'template' => true]];
    }

    public function reads(array $config): array
    {
        return self::placeholders($config['message'] ?? null);
    }

    public function gives(array $config): ?array
    {
        return [['path' => 'message', 'type' => 'string']];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $message = Template::render($config['message'] ?? '', $context);
        $context->given(['message' => $message]);

        return new Outcome('', ['message' => $message]);
    }
}
