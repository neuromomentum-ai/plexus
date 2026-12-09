<?php

namespace NeuroMomentum\Plexus\Redaction;

/**
 * Masks what must not be kept of a text, such as a person's e-mail address or phone number. With
 * config('plexus.redact_steps') on, each string a step stores of what its node was given, and the step's error, go
 * through the one bound here before they are written. A host registers its own with Plexus::redactUsing(); without one
 * it is the PatternRedactor.
 */
interface Redactor
{
    /** The text with what must not be kept replaced by a mark; a text with nothing of the kind comes back as it was. */
    public function redact(string $text): string;
}
