<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\AnnotatedNewRuleTestCase;
use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;

uses(AnnotatedNewRuleTestCase::class);

it('reports class mismatch, bound violations, and invalid constructor arguments on annotated new', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/annotated-new.php';

    $this->analyse([$fixture], [
        [
            'Inline @var annotation specifies type TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Box<int>, which is not compatible with instantiated class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Shelter.',
            FixtureLineLocator::lineOf($fixture, 'class-mismatch'),
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Car in inline @var TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Shelter<TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Car> is not subtype of template type T of TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Animal in class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Shelter.',
            FixtureLineLocator::lineOf($fixture, 'bound-violation'),
        ],
        [
            'Parameter #1 $value of class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Box constructor expects int, string given.',
            FixtureLineLocator::lineOf($fixture, 'ctor-arg-mismatch'),
        ],
        [
            'Type TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Car in inline @var TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\AnimalMap<int|string, TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Car> is not subtype of template type TValue of TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Animal in class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\AnimalMap.',
            FixtureLineLocator::lineOf($fixture, 'shorthand-bound-violation'),
        ],
        [
            'Parameter #1 $entries of class TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\AnimalMap constructor expects array<int|string, TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Dog>, array<string, TypePHP\PHPStan\Tests\Fixtures\Rule\AnnotatedNew\Animal> given.',
            FixtureLineLocator::lineOf($fixture, 'shorthand-ctor-arg-mismatch'),
        ],
    ]);
});
