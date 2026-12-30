<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\LoopSteps;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\NodeType;

/**
 * What a run's data holds of its loops: `counted`, how many steps count in its limit, and `places`, each loop it is in
 * by its id: `at`, the items started, `of` how many; `results`; `skipped`, how many items were; `skips`, whether a
 * failed one is; `skip`, while the one in hand is to be; `steps`, the ids of its steps; `list`, where it is kept.
 */
final class Loops
{
    /** The key in a run's data, of a form that no node type of a host's takes for its own. */
    public const string KEY = 'plexus:loops';

    /** What a run's data holds by the node, and a loop's next item is not to find. */
    private const array OF_AN_ITEM = ['nodes', 'visits', 'feedback', 'asked', 'loaded', 'noes', 'waits'];

    /**
     * How many steps count in the limit before $node is played: none where it does not count itself, being a step of
     * a loop or a loop that has begun. $otherwise where the data holds no count.
     */
    public static function counted(#[\SensitiveParameter] array $data, string $node, int $otherwise): int
    {
        return self::isFree($data, $node) ? 0 : $data[self::KEY]['counted'] ?? $otherwise;
    }

    /** Makes $node the one about to run, as the step number $sequence, and counts it where it counts. */
    public static function arrive(RunContext $context, string $node, int $sequence): void
    {
        $context->nodeId = $node;
        $data = $context->all();
        $counted = ($data[self::KEY]['counted'] ?? $sequence - 1) + (self::isFree($data, $node) ? 0 : 1);
        $context->set(self::KEY.'.counted', $counted);
    }

    /**
     * Whether a run goes on past a failure of the node at hand: by its port `error`, or by skipping its item. A failure
     * in the run's last second may be the time's and no fault of the item, which is then left to be gone on from.
     */
    public static function passes(RunContext $context, NodeType $type, array $config): bool
    {
        return FailureSettings::leaves($type, $config)
            || (! $type instanceof FailNode && $context->secondsLeft() !== 0
                && self::skipping($context->all(), $context->nodeId) !== null);
    }

    /**
     * The node a run comes to when it leaves $node by $port: a failure no edge leads on from ends the item of a loop
     * that skips, and an item starts with nothing its loop's steps gave or kept for the one before.
     */
    public static function next(RunContext $context, Graph $graph, string $node, string $port): ?string
    {
        $next = $graph->next($node, $port);
        $loop = $next === null && $port === FailureSettings::PORT ? self::skipping($context->all(), $node) : null;
        if ($loop !== null) {
            $context->set(self::place($loop).'.skip', true);

            return $loop;
        }

        if ($port === ForEachNode::EACH && $context->get(self::place($node)) !== null) {
            $steps = LoopSteps::of($graph->toArray())[$node] ?? [];
            $context->set(self::place($node).'.steps', $steps);
            foreach ($steps as $step) {
                foreach (self::OF_AN_ITEM as $key) {
                    $context->forget("{$key}.{$step}");
                }
            }
        }

        return $next;
    }

    /** Whether the node about to run is a loop that has begun and not ended. */
    public static function isOpen(RunContext $context): bool
    {
        return $context->get(self::place($context->nodeId)) !== null;
    }

    /**
     * Begins the loop at the node about to run, over $of items. `$list` is the list itself, for one that is not there
     * to be read again at the next item.
     *
     * @param  list<mixed>|null  $list
     */
    public static function open(
        RunContext $context,
        int $of,
        bool $skips,
        #[\SensitiveParameter] ?array $list = null,
    ): void {
        $place = ['at' => 0, 'of' => $of, 'results' => [], 'skipped' => 0, 'skips' => $skips];
        $context->set(self::place($context->nodeId), $place + ($list === null ? [] : ['list' => $list]));
    }

    /** Ends the item in hand: counted where it was skipped, else with $gave among the results, null being nothing. */
    public static function closeItem(RunContext $context, #[\SensitiveParameter] mixed $gave): void
    {
        $place = $context->get(self::place($context->nodeId));
        if (isset($place['skip'])) {
            $place['skipped']++;
            unset($place['skip']);
        } elseif ($gave !== null) {
            $place['results'][] = $gave;
        }
        $context->set(self::place($context->nodeId), $place);
    }

    /**
     * Starts the next item and answers its number, counted from 1, and how many there are; null after the last.
     *
     * @return array{number: int, of: int}|null
     */
    public static function nextItem(RunContext $context): ?array
    {
        ['at' => $at, 'of' => $of] = $context->get(self::place($context->nodeId));
        if ($at >= $of) {
            return null;
        }
        $context->set(self::place($context->nodeId).'.at', $at + 1);

        return ['number' => $at + 1, 'of' => $of];
    }

    /** The list open() was given, or null. */
    public static function heldList(RunContext $context): ?array
    {
        return $context->get(self::place($context->nodeId).'.list');
    }

    /**
     * Ends the loop: its place is forgotten, and what its items came to is answered.
     *
     * @return array{results: list<mixed>, skipped: int}
     */
    public static function end(RunContext $context): array
    {
        $place = $context->get(self::place($context->nodeId));
        $context->forget(self::place($context->nodeId));

        return ['results' => $place['results'], 'skipped' => $place['skipped']];
    }

    /**
     * What an earlier state holds under the key, for one that is held beside $later: a loop's `results` as a count
     * where the later ones begin with them, and its `list` as true where it is the same. The place of a loop that has
     * ended or begun anew since stays whole.
     */
    public static function shortened(#[\SensitiveParameter] array $held, #[\SensitiveParameter] array $later): array
    {
        foreach ($held['places'] ?? [] as $loop => $place) {
            $after = $later['places'][$loop] ?? ['results' => []];
            $count = count($place['results']);
            if (array_slice($after['results'], 0, $count) === $place['results']) {
                $held['places'][$loop]['results'] = $count;
            }
            if (isset($place['list']) && $place['list'] === ($after['list'] ?? null)) {
                $held['places'][$loop]['list'] = true;
            }
        }

        return $held;
    }

    /** What shortened() was given as $held. */
    public static function lengthened(#[\SensitiveParameter] array $held, #[\SensitiveParameter] array $later): array
    {
        foreach ($held['places'] ?? [] as $loop => $place) {
            $after = $later['places'][$loop] ?? ['results' => []];
            if (is_int($place['results'])) {
                $held['places'][$loop]['results'] = array_slice($after['results'], 0, $place['results']);
            }
            if (($place['list'] ?? null) === true) {
                $held['places'][$loop]['list'] = $after['list'];
            }
        }

        return $held;
    }

    /** Whether a node is a step of a loop the run is in, or that loop itself. */
    private static function isFree(#[\SensitiveParameter] array $data, string $node): bool
    {
        return isset($data[self::KEY]['places'][$node]) || self::around($data, $node) !== null;
    }

    /** The loop that skips its failed items and has $node as a step, where the run is in one. */
    private static function skipping(#[\SensitiveParameter] array $data, string $node): ?string
    {
        $loop = self::around($data, $node);

        return $loop !== null && $data[self::KEY]['places'][$loop]['skips'] ? $loop : null;
    }

    /** The loop the run is in that has $node as a step. */
    private static function around(#[\SensitiveParameter] array $data, string $node): ?string
    {
        foreach ($data[self::KEY]['places'] ?? [] as $loop => $place) {
            if (in_array($node, $place['steps'] ?? [], true)) {
                return (string) $loop;
            }
        }

        return null;
    }

    /** The path of a loop's place. */
    private static function place(string $loop): string
    {
        return self::KEY.".places.{$loop}";
    }
}
