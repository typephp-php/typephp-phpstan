<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference;

class Animal
{
}

class Dog extends Animal
{
}

class Cat extends Animal
{
}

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
 * @implements Comparable<ScoreA>
 */
final class ScoreA implements Comparable
{
    public function compareTo(mixed $other): int
    {
        return 0;
    }
}

/**
 * @implements Comparable<ScoreB>
 */
final class ScoreB implements Comparable
{
    public function compareTo(mixed $other): int
    {
        return 0;
    }
}

/**
 * @template T of Animal
 */
final class BoundedPair
{
    /**
     * @param T $first
     * @param T $second
     */
    public function __construct(public Animal $first, public Animal $second)
    {
    }
}

/**
 * @template T
 */
final class Box
{
    /**
     * @param T|null $value
     */
    public function __construct(public mixed $value = null)
    {
    }
}

/**
 * @template T
 *
 * @param T ...$values
 */
function combineSameType(mixed ...$values): void
{
}

/**
 * @template T of Animal
 *
 * @param T $a
 * @param T $b
 */
function combineBounded(Animal $a, Animal $b): void
{
}

/**
 * @template T of Comparable<T>
 *
 * @param T $a
 * @param T $b
 */
function combineFBounded(Comparable $a, Comparable $b): void
{
}

/**
 * @template T
 *
 * @param list<T> $haystack
 * @param T $needle
 */
function containsItem(array $haystack, mixed $needle): bool
{
    return \in_array($needle, $haystack, true);
}

/**
 * @template T
 *
 * @param Box<T> $box
 * @param T $value
 */
function putInBox(Box $box, mixed $value): void
{
}

/**
 * @template T
 *
 * @param T|null ...$values
 */
function nullableVariadic(mixed ...$values): void
{
}

/**
 * @param list<string> $strings
 */
function testStrictInference(array $strings): void
{
    combineSameType(1, 2, 3, 4);
    combineSameType(1.5, 2);
    combineSameType(new Animal(), new Dog());
    combineSameType([1, 2], ['a']);
    combineBounded(new Dog(), new Cat());
    containsItem([1, 'a'], 'ok');
    nullableVariadic(null, 1, null, 2);

    /** @template-bind <int|string> */
    combineSameType(1, 2, 'explicitly-widened');

    combineSameType(1, 2, 3, 4, 'not_an_int'); // @case: variadic-mismatch

    combineSameType(new Dog(), new Animal()); // @case: sub-then-super

    combineFBounded(new ScoreA(), new ScoreB()); // @case: f-bound-no-widen

    new BoundedPair(new Dog(), new Cat()); // @case: ctor-no-widen

    containsItem([1, 2, 3], 'oops'); // @case: array-preinfer-mismatch

    /** @var Box<int> $intBox */
    $intBox = new Box(1);
    putInBox($intBox, 'oops'); // @case: object-preinfer-mismatch

    nullableVariadic(null, 1, 'oops'); // @case: nullable-variadic-mismatch

    combineSameType(1, ...$strings); // @case: unpacked-variadic-mismatch
}
