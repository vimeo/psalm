# Custom Taint Sinks

The `@psalm-taint-sink <taint-type> <param-name>` annotation allows you to define a taint sink.

Any tainted value matching the given [taint type](index.md#where-user-input-must-not-go) will be reported as an error by Psalm.

### Example

Here the `PDOWrapper` class has an `exec` method that should not receive tainted SQL, so we can prevent its insertion:

```php
<?php

class PDOWrapper {
    /**
     * @psalm-taint-sink sql $sql
     */
    public function exec(string $sql) : void {}
}
```

A parameter of a method implementing or overriding one with a sink is a sink too, unless it has a
`@psalm-taint-sink` of its own:

```php
<?php
interface Runner {
    /** @psalm-taint-sink shell $command */
    public function run(string $command): void;
}

final class LocalRunner implements Runner {
    public function run(string $command): void {}
}

function deploy(LocalRunner $runner): void {
    $runner->run((string) $_GET["command"]); // TaintedShell
}
```

`@psalm-taint-sink none <param-name>` gives such a parameter no sink. A call through `Runner` is still reported:

```php
<?php
interface Runner {
    /** @psalm-taint-sink shell $command */
    public function run(string $command): void;
}

final class EscapingRunner implements Runner {
    /** @psalm-taint-sink none $command */
    public function run(string $command): void {
        exec("run " . escapeshellarg($command));
    }
}

function deploy(EscapingRunner $runner): void {
    $runner->run((string) $_GET["command"]); // no issue
}
```

### Methods a `@mixin` forwards to

A call of a `@method` reaches the sinks of the method of the same name that `__call()` or `__callStatic()` forwards it to
through a `@mixin`. An argument reaches a parameter of that method when the `@method` parameter taking it has the same
name and position, and both parameters are variadic or both are not. The call also returns what that method returns:
its `@psalm-taint-source`, `@psalm-flow` and `@psalm-taint-escape` apply to the result of the call. If an unpacked
argument, or an argument given to a parameter of another name, decides one of its conditional escapes, the call returns
nothing of it.

```php
<?php
interface Output {
    /** @psalm-taint-sink html $message */
    public function render(string $message): void;
}

/**
 * @mixin Output
 * @method static void render(string $message)
 */
final class View {
    private static Output $output;

    public static function __callStatic(string $name, array $arguments): mixed {
        return self::$output->$name(...$arguments);
    }
}

View::render((string) $_GET["message"]); // TaintedHtml
View::render("Welcome"); // no issue
```

### Redirects

A sink taking a URL the client is redirected to needs the `url_component` and `url_path` taints as well as `redirect`,
as `header()` has: a value after a literal `?` or `#`, or after the host of a URL, has no `redirect` taint.

```php
<?php

final class Redirector {
    /**
     * @psalm-taint-sink redirect $url
     * @psalm-taint-sink url_component $url
     * @psalm-taint-sink url_path $url
     */
    public function to(string $url): void {}
}

function go(Redirector $redirector, string $base): void {
    $redirector->to((string) $_GET["next"]); // TaintedRedirect
    $redirector->to($base . "#" . (string) $_GET["tab"]); // TaintedUrlComponent
}
```

### Values of an array

Append `[*]` to the parameter name to make only the values of the array given to the parameter a sink, not its keys:

```php
<?php

final class TemplateLoader {
    /**
     * @param array<string, string> $templates template names => template sources
     * @psalm-taint-sink eval $templates[*]
     */
    public function __construct(private array $templates) {}
}
```

Here a tainted template name is not reported, a tainted template source is.

### Values under a key of an array

Append a literal key (`['key']`, `["key"]` or `[0]`) to the parameter name to make only the value under that key of
the array given to the parameter a sink:

```php
<?php

interface Client {
    /**
     * @param array<array-key, mixed> $options
     * @psalm-taint-sink shell $options['command']
     */
    public function run(array $options): void;
}

function deploy(Client $client, string $key): void {
    $input = (string) $_GET["input"];

    $client->run(["command" => $input]); // TaintedShell
    $client->run(["label" => $input]);   // no issue
    $client->run([$key => $input]);      // TaintedShell: $key may be "command"
    $client->run($_GET);                 // TaintedShell: its keys aren't known
}
```

### Conditional sinks

Like [conditional escapes](index.md#your-own-escaping-functions), the taint type can be a
conditional type on the parameters. Each call resolves it with its arguments:

```php
<?php

final class Renderer {
    public const ESCAPED = 0;
    public const RAW = 1;

    /**
     * @param array{mode?: self::ESCAPED|self::RAW, ...} $options
     * @psalm-taint-sink ($options is array{mode?: self::ESCAPED, ...} ? null : 'html') $content
     */
    public function render(string $content, array $options = []): void {}
}
```

Here `render($text)` and `render($text, ['mode' => Renderer::ESCAPED])` aren't sinks, while
`render($text, ['mode' => Renderer::RAW])` is an HTML sink. When the mode is only known at runtime, both branches apply.
