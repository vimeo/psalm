# Configuration

Psalm uses an XML config file (by default, `psalm.xml`). A barebones example looks like this:

```xml
<?xml version="1.0"?>
<psalm>
    <projectFiles>
        <directory name="src" />
    </projectFiles>
</psalm>
```

Configuration file may be split into several files using [XInclude](https://www.w3.org/TR/xinclude/) tags (c.f. previous example):
#### psalm.xml
```xml
<?xml version="1.0"?>
<psalm
    xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
    xmlns="https://getpsalm.org/schema/config"
    xsi:schemaLocation="https://getpsalm.org/schema/config vendor/vimeo/psalm/config.xsd"
    xmlns:xi="http://www.w3.org/2001/XInclude"
>
    <xi:include href="files.xml"/>
</psalm>
```
#### files.xml
```xml
<?xml version="1.0" encoding="UTF-8"?>
<projectFiles xmlns="https://getpsalm.org/schema/config">
    <file name="Bar.php" />
    <file name="Bat.php" />
</projectFiles>
```

## Keep the configuration private

`psalm.xml` lists the layout of your code, and a [baseline](dealing_with_code_issues.md#using-a-baseline-file) lists the issues Psalm found, with taint analysis the places that are vulnerable. Don't leave them where a web server serves them (the document root of a web project):

```nginx
location ~ /(psalm.*|.*baseline.*)\.xml$ {
    deny all;
}
```

## Different configuration file

You can also create a different configuration file, then run Psalm with:
```bash
vendor/bin/psalm --config=other-psalm-config.xml
```

## Optional &lt;psalm /&gt; attributes

### Coding style

#### errorLevel

```xml
<psalm
  errorLevel="[int]"
/>
```
This corresponds to Psalm‘s [error-detection level](error_levels.md).

#### reportMixedIssues

```xml
<psalm
  reportMixedIssues="[bool]"
/>
```
Setting this to `"false"` hides all issues with `Mixed` types in Psalm’s output. If not given, this defaults to `"false"` when `errorLevel` is 3 or higher, and `"true"` when the error level is 1 or 2.

`"true"` only stops Psalm from hiding them: above level 2 they are reported as `info`, so give the issue the error level you want in `<issueHandlers>`. For a `mixed` value passed to `strtolower()` (`MixedArgument`; `MixedAssignment` behaves the same):

```xml
<psalm errorLevel="1" />                                  <!-- MixedArgument: error -->
<psalm errorLevel="2" />                                  <!-- MixedArgument: info -->
<psalm errorLevel="5" />                                  <!-- nothing -->
<psalm errorLevel="5" reportMixedIssues="true" />         <!-- MixedArgument: info -->
<psalm errorLevel="5" reportMixedIssues="true">           <!-- MixedArgument: error -->
  <issueHandlers><MixedArgument errorLevel="error" /></issueHandlers>
</psalm>
<psalm errorLevel="5" reportMixedIssues="false">          <!-- nothing, even with the handler -->
  <issueHandlers><MixedArgument errorLevel="error" /></issueHandlers>
</psalm>
<psalm errorLevel="1" reportMixedIssues="false" />        <!-- nothing -->
```

#### totallyTyped

\(Deprecated\) This setting has been replaced by `reportMixedIssues` which is automatically enabled when `errorLevel` is 1.

#### resolveFromConfigFile

```xml
<psalm
  resolveFromConfigFile="[bool]"
/>
```
If this is enabled (the default), relative directories mentioned in the config file will be resolved relative to the location
of the config file. If it is disabled, they will be resolved relative to the working directory of the Psalm process.

New versions of Psalm enable this option when generating config files. Older versions did not include it.

#### useDocblockTypes

```xml
<psalm
  useDocblockTypes="[bool]"
>
```
Whether or not to use types as defined in docblocks. Defaults to `true`.

#### useDocblockPropertyTypes

```xml
<psalm
  useDocblockPropertyTypes="[bool]"
>
```
If not using all docblock types, you can still use docblock property types. Defaults to `false` (though only relevant if `useDocblockTypes` is `false`).

#### docblockPropertyTypesSealProperties

```xml
<psalm
  docblockPropertyTypesSealProperties="[bool]"
>
```
Whether using @property in class docblocks should imply @psalm-seal-properties. Defaults to `true`.

#### usePhpDocMethodsWithoutMagicCall

```xml
<psalm
  usePhpDocMethodsWithoutMagicCall="[bool]"
>
```
The PHPDoc `@method` annotation normally only applies to classes with a `__call` method. Setting this to `true` allows you to use the `@method` annotation to override inherited method return types. Defaults to `false`.

#### usePhpDocPropertiesWithoutMagicCall

```xml
<psalm
  usePhpDocPropertiesWithoutMagicCall="[bool]"
>
```
The PHPDoc `@property`, `@property-read` and `@property-write` annotations normally only apply to classes with `__get`/`__set` methods, with `#[AllowDynamicProperties]`, or that extend `ArrayObject` or `ArrayIterator` (Psalm doesn't check that the object is created with `ARRAY_AS_PROPS`). Setting this to `true` allows you to use the `@property`, `@property-read` and `@property-write` annotations to override property existence checks and resulting property types. Defaults to `false`.

#### disableVarParsing

```xml
<psalm
  disableVarParsing="[bool]"
/>
```

Disables parsing of `@var` PHPDocs everywhere except for properties. Setting this to `true` can remove many false positives due to outdated `@var` annotations, used before integrations of Psalm generics and proper typing, enforcing Single Source Of Truth principles. Defaults to `false`.

#### strictBinaryOperands

```xml
<psalm
  strictBinaryOperands="[bool]"
>
```
If true we force strict typing on numerical and string operations (see https://github.com/vimeo/psalm/issues/24). Defaults to `true`.

#### allowBoolToLiteralBoolComparison

```xml
<psalm
  allowBoolToLiteralBoolComparison="[bool]"
>
```

If false, disallows comparing a boolean to a literal boolean (mostly a codestyle rule, not a bug detection rule; see [RedundantIdentityWithTrue](https://psalm.dev/docs/running_psalm/issues/RedundantIdentityWithTrue/)). Defaults to `true`.

#### strictNullableComparison

```xml
<psalm
  strictNullableComparison="[bool]"
>
```

If true, `<`, `>`, `<=` and `>=` report [PossiblyNullOperand](https://psalm.dev/docs/running_psalm/issues/PossiblyNullOperand/) (or [NullOperand](https://psalm.dev/docs/running_psalm/issues/NullOperand/)) for an operand that can be `null`, so the `null` case has to be handled explicitly. Defaults to `false`.

#### rememberPropertyAssignmentsAfterCall

```xml
<psalm
  rememberPropertyAssignmentsAfterCall="[bool]"
>
```
Setting this to `false` means that function calls will cause Psalm to forget what it knew about object properties within the scope of the function it's currently analysing, unless the callee can't write them (see [property refinements after calls](../annotating_code/purity_model.md#property-refinements-after-calls)). This duplicates functionality that Hack has. Defaults to `true`.

#### allowStringToStandInForClass

```xml
<psalm
  allowStringToStandInForClass="[bool]"
>
```
When `true`, string literals naming existing, compatible classes are accepted in `class-string`
arguments and return values, dynamic class expressions, and comparisons against class strings.
When `false`, prefer `Foo\Bar::class` to a literal class name. Class expressions and
comparisons emit `InvalidStringClass`; type-checked class-string arguments and returns
emit the usual type diagnostics. Ordinary strings outside class-name contexts are unaffected.
Defaults to `false`.

#### disableSuppressAll

```xml
<psalm
  disableSuppressAll="[bool]"
>
```
When `true`, disables wildcard suppression of all issues with `@psalm-suppress all`. Defaults to `true`.

#### memoizeMethodCallResults

```xml
<psalm
  memoizeMethodCallResults="[bool]"
>
```
When `true`, Psalm assumes that calling a method without arguments again on the same variable returns what the first call returned, whatever the method does. Defaults to `false`.

Psalm already remembers the result for methods that can't change their object: methods of [immutable](../annotating_code/supported_annotations.md#psalm-immutable) classes, methods annotated `@psalm-capabilities read-props` (see the [purity model](../annotating_code/purity_model.md)), and private or final methods whose body doesn't write properties. It forgets that result after a call that may change the object. With `rememberPropertyAssignmentsAfterCall="false"`, it remembers results for immutable classes only. This option adds every other method, without checking what it does:

```php
<?php
class User {
    public function __construct(private ?string $email) {}
    public function getEmail(): ?string { return $this->email; }
}

function send(User $user): string {
    if ($user->getEmail() !== null) {
        return $user->getEmail(); // NullableReturnStatement, no issue with memoizeMethodCallResults="true"
    }
    return '';
}
```

It is off by default because it hides real bugs: Psalm reuses the first result even when the method returns something else on each call.

```php
<?php
class Queue {
    /** @var list<string> */
    private array $items = [];
    public function pop(): ?string { return array_pop($this->items); }
}

function take(Queue $queue): string {
    if ($queue->pop() !== null) {
        return $queue->pop(); // can return null, but no issue with memoizeMethodCallResults="true"
    }
    return '';
}
```

Like the results Psalm remembers by default, these are forgotten after a call in between that may change the object.

Prefer making `User` final or annotating `getEmail()` with `@psalm-capabilities read-props`: Psalm then remembers its result without this option. Enable it for a codebase with many such getters you can't annotate, if you accept the missed issues.

#### hoistConstants

```xml
<psalm
  hoistConstants="[bool]"
>
```
When `true`, constants defined in a function in a file are assumed to be available when requiring that file, and not just when calling that function, and constants declared with `const` are assumed to be available from the start of their file, so code that uses one before its declaration isn't reported. Defaults to `false` (i.e. constants defined in functions will *only* be available for use when that function is called, and a `const` only from its declaration on)

#### addParamDefaultToDocblockType

```xml
<psalm
  addParamDefaultToDocblockType="[bool]"
>
```
Occasionally a param default will not match up with the docblock type. By default, Psalm emits an issue. Setting this flag to `true` causes it to expand the param type to include the param default. Defaults to `false`.

#### checkForThrowsDocblock
```xml
<psalm
  checkForThrowsDocblock="[bool]"
>
```
When `true`, Psalm will check that the developer has supplied `@throws` docblocks for every exception thrown in a given function or method. Defaults to `false`.

#### checkForThrowsInGlobalScope
```xml
<psalm
  checkForThrowsInGlobalScope="[bool]"
>
```
When `true`, Psalm will check that the developer has caught every exception in global scope. Defaults to `false`.

#### ignoreInternalFunctionFalseReturn

```xml
<psalm
  ignoreInternalFunctionFalseReturn="[bool]"
>
```
When `true`, Psalm ignores possibly-false issues stemming from return values of internal functions (like `preg_split`) that may return false, but do so rarely. Defaults to `false`.

#### ignoreInternalFunctionNullReturn

```xml
<psalm
  ignoreInternalFunctionNullReturn="[bool]"
>
```
When `true`, Psalm ignores possibly-null issues stemming from return values of internal array functions (like `current`) that may return null, but do so rarely. Defaults to `false`.

#### inferPropertyTypesFromConstructor

```xml
<psalm
  inferPropertyTypesFromConstructor="[bool]"
>
```
When `true`, Psalm infers property types from assignments seen in straightforward constructors. Defaults to `true`.

#### findUnusedVariablesAndParams
```xml
<psalm
  findUnusedVariablesAndParams="[bool]"
>
```
When `true`, Psalm will attempt to find all unused variables and parameters, the equivalent of running with `--find-unused-variables`. Defaults to the value of `findUnusedCode`.

Set it to `false` to look for the other unused code only. `--find-unused-variables` and `--find-unused-code` on the command line still report them.

```php
<?php // findUnusedCode="true" findUnusedVariablesAndParams="false"

function f(int $a): int {
    $unused = 5; // no issue
    return $a;
}

final class Unused {} // UnusedClass
```

#### findUnusedCode
```xml
<psalm
  findUnusedCode="[bool]"
>
```
When `true`, Psalm will attempt to find all unused code (including unused variables, unless `findUnusedVariablesAndParams="false"`), the equivalent of running with `--find-unused-code`. Defaults to `true`.

Unused-code detection is based on a graph of references between code elements, resolved by reachability from the program's entry points (the public API, top-level code, free functions, and code outside of the project directories). As a result, a class, method, property or constant that is referenced only by other unused code — including cycles of otherwise unreferenced code — is reported as unused. Suppressing an unused-code issue (e.g. `@psalm-suppress UnusedClass`) only silences the report for that symbol; it does not turn the symbol into an entry point, so code that only it references is still reported.

This is enabled by default since Psalm 6, so unused code issues are reported even without passing `--find-unused-code` (or `--find-dead-code`). Set `findUnusedCode="false"` to turn it off.

#### markAllNonInternalCodeAsApi
```xml
<psalm
  markAllNonInternalCodeAsApi="[bool]"
>
```
**For libraries only.** When `true`, unused-code detection treats every class that isn't marked `@internal` or `@psalm-internal` as if it were marked [`@api`](../annotating_code/supported_annotations.md#api-psalm-api), except for its members that are marked internal. Other checks, like `ClassMustBeFinal`, are not affected. Defaults to `false`.

```php
<?php // findUnusedCode="true" markAllNonInternalCodeAsApi="true"
namespace Lib;

class Client {                           // ClassMustBeFinal, but no UnusedClass
    public function send(): void {       // no issue
        $this->encode();
    }
    private function encode(): void {}   // no issue, used by an API method
    private function unused(): void {}   // UnusedMethod
    /** @internal */
    public function reset(): void {}     // PossiblyUnusedMethod
}

/** @internal */
final class Helper {}                    // UnusedClass
```

The code the library doesn't ship, such as its tests, [is internal](../annotating_code/supported_annotations.md#psalm-internal) without the annotation.

**This breaks unused-code detection for internal code that isn't marked `@internal`**: Psalm treats it as public API, so it is never reported as unused, and neither is any code that only it uses. Mark every class and member that isn't meant for users of the library with `@internal` (or `@psalm-internal`) before enabling this.

Don't enable it in applications: almost all of their code is internal, so it would turn off most of unused-code detection. Code that a framework calls (controllers, commands, …) is already marked as used by the framework's Psalm plugin; mark any other such code with `@api` instead.

#### forceJit
```xml
<psalm
  forceJit="[bool]"
>
```
When `true`, Psalm will enable JIT acceleration and exit immediately if it cannot be enabled, the equivalent of running with `--force-jit`. When `false` (default), Psalm runs without JIT.

#### noCache
```xml
<psalm
  noCache="[bool]"
>
```
When `true`, Psalm will disable usage of the cache, the equivalent of running with `--no-cache`. Defaults to `false`.

#### arrayCache
```xml
<psalm
  arrayCache="[bool]"
>
```
When `false`, Psalm will disable usage of the array cache. 

The array cache is used together with the file cache to avoid re-loading cache entries when re-scanning the same file, which offers a nice performance improvement.

Defaults to `true`.

#### disallowLiteralKeysOnUnshapedArrays
```xml
<psalm
  disallowLiteralKeysOnUnshapedArrays="[bool]"
>
```
When `true`, Psalm will emit issues when using literal keys on unshaped arrays (useful to enforce usage of shaped arrays). Defaults to `false`.

#### allFunctionsGlobal
```xml
<psalm
  allFunctionsGlobal="[bool]"
>
```
When `true`, Psalm will treat all functions declared in scanned files as available to all files, even if they aren't loaded by the Composer autoloader (useful for legacy codebases which make heavy use of `require`/`include`, instead of Composer's autoloader). Defaults to `false`.

#### allConstantsGlobal
```xml
<psalm
  allConstantsGlobal="[bool]"
>
```

When `true`, Psalm will treat all constants declared in scanned files as available to all files, even if they aren't loaded by the Composer autoloader (useful for legacy codebases which make heavy use of `require`/`include`, instead of Composer's autoloader). Defaults to `false`. The constants of a namespace (`namespace Lib; const LIMIT = 5;`) are available to all files either way.

#### findUnusedPsalmSuppress
```xml
<psalm
  findUnusedPsalmSuppress="[bool]"
>
```
When `true`, Psalm will report all `@psalm-suppress` annotations that aren't used, the equivalent of running with `--find-unused-psalm-suppress`. Defaults to `false`.

#### ensureArrayStringOffsetsExist
```xml
<psalm
  ensureArrayStringOffsetsExist="[bool]"
>
```
When `true`, Psalm will complain when referencing an explicit string offset on an array e.g. `$arr['foo']` without a user first asserting that it exists (either via an `isset` check or via an object-like array). Defaults to `false`.

#### ensureArrayIntOffsetsExist
```xml
<psalm
  ensureArrayIntOffsetsExist="[bool]"
>
```
When `true`, Psalm will complain when referencing an explicit integer offset on an array e.g. `$arr[7]` without a user first asserting that it exists (either via an `isset` check or via an object-like array). Defaults to `false`.

#### reportUnsafeArrayStringKeyCasting
```xml
<psalm
  reportUnsafeArrayStringKeyCasting="[bool]"
>
```
PHP casts a string key like `"12"` to an int, so the keys of an `array<string, T>` may be ints. When `true`, Psalm reads such a key as `int|non-decimal-int-string`, like PHPStan's `reportUnsafeArrayStringKeyCasting: detect`. Defaults to `false`.

```php
<?php
declare(strict_types=1);

/** @param array<string, int> $scores */
function printNames(array $scores): void {
    foreach ($scores as $name => $_score) {
        echo strtoupper($name); // PossiblyInvalidArgument: $name is int|non-decimal-int-string
    }
}
```

An int offset may then be read, and a list is still no array with string keys. A template bound to the keys (`@return list<TKey>`) takes them as `string`:

```php
<?php
/**
 * @template TKey of array-key
 * @param array<TKey, mixed> $a
 * @return list<TKey>
 */
function keys(array $a): array { return array_keys($a); }

/** @param array<string, int> $scores */
function printNames(array $scores): void {}

/**
 * @param array<string, int> $scores
 * @param list<int> $list
 */
function check(array $scores, array $list): void {
    $fifth = $scores[5] ?? 0; // no issue
    printNames($list); // InvalidArgument
    $keys = array_keys($scores); // list<int|non-decimal-int-string>
    $templated = keys($scores); // list<string>
}
```

#### ensureStringOffsetsExist
```xml
<psalm
  ensureStringOffsetsExist="[bool]"
>
```
When `true`, Psalm will complain when reading an explicit integer offset of a string that may be empty, e.g. `$str[0]`, without a user first asserting that it is not empty (e.g. `isset($str[0])` or `$str !== ''`). Defaults to `false`.

#### strictOptionalCallableParams
```xml
<psalm
  strictOptionalCallableParams="[bool]"
>
```
When `true`, a callable whose parameter is required is not accepted where a `callable` type declares that parameter optional (`callable(string=): string`), because the receiver may call it without the argument. Defaults to `false`.

```php
/** @param callable(string=): string $c */
function map(callable $c): string { return $c(); }

map(fn(string $a): string => $a); // InvalidArgument
map(fn(string $a = "d"): string => $a); // no issue
```

#### ensureOverrideAttribute
```xml
<psalm
  ensureOverrideAttribute="[bool]"
>
```
When `true`, Psalm will report class and interface methods that override a method on a parent, but do not have an `Override` attribute. Defaults to `true`.

#### suggestPurityAnnotations
```xml
<psalm
  suggestPurityAnnotations="[bool]"
>
```
When `true`, Psalm will report code that could carry a purity annotation: [MissingPureAnnotation](issues/MissingPureAnnotation.md), [MissingImmutableAnnotation](issues/MissingImmutableAnnotation.md), [MissingAbstractPureAnnotation](issues/MissingAbstractPureAnnotation.md) and [MissingInterfaceImmutableAnnotation](issues/MissingInterfaceImmutableAnnotation.md). Defaults to `false`. Running `psalm --alter --issues=MissingPureAnnotation` or `--issues=MissingImmutableAnnotation` turns it on for that run. Capability checks (`ImpureFunctionCall` and the like) compare a call with what the callee declares, whatever this is set to.

#### reportMissingIterableValueType
```xml
<psalm
  reportMissingIterableValueType="[bool]"
>
```
When `true`, Psalm will report the declared types that have an `array`, a `list` or an `iterable` without the type of its values ([MissingIterableValueType](issues/MissingIterableValueType.md)). Defaults to `false`. How Psalm reads these types does not change.

#### assumeGettersMutationFree
```xml
<psalm
  assumeGettersMutationFree="[bool]"
>
```
When `true`, a method with no purity annotation whose body is `return $this->property;` (of a property with a type) is taken as mutation-free, so it can be called from a `@psalm-pure` function or a mutation-free method. Set it to `false` to take such a method as any other method without an annotation (it needs `@psalm-pure`, `@psalm-mutation-free` or `@psalm-capabilities` to be called from there), for example when the classes you call may change their getters. Defaults to `true`.

```php
<?php

final class Lib
{
    private string $name = '';

    public function getName(): string
    {
        return $this->name;
    }
}

/** @psalm-pure */
function name(Lib $lib): string
{
    return $lib->getName(); // no issue; ImpureMethodCall with assumeGettersMutationFree="false"
}
```

#### loadLibraryStubs
```xml
<psalm
  loadLibraryStubs="[bool]"
>
```
When `true`, Psalm loads the stubs it ships for the libraries your code uses (in `stubs/libraries`), which declare how their methods pass taints along and what they may do (their [capabilities](../annotating_code/purity_model.md)). A stub is only loaded when the scan finds one of the classes it declares, or the scanned code (e.g. the files your autoloader includes) declares one of its functions, and it only refines what it declares of them. A stub targeting a specific major version is skipped when the project's `installed.json` or `composer.lock` declares a different major version of that package. Defaults to `true`.

#### loadLibraryPlugins
```xml
<psalm
  loadLibraryPlugins="[bool]"
>
```
When `true`, Psalm enables these plugins without listing them in [`<plugins>`](plugins/using_plugins.md). Defaults to `true`.

| Plugin | Enabled when |
|---|---|
| `psalm/plugin-phpunit` | `composer.json` requires `phpunit/phpunit` |
| `psalm/plugin-mockery` | `composer.json` requires `mockery/mockery` |
| `psalm/plugin-symfony` | `composer.json` requires a Symfony package (`symfony/*`) other than a polyfill |
| `psalm/plugin-laravel` | `composer.json` requires `laravel/framework` or `orchestra/testbench` |
| `weirdan/doctrine-psalm-plugin` | `composer.json` requires `doctrine/orm`, `doctrine/dbal`, `doctrine/collections` or `doctrine/persistence` |
| the plugin of `webmozart/assert` (2.4 and later) | `webmozart/assert` is installed |

Psalm itself requires these plugins, so they don't need installing.

#### phpVersion
```xml
<psalm
  phpVersion="[string]"
>
```
Set the php version Psalm should assume when checking and/or fixing the project. If this attribute is not set, Psalm uses the declaration in `composer.json` if one is present. It will check against the earliest version of PHP that satisfies the declared `php` dependency. If `composer.json` has no `php` requirement, Psalm uses the version set in `config.platform.php`:

```json
{"require": {"php": "^8.1"}, "config": {"platform": {"php": "8.3.0"}}} // 8.1
{"config": {"platform": {"php": "8.3.0"}}} // 8.3
```

This can be overridden on the command-line using the `--php-version=` flag which takes the highest precedence over both the `phpVersion` setting and the version derived from `composer.json`.

The version applies to the files of `projectFiles`. Psalm reads the other files of a `vendor` directory in the newest PHP version it supports, since an installed package may need a newer version than the oldest one the project supports:

```php
<?php // phpVersion="7.4"
// vendor/lib/Level.php: enum Level { case Low; }  // no issue, Level exists
// src/Level.php:        enum Level { case Low; }  // ParseError
```

Psalm reads the `composer.json` next to the config file, or else the nearest one above it. The plugins and the extensions of the project come from the same file:

```
composer.json      {"require": {"php": "^8.1"}}
build/psalm.xml    PHP 8.1
```

#### skipChecksOnUnresolvableIncludes
```xml
<psalm
  skipChecksOnUnresolvableIncludes="[bool]"
>
```

When `true`, Psalm will skip checking classes, variables and functions after it comes across an `include` or `require` it cannot resolve. This allows code to reference functions and classes unknown to Psalm.

This defaults to `false`.

#### sealAllMethods

```xml
<psalm
  sealAllMethods="[bool]"
>
```

When `true`, Psalm will treat all classes as if they had sealed methods, meaning that if you implement the magic method `__call`, you also have to add `@method` for each magic method. Defaults to true.

#### sealAllProperties

```xml
<psalm
  sealAllProperties="[bool]"
>
```

When `true`, Psalm will treat all classes as if they had sealed properties, meaning that Psalm will disallow getting and setting any properties not contained in a list of `@property` (or `@property-read`/`@property-write`) annotations and not explicitly defined as a `property`. A class with `#[AllowDynamicProperties]` is not sealed by this setting. Defaults to true.

#### runTaintAnalysis

```xml
<psalm
  runTaintAnalysis="[bool]"
>
```

When `true` (the default), Psalm will run [Taint Analysis](../security_analysis/index.md) on your codebase. This config is the same as if you were running Psalm with `--taint-analysis`. `--no-taint-analysis` turns it off for one run.

#### reportInfo

```xml
<psalm
  reportInfo="[bool]"
>
```

When `false`, Psalm will not consider issue at lower level than `errorLevel` as `info` (they will be suppressed instead). This can be a big improvement in analysis time for big projects. However, this config will prevent Psalm to count or suggest fixes for suppressed issue

#### allowNamedArgumentCalls

```xml
<psalm
  allowNamedArgumentCalls="[bool]"
>
```

When `false`, Psalm will not report `ParamNameMismatch` issues in your code anymore. This does not replace the use of individual `@no-named-arguments` to prevent external access to a library's method or to reduce the type to a `list` when using variadics

#### allowInternalNamedArgumentCalls

```xml
<psalm
  allowInternalNamedArgumentCalls="[bool]"
>
```

When `false`, Psalm reports `NamedArgumentNotAllowed` for calls with named arguments to `@internal` functions and methods, and no longer reports `ParamNameMismatch` for them. Defaults to `true`.

#### triggerErrorExits

```xml
<psalm
   triggerErrorExits="[string]"
>
```

Describe the behavior of trigger_error. `always` means it always exits, `never` means it never exits, `default` means it exits only for `E_USER_ERROR`. Default is `default`

### Running Psalm

#### autoloader
```xml
<psalm
  autoloader="[string]"
>
```
If your application registers one or more custom autoloaders, and/or declares universal constants/functions, this autoloader script will be executed by Psalm before scanning starts. Psalm always registers composer's autoloader by default.

To find the file of a class only a custom autoloader knows, Psalm runs that autoloader, and so the file. If the file calls `exit()`, Psalm stops with an error. Define what the file checks in the autoloader script:

```php
<?php
// lib/Child.php starts with: if (!defined('BASEPATH')) { exit; }
define('BASEPATH', __DIR__);

spl_autoload_register(static function (string $class): void {
    if (is_file(__DIR__ . "/lib/$class.php")) {
        require __DIR__ . "/lib/$class.php";
    }
});
```

A plugin that implements `ClassFilePathProviderInterface` can also give Psalm the path of the file, which is then not run.

#### throwExceptionOnError
```xml
<psalm
  throwExceptionOnError="[bool]"
>
```
Useful in testing, this makes Psalm throw a regular-old exception when it encounters an error. Defaults to `false`.

#### hideExternalErrors
```xml
<psalm
  hideExternalErrors="[bool]"
>
```
Whether or not to show issues in files that are used by your project files, but which are not included in `<projectFiles>`. Defaults to `false`.

#### hideAllErrorsExceptPassedFiles
```xml
<psalm
  hideAllErrorsExceptPassedFiles="[bool]"
>
```
Whether or not to report issues only for files that were passed explicitly as arguments in CLI. This means any files that are loaded with require/include will not report either, if not set in CLI. Useful if you want to only check errors in a single or selected files. Defaults to `false`.

#### cacheDirectory
```xml
<psalm
  cacheDirectory="[string]"
>
```
The directory used to store Psalm's cache data. Psalm creates it recursively when initializing the cache. When it is inside the `<projectFiles>` or `<extraFiles>` directories, Psalm doesn't look for files in it. See [Caching](caching.md) for what it holds and what Psalm deletes from it.

Except on Windows, the PHP process Psalm restarts in keeps the compiled code of Psalm in its `opcache` subdirectory (`opcache.file_cache`), unless the cache is off (`--no-cache`, `noCache`).

Defaults to `$XDG_CACHE_HOME/psalm`. If `$XDG_CACHE_HOME` is either not set or empty, `$HOME/.cache/psalm` is used (on Windows, `%HOMEDRIVE%%HOMEPATH%` is used when `$HOME` is not set). If no home directory is set, or it is not writable (for example `$HOME` is `/` or does not exist), `sys_get_temp_dir() . '/psalm'` is used.

#### allowFileIncludes
```xml
<psalm
  allowFileIncludes="[bool]"
>
```
Whether or not to allow `require`/`include` calls in your PHP. Defaults to `true`.

#### ignoreIncludeSideEffects
```xml
<psalm
  ignoreIncludeSideEffects="[bool]"
>
```
Whether or not to ignore side effects of includes.  

Ignoring include side effects can significantly speed up scans on legacy codebases, but changes to variables or variables defined inside of included files will not be visible to Psalm (functions, constants and classes will still be visible anyway, especially if the hoistConstants, allConstantsGlobal, allFunctionsGlobal configuration parameters are set to true).  

The variables that are set before the include count as used, and an empty array may have been filled by the included file.

Defaults to `false`.

#### respectIncludeOnce
```xml
<psalm
  respectIncludeOnce="[bool]"
>
```
Whether or not to process files after the first `require_once()` or `include_once()` call.  

By default, Psalm treats `require_once()` and `include_once()` calls as if they were `require()` or `include()` calls in an attempt to consider all possible permutations of file include order, except for files whose top-level code only declares functions and classes or includes other files.  Respecting `require_once()` and `include_once()` behavior can significantly speed up scans on codebases with circular `require_once()` or `include_once()` calls.  While potentially less comprehensive, this setting aims to more closely mimic PHP's runtime behavior.

Defaults to `false`.

#### serializer
```xml
<psalm
  serializer="['igbinary'|'default']"
>
```
Allows you to hard-code a serializer for Psalm to use when caching data. By default, Psalm uses `ext-igbinary` *if* the version is greater than or equal to 2.0.5, otherwise it defaults to PHP's built-in serializer. The value `default` means PHP's built-in serializer, not the automatic choice.

#### compressor
```xml
<psalm
  compressor="['auto'|'zstd'|'lz4'|'deflate'|'off']"
>
```
Allows you to hard-code a compressor for Psalm's cache. The default is `auto`: `ext-zstd` (version 0.15.0 or later) if it's enabled, otherwise `ext-zlib` deflate if it's enabled, otherwise no compression.
If the extension of the compressor you ask for is missing, Psalm warns and uses `auto`.
Each compressor has its own cache. A cache restored on another machine is only used if the PHP extensions, the project path and [the other inputs of the cache](caching.md#what-starts-a-new-cache) are the same too.

#### threads
```xml
<psalm
        threads="[int|auto|-int|int%]"
>
```
The number of threads Psalm will use, with the values of `--threads` on the command line: a number, `auto` (one per CPU Psalm may use, within a CPU limit of the container: the default), `-2` (two fewer than `auto`) or `50%` (half of `auto`). `-N` and `N%` keep a committed config right on every machine. It is overridden by `--threads` (except `--threads=auto`, which uses it) or `--debug` (which sets threads to 1) on the command line.

#### scanThreads
```xml
<psalm
        scanThreads="[int|auto|-int|int%]"
>
```
The number of threads Psalm will use during the scan phase (as opposed to the analysis phase, controlled by `threads`), with the same values as `threads`. It is overridden by `--scan-threads` or `--threads` (except `auto`, which uses it) or `--debug` (which sets threads to 1) on the command line.

#### maxStringLength
```xml
<psalm
  maxStringLength="1000"
>
```
This setting controls the maximum length of literal strings that will be transformed into a literal string type during Psalm analysis.
Strings longer than this value (by default 1000 bytes) will be transformed in a generic `non-empty-string` type, instead.
The type of `Foo::class` keeps the name of the class, whatever its length.

Please note that changing this setting might introduce unwanted side effects and those side effects won't be considered as bugs.

#### maxShapedArraySize
```xml
<psalm
  maxShapedArraySize="100"
>
```
This setting controls the maximum size of shaped arrays that will be transformed into a shaped `array{key1: "value", key2: T}` type during Psalm analysis.
Arrays bigger than this value (100 by default) will be transformed in a generic `non-empty-array` type, instead.

`cases()` of an enum with more cases than this is a `non-empty-list` of the enum, not a shape of its cases:
```php
enum Small { case A; case B; }
enum Big { /* 101 cases */ }

$small = Small::cases(); // list{enum(Small::A), enum(Small::B)}
$big = Big::cases(); // non-empty-list<Big>
```

A `count()` check on a list adds at most this many keys to its shape:
```php
/** @return list<int> */
function getList(): array {
    return [];
}
$c = getList();
assert(count($c) < 3);   // $c: list{0?: int, 1?: int}
$d = getList();
assert(count($d) < 500); // $d: list<int>
```

`array_merge()` and `array_replace()` also return a shape of up to this many keys when they add no item under a new int key,
and so does `array_fill()` with literal arguments.

`MissingPropertyType` and `--alter` suggest a shorter type for an array that holds more types than this, nested ones included:
```php
class A {
    private $small = ["a" => 1, "b" => 2];  // consider array{a: int, b: int}
    private $big = [1, 2, /* ... */ 300];   // consider list<int>
}
```

Please note that changing this setting might introduce unwanted side effects and those side effects won't be considered as bugs.

#### maxDisjointShapes
```xml
<psalm
  maxDisjointShapes="8"
>
```
This setting controls how many array shapes a union keeps apart, so that a check of one of their keys narrows it to the shapes it holds for:
```php
/** @param array{type: 'a', a: int}|array{type: 'b', b: string} $item */
function f(array $item): void {
    if ($item['type'] === 'a') {
        echo $item['a']; // $item: array{type: 'a', a: int}
    }
}
```
A union with more shapes than this (8 by default) combines them into one shape, whose keys hold the types of all of them. A higher value lets bigger tagged unions narrow, at the cost of analysis time.

#### longScanWarning
```xml
<psalm
  longScanWarning="10.0"
>
```

Specifies the maximum scan and analysis duration for individual files; files which take longer than the specified amount of seconds (as a floating point, so values smaller than one second are also accepted) will print out a warning to CLI (the scan will **not** be interrupted).  

Only used in multithreaded mode, defaults to 10 seconds.  

#### minTypeCoverage
```xml
<psalm
  minTypeCoverage="95"
>
```

Fails a full run whose [type coverage](command_line_usage.md#minimum-type-coverage) is below this percentage. By default there is no minimum.

#### restrictReturnTypes

```xml
<psalm
  restrictReturnTypes="true"
>
```

Emits `LessSpecificReturnType` when the declared return type is not as tight as
the inferred return type.

This code:
```php
function getOne(): int // declared type: int
{
    return 1; // inferred type: 1 (int literal)
}
```
Will give this error: `LessSpecificReturnType - The inferred return type '1' for
getOne is more specific than the declared return type 'int'`

To fix the error, you should specify the more specific type in the doc-block:
```php
/**
 * @return 1
 */
function getOne(): int
{
    return 1;
}
```

**Warning**: Forcing a tighter type is not always the best course of action and
may cause unexpected results. The following code is invalid with
`restrictReturnTypes="true"`:
```php
class StandardCar {
    /**
     * @return list{'motor', 'brakes', 'wheels'}
     */
    public function getSystems(): array {
        return ['motor', 'brakes', 'wheels'];
    }
}

class PremiumCar extends StandardCar {
    /**
     * @return list{'motor', 'brakes', 'wheels', 'rear parking sensor'}
     */
    public function getSystems(): array {
        return ['motor', 'brakes', 'wheels', 'rear parking sensor'];
    }
}
```
`ImplementedReturnTypeMismatch - The inherited return type 'list{'motor', 'brakes', 'wheels'}' for StandardCar::getSystems is different to the implemented return type for PremiumCar::getsystems 'list{'motor', 'brakes', 'wheels', 'rear parking sensor'}'`

#### findUnusedBaselineEntry

Emits [UnusedBaselineEntry](issues/UnusedBaselineEntry.md) when a baseline entry
is not being used to suppress an issue. Defaults to `true`.

#### allowAddBaselineEntries
```xml
<psalm
  allowAddBaselineEntries="false"
>
```
With `false`, the baseline can only shrink, so new issues have to be fixed. Defaults to `true`.
```
vendor/bin/psalm --set-baseline     # error, the baseline stays as it is
vendor/bin/psalm --update-baseline  # removes the fixed issues from the baseline
```

#### findUnusedIssueHandlerSuppression

Emits [UnusedIssueHandlerSuppression](issues/UnusedIssueHandlerSuppression.md) when a suppressed issue handler
is not being used to suppress an issue. Defaults to `true`.

## Project settings

#### &lt;projectFiles&gt;
Contains a list of all the directories that Psalm should inspect. You can also specify a set of files and folders to ignore with the `<ignoreFiles>` directive. Psalm fails to load the config when a listed file or directory does not exist. Add `allowMissingFiles="true"` to `<projectFiles>` or `<ignoreFiles>` to skip the paths that do not exist instead. The attribute only applies to the paths listed directly in the element that has it.
```xml
<projectFiles>
  <directory name="src" />
  <ignoreFiles>
    <directory name="src/Stubs" />
  </ignoreFiles>
  <ignoreFiles allowMissingFiles="true">
    <directory name="path-that-may-not-exist" />
  </ignoreFiles>
</projectFiles>
```

The `name` of a `<directory>` or `<file>` can contain `*`, which matches any part of a single file or directory name, and `**` as a whole path segment, which matches any number of nested directories. A pattern that matches nothing is a missing path. This works in `<projectFiles>`, `<extraFiles>`, `<ignoreFiles>` (also the one of `<taintAnalysis>`) and the `<errorLevel>` of an [issue handler](dealing_with_code_issues.md#config-suppression), not in other paths of the config such as `<stubs>` or `autoloader`.
```xml
<projectFiles>
  <directory name="src" />
  <ignoreFiles allowMissingFiles="true">
    <directory name="src/*/Generated" />  <!-- src/Foo/Generated, src/Bar/Generated -->
    <directory name="src/**/cache" />     <!-- src/cache, src/Foo/cache, src/Foo/Bar/cache -->
    <file name="src/**/*.tpl.php" />      <!-- src/a.tpl.php, src/Foo/b.tpl.php -->
    <directory name="src/[[]id]/*" />     <!-- src/[id]/Foo: beside a wildcard, write [ as [[] -->
  </ignoreFiles>
</projectFiles>
```

#### &lt;extraFiles&gt;
Optional. Same format as `<projectFiles>`. Directories Psalm should load but not inspect.

#### &lt;fileExtensions&gt;
Optional. A list of extensions to search over. See [Checking non-PHP files](checking_non_php_files.md) to understand how to extend this.

#### &lt;enableExtensions&gt;
Optional. Extensions the project uses besides those `composer.json` declares, so that [MissingExtensionRequirement](issues/MissingExtensionRequirement.md) doesn't report their use.
```xml
<enableExtensions>
  <extension name="decimal"/>
  <extension name="imagick"/>
  <extension name="pdo"/>
</enableExtensions>
```

#### &lt;disableExtensions&gt;
Deprecated, and ignored. Psalm loads the stub of an extension it has one for (`stubs/extensions`) when the code uses one of its classes, functions or constants (the language server loads all of them), whether or not `composer.json` requires the extension.

#### &lt;plugins&gt;
Optional. A list of `<plugin filename="path_to_plugin.php" />` entries. See the [Plugins](plugins/using_plugins.md) section for more information.

#### &lt;issueHandlers&gt;
Optional. If you don't want Psalm to complain about every single issue it finds, the issueHandler tag allows you to configure that. [Dealing with code issues](dealing_with_code_issues.md) tells you more.

#### &lt;unsuppressibleIssues&gt;
Optional. A list of issues that can't be suppressed: Psalm reports them as errors whatever `@psalm-suppress`, `<issueHandlers>`, the [error level](error_levels.md), `reportMixedIssues` and the baseline say.

```xml
<unsuppressibleIssues>
  <!-- every taint issue -->
  <issue name="TaintedInput" />
  <issue name="PossiblyNullReference" />
  <!-- an issue of a plugin -->
  <issue name="Vendor\Plugin\Issue\SomeIssue" />
  <!-- no security issue can be suppressed, but the baseline can still hold them -->
  <issue name="SecurityIssue" allowBaseline="true" />
</unsuppressibleIssues>
```

An entry names an issue, or a class or interface several issues extend, which makes all of them unsuppressible: `SecurityIssue` for every security issue (the taint issues, `WeakHash`, `WeakRandom`, `WeakCipher`, `InsecureCookie` and `XmlExternalEntity`), `TaintedInput` for every taint issue, `MixedIssue` for every `Mixed*` issue, `ClassIssue`, `MethodIssue`, `PropertyIssue`, `ArgumentIssue`, `FunctionIssue`, `ClassConstantIssue`, `VariableIssue`, `PluginIssue` for every issue of a plugin, or `CodeIssue` for every issue. An issue of a plugin is named by the fully qualified name of its class.

`@psalm-suppress TaintedInput` suppresses the taint issues all at once: it stops tracking taints in the function or the statement it annotates. If any taint issue is unsuppressible, it doesn't, and every taint issue found there is reported. `@psalm-suppress` of one taint issue (`TaintedHtml`) suppresses it [where it is reported](../security_analysis/index.md#suppressing), unless it is unsuppressible.

The issues are still only reported in the files of `<projectFiles>` that aren't ignored. A `@psalm-suppress` of an unsuppressible issue is never used, so [findUnusedPsalmSuppress](#findunusedpsalmsuppress) reports it, and a baseline entry for one is never used either: `--set-baseline` and `--update-baseline` leave them out, and [findUnusedBaselineEntry](#findunusedbaselineentry) reports those of an existing baseline.

An entry can keep one of the two ways open:

- `allowBaseline="true"`: `@psalm-suppress`, `<issueHandlers>`, the error level and `reportMixedIssues` don't hide the issues, but the baseline still holds them. Together with [`allowAddBaselineEntries="false"`](#allowaddbaselineentries), the issues already in the baseline stay there until they are fixed, and new ones are reported.
- `allowSuppressions="true"`: the baseline doesn't hold the issues, but `@psalm-suppress`, `<issueHandlers>`, the error level and `reportMixedIssues` still hide them.

An entry can't allow both.

#### &lt;mockClasses&gt;
Optional. Do you use mock classes in your tests? If you want Psalm to ignore them when checking files, include a fully-qualified path to the class with `<class name="Your\Namespace\ClassName" />`

#### &lt;universalObjectCrates&gt;
Optional. Do you have objects with properties that cannot be determined statically? If you want Psalm to treat all properties on a given classlike as mixed, include a fully-qualified path to the class with `<class name="Your\Namespace\ClassName" />`. By default, `stdClass` and `SimpleXMLElement` are configured to be universal object crates.

#### &lt;classesComparedByValue&gt;
Optional. PHP's `==` compares every pair of objects of the same class by value, where `===` checks whether both are the same object. List the classes and interfaces whose comparison by value is intended: [LooseEqualityComparison](issues/LooseEqualityComparison.md) isn't reported for `==` between two objects of them, their subclasses or their implementations. `DateTimeInterface`, `DateTimeZone`, `GMP` and `BcMath\Number` are always in the list. The classes don't have to be loadable when Psalm reads the config, and a class Psalm doesn't know (of an extension or a library it doesn't scan) counts by its name alone.

```xml
<classesComparedByValue>
  <class name="Money\Money" />
</classesComparedByValue>
```

#### &lt;stubs&gt;
Optional. If your codebase uses classes and functions that are not visible to Psalm via reflection
(e.g. if there are internal packages that your codebase relies on that are not available on the machine running Psalm),
you can use stub files. Used by PhpStorm (a popular IDE) and others, stubs provide a description of classes and
functions without the implementations.

You can find a list of stubs for common classes [here](https://github.com/JetBrains/phpstorm-stubs).
List out each file with `<file name="path/to/file.php" />`. In case classes to be tested use parent classes
or interfaces defined in a stub file, this stub should be configured with attribute `preloadClasses="true"`.

```xml
<stubs>
  <file name="path/to/file.php" />
  <file name="path/to/abstract-class.php" preloadClasses="true" />
</stubs>
```

A `<directory name="path/to/stubs" />` adds every `.php` and `.phpstub` file below it, in alphabetical order, and takes
the same `preloadClasses` attribute:

```xml
<stubs>
  <directory name="path/to/stubs" />
  <directory name="path/to/base-classes" preloadClasses="true" />
</stubs>
```

In a stub, a `@var` on a class constant is the type of the constant, as for a global constant, because the value in a stub is the one of the build it was written for:

```php
class Names {
    /** @var list<string> */
    const NAMES = ['a', 'b'];   // list<string>
    const FIXED = ['a', 'b'];   // list{'a', 'b'}
    /** @var int */
    const LIMIT = 10;           // int
    const OTHER = 10;           // 10
}
```

Stubs aren't analyzed, but the issues of their docblocks (e.g. `InvalidDocblock`) are reported, also for the stubs
plugins add, so that an annotation a stub gets wrong isn't silently dropped.

Psalm also ships stubs for some libraries, loaded when your code uses them (see [loadLibraryStubs](#loadlibrarystubs)).

Psalm also ships stubs for some extensions, loaded when your code uses them (see [disableExtensions](#disableextensions)).

#### &lt;ignoreExceptions&gt;
Optional. A list of exceptions to not report for `checkForThrowsDocblock` or `checkForThrowsInGlobalScope`. The `class` tag will make Psalm ignore only instances of the specified class, while `classAndDescendants` will make Psalm also ignore subclasses, and the classes that implement it if it is an interface. If an exception has `onlyGlobalScope` set to `true`, only `checkForThrowsInGlobalScope` is ignored for that exception, e.g.
```xml
<ignoreExceptions>
  <class name="fully\qualified\path\Exc" onlyGlobalScope="true" />
  <classAndDescendants name="fully\qualified\path\OtherExc" />
</ignoreExceptions>
```

#### &lt;globals&gt;
Optional. If your codebase uses global variables that are accessed with the `global` keyword, you can declare their type.  e.g.
```xml
<globals>
  <var name="globalVariableName" type="type" />
</globals>
```

In a function, `global` gives the variable this type, whatever the file scope assigned to it, unless an inline `@var` or a
`@global` tag of the function gives another:
```php
// <var name="x" type="int|null" />
$x = null;

function f(): void {
    global $x;
    $x ??= 1; // no issue
}
```

Some frameworks and libraries expose functionalities through e.g. `$GLOBALS[DB]->query($query)`.
The  following configuration declares custom types for super-globals (`$GLOBALS`, `$_GET`, ...).

```xml
<globals>
  <var name="GLOBALS" type="array{DB: MyVendor\DatabaseConnection, VIEW: MyVendor\TemplateView}" />
  <var name="_GET" type="array{data: array<string, string>}" />
</globals>
```

The example above declares global variables as shown below

- `$GLOBALS`
    - `DB` of type `MyVendor\DatabaseConnection`
    - `VIEW` of type `MyVendor\TemplateView`
- `$_GET`
    - `data` e.g. like `["id" => "123", "title" => "Nice"]`

#### &lt;forbiddenFunctions&gt;
Optional. Allows you to specify a list of functions and methods that should emit the [`ForbiddenCode`](issues/ForbiddenCode.md) issue type. A function is reported where it is called or made a first-class callable (`dd(...)`). A method is written `Class::method` and matches calls on that class and on its subclasses that inherit the method, `new` for `Class::__construct`, and first-class callables. A subclass that overrides the method needs its own entry. Calls Psalm cannot resolve to a declared method (`__call`, `[$object, 'method']()`, `call_user_func()`) are not reported. `message` replaces the default issue message.

```xml
<forbiddenFunctions>
  <function name="var_dump" />
  <function name="dd" message="Remove debugging calls." />
  <function name="Some\Class::evil" message="Use Some\Thing\Else::good() instead." />
</forbiddenFunctions>
```

#### &lt;forbiddenConstants&gt;
Optional. Allows you to specify a list of constants that should emit the [`ForbiddenCode`](issues/ForbiddenCode.md) issue type.

```xml
<forbiddenConstants>
  <constant name="FILTER_VALIDATE_URL" />
  <constant name="Some\Name\Space\LEGACY" />
</forbiddenConstants>
```

#### &lt;taintAnalysis&gt;
Optional. Settings of the [security analysis](../security_analysis/index.md):
- `<ignoreFiles>`: the files and directories whose taint paths are not reported (see
  [Ignoring files](../security_analysis/index.md#ignoring-files)).
- `<taints>`: custom taints, which the annotations can then name without a plugin registering them. Each can be added
  to aliases of built-in taints (`input`, `tainted`, `input_except_sleep`) with `<alias>`: a taint added to `input` is
  user input, which the built-in sources give (see
  [Custom taints declared in the configuration](../security_analysis/custom_taint_sources.md#custom-taints-declared-in-the-configuration)).

```xml
<taintAnalysis>
  <taints>
    <taint name="file_upload">
      <alias name="input" />
    </taint>
    <taint name="session_id" />
  </taints>
</taintAnalysis>
```

## Accessing Psalm configuration in plugins

Plugins can access or modify the global configuration in plugins using
[singleton Psalm\Config](https://github.com/vimeo/psalm/blob/master/src/Psalm/Config.php).

```php
$config = \Psalm\Config::getInstance();
if (!isset($config->globals['$GLOBALS'])) {
    $config->globals['$GLOBALS'] = 'array{data: array<string, string>}';
}
```
