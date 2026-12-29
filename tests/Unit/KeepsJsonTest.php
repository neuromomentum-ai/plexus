<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A model's JSON columns keep a zero fraction and write a declared empty map as an object. */
class KeepsJsonTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('keeps_json_rows', function (Blueprint $table) {
            $table->id();
            $table->json('doc')->nullable();
            $table->longText('text_doc')->nullable();
            $table->longText('as_json')->nullable();
            $table->longText('plain')->nullable();
            $table->longText('as_collection')->nullable();
            $table->longText('as_object')->nullable();
            $table->longText('as_encrypted')->nullable();
            $table->longText('as_unmapped_collection')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('keeps_json_rows');
        parent::tearDown();
    }

    private function raw(Model $row, string $column): mixed
    {
        return json_decode((string) DB::table('keeps_json_rows')->where('id', $row->id)->value($column), false);
    }

    private function rawText(Model $row, string $column): string
    {
        return (string) DB::table('keeps_json_rows')->where('id', $row->id)->value($column);
    }

    // Fails without: an empty array or a map read as a JSON object, and a list, a text or null as none.
    public function test_an_object_once_decoded_is_an_empty_array_or_a_map()
    {
        $this->assertTrue(Json::isObject([]));
        $this->assertTrue(Json::isObject(['a' => 1]));
        foreach ([[1], 'x', null] as $other) {
            $this->assertFalse(Json::isObject($other));
        }
    }

    public function test_objects_at_writes_an_empty_array_at_a_path_as_an_object()
    {
        $value = Json::objectsAt(['a' => [], 'l' => [], 'n' => ['x' => []]], ['$', 'a', 'n.*']);

        $this->assertSame('{"a":{},"l":[],"n":{"x":{}}}', json_encode($value));
    }

    public function test_objects_at_the_value_itself()
    {
        $this->assertSame('{}', json_encode(Json::objectsAt([], ['$'])));
        $this->assertSame('[]', json_encode(Json::objectsAt([], [])));
    }

    public function test_objects_at_leaves_a_non_empty_list_at_a_map_path_a_list()
    {
        $value = ['a' => [1, 2], 'b' => ['k' => 1]];

        $this->assertSame($value, Json::objectsAt($value, ['a', 'b', '$']));
    }

    public function test_objects_at_is_idempotent_for_encoding()
    {
        $once = Json::objectsAt(['a' => [], 'n' => ['x' => []]], ['a', 'n.*']);

        $this->assertSame(json_encode($once), json_encode(Json::objectsAt($once, ['a', 'n.*'])));
    }

    public function test_objects_at_matches_a_position_exactly_and_keeps_order_and_values()
    {
        $value = ['z' => ['q' => []], 'a' => 1.0, 'm' => [[]], 'k' => [[], []]];
        $result = Json::objectsAt($value, ['z', 'm.*']);

        $this->assertSame(['z', 'a', 'm', 'k'], array_keys($result));
        $this->assertSame(['q' => []], $result['z']);
        $this->assertSame(1.0, $result['a']);
        $this->assertSame([[], []], $result['k']);
        $this->assertInstanceOf(\stdClass::class, $result['m'][0]);
        $this->assertSame('{"z":{"q":[]},"a":1.0,"m":[{}],"k":[[],[]]}', json_encode($result, JSON_PRESERVE_ZERO_FRACTION));
    }

    public function test_objects_at_never_descends_into_or_alters_an_object_given()
    {
        $given = new \stdClass;
        $given->inner = [];
        $result = Json::objectsAt(['a' => $given], ['a', 'a.inner', 'a.*']);

        $this->assertSame($given, $result['a']);
        $this->assertSame([], $given->inner);
    }

    public function test_the_trait_keeps_a_zero_fraction_and_writes_a_declared_empty_map_as_an_object()
    {
        $row = KeepsJsonRow::create(['doc' => ['f' => 1.0, 'i' => 1, 'e' => 1e2, 'm' => [], 'l' => []]]);

        $raw = $this->raw($row, 'doc');
        $this->assertTrue(is_float($raw->f));
        $this->assertSame(1.0, $raw->f);
        $this->assertTrue(is_int($raw->i));
        $this->assertTrue(is_float($raw->e));
        $this->assertSame(100.0, $raw->e);
        $this->assertInstanceOf(\stdClass::class, $raw->m);
        $this->assertSame([], $raw->l);

        $back = KeepsJsonRow::find($row->id)->doc;
        $this->assertSame(1.0, $back['f']);
        $this->assertSame(1, $back['i']);
        $this->assertSame(100.0, $back['e']);
        $this->assertSame([], $back['m']);
    }

    public function test_the_trait_does_not_depend_on_the_column_type()
    {
        $row = KeepsJsonRow::create(['text_doc' => ['f' => 2.0, 'm' => []]]);

        $raw = $this->raw($row, 'text_doc');
        $this->assertSame(2.0, $raw->f);
        $this->assertInstanceOf(\stdClass::class, $raw->m);
    }

    public function test_the_json_cast_behaves_like_the_array_cast()
    {
        $row = KeepsJsonRow::create(['as_json' => ['f' => 3.0, 'm' => [], 'l' => []]]);

        $raw = $this->raw($row, 'as_json');
        $this->assertSame(3.0, $raw->f);
        $this->assertInstanceOf(\stdClass::class, $raw->m);
        $this->assertSame([], $raw->l);
        $this->assertSame(['f' => 3.0, 'm' => [], 'l' => []], KeepsJsonRow::find($row->id)->as_json);
    }

    public function test_a_column_with_no_map_entry_keeps_floats_and_leaves_an_empty_array()
    {
        $row = KeepsJsonRow::create(['plain' => ['f' => 1.0, 'm' => []]]);

        $raw = $this->raw($row, 'plain');
        $this->assertSame(1.0, $raw->f);
        $this->assertSame([], $raw->m);
        $row->plain = [];
        $row->save();
        $this->assertSame('[]', $this->rawText($row, 'plain'));
    }

    public function test_a_model_without_the_constant_works()
    {
        $row = KeepsJsonBareRow::create(['doc' => ['f' => 1.0, 'm' => []]]);

        $raw = $this->raw($row, 'doc');
        $this->assertSame(1.0, $raw->f);
        $this->assertSame([], $raw->m);
    }

    public function test_an_object_given_by_the_caller_is_stored_as_an_object()
    {
        $row = KeepsJsonRow::create(['doc' => ['m' => new \stdClass, 'f' => 1.0]]);

        $raw = $this->raw($row, 'doc');
        $this->assertInstanceOf(\stdClass::class, $raw->m);
        $this->assertSame(1.0, $raw->f);
    }

    public function test_a_collection_given_to_the_attribute_is_not_walked_but_keeps_its_zero_fraction()
    {
        $row = KeepsJsonRow::create(['doc' => collect(['f' => 1.0, 'm' => []])]);

        $raw = $this->raw($row, 'doc');
        $this->assertSame(1.0, $raw->f);
        $this->assertSame([], $raw->m);
    }

    public function test_the_arrow_form_writes_a_declared_empty_map_as_an_object_and_keeps_a_fraction()
    {
        $row = KeepsJsonRow::create(['doc' => ['a' => 1, 'm' => [1]]]);

        $row->update(['doc->m' => []]);
        $this->assertInstanceOf(\stdClass::class, $this->raw($row, 'doc')->m);

        $row->update(['doc->f' => 1.0]);
        $raw = $this->raw($row, 'doc');
        $this->assertSame(1.0, $raw->f);
        $this->assertInstanceOf(\stdClass::class, $raw->m);
    }

    public function test_the_arrow_form_keeps_the_other_declared_maps_objects_and_walks_nested_paths()
    {
        DB::table('keeps_json_rows')->insert(['doc' => '{"m":{},"n":1}']);
        $row = KeepsJsonRow::first();

        $row->update(['doc->n' => 2]);
        $raw = $this->raw($row, 'doc');
        $this->assertSame(2, $raw->n);
        $this->assertInstanceOf(\stdClass::class, $raw->m);

        $row->update(['doc->a->b' => []]);
        $this->assertInstanceOf(\stdClass::class, $this->raw($row, 'doc')->a->b);

        // An object the caller gives is kept; a later arrow write reads the column back as arrays, as Laravel does.
        $row->update(['doc->u' => new \stdClass]);
        $this->assertInstanceOf(\stdClass::class, $this->raw($row, 'doc')->u);
        $row->update(['doc->l' => []]);
        $this->assertSame([], $this->raw($row, 'doc')->l);
    }

    public function test_the_arrow_form_of_a_column_the_trait_does_not_keep_is_left_to_the_parent()
    {
        $row = KeepsJsonRow::create(['as_collection' => ['a' => 1]]);

        $row->update(['as_collection->f' => 1.0, 'as_collection->m' => []]);

        $this->assertSame('{"a":1,"f":1,"m":[]}', $this->rawText($row, 'as_collection'));
    }

    public function test_a_stored_empty_list_at_a_map_becomes_an_object_when_another_key_changes_and_is_not_sent_alone()
    {
        DB::table('keeps_json_rows')->insert(['doc' => '{"a":1,"m":[]}']);
        $row = KeepsJsonRow::first();

        $row->doc = ['a' => 1, 'm' => []];
        $this->assertFalse($row->isDirty('doc'));
        $row->save();
        $this->assertSame([], $this->raw($row, 'doc')->m);

        $row->doc = ['a' => 2, 'm' => []];
        $this->assertTrue($row->isDirty('doc'));
        $row->save();
        $raw = $this->raw($row, 'doc');
        $this->assertSame(2, $raw->a);
        $this->assertInstanceOf(\stdClass::class, $raw->m);
    }

    public function test_a_save_of_the_decoded_value_is_not_dirty()
    {
        $row = KeepsJsonRow::create(['doc' => ['f' => 1.0, 'm' => []]]);
        $row = KeepsJsonRow::find($row->id);

        $row->doc = $row->doc;
        $this->assertFalse($row->isDirty('doc'));
    }

    public function test_assigning_an_empty_array_over_a_stored_empty_object_is_not_dirty()
    {
        $row = KeepsJsonRow::create(['doc' => ['m' => []]]);
        $row = KeepsJsonRow::find($row->id);

        $row->doc = ['m' => []];
        $this->assertFalse($row->isDirty('doc'));
    }

    public function test_assigning_an_int_over_a_stored_float_is_dirty()
    {
        $row = KeepsJsonRow::create(['doc' => ['n' => 2.0]]);
        $row = KeepsJsonRow::find($row->id);

        $row->doc = ['n' => 2];
        $this->assertTrue($row->isDirty('doc'));
        $row->save();
        // MySQL's native JSON compares 2 and 2.0 as equal and leaves the stored value as it is (the UPDATE changes no
        // row), so there the flip is asked of the database but not stored; the others store the int.
        if (! $this->databaseComparesNumbersByValue()) {
            $this->assertTrue(is_int($this->raw($row, 'doc')->n));
        } else {
            $this->assertEquals(2, $this->raw($row, 'doc')->n);
        }
    }

    /** On MySQL 8.4 a row is written only when a value in it changes, which decides whether a flip is stored there. */
    public function test_on_real_mysql_a_change_of_a_numbers_type_alone_changes_no_row_and_takes_when_another_column_changes_with_it()
    {
        if (! $this->databaseComparesNumbersByValue()) {
            $this->markTestSkipped('Only real MySQL compares numbers by value in its JSON type.');
        }
        $row = KeepsJsonRow::create(['doc' => ['n' => 2], 'plain' => 'a']);
        $rows = fn () => DB::table('keeps_json_rows')->where('id', $row->id);

        $this->assertSame(0, $rows()->update(['doc' => '{"n":2.0}']));
        $this->assertSame(2, $this->raw($row, 'doc')->n);

        $this->assertSame(1, $rows()->update(['doc' => '{"n":2.0}', 'plain' => 'b']));
        $this->assertSame(2.0, $this->raw($row, 'doc')->n);

        // A column that holds the number itself is the same.
        $rows()->update(['doc' => '15.0']);
        $this->assertSame(0, $rows()->update(['doc' => '15']));
        $this->assertSame(15.0, $this->raw($row, 'doc'));
        $this->assertSame(1, $rows()->update(['doc' => '15', 'plain' => 'c']));
        $this->assertSame(15, $this->raw($row, 'doc'));
    }

    /** The text without the spaces MySQL's JSON type puts between tokens; none of these values holds one. */
    private function compactText(Model $row, string $column): string
    {
        return str_replace(' ', '', $this->rawText($row, $column));
    }

    public function test_a_model_naming_its_kept_columns_leaves_the_others_as_eloquent_has_them()
    {
        $row = KeepsJsonNamedRow::create(['doc' => ['f' => 1.0, 'm' => []], 'text_doc' => ['f' => 1.0, 'm' => []]]);

        $this->assertSame('{"f":1.0,"m":{}}', $this->compactText($row, 'doc'));
        $this->assertSame('{"f":1,"m":[]}', $this->compactText($row, 'text_doc'));

        $row->update(['doc->p' => 2.0, 'doc->q' => [], 'text_doc->p' => 2.0, 'text_doc->q' => []]);

        $this->assertSame('{"f":1.0,"m":{},"p":2.0,"q":{}}', $this->compactText($row, 'doc'));
        $this->assertSame('{"f":1,"m":[],"p":2,"q":[]}', $this->compactText($row, 'text_doc'));
    }

    public function test_a_column_that_keeps_no_fraction_stores_a_whole_float_as_an_integer_and_its_maps_as_objects()
    {
        $row = KeepsNoFractionRow::create(['doc' => ['n' => 1.0, 'inner' => []], 'text_doc' => []]);

        $raw = $this->raw($row, 'doc');
        $this->assertTrue(is_int($raw->n));
        $this->assertSame(1, $raw->n);
        $this->assertInstanceOf(\stdClass::class, $raw->inner);
        $this->assertSame('{}', $this->rawText($row, 'text_doc'));
        $this->assertSame(1, KeepsNoFractionRow::find($row->id)->doc['n']);
    }

    public function test_the_arrow_form_of_a_column_that_keeps_no_fraction_does_the_same()
    {
        $row = KeepsNoFractionRow::create(['doc' => ['n' => 1, 'inner' => [1]]]);

        $row->update(['doc->n' => 2.0]);
        $raw = $this->raw($row, 'doc');
        $this->assertTrue(is_int($raw->n));
        $this->assertSame(2, $raw->n);

        $row->update(['doc->inner' => []]);
        $raw = $this->raw($row, 'doc');
        $this->assertInstanceOf(\stdClass::class, $raw->inner);
        $this->assertSame(2, $raw->n);
    }

    public function test_the_models_other_columns_still_keep_a_fraction()
    {
        $row = KeepsNoFractionRow::create(['doc' => ['n' => 1.0], 'as_json' => ['n' => 1.0, 'm' => []]]);

        $raw = $this->raw($row, 'as_json');
        $this->assertTrue(is_float($raw->n));
        $this->assertSame(1.0, $raw->n);
        $this->assertInstanceOf(\stdClass::class, $raw->m);

        $row->update(['as_json->k' => 3.0]);
        $this->assertSame(3.0, $this->raw($row, 'as_json')->k);
    }

    public function test_the_other_casts_are_left_as_the_parent_has_them()
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $row = KeepsJsonRow::create([
            'as_collection' => ['f' => 1.0, 'm' => []],
            'as_object' => ['f' => 1.0, 'm' => []],
            'as_encrypted' => ['f' => 1.0, 'm' => []],
        ]);

        $this->assertSame('{"f":1,"m":[]}', $this->rawText($row, 'as_collection'));
        $this->assertSame('{"f":1,"m":[]}', $this->rawText($row, 'as_object'));
        $stored = $this->rawText($row, 'as_encrypted');
        $this->assertStringNotContainsString('"f"', $stored);
        $this->assertSame('{"f":1,"m":[]}', Crypt::decryptString($stored));
    }
}

