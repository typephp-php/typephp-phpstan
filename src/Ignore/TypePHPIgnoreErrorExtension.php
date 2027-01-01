<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Ignore;

use PhpParser\Node;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\AnnotatedNewResolver;
use TypePHP\PHPStan\Resolver\TemplateBindResolver;

final class TypePHPIgnoreErrorExtension implements IgnoreErrorExtension
{
    public function __construct(
        private readonly AnnotatedNewResolver $annotatedNewResolver,
        private readonly TemplateBindResolver $templateBindResolver,
        private readonly bool $annotatedNew = true,
        private readonly bool $templateBind = true,
        private readonly bool $allowReturnOnlyTemplates = true,
    ) {
    }

    public function shouldIgnore(Error $error, Node $node, Scope $scope): bool
    {
        $identifier = $error->getIdentifier();
        if ($identifier === null) {
            return false;
        }

        // 0. Allow return-only @template declarations (e.g. `Box::empty()`, `emptyList()`)
        //    since callers can bind them explicitly with @template-bind <...>.
        if (
            $this->templateBind
            && $this->allowReturnOnlyTemplates
            && ($identifier === 'method.templateTypeNotInParameter' || $identifier === 'function.templateTypeNotInParameter')
        ) {
            return true;
        }

        // 1. Suppress misplaced/unnamed @var errors on statements consumed by an inline generic `new`
        //    (e.g. `/** @var Box<int> */ $this->box = new Box();` or `/** @var Box<int> */ (new Box())->add(1);`).
        if ($this->annotatedNew && $node->getAttribute(AnnotationAttributes::CONSUMED_VAR_STMT) === true) {
            if (
                $identifier === 'varTag.noVariable'
                || $identifier === 'varTag.misplaced'
                || $identifier === 'generics.notSubtype'
                || $identifier === 'generics.lessTypes'
                || $identifier === 'generics.moreTypes'
                || $identifier === 'generics.notGeneric'
            ) {
                return true;
            }

            if (
                $node->getAttribute(AnnotationAttributes::CONSUMED_VAR_CHAIN_STMT) === true
                && ($identifier === 'varTag.type' || $identifier === 'varTag.nativeType')
            ) {
                return true;
            }
        }

        // 2. Suppress PHPStan's `argument.templateType` ("Unable to resolve the template type T...")
        //    when `T` was explicitly bound via `@template-bind` or inline `@var` on `new`.
        if ($identifier === 'argument.templateType') {
            $templateName = $this->extractUnresolvedTemplateName($error->getMessage());
            if ($templateName === null) {
                return false;
            }

            if (
                $this->templateBind
                && (
                    $node instanceof Node\Expr\FuncCall
                    || $node instanceof Node\Expr\MethodCall
                    || $node instanceof Node\Expr\NullsafeMethodCall
                    || $node instanceof Node\Expr\StaticCall
                )
                && $node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) !== null
            ) {
                $resolution = $this->templateBindResolver->resolve($node, $scope);

                return $resolution !== null && isset($resolution->explicitBoundTypes[$templateName]);
            }

            if (
                $this->annotatedNew
                && $node instanceof Node\Expr\New_
                && $node->getAttribute(AnnotationAttributes::NEW_VAR_DOC) !== null
            ) {
                $resolution = $this->annotatedNewResolver->resolve($node, $scope);

                return $resolution !== null
                    && $resolution->boundTemplateTypeMap !== null
                    && $resolution->boundTemplateTypeMap->hasType($templateName);
            }
        }

        return false;
    }

    private function extractUnresolvedTemplateName(string $message): ?string
    {
        if (preg_match('/Unable to resolve the template type ([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*) in call to /', $message, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }
}
