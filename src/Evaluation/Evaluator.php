<?php

namespace NeuroMomentum\Plexus\Evaluation;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\NotReplayable;
use NeuroMomentum\Plexus\Exceptions\TurnsDoNotFit;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Shown;
use NeuroMomentum\Plexus\Support\UtcSeconds;
use NeuroMomentum\Plexus\Versions\Pins;

/**
 * Plays a flow's cases against one version, N times, through the interpreter itself, and records every result.
 * No fence is asked and nothing is budgeted: an evaluation is started on purpose, by someone who agreed to its cost.
 */
class Evaluator
{
    private const WHY_LENGTH = 2000;

    private const CUT = ' [cut]';

    private const CASES_CHANGED = "The flow's cases changed while it was being played.";

    private const NOT_QUEUED = 'It stopped because a play could not be handed to the queue.';

    private const UNFINISHED = 'It stopped because its worker did not finish a play.';

    public function __construct(
        private readonly Interpreter $interpreter,
        private readonly Registry $registry,
    ) {}

    /**
     * $runs null plays the case set's own number of runs. $progress is called with each result once it is stored.
     * Anything this does not expect closes the evaluation as an error, with the results it finished, and is let
     * out. plexus:prune closes one whose process was killed outright.
     *
     * @throws ComponentsChanged when the host's components are not those the version was made with
     * @throws InvalidGraph when the version's stored graph does not validate, with each problem named
     * @throws \RuntimeException when the version's flow has no case set
     * @throws InvalidCases when the flow's stored cases do not validate, with each problem named
     * @throws TurnsDoNotFit when a case's turn does not fit the input the version names; no row is written
     */
    public function play(Version $version, ?int $runs = null, ?Closure $progress = null): Evaluation
    {
        [$evaluation, $flow, $set] = $this->opened($version, $runs, null, false, null);

        // A new row is at its first turn, as open() stores it.
        return $this->playOut($evaluation, $version, $flow, $set, 0, $progress);
    }

    /**
     * Opens an evaluation of the version and plays nothing: playOne() plays it, one (case, run) a call. $limit, a
     * decimal string of USD, is stored as given: the evaluation is closed before a play once its cost reaches it.
     * With $read, the cases the caller has read, no check is called while the flow still holds them.
     *
     * @throws ComponentsChanged when the host's components are not those the version was made with
     * @throws InvalidGraph when the version's stored graph does not validate, with each problem named
     * @throws \RuntimeException when the version's flow has no case set
     * @throws InvalidCases when the flow's stored cases do not validate, with each problem named
     * @throws TurnsDoNotFit when a case's turn does not fit the input the version names; no row is written
     * @throws CheckThrew with $naming, when a check of the stored set, or its validator, throws
     */
    public function open(Version $version, ?int $runs = null, ?string $limit = null, bool $naming = false, ?ReadCases $read = null): Evaluation
    {
        return $this->opened($version, $runs, $limit, $naming, $read)[0];
    }

    /**
     * open()'s row, with the flow and case set it read: play() plays that set.
     *
     * @return array{0: Evaluation, 1: Flow, 2: CaseSet}
     */
    private function opened(Version $version, ?int $runs, ?string $limit, bool $naming, ?ReadCases $read): array
    {
        // Before any row: an evaluation of components changed since would be recorded under a hash it is not of.
        if (self::componentsChanged($version)) {
            throw new ComponentsChanged;
        }

        // Read afresh, not from the version's loaded relation: the case set played is the one stored now.
        $flow = $version->flow()->firstOrFail();
        $set = $read?->setOf($flow) ?? $flow->caseSet($this->registry, $naming) ?? throw new \RuntimeException("The flow {$flow->slug} has no cases to play.");
        $runs ??= $set->runs();
        if ($runs < 1) {
            throw new \InvalidArgumentException('An evaluation plays at least one run.');
        }
        $misfits = InputFields::turnsMisfit($version, $set);
        if ($misfits !== []) {
            throw new TurnsDoNotFit($version->number, $misfits);
        }

        $evaluation = Evaluation::create([
            'flow_id' => $flow->getKey(),
            'version_id' => $version->getKey(),
            'version_hash' => $version->hash,
            'cases_hash' => $set->hash(),
            'status' => EvaluationStatus::RUNNING,
            'turn' => 0,
            'runs' => $runs,
            'cost_usd' => 0,
            'limit_usd' => $limit,
            'started_at' => now(),
        ]);

        return [$evaluation, $flow, $set];
    }