class KeepsJsonRow extends Model
{
    use KeepsJson;

    protected $table = 'keeps_json_rows';

    public $timestamps = false;

    protected $guarded = [];

    protected const JSON_MAPS = [
        'doc' => ['$', 'm', 'a.b'],
        'text_doc' => ['m'],
        'as_json' => ['m'],
        'as_collection' => ['m'],
        'as_object' => ['m'],
        'as_encrypted' => ['m'],
    ];

    protected function casts(): array
    {
        return [
            'doc' => 'array',
            'text_doc' => 'array',
            'as_json' => 'json',
            'plain' => 'array',
            'as_collection' => 'collection',
            'as_object' => 'object',
            'as_encrypted' => 'encrypted:array',
        ];
    }
}

class KeepsJsonBareRow extends Model
{
    use KeepsJson;

    protected $table = 'keeps_json_rows';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['doc' => 'array'];
}

class KeepsJsonNamedRow extends KeepsJsonRow
{
    protected const JSON_MAPS = ['doc' => ['$', 'm', 'q'], 'text_doc' => ['$', 'm', 'q']];

    protected function keptJsonColumns(): ?array
    {
        return ['doc'];
    }
}

class KeepsNoFractionRow extends Model
{
    use KeepsJson;

    protected $table = 'keeps_json_rows';

    public $timestamps = false;

    protected $guarded = [];

    protected const JSON_MAPS = ['doc' => ['inner'], 'text_doc' => ['$'], 'as_json' => ['m']];

    protected function casts(): array
    {
        return ['doc' => 'array', 'text_doc' => 'array', 'as_json' => 'array'];
    }

    protected function keepsZeroFraction(string $key): bool
    {
        return $key !== 'doc' && $key !== 'text_doc';
    }
}
