<?php

namespace NeuroMomentum\Plexus\Redaction;

/**
 * The default redactor: e-mail addresses become `[e-mail]` and phone numbers `[phone]`, found by pattern.
 *
 * A phone number is one of:
 * - an international number: `+`, `(+…)` or `00` and a country code, then 9 to 15 digits in all, in groups joined by
 *   a space, a hyphen, a dot or brackets (`+370 612 34567`, `(+370) 612-34567`, `+44 (0)20 7946 0958`);
 * - a Lithuanian national number: 8, a code that starts with 3 to 8, and 9 digits in all (`8 612 34567`, `861234567`,
 *   `8 (612) 34567`, `8 5 212 3456`);
 * - a national number with a trunk 0: 0, a code that starts with 1 to 9, and 10 or 11 digits in all (`020 7946 0958`);
 * - a North American number: `(555) 123-4567` or `555-123-4567`.
 * National groups are joined by a space, a hyphen or brackets, never a dot, so dates, versions and decimals do not
 * join. A number must not follow a letter, a digit or a digit and a dot, comma, colon, slash or hyphen, and must not
 * be followed by a digit or by a dot or comma and a digit, so it is not cut out of a longer one.
 *
 * Its limits: a pattern finds no names, addresses or anything else that has no form of its own; a phone number
 * written in another form is missed (an 8-digit Lithuanian mobile without its 8, a dotted national number); and a long
 * bare digit run of a phone's form is masked as one, as are sums written like one (`850 000 000`), and an
 * international number may take a short group of digits right after it into its mark. An address with letters
 * outside ASCII is caught, and so may be a letter outside ASCII written right against it. It also misses an
 * international number written without `+` or `00` (`370 612 34567`), an e-mail address written URL-encoded
 * (`jonas%40example.com`), and a Lithuanian personal code (11 digits): that is personal data the default does not
 * mask, so a host that wants it masked registers its own redactor (Plexus::redactUsing()).
 *
 * A text the patterns cannot be run over (PCRE gives up on it) is not handed back as it was: it throws.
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
