<?php

namespace NeuroMomentum\Plexus\Redaction;

/**
 * The default redactor: e-mail addresses become `[e-mail]`, phone numbers (international, Lithuanian, trunk-0 and
 * North American forms, never cut out of a longer number, and a bare run like `850 000 000` too) `[phone]`; national
 * groups never join on a dot, so dates, versions and decimals stay. No names, addresses, personal codes or URL-encoded
 * e-mail: a host registers its own (Plexus::redactUsing()).
 */
final class PatternRedactor implements Redactor
{
    private const EMAIL = '/[A-Za-z0-9._%+\-\x80-\xff]+@[A-Za-z0-9\x80-\xff](?:[A-Za-z0-9\-\x80-\xff]*[A-Za-z0-9\x80-\xff])?(?:\.[A-Za-z0-9\x80-\xff](?:[A-Za-z0-9\-\x80-\xff]*[A-Za-z0-9\x80-\xff])?)*\.[A-Za-z]{2,}(?![A-Za-z0-9\-])/';

    private const PHONE = '/
        (?<![\w+])
        (?:
            # International: a plus or 00, the country code and the rest, 9 to 15 digits in all.
            (?:\(\+|\+|00(?=[1-9])) \d (?:(?:[ .\-]|\)[ \-]?|[ \-]?\()?\d){8,14}
          | (?<!\d[.,:\/\-])
            (?:
                # Lithuanian national: 8, a code from 3 to 8, 9 digits in all.
                \(?8 (?:[ \-]|\)[ \-]?|[ \-]?\()?[3-8] (?:(?:[ \-]|\)[ \-]?|[ \-]?\()?\d){7}
                # A trunk 0, a code from 1 to 9, 10 or 11 digits in all.
              | \(?0 (?:[ \-]|\)[ \-]?|[ \-]?\()?[1-9] (?:(?:[ \-]|\)[ \-]?|[ \-]?\()?\d){8,9}
                # North American.
              | (?:\(\d{3}\)[ ]?|\d{3}-)\d{3}-\d{4}
            )
        )
        (?!\d|[.,]\d)
    /x';

    public function redact(string $text): string
    {
        $redacted = preg_replace([self::EMAIL, self::PHONE], ['[e-mail]', '[phone]'], $text);

        if ($redacted === null) {
            throw new \RuntimeException('The text could not be redacted: '.preg_last_error_msg().'.');
        }

        return $redacted;
    }
}
