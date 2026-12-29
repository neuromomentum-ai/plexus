<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Graph\InputFields;

/**
 * A trigger whose input is the fields its `input` setting lists; a chat's list begins with `text`.
 * Its type must be named in {@see InputFields::TRIGGERS}, by which a start is checked.
 */
abstract class InputTrigger extends TriggerNode
{
    /** @return list<array{key: string, label: string, kind: string, help: string}> */
    public function form(): array
    {
        return InputFields::form();
    }

    /** @return ?list<array{path: string, type: string, list?: true}> */
    public function gives(array $config): ?array
    {
        return InputFields::gives($config['input'] ?? null, $this->chat());
    }

    /** Whether its list of fields begins with `text`. */
    protected function chat(): bool
    {
        return false;
    }
}
