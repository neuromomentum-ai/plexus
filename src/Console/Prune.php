<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PositiveInt;

class Prune extends Command
{
    protected $signature = 'plexus:prune';

    protected $description = 'Close runs and evaluations that were left running and queued runs no job came for, and delete what is older than the retention period';

    private const CHUNK = 500;

    public function handle(Registry $registry): int
    {
        // Only a database that has run the queued migration can hold a run a queue made; one that has not is swept as it was.
        $queued = Schema::connection(config('plexus.connection'))->hasColumn('plexus_runs', 'queued_at');

        // A value that is not a positive whole number is no setting: retention keeps everything, the quiet time is 15 minutes.
        $quiet = PositiveInt::of(app(Options::class)->get('abandoned_minutes')) ?? 15;

        // First, so that a run abandoned long ago is closed and then, if old enough, deleted in the same sweep.
        $abandoned = Run::query()
            ->where('status', 'running')
            ->where('started_at', '<', now()->subMinutes($quiet))
            ->when($queued, fn ($query) => $query->whereNull('queued_at'))
            ->update([
                'status' => 'failed',
                'failure' => 'limit',
                'error' => Run::ABANDONED,
                'finished_at' => now(),
            ]);
        if ($queued) {
            // What a queue made is closed one by one: whoever's write ends the row raises the event, and a job that
            // ends it first is left its ending.
            $abandoned += $this->sweep(
                Run::query()->where('status', 'running')->where('started_at', '<', now()->subMinutes($quiet))->whereNotNull('queued_at'),
                fn (Run $run) => $run->close(['status' => 'failed', 'failure' => 'limit', 'error' => Run::ABANDONED, 'finished_at' => now()], 'running'),
            );
        }
        $this->line("Marked {$abandoned} abandoned run(s).");

        if ($queued) {
            $expired = $this->sweep(Run::query()->expired(), fn (Run $run) => $run->expire());
            $this->line("Marked {$expired} expired run(s).");
        } else {
            $this->line('Left out the sweep of queued runs until the migrations are run.');
        }

        // What makes an evaluation abandoned is the model's to say. Half played, it is an error.
        // Each is closed by its own line, the longer of the minutes and its worker's timeout, and says it.
        $evaluations = 0;
        foreach (Evaluation::query()->abandoned()->get() as $evaluation) {
            $evaluations += $evaluation->closeAbandoned() ? 1 : 0;
        }
        $this->line("Marked {$evaluations} abandoned evaluation(s).");

        $setting = app(Options::class)->get('retention_days');
        $days = PositiveInt::of($setting);
        if ($days === null) {
            if ($setting !== null) {
                $this->line('Kept everything: retention_days is not a positive whole number. Set it to null to keep everything on purpose.');
            }

            return self::SUCCESS;
        }

        $line = now()->subDays($days);

        // Steps and messages go first, a chunk of runs at a time, because a database may have no cascading foreign
        // key. A run's messages go by the run, not by their own time, so its question and its answer go together.
        $runs = 0;
        $undigested = 0;
        $messages = 0;
        do {
            $ids = Run::query()->where('started_at', '<', $line)->limit(self::CHUNK)->pluck('id');
            $undigested += Run::query()->whereIn('id', $ids)->undigested()->count();
            Step::query()->whereIn('run_id', $ids)->delete();
            $messages += Message::query()->whereIn('run_id', $ids)->delete();
            $runs += Run::query()->whereIn('id', $ids)->delete();
        } while ($ids->isNotEmpty());
        $this->line("Deleted {$runs} run(s) with their steps.");
        $this->line("{$undigested} of them had not been digested.");

        // An evaluation ages from when it last ended, the order the latest counting one is found by, so what decides
        // a version's mark is what is kept longest: by its start, a replayed failure would go before the pass it took.
        $aged = fn () => Evaluation::query()->where(fn ($query) => $query
            ->where('finished_at', '<', $line)
            ->orWhere(fn ($query) => $query->whereNull('finished_at')->where('resumed_at', '<', $line))
            ->orWhere(fn ($query) => $query->whereNull('finished_at')->whereNull('resumed_at')->where('started_at', '<', $line)));

        // Each flow's stored cases are read once for the run, and the marks, the flows kept whole and the evaluations
        // kept are all decided under that read: read again, a check that throws only some of the time could say a set
        // reads for one decision and not for the next, and a failure kept by none of them would go.
        $reads = $this->readCases($registry);

        // Before any goes, each version one of them belongs to is put in line with its evaluations, so a mark left
        // stale by a failure never settled is taken while that failure is still here to take it.
        // The versions whose stored mark moved are counted: a mark given, taken, or moved to another evaluation.
        $changed = 0;
        Version::query()->whereIn('id', $aged()->select('version_id'))->each(function (Version $version) use (&$changed, $reads) {
            $before = [$version->getRawOriginal('passed_at'), $version->getRawOriginal('evaluation')];
            $read = $reads[(int) $version->flow_id] ?? null;
            $read === null ? $version->reconcile() : $version->reconcileUnder(...$read);
            if ($before !== [$version->getRawOriginal('passed_at'), $version->getRawOriginal('evaluation')]) {
                $changed++;
            }
        });
        $this->line("Changed the mark of {$changed} version(s).");

        // Results first, for the same reason as steps. The runs and threads an evaluation made are ordinary rows.
        // An evaluation a version's mark names is kept at any age: it is that version's pass, which the next
        // evaluation is compared with and an export carries. So is one a person overruled a play of, and the latest
        // counting one of the active version, passed or not.
        // A flow whose cases cannot be read keeps every evaluation: with no way to say which of them stands behind a
        // mark, none is known to be forgettable, and a failure that should have taken a stale mark must outlive it.
        $kept = [];
        foreach ($reads as $id => [$flow, [, $problems]]) {
            if ($problems !== null) {
                $this->line("Kept the evaluations of {$flow->slug}: its cases no longer validate here.");
                $kept[] = $id;
            }
        }

        $marked = array_values(array_unique([
            ...$this->markedEvaluations(),
            ...$this->overruledEvaluations($reads),
            ...$this->latestOfActiveVersions($reads),
        ]));
        $evaluations = 0;
        do {
            $ids = $aged()->whereNotIn('id', $marked)->whereNotIn('flow_id', $kept)->limit(self::CHUNK)->pluck('id');
            EvaluationResult::query()->whereIn('evaluation_id', $ids)->delete();
            $evaluations += Evaluation::query()->whereIn('id', $ids)->delete();
        } while ($ids->isNotEmpty());
        $this->line("Deleted {$evaluations} evaluation(s) with their results.");

        // A message that has lost its run (or never had one) goes by its own time. One whose run_id names no run is
        // such a message too: a database with no enforced foreign key can hold it.
        $messages += $this->deleteInChunks(Message::query()->where('created_at', '<', $line)->where(fn ($query) => $query
            ->whereNull('run_id')
            ->orWhereNotExists(fn ($runs) => $runs->from((new Run)->getTable())->whereColumn((new Run)->getTable().'.id', (new Message)->getTable().'.run_id'))));
        $this->line("Deleted {$messages} message(s).");

        // An entry of a thread goes by its own time, before the thread is judged. A database that has not run the
        // entries' migration holds none, and a thread is judged by its runs and messages as it was.
        $entried = Schema::connection(config('plexus.connection'))->hasTable('plexus_thread_entries');
        if ($entried) {
            $entries = $this->deleteInChunks(ThreadEntry::query()->where('created_at', '<', $line));
            $this->line("Deleted {$entries} entry(ies).");
        } else {
            $this->line('Left out the entries until the migrations are run.');
        }

        // A thread that still holds a run, a message or an entry is a conversation somebody may come back to, however old its row.
        $threads = $this->deleteInChunks(
            Thread::query()->where('created_at', '<', $line)->whereDoesntHave('runs')->whereDoesntHave('messages')->when($entried, fn ($query) => $query->whereDoesntHave('entries')),
            'id',
        );
        $this->line("Deleted {$threads} thread(s).");

        return self::SUCCESS;
    }

