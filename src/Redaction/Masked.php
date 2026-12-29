<?php

namespace NeuroMomentum\Plexus\Redaction;

use NeuroMomentum\Plexus\Support\Reporting;

/** Masking by the bound Redactor, with the PatternRedactor in its place where that throws. */
final class Masked
{
    /**
     * What $masked makes, else what $fallback makes, else null; each fault is reported quietly.
     *
     * @template T
     *
     * @param  \Closure(Redactor): T  $masked
     * @param  \Closure(PatternRedactor): T  $fallback
     * @return T|null
     */
    public static function orByPattern(\Closure $masked, \Closure $fallback): mixed
    {
        try {
            return $masked(app(Redactor::class));
        } catch (\Throwable $failure) {
            Reporting::quietly($failure);
        }

        try {
            return $fallback(new PatternRedactor);
        } catch (\Throwable $failure) {
            Reporting::quietly($failure);

            return null;
        }
    }

    /** $text through the bound Redactor, by the rule of orByPattern(). */
    public static function text(string $text): ?string
    {
        return self::orByPattern(
            fn (Redactor $redactor) => $redactor->redact($text),
            fn (PatternRedactor $patterns) => $patterns->redact($text),
        );
    }
}
