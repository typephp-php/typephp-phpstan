<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew;

/**
 * @template T
 */
interface Comparable
{
    /**
     * @param T $other
     */
    public function compareTo(mixed $other): int;
}

/**
 * @implements Comparable<Score>
 */
final class Score implements Comparable
{
    public function compareTo(mixed $other): int
    {
        return 0;
    }
}

/**
 * @implements Comparable<Score>
 */
final class BadComparable implements Comparable
{
    public function compareTo(mixed $other): int
    {
        return 0;
    }
}

/**
 * @template T of Comparable<T>
 */
final class SortedBox
{
    /**
     * @param T|null $item
     */
    public function __construct(public ?Comparable $item = null)
    {
    }
}

/**
 * @template T
 */
final class VariadicBox
{
    /**
     * @param T ...$items
     */
    public function __construct(mixed ...$items)
    {
    }
}

final class NonGeneric
{
}

/**
 * @template T
 *
 * @phpstan-type PosInt positive-int
 */
final class Owner
{
    /**
     * @param T $validItem
     * @param list<string> $strings
     */
    public function test(mixed $validItem, array $strings): void
    {
        // Valid
        $ok1 = /** @var SortedBox<Score> */ new SortedBox(new Score());
        $ok2 = /** @var VariadicBox<PosInt> */ new VariadicBox(1, 2);
        $ok3 = /** @var VariadicBox<T> */ new VariadicBox($validItem);

        // Invalid: alias constraint violated in constructor arg
        $bad1 = /** @var VariadicBox<PosInt> */ new VariadicBox(0); // @case: alias-arg-violation

        // Invalid: enclosing @template T violated in constructor arg
        $bad2 = /** @var VariadicBox<T> */ new VariadicBox('wrong'); // @case: enclosing-template-arg

        // Invalid: F-bound violated on new
        $bad3 = /** @var SortedBox<BadComparable> */ new SortedBox(); // @case: f-bound-violation

        // Invalid: unpacked variadic arg mismatch
        $bad4 = /** @var VariadicBox<int> */ new VariadicBox(...$strings); // @case: unpacked-variadic-mismatch

        // Invalid: generic @var on non-generic class
        $bad5 = /** @var NonGeneric<int> */ new NonGeneric(); // @case: non-generic-class

        // Invalid: too many generic args
        $bad6 = /** @var VariadicBox<int, string> */ new VariadicBox(1); // @case: too-many-template-args

        // Invalid: unknown class inside generic arg
        $bad7 = /** @var VariadicBox<DoesNotExistClass> */ new VariadicBox(); // @case: unknown-class
    }
}
