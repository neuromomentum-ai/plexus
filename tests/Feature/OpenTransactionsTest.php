<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Support\OpenTransactions;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * What waits for open transactions, on the manager an application has. RefreshDatabase puts another in its place, which
 * takes the end of a savepoint for the end of the whole on a connection it does not wrap.
 */
class OpenTransactionsTest extends TestCase
{
    /** @var list<string> what was called, in order: `committed`, or the connection that rolled back */
    private array $called = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.another' => config('database.connections.testing')]);
    }

    private function wait(array $open): void
    {
        OpenTransactions::after($open, function () {
            $this->called[] = 'committed';
        }, function (string $connection) {
            $this->called[] = $connection;
        });
    }

    // Fails without: the call of after() itself where nothing is open
    public function test_with_none_open_it_is_called_at_once(): void
    {
        $this->assertSame([], OpenTransactions::all());

        $this->wait(OpenTransactions::all());

        $this->assertSame(['committed'], $this->called);
    }

    // Fails without: the count of the commits still to come
    public function test_it_is_called_at_the_last_commit_of_two_connections(): void
    {
        DB::beginTransaction();
        DB::connection('another')->beginTransaction();
        $this->wait(OpenTransactions::all());

        DB::connection('another')->commit();
        $this->assertSame([], $this->called);

        DB::commit();
        $this->assertSame(['committed'], $this->called);
    }

    // Fails without: the count of the commits still to come (both levels' callbacks are called at the outer commit)
    public function test_a_savepoint_and_its_outer_both_committed_call_once_at_the_outer_commit(): void
    {
        DB::beginTransaction();
        DB::beginTransaction();
        $this->wait(OpenTransactions::all());

        DB::commit();
        $this->assertSame([], $this->called);

        DB::commit();
        $this->assertSame(['committed'], $this->called);
    }

    // Fails without: the callback for a rollback
    public function test_a_rollback_of_one_calls_back_once_with_its_connection_and_never_commits(): void
    {
        DB::beginTransaction();
        DB::connection('another')->beginTransaction();
        $this->wait(OpenTransactions::all());

        DB::connection('another')->rollBack();
        $this->assertSame(['another'], $this->called);

        DB::commit();
        $this->assertSame(['another'], $this->called);
    }

    // Fails without: the condition that nothing was called yet, in the callback for a rollback
    public function test_two_levels_rolled_back_together_call_back_once(): void
    {
        DB::beginTransaction();
        DB::beginTransaction();
        $this->wait(OpenTransactions::all());

        DB::rollBack(0);

        $this->assertSame(['testing'], $this->called);
    }

    // Fails without: the callback for a rollback
    public function test_a_savepoint_rolled_back_calls_back_at_once_and_its_outers_commit_calls_nothing(): void
    {
        DB::beginTransaction();
        DB::beginTransaction();
        $this->wait(OpenTransactions::all());

        DB::rollBack();
        $this->assertSame(['testing'], $this->called);

        DB::commit();
        $this->assertSame(['testing'], $this->called);
    }

    // Fails without: the callback for a rollback on each outer, where Laravel does not tell a committed savepoint of it
    public function test_a_savepoint_waited_for_alone_and_committed_is_rolled_back_with_its_outer(): void
    {
        DB::beginTransaction();
        DB::beginTransaction();
        $this->wait([OpenTransactions::innermostOn('testing')]);

        DB::commit();
        $this->assertSame([], $this->called);

        DB::rollBack();
        $this->assertSame(['testing'], $this->called);
    }

    // Fails without: the call at the commit (the savepoint's own callbacks are called at its outer's)
    public function test_a_savepoint_waited_for_alone_is_committed_with_its_outer(): void
    {
        DB::beginTransaction();
        DB::beginTransaction();
        $this->wait([OpenTransactions::innermostOn('testing')]);

        DB::commit();
        $this->assertSame([], $this->called);

        DB::commit();
        $this->assertSame(['committed'], $this->called);
    }

    // Fails without: waiting for the transactions given alone (asked for anew at the commit, the later one is open)
    public function test_a_transaction_opened_since_is_not_waited_for(): void
    {
        DB::beginTransaction();
        $this->wait(OpenTransactions::all());
        DB::connection('another')->beginTransaction();

        DB::commit();
        $this->assertSame(['committed'], $this->called);

        DB::connection('another')->rollBack();
        $this->assertSame(['committed'], $this->called);
    }

    // Fails without: the call at once where nothing is open (the transaction whose commit calls it is open no more)
    public function test_asked_inside_a_callback_of_a_commit_it_waits_for_what_is_still_open(): void
    {
        DB::connection('another')->beginTransaction();
        DB::beginTransaction();
        DB::beginTransaction();
        DB::afterCommit(fn () => $this->wait(OpenTransactions::all()));

        DB::commit();
        DB::commit();
        $this->assertSame([], $this->called);

        DB::connection('another')->afterCommit(fn () => $this->wait(OpenTransactions::all()));
        DB::connection('another')->commit();
        $this->assertSame(['committed', 'committed'], $this->called);
    }

    // Fails without: letting out what $committed throws
    public function test_what_is_thrown_at_the_commit_comes_out_of_it(): void
    {
        DB::beginTransaction();
        OpenTransactions::after(OpenTransactions::all(), fn () => throw new RuntimeException('At the commit.'));

        $this->expectExceptionMessage('At the commit.');
        DB::commit();
    }

    // Fails without: letting out what $rolledBack throws
    public function test_what_is_thrown_at_the_rollback_comes_out_of_it(): void
    {
        DB::beginTransaction();
        OpenTransactions::after(OpenTransactions::all(), fn () => null, fn () => throw new RuntimeException('At the rollback.'));

        $this->expectExceptionMessage('At the rollback.');
        DB::rollBack();
    }

    // Fails without: the comparison of the connection's name in on(), and the last of them in innermostOn()
    public function test_the_open_ones_of_one_connection_are_told_from_the_others(): void
    {
        DB::beginTransaction();
        DB::beginTransaction();
        DB::connection('another')->beginTransaction();

        $this->assertSame([['testing', 1], ['testing', 2], ['another', 1]], self::levels(OpenTransactions::all()));
        $this->assertSame([['testing', 1], ['testing', 2]], self::levels(OpenTransactions::on('testing')));
        $this->assertSame([['another', 1]], self::levels(OpenTransactions::on('another')));
        $this->assertSame([['testing', 2]], self::levels([OpenTransactions::innermostOn('testing')]));
        $this->assertNull(OpenTransactions::innermostOn('third'));
    }

    /** @return list<array{string, int}> the connection and the level of each of $open */
    private static function levels(array $open): array
    {
        return array_map(fn (DatabaseTransactionRecord $transaction) => [$transaction->connection, $transaction->level], $open);
    }

    /** @return array<string, array{Closure(): void}> what is done inside a root before it is rolled back */
    public static function insideARoot(): array
    {
        return [
            'nothing' => [fn () => null],
            'a savepoint left open' => [fn () => DB::beginTransaction()],
        ];
    }

    // Fails without: taking those of a connection whose root is being rolled back off Laravel's lists
    #[DataProvider('insideARoot')]
    public function test_in_the_callback_of_a_roots_rollback_its_connection_has_none_open(Closure $inside): void
    {
        DB::connection('another')->beginTransaction();
        DB::beginTransaction();
        $seen = [];
        $inside();
        OpenTransactions::after(OpenTransactions::on('testing'), fn () => null, function () use (&$seen) {
            $seen[] = [self::levels(OpenTransactions::all()), OpenTransactions::on('testing'), OpenTransactions::innermostOn('testing')];
        });

        DB::rollBack(0);

        $this->assertSame([[[['another', 1]], [], null]], $seen);
    }

    // Fails without: the look at the committed ones for the one told of the rollback (the savepoint is told first)
    public function test_in_the_callback_of_a_committed_savepoint_its_root_is_not_open(): void
    {
        DB::beginTransaction();
        DB::beginTransaction();
        DB::beginTransaction();
        $seen = [];
        OpenTransactions::after(OpenTransactions::all(), fn () => null, function () use (&$seen) {
            $seen[] = OpenTransactions::all();
        });
        DB::commit();
        DB::commit();

        DB::rollBack();

        $this->assertSame([[]], $seen);
    }

    /** @return array<string, array{int}> how many savepoints are committed inside the one rolled back */
    public static function committedInside(): array
    {
        return ['none' => [0], 'one' => [1]];
    }

    // Fails without: the look at whether the one told is still listed (a savepoint's outer goes on)
    #[DataProvider('committedInside')]
    public function test_in_the_callback_of_a_savepoints_rollback_its_outer_is_still_open(int $committed): void
    {
        DB::beginTransaction();
        DB::beginTransaction();
        if ($committed === 1) {
            DB::beginTransaction();
        }
        $seen = [];
        OpenTransactions::after(OpenTransactions::all(), fn () => null, function () use (&$seen) {
            $seen[] = self::levels(OpenTransactions::all());
        });
        if ($committed === 1) {
            DB::commit();
        }

        DB::rollBack();

        $this->assertSame([[['testing', 1]]], $seen);
        $this->assertSame([['testing', 1]], self::levels(OpenTransactions::all()));
    }

    /** @return array<string, array{bool}> whether what is waited for is a savepoint that has committed */
    public static function rootOrSavepoint(): array
    {
        return ['a root' => [false], 'a savepoint committed into its root' => [true]];
    }

    // Fails without: the ended ones taken off Laravel's lists (it calls their callbacks at the new one's commit)
    #[DataProvider('rootOrSavepoint')]
    public function test_one_opened_in_the_callback_of_its_connections_rollback_is_waited_for_and_commits_none_of_the_old(bool $savepoint): void
    {
        DB::beginTransaction();
        if ($savepoint) {
            DB::beginTransaction();
        }
        $waited = [OpenTransactions::innermostOn('testing')];
        OpenTransactions::after($waited, fn () => null, function () {
            DB::beginTransaction();
            $this->assertSame([['testing', 1]], self::levels(OpenTransactions::all()));
            $this->wait(OpenTransactions::all());
            $this->assertSame([], $this->called);
            DB::commit();
            $this->assertSame(['committed'], $this->called);
        });
        $this->wait($waited);
        if ($savepoint) {
            DB::commit();
        }

        DB::rollBack();

        $this->assertSame(['committed', 'testing'], $this->called);
    }

    // Fails without: the ended transactions taken off Laravel's own lists (Laravel calls what they put off to their
    // commit at the commit of one begun in the callback)
    #[DataProvider('rootOrSavepoint')]
    public function test_what_the_host_put_off_to_the_commit_is_not_called_after_the_rollback(bool $savepoint): void
    {
        $puttingOff = fn (string $what) => DB::afterCommit(function () use ($what) {
            $this->called[] = $what;
        });
        DB::beginTransaction();
        if ($savepoint) {
            DB::beginTransaction();
        }
        $puttingOff('of the one rolled back');
        OpenTransactions::after(OpenTransactions::all(), fn () => null, function () use ($puttingOff) {
            DB::transaction(fn () => $puttingOff('of the new one'));
            $puttingOff('with none open');
        });
        if ($savepoint) {
            DB::commit();
        }

        DB::rollBack();

        $this->assertSame(['of the new one', 'with none open'], $this->called);
    }

    /** @return array<string, array{int}> the level rolled back to, two savepoints being open in a root */
    public static function levelsRolledBackTo(): array
    {
        return ['the root too' => [0], 'the savepoints alone' => [1]];
    }

    // Fails without: hooking those outers alone that are still open (the old ones are told of their rollback after it)
    #[DataProvider('levelsRolledBackTo')]
    public function test_one_opened_in_the_callback_of_a_rollback_is_not_told_of_the_old_ones(int $level): void
    {
        DB::connection('another')->beginTransaction();
        DB::beginTransaction();
        DB::beginTransaction();
        DB::beginTransaction();
        OpenTransactions::after(OpenTransactions::on('testing'), fn () => null, function () {
            DB::beginTransaction();
            $this->wait(OpenTransactions::all());
            DB::commit();
        });

        DB::rollBack($level);
        $this->assertSame([], $this->called);

        if ($level > 0) {
            DB::commit();
        }
        $this->assertSame([], $this->called);

        DB::connection('another')->commit();
        $this->assertSame(['committed'], $this->called);
    }

    // Fails without: the look at whether the application binds db.transactions
    public function test_where_the_application_keeps_no_transactions_none_is_open(): void
    {
        unset($this->app['db.transactions']);

        $this->assertSame([], OpenTransactions::all());
    }
}
