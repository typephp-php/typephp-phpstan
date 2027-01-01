<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;

/**
 * Pure `@api` template substitution and bound resolution built on PHPStan's TypeTraverser.
 */
final class TemplateTypeSubstitutor
{
    public static function substitute(Type $type, TemplateTypeMap $map): Type
    {
        if ($map->count() === 0) {
            return $type;
        }

        return TypeTraverser::map($type, static function (Type $current, callable $traverse) use ($map): Type {
            if ($current instanceof TemplateType) {
                $replacement = $map->getType($current->getName());
                if ($replacement !== null) {
                    return $replacement;
                }
            }

            return $traverse($current);
        });
    }

    public static function resolveToBounds(Type $type): Type
    {
        /** @var array<string, true> $visited */
        $visited = [];

        return TypeTraverser::map($type, static function (Type $current, callable $traverse) use (&$visited): Type {
            if ($current instanceof TemplateType) {
                $name = $current->getName();
                if (isset($visited[$name])) {
                    return new MixedType();
                }

                $visited[$name] = true;

                try {
                    return $traverse($current->getDefault() ?? $current->getBound());
                } finally {
                    unset($visited[$name]);
                }
            }

            return $traverse($current);
        });
    }
}
