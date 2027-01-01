<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\PersistentRefAlias;

final class Counter
{
    /**
     * @var int
     */
    public int|string $count = 0;

    /**
     * @var list<int>
     */
    public array $items = [1, 2];

    /**
     * @var int
     */
    public static int|string $total = 0;

    public function mutateSelfRef(): void
    {
        $ref = &$this->count;
        $ref = 5;
        $ref = 'bad'; // @case: this-prop-ref
    }
}

final class Other
{
    public int|string $count = 'free';
}

function testVarToVarAliases(): void
{
    /** @var int $a */
    $a = 1;
    $ref = &$a;
    $ref = 2;
    $ref = 'bad'; // @case: symmetric-alias

    $x = 1;
    $y = &$x;
    /** @var int $x */
    $x = 2;
    $y = 'bad'; // @case: retroactive-alias

    $orig = 1;
    /** @var int $typedRef */
    $typedRef = &$orig;
    $orig = 'bad'; // @case: reverse-alias

    /** @var int $t1 */
    $t1 = 1;
    $t2 = &$t1;
    $t3 = &$t2;
    $t3 = 'bad'; // @case: transitive-alias

    $free = 'ok';
    $ref = &$free;
    $ref = 'detached-ok';

    unset($t3);
    $t3 = 'after-unset-ok';
    $t1 = 'still-bad'; // @case: peer-after-unset

    /** @var list<int> $list */
    $list = [1, 2];
    $listRef = &$list;
    $listRef[] = 'bad'; // @case: list-dim-through-alias
    unset($listRef[0]); // @case: list-unset-through-alias

    /** @var positive-int $pos */
    $pos = 1;
    $posRef = &$pos;
    $posRef--; // @case: dec-through-alias

    /** @var int $cap */
    $cap = 1;
    $capRef = &$cap;
    $byRefClosure = static function () use (&$capRef): void {
        $capRef = 'bad'; // @case: closure-by-ref-inherited
    };
    $byRefClosure();

    $byValClosure = static function () use ($capRef): void {
        $capRef = 'by-val-ok';
    };
    $byValClosure();

    /** @var int $strict */
    $strict = 1;
    $str = 'nope';
    $strict = &$str; // @case: assign-ref-rhs-mismatch
}

function testPropertyAndArraySlotAliases(): void
{
    $counter = new Counter();
    $countRef = &$counter->count;
    $countRef = 10;
    $countRef = 'bad'; // @case: obj-prop-alias

    $counter2 = new Counter();
    /** @var positive-int $posCount */
    $posCount = &$counter2->count;
    $counter2->count = 0; // @case: obj-prop-peer-check

    $itemsRef = &$counter->items;
    $itemsRef[] = 'bad'; // @case: obj-prop-dim-through-alias

    $counter = new Other();
    $countRef = 'still-int-from-counter'; // @case: obj-reassigned-downgraded

    $totalRef = &Counter::$total;
    $totalRef = 'bad'; // @case: static-prop-alias

    /** @var list<int> $nums */
    $nums = [1, 2];
    $elem = &$nums[0];
    $elem = 99;
    $elem = 'bad'; // @case: list-elem-alias
    $nums[0] = 'also-bad'; // @case: list-elem-peer

    $nums = [10, 20];
    $elem = 30;
    $elem = 'bad'; // @case: list-reassigned-downgraded

    /** @var array{id: int} $shape */
    $shape = ['id' => 1];
    $idRef = &$shape['id'];
    $idRef = 'bad'; // @case: shape-elem-alias

    $key = 'id';
    $dynRef = &$shape[$key];
    $dynRef = 'bad'; // @case: shape-dynamic-key-alias

    $counter3 = new Counter();
    $item0 = &$counter3->items[0];
    $item0 = 'bad'; // @case: prop-dim-elem-alias
}
