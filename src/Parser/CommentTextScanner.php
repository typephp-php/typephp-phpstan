<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Parser;

/**
 * @internal
 */
final class CommentTextScanner
{
    public static function normalizeDocBlock(string $docText): string
    {
        $trimmed = trim($docText);
        if ($trimmed === '/**/' || $trimmed === '/***/') {
            return $trimmed;
        }

        $len = \strlen($trimmed);
        if ($len >= 4 && str_starts_with($trimmed, '/**') && ! self::isWhitespace($trimmed[3])) {
            $trimmed = '/** ' . substr($trimmed, 3);
            $len++;
        }

        if ($len >= 5 && str_ends_with($trimmed, '*/') && ! self::isWhitespace($trimmed[$len - 3])) {
            $trimmed = substr($trimmed, 0, $len - 2) . ' */';
        }

        return $trimmed;
    }

    /**
     * @param list<string> $tagNames
     */
    public static function hasControlTag(string $docText, array $tagNames): bool
    {
        if ($tagNames === []) {
            return false;
        }

        $len = \strlen($docText);
        $i = 0;
        $inDocBlock = false;

        while ($i < $len) {
            while ($i < $len && self::isHorizontalWhitespace($docText[$i])) {
                $i++;
            }

            if ($i >= $len) {
                break;
            }

            if ($docText[$i] === "\n" || $docText[$i] === "\r") {
                $i = self::skipLineBreak($docText, $i, $len);

                continue;
            }

            if ($inDocBlock) {
                if ($docText[$i] === '*') {
                    if ($i + 1 < $len && $docText[$i + 1] === '/') {
                        $inDocBlock = false;
                        $i += 2;

                        continue;
                    }

                    $i++;
                    while ($i < $len && self::isHorizontalWhitespace($docText[$i])) {
                        $i++;
                    }

                    if (self::matchesTagWithBoundary($docText, $i, $len, $tagNames)) {
                        return true;
                    }
                }
            } elseif ($i + 2 < $len && $docText[$i] === '/' && $docText[$i + 1] === '*' && $docText[$i + 2] === '*') {
                $afterOpen = $i + 3;
                if ($afterOpen < $len && $docText[$afterOpen] === '/') {
                    $i = $afterOpen + 1;

                    continue;
                }

                if ($afterOpen + 1 < $len && $docText[$afterOpen] === '*' && $docText[$afterOpen + 1] === '/') {
                    $i = $afterOpen + 2;

                    continue;
                }

                $inDocBlock = true;
                $i = $afterOpen;

                while ($i < $len && self::isWhitespace($docText[$i])) {
                    $i++;
                }

                if (self::matchesTagWithBoundary($docText, $i, $len, $tagNames)) {
                    return true;
                }

                continue;
            } elseif ($i + 1 < $len && $docText[$i] === '/' && $docText[$i + 1] === '/') {
                $i += 2;
                while ($i < $len && self::isHorizontalWhitespace($docText[$i])) {
                    $i++;
                }

                if (self::matchesTagWithBoundary($docText, $i, $len, $tagNames)) {
                    return true;
                }
            } elseif ($docText[$i] === '#' && ($i + 1 >= $len || $docText[$i + 1] !== '[')) {
                $i++;
                while ($i < $len && self::isHorizontalWhitespace($docText[$i])) {
                    $i++;
                }

                if (self::matchesTagWithBoundary($docText, $i, $len, $tagNames)) {
                    return true;
                }
            }

            while ($i < $len && $docText[$i] !== "\n" && $docText[$i] !== "\r") {
                if ($inDocBlock && $docText[$i] === '*' && $i + 1 < $len && $docText[$i + 1] === '/') {
                    $inDocBlock = false;
                    $i += 2;

                    break;
                }

                $i++;
            }

            if ($i < $len && ($docText[$i] === "\n" || $docText[$i] === "\r")) {
                $i = self::skipLineBreak($docText, $i, $len);
            }
        }

        return false;
    }

    public static function collapseLineBreaksOutsideStrings(string $text): string
    {
        if (! str_contains($text, "\n") && ! str_contains($text, "\r")) {
            return $text;
        }

        $len = \strlen($text);
        $result = '';
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];

            if ($inQuote !== null) {
                $result .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    $result .= $text[$i];

                    continue;
                }

                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;
                $result .= $ch;

                continue;
            }

            if ($ch === "\r" || $ch === "\n") {
                while ($i + 1 < $len && ($text[$i + 1] === "\r" || $text[$i + 1] === "\n")) {
                    $i++;
                }
                $result .= ' ';

                continue;
            }

            $result .= $ch;
        }

        return $result;
    }

    private static function isWhitespace(string $ch): bool
    {
        return $ch === ' '
            || $ch === "\t"
            || $ch === "\n"
            || $ch === "\r"
            || $ch === "\f"
            || $ch === "\v";
    }

    private static function isHorizontalWhitespace(string $ch): bool
    {
        return $ch === ' '
            || $ch === "\t"
            || $ch === "\f"
            || $ch === "\v";
    }

    private static function skipLineBreak(string $text, int $offset, int $len): int
    {
        if ($text[$offset] === "\r" && $offset + 1 < $len && $text[$offset + 1] === "\n") {
            return $offset + 2;
        }

        return $offset + 1;
    }

    /**
     * @param list<string> $tagNames
     */
    private static function matchesTagWithBoundary(string $text, int $offset, int $len, array $tagNames): bool
    {
        if ($offset >= $len) {
            return false;
        }

        foreach ($tagNames as $tagName) {
            $tagLen = \strlen($tagName);
            $end = $offset + $tagLen;
            if ($end > $len) {
                continue;
            }

            if (substr_compare($text, $tagName, $offset, $tagLen) !== 0) {
                continue;
            }

            if (
                $end === $len
                || self::isWhitespace($text[$end])
                || ($end + 1 < $len && $text[$end] === '*' && $text[$end + 1] === '/')
            ) {
                return true;
            }
        }

        return false;
    }
}
