<?php

namespace NeuroMomentum\Plexus\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Gate;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PositiveInt;

/** One play of a flow's cases against one version: what was played, by hash, and how it ended. */
class Evaluation extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /**
     * Where the gate holds a map: `groups` is keyed by a group's name, so with no group it is stored as {} and not [].
     * `compared` has no map: its `better` and `worse` are lists and stay [] when empty.
     */
    public const JSON_MAPS = ['gate' => ['groups']];

    protected $table = 'plexus_evaluations';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'runs' => 'integer',
            'imported' => 'boolean',
            'cost_partial' => 'boolean',
            'gate' => 'array',
            'compared' => 'array',
            'cost_usd' => 'decimal:6',
            'limit_usd' => 'decimal:6',
            // The right to play: it changes whenever that passes on (a job takes its turn by adding one; a reopening adds
            // two, so the reopened turn is never the turn after a job of before that never took its own: when the queue
            // gives that job up, it closes the row at its turn or the next one).
            'turn' => 'integer',
            'started_at' => 'datetime',
            'resumed_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** The minutes without a result after which an evaluation may be abandoned: abandoned_minutes, 15 when it is not a positive whole number. */
    public static function abandonedMinutes(): int
    {
        return PositiveInt::of(app(Options::class)->get('abandoned_minutes')) ?? 15;
    }

    /**
     * The seconds without a result after which this evaluation is abandoned: the longer of abandoned_minutes and the
     * worker's timeout for its flow, since one play may take that long before it stores a result.
     */
    public function abandonedAfterSeconds(): int
    {
        return self::lineFor($this->flow);
    }

    private static function lineFor(?Flow $flow): int
    {
        return max(self::abandonedMinutes() * 60, self::workerTimeout($flow));
    }

    /**
     * The seconds one play of the flow's cases may take, read from the cases as stored: nothing of the host is run, so
     * a check that throws cannot break a list or a sweep. 0 when the flow has no cases, or none that can be read so.
     */
    private static function workerTimeout(?Flow $flow): int
    {
        return $flow === null ? 0 : Worker::storedTimeout($flow);
    }

    /**
     * An evaluation is alive while results keep coming: abandoned when it is running and its newest result, and the
     * later of its start and its resumption by a replay, are older than its line ({@see abandonedAfterSeconds()}). A
     * replay keeps the old results and start, so without its resumption it would look dead until its first new result.
     */
    public function scopeAbandoned(Builder $query): void
    {
        $base = self::abandonedMinutes() * 60;

        // A flow whose play may take longer than the minutes has a later line of its own.
        $longer = [];
        $running = static::query()->where('status', 'running')->select('flow_id');
        foreach (Flow::query()->whereIn('id', $running)->get() as $flow) {
            $line = self::lineFor($flow);
            if ($line > $base) {
                $longer[$flow->getKey()] = $line;
            }
        }

        $quiet = fn (int $seconds) => function ($query) use ($seconds) {
            $line = now()->subSeconds($seconds);
            $query->where('started_at', '<', $line)
                ->where(fn ($query) => $query->whereNull('resumed_at')->orWhere('resumed_at', '<', $line))
                ->whereDoesntHave('results', fn ($results) => $results->where('created_at', '>=', $line));
        };

        $query->where('status', 'running')->where(function ($query) use ($longer, $quiet, $base) {
            $query->where(fn ($query) => $query->whereNotIn('flow_id', array_keys($longer))->where($quiet($base)));
            foreach ($longer as $flowId => $line) {
                $query->orWhere(fn ($query) => $query->where('flow_id', $flowId)->where($quiet($line)));
            }
        });
    }

    /** Whether the stored row is abandoned now: the scope's rule for one row, read by a query that writes nothing. */
    public function isAbandoned(): bool
    {
        return static::query()->whereKey($this->getKey())->abandoned()->exists();
    }

    /**
     * Closes this evaluation as an error if it is still running and abandoned, in one conditional update, so that a
     * row something else closed or resumed meanwhile is left as it is. True when this call closed it.
     */
    public function closeAbandoned(): bool
    {
        $closed = static::query()->whereKey($this->getKey())->abandoned()->update([
            'status' => 'error',
            'finished_at' => now(),
            'ended_because' => self::abandonedSentence($this->abandonedAfterSeconds()),
        ]) > 0;

        if ($closed) {
            $this->refresh();
        }

        return $closed;
    }

    /** The reason kept on an evaluation closed as abandoned, naming the minutes of its line (abandoned_minutes when no line is given). */
    public static function abandonedSentence(?int $seconds = null): string
    {
        $minutes = $seconds === null ? self::abandonedMinutes() : intdiv($seconds + 59, 60);

        return "It was abandoned: no result was stored for {$minutes} minutes.";
    }

    /**
     * Takes the turn to play a running evaluation, in one conditional update: true when the row was running at $turn
     * and is now at the next one, which the model then holds. Of two jobs that carry the same turn, one takes it.
     */
    public function takeTurn(int $turn): bool
    {
        $taken = static::whereKey($this->getKey())->where('status', 'running')->where('turn', $turn)
            ->update(['turn' => $turn + 1]) === 1;
        if ($taken) {
            $this->turn = $turn + 1;
            $this->syncOriginalAttribute('turn');
        }

        return $taken;
    }

    /** How many results stand: those that did not error, an errored one being a play still owed. */
    public function played(): int
    {
        return $this->results()->where('result', '!=', 'error')->count();
    }

    /** How many results the case set asks of this evaluation: its runs of every case. */
    public function due(CaseSet $set): int
    {
        return $this->runs * count($set->cases());
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(EvaluationResult::class);
    }

    /**
     * The gate of the results as stored now, an overruled one counting as a pass. Changes no row: it is the one way
     * to compute a gate from an evaluation, for the evaluator's ending and for whoever overrules a result.
     *
     * @return array{passed: bool, errors: int, failed: int, groups: array}
     */
    public function regate(CaseSet $set): array
    {
        return Gate::of($this->resultsForGate(), $set->groups());
    }

    /**
     * What settle() last made of this evaluation for its version, as one line for the console; null when it did
     * nothing to say. Not a column: it speaks of the call that ended the evaluation, not of the row.
     */
    public ?string $settled = null;

    /**
     * Why this evaluation cannot speak for the version as a pass, or null when it can: it must have passed, be of
     * this version's hash, have played the case set the flow has now, and have played at least the runs that set
     * asks for. Whether it marks the version is then {@see latestCounting()}'s to say.
     */
    public function whyNotCounted(Version $version): ?string
    {
        if ($this->status !== 'passed') {
            return 'it did not pass';
        }

        return $this->whyNotEvidence($version);
    }

    /**
     * Why this evaluation, whatever its outcome, says nothing of the version as it would be released, or null when
     * it does: of this version's hash, of the flow's case set now, of at least the runs that set asks for.
     */
    private function whyNotEvidence(Version $version): ?string
    {
        // The hash first: an evaluation of another version reads no flow.
        if ($this->version_hash !== $version->hash) {
            return $this->whyNotEvidenceUnder($version, null, null);
        }

        $flow = Flow::find($this->flow_id);

        return $this->whyNotEvidenceUnder($version, $flow, self::caseSetHere($flow));
    }

    /**
     * The one rule of {@see whyNotEvidence()}, with the flow and its case set as they read here in hand (either null:
     * no set to speak under).
     */
    private function whyNotEvidenceUnder(Version $version, ?Flow $flow, ?CaseSet $set): ?string
    {
        if ($this->version_hash !== $version->hash) {
            return "it is of another version: its hash is not this version's (a component's version may differ here)";
        }
        if ($flow === null || $set === null || $this->cases_hash !== $flow->cases_hash) {
            return "it played another case set than the flow's now";
        }
        if ($this->runs < $set->runs()) {
            $runs = $this->runs === 1 ? '1 run' : "{$this->runs} runs";

            return "it played {$runs} and the case set asks for {$set->runs()}";
        }

        return null;
    }

    /**
     * Whether this evaluation speaks for the version as it would be released, whatever its outcome: it ended passed
     * or failed, and {@see whyNotEvidence()} finds nothing against it. An error, or a row not finished, never counts.
     */
    public function counts(Version $version): bool
    {
        return $this->ended() && $this->whyNotEvidence($version) === null;
    }

    /**
     * The rule of {@see counts()} with the flow and its case set as they read here already in hand, so a list that
     * holds them asks nothing for each evaluation.
     */
    public function countsUnder(Version $version, Flow $flow, CaseSet $set): bool
    {
        return $this->ended() && $this->whyNotEvidenceUnder($version, $flow, $set) === null;
    }

    /** Whether it ended passed or failed: an error, or a row not finished, never counts. */
    private function ended(): bool
    {
        return in_array($this->status, ['passed', 'failed'], true) && $this->finished_at !== null;
    }

    /**
     * The flow's case set as it reads here; null when it has none, and when its cases no longer validate here or a
     * check of them throws: a set that cannot be read counts for nothing, so no evaluation of it speaks for a version
     * and none of it is thrown.
     */
    private static function caseSetHere(?Flow $flow): ?CaseSet
    {
        return $flow?->caseSetOrProblems(app(Registry::class))[0];
    }

    /**
     * The evaluation whose outcome a version's mark follows: of those that count, the one with the latest
     * finished_at; a tie of one second goes to one played here over an imported one, then to the higher id. Null
     * when none counts, which is also so when the flow's cases no longer validate here.
     */
    public static function latestCounting(Version $version): ?self
    {
        $flow = Flow::find($version->flow_id);
        $set = self::caseSetHere($flow);

        return $set === null ? null : self::latestCountingUnder($version, $flow, $set);
    }

    /**
     * {@see latestCounting()} under the version's flow and its case set as already read, for a caller that decides
     * more than one thing under one read of the set (plexus:prune): read again, a check that throws only some of the
     * time could answer otherwise.
     *
     * @internal the flow must be the version's and the set read from it; nothing here checks either.
     */
    public static function latestCountingUnder(Version $version, Flow $flow, CaseSet $set): ?self
    {
        // Narrowed in the query by what can be compared there; counts()'s rule still decides, under the flow and the set
        // read once (the candidates are this version's, and a version's flow does not change): read again for each
        // candidate, a check that throws only some of the time could skip the latest one.
        $candidates = static::where('version_id', $version->getKey())
            ->whereIn('status', ['passed', 'failed'])
            ->whereNotNull('finished_at')
            ->where('version_hash', $version->hash)
            ->where('cases_hash', $flow->cases_hash)
            ->where('runs', '>=', $set->runs())
            ->orderByDesc('finished_at')->orderBy('imported')->orderByDesc('id')
            ->get();

        return $candidates->first(fn (self $evaluation) => $evaluation->countsUnder($version, $flow, $set));
    }

    /**
     * What an ended evaluation does to its version, in one place for the evaluator's ending and an overrule: the
     * version's mark is put in line with its latest counting evaluation ({@see Version::reconcile()}), so an older
     * pass, played or overruled late, never marks over a later failure. The line it returns speaks of this
     * evaluation and is also kept in {@see $settled}: what reconciling changed when this is the latest counting
     * one, or, for a pass that is not, why the version is not marked by it.
     */
    public function settle(Version $version): ?string
    {
        $version->refresh();
        $line = $version->reconcile();
        $latest = self::latestCounting($version);

        if ($latest !== null && $latest->is($this)) {
            return $this->settled = $line;
        }
        if ($this->status !== 'passed') {
            return $this->settled = null;
        }

        $why = $this->whyNotCounted($version) ?? match (true) {
            $latest === null => 'it has not finished',
            $latest->status === 'failed' => "a later evaluation of it failed (#{$latest->getKey()})",
            default => "a later evaluation of it stands (#{$latest->getKey()})",
        };

        return $this->settled = "The version is not marked passed: {$why}.";
    }

    /** How many of this evaluation's plays are overruled now: "passed, with N plays overruled" is said from it. */
    public function overruled(): int
    {
        return $this->results()->whereNotNull('overruled_at')->count();
    }

    /**
     * The overrules that stand on this evaluation, in the order case, run: who, when and why. The case ids are
     * compared here, not by the database, whose collation may not order them as stored on every driver.
     *
     * @return list<array{case_id: string, run_index: int, by: ?string, at: ?CarbonInterface, note: ?string}>
     */
    public function overrules(): array
    {
        return $this->results()->whereNotNull('overruled_at')->get(['case_id', 'run_index', 'overruled_by', 'overruled_at', 'overrule_note'])
            ->sort(fn (EvaluationResult $a, EvaluationResult $b) => strcmp($a->case_id, $b->case_id) ?: $a->run_index <=> $b->run_index)
            ->map(fn (EvaluationResult $result) => [
                'case_id' => $result->case_id,
                'run_index' => $result->run_index,
                'by' => $result->overruled_by,
                'at' => $result->overruled_at,
                'note' => $result->overrule_note,
            ])->values()->all();
    }

    /**
     * The sentence an activation says when the evaluation its pass rests on passed with plays overruled: how many and
     * by whom, the names in the order first met and each once; null with no overrule. An imported evaluation says the
     * overrules were made elsewhere, since this application never saw them made. Null too unless the evaluation is
     * passed now: the line says it passed, and a mark left naming one that failed since speaks of no pass.
     */
    public function overruledLine(): ?string
    {
        if ($this->status !== 'passed') {
            return null;
        }

        $overrules = $this->overrules();
        if ($overrules === []) {
            return null;
        }

        $names = [];
        foreach ($overrules as $overrule) {
            $name = $overrule['by'] === null || $overrule['by'] === '' ? 'someone not named' : $overrule['by'];
            if (! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        $last = array_pop($names);
        $by = $names === [] ? $last : implode(', ', $names).' and '.$last;

        $count = count($overrules);
        $many = $count === 1 ? '1 play' : "{$count} plays";
        $where = $this->imported ? ' elsewhere' : '';

        return "Its evaluation passed with {$many} overruled{$where}, by {$by}.";
    }

    /**
     * Whether the gate passes with no result counted as overruled: whether this evaluation would have passed without
     * the overrules on it. Drawn by the gate's one rule with the case set given, and nothing is written.
     */
    public function passesWithoutOverrules(CaseSet $set): bool
    {
        $results = array_map(fn (array $result) => array_merge($result, ['overruled' => false]), $this->resultsForGate());

        return Gate::of($results, $set->groups())['passed'];
    }

    /**
     * Whether this evaluation would have passed without the overrules on it, weighed as the sample in docs/guides/evaluating.md ("Refusing on your own side") weighs it:
     * only with the flow's case set when that is the set it played. Null when it cannot be weighed again: the flow's
     * cases were replaced since, it has none, or they no longer validate here; and when a play is of a group the set
     * does not have, so that a row written by hand does not fail a page. Reads the plays, and writes nothing.
     */
    public function standsWithoutOverrules(?Flow $flow): ?bool
    {
        if ($flow === null || $flow->cases_hash === null || $this->cases_hash !== $flow->cases_hash) {
            return null;
        }

        $set = self::caseSetHere($flow);
        if ($set === null) {
            return null;
        }

        try {
            return $this->passesWithoutOverrules($set);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /** @return list<array{case_id: string, group: string, result: string, overruled: bool}> */
    public function resultsForGate(): array
    {
        return $this->results()->orderBy('id')->get(['case_id', 'group', 'result', 'overruled_at'])
            ->map(fn (EvaluationResult $result) => [
                'case_id' => $result->case_id,
                'group' => $result->group,
                'result' => $result->result,
                'overruled' => $result->overruled_at !== null,
            ])->all();
    }
}
