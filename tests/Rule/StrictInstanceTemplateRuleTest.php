<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\StrictInstanceTemplateRuleTestCase;

uses(StrictInstanceTemplateRuleTestCase::class);

it('locks class templates on first call across locals, aliases, fluent chains, branches, and escapes', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/strict-instance-template.php';

    $errors = $this->gatherAnalyserErrors([$fixture]);
    $identifiersByLine = [];
    foreach ($errors as $error) {
        $identifiersByLine[$error->getLine()][] = $error->getIdentifier();
    }

    expect($identifiersByLine)->toBe([
        FixtureLineLocator::lineOf($fixture, 'basic-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'var-arg-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'outer-lock-in-if') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'composite-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'escape-after-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'alias-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'reverse-alias-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'rebound-old-alias-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'fluent-chain-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'fluent-assigned-lock') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'bounded-narrow-to-parent') => ['typephp.instanceTemplate.argument'],
        FixtureLineLocator::lineOf($fixture, 'bounded-sibling') => ['typephp.instanceTemplate.argument'],
    ]);
});
