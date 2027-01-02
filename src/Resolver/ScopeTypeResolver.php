<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PHPStan\Analyser\Scope;
use PHPStan\Type\ErrorType;
use PHPStan\Type\FileTypeMapper;
use PHPStan\Type\Type;
use Throwable;

/**
 * @internal
 */
final class ScopeTypeResolver
{
    /**
     * @var array<string, ?Type>
     */
    private array $docVarCache = [];

    /**
     * @var array<string, Type>
     */
    private array $typeStringCache = [];

    public function __construct(
        private readonly FileTypeMapper $fileTypeMapper,
    ) {
    }

    public function resolveUnnamedVarDoc(string $docText, Scope $scope): ?Type
    {
        return $this->resolveVarDoc($docText, $scope, '');
    }

    public function resolveVarDoc(string $docText, Scope $scope, string $varName = ''): ?Type
    {
        $contextKey = $this->buildContextKey($scope, $varName . "\0" . $docText);
        if (\array_key_exists($contextKey, $this->docVarCache)) {
            return $this->docVarCache[$contextKey];
        }

        $normalized = preg_replace('/^\/\*\*(?=\S)/', '/** ', ltrim($docText)) ?? $docText;
        $normalized = preg_replace('/(?<=\S)\*\/$/', ' */', rtrim($normalized)) ?? $normalized;

        try {
            $resolvedPhpDoc = $this->fileTypeMapper->getResolvedPhpDoc(
                $scope->getFile(),
                $scope->isInClass() ? $scope->getClassReflection()->getName() : null,
                $scope->isInTrait() ? $scope->getTraitReflection()->getName() : null,
                $scope->getFunction()?->getName(),
                $normalized,
            );
        } catch (Throwable) {
            return $this->docVarCache[$contextKey] = new ErrorType();
        }

        $varTags = $resolvedPhpDoc->getVarTags();

        if ($varName !== '') {
            if (isset($varTags[$varName])) {
                return $this->docVarCache[$contextKey] = TemplateTypeSubstitutor::toArgument($varTags[$varName]->getType(), $scope);
            }

            return $this->docVarCache[$contextKey] = null;
        }

        if (isset($varTags[0])) {
            return $this->docVarCache[$contextKey] = TemplateTypeSubstitutor::toArgument($varTags[0]->getType(), $scope);
        }

        foreach ($varTags as $key => $varTag) {
            if (\is_int($key) || $key === '') {
                return $this->docVarCache[$contextKey] = TemplateTypeSubstitutor::toArgument($varTag->getType(), $scope);
            }
        }

        return $this->docVarCache[$contextKey] = null;
    }

    public function resolveTypeString(string $typeString, Scope $scope): Type
    {
        $contextKey = $this->buildContextKey($scope, $typeString);
        if (isset($this->typeStringCache[$contextKey])) {
            return $this->typeStringCache[$contextKey];
        }

        $syntheticDoc = '/** @phpstan-var ' . $typeString . ' */';
        $resolved = $this->resolveUnnamedVarDoc($syntheticDoc, $scope);

        return $this->typeStringCache[$contextKey] = $resolved ?? new ErrorType();
    }

    private function buildContextKey(Scope $scope, string $payload): string
    {
        return $scope->getFile()
            . "\0" . ($scope->isInClass() ? $scope->getClassReflection()->getName() : '')
            . "\0" . ($scope->isInTrait() ? $scope->getTraitReflection()->getName() : '')
            . "\0" . ($scope->getFunction()?->getName() ?? '')
            . "\0" . $payload;
    }
}
