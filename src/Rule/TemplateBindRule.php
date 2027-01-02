<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use TypePHP\PHPStan\Resolver\TemplateBindResolver;

/**
 * @internal
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class TemplateBindRule implements Rule
{
    public function __construct(
        private readonly TemplateBindResolver $resolver,
        private readonly ArgumentTypeValidator $argumentValidator,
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
            ! (
                $node instanceof Node\Expr\FuncCall
                || $node instanceof Node\Expr\MethodCall
                || $node instanceof Node\Expr\NullsafeMethodCall
                || $node instanceof Node\Expr\StaticCall
            )
            || $node->isFirstClassCallable()
        ) {
            return [];
        }

        $resolution = $this->resolver->resolve($node, $scope);
        if ($resolution === null) {
            return [];
        }

        $line = $node->getStartLine();
        $errors = [];

        foreach ($resolution->errors as $error) {
            $errors[] = RuleErrorBuilder::message($error['message'])
                ->line($line)
                ->identifier($error['identifier'])
                ->build()
            ;
        }

        if (
            $errors === []
            && $resolution->originalVariant !== null
            && $resolution->mergedTemplateTypeMap !== null
            && $resolution->explicitBoundTypes !== []
        ) {
            $argErrors = $this->argumentValidator->validate(
                $resolution->originalVariant,
                $resolution->mergedTemplateTypeMap,
                $resolution->explicitBoundTypes,
                $node->getArgs(),
                $scope,
                $resolution->calleeLabel,
                'typephp.templateBind.argument',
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
