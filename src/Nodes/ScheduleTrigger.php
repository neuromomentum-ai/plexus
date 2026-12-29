<?php

namespace NeuroMomentum\Plexus\Nodes;

class ScheduleTrigger extends InputTrigger
{
    public function type(): string
    {
        return 'trigger.schedule';
    }
}
