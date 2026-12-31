<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Dashboard\OfferWriting;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * Saves of an offer beside another session. PostgreSQL holds the lock of all offers on the row of the flow with the
 * lowest id; MySQL holds none, and a save waits there for the rows the other holds. No RefreshDatabase.
 */
class OfferSessionsTest extends TestCase
{
    use TwoSessions;
    use WithoutSkillsMigration;

    private const TOOL = ['name' => 'news', 'text' => 'Tells the news.'];

    private const WHEN = ['since' => '2026-12-30T08:00:00Z', 'by' => null];

    private const TAKEN = 'Another flow is offered as news.';

    private const LOCK_OF_OFFERS = ['select id from plexus_flows order by id limit 1 for update', []];

    protected function setUp(): void
    {
        parent::setUp();

        $this->twoSessionsOnly('pgsql');
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        DB::purge('plexus_other');
        $connection = DB::connection(config('plexus.connection'));
        // A test skipped on SQLite migrated nothing.
        if ($connection->getDriverName() !== 'sqlite') {
            $connection->table('plexus_flows')->update(['active_version_id' => null]);
            $connection->table('plexus_waits')->delete();
            foreach (self::PLEXUS_TABLES as $table) {
                $connection->table($table)->delete();
            }
        }

        TestCase::tearDown();
    }

    private function flow(string $slug, array $settings = []): Flow
    {
        return Flow::create(['slug' => $slug, 'name' => ucfirst($slug), 'settings' => $settings]);
    }

    /**
     * Runs $save while another session holds what $holds take for two seconds, then runs $writes and commits.
     *
     * @return array{0: mixed, 1: float, 2: string} what $save answered, how long it took, the other's errors
     */
    private function whileHeld(array $holds, array $writes, \Closure $save): array
    {
        $lists = [json_encode($holds), json_encode($writes)];
        [$process, $pipes, $first] = $this->startProcess('another-write.php', '2', ...$lists);
        try {
            $held = 'held'.str_repeat(' 1', count($holds));
            $this->assertSame($held, $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            $answer = $save();

            return [$answer, microtime(true) - $started, $this->processErrors($pipes)];
        } finally {
            $this->endProcess($process, $pipes);
        }
    }

    private function offer(Flow $flow, ?array $tool = self::TOOL): array
    {
        return app(OfferWriting::class)->save($flow, $tool, OfferWriting::stamp($flow), null);
    }

    /** @return list<string> what the model's own save of the offer is refused with */
    private function saved(Flow $flow): array
    {
        try {
            $flow->update(['settings' => ['tool' => self::TOOL + self::WHEN]]);
        } catch (InvalidSettings $invalid) {
            return $invalid->problems();
        }

        return [];
    }

    /** @return array{0: Flow, 1: Flow} a flow to save and another, neither the one whose row is the lock */
    private function two(): array
    {
        $this->flow('first');

        return [$this->flow('decide'), $this->flow('other')];
    }

    private function ownRow(Flow $flow): array
    {
        return ['select id from plexus_flows where id = ? for update', [$flow->getKey()]];
    }

    private function givesTheName(Flow $other): array
    {
        $settings = json_encode(['tool' => self::TOOL + self::WHEN]);

        return ['update plexus_flows set settings = ? where id = ?', [$settings, $other->getKey()]];
    }

    // Fails without: the lock of the offers, in OfferWriting or the guard; with neither, PostgreSQL stores a twin.
    public function test_a_save_beside_one_of_the_same_name_is_refused_beside_the_name(): void
    {
        [$flow, $other] = $this->two();

        $holds = [self::LOCK_OF_OFFERS, $this->ownRow($other)];
        $writes = [$this->givesTheName($other)];

        [$answer, $elapsed, $errors] = $this->whileHeld($holds, $writes, fn () => $this->offer($flow));

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the lock of the offers: '.$errors);
        $this->assertSame([422, ['problems' => ['name' => [self::TAKEN]]]], $answer);
    }

    // Fails without: Offer::hold in the model's guard, which is all that plexus:settings and a host's own code meet.
    public function test_a_save_of_the_model_beside_one_of_the_same_name_is_refused(): void
    {
        [$flow, $other] = $this->two();

        $holds = [self::LOCK_OF_OFFERS, $this->ownRow($other)];
        $writes = [$this->givesTheName($other)];

        [$answer, $elapsed, $errors] = $this->whileHeld($holds, $writes, fn () => $this->saved($flow));

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the lock of the offers: '.$errors);
        $this->assertSame([self::TAKEN], $answer);
    }

    // Fails without: one row as the lock of all offers, since a read cannot wait for a row not yet committed.
    public function test_a_save_beside_a_flow_being_made_with_the_same_name_is_refused(): void
    {
        [$flow] = $this->two();
        $sql = 'insert into plexus_flows (slug, name, settings) values (?, ?, ?)';
        $made = [$sql, ['made', 'Made', json_encode(['tool' => self::TOOL + self::WHEN])]];

        $holds = [self::LOCK_OF_OFFERS, $made];

        [$answer, $elapsed, $errors] = $this->whileHeld($holds, [], fn () => $this->saved($flow));

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the lock of the offers: '.$errors);
        $this->assertSame([self::TAKEN], $answer);
    }

    // Fails without: OfferWriting trying again where MySQL ends one of two saves that wait for each other.
    public function test_two_saves_of_one_name_at_once_store_it_once(): void
    {
        [$flow, $other] = $this->two();
        $arguments = [(string) $other->getKey(), json_encode(self::TOOL)];
        [$process, $pipes, $first] = $this->startProcess('another-offer.php', ...$arguments);
        try {
            $this->assertSame('held', $first, 'The other process: '.$this->processErrors($pipes));

            $answers = [$this->offer($flow), json_decode((string) fgets($pipes[1]), true)];
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }

        usort($answers, fn (?array $a, ?array $b) => $a[0] <=> $b[0]);
        $this->assertSame([200, 422], array_column($answers, 0), $errors);
        $this->assertSame(['problems' => ['name' => [self::TAKEN]]], $answers[1][1]);
        $names = Flow::query()->get()->map(fn (Flow $stored) => $stored->setting('tool.name'))->filter();
        $this->assertSame(['news'], $names->values()->all());
    }

    private function imported(string $slug): Version
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['flow'] = ['slug' => $slug, 'name' => ucfirst($slug)];

        return $this->app->make(Plexus::class)->import($file);
    }

