<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Ast;

use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use TypePHP\PHPStan\Parser\InlineVarExtractor;

/**
 * @internal
 */
final class TypePHPAnnotationVisitor extends NodeVisitorAbstract
{
    /**
     * Tracks start file positions of comments already claimed during traversal so nested
     * expressions cannot double-claim the same comment.
     *
     * @var array<int, true>
     */
    private array $claimedCommentPositions = [];

    private VarScopeTracker $varScopeTracker;

    /**
     * Tracks variable names declared on an outer Stmt\Expression's Assign/AssignRef so the
     * initial assignment itself is left to PHPStan's native `@var` checks without duplication.
     *
     * @var array<int, array<string, true>>
     */
    private array $declaringAssignSkipMap = [];

    /**
     * Tracks variable names declared on an outer Stmt\Expression's Assign whose RHS
     * carries an explicit chained-new `@var` or `@template-bind` annotation so
     * PersistentVarRule can validate incompatible types while allowing narrowing.
     *
     * @var array<int, array<string, true>>
     */
    private array $declaringAssignCheckMap = [];

    public function __construct(
        private readonly bool $annotatedNew = true,
        private readonly bool $templateBind = true,
        private readonly bool $respectTypePhpIgnore = false,
        private readonly bool $persistentVar = true,
    ) {
        $this->varScopeTracker = new VarScopeTracker();
    }

    /**
     * @param array<Node> $nodes
     *
     * @return array<Node>|null
     */
    public function beforeTraverse(array $nodes): ?array
    {
        $this->claimedCommentPositions = [];
        $this->varScopeTracker->reset();
        $this->declaringAssignSkipMap = [];
        $this->declaringAssignCheckMap = [];

        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if ($this->persistentVar) {
            $this->varScopeTracker->enterNode($node);
        }

        if ($node instanceof Node\Stmt\Expression) {
            $this->handleExpressionStmt($node);

            return null;
        }

        if ($node instanceof Node\Stmt\Return_) {
            $this->handleReturnStmt($node);

            return null;
        }

        if ($this->persistentVar && $node instanceof Node\Stmt\For_) {
            $this->registerPersistentVarDocs($node);

            return null;
        }

        if ($this->persistentVar && $node instanceof Node\Stmt\Foreach_) {
            $defaultVar = ($node->valueVar instanceof Node\Expr\Variable && \is_string($node->valueVar->name))
                ? $node->valueVar->name
                : '';
            $this->registerPersistentVarDocs($node, $defaultVar);

            if ($node->byRef && $defaultVar !== '') {
                $this->varScopeTracker->bindForeachByRef($defaultVar, $node->expr);
            }

            return null;
        }

        if ($this->persistentVar && $node instanceof Node\Stmt\Nop) {
            $this->registerPersistentVarDocs($node);

            return null;
        }

        if ($this->persistentVar && $node instanceof Node\Stmt\Unset_) {
            $this->handleUnsetStmt($node);

            return null;
        }

        if ($node instanceof Node\Arg || $node instanceof Node\ArrayItem) {
            $this->handleWrapperNode($node, $node->value);

            return null;
        }

        if ($node instanceof Node\MatchArm) {
            $this->handleWrapperNode($node, $node->body);

            return null;
        }

        if ($node instanceof Node\Expr\New_) {
            $this->handleDirectNew($node);

            return null;
        }

        if ($this->persistentVar && $this->isPersistentMutationExpr($node)) {
            $this->attachPersistentVarChecks($node);
        }

        if (
            $this->annotatedNew
            && (
                $node instanceof Node\Expr\MethodCall
                || $node instanceof Node\Expr\NullsafeMethodCall
                || $node instanceof Node\Expr\PropertyFetch
                || $node instanceof Node\Expr\NullsafePropertyFetch
                || $node instanceof Node\Expr\ArrayDimFetch
            )
        ) {
            $doc = $this->findUnnamedVarDoc($node);
            if ($doc !== null) {
                $rootNew = $this->findChainedRootNew($node);
                if ($rootNew !== null) {
                    $this->attachNewVarDoc($rootNew, $doc, chainOnly: true);
                }
            }
        }

        if (
            $node instanceof Node\Expr\FuncCall
            || $node instanceof Node\Expr\MethodCall
            || $node instanceof Node\Expr\NullsafeMethodCall
            || $node instanceof Node\Expr\StaticCall
        ) {
            $this->handleDirectCall($node);
        }

        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if (! $this->persistentVar) {
            return null;
        }

        if (
            $node instanceof Node\Stmt\Expression
            && ($node->expr instanceof Node\Expr\Assign || $node->expr instanceof Node\Expr\AssignRef)
        ) {
            unset(
                $this->declaringAssignSkipMap[spl_object_id($node->expr)],
                $this->declaringAssignCheckMap[spl_object_id($node->expr)],
            );
        }

        $this->varScopeTracker->leaveNode($node);

        return null;
    }

