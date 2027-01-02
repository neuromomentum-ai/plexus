<?php

use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Http\Controllers\AgentTokensController;
use NeuroMomentum\Plexus\Http\Controllers\CallsController;
use NeuroMomentum\Plexus\Http\Controllers\CasesController;
use NeuroMomentum\Plexus\Http\Controllers\DocumentsController;
use NeuroMomentum\Plexus\Http\Controllers\EvaluatingController;
use NeuroMomentum\Plexus\Http\Controllers\EvaluationsController;
use NeuroMomentum\Plexus\Http\Controllers\FencesController;
use NeuroMomentum\Plexus\Http\Controllers\FlowsController;
use NeuroMomentum\Plexus\Http\Controllers\GoOnController;
use NeuroMomentum\Plexus\Http\Controllers\GraphsController;
use NeuroMomentum\Plexus\Http\Controllers\HookTokensController;
use NeuroMomentum\Plexus\Http\Controllers\KnowledgeController;
use NeuroMomentum\Plexus\Http\Controllers\ListenerController;
use NeuroMomentum\Plexus\Http\Controllers\NotFoundController;
use NeuroMomentum\Plexus\Http\Controllers\OfferController;
use NeuroMomentum\Plexus\Http\Controllers\OverrulingController;
use NeuroMomentum\Plexus\Http\Controllers\RegistryController;
use NeuroMomentum\Plexus\Http\Controllers\ReturnsController;
use NeuroMomentum\Plexus\Http\Controllers\RunCaseController;
use NeuroMomentum\Plexus\Http\Controllers\RunNowController;
use NeuroMomentum\Plexus\Http\Controllers\RunsController;
use NeuroMomentum\Plexus\Http\Controllers\SchedulesController;
use NeuroMomentum\Plexus\Http\Controllers\SettingsController;
use NeuroMomentum\Plexus\Http\Controllers\ShellController;
use NeuroMomentum\Plexus\Http\Controllers\SkillsController;
use NeuroMomentum\Plexus\Http\Controllers\StartsController;
use NeuroMomentum\Plexus\Http\Controllers\ThreadsController;
use NeuroMomentum\Plexus\Http\Controllers\ToolsController;
use NeuroMomentum\Plexus\Http\Controllers\TriggersController;
use NeuroMomentum\Plexus\Http\Controllers\VersionsController;
use NeuroMomentum\Plexus\Http\Controllers\WaitsController;

