<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidAnnotatedNew;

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

/** @var Box<int> */
(new Box())->add('not_an_int'); // @case: annotated-new-chain
