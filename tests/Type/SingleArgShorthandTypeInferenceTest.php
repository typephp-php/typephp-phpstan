<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\ExtensionTypeInferenceTestCase;

uses(ExtensionTypeInferenceTestCase::class);

it('expands single-arg key-value generic shorthand across PHPDoc positions', function (string $assertType, string $file, mixed ...$args): void {
    $this->assertFileAsserts($assertType, $file, ...$args);
})->with(static fn (): iterable => ExtensionTypeInferenceTestCase::gatherAssertTypes(
    __DIR__ . '/../Fixtures/Type/single-arg-shorthand.php',
));
