<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;

/** A host's type that says what it does and names a group of its form. */
class GroupedNode extends Node
{
    public function type(): string
    {
        return 'host.grouped';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function says(): ?string
    {
        return 'Stamps a text with a mark of your own.';
    }

    public function sections(): array
    {
        return [[
            'name' => 'mark',
            'title' => 'The mark',
            'says' => 'What is stamped and how often.',
            'when_empty' => 'No mark',
        ]];
    }

    public function form(): array
    {
        return [
            ['key' => 'text', 'label' => 'Text', 'kind' => 'long_text', 'help' => 'The text to stamp.'],
            ['key' => 'mark', 'label' => 'Mark', 'kind' => 'text', 'section' => 'mark',
                'help' => 'The word put in front.'],
            ['key' => 'times', 'label' => 'Times', 'kind' => 'number', 'section' => 'mark', 'when_empty' => 2,
                'help' => 'How many times the mark is put.'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', []);
    }
}
