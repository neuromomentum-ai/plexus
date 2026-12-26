<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\NamedFlows;
use NeuroMomentum\Plexus\Triggers\Trigger;
use NeuroMomentum\Plexus\Versions\Pins;
use NeuroMomentum\Plexus\Versions\Reach;

/** The flows a version calls, a row for each of its sub-flow nodes, in the order of the nodes. */
final class CallsResource
{
    public function __construct(
        private readonly Pins $pins,
        private readonly Reach $reach,
        private readonly Registry $registry,
    ) {}

    /**
     * The calls of a stored version: `version` is the one pinned, null where it is no longer stored. Nothing is read
     * where it calls none, nor for what Pins::know() has read.
     *
     * @param  bool  $takes  whether each row says what `version` takes
     * @return list<array<string, mixed>>
     */
    public function of(Version $version, bool $takes = false): array
    {
        $calls = Pins::calls($version->graph);
        if ($calls === []) {
            return [];
        }
        $pins = Pins::of($version);
        $pinned = $this->pins->stored($pins);
        $flows = $this->pins->flows(array_column($calls, 'flow'));
        $taken = $takes ? $this->taken($pinned) : [];

        return array_map(function (array $call) use ($pins, $pinned, $flows, $takes, $taken) {
            $slug = (string) $call['flow'];

            return self::row($call, $flows[$slug] ?? null, $pinned[$slug] ?? null, $pins[$slug] ?? null) + ($takes ? ['takes' => $taken[$slug] ?? null] : []);
        }, $calls);
    }

    /**
     * The calls an evaluation of this version would play, each with the number of the version pinned; a node whose version
     * is no longer stored is left out.
     *
     * @return list<array{node: string, flow: array{slug: string, name: string}, version: int}>
     */
    public function played(Version $version): array
    {
        $stored = array_filter($this->of($version), fn (array $call) => $call['version'] !== null);

        return array_map(fn (array $call) => ['node' => $call['node'], 'flow' => $call['flow'], 'version' => $call['version']['number']], array_values($stored));
    }

    /**
     * The calls of a graph that is not stored: `version` is the one a save would pin, null where none can be called.
     *
     * @param  array<string, array{version: ?Version, problems: list<string>}>  $judged  as Version::subflowsJudged() answers it
     * @return list<array<string, mixed>>
     */
    public function drafted(mixed $graph, array $judged): array
    {
        $calls = Pins::calls($graph);
        $flows = $this->pins->flows(array_column($calls, 'flow'));
        $versions = array_filter(array_map(fn (array $call) => $call['version'], $judged));
        $taken = $this->taken($versions);

        return array_map(fn (array $call) => self::row($call, $flows[(string) $call['flow']] ?? null, $versions[$call['node']] ?? null, null)
            + ['takes' => $taken[$call['node']] ?? null], $calls);
    }

    /**
     * The approval nodes of the versions $version calls, at any depth, each with its flow.
     *
     * @return list<array{node: string, flow: array{slug: string, name: string}}>
     */
    public function approvals(Version $version): array
    {
        $approvals = $this->reach->of($version)->approvals;
        $flows = $this->pins->flows(array_column($approvals, 'flow'));

        return array_map(fn (array $approval) => [
            'node' => $approval['node'],
            'flow' => ['slug' => $approval['flow'], 'name' => $flows[$approval['flow']]['name']],
        ], $approvals);
    }

    /**
     * What each of these versions takes, by the same keys. What the flows return whose ends start them is read together.
     *
     * @param  array<string, Version>  $versions
     * @return array<string, array<string, mixed>> as InputFields::taken() answers each
     */
    private function taken(array $versions): array
    {
        $ends = [];
        foreach ($versions as $version) {
            $trigger = Trigger::of($version);
            if ($trigger?->kind === StartedBy::FLOW && $trigger->paths !== []) {
                $ends[] = $trigger->source;
            }
        }
        app(NamedFlows::class)->knowReturned($ends, $this->registry);

        return array_map(fn (Version $version) => InputFields::taken($version, $this->registry), $versions);
    }

    /**
     * @param  array{node: string, flow: ?string, input: mixed}  $call
     * @param  ?array{id: int, name: string, active: ?array{number: int, hash: string}}  $flow  null where none has the slug
     * @param  ?string  $pin  the hash a stored version pins
     * @return array{node: string, flow: ?array{slug: string, name: string}, version: ?array{number: int, hash: string}, active: ?array{number: int, hash: string}, behind: bool}
     */
    private static function row(array $call, ?array $flow, ?Version $version, ?string $pin): array
    {
        $active = $flow['active'] ?? null;

        return [
            'node' => $call['node'],
            'flow' => $flow === null ? null : ['slug' => $call['flow'], 'name' => $flow['name']],
            'version' => $version === null ? null : ['number' => $version->number, 'hash' => $version->hash],
            'active' => $active,
            'behind' => $pin !== null && $active !== null && $active['hash'] !== $pin,
        ];
    }
}