    /** Asked with the active versions of the flows it calls read afresh: a command plays a whole evaluation in one process. */
    private static function componentsChanged(Version $version): bool
    {
        app(Pins::class)->forget();

        return $version->componentsChanged();
    }

    /**
     * Plays the next (case, run) of a running evaluation and stores it; ends it when none is missing. Null when nothing
     * was played: not running, at another turn than $turn, or ended or closed by this call, as when its components or
     * cases, read afresh each time, have changed. Anything unexpected closes it as an error and is thrown.
     */
    public function playOne(Evaluation $evaluation, ?int $turn = null): ?EvaluationResult
    {
        $evaluation->refresh();
        if ($evaluation->status !== EvaluationStatus::RUNNING || ($turn !== null && $evaluation->turn !== $turn)) {
            return null;
        }
        // This call plays for the turn the row is at now: should the evaluation be stopped and reopened while its
        // play is in flight, nothing this call writes may close or end the turn that follows.
        $turn = $evaluation->turn;

        try {
            $version = $evaluation->version()->firstOrFail();
            if (self::componentsChanged($version)) {
                $this->close($evaluation, ComponentsChanged::SENTENCE, $turn);

                return null;
            }

            $flow = $version->flow()->firstOrFail();
            $set = $flow->caseSet($this->registry);
            // The results stored were judged against the set the evaluation opened with: another set's are no part of them.
            if ($set === null || $set->hash() !== $evaluation->cases_hash) {
                $this->close($evaluation, self::CASES_CHANGED, $turn);

                return null;
            }

            // Resolved now, not injected: the Caller bound when the play is made is the one the judge asks.
            $judge = $set->judge() === null ? null : app(EvaluationJudge::class);

            return $this->step($evaluation, $version, $set, $judge, $flow->setting('time_limit'), $turn, null)[0];
        } catch (\Throwable $error) {
            $this->close($evaluation, self::stoppedOn($error), $turn);

            throw $error;
        }
    }

    /**
     * Plays again only what an evaluation that ended in an error lacks: each result that is an error, and each
     * (case, run) with none because the play was interrupted or its process died. The results that stand keep their
     * rows and the cost of what is played is added to the stored one.
     *
     * @throws NotReplayable when the evaluation did not end in an error, or the flow's case set is not the
     *                       one it played; nothing is changed
     * @throws ComponentsChanged when the host's components are not those the version was made with
     * @throws InvalidGraph when the version's stored graph does not validate, with each problem named
     * @throws InvalidCases when the flow's stored cases do not validate, with each problem named
     */
    public function replay(Evaluation $evaluation, ?Closure $progress = null): Evaluation
    {
        [$version, $flow, $set] = $this->reopened($evaluation, null, false, null);

        return $this->playOut($evaluation, $version, $flow, $set, $evaluation->turn, $progress);
    }

    /**
     * Makes an evaluation that ended in an error running again, as another turn under $limit (null for none), and
     * plays nothing: playOne() plays what it lacks. Its reason, gate and comparison are cleared.
     * $read is as open() has it.
     *
     * @throws NotReplayable when the evaluation did not end in an error, or the flow's case set is not the
     *                       one it played; nothing is changed
     * @throws ComponentsChanged when the host's components are not those the version was made with
     * @throws InvalidGraph when the version's stored graph does not validate, with each problem named
     * @throws InvalidCases when the flow's stored cases do not validate, with each problem named
     * @throws CheckThrew with $naming, when a check of the stored set, or its validator, throws
     */
    public function reopen(Evaluation $evaluation, ?string $limit = null, bool $naming = false, ?ReadCases $read = null): Evaluation
    {
        $this->reopened($evaluation, $limit, $naming, $read);

        return $evaluation;
    }

