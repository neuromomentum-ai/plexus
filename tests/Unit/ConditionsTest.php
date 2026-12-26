<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\Trigger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionParameter;
use SensitiveParameter;
use stdClass;

class ConditionsTest extends TestCase
{
    private const FIELDS = ['status', 'total', 'closed_at'];

    private const ON = ['created', 'updated'];

    private function updated(array $fields, array $changed = []): array
    {
        return ['event' => 'updated', 'fields' => $fields, 'changed' => $changed];
    }

    // Fails without: a list of one condition of each operator, ten of them, and a null and a number among the values, being sound.
    public function test_a_sound_list_has_no_problem()
    {
        $this->assertSame([], Conditions::problems([
            ['field' => 'status', 'changed' => true],
            ['field' => 'status', 'equals' => 'paid'],
            ['field' => 'closed_at', 'not_equals' => null],
            ['field' => 'total', 'in' => [100, 129.5, null, 'x', true]],
        ], self::FIELDS, self::ON));

        $ten = array_fill(0, 10, ['field' => 'status', 'equals' => 'paid']);
        $this->assertSame([], Conditions::problems($ten, self::FIELDS, self::ON));
    }

    /** @return array<string, array{0: mixed, 1: list<string>, 2?: ?array, 3?: ?array}> */
    public static function unsound(): array
    {
        $paid = ['field' => 'status', 'equals' => 'paid'];
        $noList = ['when must list one to ten conditions, or be left out'];

        return [
            'a string' => ['paid', $noList],
            'null' => [null, $noList],
            'an object of keys' => [['field' => 'status', 'equals' => 'paid'], $noList],
            'an empty list' => [[], $noList],
            'eleven' => [array_fill(0, 11, $paid), $noList],
            'a string as a condition' => [['paid'], ['condition 1 must be an object']],
            'no field' => [[['equals' => 'paid']], ['condition 1 needs a field']],
            'an empty field' => [[['field' => '', 'equals' => 'paid']], ['condition 1 needs a field']],
            'a number as the field' => [[['field' => 5, 'equals' => 'paid']], ['condition 1 needs a field']],
            'a field of 65' => [[['field' => str_repeat('a', 65), 'equals' => 'paid']], ['condition 1 needs a field']],
            'a field of 64 characters of two bytes' => [[['field' => str_repeat('é', 64), 'equals' => 'paid']], ['condition 1: "'.str_repeat('é', 64).'" is not among the record\'s registered fields']],
            'a key it does not know' => [[['field' => 'status', 'equals' => 'paid', 'path' => 'x']], ['condition 1 has a key it does not know: "path"']],
            'a field not registered' => [[['field' => 'colour', 'equals' => 'paid']], ['condition 1: "colour" is not among the record\'s registered fields']],
            'two operators' => [[['field' => 'status', 'equals' => 'a', 'in' => ['a']]], ['condition 1 needs exactly one of changed, equals, not_equals, in, contains and not_contains']],
            'no operator' => [[['field' => 'status']], ['condition 1 needs exactly one of changed, equals, not_equals, in, contains and not_contains']],
            'changed false' => [[['field' => 'status', 'changed' => false]], ['condition 1: changed must be true']],
            'changed not true' => [[['field' => 'status', 'changed' => 1]], ['condition 1: changed must be true']],
            'changed on a record without updated' => [[['field' => 'status', 'changed' => true]], ['condition 1: changed needs a record whose events list updated'], self::FIELDS, ['created']],
            'changed on an event' => [[['field' => 'status', 'changed' => true]], ['condition 1: changed needs a record whose events list updated'], null, null],
            'equals an array' => [[['field' => 'status', 'equals' => ['a']]], ['condition 1: equals must be a string, a number, true, false or null']],
            'not_equals an array' => [[['field' => 'status', 'not_equals' => ['a']]], ['condition 1: not_equals must be a string, a number, true, false or null']],
            'in empty' => [[['field' => 'status', 'in' => []]], ['condition 1: in must list 1 to 50 values, each a string, a number, true, false or null']],
            'in 51' => [[['field' => 'status', 'in' => range(1, 51)]], ['condition 1: in must list 1 to 50 values, each a string, a number, true, false or null']],
            'in an object' => [[['field' => 'status', 'in' => ['a' => 1]]], ['condition 1: in must list 1 to 50 values, each a string, a number, true, false or null']],
            'in holding an array' => [[['field' => 'status', 'in' => ['a', ['b']]]], ['condition 1: in must list 1 to 50 values, each a string, a number, true, false or null']],
            'an object as a value' => [[['field' => 'status', 'equals' => new stdClass]], ['condition 1: equals must be a string, a number, true, false or null']],
            'the second is counted as 2' => [[$paid, ['field' => 'status']], ['condition 2 needs exactly one of changed, equals, not_equals, in, contains and not_contains']],
            'a key and a missing field, in the order of the sentences' => [[['path' => 'x', 'equals' => 'paid']], ['condition 1 needs a field', 'condition 1 has a key it does not know: "path"']],
            'an unknown key and a field not registered and no operator' => [[['field' => 'colour', 'path' => 'x']], ['condition 1 has a key it does not know: "path"', 'condition 1: "colour" is not among the record\'s registered fields', 'condition 1 needs exactly one of changed, equals, not_equals, in, contains and not_contains']],
            'a list as a condition' => [[['status', 'paid']], ['condition 1 needs a field', 'condition 1 has a key it does not know: "0"', 'condition 1 has a key it does not know: "1"', 'condition 1 needs exactly one of changed, equals, not_equals, in, contains and not_contains']],
        ];
    }

