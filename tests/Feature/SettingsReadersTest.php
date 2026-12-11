<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Hooks\Config as HooksConfig;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Queued\Config as QueuedConfig;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Tests\TestCase;

class SettingsReadersTest extends TestCase
{
    // Fails without: a reader that reads at the call; a host switches plexus.connection at run time.
    public function test_a_setting_is_read_at_the_moment_of_the_call(): void
    {
        config(['plexus.connection' => 'first']);
        $this->assertSame('first', PlexusConfig::connection());
        $this->assertSame('first', (new Run)->getConnectionName());
        config(['plexus.connection' => 'second']);
        $this->assertSame('second', PlexusConfig::connection());
        $this->assertSame('second', (new Run)->getConnectionName());
        config(['plexus.queue.name' => 'a']);
        $this->assertSame('a', PlexusConfig::queueName());
        config(['plexus.queue.name' => 'b']);
        $this->assertSame('b', PlexusConfig::queueName());
    }

    // Fails without: readers that hold nothing, so no value read once outlives a change of config().
    public function test_no_reader_holds_a_value(): void
    {
        foreach ([PlexusConfig::class, HooksConfig::class, QueuedConfig::class] as $reader) {
            $this->assertSame([], (new \ReflectionClass($reader))->getProperties(), $reader);
        }
    }

    // Fails without: a reader reading at the moment of the call, with nothing remembered in a static of a method.
    public function test_no_reader_keeps_a_static_inside_a_method(): void
    {
        $this->assertSame(1, $this->statics('<?php class A { function f() { static $memo; } }'));
        $this->assertSame(1, $this->statics("<?php class A { function f() { static\n  \$memo = []; } }"));
        $this->assertSame(0, $this->statics('<?php class A { public static function f(): static { return new static(static::g()); } }'));

        foreach (['src/Support/PlexusConfig.php', 'src/Hooks/Config.php', 'src/Queued/Config.php'] as $reader) {
            $this->assertSame(0, $this->statics((string) file_get_contents(dirname(__DIR__, 2).'/'.$reader)), $reader);
        }
    }

    /** How many times `static` is followed, past whitespace, by a variable: a static variable or a static property. */
    private function statics(string $code): int
    {
        $tokens = array_values(array_filter(token_get_all($code), fn ($token) => ! is_array($token) || $token[0] !== T_WHITESPACE));
        $count = 0;

        foreach ($tokens as $index => $token) {
            if (is_array($token) && $token[0] === T_STATIC && is_array($tokens[$index + 1] ?? null) && $tokens[$index + 1][0] === T_VARIABLE) {
                $count++;
            }
        }

        return $count;
    }

    // Fails without: the two readings kept apart; joining them is v0.4.0's, since it starts what is refused today.
    public function test_the_two_readings_that_differ_keep_their_difference(): void
    {
        config(['plexus.queue.connection' => '', 'queue.default' => 'database']);
        $this->assertSame('', PlexusConfig::queueConnectionUnlessNull());
        $this->assertSame('database', PlexusConfig::queueConnectionUnlessEmpty());
        config(['plexus.queue.connection' => null]);
        $this->assertSame('database', PlexusConfig::queueConnectionUnlessNull());

        config(['plexus.prices' => 'x']);
        $this->assertSame(['x'], PlexusConfig::prices());
        $this->assertSame('x', PlexusConfig::pricesAsWritten());
        config(['plexus.prices' => null]);
        $this->assertSame([], PlexusConfig::prices());
        $this->assertSame([], PlexusConfig::pricesAsWritten());
    }

    // Fails without: each reader keeping the default and the cast its places had.
    public function test_each_default_and_cast_is_the_one_its_places_had(): void
    {
        config(['plexus.redact_steps' => 'yes']);
        $this->assertTrue(PlexusConfig::redactSteps());
        config(['plexus.redact_steps' => null]);
        $this->assertFalse(PlexusConfig::redactSteps());
        config(['plexus.source_cache_seconds' => 0]);
        $this->assertNull(PlexusConfig::sourceCacheSeconds());
        config(['plexus.source_cache_seconds' => 60]);
        $this->assertSame(60, PlexusConfig::sourceCacheSeconds());
        config(['plexus.feeds' => 'x']);
        $this->assertSame([], PlexusConfig::feeds());
        config(['plexus.skills.paths' => '/a']);
        $this->assertSame(['/a'], PlexusConfig::skillPaths());
        config(['plexus.digest.per_mail' => '7']);
        $this->assertSame(7, PlexusConfig::digestPerMail());
        config(['plexus.retention_days' => 9]);
        $this->assertSame(9, PlexusConfig::configured('retention_days'));
    }
}
