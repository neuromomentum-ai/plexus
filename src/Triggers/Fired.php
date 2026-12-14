<?php

namespace NeuroMomentum\Plexus\Triggers;

use NeuroMomentum\Plexus\Runs\Origin;

/** What one source's event would give a run. */
final class Fired
{
    /**
     * @param  string  $kind  StartedBy::RECORD or StartedBy::EVENT
     * @param  ?string  $event  created, updated or deleted; null for a Laravel event
     * @param  ?string  $subject  the record's key, null where it has none, or what the application says a Laravel event is gathered by
     * @param  array<string, mixed>  $input
     * @param  ?Origin  $origin  the run being played when the event was raised
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $source,
        public readonly ?string $event,
        public readonly ?string $subject,
        public readonly array $input,
        public readonly ?Origin $origin,
    ) {}
}
