<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidStrictVariadic;

/**
 * @template T
 *
 * @param T ...$values
 */
function combineSameType(mixed ...$values): void
{
}

combineSameType(1, 2, 3, 4, 'not_an_int'); // @case: strict-variadic