// Every route of the dashboard needs at least `viewPlexus`, so it is asked once, for the whole group.
Route::middleware('plexus.can:viewPlexus')->group(function () {
    // The API routes go above `plexus.api.missing`; the shell takes every address left, so it comes last.
    Route::get('api/registry', RegistryController::class)->name('plexus.api.registry');

    Route::get('api/flows', [FlowsController::class, 'index'])->name('plexus.api.flows');
    // Makes a flow with one chat trigger as its first draft; only one who edits has a graph to make.
    Route::post('api/flows', [FlowsController::class, 'create'])
        ->middleware(['plexus.can:editPlexus', 'plexus.credits'])
        ->name('plexus.api.flows.create');
    // Imports a flow file as a draft, never carrying its evaluation; only one who edits has a flow to bring in.
    Route::post('api/flows/import', [FlowsController::class, 'import'])
        ->middleware(['plexus.can:editPlexus', 'plexus.credits'])
        ->name('plexus.api.flows.import');
    Route::get('api/flows/{slug}', [FlowsController::class, 'show'])->name('plexus.api.flows.show');
    Route::get('api/flows/{slug}/versions', [FlowsController::class, 'versions'])->name('plexus.api.flows.versions');
    // The flow's settings' changes, fifty to a page, newest first; every reader may read them.
    Route::get('api/flows/{slug}/settings-changes', [FlowsController::class, 'settingsChanges'])->name('plexus.api.flows.settings-changes');
    // The flow's case set whole, for one whom exportPlexus or casePlexus allows: no gate in front of a route can say
    // "or", so the controller asks both, each by its own name.
    Route::get('api/flows/{slug}/cases', [CasesController::class, 'index'])->name('plexus.api.flows.cases');
    // The flow's case changes, fifty to a page, newest first; ?change=<id> answers that change's set before. Reading rule.
    Route::get('api/flows/{slug}/case-changes', [CasesController::class, 'changes'])->name('plexus.api.flows.case-changes');
    // Plays a case's examples through its checks by the rules a save uses and stores nothing, under the reading rule.
    Route::post('api/flows/{slug}/cases/try', [CasesController::class, 'try'])->name('plexus.api.flows.cases.try');
    // Change the flow's case set one case at a time, or by its runs, groups and judge, from the stamp the page read.
    Route::post('api/flows/{slug}/cases', [CasesController::class, 'store'])
        ->middleware(['plexus.can:casePlexus', 'plexus.credits'])
        ->name('plexus.api.flows.cases.store');
    Route::put('api/flows/{slug}/cases/{id}', [CasesController::class, 'save'])
        ->middleware(['plexus.can:casePlexus', 'plexus.credits'])
        ->name('plexus.api.flows.cases.update');
    Route::delete('api/flows/{slug}/cases/{id}', [CasesController::class, 'destroy'])
        ->middleware(['plexus.can:casePlexus', 'plexus.credits'])
        ->name('plexus.api.flows.cases.destroy');
    Route::put('api/flows/{slug}/cases-set', [CasesController::class, 'set'])
        ->middleware(['plexus.can:casePlexus', 'plexus.credits'])
        ->name('plexus.api.flows.cases-set.update');
    // Drafts an edited graph as the flow's next version, as an import does; only one who edits has a graph to save.
    Route::post('api/flows/{slug}/versions', [FlowsController::class, 'store'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.flows.versions.store');
    // Runs the flow's active version once on the queue, as its schedule or hook would: it may call a model, which is paid
    // for, so it has an ability of its own.
    Route::post('api/flows/{slug}/runs', RunNowController::class)
        ->middleware('plexus.can:runPlexus')
        ->name('plexus.api.flows.runs.store');
    // Saves the flow's times, the whole list at once, from the stamp the page read: a time is a setting of the flow and
    // changes no version.
    Route::put('api/flows/{slug}/schedules', [SchedulesController::class, 'save'])
        ->middleware(['plexus.can:triggerPlexus', 'plexus.credits'])
        ->name('plexus.api.flows.schedules.update');
    // Saves the flow's five fences at once, from the stamp the page read; the times are not written by it.
    Route::put('api/flows/{slug}/fences', [FencesController::class, 'save'])
        ->middleware(['plexus.can:fencePlexus', 'plexus.credits'])
        ->name('plexus.api.flows.fences.update');
    // Offers the flow as a tool to outside agents, changes its name and text or ends the offer, from the stamp read.
    Route::put('api/flows/{slug}/tool', [OfferController::class, 'save'])
        ->middleware(['plexus.can:triggerPlexus', 'plexus.credits'])
        ->name('plexus.api.flows.tool.update');
    // What a trigger at a record, an event, the end of a flow's run or a mail recorded while it watches, twenty a page,
    // newest first; ?before=<id> answers those older than it. Every reader may read them.
    Route::get('api/flows/{slug}/firings', [ListenerController::class, 'firings'])->name('plexus.api.flows.firings');
    // What the flow's trigger caught, twenty with their inputs whole, newest first, for one whom runPlexus or casePlexus
    // allows: no gate in front of a route can say "or", so the controller asks both, each by its own name.
    Route::get('api/flows/{slug}/starts', [StartsController::class, 'index'])->name('plexus.api.flows.starts');
    // What a case takes from a run of the flow, with the run's input whole: for one whom casePlexus allows.
    Route::get('api/flows/{slug}/runs/{id}/case', RunCaseController::class)
        ->middleware('plexus.can:casePlexus')
        ->name('plexus.api.flows.runs.case');
    // The names and types of the fields of the newest start of an event the flow caught, and no value; every reader may
    // read them. The parameter is {name}: a host may bind {export} and {import} to models.
    Route::get('api/flows/{slug}/event-fields/{name}', [StartsController::class, 'eventFields'])->name('plexus.api.flows.event-fields');
    // What the flow's newest version returns, as names and types, and no value of any run; every reader may read it.
    Route::get('api/flows/{slug}/returns', ReturnsController::class)->name('plexus.api.flows.returns');
    // Sets the mode of a flow's trigger at a record, an event, the end of a flow's run or a mail from the stamp the page
    // read: a setting of the flow, which changes no version.
    Route::put('api/flows/{slug}/trigger', [ListenerController::class, 'save'])
        ->middleware(['plexus.can:triggerPlexus', 'plexus.credits'])
        ->name('plexus.api.flows.trigger.update');
    // Every flow's times, when the scheduler last ran and what keeps the times from running; every reader may read
    // them, and its `can` says who may set them.
    Route::get('api/schedules', [SchedulesController::class, 'index'])->name('plexus.api.schedules');
    // Every flow that starts at a record, an event, the end of a flow's run or a mail, with its listener, its last run and
    // its day; every reader may read them, and its `can` says who may set a trigger.
    Route::get('api/triggers', [TriggersController::class, 'index'])->name('plexus.api.triggers');
    // Says a typed time in words with its next three times, or what is wrong with it; writes nothing.
    Route::post('api/schedules/check', [SchedulesController::class, 'check'])
        ->middleware('plexus.can:triggerPlexus')
        ->name('plexus.api.schedules.check');
    // Makes a token of the flow's webhook and answers it once: it is kept only as its hash.
    Route::post('api/flows/{slug}/hook-tokens', [HookTokensController::class, 'store'])
        ->middleware('plexus.can:triggerPlexus')
        ->name('plexus.api.flows.hook-tokens.store');
    // Deletes a token of the flow, which shuts out whoever holds it.
    Route::delete('api/flows/{slug}/hook-tokens/{id}', [HookTokensController::class, 'destroy'])
        ->middleware('plexus.can:triggerPlexus')
        ->name('plexus.api.flows.hook-tokens.destroy');
    // Makes a token of an outside agent and answers it once: it is kept only as its hash.
    Route::post('api/agent-tokens', [AgentTokensController::class, 'store'])
        ->middleware('plexus.can:triggerPlexus')
        ->name('plexus.api.agent-tokens.store');
    Route::delete('api/agent-tokens/{id}', [AgentTokensController::class, 'destroy'])
        ->middleware('plexus.can:triggerPlexus')
        ->name('plexus.api.agent-tokens.destroy');

    Route::get('api/versions/{id}', [VersionsController::class, 'show'])->name('plexus.api.versions.show');
    Route::get('api/versions/{id}/compare/{other}', [VersionsController::class, 'compare'])->name('plexus.api.versions.compare');
    // What a run of this version would meet and what the version takes: asked at the press, by one who may run.
    Route::get('api/versions/{id}/run', [VersionsController::class, 'run'])
        ->middleware('plexus.can:runPlexus')
        ->name('plexus.api.versions.run.show');
    // The one answer that carries a flow whole (every node's instructions, the documents, the cases) has an ability of its own.
    Route::get('api/versions/{id}/export', [VersionsController::class, 'export'])
        ->middleware('plexus.can:exportPlexus')
        ->name('plexus.api.versions.export');
    Route::put('api/versions/{id}/layout', [VersionsController::class, 'layout'])
        ->middleware('plexus.can:changePlexus')
        ->name('plexus.api.versions.layout');
    // Drafts a version again with the documents its sources give now; only one who edits has a draft to make.
    Route::post('api/versions/{id}/documents', [DocumentsController::class, 'store'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.versions.documents');
    // Drafts a version again with the versions of other flows it would call now, for one who edits.
    Route::post('api/versions/{id}/calls', [CallsController::class, 'store'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.versions.calls');
    // Makes a version the one its flow runs: what the host lets run in production has an ability of its own.
    Route::post('api/versions/{id}/activate', [VersionsController::class, 'activate'])
        ->middleware('plexus.can:activatePlexus')
        ->name('plexus.api.versions.activate');
    // What evaluating a version would cost, and why it may not be started: evaluating spends money, so it has an
    // ability of its own, and even its estimate is asked behind it.
    Route::get('api/versions/{id}/evaluation-estimate', [EvaluatingController::class, 'estimate'])
        ->middleware('plexus.can:evaluatePlexus')
        ->name('plexus.api.versions.estimate');
    Route::post('api/versions/{id}/evaluations', [EvaluatingController::class, 'start'])
        ->middleware('plexus.can:evaluatePlexus')
        ->name('plexus.api.versions.evaluate');

    // Checks a graph that is not stored and stores nothing; only one who edits has a graph to check.
    Route::post('api/graphs/check', [GraphsController::class, 'check'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.graphs.check');

    Route::get('api/runs', [RunsController::class, 'index'])->name('plexus.api.runs');
    Route::get('api/runs/{id}', [RunsController::class, 'show'])->name('plexus.api.runs.show');
    // What waits, fifty to a page, soonest limit first; every reader may read it, and its `can` says who may answer.
    Route::get('api/waits', [WaitsController::class, 'index'])->name('plexus.api.waits');
    // A yes may start what the flow does next (send, publish, spend), so answering a wait has an ability of its own that
    // no other stands in for; it is asked before the wait is looked for.
    Route::post('api/waits/{id}/answer', [WaitsController::class, 'answer'])
        ->middleware('plexus.can:approvePlexus')
        ->name('plexus.api.waits.answer');
    // Stopping a waiting run ends what a yes would have started, and it takes the same ability as the answer.
    Route::post('api/runs/{id}/stop', [WaitsController::class, 'stop'])
        ->middleware('plexus.can:approvePlexus')
        ->name('plexus.api.runs.stop');
    // Sends a run that failed or was stopped on. The ability depends on the run, so the controller asks it: a stopped
    // run takes approvePlexus, as its stop did, and any other runPlexus.
    Route::post('api/runs/{id}/go-on', GoOnController::class)->name('plexus.api.runs.go-on');

    // A flow's conversations, fifty to a page by the last turn, and one conversation's turns; every reader may read them.
    Route::get('api/flows/{slug}/threads', [ThreadsController::class, 'index'])->name('plexus.api.flows.threads');
    Route::get('api/threads/{id}', [ThreadsController::class, 'show'])->name('plexus.api.threads.show');

    Route::get('api/evaluations', [EvaluationsController::class, 'index'])->name('plexus.api.evaluations');
    Route::get('api/evaluations/{id}', [EvaluationsController::class, 'show'])->name('plexus.api.evaluations.show');
    Route::get('api/evaluations/{id}/compare/{other}', [EvaluationsController::class, 'compare'])->name('plexus.api.evaluations.compare');
    Route::get('api/evaluations/{id}/results/{result}', [EvaluationsController::class, 'result'])->name('plexus.api.evaluations.result');
    Route::get('api/evaluations/{id}/replay-estimate', [EvaluatingController::class, 'replayEstimate'])
        ->middleware('plexus.can:evaluatePlexus')
        ->name('plexus.api.evaluations.estimate');
    Route::post('api/evaluations/{id}/replay', [EvaluatingController::class, 'replay'])
        ->middleware('plexus.can:evaluatePlexus')
        ->name('plexus.api.evaluations.replay');
    Route::post('api/evaluations/{id}/stop', [EvaluatingController::class, 'stop'])
        ->middleware('plexus.can:evaluatePlexus')
        ->name('plexus.api.evaluations.stop');
    // Setting a judge's flag aside may pass an evaluation and mark its version, so it loosens a release gate: it has an
    // ability of its own, which neither evaluating nor activating stands in for, and even the read of what it would
    // change is asked behind it.
    Route::get('api/evaluations/{id}/results/{result}/overrule', [OverrulingController::class, 'foresee'])
        ->middleware('plexus.can:overrulePlexusJudge')
        ->name('plexus.api.evaluations.overrule.foresee');
    Route::post('api/evaluations/{id}/results/{result}/overrule', [OverrulingController::class, 'overrule'])
        ->middleware('plexus.can:overrulePlexusJudge')
        ->name('plexus.api.evaluations.overrule');
    Route::delete('api/evaluations/{id}/results/{result}/overrule', [OverrulingController::class, 'withdraw'])
        ->middleware('plexus.can:overrulePlexusJudge')
        ->name('plexus.api.evaluations.overrule.withdraw');

    // The library of skills and one skill, read by everyone who may view.
    Route::get('api/skills', [SkillsController::class, 'index'])->name('plexus.api.skills');
    Route::get('api/skills/{name}', [SkillsController::class, 'show'])->name('plexus.api.skills.show');
    // Writes the library's table, and nothing else: no version changes. Only one who edits a graph has a skill to write.
    Route::post('api/skills', [SkillsController::class, 'store'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.skills.store');
    Route::put('api/skills/{name}', [SkillsController::class, 'update'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.skills.update');
    Route::delete('api/skills/{name}', [SkillsController::class, 'destroy'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.skills.destroy');

    // The library of knowledge and one base, read by everyone who may view. The parameters are {name} and {id}: a host
    // may bind {export} and {import} to models.
    Route::get('api/knowledge', [KnowledgeController::class, 'index'])->name('plexus.api.knowledge');
    Route::get('api/knowledge/{name}', [KnowledgeController::class, 'show'])->name('plexus.api.knowledge.show');
    Route::get('api/knowledge/{name}/documents/{id}', [KnowledgeController::class, 'document'])->name('plexus.api.knowledge.documents.show');
    // Write the library's two tables, and nothing else: no version changes. Only one who edits a graph has a base to write.
    Route::post('api/knowledge', [KnowledgeController::class, 'store'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge.store');
    Route::put('api/knowledge/{name}', [KnowledgeController::class, 'update'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge.update');
    Route::delete('api/knowledge/{name}', [KnowledgeController::class, 'destroy'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge.destroy');
    Route::put('api/knowledge/{name}/order', [KnowledgeController::class, 'order'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge.order');
    Route::post('api/knowledge/{name}/documents', [KnowledgeController::class, 'addDocuments'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge.documents.store');
    Route::put('api/knowledge/{name}/documents/{id}', [KnowledgeController::class, 'saveDocument'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge.documents.update');
    Route::delete('api/knowledge/{name}/documents/{id}', [KnowledgeController::class, 'deleteDocument'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge.documents.destroy');
    // A row whose stored name breaks the rule has no address by name: these reach it by its id, and only such a row (a name
    // that keeps the rule is a 409). The parameter is {id}, never {export} or {import}, which a host may bind to models.
    Route::put('api/knowledge-rows/{id}/name', [KnowledgeController::class, 'rename'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge-rows.name');
    Route::delete('api/knowledge-rows/{id}', [KnowledgeController::class, 'destroyById'])
        ->middleware('plexus.can:editPlexus')
        ->name('plexus.api.knowledge-rows.destroy');

    // The Settings page, read by everyone who may view: a provider's key is told by whether it is set, and its last four
    // characters only to one whom configurePlexus allows.
    Route::get('api/settings', [SettingsController::class, 'show'])->name('plexus.api.settings');
    // The settings' changes, fifty to a page, newest first; every reader may read them.
    Route::get('api/settings/changes', [SettingsController::class, 'changes'])->name('plexus.api.settings.changes');
    // Saves the values set here over config/plexus.php, from the stamp the page read; null puts one back to the config's.
    Route::put('api/settings', [SettingsController::class, 'saveValues'])
        ->middleware(['plexus.can:configurePlexus', 'plexus.credits'])
        ->name('plexus.api.settings.update');
    // The catalog's models, each action saved at once, from the stamp the page read. A model's id may hold a slash.
    Route::post('api/settings/models', [SettingsController::class, 'addModel'])
        ->middleware(['plexus.can:configurePlexus', 'plexus.credits'])
        ->name('plexus.api.settings.models.store');
    Route::patch('api/settings/models/{model}', [SettingsController::class, 'changeModel'])
        ->where('model', '.+')
        ->middleware(['plexus.can:configurePlexus', 'plexus.credits'])
        ->name('plexus.api.settings.models.update');
    Route::delete('api/settings/models/{model}', [SettingsController::class, 'removeModel'])
        ->where('model', '.+')
        ->middleware(['plexus.can:configurePlexus', 'plexus.credits'])
        ->name('plexus.api.settings.models.destroy');

    // Every registered tool with its limits, read by everyone who may view, and the save of one tool's.
    Route::get('api/tools', [ToolsController::class, 'index'])->name('plexus.api.tools');
    Route::put('api/tools/{tool}', [ToolsController::class, 'update'])
        ->where('tool', '.+')
        ->middleware(['plexus.can:configurePlexus', 'plexus.credits'])
        ->name('plexus.api.tools.update');

    Route::get('api/{any?}', NotFoundController::class)
        ->where('any', '.*')
        ->name('plexus.api.missing');

    Route::get('{view?}', ShellController::class)
        ->where('view', '.*')
        ->name('plexus.shell');
});
