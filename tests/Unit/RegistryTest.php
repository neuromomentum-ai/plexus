<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Exceptions\UnknownNodeType;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class RegistryTest extends TestCase
{
    public function test_an_unknown_type_throws_and_names_itself()
    {
        $this->expectException(UnknownNodeType::class);
        $this->expectExceptionMessage('nope');

        (new Registry)->nodeType('nope');
    }

    public function test_versions_are_sorted_by_component()
    {
        $registry = new Registry;
        $registry->version('prompt', '2');
        $registry->version('engine', '1');

        $this->assertSame(['engine' => '1', 'prompt' => '2'], $registry->versions());
    }

    public function test_the_provider_has_registered_the_built_in_types()
    {
        $registry = $this->app->make(Registry::class);

        $this->assertSame($registry, $this->app->make(Registry::class));
        foreach (['trigger.manual', 'trigger.chat', 'trigger.schedule', 'trigger.webhook', 'output'] as $type) {
            $this->assertTrue($registry->has($type), $type);
        }
        $this->assertFalse($registry->has('nope'));
    }

    public function test_versions_for_holds_globals_and_only_the_used_components()
    {
        $registry = new Registry;
        $registry->tool('search', fn () => null, '1');
        $registry->tool('mail', fn () => null, '3');
        $registry->tool('unversioned', fn () => null);
        $registry->guard('polite', fn (string $text) => $text, [], '2');
        $registry->history('brief', fn () => [], '5');
        $registry->version('node:output', '4');
        $registry->version('prompts', '7');

        $this->assertSame(
            ['guard:polite' => '2', 'node:output' => '4', 'prompts' => '7', 'tool:search' => '1'],
            $registry->versionsFor(['tool:search', 'guard:polite', 'node:output', 'tool:unversioned', 'history:thread', 'node:agent']),
        );
        $this->assertSame(['prompts' => '7'], $registry->versionsFor([]));
    }

    public function test_guards_history_builders_and_sources_are_listed_by_name()
    {
        $registry = new Registry;
        $registry->guard('zeta', fn () => '');
        $registry->guard('alpha', fn () => '');
        $registry->history('thread', fn () => []);
        $registry->history('brief', fn () => []);
        $registry->source('wiki', fn () => []);
        $registry->source('handbook', fn () => []);

        $this->assertSame(['alpha', 'zeta'], $registry->guards());
        $this->assertSame(['brief', 'thread'], $registry->histories());
        $this->assertSame(['handbook', 'wiki'], $registry->sources());
    }

    public function test_a_node_has_no_form_until_its_type_describes_one()
    {
        $host = new class extends Node
        {
            public function type(): string
            {
                return 'host.plain';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                throw new \LogicException('not run in this test');
            }
        };

        $this->assertSame([], $host->form());
    }
}
