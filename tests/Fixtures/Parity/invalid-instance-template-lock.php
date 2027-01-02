<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidInstanceTemplateLock;

/**
 * @template T
 */
final class Box
{
    /**
     * @param list<T> $items
     */
    public function __construct(public array $items = [])
    {
    }

    /**
     * @param T $item
     */
    public function add(mixed $item): void
    {
        $this->items[] = $item;
    }
}

$box = new Box();
$box->add(100);
$box->add('not_an_int'); // @case: instance-template-lock
