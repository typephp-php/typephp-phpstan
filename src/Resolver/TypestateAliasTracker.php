<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Resolver;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use TypePHP\PHPStan\Rule\PersistentVarRule;

/**
 * Per-file tracker for `@phpstan-self-out` typestate transitions across aliased local variables.
 *
 * @internal
 */
final class TypestateAliasTracker
{
    private ?string $currentFile = null;

    /**
     * @var array<int, array<int, Type>>
     */
    private array $states = [];

    /**
     * @var array<int, array<int, true>>
     */
    private array $uncertain = [];

    /**
     * @var array<int, array<int, Type>>
     */
    private array $snapshots = [];

    /**
     * @var array<int, list<array{propName: string, classNames: list<string>}>>
     */
    private array $allowedPropertyAssignsByLine = [];

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
    ) {
    }

    public function resetIfNewFile(string $file): void
    {
        if ($this->currentFile === $file) {
            return;
        }

        $this->currentFile = $file;
        $this->states = [];
        $this->uncertain = [];
        $this->snapshots = [];
        $this->allowedPropertyAssignsByLine = [];
    }

    /**
     * @param non-empty-list<int> $framePath
     */
    public function recordTransition(string $file, int $instanceId, array $framePath, Type $selfOutType): void
    {
        $this->resetIfNewFile($file);
        $depth = \count($framePath);
        $currentFrameId = $framePath[$depth - 1];

        $this->states[$instanceId][$currentFrameId] = $selfOutType;
        unset($this->uncertain[$instanceId][$currentFrameId]);

        for ($i = 0; $i < $depth - 1; $i++) {
            $ancestorFrameId = $framePath[$i];
            $this->uncertain[$instanceId][$ancestorFrameId] = true;
            unset($this->states[$instanceId][$ancestorFrameId]);
        }
    }

    /**
     * @param non-empty-list<int> $framePath
     */
    public function markUncertain(string $file, int $instanceId, array $framePath): void
    {
        $this->resetIfNewFile($file);
        foreach ($framePath as $frameId) {
            $this->uncertain[$instanceId][$frameId] = true;
            unset($this->states[$instanceId][$frameId]);
        }
    }

    public function snapshotBeforeUse(string $file, int $seq, int $instanceId, Type $type): void
    {
        $this->resetIfNewFile($file);
        $this->snapshots[$seq][$instanceId] = $type;
    }

    /**
     * @param non-empty-list<int> $framePath
     */
    public function getCurrentType(string $file, int $instanceId, array $framePath): ?Type
    {
        $this->resetIfNewFile($file);

        for ($i = \count($framePath) - 1; $i >= 0; $i--) {
            $frameId = $framePath[$i];

            if (isset($this->states[$instanceId][$frameId])) {
                return $this->states[$instanceId][$frameId];
            }

            if (isset($this->uncertain[$instanceId][$frameId])) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param list<string> $classNames
     */
    public function allowPropertyAssign(string $file, int $line, string $propName, array $classNames): void
    {
        $this->resetIfNewFile($file);
        $this->allowedPropertyAssignsByLine[$line][] = [
            'propName' => $propName,
            'classNames' => $classNames,
        ];
    }

    public function isPropertyAssignAllowed(string $file, int $line, string $errorMessage): bool
    {
        $this->resetIfNewFile($file);
        $entries = $this->allowedPropertyAssignsByLine[$line] ?? [];
        if ($entries === []) {
            return false;
        }

        foreach ($entries as $entry) {
            foreach ($entry['classNames'] as $className) {
                $needle = $className . '::$' . $entry['propName'] . ' (';
                if (
                    str_starts_with($errorMessage, 'Property ' . $needle)
                    || str_starts_with($errorMessage, 'Static property ' . $needle)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param non-empty-list<int> $framePath
     */
    public function getEffectiveType(string $file, int $seq, int $instanceId, array $framePath): ?Type
    {
        $this->resetIfNewFile($file);

        if (isset($this->snapshots[$seq][$instanceId])) {
            return $this->snapshots[$seq][$instanceId];
        }

        return $this->getCurrentType($file, $instanceId, $framePath);
    }

    public function resolveCallVariant(
        Node\Expr\FuncCall|Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall|Node\Expr\New_ $node,
        Scope $scope,
    ): ?ParametersAcceptor {
        $rawArgs = $node->getArgs();

        if ($node instanceof Node\Expr\New_) {
            if (! ($node->class instanceof Node\Name)) {
                return null;
            }

            $className = $scope->resolveName($node->class);
            if (! $this->reflectionProvider->hasClass($className)) {
                return null;
            }

            $classReflection = $this->reflectionProvider->getClass($className);
            if (! $classReflection->hasConstructor()) {
                return null;
            }

            $variants = $classReflection->getConstructor()->getVariants();

            return $variants === [] ? null : ParametersAcceptorSelector::selectFromArgs($scope, $rawArgs, $variants);
        }

        if ($node instanceof Node\Expr\FuncCall) {
            if ($node->name instanceof Node\Name) {
                if (! $this->reflectionProvider->hasFunction($node->name, $scope)) {
                    return null;
                }

                $variants = $this->reflectionProvider->getFunction($node->name, $scope)->getVariants();

                return $variants === [] ? null : ParametersAcceptorSelector::selectFromArgs($scope, $rawArgs, $variants);
            }

            $callableType = $scope->getType($node->name);
            if (! $callableType->isCallable()->yes()) {
                return null;
            }

            $variants = $callableType->getCallableParametersAcceptors($scope);

            return $variants === [] ? null : ParametersAcceptorSelector::selectFromArgs($scope, $rawArgs, $variants);
        }

        if (! ($node->name instanceof Node\Identifier)) {
            return null;
        }

        $methodName = $node->name->toString();

        if ($node instanceof Node\Expr\StaticCall) {
            $classType = $node->class instanceof Node\Name
                ? $scope->resolveTypeByName($node->class)
                : $scope->getType($node->class);
            $method = $scope->getMethodReflection($classType, $methodName);
        } else {
            $receiverType = $scope->getType($node->var);
            $targetType = $node instanceof Node\Expr\NullsafeMethodCall
                ? TypeCombinator::removeNull($receiverType)
                : $receiverType;
            $method = $scope->getMethodReflection($targetType, $methodName);
        }

        if ($method === null) {
            return null;
        }

        $variants = $method->getVariants();

        return $variants === [] ? null : ParametersAcceptorSelector::selectFromArgs($scope, $rawArgs, $variants);
    }

    public function resolveReturnType(Scope $scope): ?Type
    {
        if ($scope->isInAnonymousFunction()) {
            return $scope->getAnonymousFunctionReturnType();
        }

        $function = $scope->getFunction();
        if ($function === null) {
            return null;
        }

        $variants = $function->getVariants();
        if ($variants === []) {
            return null;
        }

        if (\count($variants) === 1) {
            return $variants[0]->getReturnType();
        }

        return ParametersAcceptorSelector::combineAcceptors($variants)->getReturnType();
    }

    public function resolvePropertyType(Node\Expr\Assign $assign, Scope $scope): ?Type
    {
        $info = $this->resolvePropertyInfo($assign, $scope);

        return $info !== null ? $info['type'] : null;
    }

    /**
     * @return array{type: Type, propName: string, classNames: list<string>}|null
     */
    public function resolvePropertyInfo(Node\Expr\Assign $assign, Scope $scope): ?array
    {
        if ($assign->var instanceof Node\Expr\PropertyFetch || $assign->var instanceof Node\Expr\StaticPropertyFetch) {
            return $this->resolvePropertyFetchInfo($assign->var, $scope);
        }

        return null;
    }

    /**
     * @return array{type: Type, propName: string, classNames: list<string>}|null
     */
    public function resolvePropertyFetchInfo(
        Node\Expr\PropertyFetch|Node\Expr\StaticPropertyFetch $propertyFetch,
        Scope $scope,
    ): ?array {
        if ($propertyFetch instanceof Node\Expr\PropertyFetch && $propertyFetch->name instanceof Node\Identifier) {
            $propName = $propertyFetch->name->toString();
            $ownerType = $scope->getType($propertyFetch->var);
            if (! $ownerType->hasInstanceProperty($propName)->yes()) {
                return null;
            }

            $property = $ownerType->getInstanceProperty($propName, $scope);
            $classNames = $ownerType->getObjectClassNames();
            $declaringClass = $property->getDeclaringClass()->getDisplayName();
            if (! \in_array($declaringClass, $classNames, true)) {
                $classNames[] = $declaringClass;
            }

            return [
                'type' => PersistentVarRule::extractPropertyType($property),
                'propName' => $propName,
                'classNames' => $classNames,
            ];
        }

        if (
            $propertyFetch instanceof Node\Expr\StaticPropertyFetch
            && $propertyFetch->name instanceof Node\VarLikeIdentifier
            && $propertyFetch->class instanceof Node\Name
        ) {
            $propName = $propertyFetch->name->toString();
            $ownerType = $scope->resolveTypeByName($propertyFetch->class);
            if (! $ownerType->hasStaticProperty($propName)->yes()) {
                return null;
            }

            $property = $ownerType->getStaticProperty($propName, $scope);
            $classNames = $ownerType->getObjectClassNames();
            $declaringClass = $property->getDeclaringClass()->getDisplayName();
            if (! \in_array($declaringClass, $classNames, true)) {
                $classNames[] = $declaringClass;
            }

            return [
                'type' => PersistentVarRule::extractPropertyType($property),
                'propName' => $propName,
                'classNames' => $classNames,
            ];
        }

        return null;
    }
}
