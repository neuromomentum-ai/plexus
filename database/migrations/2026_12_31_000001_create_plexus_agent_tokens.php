<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The columns of plexus_agent_tokens that are unique. */
    private const UNIQUE = ['name', 'token_hash'];

    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Each part is asked first: MariaDB, MySQL and SQLite commit a schema change at once, and on PostgreSQL the
        // record is written after the migration's transaction. So a start killed in between leaves the table there,
        // unrecorded, maybe without a unique index, and the next start runs this again and adds what is missing.
        if (! Schema::hasTable('plexus_agent_tokens')) {
            // The tokens an outside agent shows to call the flows offered as tools; only a hash of each is kept.
            Schema::create('plexus_agent_tokens', function (Blueprint $table) {
                $table->id();
                // What the token is called, and the caller of the runs it starts ("agent:{name}"). The tokens' writer
                // folds case before the index is asked, since SQLite's and PostgreSQL's index does not.
                $table->string('name', 64);
                // The SHA-256 of the token, in hex.
                $table->char('token_hash', 64);
                $table->char('last_four', 4);
                // The ids of the flows it may call; null for every flow that is offered.
                $table->json('flows')->nullable();
                $table->string('author', 191)->nullable();
                // Nullable for the reason plexus_hook_tokens' are.
                $table->timestamp('created_at')->nullable();
                $table->timestamp('last_used_at')->nullable();
            });
        }

        foreach (self::UNIQUE as $column) {
            if (! Schema::hasIndex('plexus_agent_tokens', [$column], 'unique')) {
                Schema::table('plexus_agent_tokens', fn (Blueprint $table) => $table->unique($column));
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_agent_tokens');
    }
};
