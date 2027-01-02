<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Support;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use TypePHP\PHPStan\Rule\StrictInstanceTemplateRule;

/**
 * @extends RuleTestCase<StrictInstanceTemplateRule>
 */
abstract class StrictInstanceTemplateRuleTestCase extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return self::getContainer()->getByType(StrictInstanceTemplateRule::class);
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
