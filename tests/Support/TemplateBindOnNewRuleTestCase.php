<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Support;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use TypePHP\PHPStan\Rule\TemplateBindOnNewRule;

/**
 * @extends RuleTestCase<TemplateBindOnNewRule>
 */
abstract class TemplateBindOnNewRuleTestCase extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(TemplateBindOnNewRule::class);
    }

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
