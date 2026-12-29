<?php

namespace NeuroMomentum\Plexus\Nodes;

class WebhookTrigger extends InputTrigger
{
    public const string TYPE = 'trigger.webhook';

    public function type(): string
    {
        return self::TYPE;
    }
}
