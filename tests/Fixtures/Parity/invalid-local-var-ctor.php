<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidLocalVarCtor;

/**
 * @template T
 */
final class Box
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
    }
}

/** @var Box<int> $box */
$box = new Box([1, 2, 3, 'not_an_int']); // @case: local-var-ctor
