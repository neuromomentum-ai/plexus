<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ReadFeed;
use Workbench\App\LookUpTool;

/**
 * The registry's answer that the dashboard's table of untouched forms mounts its forms from, held to what the package
 * answers in a small fixed world. Run with PLEXUS_WRITE_FORMS=1 to write the file anew from the code.
 */
class FormsRegistryHeldTest extends TestCase
{
    use RefreshDatabase;

    private const FILE = __DIR__.'/../../fixtures/forms/registry.json';

    private const WRITE = 'docker compose run --rm -e PLEXUS_WRITE_FORMS=1 php vendor/bin/phpunit tests/Feature/Dashboard/FormsRegistryHeldTest.php';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        // Two models of the SDK's rule (one takes a temperature up to 1, one takes none), two of OpenAI's, and one
        // turned off; the highest of gpt-5.2 is set in Settings.
        $this->app->scoped(ModelCatalog::class, fn () => new ModelCatalog([
            ['model' => 'claude-haiku-4-5', 'provider' => 'anthropic', 'input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25, 'efforts' => ['low', 'medium', 'high']],
            ['model' => 'claude-opus-5-5', 'provider' => 'anthropic', 'input' => 5.0, 'output' => 25.0, 'cache_read' => 0.5, 'cache_write' => 6.25],
            ['model' => 'gpt-5-mini', 'provider' => 'openai', 'input' => 0.25, 'output' => 2.0, 'cache_read' => 0.025, 'cache_write' => 0.0],
            ['model' => 'gpt-5.2', 'provider' => 'openai', 'input' => 1.75, 'output' => 14.0, 'cache_read' => 0.175, 'cache_write' => 0.0],
        ]));
        config([
            'plexus.prices' => [],
            'plexus.efforts' => [],
            'plexus.temperatures' => [],
            'plexus.skills.paths' => [],
            'plexus.model_settings' => ['top_p' => ['label' => 'Top P', 'kind' => 'number', 'path' => ['top_p'], 'models' => ['gpt-5.2'], 'min' => 0, 'max' => 1]],
            'ai.default' => 'anthropic',
            'ai.providers' => ['anthropic' => ['driver' => 'anthropic'], 'openai' => ['driver' => 'openai']],
        ]);
        CatalogModel::create(['model' => 'gpt-5.2', 'temperature' => 1, 'via' => 'dashboard']);
        CatalogModel::create(['model' => 'old-model', 'provider' => 'openai', 'added' => true, 'off' => true, 'via' => 'dashboard']);

        $registry = $this->app->make(Registry::class);
        $registry->tool('read_feed', ReadFeed::class, '1');
        // A tool of two arguments, as the demo registers it.
        $registry->tool('look_up', LookUpTool::class);
        // A guard of an application that does not describe its options.
        $registry->guard('house_rule', fn (string $text, array $config) => $text, ['words'], null, fn (array $config) => []);
    }

    // Fails without: tests/fixtures/forms/registry.json written from what api/registry answers here.
    public function test_the_file_holds_what_the_registry_answers(): void
    {
        $answer = json_encode(json_decode($this->getJson('/plexus/api/registry')->assertOk()->getContent()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)."\n";

        if (getenv('PLEXUS_WRITE_FORMS') === '1') {
            file_put_contents(self::FILE, $answer);
        }

        $this->assertFileExists(self::FILE, 'Write it with: '.self::WRITE);
        $this->assertSame(file_get_contents(self::FILE), $answer, 'The registry answers otherwise than tests/fixtures/forms/registry.json. Write it anew with: '.self::WRITE);
    }
}
