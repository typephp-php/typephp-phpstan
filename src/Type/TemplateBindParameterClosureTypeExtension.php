<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Type;

use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Type\FunctionParameterClosureTypeExtension;
use PHPStan\Type\MethodParameterClosureTypeExtension;
use PHPStan\Type\StaticMethodParameterClosureTypeExtension;
use PHPStan\Type\Type;
use TypePHP\PHPStan\Resolver\TemplateBindResolver;

/**
 * Narrows untyped closure / arrow-function parameter types using `@template-bind <...>`
 * (plus `*` wildcards inferred from non-closure arguments and locked omitted defaults).
 *
 * @internal
 */
final class TemplateBindParameterClosureTypeExtension implements
    FunctionParameterClosureTypeExtension,
    MethodParameterClosureTypeExtension,
    StaticMethodParameterClosureTypeExtension
{
    public function __construct(
        private readonly TemplateBindResolver $templateBindResolver,
    ) {
    }

    public function isFunctionSupported(FunctionReflection $functionReflection, ParameterReflection $parameter): bool
    {
        return ! $parameter->getType()->isCallable()->no()
            && $this->hasTemplates($functionReflection->getVariants());
    }

    public function getTypeFromFunctionCall(
        FunctionReflection $functionReflection,
        FuncCall $functionCall,
        ParameterReflection $parameter,
        Scope $scope,
    ): ?Type {
        return $this->templateBindResolver->resolveClosureParameterType(
            $functionCall,
            $parameter,
            $functionReflection->getVariants(),
            $scope,
        );
    }

    public function isMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        return ! $parameter->getType()->isCallable()->no()
            && $this->hasTemplates($methodReflection->getVariants());
    }

    public function getTypeFromMethodCall(
        MethodReflection $methodReflection,
        MethodCall $methodCall,
        ParameterReflection $parameter,
        Scope $scope,
    ): ?Type {
        return $this->templateBindResolver->resolveClosureParameterType(
            $methodCall,
            $parameter,
            $methodReflection->getVariants(),
            $scope,
        );
    }

    public function isStaticMethodSupported(MethodReflection $methodReflection, ParameterReflection $parameter): bool
    {
        if ($parameter->getType()->isCallable()->no()) {
            return false;
        }

        return $this->hasTemplates($methodReflection->getVariants())
            || $methodReflection->getDeclaringClass()->isGeneric();
    }

    public function getTypeFromStaticMethodCall(
        MethodReflection $methodReflection,
        StaticCall $methodCall,
        ParameterReflection $parameter,
        Scope $scope,
    ): ?Type {
        $declaringClass = $methodReflection->getDeclaringClass();

        return $this->templateBindResolver->resolveClosureParameterType(
            $methodCall,
            $parameter,
            $methodReflection->getVariants(),
            $scope,
            $declaringClass->isGeneric() ? $declaringClass->getTemplateTypeMap() : null,
        );
    }

    /**
     * @param list<ParametersAcceptor> $variants
     */
    private function hasTemplates(array $variants): bool
    {
        foreach ($variants as $variant) {
            if ($variant->getTemplateTypeMap()->count() > 0) {
                return true;
            }
        }

        return false;
    }
}
