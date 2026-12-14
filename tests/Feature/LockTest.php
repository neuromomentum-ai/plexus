<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use LogicException;
use Mockery;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Tests\TestCase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Throwable;

class LockTest extends TestCase
{
    use RefreshDatabase;

    // Fails without: the prefix, or the database's name, in the hashed text of Lock::name().
    public function test_a_name_is_plexus_and_forty_hex_and_differs_by_what_and_by_prefix(): void
    {
        $name = Lock::name('flow.1');

        $this->assertMatchesRegularExpression('/^plexus:[0-9a-f]{40}$/D', $name);
        $this->assertNotSame($name, Lock::name('flow.2'));

        $connection = DB::connection();
        $connection->setTablePrefix('x_');
        try {
            $this->assertNotSame($name, Lock::name('flow.1'));
        } finally {
            $connection->setTablePrefix('');
        }
        $this->assertSame($name, Lock::name('flow.1'));

        $original = $connection->getDatabaseName();
        $connection->setDatabaseName('other');
        try {
            $this->assertNotSame($name, Lock::name('flow.1'));
        } finally {
            $connection->setDatabaseName($original);
        }
        $this->assertSame($name, Lock::name('flow.1'));
    }

    // A pin on every driver, not a test of the release: without the finally of hold() it still passes, as on MariaDB a
    // session may take a name it holds again. The release is seen by another session in
    // TwoSessionsTest::test_a_lock_is_let_go_when_its_closure_throws.
    public function test_hold_answers_what_its_closure_answers_and_lets_out_what_it_throws(): void
    {
        Exceptions::fake();
        $lock = new Lock;

        $this->assertSame(7, $lock->hold('a', fn () => 7));

        try {
            $lock->hold('a', fn () => throw new LogicException('x'));
            $this->fail('The closure threw and hold() did not let it out.');
        } catch (LogicException $e) {
            $this->assertSame('x', $e->getMessage());
        }

        $started = microtime(true);
        $this->assertSame(8, $lock->hold('a', fn () => 8));
        $this->assertLessThan(1.0, microtime(true) - $started);
        Exceptions::assertNothingReported();
    }

    /** The testing connection as another driver names itself, its lock statements answered or thrown by $statement. */
    private function connectionOf(string $driver, callable $statement): Connection
    {
        $double = Mockery::mock(DB::connection());
        $double->shouldReceive('getDriverName')->andReturn($driver);
        $double->shouldReceive('selectOne')->andReturnUsing(fn (string $sql, array $bindings = []) => $statement($sql, $bindings));
        $double->shouldReceive('select')->andReturnUsing(fn (string $sql, array $bindings = []) => $statement($sql, $bindings));
        DB::partialMock()->shouldReceive('connection')->andReturn($double);

        return $double;
    }

    private function gone(string $sql): QueryException
    {
        return new QueryException('testing', $sql, [], new PDOException('MySQL server has gone away'));
    }

