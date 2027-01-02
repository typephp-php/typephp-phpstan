<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\TypestateAliasTracker;

/**
 * Tracks `@phpstan-self-out` typestate transitions across aliased local variables
 * and catches reversed-alias unsoundness bugs missed by PHPStan's variable-name tracking.
 *
 * @internal
 *
 * @implements Rule<Node>
 */
final class TypestateAliasRule implements Rule
{
    public function __construct(
        private readonly TypestateAliasTracker $tracker,
        private readonly RuleLevelHelper $ruleLevelHelper,
    ) {
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $file = $scope->getFile();

        if ($node instanceof Node\Expr\Variable) {
            $this->preRecordAllowedPropertyAssign($node, $scope, $file);

            return [];
        }

        if ($node instanceof Node\Stmt\Return_) {
            return $this->processReturn($node, $scope, $file);
        }

        if ($node instanceof Node\Expr\Assign) {
            return $this->processPropertyAssign($node, $scope, $file);
        }

        if (
            ! (
                $node instanceof Node\Expr\FuncCall
                || $node instanceof Node\Expr\MethodCall
                || $node instanceof Node\Expr\NullsafeMethodCall
                || $node instanceof Node\Expr\StaticCall
                || $node instanceof Node\Expr\New_
            )
            || $node->isFirstClassCallable()
        ) {
            return [];
        }

        $errors = $this->processCallArgs($node, $scope, $file);

        if ($node instanceof Node\Expr\MethodCall) {
            $this->processTransition($node, $scope, $file);
        }

        return $errors;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function processCallArgs(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall|Node\Expr\New_ $node,
        Scope $scope,
        string $file,
    ): array {
        /** @var array<int, array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}>|null $trackedArgs */
        $trackedArgs = $node->getAttribute(AnnotationAttributes::TYPESTATE_CALL_ARGS);
        if (! \is_array($trackedArgs) || $trackedArgs === []) {
            return [];
        }

        $rawArgs = $node->getArgs();
        $variant = $this->tracker->resolveCallVariant($node, $scope);
        $reorderedArgs = $variant !== null ? ArgumentsNormalizer::reorderArgs($variant, $rawArgs) : null;
        $parameters = $variant !== null ? $variant->getParameters() : [];
        $paramCount = \count($parameters);
        $lastParameter = $paramCount > 0 ? $parameters[$paramCount - 1] : null;
        $errors = [];

        foreach ($trackedArgs as $origIndex => $descriptor) {
            $argNode = $rawArgs[$origIndex] ?? null;
            if ($argNode === null) {
                continue;
            }

            $trackedType = $this->tracker->getCurrentType($file, $descriptor['instanceId'], $descriptor['framePath']);
            if ($trackedType !== null) {
                $this->tracker->snapshotBeforeUse($file, $descriptor['seq'], $descriptor['instanceId'], $trackedType);

                if ($reorderedArgs !== null && $lastParameter !== null) {
                    $paramIndex = $this->findReorderedIndex($reorderedArgs, $argNode);
                    $param = $paramIndex !== null
                        ? ($parameters[$paramIndex] ?? ($lastParameter->isVariadic() ? $lastParameter : null))
                        : null;

                    if ($param !== null) {
                        $expectedType = $param->getType();
                        $nativeType = $scope->getType($argNode->value);
                        $strict = $scope->isDeclareStrictTypes();
                        $nativeAccepted = $this->ruleLevelHelper->accepts($expectedType, $nativeType, $strict)->result;
                        $trackedAccepts = $this->ruleLevelHelper->accepts($expectedType, $trackedType, $strict);

                        if ($nativeAccepted && ! $trackedAccepts->result) {
                            $verbosity = VerbosityLevel::getRecommendedLevelByType($expectedType, $trackedType);
                            $paramLabel = $param->getName() !== ''
                                ? \sprintf('#%d $%s', ($paramIndex ?? $origIndex) + 1, $param->getName())
                                : \sprintf('#%d', ($paramIndex ?? $origIndex) + 1);
                            $line = $argNode->getStartLine() > 0 ? $argNode->getStartLine() : $node->getStartLine();
                            $builder = RuleErrorBuilder::message(\sprintf(
                                'Parameter %s expects %s, %s given (instance $%s transitioned via an alias).',
                                $paramLabel,
                                $expectedType->describe($verbosity),
                                $trackedType->describe($verbosity),
                                $descriptor['varName'],
                            ))
                                ->line($line)
                                ->identifier('typephp.typestate.argument')
                            ;

                            if ($trackedAccepts->reasons !== []) {
                                $builder = $builder->acceptsReasonsTip($trackedAccepts->reasons);
                            }

                            $errors[] = $builder->build();
                        }
                    }
                }
            }

            $this->tracker->markUncertain($file, $descriptor['instanceId'], $descriptor['framePath']);
        }

        return $errors;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function processReturn(Node\Stmt\Return_ $node, Scope $scope, string $file): array
    {
        /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}|null $descriptor */
        $descriptor = $node->getAttribute(AnnotationAttributes::TYPESTATE_RETURN);
        if (! \is_array($descriptor) || $node->expr === null) {
            return [];
        }

        $trackedType = $this->tracker->getCurrentType($file, $descriptor['instanceId'], $descriptor['framePath']);
        if ($trackedType === null) {
            return [];
        }

        $this->tracker->snapshotBeforeUse($file, $descriptor['seq'], $descriptor['instanceId'], $trackedType);

        $expectedType = $this->tracker->resolveReturnType($scope);
        if ($expectedType === null) {
            return [];
        }

        $nativeType = $scope->getType($node->expr);
        $strict = $scope->isDeclareStrictTypes();
        if (! $this->ruleLevelHelper->accepts($expectedType, $nativeType, $strict)->result) {
            return [];
        }

        $trackedAccepts = $this->ruleLevelHelper->accepts($expectedType, $trackedType, $strict);
        if ($trackedAccepts->result) {
            return [];
        }

        $verbosity = VerbosityLevel::getRecommendedLevelByType($expectedType, $trackedType);
        $builder = RuleErrorBuilder::message(\sprintf(
            'Return value should be %s but returns %s (instance $%s transitioned via an alias).',
            $expectedType->describe($verbosity),
            $trackedType->describe($verbosity),
            $descriptor['varName'],
        ))
            ->line($node->getStartLine())
            ->identifier('typephp.typestate.return')
        ;

        if ($trackedAccepts->reasons !== []) {
            $builder = $builder->acceptsReasonsTip($trackedAccepts->reasons);
        }

        return [$builder->build()];
    }

    private function preRecordAllowedPropertyAssign(Node\Expr\Variable $rhsVar, Scope $scope, string $file): void
    {
        /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int, line: int, propName: string, isStatic: bool, ownerVarName: ?string, ownerClassName: ?string}|null $pre */
        $pre = $rhsVar->getAttribute(AnnotationAttributes::TYPESTATE_PROPERTY_ASSIGN_PRE);
        if (! \is_array($pre)) {
            return;
        }

        $trackedType = $this->tracker->getCurrentType($file, $pre['instanceId'], $pre['framePath']);
        if ($trackedType === null) {
            return;
        }

        $ownerType = null;
        if ($pre['isStatic'] && $pre['ownerClassName'] !== null) {
            $lower = strtolower($pre['ownerClassName']);
            $nameNode = \in_array($lower, ['self', 'static', 'parent'], true)
                ? new Node\Name($lower)
                : new Node\Name\FullyQualified(ltrim($pre['ownerClassName'], '\\'));
            $ownerType = $scope->resolveTypeByName($nameNode);
        } elseif (! $pre['isStatic'] && $pre['ownerVarName'] !== null) {
            $ownerType = $pre['ownerVarName'] === 'this'
                ? ($scope->isInClass() ? $scope->getType(new Node\Expr\Variable('this')) : null)
                : ($scope->hasVariableType($pre['ownerVarName'])->yes() ? $scope->getVariableType($pre['ownerVarName']) : null);
        }

        if ($ownerType === null) {
            return;
        }

        $propName = $pre['propName'];
        if ($pre['isStatic']) {
            if (! $ownerType->hasStaticProperty($propName)->yes()) {
                return;
            }
            $property = $ownerType->getStaticProperty($propName, $scope);
        } else {
            if (! $ownerType->hasInstanceProperty($propName)->yes()) {
                return;
            }
            $property = $ownerType->getInstanceProperty($propName, $scope);
        }

        $expectedType = PersistentVarRule::extractPropertyType($property);
        if (! $this->ruleLevelHelper->accepts($expectedType, $trackedType, $scope->isDeclareStrictTypes())->result) {
            return;
        }

        $classNames = $ownerType->getObjectClassNames();
        $declaringClass = $property->getDeclaringClass()->getDisplayName();
        if (! \in_array($declaringClass, $classNames, true)) {
            $classNames[] = $declaringClass;
        }

        $this->tracker->allowPropertyAssign($file, $pre['line'], $propName, $classNames);
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function processPropertyAssign(Node\Expr\Assign $node, Scope $scope, string $file): array
    {
        /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}|null $descriptor */
        $descriptor = $node->getAttribute(AnnotationAttributes::TYPESTATE_PROPERTY_ASSIGN);
        if (! \is_array($descriptor)) {
            return [];
        }

        $errors = [];
        $trackedType = $this->tracker->getCurrentType($file, $descriptor['instanceId'], $descriptor['framePath']);
        if ($trackedType !== null) {
            $this->tracker->snapshotBeforeUse($file, $descriptor['seq'], $descriptor['instanceId'], $trackedType);

            $propertyInfo = $this->tracker->resolvePropertyInfo($node, $scope);
            if ($propertyInfo !== null) {
                $expectedType = $propertyInfo['type'];
                $nativeType = $scope->getType($node->expr);
                $strict = $scope->isDeclareStrictTypes();
                $trackedAccepts = $this->ruleLevelHelper->accepts($expectedType, $trackedType, $strict);

                if ($trackedAccepts->result) {
                    $this->tracker->allowPropertyAssign($file, $node->getStartLine(), $propertyInfo['propName'], $propertyInfo['classNames']);
                } elseif ($this->ruleLevelHelper->accepts($expectedType, $nativeType, $strict)->result) {
                    $verbosity = VerbosityLevel::getRecommendedLevelByType($expectedType, $trackedType);
                    $builder = RuleErrorBuilder::message(\sprintf(
                        'Property accepts %s, %s given (instance $%s transitioned via an alias).',
                        $expectedType->describe($verbosity),
                        $trackedType->describe($verbosity),
                        $descriptor['varName'],
                    ))
                        ->line($node->getStartLine())
                        ->identifier('typephp.typestate.propertyAssign')
                    ;

                    if ($trackedAccepts->reasons !== []) {
                        $builder = $builder->acceptsReasonsTip($trackedAccepts->reasons);
                    }

                    $errors[] = $builder->build();
                }
            }
        }

        $this->tracker->markUncertain($file, $descriptor['instanceId'], $descriptor['framePath']);

        return $errors;
    }

    private function processTransition(Node\Expr\MethodCall $node, Scope $scope, string $file): void
    {
        /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}|null $descriptor */
        $descriptor = $node->getAttribute(AnnotationAttributes::TYPESTATE_TRANSITION);
        if (! \is_array($descriptor) || ! ($node->name instanceof Node\Identifier)) {
            return;
        }

        $receiverType = $scope->getType($node->var);
        $method = $scope->getMethodReflection($receiverType, $node->name->toString());
        if ($method === null) {
            return;
        }

        $selfOutType = $method->getSelfOutType();
        if ($selfOutType === null || $selfOutType instanceof ErrorType) {
            return;
        }

        $this->tracker->recordTransition($file, $descriptor['instanceId'], $descriptor['framePath'], $selfOutType);
    }

    /**
     * @param array<int, Node\Arg> $reorderedArgs
     */
    private function findReorderedIndex(array $reorderedArgs, Node\Arg $target): ?int
    {
        foreach ($reorderedArgs as $index => $arg) {
            if ($arg === $target) {
                return $index;
            }
        }

        return null;
    }
}