    /**
     * Registers all `@var` tags attached to `$node` into the current lexical scope frame.
     *
     * @return array<string, true> Variable names registered from this node
     */
    private function registerPersistentVarDocs(Node $node, string $defaultVarName = ''): array
    {
        $registered = [];

        foreach ($node->getComments() as $comment) {
            if (! ($comment instanceof Doc)) {
                continue;
            }

            $text = $comment->getText();
            if (! str_contains($text, '@var') && ! str_contains($text, '@phpstan-var') && ! str_contains($text, '@psalm-var')) {
                continue;
            }

            if ($this->respectTypePhpIgnore && InlineVarExtractor::hasTypePhpIgnoreTag($text)) {
                continue;
            }

            foreach (InlineVarExtractor::extractAllVarTags($text, $defaultVarName) as $targetVar => $declaredVar) {
                $this->varScopeTracker->registerVarContract($targetVar, $text, $declaredVar);
                $registered[$targetVar] = true;
            }
        }

        return $registered;
    }

    private function handleUnsetStmt(Node\Stmt\Unset_ $node): void
    {
        if ($this->respectTypePhpIgnore && $this->hasIgnoreComment($node)) {
            return;
        }

        /** @var array<string, array{docText: string, declaredVarName: string}> $checks */
        $checks = [];
        /** @var list<array{kind: 'var_type'|'var_member'|'prop'|'prop_dim'|'static_prop'|'static_prop_dim', sourceKey: string|null, label: string, docText: string|null, declaredVarName: string|null, rootVar: string|null, className: string|null, propName: string|null, chain: list<array{kind: 'dim'|'prop', dimKind: 'append'|'int'|'string'|'var'|'dynamic', dimValue: int|string|null}>, isPeer?: bool}> $refChecks */
        $refChecks = [];
        /** @var list<string> $varsToUnregister */
        $varsToUnregister = [];
        /** @var list<string> $sourceKeysToDetach */
        $sourceKeysToDetach = [];

        foreach ($node->vars as $varExpr) {
            if ($varExpr instanceof Node\Expr\Variable) {
                if (\is_string($varExpr->name)) {
                    $varsToUnregister[] = $varExpr->name;
                }

                continue;
            }

            $rootVar = $this->extractMutationRootVariable($varExpr);
            if ($rootVar !== null) {
                $contract = $this->varScopeTracker->getActiveVarContract($rootVar);
                if ($contract !== null) {
                    $checks[$rootVar] = $contract;
                }

                foreach ($this->varScopeTracker->getAliasConstraintsForVar($rootVar) as $constraint) {
                    if ($constraint['kind'] === 'var_type' || $constraint['kind'] === 'prop' || $constraint['kind'] === 'static_prop') {
                        $refChecks[] = $constraint;
                    }
                }
            }

            $sourceKey = $this->varScopeTracker->computeSourceKey($varExpr);
            if ($sourceKey !== null) {
                $sourceKeysToDetach[] = $sourceKey;
            }
        }

        if ($checks !== []) {
            $node->setAttribute(AnnotationAttributes::PERSISTENT_VAR_CHECKS, $checks);
        }

        if ($refChecks !== []) {
            $node->setAttribute(AnnotationAttributes::PERSISTENT_REF_CHECKS, $refChecks);
        }

        foreach ($varsToUnregister as $varName) {
            $this->varScopeTracker->unregisterVar($varName);
        }

        foreach ($sourceKeysToDetach as $sourceKey) {
            $this->varScopeTracker->detachSourceKey($sourceKey);
        }
    }

