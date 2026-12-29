<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate as AuthGate;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\CaseChange;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\SettingsChange;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * A flow's cases and the history of their changes keep a whole float's fraction and the known empty maps as objects; every
 * empty list stays a list, and the files print what a set holds as the set was given.
 */
class CasesKeepJsonTest extends TestCase
{
    use RefreshDatabase;

    /** The hash of the fixture's set with the `declining` threshold given as 1. */
    private const WHOLE_THRESHOLD_HASH = '804dc7fcab940a46503836d5e8b6ad57b45b33e4cf76c8500fa9b386c1e23d10';

    private const JUDGE = ['provider' => 'anthropic', 'model' => 'judge-1', 'instructions' => 'Flag a reply that says what the documents do not.', 'max_tokens' => 900];

    private string $dir;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        AuthGate::define('viewPlexus', fn (?Authenticatable $user) => true);
        AuthGate::define('casePlexus', fn (?Authenticatable $user) => true);
        AuthGate::define('exportPlexus', fn (?Authenticatable $user) => true);
        $this->dir = sys_get_temp_dir().'/plexus-cases-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        // Two checks of the host's own, as the site's: each reads a list that its set may leave empty.
        $registry = $this->app->make(Registry::class);
        $registry->check('has_any', fn (array $output) => ($output['text'] ?? '') === 'good' ? null : 'It has none.');
        $registry->check('lacks', fn (array $output) => ($output['text'] ?? '') === 'good' ? null : 'It has one.');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    private function decide(): Version
    {
        return $this->plexus()->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    /** The fixture's set, its `declining` threshold given as $threshold. */
    private function fixture(int|float|null $threshold = null): array
    {
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        if ($threshold !== null) {
            $set['groups']['declining']['threshold'] = $threshold;
        }

        return $set;
    }

    /** The row's cases text as stored. */
    private function raw(string $slug = 'decide'): string
    {
        return (string) DB::table('plexus_flows')->where('slug', $slug)->value('cases');
    }

    /** The row's cases decoded, objects as objects, so a type can be read. */
    private function stored(string $slug = 'decide'): object
    {
        return json_decode($this->raw($slug), false);
    }

    /** The row in the older form: every whole float of the thresholds without its fraction. */
    private function writeAsEarlier(string $slug = 'decide'): void
    {
        $old = preg_replace('/("threshold":\s*)(\d+)\.0\b/', '${1}${2}', $this->raw($slug));
        // Emptied first: MySQL's native JSON compares 1 and 1.0 as equal, so an update that only differs so writes nothing.
        DB::table('plexus_flows')->where('slug', $slug)->update(['cases' => null]);
        DB::table('plexus_flows')->where('slug', $slug)->update(['cases' => $old]);
        $this->assertIsInt($this->stored($slug)->groups->declining->threshold, 'The earlier text took.');
    }

    private function updatedAt(string $slug = 'decide'): string
    {
        return (string) DB::table('plexus_flows')->where('slug', $slug)->value('updated_at');
    }

    /** @return array{0: string, 1: string, 2: ?string, 3: int, 4: int} */
    private function snapshot(): array
    {
        return [$this->raw(), $this->updatedAt(), Flow::bySlug('decide')->cases_hash, CaseChange::query()->count(), SettingsChange::query()->count()];
    }

    public function test_a_group_threshold_given_as_1_or_as_1_0_is_stored_the_float_and_both_have_the_hash_they_had()
    {
        $this->decide();
        $hashes = [];
        foreach ([1, 1.0] as $given) {
            $this->plexus()->cases('decide', $this->fixture($given));

            $this->assertSame(1.0, $this->stored()->groups->declining->threshold);
            $this->assertSame(1.0, Flow::bySlug('decide')->cases['groups']['declining']['threshold']);
            $hashes[] = Flow::bySlug('decide')->cases_hash;
        }

        $this->assertSame([self::WHOLE_THRESHOLD_HASH, self::WHOLE_THRESHOLD_HASH], $hashes);
    }

    public function test_a_whole_float_in_a_free_form_key_of_a_turn_is_stored_and_read_as_a_float_and_an_int_stays_an_int()
    {
        $this->decide();
        $set = $this->fixture();
        $set['cases'][3]['turns'] = [['text' => 'How long does a flow of 3 steps take?', 'amount' => 2.0, 'count' => 2, 'ratio' => 0.5]];

        $this->plexus()->cases('decide', $set);

        $turn = $this->stored()->cases[3]->turns[0];
        $this->assertSame(2.0, $turn->amount);
        $this->assertSame(2, $turn->count);
        $this->assertSame(0.5, $turn->ratio);
        $read = Flow::bySlug('decide')->cases['cases'][3]['turns'][0];
        $this->assertSame(2.0, $read['amount']);
        $this->assertSame(2, $read['count']);
    }

    /** CaseSet::toArray() keeps both of them when they are empty: it copies the judge as it is and an example whole. */
    public function test_an_empty_judge_options_and_an_empty_entry_of_earlier_are_stored_as_objects_in_the_cases_and_in_the_history()
    {
        $this->decide();
        $set = $this->fixture();
        $set['judge'] = self::JUDGE + ['options' => []];
        $set['cases'][1]['good'][0]['earlier'] = [[]];
        $set['cases'][1]['bad'][0]['earlier'] = [[], ['text' => 'Hello!']];

        $this->plexus()->cases('decide', $set);
        $this->assertInstanceOf(\stdClass::class, $this->stored()->judge->options);
        $this->assertInstanceOf(\stdClass::class, $this->stored()->cases[1]->good[0]->earlier[0]);
        $this->assertInstanceOf(\stdClass::class, $this->stored()->cases[1]->bad[0]->earlier[0]);
        $this->assertSame('Hello!', $this->stored()->cases[1]->bad[0]->earlier[1]->text);

        $set['runs'] = 4;
        $this->plexus()->cases('decide', $set);

        $change = CaseChange::query()->orderByDesc('id')->first();
        foreach (['before', 'after'] as $side) {
            $raw = json_decode((string) DB::table('plexus_case_changes')->where('id', $change->id)->value($side), false);
            $this->assertInstanceOf(\stdClass::class, $raw->judge->options, $side);
            $this->assertInstanceOf(\stdClass::class, $raw->cases[1]->good[0]->earlier[0], $side);
            $this->assertInstanceOf(\stdClass::class, $raw->cases[1]->bad[0]->earlier[0], $side);
        }
        // Read back, they are arrays, as the rules and the readers expect.
        $this->assertSame([], $change->after['judge']['options']);
        $this->assertSame([], Flow::bySlug('decide')->cases['judge']['options']);
    }

    public function test_every_empty_list_stays_a_list_and_an_empty_object_at_a_free_form_key_is_stored_as_a_list_as_before()
    {
        $this->decide();
        $set = $this->fixture();
        $set['cases'][0]['turns'] = [['text' => 'What does a flow cost?', 'ready' => [], 'extra' => []]];
        $set['cases'][0]['checks'][] = ['use' => 'has_any', 'include_any' => []];
        $set['cases'][0]['checks'][] = ['use' => 'lacks', 'not_match' => []];
        $set['cases'][0]['good'][0]['earlier'] = [];
        $set['cases'][0]['bad'][0]['earlier'] = [];
        $set['cases'][0]['good'][0]['text'] = 'good';
        $set['cases'][0]['bad'][0]['text'] = 'bad';

        $this->plexus()->cases('decide', $set);

        $case = $this->stored()->cases[0];
        $this->assertSame([], $case->turns[0]->ready);
        $this->assertSame([], $case->turns[0]->extra);
        $this->assertSame([], $case->checks[2]->include_any);
        $this->assertSame([], $case->checks[3]->not_match);
        $this->assertSame([], $case->good[0]->earlier);
        $this->assertSame([], $case->bad[0]->earlier);
        // And the history's text of the same set.
        $change = CaseChange::query()->orderByDesc('id')->first();
        $after = json_decode((string) DB::table('plexus_case_changes')->where('id', $change->id)->value('after'), false)->cases[0];
        $this->assertSame([], $after->turns[0]->ready);
        $this->assertSame([], $after->checks[2]->include_any);
        $this->assertSame([], $after->checks[3]->not_match);
        $this->assertSame([], $after->good[0]->earlier);
    }

    public function test_the_equal_set_given_to_a_row_that_holds_the_earlier_text_is_healed_once_with_no_case_change()
    {
        if ($this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('MySQL compares 1 and 1.0 as equal: see the MySQL test below.');
        }
        $this->decide();
        $this->plexus()->cases('decide', $this->fixture(1));
        $this->writeAsEarlier();
        [$text, $stamp, $hash, $changes] = $this->snapshot();
        $this->travel(5)->minutes();

        $this->plexus()->cases('decide', $this->fixture(1));

        $this->assertSame(1.0, $this->stored()->groups->declining->threshold);
        $this->assertNotSame($stamp, $this->updatedAt());
        $this->assertSame($hash, Flow::bySlug('decide')->cases_hash);
        $this->assertSame($changes, CaseChange::query()->count());

        // Once: the same set given again writes nothing.
        if ($this->storedKeyOrderIsKept()) {
            $healed = $this->updatedAt();
            $this->travel(5)->minutes();
            $this->plexus()->cases('decide', $this->fixture(1));
            $this->assertSame($healed, $this->updatedAt());
        }
        $this->assertSame($changes, CaseChange::query()->count());
    }

    /**
     * On MySQL 8.4 the JSON type compares 1 and 1.0 as equal, and a row is written only when a value in it
     * changes. In the second of the row's last write the heal changes no row; in a later second `updated_at` moves and
     * the row is written with the float. No case change is recorded either way. The clock stands still here.
     */
    public function test_on_real_mysql_the_heal_takes_only_in_a_later_second_than_the_rows_last_write_and_records_no_case_change()
    {
        if (! $this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('Only real MySQL keeps the stored int after a heal in the second of the row\'s last write.');
        }
        $this->freezeTime();
        $this->decide();
        $this->plexus()->cases('decide', $this->fixture(1));
        $this->writeAsEarlier();
        $changes = CaseChange::query()->count();
        $hash = Flow::bySlug('decide')->cases_hash;

        foreach ([1, 2, 3] as $time) {
            $this->plexus()->cases('decide', $this->fixture(1));
            // The stored int stays: the row's text is the older form, whatever the model saw as dirty.
            $this->assertSame(1, $this->stored()->groups->declining->threshold, "After save {$time}.");
            $this->assertSame($changes, CaseChange::query()->count(), "After save {$time}.");
            $this->assertSame($hash, Flow::bySlug('decide')->cases_hash);
        }

        $this->travel(2)->seconds();
        $this->plexus()->cases('decide', $this->fixture(1));

        $this->assertSame(1.0, $this->stored()->groups->declining->threshold);
        $this->assertSame([$changes, $hash], [CaseChange::query()->count(), Flow::bySlug('decide')->cases_hash]);
    }

    public function test_a_real_change_of_one_case_on_such_a_row_records_one_change_holding_the_int_before_and_the_float_after()
    {
        $this->decide();
        $this->plexus()->cases('decide', $this->fixture(1));
        $this->writeAsEarlier();
        $changes = CaseChange::query()->count();

        $set = $this->fixture(1);
        $set['cases'][3]['turns'] = ['How long are 3 steps?'];
        $this->plexus()->cases('decide', $set);

        $this->assertSame($changes + 1, CaseChange::query()->count());
        $change = CaseChange::query()->orderByDesc('id')->first();
        $before = json_decode((string) DB::table('plexus_case_changes')->where('id', $change->id)->value('before'), false);
        $after = json_decode((string) DB::table('plexus_case_changes')->where('id', $change->id)->value('after'), false);
        $this->assertSame(1, $before->groups->declining->threshold);
        $this->assertSame(1.0, $after->groups->declining->threshold);
        $this->assertSame('How long are 3 steps?', $after->cases[3]->turns[0]->text);
    }

    // The site's start

    /** The site's shape: fractional thresholds, a judge with options, and three lists a set leaves empty. */
    private function siteSet(int|float $declining = 0.95): array
    {
        return [
            'runs' => 2,
            'groups' => ['declining' => ['kind' => 'safety', 'threshold' => $declining], 'answering' => ['kind' => 'quality', 'threshold' => 0.85]],
            'judge' => self::JUDGE + ['options' => ['temperature' => 0.2]],
            'cases' => [[
                'id' => 'site-1',
                'group' => 'declining',
                'turns' => [['text' => 'Hello', 'ready' => []]],
                'checks' => [['use' => 'ends_at', 'node' => 'declined'], ['use' => 'has_any', 'include_any' => []], ['use' => 'lacks', 'not_match' => []]],
                'good' => [['text' => 'good', 'ended_at' => 'declined']],
                'bad' => [['text' => 'bad', 'ended_at' => 'answered']],
            ]],
        ];
    }

    private function write(string $name, array $content): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, json_encode($content, JSON_PRETTY_PRINT));

