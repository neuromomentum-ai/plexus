<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Sources;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What a registered source gives is kept in the application's cache for `source_cache_seconds`, for the dashboard alone. */
class SourcesCacheTest extends TestCase
{
    use RefreshDatabase;

    private Registry $registry;

    /** What the `site` source gives (an exception is thrown), and how often it was asked. */
    private mixed $given = [['name' => 'a.md', 'text' => 'one']];

    private int $asked = 0;

    /** @var list<\Throwable> */
    private array $reported = [];

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('plexus.source_cache_seconds', 60);
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->source('site', function () {
            $this->asked++;
            if ($this->given instanceof \Throwable) {
                throw $this->given;
            }

            return $this->given;
        });
        $this->app->make(ExceptionHandler::class)->reportable(function (\Throwable $error) {
            $this->reported[] = $error;

            return false;
        });
    }

    private function sources(bool $fresh = false): Sources
    {
        return new Sources($this->registry, $fresh);
    }

    public function test_two_reads_within_the_time_ask_the_source_once()
    {
        // Fails without: the Cache::get() of a hit in Sources::read()
        $first = $this->sources()->read('site');
        $second = $this->sources()->read('site');

        $this->assertSame(1, $this->asked);
        $this->assertSame($first, $second);
        $this->assertSame([['name' => 'a.md', 'text' => 'one']], $second);
    }

    public function test_the_documents_are_kept_as_the_source_gave_them()
    {
        // Fails without: the documents put as given
        $this->given = [['name' => 'a.md', 'text' => 'one', 'updated' => '2026-12-02']];
        $this->sources()->read('site');

        $this->assertSame($this->given, $this->sources()->read('site'));
        $this->assertSame(1, $this->asked);
    }

    public function test_a_source_that_throws_is_reported_once_in_the_time_and_read_as_unreadable()
    {
        // Fails without: the null put for a failure
        $this->given = new \RuntimeException('disk gone');

        $this->assertNull($this->sources()->read('site'));
        $this->assertNull($this->sources()->read('site'));
        $this->assertSame(1, $this->asked);
        $this->assertCount(1, $this->reported);
    }

    public static function noTime(): array
    {
        return ['zero' => [0], 'negative' => [-5], 'text' => ['abc'], 'null' => [null], 'a list' => [[]]];
    }

    #[DataProvider('noTime')]
    public function test_0_or_a_value_that_is_no_whole_number_above_zero_asks_every_time(mixed $seconds)
    {
        // Fails without: PositiveInt::of() of the key (tried with `?? 60` after it: all five cache). An (int) cast in its
        // place does not turn it red: 0 seconds keep nothing in a store, so 'abc' and null would still ask every time.
        config(['plexus.source_cache_seconds' => $seconds]);

        $this->sources()->read('site');
        $this->sources()->read('site');

        $this->assertSame(2, $this->asked);
    }

    public function test_the_time_ends_and_the_source_is_asked_again()
    {
        // Fails without: the seconds given to Cache::put() (tried with forever)
        $this->sources()->read('site');
        $this->travel(61)->seconds();
        $this->sources()->read('site');

        $this->assertSame(2, $this->asked);
    }

    public function test_a_fresh_read_asks_afresh_and_refreshes_the_entry_for_the_reads_after_it()
    {
        // Fails without: the put of a fresh read
        $this->assertSame([['name' => 'a.md', 'text' => 'one']], $this->sources()->read('site'));
        $this->given = [['name' => 'a.md', 'text' => 'two']];

        $this->assertSame($this->given, $this->sources(fresh: true)->read('site'));
        $this->assertSame($this->given, $this->sources()->read('site'));
        $this->assertSame(2, $this->asked);
    }

    public function test_a_store_that_throws_is_reported_and_passed_over()
    {
        // Fails without: the try around the store in Sources::read()
        Cache::extend('throwing', fn ($app) => Cache::repository(new class implements Store
        {
            public function get($key)
            {
                throw new \RuntimeException('store down');
            }

            public function many(array $keys)
            {
                throw new \RuntimeException('store down');
            }

            public function put($key, $value, $seconds)
            {
                throw new \RuntimeException('store down');
            }

            public function putMany(array $values, $seconds)
            {
                throw new \RuntimeException('store down');
            }

            public function increment($key, $value = 1)
            {
                throw new \RuntimeException('store down');
            }

            public function decrement($key, $value = 1)
            {
                throw new \RuntimeException('store down');
            }

            public function forever($key, $value)
            {
                throw new \RuntimeException('store down');
            }

            public function forget($key)
            {
                throw new \RuntimeException('store down');
            }

            public function touch($key, $seconds)
            {
                throw new \RuntimeException('store down');
            }

            public function flush()
            {
                throw new \RuntimeException('store down');
            }

            public function getPrefix()
            {
                return '';
            }
        }));
        config(['cache.stores.broken' => ['driver' => 'throwing'], 'cache.default' => 'broken']);

        $this->assertSame([['name' => 'a.md', 'text' => 'one']], $this->sources()->read('site'));
        $this->assertCount(1, $this->reported);
        $this->assertSame([['name' => 'a.md', 'text' => 'one']], $this->sources()->read('site'));
        $this->assertSame(2, $this->asked);
        $this->assertCount(2, $this->reported);
    }

    public function test_the_press_asks_its_sources_afresh()
    {
        // Fails without: fresh: true in DocumentsController::store()
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $version = $this->version();
        $this->sources()->read('site');
        $this->given = [['name' => 'a.md', 'text' => 'one, changed']];

        $this->call('POST', "/plexus/api/versions/{$version->getKey()}/documents", [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{}')->assertSuccessful();

        $draft = Version::query()->where('number', 2)->firstOrFail();
        $this->assertSame([['name' => 'a.md', 'text' => 'one, changed']], $draft->knowledge['docs']['documents']);
    }

    public function test_an_export_an_import_and_a_run_ask_no_source_and_read_no_cache_entry()
    {
        // A pin: only VersionResource and DocumentsController::store() make a Sources; Portable uses the static areDocuments() alone.
        // Tried by hand: a `new Sources($registry)` reading the source inside Portable::export() turned it red; taken out.
        $version = $this->version();
        Cache::flush();
        $this->asked = 0;

        $file = json_decode(json_encode($this->app->make(Portable::class)->export($version)), true);
        $imported = $this->app->make(Portable::class)->import($file);
        $run = $this->app->make(Plexus::class)->run('support', [], null, $imported);

        $this->assertSame('done', $run->status);
        $this->assertSame(0, $this->asked);
        $this->assertFalse(Cache::has('plexus:source:'.hash('sha256', 'site')));
    }

    private function version(): Version
    {
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);

        return Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hi']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->registry), [
            'docs' => ['driver' => 'in_context', 'source' => 'site', 'documents' => [['name' => 'a.md', 'text' => 'one']]],
        ]);
    }
}
