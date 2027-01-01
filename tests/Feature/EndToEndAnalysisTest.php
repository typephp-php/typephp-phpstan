<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\PhpStanProcessRunner;

it('passes full level-max PHPStan analysis with zero false positives on valid TypePHP annotations', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/EndToEnd/phpstan.neon',
        __DIR__ . '/../Fixtures/EndToEnd/valid.php',
    );

    expect($result['exitCode'])->toBe(0);
    expect($result['errors'])->toBe([]);
});

it('catches downstream and call-site violations cleanly in full level-max PHPStan analysis without duplicate errors', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/EndToEnd/phpstan.neon',
        __DIR__ . '/../Fixtures/EndToEnd/invalid.php',
    );

    expect($result['exitCode'])->toBe(1);

    $identifiersByLine = [];
    foreach ($result['errors'] as $error) {
        $identifiersByLine[$error['line']][] = $error['identifier'];
    }

    expect($identifiersByLine)->toBe([
        44 => ['argument.type'],
        48 => ['argument.type'],
        53 => ['argument.type'],
        57 => ['typephp.templateBind.onNew'],
    ]);
});
