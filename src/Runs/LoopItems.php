<?php

namespace NeuroMomentum\Plexus\Runs;

use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\LoopSteps;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\ForEachNode;

/**
 * Which item of a loop each step row of a run belongs to, told from the rows alone. The rows are the run's in their
 * order, read with no less than Step::STANDING_COLUMNS, `output` being needed of a loop's own rows alone, and the kept
 * states those Halt::goneOn() answers.
 *
 * @phpstan-type Item array{loop: string, number: int, of: int}
 * @phpstan-type Pass array{number: int, of: int, skipped: int, ended: bool}
 */
final class LoopItems
{
    /**
     * The item of each row that has one, by the row's sequence.
     *
     * @param  iterable<Step>  $steps
     * @param  iterable<Halt>  $halts
     * @return array<int, Item>
     */
    public static function of(iterable $steps, iterable $halts, mixed $graph): array
    {
        return self::read($steps, $halts, $graph)[0];
    }

    /**
     * Whether a step's failure ended its item alone: it left by the port `error`, which no edge leads on from.
     *
     * @param  ?Item  $item  the step's
     */
    public static function skipped(Step $step, ?array $item, mixed $graph): bool
    {
        if ($item === null || $step->failure === null || $step->port !== FailureSettings::PORT) {
            return false;
        }

        return Graph::leadsTo(Graph::storedEdges($graph), $step->node_id, FailureSettings::PORT) === null;
    }

    /**
     * What a page says of the item: the key `item`, left out where there is none.
     *
     * @param  ?Item  $item
     * @return array{item?: Item}
     */
    public static function said(?array $item): array
    {
        return $item === null ? [] : ['item' => $item];
    }

    /**
     * The item in which the run would play $node next, where that is a step of a loop the run is in.
     *
     * @param  array<int|string, Pass>  $loops  as read() answers them
     * @return ?Item
     */
    public static function next(string $node, array $loops, mixed $graph): ?array
    {
        return self::inHand(LoopSteps::loopOf($graph)[$node] ?? null, $loops);
    }

    /**
     * What of() answers, and how far each loop has come in its last pass, by its id: the item in hand, or the last one
     * where it has ended, and how many were skipped. An empty list is 0 of 0.
     *
     * @param  iterable<Step>  $steps
     * @param  iterable<Halt>  $halts
     * @return array{array<int, Item>, array<int|string, Pass>}
     */
    public static function read(iterable $steps, iterable $halts, mixed $graph): array
    {
        $backTo = [];
        foreach ($halts as $halt) {
            if ($halt->from_step !== null) {
                $backTo[$halt->after_step] = $halt->from_step;
            }
        }
        $loopOf = LoopSteps::loopOf($graph);

        $items = [];
        $loops = [];
        // How far the loops had come as each row began.
        $before = [];
        foreach ($steps as $step) {
            $at = (int) $step->sequence;
            $node = $step->node_id;
            $before[$at] = $loops;
            $isLoop = $step->type === ForEachNode::TYPE;
            if ($isLoop) {
                $loops[$node] = self::visited($loops[$node] ?? null, $step);
                $loops = array_filter($loops);
            }

            $starts = $isLoop && $step->port === ForEachNode::EACH;
            $item = self::inHand($isLoop ? ($starts ? $node : null) : $loopOf[$node] ?? null, $loops);
            if ($item !== null) {
                $items[$at] = $item;
            }
            if (self::skipped($step, $item, $graph)) {
                $loops[$item['loop']]['skipped']++;
            }
            // The rows after this one were played with the loops as they stood at the step the run went back to.
            $loops = $before[$backTo[$at] ?? 0] ?? $loops;
        }

        return [$items, $loops];
    }

    /**
     * A loop's pass after its row $step; null where the row does not say where the loop is.
     *
     * @param  ?Pass  $pass
     * @return ?Pass
     */
    private static function visited(?array $pass, Step $step): ?array
    {
        // Under way, or failed: the loop has come no further, and one entered again has not come to its first item.
        if ($step->port === null) {
            return ($pass['ended'] ?? true) ? null : $pass;
        }

        /** @var mixed $output */
        $output = $step->output;
        $pass = $pass === null || $pass['ended'] ? ['number' => 0, 'of' => 0, 'skipped' => 0] : $pass;
        [$number, $of, $skipped] = array_map(
            fn (string $key) => is_array($output) && is_int($output[$key] ?? null) ? $output[$key] : null,
            ['number', 'of', 'skipped'],
        );

        return match (true) {
            $step->port === ForEachNode::DONE => [
                'number' => $pass['number'], 'of' => $pass['of'], 'skipped' => $skipped ?? $pass['skipped'],
                'ended' => true,
            ],
            $step->port === ForEachNode::EACH && $number !== null && $of !== null => [
                'number' => $number, 'of' => $of, 'skipped' => $pass['skipped'], 'ended' => false,
            ],
            default => null,
        };
    }

    /**
     * The item a loop is at; null where it has ended or none is known.
     *
     * @param  array<int|string, Pass>  $loops
     * @return ?Item
     */
    private static function inHand(?string $loop, array $loops): ?array
    {
        $pass = $loop === null ? null : $loops[$loop] ?? null;

        return $pass === null || $pass['ended']
            ? null
            : ['loop' => $loop, 'number' => $pass['number'], 'of' => $pass['of']];
    }
}
