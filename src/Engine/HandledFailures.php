<?php

namespace NeuroMomentum\Plexus\Engine;

/**
 * The states of the failures a run handled, as a later state holds them under `handled`: the last one whole, and under
 * its `earlier` each one before it, oldest first, as what differs from the one after it.
 */
final class HandledFailures
{
    /** What is held of a state besides its data and its route. */
    private const array PLACE = ['place', 'node_id', 'from_step', 'wait_id', 'failed_steps'];

    /**
     * The state of a step whose failure was handled, over those that $state holds from before it.
     *
     * @param  array<string, mixed>  $state
     * @param  int  $failedSteps  the run's failed steps before this one
     * @return array<string, mixed>
     */
    public static function with(#[\SensitiveParameter] array $state, int $failedSteps): array
    {
        $held = self::placeOf(['failed_steps' => $failedSteps] + $state)
            + ['data' => $state['data'], 'route' => $state['route']];
        $before = $state['handled'] ?? null;
        if ($before === null) {
            return $held;
        }

        return $held + ['earlier' => [...$before['earlier'] ?? [], self::difference($before, $held)]];
    }

    /**
     * The state to go on from at the last handled failure, which holds those before it; null where there is none.
     *
     * @param  array<string, mixed>|null  $handled
     * @return array<string, mixed>|null
     */
    public static function last(#[\SensitiveParameter] ?array $handled): ?array
    {
        if ($handled === null) {
            return null;
        }

        $earlier = $handled['earlier'] ?? [];
        unset($handled['earlier']);
        if ($earlier === []) {
            return $handled;
        }

        $before = self::restored(array_pop($earlier), $handled);

        return $handled + ['handled' => $before + ($earlier === [] ? [] : ['earlier' => $earlier])];
    }

    /** What $state differs by from $later. A route only grows, so a state's own is its first steps. */
    private static function difference(#[\SensitiveParameter] array $state, #[\SensitiveParameter] array $later): array
    {
        $data = self::changed($state['data'], $later['data']);
        if (isset($data['was'][Loops::KEY])) {
            $data['was'][Loops::KEY] = Loops::shortened($data['was'][Loops::KEY], $later['data'][Loops::KEY]);
        }
        foreach ($data['was'] as $key => $value) {
            if (self::isByNode($key, $value) && self::isByNode($key, $later['data'][$key] ?? null)) {
                $data['by_node'][$key] = self::changed($value, $later['data'][$key]);
                unset($data['was'][$key]);
            }
        }

        return self::placeOf($state) + ['route' => count($state['route']), 'data' => $data];
    }

    /**
     * Whether a key of the data holds an entry for each node, as `nodes` and `asked` do, so that only the entries that
     * differ are held. `last` is one node's output, the loops' state is held by Loops, and a list has an order to keep.
     */
    private static function isByNode(int|string $key, #[\SensitiveParameter] mixed $value): bool
    {
        return ! in_array($key, ['last', Loops::KEY], true) && is_array($value) && ! array_is_list($value);
    }

    /** The state that $difference was taken of, from the state after it. */
    private static function restored(
        #[\SensitiveParameter] array $difference,
        #[\SensitiveParameter] array $later,
    ): array {
        $data = self::changedBack($difference['data'], $later['data']);
        foreach ($difference['data']['by_node'] ?? [] as $key => $changed) {
            $data[$key] = self::changedBack($changed, $later['data'][$key]);
        }
        if (isset($difference['data']['was'][Loops::KEY])) {
            $data[Loops::KEY] = Loops::lengthened($data[Loops::KEY], $later['data'][Loops::KEY]);
        }

        return self::placeOf($difference)
            + ['data' => $data, 'route' => array_slice($later['route'], 0, $difference['route'])];
    }

    private static function placeOf(#[\SensitiveParameter] array $state): array
    {
        return array_intersect_key($state, array_flip(self::PLACE));
    }

    /**
     * The entries of $before that $after lacks or changed, and the keys $after added.
     *
     * @return array{was: array<string, mixed>, not: list<string>}
     */
    private static function changed(#[\SensitiveParameter] array $before, #[\SensitiveParameter] array $after): array
    {
        $differs = function (mixed $value, int|string $key) use ($after): bool {
            return ! array_key_exists($key, $after) || $after[$key] !== $value;
        };

        return [
            'was' => array_filter($before, $differs, ARRAY_FILTER_USE_BOTH),
            'not' => array_keys(array_diff_key($after, $before)),
        ];
    }

    /** What changed() was given as $before. */
    private static function changedBack(
        #[\SensitiveParameter] array $changed,
        #[\SensitiveParameter] array $after,
    ): array {
        return array_replace(array_diff_key($after, array_flip($changed['not'])), $changed['was']);
    }
}
