<?php

namespace NeuroMomentum\Plexus\Nodes;

class ScheduleTrigger extends InputTrigger
{
    public const string TYPE = 'trigger.schedule';

    public function type(): string
    {
        return self::TYPE;
    }
}
