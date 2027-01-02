<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PHPStan\Analyser\Scope;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;

/**
 * Pure `@api`, scope-aware template substitution and bound resolution built on PHPStan's TypeTraverser.
 *
 * @internal
 */
final class TemplateTypeSubstitutor
{
    /**
     * Converts enclosing class/trait/function template types resolved from a docblock into
     * opaque `argument`-strategy TemplateTypes (without altering nested callable templates).
     */
    public static function toArgument(Type $type, Scope $scope): Type
    {
        $enclosingClass = $scope->isInClass() ? $scope->getClassReflection()->getName() : null;
        $enclosingTrait = $scope->isInTrait() ? $scope->getTraitReflection()->getName() : null;
        $enclosingFunction = $scope->getFunction()?->getName();

        if ($enclosingClass === null && $enclosingTrait === null && $enclosingFunction === null) {
            return $type;
        }

        return TypeTraverser::map($type, static function (Type $current, callable $traverse) use ($enclosingClass, $enclosingTrait, $enclosingFunction): Type {
            if ($current instanceof TemplateType) {
                $tScope = $current->getScope();
                $tClass = $tScope->getClassName();
                $tFunc = $tScope->getFunctionName();

                $matchesClassOrTrait = $tClass !== null
                    && ($tClass === $enclosingClass || $tClass === $enclosingTrait)
                    && ($tFunc === null || $tFunc === $enclosingFunction);
                $matchesFunction = $tClass === null
                    && $enclosingFunction !== null
                    && $tFunc === $enclosingFunction;

                if ($matchesClassOrTrait || $matchesFunction) {
                    return $current->toArgument();
                }
            }

            return $traverse($current);
        });
    }

    public static function substitute(
        Type $type,
        TemplateTypeMap $map,
        ?TemplateTypeMap $targetScopeTemplates = null,
    ): Type {
        if ($map->count() === 0) {
            return $type;
        }

        return TypeTraverser::map($type, static function (Type $current, callable $traverse) use ($map, $targetScopeTemplates): Type {
            if ($current instanceof TemplateType) {
                if (! self::matchesTargetScope($current, $targetScopeTemplates)) {
                    return $current;
                }

                $replacement = $map->getType($current->getName());
                if ($replacement !== null) {
                    return $replacement;
                }
            }

            return $traverse($current);
        });
    }

    public static function resolveToBounds(
        Type $type,
        ?TemplateTypeMap $targetScopeTemplates = null,
    ): Type {
        /** @var array<string, true> $visited */
        $visited = [];

        return TypeTraverser::map($type, static function (Type $current, callable $traverse) use (&$visited, $targetScopeTemplates): Type {
            if ($current instanceof TemplateType) {
                if (! self::matchesTargetScope($current, $targetScopeTemplates)) {
                    return $current;
                }

                $key = $current->getScope()->getClassName() . '::' . $current->getScope()->getFunctionName() . '::' . $current->getName();
                if (isset($visited[$key])) {
                    return new MixedType();
                }

                $visited[$key] = true;

                try {
                    return $traverse($current->getDefault() ?? $current->getBound());
                } finally {
                    unset($visited[$key]);
                }
            }

            return $traverse($current);
        });
    }

    private static function matchesTargetScope(TemplateType $candidate, ?TemplateTypeMap $targetScopeTemplates): bool
    {
        if ($targetScopeTemplates === null) {
            return true;
        }

        $declared = $targetScopeTemplates->getType($candidate->getName());
        if (! ($declared instanceof TemplateType)) {
            return false;
        }

        return $declared->getScope()->equals($candidate->getScope());
    }
}
