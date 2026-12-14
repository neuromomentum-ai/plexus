<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Prompts\Prompt;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\AgentSpec;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Console\Examples;
use NeuroMomentum\Plexus\Console\RunFlow;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ReadFeed;
use PDOException;
use ReflectionProperty;
use Symfony\Component\Console\Output\BufferedOutput;

class ExamplesCommandTest extends TestCase
{
    use RefreshDatabase;
    use WithoutChainMigration;

    private const string QUESTION = 'Are you sure you want to run this command?';

    private const string FIRST_RUN = <<<'TEXT'
        decide: version 1 imported as a draft. A version that calls a model needs a passed evaluation.
        hello: version 1 imported and activated.
        news: left out until the tool read_feed is registered.
        read: no tool is registered as "read_feed"
        Register it where your application boots:
          \NeuroMomentum\Plexus\Facades\Plexus::tool('read_feed', \NeuroMomentum\Plexus\Tools\ReadFeed::class, '1');
        Name the feed it reads, laravel, under 'feeds' in config/plexus.php. Then run plexus:examples again.

        Try them:
          php artisan plexus:run hello --input="Hi"
          # a draft, with a model's key in .env:
          php artisan plexus:run decide 1 --input="What do you build?"

        TEXT;

    private const string WITH_THE_TOOL = <<<'TEXT'
        decide: version 1 imported as a draft. A version that calls a model needs a passed evaluation.
        hello: version 1 imported and activated.
        news: version 1 imported as a draft. A version that calls a model needs a passed evaluation.

        Try them:
          php artisan plexus:run hello --input="Hi"
          # a draft, with a model's key in .env:
          php artisan plexus:run decide 1 --input="What do you build?"
          # a draft, with a model's key in .env and the feed laravel named in config/plexus.php.
          # It waits for a yes on the run's page, and goes on after it where the scheduler and a queue worker run:
          php artisan plexus:run news 1

        TEXT;

    /** @var list<string> the files this test made, and their directory last */
    private array $made = [];

    protected function tearDown(): void
    {
        foreach ($this->made as $path) {
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        parent::tearDown();
    }

    /** Registers the tool as a host does. */
    private function withTheFeedTool(): void
    {
        $this->app->make(Plexus::class)->tool('read_feed', ReadFeed::class, '1');
    }

    /** @return array{int, string} the command's exit code and what it printed, an error's line in its colours */
    private function examples(): array
    {
        $output = new BufferedOutput(decorated: true);

        return [Artisan::call('plexus:examples', [], $output), $output->fetch()];
    }

    private static function error(string $line): string
    {
        return "\e[37;41m{$line}\e[39;49m\n";
    }

    private function flow(string $slug): Flow
    {
        return Flow::query()->where('slug', $slug)->sole();
    }

    /** @return list<array<string, mixed>> every row of this table as the database holds it */
    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
    }

    /** A flow `hello` as a person of the application makes it: two versions, the first active, settings and cases. */
    private function makeOurOwnHello(): void
    {
        $file = json_decode(file_get_contents(__DIR__.'/../../examples/hello.json'), true);
        $cases = json_decode(file_get_contents(__DIR__.'/../../examples/decide.json'), true)['cases'];
        $plexus = $this->app->make(Plexus::class);
        $file['flow'] = ['slug' => 'hello', 'name' => 'Our own hello', 'settings' => ['budget' => ['day' => 2.5, 'month' => 20, 'usd_rate' => 1, 'currency' => 'USD']]];
        foreach (['Ours.', 'Ours, again.'] as $text) {
            $file['version']['graph']['nodes'][1]['config']['text'] = $text;
            $plexus->import($file);
        }
        $this->flow('hello')->versions()->where('number', 1)->sole()->activate();
        $plexus->cases('hello', $cases);
    }

    /** @return array{array<string, mixed>, list<array<string, mixed>>} the rows of the flow `hello` and of its versions */
    private function helloAsStored(): array
    {
        $flow = (array) DB::table('plexus_flows')->where('slug', 'hello')->sole();

        return [$flow, array_values(array_filter($this->rows('plexus_versions'), fn (array $version) => $version['flow_id'] === $flow['id']))];
    }

