<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Support\RememberedTables;

/**
 * One call of a tool in a run, made or refused, as it happened.
 *
 * @property string $tool
 * @property int $position from 1 in the step
 * @property ?array<string, mixed> $arguments null for a tool step's call, whose step holds them
 * @property ?string $result null for a tool step's call
 * @property bool $failed
 * @property ?string $refused LIMIT, EVALUATION or UNREAD, null where the tool was called
 * @property ?string $call_usd
 * @property ?int $duration_ms
 */
class ToolCall extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /** The run had made the most calls of the tool its limit allows. */
    public const LIMIT = 'limit';

    /** An evaluation gave the step the tool's text instead. */
    public const EVALUATION = 'evaluation';

    /** The tool's limits could not be read, so it was not called. */
    public const UNREAD = 'unread';

    public const JSON_MAPS = ['arguments' => ['$']];

    /** The key in the container of what migrated() answers for the request or the queued job. */
    public const MIGRATED = 'plexus.tool-calls-migrated';

    public $timestamps = false;

    protected $table = 'plexus_tool_calls';

    protected $guarded = [];

    /** The refusals that stand for no call, and so count toward no limit. */
    private const UNCOUNTED = [self::LIMIT, self::UNREAD];

    /**
     * Whether a call so refused counts toward its tool's limit: every one but a call the limit itself refused and
     * one not made because the limits could not be read.
     */
    public static function counts(?string $refused): bool
    {
        return ! in_array($refused, self::UNCOUNTED, true);
    }

    /**
     * The calls that count toward a limit, as counts() says.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public static function counted(Builder $query): Builder
    {
        return $query->where(fn (Builder $one) => $one->whereNull('refused')->orWhereNotIn('refused', self::UNCOUNTED));
    }

    /** Whether the calls' table is there, asked at most once a request. */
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
        return RememberedTables::tableThere('plexus:tool-calls-table', self::class);
    }

    protected function casts(): array
    {
        return [
            'position' => 'integer', 'arguments' => 'array', 'failed' => 'boolean', 'call_usd' => 'decimal:6',
            'duration_ms' => 'integer', 'created_at' => 'datetime',
        ];
    }
}
