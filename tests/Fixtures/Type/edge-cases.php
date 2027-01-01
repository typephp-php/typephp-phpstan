<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases;

use function PHPStan\Testing\assertType;

/**
 * @template T
 */
class FluentBox
{
    /**
     * @param T|null $value
     */
    final public function __construct(private mixed $value = null)
    {
    }

    /**
     * @return T|null
     */
    public function get(): mixed
    {
        return $this->value;
    }

    /**
     * @template U
     *
     * @param U $fallback
     *
     * @return T|U
     */
    public function getOr(mixed $fallback): mixed
    {
        return $this->value ?? $fallback;
    }

    /**
     * @template U
     *
     * @return static<U>
     */
    public static function create(): static
    {
        /** @var static<U> */
        return new static();
    }
}

/**
 * @template T
 *
 * @extends FluentBox<T>
 */
final class SubFluentBox extends FluentBox
{
}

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
 * @template TFirst
 * @template TSecond
 *
 * @param TFirst $first
 * @param TSecond $second
 *
 * @return array{first: TFirst, second: TSecond}
 */
function namedPair(mixed $first, mixed $second): array
{
    return ['first' => $first, 'second' => $second];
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
 * @phpstan-type SharedPayload array{id: positive-int, name: non-empty-string}
 */
final class AliasSource
{
}

/**
 * @phpstan-type TraitTag non-empty-string
 */
trait BoxHelperTrait
{
    /**
     * @template TObject of object
     *
     * @param class-string<TObject> $class
     *
     * @return FluentBox<TObject>
     */
    public function boxForClass(string $class): FluentBox
    {
        /** @var FluentBox<TObject> */
        return new FluentBox();
    }

    /**
     * @return FluentBox<TraitTag>
     */
    public function taggedBox(): FluentBox
    {
        $box = /** @var FluentBox<TraitTag> */ new FluentBox('tag');
        assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<non-empty-string>', $box);

        return $box;
    }
}

/**
 * @template T
 *
 * @phpstan-type LocalId positive-int
 *
 * @phpstan-import-type SharedPayload from AliasSource
 */
final class GenericContainer
{
    use BoxHelperTrait;

    /**
     * Enclosing class template `T` + same-name inner template `T` in identity().
     *
     * @param T $item
     */
    public function testEnclosingTemplates(mixed $item): void
    {
        /** @var FluentBox<T> */
        $box = new FluentBox($item);
        assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<T (class TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\GenericContainer, argument)>', $box);

        /** @template-bind <T> */
        $sameName = identity($item);
        assertType('T (class TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\GenericContainer, argument)', $sameName);

        /** @template-bind <T> */
        $fromFactory = FluentBox::create();
        assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<T (class TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\GenericContainer, argument)>', $fromFactory);
    }

    /**
     * @template U
     *
     * @param U $other
     */
    public function testLocalAndImportedAliases(mixed $other): void
    {
        $idBox = /** @var FluentBox<LocalId> */ new FluentBox(1);
        assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<int<1, max>>', $idBox);

        /** @template-bind <SharedPayload> */
        $payload = identity(['id' => 1, 'name' => 'Ada']);
        assertType('array{id: int<1, max>, name: non-empty-string}', $payload);

        $unionBox = /** @var FluentBox<T|U> */ new FluentBox($other);
        assertType(
            'TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<T (class TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\GenericContainer, argument)|U (method TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\GenericContainer::testLocalAndImportedAliases(), argument)>',
            $unionBox,
        );
    }
}

final class GenericInvoker
{
    /**
     * @template T
     *
     * @param T $value
     *
     * @return FluentBox<T>
     */
    public function __invoke(mixed $value): FluentBox
    {
        /** @var FluentBox<T> */
        return new FluentBox($value);
    }
}

/**
 * @param callable<T>(T): FluentBox<T> $genericClosure
 * @param list<int> $ints
 */
function testRemainingEdgeCases(callable $genericClosure, array $ints): void
{
    // new static() + subclass inheritance
    /** @template-bind <int> */
    $sub = SubFluentBox::create();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\SubFluentBox<int>', $sub);

    // F-bound polymorphism
    /** @template-bind <Score> */
    $best = maxComparable(new Score(), new Score());
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\Score', $best);

    // Named arguments (reordered) + wildcard
    /** @template-bind <int|string, *> */
    $named = namedPair(second: 'hello', first: 1);
    assertType("array{first: int|string, second: 'hello'}", $named);

    // Variadic + unpacked args
    /** @template-bind <int|string> */
    $variadic = collectAll(1, 2, ...$ints);
    assertType('list<int|string>', $variadic);

    // Generic closure & invokable object
    /** @template-bind <int|string> */
    $fromClosure = $genericClosure(1);
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<int|string>', $fromClosure);

    $invoker = new GenericInvoker();
    /** @template-bind <int|float> */
    $fromInvoker = $invoker(1);
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<float|int>', $fromInvoker);

    // Nested @template-bind calls & inline @var new inside @template-bind
    /** @template-bind <FluentBox<int|string>> */
    $nestedBind = identity(/** @template-bind <int|string> */ FluentBox::create());
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<int|string>', $nestedBind);

    /** @template-bind <FluentBox<int|string>> */
    $nestedNew = identity(/** @var FluentBox<int|string> */ new FluentBox(1));
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<int|string>', $nestedNew);

    // Chained calls with multiple inline @template-bind annotations
    $chainedBinds = FluentBox::/** @template-bind <int> */ create()->/** @template-bind <string> */ getOr('fallback');
    assertType('int|string', $chainedBinds);

    // Stacked comments on one statement
    /** @template-bind <bool> */
    /** @var FluentBox<bool> $stacked */
    $stacked = FluentBox::create();
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<bool>', $stacked);

    // Trait method @template-bind
    /** @var GenericContainer<int> $container */
    $container = new GenericContainer();
    $fromTrait = $container->/** @template-bind <Score> */ boxForClass(Score::class);
    assertType('TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\FluentBox<TypePHP\PHPStan\Tests\Fixtures\Type\EdgeCases\Score>', $fromTrait);

    // Omitted trailing template locks U to specialized default `= T` (int|string)
    /** @template-bind <int|string> */
    $defaultLocked = pairWithDefault(1, 'ok');
    assertType('array{int|string, int|string}', $defaultLocked);

    // Explicit `*` wildcard opts out of default `= T` and infers U from argument
    /** @template-bind <int, *> */
    $wildcardOptOut = pairWithDefault(1, 'hello');
    assertType("array{int, 'hello'}", $wildcardOptOut);
}
