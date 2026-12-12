<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Http\ListParameters;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\PositiveInt;
use NeuroMomentum\Plexus\Support\ThreadRecord;

/**
 * A flow's conversations as the dashboard shows them: the box on the flow's page, the list and one conversation's
 * turns. Read, never written. The listing's query is made here once, for the box and the list alike. A database that
 * has not run the entries' migration holds no entry: its threads are read by their runs alone, and the flow's page has
 * no box.
 */
final class ThreadResource
{
    public const PER_PAGE = 50;

    private const CUT = 200;

    /** Whether the database has the entries' table; asked once, when first needed. */
    private ?bool $entried = null;

    private function entried(): bool
    {
        return $this->entried ??= PlexusConfig::schema()->hasTable('plexus_thread_entries');
    }

    /**
     * The flow's conversations: its threads that hold a run or an entry, less those an evaluation played on. No time
     * is read here: a count is made of it as it is, and `timed()` adds the newest run and entry for the order and the days.
     *
     * @return Builder<Thread>
     */
    public function listed(Flow $flow): Builder
    {
        return Thread::query()
            ->where('plexus_threads.flow_id', $flow->getKey())
            ->whereNull('plexus_threads.meta->evaluation')
            ->where(fn (Builder $held) => $held->whereHas('runs')->when($this->entried(), fn (Builder $or) => $or->orWhereHas('entries')));
    }

    /**
     * The threads with a refused entry, among those a query holds.
     *
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    public function refusedOnly(Builder $query): Builder
    {
        return $this->entried()
            ? $query->whereIn('plexus_threads.id', ThreadEntry::query()->where('kind', 'refused')->select('thread_id'))
            : $query->whereRaw('1 = 0');
    }

    /**
     * The threads a query holds, each with its newest run's start (`last_run`) and its newest entry's creation
     * (`last_entry`), each read once: a derived table named as the threads' own, so a column of a thread is named the
     * same on it. The query is read as it is now; what narrows the threads is put on it before. With no entries'
     * table, there is no `last_entry`.
     *
     * @param  Builder<Thread>  $query
     * @return Builder<Thread>
     */
    public function timed(Builder $query): Builder
    {
        $lastRun = fn () => Run::query()->selectRaw('max(started_at)')->whereColumn('thread_id', 'plexus_threads.id');
        $lastEntry = fn () => ThreadEntry::query()->selectRaw('max(created_at)')->whereColumn('thread_id', 'plexus_threads.id');

        return Thread::query()->fromSub(
            (clone $query)
                ->select('plexus_threads.*')
                ->selectSub($lastRun(), 'last_run')
                ->when($this->entried(), fn (Builder $timed) => $timed->selectSub($lastEntry(), 'last_entry')),
            'plexus_threads',
        );
    }

    /**
     * The later of a thread's newest run's start and newest entry's creation, of a query `timed()` made, written with
     * CASE: the same SQL on every database. Its columns are named as the connection names them, with its prefix.
     * With no entries' table, the newest run's start.
     */
    private function lastTurnSql(): string
    {
        $grammar = Thread::query()->getQuery()->getGrammar();
        $run = $grammar->wrap('plexus_threads.last_run');
        if (! $this->entried()) {
            return $run;
        }
        $entry = $grammar->wrap('plexus_threads.last_entry');

        return "CASE WHEN {$run} IS NULL THEN {$entry} WHEN {$entry} IS NULL THEN {$run} WHEN {$run} >= {$entry} THEN {$run} ELSE {$entry} END";
    }

    /**
     * Bounds the last turn by a day, inclusive; the day is UTC, and the stored time is in the application's zone.
     *
     * @param  Builder<Thread>  $query  made by `timed()`
     */
    public function bound(Builder $query, CarbonImmutable $day, bool $from): void
    {
        $edge = ListParameters::edge($day, $from);
        $query->whereRaw('('.$this->lastTurnSql().') '.($from ? '>=' : '<=').' ?', [$edge]);
    }

