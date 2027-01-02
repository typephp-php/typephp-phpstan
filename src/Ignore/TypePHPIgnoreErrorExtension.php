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

/**
 * @internal
 */
final class TypePHPIgnoreErrorExtension implements IgnoreErrorExtension
{
    private const UNRESOLVED_TEMPLATE_PREFIX = 'Unable to resolve the template type ';

    private const UNRESOLVED_TEMPLATE_SUFFIX = ' in call to ';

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

        if (
            $this->templateBind
            && $this->allowReturnOnlyTemplates
            && ($identifier === 'method.templateTypeNotInParameter' || $identifier === 'function.templateTypeNotInParameter')
        ) {
            return true;
        }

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
        $len = \strlen($message);
        $prefixLen = \strlen(self::UNRESOLVED_TEMPLATE_PREFIX);
        $suffixLen = \strlen(self::UNRESOLVED_TEMPLATE_SUFFIX);
        $searchOffset = 0;

        while (($prefixPos = strpos($message, self::UNRESOLVED_TEMPLATE_PREFIX, $searchOffset)) !== false) {
            $nameStart = $prefixPos + $prefixLen;
            if ($nameStart < $len && self::isIdentifierStartByte(\ord($message[$nameStart]))) {
                $cursor = $nameStart + 1;
                while ($cursor < $len && self::isIdentifierPartByte(\ord($message[$cursor]))) {
                    $cursor++;
                }

                if ($cursor + $suffixLen <= $len && substr_compare($message, self::UNRESOLVED_TEMPLATE_SUFFIX, $cursor, $suffixLen) === 0) {
                    return substr($message, $nameStart, $cursor - $nameStart);
                }
            }

            $searchOffset = $nameStart;
        }

        return null;
    }

    private static function isIdentifierStartByte(int $byte): bool
    {
        return ($byte >= 0x41 && $byte <= 0x5A)
            || ($byte >= 0x61 && $byte <= 0x7A)
            || $byte === 0x5F
            || $byte >= 0x80;
    }

    private static function isIdentifierPartByte(int $byte): bool
    {
        return self::isIdentifierStartByte($byte)
            || ($byte >= 0x30 && $byte <= 0x39);
    }
}
