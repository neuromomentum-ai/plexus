<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

class CanonicalTest extends TestCase
{
    /** Every order the keys can arrive in. @return list<list<string>> */
    private static function arrivals(array $keys): array
    {
        if (count($keys) <= 1) {
            return [$keys];
        }
        $orders = [];
        foreach ($keys as $index => $key) {
            $rest = $keys;
            unset($rest[$index]);
            foreach (self::arrivals(array_values($rest)) as $order) {
                $orders[] = [$key, ...$order];
            }
        }

        return $orders;
    }

    public function test_json_is_the_same_whatever_order_the_keys_arrived_in()
    {
        // "0e1" and "0e2" are both zero as numbers, a tie; "2e1" < "1e3" as numbers, "1e3" < "1f" < "2e1" as text, a
        // cycle; "9" and "10" become integer keys, beside a word that starts with a digit.
        $texts = [];
        foreach ([['0e1', '0e2'], ['1e3', '2e1', '1f'], ['9', '10', '1a']] as $keys) {
            foreach (self::arrivals($keys) as $order) {
                $level = array_fill_keys($order, 1);
                $texts[implode(', ', $keys)][Canonical::json(['outer' => $level, 'list' => [$level]] + $level)] = true;
            }
        }
        $this->assertSame(['0e1, 0e2' => 1, '1e3, 2e1, 1f' => 1, '9, 10, 1a' => 1], array_map('count', $texts));
        $this->assertSame('{"0e1":1,"0e2":1}', Canonical::json(['0e2' => 1, '0e1' => 1]));
        $this->assertSame('{"1e3":1,"1f":1,"2e1":1}', Canonical::json(['2e1' => 1, '1f' => 1, '1e3' => 1]));
        $this->assertSame('{"10":1,"1a":1,"9":1}', Canonical::json(['9' => 1, '1a' => 1, '10' => 1]));
    }

    public function test_keys_of_identifiers_sort_as_they_always_have()
    {
        // Where at most one key of a level reads as a number, a comparison has a side that is not numeric, and <=>
        // compares the bytes: the order is the one ksort() gave by default, and so is every hash of such content.
        $random = new Randomizer(new Mt19937(5));
        $alphabet = 'abcez019_-';
        for ($set = 0; $set < 2000; $set++) {
            $level = [];
            $numeric = 0;
            for ($key = $random->getInt(2, 12); $key > 0; $key--) {
                $name = '';
                for ($length = $random->getInt(1, 4); $length > 0; $length--) {
                    $name .= $alphabet[$random->getInt(0, strlen($alphabet) - 1)];
                }
                if (is_numeric($name) && ++$numeric > 1) {
                    continue;
                }
                $level[$name] = $set;
            }
            $before = $level;
            ksort($before, SORT_REGULAR);
            $this->assertSame(array_keys($before), array_keys(Canonical::sorted($level)), json_encode(array_keys($level)));
        }
        $this->assertSame('{"_x":1,"a-b":1,"a10":1,"a9":1,"a_b":1,"ab":1,"b":{"e1":1,"z":1}}', Canonical::json(['b' => ['z' => 1, 'e1' => 1], 'a9' => 1, 'a10' => 1, 'a_b' => 1, 'ab' => 1, 'a-b' => 1, '_x' => 1]));
    }

    public function test_in_key_order_leaves_a_level_written_in_the_old_order_as_given()
    {
        // Before byte order, sorted() ordered "1e3" and "2e1" as numbers; a version stored then keeps that order.
        foreach ([['2e1', '1e3', 'a'], [9, 10, 'a'], ['0e2', '0e1'], ['2e1', '1e3', '1f']] as $keys) {
            $old = array_fill_keys($keys, 1);
            $this->assertSame($keys, array_keys(Canonical::inKeyOrder($old)));
        }
    }

    public function test_in_key_order_leaves_a_level_written_in_byte_order_as_given()
    {
        foreach ([['1e3', '2e1', 'a'], [10, 9, 'a'], ['1e3', '1f', '2e1']] as $keys) {
            $this->assertSame($keys, array_keys(Canonical::inKeyOrder(array_fill_keys($keys, 1))));
            // It is the order sorted() writes, from any order given.
            $written = json_decode(json_encode(Canonical::sorted(array_fill_keys(array_reverse($keys), 1))), true);
            $this->assertSame($keys, array_keys($written));
        }
    }

