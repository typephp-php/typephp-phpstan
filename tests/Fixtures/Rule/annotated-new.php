<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew;

class Animal
{
}
class Dog extends Animal
{
}
class Car
{
}

/**
 * @template T of Animal
 */
final class Shelter
{
    /**
     * @param T|null $resident
     */
    public function __construct(public ?Animal $resident = null)
    {
    }
}

/**
 * @template T
 */
final class Box
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }
}

/**
 * @template TKey of array-key
 * @template TValue of Animal
 */
final class AnimalMap
{
    /**
     * @param array<TKey, TValue> $entries
     */
    public function __construct(public array $entries = [])
    {
    }
}

function consume(mixed $value): void
{
}

function testRule(): void
{
    // Valid cases
    consume(/** @var Shelter<Dog> */ new Shelter(new Dog()));
    consume(/** @var Box<int> */ new Box(42));
    consume(/** @var AnimalMap<Dog> */ new AnimalMap(['a' => new Dog()]));

    // Invalid: class mismatch
    consume(/** @var Box<int> */ new Shelter());

    // Invalid: upper bound violation
    consume(/** @var Shelter<Car> */ new Shelter());

    // Invalid: constructor arg violates @var bound template
    consume(/** @var Box<int> */ new Box('not-an-int'));

    // Invalid: single-arg shorthand bound violation (Car is not Animal)
    consume(/** @var AnimalMap<Car> */ new AnimalMap());

    // Invalid: single-arg shorthand constructor arg mismatch
    consume(/** @var AnimalMap<Dog> */ new AnimalMap(['a' => new Animal()]));
}
