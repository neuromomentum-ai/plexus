<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\ToolArguments;
use NeuroMomentum\Plexus\Tests\Support\LookupTool;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\ToolDescriptions;
use PHPUnit\Framework\Attributes\DataProvider;
use Workbench\App\FindOrdersTool;

class ToolArgumentsTest extends TestCase
{
    /** What one argument called `a` reaches the tool as; an empty array where it is left out. */
    private function typed(
        string $type,
        string $template,
        bool $required = false,
        array $oneOf = [],
        mixed $value = null,
        bool $nullable = false,
    ): array {
        $context = new RunContext(['value' => $value]);
        $declared = ['a' => ['type' => $type, 'one_of' => $oneOf, 'required' => $required, 'nullable' => $nullable]];

        return ToolArguments::typed($declared, ['a' => $template], $context);
    }

    public static function fitting(): array
    {
        return [
            'a text' => ['string', ' two ', [], ' two '],
            'an empty text stays' => ['string', '', [], ''],
            'a named value' => ['string', 'small', ['small', 'large'], 'small'],
            'an empty text that is a named value' => ['string', '', ['', 'large'], ''],
            'a whole number, trimmed' => ['integer', " -12\n", [], -12],
            'a whole number with leading zeros' => ['integer', '007', [], 7],
            'a number' => ['number', ' 2.5 ', [], 2.5],
            'a whole number where a number is declared' => ['number', '3', [], 3],
            'a named whole number' => ['integer', '2', ['1', '2'], 2],
            'a named number written with a fraction' => ['number', '2.0', ['1', '2'], 2.0],
            'true' => ['boolean', 'TRUE', [], true],
            'one' => ['boolean', '1', [], true],
            'yes' => ['boolean', 'Yes', [], true],
            'false' => ['boolean', 'False', [], false],
            'zero' => ['boolean', '0', [], false],
            'no' => ['boolean', 'no', [], false],
        ];
    }

    // Fails without: each row of the declared types turning the text into its type.
    #[DataProvider('fitting')]
    public function test_a_text_becomes_the_declared_type(
        string $type,
        string $template,
        array $oneOf,
        mixed $expected,
    ): void {
        $this->assertSame(['a' => $expected], $this->typed($type, $template, oneOf: $oneOf));
    }

    public static function empty(): array
    {
        return [
            'a named value' => ['string', '', ['small']],
            'a whole number' => ['integer', ' ', []],
            'a number' => ['number', '', []],
            'yes or no' => ['boolean', '', []],
            'a list' => ['array', '', []],
            'a group of fields' => ['object', '{{ input.value }}', []],
            'a placeholder of nothing' => ['integer', '{{ input.value }}', []],
        ];
    }

    // Fails without: an empty argument that is not required left out of the call.
    #[DataProvider('empty')]
    public function test_an_empty_argument_that_is_not_required_is_left_out(
        string $type,
        string $template,
        array $oneOf,
    ): void {
        $this->assertSame([], $this->typed($type, $template, oneOf: $oneOf));
    }

    // Fails without: an empty argument that is required and may be null sent as null, which its schema allows.
    #[DataProvider('empty')]
    public function test_an_empty_argument_that_is_required_and_may_be_null_is_sent_as_null(
        string $type,
        string $template,
        array $oneOf,
    ): void {
        $this->assertSame(['a' => null], $this->typed($type, $template, true, $oneOf, nullable: true));
    }

    public static function unfit(): array
    {
        return [
            'words for a whole number' => ['integer', 'ten', [], 'a whole number'],
            'a fraction for a whole number' => ['integer', '1.5', [], 'a whole number'],
            'a whole number past the range' => ['integer', '99999999999999999999', [], 'a whole number'],
            'words for a number' => ['number', 'ten', [], 'a number'],
            'a number that is not finite' => ['number', '1e999', [], 'a number'],
            'another word for yes' => ['boolean', 'on', [], 'true or false'],
            'another value than the named ones' => ['string', 'medium', ['small', 'large'], 'one of small, large'],
            'a number that is not named' => ['integer', '3', ['1', '2'], 'one of 1, 2'],
            'a required number that is empty' => ['number', '', [], 'a number'],
            'a required whole number that is empty' => ['integer', '', [], 'a whole number'],
            'a required named value that is empty' => ['string', '', ['small', 'large'], 'one of small, large'],
            'a required yes or no that is empty' => ['boolean', '', [], 'true or false'],
        ];
    }

