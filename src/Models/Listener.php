<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\RememberedTables;
use Throwable;

/** One row for a flow whose active version listens to a record, an event, a flow's end or a mail, and a count of its firings in trial. */
final class Listener extends Model
{
    use UsesPlexusConnection;

    /** The key in the container of what migrated() answers for the request or the queued job. */
    public const MIGRATED = 'plexus.listeners-migrated';

    public const NOT_MIGRATED = 'A version that starts at a record, an event, the end of a flow\'s run or a mail cannot be activated here yet: run the migrations.';

    public $timestamps = false;

    protected $table = 'plexus_listeners';

    protected $guarded = [];

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    /**
     * Whether the listeners' migration has run: the table plexus_listeners is there. The answer, yes or no, is held
     * for the request or the queued job that asked (bound scoped under Listener::MIGRATED).
     */
    public static function migrated(): bool
    {
        return app(self::MIGRATED);
    }

    /**
     * What migrated() holds for a request: asked of the schema, and remembered by RememberedTables under
     * `plexus:listeners-table`. A check that throws is reported and answers no. Read migrated(), not this.
     *
     * @internal the service provider binds what migrated() reads to it.
     */
    public static function tableThere(): bool
    {
        return RememberedTables::there('plexus:listeners-table', function () {
            try {
                return self::inSchema();
            } catch (Throwable $e) {
                report($e);

                return false;
            }
        });
    }

    /** Whether the schema holds the table, asked at each call. What the database throws goes out. */
    public static function inSchema(): bool
    {
        return PlexusConfig::schema()->hasTable((new self)->getTable());
    }

    protected function casts(): array
    {
        return [
            'watched' => 'integer',
            'watched_since' => 'datetime',
        ];
    }
}
