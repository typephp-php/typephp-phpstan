<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Type\TemplateBindClosure;

use function PHPStan\Testing\assertType;

/**
 * @template T
 *
 * @param callable(T): void $cb
 */
function apply(callable $cb): void
{
}

/**
 * @template T
 * @template U
 *
 * @param list<T> $items
 * @param callable(T, U): void $cb
 */
function eachWithContext(array $items, callable $cb): void
{
}

/**
 * @template T
 * @template U = T
 *
 * @param callable(T, U): void $cb
 */
function applyPairWithDefault(callable $cb): void
{
}

/**
 * @template T
 * @template U
 *
 * @param T $value
 * @param callable(T): U $cb
 *
 * @return U
 */
function transform(mixed $value, callable $cb): mixed
{
    return $cb($value);
}

/**
 * @template T
 */
final class Box
{
    /**
     * @template U
     *
     * @param callable(T, U): void $cb
     */
    public function combine(callable $cb): void
    {
    }

    /**
     * @template U
     *
     * @param callable(U): void $cb
     */
    public static function withValue(callable $cb): void
    {
    }
}

/**
 * @template T
 *
 * @param list<int> $ints
 * @param T $enclosingVal
 */
function testClosureParameterInference(array $ints, mixed $enclosingVal): void
{
    // Function call (Closure & ArrowFunction)
    /** @template-bind <int> */
    apply(static function ($x): void {
        assertType('int', $x);
    });

    /** @template-bind <string|null> */
    apply(static fn ($x) => assertType('string|null', $x));

    // Wildcard `*` inferred from non-closure argument `$ints` + explicit `U = string`
    /** @template-bind <*, string> */
    eachWithContext($ints, static function ($item, $ctx): void {
        assertType('int', $item);
        assertType('string', $ctx);
    });

    // Omitted trailing default locks U to `= T` (int)
    /** @template-bind <int> */
    applyPairWithDefault(static function ($a, $b): void {
        assertType('int', $a);
        assertType('int', $b);
    });

    // Instance method on generic Box<int> combining class template T + method template U
    /** @var Box<int> $box */
    $box = new Box();
    $box->/** @template-bind <string> */ combine(static function ($t, $u): void {
        assertType('int', $t);
        assertType('string', $u);
    });

    // Static method call
    Box::/** @template-bind <bool> */ withValue(static function ($v): void {
        assertType('bool', $v);
    });

    // Enclosing template preserved as opaque argument strategy
    /** @template-bind <T> */
    apply(static function ($x): void {
        assertType('T (function TypePHP\PHPStan\Tests\Fixtures\Type\TemplateBindClosure\testClosureParameterInference(), argument)', $x);
    });

    // Return type inferred cleanly from closure typed via @template-bind
    /** @template-bind <int|string, *> */
    $result = transform(1, static fn ($x) => $x);
    assertType('int|string', $result);
}
