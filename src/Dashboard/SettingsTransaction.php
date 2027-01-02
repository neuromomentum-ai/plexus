<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Support\SettingsAuthor;

/** The one transaction a save of settings runs in, from the stamp its page read, and the row of each change it makes. */
final class SettingsTransaction
{
    /** How many times a write is tried when the database refuses it for another's (a deadlock, SQLite's lock). */
    private const ATTEMPTS = 3;

    /**
     * The refusal of each key of a body that is none of `$known`, by the key.
     *
     * @param  array<array-key, mixed>  $body
     * @param  list<string>  $known
     * @return array<string, list<string>>
     */
    public static function unknown(array $body, array $known): array
    {
        $problems = [];
        foreach (array_diff(array_keys($body), $known) as $key) {
            $problems[(string) $key] = ["{$key} is not a known key."];
        }

        return $problems;
    }

    /**
     * The stamp is read for update and compared, then $change writes, or refuses before it writes (a refusal does not
     * roll back). The lock $lock is held until after the commit, so writes queue even with no row to lock. A conflict
     * is retried, save on PostgreSQL (nested there).
     *
     * @param  \Closure(): string  $stampOf  the stamp as it stands, its rows read for update
     * @param  string  $stale  the sentence of a stamp that is no longer so
     * @param  \Closure(): (array{0: int, 1: array<string, mixed>}|null)  $change
     * @param  \Closure(): array<string, mixed>  $saved  what a save answers beside `saved`
     * @param  list<class-string>  $forget  what the request holds of the rows, read anew afterwards
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function write(string $lock, string $stamp, \Closure $stampOf, string $stale, \Closure $change, \Closure $saved, array $forget): array
    {
        try {
            return app(Lock::class)->hold($lock, fn () => (new Option)->getConnection()->transaction(
                fn () => hash_equals($stampOf(), $stamp)
                    ? $change() ?? [200, ['saved' => true] + $saved()]
                    : [409, ['message' => $stale]],
                self::ATTEMPTS,
            ));
        } finally {
            foreach ($forget as $held) {
                app()->forgetInstance($held);
            }
        }
    }

    /** One change row, inside the write's transaction: what it names, what it was and became, who made it and how. */
    public static function recorded(string $subject, mixed $before, mixed $after): void
    {
        ['via' => $via, 'actor' => $actor] = SettingsAuthor::current();
        OptionChange::query()->create(['subject' => $subject, 'before' => $before, 'after' => $after, 'actor' => $actor, 'via' => $via]);
    }
}
