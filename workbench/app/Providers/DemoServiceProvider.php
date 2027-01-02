<?php

namespace Workbench\App\Providers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tools\ReadFeed;
use Workbench\App\DemoCaller;
use Workbench\App\DemoNoteNode;
use Workbench\App\DemoOrder;
use Workbench\App\DemoOrderPaid;
use Workbench\App\DemoPlainNode;
use Workbench\App\DemoProduct;
use Workbench\App\FindOrdersTool;
use Workbench\App\LookUpTool;
use Workbench\App\SendMessageTool;

/**
 * The demo's gates, for development only (testbench.yaml): everyone may do everything, the viewer header leaves only
 * looking, the arranger header refuses edit, activate and evaluate, and the name header says who acts. The gates take a
 * missing user: the demo has no login, and Laravel refuses a guest otherwise.
 */
class DemoServiceProvider extends ServiceProvider
{
    public const VIEWER = 'X-Plexus-Demo-Viewer';

    /** Refused `editPlexus`, `activatePlexus` and `evaluatePlexus` only: one who may arrange, as a host's user is on the day it installs the dashboard. */
    public const ARRANGER = 'X-Plexus-Demo-Arranger';

    /**
     * Who acts, for what records a name (an overrule, its withdrawal, a version's author): the demo has no login, so it
     * names nobody unless a request says who it is. A browser test sends it to overrule as someone, and leaves it out to
     * see the refusal for want of a name.
     */
    public const NAME = 'X-Plexus-Demo-Name';

    /**
     * A way back for this request, as "label|address": the demo's config names none (`plexus.back`), and a browser test
     * sends this to see the link a host that names one gets.
     */
    public const BACK = 'X-Plexus-Demo-Back';

    /**
     * What the demo's source `demo_documents` gives for this request: without the header the documents of the flow
     * `documented`; `changed`, one with another text; `reordered`, the same in the other order; `unreadable`, an
     * exception. A browser test sends it to see a version's documents behind their source.
     */
    public const DOCUMENTS = 'X-Plexus-Demo-Documents';

    /** The documents of the demo's source, as the seeder reads them for the flow `documented`. */
    public const SEEDED_DOCUMENTS = [
        ['name' => 'Opening hours.md', 'text' => 'The Harbour Office opens at nine on weekdays.'],
        ['name' => 'Contact.md', 'text' => 'Write to the Harbour Office by post.'],
    ];

    /** What one who carries the arranger header is refused. */
    private const NOT_ARRANGING = ['editPlexus', 'activatePlexus', 'evaluatePlexus'];

    public function register(): void
    {
        // Bound as a class, not an instance, so the seeder's own FakeCaller instances still answer while it seeds.
        $this->app->bind(Caller::class, DemoCaller::class);

        // The prices of the demo's models, so an evaluation of the flows that name them may start and shows money.
        config(['plexus.prices' => DemoCaller::PRICES]);

        // The server and the queue worker (.docker/demo.sh) write the one SQLite file at once: each waits for the
        // other's write to end rather than refusing at once, and in write-ahead mode a page that reads is not kept
        // waiting by a play being stored. The skeleton's config/database.php reads neither from the environment.
        config([
            'database.connections.sqlite.busy_timeout' => 10000,
            'database.connections.sqlite.journal_mode' => 'wal',
        ]);

        // The library's skills from files are the demo's own (workbench/resources/skills), not the skeleton's.
        config(['plexus.skills.paths' => [dirname(__DIR__, 2).'/resources/skills']]);

        // The address outside agents call, so that the box of a flow and the page Triggers show one.
        config(['plexus.mcp.path' => 'agents/mcp']);

        // The demo of forms.spec.ts alone (demo-forms in docker-compose.yml) names a highest temperature in config.
        if (env('PLEXUS_DEMO_FORMS') === '1') {
            config(['plexus.temperatures' => ['demo-agent' => 0.7]]);
        }

        // The demo of subflow.spec.ts alone (demo-subflow in docker-compose.yml) is seeded with the flows that call flows.
        if (env('PLEXUS_DEMO_SUBFLOW') === '1') {
            config(['demo.subflow' => true]);
        }
    }

