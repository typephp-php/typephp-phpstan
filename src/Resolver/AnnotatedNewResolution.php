<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Type;

/**
 * @internal
 */
final class AnnotatedNewResolution
{
    /**
     * @param list<array{identifier: string, message: string}> $genericErrors
     */
    public function __construct(
        public readonly ClassReflection $instantiatedClass,
        public readonly Type $rawVarType,
        public readonly ?Type $specializedObjectType,
        public readonly ?TemplateTypeMap $declaredTemplateTypeMap,
        public readonly ?TemplateTypeMap $boundTemplateTypeMap,
        public readonly ?ParametersAcceptor $originalConstructorVariant,
        public readonly bool $isChainOnly,
        public readonly bool $unresolvableType,
        public readonly bool $classMismatch,
        public readonly array $genericErrors,
        public readonly bool $isFromLocalAssign = false,
    ) {
    }
}
