<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Tests\Support\WithoutForeignKeys;
use NeuroMomentum\Plexus\Tests\TestCase;
use RuntimeException;

class WithoutForeignKeysTest extends TestCase
{
    use RefreshDatabase;
    use WithoutForeignKeys;

    /** The setting the helper changes, as the database reports it: 'off' while the checks are off, 'on' when they are back. */
    private function checks(): string
    {
        $connection = DB::connection(config('plexus.connection'));

        return match ($connection->getDriverName()) {
            'sqlite' => $connection->selectOne('PRAGMA defer_foreign_keys')->defer_foreign_keys == 0 ? 'on' : 'off',
            'pgsql' => $connection->selectOne("select current_setting('session_replication_role') as role")->role === 'origin' ? 'on' : 'off',
            default => $connection->selectOne('select @@FOREIGN_KEY_CHECKS as checks')->checks == 1 ? 'on' : 'off',
        };
    }

    public function test_the_checks_are_off_in_the_closure_and_back_after_it(): void
    {
        $this->assertSame('on', $this->checks());
        $inside = null;
        $this->withoutForeignKeys(function () use (&$inside) {
            $inside = $this->checks();
        });

        $this->assertSame('off', $inside);
        $this->assertSame('on', $this->checks());
    }

    public function test_the_checks_are_back_when_the_closure_throws(): void
    {
        try {
            $this->withoutForeignKeys(fn () => throw new RuntimeException('the closure failed'));
            $this->fail('The closure threw and nothing was thrown.');
        } catch (RuntimeException $thrown) {
            $this->assertSame('the closure failed', $thrown->getMessage());
        }

        $this->assertSame('on', $this->checks());
    }

    public function test_on_postgresql_a_statement_that_failed_in_the_closure_is_the_error_seen_not_the_aborted_transaction(): void
    {
        $connection = DB::connection(config('plexus.connection'));
        if ($connection->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL aborts the transaction at a failed statement.');
        }

        try {
            $this->withoutForeignKeys(fn () => $connection->select('select 1 / 0'));
            $this->fail('The statement failed and nothing was thrown.');
        } catch (QueryException $thrown) {
            $this->assertStringContainsString('22012', $thrown->getMessage());
            $this->assertStringNotContainsString('25P02', $thrown->getMessage());
        }
    }
}
