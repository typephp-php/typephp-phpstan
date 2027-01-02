<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\PhpStanProcessRunner;

it('eliminates stale-alias false positives for typestate transitions across arguments, returns, and property assigns', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/EndToEnd/phpstan.neon',
        __DIR__ . '/../Fixtures/EndToEnd/typestate-aliasing-valid.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['errors'])->toBe([]);
    expect($result['exitCode'])->toBe(0);
});

it('keeps real typestate violations and catches reversed-alias unsoundness across arguments, returns, and property assigns', function (): void {
    $fixture = __DIR__ . '/../Fixtures/EndToEnd/typestate-aliasing-invalid.php';
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/EndToEnd/phpstan.neon',
        $fixture,
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['exitCode'])->toBe(1);

    $identifiersByLine = [];
    foreach ($result['errors'] as $error) {
        $identifiersByLine[$error['line']][] = $error['identifier'];
    }

    expect($identifiersByLine)->toBe([
        FixtureLineLocator::lineOf($fixture, 'reverse-alias-return') => ['typephp.typestate.return'],
        FixtureLineLocator::lineOf($fixture, 'reverse-alias-property') => ['typephp.typestate.propertyAssign'],
        FixtureLineLocator::lineOf($fixture, 'direct-logout') => ['argument.type'],
        FixtureLineLocator::lineOf($fixture, 'reverse-alias-arg') => ['typephp.typestate.argument'],
        FixtureLineLocator::lineOf($fixture, 'wrong-state') => ['argument.type'],
        FixtureLineLocator::lineOf($fixture, 'conditional-logout') => ['argument.type'],
        FixtureLineLocator::lineOf($fixture, 'opaque-boundary') => ['argument.type'],
    ]);
});
