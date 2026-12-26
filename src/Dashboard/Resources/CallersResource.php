<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Support\Collection;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Versions\Pins;
use NeuroMomentum\Plexus\Versions\VersionState;

/** Who calls a flow, as the dashboard says it: the active and the passed versions of other flows. A read. */
final class CallersResource
{
    public function __construct(private readonly Pins $pins) {}

    /**
     * The callers of the flow, counted, and the first of them with the number of the version each calls: null where that
     * version is no longer stored.
     *
     * @param  Collection<int, Version>  $versions  every version of the flow
     * @return array{versions: int, flows: int, shown: list<array{flow: array{slug: string, name: string}, number: int, state: string, calls: ?int}>, more: int}
     */
    public function of(Flow $flow, Collection $versions): array
    {
        $callers = $this->pins->callers($flow);
        $numbers = $versions->pluck('number', 'hash');
        $shown = $callers->take(Pins::SHOWN);

        return [
            'versions' => $callers->count(),
            'flows' => $callers->unique('flow_id')->count(),
            'shown' => $shown->map(fn (Version $caller) => [
                'flow' => ['slug' => $caller->flow->slug, 'name' => $caller->flow->name],
                'number' => $caller->number,
                'state' => $caller->state,
                'calls' => $numbers[Pins::hash($caller, $flow->slug)] ?? null,
            ])->values()->all(),
            'more' => $callers->count() - $shown->count(),
        ];
    }

    /**
     * The callers that go on calling another version of the flow than $version, now active: how many by their state, and
     * whether one of them calls a version of a higher number. The numbers are asked only where there is such a caller.
     *
     * @return array{active: int, passed: int, later: bool}
     */
    public function besides(Flow $flow, Version $version): array
    {
        $callers = $this->pins->callers($flow);
        $called = $callers->map(fn (Version $caller) => Pins::hash($caller, $flow->slug))->reject(fn (string $hash) => $hash === $version->hash);
        $callers = $callers->intersectByKeys($called);

        return [
            'active' => $callers->where('state', VersionState::ACTIVE)->count(),
            'passed' => $callers->where('state', VersionState::PASSED)->count(),
            'later' => $called->isNotEmpty() && $flow->versions()->whereIn('hash', $called->unique()->values())->where('number', '>', $version->number)->exists(),
        ];
    }
}
