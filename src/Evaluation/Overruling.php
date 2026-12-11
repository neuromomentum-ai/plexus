<?php

namespace NeuroMomentum\Plexus\Evaluation;

use Illuminate\Database\ConnectionInterface;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\OverruleRefused;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Versions\VersionState;

/**
 * Setting a judge's flag aside on one play of an evaluation: the rules of it in one place, for plexus:overrule and
 * the dashboard. An overrule may turn a failed evaluation into a passed one and mark its version, so it loosens the
 * release gate: whoever asks gets the same refusals, and the same write.
 */
final class Overruling
{
    public const NO_GATE = 'The evaluation was closed before its gate was drawn; replay what is missing first.';

    public const REPLACED = 'This evaluation played a case set that has since been replaced.';

    public const NO_NAME = 'Your name could not be read, so the overrule cannot be recorded.';

    public const NO_NAME_TO_WITHDRAW = 'Your name could not be read, so the withdrawal cannot be recorded.';

    public const UNMIGRATED = 'The history of overrules is not there yet: run the migrations.';

    public const NO_NOTE = "Say why the judge's flag is set aside.";

    public const NOTE_TOO_LONG = 'The note is too long: '.Lengths::NOTE.' characters at most.';

    private const STAYS_AN_ERROR = 'The evaluation ended in an error and stays one.';

    public function __construct(private readonly Registry $registry) {}

    /**
     * Why this note may not be kept with an overrule, or null when it may: it is required, and at most 2000 characters
     * once trimmed of the blanks around it, as it is kept. The one rule for the console and the dashboard.
     */
    public function whyNotNoted(string $note): ?string
    {
        $note = trim($note);

        return match (true) {
            $note === '' => self::NO_NOTE,
            mb_strlen($note) > Lengths::NOTE => self::NOTE_TOO_LONG,
            default => null,
        };
    }

    /** Why this result may not be overruled, or null when it may. */
    public function whyNot(Evaluation $evaluation, EvaluationResult $result): ?string
    {
        return $this->asked($evaluation, $result)[0];
    }

    /**
     * Why this result may not be overruled, or the case set to draw its gate with: one read of the cases serves the
     * rule and the gate, so a set replaced between two reads can never be the one the gate is drawn with.
     *
     * @return array{0: ?string, 1: ?CaseSet}
     */
    private function asked(Evaluation $evaluation, EvaluationResult $result): array
    {
        $refusal = match (true) {
            $evaluation->status === EvaluationStatus::RUNNING => 'The evaluation is still running; wait until it has finished.',
            $result->overruled_at !== null => 'That result is already overruled.',
            $result->result === PlayResult::ERROR => 'That result is an error, and an error is never overruled.',
            $result->result === PlayResult::PASS => 'That result passed; there is nothing to overrule.',
            ! $result->checks_passed => 'That result failed the case\'s own checks, and only a miss by the judge\'s flag alone may be overruled.',
            // What was imported is what the file said of the version; an overrule made here could never be withdrawn.
            $evaluation->imported => 'This evaluation was played elsewhere: it is not overruled here.',
            // A limit, a stop or an abandonment closed it with plays missing: a gate drawn now would be of half an evaluation.
            $evaluation->status === EvaluationStatus::ERROR && $evaluation->gate === null => self::NO_GATE,
            default => null,
        };

        return $refusal === null ? $this->caseSet($evaluation) : [$refusal, null];
    }

    /**
     * Overrules the result: it counts as a pass from now, the gate is drawn again and stored with it, and a failed
     * evaluation that now passes is passed and settles its version. The rules are asked inside the transaction, with
     * the result's row locked, whoever asked before, so of two overrules of one result at once one is made and the other refused.
     * The name is shaped as {@see Actor} shapes one (trimmed and cut to the column) and the note is kept trimmed;
     * a name of blanks alone is refused before anything is read; a note {@see whyNotNoted()} refuses is refused after
     * the play's own rules, so a play that may not be overruled says its own sentence first, and before anything is written.
     *
     * @return array{before: array, after: array, status: string, changed: bool, settled: ?string, said: string}
     *
     * @throws OverruleRefused with the name's sentence, else whyNot()'s when the result may not be overruled, else the
     *                         note's; nothing is changed
     */
    public function overrule(Evaluation $evaluation, EvaluationResult $result, string $by, string $note): array
    {
        $by = Actor::named($by) ?? throw new OverruleRefused(self::NO_NAME);
        $note = trim($note);

        [$before, $after, $changed] = $this->connection()->transaction(function () use ($evaluation, $result, $by, $note) {
            $result = $this->lock($evaluation, $result);
            $set = $this->allowed($this->asked($evaluation, $result));
            // After the play's own rules, so a play that may not be overruled says its own sentence; before any write.
            $unfit = $this->whyNotNoted($note);
            if ($unfit !== null) {
                throw new OverruleRefused($unfit);
            }
            $before = $evaluation->regate($set);

            $result->update(['overruled_at' => now(), 'overruled_by' => $by, 'overrule_note' => $note]);
            $after = $evaluation->regate($set);

            // Only a failed evaluation becomes passed here: an error stays an error, whatever is overruled.
            $passes = self::becomes($evaluation->status, false, $after['passed']) !== $evaluation->status;
            $evaluation->update(['gate' => $after, 'compared' => $this->redrawn($evaluation)] + ($passes ? ['status' => EvaluationStatus::PASSED] : []));

            return [$before, $after, $passes];
        });

        return $this->ended($evaluation, $result, $before, $after, $changed, false);
    }

