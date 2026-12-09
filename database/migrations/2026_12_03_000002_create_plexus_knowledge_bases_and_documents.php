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
        // The knowledge bases of the library written in the dashboard; a version holds its own copy of each it uses.
        Schema::create('plexus_knowledge_bases', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            // One line for people; it is never sent to a model.
            $table->string('description', 255)->nullable();
            // Whoever saved the base last.
            $table->string('author')->nullable();
            $table->timestamps();
        });

        Schema::create('plexus_knowledge_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('base_id')->constrained('plexus_knowledge_bases')->cascadeOnDelete();
            // The order a model reads the documents in.
            $table->unsignedInteger('position');
            // Not unique: a collation that ignores case would refuse "A.txt" beside "a.txt", which are two names. The
            // library keeps a name unique in its base, by bytes, under a lock of the base's row.
            $table->string('name', 255);
            $table->longText('text');
            // The length of the text as stored, so no list measures a text and no SQL function of length is called.
            $table->unsignedInteger('bytes');
            $table->string('author')->nullable();
            $table->timestamps();

            $table->index(['base_id', 'position'], 'plexus_knowledge_documents_place_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_knowledge_documents');
        Schema::dropIfExists('plexus_knowledge_bases');
    }
};
