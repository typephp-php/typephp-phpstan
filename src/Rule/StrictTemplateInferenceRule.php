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
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\GenericClassStringType;
use PHPStan\Type\Generic\GenericObjectType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\TemplateTypeSubstitutor;

/**
 * Enforces TypePHP's first-argument non-widening template inference semantics for:
 * - Unbounded function/method templates (`@template T`)
 * - F-bounded function/method templates (`@template T of Comparable<T>`)
 * - Class-level templates on `__construct`
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class StrictTemplateInferenceRule implements Rule
{
    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly RuleLevelHelper $ruleLevelHelper,
    ) {
    }

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (
            $node->isFirstClassCallable()
            || $node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC) !== null
            || $node->getAttribute(AnnotationAttributes::TYPEPHP_IGNORED) === true
        ) {
            return [];
        }

        if ($node instanceof Node\Expr\New_ && $node->getAttribute(AnnotationAttributes::NEW_VAR_DOC) !== null) {
            return [];
        }

        $rawArgs = $node->getArgs();
        if ($rawArgs === []) {
            return [];
        }

        $callee = $this->resolveCallee($node, $scope, $rawArgs);
        if ($callee === null) {
            return [];
        }

        $variant = $callee['variant'];
        $declaredTemplateMap = $callee['declaredTemplates'];
        $isConstructor = $callee['isConstructor'];

        $strictTemplates = $this->collectStrictTemplates($declaredTemplateMap, $isConstructor);
        if ($strictTemplates === []) {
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

        // Pass 1: TypePHP pre-inference (arrays/iterables, generic objects, shapes, callables).
        /** @var array<string, Type> $boundTypes */
        $boundTypes = [];
        /** @var array<int, true> $preInferredArgIndices */
        $preInferredArgIndices = [];

        foreach ($reorderedArgs as $index => $arg) {
            if ($arg->unpack) {
                continue;
            }

            $param = $parameters[$index] ?? ($lastParameter->isVariadic() ? $lastParameter : null);
            if ($param === null) {
                continue;
            }

            $paramType = $param->getType();
            if ($this->extractDirectTemplateDescriptor($paramType, $strictTemplates, $declaredTemplateMap) !== null) {
                continue;
            }

            if (! $this->referencesAnyStrictTemplate($paramType, $strictTemplates, $declaredTemplateMap)) {
                continue;
            }

            $argType = $scope->getType($arg->value);
            if ($argType->isArray()->yes() && $argType->isIterableAtLeastOnce()->no()) {
                // TypePHP skips pre-inference on empty arrays (`count($arr) === 0`).
                continue;
            }

            $inferred = $paramType->inferTemplateTypes($argType);
            foreach ($inferred->getTypes() as $tName => $inferredType) {
                if (! isset($strictTemplates[$tName]) || isset($boundTypes[$tName])) {
                    continue;
                }

                if ($this->isOpaqueInferenceType($inferredType)) {
                    continue;
                }

                $generalized = $this->stripExactClassFlavor(
                    $inferredType->generalize(GeneralizePrecision::lessSpecific()),
                );
                if ($this->isOpaqueInferenceType($generalized)) {
                    continue;
                }

                $bound = TemplateTypeSubstitutor::resolveToBounds($strictTemplates[$tName]->getBound(), $declaredTemplateMap);
                if (! $bound->isSuperTypeOf($generalized)->yes()) {
                    continue;
                }

                $boundTypes[$tName] = $generalized;
                $preInferredArgIndices[$index] = true;
            }
        }

        // Pass 2: Sequential first-argument binding and validation matching TypePHP ParamChecker.
        $fallbackLine = $node->getStartLine();
        $errors = [];

        foreach ($reorderedArgs as $index => $arg) {
            $param = $parameters[$index] ?? ($lastParameter->isVariadic() ? $lastParameter : null);
            if ($param === null) {
                continue;
            }

            $paramType = $param->getType();
            $descriptor = $this->extractDirectTemplateDescriptor($paramType, $strictTemplates, $declaredTemplateMap);
            $argLine = $arg->getStartLine() > 0 ? $arg->getStartLine() : $fallbackLine;
            $paramLabel = $param->getName() !== ''
                ? \sprintf('#%d $%s', $index + 1, $param->getName())
                : \sprintf('#%d', $index + 1);

            if ($descriptor !== null) {
                $tName = $descriptor['name'];
                $itemTypes = $this->extractArgumentItemTypes($arg, $param->isVariadic(), $scope);

                foreach ($itemTypes as $itemType) {
                    if ($this->isOpaqueInferenceType($itemType)) {
                        continue;
                    }

                    if ($descriptor['nullable'] && $itemType->isNull()->yes()) {
                        continue;
                    }

                    if (! isset($boundTypes[$tName])) {
                        $inferred = $descriptor['kind'] === 'class-string'
                            ? $itemType->getClassStringObjectType()
                            : $this->generalizeBareValueType(
                                $descriptor['nullable'] ? TypeCombinator::removeNull($itemType) : $itemType,
                            );

                        if (! $this->isOpaqueInferenceType($inferred)) {
                            $boundTypes[$tName] = $inferred;
                        }

                        continue;
                    }

                    $boundType = $boundTypes[$tName];
                    $expectedType = $descriptor['kind'] === 'class-string'
                        ? new GenericClassStringType($boundType)
                        : $boundType;

                    if ($descriptor['nullable']) {
                        $expectedType = TypeCombinator::addNull($expectedType);
                    }

                    $accepts = $this->ruleLevelHelper->accepts(
                        $expectedType,
                        $itemType,
                        $scope->isDeclareStrictTypes(),
                    );

                    if (! $accepts->result) {
                        $verbosity = VerbosityLevel::getRecommendedLevelByType($expectedType, $itemType);
                        $widened = $this->describeWidenedType(
                            $boundType,
                            $descriptor['kind'] === 'class-string'
                                ? $itemType->getClassStringObjectType()
                                : ($descriptor['nullable'] ? TypeCombinator::removeNull($itemType) : $itemType),
                        );

                        $errors[] = RuleErrorBuilder::message(\sprintf(
                            'Parameter %s of %s expects %s (inferred for template %s), %s given.',
                            $paramLabel,
                            $callee['label'],
                            $expectedType->describe($verbosity),
                            $tName,
                            $itemType->describe($verbosity),
                        ))
                            ->line($argLine)
                            ->identifier('typephp.templateInference.argument')
                            ->tip($this->buildWideningTip($callee, $declaredTemplateMap, $tName, $widened))
                            ->build()
                        ;
                    }
                }

                continue;
            }

            // Non-bare parameter (e.g. `list<T>` or `Box<T>`) appearing after `T` was already bound by another parameter.
            if (isset($preInferredArgIndices[$index]) || $boundTypes === []) {
                continue;
            }

            if (! $this->referencesAnyStrictTemplate($paramType, $strictTemplates, $declaredTemplateMap)) {
                continue;
            }

            $boundMap = new TemplateTypeMap($boundTypes);
            $specializedParamType = TypeUtils::resolveLateResolvableTypes(
                TemplateTypeSubstitutor::substitute($paramType, $boundMap, $declaredTemplateMap),
            );

            $rawArgType = $scope->getType($arg->value);
            if ($arg->unpack) {
                if (! $param->isVariadic() || ! $rawArgType->isIterable()->yes()) {
                    continue;
                }
                $argType = $rawArgType->getIterableValueType();
            } else {
                $argType = $rawArgType;
            }

            $accepts = $this->ruleLevelHelper->accepts(
                $specializedParamType,
                $argType,
                $scope->isDeclareStrictTypes(),
            );

            if (! $accepts->result) {
                $verbosity = VerbosityLevel::getRecommendedLevelByType($specializedParamType, $argType);
                $errors[] = RuleErrorBuilder::message(\sprintf(
                    'Parameter %s of %s expects %s (inferred from earlier argument), %s given.',
                    $paramLabel,
                    $callee['label'],
                    $specializedParamType->describe($verbosity),
                    $argType->describe($verbosity),
                ))
                    ->line($argLine)
                    ->identifier('typephp.templateInference.argument')
                    ->build()
                ;
            }
        }

        return $errors;
    }

    /**
     * @param array<Node\Arg> $rawArgs
     *
     * @return array{
     *     label: string,
     *     shortClass: ?string,
     *     isConstructor: bool,
     *     variant: ParametersAcceptor,
     *     declaredTemplates: TemplateTypeMap
     * }|null
     */
    private function resolveCallee(Node\Expr\CallLike $node, Scope $scope, array $rawArgs): ?array
    {
        if ($node instanceof Node\Expr\New_) {
            if (! ($node->class instanceof Node\Name)) {
                return null;
            }

            $className = $scope->resolveName($node->class);
            if (! $this->reflectionProvider->hasClass($className)) {
                return null;
            }

            $classReflection = $this->reflectionProvider->getClass($className);
            if ($classReflection->isBuiltin() || ! $classReflection->isGeneric() || ! $classReflection->hasConstructor()) {
                return null;
            }

            $variants = $classReflection->getConstructor()->getVariants();
            if ($variants === []) {
                return null;
            }

            return [
                'label' => \sprintf('class %s constructor', $classReflection->getDisplayName(false)),
                'shortClass' => $node->class->getLast(),
                'isConstructor' => true,
                'variant' => $this->pickOriginalVariant($variants, $rawArgs),
                'declaredTemplates' => $classReflection->getTemplateTypeMap(),
            ];
        }

        if ($node instanceof Node\Expr\FuncCall) {
            if ($node->name instanceof Node\Name) {
                if (! $this->reflectionProvider->hasFunction($node->name, $scope)) {
                    return null;
                }

                $fn = $this->reflectionProvider->getFunction($node->name, $scope);
                if ($fn->isBuiltin()) {
                    return null;
                }

                $variants = $fn->getVariants();
                if ($variants === []) {
                    return null;
                }

                $variant = $this->pickOriginalVariant($variants, $rawArgs);

                return [
                    'label' => \sprintf('function %s()', $fn->getName()),
                    'shortClass' => null,
                    'isConstructor' => false,
                    'variant' => $variant,
                    'declaredTemplates' => $variant->getTemplateTypeMap(),
                ];
            }

            $callableType = $scope->getType($node->name);
            if (! $callableType->isCallable()->yes()) {
                return null;
            }

            $variants = $callableType->getCallableParametersAcceptors($scope);
            if ($variants === []) {
                return null;
            }

            $variant = $this->pickOriginalVariant($variants, $rawArgs);

            return [
                'label' => \sprintf('callable %s', $callableType->describe(VerbosityLevel::typeOnly())),
                'shortClass' => null,
                'isConstructor' => false,
                'variant' => $variant,
                'declaredTemplates' => $variant->getTemplateTypeMap(),
            ];
        }

        if (
            ! ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall || $node instanceof Node\Expr\StaticCall)
            || ! ($node->name instanceof Node\Identifier)
        ) {
            return null;
        }

        $methodName = $node->name->toString();

        if ($node instanceof Node\Expr\StaticCall) {
            $classType = $node->class instanceof Node\Name
                ? $scope->resolveTypeByName($node->class)
                : $scope->getType($node->class);

            $method = $scope->getMethodReflection($classType, $methodName);
            if ($method === null || $method->getDeclaringClass()->isBuiltin()) {
                return null;
            }

            $variants = $method->getVariants();
            if ($variants === []) {
                return null;
            }

            $variant = $this->pickOriginalVariant($variants, $rawArgs);
            $declared = $variant->getTemplateTypeMap();
            if ($declared->count() === 0 && $method->getDeclaringClass()->isGeneric()) {
                $declared = $method->getDeclaringClass()->getTemplateTypeMap();
            }

            return [
                'label' => \sprintf('static method %s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName()),
                'shortClass' => null,
                'isConstructor' => false,
                'variant' => $variant,
                'declaredTemplates' => $declared,
            ];
        }

        $receiverType = $scope->getType($node->var);
        $targetType = $node instanceof Node\Expr\NullsafeMethodCall
            ? TypeCombinator::removeNull($receiverType)
            : $receiverType;

        $method = $scope->getMethodReflection($targetType, $methodName);
        if ($method === null || $method->getDeclaringClass()->isBuiltin()) {
            return null;
        }

        $variants = $method->getVariants();
        if ($variants === []) {
            return null;
        }

        $variant = $this->pickOriginalVariant($variants, $rawArgs);

        return [
            'label' => \sprintf('method %s::%s()', $method->getDeclaringClass()->getDisplayName(), $method->getName()),
            'shortClass' => null,
            'isConstructor' => false,
            'variant' => $variant,
            'declaredTemplates' => $variant->getTemplateTypeMap(),
        ];
    }

    /**
     * Collects templates that TypePHP refuses to implicitly widen on subsequent arguments.
     *
     * @return array<string, TemplateType>
     */
    private function collectStrictTemplates(TemplateTypeMap $declaredTemplateMap, bool $isConstructor): array
    {
        $strict = [];

        foreach ($declaredTemplateMap->getTypes() as $name => $type) {
            if (! ($type instanceof TemplateType)) {
                continue;
            }

            if ($isConstructor || $this->isUnbounded($type) || $this->isFBounded($type)) {
                $strict[$name] = $type;
            }
        }

        return $strict;
    }

    private function isUnbounded(TemplateType $templateType): bool
    {
        $bound = $templateType->getBound();

        return ! ($bound instanceof TemplateType) && $bound instanceof MixedType;
    }

    private function isFBounded(TemplateType $templateType): bool
    {
        $found = false;

        TypeTraverser::map($templateType->getBound(), static function (Type $current, callable $traverse) use ($templateType, &$found): Type {
            if ($found) {
                return $current;
            }

            if (
                $current instanceof TemplateType
                && $current->getName() === $templateType->getName()
                && $current->getScope()->equals($templateType->getScope())
            ) {
                $found = true;

                return $current;
            }

            return $traverse($current);
        });

        return $found;
    }

    /**
     * @param array<string, TemplateType> $strictTemplates
     *
     * @return array{kind: 'bare'|'class-string', name: string, nullable: bool}|null
     */
    private function extractDirectTemplateDescriptor(
        Type $paramType,
        array $strictTemplates,
        TemplateTypeMap $declaredTemplateMap,
    ): ?array {
        $nullable = TypeCombinator::containsNull($paramType);
        $inner = $nullable ? TypeCombinator::removeNull($paramType) : $paramType;

        if ($inner instanceof TemplateType && isset($strictTemplates[$inner->getName()])) {
            $declared = $declaredTemplateMap->getType($inner->getName());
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
            if ($objType instanceof TemplateType && isset($strictTemplates[$objType->getName()])) {
                $declared = $declaredTemplateMap->getType($objType->getName());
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
     * @param array<string, TemplateType> $strictTemplates
     */
    private function referencesAnyStrictTemplate(
        Type $type,
        array $strictTemplates,
        TemplateTypeMap $declaredTemplateMap,
    ): bool {
        $found = false;

        TypeTraverser::map($type, static function (Type $current, callable $traverse) use ($strictTemplates, $declaredTemplateMap, &$found): Type {
            if ($found) {
                return $current;
            }

            if ($current instanceof TemplateType && isset($strictTemplates[$current->getName()])) {
                $declared = $declaredTemplateMap->getType($current->getName());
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

    /**
     * Mirrors TypePHP\Internal\Generics\TemplateManager::inferTypeFromValue().
     */
    private function generalizeBareValueType(Type $type): Type
    {
        if ($type->isList()->yes()) {
            return TypeCombinator::intersect(
                new ArrayType(new IntegerType(), new MixedType()),
                new AccessoryArrayListType(),
            );
        }

        if ($type->isArray()->yes()) {
            return new ArrayType(new MixedType(), new MixedType());
        }

        return $this->stripExactClassFlavor($type->generalize(GeneralizePrecision::lessSpecific()));
    }

    /**
     * Drops PHPStan 2.4+'s `asFinal()` ("exact class") flavor attached to `new Foo()` expressions
     * so inferring `T` from `new Animal()` yields normal `Animal` (accepting `Dog` subclasses).
     */
    private function stripExactClassFlavor(Type $type): Type
    {
        return TypeTraverser::map($type, static function (Type $current, callable $traverse): Type {
            if ($current instanceof TemplateType) {
                return $current;
            }

            if ($current instanceof StaticType || $current instanceof IntersectionType) {
                return $traverse($current);
            }

            $refs = $current->getObjectClassReflections();
            if (\count($refs) === 1 && $current->getObjectClassNames() === [$refs[0]->getName()]) {
                $ref = $refs[0];
                if ($ref->getName() === \Closure::class || $current->getEnumCases() !== []) {
                    return $traverse($current);
                }

                $activeMap = $ref->getActiveTemplateTypeMap();
                if ($activeMap->count() > 0) {
                    $mappedArgs = [];
                    foreach ($ref->typeMapToList($activeMap) as $arg) {
                        $mappedArgs[] = $traverse($arg);
                    }

                    return new GenericObjectType($ref->getName(), $mappedArgs);
                }

                if (! $ref->isGeneric()) {
                    return new ObjectType($ref->getName());
                }
            }

            return $traverse($current);
        });
    }

    private function isOpaqueInferenceType(Type $type): bool
    {
        if ($type instanceof ErrorType || $type instanceof NeverType) {
            return true;
        }

        return ! ($type instanceof TemplateType) && $type instanceof MixedType;
    }

    private function describeWidenedType(Type $boundType, Type $secondType): string
    {
        $widened = TypeCombinator::union($boundType, $this->generalizeBareValueType($secondType));

        return $widened->describe(VerbosityLevel::typeOnly());
    }

    /**
     * @param array{label: string, shortClass: ?string, isConstructor: bool, variant: ParametersAcceptor, declaredTemplates: TemplateTypeMap} $callee
     */
    private function buildWideningTip(
        array $callee,
        TemplateTypeMap $declaredTemplateMap,
        string $templateName,
        string $widenedDesc,
    ): string {
        if ($callee['isConstructor'] && $callee['shortClass'] !== null) {
            $slots = [];
            foreach ($declaredTemplateMap->getTypes() as $name => $_) {
                $slots[] = $name === $templateName ? $widenedDesc : '*';
            }

            return \sprintf(
                'Use /** @var %s<%s> */ before new %s(...) to widen template %s explicitly.',
                $callee['shortClass'],
                implode(', ', $slots),
                $callee['shortClass'],
                $templateName,
            );
        }

        $slots = [];
        foreach ($declaredTemplateMap->getTypes() as $name => $_) {
            $slots[] = $name === $templateName ? $widenedDesc : '*';
        }

        return \sprintf(
            'Use /** @template-bind <%s> */ to widen template %s explicitly, or add an upper bound (@template %s of ...).',
            implode(', ', $slots),
            $templateName,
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