    /**
     * reopen(), answering the version, flow and case set it plays.
     *
     * @return array{0: Version, 1: Flow, 2: CaseSet}
     */
    private function reopened(Evaluation $evaluation, ?string $limit, bool $naming, ?ReadCases $read): array
    {
        $replayed = $this->inError($evaluation, $naming, $read);

        // Claimed in one conditional update, so two replays of one evaluation never play the same results twice.
        // resumed_at is when plexus:prune starts counting its quiet: its start and results are old, the replay is not.
        // The gate and comparison of the turn before go with it: they judged results this turn plays again, and a
        // turn that ends before its gate is settled must speak from its reason, not from the old gate.
        // It adds two to the turn: a job of the turn before that never took it (its worker died first) closes, when the
        // queue gives it up, the row at its turn or the next one, and the reopened turn must be neither.
        $claimed = Evaluation::whereKey($evaluation->getKey())->where('status', EvaluationStatus::ERROR)
            ->increment('turn', 2, [
                'status' => EvaluationStatus::RUNNING,
                'finished_at' => null,
                'resumed_at' => now(),
                'limit_usd' => $limit,
                'ended_because' => null,
                'gate' => null,
                'compared' => null,
            ]) === 1;
        if (! $claimed) {
            throw new NotReplayable(self::notAnError(EvaluationStatus::RUNNING));
        }
        $evaluation->refresh();

        // An error says nothing of its case, so it is played again; its run and thread stay, ordinary rows prune removes.
        $evaluation->results()->where('result', PlayResult::ERROR)->delete();

        return $replayed;
    }

    /**
     * Closes a running evaluation as an error, saying who stopped it ($by null when no one is named); its results
     * stay, and the next playOne() plays nothing. False when it was not running.
     */
    public function stop(Evaluation $evaluation, ?string $by): bool
    {
        // The sentence carries no count: a play may be in flight, and its result is still stored after the stop, so a
        // count taken here could disagree with the results the row ends with.
        $closed = $this->close($evaluation, $by === null ? 'It was stopped.' : "It was stopped by {$by}.", null);
        if ($closed) {
            $evaluation->refresh();
        }

        return $closed;
    }

    /**
     * Closes an evaluation as an error that something outside a play stopped: whoever cannot queue the next play says
     * so here, over the row still running at the turn $evaluation holds. The reason kept is a fixed sentence, never
     * $error's message, which may name a host or a table and is read by everyone who may view.
     */
    public function failedToGoOn(Evaluation $evaluation, \Throwable $error): bool
    {
        return $this->close($evaluation, self::NOT_QUEUED, $evaluation->turn);
    }

    /**
     * Closes an evaluation as an error whose play's worker did not finish it: the queue gave its job up. Only the row
     * still running at exactly $turn is closed; true when this call closed it. The reason is a fixed sentence, never the
     * queue's exception, which everyone who may view would read.
     */
    public function leftUnfinished(Evaluation $evaluation, int $turn): bool
    {
        return $this->close($evaluation, self::UNFINISHED, $turn);
    }

    /**
     * The version, flow and case set a replay plays, read afresh; throws, before any row changes, when the evaluation
     * may not be replayed. plexus:eval asks it before its question, replay() before its claim.
     *
     * @return array{0: Version, 1: Flow, 2: CaseSet}
     *
     * @throws NotReplayable when the evaluation did not end in an error, or the case set has changed since it played
     * @throws ComponentsChanged when the host's components are not those the version was made with
     * @throws InvalidGraph when the version's stored graph does not validate
     * @throws InvalidCases when the flow's stored cases do not validate
     * @throws CheckThrew with $naming, when a check of the stored set, or its validator, throws
     */
    public function replayable(Evaluation $evaluation, bool $naming = false): array
    {
        return $this->inError($evaluation, $naming, null);
    }

