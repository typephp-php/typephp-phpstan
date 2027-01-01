<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PhpParser\Node;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionVariant;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Parser\ParsedTemplateBind;
use TypePHP\PHPStan\Parser\TemplateBindParser;
use TypePHP\PHPStan\Reflection\BoundParameterReflection;

final class TemplateBindResolver
{
    /**
     * Re-entrancy guard keyed by spl_object_id($call).
     *
     * @var array<int, true>
     */
    private array $resolvingClosureParams = [];

    public function __construct(
        private readonly TemplateBindParser $parser,
        private readonly ScopeTypeResolver $scopeTypeResolver,
        private readonly ReflectionProvider $reflectionProvider,
    ) {
    }

    public function resolve(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node,
        Scope $scope,
    ): ?TemplateBindResolution {
        if ($node->isFirstClassCallable()) {
            return null;
        }

        $docText = $node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC);
        if (! \is_string($docText) || $docText === '') {
            return null;
        }

        $parsed = $this->parser->parseDocString($docText);
        if ($parsed === null) {
            return null;
        }

        if (! $parsed->isValid()) {
            return new TemplateBindResolution(
                parsed: $parsed,
                calleeLabel: 'callable',
                originalVariant: null,
                declaredTemplateTypeMap: null,
                explicitBoundTypes: [],
                mergedTemplateTypeMap: null,
                specializedReturnType: null,
                errors: [[
                    'identifier' => 'typephp.templateBind.syntax',
                    'message' => $parsed->syntaxError ?? 'Invalid @template-bind syntax.',
                ]],
            );
        }

        $callee = $this->resolveCallee($node, $scope);
        if ($callee === null) {
            return null;
        }

        $calleeLabel = $callee['label'];
        $rawVariants = $callee['variants'];
        $nullsafeCanBeNull = $callee['nullsafeCanBeNull'];
        $fallbackClassTemplates = $callee['fallbackClassTemplates'];

        if ($rawVariants === []) {
            return null;
        }

        $callArgs = $node->getArgs();
        $originalVariant = $this->pickOriginalVariant($rawVariants, $callArgs);

        $declaredTemplateMap = $originalVariant->getTemplateTypeMap();
        $declaredTypes = $declaredTemplateMap->getTypes();

        if ($declaredTypes === [] && $fallbackClassTemplates !== null && $fallbackClassTemplates->count() > 0) {
            $declaredTemplateMap = $fallbackClassTemplates;
            $declaredTypes = $fallbackClassTemplates->getTypes();
        }

        $declaredTemplateList = [];
        foreach ($declaredTypes as $tName => $tType) {
            if ($tType instanceof TemplateType) {
                $declaredTemplateList[] = [$tName, $tType];
            }
        }

        if ($declaredTemplateList === []) {
            return new TemplateBindResolution(
                parsed: $parsed,
                calleeLabel: $calleeLabel,
                originalVariant: $originalVariant,
                declaredTemplateTypeMap: null,
                explicitBoundTypes: [],
                mergedTemplateTypeMap: null,
                specializedReturnType: null,
                errors: [[
                    'identifier' => 'typephp.templateBind.notGeneric',
                    'message' => \sprintf(
                        'Tag %s cannot be applied to %s because it declares no @template parameters.',
                        $parsed->tagName,
                        $calleeLabel,
                    ),
                ]],
            );
        }

        $errors = [];
        $providedCount = \count($parsed->args);
        $declaredCount = \count($declaredTemplateList);

        if ($providedCount > $declaredCount) {
            $errors[] = [
                'identifier' => 'typephp.templateBind.tooManyTypes',
                'message' => \sprintf(
                    'Tag %s specifies %d type arguments for %s, but only %d @template %s declared.',
                    $parsed->tagName,
                    $providedCount,
                    $calleeLabel,
                    $declaredCount,
                    $declaredCount === 1 ? 'parameter is' : 'parameters are',
                ),
            ];
        }

        $partition = $this->partitionTemplateArgs(
            $declaredTemplateList,
            $declaredTemplateMap,
            $parsed,
            $calleeLabel,
            $scope,
        );
        $explicitBoundTypes = $partition['explicit'];
        $remainingTemplates = $partition['remaining'];
        $errors = [...$errors, ...$partition['errors']];

        $explicitMap = new TemplateTypeMap($explicitBoundTypes);

