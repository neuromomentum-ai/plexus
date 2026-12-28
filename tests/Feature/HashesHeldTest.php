<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Portable;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The guard: the hashes versions and flow files have, written down as constants. Holding no skill adds nothing to what
 * is hashed. A change here is a change of every evaluation's tie to its version.
 */
class HashesHeldTest extends TestCase
{
    use RefreshDatabase;

    /** Every flow file under tests/fixtures (a *.cases.json is a case set, not a flow file): [version hash, file hash]. */
    private const FIXTURES = [
        // classify.json names no visitor. decide.json and stops.json keep their words on purpose (a document that says
        // to write to the owner, an agent told to answer a visitor): other hashes and the demo rest on them.
        'classify.json' => ['9d9a072b329c64c635c343e6fd2bc63e1fbb16162b9e36db963450c6dc69ca1d', 'd5f6e8f6e5947cafe196f1010006d107ad9453791918b2f28ebb64c15f49fc9a'],
        'decide.json' => ['83bcc214141499ee40dc32d33c89c32974a1662e28809e2814c7487d1419e06a', 'b95e8210ed882e1a030edbdd47c4aba54c1c631df4f0c2f01cddb4ad901b71f1'],
        'stops.json' => ['ffda8ad3791179cd875de010d8a7e942e561e7e3d04a9ca14bed752456939731', '0535e2c36ce3d7f6c02b679119845f56a30529584d1ac9f416d95d888b96ec44'],
    ];

    private const DRAFTED = '9a33f5f482977638d9cfb4a59b3a39c4a101158486d644b7b952696caf110ef7';

    /** The version a save from the canvas makes of decide.json with one node's text changed, its knowledge still the file's. */
    private const SAVED_FROM_THE_CANVAS = 'd3f82608adf92396d08a4786772bab85e2994efab1ca4044c394ba91152b86ff';

    /** Portable::hash() of decide.json's graph and knowledge with decide.cases.json and a small evaluation. */
    private const WITH_CASES_AND_EVALUATION = '1359cc35698b28925527c08c71c9f580f9193b699cbfed37dc9fbd7f8a74dc0b';

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    public static function fixtures(): array
    {
        $files = array_map('basename', glob(__DIR__.'/../fixtures/*.json'));
        $flows = array_values(array_filter($files, fn (string $file) => ! str_ends_with($file, '.cases.json')));

        return array_combine($flows, array_map(fn (string $file) => [$file], $flows));
    }

    public function test_every_flow_file_under_the_fixtures_is_guarded()
    {
        $this->assertSame(array_keys(self::FIXTURES), array_keys(self::fixtures()));
    }

    #[DataProvider('fixtures')]
    public function test_a_fixture_imports_to_the_hashes_it_has_always_had(string $file)
    {
        $data = json_decode(file_get_contents(__DIR__.'/../fixtures/'.$file), true);

        $version = $this->app->make(Portable::class)->import($data);
        $graph = Graph::fromArray($data['version']['graph'], $this->app->make(Registry::class))->toArray();

        $this->assertSame(self::FIXTURES[$file], [
            $version->hash,
            Portable::hash($graph, $version->knowledge, $data['cases'] ?? null, $data['evaluation'] ?? null),
        ]);
        // The export writes the same hash, and its import is the same version.
        $exported = $this->app->make(Portable::class)->export($version);
        $this->assertSame(self::FIXTURES[$file][1], $exported['hash']);
        $this->assertTrue($version->is($this->app->make(Portable::class)->import($exported)));
    }

    // Fails without: the two settings of a failure kept in what is hashed
    public function test_a_setting_of_a_failure_changes_the_hash(): void
    {
        $data = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $registry = $this->app->make(Registry::class);
        $graph = $data['version']['graph'];
        $graph['nodes'][1]['config'] += ['try_again' => 2, 'on_failure' => 'error'];
        $graph['edges'][] = ['from' => 'decide', 'port' => 'error', 'to' => 'declined'];
        $held = Graph::fromArray($graph, $registry)->toArray();
        $hash = fn (array $graph) => Portable::hash($graph, $data['version']['knowledge']);
        // The same graph, its edges too, with one of the two keys taken from the step.
        $without = function (string $key) use ($held) {
            foreach ($held['nodes'] as $at => $node) {
                unset($held['nodes'][$at]['config'][$key]);
            }

            return $held;
        };

        $this->assertNotSame($hash($held), $hash($without('try_again')));
        $this->assertNotSame($hash($held), $hash($without('on_failure')));
    }

    public function test_a_file_hash_over_cases_and_an_evaluation_keeps_its_value()
    {
        $data = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $graph = Graph::fromArray($data['version']['graph'], $this->app->make(Registry::class))->toArray();
        $evaluation = ['version_hash' => 'v', 'cases_hash' => 'c', 'runs' => 1, 'results' => []];

        $this->assertSame(self::WITH_CASES_AND_EVALUATION, Portable::hash($graph, $data['version']['knowledge'], $cases, $evaluation));
    }

