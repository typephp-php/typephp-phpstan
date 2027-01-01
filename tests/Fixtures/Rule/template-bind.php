<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind;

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
 * @template T
 *
 * @param T $value
 *
 * @return T
 */
function identity(mixed $value): mixed
{
    return $value;
}

/**
 * @template T of Animal
 *
 * @param T $animal
 *
 * @return T
 */
function adopt(Animal $animal): Animal
{
    return $animal;
}

/**
 * @template T
 * @template U of T
 *
 * @param T $base
 * @param U $sub
 *
 * @return array{0: T, 1: U}
 */
function related(mixed $base, mixed $sub): array
{
    return [$base, $sub];
}

function nonGeneric(int $x): int
{
    return $x;
}

function testRule(): void
{
    // Valid
    /** @template-bind <int> */
    identity(1);

    /** @template-bind <Animal, Dog> */
    related(new Animal(), new Dog());

    /** @template-bind <int> */
    identity('oops'); // @case: arg-mismatch

    /** @template-bind <Car> */
    adopt(new Dog()); // @case: bound-violation

    /** @template-bind <Animal, Car> */
    related(new Animal(), new Car()); // @case: cross-bound-violation

    /** @template-bind <int, string> */
    identity(1); // @case: too-many-types

    /** @template-bind <int> */
    nonGeneric(1); // @case: not-generic

    /** @template-bind int */
    identity(1); // @case: syntax-error
}