    // Fails without: each sentence of the brief, in its order, with the condition counted from 1.
    #[DataProvider('unsound')]
    public function test_each_unsound_shape_has_its_sentence(mixed $when, array $problems, ?array $fields = self::FIELDS, ?array $on = self::ON)
    {
        $this->assertSame($problems, Conditions::problems($when, $fields, $on));
    }

    // Fails without: an event's field being any name its code answers, since a list of fields is given for a record alone.
    public function test_an_events_field_is_not_checked_against_a_list()
    {
        $this->assertSame([], Conditions::problems([['field' => 'total', 'equals' => 100]], null, null));
    }

    // Fails without: every condition having to hold, not one of them.
    public function test_all_conditions_must_hold()
    {
        $when = [['field' => 'status', 'equals' => 'paid'], ['field' => 'total', 'in' => [100, 200]]];

        $this->assertTrue(Conditions::hold($when, $this->updated(['status' => 'paid', 'total' => 200])));
        $this->assertFalse(Conditions::hold($when, $this->updated(['status' => 'paid', 'total' => 300])));
        $this->assertFalse(Conditions::hold($when, $this->updated(['status' => 'new', 'total' => 200])));
    }

    // Fails without: `changed` being read from the input's changed list on an update alone.
    public function test_changed_holds_on_an_update_only_for_a_field_that_changed()
    {
        $when = [['field' => 'status', 'changed' => true]];

        $this->assertTrue(Conditions::hold($when, $this->updated(['status' => 'paid'], ['status'])));
        $this->assertFalse(Conditions::hold($when, $this->updated(['status' => 'paid'], ['total'])));
        $this->assertFalse(Conditions::hold($when, $this->updated(['status' => 'paid'])));
    }

    // Fails without: `changed` holding for a created or a deleted record, whose changes are not listed.
    public function test_changed_is_not_asked_of_a_created_or_a_deleted_record()
    {
        $when = [['field' => 'status', 'changed' => true], ['field' => 'status', 'equals' => 'paid']];

        $this->assertTrue(Conditions::hold($when, ['event' => 'created', 'fields' => ['status' => 'paid'], 'changed' => []]));
        $this->assertTrue(Conditions::hold($when, ['event' => 'deleted', 'fields' => ['status' => 'paid']]));
        $this->assertFalse(Conditions::hold($when, ['event' => 'created', 'fields' => ['status' => 'new'], 'changed' => []]));
    }

