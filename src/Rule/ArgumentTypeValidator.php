<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\ArgumentsNormalizer;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ParametersAcceptor;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeMap;
use PHPStan\Type\Type;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\TypeUtils;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Resolver\TemplateTypeSubstitutor;

/**
 * @internal
 */
final class ArgumentTypeValidator
{
    public function __construct(
        private readonly RuleLevelHelper $ruleLevelHelper,
    ) {
    }

    /**
     * Validates only arguments whose unspecialized parameter type references at least one
     * explicitly bound template, avoiding duplicate errors with PHPStan's native call rules.
     *
     * @param array<Node\Arg> $rawArgs
     * @param array<string, Type> $explicitlyBoundTemplates
     *
     * @return list<IdentifierRuleError>
     */
    public function validate(
        ParametersAcceptor $originalVariant,
        TemplateTypeMap $resolvedTemplateMap,
        array $explicitlyBoundTemplates,
        array $rawArgs,
        Scope $scope,
        string $calleeLabel,
        string $identifier,
        ?TemplateTypeMap $declaredTemplateMap = null,
        int $fallbackLine = 1,
    ): array {
        if ($rawArgs === [] || $explicitlyBoundTemplates === []) {
            return [];
        }

        $reorderedArgs = ArgumentsNormalizer::reorderArgs($originalVariant, $rawArgs);
        if ($reorderedArgs === null) {
            return [];
        }

        $parameters = $originalVariant->getParameters();
        $paramCount = \count($parameters);
        if ($paramCount === 0) {
            return [];
        }

        $lastParameter = $parameters[$paramCount - 1];
        $errors = [];

        foreach ($reorderedArgs as $index => $arg) {
            if (isset($parameters[$index])) {
                $param = $parameters[$index];
            } elseif ($lastParameter->isVariadic()) {
                $param = $lastParameter;
            } else {
                continue;
            }

            $originalParamType = $param->getType();
            if (! $this->referencesAnyTemplate($originalParamType, $explicitlyBoundTemplates, $declaredTemplateMap)) {
                continue;
            }

            $specializedParamType = TypeUtils::resolveLateResolvableTypes(
                TemplateTypeSubstitutor::resolveToBounds(
                    TemplateTypeSubstitutor::substitute($originalParamType, $resolvedTemplateMap, $declaredTemplateMap),
                    $declaredTemplateMap,
                ),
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
                $paramLabel = $param->getName() !== ''
                    ? \sprintf('#%d $%s', $index + 1, $param->getName())
                    : \sprintf('#%d', $index + 1);

                $argLine = $arg->getStartLine() > 0 ? $arg->getStartLine() : $fallbackLine;

                $builder = RuleErrorBuilder::message(\sprintf(
                    'Parameter %s of %s expects %s, %s given.',
                    $paramLabel,
                    $calleeLabel,
                    $specializedParamType->describe($verbosity),
                    $argType->describe($verbosity),
                ))
                    ->line($argLine)
                    ->identifier($identifier)
                ;

                if ($accepts->reasons !== []) {
                    $builder = $builder->acceptsReasonsTip($accepts->reasons);
                }

                $errors[] = $builder->build();
            }
        }

        return $errors;
    }

    /**
     * @param array<string, Type> $templateNames
     */
    private function referencesAnyTemplate(
        Type $type,
        array $templateNames,
        ?TemplateTypeMap $declaredTemplateMap,
    ): bool {
        $found = false;

        TypeTraverser::map($type, static function (Type $t, callable $traverse) use ($templateNames, $declaredTemplateMap, &$found): Type {
            if ($found) {
                return $t;
            }

            if ($t instanceof TemplateType && isset($templateNames[$t->getName()])) {
                if ($declaredTemplateMap === null) {
                    $found = true;

                    return $t;
                }

                $declared = $declaredTemplateMap->getType($t->getName());
                if ($declared instanceof TemplateType && $declared->getScope()->equals($t->getScope())) {
                    $found = true;

                    return $t;
                }
            }

            return $traverse($t);
        });

        return $found;
    }
}