    // Fails without: the sentence that names the argument and what it must be.
    #[DataProvider('unfit')]
    public function test_a_text_that_does_not_fit_fails_with_a_sentence(
        string $type,
        string $template,
        array $oneOf,
        string $must,
    ): void {
        $this->expectExceptionObject(new \UnexpectedValueException("The argument a must be {$must}."));

        $this->typed($type, $template, required: true, oneOf: $oneOf);
    }

    // Fails without: a list or a group handed on as the value at the placeholder's path, not as its text.
    public function test_a_list_and_a_group_are_the_value_at_the_placeholder(): void
    {
        $list = [1, ['b' => true]];

        $this->assertSame(['a' => $list], $this->typed('array', '{{ input.value }}', value: $list));
        $this->assertSame(['a' => ['b' => 1.5]], $this->typed('object', '{{input.value}}', value: ['b' => 1.5]));
        $this->assertSame(['a' => []], $this->typed('array', '{{ input.value }}', value: []));
        $this->assertSame(['a' => []], $this->typed('object', '{{ input.value }}', value: []));
    }

    public static function notHandedOn(): array
    {
        return [
            'a text of JSON' => ['array', '[1]', null, 'a list'],
            'a text in the run' => ['array', '{{ input.value }}', '[1]', 'a list'],
            'a group for a list' => ['array', '{{ input.value }}', ['b' => 1], 'a list'],
            'a list for a group' => ['object', '{{ input.value }}', [1], 'a group of fields'],
            'more than one placeholder' => ['array', '{{ input.value }}{{ input.value }}', [1], 'a list'],
            'a placeholder with a space after it' => ['object', '{{ input.value }} ', ['b' => 1], 'a group of fields'],
            'a required value of nothing' => ['array', '{{ input.value }}', null, 'a list'],
            'a required group of nothing' => ['object', '{{ input.gone }}', null, 'a group of fields'],
        ];
    }

    // Fails without: a list or a group refused unless the template is one placeholder and its value is of that kind.
    #[DataProvider('notHandedOn')]
    public function test_anything_else_is_no_list_and_no_group(
        string $type,
        string $template,
        mixed $value,
        string $must,
    ): void {
        $this->expectExceptionObject(new \UnexpectedValueException("The argument a must be {$must}."));

        $this->typed($type, $template, required: true, value: $value);
    }

    // Fails without: an argument the schema does not name sent as its rendered text, in the node's order.
    public function test_an_argument_the_schema_does_not_name_is_sent_as_text(): void
    {
        $declared = ['n' => ['type' => 'integer', 'one_of' => [], 'required' => false, 'nullable' => false]];

        $arguments = ToolArguments::typed($declared, ['other' => '7', 'n' => '7', 'blank' => ''], new RunContext([]));

        $this->assertSame(['other' => '7', 'n' => 7, 'blank' => ''], $arguments);
    }

    // Fails without: the problems of a save being those of the fixed values alone, one sentence each.
    public function test_the_problems_are_those_of_the_fixed_values(): void
    {
        $number = ['type' => 'integer', 'one_of' => [], 'required' => false, 'nullable' => false];
        $list = ['type' => 'array'] + $number;
        $declared = ['n' => $number, 'm' => $number, 'read' => $number, 'empty' => $number, 'l' => $list];
        $templates = ['n' => 'ten', 'm' => '3', 'read' => 'ten {{ input.n }}', 'empty' => '', 'l' => '[1]'];

        $this->assertSame(
            ['The argument n must be a whole number.', 'The argument l must be a list.'],
            ToolArguments::problems($declared, $templates),
        );
    }

    // Fails without: a nullable type read as the type it names beside null.
    public function test_a_nullable_integer_is_a_whole_number(): void
    {
        $declared = ToolDescriptions::declared(new class extends LookupTool
        {
            public function schema(JsonSchema $schema): array
            {
                return ['a' => $schema->integer()->nullable()];
            }
        });

        $this->assertSame(['a' => 5], ToolArguments::typed($declared, ['a' => '5'], new RunContext([])));
        $this->assertSame([], ToolArguments::typed($declared, ['a' => ''], new RunContext([])));
    }

    /** What the arguments reach the tool `find_orders` as, or a tool with the schema given. */
    private function given(array $arguments, array $input = [], ?\Closure $schema = null): array
    {
        $tool = $schema === null ? new FindOrdersTool : new class($schema) extends LookupTool
        {
            public function __construct(private readonly \Closure $says) {}

            public function schema(JsonSchema $schema): array
            {
                return ($this->says)($schema);
            }
        };

        return ToolArguments::typed(ToolDescriptions::declared($tool), $arguments, new RunContext($input));
    }

