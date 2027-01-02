<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidDualVarNew;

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

/** @var Box<float> */ $box = /** @var Box<int> */ new Box(); // @case: dual-var-new
