<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidParamOut;

/**
 * @param-out string $x
 */
function overwriteWithString(mixed &$x): void
{
    $x = 'boom';
}

/** @var int $a */
$a = 1;
overwriteWithString($a); // @case: param-out
