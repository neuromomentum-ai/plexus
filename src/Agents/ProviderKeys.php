<?php

namespace NeuroMomentum\Plexus\Agents;

/**
 * What the dashboard may know of a provider's key: whether it is set and its last four characters, never the key.
 * A host may bind its own, which can answer `last4: null` always.
 */
interface ProviderKeys
{
    /** @return array{set: bool, last4: ?string} */
    public function status(string $provider): array;

    /** @return list<string> The providers named in `config('ai.providers')`. */
    public function providers(): array;

    /** The SDK's default provider, `config('ai.default')`. */
    public function defaultProvider(): ?string;
}
