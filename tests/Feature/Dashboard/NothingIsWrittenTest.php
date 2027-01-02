<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\CaseChange;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\KnowledgeBase;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\VersionCopies;
use Workbench\Database\Seeders\DemoSeeder;

/** Looking is not changing: no GET of the dashboard writes a row, not even to put a stale mark right. */
class NothingIsWrittenTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        // The export is a GET of the list too, and must write nothing when it is allowed.
        Gate::define('exportPlexus', fn (?Authenticatable $user) => true);
        // So are the estimates of an evaluation, which an evaluation started after them may write.
        Gate::define('evaluatePlexus', fn (?Authenticatable $user) => true);
        // And what an overrule would change, which the overrule after it writes; a name is read, so it is computed whole.
        Gate::define('overrulePlexusJudge', fn (?Authenticatable $user) => true);
        // And how a flow is started, which the reader who may run reads with the fences' counts, and the reader who may set with the stamp.
        Gate::define('runPlexus', fn (?Authenticatable $user) => true);
        Gate::define('triggerPlexus', fn (?Authenticatable $user) => true);
        Gate::define('fencePlexus', fn (?Authenticatable $user) => true);
        // And the flow's case set, which one who may change it reads with what may be changed.
        Gate::define('casePlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
    }

    /** @return array<string, list<array<string, mixed>>> every row of every plexus_ table, in primary key order */
    private function rows(): array
    {
        $tables = collect(Schema::getTables())->pluck('name')->filter(fn (string $name) => str_starts_with($name, 'plexus_'))->sort()->values();
        $this->assertNotEmpty($tables);

        return $tables->mapWithKeys(fn (string $table) => [
            $table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        ])->all();
    }

    public function test_no_get_of_the_dashboard_changes_a_row(): void
    {
        $this->seed(DemoSeeder::class);

        // A mark a later evaluation contradicts, as a process that ended before settling it leaves one: asking the
        // version's rule would put it right, and a reading must not.
        $version = Version::orderBy('id')->firstOrFail();
        $version->update(['state' => 'passed', 'passed_at' => now(), 'evaluation' => ['evaluation' => 0, 'hash' => $version->hash, 'passed' => true]]);
        $evaluation = Evaluation::orderBy('id')->firstOrFail();
        $this->assertSame('failed', $evaluation->status);
        $played = EvaluationResult::where('evaluation_id', $evaluation->getKey())->orderBy('id')->firstOrFail();
        $run = Run::where('triggered_by', 'manual')->orderBy('id')->firstOrFail();
        // A play the judge alone flagged: what overruling it would change is computed, not refused.
        $flagged = EvaluationResult::where('evaluation_id', $evaluation->getKey())->orderByDesc('id')->firstOrFail();
        $flagged->update(['result' => 'warn', 'checks_passed' => true, 'overruled_at' => null]);
        // A second evaluation that ended, to set the first against.
        $second = $evaluation->replicate();
        $second->status = 'passed';
        $second->save();
        // A running evaluation quiet since an hour: abandoned, which a start or a replay closes and a reading only tells.
        $abandoned = $evaluation->replicate();
        $abandoned->fill(['status' => 'running', 'started_at' => now()->subHour(), 'finished_at' => null])->save();
        $this->assertTrue($abandoned->isAbandoned());
        // An evaluation that ended in an error while another of its version is being played: its replay estimate
        // names that one, and closes neither it nor the abandoned one.
        $errored = $evaluation->replicate();
        $errored->status = 'error';
        $errored->save();
        $playing = $evaluation->replicate();
        $playing->fill(['status' => 'running', 'started_at' => now(), 'finished_at' => null])->save();
        // A skill of the library, held by a version, so that its page has something to read.
        Skill::create(['name' => 'nothing-written', 'description' => 'A skill.', 'instructions' => 'Read it.', 'tools' => []]);
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['skills' => json_encode(['nothing-written' => ['description' => 'A skill.', 'instructions' => 'An older text.', 'tools' => []]])]);

        // A base of the library, held by a version with an older text, so that both reads have a copy to weigh.
        $base = KnowledgeBase::create(['name' => 'nothing-written']);
        KnowledgeDocument::create(['base_id' => $base->getKey(), 'position' => 0, 'name' => 'a.txt', 'text' => 'The text now.', 'bytes' => 13]);
        $held = DB::table('plexus_versions')->where('id', $version->getKey())->value('knowledge');
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['knowledge' => json_encode([
            ...(json_decode((string) $held, true) ?: []),
            'nothing-written' => ['driver' => 'in_context', 'library' => true, 'documents' => [['name' => 'a.txt', 'text' => 'An older text.']]],
        ])]);
        // Both writes were by query, so the table of copies is written again: the pages it reads have holders.
        VersionCopies::rebuild();

        // A change the seeder made, asked for by the id it has, which a sequence that other tests advanced does not make 1.
        $change = CaseChange::orderBy('id')->firstOrFail();

        // A conversation with a run, a refused turn and an entry of the host's own, asked for by the id it has.
        $thread = Thread::create(['flow_id' => $version->flow_id, 'thread_key' => 'user-42']);
        // The run the addresses name, so that the conversation's `before` names one of its turns on every database.
        $run->update(['thread_id' => $thread->getKey()]);
        ThreadEntry::create(['thread_id' => $thread->getKey(), 'kind' => 'refused', 'asked' => 'Again?', 'answered' => 'Closed.', 'data' => ['reason' => 'budget']]);
        ThreadEntry::create(['thread_id' => $thread->getKey(), 'kind' => 'note', 'data' => ['by' => 'host']]);

        // A run of news that waits at its review, with its wait, which the list of what waits and the run's page read.
        // The flow sets its own prices and queue; the demo's are put back, so the other reads read what they did.
        $kept = ['plexus.prices' => config('plexus.prices'), 'plexus.queue.connection' => config('plexus.queue.connection')];
        $this->news();
        $this->fake($this->drafted('Draft one.'));
        $waiting = $this->app->make(Plexus::class)->run('news', ['text' => 'Hi']);
        $this->assertSame('waiting', $waiting->status);
        config($kept);

        $addresses = [
            'plexus.api.registry' => ['api/registry'],
            'plexus.api.flows' => ['api/flows'],
            'plexus.api.flows.show' => ['api/flows/decide'],
            'plexus.api.flows.versions' => ['api/flows/decide/versions'],
            'plexus.api.flows.settings-changes' => ['api/flows/decide/settings-changes', 'api/flows/decide/settings-changes?page=2'],
            'plexus.api.flows.cases' => ['api/flows/decide/cases'],
            'plexus.api.flows.case-changes' => ['api/flows/decide/case-changes', 'api/flows/decide/case-changes?page=2', "api/flows/decide/case-changes?change={$change->getKey()}"],
            'plexus.api.flows.firings' => ['api/flows/decide/firings', 'api/flows/decide/firings?before=1'],
            'plexus.api.flows.starts' => ['api/flows/decide/starts'],
            'plexus.api.flows.event-fields' => ['api/flows/decide/event-fields/order-paid'],
            'plexus.api.flows.runs.case' => ["api/flows/decide/runs/{$run->getKey()}/case"],
            'plexus.api.flows.returns' => ['api/flows/decide/returns'],
            'plexus.api.schedules' => ['api/schedules'],
            'plexus.api.triggers' => ['api/triggers'],
            'plexus.api.versions.show' => ["api/versions/{$version->getKey()}"],
            'plexus.api.versions.compare' => ["api/versions/{$version->getKey()}/compare/{$version->getKey()}"],
            'plexus.api.versions.export' => ["api/versions/{$version->getKey()}/export"],
            'plexus.api.versions.run.show' => ["api/versions/{$version->getKey()}/run"],
            'plexus.api.versions.estimate' => ["api/versions/{$version->getKey()}/evaluation-estimate", "api/versions/{$abandoned->version_id}/evaluation-estimate"],
            'plexus.api.flows.threads' => ['api/flows/decide/threads', 'api/flows/decide/threads?refused=1&key=user-42&from=2000-01-01&to=2999-01-01&page=1'],
            'plexus.api.threads.show' => ["api/threads/{$thread->getKey()}", "api/threads/{$thread->getKey()}?before=run:{$run->getKey()}"],
            'plexus.api.runs' => ['api/runs', 'api/runs?flow=decide&status=done&page=1'],
            'plexus.api.runs.show' => ["api/runs/{$run->getKey()}", "api/runs/{$played->plexus_run_id}", "api/runs/{$waiting->getKey()}"],
            'plexus.api.waits' => ['api/waits', 'api/waits?flow=news&kind=person&page=1'],
            'plexus.api.evaluations' => ['api/evaluations', 'api/evaluations?flow=decide'],
            'plexus.api.evaluations.show' => ["api/evaluations/{$evaluation->getKey()}", "api/evaluations/{$abandoned->getKey()}"],
            'plexus.api.evaluations.estimate' => ["api/evaluations/{$evaluation->getKey()}/replay-estimate", "api/evaluations/{$abandoned->getKey()}/replay-estimate", "api/evaluations/{$errored->getKey()}/replay-estimate"],
            'plexus.api.evaluations.compare' => ["api/evaluations/{$second->getKey()}/compare/{$evaluation->getKey()}"],
            'plexus.api.evaluations.result' => ["api/evaluations/{$evaluation->getKey()}/results/{$played->getKey()}"],
            'plexus.api.evaluations.overrule.foresee' => ["api/evaluations/{$evaluation->getKey()}/results/{$played->getKey()}/overrule", "api/evaluations/{$evaluation->getKey()}/results/{$flagged->getKey()}/overrule"],
            'plexus.api.skills' => ['api/skills'],
            'plexus.api.skills.show' => ['api/skills/nothing-written'],
            'plexus.api.knowledge' => ['api/knowledge'],
            'plexus.api.knowledge.show' => ['api/knowledge/nothing-written'],
            'plexus.api.knowledge.documents.show' => ['api/knowledge/nothing-written/documents/'.KnowledgeDocument::query()->where('name', 'a.txt')->value('id')],
            'plexus.api.settings' => ['api/settings'],
            'plexus.api.settings.changes' => ['api/settings/changes', 'api/settings/changes?page=2'],
            'plexus.api.tools' => ['api/tools'],
            'plexus.api.missing' => ['api/nothing/here'],
            'plexus.shell' => ['flows', 'evaluations/'.$evaluation->getKey()],
        ];

        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'plexus.') && in_array('GET', $route->methods(), true))
            ->map(fn ($route) => $route->getName())
            ->sort()->values()->all();
        $listed = array_keys($addresses);
        sort($listed);
        $this->assertSame($routes, $listed, 'A GET route of the dashboard is not requested here (or one listed is gone).');

        $before = $this->rows();
        $writing = [];
        DB::listen(function (QueryExecuted $query) use (&$writing) {
            if (! preg_match('/^\s*select\b/i', $query->sql)) {
                $writing[] = $query->sql;
            }
        });

        foreach ($addresses as $name => $paths) {
            foreach ($paths as $path) {
                $this->get('/plexus/'.$path)->assertStatus($name === 'plexus.api.missing' ? 404 : 200);
                // An address that another route answers (a mistyped one, or a part left empty) is not the one meant.
                $this->assertSame($name, Route::currentRouteName(), "GET /plexus/{$path} is not answered by {$name}.");
                $this->assertSame([], $writing, "GET /plexus/{$path} ({$name}) ran a statement that is not a select: ".($writing[0] ?? ''));
            }
        }

        $this->assertSame($before, $this->rows());
        // The foresight of the flagged play was computed whole, not refused.
        $this->assertNull($this->get("/plexus/api/evaluations/{$evaluation->getKey()}/results/{$flagged->getKey()}/overrule")->json('refusal'));
    }

    public function test_checking_a_graph_that_is_not_stored_changes_no_row(): void
    {
        $this->seed(DemoSeeder::class);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $version = Version::orderBy('id')->firstOrFail();
        $graph = $version->graph;
        $graph['nodes'][] = ['id' => 'extra', 'type' => 'agent', 'config' => ['knowledge' => ['nowhere']]];

        $before = $this->rows();
        $writing = [];
        DB::listen(function (QueryExecuted $query) use (&$writing) {
            if (! preg_match('/^\s*select\b/i', $query->sql)) {
                $writing[] = $query->sql;
            }
        });

        $response = $this->call('POST', '/plexus/api/graphs/check', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(['graph' => $graph, 'from' => $version->getKey()]));

        $response->assertOk()->assertJsonPath('valid', false);
        $this->assertSame('plexus.api.graphs.check', Route::currentRouteName());
        $this->assertSame([], $writing, 'POST graphs/check ran a statement that is not a select: '.($writing[0] ?? ''));
        $this->assertSame($before, $this->rows());
    }
}
