<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Tests\Support\RecordedLock;
use NeuroMomentum\Plexus\Tests\Support\WithoutOptionsMigration;
use NeuroMomentum\Plexus\Tests\TestCase;

/** The Settings page's saves, behind configurePlexus: each from the stamp the page read, each with a change row. */
class SettingsWritingEndpointTest extends TestCase
{
    use RefreshDatabase;
    use WithoutOptionsMigration;

    private const STALE = 'These settings were saved after you opened them: read them again.';

    private const UNMIGRATED = "Run php artisan migrate: the settings' tables are missing.";

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app['env'] = 'testing';
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        Gate::define('configurePlexus', fn (?Authenticatable $user) => true);
        $this->app->make(Plexus::class)->actor(fn () => 'ada@example.com');
        // A small catalog to bring, so what a write changes is read whole.
        $this->app->scoped(ModelCatalog::class, fn () => new ModelCatalog([
            ['model' => 'claude-a', 'provider' => 'anthropic', 'input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25],
        ]));
        config(['plexus.max_steps' => 50, 'plexus.digest.to' => null, 'plexus.prices' => []]);
    }

    private function stamp(): string
    {
        return $this->getJson('/plexus/api/settings')->assertOk()->json('stamp');
    }

    private function saveValues(array $values, ?string $stamp = null): TestResponse
    {
        return $this->putJson('/plexus/api/settings', ['stamp' => $stamp ?? $this->stamp(), 'values' => $values]);
    }

    /** @return array<string, mixed> the values stored, by key */
    private function stored(): array
    {
        return Option::query()->orderBy('key')->get()->mapWithKeys(fn (Option $row) => [$row->key => $row->value])->all();
    }

    /** @return list<array{subject: string, before: mixed, after: mixed, actor: ?string, via: string}> */
    private function changes(): array
    {
        return OptionChange::query()->orderBy('id')->get()
            ->map(fn (OptionChange $change) => $change->only(['subject', 'before', 'after', 'actor', 'via']))->all();
    }

