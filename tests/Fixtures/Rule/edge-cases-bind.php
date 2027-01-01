<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind;

/**
 * @template T
 */
interface Comparable
{
    /**
     * @param T $other
     */
    public function compareTo(mixed $other): int;
}

/**
 * @implements Comparable<Score>
 */
final class Score implements Comparable
{
    public function compareTo(mixed $other): int
    {
        return 0;
    }
}

/**
 * @implements Comparable<Score>
 */
final class BadComparable implements Comparable
{
    public function compareTo(mixed $other): int
    {
        return 0;
    }
}

/**
 * @template T of Comparable<T>
 *
 * @param T $a
 * @param T $b
 *
 * @return T
 */
function maxComparable(Comparable $a, Comparable $b): Comparable
{
    return $a;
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
 * @param TFirst|null $first
 * @param TSecond|null $second
 *
 * @return array{0: TFirst|null, 1: TSecond|null}
 */
function namedOptional(mixed $first = null, mixed $second = null): array
{
    return [$first, $second];
}

/**
 * @template T
 *
 * @param T ...$items
 *
 * @return list<T>
 */
function collectAll(mixed ...$items): array
{
    return array_values($items);
}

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

/**
 * @phpstan-type Payload array{id: positive-int, name: non-empty-string}
 */
final class AliasSource
{
}

final class GenericInvoker
{
    /**
     * @template T
     *
     * @param T $value
     *
     * @return T
     */
    public function __invoke(mixed $value): mixed
    {
        return $value;
    }
}

trait TraitCallee
{
    /**
     * @template TTarget of object
     *
     * @param class-string<TTarget> $class
     *
     * @return class-string<TTarget>
     */
    public function acceptClass(string $class): string
    {
        return $class;
    }
}

/**
 * @template T
 *
 * @phpstan-import-type Payload from AliasSource
 */
final class Caller
{
    use TraitCallee;

    /**
     * @param T $enclosingVal
     * @param callable<U>(U): U $genericClosure
     * @param list<string> $strings
     */
    public function run(mixed $enclosingVal, callable $genericClosure, array $strings): void
    {
        // Valid cases
        /** @template-bind <Payload> */
        identity(['id' => 1, 'name' => 'Ada']);
        /** @template-bind <T> */
        identity($enclosingVal);
        /** @template-bind <Score> */
        maxComparable(new Score(), new Score());
        /** @template-bind <int, string> */
        namedOptional(second: 'ok');
        $this->/** @template-bind <Score> */ acceptClass(Score::class);
        /** @template-bind <int> */
        pairWithDefault(1, 2);
        /** @template-bind <int, *> */
        pairWithDefault(1, 'ok');

        // Invalid: imported alias arg mismatch
        /** @template-bind <Payload> */
        identity(['id' => 0, 'name' => 'Ada']); // @case: imported-alias-arg

        // Invalid: enclosing @template T mismatch (passing string where T expected)
        /** @template-bind <T> */
        identity('not-T'); // @case: enclosing-template-arg

        // Invalid: F-bound violation
        /** @template-bind <BadComparable> */
        maxComparable(new BadComparable(), new BadComparable()); // @case: f-bound-violation

        // Invalid: skipped optional named arg mismatch
        /** @template-bind <int, string> */
        namedOptional(second: 123); // @case: named-optional-mismatch

        // Invalid: variadic direct + unpacked mismatch
        /** @template-bind <int> */
        collectAll(1, 'bad'); // @case: variadic-direct-mismatch

        /** @template-bind <int> */
        collectAll(...$strings); // @case: variadic-unpacked-mismatch

        // Invalid: generic closure + invokable object mismatch
        /** @template-bind <int> */
        $genericClosure('wrong'); // @case: generic-closure-mismatch

        $invoker = new GenericInvoker();
        /** @template-bind <int> */
        $invoker('wrong'); // @case: invokable-mismatch

        // Invalid: trait method class-string<T> mismatch
        $this->/** @template-bind <Score> */ acceptClass(BadComparable::class); // @case: trait-class-string-mismatch

        // Invalid: unknown class in @template-bind
        /** @template-bind <NoSuchClass> */
        identity(1); // @case: unknown-class

        // Invalid: omitted trailing template locks U to default `= T` (int), rejecting string
        /** @template-bind <int> */
        pairWithDefault(1, 'not-int'); // @case: omitted-default-locked
    }
}
