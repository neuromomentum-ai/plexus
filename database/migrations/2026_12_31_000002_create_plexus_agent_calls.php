<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The foreign keys of plexus_agent_calls: the table each column names, and what its row's delete does here. */
    private const KEYS = ['token_id' => ['plexus_agent_tokens', 'set null'], 'run_id' => ['plexus_runs', 'cascade']];

    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Each part is asked first, as in the tokens' migration before this one.
        if (! Schema::hasTable('plexus_agent_calls')) {
            // Which token started which run.
            Schema::create('plexus_agent_calls', function (Blueprint $table) {
                $table->id();
                // Null once the token is deleted: a token made again under its name is another, with no run of this
                // one.
                $table->foreignId('token_id')->nullable();
                $table->foreignId('run_id');
                $table->timestamp('created_at')->nullable();

                $this->addKeys($table, self::KEYS);
                $table->unique('run_id');
                // The calls of the last day are counted by it.
                $table->index('created_at');
            });

            return;
        }

        $there = array_column(Schema::getForeignKeys('plexus_agent_calls'), 'columns');
        $missing = fn (string $column) => ! in_array([$column], $there, true);
        $keys = array_filter(self::KEYS, $missing, ARRAY_FILTER_USE_KEY);
        if ($keys !== []) {
            Schema::table('plexus_agent_calls', fn (Blueprint $table) => $this->addKeys($table, $keys));
        }
        if (! Schema::hasIndex('plexus_agent_calls', ['run_id'], 'unique')) {
            Schema::table('plexus_agent_calls', fn (Blueprint $table) => $table->unique('run_id'));
        }
        if (! Schema::hasIndex('plexus_agent_calls', ['created_at'])) {
            Schema::table('plexus_agent_calls', fn (Blueprint $table) => $table->index('created_at'));
        }
    }

    /** @param  array<string, array{string, string}>  $keys */
    private function addKeys(Blueprint $table, array $keys): void
    {
        foreach ($keys as $column => [$named, $onDelete]) {
            $table->foreign($column)->references('id')->on($named)->onDelete($onDelete);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_agent_calls');
    }
};
