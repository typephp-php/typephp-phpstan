<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\TemplateBindRuleTestCase;

uses(TemplateBindRuleTestCase::class);

it('reports syntax, arity, non-generic, upper-bound, and argument errors for @template-bind', function (): void {
    $this->analyse([__DIR__ . '/../Fixtures/Rule/template-bind.php'], [
        [
            'Parameter #1 $value of function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\identity() expects int, string given.',
            59,
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\Car in @template-bind does not satisfy upper bound TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\Animal of template T in function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\adopt().',
            63,
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\Car in @template-bind does not satisfy upper bound TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\Animal of template U in function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\related().',
            67,
        ],
        [
            'Tag @template-bind specifies 2 type arguments for function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\identity(), but only 1 @template parameter is declared.',
            71,
        ],
        [
            'Tag @template-bind cannot be applied to function TypePHP\PHPStan\Tests\Fixtures\Rule\TemplateBind\nonGeneric() because it declares no @template parameters.',
            75,
        ],
        [
            'Tag @template-bind must enclose type arguments in angle brackets (e.g. @template-bind <int>).',
            79,
        ],
    ]);
});
