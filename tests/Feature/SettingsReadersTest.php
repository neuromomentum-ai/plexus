<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Hooks\Config as HooksConfig;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Offers\Config as OffersConfig;
use NeuroMomentum\Plexus\Queued\Config as QueuedConfig;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

class SettingsReadersTest extends TestCase
{
    // Fails without: PlexusConfig::chainMaxDepth() holding a whole number within 1 to 20 and reading anything else as 5
    public function test_the_chains_bound_is_the_nearest_whole_number_from_one_to_twenty_and_five_when_it_is_no_whole_number(): void
    {
        $this->assertSame(5, PlexusConfig::chainMaxDepth());
        foreach ([[null, 5], [1, 1], [20, 20], ['7', 7], ['7.0', 5], [5.5, 5], [7.5, 5], [5.0, 5], [0, 1], [-3, 1], [99, 20], ['five', 5], [true, 5], [[], 5], [NAN, 5]] as [$written, $read]) {
            config(['plexus.chain.max_depth' => $written]);
            $this->assertSame($read, PlexusConfig::chainMaxDepth(), var_export($written, true));
        }
        config(['plexus.chain' => null]);
        $this->assertSame(5, PlexusConfig::chainMaxDepth());
    }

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
        foreach ([PlexusConfig::class, HooksConfig::class, OffersConfig::class, QueuedConfig::class] as $reader) {
            $this->assertSame([], (new \ReflectionClass($reader))->getProperties(), $reader);
        }
    }

    // Fails without: a reader reading at the moment of the call, with nothing remembered in a static of a method.
    public function test_no_reader_keeps_a_static_inside_a_method(): void
    {
        $this->assertSame(1, $this->statics('<?php class A { function f() { static $memo; } }'));
        $this->assertSame(1, $this->statics("<?php class A { function f() { static\n  \$memo = []; } }"));
        $this->assertSame(0, $this->statics('<?php class A { public static function f(): static { return new static(static::g()); } }'));

        $readers = [
            'src/Support/PlexusConfig.php', 'src/Support/PublicAddress.php',
            'src/Hooks/Config.php', 'src/Offers/Config.php', 'src/Queued/Config.php',
        ];

        foreach ($readers as $reader) {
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

    // Fails without: one reading of the queue connection, where an empty one and none both name the default, as Laravel reads them.
    public function test_an_empty_queue_connection_and_none_both_name_the_default(): void
    {
        foreach (['', null] as $setting) {
            config(['plexus.queue.connection' => $setting, 'queue.default' => 'database']);
            $this->assertSame('database', PlexusConfig::queueConnectionOrDefault(), var_export($setting, true));
        }
        config(['plexus.queue.connection' => 'redis']);
        $this->assertSame('redis', PlexusConfig::queueConnectionOrDefault());
    }

    // Fails without: the two readings of the prices kept apart: as an array whatever is written, and as written.
    public function test_the_two_readings_that_differ_keep_their_difference(): void
    {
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

    // Fails without: PlexusConfig::chainBudget() reading a number above 0, also a string of one, and nothing else
    #[TestWith([null, null])]
    #[TestWith([0, null])]
    #[TestWith([-1, null])]
    #[TestWith(['abc', null])]
    #[TestWith([[], null])]
    #[TestWith([true, null])]
    #[TestWith([0.5, 0.5])]
    #[TestWith([2, 2.0])]
    #[TestWith(['2.50', 2.5])]
    public function test_the_chain_budget_is_read_from_the_configuration(mixed $written, ?float $read): void
    {
        config(['plexus.chain.budget' => $written]);

        $this->assertSame($read, PlexusConfig::chainBudget());
    }
}
