<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\AnnotatedNewRuleTestCase;
use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;

uses(AnnotatedNewRuleTestCase::class);

it('reports conflicting outer @var and inner inline @var on local new assignments', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/dual-var-annotated-new.php';

    $errors = $this->gatherAnalyserErrors([$fixture]);
    $identifiersByLine = [];
    foreach ($errors as $error) {
        $identifiersByLine[$error->getLine()][] = $error->getIdentifier();
    }

    expect($identifiersByLine)->toBe([
        FixtureLineLocator::lineOf($fixture, 'unnamed-outer-mismatch') => ['typephp.annotatedNew.assign'],
        FixtureLineLocator::lineOf($fixture, 'named-outer-mismatch') => ['typephp.annotatedNew.assign'],
        FixtureLineLocator::lineOf($fixture, 'invariant-mismatch') => ['typephp.annotatedNew.assign'],
        FixtureLineLocator::lineOf($fixture, 'covariant-reverse-mismatch') => ['typephp.annotatedNew.assign'],
        FixtureLineLocator::lineOf($fixture, 'union-mismatch') => ['typephp.annotatedNew.assign'],
        FixtureLineLocator::lineOf($fixture, 'interface-mismatch') => ['typephp.annotatedNew.assign'],
        FixtureLineLocator::lineOf($fixture, 'shorthand-mismatch') => ['typephp.annotatedNew.assign'],
        FixtureLineLocator::lineOf($fixture, 'both-ctor-and-assign') => ['typephp.annotatedNew.argument', 'typephp.annotatedNew.assign'],
    ]);
});
