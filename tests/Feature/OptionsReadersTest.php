<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Spending;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Each reader of a value the dashboard may set obeys the row stored for it, over the config's. */
class OptionsReadersTest extends TestCase
{
    use RefreshDatabase;

    private function store(string $key, mixed $value): void
    {
        Option::create(['key' => $key, 'value' => $value, 'via' => 'code']);
        // What an earlier read held is a request's: the next one reads the row.
        $this->app->forgetScopedInstances();
    }

    private function decide(): Version
    {
        return $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    private function ran(Version $version, string $status, $startedAt): Run
    {
        return Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => 'api',
            'caller' => 'a',
            'status' => $status,
            'input' => [],
            'started_at' => $startedAt,
        ]);
    }

    private function evaluating(Version $version, $startedAt): Evaluation
    {
        return Evaluation::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'version_hash' => $version->hash,
            'cases_hash' => str_repeat('a', 64), 'status' => 'running', 'runs' => 1, 'started_at' => $startedAt,
        ]);
    }

    // Fails without: $max = (int) app(Options::class)->get('max_steps'); (Interpreter::play)
    public function test_a_stored_max_steps_ends_a_run_at_it()
    {
        $registry = $this->app->make(Registry::class);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'ok']]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'done']],
        ], $registry);
        $version = Version::draft(Flow::create(['slug' => 'f', 'name' => 'F']), $graph);
        $this->store('max_steps', 1);

        $run = $this->app->make(Interpreter::class)->run($version, []);

        $this->assertSame('failed', $run->status);
        $this->assertSame('The run did not end within 1 steps.', $run->error);
    }

    // Fails without: $max = app(Options::class)->get('max_prompt_bytes'); (CallsTheModel::promptCap)
    public function test_a_stored_max_prompt_bytes_caps_a_call()
    {
        $fake = new FakeCaller(new AgentResult('ok', null, [], 'stop', new Usage('anthropic', 'm1', 10, 5)));
        $this->app->instance(Caller::class, $fake);
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'ask', 'type' => 'agent', 'config' => ['instructions' => 'Answer.']],
                ['id' => 'done', 'type' => 'output', 'config' => ['text' => '{{ nodes.ask.text }}']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask'], ['from' => 'ask', 'port' => 'out', 'to' => 'done']],
        ], $this->app->make(Registry::class));
        $version = Version::draft(Flow::create(['slug' => 'f', 'name' => 'F']), $graph);
        $this->store('max_prompt_bytes', 5);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'How long does it take?']);

        $this->assertSame(['failed', 'size'], [$run->status, $run->failure]);
        $this->assertSame([], $fake->specs, 'The model was not called.');
        $this->assertStringContainsString('more than plexus.max_prompt_bytes (5) allows.', $run->error);
    }

    // Fails without: $given = app(Options::class)->get('evaluations.monthly_limit_usd'); (Spending::configuredCeiling)
    public function test_a_stored_ceiling_refuses_an_evaluation_start()
    {
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            // A queue a worker plays, as a start asks for one.
            'queue.connections.later' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default'], 'queue.default' => 'later',
            'plexus.evaluations.monthly_limit_usd' => null, 'plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]],
        ]);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        Queue::fake();
        $plexus = $this->app->make(Plexus::class);
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][1]['config'] += ['provider' => 'anthropic', 'model' => 'm1'];
        $version = $plexus->import($file);
        $plexus->cases('decide', ['runs' => 5] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true));
        $this->assertNull(Spending::ceiling());

        $this->store('evaluations.monthly_limit_usd', 3);

        $this->postJson("/plexus/api/versions/{$version->getKey()}/evaluations", ['limit' => '7.00'])->assertStatus(422)
            ->assertExactJson(['message' => "A limit of 7.00 USD would pass the month's ceiling: 3.00 USD is left of 3.00 USD."]);
        $this->assertSame(0, Evaluation::query()->count());
        Queue::assertNothingPushed();
    }

    // Fails without: $days = app(Options::class)->get('retention_days'); (Prune::handle)
    public function test_a_stored_retention_prunes_by_it()
    {
        $version = $this->decide();
        $old = $this->ran($version, 'done', now()->subDays(40));
        $this->assertSame(90, config('plexus.retention_days'));
        $this->artisan('plexus:prune')->assertExitCode(0);
        $this->assertNotNull(Run::find($old->getKey()), 'The config keeps it 90 days.');

        $this->store('retention_days', 30);
        $this->artisan('plexus:prune')->assertExitCode(0);

        $this->assertNull(Run::find($old->getKey()));
    }

    // Fails without: the whole float read as its int (PositiveInt::of, which Prune::handle reads retention_days by)
    public function test_a_retention_given_as_a_whole_float_prunes_by_it_and_one_with_a_fraction_keeps_everything()
    {
        $version = $this->decide();
        $old = $this->ran($version, 'done', now()->subDays(100));

        config(['plexus.retention_days' => 90.5]);
        $this->artisan('plexus:prune')->assertExitCode(0);
        $this->assertNotNull(Run::find($old->getKey()), 'A value with a fraction is no setting.');

        config(['plexus.retention_days' => 90.0]);
        $this->artisan('plexus:prune')->assertExitCode(0);
        $this->assertNull(Run::find($old->getKey()));
    }

    // Fails without: the whole float read as its int (PositiveInt::of, which the abandoned-minutes reader uses)
    public function test_abandoned_minutes_given_as_a_whole_float_read_a_run_and_an_evaluation_as_abandoned_by_it()
    {
        $version = $this->decide();
        $run = $this->ran($version, 'running', now()->subMinutes(20));
        $this->evaluating($version, now()->subMinutes(20));

        config(['plexus.abandoned_minutes' => 30.0]);
        $this->assertSame(1, Run::query()->inFlight()->count());
        $this->assertSame(0, Evaluation::query()->abandoned()->count());

        config(['plexus.abandoned_minutes' => 10.0]);
        $this->assertSame(0, Run::query()->inFlight()->count());
        $this->assertSame(1, Evaluation::query()->abandoned()->count());
        $this->assertNotNull($run);
    }

    // Fails without: $days = app(Options::class)->get('retention_days'); (ThreadResource::show)
    public function test_a_stored_retention_is_what_a_conversations_page_states()
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $version = $this->decide();
        $thread = Thread::create(['flow_id' => $version->flow_id]);
        $this->assertSame(90, $this->getJson('/plexus/api/threads/'.$thread->getKey())->assertOk()->json('retention_days'), 'The config says 90 days.');

        $this->store('retention_days', 30);

        $this->assertSame(30, $this->getJson('/plexus/api/threads/'.$thread->getKey())->assertOk()->json('retention_days'));
    }

    // Fails without: ->get('abandoned_minutes') (Run::scopeInFlight, Evaluation::scopeAbandoned and abandonedSentence, Prune, Fences, RunResource::abandoned)
    public function test_a_stored_abandoned_minutes_reads_runs_and_evaluations_as_abandoned_by_it()
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->assertSame(15, config('plexus.abandoned_minutes'));
        $version = $this->decide();
        $version->flow->update(['settings' => ['limits' => [['name' => 'ip', 'by' => 'caller', 'max' => 1, 'per_hours' => 24]], 'refused' => ['rate' => 'Slow down.']]]);
        $run = $this->ran($version, 'running', now()->subMinutes(20));
        $evaluation = $this->evaluating($version, now()->subMinutes(20));
        $check = fn () => $this->app->make(Fences::class)->check($version->fresh('flow')->flow, $version, null, 'a', null);

        // By the config's fifteen minutes the run is abandoned and the evaluation too.
        $this->assertSame(0, Run::query()->inFlight()->count());
        $this->assertSame(1, Evaluation::query()->abandoned()->count());
        $this->assertNull($check());

        $this->store('abandoned_minutes', 30);

        $this->assertSame(1, Run::query()->inFlight()->count());
        $this->assertSame(0, Evaluation::query()->abandoned()->count());
        $this->assertSame('rate', $check()->reason, 'The run still holds its slot.');
        $this->assertSame('It was abandoned: no result was stored for 30 minutes.', Evaluation::abandonedSentence());
        $this->assertFalse($this->getJson('/plexus/api/runs/'.$run->getKey())->assertOk()->json('run.abandoned'));

        $this->artisan('plexus:prune')->expectsOutput('Marked 0 abandoned run(s).')->expectsOutput('Marked 0 abandoned evaluation(s).')->assertExitCode(0);
        $this->assertSame('running', $run->fresh()->status);
        $this->assertSame('running', $evaluation->fresh()->status);
    }

    // Fails without: (string) app(Options::class)->get('digest.to') (Digest::handle)
    public function test_a_stored_digest_to_mails_it()
    {
        $version = $this->decide();
        config(['mail.default' => 'array', 'plexus.digest.to' => 'config@example.com', 'plexus.digest.per_mail' => 200, 'plexus.digest.mails' => 5]);
        $run = Run::create([
            'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'chat', 'status' => 'done',
            'input' => ['text' => 'What do you build?'], 'output' => ['text' => 'Agent flows.', 'fixed' => false],
            'cost_usd' => 0.0012, 'started_at' => now()->subDays(2),
        ]);
        $run->steps()->create(['sequence' => 1, 'node_id' => 'agent', 'type' => 'agent', 'model' => 'm1', 'started_at' => now()->subDays(2)]);
        $this->store('digest.to', 'stored@example.com');

        $this->artisan('plexus:digest')->assertExitCode(0);

        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->all();
        $this->assertCount(1, $sent);
        $this->assertSame('stored@example.com', $sent[0]->getOriginalMessage()->getTo()[0]->getAddress());
    }

    // Fails without: $this->app->scoped(Options::class); (PlexusServiceProvider::register), as a singleton
    public function test_a_worker_reads_a_value_saved_between_two_jobs()
    {
        $this->assertSame(50, app(Options::class)->get('max_steps'));

        Option::create(['key' => 'max_steps', 'value' => 8, 'via' => 'code']);
        $this->assertSame(50, app(Options::class)->get('max_steps'), 'The same request still holds what it read.');
        // As the framework does between two jobs of a worker.
        $this->app->forgetScopedInstances();

        $this->assertSame(8, app(Options::class)->get('max_steps'));
    }

    // Fails without: $row === null || $row->value === null ? config("plexus.{$key}") (Options::get)
    public function test_a_stored_null_is_the_configs_value()
    {
        config(['plexus.retention_days' => 45]);
        // A JSON null, as a row written by hand or by an older code may hold it.
        DB::table('plexus_options')->insert(['key' => 'retention_days', 'value' => 'null', 'via' => 'code', 'updated_at' => now()]);

        $this->assertSame(45, app(Options::class)->get('retention_days'));
    }

    // Fails without: $days = app(Options::class)->get('retention_days'); (ThreadResource::show), or any other reader of these keys
    public function test_no_code_but_options_and_the_catalog_reads_a_value_the_page_sets_from_the_config()
    {
        $root = realpath(__DIR__.'/../../src');
        $allowed = ['Support/Options.php' => Options::OVERRIDABLE, 'Engine/ModelCatalog.php' => ['prices'], 'Support/PlexusConfig.php' => ['prices']];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $read = [];

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            // The code alone: a comment may name config('plexus.prices') as where a value comes from.
            $code = implode('', array_map(
                fn ($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token,
                token_get_all(file_get_contents($file->getPathname())),
            ));
            foreach ([...Options::OVERRIDABLE, 'prices'] as $key) {
                if (in_array($key, $allowed[$name] ?? [], true)) {
                    continue;
                }
                if (preg_match('/\bconfig\(\s*([\'"])plexus\.'.preg_quote($key, '/').'\1/', $code)) {
                    $read[] = "{$name} reads config('plexus.{$key}')";
                }
            }
        }

        $this->assertSame([], $read, 'A value the Settings page sets is read from the config itself: read it through Options (or the prices through ModelCatalog).');
    }

    // Fails without: PlexusConfig::configured() kept to Options and the settings page, and the two price readers to the catalog: any other caller would read past what the Settings page set; an alias of the class or a callable built from its name would hide such a call.
    public function test_the_readers_of_a_value_the_page_sets_are_called_only_where_it_may_be_read_as_written()
    {
        $root = realpath(__DIR__.'/../../src');
        $allowed = [
            'configured' => ['Support/Options.php', 'Dashboard/Resources/SettingsResource.php'],
            'prices' => ['Engine/ModelCatalog.php'],
            'pricesAsWritten' => ['Engine/ModelCatalog.php'],
        ];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $called = [];

        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            // The code alone: a comment may name a reader without calling it.
            $code = implode('', array_map(
                fn ($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token,
                token_get_all(file_get_contents($file->getPathname())),
            ));
            // Inside PlexusConfig itself a call goes by self:: or static::, and none may be made there.
            $callers = $name === 'Support/PlexusConfig.php' ? 'PlexusConfig|self|static' : 'PlexusConfig';
            preg_match_all('/\b(?:'.$callers.')\s*::\s*(configured|prices|pricesAsWritten)\s*\(/', $code, $matches);
            foreach ($matches[1] as $reader) {
                if (! in_array($name, $allowed[$reader], true)) {
                    $called[] = "{$name} calls PlexusConfig::{$reader}()";
                }
            }
            // A call under another name, or through a callable, would not be seen above.
            if (preg_match('/\bPlexusConfig\s+as\s+\w+/', $code)) {
                $called[] = "{$name} imports PlexusConfig under another name";
            }
            if ($name !== 'Support/PlexusConfig.php' && preg_match('/\bPlexusConfig\s*::\s*class\b/', $code)) {
                $called[] = "{$name} names PlexusConfig::class";
            }
        }

        $this->assertSame([], $called, 'A value the Settings page sets is read through Options (or the prices through ModelCatalog), not past it.');
    }
}
