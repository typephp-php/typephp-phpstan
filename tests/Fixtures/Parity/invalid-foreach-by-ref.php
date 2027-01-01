<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidForeachByRef;

/** @var list<int> $items */
$items = [1, 2, 3];
foreach ($items as &$item) {
    $item = 'bad'; // @case: foreach-by-ref
}
