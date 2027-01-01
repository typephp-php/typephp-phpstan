<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\EndToEnd\ClosureBindInvalid;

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
 * @param Box<int> $box
 */
function runInvalid(Box $box): void
{
    /** @template-bind <int> */
    apply(static function ($x): void {
        echo \strlen($x); // @case: func-closure-param
    });

    $box->/** @template-bind <int> */ combine(static function ($t, $u): void {
        echo \strlen($u); // @case: method-closure-param
    });

    Box::/** @template-bind <bool> */ withValue(static function ($v): void {
        echo \strlen($v); // @case: static-closure-param
    });
}
