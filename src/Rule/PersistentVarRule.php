<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\ScopeTypeResolver;

/**
 * Enforces persistent lexical-scope `@var` contracts across reassignments, compound
 * assignments, increments/decrements, destructuring, array/shape dimension writes,
 * object-shape property writes, and `unset()` calls (matching TypePHP's ScopeManager).
 *
 * @implements Rule<Node>
 */
final class PersistentVarRule implements Rule
{
    /**
     * @var array<class-string<Node\Expr\AssignOp>, class-string<Node\Expr\BinaryOp>>
     */
    private const ASSIGN_OP_MAP = [
        Node\Expr\AssignOp\Plus::class => Node\Expr\BinaryOp\Plus::class,
        Node\Expr\AssignOp\Minus::class => Node\Expr\BinaryOp\Minus::class,
        Node\Expr\AssignOp\Mul::class => Node\Expr\BinaryOp\Mul::class,
        Node\Expr\AssignOp\Div::class => Node\Expr\BinaryOp\Div::class,
        Node\Expr\AssignOp\Mod::class => Node\Expr\BinaryOp\Mod::class,
        Node\Expr\AssignOp\Concat::class => Node\Expr\BinaryOp\Concat::class,
        Node\Expr\AssignOp\Pow::class => Node\Expr\BinaryOp\Pow::class,
        Node\Expr\AssignOp\BitwiseAnd::class => Node\Expr\BinaryOp\BitwiseAnd::class,
        Node\Expr\AssignOp\BitwiseOr::class => Node\Expr\BinaryOp\BitwiseOr::class,
        Node\Expr\AssignOp\BitwiseXor::class => Node\Expr\BinaryOp\BitwiseXor::class,
        Node\Expr\AssignOp\ShiftLeft::class => Node\Expr\BinaryOp\ShiftLeft::class,
        Node\Expr\AssignOp\ShiftRight::class => Node\Expr\BinaryOp\ShiftRight::class,
        Node\Expr\AssignOp\Coalesce::class => Node\Expr\BinaryOp\Coalesce::class,
    ];

    public function __construct(
        private readonly ScopeTypeResolver $scopeTypeResolver,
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
        if (
            ! (
                $node instanceof Node\Expr\Assign
                || $node instanceof Node\Expr\AssignRef
                || $node instanceof Node\Expr\AssignOp
                || $node instanceof Node\Expr\PreInc
                || $node instanceof Node\Expr\PostInc
                || $node instanceof Node\Expr\PreDec
                || $node instanceof Node\Expr\PostDec
                || $node instanceof Node\Stmt\Unset_
            )
        ) {
            return [];
        }

        /** @var array<string, array{docText: string, declaredVarName: string}>|null $checks */
        $checks = $node->getAttribute(AnnotationAttributes::PERSISTENT_VAR_CHECKS);
        if (! \is_array($checks) || $checks === []) {
            return [];
        }

        if ($node instanceof Node\Stmt\Unset_) {
            return $this->processUnset($node, $checks, $scope);
        }

        if ($node instanceof Node\Expr\Assign && ($node->var instanceof Node\Expr\Array_ || $node->var instanceof Node\Expr\List_)) {
            $rhsType = $scope->getType($node->expr);
            $errors = [];
            $this->validateDestructuring($node->var, $rhsType, $checks, $scope, $node->getStartLine(), $errors);

            return $errors;
        }

        $chainInfo = $this->extractMemberChain($node->var);
        if ($chainInfo === null) {
            return [];
        }

        $varName = $chainInfo['rootVar'];
        if (! isset($checks[$varName])) {
            return [];
        }

        $contract = $checks[$varName];
        $expected = $this->scopeTypeResolver->resolveVarDoc($contract['docText'], $scope, $contract['declaredVarName']);
        if ($expected === null || $expected instanceof ErrorType) {
            return [];
        }

        $newValueType = $this->computeNewValueType($node, $scope);
        if ($newValueType === null) {
            return [];
        }

        $chain = $chainInfo['chain'];
        $line = $node->getStartLine();

        if ($chain === []) {
            return $this->validateDirectAssignment($varName, $expected, $newValueType, $scope, $line);
        }

        return $this->validateMemberChainWrite($varName, $expected, $scope->getType($chainInfo['rootNode']), $chain, $newValueType, $scope, $line);
    }