    /** Why the overrule of this result may not be withdrawn, or null when it may. */
    public function whyNotWithdrawn(Evaluation $evaluation, EvaluationResult $result): ?string
    {
        return $this->askedToWithdraw($evaluation, $result)[0];
    }

    /**
     * Why the overrule of this result may not be withdrawn, or the case set to draw its gate with, as asked() is.
     *
     * @return array{0: ?string, 1: ?CaseSet}
     */
    private function askedToWithdraw(Evaluation $evaluation, EvaluationResult $result): array
    {
        $refusal = match (true) {
            $result->overruled_at === null => 'That result is not overruled; there is nothing to withdraw.',
            $evaluation->status === EvaluationStatus::RUNNING => 'The evaluation is still running; wait until it has finished.',
            // Its overrules are part of what was imported, and so of what the file said of the version.
            $evaluation->imported => 'This evaluation was played elsewhere: its overrules came with it and are not withdrawn here.',
            // Asked last, so a withdrawal another rule refuses asks nothing of the schema.
            ! $this->historyKept() => self::UNMIGRATED,
            default => null,
        };

        return $refusal === null ? $this->caseSet($evaluation) : [$refusal, null];
    }

    /**
     * The evaluation's stored comparison drawn again from its results as they stand, against the base it recorded and
     * not the flow's active version as it is now. None stays none, and one whose base is gone (pruned) stays as it was.
     * Read from the locked row.
     */
    private function redrawn(Evaluation $evaluation): ?array
    {
        $stored = $evaluation->compared;
        $with = is_array($stored) ? ($stored['with'] ?? null) : null;
        $base = is_int($with) ? Evaluation::find($with) : null;

        return $base === null ? $stored : Evaluator::comparisonWith($base, $evaluation);
    }

    /** Whether the column that keeps a withdrawn overrule is there: a host that has not run its migration has none. */
    private function historyKept(): bool
    {
        return $this->connection()->getSchemaBuilder()->hasColumn((new EvaluationResult)->getTable(), 'overrule_history');
    }

    /**
     * Withdraws the result's overrule: the overrule goes into the play's history with who withdrew it and when, and the
     * three columns that say it stands are emptied, in one write; the gate is drawn again, a passed evaluation that no
     * longer passes is failed, and its version is settled by the one rule (a passed draft is a draft again; the active
     * version stays active and needs a new pass once retired). Asked under the lock as overrule() is, whoever asked before.
     * Who withdraws is shaped as overrule() shapes who overrules, and refused in the same way.
     *
     * @return array{before: array, after: array, status: string, changed: bool, settled: ?string, said: string}
     *
     * @throws OverruleRefused with whyNotWithdrawn()'s sentence when it may not be withdrawn, or the name's; nothing
     *                         is changed
     */
    public function withdraw(Evaluation $evaluation, EvaluationResult $result, string $by): array
    {
        $by = Actor::named($by) ?? throw new OverruleRefused(self::NO_NAME_TO_WITHDRAW);

        [$before, $after, $changed] = $this->connection()->transaction(function () use ($evaluation, $result, $by) {
            $result = $this->lock($evaluation, $result);
            $set = $this->allowed($this->askedToWithdraw($evaluation, $result));
            $before = $evaluation->regate($set);

            $history = $result->overrule_history ?? [];
            $history[] = [
                'by' => $result->overruled_by,
                'at' => $result->overruled_at->copy()->utc()->toIso8601String(),
                'note' => $result->overrule_note,
                'withdrawn_by' => $by,
                'withdrawn_at' => now()->utc()->toIso8601String(),
            ];
            $result->update(['overrule_history' => $history, 'overruled_at' => null, 'overruled_by' => null, 'overrule_note' => null]);
            $after = $evaluation->regate($set);

            // Only a passed evaluation becomes failed here: an error stays an error. One closed before its gate was
            // drawn (reopened and stopped after an overrule) keeps no gate: one drawn now would be of half an evaluation.
            $fails = self::becomes($evaluation->status, true, $after['passed']) !== $evaluation->status;
            $drawn = $evaluation->gate === null ? ['gate' => null] : ['gate' => $after, 'compared' => $this->redrawn($evaluation)];
            $evaluation->update($drawn + ($fails ? ['status' => EvaluationStatus::FAILED] : []));

            return [$before, $after, $fails];
        });

        return $this->ended($evaluation, $result, $before, $after, $changed, true);
    }

