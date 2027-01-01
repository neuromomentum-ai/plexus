<?php

namespace NeuroMomentum\Plexus\Nodes;

class ScheduleTrigger extends InputTrigger
{
    public const string TYPE = 'trigger.schedule';

    public function type(): string
    {
        return self::TYPE;
    }

    public function says(): ?string
    {
        return 'Starts the flow at set times. The times stand on the page Schedules.';
    }
}
