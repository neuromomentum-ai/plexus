<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Runs\LoopItems;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/** The item of a loop each step row belongs to, told from the rows. */
class LoopItemsTest extends TestCase
{
    /** `pick_news`, then `each_item` through `summarize` and `translate`, and after it `give_up`. */
    private static function graph(string ...$edges): array
    {
        $wired = [
            'start.out pick_news', 'pick_news.out each_item', 'each_item.each summarize', 'summarize.out translate',
            'translate.out each_item', 'each_item.done give_up', ...$edges,
        ];

        return [
            'nodes' => array_map(fn (string $id) => ['id' => $id, 'type' => self::type($id), 'config' => []], [
                'start', 'pick_news', 'each_item', 'summarize', 'translate', 'give_up',
            ]),
            'edges' => array_map(function (string $edge): array {
                [$from, $port, $to] = explode(' ', str_replace('.', ' ', $edge));

                return ['from' => $from, 'port' => $port, 'to' => $to];
            }, $wired),
        ];
    }

    private static function type(string $id): string
    {
        return $id === 'each_item' ? 'foreach' : 'does';
    }

    /**
     * Step rows numbered from 1, each given as its node, its port, its output and its failure.
     *
     * @param  list<array{0: string, 1?: ?string, 2?: ?array, 3?: ?string}>  $rows
     * @return list<Step>
     */
    private static function rows(array $rows): array
    {
        return array_map(function (int $at, array $row): Step {
            [$node, $port, $output, $failure] = $row + [1 => 'out', 2 => null, 3 => null];

            return (new Step)->forceFill([
                'sequence' => $at + 1, 'node_id' => $node, 'type' => self::type($node), 'port' => $port,
                'output' => $output, 'failure' => $failure,
            ]);
        }, array_keys($rows), $rows);
    }

    /** The row of the loop that starts an item. */
    private static function starts(int $number, int $of): array
    {
        return ['each_item', 'each', ['item' => ['title' => 'News'], 'number' => $number, 'of' => $of]];
    }

    private static function ends(int $skipped = 0): array
    {
        return ['each_item', 'done', ['results' => [], 'skipped' => $skipped]];
    }

    /** The rows of a pass over $of items, the failed step of each of $skipped skipped. */
    private static function pass(int $of, int ...$skipped): array
    {
        $rows = [];
        foreach ($of === 0 ? [] : range(1, $of) as $number) {
            array_push($rows, self::starts($number, $of), ...in_array($number, $skipped, true)
                ? [['summarize', 'error', ['error' => 'no'], 'node']]
                : [['summarize'], ['translate']]);
        }

        return [...$rows, self::ends(count($skipped))];
    }

    /** @return array<int, int> the number of the item of each row that has one, by the row's */
    private static function numbers(array $items): array
    {
        return array_map(fn (array $item) => $item['number'], $items);
    }

    private static function wentOn(int $from, int $after): Halt
    {
        return (new Halt)->forceFill(['from_step' => $from, 'after_step' => $after]);
    }

    // Fails without: the item each row of the loop starts, given to the rows after it until the loop goes on
    public function test_the_rows_of_a_loop_belong_to_its_items_and_the_others_to_none(): void
    {
        $steps = self::rows([['start'], ['pick_news'], ...self::pass(12), ['give_up']]);

        $items = LoopItems::of($steps, [], self::graph());

        $this->assertCount(40, $steps);
        $this->assertSame(
            array_combine(range(3, 38), array_merge(...array_map(fn (int $n) => [$n, $n, $n], range(1, 12)))),
            self::numbers($items),
        );
        $this->assertSame(['loop' => 'each_item', 'number' => 12, 'of' => 12], $items[38]);
    }

    // Fails without: the last pass of a loop said alone, with what its last row says was skipped
    public function test_a_loop_passed_twice_has_the_items_of_both_and_says_the_last(): void
    {
        $steps = self::rows([...self::pass(3), ['pick_news'], ...self::pass(2, 1)]);

        $this->assertSame(
            [1 => 1, 1, 1, 2, 2, 2, 3, 3, 3, 12 => 1, 1, 2, 2, 2],
            self::numbers(LoopItems::of($steps, [], self::graph())),
        );
        $this->assertSame(
            ['each_item' => ['number' => 2, 'of' => 2, 'skipped' => 1, 'ended' => true]],
            LoopItems::read($steps, [], self::graph())[1],
        );
    }

    // Fails without: a loop entered again that failed at its own step said nothing of, not as its pass before
    public function test_a_loop_that_fails_as_it_is_entered_again_says_nothing(): void
    {
        $steps = self::rows([...self::pass(2), ['pick_news'], ['each_item', null, null, 'node']]);

        $this->assertSame([], LoopItems::read($steps, [], self::graph())[1]);
    }

