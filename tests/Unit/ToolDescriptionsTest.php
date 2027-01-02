<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\Support\QuietTool;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\ToolDescriptions;
use NeuroMomentum\Plexus\Tools\ReadFeed;
use Workbench\App\FindOrdersTool;

class ToolDescriptionsTest extends TestCase
{
    private const Q = ['name' => 'q', 'description' => null, 'type' => 'string', 'required' => true];

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
    }

    private function descriptions(): ToolDescriptions
    {
        return new ToolDescriptions($this->registry, $this->app);
    }

    // Fails without: arguments() reading the names and the descriptions of the tool's schema, in its order.
    public function test_the_arguments_of_a_tool_are_the_names_of_its_schema_with_their_descriptions(): void
    {
        $this->registry->tool('read_feed', ReadFeed::class);
        $this->registry->tool('lookup', LookupTool::class);

        $this->assertSame([
            ['name' => 'feeds', 'description' => 'The names of the feeds to read, separated by commas.', 'type' => 'string', 'required' => false],
            ['name' => 'limit', 'description' => 'The most items to give from each feed, 1 to 50; 20 when not given.', 'type' => 'string', 'required' => false],
            ['name' => 'since_hours', 'description' => 'Leave out items published more than this many hours ago, 1 to 8760; 36 when not given.', 'type' => 'string', 'required' => false],
            ['name' => 'items', 'description' => 'A JSON list of items to use instead of fetching feeds: [{"feed", "title", "link", "published", "summary"}].', 'type' => 'string', 'required' => false],
        ], $this->descriptions()->arguments('read_feed'));
        $this->assertSame([self::Q], $this->descriptions()->arguments('lookup'));
    }

    // Fails without: each argument said as a field of an input is, by what its schema names.
    public function test_each_argument_says_its_type_as_a_field_of_an_input_does(): void
    {
        $this->registry->tool('find_orders', FindOrdersTool::class);

        $said = $this->descriptions()->arguments('find_orders');

        $days = [
            ['name' => 'from', 'description' => 'The first day, as 2027-01-31.', 'type' => 'string', 'required' => false],
            ['name' => 'to', 'description' => 'The last day, as 2027-01-31.', 'type' => 'string', 'required' => false],
        ];
        $this->assertSame([
            ['customer', 'string', true, [], false, []],
            ['status', 'string', false, ['open', 'paid', 'returned'], false, []],
            ['limit', 'integer', false, [], false, []],
            ['gift', 'boolean', false, [], false, []],
            ['tags', 'string', false, [], true, []],
            ['placed', 'group', false, [], false, $days],
        ], array_map(self::shape(...), $said));
        $this->assertArrayNotHasKey('from_run', $said[4]);
    }

    /** @return array{string, string, bool, list<string>, bool, list<array<string, mixed>>} */
    private static function shape(array $argument): array
    {
        return [
            $argument['name'], $argument['type'], $argument['required'], $argument['one_of'] ?? [], $argument['list'] ?? false,
            $argument['fields'] ?? [],
        ];
    }

    // Fails without: an argument the form has no piece for said to take a value from the run alone.
    public function test_an_argument_too_deep_for_a_form_takes_a_value_from_the_run(): void
    {
        $this->registry->tool('deep', fn () => new class extends LookupTool
        {
            public function schema(JsonSchema $schema): array
            {
                $plain = $schema->object(['n' => $schema->integer()->required()]);

                return [
                    'rows' => $schema->array()->items($plain),
                    'nested' => $schema->object(['inner' => $plain]),
                    'listed' => $schema->object(['names' => $schema->array()->items($schema->string())]),
                    'lists' => $schema->array()->items($schema->array()->items($schema->string())),
                    'deep_rows' => $schema->array()->items($schema->object(['inner' => $plain])),
                    'of_nothing' => $schema->array(),
                    'free' => $schema->object(),
                    'may_be_null' => $schema->integer()->nullable()->required(),
                ];
            }
        });

        $said = array_column($this->descriptions()->arguments('deep'), null, 'name');

        $n = ['name' => 'n', 'description' => null, 'type' => 'integer', 'required' => true];
        $this->assertSame(['rows', 'group', false, [], true, [$n]], self::shape($said['rows']));
        $kinds = array_map(fn (array $one) => [$one['type'], $one['list'] ?? false, $one['from_run'] ?? false], array_slice($said, 1));
        $this->assertSame([
            'nested' => ['any', false, true],
            'listed' => ['any', false, true],
            'lists' => ['any', true, true],
            'deep_rows' => ['any', true, true],
            'of_nothing' => ['any', true, true],
            'free' => ['any', false, true],
            'may_be_null' => ['integer', false, false],
        ], $kinds);
        // Left empty it is sent as null, so a person need not fill it.
        $this->assertFalse($said['may_be_null']['required']);
    }

    // Fails without: an argument that names none told from one that cannot be read.
    public function test_a_tool_that_takes_nothing_says_so(): void
    {
        $this->registry->tool('quiet', QuietTool::class);

        $this->assertSame([], $this->descriptions()->arguments('quiet'));
    }

    // Fails without: the catch around the making of the tool in arguments().
    public function test_a_tool_that_cannot_be_made_has_no_arguments_and_no_description(): void
    {
        $this->registry->tool('broken', fn () => throw new \RuntimeException('cannot be made here'));
        $descriptions = $this->descriptions();

        $this->assertNull($descriptions->arguments('broken'));
        $this->assertNull($descriptions->of('broken'));
    }

    // Fails without: the catch around the reading of the schema, apart from the description's.
    public function test_a_schema_that_cannot_be_read_leaves_the_arguments_null_and_the_description_as_read(): void
    {
        $this->registry->tool('own_type', fn () => new class extends LookupTool
        {
            public function schema(JsonSchema $schema): array
            {
                return ['q' => new class extends Type {}];
            }
        });
        $descriptions = $this->descriptions();

        $this->assertNull($descriptions->arguments('own_type'));
        $this->assertSame('Looks a word up.', $descriptions->of('own_type'));
    }

    // Fails without: a description that is not UTF-8 cleaned as the tool's own description is.
    public function test_an_arguments_description_that_is_not_utf_8_is_cleaned(): void
    {
        $this->registry->tool('latin', fn () => new class extends LookupTool
        {
            public function schema(JsonSchema $schema): array
            {
                return ['q' => $schema->string()->description("A caf\xE9.")];
            }
        });

        $this->assertSame([['name' => 'q', 'description' => 'A caf?.', 'type' => 'string', 'required' => false]], $this->descriptions()->arguments('latin'));
    }

    // Fails without: an argument whose name is not UTF-8 left out, so the registry's answer can still be encoded.
    public function test_an_argument_whose_name_is_not_utf_8_is_left_out(): void
    {
        $this->registry->tool('latin_name', fn () => new class extends LookupTool
        {
            public function schema(JsonSchema $schema): array
            {
                return ["caf\xE9" => $schema->string(), 'q' => $schema->string()];
            }
        });

        $this->assertSame([array_merge(self::Q, ['required' => false])], $this->descriptions()->arguments('latin_name'));
    }

    // Fails without: one making of the tool kept for of() and arguments() together.
    public function test_a_tool_is_made_once_for_its_description_and_its_arguments(): void
    {
        $made = 0;
        $this->registry->tool('counted', function () use (&$made) {
            $made++;

            return new LookupTool;
        });
        $descriptions = $this->descriptions();

        $descriptions->arguments('counted');
        $descriptions->of('counted');
        $descriptions->arguments('counted');

        $this->assertSame(1, $made);
    }

    // Fails without: declared() reading each argument's type, named values, need and leave to be null from the one reading of the schema.
    public function test_what_a_tool_declares_of_its_arguments_is_read_from_its_schema(): void
    {
        $tool = new class extends LookupTool
        {
            public function schema(JsonSchema $schema): array
            {
                return [
                    'text' => $schema->string()->required(),
                    'size' => $schema->string()->enum(['small', 'large']),
                    'count' => $schema->integer()->enum([1, 2, null])->nullable()->required(),
                    'either' => $schema->union(['number', 'string']),

                    '7' => $schema->boolean(),
                ];
            }
        };

        $said = fn (string $type, array $oneOf = [], bool $required = false, bool $nullable = false) => [
            'type' => $type,
            'one_of' => $oneOf,
            'required' => $required,
            'nullable' => $nullable,
        ];

        $this->assertSame([
            'text' => $said('string', required: true),
            'size' => $said('string', ['small', 'large']),
            'count' => $said('integer', ['1', '2'], true, true),
            'either' => $said('number'),

            7 => $said('boolean'),
        ], ToolDescriptions::declared($tool));
    }

    // Fails without: a schema of an argument that names no type read as a text.
    public function test_an_argument_with_no_type_is_read_as_a_text(): void
    {
        if (! method_exists(JsonSchemaTypeFactory::class, 'anyOf')) {
            $this->markTestSkipped('This Laravel writes no schema without a type: it has no anyOf().');
        }

        $declared = ToolDescriptions::declared(new class extends LookupTool
        {
            public function schema(JsonSchema $schema): array
            {
                return ['any' => $schema->anyOf([$schema->integer(), $schema->boolean()])];
            }
        });

        $this->assertSame('string', $declared['any']['type']);
    }

    // Fails without: declared() answering nothing for a schema that cannot be read or names no argument.
    public function test_a_schema_that_cannot_be_read_or_names_nothing_declares_nothing(): void
    {
        $this->assertSame([], ToolDescriptions::declared(new QuietTool));
        $this->assertSame([], ToolDescriptions::declared(new class extends LookupTool
        {
            public function schema(JsonSchema $schema): array
            {
                return ['q' => new class extends Type {}];
            }
        }));
    }
}