    public function test_a_get_lock_that_throws_is_reported_and_the_closure_runs_without_the_lock(): void
    {
        Exceptions::fake();
        $this->connectionOf('mariadb', fn (string $sql) => throw $this->gone($sql));

        $this->assertSame('ran', (new Lock)->hold('a', fn () => 'ran'));

        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getSql(), 'GET_LOCK'));
    }

    public function test_a_pg_advisory_lock_that_throws_is_reported_and_the_closure_runs_without_the_lock(): void
    {
        Exceptions::fake();
        $this->connectionOf('pgsql', fn (string $sql) => throw $this->gone($sql));

        $this->assertSame('ran', (new Lock)->hold('a', fn () => 'ran'));

        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getSql(), 'pg_advisory_xact_lock'));
    }

    public function test_a_pg_advisory_lock_that_throws_and_a_transaction_that_throws_another_are_reported_and_the_closure_runs(): void
    {
        Exceptions::fake();
        $double = $this->connectionOf('pgsql', fn (string $sql) => throw $this->gone($sql));
        $double->shouldReceive('transaction')->andReturnUsing(function (Closure $callback) {
            try {
                return $callback();
            } catch (Throwable $e) {
                throw new RuntimeException('The rollback failed too.', 0, $e);
            }
        });

        $this->assertSame('ran', (new Lock)->hold('a', fn () => 'ran'));

        Exceptions::assertReportedCount(2);
        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getSql(), 'pg_advisory_xact_lock'));
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'The rollback failed too.');
    }

    public function test_what_the_closure_throws_is_let_out_when_the_lock_statement_did_not_throw(): void
    {
        Exceptions::fake();
        $this->connectionOf('pgsql', fn (string $sql) => null);

        try {
            (new Lock)->hold('a', fn () => throw new LogicException('x'));
            $this->fail('The closure threw and hold() did not let it out.');
        } catch (LogicException $e) {
            $this->assertSame('x', $e->getMessage());
        }
        Exceptions::assertNothingReported();
    }

    public function test_a_release_that_throws_is_reported_and_replaces_neither_the_answer_nor_the_exception(): void
    {
        Exceptions::fake();
        $this->connectionOf('mariadb', fn (string $sql) => str_contains($sql, 'GET_LOCK') ? (object) ['held' => 1] : throw $this->gone($sql));

        $this->assertSame(7, (new Lock)->hold('a', fn () => 7));
        try {
            (new Lock)->hold('a', fn () => throw new LogicException('x'));
            $this->fail('The closure threw and hold() did not let it out.');
        } catch (LogicException $e) {
            $this->assertSame('x', $e->getMessage());
        }

        Exceptions::assertReportedCount(2);
        Exceptions::assertReported(fn (QueryException $e) => str_contains($e->getSql(), 'RELEASE_LOCK'));
    }

    /**
     * @param  Closure(): mixed  $work
     * @param  string  $timeout  the host's lock_timeout on PostgreSQL, in milliseconds
     * @return list<array{string, mixed}> each lock statement $work sends to $driver, shortened, and its last value
     */
    private function sentTo(string $driver, Closure $work, string $timeout = '0'): array
    {
        $sent = [];
        $this->connectionOf($driver, function (string $sql, array $bindings = []) use (&$sent, $timeout) {
            $sent[] = [preg_match('/GET_LOCK|RELEASE_LOCK|pg_settings|set_config|pg_advisory_xact_lock/', $sql, $named) === 1 ? $named[0] : $sql, end($bindings)];

            return (object) ['held' => 1, 'setting' => $timeout];
        });
        $work();

        return $sent;
    }

    /**
     * @param  list<array{string, mixed}>  $sent
     * @return list<int> the seconds each GET_LOCK waits
     */
    private function secondsOf(array $sent): array
    {
        return array_column(array_filter($sent, fn (array $one) => $one[0] === 'GET_LOCK'), 1);
    }

    // Fails without: hold() waiting the fewer of its own seconds and within()'s, and within() the fewer of two nested
    public function test_within_shortens_the_wait_of_a_get_lock_and_never_lengthens_it(): void
    {
        $sent = $this->sentTo('mariadb', function () {
            Lock::within(1, fn () => (new Lock)->hold('a', fn () => null));
            Lock::within(9, fn () => (new Lock(2))->hold('a', fn () => null));
            Lock::within(1, fn () => Lock::within(3, fn () => (new Lock)->hold('a', fn () => null)));
            (new Lock)->hold('a', fn () => null);
        });

        $this->assertSame([1, 2, 1, Lock::WAIT_SECONDS], $this->secondsOf($sent));
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function timeouts(): array
    {
        return ['none' => ['0', true], 'a longer one' => ['7000', true], 'one as long' => ['1000', false], 'a shorter one' => ['500', false]];
    }

    // Fails without: lock_timeout set and put back by takeAdvisory(), in within() alone, if the host's is 0 or longer
    #[DataProvider('timeouts')]
    public function test_on_postgresql_within_bounds_the_wait_for_the_lock_alone(string $timeout, bool $bounds): void
    {
        $name = Lock::name('a');

        $sent = $this->sentTo('pgsql', function () {
            Lock::within(1, fn () => (new Lock)->hold('a', fn () => null));
            (new Lock)->hold('a', fn () => null);
        }, $timeout);

        $take = ['pg_advisory_xact_lock', $name];
        $within = $bounds ? [['set_config', '1000'], $take, ['set_config', $timeout]] : [$take];
        $this->assertSame([['pg_settings', false], ...$within, $take], $sent);
    }

    // Fails without: the finally of within(), and the seconds of the outer one put back by it
    public function test_within_ends_with_its_closure_however_that_ends(): void
    {
        $sent = $this->sentTo('mariadb', function () {
            $hold = fn () => (new Lock)->hold('a', fn () => null);
            Lock::within(3, function () use ($hold) {
                try {
                    Lock::within(1, fn () => throw new LogicException('x'));
                } catch (LogicException) {
                }
                $hold();
            });
            $hold();
        });

        $this->assertSame([3, Lock::WAIT_SECONDS], $this->secondsOf($sent));
    }

    // A pin of SQLite's none.
    public function test_on_sqlite_no_statement_is_sent(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('No statement is sent on SQLite only.');
        }

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        (new Lock)->hold('a', fn () => null);

        $this->assertSame([], $statements);
    }
}
