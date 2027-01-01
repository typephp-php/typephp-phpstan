<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Support;

use RuntimeException;

final class FixtureLineLocator
{
    public static function lineOf(string $filePath, string $marker): int
    {
        $lines = file($filePath);
        if ($lines === false) {
            throw new RuntimeException(\sprintf('Unable to read fixture file %s.', $filePath));
        }

        $needle = '// @case: ' . $marker;
        foreach ($lines as $index => $line) {
            if (str_contains($line, $needle)) {
                return $index + 1;
            }
        }

        throw new RuntimeException(\sprintf('Marker "%s" not found in %s.', $needle, $filePath));
    }
}
