<?php

namespace NeuroMomentum\Plexus\Redaction;

use Closure;

/** A host's callable as a Redactor: called with the text, it answers the text masked. Plexus::redactUsing() makes it. */
final class CallbackRedactor implements Redactor
{
    /** @param  Closure(string): string  $redact */
    public function __construct(private readonly Closure $redact) {}

    public function redact(string $text): string
    {
        return ($this->redact)($text);
    }
}
