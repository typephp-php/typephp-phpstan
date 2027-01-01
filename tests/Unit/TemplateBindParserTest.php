<?php

declare(strict_types=1);

use TypePHP\PHPStan\Parser\TemplateBindParser;

it('parses single, multiple, nested generic, and wildcard template-bind args', function (): void {
    $parser = new TemplateBindParser();

    $single = $parser->parseDocString('/** @template-bind <int> */');
    expect($single)->not->toBeNull();
    expect($single->isValid())->toBeTrue();
    expect($single->args)->toBe(['int']);

    $complex = $parser->parseDocString('/** @template-bind <array<string, list<int>>, *, array{a: int, b: string}> trailing note */');
    expect($complex)->not->toBeNull();
    expect($complex->isValid())->toBeTrue();
    expect($complex->args)->toBe([
        'array<string, list<int>>',
        null,
        'array{a: int, b: string}',
    ]);
});

it('prioritizes @phpstan-template-bind over @psalm-template-bind and @template-bind', function (): void {
    $parser = new TemplateBindParser();

    $parsed = $parser->parseDocString(<<<'DOC'
/**
 * @template-bind <string>
 * @psalm-template-bind <float>
 * @phpstan-template-bind <int>
 */
DOC);

    expect($parsed)->not->toBeNull();
    expect($parsed->tagName)->toBe('@phpstan-template-bind');
    expect($parsed->args)->toBe(['int']);
});

it('handles string literals containing angle brackets and multiline docblocks', function (): void {
    $parser = new TemplateBindParser();

    $parsed = $parser->parseDocString(<<<'DOC'
/**
 * @template-bind <
 *     'a>b',
 *     callable(int): string
 * >
 */
DOC);

    expect($parsed)->not->toBeNull();
    expect($parsed->isValid())->toBeTrue();
    expect($parsed->args)->toBe(["'a>b'", '(callable(int): string)']);
});

it('reports syntax errors for missing, empty, or unclosed angle brackets', function (string $doc): void {
    $parser = new TemplateBindParser();
    $parsed = $parser->parseDocString($doc);

    expect($parsed)->not->toBeNull();
    expect($parsed->isValid())->toBeFalse();
    expect($parsed->syntaxError)->not->toBeNull();
})->with([
    'missing brackets' => ['/** @template-bind int */'],
    'empty brackets' => ['/** @template-bind <> */'],
    'unclosed bracket' => ['/** @template-bind <int, string */'],
]);
