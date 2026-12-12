<?php

namespace NeuroMomentum\Plexus\Redaction;

/**
 * Masks what must not be kept of a text, such as an e-mail address or phone number. With config('plexus.redact_steps')
 * on, each string a step stores of its input, and its error, go through the bound redactor. A host registers its own
 * with Plexus::redactUsing(); the default is the PatternRedactor.
 */
interface Redactor
{
    /** The text with what must not be kept replaced by a mark; a text with nothing of the kind comes back as it was. */
    public function redact(string $text): string;
}
