<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\StrictInstanceTemplate;

class Animal
{
}

final class Dog extends Animal
{
}

final class Cat extends Animal
{
}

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
     *
     * @return self
     */
    public function add(mixed $item): self
    {
        $this->items[] = $item;

        return $this;
    }

    /**
     * @param list<T> $items
     */
    public function addAll(array $items): void
    {
        foreach ($items as $item) {
            $this->items[] = $item;
        }
    }

    /**
     * @template U
     *
     * @param U $value
     *
     * @return U
     */
    public function echoMethodTemplate(mixed $value): mixed
    {
        return $value;
    }
}

/**
 * @template T of Animal
 */
final class Shelter
{
    /**
     * @param T $pet
     */
    public function set(Animal $pet): void
    {
    }
}

function getInt(): int
{
    return 42;
}

/**
 * @param Box<mixed> $box
 */
function inspect(Box $box): void
{
}

/**
 * @param Box<mixed> $box
 */
function populate(Box $box): void
{
    $box->add('from-helper');
}

function testInstanceTemplateLocking(bool $cond): void
{
    $box = new Box();
    $box->add(100);
    $box->add('not_an_int'); // @case: basic-lock

    $varBox = new Box();
    $id = getInt();
    $varBox->add($id);
    $varBox->add('bad-var'); // @case: var-arg-lock

    $branchOuter = new Box();
    $branchOuter->add(1);
    if ($cond) {
        $branchOuter->add('bad-branch'); // @case: outer-lock-in-if
    }

    $composite = new Box();
    $composite->addAll([1, 2]);
    $composite->add('bad-composite'); // @case: composite-lock

    $escapedAfter = new Box();
    $escapedAfter->add(1);
    inspect($escapedAfter);
    $escapedAfter->add('bad-after-escape'); // @case: escape-after-lock

    $aliased = new Box();
    $alias = $aliased;
    $aliased->add(1);
    $alias->add('bad-alias'); // @case: alias-lock

    $revAliased = new Box();
    $revAlias = $revAliased;
    $revAlias->add(1);
    $revAliased->add('bad-rev-alias'); // @case: reverse-alias-lock

    $rebound = new Box();
    $reboundAlias = $rebound;
    $rebound->add(1);
    $rebound = new Box();
    $rebound->add('ok-fresh');
    $reboundAlias->add('bad-old-alias'); // @case: rebound-old-alias-lock

    (new Box())->add(1)->add('bad-fluent'); // @case: fluent-chain-lock

    $fromFluent = (new Box())->add(1);
    $fromFluent->add('bad-from-fluent'); // @case: fluent-assigned-lock

    $shelterWide = new Shelter();
    $shelterWide->set(new Animal());
    $shelterWide->set(new Dog());

    $shelterNarrow = new Shelter();
    $shelterNarrow->set(new Dog());
    $shelterNarrow->set(new Animal()); // @case: bounded-narrow-to-parent

    $shelterSibling = new Shelter();
    $shelterSibling->set(new Dog());
    $shelterSibling->set(new Cat()); // @case: bounded-sibling

    /** @var Box<int|string> $prebound */
    $prebound = new Box();
    $prebound->add(1);
    $prebound->add('ok-prebound');

    $ctorBound = new Box([1, 2]);
    $ctorBound->add(3);

    $exclusive = new Box();
    if ($cond) {
        $exclusive->add(1);
    } else {
        $exclusive->add('ok-else');
    }

    $ifOnly = new Box();
    if ($cond) {
        $ifOnly->add(1);
    }
    $ifOnly->add('ok-after-if');

    $resetBox = new Box();
    $resetBox->add(1);
    $resetBox = new Box();
    $resetBox->add('ok-reassigned');

    $unsetBox = new Box();
    $unsetBox->add(1);
    unset($unsetBox);
    $unsetBox = new Box();
    $unsetBox->add('ok-after-unset');

    $escapedBefore = new Box();
    populate($escapedBefore);
    $escapedBefore->add(1);
    $escapedBefore->add('ok-escaped-before');

    $methodTpl = new Box();
    $methodTpl->add(1);
    $methodTpl->echoMethodTemplate('ok-method-template');
    $methodTpl->echoMethodTemplate(2.5);
}
