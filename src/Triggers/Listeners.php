<?php

namespace NeuroMomentum\Plexus\Triggers;

use Illuminate\Database\Eloquent\Collection;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;

/** The one row of each flow whose active version listens to a record or an event. */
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
