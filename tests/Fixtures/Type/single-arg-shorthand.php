<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Type\SingleArgShorthand;

use function PHPStan\Testing\assertType;

/**
 * @template TKey of array-key
 * @template TValue
 */
final class Map
{
    /**
     * @param TKey $key
     *
     * @return TValue|null
     */
    public function get(int|string $key): mixed
    {
        return null;
    }

    /**
     * @template V
     *
     * @return Map<V>
     */
    public static function empty(): self
    {
        return new self();
    }
}

/**
 * @template K of int
 * @template V
 */
final class IntKeyedMap
{
    /**
     * @return K
     */
    public function firstKey(): int
    {
        return 0;
    }

    /**
     * @return V|null
     */
    public function firstValue(): mixed
    {
        return null;
    }
}

/**
 * @param Map<string> $paramMap
 */
function testShorthand(Map $paramMap): void
{
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\SingleArgShorthand\Map<int|string, string>', $paramMap);
    assertType('string|null', $paramMap->get('foo'));

    $inlineNew = /** @var Map<int> */ new Map();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\SingleArgShorthand\Map<int|string, int>', $inlineNew);

    /** @template-bind <bool> */
    $fromStatic = Map::empty();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\SingleArgShorthand\Map<int|string, bool>', $fromStatic);

    $intMap = /** @var IntKeyedMap<string> */ new IntKeyedMap();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\SingleArgShorthand\IntKeyedMap<int, string>', $intMap);
    assertType('string|null', $intMap->firstValue());
}