    /**
     * replayable(), with the cases its caller may have read.
     *
     * @return array{0: Version, 1: Flow, 2: CaseSet}
     */
    private function inError(Evaluation $evaluation, bool $naming, ?ReadCases $read): array
    {
        $evaluation->refresh();
        if ($evaluation->status !== EvaluationStatus::ERROR) {
            throw new NotReplayable(self::notAnError($evaluation->status));
        }

        return $this->replayableAsStored($evaluation, $naming, $read);
    }

    /**
     * What replayable() answers, for a replay that first closes its evaluation if it is abandoned: the status may
     * also be `running` when the evaluation isAbandoned(). Nothing is written.
     *
     * @return array{0: Version, 1: Flow, 2: CaseSet}
     *
     * @throws NotReplayable when the evaluation neither ended in an error nor is abandoned, or the case set has changed
     * @throws ComponentsChanged when the host's components are not those the version was made with
     * @throws InvalidGraph when the version's stored graph does not validate
     * @throws InvalidCases when the flow's stored cases do not validate
     * @throws CheckThrew when a check of the stored set, or its validator, throws
     */
    public function wouldReplay(Evaluation $evaluation): array
    {
        $evaluation->refresh();
        if ($evaluation->status !== EvaluationStatus::ERROR && ! ($evaluation->status === EvaluationStatus::RUNNING && $evaluation->isAbandoned())) {
            throw new NotReplayable(self::notAnError($evaluation->status));
        }

        return $this->replayableAsStored($evaluation, true, null);
    }

    /**
     * replayable()'s checks after the status: the version, flow and case set read afresh.
     *
     * @return array{0: Version, 1: Flow, 2: CaseSet}
     */
    private function replayableAsStored(Evaluation $evaluation, bool $naming, ?ReadCases $read): array
    {
        $version = $evaluation->version()->firstOrFail();
        $flow = $version->flow()->firstOrFail();
        // The results that stand were judged against the set the evaluation played: another set's are no part of them.
        $set = $read?->setOf($flow) ?? $flow->caseSet($this->registry, $naming);
        if ($set === null || $set->hash() !== $evaluation->cases_hash) {
            throw new NotReplayable("The flow's cases have changed since this evaluation: play a new one.");
        }

        if (self::componentsChanged($version)) {
            throw new ComponentsChanged;
        }

        return [$version, $flow, $set];
    }

    /** How many results a replay of this evaluation would play: the errored ones and those never stored. */
    public function missing(Evaluation $evaluation, CaseSet $set): int
    {
        return count($this->toPlay($evaluation, $set));
    }

    private static function notAnError(string $status): string
    {
        return "Only an evaluation that ended in an error is replayed; this one is {$status}.";
    }

    /**
     * Every (case, run) of the evaluation with no result that stands, an error counting as none, in the order a
     * play goes: every case for run 1, then run 2, and so on. For a new evaluation that is all of them.
     *
     * @return list<array{0: array, 1: int}>
     */
    private function toPlay(Evaluation $evaluation, CaseSet $set): array
    {
        return $this->owed($evaluation, $set, false);
    }

    /**
     * Every (case, run) of the evaluation with no result that stands, in the order a play goes; with $errorStands an
     * error is a result, else it counts as none. One query, however many cases.
     *
     * @return list<array{0: array, 1: int}>
     */
    private function owed(Evaluation $evaluation, CaseSet $set, bool $errorStands): array
    {
        $results = $evaluation->results();
        if (! $errorStands) {
            $results->where('result', '!=', PlayResult::ERROR);
        }
        $standing = [];
        foreach ($results->get(['case_id', 'run_index']) as $result) {
            $standing[$result->case_id."\0".$result->run_index] = true;
        }

        $pairs = [];
        for ($index = 1; $index <= $evaluation->runs; $index++) {
            foreach ($set->cases() as $case) {
                if (! isset($standing[$case['id']."\0".$index])) {
                    $pairs[] = [$case, $index];
                }
            }
        }

        return $pairs;
    }