    // Fails without: an entry of a list and of a group read as a sub-flow's input is, in a call and not as a text.
    public function test_a_list_typed_by_hand_and_a_group_reach_the_tool_as_such(): void
    {
        $arguments = [
            'customer' => 'Ann',
            'tags' => ['value' => ['gift', 'late']],
            'placed' => ['fields' => ['from' => '{{ input.day }}', 'to' => ['path' => 'input.day']]],
        ];

        $this->assertSame([
            'customer' => 'Ann',
            'tags' => ['gift', 'late'],
            'placed' => ['from' => '2027-01-01', 'to' => '2027-01-01'],
        ], $this->given($arguments, ['day' => '2027-01-01']));
        $this->assertSame(['tags' => ['a']], $this->given(['tags' => ['path' => 'input.tags']], ['tags' => ['a']]));
    }

    // Fails without: each text in a group turned into its field's type by the rules an argument has.
    public function test_a_text_in_a_group_becomes_its_fields_type(): void
    {
        $schema = fn (JsonSchema $schema) => ['size' => $schema->object([
            'wide' => $schema->integer(), 'high' => $schema->number(), 'bold' => $schema->boolean(), 'note' => $schema->string(),
        ])];

        $fields = ['wide' => ' 4 ', 'high' => ['path' => 'input.high'], 'bold' => '', 'note' => '7', 'other' => '8'];

        $this->assertSame(
            ['size' => ['wide' => 4, 'high' => 2.5, 'note' => '7', 'other' => '8']],
            $this->given(['size' => ['fields' => $fields]], ['high' => '2.5'], $schema),
        );
        $this->expectExceptionObject(new \UnexpectedValueException('The argument size.wide must be a whole number.'));
        $this->given(['size' => ['fields' => ['wide' => 'four']]], schema: $schema);
    }

    public static function wrongEntries(): array
    {
        return [
            'a text among numbers' => [['sizes' => ['value' => [1, 'two']]], 'The argument sizes must be a list of numbers.'],
            'a text for a list' => [['sizes' => ['value' => 'two']], 'The argument sizes must be a list of numbers.'],
            'an item no group of rows' => [['rows' => ['value' => [['n' => 1], 2]]], 'The argument rows must be a list of groups.'],
            'a field of an item' => [['rows' => ['value' => [['n' => 'one']]]], 'The argument rows.0.n must be a whole number.'],
            'a group without what it must have' => [['one' => ['fields' => ['m' => 'x']]], 'The argument one.n is required.'],
            'a list for a deep group' => [['deep' => ['value' => [1]]], 'The argument deep must be a group of fields.'],
        ];
    }

    // Fails without: the whole of an entry asked against the schema, in a call and, for one that reads nothing, at a save.
    #[DataProvider('wrongEntries')]
    public function test_an_entry_that_does_not_fit_is_refused_in_a_call_and_at_a_save(array $arguments, string $sentence): void
    {
        $schema = function (JsonSchema $schema): array {
            $row = fn () => $schema->object(['n' => $schema->integer()->required(), 'm' => $schema->string()]);

            return [
                'sizes' => $schema->array()->items($schema->number()),
                'rows' => $schema->array()->items($row()),
                'one' => $row(),
                'deep' => $schema->object(['row' => $row()]),
            ];
        };
        $tool = new class($schema) extends LookupTool
        {
            public function __construct(private readonly \Closure $says) {}

            public function schema(JsonSchema $schema): array
            {
                return ($this->says)($schema);
            }
        };

        $this->assertSame([$sentence], ToolArguments::problems(ToolDescriptions::declared($tool), $arguments));
        $this->expectExceptionObject(new \UnexpectedValueException($sentence));
        $this->given($arguments, schema: $schema);
    }

    // Fails without: the rules of an empty argument kept for one that is an entry.
    public function test_an_entry_that_gives_nothing_is_left_out(): void
    {
        $arguments = ['tags' => ['path' => 'input.gone'], 'placed' => ['fields' => []], 'limit' => ['value' => 5]];

        $this->assertSame(['limit' => 5], $this->given($arguments));
        $this->assertSame([], ToolArguments::fixed(['a' => ['path' => 'x.y'], 'b' => ['fields' => ['c' => '{{ x.y }}']]]));
        $this->assertSame(['placed', 'limit'], array_keys(ToolArguments::fixed($arguments)));
    }
}