    public function test_a_version_drafted_directly_with_knowledge_and_a_declared_component_keeps_its_hash()
    {
        $registry = $this->app->make(Registry::class);
        $registry->version('engine', '0.1.0');
        $registry->version('node:output', '2.0.0');
        $graph = Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hello']],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $registry);
        $knowledge = ['site' => ['driver' => 'in_context', 'documents' => [['name' => 'A.txt', 'text' => 'Opening hours: nine to five.']]]];

        $version = Version::draft(Flow::create(['slug' => 'held', 'name' => 'Held']), $graph, $knowledge, 'A note is not hashed.');

        $this->assertSame(['engine' => '0.1.0', 'node:output' => '2.0.0'], $version->host);
        $this->assertSame(self::DRAFTED, $version->hash);
    }

    /** Every order the keys can arrive in. @return list<list<string>> */
    private static function arrivals(array $keys): array
    {
        if (count($keys) <= 1) {
            return [$keys];
        }
        $orders = [];
        foreach ($keys as $index => $key) {
            $rest = $keys;
            unset($rest[$index]);
            foreach (self::arrivals(array_values($rest)) as $order) {
                $orders[] = [$key, ...$order];
            }
        }

        return $orders;
    }

    /** A classify node whose classes, and each class's labels, arrive in $order; the first of $keys routes. */
    private function classifying(array $keys, array $order): Graph
    {
        $labels = array_fill_keys($order, 'A meaning.');

        return Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'sort', 'type' => 'classify', 'config' => ['classes' => array_fill_keys($order, ['labels' => $labels]), 'route' => $keys[0]]],
                ['id' => 'said', 'type' => 'output', 'config' => ['text' => 'Said.']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'sort'],
                ...array_map(fn (string $label) => ['from' => 'sort', 'port' => $label, 'to' => 'said'], $order),
            ],
        ], $this->app->make(Registry::class));
    }

    /** "0e1" and "0e2" are both zero as numbers; "2e1" < "1e3" as numbers, "1e3" < "1f" < "2e1" as text. */
    public static function numberLikeKeys(): array
    {
        return ['a tie' => [['0e1', '0e2']], 'a cycle' => [['1e3', '2e1', '1f']]];
    }

    #[DataProvider('numberLikeKeys')]
    public function test_a_version_hashes_the_same_whatever_order_its_keys_arrived_in(array $keys)
    {
        $flow = Flow::create(['slug' => 'arrivals', 'name' => 'Arrivals']);
        $hashes = [];
        foreach (self::arrivals($keys) as $order) {
            $knowledge = array_fill_keys($order, ['driver' => 'in_context', 'documents' => [['name' => 'A.txt', 'text' => 'A.']]]);
            $hashes[Version::draft($flow, $this->classifying($keys, $order), $knowledge)->hash] = implode(', ', $order);
        }

        $this->assertCount(1, $hashes, json_encode($hashes));
        $this->assertSame(1, $flow->versions()->count());
    }

    #[DataProvider('numberLikeKeys')]
    public function test_a_file_hashes_the_same_whatever_order_its_keys_arrived_in(array $keys)
    {
        $hashes = [];
        foreach (self::arrivals($keys) as $order) {
            $knowledge = array_fill_keys($order, ['driver' => 'in_context', 'documents' => [['name' => 'A.txt', 'text' => 'A.']]]);
            $cases = ['cases' => [['input' => ['text' => 'Hi.']]], 'groups' => array_fill_keys($order, 'A group.')];
            $hashes[Portable::hash($this->classifying($keys, $order)->toArray(), $knowledge, $cases)] = implode(', ', $order);
        }
        $this->assertCount(1, $hashes, json_encode($hashes));

        // A file written with its keys in one order and read with them in another still verifies.
        $written = Version::draft(Flow::create(['slug' => 'written', 'name' => 'Written']), $this->classifying($keys, $keys));
        $export = $this->app->make(Portable::class)->export($written);
        foreach (self::arrivals($keys) as $order) {
            $file = $export;
            $file['flow']['slug'] = 'read-'.implode('-', $order);
            $nodes = array_column($file['version']['graph']['nodes'], null, 'id');
            $nodes['sort']['config']['classes'] = array_fill_keys($order, ['labels' => array_fill_keys($order, 'A meaning.')]);
            $file['version']['graph']['nodes'] = array_values($nodes);

            $this->assertSame($written->hash, $this->app->make(Portable::class)->import(json_decode(json_encode($file), true))->hash);
        }
    }

    public function test_a_save_from_the_canvas_of_a_graph_that_names_what_the_version_holds_keeps_its_hash()
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        $data = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $from = $this->app->make(Portable::class)->import($data);
        $graph = $data['version']['graph'];
        $graph['nodes'][3]['config']['text'] = 'A new sentence.';

        $response = $this->call('POST', '/plexus/api/flows/decide/versions', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], json_encode(['graph' => $graph, 'from' => $from->getKey()]));

        $response->assertCreated();
        $this->assertSame(self::SAVED_FROM_THE_CANVAS, $response->json('version.hash'));
    }
}
