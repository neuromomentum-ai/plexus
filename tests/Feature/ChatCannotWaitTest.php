<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

class ChatCannotWaitTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;

    private const SENTENCE = 'a flow with a chat trigger may hold no node that waits';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /** The flow `news`'s file with its trigger a chat's: a graph that asks a person, on a thread. */
    private function chatFile(): array
    {
        $this->news();
        $file = $this->app->make(Plexus::class)->export($this->version);
        $file['flow']['slug'] = 'chatty';
        foreach ($file['version']['graph']['nodes'] as &$node) {
            if ($node['id'] === 'start') {
                $node['type'] = 'trigger.chat';
            }
        }

        return $file;
    }

    // Fails without: decision 1, on the route a dashboard saves by.
    public function test_a_save_of_such_a_graph_is_refused_and_stores_nothing(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $this->news();
        $graph = $this->chatFile()['version']['graph'];

        $response = $this->postJson('/plexus/api/flows/news/versions', ['graph' => $graph, 'from' => $this->version->getKey()]);

        $response->assertStatus(422)->assertJsonPath('message', 'The graph has problems.');
        $this->assertSame([self::SENTENCE], $response->json('nodes.review'));
        $this->assertSame(1, Version::query()->where('flow_id', $this->flow->getKey())->count());
    }

    // Fails without: decision 1, on a file an import reads.
    public function test_an_import_of_such_a_file_is_refused(): void
    {
        $file = $this->chatFile();

        try {
            $this->app->make(Plexus::class)->import($file);
            $this->fail('A chat flow that waits was imported.');
        } catch (InvalidGraph $e) {
            $this->assertContains('review: '.self::SENTENCE, $e->problems());
        }
    }

    // Fails without: the rule read again whenever a stored graph is built.
    public function test_a_version_written_by_hand_with_such_a_graph_cannot_be_activated_or_run(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('activatePlexus', fn (?Authenticatable $user) => true);
        $graph = $this->chatFile()['version']['graph'];
        $id = DB::table('plexus_versions')->insertGetId([
            'flow_id' => $this->flow->getKey(), 'number' => 2, 'graph' => json_encode($graph), 'layout' => '{}', 'knowledge' => '[]', 'host' => '{}',
            'hash' => str_repeat('a', 64), 'state' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $response = $this->postJson("/plexus/api/versions/{$id}/activate", [])->assertStatus(409);

        $this->assertContains('review: '.self::SENTENCE, $response->json('problems'));
        $this->assertSame($this->version->getKey(), $this->flow->fresh()->active_version_id);

        $this->flow->update(['active_version_id' => $id]);
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi'], $this->app->make(Plexus::class)->thread('news'));

        $this->assertSame('failed', $run->status);
        $this->assertSame('node', $run->failure);
        $this->assertSame(0, Wait::query()->count());
    }
}
