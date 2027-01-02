<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Ast;

use PhpParser\Node;

/**
 * Mirrors TypePHP\Internal\Ast\ScopeManager using pure scalar/array descriptors
 * (zero AST Node references) for safe storage as PHPStan rich-parser node attributes.
 *
 * @internal
 *
 * @phpstan-type VarContract array{docText: string, declaredVarName: string}
 * @phpstan-type MemberStep array{kind: 'dim'|'prop', dimKind: 'append'|'int'|'string'|'var'|'dynamic', dimValue: int|string|null}
 * @phpstan-type RefConstraint array{
 *     kind: 'var_type'|'var_member'|'prop'|'prop_dim'|'static_prop'|'static_prop_dim',
 *     sourceKey: string|null,
 *     label: string,
 *     docText: string|null,
 *     declaredVarName: string|null,
 *     rootVar: string|null,
 *     className: string|null,
 *     propName: string|null,
 *     chain: list<MemberStep>
 * }
 */
final class VarScopeTracker
{
    /**
     * @var list<array<string, VarContract>>
     */
    private array $scopeStack = [[]];

    /**
     * Tracks class names inferred from `$var = new ClassName()` so reassigning `$obj`
     * can safely downgrade live property aliases to the original class rather than validating
     * against the wrong object.
     *
     * @var list<array<string, string>>
     */
    private array $inferredClassStack = [[]];

    /**
     * @var list<bool>
     */
    private array $isolatedStack = [false];

    /**
     * @var list<array<string, int>>
     */
    private array $varRefGroupStack = [[]];

    /**
     * @var list<array<int, array<string, RefConstraint>>>
     */
    private array $refGroupConstraintsStack = [[]];

    /**
     * @var list<array<string, int>>
     */
    private array $sourceKeyGroupStack = [[]];

    /**
     * @var list<bool>
     */
    private array $ifScopeStack = [];

    /**
     * @var list<bool>
     */
    private array $tryCatchScopeStack = [];

    private int $depth = 0;

    private int $nextGroupId = 1;

    private int $nextInstanceId = 1;

    private int $nextFrameId = 1;

    private int $nextCallSeq = 1;

    /**
     * @var non-empty-list<int>
     */
    private array $frameIdStack = [0];

    /**
     * @var list<array<string, array{id: int, skipBounded: bool}>>
     */
    private array $trackedInstanceStack = [[]];

    /**
     * @var array<int, array{id: int, skipBounded: bool}>
     */
    private array $fluentInstanceIds = [];

    private string $currentNamespace = '';

    /**
     * @var array<string, string>
     */
    private array $useAliases = [];

    public function reset(): void
    {
        $this->scopeStack = [[]];
        $this->inferredClassStack = [[]];
        $this->isolatedStack = [false];
        $this->varRefGroupStack = [[]];
        $this->refGroupConstraintsStack = [[]];
        $this->sourceKeyGroupStack = [[]];
        $this->ifScopeStack = [];
        $this->tryCatchScopeStack = [];
        $this->depth = 0;
        $this->nextGroupId = 1;
        $this->nextInstanceId = 1;
        $this->nextFrameId = 1;
        $this->nextCallSeq = 1;
        $this->frameIdStack = [0];
        $this->trackedInstanceStack = [[]];
        $this->fluentInstanceIds = [];
        $this->currentNamespace = '';
        $this->useAliases = [];
    }

    public function enterNode(Node $node): void
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->currentNamespace = $node->name !== null ? $node->name->toString() : '';
            $this->useAliases = [];

