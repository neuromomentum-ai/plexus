<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Queued\Schedules;
use NeuroMomentum\Plexus\Registry;

/** The times of every flow as its own page has them, when the scheduler last ran, and what keeps them from running. */
final class SchedulesResource
{
    public function __construct(private readonly Registry $registry, private readonly TriggerResource $trigger) {}

    /** @return array{scheduler: array<string, mixed>, queue: ?string, can: array{trigger: bool}, flows: list<array>} */
    public function of(Request $request): array
    {
        $queue = $this->trigger->scheduleQueue();
        // Two statements whatever the number of flows, and never `cases`, which may be large; then the newest version
        // of each flow listed, never its knowledge or skills, and what a flow that its trigger names returns.
        $flows = Flow::query()
            ->with(['activeVersion' => fn (BelongsTo $version) => $version->select(['id', 'number', 'graph'])])
            ->orderBy('id')
            ->get(['id', 'slug', 'name', 'settings', 'active_version_id', 'updated_at'])
            ->filter(fn (Flow $flow) => $this->trigger->holdsTimes($flow) || $this->kind($flow) === Schedules::TRIGGER)
            ->map(fn (Flow $flow) => $this->flow($flow, $queue === null))
            ->values()->all();

        return [
            'scheduler' => self::scheduler(),
            'queue' => in_array(Schedules::TRIGGER, array_column($flows, 'kind'), true) ? $queue : null,
            'can' => ['trigger' => Abilities::allows($request, 'triggerPlexus')],
            'flows' => $flows,
        ];
    }

    private function kind(Flow $flow): ?string
    {
        return $flow->activeVersion?->startsAt($this->registry);
    }

    /** @return array<string, mixed> */
    private function flow(Flow $flow, bool $queued): array
    {
        try {
            $times = $this->trigger->times($flow, $queued);
        } catch (\Throwable $e) {
            report($e);
            // A stamp that no save takes: a true one beside this empty list would let a save delete the times not read.
            $times = ['kind' => $this->kind($flow), 'schedules' => [], 'asleep' => null, 'stamp' => '', 'takes' => null, 'runs_now' => $flow->activeVersion?->number];
        }

        return [
            'slug' => $flow->slug,
            'name' => $flow->name,
            'active' => $flow->activeVersion?->number,
            'kind' => $times['kind'],
            'asleep' => $times['asleep'],
            'stamp' => $times['stamp'],
            'schedules' => $times['schedules'],
            'takes' => $times['takes'],
            'runs_now' => $times['runs_now'],
        ];
    }

    /**
     * When plexus:schedule last started by this server's clock, as ListenerResource says it too. `known` is false where
     * the table of the ticks cannot be read.
     *
     * @return array{known: bool, ran_at: string|null, now: string}
     */
    public static function scheduler(): array
    {
        $known = Tick::migrated();
        $ran = null;
        if ($known) {
            try {
                $ran = Tick::lastRan(Tick::SCHEDULE);
            } catch (\Throwable $e) {
                // migrated() remembers a table that was rolled back after it was seen.
                report($e);
                $known = false;
            }
        }

        return ['known' => $known, 'ran_at' => $ran?->format(TriggerResource::FORMAT), 'now' => now('UTC')->format(TriggerResource::FORMAT)];
    }
}
