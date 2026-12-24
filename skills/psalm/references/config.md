# psalm.xml

Every option: `docs/running_psalm/configuration.md`; the schema is `vendor/vimeo/psalm/config.xsd`.
Changing `psalm.xml` changes what is reported for the whole team: make the change the user asked for, or
propose one and explain it.

## Which files

| Element | Effect |
|---|---|
| `<projectFiles>` | analysed: issues are reported here |
| `<projectFiles><ignoreFiles>` | inside the project directories, but not analysed |
| `<extraFiles>` | scanned for classes and functions, never reported (e.g. a plugin directory) |
| Composer `autoload` and `vendor/` | scanned on demand, never reported |

Paths in `<projectFiles>`, `<extraFiles>`, `<ignoreFiles>` and an issue handler's `<errorLevel>` accept `*` and `**`
(`<directory name="src/**/cache"/>`). A path that doesn't exist fails the config load unless the element has
`allowMissingFiles="true"`.

A class Psalm can't find (`UndefinedClass` for code that exists) is usually outside both: check the Composer
autoloader (`composer dump-autoload`) or add the directory to `<extraFiles>`.

`UnanalyzedCode` means that Psalm stopped at the issue reported just before it, often the `UndefinedClass` of a
dependency that isn't installed: nothing is checked from there to the end of the function, or only to the end of the
statement when the message says so (a `return`, a `throw` or the last statement). A class whose parent or interface is
missing isn't checked either, nor is the body of a function with a missing class in the type of a parameter. Fix that issue,
then run Psalm again, as the code that wasn't checked may have issues of its own.

## Extensions

Code using a function or class of an extension `composer.json` doesn't declare is
`MissingExtensionRequirement`. Add the extension to `require` (`"ext-mbstring": "*"`), or to `suggest` when the
code checks `extension_loaded()`, or `instanceof` a class of the extension, first. An extension a declared one
requires (`libxml` for `dom`, `pdo` for `pdo_mysql`) needs no declaration.
In a monorepo, a file of a package takes the nearest `composer.json` above it: declare the extension in that one.

Psalm loads the precise stubs of an extension (`pdo`, `redis`, `mongodb`, `imagick`, …) when the code uses one
of its classes, functions or constants, whether or not `composer.json` requires it. `<enableExtensions>` declares
an extension `composer.json` doesn't, but `ext-*` in `composer.json` is the better fix: it is true for the project
anyway.

```xml
<enableExtensions>
    <extension name="redis"/>
</enableExtensions>
```

## Stubs and plugins

- `<stubs><file name="stubs/Legacy.phpstub"/></stubs>`: declarations Psalm should believe over the real code,
  e.g. a library without types. Stubs don't override classes inside `<projectFiles>`.
- Plugins add framework knowledge. Psalm ships the plugins of PHPUnit, Mockery, Symfony, Laravel, Doctrine
  and webmozart/assert and enables each when the project depends on its library (`loadLibraryPlugins`);
  `--debug` prints `Loaded plugin …` for each. Others: install with Composer, enable with
  `vendor/bin/psalm-plugin enable <package>`.

## Globals

`<globals><var name="x" type="int|null"/></globals>` declares the type of a global variable. In a function,
`global $x` gives `$x` that type, whatever the file scope assigned to it; an inline `@var` or a `@global` tag of
the function wins over it. At file scope, `$x` keeps the type it was assigned.

## Named arguments

`allowInternalNamedArgumentCalls="false"` reports named arguments in calls to `@internal` functions and methods
(`NamedArgumentNotAllowed`), so their parameters can be renamed: `ParamNameMismatch` isn't reported for them.
`@arguments-by-name` on one of them requires them instead.

## Classes compared by value

PHP's `==` compares every pair of objects of the same class by value.
`<classesComparedByValue><class name="Money\Money"/></classesComparedByValue>` lists the classes where that is intended,
with their subclasses and implementations: `LooseEqualityComparison` isn't reported for `==` between two of them,
nullable ones included (`$money == null` is reported). `DateTimeInterface`, `DateTimeZone`, `GMP` and
`BcMath\Number` are always listed.

## Forbidden functions and methods

`<forbiddenFunctions>` reports each call and first-class callable (`dd(...)`) of a listed function as `ForbiddenCode`. A method is written
`Class::method`; it matches calls on that class and on subclasses that inherit the method, `new` for
`Class::__construct`, and first-class callables. A subclass that overrides the method needs its own entry. `message`
replaces the default issue message. Calls Psalm cannot resolve to a declared method (`__call`, `call_user_func()`,
`[$object, 'method']()`) are not reported.

```xml
<forbiddenFunctions>
    <function name="dd" message="Remove debugging calls."/>
    <function name="Some\Class::evil" message="Use Some\Thing\Else::good() instead."/>
</forbiddenFunctions>
```

## Notable attributes of `<psalm>`

| Attribute | Default | Effect |
|---|---|---|
| `errorLevel` | `2` | 1 strictest … 8 most lenient, see `docs/running_psalm/error_levels.md` |
| `findUnusedCode` | `true` | `Unused*` / `PossiblyUnused*` issues |
| `findUnusedBaselineEntry` | `true` | `UnusedBaselineEntry` for stale baseline entries |
| `allowAddBaselineEntries` | `true` | `false` makes `--set-baseline` an error, so the baseline only shrinks with `--update-baseline` |
| `runTaintAnalysis` | `true` | `SECURITY` findings |
| `phpVersion` | from `composer.json`, next to the config or the nearest above it | target PHP version; `--php-version` overrides it |
| `ensureOverrideAttribute` | `true` | `MissingOverrideAttribute` for overriding methods without `#[\Override]` |
| `reportMissingIterableValueType` | `false` | `MissingIterableValueType` for `array` or `iterable` without a value type |
| `maxShapedArraySize` | `100` | most keys of an array shape built from an array literal, `array_fill()` with literal arguments or a `count()` check on a list; past it, the remaining items get the generic type. Also the most keys of a shape `array_merge()` / `array_replace()` return when they add no item under a new int key |
| `maxDisjointShapes` | `8` | most array shapes a union keeps apart, so that a check of a tag key narrows it to one; past it, the shapes combine into one whose keys hold the types of all of them |
| `hoistConstants` | `false` | constants count as defined from the start of their file: no `UndefinedConstant` for a use before the `const` |
| `ignoreIncludeSideEffects` | `false` | `true`: the top-level code of included files is not analysed at the include. A variable set before counts as used, and an empty array may have been filled there |

`issueHandlers` and baselines: [fixing.md](fixing.md).