            return;
        }

        if ($node instanceof Node\Stmt\Use_ && ($node->type === Node\Stmt\Use_::TYPE_NORMAL || $node->type === Node\Stmt\Use_::TYPE_UNKNOWN)) {
            foreach ($node->uses as $use) {
                $alias = $use->getAlias()->toString();
                $this->useAliases[strtolower($alias)] = ltrim($use->name->toString(), '\\');
            }

            return;
        }

        if ($node instanceof Node\Stmt\GroupUse) {
            $prefix = ltrim($node->prefix->toString(), '\\');
            foreach ($node->uses as $use) {
                $type = $node->type !== Node\Stmt\Use_::TYPE_UNKNOWN ? $node->type : $use->type;
                if ($type !== Node\Stmt\Use_::TYPE_NORMAL && $type !== Node\Stmt\Use_::TYPE_UNKNOWN) {
                    continue;
                }

                $alias = $use->getAlias()->toString();
                $this->useAliases[strtolower($alias)] = $prefix . '\\' . ltrim($use->name->toString(), '\\');
            }

            return;
        }

        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod) {
            $this->pushScope(isolated: true);

            return;
        }

        if ($node instanceof Node\Expr\Closure) {
            $capture = $this->prepareClosureCapture($node->uses, ! $node->static);
            $this->pushScope(
                isolated: true,
                initialBindings: $capture['explicitBindings'],
                initialVarRefGroups: $capture['varRefGroups'],
                initialRefGroupConstraints: $capture['refGroupConstraints'],
                initialSourceKeyGroups: $capture['sourceKeyGroups'],
                initialTrackedInstances: $capture['trackedInstances'],
            );

            return;
        }

        if ($this->isSoftScopeBoundary($node)) {
            $this->pushScope(isolated: false);

            return;
        }

        if ($node instanceof Node\Stmt\If_) {
            $this->pushScope(isolated: false);
            $this->ifScopeStack[] = true;

            return;
        }

        if ($node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_) {
            if ($this->ifScopeStack !== [] && end($this->ifScopeStack)) {
                $this->popScope();
                array_pop($this->ifScopeStack);
                $this->ifScopeStack[] = false;
            }
            $this->pushScope(isolated: false);

            return;
        }

        if ($node instanceof Node\Stmt\TryCatch) {
            $this->pushScope(isolated: false);
            $this->tryCatchScopeStack[] = true;

            return;
        }

        if ($node instanceof Node\Stmt\Catch_ || $node instanceof Node\Stmt\Finally_) {
            if ($this->tryCatchScopeStack !== [] && end($this->tryCatchScopeStack)) {
                $this->popScope();
                array_pop($this->tryCatchScopeStack);
                $this->tryCatchScopeStack[] = false;
            }
            $this->pushScope(isolated: false);
        }
    }

    public function leaveNode(Node $node): void
    {
        if ($node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_) {
            $this->popScope();
        } elseif ($node instanceof Node\Stmt\If_) {
            $wasActive = $this->ifScopeStack !== [] ? array_pop($this->ifScopeStack) : false;
            if ($wasActive) {
                $this->popScope();
            }
        } elseif ($node instanceof Node\Stmt\Catch_ || $node instanceof Node\Stmt\Finally_) {
            $this->popScope();
        } elseif ($node instanceof Node\Stmt\TryCatch) {
            $wasActive = $this->tryCatchScopeStack !== [] ? array_pop($this->tryCatchScopeStack) : false;
            if ($wasActive) {
                $this->popScope();
            }
        }

        if (
            $node instanceof Node\Stmt\Function_
            || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Expr\Closure
            || $this->isSoftScopeBoundary($node)
        ) {
            $this->popScope();
        }
    }

    public function registerVarContract(string $varName, string $docText, string $declaredVarName): void
    {
        $this->scopeStack[$this->depth][$varName] = [
            'docText' => $docText,
            'declaredVarName' => $declaredVarName,
        ];

        if (isset($this->varRefGroupStack[$this->depth][$varName])) {
            $groupId = $this->varRefGroupStack[$this->depth][$varName];
            $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $varName] = $this->createVarTypeConstraint($varName, $docText, $declaredVarName);
        }
    }

    public function registerInferredClass(string $varName, string $className): void
    {
        $this->inferredClassStack[$this->depth][$varName] = $className;
    }

    public function unregisterInferredClass(string $varName): void
    {
        unset($this->inferredClassStack[$this->depth][$varName]);
    }

    public function unregisterVar(string $varName): void
    {
        unset(
            $this->scopeStack[$this->depth][$varName],
            $this->inferredClassStack[$this->depth][$varName],
            $this->trackedInstanceStack[$this->depth][$varName],
        );
        $this->detachVarFromRefGroup($varName);
        $this->onVarMutated($varName);
    }

    public function registerTrackedInstance(string $varName, bool $skipBounded = false): int
    {
        $id = $this->nextInstanceId++;
        $this->trackedInstanceStack[$this->depth][$varName] = [
            'id' => $id,
            'skipBounded' => $skipBounded,
        ];

        return $id;
    }

    /**
     * @param array{id: int, skipBounded: bool} $entry
     */
    public function aliasTrackedInstance(string $varName, array $entry): void
    {
        $this->trackedInstanceStack[$this->depth][$varName] = $entry;
    }

    public function unregisterTrackedInstance(string $varName): void
    {
        unset($this->trackedInstanceStack[$this->depth][$varName]);
    }

    /**
     * @return array{id: int, skipBounded: bool}|null
     */
    public function getTrackedInstance(string $varName): ?array
    {
        for ($i = $this->depth; $i >= 0; $i--) {
            if (isset($this->trackedInstanceStack[$i][$varName])) {
                return $this->trackedInstanceStack[$i][$varName];
            }

            if ($this->isolatedStack[$i]) {
                break;
            }
        }

        return null;
    }

    /**
     * @return array{id: int, skipBounded: bool}
     */
    public function getOrCreateFluentInstance(Node\Expr\New_ $rootNew, bool $skipBounded = false): array
    {
        $objectId = spl_object_id($rootNew);
        if (isset($this->fluentInstanceIds[$objectId])) {
            return $this->fluentInstanceIds[$objectId];
        }

        return $this->fluentInstanceIds[$objectId] = [
            'id' => $this->nextInstanceId++,
            'skipBounded' => $skipBounded,
        ];
    }

    /**
     * @return array{id: int, skipBounded: bool}|null
     */
    public function getExistingFluentInstance(Node\Expr\New_ $rootNew): ?array
    {
        return $this->fluentInstanceIds[spl_object_id($rootNew)] ?? null;
    }

    /**
     * @return non-empty-list<int>
     */
    public function getFramePath(): array
    {
        return $this->frameIdStack;
    }

    public function nextSeq(): int
    {
        return $this->nextCallSeq++;
    }

    /**
     * @return array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string, skipBounded: bool}|null
     */
    public function getTrackedInstanceCallDescriptor(string $varName): ?array
    {
        $entry = $this->getTrackedInstance($varName);
        if ($entry === null) {
            return null;
        }

        return [
            'instanceId' => $entry['id'],
            'framePath' => $this->frameIdStack,
            'seq' => $this->nextCallSeq++,
            'varName' => $varName,
            'skipBounded' => $entry['skipBounded'],
        ];
    }

    /**
     * @return array{instanceId: int, framePath: non-empty-list<int>, seq: int}|null
     */
    public function getTrackedInstanceEscapeDescriptor(string $varName): ?array
    {
        $entry = $this->getTrackedInstance($varName);
        if ($entry === null) {
            return null;
        }

        return [
            'instanceId' => $entry['id'],
            'framePath' => $this->frameIdStack,
            'seq' => $this->nextCallSeq++,
        ];
    }

    /**
     * @return VarContract|null
     */
    public function getActiveVarContract(string $varName): ?array
    {
        for ($i = $this->depth; $i >= 0; $i--) {
            if (isset($this->scopeStack[$i][$varName])) {
                return $this->scopeStack[$i][$varName];
            }

            if ($this->isolatedStack[$i]) {
                break;
            }
        }

        return null;
    }

    public function getInferredClass(string $varName): ?string
    {
        for ($i = $this->depth; $i >= 0; $i--) {
            if (isset($this->inferredClassStack[$i][$varName])) {
                return $this->inferredClassStack[$i][$varName];
            }

            if ($this->isolatedStack[$i]) {
                break;
            }
        }

        return null;
    }

    /**
     * Returns all reference-alias constraints attached to `$varName`'s group, excluding `$varName`'s own `var_type`.
     *
     * @return list<RefConstraint>
     */
    public function getAliasConstraintsForVar(string $varName): array
    {
        $groupId = $this->varRefGroupStack[$this->depth][$varName] ?? null;
        if ($groupId === null) {
            return [];
        }

        $selfKey = 'var:' . $varName;
        $result = [];

        foreach ($this->refGroupConstraintsStack[$this->depth][$groupId] ?? [] as $cKey => $constraint) {
            if ($cKey === $selfKey) {
                continue;
            }

            $result[] = $constraint;
        }

        return $result;
    }

    /**
     * Returns all peer constraints sharing `$sourceKey`'s reference group, excluding `$sourceKey` itself.
     *
     * @return list<RefConstraint>
     */
    public function getPeerConstraintsForSourceKey(string $sourceKey): array
    {
        $groupId = $this->sourceKeyGroupStack[$this->depth][$sourceKey] ?? null;
        if ($groupId === null) {
            return [];
        }

        $result = [];
        foreach ($this->refGroupConstraintsStack[$this->depth][$groupId] ?? [] as $cKey => $constraint) {
            if ($cKey === $sourceKey) {
                continue;
            }

            $result[] = $constraint;
        }

        return $result;
    }

    /**
     * Collects peer constraints matching `$expr`'s canonical source key.
     *
     * @return list<RefConstraint>
     */
    public function getPeerConstraintsForExpr(Node\Expr $expr): array
    {
        $sourceKey = $this->computeSourceKey($expr);
        if ($sourceKey === null) {
            return [];
        }

        return $this->getPeerConstraintsForSourceKey($sourceKey);
    }

    /**
     * Binds the value variable of `foreach ($expr as &$valueVar)` to the element
     * constraint of `$expr` inside the active loop scope frame.
     */
    public function bindForeachByRef(string $valueVarName, Node\Expr $iteratedExpr): void
    {
        if ($valueVarName === '' || $valueVarName === 'this') {
            return;
        }

        $constraints = $this->buildForeachElementConstraints($iteratedExpr);
        foreach ($constraints as $constraint) {
            $this->attachConstraintToVar($valueVarName, $constraint);
        }
    }

    /**
     * @return list<RefConstraint>
     */
    private function buildForeachElementConstraints(Node\Expr $expr): array
    {
        $wildcardStep = [
            'kind' => 'dim',
            'dimKind' => 'dynamic',
            'dimValue' => null,
        ];

        $direct = $this->buildConstraintForExpr($expr);
        if ($direct !== null) {
            return [$this->appendStepToConstraint($direct, $wildcardStep)];
        }

        if (! ($expr instanceof Node\Expr\Variable) || ! \is_string($expr->name) || $expr->name === 'this') {
            return [];
        }

        $varName = $expr->name;
        /** @var list<RefConstraint> $result */
        $result = [];

        $contract = $this->getActiveVarContract($varName);
        if ($contract !== null) {
            $result[] = [
                'kind' => 'var_member',
                'sourceKey' => null,
                'label' => '$' . $varName . '[*]',
                'docText' => $contract['docText'],
                'declaredVarName' => $contract['declaredVarName'],
                'rootVar' => $varName,
                'className' => null,
                'propName' => null,
                'chain' => [$wildcardStep],
            ];
        }

        foreach ($this->getAliasConstraintsForVar($varName) as $alias) {
            $result[] = $this->appendStepToConstraint($alias, $wildcardStep);
        }

        return $result;
    }

    /**
     * @param RefConstraint $constraint
     * @param MemberStep $step
     *
     * @return RefConstraint
     */
    private function appendStepToConstraint(array $constraint, array $step): array
    {
        $constraint['sourceKey'] = null;
        $constraint['chain'][] = $step;
        $constraint['label'] .= '[*]';

        if ($constraint['kind'] === 'var_type') {
            $constraint['kind'] = 'var_member';
        } elseif ($constraint['kind'] === 'prop') {
            $constraint['kind'] = 'prop_dim';
        } elseif ($constraint['kind'] === 'static_prop') {
            $constraint['kind'] = 'static_prop_dim';
        }

        return $constraint;
    }

    public function handleAssignRef(Node\Expr $target, Node\Expr $rhs): void
    {
        $targetIsVar = $target instanceof Node\Expr\Variable && \is_string($target->name) && $target->name !== 'this';
        $rhsIsVar = $rhs instanceof Node\Expr\Variable && \is_string($rhs->name) && $rhs->name !== 'this';

        if ($targetIsVar && $rhsIsVar) {
            /** @var string $targetName */
            $targetName = $target->name;
            /** @var string $rhsName */
            $rhsName = $rhs->name;
            $this->onVarMutated($targetName);
            $this->joinVarRefGroups($targetName, $rhsName);

            $rhsClass = $this->getInferredClass($rhsName);
            if ($rhsClass !== null) {
                $this->registerInferredClass($targetName, $rhsClass);
            } else {
                $this->unregisterInferredClass($targetName);
            }

            return;
        }

        if ($targetIsVar) {
            /** @var string $targetName */
            $targetName = $target->name;
            $this->onVarMutated($targetName);
            $this->unregisterInferredClass($targetName);

            $rhsConstraint = $this->buildConstraintForExpr($rhs);
            if ($rhsConstraint !== null) {
                $this->bindVarToSource($targetName, $rhsConstraint);
            } else {
                $this->detachVarFromRefGroup($targetName);
            }

            return;
        }

        if ($rhsIsVar) {
            /** @var string $rhsName */
            $rhsName = $rhs->name;
            $targetConstraint = $this->buildConstraintForExpr($target);
            if ($targetConstraint !== null) {
                $this->attachConstraintToVar($rhsName, $targetConstraint);
            } else {
                $targetKey = $this->computeSourceKey($target);
                if ($targetKey !== null) {
                    $this->detachSourceKey($targetKey);
                }
            }

            return;
        }

        $targetKey = $this->computeSourceKey($target);
        if ($targetKey !== null) {
            $rhsKey = $this->computeSourceKey($rhs);
            $targetConstraint = $this->buildConstraintForExpr($target);
            $this->bindSourceToSource($targetKey, $targetConstraint, $rhsKey);
        }
    }

    /**
     * Downgrades or detaches live reference constraints rooted at `$varName` when `$varName`
     * is reassigned or unset, matching TypePHP's ScopeManager::onTargetVarMutated().
     */
    public function onVarMutated(string $varName): void
    {
        $frame = $this->refGroupConstraintsStack[$this->depth];
        if ($frame === []) {
            return;
        }

        $changed = false;

        foreach ($frame as $groupId => $constraints) {
            /** @var array<string, RefConstraint> $updated */
            $updated = [];
            $groupChanged = false;

            foreach ($constraints as $cKey => $constraint) {
                $kind = $constraint['kind'];
                $affected = (
                    ($kind === 'prop' || $kind === 'prop_dim' || $kind === 'var_member')
                    && $constraint['rootVar'] === $varName
                );

                if (! $affected) {
                    $updated[$cKey] = $constraint;

                    continue;
                }

                $groupChanged = true;
                $changed = true;

                if ($constraint['sourceKey'] !== null) {
                    unset($this->sourceKeyGroupStack[$this->depth][$constraint['sourceKey']]);
                }

                if ($kind === 'var_member') {
                    $constraint['sourceKey'] = null;
                    $constraint['rootVar'] = null;
                    $updated[$cKey] = $constraint;
                } elseif ($constraint['className'] !== null && $constraint['propName'] !== null) {
                    $constraint['sourceKey'] = null;
                    $constraint['rootVar'] = null;
                    $constraint['kind'] = $kind === 'prop' ? 'static_prop' : 'static_prop_dim';
                    $updated[$cKey] = $constraint;
                }
            }

            if ($groupChanged) {
                $frame[$groupId] = $updated;
            }
        }

        if ($changed) {
            $this->refGroupConstraintsStack[$this->depth] = $frame;
        }
    }

    public function detachSourceKey(string $sourceKey): void
    {
        $oldGroupId = $this->sourceKeyGroupStack[$this->depth][$sourceKey] ?? null;
        if ($oldGroupId === null) {
            return;
        }

        unset($this->sourceKeyGroupStack[$this->depth][$sourceKey]);
        unset($this->refGroupConstraintsStack[$this->depth][$oldGroupId][$sourceKey]);
    }

    public function computeSourceKey(Node\Expr $expr): ?string
    {
        if ($expr instanceof Node\Expr\Variable && \is_string($expr->name)) {
            return 'var:' . $expr->name;
        }

        if ($expr instanceof Node\Expr\PropertyFetch && $expr->name instanceof Node\Identifier) {
            $varKey = $this->computeSourceKey($expr->var);

            return $varKey !== null ? $varKey . '->' . $expr->name->toString() : null;
        }

        if ($expr instanceof Node\Expr\StaticPropertyFetch && $expr->name instanceof Node\VarLikeIdentifier) {
            if ($expr->class instanceof Node\Name) {
                return 'static:' . $expr->class->toString() . '::$' . $expr->name->toString();
            }

            $clsKey = $this->computeSourceKey($expr->class);

            return $clsKey !== null ? 'static:' . $clsKey . '::$' . $expr->name->toString() : null;
        }

        if ($expr instanceof Node\Expr\ArrayDimFetch && $expr->dim !== null) {
            $varKey = $this->computeSourceKey($expr->var);
            if ($varKey === null) {
                return null;
            }

            $dimKey = match (true) {
                $expr->dim instanceof Node\Scalar\String_ => 's:' . $expr->dim->value,
                $expr->dim instanceof Node\Scalar\LNumber => 'i:' . $expr->dim->value,
                $expr->dim instanceof Node\Expr\Variable && \is_string($expr->dim->name) => 'v:' . $expr->dim->name,
                default => null,
            };

            return $dimKey !== null ? $varKey . '[' . $dimKey . ']' : null;
        }

        return null;
    }

    /**
     * @return RefConstraint|null
     */
    private function buildConstraintForExpr(Node\Expr $expr): ?array
    {
        $sourceKey = $this->computeSourceKey($expr);
        $current = $expr;
        /** @var list<MemberStep> $chain */
        $chain = [];

        while ($current instanceof Node\Expr\ArrayDimFetch || $current instanceof Node\Expr\PropertyFetch) {
            if ($current instanceof Node\Expr\ArrayDimFetch) {
                array_unshift($chain, $this->encodeDimStep($current->dim));
                $current = $current->var;
            } elseif ($current->name instanceof Node\Identifier) {
                array_unshift($chain, [
                    'kind' => 'prop',
                    'dimKind' => 'string',
                    'dimValue' => $current->name->toString(),
                ]);
                $current = $current->var;
            } else {
                return null;
            }
        }

        if ($current instanceof Node\Expr\StaticPropertyFetch && $current->name instanceof Node\VarLikeIdentifier && $current->class instanceof Node\Name) {
            $className = $this->resolveClassName($current->class);
            $propName = $current->name->toString();
            $isDim = $chain !== [];

            return [
                'kind' => $isDim ? 'static_prop_dim' : 'static_prop',
                'sourceKey' => $sourceKey,
                'label' => $current->class->toString() . '::$' . $propName . $this->formatChainLabel($chain),
                'docText' => null,
                'declaredVarName' => null,
                'rootVar' => null,
                'className' => $className,
                'propName' => $propName,
                'chain' => $chain,
            ];
        }

        if (! ($current instanceof Node\Expr\Variable) || ! \is_string($current->name) || $chain === []) {
            return null;
        }

        $rootVar = $current->name;
        $firstStep = $chain[0];

        if ($firstStep['kind'] === 'prop' && \is_string($firstStep['dimValue'])) {
            $propName = $firstStep['dimValue'];
            $restChain = \array_slice($chain, 1);

            $rootContract = $rootVar !== 'this' ? $this->getActiveVarContract($rootVar) : null;
            if ($rootContract !== null && str_contains($rootContract['docText'], '{')) {
                return [
                    'kind' => 'var_member',
                    'sourceKey' => $sourceKey,
                    'label' => '$' . $rootVar . '->' . $propName . $this->formatChainLabel($restChain),
                    'docText' => $rootContract['docText'],
                    'declaredVarName' => $rootContract['declaredVarName'],
                    'rootVar' => $rootVar,
                    'className' => null,
                    'propName' => null,
                    'chain' => $chain,
                ];
            }

            $inferredClass = $rootVar !== 'this' ? $this->getInferredClass($rootVar) : null;

            return [
                'kind' => $restChain !== [] ? 'prop_dim' : 'prop',
                'sourceKey' => $sourceKey,
                'label' => '$' . $rootVar . '->' . $propName . $this->formatChainLabel($restChain),
                'docText' => null,
                'declaredVarName' => null,
                'rootVar' => $rootVar,
                'className' => $inferredClass,
                'propName' => $propName,
                'chain' => $restChain,
            ];
        }

        if ($rootVar === 'this') {
            return null;
        }

        $rootContract = $this->getActiveVarContract($rootVar);
        if ($rootContract === null) {
            return null;
        }

        return [
            'kind' => 'var_member',
            'sourceKey' => $sourceKey,
            'label' => '$' . $rootVar . $this->formatChainLabel($chain),
            'docText' => $rootContract['docText'],
            'declaredVarName' => $rootContract['declaredVarName'],
            'rootVar' => $rootVar,
            'className' => null,
            'propName' => null,
            'chain' => $chain,
        ];
    }

    /**
     * @return MemberStep
     */
    private function encodeDimStep(?Node\Expr $dim): array
    {
        if ($dim === null) {
            return ['kind' => 'dim', 'dimKind' => 'append', 'dimValue' => null];
        }

        if ($dim instanceof Node\Scalar\LNumber) {
            return ['kind' => 'dim', 'dimKind' => 'int', 'dimValue' => $dim->value];
        }

        if ($dim instanceof Node\Scalar\String_) {
            return ['kind' => 'dim', 'dimKind' => 'string', 'dimValue' => $dim->value];
        }

        if ($dim instanceof Node\Expr\Variable && \is_string($dim->name)) {
            return ['kind' => 'dim', 'dimKind' => 'var', 'dimValue' => $dim->name];
        }

        return ['kind' => 'dim', 'dimKind' => 'dynamic', 'dimValue' => null];
    }

    /**
     * @param list<MemberStep> $chain
     */
    private function formatChainLabel(array $chain): string
    {
        $out = '';
        foreach ($chain as $step) {
            if ($step['kind'] === 'prop') {
                $out .= '->' . (string) $step['dimValue'];
            } elseif ($step['dimKind'] === 'append') {
                $out .= '[]';
            } elseif ($step['dimKind'] === 'int') {
                $out .= '[' . (string) $step['dimValue'] . ']';
            } elseif ($step['dimKind'] === 'string') {
                $out .= "['" . (string) $step['dimValue'] . "']";
            } elseif ($step['dimKind'] === 'var') {
                $out .= '[$' . (string) $step['dimValue'] . ']';
            } else {
                $out .= '[*]';
            }
        }

        return $out;
    }

    private function joinVarRefGroups(string $lhsVar, string $rhsVar): void
    {
        if ($lhsVar === $rhsVar) {
            $this->ensureVarRefGroup($lhsVar);

            return;
        }

        $this->detachVarFromRefGroup($lhsVar);
        $groupId = $this->ensureVarRefGroup($rhsVar);
        $this->varRefGroupStack[$this->depth][$lhsVar] = $groupId;

        $rhsContract = $this->getActiveVarContract($rhsVar);
        if ($rhsContract !== null) {
            $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $rhsVar] = $this->createVarTypeConstraint(
                $rhsVar,
                $rhsContract['docText'],
                $rhsContract['declaredVarName'],
            );
        }

        $lhsContract = $this->getActiveVarContract($lhsVar);
        if ($lhsContract !== null) {
            $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $lhsVar] = $this->createVarTypeConstraint(
                $lhsVar,
                $lhsContract['docText'],
                $lhsContract['declaredVarName'],
            );
        }
    }

    /**
     * @param RefConstraint $constraint
     */
    private function bindVarToSource(string $varName, array $constraint): void
    {
        $this->detachVarFromRefGroup($varName);
        $sourceKey = $constraint['sourceKey'];

        if ($sourceKey !== null && isset($this->sourceKeyGroupStack[$this->depth][$sourceKey])) {
            $existingGroupId = $this->sourceKeyGroupStack[$this->depth][$sourceKey];
            $this->varRefGroupStack[$this->depth][$varName] = $existingGroupId;
            $this->refGroupConstraintsStack[$this->depth][$existingGroupId][$sourceKey] = $constraint;

            $contract = $this->getActiveVarContract($varName);
            if ($contract !== null) {
                $this->refGroupConstraintsStack[$this->depth][$existingGroupId]['var:' . $varName] = $this->createVarTypeConstraint(
                    $varName,
                    $contract['docText'],
                    $contract['declaredVarName'],
                );
            }

            return;
        }

        $this->attachConstraintToVar($varName, $constraint);
    }

    /**
     * @param RefConstraint $constraint
     */
    private function attachConstraintToVar(string $varName, array $constraint): void
    {
        $sourceKey = $constraint['sourceKey'];
        if ($sourceKey !== null) {
            $this->detachSourceKey($sourceKey);
        }

        $groupId = $this->ensureVarRefGroup($varName);
        $contract = $this->getActiveVarContract($varName);
        if ($contract !== null) {
            $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $varName] = $this->createVarTypeConstraint(
                $varName,
                $contract['docText'],
                $contract['declaredVarName'],
            );
        }

        $constraintKey = $sourceKey ?? ('anon:' . $this->nextGroupId++);
        $this->refGroupConstraintsStack[$this->depth][$groupId][$constraintKey] = $constraint;

        if ($sourceKey !== null) {
            $this->sourceKeyGroupStack[$this->depth][$sourceKey] = $groupId;
        }
    }

    /**
     * @param RefConstraint|null $lhsConstraint
     */
    private function bindSourceToSource(string $lhsSourceKey, ?array $lhsConstraint, ?string $rhsSourceKey): void
    {
        if ($lhsSourceKey === $rhsSourceKey) {
            return;
        }

        $this->detachSourceKey($lhsSourceKey);

        if ($rhsSourceKey !== null && $lhsConstraint !== null && isset($this->sourceKeyGroupStack[$this->depth][$rhsSourceKey])) {
            $rhsGroupId = $this->sourceKeyGroupStack[$this->depth][$rhsSourceKey];
            $this->refGroupConstraintsStack[$this->depth][$rhsGroupId][$lhsSourceKey] = $lhsConstraint;
            $this->sourceKeyGroupStack[$this->depth][$lhsSourceKey] = $rhsGroupId;
        }
    }

    private function detachVarFromRefGroup(string $varName): void
    {
        $oldGroupId = $this->varRefGroupStack[$this->depth][$varName] ?? null;
        if ($oldGroupId === null) {
            return;
        }

        unset($this->varRefGroupStack[$this->depth][$varName]);
        unset($this->refGroupConstraintsStack[$this->depth][$oldGroupId]['var:' . $varName]);

        if (! \in_array($oldGroupId, $this->varRefGroupStack[$this->depth], true)) {
            $sourceKeysForGroup = [];
            foreach ($this->sourceKeyGroupStack[$this->depth] as $sKey => $gId) {
                if ($gId === $oldGroupId) {
                    $sourceKeysForGroup[] = $sKey;
                }
            }

            if (\count($sourceKeysForGroup) < 2) {
                unset($this->refGroupConstraintsStack[$this->depth][$oldGroupId]);
                foreach ($sourceKeysForGroup as $sKey) {
                    unset($this->sourceKeyGroupStack[$this->depth][$sKey]);
                }
            }
        }
    }

    private function ensureVarRefGroup(string $varName): int
    {
        if (isset($this->varRefGroupStack[$this->depth][$varName])) {
            return $this->varRefGroupStack[$this->depth][$varName];
        }

        $groupId = $this->nextGroupId++;
        $this->varRefGroupStack[$this->depth][$varName] = $groupId;
        $this->refGroupConstraintsStack[$this->depth][$groupId] = [];

        return $groupId;
    }

    /**
     * @return RefConstraint
     */
    private function createVarTypeConstraint(string $varName, string $docText, string $declaredVarName): array
    {
        return [
            'kind' => 'var_type',
            'sourceKey' => 'var:' . $varName,
            'label' => '$' . $varName,
            'docText' => $docText,
            'declaredVarName' => $declaredVarName,
            'rootVar' => $varName,
            'className' => null,
            'propName' => null,
            'chain' => [],
        ];
    }

    /**
     * @param array<Node\ClosureUse> $uses
     *
     * @return array{
     *     explicitBindings: array<string, VarContract>,
     *     varRefGroups: array<string, int>,
     *     refGroupConstraints: array<int, array<string, RefConstraint>>,
     *     sourceKeyGroups: array<string, int>,
     *     trackedInstances: array<string, array{id: int, skipBounded: bool}>
     * }
     */
    private function prepareClosureCapture(array $uses, bool $hasThis): array
    {
        /** @var array<string, true> $capturedVarSet */
        $capturedVarSet = [];
        foreach ($uses as $use) {
            if (\is_string($use->var->name)) {
                $capturedVarSet[$use->var->name] = true;
            }
        }

        /** @var array<string, VarContract> $explicitBindings */
        $explicitBindings = [];
        /** @var array<string, int> $varRefGroups */
        $varRefGroups = [];
        /** @var array<int, array<string, RefConstraint>> $refGroupConstraints */
        $refGroupConstraints = [];
        /** @var array<string, int> $sourceKeyGroups */
        $sourceKeyGroups = [];
        /** @var array<int, int> $outerToInnerGroupMap */
        $outerToInnerGroupMap = [];
        /** @var array<string, array{id: int, skipBounded: bool}> $trackedInstances */
        $trackedInstances = [];

        foreach ($uses as $use) {
            if (! \is_string($use->var->name)) {
                continue;
            }

            $varName = $use->var->name;
            $outerContract = $this->getActiveVarContract($varName);
            if ($outerContract !== null) {
                $explicitBindings[$varName] = $outerContract;
            }

            $outerInstance = $this->getTrackedInstance($varName);
            if ($outerInstance !== null) {
                $trackedInstances[$varName] = $outerInstance;
            }

            if (! $use->byRef) {
                continue;
            }

            $outerGroupId = $this->varRefGroupStack[$this->depth][$varName] ?? null;
            if ($outerGroupId === null) {
                continue;
            }

            if (isset($outerToInnerGroupMap[$outerGroupId])) {
                $varRefGroups[$varName] = $outerToInnerGroupMap[$outerGroupId];

                continue;
            }

            $innerGroupId = $this->nextGroupId++;
            $outerToInnerGroupMap[$outerGroupId] = $innerGroupId;
            $varRefGroups[$varName] = $innerGroupId;

            foreach ($this->refGroupConstraintsStack[$this->depth][$outerGroupId] ?? [] as $cKey => $constraint) {
                $adapted = $this->adaptConstraintForClosure($constraint, $capturedVarSet, $hasThis);
                if ($adapted === null) {
                    continue;
                }

                $refGroupConstraints[$innerGroupId][$cKey] = $adapted;
                if ($adapted['sourceKey'] !== null && $adapted['kind'] !== 'var_type') {
                    $sourceKeyGroups[$adapted['sourceKey']] = $innerGroupId;
                }
            }
        }

        return [
            'explicitBindings' => $explicitBindings,
            'varRefGroups' => $varRefGroups,
            'refGroupConstraints' => $refGroupConstraints,
            'sourceKeyGroups' => $sourceKeyGroups,
            'trackedInstances' => $trackedInstances,
        ];
    }

    /**
     * @param RefConstraint $constraint
     * @param array<string, true> $capturedVarSet
     *
     * @return RefConstraint|null
     */
    private function adaptConstraintForClosure(array $constraint, array $capturedVarSet, bool $hasThis): ?array
    {
        $kind = $constraint['kind'];

        if ($kind === 'var_type' || $kind === 'static_prop' || $kind === 'static_prop_dim') {
            return $constraint;
        }

        if ($kind === 'var_member') {
            $rootAvailable = $constraint['rootVar'] !== null && isset($capturedVarSet[$constraint['rootVar']]);
            if (! $rootAvailable) {
                $constraint['sourceKey'] = null;
                $constraint['rootVar'] = null;
            }

            return $constraint;
        }

        $rootAvailable = $constraint['rootVar'] === 'this'
            ? $hasThis
            : ($constraint['rootVar'] !== null && isset($capturedVarSet[$constraint['rootVar']]));

        if ($rootAvailable) {
            return $constraint;
        }

        if ($constraint['className'] !== null && $constraint['propName'] !== null) {
            $constraint['sourceKey'] = null;
            $constraint['rootVar'] = null;
            $constraint['kind'] = $kind === 'prop' ? 'static_prop' : 'static_prop_dim';

            return $constraint;
        }

        return null;
    }

    private function isSoftScopeBoundary(Node $node): bool
    {
        return $node instanceof Node\Expr\ArrowFunction
            || $node instanceof Node\Stmt\Block
            || $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\While_
            || $node instanceof Node\Stmt\For_
            || $node instanceof Node\Stmt\Do_
            || $node instanceof Node\Stmt\Case_
            || $node instanceof Node\MatchArm;
    }

    /**
     * @param array<string, VarContract> $initialBindings
     * @param array<string, int> $initialVarRefGroups
     * @param array<int, array<string, RefConstraint>> $initialRefGroupConstraints
     * @param array<string, int> $initialSourceKeyGroups
     * @param array<string, array{id: int, skipBounded: bool}> $initialTrackedInstances
     */
    private function pushScope(
        bool $isolated,
        array $initialBindings = [],
        array $initialVarRefGroups = [],
        array $initialRefGroupConstraints = [],
        array $initialSourceKeyGroups = [],
        array $initialTrackedInstances = [],
    ): void {
        $prevDepth = $this->depth;
        $this->depth++;
        $this->frameIdStack[] = $this->nextFrameId++;
        $this->scopeStack[] = $isolated ? $initialBindings : $this->scopeStack[$prevDepth];
        $this->inferredClassStack[] = $isolated ? [] : $this->inferredClassStack[$prevDepth];
        $this->trackedInstanceStack[] = $isolated ? $initialTrackedInstances : $this->trackedInstanceStack[$prevDepth];
        $this->isolatedStack[] = $isolated;

        if ($isolated) {
            $this->varRefGroupStack[] = $initialVarRefGroups;
            $this->refGroupConstraintsStack[] = $initialRefGroupConstraints;
            $this->sourceKeyGroupStack[] = $initialSourceKeyGroups;
        } else {
            $this->varRefGroupStack[] = $this->varRefGroupStack[$prevDepth];
            $this->refGroupConstraintsStack[] = $this->refGroupConstraintsStack[$prevDepth];
            $this->sourceKeyGroupStack[] = $this->sourceKeyGroupStack[$prevDepth];
        }
    }

    private function popScope(): void
    {
        if ($this->depth > 0) {
            array_pop($this->scopeStack);
            array_pop($this->inferredClassStack);
            array_pop($this->trackedInstanceStack);
            if (\count($this->frameIdStack) > 1) {
                array_pop($this->frameIdStack);
            }
            array_pop($this->varRefGroupStack);
            array_pop($this->refGroupConstraintsStack);
            array_pop($this->sourceKeyGroupStack);
            array_pop($this->isolatedStack);
            $this->depth--;
        }
    }

    public function resolveClassName(Node\Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');
        if ($resolved instanceof Node\Name) {
            return ltrim($resolved->toString(), '\\');
        }

        $raw = $name->toString();
        $lower = strtolower($raw);
        if ($lower === 'self' || $lower === 'static' || $lower === 'parent') {
            return $lower;
        }

        if ($name->isFullyQualified()) {
            return ltrim($raw, '\\');
        }

        $parts = $name->getParts();
        $firstLower = strtolower($parts[0]);
        if (isset($this->useAliases[$firstLower])) {
            $base = $this->useAliases[$firstLower];
            if (\count($parts) === 1) {
                return $base;
            }

            return $base . '\\' . implode('\\', \array_slice($parts, 1));
        }

        if ($this->currentNamespace !== '') {
            return $this->currentNamespace . '\\' . $raw;
        }

        return $raw;
    }
}