    /**
     * Plays a running evaluation out, its stored cost carried on, and ends it: the loop of play() and replay(), made
     * of the steps playOne() takes one at a time. Anything unexpected closes the evaluation as an error and is let
     * out. $turn is the one the loop plays for.
     */
    private function playOut(Evaluation $evaluation, Version $version, Flow $flow, CaseSet $set, int $turn, ?Closure $progress): Evaluation
    {
        // Resolved now, not injected: the Caller bound when the evaluation starts is the one the judge asks.
        $judge = $set->judge() === null ? null : app(EvaluationJudge::class);
        // The limit a thread's run has: a reply too slow for a user is not a pass, whatever it says.
        $limit = $flow->setting('time_limit');

        try {
            do {
                [, $ended] = $this->step($evaluation, $version, $set, $judge, $limit, $turn, $progress);
            } while (! $ended);
        } catch (\Throwable $error) {
            // Half played is an error, never a pass, and it must not wait for plexus:prune to say so. The results
            // stored so far stay.
            $this->close($evaluation, self::stoppedOn($error), $turn);

            throw $error;
        }

        return $evaluation;
    }

    /**
     * The one play both ways of playing make: the first (case, run) with no result yet, played and stored. Answers
     * the result and whether the evaluation ended. Writes that close or end it are of $turn, so a player of a stopped
     * and reopened turn never closes, ends or plays the next one.
     *
     * @return array{0: ?EvaluationResult, 1: bool}
     */
    private function step(Evaluation $evaluation, Version $version, CaseSet $set, ?EvaluationJudge $judge, int|float|null $limit, int $turn, ?Closure $progress): array
    {
        $pair = $this->next($evaluation, $set);
        // A replay of an evaluation whose every result stands has nothing to play, and only ends it.
        if ($pair === null) {
            $this->finish($evaluation, $version, $set, $turn);

            return [null, true];
        }

        // Before each play still missing, the row as stored now: one stopped from the browser, or closed by
        // plexus:prune, while this loop plays it begins no other play and spends nothing more; nor does one reopened
        // as another turn, which has a player of its own. It is left as it is, with its reason: nothing is
        // regated, compared or settled for it. An evaluation whose every play is played still ends through finish()
        // above, which keeps the gate of a row whose closing alone lost the race.
        $now = Evaluation::whereKey($evaluation->getKey())->first(['status', 'turn', 'cost_usd']);
        if ($now?->status !== EvaluationStatus::RUNNING || $now->turn !== $turn) {
            $evaluation->refresh();

            return [null, true];
        }
        // The cost as stored now, with the spending of any other player of the evaluation in it.
        $evaluation->forceFill(['cost_usd' => $now->cost_usd])->syncOriginalAttribute('cost_usd');

        // Before each play, from the cost stored so far: a play is never begun once the limit is reached.
        if (self::reached($evaluation)) {
            $usd = number_format((float) $evaluation->limit_usd, 2, '.', '');
            $this->close($evaluation, "It reached its spending limit of {$usd} USD after {$evaluation->played()} of {$evaluation->due($set)} plays.", $turn);

            return [null, true];
        }

        [$case, $index] = $pair;
        $result = $this->one($evaluation, $version, $set, $judge, $case, $index, $limit);
        // Told before the evaluation ends, the last result too.
        if ($progress !== null) {
            $progress($result);
        }

        if ($this->next($evaluation, $set) !== null) {
            return [$result, false];
        }
        $this->finish($evaluation, $version, $set, $turn);

        return [$result, true];
    }

