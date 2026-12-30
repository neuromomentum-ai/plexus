<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ForEachNodeTest extends TestCase
{
    private const array SOUND = ['list' => 'nodes.pick_news.structured.stories'];

    private function node(): ForEachNode
    {
        return $this->app->make(Registry::class)->nodeType(ForEachNode::TYPE);
    }

    // Fails without: the type registered with its two ports
    public function test_the_type_leaves_by_each_and_by_done(): void
    {
        $this->assertSame(['each', 'done'], $this->node()->ports([]));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> */
    public static function faults(): array
    {
        $list = 'list must be a path of the run';
        $most = 'at_most must be a whole number from 1 to 100';
        $gives = 'gives must be a path of the run';
        $fails = 'item_fails must be skip or left out';

        return [
            'no list' => [[], ['list has no value chosen']],
            'an empty list' => [['list' => ''], ['list has no value chosen']],
            'a list written out' => [['list' => ['a', 'b']], [$list]],
            'a list between braces' => [['list' => '{{ input.rows }}'], [$list]],
            'a list with a space' => [['list' => 'input.my rows'], [$list]],
            'at most 0' => [self::SOUND + ['at_most' => 0], [$most]],
            'at most 101' => [self::SOUND + ['at_most' => 101], [$most]],
            'at most a text' => [self::SOUND + ['at_most' => '5'], [$most]],
            'at most a fraction' => [self::SOUND + ['at_most' => 2.5], [$most]],
            'gives that is no text' => [self::SOUND + ['gives' => 7], [$gives]],
            'an empty gives' => [self::SOUND + ['gives' => ''], [$gives]],
            'gives between braces' => [self::SOUND + ['gives' => '{{ nodes.translate.text }}'], [$gives]],
            'the default of item_fails written out' => [self::SOUND + ['item_fails' => 'end'], [$fails]],
            'item_fails that is no text' => [self::SOUND + ['item_fails' => ['skip']], [$fails]],
            'all four, in the order of the form' => [
                ['item_fails' => true, 'gives' => null, 'at_most' => null, 'list' => 5],
                [$list, $most, $gives, $fails],
            ],
        ];
    }

    // Fails without: each check of problems()
    #[DataProvider('faults')]
    public function test_a_config_that_does_not_fit_is_said(array $config, array $expected): void
    {
        $this->assertSame($expected, $this->node()->problems($config));
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function sound(): array
    {
        $rest = ['gives' => 'nodes.translate.text', 'item_fails' => 'skip'];

        return [
            'the list alone' => [self::SOUND],
            'every key, at most 1' => [self::SOUND + ['at_most' => 1] + $rest],
            'every key, at most 100' => [self::SOUND + ['at_most' => 100] + $rest],
        ];
    }

    // Fails without: 1 and 100 let through as at_most, and nothing said of a key that is left out
    #[DataProvider('sound')]
    public function test_a_sound_config_says_nothing(array $config): void
    {
        $this->assertSame([], $this->node()->problems($config));
    }

    // Fails without: reads() naming both paths, the list first, and leaving out what is no path
    public function test_it_reads_its_list_and_what_each_item_gives(): void
    {
        $reads = $this->node()->reads(...);

        $this->assertSame(['input.rows', 'nodes.a.text'], $reads(['gives' => 'nodes.a.text', 'list' => 'input.rows']));
        $this->assertSame(['input.rows'], $reads(['list' => 'input.rows']));
        $this->assertSame([], $reads(['list' => '', 'gives' => ['nodes.a.text']]));
    }
}
