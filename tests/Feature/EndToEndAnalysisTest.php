<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\PhpStanProcessRunner;

it('passes full level-max PHPStan analysis with zero false positives on valid TypePHP annotations', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/EndToEnd/phpstan.neon',
        __DIR__ . '/../Fixtures/EndToEnd/valid.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['errors'])->toBe([]);
    expect($result['exitCode'])->toBe(0);
});

it('catches downstream and call-site violations cleanly in full level-max PHPStan analysis without duplicate errors', function (): void {
    $fixture = __DIR__ . '/../Fixtures/EndToEnd/invalid.php';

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
        FixtureLineLocator::lineOf($fixture, 'downstream-arg') => ['argument.type'],
        FixtureLineLocator::lineOf($fixture, 'chained-method-arg') => ['argument.type'],
        FixtureLineLocator::lineOf($fixture, 'template-bind-downstream') => ['argument.type'],
        FixtureLineLocator::lineOf($fixture, 'template-bind-on-new') => ['typephp.templateBind.onNew'],
    ]);
});

it('catches invalid operations on untyped closure parameters inferred from @template-bind', function (): void {
    $fixture = __DIR__ . '/../Fixtures/EndToEnd/closure-bind-invalid.php';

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
        FixtureLineLocator::lineOf($fixture, 'func-closure-param') => ['argument.type'],
        FixtureLineLocator::lineOf($fixture, 'method-closure-param') => ['argument.type'],
        FixtureLineLocator::lineOf($fixture, 'static-closure-param') => ['argument.type'],
    ]);
});
