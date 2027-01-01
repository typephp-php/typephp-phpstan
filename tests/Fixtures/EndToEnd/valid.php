<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\EndToEnd\Valid;

/**
 * @template T
 */
final class Box
{
    /**
     * @param T|null $value
     */
    public function __construct(private mixed $value = null)
    {
    }

    /**
     * @param T $value
     */
    public function set(mixed $value): void
    {
        $this->value = $value;
    }

    /**
     * @return T|null
     */
    public function get(): mixed
    {
        return $this->value;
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
}

/**
 * @template TKey of array-key
 * @template TValue
 */
final class Map
{
    /**
     * @param TValue $value
     */
    public function put(int|string $key, mixed $value): void
    {
    }
}

/**
 * @param Box<int> $box
 */
function acceptIntBox(Box $box): void
{
}

final class Holder
{
    /**
     * @var Box<int>
     */
    public Box $box;

    public function __construct()
    {
        /** @var Box<int> */
        $this->box = new Box();
    }

    public function run(): void
    {
        acceptIntBox(/** @var Box<int> */ new Box());

        /** @var Box<int> */
        (new Box())->set(123);

        /** @template-bind <int> */
        $emptyInt = Box::empty();
        acceptIntBox($emptyInt);

        /** @var Map<string> */
        (new Map())->put('a', 'ok');
    }
}
