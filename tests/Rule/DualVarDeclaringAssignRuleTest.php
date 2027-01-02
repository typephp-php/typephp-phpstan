<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\PersistentVarRuleTestCase;

uses(PersistentVarRuleTestCase::class);

it('reports incompatible declaring assignments with chained new or @template-bind RHS while allowing narrowing', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/dual-var-annotated-new.php';

    $errors = $this->gatherAnalyserErrors([$fixture]);
    $identifiersByLine = [];
    foreach ($errors as $error) {
        $identifiersByLine[$error->getLine()][] = $error->getIdentifier();
    }

    expect($identifiersByLine)->toBe([
        FixtureLineLocator::lineOf($fixture, 'chained-inner-mismatch') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'chained-outer-rhs-mismatch') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'template-bind-mismatch') => ['typephp.persistentVar.assign'],
    ]);
});
