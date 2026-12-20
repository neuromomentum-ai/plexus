<?php

namespace NeuroMomentum\Plexus\Triggers;

use Closure;

/** A Laravel event class an application names, with the closure that reads the fields a flow may be started with. */
final class EventSource
{
    /**
     * @param  Closure(object): array<string, mixed>  $fields  the event to its fields
     * @param  null|Closure(object): (string|int|null)  $subject  the event to what it is gathered by
     * @param  array<string, ?string>  $holds  the fields the application says $fields answers, with a type or null
     */
    public function __construct(
        public readonly string $name,
        public readonly string $class,
        public readonly Closure $fields,
        public readonly ?string $declared = null,
        public readonly ?Closure $subject = null,
        public readonly array $holds = [],
    ) {}

    public function version(): ?string
    {
        return $this->declared;
    }
}
