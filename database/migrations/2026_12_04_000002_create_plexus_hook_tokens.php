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
        // The tokens a caller starts a flow's run with at the public webhook address; only a hash of each is kept.
        Schema::create('plexus_hook_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained('plexus_flows')->cascadeOnDelete();
            // What the token is called, and the caller of the runs it starts ("hook:{name}"). Unique in its flow, and
            // the tokens' writer folds case before the index is asked, since SQLite's and PostgreSQL's index does not.
            $table->string('name', 64);
            // The SHA-256 of the token, in hex: the token itself is shown once and kept nowhere. The index is what a
            // caller's token is found by.
            $table->char('token_hash', 64)->unique();
            // The last four characters of the token, so a list can tell one token from another.
            $table->char('last_four', 4);
            // Whoever made the token.
            $table->string('author')->nullable();
            // Both timestamps are nullable: on MariaDB before 10.10 a first timestamp column that is not null is given
            // ON UPDATE CURRENT_TIMESTAMP by the server, and a write of last_used_at would then move created_at.
            $table->timestamp('created_at')->nullable();
            // When a call last came in with the token (at most once a minute); null while it has not been used.
            $table->timestamp('last_used_at')->nullable();

            // Also the index a flow's tokens are read by.
            $table->unique(['flow_id', 'name'], 'plexus_hook_tokens_flow_name_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_hook_tokens');
    }
};
