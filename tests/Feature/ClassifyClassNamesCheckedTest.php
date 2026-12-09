<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/** `route` and `ended_at` are refused as class names where a graph is checked on write (import, save, draft), never when a stored version is read. */
class ClassifyClassNamesCheckedTest extends TestCase
{
    use RefreshDatabase;

    private function graph(string $class): array
    {
        return [
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'c', 'type' => 'classify', 'config' => [
                    'classes' => [$class => ['labels' => ['a' => 'It is a.', 'b' => 'It is b.']]],
                    'route' => $class,
                ]],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'x']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'c'],
                ['from' => 'c', 'port' => 'a', 'to' => 'end'],
                ['from' => 'c', 'port' => 'b', 'to' => 'end'],
            ],
        ];
    }

    // Fails without: the import is taken and the class's label is overwritten in the last node's output.
    public function test_route_and_ended_at_are_refused_as_class_names()
    {
        foreach (['route' => 'a class may not be named route, which holds the way the run went',
            'ended_at' => 'a class may not be named ended_at, which holds the node that ended the run'] as $name => $sentence) {
            $file = ['plexus' => 1, 'flow' => ['slug' => 'cl', 'name' => 'Cl'], 'version' => ['note' => null, 'graph' => $this->graph($name), 'knowledge' => []]];
            try {
                $this->app->make(Plexus::class)->import($file);
                $this->fail("The class {$name} was taken.");
            } catch (InvalidGraph $e) {
                $this->assertSame(["c: {$sentence}"], $e->problems());
            }
            $this->assertSame(0, Version::count());
        }
    }

    // Fails without: nothing; pins that other names are still taken.
    public function test_other_class_names_are_taken()
    {
        $file = ['plexus' => 1, 'flow' => ['slug' => 'cl', 'name' => 'Cl'], 'version' => ['note' => null, 'graph' => $this->graph('intent'), 'knowledge' => []]];

        $this->assertSame('draft', $this->app->make(Plexus::class)->import($file)->state);
    }

    // Fails without: the stored version is refused on read (Version::graph), so it no longer opens.
    public function test_a_stored_version_with_such_a_class_still_reads()
    {
        $flow = Flow::create(['slug' => 'st', 'name' => 'St']);
        $registry = $this->app->make(Registry::class);
        $version = Version::draft($flow, Graph::fromArray($this->graph('intent'), $registry));
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($this->graph('route'))]);

        $this->assertSame(['c' => ['a', 'b']], collect($version->fresh()->graph($registry)->nodes())->where('id', 'c')->mapWithKeys(fn ($n) => ['c' => array_keys($n['config']['classes']['route']['labels'])])->all());
    }
}
