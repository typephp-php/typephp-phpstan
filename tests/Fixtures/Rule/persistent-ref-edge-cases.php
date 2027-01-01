<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\PersistentRefEdgeCases;

final class Container
{
    /**
     * @var list<int>
     */
    public array $items = [1, 2, 3];

    /**
     * @var int
     */
    public int|string $count = 0;

    /**
     * @var int
     */
    public static int|string $total = 0;

    /**
     * @param-out string $x
     */
    public function overwriteInstance(mixed &$x): void
    {
        $x = 'boom';
    }

    /**
     * @param-out string $x
     */
    public static function overwriteStatic(mixed &$x): void
    {
        $x = 'boom';
    }
}

/**
 * @param-out string $x
 */
function overwriteWithString(mixed &$x): void
{
    $x = 'boom';
}

/**
 * @param-out positive-int $n
 */
function setPositive(int &$n): void
{
    $n = 5;
}

/**
 * @param-out int $x
 */
function setInt(mixed &$x): void
{
    $x = 42;
}

/**
 * @param-out list<string> $items
 */
function convertToStrings(array &$items): void
{
    $items = array_map('strval', $items);
}

/**
 * @template T
 *
 * @param T $newValue
 *
 * @param-out T $x
 */
function overwriteGeneric(mixed &$x, mixed $newValue): void
{
    $x = $newValue;
}

function testForeachByRef(): void
{
    /** @var list<int> $nums */
    $nums = [1, 2, 3];
    foreach ($nums as &$item) {
        $item = 10;
        $item = 'bad'; // @case: foreach-list-assign
        $item .= 'x'; // @case: foreach-list-concat
    }

    $ref = &$nums;
    foreach ($ref as &$aliasedItem) {
        $aliasedItem = 'bad'; // @case: foreach-via-alias
    }

    /** @var list<list<int>> $matrix */
    $matrix = [[1, 2]];
    foreach ($matrix as &$row) {
        foreach ($row as &$cell) {
            $cell = 'bad'; // @case: foreach-nested
        }
    }

    /** @var array{a: int, b: string} $mixedShape */
    $mixedShape = ['a' => 1, 'b' => 'ok'];
    foreach ($mixedShape as &$v) {
        $v = 'still-ok';
        $v = 1.5; // @case: foreach-shape-float
    }

    $container = new Container();
    foreach ($container->items as &$pItem) {
        $pItem = 'bad'; // @case: foreach-obj-prop
    }

    foreach ($nums as &$item2) {
        $subRef = &$item2;
        $subRef = 'bad'; // @case: foreach-sub-alias
        unset($item2);
        $item2 = 'after-unset-ok';
    }

    foreach ($nums as &$item3) {
        overwriteWithString($item3); // @case: foreach-param-out
    }
}

function testParamOutCalls(): void
{
    /** @var int $n */
    $n = 1;
    setPositive($n);

    /** @var positive-int $pos */
    $pos = 1;
    setInt($pos); // @case: param-out-wider-than-var

    /** @var int $a */
    $a = 1;
    overwriteWithString($a); // @case: param-out-direct

    overwriteWithString(x: $a); // @case: param-out-named-arg

    /** @var list<int> $nums */
    $nums = [1, 2];
    convertToStrings($nums); // @case: param-out-list

    overwriteWithString($nums[0]); // @case: param-out-elem-slot

    $ref = &$a;
    overwriteWithString($ref); // @case: param-out-via-alias

    $container = new Container();
    overwriteWithString($container->count); // @case: param-out-obj-prop
    overwriteWithString(Container::$total); // @case: param-out-static-prop

    $container->overwriteInstance($a); // @case: param-out-method
    Container::overwriteStatic($a); // @case: param-out-static-method

    overwriteGeneric($a, 'nope'); // @case: param-out-generic
    overwriteGeneric($a, 99);
}