    // Fails without: two numbers being the same by value, and a number never being the same as a string, a boolean or null.
    public function test_a_number_equals_a_number_and_never_a_string()
    {
        $holds = fn (mixed $stored, mixed $value) => Conditions::hold([['field' => 'n', 'equals' => $value]], $this->updated(['n' => $stored]));

        $this->assertTrue($holds(129.0, 129));
        $this->assertTrue($holds(129, 129.0));
        $this->assertTrue($holds(129, 129));
        $this->assertFalse($holds('129.50', 129.5));
        $this->assertFalse($holds(129.5, '129.50'));
        $this->assertFalse($holds(1, true));
        $this->assertFalse($holds(0, null));
        $this->assertFalse($holds('1', 1));
        $this->assertFalse($holds(NAN, NAN));
        $this->assertFalse($holds(129.5, 129));
        $this->assertFalse($holds(1e300, 0));
        $this->assertFalse($holds(0, 1e300));
        $this->assertFalse($holds(-1e300, 0));
    }

    // Fails without: `in` and `not_equals` reading two numbers by value as `equals` does.
    public function test_the_number_rule_holds_for_in_and_not_equals()
    {
        $input = $this->updated(['n' => 129.0]);

        $this->assertTrue(Conditions::hold([['field' => 'n', 'in' => [1, 129]]], $input));
        $this->assertFalse(Conditions::hold([['field' => 'n', 'not_equals' => 129]], $input));
        $this->assertTrue(Conditions::hold([['field' => 'n', 'not_equals' => '129']], $input));
    }

    // Fails without: `changed` holding only when stored as true.
    public function test_changed_holds_only_when_stored_as_true()
    {
        $this->assertFalse(Conditions::hold([['field' => 'status', 'changed' => false]], ['event' => 'created', 'fields' => ['status' => 'a']]));
        $this->assertFalse(Conditions::hold([['field' => 'status', 'changed' => 1]], $this->updated(['status' => 'a'], ['status'])));
    }

    // Fails without: two ints being compared as ints, so no digit beyond 2 to the 53rd is lost.
    public function test_big_integers_are_compared_without_losing_a_digit()
    {
        $holds = fn (mixed $stored, mixed $value) => Conditions::hold([['field' => 'n', 'equals' => $value]], $this->updated(['n' => $stored]));

        $this->assertFalse($holds(9007199254740993, 9007199254740992));
        $this->assertTrue($holds(9007199254740993, 9007199254740993));
        $this->assertFalse($holds(9007199254740993, 9007199254740992.0));
    }

    // Fails without: null being a value that equals null, is not a date that is set, and is found in a list.
    public function test_null_is_a_value()
    {
        $input = $this->updated(['closed_at' => null, 'status' => 'new']);
        $set = $this->updated(['closed_at' => '2026-12-14', 'status' => 'new']);

        $this->assertTrue(Conditions::hold([['field' => 'closed_at', 'equals' => null]], $input));
        $this->assertFalse(Conditions::hold([['field' => 'closed_at', 'not_equals' => null]], $input));
        $this->assertTrue(Conditions::hold([['field' => 'closed_at', 'not_equals' => null]], $set));
        $this->assertFalse(Conditions::hold([['field' => 'closed_at', 'equals' => null]], $set));
        $this->assertTrue(Conditions::hold([['field' => 'closed_at', 'in' => [null, 'new']]], $input));
        $this->assertFalse(Conditions::hold([['field' => 'closed_at', 'in' => ['new']]], $input));
    }

    // Fails without: a field missing from the input meeting no condition, `not_equals` among them.
    public function test_a_field_the_input_does_not_hold_meets_no_condition()
    {
        $input = $this->updated(['total' => 1]);

        foreach ([['changed' => true], ['equals' => 'a'], ['equals' => null], ['not_equals' => 'a'], ['not_equals' => null], ['in' => [null]]] as $operator) {
            $this->assertFalse(Conditions::hold([['field' => 'status', ...$operator]], $input), json_encode($operator));
        }
        $this->assertFalse(Conditions::hold([['field' => 'status', 'changed' => true]], ['event' => 'created', 'fields' => ['total' => 1]]));
        $this->assertFalse(Conditions::hold([['field' => 'status', 'changed' => true]], $this->updated(['total' => 1], ['status'])));
        $this->assertFalse(Conditions::hold([['field' => 'status', 'equals' => 'a']], ['event' => 'updated']));
        $this->assertFalse(Conditions::hold([['field' => 'status', 'not_equals' => 'a']], ['event' => 'updated', 'fields' => 'x']));
    }

