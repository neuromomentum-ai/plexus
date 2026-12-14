<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\QueryException;
use RuntimeException;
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

    /**
     * $failure as it is, or, where it or a cause of it is a statement that failed, a sentence with that one's codes,
     * connection and SQL: Laravel writes the values into the message, and the database may quote one.
     */
    public static function withoutValues(#[\SensitiveParameter] Throwable $failure): Throwable
    {
        for ($cause = $failure; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                // MariaDB and MySQL give HY000 for many faults; the driver's own code tells them apart.
                $codes = implode(', ', array_unique([(string) $cause->getCode(), (string) ($cause->errorInfo[1] ?? $cause->getCode())]));

                return new RuntimeException("A database statement failed with the code {$codes} on the connection {$cause->getConnectionName()}. Its values and the database's message may hold a field of the application and are left out: {$cause->getSql()}");
            }
        }

        return $failure;
    }
}
