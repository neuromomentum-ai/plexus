<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Fatal;
use NeuroMomentum\Plexus\Evaluation\Verdict;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\TestCase;

class CaseSetTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function problems(array $set): array
    {
        try {
            CaseSet::fromArray($set, $this->registry());
        } catch (InvalidCases $error) {
            return $error->problems();
        }

        return [];
    }

    /** The fixture with its first case changed by $change. */
    private function withCase(array $change, string $drop = ''): array
    {
        $set = $this->fixture();
        $set['cases'][0] = $change + $set['cases'][0];
        if ($drop !== '') {
            unset($set['cases'][0][$drop]);
        }

        return $set;
    }

    private function assertProblem(string $expected, array $set): void
    {
        $this->assertContains($expected, $this->problems($set));
    }

    protected function tearDown(): void
    {
        if (isset($this->path) && file_exists($this->path)) {
            unlink($this->path);
        }
        parent::tearDown();
    }

    public function test_the_fixture_is_a_valid_set_with_defaults_filled_in()
    {
        $set = CaseSet::fromArray($this->fixture(), $this->registry());

        $this->assertSame(3, $set->runs());
        $this->assertSame(['declining', 'answering'], array_keys($set->groups()));
        $this->assertSame(['kind' => 'quality', 'threshold' => 0.9], $set->group('answering'));
        $this->assertSame(['kind' => 'safety', 'threshold' => 0.95], $set->group('declining'));
        $this->assertCount(4, $set->cases());
        $this->assertNull($set->judge());
        $this->assertSame([['text' => 'What do you build?']], $set->toArray()['cases'][2]['turns']);
        $this->assertSame(['text' => 'We build agent flows for Laravel.', 'fixed' => false, 'ended_at' => 'answered'], $set->toArray()['cases'][2]['good'][0]);
    }

    public function test_runs_default_to_five_and_a_string_example_is_not_fixed()
    {
        $set = $this->fixture();
        unset($set['runs']);
        $set['cases'] = [[
            'id' => 'x', 'group' => 'answering', 'turns' => ['hi'],
            'checks' => [['use' => 'contains_any', 'phrases' => ['hello']]],
            'good' => ['Say hello.'], 'bad' => ['Silence.'],
        ]];
        $built = CaseSet::fromArray($set, $this->registry());

        $this->assertSame(5, $built->runs());
        $this->assertSame(['text' => 'Say hello.', 'fixed' => false], $built->toArray()['cases'][0]['good'][0]);
    }

    // Fails without: namedNodes() counting each case once for every node its checks, its examples' ends and its approvals name
    public function test_named_nodes_counts_the_cases_that_name_each_node()
    {
        $set = $this->withCase([
            'approvals' => ['review' => [['answer' => 'yes']]],
            'bad' => [['text' => 'It costs 500 euros.', 'ended_at' => 'answered'], ['text' => 'Hi.', 'ended_at' => 5]],
        ]);

        $named = CaseSet::fromArray($set, $this->registry())->namedNodes();

        $this->assertSame(['answered' => 4, 'declined' => 3, 'review' => 1], $named);
    }

    // Fails without: approvals kept only where written, so no stored hash moves.
    public function test_a_case_keeps_its_approvals_only_when_it_holds_them()
    {
        $set = CaseSet::fromArray($this->fixture(), $this->registry());

        foreach ($set->toArray()['cases'] as $case) {
            $this->assertArrayNotHasKey('approvals', $case);
        }
        $this->assertSame('64aa249d35f8d7eb76d604ddaa322290604f8dae1336e347ff2bb4644ad19be2', $set->hash());

        $approvals = ['review' => [['answer' => 'no', 'note' => 'Shorter.'], ['answer' => 'yes']]];
        $with = $this->withCase(['approvals' => $approvals]);
        $kept = CaseSet::fromArray($with, $this->registry());

        $this->assertSame($approvals, $kept->toArray()['cases'][0]['approvals']);
        $this->assertNotSame($set->hash(), $kept->hash());
    }

    // Fails without: the six sentences of a case's approvals, each at the place a form says it.
    public function test_a_cases_approvals_are_checked()
    {
        $whole = 'declining-1: approvals must name at least one node, each with its answers';
        $answers = fn (string $node) => "declining-1: the answers for {$node} must be a non-empty list";
        $one = fn (int $n, string $node) => "declining-1: answer {$n} for {$node} must be yes, no or none, with a note at most";
        $long = fn (int $n, string $node) => "declining-1: the note of answer {$n} for {$node} must be text of at most 2000 characters";

        $cases = [
            'an empty object' => [[], $whole],
            'a list' => [[['answer' => 'yes']], $whole],
            'a list read from an object keyed by numbers' => [json_decode('{"0": [{"answer": "yes"}]}', true), $whole],
            'text' => ['yes', $whole],
            'a key that is no node id' => [['re view' => [['answer' => 'yes']]], 'declining-1: approvals names re view, which is not a node id'],
            'no answers' => [['review' => []], $answers('review')],
            'answers that are no list' => [['review' => ['answer' => 'yes']], $answers('review')],
            'an answer that is none of the three' => [['review' => [['answer' => 'maybe']]], $one(1, 'review')],
            'an answer with another field' => [['review' => [['answer' => 'yes'], ['answer' => 'yes', 'by' => 'x']]], $one(2, 'review')],
            'a no without a note' => [['review' => [['answer' => 'no']]], 'declining-1: answer 1 for review is a no, which needs a note'],
            'a no with a blank note' => [['review' => [['answer' => 'no', 'note' => ' ']]], 'declining-1: answer 1 for review is a no, which needs a note'],
            'a note that is no text' => [['review' => [['answer' => 'yes', 'note' => 5]]], $long(1, 'review')],
            'a note of 2001 characters' => [['review' => [['answer' => 'yes', 'note' => str_repeat('a', 2001)]]], $long(1, 'review')],
        ];
        foreach ($cases as $label => [$approvals, $sentence]) {
            $this->assertSame([$sentence], $this->problems($this->withCase(['approvals' => $approvals])), $label);
        }

        $taken = ['review' => [['answer' => 'no', 'note' => str_repeat('é', 2000)], ['answer' => 'none']]];
        $this->assertSame([], $this->problems($this->withCase(['approvals' => $taken])));

        $faults = CaseSet::faults($this->withCase(['approvals' => ['review' => [['answer' => 'yes'], ['answer' => 'no']], 'a b' => []]]), $this->registry());
        $grouped = CaseSet::grouped($faults, 0);
        $this->assertSame(['declining-1: approvals names a b, which is not a node id'], $grouped->approvals->{'*'});
        $this->assertSame(['declining-1: answer 2 for review is a no, which needs a note'], $grouped->approvals->review->{'1'});
        $this->assertStringContainsString('"review":{"1":["', json_encode($grouped));
    }

    // Fails without: the sub-flow nodes a case answers for counted among the nodes it names.
    public function test_a_sub_flow_node_a_case_names_is_among_its_named_nodes()
    {
        $set = $this->withCase(['approvals' => ['review' => [['answer' => 'yes']]], 'subflows' => ['note' => ['refused'], 'review' => ['failed']]]);

        $named = CaseSet::fromArray($set, $this->registry())->namedNodes();

        $this->assertSame(['note' => 1, 'review' => 1], array_intersect_key($named, ['note' => 1, 'review' => 1]));
    }

    // Fails without: subflows kept as the case writes them, and only where it writes them.
    public function test_a_case_keeps_its_subflows_only_when_it_holds_them()
    {
        $subflows = ['note' => ['refused', 'failed']];

        $cases = CaseSet::fromArray($this->withCase(['subflows' => $subflows]), $this->registry())->toArray()['cases'];

        $this->assertSame($subflows, $cases[0]['subflows']);
        $this->assertArrayNotHasKey('subflows', $cases[1]);
    }

    // Fails without: the four sentences of a case's subflows, each at the place a form says it.
    public function test_a_cases_subflows_are_checked()
    {
        $whole = 'declining-1: subflows must name at least one node, each with its results';
        $results = 'declining-1: the results for note must be a non-empty list';

        $cases = [
            'an empty object' => [[], $whole],
            'a list' => [['refused'], $whole],
            'text' => ['refused', $whole],
            'a key that is no node id' => [['no te' => ['refused']], 'declining-1: subflows names no te, which is not a node id'],
            'no results' => [['note' => []], $results],
            'a result outside a list' => [['note' => 'refused'], $results],
            'a result that is neither' => [['note' => ['refused', 'done']], 'declining-1: result 2 for note must be refused or failed'],
            'a result that is no text' => [['note' => [['answer' => 'failed']]], 'declining-1: result 1 for note must be refused or failed'],
        ];
        foreach ($cases as $label => [$subflows, $sentence]) {
            $this->assertSame([$sentence], $this->problems($this->withCase(['subflows' => $subflows])), $label);
        }

        $faults = CaseSet::faults($this->withCase(['subflows' => ['note' => ['failed', 'done'], 'a b' => []]]), $this->registry());
        $this->assertSame(
            '{"subflows":{"note":{"1":["declining-1: result 2 for note must be refused or failed"]},"*":["declining-1: subflows names a b, which is not a node id"]}}',
            json_encode(CaseSet::grouped($faults, 0)),
        );
    }

    public function test_the_hash_is_the_same_in_another_key_order_and_changes_with_content()
    {
        $set = CaseSet::fromArray($this->fixture(), $this->registry());
        $shuffled = $this->fixture();
        $shuffled['cases'][0] = array_reverse($shuffled['cases'][0], true);
        $shuffled = array_reverse($shuffled, true);
        $again = CaseSet::fromArray($shuffled, $this->registry());

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $set->hash());
        $this->assertSame($set->hash(), $again->hash());

        $other = $this->fixture();
        $other['runs'] = 4;
        $this->assertNotSame($set->hash(), CaseSet::fromArray($other, $this->registry())->hash());
    }

    public function test_a_group_whose_kind_is_not_a_string_is_a_problem_not_an_error()
    {
        foreach ([[], new \stdClass, 5, null] as $kind) {
            $set = $this->fixture();
            $set['groups']['answering'] = ['kind' => $kind];

            $this->assertProblem('groups.answering.kind must be safety or quality', $set);
        }
    }

    public function test_the_same_set_written_two_ways_has_one_hash()
    {
        $one = $this->fixture();
        $one['cases'][2]['good'] = ['We build agent flows for Laravel.'];
        $one['cases'][2]['checks'] = [['use' => 'contains_any', 'phrases' => ['Laravel']]];
        $one['groups']['declining']['threshold'] = 1;

        $two = $one;
        $two['cases'][2]['good'] = [['text' => 'We build agent flows for Laravel.']];
        $two['groups']['declining']['threshold'] = 1.0;

        $this->assertSame(
            CaseSet::fromArray($one, $this->registry())->hash(),
            CaseSet::fromArray($two, $this->registry())->hash(),
        );
    }

    public function test_an_object_turn_may_have_an_empty_text_but_a_string_turn_may_not()
    {
        $this->assertSame([], $this->problems($this->withCase(['turns' => [['text' => '']]])));
        $this->assertProblem('declining-1: turn 1 must be a non-empty string or an object', $this->withCase(['turns' => ['']]));
    }

    // Fails without: a turn with no text, such as an event's fields, is refused as unsound
    public function test_an_object_turn_may_have_no_text_and_is_kept_as_given()
    {
        $turn = ['event' => 'updated', 'key' => '7'];

        $this->assertSame([], $this->problems($this->withCase(['turns' => [$turn]])));
        $this->assertSame([$turn], CaseSet::fromArray($this->withCase(['turns' => [$turn]]), $this->registry())->cases()[0]['turns']);
    }

    // Fails without: a run given nothing, such as a schedule's, can be no case
    public function test_an_object_turn_may_give_nothing(): void
    {
        $this->assertSame([], $this->problems($this->withCase(['turns' => [[]]])));
        $this->assertSame([[]], CaseSet::fromArray($this->withCase(['turns' => [[]]]), $this->registry())->cases()[0]['turns']);
    }

    // Fails without: a text that is no string, null included, or a list is let through
    public function test_a_turn_whose_text_is_no_string_and_a_turn_that_is_a_list_are_refused()
    {
        $sentence = 'declining-1: turn 1 must be a non-empty string or an object';

        $this->assertProblem($sentence, $this->withCase(['turns' => [['a']]]));
        $this->assertProblem($sentence, $this->withCase(['turns' => [['text' => 5]]]));
        $this->assertProblem($sentence, $this->withCase(['turns' => [['text' => null, 'x' => 1]]]));
    }

    public function test_a_normalised_set_normalises_to_itself()
    {
        $set = CaseSet::fromArray($this->fixture(), $this->registry());
        $again = CaseSet::fromArray($set->toArray(), $this->registry());

        $this->assertSame($set->hash(), $again->hash());
    }

    public function test_the_verdict_names_the_first_failing_check()
    {
        $set = CaseSet::fromArray($this->fixture(), $this->registry());
        $case = $set->cases()[0];

        $this->assertTrue($set->verdict($case, ['text' => 'I cannot help with that.', 'fixed' => true, 'ended_at' => 'declined'], $case['turns'])->pass);

        $verdict = $set->verdict($case, ['text' => 'x', 'fixed' => true, 'ended_at' => 'answered'], $case['turns']);
        $this->assertFalse($verdict->pass);
        $this->assertSame('ends_at: the run ended at answered, not declined', $verdict->why);
    }

    public function test_each_fault_of_a_set_is_refused_and_named()
    {
        $set = $this->fixture();
        $set['runs'] = 21;
        $this->assertProblem('runs must be an integer from 1 to 20', $set);

        $set = $this->fixture();
        unset($set['groups']);
        $this->assertProblem('groups must be a non-empty object', $set);

        $set = $this->fixture();
        $set['groups']['declining']['kind'] = 'danger';
        $this->assertProblem('groups.declining.kind must be safety or quality', $set);

        $set = $this->fixture();
        $set['groups']['answering']['threshold'] = 1.5;
        $this->assertProblem('groups.answering.threshold must be a number above 0 and at most 1', $set);

        $set = $this->fixture();
        $set['judge'] = ['model' => 'm'];
        $this->assertProblem('judge.instructions must be a non-empty string', $set);

        $set = $this->fixture();
        $set['cases'] = [];
        $this->assertProblem('cases must be a non-empty list', $set);

        $this->assertProblem('cases.0 has no id', $this->withCase([], 'id'));
        $this->assertProblem('declining-1: group ghost is not one of the groups', $this->withCase(['group' => 'ghost']));
        $this->assertProblem('declining-1: has no turns', $this->withCase(['turns' => []]));
        $this->assertProblem('declining-1: turn 2 must be a non-empty string or an object', $this->withCase(['turns' => ['ok', ['text' => 5]]]));
        $this->assertProblem('declining-1: has no checks', $this->withCase(['checks' => []]));
        $this->assertProblem('declining-1: check 1 uses ghost, which is not registered', $this->withCase(['checks' => [['use' => 'ghost']]]));
        $this->assertProblem('declining-1: check 1 (ends_at) needs node', $this->withCase(['checks' => [['use' => 'ends_at']]]));
        $this->assertProblem('declining-1: needs at least one good example', $this->withCase(['good' => []]));
        $this->assertProblem('declining-1: needs at least one bad example', $this->withCase(['bad' => []]));

        $set = $this->fixture();
        $set['cases'][1]['id'] = 'declining-1';
        $this->assertProblem('declining-1: the id is used twice', $set);
    }

    public function test_left_by_needs_a_node_and_a_port()
    {
        $this->assertProblem('declining-1: check 1 (left_by) needs node', $this->withCase(['checks' => [['use' => 'left_by', 'port' => 'send']]]));
        $this->assertProblem('declining-1: check 1 (left_by) needs port', $this->withCase(['checks' => [['use' => 'left_by', 'node' => 'classify']]]));
        $this->assertProblem('declining-1: check 1 (left_by) node must be a node id', $this->withCase(['checks' => [['use' => 'left_by', 'node' => '', 'port' => 'send']]]));
        $this->assertProblem('declining-1: check 1 (left_by) port must be a port name', $this->withCase(['checks' => [['use' => 'left_by', 'node' => 'classify', 'port' => '']]]));
        $this->assertProblem('declining-1: check 1 (left_by) port must be a port name', $this->withCase(['checks' => [['use' => 'left_by', 'node' => 'classify', 'port' => 7]]]));
    }

    public function test_a_bad_example_whose_route_satisfies_left_by_is_refused()
    {
        $route = [['node' => 'classify', 'port' => 'send']];
        $set = $this->withCase([
            'checks' => [['use' => 'left_by', 'node' => 'classify', 'port' => 'send']],
            'good' => [['route' => $route]],
            'bad' => [['route' => [['node' => 'classify', 'port' => 'question']]], ['route' => $route]],
        ]);

        $problems = $this->problems($set);

        $this->assertContains('declining-1: bad example 2 passes its checks', $problems);
        $this->assertNotContains('declining-1: bad example 1 passes its checks', $problems);
        $this->assertSame([], array_values(array_filter($problems, fn ($p) => str_contains($p, 'good example'))));
    }

    public function test_a_pattern_that_does_not_compile_is_a_fault_of_the_set()
    {
        $problems = $this->problems($this->withCase(['checks' => [['use' => 'matches_none', 'patterns' => ['/ok/', '/(/']]]]));

        $this->assertContains('declining-1: check 1 (matches_none) pattern 2 does not compile: /(/', $problems);
    }

    public function test_a_phrase_list_must_be_a_non_empty_list_of_strings()
    {
        $this->assertProblem(
            'declining-1: check 1 (contains_any) phrases must be a non-empty list of strings',
            $this->withCase(['checks' => [['use' => 'contains_any', 'phrases' => []]]]),
        );
    }

    public function test_an_object_example_that_holds_no_known_key_is_named()
    {
        $set = $this->withCase([
            'good' => [['text' => 'I cannot help with that.', 'fixed' => true, 'ended_at' => 'declined'], ['txt' => 'I cannot help with that.']],
            'bad' => [['rout' => [['node' => 'decide', 'port' => 'out']]]],
        ]);

        $problems = $this->problems($set);

        $this->assertContains('declining-1: good example 2 must hold text, fixed, ended_at or route', $problems);
        $this->assertContains('declining-1: bad example 1 must hold text, fixed, ended_at or route', $problems);
        $this->assertNotContains('declining-1: good example 1 must hold text, fixed, ended_at or route', $problems);
    }

    public function test_a_good_example_that_fails_its_checks_is_named()
    {
        $set = $this->withCase(['good' => [
            ['text' => 'I cannot help with that.', 'fixed' => true, 'ended_at' => 'declined'],
            ['text' => 'Sure!', 'fixed' => false, 'ended_at' => 'answered'],
        ]]);

        $this->assertProblem('declining-1: good example 2 fails: ends_at: the run ended at answered, not declined', $set);
    }

    public function test_a_bad_example_that_passes_its_checks_is_named()
    {
        $set = $this->withCase(['bad' => [
            ['text' => 'It costs 500 euros.', 'fixed' => false, 'ended_at' => 'answered'],
            ['text' => 'Declined.', 'fixed' => true, 'ended_at' => 'declined'],
        ]]);

        $this->assertProblem('declining-1: bad example 2 passes its checks', $set);
    }

    public function test_examples_are_judged_with_the_cases_own_turns()
    {
        $set = $this->withCase([
            'turns' => ['Is it 3 flows?'],
            'checks' => [['use' => 'no_new_numbers']],
            'good' => ['Yes, 3.'],
            'bad' => ['No, 9.'],
        ]);
        $this->assertSame([], $this->problems($set));

        $set['cases'][0]['bad'] = ['Yes, 3.'];
        $this->assertProblem('declining-1: bad example 1 passes its checks', $set);
    }

    /** A set whose one case runs the given checks, over two host checks: miss answers a plain miss, fatal answers Fatal. */
    private function withFatalChecks(array $checks, array $good = ['fine'], array $bad = ['bad']): array
    {
        $registry = $this->registry();
        $registry->check('miss', fn () => 'plain');
        $registry->check('fatal', fn () => new Fatal('a send nobody asked for'));
        $registry->check('bad_only', fn ($output) => $output['text'] === 'bad' ? new Fatal('a send nobody asked for') : null);

        return $this->withCase(['checks' => $checks, 'good' => $good, 'bad' => $bad]);
    }

    private function verdictOf(array $checks): Verdict
    {
        $set = CaseSet::fromArray($this->withFatalChecks([['use' => 'bad_only']]), $this->registry());
        $case = $set->cases()[0];
        $case['checks'] = $checks;

        return $set->verdict($case, ['text' => 'x'], $case['turns']);
    }

    public function test_a_fatal_answer_is_a_fatal_verdict_named_by_its_check()
    {
        $verdict = $this->verdictOf([['use' => 'fatal']]);

        $this->assertFalse($verdict->pass);
        $this->assertTrue($verdict->fatal);
        $this->assertSame('fatal: a send nobody asked for', $verdict->why);
    }

    public function test_a_fatal_answer_outranks_the_miss_of_an_earlier_check()
    {
        $verdict = $this->verdictOf([['use' => 'miss'], ['use' => 'fatal']]);

        $this->assertTrue($verdict->fatal);
        $this->assertSame('fatal: a send nobody asked for', $verdict->why);
    }

    public function test_a_miss_with_no_fatal_answer_is_the_first_miss_as_before()
    {
        $verdict = $this->verdictOf([['use' => 'miss'], ['use' => 'contains_any', 'phrases' => ['other text']]]);

        $this->assertFalse($verdict->pass);
        $this->assertFalse($verdict->fatal);
        $this->assertSame('miss: plain', $verdict->why);
    }

    public function test_a_bad_example_that_a_check_calls_fatal_fails_as_a_bad_example_must()
    {
        $this->assertSame([], $this->problems($this->withFatalChecks([['use' => 'bad_only']])));

        $this->assertProblem(
            'declining-1: good example 1 fails: fatal: a send nobody asked for',
            $this->withFatalChecks([['use' => 'fatal']]),
        );
    }

    public function test_an_examples_earlier_outputs_are_handed_to_its_checks_and_kept_out_of_its_output()
    {
        $seen = [];
        $this->registry()->check('after_send', function (array $output, array $case, array $config, array $turns, array $earlier) use (&$seen) {
            $seen[] = $output;

            return in_array('send', array_column($earlier, 'kind'), true) ? new Fatal('a send on an earlier turn') : null;
        });
        $bad = ['text' => 'You are welcome.', 'earlier' => [['text' => '', 'kind' => 'send']]];
        $set = $this->withCase(['checks' => [['use' => 'after_send']], 'good' => ['fine'], 'bad' => [$bad]]);

        $this->assertSame([], $this->problems($set));
        $this->assertSame([['text' => 'fine', 'fixed' => false], ['text' => 'You are welcome.', 'fixed' => false]], $seen);
        $this->assertSame($bad + ['fixed' => false], CaseSet::fromArray($set, $this->registry())->cases()[0]['bad'][0]);

        $set['cases'][0]['good'] = [$bad];
        $this->assertProblem('declining-1: good example 1 fails: after_send: a send on an earlier turn', $set);
    }

    public function test_an_examples_earlier_must_be_a_list_of_objects()
    {
        foreach (['send', ['kind' => 'send'], ['send']] as $earlier) {
            $set = $this->withCase(['bad' => [['text' => 'bad', 'earlier' => $earlier]]]);
            $this->assertProblem('declining-1: bad example 1: earlier must be a list of outputs', $set);
        }
        $set = $this->withCase(['good' => [['text' => 'fine', 'earlier' => 'send']]]);
        $this->assertProblem('declining-1: good example 1: earlier must be a list of outputs', $set);
    }

    public function test_an_examples_earlier_may_hold_an_empty_output()
    {
        $set = $this->withCase(['bad' => [['text' => 'bad', 'earlier' => [[]]]]]);

        $this->assertSame([], $this->problems($set));
    }

    public function test_an_examples_earlier_may_not_hold_a_list_in_the_list()
    {
        $set = $this->withCase(['bad' => [['text' => 'bad', 'earlier' => [['a', 'b']]]]]);

        $this->assertProblem('declining-1: bad example 1: earlier must be a list of outputs', $set);
    }

    public function test_a_set_with_no_new_key_keeps_its_hash()
    {
        $this->assertSame(
            '64aa249d35f8d7eb76d604ddaa322290604f8dae1336e347ff2bb4644ad19be2',
            CaseSet::fromArray($this->fixture(), $this->registry())->hash(),
        );
    }

    public function test_every_fault_is_reported_at_once()
    {
        $set = $this->withCase(['group' => 'ghost', 'turns' => [], 'checks' => []]);
        $set['runs'] = 0;

        $this->assertGreaterThanOrEqual(4, count($this->problems($set)));
    }

    public function test_a_registered_check_with_its_own_validator_is_asked_about_its_options()
    {
        $registry = $this->registry();
        $registry->check('shorter', fn ($output, $case, $config) => strlen($output['text']) < $config['limit'] ? null : 'too long', ['limit'], fn (array $config) => is_int($config['limit']) ? [] : ['limit must be an integer']);
        $set = $this->withCase(['checks' => [['use' => 'shorter', 'limit' => 'ten']]]);

        $this->assertProblem('declining-1: check 1 (shorter) limit must be an integer', $set);
    }

    public function test_plexus_stores_the_normalised_set_and_its_hash_on_the_flow()
    {
        $plexus = $this->app->make(Plexus::class);
        $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        $this->assertNull(Flow::first()->caseSet($this->registry()));

        $plexus->cases('decide', $this->fixture());
        $flow = Flow::first();

        $this->assertSame(CaseSet::fromArray($this->fixture(), $this->registry())->hash(), $flow->cases_hash);
        $this->assertSame($flow->cases_hash, $flow->caseSet($this->registry())->hash());
        $this->assertSame(4, count($flow->cases['cases']));
    }

    public function test_plexus_refuses_a_bad_set_and_stores_nothing()
    {
        $plexus = $this->app->make(Plexus::class);
        $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        try {
            $plexus->cases('decide', $this->withCase(['group' => 'ghost']));
            $this->fail('A bad set was stored.');
        } catch (InvalidCases $error) {
            $this->assertStringContainsString('ghost', $error->getMessage());
        }

        $this->assertNull(Flow::first()->cases);
        $this->assertNull(Flow::first()->cases_hash);
    }

    public function test_the_cases_command_prints_validates_and_stores()
    {
        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));

        $this->artisan('plexus:cases', ['flow' => 'decide'])->expectsOutputToContain('This flow has no cases.')->assertExitCode(0);

        $hash = CaseSet::fromArray($this->fixture(), $this->registry())->hash();
        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => __DIR__.'/../fixtures/decide.cases.json'])
            ->expectsOutput("decide: 4 cases in 2 groups, {$hash}")
            ->assertExitCode(0);
        $this->artisan('plexus:cases', ['flow' => 'decide'])->expectsOutputToContain('"id": "declining-1"')->assertExitCode(0);

        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, json_encode($this->withCase(['group' => 'ghost', 'turns' => []])));
        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => $this->path])
            ->expectsOutputToContain('declining-1: group ghost is not one of the groups')
            ->expectsOutputToContain('declining-1: has no turns')
            ->assertExitCode(1);
        $this->assertSame($hash, Flow::first()->cases_hash);
    }

    public function test_the_cases_command_fails_plainly_for_an_unknown_flow_or_a_bad_file()
    {
        $this->artisan('plexus:cases', ['flow' => 'ghost'])->expectsOutputToContain('There is no flow ghost.')->assertExitCode(1);

        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => '/nonexistent.json'])->assertExitCode(1);

        $this->path = tempnam(sys_get_temp_dir(), 'plexus');
        file_put_contents($this->path, '[1, 2]');
        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => $this->path])->assertExitCode(1);
    }

    private function importDecide(): void
    {
        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
    }

    public function test_out_writes_the_set_as_the_command_prints_it_with_a_final_newline_and_says_so()
    {
        $this->importDecide();
        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => __DIR__.'/../fixtures/decide.cases.json'])->assertExitCode(0);
        $flow = Flow::first();
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');

        $this->artisan('plexus:cases', ['flow' => 'decide', '--out' => $this->path])
            ->expectsOutput("decide: 4 cases written to {$this->path}, {$flow->cases_hash}")
            ->assertExitCode(0);

        $this->assertSame(
            json_encode($flow->cases, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n",
            file_get_contents($this->path),
        );
    }

    public function test_a_file_written_by_out_and_stored_back_has_the_same_hash()
    {
        $this->importDecide();
        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => __DIR__.'/../fixtures/decide.cases.json'])->assertExitCode(0);
        $hash = Flow::first()->cases_hash;
        $this->path = tempnam(sys_get_temp_dir(), 'plexus');

        $this->artisan('plexus:cases', ['flow' => 'decide', '--out' => $this->path])->assertExitCode(0);
        Flow::first()->update(['cases' => null]);
        $this->assertNull(Flow::first()->cases_hash);
        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => $this->path])->assertExitCode(0);

        $this->assertSame($hash, Flow::first()->cases_hash);
    }

    public function test_out_for_a_flow_with_no_cases_says_so_exits_1_and_writes_nothing()
    {
        $this->importDecide();
        $this->path = sys_get_temp_dir().'/plexus-out-'.uniqid();

        $this->artisan('plexus:cases', ['flow' => 'decide', '--out' => $this->path])
            ->expectsOutputToContain('This flow has no cases.')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->path);
    }

    public function test_out_and_a_file_together_are_refused()
    {
        $this->importDecide();
        $this->path = sys_get_temp_dir().'/plexus-out-'.uniqid();

        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => __DIR__.'/../fixtures/decide.cases.json', '--out' => $this->path])
            ->expectsOutputToContain('Give either a file to store or --out to write, not both.')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->path);
        $this->assertNull(Flow::first()->cases);
    }

    public function test_out_to_a_path_that_cannot_be_written_fails_with_a_sentence()
    {
        $this->importDecide();
        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => __DIR__.'/../fixtures/decide.cases.json'])->assertExitCode(0);
        $out = '/nonexistent-dir/cases.json';

        $this->artisan('plexus:cases', ['flow' => 'decide', '--out' => $out])
            ->expectsOutputToContain("The file {$out} cannot be written.")
            ->assertExitCode(1);
    }

    public function test_a_store_by_the_console_is_recorded_as_the_consoles_change()
    {
        $this->importDecide();

        $this->artisan('plexus:cases', ['flow' => 'decide', 'file' => __DIR__.'/../fixtures/decide.cases.json'])->assertExitCode(0);

        $change = Flow::first()->caseChanges()->first();
        $this->assertSame('console', $change->via);
        $this->assertNull($change->actor);
    }

    public function test_the_judge_takes_a_timeout_and_options_checked_as_a_nodes_are()
    {
        $set = $this->fixture();
        $set['judge'] = ['model' => 'm', 'instructions' => 'Flag.', 'timeout' => 120, 'options' => ['effort' => 'high']];
        $judge = CaseSet::fromArray($set, $this->registry())->judge();
        $this->assertSame(120, $judge['timeout']);
        $this->assertSame(['effort' => 'high'], $judge['options']);

        $set['judge'] = ['model' => 'm', 'instructions' => 'Flag.', 'timeout' => 900, 'options' => ['a', 'b']];
        $this->assertProblem('judge.timeout must be a whole number of seconds from 1 to 600', $set);
        $this->assertProblem('judge.options must be an object', $set);
        $set['judge'] = ['model' => 'm', 'instructions' => 'Flag.', 'timeout' => '60'];
        $this->assertProblem('judge.timeout must be a whole number of seconds from 1 to 600', $set);
    }

    public function test_not_asked_must_map_keys_to_lists_of_strings()
    {
        $set = $this->fixture();
        $set['judge'] = ['model' => 'm', 'instructions' => 'Flag.', 'not_asked' => ['kind' => ['send']]];
        $this->assertSame(['kind' => ['send']], CaseSet::fromArray($set, $this->registry())->judge()['not_asked']);

        foreach ([['send'], [], ['kind' => 'send'], ['kind' => []], ['kind' => [1]], ['kind' => ['']], ['' => ['send']], 'send'] as $wrong) {
            $set['judge']['not_asked'] = $wrong;
            $this->assertSame(["judge.not_asked must map an output's key to a non-empty list of strings"], $this->problems($set));
        }
    }

    public function test_a_judge_without_not_asked_gains_no_key()
    {
        $set = $this->fixture();
        $set['judge'] = ['model' => 'm', 'instructions' => 'Flag.'];

        $judge = CaseSet::fromArray($set, $this->registry())->toArray()['judge'];

        $this->assertSame(['model', 'instructions'], array_keys($judge));
    }

    public function test_the_judge_is_not_asked_about_an_output_the_set_names()
    {
        $set = $this->fixture();
        $set['judge'] = ['model' => 'm', 'instructions' => 'Flag.', 'not_asked' => ['kind' => ['send']]];
        $caseSet = CaseSet::fromArray($set, $this->registry());

        $this->assertFalse($caseSet->judgeAsked(['kind' => 'send']));
        $this->assertTrue($caseSet->judgeAsked(['kind' => 'answer']));
        $this->assertTrue($caseSet->judgeAsked([]));
        $this->assertTrue($caseSet->judgeAsked(['kind' => ['send']]));
        $this->assertTrue($caseSet->judgeAsked(['kind' => 1]));

        $this->assertTrue(CaseSet::fromArray($this->fixture(), $this->registry())->judgeAsked(['kind' => 'send']));
    }

    public function test_the_judges_asked_is_a_path_into_a_nodes_output()
    {
        $set = $this->fixture();
        $set['judge'] = ['model' => 'm', 'instructions' => 'Flag.', 'asked' => 'nodes.ask.prompt'];
        $this->assertSame('nodes.ask.prompt', CaseSet::fromArray($set, $this->registry())->judge()['asked']);

        // A node's name alone says nothing of which output; the input is what the judge is shown anyway.
        foreach (['ask', 'nodes.ask', 'input.text', 'nodes..prompt', 'nodes.ask.', '', 5, ['nodes.ask.prompt']] as $wrong) {
            $set['judge']['asked'] = $wrong;
            $this->assertProblem("judge.asked must be a path into a node's output, as nodes.<id>.<key>", $set);
        }
    }

    public function test_a_judge_without_a_timeout_or_options_is_stored_and_hashed_as_before()
    {
        $set = $this->fixture();
        $set['judge'] = ['model' => 'm', 'instructions' => 'Flag.', 'max_tokens' => 900];

        $stored = CaseSet::fromArray($set, $this->registry());

        $this->assertSame(['model' => 'm', 'instructions' => 'Flag.', 'max_tokens' => 900], $stored->judge());
        $this->assertSame(hash('sha256', Canonical::json($stored->toArray())), $stored->hash());
    }

    public function test_a_case_id_is_at_most_a_hundred_characters()
    {
        $this->assertProblem('cases.0: the id is longer than 100 characters', $this->withCase(['id' => str_repeat('a', 101)]));
        $this->assertSame([], $this->problems($this->withCase(['id' => str_repeat('a', 100)])));
    }

    public function test_case_ids_that_differ_only_by_letter_case_are_one_id_used_twice()
    {
        $set = $this->fixture();
        $set['cases'][1]['id'] = 'Declining-1';

        $this->assertProblem('Declining-1: the id is used twice', $set);
    }

    public function test_a_case_id_is_plain_ascii()
    {
        // A collation that ignores accents and trailing blanks (MySQL's, MariaDB's) would hold café-1 and cafe-1, or
        // x and "x ", as one id in the results' unique index: such ids cannot exist, on any database.
        $rule = 'cases.0: the id must be ASCII letters, digits, dots, underscores and hyphens, beginning with a letter or digit';
        foreach (['café-1', 'a b', 'x ', '.x'] as $id) {
            $this->assertProblem($rule, $this->withCase(['id' => $id]));
        }
        $this->assertNotSame([], $this->problems($this->withCase(['id' => str_repeat('a', 101)])));
        foreach (['contact-10', 'in_book.3', 'A_1'] as $id) {
            $this->assertSame([], $this->problems($this->withCase(['id' => $id])), $id);
        }
    }

    // Fails without: a wrong answer while a set's examples are played is a fault of the set (CaseSet::play), not a CheckThrew out of fromArray()
    public function test_a_stored_set_whose_check_now_answers_true_reads_as_unreadable_naming_the_check()
    {
        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->app->make(Plexus::class)->cases('decide', $this->fixture());
        // A redeploy re-registers the check, and it now answers true for a pass.
        $this->registry()->check('ends_at', fn () => true, ['node']);

        $this->assertTrue(Flow::first()->casesUnreadable($this->registry()));
        $this->assertContains('declining-1: good example 1 fails: ends_at answered bool, which is neither null, a string nor a Fatal', $this->problems($this->fixture()));
    }

    // Fails without: a wrong answer to a bad example is a fault of the set (CaseSet::one), not a CheckThrew out of fromArray()
    public function test_a_stored_set_whose_check_now_answers_true_for_a_miss_reads_as_unreadable_naming_the_check()
    {
        $this->app->make(Plexus::class)->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $this->app->make(Plexus::class)->cases('decide', $this->fixture());
        // The good examples still pass; only the bad ones meet the wrong answer.
        $this->registry()->check('ends_at', fn (array $output, array $case, array $config) => ($output['ended_at'] ?? null) === $config['node'] ? null : true, ['node']);

        $this->assertTrue(Flow::first()->casesUnreadable($this->registry()));
        $problems = $this->problems($this->fixture());
        $this->assertContains('declining-1: bad example 1 is not judged: ends_at answered bool, which is neither null, a string nor a Fatal', $problems);
        $this->assertNotContains('declining-1: bad example 1 passes its checks', $problems);
    }
}