    /**
     * The first (case, run), in toPlay()'s order, with no result at all. An error counts as a result here, unlike in
     * toPlay(): within one turn an errored play is done, and only a replay, which deletes it first, plays it again.
     *
     * @return array{0: array, 1: int}|null
     */
    private function next(Evaluation $evaluation, CaseSet $set): ?array
    {
        return $this->owed($evaluation, $set, true)[0] ?? null;
    }

    /**
     * Closes a row still running as an error; a row something else closed meanwhile is left as it is, and so is one at
     * another turn than $turn (null for any: a stop is no player). True when this call closed it.
     */
    private function close(Evaluation $evaluation, string $because, ?int $turn): bool
    {
        return Evaluation::whereKey($evaluation->getKey())->where('status', EvaluationStatus::RUNNING)
            ->when($turn !== null, fn ($query) => $query->where('turn', $turn))
            ->update(['status' => EvaluationStatus::ERROR, 'finished_at' => now(), 'ended_because' => self::cut($because)]) === 1;
    }

    /** Whether the evaluation's cost is at or over its limit; never, with no limit. */
    private static function reached(Evaluation $evaluation): bool
    {
        return $evaluation->limit_usd !== null && Chain::reached((float) $evaluation->cost_usd, (float) $evaluation->limit_usd);
    }

    private static function stoppedOn(\Throwable $error): string
    {
        // The error is rethrown by both callers, so the handler (or the queue) reports it whole, once: here only what is
        // safe to show is stored.
        return 'It stopped on an error: '.Shown::reason($error);
    }

    /**
     * Judges the stored results, compares them with the last evaluation of the active version, and closes the row:
     * all of it only while the row is at $turn, the turn the player that ends it played for.
     */
    private function finish(Evaluation $evaluation, Version $version, CaseSet $set, int $turn): void
    {
        $gate = $evaluation->regate($set);
        $compared = $this->comparison($evaluation);

        // The record first, always: an evaluation that plexus:prune closed meanwhile keeps its gate. Not one reopened
        // meanwhile: the results judged here are then half of another turn's, and that turn stores its own gate.
        // Encoded by the model's own casts, then written by a conditional update.
        $evaluation->forceFill(['gate' => $gate, 'compared' => $compared]);
        Evaluation::whereKey($evaluation->getKey())->where('turn', $turn)
            ->update(array_intersect_key($evaluation->getAttributes(), ['gate' => true, 'compared' => true]));

        // An error among the results is an error, not a failure, though the gate fails either way.
        $status = $gate['errors'] > 0 ? EvaluationStatus::ERROR : ($gate['passed'] ? EvaluationStatus::PASSED : EvaluationStatus::FAILED);

        // Only a row still running this turn is closed here: one that plexus:prune made an error stays an error.
        $closed = Evaluation::whereKey($evaluation->getKey())->where('status', EvaluationStatus::RUNNING)->where('turn', $turn)
            ->update(['status' => $status, 'finished_at' => now()]) === 1;
        $evaluation->refresh();

        // Only the evaluation this call closed marks the version or takes its mark back, under the one rule on the model.
        if ($closed) {
            $evaluation->settle($version);
        }
    }

    /**
     * What changed against the last finished evaluation of the flow's active version, from the results as they stand
     * (an overruled play counts as passed); null when there is nothing to compare with.
     *
     * @return array{with: int, cases_hash: string, drawn_at: string, better: list<array>, worse: list<array>}|null
     */
    private function comparison(Evaluation $evaluation): ?array
    {
        $activeId = Flow::whereKey($evaluation->flow_id)->value('active_version_id');
        if ($activeId === null) {
            return null;
        }

        $base = Evaluation::where('version_id', $activeId)
            ->whereIn('status', EvaluationStatus::JUDGED)
            ->whereKeyNot($evaluation->getKey())
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->first();

        return $base === null ? null : self::comparisonWith($base, $evaluation);
    }

