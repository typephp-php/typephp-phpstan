<h1 align="center">TypePHP PHPStan Extension</h1>

<p align="center">
  <b>Static enforcement parity with TypePHP for PHPStan 2.x.<br>
  No runtime dependency on <code>typephp/typephp</code>. Built strictly on PHPStan's <code>@api</code> extension points.</b>
</p>

<p align="center">
	<a href="https://github.com/typephp-php/typephp-phpstan/actions"><img src="https://github.com/typephp-php/typephp-phpstan/actions/workflows/ci.yml/badge.svg" alt="Build Status"></a>
	<a href="https://packagist.org/packages/typephp/phpstan"><img src="https://img.shields.io/packagist/v/typephp/phpstan.svg?style=flat&color=blue" alt="Latest Stable Version"></a>
	<a href="https://packagist.org/packages/typephp/phpstan"><img src="https://img.shields.io/packagist/dt/typephp/phpstan.svg?style=flat&color=green" alt="Total Downloads"></a>
	<a href="https://choosealicense.com/licenses/mit/"><img src="https://img.shields.io/packagist/l/typephp/phpstan.svg?style=flat" alt="License"></a>
	<a href="https://packagist.org/packages/typephp/phpstan"><img src="https://img.shields.io/packagist/php-v/typephp/phpstan.svg?style=flat" alt="PHP Version"></a>
	<a href="https://phpstan.org/"><img src="https://img.shields.io/badge/PHPStan-Level%20MAX-brightgreen.svg?style=flat" alt="PHPStan Level MAX"></a>
</p>

---

