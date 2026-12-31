<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Offers\Tokens;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;

/** A flow offered to outside agents, a token of one, and a call of their address. The flow made last is $this->flow. */
trait OfferedFlow
{
    use HookedFlow {
        defineEnvironment as private hooksEnvironment;
        token as private hookToken;
    }

    /** The address is on at `mcp`, beside the hooks' one, and a call waits for nothing unless a test says so. */
    protected function defineEnvironment($app)
    {
        $this->hooksEnvironment($app);
        $app['config']->set('plexus.mcp', ['path' => 'mcp', 'wait' => 0]);
    }

    /**
     * A flow of a trigger and one step that does $does, its one version active, offered under its slug. The queue is
     * one that plays later, faked, so a run waits until a test plays it.
     */
    private function offered(string $slug = 'news', array $trigger = [], ?Closure $does = null): Flow
    {
        Queue::fake();
        config(['plexus.queue.connection' => 'database']);
        $registry = $this->app->make(Registry::class);
        $does ??= fn () => new Outcome('out', ['text' => 'Three stories.']);
        $registry->node(new ClosureNode('does_'.$slug, $does));
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start'] + $trigger + ['type' => 'trigger.manual'],
            ['id' => 'does', 'type' => 'does_'.$slug],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'does']]], $registry);
        $settings = ['tool' => $this->offer($slug)];
        $flow = Flow::create(['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings]);
        $this->version = Version::draft($flow, $graph);
        $this->version->activate();

        return $this->flow = $flow->fresh();
    }

    /** An offer as a flow's settings hold it. */
    private function offer(string $name): array
    {
        return ['name' => $name, 'text' => "Tells the {$name}.", 'since' => '2026-12-30T08:00:00Z', 'by' => 'Ona'];
    }

    /**
     * A token of an outside agent for these flows, null for every offered one: the row, and the token in clear.
     *
     * @param  list<Flow>|null  $flows
     * @return array{0: AgentToken, 1: string}
     */
    private function agentToken(string $name = 'desk-agent', ?array $flows = null): array
    {
        $ids = $flows === null ? null : array_map(fn (Flow $flow) => $flow->getKey(), $flows);

        return $this->app->make(Tokens::class)->make($name, $ids, 'tests');
    }

    /** One JSON-RPC message to the address; a null $token sends no Authorization header. */
    private function mcp(string $method, array $params, ?string $token): TestResponse
    {
        $message = ['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params];

        return $this->sent(json_encode($message), $token);
    }

    /** A body as it is to the address, with $server beside or in place of the headers an agent sends. */
    private function sent(string $content, ?string $token, array $server = []): TestResponse
    {
        $server += ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream']
            + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return $this->call('POST', '/mcp', [], [], [], $server, $content);
    }

    /** What a call of a tool answers: its text, whether it is an error, and its structured content or null. */
    private function callTool(string $name, array $arguments, string $token): array
    {
        $answer = $this->mcp('tools/call', ['name' => $name, 'arguments' => (object) $arguments], $token);
        $this->assertSame(200, $answer->getStatusCode(), $answer->getContent());
        $result = $answer->json('result');
        $this->assertCount(1, $result['content']);

        return [$result['content'][0]['text'], $result['isError'], $result['structuredContent'] ?? null];
    }

    /** Plays the run as its job would. */
    private function play(Run $run): void
    {
        $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);
    }
}
