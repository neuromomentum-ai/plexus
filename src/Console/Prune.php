<?php

namespace NeuroMomentum\Plexus\Console;

use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Engine\Ending;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Models\AgentCall;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\PositiveInt;
use NeuroMomentum\Plexus\Support\Reporting;

class Prune extends Command
{
    protected $signature = 'plexus:prune';

    protected $description = 'Close runs and evaluations that were left running and queued runs no job came for, and delete what is older than the retention period';

    private const CHUNK = 500;

    public function handle(Registry $registry): int
    {
        // Only a database that has run the queued migration can hold a run a queue made.
        $queued = PlexusConfig::schema()->hasColumn('plexus_runs', 'queued_at');

        $this->closeAbandonedRuns($queued);
        $this->expireWaitingRuns($queued);
        $this->closeAbandonedEvaluations();
        $this->forgetFailureMails();

        $line = $this->retentionLine();
        if ($line === null) {
            return self::SUCCESS;
        }

        $messages = $this->deleteRuns($line);
        $this->deleteFirings($line);

        // Each flow's stored cases are read once for the run, and the marks, the flows kept whole and the evaluations
        // kept are all decided under that read: read again, a check that throws only some of the time could say a set
        // reads for one decision and not for the next, and a failure kept by none of them would go.
        $reads = $this->readCases($registry);

        $this->settleMarks($line, $reads);
        $this->deleteEvaluations($line, $reads);
        $this->deleteMessages($line, $messages);
        $entried = $this->deleteEntries($line);
        $this->deleteThreads($line, $entried);

        return self::SUCCESS;
    }

    /** Removes the mails' rows of flows that are gone. A fault is reported: the retention does not wait for this table. */
    private function forgetFailureMails(): void
    {
        if (! FailureMail::migrated()) {
            return;
        }

        try {
            FailureMail::forget();
        } catch (\Throwable $failure) {
            Reporting::quietly($failure);
        }
    }

    /** Closes the runs left running, and says how many. */
    private function closeAbandonedRuns(bool $queued): void
    {
        // Only a database that has run the waits' migration can hold a run taken on after a wait or sent on.
        $waits = Wait::migrated();
        // First, so that a run abandoned long ago is closed and then, if old enough, deleted in the same sweep.
        $abandoned = Run::query()
            ->abandoned()
            ->when($queued, fn ($query) => $query->whereNull('queued_at'))
            ->when($waits, fn ($query) => $query->whereNull('resumed_at'))
            ->update(Run::abandonedEnding());
        if ($queued || $waits) {
            // Runs a queue made, taken on after a wait or sent on are closed one by one: whoever's write ends the row
            // raises the event, and a job that ends it first is left its ending.
            $abandoned += $this->sweep(
                Run::query()->abandoned()->where(fn ($made) => $made
                    ->when($queued, fn ($query) => $query->whereNotNull('queued_at'))
                    ->when($waits, fn ($query) => $query->orWhereNotNull('resumed_at'))),
                function (Run $run) use ($waits): bool {
                    if (! $run->closeAbandoned()) {
                        return false;
                    }
                    if ($waits && $run->resumed_at !== null) {
                        $this->closeWaitingStep($run);
                    }

                    return true;
                },
            );
        }
        $this->line("Marked {$abandoned} abandoned run(s).");
    }