    /**
     * The rows of a page of a listing, newest last turn first; the greater thread id first among equal ones.
     *
     * @param  Builder<Thread>  $query  made by `timed()`
     * @return list<array<string, mixed>>
     */
    public function rows(Builder $query, int $page, int $limit = self::PER_PAGE): array
    {
        $threads = $this->counted($query)
            ->orderByDesc('last_turn')
            ->orderByDesc('plexus_threads.id')
            ->forPage($page, $limit)
            ->get();
        $said = $this->lastSaid($threads);

        return $threads->map(fn (Thread $thread) => $this->row($thread, $said[$thread->getKey()] ?? null))->all();
    }

    /**
     * What a thread's answers need besides its columns: its last turn and its counts, each one subquery; with no
     * entries' table, none of them.
     *
     * @param  Builder<Thread>  $query  made by `timed()`
     * @return Builder<Thread>
     */
    public function counted(Builder $query): Builder
    {
        $count = fn (string $model) => $model::query()->selectRaw('count(*)')->whereColumn('thread_id', 'plexus_threads.id');
        $query
            ->select('plexus_threads.*')
            ->selectRaw('('.$this->lastTurnSql().') as last_turn')
            ->selectSub($count(Run::class), 'runs_count');

        return $this->entried()
            ? $query->selectSub($count(ThreadEntry::class), 'entries_count')->selectSub($count(ThreadEntry::class)->where('kind', 'refused'), 'refused_count')
            : $query->selectRaw('0 as entries_count, 0 as refused_count');
    }

    /**
     * The flow's page box: how many conversations, how many with a refused turn, and the three newest. None until the
     * entries' migration is run: the page draws no box then.
     */
    public function box(Flow $flow): ?array
    {
        if (! $this->entried()) {
            return null;
        }

        return [
            'count' => $this->listed($flow)->count(),
            'refused' => $this->refusedOnly($this->listed($flow))->count(),
            'latest' => $this->rows($this->timed($this->listed($flow)), 1, 3),
        ];
    }

    /**
     * A row of the list, of a thread `counted()` chose, with what was last said in it.
     *
     * @return array<string, mixed>
     */
    private function row(Thread $thread, ?string $said): array
    {
        return [
            'id' => $thread->getKey(),
            'key' => $thread->thread_key,
            'began' => EvaluationResource::date($thread->created_at),
            'last' => self::last($thread),
            'turns' => (int) $thread->getAttribute('runs_count') + (int) $thread->getAttribute('entries_count'),
            'refused' => (int) $thread->getAttribute('refused_count'),
            'last_said' => $said,
        ];
    }

    /** The conversation: its totals, the newest fifty turns before a turn (all of them for none), and where earlier ones begin. */
    public function detail(Thread $thread, Flow $flow, ?string $before): ?array
    {
        $record = ThreadRecord::read($thread, keyed: true, entries: $this->entried());
        $end = count($record);
        if ($before !== null) {
            $end = array_search($before, array_column($record, 'key'), true);
            if ($end === false) {
                return null;
            }
        }
        $start = max(0, $end - self::PER_PAGE);
        $shown = array_slice($record, $start, $end - $start);

        $runs = Run::query()
            ->whereIn('id', array_column(array_filter($shown, fn (array $turn) => $turn['kind'] === 'run'), 'run_id'))
            ->with('version:id,number')
            ->get(['id', 'version_id', 'failure', 'tag', 'duration_ms', 'cost_usd', 'output'])
            ->keyBy(fn (Run $run) => (int) $run->getKey());

        // As prune reads it: anything but a positive whole number keeps everything, said as null.
        $days = PositiveInt::of(app(Options::class)->get('retention_days'));
        $cost = Run::query()->where('thread_id', $thread->getKey())->whereNotNull('cost_usd')->selectRaw('sum(cost_usd) as total, count(*) as n')->first();

        return [
            'thread' => [
                'id' => $thread->getKey(),
                'key' => $thread->thread_key,
                'flow' => ['slug' => $flow->slug, 'name' => $flow->name],
                'began' => EvaluationResource::date($thread->created_at),
                'last' => self::last($thread),
                'runs' => (int) $thread->getAttribute('runs_count'),
                'refused' => (int) $thread->getAttribute('refused_count'),
                'entries' => (int) $thread->getAttribute('entries_count') - (int) $thread->getAttribute('refused_count'),
                // As a run's own cost reads: six decimals, null when no run priced a call.
                'cost_usd' => (int) $cost?->getAttribute('n') === 0 ? null : number_format((float) $cost?->getAttribute('total'), 6, '.', ''),
            ],
            'turns' => array_map(function (array $turn) use ($runs) {
                $run = $turn['kind'] === 'run' ? $runs->get($turn['run_id']) : null;

                return $run === null ? $turn : $turn + [
                    'version' => $run->version?->number,
                    'ended_at' => RunResource::endedAt($run->output),
                    'failure' => $run->failure,
                    'tag' => $run->tag,
                    'duration_ms' => $run->duration_ms,
                    'cost_usd' => $run->cost_usd,
                ];
            }, $shown),
            'earlier' => $start > 0 ? $record[$start]['key'] : null,
            'retention_days' => $days,
        ];
    }

