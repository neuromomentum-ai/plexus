<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The foreign keys of plexus_tool_calls: the table each column names. A call goes with its run and its step. */
    private const KEYS = ['run_id' => 'plexus_runs', 'step_id' => 'plexus_steps'];

    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Each part is asked first, as in the limits' migration before this one.
        if (! Schema::hasTable('plexus_tool_calls')) {
            // Each call of a tool a run made or was refused, as it happened.
            Schema::create('plexus_tool_calls', function (Blueprint $table) {
                $table->id();
                $table->foreignId('run_id');
                $table->foreignId('step_id');
                // Compared by its bytes, as plexus_tool_limits.tool.
                $tool = $table->string('tool', 255);
                if (in_array(DB::connection($this->getConnection())->getDriverName(), ['mysql', 'mariadb'], true)) {
                    $tool->collation('utf8mb4_bin');
                }
                // From 1 in the step.
                $table->unsignedInteger('position');
                // Null for a tool step's call, whose step holds both.
                $table->json('arguments')->nullable();
                $table->text('result')->nullable();
                $table->boolean('failed')->default(false);
                // Why the tool was not called: limit or evaluation; null where it was.
                $table->string('refused', 20)->nullable();
                $table->decimal('call_usd', 12, 6)->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->timestamp('created_at')->nullable();

                $this->addKeys($table, self::KEYS);
                // The calls of a tool are counted by run.
                $table->index(['run_id', 'tool']);
                // A step's delete looks for its calls: a foreign key makes no index on PostgreSQL or SQLite.
                $table->index('step_id');
            });

            return;
        }

        $there = array_column(Schema::getForeignKeys('plexus_tool_calls'), 'columns');
        $missing = fn (string $column) => ! in_array([$column], $there, true);
        $keys = array_filter(self::KEYS, $missing, ARRAY_FILTER_USE_KEY);
        if ($keys !== []) {
            Schema::table('plexus_tool_calls', fn (Blueprint $table) => $this->addKeys($table, $keys));
        }
        foreach ([['run_id', 'tool'], ['step_id']] as $columns) {
            if (! Schema::hasIndex('plexus_tool_calls', $columns)) {
                Schema::table('plexus_tool_calls', fn (Blueprint $table) => $table->index($columns));
            }
        }
    }

    /** @param  array<string, string>  $keys */
    private function addKeys(Blueprint $table, array $keys): void
    {
        foreach ($keys as $column => $named) {
            $table->foreign($column)->references('id')->on($named)->cascadeOnDelete();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_tool_calls');
    }
};
