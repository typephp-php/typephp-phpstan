<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Rule\PersistentVar;

function testReassignAndCompound(): void
{
    /** @var list<int> $list */
    $list = [1, 2, 3];
    $list = [4, 5];
    $list[] = 6;
    $list[0] = 99;

    $list = 'not_a_list'; // @case: reassign-string
    $list[] = 'bad'; // @case: list-append-bad
    $list['foo'] = 1; // @case: list-string-key
    $list[9] = 1; // @case: list-gap-index

    /** @var list<int> $list */
    $list = [1, 2];
    unset($list[0]); // @case: list-unset

    /** @var non-empty-array<string, int> $nonEmpty */
    $nonEmpty = ['a' => 1];
    unset($nonEmpty['a']); // @case: non-empty-unset

    /** @var array<string, int> $map */
    $map = ['a' => 1];
    $map['b'] = 2;
    unset($map['a']);
    $map['c'] = 'oops'; // @case: map-bad-value

    /** @var array{id: int, opt?: string} $shape */
    $shape = ['id' => 1];
    $shape['id'] = 2;
    $shape['opt'] = 'ok';
    unset($shape['opt']);
    $shape['id'] = 'bad'; // @case: shape-bad-value
    $shape['extra'] = 1; // @case: shape-extra-key
    unset($shape['id']); // @case: shape-required-unset

    /** @var object{id: int, opt?: string} $obj */
    $obj = (object) ['id' => 1];
    $obj->id = 2;
    unset($obj->opt);
    $obj->id = 'bad'; // @case: object-shape-bad-value
    unset($obj->id); // @case: object-shape-required-unset

    /** @var positive-int $n */
    $n = 1;
    $n++;
    $n += 2;
    $n = 1;
    $n--; // @case: dec-violates-positive-int

    /** @var int $num */
    $num = 1;
    $num .= 'x'; // @case: concat-op-violates-int

    /** @var int|null $nullable */
    $nullable = null;
    $nullable ??= 'nope'; // @case: coalesce-op-violates-int

    /** @var int $a */
    $a = 1;
    /** @var string $b */
    $b = 'ok';
    [$a, $b] = ['wrong', 123]; // @case: destructure-mismatch
}

function testScoping(bool $cond): void
{
    /** @var int $x */
    $x = 1;

    if ($cond) {
        /** @var string $x */
        $x = 'inside-if';
    } else {
        $x = 2;
    }

    $x = 'after-if'; // @case: outer-scope-preserved

    $fn = static function () use ($x): void {
        $x = 'in-closure'; // @case: closure-use-inherited
    };
    $fn();

    unset($x);
    $x = 'reused-after-unset';
}
