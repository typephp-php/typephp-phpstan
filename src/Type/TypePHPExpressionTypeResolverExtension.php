<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Type;

use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\Type;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\AnnotatedNewResolver;
use TypePHP\PHPStan\Resolver\TemplateBindResolver;

/**
 * @internal
 */
final class TypePHPExpressionTypeResolverExtension implements ExpressionTypeResolverExtension
{
    /**
     * Re-entrancy guard keyed by spl_object_id($expr).
     *
     * @var array<int, true>
     */
    private array $resolving = [];

    public function __construct(
        private readonly AnnotatedNewResolver $annotatedNewResolver,
        private readonly TemplateBindResolver $templateBindResolver,
        private readonly bool $annotatedNew = true,
        private readonly bool $templateBind = true,
    ) {
    }

    public function getType(Expr $expr, Scope $scope): ?Type
    {
        if ($this->annotatedNew && $expr instanceof Expr\New_ && $expr->getAttribute(AnnotationAttributes::NEW_VAR_DOC) !== null) {
            $id = spl_object_id($expr);
            if (isset($this->resolving[$id])) {
                return null;
            }

            $this->resolving[$id] = true;

            try {
                $resolution = $this->annotatedNewResolver->resolve($expr, $scope);

                return $resolution?->specializedObjectType;
            } finally {
                unset($this->resolving[$id]);
            }
        }

        if (
            $this->templateBind
            && (
                $expr instanceof Expr\FuncCall
                || $expr instanceof Expr\MethodCall
                || $expr instanceof Expr\NullsafeMethodCall
                || $expr instanceof Expr\StaticCall
            )
            && $expr->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) !== null
        ) {
            $id = spl_object_id($expr);
            if (isset($this->resolving[$id])) {
                return null;
            }

            $this->resolving[$id] = true;

            try {
                $resolution = $this->templateBindResolver->resolve($expr, $scope);

                return $resolution?->specializedReturnType;
            } finally {
                unset($this->resolving[$id]);
            }
        }

        return null;
    }
}
