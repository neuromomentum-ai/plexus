<?php

namespace NeuroMomentum\Plexus;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\McpServiceProvider;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\EnvironmentKeys;
use NeuroMomentum\Plexus\Agents\FlowAgent;
use NeuroMomentum\Plexus\Agents\LaravelAiCaller;
use NeuroMomentum\Plexus\Agents\ProviderKeys;
use NeuroMomentum\Plexus\Console\ActivateVersion;
use NeuroMomentum\Plexus\Console\Cases;
use NeuroMomentum\Plexus\Console\Copies;
use NeuroMomentum\Plexus\Console\Digest;
use NeuroMomentum\Plexus\Console\Evaluate;
use NeuroMomentum\Plexus\Console\Examples;
use NeuroMomentum\Plexus\Console\ExportFlow;
use NeuroMomentum\Plexus\Console\FlowSettings;
use NeuroMomentum\Plexus\Console\HookTokens;
use NeuroMomentum\Plexus\Console\ImportFlow;
use NeuroMomentum\Plexus\Console\Install;
use NeuroMomentum\Plexus\Console\Overrule;
use NeuroMomentum\Plexus\Console\Prune;
use NeuroMomentum\Plexus\Console\RunFlow;
use NeuroMomentum\Plexus\Console\RunSchedules;
use NeuroMomentum\Plexus\Dashboard\Address;
use NeuroMomentum\Plexus\Dashboard\Assets;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Evaluation\Checks;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Hooks\Config;
use NeuroMomentum\Plexus\Http\Middleware\AgentToken as AgentTokenMiddleware;
use NeuroMomentum\Plexus\Http\Middleware\Authorize;
use NeuroMomentum\Plexus\Http\Middleware\CreditsSettings;
use NeuroMomentum\Plexus\Mail\MailWaits;
use NeuroMomentum\Plexus\Models\AgentToken;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Models\ToolLimit;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Nodes\ApprovalNode;
use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\ClassifyNode;
use NeuroMomentum\Plexus\Nodes\ConditionNode;
use NeuroMomentum\Plexus\Nodes\DelayNode;
use NeuroMomentum\Plexus\Nodes\EventTrigger;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\GuardNode;
use NeuroMomentum\Plexus\Nodes\JudgeNode;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Nodes\ManualTrigger;
use NeuroMomentum\Plexus\Nodes\OutputNode;
use NeuroMomentum\Plexus\Nodes\RecordTrigger;
use NeuroMomentum\Plexus\Nodes\ScheduleTrigger;
use NeuroMomentum\Plexus\Nodes\SubflowNode;
use NeuroMomentum\Plexus\Nodes\ToolNode;
use NeuroMomentum\Plexus\Nodes\TransformNode;
use NeuroMomentum\Plexus\Nodes\WebhookTrigger;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Redaction\PatternRedactor;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tools\ToolCalls;
use NeuroMomentum\Plexus\Tools\ToolLimits;
use NeuroMomentum\Plexus\Triggers\Firings;
use NeuroMomentum\Plexus\Triggers\Listening;
use NeuroMomentum\Plexus\Triggers\NamedFlows;
use NeuroMomentum\Plexus\Versions\Pins;
use NeuroMomentum\Plexus\Versions\Reach;

class PlexusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/plexus.php', 'plexus');

        $this->app->bindIf(Caller::class, LaravelAiCaller::class);
        // A host that binds its own ProviderKeys keeps it: the settings page shows only what that answers of a key.
        $this->app->bindIf(ProviderKeys::class, EnvironmentKeys::class);
        // What masks a step's stored input and error with plexus.redact_steps on; Plexus::redactUsing() puts a host's own.
        $this->app->singletonIf(Redactor::class, PatternRedactor::class);

        // After every provider has registered (so the recorders' configs are merged) and before any has booted (so
        // their own boot reads the list as it is made here).
        $this->app->booting(fn () => $this->leaveTokenAddressOutOfRecorders());

        $this->app->singleton(Plexus::class);
        $this->app->singleton(Fences::class);
        $this->app->singleton(SettingsAuthor::class);
        // One for the application: a class registered again attaches no second listener.
        $this->app->singleton(Listening::class);
        // Scoped: a request and a queued job each read the values set in the dashboard afresh.
        $this->app->scoped(Options::class);
        // Scoped: the models set there, with their prices, are read once a request and once a queued job.
        $this->app->scoped(ModelCatalog::class);
        // Scoped: a registered tool is made at most once a request to read its description, and again in the next.
        $this->app->scoped(ToolDescriptions::class);
        // Scoped: the limits of the tools are read once a request and once a queued job.
        $this->app->scoped(ToolLimits::class);
        // Scoped: a request and a queued job each begin with no run being played and with the triggers heard.
        $this->app->scoped(Playing::class);
        $this->app->scoped(ToolCalls::class);
        $this->app->scoped(Firings::class);
        $this->app->scoped(NamedFlows::class);
        // Scoped: what the versions call is read once a request and once a queued job.
        $this->app->scoped(Pins::class);
        $this->app->scoped(Reach::class);
        // Scoped: whether the migration of each has run is asked at most once a request and once a queued job.
        $later = [
            Wait::class, Halt::class, Tick::class, Listener::class, FailureMail::class, AgentToken::class,
            ToolLimit::class, ToolCall::class,
        ];
        foreach ($later as $model) {
            $this->app->scoped($model::MIGRATED, fn () => $model::tableThere());
        }
        Event::listen(RunWaiting::class, [MailWaits::class, 'handle']);
        Event::listen(StepCompleted::class, FlowAgent::turnEnded(...));
        $this->app->singleton(Assets::class, fn () => new Assets(__DIR__.'/../dist', public_path('vendor/plexus')));

        $this->app->singleton(Registry::class, function ($app) {
            $registry = new Registry;
            self::nodeTypes($registry, $app);
            $registry->history('thread', History::thread(...));
            $registry->guard('not_empty', Guards::notEmpty(...), ['fallback'], null, Guards::notEmptyProblems(...), Guards::NOT_EMPTY_FIELDS);
            $registry->check('equals', Checks::equals(...), ['text'], Checks::equalsProblems(...), Checks::FIELDS['equals']);
            $registry->check('contains_any', Checks::containsAny(...), ['phrases'], Checks::containsAnyProblems(...), Checks::FIELDS['contains_any']);
            $registry->check('matches_none', Checks::matchesNone(...), ['patterns'], Checks::matchesNoneProblems(...), Checks::FIELDS['matches_none']);
            $registry->check('left_by', Checks::leftBy(...), ['node', 'port'], Checks::leftByProblems(...), Checks::FIELDS['left_by']);
            $registry->check('ends_at', Checks::endsAt(...), ['node'], Checks::endsAtProblems(...), Checks::FIELDS['ends_at']);
            $registry->check('is_fixed', Checks::isFixed(...));
            $registry->check('no_new_numbers', Checks::noNewNumbers(...));
            $registry->guard('withhold', Guards::withhold(...), ['pattern', 'fallback'], null, Guards::withholdProblems(...), Guards::WITHHOLD_FIELDS);

            return $registry;
        });
    }

    /** Registers the built-in node types. */
    private static function nodeTypes(Registry $registry, Application $app): void
    {
        $registry->node(new ManualTrigger);
        $registry->node(new ChatTrigger);
        $registry->node(new ScheduleTrigger);
        $registry->node(new WebhookTrigger);
        $registry->node(new RecordTrigger($registry));
        $registry->node(new EventTrigger($registry));
        $registry->node(new FlowTrigger);
        $registry->node(new MailTrigger($registry));
        $registry->node(new OutputNode);
        $registry->node(new FailNode);
        $registry->node(new ConditionNode);
        $registry->node(new GuardNode($registry));
        // The Caller is resolved at each call, so one bound later (or in a test) is used. A type's version is raised when
        // what it sends a model changes (a node's `temperature` aside); that of a type that waits, when what it waits for
        // or how it goes on does; that of subflow, when what it gives the called run or the port it leaves by does.
        $registry->node(new AgentNode($registry, fn () => $app->make(Caller::class)), '2');
        $registry->node(new JudgeNode(fn () => $app->make(Caller::class)), '1');
        $registry->node(new ClassifyNode($registry, fn () => $app->make(Caller::class)), '3');
        $registry->node(new DelayNode, '1');
        $registry->node(new ApprovalNode, '1');
        $registry->node(new ToolNode($registry, $app));
        $registry->node(new SubflowNode($registry), '1');
        $registry->node(new TransformNode);
        $registry->node(new ForEachNode);
    }

    /**
     * The addresses that answer a made token, once and in clear, are left out of Telescope's and Debugbar's records,
     * for whichever of the two is installed. A config that is absent is not made, and a pattern already there is not
     * added again.
     */
    private function leaveTokenAddressOutOfRecorders(): void
    {
        $prefix = Address::prefix();

        if ($prefix === null) {
            return;
        }

        $under = $prefix === '' ? '' : $prefix.'/';
        $patterns = [$under.'api/flows/*/hook-tokens', $under.'api/agent-tokens'];

        foreach (['telescope' => 'ignore_paths', 'debugbar' => 'except'] as $package => $key) {
            if (! is_array(config($package))) {
                continue;
            }

            $held = config("{$package}.{$key}", []);
            $held = is_array($held) ? $held : [];

            $missing = array_filter($patterns, fn (string $pattern) => ! in_array($pattern, $held, true));
            if ($missing !== []) {
                config(["{$package}.{$key}" => [...$held, ...$missing]]);
            }
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'plexus');
        // Registered here, so that it runs before the model's own checks of the settings.
        Flow::saving(Offer::guard(...));
        $this->app['router']->aliasMiddleware('plexus.can', Authorize::class);
        $this->app['router']->aliasMiddleware('plexus.credits', CreditsSettings::class);

        // An empty path (null, false, or only whitespace) switches the dashboard off, with a domain or without. The root
        // (slashes alone) is for a domain of its own: without one its catch-all would answer the whole site. A host
        // that has cached its routes has the dashboard's in the cache.
        $path = Address::prefix();

        if (! $this->app->routesAreCached() && Config::dashboardIsOn()) {
            // Only what is really absent is dropped: a prefix of '0' is a prefix, which a bare array_filter would lose.
            Route::group(array_filter([
                'prefix' => $path,
                'domain' => PlexusConfig::domain(),
                'middleware' => PlexusConfig::middleware(),
            ], fn ($value) => ! in_array($value, [null, '', []], true)), __DIR__.'/../routes/dashboard.php');
        }

        // The webhook is registered only where a sound path is named, and never throws: a path with a fault, or a domain
        // that is not a host name, registers nothing (Hooks\Config says why). '0' is a sound path, so null is what is
        // asked, never truthiness. A host that has cached its routes has the hook's in the cache, or not.
        $hooks = Config::path();

        if (! $this->app->routesAreCached() && $hooks !== null) {
            Route::group(array_filter([
                'prefix' => $hooks,
                'domain' => Config::domain(),
                'middleware' => Config::middleware(),
            ], fn ($value) => ! in_array($value, [null, '', []], true)), __DIR__.'/../routes/hooks.php');
        }

        $this->openToOutsideAgents();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/plexus.php' => config_path('plexus.php'),
            ], 'plexus-config');

            $this->publishes([
                __DIR__.'/../dist' => public_path('vendor/plexus'),
            ], 'plexus-assets');

            // The digest mail's view alone: a host's frozen copy of the dashboard's page would go stale.
            $this->publishes([
                __DIR__.'/../resources/views/digest.blade.php' => resource_path('views/vendor/plexus/digest.blade.php'),
            ], 'plexus-views');

            $this->commands([ImportFlow::class, Examples::class, ExportFlow::class, RunFlow::class, ActivateVersion::class, FlowSettings::class, Cases::class, Evaluate::class, Overrule::class, Prune::class, Digest::class, RunSchedules::class, HookTokens::class, Copies::class, Install::class]);
        }
    }

    /**
     * The outside agents' address, registered as the hooks' is, where a sound path is named (Offers\Config says why one
     * is not). laravel/mcp's provider is registered too, for a host that turned its discovery off.
     */
    private function openToOutsideAgents(): void
    {
        $path = Offers\Config::path();
        if ($path === null) {
            return;
        }
        $this->app->register(McpServiceProvider::class);

        if (! $this->app->routesAreCached()) {
            $domain = Offers\Config::domain();
            // The group puts the token's middleware on the package's own answers to GET and DELETE too.
            Route::group(
                ['middleware' => [...Offers\Config::middleware(), AgentTokenMiddleware::class]]
                    + ($domain === null ? [] : ['domain' => $domain]),
                fn () => Mcp::web($path, Offers\Server::class)->name('plexus-mcp'),
            );
        }
    }
}
