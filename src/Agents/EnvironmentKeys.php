<?php

namespace NeuroMomentum\Plexus\Agents;

/** The provider keys as `config/ai.php` holds them, which the application reads from its environment. */
final class EnvironmentKeys implements ProviderKeys
{
    public function status(string $provider): array
    {
        // Looked up by the name as given: a name holding a dot is no path into the config.
        $key = ((array) config('ai.providers', []))[$provider]['key'] ?? null;
        $key = is_string($key) ? $key : '';

        // A short value is no real key (a placeholder), so no character of it is shown.
        return ['set' => $key !== '', 'last4' => strlen($key) >= 12 ? substr($key, -4) : null];
    }

    public function providers(): array
    {
        return array_map('strval', array_keys((array) config('ai.providers', [])));
    }

    public function defaultProvider(): ?string
    {
        $default = config('ai.default');

        return is_string($default) && $default !== '' ? $default : null;
    }
}
