<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\Actor;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Dashboard\Resources\RunResource;
use NeuroMomentum\Plexus\Dashboard\Resources\WaitResource;
use NeuroMomentum\Plexus\Exceptions\WaitAnswered;
use NeuroMomentum\Plexus\Http\AddressId;
use NeuroMomentum\Plexus\Http\ListParameters;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Runs\WaitKind;

/** What waits, for the dashboard, and the two writes that end a wait: an answer and a stop. */
class WaitsController
{
    public const NO_NAME = 'Your name could not be read, so the answer cannot be recorded.';

    public const NO_NAME_TO_STOP = 'Your name could not be read, so the stop cannot be recorded.';

    private const PER_PAGE = 50;

    /**
     * The open waits, soonest limit first, and the newest of them by id, so a page that reads the list again can tell a
     * new wait that sits past its first page. A database the waits' migration has not reached holds none.
     */
    public function index(Request $request, WaitResource $resource): JsonResponse
    {
        $query = Wait::query()->whereNull('answer');
        $page = 1;

        $refused = ListParameters::walk($request, ['flow', 'kind', 'page'], function (string $name, string $value) use ($query, &$page) {
            return $this->apply($query, $name, $value, $page);
        });
        if ($refused !== null) {
            return response()->json(['message' => $this->sentence($refused)], 422);
        }

        $can = ['approve' => Abilities::allows($request, 'approvePlexus')];
        if (! Wait::migrated()) {
            return response()->json(['waits' => [], 'page' => 1, 'pages' => 1, 'total' => 0, 'newest' => null, 'can' => $can]);
        }

        $total = (clone $query)->count();
        $newest = (clone $query)->orderByDesc('id')->first(WaitResource::COLUMNS);
        $waits = $query->orderBy('due_at')->orderBy('id')->forPage($page, self::PER_PAGE)->get(WaitResource::COLUMNS);

        // The newest is loaded with the page, so it costs its own query alone.
        $sequences = $waits->pluck('step')->push($newest?->step)->filter(fn ($step) => $step !== null)->unique()->values()->all();
        $read = (new Collection($newest === null ? $waits->all() : [...$waits->all(), $newest]))->load([
            'flow:id,slug,name',
            'run:id,version_id',
            'run.version:id,graph',
            'run.steps' => fn ($steps) => $steps->whereIn('sequence', $sequences)->select(['id', 'run_id', 'sequence', 'started_at']),
        ]);
        $runs = $resource->runs($read);

        return response()->json([
            'waits' => $waits->map(fn (Wait $wait) => $resource->listed($wait, $runs))->all(),
            'page' => $page,
            'pages' => max(1, intdiv($total + self::PER_PAGE - 1, self::PER_PAGE)),
            'total' => $total,
            'newest' => $newest === null ? null : $resource->listed($newest, $runs),
            'can' => $can,
        ]);
    }

    /** Answers a wait yes or no as the reader; the run is answered as its page reads it. */
    public function answer(Request $request, string $id, Plexus $plexus, RunResource $resource): JsonResponse
    {
        $wait = Wait::migrated() && AddressId::reads($id) ? Wait::query()->useWritePdo()->find((int) $id) : null;
        if ($wait === null) {
            return $this->missing();
        }

        $body = JsonBody::object($request);
        if ($body instanceof JsonResponse) {
            return $body;
        }
        if (! in_array($body['answer'] ?? null, ['yes', 'no'], true)) {
            return response()->json(['message' => 'answer must be yes or no.'], 422);
        }
        if (isset($body['note']) && ! is_string($body['note'])) {
            return response()->json(['message' => 'note must be text.'], 422);
        }

        $yes = $body['answer'] === 'yes';
        $note = $body['note'] ?? null;
        if (($why = Wait::whyNotAnswered($yes, $note)) !== null) {
            return response()->json(['message' => $why], 422);
        }
        $by = Actor::of($request);
        if ($by === null) {
            return response()->json(['message' => self::NO_NAME], 409);
        }

        return $this->written($resource, fn () => $plexus->answer($wait, $yes, $by, $note));
    }

    /**
     * Stops a run that waits as the reader; its body, when one is sent, may hold a note and the wait the stop is meant
     * for.
     */
    public function stop(Request $request, string $id, Plexus $plexus, RunResource $resource): JsonResponse
    {
        $run = AddressId::reads($id) ? Run::query()->useWritePdo()->find((int) $id) : null;
        if ($run === null) {
            return $this->missing();
        }

        $body = [];
        if ($request->getContent() !== '') {
            $body = JsonBody::object($request);
            if ($body instanceof JsonResponse) {
                return $body;
            }
        }
        if (isset($body['note']) && ! is_string($body['note'])) {
            return response()->json(['message' => 'note must be text.'], 422);
        }

        $note = $body['note'] ?? null;
        if (($why = Wait::whyNotKept($note)) !== null) {
            return response()->json(['message' => $why], 422);
        }
        $named = null;
        if (array_key_exists('wait', $body)) {
            if (! is_int($body['wait'])) {
                return response()->json(['message' => "wait must be a wait's id."], 422);
            }
            $named = Wait::migrated() ? Wait::query()->useWritePdo()->where('run_id', $run->getKey())->find($body['wait']) : null;
            if ($named === null) {
                return $this->missing();
            }
        }
        $by = Actor::of($request);
        if ($by === null) {
            return response()->json(['message' => self::NO_NAME_TO_STOP], 409);
        }

        return $this->written($resource, function () use ($plexus, $run, $by, $note, $named) {
            if ($named !== null && Wait::query()->useWritePdo()->where('run_id', $run->getKey())->where('id', '>', $named->getKey())->exists()) {
                throw WaitAnswered::of(Wait::query()->useWritePdo()->find($named->getKey()) ?? $named);
            }

            return $plexus->stop($run, $by, $note);
        });
    }

    /**
     * The run a write answers, read again as its page reads it, or the 409 of a write refused: another got to the wait
     * first, or the run or the wait takes no such write.
     *
     * @param  \Closure(): Run  $write
     */
    private function written(RunResource $resource, \Closure $write): JsonResponse
    {
        try {
            $run = $write();
        } catch (WaitAnswered $answered) {
            return response()->json([
                'message' => $answered->getMessage(),
                'answer' => $answered->answer,
                'by' => $answered->by,
                'at' => EvaluationResource::date($answered->at),
            ], 409);
        } catch (\InvalidArgumentException $refused) {
            return response()->json(['message' => $refused->getMessage()], 409);
        }

        $read = Run::query()->useWritePdo()->with(['flow', 'version', 'steps'])->findOrFail($run->getKey());

        return response()->json(['run' => $resource->detail($read), 'can' => ['approve' => true]]);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }

    /**
     * Narrows the query by one parameter, or changes the page; false when its value is not allowed.
     *
     * @param  Builder<Wait>  $query
     */
    private function apply(Builder $query, string $name, string $value, int &$page): bool
    {
        switch ($name) {
            case 'flow':
                $query->whereIn('flow_id', Flow::query()->where('slug', $value)->select('id'));

                return true;
            case 'kind':
                $allowed = in_array($value, [WaitKind::PERSON, WaitKind::TIME, WaitKind::RUN], true);
                $allowed && $query->where('kind', $value);

                return $allowed;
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
            'kind' => 'kind must be person, time or run.',
            default => (string) ListParameters::sentence('page'),
        };
    }
}
