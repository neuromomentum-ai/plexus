<?php

namespace NeuroMomentum\Plexus\Fences;

use NeuroMomentum\Plexus\Engine\Prices;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Lock;

/** What stands in front of a run: each fence may refuse it, before any model is called or any row written. */
class Fences
{
    public function __construct(private readonly Registry $registry, private readonly Breaker $breaker) {}

    /**
     * The checks run in a fixed order, cheapest and most absolute first, so the reason a caller is given is the
     * most basic one that holds: unpriced, resting, budget, rate. The first to refuse ends the check.
     */
    public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
    {
        return $this->ofTheFlow($flow, $version)
            ?? $this->rate($flow, $thread, $caller, $tag);
    }

    /**
     * Asks check() and, when nothing refuses, stores the run by $store; when the flow has a limit, both under the
     * flow's lock, so that of runs asked for at once each counts those stored before it, and a limit holds to the run.
     * The lock is let go once the row is stored, before anything is played. A flow with no limit takes no lock:
     * nothing else it is asked counts runs being stored, since a budget counts what was spent, which a run being
     * played has not stored yet. A host's own check() is asked here as it is anywhere.
     *
     * Asked inside a transaction of your own, on MariaDB, MySQL and SQLite the count reads that transaction's snapshot:
     * runs others stored after its first read are not counted. (On PostgreSQL's default READ COMMITTED each statement
     * reads afresh, but the flow's lock then lasts until your transaction commits.) Ask for runs outside a transaction.
     */
    public function admit(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag, \Closure $store): Refusal|Run
    {
        $admit = fn () => $this->check($flow, $version, $thread, $caller, $tag) ?? $store();

        return $this->locks($flow) ? app(Lock::class)->hold('flow.'.$flow->getKey(), $admit) : $admit();
    }

    /**
     * Whether admit() takes the flow's lock: it does for a flow with a limit. Plexus::run() asks it too, to store such
     * a run under the lock and play it after, so that the lock is never held across a model call.
     */
    public function locks(Flow $flow): bool
    {
        return $flow->setting('limits', []) !== [];
    }

    /**
     * The fences that speak of the flow, asked again when a stored run is about to be played: unpriced, resting,
     * budget, in check()'s order. The rate is not asked again: it was asked when the run was asked for, and a queued
     * run counts toward it while it waits on the queue.
     */
    public function again(Flow $flow, Version $version): ?Refusal
    {
        return $this->ofTheFlow($flow, $version);
    }

    /**
     * The fences that speak of the flow alone: unpriced, resting, budget, in that order, the first to refuse ending
     * them. check() asks them before the rate and again() alone; neither asks the other, so a host's own of one does
     * not change the other.
     */
    private function ofTheFlow(Flow $flow, Version $version): ?Refusal
    {
        return $this->unpriced($flow, $version)
            ?? $this->resting($flow)
            ?? $this->budget($flow);
    }

    /**
     * With a budget, a node that calls a model must name one that has a price: spending that cannot be priced
     * cannot be counted. A node that names no model is unpriced too, since the provider's default is unknown here.
     */
    protected function unpriced(Flow $flow, Version $version): ?Refusal
    {
        if ($flow->setting('budget') === null) {
            return null;
        }

        // A stored graph that no longer validates here is not this fence's to judge: the run fails on it and is
        // recorded, as it is without a budget.
        try {
            $nodes = $version->graph($this->registry)->nodes();
        } catch (InvalidGraph) {
            return null;
        }

        foreach ($nodes as $node) {
            if (! $this->registry->nodeType($node['type'])->callsModel()) {
                continue;
            }

            $model = $node['config']['model'] ?? null;
            if (! is_string($model) || Prices::find($model) === null) {
                return $this->refuse($flow, 'unpriced');
            }
        }

        return null;
    }

    /** Refuses a run while the breaker rests the flow. The breaker only reads here. */
    protected function resting(Flow $flow): ?Refusal
    {
        return $this->breaker->resting($flow) ? $this->refuse($flow, 'resting') : null;
    }

    /**
     * Refuses a run when the calendar day's or month's spend (UTC), in the budget's currency, has reached its limit.
     *
     * The spend is read under no lock of its own, and a step's cost is stored only when its model call returns: every run
     * already playing when the limit is reached is finished and counted (a waiting run is asked again when its job
     * takes it, again()), so a budget holds within the runs in flight, not to the cent.
     */
    protected function budget(Flow $flow): ?Refusal
    {
        $budget = $flow->setting('budget');
        if (! is_array($budget)) {
            return null;
        }

        $now = now('UTC');
        foreach (['day' => $now->copy()->startOfDay(), 'month' => $now->copy()->startOfMonth()] as $period => $from) {
            if (Spend::of($flow, $from) * $budget['usd_rate'] >= $budget[$period]) {
                $refusal = $this->refuse($flow, 'budget');

                return new Refusal($refusal->reason, $refusal->text, $period);
            }
        }

        return null;
    }

