<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\Resources\ChainResource;
use NeuroMomentum\Plexus\Dashboard\Resources\RunResource;
use NeuroMomentum\Plexus\Dashboard\Resources\WaitResource;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Http\ListParameters;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\WaitKind;

/** The runs and a run's steps, for the dashboard: a read, which writes nothing. */
class RunsController
{
    private const PER_PAGE = 50;

    public function index(Request $request, RunResource $resource, WaitResource $waits): JsonResponse
    {
        $query = Run::query();
        $page = 1;

        $refused = ListParameters::walk($request, ['flow', 'version', 'status', 'triggered_by', 'thread', 'evaluation', 'chain', 'from', 'to', 'page'], function (string $name, string $value) use ($query, &$page) {
            return $this->apply($query, $name, $value, $page);
        });
        if ($refused !== null) {
            return response()->json(['message' => $this->sentence($refused)], 422);
        }

        $total = (clone $query)->count();
        $runs = $query
            ->select(['id', 'flow_id', 'version_id', 'status', 'failure', 'triggered_by', 'started_at', 'duration_ms', 'cost_usd', 'input', 'output'])
            ->with(['flow:id,slug,name', 'version:id,number,hash'])
            ->withCalledModel()
            ->orderByDesc('id')
            ->forPage($page, self::PER_PAGE)
            ->get();

        $latest = $this->latestWaits($runs);
        $called = $waits->runs($latest);

        return response()->json([
            'runs' => $runs->map(fn (Run $run) => $resource->summary($run, $latest->get($run->getKey()), $called))->all(),
            'page' => $page,
            'pages' => max(1, intdiv($total + self::PER_PAGE - 1, self::PER_PAGE)),
            'total' => $total,
        ]);
    }

    public function show(Request $request, string $id, RunResource $resource, ChainResource $chains): JsonResponse
    {
        $run = AddressId::reads($id)
            ? Run::query()->with(['flow', 'version', 'steps'])->find((int) $id)
            : null;

        return $run === null
            ? response()->json(['message' => 'Not found.'], 404)
            : response()->json([
                'run' => $resource->detail($run),
                'can' => ['approve' => Abilities::allows($request, 'approvePlexus')],
                'chain' => $chains->of($run),
            ]);
    }

    /**
     * The latest wait of each waiting run of the page, by run id, in one query; those runs get their versions' graphs
     * in another, and `shown` is read, in one more, of the waits for a run alone. Nothing is read when the page holds no
     * waiting run, or the waits' migration has not run.
     *
     * @param  Collection<int, Run>  $runs
     * @return Collection<int, Wait>
     */
    private function latestWaits(Collection $runs): Collection
    {
        $waiting = $runs->where('status', RunStatus::WAITING);
        if ($waiting->isEmpty() || ! Wait::migrated()) {
            return new Collection;
        }

        // The graph says how many rounds an approval allows.
        $waiting->load('version:id,number,hash,graph');

        $latest = Wait::query()
            ->whereIn('run_id', $waiting->modelKeys())
            ->orderBy('id')
            ->get(['id', 'run_id', 'node_id', 'kind', 'round', 'due_at', 'answer', 'answered_at', 'resumed_at'])
            ->keyBy('run_id');

        $forARun = $latest->where('kind', WaitKind::RUN);
        if ($forARun->isNotEmpty()) {
            // A run's id there; the text a person is shown may be long.
            $shown = Wait::query()->whereKey($forARun->modelKeys())->pluck('shown', 'id');
            $forARun->each(fn (Wait $wait) => $wait->setAttribute('shown', $shown->get($wait->getKey())));
        }

        return $latest;
    }

    /**
     * Narrows the query by one parameter, or changes the page; false when its value is not allowed.
     *
     * @param  Builder<Run>  $query
     */
    private function apply(Builder $query, string $name, string $value, int &$page): bool
    {
        switch ($name) {
            case 'flow':
                $query->whereIn('flow_id', Flow::query()->where('slug', $value)->select('id'));

                return true;
            case 'version':
                if (! ctype_digit($value)) {
                    return false;
                }
                // A number longer than any id is no run's version: it matches nothing, and is not sent to the database.
                strlen(ltrim($value, '0')) > 18 ? $query->whereRaw('1 = 0') : $query->where('version_id', (int) $value);

                return true;
            case 'thread':
                // The column is a uuid: on PostgreSQL a value that is none is an error, not a miss.
                Str::isUuid($value) ? $query->where('thread_id', $value) : $query->whereRaw('1 = 0');

                return true;
            case 'evaluation':
                if (! ctype_digit($value)) {
                    return false;
                }
                // The id is an integer in the stored JSON, but a host's own writer may have stored it as text.
                $id = ltrim($value, '0');
                strlen($id) > 18 || $id === '' ? $query->whereRaw('1 = 0') : $query->whereHas('thread', fn (Builder $thread) => $thread->where(fn (Builder $meta) => $meta
                    ->where('meta->evaluation', (int) $id)
                    ->orWhere('meta->evaluation', $id)));

                return true;
            case 'chain':
                $id = ltrim($value, '0');
                if (! ctype_digit($value) || $id === '') {
                    return false;
                }
                // The run that began it and those that hold its id; before the migration no run holds one.
                match (true) {
                    strlen($id) > 18 => $query->whereRaw('1 = 0'),
                    Listener::migrated() => $query->ofChain((int) $id),
                    default => $query->whereKey((int) $id),
                };

                return true;
            case 'status':
                $allowed = in_array($value, [...RunStatus::ALL, 'expired', 'unwell'], true);
                if ($allowed) {
                    // A row closed as expired is `failed` too; `expired` finds it with the waiting ones past their minutes.
                    match ($value) {
                        RunStatus::QUEUED => $query->inQueue(),
                        'expired' => $query->where(fn (Builder $expired) => $expired
                            ->where(fn (Builder $closed) => $closed->where('status', RunStatus::FAILED)->where('failure', RunFailure::EXPIRED))
                            ->orWhere(fn (Builder $waited) => $waited->expired())),
                        'unwell' => $query->unwell(),
                        default => $query->where('status', $value),
                    };
                }

                return $allowed;
            case 'triggered_by':
                $allowed = in_array($value, [...StartedBy::ALL, 'unattended'], true);
                $allowed && ($value === 'unattended' ? $query->unattended() : $query->where('triggered_by', $value));

                return $allowed;
            case 'from':
            case 'to':
                $day = ListParameters::day($value);
                if ($day === null) {
                    return false;
                }
                // The day is UTC; the stored time is in the application's zone.
                $query->where('started_at', $name === 'from' ? '>=' : '<=', ListParameters::edge($day, $name === 'from'));

                return true;
            default:
                $number = ListParameters::page($value);
                $number !== null && $page = $number;

                return $number !== null;
        }
    }

    private function sentence(string $name): string
    {
        return match ($name) {
            'flow' => 'flow must be a slug.',
            'evaluation' => 'evaluation must be a whole number.',
            'chain' => 'chain must be a whole number.',
            'thread' => 'thread must be a thread id.',
            'status' => 'status must be queued, running, waiting, done, failed, refused, expired or unwell.',
            'triggered_by' => 'triggered_by must be manual, chat, evaluation, schedule, webhook, record, event, flow, subflow, mail or unattended.',
            'from', 'to', 'page' => ListParameters::sentence($name),
            default => 'version must be a whole number.',
        };
    }
}
