<?php

namespace NeuroMomentum\Plexus\Nodes;

class WebhookTrigger extends InputTrigger
{
    public function type(): string
    {
        return 'trigger.webhook';
    }
}
