<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\PhpStanProcessRunner;

it('restores native generics.lessTypes when singleArgKeyValueShorthand is disabled', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/ConfigFlags/shorthand-disabled.neon',
        __DIR__ . '/../Fixtures/EndToEnd/valid.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['exitCode'])->toBe(1);

    $identifiers = array_column($result['errors'], 'identifier');
    expect($identifiers)->toContain('typephp.annotatedNew.templateCount');
});

it('restores native method.templateTypeNotInParameter when allowReturnOnlyTemplates is disabled', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/ConfigFlags/return-only-disabled.neon',
        __DIR__ . '/../Fixtures/EndToEnd/valid.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['exitCode'])->toBe(1);

    $identifiers = array_column($result['errors'], 'identifier');
    expect($identifiers)->toContain('method.templateTypeNotInParameter');
});

it('honors @typephp-ignore tags when respectTypePhpIgnore is enabled', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/ConfigFlags/respect-ignore.neon',
        __DIR__ . '/../Fixtures/ConfigFlags/ignore-fixture.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['errors'])->toBe([]);
    expect($result['exitCode'])->toBe(0);
});

it('does not report typephp.* errors when annotatedNew and templateBind are disabled', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/ConfigFlags/all-disabled.neon',
        __DIR__ . '/../Fixtures/EndToEnd/invalid.php',
    );

    expect($result['internalErrors'])->toBe([]);
    $identifiers = array_column($result['errors'], 'identifier');

    foreach ($identifiers as $id) {
        if (is_string($id)) {
            expect(str_starts_with($id, 'typephp.'))->toBeFalse();
        }
    }
});

it('allows @var variable reassignment when persistentVar is disabled', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/ConfigFlags/persistent-var-disabled.neon',
        __DIR__ . '/../Fixtures/Parity/invalid-persistent-var.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['errors'])->toBe([]);
    expect($result['exitCode'])->toBe(0);
});

it('still reports conflicting dual @var on local new when persistentVar is disabled', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/ConfigFlags/persistent-var-disabled.neon',
        __DIR__ . '/../Fixtures/Parity/invalid-dual-var-new.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['exitCode'])->toBe(1);
    expect($result['errors'])->toHaveCount(1);
    expect($result['errors'][0]['identifier'])->toBe('typephp.annotatedNew.assign');
});

it('allows heterogeneous instance method calls on unannotated new when strictInstanceTemplateLocking is disabled', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/ConfigFlags/instance-template-disabled.neon',
        __DIR__ . '/../Fixtures/Parity/invalid-instance-template-lock.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['errors'])->toBe([]);
    expect($result['exitCode'])->toBe(0);
});

it('restores native argument.type on aliased typestate calls when typestateAliasing is disabled', function (): void {
    $result = PhpStanProcessRunner::analyse(
        __DIR__ . '/../Fixtures/ConfigFlags/typestate-aliasing-disabled.neon',
        __DIR__ . '/../Fixtures/EndToEnd/typestate-aliasing-valid.php',
    );

    expect($result['internalErrors'])->toBe([]);
    expect($result['exitCode'])->toBe(1);
    expect(array_column($result['errors'], 'identifier'))->toContain('argument.type');
});