    /** Does this once, right after the command has looked for a flow `hello`. */
    private function onceHelloWasLookedFor(Closure $then): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $then) {
            if (! $done && str_contains($query->sql, 'exists') && str_contains($query->sql, 'plexus_flows') && $query->bindings === ['hello']) {
                $done = true;
                $then();
            }
        });
    }

    /**
     * The command reading these files in place of the package's own.
     *
     * @param  array<string, ?string>  $files  contents by file name; null makes a link to nothing
     */
    private function shipping(array $files): void
    {
        $directory = sys_get_temp_dir().'/plexus-examples-'.bin2hex(random_bytes(6));
        mkdir($directory);
        foreach ($files as $name => $content) {
            $content === null ? symlink("{$directory}/nothing", "{$directory}/{$name}") : file_put_contents("{$directory}/{$name}", $content);
            $this->made[] = "{$directory}/{$name}";
        }
        $this->made[] = $directory;

        $this->app->make(Kernel::class)->registerCommand(new class($directory) extends Examples
        {
            public function __construct(private readonly string $shipped)
            {
                parent::__construct();
            }

            protected function directory(): string
            {
                return $this->shipped;
            }
        });
    }

    // Fails without: the import of every file, and the activation of the version the gate lets through.
    public function test_it_brings_in_every_example_and_activates_the_one_that_calls_no_model(): void
    {
        $this->withTheFeedTool();

        $this->assertSame([0, self::WITH_THE_TOOL], $this->examples());

        $this->assertSame(3, Flow::query()->count());
        $this->assertSame(1, $this->flow('hello')->activeVersion->number);
        foreach (['decide', 'news'] as $slug) {
            $this->assertNull($this->flow($slug)->active_version_id);
            $this->assertSame([[1, 'draft']], $this->flow($slug)->versions()->get()->map(fn (Version $version) => [$version->number, $version->state])->all());
        }
        $this->assertSame([0, 0, 0], [Run::query()->count(), Evaluation::query()->count(), Thread::query()->count()]);
        // The history of the cases names who brought them in.
        $this->assertSame('console', $this->flow('decide')->caseChanges()->sole()->via);
    }

    // Fails without: the lines that leave an example out for the tool read_feed, and the command's success after them.
    public function test_without_read_feed_it_leaves_news_out_says_what_to_add_and_succeeds(): void
    {
        $this->assertSame([0, self::FIRST_RUN], $this->examples());

        $this->assertSame(['decide', 'hello'], Flow::query()->orderBy('slug')->pluck('slug')->all());
        $this->assertSame(2, Version::query()->count());
    }

    // Fails without: each file being looked at again in every run, and the lines of Try them kept to the flows of this run.
    public function test_once_the_tool_is_registered_a_second_run_brings_news_in_and_leaves_the_others(): void
    {
        // Registered by the printed line itself, in the namespace of a provider that imports nothing.
        preg_match('/^  (\S+::tool\(.+\);)$/m', $this->examples()[1], $line);
        eval("namespace App\\Providers; {$line[1]}");

        [$code, $printed] = $this->examples();

        $this->assertSame(0, $code);
        $this->assertStringStartsWith(
            "decide: already here, left as it is.\nhello: already here, left as it is.\nnews: version 1 imported as a draft. ",
            $printed,
        );
        $this->assertStringContainsString('plexus:run news 1', $printed);
        $this->assertStringNotContainsString('plexus:run hello', $printed);
        $this->assertStringNotContainsString('plexus:run decide', $printed);
        $this->assertSame(1, $this->flow('news')->versions()->count());
        $this->assertSame(3, Version::query()->count());
    }

    // Fails without: the question whether a flow of the file's slug is there, and Try them only where a flow was made.
    public function test_a_second_run_stores_nothing_and_says_so_for_each(): void
    {
        $this->withTheFeedTool();
        $this->examples();
        $before = [$this->rows('plexus_flows'), $this->rows('plexus_versions')];

        $this->assertSame(
            [0, "decide: already here, left as it is.\nhello: already here, left as it is.\nnews: already here, left as it is.\n"],
            $this->examples(),
        );

        $this->assertSame($before, [$this->rows('plexus_flows'), $this->rows('plexus_versions')]);
    }

    // Fails without: leaving a flow of an example's slug alone, whatever it holds.
    public function test_a_flow_of_an_examples_slug_that_somebody_made_is_left_as_it_is(): void
    {
        $this->makeOurOwnHello();
        $before = $this->helloAsStored();
        $this->assertCount(2, $before[1]);

        [$code, $printed] = $this->examples();

        $this->assertSame(0, $code);
        $this->assertStringContainsString("hello: already here, left as it is.\n", $printed);
        $this->assertStringNotContainsString('plexus:run hello', $printed);
        $this->assertSame($before, $this->helloAsStored());
    }

    // Fails without: undoing an import that did not make the flow.
    public function test_a_flow_made_between_the_look_and_the_import_is_left_as_it_is(): void
    {
        $before = null;
        $this->onceHelloWasLookedFor(function () use (&$before) {
            $this->makeOurOwnHello();
            $before = $this->helloAsStored();
        });

        [$code, $printed] = $this->examples();

        $this->assertSame(0, $code);
        $this->assertStringContainsString("\nhello: already here, left as it is.\nnews: left out ", $printed);
        $this->assertStringNotContainsString('plexus:run hello', $printed);
        $this->assertNotNull($before);
        $this->assertSame($before, $this->helloAsStored());
    }

    // Fails without: catching the unique index's refusal, the import's answer where another made the flow at the same moment.
    public function test_a_second_run_at_the_same_moment_says_already_here_and_goes_on(): void
    {
        // An import that read before the other's commit finds no flow and meets the index: this one, once `late`.
        $plexus = new class($this->app->make(Registry::class), $this->app->make(Portable::class), $this->app->make(Interpreter::class)) extends Plexus
        {
            public bool $late = false;

            public function importWith(array $file, bool $carry = true, ?string $author = null): array
            {
                if ($this->late && $file['flow']['slug'] === 'hello') {
                    DB::table('plexus_flows')->insert(['slug' => 'hello', 'name' => 'Hello', 'settings' => '{}']);
                }

                return parent::importWith($file, $carry, $author);
            }
        };
        $this->app->instance(Plexus::class, $plexus);
        $before = null;
        $this->onceHelloWasLookedFor(function () use (&$before, $plexus) {
            $this->makeOurOwnHello();
            $before = $this->helloAsStored();
            $plexus->late = true;
        });

        [$code, $printed] = $this->examples();

        $this->assertSame(0, $code);
        $this->assertStringContainsString("\nhello: already here, left as it is.\nnews: left out ", $printed);
        $this->assertNotNull($before);
        $this->assertSame($before, $this->helloAsStored());
    }

    // Fails without: the look for the flow after a unique index's refusal, which may be one of the application's own tables.
    public function test_a_refusal_of_an_index_of_the_applications_own_is_let_out_and_stores_nothing_of_the_file(): void
    {
        Flow::created(function (Flow $flow) {
            if ($flow->slug === 'hello') {
                DB::table('plexus_flows')->insert(['slug' => 'decide', 'name' => 'Again', 'settings' => '{}']);
            }
        });

        try {
            $this->examples();
            $this->fail('The exception was kept in.');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(['decide'], Flow::query()->pluck('slug')->all());
        }
    }

    /** Gives Plexus a SQLite file of its own, outside the test's transaction, with a second connection to it. */
    private function onAFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'plexus');
        $this->made[] = $file;
        $sqlite = ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => true, 'journal_mode' => 'WAL'];
        config(['database.connections.plexus_file' => $sqlite, 'database.connections.plexus_writer' => $sqlite, 'plexus.connection' => 'plexus_file']);
        $this->artisan('migrate', ['--database' => 'plexus_file'])->assertExitCode(0);
    }

    /**
     * Runs the command on a SQLite file, outside the test's transaction, beside another connection that writes a flow
     * of its own after the import's first read of `hello`, in this many attempts: SQLite then refuses the insert at once.
     *
     * @return array{?int, string, list<string>, int} the exit code or null, what was printed or thrown, the slugs stored, the writes
     */
    private function besideAWriter(int $attempts): array
    {
        $this->onAFile();

        $writes = 0;
        $fresh = false;
        Event::listen(function (TransactionBeginning $begun) use (&$fresh) {
            $fresh = $fresh || ($begun->connectionName === 'plexus_file' && $begun->connection->transactionLevel() === 1);
        });
        DB::listen(function (QueryExecuted $query) use (&$writes, &$fresh, $attempts) {
            $reads = $query->connectionName === 'plexus_file' && $query->connection->transactionLevel() > 0 && $query->bindings === ['hello'];
            if ($reads && $fresh && $writes < $attempts) {
                $fresh = false;
                $writes++;
                DB::connection('plexus_writer')->table('plexus_flows')->insert(['slug' => "other-{$writes}", 'name' => 'Other', 'settings' => '{}']);
            }
        });

        try {
            [$code, $printed] = $this->examples();
        } catch (PDOException $error) {
            [$code, $printed] = [null, $error->getMessage()];
        }
        $slugs = DB::connection('plexus_file')->table('plexus_flows')->whereNotLike('slug', 'other-%')->orderBy('slug')->pluck('slug')->all();
        DB::purge('plexus_file');
        DB::purge('plexus_writer');

        return [$code, $printed, $slugs, $writes];
    }

    // Fails without: the further attempts of the import's transaction.
    public function test_an_import_that_another_connections_write_stops_is_tried_again(): void
    {
        [$code, $printed, $slugs, $writes] = $this->besideAWriter(1);

        $this->assertSame([0, self::FIRST_RUN], [$code, $printed]);
        $this->assertSame([['decide', 'hello'], 1], [$slugs, $writes]);
    }

    // Fails without: an end to the attempts, after which the database's refusal comes out.
    public function test_a_database_that_stays_locked_comes_out_after_three_attempts(): void
    {
        [$code, $thrown, $slugs, $writes] = $this->besideAWriter(10);

        $this->assertNull($code);
        $this->assertStringContainsString('database is locked', $thrown);
        $this->assertSame([['decide'], 3], [$slugs, $writes]);
    }

    // Fails without: the activation kept to a flow this run made.
    public function test_a_draft_of_an_examples_slug_made_before_is_not_activated(): void
    {
        $this->artisan('plexus:import', ['file' => __DIR__.'/../../examples/hello.json'])->assertExitCode(0);

        $this->assertStringContainsString("hello: already here, left as it is.\n", $this->examples()[1]);

        $this->assertNull($this->flow('hello')->active_version_id);
        $this->assertSame('draft', $this->flow('hello')->versions()->sole()->state);
    }

    // Fails without: confirmToProceed() ahead of the first import, and the failure after a no.
    public function test_in_production_it_asks_first_and_a_no_stores_nothing(): void
    {
        $this->app['env'] = 'production';
        // Laravel turns the question a test can answer on only in a command run while the environment is `testing`.
        $fallback = new ReflectionProperty(Prompt::class, 'shouldFallback');
        $was = $fallback->getValue();
        Prompt::fallbackWhen(true);

        try {
            $this->artisan('plexus:examples')->expectsConfirmation(self::QUESTION, 'no')->assertExitCode(1);
            $this->assertSame(0, Flow::query()->count());

            $this->artisan('plexus:examples')->expectsConfirmation(self::QUESTION, 'yes')->assertExitCode(0);
            $this->assertSame(2, Flow::query()->count());
        } finally {
            $fallback->setValue(null, $was);
        }
    }

    // Fails without: the option --force.
    public function test_with_force_it_asks_nothing_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('plexus:examples', ['--force' => true])
            ->doesntExpectOutputToContain('APPLICATION IN PRODUCTION')
            ->assertExitCode(0);

        $this->assertSame(2, Flow::query()->count());
    }

    // Fails without: the command leaving every version unplayed, the ones that call a model too.
    public function test_it_calls_no_model_and_needs_no_key(): void
    {
        config(['ai.providers' => array_map(fn (array $provider) => ['key' => null] + $provider, config('ai.providers'))]);
        // A caller with no answer: any model call would throw, and is kept.
        $caller = new FakeCaller;
        $this->app->instance(Caller::class, $caller);
        Http::fake();
        $this->withTheFeedTool();

        $this->assertSame(0, $this->examples()[0]);

        $this->assertSame([], $caller->specs);
        Http::assertNothingSent();
        $this->assertSame(3, Flow::query()->count());
    }

    // Fails without: the lines under Try them being commands that run as they stand, on the version this run made.
    public function test_each_line_it_prints_under_try_them_runs_as_printed(): void
    {
        $this->withTheFeedTool();
        [, $printed] = $this->examples();
        preg_match_all('/^  php artisan (.+)$/m', $printed, $commands);
        $this->assertCount(3, $commands[1]);
        [$hello, $decide, $news] = $commands[1];

        config(['plexus.feeds' => ['laravel' => 'https://laravel.test/feed'], 'plexus.queue.connection' => 'database']);
        $item = '<item><title>A fresh item</title><link>https://laravel.test/one</link><pubDate>'.now()->subHour()->toRssString().'</pubDate></item>';
        Http::fake(['laravel.test/*' => Http::response("<rss version=\"2.0\"><channel>{$item}</channel></rss>")]);
        $answer = fn (AgentSpec $spec) => new AgentResult('A digest.', match (true) {
            isset($spec->schema['properties']['verdict']) => ['verdict' => 'pass', 'reason' => 'It is true to the items.'],
            isset($spec->schema['properties']['kind']) => ['kind' => 'answer', 'lang' => 'en', 'text' => 'Agent flows.'],
            default => null,
        }, [], 'stop', new Usage('openai', 'm1', 10, 5));
        $this->app->instance(Caller::class, new FakeCaller(...array_fill(0, 10, $answer)));

        $this->assertSame([0, "Hello from Plexus.\n"], [Artisan::call($hello), Artisan::output()]);
        $this->assertSame([0, "Agent flows.\n"], [Artisan::call($decide), Artisan::output()]);
        $code = Artisan::call($news);
        $run = Run::query()->where('flow_id', $this->flow('news')->getKey())->sole();
        $this->assertSame(
            [0, strtr(RunFlow::WAITING, ['{id}' => (string) $run->getKey(), '{node}' => 'review'])."\n"],
            [$code, Artisan::output()],
        );
    }

    // Fails without: a file that cannot be read being told by its name and passed over, and a note printed as plexus:import does.
    public function test_a_file_that_is_no_example_is_told_by_its_name_and_the_next_one_is_brought_in(): void
    {
        $fourth = json_decode(file_get_contents(__DIR__.'/../../examples/hello.json'), true);
        $fourth['flow']['slug'] = 'fourth';
        $fourth['version']['graph']['nodes'][1]['config']['text'] = '{{ nodes.gone.text }}';
        $this->shipping([
            'a.json' => '{"plexus": 1,',
            'a2.json' => null,
            'b.json' => '{"plexus": 1, "flow": {"name": "No slug"}, "version": {"graph": {"nodes": []}}}',
            'c.json' => '{"plexus": 2, "flow": {"slug": "third", "name": "Third"}}',
            'd.json' => json_encode($fourth),
        ]);

        [$code, $printed] = $this->examples();

        $this->assertSame(0, $code);
        $unread = self::error('The file cannot be read as JSON.');
        $this->assertStringStartsWith(
            self::error('a.json: not imported.').$unread.self::error('a2.json: not imported.').$unread
            .self::error('b.json: not imported.')."\e[37;41mflow.slug ",
            $printed,
        );
        // The lines of a fourth example end the output: it has none of its own to try.
        $this->assertStringEndsWith(
            self::error('third: not imported.').self::error('plexus must be 1').self::error('version.graph must be an object')
            ."fourth: version 1 imported and activated.\nNote: end reads nodes.gone.text, and the graph has no node gone.\n",
            $printed,
        );
        $this->assertSame(['fourth'], Flow::query()->pluck('slug')->all());
    }

    // Fails without: the failure where the package holds no example.
    public function test_a_package_without_its_examples_says_so_and_fails(): void
    {
        $this->shipping([]);

        $this->assertSame([1, self::error("The package's examples were not found.")], $this->examples());
    }

    // Fails without: an activation that writes no listener's row where the chain's migration has not run.
    public function test_it_brings_them_in_before_the_chains_migration_has_run_too(): void
    {
        $this->withoutChainMigration(function () {
            $this->assertSame([0, self::FIRST_RUN], $this->examples());
            $this->assertSame(1, $this->flow('hello')->activeVersion->number);
        });
    }

    /** @return Closure(int): void refuses the activation of `hello` as a lock would, this many times from now on */
    private function lockedAtTheActivation(): Closure
    {
        $left = 0;
        Flow::updating(function (Flow $flow) use (&$left) {
            if ($flow->slug === 'hello' && $flow->isDirty('active_version_id') && $left > 0) {
                $left--;
                throw new QueryException('plexus_file', 'update "plexus_flows"', [], new PDOException('database is locked'));
            }
        });

        return function (int $times) use (&$left): void {
            $left = $times;
        };
    }

    // Fails without: the activation inside the import's transaction, whose attempts are its own too.
    public function test_an_activation_that_a_lock_stops_is_tried_again(): void
    {
        $this->onAFile();
        $this->lockedAtTheActivation()(2);

        $this->assertSame([0, self::FIRST_RUN], $this->examples());
        $this->assertSame(1, $this->flow('hello')->activeVersion->number);

        DB::purge('plexus_file');
    }

    // Fails without: the import undone with an activation that fails, so that the next run does not find a draft it leaves alone.
    public function test_an_example_whose_activation_stays_locked_is_not_stored_and_the_next_run_brings_it_in(): void
    {
        $this->onAFile();
        $locked = $this->lockedAtTheActivation();

        $locked(3);
        try {
            $this->examples();
            $this->fail('The lock did not come out.');
        } catch (PDOException $error) {
            $this->assertStringContainsString('database is locked', $error->getMessage());
        }
        $this->assertSame(['decide'], Flow::query()->pluck('slug')->all());

        $this->assertStringContainsString("hello: version 1 imported and activated.\n", $this->examples()[1]);

        DB::purge('plexus_file');
    }
}
