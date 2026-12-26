<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use JsonException;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\Order;
use NeuroMomentum\Plexus\Tests\Support\OrderPaid;
use NeuroMomentum\Plexus\Tests\Support\OrdersTable;
use NeuroMomentum\Plexus\Tests\Support\WithoutChainMigration;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Fired;
use NeuroMomentum\Plexus\Triggers\Firings;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use UnexpectedValueException;

/** What is captured of a registered record's or event's firing, and when it is handled. */
class FiringCaptureTest extends TestCase
{
    use ClosureFlow;
    use OrdersTable;
    use RefreshDatabase;
    use WithoutChainMigration;

    /** @var list<Fired> what handle() was given, in order */
    private array $handled = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeOrdersTable();
        $this->handling(function (Fired $fired) {
            $this->handled[] = $fired;
        });
        // A connection RefreshDatabase opens no transaction on: one opened there is the outermost.
        config(['database.connections.another' => config('database.connections.'.config('database.default'))]);
    }

    /**
     * Puts a Firings whose handle() is $handle in the place of the one the provider binds, for its lifetime. The end of
     * a run, which is no source of the host's, is left out.
     */
    private function handling(Closure $handle): void
    {
        $this->app->extend(Firings::class, fn () => new class($handle) extends Firings
        {
            public function __construct(private readonly Closure $handle) {}

            public function handle(Fired $fired): array
            {
                if ($fired->kind !== StartedBy::FLOW) {
                    ($this->handle)($fired);
                }

                return [];
            }
        });
    }

    private function order(array $attributes = []): Order
    {
        return Order::create($attributes + ['status' => 'open', 'total' => 10]);
    }

    private function inTransaction(Closure $work): mixed
    {
        return DB::connection()->transaction($work);
    }

    /** @return list<string> the first two words of each statement $work sends */
    private function statements(Closure $work): array
    {
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = implode(' ', array_slice(explode(' ', $query->sql), 0, 2));
        });
        $work();

        return $statements;
    }

    /** @return list<array{0: class-string<\Throwable>, 1: string}> what was reported to the faked handler */
    private function reported(): array
    {
        return array_map(fn (\Throwable $error) => [$error::class, $error->getMessage()], Exceptions::reported());
    }

    /** @return list<array<string, mixed>> the fields of each firing handled */
    private function fields(): array
    {
        return array_map(fn (Fired $fired) => $fired->input['fields'], $this->handled);
    }

    // Fails without: Listening::record() listening to each of the three events
    public function test_a_created_an_updated_and_a_deleted_record_are_each_heard_once(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);

        $order = $this->order();
        $order->update(['status' => 'paid']);
        $order->delete();

        $key = (string) $order->getKey();
        $this->assertSame([
            ['record', 'orders', 'created', $key, null],
            ['record', 'orders', 'updated', $key, null],
            ['record', 'orders', 'deleted', $key, null],
        ], array_map(fn (Fired $fired) => [$fired->kind, $fired->source, $fired->event, $fired->subject, $fired->origin], $this->handled));
    }

    // Fails without: the fields read by the source's list of them
    public function test_only_the_registered_fields_are_captured(): void
    {
        $this->plexus()->record('orders', Order::class, ['id', 'status', 'total']);

        $order = $this->order(['note' => 'Call first', 'secret' => 'S-1']);

        $this->assertSame([
            'record' => 'orders',
            'event' => 'created',
            'key' => (string) $order->getKey(),
            'fields' => ['id' => $order->getKey(), 'status' => 'open', 'total' => 10],
            'changed' => [],
        ], $this->handled[0]->input);
    }

    // Fails without: a record's fields read by their names alone, whatever types the application gave them
    public function test_a_record_registered_with_types_captures_what_one_registered_without_them_does(): void
    {
        $this->plexus()->record('typed', Order::class, ['id' => 'integer', 'status' => 'string', 'total']);
        $this->plexus()->record('plain', Order::class, ['id', 'status', 'total']);

        $order = $this->order();

        $inputs = [];
        foreach ($this->handled as $fired) {
            $inputs[$fired->source] = array_diff_key($fired->input, ['record' => true]);
        }
        ksort($inputs);
        $this->assertSame(['plain', 'typed'], array_keys($inputs));
        $this->assertSame(['id' => $order->getKey(), 'status' => 'open', 'total' => 10], $inputs['typed']['fields']);
        $this->assertSame($inputs['plain'], $inputs['typed']);
    }

    // Fails without: getAttribute(), and what it answers written as JSON with a whole float's fraction kept
    public function test_a_field_is_read_as_the_application_reads_it(): void
    {
        $now = $this->freezeSecond();
        $this->plexus()->record('orders', ReadOrder::class, ['created_at', 'label', 'secret', 'status', 'total']);

        ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 12, 'secret' => 'S-1']);

        $this->assertSame([[
            'created_at' => $now->toJSON(),
            'label' => 'Order paid',
            'secret' => 'S-1',
            'status' => 'paid',
            'total' => 12.0,
        ]], $this->fields());
    }

    // Fails without: wasChanged() asked for an update alone (a deleted record still says what its last save changed)
    public function test_changed_lists_the_registered_fields_that_changed_in_this_save(): void
    {
        $this->plexus()->record('orders', Order::class, ['status', 'total']);

        $order = $this->order();
        $order->update(['status' => 'paid', 'note' => 'Call first']);
        $order->delete();

        $this->assertSame([[], ['status'], []], array_map(fn (Fired $fired) => $fired->input['changed'], $this->handled));
    }

    // Fails without: `changed` asked of wasChanged(), which knows the columns alone
    public function test_an_accessor_whose_value_changed_is_not_among_the_changed_fields(): void
    {
        $order = ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]);
        $this->plexus()->record('orders', ReadOrder::class, ['price', 'total']);

        $order->update(['total' => 2]);

        $this->assertSame([['price' => '2 EUR', 'total' => 2.0]], $this->fields());
        $this->assertSame(['total'], $this->handled[0]->input['changed']);
    }

    // Fails without: a date written by its own JSON, which is in UTC whatever the application's timezone
    public function test_a_date_goes_out_in_utc(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Vilnius');
        $this->plexus()->record('orders', ReadOrder::class, ['created_at']);

        try {
            ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1, 'created_at' => '2026-12-14 00:00:00']);
        } finally {
            date_default_timezone_set($zone);
        }

        $this->assertSame([['created_at' => '2026-12-13T22:00:00.000000Z']], $this->fields());
    }

    // Fails without: the copy keeping what Laravel guards against lazy loading, a record loaded together with others
    public function test_where_lazy_loading_is_prevented_a_relation_is_read_only_of_a_record_loaded_alone(): void
    {
        Exceptions::fake();
        ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]);
        ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]);
        $this->plexus()->record('orders', ReadOrder::class, ['customers_customer']);
        Model::preventLazyLoading();

        try {
            ReadOrder::query()->orderBy('id')->firstOrFail()->update(['total' => 2]);
            ReadOrder::query()->orderBy('id')->get()->last()->update(['total' => 2]);
            $byCursor = ReadOrder::query()->orderBy('id')->cursor()->first();
            $byCursor->update(['total' => 3]);
        } finally {
            Model::preventLazyLoading(false);
        }

        // Newer versions of Laravel guard a record read by cursor() too.
        $refused = $byCursor->preventsLazyLoading ? 2 : 1;
        $this->assertSame(array_fill(0, 3 - $refused, ['customers_customer' => 'paid']), $this->fields());
        $this->assertSame(array_fill(0, $refused, LazyLoadingViolationException::class), array_column($this->reported(), 0));
    }

    // Fails without: the fields of a deleted record read from the model, whose row is gone
    public function test_a_deleted_records_fields_are_as_it_held_them(): void
    {
        $order = $this->order(['status' => 'paid']);
        $this->plexus()->record('orders', Order::class, ['id', 'status']);

        $order->delete();

        $this->assertSame([['id' => $order->getKey(), 'status' => 'paid']], $this->fields());
    }

    /** @return array<string, array{0: string}> */
    public static function relations(): array
    {
        return ['one the class declares' => ['customer'], 'one set on the record' => ['pivot'], 'one an accessor answers' => ['buyer'], 'several an accessor answers' => ['buyers']];
    }

    // Fails without: a relation refused before it is read, and a model or a collection of them after
    #[DataProvider('relations')]
    public function test_a_relation_among_the_fields_fails_the_firing_with_a_report_and_the_save_goes_on(string $relation): void
    {
        Exceptions::fake();
        $this->plexus()->record('orders', ReadOrder::class, ['id', $relation]);
        $order = new ReadOrder(['status' => OrderStatus::Paid, 'total' => 1]);
        $order->setRelation('pivot', new Order(['secret' => 'S-1']));

        $statements = $this->statements(fn () => $order->save());

        $this->assertSame(['insert into'], $statements);
        $this->assertTrue($order->exists);
        $this->assertSame([], $this->handled);
        $this->assertSame([[UnexpectedValueException::class, "The field {$relation} of the record orders is a relation: only a value can go into a run."]], $this->reported());
    }

    // Fails without: an attribute the model holds read before its method of that name is taken for a relation
    public function test_a_column_that_shares_its_name_with_a_method_is_a_field_as_any_other(): void
    {
        $this->plexus()->record('orders', ReadOrder::class, ['note']);

        ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1, 'note' => 'Call first']);

        $this->assertSame([['note' => 'Call first']], $this->fields());
    }

    // Fails without: the fields read from a copy of the model (the relation an accessor reads is loaded on the host's)
    public function test_a_relation_an_accessor_reads_is_not_loaded_on_the_hosts_own_record(): void
    {
        $this->plexus()->record('orders', ReadOrder::class, ['customers_customer']);

        $order = ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]);

        $this->assertSame([['customers_customer' => 'paid']], $this->fields());
        $this->assertFalse($order->relationLoaded('customer'));
    }

    // Fails without: the copy made without its relations, which are the very objects the host holds
    public function test_a_relation_read_through_one_the_host_has_loaded_is_not_loaded_on_the_hosts(): void
    {
        $order = ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1])->load('customer');
        $this->plexus()->record('orders', ReadOrder::class, ['customers_customer']);

        $order->update(['total' => 2]);

        $this->assertSame([['customers_customer' => 'paid']], $this->fields());
        $this->assertSame([], $order->customer->getRelations());
    }

    // Fails without: the copy's autoloading put off (the callback it keeps loads the relation on the host's record)
    public function test_a_relation_an_accessor_reads_is_not_autoloaded_on_the_hosts_own_record(): void
    {
        $order = ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1])->withRelationshipAutoloading();
        $this->plexus()->record('orders', ReadOrder::class, ['customers_customer']);

        $order->update(['total' => 2]);

        $this->assertSame([['customers_customer' => 'paid']], $this->fields());
        $this->assertFalse($order->relationLoaded('customer'));
    }

    // Fails without: the fields read from a copy of the model (an object a cast made is written back over its columns)
    public function test_a_cast_over_two_columns_does_not_undo_what_the_host_sets_after_the_save(): void
    {
        $this->plexus()->record('orders', ReadOrder::class, ['remarks']);

        $order = ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1, 'note' => 'first', 'secret' => 'S-1']);
        $order->note = 'second';
        $order->save();

        $this->assertSame('second', $order->fresh()->note);
        $this->assertSame(['first', 'second'], array_column(array_column($this->fields(), 'remarks'), 'note'));
    }

    // Fails without: the capture made inside without() (an accessor that saves its own record would be read endlessly)
    public function test_a_save_made_by_reading_a_field_is_not_heard(): void
    {
        $this->plexus()->record('orders', ReadOrder::class, ['readings']);

        ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]);

        $this->assertSame([['readings' => 2]], $this->fields());
    }

    // Fails without: the copy letting go the objects the host's casts made (one may hold the host's own record)
    public function test_an_object_a_cast_made_for_the_host_loads_nothing_on_the_hosts_own_record(): void
    {
        $order = ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]);
        $order->getAttribute('summary');
        $this->plexus()->record('orders', ReadOrder::class, ['summary']);

        $order->update(['total' => 2]);

        $this->assertSame([['summary' => ['customer' => 'paid']]], $this->fields());
        $this->assertFalse($order->relationLoaded('customer'));
    }

    /** @return array<string, array{0: string, 1: class-string<\Throwable>, 2: string}> */
    public static function unreadable(): array
    {
        return [
            'a number JSON cannot hold' => ['endless', JsonException::class, 'Inf and NaN cannot be JSON encoded'],
            'a text that is not UTF-8' => ['broken', JsonException::class, 'Malformed UTF-8 characters, possibly incorrectly encoded'],
            'an accessor that throws' => ['failing', RuntimeException::class, 'No label.'],
        ];
    }

    // Fails without: the catch around each source's capture
    #[DataProvider('unreadable')]
    public function test_a_field_that_cannot_be_read_is_reported_and_the_classes_other_sources_go_on(string $field, string $error, string $message): void
    {
        Exceptions::fake();
        $this->plexus()->record('first', ReadOrder::class, [$field]);
        $this->plexus()->record('second', ReadOrder::class, ['id']);

        $order = ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]);

        $this->assertTrue($order->exists);
        $this->assertSame(['second'], array_map(fn (Fired $fired) => $fired->source, $this->handled));
        $this->assertSame([[$error, $message]], $this->reported());
    }

    // Fails without: asJsonHolds() throwing anew, its own argument marked as sensitive
    public function test_a_text_that_json_cannot_hold_is_not_in_the_trace_of_the_report(): void
    {
        Exceptions::fake();
        $this->plexus()->record('orders', Order::class, ['secret']);
        $arguments = ini_set('zend.exception_ignore_args', '0');

        try {
            event('eloquent.created: '.Order::class, [new Order(['secret' => "SECRET-4711\xB1"])]);
        } finally {
            ini_set('zend.exception_ignore_args', $arguments);
        }

        $this->assertSame([[JsonException::class, 'Malformed UTF-8 characters, possibly incorrectly encoded']], $this->reported());
        $this->assertStringNotContainsString('SECRET-4711', (string) Exceptions::reported()[0]);
    }

    // Fails without: what the reading of a field throws caught in hear()
    public function test_a_record_loaded_without_a_registered_field_is_reported_where_the_application_prevents_it(): void
    {
        $this->order();
        $this->plexus()->record('orders', Order::class, ['status', 'total']);
        Exceptions::fake();
        Model::preventAccessingMissingAttributes();

        try {
            Order::query()->select('id', 'status')->sole()->update(['status' => 'paid']);
        } finally {
            Model::preventAccessingMissingAttributes(false);
        }

        $this->assertSame('paid', Order::sole()->status);
        $this->assertSame([], $this->handled);
        $this->assertSame([MissingAttributeException::class], array_column($this->reported(), 0));
    }

    // Fails without: the record's key written as JSON where it is captured
    public function test_a_key_that_json_cannot_hold_is_reported_at_the_event(): void
    {
        Exceptions::fake();
        $this->plexus()->record('orders', Order::class, ['status']);
        $order = (new Order(['status' => 'open']))->setKeyType('string')->setIncrementing(false);
        $order->id = "\xB1\x31";

        event('eloquent.created: '.Order::class, [$order]);

        $this->assertSame([], $this->handled);
        $this->assertSame([JsonException::class], array_column($this->reported(), 0));
    }

    // Fails without: the catch around the whole of hear()
    public function test_a_fault_outside_any_source_is_reported_and_never_reaches_the_save(): void
    {
        Exceptions::fake();
        $this->plexus()->record('orders', Order::class, ['id']);
        $this->app->bind(Playing::class, fn () => throw new RuntimeException('No one to ask.'));

        $this->assertTrue($this->order()->exists);

        $this->assertSame([[RuntimeException::class, 'No one to ask.']], $this->reported());
    }

    // Fails without: every source of the class asked
    public function test_two_sources_of_one_class_are_each_fired(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);
        $this->plexus()->record('totals', Order::class, ['total']);

        $this->order();

        $this->assertSame([['orders', ['status' => 'open']], ['totals', ['total' => 10]]], array_map(fn (Fired $fired) => [$fired->source, $fired->input['fields']], $this->handled));
    }

    // Fails without: the event's name ending in the registered class
    public function test_a_subclass_is_not_heard_under_its_parents_source(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);

        ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]);

        $this->assertSame([], $this->handled);
    }

    // Fails without: Listening keeping the classes it listens to, of records and of events
    public function test_a_source_registered_twice_is_heard_once(): void
    {
        foreach ([1, 2] as $time) {
            $this->plexus()->record('orders', Order::class, ['id']);
            $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);
        }

        event(new OrderPaid($this->order(), 12.5));

        $this->assertSame(['orders', 'order-paid'], array_map(fn (Fired $fired) => $fired->source, $this->handled));
    }

    // Fails without: the listeners attached by the event's name (Order::created() attaches none without a dispatcher)
    public function test_a_source_registered_before_models_have_a_dispatcher_is_heard(): void
    {
        Model::unsetEventDispatcher();
        try {
            $this->plexus()->record('orders', Order::class, ['id']);
        } finally {
            Model::setEventDispatcher($this->app['events']);
        }

        $this->order();

        $this->assertCount(1, $this->handled);
    }

    // Fails without: a class named to the dispatcher as a string, with nothing asked of the class
    public function test_naming_a_class_that_is_not_there_neither_fails_nor_looks_for_it(): void
    {
        $sought = [];
        $autoloader = function (string $class) use (&$sought) {
            $sought[] = $class;
        };
        spl_autoload_register($autoloader, prepend: true);

        try {
            $this->plexus()->record('ghosts', 'App\\Models\\Ghost', ['id']);
            $this->plexus()->event('haunted', 'App\\Events\\Haunted', fn () => []);
        } finally {
            spl_autoload_unregister($autoloader);
        }

        $this->assertSame([], array_intersect(['App\\Models\\Ghost', 'App\\Events\\Haunted'], $sought));
    }

    // Fails without: Listening::event() and ofEvent()
    public function test_a_raised_event_is_fired_with_what_its_closure_answers(): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['order' => $event->order->getKey(), 'total' => $event->total]);
        $order = $this->order();

        event(new OrderPaid($order, 12.0));

        $this->assertCount(1, $this->handled);
        $fired = $this->handled[0];
        $this->assertSame(['event', 'order-paid', null, null, null], [$fired->kind, $fired->source, $fired->event, $fired->subject, $fired->origin]);
        $this->assertSame(['event' => 'order-paid', 'fields' => ['order' => $order->getKey(), 'total' => 12.0]], $fired->input);
    }

    // Fails without: the sources asked by the class listened to, and not by the event's own
    public function test_an_event_is_heard_under_an_interface_it_implements(): void
    {
        $this->plexus()->event('counted', \Countable::class, fn (\Countable $event) => ['count' => count($event)]);

        event(new \ArrayObject([7, 7]));

        $this->assertSame([['count' => 2]], $this->fields());
    }

    /** @return array<string, array{0: Closure, 1: class-string<\Throwable>, 2: string}> */
    public static function faultyClosures(): array
    {
        $sentence = 'The event order-paid must answer its fields as an array.';

        return [
            'one that throws' => [fn () => throw new RuntimeException('No such order.'), RuntimeException::class, 'No such order.'],
            'one that answers no array' => [fn () => collect(['total' => 1]), UnexpectedValueException::class, $sentence],
            'one that answers what JSON cannot hold' => [fn () => ['total' => INF], UnexpectedValueException::class, $sentence],
        ];
    }

    // Fails without: what the capture of an event throws caught in hear()
    #[DataProvider('faultyClosures')]
    public function test_a_closure_that_throws_or_answers_no_array_is_reported_and_the_events_other_listeners_are_called(Closure $fields, string $class, string $message): void
    {
        Exceptions::fake();
        $this->plexus()->event('order-paid', OrderPaid::class, $fields);
        Event::listen(OrderPaid::class, fn () => 'Heard.');

        $answers = event(new OrderPaid($this->order(), 12.5));

        $this->assertSame([null, 'Heard.'], $answers);
        $this->assertSame([], $this->handled);
        $this->assertSame([[$class, $message]], $this->reported());
    }

    /** Registers the event with $subject and raises it once, of a paid order; answers what the listeners answered. */
    private function paidWithSubject(Closure $subject): array
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total], subject: $subject);

        return event(new OrderPaid($this->order(['status' => 'paid']), 12.5));
    }

    /** @return array<string, array{0: Closure, 1: ?string}> */
    public static function subjects(): array
    {
        return [
            'a whole number' => [fn () => 4711, '4711'],
            'a whole number below zero' => [fn () => -7, '-7'],
            'zero' => [fn () => 0, '0'],
            'a zero as a string' => [fn () => '0', '0'],
            'a string of the event' => [fn (OrderPaid $event) => $event->order->status, 'paid'],
            'a string with a space at each end' => [fn () => ' paid ', ' paid '],
            'a string of 191 characters, each of two bytes' => [fn () => str_repeat('ą', 191), str_repeat('ą', 191)],
            'null' => [fn () => null, null],
        ];
    }

    // Fails without: the source's subject closure called with the event, and a whole number kept as a string
    #[DataProvider('subjects')]
    public function test_an_events_subject_is_what_its_closure_answers(Closure $subject, ?string $kept): void
    {
        $this->paidWithSubject($subject);

        $this->assertCount(1, $this->handled);
        $this->assertSame($kept, $this->handled[0]->subject);
        $this->assertSame(['event' => 'order-paid', 'fields' => ['total' => 12.5]], $this->handled[0]->input);
    }

    // Fails without: a source with no subject closure giving null
    public function test_an_event_without_a_subject_closure_has_none(): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);

        event(new OrderPaid($this->order(), 12.5));

        $this->assertSame([null], array_map(fn (Fired $fired) => $fired->subject, $this->handled));
    }

    /** @return array<string, array{0: Closure, 1: class-string<\Throwable>, 2: string}> */
    public static function faultySubjects(): array
    {
        $sentence = 'The event order-paid must answer its subject as a string of 1 to 191 characters, a whole number or null.';

        return [
            'an array' => [fn () => ['id' => 7], UnexpectedValueException::class, $sentence],
            'a number with a fraction' => [fn () => 7.5, UnexpectedValueException::class, $sentence],
            'a boolean' => [fn () => true, UnexpectedValueException::class, $sentence],
            'an object that can be a string' => [fn () => str('paid'), UnexpectedValueException::class, $sentence],
            'a case of an enum' => [fn () => OrderStatus::Paid, UnexpectedValueException::class, $sentence],
            'an empty string' => [fn () => '', UnexpectedValueException::class, $sentence],
            'a string of 192 characters' => [fn () => str_repeat('a', 192), UnexpectedValueException::class, $sentence],
            'a string that is not UTF-8' => [fn () => "paid\xB1", UnexpectedValueException::class, $sentence],
            'one that throws' => [fn () => throw new RuntimeException('No such order.'), RuntimeException::class, 'No such order.'],
        ];
    }

    // Fails without: the check of what the subject's closure answers, made inside the capture that hear() catches
    #[DataProvider('faultySubjects')]
    public function test_a_subject_that_is_no_string_or_number_or_that_throws_is_reported_and_the_events_other_listeners_are_called(Closure $subject, string $class, string $message): void
    {
        Exceptions::fake();
        Event::listen(OrderPaid::class, fn () => 'Heard.');

        $answers = $this->paidWithSubject($subject);

        $this->assertSame(['Heard.', null], $answers);
        $this->assertSame([], $this->handled);
        $this->assertSame([[$class, $message]], $this->reported());
    }

    // Fails without: a refused subject kept out of the sentence and of every argument the report's trace shows
    public function test_a_refused_subject_is_not_in_the_report(): void
    {
        Exceptions::fake();
        $arguments = ini_set('zend.exception_ignore_args', '0');

        try {
            $this->paidWithSubject(fn () => "SECRET-4711\xB1");
            $this->paidWithSubject(fn () => str_pad('SECRET-4711', 192));
        } finally {
            ini_set('zend.exception_ignore_args', $arguments);
        }

        $this->assertCount(2, Exceptions::reported());
        $this->assertStringNotContainsString('SECRET-4711', implode("\n", array_map('strval', Exceptions::reported())));
    }

    // Fails without: the subject's closure called in the listener, once, and not at the commit
    public function test_the_subject_is_read_at_the_event_and_not_at_the_commit(): void
    {
        $calls = 0;
        $this->plexus()->event('order-paid', OrderPaid::class, fn () => [], subject: function (OrderPaid $event) use (&$calls) {
            $calls++;

            return $event->order->status;
        });

        $this->inTransaction(function () {
            $order = $this->order();
            event(new OrderPaid($order, 12.5));
            $order->status = 'changed in memory';
        });

        $this->assertSame(['open'], array_map(fn (Fired $fired) => $fired->subject, $this->handled));
        $this->assertSame(1, $calls);
    }

    // Fails without: the listener answering null (until() stops at the first answer that is not)
    public function test_an_event_asked_until_an_answer_gets_the_hosts_answer(): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);
        Event::listen(OrderPaid::class, fn () => 'Heard.');

        $answer = Event::until(new OrderPaid($this->order(), 12.5));

        $this->assertSame('Heard.', $answer);
        $this->assertCount(1, $this->handled);
    }

    // Fails without: each listener taking what it is given, or nothing, and going on only with a model or an object
    public function test_a_registered_class_raised_by_its_name_alone_fails_nothing(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);

        event(OrderPaid::class);
        event(OrderPaid::class, ['order' => 7]);
        event('eloquent.created: '.Order::class);
        event('eloquent.created: '.Order::class, ['order' => 7]);

        $this->assertSame([], $this->handled);
    }

    // Fails without: the firing handed to the transaction manager
    public function test_nothing_is_handled_while_the_transaction_is_open_and_it_is_at_the_commit(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);

        $this->inTransaction(function () {
            $this->order();
            $this->assertSame([], $this->handled);
        });

        $this->assertCount(1, $this->handled);
    }

    // Fails without: the firing handed to the transaction manager
    public function test_a_rollback_handles_nothing(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);

        try {
            $this->inTransaction(function () {
                $this->order();
                throw new RuntimeException('rolled back');
            });
            $this->fail('The transaction did not throw.');
        } catch (RuntimeException $error) {
            $this->assertSame('rolled back', $error->getMessage());
        }

        $this->assertSame([], $this->handled);
    }

    // Fails without: each firing handed to the innermost transaction open at its event
    public function test_a_savepoint_rolled_back_drops_only_what_was_saved_inside_it(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);

        $this->inTransaction(function () {
            $this->order(['status' => 'before']);
            try {
                $this->inTransaction(function () {
                    $this->order(['status' => 'inside']);
                    throw new RuntimeException('rolled back');
                });
            } catch (RuntimeException) {
            }
            $this->inTransaction(fn () => $this->order(['status' => 'after']));
            $this->assertSame([], $this->handled);
        });

        $this->assertEqualsCanonicalizing(['before', 'after'], array_column($this->fields(), 'status'));
    }

    // Fails without: the firing of the attempt that was rolled back dropped with it
    public function test_a_transaction_retried_handles_the_attempt_that_committed_once(): void
    {
        // On a connection of its own: inside RefreshDatabase's transaction Laravel lets a deadlock out, with no retry.
        $this->makeOrdersElsewhere();
        $this->plexus()->record('orders', OrderElsewhere::class, ['status']);
        $attempts = 0;

        DB::connection('another')->transaction(function () use (&$attempts) {
            $attempts++;
            OrderElsewhere::create(['status' => "attempt {$attempts}", 'total' => 1]);
            if ($attempts === 1) {
                throw new RuntimeException('Deadlock found when trying to get lock');
            }
        }, 2);

        $this->assertSame([['status' => 'attempt 2']], $this->fields());
    }

    /** @return array<string, array{0: bool, 1: int}> */
    public static function endings(): array
    {
        return ['which commits' => [true, 1], 'which rolls back' => [false, 0]];
    }

    // Fails without: awaited() picking by connection (the manager's addCallback() takes the innermost of any)
    #[DataProvider('endings')]
    public function test_a_record_saved_inside_another_connections_transaction_waits_for_its_own(bool $commits, int $handled): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);

        DB::beginTransaction();
        DB::connection('another')->transaction(fn () => $this->order());
        $this->assertSame([], $this->handled);
        $commits ? DB::commit() : DB::rollBack();

        $this->assertCount($handled, $this->handled);
    }

    // Fails without: a record waiting for a transaction of its own connection alone
    public function test_another_connections_rollback_does_not_drop_a_record_that_is_committed(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);

        DB::connection('another')->beginTransaction();
        $this->order(['status' => 'with no transaction']);
        $this->inTransaction(fn () => $this->order(['status' => 'in one of its own']));
        DB::connection('another')->rollBack();

        $this->assertSame([['status' => 'with no transaction'], ['status' => 'in one of its own']], $this->fields());
    }

    // Fails without: a record waiting for a transaction of Plexus's connection too, which handle() would write in
    public function test_a_committed_record_waits_for_a_transaction_open_on_the_connection_of_plexus(): void
    {
        config(['plexus.connection' => 'another']);
        $this->app->instance(Listener::MIGRATED, true);
        $this->plexus()->record('orders', Order::class, ['id']);

        DB::connection('another')->transaction(function () {
            $this->order();
            $this->inTransaction(fn () => $this->order());
            $this->assertSame([], $this->handled);
        });

        $this->assertCount(2, $this->handled);
    }

    // Fails without: the record's own connection asked before that of Plexus
    public function test_a_rollback_on_the_connection_of_plexus_inside_the_records_own_transaction_drops_nothing(): void
    {
        config(['plexus.connection' => 'another']);
        $this->app->instance(Listener::MIGRATED, true);
        $this->plexus()->record('orders', Order::class, ['id']);

        DB::beginTransaction();
        DB::connection('another')->beginTransaction();
        $this->order();
        DB::connection('another')->rollBack();
        DB::commit();

        $this->assertCount(1, $this->handled);
    }

    // Fails without: an event, which names no connection, waiting for the transactions of every one
    #[DataProvider('endings')]
    public function test_an_event_waits_for_every_transaction_it_was_raised_in(bool $commits, int $handled): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);

        DB::beginTransaction();
        DB::connection('another')->transaction(fn () => event(new OrderPaid($this->order(), 12.5)));
        $this->assertSame([], $this->handled);
        $commits ? DB::commit() : DB::rollBack();

        $this->assertCount($handled, $this->handled);
    }

    // Fails without: an event handed to every transaction open at it, and not to the innermost alone
    #[DataProvider('endings')]
    public function test_an_event_of_a_nested_transaction_waits_for_another_connections_between_the_two(bool $commits, int $handled): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);

        DB::beginTransaction();
        DB::connection('another')->beginTransaction();
        $this->inTransaction(fn () => event(new OrderPaid(new Order, 12.5)));
        $commits ? DB::connection('another')->commit() : DB::connection('another')->rollBack();
        $this->assertSame([], $this->handled);
        DB::commit();

        $this->assertCount($handled, $this->handled);
    }

    // Fails without: the rollback of the outer transaction remembered until the inner one, which ends later, commits
    #[DataProvider('endings')]
    public function test_an_event_waits_for_two_connections_transactions_that_overlap(bool $commits, int $handled): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);

        DB::connection('another')->beginTransaction();
        DB::beginTransaction();
        event(new OrderPaid(new Order, 12.5));
        $commits ? DB::connection('another')->commit() : DB::connection('another')->rollBack();
        $this->assertSame([], $this->handled);
        DB::commit();

        $this->assertCount($handled, $this->handled);
    }

    // Fails without: the transactions of Plexus's connection asked again once those of the event are committed
    #[DataProvider('endings')]
    public function test_a_committed_event_waits_for_a_transaction_opened_since_on_the_connection_of_plexus(bool $commits, int $handled): void
    {
        config(['plexus.connection' => 'another']);
        $this->app->instance(Listener::MIGRATED, true);
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);

        DB::beginTransaction();
        event(new OrderPaid(new Order, 12.5));
        DB::connection('another')->beginTransaction();
        DB::commit();
        $this->assertSame([], $this->handled);
        $commits ? DB::connection('another')->commit() : DB::connection('another')->rollBack();

        $this->assertCount($handled, $this->handled);
    }

    // Fails without: only Plexus's connection asked again once the event's own transactions are committed
    public function test_a_committed_event_waits_for_no_transaction_opened_since_on_another_connection(): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);

        DB::beginTransaction();
        event(new OrderPaid(new Order, 12.5));
        DB::connection('another')->beginTransaction();
        DB::commit();
        $this->assertCount(1, $this->handled);
        DB::connection('another')->rollBack();
    }

    // Fails without: an event waiting for the innermost transaction open, and not the outermost
    public function test_an_event_raised_in_a_savepoint_that_is_rolled_back_is_dropped(): void
    {
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);

        DB::beginTransaction();
        DB::beginTransaction();
        event(new OrderPaid(new Order, 12.5));
        DB::rollBack();
        DB::commit();

        $this->assertSame([], $this->handled);
    }

    /** The table `orders` of OrderElsewhere's connection, a temporary one as OrdersTable's. */
    private function makeOrdersElsewhere(): void
    {
        Schema::connection('another')->create('orders', function (Blueprint $table) {
            $table->temporary();
            $table->id();
            $table->string('status');
            $table->decimal('total');
            $table->timestamps();
        });
    }

    // Fails without: handle() called at once where no transaction is open
    public function test_with_no_transaction_it_is_handled_at_once(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);
        $after = null;
        Event::listen('eloquent.created: '.Order::class, function () use (&$after) {
            $after = count($this->handled);
        });

        $this->order();

        $this->assertSame(1, $after);
    }

    // Fails without: the fields read in the listener and not at the commit
    public function test_the_captured_fields_are_those_at_the_event_not_at_the_commit(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);

        $this->inTransaction(function () {
            $this->order()->status = 'changed in memory';
        });

        $this->assertSame([['status' => 'open']], $this->fields());
    }

    // Fails without: Playing::origin() asked at the capture
    public function test_a_record_saved_by_a_tool_holds_the_run_being_played(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);
        $this->flowThat('makes-an-order', fn () => $this->order());

        $run = $this->plexus()->run('makes-an-order', []);

        $this->assertCount(1, $this->handled);
        $this->assertSame(
            ['origin_run_id' => $run->getKey(), 'origin_depth' => 1, 'chain_run_id' => $run->getKey()],
            $this->handled[0]->origin?->columns(),
        );
    }

    // Fails without: Playing::origin() asked at the capture and not at the commit, when nothing is played
    public function test_a_record_saved_inside_the_hosts_transaction_that_wraps_the_play_still_holds_that_run(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);
        $this->flowThat('makes-an-order', fn () => $this->order());

        $run = $this->inTransaction(function () {
            $run = $this->plexus()->run('makes-an-order', []);
            $this->assertSame([], $this->handled);

            return $run;
        });

        $this->assertCount(1, $this->handled);
        $this->assertSame($run->getKey(), $this->handled[0]->origin?->run);
    }

    // A pin of Laravel's, with no line of ours. Fails without: Order::withoutEvents() around the save
    public function test_models_without_events_raise_nothing(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);

        Order::withoutEvents(fn () => $this->order());

        $this->assertSame([1, []], [Order::count(), $this->handled]);
    }

    // Fails without: withoutTriggers() asked at the event (asked at the commit, after it ended, both would be heard)
    public function test_inside_without_triggers_nothing_is_heard(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);
        $this->plexus()->event('order-paid', OrderPaid::class, fn (OrderPaid $event) => ['total' => $event->total]);
        $answered = null;

        $this->inTransaction(function () use (&$answered) {
            $this->order(['status' => 'before']);
            $answered = $this->plexus()->withoutTriggers(function () {
                event(new OrderPaid($this->order(), 12.5));

                return 'imported';
            });
        });

        $this->assertSame('imported', $answered);
        $this->assertSame([['status' => 'before']], $this->fields());
    }

    // Fails without: the depth of without() counted, and not only noted
    public function test_inside_without_triggers_nested_nothing_is_heard_until_the_outer_one_ends(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);

        $this->plexus()->withoutTriggers(function () {
            $this->plexus()->withoutTriggers(fn () => null);
            $this->order(['status' => 'inside']);
        });
        $this->order(['status' => 'after']);

        $this->assertSame([['status' => 'after']], $this->fields());
    }

    // Fails without: the finally of without()
    public function test_after_a_closure_that_throws_triggers_are_heard_again(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);

        try {
            $this->plexus()->withoutTriggers(fn () => throw new RuntimeException('No such file.'));
            $this->fail('What the closure threw did not come out.');
        } catch (RuntimeException $error) {
            $this->assertSame('No such file.', $error->getMessage());
        }
        $this->order();

        $this->assertCount(1, $this->handled);
    }

    // Fails without: Playing::evaluating() asked at the capture
    public function test_inside_an_evaluations_run_nothing_is_heard(): void
    {
        $this->plexus()->record('orders', Order::class, ['id']);
        $flow = $this->flowThat('makes-an-order', fn () => $this->order());

        $this->inTransaction(fn () => $this->app->make(Interpreter::class)->run($flow->activeVersion, [], null, StartedBy::EVALUATION));

        $this->assertSame([1, []], [Order::count(), $this->handled]);
    }

    // Fails without: the check's closure called inside Playing::checking() in CaseSet::judged()
    public function test_a_record_saved_and_an_event_raised_by_a_check_are_not_heard(): void
    {
        $this->plexus()->record('orders', Order::class, ['status']);
        $this->plexus()->event('order-paid', OrderPaid::class, fn () => []);
        $raised = 0;
        Event::listen(OrderPaid::class, function () use (&$raised) {
            $raised++;
        });
        $flow = $this->flowThat('plain', trigger: 'trigger.chat');
        $this->plexus()->check('saves', function (array $output) {
            event(new OrderPaid($this->order(['status' => $output['text']]), 1.0));

            return null;
        });

        // The set's examples say "An example.", asked about as it is read; the run that is played says "Done."
        $this->plexus()->cases('plain', $this->casesAsking('saves'));
        $this->app->instance(Caller::class, new FakeCaller);
        $this->app->make(Evaluator::class)->play($flow->activeVersion, 1);

        $this->assertSame(['An example.', 'Done.'], Order::query()->distinct()->orderBy('status')->pluck('status')->all());
        $this->assertSame(Order::count(), $raised);
        $this->assertSame([], $this->handled);
    }

    // Fails without: Flow::save() calling the checks inside its transaction, and the dashboard's save before its own
    public function test_an_event_a_check_puts_off_to_the_commit_is_heard_as_the_cases_are_stored(): void
    {
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        foreach (['viewPlexus', 'casePlexus'] as $ability) {
            Gate::define($ability, fn (?Authenticatable $user) => true);
        }
        $this->plexus()->event('at-once', OrderPaid::class, fn () => []);
        $this->plexus()->event('at-the-commit', OrderSettled::class, fn () => []);
        $this->plexus()->check('raises', function () {
            event(new OrderPaid(new Order, 1.0));
            event(new OrderSettled);

            return null;
        });
        $heard = function (): array {
            [$handled, $this->handled] = [$this->handled, []];

            return array_values(array_unique(array_map(fn (Fired $fired) => $fired->source, $handled)));
        };
        $this->flowThat('plain', trigger: 'trigger.chat');

        $this->plexus()->cases('plain', $this->casesAsking('raises'));
        $this->assertSame(['at-the-commit'], $heard());

        $case = ['turns' => ['Goodbye.']] + $this->casesAsking('raises')['cases'][0];
        $this->putJson('/plexus/api/flows/plain/cases/doing-1', ['case' => $case, 'stamp' => Flow::bySlug('plain')->cases_hash])->assertOk();

        // The dashboard calls the checks before its transaction: the event is raised during the check, and not heard.
        $this->assertSame([], $heard());
    }

    // Fails without: settle()'s catch (thrown at the commit, it would also keep the host's callbacks from being called)
    public function test_a_fault_in_handling_is_reported_and_never_reaches_the_save(): void
    {
        Exceptions::fake();
        $this->handling(fn () => throw new RuntimeException('The lookup failed.'));
        $this->plexus()->record('orders', Order::class, ['id']);
        $called = false;

        $this->inTransaction(function () use (&$called) {
            $this->order();
            DB::afterCommit(function () use (&$called) {
                $called = true;
            });
        });

        $this->assertTrue($called);
        $this->assertSame([[RuntimeException::class, 'The lookup failed.']], $this->reported());
    }

    /** @return array<string, array{0: bool}> */
    public static function faults(): array
    {
        return ['in the capture' => [true], 'in the handling' => [false]];
    }

    // Fails without: every report made inside without() (the fifth fault here ends what would go on for ever)
    #[DataProvider('faults')]
    public function test_a_source_that_the_report_of_its_own_fault_raises_is_reported_once(bool $inTheCapture): void
    {
        config(['logging.default' => 'null']);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->message;
        });
        $fault = function () use (&$logged) {
            return count($logged) < 5 ? throw new RuntimeException('The fault.') : [];
        };
        $this->handling($inTheCapture ? fn () => null : $fault);
        $this->plexus()->event('logged', MessageLogged::class, $inTheCapture ? $fault : fn () => []);

        Log::info('A line of the host.');

        $this->assertSame(['A line of the host.', 'The fault.'], $logged);
    }

    // Fails without: hear() leaving out what is raised while a firing is handled, the migration's check with it
    public function test_a_source_that_the_handling_itself_raises_is_not_heard_again(): void
    {
        $heard = 0;
        $this->plexus()->event('queried', QueryExecuted::class, function () use (&$heard) {
            return ++$heard < 5 ? [] : throw new RuntimeException('It would go on for ever.');
        });

        DB::select('select 1');

        $this->assertSame(1, $heard);
        $this->assertCount(1, $this->handled);
    }

    // Fails without: the run being played noted as the handling begins, or that there is none
    public function test_a_record_that_the_handling_itself_saves_is_not_heard(): void
    {
        $this->handling(function (Fired $fired) {
            $this->handled[] = $fired;
            if (count($this->handled) < 5) {
                $this->order(['status' => 'by the handling']);
            }
        });
        $this->plexus()->record('orders', Order::class, ['status']);
        $this->flowThat('makes-an-order', fn () => $this->order(['status' => 'by the tool']));

        $this->order(['status' => 'by the host']);
        $this->plexus()->run('makes-an-order', []);

        $this->assertSame([['status' => 'by the host'], ['status' => 'by the tool']], $this->fields());
    }

    // Fails without: hear() comparing the run being played with the one noted, put back after a nested handling
    public function test_what_a_listener_of_a_runs_ending_saves_while_a_firing_is_handled_is_heard_with_that_run(): void
    {
        $this->flowThat('refused');
        $ended = $this->plexus()->run('refused', []);
        Event::listen(RunEnded::class, fn () => $this->order(['status' => 'by the listener']));
        $this->handling(function (Fired $fired) use ($ended) {
            $this->handled[] = $fired;
            if (count($this->handled) === 1) {
                $this->app->make(Playing::class)->during($ended, fn () => event(new RunEnded($ended)));
                $this->order(['status' => 'by the handling, after it']);
            }
        });
        $this->plexus()->record('orders', Order::class, ['status']);

        $this->order(['status' => 'by the host']);

        $this->assertSame([['status' => 'by the host'], ['status' => 'by the listener']], $this->fields());
        $this->assertSame($ended->getKey(), $this->handled[1]->origin?->run);
    }

    // Fails without: the finally of settle()
    public function test_after_a_fault_in_handling_the_next_record_is_heard(): void
    {
        Exceptions::fake();
        $this->handling(function (Fired $fired) {
            $this->handled[] = $fired;
            throw new RuntimeException('The lookup failed.');
        });
        $this->plexus()->record('orders', Order::class, ['status']);

        $this->order(['status' => 'first']);
        $this->order(['status' => 'second']);

        $this->assertSame([['status' => 'first'], ['status' => 'second']], $this->fields());
    }

    // Fails without: the listeners attached by a registration alone
    public function test_a_host_with_no_source_makes_no_statement_and_attaches_no_listener(): void
    {
        $statements = $this->statements(fn () => $this->order());

        $this->assertSame(['insert into'], $statements);
        $this->assertFalse(Event::hasListeners('eloquent.created: '.Order::class));
    }

    // Fails without: each field read once, and the migration's check left until after the commit
    public function test_a_save_of_a_registered_record_with_no_listening_flow_reads_no_attribute_twice_and_makes_no_statement_before_its_commit(): void
    {
        $this->plexus()->record('orders', ReadOrder::class, ['orders', 'status']);
        $statements = [];

        $this->inTransaction(function () use (&$statements) {
            $statements = $this->statements(fn () => ReadOrder::create(['status' => OrderStatus::Paid, 'total' => 1]));
        });

        $this->assertSame(['insert into', 'select count(*)'], $statements, 'The save, and the one statement of the accessor `orders`.');
        $this->assertSame([['orders' => 1, 'status' => 'paid']], $this->fields());
    }

    // Fails without: Listener::migrated() asked before handle()
    public function test_without_the_migration_a_save_is_heard_by_nothing_and_nothing_errors(): void
    {
        Exceptions::fake();
        $this->plexus()->record('orders', Order::class, ['id']);

        $this->withoutChainMigration(function () {
            $this->assertTrue($this->order()->exists);
        });

        $this->assertSame([], $this->handled);
        Exceptions::assertNothingReported();
    }
}

