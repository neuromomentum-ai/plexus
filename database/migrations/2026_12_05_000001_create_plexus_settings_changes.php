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
        // Every change of a flow's settings: what they were, what they became, who changed them and how. A row is
        // written in the same transaction as the settings it records, and goes with its flow.
        Schema::create('plexus_settings_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('flow_id')->constrained('plexus_flows')->cascadeOnDelete();
            // Who made the change: the dashboard's actor, cut to 191 characters; null from the console and from code.
            $table->string('actor', 191)->nullable();
            // How it was made: dashboard, console or code.
            $table->string('via', 16);
            // The settings before, null for a flow just made, and after.
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            // Nullable: on MariaDB before 10.10 a first timestamp column that is not null is given ON UPDATE
            // CURRENT_TIMESTAMP by the server. A row is never updated, and the model always writes it.
            $table->timestamp('created_at')->nullable();

            // A flow's changes are read newest first, by id.
            $table->index(['flow_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_settings_changes');
    }
};
