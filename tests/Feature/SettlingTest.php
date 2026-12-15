<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Tests\Support\RecordsChecks;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * How a version's mark is settled: after an import's own commit, and (below) under the version's row.
 */
class SettlingTest extends TestCase
{
    use RecordsChecks;
    use RefreshDatabase;

    private ?string $path = null;

    /** @var list<int> the levels noted while recordedDecide() played the version and settled it */
    private array $playLevels = [];

    protected function tearDown(): void
    {
        if ($this->path !== null && file_exists($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    private function portable(): Portable
    {
        return $this->app->make(Portable::class);
    }

    private function decide(string $kind, string $text = ''): AgentResult
    {
        return new AgentResult('', ['kind' => $kind, 'lang' => 'en', 'text' => $text], [], 'stop', new Usage('anthropic', 'm1', 10, 5));
    }

    /** The decide flow imported, its cases played rightly: the version is passed. Returns [version, file]. */
    private function passedWithItsFile(): array
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $set['runs'] = 1;
        $plexus->cases('decide', $set);
        $this->app->instance(Caller::class, new FakeCaller(
            $this->decide('decline'), $this->decide('decline'), $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->decide('answer', 'A flow of 3 steps is quick.'),
        ));
        $this->app->make(Evaluator::class)->play($version);
        $this->assertSame('passed', $version->fresh()->state);

        return [$version, json_decode(json_encode($this->portable()->export($version->fresh())), true)];
    }

    /** What the import sent, in order: its evaluation's insert, each commit that closes it, and the version's mark. */
    private function eventsOf(\Closure $import): array
    {
        $connection = DB::connection(config('plexus.connection'));
        $events = [];
        DB::listen(function (QueryExecuted $query) use (&$events, $connection) {
            if (preg_match('/^\s*insert into ["`]?plexus_evaluations["`]?/i', $query->sql)) {
                $events[] = ['evaluation insert', $connection->transactionLevel()];
            } elseif (preg_match('/^\s*update ["`]?plexus_versions["`]?.*passed_at/is', $query->sql)) {
                $events[] = ['mark', $connection->transactionLevel()];
            }
        });
        Event::listen(TransactionCommitted::class, function (TransactionCommitted $event) use (&$events) {
            $events[] = ['commit', $event->connection->transactionLevel()];
        });

        $import();

        return $events;
    }

    public function test_an_imports_carried_pass_marks_its_version_after_the_imports_commit(): void
    {
        [, $file] = $this->passedWithItsFile();
        Flow::first()->delete();
        $before = DB::connection(config('plexus.connection'))->transactionLevel();

        $report = null;
        $events = $this->eventsOf(function () use ($file, &$report) {
            $report = $this->portable()->importWith($file);
        });

        $closing = array_values(array_filter($events, fn (array $event) => $event[0] !== 'commit' || $event[1] === $before));
        // The settle's own transaction commits after the mark: what is asked is that the import's commit comes before it.
        $this->assertSame(['evaluation insert', 'commit', 'mark'], array_column(array_slice($closing, 0, 3), 0), 'The mark is written after the import closed its transaction.');
        $this->assertGreaterThan($before, $closing[0][1]);
        // Written in the settle's own transaction, one level above the one the import came back to.
        $this->assertSame($before + 1, $closing[2][1]);
        $this->assertCount(4, $report);
        $this->assertSame('passed', $report[0]->fresh()->state);
        $this->assertNull($report[1]);
        $this->assertSame([], $report[2]);
        $this->assertTrue($report[3]);
    }

    public function test_an_import_returns_a_version_whose_mark_reads_passed_from_a_fresh_model_by_every_entry_that_carries(): void
    {
        [, $file] = $this->passedWithItsFile();

        // Portable::importWith(), and Plexus::import() through Portable::import().
        Flow::first()->delete();
        $returned = $this->portable()->importWith($file)[0];
        $this->assertSame('passed', Version::find($returned->getKey())->state);
        $this->assertNotNull(Version::find($returned->getKey())->passed_at);

        Flow::first()->delete();
        $returned = $this->app->make(Plexus::class)->import($file);
        $this->assertSame('passed', Version::find($returned->getKey())->state);
        $this->assertNotNull(Version::find($returned->getKey())->passed_at);

        // The console's plexus:import.
        Flow::first()->delete();
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, json_encode($file));
        $this->assertSame(0, Artisan::call('plexus:import', ['file' => $this->path]));
        $this->assertSame('passed', Version::sole()->state);
        $this->assertNotNull(Version::sole()->passed_at);
        $this->assertSame(Evaluation::sole()->getKey(), Version::sole()->evaluation['evaluation']);
    }

    public function test_an_import_whose_carried_evaluation_does_not_count_settles_nothing(): void
    {
        [$version, $file] = $this->passedWithItsFile();
        // A draft that a counting pass is stored for (one a settle would mark), and a file whose evaluation is refused.
        $version->fresh()->update(['evaluation' => null, 'passed_at' => null, 'state' => 'draft']);
        $file['evaluation']['finished_at'] = now()->addHours(2)->toIso8601String();
        unset($file['hash']);

        $marks = [];
        DB::listen(function (QueryExecuted $query) use (&$marks) {
            if (preg_match('/^\s*update ["`]?plexus_versions["`]?/i', $query->sql)) {
                $marks[] = $query->sql;
            }
        });

        [$imported, $line] = $this->portable()->importReport($file);

        $this->assertSame('The carried evaluation does not count: its finished_at is in the future.', $line);
        $this->assertSame([], $marks);
        $this->assertSame('draft', $imported->fresh()->state);
        $this->assertNull($imported->fresh()->passed_at);
    }

    /** The decide flow imported and played rightly (one run per case): the version is marked passed. */
    private function playedDecide(): Version
    {
        return $this->passedWithItsFile()[0]->fresh();
    }

    /** A failure that counts, later than the pass: stored as a process killed before it settled would leave it. */
    private function laterFailure(): Evaluation
    {
        $failure = Evaluation::sole()->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()]);
        $failure->save();

