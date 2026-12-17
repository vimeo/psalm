# Custom Taint Sources

You can define your own taint sources with an annotation or a plugin.

## Taint source annotation

You can use the annotation `@psalm-taint-source <taint-type>` to indicate a function or method that provides user input.
It also works on [properties](#properties) and [parameters](#parameters). For the parameters of the controllers of a
framework, see [Parameters of actions](#parameters-of-actions).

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

### Parameters of actions

A framework calls the public methods of its controllers with the values of a request. On a class or an interface,
`@psalm-taint-source-params <taint-type>` makes the parameters of these methods, the actions, sources in their bodies in
every class extending or implementing it. An action is public and not static, `__invoke()` included, and no other magic
method of PHP is one: a method like `__search()` is an ordinary method. The methods that the class-like with the
annotation declares or inherits from its own parents and interfaces are the framework's: they and their overrides aren't
actions, but an implementation of one of their abstract or interface methods is. A private method of these class-likes
doesn't count, as a subclass can't override it.

```php
<?php // --taint-analysis

final class DB {
    /** @psalm-taint-sink sql $query */
    public static function select(string $query): array { return []; }
}

/** @psalm-taint-source-params input */
abstract class Controller {
    public function callAction(string $method): array {
        return DB::select($method); // no issue: Controller declares it
    }
}

final class PostController extends Controller {
    public function __construct(string $prefix = '') {
        DB::select($prefix); // no issue: not an action
    }

    public function show(string $slug): array {
        return DB::select("SELECT * FROM posts WHERE slug = '$slug'"); // TaintedSql
    }

    public function __invoke(string $slug): array {
        return DB::select("SELECT * FROM comments WHERE post_slug = '$slug'"); // TaintedSql
    }
}
```

A parameter whose native type takes an object (`Request`, `?Post`, `Post|string`, `Closure`, an enum) isn't a source:
the framework gives it a service or a model. The other parameters get the taints their native type can hold. To make an
object a source, name it with `@psalm-taint-source`:

```php
<?php // --taint-analysis

/** @psalm-taint-sink sql $query */
function query(string $query): void {}

final class Request {}
final class PostRepository {}

/** @psalm-taint-source-params input */
abstract class Controller {}

final class PostController extends Controller {
    /** @psalm-taint-source input $draft */
    public function update(Request $request, PostRepository $posts, int $id, string $title, Stringable $draft): void {
        query("UPDATE posts SET id = $id");         // no issue: an int is no SQL
        query("UPDATE posts SET title = '$title'"); // TaintedSql
        query("UPDATE posts SET body = '$draft'");  // TaintedSql
    }
}
```

After `except`, list the methods that aren't actions, separated by commas. A name ending in `*` matches the methods
whose name starts with what comes before it. The tag can go on over the next lines of the docblock, up to a blank
line, so a description written right under the tag needs a blank line before it. Several tags on one class-like add
up: their taints, and their `except` lists, which leave the methods out of all of them.
`@psalm-taint-source-params none` on a method leaves out that method, and `@psalm-taint-source-params none $param` one
of its parameters:

```php
<?php // --taint-analysis

/** @psalm-taint-sink sql $query */
function query(string $query): void {}

/**
 * @psalm-taint-source-params input except middleware,
 *     updated*
 */
abstract class Component {}

final class Counter extends Component {
    public function middleware(string $name): void {
        query($name);   // no issue
    }

    public function updatedCount(string $count): void {
        query($count);  // no issue
    }

    /** @psalm-taint-source-params none */
    public function format(string $text): void {
        query($text);   // no issue
    }

    /** @psalm-taint-source-params none $locale */
    public function show(string $locale, string $title): void {
        query($locale); // no issue
        query($title);  // TaintedSql
    }
}
```

For the base class of a dependency, write the annotation in a [stub](../running_psalm/configuration.md#stubs). The
annotation of the stub replaces the one of the class of the dependency. With `useDocblockTypes="false"`, Psalm doesn't
apply the taint annotations in the docblocks of functions, methods and classes, this annotation included, but an
annotation in the docblock of a parameter itself still applies. Psalm may then still report a malformed annotation of a
method, but doesn't check this annotation.

Psalm decides it for the class it analyses a body for. A class between the class-like with the annotation and the
controller has actions too. A method that a class inherits from a parent that doesn't extend or implement the
class-like with the annotation isn't an action: Psalm analyses its body for that parent only. If a class extends or
implements two class-likes with the annotation, a method that one of them declares with a body only loses the taints
of that one, but an `except` list of either leaves the method out of both.

A method of a trait follows the rule in each class using the trait, under the name and with the visibility the class
gives it. If `body()` is protected in the trait `Reads` and the class doesn't declare a `body()` of its own,
`use Reads { body as public read; }` makes `read()` an action, and an `except` list names it `read`. A public `body()`
is an action under its own name too. Psalm analyses a trait method in each class using the trait, but the taint graph
nodes of its body are shared: if the method is an action in one of them, the sources it gets there reach the sinks of
the body for all of them.

#### Actions declared by a plugin

A stub can't add the annotation to a class the project declares, and some controllers extend no common class. A plugin
can then call `Codebase::addTaintSourceParams()`, which does what the annotation does on a class or an interface, and
`Codebase::addTaintAction()`, which makes one method an action, like one a route names. Its parameters follow the same
rules. Call them from an `AfterCodebasePopulatedInterface` handler, before the analysis starts:

```php
<?php

namespace Psalm\Example\Plugin;

use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;

final class ControllerActions implements AfterCodebasePopulatedInterface
{
    public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
    {
        $codebase = $event->getCodebase();

        // as `@psalm-taint-source-params input except middleware` on the class
        $codebase->addTaintSourceParams('App\Http\Controllers\Controller', null, ['middleware']);

        // a controller that a route names and that extends no such class
        $codebase->addTaintAction('App\Http\Controllers\ShowComments::__invoke');
    }
}
```

Their second argument is the taints, those of user input (`Codebase::getInputTaints()`) if null. Both return false if
there is no such class, interface or method. `addTaintAction()` also returns false for a method that can't be an
action: a static, non-public or magic method other than `__invoke()`, or one without a body Psalm analyses for that
class, like a method of a class of a dependency or of a trait. Name the method of the class using the trait instead,
with the name the class gives it. The `except` lists of the class-likes above a method don't leave out a method
`addTaintAction()` makes an action, but `@psalm-taint-source-params none` on the method does.

For a method a class inherits, like `ChildPing::ping()` declared by `BasePing`, `addTaintAction()` returns true and
makes the body `BasePing` has an action: Psalm analyses that body once, for `BasePing`, so its parameters are sources
for every class inheriting it. In the long-running modes (the language server, the MCP server), plugins register their
actions once, at startup, and Psalm looks each method up again after a change: a method that moves to another class
stays an action, and one whose class, its parents or their traits (directly or through other traits) are gone is no
action until they are back.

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
