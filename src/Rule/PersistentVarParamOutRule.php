<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ExtendedParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\ScopeTypeResolver;
use TypePHP\PHPStan\Resolver\TemplateBindResolver;
use TypePHP\PHPStan\Resolver\TemplateTypeSubstitutor;

/**
 * Validates explicit `@param-out` types on userland by-reference calls against
 * persistent `@var` variables, reference aliases (including `foreach (&$item)`),
 * and object/static property `@var` contracts.
 *
 * @internal
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class PersistentVarParamOutRule implements Rule
{
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly ScopeTypeResolver $scopeTypeResolver,
        private readonly TemplateBindResolver $templateBindResolver,
        private readonly PersistentVarRule $persistentVarRule,
        private readonly RuleLevelHelper $ruleLevelHelper,
    ) {
    }

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (
            $node->isFirstClassCallable()
            || $node->getAttribute(AnnotationAttributes::TYPEPHP_IGNORED) === true
        ) {
            return [];
        }

        $rawArgs = $node->getArgs();
        if ($rawArgs === []) {
            return [];
        }

        $callee = $this->resolveCallee($node, $scope, $rawArgs);
        if ($callee === null) {
            return [];
        }

        $originalVariant = $callee['variant'];
        $parameters = $originalVariant->getParameters();
        $paramCount = \count($parameters);
        if ($paramCount === 0) {
            return [];
        }

        $hasAnyParamOut = false;
        foreach ($parameters as $param) {
            if ($param->passedByReference()->yes() && $param->getOutType() !== null) {
                $hasAnyParamOut = true;

                break;
            }
        }

        if (! $hasAnyParamOut) {
            return [];
        }

        $reorderedArgs = ArgumentsNormalizer::reorderArgs($originalVariant, $rawArgs);
        if ($reorderedArgs === null) {
            return [];
        }

        $templateMap = $this->resolveTemplateMap($node, $originalVariant, $rawArgs, $scope);
        $declaredTemplateMap = $originalVariant->getTemplateTypeMap();
        $lastParameter = $parameters[$paramCount - 1];
        $fallbackLine = $node->getStartLine();
        $errors = [];

        foreach ($reorderedArgs as $index => $arg) {
            if ($arg->unpack) {
                continue;
            }

            $param = $parameters[$index] ?? ($lastParameter->isVariadic() ? $lastParameter : null);
            if ($param === null || ! $param->passedByReference()->yes()) {
                continue;
            }

            $rawOutType = $param->getOutType();
            if ($rawOutType === null) {
                continue;
            }

            $outType = $templateMap !== null
                ? TypeUtils::resolveLateResolvableTypes(
                    TemplateTypeSubstitutor::resolveToBounds(
                        TemplateTypeSubstitutor::substitute($rawOutType, $templateMap, $declaredTemplateMap),
                        $declaredTemplateMap,
                    ),
                )
                : $rawOutType;

            if ($outType instanceof ErrorType) {
                continue;
            }

            $line = $arg->getStartLine() > 0 ? $arg->getStartLine() : $fallbackLine;
            $paramLabel = $param->getName() !== '' ? '$' . $param->getName() : '#' . ($index + 1);

            foreach ($this->validateArgOutType($arg, $outType, $callee['label'], $paramLabel, $scope, $line) as $err) {
                $errors[] = $err;
            }
        }

        return $errors;
    }

    /**
     * @param array<Node\Arg> $rawArgs
     *
     * @return array{label: string, variant: ExtendedParametersAcceptor}|null
     */
    private function resolveCallee(Node\Expr\CallLike $node, Scope $scope, array $rawArgs): ?array
    {
        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            if (! $this->reflectionProvider->hasFunction($node->name, $scope)) {
                return null;
            }

            $fn = $this->reflectionProvider->getFunction($node->name, $scope);
            $variants = $fn->getVariants();
            if ($variants === []) {
                return null;
            }

            return [
                'label' => \sprintf('function %s()', $fn->getName()),
                'variant' => $this->pickOriginalVariant($variants, $rawArgs),
            ];
        }

        if (
            ! ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall)
            || ! ($node->name instanceof Node\Identifier)
        ) {
            return null;
        }

        $methodName = $node->name->toString();

        if ($node instanceof Node\Expr\StaticCall) {
            $classType = $node->class instanceof Node\Name
                ? $scope->resolveTypeByName($node->class)
                : $scope->getType($node->class);

            $method = $scope->getMethodReflection($classType, $methodName);
            if ($method === null) {
                return null;
            }

            $variants = $method->getVariants();
            if ($variants === []) {
                return null;
            }

            return [
                'label' => \sprintf('static method %s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName()),
                'variant' => $this->pickOriginalVariant($variants, $rawArgs),
            ];
        }

        $receiverType = $scope->getType($node->var);
        $targetType = $node instanceof Node\Expr\NullsafeMethodCall
            ? TypeCombinator::removeNull($receiverType)
            : $receiverType;

        $method = $scope->getMethodReflection($targetType, $methodName);
        if ($method === null) {
            return null;
        }

        $variants = $method->getVariants();
        if ($variants === []) {
            return null;
        }

        return [
            'label' => \sprintf('method %s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName()),
            'variant' => $this->pickOriginalVariant($variants, $rawArgs),
        ];
    }

    /**
     * @param array<Node\Arg> $rawArgs
     */
    private function resolveTemplateMap(
        Node\Expr\CallLike $node,
        ExtendedParametersAcceptor $originalVariant,
        array $rawArgs,
        Scope $scope,
    ): ?TemplateTypeMap {
        if (
            (
                $node instanceof Node\Expr\FuncCall
                || $node instanceof Node\Expr\MethodCall
                || $node instanceof Node\Expr\NullsafeMethodCall
                || $node instanceof Node\Expr\StaticCall
            )
            && $node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) !== null
        ) {
            $resolution = $this->templateBindResolver->resolve($node, $scope);
            if ($resolution?->mergedTemplateTypeMap !== null) {
                return $resolution->mergedTemplateTypeMap;
            }
        }

        if ($originalVariant->getTemplateTypeMap()->count() === 0) {
            return null;
        }

        return ParametersAcceptorSelector::selectFromArgs($scope, $rawArgs, [$originalVariant])->getResolvedTemplateTypeMap();
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function validateArgOutType(
        Node\Arg $arg,
        Type $outType,
        string $calleeLabel,
        string $paramLabel,
        Scope $scope,
        int $line,
    ): array {
        $target = $arg->value;
        $errors = [];

        /** @var array<string, array{docText: string, declaredVarName: string}>|null $checks */
        $checks = $arg->getAttribute(AnnotationAttributes::PERSISTENT_VAR_CHECKS);
        /** @var list<array{kind: 'var_type'|'var_member'|'prop'|'prop_dim'|'static_prop'|'static_prop_dim', sourceKey: string|null, label: string, docText: string|null, declaredVarName: string|null, rootVar: string|null, className: string|null, propName: string|null, chain: list<array{kind: 'dim'|'prop', dimKind: 'append'|'int'|'string'|'var'|'dynamic', dimValue: int|string|null}>}>|null $refChecks */
        $refChecks = $arg->getAttribute(AnnotationAttributes::PERSISTENT_REF_CHECKS);

        $chainInfo = $this->extractTargetChain($target);
        $hasDirectPropertyCheck = false;

        if (\is_array($checks) && $checks !== [] && $chainInfo !== null && isset($checks[$chainInfo['rootVar']])) {
            $varName = $chainInfo['rootVar'];
            $contract = $checks[$varName];
            $rootType = $this->scopeTypeResolver->resolveVarDoc($contract['docText'], $scope, $contract['declaredVarName']);

            if ($rootType !== null && ! ($rootType instanceof ErrorType)) {
                $slotType = $chainInfo['chain'] === []
                    ? $rootType
                    : $this->persistentVarRule->stepConstraintChain($rootType, $chainInfo['chain'], $scope);

                if ($slotType !== null && ! ($slotType instanceof ErrorType)) {
                    $err = $this->checkAccepts(
                        $slotType,
                        $outType,
                        $chainInfo['label'],
                        \sprintf('parameter %s of %s', $paramLabel, $calleeLabel),
                        $scope,
                        $line,
                    );
                    if ($err !== null) {
                        $errors[] = $err;
                    }
                }
            }
        } elseif ($target instanceof Node\Expr\PropertyFetch && $target->name instanceof Node\Identifier) {
            $propName = $target->name->toString();
            $ownerType = $scope->getType($target->var);
            if ($ownerType->hasInstanceProperty($propName)->yes()) {
                $hasDirectPropertyCheck = true;
                $propType = PersistentVarRule::extractPropertyType($ownerType->getInstanceProperty($propName, $scope));
                $err = $this->checkAccepts(
                    $propType,
                    $outType,
                    'Property $' . $propName,
                    \sprintf('parameter %s of %s', $paramLabel, $calleeLabel),
                    $scope,
                    $line,
                );
                if ($err !== null) {
                    $errors[] = $err;
                }
            }
        } elseif ($target instanceof Node\Expr\StaticPropertyFetch && $target->name instanceof Node\VarLikeIdentifier && $target->class instanceof Node\Name) {
            $propName = $target->name->toString();
            $ownerType = $scope->resolveTypeByName($target->class);
            if ($ownerType->hasStaticProperty($propName)->yes()) {
                $hasDirectPropertyCheck = true;
                $propType = PersistentVarRule::extractPropertyType($ownerType->getStaticProperty($propName, $scope));
                $err = $this->checkAccepts(
                    $propType,
                    $outType,
                    'Property ' . $target->class->toString() . '::$' . $propName,
                    \sprintf('parameter %s of %s', $paramLabel, $calleeLabel),
                    $scope,
                    $line,
                );
                if ($err !== null) {
                    $errors[] = $err;
                }
            }
        }

        if (\is_array($refChecks) && $refChecks !== []) {
            $seen = [];
            foreach ($refChecks as $refConstraint) {
                $expectedRef = $this->persistentVarRule->resolveRefConstraintType($refConstraint, $scope);
                if ($expectedRef === null || $expectedRef instanceof ErrorType) {
                    continue;
                }

                if ($chainInfo !== null && $chainInfo['chain'] !== [] && ($refConstraint['kind'] === 'var_type' || $refConstraint['kind'] === 'prop' || $refConstraint['kind'] === 'static_prop')) {
                    $expectedRef = $this->persistentVarRule->stepConstraintChain($expectedRef, $chainInfo['chain'], $scope);
                    if ($expectedRef === null || $expectedRef instanceof ErrorType) {
                        continue;
                    }
                }

                if ($hasDirectPropertyCheck && ($refConstraint['kind'] === 'prop' || $refConstraint['kind'] === 'static_prop')) {
                    continue;
                }

                $dedupKey = $refConstraint['kind'] . "\0" . $refConstraint['label'] . "\0" . $expectedRef->describe(VerbosityLevel::precise());
                if (isset($seen[$dedupKey])) {
                    continue;
                }
                $seen[$dedupKey] = true;

                $targetLabel = $chainInfo !== null ? $chainInfo['label'] : 'Argument';
                $err = $this->checkAccepts(
                    $expectedRef,
                    $outType,
                    \sprintf('%s (via reference alias to %s)', $targetLabel, $refConstraint['label']),
                    \sprintf('parameter %s of %s', $paramLabel, $calleeLabel),
                    $scope,
                    $line,
                );
                if ($err !== null) {
                    $errors[] = $err;
                }
            }
        }

        return $errors;
    }

    private function checkAccepts(
        Type $expected,
        Type $actualOutType,
        string $targetLabel,
        string $calleeDesc,
        Scope $scope,
        int $line,
    ): ?IdentifierRuleError {
        $accepts = $this->ruleLevelHelper->accepts($expected, $actualOutType, $scope->isDeclareStrictTypes());
        if ($accepts->result) {
            return null;
        }

        $verbosity = VerbosityLevel::getRecommendedLevelByType($expected, $actualOutType);
        $builder = RuleErrorBuilder::message(\sprintf(
            '%s (declared as %s) cannot accept @param-out type %s from %s.',
            $targetLabel,
            $expected->describe($verbosity),
            $actualOutType->describe($verbosity),
            $calleeDesc,
        ))
            ->line($line)
            ->identifier('typephp.persistentVar.paramOut')
        ;

        if ($accepts->reasons !== []) {
            $builder = $builder->acceptsReasonsTip($accepts->reasons);
        }

        return $builder->build();
    }

    /**
     * @return array{
     *     rootVar: string,
     *     label: string,
     *     chain: list<array{kind: 'dim'|'prop', dimKind: 'append'|'int'|'string'|'var'|'dynamic', dimValue: int|string|null}>
     * }|null
     */
    private function extractTargetChain(Node\Expr $target): ?array
    {
        $current = $target;
        /** @var list<array{kind: 'dim'|'prop', dimKind: 'append'|'int'|'string'|'var'|'dynamic', dimValue: int|string|null}> $chain */
        $chain = [];
        $labelSuffix = '';

        while ($current instanceof Node\Expr\ArrayDimFetch || $current instanceof Node\Expr\PropertyFetch) {
            if ($current instanceof Node\Expr\ArrayDimFetch) {
                if ($current->dim instanceof Node\Scalar\LNumber) {
                    array_unshift($chain, ['kind' => 'dim', 'dimKind' => 'int', 'dimValue' => $current->dim->value]);
                    $labelSuffix = '[' . $current->dim->value . ']' . $labelSuffix;
                } elseif ($current->dim instanceof Node\Scalar\String_) {
                    array_unshift($chain, ['kind' => 'dim', 'dimKind' => 'string', 'dimValue' => $current->dim->value]);
                    $labelSuffix = "['" . $current->dim->value . "']" . $labelSuffix;
                } elseif ($current->dim instanceof Node\Expr\Variable && \is_string($current->dim->name)) {
                    array_unshift($chain, ['kind' => 'dim', 'dimKind' => 'var', 'dimValue' => $current->dim->name]);
                    $labelSuffix = '[$' . $current->dim->name . ']' . $labelSuffix;
                } else {
                    array_unshift($chain, ['kind' => 'dim', 'dimKind' => 'dynamic', 'dimValue' => null]);
                    $labelSuffix = '[*]' . $labelSuffix;
                }
                $current = $current->var;
            } elseif ($current->name instanceof Node\Identifier) {
                $prop = $current->name->toString();
                array_unshift($chain, ['kind' => 'prop', 'dimKind' => 'string', 'dimValue' => $prop]);
                $labelSuffix = '->' . $prop . $labelSuffix;
                $current = $current->var;
            } else {
                return null;
            }
        }

        if ($current instanceof Node\Expr\Variable && \is_string($current->name) && $current->name !== 'this') {
            return [
                'rootVar' => $current->name,
                'label' => '$' . $current->name . $labelSuffix,
                'chain' => $chain,
            ];
        }

        return null;
    }

    /**
     * @param non-empty-list<ExtendedParametersAcceptor> $variants
     * @param array<Node\Arg> $args
     */
    private function pickOriginalVariant(array $variants, array $args): ExtendedParametersAcceptor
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
