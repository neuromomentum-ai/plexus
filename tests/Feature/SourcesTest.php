<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\RecordSource;
use NeuroMomentum\Plexus\Triggers\Trigger;
use PHPUnit\Framework\Attributes\DataProvider;

/** The records and Laravel events an application names for a flow to start at. */
class SourcesTest extends TestCase
{
    use RefreshDatabase;

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    // Fails without: Registry::record() sorting the fields and keeping each once.
    public function test_a_record_is_registered_with_its_fields_sorted_and_each_once(): void
    {
        $this->registry()->record('orders', 'App\\Order', ['total', 'id', 'status', 'id']);

        $this->assertTrue($this->registry()->hasRecord('orders'));
        $this->assertFalse($this->registry()->hasEvent('orders'));
        $this->assertSame(['id', 'status', 'total'], $this->registry()->recordSource('orders')->fields);
        $this->assertSame('App\\Order', $this->registry()->recordSource('orders')->class);
    }

    // Fails without: a registration under a taken name replacing the earlier one.
    public function test_a_second_registration_under_a_name_replaces_the_first(): void
    {
        $this->registry()->record('orders', 'App\\Order', ['id']);
        $this->registry()->record('orders', 'App\\Purchase', ['total']);
        $this->registry()->event('seen', 'App\\Seen', fn () => []);
        $second = fn () => ['b' => 1];
        $this->registry()->event('seen', 'App\\Seen2', $second);

        $this->assertSame(['orders'], $this->registry()->records());
        $this->assertSame('App\\Purchase', $this->registry()->recordSource('orders')->class);
        $this->assertSame(['seen'], $this->registry()->events());
        $this->assertSame($second, $this->registry()->eventSource('seen')->fields);
    }

    // Fails without: the record and event lists being kept apart.
    public function test_a_record_and_an_event_may_share_a_name(): void
    {
        $this->registry()->record('orders', 'App\\Order', ['id']);
        $this->registry()->event('orders', 'App\\OrderPlaced', fn () => []);
        $this->registry()->record('a', 'App\\A', ['id']);

        $this->assertSame(['a', 'orders'], $this->registry()->records());
        $this->assertSame(['orders'], $this->registry()->events());
        $this->assertSame('App\\OrderPlaced', $this->registry()->eventSource('orders')->class);
        $this->assertSame([$this->registry()->recordSource('orders')], $this->registry()->recordsOf('App\\Order'));
        $this->assertSame([], $this->registry()->recordsOf('App\\Nothing'));
        $this->assertCount(1, $this->registry()->eventsOf('App\\OrderPlaced'));
    }

    /** @return array<string, array{string, string, list<string>, string}> */
    public static function refusals(): array
    {
        $field = 'A field\'s name is a letter or _ and then letters, digits or _, 64 at most: ';

        return [
            'an empty name' => ['', 'App\\O', ['id'], 'A source\'s name is 1 to 64 of A-Z, a-z, 0-9, _ and -: "".'],
            'a name of 65' => [str_repeat('a', 65), 'App\\O', ['id'], 'A source\'s name is 1 to 64 of A-Z, a-z, 0-9, _ and -: "'.str_repeat('a', 65).'".'],
            'a name with a space' => ['my orders', 'App\\O', ['id'], 'A source\'s name is 1 to 64 of A-Z, a-z, 0-9, _ and -: "my orders".'],
            'no field' => ['orders', 'App\\O', [], 'A record names at least one field.'],
            'a field with a space' => ['orders', 'App\\O', ['first name'], $field.'"first name".'],
            'a field that starts with a digit' => ['orders', 'App\\O', ['1st'], $field.'"1st".'],
            'a field of 65' => ['orders', 'App\\O', [str_repeat('f', 65)], $field.'"'.str_repeat('f', 65).'".'],
        ];
    }

    // Fails without: the checks of a name and of each field in Registry::record().
    #[DataProvider('refusals')]
    public function test_a_name_or_a_field_that_does_not_fit_is_refused_with_its_sentence(string $name, string $class, array $fields, string $sentence): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($sentence);

