# Custom Taint Sources

You can define your own taint sources with an annotation or a plugin.

## Taint source annotation

You can use the annotation `@psalm-taint-source <taint-type>` to indicate a function or method that provides user input.
It also works on [properties](#properties) and [parameters](#parameters).

In the below example the `input` taint type is specified as a standin for input taints as defined in [Psalm\Type\TaintKind](https://github.com/vimeo/psalm/blob/master/src/Psalm/Type/TaintKind.php).

```php
<?php
/**
 * @psalm-taint-source input
 */
function getQueryParam(string $name) : string {}
```

To taint only one key of the returned array, add it after the taint type. Keys are quoted or integers, and can be
nested: `return['file']['name']`.

```php
<?php
/**
 * @psalm-taint-source input return['original']
 * @return array{original: string, path: string}
 */
function handleUpload(): array {}
```

A method implementing or overriding a source is one too, unless it has a `@psalm-taint-source` of its own:

```php
<?php
interface Input {
    /** @psalm-taint-source input */
    public function get(): string;
}

final class QueryInput implements Input {
    public function get(): string { return ''; }
}

function show(QueryInput $input): void {
    echo $input->get(); // TaintedHtml
}
```

An override that returns no input, like a request class that a queue fills with the values its own code gave, opts
out with `@psalm-taint-source none`. The methods overriding it opt out too, unless they have a `@psalm-taint-source`
of their own. A call through the parent type is still a source, and what the override's body returns is still followed.

```php
<?php
abstract class Request {
    /** @psalm-taint-source input */
    abstract public function get(string $name): string;
}

final class QueuedRequest extends Request {
    /** @param array<string, string> $vars */
    public function __construct(private array $vars) {}

    /** @psalm-taint-source none */
    public function get(string $name): string {
        return $this->vars[$name] ?? '';
    }
}

function show(QueuedRequest $request): void {
    echo $request->get('page'); // no issue
}
```

### Conditional sources

Like in [conditional sinks](custom_taint_sinks.md#conditional-sinks), the taint type can be a conditional type on the
parameters. Psalm resolves it with the arguments of each call. If the arguments don't decide the condition, the call
returns the taints of both branches.

```php
<?php // --taint-analysis

final class Config {
    /** @psalm-taint-source ($key is 'salt' ? 'secret_key' : null) */
    public static function get(string $key): string { return ''; }
}

function check(string $key): void {
    $given = (string) $_GET['hash'];

    Config::get('salt') === $given; // TaintedTimingComparison
    Config::get('name') === $given; // no issue
    Config::get($key) === $given;   // TaintedTimingComparison: $key may be 'salt'
}
```

### Properties

On a property, the annotation makes each read of the property a source, wherever the value was written. It works on
static properties and on promoted constructor properties too. With the annotation in the docblock of a promoted
parameter, the parameter is a source in the body of the constructor too. Like any source, a read only has the taints the
native type of the property can hold: an `int` property is no source of HTML.

```php
<?php // --taint-analysis

final class Comment {
    /** @psalm-taint-source input */
    public string $body = '';

    /** @psalm-taint-source input */
    public int $votes = 0;

    public function __construct(
        /** @psalm-taint-source input */
        public string $author = '',
    ) {}
}

function show(Comment $comment): void {
    echo $comment->body;                // TaintedHtml
    echo $comment->author;              // TaintedHtml
    echo 'votes: ' . $comment->votes;   // no issue
}
```

A property that redeclares a source of a parent class is a source of what the nearest one it redeclares is a source of,
unless it has a `@psalm-taint-source` of its own. So is the property of a class implementing a property of an interface,
also when the class gets it from a trait or a parent class. A property gets the taints of the parent's property and of
the interfaces' properties together. `@psalm-taint-source none` on the property, on the parameter of a promoted one, on
the property of a trait, or on the property of a parent class opts out of all of them. A source the property gets this
way doesn't make the parameter of a promoted property a source.
A read that PHP sends to `__get()` because the property isn't visible there is no source: it gives what `__get()`
returns.

```php
<?php // --taint-analysis

class Comment {
    /** @psalm-taint-source input */
    public string $body = '';
}

final class Reply extends Comment {
    public string $body = '';
}

final class Note extends Comment {
    /** @psalm-taint-source none */
    public string $body = '';
}

/** @property-read string $body */
final class Draft {
    /** @psalm-taint-source input */
    private string $body = '';

    public function __get(string $name): string { return 'draft'; }
}

function show(Reply $reply, Note $note, Draft $draft): void {
    echo $reply->body; // TaintedHtml
    echo $note->body;  // no issue
    echo $draft->body; // no issue: __get() returns 'draft'
}
```

### Parameters

On a parameter, the annotation makes what the body of the function gets in it a source, whatever the calls pass. Use it
for an entry point that a framework calls with request data. Write it before the parameter, or name the parameter in
the docblock of the function. Psalm reports an `InvalidDocblock` if no parameter has that name:

```php
<?php // --taint-analysis

function search(/** @psalm-taint-source input */ string $query): void {
    echo $query; // TaintedHtml
}

/** @psalm-taint-source input $name */
function greet(string $name): string {
    echo $name;      // TaintedHtml
    $name = 'guest';
    echo $name;      // no issue
    return 'hello';
}

echo greet('alice'); // no issue: the parameter is a source, not what the function returns
```

A parameter's annotation applies to the body of that function only. The methods implementing or overriding it don't get
it.

On a promoted constructor parameter, the docblock of the parameter declares the property, whose reads are sources. A name
in the docblock of the constructor only makes the parameter a source. The property then holds what the constructor
assigns to it, like any other property:

```php
<?php // --taint-analysis

final class Comment {
    /** @psalm-taint-source input $body */
    public function __construct(public string $body) {
        echo $body; // TaintedHtml
    }
}

function show(Comment $comment): void {
    echo $comment->body; // TaintedHtml: the constructor stores the parameter in it
}
```

### Class constants

If a class hardcodes a secret in a constant, add `@psalm-taint-source` to the constant. The same works for the cases of
a backed enum:

```php
<?php // --taint-analysis

final class Signer {
    /** @psalm-taint-source secret_key */
    private const SALT = 'MIASfjaspijf0';

    public static function check(string $data, string $given): bool {
        return hash('sha256', $data . self::SALT) === $given; // TaintedTimingComparison
    }
}

Signer::check('id=1', (string) $_GET['sign']);
```

## Custom taints declared in the configuration

Custom taints can be declared in `psalm.xml`, so that the annotations can name them without a plugin registering
them:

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

A taint added to the alias `input` with `<alias name="input" />` is a kind of user input like the built-in ones:
`$_GET` and the other built-in sources of user input give it, `@psalm-taint-source input`, `@psalm-taint-sink input`
and `@psalm-taint-escape input` name it, and a value of a type that can't hold user input (a literal string, a number,
a boolean, null) can't carry it. Plugins get these taints with `Codebase::getInputTaints()`. Each of the other aliases,
`tainted` and `input_except_sleep`, holds the custom taints added to it with its own `<alias>`, and only those. A
taint without an alias, like `session_id` above, only comes from the annotations naming it
(`@psalm-taint-source session_id`), and only reaches the sinks naming it.

A taint's name is a word (letters, digits, `_` and `-`) other than those of the built-in taints.

## Custom taint plugin

For example this plugin treats all variables named `$bad_data` as taint sources.

```php
<?php

namespace Psalm\Example\Plugin;

use PhpParser\Node\Expr\Variable;
use Psalm\Codebase;
use Psalm\Plugin\EventHandler\AddTaintsInterface;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Type\TaintKind;

/**
 * Add input taints to all variables named 'bad_data' or 'even_badder_data'.
 * 
 * RemoveTaintsInterface is also available to remove taints.
 */
class TaintBadDataPlugin implements AddTaintsInterface
{
    private static int $myCustomTaint;
    private static int $myCustomTaintAlias;
    /**
     * Must be called by the PluginEntryPointInterface (__invoke) of your plugin.
     */
    public static function init(Codebase $codebase): void
    {
        // Register a new custom taint
        // The taint name may be used in @psalm-taint-* annotations in the code.
        self::$myCustomTaint = $codebase->getOrRegisterTaint("my_custom_taint");

        // Register a taint alias that combines multiple pre-registered taint types
        // Taint alias names may be used in @psalm-taint-* annotations in the code.
        self::$myCustomTaintAlias = $codebase->registerTaintAlias(
            "my_custom_taint_alias",
            self::$myCustomTaint | $codebase->getInputTaints()
        );
    }

    /**
     * Called to see what taints should be added
     *
     * @return int A bitmap of taint from the IDs
     */
    public static function addTaints(AddRemoveTaintsEvent $event): int
    {
        $expr = $event->getExpr();

        if ($expr instanceof Variable && $expr->name === 'bad_data') {
            // the taints of user input: the built-in kinds, and the custom taints psalm.xml adds to `input`
            return $event->getCodebase()->getInputTaints();
        }

        if ($expr instanceof Variable && $expr->name === 'even_badder_data') {
            return self::$myCustomTaint;
        }

        if ($expr instanceof Variable && $expr->name === 'even_badder_data_2') {
            return self::$myCustomTaintAlias;
        }

        if ($expr instanceof Variable && $expr->name === 'secret_even_badder_data_3') {
            // Combine taints using |
            return self::$myCustomTaintAlias | USER_SECRET;
        }

        if ($expr instanceof Variable && $expr->name === 'bad_data_but_ok_cookie') {
            // Remove taints using & and ~ to negate a taint (group)
            return self::$myCustomTaintAlias & ~TaintKind::INPUT_COOKIE;
        }

        // No taints
        return 0;
    }
}
```

The taints a handler adds make the expression a source of its own. A complement,
`$codebase->getOrRegisterTaint('~header')`, leaves out `pii` as in annotations: add `TaintKind::PII` to give personal
data. A handler removing taints with such a complement (RemoveTaintsInterface, RemoveCallTaintsInterface) keeps `pii`:
add `TaintKind::PII` to remove it.

### Sources of property reads

A plugin makes each instance read (`$object->name`) of a property of a class a source with
`ClassLikeStorage::addPropertyReadTaintSource()`, called in an `AfterClassLikeVisitInterface` handler. The property can
be declared, documented with `@property`, provided by a plugin or read through `__get()`. A read answered through a
`@mixin` gets the taints of the class of the object, not those of the mixin. The classes extending the class or using
the trait get the source too, unless the plugin gives them their own. The taints of the interfaces a class implements
add to those, unless the class chain has `0` for the property or the plugin gives the class or one of its traits its
own. `0` makes the reads no source in a class and the classes extending it, but keeps a `@psalm-taint-source` of the
property. For the classes implementing an interface, its `0` only stops the taints of the interfaces it extends, not
those of their parents, traits or other interfaces. A read whose name Psalm does not know (`$user->$name`) does not get
these sources.

```php
<?php

namespace Psalm\Example\Plugin;

use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Type\TaintKind;

final class PersonalDataPlugin implements AfterClassLikeVisitInterface
{
    public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
    {
        $storage = $event->getStorage();

        if ($storage->name === 'App\User') {
            $storage->addPropertyReadTaintSource('email', TaintKind::PII);
        } elseif ($storage->name === 'App\Bot') {
            $storage->addPropertyReadTaintSource('email', 0);
            $storage->addPropertyReadTaintSource('name', 0);
        }
    }
}
```

```php
<?php // --taint-analysis

namespace App;

/** @property string $email */
class User {
    /** @psalm-taint-source input */
    public string $name = '';

    public function __get(string $name): string { return ''; }
    public function __set(string $name, string $value): void {}
}

final class Admin extends User {}

final class Bot extends User {}

function show(User $user, Admin $admin, Bot $bot): void {
    error_log($user->email);  // TaintedPii
    error_log($admin->email); // TaintedPii
    error_log($bot->email);   // no issue
    $user->email = 'x';       // no issue
    echo $bot->name;          // TaintedHtml, TaintedTextWithQuotes
}

function showProperty(User $user, string $name): void {
    error_log((string) $user->$name); // no issue
}
```
