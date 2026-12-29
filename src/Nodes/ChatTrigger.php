<?php

namespace NeuroMomentum\Plexus\Nodes;

class ChatTrigger extends InputTrigger
{
    public function type(): string
    {
        return 'trigger.chat';
    }

    protected function chat(): bool
    {
        return true;
    }
}
