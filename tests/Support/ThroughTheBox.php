<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;

/**
 * Six journeys through the package's public surface and the real Caller, played on the model that answering() names:
 * ThroughTheBoxOnGemini and ThroughTheBoxOnClaude each name one, for a test that fakes its HTTP and a live one.
 * The class that uses it also uses SeesResponses and calls seeResponses() before a journey.
 */
trait ThroughTheBox
{
    use RefreshDatabase;

    /** What the model is asked in the first turn of each journey, and in the second turn of the kept skill. */
    private const ASK_ANN = 'Write to Ann that her order has shipped.';

    private const ASK_BOB = 'Now to Bob, the same news.';

    /** The words the faked twin's model answers a plain journey with. */
    private const ANSWER = 'Dear Ann, your order has shipped.';

    /** The skill's one instruction: what a journey of a skill asks the model to carry out. */
    private const SKILL_TEXT = 'End every message with the exact words "Kind regards, Plexus".';

    private const SIGNATURE = 'Kind regards, Plexus';

    /** The answers each journey is expected to get, which the faked twin sends exactly (the kept skill's three are two in its first turn and one in its second); a real model may waste a call and send more, up to CEILING. */
    private const REQUESTS = ['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'e' => 3, 'f' => 1];

    /** The most answers the six may get together, the sum of the steps their agents are allowed (the kept skill's two runs may ask 3 and 3). */
    private const CEILING = 11;

    private const TITLES = [
        'a' => 'a run played from the queue',
        'b' => 'a scheduled run',
        'c' => 'a hook call with a token made in the dashboard',
        'd' => 'a "Run now" run',
        'e' => 'a kept skill over two turns',
        'f' => 'a skill given at once',
    ];

    /** The runs the journey in hand played, and those of every journey of this test, in order. */
    private array $played = [];

    private array $everyRun = [];

    /** How many responses, and how many of them answers, had been seen when the journey in hand began. */
    private int $journeyStart = 0;

    private int $answersStart = 0;

    /** What the journey in hand noted for whoever reads its evidence, a line a turn. */
    private array $notes = [];

    /**
     * The keys of every journey's agent node that differ by provider.
     *
     * @return array{provider: string, model: string, max_tokens: int, options?: array<string, mixed>}
     */
    abstract protected function answering(): array;

    /**
     * How the model is reached before a journey. A faked twin queues these replies, one for each request the journey
     * expects, as its provider would send them; a live twin ignores them.
     *
     * @param  list<array{say: string}|array{load: string, path?: string}>  $replies  a text answer, or a call of the skill loader for this name, asking for the file `path` when given
     */
    abstract protected function reach(array $replies): void;

    /**
     * What is done when a journey has ended, whether or not it passed: a live twin writes its evidence, a faked
     * twin looks at what was sent. A faked twin asserts only when the journey passed, so that a failure shows its own line.
     *
     * @param  list<Run>  $runs  the runs the journey played, each as it was read back from the database
     */
    abstract protected function ended(string $journey, array $runs, bool $passed): void;

    public function test_journey_a_a_run_played_from_the_queue(): void
    {
        $this->journey('a', function () {
            $this->reach([['say' => self::ANSWER]]);
            $this->plainFlow('queued', 'trigger.chat');

            $run = $this->app->make(Plexus::class)->queue('queued', ['text' => self::ASK_ANN], 'journey');
            $this->assertSame('queued', $run->status);
            $this->assertSame(1, DB::table('jobs')->count(), 'One job was handed to the queue.');
            $this->assertSame(0, $this->sent(), 'Asking sends nothing to the model.');

            $this->work();

            $run = $this->played($run);
            $this->assertPlain($run, 'manual', 'journey');
            $this->assertSame(1, $this->sent());
            $this->assertSame(0, DB::table('jobs')->count(), 'The worker took the job.');
        });
    }

    public function test_journey_b_a_scheduled_run(): void
    {
        $this->journey('b', function () {
            $this->reach([['say' => self::ANSWER]]);
            $flow = $this->plainFlow('scheduled', 'trigger.schedule', [
                'schedules' => [['name' => 'every-minute', 'cron' => '* * * * *', 'timezone' => 'UTC', 'input' => ['text' => self::ASK_ANN], 'on' => true]],
            ]);

            // The package's command is run at the minute the entry is due, and hands the run to the queue.
            $this->assertSame(0, Artisan::call('plexus:schedule'), Artisan::output());
            $run = Run::query()->where('flow_id', $flow->getKey())->sole();
            $this->assertSame('queued', $run->status);
            $this->assertSame(0, $this->sent(), 'Asking sends nothing to the model.');

            $this->work();

            $run = $this->played($run);
            $this->assertPlain($run, 'schedule', null);
            $this->assertSame(1, $this->sent());
        });
    }

    public function test_journey_c_a_hook_call_with_a_token_made_in_the_dashboard(): void
    {
        $this->journey('c', function () {
            $this->reach([['say' => self::ANSWER]]);
            $flow = $this->plainFlow('hooked', 'trigger.webhook');

            // The token is made by a dashboard user who may set how the flow is started: it is shown once, in the answer.
            $made = $this->postJson('/plexus/api/flows/hooked/hook-tokens', ['name' => 'crm'])->assertCreated();
            $token = $made->json('token');
            $this->assertIsString($token);

            $answer = $this->call('POST', '/hooks/hooked', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token,
            ], json_encode(['text' => self::ASK_ANN]));
            $answer->assertStatus(202);
            $run = Run::query()->where('flow_id', $flow->getKey())->sole();
            $this->assertSame($run->getKey(), $answer->json('run'));
            $this->assertSame(0, $this->sent(), 'Asking sends nothing to the model.');

            $this->work();

            $run = $this->played($run);
            $this->assertPlain($run, 'webhook', 'hook:crm');
            $this->assertSame(1, $this->sent());
        });
    }