    /** @return array<string, array{0: mixed}> */
    public static function whatARowMayHold(): array
    {
        return [
            'a string' => ['paid'],
            'an integer' => [5],
            'null' => [null],
            'true' => [true],
            'a nested array' => [[[['field' => ['x']]], [[1, [2]]]]],
            'an object' => [new stdClass],
            'conditions of strange kinds' => [[null, 5, 'a', [], ['field' => null], ['field' => ['a'], 'equals' => 1], ['field' => 'status', 'in' => 'a'], ['field' => 'status', 'equals' => new stdClass], ['field' => 'status', 'changed' => []], ['field' => 'status', 'bogus' => 1]]],
        ];
    }

    // Fails without: no method throwing or warning on what a stored row may hold.
    #[DataProvider('whatARowMayHold')]
    public function test_nothing_throws_on_what_a_stored_row_may_hold(mixed $stored)
    {
        $inputs = [
            [],
            ['event' => 'updated', 'fields' => $stored, 'changed' => $stored],
            ['event' => 'updated', 'fields' => ['status' => $stored], 'changed' => 'status'],
            ['event' => $stored, 'fields' => ['status' => 'a'], 'changed' => [$stored]],
            ['event' => 'created', 'fields' => null, 'changed' => null],
        ];

        $this->assertIsArray(Conditions::problems($stored, self::FIELDS, self::ON));
        $this->assertIsArray(Conditions::problems($stored, null, null));
        $this->assertIsArray(Conditions::read($stored));
        if (is_array($stored)) {
            foreach ($inputs as $input) {
                $this->assertIsBool(Conditions::hold($stored, $input));
                $this->assertIsBool(Conditions::hold([['field' => 'status', 'changed' => true], ['field' => 'status', 'equals' => 'a']], $input));
                foreach ($stored as $condition) {
                    $this->assertIsBool(Conditions::hold([$condition], $input));
                }
            }
        }
    }

    // Fails without: `read` giving each sound condition as the page reads it and leaving out one that has a problem.
    public function test_read_gives_each_sound_condition_and_leaves_out_the_others()
    {
        $this->assertSame([
            ['field' => 'status', 'is' => 'changed', 'value' => null],
            ['field' => 'status', 'is' => 'equals', 'value' => 'paid'],
            ['field' => 'status', 'is' => 'not_equals', 'value' => null],
            ['field' => 'status', 'is' => 'in', 'value' => ['paid', 'sent']],
        ], Conditions::read([
            ['field' => 'status', 'changed' => true],
            ['field' => 'status', 'equals' => 'paid'],
            ['field' => '', 'equals' => 'paid'],
            ['field' => 'status', 'equals' => 'a', 'in' => ['a']],
            'paid',
            ['field' => 'status', 'not_equals' => null],
            ['field' => 'status', 'in' => ['paid', 'sent']],
        ]));
        $this->assertSame([], Conditions::read('paid'));
        $this->assertSame([], Conditions::read(null));
    }

    /** @return array<string, array{0: array<string, mixed>}> each would hold for the input, but for its problem */
    public static function conditionsWithAProblem(): array
    {
        return [
            'a key it does not know' => [['field' => 'status', 'equals' => 'paid', 'nope' => 1]],
            'two operators' => [['field' => 'status', 'equals' => 'paid', 'in' => ['paid']]],
            'a name past 64 characters' => [['field' => str_repeat('f', 65), 'equals' => 'paid']],
            'fifty-one values' => [['field' => 'status', 'in' => ['paid', ...range(1, 50)]]],
            'an array among the values' => [['field' => 'status', 'in' => ['paid', ['sent']]]],
        ];
    }

    // Fails without: hold() answering false for a condition that read() leaves out, whatever else in it would hold.
    #[DataProvider('conditionsWithAProblem')]
    public function test_a_condition_that_is_not_read_is_met_by_no_input(array $condition)
    {
        $input = $this->updated(['status' => 'paid', str_repeat('f', 65) => 'paid'], ['status']);

        $this->assertSame([], Conditions::read([$condition]));
        $this->assertFalse(Conditions::hold([$condition], $input));
        $this->assertFalse(Conditions::hold([['field' => 'status', 'equals' => 'paid'], $condition], $input));
    }

