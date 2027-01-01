<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\VerbosityLevel;
use TypePHP\PHPStan\Resolver\AnnotatedNewResolver;

/**
 * @implements Rule<Node\Expr\New_>
 */
final class AnnotatedNewRule implements Rule
{
    public function __construct(
        private readonly AnnotatedNewResolver $resolver,
        private readonly ArgumentTypeValidator $argumentValidator,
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

        return $errors;
    }
}
