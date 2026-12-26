<?php

namespace NeuroMomentum\Plexus\Triggers;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/** The one row of each flow whose active version listens to a record, an event, a flow's end or a mail. */
final class Listeners
{
    /**
     * Puts the flow's row in line with its newly active version, or deletes it; nothing where it is not migrated. The
     * counter goes on only where $before, the version active until then, has a trigger of the same mark.
     */
    public static function sync(Flow $flow, ?Version $active, ?Version $before = null): void
    {
        if (! Listener::migrated()) {
            return;
        }

        $trigger = $active === null ? null : Trigger::of($active);
        if ($trigger === null) {
            Listener::query()->where('flow_id', $flow->getKey())->delete();

            return;
        }

        $row = Listener::query()->firstOrNew(['flow_id' => $flow->getKey()]);
        $row->fill(['kind' => $trigger->kind, 'source' => $trigger->source]);
        if (! $row->exists || $before === null || Trigger::of($before)?->mark() !== $trigger->mark()) {
            $row->fill(self::watchedFromNow());
        }
        $row->save();
    }

    /** The counter back to 0 and watched_since to now. */
    public static function watchAgain(Flow $flow): void
    {
        Listener::query()->where('flow_id', $flow->getKey())->update(self::watchedFromNow());
    }

    /**
     * Runs $then, one statement that writes a firing's version, with the flow's row held first (see Flow): alone it
     * would take the version's first. In the transaction that is open, though the application began it on the PDO
     * itself, else in one of its own. On a driver not named here, as SQLite, it runs $then alone.
     */
    public static function holding(Flow $flow, Closure $then): mixed
    {
        $connection = PlexusConfig::db();
        // First, so that the flow is held before the version. On PostgreSQL the lock an insert's check of the foreign key
        // takes: it goes beside a plain update of the flow, where `for share` would wait for its commit.
        $read = Flow::query()->whereKey($flow->getKey());
        $read = match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $read->sharedLock(),
            'pgsql' => $read->lock('for key share'),
            default => null,
        };
        // SQLite locks the whole file: a read would hold nothing, and fail the statement if another wrote since. Nor is
        // a transaction begun: on PHP 8.3 its PDO does not see one a statement began, and SQLite refuses a second.
        if ($read === null) {
            return $then();
        }
        $held = function () use ($read, $then): mixed {
            $read->value('id');

            return $then();
        };

        $inOne = $connection->transactionLevel() === 0 && $connection->getPdo()->inTransaction();

        return $inOne ? $held() : $connection->transaction($held);
    }

    /** Counts $many firings of the row's flow just stored in trial, and deletes those past the newest Firing::KEPT. */
    public static function recorded(Listener $row, int $many = 1): void
    {
        Listener::query()->whereKey($row->getKey())
            ->increment('watched', $many, $row->watched_since === null ? ['watched_since' => now()] : []);

        // Two statements: MySQL refuses a delete that reads its own table.
        $trials = Firing::query()->where('flow_id', $row->flow_id)->where('state', Firing::TRIAL);
        $past = $trials->clone()->useWritePdo()->orderByDesc('id')->skip(Firing::KEPT)->value('id');
        if ($past !== null) {
            $trials->where('id', '<=', $past)->delete();
        }
    }

    /**
     * The rows of this kind and source. A collation that ignores case would find Orders by orders: the database
     * narrows, and the name as stored decides, on every driver.
     *
     * @return Collection<int, Listener>
     */
    public static function of(string $kind, string $source): Collection
    {
        return Listener::query()->where('kind', $kind)->where('source', $source)->orderBy('id')->get()
            ->filter(fn (Listener $row) => $row->source === $source)->values();
    }

    /** @return array<string, mixed> */
    private static function watchedFromNow(): array
    {
        return ['watched' => 0, 'watched_since' => now()];
    }
}
