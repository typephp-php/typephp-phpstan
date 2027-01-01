<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Ast;

final class AnnotationAttributes
{
    /**
     * Raw PHPDoc string attached to a Node\Expr\New_ from an unnamed @var annotation.
     */
    public const NEW_VAR_DOC = 'typephp_phpstan_new_var_doc';

    /**
     * True when NEW_VAR_DOC came from an outer expression/statement wrapping a chained root `new`
     * (so it should only apply when the @var type matches the instantiated generic class).
     */
    public const NEW_VAR_CHAIN_ONLY = 'typephp_phpstan_new_var_chain_only';

    /**
     * Raw PHPDoc string containing a @template-bind tag attached to a CallLike or New_ node.
     */
    public const TEMPLATE_BIND_DOC = 'typephp_phpstan_template_bind_doc';

    /**
     * True on a Stmt\Expression / Stmt\Return_ whose unnamed @var tag was consumed by an
     * unassigned or property/offset-assigned `new` expression (used by IgnoreErrorExtension).
     */
    public const CONSUMED_VAR_STMT = 'typephp_phpstan_consumed_var_stmt';

    /**
     * True on a Stmt\Expression whose unnamed @var tag was consumed by a chained root `new`.
     */
    public const CONSUMED_VAR_CHAIN_STMT = 'typephp_phpstan_consumed_var_chain_stmt';

    /**
     * True on a CallLike / New_ node whose docblock or enclosing statement carries `@typephp-ignore`
     * when `respectTypePhpIgnore` is enabled.
     */
    public const TYPEPHP_IGNORED = 'typephp_phpstan_ignored';

    /**
     * Matched variable name (without `$`) for a named `@var Type $var` attached to `New_`,
     * or `''` for an unnamed `@var`.
     */
    public const NEW_VAR_NAME = 'typephp_phpstan_new_var_name';

    /**
     * True when NEW_VAR_DOC came from a local variable assignment  @var Box<int> $box  $box = new Box(...)).
     */
    public const NEW_VAR_FROM_LOCAL_ASSIGN = 'typephp_phpstan_new_var_from_local_assign';

    /**
     * Maps root variable names (without `$`) to their active persistent `@var` contract:
     * array<string, array{docText: string, declaredVarName: string}>
     */
    public const PERSISTENT_VAR_CHECKS = 'typephp_phpstan_persistent_var_checks';

    /**
     * List of reference-alias constraint descriptors attached to a mutation node:
     * list<array{
     *     kind: 'var_type'|'var_member'|'prop'|'prop_dim'|'static_prop'|'static_prop_dim',
     *     sourceKey: string|null,
     *     label: string,
     *     docText: string|null,
     *     declaredVarName: string|null,
     *     rootVar: string|null,
     *     className: string|null,
     *     propName: string|null,
     *     chain: list<array{kind: 'dim'|'prop', dimKind: 'append'|'int'|'string'|'var'|'dynamic', dimValue: int|string|null}>,
     *     isPeer?: bool
     * }>
     */
    public const PERSISTENT_REF_CHECKS = 'typephp_phpstan_persistent_ref_checks';
}
