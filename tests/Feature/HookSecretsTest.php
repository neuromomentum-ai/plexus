<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\HookedFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** Where a token must never be: in anything the application keeps, logs, queues, exports or says after the one that made it. */
class HookSecretsTest extends TestCase
{
    use HookedFlow;
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('plexus.hooks', ['path' => 'hooks']);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /**
     * The trait's call, with the token marked sensitive and kept out of every frame's arguments but a request's: a trace
     * of an exception thrown while the call is made holds the test's own frames too.
     */
    private function hook(string $slug, #[\SensitiveParameter] ?string $token, string $body = '{"text":"Hi"}', array $server = []): TestResponse
    {
        $server += ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html']
            + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        // Through the kernel with a request already made: a frame that holds the request holds an object, where the
        // test's own `call()` would hold the server array, header and all, which a trace's JSON prints whole.
        $request = Request::create('/hooks/'.$slug, 'POST', [], [], [], $server, $body);

        return TestResponse::fromBaseResponse($this->app->make(Kernel::class)->handle($request));
    }

    /**
     * Every line the application logs from here on: the message, the context as JSON and, for each throwable in the
     * context, its class, its message and its trace, and those of each of its previous ones.
     *
     * @return Collection<int, string>
     */
    private function kept(): Collection
    {
        $lines = collect();
        Event::listen(MessageLogged::class, function (MessageLogged $logged) use ($lines) {
            $line = $logged->message.' '.json_encode($logged->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
            foreach ($logged->context as $value) {
                for ($error = $value instanceof \Throwable ? $value : null; $error !== null; $error = $error->getPrevious()) {
                    $line .= "\n".$error::class.': '.$error->getMessage()."\n".$error->getTraceAsString();
                }
            }
            $lines->push($line);
        });

        return $lines;
    }

    public function test_the_token_is_in_nothing_that_is_kept_or_said()
    {
        Queue::fake();
        Gate::define('viewPlexus', fn ($user = null) => true);
        Gate::define('exportPlexus', fn ($user = null) => true);
        $this->hooked();
        Artisan::call('plexus:hook-token', ['flow' => 'decide', 'name' => 'github']);
        $token = array_values(array_filter(explode("\n", Artisan::output()), fn (string $line) => preg_match(Tokens::SHAPE, $line) === 1))[0] ?? null;
        $this->assertNotNull($token, 'The command printed a token.');
        $said = [];
        $logged = $this->kept();
        // One call breaks after its caller is known, so that the application's own handler logs an exception with its trace.
        DB::listen(function (QueryExecuted $query) {
            if (str_starts_with(strtolower($query->sql), 'insert') && str_contains(json_encode($query->bindings), 'breaks')) {
                throw new \RuntimeException('The database is down.');
            }
        });

        // Everything that can answer after the making: the list, the address in each of its answers, and the dashboard.
        Artisan::call('plexus:hook-token', ['flow' => 'decide']);
        $said[] = Artisan::output();
        foreach ([
            $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'one']),
            $this->hook('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'one']),
            $this->hook('nothing-here', $token),
            $this->hook('decide', $token, '[1]'),
            $this->hook('decide', $token, str_repeat('a', 70000)),
            $this->hook('decide', $token, '{"breaks":true}'),
            $this->getJson('/plexus/api/flows/decide'),
            $this->getJson('/plexus/api/flows'),
            $this->getJson('/plexus/api/runs/'.Run::query()->value('id')),
            $this->getJson('/plexus/api/versions/'.$this->version->getKey().'/export'),
        ] as $answer) {
            $said[] = $answer->getContent().(string) $answer->headers;
        }
        Artisan::call('plexus:export', ['flow' => 'decide']);
        $said[] = Artisan::output();
        $said[] = json_encode($this->app->make(Plexus::class)->export($this->version->fresh()));

        // Everything that is kept: every row of every plexus_ table but the hash's own column, the jobs handed over, the log.
        foreach (['plexus_flows', 'plexus_versions', 'plexus_threads', 'plexus_runs', 'plexus_steps', 'plexus_messages'] as $table) {
            $said[] = json_encode(DB::table($table)->get());
        }
        $said[] = json_encode(DB::table('plexus_hook_tokens')->get(['id', 'flow_id', 'name', 'last_four', 'author', 'created_at', 'last_used_at']));
        $said[] = serialize(Queue::pushed(RunQueued::class)->all());
        $said[] = implode("\n", $logged->all());

        $everything = implode("\n", $said);
        $this->assertGreaterThan(0, Run::count());
        Queue::assertPushed(RunQueued::class);
        $this->assertStringContainsString('The database is down.', implode("\n", $logged->all()), 'The failure was logged, with its trace, and read.');
        // The token, the fifteen characters a trace prints of an argument, any twenty of its random ones, and its hash.
        foreach ([$token, substr($token, 0, 15), substr($token, 4, 20), hash('sha256', $token)] as $needle) {
            $this->assertStringNotContainsString($needle, $everything);
        }
    }

    /** The one exception reported while a call is made that throws where $throwsAt says, with trace arguments kept. */
    private function reportedWhenThrownAt(callable $throwsAt, #[\SensitiveParameter] string $token): \Throwable
    {
        $this->assertSame('0', ini_get('zend.exception_ignore_args'), 'Arguments are kept in a trace, else this would pass for another reason.');
        Exceptions::fake();
        DB::listen(function (QueryExecuted $query) use ($throwsAt) {
            if ($throwsAt(strtolower($query->sql))) {
                throw new \RuntimeException('Down.');
            }
        });

        $answer = $this->hook('decide', $token, '{"text":"Hi"}');

        $this->assertSame(500, $answer->getStatusCode());
        $reported = Exceptions::reported();
        $this->assertCount(1, $reported);

        return $reported[0];
    }

    private function assertNoToken(\Throwable $error, #[\SensitiveParameter] string $token): void
    {
        foreach ([$error->getMessage(), $error->getTraceAsString(), json_encode($error->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR)] as $text) {
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString(substr($token, 0, 15), $text);
            $this->assertStringNotContainsString(substr($token, 4, 20), $text);
        }
    }

    public function test_an_exception_while_the_token_is_looked_up_shows_no_argument()
    {
        Queue::fake();
        $this->hooked();
        [, $token] = $this->token();
        $before = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $error = $this->reportedWhenThrownAt(fn (string $sql) => str_starts_with($sql, 'select') && str_contains($sql, 'plexus_hook_tokens'), $token);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }

        $this->assertNoToken($error, $token);
        $this->assertStringContainsString('Tokens->find(Object(SensitiveParameterValue))', $error->getTraceAsString());
    }

    public function test_an_exception_inside_the_asking_shows_no_argument_either()
    {
        Queue::fake();
        $this->hooked();
        [, $token] = $this->token();
        $before = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $error = $this->reportedWhenThrownAt(fn (string $sql) => str_starts_with($sql, 'insert') && str_contains($sql, 'plexus_runs'), $token);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }

        $this->assertNoToken($error, $token);
    }

    public function test_an_exception_while_the_use_of_the_token_is_written_shows_no_argument_either()
    {
        Queue::fake();
        $this->hooked();
        [, $token] = $this->token();
        $before = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $error = $this->reportedWhenThrownAt(fn (string $sql) => str_starts_with($sql, 'update') && str_contains($sql, 'last_used_at'), $token);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }

        $this->assertNoToken($error, $token);
    }

