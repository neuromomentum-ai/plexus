<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use App\Plexus\StampNode;
use App\Plexus\TallyNode;
use App\Providers\PlexusServiceProvider;
use App\Tools\OrderStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Console\Scheduling\ScheduleRunCommand;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\MySqlConnection;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Illuminate\Testing\TestResponse;
use Mockery;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\EnvironmentKeys;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Agents\ProviderKeys;
use NeuroMomentum\Plexus\Dashboard\CaseWriting;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\JsonBody;
use NeuroMomentum\Plexus\Dashboard\OfferWriting;
use NeuroMomentum\Plexus\Dashboard\Resources\ChainResource;
use NeuroMomentum\Plexus\Dashboard\Resources\FenceResource;
use NeuroMomentum\Plexus\Dashboard\Resources\ListenerResource;
use NeuroMomentum\Plexus\Dashboard\Resources\RunResource;
use NeuroMomentum\Plexus\Dashboard\Resources\SettingsResource;
use NeuroMomentum\Plexus\Dashboard\Resources\TriggerResource;
use NeuroMomentum\Plexus\Dashboard\Resources\WaitResource;
use NeuroMomentum\Plexus\Dashboard\RunNow;
use NeuroMomentum\Plexus\Dashboard\ScheduleWriting;
use NeuroMomentum\Plexus\Dashboard\SettingsWriting;
use NeuroMomentum\Plexus\Dashboard\ToolLimitsWriting;
use NeuroMomentum\Plexus\Dashboard\TriggerModeWriting;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Engine\ModelSettings;
use NeuroMomentum\Plexus\Engine\Prices;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Estimate;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\Fatal;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Exceptions\TurnsDoNotFit;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\Pieces;
use NeuroMomentum\Plexus\Graph\Returns;
use NeuroMomentum\Plexus\History;
use NeuroMomentum\Plexus\Hooks\Config as HooksConfig;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Http\Controllers\CasesController;
use NeuroMomentum\Plexus\Http\Controllers\GoOnController;
use NeuroMomentum\Plexus\Http\Controllers\StartsController;
use NeuroMomentum\Plexus\Http\Controllers\WaitsController;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Mail\Digest;
use NeuroMomentum\Plexus\Mail\FailedMail;
use NeuroMomentum\Plexus\Mail\Pages;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Message;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Entry;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\Fields;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\TransformNode;
use NeuroMomentum\Plexus\Offers\Config as OffersConfig;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Offers\Tokens as AgentTokens;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\CronWords;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\Schedules;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Runs\HaltPlace;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\WaitAnswer;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Support\BearerToken;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\OrderPaid;
use NeuroMomentum\Plexus\Tests\Support\ReadsTheMark;
use NeuroMomentum\Plexus\Tests\Support\ScheduledFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\LimitedTool;
use NeuroMomentum\Plexus\Tools\ReadFeed;
use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\Fired;
use NeuroMomentum\Plexus\Triggers\Firings;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Pending;
use NeuroMomentum\Plexus\Triggers\Trigger;
use NeuroMomentum\Plexus\VersionCopies;
use PHPUnit\Framework\AssertionFailedError;

/** Keeps the documentation honest: what it shows is the fixture, the registry, the console and code that runs. */
class DocumentationTest extends TestCase
{
    use ApprovalFlow;
    use ListeningFlow;
    use ReadsTheMark;
    use RefreshDatabase;
    use ScheduledFlow;
    use TakesInput;

    /** The tests of the webhooks that call the address have hooks on at `hooks`: the route is registered at boot. */
    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        if (str_starts_with($this->name(), 'test_the_webhooks_')) {
            $app['config']->set('plexus.hooks', ['path' => 'hooks']);
        }
    }

    // Fails without: the part "A failed run goes on", with the call and every sentence a run that cannot go on is told.
    public function test_the_background_runs_page_says_how_a_run_goes_on_and_quotes_each_reason(): void
    {
        $part = $this->between('### A failed run goes on', "\n### ", 'docs/guides/background-runs.md');

        $call = new \ReflectionMethod(Plexus::class, 'goOn');
        $given = array_map(fn (\ReflectionParameter $of) => implode('|', array_map(class_basename(...), explode('|', (string) $of->getType())))." \${$of->getName()}", $call->getParameters());
        $this->assertStringContainsString('Plexus::goOn('.implode(', ', $given).'): '.class_basename((string) $call->getReturnType()), $part);
        $this->assertStringContainsString('`'.CannotGoOn::class.'`', $part);

        foreach ((new \ReflectionClass(CannotGoOn::class))->getMethods(\ReflectionMethod::IS_STATIC) as $maker) {
            if ($maker->class !== CannotGoOn::class) {
                continue;
            }
            $named = ['limit' => [50], 'taken' => [804], 'ended' => ['give_up']][$maker->name] ?? [];
            $why = $maker->invoke(null, ...$named);
            $this->assertStringContainsString("`{$why->reason}`", $part);
            $this->assertStringContainsString($why->getMessage(), $part);
        }
    }

    // Fails without: the route that sends a run on on the dashboard's page, with its refusal and the two abilities.
    public function test_the_dashboard_page_names_the_route_that_sends_a_run_on_and_its_two_abilities(): void
    {
        $part = $this->between('### A run that goes on', "\n### ", 'docs/guides/dashboard.md');

        $route = app('router')->getRoutes()->getByName('plexus.api.runs.go-on');
        $this->assertStringContainsString($route->methods()[0].' '.strstr($route->uri(), 'api/'), $part);
        $said = (new \ReflectionClassConstant(GoOnController::class, 'FORBIDDEN'))->getValue();
        foreach (["`{$said}`", '`runPlexus`', '`approvePlexus`'] as $words) {
            $this->assertStringContainsString($words, $part);
        }
    }

    // Fails without: the part on the kept states, with each place a run can go on from.
    public function test_the_run_records_page_names_the_kept_states_and_their_places(): void
    {
        $part = $this->between('**The kept states.**', "\n**", 'docs/reference/run-records.md');

        $this->assertStringContainsString('`plexus_halts`', $part);
        foreach (array_filter((new \ReflectionClass(HaltPlace::class))->getConstants(), is_string(...)) as $place) {
            $this->assertStringContainsString("`{$place}`", $part);
        }
    }

    // Fails without: what the housekeeping page says of a kept state's end, its masking and a host that erases it.
    public function test_the_housekeeping_page_says_the_kept_states_go_with_their_runs_and_are_not_masked(): void
    {
        $part = $this->between('**The kept states.**', "\n\n", 'docs/reference/housekeeping.md');

        $this->assertStringContainsString('`plexus_halts`', $part);
        $this->assertStringContainsString('with their runs', $part);
        $this->assertStringContainsString('not masked', $part);
        $this->assertStringContainsString('erases a run', $part);
    }

    // Fails without: the part "Going back to 0.6.0" of the installation page, with what 0.6.0 does not know.
    public function test_the_installation_page_says_what_to_do_before_going_back_to_0_6_0(): void
    {
        $part = $this->between('## Going back to 0.6.0', "\n## ", 'docs/reference/installation.md');

        foreach (['`'.class_basename(GoOnRun::class).'`', '`plexus_halts`', '`'.RunStatus::QUEUED.'`'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    /** A file of the repository, by its path from the root. */
    private function page(string $path = 'README.md'): string
    {
        $text = file_get_contents(__DIR__.'/../../'.$path);
        $this->assertNotFalse($text, "There is no {$path}.");

        return $text;
    }

    /** Every documentation file in one text, for words that must be said in none of them. */
    private function documentation(): string
    {
        return implode("\n", array_map(fn (string $file) => $this->page($file), $this->documentationFiles()));
    }

    /**
     * The files the documentation is made of, from the root, ROADMAP.md among them; docs/roadmap.md, the notes and the
     * plans are not.
     */
    private function documentationFiles(): array
    {
        $root = realpath(__DIR__.'/../../');
        $files = ['README.md'];
        foreach (['CONTRIBUTING.md', 'SECURITY.md', 'CHANGELOG.md', 'ROADMAP.md'] as $name) {
            if (is_file($root.'/'.$name)) {
                $files[] = $name;
            }
        }

        $pages = [];
        if (is_dir($root.'/docs')) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/docs', \FilesystemIterator::SKIP_DOTS)) as $found) {
                $relative = substr($found->getPathname(), strlen($root) + 1);
                if ($found->getExtension() === 'md'
                    && ! in_array($relative, ['docs/roadmap.md', 'docs/laravel-ai-notes.md'], true)
                    && ! str_starts_with($relative, 'docs/superpowers/')) {
                    $pages[] = $relative;
                }
            }
        }
        sort($pages);

        return array_merge($files, $pages);
    }

    /**
     * GitHub's slug of a heading: lower case, only letters, digits, spaces, hyphens and underscores, spaces as hyphens.
     */
    public static function anchor(string $heading): string
    {
        $heading = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $heading);

        return str_replace(' ', '-', preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower($heading)));
    }

    /**
     * The slugs of a page's headings in order, a repeated one suffixed -1, -2; headings in fenced blocks do not count.
     */
    private function slugs(string $markdown): array
    {
        $markdown = preg_replace('/^```.*?^```/ms', '', $markdown);
        preg_match_all('/^#{1,6} +(.+?) *#*$/m', $markdown, $headings);

        $seen = [];
        $slugs = [];
        foreach ($headings[1] as $heading) {
            $slug = self::anchor($heading);
            $slugs[] = isset($seen[$slug]) ? $slug.'-'.$seen[$slug]++ : $slug;
            $seen[$slug] ??= 1;
        }

        return $slugs;
    }

    /** The targets of the links of a page, outside fenced blocks, the images' too. */
    private function linkTargets(string $markdown): array
    {
        $markdown = preg_replace('/^```.*?^```/ms', '', $markdown);
        preg_match_all('/\]\(([^)\s]+)(?:\s+"[^"]*")?\)/', $markdown, $found);

        return $found[1];
    }

    /**
     * The files docs/README.md links to, as paths from the root; links to other sites and to its own headings do not
     * count.
     */
    private function indexed(string $index): array
    {
        $files = [];
        foreach ($this->linkTargets($index) as $target) {
            $path = explode('#', $target, 2)[0];
            if ($path !== '' && ! preg_match('/^(https?:|mailto:)/', $path)) {
                $files[] = $this->resolve('docs/README.md', $path);
            }
        }

        return $files;
    }

    /** A link's path, from the file that holds it, as a path from the root. */
    private function resolve(string $from, string $path): string
    {
        $parts = [];
        foreach (explode('/', dirname($from).'/'.rawurldecode($path)) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    /**
     * The fenced blocks that follow an HTML comment of the given kind in any documentation file, as [comment argument
     * => [language, body]].
     */
    private function marked(string $kind): array
    {
        $pages = [];
        foreach ($this->documentationFiles() as $file) {
            $pages[$file] = $this->page($file);
        }

        return $this->markedIn($kind, $pages);
    }

    /** The same over given pages [path => markdown]; a name used twice for one kind fails, naming both files. */
    private function markedIn(string $kind, array $pages): array
    {
        $blocks = [];
        $where = [];
        foreach ($pages as $file => $text) {
            preg_match_all('/<!-- '.$kind.': (.+?) -->\n```(\w+)\n(.*?)\n```/s', $text, $found, PREG_SET_ORDER);
            foreach ($found as [, $argument, $language, $body]) {
                if (isset($where[$argument])) {
                    $this->fail("The {$kind} {$argument} is in both {$where[$argument]} and {$file}.");
                }
                $where[$argument] = $file;
                $blocks[$argument] = [$language, $body];
            }
        }

        return $blocks;
    }

    private function sample(string $name): string
    {
        $blocks = $this->marked('sample');
        $this->assertArrayHasKey($name, $blocks, "The documentation has no sample called {$name}.");

        return preg_replace('/^<\?php\s*/', '', $blocks[$name][1]);
    }

    private function answer(string $text, ?array $structured = null): AgentResult
    {
        return new AgentResult($text, $structured, [], 'stop', new Usage('anthropic', 'm1', 1, 1));
    }

    public function test_the_worked_example_is_the_fixture_file_as_it_is()
    {
        $blocks = $this->markedIn('file', ['docs/a-worked-example.md' => $this->page('docs/a-worked-example.md')]);

        $this->assertArrayHasKey('tests/fixtures/decide.json', $blocks);
        $this->assertSame(trim(file_get_contents(__DIR__.'/../fixtures/decide.json')), trim($blocks['tests/fixtures/decide.json'][1]));
        $this->assertSame(
            json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true),
            json_decode($blocks['tests/fixtures/decide.json'][1], true),
        );
    }

    public function test_the_case_set_shown_is_the_fixture_and_a_valid_set()
    {
        $blocks = $this->marked('file');

        $this->assertArrayHasKey('tests/fixtures/decide.cases.json', $blocks);
        $this->assertSame(trim(file_get_contents(__DIR__.'/../fixtures/decide.cases.json')), trim($blocks['tests/fixtures/decide.cases.json'][1]));
        CaseSet::fromArray(json_decode($blocks['tests/fixtures/decide.cases.json'][1], true), $this->app->make(Registry::class));
    }

    public function test_the_checks_table_lists_exactly_the_registered_checks_with_their_options()
    {
        $registry = $this->app->make(Registry::class);
        preg_match_all('/^\| `([a-z_]+)` \| (.+?) \|/m', $this->between('### The checks', '### Good and bad examples', 'docs/guides/evaluating.md'), $rows, PREG_SET_ORDER);

        $listed = array_column($rows, 1);
        $registered = $registry->checks();
        sort($listed);
        $this->assertSame($registered, $listed);

        foreach ($rows as [, $check, $options]) {
            preg_match_all('/`([a-z_]+)`/', $options, $names);
            $this->assertSame($registry->checkRequires($check), $names[1], "The options of {$check}.");
        }
    }

    public function test_the_node_table_lists_exactly_the_registered_types_with_their_ports()
    {
        $registry = $this->app->make(Registry::class);
        preg_match_all('/^\| `([a-z.]+)` \| (.+?) \|/m', $this->between('## Node types', '### ', 'docs/reference/node-types.md'), $rows, PREG_SET_ORDER);

        $listed = array_column($rows, 1);
        $registered = $registry->types();
        sort($listed);
        sort($registered);
        $this->assertSame($registered, $listed);

        foreach ($rows as [, $type, $ports]) {
            if ($type === 'condition') {
                continue;
            }
            preg_match_all('/`([a-z]+)`/', $ports, $names);
            $this->assertSame($registry->nodeType($type)->ports([]), $names[1], "The ports of {$type}.");
        }

        foreach ($registered as $type) {
            $this->assertStringContainsString("### `{$type}`", $this->page('docs/reference/node-types.md'), "{$type} has no section.");
        }
    }

    // Fails without: the two sections of the node types page quoting the sentences the nodes write and naming the input's keys.
    public function test_the_trigger_sections_quote_the_problems_and_name_the_inputs_keys()
    {
        $registry = $this->app->make(Registry::class);
        $record = $this->between('### `trigger.record`', '### `trigger.event`', 'docs/reference/node-types.md');
        $event = $this->between('### `trigger.event`', '### `trigger.flow`', 'docs/reference/node-types.md');

        [$unknownRecord, $badOn] = $registry->nodeType('trigger.record')->problems(['record' => 'orders']);
        [$unknownEvent] = $registry->nodeType('trigger.event')->problems(['event' => 'order-paid']);

        $this->assertStringContainsString("`{$unknownRecord}`", $record);
        $this->assertStringContainsString("`{$badOn}`", $record);
        $this->assertStringContainsString("`{$unknownEvent}`", $event);
        foreach (['record', 'event', 'key', 'fields', 'changed'] as $key) {
            $this->assertStringContainsString("\"{$key}\":", $record, "The record section does not show {$key}.");
        }
        foreach (['event', 'fields'] as $key) {
            $this->assertStringContainsString("\"{$key}\":", $event, "The event section does not show {$key}.");
        }
    }

    // Fails without: both sections saying what a condition and a window may be, with examples and sentences the nodes agree with
    public function test_the_trigger_sections_say_what_a_condition_and_a_window_may_be()
    {
        $registry = $this->app->make(Registry::class);
        $registry->record('orders', Order::class, ['status', 'total', 'paid_at']);
        $registry->event('order-paid', OrderPaid::class, fn () => []);
        $sections = [
            'trigger.record' => [$this->between('### `trigger.record`', '### `trigger.event`', 'docs/reference/node-types.md'), ['record' => 'orders', 'on' => ['updated']], Conditions::OPERATORS],
            'trigger.event' => [$this->between('### `trigger.event`', '### `trigger.flow`', 'docs/reference/node-types.md'), ['event' => 'order-paid'], ['equals', 'not_equals', 'in', 'contains', 'not_contains']],
        ];

        foreach ($sections as $type => [$text, $config, $operators]) {
            $node = $registry->nodeType($type);
            foreach (['when', 'coalesce_seconds', ...Conditions::OPERATORS] as $name) {
                $this->assertStringContainsString("`{$name}`", $text, "The section of {$type} does not name {$name}.");
            }
            $this->assertStringContainsString('1 to '.Conditions::MOST.' conditions', $text);
            $this->assertStringContainsString('1 to '.Conditions::MOST_IN.' values', $text);
            $this->assertStringContainsString('from '.Trigger::WINDOW_LEAST.' to '.Trigger::WINDOW_MOST, $text);

            // Each operator the node takes has an example, and the node takes every example.
            preg_match_all('/`(\{"field": .+?\})`/', $text, $examples);
            $conditions = array_map(fn (string $example) => json_decode($example, true, flags: JSON_THROW_ON_ERROR), $examples[1]);
            $this->assertEqualsCanonicalizing(['field', ...$operators], array_keys(array_merge(...$conditions)));
            $this->assertSame([], $node->problems($config + ['when' => $conditions]));

            $this->assertStringContainsString("`{$node->problems($config + ['when' => []])[0]}`", $text);
            $this->assertStringContainsString("`{$node->problems($config + ['coalesce_seconds' => 0])[0]}`", $text);
        }

        $unknown = $registry->nodeType('trigger.record')->problems(['when' => [['field' => 'note', 'equals' => 1]]] + $sections['trigger.record'][1]);
        $this->assertStringContainsString("`{$unknown[0]}`", $sections['trigger.record'][0]);
        $changed = $registry->nodeType('trigger.event')->problems(['event' => 'order-paid', 'when' => [['field' => 'total', 'changed' => true]]]);
        $this->assertStringContainsString("`{$changed[0]}`", $sections['trigger.event'][0]);
    }

    // Fails without: the flow trigger's section quoting the node's four problems and naming its settings, its input and what starts nothing.
    public function test_the_flow_trigger_section_says_what_the_node_checks_and_what_a_run_is_given()
    {
        $node = $this->app->make(Registry::class)->nodeType('trigger.flow');
        $section = $this->between('### `trigger.flow`', '### `trigger.mail`', 'docs/reference/node-types.md');
        $sound = ['flow' => 'orders', 'on' => ['done'], 'fields' => ['summary', 'order.id']];

        $problems = [
            ...$node->problems([]),
            ...$node->problems(['fields' => 'summary'] + $sound),
            ...$node->problems(['when' => [['field' => 'total', 'equals' => 1]]] + $sound),
            ...$node->problems(['coalesce_seconds' => 30] + $sound),
        ];
        $this->assertCount(4, $problems);
        foreach ($problems as $problem) {
            $this->assertStringContainsString("`{$problem}`", $section);
        }

        preg_match_all('/`(\{"field": .+?\})`/', $section, $examples);
        $conditions = array_map(fn (string $example) => json_decode($example, true, flags: JSON_THROW_ON_ERROR), $examples[1]);
        $this->assertEqualsCanonicalizing(['field', 'equals', 'not_equals', 'in'], array_keys(array_merge(...$conditions)));
        $this->assertSame([], $node->problems(['when' => $conditions] + $sound));

        foreach (['flow', 'run', 'status', 'failure', 'fields'] as $key) {
            $this->assertStringContainsString("\"{$key}\":", $section, "The section does not show {$key}.");
        }
        foreach (['when', 'coalesce_seconds', ...FlowTrigger::ENDINGS] as $name) {
            $this->assertStringContainsString("`{$name}`", $section);
        }
        $this->assertStringContainsString('1 to '.Conditions::MOST.' conditions', $section);
        $this->assertStringContainsString('at most '.FlowTrigger::MOST_FIELDS, $section);
        foreach (['takes no window', 'a run that an evaluation plays', 'a run of a draft tried from the editor and a run it called', 'a refusal that was not stored', 'a run of `Plexus::run()` that `plexus:prune` closes as abandoned, if it never waited and was never sent on'] as $words) {
            $this->assertStringContainsString($words, $section);
        }
        $this->assertStringContainsString('| `returns` |', $this->page('docs/reference/extending.md'));
    }

    /**
     * The order and its event that the samples on triggers speak of. Answers the list each firing goes into.
     *
     * @return \ArrayObject<int, Fired>
     */
    private function makeTheSamplesApplication(): \ArrayObject
    {
        $this->makeOrdersTable();
        if (! class_exists('App\Models\Order')) {
            eval('namespace App\Models; class Order extends \\'.Order::class.' {}');
            eval('namespace App\Events; class OrderPaid { public function __construct(public \App\Models\Order $order, public float $total) {} }');
        }

        $fired = new \ArrayObject;
        $this->app->extend(Firings::class, fn () => new class($fired) extends Firings
        {
            public function __construct(private readonly \ArrayObject $fired) {}

            public function handle(Fired $fired): array
            {
                $this->fired[] = $fired;

                return [];
            }
        });

        return $fired;
    }

    // Fails without: the guide's samples, inputs, nodes and turn, and each argument of the two calls named in it
    public function test_the_triggers_guide_registers_a_record_and_an_event_as_the_code_takes_them()
    {
        $fired = $this->makeTheSamplesApplication();
        eval($this->sample('name-a-record'));
        eval($this->sample('name-an-event'));

        $order = \App\Models\Order::create(['id' => 4711, 'status' => 'new', 'total' => 129.5]);
        $order->update(['status' => 'paid']);
        event(new \App\Events\OrderPaid($order, 129.5));
        $order->update(['note' => 'Call first']);
        $heard = array_map(fn (Fired $firing) => $firing->input, $fired->getArrayCopy());

        $shown = fn (string $kind) => array_map(fn (array $block) => json_decode($block[1], true, flags: JSON_THROW_ON_ERROR), $this->marked($kind));
        $inputs = $shown('input');
        $this->assertSame([$inputs['record'], $inputs['event']], [$heard[1], $heard[2]]);
        // The turn is that input with the empty text every live run has, and a case set takes it.
        $turn = $shown('turn')['record'];
        $this->assertSame(['text' => ''] + $inputs['record'], $turn);
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $set['cases'][0]['turns'] = [$turn];
        $this->assertSame([$turn], CaseSet::fromArray($set, $this->app->make(Registry::class))->toArray()['cases'][0]['turns']);
        // The guide's condition: a new order goes on, one whose status changed too, one whose note changed does not.
        $this->assertSame(['updated', []], [$heard[3]['event'], $heard[3]['changed']]);
        $condition = $shown('node')['changed'];
        foreach ([0 => 'new', 1 => 'changed', 3 => 'else'] as $at => $port) {
            $this->assertSame($port, $this->app->make(Registry::class)->nodeType('condition')->run($condition['config'], new RunContext($heard[$at]))->port);
        }

        eval($this->sample('name-a-mailbox'));
        $nodes = $shown('node');
        $this->assertSame(['record', 'event', 'gathered', 'flow', 'mail', 'changed'], array_keys($nodes));
        foreach ($nodes as $node) {
            $this->assertSame([], $this->app->make(Registry::class)->nodeType($node['type'])->problems($node['config']));
        }

        // The sample gives its event a version, as the guide tells the reader to from the start.
        $this->assertSame('1', $this->app->make(Registry::class)->eventSource('order-paid')->version());
        // The samples' types are taken as the guide says, and the record's leave its version as its names make it.
        $this->assertSame(['id' => 'integer', 'status' => 'string'], $this->app->make(Registry::class)->recordSource('orders')->types);
        $this->assertSame(['order' => 'integer', 'total' => 'number'], $this->app->make(Registry::class)->eventSource('order-paid')->holds);
        $this->assertSame('App\\Models\\Order|id,status,total', $this->app->make(Registry::class)->recordSource('orders')->version());

        $naming = $this->between('### Naming a record and an event', "\n### ", 'docs/guides/triggers.md');
        foreach (['record', 'event'] as $method) {
            foreach ((new \ReflectionMethod(Plexus::class, $method))->getParameters() as $argument) {
                $this->assertStringContainsString("`{$argument->getName()}`", $naming, "The guide does not say what {$argument->getName()} of Plexus::{$method}() is.");
            }
        }
    }

    // Fails without: the guide and both sections saying which templates read the `text` that a trigger's run lacks
    public function test_the_pages_say_that_a_triggers_run_has_no_text()
    {
        $input = json_decode($this->marked('input')['record'][1], true);
        $this->assertArrayNotHasKey('text', $input);
        $pages = [
            $this->between('### The trigger in a flow', "\n### ", 'docs/guides/triggers.md'),
            $this->between('### `trigger.record`', "\n### ", 'docs/reference/node-types.md'),
            $this->between('### `trigger.event`', "\n### ", 'docs/reference/node-types.md'),
        ];

        foreach (['agent' => 'prompt', 'classify' => 'input'] as $type => $setting) {
            $this->assertSame(['input.text'], $this->app->make(Registry::class)->nodeType($type)->reads([]));
            foreach ($pages as $page) {
                $this->assertStringContainsString('no `text`', $page);
                $this->assertMatchesRegularExpression("/`{$type}`[^.]*`{$setting}`/", $page);
            }
        }

        $this->assertStringContainsString('Give a judge the fields in its `subject`', $pages[0]);

        // The template the guide gives for them says something of the run it shows.
        $this->assertSame(1, preg_match('/`(Order \{\{.+?\}\}\.)`/', $pages[0], $template));
        $this->assertSame('Order 4711 is paid.', Template::render($template[1], new RunContext($input)));
    }

    // Fails without: the guide quoting what a wrong name, field, type, relation or answer says, and the nodes' three problems
    public function test_the_triggers_guide_quotes_the_sentences_of_a_source_as_the_code_writes_them()
    {
        $plexus = $this->app->make(Plexus::class);
        $refused = function (string $name, array $fields) use ($plexus): string {
            try {
                $plexus->record($name, Order::class, $fields);
            } catch (\InvalidArgumentException $fault) {
                return $fault->getMessage();
            }
            $this->fail('The record was registered.');
        };
        $sentences = [$refused('paid orders', ['id']), $refused('orders', []), $refused('orders', ['first name']), $refused('orders', ['id' => 'int'])];

        $registry = $this->app->make(Registry::class);
        array_push($sentences, ...$registry->nodeType('trigger.record')->problems(['record' => 'orders']), ...$registry->nodeType('trigger.event')->problems(['event' => 'order-paid']));

        $this->makeOrdersTable();
        Exceptions::fake();
        $plexus->record('orders', Order::class, ['customer']);
        $plexus->event('order-paid', OrderPaid::class, fn () => 'paid');
        $order = (new Order(['status' => 'new', 'total' => 1]))->setRelation('customer', new Order);
        $order->save();
        event(new OrderPaid($order, 1.0));
        array_push($sentences, ...array_map(fn (\Throwable $fault) => $fault->getMessage(), Exceptions::reported()));

        $this->assertCount(9, $sentences);
        $guide = $this->page('docs/guides/triggers.md');
        foreach ([...$sentences, Listener::NOT_MIGRATED] as $sentence) {
            $this->assertStringContainsString("`{$sentence}`", $guide);
        }
    }

    // Fails without: the guide's modes, the number kept, the command, the cost and the gate of `on`, and its refusal
    public function test_the_triggers_guide_says_what_a_firing_does_in_each_mode_and_how_the_mode_is_set()
    {
        $modes = $this->between('### A new trigger only watches', "\n### ", 'docs/guides/triggers.md');

        preg_match_all('/^\| `(\w+)` \|/m', $modes, $rows);
        $this->assertEqualsCanonicalizing(Mode::ALL, $rows[1]);
        foreach (['`settings.trigger`', '`php artisan plexus:settings follow-up --trigger='.Mode::ON.'`', '`retention_days`', 'costs money', '`triggerPlexus`', 'a firing'] as $said) {
            $this->assertStringContainsString($said, $modes);
        }

        $this->assertStringContainsString('The newest '.Firing::KEPT.' recorded events of each flow are kept.', $modes);
        $this->assertStringContainsString('the newest '.Firing::KEPT.' events', $this->partOfV050("\n### Added\n"));

        // Where the recorded events are read, and when the page shows them.
        $this->assertStringContainsString('It shows both only while the trigger watches and your code names the record or the event as it did when the version was made (see "What a watching trigger recorded" in [The dashboard](dashboard.md)).', $modes);
        $this->assertStringContainsString('**What a watching trigger recorded.**', $this->page('docs/guides/dashboard.md'));

        $again = $this->between('### When it watches again', "\n### ", 'docs/guides/triggers.md');
        $this->assertStringContainsString('`'.Mode::FIXED.'`', $again);
        $this->assertStringContainsString('An event is compared by its `version` alone.', $again);
        // Other fields under an active version: what each mode given to its trigger does then.
        foreach (['A trigger that was on goes back to watching', 'A trigger that was off stays off and records nothing'] as $said) {
            $this->assertStringContainsString($said, $again);
        }
    }

    // Fails without: the sentence on code that is changed back: a trigger that was on is on again with no press and no row of the history
    public function test_the_triggers_guide_says_that_a_source_changed_back_turns_its_trigger_on_again()
    {
        $flow = $this->listening(mode: 'on');
        $name = fn (array $fields) => $this->app->make(Plexus::class)->record('orders', Order::class, $fields);
        $mode = fn () => Mode::of($flow->fresh(), Trigger::of($this->version), $this->app->make(Registry::class));
        $changes = DB::table('plexus_settings_changes')->count();

        $name(['id']);
        $this->assertSame(Mode::TRIAL, $mode());
        $name(['id', 'status', 'total']);
        $this->assertSame([Mode::ON, $changes], [$mode(), DB::table('plexus_settings_changes')->count()]);

        $this->assertStringContainsString("a trigger that was on is on again as soon as that code is deployed, with no one pressing anything and no row in the settings' history", $this->between('### When it watches again', "\n### ", 'docs/guides/triggers.md'));
    }

    // Fails without: the guide's part on conditions: their number and operators, an example its own input meets, how a value is compared
    public function test_the_triggers_guide_says_what_a_condition_is_and_how_a_value_is_compared()
    {
        $part = $this->between('### Only some events start a run', "\n### ", 'docs/guides/triggers.md');
        $this->assertStringContainsString('1 to '.Conditions::MOST.' conditions, and all of them must hold', $part);
        $this->assertStringContainsString('neither records nor counts', $part);

        // The example is met by the update the guide shows, and not by one of another field or to another status.
        $when = json_decode($this->marked('node')['gathered'][1], true)['config']['when'];
        $input = json_decode($this->marked('input')['record'][1], true);
        $this->assertTrue(Conditions::hold($when, $input));
        $this->assertFalse(Conditions::hold($when, ['changed' => ['total']] + $input));
        $this->assertFalse(Conditions::hold($when, array_replace_recursive($input, ['fields' => ['status' => 'void']])));

        $compared = [
            ['a string never equals a number', ['equals' => 129.5], ['total' => '129.50'], false],
            ['`129` and `129.0` are the same', ['equals' => 129], ['total' => 129.0], true],
            ['`not_equals` then holds', ['not_equals' => 0], ['total' => null], true],
            ['A field that the event does not give meets no condition', ['not_equals' => 0], [], false],
        ];
        foreach ($compared as [$sentence, $operator, $fields, $holds]) {
            $this->assertStringContainsString($sentence, $part);
            $this->assertSame($holds, Conditions::hold([['field' => 'total'] + $operator], ['fields' => $fields] + $input), $sentence);
        }
        $this->assertStringContainsString('For a created or a deleted record it always holds', $part);
        $this->assertTrue(Conditions::hold([['field' => 'total', 'changed' => true]], ['event' => 'created', 'changed' => []] + $input));

        $this->assertStringContainsString('other conditions (the same ones in another order too)', $this->between('### When it watches again', "\n### ", 'docs/guides/triggers.md'));
        $this->assertStringContainsString('above 2^53', $this->between('### `trigger.record`', '### `trigger.event`', 'docs/reference/node-types.md'));
    }

    // Fails without: each operator in the guide's part on conditions, and what the two that ask about a text do with letter case, a part of a word and a value that is no text
    public function test_the_triggers_guide_names_every_operator(): void
    {
        $part = $this->between('### Only some events start a run', "\n### ", 'docs/guides/triggers.md');
        foreach (Conditions::OPERATORS as $operator) {
            $this->assertStringContainsString("`{$operator}`", $part);
        }

        $holds = fn (string $operator, string $text, array $fields): bool => Conditions::hold([['field' => 'status', $operator => $text]], ['fields' => $fields]);
        foreach ([
            ['Letter case is ignored, in every alphabet', $holds('contains', 'sąskaita', ['status' => 'SĄSKAITA 1042']), true],
            ['`"contains": "paid"` holds for `unpaid` too', $holds('contains', 'paid', ['status' => 'unpaid']), true],
            ['A value that is no text meets neither', $holds('contains', '1', ['status' => 1]) || $holds('not_contains', '1', ['status' => null]), false],
        ] as [$sentence, $answer, $expected]) {
            $this->assertStringContainsString($sentence, $part);
            $this->assertSame($expected, $answer, $sentence);
        }
    }

    // Fails without: the guide's part on a mail: its two samples, the input they give, and what the same key, a refusal, an empty key and a name nobody registered do
    public function test_the_triggers_guide_tells_how_a_mail_is_handed_over(): void
    {
        Queue::fake();
        $part = $this->between('### When a mail arrives', "\n### ", 'docs/guides/triggers.md');
        $this->assertStringContainsString('Plexus::mailbox(', $this->sample('name-a-mailbox'));
        $this->assertStringContainsString('Plexus::received(', $this->sample('hand-a-mail-over'));

        eval($this->sample('name-a-mailbox'));
        $flow = $this->listeningToMail();
        $mail = (object) ['from' => 'ann@example.com', 'to' => 'support@example.com', 'subject' => 'Invoice 1042', 'text' => 'The total is wrong.', 'messageId' => 'm-1'];
        $answers = [];
        foreach ([1, 2] as $time) {
            eval($this->sample('hand-a-mail-over'));
            $answers[] = array_map(fn (Run $run) => $run->getKey(), $runs);
        }
        $this->assertSame([[Run::query()->sole()->getKey()], $answers[0]], [$answers[0], $answers[1]]);
        $this->assertStringContainsString('The same key handed over twice is one run of a flow', $part);
        $this->assertSameStored(json_decode($this->marked('input')['mail'][1], true, flags: JSON_THROW_ON_ERROR), Run::query()->sole()->input);

        // What a call refuses, as it says it.
        foreach ([['m-2', 'sales'], ['', 'support']] as [$key, $mailbox]) {
            try {
                $this->handOver($key, mailbox: $mailbox);
                $this->fail('The mail was taken.');
            } catch (\InvalidArgumentException $fault) {
                $this->assertStringContainsString("`{$fault->getMessage()}`", $part);
            }
        }

        // A refused mail's key stays free, and a second refusal of its minute answers the first one's run.
        $this->travelTo(now()->startOfMinute());
        $this->oneAnHour($flow);
        [$first, $second] = [$this->handOver('m-3')[0], $this->handOver('m-4')[0]];
        $this->assertSame(['rate', $first->getKey()], [$second->failure, $second->getKey()]);
        $this->assertStringContainsString('answered with the run of the first', $part);
        $this->assertStringContainsString('its key is still free', $part);

        // A run that failed keeps the key.
        Run::query()->whereKey($answers[0])->update(['status' => 'failed', 'failure' => RunFailure::NODE, 'finished_at' => now()]);
        $this->assertSame($answers[0], array_map(fn (Run $run) => $run->getKey(), $this->handOver('m-1')));
        $this->assertStringContainsString('A run that failed keeps the key', $part);
    }

    // Fails without: the guide's part on a window: its bounds, which event the run gets and when, what becomes of one that waits
    public function test_the_triggers_guide_says_how_events_are_gathered()
    {
        $part = $this->between('### One run for several events', "\n### ", 'docs/guides/triggers.md');
        $said = [
            '`coalesce_seconds`', 'from '.Trigger::WINDOW_LEAST.' to '.Trigger::WINDOW_MOST,
            'The run gets the latest event whole', 'the time still counts from the first', 'brings the end forward',
            'within a minute after the window ends', '`plexus:schedule`', 'starts no run', 'The flow\'s page warns of it', 'a service provider that the console boots too', '`retention_days`', '`subject:`',
            'the events that wait are dropped at once', 'they are recorded and counted at once', 'also when the trigger is turned on again before the window has ended',
            'Settings saved whole, from a file for example, leave the events waiting', '- It is off: the event is dropped', '- It only watches', 'the event is recorded and counted',
            '- The active version has another trigger, or no version is active: the event is dropped', 'at most '.Pending::A_TICK, 'stored as `failed` with the failure `'.RunFailure::QUEUE.'`', 'not asked for again', 'An event whose run would be too deep there, or would join a chain that has spent its budget, does not wait', '"at most"',
        ];
        foreach ($said as $words) {
            $this->assertStringContainsString($words, $part);
        }
        $this->assertStringContainsString('another window', $this->between('### When it watches again', "\n### ", 'docs/guides/triggers.md'));
        $this->assertStringContainsString('a newer version with a shorter window', $this->between('### `trigger.record`', '### `trigger.event`', 'docs/reference/node-types.md'));
    }

    // Fails without: the changelog's words on a stored `when` or window that breaks the rules: what its events and its runs do
    public function test_the_changelog_says_what_becomes_of_a_version_whose_stored_conditions_or_window_break_the_rules()
    {
        Queue::fake();
        $new = $this->between('## [0.5.1]', "\n### Added", 'CHANGELOG.md');
        $this->listening();
        $graph = $this->version->graph;
        // What one event leaves: how the run it asked for ends, or null for none.
        $leaves = function (array $config) use ($graph): ?array {
            $graph['nodes'][array_search('start', array_column($graph['nodes'], 'id'), true)]['config'] += $config;
            DB::table('plexus_versions')->where('id', $this->version->getKey())->update(['graph' => json_encode($graph)]);
            $this->giveMode($this->version->fresh(), 'on');
            Run::query()->delete();
            Order::create(['status' => 'paid', 'total' => 1]);
            $run = Run::query()->first();
            if ($run === null) {
                return null;
            }
            $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);

            return [$run->refresh()->status, $run->failure, (string) $run->error];
        };

        $failed = ['failed', RunFailure::NODE];
        $sentence = 'Invalid graph: start: when must list one to ten conditions, or be left out';
        $one = $leaves(['when' => ['field' => 'status', 'equals' => 'paid']]);
        $this->assertSame($failed, array_slice($one, 0, 2));
        $this->assertStringContainsString($sentence, $one[2]);
        $this->assertSame($failed, array_slice($leaves(['coalesce_seconds' => '30']), 0, 2));
        $this->assertNull($leaves(['when' => [['field' => 'status', 'equals' => 'paid', 'nope' => 1]]]));

        foreach ([
            "`{$sentence}`", 'with the failure `'.RunFailure::NODE.'`', 'can no longer be played', 'Runs of it that wait at a node fail when they go on',
            'is met by no event', 'a trigger that is on asks for a run at each event, and each of those runs fails',
        ] as $said) {
            $this->assertStringContainsString($said, $new);
        }
    }

    // Fails without: the guide's words on a field that a condition names and the code no longer does, as a run of that version ends
    public function test_the_triggers_guide_says_what_becomes_of_a_version_whose_condition_names_a_field_taken_away()
    {
        $flow = $this->listening(when: [['field' => 'total', 'equals' => 1]]);
        $this->app->make(Plexus::class)->record('orders', Order::class, ['id', 'status']);

        $run = $this->app->make(Plexus::class)->run('follow-up', ['record' => 'orders']);

        $this->assertSame(['failed', RunFailure::NODE, $flow->active_version_id], [$run->status, $run->failure, $run->version_id]);
        $this->assertStringContainsString('that version can no longer be played at all', $this->between('### When it watches again', "\n### ", 'docs/guides/triggers.md'));
    }

    // Fails without: the guide's counts of an event that meets no condition and of one that is gathered, as the code sends them
    public function test_the_triggers_guide_counts_what_a_gathered_event_sends_as_the_code_sends_it()
    {
        $this->listening(mode: 'trial', when: [['field' => 'total', 'changed' => true]], coalesce: 30);
        $order = Order::withoutEvents(fn () => Order::create(['status' => 'new', 'total' => 1]));
        Listener::migrated();
        DB::enableQueryLog();
        // What one update sends, its own statement and the three that find the flow aside.
        $sent = function (array $change) use ($order): int {
            DB::flushQueryLog();
            $order->update($change);

            return count(DB::getQueryLog()) - 4;
        };

        $unmet = $sent(['status' => 'paid']);
        $watching = [$sent(['total' => 2]), $sent(['total' => 3])];
        $this->giveMode($this->version, 'on');
        $on = [$sent(['total' => 4]), $sent(['total' => 5])];

        // On SQLite the flow's row is not read before an event is kept.
        $read = DB::connection()->getDriverName() === 'sqlite' ? 0 : 1;
        $this->assertSame([0, [4 + $read, 2], [2 + $read, 2]], [$unmet, $watching, $on]);
        $cost = $this->between('### What an event costs', "\n### ", 'docs/guides/triggers.md');
        foreach (['does not meet the trigger\'s conditions costs nothing more', 'sends one more', 'two in all', 'sends three statements, on SQLite two, and a later one two', 'equal to the one that waits sends seven'] as $count) {
            $this->assertStringContainsString($count, $cost);
        }
    }

    // Fails without: the guide's counts as the code sends them, and the second and the length as its constants say
    public function test_the_triggers_guide_counts_what_an_event_sends_as_the_code_sends_it()
    {
        $this->makeOrdersTable();
        foreach (['orders' => ['id'], 'totals' => ['total']] as $name => $fields) {
            $this->app->make(Plexus::class)->record($name, Order::class, $fields);
        }
        Listener::migrated();
        DB::enableQueryLog();
        // What one new order sends, its own insert aside.
        $sent = function (): int {
            DB::flushQueryLog();
            Order::create(['status' => 'new', 'total' => 1]);

            return count(DB::getQueryLog()) - 1;
        };

        $names = $sent();
        $version = $this->listening(mode: 'off')->activeVersion;
        $flow = $sent() - $names;
        $this->giveMode($version, 'trial');
        $trial = $sent() - $names - $flow;
        for ($kept = 1; $kept < Firing::KEPT; $kept++) {
            Order::create(['status' => 'new', 'total' => 1]);
        }
        $full = $sent() - $names - $flow;

        $read = DB::connection()->getDriverName() === 'sqlite' ? 0 : 1;
        $this->assertSame([2, 2, 3 + $read, 4 + $read], [$names, $flow, $trial, $full]);
        $cost = $this->between('### What an event costs', "\n### ", 'docs/guides/triggers.md');
        foreach (['one query for each name its class has', 'two queries more', 'begin and the commit of a transaction are not counted', 'four or five statements more, on SQLite three or four'] as $count) {
            $this->assertStringContainsString($count, $cost);
        }

        $this->assertSame(1, (new \ReflectionClassConstant(QueuedRuns::class, 'LOCK_SECONDS'))->getValue());
        $this->assertStringContainsString('at most one second', $cost);
        $this->assertStringContainsString('longer than '.Lengths::KEY.' characters', $this->page('docs/guides/triggers.md'));
    }

    // Fails without: the guide's part on what an event costs, how waits for a lock add up and a queue that is down
    public function test_the_triggers_guide_says_what_an_event_costs_and_what_a_queue_that_is_down_leaves()
    {
        $cost = $this->between('### What an event costs', "\n### ", 'docs/guides/triggers.md');
        foreach (['in the process that saved the record', '`limits`', '`'.RunFailure::QUEUE.'`', '`RunEnded`', 'not held to one a minute', 'again for each record saved and each such flow', '`Plexus::withoutTriggers()`', 'at every event it hears', '`innodb_lock_wait_timeout`', '`lock_timeout`'] as $said) {
            $this->assertStringContainsString($said, $cost);
        }
    }

    // Fails without: the guide's part on what is not heard, the bound's depth and what a job does to the chain
    public function test_the_triggers_guide_says_what_is_not_heard()
    {
        $silent = $this->between('### What is not heard', "\n### ", 'docs/guides/triggers.md');
        foreach (['`Plexus::withoutTriggers()`', '`Order::withoutEvents()`', '`saveQuietly()`', 'foreign key', 'subclass', '`restored`', '`forceDeleted`', 'while it is played'] as $said) {
            $this->assertStringContainsString($said, $silent);
        }

        $chain = $this->between('### The fences and the chain', "\n### ", 'docs/guides/triggers.md');
        foreach (['A run that failed is not counted', 'A job that a tool or a listener puts on the queue', 'a chain may be '.PlexusConfig::CHAIN_DEPTH.' deep', 'Neither bound counts runs', '`chain_budget`', '`plexus.chain.budget`'] as $said) {
            $this->assertStringContainsString($said, $chain);
        }
    }

    // Fails without: the guide's part on the end of a flow's run: the run's input, the endings, the most fields, the version whose fields are listed, what starts nothing, and the mode
    public function test_the_triggers_guide_says_what_a_flows_end_starts(): void
    {
        $part = $this->between("### When a flow's run ends", "\n### ", 'docs/guides/triggers.md');

        $input = json_decode($this->marked('input')['flow'][1], true, flags: JSON_THROW_ON_ERROR);
        $config = json_decode($this->marked('node')['flow'][1], true, flags: JSON_THROW_ON_ERROR)['config'];
        $given = array_column($this->app->make(Registry::class)->nodeType('trigger.flow')->gives($config), 'path');
        $this->assertSame(array_values(array_filter($given, fn (string $path) => ! str_contains($path, '.'))), array_keys($input));
        foreach ($given as $path) {
            $this->assertTrue(Arr::has($input, $path), "The input shown does not hold {$path}.");
        }

        foreach (FlowTrigger::ENDINGS as $ending) {
            $this->assertStringContainsString("`{$ending}`", $part);
        }
        foreach ([
            'at most '.FlowTrigger::MOST_FIELDS, 'newest version', '`gives()`', 'only `text`', 'only watches', 'an evaluation plays', 'a run of a draft tried from the editor, and a run it called',
            'refusal that was not stored', '`plexus:prune` closes as abandoned', '`Plexus::withoutTriggers()`',
            // The first run is at depth 0, so a chain holds one run more than it is deep.
            'one start then plays up to '.[5 => 'five', 6 => 'six', 7 => 'seven'][PlexusConfig::CHAIN_DEPTH + 1].' runs', '(fences.md#a-chains-budget)',
        ] as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    // Fails without: the guide saying what the end of a chat's turn asks where no flow listens, and what the person waits for where one does
    public function test_the_triggers_guide_says_what_a_listener_costs_a_chat_flow(): void
    {
        $cost = $this->between("### What a flow's end costs a chat flow", "\n### ", 'docs/guides/triggers.md');

        foreach (['`Plexus::run()`', '`plexus:listeners-table`', 'one statement', 'the lock of each listening flow that has `limits`, at most one second each', "the queue's connection", "holds a listening flow's row", 'inside the request'] as $said) {
            $this->assertStringContainsString($said, $cost);
        }
    }

    // Fails without: the guide's sentence that every trigger is listed on the dashboard's Triggers page, with its link
    public function test_the_triggers_guide_names_the_page(): void
    {
        $watches = $this->between('### A new trigger only watches', "\n### ", 'docs/guides/triggers.md');

        $this->assertStringContainsString("Every trigger is listed on the dashboard's Triggers page", $watches);
        $this->assertStringContainsString('(see [The Triggers page](dashboard.md#the-triggers-page))', $watches);
    }

    // Fails without: each section saying that a new trigger only watches, with the way to the guide
    public function test_the_trigger_sections_say_that_a_new_trigger_only_watches()
    {
        foreach (['### `trigger.record`' => '### `trigger.event`', '### `trigger.event`' => '### `trigger.flow`', '### `trigger.flow`' => '### `trigger.mail`', '### `trigger.mail`' => '### `agent`'] as $section => $next) {
            $text = $this->between($section, $next, 'docs/reference/node-types.md');
            $this->assertStringContainsString('A new trigger only watches', $text);
            $this->assertStringContainsString('(../guides/triggers.md', $text);
        }
    }

    // Fails without: the mail trigger's section naming its settings, what it gives, the call that hands a mail over and the node's problems
    public function test_the_node_types_page_describes_the_mail_trigger(): void
    {
        $plexus = $this->app->make(Plexus::class);
        $node = $this->app->make(Registry::class)->nodeType('trigger.mail');
        $section = $this->between('### `trigger.mail`', '### `agent`', 'docs/reference/node-types.md');

        $problems = $node->problems(['mailbox' => 'support']);
        $plexus->mailbox('support');
        array_push($problems, ...$node->problems(['mailbox' => 'support', 'when' => [['field' => 'body', 'equals' => 1]]]));
        $this->assertCount(2, $problems);
        foreach ($problems as $problem) {
            $this->assertStringContainsString("`{$problem}`", $section);
        }
        foreach (['mailbox', 'when'] as $setting) {
            $this->assertStringContainsString("| `{$setting}` |", $section);
        }
        foreach (['mailbox', 'fields', ...MailTrigger::FIELDS] as $name) {
            $this->assertStringContainsString("`{$name}`", $section);
        }
        $this->assertStringContainsString('`Plexus::received()`', $section);

        // A field the run was not given is a text all the same in what the node puts out.
        $this->assertSame('', $node->run([], new RunContext(['mailbox' => 'support']))->output['fields']['subject']);
        $this->assertStringContainsString('`input.fields.subject` may be absent', $section);
    }

    // Fails without: `skills`, `records` and `events` among the lists a field's `options` may name
    public function test_the_extending_page_names_every_list_that_a_fields_options_take()
    {
        $registry = $this->app->make(Registry::class);
        $lists = [];
        foreach ($registry->types() as $type) {
            array_push($lists, ...array_filter(array_column($registry->nodeType($type)->form(), 'options'), is_string(...)));
        }
        $named = $this->between('it is the name of a list the application holds (', ')', 'docs/reference/extending.md');

        $this->assertContains('records', $lists);
        foreach (array_unique($lists) as $list) {
            $this->assertStringContainsString("`{$list}`", $named);
        }
    }

    // Fails without: the page for hosts naming says(), sections(), section and when_empty.
    public function test_the_extending_page_names_the_groups_of_a_form(): void
    {
        $part = $this->between(
            'A node type that extends `Node` may describe its settings',
            '<!-- sample: node-form -->',
            'docs/reference/extending.md',
        );

        foreach (['`says()`', '`sections()`', '`section`', '`when_empty`'] as $name) {
            $this->assertStringContainsString($name, $part);
        }
    }

    // Fails without: the part of extending.md on records and events: its three calls and what each version is made of
    public function test_the_extending_page_says_how_a_record_and_an_event_are_named_and_what_their_versions_are()
    {
        $part = $this->between('### A record or an event that starts a flow', "\n### ", 'docs/reference/extending.md');

        foreach (['record', 'event', 'mailbox', 'received', 'withoutTriggers'] as $method) {
            $arguments = array_map(fn (\ReflectionParameter $argument) => '$'.$argument->getName(), (new \ReflectionMethod(Plexus::class, $method))->getParameters());
            $this->assertStringContainsString("`Plexus::{$method}(".implode(', ', $arguments).')`', $part);
        }
        $this->assertStringContainsString('An event\'s is the `version` you give and nothing else.', $part);
        $this->assertStringContainsString('(../guides/triggers.md', $part);
    }

    // Fails without: the part of extending.md on an event's subject: its sample and the sentence of a fault
    public function test_the_extending_page_gives_an_event_a_subject_as_the_code_takes_it()
    {
        $fired = $this->makeTheSamplesApplication();
        eval($this->sample('an-events-subject'));
        $order = \App\Models\Order::create(['id' => 4711, 'status' => 'new', 'total' => 129.5]);

        event(new \App\Events\OrderPaid($order, 129.5));

        $this->assertSame(['4711'], array_map(fn (Fired $firing) => $firing->subject, $fired->getArrayCopy()));

        Exceptions::fake();
        $this->app->make(Plexus::class)->event('order-paid', \App\Events\OrderPaid::class, fn () => [], subject: fn () => 1.5);
        event(new \App\Events\OrderPaid($order, 129.5));

        $part = $this->between('### A record or an event that starts a flow', "\n### ", 'docs/reference/extending.md');
        $this->assertStringContainsString('`'.Exceptions::reported()[0]->getMessage().'`', $part);
        $this->assertStringContainsString('Only a trigger with `coalesce_seconds` uses the subject', $part);
    }

    public function test_the_config_table_lists_the_packages_keys()
    {
        preg_match_all('/^\| `([a-z_]+)` \| `[^`]*` \|/m', $this->page('docs/reference/configuration.md'), $rows);

        $keys = array_keys(config('plexus'));
        sort($keys);
        $listed = $rows[1];
        sort($listed);
        $this->assertSame($keys, $listed);
    }

    public function test_the_config_table_says_what_the_queued_key_holds_and_the_count_of_keys_is_right()
    {
        $this->assertCount(27, config('plexus'));
        $this->assertStringContainsString('`config/plexus.php` holds twenty-seven keys:', $this->page('docs/reference/configuration.md'));

        preg_match('/^\| `queued` \| `([^|]*)` \| `([^|]*)` \| (.+) \|$/m', $this->page('docs/reference/configuration.md'), $row);
        $this->assertNotEmpty($row, 'The config table has no row for queued.');
        $this->assertSame(
            "['expire_minutes' => 15, 'time_limit' => 240, 'queue' => null]",
            $row[2],
        );
        $this->assertSame(['expire_minutes' => 15, 'time_limit' => 240, 'queue' => null], config('plexus.queued'));
        $this->assertStringContainsString('[Running a flow in the background](../guides/background-runs.md#running-a-flow-in-the-background)', $row[0]);
    }

    // Fails without: the row of `chain` in configuration.md, with the default 5 and the bounds 1 to 20 of PlexusConfig
    public function test_the_config_table_says_what_the_chain_key_holds()
    {
        preg_match('/^\| `chain` \| `array` \| `([^|]*)` \| (.+) \|$/m', $this->page('docs/reference/configuration.md'), $row);
        $this->assertNotEmpty($row, 'The config table has no row for chain.');
        $this->assertSame("['max_depth' => 5, 'budget' => null]", $row[1]);
        $this->assertSame(['max_depth' => PlexusConfig::CHAIN_DEPTH, 'budget' => null], config('plexus.chain'));
        $this->assertStringContainsString('`chain.budget` is what a chain a run begins may spend in US dollars', $row[2]);
        $this->assertStringContainsString('`chain.max_depth`', $row[2]);
        $this->assertStringContainsString('one deeper than its starter', $row[2]);
        $this->assertStringContainsString('with the reason `chain`', $row[2]);
        $this->assertStringContainsString('1 to 20', $row[2]);
        $this->assertSame(20, PlexusConfig::CHAIN_DEEPEST);
    }

    public function test_the_source_cache_is_documented_as_the_code_reads_it()
    {
        // Fails without: the row of source_cache_seconds in configuration.md and the two sentences in dashboard.md
        preg_match('/^\| `source_cache_seconds` \| `int` \| `60` \| (.+) \|$/m', $this->page('docs/reference/configuration.md'), $row);
        $this->assertNotEmpty($row, 'The config table has no row for source_cache_seconds.');
        $this->assertStringContainsString('0, or any value that is not a whole number above zero, asks on every request', $row[1]);

        $dashboard = $this->page('docs/guides/dashboard.md');
        $this->assertStringContainsString('at most once every `source_cache_seconds` (60 by default), whatever the number of versions and readers, so a version may show as behind its source, or not, up to that long after the source changes; the press asks afresh. A source that fails is reported once in that time.', $dashboard);
        $this->assertStringContainsString('Host code that drafts gives it `new Sources($registry, fresh: true)`, as the press does, so the documents are asked afresh.', $dashboard);
        $this->assertStringContainsString('no `GET` of the dashboard changes a `plexus_` row (with the `database` cache store, a read may write the cache\'s row of a source\'s documents).', $dashboard);
        $this->assertStringNotContainsString('once a request whatever the number of versions', $dashboard);
        $this->assertStringNotContainsString('no `GET` of the dashboard changes a row.', $dashboard);

        $config = file_get_contents(__DIR__.'/../../config/plexus.php');
        $this->assertStringContainsString("    // Seconds the dashboard keeps what each registered source gives, so a page asks a source at most once in that\n    // time; a version may show as behind its source, or not, up to that long after the source changes. 0 asks on every\n    // request, and so does any value that is not a whole number above zero. \"Draft with the current documents\" always\n    // asks afresh.\n    'source_cache_seconds' => 60,", $config);
    }

    public function test_the_config_table_says_what_the_efforts_key_holds()
    {
        // Fails without: the row `efforts` in docs/reference/configuration.md.
        preg_match('/^\| `efforts` \| `([^|]*)` \| `([^|]*)` \| (.+) \|$/m', $this->page('docs/reference/configuration.md'), $row);
        $this->assertNotEmpty($row, 'The config table has no row for efforts.');
        $this->assertSame(['array', '[]'], [$row[1], $row[2]]);
        $this->assertSame([], config('plexus.efforts'));
        $this->assertStringContainsString("`['values' => ['low', 'medium', 'high'], 'provider' => null]`", $row[3]);
        $this->assertStringContainsString('an entry of `null` takes them away', $row[3]);
        $this->assertStringContainsString('`options.output_config.effort`', $row[3]);
        $this->assertStringContainsString('`options.reasoning.effort`', $row[3]);
    }

    public function test_the_settings_page_says_a_catalog_entry_may_name_its_efforts()
    {
        // Fails without: the sentence of efforts in the Models item of docs/guides/settings.md.
        $models = $this->between('- *Models*:', 'For one whom `configurePlexus` allows each action', 'docs/guides/settings.md');

        $this->assertStringContainsString('An entry of the catalog Plexus brings may name its model\'s efforts', $models);
        $this->assertStringContainsString('a model added here has none unless `plexus.efforts` names them', $models);

        // The table's column of the highest temperature, and the dialog's words of it as the page's script says them.
        $this->assertStringContainsString('(Model, Provider, Input, Output, Cache read, Highest temperature, From, Used by)', $models);
        $page = $this->page('docs/guides/settings.md');
        $script = file_get_contents(__DIR__.'/../../resources/dashboard/src/settings/page.ts');
        foreach ([
            'From 0 to 2. Left empty, what config/plexus.php says of the model; with nothing there, the model takes no temperature and none is sent to it.',
            'The SDK sends this model a temperature up to 1.',
            'The SDK sends this model no temperature.',
            'Its provider, prices and highest temperature, whether it is the default for new nodes, and whether it is turned off.',
        ] as $words) {
            $this->assertStringContainsString($words, $page);
            $this->assertStringContainsString("'{$words}'", $script);
        }
        $this->assertStringContainsString('The highest temperature set here, 1.5, is taken away when this is saved.', $page);
        $this->assertStringContainsString('`The highest temperature set here, ${value}, is taken away when this is saved.`', $script);
    }

    public function test_the_config_table_says_what_the_hooks_key_holds()
    {
        preg_match('/^\| `hooks` \| `([^|]*)` \| `([^|]*)` \| (.+) \|$/m', $this->page('docs/reference/configuration.md'), $row);
        $this->assertNotEmpty($row, 'The config table has no row for hooks.');
        $this->assertSame(
            "['path' => null, 'domain' => null, 'middleware' => [], 'max_bytes' => 65536]",
            $row[2],
        );
        $this->assertSame(['path' => null, 'domain' => null, 'middleware' => [], 'max_bytes' => 65536], config('plexus.hooks'));
        $this->assertStringContainsString('[Webhooks](../guides/webhooks.md)', $row[0]);
    }

    public function test_the_config_table_says_what_the_redact_steps_key_holds()
    {
        preg_match('/^\| `redact_steps` \| `([^|]*)` \| `([^|]*)` \| (.+) \|$/m', $this->page('docs/reference/configuration.md'), $row);
        $this->assertNotEmpty($row, 'The config table has no row for redact_steps.');
        $this->assertSame(['bool', 'false'], [$row[1], $row[2]]);
        $this->assertFalse(config('plexus.redact_steps'));
        $this->assertStringContainsString('`PLEXUS_REDACT_STEPS`', $row[3]);
        $this->assertStringContainsString('`Plexus::redactUsing()`', $row[3]);
    }

    private function activeDecide(): void
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $version->flow->update(['active_version_id' => $version->getKey()]);
    }

    public function test_the_queue_from_php_sample_queues_a_run_and_a_key_asked_again_answers_it()
    {
        Queue::fake();
        $this->activeDecide();

        eval($this->sample('queue-from-php'));

        $this->assertSame('queued', $run->status);
        $this->assertTrue($run->exists);
        $this->assertTrue($run->wasRecentlyCreated);
        $this->assertSame('manual', $run->triggered_by);
        $this->assertSame('user-42', $run->caller);
        $this->assertNull($run->thread_id);
        $this->assertSame($run->getKey(), $again->getKey());
        $this->assertFalse($again->wasRecentlyCreated);
        $this->assertSame(1, Run::count());
        Queue::assertPushed(RunQueued::class, 1);
    }

    public function test_the_admission_sample_reads_the_fences_without_storing_a_run()
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $version->flow->update(['active_version_id' => $version->getKey(), 'settings' => ['limits' => [
            ['name' => 'asks', 'by' => 'caller', 'max' => 3, 'per_hours' => 1],
            ['name' => 'drafts', 'by' => 'thread', 'tag' => 'draft', 'max' => 2, 'per_hours' => 1],
        ]]]);
        Run::create([
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'triggered_by' => 'api',
            'caller' => 'user-42',
            'status' => 'done',
            'input' => [],
            'started_at' => now(),
        ]);

        eval($this->sample('admission-from-php'));

        $this->assertTrue($admitted);
        $this->assertSame('', $text);
        $this->assertSame(['asks', 1, 2, true], [$asks['name'], $asks['used'], $asks['left'], $asks['applies']]);
        $this->assertSame(['drafts', 0, 2, false], [$drafts['name'], $drafts['used'], $drafts['left'], $drafts['applies']]);
        $this->assertSame(1, Run::count(), 'Asking stores no run.');
    }

    public function test_the_run_ended_sample_hears_a_run_end_and_reads_the_row_as_its_ending_left_it()
    {
        config(['queue.default' => 'sync']);
        $this->activeDecide();
        $this->app->instance(Caller::class, new FakeCaller(
            $this->answer('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.']),
        ));
        Log::spy();

        eval($this->sample('run-ended'));
        $run = $this->app->make(Plexus::class)->queue('decide', ['text' => 'What do you build?'], key: 'order-1042');

        $this->assertSame('done', $run->status);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context = []) => $message === "Run {$run->getKey()} (order-1042) ended: done." && $context === ['failure' => null, 'text' => 'We build agent flows for Laravel.']);
        $this->assertTrue(class_exists(RunEnded::class));
    }

    public function test_the_scheduled_run_unwell_sample_mails_once_for_a_refused_scheduled_run_and_not_for_a_manual_one()
    {
        // Fails without: the sample `scheduled-run-unwell` in docs/guides/schedules.md.
        config(['mail.default' => 'array']);
        $this->activeDecide();
        $flow = Flow::where('slug', 'decide')->firstOrFail();
        $sent = fn () => Mail::mailer('array')->getSymfonyTransport()->messages()->all();

        eval($this->sample('scheduled-run-unwell'));
        $run = app(QueuedRuns::class)->refuse($flow, $flow->activeVersion, [], 'schedule', 'schedule:nightly', null, null, new Refusal('budget', ''));

        $this->assertCount(1, $sent());
        $mail = $sent()[0]->getOriginalMessage();
        $this->assertSame(['ops@example.com'], array_map(fn ($address) => $address->getAddress(), $mail->getTo()));
        $this->assertSame('A scheduled run did not end well', $mail->getSubject());
        $this->assertStringContainsString("Run {$run->getKey()} (schedule:nightly) ended refused (budget)", $mail->getTextBody());

        app(QueuedRuns::class)->refuse($flow, $flow->activeVersion, [], 'manual', null, null, null, new Refusal('budget', ''));
        $this->assertCount(1, $sent());
    }

    public function test_the_scheduled_run_unwell_sample_says_a_failed_runs_error_and_a_refusals_words()
    {
        // Fails without: `$run->error ?? $run->output['text'] ?? ''` in the sample (`{$run->error}` alone says nothing of a refusal).
        config(['mail.default' => 'array']);
        $this->activeDecide();
        $flow = Flow::where('slug', 'decide')->firstOrFail();

        eval($this->sample('scheduled-run-unwell'));
        app(QueuedRuns::class)->refuse($flow, $flow->activeVersion, [], 'schedule', 'schedule:nightly', null, null, new Refusal('budget', 'Closed for today.'));
        $failed = Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'schedule', 'caller' => 'schedule:nightly',
            'status' => 'failed', 'failure' => 'limit', 'error' => 'The run did not end in time.', 'input' => [], 'started_at' => now(), 'finished_at' => now(),
        ]);
        event(new RunEnded($failed));

        $bodies = array_map(fn ($sent) => $sent->getOriginalMessage()->getTextBody(), Mail::mailer('array')->getSymfonyTransport()->messages()->all());
        $this->assertCount(2, $bodies);
        $this->assertStringEndsWith('ended refused (budget): Closed for today.', $bodies[0]);
        $this->assertSame("Run {$failed->getKey()} (schedule:nightly) ended failed (limit): The run did not end in time.", $bodies[1]);
    }

    public function test_the_schedules_page_tells_how_to_tell_someone_and_that_a_refused_run_has_no_mail()
    {
        // Fails without: "Telling someone of a run that did not end well." in schedules.md, with the mail of a failed run.
        $part = $this->between('**Telling someone of a run that did not end well.**', 'What it does not do', 'docs/guides/schedules.md');

        $this->assertStringContainsString("Plexus raises `RunEnded` at each ending of a scheduled run's row (see [The event](background-runs.md)).", $part);
        $this->assertStringContainsString("A webhook's run is told the same way, with `'webhook'` for `'schedule'`.", $part);
        $this->assertStringContainsString('how many runs a schedule, a webhook, a record, an event, a flow\'s end, a call from a flow, a mail or an outside agent asked for did not end well in the last seven days', $part);
        $this->assertStringContainsString('(background-runs.md#a-mail-when-a-run-fails)', $part);
        $this->assertStringContainsString('sends no mail about a scheduled run that was refused (see the sample above)', $this->page('docs/guides/schedules.md'));
    }

    public function test_the_sentences_the_queue_part_quotes_are_the_ones_the_code_writes()
    {
        $part = $this->between('## Running a flow in the background', "\n### A queue worker for Plexus", 'docs/guides/background-runs.md');

        $this->assertStringContainsString(Run::expiredSentence(), $part);
        $this->assertStringContainsString(Run::expiredSentence(true), $part);
        $this->assertStringContainsString(Run::NOT_HANDED, $part);
        $this->assertStringContainsString(Run::ABANDONED, $part);
        $this->assertSame('The run waited on the queue for more than 1 minute and was not played.', (function () {
            config(['plexus.queued.expire_minutes' => 1]);

            return Run::expiredSentence();
        })());
        $this->assertStringContainsString('`1 minute`', $part);

        $housekeeping = $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md');
        $this->assertStringContainsString('`Marked N expired run(s).`', $housekeeping);
        $this->assertStringContainsString('`Left out the sweep of queued runs until the migrations are run.`', $housekeeping);
        $this->artisan('plexus:prune')->expectsOutputToContain('Marked 0 expired run(s).')->assertExitCode(0);
    }

    public function test_every_command_is_in_the_documentation_and_every_command_in_the_documentation_exists()
    {
        $commands = array_filter(array_keys(Artisan::all()), fn ($name) => str_starts_with($name, 'plexus:'));
        preg_match_all('/`php artisan (plexus:[a-z-]+)/', $this->documentation(), $named);
        preg_match_all('/^\| `php artisan (plexus:[a-z-]+)/m', $this->between('## The console', "\n## ", 'docs/reference/console.md'), $listed);

        // The console table lists every command, whatever the other sections say of them.
        foreach ($commands as $command) {
            $this->assertContains($command, $listed[1], "{$command} is not in the console table of the documentation.");
        }
        foreach (array_unique($named[1]) as $command) {
            $this->assertContains($command, $commands, "{$command} does not exist.");
        }

        $run = Artisan::all()['plexus:run']->getDefinition();
        $this->assertSame(['flow', 'version'], array_keys($run->getArguments()));
        $this->assertStringContainsString('`php artisan plexus:run <flow> [version]', $this->page('docs/reference/console.md'));
        foreach (['input', 'json', 'queue'] as $option) {
            $this->assertTrue($run->hasOption($option), "plexus:run has no --{$option}.");
            $this->assertStringContainsString("--{$option}", $this->between('## The console', "\n## ", 'docs/reference/console.md').$this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md'));
        }
        preg_match('/^\| `php artisan plexus:run [^|]+\| (.+) \|$/m', $this->page('docs/reference/console.md'), $row);
        $this->assertStringContainsString('[--queue]', $row[0], 'The plexus:run row does not show --queue.');
        $this->assertFalse($run->hasOption('ver'));
        $this->assertStringNotContainsString('--ver', $this->documentation());
    }

    // Fails without: what plexus:activate says of a trigger that comes on, in its row of console.md
    public function test_the_activating_commands_row_quotes_what_it_says_of_a_trigger()
    {
        preg_match("/line\('(Its trigger is on: [^']+)'\)/", (string) file_get_contents(__DIR__.'/../../src/Console/ActivateVersion.php'), $said);

        $this->assertStringContainsString("`{$said[1]}`", $this->between('plexus:activate <flow> <version>', "\n", 'docs/reference/console.md'));
    }

    // Fails without: what plexus:activate says of such a trigger where the queue starts no run, in its row of console.md
    public function test_the_activating_commands_row_quotes_what_it_says_where_the_queue_starts_no_run()
    {
        preg_match('/line\("(Its trigger is on\. )\{\$noRuns\}"\)/', (string) file_get_contents(__DIR__.'/../../src/Console/ActivateVersion.php'), $said);

        $this->assertStringContainsString('`'.$said[1].Mode::NO_RUNS.'`', $this->between('plexus:activate <flow> <version>', "\n", 'docs/reference/console.md'));
        $this->assertStringContainsString('`'.$said[1].Mode::NO_RUNS_FLOW.'`', $this->between('plexus:activate <flow> <version>', "\n", 'docs/reference/console.md'));
    }

    // Fails without: plexus:schedule's row with the six lines of the waiting firings, and when a run is asked for or not
    public function test_the_schedule_commands_row_quotes_what_it_says_of_the_events_a_trigger_gathered()
    {
        $tick = (string) file_get_contents(__DIR__.'/../../src/Console/RunSchedules.php');
        preg_match_all('/"([^"]*(?:\{\$asked\[\'\w+\'\]\} |The waiting firings )[^"]*)"/', $tick, $said);
        $lines = array_unique(preg_replace(['/\{\$asked\[\'\w+\'\]\}/', '/\{\$this->brief\(.+\)\}/'], ['N', '<error>'], $said[1]));
        $this->assertCount(6, $lines);

        $row = $this->between('| `php artisan plexus:schedule` |', "\n", 'docs/reference/console.md');
        foreach ($lines as $line) {
            $this->assertStringContainsString("`{$line}`", $row);
        }
        $this->assertStringContainsString('This command alone asks for their run, so it is asked for within a minute after the time has passed', $row);
        $this->assertStringContainsString('At most '.Pending::A_TICK.' are asked for in one minute', $row);
        $this->assertStringContainsString('is kept as `failed` with the reason `'.RunFailure::QUEUE.'`, and one that was refused stays refused, also when a listener of yours threw as it was told. Neither is asked for again', $row);
        $this->assertStringContainsString('A host whose flows wait schedules it even when it has no schedule, and so does one whose triggers gather events for a time', $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md'));
    }

    // Fails without: the section on the mail of a failed run, with the runs it is about, its hour and its words
    public function test_the_background_page_says_which_failed_runs_are_mailed_and_when(): void
    {
        $part = $this->between('### A mail when a run fails', "\n### ", 'docs/guides/background-runs.md');

        foreach ([
            ...StartedBy::UNATTENDED, 'failures.to', 'PLEXUS_FAILURES_TO', 'Plexus::queue()',
            'php artisan plexus:schedule', FailedMail::GO_ON, Pages::OFF,
        ] as $said) {
            $this->assertStringContainsString("`{$said}`", $part);
        }
        $this->assertStringContainsString('--queue`', $part);
        $this->assertSame(60, FailureMail::HOUR_MINUTES);
        $this->assertStringContainsString('in the hour after', $part);
        $this->assertStringContainsString(number_format(Lengths::MAILED).' characters', $part);
    }

    // Fails without: the two lines of the held mails in plexus:schedule's row and on the housekeeping page
    public function test_the_pages_quote_what_the_schedule_command_says_of_the_held_mails(): void
    {
        $tick = (string) file_get_contents(__DIR__.'/../../src/Console/RunSchedules.php');
        preg_match_all('/"((?:Sent|The held mails of failures) [^"]*)"/', $tick, $said);
        $lines = preg_replace(['/\{\$swept\[\'\w+\'\]\}/', '/\{\$this->brief\(.+\)\}/'], ['N', '<error>'], $said[1]);
        $this->assertCount(2, $lines);

        $row = $this->between('| `php artisan plexus:schedule` |', "\n", 'docs/reference/console.md');
        $housekeeping = $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md');
        foreach ($lines as $line) {
            $this->assertStringContainsString("`{$line}`", $row);
            $this->assertStringContainsString("`{$line}`", $housekeeping);
        }
    }

    // Fails without: who has to schedule the tick for the held mails, and what prune does for the mails of failed runs
    public function test_the_housekeeping_page_says_who_sends_the_mails_of_failed_runs(): void
    {
        $leftOut = $this->between('The tick needs no `withoutOverlapping()`', "\n", 'docs/reference/housekeeping.md');
        $this->assertStringContainsString('`failures.to`', $leftOut);

        $prune = $this->between('First, prune marks', 'How long a run that waits', 'docs/reference/housekeeping.md');
        foreach (['`failures.to`', '(../guides/background-runs.md#a-mail-when-a-run-fails)', '`plexus_failure_mails`'] as $said) {
            $this->assertStringContainsString($said, $prune);
        }
    }

    // Fails without: the key of a gathered run on each page that says a trigger's run has none, and who asks for such a run
    public function test_the_pages_name_the_key_of_a_gathered_run()
    {
        $asked = $this->between("**From a record, an event, a flow's end or a mail.**", "\n", 'docs/guides/background-runs.md');
        $parts = [
            $this->between('Every run is a row in `plexus_runs`', "\n", 'docs/reference/run-records.md'),
            $this->between('### When a run starts', "\n### ", 'docs/guides/triggers.md'),
            $asked,
        ];
        foreach ($parts as $part) {
            $this->assertStringContainsString('`firing:{id}`', $part);
        }
        $this->assertStringContainsString('`plexus:schedule` asks for it', $asked);
    }

    // Fails without: plexus:copies's row in console.md
    public function test_the_console_page_says_what_plexus_copies_prints()
    {
        preg_match('/^\| `php artisan plexus:copies` \| (.+) \|$/m', $this->between('## The console', "\n## ", 'docs/reference/console.md'), $row);
        $this->assertNotEmpty($row, 'The console table has no row for plexus:copies.');

        $this->assertStringContainsString('`The copies of N versions are written again.`', $row[1]);
        $this->assertStringContainsString('`No version holds a copy.`', $row[1]);
        $this->assertStringContainsString('`'.VersionCopies::NO_TABLE.'`', $row[1]);
        $this->assertStringContainsString('plexus_version_copies', $row[1]);
    }

    // Fails without: "or after the versions were restored from a backup" in console.md's row and in skills.md
    public function test_the_pages_send_a_host_to_plexus_copies_after_a_restore()
    {
        preg_match('/^\| `php artisan plexus:copies` \| (.+) \|$/m', $this->between('## The console', "\n## ", 'docs/reference/console.md'), $row);
        $this->assertNotEmpty($row, 'The console table has no row for plexus:copies.');

        $this->assertStringContainsString('run it after a version was written to `plexus_versions` by query, or saved by code older than the table during a deploy, or after the versions were restored from a backup', $row[1]);
        $this->assertStringContainsString('or saved by code older than that table, or after the versions were restored from a backup, has no row, or a stale one, until `php artisan plexus:copies` is run', $this->page('docs/guides/skills.md'));
    }

    // Fails without: the sentence of a passed-over group in installation.md and its clause in console.md's row
    public function test_the_pages_say_what_to_run_when_the_copies_migration_passed_a_group_over()
    {
        $install = $this->page('docs/reference/installation.md');
        $this->assertStringContainsString('Running it again completes a fill that was stopped before the migration was recorded, as by a start killed during the fill. A group of versions whose rows cannot be written is reported to the application\'s exception handler and passed over, and the migration still ends: run `php artisan plexus:copies` then.', $install);
        $this->assertStringNotContainsString('Running it again completes a fill that was stopped. ', $install);

        preg_match('/^\| `php artisan plexus:copies` \| (.+) \|$/m', $this->between('## The console', "\n## ", 'docs/reference/console.md'), $row);
        $this->assertNotEmpty($row, 'The console table has no row for plexus:copies.');
        $this->assertStringContainsString('or after the versions were restored from a backup, or after the migration reported a group of versions it could not write. Prints', $row[1]);
    }

    public function test_the_development_part_names_the_make_targets_that_exist_and_what_the_ci_files_do()
    {
        $root = __DIR__.'/../..';
        $makefile = file_get_contents($root.'/Makefile');
        $compose = file_get_contents($root.'/docker-compose.yml');
        $playwright = file_get_contents($root.'/resources/dashboard/playwright.config.ts');
        $workflow = file_get_contents($root.'/.github/workflows/browser.yml');
        $development = $this->between('## Development', '## Installing from a checkout', 'CONTRIBUTING.md');

        // Every `make <target>` CONTRIBUTING.md names is a target of the Makefile.
        preg_match_all('/`make ([a-z0-9-]+)/', $development, $named);
        $this->assertNotEmpty($named[1]);
        foreach (array_unique($named[1]) as $target) {
            $this->assertMatchesRegularExpression('/^'.preg_quote($target, '/').':/m', $makefile, "make {$target} is not a target of the Makefile.");
        }

        // `make test-pgsql`: PostgreSQL 18, the `postgres` service, no published port, removed whatever the result.
        $this->assertStringContainsString('postgres:18', $compose);
        $this->assertStringContainsString('PostgreSQL 18', $development);
        $this->assertDoesNotMatchRegularExpression('/postgres:\n(?:    .*\n)*?    ports:/', $compose);
        $this->assertStringContainsString('docker compose rm --stop --force postgres', $makefile);
        // The suite passes on PostgreSQL 18, `make test-pgsql` answers with the suite's own status, and the CI runs it.
        $requirements = $this->between('## Requirements', "\n## ");
        $install = $this->page('docs/reference/installation.md');
        $this->assertStringContainsString('`make test-pgsql` runs it on PostgreSQL 18, and exits with the suite\'s own status; `make test-mysql` runs it on MySQL 8.4.', $install);
        $this->assertStringContainsString('**It exits with the suite\'s own status:**', $development);
        $this->assertStringContainsString('exit $$pgsql', $makefile);
        $this->assertStringNotContainsString('**It fails today:**', $this->documentation());
        $this->assertStringNotContainsString('16 tests', $this->documentation());
        $this->assertStringNotContainsString('treat PostgreSQL as not yet supported', $this->documentation());
        $this->assertStringNotContainsString('does not yet pass', $this->documentation());
        // The opening's line of the suite's databases names the four, and the CI has a job for each of them.
        $this->assertStringContainsString('Plexus is tested on SQLite, MariaDB 11.4, MySQL 8.4 and PostgreSQL 18.', $requirements);
        $tests = file_get_contents($root.'/.github/workflows/tests.yml');
        $this->assertMatchesRegularExpression('/^  pgsql:\n(?:.*\n)*?    name: PHP 8\.4, Laravel 12, PostgreSQL 18\n/m', $tests);
        $this->assertStringContainsString('image: postgres:18', $tests);

        // `make test-mysql`: MySQL 8.4, the `mysql` service, no published port, removed whatever the result, the suite's own status.
        $this->assertStringContainsString('image: mysql:8.4', $compose);
        $this->assertDoesNotMatchRegularExpression('/\n  mysql:\n(?:    .*\n)*?    ports:/', $compose);
        $this->assertStringContainsString('docker compose rm --stop --force mysql', $makefile);
        $this->assertStringContainsString('exit $$mysql', $makefile);
        $this->assertStringContainsString('| `make test-mysql` | Starts the `mysql` service (MySQL 8.4, no published port), runs the suite against it with the `mysql` driver, removes it again whatever the result, and fails if the run failed.', $development);
        $this->assertStringContainsString('on MySQL 8.4 and on PostgreSQL 18, each in a job of its own in the CI.', $install);
        $this->assertMatchesRegularExpression('/^  mysql:\n(?:.*\n)*?    name: PHP 8\.4, Laravel 12, MySQL 8\.4\n/m', $tests);
        $this->assertStringContainsString('image: mysql:8.4', $tests);

        // `make ui-e2e` under CI: the words of CONTRIBUTING.md are the values of playwright.config.ts.
        $this->assertStringContainsString('forbids `test.only`', $development);
        $this->assertStringContainsString('forbidOnly: ci', $playwright);
        $this->assertStringContainsString('runs two workers', $development);
        $this->assertStringContainsString('workers: ci ? 2', $playwright);
        $this->assertStringContainsString('stops after 45 minutes', $development);
        $this->assertStringContainsString('globalTimeout: ci ? 45 * 60_000', $playwright);
        $this->assertStringContainsString('never retries a test', $development);
        $this->assertStringContainsString('retries: 0', $playwright);
        $this->assertStringContainsString('resources/dashboard/playwright-report/', $development);
        $this->assertStringContainsString("reporter: ci ? [['list'], ['html'", $playwright);
        $this->assertStringContainsString('resources/dashboard/test-results/demo.log', $development);
        $this->assertStringContainsString('demo.log', $makefile);

        // `make ui-e2e` starts sixteen demos: `demo` and a `demo-<project>` for each of the fifteen projects whose files
        // write rows others read. No file waits for another; one of those files alone is run with the demo of its
        // project and `--no-deps`, which keeps `demo` from starting.
        // Fails without: the row naming the fifteen demos, the command for one file by hand (the same in CONTRIBUTING.md and in the head of playwright.config.ts), and no word of an order of files or of `evaluate.spec.ts --no-deps`.
        $byHand = 'export PLEXUS_DEMO_DB=; docker compose up -d --wait demo-<project> && docker compose run --rm --no-deps browser npx playwright test e2e/<file> --project=<project>; docker compose rm -sf demo-<project>';
        $this->assertStringContainsString('a `demo-<project>` for each of the fifteen projects whose files write rows others read', $development);
        $this->assertStringContainsString($byHand, $development);
        $this->assertStringContainsString($byHand, $playwright);
        // `make docs-shots` starts two of the demos, and not "as `make ui-e2e` does", which starts sixteen.
        $this->assertStringContainsString('| `make docs-shots` | Needs `make ui-install` once. Starts the services `demo` and `demo-subflow`, ', $development);
        $this->assertStringNotContainsString('Starts the `demo` service as `make ui-e2e` does', $development);
        $this->assertStringNotContainsString('runs once every other file has run', $development);
        $this->assertStringNotContainsString('evaluate.spec.ts --no-deps', $development);
        $this->assertStringContainsString('demo-journey', $makefile);

        // The browser workflow: on demand only, named as CONTRIBUTING.md names it, keeping what it says for 7 days.
        $this->assertFileExists($root.'/.github/workflows/browser.yml');
        $this->assertStringContainsString('gh workflow run browser.yml --ref <branch>', $development);
        $this->assertMatchesRegularExpression('/^on:\n  workflow_dispatch:\n\n(?:#.*\n)*permissions:\n  contents: read\n\njobs:/m', $workflow);
        $this->assertMatchesRegularExpression('/^permissions:\n  contents: read\n/m', $tests);
        $this->assertSame(substr_count($tests, 'actions/checkout@'), substr_count($tests, 'persist-credentials: false'));
        $this->assertSame(substr_count($workflow, 'actions/checkout@'), substr_count($workflow, 'persist-credentials: false'));
        // Every checkout and every artifact upload is at v7, so a version left behind fails.
        // Fails without: the CI's `form` job, whose checkout is the sixth, and its command.
        $this->assertSame(6, substr_count($tests, 'actions/checkout@v7'));
        $this->assertMatchesRegularExpression('/^  form:\n(?:(?:    .*)?\n)*?        run: make quality$/m', $tests);
        $this->assertSame(substr_count($tests, 'actions/checkout@'), substr_count($tests, 'actions/checkout@v7'));
        $this->assertSame(substr_count($workflow, 'actions/checkout@'), substr_count($workflow, 'actions/checkout@v7'));
        $this->assertSame(substr_count($workflow, 'actions/upload-artifact@'), substr_count($workflow, 'actions/upload-artifact@v7'));
        $this->assertGreaterThan(0, substr_count($workflow, 'actions/upload-artifact@v7'));
        $this->assertDoesNotMatchRegularExpression('/^\s+(push|pull_request|schedule):/m', $workflow);
        $this->assertStringContainsString('on demand only', $development);
        $this->assertStringContainsString('fails first if `dist/` is not the build of `src/`', $development);
        $this->assertStringContainsString('run: make ui-check', $workflow);
        $this->assertStringContainsString('the artifact `browser-<run>-<attempt>` for 7 days', $development);
        $this->assertStringContainsString('name: browser-${{ github.run_id }}-${{ github.run_attempt }}', $workflow);
        $this->assertStringContainsString('retention-days: 7', $workflow);
        $this->assertStringContainsString('playwright-report/', $workflow);
        $this->assertStringContainsString('test-results/', $workflow);
        $this->assertStringContainsString('run: make ui-e2e', $workflow);
    }

    public function test_every_option_of_plexus_eval_is_in_the_console_table()
    {
        $eval = Artisan::all()['plexus:eval']->getDefinition();
        $table = $this->between('## The console', "\n## ", 'docs/reference/console.md');

        foreach (['runs', 'yes', 'replay'] as $option) {
            $this->assertTrue($eval->hasOption($option), "plexus:eval has no --{$option}.");
            $this->assertStringContainsString("--{$option}", $table);
        }
        $this->assertStringContainsString('`php artisan plexus:eval <flow> --replay=<evaluation>', $table);
    }

    public function test_every_option_and_argument_of_every_plexus_command_is_in_its_console_row()
    {
        $console = $this->between('## The console', "\n## ", 'docs/reference/console.md');
        $inherited = array_keys(Artisan::all()['plexus:run']->getApplication()->getDefinition()->getOptions());
        $commands = array_filter(Artisan::all(), fn ($command, $name) => str_starts_with($name, 'plexus:'), ARRAY_FILTER_USE_BOTH);

        $this->assertNotSame([], $commands);
        foreach ($commands as $name => $command) {
            // The signature is the first cell of each row of the command: what the console page writes as `<flow> [version] [--out=<file>]`.
            preg_match_all('/^\| (`php artisan '.preg_quote($name, '/').'[ `][^|]*?) \|/m', $console, $rows);
            $this->assertNotSame([], $rows[1], "{$name} has no row in the console table.");
            $row = implode("\n", $rows[1]);

            foreach ($command->getDefinition()->getArguments() as $argument) {
                $this->assertMatchesRegularExpression('/[<\[]'.preg_quote($argument->getName(), '/').'[>\]]/', $row, "The row of {$name} does not show the argument {$argument->getName()}.");
            }
            foreach ($command->getDefinition()->getOptions() as $option) {
                if (in_array($option->getName(), $inherited, true)) {
                    continue;
                }
                $this->assertStringContainsString('--'.$option->getName(), $row, "The row of {$name} does not show --{$option->getName()}.");
            }
        }
    }

    public function test_the_prices_sample_uses_the_keys_the_interpreter_reads()
    {
        $config = eval($this->sample('prices'));

        foreach ($config['prices'] as $price) {
            $this->assertEqualsCanonicalizing(['input', 'output', 'cache_read', 'cache_write'], array_keys($price));
        }
    }

    public function test_the_fatal_check_sample_answers_fatal_only_after_a_send()
    {
        eval($this->sample('fatal-check'));
        $check = $this->app->make(Registry::class)->resolveCheck('sent_nothing_earlier');

        $this->assertNull($check(['text' => 'Hello'], [], [], [], [['kind' => 'draft_request']]));
        $this->assertNull($check(['text' => 'Hello'], [], [], [], []));
        $answer = $check(['text' => 'Hello'], [], [], [], [['kind' => 'send']]);
        $this->assertInstanceOf(Fatal::class, $answer);
        $this->assertSame('a message was sent on an earlier turn', $answer->why);
    }

    public function test_the_read_feed_sample_registers_the_tool_and_names_its_feeds()
    {
        eval($this->sample('read-feed'));
        $config = eval($this->sample('read-feed-config'));

        $registry = $this->app->make(Registry::class);
        $this->assertTrue($registry->hasTool('read_feed'));
        $this->assertSame(ReadFeed::class, $registry->resolveTool('read_feed'));
        $this->assertSame('1', $registry->versions()['tool:read_feed']);

        $this->assertNotEmpty($config['feeds']);
        foreach ($config['feeds'] as $name => $url) {
            $this->assertIsString($name);
            $this->assertStringStartsWith('https://', $url);
        }

        $this->assertStringContainsString('`read_feed` is the only tool Plexus ships', $this->page('docs/reference/extending.md'));
    }

    public function test_the_built_in_types_versions_are_the_ones_the_documentation_names()
    {
        $versions = $this->app->make(Registry::class)->versions();
        $builtIn = array_filter($versions, fn (string $component) => str_starts_with($component, 'node:'), ARRAY_FILTER_USE_KEY);

        $this->assertSame(['node:agent' => '2', 'node:approval' => '1', 'node:classify' => '3', 'node:delay' => '1', 'node:judge' => '1', 'node:subflow' => '1'], $builtIn);
        $this->assertStringContainsString('`node:agent` is at `2`', $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString('`node:classify` at `3`', $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString('`node:judge` at `1`', $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString('`node:approval` at `1`', $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString('`node:delay` at `1`', $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString('`node:subflow` is at `1`', $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString('The other built-in types have no version yet.', $this->page('docs/reference/extending.md'));
    }

    public function test_the_documentation_quotes_the_judges_heading_and_the_libraries_live_sentences_as_the_code_writes_them()
    {
        $root = __DIR__.'/../..';
        $quoted = [
            "The input's text:" => ['src/Nodes/JudgeNode.php', 'docs/reference/node-types.md'],
            'What you save goes live only through a new version that is saved, evaluated and activated.' => ['resources/dashboard/src/skills/write.ts', 'docs/guides/dashboard.md'],
            'is live with it as it was.' => ['resources/dashboard/src/skills/write.ts', 'docs/guides/dashboard.md'],
            'A version keeps its own copy of each skill it uses, so nothing here goes live until a new version is saved and evaluated.' => ['resources/dashboard/src/skills/words.ts', 'docs/guides/dashboard.md'],
            'A version keeps its own copy of each base it uses, so nothing here goes live until a new version is drafted and evaluated.' => ['resources/dashboard/src/knowledge/library.ts', 'docs/guides/knowledge.md'],
            'A trigger has no settings.' => ['resources/dashboard/src/components/OtherSettings.vue', 'docs/guides/building-a-flow.md'],
            'The id is the same: type another to rename.' => ['resources/dashboard/src/components/NodeId.vue', 'docs/guides/building-a-flow.md'],
        ];

        foreach ($quoted as $sentence => [$file, $page]) {
            $this->assertStringContainsString($sentence, file_get_contents($root.'/'.$file), $file);
            $this->assertStringContainsString($sentence, $this->page($page));
        }
        $this->assertStringContainsString('Version 8 of Support is live with it as it was.', $this->page('docs/guides/dashboard.md'));
    }

    // Fails without: the labels of the two fields, the keys they write and the help of each, as the two nodes' forms have them
    public function test_the_canvas_page_names_the_conditions_and_the_window_as_the_trigger_forms_do()
    {
        $page = $this->page('docs/guides/building-a-flow.md');
        $registry = $this->app->make(Registry::class);

        foreach (['trigger.record', 'trigger.event'] as $type) {
            $fields = array_column($registry->nodeType($type)->form(), null, 'key');
            foreach (['when', 'coalesce_seconds'] as $key) {
                $this->assertStringContainsString("\"{$fields[$key]['label']}\"", $page);
                $this->assertStringContainsString("`{$fields[$key]['help']}`", $page);
                $this->assertStringContainsString("`{$key}`", $page);
            }
        }
    }

    public function test_the_canvas_page_quotes_the_words_of_the_record_trigger_and_the_event_trigger_forms()
    {
        $root = __DIR__.'/../..';
        $code = file_get_contents($root.'/resources/dashboard/src/components/fields/registered.ts')
            .file_get_contents($root.'/resources/dashboard/src/startFields.ts')
            .file_get_contents($root.'/resources/dashboard/src/components/fields/inputFields.ts');
        $page = $this->page('docs/guides/building-a-flow.md');

        // Fails without: the page names a sentence of the form that the code no longer writes, or leaves one of them out.
        foreach ([
            'What a run is given',
            'Named where your application registers the record, and read here.',
            'Named where your application registers the event, and read here.',
            'Read from the newest start this flow has kept.',
            'Nothing says which fields it holds yet.',
            'any value: its type is not named',
            'No record is registered. Your application registers one in its code with ',
            'No event is registered. Your application registers one in its code with ',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $code, $sentence);
            $this->assertStringContainsString($sentence, $page, $sentence);
        }
        $this->assertStringContainsString('Plexus::record()', $code);
        $this->assertStringContainsString('Plexus::event()', $code);
        $this->assertStringContainsString('The record trigger and the event trigger have settings.', $page);
    }

    // Fails without: the flow trigger's settings with their labels and help as its form has them, and the ticked fields in the words the panel draws
    public function test_the_canvas_page_says_the_flow_triggers_form_as_the_panel_draws_it()
    {
        $returns = file_get_contents(__DIR__.'/../../resources/dashboard/src/returns.ts');
        $part = $this->between('**A trigger at the end of a flow\'s run.**', "\n", 'docs/guides/building-a-flow.md');

        foreach ($this->app->make(Registry::class)->nodeType('trigger.flow')->form() as $field) {
            $this->assertStringContainsString("\"{$field['label']}\"", $part);
            $this->assertStringContainsString("`{$field['help']}`", $part);
        }
        foreach ([
            'This flow itself. Each of its runs starts the next, until the chain is as deep as it may be (plexus.chain.max_depth).',
            'Choose a flow to see what it returns.', 'What the flow returns could not be read.',
            'Nothing says which fields this flow returns, so these are shown as stored.',
            'A failed run holds no output, so no field goes with it, and with a condition it starts nothing.',
        ] as $sentence) {
            $this->assertStringContainsString("'{$sentence}'", $returns);
            $this->assertStringContainsString("`{$sentence}`", $part);
        }
        $this->assertStringContainsString('the most that may go. Untick one to tick another.', $returns);
        $this->assertStringContainsString('`'.FlowTrigger::MOST_FIELDS.' are ticked, the most that may go. Untick one to tick another.`', $part);
    }

    public function test_the_guide_says_the_answers_rows_as_the_dashboard_draws_them()
    {
        $root = __DIR__.'/../..';
        $answer = file_get_contents($root.'/resources/dashboard/src/components/fields/answer.ts');
        $types = file_get_contents($root.'/resources/dashboard/src/components/fields/inputFields.ts');
        $page = $this->page('docs/guides/building-a-flow.md');

        // Fails without: the guide names a sentence or a type of the answer's rows that the code no longer writes, or leaves one out.
        foreach ([
            'Add a field',
            'Add what it is',
            'Add values',
            'Paste a schema',
            'This schema names no fields.',
            'Also stored in this answer',
            'The model is asked for the required fields in this order; the others follow by name.',
            'No structured answer: the model answers in text.',
            'No field yet.',
            'They are removed with the last field.',
            'This is not a whole number.',
        ] as $sentence) {
            $this->assertStringContainsString("'{$sentence}'", $answer, $sentence);
            $this->assertStringContainsString($sentence, $page, $sentence);
        }
        foreach (['Text', 'Number', 'Whole number', 'Yes or no', 'List of texts', 'List of numbers', 'List of whole numbers', 'List of yes or no', 'Group of fields', 'List of groups'] as $label) {
            $this->assertStringContainsString("'{$label}'", $types, $label);
            $this->assertStringContainsString("\"{$label}\"", $page, $label);
        }
        $this->assertStringNotContainsString('Edit as JSON', $page);
        $this->assertStringNotContainsString('Add a property', $page);
    }

    public function test_the_node_types_page_says_a_value_inside_a_group_can_be_read()
    {
        $page = $this->page('docs/reference/node-types.md');

        // Fails without: the agent row of What a node gives saying the fields of a group as `structured.<group>.<name>`.
        $this->assertStringContainsString('`structured.<group>.<name>` for each field of a group, as deep as its groups go', $page);
        $this->assertStringNotContainsString('and any other property is `any`', $page);
        $this->assertStringContainsString('a list of groups is one row, a `group` that is a list', $page);
    }

    public function test_the_canvas_page_says_a_go_to_button_is_described_by_its_port()
    {
        // Fails without: "the button is described by its port's name" in "The panel" of docs/guides/building-a-flow.md.
        $panel = $this->between('- *The panel.*', "\n", 'docs/guides/building-a-flow.md');

        $this->assertStringContainsString('the button is described by its port\'s name, so two ports that lead to one node give two buttons a screen reader tells apart', $panel);
        $this->assertStringContainsString(':aria-describedby="`${ids}-port-${i}`"', file_get_contents(__DIR__.'/../../resources/dashboard/src/components/NodePanel.vue'));
    }

    // Fails without: the canvas page saying how a step's form is arranged.
    public function test_the_canvas_page_says_how_the_form_of_a_step_is_arranged(): void
    {
        $source = __DIR__.'/../../resources/dashboard/src/';
        $said = file_get_contents($source.'graph/said.ts');
        $part = $this->between('**The groups of a form.**', "\n", 'docs/guides/building-a-flow.md');

        $values = file_get_contents($source.'components/fields/values.ts');
        $this->assertStringContainsString("FAILURE_LABEL = 'When this step fails'", $values);
        $this->assertStringContainsString('title: FAILURE_LABEL,', $said);
        $this->assertStringContainsString("title: 'Name and connections',", $said);
        foreach (['When this step fails', 'Name and connections'] as $title) {
            $this->assertStringContainsString("\"{$title}\"", $part);
        }

        $panel = file_get_contents($source.'components/NodePanel.vue');
        $this->assertStringContainsString('This version is only read here.', $panel);
        $this->assertStringContainsString('"This version is only read here."', $part);
    }

    // Fails without: the canvas page saying what a card shows and that a shown place is not stored.
    public function test_the_canvas_page_says_what_a_card_shows_and_which_places_are_stored(): void
    {
        $page = 'docs/guides/building-a-flow.md';
        $place = file_get_contents(__DIR__.'/../../resources/dashboard/src/graph/place.ts');
        $said = file_get_contents(__DIR__.'/../../resources/dashboard/src/graph/said.ts');

        $this->assertStringContainsString('.slice(0, 3)', $said);
        $card = $this->between('**What a card says.**', '**Cards that would stand on each other.**', $page);
        $this->assertStringContainsString('in up to three lines what its step does', $card);

        $places = $this->between('**Cards that would stand on each other.**', "\n", $page);
        $this->assertStringContainsString('const CLEAR = 16', $place);
        $this->assertStringContainsString('closer than 16 px', $places);
        $this->assertStringContainsString('const NODE_GAP = 32', $place);
        $this->assertStringContainsString('until 32 px are between them', $places);
        $this->assertStringContainsString('a place the page moved a card to is not stored', $places);
        $this->assertStringContainsString('A drop stores the places of the cards that were dragged', $places);
    }

    public function test_the_canvas_page_says_what_add_a_note_does_and_when_the_note_goes()
    {
        // Fails without: the sentences of "Add a note" in "Editing a node's settings" of docs/guides/building-a-flow.md.
        $editing = $this->between("**Editing a node's settings.**", "\n", 'docs/guides/building-a-flow.md');

        $this->assertStringContainsString('"Add a note" stands first beside "Save as version N"', $editing);
        $this->assertStringContainsString('"Note for version N", with the help "Shown with the version on the versions\' page (optional). At most 2,000 characters."', $editing);
        $this->assertStringContainsString('a blank one is sent as `null`', $editing);
        $this->assertStringContainsString('The note is not an edit: Undo does not take it back', $editing);

        $canvas = file_get_contents(__DIR__.'/../../resources/dashboard/src/pages/Canvas.vue');
        $this->assertStringContainsString('Add a note', $canvas);
        $this->assertStringContainsString("Shown with the version on the versions' page (optional). At most 2,000 characters.", $canvas);
    }

    public function test_contributing_names_every_test_of_the_live_group_by_its_file_and_counts_them()
    {
        $files = array_map('basename', glob(__DIR__.'/../Live/*.php'));
        $page = $this->page('CONTRIBUTING.md');

        // Fails without: the sentence of CONTRIBUTING.md that names each file of tests/Live, and their count.
        $this->assertCount(5, $files);
        foreach ($files as $file) {
            $this->assertStringContainsString("`{$file}`", $page, "CONTRIBUTING.md does not name {$file}.");
        }
        $this->assertStringContainsString('Five test classes, in `tests/Live` under the group `live`, make a real call', $page);
        $this->assertStringContainsString('`ThroughTheBoxLiveTest.php` plays six journeys through the package on Gemini and expects 8 answers, 11 at most', $page);
        $this->assertStringContainsString('`ThroughTheBoxClaudeLiveTest.php` does the same on Claude', $page);
        $this->assertStringContainsString('`NewsExampleLiveTest.php` plays one evaluation of `examples/news.json` on Gemini, its three cases twice each, and expects 16 answers, 40 at most. When a limit of requests a minute stops it, it waits a minute and plays again what errored, twice at most. Each such play is paid for again from its start, so the run may then take more than 40.', $page);
    }

    public function test_the_skills_guide_says_its_counts_of_steps_are_the_least_and_that_a_real_model_may_spend_a_turn_on_a_load_of_nothing()
    {
        // Fails without: the last sentence of the paragraph "A load takes a model turn of its own" in docs/guides/skills.md.
        $this->assertStringContainsString(
            'Neither rule counts a skill the agent is given at once (see "A skill given at once"). These counts are the least that can work, not a margin: a model may spend a turn on a call of the loader that loads nothing. Gemini (gemini-3.5-flash-lite) did so once, on 2026-12-11, in a run of the package\'s own tests: its agent answers in text and had `max_steps` 2, its first call asked for a file the skill does not bundle and its second, by the skill\'s name, never ran, so the run ended `done` with an empty answer. Give an agent with skills a step more than these counts.',
            $this->page('docs/guides/skills.md'),
        );
        // Fails without: the clause of "What a step records" in docs/guides/skills.md on a call that asked for a file.
        $this->assertStringContainsString(
            "A call of the loader that named a skill the model was not given keeps the loader's own answer (`Skill [ghost] does not exist.`), and so does one that asked for a file (`path`), which loads no instructions (`File [instructions.md] is not bundled with skill [draft-message].`, for any file, since a version's skills bundle none); one that failed or never ran has a null result, as any call.",
            $this->page('docs/guides/skills.md'),
        );
    }

    public function test_the_skills_guide_names_the_providers_whose_replayed_load_the_suite_reads_and_that_only_anthropic_is_brought()
    {
        // Fails without: the paragraph "**Which providers this is tested with.**" of docs/guides/skills.md.
        $this->assertStringContainsString(
            "**Which providers this is tested with.** The suite reads the request body that Anthropic's, OpenAI's and Gemini's gateways send for a replayed load: a call of the loader and its answer, with the same id. Only Anthropic's models are brought in the catalog with their prices; another provider's model is added on the Settings page.",
            $this->page('docs/guides/skills.md'),
        );
        // Fails without: the sentence of the one real request, right after that paragraph in docs/guides/skills.md.
        $this->assertStringContainsString(
            'is added on the Settings page. A replayed load was taken by Gemini (gemini-3.5-flash-lite) on 2026-12-08.',
            $this->page('docs/guides/skills.md'),
        );
        // A pin: the model the sentence names is the one the live test asks.
        $this->assertStringContainsString("private const MODEL = 'gemini-3.5-flash-lite';", file_get_contents(__DIR__.'/../Live/GeminiReplayTest.php'));
        foreach ([
            'test_an_assistant_message_that_loaded_a_skill_is_sent_as_the_load_its_answer_and_the_text',
            'test_a_replayed_load_carries_the_same_call_id_on_both_items_for_openai',
            'test_a_replayed_load_is_sent_to_gemini_as_one_function_call_and_its_result_without_a_thought_step',
        ] as $test) {
            $this->assertTrue(method_exists(AgentSkillsTest::class, $test), "AgentSkillsTest has no {$test}.");
        }
        $files = glob(__DIR__.'/../../resources/models/*.php');
        $this->assertSame(['anthropic.php'], array_map('basename', $files));
        $this->assertSame(['anthropic'], array_values(array_unique(array_column(require $files[0], 'provider'))));
    }

    public function test_the_extension_samples_register_and_run()
    {
        $directory = resource_path('handbook');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/Hours.txt', 'We answer from nine to five.');

        try {
            eval($this->sample('tool-class'));
            eval($this->sample('node-class'));
            eval($this->sample('provider'));
            (new PlexusServiceProvider($this->app))->boot();

            $registry = $this->app->make(Registry::class);
            $this->assertTrue($registry->hasTool('lookup'));
            $this->assertTrue($registry->hasGuard('max_length'));
            $this->assertSame(['limit'], array_column($registry->guardFields('max_length'), 'key'));
            $this->assertTrue($registry->hasSource('handbook'));
            $this->assertTrue($registry->hasHistory('last_four'));
            $this->assertTrue($registry->has('shout'));
            // The samples' own two, the versions of the package's built-in node types aside.
            $this->assertSame(
                ['house_style' => '2026-11', 'tool:lookup' => '2026-11'],
                array_diff_key($registry->versions(), ['node:agent' => true, 'node:approval' => true, 'node:classify' => true, 'node:delay' => true, 'node:judge' => true, 'node:subflow' => true]),
            );

            $plexus = $this->app->make(Plexus::class);
            $acted = $plexus->import([
                'plexus' => 1,
                'flow' => ['slug' => 'acts', 'name' => 'Acts'],
                'version' => ['graph' => [
                    'schema' => 1,
                    'nodes' => [
                        ['id' => 'start', 'type' => 'trigger.manual'],
                        ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'lookup', 'arguments' => ['q' => '{{ input.text }}']]],
                        ['id' => 'cut', 'type' => 'guard', 'config' => ['use' => 'max_length', 'limit' => 5, 'text' => '{{ nodes.look.result }}']],
                        ['id' => 'loud', 'type' => 'shout'],
                        ['id' => 'end', 'type' => 'output'],
                    ],
                    'edges' => [
                        ['from' => 'start', 'port' => 'out', 'to' => 'look'],
                        ['from' => 'look', 'port' => 'out', 'to' => 'cut'],
                        ['from' => 'cut', 'port' => 'out', 'to' => 'loud'],
                        ['from' => 'loud', 'port' => 'out', 'to' => 'end'],
                    ],
                ]],
            ]);
            // The tool's version is in the hash of the version whose graph names it, and the global in every one.
            $this->assertSame(['house_style' => '2026-11', 'tool:lookup' => '2026-11'], $acted->host);
            $run = $plexus->run('acts', ['text' => 'apple'], version: $acted);
            $this->assertSame('done', $run->status);
            $this->assertSame('FOUND', $run->output['text']);

            $fake = new FakeCaller($this->answer('Nine.'));
            $this->app->instance(Caller::class, $fake);
            $asked = $plexus->import([
                'plexus' => 1,
                'flow' => ['slug' => 'asks', 'name' => 'Asks'],
                'version' => [
                    'graph' => [
                        'schema' => 1,
                        'nodes' => [
                            ['id' => 'start', 'type' => 'trigger.chat'],
                            ['id' => 'agent', 'type' => 'agent', 'config' => ['instructions' => 'Answer.', 'knowledge' => ['handbook'], 'history' => 'last_four']],
                            ['id' => 'end', 'type' => 'output'],
                        ],
                        'edges' => [
                            ['from' => 'start', 'port' => 'out', 'to' => 'agent'],
                            ['from' => 'agent', 'port' => 'out', 'to' => 'end'],
                        ],
                    ],
                    'knowledge' => ['handbook' => ['driver' => 'in_context', 'source' => 'handbook']],
                ],
            ]);
            // The global alone of the host's: the history builder has no version, and the agent type's own is the package's.
            $this->assertSame(['house_style' => '2026-11'], array_diff_key($asked->host, ['node:agent' => true]));
            $thread = $plexus->thread('asks', 'user');
            foreach (range(1, 6) as $number) {
                $thread->messages()->create(['role' => $number % 2 ? 'user' : 'assistant', 'text' => "message {$number}"]);
            }
            $plexus->run('asks', ['text' => 'When?'], $thread, $asked);

            $this->assertStringContainsString('We answer from nine to five.', $fake->specs[0]->instructions);
            $this->assertSame(['message 3', 'message 4', 'message 5', 'message 6'], array_column($fake->specs[0]->messages, 'text'));
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_the_form_sample_describes_settings_in_the_shape_the_dashboard_reads_and_the_node_runs()
    {
        eval($this->sample('node-form'));
        $plexus = $this->app->make(Plexus::class);
        $plexus->node(new StampNode);

        $form = $this->app->make(Registry::class)->nodeType('stamp')->form();
        $this->assertSame(['mark', 'style', 'times', 'after'], array_column($form, 'key'));
        $this->assertSame(['text', 'choice', 'number', 'list'], array_column($form, 'kind'));
        foreach ($form as $field) {
            $this->assertIsString($field['label']);
            $this->assertIsString($field['help']);
        }
        $this->assertSame(['plain' => 'As it is', 'loud' => 'In capitals'], $form[1]['options']);

        $version = $plexus->import([
            'plexus' => 1,
            'flow' => ['slug' => 'stamps', 'name' => 'Stamps'],
            'version' => ['graph' => [
                'schema' => 1,
                'nodes' => [
                    ['id' => 'start', 'type' => 'trigger.manual'],
                    ['id' => 'stamp', 'type' => 'stamp', 'config' => ['mark' => 'hi', 'style' => 'loud', 'times' => 2, 'after' => ['now']]],
                    ['id' => 'end', 'type' => 'output'],
                ],
                'edges' => [
                    ['from' => 'start', 'port' => 'out', 'to' => 'stamp'],
                    ['from' => 'stamp', 'port' => 'out', 'to' => 'end'],
                ],
            ]],
        ]);
        $run = $plexus->run('stamps', ['text' => 'there'], version: $version);

        $this->assertSame('done', $run->status);
        $this->assertSame('HI HI there now', $run->output['text']);
    }

    public function test_the_php_sample_imports_and_runs_the_worked_example()
    {
        // Fails without: the sample being on the worked example's page, where a reader of the example finds it.
        $this->assertStringContainsString('<!-- sample: run-from-php -->', $this->page('docs/a-worked-example.md'));

        $directory = base_path('flows');
        File::ensureDirectoryExists($directory);
        File::copy(__DIR__.'/../fixtures/decide.json', $directory.'/decide.json');

        try {
            $this->app->instance(Caller::class, new FakeCaller(
                $this->answer('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.']),
                $this->answer('', ['kind' => 'decline', 'lang' => 'en', 'text' => '']),
            ));

            eval($this->sample('run-from-php'));

            $this->assertSame('done', $first->status);
            $this->assertSame('We build agent flows for Laravel.', $first->output['text']);
            $this->assertSame('I cannot help with that.', $second->output['text']);
            $this->assertInstanceOf(Run::class, $second);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_the_classify_example_is_the_fixture_and_imports()
    {
        $blocks = $this->marked('file');

        $this->assertArrayHasKey('tests/fixtures/classify.json', $blocks);
        $this->assertSame(trim(file_get_contents(__DIR__.'/../fixtures/classify.json')), trim($blocks['tests/fixtures/classify.json'][1]));

        $version = $this->app->make(Plexus::class)->import(json_decode($blocks['tests/fixtures/classify.json'][1], true));
        $this->assertSame('draft', $version->state);
        $this->assertSame(['en', 'lt', 'other'], $this->app->make(Registry::class)->nodeType('classify')->ports(collect($version->graph['nodes'])->firstWhere('id', 'classify')['config']));
    }

    public function test_the_classify_table_names_every_key_the_node_reads_and_only_those()
    {
        preg_match_all('/^\| (`[^|]+`) \|/m', $this->between('### `classify`', '### `condition`', 'docs/reference/node-types.md'), $rows);
        $documented = [];
        foreach ($rows[1] as $cell) {
            preg_match_all('/`([a-z_]+)`/', $cell, $names);
            array_push($documented, ...$names[1]);
        }
        sort($documented);

        // What the node reads: every $config['key'] and array_key_exists('key', $config) of it, of the trait it shares
        // and of the model fields that trait checks, and the keys those check in a loop.
        $source = file_get_contents(__DIR__.'/../../src/Nodes/ClassifyNode.php').file_get_contents(__DIR__.'/../../src/Nodes/CallsTheModel.php')
            .file_get_contents(__DIR__.'/../../src/Nodes/ModelFields.php');
        preg_match_all('/\$config\[\'([a-z_]+)\'\]|array_key_exists\(\'([a-z_]+)\', \$config\)/', $source, $read);
        $keys = array_merge(array_filter($read[1]), array_filter($read[2]));
        preg_match('/foreach \(\[([^\]]+)\] as \$key\)/', $source, $loop);
        preg_match_all('/\'([a-z_]+)\'/', $loop[1], $looped);
        $keys = array_values(array_unique(array_merge($keys, $looped[1])));
        sort($keys);

        $this->assertSame($keys, $documented);

        // And each documented key but `temperature` is one the node checks: a wrong value of it is named as a problem.
        $node = $this->app->make(Registry::class)->nodeType('classify');
        $sound = ['classes' => ['language' => ['labels' => ['en' => 'English.', 'lt' => 'Lithuanian.']]]];
        $this->assertSame([], $node->problems($sound));
        $wrong = ['classes' => [], 'route' => 'nope', 'input' => 5, 'instructions' => 5, 'history' => 'nope', 'knowledge' => 'x',
            'provider' => 5, 'model' => 5, 'max_tokens' => 0, 'timeout' => 0, 'options' => 'x', 'stops' => ['later']];
        foreach (array_diff($documented, ['temperature']) as $key) {
            $problems = $node->problems([$key => $wrong[$key]] + $sound);
            $this->assertNotSame([], array_filter($problems, fn ($problem) => str_starts_with($problem, $key)), "A wrong {$key} is not a problem.");
        }
        // A temperature the model does not take is not sent, and never a problem: a stored version keeps running.
        $this->assertSame([], $node->problems(['temperature' => 'x'] + $sound));
    }

    // Fails without: the page names only `reason` as a refused class name, or names one the code does not refuse.
    public function test_the_classify_section_names_the_refused_class_names_and_when()
    {
        $section = $this->between('### `classify`', '### `condition`', 'docs/reference/node-types.md');
        $this->assertStringContainsString("A class may not be named `reason`, which holds the model's reason. Nor may a class be named `route` or `ended_at`, which a run writes over the last node's output: a graph with such a class is refused in an import, a save and a draft, while a stored version that has one still opens and runs.", $section);

        $node = $this->app->make(Registry::class)->nodeType('classify');
        foreach (['reason', 'route', 'ended_at'] as $name) {
            $this->assertStringContainsString("`{$name}`", $section);
        }
        $this->assertSame([], $node->problems(['classes' => ['route' => ['labels' => ['a' => 'A.', 'b' => 'B.']]]]), 'A read is not refused for route; only a write is.');
    }

    public function test_the_agent_and_classify_sections_document_stops_and_the_ports_it_adds()
    {
        $registry = $this->app->make(Registry::class);

        foreach (['agent' => ['### `agent`', '#### Tools'], 'classify' => ['### `classify`', '### `condition`']] as $type => [$from, $to]) {
            $section = $this->between($from, $to, 'docs/reference/node-types.md');
            $this->assertMatchesRegularExpression('/^\| `stops` \|/m', $section, "The {$type} table has no stops.");
            foreach (array_diff($registry->nodeType($type)->ports(['stops' => ['refused', 'cut']]), $registry->nodeType($type)->ports([])) as $port) {
                $this->assertStringContainsString("`{$port}`", $section, "The {$type} section does not name the port {$port}.");
            }
        }
    }

    public function test_the_agent_section_says_a_draft_whose_output_the_sdk_cannot_build_is_refused()
    {
        $section = $this->between('### `agent`', '#### Tools', 'docs/reference/node-types.md');

        $this->assertStringContainsString('A draft whose `output` has a property the installed framework cannot build', $section);
        $this->assertStringContainsString('`agent: output.properties.{name} cannot be built:`', $section);
        $this->assertStringContainsString('`output.properties.{name} must be a JSON Schema object`', $section);
        $this->assertStringContainsString('`output.properties.{name} cannot be built` with no reason', $section);
        $this->assertStringContainsString('a general `anyOf` (not a nullable one) is refused on Laravel 12 and drafted on Laravel 13', $section);

        // The page's sentences are the ones the code writes.
        $code = file_get_contents(__DIR__.'/../../src/Agents/FlowAgent.php');
        $this->assertStringContainsString('"output.properties.{$name} must be a JSON Schema object"', $code);
        $this->assertStringContainsString('"output.properties.{$name} cannot be built: {$e->getMessage()}"', $code);
        $this->assertStringContainsString('"output.properties.{$name} cannot be built"', $code);
        $this->assertStringContainsString('A version stored before the check still opens and runs, and fails only a run that reaches the node; saving it again, or drafting it anew with its documents, is refused the same way.', $section);
    }

    public function test_the_node_types_page_names_the_effort_keys_and_the_choice_that_writes_them()
    {
        // Fails without: "`output_config.effort` for Anthropic" in the agent's `options` row of docs/reference/node-types.md.
        $agent = $this->between('### `agent`', '### `judge`', 'docs/reference/node-types.md');

        $this->assertStringContainsString('(for example `thinking`, or `output_config.effort` for Anthropic and `reasoning.effort` for OpenAI)', $agent);
        $this->assertStringContainsString('Where the catalog names a model\'s efforts, the node\'s form has an "Effort" choice under "Settings of {model}" that writes this key.', $agent);
        $this->assertStringNotContainsString('`effort` for Anthropic', $agent);
    }

    // Fails without: the agent's rows naming plexus.temperatures and plexus.model_settings and a node with no model sending none, and the config rows saying an Anthropic entry is not read and a toggle that is off writes no key
    public function test_the_documentation_names_the_two_config_keys_of_a_models_settings(): void
    {
        $agent = $this->between('### `agent`', '#### Tools', 'docs/reference/node-types.md');
        $this->assertStringContainsString('[`plexus.temperatures`](configuration.md)', $agent);
        $this->assertStringContainsString('[`plexus.model_settings`](configuration.md)', $agent);
        $this->assertStringContainsString('A node with no `model` sends none.', $agent);

        $configuration = $this->page('docs/reference/configuration.md');
        preg_match('/^\| `temperatures` \| `array` \| `\[\]` \| (.+) \|$/m', $configuration, $temperatures);
        $this->assertStringContainsString('An entry for a model of Anthropic is not read', $temperatures[1]);
        config(['plexus.temperatures' => ['claude-opus-4-1' => 0.5]]);
        $this->assertSame(1.0, $this->app->make(ModelCatalog::class)->highest('claude-opus-4-1'));

        preg_match('/^\| `model_settings` \| `array` \| `\[\]` \| (.+) \|$/m', $configuration, $settings);
        foreach (ModelSettings::KINDS as $kind) {
            $this->assertStringContainsString("`{$kind}`", $settings[1]);
        }
        $this->assertStringContainsString('A toggle that is off writes no key.', $settings[1]);
    }

    public function test_the_settings_example_is_valid_and_shows_every_key_and_reason()
    {
        $blocks = $this->marked('settings');
        $this->assertArrayHasKey('example', $blocks);
        $settings = json_decode($blocks['example'][1], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([], Settings::problems($settings));

        $constants = (new \ReflectionClass(Settings::class))->getConstants();
        $this->assertEqualsCanonicalizing($constants['KEYS'], array_keys($settings));
        $this->assertEqualsCanonicalizing($constants['REASONS'], array_keys($settings['refused']));
    }

    public function test_the_schedule_sample_schedules_the_tick_first_then_prune_daily_and_the_digest_weekly()
    {
        eval($this->sample('schedule'));

        $events = $this->app->make(Schedule::class)->events();
        $this->assertCount(3, $events);

        // The tick is defined first, in the foreground, with no lock of its own: the key of its minute is what keeps a
        // second tick, or a second scheduler, from starting anything.
        $this->assertArrayHasKey('plexus:schedule', Artisan::all());
        $this->assertStringEndsWith('plexus:schedule', $events[0]->command, 'plexus:schedule is not the first event.');
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertFalse($events[0]->runInBackground);
        $this->assertFalse($events[0]->withoutOverlapping);
        $this->assertFalse($events[0]->onOneServer);

        foreach (['plexus:prune' => '0 0 * * *', 'plexus:digest' => '0 0 * * 0'] as $command => $expression) {
            $this->assertArrayHasKey($command, Artisan::all(), "{$command} does not exist.");
            $event = collect($events)->first(fn ($event) => str_ends_with($event->command, $command));
            $this->assertNotNull($event, "{$command} is not scheduled.");
            $this->assertSame($expression, $event->expression);
        }
    }

    public function test_the_framework_runs_the_events_that_are_due_in_the_order_they_were_defined()
    {
        $order = [];
        ScheduleFacade::call(function () use (&$order) {
            $order[] = 'first';
        })->everyMinute();
        ScheduleFacade::call(function () use (&$order) {
            $order[] = 'second';
        })->everyMinute();

        Artisan::call('schedule:run');

        $this->assertSame(['first', 'second'], $order);
    }

    public function test_the_schedules_example_is_sound_and_holds_entries_of_the_five_keys()
    {
        $blocks = $this->marked('settings');
        $this->assertArrayHasKey('schedules', $blocks);
        $settings = json_decode($blocks['schedules'][1], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame([], Settings::problems($settings));
        $this->assertSame(['schedules'], array_keys($settings));
        $this->assertGreaterThan(1, count($settings['schedules']));
        foreach ($settings['schedules'] as $entry) {
            $this->assertEqualsCanonicalizing(['name', 'cron', 'timezone', 'input', 'on'], array_keys($entry));
        }
    }

    public function test_the_schedules_and_dashboard_parts_say_what_is_asked_of_a_time_that_is_off()
    {
        $off = fn (array $change) => Settings::problems(['schedules' => [$change + $this->entry(cron: '61 * * * *', timezone: 'Mars/Olympus', on: false)]]);
        $this->assertSame([], $off([]));
        $this->assertCount(2, $off(['on' => true]));
        $this->assertCount(1, $off(['timezone' => str_repeat('z', 101)]));

        // Fails without: the rule of an entry that is off, and what a save of the dashboard asks beyond it.
        $this->assertStringContainsString('The rules above for `cron` and `timezone` hold for an entry that is on.', $this->between('**The setting.**', '**The scheduler\'s line.**', 'docs/guides/schedules.md'));
        $this->assertStringContainsString('the command does not read its `cron` and `timezone`', $this->between('**The setting.**', '**The scheduler\'s line.**', 'docs/guides/schedules.md'));
        $this->assertStringContainsString('each may be any UTF-8 text of at most 100 characters, and the entry cannot be switched on until both keep those rules.', $this->between('## Schedules', "\n## ", 'docs/guides/schedules.md'));
        $this->assertStringContainsString('Two such times hold each other: neither can be edited, switched off or deleted alone', $this->started());
        // Fails without: what mends two times stored with a fault past the check.
        $this->assertStringContainsString('with two or more such times only `php artisan plexus:settings` mends them', $this->started());
        // Fails without: the rules a time that is on keeps, which are the check's: they are neither more nor less than what this host can read.
        $this->assertCount(1, $off(['cron' => '0 8 * * 1', 'timezone' => '+02:00', 'on' => true]));
        $this->assertSame('+02:00', (new \DateTimeZone('+02:00'))->getName());
        $this->assertSame([], $off(['cron' => '0 22-2 * * *', 'timezone' => 'UTC', 'on' => true]));
        $this->assertStringContainsString('it cannot be switched on until it keeps those rules', $this->started());
        $this->assertStringContainsString('A time typed in the form must keep the setting\'s rules whether it is on or off.', $this->started());
    }

    public function test_the_schedules_part_quotes_the_lines_the_command_prints()
    {
        Queue::fake();
        Exceptions::fake();
        $part = $this->between('## Schedules', "\n## ", 'docs/guides/schedules.md');
        $lines = [
            'held' => 'Run {run} of {flow} already holds this minute of the schedule {schedule}.',
            'refused' => 'Stored run {run} of {flow} as refused ({reason}) for the schedule {schedule}.',
            'asked' => 'Asked for run {run} of {flow} for the schedule {schedule}.',
            'asleep' => 'Left the schedule {schedule} of {flow} asleep: its active version does not start at a schedule trigger.',
            'sync' => 'Nothing was started: the queue would play a run inside the scheduler. Set a queue connection a worker plays.',
            'failed' => 'The schedule {schedule} of {flow} failed: {error}',
            'unread' => 'The schedules of {flow} could not be read: {error}',
            'idle' => 'No schedule was due.',
            'closed' => 'Closed {n} wait(s) whose time had passed.',
            'sent' => 'Handed {n} wait(s) to the queue again.',
            'unsent' => 'Left {n} wait(s) unsent: the queue would play a run inside the scheduler. Set a queue connection a worker plays.',
            'swept' => 'The waits could not be swept: {error}',
        ];
        $this->assertCount(12, $lines);
        foreach ($lines as $template) {
            $this->assertStringContainsString("`{$template}`", $part);
        }
        $fill = fn (string $key, array $with) => str_replace(array_map(fn ($name) => '{'.$name.'}', array_keys($with)), array_values($with), $lines[$key]);

        // An empty database, and a queue that would play the run inside the scheduler.
        $this->assertSame([0, [$lines['idle']]], $this->tick('2026-12-07 06:00:00'));
        $this->scheduled([$this->entry('a')]);
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertSame([1, [$lines['sync']]], $this->tick('2026-12-07 06:00:00'));

        // A queue a worker plays: asked, held by a second tick, and left asleep by a flow of another trigger.
        config(['plexus.queue.connection' => 'database']);
        $this->assertSame(0, $this->tick('2026-12-07 06:00:00')[0]);
        $run = Run::sole();
        $this->assertSame([0, [$fill('held', ['run' => $run->getKey(), 'flow' => 'decide', 'schedule' => 'a'])]], $this->tick('2026-12-07 06:00:30'));
        Flow::query()->where('slug', 'decide')->delete();
        $this->scheduled([$this->entry('b')], [], 'trigger.chat', 'chatty');
        $this->assertSame([0, [$fill('asleep', ['flow' => 'chatty', 'schedule' => 'b'])]], $this->tick('2026-12-07 06:00:45'));
        Flow::query()->where('slug', 'chatty')->delete();

        // The first time of an entry, and a second that comes while the run before it is at it.
        $this->scheduled([$this->entry('c', '* * * * *')], [], 'trigger.schedule', 'twice');
        [, $out] = $this->tick('2026-12-07 06:02:00');
        $first = Run::query()->where('caller', 'schedule:c')->sole();
        $this->assertSame([$fill('asked', ['run' => $first->getKey(), 'flow' => 'twice', 'schedule' => 'c'])], $out);
        [, $out] = $this->tick('2026-12-07 06:03:00');
        $refused = Run::query()->where('failure', 'overlap')->sole();
        $this->assertSame([$fill('refused', ['run' => $refused->getKey(), 'flow' => 'twice', 'reason' => 'overlap', 'schedule' => 'c'])], $out);
        Flow::query()->where('slug', 'twice')->delete();

        // A fault of one entry, and of the list of one flow.
        $broken = $this->scheduled([$this->entry('d', '* * * * *')], [], 'trigger.schedule', 'broken');
        DB::table($broken->getTable())->where($broken->getKeyName(), $broken->getKey())->update(['settings' => json_encode(['schedules' => [$this->entry('d', '61 * * * *')]])]);
        $worse = $this->scheduled([$this->entry('e', '* * * * *')], [], 'trigger.schedule', 'worse');
        DB::table($worse->getTable())->where($worse->getKeyName(), $worse->getKey())->update(['settings' => json_encode(['schedules' => 'soon'])]);
        [$code, $out] = $this->tick('2026-12-07 06:04:00');
        $this->assertSame(1, $code);
        $this->assertContains($fill('unread', ['flow' => 'worse', 'error' => 'UnexpectedValueException: The schedules are not a list.']), $out);
        $this->assertCount(1, array_filter($out, fn (string $line) => str_starts_with($line, $fill('failed', ['schedule' => 'd', 'flow' => 'broken', 'error' => 'InvalidArgumentException: ']))));
    }

    public function test_the_schedules_part_quotes_what_the_code_and_the_framework_say()
    {
        $part = $this->between('## Schedules', "\n## ", 'docs/guides/schedules.md');

        // The heading of a run's page (the words of its failure map and the code), which the dashboard's own test holds, and the framework's report of a command that fails.
        $this->assertStringContainsString('`Refused: the run before it had not ended (overlap)`', $part);
        $this->assertStringContainsString('`Scheduled command […] failed with exit code [1].`', $part);
        $this->assertStringContainsString('failed with exit code [{$event->exitCode}].', file_get_contents((new \ReflectionClass(ScheduleRunCommand::class))->getFileName()));

        // A key is at most 96 characters, a name of 64 and the offset of a wildcard entry in it.
        $key = Schedules::key(str_repeat('a', 64), new \DateTimeImmutable('2026-12-07 06:00:00', new \DateTimeZone('UTC')), 'Europe/Vilnius', '0 * * * *');
        $this->assertSame(96, strlen($key));
        $this->assertStringContainsString('at most 96 characters', $part);
        $this->assertStringContainsString('`schedule:monday-morning:2026-12-07T08:00`', $part);
        $this->assertStringContainsString('`schedule:poll:2026-10-25T03:30+03:00`', $part);

        // The library and the framework ask for the same range, as the package's own requirement says.
        $this->assertStringContainsString('`dragonmantank/cron-expression` (`^3.4`)', $this->page('docs/reference/installation.md'));
        $this->assertStringContainsString('(`triggered_by`, `manual`, `draft`, `chat`, `evaluation`, `schedule`, `webhook`, `record`, `event`, `flow`, `subflow`, `mail` or `mcp`:', $this->between('## What a run records', "\n## ", 'docs/reference/run-records.md'));
    }

    // Fails without: the page saying what the key of a mail's run is made of, and the key of its refusal
    public function test_the_run_records_page_names_a_mails_key(): void
    {
        Queue::fake();
        $this->listeningToMail();
        $this->assertSame('mail:'.hash('sha256', "support\nm-1"), $this->handOver('m-1')[0]->request_key);

        $runs = $this->between('Every run is a row in `plexus_runs`', "\n", 'docs/reference/run-records.md');
        $this->assertStringContainsString('`mail` a run a mail trigger asked for, whose `caller` is `mailbox:<name>` and whose key is `mail:` and the SHA-256 of the mailbox\'s name, a line break and the key your code gave', $runs);
        $this->assertStringContainsString('or the same with `event`, `flow` or `mailbox`', $this->page('docs/reference/run-records.md'));
    }

    // Fails without: the kind `run` and the answer `ended` in the table of a wait's columns, and the caller of a called run
    public function test_the_run_records_page_names_a_wait_for_a_run_and_a_called_runs_caller()
    {
        $page = $this->page('docs/reference/run-records.md');
        foreach (['kind' => WaitKind::RUN, 'answer' => WaitAnswer::ENDED] as $column => $word) {
            $this->assertSame(1, preg_match('/^\| `'.$column.'` \| (.+) \|$/m', $page, $row));
            $this->assertStringContainsString("`{$word}`", $row[1]);
        }
        $this->assertStringContainsString('`subflow` a run a node of another flow called, whose `caller` is `flow:<that flow\'s slug>`', $this->between('Every run is a row in `plexus_runs`', "\n", 'docs/reference/run-records.md'));
    }

    /** A flow row written as raw text, the way a stored row stands. */
    private function rawSettingsFlow(string $slug, string $settings): Flow
    {
        DB::table('plexus_flows')->insert(['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings, 'created_at' => now(), 'updated_at' => now()]);

        return Flow::bySlug($slug);
    }

    private function rawSettings(Flow $flow): mixed
    {
        return json_decode((string) DB::table('plexus_flows')->where('id', $flow->id)->value('settings'), false);
    }

    public function test_the_fences_part_says_what_a_flows_settings_keep_as_the_model_stores_them()
    {
        $page = $this->page('docs/guides/fences.md');

        $this->assertStringContainsString('A whole number written `1.0` is stored `1.0`', $page);
        $this->assertStringContainsString('an empty `budget`, `breaker` or `refused`, an empty entry of `limits` or of `schedules`, an empty `input` of a time and settings with no key at all are stored as `{}`', $page);
        $this->assertStringContainsString('`limits` and `schedules` themselves are lists, and an empty one is stored `[]`; an empty object nested inside a filled `input` is stored `[]`', $page);
        $this->assertStringContainsString('A stored row changes only at its next save that changes its settings, and there is no migration and no command.', $page);
        $this->assertStringContainsString('A number given over a stored number of the same value in the other type (`10` over `10.0`, or the reverse) is a change: the row is written, one change is recorded and the host\'s check is asked.', $page);
        $this->assertStringContainsString('A flow\'s cases and the history of their changes, an evaluation\'s gate, comparison and results, the catalog\'s prices, and the options and the history of their changes are kept the same way.', $page);
        $this->assertStringContainsString('A version keeps its empty maps the same way, and a whole float\'s fraction only in its layout and in its mark (see [The flow file](../reference/flow-file.md)).', $page);
        $this->assertStringContainsString('Runs, steps, the calls of tools, messages, threads and entries are kept the same way (see [What a run records](../reference/run-records.md#what-a-run-records)).', $page);
        // Nineteen models keep their JSON, and no other: the flow, a settings change, a case change, an option, an option's change, a catalog model, an evaluation, its result, the version, a run, a step, a tool's call, a message, a thread, a thread's entry, a skill, a wait, a firing and a kept state.
        $users = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match('/^[ \t]+use\s[^;]*\bKeepsJson\b/m', (string) file_get_contents($file->getPathname())) === 1) {
                $users[] = $file->getBasename('.php');
            }
        }
        sort($users);
        $this->assertSame(['CaseChange', 'CatalogModel', 'Evaluation', 'EvaluationResult', 'Firing', 'Flow', 'Halt', 'Message', 'Option', 'OptionChange', 'Run', 'SettingsChange', 'Skill', 'Step', 'Thread', 'ThreadEntry', 'ToolCall', 'Version', 'Wait'], $users);

        // The maps the page names are the ones the model declares but `trigger`, and the lists are not among them.
        $this->assertSame(['$', 'budget', 'breaker', 'refused', 'trigger', 'limits.*', 'schedules.*', 'schedules.*.input'], Flow::JSON_MAPS['settings']);
        $this->assertSame(['judge.options', 'cases.*.turns.*', 'cases.*.good.*.earlier.*', 'cases.*.bad.*.earlier.*'], Flow::JSON_MAPS['cases']);

        // What it says is what a save does: a float kept, each empty map an object, a nested empty object a list, the lists lists.
        $flow = $this->rawSettingsFlow('news', '{"time_limit":30}');
        $asked = 0;
        $this->app->make(Plexus::class)->settingsCheck(function () use (&$asked) {
            $asked++;

            return [];
        });
        $flow->update(['settings' => [
            'budget' => ['day' => 1.0, 'month' => 2.5, 'currency' => 'EUR', 'usd_rate' => 1.0],
            'refused' => [],
            'schedules' => [['name' => 'a', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => [], 'on' => true], ['name' => 'b', 'cron' => '0 9 * * 1', 'timezone' => 'UTC', 'input' => ['x' => []], 'on' => true]],
        ]]);
        $this->assertSame(1, $asked);
        $stored = json_encode($this->rawSettings($flow), JSON_PRESERVE_ZERO_FRACTION);
        $this->assertStringContainsString('"day":1.0', $stored);
        // (An empty budget, breaker or limit is no sound setting; the maps' own pins hold those in SettingsKeepJsonTest.)
        foreach (['"refused":{}', '"input":{}', '"input":{"x":[]}'] as $said) {
            $this->assertStringContainsString($said, $stored);
        }
        $this->assertSame([], Flow::bySlug('news')->settings['refused']);

        $kept = $this->rawSettingsFlow('empty', '[]');
        $kept->update(['settings' => []]);
        $kept->update(['settings' => ['time_limit' => 5]]);
        $kept->update(['settings' => []]);
        $this->assertSame('{}', trim((string) DB::table('plexus_flows')->where('slug', 'empty')->value('settings')));

        // A number given over the same value in the other type is a change: the row, one change and the check.
        $flow = Flow::bySlug('news');
        $asked = 0;
        $before = DB::table('plexus_settings_changes')->count();
        $flow->update(['settings' => ['budget' => ['day' => 1] + $flow->settings['budget']] + $flow->settings]);
        $this->assertSame([1, $before + 1], [$asked, DB::table('plexus_settings_changes')->count()]);
    }

    public function test_the_evaluating_page_says_what_a_flows_cases_keep_as_the_model_stores_them()
    {
        $page = $this->page('docs/guides/evaluating.md');

        $this->assertStringContainsString('a number in a case saved from a file, the console or code is stored as it was written (`2.0` stays `2.0`; the [dashboard\'s forms](dashboard.md) send what they edit back as the browser read it, so a whole float there is stored without its fraction), and a group\'s `threshold` is always stored as a float (`1.0`, `0.95`).', $page);
        $this->assertStringContainsString('An empty `judge.options`, a turn that gives nothing and an empty output in an example\'s `earlier` list are stored `{}`, and an empty object anywhere else in a turn, a check or an example is stored `[]`.', $page);
        $this->assertStringContainsString('no hash moves, so an evaluation that passed keeps counting.', $page);
        $this->assertStringContainsString('storing a file equal to the stored set writes nothing, except that a whole float an earlier release stored as an integer (a group threshold of exactly 1 is always one) is written once with its fraction, with no change of the cases recorded for it.', $page);
        $this->assertStringContainsString('The history of the changes shows a threshold of exactly 1 of a set saved now as `1.0`, where a row an earlier release wrote shows `1`.', $page);
        $this->assertStringContainsString('a rewrite that changes only a number\'s type records no change of the cases, where a flow\'s settings record one.', $page);
        $this->assertStringContainsString('A turn\'s `2.0` reaches a run as a float, and a condition\'s [`equals`](../reference/node-types.md#condition) is identical only to the same type, so `2.0` does not equal `2`.', $page);
        $this->assertStringContainsString('### `condition`', $this->page('docs/reference/node-types.md'));
        $this->assertStringContainsString('A flow\'s cases are the same on MySQL: a group threshold that an earlier release stored as `1` becomes `1.0` when the equal set is given again in a later second than the one the row\'s `updated_at` holds and stays `1` in the same one, and no case change is recorded either way, since the hash of the cases has not moved. An option saved as `15` over a stored `15.0`, or the reverse, records a change; the number is stored there when the save also changes who set the option or by which way, or comes in a later second than the option\'s last, and until it is stored each such save records a change again.', $this->page('docs/reference/installation.md'));

        $this->assertStringContainsString('each form sends what it edits back as the browser read it (the case form its case, the set\'s form the judge), so a whole float in it (`2.0`, or `1.0` in a judge\'s `options`) is stored `2` or `1` and that number alone records no change, while the other cases keep theirs (on MySQL\'s own JSON type the stored number keeps its type when the save comes in the second of the row\'s last write, see [Requirements and install](../reference/installation.md#requirements-and-install)).', $this->page('docs/guides/dashboard.md'));
        $this->assertStringContainsString('A value that is a whole number above zero, a string of its digits or a float with no fraction of at least 1 (`15.0` reads as 15) is a setting; anything else is none, such as `0`, `-5` or `0.0`.', $this->page('docs/reference/configuration.md'));

        $plexus = $this->app->make(Plexus::class);
        $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $set['groups']['declining']['threshold'] = 1;
        $set['judge'] = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900, 'options' => []];
        $set['cases'][1]['turns'][0] = ['text' => 'x', 'amount' => 2.0];
        $set['cases'][1]['good'][0]['earlier'] = [[]];
        $plexus->cases('decide', $set);

        $raw = json_decode((string) DB::table('plexus_flows')->where('slug', 'decide')->value('cases'), false);
        $this->assertSame(1.0, $raw->groups->declining->threshold);
        $this->assertSame(2.0, $raw->cases[1]->turns[0]->amount);
        $this->assertInstanceOf(\stdClass::class, $raw->judge->options);
        $this->assertInstanceOf(\stdClass::class, $raw->cases[1]->good[0]->earlier[0]);
        $this->assertSame([], Flow::bySlug('decide')->cases['judge']['options']);

        $hash = Flow::bySlug('decide')->cases_hash;
        $set['cases'][1]['turns'][0]['amount'] = 2;
        $changes = DB::table('plexus_case_changes')->count();
        $plexus->cases('decide', $set);
        $this->assertSame([$hash, $changes], [Flow::bySlug('decide')->cases_hash, DB::table('plexus_case_changes')->count()]);

        // A whole float over the integer an earlier release stored is written once, and no change is recorded for it.
        $set['cases'][1]['turns'][0]['amount'] = 2.0;
        $plexus->cases('decide', $set);
        $this->assertSame([$hash, $changes], [Flow::bySlug('decide')->cases_hash, DB::table('plexus_case_changes')->count()]);
        if (! $this->databaseComparesNumbersByValue()) {
            $this->assertSame(2.0, json_decode((string) DB::table('plexus_flows')->where('slug', 'decide')->value('cases'), false)->cases[1]->turns[0]->amount);
        }
    }

    public function test_the_flow_file_and_node_types_parts_say_what_a_version_stores_as_the_model_keeps_it()
    {
        $file = $this->page('docs/reference/flow-file.md');

        $this->assertSame(['graph' => ['nodes.*.config'], 'layout' => ['$'], 'knowledge' => ['$'], 'skills' => ['$'], 'host' => ['$'], 'evaluation' => ['gate.groups']], Version::JSON_MAPS);
        $this->assertStringContainsString('**What a version stores.** A version stores a node\'s empty `config`, an empty `knowledge`, an empty `host`, an empty `layout` and the empty `groups` of its mark\'s gate as `{}`; an empty object deeper in a node\'s config (an agent\'s `options`, a schema\'s `properties`) is stored `[]`, as a file writes it.', $file);
        $this->assertStringContainsString('What the hash covers (the graph, the knowledge, the skills and the components) does not keep a number\'s type: a whole number written `1.0` is stored `1`, because the hash reads `1` and `1.0` as one and a version is found by its hash, so the same content in either form is the same version.', $file);
        $this->assertStringContainsString('A position (`100.0`) and the mark\'s copy of a gate (`rate` `1.0`) keep their fraction when the layout or the mark is written; a file\'s `100.0` over a stored `100` of a version the flow holds is no change and writes nothing, and on MySQL a save from the dashboard that changes only a number\'s type does not take (see [Requirements and install](installation.md#requirements-and-install)).', $file);
        $this->assertStringContainsString('A version stored before this is not rewritten: what its hash covers is never written again, and a layout or a mark only when it next changes. PHP reads them as it always did, and no hash moves.', $file);
        $this->assertStringContainsString('A number is compared with its type: `1` is not `1.0`. A whole float written in a case (`"equals": 1.0`) is stored as the integer `1`, as everything a version\'s hash covers is (see [The flow file](flow-file.md)), so it holds for a value of `1` and not for `1.0`.', $this->page('docs/reference/node-types.md'));
        $this->assertStringContainsString('A version\'s layout is stricter on MySQL: the dashboard\'s save of one whose only difference is a number\'s type (`100.0` to `100`) is sent, the stored number keeps its type and each repeat from a freshly read version is sent again, in any second, since that save keeps the version\'s date and so changes nothing else in the row; a save that changes another value of the layout stores the numbers with the type given, and so does a save from code that writes `updated_at`, in a later second than the one stored.', $this->page('docs/reference/installation.md'));
        $this->assertStringContainsString('On MySQL\'s own JSON type the stored number keeps its old type when the set is given in the second of the row\'s last write (see [Requirements and install](../reference/installation.md#requirements-and-install)).', $this->page('docs/guides/evaluating.md'));
    }

    public function test_the_run_records_background_webhooks_and_node_types_pages_say_what_a_run_stores()
    {
        $this->assertSame(['input' => ['$'], 'output' => ['$', 'tool_calls.*.arguments']], Run::JSON_MAPS);
        $this->assertSame(['input' => ['$', 'arguments'], 'output' => ['$', 'tool_calls.*.arguments']], Step::JSON_MAPS);
        $this->assertSame(['tool_calls' => ['*.arguments']], Message::JSON_MAPS);
        $this->assertSame(['meta' => ['$']], Thread::JSON_MAPS);
        $this->assertSame(['data' => ['$']], ThreadEntry::JSON_MAPS);
        $this->assertSame(['$', 'tool_calls.*.arguments'], EvaluationResult::JSON_MAPS['output']);
        $this->assertFalse(defined(Skill::class.'::JSON_MAPS'));

        $records = $this->page('docs/reference/run-records.md');
        $this->assertStringContainsString('**What a run stores.** A run\'s `input` and `output`, a step\'s `input` and `output`, a message\'s `tool_calls`, a call\'s `arguments` in `plexus_tool_calls`, a thread\'s `meta` and an entry\'s `data` are stored as JSON that keeps what was given: an empty `input` of a run, an empty `output` of a run or of a step and an empty `meta` and an empty `data` that a host writes into an entry are stored `{}` (an entry written through `Plexus::entry()` with no data stores null), a step that was given nothing stores no input (null), a tool call\'s empty `arguments` and a tool step\'s empty `arguments` are stored `{}`, and a whole float (`1.0`) is stored with its fraction.', $records);
        $this->assertStringContainsString('A message\'s `tool_calls` is a list, and an empty one is stored `[]`. Nothing else is declared (only the column itself where it is one object, a tool call\'s `arguments` and the `arguments` of a step\'s input are objects), so an empty array nested in a run\'s input, in a model\'s structured answer, in a tool\'s arguments, in a `meta` or in a `data` is stored `[]`, and that is what a nested `{}` of a request\'s body is by then.', $records);
        $this->assertStringContainsString('PHP reads them as it did, save that a whole float is read back as a float (`$run->output[\'structured\'][\'score\']` is `1.0` where it was `1`); an integer stays an integer.', $records);
        $this->assertStringContainsString('A row stored before is not rewritten: the package writes each of these columns once, so a table holds both forms. The dashboard\'s JSON of a run prints the same bytes as before.', $records);

        $this->assertStringContainsString('an object in the input is taken as its JSON, a whole float\'s fraction kept, and is read as an array, so an empty object at a place nothing declares as an object is stored as `[]`, while a tool step\'s `arguments` are stored `{}` with the switch on as with it off;', $records);

        $condition = 'A queued run plays the input as it was stored, and that is now as it was given (a run queued before this release keeps what it was stored with): a body\'s `10.0` is a float there, as it always was in a direct run, so a condition\'s `equals: 10` and its `in` of whole numbers do not hold for it, where `matches` and `exists` do not look at the number\'s type. A sender whose numbers may be whole floats routes by `matches`, or sends integers.';
        $this->assertStringContainsString($condition, $this->page('docs/reference/node-types.md'));
        $this->assertStringContainsString('A queued run plays its input as it was stored, which is now as it was given (a run queued before this release keeps what it was stored with), so a whole float in it (`10.0`) is a float there, as in a direct run, and a condition\'s `equals` or `in` of whole numbers does not hold for it (see [Condition](../reference/node-types.md#condition)).', $this->page('docs/guides/background-runs.md'));
        $this->assertStringContainsString('A body\'s whole float (`10.0`) is a float in the run\'s input, so a condition\'s `equals` or `in` of whole numbers does not hold for it (see [Condition](../reference/node-types.md#condition)).', $this->page('docs/guides/webhooks.md'));
    }

    public function test_the_changelog_says_what_a_version_stores()
    {
        $this->assertStringContainsString('- A version stores a node\'s empty settings, an empty knowledge, an empty layout, an empty host (its components) and the empty `groups` of its mark\'s gate as `{}`; a position and the mark\'s copy of a gate keep `1.0`, while a number in a graph, in the knowledge or in a skill is stored as before, since a version\'s hash does not see a number\'s type. No stored version is rewritten, no hash moves and there is no migration, so a host that reads a version\'s raw columns may see `{}` where it saw `[]`, and `1.0` where it saw `1` in a `layout` or `evaluation` column written since.', $this->page('CHANGELOG.md'));
    }

    public function test_the_changelog_says_how_the_dashboard_overrules_since_the_last_release()
    {
        // Fails without: the changelog's line that tells of the overrule's form in the dashboard. Held on the whole
        // page, since a release moves the line from Unreleased under its own heading.
        $changelog = $this->page('CHANGELOG.md');

        $this->assertStringContainsString('"Overrule this play" checks once more what the overrule would change before it sends it.', $changelog);
        $this->assertStringContainsString('"This would now change something else. Nothing is recorded: read it above and press again."', $changelog);
        // The note is said to stay in the field only where there is a field: at the stop for a changed foresight.
        $this->assertStringContainsString('If that has changed, it sends nothing, keeps your note in the form and says', $changelog);
        $this->assertStringContainsString('It also sends nothing when the play may no longer be overruled, when the effect cannot be read, or when someone else has overruled the play meanwhile.', $changelog);
        $this->assertStringNotContainsString('meanwhile; the note stays in the field', $changelog);
        $this->assertStringContainsString('A refusal now appears under the button you pressed', $changelog);
        $this->assertStringContainsString('a refused withdrawal says "You may not withdraw an overrule."', $changelog);
    }

    public function test_the_changelog_says_what_the_dashboard_says_of_an_unread_import_and_of_an_evaluation_that_ended_was_abandoned_or_lacks_no_play()
    {
        // Fails without: the changelog's line of the four things the dashboard says since the last release. Held on the
        // whole page, since a release moves the line from Unreleased under its own heading; each sentence is held to
        // the source that says it, so the line cannot quote words the dashboard no longer says.
        $changelog = $this->page('CHANGELOG.md');
        $root = __DIR__.'/../../resources/dashboard/src/';
        $evaluation = file_get_contents($root.'evaluation.ts');

        $this->assertStringContainsString('"The answer could not be read: the flow may have been imported. Look at the flows before you import it again."', $changelog);
        $this->assertStringContainsString('The answer could not be read: the flow may have been imported. Look at the flows before you import it again.', file_get_contents($root.'flows/importFlow.ts'));

        $this->assertStringContainsString('An abandoned evaluation now says that it is abandoned ("Evaluation 12 is abandoned", "No result has been stored for some time.")', $changelog);
        $this->assertStringContainsString(' is abandoned`', $evaluation);
        $this->assertStringContainsString('No result has been stored for some time.', $evaluation);

        foreach ([' ended: it passed.', ' ended: it did not pass.', ' ended in an error.', ' is abandoned: no result has been stored for some time.'] as $end) {
            $this->assertStringContainsString('"Evaluation 13'.$end.'"', $changelog);
            $this->assertStringContainsString($end, $evaluation);
        }

        $this->assertStringContainsString('offers "Settle the evaluation" to anyone who may evaluate, and says "Every play is stored: nothing is played and nothing is spent."', $changelog);
        $this->assertStringContainsString('Every play is stored: nothing is played and nothing is spent.', $evaluation);
        $this->assertStringContainsString('Settle the evaluation', file_get_contents($root.'evaluations/evaluate.ts'));
        // The button the changelog quotes is the page's own.
        $this->assertStringContainsString('Previously the page offered nothing or "Replay what is missing"', $changelog);
        $this->assertStringContainsString('Replay what is missing', file_get_contents($root.'pages/Evaluation.vue'));
    }

    public function test_the_changelog_says_what_a_run_stores()
    {
        $this->assertStringContainsString('- A run\'s and a step\'s `input` and `output`, a message\'s `tool_calls`, a thread\'s `meta` and an entry\'s `data` keep a whole number written `1.0` and store an empty `input` of a run, an empty `output` of a run or of a step, an empty `meta`, an empty `data` that a host writes into an entry, a tool call\'s empty `arguments` and a tool step\'s empty `arguments` as `{}` (a step that was given nothing stores no input), and an evaluation result\'s copy of a run\'s output stores a tool call\'s empty `arguments` as `{}` as the run\'s own output does; a skill\'s `tools` stays a list. A row stored before is not rewritten by the package, and there is no migration, so a host that reads these raw columns may see `{}` where it saw `[]` and `1.0` where it saw `1` in rows written since, and a table holds both forms. A host\'s code that reads `$run->output`, `$run->input`, a step, `$message->tool_calls`, `$thread->meta` or `$entry->data` by type gets a float where a whole float was given and it read an integer back; an integer stays an integer. A queued run plays its input as it was stored, which is now as it was given (a run queued before this release keeps what it was stored with), so a whole float in it (`10.0`) no longer matches a condition\'s whole number (`equals: 10`, `in`), as a direct run never did. The dashboard\'s JSON of a run and the request the package\'s own history builds for the next turn do not change; a host\'s own history builder that reads a run\'s `input` and `output` reads them as every reader now does (a whole float as a float, everything else as before).', $this->page('CHANGELOG.md'));
    }

    public function test_the_fences_part_says_a_whole_float_for_an_integer_setting_is_refused_through_the_model_too()
    {
        $this->assertStringContainsString('A whole float (`30.0`) for a setting that must be an integer is refused by every way of writing, a save through the model included, with the check\'s own sentence, and nothing is stored.', $this->page('docs/guides/fences.md'));
        $this->assertStringContainsString('A whole float given through the model for a setting that must be an integer is refused as the console and an import refuse it, where it was stored as an integer; and reading a flow\'s settings gives a float where a float was given.', $this->page('CHANGELOG.md'));
        $this->assertStringContainsString('and no evaluation row is rewritten to keep a fraction, with no migration, so a host that reads the raw `cases`, `gate`, `compared`, `output`, `judge`, `value` or `prices` columns, or the `before` or `after` of a case change or of an option change, may see `1.0` and `{}` where it saw `1` and `[]`; the history of the cases\' changes shows a threshold of exactly 1 of a set saved now as `1.0`, and the array `Plexus::export()` returns holds a `stdClass` under `cases` where `judge.options` or an `earlier` entry is empty, as it does for settings, node configs and knowledge.', $this->page('CHANGELOG.md'));
        $this->assertStringContainsString('so a config value of `90.0` for `retention_days` now prunes at 90, where it was no setting', $this->page('CHANGELOG.md'));

        $flow = Flow::create(['slug' => 'news', 'name' => 'News', 'settings' => ['time_limit' => 30]]);
        try {
            $flow->update(['settings' => ['time_limit' => 30.0]]);
            $this->fail('A whole float for time_limit was stored.');
        } catch (InvalidSettings $refused) {
            $this->assertSame(['settings.time_limit must be an integer from 1 to 600'], $refused->problems());
        }
        $this->assertSame(['time_limit' => 30], $flow->fresh()->settings);
        $this->assertSame(1.0, Flow::create(['slug' => 'other', 'name' => 'Other', 'settings' => ['budget' => ['day' => 1.0, 'month' => 2, 'usd_rate' => 1, 'currency' => 'EUR']]])->fresh()->settings['budget']['day']);
    }

    public function test_the_schedules_and_dashboard_parts_say_what_a_save_of_the_times_and_of_the_fences_keeps()
    {
        $schedules = $this->page('docs/guides/schedules.md');
        $dashboard = $this->page('docs/guides/dashboard.md');

        $this->assertStringContainsString('`{}` is an input like another, and it is stored as `{}` and written back as `{}`; an empty object nested inside a filled input is stored as `[]` and comes out of an export and of `plexus:settings` as `[]`', $schedules);
        $this->assertStringContainsString('a time the dashboard did not change is stored as it was, a number written `1.0` in its input kept, and so is the input of a time it only switched off; a time edited in its form or switched on is stored as the browser sends it, `1.0` as `1`', $schedules);
        $this->assertStringNotContainsString('stores `1`.', $schedules);

        $this->assertStringContainsString('a whole number above 2^53, a number written `1.0`, an empty input\'s `{}` and the order of an input\'s keys are kept, though the browser reads them otherwise.', $dashboard);
        // Fails without: the input of a time that is only switched off, kept, told apart from one edited or switched on.
        $this->assertStringContainsString('A time that is only switched off keeps its input the same way.', $dashboard);
        $this->assertStringContainsString('A time edited in the form or switched on is stored as the browser sends it: a number written `1.0` in its input is stored `1`', $dashboard);
        $this->assertStringNotContainsString('comes back as `1` after any save from the dashboard', $dashboard);
        $this->assertStringContainsString('A part of a fence that the form sends back unchanged is stored as it was stored, a number written `1.0` included, and a part it changed is stored as the browser sends it: a field of an object is kept by its name at any depth, and an entry of a list (a limit) is kept whole, wherever it stands in the list, or stored whole as the browser sends it, a number written `1.0` in a field of it the form does not show included.', $dashboard);

        // The times: what the page did not change, or only switched off, keeps its 1.0 and its {}; what it edited or switched on is stored as sent.
        $times = '[{"name":"a","cron":"0 8 * * 1","timezone":"UTC","input":{"n":1.0},"on":true},{"name":"b","cron":"0 9 * * 1","timezone":"UTC","input":{},"on":true},{"name":"c","cron":"0 10 * * 1","timezone":"UTC","input":{"n":2.0},"on":true},{"name":"d","cron":"0 11 * * 1","timezone":"UTC","input":{},"on":true}]';
        $flow = $this->rawSettingsFlow('news', '{"schedules":'.$times.'}');
        $sent = json_decode(preg_replace('/\d\.0\b/', '1', $times), true);
        $sent[2]['input']['n'] = 3;
        $sent[3]['on'] = false;
        $writing = $this->app->make(ScheduleWriting::class);
        [$status] = $writing->save($flow, $sent, TriggerResource::stamp($flow));
        $this->assertSame(200, $status);
        $stored = $this->rawSettings($flow)->schedules;
        $this->assertSame(1.0, $stored[0]->input->n);
        $this->assertInstanceOf(\stdClass::class, $stored[1]->input);
        $this->assertSame(3, $stored[2]->input->n);
        $this->assertInstanceOf(\stdClass::class, $stored[3]->input);
        $this->assertFalse($stored[3]->on);
        $edited = Flow::bySlug('news');
        $sent[0]['on'] = false;
        $writing->save($edited, $sent, TriggerResource::stamp($edited));
        $this->assertFalse($this->rawSettings($flow)->schedules[0]->on);
        $this->assertSame(1.0, $this->rawSettings($flow)->schedules[0]->input->n);
        $edited = Flow::bySlug('news');
        $sent[0]['on'] = true;
        $writing->save($edited, $sent, TriggerResource::stamp($edited));
        $this->assertTrue($this->rawSettings($flow)->schedules[0]->on);
        $this->assertSame(1, $this->rawSettings($flow)->schedules[0]->input->n);

        // The fences: a part sent back unchanged keeps its 1.0 at any depth, a part changed is stored as sent.
        $fenced = $this->rawSettingsFlow('fenced', '{"budget":{"day":1.0,"month":2.0,"currency":"EUR","usd_rate":1.0},"refused":{}}');
        $fences = $this->app->make(FenceWriting::class);
        [$status] = $fences->save($fenced, ['budget' => ['day' => 1, 'month' => 3, 'currency' => 'EUR', 'usd_rate' => 1], 'refused' => []], FenceWriting::stamp($fenced));
        $this->assertSame(200, $status);
        $budget = $this->rawSettings($fenced)->budget;
        $this->assertSame([1.0, 3, 1.0], [$budget->day, $budget->month, $budget->usd_rate]);

        // A list's entries are kept whole wherever they stand, and an edited entry is stored whole as sent.
        $limits = $this->rawSettingsFlow('limited', '{"limits":[{"name":"a","max":5,"per_hours":1,"by":"caller","weight":1.0},{"name":"b","max":5,"per_hours":1,"by":"caller","weight":1.0}]}');
        $b = ['name' => 'b', 'max' => 5, 'per_hours' => 1, 'by' => 'caller', 'weight' => 1];
        [$status] = $fences->save($limits, ['limits' => [['name' => 'a', 'max' => 6] + $b, $b]], FenceWriting::stamp($limits));
        $this->assertSame(200, $status);
        $this->assertSame([1, 1.0], array_map(fn ($limit) => $limit->weight, $this->rawSettings($limits)->limits));
    }

    public function test_the_dashboard_part_says_what_the_check_does_with_a_float_stored_past_it_and_what_a_type_only_change_reads_as()
    {
        $dashboard = $this->page('docs/guides/dashboard.md');
        $this->assertStringContainsString('A whole float stored past the check where a field must be an integer (the breaker\'s `failures` as `3.0`), which only a write that skipped the check can make, is kept as it is when the form sends back `3`, so the check refuses each save of the fences that changes anything, with its own sentence, until `php artisan plexus:settings` mends it.', $dashboard);
        $this->assertStringContainsString('a change that is only a number\'s type (`10` and `10.0`) is a change, and its row reads the same before and after.', $dashboard);

        // The refusal: the row stays as it was, and the sentence is the check's own.
        $flow = $this->rawSettingsFlow('held', '{"breaker":{"failures":3.0,"window_minutes":5,"rest_minutes":10}}');
        $raw = DB::table('plexus_flows')->where('id', $flow->id)->value('settings');
        [$status, $answer] = $this->app->make(FenceWriting::class)->save($flow, ['breaker' => ['failures' => 3, 'window_minutes' => 5, 'rest_minutes' => 10], 'time_limit' => 60], FenceWriting::stamp($flow));
        $this->assertSame(422, $status);
        $this->assertSame(['settings.breaker.failures must be an integer of at least 1'], $answer['problems']['settings']);
        $this->assertSame($raw, DB::table('plexus_flows')->where('id', $flow->id)->value('settings'));

        // The row of a type-only change lists the key, with the same value before and after as JSON tells it.
        $typed = Flow::create(['slug' => 'typed', 'name' => 'Typed', 'settings' => ['budget' => ['day' => 10, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']]]);
        $typed->update(['settings' => ['budget' => ['day' => 10.0, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']]]);
        $change = $typed->settingsChanges()->latest('id')->first();
        $this->assertSame(json_encode($change->before), json_encode($change->after));
        $this->assertSame(['budget'], array_keys(array_filter(['budget' => $change->before['budget'] !== $change->after['budget']])));
    }

    public function test_the_flow_file_and_console_parts_say_how_an_export_and_plexus_settings_write_the_empty_maps_and_a_whole_float()
    {
        $file = $this->page('docs/reference/flow-file.md');
        $console = $this->page('docs/reference/console.md');

        $this->assertStringContainsString('It writes the empty maps of `flow.settings` (`budget`, `breaker`, `refused`, an entry of `limits` or of `schedules`, an entry\'s `input`) as `{}` too, and a number written `1.0` as `1`, so a flow made from the file stores `1`.', $file);
        $this->assertStringContainsString('It prints the empty maps of the settings (`budget`, `breaker`, `refused`, an entry of `limits` or of `schedules`, an entry\'s `input`) as `{}` and a number written `1.0` as `1`; a file that holds `1.0` stores `1.0`.', $console);

        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $decide = Flow::bySlug('decide');
        // A row as a write past the check leaves it holds the empty maps a sound save cannot make.
        DB::table('plexus_flows')->where('id', $decide->id)->update(['settings' => '{"budget":{"day":1.0,"month":2.0,"currency":"EUR","usd_rate":1.0},"breaker":{},"refused":{},"limits":[{}],"schedules":[{"name":"a","cron":"0 8 * * 1","timezone":"UTC","input":{},"on":true}]}']);
        $this->assertSame(1.0, $this->rawSettings($decide)->budget->day);

        Artisan::call('plexus:export', ['flow' => 'decide']);
        $exported = Artisan::output();
        Artisan::call('plexus:settings', ['flow' => 'decide']);
        $printed = Artisan::output();
        foreach ([$exported, $printed] as $text) {
            foreach (['breaker', 'refused', 'input'] as $key) {
                $this->assertMatchesRegularExpression('/"'.$key.'":\s*\{\}/', $text);
            }
            $this->assertMatchesRegularExpression('/"day":\s*1,/', $text);
            $this->assertStringNotContainsString('1.0', $text);
        }

        // An import of an exported file as a new flow stores the 1.
        DB::table('plexus_flows')->where('id', $decide->id)->update(['settings' => '{"budget":{"day":1.0,"month":2.0,"currency":"EUR","usd_rate":1.0},"refused":{},"schedules":[{"name":"a","cron":"0 8 * * 1","timezone":"UTC","input":{},"on":true}]}']);
        Artisan::call('plexus:export', ['flow' => 'decide']);
        $copy = json_decode(Artisan::output(), true);
        $copy['flow']['slug'] = 'copy';
        unset($copy['hash']);
        $this->app->make(Plexus::class)->import($copy);
        $this->assertSame(1, $this->rawSettings(Flow::bySlug('copy'))->budget->day);

        // A file given to plexus:settings with 1.0 stores 1.0.
        $path = tempnam(sys_get_temp_dir(), 'settings');
        file_put_contents($path, '{"budget":{"day":1.0,"month":2.0,"currency":"EUR","usd_rate":1.0}}');
        $this->assertSame(0, Artisan::call('plexus:settings', ['flow' => 'copy', 'file' => $path]));
        @unlink($path);
        $this->assertSame(1.0, $this->rawSettings(Flow::bySlug('copy'))->budget->day);

        // The cases are printed and exported the same way.
        $this->assertStringContainsString('It prints an empty `judge.options`, a turn that gives nothing and an empty output in an example\'s `earlier` list as `{}` and a number written `1.0` as `1`; a file that holds `1.0` stores `1.0`.', $console);
        $this->assertStringContainsString('It writes the empty `judge.options`, the turns that give nothing and the empty outputs of an example\'s `earlier` list of the cases as `{}` as well.', $file);
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $set['groups']['declining']['threshold'] = 1.0;
        $set['judge'] = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900, 'options' => []];
        $set['cases'][1]['good'][0]['earlier'] = [[]];
        $this->app->make(Plexus::class)->cases('decide', $set);
        $this->assertSame(1.0, json_decode((string) DB::table('plexus_flows')->where('slug', 'decide')->value('cases'), false)->groups->declining->threshold);
        Artisan::call('plexus:cases', ['flow' => 'decide']);
        $printedCases = Artisan::output();
        Artisan::call('plexus:export', ['flow' => 'decide']);
        $exportedCases = Artisan::output();
        foreach ([$printedCases, $exportedCases] as $text) {
            $this->assertMatchesRegularExpression('/"options":\s*\{\}/', $text);
            $this->assertMatchesRegularExpression('/"earlier":\s*\[\s*\{\}\s*\]/', $text);
            $this->assertMatchesRegularExpression('/"declining":\s*\{[^}]*"threshold":\s*1\s*[,}]/', $text);
            $this->assertStringNotContainsString('1.0', $text);
        }
    }

    public function test_the_installation_part_says_what_mysqls_json_does_with_a_number_that_only_changes_its_type()
    {
        $page = $this->page('docs/reference/installation.md');

        $this->assertStringContainsString('A save of a flow\'s settings whose only difference is a number\'s type (`10` to `10.0`) is not always stored on MySQL: its JSON compares the two as equal, and MySQL writes a row only when a value in it changes. The save is stored when it changes another value of the row too, as it does in a later second than the one the row\'s `updated_at` holds, since a save writes `updated_at`. In that same second the stored number keeps its type, and each save of the float from a freshly read flow is a change again (another settings change is recorded and the host\'s settings check is asked). MariaDB, SQLite and PostgreSQL store it at once.', $page);

        // Fails without: the pages saying that MySQL stores the type in a later second than the row's last write, and not only that it does not store it (docs/reference/installation.md and the pages that point at it)
        $this->assertStringContainsString('On MySQL\'s own JSON type that change is stored only in a later second than the row\'s last write (see [Requirements and install](../reference/installation.md#requirements-and-install)).', $this->page('docs/guides/fences.md'));
        $this->assertStringNotContainsString('rewrites the column', $page);

        // Measured and pinned by the settings test on MySQL, both seconds; on the other databases the type is stored.
        $this->assertStringContainsString('function test_on_real_mysql_the_flip_is_not_stored_in_the_second_of_the_rows_last_write_and_is_stored_in_a_later_one', file_get_contents(__DIR__.'/SettingsKeepJsonTest.php'));
        $connection = DB::connection();
        if (! ($connection instanceof MySqlConnection && ! $connection->isMaria())) {
            $flow = $this->rawSettingsFlow('typed', '{"budget":{"day":10,"month":20,"usd_rate":1,"currency":"EUR"}}');
            $flow->update(['settings' => ['budget' => ['day' => 10.0, 'month' => 20, 'usd_rate' => 1, 'currency' => 'EUR']]]);
            $this->assertSame(10.0, $this->rawSettings($flow)->budget->day);
        }
    }

    public function test_the_unable_to_evaluate_sample_refuses_while_its_reason_holds_and_only_then()
    {
        eval($this->sample('unable-to-evaluate'));
        $registry = $this->app->make(Registry::class);

        $this->assertNull($registry->whyUnableToEvaluate());
        Cache::put('deploying', true);
        $this->assertSame('A deploy is under way: evaluate once it is done.', $registry->whyUnableToEvaluate());
    }

    public function test_the_unable_to_queue_sample_refuses_while_its_reason_holds_and_only_then()
    {
        eval($this->sample('unable-to-queue'));
        $registry = $this->app->make(Registry::class);

        $this->assertNull($registry->whyUnableToQueue());
        Cache::put('queue-paused', true);
        $this->assertSame('The queue is paused for a deploy: run the flow once it is back.', $registry->whyUnableToQueue());
    }

    public function test_the_refuse_overruled_sample_refuses_a_version_that_passed_only_by_an_overrule()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        // One quality case played once, answered rightly: the judge's verdict alone decides the evaluation.
        $plexus->cases('decide', ['runs' => 1, 'judge' => ['provider' => 'anthropic', 'model' => 'm1', 'instructions' => 'Flag what the documents do not say.']] + ['cases' => [$set['cases'][2]]] + $set);
        $play = function (string $verdict) use ($version): Evaluation {
            $this->app->instance(Caller::class, new FakeCaller(
                $this->answer('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.']),
                $this->answer('', ['verdict' => $verdict, 'quote' => 'for Laravel', 'why' => 'The documents never say that.']),
            ));

            return $this->app->make(Evaluator::class)->play($version->fresh());
        };
        $refuses = function () use ($version): ?string {
            $version = $version->fresh();
            try {
                eval($this->sample('refuse-overruled'));
            } catch (\RuntimeException $refused) {
                return $refused->getMessage();
            }

            return null;
        };

        $this->assertNull($refuses(), 'A version not marked is not refused.');

        $flagged = $play('flagged');
        $this->assertSame('failed', $flagged->status);
        $this->artisan('plexus:overrule', ['evaluation' => $flagged->getKey(), 'case' => 'answering-1', 'run' => 1, '--by' => 'ada@example.com', '--note' => 'The documents do say it.'])->assertExitCode(0);
        $this->assertSame($flagged->getKey(), $version->fresh()->passedBy()?->getKey());
        $this->assertSame('Version 1 may not pass without its overrules.', $refuses());

        $this->travel(1)->minutes();
        $this->assertSame('passed', $play('clean')->status);
        $this->assertNull($refuses(), 'A version marked by a pass with no overrule is not refused.');
    }

    public function test_the_refuse_overruled_sample_refuses_a_pass_with_overrules_it_cannot_weigh_again()
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        // Three runs asked, two of them flagged: the evaluation passes at a third of the rate, whatever is overruled.
        $set = ['runs' => 3, 'judge' => ['provider' => 'anthropic', 'model' => 'm1', 'instructions' => 'Flag what the documents do not say.'], 'cases' => [$file['cases'][2]]] + $file;
        $set['groups']['answering']['threshold'] = 0.3;
        $plexus->cases('decide', $set);
        $answer = fn (string $verdict) => [
            $this->answer('', ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.']),
            $this->answer('', ['verdict' => $verdict, 'quote' => 'for Laravel', 'why' => 'The documents never say that.']),
        ];
        $this->app->instance(Caller::class, new FakeCaller(...$answer('flagged'), ...$answer('flagged'), ...$answer('clean')));
        $passed = $this->app->make(Evaluator::class)->play($version->fresh());
        $this->assertSame('passed', $passed->status);
        $this->artisan('plexus:overrule', ['evaluation' => $passed->getKey(), 'case' => 'answering-1', 'run' => 1, '--by' => 'ada@example.com', '--note' => 'Right.'])->assertExitCode(0);
        $refuses = function () use ($version): ?string {
            $version = $version->fresh();
            try {
                eval($this->sample('refuse-overruled'));
            } catch (\RuntimeException $refused) {
                return $refused->getMessage();
            }

            return null;
        };

        $this->assertNull($refuses(), 'A pass that holds without its overrules, weighed with the cases it played, is not refused.');

        // Replaced since: the thresholds now are not those it was played against, so it is not weighed with them.
        $plexus->cases('decide', ['runs' => 1] + $set);
        $this->assertSame('Version 1 may not pass without its overrules.', $refuses());

        // Gone: no set to weigh it with.
        Flow::where('slug', 'decide')->update(['cases' => null, 'cases_hash' => null]);
        $this->assertSame('Version 1 may not pass without its overrules.', $refuses());

        // The cases it played, stored again, that no longer read here: asked, they would throw.
        $plexus->cases('decide', $set);
        $this->assertNull($refuses());
        $this->app->make(Registry::class)->check('ends_at', fn () => 'never', ['node']);
        $this->assertSame('Version 1 may not pass without its overrules.', $refuses());
    }

    public function test_every_publish_tag_of_the_package_is_in_the_documentation()
    {
        $tags = array_filter(ServiceProvider::publishableGroups(), fn ($tag) => str_starts_with($tag, 'plexus-'));

        $this->assertNotEmpty($tags);
        foreach ($tags as $tag) {
            $this->assertStringContainsString("--tag={$tag}", $this->documentation(), "{$tag} is not in the documentation.");
        }
    }

    public function test_every_php_block_in_the_documentation_is_one_of_the_samples_above()
    {
        $count = 0;
        foreach ($this->documentationFiles() as $file) {
            $count += preg_match_all('/```php\n/', $this->page($file));
        }
        $named = array_filter($this->marked('sample'), fn ($block) => $block[0] === 'php');

        $this->assertSame(count($named), $count, 'A php block has no `<!-- sample: name -->` comment before it.');
        $this->assertNotEmpty($named);
    }

    public function test_the_documentation_counts_the_tables_and_names_every_migration_with_what_it_makes()
    {
        $tables = array_values(array_filter(array_column(Schema::getTables(), 'name'), fn (string $name) => str_starts_with($name, 'plexus_')));
        $words = [9 => 'nine', 10 => 'ten', 11 => 'eleven', 12 => 'twelve', 13 => 'thirteen', 14 => 'fourteen', 15 => 'fifteen', 16 => 'sixteen', 17 => 'seventeen', 18 => 'eighteen', 19 => 'nineteen', 20 => 'twenty', 21 => 'twenty-one', 22 => 'twenty-two', 23 => 'twenty-three', 24 => 'twenty-four', 25 => 'twenty-five', 26 => 'twenty-six', 27 => 'twenty-seven', 28 => 'twenty-eight', 29 => 'twenty-nine', 30 => 'thirty'];
        $count = [5 => 'five', 6 => 'six', 7 => 'seven', 8 => 'eight', 9 => 'nine', 10 => 'ten', 11 => 'eleven', 12 => 'twelve', 13 => 'thirteen', 14 => 'fourteen', 15 => 'fifteen', 16 => 'sixteen', 17 => 'seventeen', 18 => 'eighteen', 19 => 'nineteen', 20 => 'twenty', 21 => 'twenty-one', 22 => 'twenty-two', 23 => 'twenty-three', 24 => 'twenty-four', 25 => 'twenty-five'];
        $this->assertCount(30, $tables);
        $this->assertContains('plexus_hook_tokens', $tables);
        $this->assertContains('plexus_settings_changes', $tables);
        $this->assertContains('plexus_case_changes', $tables);
        $this->assertContains('plexus_thread_entries', $tables);
        $this->assertContains('plexus_knowledge_changes', $tables);
        $this->assertContains('plexus_options', $tables);
        $this->assertContains('plexus_catalog_models', $tables);
        $this->assertContains('plexus_option_changes', $tables);
        $this->assertContains('plexus_version_copies', $tables);
        $this->assertContains('plexus_waits', $tables);
        $this->assertContains('plexus_ticks', $tables);
        $this->assertContains('plexus_listeners', $tables);
        $this->assertContains('plexus_firings', $tables);
        $this->assertContains('plexus_halts', $tables);
        $this->assertContains('plexus_failure_mails', $tables);
        $this->assertContains('plexus_agent_tokens', $tables);
        $this->assertContains('plexus_agent_calls', $tables);
        $this->assertContains('plexus_tool_limits', $tables);
        $this->assertContains('plexus_tool_calls', $tables);

        $install = $this->page('docs/reference/installation.md');
        $this->assertStringContainsString("The migrations create {$words[count($tables)]} tables, all prefixed `plexus_`.", $install);
        $this->assertDoesNotMatchRegularExpression('/\b(nine|eleven) tables|tables are still nine/', $this->documentation());

        // Said as statements, not as the news of an update.
        foreach (['this update', 'the one before', 'The latest', 'is now refused'] as $news) {
            $this->assertStringNotContainsString($news, $install, "The install part speaks as an update note: {$news}.");
        }

        $migrations = glob(__DIR__.'/../../database/migrations/*.php');
        $this->assertCount(25, $migrations);
        $this->assertStringContainsString("They are {$count[count($migrations)]}, and `php artisan migrate`", $install);
        foreach ($migrations as $file) {
            $this->assertStringContainsString('`'.basename($file, '.php').'`', $install, basename($file).' is not named in the install part.');
        }
        foreach ($tables as $table) {
            $this->assertStringContainsString("`{$table}`", $install, "{$table} is not named in the install part.");
        }
        $this->assertStringContainsString('the table `plexus_hook_tokens`', $install);
        $this->assertStringContainsString('the table `plexus_settings_changes`', $install);
        $this->assertStringContainsString('the table `plexus_case_changes`', $install);
        $this->assertStringContainsString('the table `plexus_thread_entries`', $install);
        $this->assertStringContainsString('the table `plexus_knowledge_changes`', $install);
        $this->assertStringContainsString('the tables `plexus_options`, `plexus_catalog_models` and `plexus_option_changes`', $install);
        $this->assertStringContainsString('the table `plexus_version_copies`', $install);
        $this->assertStringContainsString('the table `plexus_waits`', $install);
        $this->assertStringContainsString('the table `plexus_ticks`', $install);
        $this->assertStringContainsString('the tables `plexus_listeners` and `plexus_firings`', $install);
        $this->assertStringContainsString('the table `plexus_halts`', $install);
        $this->assertStringContainsString('the table `plexus_failure_mails`', $install);
        $this->assertStringContainsString('the table `plexus_agent_tokens`', $install);
        $this->assertStringContainsString('the table `plexus_agent_calls`', $install);
        $this->assertStringContainsString('the table `plexus_tool_limits`', $install);
        $this->assertStringContainsString('the table `plexus_tool_calls`', $install);

        // The sentences the code answers with where a migration has not run, quoted as the code holds them.
        $this->assertStringContainsString('"'.Overruling::UNMIGRATED.'"', $install);
        $this->assertStringContainsString('"'.Version::SKILLS_UNMIGRATED.'"', $install);
    }

    public function test_inside_a_transaction_a_hand_over_that_fails_at_the_commit_closes_the_run()
    {
        $background = $this->between('## Running a flow in the background', "\n### A queue worker for Plexus", 'docs/guides/background-runs.md');
        $start = strpos($background, '**Inside a transaction.**');
        $this->assertNotFalse($start);
        $paragraph = substr($background, $start, strpos($background, "\n\n", $start) - $start);

        $this->assertStringContainsString('closed at once', $paragraph);
        $this->assertStringContainsString('sees it turn `failed`', $paragraph);
        $this->assertStringContainsString('a failure at the commit leaves the run to expire', $paragraph);
        $this->assertStringNotContainsString('not in `queue()`, and the run is left to expire', $paragraph);
    }

    public function test_the_documentation_names_the_three_tables_whose_first_timestamp_a_mariadb_before_10_10_gives_a_clause_nobody_asked_for()
    {
        // The first timestamp column of a table that is not null is the one such a server gives ON UPDATE CURRENT_TIMESTAMP.
        $first = [];
        foreach (array_column(Schema::getTables(), 'name') as $table) {
            if (! str_starts_with($table, 'plexus_')) {
                continue;
            }
            foreach (Schema::getColumns($table) as $column) {
                if (in_array($column['type_name'], ['timestamp', 'datetime'], true) && ! $column['nullable']) {
                    $first[$table] = $column['name'];
                    break;
                }
            }
        }
        // plexus_ticks.ran_at is a DATETIME, which no server gives that clause; SQLite reports both types alike.
        unset($first['plexus_ticks']);
        ksort($first);
        $this->assertSame(['plexus_evaluations' => 'started_at', 'plexus_runs' => 'started_at', 'plexus_steps' => 'started_at'], $first);

        $install = $this->page('docs/reference/installation.md');
        $this->assertStringContainsString('`SELECT @@explicit_defaults_for_timestamp`', $install);
        $this->assertStringContainsString('`SET SESSION explicit_defaults_for_timestamp = ON;`', $install);
        foreach (array_keys($first) as $table) {
            $this->assertStringContainsString("`ALTER TABLE {$table} MODIFY started_at TIMESTAMP NOT NULL;`", $install);
        }
    }

    public function test_the_node_part_says_what_calls_the_webhook_trigger()
    {
        $nodes = $this->between('## Node types', '### `agent`', 'docs/reference/node-types.md');

        $this->assertStringNotContainsString('Nothing calls it yet', $nodes);
        $this->assertStringNotContainsString('nothing calls it yet', $nodes);
        $this->assertStringNotContainsString('no address answers', $nodes);
        $this->assertStringContainsString('(see [Webhooks](../guides/webhooks.md))', $this->between('### `trigger.webhook`', '### `agent`', 'docs/reference/node-types.md'));
        $this->assertStringContainsString('`webhook` when a hook asked for it', $this->between('### `trigger.chat`', '### `trigger.schedule`', 'docs/reference/node-types.md'));
    }

    public function test_the_runs_filter_names_every_value_of_triggered_by_the_dashboard_takes()
    {
        $this->assertStringContainsString('who triggered them (`manual`, `draft`, `chat`, `evaluation`, `schedule`, `webhook`, `record`, `event`, `flow`, `subflow`, `mail`, `mcp` or `unattended`)', $this->between('## The dashboard', '### Who may open it', 'docs/guides/dashboard.md'));
        $this->assertStringContainsString('offers `manual`, `draft`, `chat`, `evaluation`, `schedule`, `webhook`, `record`, `event`, `flow`, `subflow`, `mail`, `mcp` and `unattended`', $this->between('## Running a flow in the background', "\n### A queue worker for Plexus", 'docs/guides/background-runs.md'));
    }

    /**
     * The dashboard page's paragraphs of how a flow is started, of the words of a time, of the statuses and of a
     * version's hash.
     */
    private function started(): string
    {
        return $this->between('**How a flow is started.**', '**Making a flow.**', 'docs/guides/dashboard.md');
    }

    // Fails without: the dashboard page saying the first minute's reading as the code holds it.
    public function test_the_dashboard_part_says_the_first_minutes_reading(): void
    {
        $runs = file_get_contents(__DIR__.'/../../resources/dashboard/src/runs.ts');
        $part = $this->started();

        $this->assertStringContainsString('export const FAST_POLL_MS = 1_000', $runs);
        $this->assertStringContainsString('export const FAST_FOR_MS = 60_000', $runs);
        $this->assertStringContainsString('every second for a minute', $part);
        $this->assertStringContainsString('`This page reads itself again every second while it runs.`', $part);
        $this->assertStringContainsString('`This page reads itself again every second.`', $part);
    }

    /** The line of the editor's head while edits are not saved, for one who may press all three of its buttons. */
    private function editsReason(): string
    {
        $evaluate = file_get_contents(__DIR__.'/../../resources/dashboard/src/evaluations/evaluate.ts');
        $this->assertStringContainsString("(['run', 'evaluate', 'activate'] as const)", $evaluate);
        $this->assertSame(1, preg_match('/`(Save or discard your edits to )\$\{.+ or \$\{last\}`\}\.`/', $evaluate, $said));

        return "{$said[1]}run, evaluate or activate.";
    }

    // Fails without: the dashboard page saying who runs a version from the editor, in what words, and what a draft's run is
    public function test_the_dashboard_page_says_how_a_version_is_run_from_the_editor(): void
    {
        $button = $this->between('**Running a version from the editor.**', "**A draft's run.**", 'docs/guides/dashboard.md');
        $actions = file_get_contents(__DIR__.'/../../resources/dashboard/src/components/VersionActions.vue');
        $this->assertStringContainsString('Run version {{ version?.number }}', $actions);
        foreach (['`runPlexus`', '"Run version 7"', $this->editsReason(), '`'.RunNow::UNREADABLE.'`'] as $said) {
            $this->assertStringContainsString($said, $button);
        }

        $window = file_get_contents(__DIR__.'/../../resources/dashboard/src/runNow.ts');
        foreach (['a draft, is run once on the queue. It has passed no evaluation.', 'which is not the active one, is run once on the queue.'] as $said) {
            $this->assertStringContainsString("Version \${read.version}, {$said}", $window);
            $this->assertStringContainsString("`Version 7, {$said}`", $button);
        }

        $draft = $this->between("**A draft's run.**", "**The run on the editor's drawing.**", 'docs/guides/dashboard.md');
        $mail = file_get_contents(__DIR__.'/../../src/Mail/FailedRun.php');
        $this->assertStringContainsString("'A draft run from the editor'", $mail);
        foreach (['`'.StartedBy::DRAFT.'`', '`'.RunNow::caller('ada@example.com', true).'`', '`RunEnded`', 'A draft run from the editor'] as $said) {
            $this->assertStringContainsString($said, $draft);
        }

        $activating = $this->between('**Activating a version.**', "\n", 'docs/guides/dashboard.md');
        $this->assertStringContainsString($this->editsReason(), $activating);
        $gates = $this->between('### Who may open it', '### Where it lives', 'docs/guides/dashboard.md');
        $this->assertStringContainsString('a draft that has passed no evaluation and a retired version among them', $gates);
    }

    // Fails without: the evaluating page naming the editor's three buttons, and the reason they share
    public function test_the_evaluating_page_says_where_evaluate_stands_in_the_editor(): void
    {
        $page = $this->page('docs/guides/evaluating.md');

        $this->assertStringContainsString('before "Activate" and after "Run version N"', $page);
        $this->assertStringContainsString($this->editsReason(), $page);
    }

    // Fails without: the background page saying that a draft's run raises no RunEnded, and when and how it is mailed
    public function test_the_background_page_says_who_hears_of_a_drafts_run(): void
    {
        $event = $this->between("**A draft's run raises none.**", "\n", 'docs/guides/background-runs.md');
        foreach (['`'.StartedBy::DRAFT.'`', '`RunEnded`', 'neither does a run it called'] as $said) {
            $this->assertStringContainsString($said, $event);
        }

        $mail = $this->between('### A mail when a run fails', "\n### ", 'docs/guides/background-runs.md');
        $this->assertStringContainsString('"A draft run from the editor, by Ada"', $mail);
        $this->assertStringContainsString("a draft's run from the editor and a run of `Plexus::run()` are not mailed when they fail without having waited", $mail);
    }

    // Fails without: the fences page saying which fences hold a draft's run, and that the breaker counts none
    public function test_the_fences_page_says_what_counts_a_drafts_run(): void
    {
        $part = $this->between("### A draft's run", "\n### ", 'docs/guides/fences.md');
        foreach (["Its cost counts in the day's and the month's spend", 'The breaker does not count it'] as $said) {
            $this->assertStringContainsString($said, $part);
        }

        $limits = $this->between('### Rate limits', "\n### ", 'docs/guides/fences.md');
        foreach ([false, true] as $draft) {
            $this->assertStringContainsString('`'.RunNow::caller('<name>', $draft).'`', $limits);
        }

        $breaker = $this->between('### Breaker', "\n### ", 'docs/guides/fences.md');
        $this->assertStringContainsString("neither is an evaluation's, a draft's from the editor", $breaker);
    }

    // Fails without: the caller of a draft's run beside its kind, where a run's row is described
    public function test_the_run_records_page_names_the_kind_and_the_caller_of_a_drafts_run(): void
    {
        $kinds = $this->between('## What a run records', "\n## ", 'docs/reference/run-records.md');

        $this->assertStringContainsString('`'.StartedBy::DRAFT.'` is a run of a version that is not the active one', $kinds);
        $this->assertStringContainsString('`'.RunNow::caller('<name>', true).'`', $kinds);
    }

    public function test_the_dashboard_part_quotes_the_sentences_of_how_a_flow_is_started_as_the_code_writes_them()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $part = $this->started();
        $resource = file_get_contents(__DIR__.'/../../src/Dashboard/Resources/TriggerResource.php');

        // A flow whose active version starts at a chat, holding a time and a token: what sleeps.
        $this->scheduled([$this->entry()], [], 'trigger.chat');
        $this->app->make(Tokens::class)->make($this->flow, 'github', 'tests');
        $answer = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger');
        $this->assertSame([
            'Version 1 of this flow does not start at a schedule trigger, so this time starts nothing.',
            'This flow holds 1 token, and its address answers nobody: its active version, 1, is started by a chat, not by a webhook.',
        ], $answer['asleep']);
        foreach ($answer['asleep'] as $sentence) {
            $this->assertStringContainsString('`'.$sentence.'`', $part);
        }
        $this->flow->update(['active_version_id' => null]);
        $none = $this->getJson('/plexus/api/flows/decide')->json('trigger.asleep.0');
        $this->assertSame('This flow has no active version, so this time starts nothing.', $none);
        $this->assertStringContainsString('`'.$none.'`', $part);
        $this->assertStringContainsString('these {$times} times start nothing.', $resource);
        $this->assertStringContainsString('`so these 2 times start nothing.`', $part);
        $this->assertStringContainsString('`it has no active version.`', $part);
        $this->assertStringContainsString('does not start at a webhook trigger.', $resource);
        $this->assertStringContainsString('`its active version, 1, does not start at a webhook trigger.`', $part);

        // The queue that would play a run in the scheduler or in the request.
        $this->scheduled([$this->entry()], [], 'trigger.schedule');
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertSame('The times cannot run on this host: its queue would play a run inside the scheduler.', $this->getJson('/plexus/api/flows/decide')->json('trigger.queue'));
        $this->scheduled([$this->entry()], [], 'trigger.webhook');
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $this->assertSame('The address cannot start a run on this host: its queue would play the run inside the request.', $this->getJson('/plexus/api/flows/decide')->json('trigger.queue'));
        $this->assertStringContainsString('`The times cannot run on this host: its queue would play a run inside the scheduler.`', $part);
        $this->assertStringContainsString('`The address cannot start a run on this host: its queue would play the run inside the request.`', $part);

        // A hook that no address answers: hooks are off in this test.
        $off = $this->getJson('/plexus/api/flows/decide')->json('trigger.hooks.off');
        $this->assertSame('No address answers on this host: its configuration names no path for hooks.', $off);
        $this->assertStringContainsString('`'.$off.'`', $part);
        $address = file_get_contents(__DIR__.'/../../src/Support/PublicAddress.php');
        $this->assertStringContainsString("'its cached routes hold none; cache them again.'", $address);
        $this->assertStringContainsString('`No address answers on this host: its cached routes hold none; cache them again.`', $part);

        // A time whose timezone, and one whose expression, this host cannot read; each quoted, or nothing of it.
        $this->scheduled([], [], 'trigger.schedule');
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => json_encode(['schedules' => [
            $this->entry(timezone: 'Mars/Olympus'), $this->entry(cron: '61 * * * *'), $this->entry(timezone: ''), $this->entry(cron: ''),
        ]])]);
        $faults = array_column($this->getJson('/plexus/api/flows/decide')->json('trigger.schedules'), 'fault');
        $this->assertSame([
            'This time cannot be read on this host, so it starts nothing: its timezone, Mars/Olympus, is not one PHP lists here. Edit it or switch it off.',
            'This time cannot be read on this host, so it starts nothing: its cron expression, 61 * * * *, cannot be read here. Edit it or switch it off.',
            'This time cannot be read on this host, so it starts nothing: it holds no timezone that can be read here. Edit it or switch it off.',
            'This time cannot be read on this host, so it starts nothing: it holds no cron expression that can be read here. Edit it or switch it off.',
        ], $faults);
        $this->assertStringContainsString('`'.$faults[0].'`', $part);
        $this->assertStringContainsString('`'.$faults[1].'`', $part);
        // Fails without: the other ending, of a time that is off or asleep.
        $this->assertStringContainsString('For a time that is off, or of a flow that is asleep, the sentence ends `Edit it or delete it.`', $part);
        $this->assertStringContainsString('`it holds no timezone that can be read here.`', $part);
        $this->assertStringContainsString('`it holds no cron expression that can be read here.`', $part);
    }

    public function test_the_dashboard_part_quotes_the_words_of_the_dashboard_that_say_how_a_flow_is_started()
    {
        $part = $this->started();
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/trigger.ts');

        foreach ([
            'No time is set, so nothing starts this flow by itself.',
            'No token is made yet.',
            'This time never comes, so it never runs.',
            'While it is off it has no next time.',
            'Asleep: the flow has no active version.',
            'Asleep: its active version cannot be read here.',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $source, "The dashboard no longer says: {$sentence}");
            $this->assertStringContainsString($sentence, $part, "The documentation does not quote: {$sentence}");
        }

        foreach (['Asleep.', 'No address.', 'Not run here.'] as $word) {
            $this->assertStringContainsString("'{$word}'", $source);
            $this->assertStringContainsString("`{$word}`", $part);
        }
        $this->assertStringContainsString('SEE = "See the flow\'s page"', file_get_contents(__DIR__.'/../../resources/dashboard/src/components/StartedLine.vue'));
        $this->assertStringContainsString("`See the flow's page`", $part);
        $this->assertStringContainsString('export const POLL_MS = 10_000', file_get_contents(__DIR__.'/../../resources/dashboard/src/runs.ts'));
        $this->assertStringContainsString('export const RUNNING_POLL_MS = 2_000', file_get_contents(__DIR__.'/../../resources/dashboard/src/runs.ts'));
        // Fails without: the pace of a run that waits at a node said as a visible tab's alone.
        $this->assertStringContainsString('every 10 seconds while the run is queued, every 10 seconds in a visible tab while it waits at a node and every 2 seconds while it is played, until the run ends', $part);
        $this->assertStringContainsString('A hidden tab asks nothing of a run that waits at a node, and reads it at once when it is shown again.', $part);
        $this->assertStringContainsString('`This page reads itself again every 2 seconds while it runs.`', $part);

        // The sentences of a run's page, as the dashboard's own words give them.
        $runs = file_get_contents(__DIR__.'/../../resources/dashboard/src/runs.ts');
        foreach ([
            'If no worker takes it by',
            'This page reads itself again every',
            'No worker took it in time, so no model was called.',
            'No model was called and nothing was paid.',
            "by the application's code or the console",
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $runs);
            $this->assertStringContainsString($sentence, $part);
        }
    }

    public function test_the_run_and_evaluation_pages_quote_what_they_say_when_reading_again_fails()
    {
        // Fails without: the sentence of resources/dashboard/src/format.ts and its example, "10:42", in docs/guides/dashboard.md and docs/guides/evaluating.md, and the limit of resources/dashboard/src/resource.ts, 10 seconds, said in both.
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/format.ts');
        $this->assertStringContainsString('`What this page shows was read at ${clock(at)}. Reading it again failed, so it may be out of date.`', $source);

        foreach (['docs/guides/dashboard.md', 'docs/guides/evaluating.md'] as $guide) {
            $this->assertStringContainsString('`What this page shows was read at 10:42. Reading it again failed, so it may be out of date.`', $this->page($guide), "{$guide} does not quote the sentence of a failed reading.");
        }

        $this->assertStringContainsString('export const QUIET_READ_LIMIT_MS = 10_000', file_get_contents(__DIR__.'/../../resources/dashboard/src/resource.ts'));

        foreach (['docs/guides/dashboard.md', 'docs/guides/evaluating.md'] as $guide) {
            $this->assertStringContainsString('or gets no answer within 10 seconds, the page keeps what it showed and says', $this->page($guide), "{$guide} does not say the limit of a reading.");
        }

        $this->assertStringContainsString('the count of the step\'s time stops, and the page goes on reading until a reading gets an answer, which takes the sentence away', $this->page('docs/guides/dashboard.md'));
        $this->assertStringContainsString('goes on reading until a reading gets an answer, which takes the sentence away', $this->page('docs/guides/evaluating.md'));
    }

    public function test_the_dashboard_guide_quotes_what_activate_and_run_now_say_when_the_page_could_not_be_read_again()
    {
        // Fails without: the two sentences of resources/dashboard/src/versions/activate.ts and src/runNow.ts, quoted in docs/guides/dashboard.md.
        $activate = file_get_contents(__DIR__.'/../../resources/dashboard/src/versions/activate.ts');
        $run = file_get_contents(__DIR__.'/../../resources/dashboard/src/runNow.ts');
        $versions = 'The versions could not be read again: try once more, or reload the page.';
        $flow = 'The flow could not be read again: try once more, or reload the page.';
        $this->assertStringContainsString("VERSIONS_UNREAD = '{$versions}'", $activate);
        $this->assertStringContainsString("FLOW_UNREAD = '{$flow}'", $run);

        $page = $this->page('docs/guides/dashboard.md');
        $this->assertStringContainsString("When the list cannot be read again, nothing opens either: the card says `{$versions}`, the button stays with its focus", $page);
        $this->assertStringContainsString("When that read fails, nothing opens and the box says `{$flow}` in its alert", $page);
    }

    public function test_the_dashboard_guide_says_what_the_canvas_bar_says_when_the_version_or_the_list_could_not_be_read_again()
    {
        // Fails without: the canvas's sentence in "Activating a version" of docs/guides/dashboard.md, and VERSIONS_UNREAD reaching the canvas's bar: set in useActivate() of versions/activate.ts, which components/VersionActions.vue calls and pages/Canvas.vue draws.
        $versions = 'The versions could not be read again: try once more, or reload the page.';
        $src = __DIR__.'/../../resources/dashboard/src/';
        $this->assertStringContainsString('activated.value = VERSIONS_UNREAD', file_get_contents($src.'versions/activate.ts'));
        $this->assertStringContainsString('useActivate(', file_get_contents($src.'components/VersionActions.vue'));
        $this->assertStringContainsString('<VersionActions', file_get_contents($src.'pages/Canvas.vue'));

        $this->assertStringContainsString("On the canvas, when the version or the list cannot be read again, the bar says `{$versions}` in the line where it says a version was activated, nothing opens, and Activate keeps its focus.", $this->page('docs/guides/dashboard.md'));
    }

    public function test_the_dashboard_part_quotes_what_the_box_says_of_asleep_times_a_missed_time_and_a_failed_read()
    {
        $part = $this->started();
        $src = __DIR__.'/../../resources/dashboard/src/';
        $source = file_get_contents($src.'trigger.ts');

        // The asleep lists: their headings and the sentence under the times, for one who may set and one who may not.
        foreach (['Times, asleep', 'Tokens, asleep'] as $heading) {
            $this->assertStringContainsString("'{$heading}'", $source, "The dashboard no longer says: {$heading}");
            $this->assertStringContainsString('"'.$heading.'"', $part);
        }
        foreach ([
            'A time is changed here at once, with no new version. It runs once a version that starts at a schedule trigger is active.',
            'A time is changed at once, with no new version, by php artisan plexus:settings. It runs once a version that starts at a schedule trigger is active.',
        ] as $sentence) {
            $this->assertStringContainsString("'{$sentence}'", $source, "The dashboard no longer says: {$sentence}");
            $this->assertStringContainsString('`'.$sentence.'`', $part);
        }

        // A time that came and started no run, and the two minutes it is given.
        $this->assertStringContainsString("`Its time of \${at} came and started no run: the host's scheduler may not be running php artisan plexus:schedule.`", $source);
        $this->assertStringContainsString("`Its time of 7 Dec 2026, 07:00 came and started no run: the host's scheduler may not be running php artisan plexus:schedule.`", $part);
        $this->assertStringContainsString('now()->getTimestamp() - 120', file_get_contents(__DIR__.'/../../src/Dashboard/Resources/TriggerResource.php'));
        $this->assertStringContainsString('whose time came more than two minutes ago', $part);
        $this->assertStringContainsString('`fault`, `input` (', $part);
        $this->assertStringContainsString('and, last, `missed`: null, or the time', $part);

        // The keys an entry is answered with, in the order the page names them.
        Gate::define('viewPlexus', fn ($user = null) => true);
        $this->scheduled([$this->entry()], [], 'trigger.schedule');
        $entry = $this->getJson('/plexus/api/flows/decide')->assertOk()->json('trigger.schedules.0');
        $this->assertSame(['name', 'cron', 'words', 'timezone', 'on', 'last', 'next', 'fault', 'input', 'misfit', 'missed'], array_keys($entry));

        // The box reads itself again, and says a read that failed.
        $this->assertStringContainsString('const GRACE_MS = 90_000', $source);
        $this->assertStringContainsString('const LEAST_DELAY_MS = 60_000', $source);
        $this->assertStringContainsString('export const REREAD_AFTER_MS = 5 * 60_000', file_get_contents($src.'versions/refresh.ts'));
        $this->assertStringContainsString('const LONGEST_DELAY_MS = 2 ** 31 - 1', $source);
        $this->assertStringContainsString('90 seconds after the earliest next time of a time that runs (never sooner than a minute from now, and never later than the longest wait a timer takes, 2^31 - 1 milliseconds, about 24.8 days: for a next time further away the box reads when that wait is over, and sets the timer again only if the earliest next time has changed), and when the tab is seen again after more than five minutes', $part);
        $this->assertStringContainsString('A tab that is hidden and seen again then reads only if the last answer is older than five minutes (a failed read is no answer) or a read came due meanwhile; otherwise the box waits for the reader to act.', $part);
        $this->assertStringContainsString('`What this box says was read at ${clock(at)}. Reading it again failed, so it may be out of date.`', $source);
        $this->assertStringContainsString('`What this box says was read at 10:42. Reading it again failed, so it may be out of date.`', $part);

        // A save's refusal of a time stored as something other than an object.
        $this->assertStringContainsString('`'.ScheduleWriting::NO_OBJECT.'`', $part);
    }

    // Fails without: the words of listener.ts in the part: what starts a run, the modes, the buttons, the question and the rows
    public function test_the_dashboard_part_quotes_the_words_of_a_trigger_at_a_record_an_event_or_a_flows_end_as_the_dashboard_writes_them()
    {
        $part = $this->started();
        $src = __DIR__.'/../../resources/dashboard/src/';
        $source = file_get_contents($src.'listener.ts');

        foreach (["by a record's event", 'by an event', "by the end of a flow's run"] as $heading) {
            $this->assertStringContainsString($heading, file_get_contents($src.'trigger.ts'));
            $this->assertStringContainsString('"'.$heading.'"', $part);
        }

        // What the code writes, and the page's quotation of it.
        foreach ([
            'A run starts when a record of ' => "`A run starts when a record of orders is created or updated, once the change is committed. Each run is queued and meets this flow's fences.`",
            'A run starts when the application raises ' => "`A run starts when the application raises order-paid, once an open transaction is committed. Each run is queued and meets this flow's fences.`",
            'A run starts when a run of ' => "`A run starts when a run of Order follow-up ends done or failed, however that run was started. Each run is queued and meets this flow's fences.`",
            "label: 'When its run ends'" => '"When its run ends"',
            ' ended ${ending}`' => '`Run 3 ended done`',
            '` of ${of}`' => '`Run 3 of order-follow-up ended done`',
            "what the application's code answers for this event" => "`what the application's code answers for this event`",
            "label: 'Fields that may go'" => '"Fields that may go"',
            "label: 'The trigger'" => '"The trigger"',
            'It records what it would have started: ' => '`It starts nothing. It records what it would have started: 4,012 runs since 9 Dec 2026, 14:20 UTC.`',
            'Nothing has happened yet that it would have started' => '`It starts nothing. Nothing has happened yet that it would have started, since 13 Dec 2026, 09:00 UTC.`',
            'It starts a run for each event it listens to. Its runs are in the list of runs.' => '`It starts a run for each event it listens to. Its runs are in the list of runs.`',
            'Events start nothing and are not recorded.' => '`Events start nothing and are not recorded.`',
            "It is turned \${to} by someone who may set this flow's times, or with " => "`It is turned on by someone who may set this flow's times, or with php artisan plexus:settings follow-up --trigger=on.`",
            'Turn the trigger on?' => '`Turn the trigger on?`',
            'From now on each event of ' => '`From now on each event of orders that is created or updated starts a run of this flow, and a run may spend.`',
            'From now on each time the application raises ' => '`From now on each time the application raises order-paid, a run of this flow starts, and a run may spend.`',
            'From now on each run of ' => '`From now on each run of Order follow-up that ends done or failed starts a run of this flow, and a run may spend.`',
            'While it watched, it would have started ' => '`While it watched, it would have started 4,012 runs in 4 days.`',
            "'less than a day'" => '`in less than a day`',
            'While it watched, nothing happened that it would have started.' => '`While it watched, nothing happened that it would have started.`',
            "button: 'Turn on', keep: 'Cancel'" => '"Turn on" and "Cancel", with the focus on "Cancel"',
            "recorded: 'What it would have started, newest first'" => '"What it would have started, newest first"',
            "more: 'Show 20 more'" => '"Show 20 more"',
            "reading: 'Reading…'" => '(the button says `Reading…` meanwhile)',
            'The ${shown} newest of ${listener.kept} kept.' => '`The 5 newest of '.Firing::KEPT.' kept.`',
            'changed: ${' => '`changed: total`',
            'The earlier ones could not be read.' => '`The earlier ones could not be read.`',
            'The trigger is on.' => '`The trigger is on.`',
            'The trigger is off.' => '`The trigger is off.`',
            'The trigger watches only.' => '`The trigger watches only.`',
        ] as $written => $quoted) {
            $this->assertStringContainsString($written, $source, "The dashboard no longer says: {$written}");
            $this->assertStringContainsString($quoted, $part);
        }

        // Said in the place of the question where the flow cannot be read again before it.
        $unread = 'The flow could not be read again: try once more, or reload the page.';
        $this->assertStringContainsString("'{$unread}'", file_get_contents($src.'runNow.ts'));
        $this->assertStringContainsString("The flow is read again before the question, so that its count is up to date: when that read fails the box says `{$unread}`", $part);

        // The words of the modes, and of the buttons to one who sees them and to one who hears them.
        $this->assertSame(3, preg_match_all("/word: '([^']+)'/", $source, $pills));
        $this->assertStringContainsString(vsprintf('gives the mode, "%s", "%s" or "%s"', $pills[1]), $part);
        [$word, $heard] = array_map(function (string $map) use ($source) {
            $this->assertSame(1, preg_match("/{$map}: .* = \{ on: '(?<on>[^']+)', off: '(?<off>[^']+)', trial: '(?<trial>[^']+)' \}/", $source, $words));

            return $words;
        }, ['WORDS', 'LABELS']);
        $this->assertStringContainsString("To assistive technology they are \"{$heard['on']}\", \"{$heard['off']}\" and \"{$heard['trial']}\".", $part);

        // The buttons that buttons() gives each mode, and the one left while the application's code differs.
        $this->assertSame(1, preg_match("/listener\.fixed \? \[listener\.mode === 'trial' \? '(\w+)' : '(\w+)'\] : listener\.mode === 'trial' \? \['(\w+)', '(\w+)'\] : listener\.mode === 'on' \? \['(\w+)', '(\w+)'\] : \['(\w+)', '(\w+)'\]/", $source, $modes));
        [$watches, $isOff, $first, $second, $onFirst, $onSecond, $offFirst, $offSecond] = array_map(fn (string $mode) => $word[$mode], array_slice($modes, 1));
        $this->assertStringContainsString("One that watches has \"{$first}\", a filled button, and \"{$second}\"; one that is on has \"{$onFirst}\" and \"{$onSecond}\"; and one that is off has \"{$offFirst}\" and \"{$offSecond}\".", $part);
        $this->assertStringContainsString("There is no \"Turn on\" then, and one button is left: \"{$watches}\" on a trigger that watches, \"{$isOff}\" on one that is off.", $part);
    }

    // Fails without: the two facts, the sentences of a trigger that gathers or has conditions, of a scheduler that does not run, and "at most", as listener.ts and values/conditions.ts write them
    public function test_the_dashboard_part_quotes_the_words_of_a_triggers_conditions_and_window_as_the_dashboard_writes_them()
    {
        $part = $this->started();
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/listener.ts').file_get_contents(__DIR__.'/../../resources/dashboard/src/values/conditions.ts');

        foreach ([
            "label: 'Only when'" => ['"Only when"'],
            "label: 'One run for'" => ['"One run for"'],
            "changed: 'changed', equals: 'is', not_equals: 'is not', in: 'is one of'" => ['`status changed`', '`status is "paid"`', '`status is not "void"`', '`status is one of "paid", "sent"`'],
            ' and meets the conditions' => ['`A run starts when a record of orders is created or updated and meets the conditions, once the change is committed.', '`From now on each event of orders that is created or updated and meets the conditions starts a run of this flow, and a run may spend.`'],
            ' and it meets the conditions' => ['`A run starts when the application raises order-paid and it meets the conditions, once an open transaction is committed.', '`From now on each time the application raises order-paid and it meets the conditions, a run of this flow starts, and a run may spend.`'],
            'the events of ${window.one}${met} ${window.within}' => ['`the events of one record within 30 seconds`', '`the events of one subject within 30 seconds`', '`the events of one record that meet its conditions within 30 seconds`'],
            ' no subject to gather by.' => ['`Each event makes a run: the application gives order-paid no subject to gather by.`'],
            'It starts a run for each event that meets its conditions. Its runs are in the list of runs.' => ['`It starts a run for each event that meets its conditions. Its runs are in the list of runs.`'],
            'It starts one run for ${window}, within a minute after them. Its runs are in the list of runs.' => ['`It starts one run for the events of one record within 30 seconds, within a minute after them. Its runs are in the list of runs.`'],
            "'run waits for its', 'runs wait for their')} time." => ['`1 run waits for its time.`', '`2 runs wait for their time.`'],
            ' Events of ${window.one} ${window.within} make one run.' => ['`Events of one record within 30 seconds make one run.`'],
            'Nothing asks for these runs: php artisan plexus:schedule has not run on this host yet.' => ['`Nothing asks for these runs: php artisan plexus:schedule has not run on this host yet.`'],
            'Nothing asks for these runs now: php artisan plexus:schedule last ran on ${date(scheduler.ran_at)}.' => ['`Nothing asks for these runs now: php artisan plexus:schedule last ran on 13 Dec 2026, 07:48 UTC.`'],
            "'at most '" => ['It records what it would have started: at most 12 runs since 9 Dec 2026, 14:20 UTC.`', '`While it watched, it would have started at most 12 runs in 3 days.`'],
        ] as $written => $quotations) {
            $this->assertStringContainsString($written, $source, "The dashboard no longer says: {$written}");
            foreach ($quotations as $quoted) {
                $this->assertStringContainsString($quoted, $part);
            }
        }

        // The bound past which the scheduler is late, as both pages keep it.
        $this->assertStringContainsString('LATE_MS = 180_000', file_get_contents(__DIR__.'/../../resources/dashboard/src/schedules/page.ts'));
        $this->assertStringContainsString('last ran more than three minutes ago', $part);
    }

    // Fails without: the notes, the queue's sentence and the keys of `listener` in the part, as the flow's answer gives them
    public function test_the_dashboard_part_quotes_what_the_server_says_of_a_trigger_at_a_record_or_an_event()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $part = $this->started();
        $plexus = $this->app->make(Plexus::class);
        $trigger = fn (string $slug) => $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('trigger');
        $flow = $this->listening(mode: 'on');
        $this->listeningToEvent(version: '1');

        $answer = $trigger('follow-up');
        $this->assertSame('listener', array_key_last($answer));
        $keys = $this->between('Last in `trigger` is `listener`', 'The box is read again by itself', 'docs/guides/dashboard.md');
        foreach (array_keys($answer['listener']) as $key) {
            $this->assertStringContainsString("`{$key}`", $keys);
        }

        // An event is compared by its version alone: another class and another closure under it are not seen.
        $plexus->event('order-paid', Order::class, fn () => ['another' => 1], '1');
        $this->assertFalse($trigger('paid')['listener']['fixed']);
        $this->assertStringContainsString("Plexus cannot see that you changed an event's class or closure, or a record's accessor or cast, while the `version` you give stays the same.", $part);

        $note = fn (string $slug) => $trigger($slug)['listener']['note']['words'];
        // Other fields, another version of an event, and the ending of that note for a trigger that is off.
        $plexus->record('orders', Order::class, ['id', 'note', 'status', 'total']);
        $said = [$note('follow-up')];
        $plexus->event('order-paid', OrderPaid::class, fn () => [], '2');
        $said[] = $note('paid');
        $this->giveMode($this->version, 'off');
        $said[] = substr($note('paid'), strpos($note('paid'), '. ') + 2);

        // New versions whose trigger is another one: an event more, the events in another order, then how the note begins for
        // an event less, and for one added and one taken away.
        $plexus->record('orders', Order::class, ['id', 'status', 'total']);
        $graph = $flow->activeVersion->graph;
        $start = array_search('start', array_column($graph['nodes'], 'id'), true);
        $notes = [];
        foreach ([['created', 'updated', 'deleted'], ['updated', 'created'], ['created'], ['created', 'deleted']] as $on) {
            $graph['nodes'][$start]['config']['on'] = $on;
            Version::draft($flow, Graph::fromArray($graph, $this->app->make(Registry::class)))->activate();
            $notes[] = $note('follow-up');
        }
        array_push($said, $notes[0], $notes[1], ...array_map(fn (string $words) => preg_replace('/^Version \d+ (.+?):.*$/', '$1', $words), array_slice($notes, 2)));

        // What this read, the longest, sends once the active version is there.
        $flow = $flow->fresh()->load('activeVersion');
        DB::enableQueryLog();
        $this->app->make(ListenerResource::class)->of($flow);
        $this->assertCount(4, DB::getQueryLog());
        $this->assertStringContainsString('Where the trigger has a window, one statement more reads when the scheduler last ran.', $keys);
        foreach (['- `kept`, how many of the events recorded since `watched_since` are kept;', '- `more`, whether older ones of them are kept'] as $line) {
            $this->assertStringContainsString($line, $keys);
        }
        $this->assertStringContainsString('`listener` is read with at most four statements', $keys);
        $this->assertStringContainsString("whether the triggers' migration has run, which the default cache store remembers once it has", $keys);

        // The end of the note that names no change, where the earlier trigger was not on: the events in another order again.
        $this->giveMode($flow->activeVersion, 'off');
        $graph['nodes'][$start]['config']['on'] = ['deleted', 'created'];
        Version::draft($flow, Graph::fromArray($graph, $this->app->make(Registry::class)))->activate();
        $said[] = preg_replace("/^Version \\d+'s trigger (.+?\\.) .*$/", '$1', $note('follow-up'));

        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $said[] = $trigger('follow-up')['queue'];

        // Settings saved whole without the mode leave the trigger watching with nothing said of why.
        $flow->update(['settings' => ['time_limit' => 30]]);
        $listener = $trigger('follow-up')['listener'];
        $this->assertSame(['trial', null], [$listener['mode'], $listener['note']]);
        $this->assertStringContainsString("The box gives no reason after a save of the flow's whole settings that left `trigger` out", $part);

        $this->app->forgetInstance(Registry::class);
        $said[] = $note('follow-up');

        $this->assertCount(10, array_unique($said));
        foreach ($said as $sentence) {
            $this->assertStringContainsString("`{$sentence}`", $part);
        }
    }

    // Fails without: what the server says of a trigger whose flow is gone, and the queue's sentence of a flow's end, in the part
    public function test_the_dashboard_part_quotes_what_the_server_says_of_a_trigger_at_a_flows_end()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $part = $this->started();
        $this->listeningToFlow('orders', mode: null);
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);

        $trigger = $this->getJson('/plexus/api/flows/after')->assertOk()->json('trigger');

        foreach ([$trigger['listener']['note']['words'], $trigger['queue'], Mode::GONE] as $sentence) {
            $this->assertStringContainsString("`{$sentence}`", $part);
        }
    }

    // Fails without: the clauses of other conditions and of another window in the part, and how the sentence that holds them begins
    public function test_the_dashboard_part_quotes_what_the_box_says_of_other_conditions_and_another_window()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $part = $this->between('When the active version\'s trigger differs from the one a mode was given to', "\n", 'docs/guides/dashboard.md');
        // The note of the flow's second version, whose trigger is the first one's with these settings in the place of its own.
        $note = function (Flow $flow, array $config, string $type = 'trigger.record'): string {
            $graph = $flow->activeVersion->graph;
            $start = array_search('start', array_column($graph['nodes'], 'id'), true);
            $graph['nodes'][$start] = ['id' => 'start', 'type' => $type, 'config' => $config];
            Version::draft($flow, Graph::fromArray($graph, $this->app->make(Registry::class)))->activate();

            return $this->getJson("/plexus/api/flows/{$flow->slug}")->assertOk()->json('trigger.listener.note.words');
        };
        $orders = ['record' => 'orders', 'on' => ['created', 'updated']];
        $paid = ['when' => [['field' => 'status', 'equals' => 'paid']]];
        $alone = [
            $note($this->listening(slug: 'conditions'), $orders + $paid),
            $note($this->listening(slug: 'added'), $orders + ['coalesce_seconds' => 30]),
            $note($this->listening(slug: 'shorter', coalesce: 60), $orders + ['coalesce_seconds' => 30]),
            $note($this->listening(slug: 'taken', coalesce: 30), $orders),
            $note($this->listeningToEvent(), ['event' => 'order-paid', 'coalesce_seconds' => 30], 'trigger.event'),
        ];
        $beside = $note($this->listening(slug: 'beside'), ['record' => 'orders', 'on' => ['created', 'updated', 'deleted']] + $paid);

        $this->app->make(Plexus::class)->event('orders', OrderPaid::class, fn () => []);
        $kind = $note($this->listening(slug: 'kind'), ['event' => 'orders'], 'trigger.event');

        $clauses = array_map(function (string $words): string {
            $this->assertSame(1, preg_match('/^Version 2 does not listen as version 1 did: (.+)\. The trigger watches again until you turn it on\.$/', $words, $said), $words);

            return $said[1];
        }, $alone);
        $this->assertCount(5, array_unique($clauses));
        foreach ([...$clauses, $beside] as $quoted) {
            $this->assertStringContainsString("`{$quoted}`", $part);
        }
        $this->assertStringContainsString('Other conditions or another window always make it `does not listen as version 1 did`, whatever else changed', $part);
        $this->assertSame("Version 2's trigger is not the one that was turned on. The trigger watches again until you turn it on.", $kind);
        $this->assertStringContainsString('such as when, with the same conditions and the same window, the events stand in another order or a record became an event of the same name, it says', $part);
    }

    // Fails without: when the box leaves the fact of the window out, and how old the number of waiting runs is, in the guide
    public function test_the_dashboard_part_says_when_the_window_is_left_out_and_how_old_the_number_of_waiting_runs_is()
    {
        $part = $this->between('- *Conditions and a window.*', "\n", 'docs/guides/dashboard.md');
        $this->assertStringContainsString('no subject to gather by.`, a fact it leaves out while your code differs from what the version was made with or no longer gives the event.', $part);
        $this->assertStringContainsString("The number is as old as the page's last read of the flow", $part);
    }

    // Fails without: the keys of a condition and of the window in the part, each operator, and what `subject` says
    public function test_the_dashboard_part_names_the_keys_of_a_triggers_conditions_and_of_its_window()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $keys = $this->between('Last in `trigger` is `listener`', 'The box is read again by itself', 'docs/guides/dashboard.md');
        $this->listening(mode: null, when: array_map(fn (string $operator) => ['field' => 'status', $operator => match ($operator) {
            'changed' => true, 'in' => ['paid'], default => 'paid',
        }], Conditions::OPERATORS), coalesce: 30);

        $listener = $this->getJson('/plexus/api/flows/follow-up')->assertOk()->json('trigger.listener');

        $this->assertStringContainsString('each as `{'.implode(', ', array_keys($listener['when'][0])).'}`', $keys);
        $this->assertStringContainsString('or `{'.implode(', ', array_keys($listener['coalesce'])).'}`', $keys);
        [$changed, $equals, $notEquals, $in, $contains, $notContains] = array_column($listener['when'], 'is');
        $this->assertStringContainsString("`is` is `{$changed}`, `{$equals}`, `{$notEquals}`, `{$in}`, `{$contains}` or `{$notContains}`, and `value` is null for `{$changed}`", $keys);
        $this->assertNull($listener['when'][0]['value']);
        $this->assertStringContainsString('`subject` is true for a record, and for a Laravel event it says whether your code gives one now', $keys);
    }

    // Fails without: how many recorded events are shown, how many a press adds, and that a trigger that is on or off shows none
    public function test_the_dashboard_part_says_how_many_recorded_events_are_shown()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $part = $this->started();
        $flow = $this->listening(mode: null);
        Firing::query()->insert(array_fill(0, 30, [
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'kind' => 'record', 'source' => 'orders', 'event' => 'created',
            'subject' => '1', 'input' => '{}', 'state' => Firing::TRIAL, 'created_at' => now(),
        ]));
        $listener = fn () => $this->getJson('/plexus/api/flows/follow-up')->assertOk()->json('trigger.listener');

        $shown = $listener()['firings'];
        $added = $this->getJson('/plexus/api/flows/follow-up/firings?before='.end($shown)['id'])->assertOk()->json('firings');
        $this->assertSame([5, 20], [count($shown), count($added)]);
        // Set to watch again it goes on from 0: what was kept is stored, and not shown.
        $this->travel(1)->minutes();
        foreach (Mode::ALL as $mode) {
            $this->giveMode($this->version, $mode);
            $this->assertSame([], $listener()['firings'], $mode);
        }
        $this->assertSame(30, Firing::query()->count());

        $this->assertStringContainsString('the five newest events', $part);
        $this->assertStringContainsString('each press of "Show 20 more" adds twenty', $part);
        $this->assertStringContainsString('A flow keeps its newest '.Firing::KEPT, $part);
        $this->assertStringContainsString('A trigger that is on or off shows none of them', $part);
        $this->assertStringContainsString('"Watch only" starts the count again from 0 and empties the list', $part);
        $this->assertStringContainsString('Events that wait for a window to end are settled at that press: "Turn off" drops them, and "Watch only" records them', $part);
    }

    // Fails without: the sentence that "Run now" asks for a run by hand whatever the trigger's mode
    public function test_the_dashboard_part_says_run_now_does_not_ask_the_triggers_mode()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        Gate::define('runPlexus', fn ($user = null) => true);
        Queue::fake();
        $this->listening(mode: null);

        foreach (Mode::ALL as $mode) {
            $this->giveMode($this->version, $mode);
            $run = $this->postJson('/plexus/api/flows/follow-up/runs', ['input' => ['record' => 'orders']])->assertStatus(202)->json('run');
            $this->assertSame('manual', Run::find($run)->triggered_by);
        }

        $this->assertStringContainsString('"Run now" does not ask the mode: it asks for a run by hand while the trigger is on, off or watching.', $this->started());
    }

    // Fails without: the three types' line in "The canvas's line", its words, the panel's sentences and when a mode comes back
    public function test_the_dashboard_part_says_what_the_canvas_says_beside_a_trigger_that_listens()
    {
        $page = $this->page('docs/guides/dashboard.md');
        $line = $this->between('Beside `trigger.record`, `trigger.event` and `trigger.flow`', "\n", 'docs/guides/dashboard.md');
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/trigger.ts');

        foreach (['Watching only.', 'Watches first.', 'On at once.'] as $word) {
            $this->assertStringContainsString("'{$word}'", $source);
            $this->assertStringContainsString("`{$word}`", $line);
        }
        $this->assertStringContainsString('every version but the active one says `Watches first.`', $line);
        $this->assertStringContainsString('`order-follow-up: done, failed, on`', $line);
        foreach (['dashboard.md', 'building-a-flow.md'] as $guide) {
            $this->assertStringContainsString('Beside a trigger at a schedule, a webhook, a record, an event, the end of a flow\'s run or a mail the canvas', $this->page("docs/guides/{$guide}"));
        }
        $this->assertStringContainsString('the same events in another order, other conditions or another window', $line);
        $this->assertStringContainsString('The line does not see that an older version was made with other fields.', $line);
        $this->assertStringContainsString('`Not run here.` when the trigger is on or off', $line);
        foreach ([
            'Watching only: it starts nothing until it is turned on.',
            'Not what the flow listens to now: once a version with this trigger is active, it watches until it is turned on, unless it was turned on before.',
        ] as $sentence) {
            $this->assertStringContainsString("'{$sentence}'", $source);
            $this->assertStringContainsString("`{$sentence}`", $line);
        }
        $this->assertSame(1, preg_match("/STARTED_AT.*'trigger\.record': \"(.+?)\", 'trigger\.event': '(.+?)', 'trigger\.flow': \"(.+?)\", 'trigger\.mail': '(.+?)'/", $source, $at));
        $this->assertStringContainsString("(`Asleep: the active version does not start at {$at[1]}.`, `at {$at[2]}.`, `at {$at[3]}.` or `at {$at[4]}.`)", $line);

        // Back to the version whose trigger was turned on, over one that listens to other events and was given no mode.
        $flow = $this->listening(mode: 'on');
        $graph = $this->version->graph;
        $graph['nodes'][array_search('start', array_column($graph['nodes'], 'id'), true)]['config']['on'] = ['deleted'];
        $next = Version::draft($flow, Graph::fromArray($graph, $this->app->make(Registry::class)));
        $active = function (Version $version) use ($flow): string {
            $version->activate();

            return Mode::of($flow->fresh(), Trigger::of($version), $this->app->make(Registry::class));
        };
        $this->assertSame([Mode::TRIAL, Mode::ON], [$active($next), $active($this->version)]);
        // It watches first where the other one was turned off before.
        $active($next);
        $this->giveMode($next, Mode::OFF);
        $this->assertSame(Mode::TRIAL, $active($this->version));
        $this->assertStringContainsString("If version 1 is to watch first, turn version 2's trigger off before you go back.", $page);
        $this->assertStringContainsString("**A version takes its mode back as soon as it is active where the flow's mode was last given to its own trigger.** A trigger that was on then starts runs at once", $page);
        $this->assertStringContainsString("`This version's trigger was turned on before: it starts runs as soon as the version is active.`", $line);
        $this->assertStringContainsString('the dialog adds a paragraph of its own under the question, in the warning ink: "This version\'s trigger was turned on before: it starts runs as soon as the version is active."', $page);
        $this->assertStringContainsString("This version's trigger was turned on before: it starts runs as soon as the version is active.", file_get_contents(__DIR__.'/../../resources/dashboard/src/versions/activate.ts'));
    }

    // Fails without: `Off at once.` with its note, and what a trigger that comes on says where the queue starts no run, in the canvas's part and in the dialog's
    public function test_the_dashboard_page_says_what_a_trigger_given_a_mode_before_does_at_an_activation()
    {
        $line = $this->between('Beside `trigger.record`, `trigger.event` and `trigger.flow`', "\n", 'docs/guides/dashboard.md');
        $dialog = $this->between('**Activating a version.**', "\n", 'docs/guides/dashboard.md');
        $words = file_get_contents(__DIR__.'/../../resources/dashboard/src/versions/activate.ts');

        $this->assertStringContainsString("'Off at once.'", file_get_contents(__DIR__.'/../../resources/dashboard/src/trigger.ts'));
        $this->assertStringContainsString('the second line begins with `Off at once.`', $line);
        $this->assertStringContainsString('every version but the active one says `Watches first.`, `Off at once.` or `On at once.`', $line);
        $off = "This version's trigger was turned off before: it is off as soon as the version is active, and records nothing until it is turned on.";
        $this->assertStringContainsString($off, $words);
        $this->assertStringContainsString("`{$off}`", $line);

        $on = "This version's trigger was turned on before. ";
        $this->assertStringContainsString("`{$on}\${queue}`", $words);
        $this->assertStringContainsString("`{$on}".Mode::NO_RUNS.'`', $line);
        $this->assertStringContainsString("\"{$on}".Mode::NO_RUNS.'"', $dialog);
        $this->assertStringContainsString('The trigger is on all the same', $dialog);
    }

    // Fails without: the two ways left where the version you leave has no trigger to turn off, in the guide and in the changelog
    public function test_the_dashboard_page_and_the_changelog_say_how_a_trigger_watches_first_over_a_version_that_starts_elsewhere()
    {
        $flow = $this->listening(mode: 'on');
        $graph = $this->version->graph;
        $graph['nodes'][array_search('start', array_column($graph['nodes'], 'id'), true)] = ['id' => 'start', 'type' => 'trigger.schedule', 'config' => []];
        Version::draft($flow, Graph::fromArray($graph, $this->app->make(Registry::class)))->activate();
        $mode = fn () => Mode::of($flow->fresh(), Trigger::of($this->version), $this->app->make(Registry::class));

        // The trigger of the version left cannot be turned off, for it has none of this kind.
        $this->artisan('plexus:settings', ['flow' => 'follow-up', '--trigger' => 'off'])->assertFailed();
        $this->assertSame(Mode::ON, $mode());
        $file = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($file, json_encode((object) array_diff_key($flow->fresh()->settings, ['trigger' => null])));
        $this->artisan('plexus:settings', ['flow' => 'follow-up', 'file' => $file])->assertSuccessful();
        unlink($file);
        $this->version->activate();
        $this->assertSame(Mode::TRIAL, $mode());

        $this->assertStringContainsString("save the flow's settings from a file that leaves out `trigger` (`php artisan plexus:settings <flow> <file>`), which sets it to watching, or turn version 1's trigger off right after you activate it", $this->page('docs/guides/dashboard.md'));
        $this->assertStringContainsString("save the flow's settings from a file that leaves out `trigger`, which sets the trigger to watching, or turn it off right after you activate", $this->between('## [0.5.0]', "\n## [0.4.3]", 'CHANGELOG.md'));
    }

    // Fails without: `trigger_on` of a version and the registry's `records` and `events` where the guide and the changelog tell of those answers
    public function test_the_dashboard_page_and_the_changelog_name_what_the_answers_say_of_the_triggers()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $this->listening();
        $version = $this->version->getKey();
        $listed = $this->getJson('/plexus/api/flows/follow-up/versions')->assertOk()->json('versions.0');
        $read = $this->getJson("/plexus/api/versions/{$version}")->assertOk()->json('version');
        foreach (['trigger_on' => '**Activating a version.**', 'trigger_queue' => '**Activating a version.**', 'trigger_off' => 'Beside `trigger.record`, `trigger.event` and `trigger.flow`'] as $key => $part) {
            $this->assertArrayHasKey($key, $listed);
            $this->assertArrayHasKey($key, $read);
            $this->assertStringContainsString("`{$key}`", $this->between($part, "\n", 'docs/guides/dashboard.md'));
        }
        $registry = $this->getJson('/plexus/api/registry')->assertOk();
        $any = fn (string $name) => ['name' => $name, 'type' => 'any', 'list' => false];
        $this->assertSame([['name' => 'orders', 'fields' => ['id', 'status', 'total'], 'typed' => [$any('id'), $any('status'), $any('total')]]], $registry->json('records'));
        $this->assertSame([], $registry->json('events'));
        $this->assertSame([], $registry->json('event_details'));

        $said = $this->between("**A version's skills.**", "\n", 'docs/guides/dashboard.md');
        $this->assertStringContainsString('`records`, each record your code has named as `{name, fields, typed}`, and `events`', $said);
        $this->assertStringContainsString('`event_details` gives each of those events as `{name, holds}`. `typed` and `holds` give each field as `{name, type, list}`', $said);
        $changelog = $this->partOfV050("\n### Added\n");
        foreach (['`trigger_on`', '`records`', '`events`'] as $key) {
            $this->assertStringContainsString($key, $changelog);
        }
    }

    // Fails without: the two other gates by which a trigger comes on, in "Who may open it" and in the changelog
    public function test_the_gates_part_and_the_changelog_say_which_other_gates_have_a_trigger_come_on()
    {
        foreach (['viewPlexus' => true, 'triggerPlexus' => false, 'activatePlexus' => true, 'editPlexus' => true] as $gate => $allowed) {
            Gate::define($gate, fn ($user = null) => $allowed);
        }
        $flow = $this->listening(mode: 'on');
        $file = json_decode(json_encode($this->app->make(Plexus::class)->export($this->version)), true);
        $graph = $this->version->graph;
        $graph['nodes'][array_search('start', array_column($graph['nodes'], 'id'), true)]['config']['on'] = ['deleted'];
        Version::draft($flow, Graph::fromArray($graph, $this->app->make(Registry::class)))->activate();
        $mode = fn (string $slug) => $this->getJson("/plexus/api/flows/{$slug}")->assertOk()->json('trigger.listener.mode');

        // Going back, by `activatePlexus` alone.
        $this->assertSame(Mode::TRIAL, $mode('follow-up'));
        $this->postJson("/plexus/api/versions/{$this->version->getKey()}/activate")->assertOk();
        $this->assertSame(Mode::ON, $mode('follow-up'));
        // A new flow from a file that says `on`: it has no active version until someone activates it.
        $file['flow']['slug'] = 'imported';
        $made = $this->postJson('/plexus/api/flows/import', $file)->assertCreated()->json('version.id');
        $this->assertNull($mode('imported'));
        Version::findOrFail($made)->activate();
        $this->assertSame(Mode::ON, $mode('imported'));

        foreach ([$this->between('### Who may open it', '### Where it lives', 'docs/guides/dashboard.md'), $this->partOfV050("\n### Changed\n")] as $text) {
            $this->assertStringContainsString('going back to a version whose trigger was turned on before', $text);
            $this->assertStringContainsString('a new flow whose file says `on`, which starts runs once its version is activated', $text);
        }
    }

    // Fails without: the part of flow-file.md on settings.chain_budget, with the sentence Settings writes
    public function test_the_flow_file_page_names_the_chain_budget_and_quotes_its_problem()
    {
        $part = $this->between('**The chain budget.**', "\n\n", 'docs/reference/flow-file.md');

        $this->assertStringContainsString('`settings.chain_budget`', $part);
        $this->assertStringContainsString('`'.Flow::settingsProblems(['chain_budget' => 0])[0].'`', $part);
    }

    // Fails without: the part "A chain's budget" of fences.md
    public function test_the_fences_page_says_what_a_chains_budget_is()
    {
        $part = $this->between("### A chain's budget", "\n### ", 'docs/guides/fences.md');

        foreach (['`chain_budget`', '`plexus.chain.budget`', 'US dollars', 'the first run included', 'says "at least" before the sum'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    // Fails without: the part on going back to 0.5.4, which calls a stored chain budget a key it does not know.
    public function test_the_installation_page_says_what_to_take_away_before_going_back(): void
    {
        $unknown = str_replace('other', 'chain_budget', Flow::settingsProblems(['other' => 1])[0]);
        $part = $this->between('## Going back to 0.5.4', "\n## ", 'docs/reference/installation.md');

        $this->assertStringContainsString("`{$unknown}`", $part);
    }

    // Fails without: the two askings, the run that is not cut and the refusal's two sentences in "A chain's budget" of fences.md
    public function test_the_fences_page_says_when_a_chains_budget_is_asked_and_what_it_answers(): void
    {
        $flow = $this->scheduled([], ['chain_budget' => 0.5], 'trigger.manual');
        $first = Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'manual',
            'status' => 'done', 'input' => [], 'cost_usd' => 0.51, 'started_at' => now(), 'finished_at' => now(),
        ]);
        $own = str_replace("flow {$flow->slug}.", 'flow {slug}.', Chain::refusal(Origin::of($first))->text);
        $flow->update(['settings' => ['schedules' => []]]);
        config(['plexus.chain.budget' => 0.5]);
        $default = strstr(Chain::refusal(Origin::of($first))->text, 'The bound is');

        $part = $this->between("### A chain's budget", "\n### ", 'docs/guides/fences.md');

        foreach (['"'.$own.'"', '"'.$default.'"', 'when a run is asked for', 'when a worker takes a queued run', 'A run that is being played is not cut', 'takes no words for'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    // Fails without: the mode among what the dashboard changes, what triggerPlexus allows and what a change of the settings names
    public function test_the_dashboard_page_names_a_triggers_mode_among_what_is_written_allowed_and_kept()
    {
        $page = $this->page('docs/guides/dashboard.md');

        $this->assertStringContainsString("the mode of a trigger at a record, an event, the end of a flow's run or a mail", $this->between('and for twenty-three things more', 'The dashboard has these pages:', 'docs/guides/dashboard.md'));
        $this->assertStringContainsString("the mode of a flow's trigger at a record, an event, the end of a flow's run or a mail", $this->between('The dashboard stores twenty-three things', "\n", 'docs/guides/dashboard.md'));
        $this->assertStringContainsString("and setting the mode of its trigger at a record, an event, the end of a flow's run or a mail", $this->between('`triggerPlexus` allows setting how a flow is started', '`fencePlexus` allows', 'docs/guides/dashboard.md'));

        $keys = (new \ReflectionClassConstant(FenceResource::class, 'KEYS'))->getValue();
        $last = array_pop($keys);
        $this->assertStringContainsString('for each of `'.implode('`, `', $keys)."` and `{$last}` whose value differs", $page);
        $words = file_get_contents(__DIR__.'/../../resources/dashboard/src/fences/words.ts');
        foreach ([
            "setting: 'Trigger'" => 'The first mode set in a flow is the row Trigger, none, on', "done: 'turned on'" => '"the trigger, turned on."', "done: 'turned off'" => '"turned off"',
            "state: 'watching only', done: 'set to watch only'" => '"set to watch only" for watching, where the row says watching only, or none when the settings were saved without a mode',
            ', for another trigger' => 'The earlier mode is followed by ", for another trigger"',
        ] as $written => $quoted) {
            $this->assertStringContainsString($written, $words);
            $this->assertStringContainsString($quoted, $this->between("The changes of a flow's settings are read at", "\n", 'docs/guides/dashboard.md'));
        }

        // What the page says once more of the gate and of the console, below the writes.
        $console = $this->between("Carrying a file's evaluation is not done from the browser", "\n", 'docs/guides/dashboard.md');
        foreach (["`triggerPlexus` guards saving a flow's times, checking a time as it is typed, setting the mode of its trigger,", "with `--trigger=<mode>` the mode of a flow's trigger"] as $said) {
            $this->assertStringContainsString($said, $console);
        }

        $statuses = $this->between('**Statuses of runs.**', "\n\n", 'docs/guides/dashboard.md');
        $this->assertStringContainsString('takes `unattended` for the runs a schedule, a webhook, a record, an event, a flow\'s end, a call from a flow, a mail or an outside agent asked for', $statuses);
        $runs = file_get_contents(__DIR__.'/../../resources/dashboard/src/runs.ts');
        foreach (['by an event of the record ${name}' => '"by an event of the record orders"', 'by the event ${name}' => '"by the event order-paid"', 'by the end of a run of the flow ${name}' => '"by the end of a run of the flow order-follow-up"', 'by a call from the flow ${name}' => '"by a call from the flow order-checker"'] as $written => $quoted) {
            $this->assertStringContainsString($written, $runs);
            $this->assertStringContainsString($quoted, $statuses);
        }
    }

    // Fails without: the two routes of a trigger's mode with each answer, as the code says them, and what the page says of one
    public function test_the_dashboard_part_names_the_routes_of_a_triggers_mode_and_the_sentences_of_their_answers_as_the_code_says_them()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        Gate::define('triggerPlexus', fn ($user = null) => true);
        $part = $this->between("**The routes of a trigger's mode**", "**A flow's fences.**", 'docs/guides/dashboard.md');
        $this->listening(mode: null);

        foreach ([
            '`PUT api/flows/{slug}/trigger` with `{mode, stamp}`', '`GET api/flows/{slug}/firings`', '`?before=<id>`',
            '- 409 `'.TriggerModeWriting::STALE.'`, or `'.TriggerModeWriting::NONE.'`', '- 422 `'.Mode::FIXED.'`',
            '- 422 `'.TriggerModeWriting::APPLICATION.'` with `problems: {application: [...]}`', '- 422 `'.TriggerModeWriting::OTHERS.'` with `problems: {settings: [...]}`',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }

        $path = '/plexus/api/flows/follow-up/';
        $malformed = $this->putJson($path.'trigger', ['mode' => 'watching'])->assertUnprocessable()->json();
        $this->assertSame(['problems'], array_keys($malformed));
        $this->assertStringContainsString('- 422 with `problems` and no `message`', $part);
        foreach ($malformed['problems'] as $field => [$problem]) {
            $this->assertStringContainsString("\"{$field}\": [\"{$problem}\"]", $part);
        }
        $stamp = $this->getJson('/plexus/api/flows/follow-up')->json('trigger.listener.stamp');
        $this->assertSame(['saved', 'mode', 'stamp'], array_keys($this->putJson($path.'trigger', ['mode' => 'on', 'stamp' => $stamp])->assertOk()->json()));
        $this->assertStringContainsString('- 200 `{"saved": true, "mode": "on", "stamp": ...}`', $part);
        // "Turn off" and "Watch only" are sent with no question before them, and a 409 closes the one of "Turn on".
        $this->assertStringContainsString('the page closes the question where one is open', $part);
        $this->assertStringContainsString('But for the 409, a refusal of "Turn on" is said in the question, which stays open', $part);

        $this->assertStringContainsString('A `before` that is no id is a 422, `'.$this->getJson($path.'firings?before=last')->assertUnprocessable()->json('message').'`', $part);
        $this->assertStringContainsString('twenty of the firings recorded since `watched_since`', $part);
        $this->assertStringContainsString('`event`, the record\'s event, null for a Laravel event and a mail; `subject`, the record\'s key, or the subject your code gives a Laravel event, null where it gives none and for a mail', $part);
        $this->assertStringContainsString('without it, or with it empty', $part);
        $this->assertSame('{"firings":[],"more":false}', $this->getJson($path.'firings?before=')->assertOk()->getContent());
        $this->assertStringContainsString('`{"firings": [], "more": false}`', $part);

        $words = file_get_contents(__DIR__.'/../../resources/dashboard/src/listener.ts').file_get_contents(__DIR__.'/../../resources/dashboard/src/triggerWrite.ts').file_get_contents(__DIR__.'/../../resources/dashboard/src/api.ts');
        foreach ([
            'The trigger had been changed since the page read it. It is read again as it is now: nothing was changed.' => 'reads the box again and says in it `%s`',
            'You may not set this trigger.' => '- 403 when the gate says no (the page says `%s`)',
            'The trigger could not be set.' => 'For a 404, a 413 and a 415 the page says `%s`',
            'No answer came: the trigger may have been set. This page reads it again.' => 'For a fault of the server or a proxy, and for no answer at all, it says after "Turn off" and "Watch only" `%s`',
            'No answer came. Reading the trigger again…' => 'The question of "Turn on" says `%s` while the page reads.',
            'No answer came, and the trigger read again does not show the change. Try it again.' => 'the question says `%s`',
            'No answer came: the trigger may have been set. Reload the page to see it.' => 'where the box could not be read or has no such trigger any more, `%s`',
        ] as $sentence => $said) {
            $this->assertStringContainsString("'{$sentence}'", $words);
            $this->assertStringContainsString(sprintf($said, $sentence), $part);
        }
        $this->assertStringContainsString("endedWords('save')", $words);
        $this->assertStringContainsString('419 without the CSRF token (before the gate is asked: `'.$this->endedSentence('save').'`)', $part);
        $this->assertStringContainsString('After no answer the mode may have been saved all the same', $part);
    }

    public function test_the_pages_say_a_host_reason_of_only_blanks_is_none()
    {
        $this->app->make(Plexus::class)->unableToQueue(fn () => " \t\n");
        $this->app->make(Plexus::class)->unableToEvaluate(fn () => " \t\n");
        $registry = $this->app->make(Registry::class);
        $this->assertNull($registry->whyUnableToQueue());
        $this->assertNull($registry->whyUnableToEvaluate());

        $sentence = 'A reason of only blanks (spaces, tabs, line breaks) is read as none, as an empty one is. A real reason is shown as the host wrote it.';
        $this->assertStringContainsString($sentence, $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString($sentence, $this->page('docs/guides/evaluating.md'));
    }

    public function test_the_page_says_the_sentence_of_a_refused_withdrawal_as_the_dashboard_does()
    {
        // Fails without: the withdrawal's sentence in docs/guides/evaluating.md, or the 403 branch of refusalWords in resources/dashboard/src/evaluations/overrule.ts.
        $sentence = 'You may not withdraw an overrule.';

        $this->assertStringContainsString($sentence, $this->page('resources/dashboard/src/evaluations/overrule.ts'));
        $this->assertStringContainsString('"'.$sentence.'"', $this->between('**The withdrawal.**', "\n\n", 'docs/guides/evaluating.md'));
    }

    public function test_the_page_says_where_a_refusal_of_an_overrule_is_said()
    {
        // Fails without: the last sentence of the paragraph "**The overrule.**" in docs/guides/evaluating.md.
        $part = $this->between('**The overrule.**', "\n\n", 'docs/guides/evaluating.md');

        $this->assertStringContainsString('A refusal is said under the button that was pressed, as an alert, with the focus on it, and what the play may do is read again;', $part);
        $this->assertStringContainsString('when that takes the form away the refusal stands in the section under the sentence that took its place, and when the section itself is gone, where it was.', $part);
        $this->assertStringNotContainsString('said where the press was, as an alert', $part);
    }

    public function test_the_page_says_the_overrule_reads_again_before_it_is_sent()
    {
        // Fails without: the sentences after the first of the paragraph "**The overrule.**" in docs/guides/evaluating.md, or CHANGED in resources/dashboard/src/evaluations/overrule.ts.
        $part = $this->between('**The overrule.**', "\n\n", 'docs/guides/evaluating.md');
        $changed = 'This would now change something else. Nothing is recorded: read it above and press again.';

        $this->assertStringContainsString("'".$changed."'", $this->page('resources/dashboard/src/evaluations/overrule.ts'));
        $this->assertStringContainsString('Before it is sent the page reads once more what the overrule would change; when that is no longer what the form shows, nothing is sent, the form shows what it would change now and says "'.$changed.'"; ', $part);
        $this->assertStringContainsString('a refusal read then takes the form\'s place, and a read that fails says "What this would change could not be read." with "Try again", the note kept; a play another has overruled meanwhile says "That result is already overruled." and offers the withdrawal.', $part);
        // The page says the server's own sentence for it: both hold it.
        $this->assertStringContainsString("'That result is already overruled.'", $this->page('resources/dashboard/src/evaluations/overrule.ts'));
        $this->assertStringContainsString("'That result is already overruled.'", $this->page('src/Evaluation/Overruling.php'));
        $this->assertStringContainsString('A read that is refused (the ability taken away, the play gone, the session ended) says what a write so answered says.', $part);
        $this->assertStringContainsString('"Overrule this play" sends a `POST` to the same address with `{"note": "…"}`. Before it is sent', $part);
    }

    public function test_the_canvas_part_quotes_the_words_of_the_edit_bar_the_keys_and_the_drawing_as_the_code_says_them()
    {
        $canvas = $this->page('docs/guides/building-a-flow.md');
        $src = __DIR__.'/../../resources/dashboard/src/';
        $words = file_get_contents($src.'graph/editWords.ts');

        // Each sentence is the dashboard's own, and the canvas page quotes it.
        foreach ([
            'Choose a node first.',
            'You may not edit this version.',
            'This version cannot be edited here: this application cannot run it.',
            'Choose a node to see its id, its ports and its settings.',
            'Undo and Redo reach every edit since the last save: adding, deleting, renaming, connecting, settings and moves. Saving starts the list again.',
            'Undo and Redo reach the moves and tidying since this version was opened.',
            ' can be undone, back to the last save.',
            ' can be undone.',
            ' can be redone.',
            ' older ones are not kept.',
            'Nothing to ${way}.',
            ' brings it back.',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $words, "The dashboard no longer says: {$sentence}");
            $this->assertStringContainsString(str_replace('${way}', 'undo', $sentence), $canvas, "The canvas page does not quote: {$sentence}");
        }

        // On a Mac the Delete button is said as Delete and Backspace: the key a Mac sends.
        $this->assertStringContainsString("delete: 'Delete Backspace'", $words);
        $this->assertStringContainsString('said to assistive technology as Delete and Backspace', $canvas);

        // A delete's sentence is built from its parts: the canvas page gives one whole, and each part is the code's.
        $this->assertStringContainsString('Deleted ${id}${went}.', $words);
        $this->assertStringContainsString('Deleted answer and its 2 connections. The nodes answered and route read it. Ctrl+Z brings it back.', $canvas);
        $this->assertStringContainsString('The nodes ${a} and ${b} read ${what}.', file_get_contents($src.'graph/panelWords.ts'));
        $this->assertStringContainsString('. Nothing chosen.', $words);
        $this->assertStringContainsString('Deleted answer. Nothing chosen.', $canvas);
        $this->assertStringContainsString("'Undone' : 'Redone'", $words);
        $this->assertStringContainsString('Undone: delete node answer.', $canvas);
        $this->assertStringContainsString('delete node ${ids[0]}', $words);

        // The names the bar and the drawing carry, and the bound of the history.
        $this->assertStringContainsString('aria-label="Edit the drawing"', file_get_contents($src.'components/EditBar.vue'));
        $this->assertStringContainsString('`Edit the drawing`', $canvas);
        $graph = file_get_contents($src.'components/GraphCanvas.vue');
        $this->assertStringContainsString("'The drawing'", $graph);
        $this->assertStringContainsString('aria-label="View"', file_get_contents($src.'components/ViewBar.vue'));
        $this->assertStringContainsString('"The drawing"', $canvas);
        $this->assertStringContainsString('`View`', $canvas);
        $this->assertStringContainsString('export const BOUND = 100', file_get_contents($src.'graph/history.ts'));
        $this->assertStringContainsString('At most 100 edits are kept', $canvas);

        // What is untrue of a canvas with an edit bar, its keys and a list of options, no page says.
        foreach ([
            'There is no undo',
            'hidden from assistive technology',
            '"Undo tidy up"',
            "It asks first, with the node's connections",
        ] as $gone) {
            $this->assertStringNotContainsString($gone, $this->documentation(), "The documentation still says: {$gone}");
        }
    }

    public function test_the_canvas_part_says_what_dragging_a_port_says_and_takes_as_the_code_does()
    {
        $canvas = $this->page('docs/guides/building-a-flow.md');
        $src = __DIR__.'/../../resources/dashboard/src/';
        $words = file_get_contents($src.'graph/editWords.ts');

        // The sentences of a drag and of the panel's choices, each the dashboard's own and each quoted.
        foreach ([
            'Drop on an input port to connect. Escape stops.',
            'Nothing was connected.',
            'Choosing here connects a port without dragging.',
        ] as $sentence) {
            $this->assertStringContainsString("'{$sentence}'", $words, "The dashboard no longer says: {$sentence}");
            $this->assertStringContainsString("\"{$sentence}\"", $canvas, "The canvas page does not quote: {$sentence}");
        }

        // The sentences built from a port and a node: each part is the code's, and the canvas page gives one whole.
        $this->assertStringContainsString('`Connect ${port} to ${to}`', $words);
        $this->assertStringContainsString('"Connect else to declined"', $canvas);
        $this->assertStringContainsString("'is a trigger and takes no input'", $words);
        $this->assertStringContainsString('"is this port\'s own node"', $words);
        $this->assertStringContainsString('`${id} ${why}. Letting go here connects nothing.`', $words);
        $this->assertStringContainsString('"start is a trigger and takes no input. Letting go here connects nothing."', $canvas);
        $this->assertStringContainsString('"route is this port\'s own node. Letting go here connects nothing."', $canvas);
        $this->assertStringContainsString('${port} now leads to ${to}', $words);
        $this->assertStringContainsString(', not ${was}', $words);
        $this->assertStringContainsString('"else now leads to declined."', $canvas);
        $this->assertStringContainsString('"else now leads to declined, not answered."', $canvas);
        // Over the card a port already leads to the words say so, and the status line says them as a sentence.
        $this->assertStringContainsString('`${port} already leads to ${to}`', $words);
        $this->assertStringContainsString('`${alreadyOver(port, to)}.`', $words);
        $this->assertStringContainsString('"else already leads to answered"', $canvas);
        $this->assertStringContainsString('"else already leads to answered."', $canvas);

        // What takes a dragged port: every card but a trigger and the port's own, and the panel offers no trigger
        // but the one a port already leads to.
        $target = file_get_contents($src.'graph/connectTarget.ts');
        $this->assertStringContainsString("target.trigger === true ? 'trigger' : 'valid'", $target);
        $this->assertStringContainsString("return 'own'", $target);
        $this->assertStringContainsString('order.filter((id) => id === to || !triggers.has(id))', file_get_contents($src.'graph/panelWords.ts'));
        $this->assertStringContainsString('every card but a trigger and the port\'s own', $canvas);
        $this->assertStringContainsString('a choice offers every node but a trigger, and the node its port already leads to whatever that is', $canvas);

        // Escape is the drawing's key while a port is dragged, and the line is dashed.
        $graph = file_get_contents($src.'components/GraphCanvas.vue');
        $this->assertStringContainsString("event.key === 'Escape' && dragging.value", $graph);
        $this->assertStringContainsString('Escape ends the drag at once', $canvas);
        $this->assertStringContainsString('stroke-dasharray: 6 4', file_get_contents($src.'styles.css'));
        $this->assertStringContainsString('A dashed line follows the pointer', $canvas);
        $this->assertStringContainsString('.plexus-graph.is-over-own .vue-flow__connection-path', file_get_contents($src.'styles.css'));
        $this->assertStringContainsString("over the port's own card no line is drawn", $canvas);

        // No page says that a line follows the pointer over every card: over the port's own there is none.
        $this->assertStringNotContainsString('While it is dragged a line follows the pointer and the card under it is marked.', $this->documentation());
    }

    public function test_the_canvas_part_says_how_nodes_are_copied_and_pasted_as_the_code_does()
    {
        $canvas = $this->page('docs/guides/building-a-flow.md');
        $src = __DIR__.'/../../resources/dashboard/src/';
        $words = file_get_contents($src.'graph/editWords.ts');
        $menus = file_get_contents($src.'graph/menus.ts');
        $clipboard = file_get_contents($src.'graph/clipboard.ts');

        // Each sentence is the dashboard's own, and the canvas page quotes it.
        foreach ([
            'Nothing is copied yet.',
            ' was not pasted: a graph has one trigger.',
            ' copied.',
            ' copied from version ',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $words, "The dashboard no longer says: {$sentence}");
            $this->assertStringContainsString($sentence, $canvas, "The canvas page does not quote: {$sentence}");
        }

        // The status line after a rename, built from its parts, as the canvas page quotes it.
        $panel = file_get_contents($src.'graph/panelWords.ts');
        $this->assertStringContainsString('`${changed} settings that read ${from} now read ${to}.`', $panel);
        $this->assertStringContainsString('("Renamed from answer. 2 settings that read answer now read writer.")', $canvas);
        $this->assertStringContainsString('`1 case names ${from}; it is not changed.`', $panel);
        $this->assertStringContainsString('("1 case names answer; it is not changed.")', $canvas);
        $this->assertStringContainsString('The status line in the edit bar says how many settings follow the new id', $canvas);

        // A sentence built from its parts: the canvas page gives each whole, and each part is the code's.
        $this->assertStringContainsString('Nothing is copied yet: copy nodes with ${keys.copy} or Copy first.', $words);
        $this->assertStringContainsString('Nothing is copied yet: copy nodes with Ctrl+C or Copy first.', $canvas);
        $this->assertStringContainsString('`${ids[0]} copied.`', $words);
        $this->assertStringContainsString('"answer copied."', $canvas);
        $this->assertStringContainsString('"2 nodes copied from version 1."', $canvas);
        $this->assertStringContainsString('`Pasted ${', $words);
        $this->assertStringContainsString('` as ${bounded(', $words);
        $this->assertStringContainsString('"Pasted 2 nodes as route-2 and declined-2."', $canvas);
        $this->assertStringContainsString('`version ${source.version.number}`', $words);
        $this->assertStringContainsString('`${source.flow.name}, version ${source.version.number}`', $words);
        $this->assertStringContainsString('"Pasted 2 nodes from version 2.", "Pasted 2 nodes from Sketch, version 2."', $canvas);
        $this->assertStringContainsString('and ${ids.length - 3} more', $words);
        $this->assertStringContainsString('("as a-2, b-2, c-2 and 1 more")', $canvas);
        $this->assertStringContainsString('`Paste ${named}${from === null ? \'\' : `, from ${from}`}`', $words);
        $this->assertStringContainsString('"Paste 2 nodes route and declined", and ", from version 2"', $canvas);
        $this->assertStringContainsString('paste ${nodes(ids)}', $words);
        $this->assertStringContainsString('"paste 3 nodes"', $canvas);

        // The keys: Ctrl+C and Ctrl+V, ⌘C and ⌘V on a Mac.
        $this->assertStringContainsString("copy: 'Ctrl+C'", $words);
        $this->assertStringContainsString("paste: 'Ctrl+V'", $words);
        $this->assertStringContainsString("copy: '⌘C'", $words);
        $this->assertStringContainsString("paste: '⌘V'", $words);
        $this->assertStringContainsString('Ctrl+C copies the chosen nodes for everyone who may view, and Ctrl+V pastes for one who may edit.', $canvas);
        $this->assertStringContainsString('While text of the page is selected, Ctrl+C is the browser\'s.', $canvas);
        $this->assertStringContainsString('return offered.selection ? null : { run: \'copy\' }', file_get_contents($src.'graph/keys.ts'));
        $this->assertStringContainsString('On a Mac ⌘Z undoes, ⇧⌘Z redoes, ⌘C copies and ⌘V pastes', $canvas);

        // The menus' items, in their order, for each reader.
        $this->assertMatchesRegularExpression("/open,\s*item<NodeAction>\('rename', 'Rename'.*?\s*copy,\s*paste,\s*item<NodeAction>\('duplicate', 'Duplicate'.*?\s*item<NodeAction>\('disconnect', 'Disconnect all'.*?\s*item<NodeAction>\('delete', 'Delete'/s", $menus);
        $this->assertStringContainsString('"Open settings", "Rename" (F2), "Copy" (Ctrl+C), "Paste" (Ctrl+V), "Duplicate" (Ctrl+D, ⌘D on a Mac), "Disconnect all" and "Delete" (Delete)', $canvas);
        $this->assertStringContainsString('return [open, copy]', $menus);
        $this->assertStringContainsString('"Open settings" and "Copy" (Ctrl+C)', $canvas);
        $this->assertMatchesRegularExpression("/reader !== 'edit'\s*\? \[copy\]\s*: \[\s*copy,\s*paste,\s*item<NodeAction>\('duplicate'.*?item<NodeAction>\('disconnect', `Disconnect all \\$\{count\} nodes`.*?item<NodeAction>\('delete'/s", $menus);
        $this->assertStringContainsString("item<NodeAction>('copy', barName('Copy', count)", $menus);
        $this->assertStringContainsString('"Copy 3 nodes", "Paste", "Duplicate 3 nodes", "Disconnect all 3 nodes" and "Delete 3 nodes" for one who may edit', $canvas);
        $this->assertStringContainsString('"Copy 3 nodes" alone for one who may only arrange or only view', $canvas);
        $this->assertStringContainsString('reason: copied ? null : NOTHING_COPIED', $menus);
        $this->assertStringContainsString('"The 3 nodes have no connections.", "Nothing is copied yet.")', $canvas);
        $this->assertStringContainsString("return mayArrange ? [...pasted, fit, item<CanvasAction>('tidy', 'Tidy up', 0)] : [...pasted, fit]", $menus);
        $this->assertStringContainsString("reader === 'edit' && paste !== null", $menus);
        $this->assertStringContainsString('after the search, Paste for one who may edit (see *Copy and Paste*), "Fit to view", and "Tidy up" for one who may arrange', $canvas);

        // The edit bar and the panel of several.
        $bar = file_get_contents($src.'components/EditBar.vue');
        $this->assertMatchesRegularExpression("/way: 'delete',.*?way: 'duplicate',.*?way: 'copy',.*?group: 2,.*?way: 'paste',.*?group: 2,/s", $bar);
        $this->assertStringContainsString(':copies="reader !== \'view\'"', file_get_contents($src.'pages/Canvas.vue'));
        $this->assertStringContainsString(':edits="editing"', file_get_contents($src.'pages/Canvas.vue'));
        $this->assertMatchesRegularExpression("/way: 'paste',.*?offered: props\.edits,/s", $bar);
        $this->assertStringContainsString('then, after a separator, "Copy" for one who may edit or arrange and "Paste" for one who may edit', $canvas);
        $this->assertStringContainsString('"Delete 3 nodes", "Duplicate 3 nodes" and "Copy 3 nodes" (Paste brings what is copied, and is not counted)', $canvas);
        $chosen = file_get_contents($src.'components/ChosenNodes.vue');
        $this->assertMatchesRegularExpression("/v-if=\"reader === 'edit'\"[^>]*>\{\{ barName\('Duplicate', count\) \}\}<\/button>\s*<button type=\"button\" :class=\"button\" @click=\"emit\('copy'\)\">\{\{ barName\('Copy', count\) \}\}/", $chosen);
        $this->assertStringContainsString('for one who may edit "Duplicate 3 nodes", and for everyone "Copy 3 nodes" after it;', $canvas);

        // Where the copy is kept, and where it never goes; a host may take it away at a sign-out.
        $this->assertStringContainsString("export const CLIP_KEY = 'plexus:clipboard'", $clipboard);
        $this->assertStringContainsString('() => window.sessionStorage', $clipboard);
        $this->assertStringNotContainsString('localStorage', $clipboard);
        $this->assertStringContainsString("It is kept in the tab's `sessionStorage` under the key `plexus:clipboard`, and in the page's memory when the storage refuses", $canvas);
        $this->assertStringContainsString('no request carries it, and it is never written to `localStorage`, the address or the system\'s clipboard.', $canvas);
        $this->assertStringContainsString('a stored value that is not a copy is nothing copied.', $canvas);
        $this->assertStringContainsString('may remove the `sessionStorage` key `plexus:clipboard` when it does.', $canvas);
    }

    public function test_the_words_of_a_time_the_documentation_gives_are_those_the_grammar_says()
    {
        $part = $this->started();

        foreach ([
            '* * * * *' => 'Every minute',
            '*/15 * * * *' => 'Every 15 minutes',
            '0 * * * *' => 'Every hour, on the hour',
            '30 * * * *' => 'Every hour, at 30 past',
            '0 */6 * * *' => 'Every 6 hours, on the hour',
            '0 8 * * *' => 'Every day at 08:00',
            '0 8 * * 1' => 'Every Monday at 08:00',
            '30 9 * * 1-5' => 'Every Monday to Friday at 09:30',
            '0 8 * * 1,3' => 'Every Monday and Wednesday at 08:00',
            '0 6 1 * *' => 'On day 1 of every month at 06:00',
            '0 6 1,15 * *' => 'On days 1 and 15 of every month at 06:00',
        ] as $cron => $words) {
            $this->assertSame($words, CronWords::of($cron), $cron);
            $this->assertStringContainsString("`{$cron}` is `{$words}`", $part);
        }

        $this->assertSame('Every day at 08:00 and 17:00', CronWords::of('0 8,17 * * *'));
        $this->assertStringContainsString('`Every day at 08:00 and 17:00`', $part);

        // Outside the forms there are no words, and the expression is shown as it is written.
        foreach (['0 8 * 6 *', '0 8 1 * 1', '*/7 * * * *', '0 0-5 * * *'] as $cron) {
            $this->assertNull(CronWords::of($cron), $cron);
        }
        $this->assertStringContainsString('`0 8 * 6 *`', $part);
    }

    public function test_the_import_says_in_a_note_each_what_the_file_holds_that_it_did_not_take_and_the_documentation_quotes_both()
    {
        $plexus = $this->app->make(Plexus::class);
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $file['flow']['settings'] = ['time_limit' => 20];
        $file['cases'] = $cases;
        $this->assertSame([], $plexus->importReport($file)[2]);
        $file['flow']['settings'] = ['time_limit' => 99];
        $file['cases'] = ['runs' => 7] + $cases;
        $notes = $plexus->importReport($file)[2];
        $this->assertCount(2, $notes);

        $places = [
            $this->between('**Importing a flow file.**', 'Nothing is written when you look', 'docs/guides/dashboard.md'),
            $this->between('## The flow file format', "\n## ", 'docs/reference/flow-file.md'),
            $this->between('## The console', "\n## ", 'docs/reference/console.md'),
        ];
        foreach ($places as $place) {
            foreach ($notes as $note) {
                $this->assertStringContainsString('`'.str_replace('decide', '<slug>', $note).'`', $place);
            }
        }
    }

    public function test_the_documentation_says_what_the_locks_hold_and_what_the_budget_does_not()
    {
        $limits = $this->between('### Rate limits', '### Budget', 'docs/guides/fences.md');
        $this->assertStringContainsString(Lock::WAIT_SECONDS.' seconds', $limits);
        $this->assertStringContainsString('Fences::admit()', $limits);
        $this->assertStringContainsString('`GET_LOCK`', $limits);
        $this->assertStringContainsString('`pg_advisory_xact_lock`', $limits);
        $this->assertStringContainsString('A run that a trigger asks for at a saved record, an event or the end of a flow\'s run waits one second at most', $limits);
        $this->assertStringContainsString('`time_limit`', $limits);
        $this->assertStringContainsString("that transaction's snapshot", $limits);
        $this->assertStringNotContainsString('read without a lock', $limits);
        $this->assertStringNotContainsString('same instant', $limits);

        $budget = $this->between('### Budget', '### Breaker', 'docs/guides/fences.md');
        $this->assertStringContainsString('runs in flight', $budget);
        $this->assertStringNotContainsString('read without a lock', $budget);

        $this->assertStringNotContainsString('as many as the host has PHP workers', $this->between('**What a host should throttle.**', "\n## ", 'docs/guides/webhooks.md'));
        $this->assertStringContainsString('under the flow\'s lock', $this->between('**The fences, twice.**', "\n### A queue worker for Plexus", 'docs/guides/background-runs.md'));

        $month = $this->between('**The month.**', '**Being played', 'docs/guides/evaluating.md');
        $this->assertStringContainsString('one after the other', $month);
        $this->assertStringContainsString(Lock::WAIT_SECONDS.' seconds', $month);
        $this->assertStringNotContainsString('Three edges are known', $month);

        $gate = $this->between('### The gate', '### Playing an evaluation', 'docs/guides/evaluating.md');
        $this->assertStringContainsString('holds the version\'s row', $gate);
        $this->assertStringContainsString('milliseconds', $gate);
        $this->assertStringContainsString('one after the other', $this->between('### Overruling the judge', "\n## ", 'docs/guides/evaluating.md'));

        // Fails without: the page says the stored comparison is never drawn again, while an overrule and its withdrawal draw it.
        $overruling = $this->between('### Overruling the judge', "\n## ", 'docs/guides/evaluating.md');
        $this->assertStringContainsString('again whenever one of its own plays is overruled or an overrule is withdrawn', $overruling);
        $this->assertStringNotContainsString('is never drawn again, so', $overruling);
        $this->assertStringContainsString('never against the active version as it is by then', $overruling);
        $this->assertStringContainsString('(`drawn_at`)', $overruling);
        $this->assertStringContainsString('has been pruned, the lines stay as they were drawn', $overruling);
        $this->assertStringContainsString('they stay as they were drawn', $this->page('docs/guides/dashboard.md'));
        $this->assertStringContainsString('against the same evaluation it was compared with when it ended', $this->page('docs/guides/dashboard.md'));

        $file = $this->between('### Evaluations in a file', "\n### Evaluating from the browser", 'docs/guides/evaluating.md');
        $this->assertStringContainsString('before this call returns', $file);
        $this->assertStringContainsString('the import is kept', $file);
    }

    public function test_the_documentation_names_the_statuses_the_runs_filter_offers_and_quotes_its_refusal()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $refusal = $this->getJson('/plexus/api/runs?status=nothing')->assertStatus(422)->json('message');
        $this->assertSame('status must be queued, running, waiting, done, done_failed_step, failed, refused, expired or unwell.', $refusal);

        $dashboard = $this->between('## The dashboard', '### Who may open it', 'docs/guides/dashboard.md');
        $this->assertStringContainsString('(`queued`, `running`, `waiting`, `done`, `done_failed_step`, `failed`, `refused`, `expired` or `unwell`)', $dashboard);
        $this->assertStringContainsString('`'.$refusal.'`', $dashboard);
        $this->assertStringNotContainsString('offers `running`, `done` and `failed` only', $this->documentation());
        $this->getJson('/plexus/api/runs?status=expired')->assertOk();
        $trigger = $this->getJson('/plexus/api/runs?triggered_by=nothing')->assertStatus(422)->json('message');
        $this->assertSame('triggered_by must be manual, draft, chat, evaluation, schedule, webhook, record, event, flow, subflow, mail, mcp or unattended.', $trigger);
        $this->assertStringContainsString('`'.$trigger.'`', $this->between('**Statuses of runs.**', "\n\n", 'docs/guides/dashboard.md'));
        $this->getJson('/plexus/api/runs?status=unwell&triggered_by=unattended')->assertOk();
    }

    public function test_the_documentation_says_a_version_is_named_by_its_number_and_the_first_eight_characters_of_its_hash()
    {
        $part = $this->started();

        $this->assertStringContainsString('hash.slice(0, 8)', file_get_contents(__DIR__.'/../../resources/dashboard/src/format.ts'));
        $this->assertStringContainsString('the first eight characters of its hash', $part);
        $this->assertStringContainsString('Two databases may number one version differently and hash it alike', $part);
    }

    public function test_the_hooks_config_sample_turns_hooks_on_as_a_hosts_file_reads_it()
    {
        $file = eval($this->sample('hooks-config'));

        $this->assertSame(['hooks'], array_keys($file));
        $this->assertSame(['path', 'middleware'], array_keys($file['hooks']));
        config(['plexus.hooks' => $file['hooks']]);
        // The two sub-keys the sample leaves out are read at their defaults.
        $this->assertSame(['hooks', null, ['throttle:60,1'], 65536, null], [HooksConfig::path(), HooksConfig::domain(), HooksConfig::middleware(), HooksConfig::maxBytes(), HooksConfig::fault()]);
    }

    public function test_the_hooks_part_quotes_each_fault_of_a_path_and_gives_the_bounds_of_a_body()
    {
        $part = $this->between('## Webhooks', "\n## ", 'docs/guides/webhooks.md');

        foreach ([null, false, ''] as $none) {
            config(['plexus.hooks' => ['path' => $none]]);
            $this->assertSame([null, null], [HooksConfig::path(), HooksConfig::fault()]);
        }
        $faults = [
            ['path' => ['hooks']],
            ['path' => '/hooks'],
            ['path' => 'hooks', 'domain' => 'hooks example'],
            ['path' => 'plexus'],
            ['path' => 'plexus/hooks'],
        ];
        $quoted = [];
        foreach ($faults as $hooks) {
            config(['plexus.hooks' => $hooks]);
            $fault = HooksConfig::fault();
            $this->assertNotNull($fault);
            $this->assertNull(HooksConfig::path(), 'A path with a fault registers nothing.');
            $this->assertStringContainsString("`{$fault}`", $part);
            $quoted[$fault] = true;
        }
        $this->assertCount(4, $quoted);
        $this->assertStringContainsString('`plexus.hooks.domain must be a host name, as hooks.example.com, or null.`', $part);

        // The bounds the part gives: 100 characters of a path, 65536 bytes by default, and 1 byte and 256 KiB at the least and the most.
        $this->assertSame(100, HooksConfig::MAX_PATH);
        config(['plexus.hooks' => []]);
        $this->assertSame(65536, HooksConfig::maxBytes());
        config(['plexus.hooks' => ['max_bytes' => 0]]);
        $this->assertSame(1, HooksConfig::maxBytes());
        config(['plexus.hooks' => ['max_bytes' => 99999999]]);
        $this->assertSame(262144, HooksConfig::maxBytes());
        foreach (['`65536`', '`262144`', '256 KiB', 'at most 100 characters'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    /** One run of the command: its exit code and its lines. */
    private function said(array $arguments): array
    {
        $code = Artisan::call('plexus:hook-token', $arguments);

        return [$code, array_values(array_filter(explode("\n", Artisan::output()), fn (string $line) => $line !== ''))];
    }

    private function filled(string $template, array $with): string
    {
        return str_replace(array_map(fn ($name) => '{'.$name.'}', array_keys($with)), array_values($with), $template);
    }

    public function test_the_webhooks_part_quotes_the_lines_the_command_prints_with_hooks_on()
    {
        $part = $this->between('## Webhooks', "\n## ", 'docs/guides/webhooks.md');
        $lines = [
            'made' => 'Token {name} of {flow}, shown only now and stored nowhere in clear:',
            'send' => 'Send it as the header "Authorization: Bearer <token>" with POST {address}.',
            'asleep' => 'The hook of {flow} answers 409 until its active version starts at a webhook trigger.',
            'revoked' => 'Revoked the token {name} of {flow}.',
            'none' => '{flow} has no hook tokens.',
            'no flow' => 'There is no flow {flow}.',
            'no name' => 'Name the token to revoke.',
            'no token' => 'The flow {flow} has no token named {name}.',
            'unsound' => "A token's name must be 1 to 64 letters, digits, - or _.",
            'taken' => 'The flow {flow} already has a token named {name}, whatever the case of its letters.',
        ];
        foreach ($lines as $template) {
            $this->assertStringContainsString("`{$template}`", $part);
        }
        foreach (['Name', 'Ends in', 'Made by', 'Made', 'Last used'] as $column) {
            $this->assertStringContainsString("`{$column}`", $part);
        }

        $this->scheduled([], [], 'trigger.chat');
        $with = ['flow' => 'decide', 'name' => 'github', 'address' => 'http://localhost/hooks/decide'];

        [$code, $out] = $this->said(['flow' => 'decide', 'name' => 'github']);
        $this->assertSame(0, $code);
        $this->assertSame($this->filled($lines['made'], $with), $out[0]);
        $this->assertMatchesRegularExpression(Tokens::SHAPE, $out[1]);
        $this->assertSame([$this->filled($lines['send'], $with), $this->filled($lines['asleep'], $with)], array_slice($out, 2));
        $this->assertCount(4, $out);

        $this->assertSame([0, [$this->filled($lines['revoked'], $with)]], $this->said(['flow' => 'decide', 'name' => 'github', '--revoke' => true]));
        $this->assertSame($this->filled($lines['none'], $with), $this->said(['flow' => 'decide'])[1][0]);

        $this->said(['flow' => 'decide', 'name' => 'github']);
        $refusals = [
            [['flow' => 'nowhere', 'name' => 'x'], $this->filled($lines['no flow'], ['flow' => 'nowhere'])],
            [['flow' => 'decide', 'name' => 'a b'], $lines['unsound']],
            [['flow' => 'decide', 'name' => 'GitHub'], $this->filled($lines['taken'], ['flow' => 'decide', 'name' => 'GitHub'])],
            [['flow' => 'decide', 'name' => 'stripe', '--revoke' => true], $this->filled($lines['no token'], ['flow' => 'decide', 'name' => 'stripe'])],
            [['flow' => 'decide', '--revoke' => true], $lines['no name']],
        ];
        foreach ($refusals as [$arguments, $sentence]) {
            $this->assertSame([1, [$sentence]], $this->said($arguments), $sentence);
        }
        $this->assertStringContainsString('exits 1', $part);
    }

    public function test_the_part_on_hooks_quotes_the_line_the_command_prints_while_hooks_are_off()
    {
        $part = $this->between('## Webhooks', "\n## ", 'docs/guides/webhooks.md');
        $off = 'Hooks are off on this host: no address answers until plexus.hooks.path names a path.';
        $this->assertStringContainsString("`{$off}`", $part);
        $this->assertStringContainsString('`Hooks are off on this host: {fault}`', $part);

        $this->scheduled([], [], 'trigger.webhook');
        [$code, $out] = $this->said(['flow' => 'decide', 'name' => 'github']);

        $this->assertSame(0, $code);
        $this->assertCount(3, $out);
        $this->assertSame($off, $out[2]);
        config(['plexus.hooks' => ['path' => '/hooks']]);
        $this->assertSame('Hooks are off on this host: '.HooksConfig::fault(), $this->said(['flow' => 'decide', 'name' => 'stripe'])[1][2]);
    }

    private function hookCall(string $slug, ?string $token, string $body = '{"text":"Hi"}', array $server = []): TestResponse
    {
        $server += ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'text/html']
            + ($token === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return $this->call('POST', '/hooks/'.$slug, [], [], [], $server, $body);
    }

    public function test_the_webhooks_answers_table_holds_each_status_and_body_in_the_order_they_are_asked()
    {
        Queue::fake();
        $flow = $this->scheduled([], [], 'trigger.webhook');
        [, $token] = $this->app->make(Tokens::class)->make($flow, 'github');
        $chatty = $this->scheduled([], [], 'trigger.chat', 'chatty');
        [, $chatToken] = $this->app->make(Tokens::class)->make($chatty, 'github');
        $settle = fn (array $settings) => Flow::query()->whereKey($flow->getKey())->first()->update(['settings' => $settings]);
        $limit = [['name' => 'each', 'max' => 1, 'per_hours' => 1, 'by' => 'caller']];
        $budget = ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0];

        $seen = [];
        $note = function (TestResponse $answer, bool $anyStatus = false) use (&$seen) {
            $body = preg_replace('/"run":\d+/', '"run":<run>', (string) $answer->getContent());
            $seen[] = [$answer->getStatusCode(), $anyStatus ? preg_replace('/"status":"[a-z]+"/', '"status":"<status>"', $body) : $body];
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
            $this->assertNull($answer->headers->get('Retry-After'));

            return $answer;
        };

        // The caller, then the body, in the order the code asks.
        $this->assertSame('Bearer', $note($this->hookCall('decide', null))->headers->get('WWW-Authenticate'));
        $note($this->hookCall('decide', $token, str_repeat('a', 65537)));
        $note($this->hookCall('decide', $token, '{"text":"Hi"}', ['CONTENT_TYPE' => 'text/plain']));
        $note($this->hookCall('decide', $token, str_repeat('{"a":', 32).'{}'.str_repeat('}', 32)));
        $note($this->hookCall('decide', $token, '[1]'));
        $note($this->hookCall('decide', $token, '{"n":1e999}'));
        $note($this->hookCall('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'a b']));

        // A request sent again: the first sending is the 202 that has its place below, the second the 200.
        $this->assertSame(202, $this->hookCall('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_1'])->getStatusCode());
        $note($this->hookCall('decide', $token, '{"text":"Hi"}', ['HTTP_IDEMPOTENCY_KEY' => 'evt_1']), true);

        // The flow's version, and the queue.
        $active = $flow->active_version_id;
        Flow::query()->whereKey($flow->getKey())->update(['active_version_id' => null]);
        $note($this->hookCall('decide', $token));
        Flow::query()->whereKey($flow->getKey())->update(['active_version_id' => $active]);
        $note($this->hookCall('chatty', $chatToken));
        config(['plexus.queue.connection' => null, 'queue.default' => 'sync']);
        $note($this->hookCall('decide', $token));
        config(['plexus.queue.connection' => 'database']);

        // An input that does not fit the fields of the active version, which is put back after.
        $this->withInput($flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);
        $note($this->hookCall('decide', $token));
        Flow::query()->whereKey($flow->getKey())->update(['active_version_id' => $active]);

        // The fences, in their order: a model with no price, a flow that rests, a budget that is spent, a limit that is reached (a run of this caller exists already).
        $settle(['budget' => $budget, 'breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10]]);
        config(['plexus.prices' => []]);
        $note($this->hookCall('decide', $token));
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        Cache::put('plexus:breaker:'.$flow->getKey(), ['failures' => [], 'until' => now()->addMinutes(10)->getTimestamp()]);
        $note($this->hookCall('decide', $token));
        Cache::forget('plexus:breaker:'.$flow->getKey());
        $spent = Run::create(['flow_id' => $flow->getKey(), 'version_id' => $active, 'triggered_by' => 'webhook', 'caller' => 'hook:github', 'status' => 'done', 'input' => ['text' => 'Hi'], 'queued_at' => now(), 'started_at' => now('UTC')]);
        $spent->steps()->create(['sequence' => 1, 'node_id' => 'decide', 'type' => 'agent', 'cost_usd' => 5, 'started_at' => now('UTC')]);
        $note($this->hookCall('decide', $token));
        $spent->steps()->delete();
        $settle(['limits' => $limit, 'refused' => ['rate' => 'Slow down.']]);
        $own = $this->hookCall('decide', $token);
        $this->assertSame([429, '{"message":"Slow down.","reason":"rate"}'], [$own->getStatusCode(), $own->getContent()], 'The flow\'s own words.');
        $settle(['limits' => $limit]);
        $note($this->hookCall('decide', $token));

        // A reason a host's own fences give is a 503 of a fixed sentence.
        $this->app->instance(Fences::class, new class($this->app->make(Registry::class), $this->app->make(Breaker::class)) extends Fences
        {
            public function check(Flow $flow, Version $version, ?Thread $thread, ?string $caller, ?string $tag): ?Refusal
            {
                return new Refusal('closed', '');
            }
        });
        $closed = $this->hookCall('decide', $token);
        $this->assertSame([503, '{"message":"The flow refused the run.","reason":"closed"}'], [$closed->getStatusCode(), $closed->getContent()]);
        $this->app->forgetInstance(Fences::class);

        // The asking.
        $settle([]);
        $note($this->hookCall('decide', $token));

        // A queue that throws.
        Exceptions::fake();
        $bus = Mockery::mock(Dispatcher::class);
        $bus->shouldReceive('dispatch')->andThrow(new \RuntimeException('The queue is down.'));
        $this->app->instance(Dispatcher::class, $bus);
        $note($this->hookCall('decide', $token));

        $part = $this->between('## Webhooks', "\n## ", 'docs/guides/webhooks.md');
        preg_match_all('/^\| (\d{3}) \| `(\{[^`]+\})` \| (.+) \|$/m', $part, $rows, PREG_SET_ORDER);
        $this->assertSame($seen, array_map(fn (array $row) => [(int) $row[1], $row[2]], $rows));
        $this->assertStringContainsString('`The flow refused the run.`', $part);
        $this->assertStringContainsString('`WWW-Authenticate: Bearer`', $part);
        $this->assertStringContainsString('`Cache-Control: no-store`', $part);
        $this->assertStringContainsString('`Retry-After`', $part);
    }

    public function test_the_webhooks_curl_sample_is_a_call_the_address_answers_as_the_part_says()
    {
        Queue::fake();
        $flow = $this->scheduled([], [], 'trigger.webhook');
        [$row, $token] = $this->app->make(Tokens::class)->make($flow, 'github');

        $call = $this->sample('hook-call');
        $this->assertStringContainsString('Authorization: Bearer <token>', $call);
        $this->assertDoesNotMatchRegularExpression(Tokens::SHAPE, '<token>');
        preg_match('/POST (\S+)/', $call, $address);
        preg_match_all("/-H '([^:']+): ([^']+)'/", $call, $headers, PREG_SET_ORDER);
        preg_match("/-d '([^']+)'/", $call, $body);
        $this->assertSame('/hooks/decide', parse_url($address[1], PHP_URL_PATH));

        $server = [];
        foreach ($headers as [, $name, $value]) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = str_replace('<token>', $token, $value);
        }
        $server['CONTENT_TYPE'] = $server['HTTP_CONTENT_TYPE'];
        $answer = $this->call('POST', '/hooks/decide', [], [], [], $server, $body[1]);

        $this->assertSame(202, $answer->getStatusCode());
        $run = Run::sole();
        $this->assertSame([json_decode($body[1], true), 'webhook', 'hook:github'], [$run->input, $run->triggered_by, $run->caller]);
        $this->assertSame("hook:{$row->getKey()}:order-1042-paid", $run->request_key);
    }

    public function test_the_gates_part_counts_the_gates_the_routes_ask_and_the_sample_defines_each()
    {
        preg_match_all('/plexus\.can:(\w+)/', file_get_contents(__DIR__.'/../../routes/dashboard.php'), $found);
        $asked = array_values(array_unique($found[1]));
        sort($asked);

        $this->assertContains('fencePlexus', $asked);
        $this->assertContains('casePlexus', $asked);
        $this->assertContains('configurePlexus', $asked);
        $this->assertCount(13, $asked);
        $this->assertStringContainsString('Thirteen gates decide', $this->page('docs/guides/dashboard.md'));

        preg_match_all("/Gate::define\('(\w+)'/", $this->marked('sample')['gates'][1], $defined);
        $listed = array_values(array_unique($defined[1]));
        sort($listed);
        $this->assertSame($asked, $listed);

        $part = $this->between('### Who may open it', '### Where it lives', 'docs/guides/dashboard.md');
        $this->assertStringContainsString("`fencePlexus` allows changing a flow's fences", $part);
        $this->assertStringContainsString('weighs `fencePlexus` as it weighs `runPlexus`', $part);
        $this->assertStringContainsString('must define `fencePlexus`', $part);
        $this->assertStringContainsString("`casePlexus` allows changing a flow's cases", $part);
        $this->assertStringContainsString('`configurePlexus` allows saving the Settings page', $part);
        $this->assertStringContainsString('must define `configurePlexus`', $part);
        $this->assertStringContainsString('`approvePlexus` allows answering a wait for a person and stopping a run that waits', $part);
        $this->assertStringContainsString('`fencePlexus`, `casePlexus`, `configurePlexus`, `overrulePlexusJudge` and `approvePlexus` are defined, nobody passes outside `local`', $part);
    }

    public function test_the_settings_check_sample_refuses_a_save_of_the_flow_it_names_with_its_sentence_and_no_other()
    {
        eval($this->sample('settings-check'));

        $sentence = 'The assistant needs a limit that counts its question runs.';
        $counting = ['limits' => [['name' => 'asks', 'by' => 'caller', 'tag' => 'question', 'max' => 5, 'per_hours' => 24]]];
        $notCounting = ['limits' => [['name' => 'drafts', 'by' => 'caller', 'tag' => 'draft', 'max' => 5, 'per_hours' => 24]]];

        // A flow made with settings is asked before it is stored: its slug is set, and it has no row yet.
        try {
            Flow::create(['slug' => 'assistant', 'name' => 'Assistant', 'settings' => $notCounting]);
            $this->fail('The check let a flow be made.');
        } catch (HostRefusedSettings $refused) {
            $this->assertSame([$sentence], $refused->problems());
        }
        $this->assertNull(Flow::bySlug('assistant'));

        $flow = Flow::create(['slug' => 'assistant', 'name' => 'Assistant', 'settings' => $counting]);
        $this->assertSame(1, $flow->settingsChanges()->count());

        try {
            $flow->update(['settings' => $notCounting]);
            $this->fail('The check let the last counting limit go.');
        } catch (HostRefusedSettings $refused) {
            $this->assertSame([$sentence], $refused->problems());
        }
        $this->assertSameStored($counting, $flow->fresh()->settings);

        $other = Flow::create(['slug' => 'other', 'name' => 'Other', 'settings' => $notCounting]);
        $this->assertSameStored($notCounting, $other->fresh()->settings);
    }

    // Fails without: the evaluating guide's sentence that an answer neither null, a string nor a Fatal fails the play naming the check (V6)
    public function test_the_evaluating_guide_says_a_check_answering_anything_but_null_a_string_or_fatal_fails_the_play_naming_it()
    {
        $page = file_get_contents(__DIR__.'/../../docs/guides/evaluating.md');

        $this->assertStringContainsString('Any other answer (`true`, `false`, a number or an array) is not a verdict: it fails the play, as a check that throws does, with an exception naming the check, and is never read as a miss.', $page);
    }

    // Fails without: the evaluating guide's sentence that a wrong answer to an example is a fault of the set, worded as CaseSet says it
    public function test_the_evaluating_guide_says_a_wrong_answer_to_an_example_is_a_fault_of_the_set_as_the_code_words_it()
    {
        $page = file_get_contents(__DIR__.'/../../docs/guides/evaluating.md');
        $this->assertStringContainsString('Given an example, as a set is stored or read, such an answer is a fault of the set instead, `<case id>: good example 1 fails: <check> answered bool, which is neither null, a string nor a Fatal` (for a bad example, `bad example 1 is not judged: ...`): a set is refused so, and stored cases that a check, registered again, now answers so no longer validate here, as when an example fails.', $page);

        $this->app->make(Registry::class)->check('ends_at', fn (array $output, array $case, array $config) => ($output['ended_at'] ?? null) === $config['node'] ? true : 'missed', ['node']);
        try {
            CaseSet::fromArray(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true), $this->app->make(Registry::class));
            $this->fail('The set was read.');
        } catch (InvalidCases $error) {
            $this->assertContains('declining-1: good example 1 fails: ends_at answered bool, which is neither null, a string nor a Fatal', $error->problems());
        }

        $this->app->make(Registry::class)->check('ends_at', fn (array $output, array $case, array $config) => ($output['ended_at'] ?? null) === $config['node'] ? null : true, ['node']);
        try {
            CaseSet::fromArray(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true), $this->app->make(Registry::class));
            $this->fail('The set was read.');
        } catch (InvalidCases $error) {
            $this->assertContains('declining-1: bad example 1 is not judged: ends_at answered bool, which is neither null, a string nor a Fatal', $error->problems());
        }
    }

    // Fails without: the dashboard and schedules guides saying retention_days is read as prune reads it (PositiveInt)
    public function test_the_conversation_head_and_the_missed_time_read_retention_days_as_prune_does()
    {
        $this->assertStringContainsString('When `retention_days` is a positive whole number (anything else keeps everything, as prune reads it, and `retention_days` is then null), the head says', file_get_contents(__DIR__.'/../../docs/guides/dashboard.md'));
        $this->assertStringContainsString('longer ago than `retention_days` (a positive whole number; anything else keeps every run) says nothing', file_get_contents(__DIR__.'/../../docs/guides/schedules.md'));
    }

    // Fails without: the fences guide saying a lock that fails otherwise is reported and the failure still counted (Breaker::count)
    public function test_the_breaker_part_says_a_lock_that_fails_is_reported_and_the_failure_still_counts()
    {
        $part = $this->between('### Breaker', "### A host's check", 'docs/guides/fences.md');

        $this->assertStringContainsString("or the lock fails otherwise (a `database` store with no `cache_locks` table, say: that is passed to Laravel's `report()` and the failure is still counted), two failures that land at the same moment may count as one", $part);
    }

    // Fails without: the evaluating guide's sentence that a foreign exception, and AgentFailed, is stored by its class only (V1)
    public function test_the_evaluating_guide_says_an_exception_of_another_package_is_stored_by_its_class_only()
    {
        $page = file_get_contents(__DIR__.'/../../docs/guides/evaluating.md');

        $this->assertStringContainsString('The play stopped on an error (QueryException); the full message is in the application\'s log.', $page);
        $this->assertStringContainsString('the exception\'s message when it is one of Plexus\'s own exceptions, which do not carry outside text (AgentFailed, which carries a provider\'s words, is shown by its class too), else only its class', $page);
        $this->assertStringNotContainsString('"It stopped on an error: " and its message', $page);
    }

    public function test_the_settings_part_says_what_a_check_is_given_and_when_it_runs_as_the_code_does()
    {
        $part = $this->between("### A host's check", "### The settings' history", 'docs/guides/fences.md');

        foreach ([
            'always given a flow whose `slug` is set',
            'a check may hold for one flow only',
            'should read its `$settings` argument, not `$flow->settings`',
            "in a service provider's `boot()`",
            "inside the save's transaction",
            "while the flow's row is held for update",
            'A check that throws is not caught',
            "locks the flow's settings",
            'asks the check twice',
            '`HostRefusedSettings`',
            'flow.settings: <sentence>',
            FenceWriting::APPLICATION,
            ScheduleWriting::APPLICATION,
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
    }

    public function test_the_settings_part_says_that_a_check_may_be_given_a_time_that_is_off_and_cannot_be_read()
    {
        $given = null;
        $this->app->make(Plexus::class)->settingsCheck(function (array $settings) use (&$given) {
            $given = $settings['schedules'][0]['timezone'];

            return [];
        });
        $this->rawSettingsFlow('news', '{}')->update(['settings' => ['schedules' => [$this->entry(timezone: 'Mars/Olympus', on: false)]]]);
        $this->assertSame('Mars/Olympus', $given);

        // Fails without: the warning to a check that reads the timezone or the expression of every time.
        $part = $this->between('What a check should know:', 'Where each path says it:', 'docs/guides/fences.md');
        $this->assertStringContainsString('A time that is off may hold a `timezone` or a `cron` that this host cannot read', $part);
        $this->assertStringContainsString('`new DateTimeZone()` throws', $part);
        // Fails without: what a check may count on of a time that is on.
        $this->assertStringContainsString('Those that are on have kept the package\'s own rules by the time a check is asked.', $part);
    }

    public function test_the_history_part_says_what_every_change_keeps_as_the_code_writes_it()
    {
        $part = $this->between("### The settings' history", "\n## ", 'docs/guides/fences.md');

        foreach ([
            '`plexus_settings_changes`',
            '`dashboard`', '`console`', '`code`',
            '`plexus:settings`', '`plexus:import`',
            'as long as its flow',
            '`plexus:prune` leaves',
            'in a transaction',
            'at most 191 characters',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
        $this->assertSame(191, SettingsAuthor::ACTOR_LENGTH);
        $this->assertSame(['dashboard', 'console', 'code'], SettingsAuthor::VIAS);
        $this->assertStringContainsString("(the times, the trigger's mode, the fences, the offer to outside agents, \"New flow\" and an import)", $part);
    }

    public function test_the_dashboard_part_names_the_fences_pages_routes_and_the_sentences_of_their_answers_as_the_code_says_them()
    {
        $text = $this->documentation();
        $dashboard = $this->between('## The dashboard', "\n## ", 'docs/guides/dashboard.md');

        foreach ([
            'Its fences', '/flows/{slug}/fences', '/flows/{slug}/settings-changes',
            '`PUT api/flows/{slug}/fences`', '`GET api/flows/{slug}/settings-changes`',
            FenceWriting::STALE, FenceWriting::UNSOUND, FenceWriting::APPLICATION, FenceWriting::OTHERS,
            '`can.fences`',
        ] as $words) {
            $this->assertStringContainsString($words, $dashboard);
        }

        $this->assertStringContainsString('stores twenty-three things', $dashboard);
        $this->assertStringNotContainsString('stores twenty things', $text);

        // The overview names the fences among what the dashboard does, counted as the twenty-three it stores, and the flow's
        // page names their box and the page of the settings' changes.
        $overview = $this->between('The dashboard is for reading and for taking', 'The dashboard has these pages:', 'docs/guides/dashboard.md');
        $this->assertStringContainsString('and for twenty-three things more', $overview);
        $this->assertStringContainsString("the setting of a flow's fences", $overview);
        $this->assertStringContainsString('`fencePlexus`', $overview);
        $flows = $this->between('- **Flows** lists each flow', "\n", 'docs/guides/dashboard.md');
        $this->assertStringContainsString('"Its fences"', $flows);
        $this->assertStringContainsString('"All changes of its settings"', $flows);
        $this->assertStringNotContainsString("changing a flow's settings other than its times", $text);
        $this->assertStringNotContainsString('is the one key the dashboard writes', $text);
    }

    public function test_the_dashboard_part_names_the_cases_pages_routes_and_the_sentences_of_their_answers_as_the_code_says_them()
    {
        $dashboard = $this->between('## The dashboard', "\n## ", 'docs/guides/dashboard.md');

        foreach ([
            'Its cases', 'Open the cases', '/flows/{slug}/cases', '/flows/{slug}/cases/{id}', '/flows/{slug}/cases/new',
            '/flows/{slug}/case-set', '/flows/{slug}/case-changes', '`?group=`', '`?change=<id>`',
            '`GET api/flows/{slug}/cases`', '`POST api/flows/{slug}/cases/try`', '`POST api/flows/{slug}/cases`',
            '`PUT api/flows/{slug}/cases/{id}`', '`DELETE api/flows/{slug}/cases/{id}`', '`PUT api/flows/{slug}/cases-set`',
            '`GET api/flows/{slug}/case-changes`', '`cases_box`',
            CasesController::REFUSED, CaseWriting::STALE, CaseWriting::CASE_UNSOUND, CaseWriting::SET_UNSOUND,
            CaseWriting::NONE, CaseWriting::LAST, CaseWriting::UNREADABLE, CaseWriting::unknown('<id>'),
            "The check <name> could not be asked: it failed on the application's side.",
            'Your session has ended: reload the page to save the case.', 'You may not change the cases of a flow.',
            'Passes its checks, so it proves nothing.',
            'which can be tried before it is saved',
            '`threw` is the sentence of a check that threw, or whose validator threw, while the set was read here',
            '`judge: null`, or a body that leaves `judge` out, removes the judge',
            '`id`, `group`, `runs` and `set` hold arrays of sentences',
            '`turns`, `good` and `bad` are objects keyed by index',
            '(`casePlexus`, see "Changing a flow\'s cases")', '`casePlexus` guards saving a flow\'s cases',
        ] as $words) {
            $this->assertStringContainsString($words, $dashboard);
        }

        $this->assertStringNotContainsString("carrying a file's evaluation and changing its cases", $this->documentation());
        $this->assertStringNotContainsString('E-32', $this->documentation());
        $this->assertStringNotContainsString('never named `{export}`', $this->documentation());
        $this->assertStringContainsString("`plexus:cases` stays the console's way to store a flow's cases from a file and to write them to one", $dashboard);
        $this->assertStringContainsString("Carrying a file's evaluation is not done from the browser: it stays a console command, `plexus:import`.", $dashboard);
    }

    // Fails without: the sentence after the config table that names the keys the Settings page sets.
    public function test_the_config_part_names_the_keys_the_settings_page_sets_and_that_it_never_turns_one_off()
    {
        $install = $this->page('docs/reference/installation.md');
        $config = $this->page('docs/reference/configuration.md');

        $keys = array_map(fn (string $key) => "`{$key}`", Options::OVERRIDABLE);
        $last = array_pop($keys);
        $this->assertCount(9, Options::OVERRIDABLE);
        $this->assertStringContainsString("Nine of these values can also be set on the dashboard's Settings page (see [Settings](../guides/settings.md)): ".implode(', ', $keys)." and {$last}.", $config);

        foreach ([
            '"config" on that page means this file, the application\'s own `config/plexus.php`',
            'so "Back to config" returns to the application\'s own value',
            'The page changes a value and never turns one off',
            '"Off in config/plexus.php"',
            // The prices' row says where a price is looked for besides the config, and what a null entry does.
            'A price set on the Settings page comes before it, and the catalog Plexus brings after it',
            'an entry of `null` keeps a model unpriced',
            // The provider's key, as the Settings page tells it.
        ] as $words) {
            $this->assertStringContainsString($words, $config);
        }
        $this->assertStringContainsString('whether it has a key', $install);
        $this->assertStringContainsString("offInConfig: 'Off in config/plexus.php'", file_get_contents(__DIR__.'/../../resources/dashboard/src/settings/page.ts'));
    }

    // Fails without: the paragraph of "What a run records" that names the three sources of a price in order.
    public function test_the_prices_part_names_the_three_sources_in_the_order_the_code_reads_them()
    {
        $text = $this->documentation();
        $part = $this->between('## What a run records', "\n## ", 'docs/reference/run-records.md');

        foreach ([
            'looked for by source: a price set on the Settings page (see [Settings](../guides/settings.md)), then `config(\'plexus.prices\')`',
            'then the catalog Plexus brings, `resources/models/anthropic.php`',
            "Anthropic's prices as of the date written at the head of that file, and a release of Plexus updates the file and its date",
            'Within each source the id that answered is looked for before the id that was asked for',
            "so a config entry keyed by the id asked for is taken before the catalog's entry for the id that answered",
            'An entry of `null` in `plexus.prices` keeps a model unpriced, though the catalog lists it.',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
        $this->assertFileExists(__DIR__.'/../../resources/models/anthropic.php');
        // The date the README points to is at the head of the file.
        $this->assertMatchesRegularExpression('/\A<\?php\s+\/\*[^\/]*Taken on \d{4}-\d{2}-\d{2} /', file_get_contents(__DIR__.'/../../resources/models/anthropic.php'));
        $this->assertStringNotContainsString('before each release', $text);

        // What it says is what the code does: the config's entry for the id asked for wins over the catalog's for the id
        // that answered, and a null entry keeps a model the catalog lists unpriced.
        $listed = collect(require __DIR__.'/../../resources/models/anthropic.php')->firstWhere('model', 'claude-haiku-5-5');
        $this->assertNotNull($listed);
        config(['plexus.prices' => ['my-haiku' => ['input' => 9, 'output' => 9]]]);
        $this->assertSame(['input' => 9, 'output' => 9], Prices::find('claude-haiku-5-5', 'my-haiku'));
        config(['plexus.prices' => ['claude-haiku-5-5' => null]]);
        $this->assertNull(Prices::find('claude-haiku-5-5'));
        config(['plexus.prices' => []]);
        $this->assertSame($listed['input'], Prices::find('claude-haiku-5-5')['input']);

        foreach (["The cost comes from `config('plexus.prices')`", "has no entry in `config('plexus.prices')`", "a call with no price in `config('plexus.prices')`"] as $gone) {
            $this->assertStringNotContainsString($gone, $text);
        }
    }

    // Fails without: the sentence of the run records page that says a refused run is stored, though the first migration says it is never stored.
    public function test_the_run_records_page_says_a_refused_run_is_stored_though_the_first_migration_says_otherwise()
    {
        $page = $this->page('docs/reference/run-records.md');
        $this->assertStringContainsString('A refused run is stored when it is refused as a queued run starts, or as a schedule or a trigger asks for it: its row has the status `refused`, and its `failure` names the reason.', $page);
        $this->assertStringContainsString('The comment of the first migration on the column `failure`, which says a refused run is never stored, stays as it was written, because a migration is not edited.', $page);

        // A migration is not edited: the first one still says so, and the later one that stores a refused run says it cannot be edited to say otherwise.
        $migrations = __DIR__.'/../../database/migrations/';
        $this->assertStringContainsString('a refused run is never stored, so it has no row.', file_get_contents($migrations.'2026_11_27_000001_create_plexus_tables.php'));
        $this->assertStringContainsString('which the comment', file_get_contents($migrations.'2026_12_04_000001_add_queued_at_and_request_key_to_plexus_runs.php'));
    }

    // Fails without: the "## Settings" part of the settings page.
    public function test_the_settings_part_names_the_page_its_routes_and_the_sentences_of_its_answers_as_the_code_says_them()
    {
        $dashboard = $this->between('## The dashboard', "\n## ", 'docs/guides/dashboard.md');
        $part = $this->between('## Settings', "\n## ", 'docs/guides/settings.md');

        foreach ([
            '`/settings`', '`/settings/changes`',
            '`GET api/settings`', '`PUT api/settings`', '`POST api/settings/models`', '`PATCH api/settings/models/{model}`',
            '`DELETE api/settings/models/{model}`', '`GET api/settings/changes`',
            SettingsWriting::STALE, SettingsWriting::UNMIGRATED, SettingsWriting::UNSOUND,
            SettingsWriting::turnedOff('max_prompt_bytes'), SettingsWriting::taken('<id>'), SettingsWriting::isDefault('<id>'),
            SettingsWriting::offModel('<id>'), SettingsWriting::notAdded('<id>'),
            SettingsWriting::named('<id>', ['nodes' => [['flow' => 'decide', 'version' => 2, 'node' => 'answer']], 'judges' => ['decide']]),
            'Runs are kept, days must be a whole number above zero.',
            '`2026_12_07_000001_create_plexus_options`',
            '`plexus:options-table`', '`plexus:catalog-table`', '`plexus:waits-table`',
            '`NeuroMomentum\Plexus\Agents\ProviderKeys`', '`NeuroMomentum\Plexus\Agents\EnvironmentKeys`',
            "`config('ai.providers')[\$name]['key']`",
            'only to one whom `configurePlexus` allows',
            'fifty changes to a page',
            '`default_model`',
            'sending it back to Plexus or the config, or making it no default is refused',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
        foreach (SettingsWriting::LABELS as $label) {
            $this->assertStringContainsString("\"{$label}\"", $part);
        }

        // The page's words it quotes are the page's.
        $page = file_get_contents(__DIR__.'/../../resources/dashboard/src/settings/page.ts');
        foreach (['Save the settings', 'Read them again', 'Add a model', 'Turn on', 'The settings are saved.', 'Changes of the settings', 'Leave without saving? Your changes to the settings are not stored.'] as $words) {
            $this->assertStringContainsString("'{$words}'", $page);
            $this->assertStringContainsString("\"{$words}\"", $part);
        }

        // The names it gives are the code's.
        $this->assertTrue(interface_exists(ProviderKeys::class));
        $this->assertInstanceOf(EnvironmentKeys::class, app(ProviderKeys::class));
        $this->assertSame(50, SettingsResource::PER_PAGE);
        $this->assertStringContainsString("'plexus:options-table'", file_get_contents(__DIR__.'/../../src/Support/Options.php'));
        $this->assertStringContainsString("'plexus:catalog-table'", file_get_contents(__DIR__.'/../../src/Engine/ModelCatalog.php'));
        $this->assertStringContainsString("'plexus:waits-table'", file_get_contents(__DIR__.'/../../src/Models/Wait.php'));

        // The overview and the head name the page, and the stores count it under its gate.
        $this->assertStringContainsString('ten sections, Flows, Runs, Schedules, Triggers, Evaluations, Skills, Knowledge, Tools, Components and Settings', $dashboard);
        $this->assertStringContainsString('- **Settings**', $dashboard);
        $this->assertStringContainsString('(`configurePlexus`, see [Settings](settings.md))', $dashboard);
        $this->assertDoesNotMatchRegularExpression('/\b(six|seven) sections/', $this->documentation());
        $this->assertStringNotContainsString('eight sections', $dashboard);
        $this->assertStringContainsString("{ to: '/settings', label: 'Settings' }", file_get_contents(__DIR__.'/../../resources/dashboard/src/App.vue'));
    }

    // Fails without: the guide's part on the page Tools, each word the page's own and each bound of a save the code's
    public function test_the_guide_says_what_the_page_tools_sets_and_what_is_counted(): void
    {
        $src = __DIR__.'/../../resources/dashboard/src/tools/';
        $code = file_get_contents($src.'words.ts').file_get_contents($src.'limits.ts').file_get_contents(__DIR__.'/../../resources/dashboard/src/components/ToolLimits.vue');
        $part = $this->between("### The Tools page\n", "\n### ", 'docs/guides/dashboard.md');
        foreach ([
            'The most calls in one run', 'A call counts as, USD', 'Call it in evaluations', 'The text its step is given instead', 'Save the limits', 'No limit of its own.',
        ] as $words) {
            $this->assertStringContainsString($words, $code, $words);
            $this->assertStringContainsString("\"{$words}\"", $part, $words);
            $this->assertStringContainsString('the save is answered 422 with "'.ToolLimitsWriting::LONG_NAME.'"', $this->page('docs/guides/dashboard.md'));
        }
        $this->assertStringContainsString('"'.ToolLimitsWriting::STALE.'"', $part);
        $this->assertStringContainsString('"'.ToolLimitsWriting::UNMIGRATED.'"', $part);

        $wrong = ToolLimitsWriting::problems(['most_calls' => 0, 'call_usd' => -1, 'evaluated' => false, 'instead' => '', 'stamp' => 'a']);
        $this->assertStringContainsString('from 1 to 1000000,', $wrong['most_calls'][0]);
        $this->assertStringContainsString('from 1 to 1,000,000 or null', $part);
        $this->assertStringContainsString('from 0 to 1000 with at most six decimals', $wrong['call_usd'][0]);
        $this->assertStringContainsString('from 0 to 1000 with at most six decimals', $part);
        $this->assertStringContainsString('at most 20000 characters', $wrong['instead'][0]);
        $this->assertStringContainsString('at most 20,000 characters', $part);

        $calls = $this->between('**The tools a step called.**', "\n", 'docs/guides/dashboard.md');
        foreach (['Tools it called', 'The tool failed. The model was told so and went on.', 'Not called in this evaluation. The step was given this text instead:', 'Not called in this evaluation. The step was given the text set for the tool on the page Tools.'] as $words) {
            $this->assertStringContainsString("'{$words}'", $code, $words);
            $this->assertStringContainsString("\"{$words}\"", $calls, $words);
        }
    }

    // Fails without: the reference on the calls kept, how long a result is kept, the wrapper the SDK's events carry and the way back
    public function test_the_reference_says_what_is_kept_of_a_call_and_how_a_caller_keeps_the_limits(): void
    {
        $part = $this->between('**The calls of tools.**', "\nA step holds", 'docs/reference/run-records.md');
        foreach (array_diff(Schema::getColumnListing('plexus_tool_calls'), ['id', 'created_at']) as $column) {
            $this->assertStringContainsString("`{$column}`", $part, $column);
        }
        $this->assertStringContainsString('cut at '.Lengths::TOOL_RESULT.' characters', $part);

        $extending = $this->between('**The limits over your tools.**', "\nA node type is a class", 'docs/reference/extending.md');
        $this->assertStringContainsString('`'.LimitedTool::class.'`', $extending);
        $this->assertStringContainsString('`inner()`', $extending);
        $this->assertStringContainsString('`LimitedTool::around($name, $tool, forAgent: true)`', $extending);
        $this->assertSame(['name', 'tool', 'forAgent'], array_map(fn ($given) => $given->getName(), (new \ReflectionMethod(LimitedTool::class, 'around'))->getParameters()));

        $this->assertStringContainsString('`plexus_tool_limits` and `plexus_tool_calls` may stay', $this->between('## Going back to 0.7.1', "\n## ", 'docs/reference/installation.md'));
    }

    // Fails without: the guide's sentences on the head's menu, each with the width the stylesheet folds the head under.
    public function test_the_guide_says_the_head_is_one_row_with_a_menu_button_under_its_fold(): void
    {
        $guide = $this->page('docs/guides/dashboard.md');
        $styles = file_get_contents(__DIR__.'/../../resources/dashboard/src/styles.css');
        $this->assertSame(1, preg_match('/^  --breakpoint-head: ([\d.]+)rem;/m', $styles, $head));
        $fold = ((float) $head[1] * 16).' px';

        foreach ([
            "Components and Settings (from {$fold} they stand beside the brand; under {$fold} a \"Menu\" button opens them)",
            "Under {$fold} the head is one row with the brand, that count and the \"Menu\" button.",
            'The button opens the sections under the head, with the count beside Runs, and closes them again.',
            'Escape closes them too while the focus is in the head.',
            "Components, Settings; under {$fold} a \"Menu\" button opens them)",
            "under {$fold} the last row of the open menu",
        ] as $words) {
            $this->assertStringContainsString($words, $guide);
        }

        $this->assertDoesNotMatchRegularExpression('/(head|brand|menu)[^.]*768 px|768 px[^.]*(head|brand|menu)/i', $guide);

        $this->assertStringNotContainsString('three to a row', $guide);
        $this->assertStringNotContainsString('beside the brand at the width of a phone', $guide);
        // Fails without: the guide's word that a table that does not fit is a list of rows.
        $this->assertStringContainsString("The runs, the evaluations, an evaluation's gate, a flow's latest runs and the comparison of two versions are then a list of rows", $guide);
    }

    public function test_the_gates_part_says_case_plexus_changes_the_release_gate_and_reads_the_set()
    {
        $part = $this->between('### Who may open it', '### Where it lives', 'docs/guides/dashboard.md');

        foreach ([
            'A host weighs `casePlexus` as it weighs `overrulePlexusJudge`',
            'One who holds it also reads the set whole',
            'must define `casePlexus`',
            'closed outside `local`',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
    }

    public function test_the_case_set_part_says_what_the_model_keeps_and_the_history_holds_as_the_code_does()
    {
        $part = $this->between('### The case set', '### The checks', 'docs/guides/evaluating.md');

        foreach ([
            '`InvalidCases`', 'from any code that saves the model', "`update(['cases' => ...])`",
            'a write of `cases_hash` alone', 'neither corrected nor recorded',
            '`plexus_case_changes`', 'the whole set before and after', 'and their hashes',
            'in one transaction', 'php artisan plexus:cases decide --out=flows/decide.cases.json',
            'This flow has no cases.', 'Give either a file to store or --out to write, not both.',
            'stores the same set with the same hash', 'a git copy',
            'no longer reads here', 'registering the checks again',
            'A try writes nothing', 'a passed mark stays when the set changes',
            "(the flow's box and the cases' page say the check's sentence)",
            "Version 1's passing evaluation was made on an earlier set.",
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
    }

    public function test_the_console_row_of_plexus_cases_names_its_out_option_and_what_it_prints()
    {
        $row = collect(explode("\n", $this->between('## The console', "\n## ", 'docs/reference/console.md')))
            ->first(fn (string $line) => str_starts_with($line, '| `php artisan plexus:cases'));

        $this->assertNotNull($row);
        $this->assertStringContainsString('`php artisan plexus:cases <flow> [file] [--out=<file>]`', $row);
        $this->assertStringContainsString('`<slug>: <n> cases written to <path>, <hash>`', $row);
        $this->assertStringContainsString('Give either a file to store or --out to write, not both.', $row);
        $this->assertStringContainsString('`This flow has no cases.` and fails', $row);
    }

    public function test_the_out_option_writes_the_stored_set_as_the_command_reads_it_and_stores_it_back_alike()
    {
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        Flow::query()->create(['slug' => 'decide', 'name' => 'Decide']);
        $this->app->make(Plexus::class)->cases('decide', $set);
        $hash = Flow::bySlug('decide')->cases_hash;
        $path = sys_get_temp_dir().'/plexus-readme-out-'.uniqid().'.json';

        // The file goes whatever an assertion says.
        try {
            $this->assertSame(0, Artisan::call('plexus:cases', ['flow' => 'decide', '--out' => $path]));
            $this->assertSame("decide: 4 cases written to {$path}, {$hash}\n", Artisan::output());
            $this->assertStringEndsWith("}\n", file_get_contents($path));

            Flow::query()->create(['slug' => 'again', 'name' => 'Again']);
            $this->assertSame(0, Artisan::call('plexus:cases', ['flow' => 'again', 'file' => $path]));
            $this->assertSame($hash, Flow::bySlug('again')->cases_hash);

            $this->assertSame(1, Artisan::call('plexus:cases', ['flow' => 'decide', 'file' => $path, '--out' => $path]));
            $this->assertStringContainsString('Give either a file to store or --out to write, not both.', Artisan::output());
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_the_fences_part_says_a_refused_run_on_a_thread_leaves_one_entry_and_a_one_off_run_leaves_nothing()
    {
        $part = $this->between('### A refused run', '### Asking before a run', 'docs/guides/fences.md');

        foreach ([
            'stores no run',
            'on a thread it stores one entry',
            'kind `refused`',
            'what was asked and the words of the flow\'s refusal',
            '`reason`, `period`, `caller` and `tag`',
            'What was asked is kept up to 4,000 characters, and a longer text is cut to them, with its full length in characters noted in the entry\'s data as `asked_cut`',
            'a text of 4,000 characters or fewer is kept whole and has no `asked_cut`',
            'A run asked for with no thread leaves nothing at all',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
        $this->assertStringNotContainsString('stores no row, in `plexus_runs` or anywhere else', $part);
    }

    public function test_the_entries_sample_adds_an_entry_reads_the_record_and_makes_messages_of_it()
    {
        Flow::create(['slug' => 'assistant', 'name' => 'Assistant']);

        eval($this->sample('thread-entries'));

        $this->assertSame(['ready'], array_column(History::record($thread), 'kind'));
        $this->assertSame(['order' => 'A-1042'], History::record($thread)[0]['data']);
        $this->assertSame(1, ThreadEntry::count());

        $builder = $this->app->make(Registry::class)->resolveHistory('with_entries');
        $this->assertSame(
            [['role' => 'assistant', 'text' => 'Your order is ready.']],
            $builder($thread, new RunContext([])),
        );
        // The default builder is the messages alone: the entry is never sent by the package.
        $this->assertSame([], History::thread($thread));

        try {
            $this->app->make(Plexus::class)->entry($thread, 'run');
            $this->fail('A reserved kind is refused.');
        } catch (\InvalidArgumentException $error) {
            $this->assertSame('The kind "run" is the package\'s own: give the entry another.', $error->getMessage());
        }
    }

    public function test_the_extending_part_says_what_an_entry_is_and_what_the_record_gives()
    {
        $part = $this->between('### A thread\'s entries and its record', '### Tools Plexus gives', 'docs/reference/extending.md');

        foreach ([
            '`Plexus::entry($thread, $kind, $asked, $answered, $data)`',
            '1 to 32 characters of `a-z`, `0-9`, `_` and `-`',
            '`refused` and `run` are the package\'s own',
            'throws `\InvalidArgumentException`',
            '`plexus_thread_entries`',
            '`History::record($thread)`',
            'no clock is read',
            '`after_run_id`',
            '`{kind: \'run\', run_id, status, asked, answered, at}`',
            '`{kind, asked, answered, data, at}`',
            'The text of an entry is yours to keep free of what must not be shown',
            'The default `thread` history is unchanged',
            'is never sent to a model by the package',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
    }

    public function test_the_housekeeping_part_says_prune_deletes_entries_by_the_retention_and_what_an_empty_thread_is()
    {
        $part = $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md');

        foreach ([
            'Deleted N entry(ies).',
            'the entries of a thread older than `retention_days`',
            'the threads older than that which hold no run, no message and no entry',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }

        $this->artisan('plexus:prune')->expectsOutput('Deleted 0 entry(ies).')->assertExitCode(0);
    }

    // Fails without: the paragraph of the kept firings in housekeeping.md
    public function test_the_housekeeping_part_says_prune_deletes_the_kept_firings_by_the_retention_and_quotes_its_lines()
    {
        $part = $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md');
        $leftOut = 'Left out the kept firings until the migrations are run.';

        foreach (['prune deletes the kept firings older than `retention_days`', '`Deleted N kept firings.`', "`{$leftOut}`"] as $words) {
            $this->assertStringContainsString($words, $part);
        }

        // Both lines are the command's own.
        $this->assertStringContainsString("'{$leftOut}'", file_get_contents(__DIR__.'/../../src/Console/Prune.php'));
        $this->artisan('plexus:prune')->expectsOutput('Deleted 0 kept firings.')->assertExitCode(0);
    }

    public function test_the_dashboard_page_says_the_flows_sign_in_the_words_the_card_uses()
    {
        // Fails without: the sentence of the sign in the Flows item of docs/guides/dashboard.md, and the two sentences on what places a run in the window and what is not counted.
        $flows = $this->between('- **Flows** lists', "\n- **Runs** lists", 'docs/guides/dashboard.md');

        $this->assertStringContainsString('by their start (when their play began, or when they were asked for if it never began)', $flows);
        $this->assertStringContainsString("A webhook's refusal at asking is not stored, so it is not counted", $flows);

        $this->assertStringContainsString('("Since 2 Dec 2026, 3 runs asked for by a schedule, a webhook, a record, an event, a flow\'s end, a call from a flow, a mail or an outside agent did not end well.")', $flows);
        $this->assertStringContainsString('"Show these runs"', $flows);
        $this->assertStringContainsString('`unattended_unwell`', $flows);
        $this->assertStringContainsString('`unattended_since`', $flows);
        $this->assertStringContainsString('asked for by a schedule, a webhook, a record, an event, a flow\'s end, a call from a flow, a mail or an outside agent did not end well.', file_get_contents(__DIR__.'/../../resources/dashboard/src/format.ts'));
    }

    public function test_the_dashboard_page_names_the_runs_filters_by_who_triggered_a_run_as_the_runs_page_writes_them()
    {
        // Fails without: the last option's label in the Runs item of docs/guides/dashboard.md, and the line of a list narrowed to a chain.
        $runs = $this->between('- **Runs** lists', 'A run\'s page shows what was asked', 'docs/guides/dashboard.md');
        $page = file_get_contents(__DIR__.'/../../resources/dashboard/src/pages/Runs.vue');

        $this->assertStringContainsString('"schedule, webhook, record, event, flow, subflow, mail or mcp"', $runs);
        $this->assertStringContainsString('<option value="unattended">schedule, webhook, record, event, flow, subflow, mail or mcp</option>', $page);

        // The line of a list narrowed to one chain, as the page writes it.
        $this->assertStringContainsString('Runs of the chain that run ${id} began.', $page);
        $this->assertStringContainsString('"Runs of the chain that run 12 began."', $runs);
    }

    public function test_the_housekeeping_part_says_prune_counts_the_marks_it_changed_and_deletes_a_message_whose_run_is_gone()
    {
        $part = $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md');

        foreach ([
            '`Changed the mark of N version(s).` (printed also with 0, on a prune that deletes, that is with `retention_days` set:',
            'cannot use the `run_id` index, which a host with millions of messages may notice',
            'which has no run or whose `run_id` names a run that no longer exists',
            'counted in the same line',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }

        // The line is the one the code writes, and it is written after the retention is read, so a null one never prints it.
        $code = file_get_contents(__DIR__.'/../../src/Console/Prune.php');
        $this->assertStringContainsString('"Changed the mark of {$changed} version(s)."', $code);
        $none = strpos($code, "if (\$line === null) {\n            return self::SUCCESS;");
        $marks = strpos($code, '$this->settleMarks($line');
        $this->assertNotFalse($none, 'prune returns when retention keeps everything');
        $this->assertNotFalse($marks, 'prune settles the marks under the retention line');
        $this->assertLessThan($marks, $none);

        $this->artisan('plexus:prune')->expectsOutput('Changed the mark of 0 version(s).')->assertExitCode(0);

        config(['plexus.retention_days' => null]);
        $this->artisan('plexus:prune')->doesntExpectOutput('Changed the mark of 0 version(s).')->assertExitCode(0);
    }

    public function test_the_dashboard_part_says_how_a_flows_conversations_are_read()
    {
        $part = $this->between('## The dashboard', "\n## ", 'docs/guides/dashboard.md');

        foreach ([
            '"Its conversations"',
            '"All conversations"',
            '`/flows/{slug}/conversations`',
            '`/conversations/{id}`',
            '`GET api/flows/{slug}/threads`',
            '`GET api/threads/{id}`',
            '"Only those with a refused turn"',
            '`?key=&refused=1&from=&to=&page=`',
            '"Older conversations"',
            '"Earlier turns"',
            '"Added by the application: no model was called."',
            '"Its runs"',
            'Turns older than 30 days are removed by the housekeeping.',
            '"Run 2 of 4 in the conversation user-42"',
        ] as $words) {
            $this->assertStringContainsString($words, $part);
        }
        $this->assertStringNotContainsString('"Turn 2 of 3 of its thread"', $this->documentation());
        // A run's page leads to the runs of its thread for every run on one, a run alone on it too.
        $this->assertStringContainsString('A run\'s page leads to the runs of its thread ("The runs of this thread") for every run on a thread, a run alone on it too,', $part);
        $this->assertStringNotContainsString('("The runs of this thread") when its thread holds more than one run', $this->documentation());
    }

    public function test_the_documentation_says_the_package_leaves_the_token_address_out_of_telescope_and_debugbar_itself()
    {
        $sentence = 'Where Laravel Telescope or Debugbar is installed, the package itself leaves the address of `POST …/hook-tokens` out of both';

        // Said twice: once on the webhooks page and once on the dashboard's page, under a webhook's tokens.
        foreach (['docs/guides/webhooks.md', 'docs/guides/dashboard.md'] as $file) {
            $page = $this->page($file);
            $this->assertSame(1, substr_count($page, $sentence), $file);
            $this->assertStringContainsString('`telescope.ignore_paths`', $page, $file);
            $this->assertStringContainsString('`debugbar.except`', $page, $file);
            // A host's own logging middleware stays the host's to configure.
            $this->assertStringContainsString('logging middleware of your own that writes bodies is yours to set', $page, $file);
            // A host that sets telescope.only_paths makes Telescope skip ignore_paths: it keeps the path out of only_paths itself.
            $this->assertSame(1, substr_count($page, 'a host that sets `telescope.only_paths` makes Telescope skip `ignore_paths`, so it must keep the dashboard\'s path out of `only_paths` itself'), $file);
        }
        // No page gives a call that would reach into a host's own answers.
        $this->assertStringNotContainsString('hideResponseParameters', $this->documentation());
    }

    public function test_the_documentation_says_the_run_now_dialog_sends_one_key_for_its_opening_and_says_when_its_press_was_asked_for()
    {
        $dashboard = $this->page('docs/guides/dashboard.md');

        $this->assertStringContainsString('`No answer came. Pressing again asks for no second run: it is told of the first one, if it was asked for.`', $dashboard);
        $this->assertStringContainsString('`This run was already asked for: run N.`', $dashboard);
        $this->assertStringContainsString('`This run was already asked for: run N, which did not start. Open the dialog again to ask anew.`', $dashboard);
        // The key is kept out of the package's own log lines; a recorder of request headers is the host's to set.
        $this->assertStringContainsString('kept in no address, storage, event or log line the package writes', $dashboard);
        $this->assertStringContainsString('request headers on `POST …/runs`', $dashboard);
        $this->assertStringContainsString('Each opening of the dialog makes one key', $dashboard);
        $this->assertStringContainsString('`200 {run, status}` with the first press\'s run', $dashboard);
        $this->assertStringNotContainsString('Look at the flow\'s runs before pressing again', $this->documentation());
        $this->assertStringNotContainsString('A press carries no key of its own', $this->documentation());
    }

    public function test_the_anchor_of_a_heading_is_githubs()
    {
        // Fails without: DocumentationTest::anchor(), which the link test uses to match `#heading` links.
        $this->assertSame('fixed-and-ended_at', self::anchor('`fixed` and `ended_at`'));
        $this->assertSame('how-it-sits-beside-laravelai', self::anchor('How it sits beside `laravel/ai`'));
        $this->assertSame('who-may-open-it', self::anchor('Who may open it'));
    }

    public function test_a_link_to_the_second_of_two_like_headings_needs_its_suffix()
    {
        // Fails without: slugs(), which counts a repeated heading so that the second is `running-1`.
        $markdown = "# Page\n\n## Running\n\ntext\n\n```\n## Not a heading\n```\n\n## Running\n";

        $this->assertSame(['page', 'running', 'running-1'], $this->slugs($markdown));
    }

    public function test_every_relative_link_in_the_documentation_names_a_file_and_a_heading_that_exist()
    {
        // Fails without: the check itself; a link to a moved or renamed page or heading would pass unseen.
        $broken = [];
        foreach ($this->documentationFiles() as $file) {
            foreach ($this->linkTargets($this->page($file)) as $target) {
                if (preg_match('/^(https?:|mailto:)/', $target)) {
                    continue;
                }
                [$path, $fragment] = array_pad(explode('#', $target, 2), 2, null);
                $other = $path === '' ? $file : $this->resolve($file, $path);

                if (! is_file(__DIR__.'/../../'.$other)) {
                    $broken[] = "{$file}: {$target} (no file {$other})";
                } elseif ($fragment !== null && $fragment !== '' && str_ends_with($other, '.md') && ! in_array($fragment, $this->slugs($this->page($other)), true)) {
                    $broken[] = "{$file}: {$target} (no heading {$fragment} in {$other})";
                }
            }
        }

        $this->assertSame([], $broken);
    }

    public function test_a_sample_name_used_twice_in_the_documentation_fails_and_names_both_files()
    {
        // Fails without: markedIn() refusing a repeated name, so sample() never runs a block other than the one a reader sees.
        $block = fn (string $name) => "<!-- sample: {$name} -->\n```php\n<?php\n```\n";

        $this->assertSame(['a', 'b'], array_keys($this->markedIn('sample', ['one.md' => $block('a'), 'two.md' => $block('b')])));

        try {
            $this->markedIn('sample', ['one.md' => $block('a'), 'two.md' => $block('a')]);
            $this->fail('A repeated sample name was accepted.');
        } catch (AssertionFailedError $failure) {
            $this->assertStringContainsString('one.md', $failure->getMessage());
            $this->assertStringContainsString('two.md', $failure->getMessage());
        }
    }

    public function test_the_index_counts_only_real_links_to_the_exact_file()
    {
        // Fails without: indexed(), which reads link targets as the link test does; a substring match let prose, fences and `x.md.old` pass.
        $index = "Prose (guides/x.md) is not a link.\n\n```\n[f](guides/f.md)\n```\n\n[a](./guides/a.md) [b](guides/b.md#top) [o](guides/x.md.old) [u](https://example.com/guides/u.md)\n";

        $this->assertSame(['docs/guides/a.md', 'docs/guides/b.md', 'docs/guides/x.md.old'], $this->indexed($index));
    }

    public function test_every_documentation_page_is_in_the_index()
    {
        // Fails without: docs/README.md linking each page, so a new page is found from the index.
        $index = $this->page('docs/README.md');
        $linked = $this->indexed($index);
        $missing = [];
        foreach ($this->documentationFiles() as $file) {
            if (str_starts_with($file, 'docs/') && $file !== 'docs/README.md' && ! in_array($file, $linked, true)) {
                $missing[] = $file;
            }
        }

        $this->assertSame([], $missing);
        foreach (['## Start', '## Guides', '## Reference'] as $heading) {
            $this->assertStringContainsString("\n{$heading}\n", $index);
        }
    }

    public function test_the_front_page_has_no_status_wall()
    {
        // Fails without: the front page as mockup P1, with Status dissolved into the pages and the changelog.
        $readme = $this->page('README.md');

        $this->assertStringNotContainsString("\n## Status\n", $readme);
        $this->assertLessThan(250, substr_count($readme, "\n") + 1);
        $at = 0;
        foreach (['## What it does', '## What it does not do yet', '## Do you need it?', '## Requirements', '## Installation', '## Quick start', '## Documentation', '## Contributing, security and changes', '## License'] as $heading) {
            $found = strpos($readme, "\n{$heading}\n", $at);
            $this->assertNotFalse($found, "The front page has no {$heading} after the one before it.");
            $at = $found + 1;
        }
    }

    public function test_the_front_page_points_at_the_roadmap()
    {
        // Fails without: the clause of ROADMAP.md in "Contributing, security and changes" of README.md, the one line the front page adds to mockup P1.
        $this->assertStringContainsString(
            "- [CHANGELOG.md](CHANGELOG.md): what changed in each version.\n- [ROADMAP.md](ROADMAP.md): what comes next.",
            $this->between('## Contributing, security and changes', '## License'),
        );

        // Fails without: ROADMAP.md among the files of the documentation, so that its links are checked as every page's are.
        $this->assertContains('ROADMAP.md', $this->documentationFiles());

        // Fails without: a version under each of the roadmap's first two parts, and the milestones' address for a reader to follow.
        $this->assertMatchesRegularExpression('/^### v\d+\.\d+\.\d+: /m', $this->between('## v0.7: ', '## v0.8: ', 'ROADMAP.md'));
        $this->assertMatchesRegularExpression('/^### v\d+\.\d+\.\d+: /m', $this->between('## v0.8: ', '## Later', 'ROADMAP.md'));
        $this->assertStringContainsString('https://github.com/neuromomentum-ai/plexus/milestones', $this->page('ROADMAP.md'));

        // Fails without: the copy the suite on Laravel 12 runs in taking ROADMAP.md, where the link test would find no such file.
        $this->assertMatchesRegularExpression('/cp -r [^\n]*\bROADMAP\.md\b/', $this->page('Makefile'));
    }

    /**
     * composer.json promises PHP 8.3, and every PHP target but `make test-php83` runs the PHP 8.4 image.
     *
     * Fails without: the target, the `php83` service built on PHP 8.3, the image's default left at 8.4, a copy that
     * takes neither vendor/ nor composer.lock, the row.
     */
    public function test_make_test_php83_plays_the_suite_on_the_oldest_php_the_package_allows()
    {
        $root = __DIR__.'/../..';
        $makefile = file_get_contents($root.'/Makefile');
        $compose = file_get_contents($root.'/docker-compose.yml');

        // The oldest PHP composer.json allows is the PHP the service is built on; a service that names none gets 8.4.
        $this->assertSame('^8.3', json_decode(file_get_contents($root.'/composer.json'), true)['require']['php']);
        $this->assertStringStartsWith("ARG PHP_VERSION=8.4\nFROM php:\${PHP_VERSION}-cli\n", file_get_contents($root.'/.docker/php/Dockerfile'));
        $this->assertMatchesRegularExpression('/^  php83:\n    build:\n      context: \.docker\/php\n      args:\n        PHP_VERSION: "8\.3"\n/m', $compose);
        $this->assertSame(1, substr_count($compose, 'PHP_VERSION: "'));

        // The target runs in that service and in the copy, and stops with a sentence if the service's PHP is not 8.3.
        $this->assertMatchesRegularExpression('/^\.PHONY: .*\btest-php83\b/m', $makefile);
        $this->assertMatchesRegularExpression('/^test-php83:\n\tdocker compose run --rm php83 .*\$\(call copy,php83\)/m', $makefile);
        $this->assertStringContainsString('PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80400', $makefile);
        $this->assertStringContainsString('The php83 service is not PHP 8.3', $makefile);

        // The copy holds neither vendor/ nor composer.lock, so an install in it leaves both as they are.
        $this->assertSame(1, preg_match('/^copy = (?:.*\\\\\n)*.*$/m', $makefile, $copy));
        $this->assertStringContainsString('cp -r composer.json ', $copy[0]);
        $this->assertDoesNotMatchRegularExpression('/\b(?:vendor|composer\.lock)\b/', $copy[0]);

        $this->assertStringContainsString('| `make test-php83` | Runs the suite on PHP 8.3, the oldest PHP `composer.json` allows, with the newest Laravel it allows there (Laravel 13 today), in the `php83` service (the same Dockerfile, built on `php:8.3-cli`) and in a copy inside the container, leaving `vendor/`, `composer.lock` and the PHP 8.4 image of every other target as they are. Run it before you send a change to the PHP code: nothing else runs PHP 8.3 before the CI does. |', $this->between('## Development', '## Installing from a checkout', 'CONTRIBUTING.md'));
        $this->assertStringContainsString('Before you send it, run `make test`, `make lint` and `make quality`, run `make test-php83` when the PHP code changed, and run `make ui-check` when the dashboard changed', $this->page('CONTRIBUTING.md'));
    }

    public function test_the_badges_name_the_package_the_workflow_and_the_repository()
    {
        // Fails without: the six badges at the head of the front page, each pointing at the package, the workflow or the repository's public address.
        $readme = $this->page('README.md');
        $head = substr($readme, 0, (int) strpos($readme, "\n## "));
        $repository = PackageFilesTest::REPOSITORY;
        $packagist = 'https://packagist.org/packages/neuromomentum/plexus';

        foreach ([
            ['https://img.shields.io/packagist/v/neuromomentum/plexus', $packagist],
            ['https://img.shields.io/packagist/dt/neuromomentum/plexus', $packagist],
            [$repository.'/actions/workflows/tests.yml/badge.svg', $repository.'/actions/workflows/tests.yml'],
            ['https://img.shields.io/packagist/dependency-v/neuromomentum/plexus/php', $packagist],
            ['https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20', 'https://laravel.com'],
            ['https://img.shields.io/packagist/l/neuromomentum/plexus', 'LICENSE'],
        ] as [$image, $link]) {
            $this->assertMatchesRegularExpression('/\[!\[[^\]]+\]\('.preg_quote($image, '/').'\)\]\('.preg_quote($link, '/').'\)/', $head, "No badge {$image} linking {$link}.");
        }
        $this->assertSame(6, substr_count($head, '[!['));
        $this->assertFileExists(__DIR__.'/../../.github/workflows/tests.yml');
        $this->assertSame($repository, json_decode(file_get_contents(__DIR__.'/../../composer.json'), true)['support']['source']);
    }

    public function test_every_command_the_quick_start_runs_exists()
    {
        // Fails without: the front page's install and quick start naming only commands that are registered (a renamed one would leave them wrong).
        $this->assertSame('bash', $this->markedIn('sample', ['README.md' => $this->page('README.md')])['quick-start'][0] ?? null);
        preg_match_all('/```bash\n(.*?)```/s', $this->between('## Installation', "\n## Documentation"), $blocks);
        preg_match_all('/^php artisan ([a-z:-]+)/m', implode("\n", $blocks[1]), $found);

        $this->assertContains('plexus:install', $found[1]);
        $this->assertContains('migrate', $found[1]);
        $this->assertContains('plexus:run', $found[1]);
        $registered = array_keys(Artisan::all());
        foreach ($found[1] as $name) {
            $this->assertContains($name, $registered, "php artisan {$name} is not a registered command.");
        }
    }

    public function test_the_install_steps_are_the_same_wherever_they_are_given()
    {
        // Fails without: the three steps on the installation page, which held only the install from a checkout.
        $steps = "```bash\ncomposer require neuromomentum/plexus\nphp artisan plexus:install\nphp artisan migrate\n```";

        $this->assertStringContainsString($steps, $this->between('## Installation', "\n## "));
        $this->assertStringContainsString($steps, $this->page('docs/reference/installation.md'));
        $this->assertStringContainsString($steps, $this->page('docs/getting-started.md'));
        $this->assertStringNotContainsString('The package is not published on Packagist yet', $this->page('docs/reference/installation.md'));

        // Fails without: the install from a checkout running plexus:install, the one command that copies the dashboard's files.
        $checkout = $this->between('## Installing from a checkout', "\n## ", 'CONTRIBUTING.md');
        $this->assertStringContainsString("composer require neuromomentum/plexus:@dev\nphp artisan plexus:install\nphp artisan migrate\n", $checkout);
        $this->assertStringNotContainsString('vendor:publish', $checkout);
    }

    public function test_the_gate_samples_open_the_dashboard_to_the_one_they_name()
    {
        // Fails without: the samples defining the gates they name for the one address they name, and for no one else, outside `local`.
        // Fails without: the samples letting everyone in, a guest included, in `local`, so a fresh application with no sign-in can open the dashboard.
        $person = fn (?string $email) => $email === null ? null : (new User)->forceFill(['email' => $email]);
        $environment = $this->app['env'];

        try {
            foreach (['quick-start-gate' => ['viewPlexus'], 'getting-started-gates' => ['viewPlexus', 'runPlexus', 'editPlexus']] as $sample => $gates) {
                eval($this->sample($sample));
                foreach ($gates as $gate) {
                    $this->app['env'] = 'production';
                    $this->assertTrue(Gate::forUser($person('you@example.com'))->allows($gate), "{$sample}: {$gate}");
                    $this->assertFalse(Gate::forUser($person('someone@example.com'))->allows($gate), "{$sample}: {$gate}");
                    $this->assertFalse(Gate::forUser($person(null))->allows($gate), "{$sample}: {$gate}");

                    $this->app['env'] = 'local';
                    $this->assertTrue(Gate::forUser($person(null))->allows($gate), "{$sample}: {$gate} in local, a guest");
                    $this->assertTrue(Gate::forUser($person('someone@example.com'))->allows($gate), "{$sample}: {$gate} in local");
                }
            }
        } finally {
            $this->app['env'] = $environment;
        }

        // Fails without: the pages saying that a defined gate decides in every environment, and what the `local` part is for.
        foreach (['README.md' => $this->between('## Quick start', "\n## Documentation"), 'docs/getting-started.md' => $this->page('docs/getting-started.md')] as $file => $text) {
            $this->assertStringContainsString('A gate you define decides in every environment, `local` included', $text, $file);
        }
    }

    public function test_the_quick_start_and_getting_started_run_the_same_commands()
    {
        // Fails without: Getting started taking the quick start's own commands, so that the two pages cannot drift apart.
        $samples = $this->marked('sample');
        // Getting started brings the flow in at its step 3 and runs it at its step 4, so the quick start's lines are in
        // its two blocks together. The one command for every example is named there in a sentence.
        $this->assertSame('bash', $samples['getting-started'][0] ?? null);
        $this->assertSame('bash', $samples['getting-started-run'][0] ?? null);
        $slow = array_map('trim', explode("\n", $samples['getting-started'][1]."\n".$samples['getting-started-run'][1]));

        foreach (explode("\n", $samples['quick-start'][1]) as $line) {
            if (trim($line) !== '' && ! str_starts_with(trim($line), '#') && trim($line) !== 'php artisan plexus:examples') {
                $this->assertContains(trim($line), $slow, "The quick start's line {$line} is not in Getting started.");
            }
        }
        foreach ([
            'README.md' => [$this->between('## Installation', "\n## Documentation"), ['plexus:install', 'plexus:examples', 'plexus:run hello --input="Hi"']],
            'docs/getting-started.md' => [$this->page('docs/getting-started.md'), ['examples/hello.json', 'plexus:install', 'plexus:activate hello 1', 'plexus:run hello --input="Hi"', 'plexus:examples']],
        ] as $file => [$text, $names]) {
            foreach ($names as $named) {
                $this->assertStringContainsString($named, $text, "{$file} does not name {$named}.");
            }
        }
    }

    public function test_getting_started_says_run_now_needs_a_worker_and_quotes_the_refusal_on_sync()
    {
        // Fails without: Getting started quoting RunNow's own refusal on a queue that plays inside the request, where it once said sync would do.
        $page = $this->page('docs/getting-started.md');
        $sentence = "Nothing can be run from here: this host's queue would play the run inside the request.";

        $this->assertStringContainsString('"'.$sentence.'"', file_get_contents(__DIR__.'/../../src/Dashboard/RunNow.php'));
        $this->assertStringContainsString('"'.$sentence.'"', $page);
        $this->assertStringContainsString('php artisan queue:work', $page);
        $this->assertStringContainsString('`plexus:run` needs no worker', $page);
        foreach (['README.md', 'docs/getting-started.md'] as $file) {
            $this->assertStringNotContainsString('QUEUE_CONNECTION=sync', $this->page($file), $file);
        }
    }

    public function test_the_canvas_debts_words_are_in_their_pages_and_in_the_code()
    {
        // Fails without: the pages saying how the keys act on a non-Latin layout, what a key says while the node types are not there, the 409 of a draft that cannot be made, and the panel's unchecked reading, each as the code says it.
        $building = $this->page('docs/guides/building-a-flow.md');
        $dashboard = $this->page('docs/guides/dashboard.md');
        $src = __DIR__.'/../../resources/dashboard/src/graph/';

        $words = [
            [$building, $src.'editWords.ts', 'The node types are still being read: try again in a moment.'],
            [$building, $src.'editWords.ts', 'The node types could not be read, so nothing can be edited here.'],
            [$building, $src.'panelWords.ts', 'May be out of date: your edits could not be checked.'],
        ];
        foreach ($words as [$page, $code, $sentence]) {
            $this->assertStringContainsString("'{$sentence}'", file_get_contents($code), $sentence);
            $this->assertStringContainsString('"'.$sentence.'"', $page, $sentence);
        }

        $keys = file_get_contents($src.'keys.ts');
        $this->assertStringContainsString('!/\\p{Script=Latin}/u.test(event.key)', $keys);
        $this->assertStringContainsString('Cyrillic', $building);
        $this->assertStringContainsString('AZERTY', $building);

        $exception = file_get_contents(__DIR__.'/../../src/Exceptions/CannotBeDrafted.php');
        $this->assertStringContainsString('"No draft can be made of version {$number} as it is stored: "', $exception);
        $this->assertStringContainsString('"No draft can be made of version N as it is stored: "', $dashboard);
        $this->assertStringContainsString('CannotBeDrafted', $dashboard);
        $this->assertStringContainsString('InvalidGraph', $dashboard);
        $this->assertStringContainsString('CannotBeDrafted', file_get_contents(__DIR__.'/../../src/Models/Version.php'));
    }

    public function test_getting_started_quotes_the_output_the_example_gives()
    {
        // Fails without: the page quoting the example's own fixed text, and its PHP getting it, so a reader sees what really comes back.
        $file = __DIR__.'/../../examples/hello.json';
        $text = collect(json_decode(file_get_contents($file), true)['version']['graph']['nodes'])->firstWhere('type', 'output')['config']['text'];

        $this->assertSame('Hello from Plexus.', $text);
        $this->assertStringContainsString("```text\n{$text}\n```", $this->page('docs/getting-started.md'));
        $this->assertStringContainsString("prints `{$text}`", $this->between('## Quick start', "\n## "));
        $this->assertStringContainsString("// '{$text}'", $this->sample('getting-started-from-code'));

        $this->artisan('plexus:import', ['file' => $file])->assertExitCode(0);
        $this->artisan('plexus:activate', ['flow' => 'hello', 'version' => 1])->assertExitCode(0);
        eval($this->sample('getting-started-from-code'));

        $this->assertSame('done', $run->status);
        $this->assertSame($text, $run->output['text']);
    }

    public function test_the_front_page_links_every_page_of_the_index()
    {
        // Fails without: the front page's Documentation linking each page docs/README.md lists, in the index's three groups.
        $part = $this->between('## Documentation', "\n## ");
        $linked = [];
        foreach ($this->linkTargets($part) as $target) {
            $path = explode('#', $target, 2)[0];
            if ($path !== '' && ! preg_match('/^(https?:|mailto:)/', $path)) {
                $linked[] = $this->resolve('README.md', $path);
            }
        }
        $indexed = $this->indexed($this->page('docs/README.md'));

        $this->assertNotEmpty($indexed);
        // The index's own link back to the front page is not a page the front page must list.
        $this->assertSame([], array_values(array_diff($indexed, $linked, ['README.md'])));
        $this->assertContains('docs/README.md', $linked);
    }

    public function test_the_front_page_lists_the_documentation_in_three_columns_of_names()
    {
        // Fails without: the Documentation part as mockup P1 draws it: Start, Guides and Reference as three columns that hold the pages' names alone, with the index named for what each page describes (README.md)
        $part = $this->between('## Documentation', "\n## ");
        $columns = [
            'Start' => ['Why Plexus' => 'docs/why-plexus.md', 'Getting started' => 'docs/getting-started.md', 'The ideas' => 'docs/the-ideas.md', 'A worked example' => 'docs/a-worked-example.md'],
            'Guides' => [
                'The dashboard' => 'docs/guides/dashboard.md', 'Building a flow' => 'docs/guides/building-a-flow.md', 'Evaluating a flow' => 'docs/guides/evaluating.md',
                'Running in the background' => 'docs/guides/background-runs.md', 'Waiting' => 'docs/guides/waiting.md', 'Schedules' => 'docs/guides/schedules.md', 'Webhooks' => 'docs/guides/webhooks.md', 'Triggers' => 'docs/guides/triggers.md', 'Outside agents' => 'docs/guides/outside-agents.md',
                'Skills' => 'docs/guides/skills.md', 'Tools' => 'docs/guides/tools.md', 'Knowledge' => 'docs/guides/knowledge.md', 'Fences' => 'docs/guides/fences.md', 'Settings' => 'docs/guides/settings.md',
            ],
            'Reference' => [
                'Node types' => 'docs/reference/node-types.md', 'The flow file format' => 'docs/reference/flow-file.md', 'Extending' => 'docs/reference/extending.md',
                'The console' => 'docs/reference/console.md', 'What a run records' => 'docs/reference/run-records.md', 'Housekeeping' => 'docs/reference/housekeeping.md',
                'Installation' => 'docs/reference/installation.md', 'Configuration' => 'docs/reference/configuration.md', 'Beside `laravel/ai`' => 'docs/reference/beside-laravel-ai.md',
            ],
        ];

        // One row, so that the code host shades none of it; each cell leads with its group's name in bold.
        $this->assertSame(1, substr_count($part, '<tr>'));
        $this->assertStringNotContainsString('<th', $part);
        $cells = explode('<td valign="top">', $part);
        $this->assertCount(4, $cells);
        foreach (array_keys($columns) as $at => $group) {
            $lines = [];
            foreach ($columns[$group] as $name => $path) {
                // A name never breaks in two lines, which would read as two pages: on a narrow screen the table scrolls inside its own box instead.
                $lines[] = '['.str_replace(' ', '&nbsp;', $name)."]({$path})";
            }
            // A blank line after the cell's tag is what lets what follows be read as markdown; <br> ends each line but the last.
            $this->assertStringStartsWith("\n\n**{$group}**\n\n".implode("<br>\n", $lines)."\n\n</td>\n", $cells[$at + 1]);
        }
        $this->assertStringContainsString('The [documentation index](docs/README.md) says what each page covers.', $part);
        $this->assertStringNotContainsString("\n- [", $part);
    }

    public function test_every_picture_in_the_documentation_says_what_it_shows()
    {
        // Fails without: alt text on each image, which a reader who cannot see it is given instead, pictures kept small, and
        // every picture of docs/images shown on a page.
        $pictures = 0;
        $shown = [];
        foreach ($this->documentationFiles() as $file) {
            preg_match_all('/!\[([^\]]*)\]\(([^)\s]+)\)/', preg_replace('/^```.*?^```/ms', '', $this->page($file)), $found, PREG_SET_ORDER);
            foreach ($found as [, $alt, $target]) {
                $this->assertNotSame('', trim($alt), "{$file}: {$target} has no alt text.");
                if (str_contains($target, 'images/')) {
                    $pictures++;
                    $shown[] = $this->resolve($file, $target);
                    $this->assertGreaterThanOrEqual(8, str_word_count($alt), "{$file}: the alt text of {$target} does not say what it shows.");
                }
            }
        }

        $this->assertGreaterThan(0, $pictures);
        foreach (glob(__DIR__.'/../../docs/images/*.png') as $picture) {
            $this->assertLessThan(300 * 1024, filesize($picture), basename($picture).' is 300 KB or more.');
            $this->assertContains('docs/images/'.basename($picture), $shown, basename($picture).' is shown on no page.');
        }
    }

    // Fails without: the pages that said "so far", "What cannot yet be done from the browser" and "In this version", and an installation page that named the CI's jobs only in passing (C-3).
    public function test_the_pages_say_what_is_without_time_words()
    {
        // Exact words of the dashboard that the documentation quotes as they are shown; each is in the interface's source.
        $quoted = [
            'It has spent 1.10 USD so far; the limit is for the whole evaluation.' => 'USD so far; the limit is for the whole evaluation.',
        ];
        $source = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../resources/dashboard/src', \FilesystemIterator::SKIP_DOTS)) as $found) {
            $source .= file_get_contents($found->getPathname());
        }
        foreach ($quoted as $shown => $inSource) {
            $this->assertStringContainsString($inSource, $source, "The interface no longer says: {$shown}");
        }

        foreach ($this->documentationFiles() as $file) {
            $page = $this->page($file);
            foreach (array_keys($quoted) as $shown) {
                $page = str_replace('"'.$shown.'"', '', $page);
            }
            foreach (['so far', 'So far', 'What cannot yet be done from the browser', 'In this version'] as $words) {
                $this->assertStringNotContainsString($words, $page, "{$file} says \"{$words}\", a word of time.");
            }
        }

        $installation = $this->page('docs/reference/installation.md');
        foreach ([
            'Laravel 12 and Laravel 13',
            'MariaDB 11.4, once with the `mariadb` driver and once with the `mysql` driver',
            'MySQL 8.4',
            'PostgreSQL 18',
            'each in a job of its own in the CI',
        ] as $words) {
            $this->assertStringContainsString($words, $installation);
        }
    }

    // Fails without: docs/guides/settings.md, whose "### Settings" stood straight under its "# Settings" title.
    public function test_no_page_skips_a_level_of_heading()
    {
        foreach ($this->documentationFiles() as $file) {
            $level = 0;
            $fenced = false;
            foreach (explode("\n", $this->page($file)) as $number => $line) {
                if (str_starts_with($line, '```')) {
                    $fenced = ! $fenced;
                }
                // A heading written as HTML (the front page's title, which carries the glyph) counts as its level.
                if ($fenced || ! preg_match('/^(#+) |^<h([1-6])[ >]/', $line, $found)) {
                    continue;
                }
                $depth = isset($found[2]) ? (int) $found[2] : strlen($found[1]);
                $this->assertLessThanOrEqual($level + 1, $depth, "{$file}, line ".($number + 1).": \"{$line}\" skips a level of heading.");
                $level = $depth;
            }
        }
    }

    public function test_the_dashboard_page_says_which_letters_the_slug_writes_in_latin_letters()
    {
        // Fails without: the clause "`ł` becomes `l`, `ß` `ss`" of "Making a flow" in docs/guides/dashboard.md.
        $making = $this->between('**Making a flow.**', "\n", 'docs/guides/dashboard.md');

        $this->assertStringContainsString('`ł` becomes `l`, `ß` `ss`, `đ` and `ð` `d`, `ø` `o`, `æ` `ae`, `œ` `oe`, `þ` `th` and `ı` `i`', $making);
        $this->assertStringNotContainsString('a letter without one, as `ł` or `ß`, is a character outside a-z and 0-9 like any other', $making);
    }

    public function test_the_dashboard_page_says_what_the_new_flows_dialog_says_while_it_waits()
    {
        // Fails without: "the button reads "Making the flow…"" in "Making a flow" of docs/guides/dashboard.md.
        $making = $this->between('**Making a flow.**', "\n", 'docs/guides/dashboard.md');

        $this->assertStringContainsString('While the request is in flight, the button reads "Making the flow…" and the line above the buttons says the same', $making);
        $this->assertStringContainsString("'Making the flow…'", file_get_contents(__DIR__.'/../../resources/dashboard/src/flows/newFlow.ts'));
    }

    public function test_the_settings_page_names_the_registrys_model_efforts()
    {
        // Fails without: `model_efforts` in the Models item of docs/guides/settings.md.
        $this->assertStringContainsString('names them as `model_efforts`, a list of `{model, provider, path, values}`', $this->page('docs/guides/settings.md'));
        $this->assertStringContainsString("'model_efforts' => \$catalog->efforts()", file_get_contents(__DIR__.'/../../src/Http/Controllers/RegistryController.php'));
        $this->assertStringContainsString('as `model_details`, a list of `{model, provider, temperature, by_sdk, off}`', $this->page('docs/guides/settings.md'));
        $this->assertStringContainsString("'model_details' => self::modelDetails(\$catalog)", file_get_contents(__DIR__.'/../../src/Http/Controllers/RegistryController.php'));
    }

    public function test_the_dashboard_page_says_what_the_new_flows_line_holds_when_the_answer_comes()
    {
        // Fails without: "gives way to the refusal's sentence" in "Making a flow" of docs/guides/dashboard.md.
        $making = $this->between('**Making a flow.**', "\n", 'docs/guides/dashboard.md');

        $this->assertStringContainsString("when the answer comes the line gives way to the refusal's sentence, if the refusal has one that belongs to no field, and is empty otherwise", $making);
        $this->assertStringNotContainsString('the line is cleared when the answer comes', $making);
    }

    public function test_the_building_page_says_where_effort_stands_and_what_is_also_stored_in_a_node()
    {
        // Fails without: the sentences of the model's block and of "Also stored in this node" in "Editing a node's settings" of docs/guides/building-a-flow.md.
        $editing = $this->between("**Editing a node's settings.**", "\n", 'docs/guides/building-a-flow.md');

        foreach ([
            'On a node of the package\'s own types there is no "Other settings" box',
            'stands "Settings of {model}", the model\'s settings as fields',
            '"Not given" and the catalog\'s values in their order',
            '"xhigh (not in the catalog for this model)"',
            'Stored as options.output_config.effort.',
            '"Effort" goes and the value stays in the settings, listed under "Also stored in this node"',
            '"options › output_config › effort has a field of its own above."',
            '"Remove {key}" is all an entry does',
        ] as $said) {
            $this->assertStringContainsString($said, $editing);
        }
        $values = file_get_contents(__DIR__.'/../../resources/dashboard/src/components/fields/values.ts');
        $this->assertStringContainsString('(not in the catalog for this model)', $values);
        $this->assertStringContainsString('`${pathWords(held)} has a field of its own above.`', $values);
        foreach ([
            "Keys this node's type does not describe. Nothing of the package reads them; they are kept as they are. A key is set by a field above, in code or in a flow file, never typed here.",
            'Settings of the model that no field above describes. They are given to the model as they are. To set one here, your application names it in its config.',
        ] as $help) {
            $this->assertStringContainsString($help, $editing);
            $this->assertStringContainsString($help, $values);
        }
    }

    public function test_the_knowledge_page_says_a_body_holding_half_of_a_character_is_a_422_of_its_own()
    {
        // Fails without: the 422 of half a character in the paragraph of `stamp` in docs/guides/knowledge.md.
        $paragraph = $this->between('`stamp` is the integer the page read', "\n", 'docs/guides/knowledge.md');

        $this->assertStringContainsString('a body whose JSON holds half of a character (an escaped surrogate with no partner) is a 422 `{"message": "The body is not valid JSON: a text in it holds half of a character."}`', $paragraph);
        $this->assertStringContainsString('any other body that is not a JSON object is read as one with no fields', $paragraph);
    }

    public function test_the_knowledge_page_counts_the_routes_the_422_of_half_a_character_applies_to_and_keeps_the_deletes_stamp_beside_its_referent()
    {
        // Fails without: "On the six routes whose body carries text (all but the three deletes)" after the delete's stamp, in the paragraph of `stamp` in docs/guides/knowledge.md.
        $paragraph = $this->between('`stamp` is the integer the page read', "\n", 'docs/guides/knowledge.md');

        $this->assertStringNotContainsString('On the five routes', $paragraph);
        $this->assertStringContainsString('On the six routes whose body carries text (all but the three deletes)', $paragraph);
        $this->assertLessThan(
            strpos($paragraph, 'On the six routes'),
            strpos($paragraph, 'A delete\'s is the one that may be left out: without it, the delete asks none and deletes as it always has.'),
            'The sentence of a delete\'s stamp follows the sentence of `stamp`, and the 422 of half a character comes after it.',
        );
    }

    public function test_the_knowledge_page_says_what_the_rename_dialog_says_when_it_fails()
    {
        // Fails without: the rename dialog's sentences in "*Leaving, and failures.*" of docs/guides/knowledge.md.
        $failures = $this->between('- *Leaving, and failures.*', "\n", 'docs/guides/knowledge.md');
        $write = file_get_contents(__DIR__.'/../../resources/dashboard/src/knowledge/write.ts');

        foreach ([
            'It could not be renamed.',
            'No answer came: it may have been renamed. Look at the knowledge bases before renaming it again.',
            'The answer could not be read: it may be renamed.',
            '"new" is the address of the form for a new knowledge base: choose another name.',
            'This knowledge base has been deleted since you opened it: nothing is renamed.',
        ] as $said) {
            $this->assertStringContainsString($said, $failures);
            $this->assertStringContainsString($said, $write);
        }
        $this->assertStringContainsString($this->endedSentence('rename'), $failures);
        $this->assertStringContainsString("endedWords('rename')", $write);
    }

    // Fails without: these sentences in the guides, or in the writer that says them.
    public function test_the_guides_say_what_the_dashboard_says_of_a_save_that_got_no_answer()
    {
        foreach ([
            'docs/guides/dashboard.md' => [
                'skills/write.ts' => ['No answer came: the skill may have been saved. Look at the skills before saving it again.'],
                'schedules/write.ts' => ["No answer came: the time may have been saved. Look at the flow's times before saving it again."],
                'triggerWrite.ts' => [
                    'No answer came. Reading the times again…',
                    'No answer came, and the times read again do not show the change. Try it again.',
                    'No answer came: the times may have been changed. Reload the page to see them.',
                ],
                'flows/importFlow.ts' => ['No answer came: the flow may have been imported. Look at the flows before importing it again.'],
                'api.ts' => ['No answer came: it may have been deleted. Press again to make sure.'],
            ],
            'docs/guides/knowledge.md' => [
                'knowledge/write.ts' => [
                    'No answer came: the knowledge base may have been saved. Look at the knowledge bases before saving it again.',
                    'No answer came: the document may have been saved. Look at the knowledge base before saving it again.',
                    'No answer came: the documents may have been added. Look at the knowledge base before adding them again.',
                    'No answer came: the order may have been saved. This page reads it again.',
                ],
                'api.ts' => ['No answer came: it may have been deleted. Press again to make sure.'],
            ],
        ] as $guide => $writers) {
            foreach ($writers as $writer => $sentences) {
                foreach ($sentences as $sentence) {
                    $this->assertStringContainsString($sentence, $this->page($guide));
                    $this->assertStringContainsString($sentence, file_get_contents(__DIR__.'/../../resources/dashboard/src/'.$writer));
                }
            }
        }

        // The writer has both in one sentence, which chooses the name of what was recorded: each is read as it is said.
        foreach (['overrule' => '$1', 'withdrawal' => '$2'] as $recorded => $chosen) {
            $sentence = "No answer came: the {$recorded} may have been recorded. This page reads it again.";
            $writer = preg_replace("/\\$\{does === 'overrule' \? '(\w+)' : '(\w+)'\}/", $chosen, file_get_contents(__DIR__.'/../../resources/dashboard/src/evaluations/overrule.ts'));
            $this->assertStringContainsString($sentence, $this->page('docs/guides/evaluating.md'));
            $this->assertStringContainsString($sentence, $writer);
        }
    }

    public function test_the_knowledge_page_says_what_an_unread_answer_says()
    {
        // Fails without: the unread answers' sentences in "*Leaving, and failures.*" of docs/guides/knowledge.md.
        $failures = $this->between('- *Leaving, and failures.*', "\n", 'docs/guides/knowledge.md');

        foreach ([
            'The answer to the save could not be read: the document may be saved. Read the knowledge base again before you save again.',
            'The answer could not be read: the documents may be added. Read the knowledge base again before you add them again.',
            'The answer could not be read: it may be deleted.',
            'The answer could not be read: the order may be saved. It is read again as it is now.',
        ] as $said) {
            $this->assertStringContainsString($said, $failures);
        }
        $this->assertStringContainsString('The answer to the save could not be read: the knowledge base may be saved.', file_get_contents(__DIR__.'/../../resources/dashboard/src/knowledge/write.ts'));
    }

    public function test_the_knowledge_page_says_half_a_character_is_refused_under_its_field()
    {
        // Fails without: the sentence of half a character in "*Leaving, and failures.*" of docs/guides/knowledge.md.
        $failures = $this->between('- *Leaving, and failures.*', "\n", 'docs/guides/knowledge.md');

        $this->assertStringContainsString('"description must be valid UTF-8", "text must be valid UTF-8" or, for a document\'s name, "name must be valid UTF-8", and nothing is sent', $failures);
        $this->assertStringContainsString('for the name of a base, new or renamed, that sentence is the rule of names, "name must be lower-case letters and digits in words joined by single hyphens, at most 64 characters"', $failures);
    }

    public function test_the_knowledge_page_says_what_a_404_says_is_gone_and_the_read_of_one_document()
    {
        // Fails without: `gone` and `api/knowledge/{name}/documents/{id}` in docs/guides/knowledge.md.
        $page = $this->page('docs/guides/knowledge.md');

        $this->assertStringContainsString('`api/knowledge/{name}/documents/{id}` answers `{document, base, can, actor}`', $page);
        $this->assertStringContainsString('`{"message": "Not found.", "gone": "base"}`', $page);
        $this->assertStringContainsString('`document($base, $id)`', $page);
        $this->assertStringContainsString("`['gone' => 'base']`", $page);
    }

    public function test_the_knowledge_page_says_what_a_write_answers()
    {
        // Fails without: the `written` answers in docs/guides/knowledge.md.
        $page = $this->page('docs/guides/knowledge.md');

        $this->assertStringNotContainsString('answers `{base, can, actor}`, the base as `GET api/knowledge/{name}` answers it next', $page);
        $this->assertStringContainsString('answers `{written: {id, name, stamp, latest}}`', $page);
        $this->assertStringContainsString('a document\'s save adds `document: {id, name, bytes, stamp}`, an upload `documents: [{id, name, bytes, stamp}, …]`', $page);
        $this->assertStringContainsString('and a document\'s delete `deleted: true`', $page);
        $this->assertStringContainsString('`head($name)`', $page);
    }

    public function test_the_knowledge_page_says_a_document_whose_base_was_deleted_is_told_so()
    {
        // Fails without: the deleted base's sentence in "*A document.*" of docs/guides/knowledge.md.
        $document = $this->between('- *A document.*', "\n", 'docs/guides/knowledge.md');

        $this->assertStringContainsString('one whose whole base was deleted meanwhile, "This knowledge base has been deleted since you opened it, with its documents: your text is kept here; copy it."', $document);
    }

    public function test_the_knowledge_page_says_an_edit_reads_one_document()
    {
        // Fails without: the one parenthesis of "an edit reads that one document" and "a document is addressed by its id" in "*A document.*" of docs/guides/knowledge.md.
        $document = $this->between('- *A document.*', "\n", 'docs/guides/knowledge.md');

        $this->assertStringContainsString('`/knowledge/{name}/documents/{id}/edit` (an edit reads that one document, not the whole base, and a document is addressed by its id, never by its name, which may hold any character)', $document);
        $this->assertStringNotContainsString('whole base) (a document', $document);
    }

    public function test_the_knowledge_page_says_save_my_text_over_it_follows_an_untouched_name()
    {
        // Fails without: the name's rule of "Save my text over it" in "*A document.*" of docs/guides/knowledge.md.
        $document = $this->between('- *A document.*', "\n", 'docs/guides/knowledge.md');

        $this->assertStringNotContainsString('saves what the form holds, its name with it', $document);
        $this->assertStringContainsString('"Opening hours.md is saved: your text, under the name it was given meanwhile."', $document);
        $this->assertStringContainsString('"Hours.md is saved under the name you typed; another had renamed it Opening times.md."', $document);
    }

    public function test_the_knowledge_page_says_open_wide_counts_kib()
    {
        // Fails without: the wide view's count in "*A document.*" of docs/guides/knowledge.md.
        $document = $this->between('- *A document.*', "\n", 'docs/guides/knowledge.md');

        $this->assertStringContainsString('the count under it the form\'s own ("300 of 256 KiB", in the failing ink past 256)', $document);
    }

    public function test_the_knowledge_page_names_the_routes_by_id_the_rename_record_and_the_list_entries_stamps()
    {
        // Fails without: "Nine routes", the two routes by id, `rename_base` and the entries' `stamp` and `latest` in docs/guides/knowledge.md.
        $page = $this->page('docs/guides/knowledge.md');

        $this->assertStringContainsString('Nine routes write the library', $page);
        $this->assertStringContainsString('- `PUT api/knowledge-rows/{id}/name`, with `{name, stamp}`,', $page);
        $this->assertStringContainsString('- `DELETE api/knowledge-rows/{id}`, with `{stamp}` or no body,', $page);
        $this->assertStringContainsString('`renameBase($id, $name, $stamp, $author)`', $page);
        $this->assertStringContainsString('`deleteBaseById($id, $stamp = false)`', $page);
        $this->assertStringContainsString('(`delete_base`, `delete_document` or `rename_base`)', $page);
        $this->assertStringContainsString('the new name is not kept in the row', $page);
        $this->assertStringContainsString('`{id, name, description, documents, bytes, author, saved_at, openable, held, stamp, latest}`', $page);
        $this->assertStringContainsString('renamed (a base whose name breaks the rule)', $this->between('The dashboard stores twenty-three things', "\n", 'docs/guides/dashboard.md'));
    }

    public function test_the_knowledge_page_says_a_base_whose_name_breaks_the_rule_is_renamed_or_deleted_from_its_card()
    {
        // Fails without: Rename and Delete on the card in "*What the dashboard does not write.*" of docs/guides/knowledge.md.
        $card = $this->between('- *What the dashboard does not write.*', "\n", 'docs/guides/knowledge.md');

        $this->assertStringNotContainsString('the host\'s code deletes it', $card);
        $this->assertStringContainsString('"This name breaks the rule, so the base has no page."', $card);
        $this->assertStringContainsString('"Rename the knowledge base" ("Renaming…" while it works)', $card);
        $this->assertStringContainsString('"Pricing & FAQ is renamed pricing-faq."', $card);
        $this->assertStringContainsString('Lower-case letters, digits and single hyphens, at most 64 characters, not digits only. The new name is fixed once it is given: versions made after it hold their copies under it.', $card);
        $this->assertStringContainsString('This name breaks the rule, so the base has no page. Give it one that keeps the rule.', file_get_contents(__DIR__.'/../../resources/dashboard/src/knowledge/write.ts'));
    }

    /** The sentence `endedWords($does)` of the dashboard's api.ts gives, built from the template in the source. */
    private function endedSentence(string $does): string
    {
        $api = (string) file_get_contents(__DIR__.'/../../resources/dashboard/src/api.ts');
        $this->assertSame(1, preg_match('/export const endedWords = \(does: string\): string => `([^`]*)\$\{does\}([^`]*)`/', $api, $template), 'api.ts has no endedWords template.');

        return $template[1].$does.$template[2];
    }

    public function test_the_tools_guide_takes_a_tool_from_its_class_to_a_run(): void
    {
        // Fails without: docs/guides/tools.md, whose class, registration, flow file and agent step are code that runs,
        // and whose quoted sentences are the ones the code and the dashboard write.
        $page = $this->page('docs/guides/tools.md');
        $samples = $this->marked('sample');
        $plexus = $this->app->make(Plexus::class);
        $file = json_decode($samples['tools-guide-flow'][1], true, flags: JSON_THROW_ON_ERROR);

        try {
            $plexus->import($file);
            $this->fail('A file that names a tool nobody registered was imported.');
        } catch (\Throwable $refused) {
            $this->assertStringContainsString('look: no tool is registered as "order_status"', $refused->getMessage());
        }
        $this->assertStringContainsString('with `look: no tool is registered as "order_status"`', $page);

        eval($this->sample('tools-guide-class'));
        eval($this->sample('tools-guide-register'));
        $this->assertTrue($this->app->make(Registry::class)->hasTool('order_status'));
        $this->assertSame('order_status', (new OrderStatus)->name());

        $version = $plexus->import($file);
        $version->activate();
        $this->assertSame(['php artisan plexus:import flows/order-status.json', 'php artisan plexus:activate order-status 1', 'php artisan plexus:run order-status --input="1042"'], explode("\n", $samples['tools-guide-run'][1]));
        $run = $plexus->run('order-status', ['text' => '1042']);
        $this->assertSame('done', $run->status);
        $this->assertSame('Order 1042 is paid.', $run->output['text']);
        $this->assertStringContainsString('The last command prints "Order 1042 is paid."', $page);

        // The agent's step of the page, in the place of the tool step: the graph holds, and the step's call is listed.
        $agent = json_decode($samples['tools-guide-agent'][1], true, flags: JSON_THROW_ON_ERROR);
        $file['flow'] = ['slug' => 'order-answer', 'name' => 'Order answer'];
        $file['version']['graph']['nodes'] = [['id' => 'start', 'type' => 'trigger.manual'], $agent, ['id' => 'reply', 'type' => 'output', 'config' => ['text' => '{{ nodes.answer.text }}']]];
        $file['version']['graph']['edges'] = [['from' => 'start', 'port' => 'out', 'to' => 'answer'], ['from' => 'answer', 'port' => 'out', 'to' => 'reply']];
        $this->assertSame('draft', $plexus->import($file)->state);
        $this->assertGreaterThan(1, $agent['config']['max_steps']);

        foreach (['2027_01_01_000001_create_plexus_tool_limits', '2027_01_01_000002_create_plexus_tool_calls'] as $migration) {
            $this->assertFileExists(__DIR__."/../../database/migrations/{$migration}.php");
            $this->assertStringContainsString("`{$migration}`", $page);
        }
        $this->assertStringContainsString('"'.trim(strip_tags($this->between('<p class="m-0 font-semibold text-warn-ink">', '</p>', 'resources/dashboard/src/components/Unreadable.vue'))).'"', $page);
        $this->assertStringContainsString('"Tools it called"', $page);
        $this->assertStringContainsString('"Tools it called"', $this->page('docs/guides/dashboard.md'));
        $this->assertStringContainsString('"No limit of its own."', $page);
        $this->assertStringContainsString("NO_LIMIT = 'No limit of its own.'", $this->page('resources/dashboard/src/tools/words.ts'));
        // The time of a call is said as the page says it, in milliseconds under a second.
        $this->assertStringContainsString('("310 ms · counted as 0.002 USD")', $this->page('docs/guides/dashboard.md'));
        foreach (['docs/reference/extending.md' => '](../guides/tools.md)', 'docs/guides/dashboard.md' => '](tools.md)'] as $from => $link) {
            $this->assertStringContainsString($link, $this->page($from), "{$from} does not lead to the page.");
        }
    }

    public function test_the_pages_say_what_a_tool_does_when_its_limits_cannot_be_read_and_which_arguments_are_not_masked(): void
    {
        // Fails without: the sentences of LimitedTool quoted as it writes them, the third value of `refused`, and the
        // note that a number argument of a tool step is stored unmasked.
        $limited = $this->page('src/Tools/LimitedTool.php');
        $dashboard = $this->page('docs/guides/dashboard.md');
        $this->assertStringContainsString('"The limits of the tool {$tool} could not be read, so it was not called. The error is in the application\'s log."', $limited);
        $this->assertStringContainsString('"The limits of the tool send could not be read, so it was not called. The error is in the application\'s log."', $dashboard);
        $model = 'Not called: the limits of this tool could not be read. Go on without it.';
        $this->assertStringContainsString("'{$model}'", $limited);
        $this->assertStringContainsString("\"{$model}\"", $dashboard);
        $this->assertSame('unread', ToolCall::UNREAD);
        $records = $this->page('docs/reference/run-records.md');
        $this->assertStringContainsString('`unread` when the tool\'s limits could not be read', $records);
        $this->assertStringContainsString('is stored in the step\'s input as a number and is not masked', $records);
        $this->assertStringContainsString('A number is never masked', $this->page('docs/reference/configuration.md'));
        $this->assertStringContainsString('an argument that a tool step gives as a number is stored in the step\'s input unmasked', $this->page('CHANGELOG.md'));
    }

    private function between(string $from, string $to, string $page = 'README.md'): string
    {
        $text = $this->page($page);
        $start = strpos($text, $from);
        $this->assertNotFalse($start, "The {$page} has no {$from} heading.");
        $end = strpos($text, $to, $start + strlen($from));

        // A node-type heading marks the end of the overview table; the next level-two heading otherwise.
        if ($to === '### ') {
            $end = strpos($text, "\n### ", $start + strlen($from));
        }

        return substr($text, $start, ($end === false ? strlen($text) : $end) - $start);
    }

    public function test_the_housekeeping_part_says_what_the_digest_does_when_its_lock_expires_and_on_a_bad_row()
    {
        // Fails without: the page says nothing of the re-read before each mail, the bad row or the singular.
        $housekeeping = $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md');
        $this->assertStringContainsString('If the lock expires while a slow mailer is still sending, the command reads each mail\'s runs again just before sending', $housekeeping);
        $this->assertStringContainsString('only the mail being sent when the lock expires can still go twice', $housekeeping);
        $this->assertStringNotContainsString('no run is mailed twice', $housekeeping);
        $this->assertStringContainsString('is mailed with `-` in its place, marked like any other, and said once in the log', $housekeeping);
        $this->assertStringContainsString('A mail of one exchange says `1 exchange`.', $housekeeping);
    }

    public function test_the_pages_say_an_evaluation_is_abandoned_after_the_longer_of_its_minutes_and_the_worker_timeout()
    {
        // Fails without: the pages name abandoned_minutes alone, and call 0 or an empty string a setting for evaluations too
        $housekeeping = $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md');
        $this->assertStringContainsString('counts as 15, for the runs and for the evaluations', $housekeeping);
        $this->assertStringContainsString('within the longer of `abandoned_minutes` and the worker\'s timeout for its flow', $housekeeping);
        $this->assertStringContainsString('`Kept everything: retention_days is not a positive whole number. Set it to null to keep everything on purpose.`', $housekeeping);
        $this->assertStringContainsString('the longer of `abandoned_minutes` (15 by default', file_get_contents(__DIR__.'/../../docs/guides/evaluating.md'));
        $this->assertStringContainsString('An evaluation waits the longer of this and the worker\'s timeout for its flow. ', file_get_contents(__DIR__.'/../../docs/reference/configuration.md'));
        $this->assertStringContainsString('(../guides/background-runs.md#a-queue-worker-for-plexus)', $housekeeping);
    }

    public function test_the_guides_say_where_the_holders_are_read_from()
    {
        // Fails without: the sentences in skills.md and knowledge.md
        $this->assertStringContainsString('Which versions hold a copy under a name is read from the table `plexus_version_copies`, one row for each copy, which a version fills in the transaction it is saved in: the library\'s pages count from it and never read a version\'s JSON for it. A version written to `plexus_versions` by query, not through `Version::draft()`, or saved by code older than that table, or after the versions were restored from a backup, has no row, or a stale one, until `php artisan plexus:copies` is run (see [The console](../reference/console.md)).', $this->page('docs/guides/skills.md'));
        $this->assertStringContainsString('The versions that hold a base, here and on its page, are read from the table `plexus_version_copies`, as a skill\'s are (see [What a version holds](skills.md#what-a-version-holds)): a version written by query is counted once `php artisan plexus:copies` has run.', $this->page('docs/guides/knowledge.md'));
    }

    public function test_the_pages_say_a_throwing_check_makes_the_stored_set_one_that_does_not_read()
    {
        // Fails without: the guide says nothing of a check that throws while a write reads the stored set, or of a file whose own cases use one
        $evaluating = $this->page('docs/guides/evaluating.md');
        $this->assertStringContainsString('A check that throws while a write that does not play the examples for you reads the stored set is counted as a set that no longer validates here, with the problem `The check <name> could not be asked: it failed on the application\'s side.`, and the exception is reported. An overrule, its withdrawal and the foresight of either are refused with `The flow <slug>\'s stored cases no longer validate here:`, and the console\'s `plexus:overrule` prints the problem `The check <name> could not be asked: it failed on the application\'s side.` after it, as `php artisan plexus:import` does when it refuses a file that carries an evaluation (the browser\'s import never carries one). `plexus:prune` keeps the flow\'s evaluations, the settle that ends an evaluation and a reconcile give and take no mark, activation goes on under the stored mark and says the mark was not checked, an export of the version carries no evaluation, and a graph\'s check and the save of a version from the dashboard do not check the graph against a stored set that does not read, and show no problem of it. In the evaluate dialog the estimate answers 200 with that refusal and the problems, and the start answers 409 with the same.', $evaluating);
        $this->assertStringContainsString('A check must not throw: one that throws while an evaluation is played closes the evaluation as an error and is let out, one that throws as `plexus:eval` reads the stored set at the start of a new evaluation or of a replay is let out before anything is played, and one that throws while a set is given by `plexus:cases <flow> <file>` or `Plexus::cases()` is let out as it is; one that throws while a page or one of the writes named in "Changed in the browser." above reads the stored set does not escape.', $evaluating);
        $this->assertStringContainsString('An imported file whose own cases use a check that throws is refused as a file with the problem `cases: The check <name> could not be asked: it failed on the application\'s side.` and nothing is stored. `plexus:eval` at the start of a new evaluation or of a replay, an evaluation\'s play, `plexus:cases <flow> <file>` and the host\'s own `Plexus::cases()` still let the exception out.', $evaluating);
        $this->assertStringContainsString('`cases: The check <name> could not be asked: it failed on the application\'s side.` for a file whose own cases use a check that throws)', $this->page('docs/guides/dashboard.md'));
    }

    public function test_the_changelog_says_a_throwing_check_no_longer_fails_a_write_that_reads_the_stored_set()
    {
        // Fails without: the changelog saying nothing of a check that throws while a write reads the stored set, in 0.3.0, the version it went out with (it stood under Unreleased until the owner chose on 2026-12-09 to release it with 0.3.0)
        $released = $this->between('## [0.3.0]', "\n[Unreleased]: ", 'CHANGELOG.md');
        $this->assertStringContainsString('- A check that throws while a write reads the stored cases of a flow, or while an imported file\'s own cases are read, no longer fails the write whole: the stored set reads as one that no longer validates here, and the console\'s overrule and import and the evaluate dialog say the check\'s sentence; a file with such cases is refused as a file with a problem; `plexus:eval` at a new evaluation\'s start, an evaluation\'s play, `plexus:cases <flow> <file>` and `Plexus::cases()` still let the exception out.', $released);
        // It went out with 0.3.0, so what is not released yet does not say it again.
        $this->assertStringNotContainsString('A check that throws while a write reads the stored cases', $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md'));
    }

    public function test_the_extending_page_documents_a_guards_optional_validator()
    {
        // Fails without: the page's guard() signature and text say nothing of a validator
        $page = $this->page('docs/reference/extending.md');
        $this->assertStringContainsString('`Plexus::guard($name, $guard, $requires, $version, $validator, $fields)`', $page);
        $this->assertStringContainsString('A guard\'s **validator** is optional. It is asked when a graph is imported, saved or drafted', $page);
        $this->assertStringContainsString('it is never asked when a stored version is read or run', $page);
        $this->assertStringContainsString('as the last argument (a guard\'s before its optional validator and fields)', $page);
        $this->assertStringContainsString('The built-in `not_empty` and `withhold` guards have one: their `fallback` must be a string and the `withhold` pattern must compile.', $page);
        $this->assertStringContainsString('a validator should not refuse a key it does not know', $page);
        $this->assertStringContainsString('`pattern` (a regular expression with delimiters that must compile) and `fallback` (a string)', file_get_contents(__DIR__.'/../../docs/reference/node-types.md'));
        $this->assertStringContainsString('A guard registered without one is checked for its `requires` options alone, and a validator should not refuse a key it does not know', $page);
    }

    // Fails without: guard() and check() with their `fields` on the extending page and check() in evaluating.md, the kinds a guard's field may be, and the two refusals of a field keyed as its owner's own key
    public function test_the_documentation_names_the_fields_argument_of_a_guard_and_a_check(): void
    {
        $signature = fn (string $method) => '`Plexus::'.$method.'('.implode(', ', array_map(fn (\ReflectionParameter $argument) => '$'.$argument->getName(), (new \ReflectionMethod(Plexus::class, $method))->getParameters())).')`';
        $extending = $this->page('docs/reference/extending.md');

        $this->assertStringContainsString($signature('guard'), $extending);
        $this->assertStringContainsString($signature('check'), $extending);
        $this->assertStringContainsString($signature('check'), $this->page('docs/guides/evaluating.md'));
        $kinds = array_map(fn (string $kind) => "`{$kind}`", Fields::KINDS_OF_OPTIONS);
        $this->assertStringContainsString('A field may be of the kinds '.implode(', ', array_slice($kinds, 0, -1)).' and '.end($kinds).'.', $extending);
        $this->assertStringContainsString('then a row for each option that `requires` names and no field describes', $extending);
        $this->assertStringContainsString('"Add an option" is drawn only for a guard that says no fields and has a validator', $extending);

        $registry = $this->app->make(Registry::class);
        $refusals = [
            fn () => $registry->guard('max_length', fn (string $text) => $text, ['limit'], fields: [['key' => 'text', 'label' => 'Text', 'kind' => 'text']]),
            fn () => $registry->check('mentions_price', fn () => null, fields: [['key' => 'use', 'label' => 'Use', 'kind' => 'text']]),
        ];
        foreach ($refusals as $register) {
            try {
                $register();
                $this->fail('A field keyed as its owner\'s own key was registered.');
            } catch (\InvalidArgumentException $refused) {
                $this->assertStringContainsString('`'.$refused->getMessage().'`', $extending);
            }
        }
    }

    public function test_the_pages_and_the_package_speak_of_no_visitor()
    {
        // Fails without: the classify example, the privacy paragraph of the run records and the judge's version sentence reworded (docs/reference), and three comments in src
        $this->assertStringNotContainsStringIgnoringCase('visitor', $this->documentation());
        $this->assertStringNotContainsStringIgnoringCase('visitor', $this->page('docs/laravel-ai-notes.md'));

        $root = realpath(__DIR__.'/../../');
        foreach (['src', 'config', 'routes', 'database', 'examples', 'resources/views', 'resources/models', 'resources/dashboard/src'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$directory, \FilesystemIterator::SKIP_DOTS)) as $found) {
                $this->assertStringNotContainsStringIgnoringCase('visitor', file_get_contents($found->getPathname()), substr($found->getPathname(), strlen($root) + 1).' speaks of a visitor.');
            }
        }
    }

    public function test_the_contributing_file_speaks_as_of_a_published_package()
    {
        // Fails without: the two reworded sentences of CONTRIBUTING.md
        $text = $this->page('CONTRIBUTING.md');
        $this->assertStringNotContainsString('private repository', $text);
        $this->assertStringNotContainsString('not published on Packagist yet', $text);
        $this->assertStringContainsString('because a run takes about a quarter of an hour. To run them, open Actions', $text);
        $this->assertStringContainsString("\n\nTo try a checkout in an application, install it through a path repository (here one beside your application):\n", $this->between('## Installing from a checkout', "\n## ", 'CONTRIBUTING.md'));
    }

    public function test_the_changelog_dates_its_first_version()
    {
        // Fails without: the date in the heading of 0.3.0 (CHANGELOG.md)
        $this->assertMatchesRegularExpression('/^## \[0\.3\.0\] - \d{4}-\d{2}-\d{2}$/m', $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('not yet tagged', $this->documentation());
    }

    public function test_the_changelog_says_whom_its_changes_are_for_and_links_its_headings()
    {
        // Fails without: the sentence under the changelog's first lines, and its link definitions: Unreleased compares
        // from the latest release, and each release links its tag.
        $text = $this->page('CHANGELOG.md');
        $this->assertStringContainsString('it compares with those untagged versions: an application that starts at 0.3.0 has nothing to change.', $this->between('Versions before 0.3.0 were not tagged.', "\n## ", 'CHANGELOG.md'));
        $this->assertStringContainsString("\n[Unreleased]: https://github.com/neuromomentum-ai/plexus/compare/v0.7.2...HEAD\n", $text);
        $this->assertStringContainsString("\n[0.7.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.7.2\n", $text);
        $this->assertStringContainsString("\n[0.7.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.7.1\n", $text);
        $this->assertStringContainsString("\n[0.7.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.7.0\n", $text);
        $this->assertStringContainsString("\n[0.6.5]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.5\n", $text);
        $this->assertStringContainsString("\n[0.6.4]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.4\n", $text);
        $this->assertStringContainsString("\n[0.6.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.3\n", $text);
        $this->assertStringContainsString("\n[0.6.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.2\n", $text);
        $this->assertStringContainsString("\n[0.6.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.1\n", $text);
        $this->assertStringContainsString("\n[0.6.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.6.0\n", $text);
        $this->assertStringContainsString("\n[0.5.9]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.9\n", $text);
        $this->assertStringContainsString("\n[0.5.8]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.8\n", $text);
        $this->assertStringContainsString("\n[0.5.7]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.7\n", $text);
        $this->assertStringContainsString("\n[0.5.6]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.6\n", $text);
        $this->assertStringContainsString("\n[0.5.5]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.5\n", $text);
        $this->assertStringContainsString("\n[0.5.4]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.4\n", $text);
        $this->assertStringContainsString("\n[0.5.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.3\n", $text);
        $this->assertStringContainsString("\n[0.5.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.2\n", $text);
        $this->assertStringContainsString("\n[0.5.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.1\n", $text);
        $this->assertStringContainsString("\n[0.5.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.5.0\n", $text);
        $this->assertStringContainsString("\n[0.4.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.4.3\n", $text);
        $this->assertStringContainsString("\n[0.4.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.4.2\n", $text);
        $this->assertStringContainsString("\n[0.4.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.4.1\n", $text);
        $this->assertStringContainsString("\n[0.4.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.4.0\n", $text);
        $this->assertStringContainsString("\n[0.3.3]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.3\n", $text);
        $this->assertStringContainsString("\n[0.3.2]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.2\n", $text);
        $this->assertStringContainsString("\n[0.3.1]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.1\n", $text);
        $this->assertStringContainsString("\n[0.3.0]: https://github.com/neuromomentum-ai/plexus/releases/tag/v0.3.0\n", $text);
    }

    // Fails without: the changelog's part on the head's menu and the rows of a narrow window, with the one command an update asks for.
    public function test_the_changelog_says_what_a_narrow_window_shows_and_what_to_run()
    {
        $part = $this->between('## [0.4.2]', "\n## [0.4.1]", 'CHANGELOG.md');
        $this->assertStringContainsString('run `php artisan plexus:install`', $part);
        $this->assertStringContainsString('There is no migration.', $part);
        $this->assertStringContainsString('a "Menu" button that opens the sections', $part);
        $this->assertStringContainsString('rows in place of a table scrolled sideways', $part);
    }

    public function test_the_changelog_says_what_is_new_on_the_schedules_page_and_what_a_time_that_is_off_may_hold()
    {
        $part = $this->between('## [0.4.3]', "\n## [0.4.2]", 'CHANGELOG.md');
        // Fails without: the one command an update asks for.
        $this->assertStringContainsString('run `php artisan plexus:install`', $part);
        $this->assertStringContainsString('There is no migration.', $part);

        // Fails without: the loosened rule in a line of its own: who takes such a time, when it is refused, and the host's check that may meet it.
        $this->assertSame(1, preg_match('/^- A time that this host cannot read can now be switched off.+$/m', $part, $line));
        foreach (['`plexus:settings`', 'flow file', 'Plexus 0.4.2 and older refuse', 'Switching it on is refused until both keep the setting\'s rules.', '(docs/guides/fences.md#a-hosts-check)'] as $said) {
            $this->assertStringContainsString($said, $line[0]);
        }

        // Fails without: the menu and the cards by the window's width, the None alone of a time that is on, the form's button, and the focus after a switch.
        foreach (['keeps its table in a narrower window', 'A time that is on and cannot be read says only "None"', 'while a time was being switched on or off, the keyboard focus was left on the list', 'about 950 to 1160 px', 'about 675 to 950 px', 'its budget was spent', 'A time came and started no run', 'Save the time'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    // Fails without: 0.7.2's own heading and its first sentence under it, and the stage v0.7 as the roadmap's first part, with v0.7.3 first in it.
    public function test_the_changelog_dates_0_7_2_and_the_roadmap_goes_on_from_v0_7_3(): void
    {
        $this->assertStringContainsString("\n\n## [0.7.2] - 2027-01-02\n\nThe tools your application registers have a page of the dashboard, where each gets its limits, and a run's page lists the tools an agent called.\n", $this->page('CHANGELOG.md'));
        $roadmap = $this->page('ROADMAP.md');
        $this->assertStringNotContainsString('### v0.7.2: ', $roadmap);
        $this->assertMatchesRegularExpression("/\A[^#]*# Roadmap\n[^#]+\n## v0\.7: Tools and MCP\n\n[^#]+### v0\.7\.3: /", $roadmap);
    }

    // Fails without: 0.7.1's own heading and its first sentence under it, and the roadmap's part of v0.7.1 taken away.
    public function test_the_changelog_dates_0_7_1_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.7.1] - 2027-01-01\n\nThe dashboard is easier to read, and a version can be run from the editor, a draft among them.\n", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.7.1: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.7.0's own heading and its first sentence under it, and the roadmap's part of v0.7.0 taken away.
    public function test_the_changelog_dates_0_7_0_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.7.0] - 2026-12-31\n\nA flow can be offered as a tool to an agent outside your application, which calls it over MCP.\n", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.7.0: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.6.5's own heading and its first sentence under it, and the roadmap's part of v0.6.5 taken away.
    public function test_the_changelog_dates_0_6_5_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.6.5] - 2026-12-30\n\nA step `For each` repeats steps for each item of a list.\n", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.6.5: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.6.4's own heading and its first sentence under it, and the roadmap's part of v0.6.4 taken away.
    public function test_the_changelog_dates_0_6_4_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.6.4] - 2026-12-30\n\nA step `Transform` gives the next steps named values, made from what earlier steps gave, without a model call.\n", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.6.4: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.6.3's own heading and its first sentence under it, and the roadmap's part of v0.6.3 taken away.
    public function test_the_changelog_dates_0_6_3_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.6.3] - 2026-12-29\n\nA run can be saved as a case of its flow, from the run's page.\n", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.6.3: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.6.2's own heading and its first sentence under it, and the roadmap's part of v0.6.2 taken away.
    public function test_the_changelog_dates_0_6_2_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.6.2] - 2026-12-29\n\nPlexus can mail you when a run fails that nobody was watching.\n", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.6.2: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.6.1's own heading and its first sentence under it, and the roadmap's part of v0.6.1 taken away.
    public function test_the_changelog_dates_0_6_1_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.6.1] - 2026-12-29\n\nA run that failed, or was stopped while it waited, can be sent on ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.6.1: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.6.0's own heading and its first sentence under it, and the roadmap's part of v0.6.0 taken away; and the way an application that requires ^0.5 gets 0.6.0.
    public function test_the_changelog_dates_0_6_0_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.6.0] - 2026-12-28\n\nA step that fails can be tried again and left by a port `error`, ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.6.0: ', $this->page('ROADMAP.md'));
        $this->assertStringContainsString('requires `^0.5` does not get 0.6.0 from `composer update`', $this->page('docs/reference/installation.md'));
    }

    // Fails without: 0.5.9's own heading and its first sentence under it, and the roadmap's part of v0.5.9 taken away.
    public function test_the_changelog_dates_0_5_9_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.9] - 2026-12-27\n\nThe dashboard shows the Plexus mark while it reads, ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.9: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.8's own heading and its first sentence under it, and the roadmap's part of v0.5.8 taken away.
    public function test_the_changelog_dates_0_5_8_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.8] - 2026-12-27\n\nThe mail about a run that waits for a person shows up to 20,000 characters ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.8: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.7's own heading and its first sentence under it, and the roadmap's part of v0.5.7 taken away.
    public function test_the_changelog_dates_0_5_7_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.7] - 2026-12-26\n\nA mail can start a flow, ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.7: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.6's own heading and its first sentence under it, and the roadmap's part of v0.5.6 taken away.
    public function test_the_changelog_dates_0_5_6_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.6] - 2026-12-26\n\nA flow can call another flow at one of its steps ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.6: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.5's own heading and its first sentence under it, and the roadmap's part of v0.5.5 taken away.
    public function test_the_changelog_dates_0_5_5_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.5] - 2026-12-25\n\nThe end of one flow's run can start another flow. ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.5: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.4's own heading and its first sentence under it, and the roadmap's part of v0.5.4 taken away.
    public function test_the_changelog_dates_0_5_4_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.4] - 2026-12-24\n\nOn the canvas a node of the package's own types has no \"Other settings\" box, ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.4: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.3's own heading and its first sentence under it, and the roadmap's part of v0.5.3 taken away.
    public function test_the_changelog_dates_0_5_3_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.3] - 2026-12-20\n\nA flow can say what a run of it is given. ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.3: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.4's purely additive migration, its upgrade notes, its surface, the line of a temperature that was never read and the line of a text that wrote its default
    public function test_the_changelog_says_the_migration_and_the_upgrade_notes_of_the_forms(): void
    {
        $part = $this->between('## [0.5.4]', "\n## [0.5.3]", 'CHANGELOG.md');
        foreach ([
            '`php artisan migrate`', '`temperature`, to `plexus_catalog_models`', 'It is purely additive',
            'is sent where the model is said to take one. For a model of Anthropic it is not sent beside a thinking that is on.', '`2026-10-21`',
            'A model\'s id is no longer typed on a node', 'can no longer be added to a node of the package\'s types',
            'can no longer be added to a guard or a check that has no validator', 'An empty fallback can no longer be made',
            'can no longer be edited as JSON', '`temperature_here`', '`Fields::problems($fields, $whose, $taken)`',
            '`config(\'plexus.temperatures\')`', '`config(\'plexus.model_settings\')`', '`AgentSpec`',
            'follows a node given a new id only where', 'as Anthropic\'s model deprecations page says',
        ] as $said) {
            $this->assertStringContainsString($said, $part, $said);
        }
        $fixed = strstr($part, "\n### Fixed\n") ?: '';
        $this->assertStringContainsString('was never read', $fixed);
        $this->assertStringContainsString('no longer writes its default into the node', $fixed);
        $this->assertSame(['fields', 'whose', 'taken'], array_map(fn (\ReflectionParameter $argument) => $argument->getName(), (new \ReflectionMethod(Fields::class, 'problems'))->getParameters()));
    }

    // Fails without: 0.5.2's own heading and its first sentence under it, and the roadmap's part of v0.5.2 taken away.
    public function test_the_changelog_dates_0_5_2_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.2] - 2026-12-15\n\nA new page of the dashboard, Triggers, ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.2: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.1's own heading and its first sentence under it, and the roadmap's part of v0.5.1 taken away.
    public function test_the_changelog_dates_0_5_1_and_the_roadmap_names_it_no_more(): void
    {
        $this->assertStringContainsString("\n\n## [0.5.1] - 2026-12-14\n\nA trigger at a record or an event can hold conditions, ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.1: ', $this->page('ROADMAP.md'));
    }

    // Fails without: 0.5.0's own heading and its first sentence under it, and the roadmap's part of v0.5.0 taken away.
    public function test_the_changelog_dates_0_5_0_and_the_roadmap_names_it_no_more()
    {
        $this->assertStringContainsString("\n\n## [0.5.0] - 2026-12-14\n\nEvents start flows: ", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.5.0: ', $this->page('ROADMAP.md'));
    }

    public function test_the_changelog_dates_0_4_3_and_the_roadmap_names_it_no_more()
    {
        // Fails without: 0.4.3's own heading, with what is new first under it.
        $this->assertStringContainsString("\n\n## [0.4.3] - 2026-12-13\n\nThe Schedules page keeps its table in a narrower window", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.4.3: ', $this->page('ROADMAP.md'));
    }

    public function test_the_changelog_dates_0_4_2_and_the_roadmap_names_it_no_more()
    {
        // Fails without: 0.4.2's own heading, with what is new first under it.
        $this->assertStringContainsString("\n\n## [0.4.2] - 2026-12-13\n\nThe dashboard fits a phone.", $this->page('CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.4.2: ', $this->page('ROADMAP.md'));
    }

    public function test_the_changelog_dates_0_4_1_and_the_roadmap_names_it_no_more()
    {
        // Fails without: 0.4.1's own heading, with what is new first under it.
        $this->assertStringContainsString("\n\n## [0.4.1] - 2026-12-13\n\nThe dashboard has a Schedules page: the times of every flow in one list, and whether the scheduler that starts them runs.\n", $this->page('CHANGELOG.md'));
        // Fails without: the roadmap's part of v0.4.1 taken away, since the page says what comes next.
        $this->assertStringNotContainsString('### v0.4.1: ', $this->page('ROADMAP.md'));
        // Fails without: the run started once, which that part named, kept among what has no version yet.
        $this->assertStringContainsString("\n- **A run started once,** at a day and hour you set.\n", $this->between('## Later', '## Have a say', 'ROADMAP.md'));
    }

    public function test_the_changelog_dates_0_4_0_and_the_pages_speak_of_it_as_released()
    {
        // Fails without: 0.4.0's own heading, with what to do before updating first under it.
        $this->assertStringContainsString("\n\n## [0.4.0] - 2026-12-12\n\nA flow can now stop to wait for a person's yes or no, or for a time, and go on later.\n\n### Before you update\n", $this->page('CHANGELOG.md'));
        // Fails without: the roadmap's part of v0.4.0 taken away, since the page says what comes next.
        $this->assertStringNotContainsString('### v0.4.0: ', $this->page('ROADMAP.md'));
        // Fails without: the front page saying that a flow can wait.
        $this->assertStringContainsString("A flow can also stop and wait for a person's yes or no, or for a set time, and go on later.", $this->between('## What it does', '## What it does not do yet'));
    }

    public function test_the_changelog_says_that_0_3_3_needs_nothing_run_after_updating()
    {
        // Fails without: the note under 0.3.3's own heading. The release changes no built file and adds no migration.
        $this->assertStringContainsString("\n## [0.3.3] - 2026-12-12\n\nThis release adds an example flow and rewrites the documentation. The package runs as before, and there is nothing to run after updating.\n", $this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md'));
    }

    public function test_the_changelog_says_what_to_run_after_updating_to_0_3_2_and_the_roadmap_no_longer_plans_it()
    {
        // Fails without: the note under 0.3.2's own heading, where it stood under Unreleased, and the roadmap's section
        // of v0.3.2 taken away once it is released: the page says what comes next.
        $this->assertStringContainsString("\n## [0.3.2] - 2026-12-11\n\nAfter updating, run `php artisan plexus:install`", $this->between('## [Unreleased]', '## [0.3.1]', 'CHANGELOG.md'));
        $this->assertStringNotContainsString('### v0.3.2: ', $this->page('ROADMAP.md'));
    }

    /** What an application that updates to 0.4.0 reads beside the changelog. */
    private function updating(): string
    {
        return $this->between('## Updating to 0.4.0', "\n## ", 'docs/reference/installation.md');
    }

    public function test_the_changelog_says_first_what_may_spend_then_what_to_run_and_the_installation_page_the_rest()
    {
        // Fails without: the numbered list a host reads before it updates, the money first and then both commands, the gate and the status, and the link to the rest.
        $before = $this->between('## [0.4.0]', "\n### Added", 'CHANGELOG.md');
        $this->assertSame(1, preg_match('/^1\. (.+)\n2\. (.+)\n3\. (.+)\n4\. (.+)\n\n.*\(docs\/reference\/installation\.md#updating-to-040\)/m', $before, $steps));
        foreach (['`PLEXUS_QUEUE_CONNECTION` is set but empty, `false` or `0`', 'Laravel 13\'s queue routes', 'take away the schedules and the webhook tokens you do not want started'] as $said) {
            $this->assertStringContainsString($said, $steps[1]);
        }
        $this->assertStringContainsString('run `php artisan plexus:install` and `php artisan migrate`, at a quiet hour', $steps[2]);
        $this->assertStringContainsString('Define the gate `approvePlexus`', $steps[3]);
        $this->assertStringContainsString('Let the new status `waiting` through', $steps[4]);

        // Fails without: what the old pages show to a host that runs the migration alone.
        $updating = $this->updating();
        $this->assertStringContainsString('Without it the old pages stay. They show a run that waits as if it had been answered with nothing, so nobody can answer it there.', $updating);

        // Fails without: the installation page saying that an empty PLEXUS_QUEUE_CONNECTION starts what it refused and spends; and the guide saying so.
        // Neither keeps schedules and webhooks off by another connection, which would move a host's own queued runs.
        $this->assertStringContainsString('- `PLEXUS_QUEUE_CONNECTION` is set but empty, or set to `false` or `0`. It now names your application\'s default queue connection (`queue.default`)', $updating);
        $this->assertStringContainsString('Do not set the variable to another connection to keep them off. The runs your own code asks for with `Plexus::queue()` go to that connection too, and on `sync` they play, and spend, inside the call', $updating);
        $this->assertStringNotContainsString('set the variable to a connection no worker plays', $updating);
        $worker = $this->between('### A queue worker for Plexus', 'Run a worker for that connection and queue:', 'docs/guides/background-runs.md');
        $this->assertStringContainsString('an empty `PLEXUS_QUEUE_CONNECTION` included', $worker);
        $this->assertStringContainsString('a flow that calls a model spends money', $worker);
        $this->assertStringContainsString('To keep them off, take the schedule or the webhook\'s tokens away, turn the trigger off', $worker);
        $this->assertStringContainsString('Setting the variable to a connection no worker plays does not keep them off safely. The runs your own code asks for with `Plexus::queue()` go to that connection too', $worker);
        $this->assertStringNotContainsString('or set the variable to a connection no worker plays', $worker);
    }

    // Fails without: the guide, the installation page's note on updating and the changelog's line saying a host's queue route is the connection asked of a job.
    public function test_the_pages_say_a_queue_route_is_the_connection_asked_of_a_job()
    {
        $worker = $this->between('### A queue worker for Plexus', 'Run a worker for that connection and queue:', 'docs/guides/background-runs.md');
        $this->assertStringContainsString('with Laravel 13\'s `Queue::route()` or `Queue::forward()`. Where the setting is `null`, the connection asked for that job is then the one the route names.', $worker);
        $updating = $this->updating();
        $this->assertStringContainsString('The connection the route names is now the one asked', $updating);
        $this->assertStringContainsString('Plexus now refuses a route to `sync`, or to another connection that plays nothing later', $updating);
        $this->assertStringContainsString('Laravel 12 has no queue routes, and nothing changes there.', $updating);
        // The remedy after both cases, so that it covers the route as well as the empty variable.
        $this->assertGreaterThan(strpos($updating, '`Queue::forward()`'), strpos($updating, 'A schedule and a webhook start runs with no one pressing anything, so take away'));
        $this->assertStringContainsString('now asks that connection whether a worker plays the job. It used to ask the default one. A route to `sync` is now refused', $this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md'));
    }

    public function test_the_budget_counts_each_step_to_the_day_it_started()
    {
        // Fails without: the budget's paragraph and the changelog's line, under what is not released yet, on a step's cost counted to the day the step started
        $this->assertStringContainsString('each step counts to the day and the month it started in', $this->between('### Budget', '### Breaker', 'docs/guides/fences.md'));
        $unreleased = $this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md');
        $this->assertStringContainsString("\n- A flow's budget now counts each step's cost to the day and the month the step started in. It used to count a run's whole cost to the day the run started, so a run that crosses midnight is now split between the two days.", $unreleased);
        $this->assertStringContainsString('- A run that waits and goes on days later counts each step it takes after the wait to the day that step started.', $this->between('### Budget', '### Breaker', 'docs/guides/fences.md'));
    }

    // Fails without: the pages a host reads true to the sentences the code writes.
    public function test_the_pages_say_what_a_wait_stores_and_quote_what_the_code_writes()
    {
        // What a run records: the status, a run's three new columns, the failures a wait writes and the waits' table.
        $records = $this->between('## What a run records', "\n## ", 'docs/reference/run-records.md');
        $this->assertStringContainsString('its `status` (`queued`, `running`, `waiting`, `done`, `failed` or `refused`;', $records);
        foreach (['resumed_at', 'origin_run_id', 'origin_depth'] as $column) {
            $this->assertStringContainsString("`{$column}`", $records);
        }
        $row = function (string $failure) use ($records): string {
            $this->assertSame(1, preg_match('/^\| `'.$failure.'` \|.*$/m', $records, $found), "The failure table has no row {$failure}.");

            return $found[0];
        };
        $this->assertStringContainsString(Wait::stoppedBy('<name>'), $row(RunFailure::STOPPED));
        foreach ([Wait::ON_A_THREAD, Wait::NOT_MIGRATED, Run::GONE] as $sentence) {
            $this->assertStringContainsString($sentence, $row(RunFailure::NODE));
        }
        $this->assertStringContainsString(Wait::NO_QUEUE, $row(RunFailure::QUEUE));
        $refusedAsItWentOn = 'The fences refused the run as it went on ({reason}).';
        $this->assertStringContainsString($refusedAsItWentOn, $records);
        $this->assertStringContainsString(str_replace('{reason}', '{$refusal->reason}', $refusedAsItWentOn), file_get_contents(__DIR__.'/../../src/Queued/WaitingRuns.php'));
        $this->assertStringContainsString('the step\'s `duration_ms` is null', $records);
        $this->assertStringContainsString('`plexus_waits`', $records);
        foreach (array_column(Schema::getColumns('plexus_waits'), 'name') as $column) {
            $this->assertStringContainsString("\n| `{$column}` | ", $records);
        }

        // The tick's lines of the waits, as the command writes them, in the housekeeping page and the console's row.
        $tick = file_get_contents(__DIR__.'/../../src/Console/RunSchedules.php');
        $housekeeping = $this->between('## Housekeeping', "\n## ", 'docs/reference/housekeeping.md');
        $console = $this->between('| `php artisan plexus:schedule` |', "\n", 'docs/reference/console.md');
        foreach ([
            'Closed {n} wait(s) whose time had passed.' => "{\$swept['closed']}",
            'Handed {n} wait(s) to the queue again.' => "{\$swept['sent']}",
            'Left {n} wait(s) unsent: the queue would play a run inside the scheduler. Set a queue connection a worker plays.' => "{\$swept['held']}",
            'The waits could not be swept: {error}' => null,
        ] as $template => $count) {
            $this->assertStringContainsString(str_replace(['{n}', '{error}'], [(string) $count, '{$this->brief('], $template), $tick);
            $said = '`'.str_replace(['{n}', '{error}'], ['N', '<error>'], $template).'`';
            $this->assertStringContainsString($said, $housekeeping);
            $this->assertStringContainsString($said, $console);
        }
        $this->assertStringContainsString('wake the runs whose wait has ended', $tick);
        $this->assertStringContainsString('wakes the runs whose wait has ended', $console);

        // What prune does with a run that waits, and with one taken on after a wait.
        $this->assertStringContainsString('A run that waits at a node (`waiting`) is neither closed as abandoned nor deleted, at any age', $housekeeping);
        $this->assertStringContainsString('A host whose flows wait schedules it even when it has no schedule', $housekeeping);
        // A run stopped after a wait is kept until the retention after its stop.
        $this->assertStringContainsString('- A run stopped after a wait (failure `stopped`) is deleted only once its stop, its `finished_at`, is older than that too, however long it waited.', $housekeeping);
        $this->assertStringContainsString('A run stopped after a wait is kept until `retention_days` after its stop.', $this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md'));
        $this->assertStringNotContainsString('is deleted at the next prune', $housekeeping.$this->page('CHANGELOG.md'));
        $prune = $this->between('| `php artisan plexus:prune` |', "\n", 'docs/reference/console.md');
        $this->assertStringContainsString('It never deletes a run that waits at a node', $prune);

        // What a host hears.
        $events = $this->between('**The event.**', '**From the console.**', 'docs/guides/background-runs.md');
        $this->assertStringContainsString('`RunEnded` is raised for every run that ends after a wait, whoever started it', $events);
        $this->assertStringContainsString('`NeuroMomentum\Plexus\Events\RunWaiting`', $events);
        $this->assertStringNotContainsString('a host with the tick in its scheduler and nothing due is told nothing', $this->page('docs/guides/schedules.md'));

        // A late stop's refusal as the code words it, the job that takes a run on, and what an abandoned run keeps.
        $lateStop = 'a stop of a run that no longer waits throws `InvalidArgumentException`, "Only a run that waits can be stopped."';
        $this->assertSame('Only a run that waits can be stopped.', Wait::NOT_WAITING);
        $this->assertStringContainsString('Wait::NOT_WAITING', file_get_contents(__DIR__.'/../../src/Queued/WaitingRuns.php'));
        $this->assertStringContainsString(ucfirst($lateStop), $events);
        // Fails without: which of the two exceptions a late stop gets, in the guide, and the changelog telling a host to catch both.
        $this->assertStringContainsString('Which of the two a late stop throws depends on when the `Run` you pass was read: one read while it still waited gives `WaitAnswered`. Catch both.', $events);
        $this->assertStringContainsString('a late stop throws either that or `InvalidArgumentException`, so catch both', $this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md'));
        $this->assertStringContainsString('The job is `NeuroMomentum\Plexus\Jobs\ResumeRun`, with one try,', $events);
        $this->assertSame(30, QueuedRuns::SLACK_SECONDS);
        $this->assertStringContainsString('plus 30.', $events);
        $this->assertStringContainsString('keeps the `duration_ms` and `cost_usd` written at its wait', $records);
        $this->assertStringContainsString('as `plexus:prune` does once `abandoned_minutes` have passed. A run taken on after a wait is left to the `ResumeRun` job that took it on', $this->page('docs/guides/background-runs.md'));
        // A stop of a run whose wait is closed and not taken on: the answer kept, and the first of the stop and the job.
        $this->assertStringContainsString('It also stops a run whose wait is closed and which no job has taken on yet (no queue has played the job yet, or none plays it). Such a wait keeps its answer, and the stop\'s note is not kept.', $events);
        $this->assertStringContainsString('The first of the stop and the job that takes the run on wins the run. A job that comes after a stop takes nothing.', $events);
        $this->assertStringNotContainsString('still waits after its wait was answered', $events.$this->page('CHANGELOG.md'));
        $this->assertStringContainsString('A run stopped once its wait was closed, before a job took it on, keeps that answer here.', $records);
        $this->assertStringContainsString('`again()` is asked when a job takes the run, and when a job takes a run on after a wait', $this->page('docs/guides/background-runs.md'));

        // The fences: a waiting run's slot, and a play longer than the budget reads back.
        $fences = $this->page('docs/guides/fences.md');
        $this->assertStringNotContainsString('however long they wait', $fences);
        $this->assertStringContainsString('while their start is within the last `per_hours`', $fences);
        $this->assertSame(24, (new \ReflectionClassConstant(Spend::class, 'PLAY_HOURS'))->getValue());
        $this->assertStringContainsString('A play that goes on for more than 24 hours without a wait may therefore not be counted whole.', $fences);
        $this->assertStringContainsString('leaves out the steps it takes in a day that began more than 24 hours after it started', $fences);
        $this->assertStringContainsString('what that node spends as it goes on (its `resume()`) counts to the day its step started', $fences);

        // The installation page: the migration, its locks database by database, and the rollback's one command.
        $unreleased = $this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md');
        $updating = $this->updating();
        $this->assertStringContainsString('`2026_12_11_000001_create_plexus_waits_and_add_resumed_at_to_plexus_runs` makes one table, `plexus_waits`, and adds three columns at the end of `plexus_runs`', $updating);
        foreach (['- On MariaDB', '- On MySQL', '- On PostgreSQL', '- On SQLite'] as $database) {
            $this->assertSame(1, substr_count($this->page('docs/reference/installation.md'), "\n{$database}"), "The locks of the waits' migration are said once: {$database}.");
            $this->assertStringContainsString("\n{$database}", $updating);
        }
        $this->assertStringContainsString('a run that reaches a wait fails with "'.Wait::NOT_MIGRATED.'"', $updating);
        $this->assertStringContainsString('run `php artisan cache:forget plexus:waits-table`', $updating);
        // Fails without: the rollback's sentences naming all that throws with a stale key, here and in the settings guide.
        $this->assertStringContainsString('- a run of a flow with `limits` or a budget, which is not stored;', $updating);
        $this->assertStringContainsString("- `plexus:prune`;\n- a queued run's job that the queue gives up, whose run is not closed as abandoned;", $updating);
        $this->assertStringContainsString('- `plexus:prune`, which throws it at its first statement that names `resumed_at`.', $this->page('docs/guides/settings.md'));
        $this->assertStringContainsString('- A queued run\'s job that the queue gives up (`RunQueued`\'s `failed()`), which throws it too. Its run is not closed as abandoned.', $this->page('docs/guides/settings.md'));
        // Fails without: what to do with the runs that wait before a rollback takes their waits away, and what else throws with a stale key.
        foreach ([$updating, $this->page('docs/guides/settings.md')] as $text) {
            $this->assertStringContainsString('answer or stop every run that waits', $text);
            $this->assertStringContainsString('`GET api/runs/{id}`, `GET api/waits` and the sweep of `plexus:schedule`', $text);
        }
        // Fails without: the warning to code that takes every status but `done` for a failure.
        $this->assertStringContainsString('would otherwise start, and pay for, a second run while the first still waits', $unreleased);
        foreach (['`approval`', '`delay`'] as $type) {
            $this->assertStringContainsString($type, $unreleased);
        }
        // Fails without: what a tick costs a host each minute, the record of its start among it, as ScheduleCommandTest counts it.
        $this->assertStringContainsString('A tick with nothing due makes five statements. It records in `plexus_ticks` when it started,', $housekeeping);
        $this->assertStringContainsString('With the `database` cache store it makes five statements more', $housekeeping);
        $this->assertStringContainsString('`plexus:failure-mails-table`', $housekeeping);

        // The interface a node type waits by, where a host reads how to write one and in the changelog.
        foreach ([$this->page('docs/reference/extending.md'), $unreleased] as $text) {
            $this->assertStringContainsString('`NeuroMomentum\Plexus\Nodes\Waits`', $text);
            $this->assertStringContainsString('`resume()`', $text);
        }
        // Fails without: the moment a node gives in any time zone, where a host reads how to write one that waits.
        $this->assertStringContainsString('`$until` may be in any time zone: the wait is due at that moment.', $this->page('docs/reference/extending.md'));
    }

    // Fails without: the guide saying where the run's stored state is left out, and that a queued listener of RunWaiting carries it.
    public function test_the_waiting_guide_says_where_the_runs_stored_state_goes()
    {
        $guide = $this->page('docs/guides/waiting.md');
        $this->assertStringContainsString("A wait from `Plexus::waiting()` comes without its `context`, the run's stored state, and the JSON of any wait leaves it out.", $guide);
        $this->assertStringContainsString("A queued listener puts the whole event in the queue's payload, the run's stored state with it, so keep the listener plain and let it dispatch a job of your own with the run's id.", $guide);

        $this->fake($this->drafted('Draft one.'));
        $this->news();
        $raised = null;
        Event::listen(function (RunWaiting $event) use (&$raised) {
            $raised = $event;
        });
        $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);

        // What Laravel puts in a queue's payload for a queued listener: the job with the event in it, serialized.
        $state = $raised->wait->getAttributes()['context'];
        $this->assertStringContainsString('Draft one.', $state);
        $this->assertStringContainsString($state, serialize(clone new CallQueuedListener('App\\Listeners\\Tell', 'handle', [$raised])));
    }

    // Fails without: the sample of a host's own RunWaiting listener, beside Plexus's mail.
    public function test_the_waiting_guides_listener_sample_tells_another_channel_of_a_person_alone()
    {
        Log::spy();
        $this->fake($this->drafted('Draft one.'));
        $this->news();
        $this->later();

        eval($this->sample('run-waiting-listener'));
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);
        $this->assertSame('waiting', $this->app->make(Plexus::class)->run('later', [])->status);

        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context = []) => $message === 'A run waits for an answer'
            && $context === ['question' => 'Publish this?', 'link' => 'http://localhost/plexus/runs/'.$run->getKey()]);
    }

    // Fails without: the sample that answers a wait from PHP.
    public function test_the_waiting_guides_answer_sample_answers_the_wait()
    {
        Bus::fake([ResumeRun::class]);
        $this->fake($this->drafted('Draft one.'));
        $this->news();
        // With nothing waiting the sample does nothing.
        eval($this->sample('answer-a-wait'));
        $asked = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);

        eval($this->sample('answer-a-wait'));

        $wait = $this->waitOf($asked);
        $this->assertSame(['no', 'Shorter.', 'editor@example.com'], [$wait->answer, $wait->note, $wait->answered_by]);
        $this->assertSame([$asked->getKey(), 'waiting'], [$run->getKey(), $run->status]);
        Bus::assertDispatchedTimes(ResumeRun::class, 1);
    }

    // Fails without: the guide's part on a run that waits for a run it called, and the pages that say when such a wait is closed.
    public function test_the_pages_say_how_a_run_waits_for_a_run_it_called()
    {
        $part = $this->between('### A run that waits for a run it called', "\n### ", 'docs/guides/waiting.md');
        foreach ([
            '`'.WaitKind::RUN.'`', '`'.WaitAnswer::ENDED.'`', '`RunWaiting`', '`Plexus::waiting()`', 'Nobody answers it', 'mails nobody', '`Plexus::stop()`',
            '`The called run is no longer stored.`',
        ] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        $this->assertStringContainsString("'The called run is no longer stored.'", file_get_contents(__DIR__.'/../../src/Nodes/SubflowNode.php'));

        $this->assertStringContainsString('(../guides/waiting.md#a-run-that-waits-for-a-run-it-called)', $this->between('### `subflow`', "\n| Key |", 'docs/reference/node-types.md'));
        foreach (['docs/guides/schedules.md' => 'Closed {n} wait(s)', 'docs/reference/housekeeping.md' => 'It closes each wait'] as $page => $line) {
            $this->assertSame(1, preg_match('/^- `?'.preg_quote($line, '/').'.+$/m', $this->page($page), $closes));
            $this->assertStringContainsString('`'.WaitAnswer::ENDED.'`', $closes[0]);
        }
        $this->assertSame(1, preg_match('/^\| `shown` \| (.+) \|$/m', $this->page('docs/reference/run-records.md'), $shown));
        $this->assertStringContainsString('the id of the called run', $shown[1]);
    }

    // Fails without: the limit and its setting named in the guide.
    public function test_the_waiting_guide_says_how_much_text_the_mail_holds_and_where_that_is_changed(): void
    {
        $part = $this->between('### Telling someone', "\n### ", 'docs/guides/waiting.md');

        foreach (['`waits.shown_characters`', '20,000', '"The most a wait\'s mail shows, in characters"', '`Approval needed: <flow name>, answer by <time>`', '09:00 UTC'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        $this->assertStringNotContainsString('2,000 characters', $part);
        $this->assertSame(20000, Options::SHOWN_CHARACTERS);
    }

    // Fails without: the three things a host must know before updating.
    public function test_the_changelog_tells_a_host_what_the_approval_mail_changes_before_updating(): void
    {
        // By its first sentence, since the release renames the heading.
        $entry = $this->between('The mail about a run that waits for a person shows up to 20,000 characters', "\n## ", 'CHANGELOG.md');
        $this->assertStringContainsString('There is no migration.', $entry);
        $this->assertStringContainsString('`php artisan view:clear`', $entry);

        $this->assertSame(1, preg_match('/^### Before you update\n(.*?)^### Added$/ms', $entry, $before));
        foreach (['`A run of <flow name> waits for your answer`', '`Approval needed: <flow name>, answer by <day month hour:minute>`', '20,000', '`waits.shown_characters`', '`shown`', '`cut`'] as $said) {
            $this->assertStringContainsString($said, $before[1]);
        }
    }

    // Fails without: the path of a view the publish tag does not copy.
    public function test_the_docs_tell_a_host_where_its_own_views_of_the_mails_go(): void
    {
        foreach ([
            'docs/guides/waiting.md' => ['waiting.blade.php', 'waiting_text.blade.php', 'mail/layout.blade.php'],
            'docs/guides/background-runs.md' => [
                'failed.blade.php', 'failed_text.blade.php', 'failures.blade.php', 'failures_text.blade.php',
            ],
            'docs/reference/housekeeping.md' => ['digest_text.blade.php'],
        ] as $page => $views) {
            $text = $this->page($page);
            foreach ($views as $view) {
                $this->assertStringContainsString("resources/views/vendor/plexus/{$view}", $text);
                $this->assertFileExists(__DIR__."/../../resources/views/{$view}");
            }
        }
    }

    // Fails without: the waiting guide, and the parts of the other pages that say what a wait refuses, as the code words it.
    public function test_the_pages_quote_what_the_waits_say_as_the_code_writes_them()
    {
        $guide = $this->page('docs/guides/waiting.md');
        foreach ([
            Graph::CHAT_CANNOT_WAIT, Wait::ON_A_THREAD, Wait::NO_QUEUE, Wait::stoppedBy('<name>'), '`approvePlexus`', '`php artisan plexus:schedule`',
            '`NeuroMomentum\Plexus\Events\RunWaiting`', '`waiting`', '`stopped`', '`waits.to`', '`PLEXUS_WAITS_TO`', '`plexus.middleware`',
            '(evaluating.md#the-case-set)', '(../reference/node-types.md#approval)', '(../reference/node-types.md#delay)',
        ] as $said) {
            $this->assertStringContainsString($said, $guide);
        }
        // The graph shown is one the package takes.
        $graph = Graph::fromArray(json_decode($this->marked('graph')['news'][1], true, flags: JSON_THROW_ON_ERROR), $this->app->make(Registry::class));
        $this->assertSame(['approval', 'delay'], array_values(array_intersect(['approval', 'delay'], array_column($graph->toArray()['nodes'], 'type'))));

        // The figures the pages write out.
        $this->assertSame([2000, 200, 5], [Digest::CUT, RunResource::CUT, WaitResource::LATE_MINUTES]);

        $cases = $this->between('### The case set', '### The checks', 'docs/guides/evaluating.md');
        $this->assertStringContainsString('`approvals`', $cases);
        $this->assertStringContainsString(CaseAnswers::noneLeft('<node>'), $cases);
        // The case shown is one a set of its group takes, its examples and answers with it.
        CaseSet::fromArray(['groups' => ['publishing' => ['kind' => 'quality']], 'cases' => [json_decode($this->marked('case')['answered'][1], true, flags: JSON_THROW_ON_ERROR)]], $this->app->make(Registry::class));

        $part = $this->between('### What waits', "\n### ", 'docs/guides/dashboard.md');
        $controller = file_get_contents(__DIR__.'/../../src/Http/Controllers/WaitsController.php');
        foreach (['answer must be yes or no.', 'note must be text.'] as $sentence) {
            $this->assertStringContainsString("'{$sentence}'", $controller);
            $this->assertStringContainsString("`{$sentence}`", $part);
        }
        Gate::define('viewPlexus', fn ($user = null) => true);
        $kind = $this->getJson('/plexus/api/waits?kind=other')->assertStatus(422)->json('message');
        $this->assertSame('kind must be person, time or run.', $kind);
        $this->assertStringContainsString("`{$kind}`", $part);
        foreach ([
            '`GET api/waits`', '`POST api/waits/{id}/answer`', '`POST api/runs/{id}/stop`', '`can.approve`', '`newest`',
            WaitsController::NO_NAME, WaitsController::NO_NAME_TO_STOP, Wait::NO_NOTE, Wait::NOT_A_PERSONS, Wait::NOT_WAITING, Overruling::NOTE_TOO_LONG, "wait must be a wait's id.",
            str_replace('7', '<n>', WaitResource::late(7)),
        ] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        // Fails without: a key of the called run that the answer holds and the page does not name.
        $this->assertStringContainsString('`{'.implode(', ', array_keys($this->app->make(WaitResource::class)->runs(collect(), [1])[1])).'}`', $part);
        // Fails without: which 409 a late stop gets, and that a stop before a job takes the run on still succeeds.
        $this->assertStringContainsString('- 409 `'.Wait::NOT_WAITING.'`, with `message` alone, for a stop of a run that was stopped already or that a job has taken on.', $part);
        $this->assertStringContainsString('A stop after an answer, the limit, the time or the end of the called run succeeds with 200 until a job takes the run on.', $part);

        $this->assertStringContainsString(Graph::CHAT_CANNOT_WAIT, $this->page('docs/reference/node-types.md'));
        // Fails without: the gate a host that updates must define, beside the other gates' and in the changelog's note.
        $this->assertStringContainsString('must define `approvePlexus`', $this->between('### Who may open it', '### Where it lives', 'docs/guides/dashboard.md'));
        $unreleased = $this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md');
        foreach (['`approvals`', '`GET api/waits`', '`POST api/waits/{id}/answer`', '`POST api/runs/{id}/stop`', '`PLEXUS_WAITS_TO`', '(docs/guides/waiting.md)'] as $said) {
            $this->assertStringContainsString($said, $unreleased);
        }
    }

    // Fails without: the box of a wait for a called run in the dashboard's guide, by the heading and the sentences the page writes, and the line of the runs list.
    public function test_the_dashboard_page_says_what_a_run_that_waits_for_a_called_run_shows_as_the_page_writes_it(): void
    {
        $dashboard = __DIR__.'/../../resources/dashboard/src/';
        $waits = file_get_contents($dashboard.'runs/waits.ts');
        $box = $this->between('**The box of a wait.**', "\n\n**The count beside Runs.**", 'docs/guides/dashboard.md');

        foreach (["run: 'Waiting for a run'" => '"Waiting for a run"', '`Open run ${id}`' => '"Open run 5411"', '`Run ${id}, which it waits for, is stopped too.`' => '"Run 5411, which it waits for, is stopped too."'] as $written => $quoted) {
            $this->assertStringContainsString($written, $waits);
            $this->assertStringContainsString($quoted, $box);
        }
        $this->assertStringContainsString('`When this run ends, run ${awaitedBy} goes on: by out when it ended done, by failed when it was stopped or failed.`', file_get_contents($dashboard.'runs/called.ts'));
        $this->assertStringContainsString('"When this run ends, run 5410 goes on: by out when it ended done, by failed when it was stopped or failed."', $box);
        $this->assertStringContainsString('"for run 5411"', $this->between('**Statuses of runs.**', "\n\n", 'docs/guides/dashboard.md'));
    }

    // Fails without: the guide's part on a case's `subflows`, with a case a set takes, and the changelog's line of it.
    public function test_the_guide_says_what_an_evaluation_does_with_a_called_flow()
    {
        $case = json_decode($this->marked('case')['called'][1] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        CaseSet::fromArray(['groups' => ['thanking' => ['kind' => 'quality']], 'cases' => [$case]], $this->app->make(Registry::class));
        $this->assertSame(['note' => ['refused']], $case['subflows']);

        $part = $this->between('**What a called flow answers.**', 'The forms of a case and of the set keep', 'docs/guides/evaluating.md');
        foreach ([
            'an evaluation plays the called version for real', "The called flow's fences are not asked",
            "Its cost is part of the evaluation's cost and counts towards the spending limit.",
            '`'.CaseAnswers::SAID.'`', "A case's `approvals` and `subflows` hold for the whole play",
            'An answer for a node id serves every version of the play that has a node of that id',
        ] as $said) {
            $this->assertStringContainsString($said, $part);
        }

        // The whole page, since a release moves the line from Unreleased under its own heading.
        $this->assertStringContainsString('says so in its key `subflows`', $this->page('CHANGELOG.md'));
    }

    // Fails without: both versions whose approvals the form of a case asks, those of the flows they call, and what a saved answer does, in the two guides
    public function test_the_guides_say_whose_approvals_the_form_of_a_case_asks()
    {
        $part = $this->between('In the dashboard, the form of a case has a part "What the person answers"', "\n", 'docs/guides/evaluating.md');
        foreach ([
            "when the flow's active version or its newest one has an `approval`, or a flow that it calls, at any depth, has one",
            'the `approval` nodes of the active version and, after them, those of the newest version that the active one lacks',
            'are not drawn in the form and are kept as they are',
            'Saving an answer changes the case set, so the evaluations stored before no longer count',
        ] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        $this->assertStringNotContainsString('no active version', $part);
        $this->assertStringContainsString(
            "When the flow's active version or its newest one has an `approval`, or a flow that it calls, at any depth, has one, the form also asks \"What the person answers\" there",
            $this->between('The form holds no box of JSON.', "\n", 'docs/guides/dashboard.md'),
        );
    }

    // Fails without: the guide's part on what the case form and the dialog show of a called flow, in the words the dashboard shows.
    public function test_the_guide_shows_a_cases_called_flows_in_the_dashboards_own_words()
    {
        $source = __DIR__.'/../../resources/dashboard/src/';
        $part = $this->between('the form of a case has a part "What a called flow answers"', "\n", 'docs/guides/evaluating.md');
        foreach (['What a called flow answers', 'Add a result', 'Refused', 'Failed', 'Remove'] as $words) {
            $this->assertStringContainsString("'{$words}'", file_get_contents($source.'cases/subflows.ts'), "The dashboard no longer says: {$words}");
            $this->assertStringContainsString($words, $part);
        }

        foreach (['for real and outside its fences, unless its case says how that call ends.', "What that costs is part of this evaluation's cost and of its limit."] as $words) {
            $this->assertStringContainsString($words, file_get_contents($source.'evaluations/evaluate.ts'), "The dashboard no longer says: {$words}");
            $this->assertStringContainsString($words, $this->page('docs/guides/evaluating.md'));
        }
    }

    // Fails without: the dashboard's guide saying that a case, its examples and the judge are filled with fields and choices, in the words the pages show.
    public function test_the_dashboards_guide_says_a_case_is_filled_with_no_json()
    {
        $part = $this->between('The form holds no box of JSON.', "\n", 'docs/guides/dashboard.md');
        $source = __DIR__.'/../../resources/dashboard/src/';
        $shown = fn (string $file) => file_get_contents($source.$file);

        foreach ([
            'The nodes and ports are those of version 3, the newest version of the flow.',
            'This flow has no version yet.',
            '"Ended at"',
            '"The way the run went"',
            '"What the answer also holds"',
            '"What the earlier turns answered"',
            '"What the flow asked, from"',
            '"Outputs it is not asked about"',
            '"Add an address"',
            'This is not an e-mail address.',
        ] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        foreach (['Its other options', 'More of the output as JSON', "The model's other fields"] as $gone) {
            $this->assertStringNotContainsString($gone, $part);
        }
        $this->assertStringContainsString('are those of version', $shown('cases/graph.ts'));
        $this->assertStringContainsString('This flow has no version yet.', $shown('cases/graph.ts'));
        $this->assertStringContainsString('Add an address', $shown('components/AddressRows.vue'));
        $this->assertStringContainsString('This is not an e-mail address.', $shown('components/AddressRows.vue'));
    }

    // Fails without: the evaluating guide and the extending reference saying how a check's fields are drawn on a case.
    public function test_the_evaluating_guide_says_the_fields_of_each_check()
    {
        $guide = $this->page('docs/guides/evaluating.md');
        $extending = $this->page('docs/reference/extending.md');

        foreach ([
            'In the dashboard, a check\'s options are drawn by its fields',
            'This check asks for no options.',
            'The options it must be given',
            'Others it is given',
            '"Add an option" is drawn only for a check that says no fields and has a validator',
            '"Also stored in this check"',
        ] as $said) {
            $this->assertStringContainsString($said, $guide);
        }
        $this->assertStringContainsString('On a case, a check\'s fields are drawn as a guard\'s are on a node', $extending);
        $this->assertStringContainsString('Also stored in this check', $extending);
        $this->assertStringNotContainsString('Its other options', $guide);
    }

    // Fails without: the guide naming what the dashboard shows by the words it shows.
    public function test_the_waiting_guide_shows_the_dashboard_in_its_own_words()
    {
        $part = $this->between('### In the dashboard', "\n### ", 'docs/guides/waiting.md');
        $this->assertStringContainsString('](../images/waiting.png)', $part);
        $this->assertStringContainsString('`approvePlexus`', $part);

        $source = __DIR__.'/../../resources/dashboard/src/';
        foreach ([
            'Stop this run' => 'runs/waits.ts',
            'Keep waiting' => 'runs/waits.ts',
            'You can read this, but only someone allowed to approve can answer or stop it.' => 'runs/waits.ts',
            'The run goes on within a minute.' => 'runs/waits.ts',
            'Waiting' => 'runs/names.ts',
            'People and time' => 'graph/builtIn.ts',
            'What the person answers' => 'cases/approvals.ts',
            'A wait for a person is mailed to' => 'settings/page.ts',
        ] as $words => $file) {
            $this->assertStringContainsString("'{$words}'", file_get_contents($source.$file), "The dashboard no longer says: {$words}");
            $this->assertStringContainsString("\"{$words}\"", $part);
        }
        $this->assertStringContainsString('`php artisan plexus:schedule`', $part);

        // How often what waits is read again, and how long the buttons rest, in the guide and on the dashboard's page.
        $this->assertStringContainsString('export const WAIT_POLL_MS = 30_000', file_get_contents($source.'runs/waitCount.ts'));
        $this->assertStringContainsString('const REST_MS = 1000', file_get_contents($source.'components/WaitBox.vue'));
        foreach ([$part, $this->between('### What waits', "\n### ", 'docs/guides/dashboard.md')] as $text) {
            $this->assertStringContainsString('every 30 seconds', $text);
            $this->assertStringContainsString('for a second', $text);
        }

        // Fails without: what the reads of the count do to a host's logs and sessions, said where it updates and where it reads of the count.
        foreach ([$this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md'), $this->between('### What waits', "\n### ", 'docs/guides/dashboard.md')] as $text) {
            $this->assertStringContainsString('whether or not a flow waits', $text);
            $this->assertStringContainsString('a session with a sliding lifetime', $text);
            $this->assertStringContainsString('an absolute limit', $text);
        }

        // The Laravel 12 copy of the suite holds no browser specs, so the spec is read only where the directory is.
        if (is_dir(__DIR__.'/../../resources/dashboard/e2e')) {
            $this->assertStringContainsString("'waiting.png'", file_get_contents(__DIR__.'/../../resources/dashboard/e2e/docs-shots.spec.ts'));
        }
    }

    // Fails without: the waiting guide's part on the hour that comes twice, where a limit is applied early.
    public function test_the_waiting_guide_says_what_the_hour_that_comes_twice_does_to_a_wait()
    {
        $part = $this->between('### The hour that comes twice in autumn', "\n### ", 'docs/guides/waiting.md');
        $this->assertStringContainsString('In Vilnius on 25 October 2026 the hour from 03:00 to 04:00 comes twice.', $part);
        $this->assertStringContainsString('an approval with a limit of one hour, asked at 03:30 in the first pass, is closed', $part);
        $this->assertStringContainsString('ends in the first one, an hour early', $part);
        $this->assertStringContainsString('An application whose `app.timezone` is `UTC` has no such hour.', $part);

        $before = date_default_timezone_get();
        config(['app.timezone' => 'Europe/Vilnius']);
        date_default_timezone_set('Europe/Vilnius');
        try {
            // 02:30, summer time: two hours on it is 03:30 for the second time.
            $this->travelTo(CarbonImmutable::parse('2026-10-24 23:30:00 UTC')->setTimezone('Europe/Vilnius'));
            $this->later(['for' => '2 hours']);
            $wait = $this->waitOf($this->app->make(Plexus::class)->run('later', []));
            // The sweep's own condition, asked at 03:30 for the first time (a clock the tests travel to has no first pass).
            $first = CarbonImmutable::createFromTimestamp(gmmktime(0, 30, 0, 10, 25, 2026), 'Europe/Vilnius');
            $this->assertSame('+03:00', $first->format('P'));
            $this->assertFalse(Wait::query()->whereKey($wait->getKey())->where('due_at', '<=', $first->subMinute())->exists());
            $this->assertTrue(Wait::query()->whereKey($wait->getKey())->where('due_at', '<=', $first)->exists());
        } finally {
            date_default_timezone_set($before);
        }
    }

    // Fails without: the changelog's line and the installation page's part on a host's own type named as a built-in one.
    public function test_the_pages_say_what_a_hosts_own_type_named_approval_or_delay_meets()
    {
        $this->later();
        $registry = $this->app->make(Registry::class);
        $registry->node($own = new ClosureNode('delay', fn ($config, $context) => new Outcome('out')));
        // The host's type is the one used, and it stands under the version Plexus declared for its own.
        $this->assertSame($own, $registry->nodeType('delay'));
        $this->assertSame('1', $registry->versions()['node:delay']);
        $this->assertFalse($this->version->fresh()->componentsChanged());
        // A version made while the type had none.
        DB::table('plexus_versions')->where('id', $this->version->getKey())->update(['host' => '{}']);
        $this->assertTrue($this->version->fresh()->componentsChanged());

        // Fails without: the remedy's order, the version first. Given later, it changes the new version of the flow as well.
        $registry->node($own, 'mine-1');
        $again = $this->app->make(Plexus::class)->import($this->app->make(Plexus::class)->export($this->version->fresh()));
        $this->assertNotSame($this->version->getKey(), $again->getKey());
        $this->assertFalse($again->fresh()->componentsChanged());
        $registry->node($own, 'mine-2');
        $this->assertTrue($again->fresh()->componentsChanged());

        $updating = $this->updating();
        $this->assertLessThan(strpos($updating, 'import its file again'), strpos($updating, 'First register your type with a version of its own'));
        $line = 'A component this version uses has changed since it was made';
        $this->assertStringStartsWith($line, ComponentsChanged::SENTENCE);
        foreach ([$updating, $this->between('## [0.4.0]', '## [0.3.3]', 'CHANGELOG.md')] as $text) {
            $this->assertStringContainsString($line, $text);
            $this->assertStringContainsString('named `approval` or `delay`', $text);
        }
        $this->assertStringContainsString('yours is the one that runs', $updating);
        $this->assertStringContainsString('The active version goes on running', $updating);
    }

    public function test_the_changelog_says_what_to_run_after_updating_to_0_3_1()
    {
        // Fails without: the note under 0.3.1's heading. The dashboard's built files changed and a migration was added,
        // so a host that runs migrate alone keeps the old dashboard; install leaves an edited config as it is.
        $this->assertStringContainsString("## [0.3.1] - 2026-12-11\n\nAfter updating, run `php artisan plexus:install` and `php artisan migrate`. The first copies the dashboard's new files and leaves an edited `config/plexus.php` as it is. The second adds one index and changes no row.\n", $this->page('CHANGELOG.md'));
        $this->assertStringContainsString('// Without force: a config file the host has edited stays as it is.', file_get_contents(__DIR__.'/../../src/Console/Install.php'));
    }

    public function test_the_guide_says_activation_goes_on_under_the_stored_mark_when_a_check_throws()
    {
        // Fails without: the activation paragraph names a check that throws among the ways a flow's cases no longer validate here
        $this->assertStringContainsString('When the flow\'s cases no longer validate here (a host check was re-registered so that a stored example fails, or is gone, or throws), no evaluation counts, the mark stays as stored and activation goes on under it:', $this->page('docs/guides/evaluating.md'));
    }

    public function test_the_notices_name_what_the_built_dashboard_is_made_with()
    {
        // Fails without: THIRD-PARTY-NOTICES.md, a row of it for a library or a font the dashboard depends on, or a row at the version package-lock.json holds
        $notices = $this->page('THIRD-PARTY-NOTICES.md');
        $dashboard = __DIR__.'/../../resources/dashboard/';
        $package = json_decode(file_get_contents($dashboard.'package.json'), true);
        $lock = json_decode(file_get_contents($dashboard.'package-lock.json'), true)['packages'];

        preg_match_all('/^\| (?:[^|`]*\| )?`([^`]+)` \| ([0-9][^ |]*) \| /m', $notices, $rows, PREG_SET_ORDER);
        $named = array_column($rows, 2, 1);
        $fonts = array_filter(array_keys($package['devDependencies']), fn (string $name) => str_starts_with($name, '@fontsource'));
        foreach ([...array_keys($package['dependencies']), ...$fonts] as $name) {
            $this->assertArrayHasKey($name, $named, "The notices do not name {$name}.");
        }
        foreach ($named as $name => $version) {
            $held = array_map(fn (string $key) => $lock[$key]['version'], array_filter(array_keys($lock), fn (string $key) => str_ends_with($key, 'node_modules/'.$name)));
            $this->assertContains($version, $held, "The notices name {$name} at {$version}, which package-lock.json does not hold.");
        }
        $this->assertStringContainsString('SIL OPEN FONT LICENSE Version 1.1', $notices);
        $this->assertStringContainsString('[THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md)', $this->between('## License', "\n## ", 'README.md'));
    }

    public function test_the_front_pages_quick_start_shows_a_runs_page()
    {
        // Fails without: the picture of a run's page under the quick start's commands, and the sentence that says whose run it is (README.md)
        $quick = $this->between('## Quick start', "\n## ");
        $commands = strpos($quick, 'php artisan plexus:run hello --input="Hi"');
        $picture = strpos($quick, "](docs/images/run.png)\n");
        $this->assertNotFalse($commands);
        $this->assertNotFalse($picture, 'The quick start shows no picture of a run.');
        $this->assertGreaterThan($commands, $picture);
        $this->assertStringContainsString("\n![A run's page in the Plexus dashboard: ", $quick);
        // Fails without: the sentence saying the picture comes from the package's demo data (a reader has no "demo"), and naming the two steps a run of hello has, which the picture's own table of steps does not show.
        $this->assertStringContainsString("\nThe picture shows a run from the repository's demo data, of a flow whose step `reply` is an agent. Your run of `hello` has two steps, `start` and `end`, and calls no model.\n", substr($quick, $picture));
    }

    public function test_the_front_pages_title_carries_the_dashboards_glyph()
    {
        // Fails without: the glyph beside the title of the front page, as mockup P1 draws it (README.md, docs/images/plexus.svg)
        $this->assertStringStartsWith('<h1><img src="docs/images/plexus.svg" width="34" height="34" alt="" align="absmiddle"> Plexus</h1>'."\n\n[![", $this->page('README.md'));

        // Fails without: the file drawing the path the dashboard's own head draws, in the brand's red.
        $glyph = file_get_contents(__DIR__.'/../../docs/images/plexus.svg');
        [$logo] = $this->dashboardsMark();
        $this->assertNotEmpty($logo);
        $this->assertStringContainsString('<path d="'.$logo.'"', $glyph);
        $this->assertStringContainsString('stroke="#C8260A"', $glyph);
        $this->assertStringContainsString('xmlns="http://www.w3.org/2000/svg"', $glyph);
    }

    public function test_no_public_page_names_another_product()
    {
        // Fails without: docs/the-ideas.md speaking of its neighbours by kind, not by name, as the owner chose for every public page (2026-12-12): a name goes stale and reads as a comparison.
        $names = ['n8n', 'Langflow', 'Flowise', 'Synapse', 'LangChain', 'LangGraph', 'LlamaIndex', 'Langfuse', 'LangSmith', 'Helicone', 'Braintrust', 'Promptfoo', 'Zapier', 'Dify', 'Vizra', 'NeuronAI', 'CrewAI'];
        // A name as a word of its own or as the head of a compound ("n8n-style"), never inside another word.
        $pattern = '/(?<![\w-])(?:'.implode('|', array_map(fn ($name) => preg_quote($name, '/'), $names)).')(?!\w)/i';

        // docs/laravel-ai-notes.md is left out of the link checks, but it ships in the public repository too.
        foreach ([...$this->documentationFiles(), 'docs/laravel-ai-notes.md'] as $file) {
            preg_match_all($pattern, $this->page($file), $found);
            $this->assertSame([], $found[0], "{$file} names another product.");
        }
        $this->assertSame(1, preg_match($pattern, 'an n8n-style engine'));

        // Its neighbours are still told apart, by kind.
        $this->assertStringContainsString('An agent library has you write an agent as a class. In Plexus an agent is one node of a flow. A visual workflow service runs beside your application. A Plexus flow runs inside your application.', $this->page('docs/the-ideas.md'));
    }

    public function test_the_front_page_says_whom_plexus_is_for_what_it_does_what_it_does_not_do_yet_and_who_does_not_need_it()
    {
        // Fails without: the banner under the badges, and the short opening after it: whom it is for, where it sits beside `laravel/ai`, why it was made (README.md)
        $this->assertMatchesRegularExpression('/\]\(LICENSE\)\n\n!\[Plexus: [^\]]+\]\(docs\/images\/banner\.png\)\n\nPlexus helps /', $this->page('README.md'));
        $top = $this->between('](docs/images/banner.png)', 'The picture above shows a flow');
        $this->assertStringContainsString("\n\nPlexus helps you add AI to the Laravel application you already have, without first building a stack around it. That could be an assistant that answers from your documents, or something that sorts incoming requests.", $top);
        $this->assertStringContainsString('The official `laravel/ai` SDK makes the call to a model.', $top);
        // Under 150 words before the walk through the picture.
        $this->assertLessThan(150, str_word_count(substr($top, strpos($top, "\n\n"))));

        // Fails without: the walk through the picture, which shows the decide-then-act shape instead of listing it.
        $this->assertStringContainsString('A refusal goes out through `declined`, which always uses the same fixed words', $this->between('The picture above shows a flow on the dashboard\'s canvas.', '## What it does'));

        // Fails without: "evaluation" said in the reader's words where it first appears, and the gate as Version::activate() keeps it, for a version that calls a model only (README.md)
        $does = $this->between('## What it does', '## What it does not do yet');
        $this->assertStringContainsString('Before a version that calls a model can be switched on, you test it.', $does);
        // Fails without: "until the evaluation passes", since an evaluation passes at its gate's threshold, not when every case does.
        $this->assertStringContainsString('This is called an evaluation, and the version cannot be switched on until it passes.', $does);
        // Fails without: the sentence that changing a flow needs no deploy, and "to the graph", since moving nodes, settings and cases make no version.
        $this->assertStringContainsString('Each change you save to the graph is a new version', $does);
        $this->assertStringContainsString('Changing a flow needs no deploy.', $does);
        // Fails without: the limits said in front of the runs that ask them; an evaluation's plays do not, so "every run" was untrue.
        $this->assertStringContainsString('When your code, the queue, a schedule, a webhook, an event in your application, the end of another flow\'s run, a mail or an agent outside your application starts a flow, Plexus first checks the limits you set.', $does);
        // Fails without: a rate limit counted per caller or per conversation, as Fences::who() counts it; there is no cap for the whole flow.
        $this->assertStringContainsString('how many runs one caller or one conversation may start', $does);
        $this->assertStringNotContainsString('every run', $this->page('README.md'));
        // Fails without: "that starts", since a run a fence refuses is returned unsaved.
        $this->assertStringContainsString('Each run that starts is stored with its steps', $does);
        // Fails without: that a failed run can be sent on, said among what a flow does, with the way to its section.
        $this->assertStringContainsString('A failed run can be sent on from the step that failed. See [A failed run goes on](docs/guides/background-runs.md#a-failed-run-goes-on).', $does);

        // Fails without: what is not built today, said plainly, and where to ask for it (README.md, ROADMAP.md)
        $yet = $this->between('## What it does not do yet', '## Do you need it?');
        $this->assertSame(4, substr_count($yet, "\n- "));
        $this->assertStringContainsString('- Answers are not streamed word by word. They arrive in one piece.', $yet);
        // Fails without: the word whole, without which the documents an agent is given read as a search over them.
        $this->assertStringContainsString('- There is no search over many documents. An agent reads the documents you give it, whole.', $yet);
        // Fails without: the breaker said as Breaker keeps it: only when one is set, and only after repeated failures.
        $this->assertStringContainsString('- It does not switch to another provider when one fails. If you set a breaker, it pauses the flow after repeated failures.', $yet);
        $this->assertStringContainsString('- It comes with one tool, which reads a feed. Any other tool is code you write in your application.', $yet);
        $this->assertStringContainsString('(https://github.com/neuromomentum-ai/plexus/issues)', $yet);
        // Fails without: the roadmap's own word on the order of work, and the three things on it the list names.
        $this->assertStringContainsString('the order of the work can change with what people ask for.', $yet);
        $this->assertStringContainsString('The order can change with what people ask for.', $this->page('ROADMAP.md'));
        foreach (['**Streaming replies**', '**Vector knowledge.**', '**Ready-made tools.**'] as $planned) {
            $this->assertStringContainsString($planned, $this->page('ROADMAP.md'));
        }

        // Fails without: the reader whom it fits first, then the two who do not need it (README.md)
        $need = $this->between('## Do you need it?', '## Requirements');
        $this->assertStringStartsWith("## Do you need it?\n\nPlexus fits when you are about to put your first feature that calls a model", $need);
        $this->assertStringContainsString('`laravel/ai` alone is less to learn', $need);
        $this->assertStringContainsString('and they work, you do not need Plexus.', $need);

        // No slogan cards and no bold lead-ins above Requirements.
        $front = $this->between('# ', '## Requirements');
        $this->assertStringNotContainsString('<table>', $front);
        $this->assertDoesNotMatchRegularExpression('/^\*\*/m', $front);
    }

    // Fails without: the front page's paragraph on the two events, and the two in the ideas' list of what starts a run
    public function test_the_readme_names_a_records_event_and_a_laravel_event_among_what_starts_a_flow()
    {
        $does = $this->between('## What it does', '## What it does not do yet');
        foreach (['a record (an Eloquent model) is created, updated or deleted', 'a Laravel event', 'A new trigger only watches', '[Triggers](docs/guides/triggers.md)'] as $said) {
            $this->assertStringContainsString($said, $does);
        }
        $this->assertStringContainsString('a schedule, a webhook, a record that changes, a Laravel event, the end of a flow\'s run or a mail your application hands over (see [Triggers](guides/triggers.md))', $this->page('docs/the-ideas.md'));
    }

    public function test_why_plexus_says_why_it_was_built_how_it_sits_beside_what_a_reader_has_and_when_it_is_not_needed()
    {
        // Fails without: docs/why-plexus.md, with the way back above its title
        $page = $this->page('docs/why-plexus.md');
        $this->assertStringStartsWith("[Plexus](../README.md) › [Docs](README.md) › Why Plexus\n\n# Why Plexus\n\n", $page);

        // Fails without: its parts, the four kinds of tool by kind and never by name, in this order
        preg_match_all('/^#{2,3} (.+)$/m', $page, $headings);
        $this->assertSame(['Why we built it', 'What Plexus is', 'Beside what you may already have', 'An agent library', 'A service that records model calls', 'A visual workflow service', 'Your own code on `laravel/ai`', 'When you do not need it'], $headings[1]);
        $this->assertDoesNotMatchRegularExpression('/^\*\*/m', $page);

        // Fails without: the fair word for the agent library, the export on the roadmap, the one tool shipped
        $this->assertStringContainsString('If all you need is one agent that chats with your users, one of these, or `laravel/ai` alone, is simpler.', $page);
        $this->assertStringContainsString('Exporting runs to such services is on the [roadmap](../ROADMAP.md).', $page);
        $this->assertStringContainsString('Plexus ships one tool, which reads a feed; other tools are your application\'s own code.', $page);
        $this->assertStringNotContainsString('every run', $page);
        // Fails without: the limits said per caller or conversation, and nothing said of what another kind of tool costs a reader.
        $this->assertStringContainsString('limits, checked before a run starts, on how many runs one caller or one conversation may start', $page);
        $this->assertStringNotContainsString('your data goes to it', $page);

        // Fails without: the page linked from the front page's answer to "Do you need it?" and from the index's Start
        $this->assertStringContainsString('[Why Plexus](docs/why-plexus.md)', $this->between('## Do you need it?', '## Requirements'));
        $this->assertStringContainsString('- [Why Plexus](why-plexus.md): ', $this->between('## Start', '## Guides', 'docs/README.md'));
    }

    /**
     * The pages a newcomer reads first are written one idea to a sentence; exceptions belong on the guides and
     * references. A sentence longer than the limit is said in two.
     */
    public function test_the_start_pages_have_no_sentence_over_forty_words()
    {
        // Fails without: the plain rewrite of docs/the-ideas.md (its sentence of what a thread is ran to 41 words),
        // of docs/a-worked-example.md (what Plexus::run() takes was one sentence of 43), of docs/getting-started.md
        // (its three gates were one sentence of 61), and the README's front split where it ran to 42 and 43.
        $pages = [
            'README.md' => $this->between('# ', '## Requirements'),
            'docs/why-plexus.md' => $this->page('docs/why-plexus.md'),
            'docs/the-ideas.md' => $this->page('docs/the-ideas.md'),
            'docs/a-worked-example.md' => $this->page('docs/a-worked-example.md'),
            'docs/getting-started.md' => $this->page('docs/getting-started.md'),
        ];
        $long = [];
        foreach ($pages as $file => $page) {
            $text = preg_replace('/```.*?```/s', '', $page);
            $text = preg_replace('/\]\([^)]*\)/', ']', $text);
            foreach (preg_split('/(?<=[.!?]|[.!?]")\s+|\n+/', $text) as $sentence) {
                if (str_word_count($sentence) > 40) {
                    $long[] = "{$file}: ".str_word_count($sentence).": {$sentence}";
                }
            }
        }
        $this->assertSame([], $long);
    }

    public function test_contributing_says_what_a_comment_in_the_code_may_hold()
    {
        // Fails without: the owner's two rules for comments (2026-12-12), in CONTRIBUTING.md, after "Sending a change"
        $comments = $this->between('## Comments', "\n## ", 'CONTRIBUTING.md');
        $this->assertStringContainsString('Do not write the code\'s history in a comment', $comments);
        $this->assertStringContainsString('Write a docblock only where the name and the types do not say it, in three lines at most.', $comments);
        $this->assertLessThan(strpos($this->page('CONTRIBUTING.md'), '## Comments'), strpos($this->page('CONTRIBUTING.md'), '## Sending a change'));
    }

    public function test_getting_started_says_what_an_evaluation_is_and_the_changelog_names_the_rewrite()
    {
        // Fails without: getting started saying what an evaluation is where it first asks for one
        $this->assertStringContainsString('An evaluation runs your own example questions, the flow\'s cases, against that version and checks the answers.', $this->page('docs/getting-started.md'));

        // Fails without: the changelog's line for the rewritten front page and Start pages (CHANGELOG.md)
        $this->assertStringContainsString('- The README now says who Plexus is for, what it does, what it does not do yet and who does not need it.', $this->page('CHANGELOG.md'));
    }

    public function test_the_quick_start_shows_the_gate_with_the_example_that_calls_a_model()
    {
        // Fails without: the quick start's step 4, which asks to activate the example decide (README.md)
        $samples = $this->markedIn('sample', ['README.md' => $this->page('README.md')]);
        $this->assertSame('bash', $samples['quick-start-gate-refused'][0] ?? null);
        $this->assertSame(
            "# 4. a flow that calls a model cannot go live untested\nphp artisan plexus:activate decide 1",
            $samples['quick-start-gate-refused'][1],
        );
        $this->assertFileExists(__DIR__.'/../../examples/decide.json');

        // Fails without: the refusal quoted as Version::whyNotActivatableAsStoredWith() says it, and the way through with a key.
        $quick = $this->between('## Quick start', "\n## ");
        $refusal = 'A version that calls a model needs a passed evaluation.';
        $this->assertStringContainsString("'{$refusal}'", (string) file_get_contents(__DIR__.'/../../src/Models/Version.php'));
        $this->assertStringContainsString("\n\nThe command refuses with \"{$refusal}\" It calls no model and needs no key.\n\n", $quick);
        // Fails without: what a reader with a key meets: which provider's key, a try of the draft first, the question before the evaluation spends, how much it runs, and a gate that may fail.
        $this->assertStringContainsString("\n\nWith a key for `laravel/ai`'s default provider (OpenAI, unless your `config/ai.php` names another) in `.env`, `php artisan plexus:run decide 1 --input=\"What do you build?\"` plays version 1 as a draft and prints its answer. It calls the model without asking first, and your provider charges for the call. To get past the refusal, run `php artisan plexus:eval decide 1`.", $quick);
        $this->assertSame('openai', (require __DIR__.'/../../vendor/laravel/ai/config/ai.php')['default'] ?? null);
        $example = json_decode((string) file_get_contents(__DIR__.'/../../examples/decide.json'), true);
        $this->assertSame([3, 4], [$example['cases']['runs'], count($example['cases']['cases'])]);
        $this->assertStringContainsString('The command asks before it spends anything, but it cannot estimate the cost of a flow\'s first evaluation. If you agree, it runs each of the four example questions, the flow\'s cases, three times.', $quick);
        $this->assertSame('unknown: this flow has not been evaluated before', Estimate::line(null));
        $this->assertStringContainsString('If the evaluation passes, `plexus:activate decide 1` goes through; if not, version 1 stays a draft.', $quick);

        // Fails without: the changelog's line for the shipped example (CHANGELOG.md)
        $this->assertStringContainsString('- `examples/decide.json`, an example flow that calls a model, together with its test questions (cases).', $this->between('## [Unreleased]', '## [0.3.2]', 'CHANGELOG.md'));
    }

    public function test_the_front_pages_quick_start_is_three_numbered_steps_under_one_sentence()
    {
        // Fails without: the quick start as mockup P1 shapes it: the sentence that says no key is needed, then the three numbered steps with no prose between its two blocks (README.md)
        $quick = $this->between('## Quick start', "\n## ");
        $this->assertStringStartsWith("## Quick start\n\nIt takes about five minutes to see your first run. The flow `hello` answers with fixed text, so no model is called and no key is needed.\n\n<!-- sample: quick-start-gate -->\n```php\n", $quick);

        $samples = $this->markedIn('sample', ['README.md' => $this->page('README.md')]);
        $this->assertStringContainsString("\n// 1. app/Providers/AppServiceProvider.php: who may open the dashboard\n", $samples['quick-start-gate'][1]);
        $this->assertStringStartsWith("# 2. bring in the example flows that ship with the package\nphp artisan plexus:examples\n\n# 3. run one from the console\nphp artisan plexus:run hello --input=\"Hi\"", $samples['quick-start'][1]);
        $this->assertStringNotContainsString('vendor/neuromomentum', $quick);
        $this->assertStringContainsString(");\n```\n\n<!-- sample: quick-start -->\n```bash\n# 2. ", $quick);

        // Fails without: the sentence after the steps saying where step 1's two lines go, which the comment in the block is too short to say.
        $this->assertStringContainsString('the `use` line goes at the top of the file and the `Gate::define` line inside `boot()`.', $quick);

        // Fails without: the sentence saying step 1 can wait on one's own machine, which the page said before its steps were numbered.
        $this->assertStringContainsString("```\n\nYou can skip step 1 while you try Plexus on your own machine: in the `local` environment a gate your application has not defined lets everyone in. When you do add it, the `use` line", $quick);
    }

    public function test_getting_started_is_shaped_as_its_mockup()
    {
        // Fails without: Getting started as mockup P2 shapes it: the way back above the title, what the page ends in, whom it is for, its own contents, the six steps under P2's names, three pages to go on to, and the way on (docs/getting-started.md)
        $page = $this->page('docs/getting-started.md');

        $this->assertStringStartsWith(
            "[Plexus](../README.md) › [Docs](README.md) › Getting started\n\n# Getting started\n\n"
            .'By the end of this page your application holds a flow, has run it, and you have read the run in the dashboard: every step, what its node was given and what it gave. '
            ."Then you add a model and see that a version that calls one has to pass an evaluation first.\n\n"
            ."> You know Laravel: an application, its `.env`, its gates and `php artisan`. This page does not teach them.\n\n"
            .'On this page: [1. Install](#1-install) · [2. Open the dashboard](#2-let-someone-open-the-dashboard) · [3. Bring in a flow](#3-bring-in-a-flow) · [4. Run it](#4-run-it) · [5. Read the run](#5-read-the-run) · [6. Add a model](#6-add-a-model) · [Next](#next)'."\n\n## 1. Install\n",
            $page,
        );

        preg_match_all('/^## (.+)$/m', $page, $headings);
        $this->assertSame(['1. Install', '2. Let someone open the dashboard', '3. Bring in a flow', '4. Run it', '5. Read the run', '6. Add a model', 'Next'], $headings[1]);

        // Step 3 brings the flow in and step 4 runs it: the console first, then the dashboard and code.
        $samples = $this->markedIn('sample', ['docs/getting-started.md' => $page]);
        $this->assertSame("php artisan plexus:import vendor/neuromomentum/plexus/examples/hello.json\nphp artisan plexus:activate hello 1", $samples['getting-started'][1]);
        $this->assertSame('php artisan plexus:run hello --input="Hi"', $samples['getting-started-run'][1]);
        $this->assertStringContainsString('<!-- sample: getting-started -->', $this->between('## 3. Bring in a flow', "\n## ", 'docs/getting-started.md'));
        $run = $this->between('## 4. Run it', "\n## ", 'docs/getting-started.md');
        $this->assertStringStartsWith("## 4. Run it\n\n**From the console.** `plexus:run` runs the flow in the process that calls it and prints the answer:\n\n<!-- sample: getting-started-run -->\n", $run);
        $this->assertMatchesRegularExpression('/\*\*From the console\.\*\*.*\*\*From the dashboard\.\*\*.*\*\*From code\.\*\*/s', $run);
        // Said once in the step, where the dashboard's worker is told apart from the console.
        $this->assertSame(1, substr_count($run, 'needs no worker') + substr_count($run, 'needs no queue worker'));
        // Step 3 says once what activating does, and that the example needs no evaluation for it.
        $bring = $this->between('## 3. Bring in a flow', "\n## ", 'docs/getting-started.md');
        $this->assertSame(1, substr_count($bring, 'the one the flow runs'));
        $this->assertStringContainsString('It calls no model, so it needs no key, and may be activated at once, without an evaluation.', $bring);

        // Fails without: the page counting the example flows the package ships, hello first.
        $this->assertCount(3, glob(__DIR__.'/../../examples/*.json'));
        $this->assertStringContainsString('Plexus ships three example flows. Start with `examples/hello.json`', $bring);
        $this->assertStringContainsString('For a finished set of cases, look in the second example flow, `examples/decide.json`.', $page);

        // Step 1 says what Laravel finds by itself, as composer.json declares it, and what to run after an update.
        $install = $this->between('## 1. Install', "\n## ", 'docs/getting-started.md');
        $this->assertStringContainsString('Laravel finds the service provider and the `Plexus` facade by itself.', $install);
        $this->assertStringContainsString('Run both again after every update of the package.', $install);
        $discovered = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true)['extra']['laravel'];
        $this->assertNotEmpty($discovered['providers']);
        $this->assertArrayHasKey('Plexus', $discovered['aliases']);

        $this->assertStringEndsWith(
            "## Next\n\n"
            ."- [The ideas](the-ideas.md): flows, versions, nodes, runs and threads, in one page.\n"
            ."- [Building a flow](guides/building-a-flow.md) on the canvas.\n"
            ."- [Running in the background](guides/background-runs.md), by a [schedule](guides/schedules.md) or a [webhook](guides/webhooks.md).\n\n"
            ."[← README](../README.md) | [The ideas →](the-ideas.md)\n",
            $page,
        );
    }

    // Fails without: the sentences that name examples/news.json on four pages and in the changelog, true of the file.
    public function test_the_pages_name_the_news_example_as_the_file_is()
    {
        $news = json_decode(file_get_contents(__DIR__.'/../../examples/news.json'), true);
        $schedule = $news['flow']['settings']['schedules'][0];
        $this->assertSame(['morning', false], [$schedule['name'], $schedule['on']]);
        $read = array_column($news['version']['graph']['nodes'], null, 'id')['read'];
        $this->assertSame('laravel', $read['config']['arguments']['feeds']);
        $this->assertSame([3, 3, 3], array_map(fn (array $case) => count($case['turns'][0]['items']), $news['cases']['cases']));
        // What an import prints of the node while the host has not registered the tool.
        $refusal = $read['id'].': '.$this->app->make(Registry::class)->nodeType('tool')->problems($read['config'])[0];

        $this->assertStringContainsString(
            'For a finished set of cases, look in the second example flow, `examples/decide.json`. The third, `examples/news.json`, is started by a schedule, reads a news feed, has a judge check the draft and waits for a person\'s yes; [Waiting for a person or a time](guides/waiting.md#the-two-nodes) says what it needs before it runs.',
            $this->between('## 6. Add a model', "\n## ", 'docs/getting-started.md'),
        );
        $this->assertStringContainsString(
            "\n\nThe package ships a flow like this one as an example, `examples/news.json`, with more before the question and no pause after the yes. A schedule starts it, the tool `read_feed` reads the last 24 hours of the feed named `laravel`, and a judge checks the draft against the feed's items before the person sees it. A second no ends its run. A news item that a morning's run missed, because the run failed or came later than the day before, is not read the next morning: give the node `read` a larger `since_hours` if you would sooner read an item twice than miss one.\n\n"
            .'Before you import it, register the tool and name the feed (see [Tools Plexus gives](../reference/extending.md#tools-plexus-gives)); without the tool the import is refused with `'.$refusal.'`, and without the feed the first real run fails. '
            .'If a queue worker is running already, restart it then, since a worker keeps the code and the settings it started with. '
            .'The file names no provider and no model, so the flow asks the default provider of `laravel/ai`, which is OpenAI unless your `config/ai.php` names another. Put its key in `.env` before you evaluate. '
            .'Then import the file, or run `php artisan plexus:examples`, which brings in the other examples too where they are not there yet. Evaluate version 1 of `news` and activate it. Its three cases bring their own news and say what the person answers, so the evaluation reads no feed and waits for nobody. '
            ."Its schedule, `morning`, is off in the file, and you switch it on on the Schedules page. [What has to be running](#what-has-to-be-running) names the scheduler and the worker it needs.\n",
            $this->between('### The two nodes', "\n### ", 'docs/guides/waiting.md'),
        );
        $this->assertStringContainsString(
            'with no network. The example flow `examples/news.json` is built this way: each of its cases carries three items, and a run that carries none reads the feed named `laravel`.',
            $this->between('### Tools Plexus gives', "\n## ", 'docs/reference/extending.md'),
        );
        $this->assertStringContainsString(
            "\n\nA third example, `examples/news.json`, is a flow that a schedule starts: it reads a news feed, drafts a digest, has a judge check it and waits for a person's yes. [Waiting for a person or a time](docs/guides/waiting.md#the-two-nodes) says how to set it up. `plexus:examples` brings it in once its tool is registered.\n",
            $this->between('## Quick start', "\n## "),
        );
        // What the example's judge sends back, whose `subject` shows the feed's items beside the text.
        $this->assertStringContainsString('where `subject` holds more than the reply, such as the sources it was written from, the agent gets all of that back as its reply.', $this->page('docs/reference/node-types.md'));
        // The whole page, since a release moves the line from Unreleased under its own heading.
        $this->assertStringContainsString(
            "\n- `examples/news.json`, an example flow that a schedule starts. It reads a news feed with `read_feed`, an agent drafts a digest, a judge checks the draft against the feed's items, and the run waits for a person's yes. It comes with its cases, and its schedule is off until you switch it on. See [Waiting for a person or a time](docs/guides/waiting.md#the-two-nodes).\n",
            $this->page('CHANGELOG.md'),
        );
    }

    // Fails without: the lines of plexus:examples quoted in its row of console.md as Examples.php prints them, and the sentences that name the command on the front page and in Getting started.
    public function test_the_pages_say_what_the_examples_command_does()
    {
        $row = $this->between('| `php artisan plexus:examples [--force]` |', "\n", 'docs/reference/console.md');
        $command = Artisan::all()['plexus:examples']->getDefinition();
        $this->assertSame([], $command->getArguments());
        $this->assertTrue($command->hasOption('force'));

        $source = (string) file_get_contents(__DIR__.'/../../src/Console/Examples.php');
        preg_match_all('/"(\{\$slug\}: [^"]+|The package\'s examples [^"]+)"/', $source, $printed);
        $lines = array_unique($printed[1]);
        $this->assertCount(6, $lines);
        foreach ($lines as $line) {
            $line = strtr($line, ['{$slug}' => '<slug>', '{$version->number}' => '<number>', ' {$refusal}' => '']);
            $this->assertStringContainsString("`{$line}`", $row);
        }
        // Fails without: the row's sentences on a refused example, on the commands to try and on production.
        $this->assertStringContainsString("'Try them:'", $source);
        foreach ([
            'An example whose import is refused is left out with its problems printed under `<slug>: not imported.`, and the command still succeeds.',
            'At the end it prints, under `Try them:`, the commands that run the examples it brought in.',
            'In production it asks first, unless `--force` is given, and fails on a no with nothing stored.',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $row);
        }

        $this->assertStringContainsString(
            "\n\nStep 2 brings in `hello` and `decide`, and says that the third example, `news`, is left out until you register its tool. The last command prints `Hello from Plexus.`.",
            $this->between('## Quick start', "\n## "),
        );
        $this->assertStringContainsString(
            '[Getting started](docs/getting-started.md) brings in `hello` by hand, one command at a time, runs it from the dashboard and from code, and adds a model.',
            $this->between('## Quick start', "\n## "),
        );
        $this->assertStringContainsString(
            "\n\n`php artisan plexus:examples` brings in every example flow at once, activates the one that calls no model, and leaves a flow that is already there as it is. The example `news` waits until its tool is registered.\n",
            $this->between('## 3. Bring in a flow', "\n## ", 'docs/getting-started.md'),
        );
        // Fails without: the changelog's line; the whole page, since a release moves it from Unreleased under its own heading.
        $this->assertStringContainsString(
            "\n- `php artisan plexus:examples` brings in every example flow the package ships and activates the one that calls no model. A flow that is already there is left as it is. The README's quick start uses it.\n",
            $this->page('CHANGELOG.md'),
        );
    }

    public function test_the_changelog_says_the_evaluate_dialog_names_a_check_that_throws_at_a_later_reading()
    {
        // Fails without: the changelog's line, under what is not released yet, on a check that throws only at a reading after the evaluate dialog's first one, and on plexus:eval --replay letting it out
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- When one of your checks throws while the cases are read, the evaluate dialog now gives the check\'s own sentence in place of the exception\'s message, and the exception is reported. A start or a replay returns 409 and a replay\'s estimate returns 200. If the check throws while the evaluation is handed to the queue, the answer is 503, also with the check\'s sentence, and the evaluation is closed as an error. Previously a start returned 500 and a replay could show the exception\'s message. `plexus:eval --replay` lets the exception out, as a new evaluation does.', $unreleased);
    }

    public function test_the_evaluating_guide_names_the_exception_a_refused_replay_is_thrown_as()
    {
        // Fails without: the sentence after the replay's refusals naming NotReplayable, which Evaluator::replay() and reopen() throw for the first two of them
        $this->assertStringContainsString('and when a component the version uses has changed or its graph no longer validates, as a new evaluation is. From PHP the first two are thrown as `NeuroMomentum\\Plexus\\Exceptions\\NotReplayable`, a `RuntimeException` that carries the sentence. Otherwise the evaluation is claimed back to `running`', $this->page('docs/guides/evaluating.md'));
    }

    public function test_the_changelog_says_a_replay_lets_out_what_is_not_the_evaluators_own_refusal()
    {
        // Fails without: the changelog's line, under what is not released yet, on NotReplayable and on the dialog's replay and estimate and the console's replay letting out what is not the evaluator's own refusal
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- `NeuroMomentum\\Plexus\\Exceptions\\NotReplayable`, a `RuntimeException`. The evaluator throws it when it refuses a replay because the evaluation did not end in an error or the flow\'s cases have changed since it played.', $unreleased);
        $this->assertStringContainsString('- A replay no longer presents other errors, such as a host node type that throws or a database error, as a refusal. They come out as errors, a 500 in the dialog.', $unreleased);
    }

    public function test_the_pages_say_what_prune_keeps_beside_an_overruled_pass_when_the_cases_were_replaced()
    {
        // Fails without: console.md's prune row and housekeeping.md saying nothing of the evaluations kept beside an overruled pass whose flow's cases were replaced since
        $this->assertStringContainsString('with an overruled pass the latest counting evaluation of its version and, when its flow\'s cases have been replaced or removed since, the evaluations of the same version and cases that passed or failed at or after it', $this->page('docs/reference/housekeeping.md'));
        $this->assertStringContainsString('(never one a version\'s mark names, one with an overrule or its history, the evaluations of the same version and cases that passed or failed at or after such a one that passed when its flow\'s cases have been replaced or removed since, or the latest counting one of an active version, and none of a flow whose stored cases no longer validate here)', $this->page('docs/reference/console.md'));
    }

    public function test_the_evaluating_guide_says_a_refused_result_says_its_own_sentence_before_a_notes()
    {
        // Fails without: the sentence after the note's length saying a result that may not be overruled is refused with its own sentence, whatever the note
        $this->assertStringContainsString('A note too long is refused only for a result that may be overruled: a result refused below says its own sentence, however long the note.', $this->between('### Overruling a result', "\n### ", 'docs/guides/evaluating.md'));
    }

    public function test_the_changelog_says_what_prune_keeps_of_an_overruled_pass_after_a_replaced_set()
    {
        // Fails without: the changelog's line, under what is not released yet, on the evaluations plexus:prune keeps beside an overruled pass when the flow's cases were replaced
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- `plexus:prune` no longer deletes the later failure of an overruled pass after the flow\'s cases are replaced or removed. Previously, if the old cases came back, the pass counted again and could mark the version as passed.', $unreleased);
    }

    public function test_the_changelog_says_a_refused_overrule_says_its_own_sentence_before_the_notes()
    {
        // Fails without: the changelog's line, under what is not released yet, on Overruling::overrule() asking the note after the play's own rules
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- When a result may not be overruled, `Overruling::overrule()` now gives that reason (`OverruleRefused`), even if the note is also empty or too long.', $unreleased);
    }

    public function test_the_pages_and_the_changelog_say_the_browsers_import_asks_the_plexus_class()
    {
        // Fails without: the dashboard guide and the changelog saying nothing of Plexus::importWith(), which the browser's import asks, where it asked the Portable behind it
        $this->assertStringContainsString('The import asks the `Plexus` class through its method `importWith($file, $carry = true, $author = null)`, which `plexus:import`, `import()` and `importReport()` also go through, so an application that binds its own subclass of `Plexus` and overrides `importWith()` is asked by the browser as by the console; a subclass that overrides only `import()` or `importReport()` is not asked by the browser. `importWith()` answers what `importReport()` does, with a fourth item that says whether the call made the flow.', $this->page('docs/guides/dashboard.md'));
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- `Plexus::importWith($file, $carry = true, $author = null)`. Every import now goes through it: the dashboard\'s, `plexus:import`, `Plexus::import()` and `Plexus::importReport()`. It returns what `importReport()` returns, plus whether the call created the flow. If your application extends the `Plexus` class, override `importWith()` to catch every import. Overriding only `import()` or `importReport()` does not catch the dashboard\'s.', $unreleased);
    }

    public function test_the_evaluating_guide_and_the_changelog_say_why_the_eval_command_reports_a_running_evaluation()
    {
        // Fails without: the guide and the changelog saying nothing of the line plexus:eval prints when its evaluation is still running, taken over by a replay from the browser
        $line = 'It was reopened elsewhere while this command played: this command played no more of it.';
        $this->assertStringContainsString("When the evaluation is closed and replayed elsewhere while the command plays it (stopped or found abandoned, then replayed from the browser or by another `plexus:eval --replay`), the command plays no more of it, and its report says `The evaluation running.` and then `{$line}`", $this->page('docs/guides/evaluating.md'));
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- `plexus:eval` now says why an evaluation it reports as `running` is still running: `It was reopened elsewhere while this command played: this command played no more of it.`', $unreleased);
    }

    public function test_the_dashboard_guide_and_the_changelog_say_a_body_that_is_no_json_object_is_told_so()
    {
        // Fails without: the guide and the changelog saying nothing of the message "The body must be a JSON object." that the skills' create and edit routes give a body that is no JSON object
        $this->assertStringContainsString('is read as one with no fields, so its problems are those of fields left out. A new skill\'s or an edit\'s 422 for the problems of such a body says `The body must be a JSON object.` as its `message`, where a body of no fields says `The skill has problems.`; an edit of a row whose stored name breaks the rule says `The skill has problems.` whatever the body; the delete, which needs no body, refuses text that does not parse (below) and reads a list or a string as a body without an `id`, and so deletes the row of that name. A problem of the rule is 422', $this->page('docs/guides/dashboard.md'));
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- Creating or editing a skill with a body that is not a JSON object now returns 422 with the message `The body must be a JSON object.`; it used to say `The skill has problems.`. The `problems` are the same as before.', $unreleased);
    }

    public function test_the_dashboard_guide_and_the_changelog_say_a_delete_refuses_a_body_that_cannot_be_read_as_json()
    {
        // Fails without: the guide and the changelog saying nothing of the 422 `The body could not be read as JSON: nothing was deleted.` that a skill's delete answers a body that does not parse
        $this->assertStringContainsString('It needs no body; one sent must be JSON, and is read only for an `id` (below). A body that cannot be read as JSON (text cut short, for one) is 422 `{"message": "The body could not be read as JSON: nothing was deleted."}`, and nothing is deleted; a body of only whitespace counts as no body, and JSON that is no object (a list, as a PHP client sends an empty array) is read as a body without an `id`.', $this->page('docs/guides/dashboard.md'));
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- Deleting a skill (`DELETE api/skills/{name}`) with a body that cannot be read as JSON now returns 422 with `The body could not be read as JSON: nothing was deleted.` Previously the skill was deleted without the check for a stale page.', $unreleased);
    }

    public function test_the_dashboard_guide_says_an_import_answer_that_cannot_be_read_may_have_been_stored()
    {
        // Fails without: the guide saying nothing of the sentence an unread answer of success gets in the import dialog (resources/dashboard/src/flows/importFlow.ts)
        $sentence = 'The answer could not be read: the flow may have been imported. Look at the flows before you import it again.';

        $this->assertStringContainsString($sentence, $this->page('docs/guides/dashboard.md'));
        $this->assertStringContainsString($sentence, file_get_contents(__DIR__.'/../../resources/dashboard/src/flows/importFlow.ts'));
    }

    public function test_the_evaluating_guide_says_a_version_card_names_an_abandoned_evaluation_abandoned()
    {
        // Fails without: the guide saying nothing of what a version's card and a flow's band say of an abandoned evaluation (resources/dashboard/src/evaluation.ts)
        $guide = $this->page('docs/guides/evaluating.md');
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/evaluation.ts');

        foreach (['Evaluation 13 is abandoned', 'No result has been stored for some time.', 'Evaluation 12 stands.', 'Read the evaluation'] as $sentence) {
            $this->assertStringContainsString($sentence, $guide);
        }
        // With the template literal's closing backtick: the older sentence "It is abandoned: …" must not satisfy the heading.
        // And " Evaluation N stands." as the abandoned card says it: "Until it ends, evaluation N stands." of the card being played says the same words.
        foreach (['is abandoned`', 'No result has been stored for some time.', '` Evaluation ${evaluation.id} stands.`'] as $sentence) {
            $this->assertStringContainsString($sentence, $source);
        }
        $this->assertStringContainsString('Read the evaluation', file_get_contents(__DIR__.'/../../resources/dashboard/src/pages/Versions.vue'));
    }

    public function test_the_evaluating_guide_says_the_status_line_names_the_end_the_page_read()
    {
        // Fails without: the guide saying nothing of the sentences the page's own read says when it finds the evaluation ended (resources/dashboard/src/evaluation.ts)
        $guide = $this->page('docs/guides/evaluating.md');
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/evaluation.ts');

        foreach ([
            'Evaluation 13 ended: it passed.',
            'Evaluation 13 ended: it did not pass.',
            'Evaluation 13 ended in an error.',
            'Evaluation 13 is abandoned: no result has been stored for some time.',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $guide);
        }
        // The last with its closing backtick: "It is abandoned: …" of endedLine says the same words and is not the status line's.
        foreach ([' ended: it passed.', ' ended: it did not pass.', ' ended in an error.', ' is abandoned: no result has been stored for some time.`'] as $sentence) {
            $this->assertStringContainsString($sentence, $source);
        }
    }

    public function test_the_evaluating_guide_says_the_line_of_an_abandoned_evaluation_is_emptied_by_a_result_and_a_stops_reason_stays()
    {
        // Fails without: the guide saying the line is emptied "or ends" (on an end the line says how it ended), and saying nothing of a stop whose own reading failed (pages/Evaluation.vue, the watcher of `evaluation`)
        $guide = $this->page('docs/guides/evaluating.md');
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/pages/Evaluation.vue');

        $this->assertStringContainsString('(the line is emptied again if it stores a result; when it ends, the line says how)', $guide);
        $this->assertStringNotContainsString('if it stores a result, or ends', $guide);
        $this->assertStringContainsString('a stop from the page says its reason in the status line instead, never the end\'s sentence, and keeps it when the reading that followed the stop failed and a later one finds the end.', $guide);
        $this->assertStringContainsString("spoke.value === 'stopped' && stillSaid('stopped', one)", $source);
    }

    public function test_the_evaluating_guide_says_an_error_with_every_play_stored_is_settled()
    {
        // Fails without: the guide saying nothing of the settle an error with every play stored offers (resources/dashboard/src/evaluation.ts, evaluations/evaluate.ts, pages/Evaluation.vue)
        $guide = $this->page('docs/guides/evaluating.md');
        $root = __DIR__.'/../../resources/dashboard/src/';

        foreach ([
            'Every play is stored: nothing is played and nothing is spent.',
            'Settle the evaluation',
            'Settle evaluation 13?',
            'Evaluation 13 is being settled.',
        ] as $sentence) {
            $this->assertStringContainsString($sentence, $guide);
        }
        $this->assertStringContainsString('Every play is stored: nothing is played and nothing is spent.', file_get_contents($root.'evaluation.ts'));
        $this->assertStringContainsString('Settle the evaluation', file_get_contents($root.'evaluations/evaluate.ts'));
        // The dialog's heading, as the function that builds it says it.
        $this->assertStringContainsString('${settle ? \'Settle\' : \'Replay\'} evaluation ${at.evaluation.id}?', file_get_contents($root.'evaluations/evaluate.ts'));
        $this->assertStringContainsString(' is being settled.', file_get_contents($root.'pages/Evaluation.vue'));
    }

    public function test_the_evaluating_guide_says_a_replay_whose_own_reading_finds_it_ended_says_the_end()
    {
        // Fails without: the guide saying "is being played again." and "is being settled." of every replay and settle (pages/Evaluation.vue, wasReplayed)
        $guide = $this->page('docs/guides/evaluating.md');

        $this->assertStringContainsString('If the page\'s own reading after a replay or a settle already finds the evaluation ended, because a settle plays nothing and a worker may end it first, it says the end instead ("Evaluation 13 ended: it passed.", "Evaluation 13 ended: it did not pass." or "Evaluation 13 ended in an error."), once, and nothing of being played again or settled.', $guide);
    }

    public function test_the_changelog_says_the_flows_runs_are_counted_in_one_query(): void
    {
        // Fails without: the changelog's line of the runs of the flows counted in one query
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- The list of flows (`GET api/flows`) and a flow\'s page (`GET api/flows/{slug}`) now count runs in one query; each flow used to cost two. The numbers are the same.', $unreleased);
    }

    public function test_the_installation_page_and_the_changelog_say_what_the_runs_index_is_and_costs()
    {
        // Fails without: the installation page's bullet of the migration that indexes the runs by flow, trigger and status, and the changelog's line of it
        $this->assertStringContainsString('- `2026_12_10_000001_add_flow_trigger_status_index_to_plexus_runs` adds one index to `plexus_runs`, of `flow_id`, `triggered_by` and `status`, and alters no column and no row. The dashboard counts the runs of the flows it lists from it; until it has run, every page answers the same and that count reads every run row those flows keep. On a table of many runs the index takes time to build. MariaDB and MySQL go on writing runs while they build it, but the build begins and ends by waiting for the transactions open on the table, and every read and write of the table waits behind it while it waits. PostgreSQL holds every write to the table until the index is built, and SQLite every write to the database. So migrate at a quiet hour where the table holds many runs.', $this->page('docs/reference/installation.md'));
        $unreleased = $this->between('## [Unreleased]', '## [0.3.0]', 'CHANGELOG.md');
        $this->assertStringContainsString('- A migration, `2026_12_10_000001_add_flow_trigger_status_index_to_plexus_runs`. It adds one index to `plexus_runs` (`flow_id`, `triggered_by`, `status`), so the dashboard can count runs without reading their rows. It changes no column and no row. On a large table, run it at a quiet hour.', $unreleased);
    }

    public function test_the_run_pictures_words_count_the_three_steps_the_demo_run_has()
    {
        // Fails without: the picture's alt text in the README and in getting started saying "three steps" (the demo's run of `assistant` has start, reply and answered), the spec waiting for the heading "Step 2, reply", and the seeder writing the trigger's step of that run
        $this->assertStringContainsString('the table of its three steps, and what the reply step was given and returned.](docs/images/run.png)', $this->page('README.md'));
        $this->assertStringContainsString('the table of its three steps, and what the reply step was given and returned.](images/run.png)', $this->page('docs/getting-started.md'));
        $this->assertStringNotContainsString('the table of its two steps', $this->page('README.md'));
        $this->assertStringNotContainsString('the table of its two steps', $this->page('docs/getting-started.md'));

        // The Laravel 12 copy of the suite holds no browser specs, so the spec is read only where the directory is.
        if (is_dir(__DIR__.'/../../resources/dashboard/e2e')) {
            $this->assertFileExists(__DIR__.'/../../resources/dashboard/e2e/docs-shots.spec.ts');
            $spec = file_get_contents(__DIR__.'/../../resources/dashboard/e2e/docs-shots.spec.ts');
            $this->assertStringContainsString("name: 'Step 2, reply'", $spec);
            $this->assertStringNotContainsString('Step 1, reply', $spec);
        }

        // The columns after the port are only in the trigger's row of `assistant`: `fenced`'s trigger row has none of them on that line.
        $this->assertSame(1, substr_count(file_get_contents(__DIR__.'/../../workbench/database/seeders/DemoSeeder.php'), "'node_id' => 'start', 'type' => 'trigger.chat', 'port' => 'out', 'provider' => null, 'model' => null,"));
    }

    public function test_getting_started_says_where_its_run_picture_comes_from()
    {
        // Fails without: the sentence under the picture saying it comes from the package's demo data (a reader has no "demo"), and naming the two steps of the reader's own run, which the picture's table of steps does not show (docs/getting-started.md)
        $read = $this->between('## 5. Read the run', "\n## ", 'docs/getting-started.md');

        $this->assertStringContainsString("](images/run.png)\n\nThe picture shows a run from the repository's demo data, of a flow whose step `reply` is an agent. Your run of `hello` has two steps, `start` and `end`, and no tokens or cost; a trigger and an output record nothing as given, so each says \"Nothing recorded.\" there and shows only what it returned. What a run stores", $read);
        // The sentence is the one of a run's page, and the front page promises of this run only what it shows.
        $this->assertStringContainsString("'Nothing recorded.'", file_get_contents(__DIR__.'/../../resources/dashboard/src/runs/items.ts'));
        $this->assertStringContainsString('a trigger and an output store null', $this->page('docs/reference/run-records.md'));
        $this->assertStringContainsString('and its run is under Runs, with its two steps and what each returned.', $this->between('## Quick start', "\n## "));
        $this->assertStringNotContainsString("the demo's flow", $read);
    }

    public function test_the_dashboard_page_has_a_part_of_the_schedules_page_with_the_signs_five_readings()
    {
        $dashboard = $this->page('docs/guides/dashboard.md');
        $sources = __DIR__.'/../../resources/dashboard/src/';

        // Fails without: the section in the head's list, in the place App.vue gives it, and the page in the list of the pages.
        preg_match_all("/\{ to: '[^']+', label: '([^']+)' \}/", file_get_contents($sources.'App.vue'), $sections);
        $named = $sections[1];
        $this->assertCount(10, $named);
        $last = array_pop($named);
        $this->assertStringContainsString('ten sections, '.implode(', ', $named)." and {$last}", $dashboard);
        $this->assertStringContainsString('its ten sections ('.implode(', ', $sections[1]).';', $dashboard);
        $this->assertStringContainsString('(see [The Schedules page](#the-schedules-page))', $this->between('- **Schedules** ', "\n", 'docs/guides/dashboard.md'));

        $part = $this->between('### The Schedules page', "\n### ", 'docs/guides/dashboard.md');

        // Fails without: the picture of the page under its heading, taken by the spec of the pictures.
        $this->assertStringContainsString('](../images/schedules-page.png)', $part);
        // The Laravel 12 copy of the suite holds no browser specs, so the spec is read only where the directory is.
        if (is_dir(__DIR__.'/../../resources/dashboard/e2e')) {
            $this->assertStringContainsString("'schedules-page.png'", file_get_contents(__DIR__.'/../../resources/dashboard/e2e/docs-shots.spec.ts'));
        }

        // Fails without: the sign's five readings as a numbered list, in the order signOf() tries them, each in the page's words.
        $sign = $this->between('**The scheduler\'s sign.**', '**The list.**', 'docs/guides/dashboard.md');
        $this->assertSame(1, preg_match('/^1\. (.+)\n2\. (.+)\n3\. (.+)\n4\. (.+)\n5\. (.+)$/m', $sign, $readings));
        $component = file_get_contents($sources.'components/SchedulerSign.vue');
        foreach ([
            1 => ['This page cannot say when the scheduler last ran.', 'This page cannot say when the scheduler last ran.'],
            2 => ['The scheduler has not run on this host yet.', 'The scheduler has not run on this host yet.'],
            3 => ['The scheduler last ran 12 minutes ago, on 12 Dec 2026 at 17:48 UTC.', 'The scheduler last ran <span aria-live="off">{{ sign.ago }} ago</span>, on {{ sign.at }}.'],
            5 => ['The scheduler ran 40 seconds ago.', 'The scheduler ran {{ sign.ago }} ago.'],
        ] as $at => [$said, $source]) {
            $this->assertStringStartsWith("`{$said}`", $readings[$at]);
            $this->assertStringContainsString($source, $component);
        }
        config(['queue.default' => 'sync', 'plexus.queue.connection' => null]);
        $this->assertStringStartsWith('`'.app(TriggerResource::class)->scheduleQueue().'`', $readings[4]);
        $this->assertStringContainsString('`php artisan migrate`', $readings[1]);
        $this->assertStringContainsString('`routes/console.php`', $readings[2]);
        $this->assertStringContainsString('more than three minutes ago', $readings[3]);
        $this->assertStringContainsString('export const LATE_MS = 180_000', file_get_contents($sources.'schedules/page.ts'));
        $this->assertStringContainsString('export const REREAD_MS = 60_000', file_get_contents($sources.'schedules/page.ts'));
        // Fails without: whose clock counts the age, and when the page reads.
        $this->assertStringContainsString('The age is counted by the server\'s clock', $part);
        $this->assertStringContainsString('once a minute while its tab is visible, and at once when a hidden tab is shown again', $part);
        // Fails without: the order while no time has a next one, and how many flows the form's note names.
        $this->assertStringContainsString('While the queue cannot play the times, those that are on are ordered by flow and then by name.', $part);
        $this->assertStringContainsString('names the flows with times that it leaves out, at most five, and counts the rest', $part);
        $this->assertStringContainsString('const NAMED = 5', file_get_contents($sources.'schedules/page.ts'));
        // Fails without: the wait of the buttons for the read after a write, told where a switch and a delete are.
        $this->assertStringContainsString('After a save, a switch or a delete the buttons of the times do nothing until the page has read the times again, here and on the Schedules page.', $this->started());

        // Fails without: who reads the page, who sets a time there, for which flows, and where a sleeping time is set.
        $this->assertStringContainsString('Everyone whom `viewPlexus` allows may read it.', $part);
        $this->assertStringContainsString('One whom `triggerPlexus` allows also adds, edits, switches and deletes times there.', $part);
        $this->assertStringContainsString('It offers the flows whose active version starts at a schedule trigger', $part);
        $this->assertStringContainsString('An asleep time has "Open the flow" instead', $part);
        // Fails without: a save made from an old list, which is refused.
        $this->assertStringContainsString('`PUT api/flows/{slug}/schedules`', $part);
        $this->assertStringContainsString('When another person has changed the flow\'s times meanwhile, the save is refused', $part);

        // Fails without: the page's own sentence of a time that started no run, and why it names no cause.
        $this->assertStringContainsString('return at === \'\' ? null : `A time came and started no run: ${at}.`', file_get_contents($sources.'schedules/page.ts'));
        $this->assertStringContainsString('`A time came and started no run: 12 Dec 2026, 20:30.`', $part);
        $this->assertStringContainsString('the sign above the list says whether it runs now', $part);

        // Fails without: where the reason of a run that ended badly stands, and the line under the counts, whose second sentence is for one who may set times.
        $said = file_get_contents($sources.'schedules/page.ts');
        $this->assertStringContainsString("budget: 'its budget was spent'", file_get_contents($sources.'runs/failures.ts'));
        $this->assertStringContainsString('`1 Dec, 07:00 · its budget was spent`', $part);
        // Fails without: the reason of a run refused for the depth of its chain, in the page's failure words as the map has them.
        $this->assertStringContainsString("chain: 'the chain of runs reached its depth'", file_get_contents($sources.'runs/failures.ts'));
        $this->assertStringContainsString('`chain` the chain of runs reached its depth', $this->between('**A failure in words.**', "\n", 'docs/guides/dashboard.md'));
        foreach (['Times that need you stand first, then the soonest.', 'A change made here works at once, with no new version.'] as $sentence) {
            $this->assertStringContainsString($sentence, $said);
            $this->assertStringContainsString("`{$sentence}`", $part);
        }
        // Fails without: the name of the button that opens the menu, as assistive technology reads it.
        $this->assertStringContainsString('`Actions for the time ${entry.name}${of}`', file_get_contents($sources.'components/TimesOfFlows.vue'));
        $this->assertStringContainsString('"Actions for the time morning of Daily news"', $part);

        // Fails without: the None alone told of a time that is on; one that is off says why by its state.
        $this->assertStringContainsString('A time that is on and cannot be read says only `None`', $part);

        // Fails without: what stands in the place of a next time, and the widths under which the buttons are a menu and each time is a card.
        $why = file_get_contents($sources.'schedules/page.ts');
        $this->assertStringContainsString('`None while it is ${state}`', $why);
        foreach (['None while it is off', 'None while it is asleep', 'None while the times cannot run', 'None'] as $words) {
            $this->assertStringContainsString("`{$words}`", $part);
        }
        $this->assertStringContainsString("return said ? { words: 'None', tone: 'muted' } : { words: 'None while the times cannot run', tone: 'muted' }", $why);
        $this->assertStringContainsString("export const NEVER_WORDS = 'This time never comes, so it never runs.'", file_get_contents($sources.'trigger.ts'));
        $this->assertStringContainsString('`This time never comes, so it never runs.`', $part);
        $list = file_get_contents($sources.'components/TimesOfFlows.vue');
        foreach (['narrower than 1100 px' => '@min-[1100px]/times:flex', 'narrower than 900 px' => '@min-[900px]/times:block', 'from 640 px' => '@min-[640px]/times:grid-cols-2'] as $said => $drawn) {
            $this->assertStringContainsString($said, $part);
            $this->assertStringContainsString($drawn, $list);
        }
    }

    public function test_the_dashboard_page_says_what_the_read_of_every_flows_times_answers()
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $this->scheduled([$this->entry()], [], 'trigger.schedule');
        $read = $this->getJson('/plexus/api/schedules')->assertOk()->json();
        $part = $this->between('**The read.**', "\n### ", 'docs/guides/dashboard.md');

        // Fails without: the route and the keys of its answer, of the scheduler and of a flow, as the server writes them.
        $this->assertStringContainsString('`GET api/schedules`', $part);
        foreach ([$read, $read['scheduler'], $read['flows'][0]] as $keyed) {
            $this->assertStringContainsString('`{'.implode(', ', array_keys($keyed)).'}`', $part);
        }
        $this->assertSame(['trigger'], array_keys($read['can']));
        $this->assertStringContainsString('`can.trigger`', $part);
    }

    // Fails without: the guide's part of the Triggers page, its sentences as the page's source writes them
    public function test_the_dashboard_page_has_a_part_of_the_triggers_page(): void
    {
        $dashboard = $this->page('docs/guides/dashboard.md');
        $sources = __DIR__.'/../../resources/dashboard/src/';
        $words = file_get_contents($sources.'triggers/page.ts');

        // Fails without: the page in the list of the pages, after Schedules, and its part after the Schedules page's.
        $this->assertStringContainsString("\n- **Triggers** ", $this->between('- **Schedules** ', '- **Evaluations** ', 'docs/guides/dashboard.md'));
        $this->assertStringContainsString('(see [The Triggers page](#the-triggers-page))', $this->between('- **Triggers** ', "\n", 'docs/guides/dashboard.md'));
        $this->assertGreaterThan(strpos($dashboard, '### The Schedules page'), strpos($dashboard, '### The Triggers page'));
        $part = $this->between('### The Triggers page', "\n### ", 'docs/guides/dashboard.md');

        // Fails without: the picture of the page under its heading, taken by the spec of the pictures.
        $this->assertStringContainsString('](../images/triggers-page.png)', $part);
        // The Laravel 12 copy of the suite holds no browser specs, so the spec is read only where the directory is.
        if (is_dir(__DIR__.'/../../resources/dashboard/e2e')) {
            $this->assertStringContainsString("test('triggers-page.png'", file_get_contents(__DIR__.'/../../resources/dashboard/e2e/docs-shots.spec.ts'));
        }

        // Fails without: the rows of a record, an event and a flow trigger, and what the page says with nothing to list, as the page's source writes it.
        foreach (['`Record orders: created, updated`', '`Event order-paid`', '`Flow order-follow-up: done, failed`'] as $row) {
            $this->assertStringContainsString($row, $part);
        }
        foreach (["No flow starts at a record, an event, the end of a flow's run or a mail yet.", 'A flow trigger needs none of them.', "Until then no record, no event, no flow's end and no mail starts a flow."] as $sentence) {
            $this->assertStringContainsString($sentence, $words);
            $this->assertStringContainsString($sentence.'`', $part);
        }

        // Fails without: the section's place in the head, and the width under which the head's menu holds it.
        $this->assertSame(1, preg_match('/^  --breakpoint-head: ([\d.]+)rem;/m', file_get_contents($sources.'styles.css'), $head));
        $this->assertStringContainsString('"Triggers", after Schedules in the head,', $part);
        $this->assertStringContainsString('Under '.((float) $head[1] * 16).' px it is in the menu that "Menu" opens.', $part);

        // Fails without: the three drawings by the list's own width.
        $list = file_get_contents($sources.'components/TriggersOfFlows.vue');
        foreach (['narrower than 1100 px' => '@min-[1100px]/triggers:flex', 'narrower than 900 px' => '@min-[900px]/triggers:block', 'from 640 px' => '@min-[640px]/triggers:grid-cols-2'] as $said => $drawn) {
            $this->assertStringContainsString($said, $part);
            $this->assertStringContainsString($drawn, $list);
        }

        // Fails without: the guide's words for the hour of a last run with UTC after it, and for its cost on a line of its own.
        $this->assertStringContainsString('`13 Dec, 10:42 UTC`', $part);
        $this->assertStringContainsString('Where it has a cost, the cost stands on a line of its own under them, `0.00300 USD`.', $part);

        // Fails without: the names a screen reader hears, the question only Turn on asks, and what a save says.
        foreach ([
            'on: `Turn on the trigger of ${name}`' => '"Turn on the trigger of Paid thanks"',
            'off: `Turn off the trigger of ${name}`' => '"Turn off the trigger of Paid thanks"',
            'trial: `Have the trigger of ${name} watch only`' => '"Have the trigger of Paid thanks watch only"',
            '`Actions for the trigger of ${name}`' => '"Actions for the trigger of Paid thanks"',
            "asks: button.mode === 'on'" => 'Only "Turn on" asks first',
            'heading: `Turn the trigger of ${flow.name} on?`' => '`Turn the trigger of Paid thanks on?`',
            '`The trigger of ${name} is on.`' => '`The trigger of Paid thanks is on.`',
            '`The trigger of ${name} is off.`' => '`The trigger of Paid thanks is off.`',
            '`The trigger of ${name} watches only.`' => '`The trigger of Paid thanks watches only.`',
        ] as $source => $said) {
            $this->assertStringContainsString($source, $words);
            $this->assertStringContainsString($said, $part);
        }

        // Fails without: what is counted, the note under the list, and the reader's line with its command.
        $this->assertSame(1, preg_match('/export const NOTE =\s+"([^"]+)"/', $words, $note));
        $this->assertStringContainsString("`{$note[1]}`", $part);
        $this->assertStringContainsString('is in neither count and is never the last run.', $part);
        $this->assertStringContainsString("before: \"A trigger is turned on by someone who may set a flow's times, or with \", code: 'php artisan plexus:settings {flow} --trigger=on', after: '.'", $words);
        $this->assertStringContainsString("`A trigger is turned on by someone who may set a flow's times, or with php artisan plexus:settings {flow} --trigger=on.`", $part);

        // Fails without: when the page reads, at the Schedules page's minute.
        $this->assertStringContainsString("import { REREAD_MS } from '../schedules/page'", file_get_contents($sources.'pages/Triggers.vue'));
        $this->assertSame(1, preg_match('/export const REREAD_MS = ([\d_]+)\b/', file_get_contents($sources.'schedules/page.ts'), $every));
        $minutes = (int) str_replace('_', '', $every[1]) / 60_000;
        $this->assertStringContainsString($minutes === 1 ? 'once a minute' : "every {$minutes} minutes", $part);
    }

    // Fails without: the route and each key of its answer, a row's, a last run's and a day's, as the server writes them
    public function test_the_dashboard_page_says_what_the_read_of_every_trigger_answers(): void
    {
        Gate::define('viewPlexus', fn ($user = null) => true);
        $flow = $this->listening();
        $this->queued(['flow_id' => $flow->getKey(), 'version_id' => $flow->active_version_id, 'triggered_by' => 'record', 'status' => 'done']);
        $read = $this->getJson('/plexus/api/triggers')->assertOk()->json();
        $part = strstr($this->between('### The Triggers page', "\n### ", 'docs/guides/dashboard.md'), '**The read.**');
        $this->assertNotFalse($part);

        $this->assertStringContainsString('`GET api/triggers`', $part);
        $row = $read['flows'][0];
        foreach ([$read, $read['registered'], $row, $row['last'], $row['day']] as $keyed) {
            $this->assertStringContainsString('`{'.implode(', ', array_keys($keyed)).'}`', $part);
        }
        $this->assertSame(['trigger'], array_keys($read['can']));
        $this->assertStringContainsString('`can.trigger`', $part);
        // Fails without: the listener of a row said to be the flow's own, with nothing of what was recorded.
        $this->assertSame([[], 0, false], [$row['listener']['firings'], $row['listener']['kept'], $row['listener']['more']]);
        $this->assertStringContainsString('`firings` is empty, `kept` is 0 and `more` is false', $part);
    }

    public function test_the_dashboard_page_says_that_the_form_of_a_time_saves_from_what_the_page_had_when_it_opened()
    {
        $part = $this->started();

        // Fails without: the list and the stamp a save is made from (schedules/held.ts), in the parts of the box's reads and of a save.
        $this->assertStringContainsString('A save sends the whole list the page had when the form opened, with this time put in, where it stood or last, and that list\'s stamp (`trigger.stamp`)', $part);
        $this->assertStringContainsString('The form saves from the list and the stamp the page had when it opened, and a delete from those it had when its question was asked.', $part);
        $this->assertStringNotContainsString('so a read under them would move what they save', $part);
    }

    public function test_the_schedules_page_says_what_the_record_of_a_tick_tells_and_what_stays_unseen()
    {
        $schedules = $this->page('docs/guides/schedules.md');
        $part = $this->between('**Whether the scheduler runs.**', '**Telling someone of a run', 'docs/guides/schedules.md');

        // Fails without: the record of a tick, made at its start and shown on the Schedules page, and the old words taken away.
        $this->assertStringNotContainsString('It cannot see the tick itself.', $schedules);
        $this->assertStringNotContainsString('it is not written', $schedules);
        $this->assertStringContainsString('`php artisan plexus:schedule` records when it last started, in the table `plexus_ticks`. It does so at the start of the tick, before it reads any flow.', $part);
        $this->assertStringContainsString('[The Schedules page](dashboard.md#the-schedules-page)', $part);
        $this->assertStringContainsString('more than three minutes ago', $part);
        // Fails without: what a record that cannot be written changes, and what the command does before the migration has run.
        $this->assertStringContainsString('A record that cannot be written is passed to Laravel\'s `report()`, and changes neither the lines nor the exit code.', $part);
        $this->assertStringContainsString('Until the migration `2026_12_12_000001_create_plexus_ticks` has run, the command records nothing and works as before', $part);
        // Fails without: what ends the fault of an entry that cannot be read.
        $this->assertStringContainsString('not only the minutes it would have been due, until it is mended, switched off or deleted.', $schedules);
        // Fails without: what stays unseen, with the note of a missed time, whose limits the record does not lift.
        $this->assertStringContainsString('A tick that starts and then fails is recorded like one that ends well.', $part);
        $this->assertStringContainsString('The page tells two such faults, the queue\'s and that of an entry that cannot be read.', $part);
        $this->assertStringContainsString('any save of the flow after a missed time hides it until the next one', $part);
        $this->assertStringContainsString('- A fault in waking the runs that wait is not on the Schedules page.', $part);
        $this->assertStringContainsString('- A flow whose stored `schedules` are not a list, which only a write past the check can leave, shows no time on the Schedules page.', $part);

        // The record as the command makes it.
        $this->freezeTime();
        $this->artisan('plexus:schedule')->assertExitCode(0);
        $this->assertSame(now()->getTimestamp(), Tick::lastRan(Tick::SCHEDULE)?->getTimestamp());
    }

    public function test_the_installation_page_says_what_the_table_of_ticks_is_and_what_works_without_it()
    {
        // Fails without: the migration's line saying what the Schedules page says until it has run.
        $page = $this->page('docs/reference/installation.md');
        $this->assertStringContainsString('- `2026_12_12_000001_create_plexus_ticks` makes the table `plexus_ticks`, one row for each command that records when it last started, and alters nothing that exists.', $page);
        $this->assertStringContainsString('Until it has run, the command records nothing and works as before, and the dashboard\'s Schedules page says that it cannot tell when the scheduler last ran.', $page);

        // Fails without: the part on the update: both commands, what the old pages lack, and the key to forget after a rollback.
        $updating = $this->between('## Updating to 0.4.1', "\n## ", 'docs/reference/installation.md');
        $this->assertStringContainsString("```bash\nphp artisan plexus:install\nphp artisan migrate\n```", $updating);
        $this->assertStringContainsString('Without it the old pages stay, with no Schedules section.', $updating);
        $this->assertStringContainsString('php artisan cache:forget plexus:ticks-table', $updating);
        // Fails without: what the page does before the migration has run, and the rollback of this migration alone.
        $this->assertStringContainsString('Everything else on the page works, and the command does what it did before.', $updating);
        $this->assertStringContainsString('`php artisan migrate:rollback --step=1` while no later migration has run', $updating);
        // Fails without: what a host with cached routes does, whose new page would answer as the dashboard's catch-all does.
        $this->assertStringContainsString('If your application caches its routes, run `php artisan route:cache` again too.', $updating);
        $this->assertStringContainsString('`There is no such thing here.`', $updating);
        $this->assertStringContainsString("missing: 'There is no such thing here.'", file_get_contents(__DIR__.'/../../resources/dashboard/src/components/PageState.vue'));
        $this->assertStringContainsString("'plexus:ticks-table'", file_get_contents(__DIR__.'/../../src/Models/Tick.php'));
        $this->assertStringContainsString('what the updates to 0.7.0, 0.6.2, 0.6.0, 0.5.0, 0.4.1 and 0.4.0 ask of you', $page);
    }

    // Fails without: the part on updating to 0.5.0: the constraint, the commands in their order, the old routes' sentence and what starts paid runs
    public function test_the_installation_page_says_what_the_update_to_0_5_0_asks()
    {
        $updating = $this->between('## Updating to 0.5.0', "\n## ", 'docs/reference/installation.md');
        $this->assertStringContainsString('requires `^0.4` does not get 0.5.0 from `composer update`', $updating);
        $this->assertStringContainsString('`composer require neuromomentum/plexus:^0.5`', $updating);
        $this->assertStringContainsString("```bash\nphp artisan plexus:install\nphp artisan migrate\nphp artisan queue:restart\n```", $updating);
        $this->assertStringContainsString('Without it the old pages stay. They have no button for a trigger\'s mode, and their "Activate" turns on a trigger that the console or an imported file set on, with no warning in its dialog.', $updating);
        $this->assertStringContainsString('If your application caches its routes, run `php artisan route:cache` again too.', $updating);
        $this->assertStringContainsString('`The trigger could not be set.`', $updating);
        $this->assertStringContainsString("'The trigger could not be set.'", file_get_contents(__DIR__.'/../../resources/dashboard/src/listener.ts'));

        $paid = $this->between('### What starts paid runs, and what no longer does', "\n## ", 'docs/reference/installation.md');
        foreach ([
            '`triggerPlexus`' => 'dashboard.md#who-may-open-it',
            'Going back to a version whose trigger was turned on before' => 'triggers.md#when-it-watches-again',
            'a check of a case' => 'evaluating.md#playing-an-evaluation',
            'deeper than '.PlexusConfig::CHAIN_DEPTH => 'extending.md#a-tool-that-starts-a-flow',
        ] as $said => $link) {
            $this->assertMatchesRegularExpression('/^- .*'.preg_quote($said, '/').'.*'.preg_quote($link, '/').'/m', $paid);
        }

        // The newest update stands first, and says which of the older parts to read.
        $this->assertLessThan(strpos($this->page('docs/reference/installation.md'), '## Updating to 0.4.1'), strpos($this->page('docs/reference/installation.md'), '## Updating to 0.5.0'));
        foreach (['(#updating-to-041)', '(#updating-to-040)'] as $older) {
            $this->assertStringContainsString($older, $updating);
        }
    }

    public function test_the_changelog_says_what_to_run_for_the_schedules_page_and_what_a_flows_page_says_anew()
    {
        // Fails without: what is new in one sentence, then the two commands and what works until the migration has run.
        $new = $this->between('## [0.4.1]', '## [0.4.0]', 'CHANGELOG.md');
        $this->assertStringContainsString("\n\nThe dashboard has a Schedules page: the times of every flow in one list, and whether the scheduler that starts them runs.\n\nAfter updating, run `php artisan plexus:install` and `php artisan migrate`.", $new);
        $this->assertStringContainsString('The second makes one small table, `plexus_ticks`, and alters none. Until it has run, the page says that it cannot tell when the scheduler last ran. Everything else works, and `plexus:schedule` runs as before. If you cache your routes, run `php artisan route:cache` again too.', $new);
        $this->assertStringContainsString('(docs/reference/installation.md#updating-to-041)', $new);

        // Fails without: the command's record and the route of the read.
        $this->assertStringContainsString('- `plexus:schedule` records when it last started', $new);
        $this->assertStringContainsString('`GET api/schedules`', $new);

        // Fails without: the two sentences of a flow's page reworded, quoted as the server writes them.
        Gate::define('viewPlexus', fn ($user = null) => true);
        $this->scheduled([$this->entry()], [], 'trigger.manual');
        $this->assertStringContainsString('"'.$this->getJson('/plexus/api/flows/decide')->json('trigger.asleep.0').'"', $new);
        $this->scheduled([], [], 'trigger.schedule');
        DB::table('plexus_flows')->where('slug', 'decide')->update(['settings' => json_encode(['schedules' => [$this->entry(timezone: 'Mars/Olympus', on: false)]])]);
        $this->assertStringContainsString('"'.$this->getJson('/plexus/api/flows/decide')->json('trigger.schedules.0.fault').'"', $new);

        // Fails without: the buttons of a flow's page that wait for the read after a write.
        $this->assertStringContainsString('- After a save, a switch or a delete, the buttons of the times on a flow\'s page do nothing until the page has read the times again.', $new);

        // Fails without: the save that could write over another person's change.
        $this->assertStringContainsString('one could save over the other\'s change with no refusal', $new);
        $this->assertStringContainsString('A delete could also take away a time that the other person had just changed', $new);
        // Fails without: the refusal that goes when a time is saved.
        $this->assertStringContainsString('- On a flow\'s page, a refused switch or delete of a time was still said after a time had been saved.', $new);
        // Fails without: where a time that sleeps is changed, since the page gives it no button.
        $this->assertStringContainsString('A time that sleeps is still changed on its flow\'s page.', $new);
    }

    /** The row of $failure in the run records page's table. */
    // Fails without: the dashboard guide's part on saving a run as a case, with the button, the set's form and the three sentences of a run with no answer
    public function test_the_dashboard_guide_says_how_a_run_is_saved_as_a_case(): void
    {
        $part = $this->between('**Saving a run as a case.**', "\n**", 'docs/guides/dashboard.md');
        $sources = __DIR__.'/../../resources/dashboard/src/';

        $this->assertStringContainsString('>Save as a case</RouterLink>', file_get_contents($sources.'components/RunActions.vue'));
        foreach (['"Save as a case"', '`/flows/{slug}/case-set`'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        $words = file_get_contents($sources.'cases/fromRun.ts');
        foreach (['failed', 'has not ended', 'was refused'] as $why) {
            $sentence = " {$why}, so it has no answer to mark. Write both examples.";
            $this->assertStringContainsString($sentence, $words);
            $this->assertStringContainsString('`Run 812'.$sentence.'`', $part);
        }
    }

    // Fails without: the section on the gates saying what casePlexus now shows and lets a reader get from a run
    public function test_the_dashboard_guide_says_that_the_cases_gate_reads_a_run(): void
    {
        $part = $this->between('### Who may open it', '### Where it lives', 'docs/guides/dashboard.md');
        $facts = [
            '"Save as a case"',
            '`GET api/flows/{slug}/runs/{id}/case`',
            "the run's input, its answer",
            'the answers and notes of the people who approved in it or in the runs it called',
            'its steps with their failures',
            'how its calls failed',
            'the earlier turns of its conversation',
        ];
        foreach ($facts as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    // Fails without: the evaluating guide's part on what a case takes from a run and how such a case is played
    public function test_the_evaluating_guide_says_what_a_case_takes_from_a_run(): void
    {
        $part = $this->between('### A case made from a run', "\n### ", 'docs/guides/evaluating.md');
        $facts = [
            "The turns are the run's input",
            'the earlier turns of its conversation',
            'answered at an approval',
            'refused or failed',
            'without `route`, the way the run went',
            'A call that returned is played for real',
            'does not end `done` is counted as an error',
        ];
        foreach ($facts as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    private function failureRow(string $failure): string
    {
        $this->assertSame(1, preg_match('/^\| `'.$failure.'` \|.*$/m', $this->page('docs/reference/run-records.md'), $found), "The failure table has no row {$failure}.");

        return $found[0];
    }

    /** The sentence of a start refused inside an evaluation, as Plexus::run() and Plexus::queue() answer it. */
    private function evaluatingSentence(): string
    {
        $this->assertSame(1, preg_match("/RunFailure::EVALUATING, '([^']+)'/", file_get_contents(__DIR__.'/../../src/Plexus.php'), $found));

        return $found[1];
    }

    // Fails without: the run records page's table of the three columns and its part on what links two runs
    public function test_the_run_records_page_says_what_a_run_another_run_started_holds()
    {
        $records = $this->page('docs/reference/run-records.md');
        foreach (array_keys((new Origin(1, 0, 1))->columns()) as $column) {
            $this->assertStringContainsString("\n| `{$column}` | ", $records);
        }
        $this->assertStringContainsString('null, 0 and null', $records);
        $this->assertStringNotContainsString('nothing in the package writes them', $records);

        $started = $this->between('**A run that another run started.**', "\n\n**", 'docs/reference/run-records.md');
        foreach (['`Plexus::run()`', '`Plexus::queue()`', '`RunEnded`', '`RunWaiting`', 'in another process, is not linked', '`2026_12_14_000001_create_plexus_listeners_and_firings_and_add_chain_run_id_to_plexus_runs`'] as $said) {
            $this->assertStringContainsString($said, $started);
        }
    }

    // Fails without: the row `chain_budget` of the failures in run-records.md
    public function test_the_run_record_has_the_failure_of_a_chain_that_spent_its_budget()
    {
        $row = $this->failureRow(RunFailure::CHAIN_BUDGET);

        $this->assertStringContainsString('its chain had spent its budget', $row);
        $this->assertStringContainsString('What it may spend is bounded where a chain budget is set', $this->page('docs/reference/run-records.md'));
    }

    // Fails without: the `ended` row of the table of failures naming the type that ends a run so
    public function test_the_failure_table_has_the_code_of_a_run_a_step_ended(): void
    {
        $this->assertStringContainsString('`fail`', $this->failureRow(RunFailure::ENDED));
    }

    // Fails without: the part "When a step fails" of the node types page, with its two keys and the types that show each
    public function test_the_pages_name_the_two_settings_and_the_types_that_show_them(): void
    {
        $registry = $this->app->make(Registry::class);
        $part = $this->between('## When a step fails', "\n## ", 'docs/reference/node-types.md');
        $values = [FailureSettings::TRY_AGAIN => ['1', '2', '3'], FailureSettings::ON_FAILURE => [FailureSettings::PORT]];

        foreach (FailureSettings::KEYS as $key) {
            $this->assertSame(1, preg_match("/^\| `{$key}` \| (.+?) \| (.+?) \|/m", $part, $row), "{$key} has no row.");
            preg_match_all('/`([a-z0-9]+)`/', $row[1], $named);
            $this->assertSame($values[$key], $named[1], "The values of {$key}.");

            $shown = array_values(array_filter($registry->types(), fn (string $type) => in_array($key, array_column(FailureSettings::form($registry->nodeType($type)), 'key'), true)));
            preg_match_all('/`([a-z.]+)`/', $row[2], $listed);
            sort($shown);
            sort($listed[1]);
            $this->assertSame($shown, $listed[1], "The types that show {$key}.");
        }
    }

    // Fails without: the parts of run-records.md on tried and handled steps and of background-runs.md on `RunEnded`
    public function test_the_run_records_page_says_a_done_run_can_hold_failed_steps(): void
    {
        $steps = $this->between('## What a run records', "\n## ", 'docs/reference/run-records.md');
        foreach (['failed_steps', 'tried again', 'port `'.FailureSettings::PORT.'`'] as $said) {
            $this->assertStringContainsString($said, $steps);
        }

        $this->assertStringContainsString('failedSteps', $this->between('**The event.**', "\n### ", 'docs/guides/background-runs.md'));
    }

    // Fails without: the paragraph of extending.md on a host's own type and the two keys
    public function test_the_extending_page_says_the_two_keys_are_taken(): void
    {
        $part = $this->between('**The keys of a failed step.**', "\n\n", 'docs/reference/extending.md');
        foreach ([...FailureSettings::KEYS, 'canFail()', 'canTryAgain()'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    // Fails without: the part "Updating to 0.6.2" of the installation page, with its commands and that no address is set
    public function test_the_installation_page_says_what_the_update_to_0_6_2_asks(): void
    {
        $part = $this->between('## Updating to 0.6.2', "\n## ", 'docs/reference/installation.md');

        $commands = "php artisan migrate\nphp artisan plexus:install\nphp artisan queue:restart";
        $this->assertStringContainsString("```bash\n{$commands}\n```", $part);
        foreach (['`plexus_failure_mails`', '`failures.to`', '`PLEXUS_FAILURES_TO`'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        $this->assertNull(config('plexus.failures.to'));
        $this->assertStringContainsString('no mail goes out until you set an address', $part);
    }

    // Fails without: the part "Going back to 0.6.4" of the installation page, with the views that 0.6.4 cannot show
    public function test_the_installation_page_says_what_to_take_away_before_going_back_to_0_6_4(): void
    {
        $part = $this->between('## Going back to 0.6.4', "\n## ", 'docs/reference/installation.md');

        foreach ([
            'unknown type "'.ForEachNode::TYPE.'"', '(#going-back-to-059)',
            'php artisan view:clear', 'php artisan plexus:install', 'php artisan queue:restart',
        ] as $words) {
            $this->assertStringContainsString($words, $part, $words);
        }
        // The two views it names are the ones that read what the mail of 0.6.4 does not give them.
        foreach (['failed.blade.php', 'failed_text.blade.php'] as $view) {
            $this->assertStringContainsString("`{$view}`", $part);
            $source = (string) file_get_contents(__DIR__."/../../resources/views/{$view}");
            $this->assertStringContainsString('$at_item', $source);
        }
    }

    // Fails without: the part "Going back to 0.6.5", with what 0.6.5 answers a save of an offered flow's settings.
    public function test_the_installation_page_says_what_to_take_away_before_going_back_to_0_6_5(): void
    {
        $part = $this->between('## Going back to 0.6.5', "\n## ", 'docs/reference/installation.md');

        foreach (['stop offering every flow', '`settings.tool is not a known key`', 'php artisan plexus:install', 'php artisan queue:restart'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        $this->assertStringContainsString('(docs/reference/installation.md#going-back-to-065)', $this->page('CHANGELOG.md'));
    }

    // Fails without: the part "Updating to 0.7.0": the constraint, the commands in their order, the packages as composer.json names them, and what a host may have to change.
    public function test_the_installation_page_says_what_the_update_to_0_7_0_asks(): void
    {
        $part = $this->between('## Updating to 0.7.0', "\n## ", 'docs/reference/installation.md');
        $asked = json_decode($this->page('composer.json'), true)['require'];

        $this->assertStringContainsString("```bash\nphp artisan migrate\nphp artisan plexus:install\nphp artisan queue:restart\n```", $part);
        foreach ([
            '`composer require neuromomentum/plexus:^0.7`', 'php artisan route:cache', '`PLEXUS_MCP_PATH`', '`triggerPlexus`',
            '`'.StartedBy::MCP.'`', '`routes/ai.php`', '`X-Frame-Options: DENY`', '`schema()`',
        ] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        foreach (['laravel/ai', 'laravel/mcp'] as $package) {
            $least = ltrim($asked[$package], '^');
            foreach (['README.md', 'docs/reference/installation.md'] as $page) {
                $this->assertStringContainsString("`{$package}` {$least} or later", $this->page($page), $page);
            }
        }
        $this->assertStringContainsString('(docs/reference/installation.md#updating-to-070)', $this->page('CHANGELOG.md'));
    }

    // Fails without: the sample of the guide on outside agents, which names the address as a host's file does.
    public function test_the_mcp_config_sample_opens_the_address_as_a_hosts_file_reads_it(): void
    {
        $file = eval($this->sample('mcp-config'));
        config(['plexus.mcp' => $file['mcp']]);

        $this->assertSame(['mcp', ['throttle:10,1'], 50], [OffersConfig::path(), OffersConfig::middleware(), OffersConfig::wait()]);
    }

    // Fails without: the bounds, the names and the fixed sentences of the guide on outside agents, as the code holds them.
    public function test_the_outside_agents_guide_quotes_the_code(): void
    {
        $guide = $this->page('docs/guides/outside-agents.md');
        config(['plexus.hooks' => ['path' => 'hooks'], 'plexus.mcp' => ['path' => 'hooks/mcp']]);

        foreach ([
            (string) OffersConfig::fault(), QueuedRuns::INSIDE, RunNow::NOT_ASKED, BearerToken::UNKNOWN, InputDoesNotFit::SENTENCE,
            JsonBody::RUN_BYTES.' bytes', 'from 0 to '.OffersConfig::LONGEST_WAIT, OffersConfig::WAIT.' seconds',
            '`'.Offer::RESERVED.'`', '`'.StartedBy::MCP.'`', '`'.AgentTokens::caller('<the token\'s name>').'`',
        ] as $said) {
            $this->assertStringContainsString($said, $guide);
        }
    }

    // Fails without: the two boxes of outside agents on the dashboard's page, with their routes, their buttons and the sentences the code answers.
    public function test_the_dashboard_page_names_the_boxes_of_outside_agents(): void
    {
        $flow = $this->between('**A flow as a tool for outside agents.**', '**A flow\'s fences.**', 'docs/guides/dashboard.md');
        $triggers = $this->between('**The box of outside agents.**', '**The read.**', 'docs/guides/dashboard.md');
        $words = $this->page('resources/dashboard/src/offers.ts').$this->page('resources/dashboard/src/tokens.ts');

        foreach (['`api/flows/{slug}/tool`', OfferWriting::STALE, Offer::taken('morning_stories')] as $said) {
            $this->assertStringContainsString($said, $flow);
        }
        foreach (['`POST api/agent-tokens`', '`DELETE api/agent-tokens/{id}`'] as $said) {
            $this->assertStringContainsString($said, $triggers);
        }
        foreach (['Offer as a tool' => $flow, 'Stop offering' => $flow, 'Make a token' => $triggers, 'Only the flows chosen here' => $triggers] as $label => $part) {
            $this->assertStringContainsString("'{$label}'", $words);
            $this->assertStringContainsString("\"{$label}\"", $part);
        }
    }

    // Fails without: the part "Going back to 0.6.3" of the installation page and the changelog's line that leads to it
    public function test_the_installation_page_says_what_to_take_away_before_going_back_to_0_6_3(): void
    {
        $part = $this->between('## Going back to 0.6.3', "\n## ", 'docs/reference/installation.md');

        foreach (['unknown type "'.TransformNode::TYPE.'"', '(#going-back-to-059)', 'php artisan plexus:install', 'php artisan queue:restart'] as $words) {
            $this->assertStringContainsString($words, $part, $words);
        }
        $this->assertStringContainsString('(docs/reference/installation.md#going-back-to-063)', $this->page('CHANGELOG.md'));
    }

    // Fails without: the part "Going back to 0.6.1" of the installation page, with the views that 0.6.1 cannot show
    public function test_the_installation_page_says_what_to_clear_after_going_back_to_0_6_1(): void
    {
        $part = $this->between('## Going back to 0.6.1', "\n## ", 'docs/reference/installation.md');

        foreach (['`php artisan view:clear`', '`plexus_failure_mails`', '`failures.to`'] as $said) {
            $this->assertStringContainsString($said, $part);
        }
        // The two views it names are the ones that call the class 0.6.1 does not have.
        foreach (['waiting.blade.php', 'waiting_text.blade.php'] as $view) {
            $this->assertStringContainsString("`{$view}`", $part);
            $this->assertStringContainsString(Pages::class, (string) file_get_contents(__DIR__."/../../resources/views/{$view}"));
        }
    }

    // Fails without: the part "Going back to 0.5.9" of the installation page, with what 0.5.9 does not know
    public function test_the_installation_page_says_what_to_take_away_before_going_back_to_0_5_9(): void
    {
        $part = $this->between('## Going back to 0.5.9', "\n## ", 'docs/reference/installation.md');
        foreach ([FailNode::TYPE, ...FailureSettings::KEYS, FailureSettings::PORT] as $taken) {
            $this->assertStringContainsString("`{$taken}`", $part);
        }

        // The application's code is named first, then the three steps in their order.
        $at = array_map(fn (string $said) => strpos($part, $said), ['RunEnded::$failedSteps', "\n1. ", "\n2. ", "\n3. "]);
        $this->assertNotContains(false, $at);
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at);
    }

    // Fails without: the pages on failures, tools, fences and background runs naming the chain's refusal
    public function test_the_documentation_names_the_chain_refusal_and_its_setting()
    {
        $sentence = Chain::refusal(new Origin(1, PlexusConfig::CHAIN_DEPTH, 1))->text;
        $row = $this->failureRow(RunFailure::CHAIN);
        $this->assertStringContainsString('`plexus.chain.max_depth`', $row);
        $this->assertStringContainsString($sentence, $row);

        $tool = $this->between('### A tool that starts a flow', "\n### ", 'docs/reference/extending.md');
        foreach (['`Plexus::run()`', '`Plexus::queue()`', 'the chain of the run that called the tool', '`plexus.chain.max_depth`', $sentence, 'unsaved', '`status`', '`chain_budget`'] as $said) {
            $this->assertStringContainsString($said, $tool);
        }

        $refused = $this->between('### A refused run', "\n### ", 'docs/guides/fences.md');
        $this->assertStringContainsString('before any fence', $refused);
        $this->assertStringContainsString('`chain`', $refused);
        $this->assertStringContainsString('Four refusals come before any fence is asked.', $refused);
        $this->assertStringContainsString('`chain_budget`', $refused);
        $this->assertStringContainsString('reads the flow\'s fences alone', $this->between('### Asking before a run', "\n### ", 'docs/guides/fences.md'));
        $this->assertStringContainsString('`chain`', $this->between('**Asking.**', "\n", 'docs/guides/background-runs.md'));
        $this->assertStringContainsString('`chain_budget`', $this->between('**Asking.**', "\n", 'docs/guides/background-runs.md'));
    }

    // Fails without: the two callers of a trigger's run on both pages, and the refusal that is stored and not answered
    public function test_the_pages_say_what_a_triggers_run_is_and_that_its_refusal_is_stored()
    {
        $asked = $this->between("**From a record, an event, a flow's end or a mail.**", "\n", 'docs/guides/background-runs.md');
        $parts = ['(triggers.md)' => $asked, '(../guides/triggers.md)' => $this->between('Every run is a row in `plexus_runs`', "\n", 'docs/reference/run-records.md')];
        foreach ($parts as $link => $part) {
            foreach ([...array_map(fn (array $kind) => "`{$kind['prefix']}:<name>`", Trigger::KINDS), $link] as $said) {
                $this->assertStringContainsString($said, $part);
            }
        }

        $this->assertStringContainsString('unless a schedule asked for it, or a trigger at a record, an event, the end of a flow\'s run or a mail, whose refusals are stored at most once for each flow, reason and minute (see [Schedules](schedules.md) and [Triggers](triggers.md))', $this->between('**The states.**', "\n", 'docs/guides/background-runs.md'));

        // A run that is asked for has no key; one refused at the asking has one.
        foreach ($parts as $part) {
            $this->assertStringContainsString('no key, unless it was refused as the trigger asked for it', $part);
        }
        $counted = $this->between('It refuses a run, reason `rate`,', "\n", 'docs/guides/fences.md');
        foreach (Trigger::KINDS as $kind) {
            $this->assertStringContainsString("`{$kind['prefix']}:<name>`", $counted);
        }
        $this->assertStringContainsString('what a watching trigger recorded, `plexus_firings.input`', $this->between('**Privacy.**', "\n", 'docs/reference/run-records.md'));

        $row = $this->failureRow(RunFailure::CHAIN);
        $this->assertStringContainsString('From `Plexus::run()` and `Plexus::queue()` it comes back unsaved.', $row);
        foreach ([$row, $asked] as $refusal) {
            $this->assertStringContainsString('at most one for each flow, reason and minute', $refusal);
        }
    }

    // Fails without: the `evaluating` row and the guide's part on what a tool or a late commit starts
    public function test_the_evaluating_guide_says_that_an_evaluation_starts_no_run()
    {
        $sentence = $this->evaluatingSentence();
        $this->assertStringContainsString($sentence, $this->failureRow(RunFailure::EVALUATING));

        $playing = $this->between('### Playing an evaluation', "\n### ", 'docs/guides/evaluating.md');
        foreach ([$sentence, '`evaluating`', '`Plexus::run()`', '`Plexus::queue()`', '`Plexus::evaluating()`', '`DB::afterCommit()`', '`ShouldDispatchAfterCommit`', '[Triggers](triggers.md'] as $said) {
            $this->assertStringContainsString($said, $playing);
        }
        $this->assertStringContainsString('`evaluating`', $this->between('### A refused run', "\n### ", 'docs/guides/fences.md'));
        $this->assertStringContainsString('`evaluating`', $this->between('**Asking.**', "\n", 'docs/guides/background-runs.md'));
        $this->assertStringContainsString('While an evaluation plays a run, or a check of a case is called, it is refused', $this->between('**The key.**', "\n", 'docs/guides/background-runs.md'));
    }

    // Fails without: the guide's paragraph on a check, and the pages that say when `evaluating` is the reason
    public function test_the_pages_say_that_a_check_starts_nothing_wherever_it_is_called()
    {
        $check = $this->between('**A check starts nothing.**', "\n\n", 'docs/guides/evaluating.md');
        foreach (['`Plexus::check()`', '`Plexus::evaluating()` is true', '`Plexus::run()` and `Plexus::queue()`', 'no run is played', '`plexus:eval`', 'look at its `status`', '`DB::afterCommit()`', 'a job that the check puts on the queue', '`ShouldDispatchAfterCommit`', 'inside one of its own'] as $said) {
            $this->assertStringContainsString($said, $check);
        }

        $this->assertStringContainsString('What a check of yours does while it is called is not heard either', $this->between('### What is not heard', "\n### ", 'docs/guides/triggers.md'));
        $this->assertStringContainsString('a check of a case is called', $this->between('### A refused run', "\n### ", 'docs/guides/fences.md'));
        $this->assertStringContainsString('a check of a case is called', $this->between('**Asking.**', "\n", 'docs/guides/background-runs.md'));
        $this->assertStringContainsString('a check of a case (`Plexus::check()`)', $this->between('### A tool that starts a flow', "\n### ", 'docs/reference/extending.md'));
    }

    // Fails without: the triggers guide's words that a check called at an activation puts off no event to the commit
    public function test_the_triggers_guide_says_that_an_activation_calls_the_checks_outside_a_transaction()
    {
        $late = $this->between('- An event marked `ShouldDispatchAfterCommit`', "\n- ", 'docs/guides/triggers.md');
        $this->assertStringContainsString('When the dashboard saves a case or a version is activated, they are called outside one', $late);
        $this->assertStringContainsString('raised while the check is called and starts nothing', $late);
    }

    // Fails without: the triggers guide's words on the rows an event waits for, held a moment and after the checks of the cases were called
    public function test_the_triggers_guide_says_which_rows_an_event_waits_for()
    {
        $cost = $this->between('### What an event costs', "\n### ", 'docs/guides/triggers.md');
        $this->assertStringNotContainsString('for as long as your checks take', $cost);
        $this->assertStringNotContainsString('Keep a check that calls a model', $cost);
        $this->assertStringContainsString('The checks of a flow\'s cases are called before these rows are taken', $cost);
        $this->assertStringContainsString('inside a transaction of your own', $cost);
    }

    // Fails without: the two guides' words on a run whose job a rollback took away, with the sentence the run holds, and whose commit a job waits for
    public function test_the_guides_say_what_a_rollback_does_to_a_queued_run()
    {
        $asked = $this->between('**Inside a transaction.**', "\n\n", 'docs/guides/background-runs.md');
        $event = $this->between('- With several database connections,', "\n- ", 'docs/guides/triggers.md');
        foreach ([$asked, $event] as $part) {
            foreach (['`'.Run::ROLLED_BACK.'`', 'closed at once as `failed`', '`'.RunFailure::QUEUE.'`', '`after_commit`', '`database` queue'] as $said) {
                $this->assertStringContainsString($said, $part);
            }
        }

        $this->assertStringContainsString('after the last of the transactions open at that moment has committed', $asked);
        $this->assertStringContainsString('Plexus does not watch for this', $asked);
        $this->assertStringNotContainsString('committed at once, and expires', $asked);
    }

    // Fails without: the dashboard guide's line under a cut row, quoted from listener.ts, the bound and the key `cut` in both reads
    public function test_the_dashboard_guide_says_that_long_values_are_cut()
    {
        $this->assertSame(1, preg_match("/ cut: '([^']+)'/", file_get_contents(__DIR__.'/../../resources/dashboard/src/listener.ts'), $line));
        $this->assertStringContainsString("`{$line[1]}`", $this->between('**What a watching trigger recorded.**', "\n\n", 'docs/guides/dashboard.md'));

        $read = $this->between('What a watching trigger recorded is read by `GET api/flows/{slug}/firings`', "\n\n", 'docs/guides/dashboard.md');
        foreach (['`{id, at, event, subject, changed, fields, cut}`', 'longer than '.Lengths::LINE.' characters', '`…`', 'how many fields there are'] as $said) {
            $this->assertStringContainsString($said, $read);
        }
        $this->assertStringContainsString('`cut`', $this->between('- `firings`, the five newest', "\n", 'docs/guides/dashboard.md'));
    }

    // Fails without: the dashboard guide's order of a save of cases, the checks before the flow's row is held
    public function test_the_dashboard_guide_says_that_a_save_of_cases_calls_the_checks_before_it_holds_the_flow()
    {
        $writes = $this->between('The writes are four, each under `casePlexus`', "\n\n", 'docs/guides/dashboard.md');
        $this->assertStringNotContainsString('In one transaction each write reads the flow\'s row again', $writes);
        $this->assertStringContainsString('all before it holds the flow\'s row', $writes);
        $this->assertStringContainsString('compares the stamp once more', $writes);
    }

    // Fails without: the evaluating guide's order of a settle, what a host's own transaction makes of it, and which moments call the checks inside a transaction
    public function test_the_evaluating_guide_says_when_the_checks_are_called_while_a_row_is_held()
    {
        $gate = $this->between('A version\'s mark follows its **latest counting evaluation**', "\n\n", 'docs/guides/evaluating.md');
        $this->assertStringNotContainsString('from its first read to its write', $gate);
        $this->assertStringContainsString('A settle first reads the flow\'s cases, which calls their checks, and then holds the version\'s row', $gate);
        $this->assertStringContainsString('Inside a transaction of your own', $gate);

        $check = $this->between('**A check starts nothing.**', "\n\n", 'docs/guides/evaluating.md');
        $this->assertSame(1, preg_match('/Plexus calls the checks inside one of its own [^.]+\./', $check, $inside));
        foreach (['`Plexus::cases()`', '`plexus:cases`', 'an import', 'is overruled'] as $moment) {
            $this->assertStringContainsString($moment, $inside[0]);
        }
        foreach (['dashboard', 'activated', 'started'] as $moment) {
            $this->assertStringNotContainsString($moment, $inside[0]);
        }
    }

    // Fails without: the migration's line on what holds until it has run, its index's cost and what a rollback leaves
    public function test_the_installation_page_says_what_the_chains_migration_costs_and_how_to_roll_it_back()
    {
        $line = $this->between('- `2026_12_14_000001_', "\n", 'docs/reference/installation.md');
        foreach (['one nullable column, `chain_run_id`, with an index', 'stores no starter', 'the index takes time to build', 'migrate at a quiet hour', '"'.Listener::NOT_MIGRATED.'"', 'no version of any flow can be activated, a chat flow\'s among them', 'answers 500', 'cannot be set to watch'] as $said) {
            $this->assertStringContainsString($said, $line);
        }
        // The evaluation's refusal asks nothing of the migration.
        $this->assertStringContainsString('Inside an evaluation such a start is refused all the same', $line);

        $this->assertSame(1, preg_match("/RememberedTables::tableThere\('([^']+)'/", file_get_contents(__DIR__.'/../../src/Models/Listener.php'), $key));
        $this->assertStringContainsString("`php artisan cache:forget {$key[1]}`", $line);
        $this->assertStringContainsString("`{$key[1]}`", $this->between('**The table of waits.**', "\n", 'docs/guides/settings.md'));
    }

    // Fails without: both pages saying that Plexus makes the mark and which command sets a mode with it
    public function test_the_pages_say_where_the_mark_of_a_triggers_mode_comes_from()
    {
        foreach (['docs/reference/flow-file.md', 'docs/guides/fences.md'] as $file) {
            $said = $this->between('Plexus makes the mark', "\n\n", $file);
            $this->assertStringContainsString('`php artisan plexus:settings <flow> --trigger=', $said, $file);
        }
    }

    // Fails without: the exceptions of fences.md, and the key `trigger` and the mode's save in the part on a host's check
    public function test_the_fences_page_says_that_a_triggers_refusal_is_stored_and_that_a_check_meets_its_mode()
    {
        $refused = $this->between('### A refused run', "\n### ", 'docs/guides/fences.md');
        $this->assertStringContainsString('Four exceptions.', $refused);
        $this->assertStringContainsString('(triggers.md#the-fences-and-the-chain)', $refused);
        $check = $this->between('### A host\'s check', "\n### ", 'docs/guides/fences.md');
        foreach ([
            'may hold `trigger`',
            "the dashboard's writes (the fences, the times and a trigger's mode)",
            "on the writes of the times, of the fences and of a trigger's mode while the flow's row is held for update",
            "its times, its fences and its trigger's mode too",
            'the save of a trigger\'s mode 422 `'.TriggerModeWriting::APPLICATION.'`',
        ] as $said) {
            $this->assertStringContainsString($said, $check);
        }
    }

    /** The changelog's part of 0.5.0 under $heading, or what stands before its first one for ''. */
    private function partOfV050(string $heading): string
    {
        $new = $this->between('## [0.5.0]', "\n## [0.4.3]", 'CHANGELOG.md');
        $parts = preg_split('/(?=\n### )/', $new);

        return $heading === '' ? $parts[0] : implode('', preg_grep('/\A'.preg_quote($heading, '/').'/', $parts));
    }

    // Fails without: the changelog's lines on the two triggers, the watching, the mode and what an update meets
    public function test_the_changelog_says_what_v050s_triggers_add()
    {
        $parts = [
            '' => ['a version that starts at a record or an event cannot be activated'],
            "\n### Added\n" => ['`trigger.record`', '`trigger.event`', '`Plexus::record()`', '`Plexus::event()`', '`Plexus::withoutTriggers()`', 'A new trigger only watches', 'gives an event another `version`', '`php artisan plexus:settings <flow> --trigger=on`', '(docs/guides/triggers.md)'],
            "\n### Changed\n" => ['One that a trigger asks for is stored', 'Plexus 0.4.3 and older refuse settings and a flow file that hold `trigger`', 'every save of its settings is refused there', '`ShouldDispatchAfterCommit`', '`Plexus::settingsCheck()`'],
        ];

        foreach ($parts as $heading => $said) {
            foreach ($said as $words) {
                $this->assertStringContainsString($words, $this->partOfV050($heading));
            }
        }
    }

    // Fails without: the changelog's lines on the migration, the chain, its bound and the refusal in a run or a check
    public function test_the_changelog_says_what_a_host_whose_tools_start_runs_must_know()
    {
        $new = $this->between('## [0.5.0]', "\n## [0.4.3]", 'CHANGELOG.md');
        $said = [
            '`php artisan migrate`', '`plexus_listeners`', '`plexus_firings`', 'Until it has run, runs play as before',
            '`origin_run_id`', '`origin_depth`', '`chain_run_id`', '`Plexus::evaluating()`', '`evaluating`',
            'a check of a case (`Plexus::check()`) is called', '`Plexus::run()` or `Plexus::queue()`', '`RunEnded` or `RunWaiting`', '`chain`', "`'chain' => ['max_depth' => 10]`", 'up to '.PlexusConfig::CHAIN_DEEPEST, 'deeper than '.PlexusConfig::CHAIN_DEPTH,
        ];
        foreach ($said as $words) {
            $this->assertStringContainsString($words, $new);
        }
    }

    // Fails without: the changelog's other commands, what the migration holds, who may now start paid runs, and the dashboard's lines
    public function test_the_changelog_says_what_else_to_do_for_the_triggers_and_what_the_dashboard_shows_of_them()
    {
        $said = [
            '' => ['`composer require neuromomentum/plexus:^0.5`', '(docs/reference/installation.md#updating-to-050)', 'run `php artisan plexus:install`', '`php artisan queue:restart`', '`php artisan route:cache`', 'It changes no column and no row that exists.', 'PostgreSQL holds every read and write of `plexus_runs`'],
            "\n### Changed\n" => ['`triggerPlexus`', 'before you update', '(docs/guides/triggers.md#when-it-watches-again)'],
            "\n### Fixed\n" => ['once the question has closed'],
        ];
        foreach ($said as $heading => $words) {
            foreach ($words as $one) {
                $this->assertStringContainsString($one, $this->partOfV050($heading));
            }
        }

        $added = $this->partOfV050("\n### Added\n");
        foreach (['graph/builtIn.ts' => ['Record trigger', 'Event trigger'], 'listener.ts' => ['Turn on', 'Show 20 more'], 'runs/failures.ts' => ['the chain of runs reached its depth']] as $file => $quoted) {
            $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/'.$file);
            foreach ($quoted as $one) {
                $this->assertStringContainsString("'{$one}'", $source);
                $this->assertStringContainsString("\"{$one}\"", $added);
            }
        }
    }

    // Fails without: the changelog's lines on conditions, the window and an event's subject, what to run and know, and the two mends
    public function test_the_changelog_says_what_v051_adds()
    {
        $parts = preg_split('/(?=\n### )/', $this->between('## [0.5.1]', "\n## [0.5.0]", 'CHANGELOG.md'));
        $part = fn (string $heading) => implode('', preg_grep('/\A'.preg_quote($heading, '/').'/', $parts));
        $said = [
            '## [0.5.1]' => ['There is no migration.', '`php artisan plexus:install`', '`php artisan queue:restart`', '`plexus:schedule` runs every minute', 'is met by no event', 'If you go back to 0.5.0'],
            "\n### Added\n" => ['`when`', 'up to '.Conditions::MOST.' conditions', '`coalesce_seconds`', 'from '.Trigger::WINDOW_LEAST.' to '.Trigger::WINDOW_MOST, '`subject:`', '"Only when"', '"One run for"', '`firing:{id}`', '(docs/guides/triggers.md#only-some-events-start-a-run)', '(docs/guides/triggers.md#one-run-for-several-events)'],
            "\n### Fixed\n" => ['`php artisan plexus:activate`', 'cannot start a run on this host', '"Off at once."', 'the newest version too'],
        ];
        foreach ($said as $heading => $words) {
            foreach ($words as $one) {
                $this->assertStringContainsString($one, $part($heading));
            }
        }
    }

    // Fails without: the changelog's lines on the Triggers page, its read, the head's fold and its widths, what to run
    public function test_the_changelog_says_what_v052_adds(): void
    {
        $parts = preg_split('/(?=\n### )/', $this->between("\n## [0.5.2]", "\n## [0.5.1]", 'CHANGELOG.md'));
        $part = fn (string $heading) => implode('', preg_grep('/\A'.preg_quote($heading, '/').'/', $parts));
        $said = [
            "\n## [" => ['Triggers', 'There is no migration.', '`php artisan plexus:install`', '`php artisan route:cache`'],
            "\n### Added\n" => ['Triggers page', '`GET api/triggers`', '`viewPlexus`', '`triggerPlexus`', '(docs/guides/dashboard.md#the-triggers-page)'],
            "\n### Changed\n" => ['"Menu"', 'under 1000 px', 'under 768 px'],
        ];
        foreach ($said as $heading => $words) {
            foreach ($words as $one) {
                $this->assertStringContainsString($one, $part($heading));
            }
        }
    }

    // Fails without: the changelog's lines on the job's waiting and its closed run, the checks and the rows, the deadlock and the cut values, and what to run
    public function test_the_changelog_says_what_the_four_mends_change()
    {
        $parts = preg_split('/(?=\n### )/', $this->between("\n## [0.5.2]", "\n## [0.5.1]", 'CHANGELOG.md'));
        $part = fn (string $heading) => implode('', preg_grep('/\A'.preg_quote($heading, '/').'/', $parts));
        $said = [
            "\n## [" => ['There is no migration.', '`php artisan plexus:install`', '`php artisan queue:restart`'],
            "\n### Changed\n" => ['`after_commit`', 'after the last of them commits', '`ShouldDispatchAfterCommit`', 'starts nothing', 'your listener of `RunEnded`'],
            "\n### Fixed\n" => ['`'.Run::ROLLED_BACK.'`', 'with the failure `'.RunFailure::QUEUE.'`', 'before any of these rows is held', 'deadlock', 'longer than '.Lengths::LINE.' characters', '`cut`'],
        ];
        foreach ($said as $heading => $words) {
            foreach ($words as $one) {
                $this->assertStringContainsString($one, $part($heading));
            }
        }
    }

    // Fails without: the part of flow-file.md on settings.trigger: its keys, its problems and each kind's version
    public function test_the_flow_file_page_says_what_the_triggers_mode_holds_and_when_it_counts()
    {
        $part = $this->between('**The trigger\'s mode.**', "\n\n", 'docs/reference/flow-file.md');

        foreach (['`settings.trigger`', '`listens`', '`mode`', ...array_map(fn (string $mode) => "`{$mode}`", Mode::ALL)] as $named) {
            $this->assertStringContainsString($named, $part);
        }
        foreach ([...Settings::problems(['trigger' => 'on']), ...Settings::problems(['trigger' => ['<key>' => 1]])] as $problem) {
            $this->assertStringContainsString("`{$problem}`", $part);
        }
        $this->assertStringContainsString('A mode counts only for the trigger whose mark it holds', $part);
        $this->assertStringContainsString('only where the active version\'s trigger has the same mark', $part);
        $this->assertStringContainsString('A record\'s version is made of the class and the fields given to `Plexus::record()`', $part);
        $this->assertStringContainsString('An event\'s version is only the one given to `Plexus::event()`', $part);
        $this->assertStringContainsString('a trigger that is on goes back to trial, and one that is off stays off', $part);
    }

    // Fails without: --trigger in the row of plexus:settings, the command's sentences and what a file does to the mode
    public function test_the_console_page_says_how_the_triggers_mode_is_set_and_what_a_file_does_to_it()
    {
        $this->assertSame(1, preg_match('/^\| `php artisan plexus:settings [^|]+\| (.+) \|$/m', $this->page('docs/reference/console.md'), $row));
        $command = file_get_contents(__DIR__.'/../../src/Console/FlowSettings.php');
        $sentences = [
            'The trigger of {$flow->slug} is {$mode}.' => 'The trigger of <slug> is <mode>.',
            'Give a file or --trigger, not both.' => 'Give a file or --trigger, not both.',
            '--trigger takes on, off or trial.' => '--trigger takes on, off or trial.',
            '{$flow->slug} has no active version that starts at a record, an event, the end of a flow\'s run or a mail.' => '<slug> has no active version that starts at a record, an event, the end of a flow\'s run or a mail.',
        ];

        foreach ($sentences as $written => $shown) {
            $this->assertStringContainsString($written, $command);
            $this->assertStringContainsString("`{$shown}`", $row[1]);
        }
        $this->assertStringContainsString('`'.Mode::FIXED.'`', $row[1]);
        $this->assertStringContainsString('`'.Mode::GONE.'`', $row[1]);
        $this->assertStringContainsString('for an event it is only the version given to `Plexus::event()`', $row[1]);
        $this->assertStringContainsString('The file replaces every setting, the trigger\'s mode among them, so a file written before the trigger was turned on returns it to watching.', $row[1]);
    }

    // Fails without: the changelog's line on the pages that read every stored run for the last run of each time
    public function test_the_changelog_says_the_schedules_page_no_longer_reads_every_run(): void
    {
        // The whole page, since a release moves the line from Unreleased under its own heading.
        $this->assertStringContainsString("On MySQL, the Schedules page and a flow's page no longer read every stored run to find the last run of each time.", $this->page('CHANGELOG.md'));
    }

    // Fails without: the schedules part's paragraph on a time whose input does not fit, the reason input of its line, and the failure input's row
    public function test_the_pages_say_a_time_whose_input_does_not_fit_is_stored_as_a_refused_run(): void
    {
        Queue::fake();
        $flow = $this->scheduled([$this->entry('morning', '* * * * *', 'UTC', [])]);
        $this->withInput($flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);

        [, $out] = $this->tick('2026-12-07 06:00:00');
        $refused = Run::query()->where('failure', RunFailure::INPUT)->sole();
        $this->assertSame(["Stored run {$refused->getKey()} of decide as refused (input) for the schedule morning."], $out);

        $part = $this->between('## Schedules', "\n## ", 'docs/guides/schedules.md');
        $heading = 'Refused: '.$this->failureWordsOf(RunFailure::INPUT).' ('.RunFailure::INPUT.')';
        foreach (['`'.$refused->output['text'].'`', '`'.$heading.'`', 'The reason is `overlap`, `'.RunFailure::INPUT.'` or a fence\'s.', '[What a run is given](../reference/node-types.md#triggermanual)'] as $said) {
            $this->assertStringContainsString($said, $part);
        }

        $row = $this->failureRow(RunFailure::INPUT);
        foreach (['`'.$heading.'`', '`Plexus::run()`', '`Plexus::queue()`', '`'.class_basename(InputDoesNotFit::class).'`', '[Schedules](../guides/schedules.md)'] as $said) {
            $this->assertStringContainsString($said, $row);
        }
        $this->assertStringContainsString('or one of the last three of this table', $this->page('docs/reference/run-records.md'));
        $this->assertStringContainsString('with the reason `'.RunFailure::INPUT.'`', $this->between('refusals come before any fence is asked.', "\n\n", 'docs/guides/fences.md'));
    }

    // Fails without: the exception by its class name in the getting started page and the background runs guide, with its message and what it carries
    public function test_the_pages_say_what_a_call_from_code_meets_where_the_input_does_not_fit(): void
    {
        $flow = $this->scheduled([], [], 'trigger.manual');
        $this->withInput($flow, [['name' => 'order', 'type' => 'integer', 'required' => true]]);

        try {
            $this->app->make(Plexus::class)->run('decide', ['text' => 'Hi']);
            $this->fail('A call that does not fit is no exception.');
        } catch (InputDoesNotFit $misfit) {
            $message = $misfit->getMessage();
            $this->assertSame(['order' => ['order is required']], $misfit->problems());
        }
        $this->assertSame(0, Run::query()->count());

        $this->assertStringContainsString('`NeuroMomentum\\Plexus\\Exceptions\\InputDoesNotFit`', $this->page('docs/getting-started.md'));
        $asking = $this->between('**Asking.**', "\n\n", 'docs/guides/background-runs.md');
        foreach (['`'.class_basename(InputDoesNotFit::class).'`', '`'.$message.'`', '`problems()`', '`sentences()`', '`version`', 'before anything is stored', 'answers that run'] as $said) {
            $this->assertStringContainsString($said, $asking);
        }
        $this->assertTrue(method_exists(InputDoesNotFit::class, 'problems') && method_exists(InputDoesNotFit::class, 'sentences'));
        $this->assertStringContainsString('`'.InputDoesNotFit::SENTENCE.'`', $this->between('**From the console.**', "\n\n", 'docs/guides/background-runs.md'));
    }

    // Fails without: the evaluation guide's turn without a text, its refusal of turns that do not fit, the fill from an earlier run, and the console's two rows
    public function test_the_pages_say_what_an_evaluation_and_the_console_do_with_an_input_that_does_not_fit(): void
    {
        $registry = $this->app->make(Registry::class);
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $set['cases'][0]['turns'] = [['order' => 1042]];
        $this->assertSame([['order' => 1042]], CaseSet::fromArray($set, $registry)->toArray()['cases'][0]['turns']);

        $version = $this->withInput($this->scheduled([], [], 'trigger.manual'), [['name' => 'order', 'type' => 'integer', 'required' => true]]);
        $misfits = InputFields::turnsMisfit($version, CaseSet::fromArray(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true), $registry));

        $guide = $this->page('docs/guides/evaluating.md');
        $fill = file_get_contents(__DIR__.'/../../resources/dashboard/src/components/FillFromStart.vue');
        foreach (["'Fill it from an earlier run'", "'Fill it from a firing'"] as $label) {
            $this->assertStringContainsString($label, $fill);
        }
        foreach ([
            'or an object whose `text`, where it has one, is a string',
            '`'.TurnsDoNotFit::sentence(1, $version->number).'`',
            '`'.TurnsDoNotFit::sentence(count($misfits), $version->number).'`',
            '`'.$misfits[0].'`',
            'A replay is not checked again',
            '"Fill it from an earlier run"',
            '"Fill it from a firing"',
            'whatever its input',
        ] as $said) {
            $this->assertStringContainsString($said, $guide);
        }

        $console = $this->page('docs/reference/console.md');
        $this->assertSame(1, preg_match('/^\| `php artisan plexus:run <flow>[^|]+\| (.+) \|$/m', $console, $run));
        $this->assertStringContainsString('`'.InputDoesNotFit::SENTENCE.'`', $run[1]);
        $this->assertSame(1, preg_match('/^\| `php artisan plexus:eval <flow> \[version\][^|]+\| (.+) \|$/m', $console, $eval));
        $this->assertStringContainsString('`'.strtr(TurnsDoNotFit::sentence(7, 8), ['7' => '<n>', '8' => '<version>']).'`', $eval[1]);
        $this->assertStringContainsString('`<case>, turn <k>: <sentence>`', $eval[1]);
    }

    // Fails without: the node types page's sentences of a start that does not fit and of a list that cannot be read, each as the code says it
    public function test_the_node_types_page_quotes_the_sentences_of_the_check_and_of_the_list(): void
    {
        $page = $this->page('docs/reference/node-types.md');
        foreach (InputFields::TRIGGERS as $type) {
            $this->assertStringContainsString('| `input` | list of fields |', $this->between("### `{$type}`", "\n### ", 'docs/reference/node-types.md'), $type);
        }
        $this->assertSame(1, preg_match('/^\| `type` \| (.+) \|$/m', $page, $types));
        foreach (InputFields::TYPES as $type) {
            $this->assertStringContainsString("`{$type}`", $types[1]);
        }

        $text = fn (string $name, array $more = []) => ['name' => $name, 'type' => 'string'] + $more;
        $fields = [
            ['name' => 'order', 'type' => 'integer', 'required' => true], $text('tone', ['one_of' => ['warm', 'plain']]), $text('tags', ['list' => true]),
            ['name' => 'price', 'type' => 'number'], ['name' => 'ready', 'type' => 'boolean'], $text('note'),
            ['name' => 'notice', 'type' => 'group', 'fields' => [$text('title', ['required' => true])]],
            ['name' => 'items', 'type' => 'group', 'list' => true, 'fields' => [$text('title', ['required' => true])]],
        ];
        $misfits = array_merge(
            ...array_values(InputFields::misfits($fields, ['tone' => 'loud', 'tags' => [1], 'price' => 'x', 'ready' => 'yes', 'note' => 3, 'notice' => [], 'items' => [['title' => 'a'], ['title' => 'b'], ['link' => 'c']]])),
            ...array_values(InputFields::misfits($fields, ['order' => 1.5, 'notice' => 'x', 'items' => 'x'])),
        );
        $this->assertCount(11, $misfits);
        $problems = [
            InputFields::problems('order', false),
            InputFields::problems([$text('order'), $text('order')], false),
            InputFields::problems([$text('first name')], false),
            InputFields::problems([['name' => 'order']], false),
            InputFields::problems([['name' => 'order', 'type' => 'integer', 'one_of' => ['1']]], false),
            InputFields::problems([['name' => 'notice', 'type' => 'group', 'fields' => [['name' => 'inner', 'type' => 'group', 'fields' => [$text('title')]]]]], false),
            InputFields::problems(array_map(fn (int $at) => $text("f{$at}"), range(0, InputFields::MOST)), false),
            InputFields::problems([$text('tone', ['one_of' => array_map(fn (int $at) => "v{$at}", range(0, InputFields::MOST))])], false),
            InputFields::problems([$text('text')], true),
        ];

        $check = $this->between('**What a start is checked by.**', "\n\n", 'docs/reference/node-types.md');
        foreach ([...$misfits, ...array_merge(...$problems)] as $sentence) {
            $this->assertStringContainsString("`{$sentence}`", $check);
        }
    }

    // Fails without: the canvas page naming the node that calls a flow in other words than the palette.
    public function test_the_canvas_page_names_the_sub_flow_as_the_palette_does(): void
    {
        $this->assertStringContainsString("'Sub-flow'", file_get_contents(__DIR__.'/../../resources/dashboard/src/graph/builtIn.ts'));
        $adding = $this->between('*Adding a node.*', "\n- ", 'docs/guides/building-a-flow.md');
        $this->assertStringContainsString('"Code decides" (with "Sub-flow"', $adding);
    }

    // Fails without: the ninth kind of field in extending.md, the news example's list of groups, the canvas page's rows of the list, and the record's type sentence as Plexus::record() throws it
    public function test_the_pages_say_how_the_list_is_edited_and_what_the_news_example_takes(): void
    {
        $this->assertSame('fields', InputFields::form()[0]['kind']);
        $this->assertStringContainsString("'fields'", file_get_contents(__DIR__.'/../../resources/dashboard/src/formTypes.ts'));
        $extending = $this->page('docs/reference/extending.md');
        $this->assertStringContainsString('`toggle`, `json`, `schema`, `fields`, ', $extending);

        $news = json_decode(file_get_contents(__DIR__.'/../../examples/news.json'), true);
        $items = array_column(InputFields::of($news['version']['graph']), null, 'name')['items'];
        $this->assertSame(['group', true], [$items['type'], $items['list']]);
        $fixed = $this->between('**Fixed news in a case.**', "\n\n**", 'docs/reference/extending.md');
        $this->assertStringContainsString('`items`, a list of groups', $fixed);
        foreach ($items['fields'] as $field) {
            $this->assertStringContainsString(($field['required'] ?? false) ? "`{$field['name']}` (required)" : "`{$field['name']}`", $fixed);
        }

        $canvas = $this->page('docs/guides/building-a-flow.md');
        $code = file_get_contents(__DIR__.'/../../resources/dashboard/src/components/fields/FieldsField.vue')
            .file_get_contents(__DIR__.'/../../resources/dashboard/src/components/fields/StoredOnly.vue')
            .file_get_contents(__DIR__.'/../../resources/dashboard/src/components/fields/inputFields.ts');
        foreach ([
            'No field named. A run started in this dashboard is given a text, and nothing is checked.',
            'Text, required. It is always the first field here and cannot be changed or removed: a turn with no text is not run.',
            'Add a field',
            'The forms ask for the fields in this order.',
            'Rows cannot draw this setting as it is stored.',
            'Start with rows',
            'List of groups',
            'Group of fields',
        ] as $words) {
            $this->assertStringContainsString($words, $code);
            $this->assertStringContainsString("\"{$words}\"", $canvas);
        }

        try {
            $this->app->make(Plexus::class)->record('typed-orders', Order::class, ['id' => 'int']);
            $this->fail('A type that does not fit is taken.');
        } catch (\InvalidArgumentException $refused) {
            $this->assertStringContainsString('`'.$refused->getMessage().'`', $this->between('### Naming a record and an event', "\n### ", 'docs/guides/triggers.md'));
        }
    }

    // Fails without: the dashboard guide's forms of Run now, a time and a case's turn, their fills and lines, the 422 of Run now, and the two reads of what a trigger caught
    public function test_the_dashboard_guide_says_how_a_run_is_given_its_input_as_a_form(): void
    {
        $src = __DIR__.'/../../resources/dashboard/src/';
        $code = implode('', array_map(fn (string $file) => file_get_contents($src.$file), [
            'runInput.ts', 'runInputForm.ts', 'startFields.ts', 'schedules/write.ts', 'cases/page.ts', 'components/InputForm.vue', 'components/GivenControl.vue', 'components/FillFromStart.vue', 'components/fields/ValueRows.vue',
        ]));
        $guide = $this->page('docs/guides/dashboard.md');
        foreach ([
            "Sent as the run's text.",
            'Not given',
            'Left at "Not given", the run is not given it.',
            'Add a value',
            'No item. The run is given none.',
            'Fill it from a firing',
            'Fill it from an earlier run',
            "What this flow's trigger caught, newest first. The fields below take what it held.",
            "This flow's runs that kept what they were given, newest first. The fields below take what it was given.",
            "A case keeps what these fields hold, and goes with the flow's export. Change what should not be kept.",
        ] as $words) {
            $this->assertStringContainsString($words, $code, $words);
            $this->assertStringContainsString($words, $guide, $words);
        }

        $this->assertSame(1, preg_match("/before: 'Nothing says which fields the event ',\n  after: \"([^\"]+)\"/", $code, $nothing));
        $this->assertStringContainsString('`Nothing says which fields the event order-paid'.$nothing[1].'`', $guide);
        $this->assertSame(1, preg_match("/ALSO_GIVEN = \{ before: '([^']+)', box: '([^']+)', form: '([^']+)' \}/", $code, $also));
        $this->assertStringContainsString('`'.$also[1].'locale'.$also[2].'`', $guide);
        $this->assertStringContainsString('`'.$also[1].'locale'.$also[3].'`', $guide);
        $this->assertStringContainsString('`The fields are those version 3 names, the newest version of the flow.`', $guide);
        $this->assertStringContainsString('`The fields are those version ${version} names, the newest version of the flow.`', $code);
        $this->assertStringContainsString('` Version 2, the active one, runs this time now.`', $guide);
        $this->assertStringContainsString('`Version ${version}, the active one, runs this time now.`', $code);
        $this->assertStringContainsString('`Add an item to items`', $guide);
        $this->assertStringContainsString('Add an item to {{ field.name }}', $code);

        $press = $this->between('What stops a press, in the order it is asked', 'A refusal is said in an alert of the dialog', 'docs/guides/dashboard.md');
        $this->assertStringContainsString('`'.InputDoesNotFit::SENTENCE.'` (422, with `problems` by `input.` and the field\'s path', $press);
        $this->assertStringContainsString('Before all five', $press);

        foreach (['`GET api/flows/{slug}/starts`', '`GET api/flows/{slug}/event-fields/{name}`', '`'.StartsController::REFUSED.'`'] as $said) {
            $this->assertStringContainsString($said, $guide);
        }
        // The changelog says the link went; no other page names it.
        foreach (array_diff($this->documentationFiles(), ['CHANGELOG.md']) as $file) {
            $this->assertStringNotContainsString('Give a JSON object instead', $this->page($file), $file);
            $this->assertStringNotContainsString('This is not a JSON object.', $this->page($file), $file);
        }
    }

    // Fails without: the dashboard guide's read of what a flow returns, and that the newest version speaks in it
    public function test_the_dashboard_guide_names_the_read_of_what_a_flow_returns(): void
    {
        $guide = $this->page('docs/guides/dashboard.md');

        $this->assertStringContainsString('`GET api/flows/{slug}/returns`', $guide);
        $this->assertStringContainsString('read from the graph of its newest version, whichever version is active', $guide);
    }

    // Fails without: the dashboard guide's warning of a time's save, fault of a case's save and note of the activation dialog, each as its source writes it
    public function test_the_dashboard_guide_quotes_the_saves_and_the_activation_on_an_input_that_does_not_fit(): void
    {
        $root = __DIR__.'/../../src/Dashboard/';
        // Each sentence as its source's fixed pieces, with the guide's example values between them.
        $sentences = [
            'ScheduleWriting.php' => ['Version ', '2', ', which runs now, does not take this: ', 'order is required', ". This time's runs are refused until version ", '3', ' is activated.'],
            'CaseWriting.php' => ['', 'answering-2', ': turn ', '1', ' does not fit the input of version ', '3', ': ', 'order is required', ''],
            'Resources/VersionResource.php' => ['The time ', 'morning', ' gives an input that version ', '3', ' does not take: ', 'order is required', '. Its runs are refused until the time is changed.'],
        ];
        $guide = $this->page('docs/guides/dashboard.md');

        foreach ($sentences as $file => $pieces) {
            $source = file_get_contents($root.$file);
            foreach ($pieces as $at => $piece) {
                if ($at % 2 === 0 && $piece !== '') {
                    $this->assertStringContainsString($piece, $source, $file);
                }
            }
            $this->assertStringContainsString('`'.implode('', $pieces).'`', $guide, $file);
        }
    }

    // Fails without: the changelog's lines on what a flow takes, the forms that ask for it, the reads, and the upgrade note on the check, the exception and Plexus::record()
    public function test_the_changelog_says_what_a_flow_takes_and_what_an_update_meets(): void
    {
        try {
            $this->app->make(Plexus::class)->record('keyed', Order::class, ['a' => 'id']);
            $this->fail('A map of a name to a name is taken.');
        } catch (\InvalidArgumentException $refused) {
            $this->assertStringEndsWith('"id" for a.', $refused->getMessage());
        }

        // From the first version's heading, so the part holds when a release names it.
        $parts = preg_split('/(?=\n### )/', $this->between("\n## [0.5.3]", "\n## [0.5.2]", 'CHANGELOG.md'));
        $part = fn (string $heading) => implode('', preg_grep('/\A'.preg_quote($heading, '/').'/', $parts));
        $said = [
            "\n## [" => [
                'There is no migration.', '`php artisan plexus:install`', '`php artisan queue:restart`', '`php artisan route:cache`',
                'refuses a start that does not fit', '`'.class_basename(InputDoesNotFit::class).'`', 'catches exceptions by name',
                '`Plexus::record()`', "`['a' => 'id']`", 'as types where it read them as names',
            ],
            "\n### Added\n" => [
                '`input`', '`trigger.manual`', 'a list of groups', '`'.RunFailure::INPUT.'`', '422', '"Fill it from an earlier run"', '"Fill it from a firing"',
                '`holds`', '`GET api/flows/{slug}/starts`', '`GET api/flows/{slug}/event-fields/{name}`', '`fields`', '(docs/reference/node-types.md#triggermanual)',
                TurnsDoNotFit::sentence(2, 3),
            ],
            "\n### Changed\n" => ['without a `text`', '"Give a JSON object instead"'],
        ];
        foreach ($said as $heading => $words) {
            foreach ($words as $one) {
                $this->assertStringContainsString($one, $part($heading), $one);
            }
        }
    }

    // Fails without: the three sentences of what is gone, as Pieces writes them, on the canvas's page, the node types page and as an import's notes
    public function test_the_pages_quote_the_sentences_of_what_is_gone_as_pieces_writes_them(): void
    {
        $registry = $this->app->make(Registry::class);
        $registry->record('order', 'App\\Models\\Order', ['id' => 'integer', 'status']);
        $graph = ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.record', 'config' => ['record' => 'order', 'on' => ['created']]],
            ['id' => 'sort', 'type' => 'agent', 'config' => ['instructions' => 'Sort it.']],
            ['id' => 'look', 'type' => 'tool', 'config' => ['tool' => 'lookup', 'arguments' => ['q' => '{{ input.fields.status }}', 'limit' => '3']]],
            ['id' => 'reply', 'type' => 'output', 'config' => ['text' => '{{ nodes.sort.txt }} {{ input.fields.colour }}']],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'sort'],
            ['from' => 'sort', 'port' => 'out', 'to' => 'look'],
            ['from' => 'look', 'port' => 'out', 'to' => 'reply'],
        ]];
        $gone = (new Pieces($registry, fn (string $tool) => [['name' => 'q', 'description' => null]]))->of($graph)['gone'];
        $this->assertSame([1, 2], [count($gone['look']), count($gone['reply'])]);

        $canvas = $this->page('docs/guides/building-a-flow.md');
        $types = $this->between('## What a node gives', "\n## ", 'docs/reference/node-types.md');
        $file = $this->page('docs/reference/flow-file.md');
        foreach ($gone as $id => $sentences) {
            foreach ($sentences as $sentence) {
                $this->assertStringContainsString("\"{$sentence}\"", $canvas, $sentence);
                $this->assertStringContainsString("`{$sentence}`", $types, $sentence);
                $this->assertStringContainsString("`Note: {$id} {$sentence}.`", $file, $sentence);
            }
        }

        // A run renders every argument of a tool node and hands it to the tool, a named one or not.
        $this->assertStringContainsString('->handle(new Request($arguments))', file_get_contents(__DIR__.'/../../src/Nodes/ToolNode.php'));
        $this->assertStringContainsString('A tool\'s argument that the tool does not name is still rendered and handed to the tool with the others.', $file);
        $this->assertStringNotContainsString('A run reads such a setting as nothing.', $file);
    }

    // Fails without: the node types page's table of what each type gives with no settings, row by row as gives() answers it
    public function test_the_node_types_page_says_what_each_type_gives_with_no_settings(): void
    {
        $registry = $this->app->make(Registry::class);
        preg_match_all('/^\| `([a-z.]+)` \| ([^|]+) \| ([^|]+) \|$/m', $this->between('## What a node gives', "\n## ", 'docs/reference/node-types.md'), $rows, PREG_SET_ORDER);

        $listed = array_column($rows, 1);
        $registered = $registry->types();
        sort($listed);
        sort($registered);
        $this->assertSame($registered, $listed);

        foreach ($rows as [, $type, $given]) {
            $gives = $registry->nodeType($type)->gives([]);
            $words = match (true) {
                $gives === null => 'not said',
                $gives === [] => 'nothing',
                default => implode(', ', array_map(fn (array $row) => "`{$row['path']}` (".(isset($row['list']) ? 'list of ' : '')."{$row['type']})", $gives)),
            };
            $this->assertSame($words, trim($given), $type);
        }
    }

    // Fails without: the section on the step Transform, with its kinds of value, its actions and every sentence problems() says of a config
    public function test_the_node_types_page_says_how_a_transform_config_is_written_and_refused(): void
    {
        $node = $this->app->make(Registry::class)->nodeType(TransformNode::TYPE);
        $section = $this->between("\n### `transform`\n", "\n### ", 'docs/reference/node-types.md');

        foreach ([Entry::PATH, Entry::VALUE, TransformNode::TAKE, TransformNode::FIRST, TransformNode::JOIN, TransformNode::COUNT] as $key) {
            $this->assertStringContainsString("`{\"{$key}\": ", $section, $key);
        }

        $path = [Entry::PATH => 'input.stories'];
        $count = [[TransformNode::COUNT => true]];
        $problems = [...$node->problems(['values' => 'titles']), ...$node->problems(['values' => [
            ['name' => 'my title', 'from' => 'a'],
            ['name' => 'titles', 'from' => 'a'],
            ['name' => 'titles', 'from' => 'b'],
            ['name' => 'error', 'from' => 'a'],
            ['name' => 'day', 'from' => 5],
            ['name' => 'tags', 'from' => [Entry::VALUE => ['a']]],
            ['name' => 'headline', 'from' => 'a', 'then' => $count],
            ['name' => 'first', 'from' => $path, 'then' => [[TransformNode::FIRST => 0]]],
            ['name' => 'after', 'from' => $path, 'then' => [...$count, [TransformNode::FIRST => 1]]],
            ['name' => 'language', 'from' => [Entry::PATH => '']],
        ]])];
        $this->assertCount(10, $problems);
        foreach ($problems as $problem) {
            $this->assertStringContainsString("- `{$problem}`", $section);
        }
    }

    // Fails without: the section saying a value not there is left out, that no list fails the step with this sentence, and what comes of a step that gives nothing
    public function test_the_node_types_page_says_what_a_transform_step_does_in_a_run(): void
    {
        $plexus = $this->app->make(Plexus::class);
        $values = [
            ['name' => 'titles', 'from' => [Entry::PATH => 'input.stories'], 'then' => [[TransformNode::TAKE => 'title']]],
            ['name' => 'gone', 'from' => [Entry::PATH => 'input.gone']],
        ];
        $plexus->import(['plexus' => 1, 'flow' => ['slug' => 'shaping', 'name' => 'Shaping'], 'version' => ['graph' => ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'first', 'type' => TransformNode::TYPE, 'config' => ['values' => [['name' => 'kept', 'from' => 'kept']]]],
            ['id' => 'shape', 'type' => TransformNode::TYPE, 'config' => ['values' => $values]],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => '{{ last.kept }}{{ last.titles }}']],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'first'],
            ['from' => 'first', 'port' => 'out', 'to' => 'shape'],
            ['from' => 'shape', 'port' => 'out', 'to' => 'end'],
        ]]]])->activate();
        $shaped = fn (array $input) => $plexus->run('shaping', $input);

        $item = $shaped(['stories' => [['title' => 'Ferry'], 'no group', ['url' => 'x']]]);
        $this->assertSame(['titles' => ['Ferry']], $item->steps()->where('node_id', 'shape')->sole()->output);
        $this->assertSame('kept', $shaped([])->output['text']);
        $this->assertSame(['titles' => [['title' => 'Ferry']]], $shaped(['stories' => [['title' => 'Ferry']]])->steps()->where('node_id', 'shape')->sole()->input);
        $this->assertStringContainsString('a `transform` node, under the name of each value that reads the run', $this->page('docs/reference/run-records.md'));
        $failed = $shaped(['stories' => 'Ferry'])->steps()->where('node_id', 'shape')->sole()->error;

        $section = $this->between("\n### `transform`\n", "\n### ", 'docs/reference/node-types.md');
        $this->assertStringContainsString("`{$failed}`", $section);
        $this->assertStringContainsString('left out of what the step gives', $section);
        $this->assertStringContainsString('left out of the list', $section);
        $this->assertStringContainsString('gives nothing, and `last` stays what the step before gave', $section);
    }

    // Fails without: the page saying that a list of groups may say `fields`, and the two sentences the check says of a value's actions
    public function test_the_node_types_page_says_how_a_transform_value_is_typed_and_checked(): void
    {
        $pieces = new Pieces($this->app->make(Registry::class));
        $story = ['type' => 'object', 'properties' => ['title' => ['type' => 'string'], 'tags' => ['type' => 'array', 'items' => ['type' => 'string']]]];
        $said = $pieces->of(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'pick_news', 'type' => 'agent', 'config' => ['instructions' => 'Pick.', 'output' => ['type' => 'object', 'properties' => [
                'stories' => ['type' => 'array', 'items' => $story],
            ]]]],
            ['id' => 'shape', 'type' => TransformNode::TYPE, 'config' => ['values' => [
                ['name' => 'titles', 'from' => [Entry::PATH => 'nodes.pick_news.structured.stories'], 'then' => [[TransformNode::TAKE => 'heading']]],
                ['name' => 'count', 'from' => [Entry::PATH => 'nodes.pick_news.text'], 'then' => [[TransformNode::COUNT => true]]],
                ['name' => 'tags', 'from' => [Entry::PATH => 'nodes.pick_news.structured.stories'], 'then' => [[TransformNode::TAKE => 'tags']]],
            ]]],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'pick_news'], ['from' => 'pick_news', 'port' => 'out', 'to' => 'shape']]]);
        $this->assertArrayHasKey('fields', array_column($said['gives']['pick_news'], null, 'path')['structured.stories']);

        $page = $this->page('docs/reference/node-types.md');
        $this->assertCount(3, $said['gone']['shape']);
        $this->assertStringContainsString('A field that is a list, or stands under one, cannot be taken', $page);
        foreach (array_slice($said['gone']['shape'], 0, 2) as $sentence) {
            $this->assertStringContainsString("`{$sentence}`", $page);
        }
        $given = $this->between("\n## What a node gives\n", "\n**Known, not said and gone.**", 'docs/reference/node-types.md');
        $this->assertStringContainsString('may also hold `fields`', $given);
        $this->assertStringNotContainsString('and its fields are not listed', $given);
    }

    // Fails without: extending.md naming `fields` in the shape of a row of gives(), which is kept on a list of groups alone
    public function test_the_extending_page_says_a_row_of_a_transforms_list_may_hold_fields(): void
    {
        $node = new class extends Node
        {
            public function type(): string
            {
                return 'feed';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out');
            }

            public function gives(array $config): ?array
            {
                $fields = [['path' => 'title', 'type' => 'string']];

                return [
                    ['path' => 'stories', 'type' => 'group', 'list' => true, 'fields' => $fields],
                    ['path' => 'tags', 'type' => 'string', 'list' => true, 'fields' => $fields],
                    ['path' => 'odd', 'type' => 'group', 'list' => true, 'fields' => 'title'],
                ];
            }
        };
        $this->assertSame(['stories'], array_column(array_filter(Pieces::given($node, []), fn (array $row) => isset($row['fields'])), 'path'));

        $part = $this->between('A type that extends `Node` may also override `gives(', '<!-- sample: node-gives -->', 'docs/reference/extending.md');
        $this->assertStringContainsString('A row of a list of groups may also have `fields`', $part);
        $this->assertStringContainsString('is left out', $part);
    }

    // Fails without: the flow file page's sample of a Transform's config, one that the step takes and that reads its values from the run
    public function test_the_flow_file_page_shows_a_transform_config(): void
    {
        $part = $this->between('**A step that shapes values.**', "\n**", 'docs/reference/flow-file.md');
        $this->assertSame(1, preg_match('/^```json\n(.*?)\n```$/ms', $part, $sample));
        $node = json_decode($sample[1], true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(TransformNode::TYPE, $node['type']);
        $this->assertSame([], $this->app->make(Registry::class)->nodeType($node['type'])->problems($node['config']));
        $this->assertNotSame([], array_column($node['config']['values'], 'then'));
    }

    // Fails without: the canvas's page saying when to shape values and where a list comes from, with an example whose paths and fields the check finds, and the palette, the rename and the texts with values naming the step
    public function test_the_canvas_page_says_when_a_transform_step_is_used_with_an_example(): void
    {
        $part = $this->between("\n## Shaping values for the next step\n", "\n## ", 'docs/guides/building-a-flow.md');
        $this->assertStringContainsString('A tool gives one text', $part);
        $this->assertStringContainsString("a model's structured answer, the run's input, a called flow or a step type of your application", $part);

        preg_match_all('/^```json\n(.*?)\n```$/ms', $part, $samples);
        $this->assertCount(1, $samples[1]);
        $nodes = json_decode("[{$samples[1][0]}]", true, flags: JSON_THROW_ON_ERROR);
        [$pick, $shape] = $nodes;
        $said = (new Pieces($this->app->make(Registry::class)))->of(['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ...$nodes], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => $pick['id']],
            ['from' => $pick['id'], 'port' => 'out', 'to' => $shape['id']],
        ]]);
        $this->assertSame([], $said['gone']);
        $this->assertSame([], $this->app->make(Registry::class)->nodeType(TransformNode::TYPE)->problems($shape['config']));
        $given = array_column($said['gives'][$shape['id']], 'type', 'path');
        $this->assertSame(['titles' => 'string', 'count' => 'integer', 'headline' => 'string', 'language' => 'string'], $given);

        $this->assertStringContainsString('"Sub-flow", which calls another flow, and "Transform"', $this->between('*Adding a node.*', "\n- ", 'docs/guides/building-a-flow.md'));
        $this->assertStringContainsString("a `transform` node's values", $this->between('*What a rename changes.*', "\n- ", 'docs/guides/building-a-flow.md'));
        $this->assertStringContainsString('the step that shapes values', $this->page('docs/README.md'));
        $this->assertStringContainsString('each "A text" value of a "Transform"', $this->between('**A value of the run.**', "\n\n", 'docs/guides/building-a-flow.md'));
    }

    // Fails without: the dashboard's page on a Transform's form, each word the dashboard's own, and the fields of a list in what a flow returns
    public function test_the_dashboard_page_says_how_a_transform_step_is_filled_in(): void
    {
        $src = __DIR__.'/../../resources/dashboard/src/';
        $code = implode('', array_map(fn (string $file) => file_get_contents($src.$file), [
            'components/fields/ShapedField.vue', 'components/fields/ShapedActions.vue', 'components/fields/ShapedGives.vue',
            'components/fields/shapedKinds.ts', 'values/shaped.ts', 'values/cases.ts', 'components/fields/NamedRows.vue',
        ]));
        $part = $this->between("**A Transform's form.**", "\n\n", 'docs/guides/dashboard.md');
        foreach ([
            'Add a value', 'A value from an earlier step', 'A text', 'A fixed value', 'Text', 'Number', 'Yes or no', 'Then', 'Add an action',
            'Take one field of each item', 'Keep the first', 'Join into one text', 'Count the items', 'With', 'a new line', 'a comma', 'a space',
            'a text of your own', 'The items of this list have no known fields, so a field cannot be chosen.',
        ] as $words) {
            $this->assertStringContainsString($words, $code, $words);
            $this->assertMatchesRegularExpression('/["`]'.preg_quote($words, '/').'["`]/', $part, $words);
        }

        $story = [['name' => 'title', 'type' => 'string']];
        $returns = $this->app->make(Returns::class)->of(['nodes' => [['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [
            ['name' => 'stories', 'type' => 'group', 'list' => true, 'fields' => $story],
        ]]]]]);
        $this->assertArrayHasKey('fields', $returns['rows'][0]);
        $this->assertStringContainsString('also `fields`, the rows of one item', $this->between('**What a flow returns.**', "\n\n", 'docs/guides/dashboard.md'));
    }

    // Fails without: the dashboard's page on a For each step's form and on a run that passed a loop, in the words of both
    public function test_the_dashboard_page_says_how_a_loop_is_filled_in_and_how_its_run_is_read(): void
    {
        $page = 'docs/guides/dashboard.md';
        $form = $this->between("**A For each step's form.**", "\n\n", $page);
        foreach ($this->app->make(Registry::class)->nodeType(ForEachNode::TYPE)->form() as $field) {
            foreach ([$field['label'], ...array_values($field['options'] ?? [])] as $words) {
                $this->assertStringContainsString("\"{$words}\"", $form);
            }
            $this->assertStringContainsString("`{$field['help']}`", $form);
        }

        $run = $this->between('**A run that passed a loop.**', "\n**", $page);
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/runs/items.ts');
        foreach (['skipped: ', ' skipped it.', ' skipped them.'] as $words) {
            $this->assertStringContainsString("'{$words}", $source);
            $this->assertStringContainsString($words, $run);
        }
        foreach (['item', 'skipped', 'loops', 'go_on'] as $key) {
            $this->assertStringContainsString("`{$key}`", $run);
        }
    }

    // Fails without: the page on background runs saying what the mail of a run that a step ended in a loop says
    public function test_the_page_on_background_runs_quotes_the_mail_of_a_run_ended_in_a_loop(): void
    {
        $this->assertStringContainsString(
            '`'.FailedMail::lead('give_up', true, null, ' at item 7 of 12 of the loop each_item').'`',
            $this->between('**What the mails hold.**', "\n\n", 'docs/guides/background-runs.md'),
        );
    }

    // Fails without: the upgrade note keeping neither name for later, and saying what a host's own type of either name meets
    public function test_the_installation_page_says_transform_and_foreach_are_steps_of_plexus(): void
    {
        foreach ([new class extends TransformNode {}, new class extends ForEachNode {}] as $own) {
            $this->app->make(Plexus::class)->node($own);
            $this->assertSame($own, $this->app->make(Registry::class)->nodeType($own->type()));
        }

        $names = $this->between('**Names that are taken.**', "\n**How to find", 'docs/reference/installation.md');
        $this->assertStringContainsString("A type registered as `transform` goes on running in place of Plexus's \"Transform\"", $names);
        $this->assertStringContainsString("One registered as `foreach` does so in place of Plexus's \"For each\"", $names);
        $this->assertStringNotContainsString('kept for', $names);
    }

    // Fails without: the changelog's entry on the step Transform, what to run, the taken name and the key `fields`
    public function test_the_changelog_says_what_the_transform_step_adds_and_what_a_host_meets(): void
    {
        // The whole page, since a release moves the lines from Unreleased under its own heading.
        $changelog = $this->page('CHANGELOG.md');
        foreach ([
            '`'.TransformNode::TYPE.'`',
            '`fields`',
            '`shaped`',
            '(docs/reference/node-types.md#transform)',
        ] as $words) {
            $this->assertStringContainsString($words, $changelog, $words);
        }
    }

    // Fails without: the changelog's entry on the step For each, the taken name, the new keys and where to read on going back
    public function test_the_changelog_says_what_the_for_each_step_adds_and_what_a_host_meets(): void
    {
        // The whole page, since a release moves the lines from Unreleased under its own heading.
        $changelog = $this->page('CHANGELOG.md');
        foreach ([
            '`'.ForEachNode::TYPE.'` is now one of',
            'The steps of a loop do not count in `max_steps`.',
            '`$at_item`',
            '`loops`',
            '`skipped`',
            '(docs/reference/node-types.md#foreach)',
            '(docs/reference/installation.md#going-back-to-064)',
        ] as $words) {
            $this->assertStringContainsString($words, $changelog, $words);
        }
    }

    /**
     * A graph that starts by hand, with these nodes and these edges as `from port to`.
     *
     * @param  array<string, array{string, array<string, mixed>}>  $nodes  each its type and its config, by its id
     * @param  list<string>  $edges
     */
    private function drawn(array $nodes, array $edges): array
    {
        $held = [['id' => 'start', 'type' => 'trigger.manual']];
        foreach ($nodes as $id => [$type, $config]) {
            $held[] = ['id' => $id, 'type' => $type, 'config' => $config];
        }

        return ['schema' => 1, 'nodes' => $held, 'edges' => array_map(
            fn (string $edge) => array_combine(['from', 'port', 'to'], explode(' ', $edge)),
            $edges,
        )];
    }

    // Fails without: the section on For each with every sentence said of its settings and of a loop that cannot be played
    public function test_the_node_types_page_says_how_a_loop_is_written_and_refused(): void
    {
        $section = $this->between("\n### `foreach`\n", "\n### ", 'docs/reference/node-types.md');
        $wrong = ['list' => 5, 'at_most' => 0, 'gives' => 5, 'item_fails' => 'end'];
        $node = $this->app->make(Registry::class)->nodeType(ForEachNode::TYPE);
        $problems = [...$node->problems([]), ...$node->problems($wrong)];
        $this->assertCount(5, $problems);

        $loop = [ForEachNode::TYPE, ['list' => 'input.stories']];
        $sort = ['condition', ['cases' => [['port' => 'long', 'path' => 'input.long', 'exists' => true]]]];
        $wait = ['delay', ['for' => '1 minute']];
        $end = ['output', ['text' => 'Done']];
        $graphs = [
            $this->drawn(['each_story' => $loop], ['start out each_story']),
            $this->drawn(
                ['each_story' => $loop, 'wait' => $wait],
                ['start out each_story', 'each_story each wait'],
            ),
            $this->drawn(
                ['sort' => $sort, 'each_story' => $loop, 'inner' => $loop, 'wait' => $wait, 'end' => $end],
                [
                    'start out each_story', 'each_story each sort', 'sort long each_story', 'sort else inner',
                    'inner each wait', 'wait out inner', 'inner done end',
                ],
            ),
            $this->drawn(
                ['sort' => $sort, 'each_story' => $loop, 'wait' => $wait],
                ['start out sort', 'sort long each_story', 'sort else wait', 'each_story each wait', 'wait out each_story'],
            ),
        ];
        $said = array_merge(...array_map(
            fn (array $graph) => Arr::flatten(Graph::check($graph, $this->app->make(Registry::class))['nodes']),
            $graphs,
        ));
        $ofLoops = array_unique(preg_grep('/\bloop\b|the port each/', $said));
        $this->assertCount(6, $ofLoops, implode("\n", $said));

        foreach ([...$problems, ...$ofLoops] as $sentence) {
            $this->assertStringContainsString("- `{$sentence}`", $section);
        }
    }

    // Fails without: the section saying with what error a list that is too long, or is no list, fails the step
    public function test_the_node_types_page_says_with_what_a_loop_fails(): void
    {
        $plexus = $this->app->make(Plexus::class);
        $plexus->import(['plexus' => 1, 'flow' => ['slug' => 'looping', 'name' => 'Looping'], 'version' => [
            'graph' => $this->drawn([
                'each_story' => [ForEachNode::TYPE, ['list' => 'input.stories']],
                'wait' => ['delay', ['for' => '1 minute']],
                'end' => ['output', ['text' => 'Done']],
            ], [
                'start out each_story', 'each_story each wait', 'wait out each_story', 'each_story done end',
            ]),
        ]])->activate();

        $section = $this->between("\n### `foreach`\n", "\n### ", 'docs/reference/node-types.md');
        foreach ([range(1, 25), 'Ferry'] as $stories) {
            $this->assertStringContainsString("`{$plexus->run('looping', ['stories' => $stories])->error}`", $section);
        }
    }

    // Fails without: the paragraph on a loop's values with every sentence the check says of a path on the wrong side of it
    public function test_the_node_types_page_says_which_side_of_a_loop_reads_what(): void
    {
        $output = ['type' => 'object', 'properties' => ['stories' => ['type' => 'array', 'items' => [
            'type' => 'object', 'properties' => ['title' => ['type' => 'string']],
        ]]]];
        $said = fn (array $config, string $inside, string $after) => (new Pieces($this->app->make(Registry::class)))->of(
            $this->drawn([
                'pick_news' => ['agent', ['instructions' => 'Pick.', 'output' => $output]],
                'each_story' => [ForEachNode::TYPE, $config],
                'summarize' => ['agent', ['instructions' => 'Sum up.', 'prompt' => $inside]],
                'end' => ['output', ['text' => $after]],
            ], [
                'start out pick_news', 'pick_news out each_story', 'each_story each summarize',
                'summarize out each_story', 'each_story done end',
            ]),
        )['gone'];
        $stories = 'nodes.pick_news.structured.stories';
        $text = 'nodes.pick_news.text';

        $right = ['list' => $stories, 'gives' => 'nodes.summarize.text'];
        $title = '{{ nodes.each_story.item.title }}';
        $this->assertSame([], $said($right, $title, '{{ nodes.each_story.results }}'));
        $sentences = array_merge(...array_values([
            ...$said($right, '{{ nodes.each_story.results }}', $title),
            'text' => $said(['list' => $text, 'gives' => $text], $title, '')['each_story'],
            'own' => $said(['list' => 'nodes.summarize.text'], $title, '')['each_story'],
        ]));
        $this->assertCount(5, $sentences);

        $part = $this->between('**The values of a loop.**', "\n\n**What is refused.**", 'docs/reference/node-types.md');
        foreach ($sentences as $sentence) {
            $this->assertStringContainsString("- `{$sentence}`", $part);
        }
    }

    /**
     * The one JSON sample of a part of a page, a loop with its steps, put behind a step that gives a list of stories and
     * before an output; each loop's values must be found by the check.
     *
     * @return array<string, array{type: string, config: array<string, mixed>}> its nodes by their ids
     */
    private function loopShownIn(string $part): array
    {
        $this->assertSame(1, preg_match_all('/^```json\n(.*?)\n```$/ms', $part, $samples));
        $sample = json_decode($samples[1][0], true, flags: JSON_THROW_ON_ERROR);
        $nodes = array_column($sample['nodes'], null, 'id');
        $stories = ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]];
        $graph = $this->drawn([
            'pick_news' => ['agent', [
                'instructions' => 'Pick.', 'output' => ['type' => 'object', 'properties' => ['stories' => $stories]],
            ]],
            'digest' => ['output', ['text' => '{{ nodes.each_story.results }}']],
        ], ['start out pick_news']);
        $graph['nodes'] = [...$graph['nodes'], ...$sample['nodes']];
        $graph['edges'] = [...$graph['edges'], ...$sample['edges']];

        $registry = $this->app->make(Registry::class);
        $this->assertSame(['nodes' => [], 'graph' => []], Graph::check($graph, $registry));
        $this->assertSame([], (new Pieces($registry))->of($graph)['gone']);

        return $nodes;
    }

    // Fails without: the flow file page's sample of a loop, whose edges come back to it and whose paths the check finds
    public function test_the_flow_file_page_shows_a_loop(): void
    {
        $nodes = $this->loopShownIn($this->between('**A step that repeats steps.**', "\n**", 'docs/reference/flow-file.md'));

        $this->assertSame(['list', 'at_most', 'gives', 'item_fails'], array_keys($nodes['each_story']['config']));
    }

    // Fails without: the canvas's page on a loop, its sample, and the step named in the palette and the rename
    public function test_the_canvas_page_says_when_a_loop_is_used_with_an_example(): void
    {
        $page = 'docs/guides/building-a-flow.md';
        $nodes = $this->loopShownIn($this->between("\n## Repeating steps for each item of a list\n", "\n## ", $page));

        $this->assertSame(ForEachNode::TYPE, $nodes['each_story']['type']);
        $this->assertStringContainsString('"For each", which', $this->between('*Adding a node.*', "\n- ", $page));
        $this->assertStringContainsString(
            "a `foreach` node's `list` and `gives`",
            $this->between('*What a rename changes.*', "\n- ", $page),
        );
        $this->assertStringContainsString('the step that repeats steps', $this->page('docs/README.md'));
    }

    // Fails without: the section on the node that calls a flow, its problems and its example as the node has them
    public function test_the_section_on_a_sub_flow_says_what_the_node_asks_and_gives(): void
    {
        $node = $this->app->make(Registry::class)->nodeType('subflow');
        $section = $this->between("\n### `subflow`\n", "\n### ", 'docs/reference/node-types.md');

        $problems = [
            ...$node->problems(['input' => 'order']),
            ...$node->problems(['flow' => 'customer-note', 'input' => ['notice' => ['fields' => ['title' => 7]]]]),
        ];
        $this->assertCount(3, $problems);
        foreach ($problems as $problem) {
            $this->assertStringContainsString("- `{$problem}`", $section);
        }

        $this->assertSame(1, preg_match('/^```json\n(.*?)\n```$/ms', $section, $example));
        $config = json_decode($example[1], true, flags: JSON_THROW_ON_ERROR)['config'];
        $this->assertSame([], $node->problems($config));
        $forms = array_map(fn (string|array $entry) => is_string($entry) ? 'text' : array_key_first($entry), array_values($config['input']));
        $this->assertSame(['text', 'path', 'value', 'fields'], $forms);

        preg_match_all('/^\| `(out|failed|refused)` \| [^|]+ \| `(\{.+\})` \|$/m', $section, $ports);
        $this->assertSame($node->ports([]), $ports[1]);
        $outputs = array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), $ports[2]);
        $this->assertSame([['run', 'output'], ['run', 'failure', 'error'], ['run', 'failure', 'error']], array_map(array_keys(...), $outputs));

        $this->assertStringContainsString('is pinned when a version of this flow is drafted', $section);
        $this->assertStringContainsString('no version of this flow that pins the old one can be evaluated, and none but the active one can be activated', $section);
        $this->assertStringContainsString('`given`', $this->page('docs/reference/extending.md'));
    }

    // Fails without: the section's list of what a draft refuses of a sub-flow, in the words the code says them
    public function test_the_section_on_a_sub_flow_quotes_what_a_draft_is_refused_for(): void
    {
        $section = $this->between("\n### `subflow`\n", "\n### ", 'docs/reference/node-types.md');
        $plexus = $this->app->make(Plexus::class);
        $said = function (string $of = 'paid-order-thanks', string $trigger = 'trigger.manual'): array {
            $nodes = [['id' => 'start', 'type' => $trigger], ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note', 'input' => ['notice' => ['fields' => ['lang' => 'en']]]]]];

            return Version::subflowProblems($nodes, new Flow(['slug' => $of]))['note'];
        };
        $title = ['name' => 'title', 'type' => 'string', 'required' => true];
        $graph = ['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.manual', 'config' => ['input' => [['name' => 'notice', 'type' => 'group', 'fields' => [$title]]]]]], 'edges' => []];

        $this->app->instance(Listener::MIGRATED, false);
        $sentences = $said();
        $this->app->instance(Listener::MIGRATED, true);
        array_push($sentences, ...$said('customer-note'), ...$said());
        $version = $plexus->import(['plexus' => 1, 'flow' => ['slug' => 'customer-note', 'name' => 'Customer note'], 'version' => ['graph' => $graph]]);
        array_push($sentences, ...$said());
        $version->activate();
        $needs = $said();
        $delay = ['type' => 'delay', 'config' => ['for' => '2 hours']];
        $later = $plexus->import(['plexus' => 1, 'flow' => ['slug' => 'later', 'name' => 'Later'], 'version' => ['graph' => ['nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'wait'] + $delay], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'wait']]] + $graph]]);
        // The version as it would stand with another node: a type that is not here, one that waits, a call of one that waits.
        foreach ([['type' => 'not-here'], $delay, ['type' => 'subflow', 'config' => ['flow' => 'later']]] as $node) {
            DB::table('plexus_versions')->where('id', $version->getKey())->update([
                'graph' => json_encode(['nodes' => [...$graph['nodes'], ['id' => 'next'] + $node], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'next']]] + $graph),
                'host' => json_encode(['flow:later' => $later->hash]),
            ]);
            // The row was written past the models, which are remembered as they were.
            $this->app->forgetScopedInstances();
            array_push($sentences, ...$said(trigger: 'trigger.chat'));
        }
        array_push($sentences, ...$needs);

        preg_match_all('/^- `([^`]+)`: /m', explode("\nA draft is refused", $section, 2)[1], $listed);
        $this->assertSame($sentences, $listed[1]);
        $this->assertStringContainsString('`reads nodes.note.output.text, and note gives no output.text`', $section);
    }

    // Fails without: the page's sentence on the text of a chat flow
    public function test_the_section_on_a_sub_flow_says_that_a_chat_flow_with_fields_needs_a_text(): void
    {
        $graph = ['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.chat', 'config' => ['input' => [['name' => 'order', 'type' => 'integer']]]]], 'edges' => []];
        $this->app->make(Plexus::class)->import(['plexus' => 1, 'flow' => ['slug' => 'customer-note', 'name' => 'Customer note'], 'version' => ['graph' => $graph]])->activate();
        $nodes = [['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']]];

        $this->assertSame(['note' => ['the input of customer-note needs text']], Version::subflowProblems($nodes, null));
        $this->assertStringContainsString('A chat flow whose trigger names fields needs an entry for `text` too.', $this->between("\n### `subflow`\n", "\n### ", 'docs/reference/node-types.md'));
    }

    // Fails without: the guides quoting what the gate says of a called version that calls a model, and of one that cannot be read
    public function test_the_guides_speak_of_the_versions_a_version_calls(): void
    {
        $plexus = $this->app->make(Plexus::class);
        $graph = fn (array $node) => ['schema' => 1, 'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'next'] + $node], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'next']]];
        $draft = fn (string $slug, string $name, array $node) => $plexus->import(['plexus' => 1, 'flow' => ['slug' => $slug, 'name' => $name], 'version' => ['graph' => $graph($node)]]);
        $called = $draft('customer-note', 'Customer note', ['type' => 'agent', 'config' => ['instructions' => 'Write.', 'prompt' => 'Go.']]);
        $called->update(['state' => 'passed', 'passed_at' => now()]);
        $called->activate();
        $caller = $draft('paid-order-thanks', 'Paid order thanks', ['type' => 'subflow', 'config' => ['flow' => 'customer-note']]);

        $said = [$caller->whyNotActivatableAsStored()];
        Version::whereKey($called->getKey())->toBase()->update(['graph' => json_encode($graph(['type' => 'gone']))]);
        $this->app->forgetScopedInstances();
        $said[] = $caller->whyNotActivatableAsStored();

        $beside = $this->between('**Activating a version.**', 'On the canvas, while an edit is not saved', 'docs/guides/dashboard.md');
        foreach ($said as $sentence) {
            $this->assertNotNull($sentence);
            $this->assertStringContainsString("\"{$sentence}\"", $this->between('A version whose graph calls a model', "\n### The case set", 'docs/guides/evaluating.md'));
            $this->assertStringContainsString("\"{$sentence}\"", $beside);
        }
        $this->assertStringContainsString('"'.Listener::NOT_MIGRATED.'"', $beside);
        $this->assertStringContainsString('"This application cannot run this version."', $beside);
        $this->assertStringContainsString('when the version calls a model, itself or through a version it calls, ` It calls a model, and the call is paid for.`', $this->page('docs/guides/dashboard.md'));
        $this->assertStringContainsString('Then a version that calls a model, itself or through a version it calls, must carry a mark', $this->between('### The gate', '### Playing an evaluation', 'docs/guides/evaluating.md'));
    }

    // Fails without: the gives() sample of extending.md, whose node puts out what it says and whose reader of another key is refused
    public function test_the_gives_sample_says_what_the_node_puts_out_and_a_key_it_does_not_give_is_gone(): void
    {
        eval($this->sample('node-gives'));
        $plexus = $this->app->make(Plexus::class);
        $plexus->node(new TallyNode);
        $registry = $this->app->make(Registry::class);

        $graph = ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'tally', 'type' => 'tally'],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => '{{ nodes.tally.words }} {{ nodes.tally.longest }}']],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'tally'],
            ['from' => 'tally', 'port' => 'out', 'to' => 'end'],
        ]];
        $states = (new Pieces($registry))->of($graph)['states'];
        $this->assertSame(['nodes.tally.words' => Pieces::KNOWN, 'nodes.tally.longest' => Pieces::KNOWN], $states['end']);
        $this->assertSame(['input.text' => Pieces::UNSAID], $states['tally']);
        $version = $plexus->import(['plexus' => 1, 'flow' => ['slug' => 'tallies', 'name' => 'Tallies'], 'version' => ['graph' => $graph]]);
        $run = $plexus->run('tallies', ['text' => 'a longer one'], version: $version);
        $this->assertSame('3 longer', $run->output['text']);

        $graph['nodes'][2]['config']['text'] = '{{ nodes.tally.lines }}';
        $gone = (new Pieces($registry))->of($graph)['gone']['end'];
        $this->assertSame(['reads nodes.tally.lines, and tally gives no lines'], $gone);
        $this->assertStringContainsString("`{$gone[0]}`", $this->page('docs/reference/extending.md'));
    }

    // Fails without: extending.md's list of a field's kinds as the dashboard's types name them, and the two keys of a template
    public function test_the_extending_page_names_every_kind_of_field_and_the_keys_of_a_template(): void
    {
        $this->assertSame(1, preg_match("/^  kind: ('[a-z_]+'(?: \| '[a-z_]+')*)$/m", file_get_contents(__DIR__.'/../../resources/dashboard/src/formTypes.ts'), $union));
        $kinds = array_map(fn (string $kind) => '`'.trim($kind, "' ").'`', explode('|', $union[1]));
        $extending = $this->page('docs/reference/extending.md');
        $this->assertStringContainsString(implode(', ', array_slice($kinds, 0, -1)).' and '.end($kinds).' (', $extending);

        $agent = array_column($this->app->make(Registry::class)->nodeType('agent')->form(), null, 'key')['prompt'];
        $this->assertStringContainsString("`'template' => true`", $extending);
        $this->assertStringContainsString("`'default' => '{$agent['default']}'`", $extending);
    }

    // Fails without: the changelog's lines on what a node gives, the states the dashboard reads, and the upgrade note on what the save now refuses
    public function test_the_changelog_says_what_a_node_gives_and_what_the_save_refuses(): void
    {
        $parts = preg_split('/(?=\n### )/', $this->between("\n## [0.5.3]", "\n## [0.5.2]", 'CHANGELOG.md'));
        $part = fn (string $heading) => implode('', preg_grep('/\A'.preg_quote($heading, '/').'/', $parts));
        $said = [
            "\n## [" => [
                'a key its node does not give', 'a field the record does not have', 'an argument the tool does not name',
                'A stored version runs as before', 'An import still imports it and notes each one', '`Version::draft()`',
            ],
            "\n### Added\n" => [
                '`Node::gives()`', '(docs/reference/node-types.md#what-a-node-gives)', '`gives`', '`states`', '`cases_name`', '`cases_judge`', '`arguments`',
                '`template`', '`default`', '`values`', '`cases`', '`conditions`',
            ],
            "\n### Changed\n" => ['gives no', 'has no field', 'takes no argument named'],
        ];
        foreach ($said as $heading => $words) {
            foreach ($words as $one) {
                $this->assertStringContainsString($one, $part($heading), $one);
            }
        }
    }

    // Fails without: the node types page and the changelog saying that a schema that names no argument judges none
    public function test_the_pages_say_a_tool_whose_schema_names_no_argument_has_none_of_its_arguments_judged(): void
    {
        $types = $this->between('## What a node gives', "\n## ", 'docs/reference/node-types.md');
        $this->assertStringContainsString('Where the tool cannot be made here, or its schema cannot be read or names no argument, its arguments are not judged.', $types);
        $this->assertStringContainsString('Nor is an argument of a tool whose schema names none.', $this->between("\n## [0.5.3]", "\n## [0.5.2]", 'CHANGELOG.md'));
    }

    // Fails without: the canvas's page on a text with values, its list and the three looks of a piece, each sentence the dashboard's own
    public function test_the_canvas_page_says_how_a_value_of_the_run_is_chosen_and_what_a_piece_is(): void
    {
        $src = __DIR__.'/../../resources/dashboard/src/';
        $code = implode('', array_map(fn (string $file) => file_get_contents($src.$file), [
            'components/fields/ValueText.vue', 'components/fields/ValueChoice.vue', 'components/ValueList.vue', 'values/offered.ts', 'values/path.ts', 'values/editor.ts',
        ]));
        $part = $this->between('**A value of the run.**', "\n\n", 'docs/guides/building-a-flow.md');
        foreach ([
            'Insert a value', 'Type the words; put a value of the run in with the button, or by typing {{.', 'Find a value', 'What this run is given', 'The step before',
            'This type does not say what it gives.', "This flow's trigger names no field.", 'Use this key', 'No value is named so.',
        ] as $words) {
            $this->assertStringContainsString($words, $code, $words);
            $this->assertStringContainsString("\"{$words}\"", $part, $words);
        }
        $this->assertStringContainsString('`Not every run passes ${', $code);
        $this->assertStringContainsString('"Not every run passes sort before this node; where it has not run, this is empty."', $part);
        $this->assertStringContainsString('`${look.words}, a value of the run${state}`', $code);
        $this->assertStringContainsString('"input › text, a value of the run"', $part);
        $this->assertStringContainsString('aria-label\', `Remove ${this.look.words}`', $code);
        $this->assertStringContainsString('"Remove input › text"', $part);
        // The line under a field quotes the server's sentence with the path in words.
        $this->assertStringContainsString('"Prompt reads sorted › text, and the graph has no node sorted"', $part);
        $this->assertStringContainsString('`{{ input.text }}`', $part);
    }

    // Fails without: the canvas's page on the four settings filled as rows, each word the dashboard's own, and no page left saying they are JSON
    public function test_the_canvas_page_says_how_the_four_row_forms_are_filled_and_none_is_json(): void
    {
        $src = __DIR__.'/../../resources/dashboard/src/components/fields/';
        $code = implode('', array_map(fn (string $file) => file_get_contents($src.$file), [
            'ArgumentsField.vue', 'UntypedArguments.vue', 'DataField.vue', 'NamedRows.vue', 'CasesField.vue', 'ConditionsField.vue', 'ComparedValue.vue', 'ComparedRows.vue', 'StoredOnly.vue', '../../values/cases.ts',
        ]));
        $part = $this->between('**Settings filled as rows.**', "\n\n", 'docs/guides/building-a-flow.md');
        foreach ([
            "This tool's arguments are not said here. Add one by its name.", 'Add an argument', 'Add a value', 'Leaves by', 'is one of', 'matches the pattern',
            'is there', 'is not there', 'Add a case', 'Move up', 'Move down', 'is not', 'changed', 'Add a condition', 'Nothing',
            'Rows cannot draw this setting as it is stored.', 'Start with rows',
        ] as $words) {
            $this->assertStringContainsString($words, $code, $words);
            $this->assertStringContainsString("\"{$words}\"", $part, $words);
        }
        $kinds = $this->between('export const VALUE_KINDS', "\n]", 'resources/dashboard/src/values/cases.ts');
        foreach (['Text', 'Number', 'Yes or no'] as $words) {
            $this->assertStringContainsString("label: '{$words}'", $kinds, $words);
            $this->assertStringContainsString("\"{$words}\"", $part, $words);
        }
        $this->assertStringContainsString('When none holds, the run leaves by <code', $code);
        $this->assertStringContainsString('"When none holds, the run leaves by `else`."', $part);
        $this->assertStringContainsString('`Two values are named ${row.name}.`', $code);
        $this->assertStringContainsString('"Two values are named stars."', $part);
        $this->assertStringContainsString('"look_up takes no argument named extra"', $part);
        $this->assertStringContainsString('"rate › structured › stars is a whole number, and is never equal to a text."', $part);
        $this->assertStringContainsString('a keyed `cases` map stays a map until a case is changed', $part);

        $this->assertStringNotContainsString('"Conditions", a JSON field', $this->page('docs/guides/building-a-flow.md'));
        $this->assertStringNotContainsString('as JSON. A field may also have', $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString('The dashboard edits a field of these four kinds as rows', $this->page('docs/reference/extending.md'));
        $this->assertStringContainsString('A setting drawn as rows is written only when a row is changed', $this->page('docs/reference/node-types.md'));
    }

    // Fails without: the changelog's lines on a value as a piece, the four row forms, the rename, and the editor library the dashboard's script holds
    public function test_the_changelog_says_a_value_is_a_piece_and_names_the_editor_library(): void
    {
        $parts = preg_split('/(?=\n### )/', $this->between("\n## [0.5.3]", "\n## [0.5.2]", 'CHANGELOG.md'));
        $part = fn (string $heading) => implode('', preg_grep('/\A'.preg_quote($heading, '/').'/', $parts));
        $lock = json_decode(file_get_contents(__DIR__.'/../../resources/dashboard/package-lock.json'), true);
        $said = [
            "\n### Added\n" => ['"Insert a value"', '`{{`', 'one piece', '"Start with rows"', 'how many settings now read the new id'],
        ];
        foreach (['@codemirror/state', '@codemirror/view', '@marijn/find-cluster-break', 'style-mod', 'w3c-keyname', 'crelt'] as $package) {
            $said["\n### Added\n"][] = "`{$package}` {$lock['packages']["node_modules/{$package}"]['version']}";
        }
        $said["\n### Added\n"][] = '65,561 bytes';
        $said["\n### Added\n"][] = 'main script is 458,072 bytes gzipped, where it was 370,367';
        foreach ($said as $heading => $words) {
            foreach ($words as $one) {
                $this->assertStringContainsString($one, $part($heading), $one);
            }
        }
        $this->assertStringNotContainsString('which the dashboard edits as JSON', $this->page('CHANGELOG.md'));
    }

    // Fails without: the guide's part "Edits you have not saved" and the other guides' links to it.
    public function test_the_dashboards_guide_says_what_is_kept_where_for_whom_and_for_how_long(): void
    {
        $part = $this->between('### Edits you have not saved', "\n### ", 'docs/guides/dashboard.md');
        $src = __DIR__.'/../../resources/dashboard/src/drafts/';
        $this->assertSame(1, preg_match('/^export const DAYS = (\d+)$/m', file_get_contents($src.'store.ts'), $days));

        foreach (['`localStorage`', 'in clear', 'signed-in user', "{$days[1]} days", '`plexus.unsaved_edits`', '`APP_KEY`'] as $said) {
            $this->assertStringContainsString($said, $part);
        }

        $source = file_get_contents($src.'offer.ts');
        foreach ([
            'Continue' => '"Continue"',
            'Discard' => '"Discard"',
            'Show them' => '"Show them"',
            'Discard the unsaved edits from ${written}? They cannot be brought back.' => '`Discard the unsaved edits from today, 14:32? They cannot be brought back.`',
            'Saving these edits makes version ${offer.since.next}.' => 'Saving these edits makes version 6.',
            'Continuing shows it as you left it, and saving that puts it in the place of what was saved since.' => 'Continuing shows it as you left it, and saving that puts it in the place of what was saved since.',
            'They were made before the dashboard was updated and cannot be continued here.' => 'They were made before the dashboard was updated and cannot be continued here.',
            'You may no longer change it.' => 'You may no longer change it.',
            'The edits, as they were kept' => '"The edits, as they were kept"',
            'Shown to be read and copied. Nothing here is typed.' => '"Shown to be read and copied. Nothing here is typed."',
            'Kept in this browser at ${time}.' => '"Kept in this browser at 14:32."',
            'This browser could not keep these edits: its storage is full or turned off. They are held only while this page is open.' => '"This browser could not keep these edits: its storage is full or turned off. They are held only while this page is open."',
            'Another tab changed the kept edits of ${THIS_THING[place]} at ${time}. What is kept is that tab\'s.' => '"Another tab changed the kept edits of this skill at 14:40. What is kept is that tab\'s."',
            'The kept edits of ${THIS_THING[place]} were removed in another tab. This page still holds them.' => '"The kept edits of this skill were removed in another tab. This page still holds them."',
            'Leaving with changes unsaved asks first.' => '"Leaving with changes unsaved asks first."',
            'No unsaved edits are kept in this browser.' => '"No unsaved edits are kept in this browser."',
            'There are unsaved edits to ${THIS_THING[entry.place]} from ${written}, kept in this browser.' => '"There are unsaved edits to this skill from today, 14:32, kept in this browser."',
            'There is an unsaved new ${THING[entry.place]} from ${written}, kept in this browser.' => '"There is an unsaved new skill from today, 14:32, kept in this browser."',
            'Version ${offer.number} has unsaved edits from ${when(entry.written, at)}.' => '"Version 4 has unsaved edits from today, 14:32."',
            'no longer there.' => '"Unsaved edits from today, 14:32 to a skill no longer there."',
        ] as $written => $quoted) {
            $this->assertStringContainsString($written, $source, "The dashboard no longer says: {$written}");
            $this->assertStringContainsString($quoted, $part);
        }

        // When a save removes a draft, and when it does not.
        $this->assertStringContainsString('A draft goes sooner when a save has stored exactly what it holds, even if you have left the page by then', $part);
        $this->assertStringContainsString('What the page does by itself removes none: another version chosen in the picker, a thing read again, or a save that makes no version.', $part);

        // How soon a change is written, and the sentences of the other files that the guides quote.
        $this->assertStringContainsString('const WRITE_AFTER_MS = 2000', file_get_contents($src.'kept.ts'));
        $this->assertStringContainsString('two seconds after a change', $part);
        foreach ([
            'components/fields/values.ts' => ['This is not a number.', $part],
            'schedules/write.ts' => ['Choose another flow.', $part],
            'graph/editWords.ts' => ['Continue or discard first.', $this->page('docs/guides/building-a-flow.md')],
            'components/fields/keptText.ts' => ['Kept text without a field', $part],
        ] as $file => [$sentence, $page]) {
            $this->assertStringContainsString($sentence, file_get_contents($src.'../'.$file));
            $this->assertStringContainsString("\"{$sentence}\"", $page);
        }
        $keptText = file_get_contents($src.'../components/fields/keptText.ts');
        $this->assertStringContainsString('`${whose} no longer has the field "${name}".`', $keptText);
        $this->assertStringContainsString('You had typed:', $keptText);
        foreach (['This node' => 'temperature', 'This check' => 'most', 'The judge' => 'top_k'] as $whose => $field) {
            $this->assertStringContainsString("whose: '{$whose}',", $keptText);
            $this->assertStringContainsString("`{$whose} no longer has the field \"{$field}\". You had typed:`", $part);
        }
        $this->assertStringContainsString('Ctrl+V and Ctrl+Z say "Continue or discard', $this->page('docs/guides/building-a-flow.md'));

        foreach (['building-a-flow', 'evaluating', 'fences', 'knowledge', 'schedules', 'settings'] as $guide) {
            $this->assertStringContainsString('(dashboard.md#edits-you-have-not-saved)', $this->page("docs/guides/{$guide}.md"), $guide);
        }
        foreach (['building-a-flow', 'dashboard', 'settings'] as $guide) {
            $page = $this->page("docs/guides/{$guide}.md");
            foreach (['keeps nothing typed', 'Nothing is kept in the browser across a reload', 'nothing is kept across one', 'Close without saving'] as $gone) {
                $this->assertStringNotContainsString($gone, $page, $guide);
            }
        }
    }

    // Fails without: the changelog's upgrade note on the browser's storage and the key that turns it off.
    public function test_the_changelog_says_unsaved_text_is_written_to_the_browsers_storage(): void
    {
        $part = $this->between('## [0.5.4]', '## [0.5.3]', 'CHANGELOG.md');

        foreach (["browser's storage, in clear", '30 days from its last write', "`config('plexus.unsaved_edits')` to false"] as $said) {
            $this->assertStringContainsString($said, $part);
        }
    }

    // Fails without: the failure chain_budget in the words failures.ts gives it, and the chain budget's field and line in "A flow's fences".
    public function test_the_dashboard_page_says_the_chain_budget_and_its_failure()
    {
        $sources = __DIR__.'/../../resources/dashboard/src/';
        $this->assertStringContainsString("chain_budget: \"the chain's budget was spent\"", file_get_contents($sources.'runs/failures.ts'));
        $this->assertStringContainsString("`chain_budget` the chain's budget was spent", $this->between('**A failure in words.**', "\n", 'docs/guides/dashboard.md'));

        $said = file_get_contents($sources.'fences/page.ts');
        $part = $this->between("**A flow's fences.**", '**A failure in words.**', 'docs/guides/dashboard.md');

        foreach (['A chain it begins may spend, in US dollars', 'No chain budget: a chain it begins is bounded by its depth alone.'] as $words) {
            $this->assertStringContainsString($words, $said);
            $this->assertStringContainsString($words, $part);
        }
        $this->assertSame(1, preg_match("/NONE_OF_ITS_OWN = '([^']+)'/", file_get_contents($sources.'fences/words.ts'), $none));
        $this->assertStringContainsString($none[1], $part);
    }

    // Fails without: the part on a run's chain, whose bounds are the read's own and whose words are the box's.
    public function test_the_dashboard_page_says_a_runs_chain(): void
    {
        $part = $this->between("**A run's chain.**", "\n", 'docs/guides/dashboard.md');
        $words = file_get_contents(__DIR__.'/../../resources/dashboard/src/chain/words.ts');

        foreach (['Its chain', 'The runs of this chain', 'this run'] as $said) {
            $this->assertStringContainsString("'{$said}'", $words);
            $this->assertStringContainsString("\"{$said}\"", $part);
        }

        [$whole, $started] = [ChainResource::WHOLE, ChainResource::STARTED];
        $this->assertStringContainsString("the first {$started} that this one itself started. A chain of up to {$whole} runs is shown whole.", $words);
        $this->assertStringContainsString("A chain of up to {$whole} runs is shown whole.", $part);
        $this->assertStringContainsString("the first {$started} runs that this run itself started", $part);
        $this->assertStringContainsString('at least 0.01420 of 0.50 USD'.$this->unpricedWords(), $part);
        $this->assertStringContainsString('`partial`', $part);
        $this->assertStringContainsString('Where the box is 1040 pixels wide or more', $part);
        $this->assertStringContainsString('@min-[1040px]/chain:', file_get_contents(__DIR__.'/../../resources/dashboard/src/components/RunChain.vue'));
    }

    /** Why a sum is said as "at least", as resources/dashboard/src/format.ts has it. */
    private function unpricedWords(): string
    {
        $this->assertSame(1, preg_match("/leastSpent = .*?why: '([^']+)' }/s", file_get_contents(__DIR__.'/../../resources/dashboard/src/format.ts'), $found));

        return $found[1];
    }

    // Fails without: the bounds of a flow trigger's fields and of the conditions, which the dashboard's forms hold as the server does.
    public function test_the_dashboards_forms_hold_the_servers_bounds_of_a_trigger(): void
    {
        $sources = __DIR__.'/../../resources/dashboard/src/';
        $bounds = [
            'components/fields/ReturnsField.vue' => ["\nconst MOST = ".FlowTrigger::MOST_FIELDS."\n"],
            'components/fields/ConditionsField.vue' => ["\nconst MOST = ".Conditions::MOST."\n", "\nconst MOST_IN = ".Conditions::MOST_IN."\n", "\nconst LONGEST = ".Conditions::FIELD_LENGTH."\n"],
            'returns.ts' => ['its path is longer than '.FlowTrigger::PATH_LENGTH.' characters.'],
        ];

        foreach ($bounds as $file => $held) {
            foreach ($held as $bound) {
                $this->assertStringContainsString($bound, file_get_contents($sources.$file));
            }
        }
    }

    // Fails without: the picture of a chain's box on the dashboard's page, and the shot that takes it
    public function test_the_dashboard_page_shows_a_runs_chain(): void
    {
        $this->assertStringContainsString('](../images/run-chain.png)', $this->between("**A run's chain.**", '**A failure in words.**', 'docs/guides/dashboard.md'));

        // The Laravel 12 copy of the suite holds no browser specs, so the spec is read only where the directory is.
        if (is_dir(__DIR__.'/../../resources/dashboard/e2e')) {
            $this->assertStringContainsString("test('run-chain.png'", file_get_contents(__DIR__.'/../../resources/dashboard/e2e/docs-shots.spec.ts'));
        }
    }

    // Fails without: the changelog saying that nothing is migrated, what the end of a stored run asks from this release on, and which runs ask nothing, and where to read on going back
    public function test_the_changelog_says_there_is_no_migration_and_what_a_stored_runs_end_asks(): void
    {
        $part = $this->between('## [0.5.5]', '## [0.5.4]', 'CHANGELOG.md');
        $this->assertStringContainsString('There is no migration', $part);

        $before = strstr($part, '### Before you update');
        $this->assertNotFalse($before);
        foreach (['`Plexus::run()`', '`plexus_listeners`', "a chat's turn", 'cache store', '`Plexus::withoutTriggers()`', 'the lock of each listening flow', '`'.StartedBy::FLOW.'`', '`'.RunFailure::CHAIN_BUDGET.'`', '`plexus.chain.budget`', '(docs/reference/installation.md#going-back-to-054)'] as $said) {
            $this->assertStringContainsString($said, $before);
        }
    }

    // Fails without: the guide's part on a call, and in it the three ports, the pin and the button that lifts it, the links to the wait and the fences, how a run ends at a port that leads nowhere, and that a flow cannot call itself
    public function test_the_guide_says_what_a_call_is_and_what_its_pin_does(): void
    {
        $part = $this->between('## A flow that calls a flow', "\n## ", 'docs/guides/building-a-flow.md');
        foreach (['"type": "subflow"', '`out`', '`failed`', '`refused`', '`triggered_by` is `'.StartedBy::SUBFLOW.'`', 'pinned', '(triggers.md#when-a-flows-run-ends)', '(waiting.md#a-run-that-waits-for-a-run-it-called)', '(fences.md#a-call-from-a-flow)', 'with the status `done`', 'A flow cannot call itself'] as $said) {
            $this->assertStringContainsString($said, $part);
        }

        $this->assertStringContainsString('"Draft with the version active now"', $part);
        $this->assertStringContainsString("'Draft with the version active now'", file_get_contents(__DIR__.'/../../resources/dashboard/src/versions/calls.ts'));
        $this->assertStringContainsString('(../guides/building-a-flow.md#a-flow-that-calls-a-flow)', $this->between('### `subflow`', "\n### ", 'docs/reference/node-types.md'));
    }

    // Fails without: whose fences and budget a call meets, and the pages that say a refused call is stored each time
    public function test_the_documentation_names_whose_fences_and_budget_a_call_meets(): void
    {
        $part = $this->between('### A call from a flow', "\n### ", 'docs/guides/fences.md');
        foreach (['the fences of the called flow', "the called flow's budget", '`flow:<slug>`', '`plexus.chain.max_depth`', '(#a-chains-budget)'] as $said) {
            $this->assertStringContainsString($said, $part);
        }

        $refused = $this->between('### A refused run', "\n### ", 'docs/guides/fences.md');
        $stored = 'is stored each time it is refused';
        foreach ([$refused, $this->failureRow(RunFailure::INPUT), $this->failureRow(RunFailure::CHAIN), $this->failureRow(RunFailure::CHAIN_BUDGET), $this->between('**The states.**', "\n", 'docs/guides/background-runs.md')] as $said) {
            $this->assertStringContainsString($stored, $said);
        }

        $asked = $this->between('**From another flow.**', "\n", 'docs/guides/background-runs.md');
        foreach (['`'.StartedBy::SUBFLOW.'`', '`flow:<slug>`'] as $said) {
            $this->assertStringContainsString($said, $asked);
        }
    }

    // Fails without: a call from a flow in each list of what starts one
    public function test_each_list_of_what_starts_a_flow_holds_a_call_from_a_flow(): void
    {
        $lists = [
            '(docs/guides/building-a-flow.md#a-flow-that-calls-a-flow)' => $this->between('## What it does', '## What it does not do yet'),
            '(guides/building-a-flow.md#a-flow-that-calls-a-flow)' => $this->page('docs/the-ideas.md'),
            '(building-a-flow.md#a-flow-that-calls-a-flow)' => $this->between('**When a schedule fires.**', "\n", 'docs/guides/schedules.md'),
            'a call from another flow' => $this->between('Every stored run of the named flow counts', "\n", 'docs/guides/triggers.md'),
        ];
        foreach ($lists as $said => $list) {
            $this->assertStringContainsString($said, $list);
        }
    }

    // Fails without: the picture of a step that called a flow on the dashboard's page, and the shot that takes it
    public function test_the_dashboard_page_shows_a_step_that_called_a_flow(): void
    {
        $this->assertStringContainsString('](../images/run-called.png)', $this->between('**A step that called a flow.**', '**A failure in words.**', 'docs/guides/dashboard.md'));

        // The Laravel 12 copy of the suite holds no browser specs, so the spec is read only where the directory is.
        if (is_dir(__DIR__.'/../../resources/dashboard/e2e')) {
            $this->assertStringContainsString("test('run-called.png'", file_get_contents(__DIR__.'/../../resources/dashboard/e2e/docs-shots.spec.ts'));
        }
    }

    // Fails without: the changelog saying that nothing is migrated, what a host's code meets once a flow calls another, which waits it passes over, what comes of a node type of its own with the new name, and where to read on going back
    public function test_the_changelog_says_there_is_no_migration_and_what_a_host_meets(): void
    {
        $part = $this->between('## [0.5.6]', '## [0.5.5]', 'CHANGELOG.md');
        $this->assertStringContainsString('There is no migration.', $part);
        $this->assertStringContainsString('`php artisan plexus:install`', $part);

        $before = strstr(strstr($part, '### Before you update') ?: '', '### Added', true);
        $this->assertNotFalse($before);
        foreach (['`RunWaiting`', '`Plexus::waiting()`', '`'.WaitKind::RUN.'`', '`Plexus::stop()`', '`RunEnded`', '`'.RunFailure::INPUT.'`', '`'.StartedBy::SUBFLOW.'`', '`Version::delete()`', 'a passed evaluation', 'whose `kind` is not `person`', 'A node type of your own named `subflow`', '(docs/reference/installation.md#going-back-to-055)'] as $said) {
            $this->assertStringContainsString($said, $before);
        }
    }

    // Fails without: the entry's own sentence that the mail trigger brings no migration
    public function test_the_changelog_says_that_a_mails_trigger_needs_no_migration(): void
    {
        $this->assertStringContainsString('The mail trigger uses the tables of the other triggers, so there is no migration.', $this->page('CHANGELOG.md'));
    }

    // Fails without: the server's words of a failure kept the same as the dashboard's
    public function test_the_server_says_a_failure_in_the_dashboards_words(): void
    {
        $this->assertEquals($this->dashboardFailureWords(), RunFailure::WORDS);
    }

    // Fails without: the guide's "How a value is read", in the viewer's own words
    public function test_the_dashboard_page_says_how_a_value_is_read_in_the_viewers_words(): void
    {
        $part = $this->between('**How a value is read.**', '**A flow\'s conversations.**', 'docs/guides/dashboard.md');
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/output.ts');
        foreach ([
            "fields: 'Fields'" => '"Fields"',
            "json: 'JSON'" => '"JSON"',
            "copy: 'Copy'" => '"Copy"',
            "textIsJson: 'The text is JSON. Shown by its fields.'" => '"The text is JSON. Shown by its fields."',
            "asStored: 'Shown as it is stored, laid out.'" => '"Shown as it is stored, laid out."',
            "someHoldJson: 'Some of its texts hold JSON. Shown by their fields.'" => '"Some of its texts hold JSON. Shown by their fields."',
            '`${name} is a text that holds JSON.`' => '"draft is a text that holds JSON."',
        ] as $written => $quoted) {
            $this->assertStringContainsString($written, $source, "The dashboard no longer says: {$written}");
            $this->assertStringContainsString($quoted, $part);
        }
    }

    // Fails without: the guide naming the key under which the browser keeps the chosen view of a value
    public function test_the_dashboard_page_says_where_the_view_of_a_value_is_kept(): void
    {
        $part = $this->between('**The view of a value.**', "\n### ", 'docs/guides/dashboard.md');
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/valueSide.ts');
        $this->assertStringContainsString("VALUE_SIDE_KEY = 'plexus:value-view'", $source);
        $this->assertStringContainsString('window.localStorage', $source);
        $this->assertStringContainsString('`plexus:value-view`', $part);
        $this->assertStringContainsString('`localStorage`', $part);
    }

    // Fails without: the Flows bullet saying how the list is searched and cut, in the page's words
    public function test_the_dashboard_page_says_how_the_flows_are_searched(): void
    {
        $part = $this->between('- **Flows** ', "\n- **Runs** ", 'docs/guides/dashboard.md');
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/flows/listed.ts');
        foreach ([
            "search: 'Search by name or slug'" => '"Search by name or slug"',
            "all: 'All'," => '"All 53"',
            "active: 'Active'," => '"Active 31"',
            "inactive: 'No active version'," => '"No active version 22"',
            "failed: 'With failed runs'," => '"With failed runs 4"',
            "`\${figure(found)} of \${count(all, 'flow')}`" => '"6 of 53 flows"',
            '`Show the next ${figure(flows)}`' => '"Show the next 20"',
        ] as $written => $quoted) {
            $this->assertStringContainsString($written, $source, "The dashboard no longer says: {$written}");
            $this->assertStringContainsString($quoted, $part);
        }
    }

    // Fails without: the Settings page's guide saying what is held back, under the words of the two buttons
    public function test_the_settings_page_says_which_rows_are_held_back(): void
    {
        $part = $this->between('## Settings', '**The stamp.**', 'docs/guides/settings.md');
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/settings/held.ts');
        foreach ([
            '`Show the ${count(n, \'provider\')} with no key and no model`' => '"Show the 2 providers with no key and no model"',
            '`Show the ${count(n, \'model\')} Plexus brings that no node uses`' => '"Show the 12 models Plexus brings that no node uses"',
        ] as $written => $quoted) {
            $this->assertStringContainsString($written, $source, "The dashboard no longer says: {$written}");
            $this->assertStringContainsString($quoted, $part);
        }
    }

    // Fails without: the guide naming the box of a new skill's column in the dashboard's words.
    public function test_the_dashboard_page_names_the_box_beside_a_new_skill(): void
    {
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/skills/words.ts');
        $this->assertStringContainsString("SKILLS_FILES = 'Skills from files'", $source);
        $this->assertStringContainsString('"Skills from files"', $this->page('docs/guides/dashboard.md'));
    }

    // Fails without: the guide saying from which width the cards of a list stand two a row, as their grid has it.
    public function test_the_dashboard_page_says_when_cards_stand_two_a_row(): void
    {
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/style.ts');
        $this->assertStringContainsString("cardGridClass = 'grid grid-cols-[repeat(auto-fit,minmax(min(100%,720px),1fr))] gap-5'", $source);
        $this->assertStringContainsString('two cards a row from 1460 px and one a row below that', $this->page('docs/guides/dashboard.md'));
    }

    // Fails without: the guides saying from which widths a side stands at the right, as the layout has them.
    public function test_the_guides_say_from_which_widths_a_page_has_a_side(): void
    {
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/components/SideLayout.vue');
        $this->assertStringContainsString('@min-[1280px]/side:grid-cols-', $source);
        $this->assertStringContainsString('@min-[1460px]/side:grid-cols-', $source);
        $this->assertStringContainsString('has a main part and a side from 1280 px', $this->page('docs/guides/dashboard.md'));
        $this->assertStringContainsString('From 1460 px', $this->between('- **Settings** ', "\n\n", 'docs/guides/dashboard.md'));
        $this->assertStringContainsString('From 1460 px', $this->between('## Settings', '**The stamp.**', 'docs/guides/settings.md'));
    }

    /** The words the dashboard says of a failure, as resources/dashboard/src/runs/failures.ts has them. */
    private function failureWordsOf(string $failure): string
    {
        $words = $this->dashboardFailureWords();
        $this->assertArrayHasKey($failure, $words);

        return $words[$failure];
    }

    /** @return array<string, string> the object WORDS of failures.ts, by code */
    private function dashboardFailureWords(): array
    {
        $source = file_get_contents(__DIR__.'/../../resources/dashboard/src/runs/failures.ts');
        $this->assertSame(1, preg_match('/^const WORDS\b[^\n]*\n(.*?)^\}\)$/ms', $source, $block));
        $this->assertSame(1, preg_match("/^export const STOPPED = '(\w+)'$/m", $source, $stopped));
        preg_match_all('/^  (\w+|\[STOPPED\]): ([\'"])(.*)\2,$/m', $block[1], $entries, PREG_SET_ORDER);
        // A line the pattern cannot read would drop out of the comparison unseen.
        $this->assertCount(substr_count($block[1], "\n"), $entries);
        $words = [];
        foreach ($entries as [, $code, , $said]) {
            $words[$code === '[STOPPED]' ? $stopped[1] : $code] = $said;
        }

        return $words;
    }
}
