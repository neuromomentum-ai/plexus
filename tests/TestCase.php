<?php

namespace NeuroMomentum\Plexus\Tests;

use Illuminate\Database\MySqlConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\AiServiceProvider;
use NeuroMomentum\Plexus\PlexusServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();
        // The container's caller is the real SDK: a test that forgets its fake must not reach a provider. Through
        // LaravelAiCaller the refused request becomes an error finish, so it shows as a wrong result, not as this.
        Http::preventStrayRequests();
    }

    /**
     * Whether what a JSON column stores comes back with its keys in the order they were written. MySQL's JSON type
     * does not keep it (it sorts an object's keys by length, then bytes, and writes its own spacing); MariaDB, whose
     * JSON is text, SQLite and PostgreSQL's `json` do.
     */
    protected function storedKeyOrderIsKept(): bool
    {
        $connection = DB::connection();

        return ! ($connection instanceof MySqlConnection && ! $connection->isMaria());
    }

    /**
     * MySQL's native JSON compares 2 and 2.0 as equal, and MySQL writes a row only when a value in it changes: an UPDATE
     * whose only difference is the type of a number changes no row and the stored number keeps its old type, unless
     * another column changes with it, as `updated_at` does when a save with timestamps comes in a later second than
     * the one stored. A test of either case holds the clock still. The other databases store the text as encoded.
     */
    protected function databaseComparesNumbersByValue(): bool
    {
        $connection = DB::connection();

        return $connection instanceof MySqlConnection && ! $connection->isMaria();
    }

    /**
     * assertSame() for what was read back from a JSON column: where the server keeps the keys' order the order counts,
     * as everywhere; where it does not (see storedKeyOrderIsKept()), an object's keys are put in one order on both
     * sides first, and a JSON text is compared as the data it holds. Values and types always count.
     */
    protected function assertSameStored(mixed $expected, mixed $actual, string $message = ''): void
    {
        if (! $this->storedKeyOrderIsKept()) {
            $expected = self::ordered(self::decoded($expected));
            $actual = self::ordered(self::decoded($actual));
        }

        $this->assertSame($expected, $actual, $message);
    }

    private static function decoded(mixed $value): mixed
    {
        if (is_string($value) && str_starts_with($value, '{') || is_string($value) && str_starts_with($value, '[')) {
            $data = json_decode($value, true);

            return json_last_error() === JSON_ERROR_NONE ? $data : $value;
        }

        return $value;
    }

    private static function ordered(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::ordered(...), $value);

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return $value;
    }

    protected function getPackageProviders($app)
    {
        return [
            AiServiceProvider::class,
            PlexusServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', self::connection());
        // A source is asked afresh in every test but those of the cache, which set their own time and store.
        $app['config']->set('plexus.source_cache_seconds', 0);
    }

    /**
     * SQLite in memory unless DB_CONNECTION names another driver (`make test-mariadb` sets it), so the suite runs
     * unchanged with no database service and, with one, on the server the site runs.
     */
    private static function connection(): array
    {
        $driver = getenv('DB_CONNECTION') ?: 'sqlite';

        if ($driver === 'sqlite') {
            return [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ];
        }

        if ($driver === 'pgsql') {
            return [
                'driver' => 'pgsql',
                'host' => getenv('DB_HOST') ?: '127.0.0.1',
                'port' => getenv('DB_PORT') ?: '5432',
                'database' => getenv('DB_DATABASE') ?: 'plexus_test',
                'username' => getenv('DB_USERNAME') ?: 'plexus',
                'password' => getenv('DB_PASSWORD') ?: '',
                'charset' => 'utf8',
                'prefix' => '',
                'search_path' => 'public',
                'sslmode' => 'prefer',
            ];
        }

        // What Laravel's own config/database.php gives the site, and the site's config keeps: utf8mb4 with
        // utf8mb4_unicode_ci, which ignores case, accents and trailing blanks, and strict mode on.
        return [
            'driver' => $driver,
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => getenv('DB_PORT') ?: '3306',
            'database' => getenv('DB_DATABASE') ?: 'plexus_test',
            'username' => getenv('DB_USERNAME') ?: 'root',
            'password' => getenv('DB_PASSWORD') ?: '',
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => null,
        ];
    }
}
