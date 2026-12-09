<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        Schema::create('plexus_flows', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->unsignedBigInteger('active_version_id')->nullable();
            // Operations, not behaviour: in no hash, and a change makes no version. The model writes `{}` for a new flow.
            $table->json('settings')->nullable();
            // The flow's case set, normalised, and its hash. Evaluation data: in no version's hash.
            $table->json('cases')->nullable();
            $table->char('cases_hash', 64)->nullable();
            $table->timestamps();
        });

        Schema::create('plexus_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained('plexus_flows')->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->json('graph');
            $table->json('layout');
            $table->json('knowledge');
            $table->json('host');
            $table->char('hash', 64);
            $table->string('state', 16)->default('draft');
            $table->text('note')->nullable();
            $table->string('author')->nullable();
            $table->json('evaluation')->nullable();
            $table->timestamp('passed_at')->nullable();
            $table->timestamps();

            $table->unique(['flow_id', 'number']);
            $table->unique(['flow_id', 'hash']);
        });

        Schema::create('plexus_threads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('flow_id')->constrained('plexus_flows')->cascadeOnDelete();
            $table->string('thread_key')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['flow_id', 'thread_key']);
        });

        Schema::create('plexus_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained('plexus_flows')->cascadeOnDelete();
            $table->foreignId('version_id')->constrained('plexus_versions')->cascadeOnDelete();
            $table->foreignUuid('thread_id')->nullable()->constrained('plexus_threads')->nullOnDelete();
            $table->string('triggered_by');
            // Whoever the host counts by (an address, a user id) and the sort of run a limit may single out.
            $table->string('caller', 191)->nullable();
            $table->string('tag', 64)->nullable();
            $table->string('status', 16)->default('running');
            $table->json('input');
            $table->json('output')->nullable();
            $table->longText('error')->nullable();
            // provider, structure, node or limit; a refused run is never stored, so it has no row.
            // null for a run that did not fail.
            $table->string('failure', 16)->nullable();
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            // When plexus:digest mailed this run; null while it waits. Set only after its mail was sent.
            $table->timestamp('digested_at')->nullable();

            // A foreign key makes no index on PostgreSQL or SQLite: each one read by is indexed here.
            $table->index(['flow_id', 'started_at']);
            $table->index(['flow_id', 'caller', 'started_at']);
            $table->index('version_id');
            $table->index('thread_id');
            $table->index('digested_at');
        });

        Schema::create('plexus_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('thread_id')->constrained('plexus_threads')->cascadeOnDelete();
            $table->foreignId('run_id')->nullable()->constrained('plexus_runs')->nullOnDelete();
            $table->string('role', 16);
            $table->longText('text');
            $table->json('tool_calls')->nullable();
            $table->timestamps();

            $table->index(['thread_id', 'id']);
            $table->index('run_id');
        });

        Schema::create('plexus_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('run_id')->constrained('plexus_runs')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('node_id');
            $table->string('type');
            $table->string('port')->nullable();
            $table->json('input')->nullable();
            $table->json('output')->nullable();
            $table->longText('error')->nullable();
            $table->string('failure', 16)->nullable();
            $table->string('provider')->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();

            $table->unique(['run_id', 'sequence']);
        });

        Schema::create('plexus_evaluations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained('plexus_flows')->cascadeOnDelete();
            $table->foreignId('version_id')->constrained('plexus_versions')->cascadeOnDelete();
            // What was played, by content: a pass speaks of exactly this version and this case set.
            $table->char('version_hash', 64);
            $table->char('cases_hash', 64);
            // running, passed, failed or error; one left running after its process died is closed by plexus:prune.
            $table->string('status', 16)->default('running');
            $table->unsignedInteger('runs');
            $table->json('gate')->nullable();
            $table->json('compared')->nullable();
            $table->decimal('cost_usd', 12, 6)->default(0);
            // True when a call of the evaluation (a run's step or the judge) had no price: cost_usd is then too low.
            $table->boolean('cost_partial')->default(false);
            // True for an evaluation carried in a flow file: it was played elsewhere, and its results hold no outputs.
            $table->boolean('imported')->default(false);
            $table->timestamp('started_at');
            // When a replay last claimed it back to running: plexus:prune counts its quiet from here, not from its start.
            $table->timestamp('resumed_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['flow_id', 'started_at']);
            $table->index('version_id');
        });

        Schema::create('plexus_evaluation_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('evaluation_id')->constrained('plexus_evaluations')->cascadeOnDelete();
            $table->string('case_id');
            $table->string('group');
            $table->unsignedInteger('run_index');
            // pass, warn, fail or error.
            $table->string('result', 8);
            $table->text('why')->nullable();
            $table->boolean('fixed')->default(false);
            // Whether the case's own checks passed, apart from the judge: an overrule needs it to tell a judge's flag
            // from a failure of the checks. False for a result that errored before any check.
            $table->boolean('checks_passed')->default(false);
            $table->json('output')->nullable();
            // The judge's verdict, quote and why, with the call's tokens and cost; null when no judge was asked.
            $table->json('judge')->nullable();
            $table->foreignId('plexus_run_id')->nullable()->constrained('plexus_runs')->nullOnDelete();
            $table->timestamp('overruled_at')->nullable();
            $table->string('overruled_by')->nullable();
            $table->text('overrule_note')->nullable();
            // created_at is when the result was known: plexus:prune reads an evaluation's last sign of life from it.
            $table->timestamps();

            // Named: the generated name is 64 characters, MySQL's limit exactly, over PostgreSQL's 63 and over both
            // with any table prefix.
            $table->unique(['evaluation_id', 'case_id', 'run_index'], 'plexus_evaluation_results_case_run_unique');
            $table->index('plexus_run_id');
        });
    }

    public function down(): void
    {
        foreach (['evaluation_results', 'evaluations', 'steps', 'messages', 'runs', 'threads', 'versions', 'flows'] as $table) {
            Schema::dropIfExists('plexus_'.$table);
        }
    }
};
