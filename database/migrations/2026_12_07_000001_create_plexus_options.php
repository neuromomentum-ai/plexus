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
        // The values set in the dashboard over config/plexus.php, one row a key. A value is never null: a key with no
        // row is the config's.
        Schema::create('plexus_options', function (Blueprint $table) {
            $table->id();
            // The key under config('plexus'), as max_steps or digest.to.
            $table->string('key', 64)->unique();
            $table->json('value');
            // Who set it: the dashboard's actor, cut to 191 characters; null from the console and from code.
            $table->string('actor', 191)->nullable();
            // How it was set: dashboard, console or code.
            $table->string('via', 16);
            // Nullable: on MariaDB before 10.10 a first timestamp column that is not null is given ON UPDATE
            // CURRENT_TIMESTAMP by the server. The model always writes it.
            $table->timestamp('updated_at')->nullable();
        });

        // The models set in the dashboard: one added to the catalog Plexus brings, repriced, turned off or made the
        // default, one row a model's id.
        Schema::create('plexus_catalog_models', function (Blueprint $table) {
            $table->id();
            $table->string('model', 191)->unique();
            $table->string('provider', 64)->nullable();
            // The prices set here; null when none is set.
            $table->json('prices')->nullable();
            $table->boolean('added')->default(false);
            $table->boolean('off')->default(false);
            $table->boolean('is_default')->default(false);
            $table->string('actor', 191)->nullable();
            $table->string('via', 16);
            // Nullable, as plexus_options.updated_at.
            $table->timestamp('updated_at')->nullable();
        });

        // Every change of a value or a model set here: what it names, what it was and became, who made it and how. It
        // names a key or a model's id, so it refers to no row.
        Schema::create('plexus_option_changes', function (Blueprint $table) {
            // The changes are read newest first, by the primary key.
            $table->id();
            $table->string('subject', 255);
            // The value or the model before and after; null where there was none.
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('actor', 191)->nullable();
            $table->string('via', 16);
            // Nullable: on MariaDB before 10.10 a first timestamp column that is not null is given ON UPDATE
            // CURRENT_TIMESTAMP by the server. A row is never updated, and the model always writes it.
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_option_changes');
        Schema::dropIfExists('plexus_catalog_models');
        Schema::dropIfExists('plexus_options');
    }
};
