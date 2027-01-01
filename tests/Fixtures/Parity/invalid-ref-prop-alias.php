<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidRefPropAlias;

final class Counter
{
    /**
     * @var int
     */
    public int|string $count = 0;
}

$counter = new Counter();
$ref = &$counter->count;
$ref = 'bad'; // @case: ref-prop-alias
