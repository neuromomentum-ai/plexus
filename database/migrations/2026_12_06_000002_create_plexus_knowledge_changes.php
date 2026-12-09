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
        // Every delete of the library of knowledge: what was deleted, who deleted it and how. A row is written in the same
        // transaction as the delete it records. It has no foreign key: the base or the document it names is gone.
        Schema::create('plexus_knowledge_changes', function (Blueprint $table) {
            $table->id();
            // The base's name: the base deleted, or the one the document was deleted from.
            $table->string('base', 64);
            // The document's name; null when the base was deleted.
            $table->string('document', 255)->nullable();
            // What was done: delete_base or delete_document.
            $table->string('action', 16);
            // Who did it: the dashboard's actor, cut to 191 characters; null from the console and from code.
            $table->string('actor', 191)->nullable();
            // How it was done: dashboard, console or code.
            $table->string('via', 16);
            // Nullable: on MariaDB before 10.10 a first timestamp column that is not null is given ON UPDATE
            // CURRENT_TIMESTAMP by the server. A row is never updated, and the model always writes it.
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_knowledge_changes');
    }
};
