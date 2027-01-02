<?php

declare(strict_types=1);

use TypePHP\PHPStan\Tests\Support\FixtureLineLocator;
use TypePHP\PHPStan\Tests\Support\PhpStanProcessRunner;
use TypePHP\PHPStan\Tests\Support\TypePhpProcessRunner;

it('passes both TypePHP runtime and PHPStan level max on valid parity cases', function (): void {
    $fixture = __DIR__ . '/../Fixtures/Parity/valid.php';

    $runtime = TypePhpProcessRunner::run($fixture);
    expect($runtime['exitCode'])->toBe(0, $runtime['stderr']);

    $static = PhpStanProcessRunner::analyse(__DIR__ . '/../Fixtures/EndToEnd/phpstan.neon', $fixture);
    expect($static['internalErrors'])->toBe([]);
    expect($static['errors'])->toBe([]);
    expect($static['exitCode'])->toBe(0);
});

it('rejects invalid code on the exact same line in both TypePHP runtime and PHPStan', function (string $fixtureFile, string $marker, string $expectedIdentifier): void {
    $fixture = __DIR__ . '/../Fixtures/Parity/' . $fixtureFile;
    $expectedLine = FixtureLineLocator::lineOf($fixture, $marker);

    $runtime = TypePhpProcessRunner::run($fixture);
    expect($runtime['exitCode'])->not->toBe(0);
    expect($runtime['stderr'])->toContain('TypePHP\Exception\TypeError');
    expect($runtime['stderr'])->toContain('on line ' . $expectedLine);

    $static = PhpStanProcessRunner::analyse(__DIR__ . '/../Fixtures/EndToEnd/phpstan.neon', $fixture);
    expect($static['internalErrors'])->toBe([]);
    expect($static['exitCode'])->toBe(1);
    expect($static['errors'])->toHaveCount(1);
    expect($static['errors'][0]['line'])->toBe($expectedLine);
    expect($static['errors'][0]['identifier'])->toBe($expectedIdentifier);
})->with([
    'omitted trailing default locked to T' => ['invalid-omitted-default.php', 'omitted-default', 'typephp.templateBind.argument'],
    'inline @var on chained generic new' => ['invalid-annotated-new.php', 'annotated-new-chain', 'argument.type'],
    '@template-bind on variadic function' => ['invalid-variadic-bind.php', 'variadic-bind', 'typephp.templateBind.argument'],
    'strict first-arg template inference without @template-bind' => ['invalid-strict-variadic.php', 'strict-variadic', 'typephp.templateInference.argument'],
    'named @var on local assignment validating constructor list<T>' => ['invalid-local-var-ctor.php', 'local-var-ctor', 'typephp.annotatedNew.argument'],
    'persistent @var reassignment' => ['invalid-persistent-var.php', 'persistent-var-reassign', 'typephp.persistentVar.assign'],
    'by-reference variable alias' => ['invalid-ref-var-alias.php', 'ref-var-alias', 'typephp.persistentVar.assign'],
    'by-reference shape element alias' => ['invalid-ref-shape-elem.php', 'ref-shape-elem', 'typephp.persistentVar.assign'],
    'by-reference object property alias' => ['invalid-ref-prop-alias.php', 'ref-prop-alias', 'typephp.persistentVar.assign'],
    'foreach by-reference mutation' => ['invalid-foreach-by-ref.php', 'foreach-by-ref', 'typephp.persistentVar.assign'],
    'by-reference @param-out mismatch' => ['invalid-param-out.php', 'param-out', 'typephp.persistentVar.paramOut'],
    'dual @var on local new assignment' => ['invalid-dual-var-new.php', 'dual-var-new', 'typephp.annotatedNew.assign'],
    'first-call instance class template lock' => ['invalid-instance-template-lock.php', 'instance-template-lock', 'typephp.instanceTemplate.argument'],
]);