    /**
     * @param array<string, array{docText: string, declaredVarName: string}> $checks
     *
     * @return list<IdentifierRuleError>
     */
    private function processUnset(Node\Stmt\Unset_ $node, array $checks, Scope $scope): array
    {
        /** @var array<string, list<list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>>> $grouped */
        $grouped = [];
        /** @var array<string, Node\Expr\Variable> $rootNodes */
        $rootNodes = [];

        foreach ($node->vars as $varExpr) {
            if ($varExpr instanceof Node\Expr\Variable) {
                continue;
            }

            $chainInfo = $this->extractMemberChain($varExpr);
            if ($chainInfo === null || $chainInfo['chain'] === []) {
                continue;
            }

            $rootVar = $chainInfo['rootVar'];
            if (! isset($checks[$rootVar])) {
                continue;
            }

            $grouped[$rootVar][] = $chainInfo['chain'];
            $rootNodes[$rootVar] = $chainInfo['rootNode'];
        }

        $errors = [];
        $line = $node->getStartLine();

        foreach ($grouped as $varName => $chains) {
            $contract = $checks[$varName];
            $expected = $this->scopeTypeResolver->resolveVarDoc($contract['docText'], $scope, $contract['declaredVarName']);
            if ($expected === null || $expected instanceof ErrorType) {
                continue;
            }

            $currentType = $scope->getType($rootNodes[$varName]);
            $mutated = $currentType;
            $hasArrayChain = false;

            foreach ($chains as $chain) {
                $firstStep = $chain[0];
                if ($firstStep[0] === 'prop') {
                    if (\count($chain) === 1 && \is_string($firstStep[1])) {
                        $propErr = $this->checkObjectShapePropertyUnset($varName, $expected, $firstStep[1], $line);
                        if ($propErr !== null) {
                            $errors[] = $propErr;
                        }
                    }

                    continue;
                }

                if (! $mutated->isArray()->yes()) {
                    continue;
                }

                $nextMutated = $this->applyChainUnset($mutated, $chain, $scope);
                if ($nextMutated !== null) {
                    $mutated = $nextMutated;
                    $hasArrayChain = true;
                }
            }

            if (! $hasArrayChain) {
                continue;
            }

            $accepts = $this->ruleLevelHelper->accepts($expected, $mutated, $scope->isDeclareStrictTypes());
            if (! $accepts->result) {
                $verbosity = VerbosityLevel::getRecommendedLevelByType($expected, $mutated);
                $builder = RuleErrorBuilder::message(\sprintf(
                    'Cannot unset offset on variable $%s (declared as %s): resulting type %s is not accepted.',
                    $varName,
                    $expected->describe($verbosity),
                    $mutated->describe($verbosity),
                ))
                    ->line($line)
                    ->identifier('typephp.persistentVar.unset')
                ;

                if ($accepts->reasons !== []) {
                    $builder = $builder->acceptsReasonsTip($accepts->reasons);
                }

                $errors[] = $builder->build();
            }
        }

        return $errors;
    }

    /**
     * @param array<string, array{docText: string, declaredVarName: string}> $checks
     * @param list<IdentifierRuleError> $errors
     */
    private function validateDestructuring(
        Node\Expr\Array_|Node\Expr\List_ $target,
        Type $rhsType,
        array $checks,
        Scope $scope,
        int $fallbackLine,
        array &$errors,
    ): void {
        $nextAutoIndex = 0;

        foreach ($target->items as $item) {
            if ($item === null) {
                $nextAutoIndex++;

                continue;
            }

            if ($item->key === null) {
                $keyType = new ConstantIntegerType($nextAutoIndex);
                $nextAutoIndex++;
            } else {
                $keyType = $scope->getType($item->key);
                $constInts = $keyType->getConstantScalarValues();
                if (\count($constInts) === 1 && \is_int($constInts[0])) {
                    $nextAutoIndex = max($nextAutoIndex, $constInts[0] + 1);
                }
            }

            $elemType = $rhsType->getOffsetValueType($keyType);
            $line = $item->value->getStartLine() > 0 ? $item->value->getStartLine() : $fallbackLine;

            if ($item->value instanceof Node\Expr\Variable && \is_string($item->value->name)) {
                $varName = $item->value->name;
                if (! isset($checks[$varName])) {
                    continue;
                }

                $contract = $checks[$varName];
                $expected = $this->scopeTypeResolver->resolveVarDoc($contract['docText'], $scope, $contract['declaredVarName']);
                if ($expected === null || $expected instanceof ErrorType) {
                    continue;
                }

                foreach ($this->validateDirectAssignment($varName, $expected, $elemType, $scope, $line) as $err) {
                    $errors[] = $err;
                }
            } elseif ($item->value instanceof Node\Expr\Array_ || $item->value instanceof Node\Expr\List_) {
                $this->validateDestructuring($item->value, $elemType, $checks, $scope, $line, $errors);
            }
        }
    }

