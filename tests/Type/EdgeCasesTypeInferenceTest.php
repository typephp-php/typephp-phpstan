<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\ExtensionTypeInferenceTestCase;

uses(ExtensionTypeInferenceTestCase::class);

it('infers types across aliases, enclosing templates, F-bounds, traits, new static(), named/variadic args, closures, and nested calls', function (string $assertType, string $file, mixed ...$args): void {
    $this->assertFileAsserts($assertType, $file, ...$args);
})->with(static fn (): iterable => ExtensionTypeInferenceTestCase::gatherAssertTypes(
    __DIR__ . '/../Fixtures/Type/edge-cases.php',
));