        return $failure;
    }

    // Fails without: setRawAttributes() from the locked row in reconcile() (the stale model reads no mark and changes nothing).
    public function test_a_stale_model_is_settled_by_the_row_as_stored(): void
    {
        $version = $this->playedDecide();
        $this->laterFailure();
        $this->assertNotNull(Version::find($version->getKey())->reconcile());
        $this->assertSame('draft', $version->fresh()->state);

        $stale = Version::find($version->getKey());
        $this->assertNull($stale->passed_at);
        // Another settle, one that read before the failure, marks the row again.
        $evaluation = Evaluation::oldest('id')->first();
        Version::find($version->getKey())->markPassed([
            'hash' => $evaluation->version_hash, 'passed' => true, 'evaluation' => $evaluation->getKey(),
            'cases_hash' => $evaluation->cases_hash, 'gate' => $evaluation->gate, 'runs' => $evaluation->runs,
        ]);
        $this->assertSame('passed', $version->fresh()->state);

        $line = $stale->reconcile();

        $this->assertSame('The version was passed and is a draft again: its latest evaluation failed.', $line);
        $this->assertNull($version->fresh()->passed_at);
        $this->assertSame('draft', $version->fresh()->state);
    }

    // Fails without: the locking read that opens a settle's transaction (the first select names plexus_evaluations);
    // without lockForUpdate() alone, on MariaDB and MySQL only (SQLite cannot tell).
    public function test_a_settle_reads_the_versions_row_before_any_evaluation(): void
    {
        $version = $this->playedDecide();
        $this->laterFailure();
        $model = Version::find($version->getKey());
        $selects = [];
        DB::listen(function (QueryExecuted $query) use (&$selects) {
            // The flow is read ahead of the row, for its cases.
            if (preg_match('/^\s*select\b(?!.*plexus_flows)/i', $query->sql)) {
                $selects[] = $query;
            }
        });

        $model->reconcile();

        $first = $selects[0];
        $this->assertMatchesRegularExpression('/\bplexus_versions\b/', $first->sql);
        $this->assertDoesNotMatchRegularExpression('/\bplexus_evaluations\b/', $first->sql);
        $this->assertContains($version->getKey(), $first->bindings);
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->assertStringContainsStringIgnoringCase('for update', $first->sql);
        }
    }

    /** The decide flow with the check that records in every case, played rightly: the version is marked passed. */
    private function recordedDecide(): Version
    {
        $version = $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->app->make(Plexus::class)->cases('decide', $this->recording(['runs' => 1] + json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true)));
        $this->app->instance(Caller::class, new FakeCaller(
            $this->decide('decline'), $this->decide('decline'), $this->decide('decline'),
            $this->decide('answer', 'We build agent flows for Laravel.'), $this->decide('answer', 'A flow of 3 steps is quick.'),
        ));
        $this->playLevels = $this->checkLevelsOf(fn () => $this->app->make(Evaluator::class)->play($version));
        $this->assertSame('passed', $version->fresh()->state);

        return $version->fresh();
    }

    // Fails without: reconcile() reading the flow's cases before its transaction
    public function test_a_settle_calls_no_check_under_the_versions_row(): void
    {
        $version = $this->recordedDecide();
        $own = [PlexusConfig::db()->transactionLevel()];
        $this->assertSame($own, array_values(array_unique($this->playLevels)));

        $levels = $this->checkLevelsOf(fn () => $this->assertNull($version->reconcile()));
        $this->assertSame($own, array_values(array_unique($levels)));

        $levels = $this->checkLevelsOf(fn () => $version->activate());
        $this->assertSame($own, array_values(array_unique($levels)));
    }

    // Fails without: the cases_hash under the row compared with the column read beside the set, not with hash()
    public function test_a_settle_of_cases_whose_stored_hash_is_not_their_own_calls_no_check_under_the_row(): void
    {
        $version = $this->recordedDecide();
        // As MySQL leaves a set with a number it gives back otherwise, such as 1e25.
        DB::connection(config('plexus.connection'))->table('plexus_flows')->update(['cases_hash' => str_repeat('a', 64)]);
        $once = count($this->checkLevelsOf(fn () => Flow::sole()->caseSet($this->app->make(Registry::class))));

        $levels = $this->checkLevelsOf(fn () => $this->assertNull($version->reconcile()));

        $this->assertSame(array_fill(0, $once, PlexusConfig::db()->transactionLevel()), $levels);
    }

    // Fails without: the flow's cases_hash read again under the version's row, and the cases with it where it differs
    public function test_a_settle_whose_cases_changed_between_its_read_and_its_lock_decides_under_the_set_stored_now(): void
    {
        $version = $this->recordedDecide();
        $flow = Flow::sole();
        $others = CaseSet::fromArray(['runs' => 2] + $flow->cases, $this->app->make(Registry::class));
        // It counts under the set the other stores and not under the one the settle reads first.
        Evaluation::sole()->replicate()->fill(['status' => 'failed', 'runs' => 2, 'cases_hash' => $others->hash(), 'finished_at' => now()->addHour()])->save();
        $this->assertNull(Version::find($version->getKey())->reconcile());
        $this->atNextCheck = fn () => DB::connection(config('plexus.connection'))->table('plexus_flows')->where('id', $flow->getKey())
            ->update(['cases' => json_encode($others->toArray(), JSON_PRESERVE_ZERO_FRACTION), 'cases_hash' => $others->hash()]);

        $line = Version::find($version->getKey())->reconcile();

        $this->assertSame('The version was passed and is a draft again: its latest evaluation failed.', $line);
        $this->assertSame(['draft', null], [$version->fresh()->state, $version->fresh()->passed_at]);
    }

    // Fails without: reconcile() answering for cases that do not read before it takes a row, from the row as stored
    public function test_a_settle_of_cases_that_do_not_read_here_says_so_and_calls_no_check_under_the_row(): void
    {
        $version = $this->recordedDecide();
        $this->laterFailure();
        Exceptions::fake();
        $stale = Version::find($version->getKey());
        $stale->setRawAttributes(['passed_at' => null, 'evaluation' => null] + $stale->getAttributes(), true);
        $this->atNextCheck = fn () => throw new \RuntimeException('The host broke.');
        $begun = 0;
        Event::listen(TransactionBeginning::class, function () use (&$begun) {
            $begun++;
        });

        $levels = $this->checkLevelsOf(fn () => $this->assertSame(Version::CASES_UNREADABLE, $stale->reconcile()));

        $this->assertSame([PlexusConfig::db()->transactionLevel()], $levels);
        $this->assertSame(0, $begun);
        $this->assertSame(Version::CASES_UNREADABLE, $stale->reconciled);
        $this->assertNotNull($stale->passed_at, 'The model holds the mark as it is stored.');
        $this->assertSame('passed', $version->fresh()->state);
        Exceptions::assertReportedCount(1);
    }

    /** @return list<string> the table and the columns of each select $work sends, as `plexus_flows: cases_hash` */
    private function selectsOf(\Closure $work): array
    {
        $selects = [];
        DB::listen(function (QueryExecuted $query) use (&$selects) {
            if (preg_match('/^\s*select (.+?) from ["`]?(\w+)/i', $query->sql, $parts) === 1) {
                $selects[] = $parts[2].': '.str_replace(['"', '`'], '', $parts[1]);
            }
        });
        $work();

        return $selects;
    }

    // Fails without: the cases_hash compared once the version's row is held, and the flow's cases read before it
    public function test_a_settle_reads_the_cases_before_the_row_and_compares_their_hash_under_it(): void
    {
        $version = $this->recordedDecide();

        $selects = $this->selectsOf(fn () => $version->reconcile());

        $this->assertSame(['plexus_flows: *', 'plexus_versions: *', 'plexus_flows: cases_hash', 'plexus_evaluations: *'], $selects);
    }

    // Fails without: the version's row taken first in a caller's transaction on Plexus's connection
    public function test_a_settle_in_a_callers_transaction_takes_the_row_before_it_reads_the_cases(): void
    {
        $version = $this->recordedDecide();

        $selects = $this->selectsOf(fn () => DB::transaction(fn () => $version->reconcile()));

        $this->assertSame(['plexus_versions: *', 'plexus_flows: *', 'plexus_evaluations: *'], $selects);
    }

    // Fails without: the caller's transactions looked for on Plexus's connection alone
    public function test_a_settle_in_a_transaction_of_another_connection_calls_no_check_under_the_row(): void
    {
        $version = $this->recordedDecide();
        config(['database.connections.another' => config('database.connections.'.config('database.default'))]);
        DB::connection('another')->beginTransaction();

        $levels = $this->checkLevelsOf(fn () => $version->reconcile());
        DB::connection('another')->rollBack();

        $this->assertSame([PlexusConfig::db()->transactionLevel()], array_values(array_unique($levels)));
    }

    // Fails without: reconcile() putting the stored row in the model where the flow has no cases
    public function test_a_settle_of_a_flow_with_no_cases_leaves_the_mark_and_gives_the_model_the_row_as_stored(): void
    {
        $version = $this->playedDecide();
        $stale = Version::find($version->getKey());
        $stale->setRawAttributes(['passed_at' => null, 'evaluation' => null] + $stale->getAttributes(), true);
        Flow::sole()->update(['cases' => null]);

        $this->assertNull($stale->reconcile());

        $this->assertNotNull($stale->passed_at);
        $this->assertSame('passed', $version->fresh()->state);
    }

    // Fails without: the flow's id taken from the stored row where the model was read without it
    public function test_a_settle_of_a_model_read_without_its_flow_takes_the_mark_as_any_other(): void
    {
        $version = $this->playedDecide();
        $this->laterFailure();

        $line = Version::select(['id', 'number'])->find($version->getKey())->reconcile();

        $this->assertSame('The version was passed and is a draft again: its latest evaluation failed.', $line);
        $this->assertNull($version->fresh()->passed_at);
    }
}