    private function computeNewValueType(
        Node\Expr\Assign|Node\Expr\AssignRef|Node\Expr\AssignOp|Node\Expr\PreInc|Node\Expr\PostInc|Node\Expr\PreDec|Node\Expr\PostDec $node,
        Scope $scope,
    ): ?Type {
        if ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignRef) {
            return $scope->getType($node->expr);
        }

        if ($node instanceof Node\Expr\AssignOp) {
            $binaryClass = self::ASSIGN_OP_MAP[$node::class] ?? null;
            if ($binaryClass === null) {
                return null;
            }

            return $scope->getType(new $binaryClass($node->var, $node->expr));
        }

        if ($node instanceof Node\Expr\PreInc || $node instanceof Node\Expr\PostInc) {
            return $scope->getType(new Node\Expr\PreInc($node->var));
        }

        return $scope->getType(new Node\Expr\PreDec($node->var));
    }

    /**
     * @return list<IdentifierRuleError>
     */
    private function validateDirectAssignment(
        string $varName,
        Type $expected,
        Type $actual,
        Scope $scope,
        int $line,
    ): array {
        $accepts = $this->ruleLevelHelper->accepts($expected, $actual, $scope->isDeclareStrictTypes());
        if ($accepts->result) {
            return [];
        }

        $verbosity = VerbosityLevel::getRecommendedLevelByType($expected, $actual);
        $builder = RuleErrorBuilder::message(\sprintf(
            'Variable $%s (declared as %s) cannot be assigned %s.',
            $varName,
            $expected->describe($verbosity),
            $actual->describe($verbosity),
        ))
            ->line($line)
            ->identifier('typephp.persistentVar.assign')
        ;

        if ($accepts->reasons !== []) {
            $builder = $builder->acceptsReasonsTip($accepts->reasons);
        }

        return [$builder->build()];
    }

    /**
     * @param non-empty-list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     *
     * @return list<IdentifierRuleError>
     */
    private function validateMemberChainWrite(
        string $varName,
        Type $expected,
        Type $currentContainer,
        array $chain,
        Type $newValueType,
        Scope $scope,
        int $line,
    ): array {
        $firstStep = $chain[0];

        if ($firstStep[0] === 'prop') {
            $objectShape = $this->extractObjectShapeNode($expected);
            if ($objectShape === null || ! \is_string($firstStep[1])) {
                return [];
            }

            if (\count($chain) === 1) {
                $propType = null;
                if ($expected->hasInstanceProperty($firstStep[1])->yes()) {
                    $propType = $expected->getInstanceProperty($firstStep[1], $scope)->getReadableType();
                } else {
                    foreach ($objectShape->items as $item) {
                        $itemProp = $item->keyName instanceof IdentifierTypeNode
                            ? $item->keyName->name
                            : $item->keyName->value;

                        if ($itemProp === $firstStep[1]) {
                            $resolved = $this->scopeTypeResolver->resolveTypeString((string) $item->valueType, $scope);
                            if (! ($resolved instanceof ErrorType)) {
                                $propType = $resolved;
                            }

                            break;
                        }
                    }
                }

                if ($propType === null) {
                    return [];
                }

                $accepts = $this->ruleLevelHelper->accepts($propType, $newValueType, $scope->isDeclareStrictTypes());
                if ($accepts->result) {
                    return [];
                }

                $verbosity = VerbosityLevel::getRecommendedLevelByType($propType, $newValueType);
                $builder = RuleErrorBuilder::message(\sprintf(
                    'Property $%s->%s (declared as %s) cannot be assigned %s.',
                    $varName,
                    $firstStep[1],
                    $propType->describe($verbosity),
                    $newValueType->describe($verbosity),
                ))
                    ->line($line)
                    ->identifier('typephp.persistentVar.assign')
                ;

                if ($accepts->reasons !== []) {
                    $builder = $builder->acceptsReasonsTip($accepts->reasons);
                }

                return [$builder->build()];
            }

            return [];
        }

        $mutated = $this->applyChainWrite($currentContainer, $chain, $newValueType, $scope);
        if ($mutated === null) {
            return [];
        }

        $accepts = $this->ruleLevelHelper->accepts($expected, $mutated, $scope->isDeclareStrictTypes());
        if (! $accepts->result) {
            $verbosity = VerbosityLevel::getRecommendedLevelByType($expected, $mutated);
            $builder = RuleErrorBuilder::message(\sprintf(
                'Variable $%s (declared as %s) cannot accept mutation resulting in %s.',
                $varName,
                $expected->describe($verbosity),
                $mutated->describe($verbosity),
            ))
                ->line($line)
                ->identifier('typephp.persistentVar.assign')
            ;

            if ($accepts->reasons !== []) {
                $builder = $builder->acceptsReasonsTip($accepts->reasons);
            }

            return [$builder->build()];
        }

        if (\count($chain) === 1 && $firstStep[0] === 'dim') {
            $sealedErr = $this->checkSealedArrayShapeExtraKey($varName, $expected, $currentContainer, $firstStep[1], $scope, $line);
            if ($sealedErr !== null) {
                return [$sealedErr];
            }
        }

        return [];
    }

    /**
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private function applyChainWrite(Type $container, array $chain, Type $newValueType, Scope $scope): ?Type
    {
        if ($chain === []) {
            return $newValueType;
        }

        $step = $chain[0];
        $rest = \array_slice($chain, 1);

        if ($step[0] !== 'dim') {
            return null;
        }

        if (! $container->isArray()->yes()) {
            if ($container->isObject()->yes()) {
                return null;
            }

            $container = new ConstantArrayType([], []);
        }

        $dimType = $step[1] instanceof Node\Expr ? $scope->getType($step[1]) : null;
        if ($rest === []) {
            $mutatedChild = $newValueType;
        } else {
            $existingChild = $dimType !== null
                ? $container->getOffsetValueType($dimType)
                : new ConstantArrayType([], []);

            $mutatedChild = $this->applyChainWrite($existingChild, $rest, $newValueType, $scope);
            if ($mutatedChild === null) {
                return null;
            }
        }

        return $container->setOffsetValueType($dimType, $mutatedChild);
    }

    /**
     * @param list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain
     */
    private function applyChainUnset(Type $container, array $chain, Scope $scope): ?Type
    {
        if ($chain === []) {
            return $container;
        }

        $step = $chain[0];
        $rest = \array_slice($chain, 1);

        if ($step[0] !== 'dim' || ! ($step[1] instanceof Node\Expr) || ! $container->isArray()->yes()) {
            return null;
        }

        $dimType = $scope->getType($step[1]);
        if ($rest === []) {
            return $container->unsetOffset($dimType);
        }

        $existingChild = $container->getOffsetValueType($dimType);
        $mutatedChild = $this->applyChainUnset($existingChild, $rest, $scope);
        if ($mutatedChild === null) {
            return null;
        }

        return $container->setOffsetValueType($dimType, $mutatedChild);
    }

    private function checkSealedArrayShapeExtraKey(
        string $varName,
        Type $expected,
        Type $currentContainer,
        Node\Expr|string|null $dimExpr,
        Scope $scope,
        int $line,
    ): ?IdentifierRuleError {
        $shapeNode = $this->extractSealedArrayShapeNode($expected);
        if ($shapeNode === null) {
            return null;
        }

        /** @var array<int|string, true> $knownKeys */
        $knownKeys = [];
        $autoIdx = 0;

        foreach ($shapeNode->items as $item) {
            if ($item->keyName instanceof ConstExprStringNode) {
                $knownKeys[$item->keyName->value] = true;
            } elseif ($item->keyName instanceof ConstExprIntegerNode) {
                $intKey = (int) $item->keyName->value;
                $knownKeys[$intKey] = true;
                $autoIdx = max($autoIdx, $intKey + 1);
            } elseif ($item->keyName instanceof IdentifierTypeNode) {
                $knownKeys[$item->keyName->name] = true;
            } else {
                $knownKeys[$autoIdx] = true;
                $autoIdx++;
            }
        }

        if ($dimExpr instanceof Node\Expr) {
            $keyType = $scope->getType($dimExpr);
            $values = $keyType->getConstantScalarValues();
            if (\count($values) === 1 && (\is_int($values[0]) || \is_string($values[0]))) {
                $key = $values[0];
                if (! \array_key_exists($key, $knownKeys)) {
                    $keyLabel = \is_string($key) ? \sprintf("'%s'", $key) : (string) $key;

                    return RuleErrorBuilder::message(\sprintf(
                        'Variable $%s (declared as sealed shape %s) does not accept unexpected key %s.',
                        $varName,
                        $expected->describe(VerbosityLevel::typeOnly()),
                        $keyLabel,
                    ))
                        ->line($line)
                        ->identifier('typephp.persistentVar.assign')
                        ->build()
                    ;
                }
            }

            return null;
        }

        $constantArrays = $currentContainer->getConstantArrays();
        if (\count($constantArrays) === 1 && $currentContainer->isConstantArray()->yes()) {
            $nextIndexes = $constantArrays[0]->getNextAutoIndexes();
            foreach ($nextIndexes as $idx) {
                if (! \array_key_exists($idx, $knownKeys)) {
                    return RuleErrorBuilder::message(\sprintf(
                        'Variable $%s (declared as sealed shape %s) does not accept unexpected key %d.',
                        $varName,
                        $expected->describe(VerbosityLevel::typeOnly()),
                        $idx,
                    ))
                        ->line($line)
                        ->identifier('typephp.persistentVar.assign')
                        ->build()
                    ;
                }
            }
        }

        return null;
    }

    private function checkObjectShapePropertyUnset(
        string $varName,
        Type $expected,
        string $propName,
        int $line,
    ): ?IdentifierRuleError {
        $objectShape = $this->extractObjectShapeNode($expected);
        if ($objectShape === null) {
            return null;
        }

        foreach ($objectShape->items as $item) {
            $itemProp = $item->keyName instanceof IdentifierTypeNode
                ? $item->keyName->name
                : $item->keyName->value;

            if ($itemProp === $propName && ! $item->optional) {
                return RuleErrorBuilder::message(\sprintf(
                    "Cannot unset required property '%s' on variable \$%s (declared as %s).",
                    $propName,
                    $varName,
                    $expected->describe(VerbosityLevel::typeOnly()),
                ))
                    ->line($line)
                    ->identifier('typephp.persistentVar.unset')
                    ->build()
                ;
            }
        }

        return null;
    }

    private function extractSealedArrayShapeNode(Type $type): ?ArrayShapeNode
    {
        $nonNull = TypeCombinator::removeNull($type);
        $docNode = $nonNull->toPhpDocNode();

        if ($docNode instanceof ArrayShapeNode && $docNode->sealed) {
            return $docNode;
        }

        return null;
    }

    private function extractObjectShapeNode(Type $type): ?ObjectShapeNode
    {
        $docNode = TypeCombinator::removeNull($type)->toPhpDocNode();
        if ($docNode instanceof ObjectShapeNode) {
            return $docNode;
        }

        if ($docNode instanceof NullableTypeNode && $docNode->type instanceof ObjectShapeNode) {
            return $docNode->type;
        }

        if ($docNode instanceof UnionTypeNode) {
            $found = null;
            foreach ($docNode->types as $member) {
                if ($member instanceof ObjectShapeNode) {
                    if ($found !== null) {
                        return null;
                    }
                    $found = $member;
                }
            }

            return $found;
        }

        return null;
    }

    /**
     * @return array{rootVar: string, rootNode: Node\Expr\Variable, chain: list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}>}|null
     */
    private function extractMemberChain(Node\Expr $target): ?array
    {
        $current = $target;
        /** @var list<array{0: 'dim'|'prop', 1: Node\Expr|string|null}> $chain */
        $chain = [];

        while ($current instanceof Node\Expr\ArrayDimFetch || $current instanceof Node\Expr\PropertyFetch) {
            if ($current instanceof Node\Expr\ArrayDimFetch) {
                array_unshift($chain, ['dim', $current->dim]);
                $current = $current->var;
            } elseif ($current->name instanceof Node\Identifier) {
                array_unshift($chain, ['prop', $current->name->toString()]);
                $current = $current->var;
            } else {
                return null;
            }
        }

        if ($current instanceof Node\Expr\Variable && \is_string($current->name) && $current->name !== 'this') {
            return [
                'rootVar' => $current->name,
                'rootNode' => $current,
                'chain' => $chain,
            ];
        }

        return null;
    }
}
