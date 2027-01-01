<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Ast;

use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use TypePHP\PHPStan\Parser\InlineVarExtractor;

final class TypePHPAnnotationVisitor extends NodeVisitorAbstract
{
    /**
     * Tracks start file positions of comments already claimed during traversal so nested
     * expressions cannot double-claim the same comment.
     *
     * @var array<int, true>
     */
    private array $claimedCommentPositions = [];

    /**
     * Lexical stack of active persistent `@var` contracts per frame:
     * varName => array{docText: string, declaredVarName: string}
     *
     * @var list<array<string, array{docText: string, declaredVarName: string}>>
     */
    private array $varScopeStack = [[]];

    /**
     * Tracks which scope frames are isolated boundaries (functions, methods, closures).
     *
     * @var list<bool>
     */
    private array $varIsolatedStack = [false];

    /**
     * @var list<bool>
     */
    private array $ifScopeStack = [];

    /**
     * @var list<bool>
     */
    private array $tryCatchScopeStack = [];

    private int $varDepth = 0;

    /**
     * Tracks variable names declared on an outer Stmt\Expression's Assign/AssignRef so the
     * initial assignment itself is left to PHPStan's native `@var` checks without duplication.
     *
     * @var array<int, array<string, true>>
     */
    private array $declaringAssignSkipMap = [];

    public function __construct(
        private readonly bool $annotatedNew = true,
        private readonly bool $templateBind = true,
        private readonly bool $respectTypePhpIgnore = false,
        private readonly bool $persistentVar = true,
    ) {
    }

    /**
     * @param array<Node> $nodes
     *
     * @return array<Node>|null
     */
    public function beforeTraverse(array $nodes): ?array
    {
        $this->claimedCommentPositions = [];
        $this->varScopeStack = [[]];
        $this->varIsolatedStack = [false];
        $this->ifScopeStack = [];
        $this->tryCatchScopeStack = [];
        $this->varDepth = 0;
        $this->declaringAssignSkipMap = [];

        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if ($this->persistentVar) {
            $this->enterPersistentVarScope($node);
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
            unset($this->declaringAssignSkipMap[spl_object_id($node->expr)]);
        }

        if ($node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_) {
            $this->popVarScope();
        } elseif ($node instanceof Node\Stmt\If_) {
            $wasActive = $this->ifScopeStack !== [] ? array_pop($this->ifScopeStack) : false;
            if ($wasActive) {
                $this->popVarScope();
            }
        } elseif ($node instanceof Node\Stmt\Catch_ || $node instanceof Node\Stmt\Finally_) {
            $this->popVarScope();
        } elseif ($node instanceof Node\Stmt\TryCatch) {
            $wasActive = $this->tryCatchScopeStack !== [] ? array_pop($this->tryCatchScopeStack) : false;
            if ($wasActive) {
                $this->popVarScope();
            }
        }

        if (
            $node instanceof Node\Stmt\Function_
            || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Expr\Closure
            || $this->isSoftScopeBoundary($node)
        ) {
            $this->popVarScope();
        }

        return null;
    }

