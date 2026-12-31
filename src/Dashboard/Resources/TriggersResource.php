<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\NamedFlows;
use NeuroMomentum\Plexus\Triggers\Pending;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * Every flow that starts at a record, an event, the end of a flow's run or a mail: its listener as its own page has it,
 * its last run and its day.
 */
final class TriggersResource
{
    public const QUEUE = 'No trigger can start a run on this host: its queue would play the run inside the process that asked for it.';

    public const QUEUE_BUT_MAIL = 'Only a mail trigger can start a run on this host: its queue would play any other trigger\'s run inside the process that asked for it.';

    public function __construct(
        private readonly Registry $registry,
        private readonly ListenerResource $listener,
        private readonly AgentsResource $agents,
    ) {}

    /**
     * @return array{
     *     migrated: bool, queue: ?string, can: array{trigger: bool},
     *     registered: array{records: list<string>, events: list<string>, mailboxes: list<string>},
     *     flows: list<array<string, mixed>>, agents: ?array<string, mixed>
     * }
     */
    public function of(Request $request): array
    {
        $migrated = Listener::migrated();
        $flows = $migrated ? $this->flows() : [];

        return [
            'migrated' => $migrated,
            'queue' => self::queue($flows),
            'can' => ['trigger' => Abilities::allows($request, 'triggerPlexus')],
            'registered' => ['records' => $this->registry->records(), 'events' => $this->registry->events(), 'mailboxes' => $this->registry->mailboxes()],
            'flows' => $flows,
            'agents' => $this->agents->of(),
        ];
    }

    /**
     * Why no listed trigger, or a mail's alone, can start a run on this host, or null.
     *
     * @param  list<array{listener: array<string, mixed>, ...}>  $flows
     */
    private static function queue(array $flows): ?string
    {
        $kinds = array_unique(array_column(array_column($flows, 'listener'), 'kind'));
        $stopped = array_filter($kinds, fn (string $kind) => Mode::noRuns($kind) !== null);

        return match (true) {
            $stopped === [] => null,
            count($stopped) === count($kinds) => self::QUEUE,
            default => self::QUEUE_BUT_MAIL,
        };
    }

    /**
     * The rows, in the order of the flows' names. What is read of the database is read here for all the flows; only a
     * note that tells of earlier versions has a statement of its own.
     *
     * @return list<array<string, mixed>>
     */
    private function flows(): array
    {
        $listening = $this->listening();
        if ($listening === []) {
            return [];
        }

        $named = array_filter($listening, fn (array $one) => $one[1]->kind === StartedBy::FLOW);
        app(NamedFlows::class)->know(array_values(array_map(fn (array $one) => $one[1]->source, $named)));

        $ids = array_keys($listening);
        $windows = array_keys(array_filter($listening, fn (array $one) => $one[1]->coalesce !== null));
        $waiting = Pending::waitingOf($windows);
        $scheduler = $windows === [] ? [] : SchedulesResource::scheduler();
        $days = self::days($ids);
        $last = self::last($ids, array_map(fn (array $day) => $day['newest'], $days));

        $rows = [];
        foreach ($listening as $id => [$flow, $trigger, $row]) {
            try {
                $listener = $this->listener->withoutRecorded($flow, $trigger, $row, fn () => $waiting[$id] ?? 0, fn () => $scheduler);
            } catch (\Throwable $e) {
                // A stored value that nothing here foresees costs its own flow alone.
                report($e);

                continue;
            }
            $rows[] = [
                'slug' => $flow->slug,
                'name' => $flow->name,
                'listener' => $listener,
                'last' => $last[$id] ?? null,
                'day' => ['started' => $days[$id]['started'] ?? 0, 'refused' => $days[$id]['refused'] ?? 0],
            ];
        }

        return $rows;
    }