    /** @return array<string, array{class-string, string, string}> */
    public static function recordsValues(): array
    {
        return [
            'the input a trigger is asked of' => [Trigger::class, 'holds', 'input'],
            'the input the conditions are asked of' => [Conditions::class, 'hold', 'input'],
            'the input one condition is asked of' => [Conditions::class, 'holds', 'input'],
            'a text a part is looked for in' => [Conditions::class, 'has', 'text'],
            'a value looked for in a list' => [Conditions::class, 'among', 'stored'],
            'a value compared' => [Conditions::class, 'same', 'stored'],
            'a value compared as a whole number' => [Conditions::class, 'intEqualsFloat', 'whole'],
            'a value compared as a fraction' => [Conditions::class, 'intEqualsFloat', 'float'],
        ];
    }

    // Fails without: #[\SensitiveParameter] on each parameter that takes a record's values, so a trace leaves them out.
    #[DataProvider('recordsValues')]
    public function test_a_records_values_are_kept_out_of_a_trace(string $class, string $method, string $parameter)
    {
        $this->assertCount(1, (new ReflectionParameter([$class, $method], $parameter))->getAttributes(SensitiveParameter::class));
    }

    /** Whether one condition on `subject` holds for an input whose subject is the value given. */
    private function subjectHolds(string $operator, string $part, mixed $subject): bool
    {
        return Conditions::hold([['field' => 'subject', $operator => $part]], $this->updated(['subject' => $subject]));
    }

    // Fails without: `contains` holding for a text that has the value in it, and for no other.
    public function test_contains_holds_for_a_text_that_has_the_value_in_it()
    {
        $this->assertTrue($this->subjectHolds('contains', 'invoice', 'Invoice 1042 is wrong'));
        $this->assertFalse($this->subjectHolds('contains', 'refund', 'Invoice 1042 is wrong'));
    }

    // Fails without: letter case being ignored beyond ASCII.
    public function test_contains_ignores_letter_case_in_every_alphabet()
    {
        $this->assertTrue($this->subjectHolds('contains', 'sąskaita', 'SĄSKAITA 1042'));
    }

    // Fails without: `not_contains` holding for a text without the value, the empty text among them.
    public function test_not_contains_holds_for_a_text_without_the_value()
    {
        $this->assertTrue($this->subjectHolds('not_contains', 'out of office', 'Re: order'));
        $this->assertFalse($this->subjectHolds('not_contains', 'out of office', 'Out of Office: back Monday'));
        $this->assertTrue($this->subjectHolds('not_contains', 'out of office', ''));
    }

    // Fails without: neither word holding for a number, a boolean, a list or null.
    public function test_a_value_that_is_no_text_holds_for_neither_word()
    {
        foreach ([null, 5, true, ['paid']] as $value) {
            $this->assertFalse($this->subjectHolds('contains', 'paid', $value), json_encode($value));
            $this->assertFalse($this->subjectHolds('not_contains', 'paid', $value), json_encode($value));
        }
    }

    // Fails without: a field missing from the input holding for neither word.
    public function test_an_absent_field_holds_for_neither_word()
    {
        foreach (['contains', 'not_contains'] as $operator) {
            $this->assertFalse(Conditions::hold([['field' => 'subject', $operator => 'paid']], $this->updated(['total' => 1])), $operator);
        }
    }

    // Fails without: `contains` counting as an operator of its own beside `equals`.
    public function test_a_condition_names_exactly_one_of_six_operators()
    {
        $this->assertSame(
            ['condition 1 needs exactly one of changed, equals, not_equals, in, contains and not_contains'],
            Conditions::problems([['field' => 'status', 'equals' => 'a', 'contains' => 'a']], self::FIELDS, self::ON),
        );
    }

    // Fails without: the value of either word being checked as a text of 1 to 255 characters.
    public function test_the_value_of_contains_is_a_text_of_1_to_255_characters()
    {
        foreach (['contains', 'not_contains'] as $operator) {
            foreach (['', str_repeat('ą', 256), 5, ['a']] as $value) {
                $this->assertSame(
                    ["condition 1: {$operator} must be a text of 1 to 255 characters"],
                    Conditions::problems([['field' => 'status', $operator => $value]], self::FIELDS, self::ON),
                    json_encode($value),
                );
            }
            $this->assertSame([], Conditions::problems([['field' => 'status', $operator => str_repeat('ą', 255)]], self::FIELDS, self::ON));
        }
    }
}