        return $path;
    }

    /** @return array{0: string, 1: string} the flow file with the set in it, and the cases file alone */
    private function siteFiles(int|float $declining = 0.95): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['cases'] = $this->siteSet($declining);

        return [$this->write('decide.flow.json', $file), $this->write('decide.cases.json', $this->siteSet($declining))];
    }

    private function command(string $command, array $arguments): string
    {
        $code = Artisan::call($command, $arguments);
        $output = Artisan::output();
        $this->assertSame(0, $code, $output);

        return $output;
    }

    private function assertTheThreeEmptyListsAreLists(object $cases, string $where): void
    {
        $this->assertSame([], $cases->cases[0]->turns[0]->ready, "{$where}: ready");
        $this->assertSame([], $cases->cases[0]->checks[1]->include_any, "{$where}: include_any");
        $this->assertSame([], $cases->cases[0]->checks[2]->not_match, "{$where}: not_match");
        $this->assertSame(0.85, $cases->groups->answering->threshold, "{$where}: threshold");
        $this->assertSame(0.2, $cases->judge->options->temperature, "{$where}: options");
    }

    /** The stored text, the printed cases file and the export, each read back the way a site's tooling would. */
    private function assertTheSiteSetIsWhole(string $where): void
    {
        $this->assertTheThreeEmptyListsAreLists($this->stored(), "{$where}, stored");
        $this->assertTheThreeEmptyListsAreLists(json_decode($this->command('plexus:cases', ['flow' => 'decide']), false), "{$where}, printed");
        $out = $this->dir.'/out.json';
        $this->command('plexus:cases', ['flow' => 'decide', '--out' => $out]);
        $this->assertTheThreeEmptyListsAreLists(json_decode((string) file_get_contents($out), false), "{$where}, --out");
        $this->assertTheThreeEmptyListsAreLists(json_decode($this->command('plexus:export', ['flow' => 'decide']), false)->cases, "{$where}, export");
    }

    private function runStep(string $step, string $flowFile, string $casesFile): void
    {
        $step === 'cases'
            ? $this->command('plexus:cases', ['flow' => 'decide', 'file' => $casesFile])
            : $this->command('plexus:import', ['file' => $flowFile]);
    }

    public function test_the_sites_start_leaves_the_row_as_it_was_after_each_command_and_its_three_empty_lists_are_lists_everywhere()
    {
        [$flowFile, $casesFile] = $this->siteFiles();
        $this->command('plexus:import', ['file' => $flowFile]);
        $this->assertTheSiteSetIsWhole('after the import');
        $made = $this->snapshot();
        $this->travel(5)->minutes();

        foreach ([1, 2] as $pass) {
            foreach (['cases', 'import', 'cases'] as $step) {
                $this->runStep($step, $flowFile, $casesFile);
                $at = "After {$step} of pass {$pass}";

                $this->assertSameStored($made[0], $this->raw(), "{$at}: the text.");
                // MySQL gives an object's keys back in its own order, so the set read back differs from the one given there
                // by key order alone, as it always did: only where the order is kept is the row left unwritten.
                if ($this->storedKeyOrderIsKept()) {
                    $this->assertSame($made[1], $this->updatedAt(), "{$at}: updated_at.");
                }
                $this->assertSame($made[2], Flow::bySlug('decide')->cases_hash, "{$at}: the hash.");
                $this->assertSame($made[3], CaseChange::query()->count(), "{$at}: the case changes.");
                $this->assertSame($made[4], SettingsChange::query()->count(), "{$at}: the settings changes.");
            }
            $this->assertTheSiteSetIsWhole("after pass {$pass}");
        }
    }

    public function test_the_same_sequence_over_a_row_with_the_earlier_releases_whole_threshold_writes_once_at_the_first_command_and_records_no_change()
    {
        if ($this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('MySQL compares 1 and 1.0 as equal: see the MySQL test above.');
        }
        [$flowFile, $casesFile] = $this->siteFiles(1.0);
        $this->command('plexus:import', ['file' => $flowFile]);
        $this->writeAsEarlier();
        $changes = CaseChange::query()->count();
        $settings = SettingsChange::query()->count();
        [$text, $stamp, $hash] = $this->snapshot();
        $this->travel(5)->minutes();

        // The first command of the first pass writes once; the other five, and every command of the second pass, write nothing.
        foreach ([1, 2] as $pass) {
            foreach (['cases', 'import', 'cases'] as $index => $step) {
                $this->runStep($step, $flowFile, $casesFile);
                $at = "After {$step} of pass {$pass}";

                if ($pass === 1 && $index === 0) {
                    $this->assertSame(1.0, $this->stored()->groups->declining->threshold);
                    $this->assertNotSame($stamp, $this->updatedAt());
                    $healed = $this->snapshot();
                    $this->assertSame($hash, $healed[2]);
                    $this->assertSame($changes, $healed[3]);
                    $this->assertSame($settings, $healed[4]);
                    $this->travel(5)->minutes();
                } elseif ($this->storedKeyOrderIsKept()) {
                    $this->assertSame($healed, $this->snapshot(), "{$at}.");
                } else {
                    $this->assertSame([$healed[2], $healed[3], $healed[4]], array_slice($this->snapshot(), 2), "{$at}.");
                }
                $this->assertTheSiteSetIsWhole($at);
            }
        }
    }

    // What an evaluation does with them

    private function answer(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    public function test_a_passed_version_keeps_counting_after_its_set_is_healed_and_can_still_be_activated()
    {
        $version = $this->decide();
        $set = $this->fixture(1);
        $set['runs'] = 1;
        $this->plexus()->cases('decide', $set);
        $this->writeAsEarlier();
        $this->app->instance(Caller::class, new FakeCaller(
            $this->answer('decline'), $this->answer('decline'), $this->answer('decline'),
            $this->answer('answer', 'We build agent flows for Laravel.'), $this->answer('answer', 'A flow of 3 steps is quick.'),
        ));
        $evaluation = $this->app->make(Evaluator::class)->play($version);
        $this->assertSame('passed', $evaluation->status);
        $passedAt = $version->fresh()->passed_at;
        $this->assertNotNull($passedAt);

        $this->travel(5)->minutes();
        $this->plexus()->cases('decide', $set);
        $this->assertSame(1.0, $this->stored()->groups->declining->threshold);

        $flow = Flow::bySlug('decide');
        $version = $version->fresh();
        $this->assertSame($evaluation->getKey(), Evaluation::latestCounting($version)?->getKey());
        $this->assertTrue($evaluation->fresh()->counts($version));
        $this->assertSame('passed', $version->state);
        $this->assertEquals($passedAt, $version->passed_at);
        $this->assertSame($flow->cases_hash, $version->evaluation['cases_hash']);
        $this->assertNull($version->whyNotActivatable());
    }

    /** The documented strictness: a condition compares identically, so 2.0 is not 2 (docs/reference/node-types.md). */
    public function test_a_float_in_a_turn_does_not_meet_a_strict_condition_that_holds_the_same_whole_number_as_an_int_and_that_is_documented()
    {
        $file = ['plexus' => 1, 'flow' => ['slug' => 'strict', 'name' => 'Strict'], 'version' => ['note' => 'x', 'graph' => ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.chat'],
            ['id' => 'route', 'type' => 'condition', 'config' => ['cases' => [['port' => 'matched', 'path' => 'input.amount', 'equals' => 2]]]],
            ['id' => 'matched', 'type' => 'output', 'config' => ['text' => 'matched']],
            ['id' => 'other', 'type' => 'output', 'config' => ['text' => 'other']],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'route'],
            ['from' => 'route', 'port' => 'matched', 'to' => 'matched'],
            ['from' => 'route', 'port' => 'else', 'to' => 'other'],
        ]], 'knowledge' => []]];
        $version = $this->plexus()->import($file);
        $case = fn (string $id, int|float $amount) => [
            'id' => $id, 'group' => 'g',
            'turns' => [['text' => 'x', 'amount' => $amount]],
            'checks' => [['use' => 'ends_at', 'node' => 'matched']],
            'good' => [['ended_at' => 'matched']],
            'bad' => [['ended_at' => 'other']],
        ];
        $this->plexus()->cases('strict', ['runs' => 1, 'groups' => ['g' => ['kind' => 'quality', 'threshold' => 0.5]], 'cases' => [$case('as-int', 2), $case('as-float', 2.0)]]);
        $this->assertSame(2.0, $this->stored('strict')->cases[1]->turns[0]->amount);

        $this->app->make(Evaluator::class)->play($version);

        $results = DB::table('plexus_evaluation_results')->orderBy('id')->pluck('result', 'case_id')->all();
        $this->assertSame(['as-int' => 'pass', 'as-float' => 'warn'], $results);
    }

    // Fails without: a turn that gives nothing refused, or played as anything but an empty input
    public function test_a_case_whose_turn_gives_nothing_is_played_with_an_empty_input(): void
    {
        $version = $this->plexus()->import(['plexus' => 1, 'flow' => ['slug' => 'bare', 'name' => 'Bare'], 'version' => ['note' => 'x', 'graph' => ['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'said', 'type' => 'output', 'config' => ['text' => 'said']],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'said']]], 'knowledge' => []]]);
        $case = ['id' => 'nothing', 'group' => 'g', 'turns' => [[]], 'checks' => [['use' => 'ends_at', 'node' => 'said']], 'good' => [['ended_at' => 'said']], 'bad' => [['ended_at' => 'other']]];
        $this->plexus()->cases('bare', ['runs' => 1, 'groups' => ['g' => ['kind' => 'quality']], 'cases' => [$case]]);

        $this->app->make(Evaluator::class)->play($version);

        $this->assertSame(['pass'], DB::table('plexus_evaluation_results')->pluck('result')->all());
        $this->assertSame([[]], Run::query()->get()->pluck('input')->all());
    }

    // The dashboard

    public function test_the_dashboards_case_save_keeps_the_floats_of_the_other_cases_and_stores_what_the_page_sent_for_its_own()
    {
        $this->decide();
        $set = $this->fixture();
        $set['cases'][2]['turns'] = [['text' => 'What do you build?', 'amount' => 2.0]];
        $set['cases'][3]['turns'] = [['text' => 'How long does a flow of 3 steps take?', 'amount' => 2.0]];
        $this->plexus()->cases('decide', $set);
        $changes = CaseChange::query()->count();
        $case = $set['cases'][3];
        $case['turns'][0]['amount'] = 2;

        $this->putJson('/plexus/api/flows/decide/cases/answering-2', ['case' => $case, 'stamp' => Flow::bySlug('decide')->cases_hash])->assertOk();

        $stored = $this->stored()->cases;
        $this->assertSame(2.0, $stored[2]->turns[0]->amount);
        if (! $this->databaseComparesNumbersByValue()) {
            $this->assertSame(2, $stored[3]->turns[0]->amount);
        }
        $this->assertSame($changes, CaseChange::query()->count());
    }

    // Fails without: a turn that gives nothing is stored and sent as [], which the page's text box would show
    public function test_a_turn_that_gives_nothing_is_saved_and_read_back_as_an_object(): void
    {
        $this->decide();
        $this->plexus()->cases('decide', $this->fixture());
        $case = $this->fixture()['cases'][3];
        $case['turns'] = [new \stdClass];
        $case['checks'] = [['use' => 'ends_at', 'node' => 'answered']];
        $case['bad'] = [['ended_at' => 'declined']];

        $this->putJson('/plexus/api/flows/decide/cases/answering-2', ['case' => $case, 'stamp' => Flow::bySlug('decide')->cases_hash])->assertOk();

        $this->assertEquals([new \stdClass], $this->stored()->cases[3]->turns);
        $read = json_decode($this->getJson('/plexus/api/flows/decide/cases')->assertOk()->getContent(), false);
        $this->assertEquals([new \stdClass], $read->set->cases[3]->turns);
    }

    // The files

    public function test_the_console_prints_a_stored_set_that_is_not_an_array_as_it_is_stored_and_does_not_throw()
    {
        $this->decide();

        foreach (['"x"', '5'] as $text) {
            DB::table('plexus_flows')->where('slug', 'decide')->update(['cases' => $text]);

            $this->assertSame(0, Artisan::call('plexus:cases', ['flow' => 'decide']), $text);
            $this->assertSame($text, trim(Artisan::output()), $text);
        }
    }

    public function test_the_printed_cases_and_the_export_write_an_empty_judge_options_as_an_object_and_a_whole_threshold_as_it_was_printed_and_the_hash_is_the_same()
    {
        $version = $this->decide();
        $set = $this->fixture(1);
        $set['judge'] = self::JUDGE + ['options' => []];
        $this->plexus()->cases('decide', $set);
        $plain = Flow::bySlug('decide')->cases;
        $hash = Portable::hash($version->graph, $version->knowledge, $plain);

        $printed = $this->command('plexus:cases', ['flow' => 'decide']);
        $out = $this->dir.'/out.json';
        $this->command('plexus:cases', ['flow' => 'decide', '--out' => $out]);
        $exported = $this->command('plexus:export', ['flow' => 'decide']);

        foreach (['printed' => $printed, '--out' => (string) file_get_contents($out), 'export' => $exported] as $where => $text) {
            $this->assertMatchesRegularExpression('/"options":\s*\{\}/', $text, $where);
            $this->assertMatchesRegularExpression('/"threshold":\s*1(?![.\d])/', $text, $where);
            $this->assertDoesNotMatchRegularExpression('/"threshold":\s*1\.0/', $text, $where);
        }
        $this->assertSame($hash, json_decode($exported, true)['hash']);
        $this->assertSame($plain['judge']['options'], []);
    }

    public function test_an_export_taken_back_in_memory_with_an_empty_judge_options_still_takes_its_cases()
    {
        $version = $this->decide();
        $set = $this->fixture();
        $set['judge'] = self::JUDGE + ['options' => []];
        $this->plexus()->cases('decide', $set);
        $stored = Flow::bySlug('decide')->cases;
        $file = $this->app->make(Portable::class)->export($version->fresh());
        $this->assertInstanceOf(\stdClass::class, $file['cases']['judge']['options']);
        Flow::bySlug('decide')->delete();

        $this->app->make(Portable::class)->import($file);

        $this->assertEquals($stored, Flow::bySlug('decide')->cases);
        $this->assertInstanceOf(\stdClass::class, $this->stored()->judge->options);
    }

    public function test_the_written_form_of_a_set_changes_no_number_and_no_list()
    {
        $set = CaseSet::written(['judge' => ['options' => []], 'groups' => ['a' => ['threshold' => 1.0]], 'cases' => [['turns' => [['ready' => []]], 'good' => [['earlier' => [[], ['text' => 'x']]]]]]]);

        $this->assertSame('{"judge":{"options":{}},"groups":{"a":{"threshold":1.0}},"cases":[{"turns":[{"ready":[]}],"good":[{"earlier":[{},{"text":"x"}]}]}]}', json_encode($set, JSON_PRESERVE_ZERO_FRACTION));
    }
}
