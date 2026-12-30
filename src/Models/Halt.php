<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Support\RememberedTables;

/**
 * One ending of a run that failed or was stopped, with what it needs to go on: where (`place`, a HaltPlace) and with
 * what state (`context`, null once taken on).
 */
class Halt extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /** The most seconds `limit_seconds` holds on every database: PostgreSQL's integer has a sign. */
    public const int LONGEST_LIMIT = 2_147_483_647;

    /** What is read of a kept state to say where a run went on: never `context` or `shown`. */
    public const array KEPT_COLUMNS = [
        'id', 'run_id', 'failure', 'place', 'node_id', 'from_step', 'after_step', 'wait_id', 'halted_at', 'went_on_at',
        'taken_at', 'turn',
    ];

    public $timestamps = false;

    protected $table = 'plexus_halts';

    protected $guarded = [];

    /** Unredacted, as the run held them: no array or JSON of a kept state carries them. */
    protected $hidden = ['context', 'shown'];

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    /** The run's last kept state, read from the writer; null where it has none. */
    public static function latestOf(Run $run): ?self
    {
        return self::query()->useWritePdo()->where('run_id', $run->getKey())->orderByDesc('id')->first();
    }

    /** Writes the state as taken on, with nothing kept in its row. This model keeps what it was read with. */
    public function markTaken(): void
    {
        self::query()->whereKey($this->getKey())->update(['taken_at' => now(), 'context' => null, 'shown' => null]);
    }

    /** The key in the container of what migrated() answers for the request or the queued job. */
    public const string MIGRATED = 'plexus.halts-migrated';

    /** Whether the kept states' table is there, asked at most once a request; no without the waits' migration. */
    public static function migrated(): bool
    {
        return Wait::migrated() && app(self::MIGRATED);
    }

    /**
     * What migrated() holds for a request. Read migrated(), not this.
     *
     * @internal the service provider binds what migrated() reads to it; a host reads migrated().
     */
    public static function tableThere(): bool
    {
        return RememberedTables::tableThere('plexus:halts-table', self::class);
    }

    /**
     * Of a run's kept states, those whose going on counts: the ones it was taken on from, and the last one while it
     * is queued for it.
     *
     * @param  Collection<int, Halt>  $kept  the run's, oldest first
     * @return Collection<int, Halt>
     */
    public static function goneOn(Run $run, Collection $kept): Collection
    {
        $last = $kept->last();
        $queued = $run->status === RunStatus::QUEUED && ! $run->waitedTooLong();

        return $kept->filter(
            fn (self $halt) => $halt->taken_at !== null || ($queued && $halt === $last && $halt->went_on_at !== null),
        )->values();
    }

    /**
     * Whether a going on undid what the step did: it is the step gone on from, or came after it before that ending.
     *
     * @param  Collection<int, Halt>  $goneOn  as goneOn() answers them
     */
    public static function undid(Collection $goneOn, Step $step): bool
    {
        return $goneOn->contains(
            fn (self $halt) => $halt->from_step !== null
                && $step->sequence >= $halt->from_step && $step->sequence <= $halt->after_step,
        );
    }

    /**
     * What standing() reads of a run, for with() and loadMissing(); no kept states where their table is not there.
     *
     * @return array<string, \Closure>
     */
    public static function standingRelations(): array
    {
        $steps = ['steps' => fn ($steps) => $steps->select(Step::STANDING_COLUMNS)];

        return self::migrated() ? $steps + ['halts' => fn ($halts) => $halts->select(self::KEPT_COLUMNS)] : $steps;
    }

    /**
     * The run's kept states whose going on counts, as goneOn() answers them; none where their table is not there.
     *
     * @return Collection<int, Halt>
     */
    public static function takenOn(Run $run): Collection
    {
        $run->loadMissing(self::standingRelations());
        if (! self::migrated()) {
            return new Collection;
        }
        /** @var Collection<int, Halt> $kept */
        $kept = $run->halts->toBase();

        return self::goneOn($run, $kept);
    }

    /**
     * The run's steps by sequence whose doing stands: without the step each going on went on from and those after it
     * up to that ending.
     *
     * @return Collection<int, Step>
     */
    public static function standing(Run $run): Collection
    {
        $goneOn = self::takenOn($run);
        /** @var Collection<int, Step> $steps */
        $steps = $run->steps->toBase();

        return $steps->reject(fn (Step $step) => self::undid($goneOn, $step))->values();
    }

    protected function casts(): array
    {
        return [
            'from_step' => 'integer',
            'after_step' => 'integer',
            'wait_id' => 'integer',
            'limit_seconds' => 'integer',
            'context' => 'array',
            'turn' => 'integer',
            'halted_at' => 'datetime',
            'went_on_at' => 'datetime',
            'taken_at' => 'datetime',
        ];
    }
}
