<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\TemplateTypeSubstitutor;

/**
 * Enforces TypePHP's lazy `\WeakMap` class-template locking on unannotated local
 * generic instantiations (`$box = new Box(); $box->add(100); $box->add('bad');`),
 * object-handle aliases (`$alias = $box`), and fluent chained instantiations
 * (`(new Box())->add(100)->add('bad')`).
 *
 * @internal
 *
 * @implements Rule<Node>
 */
final class StrictInstanceTemplateRule implements Rule
{
    private ?string $currentFile = null;

    /**
     * @var array<int, array<int, array<string, Type>>>
     */
    private array $locks = [];

    /**
     * @var array<int, int>
     */
    private array $lastSeq = [];

    /**
     * @var array<int, array<int, true>>
     */
    private array $escapedUnlocked = [];

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly RuleLevelHelper $ruleLevelHelper,
    ) {
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $escape = $node->getAttribute(AnnotationAttributes::INSTANCE_TEMPLATE_ESCAPE);
        if (\is_array($escape)) {
            $this->resetIfNewFile($scope->getFile());
            /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int} $escape */
            $this->handleEscape($escape);

            if (! ($node instanceof Node\Expr\MethodCall)) {
                return [];
            }
        }

        if (! ($node instanceof Node\Expr\MethodCall) || $node->isFirstClassCallable()) {
            return [];
        }

        $callDescriptor = $node->getAttribute(AnnotationAttributes::INSTANCE_TEMPLATE_CALL);
        if (\is_array($callDescriptor)) {
            $this->resetIfNewFile($scope->getFile());
            /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string, skipBounded: bool} $callDescriptor */
            if ($callDescriptor['seq'] <= ($this->lastSeq[$callDescriptor['instanceId']] ?? 0)) {
                return [];
            }

            $this->lastSeq[$callDescriptor['instanceId']] = $callDescriptor['seq'];

            if (
                $node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) !== null
                || $node->getAttribute(AnnotationAttributes::TYPEPHP_IGNORED) === true
            ) {
                return [];
            }

            $receiverType = $scope->getType($node->var);

            return $this->processMethodCall(
                $node,
                $receiverType,
                $callDescriptor['instanceId'],
                $callDescriptor['framePath'],
                $callDescriptor['varName'],
                $callDescriptor['skipBounded'],
                $scope,
            );
        }

        $fluentDescriptor = $node->getAttribute(AnnotationAttributes::INSTANCE_TEMPLATE_FLUENT_CHAIN);
        if (\is_array($fluentDescriptor)) {
            $this->resetIfNewFile($scope->getFile());
            /** @var array{instanceId: int, framePath: non-empty-list<int>, seq: int, skipBounded: bool} $fluentDescriptor */
            if ($fluentDescriptor['seq'] <= ($this->lastSeq[$fluentDescriptor['instanceId']] ?? 0)) {
                return [];
            }

            $this->lastSeq[$fluentDescriptor['instanceId']] = $fluentDescriptor['seq'];

            return $this->processFluentChain(
                $node,
                $fluentDescriptor['instanceId'],
                $fluentDescriptor['framePath'],
                $fluentDescriptor['skipBounded'],
                $scope,
            );
        }

        return [];
    }

    private function resetIfNewFile(string $file): void
    {
        if ($this->currentFile === $file) {
            return;
        }

        $this->currentFile = $file;
        $this->locks = [];
        $this->lastSeq = [];
        $this->escapedUnlocked = [];
    }

    /**
     * @param array{instanceId: int, framePath: non-empty-list<int>, seq: int} $escape
     */
    private function handleEscape(array $escape): void
    {
        $instanceId = $escape['instanceId'];
        $frameId = $escape['framePath'][\count($escape['framePath']) - 1];
        $this->escapedUnlocked[$instanceId][$frameId] = true;
    }

    /**
     * @param non-empty-list<int> $framePath
     *
     * @return list<IdentifierRuleError>
     */
    private function processFluentChain(
        Node\Expr\MethodCall $outermost,
        int $instanceId,
        array $framePath,
        bool $skipBounded,
        Scope $scope,
    ): array {
        /** @var list<Node\Expr\MethodCall> $chain */
        $chain = [];
        $cursor = $outermost;

        while ($cursor instanceof Node\Expr\MethodCall) {
            $chain[] = $cursor;
            $cursor = $cursor->var;
        }

        if (! ($cursor instanceof Node\Expr\New_) || ! ($cursor->class instanceof Node\Name)) {
            return [];
        }

        if (
            $cursor->getAttribute(AnnotationAttributes::NEW_VAR_DOC) !== null
            || $cursor->getAttribute(AnnotationAttributes::TYPEPHP_IGNORED) === true
        ) {
            return [];
        }

        $chain = array_reverse($chain);
        $currentReceiverType = $scope->getType($cursor);
        $errors = [];

        foreach ($chain as $call) {
            if ($call->isFirstClassCallable()) {
                break;
            }

            if (
                $call->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) === null
                && $call->getAttribute(AnnotationAttributes::TYPEPHP_IGNORED) !== true
            ) {
                foreach ($this->processMethodCall($call, $currentReceiverType, $instanceId, $framePath, null, $skipBounded, $scope) as $err) {
                    $errors[] = $err;
                }
            }

            $nextType = $this->resolveFluentReturnType($call, $currentReceiverType, $scope);
            if ($nextType === null) {
                break;
            }

            $currentReceiverType = $nextType;
        }

        return $errors;
    }

    private function resolveFluentReturnType(
        Node\Expr\MethodCall $call,
        Type $receiverType,
        Scope $scope,
    ): ?Type {
        if (! ($call->name instanceof Node\Identifier)) {
            return null;
        }

        $refs = $receiverType->getObjectClassReflections();
        if (\count($refs) !== 1 || $refs[0]->isBuiltin() || ! $refs[0]->isGeneric()) {
            return null;
        }

        $classReflection = $refs[0];
        $rawClass = $this->reflectionProvider->getClass($classReflection->getName());
        $methodName = $call->name->toString();
        if (! $rawClass->hasMethod($methodName)) {
            return null;
        }

        $method = $rawClass->getMethod($methodName, $scope);
        $variants = $method->getVariants();
        if ($variants === []) {
            return null;
        }

        $variant = $this->pickOriginalVariant($variants, $call->getArgs());
        $returnType = $variant->getReturnType();

        if ($this->referencesAnyTemplateInMap($returnType, $variant->getTemplateTypeMap())) {
            return null;
        }

        if ($returnType instanceof StaticType) {
            return $receiverType;
        }

        if ($returnType->getObjectClassNames() === [$classReflection->getName()]) {
            return $receiverType;
        }

        return null;
    }

    /**
     * @param non-empty-list<int> $framePath
     *
     * @return list<IdentifierRuleError>
     */
    private function processMethodCall(
        Node\Expr\MethodCall $node,
        Type $receiverType,
        int $instanceId,
        array $framePath,
        ?string $varName,
        bool $skipBounded,
        Scope $scope,
    ): array {
        if (! ($node->name instanceof Node\Identifier)) {
            return [];
        }

        $rawArgs = $node->getArgs();
        if ($rawArgs === []) {
            return [];
        }

        $refs = $receiverType->getObjectClassReflections();
        if (\count($refs) !== 1) {
            return [];
        }

        $specializedRef = $refs[0];
        if ($specializedRef->isBuiltin() || ! $specializedRef->isGeneric()) {
            return [];
        }

        $className = $specializedRef->getName();
        $rawClass = $this->reflectionProvider->getClass($className);
        $methodName = $node->name->toString();
        if (! $rawClass->hasMethod($methodName)) {
            return [];
        }

        $method = $rawClass->getMethod($methodName, $scope);
        $variants = $method->getVariants();
        if ($variants === []) {
            return [];
        }

        $variant = $this->pickOriginalVariant($variants, $rawArgs);
        $methodTemplateMap = $variant->getTemplateTypeMap();
        $classTemplateMap = $rawClass->getTemplateTypeMap();
        $activeMap = $specializedRef->getActiveTemplateTypeMap();

        /** @var array<string, TemplateType> $trackableTemplates */
        $trackableTemplates = [];
        foreach ($classTemplateMap->getTypes() as $tName => $tType) {
            if (! ($tType instanceof TemplateType) || $methodTemplateMap->hasType($tName)) {
                continue;
            }

            $activeType = $activeMap->getType($tName);
            $isDefaultBound = $activeType !== null && ! $skipBounded && $activeType->equals($tType->getBound());
            if ($activeType !== null && ! $this->isUnspecializedType($activeType) && ! $isDefaultBound) {
                continue;
            }

            $trackableTemplates[$tName] = $tType;
        }

        if ($trackableTemplates === []) {
            return [];
        }

        $reorderedArgs = ArgumentsNormalizer::reorderArgs($variant, $rawArgs);
        if ($reorderedArgs === null) {
            return [];
        }

        $parameters = $variant->getParameters();
        $paramCount = \count($parameters);
        if ($paramCount === 0) {
            return [];
        }

        $lastParameter = $parameters[$paramCount - 1];
        $currentFrameId = $framePath[\count($framePath) - 1];
        $isEscaped = $this->isFramePathEscaped($instanceId, $framePath);
        $fallbackLine = $node->getStartLine();
        $shortClass = $rawClass->getDisplayName(false);
        $calleeLabel = \sprintf('method %s::%s()', $rawClass->getDisplayName(), $method->getName());
        $errors = [];

        foreach ($reorderedArgs as $index => $arg) {
            $param = $parameters[$index] ?? ($lastParameter->isVariadic() ? $lastParameter : null);
            if ($param === null) {
                continue;
            }

            $paramType = $param->getType();
            if (! $this->referencesAnyTemplate($paramType, $trackableTemplates, $classTemplateMap)) {
                continue;
            }

            $argLine = $arg->getStartLine() > 0 ? $arg->getStartLine() : $fallbackLine;
            $paramLabel = $param->getName() !== ''
                ? \sprintf('#%d $%s', $index + 1, $param->getName())
                : \sprintf('#%d', $index + 1);

            $descriptor = $this->extractDirectTemplateDescriptor($paramType, $trackableTemplates, $classTemplateMap);
            if ($descriptor !== null) {
                $tName = $descriptor['name'];
                $itemTypes = $this->extractArgumentItemTypes($arg, $param->isVariadic(), $scope);

                foreach ($itemTypes as $itemType) {
                    if ($this->isUnspecializedType($itemType)) {
                        continue;
                    }

                    if ($descriptor['nullable'] && $itemType->isNull()->yes()) {
                        continue;
                    }

                    $lockedType = $this->findLockedType($instanceId, $framePath, $tName);
                    if ($lockedType === null) {
                        if ($isEscaped) {
                            continue;
                        }

                        $inferred = $descriptor['kind'] === 'class-string'
                            ? $itemType->getClassStringObjectType()
                            : StrictTemplateInferenceRule::generalizeBareValueType(
                                $descriptor['nullable'] ? TypeCombinator::removeNull($itemType) : $itemType,
                            );

                        if ($this->isUnspecializedType($inferred)) {
                            continue;
                        }

                        $bound = TemplateTypeSubstitutor::resolveToBounds($trackableTemplates[$tName]->getBound(), $classTemplateMap);
                        if (! $bound->isSuperTypeOf($inferred)->yes()) {
                            continue;
                        }

                        $this->locks[$instanceId][$currentFrameId][$tName] = $inferred;

                        continue;
                    }

                    $expectedType = $descriptor['kind'] === 'class-string'
                        ? new GenericClassStringType($lockedType)
                        : $lockedType;

                    if ($descriptor['nullable']) {
                        $expectedType = TypeCombinator::addNull($expectedType);
                    }

                    $accepts = $this->ruleLevelHelper->accepts($expectedType, $itemType, $scope->isDeclareStrictTypes());
                    if (! $accepts->result) {
                        $verbosity = VerbosityLevel::getRecommendedLevelByType($expectedType, $itemType);
                        $secondValueType = $descriptor['kind'] === 'class-string'
                            ? $itemType->getClassStringObjectType()
                            : ($descriptor['nullable'] ? TypeCombinator::removeNull($itemType) : $itemType);
                        $widened = TypeCombinator::union(
                            $lockedType,
                            StrictTemplateInferenceRule::generalizeBareValueType($secondValueType),
                        )->describe(VerbosityLevel::typeOnly());

                        $errors[] = RuleErrorBuilder::message(\sprintf(
                            'Parameter %s of %s expects %s (locked for template %s on this instance), %s given.',
                            $paramLabel,
                            $calleeLabel,
                            $expectedType->describe($verbosity),
                            $tName,
                            $itemType->describe($verbosity),
                        ))
                            ->line($argLine)
                            ->identifier('typephp.instanceTemplate.argument')
                            ->tip($this->buildTip($shortClass, $classTemplateMap, $tName, $widened, $varName))
                            ->build()
                        ;
                    }
                }

                continue;
            }

            $rawArgType = $scope->getType($arg->value);
            if ($arg->unpack) {
                if (! $param->isVariadic() || ! $rawArgType->isIterable()->yes()) {
                    continue;
                }
                $argType = $rawArgType->getIterableValueType();
            } else {
                $argType = $rawArgType;
            }

            if ($argType->isArray()->yes() && $argType->isIterableAtLeastOnce()->no()) {
                continue;
            }

            /** @var array<string, Type> $lockedForCall */
            $lockedForCall = [];
            foreach ($trackableTemplates as $tName => $_) {
                $existing = $this->findLockedType($instanceId, $framePath, $tName);
                if ($existing !== null) {
                    $lockedForCall[$tName] = $existing;
                }
            }

            if ($lockedForCall !== []) {
                $specializedParamType = TypeUtils::resolveLateResolvableTypes(
                    TemplateTypeSubstitutor::substitute($paramType, new TemplateTypeMap($lockedForCall), $classTemplateMap),
                );
                $accepts = $this->ruleLevelHelper->accepts($specializedParamType, $argType, $scope->isDeclareStrictTypes());
                if (! $accepts->result) {
                    $verbosity = VerbosityLevel::getRecommendedLevelByType($specializedParamType, $argType);
                    $errors[] = RuleErrorBuilder::message(\sprintf(
                        'Parameter %s of %s expects %s (locked from earlier call on this instance), %s given.',
                        $paramLabel,
                        $calleeLabel,
                        $specializedParamType->describe($verbosity),
                        $argType->describe($verbosity),
                    ))
                        ->line($argLine)
                        ->identifier('typephp.instanceTemplate.argument')
                        ->build()
                    ;
                }
            }

            if ($isEscaped) {
                continue;
            }

            $inferred = $paramType->inferTemplateTypes($argType);
            foreach ($inferred->getTypes() as $tName => $inferredType) {
                if (! isset($trackableTemplates[$tName]) || $this->findLockedType($instanceId, $framePath, $tName) !== null) {
                    continue;
                }

                if ($this->isUnspecializedType($inferredType)) {
                    continue;
                }

                $generalized = StrictTemplateInferenceRule::stripExactClassFlavor(
                    $inferredType->generalize(GeneralizePrecision::lessSpecific()),
                );
                if ($this->isUnspecializedType($generalized)) {
                    continue;
                }

                $bound = TemplateTypeSubstitutor::resolveToBounds($trackableTemplates[$tName]->getBound(), $classTemplateMap);
                if (! $bound->isSuperTypeOf($generalized)->yes()) {
                    continue;
                }

                $this->locks[$instanceId][$currentFrameId][$tName] = $generalized;
            }
        }

        return $errors;
    }

    /**
     * @param non-empty-list<int> $framePath
     */
    private function findLockedType(int $instanceId, array $framePath, string $templateName): ?Type
    {
        foreach ($framePath as $frameId) {
            if (isset($this->locks[$instanceId][$frameId][$templateName])) {
                return $this->locks[$instanceId][$frameId][$templateName];
            }
        }

        return null;
    }

    /**
     * @param non-empty-list<int> $framePath
     */
    private function isFramePathEscaped(int $instanceId, array $framePath): bool
    {
        foreach ($framePath as $frameId) {
            if (isset($this->escapedUnlocked[$instanceId][$frameId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, TemplateType> $trackableTemplates
     *
     * @return array{kind: 'bare'|'class-string', name: string, nullable: bool}|null
     */
    private function extractDirectTemplateDescriptor(
        Type $paramType,
        array $trackableTemplates,
        TemplateTypeMap $classTemplateMap,
    ): ?array {
        $nullable = TypeCombinator::containsNull($paramType);
        $inner = $nullable ? TypeCombinator::removeNull($paramType) : $paramType;

        if ($inner instanceof TemplateType && isset($trackableTemplates[$inner->getName()])) {
            $declared = $classTemplateMap->getType($inner->getName());
            if ($declared instanceof TemplateType && $declared->getScope()->equals($inner->getScope())) {
                return [
                    'kind' => 'bare',
                    'name' => $inner->getName(),
                    'nullable' => $nullable,
                ];
            }
        }

        if ($inner->isClassString()->yes()) {
            $objType = $inner->getClassStringObjectType();
            if ($objType instanceof TemplateType && isset($trackableTemplates[$objType->getName()])) {
                $declared = $classTemplateMap->getType($objType->getName());
                if ($declared instanceof TemplateType && $declared->getScope()->equals($objType->getScope())) {
                    return [
                        'kind' => 'class-string',
                        'name' => $objType->getName(),
                        'nullable' => $nullable,
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, TemplateType> $trackableTemplates
     */
    private function referencesAnyTemplate(
        Type $type,
        array $trackableTemplates,
        TemplateTypeMap $classTemplateMap,
    ): bool {
        $found = false;

        TypeTraverser::map($type, static function (Type $current, callable $traverse) use ($trackableTemplates, $classTemplateMap, &$found): Type {
            if ($found) {
                return $current;
            }

            if ($current instanceof TemplateType && isset($trackableTemplates[$current->getName()])) {
                $declared = $classTemplateMap->getType($current->getName());
                if ($declared instanceof TemplateType && $declared->getScope()->equals($current->getScope())) {
                    $found = true;

                    return $current;
                }
            }

            return $traverse($current);
        });

        return $found;
    }

    private function referencesAnyTemplateInMap(Type $type, TemplateTypeMap $templateMap): bool
    {
        if ($templateMap->count() === 0) {
            return false;
        }

        $found = false;

        TypeTraverser::map($type, static function (Type $current, callable $traverse) use ($templateMap, &$found): Type {
            if ($found) {
                return $current;
            }

            if ($current instanceof TemplateType) {
                $declared = $templateMap->getType($current->getName());
                if ($declared instanceof TemplateType && $declared->getScope()->equals($current->getScope())) {
                    $found = true;

                    return $current;
                }
            }

            return $traverse($current);
        });

        return $found;
    }

    /**
     * @return list<Type>
     */
    private function extractArgumentItemTypes(Node\Arg $arg, bool $isVariadicParam, Scope $scope): array
    {
        $rawType = $scope->getType($arg->value);
        if (! $arg->unpack) {
            return [$rawType];
        }

        if (! $isVariadicParam || ! $rawType->isIterable()->yes()) {
            return [];
        }

        $constantArrays = $rawType->getConstantArrays();
        if (\count($constantArrays) === 1 && $rawType->isConstantArray()->yes()) {
            return array_values($constantArrays[0]->getValueTypes());
        }

        return [$rawType->getIterableValueType()];
    }

    private function isUnspecializedType(Type $type): bool
    {
        if ($type instanceof ErrorType || $type instanceof NeverType) {
            return true;
        }

        return ! ($type instanceof TemplateType) && $type instanceof MixedType;
    }

    private function buildTip(
        string $shortClass,
        TemplateTypeMap $classTemplateMap,
        string $templateName,
        string $widenedDesc,
        ?string $varName,
    ): string {
        $slots = [];
        foreach ($classTemplateMap->getTypes() as $name => $_) {
            $slots[] = $name === $templateName ? $widenedDesc : '*';
        }

        if ($varName !== null) {
            return \sprintf(
                'Use /** @var %s<%s> $%s */ on new %s(...) to widen template %s explicitly.',
                $shortClass,
                implode(', ', $slots),
                $varName,
                $shortClass,
                $templateName,
            );
        }

        return \sprintf(
            'Use /** @var %s<%s> */ before new %s(...) to widen template %s explicitly.',
            $shortClass,
            implode(', ', $slots),
            $shortClass,
            $templateName,
        );
    }

    /**
     * @param non-empty-list<ParametersAcceptor> $variants
     * @param array<Node\Arg> $args
     */
    private function pickOriginalVariant(array $variants, array $args): ParametersAcceptor
    {
        if (\count($variants) === 1) {
            return $variants[0];
        }

        $argCount = \count($args);
        foreach ($variants as $variant) {
            $params = $variant->getParameters();
            $min = 0;
            foreach ($params as $param) {
                if (! $param->isOptional() && ! $param->isVariadic()) {
                    $min++;
                }
            }
            $max = $variant->isVariadic() ? PHP_INT_MAX : \count($params);
            if ($argCount >= $min && $argCount <= $max) {
                return $variant;
            }
        }

        return $variants[0];
    }
}
