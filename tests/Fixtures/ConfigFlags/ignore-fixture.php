<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\ConfigFlags\IgnoreFixture;

/**
 * @template T
 */
final class Box
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }
}

/**
 * @template T
 *
 * @param T $value
 *
 * @return T
 */
function identity(mixed $value): mixed
{
    return $value;
}

function consume(mixed $value): void
{
}

function testIgnored(): void
{
    // Both would violate bounds/args unless respectTypePhpIgnore is true
    consume(/** @typephp-ignore @var Box<int> */ new Box('ignored'));

    /**
     * @typephp-ignore
     *
     * @template-bind <int>
     */
    $ignored = identity('ignored');
    consume($ignored);
}
