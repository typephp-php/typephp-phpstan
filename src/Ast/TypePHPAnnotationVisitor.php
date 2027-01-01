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

    public function __construct(
        private readonly bool $annotatedNew = true,
        private readonly bool $templateBind = true,
        private readonly bool $respectTypePhpIgnore = false,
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

        return null;
    }

    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof Node\Stmt\Expression) {
            $this->handleExpressionStmt($node);

            return null;
        }

        if ($node instanceof Node\Stmt\Return_) {
            $this->handleReturnStmt($node);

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

        if (! $this->annotatedNew) {
            return;
        }

        $expr = $node->expr;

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
            // Non-variable assignment: `$this->box = new Box()`, `$arr[] = new Box()`, or `(new Box())->prop = 1`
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

        // Inline comment right before `$obj->method()` or `Foo::method()` inside expressions
        // attaches to `$node->var` or `$node->class` in PHP-Parser.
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
}
