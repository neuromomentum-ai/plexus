<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Queued\Config;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PositiveInt;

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

    /** What a run says that was asked for and could not be handed to the queue; the queue's own message is never stored. */
    public const NOT_HANDED = 'The run could not be handed to the queue.';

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
        $query->where('status', 'done')
            ->where('triggered_by', '!=', 'evaluation')
            ->whereNull('digested_at')
            // The steps table says a step called a model by the model it recorded; a step that did not has none.
            ->whereHas('steps', fn ($steps) => $steps->whereNotNull('model')->reorder());
    }

    /** Runs that wait on the queue and have waited less than the minutes allow: a job may still take them. */
    public function scopeInQueue(Builder $query): void
    {
        $query->where('status', 'queued')->where('started_at', '>', now()->subMinutes(Config::expireMinutes()));
    }

    /** Runs that wait on the queue and have waited the minutes or more, though nothing has closed them. */
    public function scopeExpired(Builder $query): void
    {
        $query->where('status', 'queued')->where('started_at', '<=', now()->subMinutes(Config::expireMinutes()));
    }

    /**
     * Runs that are still at it: waiting on the queue and not expired, or running and started within the abandoned
     * minutes. One nested condition, so the scope can be chained after others.
     */
    public function scopeInFlight(Builder $query): void
    {
        $query->where(fn (Builder $at) => $at
            ->where(fn (Builder $queued) => $queued->inQueue())
            ->orWhere(fn (Builder $running) => $running
                ->where('status', 'running')
                ->where('started_at', '>', now()->subMinutes(PositiveInt::of(app(Options::class)->get('abandoned_minutes')) ?? 15))));
    }

    /** Runs a schedule or a webhook asked for, that no one was watching. */
    public function scopeUnattended(Builder $query): void
    {
        $query->whereIn('triggered_by', ['schedule', 'webhook']);
    }

    /**
     * Runs that did not end well: stored failed or refused, or waiting on the queue past their minutes. One nested
     * condition, so the scope can be chained after others.
     */
    public function scopeUnwell(Builder $query): void
    {
        $query->where(fn (Builder $at) => $at
            ->whereIn('status', ['failed', 'refused'])
            ->orWhere(fn (Builder $waited) => $waited->expired()));
    }

    /**
     * Takes a waiting run to play it, in one conditional update: true when the row was still waiting and is now
     * running, started now, which the model then holds. Of two jobs that carry the same run, one takes it, whatever
     * the queue delivers. queued_at is left as it was.
     */
    public function take(): bool
    {
        $now = now();
        $taken = static::query()->whereKey($this->getKey())->inQueue()->update(['status' => 'running', 'started_at' => $now]) === 1;
        if ($taken) {
            $this->status = 'running';
            $this->started_at = $now;
            $this->syncOriginalAttributes(['status', 'started_at']);
        }

        return $taken;
    }

    /** Closes a run that waited too long, in one conditional update: true when this call closed it, the model then holding the row (as it was, if the row is gone by then). */
    public function expire(): bool
    {
        $closed = static::query()->whereKey($this->getKey())->expired()->update([
            'status' => 'failed',
            'failure' => 'expired',
            'error' => self::expiredSentence(),
            'finished_at' => now(),
        ]) === 1;
        // The row is read as close() reads it: one deleted right after the write is gone, and the write was made.
        if ($closed && ($stored = static::query()->useWritePdo()->find($this->getKey())) !== null) {
            $this->setRawAttributes($stored->getAttributes(), true);
        }

        return $closed;
    }

    /**
     * Writes an ending over this row only while its status is one of those named, in one conditional update: true
     * when it was written, the model then holding it; false leaves the row alone and the model holds it as stored, or,
     * when the row is gone (a flow deleted meanwhile takes its runs), as it was before the call. The values are the
     * model's own, so what a save would store is stored (a query's update() applies no cast).
     */
    public function close(array $ending, string ...$from): bool
    {
        if ($from === []) {
            throw new \InvalidArgumentException('An ending is written over a status: name at least one.');
        }

        $attributes = $this->getAttributes();
        $original = $this->original;
        $this->fill($ending);
        $written = static::query()->whereKey($this->getKey())->whereIn('status', $from)->update(array_intersect_key($this->getAttributes(), $ending)) === 1;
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

    /** What a run says that waited on the queue for the configured minutes and was closed unplayed. */
    public static function expiredSentence(): string
    {
        $minutes = Config::expireMinutes();

        $unit = $minutes === 1 ? 'minute' : 'minutes';

        return "The run waited on the queue for more than {$minutes} {$unit} and was not played.";
    }

    public function steps(): HasMany
    {
        return $this->hasMany(Step::class)->orderBy('sequence');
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
        ];
    }
}
