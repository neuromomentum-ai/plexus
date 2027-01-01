<?php

namespace NeuroMomentum\Plexus\Nodes;

class ManualTrigger extends InputTrigger
{
    public const string TYPE = 'trigger.manual';

    public function type(): string
    {
        return self::TYPE;
    }

    public function says(): ?string
    {
        return 'Starts the flow when a person presses Run now, or when your application\'s code runs it.';
    }
}