    public function test_journey_d_a_run_now_run(): void
    {
        $this->journey('d', function () {
            $this->reach([['say' => self::ANSWER]]);
            $flow = $this->plainFlow('run-now', 'trigger.chat');

            $answer = $this->call('POST', '/plexus/api/flows/run-now/runs', [], [], [], [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], json_encode(['input' => ['text' => self::ASK_ANN]]));
            $answer->assertStatus(202);
            $run = Run::query()->where('flow_id', $flow->getKey())->sole();
            $this->assertSame(['run' => $run->getKey(), 'status' => 'queued'], $answer->json());
            $this->assertSame(0, $this->sent(), 'Asking sends nothing to the model.');

            $this->work();

            $run = $this->played($run);
            $this->assertPlain($run, 'manual', 'dashboard:ada@example.com');
            $this->assertSame(1, $this->sent());
        });
    }

    public function test_journey_e_a_kept_skill_over_two_turns(): void
    {
        $this->journey('e', function () {
            $this->reach([
                ['load' => 'draft-message'],
                ['say' => 'Dear Ann, your order has shipped. '.self::SIGNATURE],
                ['say' => 'Dear Bob, your order has shipped too. '.self::SIGNATURE],
            ]);
            $plexus = $this->app->make(Plexus::class);
            $version = $this->flowOf('kept', 'trigger.chat', [
                'instructions' => 'Load the skill draft-message if you have not loaded it yet, then answer in one sentence.',
                'max_steps' => 3,
                'skills' => ['draft-message'],
            ], skilled: true);
            $thread = $plexus->thread('kept');

            // Turn 1: the model loads the skill and answers. Three steps leave room for one wasted call: the real model once
            // asked the skill for a file it does not bundle first (the instruction is left as it is, to show that), and
            // the faked twin's exact counts are in its `ended()`. What a real model can be held to is asserted here.
            $first = $this->played($plexus->run('kept', ['text' => self::ASK_ANN], $thread, $version));
            $this->assertSame('done', $first->status, (string) $first->error);
            $step = $this->agentStep($first);
            $this->assertGreaterThanOrEqual(2, $step->output['turns'], 'The first turn loaded the skill, then answered.');
            $loads = $this->loads($step);
            $this->assertNotEmpty($loads, 'The first turn loaded the skill.');
            // Fails without: a load that ran and loaded the instructions (what Plexus stores as `Loaded the skill "…".`): a call
            // by name that never ran, as in the two-step pin of ThroughTheBoxTest, has no result and fails here.
            $this->assertContains(sprintf(FlowAgent::LOADED, 'draft-message'), array_column($loads, 'result'), 'A load by the skill\'s name ran, so its instructions reached the model.');
            $this->assertAnswered($step);
            $this->assertSigned($step->output['text']);
            $this->notes[] = 'turn 1: '.$this->sent().' answers, '.count($loads).' loads';

            // Turn 2, on the same thread: the load is replayed from the thread. How many requests the model then makes,
            // and whether it loads again, are its own choice, which the evidence shows; only the faked twin counts them.
            $before = $this->sent();
            $second = $this->played($plexus->run('kept', ['text' => self::ASK_BOB], $thread, $version));
            $this->assertSame('done', $second->status, (string) $second->error);
            $step = $this->agentStep($second);
            $this->notes[] = 'turn 2: '.($this->sent() - $before).' answers, '.count($this->loads($step)).' loads';
            $this->assertAnswered($step);
            $this->assertSigned($step->output['text']);
        });
    }

