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

    // Invalid: argument does not match bound template
    /** @template-bind <int> */
    identity('oops');

    // Invalid: bound violation
    /** @template-bind <Car> */
    adopt(new Dog());

    // Invalid: cross-template bound violation (Car is not Animal)
    /** @template-bind <Animal, Car> */
    related(new Animal(), new Car());

    // Invalid: too many template arguments
    /** @template-bind <int, string> */
    identity(1);

    // Invalid: non-generic callee
    /** @template-bind <int> */
    nonGeneric(1);

    // Invalid: syntax error
    /** @template-bind int */
    identity(1);
}