    private function isPersistentMutationExpr(Node $node): bool
    {
        return $node instanceof Node\Expr\Assign
            || $node instanceof Node\Expr\AssignRef
            || $node instanceof Node\Expr\AssignOp
            || $node instanceof Node\Expr\PreInc
            || $node instanceof Node\Expr\PostInc
            || $node instanceof Node\Expr\PreDec
            || $node instanceof Node\Expr\PostDec;
    }

    private function attachPersistentVarChecks(Node $node): void
    {
        if ($this->respectTypePhpIgnore && $this->hasIgnoreComment($node)) {
            return;
        }

        if (
            ! (
                $node instanceof Node\Expr\Assign
                || $node instanceof Node\Expr\AssignRef
                || $node instanceof Node\Expr\AssignOp
                || $node instanceof Node\Expr\PreInc
                || $node instanceof Node\Expr\PostInc
                || $node instanceof Node\Expr\PreDec
                || $node instanceof Node\Expr\PostDec
            )
        ) {
            return;
        }

        $target = $node->var;
        $nodeObjectId = spl_object_id($node);
        $skipVars = $this->declaringAssignSkipMap[$nodeObjectId] ?? [];
        $checkVars = $this->declaringAssignCheckMap[$nodeObjectId] ?? [];
        /** @var array<string, array{docText: string, declaredVarName: string}> $checks */
        $checks = [];
        /** @var list<array{kind: 'var_type'|'var_member'|'prop'|'prop_dim'|'static_prop'|'static_prop_dim', sourceKey: string|null, label: string, docText: string|null, declaredVarName: string|null, rootVar: string|null, className: string|null, propName: string|null, chain: list<array{kind: 'dim'|'prop', dimKind: 'append'|'int'|'string'|'var'|'dynamic', dimValue: int|string|null}>, isPeer?: bool}> $refChecks */
        $refChecks = [];

        if ($node instanceof Node\Expr\Assign && ($target instanceof Node\Expr\List_ || $target instanceof Node\Expr\Array_)) {
            foreach ($this->collectDestructuredVariableNames($target) as $varName) {
                if (isset($skipVars[$varName])) {
                    continue;
                }

                $contract = $this->varScopeTracker->getActiveVarContract($varName);
                if ($contract !== null) {
                    $checks[$varName] = $contract;
                }

                foreach ($this->varScopeTracker->getAliasConstraintsForVar($varName) as $constraint) {
                    $refChecks[] = $constraint;
                }
            }
        } else {
            $rootVar = $this->extractMutationRootVariable($target);
            $isWholeReassign = $target instanceof Node\Expr\Variable;
            $isDeclaringCheck = $rootVar !== null && $isWholeReassign && isset($checkVars[$rootVar]);

            if ($rootVar !== null && ! ($isWholeReassign && isset($skipVars[$rootVar]))) {
                $contract = $this->varScopeTracker->getActiveVarContract($rootVar);
                if ($contract !== null) {
                    $checks[$rootVar] = $contract;
                }

                if ($isDeclaringCheck) {
                    $node->setAttribute(AnnotationAttributes::PERSISTENT_VAR_DECLARING_CHECK, true);
                }

                if (! ($node instanceof Node\Expr\AssignRef && $isWholeReassign)) {
                    foreach ($this->varScopeTracker->getAliasConstraintsForVar($rootVar) as $constraint) {
                        $refChecks[] = $constraint;
                    }
                }
            }

            if (! ($node instanceof Node\Expr\AssignRef) && ! $isWholeReassign) {
                foreach ($this->varScopeTracker->getPeerConstraintsForExpr($target) as $peer) {
                    $peer['isPeer'] = true;
                    $refChecks[] = $peer;
                }
            }
        }

        if ($checks !== []) {
            $node->setAttribute(AnnotationAttributes::PERSISTENT_VAR_CHECKS, $checks);
        }

        if ($refChecks !== []) {
            $node->setAttribute(AnnotationAttributes::PERSISTENT_REF_CHECKS, $refChecks);
        }

        if ($node instanceof Node\Expr\AssignRef) {
            $this->varScopeTracker->handleAssignRef($target, $node->expr);
        } elseif ($node instanceof Node\Expr\Assign && $target instanceof Node\Expr\Variable && \is_string($target->name) && $target->name !== 'this') {
            $this->varScopeTracker->onVarMutated($target->name);
            if ($node->expr instanceof Node\Expr\New_ && $node->expr->class instanceof Node\Name) {
                $this->varScopeTracker->registerInferredClass($target->name, $this->varScopeTracker->resolveClassName($node->expr->class));
            } else {
                $this->varScopeTracker->unregisterInferredClass($target->name);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function collectDestructuredVariableNames(Node\Expr\Array_|Node\Expr\List_ $target): array
    {
        $names = [];
        foreach ($target->items as $item) {
            if ($item === null) {
                continue;
            }

            if ($item->value instanceof Node\Expr\Variable && \is_string($item->value->name)) {
                $names[] = $item->value->name;
            } elseif ($item->value instanceof Node\Expr\Array_ || $item->value instanceof Node\Expr\List_) {
                foreach ($this->collectDestructuredVariableNames($item->value) as $nested) {
                    $names[] = $nested;
                }
            }
        }

        return $names;
    }

    private function extractMutationRootVariable(Node\Expr $expr): ?string
    {
        $current = $expr;
        while ($current instanceof Node\Expr\ArrayDimFetch || $current instanceof Node\Expr\PropertyFetch) {
            $current = $current->var;
        }

        if ($current instanceof Node\Expr\Variable && \is_string($current->name) && $current->name !== 'this') {
            return $current->name;
        }

        return null;
    }

    private function handleExpressionStmt(Node\Stmt\Expression $node): void
    {
        if ($this->respectTypePhpIgnore && $this->hasIgnoreComment($node)) {
            $this->markTargetIgnored($node->expr);
        }

        $bindComment = null;
        if ($this->templateBind) {
            $bindComment = $this->findTemplateBindComment($node);
            if ($bindComment !== null) {
                $this->attachTemplateBindDoc($node->expr, $bindComment);
            }
        }

        $expr = $node->expr;

        if ($this->persistentVar) {
            $defaultVarName = (
                ($expr instanceof Node\Expr\Assign || $expr instanceof Node\Expr\AssignRef)
                && $expr->var instanceof Node\Expr\Variable
                && \is_string($expr->var->name)
            ) ? $expr->var->name : '';

            $registered = $this->registerPersistentVarDocs($node, $defaultVarName);
            if (
                $registered !== []
                && ($expr instanceof Node\Expr\Assign || $expr instanceof Node\Expr\AssignRef)
            ) {
                if (
                    $expr instanceof Node\Expr\Assign
                    && $this->hasExplicitNonDirectNewRhsAnnotation($expr->expr, $bindComment)
                ) {
                    $this->declaringAssignCheckMap[spl_object_id($expr)] = $registered;
                } else {
                    $this->declaringAssignSkipMap[spl_object_id($expr)] = $registered;
                }
            }
        }

        if (! $this->annotatedNew) {
            return;
        }

        if (
            ($expr instanceof Node\Expr\Assign || $expr instanceof Node\Expr\AssignOp || $expr instanceof Node\Expr\AssignRef)
            && $expr->var instanceof Node\Expr\Variable
            && \is_string($expr->var->name)
        ) {
            $matched = $this->findVarDocForVariable($node, $expr->var->name);
            if ($matched === null) {
                return;
            }

            if ($expr->expr instanceof Node\Expr\New_) {
                if ($expr instanceof Node\Expr\Assign && $this->findUnnamedVarDoc($expr->expr) !== null) {
                    if ($this->respectTypePhpIgnore && $this->hasIgnoreComment($node)) {
                        return;
                    }

                    $this->markClaimed($matched['doc']);
                    $expr->expr->setAttribute(AnnotationAttributes::OUTER_NEW_VAR_DOC, $matched['doc']->getText());
                    $expr->expr->setAttribute(AnnotationAttributes::OUTER_NEW_VAR_NAME, $matched['varName']);
                    $expr->expr->setAttribute(AnnotationAttributes::OUTER_NEW_VAR_TARGET_NAME, $expr->var->name);

                    return;
                }

                $this->attachNewVarDoc($expr->expr, $matched['doc'], chainOnly: false, varName: $matched['varName'], fromLocalAssign: true);

                return;
            }

            $rootNew = $this->findChainedRootNew($expr->expr);
            if ($rootNew !== null && $this->findUnnamedVarDoc($expr->expr) === null) {
                $this->attachNewVarDoc($rootNew, $matched['doc'], chainOnly: true, varName: $matched['varName'], fromLocalAssign: true);
            }

            return;
        }

        $doc = $this->findUnnamedVarDoc($node);
        if ($doc === null) {
            return;
        }

        if ($expr instanceof Node\Expr\Assign || $expr instanceof Node\Expr\AssignOp || $expr instanceof Node\Expr\AssignRef) {
            if ($expr->expr instanceof Node\Expr\New_) {
                if ($this->attachNewVarDoc($expr->expr, $doc, chainOnly: false)) {
                    $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_STMT, true);
                }

                return;
            }

            $rhsRootNew = $this->findChainedRootNew($expr->expr);
            if ($rhsRootNew !== null) {
                if ($this->attachNewVarDoc($rhsRootNew, $doc, chainOnly: true)) {
                    $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_STMT, true);
                    $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_CHAIN_STMT, true);
                }

                return;
            }

            $lhsRootNew = $this->findChainedRootNew($expr->var);
            if ($lhsRootNew !== null && $this->attachNewVarDoc($lhsRootNew, $doc, chainOnly: true)) {
                $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_STMT, true);
                $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_CHAIN_STMT, true);
            }