    private static function last(Thread $thread): ?string
    {
        $last = $thread->getAttribute('last_turn');

        return is_string($last) ? EvaluationResource::date(CarbonImmutable::parse($last)) : null;
    }

    /**
     * What was last said in each thread of a page: the last text asked, else the last answered, over the thread's
     * record in order, cut by characters. A fixed number of queries serves the page: the newest run of each thread, and
     * the entries placed after it, which are the record's tail. A thread whose tail asked nothing, and that has turns
     * before it, is read whole as `History::record` reads it.
     *
     * @param  Collection<int, Thread>  $threads  chosen by `counted()`
     * @return array<string, string|null> by thread id
     */
    private function lastSaid($threads): array
    {
        if ($threads->isEmpty()) {
            return [];
        }

        $ids = $threads->map(fn (Thread $thread) => $thread->getKey())->all();
        $newest = Run::query()->whereIn('thread_id', $ids)->groupBy('thread_id')->selectRaw('thread_id, max(id) as newest')->pluck('newest', 'thread_id');
        $runs = Run::query()->whereIn('id', $newest->values()->all())->get(['id', 'thread_id', 'input', 'output'])->keyBy('thread_id');
        // An entry follows the newest run when it followed that run or a later one; a thread with no run holds them all.
        $entries = ! $this->entried() ? collect() : ThreadEntry::query()
            ->where(function (Builder $any) use ($ids, $newest) {
                foreach ($ids as $id) {
                    $any->orWhere(fn (Builder $one) => $one->where('thread_id', $id)->when($newest->has($id), fn (Builder $after) => $after->where('after_run_id', '>=', (int) $newest[$id])));
                }
            })
            ->orderBy('id')
            ->get(['id', 'thread_id', 'asked', 'answered'])
            ->groupBy('thread_id');

        $said = [];
        foreach ($threads as $thread) {
            $tail = [];
            if ($runs->has($thread->getKey())) {
                $run = $runs[$thread->getKey()];
                $tail[] = ['asked' => ThreadRecord::said($run->input), 'answered' => ThreadRecord::said($run->output)];
            }
            foreach ($entries->get($thread->getKey(), []) as $entry) {
                $tail[] = ['asked' => $entry->asked, 'answered' => $entry->answered];
            }

            $found = self::latest($tail, 'asked');
            if ($found === null && count($tail) < (int) $thread->getAttribute('runs_count') + (int) $thread->getAttribute('entries_count')) {
                $tail = ThreadRecord::read($thread, entries: $this->entried());
            }
            $said[$thread->getKey()] = $found ?? self::latest($tail, 'asked') ?? self::latest($tail, 'answered');
        }

        return $said;
    }

    /**
     * The last text a side of the turns holds, cut by characters.
     *
     * @param  list<array<string, mixed>>  $turns
     */
    private static function latest(array $turns, string $side): ?string
    {
        for ($i = count($turns) - 1; $i >= 0; $i--) {
            $text = $turns[$i][$side] ?? null;
            if (is_string($text) && $text !== '') {
                return mb_strlen($text) > self::CUT ? mb_substr($text, 0, self::CUT) : $text;
            }
        }

        return null;
    }
}
