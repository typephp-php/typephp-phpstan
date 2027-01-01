<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\AnnotatedNewRuleTestCase;

uses(AnnotatedNewRuleTestCase::class);

it('reports class mismatch, bound violations, and invalid constructor arguments on annotated new', function (): void {
    $this->analyse([__DIR__ . '/../Fixtures/Rule/annotated-new.php'], [
        [
            'Inline @var annotation specifies type TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Box<int>, which is not compatible with instantiated class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Shelter.',
            53,
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Car in inline @var TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Shelter<TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Car> is not subtype of template type T of TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Animal in class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Shelter.',
            56,
        ],
        [
            'Parameter #1 $value of class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Box constructor expects int, string given.',
            59,
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Car in inline @var TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\AnimalMap<int|string, TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Car> is not subtype of template type TValue of TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Animal in class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\AnimalMap.',
            62,
        ],
        [
            'Parameter #1 $entries of class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\AnimalMap constructor expects array<int|string, TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Dog>, array{a: TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Animal} given.',
            65,
        ],
    ]);
});
