<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionVariant;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Reflection\ResolvedFunctionVariant;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Parser\TemplateBindParser;
use TypePHP\PHPStan\Reflection\BoundParameterReflection;

final class TemplateBindResolver
{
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
        $namedVariants = $callee['namedVariants'];
        $nullsafeCanBeNull = $callee['nullsafeCanBeNull'];
        $fallbackClassTemplates = $callee['fallbackClassTemplates'];

        $callArgs = $node->getArgs();
        $selected = ParametersAcceptorSelector::selectFromArgs($scope, $callArgs, $rawVariants, $namedVariants);
        $originalVariant = \count($rawVariants) === 1
            ? $rawVariants[0]
            : ($selected instanceof ResolvedFunctionVariant ? $selected->getOriginalParametersAcceptor() : $selected);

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
                    'Tag %s specifies %d type %s for %s, but only %d @template %s declared.',
                    $parsed->tagName,
                    $providedCount,
                    $providedCount === 1 ? 'argument' : 'arguments',
                    $calleeLabel,
                    $declaredCount,
                    $declaredCount === 1 ? 'parameter is' : 'parameters are',
                ),
            ];
        }

        /** @var array<string, Type> $explicitBoundTypes */
        $explicitBoundTypes = [];
        /** @var array<string, Type> $remainingTemplates */
        $remainingTemplates = [];

        foreach ($declaredTemplateList as $index => [$templateName, $templateType]) {
            if (\array_key_exists($index, $parsed->args) && $parsed->args[$index] !== null) {
                $rawArg = $parsed->args[$index];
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
            } else {
                $remainingTemplates[$templateName] = $templateType;
            }
        }

        $explicitMap = new TemplateTypeMap($explicitBoundTypes);

        // Build a partially-bound FunctionVariant where explicitly bound templates are locked,
        // and let PHPStan's ParametersAcceptorSelector infer remaining `*`/omitted templates
        // and evaluate parameter conditionals (`$flag is true ? T : T|null`) natively.
        $remainingMap = new TemplateTypeMap(array_map(
            static fn (Type $t): Type => TemplateTypeHelper::resolveTemplateTypes($t, $explicitMap),
            $remainingTemplates,
        ));

        $boundParameters = [];
        foreach ($originalVariant->getParameters() as $param) {
            $boundParameters[] = new BoundParameterReflection(
                $param,
                TemplateTypeHelper::resolveTemplateTypes($param->getType(), $explicitMap),
            );
        }

        $partiallyBoundReturn = TemplateTypeHelper::resolveTemplateTypes(
            $originalVariant->getReturnType(),
            $explicitMap,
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
        foreach ($declaredTemplateList as [$templateName, $templateType]) {
            if (isset($explicitBoundTypes[$templateName])) {
                $mergedTypes[$templateName] = $explicitBoundTypes[$templateName];
            } elseif (isset($inferredForRemaining[$templateName]) && ! ($inferredForRemaining[$templateName] instanceof ErrorType)) {
                $mergedTypes[$templateName] = $inferredForRemaining[$templateName];
            } else {
                $defaultOrBound = $templateType->getDefault() ?? $templateType->getBound();
                $mergedTypes[$templateName] = TemplateTypeHelper::resolveToBounds(
                    TemplateTypeHelper::resolveTemplateTypes($defaultOrBound, new TemplateTypeMap($explicitBoundTypes)),
                );
            }
        }

        $mergedMap = new TemplateTypeMap($mergedTypes);

        // Validate upper bounds (supporting F-bounds and cross-template bounds via $mergedMap).
        foreach ($declaredTemplateList as [$templateName, $templateType]) {
            if (! isset($explicitBoundTypes[$templateName])) {
                continue;
            }

            $boundArg = $explicitBoundTypes[$templateName];
            $resolvedBound = TypeUtils::resolveLateResolvableTypes(
                TemplateTypeHelper::resolveToBounds(
                    TemplateTypeHelper::resolveTemplateTypes($templateType->getBound(), $mergedMap),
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

        $specializedReturnType = TypeUtils::resolveLateResolvableTypes(
            TemplateTypeHelper::resolveToBounds(
                TemplateTypeHelper::resolveTemplateTypes($finalVariant->getReturnType(), $mergedMap),
            ),
        );

        if ($nullsafeCanBeNull) {
            $specializedReturnType = TypeCombinator::addNull($specializedReturnType);
        }

        return new TemplateBindResolution(
            parsed: $parsed,
            calleeLabel: $calleeLabel,
            originalVariant: $originalVariant,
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
     *     namedVariants: ?list<ParametersAcceptor>,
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
                    'variants' => array_values($fn->getVariants()),
                    'namedVariants' => $fn->getNamedArgumentsVariants() !== null ? array_values($fn->getNamedArgumentsVariants()) : null,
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
                'variants' => array_values($acceptors),
                'namedVariants' => null,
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
                'variants' => array_values($method->getVariants()),
                'namedVariants' => $method->getNamedArgumentsVariants() !== null ? array_values($method->getNamedArgumentsVariants()) : null,
                'nullsafeCanBeNull' => $nullsafeCanBeNull,
                'fallbackClassTemplates' => null,
            ];
        }

        // StaticCall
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
            'variants' => array_values($method->getVariants()),
            'namedVariants' => $method->getNamedArgumentsVariants() !== null ? array_values($method->getNamedArgumentsVariants()) : null,
            'nullsafeCanBeNull' => false,
            'fallbackClassTemplates' => $declaringClass->isGeneric() ? $declaringClass->getTemplateTypeMap() : null,
        ];
    }
}
