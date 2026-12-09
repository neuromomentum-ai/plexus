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
        // Every change of a flow's cases: the sets before and after with their hashes, who changed them and how. A row is
        // written in the same transaction as the cases it records, and goes with its flow.
        Schema::create('plexus_case_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained('plexus_flows')->cascadeOnDelete();
            // Who made the change: the dashboard's actor, cut to 191 characters; null from the console and from code.
            $table->string('actor', 191)->nullable();
            // How it was made: dashboard, console or code.
            $table->string('via', 16);
            // The sets as stored, before (null for none) and after (null when cleared), as JSON. A set can be large, and a
            // json column on MariaDB is longtext anyway: the model decodes it.
            $table->longText('before')->nullable();
            $table->longText('after')->nullable();
            // Their hashes, as the flow keeps them; null where there was no set.
            $table->string('hash_before', 64)->nullable();
            $table->string('hash_after', 64)->nullable();
            // Nullable: on MariaDB before 10.10 a first timestamp column that is not null is given ON UPDATE
            // CURRENT_TIMESTAMP by the server. A row is never updated, and the model always writes it.
            $table->timestamp('created_at')->nullable();

            // A flow's changes are read newest first, by id.
            $table->index(['flow_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_case_changes');
    }
};
