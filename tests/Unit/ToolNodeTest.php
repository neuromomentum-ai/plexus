<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\TypedTool;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ReadFeed;

class ToolNodeTest extends TestCase
{
    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        LookupTool::$calls = 0;
    }

    private function node(): ToolNode
    {
        return $this->registry->nodeType('tool');
    }

    public function test_the_tool_runs_with_its_rendered_arguments_and_its_result_is_the_output()
    {
        $this->registry->tool('lookup', LookupTool::class);
        $context = new RunContext(['text' => 'hi']);
        $context->put('decide', ['structured' => ['word' => 'apple']]);

        $outcome = $this->node()->run(['tool' => 'lookup', 'arguments' => ['q' => '{{ nodes.decide.structured.word }}']], $context);

        $this->assertSame('out', $outcome->port);
        $this->assertSame(['result' => 'found apple'], $outcome->output);
        $this->assertNull($outcome->usage);
        $this->assertSame(1, LookupTool::$calls);
    }

    public function test_a_tool_registered_as_a_class_or_a_closure_resolves_and_anything_else_is_refused_by_name()
    {
        $this->registry->tool('by_class', LookupTool::class);
        $this->registry->tool('by_closure', fn () => new LookupTool);
        $this->registry->tool('not_a_tool', fn () => 'nothing');
        $this->registry->tool('no_class', 'App\\Tools\\Missing');

        $this->assertInstanceOf(LookupTool::class, ToolNode::resolve($this->registry, $this->app, 'by_class'));
        $this->assertInstanceOf(LookupTool::class, ToolNode::resolve($this->registry, $this->app, 'by_closure'));

        foreach (['not_a_tool', 'no_class'] as $name) {
            try {
                ToolNode::resolve($this->registry, $this->app, $name);
                $this->fail("{$name} should not resolve.");
            } catch (\UnexpectedValueException $error) {
                $this->assertStringContainsString("\"{$name}\"", $error->getMessage());
            }
        }
    }

    public function test_the_config_names_its_problems()
    {
        $this->registry->tool('lookup', LookupTool::class);
        $node = $this->node();

        $this->assertSame(['out'], $node->ports([]));
        $this->assertFalse($node->callsModel());
        $this->assertSame([], $node->problems(['tool' => 'lookup']));
        $this->assertSame([], $node->problems(['tool' => 'lookup', 'arguments' => ['q' => '{{ input.text }}']]));
        $this->assertNotSame([], $node->problems([]));
        $this->assertNotSame([], $node->problems(['tool' => 'ghost']));
        $this->assertNotSame([], $node->problems(['tool' => 'lookup', 'arguments' => 'q']));
        $this->assertNotSame([], $node->problems(['tool' => 'lookup', 'arguments' => ['q' => 1]]));
        $this->assertNotSame([], $node->problems(['tool' => 'lookup', 'arguments' => ['a', 'b']]));
        // A name that is a number is none, alone or beside a name, as before 0.7.2.
        foreach ([[5 => 'x'], ['q' => 'x', 0 => 'y']] as $numbered) {
            $this->assertSame(['arguments must be a map of names to values'], $node->problems(['tool' => 'lookup', 'arguments' => $numbered]));
        }
    }

    // Fails without: run() handing the tool what ToolArguments makes of the templates, the step keeping their texts.
    public function test_the_tool_gets_each_argument_in_its_declared_type_and_the_step_keeps_the_texts(): void
    {
        $this->registry->tool('typed', fn () => new TypedTool);
        $context = new RunContext(['n' => '4', 'tags' => ['a']]);
        $templates = ['n' => ' {{ input.n }} ', 'tags' => '{{ input.tags }}', 'deep' => '', 'other' => '{{ input.n }}'];

        $outcome = $this->node()->run(['tool' => 'typed', 'arguments' => $templates], $context);

        $typed = ['n' => 4, 'tags' => ['a'], 'other' => '4'];
        $this->assertSame(['result' => json_encode($typed)], $outcome->output);
        $texts = ['n' => ' 4 ', 'tags' => '["a"]', 'deep' => '', 'other' => '4'];
        $this->assertSame(['arguments' => $texts], $context->taken());
    }

    // Fails without: the rendered texts given to the step before anything that can throw.
    public function test_a_step_that_fails_before_the_call_keeps_the_rendered_texts(): void
    {
        $this->registry->tool('typed', fn () => new TypedTool);
        $this->registry->tool('gone', 'App\\Tools\\Missing');

        $sentences = [
            'typed' => 'The argument n must be a whole number.',
            'gone' => 'names a class that does not exist',
        ];
        foreach ($sentences as $tool => $sentence) {
            $context = new RunContext(['n' => 'ten']);
            try {
                $this->node()->run(['tool' => $tool, 'arguments' => ['n' => '{{ input.n }}']], $context);
                $this->fail("{$tool} should not be called.");
            } catch (\UnexpectedValueException $error) {
                $this->assertStringContainsString($sentence, $error->getMessage());
            }
            $this->assertSame(['arguments' => ['n' => 'ten']], $context->taken());
        }
    }

    // Fails without: a schema that cannot be read leaving every argument a text, at a run.
    public function test_a_tool_whose_schema_cannot_be_read_gets_texts_and_adds_no_problem(): void
    {
        $this->registry->tool('own_type', fn () => new class extends TypedTool
        {
            public function schema(JsonSchema $schema): array
            {
                return ['n' => new class extends Type {}];
            }
        });
        $context = new RunContext([]);

        $outcome = $this->node()->run(['tool' => 'own_type', 'arguments' => ['n' => 'ten']], $context);

        $this->assertSame(['result' => '{"n":"ten"}'], $outcome->output);
    }

    // Fails without: the texts of read_feed's numbers and items handed to it as they are, the empty one included.
    public function test_the_news_example_gives_read_feed_the_same_texts_as_before(): void
    {
        $got = new \ArrayObject;
        $this->registry->tool('read_feed', fn () => new class($got) extends ReadFeed
        {
            public function __construct(private \ArrayObject $got) {}

            public function handle(Request $request): string
            {
                $this->got->exchangeArray($request->all());

                return '';
            }
        });
        $news = json_decode((string) file_get_contents(__DIR__.'/../../examples/news.json'), true);
        $config = array_column($news['version']['graph']['nodes'], 'config', 'id')['read'];
        $items = [['feed' => 'laravel', 'title' => 'One', 'link' => 'https://example.com/one']];
        $sent = ['feeds' => 'laravel', 'limit' => '10', 'since_hours' => '24'];

        $this->node()->run($config, new RunContext(['items' => $items]));
        $this->assertSame($sent + ['items' => Template::text($items)], $got->getArrayCopy());

        $this->node()->run($config, new RunContext([]));
        $this->assertSame($sent + ['items' => ''], $got->getArrayCopy());
    }

    // Fails without: the entries of a list and a group read, judged and kept by the step beside the texts.
    public function test_a_list_and_a_group_are_read_judged_and_kept_as_entries(): void
    {
        $this->registry->tool('typed', fn () => new TypedTool);
        $arguments = [
            'n' => '{{ input.n }}',
            'tags' => ['value' => ['a', 'b']],
            'extra' => ['fields' => ['from' => '{{ input.day }}', 'to' => ['path' => 'input.n']]],
        ];
        $config = ['tool' => 'typed', 'arguments' => $arguments];
        $node = $this->node();
        $context = new RunContext(['n' => 4, 'day' => 'Monday']);

        $this->assertSame([], $node->problems($config));
        $this->assertSame(['input.n', 'input.day', 'input.n'], $node->reads($config));
        $outcome = $node->run($config, $context);

        $extra = ['from' => 'Monday', 'to' => 4];
        $this->assertSame(json_encode(['n' => 4, 'tags' => ['a', 'b'], 'extra' => $extra]), $outcome->output['result']);
        $this->assertSame(['arguments' => ['n' => '4', 'tags' => ['a', 'b'], 'extra' => $extra]], $context->taken());

        $bad = ['q' => 1, 'extra' => ['fields' => ['from' => ['other' => 1]]]];
        $this->assertSame([
            'arguments.q must be a text, a path, a value or fields',
            'arguments.extra.from must be a text, a path, a value or fields',
        ], $node->problems(['tool' => 'typed', 'arguments' => $bad]));
    }
}
