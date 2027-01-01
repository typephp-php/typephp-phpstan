<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\PersistentVarParamOutRuleTestCase;

uses(PersistentVarParamOutRuleTestCase::class);

it('validates userland by-reference @param-out against persistent @var, aliases, foreach refs, and properties', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/persistent-ref-edge-cases.php';

    $errors = $this->gatherAnalyserErrors([$fixture]);
    $identifiersByLine = [];
    foreach ($errors as $error) {
        $identifiersByLine[$error->getLine()][] = $error->getIdentifier();
    }

    expect($identifiersByLine)->toBe([
        FixtureLineLocator::lineOf($fixture, 'foreach-param-out') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-wider-than-var') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-direct') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-named-arg') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-list') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-elem-slot') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-via-alias') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-obj-prop') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-static-prop') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-method') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-static-method') => ['typephp.persistentVar.paramOut'],
        FixtureLineLocator::lineOf($fixture, 'param-out-generic') => ['typephp.persistentVar.paramOut'],
    ]);
});
