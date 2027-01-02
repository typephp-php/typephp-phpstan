<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Ast;

/**
 * @internal
 */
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

    /**
     * Raw PHPDoc string from an outer local-assignment `@var` when the RHS `New_`
     * already carries its own inline unnamed `@var`.
     */
    public const OUTER_NEW_VAR_DOC = 'typephp_phpstan_outer_new_var_doc';

    /**
     * Matched variable name (without `$`) in OUTER_NEW_VAR_DOC, or `''` when unnamed.
     */
    public const OUTER_NEW_VAR_NAME = 'typephp_phpstan_outer_new_var_name';

    /**
     * Assigned local variable name (without `$`) for OUTER_NEW_VAR_DOC diagnostics.
     */
    public const OUTER_NEW_VAR_TARGET_NAME = 'typephp_phpstan_outer_new_var_target_name';

    /**
     * True on a declaring `Expr\Assign` whose RHS carries an explicit chained-new `@var`
     * or `@template-bind` annotation (enables narrowing-aware mismatch checking).
     */
    public const PERSISTENT_VAR_DECLARING_CHECK = 'typephp_phpstan_persistent_var_declaring_check';

    /**
     * Descriptor for an instance method call on an unannotated local `new` variable:
     * array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string, skipBounded: bool}
     */
    public const INSTANCE_TEMPLATE_CALL = 'typephp_phpstan_instance_template_call';

    /**
     * Descriptor for the outermost method call of a fluent unannotated `new` chain:
     * array{instanceId: int, framePath: non-empty-list<int>, seq: int, skipBounded: bool}
     */
    public const INSTANCE_TEMPLATE_FLUENT_CHAIN = 'typephp_phpstan_instance_template_fluent_chain';

    /**
     * Descriptor marking that an unannotated local `new` instance escaped before a lock:
     * array{instanceId: int, framePath: non-empty-list<int>, seq: int}
     */
    public const INSTANCE_TEMPLATE_ESCAPE = 'typephp_phpstan_instance_template_escape';

    /**
     * Descriptor for a method call on a tracked local instance that may carry `@phpstan-self-out`:
     * array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}
     */
    public const TYPESTATE_TRANSITION = 'typephp_phpstan_typestate_transition';

    /**
     * Per-argument descriptors for calls receiving tracked local instances:
     * array<int, array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}>
     */
    public const TYPESTATE_CALL_ARGS = 'typephp_phpstan_typestate_call_args';

    /**
     * Descriptor for returning a tracked local instance from a function/method/closure:
     * array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}
     */
    public const TYPESTATE_RETURN = 'typephp_phpstan_typestate_return';

    /**
     * Descriptor for assigning a tracked local instance to a property:
     * array{instanceId: int, framePath: non-empty-list<int>, seq: int, varName: string}
     */
    public const TYPESTATE_PROPERTY_ASSIGN = 'typephp_phpstan_typestate_property_assign';

    /**
     * Pre-check descriptor attached to the RHS Variable of a property assignment so
     * TypestateAliasRule can record verified assignments before assign.propertyType fires:
     * array{
     *     instanceId: int,
     *     framePath: non-empty-list<int>,
     *     seq: int,
     *     line: int,
     *     propName: string,
     *     isStatic: bool,
     *     ownerVarName: ?string,
     *     ownerClassName: ?string
     * }
     */
    public const TYPESTATE_PROPERTY_ASSIGN_PRE = 'typephp_phpstan_typestate_property_assign_pre';
}