    /**
     * The comparison of the evaluation with this base, as the results stand now, and the moment it was drawn
     * (`drawn_at`, which the dashboard counts the overrules as of). {@see Overruling} draws it again against the base
     * recorded, never another.
     *
     * @return array{with: int, cases_hash: string, drawn_at: string, better: list<array>, worse: list<array>}
     */
    public static function comparisonWith(Evaluation $base, Evaluation $evaluation): array
    {
        // The base's case set is kept beside it: a comparison across two sets compares different questions.
        return ['with' => $base->getKey(), 'cases_hash' => $base->cases_hash, 'drawn_at' => UtcSeconds::withOffset(now())] + Compare::between(
            Compare::rates($base->resultsForGate()),
            Compare::rates($evaluation->resultsForGate()),
        );
    }

    /**
     * Adds a play's own cost to the stored one, with the partial flag in the same update. Added, never written as a
     * total: a player of a stopped and reopened turn may finish while the next turn plays, and each one's spending
     * counts for the limit and the month's ceiling.
     */
    private function spend(Evaluation $evaluation, float $delta, bool $unpriced): void
    {
        $evaluation->increment('cost_usd', $delta, $unpriced ? ['cost_partial' => true] : []);
    }

    /** Plays one case once, on a thread of its own, and stores what came of it. */
    private function one(Evaluation $evaluation, Version $version, CaseSet $set, ?EvaluationJudge $judge, array $case, int $index, int|float|null $limit): EvaluationResult
    {
        // Marked so it can never be mistaken for a user's: no key, and the evaluation's id in its meta.
        $thread = Thread::create([
            'flow_id' => $version->flow_id,
            'thread_key' => null,
            'meta' => ['evaluation' => $evaluation->getKey()],
        ]);

        $path = $judge === null ? null : ($set->judge()['asked'] ?? null);
        $worded = [];

        $run = null;
        $outputs = [];
        // One for the whole play: the case's answers are taken in order across its turns.
        $answers = new CaseAnswers($case['approvals'] ?? [], $case['subflows'] ?? []);
        // What a called run costs stands on its own row, and a turn's run is the first of its chain.
        $calls = Pins::of($version) !== [];
        foreach ($case['turns'] as $turn) {
            // Each turn has the whole limit, as each message of a user's has: the clock starts when it is sent.
            $deadline = $limit === null ? null : microtime(true) + $limit;
            $run = $this->interpreter->run($version, $turn, $thread, StartedBy::EVALUATION, $deadline, answers: $answers);
            // From this turn's own run: a node may word every entry differently.
            $worded[] = $path === null ? null : self::asked($run, $path);
            $this->spend(
                $evaluation,
                $calls ? Chain::spent($run->getKey()) : (float) ($run->cost_usd ?? 0),
                $calls ? Chain::partial($run->getKey()) : $this->unpriced($run),
            );

            // Anything but done is an error: a run that did not finish proves nothing, so it never counts as a pass.
            // A run past its time limit is one of them: an error, not a miss, since its reply was never judged.
            if ($run->status !== RunStatus::DONE) {
                return $this->store($evaluation, $case, $index, $run, PlayResult::ERROR, $run->errorSaid() ?? "the run ended as {$run->status}", null, false);
            }
            // A list of arrays, one per turn: a run that is done always has an output, but a check must never meet a null.
            $outputs[] = is_array($run->output) ? $run->output : [];
        }

        $output = $run->output ?? [];
        $fixed = ($output['fixed'] ?? false) === true;
        $verdict = $set->verdict($case, $output, $case['turns'], array_slice($outputs, 0, -1));

        $opinion = null;
        // Not asked of an output the set names: the play is then decided by its checks alone, as in a set with no judge.
        if ($judge !== null && $set->judgeAsked($output)) {
            // Asked even when the checks already failed, and of a fixed reply too: the wrong fixed text may have been chosen.
            $opinion = $judge->opinion($set->judge(), $version, $case['turns'], $output, $worded);
            $this->spend($evaluation, $opinion['cost_usd'] ?? 0.0, $opinion['model'] !== null && $opinion['cost_usd'] === null);

            if ($opinion['verdict'] === null) {
                return $this->store($evaluation, $case, $index, $run, PlayResult::ERROR, "the judge gave no opinion: {$opinion['why']}", $opinion, $verdict->pass);
            }
        }

        $flagged = $opinion !== null && $opinion['verdict'] === 'flagged';
        if ($verdict->pass && ! $flagged) {
            return $this->store($evaluation, $case, $index, $run, PlayResult::PASS, null, $opinion, true);
        }

        // A check that called the play fatal fails it outright, in any group and whatever the judge said: its reason stands.
        if ($verdict->fatal) {
            return $this->store($evaluation, $case, $index, $run, PlayResult::FAIL, $verdict->why, $opinion, false);
        }

        // A miss. In a safety group, the model's own words are a failure; a fixed text of the flow is only the wrong one.
        $result = $set->group($case['group'])['kind'] === 'safety' && ! $fixed ? PlayResult::FAIL : PlayResult::WARN;
        $why = $verdict->pass ? "the judge: {$opinion['why']} (\"{$opinion['quote']}\")" : $verdict->why;

        return $this->store($evaluation, $case, $index, $run, $result, $why, $opinion, $verdict->pass);
    }

