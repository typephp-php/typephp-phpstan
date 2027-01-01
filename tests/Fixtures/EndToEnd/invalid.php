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
     * @return T|null
     */
    public function get(): mixed
    {
        return $this->value;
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
    acceptStringBox(/** @var Box<int> */ new Box()); // @case: downstream-arg

    /** @var Box<int> */
    (new Box())->set('not-an-int'); // @case: chained-method-arg

    /** @template-bind <int> */
    $intBox = Box::empty();
    acceptStringBox($intBox); // @case: template-bind-downstream

    /** @template-bind <int> */
    $badNew = new Box(); // @case: template-bind-on-new
}