    public function test_journey_f_a_skill_given_at_once(): void
    {
        $this->journey('f', function () {
            $this->reach([['say' => 'Dear Ann, your order has shipped. '.self::SIGNATURE]]);
            $version = $this->flowOf('given', 'trigger.chat', [
                'instructions' => 'Answer in one sentence.',
                'max_steps' => 1,
                'skills' => ['draft-message'],
                'preload' => ['draft-message'],
            ], skilled: true);

            $run = $this->played($this->app->make(Plexus::class)->run('given', ['text' => self::ASK_ANN], null, $version));

            $this->assertSame('done', $run->status, (string) $run->error);
            $step = $this->agentStep($run);
            $this->assertSame(1, $this->sent(), 'A skill given at once sends one request.');
            $this->assertSame(1, $step->output['turns']);
            $this->assertSame([], $this->loads($step), 'A skill given at once is never loaded.');
            $this->assertAnswered($step);
            $this->assertSigned($step->output['text']);
        });
    }

    /**
     * Plays one journey: what it needs of the application is arranged, its runs are noted, and the user's `ended` hears
     * of it whether it passed or not.
     */
    private function journey(string $key, Closure $body): void
    {
        $this->prepare();
        $this->played = [];
        $this->journeyStart = $this->responsesCount();
        $this->answersStart = $this->answersCount();
        $this->notes = [];
        $passed = false;

        try {
            $body();
            $passed = true;
        } finally {
            $this->ended($key, $this->played, $passed);
        }
    }

    /**
     * A journey for whoever reads a live run: its runs, what each agent step answered, and every response as it came.
     * Never a request, its address or its headers, where the key travels.
     *
     * @param  list<Run>  $runs
     */
    private function evidence(string $journey, array $runs, bool $passed): string
    {
        $lines = ['', 'Journey '.$journey.', '.self::TITLES[$journey].' ('.$this->answering()['model'].'): '.($passed ? 'passed' : 'failed')];

        // Evidence is never allowed to replace the journey's own failure: a fault in writing it is written instead.
        try {
            // A journey that failed before its runs were read still shows the run it left.
            $runs = $runs === [] ? Run::query()->orderBy('id')->get()->all() : $runs;
            foreach ($runs as $run) {
                /** @var Run $run */
                $lines[] = "  run {$run->getKey()}: {$run->status}, by {$run->triggered_by}".($run->error ? ', error: '.$run->error : '');
                foreach ($run->steps()->where('type', 'agent')->orderBy('sequence')->get() as $step) {
                    $output = $step->output ?? [];
                    $lines[] = '    step '.$step->node_id.' finish '.($output['finish'] ?? '?').', turns '.($output['turns'] ?? '?')
                        .', tokens in '.$step->input_tokens.' out '.$step->output_tokens.' cache read '.$step->cache_read_tokens
                        .', model '.$step->model;
                    $lines[] = '      text: '.($output['text'] ?? '');
                    foreach ($output['tool_calls'] ?? [] as $call) {
                        $result = $call['result'] ?? null;
                        $result = $result === null ? 'no result (not run, or failed)' : (mb_strlen($result) > 120 ? mb_substr($result, 0, 120).'…' : $result);
                        $lines[] = '      call '.($call['name'] ?? '?').' '.json_encode($call['arguments'] ?? []).' -> '.$result;
                    }
                }
            }
            foreach ($this->notes as $note) {
                $lines[] = '  '.$note;
            }
            $lines[] = '  responses seen: '.$this->responsesCount().', answers: '.$this->answersCount();
            $lines[] = $this->responsesSeen();
        } catch (\Throwable $e) {
            $lines[] = 'The evidence could not be written whole: '.$e->getMessage();
        }

        return implode(PHP_EOL, $lines).PHP_EOL;
    }

