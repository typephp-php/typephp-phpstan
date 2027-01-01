<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\AnnotatedNewRuleTestCase;
use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;

uses(AnnotatedNewRuleTestCase::class);

it('enforces aliases, enclosing templates, F-bounds, unpacked variadics, non-generic classes, arity, and unknown classes on annotated new', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/edge-cases-new.php';

    $this->analyse([$fixture], [
        [
            'Parameter #1 $items of class TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\VariadicBox constructor expects int<1, max>, 0 given.',
            FixtureLineLocator::lineOf($fixture, 'alias-arg-violation'),
        ],
        [
            'Parameter #1 $items of class TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\VariadicBox constructor expects T, string given.',
            FixtureLineLocator::lineOf($fixture, 'enclosing-template-arg'),
            'Type string is not always the same as T. It breaks the contract for some argument types, typically subtypes.',
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\BadComparable in inline @var TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\SortedBox<TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\BadComparable> is not subtype of template type T of TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\Comparable<TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\BadComparable> in class TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\SortedBox.',
            FixtureLineLocator::lineOf($fixture, 'f-bound-violation'),
        ],
        [
            'Parameter #1 $items of class TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\VariadicBox constructor expects int, string given.',
            FixtureLineLocator::lineOf($fixture, 'unpacked-variadic-mismatch'),
        ],
        [
            'Inline @var specifies generic type TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\NonGeneric<int>, but class TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\NonGeneric is not generic.',
            FixtureLineLocator::lineOf($fixture, 'non-generic-class'),
        ],
        [
            'Generic type TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\VariadicBox<int, string> in inline @var specifies 2 template types, but class TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\VariadicBox expects 1 (T).',
            FixtureLineLocator::lineOf($fixture, 'too-many-template-args'),
        ],
        [
            'Inline @var references unknown class TypePHP\PHPStan\Tests\Fixtures\Rule\EdgeCasesNew\DoesNotExistClass.',
            FixtureLineLocator::lineOf($fixture, 'unknown-class'),
        ],
    ]);
});
