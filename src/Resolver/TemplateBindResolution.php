<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Type;
use TypePHP\PHPStan\Parser\ParsedTemplateBind;

/**
 * @internal
 */
final class TemplateBindResolution
{
    /**
     * @param array<string, Type> $explicitBoundTypes
     * @param list<array{identifier: string, message: string}> $errors
     */
    public function __construct(
        public readonly ParsedTemplateBind $parsed,
        public readonly string $calleeLabel,
        public readonly ?ParametersAcceptor $originalVariant,
        public readonly ?TemplateTypeMap $declaredTemplateTypeMap,
        public readonly array $explicitBoundTypes,
        public readonly ?TemplateTypeMap $mergedTemplateTypeMap,
        public readonly ?Type $specializedReturnType,
        public readonly array $errors,
    ) {
    }
}
