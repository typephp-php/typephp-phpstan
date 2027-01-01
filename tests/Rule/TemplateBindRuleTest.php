<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\TemplateBindRuleTestCase;

uses(TemplateBindRuleTestCase::class);

it('reports syntax, arity, non-generic, upper-bound, and argument errors for @template-bind', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/template-bind.php';

    $this->analyse([$fixture], [
        [
            'Parameter #1 $value of function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\identity() expects int, string given.',
            FixtureLineLocator::lineOf($fixture, 'arg-mismatch'),
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\Car in @template-bind does not satisfy upper bound TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\Animal of template T in function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\adopt().',
            FixtureLineLocator::lineOf($fixture, 'bound-violation'),
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\Car in @template-bind does not satisfy upper bound TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\Animal of template U in function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\related().',
            FixtureLineLocator::lineOf($fixture, 'cross-bound-violation'),
        ],
        [
            'Tag @template-bind specifies 2 type arguments for function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\identity(), but only 1 @template parameter is declared.',
            FixtureLineLocator::lineOf($fixture, 'too-many-types'),
        ],
        [
            'Tag @template-bind cannot be applied to function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\nonGeneric() because it declares no @template parameters.',
            FixtureLineLocator::lineOf($fixture, 'not-generic'),
        ],
        [
            'Tag @template-bind must enclose type arguments in angle brackets (e.g. @template-bind <int>).',
            FixtureLineLocator::lineOf($fixture, 'syntax-error'),
        ],
    ]);
});