    // Fails without: 0 of 0 for a list that was empty, also where the pass before it had items
    #[TestWith([0])]
    #[TestWith([2])]
    public function test_an_empty_list_is_none_of_none(int $before): void
    {
        $steps = self::rows([...self::pass($before), ...self::pass(0)]);

        $this->assertSame(
            ['number' => 0, 'of' => 0, 'skipped' => 0, 'ended' => true],
            LoopItems::read($steps, [], self::graph())[1]['each_item'],
        );
    }

    // Fails without: the item of a step that has not left by a port, in a loop that has not ended
    #[TestWith(['node'])]
    #[TestWith([null])]
    public function test_a_run_that_failed_or_waits_in_an_item_stands_at_it(?string $failure): void
    {
        $pass = array_slice(self::pass(12, 2), 0, 17);
        $steps = self::rows([...$pass, self::starts(7, 12), ['summarize', null, null, $failure]]);

        $this->assertSame(
            ['loop' => 'each_item', 'number' => 7, 'of' => 12],
            LoopItems::of($steps, [], self::graph())[19],
        );
        $this->assertSame(
            ['number' => 7, 'of' => 12, 'skipped' => 1, 'ended' => false],
            LoopItems::read($steps, [], self::graph())[1]['each_item'],
        );
    }

    // Fails without: the items open again that were open at the step the run went back to
    public function test_the_rows_played_again_belong_to_the_item_the_run_went_back_to(): void
    {
        $ended = [...self::pass(12, 2), ['give_up', 'fail']];
        $after = count($ended);
        $steps = self::rows([...$ended, ['summarize'], ['translate'], self::starts(3, 12), ['summarize', null]]);

        $items = LoopItems::of($steps, [self::wentOn(5, $after)], self::graph());

        $this->assertSame([2, 2, 3, 3], array_values(array_slice(self::numbers($items), -4)));
        $this->assertSame(
            ['number' => 3, 'of' => 12, 'skipped' => 0, 'ended' => false],
            LoopItems::read($steps, [self::wentOn(5, $after)], self::graph())[1]['each_item'],
        );
    }

    // Fails without: the loops told as at the step the run went back to also where a limit let it play none again
    public function test_a_run_sent_on_that_played_nothing_yet_stands_in_the_item_it_went_back_to(): void
    {
        $ended = [...self::pass(3, 1), ['give_up', 'fail']];
        $loops = LoopItems::read(self::rows($ended), [self::wentOn(2, count($ended))], self::graph())[1];

        $this->assertSame(
            ['loop' => 'each_item', 'number' => 1, 'of' => 3],
            LoopItems::next('summarize', $loops, self::graph()),
        );
    }

    // Fails without: no item where the loop's row says none that can be read, the one before it included
    #[TestWith([null])]
    #[TestWith([['number' => '2', 'of' => 3]])]
    public function test_a_row_of_a_loop_that_cannot_be_read_starts_no_item(?array $output): void
    {
        $steps = self::rows([self::starts(1, 3), ['summarize'], ['each_item', 'each', $output], ['summarize']]);

        $this->assertSame([1 => 1, 2 => 1], self::numbers(LoopItems::of($steps, [], self::graph())));
        $this->assertSame([], LoopItems::read($steps, [], self::graph())[1]);
    }

    // Fails without: the skip told by a failure left by `error` that no edge of the step leads on from
    #[TestWith(['error', 'node', [], true])]
    #[TestWith(['error', 'node', ['summarize.error translate'], false])]
    #[TestWith(['error', null, [], false])]
    #[TestWith([null, 'node', [], false])]
    public function test_a_step_is_skipped_where_its_failure_leads_nowhere(
        ?string $port,
        ?string $failure,
        array $edges,
        bool $skipped,
    ): void {
        [$first, $second] = self::rows([self::starts(1, 1), ['summarize', $port, null, $failure]]);
        $graph = self::graph(...$edges);
        $items = LoopItems::of([$first, $second], [], $graph);

        $this->assertSame($skipped, LoopItems::skipped($second, $items[2], $graph));
        $this->assertFalse(LoopItems::skipped($second, null, $graph));
    }

    // Fails without: the item of a step that has no row yet, in a loop that has not ended alone
    public function test_the_step_a_run_comes_to_next_stands_in_the_item_the_run_is_in(): void
    {
        $graph = self::graph();
        $loops = LoopItems::read(self::rows([self::starts(3, 12), ['summarize']]), [], $graph)[1];
        $ended = LoopItems::read(self::rows(self::pass(3)), [], $graph)[1];

        $this->assertSame(
            ['loop' => 'each_item', 'number' => 3, 'of' => 12],
            LoopItems::next('translate', $loops, $graph),
        );
        $this->assertNull(LoopItems::next('each_item', $loops, $graph));
        $this->assertNull(LoopItems::next('translate', $ended, $graph));
    }
}
