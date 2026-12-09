<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Exceptions\KnowledgeRefused;
use NeuroMomentum\Plexus\Http\Controllers\SkillsController;
use NeuroMomentum\Plexus\Knowledge\KnowledgeLibrary;
use NeuroMomentum\Plexus\Models\KnowledgeDocument;
use NeuroMomentum\Plexus\Models\Skill;
use NeuroMomentum\Plexus\Tests\Support\TwoSessions;
use NeuroMomentum\Plexus\Tests\Support\WithoutSkillsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/**
 * A library write against another process that holds the row, commits a change of it and lets go while the write
 * waits. Without RefreshDatabase, whose transaction nothing else could see into: the rows are committed, and the schema
 * is migrated afresh and emptied after.
 *
 * The mutations these tests name are caught on a server where a read after the wait sees the latest committed row, as
 * MariaDB 11.4 and MySQL 8.4 do. On MariaDB with `innodb_snapshot_isolation=ON` (its default from 11.6) the unlocked
 * write fails with "Record has changed since last read", Laravel retries it, and the retry reads afresh: the stale
 * stamp would be seen there.
 */
class LibrarySessionsTest extends TestCase
{
    use TwoSessions;
    use WithoutSkillsMigration;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->twoSessionsOnly();
        $this->artisan('migrate:fresh');
    }

    protected function tearDown(): void
    {
        DB::purge('plexus_other');
        $connection = DB::connection(config('plexus.connection'));
        // A test skipped on SQLite migrated nothing.
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            $connection->table('plexus_flows')->update(['active_version_id' => null]);
            foreach (self::PLEXUS_TABLES as $table) {
                $connection->table($table)->delete();
            }
        }

        TestCase::tearDown();
    }

    // Fails without the lock of SkillsController::locked (its lockForUpdate): the first read is a plain one, sees the
    // time the page read, the check passes, and the update waits and then writes over the other's save: 200, not 409.
    public function test_a_save_of_a_skill_that_waited_for_its_row_is_refused_as_stale_when_another_saved_it_meanwhile(): void
    {
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('editPlexus', fn (?Authenticatable $user) => true);
        Skill::create(['name' => 'draft-message', 'description' => 'Drafts a message.', 'instructions' => 'Write it short.', 'tools' => []]);
        $savedAt = $this->getJson('/plexus/api/skills/draft-message')->json('skill.saved_at');
        $this->assertIsString($savedAt);
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([['select id from plexus_skills where name = ? for update', ['draft-message']]]),
            json_encode([['update plexus_skills set instructions = ?, updated_at = ? where name = ?', ['Theirs.', now()->addSeconds(5)->format('Y-m-d H:i:s'), 'draft-message']]]),
        );
        try {
            $this->assertSame('held 1', $first, 'The other process: '.$this->processErrors($pipes));

            $started = microtime(true);
            $response = $this->putJson('/plexus/api/skills/draft-message', [
                'description' => 'Drafts a message.', 'instructions' => 'Mine.', 'tools' => [], 'saved_at' => $savedAt,
            ]);
            $elapsed = microtime(true) - $started;
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the skill\'s row: '.$errors);
        $response->assertStatus(409);
        $this->assertSame(['message' => SkillsController::STALE], $response->json(), $errors);
        $this->assertSame('Theirs.', Skill::where('name', 'draft-message')->value('instructions'), 'The instructions are the other\'s, committed while the save waited.');
    }

    // Fails without the document's lock in KnowledgeLibrary::lockedDocument (the lockForUpdate of its second read): the
    // save waits at the base, then reads the document from the snapshot a plain read fixed before the wait, matches the
    // stamp the page read, and writes over the other's text: no refusal.
    public function test_a_save_of_a_document_that_waited_for_its_base_is_refused_as_stale_when_another_saved_it_meanwhile(): void
    {
        $library = app(KnowledgeLibrary::class);
        $base = $library->createBase('handbook', null, null);
        $library->addDocuments('handbook', [['name' => 'a.txt', 'text' => 'One.']], null);
        $document = DB::table('plexus_knowledge_documents')->where('base_id', $base->getKey())->first();
        $stamp = KnowledgeLibrary::stamp(KnowledgeDocument::query()->findOrFail($document->id));
        [$process, $pipes, $first] = $this->startProcess(
            'another-write.php', '2',
            json_encode([
                ['select id from plexus_knowledge_bases where id = ? for update', [$base->getKey()]],
                ['select id from plexus_knowledge_documents where id = ? for update', [$document->id]],
            ]),
            json_encode([['update plexus_knowledge_documents set text = ?, bytes = ?, updated_at = ? where id = ?', ['Theirs.', 7, now()->addSeconds(5)->format('Y-m-d H:i:s'), $document->id]]]),
        );
        try {
            $this->assertSame('held 1 1', $first, 'The other process: '.$this->processErrors($pipes));

            $refused = null;
            $started = microtime(true);
            try {
                (new KnowledgeLibrary)->saveDocument($document->id, 'a.txt', 'Mine.', $stamp, null, 'handbook');
            } catch (KnowledgeRefused $e) {
                $refused = $e;
            }
            $elapsed = microtime(true) - $started;
            $errors = $this->processErrors($pipes);
        } finally {
            $this->endProcess($process, $pipes);
        }

        $this->assertGreaterThanOrEqual(1.5, $elapsed, 'The save did not wait for the base\'s row: '.$errors);
        $this->assertNotNull($refused, 'The save of the document was not refused. '.$errors);
        $this->assertSame(['stale', KnowledgeLibrary::STALE_DOCUMENT], [$refused->reason, $refused->getMessage()], $errors);
        $this->assertSame('Theirs.', DB::table('plexus_knowledge_documents')->where('id', $document->id)->value('text'), 'The text is the other\'s, committed while the save waited.');
    }
}