        // Scope-aware substitution locks only the callee's own templates without touching
        // enclosing caller templates (even if they share the same template name, e.g. `T`).
        $remainingMap = new TemplateTypeMap(array_map(
            static fn (Type $t): Type => TemplateTypeSubstitutor::substitute($t, $explicitMap, $declaredTemplateMap),
            $remainingTemplates,
        ));

        $boundParameters = [];
        foreach ($originalVariant->getParameters() as $param) {
            $boundParameters[] = new BoundParameterReflection(
                $param,
                TemplateTypeSubstitutor::substitute($param->getType(), $explicitMap, $declaredTemplateMap),
            );
        }

        $partiallyBoundReturn = TemplateTypeSubstitutor::substitute(
            $originalVariant->getReturnType(),
            $explicitMap,
            $declaredTemplateMap,
        );

        $partiallyBoundVariant = new FunctionVariant(
            $remainingMap,
            null,
            $boundParameters,
            $originalVariant->isVariadic(),
            $partiallyBoundReturn,
        );

        $finalVariant = ParametersAcceptorSelector::selectFromArgs(
            $scope,
            $callArgs,
            [$partiallyBoundVariant],
        );

        $inferredForRemaining = $finalVariant->getResolvedTemplateTypeMap()->getTypes();

        /** @var array<string, Type> $mergedTypes */
        $mergedTypes = [];
        /** @var array<string, Type> $remainingResolvedTypes */
        $remainingResolvedTypes = [];

        foreach ($declaredTemplateList as [$templateName, $templateType]) {
            if (isset($explicitBoundTypes[$templateName])) {
                $mergedTypes[$templateName] = $explicitBoundTypes[$templateName];
            } elseif (isset($inferredForRemaining[$templateName]) && ! ($inferredForRemaining[$templateName] instanceof ErrorType)) {
                $mergedTypes[$templateName] = $inferredForRemaining[$templateName];
                $remainingResolvedTypes[$templateName] = $inferredForRemaining[$templateName];
            } else {
                $defaultOrBound = $templateType->getDefault() ?? $templateType->getBound();
                $resolvedFallback = TemplateTypeSubstitutor::resolveToBounds(
                    TemplateTypeSubstitutor::substitute($defaultOrBound, $explicitMap, $declaredTemplateMap),
                    $declaredTemplateMap,
                );
                $mergedTypes[$templateName] = $resolvedFallback;
                $remainingResolvedTypes[$templateName] = $resolvedFallback;
            }
        }

        $mergedMap = new TemplateTypeMap($mergedTypes);
        $remainingResolvedMap = new TemplateTypeMap($remainingResolvedTypes);

        // Validate upper bounds (supporting F-bounds and cross-template bounds via $mergedMap).
        foreach ($declaredTemplateList as [$templateName, $templateType]) {
            if (! isset($explicitBoundTypes[$templateName])) {
                continue;
            }

            $boundArg = $explicitBoundTypes[$templateName];
            $resolvedBound = TypeUtils::resolveLateResolvableTypes(
                TemplateTypeSubstitutor::resolveToBounds(
                    TemplateTypeSubstitutor::substitute($templateType->getBound(), $mergedMap, $declaredTemplateMap),
                    $declaredTemplateMap,
                ),
            );

            $isSuper = $resolvedBound->isSuperTypeOf($boundArg);
            if (! $isSuper->yes()) {
                $verbosity = VerbosityLevel::getRecommendedLevelByType($resolvedBound, $boundArg);
                $errors[] = [
                    'identifier' => 'typephp.templateBind.bound',
                    'message' => \sprintf(
                        'Type %s in %s does not satisfy upper bound %s of template %s in %s.',
                        $boundArg->describe($verbosity),
                        $parsed->tagName,
                        $resolvedBound->describe($verbosity),
                        $templateName,
                        $calleeLabel,
                    ),
                ];
            }
        }

        // $finalVariant->getReturnType() already has $explicitMap substituted; only substitute
        // remaining wildcard/default templates and resolve callee-scoped templates to bounds.
        $specializedReturnType = TemplateTypeSubstitutor::toArgument(
            TypeUtils::resolveLateResolvableTypes(
                TemplateTypeSubstitutor::resolveToBounds(
                    TemplateTypeSubstitutor::substitute($finalVariant->getReturnType(), $remainingResolvedMap, $declaredTemplateMap),
                    $declaredTemplateMap,
                ),
            ),
            $scope,
        );

        if ($nullsafeCanBeNull) {
            $specializedReturnType = TypeCombinator::addNull($specializedReturnType);
        }