    /**
     * Closes, with the run's ending, the step left open at the latest wait of a run taken on after a wait,
     * then clears that wait's snapshot, the step first since it reads its time from the snapshot.
     * A wait or snapshot that cannot be handled is reported; the run has ended and its event is still raised.
     */
    private function closeWaitingStep(Run $run): void
    {
        try {
            $wait = Wait::query()->useWritePdo()->where('run_id', $run->getKey())->orderByDesc('id')->first();
            if ($wait === null) {
                return;
            }

            $interpreter = app(Interpreter::class);
            $interpreter->closeWaitingStep($wait, $run->error, $run->failure);
            $interpreter->clearSnapshot($wait);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    /** Closes the queued runs no job came for, or says the sweep is left out until the migrations are run. */
    private function expireWaitingRuns(bool $queued): void
    {
        if ($queued) {
            $expired = $this->sweep(Run::query()->expired(), fn (Run $run) => $run->expire());
            $this->line("Marked {$expired} expired run(s).");
        } else {
            $this->line('Left out the sweep of queued runs until the migrations are run.');
        }
    }

    /** Closes the evaluations left running, and says how many. */
    private function closeAbandonedEvaluations(): void
    {
        // What makes an evaluation abandoned is the model's to say. Half played, it is an error.
        // Each is closed by its own line, the longer of the minutes and its worker's timeout, and says it.
        $evaluations = 0;
        foreach (Evaluation::query()->abandoned()->get() as $evaluation) {
            $evaluations += $evaluation->closeAbandoned() ? 1 : 0;
        }
        $this->line("Marked {$evaluations} abandoned evaluation(s).");
    }

    /** The line older than which rows go; null when retention keeps everything, after saying why when a value is set. */
    private function retentionLine(): ?CarbonInterface
    {
        // A value that is not a positive whole number is no setting: retention keeps everything.
        $setting = app(Options::class)->get('retention_days');
        $days = PositiveInt::of($setting);
        if ($days === null) {
            if ($setting !== null) {
                $this->line('Kept everything: retention_days is not a positive whole number. Set it to null to keep everything on purpose.');
            }

            return null;
        }

        return now()->subDays($days);
    }

    /**
     * Deletes the runs older than the line with their steps, waits, kept states and messages; returns the messages
     * deleted. A run that waits is kept at any age; one taken on after a wait or sent on goes once that is older too,
     * a stopped run once its finished_at is.
     */
    private function deleteRuns(CarbonInterface $line): int
    {
        // Only a database that has run the waits' migration holds a run that waits, a wait, or a run taken on after one.
        $waits = Wait::migrated();
        $halts = Halt::migrated();
        $calls = array_keys(array_filter([AgentCall::class => AgentToken::migrated(), ToolCall::class => ToolCall::migrated()]));
        // Steps, waits, kept states, messages and the calls of agents and of tools go first, a chunk of runs at a time, because a database
        // may have no cascading foreign key. A run's messages go by the run, not by their own time, so its question and
        // its answer go together.
        $runs = 0;
        $undigested = 0;
        $messages = 0;
        // Measured on MariaDB 11.4, 6000 runs: a full scan (type ALL), where the start alone scanned the (flow_id, started_at) index only; both estimate every row, read once a day, off the chat path.
        $aged = fn () => Run::query()
            ->where('started_at', '<', $line)
            ->when($waits, fn ($query) => $query->where('status', '!=', RunStatus::WAITING)
                ->where(fn ($taken) => $taken->whereNull('resumed_at')->orWhere('resumed_at', '<', $line))
                ->where(fn ($stopped) => $stopped->whereNull('failure')->orWhere('failure', '!=', RunFailure::STOPPED)->orWhere('finished_at', '<', $line)));
        do {
            $found = $aged()->limit(self::CHUNK)->pluck('id');
            // Read ahead of the transaction, which begins with a write: SQLite does not let one that reads first wait.
            // By run, so a caller's state is held before that of the run it called, as a press holds them.
            $states = $halts
                ? Halt::query()->useWritePdo()->whereIn('run_id', $found)->orderBy('run_id')->orderBy('id')->pluck('id')
                : $found->take(0);
            $sweep = function () use ($aged, $found, $states, $waits, $halts, $calls): array {
                $ids = $found;
                if ($halts) {
                    // The kept states first, the order a press and its job hold them in. By their own ids, one by one,
                    // as deleteByOwnIds() takes them.
                    $hold = ['turn' => DB::raw('turn')];
                    $states->each(fn (int $id) => Halt::query()->whereKey($id)->update($hold));
                    if ($states->isEmpty()) {
                        // SQLite's write first, which holds nothing elsewhere.
                        Halt::query()->whereIn('id', [])->update($hold);
                    }
                    // Asked again and held: a run sent on since it was found keeps its rows. One by one, here and at
                    // the delete: for a list of ids MySQL and MariaDB may read a small table whole and hold every row.
                    $ids = $found->filter(fn (int $id) => $aged()->whereKey($id)->lockForUpdate()->value('id') !== null)->values();
                }
                $undigested = Run::query()->whereIn('id', $ids)->undigested()->count();
                // Waits and kept states, taken by their own ids, go first: a play's next step then waits less.
                if ($halts) {
                    if ($waits) {
                        $this->deleteByOwnIds(Wait::query(), $ids);
                    }
                    $this->deleteByOwnIds(Halt::query(), $ids);
                }
                if ($waits && ! $halts) {
                    Wait::query()->whereIn('run_id', $ids)->delete();
                }
                $messages = $this->deleteWhatRunsLeft($ids, $calls);
                $deleted = $halts
                    ? $ids->sum(fn (int $id) => Run::query()->whereKey($id)->delete())
                    : Run::query()->whereIn('id', $ids)->delete();

                return [$deleted, $undigested, $messages];
            };
            // Without the kept states no run can be sent on, and a transaction would begin with a read, which SQLite
            // does not let wait. A deadlocked sweep is tried again, and only what was committed is counted.
            [$deleted, $unread, $gone] = $halts ? (new Run)->getConnection()->transaction($sweep, 3) : $sweep();
            $runs += $deleted;
            $undigested += $unread;
            $messages += $gone;
        } while ($found->isNotEmpty());
        $this->line("Deleted {$runs} run(s) with their steps.");
        $this->line("{$undigested} of them had not been digested.");

        return $messages;
    }

    /**
     * Deletes these runs' steps, messages and the calls kept in the tables that are there.
     *
     * @param  Collection<int, int>  $runs
     * @param  list<class-string<AgentCall|ToolCall>>  $calls
     * @return int how many messages
     */
    private function deleteWhatRunsLeft(Collection $runs, array $calls): int
    {
        // Before the steps, which a tool's call names.
        foreach ($calls as $kept) {
            $this->deleteByOwnIds($kept::query(), $runs);
        }
        Step::query()->whereIn('run_id', $runs)->delete();

        return Message::query()->whereIn('run_id', $runs)->delete();
    }

    /**
     * Deletes these runs' rows of the query's table one by one, each by its own id: by run id MySQL and MariaDB hold
     * gaps, or a whole small table, and a stop or a run that begins to wait deadlocks with the sweep.
     *
     * @param  Collection<int, int>  $runs
     */
    private function deleteByOwnIds(Builder $query, Collection $runs): void
    {
        (clone $query)->whereIn('run_id', $runs)->pluck('id')->each(fn (int $id) => (clone $query)->whereKey($id)->delete());
    }

    /** Deletes the firings kept since before the line, by their own time; returns how many. */
    private function deleteFirings(CarbonInterface $line): int
    {
        // Only a database that has run the listeners' migration holds a firing.
        if (! Listener::migrated()) {
            $this->line('Left out the kept firings until the migrations are run.');

            return 0;
        }

        $firings = $this->deleteInChunks(Firing::query()->where('created_at', '<', $line));
        $this->line("Deleted {$firings} kept firings.");

        return $firings;
    }

    /** A fresh query of the evaluations older than the line. */
    private function aged(CarbonInterface $line): Builder
    {
        // An evaluation ages from when it last ended, the order the latest counting one is found by, so what decides
        // a version's mark is what is kept longest: by its start, a replayed failure would go before the pass it took.
        return Evaluation::query()->where(fn ($query) => $query
            ->where('finished_at', '<', $line)
            ->orWhere(fn ($query) => $query->whereNull('finished_at')->where('resumed_at', '<', $line))
            ->orWhere(fn ($query) => $query->whereNull('finished_at')->whereNull('resumed_at')->where('started_at', '<', $line)));
    }

    /**
     * Puts each version an aged evaluation belongs to in line with its evaluations, and says how many marks moved.
     *
     * @param  array<int, array{0: Flow, 1: array{0: ?CaseSet, 1: ?list<string>}}>  $reads
     */
    private function settleMarks(CarbonInterface $line, array $reads): void
    {
        // Before any goes, each version one of them belongs to is put in line with its evaluations, so a mark left
        // stale by a failure never settled is taken while that failure is still here to take it.
        // The versions whose stored mark moved are counted: a mark given, taken, or moved to another evaluation.
        $changed = 0;
        Version::query()->whereIn('id', $this->aged($line)->select('version_id'))->each(function (Version $version) use (&$changed, $reads) {
            $before = [$version->getRawOriginal('passed_at'), $version->getRawOriginal('evaluation')];
            $read = $reads[(int) $version->flow_id] ?? null;
            $read === null ? $version->reconcile() : $version->reconcileUnder(...$read);
            if ($before !== [$version->getRawOriginal('passed_at'), $version->getRawOriginal('evaluation')]) {
                $changed++;
            }
        });
        $this->line("Changed the mark of {$changed} version(s).");
    }

    /**
     * Deletes the aged evaluations no mark, overrule or active version keeps, with their results.
     *
     * @param  array<int, array{0: Flow, 1: array{0: ?CaseSet, 1: ?list<string>}}>  $reads
     */
    private function deleteEvaluations(CarbonInterface $line, array $reads): void
    {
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
            $ids = $this->aged($line)->whereNotIn('id', $marked)->whereNotIn('flow_id', $kept)->limit(self::CHUNK)->pluck('id');
            EvaluationResult::query()->whereIn('evaluation_id', $ids)->delete();
            $evaluations += Evaluation::query()->whereIn('id', $ids)->delete();
        } while ($ids->isNotEmpty());
        $this->line("Deleted {$evaluations} evaluation(s) with their results.");
    }

    /** Deletes the messages older than the line that have no run, and says how many went with the runs' too. */
    private function deleteMessages(CarbonInterface $line, int $withRuns): void
    {
        $messages = $withRuns;
        // A message that has lost its run (or never had one) goes by its own time. One whose run_id names no run is
        // such a message too: a database with no enforced foreign key can hold it.
        $messages += $this->deleteInChunks(Message::query()->where('created_at', '<', $line)->where(fn ($query) => $query
            ->whereNull('run_id')
            ->orWhereNotExists(fn ($runs) => $runs->from((new Run)->getTable())->whereColumn((new Run)->getTable().'.id', (new Message)->getTable().'.run_id'))));
        $this->line("Deleted {$messages} message(s).");
    }

    /** Deletes the thread entries older than the line; answers whether the table is there. */
    private function deleteEntries(CarbonInterface $line): bool
    {
        // An entry of a thread goes by its own time, before the thread is judged. A database that has not run the
        // entries' migration holds none, and a thread is judged by its runs and messages alone.
        $entried = PlexusConfig::schema()->hasTable('plexus_thread_entries');
        if ($entried) {
            $entries = $this->deleteInChunks(ThreadEntry::query()->where('created_at', '<', $line));
            $this->line("Deleted {$entries} entry(ies).");
        } else {
            $this->line('Left out the entries until the migrations are run.');
        }

        return $entried;
    }

    /** Deletes the threads older than the line that hold nothing more. */
    private function deleteThreads(CarbonInterface $line, bool $entried): void
    {
        // A thread that still holds a run, a message or an entry is a conversation somebody may come back to, however old its row.
        $threads = $this->deleteInChunks(
            Thread::query()->where('created_at', '<', $line)->whereDoesntHave('runs')->whereDoesntHave('messages')->when($entried, fn ($query) => $query->whereDoesntHave('entries')),
        );
        $this->line("Deleted {$threads} thread(s).");
    }

    /**
     * Closes the rows the query lists, one by one, by id in chunks, each by $close: true when this write ended the row,
     * and then the triggers are told and the event is raised. A listener that throws is reported and the sweep goes on.
     * Returns the rows written.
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
                app(Ending::class)->told($run, reporting: true);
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
     * The evaluations a person decided a play of (an overrule that stands, or one withdrawn), and the latest counting
     * one of each version one of them passed: with a later failure gone, the old pass would mark the version again.
     * endedLaterOnAReplacedSet() keeps the same for a pass on a case set the flow has since replaced.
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

        $passed = Evaluation::query()->whereIn('id', $ids)->where('status', EvaluationStatus::PASSED)->select('version_id');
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
        $passes = Evaluation::query()->whereIn('id', $overruled)->where('status', EvaluationStatus::PASSED)->whereNotNull('finished_at')
            ->get(['id', 'flow_id', 'version_id', 'version_hash', 'cases_hash', 'finished_at']);
        $current = Flow::query()->whereIn('id', $passes->pluck('flow_id')->unique()->values())->pluck('cases_hash', 'id');

        $kept = [];
        foreach ($passes as $pass) {
            $now = $current[$pass->flow_id] ?? null;
            if ($pass->cases_hash === $now) {
                continue;
            }
            $later = Evaluation::query()->where('version_id', $pass->version_id)->where('version_hash', $pass->version_hash)
                ->where('cases_hash', $pass->cases_hash)->whereIn('status', EvaluationStatus::JUDGED)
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

    private function deleteInChunks($query): int
    {
        $total = 0;
        do {
            $ids = (clone $query)->limit(self::CHUNK)->pluck('id');
            $total += $ids->isEmpty() ? 0 : $query->getModel()->newQuery()->whereIn('id', $ids)->delete();
        } while ($ids->isNotEmpty());

        return $total;
    }
}
