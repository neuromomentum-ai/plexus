<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\Loops;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The visits of a loop step, one after another, on a context made by hand. */
class ForEachRunTest extends TestCase
{
    private const array CONFIG = ['list' => 'input.stories', 'gives' => 'nodes.translate.text'];

    private function context(mixed $stories): RunContext
    {
        $context = new RunContext(['stories' => $stories]);
        $context->nodeId = 'each_item';

        return $context;
    }

    /** One visit, its output put among the run's as the runner puts it. */
    private function visit(RunContext $context, array $config = self::CONFIG): Outcome
    {
        $outcome = $this->app->make(Registry::class)->nodeType(ForEachNode::TYPE)->run($config, $context);
        $context->put('each_item', $outcome->output);

        return $outcome;
    }

    /** What an item of the list gives by the step `translate`. */
    private function gives(RunContext $context, ?string $text): void
    {
        $context->put('translate', ['text' => $text]);
    }

    /** The message a first visit is refused with. */
    private function refusal(RunContext $context, array $config = self::CONFIG): ?string
    {
        try {
            $this->visit($context, $config);
        } catch (\RuntimeException $error) {
            return $error->getMessage();
        }

        return null;
    }

    // Fails without: a visit that starts the next item whole, whatever its type, and leaves by done after the last
    public function test_each_visit_gives_the_next_item_and_the_one_after_the_last_ends_the_loop(): void
    {
        $context = $this->context(['One', 2, ['title' => 'Three']]);
        $visits = [];
        for ($i = 0; $i < 4; $i++) {
            $outcome = $this->visit($context, ['list' => 'input.stories']);
            $visits[] = [$outcome->port, $outcome->output];
        }

        // With nothing chosen in "Each item gives" there are no results.
        $this->assertSame([
            ['each', ['item' => 'One', 'number' => 1, 'of' => 3]],
            ['each', ['item' => 2, 'number' => 2, 'of' => 3]],
            ['each', ['item' => ['title' => 'Three'], 'number' => 3, 'of' => 3]],
            ['done', ['skipped' => 0]],
        ], $visits);
        $this->assertSame([], $context->taken());
    }

    // Fails without: the value at the path of `gives` taken at the next visit, and nothing taken where none is there
    public function test_what_an_item_gave_is_collected_at_the_next_visit(): void
    {
        $context = $this->context(['a', 'b', 'c', 'd']);
        // Of the item before the loop's first there is nothing to collect.
        $this->gives($context, 'before');
        $this->visit($context);
        $this->gives($context, 'A');
        $this->visit($context);
        $context->forget('nodes.translate');
        $this->visit($context);
        $this->gives($context, null);
        $this->visit($context);
        $this->gives($context, 'D');

        $this->assertSame(['results' => ['A', 'D'], 'skipped' => 0], $this->visit($context)->output);
    }

    // Fails without: an item marked as skipped counted, with nothing collected for it, and the mark gone after it
    public function test_a_skipped_item_is_counted_and_gives_nothing(): void
    {
        $context = $this->context(['a', 'b']);
        $this->visit($context);
        $this->gives($context, 'A');
        $context->set(Loops::KEY.'.places.each_item.skip', true);
        $this->visit($context);
        $this->gives($context, 'B');

        $this->assertSame(['results' => ['B'], 'skipped' => 1], $this->visit($context)->output);
    }

    // Fails without: a loop over nothing ended at its first visit
    public function test_an_empty_list_leaves_by_done_at_once(): void
    {
        $outcome = $this->visit($this->context([]));

        $this->assertSame(['done', ['results' => [], 'skipped' => 0]], [$outcome->port, $outcome->output]);
    }

    /** @return array<string, array{0: int, 1: array<string, mixed>, 2: ?string}> */
    public static function lengths(): array
    {
        return [
            'as many as usual' => [20, [], null],
            'one more than usual' => [21, [], 'The list has 21 items, more than the step\'s limit of 20.'],
            'one more than the form says' => [
                4, ['at_most' => 3], 'The list has 4 items, more than the step\'s limit of 3.',
            ],
            'more than usual, as the form says' => [100, ['at_most' => 100], null],
            'a limit a hand wrote' => [21, ['at_most' => '50'], 'The list has 21 items, more than the step\'s limit of 20.'],
        ];
    }

    // Fails without: the number of items held against the step's limit before the loop begins
    #[DataProvider('lengths')]
    public function test_a_list_longer_than_the_limit_is_refused(int $items, array $config, ?string $refusal): void
    {
        $context = $this->context(range(1, $items));

        $this->assertSame($refusal, $this->refusal($context, $config + self::CONFIG));
        $this->assertSame($refusal === null, $context->get(Loops::KEY.'.places.each_item') !== null);
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    public static function noLists(): array
    {
        return [
            'a text' => ['One', 'input.stories'],
            'a map' => [['title' => 'One'], 'input.stories'],
            'nothing' => [[], 'input.gone'],
            'a path that is no text' => [[], ['input.stories']],
        ];
    }

    // Fails without: the question whether the value at the path is a list
    #[DataProvider('noLists')]
    public function test_a_value_that_is_no_list_is_refused(mixed $value, mixed $path): void
    {
        $refusal = $this->refusal($this->context($value), ['list' => $path]);

        $this->assertSame('The value chosen as the list is no list.', $refusal);
    }

    // Fails without: the place forgotten as the loop ends, so that a cycle back to it begins with the first item
    public function test_a_loop_visited_after_its_end_begins_again(): void
    {
        $context = $this->context(['a']);
        $this->visit($context);
        $this->visit($context);

        $this->assertSame(1, $this->visit($context)->output['number']);
    }

    // Fails without: a list read from the step before held, since the loop's own steps write over `last`
    public function test_a_list_of_the_step_before_is_the_same_at_every_item(): void
    {
        $context = $this->context([]);
        $context->put('pick', ['stories' => ['a', 'b', 'c']]);
        $items = [];
        while (($outcome = $this->visit($context, ['list' => 'last.stories']))->port === 'each') {
            $items[] = $outcome->output['item'];
            $context->put('translate', ['stories' => ['of the loop']]);
        }

        $this->assertSame(['a', 'b', 'c'], $items);
    }
}
