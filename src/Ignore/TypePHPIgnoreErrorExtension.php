<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Ignore;

use PhpParser\Node;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Error;
use PHPStan\Analyser\IgnoreErrorExtension;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\RuleLevelHelper;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\AnnotatedNewResolver;
use TypePHP\PHPStan\Resolver\TemplateBindResolver;
use TypePHP\PHPStan\Resolver\TypestateAliasTracker;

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
        private readonly TypestateAliasTracker $typestateAliasTracker,
        private readonly RuleLevelHelper $ruleLevelHelper,
        private readonly bool $annotatedNew = true,
        private readonly bool $templateBind = true,
        private readonly bool $allowReturnOnlyTemplates = true,
        private readonly bool $typestateAliasing = true,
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

        if ($this->typestateAliasing && $this->shouldIgnoreTypestateAliasError($identifier, $error->getMessage(), $node, $scope)) {
            return true;
        }

        return false;
    }

    private function shouldIgnoreTypestateAliasError(string $identifier, string $message, Node $node, Scope $scope): bool
    {
        $file = $scope->getFile();
        $strict = $scope->isDeclareStrictTypes();

        if ($identifier === 'return.type' && $node instanceof Node\Stmt\Return_) {
            /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}|null $descriptor */
            $descriptor = $node->getAttribute(AnnotationAttributes::TYPESTATE_RETURN);
            if (! \is_array($descriptor)) {
                return false;
            }

            $trackedType = $this->typestateAliasTracker->getEffectiveType($file, $descriptor['seq'], $descriptor['instanceId'], $descriptor['framePath']);
            $expectedType = $this->typestateAliasTracker->resolveReturnType($scope);

            return $trackedType !== null
                && $expectedType !== null
                && $this->ruleLevelHelper->accepts($expectedType, $trackedType, $strict)->result;
        }

        if ($identifier === 'assign.propertyType') {
            if ($node instanceof Node\Expr\Assign) {
                /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}|null $descriptor */
                $descriptor = $node->getAttribute(AnnotationAttributes::TYPESTATE_PROPERTY_ASSIGN);
                if (! \is_array($descriptor)) {
                    return false;
                }

                $trackedType = $this->typestateAliasTracker->getEffectiveType($file, $descriptor['seq'], $descriptor['instanceId'], $descriptor['framePath']);
                $expectedType = $this->typestateAliasTracker->resolvePropertyType($node, $scope);

                return $trackedType !== null
                    && $expectedType !== null
                    && $this->ruleLevelHelper->accepts($expectedType, $trackedType, $strict)->result;
            }

            return $this->typestateAliasTracker->isPropertyAssignAllowed($file, $node->getStartLine(), $message);
        }

        if (
            $identifier === 'argument.type'
            && (
                $node instanceof Node\Expr\FuncCall
                || $node instanceof Node\Expr\MethodCall
                || $node instanceof Node\Expr\NullsafeMethodCall
                || $node instanceof Node\Expr\StaticCall
                || $node instanceof Node\Expr\New_
            )
            && ! $node->isFirstClassCallable()
        ) {
            /** @var array<int, array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}>|null $trackedArgs */
            $trackedArgs = $node->getAttribute(AnnotationAttributes::TYPESTATE_CALL_ARGS);
            if (! \is_array($trackedArgs) || $trackedArgs === []) {
                return false;
            }

            $paramIndex = $this->extractArgumentParameterIndex($message);
            if ($paramIndex === null) {
                return false;
            }

            $variant = $this->typestateAliasTracker->resolveCallVariant($node, $scope);
            if ($variant === null) {
                return false;
            }

            $rawArgs = $node->getArgs();
            $reorderedArgs = ArgumentsNormalizer::reorderArgs($variant, $rawArgs);
            if ($reorderedArgs === null || ! isset($reorderedArgs[$paramIndex])) {
                return false;
            }

            $targetArg = $reorderedArgs[$paramIndex];
            $origIndex = null;
            foreach ($rawArgs as $idx => $rawArg) {
                if ($rawArg === $targetArg) {
                    $origIndex = $idx;

                    break;
                }
            }

            if ($origIndex === null || ! isset($trackedArgs[$origIndex])) {
                return false;
            }

            $parameters = $variant->getParameters();
            $paramCount = \count($parameters);
            if ($paramCount === 0) {
                return false;
            }

            $lastParameter = $parameters[$paramCount - 1];
            $param = $parameters[$paramIndex] ?? ($lastParameter->isVariadic() ? $lastParameter : null);
            if ($param === null) {
                return false;
            }

            $descriptor = $trackedArgs[$origIndex];
            $trackedType = $this->typestateAliasTracker->getEffectiveType($file, $descriptor['seq'], $descriptor['instanceId'], $descriptor['framePath']);

            return $trackedType !== null
                && $this->ruleLevelHelper->accepts($param->getType(), $trackedType, $strict)->result;
        }

        return false;
    }

    private function extractArgumentParameterIndex(string $message): ?int
    {
        $prefix = 'Parameter #';
        if (! str_starts_with($message, $prefix)) {
            return null;
        }

        $len = \strlen($message);
        $i = \strlen($prefix);
        if ($i >= $len || \ord($message[$i]) < 0x30 || \ord($message[$i]) > 0x39) {
            return null;
        }

        $num = 0;
        while ($i < $len) {
            $byte = \ord($message[$i]);
            if ($byte < 0x30 || $byte > 0x39) {
                break;
            }
            $num = ($num * 10) + ($byte - 0x30);
            $i++;
        }

        if ($i >= $len || $message[$i] !== ' ' || $num < 1) {
            return null;
        }

        return $num - 1;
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