            return;
        }

        if ($expr instanceof Node\Expr\New_) {
            if ($this->attachNewVarDoc($expr, $doc, chainOnly: false)) {
                $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_STMT, true);
            }

            return;
        }

        $rootNew = $this->findChainedRootNew($expr);
        if ($rootNew !== null && $this->attachNewVarDoc($rootNew, $doc, chainOnly: true)) {
            $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_STMT, true);
            $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_CHAIN_STMT, true);
        }
    }

    private function handleReturnStmt(Node\Stmt\Return_ $node): void
    {
        if ($node->expr === null) {
            return;
        }

        if ($this->respectTypePhpIgnore && $this->hasIgnoreComment($node)) {
            $this->markTargetIgnored($node->expr);
        }

        if ($this->templateBind) {
            $bindComment = $this->findTemplateBindComment($node);
            if ($bindComment !== null) {
                $this->attachTemplateBindDoc($node->expr, $bindComment);
            }
        }

        if (! $this->annotatedNew) {
            return;
        }

        $doc = $this->findUnnamedVarDoc($node);
        if ($doc === null) {
            return;
        }

        if ($node->expr instanceof Node\Expr\New_) {
            if ($this->attachNewVarDoc($node->expr, $doc, chainOnly: false)) {
                $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_STMT, true);
            }

            return;
        }

        $rootNew = $this->findChainedRootNew($node->expr);
        if ($rootNew !== null && $this->attachNewVarDoc($rootNew, $doc, chainOnly: true)) {
            $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_STMT, true);
            $node->setAttribute(AnnotationAttributes::CONSUMED_VAR_CHAIN_STMT, true);
        }
    }

    private function handleWrapperNode(Node $wrapper, Node\Expr $targetExpr): void
    {
        if ($this->persistentVar && $wrapper instanceof Node\Arg) {
            $this->attachPersistentCallArgChecks($wrapper);
        }

        if ($this->templateBind) {
            $bindComment = $this->findTemplateBindComment($wrapper);
            if ($bindComment !== null) {
                $this->attachTemplateBindDoc($targetExpr, $bindComment);
            }
        }

        if (! $this->annotatedNew) {
            return;
        }

        $doc = $this->findUnnamedVarDoc($wrapper);
        if ($doc === null) {
            return;
        }

        if ($targetExpr instanceof Node\Expr\New_) {
            $this->attachNewVarDoc($targetExpr, $doc, chainOnly: false);

            return;
        }

        $rootNew = $this->findChainedRootNew($targetExpr);
        if ($rootNew !== null) {
            $this->attachNewVarDoc($rootNew, $doc, chainOnly: true);
        }
    }

    private function attachPersistentCallArgChecks(Node\Arg $arg): void
    {
        if ($arg->unpack) {
            return;
        }

        $target = $arg->value;
        if (
            ! (
                $target instanceof Node\Expr\Variable
                || $target instanceof Node\Expr\ArrayDimFetch
                || $target instanceof Node\Expr\PropertyFetch
                || $target instanceof Node\Expr\StaticPropertyFetch
            )
        ) {
            return;
        }

        /** @var array<string, array{docText: string, declaredVarName: string}> $checks */
        $checks = [];
        /** @var list<array{kind: 'var_type'|'var_member'|'prop'|'prop_dim'|'static_prop'|'static_prop_dim', sourceKey: string|null, label: string, docText: string|null, declaredVarName: string|null, rootVar: string|null, className: string|null, propName: string|null, chain: list<array{kind: 'dim'|'prop', dimKind: 'append'|'int'|'string'|'var'|'dynamic', dimValue: int|string|null}>}> $refChecks */
        $refChecks = [];

        $rootVar = $this->extractMutationRootVariable($target);
        if ($rootVar !== null) {
            $contract = $this->varScopeTracker->getActiveVarContract($rootVar);
            if ($contract !== null) {
                $checks[$rootVar] = $contract;
            }

            foreach ($this->varScopeTracker->getAliasConstraintsForVar($rootVar) as $constraint) {
                $refChecks[] = $constraint;
            }
        }

        if (! ($target instanceof Node\Expr\Variable)) {
            foreach ($this->varScopeTracker->getPeerConstraintsForExpr($target) as $peer) {
                $refChecks[] = $peer;
            }
        }

        if ($checks !== []) {
            $arg->setAttribute(AnnotationAttributes::PERSISTENT_VAR_CHECKS, $checks);
        }

        if ($refChecks !== []) {
            $arg->setAttribute(AnnotationAttributes::PERSISTENT_REF_CHECKS, $refChecks);
        }
    }

    private function handleDirectNew(Node\Expr\New_ $node): void
    {
        if ($this->respectTypePhpIgnore && $this->hasIgnoreComment($node)) {
            $node->setAttribute(AnnotationAttributes::TYPEPHP_IGNORED, true);
        }

        if ($this->templateBind) {
            $bindComment = $this->findTemplateBindComment($node);
            if ($bindComment !== null && $node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) === null) {
                $this->markClaimed($bindComment);
                $node->setAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC, $bindComment->getText());
            }
        }

        if (! $this->annotatedNew) {
            return;
        }

        $doc = $this->findUnnamedVarDoc($node);
        if ($doc !== null) {
            $this->markClaimed($doc);
            $node->setAttribute(AnnotationAttributes::NEW_VAR_DOC, $doc->getText());
            $node->setAttribute(AnnotationAttributes::NEW_VAR_NAME, '');
            $node->setAttribute(AnnotationAttributes::NEW_VAR_CHAIN_ONLY, false);
            $node->setAttribute(AnnotationAttributes::NEW_VAR_FROM_LOCAL_ASSIGN, false);
        }
    }

    private function handleDirectCall(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $node,
    ): void {
        if ($this->respectTypePhpIgnore && $this->hasIgnoreComment($node)) {
            $node->setAttribute(AnnotationAttributes::TYPEPHP_IGNORED, true);
        }

        if (! $this->templateBind || $node->isFirstClassCallable()) {
            return;
        }

        if ($node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) !== null) {
            return;
        }

        $comment = $this->findTemplateBindComment($node);

        if (
            $comment === null
            && (
                $node instanceof Node\Expr\MethodCall
                || $node instanceof Node\Expr\NullsafeMethodCall
                || $node instanceof Node\Expr\StaticCall
            )
        ) {
            $comment = $this->findTemplateBindComment($node->name);
        }

        if (
            $comment === null
            && ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall)
            && ! ($node->var instanceof Node\Expr\CallLike)
        ) {
            $comment = $this->findTemplateBindComment($node->var);
        } elseif ($comment === null && $node instanceof Node\Expr\StaticCall) {
            $comment = $this->findTemplateBindComment($node->class);
        }

        if ($comment !== null) {
            $this->markClaimed($comment);
            $node->setAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC, $comment->getText());
        }
    }

    private function attachNewVarDoc(
        Node\Expr\New_ $target,
        Doc $doc,
        bool $chainOnly,
        string $varName = '',
        bool $fromLocalAssign = false,
    ): bool {
        if ($target->getAttribute(AnnotationAttributes::NEW_VAR_DOC) !== null) {
            return false;
        }

        if ($this->findUnnamedVarDoc($target) !== null) {
            return false;
        }

        $this->markClaimed($doc);
        $target->setAttribute(AnnotationAttributes::NEW_VAR_DOC, $doc->getText());
        $target->setAttribute(AnnotationAttributes::NEW_VAR_NAME, $varName);
        $target->setAttribute(AnnotationAttributes::NEW_VAR_CHAIN_ONLY, $chainOnly);
        $target->setAttribute(AnnotationAttributes::NEW_VAR_FROM_LOCAL_ASSIGN, $fromLocalAssign);

        return true;
    }

    private function attachTemplateBindDoc(Node\Expr $expr, Comment $comment): void
    {
        $target = match (true) {
            $expr instanceof Node\Expr\Assign,
            $expr instanceof Node\Expr\AssignRef,
            $expr instanceof Node\Expr\AssignOp => $expr->expr,
            $expr instanceof Node\Expr\Yield_ && $expr->value !== null => $expr->value,
            default => $expr,
        };

        if (
            ! (
                $target instanceof Node\Expr\FuncCall
                || $target instanceof Node\Expr\MethodCall
                || $target instanceof Node\Expr\NullsafeMethodCall
                || $target instanceof Node\Expr\StaticCall
                || $target instanceof Node\Expr\New_
            )
            || $target->isFirstClassCallable()
        ) {
            return;
        }

        if (
            $target->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) !== null
            || $this->findTemplateBindComment($target) !== null
        ) {
            return;
        }

        $this->markClaimed($comment);
        $target->setAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC, $comment->getText());
    }

    private function hasExplicitNonDirectNewRhsAnnotation(Node\Expr $rhs, ?Comment $stmtBindComment): bool
    {
        if ($rhs instanceof Node\Expr\New_) {
            return false;
        }

        if (
            $this->templateBind
            && (
                $rhs instanceof Node\Expr\FuncCall
                || $rhs instanceof Node\Expr\MethodCall
                || $rhs instanceof Node\Expr\NullsafeMethodCall
                || $rhs instanceof Node\Expr\StaticCall
            )
            && ! $rhs->isFirstClassCallable()
        ) {
            if ($stmtBindComment !== null) {
                return true;
            }

            if ($this->findTemplateBindComment($rhs) !== null) {
                return true;
            }

            if (
                (
                    $rhs instanceof Node\Expr\MethodCall
                    || $rhs instanceof Node\Expr\NullsafeMethodCall
                    || $rhs instanceof Node\Expr\StaticCall
                )
                && $this->findTemplateBindComment($rhs->name) !== null
            ) {
                return true;
            }

            if (
                ($rhs instanceof Node\Expr\MethodCall || $rhs instanceof Node\Expr\NullsafeMethodCall)
                && ! ($rhs->var instanceof Node\Expr\CallLike)
                && $this->findTemplateBindComment($rhs->var) !== null
            ) {
                return true;
            }

            if ($rhs instanceof Node\Expr\StaticCall && $this->findTemplateBindComment($rhs->class) !== null) {
                return true;
            }
        }

        if ($this->annotatedNew) {
            $rootNew = $this->findChainedRootNew($rhs);
            if ($rootNew !== null && ($this->findUnnamedVarDoc($rootNew) !== null || $this->findUnnamedVarDoc($rhs) !== null)) {
                return true;
            }
        }

        return false;
    }

    private function findChainedRootNew(Node\Expr $expr): ?Node\Expr\New_
    {
        $current = $expr;
        $depth = 0;

        while (
            $current instanceof Node\Expr\MethodCall
            || $current instanceof Node\Expr\NullsafeMethodCall
            || $current instanceof Node\Expr\PropertyFetch
            || $current instanceof Node\Expr\NullsafePropertyFetch
            || $current instanceof Node\Expr\ArrayDimFetch
        ) {
            $current = $current->var;
            $depth++;
        }

        return ($depth > 0 && $current instanceof Node\Expr\New_) ? $current : null;
    }

    /**
     * @return array{doc: Doc, varName: string}|null
     */
    private function findVarDocForVariable(Node $node, string $targetVarName): ?array
    {
        $comments = $node->getComments();
        for ($i = \count($comments) - 1; $i >= 0; $i--) {
            $comment = $comments[$i];
            if (! ($comment instanceof Doc) || $this->isClaimed($comment)) {
                continue;
            }

            $text = $comment->getText();
            if (! str_contains($text, '@var') && ! str_contains($text, '@phpstan-var') && ! str_contains($text, '@psalm-var')) {
                continue;
            }

            if ($this->respectTypePhpIgnore && InlineVarExtractor::hasTypePhpIgnoreTag($text)) {
                return null;
            }

            $matchedVarName = InlineVarExtractor::matchVarTag($text, $targetVarName);
            if ($matchedVarName !== null) {
                return [
                    'doc' => $comment,
                    'varName' => $matchedVarName,
                ];
            }
        }

        return null;
    }

    private function findUnnamedVarDoc(Node $node): ?Doc
    {
        $comments = $node->getComments();
        for ($i = \count($comments) - 1; $i >= 0; $i--) {
            $comment = $comments[$i];
            if (! ($comment instanceof Doc) || $this->isClaimed($comment)) {
                continue;
            }

            $text = $comment->getText();
            if (! str_contains($text, '@var') && ! str_contains($text, '@phpstan-var') && ! str_contains($text, '@psalm-var')) {
                continue;
            }

            if ($this->respectTypePhpIgnore && InlineVarExtractor::hasTypePhpIgnoreTag($text)) {
                return null;
            }

            if (InlineVarExtractor::hasUnnamedVarTag($text)) {
                return $comment;
            }
        }

        return null;
    }

    private function findTemplateBindComment(Node $node): ?Comment
    {
        $comments = $node->getComments();
        for ($i = \count($comments) - 1; $i >= 0; $i--) {
            $comment = $comments[$i];
            if ($this->isClaimed($comment)) {
                continue;
            }

            $text = $comment->getText();
            if (str_starts_with($text, '/**') && str_contains($text, 'template-bind')) {
                if ($this->respectTypePhpIgnore && InlineVarExtractor::hasTypePhpIgnoreTag($text)) {
                    return null;
                }

                return $comment;
            }
        }

        return null;
    }

    private function hasIgnoreComment(Node $node): bool
    {
        foreach ($node->getComments() as $comment) {
            if (InlineVarExtractor::hasTypePhpIgnoreTag($comment->getText())) {
                return true;
            }
        }

        return false;
    }

    private function markTargetIgnored(Node\Expr $expr): void
    {
        $target = match (true) {
            $expr instanceof Node\Expr\Assign,
            $expr instanceof Node\Expr\AssignRef,
            $expr instanceof Node\Expr\AssignOp => $expr->expr,
            $expr instanceof Node\Expr\Yield_ && $expr->value !== null => $expr->value,
            default => $expr,
        };

        if ($target instanceof Node\Expr\CallLike) {
            $target->setAttribute(AnnotationAttributes::TYPEPHP_IGNORED, true);
        }
    }

    private function isClaimed(Comment $comment): bool
    {
        $pos = $comment->getStartFilePos();

        return $pos >= 0 && isset($this->claimedCommentPositions[$pos]);
    }

    private function markClaimed(Comment $comment): void
    {
        $pos = $comment->getStartFilePos();
        if ($pos >= 0) {
            $this->claimedCommentPositions[$pos] = true;
        }
    }
}
