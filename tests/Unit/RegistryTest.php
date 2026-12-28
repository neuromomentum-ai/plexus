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

    // Fails without: Registry::guard() keeping the fields it is given and guardValidates() reading the validator
    public function test_a_guard_keeps_its_fields_and_says_whether_it_validates(): void
    {
        $fields = [['key' => 'limit', 'label' => 'Limit', 'kind' => 'number']];
        $registry = new Registry;
        $registry->guard('max_length', fn (string $text) => $text, ['limit'], '1', fn (array $config) => [], $fields);

        $this->assertSame($fields, $registry->guardFields('max_length'));
        $this->assertTrue($registry->guardValidates('max_length'));
    }

    // Fails without: Registry::check() keeping the fields it is given and checkValidates() reading the validator
    public function test_a_check_keeps_its_fields_and_says_whether_it_validates(): void
    {
        $fields = [
            ['key' => 'node', 'label' => 'Node', 'kind' => 'node'],
            ['key' => 'port', 'label' => 'Port', 'kind' => 'port', 'of' => 'node'],
        ];
        $registry = new Registry;
        $registry->check('left_by', fn () => null, ['node', 'port'], null, $fields);

        $this->assertSame($fields, $registry->checkFields('left_by'));
        $this->assertFalse($registry->checkValidates('left_by'));
    }

    /** @return array<string, array{string, list<mixed>, string}> */
    public static function undrawableFields(): array
    {
        $fields = [
            ['key' => 'tone', 'label' => 'Tone', 'kind' => 'json'],
            ['key' => 'tone', 'label' => 'Tone again', 'kind' => 'text'],
        ];

        return [
            // Fails without: Registry::guard() asking Fields::problems() of its fields
            'a guard' => ['guard', $fields, 'The fields of the guard house: tone is of the kind json, which a guard\'s or a check\'s field may not be.'],
            // Fails without: Registry::check() asking Fields::problems() of its fields
            'a check' => ['check', $fields, 'The fields of the check house: tone is of the kind json, which a guard\'s or a check\'s field may not be.'],
            // Fails without: Fields::problems() refusing a field whose key is missing
            'a guard with a field that has no key' => ['guard', [['label' => 'Limit', 'kind' => 'number']], 'The fields of the guard house: a field has no key.'],
            // Fails without: Fields::problems() refusing an entry that is no array
            'a check with an entry that is no field' => ['check', ['limit'], 'The fields of the check house: an entry is not a field.'],
        ];
    }

    // Fails without: a registration refusing a list of fields that Fields::problems() finds fault with
    #[DataProvider('undrawableFields')]
    public function test_fields_that_cannot_be_drawn_are_refused_at_registration(string $kind, array $fields, string $sentence): void
    {
        $registry = new Registry;

        try {
            $kind === 'guard'
                ? $registry->guard('house', fn (string $text) => $text, [], null, null, $fields)
                : $registry->check('house', fn () => null, [], null, $fields);
        } catch (InvalidArgumentException $e) {
            $this->assertSame($sentence, $e->getMessage());
            $this->assertSame([], $kind === 'guard' ? $registry->guards() : $registry->checks());

            return;
        }
        $this->fail('The fields were taken.');
    }

    // Fails without: Registry::guard() handing Fields::problems() the keys of the guard node
    public function test_a_guards_field_keyed_as_its_node_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The fields of the guard house: use is a key of the guard node itself.');

        (new Registry)->guard('house', fn (string $text) => $text, [], null, null, [['key' => 'use', 'label' => 'Use', 'kind' => 'text']]);
    }

    // Fails without: 'text' among the keys of the guard node that Registry::guard() hands Fields::problems()
    public function test_a_guards_field_keyed_text_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The fields of the guard house: text is a key of the guard node itself.');

        (new Registry)->guard('house', fn (string $text) => $text, [], null, null, [['key' => 'text', 'label' => 'Text', 'kind' => 'text']]);
    }

    /** @return array<string, array{string}> */
    public static function reservedKeys(): array
    {
        return ['try_again' => ['try_again'], 'on_failure' => ['on_failure']];
    }

    // Fails without: Registry::node() refusing a form that uses a reserved key
    #[DataProvider('reservedKeys')]
    public function test_a_type_whose_form_uses_a_reserved_key_is_refused(string $key): void
    {
        $type = new class($key) extends Node
        {
            public function __construct(private readonly string $key) {}

            public function type(): string
            {
                return 'host.taken';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function form(): array
            {
                return [['key' => $this->key, 'label' => 'Mine', 'kind' => 'text']];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                throw new \LogicException('not run in this test');
            }
        };
        $registry = new Registry;

        try {
            $registry->node($type);
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('host.taken', $e->getMessage());
            $this->assertStringContainsString($key, $e->getMessage());
            $this->assertFalse($registry->has('host.taken'));

            return;
        }
        $this->fail('The type was taken.');
    }

    // Fails without: the reserved keys among what Registry::guard() hands Fields::problems()
    #[DataProvider('reservedKeys')]
    public function test_a_guard_whose_options_use_a_reserved_key_is_refused(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The fields of the guard max_length: {$key} is a key of the guard node itself.");

        (new Registry)->guard('max_length', fn (string $text) => $text, [], null, null, [['key' => $key, 'label' => 'Mine', 'kind' => 'text']]);
    }

    // Fails without: Registry::guard() looking for a reserved key among what the guard requires
    #[DataProvider('reservedKeys')]
    public function test_a_guard_that_requires_a_reserved_key_is_refused(string $key): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The fields of the guard max_length: {$key} is a key of the guard node itself.");

        (new Registry)->guard('max_length', fn (string $text) => $text, [$key]);
    }

    // Fails without: Registry::check() handing Fields::problems() the key of the check and no more
    public function test_a_checks_field_keyed_text_is_registered(): void
    {
        $registry = new Registry;

        $registry->check('house', fn () => null, [], null, [['key' => 'text', 'label' => 'Text', 'kind' => 'text']]);

        $this->assertTrue($registry->hasCheck('house'));
    }

    // Fails without: Registry::check() handing Fields::problems() the key of the check
    public function test_a_checks_field_keyed_as_its_node_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The fields of the check house: use is a key of the check itself.');

        (new Registry)->check('house', fn () => null, [], null, [['key' => 'use', 'label' => 'Use', 'kind' => 'text']]);
    }

    // Fails without: the provider giving the package's guards and checks their fields
    public function test_the_packages_guards_and_checks_say_their_fields(): void
    {
        $registry = $this->app->make(Registry::class);

        $this->assertSame([['key' => 'fallback', 'label' => 'Fallback', 'kind' => 'long_text', 'help' => 'What is answered in the place of an empty text. Required.']], $registry->guardFields('not_empty'));
        $this->assertSame([
            ['key' => 'pattern', 'label' => 'Pattern', 'kind' => 'pattern', 'help' => 'A regular expression with its delimiters. A text that matches is held back. Required.'],
            ['key' => 'fallback', 'label' => 'Fallback', 'kind' => 'long_text', 'help' => 'What is answered in the place of a text held back. Required.'],
        ], $registry->guardFields('withhold'));
        $this->assertSame([
            'contains_any' => [['key' => 'phrases', 'label' => 'Phrases', 'kind' => 'list', 'add' => 'Add a phrase', 'help' => 'The answer must hold at least one of them.']],
            'ends_at' => [['key' => 'node', 'label' => 'Node', 'kind' => 'node', 'help' => 'A node a run can end at.']],
            'equals' => [['key' => 'text', 'label' => 'Text', 'kind' => 'long_text', 'help' => 'The answer must be this text.']],
            'is_fixed' => [],
            'left_by' => [['key' => 'node', 'label' => 'Node', 'kind' => 'node'], ['key' => 'port', 'label' => 'Port', 'kind' => 'port', 'of' => 'node']],
            'matches_none' => [['key' => 'patterns', 'label' => 'Patterns', 'kind' => 'list', 'of' => 'pattern', 'add' => 'Add a pattern', 'help' => 'Regular expressions with their delimiters. The answer may match none.']],
            'no_new_numbers' => [],
        ], array_combine($registry->checks(), array_map($registry->checkFields(...), $registry->checks())));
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

    // Fails without: Registry::mailbox() keeping the name for hasMailbox() and mailboxes() to answer
    public function test_a_mailbox_is_registered_by_name(): void
    {
        $registry = new Registry;
        $registry->mailbox('support');

        $this->assertTrue($registry->hasMailbox('support'));
        $this->assertFalse($registry->hasMailbox('sales'));
        $this->assertSame(['support'], $registry->mailboxes());
    }

    // Fails without: Registry::mailbox() checking the name as record() checks a record's
    public function test_a_mailbox_name_is_checked_as_a_source_name_is(): void
    {
        foreach (['no spaces', '', str_repeat('a', 65)] as $name) {
            try {
                (new Registry)->mailbox($name);
                $this->fail("The name \"{$name}\" was accepted.");
            } catch (InvalidArgumentException $error) {
                $this->assertSame("A source's name is 1 to 64 of A-Z, a-z, 0-9, _ and -: \"{$name}\".", $error->getMessage());
            }
        }
    }

    // Fails without: the mailboxes kept by name, so a name registered again stays one
    public function test_the_same_mailbox_twice_is_listed_once(): void
    {
        $registry = new Registry;
        $registry->mailbox('support');
        $registry->mailbox('support');

        $this->assertSame(['support'], $registry->mailboxes());
    }

    // Fails without: mailboxes() sorting the names, as records() does
    public function test_the_mailboxes_are_sorted(): void
    {
        $registry = new Registry;
        $registry->mailbox('support');
        $registry->mailbox('sales');

        $this->assertSame(['sales', 'support'], $registry->mailboxes());
    }

    // Fails without: the mailboxes kept apart from the records
    public function test_a_mailbox_and_a_record_may_share_a_name(): void
    {
        $registry = new Registry;
        $registry->record('orders', 'App\\Order', ['id']);
        $registry->mailbox('orders');

        $this->assertTrue($registry->hasRecord('orders'));
        $this->assertTrue($registry->hasMailbox('orders'));
    }
}
