# Authoring Plugins

Maintaining a library rather than a standalone plugin? [Helping Psalm understand your library](../../annotating_code/library_authors.md) covers annotations, stubs and shipping a plugin inside your package.

## Quick start

### Using a template repository

Open the [template repository](https://github.com/psalm/psalm-plugin-skeleton) on GitHub, log in and click `Use this template`. Clone your new repository and rename the template:

```shell
php bin/init.php acme/psalm-plugin-foo 'Acme\Psalm\FooPlugin'
```

### Using skeleton project

Composer asks for the name and the namespace of your plugin, and renames the template:

```shell
composer create-project psalm/plugin-skeleton:dev-master psalm-plugin-foo
```

The [README of the template](https://github.com/psalm/psalm-plugin-skeleton#readme) shows how to replace its example with your first stub, test and hook.

## Psalm plugin API

Backwards compatibility for the plugin API is now covered by a separate metapackage, [psalm/psalm-plugin-api](https://packagist.org/packages/psalm/psalm-plugin-api).  

This is a separate, empty metapackage: its major version will be bumped every time a breaking change occurs within Psalm's plugin API; minors will also be bumped when adding new features to Psalm's plugin API.  

Plugins, starting from the first stable release of v7, need to explicitly require a caret range (i.e. ^1, NOT 1.0.0) that package in order to avoid breaking changes during Psalm upgrades.  

Plugins that support v7 betas can already require `0.x` versions of the package.  

All plugin API versions with a list of contained breaking changes will be listed in the readme of [psalm/psalm-plugin-api](https://packagist.org/packages/psalm/psalm-plugin-api).  

## Stub files

Stub files provide a way to override third-party type information when you cannot add Psalm's extended docblocks to the upstream source files directly.
By convention, stub files have `.phpstub` extension to avoid IDEs treating them as actual php code.

A stub of an existing class, interface, trait or enum only has to declare what it changes or adds. What it leaves out stays as in the original: the members, the parent class, the interfaces, `final`, `abstract` and `readonly`, and the docblock tags of the class, such as `@deprecated` or `@psalm-type`. So a stub can add an interface to a class or make it `final`, but it can't remove either.

A `@return` tag or `@psalm-overload` tags in a stub method's docblock replace the original method's `@return $this` and `@psalm-overload` tags.

## Generating stubs

Dev-require the library you want to tweak types for, e.g.
```
composer require --dev cakephp/chronos
```
Then generate the stubs
```
vendor/bin/psalm --generate-stubs=stubs/chronos.phpstub vendor/cakephp/chronos/src
```
Open the generated file and remove everything not related to the library you're stubbing. Tweak the docblocks to provide more accurate types.

## Registering stub files

Skeleton/template project includes the code to register all `.phpstub` files from the `stubs` directory.

To register a stub file manually use `Psalm\Plugin\RegistrationInterface::addStubFile()`.

## Registering custom scanners and analyzers

In addition to XML configuration node `<fileExtensions>` plugins can register their own custom scanner
and analyzer implementations for particular file extensions, e.g.

* `Psalm\Plugin\FileExtensionsInterface::addFileTypeScanner('html', CustomFileScanner::class)`
* `Psalm\Plugin\FileExtensionsInterface::addFileTypeAnalyzer('html', CustomFileAnalyzer::class)`

## Publishing your plugin on Packagist

Follow instructions on packagist.org under 'Publishing Packages' section.

## Advanced topics

### Starting from scratch

A Composer-based plugin is a composer package with:

1. An `extra.psalm.pluginClass` subkey in its `composer.json` that references an entry-point class, which Psalm invokes to register the plugin into its runtime.
2. An entry-point class that implements `Psalm\Plugin\PluginEntryPointInterface`.

Standalone plugin packages also set `type` to `psalm-plugin`, so that they appear in the [list of plugins on Packagist](https://packagist.org/?type=psalm-plugin). Psalm does not check the `type`: a library can ship its own plugin with `type` left as `library`, see [Helping Psalm understand your library](../../annotating_code/library_authors.md#3-a-plugin-in-your-package).

### Psalm API

Plugins may implement one of (or more than one of) `Psalm\Plugin\EventHandler\*` interface(s).

```php
<?php
class SomePlugin implements \Psalm\Plugin\EventHandler\AfterStatementAnalysisInterface
{
}
```

`Psalm\Plugin\EventHandler\*` offers the following interfaces that you can implement:

- `AfterAnalysisInterface` - called after Psalm has completed its analysis. Use this hook if you want to do something with the analysis results.
- `AfterClassLikeAnalysisInterface` - called after Psalm has completed its analysis of a given class.
- `AfterClassLikeExistenceCheckInterface` - called after Psalm analyzes a reference to a class, interface or trait.
- `AfterClassLikeVisitInterface` - called after Psalm crawls the parsed Abstract Syntax Tree for a class-like (class, interface, trait). Due to caching the AST is crawled the first time Psalm sees the file, and is only re-crawled if the file changes, a plugin changes (a `<plugin filename>` file, a file under the directory of a `<pluginClass>` class, or a Composer install or update in the vendor directory of that class; only the file of the class itself when it is a project file or at the root of the project), a file the plugin [declares](#declaring-the-files-your-plugin-reads) changes, the cache is cleared, or you're disabling cache with `--no-cache`/`--no-reflection-cache`. Use this if you want to collect or modify information about a class before Psalm begins its analysis.
- `AfterCodebasePopulatedInterface` - called after Psalm has scanned necessary files and populated codebase data.
- `AfterEveryFunctionCallAnalysisInterface` - called after Psalm evaluates any function call. Cannot influence the call further.
- `AfterExpressionAnalysisInterface` - called after Psalm evaluates an expression.
- `AfterFileAnalysisInterface` - called after Psalm analyzes a file.
- `AfterFunctionCallAnalysisInterface` - called after Psalm evaluates a function call to any function defined within the project itself. Can perform modifications of the call, but not alter its return type: use `FunctionReturnTypeProviderInterface` for that.
- `AfterFunctionLikeAnalysisInterface` - called after Psalm has completed its analysis of a given function-like.
- `AfterMethodCallAnalysisInterface` - called after Psalm analyzes a method call.
- `BeforeStatementAnalysisInterface` - called before Psalm evaluates a statement.
- `AfterStatementAnalysisInterface` - called after Psalm evaluates a statement.
- `BeforeAddIssueInterface` - called before Psalm adds an item to it's internal `IssueBuffer`, allows handling code issues individually
- `BeforeFileAnalysisInterface` - called before Psalm analyzes a file.
- `ClassFilePathProviderInterface.php` - can be used to determine the file path of a class not autoloadable using composer, but autoloadable through a custom autoloader, to avoid actually invoking the autoloader and executing the class
- `FunctionExistenceProviderInterface` - can be used to override Psalm's builtin function existence checks for one or more functions.
- `FunctionParamsProviderInterface.php` - can be used to override Psalm's builtin function parameter lookup for one or more functions.
- `FunctionReturnTypeProviderInterface` - can be used to override Psalm's builtin function return type lookup for one or more functions.
- `MethodCapabilitiesProviderInterface` - can be used to give the capabilities (purity) a call of a method of one or more classes requires, e.g. from its arguments.
- `MethodExistenceProviderInterface` - can be used to override Psalm's builtin method existence checks for one or more classes.
- `MethodParamsProviderInterface` - can be used to override Psalm's builtin method parameter lookup for one or more classes.
- `MethodReturnTypeProviderInterface` - can be used to override Psalm's builtin method return type lookup for one or more classes.
- `MethodVisibilityProviderInterface` - can be used to override Psalm's builtin method visibility checks for one or more classes.
- `PropertyExistenceProviderInterface` - can be used to override Psalm's builtin property existence checks for one or more classes.
- `PropertyTypeProviderInterface` - can be used to override Psalm's builtin property type lookup for one or more classes.
- `PropertyVisibilityProviderInterface` - can be used to override Psalm's builtin property visibility checks for one or more classes.
- `AddCallTaintsInterface` and `RemoveCallTaintsInterface` - can be used to add or remove the taints of an argument going into a call, or of what a call returns, from the function-like called and the argument's offset and type (see [Wiring calls into the taint graph](#wiring-calls-into-the-taint-graph)).
- `DynamicFunctionStorageProviderInterface` - can be used to override signature for one or more functions. It means you can define variadic param list. Infer return type by input args. Define function templates. Also check out `Psalm\Plugin\DynamicFunctionStorage` to find out what api it brings for you to change function's definition.

If several files include a file, Psalm may analyse a function or method of that file fewer times than there are files including it. The hooks for statements, expressions, calls and function-likes then also run fewer times for its body. If a plugin implements `BeforeFileAnalysisInterface` or `AfterFileAnalysisInterface`, Psalm analyses the body again for each file.

Here are a couple of example plugins:
 - [StringChecker](https://github.com/vimeo/psalm/blob/master/examples/plugins/StringChecker.php) - checks class references in strings
 - [PreventFloatAssignmentChecker](https://github.com/vimeo/psalm/blob/master/examples/plugins/PreventFloatAssignmentChecker.php) - prevents assignment to floats
 - [FunctionCasingChecker](https://github.com/vimeo/psalm/blob/master/examples/plugins/FunctionCasingChecker.php) - checks that your functions and methods are correctly-cased

To ensure your plugin runs when Psalm does, add it to your [config](../configuration.md) (not needed for composer-based plugins):
```xml
    <plugins>
        <plugin filename="src/plugins/SomePlugin.php" />
    </plugins>
```

You can also specify an absolute path to your plugin:
```xml
    <plugins>
        <plugin filename="/path/to/SomePlugin.php" />
    </plugins>
```

### Wiring calls into the taint graph

`Codebase::addTaintedCall()` makes taint analysis follow a call PHP code doesn't make (a template calling a function,
a configuration naming a method), wired as Psalm wires a PHP call of it. It returns the node of what the call returns
(null without taint analysis). A plugin providing the return type of `call_through('function_name', ...$args)`:

```php
$node = $codebase->addTaintedCall(
    'show',                     // 'ns\function_name' or 'Class::method'
    $argument_nodes,            // list<list<DataFlowNode>>: the nodes of each argument, by position
    $argument_types,            // array<int, Union>: the types of the arguments, by position
    $event->getCodeLocation(),
    $source,                    // nothing is wired while its taints aren't tracked
);

return $node === null ? $type : $type->addParentNodes([$node->id => $node]);
```

```php
function show(string $s): void {
    echo $s; // TaintedHtml
}

/** @psalm-taint-sink ($kind is "sql" ? "sql" : null) $value */
function query(string $kind, string $value): void {}

/** @psalm-taint-escape ($escape is true ? "html" : null) */
function maybe_escape(string $s, bool $escape): string {
    return $s;
}

/** @psalm-taint-specialize */
function specialized(string $s): string {
    return $s;
}

call_through("show", (string) $_GET["a"]);
call_through("query", "sql", (string) $_GET["b"]);                // TaintedSql
call_through("query", "other", (string) $_GET["c"]);              // no issue
echo call_through("maybe_escape", (string) $_GET["d"], false);    // TaintedHtml
echo call_through("maybe_escape", (string) $_GET["e"], true);     // TaintedTextWithQuotes, no TaintedHtml
call_through("specialized", (string) $_GET["f"]);
echo call_through("specialized", "safe");                         // no issue
```

Not wired: the overrides of a method (wire a call of each), by-reference parameters, callables given to callable
parameters, and keyed stores (`@psalm-flow ($value) -> Store::$data[$key]`).

`AddCallTaintsInterface` and `RemoveCallTaintsInterface` handlers add or remove the taints of an argument going into a
call, or of what a call returns. Unlike `AddRemoveTaintsEvent`, their `AddRemoveCallTaintsEvent` has no expression: it
gives the function-like called, the argument offset (null for what the call returns), its type and a location. Psalm
dispatches it for PHP calls and for `addTaintedCall()` alike:

```php
public static function removeCallTaints(AddRemoveCallTaintsEvent $event): int
{
    return strtolower($event->getFunctionId()) === 'clean' && $event->getArgumentOffset() === 0
        ? TaintKind::INPUT_HTML
        : 0;
}
```

```php
function clean(string $s): string {
    return $s;
}

echo clean((string) $_GET["g"]);                     // TaintedTextWithQuotes, no TaintedHtml
echo call_through("clean", (string) $_GET["h"]);     // TaintedTextWithQuotes, no TaintedHtml
```

### Using Xdebug

As Psalm disables _Xdebug_ at runtime, if you need to debug your code step-by-step when authoring a plugin, you can allow the extension by running Psalm as following:

```console
$ PSALM_ALLOW_XDEBUG=1 path/to/psalm
```

## Type system

Understand how Psalm handles types by [reading this guide](plugins_type_system.md).

## Handling custom plugin issues

Plugins may sometimes need to emit their own issues (i.e. not emit one of the [existing issues](../issues.md)). If this is the case, they can emit an issue that extends `Psalm\Issue\PluginIssue`.

To suppress a custom plugin issue in docblocks you can just use its issue name (e.g. `/** @psalm-suppress NoFloatAssignment */`, but to [suppress it in Psalm’s config](../dealing_with_code_issues.md#config-suppression) you must use the pattern:

```xml
<PluginIssue name="NoFloatAssignment" errorLevel="suppress" />
```

You can also use more complex rules in the `<issueHandler />` element, as you can with any other issue type e.g.

```xml
<PluginIssue name="NoFloatAssignment">
    <errorLevel type="suppress">
        <directory name="tests" />
    </errorLevel>
</PluginIssue>
```

## Fixing plugin issues with Psalter

A plugin class can declare the issues it knows how to fix. Psalter then accepts them in `--issues`, includes them in `--issues=all` and lists them with `--list-supported-issues`:

```php
final class Plugin implements PluginEntryPointInterface, PluginFixableIssuesInterface
{
    #[Override]
    public function getFixableIssues(?SimpleXMLElement $config = null): array
    {
        return [UnspecificEqualsAssertion::class];
    }
}
```

The plugin's hooks add their file replacements only when `Codebase::shouldFixIssue()` says Psalter was asked to fix the issue and nothing suppresses it there (`@psalm-suppress` or the config's issue handlers):

```php
$issue = new UnspecificEqualsAssertion($message, new CodeLocation($source, $call));

if ($event->getCodebase()->shouldFixIssue($issue, $source->getSuppressedIssues())) {
    $event->setFileReplacements([new FileManipulation($start, $end, 'assertSame')]);
} else {
    IssueBuffer::accepts($issue, $source->getSuppressedIssues(), true);
}
```

Passing `true` as the third argument of `IssueBuffer::accepts()` makes Psalm suggest the fix at the end of its report.

Only plugins enabled with `<pluginClass>` (or enabled automatically because the project requires their library) can declare fixable issues. They require `psalm/psalm-plugin-api` `^0.4.2`.

## Declaring the files your plugin reads

Psalm does not see the files a plugin opens itself. When one changes, the cache keeps what the plugin made of the old contents. Declare these files, and the next run after a change scans the project again:

```php
final class Plugin implements PluginEntryPointInterface, PluginFileReadsInterface
{
    #[Override]
    public function getFileReads(?SimpleXMLElement $config = null): PluginFileReads
    {
        // every path the plugin tries, not only the one it finds
        return PluginFileReads::only(['phpunit.xml', 'phpunit.xml.dist']);
    }
}
```

`only()` promises that the plugin reads no other file of the project. Use `atLeast()` if it also reads files it cannot name. The second argument of both is for what is not a file:

```php
return PluginFileReads::atLeast(['bootstrap/app.php', 'config']);                // it boots the application
return PluginFileReads::only(['.env'], (string) getenv('APP_ENV'));              // an environment variable
return PluginFileReads::only([(string) ($config->schema ?? 'schema.graphql')]);  // a path from the plugin config
```

Paths are absolute, or relative to the directory of the config file. They do not have to exist yet:

```php
'database/schema'        // this file, or every file below this directory
'database/schema/*.sql'  // database/schema/mysql.sql, not database/schema/old/mysql.sql
'config/v?.php'          // config/v1.php, not config/v10.php
'templates/**/*.twig'    // templates/index.twig and templates/admin/user/list.twig
```

Declare every file the plugin chooses to read. The code that Psalm gives it through events and storages does not count:

```php
$codebase->getFileContents('facts.txt');       // counts, like file_get_contents()
require 'bootstrap/app.php';                   // counts, and so does every file it reads
new ReflectionClass(\App\Entity\User::class);  // counts: it loads src/Entity/User.php
$event->getStorage();                          // does not count
```

Do not declare:

- a file that the plugin or Psalm writes: a run that changes it makes its own caches useless.
- a pattern such as `**/*.twig`: it also lists `vendor`. Write `templates/**/*.twig`.

Psalm refuses an [overlay](../overlays.md) of a declared file (`unsupported`). Other overlay answers list the plugin in `plugins_with_unknown_reads`, unless it returned `only()`. So if `only()` misses a file, an answer can be wrong without a hint.

Psalm calls `getFileReads()` on every start, before `__invoke()`. `psalm-mcp` also calls it before each answer, and loads the project again if a declared file changed. The language server does not. Restart it after such a change.

Only plugins enabled with `<pluginClass>` (or enabled automatically because the project requires their library) can declare the files they read. They require `psalm/psalm-plugin-api` `^0.5.9`.

## Changing the config `psalm --init` creates

Implement `PluginInitInterface` to edit the `psalm.xml` that `psalm --init` creates. This requires `psalm/psalm-plugin-api` `^0.5.11`.

```php
use Override;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\Plugin\PluginInitInterface;
use SimpleXMLElement;

final class Plugin implements PluginEntryPointInterface, PluginInitInterface
{
    // __invoke() as in every plugin

    #[Override]
    public function configureInit(SimpleXMLElement $psalmXml, string $projectDir): void
    {
        if (!$this->isLaravelProject($projectDir)) {
            return; // change nothing
        }

        $psalmXml['findUnusedCode'] = 'false';
        $psalmXml->issueHandlers->ClassMustBeFinal['errorLevel'] = 'info';

        $directory = $psalmXml->projectFiles->ignoreFiles->addChild('directory');
        $directory['name'] = 'storage'; // has to exist

        echo "Options: https://example.com/options\n"; // shown even if Psalm rejects the changes
    }

    private function isLaravelProject(string $projectDir): bool
    {
        return is_file($projectDir . '/artisan');
    }
}
```

`$psalmXml` is the `<psalm>` element: `->foo` is a child element, `['foo']` an attribute. `$projectDir` is the directory `psalm.xml` is created in. The example adds this to the new config:

```xml
<psalm findUnusedCode="false">
    <projectFiles>
        <ignoreFiles>
            <directory name="storage" />
        </ignoreFiles>
    </projectFiles>
    <issueHandlers>
        <ClassMustBeFinal errorLevel="info" />
    </issueHandlers>
</psalm>
```

Setting an attribute creates the missing elements, like `<issueHandlers>` above. `addChild()` doesn't, so create the section first:

```php
$functions = $psalmXml->forbiddenFunctions ?? $psalmXml->addChild('forbiddenFunctions');
$function = $functions->addChild('function');
$function['name'] = 'dd';
```

The `<pluginClass>` of your plugin is already there. Add options to it:

```php
foreach ($psalmXml->plugins->pluginClass as $plugin) {
    if ((string) $plugin['class'] === self::class) {
        $plugin->cache['dir'] = 'build'; // $config->cache['dir'] in __invoke()
    }
}
```

To try it, install the plugin in a project. `psalm-plugin enable` isn't needed:

```bash
composer require --dev acme/plugin
vendor/bin/psalm --init --force # replaces an existing psalm.xml
```

### Changes Psalm rejects

Psalm rejects each of these lines. It then drops all changes of the plugin and prints the reason:

```php
$psalmXml['errorLevel'] = '8'; // plugins can't set the global level
$psalmXml->issueHandlers->TaintedHtml['errorLevel'] = 'info'; // hides security issues
$psalmXml->projectFiles->ignoreFiles->addChild('directory')['name'] = 'app/Models'; // app is the source: Psalm has to analyze all of it
```

An exception, a PHP warning or an invalid config also drops all changes.

- Don't write files: Psalm may call the method twice.
- Don't call `exit()`: it ends `psalm --init` without a config.

## Reporting issues in files Psalm doesn't analyze

A plugin that compiles templates to PHP analyzes the compiled file and reports its issues on the template. Psalm reports issues only in project files, so make the templates reportable from the plugin entry point. They are neither scanned nor analyzed:

```php
final class Plugin implements PluginEntryPointInterface
{
    #[Override]
    public function __invoke(PluginRegistrationSocket $registration, ?SimpleXMLElement $config = null): void
    {
        $registration->codebase->addReportableFiles(['/app/resources/views/order.blade.php']);
    }
}
```

An issue is checked in the process that raises it. Templates added in `__invoke()` are reportable in every scanning and analysis process. Templates added later, e.g. in an `AfterCodebasePopulatedInterface` handler, are reportable only for issues raised while analyzing.

## Upgrading file-based plugin to composer-based version

Create new plugin project using skeleton, then pass the class name of you file-based plugin to `registerHooksFromClass()`
method of the `Psalm\Plugin\RegistrationInterface` instance that was passed into your plugin entry point's `__invoke()`
method. See the [conversion example](https://github.com/vimeo/psalm/tree/master/examples/plugins/composer-based/echo-checker/).
