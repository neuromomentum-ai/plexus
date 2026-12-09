<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use NeuroMomentum\Plexus\Support\Lock;

/** A lock that takes nothing of the database and notes when it is taken and let go, for the order of what it holds. */
class RecordedLock extends Lock
{
    public array $events = [];

    /** What another asking stored while this one waited for the lock. */
    public ?Closure $meanwhile = null;

    public ?Closure $whenLetGo = null;

    public function hold(string $what, Closure $then): mixed
    {
        $this->events[] = "take {$what}";
        if ($this->meanwhile !== null) {
            ($this->meanwhile)();
        }

        try {
            return $then();
        } finally {
            if ($this->whenLetGo !== null) {
                ($this->whenLetGo)();
            }
            $this->events[] = "let go {$what}";
        }
    }
}
