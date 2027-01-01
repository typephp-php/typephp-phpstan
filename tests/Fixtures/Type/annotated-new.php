<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew;

use function PHPStan\Testing\assertType;

/**
 * @template T
 */
interface BoxInterface
{
    /**
     * @return T|null
     */
    public function get(): mixed;
}

/**
 * @template T
 *
 * @implements BoxInterface<T>
 */
final class Box implements BoxInterface
{
    /**
     * @param T|null $value
     */
    public function __construct(private mixed $value = null)
    {
    }

    /**
     * @param T $value
     *
     * @return $this
     */
    public function set(mixed $value): self
    {
        $this->value = $value;

        return $this;
    }

    /**
     * @return T|null
     */
    public function get(): mixed
    {
        return $this->value;
    }
}

/**
 * @template T
 *
 * @param Box<T> $box
 *
 * @return Box<T>
 */
function passthrough(Box $box): Box
{
    return $box;
}

function testDirectAndInlinePositions(): void
{
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<int>', /** @var Box<int> */ new Box());
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<string>', passthrough(/** @var Box<string> */ new Box()));

    $arr = [/** @var Box<int> */ new Box()];
    assertType('array{TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<int>}', $arr);

    $chained = /** @var Box<int> */ (new Box())->set(42);
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<int>', $chained);

    $viaInterface = /** @var BoxInterface<string> */ new Box();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<string>', $viaInterface);

    $nullable = /** @var ?Box<int> */ new Box();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<int>', $nullable);
}

/**
 * @return Box<int>
 */
function testReturnPosition(): Box
{
    /** @var Box<int> */
    $res = (new Box())->set(1);
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<int>', $res);

    /** @var Box<int> */
    return new Box();
}

function testMatchArm(int $flag): void
{
    $matched = match ($flag) {
        1 => /** @var Box<int> */ new Box(),
        default => /** @var Box<string> */ new Box(),
    };

    assertType(
        'TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<int>|TypePHP\PHPStan\Tests\Fixtures\Type\AnnotatedNew\Box<string>',
        $matched,
    );
}
