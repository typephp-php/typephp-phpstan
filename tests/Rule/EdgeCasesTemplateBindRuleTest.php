<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\TemplateBindRuleTestCase;

uses(TemplateBindRuleTestCase::class);

it('enforces imported aliases, enclosing templates, F-bounds, named/variadic args, closures, invokables, traits, and unknown classes on @template-bind', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/edge-cases-bind.php';

    $this->analyse([$fixture], [
        [
            'Parameter #1 $value of function TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\identity() expects array{id: int<1, max>, name: non-empty-string}, array{id: 0, name: \'Ada\'} given.',
            FixtureLineLocator::lineOf($fixture, 'imported-alias-arg'),
            'Offset \'id\' (int<1, max>) does not accept type 0.',
        ],
        [
            'Parameter #1 $value of function TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\identity() expects T, string given.',
            FixtureLineLocator::lineOf($fixture, 'enclosing-template-arg'),
            'Type string is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\BadComparable in @template-bind does not satisfy upper bound TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\Comparable<TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\BadComparable> of template T in function TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\maxComparable().',
            FixtureLineLocator::lineOf($fixture, 'f-bound-violation'),
        ],
        [
            'Parameter #2 $second of function TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\namedOptional() expects string|null, int given.',
            FixtureLineLocator::lineOf($fixture, 'named-optional-mismatch'),
        ],
        [
            'Parameter #2 $items of function TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\collectAll() expects int, string given.',
            FixtureLineLocator::lineOf($fixture, 'variadic-direct-mismatch'),
        ],
        [
            'Parameter #1 $items of function TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\collectAll() expects int, string given.',
            FixtureLineLocator::lineOf($fixture, 'variadic-unpacked-mismatch'),
        ],
        [
            'Parameter #1 of callable callable expects int, string given.',
            FixtureLineLocator::lineOf($fixture, 'generic-closure-mismatch'),
        ],
        [
            'Parameter #1 $value of callable TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\GenericInvoker expects int, string given.',
            FixtureLineLocator::lineOf($fixture, 'invokable-mismatch'),
        ],
        [
            'Parameter #1 $class of method TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\Caller<T>::acceptClass() expects class-string<TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\Score>, string given.',
            FixtureLineLocator::lineOf($fixture, 'trait-class-string-mismatch'),
        ],
        [
            'Tag @template-bind references unknown class TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\NoSuchClass.',
            FixtureLineLocator::lineOf($fixture, 'unknown-class'),
        ],
        [
            'Parameter #2 $b of function TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesBind\pairWithDefault() expects int, string given.',
            FixtureLineLocator::lineOf($fixture, 'omitted-default-locked'),
        ],
    ]);
});