    /**
     * Closes the rows the query lists, one by one, by id in chunks, each by $close: true when this write ended the row,
     * and then the event is raised. A listener that throws is reported and the sweep goes on. Returns the rows written.
     */
    private function sweep($query, callable $close): int
    {
        $written = 0;
        $last = 0;
        do {
            $rows = (clone $query)->where('id', '>', $last)->orderBy('id')->limit(self::CHUNK)->get();
            foreach ($rows as $run) {
                $last = $run->getKey();
                if (! $close($run)) {
                    continue;
                }
                $written++;
                try {
                    event(new RunEnded($run));
                } catch (\Throwable $error) {
                    report($error);
                }
            }
        } while ($rows->count() === self::CHUNK);

        return $written;
    }

    /**
     * Each flow that holds cases, with what {@see Flow::caseSetOrProblems()} answers of them, read once, in the order
     * of the flows' ids.
     *
     * @return array<int, array{0: Flow, 1: array{0: ?CaseSet, 1: ?list<string>}}> by the flow's id
     */
    private function readCases(Registry $registry): array
    {
        $reads = [];
        Flow::query()->whereNotNull('cases')->orderBy('id')->each(function (Flow $flow) use ($registry, &$reads) {
            $reads[(int) $flow->getKey()] = [$flow, $flow->caseSetOrProblems($registry)];
        });

        return $reads;
    }

    /**
     * The latest counting evaluation of the version, under its flow's cases as this run read them; a flow this run
     * did not read (one that holds no cases) is read as {@see Evaluation::latestCounting()} reads it.
     *
     * @param  array<int, array{0: Flow, 1: array{0: ?CaseSet, 1: ?list<string>}}>  $reads
     */
    private function latestCounting(Version $version, array $reads): ?Evaluation
    {
        $read = $reads[(int) $version->flow_id] ?? null;
        if ($read === null) {
            return Evaluation::latestCounting($version);
        }
        [$flow, [$set]] = $read;

        return $set === null ? null : Evaluation::latestCountingUnder($version, $flow, $set);
    }

