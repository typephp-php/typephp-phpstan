<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Support;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use TypePHP\PHPStan\Rule\TemplateBindRule;

/**
 * @extends RuleTestCase<TemplateBindRule>
 */
abstract class TemplateBindRuleTestCase extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(TemplateBindRule::class);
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
