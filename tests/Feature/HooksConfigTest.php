<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Hooks\Config;
use NeuroMomentum\Plexus\Tests\TestCase;

class HooksConfigTest extends TestCase
{
    private const NOT_A_STRING = 'plexus.hooks.path must be a string.';

    private const UNSOUND = 'plexus.hooks.path must be segments of letters, digits, - or _ with one slash between them, at most 100 characters.';

    private const UNDER_THE_DASHBOARD = "plexus.hooks.path may not be the dashboard's path or lie under it.";

    public function test_the_dashboard_is_on_as_the_provider_reads_it()
    {
        foreach ([['plexus', null, true], ['/', '0', false], ['/', null, false], ['/', 'flows.example.test', true], [null, 'flows.example.test', false]] as [$path, $domain, $on]) {
            config(['plexus.path' => $path, 'plexus.domain' => $domain]);

            $this->assertSame($on, Config::dashboardIsOn(), var_export($path, true).' '.var_export($domain, true));
        }
    }

    public function test_the_package_ships_the_four_sub_keys_and_hooks_are_off()
    {
        $this->assertSame(['path' => null, 'domain' => null, 'middleware' => [], 'max_bytes' => 65536], config('plexus.hooks'));
        $this->assertSame([null, null, null, [], 65536], [Config::path(), Config::fault(), Config::domain(), Config::middleware(), Config::maxBytes()]);
    }

    public function test_each_sub_key_of_hooks_is_defaulted_where_it_is_read()
    {
        $read = fn () => [Config::path(), Config::domain(), Config::middleware(), Config::maxBytes()];

        // The site's file has no `hooks` key at all, and a host that names a path names nothing else.
        config(['plexus.hooks' => null]);
        $this->assertSame([null, null, [], 65536], $read());
        config(['plexus.hooks' => ['path' => 'hooks']]);
        $this->assertSame(['hooks', null, [], 65536], $read());
        config(['plexus.hooks' => ['max_bytes' => 1024]]);
        $this->assertSame([null, null, [], 1024], $read());
        config(['plexus.hooks' => ['path' => 'hooks', 'domain' => 'hooks.example.test', 'middleware' => 'throttle:60,1']]);
        $this->assertSame(['hooks', 'hooks.example.test', ['throttle:60,1'], 65536], $read());
    }

    public function test_a_sound_path_answers_itself_and_has_no_fault()
    {
        foreach (['hooks', 'plexus-hooks', 'api/v1/hooks', '0', 'a_b/C-d', str_repeat('a', 100)] as $path) {
            config(['plexus.hooks' => ['path' => $path]]);

            $this->assertSame([$path, null], [Config::path(), Config::fault()], $path);
        }
    }

    public function test_no_path_named_is_no_fault()
    {
        foreach ([null, false, ''] as $path) {
            config(['plexus.hooks' => ['path' => $path]]);

            $this->assertSame([null, null], [Config::path(), Config::fault()], var_export($path, true));
        }
    }

    public function test_a_path_is_read_exactly_as_written_and_an_unsound_one_has_its_fault()
    {
        $unsound = ['/hooks', 'hooks/', 'a//b', '..', 'a/../b', 'hooks.v1', ' hooks', 'hooks ', "hooks\n", 'hooks/{slug}', 'hooks/{export}', 'hooks?x=1', 'ąžuolas', '/', str_repeat('a', 101)];
        foreach ($unsound as $path) {
            config(['plexus.hooks' => ['path' => $path]]);

            $this->assertSame([null, self::UNSOUND], [Config::path(), Config::fault()], var_export($path, true));
        }

        foreach ([['hooks'], 5, true] as $path) {
            config(['plexus.hooks' => ['path' => $path]]);

            $this->assertSame([null, self::NOT_A_STRING], [Config::path(), Config::fault()], var_export($path, true));
        }
    }

    public function test_a_path_that_is_the_dashboards_or_lies_under_it_has_its_fault()
    {
        $cases = [
            ['plexus', null, null, 'plexus'],
            ['plexus', null, null, 'plexus/hooks'],
            ['admin/plexus', null, null, 'admin/plexus/in'],
            ['/', 'flows.example.test', null, 'hooks'],
            ['/', 'flows.example.test', 'flows.example.test', 'hooks'],
            // The router compares hosts without regard to case, and so does this.
            ['plexus', 'Flows.example.test', 'flows.example.test', 'plexus/in'],
            ['plexus', 'flows.example.test', 'FLOWS.example.test', 'plexus/in'],
        ];
        foreach ($cases as [$dashboard, $dashboardDomain, $hooksDomain, $path]) {
            config(['plexus.path' => $dashboard, 'plexus.domain' => $dashboardDomain, 'plexus.hooks' => ['path' => $path, 'domain' => $hooksDomain]]);

            $this->assertSame([null, self::UNDER_THE_DASHBOARD], [Config::path(), Config::fault()], "{$dashboard} {$path}");
        }
    }

    public function test_a_path_that_shadows_nothing_of_the_dashboard_is_sound()
    {
        $cases = [
            ['plexus', null, null, 'plexus-hooks'],
            ['plexus', null, null, 'plexu'],
            ['plexus', null, null, 'Plexus/hooks'],
            [null, null, null, 'plexus/hooks'],
            ['plexus', 'a.example.test', 'b.example.test', 'plexus/hooks'],
            ['/', 'flows.example.test', 'hooks.example.test', 'hooks'],
            ['admin/plexus', null, null, 'admin'],
            // The dashboard at the root with no domain is off, as the routes read it, so it holds nothing.
            ['/', null, null, 'hooks'],
            // So is a root with a domain of '0', which is falsy to the provider that registers the dashboard.
            ['/', '0', null, 'plexus/in'],
        ];
        foreach ($cases as [$dashboard, $dashboardDomain, $hooksDomain, $path]) {
            config(['plexus.path' => $dashboard, 'plexus.domain' => $dashboardDomain, 'plexus.hooks' => ['path' => $path, 'domain' => $hooksDomain]]);

            $this->assertSame([$path, null], [Config::path(), Config::fault()], "{$dashboard} {$path}");
        }
    }