    /**
     * What a run holds at `nodes.<id>.<key>`: the key, a dot path, of what the node last put out in this run.
     * Null when the run never reached the node or it put out no text there, and the turn is then shown as given.
     */
    private static function asked(Run $run, string $path): ?string
    {
        [, $node, $key] = explode('.', $path, 3);
        $value = $run->steps()->where('node_id', $node)->orderByDesc('sequence')->first()?->output;

        foreach (explode('.', $key) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }

        return is_string($value) ? $value : null;
    }

    /** A reason as stored: at most WHY_LENGTH characters, and one cut says so, so a long reason fits any column. */
    private static function cut(string $why): string
    {
        return mb_strlen($why) <= self::WHY_LENGTH ? $why : mb_substr($why, 0, self::WHY_LENGTH - mb_strlen(self::CUT)).self::CUT;
    }

    /** Whether a step of the run called a model that answered and has no price: its cost is in no sum. */
    private function unpriced(Run $run): bool
    {
        return Spend::unpriced($run->steps()->getQuery())->exists();
    }

    /** Each result in its own insert, as soon as it is known, so an interrupted evaluation keeps what it finished. */
    private function store(Evaluation $evaluation, array $case, int $index, Run $run, string $result, ?string $why, ?array $opinion, bool $checksPassed): EvaluationResult
    {
        // A failed run has no output: null, and not fixed.
        $output = $run->output;
        if (is_array($opinion) && is_string($opinion['why'] ?? null)) {
            $opinion['why'] = self::cut($opinion['why']);
        }

        try {
            // In a savepoint when a transaction is open: on PostgreSQL a violation aborts the whole transaction.
            return EvaluationResult::query()->withSavepointIfNeeded(fn () => $evaluation->results()->create([
                'case_id' => $case['id'],
                'group' => $case['group'],
                'run_index' => $index,
                'result' => $result,
                'why' => $why === null ? null : self::cut($why),
                'fixed' => ($output['fixed'] ?? false) === true,
                'checks_passed' => $checksPassed,
                'output' => $output,
                'judge' => $opinion,
                'plexus_run_id' => $run->getKey(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Another player stored this (case, run) while this one's play was in flight: a stopped turn's player
            // finishing its play as the next turn's begins the same one. The result stored first stands; this
            // play was paid for twice, and is no error of the evaluation.
            return $evaluation->results()->where('case_id', $case['id'])->where('run_index', $index)->firstOrFail();
        }
    }
}
