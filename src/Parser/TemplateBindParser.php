<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Parser;

use PHPStan\PhpDocParser\Ast\PhpDoc\GenericTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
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
final class TemplateBindParser
{
    private const TAG_PRIORITY = [
        '@phpstan-template-bind',
        '@psalm-template-bind',
        '@template-bind',
    ];

    private PhpDocParser $phpDocParser;

    private TypeParser $typeParser;

    private Lexer $lexer;

    /**
     * @var array<string, ?ParsedTemplateBind>
     */
    private array $cache = [];

    public function __construct()
    {
        $config = new ParserConfig(usedAttributes: []);
        $this->lexer = new Lexer($config);
        $constExprParser = new ConstExprParser($config);
        $this->typeParser = new TypeParser($config, $constExprParser);
        $this->phpDocParser = new PhpDocParser($config, $this->typeParser, $constExprParser);
    }

    public function parseDocString(string $docText): ?ParsedTemplateBind
    {
        if (\array_key_exists($docText, $this->cache)) {
            return $this->cache[$docText];
        }

        if (! str_contains($docText, 'template-bind')) {
            return $this->cache[$docText] = null;
        }

        $normalizedDoc = preg_replace('/^\/\*\*(?=\S)/', '/** ', ltrim($docText)) ?? $docText;
        $normalizedDoc = preg_replace('/(?<=\S)\*\/$/', ' */', rtrim($normalizedDoc)) ?? $normalizedDoc;

        try {
            $phpDocNode = $this->phpDocParser->parse(new TokenIterator($this->lexer->tokenize($normalizedDoc)));
        } catch (Throwable) {
            return $this->cache[$docText] = new ParsedTemplateBind(
                '@template-bind',
                null,
                [],
                'Unable to parse PHPDoc block containing @template-bind.',
            );
        }

        $found = $this->findHighestPriorityTag($phpDocNode);
        if ($found === null) {
            return $this->cache[$docText] = null;
        }

        [$tagName, $rawValue] = $found;
        $extracted = $this->extractAngleBracketContent($rawValue);

        if ($extracted['error'] !== null) {
            return $this->cache[$docText] = new ParsedTemplateBind(
                $tagName,
                null,
                [],
                $extracted['error'],
            );
        }

        $inner = $extracted['inner'];
        if ($inner === null || $inner === '') {
            return $this->cache[$docText] = new ParsedTemplateBind(
                $tagName,
                null,
                [],
                \sprintf('Tag %s must specify at least one type argument inside <...>.', $tagName),
            );
        }

        try {
            $tokens = new TokenIterator($this->lexer->tokenize('__TypePHPTemplateBind<' . $inner . '>'));
            $parsed = $this->typeParser->parse($tokens);
            $tokens->consumeTokenType(Lexer::TOKEN_END);
        } catch (Throwable $e) {
            return $this->cache[$docText] = new ParsedTemplateBind(
                $tagName,
                $inner,
                [],
                \sprintf('Invalid type argument list in %s <%s>: %s', $tagName, $inner, $e->getMessage()),
            );
        }

        if (! ($parsed instanceof GenericTypeNode) || $parsed->genericTypes === []) {
            return $this->cache[$docText] = new ParsedTemplateBind(
                $tagName,
                $inner,
                [],
                \sprintf('Tag %s must specify at least one type argument inside <...>.', $tagName),
            );
        }

        $args = [];
        foreach ($parsed->genericTypes as $idx => $typeNode) {
            $variance = $parsed->variances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;
            if (
                $variance === GenericTypeNode::VARIANCE_BIVARIANT
                || ($typeNode instanceof IdentifierTypeNode && $typeNode->name === '*')
            ) {
                $args[] = null;
            } else {
                $typeStr = (string) $typeNode;
                $args[] = preg_replace('/[\r\n]+/', ' ', $typeStr) ?? $typeStr;
            }
        }

        return $this->cache[$docText] = new ParsedTemplateBind($tagName, $inner, $args);
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function findHighestPriorityTag(PhpDocNode $node): ?array
    {
        foreach (self::TAG_PRIORITY as $tagName) {
            foreach ($node->getTagsByName($tagName) as $tag) {
                if ($tag->value instanceof GenericTagValueNode) {
                    return [$tagName, $tag->value->value];
                }
            }
        }

        return null;
    }

    /**
     * Extracts balanced content inside leading `<...>`, stripping trailing description text.
     *
     * @return array{inner: ?string, error: ?string}
     */
    private function extractAngleBracketContent(string $value): array
    {
        $trimmed = ltrim($value);
        if ($trimmed === '' || $trimmed[0] !== '<') {
            return [
                'inner' => null,
                'error' => 'Tag @template-bind must enclose type arguments in angle brackets (e.g. @template-bind <int>).',
            ];
        }

        $len = \strlen($trimmed);
        $depth = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];

            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }

            if ($ch === '<') {
                if ($i + 1 < $len && $trimmed[$i + 1] === '=') {
                    $i++;

                    continue;
                }
                $depth++;
            } elseif ($ch === '>') {
                $prev = $i > 0 ? $trimmed[$i - 1] : '';
                if ($prev === '=' || $prev === '-') {
                    continue;
                }
                $depth--;
                if ($depth === 0) {
                    $inner = substr($trimmed, 1, $i - 1);
                    $inner = preg_replace('/\r?\n[ \t]*\*(?!\/)[ \t]?/', ' ', $inner) ?? $inner;
                    $inner = trim($inner);

                    return ['inner' => $inner, 'error' => null];
                }
            }
        }

        return [
            'inner' => null,
            'error' => 'Unclosed angle bracket "<" in @template-bind annotation.',
        ];
    }
}
