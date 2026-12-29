<?php

namespace NeuroMomentum\Plexus\Triggers;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Support\Reporting;
use RuntimeException;
use Throwable;

/** The firings that wait their window out: one row a flow and a subject. */
final class Pending
{
    /** The most rows one tick asks for. */
    public const A_TICK = 500;

    /** What a later firing of a subject puts in the row that waits. The first one's time stays, where it is sooner. */
    private const OF_THE_LATEST = ['version_id', 'event', 'input', ...Origin::COLUMNS];

    /** Of the flow and the whole subject, though the row's own column keeps a long one cut. */
    public static function key(Flow $flow, #[\SensitiveParameter] string $subject): string
    {
        return hash('sha256', "{$flow->getKey()}:{$subject}");
    }

    /**
     * Keeps the firing to wait, or puts it in the place of the one of its subject that waits already. A unique key
     * that is taken is never caught: inside a transaction PostgreSQL would abort the transaction.
     *
     * @throws RuntimeException when no row could be changed or made
     */
    public function keep(Flow $flow, Version $version, Trigger $trigger, #[\SensitiveParameter] Fired $fired): void
    {
        $key = self::key($flow, $fired->subject);
        $firing = Firing::of($flow, $version, $fired)->fill([
            'state' => Firing::PENDING,
            'due_at' => now('UTC')->addSeconds($trigger->coalesce),
            'pending_key' => $key,
        ]);
        // As the model encodes them: the statements below skip its casts and its timestamps.
        $row = $firing->setCreatedAt($firing->freshTimestamp())->getAttributes();
        $waiting = Firing::query()->useWritePdo()->where('pending_key', $key)->where('state', Firing::PENDING);

        // A tick may take the row between two of these statements, or another firing make it: so again, and once more.
        for ($round = 1; $round <= 3; $round++) {
            if ($waiting->clone()->update(Arr::only($row, self::OF_THE_LATEST)) > 0) {
                // Sooner, never later: an event of a version with a shorter window does not wait out the one before.
                $waiting->clone()->where('due_at', '>', $row['due_at'])->update(['due_at' => $row['due_at']]);

                return;
            }
            // The update stays outside: it locks a gap where no row has the key, and two new subjects would deadlock.
            if (Listeners::holding($flow, fn () => Firing::query()->insertOrIgnore($row)) > 0) {
                return;
            }
            // MariaDB and MySQL count no row as changed when it holds these very values already. Asked from the second
            // round on: in the first, the row may be one just made of another firing, which this one is to replace.
            // The read locks, since another would see only the snapshot of a transaction that is open.
            if ($round > 1 && $waiting->clone()->sharedLock()->value('id') !== null) {
                return;
            }
        }

        throw new RuntimeException("The firing of {$fired->source} could not be kept.");
    }

    /** How many firings of the flow wait. */
    public static function waiting(Flow $flow): int
    {
        return Firing::query()->where('flow_id', $flow->getKey())->where('state', Firing::PENDING)->count();
    }

    /**
     * How many firings of each flow wait, in one statement; none for no flow.
     *
     * @param  list<int>  $flowIds
     * @return array<int, int> the count by the flow's id; a flow with none is absent
     */
    public static function waitingOf(array $flowIds): array
    {
        if ($flowIds === []) {
            return [];
        }

        return Firing::query()->whereIn('flow_id', $flowIds)->where('state', Firing::PENDING)
            ->selectRaw('flow_id, count(*) as total')->groupBy('flow_id')
            ->toBase()->pluck('total', 'flow_id')
            ->map(fn (int|string $count): int => (int) $count)->all();
    }

    /**
     * Asks for the run of each firing whose time has passed, the oldest A_TICK, by the mode its trigger has now.
     * `refused` counts the runs stored so, one a flow, a reason and a minute; `fault` is the first throw, without its
     * values, and costs that firing alone. The caller asks Listener::migrated() first.
     *
     * @return array{started: int, refused: int, recorded: int, dropped: int, held: int, fault: ?Throwable}
     */
    public function sweep(): array
    {
        $counts = ['started' => 0, 'refused' => 0, 'recorded' => 0, 'dropped' => 0, 'held' => 0, 'fault' => null];
        $due = Firing::query()->where('state', Firing::PENDING)->where('due_at', '<=', now('UTC'))
            ->orderBy('due_at')->orderBy('id')->limit(self::A_TICK)->get(['id', 'flow_id', 'version_id', 'pending_key']);
        if ($due->isEmpty()) {
            return $counts;
        }

        $works = null;
        $plays = function () use (&$works): bool {
            return $works ??= Worker::works(RunQueued::class);
        };
        app(Firings::class)->whileHandling(function () use ($due, $plays, &$counts) {
            foreach ($due as $firing) {
                try {
                    $became = $this->settle($firing, $plays);
                    if ($became !== null) {
                        $counts[$became]++;
                    }
                } catch (Throwable $failure) {
                    $failure = Reporting::withoutValues($failure);
                    Reporting::quietly($failure);
                    $counts['fault'] ??= $failure;
                    $this->putOff($firing);
                }
            }
        });

        return $counts;
    }

    /**
     * Settles every firing of the flow that waits by the mode just given to $trigger: off drops them, trial records
     * those it heard and drops the rest. Called once that write is committed, under no lock of the flow's row, which a
     * firing's insert asks for. A fault is reported, and what is left is the sweep's.
     */
    public function settleAll(Flow $flow, Trigger $trigger, string $mode): void
    {
        app(Firings::class)->whileHandling(function () use ($flow, $trigger, $mode) {
            try {
                if (! Listener::migrated()) {
                    return;
                }
                $waiting = Firing::query()->useWritePdo()->where('flow_id', $flow->getKey())->where('state', Firing::PENDING)
                    ->get(['id', 'version_id', 'pending_key']);
                $heard = $mode === Mode::TRIAL && $waiting->isNotEmpty()
                    ? Version::query()->findMany($waiting->pluck('version_id')->unique())
                        ->filter(fn (Version $version) => Trigger::of($version)?->mark() === $trigger->mark())->modelKeys()
                    : [];
                [$recorded, $dropped] = $waiting->partition(fn (Firing $firing) => in_array((int) $firing->version_id, $heard, true));
                foreach (self::together($recorded) as $firings) {
                    self::record($firings, $flow);
                }
                foreach (self::together($dropped) as $firings) {
                    $firings->delete();
                }
            } catch (Throwable $failure) {
                Reporting::quietly(Reporting::withoutValues($failure));
            }
        });
    }

    /**
     * The rows of these firings that still wait, A_TICK at most a query: by their keys, as taken() finds one and for
     * the same reason, and by their ids those whose key a tick has made null.
     *
     * @param  Collection<int, Firing>  $waiting
     * @return iterable<Builder<Firing>>
     */
    private static function together(Collection $waiting): iterable
    {
        foreach ($waiting->chunk(self::A_TICK) as $some) {
            [$taken, $keyed] = $some->partition(fn (Firing $firing) => $firing->pending_key === null);
            if ($keyed->isNotEmpty()) {
                yield Firing::query()->whereIn('pending_key', $keyed->pluck('pending_key'));
            }
            if ($taken->isNotEmpty()) {
                yield Firing::query()->whereKey($taken->modelKeys())->where('state', Firing::PENDING)->whereNull('pending_key');
            }
        }
    }

    /**
     * Takes a firing whose time has passed, and does with the row as it then stands what its trigger's mode says. One
     * the queue would play here is left untaken. Answers what sweep() counts it as, or null: another tick has done with
     * it, its refusal was stored already, or the queue did not take its run.
     *
     * @param  Firing  $due  its id, flow_id, version_id and pending_key alone
     * @param  Closure(): bool  $plays  whether the queue plays a run elsewhere
     */
    private function settle(Firing $due, Closure $plays): ?string
    {
        if (self::standing($due)[0] === Mode::ON && ! $plays()) {
            return 'held';
        }
        $firing = self::taken($due);
        if ($firing === null) {
            return null;
        }

        // Asked again: a firing of a version activated meanwhile may have taken the row's place before it was taken.
        [$mode, $flow, $trigger] = self::standing($firing);

        return match ($mode) {
            Mode::OFF => Firing::query()->whereKey($firing->getKey())->delete() > 0 ? 'dropped' : null,
            Mode::TRIAL => self::record(Firing::query()->whereKey($firing->getKey())->where('state', Firing::PENDING), $flow) > 0 ? 'recorded' : null,
            Mode::ON => $plays() ? $this->ask($firing, $flow, $trigger) : 'held',
        };
    }

    /**
     * The mode the firing meets now, with the flow and its active version's trigger as read for it: off where that
     * trigger is not the very one that heard the firing.
     *
     * @return array{string, ?Flow, ?Trigger}
     */
    private static function standing(#[\SensitiveParameter] Firing $firing): array
    {
        // As taken() reads the firing: a replica that lags would show the version before an activation.
        $flow = Flow::query()->useWritePdo()->with(['activeVersion' => fn ($version) => $version->useWritePdo()])->find($firing->flow_id);
        $active = $flow?->activeVersion;
        $trigger = $active === null ? null : Trigger::of($active);
        if ($trigger !== null && (int) $firing->version_id !== (int) $active->getKey()) {
            $heard = Version::query()->useWritePdo()->find($firing->version_id);
            $trigger = $heard !== null && Trigger::of($heard)?->mark() === $trigger->mark() ? $trigger : null;
        }

        return [$trigger === null ? Mode::OFF : Mode::of($flow, $trigger, app(Registry::class)), $flow, $trigger];
    }

    /**
     * The firing as it stands once its key is null, from when a later one of its subject begins a window of its own;
     * null where another tick has done with it. One that a tick which died had taken is taken over.
     */
    private static function taken(Firing $due): ?Firing
    {
        if ($due->pending_key !== null) {
            // By the key, as keep() finds the row: by the id MariaDB and MySQL would lock the two indexes the other way
            // round, and a deadlock loses a firing. The time leaves alone a window begun since under the same key.
            Firing::query()->where('pending_key', $due->pending_key)->where('state', Firing::PENDING)
                ->where('due_at', '<=', now('UTC'))->update(['pending_key' => null]);
        }

        return Firing::query()->useWritePdo()->whereKey($due->getKey())->where('state', Firing::PENDING)->whereNull('pending_key')->first();
    }

    /**
     * Makes these firings ones in trial, recorded now, as Firings keeps those of a trigger that only watches. Answers
     * how many.
     *
     * @param  Builder<Firing>  $firings
     */
    private static function record(Builder $firings, Flow $flow): int
    {
        $recorded = Listeners::holding($flow, fn () => $firings->update([
            'state' => Firing::TRIAL, 'due_at' => null, 'pending_key' => null, 'created_at' => now(), 'version_id' => $flow->active_version_id,
        ]));
        $listener = $recorded === 0 ? null : Listener::query()->where('flow_id', $flow->getKey())->first();
        if ($listener !== null) {
            Listeners::recorded($listener, $recorded);
        }

        return $recorded;
    }

    /**
     * Asks for the firing's run, or is answered the one another tick had asked for, and deletes the firing. Null for a
     * run that the queue did not take: its failure was told at that asking, and no second run is asked for.
     *
     * @throws Throwable what the asking threw; the firing is deleted where its refusal was stored all the same
     */
    private function ask(#[\SensitiveParameter] Firing $firing, Flow $flow, Trigger $trigger): ?string
    {
        $key = "firing:{$firing->getKey()}";
        $refusedKey = null;
        $runs = app(QueuedRuns::class);
        try {
            $run = $runs->ask(
                $flow, $firing->input, $trigger->kind, $trigger->caller(), key: $key, origin: $firing->origin(),
                refusedKey: function (Refusal $refusal) use ($trigger, &$refusedKey): string {
                    return $refusedKey = $trigger->refusedKey($refusal);
                },
            );
        } catch (Throwable $failure) {
            // A listener of the refusal's ending threw. Asked for again, the firing would start a run told as refused.
            if ($refusedKey !== null && $runs->held($flow, $refusedKey, onWrite: true) !== null) {
                Firing::query()->whereKey($firing->getKey())->delete();
            }

            throw $failure;
        }
        Firing::query()->whereKey($firing->getKey())->delete();
        if ($run->request_key === $key) {
            return $run->failure === RunFailure::QUEUE ? null : 'started';
        }

        return $run->wasRecentlyCreated ? 'refused' : null;
    }

    /** Five minutes on, so that rows that fault at every tick do not keep the others from being among its A_TICK. */
    private function putOff(Firing $due): void
    {
        try {
            Firing::query()->whereKey($due->getKey())->where('state', Firing::PENDING)->update(['due_at' => now('UTC')->addMinutes(5)]);
        } catch (Throwable $failure) {
            Reporting::quietly(Reporting::withoutValues($failure));
        }
    }
}
