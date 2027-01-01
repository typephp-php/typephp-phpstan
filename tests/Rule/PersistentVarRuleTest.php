<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\PersistentVarRuleTestCase;

uses(PersistentVarRuleTestCase::class);

it('enforces persistent @var across reassignments, compound ops, inc/dec, destructuring, dim/shape writes, unset, and scoping', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/persistent-var.php';

    $errors = $this->gatherAnalyserErrors([$fixture]);
    $identifiersByLine = [];
    foreach ($errors as $error) {
        $identifiersByLine[$error->getLine()][] = $error->getIdentifier();
    }

    expect($identifiersByLine)->toBe([
        FixtureLineLocator::lineOf($fixture, 'reassign-string') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-append-bad') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-string-key') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-gap-index') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-unset') => ['typephp.persistentVar.unset'],
        FixtureLineLocator::lineOf($fixture, 'non-empty-unset') => ['typephp.persistentVar.unset'],
        FixtureLineLocator::lineOf($fixture, 'map-bad-value') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'shape-bad-value') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'shape-extra-key') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'shape-required-unset') => ['typephp.persistentVar.unset'],
        FixtureLineLocator::lineOf($fixture, 'object-shape-bad-value') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'object-shape-required-unset') => ['typephp.persistentVar.unset'],
        FixtureLineLocator::lineOf($fixture, 'dec-violates-positive-int') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'concat-op-violates-int') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'coalesce-op-violates-int') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'destructure-mismatch') => ['typephp.persistentVar.assign', 'typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'outer-scope-preserved') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'closure-use-inherited') => ['typephp.persistentVar.assign'],
    ]);
});
