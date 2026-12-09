<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A set's faults with where each points, in fromArray()'s words and order, and grouped as a page's write shows them. */
class CaseFaultsTest extends TestCase
{
    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
    }

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    /** A set with a fault in each part: runs, a group's kind, the judge, and the first and third cases. */
    private function faulty(): array
    {
        $set = $this->fixture();
        $set['runs'] = 0;
        $set['groups']['answering']['kind'] = 'speed';
        $set['judge'] = ['model' => 'm1', 'instructions' => '', 'timeout' => 0];
        $set['cases'][0]['turns'] = [42];
        $set['cases'][2]['checks'][1]['phrases'] = 'documents';
        $set['cases'][2]['bad'] = [['text' => 'We build agent flows for Laravel.', 'ended_at' => 'answered']];

        return $set;
    }

    // Fails without: fromArray's $naming (CaseSet::fromArray)
    public function test_from_array_names_a_check_that_throws_when_asked_to_and_lets_the_exception_out_otherwise(): void
    {
        $this->registry()->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);

        try {
            CaseSet::fromArray($this->fixture(), $this->registry(), true);
            $this->fail('The set was read.');
        } catch (CheckThrew $threw) {
            $this->assertSame('ends_at', $threw->check);
            $this->assertSame('The host broke.', $threw->getPrevious()->getMessage());
        }

        try {
            CaseSet::fromArray($this->fixture(), $this->registry());
            $this->fail('The set was read.');
        } catch (CheckThrew) {
            $this->fail('The exception was named without being asked to.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The host broke.', $error->getMessage());
        }
    }

    // Fails without: fromArray's $naming (CaseSet::fromArray)
    public function test_from_array_names_a_validator_that_throws_when_asked_to_and_lets_the_exception_out_otherwise(): void
    {
        $this->registry()->check('picky', fn () => null, ['node'], fn () => throw new \RuntimeException('The host broke.'));
        $set = $this->fixture();
        $set['cases'][0]['checks'][] = ['use' => 'picky', 'node' => 'declined'];

        try {
            CaseSet::fromArray($set, $this->registry(), true);
            $this->fail('The set was read.');
        } catch (CheckThrew $threw) {
            $this->assertSame('picky', $threw->check);
            $this->assertSame('The host broke.', $threw->getPrevious()->getMessage());
        }

        try {
            CaseSet::fromArray($set, $this->registry());
            $this->fail('The set was read.');
        } catch (CheckThrew) {
            $this->fail('The exception was named without being asked to.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The host broke.', $error->getMessage());
        }
    }

    public function test_the_faults_are_fromarray_s_sentences_in_its_order(): void
    {
        $set = $this->faulty();
        $set['cases'][3]['bad'] = [['text' => 'A flow of 3 steps is quick.', 'ended_at' => 'answered']];

        try {
            CaseSet::fromArray($set, $this->registry());
            $this->fail('The set was read.');
        } catch (InvalidCases $error) {
            $this->assertSame($error->problems(), array_column(CaseSet::faults($set, $this->registry()), 1));
        }
        $this->assertSame([], CaseSet::faults($this->fixture(), $this->registry()));
    }

    public function test_each_fault_points_where_it_belongs(): void
    {
        $faults = CaseSet::faults($this->faulty(), $this->registry());

        $this->assertSame([
            [['runs'], 'runs must be an integer from 1 to 20'],
            [['groups', 'answering', 'kind'], 'groups.answering.kind must be safety or quality'],
            [['groups', 'answering', 'threshold'], 'groups.answering.threshold must be a number above 0 and at most 1'],
            [['judge', 'instructions'], 'judge.instructions must be a non-empty string'],
            [['judge', 'timeout'], 'judge.timeout must be a whole number of seconds from 1 to 600'],
            [['cases', 0, 'turns', 0], 'declining-1: turn 1 must be a non-empty string or an object with a text'],
            [['cases', 2, 'checks', 1, 'phrases'], 'answering-1: check 2 (contains_any) phrases must be a non-empty list of strings'],
        ], $faults);
    }

    public function test_faults_are_grouped_by_the_case_written_and_the_set_s_own_fields_and_the_rest_goes_under_set(): void
    {
        $set = $this->faulty();
        $set['cases'][2]['checks'][1]['phrases'] = ['Laravel'];
        $faults = CaseSet::faults($set, $this->registry());

        $grouped = json_decode(json_encode(CaseSet::grouped($faults, 2)), true);

        $this->assertSame([
            'runs' => ['runs must be an integer from 1 to 20'],
            'groups' => ['answering' => [
                'kind' => ['groups.answering.kind must be safety or quality'],
                'threshold' => ['groups.answering.threshold must be a number above 0 and at most 1'],
            ]],
            'judge' => ['instructions' => ['judge.instructions must be a non-empty string'], 'timeout' => ['judge.timeout must be a whole number of seconds from 1 to 600']],
            'set' => ['declining-1: turn 1 must be a non-empty string or an object with a text'],
            'bad' => ['0' => ['answering-1: bad example 1 passes its checks']],
        ], $grouped);
        $this->assertStringContainsString('"bad":{"0":[', json_encode(CaseSet::grouped($faults, 2)));
        $this->assertSame('{}', json_encode(CaseSet::grouped([])));
    }

    public function test_a_check_that_throws_is_named_by_faults_and_let_out_as_it_is_by_fromarray(): void
    {
        $this->app->make(Plexus::class)->check('sent_nothing_earlier', fn () => throw new \LogicException('The host broke.'));
        $set = $this->fixture();
        $set['cases'][1]['checks'][] = ['use' => 'sent_nothing_earlier'];

        try {
            CaseSet::faults($set, $this->registry());
            $this->fail('Nothing was thrown.');
        } catch (CheckThrew $threw) {
            $this->assertSame('sent_nothing_earlier', $threw->check);
            $this->assertSame("The check sent_nothing_earlier could not be asked: it failed on the application's side.", $threw->getMessage());
            $this->assertInstanceOf(\LogicException::class, $threw->getPrevious());
        }

        $this->expectException(\LogicException::class);
        CaseSet::fromArray($set, $this->registry());
    }

    public function test_a_check_whose_validator_throws_is_named_by_faults_and_let_out_as_it_is_by_fromarray(): void
    {
        $this->app->make(Plexus::class)->check('picky', fn () => null, ['node'], fn () => throw new \LogicException('The host broke.'));
        $set = $this->fixture();
        $set['cases'][1]['checks'][] = ['use' => 'picky', 'node' => 'declined'];

        try {
            CaseSet::faults($set, $this->registry());
            $this->fail('Nothing was thrown.');
        } catch (CheckThrew $threw) {
            $this->assertSame('picky', $threw->check);
            $this->assertSame("The check picky could not be asked: it failed on the application's side.", $threw->getMessage());
            $this->assertInstanceOf(\LogicException::class, $threw->getPrevious());
        }

        $this->expectException(\LogicException::class);
        CaseSet::fromArray($set, $this->registry());
    }
}
