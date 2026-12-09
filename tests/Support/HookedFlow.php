<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Plexus;

/** A flow whose one version starts at a webhook trigger and is active, a token of it, and a call of its address. */
trait HookedFlow
{
    use QueuedFlow;

    /**
     * Hooks are on at `hooks`, by the one sub-key a host must name: the others are read at their defaults. No
     * application key is set, as the dashboard's tests set one: the address is outside `web` and encrypts no cookie.
     */
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('plexus.hooks', ['path' => 'hooks']);
    }

    /**
     * The fixture `decide` under $slug, its agent on the priced model m1, its graph starting at $trigger and its one
     * version active, with these settings. The queue is one that plays later (Testbench's own is `sync`, where the
     * hook answers 503): a test fakes it or works it. The flow made last is $this->flow.
     */
    private function hooked(array $settings = [], string $trigger = 'trigger.webhook', string $slug = 'decide'): Flow
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]], 'plexus.queue.connection' => 'database']);
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => $slug, 'name' => ucfirst($slug)];
        $file['version']['graph']['nodes'][0]['type'] = $trigger;
        $file['version']['graph']['nodes'][1]['config']['model'] = 'm1';
        $this->version = $this->app->make(Plexus::class)->import($file);
        $this->version->flow->update(['settings' => $settings, 'active_version_id' => $this->version->getKey()]);

        return $this->flow = $this->version->flow->fresh();
    }

    /**
     * A token of the flow, made as the command makes one: the row, and the token in clear.
     *
     * @return array{0: HookToken, 1: string}
     */
    private function token(string $name = 'github', ?Flow $flow = null): array
    {
        return $this->app->make(Tokens::class)->make($flow ?? $this->flow, $name, 'tests');
    }

    /**
     * One POST to a flow's address. A null $token sends no Authorization header; $server adds or replaces server
     * variables (`HTTP_IDEMPOTENCY_KEY`, `CONTENT_LENGTH`, `CONTENT_TYPE`, `HTTP_AUTHORIZATION`). No Content-Length is
     * sent unless one is given, and the caller says it would take a page, so every JSON answer is the address's own doing.
     */
    private function hook(string $slug, ?string $token, string $body = '{"text":"Hi"}', array $server = []): TestResponse
    {
        $server += ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html']
            + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return $this->call('POST', '/hooks/'.$slug, [], [], [], $server, $body);
    }
}
