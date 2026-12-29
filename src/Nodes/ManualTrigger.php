<?php

namespace NeuroMomentum\Plexus\Nodes;

class ManualTrigger extends InputTrigger
{
    public const string TYPE = 'trigger.manual';

    public function type(): string
    {
        return self::TYPE;
    }
}