        return new TemplateBindResolution(
            parsed: $parsed,
            calleeLabel: $calleeLabel,
            originalVariant: $originalVariant,
            declaredTemplateTypeMap: $declaredTemplateMap,
            explicitBoundTypes: $explicitBoundTypes,
            mergedTemplateTypeMap: $mergedMap,
            specializedReturnType: $specializedReturnType,
            errors: $errors,
        );
    }

    /**
     * @return array{
     *     label: string,
     *     variants: list<ParametersAcceptor>,
     *     nullsafeCanBeNull: bool,
     *     fallbackClassTemplates: ?TemplateTypeMap
     * }|null
     */
    private function resolveCallee(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node,
        Scope $scope,
    ): ?array {
        if ($node instanceof Node\Expr\FuncCall) {
            if ($node->name instanceof Node\Name) {
                if (! $this->reflectionProvider->hasFunction($node->name, $scope)) {
                    return null;
                }

                $fn = $this->reflectionProvider->getFunction($node->name, $scope);

                return [
                    'label' => \sprintf('function %s()', $fn->getName()),
                    'variants' => $fn->getVariants(),
                    'nullsafeCanBeNull' => false,
                    'fallbackClassTemplates' => null,
                ];
            }

            $callableType = $scope->getType($node->name);
            if (! $callableType->isCallable()->yes()) {
                return null;
            }

            $acceptors = $callableType->getCallableParametersAcceptors($scope);
            if ($acceptors === []) {
                return null;
            }

            return [
                'label' => \sprintf('callable %s', $callableType->describe(VerbosityLevel::typeOnly())),
                'variants' => $acceptors,
                'nullsafeCanBeNull' => false,
                'fallbackClassTemplates' => null,
            ];
        }

        if (! ($node->name instanceof Node\Identifier)) {
            return null;
        }

        $methodName = $node->name->toString();

        if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
            $receiverType = $scope->getType($node->var);
            $nullsafeCanBeNull = $node instanceof Node\Expr\NullsafeMethodCall && TypeCombinator::containsNull($receiverType);
            $targetType = $node instanceof Node\Expr\NullsafeMethodCall
                ? TypeCombinator::removeNull($receiverType)
                : $receiverType;

            $method = $scope->getMethodReflection($targetType, $methodName);
            if ($method === null) {
                return null;
            }

            return [
                'label' => \sprintf('method %s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName()),
                'variants' => $method->getVariants(),
                'nullsafeCanBeNull' => $nullsafeCanBeNull,
                'fallbackClassTemplates' => null,
            ];
        }

        $classType = $node->class instanceof Node\Name
            ? $scope->resolveTypeByName($node->class)
            : $scope->getType($node->class);

        $method = $scope->getMethodReflection($classType, $methodName);
        if ($method === null) {
            return null;
        }

        $declaringClass = $method->getDeclaringClass();

        return [
            'label' => \sprintf('static method %s::%s()', $declaringClass->getDisplayName(), $method->getName()),
            'variants' => $method->getVariants(),
            'nullsafeCanBeNull' => false,
            'fallbackClassTemplates' => $declaringClass->isGeneric() ? $declaringClass->getTemplateTypeMap() : null,
        ];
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

    /**
     * Resolves the bound callable parameter type for Function/Method/StaticMethod
     * ParameterClosureTypeExtensions without evaluating closure arguments (avoiding recursion).
     *
     * @param list<ParametersAcceptor> $variants
     */
    public function resolveClosureParameterType(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\StaticCall $node,
        ParameterReflection $parameter,
        array $variants,
        Scope $scope,
        ?TemplateTypeMap $fallbackClassTemplates = null,
    ): ?Type {
        if ($node->isFirstClassCallable() || $variants === []) {
            return null;
        }

        $docText = $node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC);
        if (! \is_string($docText) || $docText === '') {
            return null;
        }

        $nodeId = spl_object_id($node);
        if (isset($this->resolvingClosureParams[$nodeId])) {
            return null;
        }

        $parsed = $this->parser->parseDocString($docText);
        if ($parsed === null || ! $parsed->isValid()) {
            return null;
        }

        $callArgs = $node->getArgs();
        $originalVariant = $this->pickOriginalVariant($variants, $callArgs);
        $declaredTemplateMap = $originalVariant->getTemplateTypeMap();
        $declaredTypes = $declaredTemplateMap->getTypes();

        if ($declaredTypes === [] && $fallbackClassTemplates !== null && $fallbackClassTemplates->count() > 0) {
            $declaredTemplateMap = $fallbackClassTemplates;
            $declaredTypes = $fallbackClassTemplates->getTypes();
        }

        $declaredTemplateList = [];
        foreach ($declaredTypes as $tName => $tType) {
            if ($tType instanceof TemplateType) {
                $declaredTemplateList[] = [$tName, $tType];
            }
        }

        if ($declaredTemplateList === []) {
            return null;
        }

        $this->resolvingClosureParams[$nodeId] = true;

        try {
            $partition = $this->partitionTemplateArgs(
                $declaredTemplateList,
                $declaredTemplateMap,
                $parsed,
                'callable',
                $scope,
            );
            $explicitBoundTypes = $partition['explicit'];
            $remainingTemplates = $partition['remaining'];

            $inferredTypes = $remainingTemplates !== []
                ? $this->inferWildcardsFromNonClosureArgs(
                    $originalVariant,
                    $callArgs,
                    $parameter->getName(),
                    $remainingTemplates,
                    $declaredTemplateMap,
                    $scope,
                )
                : [];

            $boundMap = new TemplateTypeMap([...$inferredTypes, ...$explicitBoundTypes]);

            $targetParamType = $parameter->getType();
            foreach ($originalVariant->getParameters() as $variantParam) {
                if ($variantParam->getName() === $parameter->getName()) {
                    $targetParamType = $variantParam->getType();

                    break;
                }
            }

            $substituted = TypeUtils::resolveLateResolvableTypes(
                TemplateTypeSubstitutor::resolveToBounds(
                    TemplateTypeSubstitutor::substitute($targetParamType, $boundMap, $declaredTemplateMap),
                    $declaredTemplateMap,
                ),
            );

            $nonNull = TypeCombinator::removeNull($substituted);
            if ($nonNull->isCallable()->yes()) {
                return $nonNull;
            }

            if ($nonNull instanceof UnionType) {
                $callableBranches = [];
                foreach ($nonNull->getTypes() as $member) {
                    if ($member->isCallable()->yes()) {
                        $callableBranches[] = $member;
                    }
                }

                if (\count($callableBranches) === 1) {
                    return $callableBranches[0];
                }
            }

            return null;
        } finally {
            unset($this->resolvingClosureParams[$nodeId]);
        }
    }

    /**
     * @param list<array{0: string, 1: TemplateType}> $declaredTemplateList
     *
     * @return array{
     *     explicit: array<string, Type>,
     *     remaining: array<string, Type>,
     *     errors: list<array{identifier: string, message: string}>
     * }
     */
    private function partitionTemplateArgs(
        array $declaredTemplateList,
        TemplateTypeMap $declaredTemplateMap,
        ParsedTemplateBind $parsed,
        string $calleeLabel,
        Scope $scope,
    ): array {
        /** @var array<string, Type> $explicitBoundTypes */
        $explicitBoundTypes = [];
        /** @var array<string, Type> $remainingTemplates */
        $remainingTemplates = [];
        /** @var list<array{identifier: string, message: string}> $errors */
        $errors = [];

        foreach ($declaredTemplateList as $index => [$templateName, $templateType]) {
            if (\array_key_exists($index, $parsed->args)) {
                $rawArg = $parsed->args[$index];
                if ($rawArg === null) {
                    // Explicit `*` wildcard — leave for normal argument inference even if a default exists.
                    $remainingTemplates[$templateName] = $templateType;

                    continue;
                }

                $resolvedArgType = $this->scopeTypeResolver->resolveTypeString($rawArg, $scope);

                if ($resolvedArgType instanceof ErrorType) {
                    $errors[] = [
                        'identifier' => 'typephp.templateBind.unresolvableType',
                        'message' => \sprintf(
                            'Type argument #%d (%s) in %s for template %s of %s could not be resolved.',
                            $index + 1,
                            $rawArg,
                            $parsed->tagName,
                            $templateName,
                            $calleeLabel,
                        ),
                    ];
                    $remainingTemplates[$templateName] = $templateType;

                    continue;
                }

                foreach ($resolvedArgType->getReferencedClasses() as $referencedClass) {
                    if (! $this->reflectionProvider->hasClass($referencedClass)) {
                        $errors[] = [
                            'identifier' => 'typephp.templateBind.unknownClass',
                            'message' => \sprintf(
                                'Tag %s references unknown class %s.',
                                $parsed->tagName,
                                $referencedClass,
                            ),
                        ];
                    }
                }

                $explicitBoundTypes[$templateName] = $resolvedArgType;

                continue;
            }

            // Omitted trailing slot: matches TypePHP ParamChecker::applyExplicitTemplateBinds() —
            // lock to declared specialized default if present (and resolved), otherwise infer normally.
            $defaultType = $templateType->getDefault();
            if ($defaultType !== null && ! self::isUnspecializedDefault($templateType, $defaultType)) {
                $appliedMap = new TemplateTypeMap($explicitBoundTypes);
                $resolvedDefault = TypeUtils::resolveLateResolvableTypes(
                    TemplateTypeSubstitutor::substitute($defaultType, $appliedMap, $declaredTemplateMap),
                );

                if (! self::referencesRemainingTemplates($resolvedDefault, $remainingTemplates, $declaredTemplateMap)) {
                    $explicitBoundTypes[$templateName] = $resolvedDefault;

                    continue;
                }
            }

            $remainingTemplates[$templateName] = $templateType;
        }

        return [
            'explicit' => $explicitBoundTypes,
            'remaining' => $remainingTemplates,
            'errors' => $errors,
        ];
    }

    /**
     * Infers `*` wildcard / omitted template slots using only non-closure arguments
     * so PHPStan never recurses back into the closure currently being typed.
     *
     * @param array<Node\Arg> $callArgs
     * @param array<string, Type> $remainingTemplates
     *
     * @return array<string, Type>
     */
    private function inferWildcardsFromNonClosureArgs(
        ParametersAcceptor $originalVariant,
        array $callArgs,
        string $closureParamName,
        array $remainingTemplates,
        TemplateTypeMap $declaredTemplateMap,
        Scope $scope,
    ): array {
        $reorderedArgs = ArgumentsNormalizer::reorderArgs($originalVariant, $callArgs);
        if ($reorderedArgs === null) {
            return [];
        }

        $parameters = $originalVariant->getParameters();
        $paramCount = \count($parameters);
        if ($paramCount === 0) {
            return [];
        }

        $lastParameter = $parameters[$paramCount - 1];
        /** @var array<string, Type> $inferredTypes */
        $inferredTypes = [];

        foreach ($reorderedArgs as $index => $arg) {
            if (
                $arg->unpack
                || $arg->value instanceof Node\Expr\Closure
                || $arg->value instanceof Node\Expr\ArrowFunction
            ) {
                continue;
            }

            $argParam = $parameters[$index] ?? ($lastParameter->isVariadic() ? $lastParameter : null);
            if ($argParam === null || $argParam->getName() === $closureParamName) {
                continue;
            }

            $argType = $scope->getType($arg->value);
            if ($argType->isArray()->yes() && $argType->isIterableAtLeastOnce()->no()) {
                continue;
            }

            $inferred = $argParam->getType()->inferTemplateTypes($argType);
            foreach ($inferred->getTypes() as $tName => $inferredType) {
                if (! isset($remainingTemplates[$tName]) || isset($inferredTypes[$tName])) {
                    continue;
                }

                if ($inferredType instanceof ErrorType || $inferredType instanceof NeverType) {
                    continue;
                }

                if (! ($inferredType instanceof TemplateType) && $inferredType instanceof MixedType) {
                    continue;
                }

                $declared = $declaredTemplateMap->getType($tName);
                if ($declared instanceof TemplateType) {
                    $inferredTypes[$tName] = $inferredType;
                }
            }
        }

        return $inferredTypes;
    }

    private static function isUnspecializedDefault(TemplateType $templateType, Type $defaultType): bool
    {
        if (! ($defaultType instanceof TemplateType) && $defaultType instanceof MixedType) {
            return true;
        }

        return $defaultType->equals($templateType->getBound());
    }

    /**
     * @param array<string, Type> $remainingTemplates
     */
    private static function referencesRemainingTemplates(
        Type $type,
        array $remainingTemplates,
        TemplateTypeMap $declaredTemplateMap,
    ): bool {
        if ($remainingTemplates === []) {
            return false;
        }

        $found = false;

        TypeTraverser::map($type, static function (Type $current, callable $traverse) use ($remainingTemplates, $declaredTemplateMap, &$found): Type {
            if ($found) {
                return $current;
            }

            if ($current instanceof TemplateType && isset($remainingTemplates[$current->getName()])) {
                $declared = $declaredTemplateMap->getType($current->getName());
                if ($declared instanceof TemplateType && $declared->getScope()->equals($current->getScope())) {
                    $found = true;

                    return $current;
                }
            }

            return $traverse($current);
        });

        return $found;
    }
}
