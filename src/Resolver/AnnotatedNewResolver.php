<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\ResolvedFunctionVariant;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;

final class AnnotatedNewResolver
{
    public function __construct(
        private readonly ScopeTypeResolver $scopeTypeResolver,
        private readonly ReflectionProvider $reflectionProvider,
    ) {
    }

    public function resolve(Node\Expr\New_ $node, Scope $scope): ?AnnotatedNewResolution
    {
        $docText = $node->getAttribute(AnnotationAttributes::NEW_VAR_DOC);
        if (! \is_string($docText) || $docText === '') {
            return null;
        }

        $isChainOnly = $node->getAttribute(AnnotationAttributes::NEW_VAR_CHAIN_ONLY) === true;

        if (! ($node->class instanceof Node\Name)) {
            return null;
        }

        $className = $scope->resolveName($node->class);
        if (! $this->reflectionProvider->hasClass($className)) {
            return null;
        }

        $instantiatedClass = $this->reflectionProvider->getClass($className);
        $rawVarType = $this->scopeTypeResolver->resolveUnnamedVarDoc($docText, $scope);
        if ($rawVarType === null) {
            return null;
        }

        if ($rawVarType instanceof ErrorType) {
            return new AnnotatedNewResolution(
                instantiatedClass: $instantiatedClass,
                rawVarType: $rawVarType,
                specializedObjectType: null,
                boundTemplateTypeMap: null,
                originalConstructorVariant: null,
                isChainOnly: $isChainOnly,
                unresolvableType: true,
                classMismatch: false,
                genericErrors: [],
            );
        }

        $candidates = $this->extractMatchingObjectTypes($rawVarType, $instantiatedClass);

        if ($candidates === []) {
            if ($isChainOnly) {
                // Outer @var on a chained expression like `/** @var string */ $s = (new Box())->getName();`
                // describes the chain result, not the root `new` expression.
                return null;
            }

            return new AnnotatedNewResolution(
                instantiatedClass: $instantiatedClass,
                rawVarType: $rawVarType,
                specializedObjectType: null,
                boundTemplateTypeMap: null,
                originalConstructorVariant: null,
                isChainOnly: false,
                unresolvableType: false,
                classMismatch: true,
                genericErrors: [],
            );
        }

        // For chain-only outer @var, only specialize if the candidate actually carries generic args.
        if (\count($candidates) !== 1) {
            return null;
        }

        $matchedType = $candidates[0];
        $matchedIsGeneric = $matchedType instanceof GenericObjectType;

        if ($isChainOnly && ! $matchedIsGeneric) {
            return null;
        }

        $genericErrors = [];
        $boundMap = null;
        $specializedObjectType = null;

        if ($matchedType instanceof GenericObjectType) {
            $targetClassReflection = $matchedType->getClassReflection()
                ?? ($this->reflectionProvider->hasClass($matchedType->getClassName())
                    ? $this->reflectionProvider->getClass($matchedType->getClassName())
                    : null);

            if ($targetClassReflection !== null) {
                $genericErrors = $this->validateGenericObjectType($matchedType, $targetClassReflection);
            }

            [$specializedObjectType, $boundMap] = $this->specializeInstantiatedClass(
                $instantiatedClass,
                $matchedType,
                strtolower($node->class->toString()) === 'static',
            );
        } else {
            // Non-generic @var matching the instantiated class (e.g. `/** @var Concrete */ new Concrete()`).
            $specializedObjectType = $matchedType;
        }

        $originalCtorVariant = null;
        if ($boundMap !== null && $instantiatedClass->hasConstructor()) {
            $ctor = $instantiatedClass->getConstructor();
            $variants = $ctor->getVariants();
            $selected = ParametersAcceptorSelector::selectFromArgs(
                $scope,
                $node->getArgs(),
                $variants,
                $ctor->getNamedArgumentsVariants(),
            );

            $originalCtorVariant = \count($variants) === 1
                ? $variants[0]
                : ($selected instanceof ResolvedFunctionVariant ? $selected->getOriginalParametersAcceptor() : $selected);
        }

        return new AnnotatedNewResolution(
            instantiatedClass: $instantiatedClass,
            rawVarType: $rawVarType,
            specializedObjectType: $specializedObjectType,
            boundTemplateTypeMap: $boundMap,
            originalConstructorVariant: $originalCtorVariant,
            isChainOnly: $isChainOnly,
            unresolvableType: false,
            classMismatch: false,
            genericErrors: $genericErrors,
        );
    }

