<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Tests\Support\DraftsCallers;
use NeuroMomentum\Plexus\Tests\Support\TakesInput;
use NeuroMomentum\Plexus\Tests\TestCase;

/** POST api/versions/{id}/calls: a version drafted again with the versions it calls as they are active now. */
class VersionCallsEndpointTest extends TestCase
{
    use DraftsCallers;
    use RefreshDatabase;
    use TakesInput;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: CallsController::store() drafting by Version::draftAgain(), under the name of the one who pressed
    public function test_a_version_is_drafted_with_the_versions_active_now_and_the_second_time_none_is_made(): void
    {
        $this->mayEdit();
        $note = $this->flow('customer-note');
        $this->active($note);
        $version = $this->active($this->flow('thanks'), ['customer-note']);
        $this->active($note, step: 'later');
        $this->actingAs(new GenericUser(['id' => 1, 'email' => 'ann@example.test']));

        $response = $this->press($version)->assertCreated();

        $draft = Version::query()->findOrFail($response->json('version.id'));
        $answered = ['id' => $draft->getKey(), 'number' => 2, 'hash' => $draft->hash, 'state' => 'draft'];
        $response->assertExactJson(['version' => $answered, 'created' => true]);
        $this->assertSame('ann@example.test', $draft->author);

        $nothing = ['version' => $answered, 'created' => false, 'notes' => ['Version 2 already calls the versions active now: no version was made.']];
        $this->press($version)->assertOk()->assertExactJson($nothing);
        $this->press($draft)->assertOk()->assertExactJson($nothing);
    }

    // Fails without: plexus.can:editPlexus on the route
    public function test_one_who_may_not_edit_is_refused(): void
    {
        $this->active($this->flow('customer-note'));
        $version = $this->active($this->flow('thanks'), ['customer-note']);

        $this->press($version)->assertForbidden();
    }

    // Fails without: a refused draft answered with the graph's problems alone, joined, as its message
    public function test_a_called_flow_that_has_gone_or_needs_a_field_refuses_the_press_with_the_problems(): void
    {
        $this->mayEdit();
        $note = $this->flow('customer-note');
        $this->active($note);
        $other = $this->flow('other-note');
        $this->active($other);
        $version = $this->active($this->flow('thanks'), ['customer-note', 'other-note']);

        $other->delete();
        $this->withInput($note, [['name' => 'name', 'type' => 'string', 'required' => true]]);

        $this->press($version)->assertStatus(409)->assertExactJson([
            'message' => 'call-0: the input of customer-note needs name; call-1: no flow here is named other-note',
        ]);
        $this->assertSame(1, $version->flow->versions()->count());
    }

    // Fails without: the body's type asked before the version is looked for, on a draft of its calls
    public function test_a_body_that_is_not_json_to_a_version_that_is_not_there_is_a_415_and_a_json_one_a_404(): void
    {
        $this->mayEdit();
        $uri = '/plexus/api/versions/999/calls';

        $this->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'], 'x=1')
            ->assertStatus(415)->assertExactJson(['message' => 'The body must be JSON.']);
        $this->postJson($uri)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    private function mayEdit(): void
    {
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
    }

    private function press(Version $version): TestResponse
    {
        return $this->postJson("/plexus/api/versions/{$version->getKey()}/calls");
    }
}
