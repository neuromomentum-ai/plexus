<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Agents\EnvironmentKeys;
use NeuroMomentum\Plexus\Agents\ProviderKeys;
use NeuroMomentum\Plexus\PlexusServiceProvider;
use NeuroMomentum\Plexus\Tests\TestCase;

class ProviderKeysTest extends TestCase
{
    /** An obviously fake key of $length characters ending in "abcd". */
    private static function fake(int $length): string
    {
        return str_repeat('x', $length - 4).'abcd';
    }

    public function test_the_environment_keys_are_bound_by_default(): void
    {
        // Fails without: $this->app->bindIf(ProviderKeys::class, EnvironmentKeys::class);
        $this->assertInstanceOf(EnvironmentKeys::class, $this->app->make(ProviderKeys::class));
    }

    public function test_a_set_key_gives_its_last_four_characters(): void
    {
        config(['ai.providers.anthropic.key' => self::fake(40)]);

        // Fails without: 'last4' => strlen($key) >= 12 ? substr($key, -4) : null
        $this->assertSame(['set' => true, 'last4' => 'abcd'], $this->app->make(ProviderKeys::class)->status('anthropic'));
    }

    public function test_a_key_that_is_not_set_is_not_set(): void
    {
        config(['ai.providers.anthropic.key' => null, 'ai.providers.gemini.key' => '']);
        $keys = $this->app->make(ProviderKeys::class);

        // Fails without: 'set' => $key !== ''
        $this->assertSame(['set' => false, 'last4' => null], $keys->status('anthropic'));
        $this->assertSame(['set' => false, 'last4' => null], $keys->status('gemini'));
        $this->assertSame(['set' => false, 'last4' => null], $keys->status('no-such-provider'));
    }

    public function test_a_key_shorter_than_twelve_characters_gives_no_last_four(): void
    {
        config(['ai.providers.anthropic.key' => self::fake(11), 'ai.providers.openai.key' => self::fake(12)]);
        $keys = $this->app->make(ProviderKeys::class);

        // Fails without: strlen($key) >= 12
        $this->assertSame(['set' => true, 'last4' => null], $keys->status('anthropic'));
        $this->assertSame(['set' => true, 'last4' => 'abcd'], $keys->status('openai'));
    }

    public function test_nothing_of_the_key_but_its_last_four_is_in_the_status(): void
    {
        $key = self::fake(40);
        config(['ai.providers.anthropic.key' => $key]);

        $json = json_encode($this->app->make(ProviderKeys::class)->status('anthropic'));

        // Fails without: returning only set and last4
        $this->assertStringNotContainsString(substr($key, 0, 36), $json);
        $this->assertStringNotContainsString('xxxx', $json);
    }

    public function test_the_providers_and_the_default_are_the_configs(): void
    {
        config(['ai.providers' => ['anthropic' => ['key' => null], 'gemini' => ['key' => null]], 'ai.default' => 'gemini']);
        $keys = $this->app->make(ProviderKeys::class);

        // Fails without: array_map('strval', array_keys((array) config('ai.providers', [])))
        $this->assertSame(['anthropic', 'gemini'], $keys->providers());
        // Fails without: $default = config('ai.default') returned when it is a non-empty string
        $this->assertSame('gemini', $keys->defaultProvider());

        config(['ai.default' => null]);
        $this->assertNull($keys->defaultProvider());
    }

    public function test_a_provider_name_with_a_dot_is_not_read_as_a_config_path(): void
    {
        config(['ai.providers' => ['a' => ['x' => ['key' => self::fake(40)]], 'a.b' => ['key' => null]]]);
        $keys = $this->app->make(ProviderKeys::class);

        // Fails without: (config('ai.providers')[$provider] ?? [])['key'] ?? null
        $this->assertSame(['set' => false, 'last4' => null], $keys->status('a.x'));
        $this->assertSame(['set' => false, 'last4' => null], $keys->status('a.b'));
    }

    public function test_a_host_that_binds_its_own_keys_keeps_them(): void
    {
        $host = new class implements ProviderKeys
        {
            public function status(string $provider): array
            {
                return ['set' => true, 'last4' => null];
            }

            public function providers(): array
            {
                return ['mine'];
            }

            public function defaultProvider(): ?string
            {
                return 'mine';
            }
        };
        // The host binds first, as an application's own provider does before the package's register() runs.
        $this->app->bind(ProviderKeys::class, fn () => $host);

        // Fails without: $this->app->bindIf(ProviderKeys::class, EnvironmentKeys::class);
        (new PlexusServiceProvider($this->app))->register();

        $this->assertSame($host, $this->app->make(ProviderKeys::class));
        $this->assertSame(['set' => true, 'last4' => null], $this->app->make(ProviderKeys::class)->status('mine'));
    }
}
