<?php

namespace NeuroMomentum\Plexus\Triggers;

use NeuroMomentum\Plexus\Runs\Origin;

/** What one source's event, the end of a flow's run or a mail handed over would give a run. */
final class Fired
{
    /**
     * @param  string  $kind  StartedBy::RECORD, StartedBy::EVENT, StartedBy::FLOW or StartedBy::MAIL
     * @param  ?string  $event  created, updated or deleted; how the run ended; null for a Laravel event and a mail
     * @param  ?string  $subject  the record's key, what the application gathers a Laravel event by, or the ended run's id; null for none
     * @param  array<string, mixed>  $input
     * @param  ?Origin  $origin  the run being played when the event was raised or the mail handed over, or the run that ended
     * @param  ?array  $output  what the ended run gave; null where it is no array and for the other kinds
     * @param  ?string  $key  the key its run is asked for under, a mail's; null for the other kinds
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $source,
        public readonly ?string $event,
        public readonly ?string $subject,
        public readonly array $input,
        public readonly ?Origin $origin,
        public readonly ?array $output = null,
        public readonly ?string $key = null,
    ) {}

    /** The same firing with another input. */
    public function withInput(#[\SensitiveParameter] array $input): self
    {
        return new self($this->kind, $this->source, $this->event, $this->subject, $input, $this->origin, $this->output, $this->key);
    }
}