    /**
     * Refuses a run when any of the flow's limits already holds its maximum. A limit with a tag speaks only of runs
     * of that tag. A run that is done counts, and so does one still running, since its model call is being paid for
     * now; a running row whose start, or taking on after a wait, whichever is later, was the abandoned minutes ago or
     * more does not, so a run whose process died cannot hold a slot for long. A run that waits on the queue counts as a running one does, until the minutes it may wait have passed
     * (its start is its asking time while it waits): one that expired and was never closed holds no slot.
     * A run that waits for an answer or a time (status waiting) counts as a done one does, by its start: while its start
     * is within the limit's per_hours, and not after. A failed run never counts, and an evaluation's run never.
     *
     * Asked by admit(), the count is read under the flow's lock, from the write connection, so runs asked for at once
     * are counted one after the other; asked by check() alone (a page's reading, Run now's question before its press),
     * it is read without one. Asked inside a transaction of your own, on MariaDB, MySQL and SQLite the count
     * reads that transaction's snapshot: runs others stored after its first read are not counted. (On PostgreSQL's
     * default READ COMMITTED each statement reads afresh.) Ask for runs outside a transaction.
     */
    protected function rate(Flow $flow, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
    {
        foreach ($flow->setting('limits', []) as $limit) {
            if (isset($limit['tag']) && $limit['tag'] !== $tag) {
                continue;
            }

            // A run with no caller (or no thread) cannot be told apart from others, so that limit leaves it alone.
            [$column, $who] = $this->who($limit, $thread, $caller);
            if ($who === null) {
                continue;
            }

            $count = $this->counted($flow, $limit, $column, (string) $who);

            if ($count >= $limit['max']) {
                return $this->refuse($flow, 'rate');
            }
        }

        return null;
    }

    /**
     * What each of the flow's limits has used and has left for this caller and thread, in the settings' order, by the
     * same count rate() refuses by. It is a reading: no lock is taken and nothing is stored, so what it says can be
     * one run behind runs being asked for at once. A limit with no one to count (no caller, or no thread) has no
     * used or left and does not apply; nor does a limit whose tag is not the one asked about.
     *
     * @return list<array{name: string, by: string, tag: ?string, max: int, per_hours: int, used: ?int, left: ?int, applies: bool}>
     */
    public function limits(Flow $flow, ?Thread $thread, ?string $caller, ?string $tag): array
    {
        $limits = [];
        foreach ($flow->setting('limits', []) as $limit) {
            [$column, $who] = $this->who($limit, $thread, $caller);

            $used = $who === null ? null : $this->counted($flow, $limit, $column, (string) $who);
            $limits[] = [
                'name' => $limit['name'],
                'by' => $limit['by'],
                'tag' => $limit['tag'] ?? null,
                'max' => $limit['max'],
                'per_hours' => $limit['per_hours'],
                'used' => $used,
                'left' => $used === null ? null : max(0, $limit['max'] - $used),
                'applies' => $who !== null && (! isset($limit['tag']) || $limit['tag'] === $tag),
            ];
        }

        return $limits;
    }

    /**
     * The column a limit counts by and whom it counts: [column, value], the thread's key or the caller; the value null
     * when there is no one to count. What rate() and limits() both read a limit by.
     *
     * @return array{0: string, 1: mixed}
     */
    private function who(array $limit, ?Thread $thread, ?string $caller): array
    {
        return $limit['by'] === 'thread' ? ['thread_id', $thread?->getKey()] : ['caller', $caller];
    }

    /** The runs a limit counts for one caller or thread: what rate() refuses by and limits() reports. */
    private function counted(Flow $flow, array $limit, string $column, string $who): int
    {
        return Run::query()
            ->useWritePdo()
            ->where('flow_id', $flow->getKey())
            ->where($column, $who)
            ->where(fn ($query) => $query->whereIn('status', [RunStatus::DONE, RunStatus::WAITING])
                ->orWhere(fn ($running) => $running->atWork())
                ->orWhere(fn ($inQueue) => $inQueue->inQueue()))
            ->where('triggered_by', '!=', StartedBy::EVALUATION)
            ->where('started_at', '>', now()->subHours($limit['per_hours']))
            ->when(isset($limit['tag']), fn ($query) => $query->where('tag', $limit['tag']))
            ->count();
    }

    /** A refusal with the words the flow's settings give that reason; none given is an empty text. */
    protected function refuse(Flow $flow, string $reason): Refusal
    {
        $text = $flow->setting('refused.'.$reason, '');

        return new Refusal($reason, is_string($text) ? $text : '');
    }
}
