<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\DualVarAnnotatedNew;

class Animal
{
}

final class Dog extends Animal
{
}

/**
 * @template T
 */
interface BoxInterface
{
}

/**
 * @template T
 *
 * @implements BoxInterface<T>
 */
final class Box implements BoxInterface
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
    }

    /**
     * @return Box<T>
     */
    public function selfBox(): self
    {
        return $this;
    }

    /**
     * @return T|null
     */
    public function get(): mixed
    {
        return $this->items[0] ?? null;
    }

    /**
     * @template U
     *
     * @return Box<U>
     */
    public static function empty(): self
    {
        /** @var Box<U> */
        return new self();
    }

    /**
     * @template U
     *
     * @return Box<U>|null
     */
    public static function emptyOrNull(): ?self
    {
        return null;
    }
}

/**
 * @template-covariant T
 */
final class ReadOnlyBox
{
}

/**
 * @template TKey of array-key
 * @template TValue
 */
final class Map
{
}

function testDualVarAssignments(): void
{
    /** @var Box<float> */ $box = /** @var Box<int> */ new Box(); // @case: unnamed-outer-mismatch
    /** @var Box<float> $box2 */ $box2 = /** @var Box<int> */ new Box(); // @case: named-outer-mismatch
    /** @var Box<Animal> */ $inv = /** @var Box<Dog> */ new Box(); // @case: invariant-mismatch
    /** @var ReadOnlyBox<Dog> */ $cov = /** @var ReadOnlyBox<Animal> */ new ReadOnlyBox(); // @case: covariant-reverse-mismatch
    /** @var Box<float>|null */ $union = /** @var Box<int> */ new Box(); // @case: union-mismatch
    /** @var BoxInterface<float> */ $iface = /** @var Box<int> */ new Box(); // @case: interface-mismatch
    /** @var Map<string> */ $map = /** @var Map<int> */ new Map(); // @case: shorthand-mismatch
    /** @var Box<float> */ $both = /** @var Box<int> */ new Box(['bad']); // @case: both-ctor-and-assign
    /** @var Box<float> */ $chain1 = (/** @var Box<int> */ new Box())->selfBox(); // @case: chained-inner-mismatch
    /** @var Box<float> */ $chain2 = /** @var Box<int> */ (new Box())->selfBox(); // @case: chained-outer-rhs-mismatch
    /** @var Box<float> */ $tb = /** @template-bind <int> */ Box::empty(); // @case: template-bind-mismatch

    /** @var Box<int> */ $ok1 = /** @var Box<int> */ new Box();
    /** @var Box<int>|null */ $ok2 = /** @var Box<int> */ new Box();
    /** @var BoxInterface<int> */ $ok3 = /** @var Box<int> */ new Box();
    /** @var ReadOnlyBox<Animal> */ $ok4 = /** @var ReadOnlyBox<Dog> */ new ReadOnlyBox();
    /** @var int $ok5 */ $ok5 = (/** @var Box<int> */ new Box([1]))->get();
    /** @var Box<int> $ok6 */ $ok6 = /** @template-bind <int> */ Box::emptyOrNull();
    /** @var Box<int> $ok7 */ $ok7 = new Box([1, 2]);
}
