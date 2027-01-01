<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Support;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use TypePHP\PHPStan\Rule\PersistentVarRule;

/**
 * @extends RuleTestCase<PersistentVarRule>
 */
abstract class PersistentVarRuleTestCase extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(PersistentVarRule::class);
    }

    /**
     * @return list<string>
     */
    public static function getAdditionalConfigFiles(): array
    {
        return [
            __DIR__ . '/../../extension.neon',
        ];
    }
}
