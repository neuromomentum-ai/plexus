<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * How a version's mark is settled: after an import's own commit, and (below) under the version's row.
 */
class SettlingTest extends TestCase
{
    use RefreshDatabase;

    private ?string $path = null;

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

    // Fails without: the locking read at the head of reconcile() (the first select names plexus_flows); without
    // lockForUpdate() alone, on MariaDB and MySQL only (SQLite cannot tell).
    public function test_a_settle_reads_the_versions_row_before_any_evaluation(): void
    {
        $version = $this->playedDecide();
        $this->laterFailure();
        $model = Version::find($version->getKey());
        $selects = [];
        DB::listen(function (QueryExecuted $query) use (&$selects) {
            if (preg_match('/^\s*select\b/i', $query->sql)) {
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
}
