<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Parser;

/**
 * @internal
 */
final class ParsedTemplateBind
{
    /**
     * @param list<?string> $args Normalized type strings (`null` represents `*` wildcard)
     */
    public function __construct(
        public readonly string $tagName,
        public readonly ?string $rawInner,
        public readonly array $args,
        public readonly ?string $syntaxError = null,
    ) {
    }

    public function isValid(): bool
    {
        return $this->syntaxError === null;
    }
}
