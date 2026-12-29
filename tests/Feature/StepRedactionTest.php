<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Dashboard\Resources\RunResource;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Facades\Plexus as PlexusFacade;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Redaction\PatternRedactor;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\TestCase;

class StepRedactionTest extends TestCase
{
    use RefreshDatabase;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->node(new ClosureNode('gives', function ($c, $ctx) {
            $ctx->given(self::given());

            return new Outcome('out', ['text' => 'Parašysime į ona@example.lt.']);
        }));
        $this->registry->node(new ClosureNode('gives_then_fails', function ($c, $ctx) {
            $ctx->given(self::given());

            throw new \RuntimeException('Could not write to jonas@example.com or call +370 612 34567.');
        }));
        $this->registry->node(new ClosureNode('gives_unpriced', function ($c, $ctx) {
            $ctx->given(self::given());

            return new Outcome('out', ['text' => 'paid'], new Usage('anthropic', 'unpriced-model', 10, 10));
        }));
    }

    protected function tearDown(): void
    {
        ini_restore('pcre.backtrack_limit');
        parent::tearDown();
    }

    /** What a node is given: a person's address and phone at every depth, beside keys and values that are no text. */
    private static function given(): array
    {
        return [
            'prompt' => 'Rašykite jonas@example.com arba skambinkite 8 612 34567 / "kabutės" \\ ir 1/2.',
            'messages' => [
                ['role' => 'user', 'text' => 'Mano numeris +370 612 34567.'],
                ['role' => 'assistant', 'text' => 'Ačiū, parašysime į ona@example.lt.', 'loaded' => ['draft-message', 'refund-policy']],
                new \ArrayObject(['role' => 'user', 'text' => 'Arba (+370) 612-34567.']),
            ],
            'values' => [
                'count' => 861234567,
                'price' => 12.5,
                'yes' => true,
                'none' => null,
                'list' => [1, '2026-12-08', ['deep' => ['deeper' => 'x@y.lt']]],
                'jonas@example.com' => 'a key is kept',
            ],
        ];
    }

    private function version(string $middle): Version
    {
        $flow = Flow::create(['slug' => 'f'.uniqid(), 'name' => 'F']);
        $graph = Graph::fromArray(['schema' => 1, 'nodes' => [
            ['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'mid', 'type' => $middle], ['id' => 'end', 'type' => 'output'],
        ], 'edges' => [
            ['from' => 'start', 'port' => 'out', 'to' => 'mid'], ['from' => 'mid', 'port' => 'out', 'to' => 'end'],
        ]], $this->registry);

        return Version::draft($flow, $graph);
    }

    // Fails without: the kept state taken from the run's context, which no Redactor touches
    public function test_the_kept_state_is_not_masked_and_the_step_is()
    {
        config(['plexus.redact_steps' => true]);

        $run = $this->play('gives_then_fails');

        $this->assertSame('Mano e-paštas jonas@example.com', Halt::sole()->context['data']['input']['text']);
        $this->assertStringNotContainsString('jonas@example.com', self::raw($run, 'mid')['error']);
    }

    private function play(string $middle, ?Thread $thread = null, bool $budgeted = false): Run
    {
        $version = $this->version($middle);

        return $this->app->make(Interpreter::class)->run($version, ['text' => 'Mano e-paštas jonas@example.com'], $thread, budgeted: $budgeted);
    }

    /** The step's input and error columns as the database holds them. */
    private static function raw(Run $run, string $node): array
    {
        return (array) DB::connection((new Step)->getConnectionName())->table('plexus_steps')
            ->where('run_id', $run->getKey())->where('node_id', $node)->select(['input', 'error'])->first();
    }

    /** The bytes the Step model stores of an input: what the interpreter stored before anything could redact it. */
    private static function storedAsIs(Run $run, array $input): ?string
    {
        $step = $run->steps()->create(['sequence' => 99, 'node_id' => 'reference', 'type' => 'output', 'started_at' => now(), 'input' => $input]);

        return self::raw($run, 'reference')['input'];
    }

    /** A redactor that keeps every text it was handed, and marks each. */
    private function recording(array &$seen): Redactor
    {
        return new class($seen) implements Redactor
        {
            public function __construct(private array &$seen) {}

            public function redact(string $text): string
            {
                $this->seen[] = $text;

                return '[host]';
            }
        };
    }

    public function test_the_switch_is_off_by_default()
    {
        $this->assertFalse(config('plexus.redact_steps'));
    }

    public function test_with_the_switch_off_each_step_stores_what_its_node_was_given_and_its_error_byte_for_byte()
    {
        $seen = [];
        PlexusFacade::redactUsing($this->recording($seen));

        $done = $this->play('gives');
        $failed = $this->play('gives_then_fails');
        config(['plexus.prices' => []]);
        $unpriced = $this->play('gives_unpriced', budgeted: true);

        $this->assertSame([], $seen, 'No redactor is asked while the switch is off.');
        $this->assertSame(['done', 'failed', 'failed'], [$done->status, $failed->status, $unpriced->status]);
        foreach ([$done, $failed, $unpriced] as $run) {
            $this->assertSame(self::storedAsIs($run, self::given()), self::raw($run, 'mid')['input']);
        }
        $this->assertNull(self::raw($done, 'mid')['error']);
        $this->assertSame('RuntimeException: Could not write to jonas@example.com or call +370 612 34567.', self::raw($failed, 'mid')['error']);
        $this->assertSame('A model call could not be priced: unpriced-model.', self::raw($unpriced, 'mid')['error']);
        // A step whose node gave nothing still stores null.
        $this->assertSame([null, null], array_values(self::raw($done, 'start')));
    }

    public function test_a_switch_that_is_not_plainly_on_is_off()
    {
        foreach ([false, null, 0, '0', '', 'false', 'off', 'no'] as $value) {
            config(['plexus.redact_steps' => $value]);
            $run = $this->play('gives');
            $this->assertSame(self::given()['prompt'], $run->steps()->where('node_id', 'mid')->first()->input['prompt'], var_export($value, true));
        }
        foreach ([true, 1, '1', 'true', 'on', 'yes'] as $value) {
            config(['plexus.redact_steps' => $value]);
            $run = $this->play('gives');
            $this->assertStringNotContainsString('jonas@example.com', $run->steps()->where('node_id', 'mid')->first()->input['prompt'], var_export($value, true));
        }
    }

    public function test_with_the_switch_on_addresses_and_phones_are_masked_at_every_depth_and_keys_and_other_values_kept()
    {
        config(['plexus.redact_steps' => true]);

        $run = $this->play('gives');

        $this->assertSame('done', $run->status);
        // In key order on both sides: MySQL's JSON column gives an object's keys back in an order of its own.
        $this->assertSame(Canonical::sorted([
            'prompt' => 'Rašykite [e-mail] arba skambinkite [phone] / "kabutės" \\ ir 1/2.',
            'messages' => [
                ['role' => 'user', 'text' => 'Mano numeris [phone].'],
                ['role' => 'assistant', 'text' => 'Ačiū, parašysime į [e-mail].', 'loaded' => ['draft-message', 'refund-policy']],
                ['role' => 'user', 'text' => 'Arba [phone].'],
            ],
            'values' => [
                'count' => 861234567,
                'price' => 12.5,
                'yes' => true,
                'none' => null,
                'list' => [1, '2026-12-08', ['deep' => ['deeper' => '[e-mail]']]],
                'jonas@example.com' => 'a key is kept',
            ],
        ]), Canonical::sorted($run->steps()->where('node_id', 'mid')->first()->input));
    }

    public function test_with_the_switch_on_a_failed_steps_error_is_masked()
    {
        config(['plexus.redact_steps' => true]);

        $run = $this->play('gives_then_fails');

        $step = $run->steps()->where('node_id', 'mid')->first();
        $this->assertSame('RuntimeException: Could not write to [e-mail] or call [phone].', $step->error);
        $this->assertSame('Rašykite [e-mail] arba skambinkite [phone] / "kabutės" \\ ir 1/2.', $step->input['prompt']);
        $this->assertSame('node', $step->failure);
        // The run's own error is not the step's: it is kept as it is.
        $this->assertSame('RuntimeException: Could not write to jonas@example.com or call +370 612 34567.', $run->fresh()->error);
    }

    public function test_with_the_switch_on_nothing_but_the_steps_input_and_error_is_masked()
    {
        config(['plexus.redact_steps' => true]);
        $version = $this->version('gives');
        $thread = $this->app->make(Plexus::class)->thread($version->flow->slug);

        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'Mano e-paštas jonas@example.com'], $thread);

        $run = $run->fresh();
        $this->assertSame(['text' => 'Mano e-paštas jonas@example.com'], $run->input);
        $this->assertSame('Parašysime į ona@example.lt.', $run->output['text']);
        $this->assertSame(['text' => 'Parašysime į ona@example.lt.'], $run->steps()->where('node_id', 'mid')->first()->output);
        $this->assertSame(
            ['Mano e-paštas jonas@example.com', 'Parašysime į ona@example.lt.'],
            $thread->messages()->orderBy('id')->pluck('text')->all(),
        );
    }

    public function test_with_the_switch_on_the_run_page_still_reads_the_skills_kept_from_earlier_turns()
    {
        config(['plexus.redact_steps' => true]);
        $run = $this->play('gives');
        // As an agent's step: the run page reads kept skills from an agent's input alone.
        Step::query()->where('run_id', $run->getKey())->where('node_id', 'mid')->update(['type' => 'agent']);

        $step = collect($this->app->make(RunResource::class)->detail($run->fresh(), new Request)['steps'])->firstWhere('node_id', 'mid');

        $this->assertSame(['draft-message', 'refund-policy'], $step['kept_skills']);
        $this->assertSame('Mano numeris [phone].', $step['input']['messages'][0]['text']);
    }

    public function test_a_hosts_redactor_is_used_when_registered()
    {
        config(['plexus.redact_steps' => true]);
        $seen = [];
        PlexusFacade::redactUsing($this->recording($seen));

        $run = $this->play('gives_then_fails');

        $step = $run->steps()->where('node_id', 'mid')->first();
        $this->assertSame('[host]', $step->input['prompt']);
        $this->assertSame('[host]', $step->input['messages'][2]['text']);
        $this->assertSame(861234567, $step->input['values']['count']);
        $this->assertSame('[host]', $step->error);
        $this->assertContains('RuntimeException: Could not write to jonas@example.com or call +370 612 34567.', $seen);
        $this->assertContains('x@y.lt', $seen);
    }

    public function test_the_role_and_the_loaded_skills_of_a_message_are_never_handed_to_a_redactor()
    {
        // Plexus writes them itself; a redactor that rewrites every text must not break the run page's kept skills.
        config(['plexus.redact_steps' => true]);
        $seen = [];
        PlexusFacade::redactUsing(function (string $text) use (&$seen) {
            $seen[] = $text;

            return mb_strtoupper($text);
        });
        $run = $this->play('gives');
        Step::query()->where('run_id', $run->getKey())->where('node_id', 'mid')->update(['type' => 'agent']);

        $step = collect($this->app->make(RunResource::class)->detail($run->fresh(), new Request)['steps'])->firstWhere('node_id', 'mid');

        $this->assertSame(['user', 'assistant', 'user'], array_column($step['input']['messages'], 'role'));
        $this->assertSame(['draft-message', 'refund-policy'], $step['input']['messages'][1]['loaded']);
        $this->assertSame('AČIŪ, PARAŠYSIME Į ONA@EXAMPLE.LT.', $step['input']['messages'][1]['text']);
        $this->assertSame(['draft-message', 'refund-policy'], $step['kept_skills']);
        $this->assertSame([], array_intersect(['user', 'assistant', 'draft-message', 'refund-policy'], $seen));
    }

    public function test_a_skill_name_of_a_phones_form_is_kept_by_the_default()
    {
        config(['plexus.redact_steps' => true]);
        $this->registry->node(new ClosureNode('gives_odd_skill', function ($c, $ctx) {
            $ctx->given(['messages' => [['role' => 'assistant', 'text' => 'Call 8 612 34567.', 'loaded' => ['8-612-34567']]]]);

            return new Outcome('out', ['text' => 'ok']);
        }));

        $run = $this->play('gives_odd_skill');

        $this->assertSame(
            [['role' => 'assistant', 'text' => 'Call [phone].', 'loaded' => ['8-612-34567']]],
            $run->steps()->where('node_id', 'mid')->first()->input['messages'],
        );
    }

    public function test_a_callable_is_registered_as_a_redactor()
    {
        config(['plexus.redact_steps' => true]);
        $this->app->make(Plexus::class)->redactUsing(fn (string $text) => strtoupper($text));

        $run = $this->play('gives');

        $this->assertInstanceOf(Redactor::class, $this->app->make(Redactor::class));
        $this->assertSame('MANO NUMERIS +370 612 34567.', $run->steps()->where('node_id', 'mid')->first()->input['messages'][0]['text']);
    }

    public function test_without_a_registration_the_default_is_the_pattern_redactor()
    {
        $this->assertInstanceOf(PatternRedactor::class, $this->app->make(Redactor::class));
    }

    public function test_a_redactor_that_throws_fails_no_run_and_its_step_keeps_no_input()
    {
        Exceptions::fake();
        config(['plexus.redact_steps' => true]);
        PlexusFacade::redactUsing(fn (string $text) => throw new \LogicException('The redactor is down.'));

        $run = $this->play('gives');

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame('Parašysime į ona@example.lt.', $run->fresh()->output['text']);
        $this->assertSame(['start', 'mid', 'end'], $run->steps()->orderBy('sequence')->pluck('node_id')->all());
        $this->assertSame([null, null], array_values(self::raw($run, 'mid')));
        Exceptions::assertReported(fn (\LogicException $error) => $error->getMessage() === 'The redactor is down.');
    }

    public function test_a_redactor_that_throws_on_a_failed_step_leaves_its_error_masked_by_the_default()
    {
        Exceptions::fake();
        config(['plexus.redact_steps' => true]);
        PlexusFacade::redactUsing(fn (string $text) => throw new \LogicException('The redactor is down.'));

        $run = $this->play('gives_then_fails');

        $this->assertSame(['failed', 'node'], [$run->fresh()->status, $run->fresh()->failure]);
        $this->assertSame('RuntimeException: Could not write to jonas@example.com or call +370 612 34567.', $run->fresh()->error);
        $step = $run->steps()->where('node_id', 'mid')->first();
        $this->assertNull($step->input);
        $this->assertSame('RuntimeException: Could not write to [e-mail] or call [phone].', $step->error);
        $this->assertSame('node', $step->failure);
        Exceptions::assertReported(fn (\LogicException $error) => $error->getMessage() === 'The redactor is down.');
    }

    public function test_when_the_default_cannot_mask_the_error_either_the_step_keeps_no_error()
    {
        Exceptions::fake();
        config(['plexus.redact_steps' => true]);
        // The host's redactor throws after leaving PCRE unable to run the default's patterns.
        PlexusFacade::redactUsing(function (string $text) {
            ini_set('pcre.backtrack_limit', '1');

            throw new \LogicException('The redactor is down.');
        });

        $run = $this->play('gives_then_fails');
        ini_restore('pcre.backtrack_limit');

        $this->assertSame('failed', $run->fresh()->status);
        $this->assertSame([null, null], array_values(self::raw($run, 'mid')));
        Exceptions::assertReported(fn (\LogicException $error) => $error->getMessage() === 'The redactor is down.');
        Exceptions::assertReported(fn (\RuntimeException $error) => str_starts_with($error->getMessage(), 'The text could not be redacted'));
    }

    public function test_an_object_given_to_a_step_keeps_a_whole_float_when_steps_are_redacted()
    {
        $this->registry->node(new ClosureNode('gives_object', function ($c, $ctx) {
            $ctx->given(['payload' => (object) ['rate' => 1.0, 'note' => 'secret']]);

            return new Outcome('out', ['text' => 'ok']);
        }));
        PlexusFacade::redactUsing(fn (string $text) => str_replace('secret', '[redacted]', $text));
        $stored = function (Run $run) {
            $id = Step::where('run_id', $run->getKey())->where('node_id', 'mid')->value('id');

            return json_decode((string) DB::connection((new Step)->getConnectionName())->table('plexus_steps')->where('id', $id)->value('input'), false)->payload;
        };

        // With the switch off the object is stored as it is given: the float is a float.
        $kept = $stored($this->play('gives_object'));
        $this->assertSame(1.0, $kept->rate);
        $this->assertSame('secret', $kept->note);

        config(['plexus.redact_steps' => true]);
        $redacted = $stored($this->play('gives_object'));
        $this->assertSame('[redacted]', $redacted->note);
        $this->assertSame(1.0, $redacted->rate);
    }
}
