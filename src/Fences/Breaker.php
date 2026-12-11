<?php

namespace NeuroMomentum\Plexus\Fences;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\RunStatus;

/**
 * Rests a flow after repeated provider failures, so a provider that is down is not called again and again.
 *
 * The state is one small entry per flow in the application's cache: the times of the failures still inside the
 * window (never more than `failures` of them, so it cannot grow) and the time the rest ends. A cache that is
 * cleared forgets it. Times are stored, not left to the cache's expiry, so the rest is read the same on every store.
 * Where the cache's store can lock, a failure is counted under a lock of the flow: two failures that land at once both
 * count, and a writer that read an older entry never erases a rest set since. Where it cannot (or the lock is not had
 * in 5 seconds, or fails, which is reported) two failures may count as one, and a rest set since can still be erased, only in the very narrow window
 * between the re-read just before the write and the write. A stale writer without the lock that reaches the threshold
 * may also start a fresh rest over a running one, which extends the rest.
 */
class Breaker
{
    public function __construct(private readonly Repository $cache) {}

    /**
     * Whether the flow is resting now. It only reads: a check that refuses must write nothing. A cache that fails is
     * reported and read as no rest: the breaker fails open, and the budget and the limits, which read the
     * database, still hold.
     */
    public function resting(Flow $flow): bool
    {
        return $this->restingUntil($flow) !== null;
    }

    /**
     * When the flow's rest ends, or null when it does not rest now: what {@see resting()} says, with its time, for the
     * dashboard. It only reads, and fails open as resting() does.
     */
    public function restingUntil(Flow $flow): ?CarbonImmutable
    {
        if ($flow->setting('breaker') === null) {
            return null;
        }

        try {
            $until = $this->state($flow)['until'];
        } catch (\Throwable $error) {
            report($error);

            return null;
        }

        return $until !== null && $until > now()->getTimestamp() ? CarbonImmutable::createFromTimestampUTC($until) : null;
    }

    /**
     * Takes in a run that has finished. Only a failure of the provider counts. Neither a run that is done nor a
     * failure of another kind resets the count: it ends by the window passing or by a rest ending.
     *
     * Never throws: the run is finished, stored and paid for, and a cache that fails here must not lose it. The
     * failure is reported and the count goes without it.
     */
    public function report(Flow $flow, Run $run): void
    {
        $settings = $flow->setting('breaker');
        if (! is_array($settings) || $run->status !== RunStatus::FAILED || $run->failure !== 'provider') {
            return;
        }

        try {
            $this->count($flow, $settings);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function count(Flow $flow, array $settings): void
    {
        $store = $this->cache instanceof \Illuminate\Cache\Repository ? $this->cache->getStore() : null;
        if (! $store instanceof LockProvider) {
            $this->tally($flow, $settings);

            return;
        }

        $lock = $store->lock('plexus:breaker-lock:'.$flow->getKey(), 5);
        try {
            $held = $lock->block(5);
        } catch (LockTimeoutException) {
            $held = false;
        } catch (\Throwable $error) {
            // A lock that fails otherwise (a database store with no cache_locks table, say) is reported, and the
            // failure is still counted, without the lock, as on a store that cannot lock.
            report($error);
            $held = false;
        }

        try {
            $this->tally($flow, $settings);
        } finally {
            if ($held) {
                $lock->release();
            }
        }
    }

    private function tally(Flow $flow, array $settings): void
    {
        $now = now()->getTimestamp();
        $state = $this->state($flow);

        // A run that began before the rest and ended inside it adds nothing: the rest is not to be extended.
        if ($state['until'] !== null && $state['until'] > $now) {
            return;
        }

        $from = $now - $settings['window_minutes'] * 60;
        $failures = array_values(array_filter($state['failures'], fn (int $at) => $at > $from));
        $failures[] = $now;

        if (count($failures) >= $settings['failures']) {
            // The count starts again once the rest is over.
            $state = ['failures' => [], 'until' => $now + $settings['rest_minutes'] * 60];
        } else {
            $state = ['failures' => array_slice($failures, -$settings['failures']), 'until' => null];

            // A writer that read an older entry must not erase a rest set since: look again just before writing.
            $latest = $this->state($flow)['until'];
            if ($latest !== null && $latest > $now) {
                return;
            }
        }

        $this->cache->put($this->key($flow), $state, max($settings['window_minutes'], $settings['rest_minutes']) * 60 + 60);
    }

    /** @return array{failures: list<int>, until: ?int} */
    private function state(Flow $flow): array
    {
        $state = $this->cache->get($this->key($flow));

        return [
            'failures' => is_array($state['failures'] ?? null) ? array_values(array_map('intval', $state['failures'])) : [],
            'until' => isset($state['until']) ? (int) $state['until'] : null,
        ];
    }

    private function key(Flow $flow): string
    {
        return 'plexus:breaker:'.$flow->getKey();
    }
}
