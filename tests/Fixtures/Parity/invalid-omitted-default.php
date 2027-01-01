<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidOmittedDefault;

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

/** @template-bind <int> */
$bad = pairWithDefault(1, 'not_an_int'); // @case: omitted-default
