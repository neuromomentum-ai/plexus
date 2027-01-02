<?php

namespace NeuroMomentum\Plexus\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Support\RememberedTables;

/**
 * What stands over every call of a tool, in every flow: the most calls of one run, what a call counts as, and whether
 * an evaluation calls it. A tool with none of these has no row.
 *
 * @property string $tool
 * @property ?int $most_calls
 * @property ?string $call_usd
 * @property bool $evaluated
 * @property ?string $instead the text a step is given while an evaluation does not call the tool
 * @property ?CarbonInterface $updated_at
 */
class ToolLimit extends Model
{
    use UsesPlexusConnection;

    /** The key in the container of what migrated() answers for the request or the queued job. */
    public const MIGRATED = 'plexus.tool-limits-migrated';

    protected $table = 'plexus_tool_limits';

    protected $guarded = [];

    /** Whether the limits' table is there, asked at most once a request. */
    public static function migrated(): bool
    {
        return app(self::MIGRATED);
    }

    /**
     * What migrated() holds for a request.
     *
     * @internal the service provider binds what migrated() reads to it.
     */
    public static function tableThere(): bool
    {
        return RememberedTables::tableThere('plexus:tool-limits-table', self::class);
    }

    protected function casts(): array
    {
        return ['most_calls' => 'integer', 'call_usd' => 'decimal:6', 'evaluated' => 'boolean'];
    }
}