    /**
     * Extracts object types from `$varType` (unwrapping nullable / union) that are the instantiated
     * class itself or an ancestor/interface of it.
     *
     * @return list<ObjectType>
     */
    private function extractMatchingObjectTypes(Type $varType, ClassReflection $instantiatedClass): array
    {
        $nonNull = TypeCombinator::removeNull($varType);
        $members = $nonNull instanceof UnionType ? $nonNull->getTypes() : [$nonNull];

        $matches = [];
        foreach ($members as $member) {
            if ($member instanceof StaticType) {
                $staticClass = $member->getClassName();
                if ($instantiatedClass->getName() === $staticClass || $instantiatedClass->is($staticClass)) {
                    $matches[] = $member->getStaticObjectType() instanceof ObjectType
                        ? $member->getStaticObjectType()
                        : new ObjectType($staticClass);
                }

                continue;
            }

            if ($member instanceof ObjectType) {
                $memberClass = $member->getClassName();
                if ($instantiatedClass->getName() === $memberClass || $instantiatedClass->is($memberClass)) {
                    $matches[] = $member;
                }
            }
        }

        return $matches;
    }

    /**
     * Maps a matched GenericObjectType (either the exact class or a parent/interface) onto the
     * instantiated concrete class's TemplateTypeMap.
     *
     * @return array{0: Type, 1: ?TemplateTypeMap}
     */
    private function specializeInstantiatedClass(
        ClassReflection $instantiatedClass,
        GenericObjectType $matchedType,
        bool $isNewStatic,
    ): array {
        $instantiatedName = $instantiatedClass->getName();

        if ($matchedType->getClassName() === $instantiatedName) {
            $boundMap = $instantiatedClass->typeMapFromList($matchedType->getTypes());
            if ($isNewStatic) {
                return [
                    new StaticType($instantiatedClass->withTypes($matchedType->getTypes())),
                    $boundMap,
                ];
            }

            return [$matchedType, $boundMap];
        }

        // Interface or parent generic @var (e.g. `/** @var CollectionInterface<int> */ new ArrayCollection()`):
        // reverse-project the interface's generic args onto ArrayCollection's declared templates.
        if ($instantiatedClass->isGeneric()) {
            $unspecialized = new GenericObjectType(
                $instantiatedName,
                $instantiatedClass->typeMapToList($instantiatedClass->getTemplateTypeMap()),
            );

            $ancestor = $unspecialized->getAncestorWithClassName($matchedType->getClassName());
            if ($ancestor !== null) {
                $inferred = $ancestor->inferTemplateTypes($matchedType);
                if ($inferred->count() > 0) {
                    $resolvedMap = $instantiatedClass->getTemplateTypeMap()->map(
                        static fn (string $name, Type $type): Type => $inferred->getType($name) ?? TemplateTypeHelper::resolveToBounds($type),
                    );
                    $resolvedList = $instantiatedClass->typeMapToList($resolvedMap);
                    $concrete = new GenericObjectType($instantiatedName, $resolvedList, null, $instantiatedClass);

                    return [
                        $isNewStatic ? new StaticType($instantiatedClass->withTypes($resolvedList)) : $concrete,
                        $resolvedMap,
                    ];
                }
            }
        }

        return [$matchedType, null];
    }

