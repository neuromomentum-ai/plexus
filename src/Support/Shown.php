<?php

namespace NeuroMomentum\Plexus\Support;

use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use Throwable;

/**
 * What of an exception may be stored where a reader of the dashboard will see it. A Plexus exception keeps its message,
 * except those that carry outside text (AgentFailed). Any other can hold a value, an address or a statement, so only
 * its class is named; the full message is left to the application's log.
 */
final class Shown
{
    public static function reason(Throwable $e): string
    {
        if (str_starts_with($e::class, 'NeuroMomentum\\Plexus\\') && ! $e instanceof AgentFailed) {
            return $e->getMessage();
        }

        return 'The play stopped on an error ('.class_basename($e::class)."); the full message is in the application's log.";
    }
}
