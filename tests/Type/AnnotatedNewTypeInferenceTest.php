<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\ExtensionTypeInferenceTestCase;

uses(ExtensionTypeInferenceTestCase::class);

it('infers specialized generic types from direct @var annotations on new', function (string $assertType, string $file, mixed ...$args): void {
    $this->assertFileAsserts($assertType, $file, ...$args);
})->with(static fn (): iterable => ExtensionTypeInferenceTestCase::gatherAssertTypes(
    __DIR__ . '/../Fixtures/Type/annotated-new.php',
));