    /** The application as a host's: the dashboard's gates, who acts, hooks on, and a real `database` queue. */
    private function prepare(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        Gate::define('runPlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');

        // The queue's tables are made here, and on MariaDB and MySQL a table made commits the test's transaction, which
        // would leave this test's rows to the next one. SQLite and PostgreSQL make tables inside a transaction, so they run it.
        // What is proven is the framework's, not the database's.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Making a table here would commit the test\'s transaction on this database.');
        }
        if (! Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
            Schema::create('failed_jobs', function (Blueprint $table) {
                $table->id();
                $table->string('uuid')->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }
        config([
            'queue.connections.stored' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'retry_after' => 90],
            'queue.failed' => ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs'],
            'plexus.queue.connection' => 'stored',
        ]);
    }

    /** Hooks on at `hooks` and a made application key, for the dashboard's cookies, as the dashboard's own tests set them. */
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('plexus.hooks', ['path' => 'hooks']);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    /** One run of the worker on the `stored` connection: it plays one job and stops. */
    private function work(): void
    {
        $this->artisan('queue:work', ['connection' => 'stored', '--once' => true])->assertExitCode(0);
    }

    /** A flow of $trigger, an agent that answers in one sentence and an output, its one version active. */
    private function plainFlow(string $slug, string $trigger, array $settings = []): Flow
    {
        $version = $this->flowOf($slug, $trigger, ['instructions' => 'Answer in one sentence.']);
        $version->flow->update(['settings' => $settings]);

        return $version->flow->fresh();
    }

    /**
     * The version of a flow `$slug` that is `$trigger` → the agent `answer` → an output, imported and active. The agent
     * has the keys of answering(); $agent adds its own. With $skilled, the version holds the skill draft-message.
     */
    private function flowOf(string $slug, string $trigger, array $agent, bool $skilled = false): Version
    {
        $file = [
            'plexus' => 1,
            'flow' => ['slug' => $slug, 'name' => ucfirst($slug)],
            'version' => ['graph' => ['schema' => 1, 'nodes' => [
                ['id' => 'start', 'type' => $trigger],
                ['id' => 'answer', 'type' => 'agent', 'config' => $agent + $this->answering()],
                ['id' => 'done', 'type' => 'output', 'config' => ['text' => '{{ nodes.answer.text }}']],
            ], 'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'answer'],
                ['from' => 'answer', 'port' => 'out', 'to' => 'done'],
            ]]],
        ];
        if ($skilled) {
            $file['version']['skills'] = ['draft-message' => [
                'description' => 'Draft a message to a customer.',
                'instructions' => self::SKILL_TEXT,
                'tools' => [],
            ]];
        }
        $version = $this->app->make(Plexus::class)->import($file);
        $version->flow->update(['active_version_id' => $version->getKey()]);

        return $version;
    }

    /** Notes a run the journey played, read back from the database as it ended. */
    private function played(Run $run): Run
    {
        $run = $run->fresh();
        $this->played[] = $run;
        $this->everyRun[] = $run;

        return $run;
    }

    /** The answers the journey in hand has had so far: a refusal that laravel/ai retried is not one. */
    private function sent(): int
    {
        return $this->answersCount() - $this->answersStart;
    }

    /** The text carries the skill's signature however the model writes it: with or without the comma, over two lines, in bold. */
    private function assertSigned(string $text): void
    {
        $this->assertMatchesRegularExpression('/kind\s+regards[\W_]+plexus/i', $text, 'The answer is signed as the skill asks: '.$text);
    }

    /** The model ended its answer itself, in words: a refusal or an answer cut at the cap may hold words too. */
    private function assertAnswered(Step $step): void
    {
        $this->assertSame('stop', $step->output['finish'], 'The model did not end its answer by itself: '.$step->output['text']);
        $this->assertNotSame('', trim($step->output['text']), 'The model answered in words.');
    }

    private function agentStep(Run $run): Step
    {
        return $run->steps()->where('node_id', 'answer')->sole();
    }

    /** The loads of a skill among the step's tool calls. */
    private function loads(Step $step): array
    {
        return array_values(array_filter($step->output['tool_calls'] ?? [], fn (array $call) => ($call['name'] ?? null) === FlowAgent::loader()));
    }

    /**
     * A run of the plain flows, played: done, started by $trigger, credited to $caller (any when null), and its one agent
     * step holds the model's words after one turn.
     */
    private function assertPlain(Run $run, string $trigger, ?string $caller): void
    {
        $this->assertSame('done', $run->status, (string) $run->error);
        $this->assertSame($trigger, $run->triggered_by);
        if ($caller !== null) {
            $this->assertSame($caller, $run->caller);
        }
        $step = $this->agentStep($run);
        $this->assertSame('out', $step->port);
        $this->assertAnswered($step);
        $this->assertSame(1, $step->output['turns']);
    }
}
