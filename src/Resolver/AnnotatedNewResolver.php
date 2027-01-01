<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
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

        $candidates = $this->extractMatchingCandidates($rawVarType, $instantiatedClass);

        if ($candidates === []) {
            if ($isChainOnly) {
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

        if (\count($candidates) !== 1) {
            return null;
        }

        $matchedType = $candidates[0]['type'];
        $matchedClassReflection = $candidates[0]['classReflection'];
        $matchedPhpDocNode = $matchedType->toPhpDocNode();
        $matchedIsGeneric = $matchedPhpDocNode instanceof GenericTypeNode
            || $matchedClassReflection->getActiveTemplateTypeMap()->count() > 0;

        if ($isChainOnly && ! $matchedIsGeneric) {
            return null;
        }

        $genericErrors = [];
        $boundMap = null;
        $specializedObjectType = null;

        if ($matchedIsGeneric) {
            $genericErrors = $this->validateGenericClassReflection($matchedType, $matchedClassReflection);

            [$specializedObjectType, $boundMap] = $this->specializeInstantiatedClass(
                $instantiatedClass,
                $matchedType,
                $matchedClassReflection,
                strtolower($node->class->toString()) === 'static',
            );
        } else {
            $specializedObjectType = $matchedType;
        }

        $originalCtorVariant = null;
        if ($boundMap !== null && $instantiatedClass->hasConstructor()) {
            $variants = $instantiatedClass->getConstructor()->getVariants();
            if ($variants !== []) {
                $originalCtorVariant = $this->pickOriginalVariant($variants, $node->getArgs());
            }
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
     * Extracts object candidates from `$varType` (unwrapping nullable / union) that are the
     * instantiated class itself or an ancestor/interface of it.
     *
     * @return list<array{type: Type, classReflection: ClassReflection}>
     */
    private function extractMatchingCandidates(Type $varType, ClassReflection $instantiatedClass): array
    {
        $nonNull = TypeCombinator::removeNull($varType);
        $members = $nonNull instanceof UnionType ? $nonNull->getTypes() : [$nonNull];

        $matches = [];
        foreach ($members as $member) {
            $memberReflections = $member->getObjectClassReflections();
            $bestMatch = null;
            foreach ($memberReflections as $ref) {
                $refName = $ref->getName();
                if ($instantiatedClass->getName() === $refName) {
                    $bestMatch = $ref;

                    break;
                }

                if ($instantiatedClass->is($refName)) {
                    if ($bestMatch === null || $ref->getActiveTemplateTypeMap()->count() > $bestMatch->getActiveTemplateTypeMap()->count()) {
                        $bestMatch = $ref;
                    }
                }
            }

            if ($bestMatch !== null) {
                $matches[] = [
                    'type' => $member,
                    'classReflection' => $bestMatch,
                ];
            }
        }

        return $matches;
    }

    /**
     * Maps a matched generic class/interface reflection onto the instantiated concrete class's TemplateTypeMap.
     *
     * @return array{0: Type, 1: ?TemplateTypeMap}
     */
    private function specializeInstantiatedClass(
        ClassReflection $instantiatedClass,
        Type $matchedType,
        ClassReflection $matchedClassReflection,
        bool $isNewStatic,
    ): array {
        $instantiatedName = $instantiatedClass->getName();
        $activeMap = $matchedClassReflection->getActiveTemplateTypeMap();
        $activeList = $matchedClassReflection->typeMapToList($activeMap);

        if ($matchedClassReflection->getName() === $instantiatedName) {
            $specializedReflection = $instantiatedClass->withTypes($activeList);
            if ($isNewStatic) {
                return [
                    new StaticType($specializedReflection),
                    $activeMap,
                ];
            }

            return [
                new GenericObjectType($instantiatedName, $activeList, null, $specializedReflection),
                $activeMap,
            ];
        }

        // Interface or parent generic @var (e.g. `/** @var BoxInterface<string> */ new Box()`):
        // reverse-project the interface's generic args onto the concrete class's declared templates.
        if ($instantiatedClass->isGeneric() && $activeList !== []) {
            $unspecialized = new GenericObjectType(
                $instantiatedName,
                $instantiatedClass->typeMapToList($instantiatedClass->getTemplateTypeMap()),
            );

            $ancestor = $unspecialized->getAncestorWithClassName($matchedClassReflection->getName());
            if ($ancestor !== null) {
                $matchedGeneric = new GenericObjectType($matchedClassReflection->getName(), $activeList);
                $inferred = $ancestor->inferTemplateTypes($matchedGeneric);
                if ($inferred->count() > 0) {
                    $resolvedMap = $instantiatedClass->getTemplateTypeMap()->map(
                        static fn (string $name, Type $type): Type => $inferred->getType($name) ?? TemplateTypeSubstitutor::resolveToBounds($type),
                    );
                    $resolvedList = $instantiatedClass->typeMapToList($resolvedMap);
                    $specializedReflection = $instantiatedClass->withTypes($resolvedList);
                    $concrete = new GenericObjectType($instantiatedName, $resolvedList, null, $specializedReflection);

                    return [
                        $isNewStatic ? new StaticType($specializedReflection) : $concrete,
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
    private function validateGenericClassReflection(Type $matchedType, ClassReflection $classReflection): array
    {
        $errors = [];
        $className = $classReflection->getDisplayName(false);
        $declaredMap = $classReflection->getTemplateTypeMap();
        $declaredTemplates = array_values($declaredMap->getTypes());
        $declaredCount = \count($declaredTemplates);

        $activeMap = $classReflection->getActiveTemplateTypeMap();
        $activeTypes = $classReflection->typeMapToList($activeMap);
        $phpDocNode = $matchedType->toPhpDocNode();
        $providedCount = $phpDocNode instanceof GenericTypeNode
            ? \count($phpDocNode->genericTypes)
            : \count($activeTypes);

        if ($declaredCount === 0) {
            $errors[] = [
                'identifier' => 'typephp.annotatedNew.notGeneric',
                'message' => \sprintf(
                    'Inline @var specifies generic type %s, but %s %s is not generic.',
                    $matchedType->describe(VerbosityLevel::typeOnly()),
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
                    $matchedType->describe(VerbosityLevel::typeOnly()),
                    $providedCount,
                    $providedCount === 1 ? 'type' : 'types',
                    $classReflection->isInterface() ? 'interface' : 'class',
                    $className,
                    $requiredCount === $declaredCount ? (string) $declaredCount : \sprintf('%d-%d', $requiredCount, $declaredCount),
                    implode(', ', $templateNames),
                ),
            ];
        }

        $docVariances = $phpDocNode instanceof GenericTypeNode ? $phpDocNode->variances : [];

        foreach ($declaredTemplates as $index => $template) {
            if (! ($template instanceof TemplateType)) {
                continue;
            }

            if (($docVariances[$index] ?? null) === GenericTypeNode::VARIANCE_BIVARIANT) {
                continue;
            }

            $argType = $activeMap->getType($template->getName());
            if ($argType === null) {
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
                TemplateTypeSubstitutor::resolveToBounds(
                    TemplateTypeSubstitutor::substitute($template->getBound(), $activeMap),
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
                        $matchedType->describe(VerbosityLevel::typeOnly()),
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

    /**
     * @param non-empty-list<ParametersAcceptor> $variants
     * @param array<Node\Arg> $args
     */
    private function pickOriginalVariant(array $variants, array $args): ParametersAcceptor
    {
        if (\count($variants) === 1) {
            return $variants[0];
        }

        $argCount = \count($args);
        foreach ($variants as $variant) {
            $params = $variant->getParameters();
            $min = 0;
            foreach ($params as $param) {
                if (! $param->isOptional() && ! $param->isVariadic()) {
                    $min++;
                }
            }
            $max = $variant->isVariadic() ? PHP_INT_MAX : \count($params);
            if ($argCount >= $min && $argCount <= $max) {
                return $variant;
            }
        }

        return $variants[0];
    }
}
