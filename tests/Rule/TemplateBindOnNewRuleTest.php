<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\TemplateBindOnNewRuleTestCase;

uses(TemplateBindOnNewRuleTestCase::class);

it('rejects @template-bind on new and suggests inline @var', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Rule/template-bind-on-new.php';

    $this->analyse([$fixture], [
        [
            'Tag @template-bind cannot be used on object instantiation (new Box); use an inline /** @var Box<int> */ annotation instead.',
            FixtureLineLocator::lineOf($fixture, 'assign-new'),
            'Replace @template-bind <int> with /** @var Box<int> */ directly before new Box(...).',
        ],
        [
            'Tag @template-bind cannot be used on object instantiation (new Box); use an inline /** @var Box<string> */ annotation instead.',
            FixtureLineLocator::lineOf($fixture, 'inline-new'),
            'Replace @template-bind <string> with /** @var Box<string> */ directly before new Box(...).',
        ],
    ]);
});
