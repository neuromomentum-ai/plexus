<?php

namespace Workbench\App;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;

/**
 * For the demo only: a node type of an application with a form of three fields, one of the kind json, so that the
 * panel draws a JSON box and "Other settings" beside them. It answers its title.
 */
final class DemoNoteNode extends Node
{
    public function type(): string
    {
        return 'demo.note';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function form(): array
    {
        return [
            ['key' => 'title', 'label' => 'Title', 'kind' => 'text', 'help' => 'What the note says.'],
            ['key' => 'count', 'label' => 'Count', 'kind' => 'number'],
            ['key' => 'extra', 'label' => 'Extra', 'kind' => 'json', 'help' => 'Anything else the note keeps, as JSON.'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', ['text' => is_string($config['title'] ?? null) ? $config['title'] : '']);
    }
}