        $this->registry()->record($name, $class, $fields);
    }

    // Fails without: the check of an event's name in Registry::event().
    public function test_an_events_name_is_checked_as_a_records_is(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A source\'s name is 1 to 64 of A-Z, a-z, 0-9, _ and -: "a b".');

        $this->registry()->event('a b', 'App\\E', fn () => []);
    }

    // Fails without: an unknown name being refused by recordSource() and eventSource().
    public function test_an_unknown_source_is_refused_when_asked_for(): void
    {
        foreach (['record' => 'recordSource', 'event' => 'eventSource'] as $kind => $ask) {
            try {
                $this->registry()->{$ask}('nothing');
                $this->fail("The unknown {$kind} was not refused.");
            } catch (InvalidArgumentException $error) {
                $this->assertSame("No {$kind} nothing is registered.", $error->getMessage());
            }
        }
    }

    // Fails without: registering being free of reads and of class loading.
    public function test_registering_reads_nothing_and_loads_no_class(): void
    {
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            $queries++;
        });

        $this->registry()->record('orders', 'App\\DoesNotExist\\Order', ['id']);
        $this->registry()->event('seen', 'App\\DoesNotExist\\Seen', fn () => []);

        $this->assertSame(0, $queries);
        $this->assertFalse(class_exists('App\\DoesNotExist\\Order', false));
    }

    // Fails without: RecordSource::version() and fieldsOf() holding the shape the listener's mark reads back.
    public function test_a_records_version_names_its_class_and_fields_and_can_be_read_back(): void
    {
        $this->registry()->record('orders', 'App\\Order', ['total', 'id', 'status']);
        $this->registry()->record('declared', 'App\\Order', ['id'], '2');

        $this->assertSame('App\\Order|id,status,total', $this->registry()->recordSource('orders')->version());
        $this->assertSame('App\\Order|id|2', $this->registry()->recordSource('declared')->version());
        $this->assertSame(['id', 'status', 'total'], RecordSource::fieldsOf('App\\Order|id,status,total'));
        $this->assertSame(['id'], RecordSource::fieldsOf('App\\Order|id|2'));
        $this->assertSame([], RecordSource::fieldsOf('2'));
        $this->assertSame([], RecordSource::fieldsOf(''));
    }

    // Fails without: the rule of versionsFor() for the uses of a source.
    public function test_the_versions_for_a_use_hold_the_sources_version(): void
    {
        $this->registry()->record('orders', 'App\\Order', ['id']);
        $this->registry()->event('plain', 'App\\Plain', fn () => []);
        $this->registry()->event('stamped', 'App\\Stamped', fn () => [], '7');

        $this->assertSame(['record:orders' => 'App\\Order|id'], $this->registry()->versionsFor(['record:orders']));
        $this->assertSame(['event:stamped' => '7'], $this->registry()->versionsFor(['event:stamped']));
        $this->assertSame([], $this->registry()->versionsFor(['event:plain']));
        $this->assertSame([], $this->registry()->versionsFor(['record:unknown', 'event:orders']));
        $this->assertSame([], $this->registry()->versionsFor([]));
    }

    // Fails without: a source's version standing in the place of a global of the same spelling, and only for a use.
    public function test_a_sources_version_replaces_a_global_of_its_spelling_only_for_a_use_that_names_it(): void
    {
        $this->registry()->version('record:orders', '1');
        $this->registry()->record('orders', 'App\\Order', ['id']);
        $declared = $this->registry()->versions();

        $this->assertSame(['record:orders' => 'App\\Order|id'], $this->registry()->versionsFor(['record:orders']));
        $this->assertSame(['record:orders' => '1'], $this->registry()->versionsFor([]));
        $this->assertSame($declared, $this->registry()->versions());
    }

    /** @return array<string, array{array<string, string>}> the globals the host declared */
    public static function globals(): array
    {
        return ['none' => [[]], 'one spelled as the record is' => [['record:orders' => '1']]];
    }

    // Fails without: Registry::record() leaving $versions alone (a name of no kind there is a global every hash takes).
    /** @param  array<string, string>  $globals */
    #[DataProvider('globals')]
    public function test_a_version_made_before_a_source_was_registered_keeps_its_components_and_its_hash(array $globals): void
    {
        foreach ($globals as $name => $of) {
            $this->registry()->version($name, $of);
        }
        $declared = $this->registry()->versions();
        $flow = Flow::create(['slug' => 'support', 'name' => 'Support']);
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'out', 'type' => 'output'],
        ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'out']]], $this->registry());
        $version = Version::draft($flow, $graph);
        $stored = DB::table('plexus_versions')->where('id', $version->getKey())->first();
        $this->assertSame($globals, json_decode($stored->host, true));

        $this->registry()->record('orders', 'App\\Order', ['id', 'total'], '9');
        $this->registry()->event('orders', 'App\\OrderPlaced', fn () => [], '9');

        $this->assertFalse($version->fresh()->componentsChanged());
        $after = DB::table('plexus_versions')->where('id', $version->getKey())->first();
        $this->assertSame([$stored->host, $stored->hash], [$after->host, $after->hash]);
        $this->assertSame($declared, $this->registry()->versions());
        $again = Version::draft($flow, $graph);
        $this->assertSame($version->getKey(), $again->getKey());
    }

    // Fails without: Registry::event() giving its fifth argument to the source
    public function test_an_event_is_registered_with_a_subject_or_without_one(): void
    {
        $subject = fn () => 7;
        $this->registry()->event('paid', 'App\\Paid', fn () => [], subject: $subject);
        $this->registry()->event('seen', 'App\\Seen', fn () => [], '1');

        $this->assertSame($subject, $this->registry()->eventSource('paid')->subject);
        $this->assertNull($this->registry()->eventSource('seen')->subject);
    }

    // Fails without: EventSource::version() answering the declared version alone, whether there is a subject or none
    public function test_a_subject_changes_no_version_and_no_component(): void
    {
        foreach (['plain' => null, 'stamped' => '7'] as $name => $declared) {
            $this->registry()->event($name, 'App\\Paid', fn () => [], $declared);
            $flow = Flow::create(['slug' => $name, 'name' => ucfirst($name)]);
            $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
                ['id' => 'start', 'type' => 'trigger.event', 'config' => ['event' => $name]],
                ['id' => 'out', 'type' => 'output'],
            ], 'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'out']]], $this->registry());
            $version = Version::draft($flow, $graph);
            $stored = [$version->getKey(), $version->hash, $version->host, Trigger::of($version)->mark()];

            $this->registry()->event($name, 'App\\Paid', fn () => [], $declared, fn () => 7);

            $this->assertFalse($version->fresh()->componentsChanged());
            $this->assertFalse(Trigger::of($version)->differs($this->registry()));
            $again = Version::draft($flow, $graph);
            $this->assertSame($stored, [$again->getKey(), $again->hash, $again->host, Trigger::of($again)->mark()]);
        }
    }
}