/** An event that Laravel raises at the commit of the transaction it was dispatched in. */
class OrderSettled implements ShouldDispatchAfterCommit {}

enum OrderStatus: string
{
    case Paid = 'paid';
}

/** An order with casts, a hidden attribute, accessors, a relation, and a method that has a column's name. */
class ReadOrder extends Order
{
    protected $table = 'orders';

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['status' => OrderStatus::class, 'total' => 'float', 'remarks' => RemarksCast::class, 'summary' => SummaryCast::class];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'id');
    }

    public function note(): string
    {
        return 'What this method answers is not the column.';
    }

    public function getLabelAttribute(): string
    {
        return "Order {$this->status->value}";
    }

    /** Adds one to the total at each reading, up to 5, so a reading is an update of the order itself. */
    public function getReadingsAttribute(): int
    {
        if ($this->total < 5) {
            $this->increment('total');
        }

        return (int) $this->total;
    }

    /** The status of the customer's own customer. */
    public function getCustomersCustomerAttribute(): ?string
    {
        return $this->customer?->customer?->status->value;
    }

    public function getBuyerAttribute(): Order
    {
        return new Order(['secret' => 'S-1']);
    }

    public function getBuyersAttribute(): Collection
    {
        return new Collection([$this->buyer]);
    }

    public function getPriceAttribute(): string
    {
        return "{$this->total} EUR";
    }

    /** How many orders there are. */
    public function getOrdersAttribute(): int
    {
        return Order::count();
    }

    public function getEndlessAttribute(): float
    {
        return INF;
    }

    public function getBrokenAttribute(): string
    {
        return "\xB1\x31";
    }

    public function getFailingAttribute(): never
    {
        throw new RuntimeException('No label.');
    }
}

/** The columns `note` and `secret` as one value, in the shape of the Address cast of Laravel's documentation. */
class RemarksCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): object
    {
        return (object) ['note' => $attributes['note'] ?? null, 'secret' => $attributes['secret'] ?? null];
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return ['note' => $value->note, 'secret' => $value->secret];
    }
}

/** A value that holds its record and reads the customer's status when it is written as JSON; no column of its own. */
class SummaryCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): object
    {
        return new class($model) implements \JsonSerializable
        {
            public function __construct(private readonly Model $order) {}

            public function jsonSerialize(): array
            {
                return ['customer' => $this->order->customer?->status->value];
            }
        };
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        return [];
    }
}

/** An order on a connection of its own. */
class OrderElsewhere extends Order
{
    protected $connection = 'another';

    protected $table = 'orders';
}
