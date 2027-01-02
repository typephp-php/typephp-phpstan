<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Parser;

use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use Throwable;

/**
 * @internal
 */
final class InlineVarExtractor
{
    private static ?PhpDocParser $phpDocParser = null;

    private static ?Lexer $lexer = null;

    public static function hasTypePhpIgnoreTag(string $docText): bool
    {
        if (! str_contains($docText, '@typephp-ignore') && ! str_contains($docText, '@typephp-disable')) {
            return false;
        }

        return CommentTextScanner::hasControlTag($docText, ['@typephp-ignore', '@typephp-disable']);
    }

    public static function hasUnnamedVarTag(string $docText): bool
    {
        return self::matchVarTag($docText, '') === '';
    }

    /**
     * Returns `$targetVarName` if the docblock contains a `@var` tag for that variable,
     * `''` if it contains an unnamed `@var` tag, or `null` if neither matches.
     */
    public static function matchVarTag(string $docText, string $targetVarName): ?string
    {
        try {
            $normalized = CommentTextScanner::normalizeDocBlock($docText);

            [$parser, $lexer] = self::getComponents();
            $phpDocNode = $parser->parse(new TokenIterator($lexer->tokenize($normalized)));

            if ($targetVarName !== '') {
                foreach (['@phpstan-var', '@psalm-var', '@var'] as $tagName) {
                    foreach ($phpDocNode->getVarTagValues($tagName) as $tag) {
                        if (ltrim($tag->variableName, '$') === $targetVarName) {
                            return $targetVarName;
                        }
                    }
                }
            }

            foreach (['@phpstan-var', '@psalm-var', '@var'] as $tagName) {
                foreach ($phpDocNode->getVarTagValues($tagName) as $tag) {
                    if ($tag->variableName === '') {
                        return '';
                    }
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Extracts all `@var` / `@psalm-var` / `@phpstan-var` tags from a docblock.
     * Returns a map of `targetVarName => declaredVarName` (`''` when the tag itself is unnamed).
     *
     * @return array<string, string>
     */
    public static function extractAllVarTags(string $docText, string $defaultVarName = ''): array
    {
        $result = [];

        try {
            $normalized = CommentTextScanner::normalizeDocBlock($docText);

            [$parser, $lexer] = self::getComponents();
            $phpDocNode = $parser->parse(new TokenIterator($lexer->tokenize($normalized)));

            foreach (['@var', '@psalm-var', '@phpstan-var'] as $tagName) {
                foreach ($phpDocNode->getVarTagValues($tagName) as $tag) {
                    $vName = ltrim($tag->variableName, '$');
                    if ($vName !== '') {
                        $result[$vName] = $vName;
                    } elseif ($defaultVarName !== '' && ! isset($result[$defaultVarName])) {
                        $result[$defaultVarName] = '';
                    }
                }
            }
        } catch (Throwable) {
            return [];
        }

        return $result;
    }

    /**
     * @return array{PhpDocParser, Lexer}
     */
    private static function getComponents(): array
    {
        if (self::$phpDocParser === null || self::$lexer === null) {
            $config = new ParserConfig(usedAttributes: []);
            self::$lexer = new Lexer($config);
            $constExprParser = new ConstExprParser($config);
            $typeParser = new TypeParser($config, $constExprParser);
            self::$phpDocParser = new PhpDocParser($config, $typeParser, $constExprParser);
        }

        return [self::$phpDocParser, self::$lexer];
    }
}
