# Dealing with code issues

Psalm has a large number of [code issues](issues.md). Each project can specify its own reporting level for a given issue.

Code issue levels in Psalm fall into three categories:

- `error`<br>
  This will cause Psalm to print a message, and to ultimately terminate with a non-zero exit status

- `info`<br>
  This will cause Psalm to print a message
  
- `suppress`<br>
  This will cause Psalm to ignore the code issue entirely

The third category, `suppress`, is the one you will probably be most interested in, especially when introducing Psalm to a large codebase.

## Suppressing issues

There are two ways to suppress an issue – via the Psalm config or via a function docblock.

### Config suppression

You can use the `<issueHandlers>` tag in the config file to influence how issues are treated.

Some issue types allow the use of `referencedMethod`, `referencedClass` or `referencedVariable` to isolate known trouble spots.

```xml
<issueHandlers>
  <MissingPropertyType errorLevel="suppress" /> <!-- supress MissingPropertyType everywhere in your code -->

  <InvalidReturnType>
    <errorLevel type="suppress">
      <directory name="some_bad_directory" /> <!-- all InvalidReturnType issues in this directory are suppressed -->
      <file name="some_bad_file.php" />  <!-- all InvalidReturnType issues in this file are suppressed -->
    </errorLevel>
  </InvalidReturnType>
  <InvalidGlobal>
    <errorLevel type="suppress" allowMissingFiles="true"> <!-- paths that do not exist are skipped -->
      <directory name="src/**/views" /> <!-- every views directory under src, at any depth -->
      <directory name="src/**/templates" />
    </errorLevel>
  </InvalidGlobal>
  <UndefinedMethod>
    <errorLevel type="suppress">
      <referencedMethod name="Bar\Bat::bar" /> <!-- not supported for all types of errors -->
      <file name="some_bad_file.php" />
    </errorLevel>
  </UndefinedMethod>
  <UndefinedClass>
    <errorLevel type="suppress">
      <referencedClass name="Bar\Bat\Baz" />
    </errorLevel>
  </UndefinedClass>
  <PropertyNotSetInConstructor>
    <errorLevel type="suppress">
        <referencedProperty name="Symfony\Component\Validator\ConstraintValidator::$context" />
    </errorLevel>
  </PropertyNotSetInConstructor>
  <UndefinedGlobalVariable>
    <errorLevel type="suppress">
      <referencedVariable name="$fooBar" /> <!-- if your variable is "$fooBar" -->
    </errorLevel>
  </UndefinedGlobalVariable>
  <PluginIssue name="IssueNameEmittedByPlugin" errorLevel="info" /> <!-- this is a special case to handle issues emitted by plugins -->
</issueHandlers>
```

