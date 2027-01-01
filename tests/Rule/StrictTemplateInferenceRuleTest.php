<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\StrictTemplateInferenceRuleTestCase;

uses(StrictTemplateInferenceRuleTestCase::class);

it('enforces TypePHP first-argument non-widening template inference', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/strict-template-inference.php';

    $this->analyse([$fixture], [
        [
            'Parameter #5 $values of function TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\combineSameType() expects int (inferred for template T), string given.',
            FixtureLineLocator::lineOf($fixture, 'variadic-mismatch'),
            'Use /** @template-bind <int|string> */ to widen template T explicitly, or add an upper bound (@template T of ...).',
        ],
        [
            'Parameter #2 $values of function TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\combineSameType() expects TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\Dog (inferred for template T), TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\Animal given.',
            FixtureLineLocator::lineOf($fixture, 'sub-then-super'),
            'Use /** @template-bind <TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\Animal> */ to widen template T explicitly, or add an upper bound (@template T of ...).',
        ],
        [
            'Parameter #2 $b of function TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\combineFBounded() expects TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\ScoreA (inferred for template T), TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\ScoreB given.',
            FixtureLineLocator::lineOf($fixture, 'f-bound-no-widen'),
            'Use /** @template-bind <TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\ScoreA|TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\ScoreB> */ to widen template T explicitly, or add an upper bound (@template T of ...).',
        ],
        [
            'Parameter #2 $second of class TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\BoundedPair constructor expects TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\Dog (inferred for template T), TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\Cat given.',
            FixtureLineLocator::lineOf($fixture, 'ctor-no-widen'),
            'Use /** @var BoundedPair<TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\Cat|TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\Dog> */ before new BoundedPair(...) to widen template T explicitly.',
        ],
        [
            'Parameter #2 $needle of function TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\containsItem() expects int (inferred for template T), string given.',
            FixtureLineLocator::lineOf($fixture, 'array-preinfer-mismatch'),
            'Use /** @template-bind <int|string> */ to widen template T explicitly, or add an upper bound (@template T of ...).',
        ],
        [
            'Parameter #2 $value of function TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\putInBox() expects int (inferred for template T), string given.',
            FixtureLineLocator::lineOf($fixture, 'object-preinfer-mismatch'),
            'Use /** @template-bind <int|string> */ to widen template T explicitly, or add an upper bound (@template T of ...).',
        ],
        [
            'Parameter #3 $values of function TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\nullableVariadic() expects int|null (inferred for template T), string given.',
            FixtureLineLocator::lineOf($fixture, 'nullable-variadic-mismatch'),
            'Use /** @template-bind <int|string> */ to widen template T explicitly, or add an upper bound (@template T of ...).',
        ],
        [
            'Parameter #2 $values of function TypePHP\PHPStan\Tests\Fixtures\Rule\StrictTemplateInference\combineSameType() expects int (inferred for template T), string given.',
            FixtureLineLocator::lineOf($fixture, 'unpacked-variadic-mismatch'),
            'Use /** @template-bind <int|string> */ to widen template T explicitly, or add an upper bound (@template T of ...).',
        ],
    ]);
});
