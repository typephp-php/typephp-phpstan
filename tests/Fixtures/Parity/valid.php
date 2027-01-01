<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\Valid;

/**
 * @template T
 */
final class Box
{
    /**
     * @param T $item
     */
    public function add(mixed $item): void
    {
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
 * @template T
 * @template U = T
 *
 * @param T $a
 * @param U $b
 *
 * @return array{0: T, 1: U}
 */
function pairWithDefault(mixed $a, mixed $b): array
{
    return [$a, $b];
}

/**
 * @template T
 *
 * @param T ...$values
 */
function combineSameType(mixed ...$values): void
{
}

/** @var Box<int> */
(new Box())->add(123);

/** @var Map<string> */
(new Map())->put('a', 'ok');

/** @template-bind <int> */
$lockedDefault = pairWithDefault(1, 2);

/** @template-bind <int, *> */
$wildcardOptOut = pairWithDefault(1, 'ok');

/** @template-bind <int> */
combineSameType(1, 2, 3);

/** @var Box<int> $validBox */
$validBox = new Box();
$validBox->add(42);
