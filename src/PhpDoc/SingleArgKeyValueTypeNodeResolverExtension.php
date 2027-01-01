<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\PhpDoc;

use PHPStan\Analyser\NameScope;
use PHPStan\PhpDoc\TypeNodeResolver;
use PHPStan\PhpDoc\TypeNodeResolverAwareExtension;
use PHPStan\PhpDoc\TypeNodeResolverExtension;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ReflectionProvider\ReflectionProviderProvider;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\IntegerType;
use PHPStan\Type\MixedType;
use PHPStan\Type\StringType;
use PHPStan\Type\Type;
use PHPStan\Type\UnionType;

/**
 * Expands TypePHP's single-argument shorthand `Map<V>` into `Map<DefaultKey, V>` for any
 * 2-template generic class/interface whose first template is a key parameter (`TKey`/`Key`/`K`
 * or bounded by `array-key`), mirroring TypePHP\Internal\Generics\TemplateManager::normalizeGenericArguments().
 */
final class SingleArgKeyValueTypeNodeResolverExtension implements TypeNodeResolverExtension, TypeNodeResolverAwareExtension
{
    /**
     * Built-in PHPDoc / SPL generic types that PHPStan already resolves natively.
     *
     * @var array<string, true>
     */
    private const EXCLUDED_NAMES = [
        'array' => true,
        'non-empty-array' => true,
        'list' => true,
        'non-empty-list' => true,
        'non-empty-array-list' => true,
        'iterable' => true,
        'traversable' => true,
        'iterator' => true,
        'iteratoraggregate' => true,
        'generator' => true,
        'int' => true,
        'integer' => true,
        'float' => true,
        'double' => true,
        'class-string' => true,
        'interface-string' => true,
        'trait-string' => true,
        'enum-string' => true,
        'key-of' => true,
        'value-of' => true,
        'int-mask' => true,
        'int-mask-of' => true,
        'class-string-map' => true,
        'new' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const KEY_TEMPLATE_NAMES = [
        'tkey' => true,
        'key' => true,
        'k' => true,
    ];

    private TypeNodeResolver $typeNodeResolver;

    /**
     * Guards against recursive template resolution while resolving a class's own docblock.
     *
     * @var array<string, true>
     */
    private array $resolvingClasses = [];

    public function __construct(
        private readonly ReflectionProviderProvider $reflectionProviderProvider,
        private readonly bool $enabled = true,
    ) {
    }

    public function setTypeNodeResolver(TypeNodeResolver $typeNodeResolver): void
    {
        $this->typeNodeResolver = $typeNodeResolver;
    }

    public function resolve(TypeNode $typeNode, NameScope $nameScope): ?Type
    {
        if (! $this->enabled || ! ($typeNode instanceof GenericTypeNode) || \count($typeNode->genericTypes) !== 1) {
            return null;
        }

        $rawName = $typeNode->type->name;
        $lowerName = strtolower(ltrim($rawName, '\\'));

        if (isset(self::EXCLUDED_NAMES[$lowerName])) {
            return null;
        }

        if ($nameScope->resolveTemplateTypeName($rawName) !== null || $nameScope->hasTypeAlias($rawName)) {
            return null;
        }

        if ($lowerName === 'self' || $lowerName === 'static' || $lowerName === '$this') {
            $className = $nameScope->getClassName();
            if ($className === null) {
                return null;
            }
        } else {
            $className = $nameScope->resolveStringName($rawName);
        }

        if (isset($this->resolvingClasses[$className])) {
            return null;
        }

        $reflectionProvider = $this->reflectionProviderProvider->getReflectionProvider();
        if (! $reflectionProvider->hasClass($className)) {
            return null;
        }

        $this->resolvingClasses[$className] = true;

        try {
            $classReflection = $reflectionProvider->getClass($className);
            if (! $classReflection->isGeneric()) {
                return null;
            }

            $templateTypes = array_values($classReflection->getTemplateTypeMap()->getTypes());
        } finally {
            unset($this->resolvingClasses[$className]);
        }

        if (\count($templateTypes) !== 2) {
            return null;
        }

        $firstTemplate = $templateTypes[0];
        if (! ($firstTemplate instanceof TemplateType) || ! self::isKeyTemplate($firstTemplate)) {
            return null;
        }

        $defaultKeyType = $firstTemplate->getDefault();
        if ($defaultKeyType === null) {
            $bound = $firstTemplate->getBound();
            $defaultKeyType = $bound instanceof MixedType
                ? new UnionType([new IntegerType(), new StringType()])
                : $bound;
        }

        $rewritten = new GenericTypeNode(
            $typeNode->type,
            [
                $defaultKeyType->toPhpDocNode(),
                $typeNode->genericTypes[0],
            ],
            [
                GenericTypeNode::VARIANCE_INVARIANT,
                $typeNode->variances[0] ?? GenericTypeNode::VARIANCE_INVARIANT,
            ],
        );

        return $this->typeNodeResolver->resolve($rewritten, $nameScope);
    }

    private static function isKeyTemplate(TemplateType $template): bool
    {
        if (isset(self::KEY_TEMPLATE_NAMES[strtolower($template->getName())])) {
            return true;
        }

        $arrayKeyType = new UnionType([new IntegerType(), new StringType()]);

        return $template->getBound()->equals($arrayKeyType);
    }
}
