<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\EndToEnd\Invalid;

/**
 * @template T
 */
final class Box
{
    /**
     * @param T|null $value
     */
    public function __construct(private mixed $value = null)
    {
    }

    /**
     * @param T $value
     */
    public function set(mixed $value): void
    {
        $this->value = $value;
    }

    /**
     * @template U
     *
     * @return Box<U>
     */
    public static function empty(): self
    {
        /** @var Box<U> */
        return new self();
    }
}

/**
 * @param Box<string> $box
 */
function acceptStringBox(Box $box): void
{
}

function runInvalid(): void
{
    // Downstream error caught by PHPStan's native CallFunctionsRule thanks to ExpressionTypeResolverExtension:
    acceptStringBox(/** @var Box<int> */ new Box());

    // Chained root `new` method call error caught natively:
    /** @var Box<int> */
    (new Box())->set('not-an-int');

    // Downstream error from @template-bind static factory:
    /** @template-bind <int> */
    $intBox = Box::empty();
    acceptStringBox($intBox);

    // @template-bind on `new` rejected cleanly:
    /** @template-bind <int> */
    $badNew = new Box();
}