    /**
     * Each flow whose active version starts at one of Trigger::KINDS, by its id, in the order of their names lowered
     * and then of their slugs: the database's own order is another on each driver.
     *
     * @return array<int, array{Flow, Trigger, Listener}>
     */
    private function listening(): array
    {
        // Three statements whatever the number of flows, and never `cases`, which may be large.
        $rows = Listener::query()->with([
            'flow' => fn (BelongsTo $flow) => $flow->select(['id', 'slug', 'name', 'settings', 'active_version_id']),
            'flow.activeVersion' => fn (BelongsTo $version) => $version->select(['id', 'number', 'graph', 'host']),
        ])->get();

        $listening = [];
        foreach ($rows as $row) {
            // No flow where it was deleted between two of the statements.
            $trigger = $row->flow === null ? null : ListenerResource::trigger($row->flow);
            if ($trigger !== null) {
                $listening[$row->flow->getKey()] = [$row->flow, $trigger, $row];
            }
        }
        uasort($listening, fn (array $a, array $b) => strcmp(mb_strtolower($a[0]->name), mb_strtolower($b[0]->name)) ?: strcmp($a[0]->slug, $b[0]->slug));

        return $listening;
    }

    /**
     * What the triggers of these flows asked for in the 24 hours before now, with the id of the newest such run.
     *
     * @param  list<int>  $ids
     * @return array<int, array{started: int, refused: int, newest: int}> by the flow's id; a flow with none is absent
     */
    private static function days(array $ids): array
    {
        $edge = now()->subHours(24);
        $groups = Run::query()->whereIn('flow_id', $ids)->whereIn('triggered_by', Trigger::words())
            ->where('queued_at', '>=', $edge)
            // started_at has the index, so the day alone is read. It is asked two hours wider: a worker's clock
            // writes it, and one that runs behind, or the hour autumn repeats, stores a start before the asking.
            ->where('started_at', '>=', $edge->copy()->subHours(2))
            ->groupBy('flow_id', 'status')->selectRaw('flow_id, status, count(*) as total, max(id) as newest')
            ->toBase()->get();

        $days = [];
        foreach ($groups as $group) {
            $day = $days[(int) $group->flow_id] ?? ['started' => 0, 'refused' => 0, 'newest' => 0];
            $day[$group->status === RunStatus::REFUSED ? 'refused' : 'started'] += (int) $group->total;
            $day['newest'] = max($day['newest'], (int) $group->newest);
            $days[(int) $group->flow_id] = $day;
        }

        return $days;
    }

    /**
     * The newest run that the trigger of each flow asked for, as the last run of a time is said, in UTC. A run of the
     * day is the newest of its flow, so older ones are looked for only where the day has none.
     *
     * @param  list<int>  $ids
     * @param  array<int, int>  $newest  the ids of the day's newest runs, by the flow's id
     * @return array<int, array<string, mixed>> by the flow's id; a flow with no such run is absent
     */
    private static function last(array $ids, array $newest): array
    {
        $quiet = array_values(array_diff($ids, array_keys($newest)));
        if ($quiet !== []) {
            // Grouped by the whole of an index, of which MariaDB and MySQL then read the last entry of each group.
            // MySQL does so only where the values are written into the statement: for bound ones it reads every entry.
            $groups = Run::query()->whereIntegerInRaw('flow_id', $quiet)
                ->whereRaw("triggered_by in ('".implode("', '", Trigger::words())."')")
                ->groupBy('flow_id', 'triggered_by', 'status')->selectRaw('flow_id, max(id) as newest')
                ->toBase()->get();
            foreach ($groups as $group) {
                $newest[(int) $group->flow_id] = max($newest[(int) $group->flow_id] ?? 0, (int) $group->newest);
            }
        }

        $runs = TriggerResource::runsOf(array_values($newest))->keyBy('id');
        $utc = new \DateTimeZone('UTC');

        return array_map(fn (Run $run) => TriggerResource::lastRun($run, $utc), array_filter(array_map(fn (int $id) => $runs->get($id), $newest)));
    }
}
