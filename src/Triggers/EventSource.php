<?php

namespace NeuroMomentum\Plexus\Triggers;

use Closure;

/** A Laravel event class an application names, with the closure that reads the fields a flow may be started with. */
final class EventSource
{
    /** @param  Closure(object): array<string, mixed>  $fields  the event to its fields */
    public function __construct(
        public readonly string $name,
        public readonly string $class,
        public readonly Closure $fields,
        public readonly ?string $declared = null,
    ) {}

    public function version(): ?string
    {
        return $this->declared;
    }
}
