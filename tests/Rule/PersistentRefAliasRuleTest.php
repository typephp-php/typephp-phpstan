<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\PersistentVarRuleTestCase;

uses(PersistentVarRuleTestCase::class);

it('enforces symmetric, retroactive, reverse, transitive, closure, property, and array-slot reference aliases', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/persistent-ref-alias.php';

    $errors = $this->gatherAnalyserErrors([$fixture]);
    $identifiersByLine = [];
    foreach ($errors as $error) {
        $identifiersByLine[$error->getLine()][] = $error->getIdentifier();
    }

    expect($identifiersByLine)->toBe([
        FixtureLineLocator::lineOf($fixture, 'this-prop-ref') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'symmetric-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'retroactive-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'reverse-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'transitive-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'peer-after-unset') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-dim-through-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-unset-through-alias') => ['typephp.persistentVar.unset'],
        FixtureLineLocator::lineOf($fixture, 'dec-through-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'closure-by-ref-inherited') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'assign-ref-rhs-mismatch') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'obj-prop-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'obj-prop-peer-check') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'obj-prop-dim-through-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'obj-reassigned-downgraded') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'static-prop-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-elem-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-elem-peer') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'list-reassigned-downgraded') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'shape-elem-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'shape-dynamic-key-alias') => ['typephp.persistentVar.assign'],
        FixtureLineLocator::lineOf($fixture, 'prop-dim-elem-alias') => ['typephp.persistentVar.assign'],
    ]);
});
