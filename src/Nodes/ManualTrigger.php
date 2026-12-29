<?php

namespace NeuroMomentum\Plexus\Nodes;

class ManualTrigger extends InputTrigger
{
    public function type(): string
    {
        return 'trigger.manual';
    }
}