    // Fails without: no lock of a flow's row that foreign keys wait for, neither on PostgreSQL nor on MySQL.
    public function test_a_run_is_stored_while_an_offer_is_being_saved(): void
    {
        $first = $this->imported('first');
        $busy = $this->imported('busy');
        $flow = $this->flow('decide');
        $pg = DB::connection()->getDriverName() === 'pgsql';
        $other = $this->otherSession();
        $other->statement($pg ? "set lock_timeout = '1s'" : 'set session innodb_lock_wait_timeout = 1');

        DB::beginTransaction();
        try {
            $this->assertSame(200, $this->offer($flow)[0]);
            // The first flow is the one whose row is the lock on PostgreSQL.
            foreach ([$busy, $first] as $version) {
                $other->table('plexus_runs')->insert([
                    'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'api',
                    'status' => 'running', 'input' => '{}', 'started_at' => now(),
                ]);
            }
        } finally {
            DB::rollBack();
        }

        $this->assertSame(2, DB::table('plexus_runs')->count());
    }

    // Fails without: no exclusive lock of a flow's row on MySQL. With one, a caller's wait and then the lowest flow's
    // cross a new name of the caller, and one of the two is rolled back.
    public function test_a_new_name_beside_the_waits_of_a_caller_and_a_called_flow_ends_with_both_done(): void
    {
        $called = $this->imported('first');
        $caller = $this->imported('busy');
        $sql = 'insert into plexus_waits (run_id, flow_id, node_id, step, kind, round) values (?, ?, ?, 1, ?, 1)';
        $waits = fn (Version $version) => [$sql, [
            DB::table('plexus_runs')->insertGetId([
                'flow_id' => $version->flow_id, 'version_id' => $version->getKey(), 'triggered_by' => 'api',
                'status' => 'waiting', 'input' => '{}', 'started_at' => now(),
            ]), $version->flow_id, 'ask', 'person',
        ]];
        $lists = [json_encode([$waits($caller)]), json_encode([$waits($called)])];
        [$process, $pipes, $first] = $this->startProcess('another-write.php', '2', ...$lists);
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $refused = $this->saved($caller->flow);
            // Both read to their end, which is the other process's.
            stream_get_contents($pipes[1]);
            $errors = trim((string) stream_get_contents($pipes[2]));
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertSame([[], ''], [$refused, $errors]);
        $this->assertSame(2, DB::table('plexus_waits')->count());
    }

    // Fails without: the lock of all offers taken only for a name the flow does not hold already.
    public function test_stopping_an_offer_or_editing_its_text_waits_for_no_other_save(): void
    {
        $this->flow('first');
        $flow = $this->flow('decide', ['tool' => self::TOOL + self::WHEN]);

        [$answers, $elapsed, $errors] = $this->whileHeld([self::LOCK_OF_OFFERS], [], fn () => [
            $this->offer($flow, ['name' => 'news', 'text' => 'Other words.'])[0],
            $this->offer($flow->fresh(), null)[0],
        ]);

        $this->assertSame([200, 200], $answers, $errors);
        $this->assertLessThan(1.5, $elapsed, 'The saves waited for the lock of the offers.');
    }

    // Fails without: the guard leaving alone a name that did not change.
    public function test_a_save_of_the_fences_of_an_offered_flow_waits_for_no_other_save(): void
    {
        $this->flow('first');
        $flow = $this->flow('decide', ['tool' => self::TOOL + self::WHEN]);

        [$answer, $elapsed, $errors] = $this->whileHeld(
            [self::LOCK_OF_OFFERS],
            [],
            fn () => app(FenceWriting::class)->save($flow, ['time_limit' => 60], FenceWriting::stamp($flow)),
        );

        $this->assertSame(200, $answer[0], $errors);
        $this->assertLessThan(1.5, $elapsed, 'The save of the fences waited for the lock of the offers.');
    }
}
