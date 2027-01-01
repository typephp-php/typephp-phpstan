<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidVariadicBind;

/**
 * @template T
 *
 * @param T ...$values
 */
function combineSameType(mixed ...$values): void
{
}

/** @template-bind <int> */
combineSameType('not_an_int', 1, 2, 3); // @case: variadic-bind
