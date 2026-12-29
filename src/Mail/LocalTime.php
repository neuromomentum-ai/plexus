<?php

namespace NeuroMomentum\Plexus\Mail;

use Carbon\CarbonInterface;

/** An instant as a mail writes it: in the application's timezone. */
final class LocalTime
{
    /** The format of a day with its time. */
    public const string MINUTE = 'Y-m-d H:i';

    /** The same, with the zone. */
    public const string FULL = self::MINUTE.' T';

    /** $instant in the application's timezone, as a copy. */
    public static function of(CarbonInterface $instant): CarbonInterface
    {
        return $instant->copy()->setTimezone(config('app.timezone'));
    }
}
