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
        // The skills of the library written in the dashboard; those of SKILL.md directories are read from the files.
        Schema::create('plexus_skills', function (Blueprint $table) {
            $table->id();
            $table->string('name', 64)->unique();
            $table->text('description');
            $table->longText('instructions');
            // The names of the registered tools the skill brings, a list, possibly empty.
            $table->json('tools');
            // Whoever saved the skill last.
            $table->string('author')->nullable();
            $table->timestamps();
        });

        Schema::table('plexus_versions', function (Blueprint $table) {
            // The version's own copy of each skill its agents name, {description, instructions, tools} under its name;
            // null when it holds none.
            $table->json('skills')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('plexus_versions', function (Blueprint $table) {
            $table->dropColumn('skills');
        });

        Schema::dropIfExists('plexus_skills');
    }
};
