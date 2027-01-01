<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBindOnNew;

/**
 * @template T
 */
final class Box
{
}

function testOnNew(): void
{
    /** @template-bind <int> */
    $a = new Box(); // @case: assign-new

    $b = /** @template-bind <string> */ new Box(); // @case: inline-new
}
