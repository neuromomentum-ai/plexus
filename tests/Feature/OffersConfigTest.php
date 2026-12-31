<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Offers\Config;
use NeuroMomentum\Plexus\Tests\TestCase;

class OffersConfigTest extends TestCase
{
    private const UNDER_THE_HOOKS = "plexus.mcp.path may not be the hooks' path or lie under it.";

    private const UNSOUND = 'plexus.mcp.path must be segments of letters, digits, - or _ '
        .'with one slash between them, at most 100 characters.';

    private const BAD_DOMAIN = 'plexus.mcp.domain must be a host name, as mcp.example.com, or null.';

    // Fails without: the group `mcp` in the package's config, with no path, so that no address answers by default.
    public function test_the_address_is_off_until_a_path_is_named(): void
    {
        $this->assertSame(['path' => null, 'domain' => null, 'middleware' => [], 'wait' => 50], config('plexus.mcp'));
        $this->assertSame([null, null, null, [], 50], $this->read());

        foreach ([null, ['path' => null], ['path' => false], ['path' => '']] as $group) {
            config(['plexus.mcp' => $group]);

            $this->assertSame([null, null, null, [], 50], $this->read(), var_export($group, true));
        }
    }

    // Fails without: each sub-key read from `plexus.mcp`, the others defaulted where one is named alone.
    public function test_a_named_address_is_read_from_its_own_group(): void
    {
        config(['plexus.mcp' => ['path' => 'mcp']]);
        $this->assertSame(['mcp', null, null, [], 50], $this->read());

        $group = ['path' => 'a/mcp', 'domain' => 'mcp.example.test', 'middleware' => 'throttle:60,1', 'wait' => 10];
        config(['plexus.mcp' => $group]);
        $this->assertSame(['a/mcp', null, 'mcp.example.test', ['throttle:60,1'], 10], $this->read());
    }

    // Fails without: the rules of a public path asked of this group, each fault naming it.
    public function test_each_fault_of_the_path_and_the_domain_names_the_group(): void
    {
        $cases = [
            [['path' => ['mcp']], 'plexus.mcp.path must be a string.'],
            [['path' => '/mcp'], self::UNSOUND],
            [['path' => 'mcp', 'domain' => 'mcp example'], self::BAD_DOMAIN],
            [['path' => 'plexus'], "plexus.mcp.path may not be the dashboard's path or lie under it."],
            [['path' => 'plexus/mcp'], "plexus.mcp.path may not be the dashboard's path or lie under it."],
        ];
        foreach ($cases as [$group, $fault]) {
            config(['plexus.mcp' => $group]);

            $this->assertSame([null, $fault], [Config::path(), Config::fault()], $fault);
        }
    }

    // Fails without: the check against the hooks' address wherever the two may answer on one host.
    public function test_the_path_may_not_be_the_hooks_path_or_lie_under_it(): void
    {
        $cases = [
            ['hooks', null, 'hooks', null],
            ['hooks', null, 'hooks/mcp', null],
            ['in/hooks', 'a.example.test', 'in/hooks/mcp', 'A.example.test'],
            ['0', null, '0/mcp', ''],
            // An address with no domain answers on the other's too.
            ['hooks', 'a.example.test', 'hooks/mcp', null],
            ['hooks', null, 'hooks/mcp', 'b.example.test'],
        ];
        foreach ($cases as [$hooks, $hooksDomain, $path, $domain]) {
            $this->named([$hooks, $hooksDomain], [$path, $domain]);

            $this->assertSame([null, self::UNDER_THE_HOOKS], [Config::path(), Config::fault()], "{$hooks} {$path}");
        }
    }

    // Fails without: no fault where the hooks' address is off, on another domain or does not hold the path.
    public function test_a_path_the_hooks_address_does_not_hold_is_sound(): void
    {
        $cases = [
            ['hooks', null, 'hooks-mcp', null],
            ['hooks', null, 'Hooks/mcp', null],
            ['in/hooks', null, 'in', null],
            ['hooks', 'a.example.test', 'hooks', 'b.example.test'],
            // Hooks with a fault register nothing, so they hold no address.
            ['/hooks', null, 'hooks', null],
            [null, null, 'hooks', null],
        ];
        foreach ($cases as [$hooks, $hooksDomain, $path, $domain]) {
            $this->named([$hooks, $hooksDomain], [$path, $domain]);

            $this->assertSame([$path, null], [Config::path(), Config::fault()], "{$hooks} {$path}");
        }
    }

    // Fails without: a wait from 0 to 120 seconds taken as written, and 50 for anything else.
    public function test_the_wait_is_from_0_to_120_seconds_and_else_50(): void
    {
        $cases = [[0, 0], ['0', 0], [1, 1], ['30', 30], [30.0, 30], [120, 120],
            [121, 50], [-1, 50], [1.5, 50], ['soon', 50], ['', 50],
            [null, 50], [false, 50], [true, 50], [[5], 50], [new \stdClass, 50]];
        foreach ($cases as [$written, $wait]) {
            config(['plexus.mcp' => ['wait' => $written]]);

            $this->assertSame($wait, Config::wait(), var_export($written, true));
        }
    }

    /**
     * @param  array{?string, ?string}  $hooks  the hooks' path and domain
     * @param  array{?string, ?string}  $mcp  the path and domain of `plexus.mcp`
     */
    private function named(array $hooks, array $mcp): void
    {
        config([
            'plexus.hooks' => ['path' => $hooks[0], 'domain' => $hooks[1]],
            'plexus.mcp' => ['path' => $mcp[0], 'domain' => $mcp[1]],
        ]);
    }

    /** @return array{?string, ?string, ?string, list<mixed>, int} */
    private function read(): array
    {
        return [Config::path(), Config::fault(), Config::domain(), Config::middleware(), Config::wait()];
    }
}
