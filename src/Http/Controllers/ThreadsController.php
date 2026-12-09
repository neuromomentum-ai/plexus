<?php

namespace NeuroMomentum\Plexus\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use NeuroMomentum\Plexus\Dashboard\Resources\ThreadResource;
use NeuroMomentum\Plexus\Http\ListParameters;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Thread;

/** A flow's conversations and one conversation's turns, for the dashboard: a read, which writes nothing. */
class ThreadsController
{
    public function index(Request $request, string $slug, ThreadResource $resource): JsonResponse
    {
        $flow = Flow::bySlug($slug);

        if ($flow === null) {
            return $this->missing();
        }

        $threads = $resource->listed($flow);
        $page = 1;
        $days = [];

        $refused = ListParameters::walk($request, ['key', 'refused', 'from', 'to', 'page'], function (string $name, string $value) use ($resource, $threads, &$page, &$days) {
            return $this->apply($resource, $threads, $name, $value, $page, $days);
        });
        if ($refused !== null) {
            return response()->json(['message' => $this->sentence($refused)], 422);
        }

        // The days bound the last turn, which only the timed query reads; with none, the count reads no time.
        $query = $resource->timed($threads);
        foreach ($days as $name => $day) {
            $resource->bound($query, $day, $name === 'from');
        }
        $total = ($days === [] ? $threads : $query)->count();

        return response()->json([
            'flow' => ['slug' => $flow->slug, 'name' => $flow->name],
            'threads' => $resource->rows($query, $page),
            'page' => $page,
            'pages' => max(1, intdiv($total + ThreadResource::PER_PAGE - 1, ThreadResource::PER_PAGE)),
            'total' => $total,
        ]);
    }

    public function show(Request $request, string $id, ThreadResource $resource): JsonResponse
    {
        $before = $request->query('before');
        $thread = Str::isUuid($id) ? $resource->counted($resource->timed(Thread::query()->whereKey($id)))->first() : null;
        $flow = $thread?->flow;

        if ($thread === null || $flow === null) {
            return $this->missing();
        }

        $answer = null;
        if ($before === null || $before === '' || (is_string($before) && preg_match('/^(run|entry):[1-9]\d{0,17}$/', $before) === 1)) {
            $answer = $resource->detail($thread, $flow, is_string($before) && $before !== '' ? $before : null);
        }

        return $answer === null
            ? response()->json(['message' => 'before must be the key of a turn of this conversation.'], 422)
            : response()->json($answer);
    }

    /**
     * Narrows the listing by one parameter, keeps a day for the last turn, or changes the page; false when its value
     * is not allowed.
     *
     * @param  Builder<Thread>  $query
     * @param  array<string, CarbonImmutable>  $days
     */
    private function apply(ThreadResource $resource, $query, string $name, string $value, int &$page, array &$days): bool
    {
        switch ($name) {
            case 'key':
                $query->where('plexus_threads.thread_key', $value);

                return true;
            case 'refused':
                if ($value !== '1') {
                    return false;
                }
                $resource->refusedOnly($query);

                return true;
            case 'from':
            case 'to':
                $day = ListParameters::day($value);
                if ($day === null) {
                    return false;
                }
                $days[$name] = $day;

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
            'key' => 'key must be text.',
            'refused' => 'refused must be 1.',
            default => ListParameters::sentence($name),
        };
    }

    private function missing(): JsonResponse
    {
        return response()->json(['message' => 'Not found.'], 404);
    }
}
