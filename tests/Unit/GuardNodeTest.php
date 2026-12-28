<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\FieldChecks;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Guards;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\GuardNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

class GuardNodeTest extends TestCase
{
    use RefreshDatabase;

    private function registry(): Registry
    {
        $registry = new Registry;
        $registry->guard('not_empty', Guards::notEmpty(...), ['fallback']);
        $registry->guard('withhold', Guards::withhold(...), ['pattern', 'fallback']);

        return $registry;
    }

    private function guarded(array $config, array $last): array
    {
        $context = new RunContext([]);
        $context->put('prev', $last);

        return (new GuardNode($this->registry()))->run($config, $context)->output;
    }

    public function test_not_empty_replaces_blank_text_and_keeps_the_rest()
    {
        $config = ['use' => 'not_empty', 'fallback' => 'Nothing to say.'];

        $this->assertSame(['text' => 'Nothing to say.', 'changed' => true], $this->guarded($config, ['text' => "  \n"]));
        $this->assertSame(['text' => 'Hello', 'changed' => false], $this->guarded($config, ['text' => 'Hello']));
    }

    public function test_withhold_replaces_text_the_pattern_matches()
    {
        $config = ['use' => 'withhold', 'pattern' => '/\d+ EUR/', 'fallback' => 'Ask the owner.'];

        $this->assertSame(['text' => 'Ask the owner.', 'changed' => true], $this->guarded($config, ['text' => 'It costs 5 EUR.']));
        $this->assertSame(['text' => 'Free.', 'changed' => false], $this->guarded($config, ['text' => 'Free.']));
    }

    public function test_the_text_template_chooses_what_is_guarded()
    {
        $config = ['use' => 'not_empty', 'text' => '{{ nodes.prev.answer }}', 'fallback' => 'none'];

        $this->assertSame(['text' => 'yes', 'changed' => false], $this->guarded($config, ['answer' => 'yes']));
    }

    public function test_a_registered_guard_receives_its_config_and_the_context()
    {
        $registry = $this->registry();
        $seen = [];
        $registry->guard('shout', function (string $text, array $config, RunContext $context) use (&$seen) {
            $seen = [$config['use'], $config['volume'], $context->get('input.who')];

            return strtoupper($text).$config['volume'];
        }, ['volume']);

        $context = new RunContext(['who' => 'me']);
        $context->put('prev', ['text' => 'hey']);
        $outcome = (new GuardNode($registry))->run(['use' => 'shout', 'volume' => '!'], $context);

        $this->assertSame(['text' => 'HEY!', 'changed' => true], $outcome->output);
        $this->assertSame('out', $outcome->port);
        $this->assertSame(['shout', '!', 'me'], $seen);
    }

    // Fails without: FailureSettings::without() before FieldChecks and the runner hand a config to a guard's code
    public function test_a_guard_and_its_validator_see_no_reserved_key(): void
    {
        $registry = $this->app->make(Registry::class);
        $seen = [];
        $registry->guard('seen', function (string $text, array $config) use (&$seen) {
            $seen['guard'] = $config;

            return $text;
        }, [], null, function (array $config) use (&$seen) {
            $seen['validator'] = $config;

            return [];
        });
        $nodes = [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'mid', 'type' => 'guard', 'config' => ['use' => 'seen', 'text' => 'Hi', 'try_again' => 2]],
        ];

        FieldChecks::problems($nodes, $registry);
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'mid']]], $registry);
        $this->app->make(Interpreter::class)->run(Version::draft(Flow::create(['slug' => 'seen', 'name' => 'Seen']), $graph), []);

        $own = ['use' => 'seen', 'text' => 'Hi'];
        $this->assertEquals(['validator' => $own, 'guard' => $own], $seen);
    }

    public function test_the_problems_are_an_unknown_guard_and_a_missing_option()
    {
        $node = new GuardNode($this->registry());

        $this->assertSame([], $node->problems(['use' => 'not_empty', 'fallback' => 'x']));
        $this->assertCount(1, $node->problems([]));
        $this->assertCount(1, $node->problems(['use' => 'nope']));
        $this->assertCount(1, $node->problems(['use' => 'not_empty']));
        $this->assertCount(2, $node->problems(['use' => 'withhold']));
        $this->assertCount(1, $node->problems(['use' => 'not_empty', 'fallback' => 'x', 'text' => 5]));
        $this->assertSame(['out'], $node->ports([]));
    }

    public function test_withhold_with_a_pattern_that_does_not_compile_fails_in_its_own_words()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The withhold pattern does not compile.');

        $this->guarded(['use' => 'withhold', 'pattern' => '/(/', 'fallback' => 'x'], ['text' => 'anything']);
    }
}
