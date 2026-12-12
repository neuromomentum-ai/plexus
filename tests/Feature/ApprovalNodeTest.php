<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The built-in approval node: a run waits for a person's yes or no, and a no leads back within its rounds. */
class ApprovalNodeTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;

    private function step(Run $run, string $node): Step
    {
        return Step::where('run_id', $run->getKey())->where('node_id', $node)->orderByDesc('sequence')->firstOrFail();
    }

    /** The ports the run left the node by, in order. */
    private function ports(Run $run, string $node): array
    {
        return Step::where('run_id', $run->getKey())->where('node_id', $node)->orderBy('sequence')->get()->pluck('port')->filter()->values()->all();
    }

    /** Answers the run's latest wait and goes on with it. */
    private function answerAndResume(Run $run, string $answer, ?string $note = null): bool
    {
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait, $answer, $note);

        return $this->app->make(Interpreter::class)->resume($this->claimedByHand($wait), $wait);
    }

    // Fails without: the approval's wait for a person with what it shows, until its limit.
    public function test_an_approval_waits_for_a_person_with_what_it_shows_until_its_limit()
    {
        $this->freezeSecond();
        $this->fake($this->drafted('Draft one.'), $this->drafted('Draft one.'));
        $this->news();

        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);

        $this->assertSame('waiting', $run->status);
        $wait = $this->waitOf($run);
        $this->assertSame('person', $wait->kind);
        $this->assertSame('Draft one.', $wait->shown);
        $this->assertTrue($wait->due_at->equalTo(now()->addDays(3)));
        $this->assertSameStored(['question' => 'Publish this?', 'shown' => 'Draft one.'], $this->step($run, 'review')->input);

        $this->news(['limit' => '5 hours']);
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);
        $this->assertTrue($this->waitOf($run)->due_at->equalTo(now()->addHours(5)));
    }

    // Fails without: the yes port and the output that says who answered and when.
    public function test_a_yes_leaves_by_yes_with_who_answered_and_when()
    {
        $this->freezeSecond();
        $this->fake($this->drafted('Draft one.'));
        $this->news();
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);

        $this->assertTrue($this->answerAndResume($run, 'yes', 'Fine.'));

        $stored = $run->fresh();
        $this->assertSame('done', $stored->status);
        $this->assertSame('published', $stored->output['ended_at']);
        $step = $this->step($run, 'review');
        $this->assertSame('yes', $step->port);
        $this->assertSameStored(['answer' => 'yes', 'note' => 'Fine.', 'by' => 'ada', 'at' => now()->utc()->toIso8601String(), 'round' => 1], $step->output);
    }

    // Fails without: feedback_for given the shown text and the note.
    public function test_a_no_leads_back_to_the_agent_with_the_note_as_its_feedback()
    {
        $fake = $this->fake($this->drafted('Draft one.'), $this->drafted('Draft two.'));
        $this->news();
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);

        $this->assertFalse($this->answerAndResume($run, 'no', 'Shorter.'));

        $this->assertSame('waiting', $run->fresh()->status);
        $wait = $this->waitOf($run);
        $this->assertSame(2, $wait->round);
        $this->assertSame('Draft two.', $wait->shown);
        $second = $fake->specs[1];
        $this->assertSame('assistant', $second->messages[array_key_last($second->messages)]['role']);
        $this->assertSame('Draft one.', $second->messages[array_key_last($second->messages)]['text']);
        $this->assertSame('That reply was not accepted: Shorter. Write the reply again.', $second->prompt);
    }

    // Fails without: the count of noes against rounds.
    public function test_the_bound_of_rounds_ends_a_loop_of_noes_by_exhausted()
    {
        $this->fake(...array_map(fn (int $n) => $this->drafted("Draft {$n}."), range(1, 10)));
        $this->news(['rounds' => 1]);
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);

        $this->assertFalse($this->answerAndResume($run, 'no'));
        $this->assertTrue($this->answerAndResume($run, 'no'));
        $this->assertSame(['no', 'exhausted'], $this->ports($run, 'review'));
        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame('dropped', $run->fresh()->output['ended_at']);

        $this->news();
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);
        foreach (range(1, 3) as $ignored) {
            $this->assertFalse($this->answerAndResume($run, 'no'));
        }
        $this->assertTrue($this->answerAndResume($run, 'no'));
        $this->assertSame(['no', 'no', 'no', 'exhausted'], $this->ports($run, 'review'));
    }

    // Fails without: the none port for a wait the limit ended.
    public function test_no_answer_within_the_limit_leaves_by_none()
    {
        $this->fake($this->drafted('Draft one.'));
        $this->news();
        $run = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);
        $wait = $this->waitOf($run);
        $this->answeredByHand($wait, 'none');
        $wait->update(['answered_by' => null]);

        $this->assertTrue($this->app->make(Interpreter::class)->resume($this->claimedByHand($wait), $wait));

        $this->assertSame('unanswered', $run->fresh()->output['ended_at']);
        $step = $this->step($run, 'review');
        $this->assertSame('none', $step->port);
        $this->assertNull($step->output['by']);
    }

    public static function settings(): array
    {
        $question = 'question must be a non-empty string';
        $show = 'show must be a non-empty template string';
        $limit = 'limit must be a whole number of hours or days, from 1 hour to 30 days, as "3 days"';
        $rounds = 'rounds must be a whole number from 1 to 10';

        return [
            'question absent' => [['question' => null], [$question]],
            'question blank' => [['question' => '  '], [$question]],
            'show absent' => [['show' => null], [$show]],
            'show empty' => [['show' => ''], [$show]],
            '30 minutes' => [['limit' => '30 minutes'], [$limit]],
            '0 hours' => [['limit' => '0 hours'], [$limit]],
            '721 hours' => [['limit' => '721 hours'], [$limit]],
            '31 days' => [['limit' => '31 days'], [$limit]],
            'soon' => [['limit' => 'soon'], [$limit]],
            'an integer limit' => [['limit' => 3], [$limit]],
            'no limit' => [[], []],
            'null limit' => [['limit' => null], []],
            'empty limit' => [['limit' => ''], []],
            '1 hour' => [['limit' => '1 hour'], []],
            '30 days' => [['limit' => '30 days'], []],
            'rounds 0' => [['rounds' => 0], [$rounds]],
            'rounds 11' => [['rounds' => 11], [$rounds]],
            'rounds a string' => [['rounds' => '3'], [$rounds]],
            'rounds a fraction' => [['rounds' => 2.5], [$rounds]],
            'rounds 1' => [['rounds' => 1], []],
            'rounds 10' => [['rounds' => 10], []],
        ];
    }

    // Fails without: the sentence of each setting and its bounds.
    #[DataProvider('settings')]
    public function test_the_settings_of_an_approval_are_checked(array $change, array $problems)
    {
        $config = array_filter($change + ['question' => 'Publish this?', 'show' => '{{ nodes.draft.text }}'], fn ($value, $key) => $value !== null || $key === 'limit', ARRAY_FILTER_USE_BOTH);

        $this->assertSame($problems, $this->app->make(Registry::class)->nodeType('approval')->problems($config));
    }

    // Fails without: the graph's check of feedback_for for an approval.
    public function test_feedback_for_must_name_an_agent()
    {
        $this->news();
        $graph = $this->version->graph($this->app->make(Registry::class))->toArray();
        $graph['nodes'][array_search('review', array_column($graph['nodes'], 'id'), true)]['config']['feedback_for'] = 'published';

        try {
            Graph::fromArray($graph, $this->app->make(Registry::class));
            $this->fail('The graph was accepted.');
        } catch (InvalidGraph $e) {
            $this->assertSame(['review: feedback_for must be the id of an agent node'], $e->problems());
        }
    }

    // Fails without: the no port bounding a cycle, and only it.
    public function test_a_cycle_back_through_yes_is_refused_and_one_through_no_is_bounded()
    {
        $registry = $this->app->make(Registry::class);
        $this->news();
        $graph = $this->version->graph($registry)->toArray();
        $this->assertInstanceOf(Graph::class, Graph::fromArray($graph, $registry));

        foreach ($graph['edges'] as &$edge) {
            if ($edge['from'] === 'review' && $edge['port'] === 'yes') {
                $edge['to'] = 'draft';
            } elseif ($edge['from'] === 'review' && $edge['port'] === 'no') {
                $edge['to'] = 'published';
            }
        }
        unset($edge);

        try {
            Graph::fromArray($graph, $registry);
            $this->fail('The graph was accepted.');
        } catch (InvalidGraph $e) {
            $this->assertContains('a cycle passes through no port that bounds it', $e->problems());
        }
    }

    // Fails without: callsModel() false on both types (the design's "Evaluation", last line).
    public function test_a_version_of_nodes_that_wait_alone_is_activated_without_an_evaluation()
    {
        $registry = $this->app->make(Registry::class);
        $first = $this->later();
        $graph = $first->graph($registry)->toArray();
        $graph['nodes'][array_search('wait', array_column($graph['nodes'], 'id'), true)]['config'] = ['for' => '3 hours'];
        $second = Version::draft($this->flow, Graph::fromArray($graph, $registry));
        $this->assertSame('3 hours', $second->graph($registry)->node('wait')['config']['for']);

        $second->activate();

        $this->assertSame($second->getKey(), $this->flow->fresh()->active_version_id);
        $this->assertSame('1', $registry->versions()['node:approval']);
        $this->assertFalse($registry->nodeType('approval')->callsModel());
    }
}