    public function test_in_key_order_sorts_what_mysql_gives_back_length_first()
    {
        $this->assertSame(['alpha', 'zeta'], array_keys(Canonical::inKeyOrder(['zeta' => 1, 'alpha' => 2])));
        $this->assertSame(['maybe', 'no', 'yes'], array_keys(Canonical::inKeyOrder(['no' => 1, 'yes' => 2, 'maybe' => 3])));
        // A level in neither order is sorted by its bytes, as sorted() orders it: a numeric string too, and a name of
        // digits, which is an integer key.
        $this->assertSame(['1e3', '2e1', 'a'], array_keys(Canonical::inKeyOrder(['a' => 1, '1e3' => 2, '2e1' => 3])));
        $this->assertSame([10, 9, 'a'], array_keys(Canonical::inKeyOrder(['a' => 1, 10 => 2, 9 => 3])));
        $this->assertSame([], Canonical::inKeyOrder([]));
    }

    public function test_in_key_order_leaves_an_order_the_old_sort_gave_as_it_is_where_a_second_ksort_would_change_it()
    {
        // 17 keys whose comparison is not transitive ("2e0" < "1e1" as numbers, "1e1" < "1f" < "2e0" as text): what
        // sorted() wrote for them before byte order, read back from a column that keeps the order, is reordered by a
        // second ksort(), and by bytes too.
        $given = array_fill_keys(['10a', '1e3', 'a', '5e0', 'x', '2e0', 'm', 'f', 'l', 'zeta', '1_', '1f', '9a', '1e1', '_1', '0e5', '00e1'], 1);
        $written = json_decode(json_encode(Canonical::sorted($given, SORT_REGULAR)), true);
        $this->assertSame(['0e5', '00e1', '10a', '1_', '2e0', '5e0', '1e1', '1e3', '1f', '9a', '_1', 'a', 'f', 'l', 'm', 'x', 'zeta'], array_keys($written));
        $this->assertNotSame(array_keys($written), array_keys(Canonical::sorted($written)), 'bytes reorder them');

        $again = $written;
        ksort($again);
        $this->assertNotSame(array_keys($written), array_keys($again), 'a second ksort() reorders them');

        $this->assertSame($written, Canonical::inKeyOrder($written));
        $this->assertSame(json_encode($written), json_encode(Canonical::inKeyOrder($written)));
    }

    public function test_in_key_order_leaves_a_level_of_1024_keys_or_more_as_it_is()
    {
        // 1100 names drawn from seed 136, in a shuffled order. From 1024 keys at one level, zend_sort's choice of pivot
        // can leave two neighbouring keys of what ksort()'s default wrote out of order under <=>, as it does here; and
        // the level is not in order by bytes either, so a version stored with it before byte order could not be told
        // from a level to sort, and would be sorted, were it not left as it is.
        $random = new Randomizer(new Mt19937(136));
        $names = [];
        while (count($names) < 1100) {
            $name = match ($random->getInt(0, 3)) {
                0 => $random->getInt(1, 99).'e'.$random->getInt(0, 3),
                1 => $random->getInt(1, 9).chr($random->getInt(97, 102)).$random->getInt(0, 9),
                default => chr($random->getInt(97, 122)).$random->getInt(0, 999),
            };
            $names[$name] = 1;
        }
        $given = array_fill_keys($random->shuffleArray(array_keys($names)), 1);
        $written = json_decode(json_encode(Canonical::sorted($given, SORT_REGULAR)), true);

        $again = $written;
        ksort($again);
        $this->assertNotSame(array_keys($written), array_keys($again), 'a second ksort() reorders them');
        $this->assertNotSame(array_keys($written), array_keys(Canonical::sorted($written)), 'bytes reorder them');

        $this->assertSame(array_keys($written), array_keys(Canonical::inKeyOrder($written)));
        $this->assertSame(json_encode($written), json_encode(Canonical::inKeyOrder($written)));

        // What sorted() writes now is in order by bytes at any size, and is left as it is.
        $bytes = json_decode(json_encode(Canonical::sorted($given)), true);
        $keys = array_map('strval', array_keys($bytes));
        $sortedKeys = $keys;
        sort($sortedKeys, SORT_STRING);
        $this->assertSame($sortedKeys, $keys);
        $this->assertSame(array_keys($bytes), array_keys(Canonical::inKeyOrder($bytes)));
    }

    public function test_json_does_not_tell_a_whole_float_from_an_int_nor_an_empty_map_from_an_empty_list()
    {
        $this->assertSame(Canonical::json(['x' => 2]), Canonical::json(['x' => 2.0]));
        $this->assertSame('{"x":2}', Canonical::json(['x' => 2.0]));
        $this->assertSame('{"m":[]}', Canonical::json(json_decode('{"m":{}}', true)));
    }
}
