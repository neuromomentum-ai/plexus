<?php

namespace NeuroMomentum\Plexus\Nodes;

class ChatTrigger extends InputTrigger
{
    public const string TYPE = 'trigger.chat';

    public function type(): string
    {
        return self::TYPE;
    }

    protected function chat(): bool
    {
        return true;
    }
}