    /** @return list<int> the evaluations named by versions' marks */
    private function markedEvaluations(): array
    {
        return Version::query()->whereNotNull('evaluation')->pluck('evaluation')
            ->map(fn (?array $mark) => $mark['evaluation'] ?? null)
            ->filter(fn ($id) => is_int($id))
            ->values()->all();
    }

    /**
     * The evaluations a person decided a play of: one of their results holds an overrule that stands, or the history
     * of one withdrawn. That decision, and its withdrawal, are not removed by age. With them, the latest counting
     * evaluation of each version one of them passed: kept alone, an old overruled pass would outlive the later
     * failure that took its mark, and the next reconcile would mark the version by it again.
     *
     * That one is the latest that counts under the flow's case set as it stands. When the flow's set has been replaced
     * (or removed) since an overruled pass was played, nothing of that pass's own set counts, and the later failure
     * would go by age while the pass stays, to count again, with the failure gone, the day the old set is given back:
     * so for an overruled pass whose cases hash is not its flow's now, every evaluation of the same version, version
     * hash and cases hash that ended at or after it is kept too. Compared as stored; no set is read for it.
     *
     * @param  array<int, array{0: Flow, 1: array{0: ?CaseSet, 1: ?list<string>}}>  $reads
     * @return list<int>
     */
    private function overruledEvaluations(array $reads): array
    {
        $standing = EvaluationResult::query()->whereNotNull('overruled_at')->distinct()->pluck('evaluation_id')->all();
        // Decided here, not by the database: an empty list or a JSON null is no history, and the two drivers do not
        // read a JSON column alike. Only the plays that were ever overruled have a value at all.
        $withdrawn = EvaluationResult::query()->whereNotNull('overrule_history')->get(['evaluation_id', 'overrule_history'])
            ->filter(fn (EvaluationResult $result) => ! empty($result->overrule_history))
            ->pluck('evaluation_id')->all();
        $ids = array_values(array_unique(array_map('intval', [...$standing, ...$withdrawn])));

        $passed = Evaluation::query()->whereIn('id', $ids)->where('status', 'passed')->select('version_id');
        $latest = Version::query()->whereIn('id', $passed)->get()
            ->map(fn (Version $version) => $this->latestCounting($version, $reads)?->getKey())
            ->filter()->all();

        return [...$ids, ...$latest, ...$this->endedLaterOnAReplacedSet($ids)];
    }

    /**
     * For each overruled pass whose cases hash is not its flow's now, the evaluations of its version, version hash and
     * cases hash that ended (passed or failed) at or after it, the pass itself among them. Hashes as stored, no set read.
     *
     * @param  list<int>  $overruled
     * @return list<int>
     */
    private function endedLaterOnAReplacedSet(array $overruled): array
    {
        $passes = Evaluation::query()->whereIn('id', $overruled)->where('status', 'passed')->whereNotNull('finished_at')
            ->get(['id', 'flow_id', 'version_id', 'version_hash', 'cases_hash', 'finished_at']);
        $current = Flow::query()->whereIn('id', $passes->pluck('flow_id')->unique()->values())->pluck('cases_hash', 'id');

        $kept = [];
        foreach ($passes as $pass) {
            $now = $current[$pass->flow_id] ?? null;
            if ($pass->cases_hash === $now) {
                continue;
            }
            $later = Evaluation::query()->where('version_id', $pass->version_id)->where('version_hash', $pass->version_hash)
                ->where('cases_hash', $pass->cases_hash)->whereIn('status', ['passed', 'failed'])
                ->whereNotNull('finished_at')->where('finished_at', '>=', $pass->finished_at)->pluck('id');
            array_push($kept, ...$later->map(fn ($id) => (int) $id)->all());
        }

        return $kept;
    }

    /**
     * The latest counting evaluation of each flow's active version, passed or not: what is said of the version that
     * is active does not disappear by age.
     *
     * @param  array<int, array{0: Flow, 1: array{0: ?CaseSet, 1: ?list<string>}}>  $reads
     * @return list<int>
     */
    private function latestOfActiveVersions(array $reads): array
    {
        return Version::query()->whereIn('id', Flow::query()->whereNotNull('active_version_id')->select('active_version_id'))->get()
            ->map(fn (Version $version) => $this->latestCounting($version, $reads)?->getKey())
            ->filter()->values()->all();
    }

    private function deleteInChunks($query, string $key = 'id'): int
    {
        $total = 0;
        do {
            $ids = (clone $query)->limit(self::CHUNK)->pluck($key);
            $total += $ids->isEmpty() ? 0 : $query->getModel()->newQuery()->whereIn($key, $ids)->delete();
        } while ($ids->isNotEmpty());

        return $total;
    }
}