    // Fails without: ($row ?? new Option(['key' => $key]))->fill([...])->save(); (SettingsWriting::saveValues)
    public function test_a_save_stores_each_value_and_answers_the_new_stamp()
    {
        $stamp = $this->stamp();

        $answer = $this->saveValues(['max_steps' => 7, 'digest.to' => ' a@example.com,b@example.com '], $stamp)->assertOk();

        $this->assertTrue($answer->json('saved'));
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $answer->json('stamp'));
        $this->assertNotSame($stamp, $answer->json('stamp'));
        $this->assertSame($answer->json('stamp'), $this->stamp());
        $this->assertSame(['digest.to' => 'a@example.com, b@example.com', 'max_steps' => 7], $this->stored());
        $this->assertSame(['ada@example.com', 'dashboard'], [Option::firstWhere('key', 'max_steps')->actor, Option::firstWhere('key', 'max_steps')->via]);
        $this->assertSame(['value' => 7, 'config' => 50, 'from' => 'here'], array_intersect_key($this->getJson('/plexus/api/settings')->json('values.max_steps'), array_flip(['value', 'config', 'from'])));
    }

    // Fails without: OptionChange::query()->create([...]) (SettingsWriting::recorded)
    public function test_each_value_changed_is_one_change_row_with_who_and_how_and_one_left_as_it_was_none()
    {
        Option::create(['key' => 'retention_days', 'value' => 30, 'via' => 'code']);

        $this->saveValues(['max_steps' => 7, 'digest.to' => 'a@example.com', 'retention_days' => 30])->assertOk();

        $this->assertSame([
            ['subject' => 'The most steps a run may take', 'before' => null, 'after' => 7, 'actor' => 'ada@example.com', 'via' => 'dashboard'],
            ['subject' => 'The weekly digest goes to', 'before' => null, 'after' => 'a@example.com', 'actor' => 'ada@example.com', 'via' => 'dashboard'],
        ], $this->changes());
    }

    // Fails without: $row->delete(); (SettingsWriting::saveValues)
    public function test_null_removes_the_value_set_here_and_the_configs_is_read_again()
    {
        Option::create(['key' => 'max_steps', 'value' => 7, 'via' => 'code']);

        $this->saveValues(['max_steps' => null])->assertOk();

        $this->assertSame([], $this->stored());
        $this->assertSame([['subject' => 'The most steps a run may take', 'before' => 7, 'after' => null, 'actor' => 'ada@example.com', 'via' => 'dashboard']], $this->changes());
        $this->assertSame('config', $this->getJson('/plexus/api/settings')->json('values.max_steps.from'));
    }

    // Fails without: if (! hash_equals((new Options)->stamp(locked: true), $stamp)) { return [409, ...]; } (SettingsWriting::write)
    public function test_a_save_from_a_stamp_read_before_another_save_is_refused_and_writes_nothing()
    {
        $stamp = $this->stamp();
        $this->saveValues(['max_steps' => 8])->assertOk();
        $before = [$this->stored(), $this->changes()];

        $this->saveValues(['max_steps' => 7, 'retention_days' => 10], $stamp)->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($before, [$this->stored(), $this->changes()]);
    }

    // Fails without: $read(OptionChange::query()->orderByDesc('id')->limit(1))->value('id'), (Options::stamp)
    public function test_a_value_set_back_to_what_it_was_within_one_second_still_moves_the_stamp()
    {
        Carbon::setTestNow('2026-12-07 10:00:00');
        $first = $this->saveValues(['max_steps' => 7])->assertOk()->json('stamp');
        $second = $this->saveValues(['max_steps' => 8], $first)->assertOk()->json('stamp');
        $third = $this->saveValues(['max_steps' => 7], $second)->assertOk()->json('stamp');

        $this->assertNotSame($first, $third);
        $this->saveValues(['max_steps' => 9], $first)->assertStatus(409);
        $this->assertSame(['max_steps' => 7], $this->stored());
    }

    // Fails without: app()->forgetInstance(Options::class); (SettingsWriting::write)
    public function test_the_values_read_after_a_save_in_the_same_process_are_the_new_ones()
    {
        $this->assertSame(50, $this->app->make(Options::class)->get('max_steps'));
        $this->assertSame(['claude-a'], $this->app->make(ModelCatalog::class)->choosable());

        $this->saveValues(['max_steps' => 7])->assertOk();

        $this->assertSame(7, $this->app->make(Options::class)->get('max_steps'));
    }

    // Fails without: if ($value === 0 || $value === 0.0 || (is_string($value) && trim($value) === '')) { $problems[$key] = [self::turnedOff($key)]; ... } (SettingsWriting::valueProblems); and self::subject($key) in turnedOff()
    public function test_an_empty_value_or_zero_is_refused_with_the_sentence_that_a_value_is_changed_never_turned_off()
    {
        Option::create(['key' => 'evaluations.monthly_limit_usd', 'value' => 20, 'via' => 'code']);

        $answer = $this->saveValues(['evaluations.monthly_limit_usd' => 0, 'digest.to' => '  ', 'max_prompt_bytes' => '', 'max_steps' => 7])->assertStatus(422);

        $this->assertSame('The settings have problems.', $answer->json('message'));
        $this->assertSame([
            'evaluations.monthly_limit_usd' => ['Evaluations may spend a month is changed here, never turned off: set a value, or go back to the value in config/plexus.php.'],
            'digest.to' => ['The weekly digest goes to is changed here, never turned off: set a value, or go back to the value in config/plexus.php.'],
            'max_prompt_bytes' => ['The most a model call may send is changed here, never turned off: set a value, or go back to the value in config/plexus.php.'],
        ], $answer->json('problems'));
        $this->assertSame(['evaluations.monthly_limit_usd' => 20], $this->stored());
        $this->assertSame([], $this->changes());
    }

    // Fails without: is_int($value) && $value > 0 (SettingsWriting::valueProblems)
    public function test_a_whole_number_must_be_above_zero()
    {
        $sentence = 'The most steps a run may take must be a whole number above zero.';
        foreach ([2.5, -1, '7', true, [7]] as $value) {
            $this->saveValues(['max_steps' => $value])->assertStatus(422)->assertJsonPath('problems', ['max_steps' => [$sentence]]);
        }
        foreach (['max_prompt_bytes' => 'The most a model call may send, in bytes', 'retention_days' => 'Runs are kept, days', 'abandoned_minutes' => 'A run is abandoned after, minutes'] as $key => $label) {
            $this->saveValues([$key => -3])->assertStatus(422)->assertJsonPath('problems', [$key => ["{$label} must be a whole number above zero."]]);
        }

        $this->assertSame([], $this->stored());
    }

    // Fails without: abs(round($value, 2) - $value) < 1e-9 (SettingsWriting::valueProblems)
    public function test_the_evaluations_ceiling_is_a_number_above_zero_with_at_most_two_decimals()
    {
        $sentence = 'Evaluations may spend a month, USD must be a number above zero, with at most two decimals.';
        foreach ([10.555, -5, '10'] as $value) {
            $this->saveValues(['evaluations.monthly_limit_usd' => $value])->assertStatus(422)->assertJsonPath('problems', ['evaluations.monthly_limit_usd' => [$sentence]]);
        }

        $this->saveValues(['evaluations.monthly_limit_usd' => 10.55])->assertOk();
        $this->assertSame(['evaluations.monthly_limit_usd' => 10.55], $this->stored());
    }

    // Fails without: filter_var($address, FILTER_VALIDATE_EMAIL) !== false (SettingsWriting::valueProblems)
    public function test_the_digest_goes_to_one_or_more_e_mail_addresses_parted_by_commas()
    {
        $sentence = 'The weekly digest goes to must be one or more e-mail addresses, parted by commas.';
        foreach (['ops', 'ops@example.com,,dev@example.com', 'ops@example.com; dev@example.com', 7] as $value) {
            $this->saveValues(['digest.to' => $value])->assertStatus(422)->assertJsonPath('problems', ['digest.to' => [$sentence]]);
        }

        $this->assertSame([], $this->stored());
    }

    // Fails without: waits.to checked and stored as an address setting (SettingsWriting::valueProblems, saveValues)
    public function test_a_wait_is_mailed_to_one_or_more_e_mail_addresses_parted_by_commas()
    {
        $this->saveValues(['waits.to' => 'nope'])->assertStatus(422)
            ->assertJsonPath('problems', ['waits.to' => ['A wait for a person is mailed to must be one or more e-mail addresses, parted by commas.']]);

        $this->saveValues(['waits.to' => ' a@x.io ,b@x.io'])->assertOk();

        $this->assertSame(['waits.to' => 'a@x.io, b@x.io'], $this->stored());
    }

    // Fails without: failures.to in Options::OVERRIDABLE, in SettingsWriting::LABELS and in SettingsWriting::ADDRESSED.
    public function test_a_failed_run_is_mailed_to_one_or_more_e_mail_addresses_parted_by_commas(): void
    {
        $sentence = 'A run that fails is mailed to must be one or more e-mail addresses, parted by commas.';
        $this->saveValues(['failures.to' => 'not-an-address'])->assertStatus(422)
            ->assertJsonPath('problems', ['failures.to' => [$sentence]]);

        $this->saveValues(['failures.to' => ' a@x.io ,b@x.io'])->assertOk();

        $this->assertSame(['failures.to' => 'a@x.io, b@x.io'], $this->stored());
        $this->assertSame('here', $this->getJson('/plexus/api/settings')->json('values')['failures.to']['from']);
    }

    // Fails without: 'waits.shown_characters' in Options::OVERRIDABLE.
    public function test_the_most_a_waits_mail_shows_is_saved_and_read_back()
    {
        $this->saveValues(['waits.shown_characters' => 5000])->assertOk();

        $this->assertSame(['waits.shown_characters' => 5000], $this->stored());
        $this->assertSame(5000, $this->app->make(Options::class)->shownCharacters());
    }

    // Fails without: the key in SettingsWriting::WHOLE and its label in SettingsWriting::LABELS.
    public function test_the_most_a_waits_mail_shows_is_a_whole_number_above_zero_and_never_turned_off()
    {
        $refused = fn (mixed $value, string $sentence) => $this->saveValues(['waits.shown_characters' => $value])
            ->assertStatus(422)->assertJsonPath('problems', ['waits.shown_characters' => [$sentence]]);

        $refused(1.5, "The most a wait's mail shows, in characters must be a whole number above zero.");
        foreach ([0, ''] as $value) {
            $refused($value, "The most a wait's mail shows is changed here, never turned off: set a value, or go back to the value in config/plexus.php.");
        }

        $this->assertSame([], $this->stored());
    }

    // Fails without: $problems[$key] = ["{$key} is not a known key."]; (SettingsWriting::valueProblems)
    public function test_a_key_that_cannot_be_set_here_or_values_that_are_no_object_are_named()
    {
        $this->saveValues(['path' => 'admin', 'max_steps' => 7])->assertStatus(422)
            ->assertJsonPath('problems', ['path' => ['path is not a known key.']]);
        $this->putJson('/plexus/api/settings', ['stamp' => $this->stamp(), 'values' => [7]])->assertStatus(422)
            ->assertJsonPath('problems', ['values' => ['values must be an object.']]);

        $this->assertSame([], $this->stored());
    }

    // Fails without: foreach (array_diff(array_keys($body), ['stamp', 'values']) as $key) { $problems[(string) $key] = ["{$key} is not a known key."]; } (SettingsController::saveValues)
    public function test_a_key_of_the_body_that_is_neither_the_stamp_nor_the_values_is_named()
    {
        $this->putJson('/plexus/api/settings', ['stamp' => $this->stamp(), 'values' => ['max_steps' => 7], 'models' => []])->assertStatus(422)
            ->assertJsonPath('problems', ['models' => ['models is not a known key.']]);

        $this->assertSame([], $this->stored());
    }

    // Fails without: is_string($stamp) && preg_match('/\A[0-9a-f]{64}\z/', $stamp) === 1 ? [] : ['stamp' => [...]] (SettingsController::stampProblems)
    public function test_a_stamp_that_is_no_stamp_is_named_beside_the_values_problems()
    {
        $answer = $this->putJson('/plexus/api/settings', ['stamp' => 'abc', 'values' => ['max_steps' => 0]])->assertStatus(422);

        $this->assertSame(['max_steps', 'stamp'], array_keys($answer->json('problems')));
        $this->assertSame(['stamp must be the stamp the page read.'], $answer->json('problems.stamp'));
        $this->assertSame([], $this->stored());
    }

    // Fails without: ->middleware(['plexus.can:configurePlexus', 'plexus.credits']) (routes/dashboard.php)
    public function test_one_whom_configure_plexus_does_not_allow_is_refused_and_an_undefined_gate_is_closed_outside_local()
    {
        Gate::define('configurePlexus', fn (?Authenticatable $user) => false);
        $this->saveValues(['max_steps' => 7])->assertForbidden();

        // A gate the host never defined: a gate of its own with viewPlexus alone.
        Gate::swap(new \Illuminate\Auth\Access\Gate($this->app, fn () => null));
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
        $this->assertFalse(Gate::has('configurePlexus'));
        $this->saveValues(['max_steps' => 7])->assertForbidden();

        $this->assertSame([], $this->stored());
    }

    // Fails without: if (! (new Options)->migrated()) { return response()->json(['message' => SettingsWriting::UNMIGRATED], 503); } (SettingsController::body)
    public function test_a_host_that_has_not_run_the_migration_is_told_to_run_it()
    {
        $stamp = $this->stamp();

        $this->withoutOptionsMigration(fn () => $this->saveValues(['max_steps' => 7], $stamp)->assertStatus(503)->assertExactJson(['message' => self::UNMIGRATED]));
    }

    // Fails without: return $locked ? $query->lockForUpdate() : $query; (Options::stamp)
    public function test_every_read_of_the_settings_tables_a_save_decides_from_is_a_locking_one()
    {
        // As for the library of knowledge: on MariaDB and MySQL (REPEATABLE READ) only a locking read sees what is
        // committed. SQLite's grammar adds nothing to a lock.
        if (! in_array(config('database.connections.testing.driver'), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Only the MySQL grammar writes the lock into the SQL.');
        }
        Option::create(['key' => 'retention_days', 'value' => 30, 'via' => 'code']);

        $selects = [];
        DB::listen(function (QueryExecuted $query) use (&$selects) {
            if (str_starts_with($query->sql, 'select') && preg_match('/plexus_(options|catalog_models|option_changes)/', $query->sql) === 1 && ! str_contains($query->sql, 'information_schema')) {
                $selects[] = $query->sql;
            }
        });
        $writes = [
            'values' => fn (string $stamp) => $this->saveValues(['max_steps' => 7, 'retention_days' => null], $stamp),
            'add' => fn (string $stamp) => $this->addModel(self::GPT + ['default' => true], $stamp),
            'change' => fn (string $stamp) => $this->changeModel('claude-a', ['default' => true, 'prices' => ['input' => 2]], $stamp),
            'remove' => fn (string $stamp) => $this->removeModel('gpt-x', $stamp),
        ];
        foreach ($writes as $write => $run) {
            $stamp = $this->stamp();
            $selects = [];
            $run($stamp)->assertOk();

            $this->assertNotSame([], $selects, $write);
            foreach ($selects as $sql) {
                $this->assertStringEndsWith('for update', trim($sql), "{$write}: {$sql}");
            }
            $this->assertStringContainsString('plexus_options', $selects[0], "{$write}: plexus_options is locked first, as every write locks it.");
        }
    }

    // Fails without: return app(Lock::class)->hold('settings', fn () => ...) (SettingsWriting::write)
    public function test_each_write_holds_the_settings_lock_from_before_its_transaction_opens_to_after_it_commits()
    {
        // On PostgreSQL under READ COMMITTED a lock of rows that are not there yet holds nothing: the first saves on
        // empty tables are put one after another by the lock alone.
        $lock = new RecordedLock;
        $this->app->instance(Lock::class, $lock);
        $connection = (new Option)->getConnection();
        $outside = $connection->transactionLevel();
        $levels = [];
        $lock->meanwhile = function () use (&$levels, $connection) {
            $levels[] = $connection->transactionLevel();
        };
        $lock->whenLetGo = function () use (&$levels, $connection) {
            $levels[] = $connection->transactionLevel();
        };

        $old = $this->stamp();
        $this->saveValues(['max_steps' => 7], $old)->assertOk();
        $this->addModel(self::GPT)->assertOk();
        $this->changeModel('claude-a', ['prices' => ['input' => 2]])->assertOk();
        $this->removeModel('gpt-x')->assertOk();
        $this->saveValues(['max_steps' => 8], $old)->assertStatus(409);

        $this->assertSame(array_merge(...array_fill(0, 5, ['take settings', 'let go settings'])), $lock->events);
        $this->assertSame(array_fill(0, 10, $outside), $levels, 'The lock is taken outside the transaction and let go after it.');
    }

    private function addModel(array $body, ?string $stamp = null): TestResponse
    {
        return $this->postJson('/plexus/api/settings/models', ['stamp' => $stamp ?? $this->stamp()] + $body);
    }

    private function changeModel(string $model, array $body, ?string $stamp = null): TestResponse
    {
        return $this->patchJson('/plexus/api/settings/models/'.$model, ['stamp' => $stamp ?? $this->stamp()] + $body);
    }

    private function removeModel(string $model, ?string $stamp = null): TestResponse
    {
        return $this->deleteJson('/plexus/api/settings/models/'.$model, ['stamp' => $stamp ?? $this->stamp()]);
    }

    /** @return array<string, array<string, mixed>> the models set here, by id, as stored */
    private function modelRows(): array
    {
        return CatalogModel::query()->orderBy('model')->get()
            ->mapWithKeys(fn (CatalogModel $row) => [$row->model => $row->only(['provider', 'prices', 'added', 'off', 'is_default', 'actor', 'via'])])->all();
    }

    /** @return array<string, mixed> the model as the page reads it */
    private function model(string $id): ?array
    {
        return collect($this->getJson('/plexus/api/settings')->json('models'))->firstWhere('model', $id);
    }

    private const GPT = ['model' => 'gpt-x', 'provider' => 'openai', 'prices' => ['input' => 1, 'output' => 2]];

    private const ADDED = ['provider' => 'openai', 'prices' => ['input' => 1, 'output' => 2, 'cache_read' => 0, 'cache_write' => 0], 'added' => true, 'off' => false, 'default' => false, 'temperature' => null];

    // Fails without: ($row ?? new CatalogModel(['model' => $model]))->fill([...])->save(); (SettingsWriting::stored)
    public function test_a_model_is_added_with_its_provider_and_prices_a_price_left_out_counting_as_zero()
    {
        $this->assertNotContains('gpt-x', $this->app->make(ModelCatalog::class)->choosable());

        $this->addModel(self::GPT)->assertOk()->assertJsonPath('saved', true);

        // Fails without: app()->forgetInstance(ModelCatalog::class); (SettingsWriting::write)
        $this->assertContains('gpt-x', $this->app->make(ModelCatalog::class)->choosable());
        $this->assertSame(['gpt-x' => ['provider' => 'openai', 'prices' => self::ADDED['prices'], 'added' => true, 'off' => false, 'is_default' => false, 'actor' => 'ada@example.com', 'via' => 'dashboard']], $this->modelRows());
        $this->assertSameStored([['subject' => 'Model gpt-x', 'before' => null, 'after' => self::ADDED, 'actor' => 'ada@example.com', 'via' => 'dashboard']], $this->changes());
        $this->assertSame(['here', true, 0], [$this->model('gpt-x')['from'], $this->model('gpt-x')['added'], $this->model('gpt-x')['used_by']]);
    }

    // Fails without: if (in_array($model, array_column(self::catalog()->all(), 'model'), true)) { return self::refused(self::taken($model), 'model'); } (SettingsWriting::addModel)
    public function test_an_id_the_catalog_already_lists_is_refused_from_any_source()
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1], 'unpriced' => null]]);
        $this->addModel(self::GPT)->assertOk();

        foreach (['claude-a', 'm1', 'unpriced', 'gpt-x'] as $id) {
            $this->addModel(['model' => $id] + self::GPT)->assertStatus(422)
                ->assertJsonPath('message', "{$id} is already in the catalog. Edit its prices there.")
                ->assertJsonPath('problems', ['model' => ["{$id} is already in the catalog. Edit its prices there."]]);
        }
        $this->assertSame(['gpt-x'], array_keys($this->modelRows()));
    }

    // Fails without: preg_match('/\A\S{1,191}\z/u', $body['model']) === 1 (SettingsWriting::modelProblems)
    public function test_a_model_added_with_faults_is_refused_with_a_sentence_for_each()
    {
        $answer = $this->addModel(['model' => 'gpt x', 'provider' => '', 'prices' => ['input' => -1, 'output' => 'two', 'extra' => 1], 'default' => 'yes', 'off' => true])->assertStatus(422);

        $this->assertSame('The model has problems.', $answer->json('message'));
        $this->assertSame([
            'off' => ['off is not a known key.'],
            'model' => ['model must be an id of 1 to 191 characters, with no blank.'],
            'provider' => ['provider must be a name of 1 to 64 characters, with no blank.'],
            'prices.input' => ['prices.input must be a number at or above zero.'],
            'prices.output' => ['prices.output must be a number at or above zero.'],
            'prices.extra' => ['prices.extra is not a price.'],
            'default' => ['default must be true or false.'],
        ], $answer->json('problems'));
        $this->addModel(['model' => str_repeat('m', 192), 'provider' => 'openai', 'prices' => ['input' => 1, 'output' => 2]])->assertStatus(422)
            ->assertJsonPath('problems', ['model' => ['model must be an id of 1 to 191 characters, with no blank.']]);
        $this->addModel(['model' => 'gpt-y', 'provider' => 'openai'])->assertStatus(422)
            ->assertJsonPath('problems', ['prices' => ['prices must be an object.']]);
        $this->assertSame([], $this->modelRows());
    }

    // Fails without: self::recorded("Price of {$model}", $entry['prices'], $next['prices']); (SettingsWriting::changeModel)
    public function test_a_model_of_the_catalog_plexus_brings_is_repriced_here()
    {
        $prices = ['input' => 2, 'output' => 6, 'cache_read' => 0.2, 'cache_write' => 2.5];

        $this->changeModel('claude-a', ['prices' => $prices])->assertOk();

        $this->assertSame(['claude-a' => ['provider' => null, 'prices' => $prices, 'added' => false, 'off' => false, 'is_default' => false, 'actor' => 'ada@example.com', 'via' => 'dashboard']], $this->modelRows());
        $this->assertSame([['subject' => 'Price of claude-a', 'before' => ['input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25], 'after' => $prices, 'actor' => 'ada@example.com', 'via' => 'dashboard']], $this->changes());
        $this->assertSame(['here', $prices], [$this->model('claude-a')['from'], $this->model('claude-a')['prices']]);
        $this->assertSame($prices, $this->app->make(ModelCatalog::class)->priceOf('claude-a'));
    }

    // Fails without: $row->delete(); after self::recorded("Model {$model}", ...) (SettingsWriting::changeModel, back)
    public function test_back_removes_what_is_set_here_and_the_model_is_read_from_plexus_again()
    {
        $this->changeModel('claude-a', ['prices' => ['input' => 2, 'output' => 6], 'provider' => 'anthropic'])->assertOk();

        $this->changeModel('claude-a', ['back' => true])->assertOk();

        $this->assertSame([], $this->modelRows());
        $this->assertSameStored(['subject' => 'Model claude-a', 'before' => ['provider' => 'anthropic', 'prices' => ['input' => 2, 'output' => 6, 'cache_read' => 0.1, 'cache_write' => 1.25], 'added' => false, 'off' => false, 'default' => false, 'temperature' => null], 'after' => null], array_intersect_key(collect($this->changes())->last(), array_flip(['subject', 'before', 'after'])));
        $this->assertSame(['plexus', ['input' => 1, 'output' => 5, 'cache_read' => 0.1, 'cache_write' => 1.25]], [$this->model('claude-a')['from'], $this->model('claude-a')['prices']]);
    }

    public function test_back_is_refused_for_a_model_with_nothing_set_here_or_one_added_here_and_sent_alone()
    {
        $this->addModel(self::GPT)->assertOk();
        $before = [$this->modelRows(), $this->changes()];

        // Fails without: if ($row === null) { return self::refused(self::nothingSet($model), 'back'); } (SettingsWriting::changeModel)
        $this->changeModel('claude-a', ['back' => true])->assertStatus(422)->assertJsonPath('message', 'claude-a has nothing set here.');
        // Fails without: if ($row->added) { return self::refused(self::addedHere($model), 'back'); } (SettingsWriting::changeModel)
        $this->changeModel('gpt-x', ['back' => true])->assertStatus(422)->assertJsonPath('message', 'gpt-x was added here: remove it instead.');
        // Fails without: $problems['back'][] = 'back is sent alone, with the stamp.'; (SettingsWriting::modelProblems)
        $this->changeModel('gpt-x', ['back' => true, 'off' => true])->assertStatus(422)->assertJsonPath('problems', ['back' => ['back is sent alone, with the stamp.']]);

        $this->assertSame($before, [$this->modelRows(), $this->changes()]);
    }

    // Fails without: if (array_key_exists('off', $body)) { $next['off'] = $body['off']; } (SettingsWriting::changeModel)
    public function test_a_model_is_turned_off_and_on_and_keeps_its_price()
    {
        $this->changeModel('claude-a', ['off' => true])->assertOk();

        $this->assertNotContains('claude-a', $this->app->make(ModelCatalog::class)->choosable());
        $this->assertSame(['input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25], $this->app->make(ModelCatalog::class)->priceOf('claude-a'));
        $this->assertSameStored([['subject' => 'Model claude-a', 'before' => null, 'after' => ['provider' => null, 'prices' => null, 'added' => false, 'off' => true, 'default' => false, 'temperature' => null]]], array_map(fn ($row) => array_intersect_key($row, array_flip(['subject', 'before', 'after'])), $this->changes()));

        $this->changeModel('claude-a', ['off' => false])->assertOk();

        $this->assertContains('claude-a', $this->app->make(ModelCatalog::class)->choosable());
        // Nothing is left set here, so no row is kept.
        $this->assertSame([], $this->modelRows());
    }

    // Fails without: self::takeTheDefault($model); (SettingsWriting::changeModel)
    public function test_one_model_is_the_default_and_making_another_the_default_moves_it()
    {
        $this->addModel(self::GPT + ['default' => true])->assertOk();
        $this->assertSame('gpt-x', $this->app->make(ModelCatalog::class)->default());

        $this->changeModel('claude-a', ['default' => true])->assertOk();

        $this->assertSame('claude-a', $this->app->make(ModelCatalog::class)->default());
        $this->assertSame([false, true], [$this->modelRows()['gpt-x']['is_default'], $this->modelRows()['claude-a']['is_default']]);
        $this->assertSame(['Model gpt-x', 'Model gpt-x', 'Model claude-a'], array_column($this->changes(), 'subject'));
    }

    // Fails without: return self::refused(self::isDefault($model), 'off'); (SettingsWriting::changeModel)
    public function test_the_default_cannot_be_turned_off_until_another_is_the_default()
    {
        $this->changeModel('claude-a', ['default' => true])->assertOk();
        $before = [$this->modelRows(), $this->changes()];

        $this->changeModel('claude-a', ['off' => true])->assertStatus(422)
            ->assertJsonPath('message', 'claude-a is the default: make another model the default first.')
            ->assertJsonPath('problems', ['off' => ['claude-a is the default: make another model the default first.']]);

        $this->assertSame($before, [$this->modelRows(), $this->changes()]);
    }

    // Fails without: if ($row->is_default) { return self::refused(self::isDefault($model), 'back'); } (SettingsWriting::changeModel, back)
    public function test_back_is_refused_for_the_default_so_the_catalog_is_never_left_without_one()
    {
        $this->changeModel('claude-a', ['default' => true, 'prices' => ['input' => 2]])->assertOk();
        $before = [$this->modelRows(), $this->changes()];

        $this->changeModel('claude-a', ['back' => true])->assertStatus(422)
            ->assertJsonPath('message', 'claude-a is the default: make another model the default first.')
            ->assertJsonPath('problems', ['back' => ['claude-a is the default: make another model the default first.']]);

        $this->assertSame($before, [$this->modelRows(), $this->changes()]);
        $this->assertSame('claude-a', $this->app->make(ModelCatalog::class)->default());
    }

    // Fails without: return self::refused(self::offModel($model), 'default'); (SettingsWriting::changeModel)
    public function test_a_model_turned_off_is_not_made_the_default()
    {
        $this->changeModel('claude-a', ['off' => true])->assertOk();

        $this->changeModel('claude-a', ['default' => true])->assertStatus(422)->assertJsonPath('message', 'claude-a is turned off: turn it on before making it the default.');
        $this->changeModel('claude-a', ['default' => true, 'off' => false])->assertOk();
        $this->assertSame('claude-a', $this->app->make(ModelCatalog::class)->default());
    }

    // Fails without: return [404, ['message' => self::unknownModel($model)]]; (SettingsWriting::changeModel)
    public function test_a_model_the_catalog_does_not_list_is_not_found()
    {
        $this->changeModel('nowhere', ['off' => true])->assertNotFound()->assertExactJson(['message' => 'There is no model nowhere in the catalog.']);
        $this->removeModel('nowhere')->assertNotFound()->assertExactJson(['message' => 'There is no model nowhere in the catalog.']);
        $this->assertSame([], $this->modelRows());
    }

    // Fails without: $row->delete(); after self::recorded("Model {$model}", ...) (SettingsWriting::removeModel)
    public function test_a_model_added_here_that_nothing_names_is_removed()
    {
        $this->addModel(self::GPT)->assertOk();

        $this->removeModel('gpt-x')->assertOk()->assertJsonPath('saved', true);

        $this->assertSame([], $this->modelRows());
        $this->assertSameStored(['subject' => 'Model gpt-x', 'before' => self::ADDED, 'after' => null], array_intersect_key(collect($this->changes())->last(), array_flip(['subject', 'before', 'after'])));
        $this->assertNull($this->model('gpt-x'));
    }

    // Fails without: ? self::refused(self::notAdded($model), 'model') (SettingsWriting::removeModel)
    public function test_only_a_model_added_here_is_removed()
    {
        $this->changeModel('claude-a', ['prices' => ['input' => 2, 'output' => 6]])->assertOk();

        $this->removeModel('claude-a')->assertStatus(422)->assertJsonPath('message', 'claude-a was not added here: it can only be turned off.');

        $this->assertSame(['claude-a'], array_keys($this->modelRows()));
    }

    // Fails without: if ($uses['nodes'] !== [] || $uses['judges'] !== []) { ... return [422, [...]]; } (SettingsWriting::removeModel)
    public function test_a_model_an_older_version_or_a_case_sets_judge_names_is_not_removed()
    {
        $this->addModel(self::GPT)->assertOk();
        $this->addModel(['model' => 'gpt-j'] + self::GPT)->assertOk();
        $plexus = $this->app->make(Plexus::class);
        foreach (['gpt-x', 'claude-a'] as $model) {
            $file = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.json'), true);
            $file['version']['graph']['nodes'][1]['config']['model'] = $model;
            $plexus->import($file);
        }
        $file['flow'] = ['slug' => 'support', 'name' => 'Support'];
        $plexus->import($file);
        $cases = json_decode(file_get_contents(__DIR__.'/../../fixtures/decide.cases.json'), true);
        $plexus->cases('support', $cases + ['judge' => ['model' => 'gpt-j', 'instructions' => 'Judge it.']]);
        $plexus->cases('decide', $cases + ['judge' => ['model' => 'gpt-x', 'instructions' => 'Judge it.']]);
        $before = [$this->modelRows(), $this->changes()];

        $this->removeModel('gpt-x')->assertStatus(422)
            ->assertJsonPath('message', "gpt-x is named by decide v1 (decide) and decide's case set: it can only be turned off.")
            ->assertJsonPath('uses', ['nodes' => [['flow' => 'decide', 'version' => 1, 'node' => 'decide']], 'judges' => ['decide']]);
        $this->removeModel('gpt-j')->assertStatus(422)->assertJsonPath('message', "gpt-j is named by support's case set: it can only be turned off.");

        $this->assertSame($before, [$this->modelRows(), $this->changes()]);
        $this->changeModel('gpt-x', ['off' => true])->assertOk();
    }

    public function test_a_models_write_from_a_stamp_read_before_another_save_is_refused_and_writes_nothing()
    {
        $stamp = $this->stamp();
        $this->saveValues(['max_steps' => 8])->assertOk();
        $before = [$this->modelRows(), $this->changes()];

        // Fails without: if (! hash_equals((new Options)->stamp(locked: true), $stamp)) { return [409, ...]; } (SettingsWriting::write)
        $this->addModel(self::GPT, $stamp)->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        $this->changeModel('claude-a', ['off' => true], $stamp)->assertStatus(409)->assertExactJson(['message' => self::STALE]);
        $this->removeModel('claude-a', $stamp)->assertStatus(409)->assertExactJson(['message' => self::STALE]);

        $this->assertSame($before, [$this->modelRows(), $this->changes()]);
    }

    // Fails without: ->middleware(['plexus.can:configurePlexus', 'plexus.credits']) (routes/dashboard.php, the models' three)
    public function test_the_models_writes_are_refused_to_one_whom_configure_plexus_does_not_allow()
    {
        Gate::define('configurePlexus', fn (?Authenticatable $user) => false);

        $this->addModel(self::GPT)->assertForbidden();
        $this->changeModel('claude-a', ['off' => true])->assertForbidden();
        $this->removeModel('claude-a')->assertForbidden();

        $this->assertSame([], $this->modelRows());
    }

    // Fails without: if (! (new Options)->migrated()) { return response()->json(['message' => SettingsWriting::UNMIGRATED], 503); } (SettingsController::body, for the models' three)
    public function test_the_models_writes_tell_a_host_that_has_not_run_the_migration_to_run_it()
    {
        $stamp = $this->stamp();

        $this->withoutOptionsMigration(function () use ($stamp) {
            $this->addModel(self::GPT, $stamp)->assertStatus(503)->assertExactJson(['message' => self::UNMIGRATED]);
            $this->changeModel('claude-a', ['off' => true], $stamp)->assertStatus(503)->assertExactJson(['message' => self::UNMIGRATED]);
            $this->removeModel('claude-a', $stamp)->assertStatus(503)->assertExactJson(['message' => self::UNMIGRATED]);
        });
    }

    // Fails without: array_merge($entry['prices'] ?? [], $body['prices']) (SettingsWriting::changeModel)
    public function test_a_price_changed_alone_keeps_the_models_other_prices()
    {
        $this->changeModel('claude-a', ['prices' => ['input' => 2]])->assertOk();

        $this->assertSame(['input' => 2, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25], $this->modelRows()['claude-a']['prices']);
        $this->assertSame(['input' => 1.0, 'output' => 5.0, 'cache_read' => 0.1, 'cache_write' => 1.25], $this->changes()[0]['before']);
    }

    // Fails without: foreach (['input', 'output'] as $key) { if ($adding && ! array_key_exists($key, $prices)) { ... } } (SettingsWriting::modelProblems)
    public function test_a_model_is_added_with_at_least_its_input_and_output_prices()
    {
        $this->addModel(['prices' => []] + self::GPT)->assertStatus(422)->assertJsonPath('problems', [
            'prices.input' => ['prices.input must be given.'],
            'prices.output' => ['prices.output must be given.'],
        ]);
        $this->addModel(['prices' => ['output' => 2]] + self::GPT)->assertStatus(422)->assertJsonPath('problems', ['prices.input' => ['prices.input must be given.']]);

        $this->assertSame([], $this->modelRows());
    }

    // Fails without: if (self::samePrices($next['prices'], $state['prices'])) { $next['prices'] = $state['prices']; } (SettingsWriting::changeModel)
    public function test_a_price_sent_again_as_the_same_number_writes_no_change()
    {
        $this->changeModel('claude-a', ['prices' => ['input' => 2]])->assertOk();
        $rows = [$this->modelRows(), $this->changes()];

        // Sent as the page's JSON may send it: 2.0, which PHP's own encoder would write as 2.
        $body = '{"stamp":"'.$this->stamp().'","prices":{"input":2.0,"output":5}}';
        $this->call('PATCH', '/plexus/api/settings/models/claude-a', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)->assertOk();

        $this->assertSame($rows, [$this->modelRows(), $this->changes()]);
    }

    // Fails without: self::samePrices($next['prices'], $state['prices'] ?? $entry['prices']) (SettingsWriting::changeModel)
    public function test_prices_sent_equal_to_those_beneath_write_nothing_for_a_model_with_no_prices_set_here()
    {
        // The catalog's, sent back as numbers of another form (2.0 for 2): the page's dialog saved without a change.
        $body = '{"stamp":"'.$this->stamp().'","prices":{"input":1.0,"output":5,"cache_read":0.10,"cache_write":1.25}}';
        $this->call('PATCH', '/plexus/api/settings/models/claude-a', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)->assertOk();

        $this->assertSame([[], []], [$this->modelRows(), $this->changes()]);

        // And the config's, beneath a model the config prices.
        config(['plexus.prices' => ['gpt-c' => ['input' => 3, 'output' => 9]]]);
        $this->changeModel('gpt-c', ['prices' => ['input' => 3.0]])->assertOk();

        $this->assertSame([[], []], [$this->modelRows(), $this->changes()]);
        $this->assertSame('config', $this->model('gpt-c')['from']);
    }

    public function test_the_default_is_neither_removed_nor_left_without_a_default()
    {
        $this->addModel(self::GPT + ['default' => true])->assertOk();
        $before = [$this->modelRows(), $this->changes()];
        $sentence = 'gpt-x is the default: make another model the default first.';

        // Fails without: if ($row->is_default) { return self::refused(self::isDefault($model), 'model'); } (SettingsWriting::removeModel)
        $this->removeModel('gpt-x')->assertStatus(422)->assertJsonPath('message', $sentence)->assertJsonPath('problems', ['model' => [$sentence]]);
        // Fails without: if ($state['default'] && ($body['default'] ?? true) === false) { return self::refused(self::isDefault($model), 'default'); } (SettingsWriting::changeModel)
        $this->changeModel('gpt-x', ['default' => false])->assertStatus(422)->assertJsonPath('message', $sentence)->assertJsonPath('problems', ['default' => [$sentence]]);

        $this->assertSame($before, [$this->modelRows(), $this->changes()]);
        $this->changeModel('claude-a', ['default' => true])->assertOk();
        $this->removeModel('gpt-x')->assertOk();
    }

    private const SDK_DECIDES = 'The SDK says whether %s takes a temperature.';

    /** @return ?float the temperature stored, through the cast: PostgreSQL and MySQL give a decimal back as a string */
    private function temperatureStored(string $model): ?float
    {
        return CatalogModel::query()->where('model', $model)->first()?->temperature;
    }

    // Fails without: $fill['temperature'] = $after['temperature']; (SettingsWriting::stored)
    public function test_a_model_is_added_with_its_highest_temperature_and_the_page_reads_it()
    {
        $this->addModel(self::GPT + ['temperature' => 2])->assertOk();

        $this->assertSame(2.0, $this->temperatureStored('gpt-x'));
        $this->assertEquals([2, false], [$this->model('gpt-x')['temperature'], $this->model('gpt-x')['temperature_by_sdk']]);
    }

    // Fails without: if (array_key_exists('temperature', $body)) { $next['temperature'] = ...; } (SettingsWriting::changeModel)
    public function test_a_temperature_changed_alone_is_one_change_of_the_model_and_null_sets_none()
    {
        config(['plexus.prices' => ['gpt-c' => ['input' => 3, 'output' => 9]]]);
        $nothing = ['provider' => null, 'prices' => null, 'added' => false, 'off' => false, 'default' => false];

        $this->changeModel('gpt-c', ['temperature' => 1.5])->assertOk();

        // A row that holds only a temperature is kept.
        $this->assertSame(1.5, $this->temperatureStored('gpt-c'));
        $this->assertSameStored([['subject' => 'Model gpt-c', 'before' => null, 'after' => $nothing + ['temperature' => 1.5]]], array_map(fn ($row) => array_intersect_key($row, array_flip(['subject', 'before', 'after'])), $this->changes()));

        $this->changeModel('gpt-c', ['temperature' => 1.5])->assertOk();
        $this->assertCount(1, $this->changes(), 'The same number sent again is no change.');

        $this->changeModel('gpt-c', ['temperature' => null])->assertOk();

        // Nothing is left set here, so no row is kept.
        $this->assertSame([], $this->modelRows());
        $this->assertSameStored(['subject' => 'Model gpt-c', 'before' => $nothing + ['temperature' => 1.5], 'after' => null], array_intersect_key(collect($this->changes())->last(), array_flip(['subject', 'before', 'after'])));
        $this->assertNull($this->model('gpt-c')['temperature']);
    }

    // Fails without: round((float) $temperature, 2) (SettingsWriting::temperature)
    public function test_a_temperature_is_kept_to_two_decimals_on_every_database_and_sent_again_is_no_change()
    {
        config(['plexus.prices' => ['gpt-c' => ['input' => 3, 'output' => 9]]]);

        $this->changeModel('gpt-c', ['temperature' => 1.234])->assertOk();
        $this->changeModel('gpt-c', ['temperature' => 1.234])->assertOk();

        $this->assertSame(1.23, $this->temperatureStored('gpt-c'));
        $this->assertEquals(1.23, $this->model('gpt-c')['temperature']);
        $changes = array_values(array_filter($this->changes(), fn (array $change) => $change['subject'] === 'Model gpt-c'));
        $this->assertCount(1, $changes);
        $this->assertSame(1.23, (float) $changes[0]['after']['temperature']);
    }

    // Fails without: the temperature in self::state($other), which the row is written back from (SettingsWriting::takeTheDefault)
    public function test_a_model_keeps_its_temperature_when_the_default_moves_to_another()
    {
        $this->addModel(self::GPT + ['temperature' => 1.5, 'default' => true])->assertOk();

        $this->changeModel('claude-a', ['default' => true])->assertOk();

        $this->assertSame([false, 1.5], [$this->modelRows()['gpt-x']['is_default'], $this->temperatureStored('gpt-x')]);
    }

    // Fails without: $problems['temperature'] = [self::TEMPERATURE]; (SettingsWriting::modelProblems)
    public function test_a_temperature_that_is_no_number_from_0_to_2_is_refused()
    {
        config(['plexus.prices' => ['gpt-c' => ['input' => 3, 'output' => 9]]]);

        foreach ([2.5, -1, '1', true] as $temperature) {
            $this->addModel(self::GPT + ['temperature' => $temperature])->assertStatus(422)
                ->assertJsonPath('message', 'The model has problems.')
                ->assertJsonPath('problems', ['temperature' => ['temperature must be a number from 0 to 2, or null.']]);
            $this->changeModel('gpt-c', ['temperature' => $temperature])->assertStatus(422)
                ->assertJsonPath('problems', ['temperature' => ['temperature must be a number from 0 to 2, or null.']]);
        }

        $this->assertSame([[], []], [$this->modelRows(), $this->changes()]);
    }

    // Fails without: $catalog->byTheSdk($model, $provider) => self::refused(self::sdkDecides($model), 'temperature'), (SettingsWriting::temperatureRefused)
    public function test_a_temperature_is_refused_for_a_model_the_sdk_decides_by_the_provider_the_row_will_have()
    {
        // No provider, and an id that begins with claude-.
        config(['plexus.prices' => ['claude-opus-5-5' => ['input' => 5, 'output' => 25]]]);

        foreach (['claude-opus-5-5', 'claude-a'] as $model) {
            $sentence = sprintf(self::SDK_DECIDES, $model);
            $this->changeModel($model, ['temperature' => 1])->assertStatus(422)
                ->assertJsonPath('message', $sentence)->assertJsonPath('problems', ['temperature' => [$sentence]]);
        }
        $sentence = sprintf(self::SDK_DECIDES, 'house-model');
        $this->addModel(['model' => 'house-model', 'provider' => 'anthropic', 'temperature' => 1] + self::GPT)->assertStatus(422)
            ->assertJsonPath('message', $sentence)->assertJsonPath('problems', ['temperature' => [$sentence]]);
        $this->assertSame([[], []], [$this->modelRows(), $this->changes()]);

        $this->addModel(['model' => 'claude-house', 'provider' => 'openai', 'temperature' => 1] + self::GPT)->assertOk();
        $this->changeModel('claude-a', ['temperature' => null])->assertOk();
        $this->assertSame(1.0, $this->temperatureStored('claude-house'));
    }

    // Fails without: (array_key_exists('temperature', $body) || array_key_exists('provider', $body)) (SettingsWriting::changeModel)
    public function test_a_provider_changed_to_anthropic_is_refused_while_the_row_keeps_a_temperature()
    {
        config(['plexus.prices' => ['gpt-c' => ['input' => 3, 'output' => 9]]]);
        $this->changeModel('gpt-c', ['temperature' => 1.5])->assertOk();
        $before = [$this->modelRows(), $this->changes()];

        $this->changeModel('gpt-c', ['provider' => 'anthropic'])->assertStatus(422)
            ->assertJsonPath('problems', ['temperature' => [sprintf(self::SDK_DECIDES, 'gpt-c')]]);
        $this->assertSame($before, [$this->modelRows(), $this->changes()]);

        $this->changeModel('gpt-c', ['provider' => 'anthropic', 'temperature' => null])->assertOk();
        $this->assertSame(['anthropic', null], [$this->modelRows()['gpt-c']['provider'], $this->temperatureStored('gpt-c')]);
    }

    // Fails without: the temperature in self::state($row), which a back records before it removes the row (SettingsWriting::state)
    public function test_back_takes_the_temperature_set_here_away()
    {
        config(['plexus.prices' => ['gpt-c' => ['input' => 3, 'output' => 9]], 'plexus.temperatures' => ['gpt-c' => 1]]);
        $this->changeModel('gpt-c', ['temperature' => 1.5, 'prices' => ['input' => 4]])->assertOk();

        $this->changeModel('gpt-c', ['back' => true])->assertOk();

        $this->assertSame([], $this->modelRows());
        $this->assertSame(1.5, (float) collect($this->changes())->last()['before']['temperature']);
        $this->assertEquals(1, $this->model('gpt-c')['temperature']);
    }

    // Fails without: the guard if (ModelCatalog::temperatureThere()) around the fill of the temperature (SettingsWriting::stored), and the unmigrated arm of SettingsWriting::temperatureRefused
    public function test_before_the_temperature_migration_a_model_is_added_and_changed_and_a_temperature_is_refused()
    {
        $migration = require __DIR__.'/../../../database/migrations/2026_12_20_000001_add_temperature_to_plexus_catalog_models.php';

        try {
            $migration->down();
            $this->forgetTheTablesSeen();
            $this->openATransactionAgain();
            Model::preventAccessingMissingAttributes();

            $this->addModel(self::GPT + ['default' => true])->assertOk();
            $this->changeModel('gpt-x', ['prices' => ['input' => 2], 'temperature' => null])->assertOk();
            $this->changeModel('claude-a', ['default' => true])->assertOk();
            $this->assertSame(['claude-a', 'gpt-x'], array_keys($this->modelRows()));

            $sentence = "A model's temperature cannot be set here yet: run the migrations.";
            $this->addModel(['model' => 'gpt-y', 'temperature' => 1] + self::GPT)->assertStatus(422)
                ->assertJsonPath('message', $sentence)->assertJsonPath('problems', ['temperature' => [$sentence]]);
            $this->changeModel('gpt-x', ['temperature' => 1])->assertStatus(422)->assertJsonPath('message', $sentence);
            $this->assertSame(['claude-a', 'gpt-x'], array_keys($this->modelRows()));
        } finally {
            Model::preventAccessingMissingAttributes(false);
            $this->putOptionsMigrationBack();
        }
    }
}
