<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Rule;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use TypePHP\PHPStan\Ast\AnnotationAttributes;
use TypePHP\PHPStan\Parser\TemplateBindParser;

/**
 * Strictly matches TypePHP runtime semantics: `@template-bind` is for function/method calls,
 * while constructor instantiations use inline `@var ClassName<...>`.
 *
 * @internal
 *
 * @implements Rule<Node\Expr\New_>
 */
final class TemplateBindOnNewRule implements Rule
{
    public function __construct(
        private readonly TemplateBindParser $parser,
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
        $docText = $node->getAttribute(AnnotationAttributes::TEMPLATE_BIND_DOC);
        if (! \is_string($docText) || $docText === '') {
            return [];
        }

        $parsed = $this->parser->parseDocString($docText);
        $tagName = $parsed !== null ? $parsed->tagName : '@template-bind';
        $rawArgs = ($parsed !== null && $parsed->rawInner !== null) ? $parsed->rawInner : 'T';

        $shortClass = $node->class instanceof Node\Name
            ? $node->class->getLast()
            : 'ClassName';

        return [
            RuleErrorBuilder::message(\sprintf(
                'Tag %s cannot be used on object instantiation (new %s); use an inline /** @var %s<%s> */ annotation instead.',
                $tagName,
                $shortClass,
                $shortClass,
                $rawArgs,
            ))
                ->line($node->getStartLine())
                ->identifier('typephp.templateBind.onNew')
                ->tip(\sprintf(
                    'Replace %s <%s> with /** @var %s<%s> */ directly before new %s(...).',
                    $tagName,
                    $rawArgs,
                    $shortClass,
                    $rawArgs,
                    $shortClass,
                ))
                ->build(),
        ];
    }
}
