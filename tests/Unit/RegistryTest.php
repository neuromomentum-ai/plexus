<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use InvalidArgumentException;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Exceptions\UnknownNodeType;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class RegistryTest extends TestCase
{
    public function test_an_unknown_type_throws_and_names_itself()
    {
        $this->expectException(UnknownNodeType::class);
        $this->expectExceptionMessage('nope');

        (new Registry)->nodeType('nope');
    }

    public function test_versions_are_sorted_by_component()
    {
        $registry = new Registry;
        $registry->version('prompt', '2');
        $registry->version('engine', '1');

        $this->assertSame(['engine' => '1', 'prompt' => '2'], $registry->versions());
    }

    public function test_the_provider_has_registered_the_built_in_types()
    {
        $registry = $this->app->make(Registry::class);

        $this->assertSame($registry, $this->app->make(Registry::class));
        foreach (['trigger.manual', 'trigger.chat', 'trigger.schedule', 'trigger.webhook', 'output'] as $type) {
            $this->assertTrue($registry->has($type), $type);
        }
        $this->assertFalse($registry->has('nope'));
    }

    public function test_versions_for_holds_globals_and_only_the_used_components()
    {
        $registry = new Registry;
        $registry->tool('search', fn () => null, '1');
        $registry->tool('mail', fn () => null, '3');
        $registry->tool('unversioned', fn () => null);
        $registry->guard('polite', fn (string $text) => $text, [], '2');
        $registry->history('brief', fn () => [], '5');
        $registry->version('node:output', '4');
        $registry->version('prompts', '7');

        $this->assertSame(
            ['guard:polite' => '2', 'node:output' => '4', 'prompts' => '7', 'tool:search' => '1'],
            $registry->versionsFor(['tool:search', 'guard:polite', 'node:output', 'tool:unversioned', 'history:thread', 'node:agent']),
        );
        $this->assertSame(['prompts' => '7'], $registry->versionsFor([]));
    }

    public function test_guards_history_builders_and_sources_are_listed_by_name()
    {
        $registry = new Registry;
        $registry->guard('zeta', fn () => '');
        $registry->guard('alpha', fn () => '');
        $registry->history('thread', fn () => []);
        $registry->history('brief', fn () => []);
        $registry->source('wiki', fn () => []);
        $registry->source('handbook', fn () => []);

        $this->assertSame(['alpha', 'zeta'], $registry->guards());
        $this->assertSame(['brief', 'thread'], $registry->histories());
        $this->assertSame(['handbook', 'wiki'], $registry->sources());
    }

    public function test_a_node_has_no_form_until_its_type_describes_one()
    {
        $host = new class extends Node
        {
            public function type(): string
            {
                return 'host.plain';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                throw new \LogicException('not run in this test');
            }
        };

        $this->assertSame([], $host->form());
    }

    // Fails without: Registry::record() reading an entry with a string key as a field's name and its type
    public function test_a_records_fields_may_name_their_types_beside_names_that_have_none(): void
    {
        $registry = new Registry;
        $registry->record('order', 'App\\Order', ['id' => 'integer', 'status' => 'string', 'total']);
        $registry->record('tagged', 'App\\Order', ['tags' => 'string[]', 'id', 'id' => 'integer']);

        $this->assertSame(['id', 'status', 'total'], $registry->recordSource('order')->fields);
        $this->assertSame(['id' => 'integer', 'status' => 'string'], $registry->recordSource('order')->types);
        $this->assertSame(['id', 'tags'], $registry->recordSource('tagged')->fields);
        $this->assertSame(['id' => 'integer', 'tags' => 'string[]'], $registry->recordSource('tagged')->types);
        $registry->record('plain', 'App\\Order', ['id', 'status', 'total']);
        $this->assertSame([], $registry->recordSource('plain')->types);
    }

    // Fails without: RecordSource::version() naming the class and the names of the fields, never their types
    public function test_a_records_types_enter_no_version(): void
    {
        $registry = new Registry;
        $registry->record('typed', 'App\\Order', ['id' => 'integer', 'status' => 'string', 'total']);
        $registry->record('plain', 'App\\Order', ['id', 'status', 'total']);
        $registry->record('declared', 'App\\Order', ['id' => 'integer'], '2');

        $this->assertSame('App\\Order|id,status,total', $registry->recordSource('typed')->version());
        $this->assertSame($registry->recordSource('plain')->version(), $registry->recordSource('typed')->version());
        $this->assertSame('App\\Order|id|2', $registry->recordSource('declared')->version());
    }

    /** @return array<string, array{array<int|string, mixed>, string}> */
    public static function badTypes(): array
    {
        $type = 'A field\'s type is string, number, integer or boolean, with [] after it for a list: ';

        return [
            'a word of its own' => [['id' => 'int'], $type.'"int" for id.'],
            'a list of lists' => [['tags' => 'string[][]'], $type.'"string[][]" for tags.'],
            'a capital' => [['total' => 'Number'], $type.'"Number" for total.'],
            'no text' => [['paid' => true], $type.'"bool" for paid.'],
            'a name that does not fit' => [['first name' => 'string'], 'A field\'s name is a letter or _ and then letters, digits or _, 64 at most: "first name".'],
        ];
    }

    // Fails without: the check of each type in Registry::record()
    /** @param  array<int|string, mixed>  $fields */
    #[DataProvider('badTypes')]
    public function test_a_records_type_that_does_not_fit_is_refused_with_its_sentence(array $fields, string $sentence): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($sentence);

        (new Registry)->record('order', 'App\\Order', $fields);
    }

    // Fails without: Registry::event() giving holds to the source, read as a record's fields are
    public function test_an_event_holds_the_fields_the_application_names_each_with_its_type_or_none(): void
    {
        $registry = new Registry;
        $registry->event('paid', 'App\\Paid', fn () => [], '3', holds: ['total' => 'number', 'email']);
        $registry->event('bare', 'App\\Paid', fn () => [], '3');

        $this->assertSame(['email' => null, 'total' => 'number'], $registry->eventSource('paid')->holds);
        $this->assertSame([], $registry->eventSource('bare')->holds);
        $this->assertSame($registry->eventSource('bare')->version(), $registry->eventSource('paid')->version());
    }

    // Fails without: the check of what an event holds in Registry::event()
    /** @param  array<int|string, mixed>  $holds */
    #[DataProvider('badTypes')]
    public function test_what_an_event_holds_is_checked_as_a_records_fields_are(array $holds, string $sentence): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($sentence);

        (new Registry)->event('paid', 'App\\Paid', fn () => [], holds: $holds);
    }
}