    private function enterPersistentVarScope(Node $node): void
    {
        if ($node instanceof Node\Stmt\Function_ || $node instanceof Node\Stmt\ClassMethod) {
            $this->pushVarScope(isolated: true);

            return;
        }

        if ($node instanceof Node\Expr\Closure) {
            $captured = [];
            foreach ($node->uses as $use) {
                if (\is_string($use->var->name)) {
                    $existing = $this->getActiveVarContract($use->var->name);
                    if ($existing !== null) {
                        $captured[$use->var->name] = $existing;
                    }
                }
            }

            $this->pushVarScope(isolated: true, initialBindings: $captured);

            return;
        }

        if ($this->isSoftScopeBoundary($node)) {
            $this->pushVarScope(isolated: false);

            return;
        }

        if ($node instanceof Node\Stmt\If_) {
            $this->pushVarScope(isolated: false);
            $this->ifScopeStack[] = true;

            return;
        }

        if ($node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_) {
            if ($this->ifScopeStack !== [] && end($this->ifScopeStack)) {
                $this->popVarScope();
                array_pop($this->ifScopeStack);
                $this->ifScopeStack[] = false;
            }
            $this->pushVarScope(isolated: false);

            return;
        }

        if ($node instanceof Node\Stmt\TryCatch) {
            $this->pushVarScope(isolated: false);
            $this->tryCatchScopeStack[] = true;

            return;
        }

        if ($node instanceof Node\Stmt\Catch_ || $node instanceof Node\Stmt\Finally_) {
            if ($this->tryCatchScopeStack !== [] && end($this->tryCatchScopeStack)) {
                $this->popVarScope();
                array_pop($this->tryCatchScopeStack);
                $this->tryCatchScopeStack[] = false;
            }
            $this->pushVarScope(isolated: false);
        }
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
     * @param array<string, array{docText: string, declaredVarName: string}> $initialBindings
     */
    private function pushVarScope(bool $isolated, array $initialBindings = []): void
    {
        $this->varDepth++;
        $this->varScopeStack[] = $isolated ? $initialBindings : $this->varScopeStack[$this->varDepth - 1];
        $this->varIsolatedStack[] = $isolated;
    }

    private function popVarScope(): void
    {
        if ($this->varDepth > 0) {
            array_pop($this->varScopeStack);
            array_pop($this->varIsolatedStack);
            $this->varDepth--;
        }
    }

    /**
     * @return array{docText: string, declaredVarName: string}|null
     */
    private function getActiveVarContract(string $varName): ?array
    {
        for ($i = $this->varDepth; $i >= 0; $i--) {
            if (isset($this->varScopeStack[$i][$varName])) {
                return $this->varScopeStack[$i][$varName];
            }

            if ($this->varIsolatedStack[$i]) {
                break;
            }
        }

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
                $this->varScopeStack[$this->varDepth][$targetVar] = [
                    'docText' => $text,
                    'declaredVarName' => $declaredVar,
                ];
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
        /** @var list<string> $varsToUnregister */
        $varsToUnregister = [];

        foreach ($node->vars as $varExpr) {
            if ($varExpr instanceof Node\Expr\Variable) {
                if (\is_string($varExpr->name)) {
                    $varsToUnregister[] = $varExpr->name;
                }

                continue;
            }

            $rootVar = $this->extractMutationRootVariable($varExpr);
            if ($rootVar !== null) {
                $contract = $this->getActiveVarContract($rootVar);
                if ($contract !== null) {
                    $checks[$rootVar] = $contract;
                }
            }
        }

        if ($checks !== []) {
            $node->setAttribute(AnnotationAttributes::PERSISTENT_VAR_CHECKS, $checks);
        }

        foreach ($varsToUnregister as $varName) {
            unset($this->varScopeStack[$this->varDepth][$varName]);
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
        $skipVars = $this->declaringAssignSkipMap[spl_object_id($node)] ?? [];
        /** @var array<string, array{docText: string, declaredVarName: string}> $checks */
        $checks = [];

        if ($node instanceof Node\Expr\Assign && ($target instanceof Node\Expr\List_ || $target instanceof Node\Expr\Array_)) {
            foreach ($this->collectDestructuredVariableNames($target) as $varName) {
                if (isset($skipVars[$varName])) {
                    continue;
                }

                $contract = $this->getActiveVarContract($varName);
                if ($contract !== null) {
                    $checks[$varName] = $contract;
                }
            }
        } else {
            $rootVar = $this->extractMutationRootVariable($target);
            if ($rootVar !== null) {
                $isWholeReassign = $target instanceof Node\Expr\Variable;
                if (! ($isWholeReassign && isset($skipVars[$rootVar]))) {
                    $contract = $this->getActiveVarContract($rootVar);
                    if ($contract !== null) {
                        $checks[$rootVar] = $contract;
                    }
                }
            }
        }

        if ($checks !== []) {
            $node->setAttribute(AnnotationAttributes::PERSISTENT_VAR_CHECKS, $checks);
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
                $this->declaringAssignSkipMap[spl_object_id($expr)] = $registered;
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
                $this->attachNewVarDoc($expr->expr, $matched['doc'], chainOnly: false, varName: $matched['varName'], fromLocalAssign: true);

                return;
            }

            $rootNew = $this->findChainedRootNew($expr->expr);
            if ($rootNew !== null) {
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