    public function test_the_size_the_domain_and_the_middleware_are_read_as_given()
    {
        foreach ([0, -5, 'soon', '', false] as $value) {
            config(['plexus.hooks' => ['max_bytes' => $value]]);

            $this->assertSame(1, Config::maxBytes(), var_export($value, true));
        }

        config(['plexus.hooks' => ['max_bytes' => null]]);
        $this->assertSame(65536, Config::maxBytes());

        config(['plexus.hooks' => ['middleware' => null]]);
        $this->assertSame([], Config::middleware());
        config(['plexus.hooks' => ['middleware' => 'a']]);
        $this->assertSame(['a'], Config::middleware());
        config(['plexus.hooks' => ['middleware' => ['a', 'throttle:6,1']]]);
        $this->assertSame(['a', 'throttle:6,1'], Config::middleware());

        config(['plexus.hooks' => ['domain' => '']]);
        $this->assertNull(Config::domain());
    }

    private const BAD_DOMAIN = 'plexus.hooks.domain must be a host name, as hooks.example.com, or null.';

    /** @return list<mixed> what a host may write for a sub-key: an array, an integer, a float, a boolean, a newline, unicode */
    private static function whatAHostWrites(): array
    {
        return [['a.example.com', 'b.example.com'], [], ['x' => ['y']], 7, -3, 1.5, true, false, "a\nb", "line\n", 'ąžuolas', '{x}', '1e30', new \stdClass];
    }

    public function test_a_domain_that_is_not_a_host_name_turns_hooks_off_and_says_so()
    {
        foreach ([['a.example.com', 'b.example.com'], 7, 1.5, true, false, 'a.example.com/x', 'a.example.com:8080', '{tenant}.example.com', 'a b.com', "a.com\n", 'ąžuolas.lt', [], ' '] as $domain) {
            config(['plexus.hooks' => ['path' => 'hooks', 'domain' => $domain]]);

            $this->assertSame([null, null, self::BAD_DOMAIN], [Config::path(), Config::domain(), Config::fault()], var_export($domain, true));
        }
    }

    public function test_a_domain_that_is_a_host_name_is_that_domain_and_none_is_no_domain()
    {
        foreach (['hooks.example.com', 'localhost', 'a-b.example.test', 'EXAMPLE.com', '127.0.0.1'] as $domain) {
            config(['plexus.hooks' => ['path' => 'hooks', 'domain' => $domain]]);

            $this->assertSame(['hooks', $domain, null], [Config::path(), Config::domain(), Config::fault()], $domain);
        }
        foreach ([null, ''] as $domain) {
            config(['plexus.hooks' => ['path' => 'hooks', 'domain' => $domain]]);

            $this->assertSame(['hooks', null, null], [Config::path(), Config::domain(), Config::fault()], var_export($domain, true));
        }
    }

    public function test_the_size_is_at_least_one_and_at_most_256_kibibytes()
    {
        $cases = [['1e30', 262144], ['99999999999999999999', 262144], [1e30, 262144], [INF, 262144], [1048577, 262144], [1048576, 262144], [10485760, 262144], [262144, 262144], [262145, 262144],
            [-1, 1], ['-1e30', 1], ['soon', 1], [NAN, 1], [2048, 2048], ['4096', 4096], [[1, 2], 1], [true, 1], [new \stdClass, 1]];
        foreach ($cases as [$value, $size]) {
            config(['plexus.hooks' => ['max_bytes' => $value]]);

            $this->assertSame($size, Config::maxBytes(), var_export($value, true));
        }
    }

    public function test_no_value_a_host_may_write_makes_any_reader_throw()
    {
        foreach (['path', 'domain', 'middleware', 'max_bytes'] as $key) {
            foreach (self::whatAHostWrites() as $value) {
                config(['plexus.hooks' => ['path' => 'hooks', $key => $value]]);

                [$path, $fault, $domain, $middleware, $size] = [Config::path(), Config::fault(), Config::domain(), Config::middleware(), Config::maxBytes()];

                $this->assertTrue($path === null || is_string($path), $key);
                $this->assertTrue($fault === null || is_string($fault), $key);
                $this->assertTrue($domain === null || is_string($domain), $key);
                $this->assertIsArray($middleware, $key);
                $this->assertGreaterThanOrEqual(1, $size, $key);
                $this->assertLessThanOrEqual(262144, $size, $key);
            }
        }

        // The whole key, and the dashboard's own address that the path is weighed against, are a host's to write too.
        foreach (self::whatAHostWrites() as $value) {
            config(['plexus.hooks' => $value]);
            $this->assertSame([null, null], [Config::path(), Config::fault()]);

            config(['plexus.hooks' => ['path' => 'hooks'], 'plexus.domain' => $value, 'plexus.path' => 'plexus']);
            $this->assertTrue(Config::path() === null || is_string(Config::path()));
            config(['plexus.domain' => null, 'plexus.path' => $value]);
            $this->assertTrue(Config::path() === null || is_string(Config::path()));
        }
    }
}
