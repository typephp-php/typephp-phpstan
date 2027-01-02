<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\RuleLevelHelper;
use PHPStan\Type\ErrorType;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Resolver\AnnotatedNewResolver;
use TypePHP\PHPStan\Resolver\ScopeTypeResolver;

/**
 * @internal
 *
 * @implements Rule<Node\Expr\New_>
 */
final class AnnotatedNewRule implements Rule
{
    public function __construct(
        private readonly AnnotatedNewResolver $resolver,
        private readonly ArgumentTypeValidator $argumentValidator,
        private readonly ScopeTypeResolver $scopeTypeResolver,
        private readonly RuleLevelHelper $ruleLevelHelper,
    ) {
    }

    public function getNodeType(): string
    {
        return Node\Expr\New_::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $resolution = $this->resolver->resolve($node, $scope);
        if ($resolution === null) {
            return [];
        }

        $line = $node->getStartLine();
        $className = $resolution->instantiatedClass->getDisplayName(false);

        if ($resolution->unresolvableType) {
            if ($resolution->isFromLocalAssign) {
                return [];
            }

            return [
                RuleErrorBuilder::message(\sprintf(
                    'Inline @var annotation on instantiation of class %s could not be resolved.',
                    $className,
                ))
                    ->line($line)
                    ->identifier('typephp.annotatedNew.unresolvableType')
                    ->build(),
            ];
        }

        if ($resolution->classMismatch) {
            if ($resolution->isFromLocalAssign) {
                return [];
            }

            return [
                RuleErrorBuilder::message(\sprintf(
                    'Inline @var annotation specifies type %s, which is not compatible with instantiated class %s.',
                    $resolution->rawVarType->describe(VerbosityLevel::typeOnly()),
                    $className,
                ))
                    ->line($line)
                    ->identifier('typephp.annotatedNew.classMismatch')
                    ->build(),
            ];
        }

        $errors = [];

        if (! $resolution->isFromLocalAssign) {
            foreach ($resolution->genericErrors as $genericError) {
                $errors[] = RuleErrorBuilder::message($genericError['message'])
                    ->line($line)
                    ->identifier($genericError['identifier'])
                    ->build()
                ;
            }
        }

        if (
            $resolution->genericErrors === []
            && $resolution->boundTemplateTypeMap !== null
            && $resolution->originalConstructorVariant !== null
            && ! $node->isFirstClassCallable()
        ) {
            $argErrors = $this->argumentValidator->validate(
                $resolution->originalConstructorVariant,
                $resolution->boundTemplateTypeMap,
                $resolution->boundTemplateTypeMap->getTypes(),
                $node->getArgs(),
                $scope,
                \sprintf('class %s constructor', $className),
                'typephp.annotatedNew.argument',
                $resolution->declaredTemplateTypeMap,
                $line,
            );

            foreach ($argErrors as $argError) {
                $errors[] = $argError;
            }
        }

        $outerDoc = $node->getAttribute(AnnotationAttributes::OUTER_NEW_VAR_DOC);
        if (
            $resolution->genericErrors === []
            && $resolution->specializedObjectType !== null
            && \is_string($outerDoc)
            && $outerDoc !== ''
        ) {
            $outerVarNameAttr = $node->getAttribute(AnnotationAttributes::OUTER_NEW_VAR_NAME);
            $outerVarName = \is_string($outerVarNameAttr) ? $outerVarNameAttr : '';
            $targetVarNameAttr = $node->getAttribute(AnnotationAttributes::OUTER_NEW_VAR_TARGET_NAME);
            $targetVarName = \is_string($targetVarNameAttr) ? $targetVarNameAttr : '';

            $outerType = $this->scopeTypeResolver->resolveVarDoc($outerDoc, $scope, $outerVarName);
            if ($outerType !== null && ! ($outerType instanceof ErrorType)) {
                $accepts = $this->ruleLevelHelper->accepts($outerType, $resolution->specializedObjectType, $scope->isDeclareStrictTypes());
                if (! $accepts->result) {
                    $verbosity = VerbosityLevel::getRecommendedLevelByType($outerType, $resolution->specializedObjectType);
                    $targetLabel = $targetVarName !== '' ? 'Variable $' . $targetVarName : 'Assignment';
                    $builder = RuleErrorBuilder::message(\sprintf(
                        '%s (declared as %s) cannot be assigned %s.',
                        $targetLabel,
                        $outerType->describe($verbosity),
                        $resolution->specializedObjectType->describe($verbosity),
                    ))
                        ->line($line)
                        ->identifier('typephp.annotatedNew.assign')
                    ;

                    if ($accepts->reasons !== []) {
                        $builder = $builder->acceptsReasonsTip($accepts->reasons);
                    }

                    $errors[] = $builder->build();
                }
            }
        }

        return $errors;
    }
}
