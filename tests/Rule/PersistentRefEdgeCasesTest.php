<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\PersistentVarRuleTestCase;

uses(PersistentVarRuleTestCase::class);

it('enforces foreach by-reference element mutations across lists, aliases, nested loops, shapes, and properties', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/persistent-ref-edge-cases.php';

    $errors = $this->gatherAnalyserErrors([$fixture]);
    $identifiersByLine = [];
    foreach ($errors as $error) {
        $identifiersByLine[$error->getLine()][] = $error->getIdentifier();
    }

    expect($identifiersByLine)->toBe([
        FixtureLineLocator::lineOf($fixture, 'foreach-list-assign') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'foreach-list-concat') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'foreach-via-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'foreach-nested') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'foreach-shape-float') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'foreach-obj-prop') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'foreach-sub-alias') => ['typephp.persistentVar.assign'],
    ]);
});
