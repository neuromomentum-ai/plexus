<?php

namespace NeuroMomentum\Plexus\Support;

use Throwable;

/** The report of a failure the work goes on past, so what is already stored stands. */
final class Reporting
{
    /** Reports to the application's exception handler; what the handler itself throws is let go. */
    public static function quietly(Throwable $failure): void
    {
        try {
            report($failure);
        } catch (Throwable) {
        }
    }
}
