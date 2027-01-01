<?php

namespace NeuroMomentum\Plexus\Nodes;

class WebhookTrigger extends InputTrigger
{
    public const string TYPE = 'trigger.webhook';

    public function type(): string
    {
        return self::TYPE;
    }

    public function says(): ?string
    {
        return 'Starts the flow when something outside posts to the flow\'s address. '
            .'The address and its tokens stand on the flow\'s page Versions, under How this flow is started.';
    }
}
