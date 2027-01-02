<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\ToolLimit;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tools\ToolLimits;

/** Flows whose steps call the tool `send`, and its limits. */
trait ToolFlow
{
    /** @var list<array<string, mixed>> what `send` was given, call by call */
    private array $sent = [];

    /** Registers `send`, which answers "Sent." or what $does gives. */
    private function sends(?Closure $does = null): void
    {
        $handle = function (Request $request) use ($does): string {
            $this->sent[] = $request->all();

            return $does === null ? 'Sent.' : $does($request);
        };
        $this->app->make(Registry::class)->tool('send', fn () => new class($handle) implements Tool
        {
            public function __construct(private readonly Closure $handle) {}

            public function name(): string
            {
                return 'send_message';
            }

            public function description(): string
            {
                return 'Sends a message.';
            }

            public function handle(Request $request): string
            {
                return ($this->handle)($request);
            }

            public function schema(JsonSchema $schema): array
            {
                return ['to' => $schema->string()];
            }
        });
    }

    /** Sets the limits of a tool as the page does, and reads them anew. */
    private function limit(array $limits, string $tool = 'send'): void
    {
        ToolLimit::query()->updateOrCreate(['tool' => $tool], $limits + ['via' => 'code']);
        $this->app->forgetInstance(ToolLimits::class);
    }

    /**
     * The flow $slug, active: `start` and then each of $steps, `id => [type, config]`, joined by `out`.
     *
     * @param  array<string, array{0: string, 1?: array}>  $steps
     * @param  list<array{from: string, port: string, to: string}>  $more  edges beside those
     */
    private function toolFlow(array $steps, string $slug = 'messages', array $settings = [], array $more = []): Version
    {
        $nodes = [['id' => 'start', 'type' => 'trigger.manual']];
        $edges = [];
        $from = 'start';
        foreach ($steps as $id => $step) {
            $nodes[] = ['id' => $id, 'type' => $step[0], 'config' => $step[1] ?? []];
            $edges[] = ['from' => $from, 'port' => 'out', 'to' => $id];
            $from = $id;
        }
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => [...$edges, ...$more]], $this->app->make(Registry::class));
        $version = Version::draft(Flow::create(['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings]), $graph);
        $version->flow->update(['active_version_id' => $version->getKey()]);

        return $version;
    }

    /** A tool step that calls `send`. */
    private static function sendStep(array $config = []): array
    {
        return ['tool', ['tool' => 'send', 'arguments' => ['to' => 'Ann']] + $config];
    }

    private function playTools(Version $version, array $input = ['text' => 'hi'], bool $budgeted = false): Run
    {
        $interpreter = $this->app->make(Interpreter::class);
        $run = $interpreter->begin($version, $input);
        $interpreter->play($run, null, $budgeted);

        return $run->fresh();
    }

    /** Calls `send` from a node's own code, as the tool step does. */
    private function send(RunContext $context): void
    {
        $this->app->make(Registry::class)->nodeType('tool')->run(self::sendStep()[1], $context);
    }

    /** @return list<array{?string, bool}> each call as it was refused and whether it failed */
    private function written(): array
    {
        return ToolCall::query()->orderBy('id')->get()->map(fn (ToolCall $call) => [$call->refused, $call->failed])->all();
    }
}
