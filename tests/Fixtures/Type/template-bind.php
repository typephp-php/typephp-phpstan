<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Type\TemplateBind;

use function PHPStan\Testing\assertType;

/**
 * @template T
 */
final class Box
{
    /**
     * @template U
     *
     * @return Box<U>
     */
    public static function empty(): self
    {
        return new self();
    }

    /**
     * @template U
     *
     * @param U $default
     *
     * @return T|U
     */
    public function getOr(mixed $default): mixed
    {
        return $default;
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

/**
 * @template TFirst
 * @template TSecond
 *
 * @param TFirst $a
 * @param TSecond $b
 *
 * @return array{0: TFirst, 1: TSecond}
 */
function pair(mixed $a, mixed $b): array
{
    return [$a, $b];
}

/**
 * @template T
 *
 * @param bool $strict
 * @param T $value
 *
 * @return ($strict is true ? T : T|null)
 */
function maybeValue(bool $strict, mixed $value): mixed
{
    return $strict ? $value : null;
}

/**
 * @param Box<int>|null $nullableBox
 */
function testTemplateBind(?Box $nullableBox): void
{
    /** @template-bind <int|string> */
    $widened = identity(1);
    assertType('int|string', $widened);

    /** @template-bind <int|string, *> */
    $paired = pair(1, 'hello');
    assertType("array{int|string, 'hello'}", $paired);

    /** @template-bind <string> */
    $empty = Box::empty();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\TemplateBind\Box<string>', $empty);

    $inlineStatic = Box::/** @template-bind <int> */ empty();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\TemplateBind\Box<int>', $inlineStatic);

    /** @var Box<int> $intBox */
    $intBox = new Box();
    $fallback = $intBox->/** @template-bind <string|null> */ getOr('x');
    assertType('int|string|null', $fallback);

    /** @template-bind <string> */
    $nullsafe = $nullableBox?->getOr('x');
    assertType('int|string|null', $nullsafe);

    /** @template-bind <int|float> */
    $condTrue = maybeValue(true, 1);
    assertType('float|int', $condTrue);

    /** @template-bind <int|float> */
    $condFalse = maybeValue(false, 1);
    assertType('float|int|null', $condFalse);
}