    /**
     * Validates generic argument count, unknown classes, and template upper bounds (including F-bounds).
     *
     * @return list<array{identifier: string, message: string}>
     */
    private function validateGenericObjectType(GenericObjectType $genericType, ClassReflection $classReflection): array
    {
        $errors = [];
        $className = $classReflection->getDisplayName(false);
        $declaredMap = $classReflection->getTemplateTypeMap();
        $declaredTemplates = array_values($declaredMap->getTypes());
        $declaredCount = \count($declaredTemplates);
        $providedTypes = $genericType->getTypes();
        $providedCount = \count($providedTypes);

        if ($declaredCount === 0) {
            $errors[] = [
                'identifier' => 'typephp.annotatedNew.notGeneric',
                'message' => \sprintf(
                    'Inline @var specifies generic type %s, but %s %s is not generic.',
                    $genericType->describe(VerbosityLevel::typeOnly()),
                    $classReflection->isInterface() ? 'interface' : 'class',
                    $className,
                ),
            ];

            return $errors;
        }

        $requiredCount = 0;
        foreach ($declaredTemplates as $template) {
            if ($template instanceof TemplateType && $template->getDefault() === null) {
                $requiredCount++;
            }
        }

        if ($providedCount < $requiredCount || $providedCount > $declaredCount) {
            $templateNames = array_map(
                static fn (Type $t): string => $t instanceof TemplateType ? $t->getName() : $t->describe(VerbosityLevel::typeOnly()),
                $declaredTemplates,
            );

            $errors[] = [
                'identifier' => 'typephp.annotatedNew.templateCount',
                'message' => \sprintf(
                    'Generic type %s in inline @var specifies %d template %s, but %s %s expects %s (%s).',
                    $genericType->describe(VerbosityLevel::typeOnly()),
                    $providedCount,
                    $providedCount === 1 ? 'type' : 'types',
                    $classReflection->isInterface() ? 'interface' : 'class',
                    $className,
                    $requiredCount === $declaredCount ? (string) $declaredCount : \sprintf('%d-%d', $requiredCount, $declaredCount),
                    implode(', ', $templateNames),
                ),
            ];
        }

        $boundMap = $classReflection->typeMapFromList($providedTypes);

        foreach ($declaredTemplates as $index => $template) {
            if (! ($template instanceof TemplateType) || ! isset($providedTypes[$index])) {
                continue;
            }

            $argType = $providedTypes[$index];
            $variances = $genericType->getVariances();
            $variance = $variances[$index] ?? TemplateTypeVariance::createInvariant();
            if ($variance->bivariant()) {
                continue;
            }

            if ($argType instanceof ErrorType) {
                $errors[] = [
                    'identifier' => 'typephp.annotatedNew.unresolvableType',
                    'message' => \sprintf(
                        'Inline @var template argument #%d for template %s of %s could not be resolved.',
                        $index + 1,
                        $template->getName(),
                        $className,
                    ),
                ];

                continue;
            }

            foreach ($argType->getReferencedClasses() as $referencedClass) {
                if (! $this->reflectionProvider->hasClass($referencedClass)) {
                    $errors[] = [
                        'identifier' => 'typephp.annotatedNew.unknownClass',
                        'message' => \sprintf(
                            'Inline @var references unknown class %s.',
                            $referencedClass,
                        ),
                    ];
                }
            }

            $resolvedBound = TypeUtils::resolveLateResolvableTypes(
                TemplateTypeHelper::resolveToBounds(
                    TemplateTypeHelper::resolveTemplateTypes($template->getBound(), $boundMap),
                ),
            );

            $isSuper = $resolvedBound->isSuperTypeOf($argType);
            if (! $isSuper->yes()) {
                $verbosity = VerbosityLevel::getRecommendedLevelByType($resolvedBound, $argType);
                $errors[] = [
                    'identifier' => 'typephp.annotatedNew.templateBound',
                    'message' => \sprintf(
                        'Type %s in inline @var %s is not subtype of template type %s of %s in %s %s.',
                        $argType->describe($verbosity),
                        $genericType->describe(VerbosityLevel::typeOnly()),
                        $template->getName(),
                        $resolvedBound->describe($verbosity),
                        $classReflection->isInterface() ? 'interface' : 'class',
                        $className,
                    ),
                ];
            }
        }

        return $errors;
    }
}
