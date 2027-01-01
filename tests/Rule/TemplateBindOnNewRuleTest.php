<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\TemplateBindOnNewRuleTestCase;

uses(TemplateBindOnNewRuleTestCase::class);

it('rejects @template-bind on new and suggests inline @var', function (): void {
    $this->analyse([__DIR__ . '/../Fixtures/Rule/template-bind-on-new.php'], [
        [
            'Tag @template-bind cannot be used on object instantiation (new Box); use an inline /** @var Box<int> */ annotation instead.',
            13,
            'Replace @template-bind <int> with /** @var Box<int> */ directly before new Box(...).',
        ],
        [
            'Tag @template-bind cannot be used on object instantiation (new Box); use an inline /** @var Box<string> */ annotation instead.',
            15,
            'Replace @template-bind <string> with /** @var Box<string> */ directly before new Box(...).',
        ],
    ]);
});