A standalone PHPStan 2.x extension providing static enforcement parity with [TypePHP](https://github.com/typephp-php/typephp) for:

- **Direct `@var` on generic `new` instantiations** (unassigned, inline, chained, and local assignment constructor checking)
- **`@template-bind <...>` annotations** on calls (with `*` wildcards, locked omitted defaults, and upper/F-bound checks)
- **Single-argument key-value generic shorthand** (`Map<V>` → `Map<int|string, V>`)
- **Strict first-argument non-widening template inference** matching TypePHP's runtime semantics
- **Return-only `@template` declarations** (e.g. `Box::empty()` bound at call sites via `@template-bind`)

All checks are built strictly on PHPStan's `@api` extension points (`richParserNodeVisitor`, `expressionTypeResolverExtension`, `typeNodeResolverExtension`, `ignoreErrorExtension`, and `Rule`).

## Requirements

- **PHP** `^8.1`
- **PHPStan** `^2.4.1`

This package has **no runtime dependency** on `typephp/typephp`.

## Installation

```bash
composer require --dev typephp/phpstan
```

If you use [`phpstan/extension-installer`](https://github.com/phpstan/extension-installer), `extension.neon` is registered automatically.

Otherwise, include it manually in your `phpstan.neon`:

```neon
includes:
    - vendor/typephp/phpstan/extension.neon
```

## Features

### 1. Direct `@var` on Generic `new`

PHPStan natively ignores unnamed `@var` annotations on unassigned `new` expressions and treats `@var Box<int> $box` on `$box = new Box(...)` as a post-construction override. This extension pre-binds the generic type *before* validating constructor arguments and propagates it downstream:

```php
/** @template T */
final class Box
{
    /** @param list<T> $items */
    public function __construct(public array $items = []) {}

    /** @param T $item */
    public function add(mixed $item): void {}
}

// Inline, arguments, array items, match arms, property/offset assigns, returns:
consume(/** @var Box<int> */ new Box());
$list = [/** @var Box<int> */ new Box()];

// Chained calls (including PHP 8.4 `new Box()->...` syntax):
/** @var Box<int> */
(new Box())->add('not-an-int'); // Error: argument.type (expects int, string given)

/** @var Box<int> */
new Box()->add('not-an-int'); // Error: argument.type (expects int, string given)

// Local assignments validate constructor arguments without duplicating native @var errors:
/** @var Box<int> $box */
$box = new Box([1, 2, 3, 'not-an-int']); // Error: typephp.annotatedNew.argument
```

Also supported:
- Tag priority: `@phpstan-var` > `@psalm-var` > `@var`
- Interface/parent reverse-projection (`/** @var BoxInterface<string> */ new Box()` resolves to `Box<string>`)
- `new static()` with `/** @var static<U> */`
- Type aliases (`@phpstan-type` / `@phpstan-import-type`), `use` imports, and enclosing `@template` parameters
- Targeted suppression of misplaced/unnamed `@var` noise (`varTag.noVariable`, `varTag.misplaced`, `varTag.type`/`varTag.nativeType` on chained `new`, and `argument.templateType`)

### 2. `@template-bind <...>` on Calls

Explicitly bind template arguments at function, method, nullsafe, static, closure, and invokable call sites:

```php
/** @template-bind <int|string> */
$widened = identity(1); // inferred as int|string

/** @template-bind <int|string, *> */
$paired = pair(1, 'hello'); // TFirst locked to int|string, TSecond inferred as 'hello'

/** @template-bind <string> */
$empty = Box::empty(); // Box<string>

// Inline on method name:
$value = $box->/** @template-bind <string|null> */ getOr('fallback');
```

#### Wildcards vs. Omitted Trailing Defaults

Matches TypePHP's `ParamChecker::applyExplicitTemplateBinds()` semantics:

```php
/**
 * @template T
 * @template U = T
 * @param T $a
 * @param U $b
 * @return array{0: T, 1: U}
 */
function pairWithDefault(mixed $a, mixed $b): array { return [$a, $b]; }

/** @template-bind <int> */
pairWithDefault(1, 'oops'); // Error: omitted U locks to default `= T` (int)

/** @template-bind <int, *> */
pairWithDefault(1, 'ok');   // Valid: explicit `*` opts out of default and infers U from 'ok'
```

#### `@template-bind` on `new` Is Rejected

Strictly matching TypePHP, `@template-bind` is only for calls. Using it on `new` reports `typephp.templateBind.onNew` with a tip suggesting `/** @var ClassName<...> */`.

#### Additional Details

- Tag priority: `@phpstan-template-bind` > `@psalm-template-bind` > `@template-bind`
- Supports direct call comments, `$call->name`, `Expression`, `Assign`/`AssignRef`/`AssignOp`, `Yield_`, `Return_`, `Arg`, `ArrayItem`, and `MatchArm`
- Skips first-class callables (`foo(...)`)
- Enforces upper bounds, F-bounds, and cross-template bounds
- Validates positional, named (reordered/skipped optional), variadic, and unpacked (`...$args`) arguments
- Preserves enclosing caller `@template` parameters even when sharing the same name (e.g. `T`)

### 3. Single-Argument Key-Value Generic Shorthand

Expands `Map<V>` into `Map<DefaultKey, V>` across all PHPDoc positions (`@param`, `@return`, `@var`, `@template-bind`, `@extends`, `@implements`) for any 2-template generic class/interface whose first template is named `TKey`/`Key`/`K` or bounded by `array-key`:

```php
/**
 * @template TKey of array-key
 * @template TValue
 */
final class Map {}

/** @param Map<string> $map */ // Expanded to Map<int|string, string>
function handle(Map $map): void {}
```

If the first template declares an explicit default or narrower bound (e.g. `@template K of int`), that type is used as the key type.

### 4. Strict First-Argument Template Inference

By default, PHPStan widens unbounded templates to unions across arguments (`combineSameType(1, 'a')` infers `T = int|string`), whereas TypePHP binds strictly from the first argument (`T = int`) and rejects `'a'`.

`StrictTemplateInferenceRule` mirrors TypePHP's exact rules:
- **Does not widen**: unbounded function/method templates, F-bounded function/method templates, and **all** class-level templates on `__construct` (even when bounded)
- **Still allows widening**: bounded non-F-bounded function/method templates (e.g. `@template T of Animal`) and mixed array/iterable pre-inference (e.g. `contains([1, 'a'], 'ok')`)
- Provides actionable tips showing the exact `/** @template-bind <...> */` or `/** @var Class<...> */` annotation to widen explicitly

### 5. Return-Only `@template` Declarations

When `allowReturnOnlyTemplates` is enabled (default), PHPStan's `method.templateTypeNotInParameter` and `function.templateTypeNotInParameter` errors are suppressed so factory methods like `Box::empty()` can declare `@template U` solely for `@template-bind` callers.

### 6. Persistent `@var` Enforcement

In TypePHP, `/** @var list<int> $array */` remains active for the entire lexical scope until overridden by another `@var` or cleared with `unset($array)`. Enabled by default (`persistentVar: true`), `PersistentVarRule` enforces that contract across:

- Reassignments (`$array = 'not_a_list'`) and reference assignments (`$array = &$other`)
- Compound assignments (`+=`, `.=`, `??=`, etc.) and increments/decrements (`++`, `--`)
- Destructuring (`[$a, $b] = ...`, `list($a, $b) = ...`, nested/associative keys)
- Array/list/shape dimension writes (including extra keys on sealed shapes) and `object{...}` property writes
- `unset()` on required shape keys/properties, `list`, `non-empty-list`, and `non-empty-array`
- Lexical scoping (`if`/`elseif`/`else`/`try`/`catch`/loops) and `Closure` `use ($x)` captures

Set `persistentVar: false` if you prefer PHPStan's default one-shot `@var` narrowing behavior.

## Configuration

All features are enabled by default except `respectTypePhpIgnore`. Override any flag in your `phpstan.neon`:

```neon
parameters:
    typephp:
        annotatedNew: true
        templateBind: true
        singleArgKeyValueShorthand: true
        allowReturnOnlyTemplates: true
        strictTemplateInference: true
        strictInstanceTemplateLocking: true
        typestateAliasing: true
        persistentVar: true
        respectTypePhpIgnore: false
```

| Option | Default | Description |
| --- | --- | --- |
| `annotatedNew` | `true` | Enable inline and local-assignment `@var` handling on `new` expressions. |
| `templateBind` | `true` | Enable `@template-bind` resolution, rules, and `@template-bind`-on-`new` rejection. |
| `singleArgKeyValueShorthand` | `true` | Expand `Map<V>` to `Map<DefaultKey, V>` for 2-template key-value generics. |
| `allowReturnOnlyTemplates` | `true` | Suppress `method.templateTypeNotInParameter` and `function.templateTypeNotInParameter` (requires `templateBind: true`). |
| `strictTemplateInference` | `true` | Enforce TypePHP's non-widening first-argument template inference. |
| `strictInstanceTemplateLocking` | `true` | Enforce lazy first-call class-template locking on unannotated local generic `new` instances, object-handle aliases, and fluent chained instantiations. |
| `typestateAliasing` | `true` | Track `@phpstan-self-out` transitions across aliased local variables for `argument.type`, `return.type`, and `assign.propertyType` (suppressing stale-alias false positives and catching reversed-alias unsoundness). |
| `persistentVar` | `true` | Enforce lexical-scope persistence on local `@var` annotations across subsequent mutations and `unset()`. |
| `respectTypePhpIgnore` | `false` | Skip annotations marked with `@typephp-ignore` / `@typephp-disable`. Kept `false` by default so runtime-ignored hot paths can still be verified statically. |

## Error Identifiers

| Identifier | Description |
| --- | --- |
| `typephp.annotatedNew.unresolvableType` | Inline `@var` type on `new` could not be resolved. |
| `typephp.annotatedNew.classMismatch` | Inline `@var` type is incompatible with the instantiated class. |
| `typephp.annotatedNew.notGeneric` | Inline `@var` supplies generic arguments for a non-generic class/interface. |
| `typephp.annotatedNew.templateCount` | Wrong number of generic type arguments in inline `@var`. |
| `typephp.annotatedNew.unknownClass` | Unknown class referenced inside an inline `@var` generic argument. |
| `typephp.annotatedNew.templateBound` | Inline `@var` type argument violates a template upper bound / F-bound. |
| `typephp.annotatedNew.argument` | Constructor argument violates a template bound by `@var`. |
| `typephp.annotatedNew.assign` | Outer local-assignment `@var` is incompatible with an inner inline `@var` on `new`. |
| `typephp.templateBind.syntax` | Malformed `@template-bind` syntax (missing/empty/unclosed `<...>` or invalid type). |
| `typephp.templateBind.notGeneric` | `@template-bind` applied to a callee without `@template` parameters. |
| `typephp.templateBind.tooManyTypes` | More `@template-bind` arguments than declared `@template` parameters. |
| `typephp.templateBind.unresolvableType` | A `@template-bind` type argument could not be resolved. |
| `typephp.templateBind.unknownClass` | Unknown class referenced inside `@template-bind`. |
| `typephp.templateBind.bound` | `@template-bind` type argument violates an upper bound, F-bound, or cross-template bound. |
| `typephp.templateBind.argument` | Call argument violates a template bound by `@template-bind` (or a locked omitted default). |
| `typephp.templateBind.onNew` | `@template-bind` used on `new` instead of inline `/** @var Class<...> */`. |
| `typephp.templateInference.argument` | Argument conflicts with TypePHP's strict first-argument template inference. |
| `typephp.instanceTemplate.argument` | Instance method argument conflicts with a class template locked on an earlier call on the same unannotated generic `new` instance. |
| `typephp.typestate.argument` | Call argument conflicts with a `@phpstan-self-out` transition performed through an alias (missed by PHPStan's variable-name tracking). |
| `typephp.typestate.return` | Return value conflicts with a `@phpstan-self-out` transition performed through an alias. |
| `typephp.typestate.propertyAssign` | Property assignment conflicts with a `@phpstan-self-out` transition performed through an alias. |
| `typephp.persistentVar.assign` | Subsequent assignment, compound op, inc/dec, destructuring, dim write, or object-shape write violates an active persistent `@var`. |
| `typephp.persistentVar.unset` | `unset()` violates an active persistent `@var` (e.g. required shape key/property, `list`, or `non-empty-*`). |

## Known Limitations

- **Closure parameter inference on nullsafe & variable callables**: For `FuncCall`, `MethodCall`, and `StaticCall`, `TemplateBindParameterClosureTypeExtension` narrows untyped closure/arrow-function parameters directly from `@template-bind` (including `*` wildcards inferred from non-closure arguments and locked omitted defaults). PHPStan's `ParameterClosureTypeExtension` hooks are not invoked for `NullsafeMethodCall` (`$obj?->apply(fn ($x) => ...)`) or variable callable invocations (`$fn(fn ($x) => ...)`).
- **Inline closure `@template` docblocks**: PHPStan does not parse `@template` tags attached directly to closure expressions and use typed `callable<T>(T): U` annotations or invokable `__invoke` classes instead.

## Development

```bash
vendor/bin/pint --test    # Check PSR-12 code style
vendor/bin/phpstan        # Run PHPStan level max + strict + deprecation rules
vendor/bin/pest           # Run Unit, Type, Rule, Feature, and Parity tests
```

Or run your local QA shortcut:

```bash
composer qa
```

## License

MIT
