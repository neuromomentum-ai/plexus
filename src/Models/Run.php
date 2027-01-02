<?php

namespace NeuroMomentum\Plexus\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Queued\Config;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\RememberedTables;

/**
 * @property ?CarbonInterface $started_at
 * @property ?CarbonInterface $finished_at
 */
class Run extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /**
     * Where a run holds an object: its `input` and its `output` are each one, and so is each tool call's `arguments` in an output, so an
     * empty one is stored as {} and not []. `tool_calls` itself is a list and stays [] when empty. Nothing else is declared inside them: what a host gave and a model answered is stored as it
     * was, and a list nested in it stays [].
     */
    public const JSON_MAPS = ['input' => ['$'], 'output' => ['$', 'tool_calls.*.arguments']];

    /** What a run closed as abandoned says: plexus:prune writes it, and so does a queued run's job the queue gave up. */
    public const ABANDONED = 'The run was abandoned.';

    /** What a run says that was taken to play, or taken on after a wait, when its flow or its version was gone. */
    public const GONE = 'The flow or the version of the run no longer exists.';

    /** What a person is told of a failed run that keeps no error. */
    public const NO_ERROR = 'No error was recorded.';

    /** What a run says that was asked for and could not be handed to the queue; the queue's own message is never stored. */
    public const NOT_HANDED = 'The run could not be handed to the queue.';

    /** What a run says whose job a rollback kept from the queue as it waited for the commits, or took out of it. */
    public const ROLLED_BACK = 'The run was not handed to the queue: a transaction open when it was asked for was rolled back.';

    /**
     * Whether the play that began this run wrote its ending, as this object alone remembers it: no column of the row.
     *
     * @internal set by the Interpreter, read by Ending::played().
     */
    public bool $endedByItsPlay = false;

    public $timestamps = false;

    protected $table = 'plexus_runs';

    protected $guarded = [];

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(Version::class);
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /**
     * Runs the digest has yet to mail: done, not an evaluation's, not mailed, with a step that called a model. One
     * rule, for the digest and for prune, which says how many such runs it deleted.
     */
    public function scopeUndigested(Builder $query): void
    {
        $query->where('status', RunStatus::DONE)
            ->where('triggered_by', '!=', StartedBy::EVALUATION)
            ->whereNull('digested_at')
            // The steps table says a step called a model by the model it recorded; a step that did not has none.
            ->whereHas('steps', fn ($steps) => $steps->whereNotNull('model')->reorder());
    }

    /** Runs that wait on the queue and have waited less than the minutes allow: a job may still take them. */
    public function scopeInQueue(Builder $query): void
    {
        $query->where('status', RunStatus::QUEUED);
        self::clockedAfter($query, now()->subMinutes(Config::expireMinutes()));
    }

    /** Runs that wait on the queue and have waited the minutes or more, though nothing has closed them. */
    public function scopeExpired(Builder $query): void
    {
        $query->where('status', RunStatus::QUEUED);
        self::clockedBy($query, now()->subMinutes(Config::expireMinutes()));
    }

    /**
     * Runs that are still at it: waiting on the queue and not expired, or running and started, or taken on after a
     * wait, within the abandoned minutes. One nested condition, so the scope can be chained after others.
     */
    public function scopeInFlight(Builder $query): void
    {
        $query->where(fn (Builder $at) => $at
            ->where(fn (Builder $queued) => $queued->inQueue())
            ->orWhere(fn (Builder $running) => $running->atWork()));
    }

    /**
     * Runs that are playing: running, with a clock less than the abandoned minutes ago (one at exactly that long ago
     * is not at work).
     */
    public function scopeAtWork(Builder $query): void
    {
        $query->where('status', RunStatus::RUNNING);
        self::clockedAfter($query, now()->subMinutes(app(Options::class)->abandonedMinutes()));
    }

    /**
     * Runs no one is playing: running, with a clock the abandoned minutes ago or more; the exact complement of atWork()
     * among running runs with a start.
     */
    public function scopeAbandoned(Builder $query): void
    {
        $query->where('status', RunStatus::RUNNING);
        self::clockedBy($query, now()->subMinutes(app(Options::class)->abandonedMinutes()));
    }

    /**
     * The later of the start and resumed_at is after $edge. resumed_at, the time of a taking on after a wait or of a
     * going on, is never earlier than the start, and is read only once the waits' migration has run.
     */
    private static function clockedAfter(Builder $query, CarbonInterface $edge): void
    {
        $query->when(
            Wait::migrated(),
            fn (Builder $either) => $either->where(fn (Builder $later) => $later->where('started_at', '>', $edge)->orWhere('resumed_at', '>', $edge)),
            fn (Builder $started) => $started->where('started_at', '>', $edge),
        );
    }

    /** The later of the start and resumed_at is $edge or earlier. */
    private static function clockedBy(Builder $query, CarbonInterface $edge): void
    {
        $query->where('started_at', '<=', $edge)
            ->when(Wait::migrated(), fn (Builder $both) => $both->where(fn (Builder $earlier) => $earlier->whereNull('resumed_at')->orWhere('resumed_at', '<=', $edge)));
    }

    /**
     * Only runs last taken on or sent on at $at, as the row stores it. Null asks for a run never either, which before
     * the waits' migration every run is.
     */
    public function scopeLastResumedAt(Builder $query, ?string $at): void
    {
        $at === null ? $query->neverResumed() : $query->where('resumed_at', $at);
    }

    /** Runs never taken on after a wait and never gone on; before the waits' migration that is every run. */
    public function scopeNeverResumed(Builder $query): void
    {
        $query->when(Wait::migrated(), fn (Builder $never) => $never->whereNull('resumed_at'));
    }

    /** The later of the start and resumed_at, which the minutes of a queued or a running run are counted from. */
    public function clockFrom(): ?CarbonInterface
    {
        // Read from the attributes: before the waits' migration there is no such column, and a host with strict models
        // would throw for it.
        $resumed = $this->attributes['resumed_at'] ?? null;
        if ($resumed === null) {
            return $this->started_at;
        }
        $resumed = $this->asDateTime($resumed);

        return $this->started_at === null || $resumed->greaterThan($this->started_at) ? $resumed : $this->started_at;
    }

    /** Whether this run, stored queued, waits to go on: a run that waits for its first start has no resumed_at. */
    public function queuedToGoOn(): bool
    {
        return ($this->attributes['resumed_at'] ?? null) !== null;
    }

    /** Whether this run is stored queued but its clock was the expiry minutes ago or more, by the rule of expired(). */
    public function waitedTooLong(): bool
    {
        return $this->status === RunStatus::QUEUED
            && $this->clockFrom()?->lessThanOrEqualTo(now()->subMinutes(Config::expireMinutes())) === true;
    }

    /** Whether this run is stored running but its clock was the abandoned minutes ago or more: no one is playing it now. */
    public function readsAbandoned(): bool
    {
        // A run that is not running is not abandoned, and reads no setting to say so.
        if ($this->status !== RunStatus::RUNNING || $this->started_at === null) {
            return false;
        }

        return $this->pastAbandonedMinutes();
    }

    /** Whether the run's clock was the abandoned minutes ago or more: a sweep may have closed it since it was taken. */
    public function pastAbandonedMinutes(): bool
    {
        return $this->clockFrom()?->lessThanOrEqualTo(now()->subMinutes(app(Options::class)->abandonedMinutes())) === true;
    }

    /** Runs a schedule, a webhook, a record, an event, a flow's end, a call from a flow, a mail or an outside agent asked for, unwatched. */
    public function scopeUnattended(Builder $query): void
    {
        $query->whereIn('triggered_by', StartedBy::UNATTENDED);
    }

    /** The runs of the chain that run $first began: that run, and every one whose chain_run_id it is. */
    public function scopeOfChain(Builder $query, int $first): void
    {
        $query->where(fn (Builder $of) => $of->whereKey($first)->orWhere('chain_run_id', $first));
    }

    /** With `called_model`: whether a step of the run called a model. Asked after select(), which would drop it. */
    public function scopeWithCalledModel(Builder $query): void
    {
        $query->withExists(['steps as called_model' => fn (Builder $steps) => $steps->whereNotNull('model')]);
    }

    /**
     * Runs that did not end well: stored failed or refused, or waiting on the queue past their minutes. One nested
     * condition, so the scope can be chained after others.
     */
    public function scopeUnwell(Builder $query): void
    {
        $query->where(fn (Builder $at) => $at
            ->whereIn('status', RunStatus::UNWELL)
            ->orWhere(fn (Builder $waited) => $waited->expired()));
    }

    /** When the run was asked for: queued_at, which taking it from the queue leaves, or the start of one never queued. */
    public function askedAt(): ?CarbonInterface
    {
        return $this->queued_at ?? $this->started_at;
    }

    /**
     * Takes a queued run that never went on to play it, in one conditional update: true when the row was still queued
     * on the queue and is now running, started now, which the model then holds. Of two jobs that carry the same run,
     * one takes it, whatever the queue delivers. queued_at is left as it was.
     */
    public function take(): bool
    {
        $now = now();
        $taken = static::query()->whereKey($this->getKey())->inQueue()->neverResumed()->update(['status' => RunStatus::RUNNING, 'started_at' => $now]) === 1;
        if ($taken) {
            $this->status = RunStatus::RUNNING;
            $this->started_at = $now;
            $this->syncOriginalAttributes(['status', 'started_at']);
        }

        return $taken;
    }

    /** Closes a run that waited too long, in one conditional update: true when this call closed it, the model then holding the row (as it was, if the row is gone by then). */
    public function expire(): bool
    {
        $closed = static::query()->whereKey($this->getKey())->expired()->update(self::expiredEnding($this->queuedToGoOn())) === 1;
        // The row is read as close() reads it: one deleted right after the write is gone, and the write was made.
        if ($closed && ($stored = static::query()->useWritePdo()->find($this->getKey())) !== null) {
            $this->setRawAttributes($stored->getAttributes(), true);
        }

        return $closed;
    }

    /**
     * Writes an ending over this row only while its status is one of those named, in one conditional update: true
     * when it was written; false leaves the row alone and the model holds it as stored (or untouched, when the row is
     * gone). The values are the model's own, so what a save would store is stored (a query's update() applies no cast).
     */
    public function close(array $ending, string ...$from): bool
    {
        return $this->closeWhere(null, $ending, $from);
    }

    /**
     * close(), over a row also never taken on after a wait and never gone on: the guard is in the update's own
     * statement, so a run taken on or sent on between a read and this write is never closed over.
     *
     * @internal for the package's own close of a run its first play's job left.
     */
    public function closeUnlessResumed(array $ending, string ...$from): bool
    {
        return $this->closeWhere(fn (Builder $never) => $never->neverResumed(), $ending, $from);
    }

    /**
     * The close of a run read as abandoned, only while it still is one: the age is asked in the update's own
     * statement, so a run sent on or taken on since it was read is left alone.
     *
     * @internal for plexus:prune.
     */
    public function closeAbandoned(): bool
    {
        return $this->closeWhere(fn (Builder $at) => $at->abandoned(), self::abandonedEnding(), [RunStatus::RUNNING]);
    }

    /**
     * close(), only while resumed_at is still what this model holds: the end of a play writes nothing over a run sent
     * on since that play began.
     *
     * @internal for the end of a stored run's play.
     */
    public function closeUnlessResumedSince(array $ending, string ...$from): bool
    {
        $at = $this->getAttributes()['resumed_at'] ?? null;

        return $this->closeWhere(fn (Builder $same) => $same->lastResumedAt($at), $ending, $from);
    }

    /**
     * @param  (\Closure(Builder): void)|null  $also  a further condition of the update
     * @param  list<string>  $from
     */
    private function closeWhere(?\Closure $also, array $ending, array $from): bool
    {
        if ($from === []) {
            throw new \InvalidArgumentException('An ending is written over a status: name at least one.');
        }

        $attributes = $this->getAttributes();
        $original = $this->original;
        $this->fill($ending);
        $written = static::query()->whereKey($this->getKey())->whereIn('status', $from)->when($also !== null, $also)
            ->update(array_intersect_key($this->getAttributes(), $ending)) === 1;
        if ($written) {
            $this->syncOriginal();
        } elseif (($stored = static::query()->useWritePdo()->find($this->getKey())) !== null) {
            $this->setRawAttributes($stored->getAttributes(), true);
        } else {
            $this->attributes = $attributes;
            $this->original = $original;
        }

        return $written;
    }

    /**
     * What a run is written with that is closed as failed, finished now. A play's own failure writes its cost and time too.
     *
     * @return array{status: string, failure: ?string, error: string, finished_at: CarbonInterface}
     */
    public static function failedEnding(?string $failure, string $error): array
    {
        return ['status' => RunStatus::FAILED, 'failure' => $failure, 'error' => $error, 'finished_at' => now()];
    }

    /** What a run closed as abandoned is written with: failed, limit, Run::ABANDONED, finished now. */
    public static function abandonedEnding(): array
    {
        return self::failedEnding(RunFailure::LIMIT, self::ABANDONED);
    }

    /** What a run whose flow or version was gone when it was taken is written with: failed, node, Run::GONE, finished now. */
    public static function goneEnding(): array
    {
        return self::failedEnding(RunFailure::NODE, self::GONE);
    }

    /**
     * The columns of a run that was asked for and refused, wherever it was refused: whose it is, who asked, how and with
     * what, and the refusal. No time: a place that keeps one sets it beside these. An array, not a run: a run's own
     * attributes would hand create() an input already encoded.
     *
     * @return array{flow_id: mixed, version_id: mixed, thread_id: mixed, triggered_by: string, caller: ?string, tag: ?string, input: array, status: string, failure: string, output: array{text: string}}
     */
    public static function refusedColumns(Flow $flow, Version $version, ?Thread $thread, string $by, ?string $caller, ?string $tag, array $input, Refusal $refusal): array
    {
        return [
            'flow_id' => $flow->getKey(),
            'version_id' => $version->getKey(),
            'thread_id' => $thread?->getKey(),
            'triggered_by' => $by,
            'caller' => $caller,
            'tag' => $tag,
            'input' => $input,
        ] + self::refusal($refusal);
    }

    /**
     * The columns of a refused run that is stored, on no thread: refusedColumns(), its three times, all now, and its
     * origin.
     *
     * @return array<string, mixed>
     */
    public static function refusedNow(Flow $flow, Version $version, string $by, ?string $caller, ?string $tag, #[\SensitiveParameter] array $input, Refusal $refusal, ?Origin $origin): array
    {
        $now = now();

        return self::refusedColumns($flow, $version, null, $by, $caller, $tag, $input, $refusal)
            + ['queued_at' => $now, 'started_at' => $now, 'finished_at' => $now] + ($origin?->columns() ?? []);
    }

    /**
     * A refused run that is not stored, from its columns. An input that cannot be written as JSON, for whatever reason
     * its encoding fails, is left out (null), so the refusal is still the answer.
     */
    public static function refusedUnsaved(array $columns): self
    {
        $run = new self(array_replace($columns, ['input' => null]));

        try {
            $run->input = $columns['input'];
        } catch (\Throwable) {
            // Laravel encodes the input before it assigns it, so an encoding that throws leaves it null.
        }

        return $run;
    }

    /** The three columns a refusal writes: status refused, its reason as the failure, its words as the output. */
    public static function refusal(Refusal $refusal): array
    {
        return ['status' => RunStatus::REFUSED, 'failure' => $refusal->reason, 'output' => ['text' => $refusal->text]];
    }

    /** What a run that waited on the queue too long is written with: failed, expired, its sentence, finished now. */
    public static function expiredEnding(bool $sentOn = false): array
    {
        return self::failedEnding(RunFailure::EXPIRED, self::expiredSentence($sentOn));
    }

    /** What a run is written with whose job the queue did not take, $why its sentence: failed, queue, finished now. */
    public static function queueEnding(string $why): array
    {
        return self::failedEnding(RunFailure::QUEUE, $why);
    }

    /** What a run says that waited on the queue for the configured minutes and was closed, $sentOn when it waited to go on. */
    public static function expiredSentence(bool $sentOn = false): string
    {
        $minutes = Config::expireMinutes();

        $unit = $minutes === 1 ? 'minute' : 'minutes';

        $end = $sentOn ? 'did not go on' : 'was not played';

        return "The run waited on the queue for more than {$minutes} {$unit} and {$end}.";
    }

    /** The run's `error` as a person is told it: a failed run with none says that none was recorded. */
    public function errorSaid(): ?string
    {
        return $this->status === RunStatus::FAILED && ($this->error ?? '') === '' ? self::NO_ERROR : $this->error;
    }

    /** The run whose sub-flow step called this one; null where none did. */
    public function calledBy(): ?int
    {
        $origin = $this->triggered_by === StartedBy::SUBFLOW ? $this->origin_run_id : null;

        return $origin === null ? null : (int) $origin;
    }

    /** Whether plexus_runs has its column failed_steps, or was seen to once. A check that throws is reported and answers no. */
    public static function countsFailedSteps(): bool
    {
        return RememberedTables::columnThere('plexus:runs-failed-steps', self::class, 'failed_steps');
    }

    /** How many of the run's steps failed and were left by their port `error`, as this object holds it. */
    public function failedSteps(): int
    {
        // Read from the attributes: a row just created holds none, and a host with strict models would throw for it.
        return (int) ($this->attributes['failed_steps'] ?? 0);
    }

    /**
     * Adds one to failed_steps, where the column is there. With $whileRunning a row no longer running is left alone.
     *
     * @internal for the Interpreter, as it handles a step's failure.
     */
    public function countFailedStep(bool $whileRunning): void
    {
        if (! self::countsFailedSteps()) {
            return;
        }

        $counted = static::query()->whereKey($this->getKey())
            ->when($whileRunning, fn (Builder $running) => $running->where('status', RunStatus::RUNNING))
            ->increment('failed_steps');
        if ($counted === 1) {
            $this->attributes['failed_steps'] = $this->failedSteps() + 1;
            $this->syncOriginalAttribute('failed_steps');
        }
    }

    /**
     * Stores the row of a step that starts now.
     *
     * @internal for the package's own plays of a run.
     *
     * @param  array{input?: ?array}  $given  what a step opened again was given
     */
    public function openStep(int $sequence, string $node, string $type, #[\SensitiveParameter] array $given = []): Step
    {
        return $this->steps()->create(['sequence' => $sequence, 'node_id' => $node, 'type' => $type] + $given + ['started_at' => now()]);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(Step::class)->orderBy('sequence');
    }

    /** The run's waits, the first first. */
    public function waits(): HasMany
    {
        return $this->hasMany(Wait::class)->orderBy('id');
    }

    /** The calls of tools the run made or was refused, the first first. Asked only where ToolCall::migrated(). */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(ToolCall::class)->orderBy('id');
    }

    /** The states kept at the run's endings, the first first. */
    public function halts(): HasMany
    {
        return $this->hasMany(Halt::class)->orderBy('id');
    }

    protected function casts(): array
    {
        return [
            'input' => 'array',
            'output' => 'array',
            'cost_usd' => 'decimal:6',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'duration_ms' => 'integer',
            'digested_at' => 'datetime',
            'queued_at' => 'datetime',
            'resumed_at' => 'datetime',
        ];
    }
}