    /**
     * What overruling this result would do, or withdrawing its overrule when it is overruled, computed and not tried:
     * nothing is written. The gate before and after (the stored results with this one's flag turned over; both null
     * for an evaluation that keeps no gate), what the evaluation would become, and what its version's mark would; the
     * version's sentence is null when the evaluation's status would not change, since only a change of it settles the
     * version, and when the version is gone.
     *
     * @return array{before: ?array, after: ?array, evaluation: string, version: ?string}
     *
     * @throws OverruleRefused with the refusal when the result may be neither overruled nor withdrawn
     */
    public function foresee(Evaluation $evaluation, EvaluationResult $result): array
    {
        $withdrawing = $result->overruled_at !== null;
        $groups = $this->allowed($withdrawing ? $this->askedToWithdraw($evaluation, $result) : $this->asked($evaluation, $result))->groups();

        $rows = $evaluation->results()->orderBy('id')->get(['id', 'case_id', 'group', 'result', 'overruled_at']);
        $gate = fn (bool $turned) => Gate::of($rows->map(fn (EvaluationResult $row) => [
            'case_id' => $row->case_id,
            'group' => $row->group,
            'result' => $row->result,
            'overruled' => $turned && $row->is($result) ? ! $withdrawing : $row->overruled_at !== null,
        ])->all(), $groups);
        $before = $gate(false);
        $after = $gate(true);

        // As overrule() and withdraw() decide it: only failed and passed turn into each other; an error stays one.
        $status = $evaluation->status;
        $would = self::becomes($status, $withdrawing, $after['passed']);

        // An evaluation closed before its gate was drawn (reopened and stopped after an overrule) keeps none, as
        // withdraw() leaves it, and none is said: one drawn now would be of half an evaluation.
        $drawn = $evaluation->gate !== null;

        return [
            'before' => $drawn ? $before : null,
            'after' => $drawn ? $after : null,
            'evaluation' => match (true) {
                $status === EvaluationStatus::ERROR => self::STAYS_AN_ERROR,
                $would !== $status => $withdrawing ? 'The evaluation would no longer pass.' : 'The evaluation would pass.',
                $status === EvaluationStatus::PASSED => 'The evaluation would still pass.',
                default => 'The evaluation would still not pass.',
            },
            'version' => $would === $status ? null : $this->foreseenForVersion($evaluation, $withdrawing),
        ];
    }

    /**
     * What settle() would make of the version once the evaluation's status changed: its mark follows the latest
     * evaluation that counts, passed or failed, and which one that is does not depend on the change.
     */
    private function foreseenForVersion(Evaluation $evaluation, bool $withdrawing): ?string
    {
        $version = $evaluation->version()->first();
        if ($version === null) {
            return null;
        }

        $latest = Evaluation::latestCounting($version);
        if ($latest === null) {
            return "This evaluation does not count for version {$version->number} now, so the version's mark would not change.";
        }
        if (! $latest->is($evaluation)) {
            return "Version {$version->number}'s mark follows evaluation {$latest->getKey()}, so it would not change.";
        }
        // As markPassed() gives a mark: only a draft becomes passed; any other version holds the pass and keeps its state.
        if (! $withdrawing) {
            return $version->state === VersionState::DRAFT
                ? "Version {$version->number} would be marked passed."
                : "Version {$version->number} would hold a pass, and stays {$version->state}.";
        }

        // As reconcile() takes a mark: the active version stays active, only a passed one is a draft again, and any
        // other (a retired one) keeps its state and loses its pass.
        return match (true) {
            (int) Flow::whereKey($version->flow_id)->value('active_version_id') === (int) $version->getKey() => "Version {$version->number} is the active one: it would stay active, and once retired it would need a new pass.",
            $version->state === VersionState::PASSED => "Version {$version->number} would lose its pass and be a draft again.",
            default => "Version {$version->number} would lose its pass.",
        };
    }

