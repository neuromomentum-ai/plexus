<?php

namespace NeuroMomentum\Plexus\Nodes;

class ChatTrigger extends InputTrigger
{
    public const string TYPE = 'trigger.chat';

    public function type(): string
    {
        return self::TYPE;
    }

    public function says(): ?string
    {
        return 'Starts the flow for each message of a conversation your application sends.';
    }

    protected function chat(): bool
    {
        return true;
    }
}