`<directory>` and `<file>` paths accept the same `*` and `**` patterns and `allowMissingFiles` attribute as [`<projectFiles>`](configuration.md#projectfiles).

`referencedClass` accepts `*` wildcards, `referencedMethod` a method of any class, and `referencedMethod` and `referencedFunction` regular expressions. All of them ignore the case of names:

```xml
<referencedClass name="App\*" />            <!-- App\Foo and App\Foo\Bar, not Other\App\Foo -->
<referencedClass name="*Exception" />       <!-- App\MyException, not App\ExceptionHandler -->
<referencedMethod name="*::find" />         <!-- the find() method of any class -->
<referencedMethod name="/^App\\.*::get/" /> <!-- the methods of App\ classes whose name starts with get -->
<referencedFunction name="/^legacy_/" />    <!-- the functions whose name starts with legacy_ -->
```

### Docblock suppression

You can also use `@psalm-suppress IssueName` on a function's docblock to suppress Psalm issues e.g.

```php
<?php
/**
 * @psalm-suppress InvalidReturnType
 */
function (int $a) : string {
  return $a;
}
```

You can also suppress issues at the line level e.g.

```php
<?php
/**
 * @psalm-suppress InvalidReturnType
 */
function (int $a) : string {
  /**
   * @psalm-suppress InvalidReturnStatement
   */
  return $a;
}
```

If you wish to suppress all issues, you can use `@psalm-suppress all` instead of multiple annotations.

The issues listed in [`<unsuppressibleIssues>`](configuration.md#unsuppressibleissues) can't be suppressed, neither this way nor with `<issueHandlers>` or a baseline: `<issue name="SecurityIssue" />` there keeps every security issue reported. `<issue name="SecurityIssue" allowBaseline="true" />` lets the baseline still hold them, and `allowSuppressions="true"` keeps them out of the baseline only.

### Issues about your class in code outside the project

Psalm analyses the methods of a trait in each class that uses it, and the constructor of a parent in each child that doesn't declare its own. When that code is outside `<projectFiles>` (in `vendor/`, for instance) and the issue is about your class (a member it lacks, a property it leaves uninitialized), Psalm reports it at your class: the `use` statement, the `extends` clause or the class name. The place in the other file comes with it as a reference (`other_references` in the JSON report). Suppress it on the docblock of your class, or with an `<issueHandlers>` entry for your file:

```php
<?php
// vendor/acme/calendar/src/HasWeek.php
trait HasWeek {
    public function weeks(): int {
        return static::DAYS_PER_WEEK * 2; // MixedOperand
    }
}

// vendor/acme/console/src/Command.php
abstract class Command {
    protected ?string $name;

    public function __construct() {
        $this->configure($this->name); // PossiblyNullArgument
    }

    private function configure(string $name): void {}
}

// vendor/acme/model/src/Base.php
abstract class Base {
    protected int $x;
}

// src/Calendar.php
final class Calendar {
    use HasWeek; // UndefinedConstant: Constant Calendar::DAYS_PER_WEEK is not defined
}

// src/Greet.php
final class Greet extends Command {} // PropertyNotSetInConstructor, UninitializedProperty: Cannot use uninitialized property $this->name

// src/Child.php
final class Child extends Base {} // MissingConstructor: Child has an uninitialized property Base::$x, but no constructor
```

The issues about the code outside the project itself (`MixedOperand`, `PossiblyNullArgument` above) stay where Psalm found them.

## Using a baseline file

If you have a bunch of errors and you don't want to fix them all at once, Psalm can grandfather-in errors in existing code, while ensuring that new code doesn't have those same sorts of errors.

```
vendor/bin/psalm --set-baseline
```

will generate a file `psalm-baseline.xml` containing the current errors. Alternatively, you can specify the name of your baseline file.

```
vendor/bin/psalm --set-baseline=your-baseline.xml
```

You should commit that generated file so that Psalm can use it when running in other places (e.g. CI). It won't complain about those errors either. Don't serve it from a web server, it points at the problems of your code ([more](configuration.md#keep-the-configuration-private)).

You have two options to use the generated baseline when running psalm:

```
vendor/bin/psalm --use-baseline=your-baseline.xml
```

or using the configuration:

```xml
<?xml version="1.0"?>
<psalm
       ...
       errorBaseline="./path/to/your-baseline.xml"
>
   ...
</psalm>
```

To update that baseline file, use

```
vendor/bin/psalm --update-baseline
```

This will remove fixed issues, but will _not_ add new issues. To add new issues, use `--set-baseline=...`.
[`allowAddBaselineEntries="false"`](configuration.md#allowaddbaselineentries) makes `--set-baseline` an error, so
the baseline only shrinks.

In case you want to run psalm without the baseline, run

```
vendor/bin/psalm --ignore-baseline
```

Baseline files are a great way to gradually improve a codebase.

## Using a plugin

If you want something more custom, like suppressing a certain type of error on classes that implement a particular interface, you can use a plugin that implements `AfterClassLikeVisitInterface`

```php
<?php
namespace Foo\Bar;

use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use ReflectionClass;

/**
 * Suppress issues dynamically based on interface implementation
 */
class DynamicallySuppressClassIssueBasedOnInterface implements AfterClassLikeVisitInterface
{
    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event)
    {
        $storage = $event->getStorage();
        if ($storage->user_defined
            && !$storage->is_interface
            && \class_exists($storage->name)
            && (new ReflectionClass($storage->name))->implementsInterface(\Your\Interface::class)
        ) {
            $storage->suppressed_issues[-1] = 'PropertyNotSetInConstructor';
        }
    }
}
```

If an issue looks wrong, see the [common questions](common_issues.md) before reporting it.