    /**
     * The status an evaluation becomes when a play is overruled, or its overrule withdrawn, with $passesAfter its gate
     * after: only failed and passed turn into each other; an error, or one still running, stays what it is.
     */
    private static function becomes(string $status, bool $withdrawing, bool $passesAfter): string
    {
        return match (true) {
            ! $withdrawing && $status === EvaluationStatus::FAILED && $passesAfter => EvaluationStatus::PASSED,
            $withdrawing && $status === EvaluationStatus::PASSED && ! $passesAfter => EvaluationStatus::FAILED,
            default => $status,
        };
    }

    /** The transaction's connection: the one Plexus's tables are on. */
    private function connection(): ConnectionInterface
    {
        return PlexusConfig::db();
    }

    /** The evaluation's row and the result's, locked until the transaction ends and read again: what is decided is what is stored. */
    private function lock(Evaluation $evaluation, EvaluationResult $result): EvaluationResult
    {
        // The evaluation's row first, always in this order: two writes on different plays of one evaluation then wait on
        // each other, so each draws its gate from the results the other stored, and a replay cannot reopen it meanwhile.
        $row = Evaluation::whereKey($evaluation->getKey())->lockForUpdate()->firstOrFail();
        $evaluation->setRawAttributes($row->getAttributes(), true);

        return EvaluationResult::whereKey($result->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * The case set the rule was asked with; throws the refusal when there is one.
     *
     * @param  array{0: ?string, 1: ?CaseSet}  $asked
     */
    private function allowed(array $asked): CaseSet
    {
        [$refusal, $set] = $asked;
        if ($refusal !== null) {
            throw new OverruleRefused($refusal);
        }

        return $set;
    }

    /**
     * What happened, once the transaction is over: the version is settled only when the evaluation's status changed
     * (as decided under the lock), since its mark follows a pass or a failure, and the caller's result is read again
     * to show what is stored. `said` is what the write came to in one sentence, the same for the console and the page.
     *
     * @return array{before: array, after: array, status: string, changed: bool, settled: ?string, said: string}
     */
    private function ended(Evaluation $evaluation, EvaluationResult $result, array $before, array $after, bool $changed, bool $withdrawn): array
    {
        $result->refresh();
        $version = $changed ? $evaluation->version : null;
        $settled = $version === null ? null : $evaluation->settle($version);

        return [
            'before' => $before,
            'after' => $after,
            'status' => $evaluation->status,
            'changed' => $changed,
            'settled' => $settled,
            'said' => $this->said($evaluation->status, $changed, $withdrawn, $settled, $version !== null),
        ];
    }

    /**
     * What a write came to, as a sentence: the change of the evaluation's status, with what settling the version said
     * after it; or, when the status stayed, the status it has. A pass that settling says nothing of is one whose mark
     * names this evaluation now: settle() says why the version is not marked by any pass that does not mark it. Of a
     * version that is gone (deleted in between) nothing is said.
     */
    private function said(string $status, bool $changed, bool $withdrawn, ?string $settled, bool $settles): string
    {
        if ($changed) {
            $change = $withdrawn ? 'The evaluation no longer passes.' : 'The evaluation now passes.';

            return match (true) {
                $settled !== null => "{$change} {$settled}",
                $withdrawn || ! $settles => $change,
                default => 'The evaluation now passes, and its version is marked passed.',
            };
        }

        return match ($status) {
            EvaluationStatus::PASSED => 'The evaluation still passes.',
            EvaluationStatus::ERROR => self::STAYS_AN_ERROR,
            default => 'The evaluation still does not pass.',
        };
    }

    /**
     * The case set the gate is drawn with, or why there is none to draw it with. It must be the set stored now and
     * the one played: of another set, the gate would be of nothing that happened (and its groups may be gone).
     *
     * @return array{0: ?string, 1: ?CaseSet}
     */
    private function caseSet(Evaluation $evaluation): array
    {
        $flow = $evaluation->flow()->first();
        if ($flow === null || $flow->cases_hash === null || $evaluation->cases_hash !== $flow->cases_hash) {
            return [self::REPLACED, null];
        }

        [$set, $problems] = $flow->caseSetOrProblems($this->registry);

        return $problems === null ? [null, $set] : [InvalidCases::unreadable($flow->slug), null];
    }
}
