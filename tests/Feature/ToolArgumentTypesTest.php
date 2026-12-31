<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Graph\FieldChecks;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\TypedTool;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A tool step's declared types at a save, where a fixed value is judged, and at a run, where only the step fails. */
class ToolArgumentTypesTest extends TestCase
{
    use RefreshDatabase;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
    }

    /** A flow of one tool step; with `on_failure` its failure is answered by another output. */
    private function graph(array $arguments, array $failure = []): array
    {
        $graph = ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual', 'config' => []],
            ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'typed', 'arguments' => $arguments] + $failure],
            ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'done']],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'look'],
            ['from' => 'look', 'port' => 'out', 'to' => 'done'],
        ]];
        if ($failure !== []) {
            $graph['nodes'][] = ['id' => 'sorry', 'type' => 'output', 'config' => ['text' => 'sorry']];
            $graph['edges'][] = ['from' => 'look', 'port' => 'error', 'to' => 'sorry'];
        }

        return $graph;
    }

    private function draft(array $graph): Version
    {
        $flow = Flow::create(['slug' => 'typed', 'name' => 'Typed']);

        return Version::draft($flow, Graph::fromArray($graph, $this->registry));
    }

    // Fails without: FieldChecks asking a tool step's fixed values of the tool's types, for a draft's save.
    public function test_a_save_refuses_a_fixed_value_that_cannot_fit(): void
    {
        $this->registry->tool('typed', TypedTool::class);

        try {
            $this->draft($this->graph(['n' => 'ten']));
            $this->fail('The draft was made.');
        } catch (InvalidGraph $refused) {
            $this->assertSame(['look: The argument n must be a whole number.'], $refused->problems());
        }
        $this->assertSame(0, Version::count());
    }

    // Fails without: the fixed values alone judged, and nothing said of a tool that cannot be made here.
    public function test_the_check_judges_fixed_values_of_a_tool_it_can_make(): void
    {
        $this->registry->tool('typed', TypedTool::class);
        $this->registry->tool('broken', fn () => throw new \RuntimeException('cannot be made here'));
        $said = fn (string $tool, array $arguments) => FieldChecks::problems(
            [['id' => 'look', 'type' => 'tool', 'config' => ['tool' => $tool, 'arguments' => $arguments]]],
            $this->registry,
        );

        $this->assertSame(['look' => ['The argument n must be a whole number.']], $said('typed', ['n' => 'ten']));
        $this->assertSame([], $said('typed', ['n' => '{{ input.n }}', 'tags' => '']));
        $this->assertSame([], $said('broken', ['n' => 'ten']));
        $this->assertSame([], $said('ghost', ['n' => 'ten']));
    }

    // Fails without: a stored version read and run, its fixed value failing the step alone, so on_failure sees it.
    public function test_a_stored_version_with_such_a_value_runs_and_only_the_step_fails(): void
    {
        // Saved while the tool declared no type for n, as a version saved before the types were read.
        $this->registry->tool('typed', LookupTool::class);
        $version = $this->draft($this->graph(['n' => 'ten'], ['on_failure' => 'error']));
        $this->registry->tool('typed', TypedTool::class);

        $run = $this->app->make(Interpreter::class)->run($version->fresh(), []);

        $this->assertSame('sorry', $run->output['text']);
        $this->assertStringContainsString(
            'The argument n must be a whole number.',
            (string) $run->steps()->where('node_id', 'look')->sole()->error,
        );
    }

    // Fails without: the step keeping the rendered texts, which plexus.redact_steps masks, not the typed values.
    public function test_a_phone_number_declared_as_a_number_is_stored_masked(): void
    {
        config(['plexus.redact_steps' => true]);
        $got = new \ArrayObject;
        $this->registry->tool('typed', fn () => new class($got) extends LookupTool
        {
            public function __construct(private \ArrayObject $got) {}

            public function handle(Request $request): string
            {
                $this->got->exchangeArray($request->all());

                return 'ok';
            }

            public function schema(JsonSchema $schema): array
            {
                return ['phone' => $schema->number()];
            }
        });
        $version = $this->draft($this->graph(['phone' => '{{ input.phone }}']));

        $run = $this->app->make(Interpreter::class)->run($version, ['phone' => '+37061234567']);

        $this->assertSame(['phone' => 37061234567], $got->getArrayCopy());
        $step = $run->steps()->where('node_id', 'look')->sole();
        $this->assertSame(['arguments' => ['phone' => '[phone]']], $step->input);
    }
}
