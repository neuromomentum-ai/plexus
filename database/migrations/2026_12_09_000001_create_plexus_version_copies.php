<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\VersionCopies;

return new class extends Migration
{
    /** Each chunk of the fill is its own transaction, so a long fill holds no lock on every version at once. */
    public $withinTransaction = false;

    public function getConnection(): ?string
    {
        return config('plexus.connection');
    }

    public function up(): void
    {
        // Asked first: MariaDB and MySQL do not roll a CREATE TABLE back, so a start killed during the fill leaves the
        // table there, unrecorded, and the next start runs this again over it. A start killed between the table and its
        // indexes or its foreign key leaves the table without them, and this migration then fills it as it is. Nothing
        // adds them afterwards: drop the table, remove this migration's row from the migrations table and migrate again.
        if (! Schema::hasTable('plexus_version_copies')) {
            // One row for each copy a version holds of a skill or of a base of the library, by name: what the library's
            // pages read to say which versions hold a skill or a base. Written with the version, never changed.
            Schema::create('plexus_version_copies', function (Blueprint $table) {
                $table->id();
                // The version that holds the copy; its rows go with it.
                $table->foreignId('version_id')->constrained('plexus_versions')->cascadeOnDelete();
                // skill or knowledge.
                $table->string('kind', 16);
                // The skill's or the base's name, as the version holds it.
                $table->string('name', 255);
                // What the copy is compared by with the library's; null for a copy that is not of a shape to compare.
                $table->char('digest', 64)->nullable();

                // The versions that hold a name of a kind.
                $table->index(['kind', 'name', 'version_id']);
                // A version's rows, written again by a fill; a foreign key makes no index on PostgreSQL or SQLite.
                $table->index('version_id');
            });
        }

        $this->fill();
    }

    public function down(): void
    {
        Schema::dropIfExists('plexus_version_copies');
    }

    /**
     * The rows of every version there, 25 versions at a time by id, each chunk in its own transaction: its rows deleted,
     * then written again from its JSON as stored, 200 to an insert. Run again, it writes the same rows, and it completes
     * a fill that was stopped. The query builder alone, never the model, which may one day read what this table lacks.
     */
    private function fill(): void
    {
        $db = Schema::getConnection();

        $db->table('plexus_versions')
            ->select(['id', 'skills', 'knowledge'])
            ->chunkById(25, function ($versions) use ($db) {
                // A start runs the migrations before it serves: a chunk that cannot be written is reported and passed
                // over, and `plexus:copies` writes it again, so a row the fill cannot write never keeps a host from starting.
                try {
                    $db->transaction(function () use ($db, $versions) {
                        $rows = [];
                        foreach ($versions as $version) {
                            $skills = is_string($version->skills) ? $version->skills : null;
                            $knowledge = is_string($version->knowledge) ? $version->knowledge : null;
                            array_push($rows, ...VersionCopies::rowsOf((int) $version->id, $skills, $knowledge));
                        }

                        $db->table('plexus_version_copies')->whereIn('version_id', $versions->pluck('id')->all())->delete();
                        foreach (array_chunk($rows, 200) as $batch) {
                            $db->table('plexus_version_copies')->insert($batch);
                        }
                    });
                } catch (Throwable $error) {
                    report($error);
                }
            });
    }
};
