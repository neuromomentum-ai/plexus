<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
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
