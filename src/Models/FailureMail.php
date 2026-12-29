<?php

namespace NeuroMomentum\Plexus\Models;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Support\LockedRow;
use NeuroMomentum\Plexus\Support\RememberedTables;
use NeuroMomentum\Plexus\Support\Reporting;
use NeuroMomentum\Plexus\Support\UtcSeconds;
use Throwable;

/**
 * A flow's hour of mails about failed runs, one row a flow: the run the first mail was about (`run_id`), when it failed
 * and when the hour began, in UTC, and the numbers of the runs `held` since. Every lock finds the row by `flow_id`.
 *
 * @property int $flow_id
 * @property ?int $run_id
 * @property ?list<int> $held
 */
class FailureMail extends Model
{
    use UsesPlexusConnection;

    /** The key in the container of what migrated() answers for the request or the queued job. */
    public const MIGRATED = 'plexus.failure-mails-migrated';

    /** How long the failures after a mailed one are held. */
    public const int HOUR_MINUTES = 60;

    public $timestamps = false;

    protected $table = 'plexus_failure_mails';

    protected $guarded = [];

    /** Whether the table is there, asked at most once a request. */
    public static function migrated(): bool
    {
        return app(self::MIGRATED);
    }

    /**
     * What migrated() holds for a request. Read migrated(), not this.
     *
     * @internal the service provider binds what migrated() reads to it.
     */
    public static function tableThere(): bool
    {
        return RememberedTables::tableThere('plexus:failure-mails-table', self::class);
    }

    /**
     * Notes a failed run of a flow. Where no hour is open it opens one for the run and answers `first`, with the hour
     * before it where that holds other runs. Else the run is held, unless it is the ending the hour began with.
     *
     * @return array{first: bool, due: ?array{flow: int, run: int, held: list<int>}}
     */
    public static function note(int $flow, int $run, CarbonInterface $failedAt, CarbonInterface $now): array
    {
        // Outside the transaction: on MySQL and MariaDB an insert that meets the row keeps a shared lock on it to the
        // transaction's end, and two sessions that each hold one and then ask for the row deadlock (seen on MariaDB).
        self::query()->insertOrIgnore(['flow_id' => $flow]);

        return (new self)->getConnection()->transaction(function () use ($flow, $run, $failedAt, $now) {
            $hour = LockedRow::first(self::query()->where('flow_id', $flow), ['flow_id' => $flow]);
            // No row where forget() removed it since, with its flow.
            if ($hour === null || $hour->opened_at > self::lastEnded($now)) {
                $hour?->hold($run, UtcSeconds::stored($failedAt));

                return ['first' => false, 'due' => null];
            }
            // Without this run, which has a mail of its own.
            $due = $hour->due(except: $run);
            $hour->update([
                'run_id' => $run,
                'failed_at' => UtcSeconds::stored($failedAt),
                'opened_at' => UtcSeconds::stored($now),
                'held' => null,
            ]);

            return ['first' => true, 'due' => $due];
        });
    }

    /**
     * Takes the held runs of each hour that has ended, leaves its row with none and gives them to $give before the next
     * hour is taken. What a row or $give throws is reported and costs that hour alone; the first is answered.
     *
     * @param  Closure(array{flow: int, run: int, held: list<int>}): void  $give
     */
    public static function takeDue(CarbonInterface $now, Closure $give): ?Throwable
    {
        $ended = self::query()->whereNotNull('held')->where('opened_at', '<=', self::lastEnded($now));
        $fault = null;
        foreach ($ended->clone()->useWritePdo()->orderBy('id')->pluck('flow_id') as $flow) {
            try {
                $hour = self::take($ended->clone()->where('flow_id', $flow), $flow);
                if ($hour !== null) {
                    $give($hour);
                }
            } catch (Throwable $failure) {
                Reporting::quietly($failure);
                $fault ??= $failure;
            }
        }

        return $fault;
    }

    /** Removes the rows of flows that are gone, and says how many. */
    public static function forget(): int
    {
        // Read first and deleted one by one: a delete that asks plexus_flows would lock its rows on MySQL and MariaDB.
        $gone = self::query()->useWritePdo()->whereNotIn('flow_id', Flow::query()->select('id'))->pluck('flow_id');

        return (int) $gone->sum(fn (int $flow) => self::query()->where('flow_id', $flow)->delete());
    }

    /**
     * What the flow's row holds, taken under its lock; null where the row is not due any more.
     *
     * @param  Builder<self>  $due  the flow's row while its hour has ended and holds runs
     * @return array{flow: int, run: int, held: list<int>}|null
     */
    private static function take(Builder $due, int $flow): ?array
    {
        return (new self)->getConnection()->transaction(function () use ($due, $flow) {
            $hour = LockedRow::first($due, ['flow_id' => $flow]);
            $taken = $hour?->due();
            $hour?->update(['held' => null]);

            return $taken;
        });
    }

    /** Adds the run to the held, once, unless it is the hour's own with the ending the first mail was about. */
    private function hold(int $run, string $failedAt): void
    {
        $held = $this->held ?? [];
        if (in_array($run, $held, true) || ($run === $this->run_id && $failedAt === $this->failed_at)) {
            return;
        }

        $this->update(['held' => [...$held, $run]]);
    }

    /** @return array{flow: int, run: int, held: list<int>}|null what the hour holds; null for nothing */
    private function due(?int $except = null): ?array
    {
        $held = array_values(array_diff($this->held ?? [], [$except]));
        if ($held === [] || $this->run_id === null) {
            return null;
        }

        return ['flow' => $this->flow_id, 'run' => $this->run_id, 'held' => $held];
    }

    /** The latest beginning of an hour that has ended by now, as the row spells it. */
    private static function lastEnded(CarbonInterface $now): string
    {
        return UtcSeconds::stored($now->copy()->subMinutes(self::HOUR_MINUTES));
    }

    /** The two times have no cast, which would read them in the application's zone. */
    protected function casts(): array
    {
        return ['flow_id' => 'integer', 'run_id' => 'integer', 'held' => 'array'];
    }
}
