<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Support;

use PHPStan\Testing\TypeInferenceTestCase;

abstract class ExtensionTypeInferenceTestCase extends TypeInferenceTestCase
{
    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [
            __DIR__ . '/../phpstan-tests.neon',
        ];
    }
}
