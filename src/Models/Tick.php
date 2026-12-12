<?php

namespace NeuroMomentum\Plexus\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\RememberedTables;
use Throwable;

/** When a command last started, one row for each command by its `name`. */
class Tick extends Model
{
    use UsesPlexusConnection;

    /** The name plexus:schedule records itself under. */
    public const SCHEDULE = 'schedule';

    /** The key of the scoped binding that holds migrated()'s answer. */
    public const MIGRATED = 'plexus.ticks-migrated';

    public $timestamps = false;

    protected $table = 'plexus_ticks';

    protected $guarded = [];

    /**
     * Whether the ticks' migration has run: the table plexus_ticks is there. Asked once for the request or the queued
     * job (bound scoped under Tick::MIGRATED).
     */
    public static function migrated(): bool
    {
        return app(self::MIGRATED);
    }

    /**
     * What migrated() holds for a request: asked of the schema and remembered by RememberedTables under
     * `plexus:ticks-table`. A check that throws is reported and answers no. Read migrated(), not this.
     *
     * @internal the service provider binds what migrated() reads to it.
     */
    public static function tableThere(): bool
    {
        return RememberedTables::there('plexus:ticks-table', function () {
            try {
                return PlexusConfig::schema()->hasTable((new self)->getTable());
            } catch (Throwable $e) {
                report($e);

                return false;
            }
        });
    }

    /** Sets when this command last started, in one upsert on its name, so two writes at once leave one row. */
    public static function record(string $name, \DateTimeInterface $at): void
    {
        // A stored time keeps no zone: it is kept in UTC, which has no repeated or missing hour, and read back as UTC.
        $moment = CarbonImmutable::instance($at)->setTimezone('UTC');

        // In a savepoint when a transaction is open: on PostgreSQL a failed statement aborts the whole transaction.
        static::query()->withSavepointIfNeeded(fn () => static::query()->upsert([['name' => $name, 'ran_at' => $moment]], ['name'], ['ran_at']));
    }

    /** When this command last started, or null when it has recorded nothing. */
    public static function lastRan(string $name): ?CarbonImmutable
    {
        $ran = static::query()->where('name', $name)->value('ran_at');

        return $ran === null ? null : CarbonImmutable::parse($ran, 'UTC');
    }
}