    public function boot(): void
    {
        $this->app->make(Plexus::class)->actor(function (Request $request): ?string {
            $name = $request->header(self::NAME);

            return is_string($name) && $name !== '' ? $name : null;
        });

        // The demo's server boots anew for every request, so the request's own header can set what its config holds.
        $back = request()->header(self::BACK);
        if (is_string($back) && str_contains($back, '|')) {
            [$label, $url] = explode('|', $back, 2);
            config(['plexus.back' => ['label' => $label, 'url' => $url]]);
        }

        // Read when the dashboard asks, so the header of the request that asks decides what it gives.
        $this->app->make(Plexus::class)->source('demo_documents', function (): array {
            return match (request()->header(self::DOCUMENTS)) {
                'changed' => [self::SEEDED_DOCUMENTS[0], ['name' => 'Contact.md', 'text' => 'Write to the Harbour Office by e-mail.']],
                'reordered' => array_reverse(self::SEEDED_DOCUMENTS),
                'unreadable' => throw new \RuntimeException('The demo source cannot be read for this request.'),
                default => self::SEEDED_DOCUMENTS,
            };
        });

        // The tool the demo's skill `draft-message` brings, so that a version may hold the skill. Run only by the
        // demo's Caller for the model `demo-agent`; every other model answers from the spec alone.
        $this->app->make(Plexus::class)->tool('send_message', SendMessageTool::class);
        // The tool of the flow `rated`, whose two arguments its tool node's panel draws as rows, and of the called flow of
        // the demo that is given the flows that call flows.
        $this->app->make(Plexus::class)->tool('look_up', LookUpTool::class);
        // No seeded flow calls it: its arguments are of every type a tool step's form draws.
        $this->app->make(Plexus::class)->tool('find_orders', FindOrdersTool::class);
        // The package's own tool, so that the page Tools lists one the application did not write. No seeded flow calls it.
        $this->app->make(Plexus::class)->tool('read_feed', ReadFeed::class);
        // Two node types of an application: one whose form holds a JSON field, one with no form. No seeded flow holds them.
        $this->app->make(Plexus::class)->node(new DemoNoteNode);
        $this->app->make(Plexus::class)->node(new DemoPlainNode);
        // A guard of an application that says none of its options, which the panel asks as rows. It lets the text through.
        $this->app->make(Plexus::class)->guard('house_rule', fn (string $text, array $config) => $text, ['words'], null, fn (array $config) => []);

        self::sources($this->app->make(Plexus::class));
        $this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');

        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);

        foreach (['changePlexus', 'editPlexus', 'exportPlexus', 'overrulePlexusJudge', 'activatePlexus', 'evaluatePlexus', 'runPlexus', 'triggerPlexus', 'fencePlexus', 'casePlexus', 'configurePlexus', 'approvePlexus'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => ! request()->hasHeader(self::VIEWER)
                && ! (in_array($ability, self::NOT_ARRANGING, true) && request()->hasHeader(self::ARRANGER)));
        }
    }

    /** Names what a flow of the demo may start at. The seeder calls it too, for a test that seeds without this provider. */
    public static function sources(Plexus $plexus): void
    {
        $plexus->record('orders', DemoOrder::class, fields: ['id' => 'integer', 'status' => 'string', 'total']);
        $plexus->record('products', DemoProduct::class, fields: ['id' => 'integer', 'stock' => 'integer']);
        $plexus->event('order-paid', DemoOrderPaid::class, fn (DemoOrderPaid $event) => ['order' => $event->order, 'total' => $event->total], version: '1');
        $plexus->mailbox('support');
    }
}
