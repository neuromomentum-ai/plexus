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
        // What a thread holds besides its runs: a turn the fences refused, and what the host adds of its own. An entry
        // is never sent to a model by the package, and goes with its thread.
        Schema::create('plexus_thread_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('thread_id')->constrained('plexus_threads')->cascadeOnDelete();
            // `refused` for a refused turn; a host's own kind otherwise (`run` is the package's too).
            $table->string('kind', 32);
            // What was asked and what was answered, either null when there is none.
            $table->longText('asked')->nullable();
            $table->longText('answered')->nullable();
            // An object, null when there is none.
            $table->json('data')->nullable();
            // The thread's newest run when the entry was written, null before its first: a thread's turns are ordered
            // by it, with no clock. No foreign key, so a pruned run leaves it as it was.
            $table->unsignedBigInteger('after_run_id')->nullable();
            // Nullable: on MariaDB before 10.10 a first timestamp column that is not null is given ON UPDATE
            // CURRENT_TIMESTAMP by the server. A row is never updated, and the model always writes it.
            $table->timestamp('created_at')->nullable();

            // A thread's entries are read in order, by id.
            $table->index(['thread_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_thread_entries');
    }
};
