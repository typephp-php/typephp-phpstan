<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Reflection;

use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\PassedByReference;
use PHPStan\Type\Type;

/**
 * @internal
 */
final class BoundParameterReflection implements ParameterReflection
{
    public function __construct(
        private readonly ParameterReflection $inner,
        private readonly Type $boundType,
    ) {
    }

    public function getName(): string
    {
        return $this->inner->getName();
    }

    public function isOptional(): bool
    {
        return $this->inner->isOptional();
    }

    public function getType(): Type
    {
        return $this->boundType;
    }

    public function passedByReference(): PassedByReference
    {
        return $this->inner->passedByReference();
    }

    public function isVariadic(): bool
    {
        return $this->inner->isVariadic();
    }

    public function getDefaultValue(): ?Type
    {
        return $this->inner->getDefaultValue();
    }
}
