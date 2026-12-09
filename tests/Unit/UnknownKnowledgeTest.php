<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Tests\TestCase;

class UnknownKnowledgeTest extends TestCase
{
    public function test_a_name_not_held_is_named_under_the_node_that_asks_for_it()
    {
        $nodes = [
            ['id' => 'a', 'config' => ['knowledge' => ['faq', 'prices', 'hours']]],
            ['id' => 'b', 'config' => ['knowledge' => ['faq']]],
            ['id' => 'c', 'config' => []],
        ];

        $this->assertSame([
            'a' => ['knowledge "prices" is not in this version.', 'knowledge "hours" is not in this version.'],
        ], Version::unknownKnowledge($nodes, ['faq']));
    }

    public function test_every_name_held_leaves_nothing()
    {
        $this->assertSame([], Version::unknownKnowledge([['id' => 'a', 'config' => ['knowledge' => ['faq']]]], ['faq', 'other']));
    }

    public function test_a_numeric_name_is_held_as_the_string_it_is()
    {
        $this->assertSame([], Version::unknownKnowledge([['id' => 'a', 'config' => ['knowledge' => ['7']]]], [7]));
    }

    public function test_it_reads_a_malformed_node_without_throwing()
    {
        $nodes = [
            'text',
            null,
            ['config' => ['knowledge' => ['gone']]],
            ['id' => ['a'], 'config' => ['knowledge' => ['gone']]],
            ['id' => 'b'],
            ['id' => 'c', 'config' => 'text'],
            ['id' => 'd', 'config' => ['knowledge' => 'faq']],
            ['id' => 'e', 'config' => ['knowledge' => [1, null, ['x'], 'gone']]],
        ];

        $this->assertSame(['e' => ['knowledge "gone" is not in this version.']], Version::unknownKnowledge($nodes, []));
    }
}