    public function test_the_header_is_not_on_the_run_and_the_key_is_kept_only_as_its_request_key()
    {
        Queue::fake();
        Event::fake([RunEnded::class]);
        $this->hooked();
        [$row, $token] = $this->token();
        $fake = $this->fake($this->answer('Hello.'));

        $answer = $this->hook('decide', $token, '{"text":"Order 1042 was paid."}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_1042']);
        $this->assertSame(202, $answer->getStatusCode());
        foreach (Queue::pushed(RunQueued::class) as $job) {
            $this->app->call([$job, 'handle']);
        }

        $run = Run::sole();
        $this->assertSame('done', $run->status);
        $this->assertCount(1, $fake->specs);
        $this->assertSame(['text' => 'Order 1042 was paid.'], $run->input);
        $this->assertSame("hook:{$row->getKey()}:evt_1042", $run->request_key);
        $columns = array_map(fn ($row) => (array) $row, DB::table('plexus_runs')->get()->all());
        foreach ($columns as &$stored) {
            unset($stored['request_key']);
        }
        unset($stored);
        $kept = json_encode($columns).json_encode(DB::table('plexus_steps')->get()).json_encode(DB::table('plexus_messages')->get()).serialize(Queue::pushed(RunQueued::class)->all());
        foreach (['Authorization', 'Bearer', 'Idempotency', 'evt_1042', $token] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $kept);
        }
    }

    public function test_no_flow_file_no_version_and_no_hash_holds_a_token()
    {
        $this->hooked();
        $plexus = $this->app->make(Plexus::class);
        $before = $plexus->export($this->version->fresh());
        $hash = $this->version->fresh()->hash;

        $this->token();
        $this->token('stripe');

        $this->assertSame($hash, $this->version->fresh()->hash);
        $this->assertSame(json_encode($before), json_encode($plexus->export($this->version->fresh())));
        $file = $plexus->export($this->version->fresh());
        $file['flow']['slug'] = 'copy';
        $copy = $plexus->import($file);
        $this->assertSame('copy', $copy->flow->slug);
        $this->assertSame(0, $copy->flow->hookTokens()->count());
        $this->assertSame(2, $this->flow->hookTokens()->count());
    }

    /** The shape of an answer: its keys, at every depth. */
    private function keys(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = is_array($item) ? $this->keys($item) : null;
        }

        return $out;
    }

    public function test_the_dashboards_answers_are_what_they_were_with_tokens_made()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $this->hooked();
        // Slice 4 gave the show a `trigger`, which lists the tokens without their secrets: the list and the show's `flow`
        // are compared whole, and the `trigger` by its tokens.
        $shape = fn () => [
            $this->getJson('/plexus/api/flows')->assertOk()->json(),
            $this->getJson('/plexus/api/flows/decide')->assertOk()->json('flow'),
        ];
        $without = $shape();
        $this->assertSame([], $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger.hooks.tokens'));

        $this->token();
        $this->token('stripe');

        $this->assertSame($without, $shape());
        $tokens = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger.hooks.tokens');
        $this->assertSame(['github', 'stripe'], array_column($tokens, 'name'));
        foreach ($tokens as $token) {
            $this->assertSame(['id', 'name', 'last_four', 'author', 'created_at', 'last_used_at'], array_keys($token));
        }
    }
}
