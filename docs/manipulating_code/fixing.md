# Fixing Code

Psalm is good at finding potential issues in large codebases, but once found, it can be something of a gargantuan task to fix all the issues.

It comes with a tool, called Psalter, that helps you fix code.

You can either run it via its binary

```
vendor/bin/psalter [args]
```

or via Psalm's binary:

```
vendor/bin/psalm --alter [args]
```

## Safety features

Updating code is inherently risky, doing so automatically is even more so. I've added a few features to make it a little more reassuring:

- To see what changes Psalter will make ahead of time, you can run it with `--dry-run`.
- You can target particular versions of PHP via `--php-version`, so that (for example) you don't add nullable typehints to PHP 7.0 code, or any typehints at all to PHP 5.6 code. `--php-version` defaults to `phpVersion` in `psalm.xml`, else to `require.php` in `composer.json`, else to the PHP version Psalm runs on.
- it has a `--safe-types` mode that will only update PHP 7 return typehints with information Psalm has gathered from non-docblock sources of type information (e.g. typehinted params, `instanceof` checks, other return typehints etc.). It also makes [LooseEqualityComparison](#looseequalitycomparison) keep the comparisons of docblock types
- using `--allow-backwards-incompatible-changes=false` you can make sure to not create backwards incompatible changes


## Plugins

You can pass in your own manipulation plugins e.g.
```bash
vendor/bin/psalter --plugin=vendor/vimeo/psalm/examples/plugins/ClassUnqualifier.php --dry-run
```

The above example plugin converts all unnecessarily qualified classnames in your code to shorter aliased versions.

Plugins enabled in `psalm.xml` can also make the issues they report fixable with `--issues`, when [they support it](../running_psalm/plugins/authoring_plugins.md#fixing-plugin-issues-with-psalter).

## Supported fixes

This initial release provides support for the following alterations, corresponding to the names of issues Psalm finds.
To fix all of these at once, run `vendor/bin/psalter --issues=all`
The `all` list does not include `MissingPureAnnotation`, `MissingImmutableAnnotation` and `MissingThrowsDocblock`: name them explicitly, e.g. `--issues=MissingPureAnnotation,MissingImmutableAnnotation`.

### MissingReturnType

Running `vendor/bin/psalter --issues=MissingReturnType --php-version=7.0` on

```php
<?php
function foo() {
  return "hello";
}
```

gives

```php
<?php
function foo() : string {
  return "hello";
}
```

and running `vendor/bin/psalter --issues=MissingReturnType --php-version=5.6` on

```php
<?php
function foo() {
  return "hello";
}
```

gives

```php
<?php
/**
 * @return string
 */
function foo() {
  return "hello";
}
```

### MissingClosureReturnType

As above, except for closures

### InvalidReturnType

Running `vendor/bin/psalter --issues=InvalidReturnType` on

```php
<?php
/**
 * @return int
 */
function foo() {
  return "hello";
}
```

gives

```php
<?php
/**
 * @return string
 */
function foo() {
  return "hello";
}
```

There's also support for return typehints, so running `vendor/bin/psalter --issues=InvalidReturnType` on

```php
<?php
function foo() : int {
  return "hello";
}
```

gives

```php
<?php
function foo() : string {
  return "hello";
}
```

### InvalidNullableReturnType

Running `vendor/bin/psalter --issues=InvalidNullableReturnType  --php-version=7.1` on

```php
<?php
function foo() : string {
  return rand(0, 1) ? "hello" : null;
}
```

gives

```php
<?php
function foo() : ?string {
  return rand(0, 1) ? "hello" : null;
}
```

and running `vendor/bin/psalter --issues=InvalidNullableReturnType  --php-version=7.0` on

```php
<?php
function foo() : string {
  return rand(0, 1) ? "hello" : null;
}
```

gives

```php
<?php
/**
 * @return string|null
 */
function foo() {
  return rand(0, 1) ? "hello" : null;
}
```

### InvalidFalsableReturnType

Running `vendor/bin/psalter --issues=InvalidFalsableReturnType` on

```php
<?php
function foo() : string {
  return rand(0, 1) ? "hello" : false;
}
```

gives

```php
<?php
/**
 * @return string|false
 */
function foo() {
  return rand(0, 1) ? "hello" : false;
}
```

### MissingParamType

Running `vendor/bin/psalter --issues=MissingParamType` on

```php
<?php
class C {
  public static function foo($s) : void {
    echo $s;
  }
}
C::foo("hello");
```

gives

```php
<?php
class C {
  /**
   * @param string $s
   */
  public static function foo($s) : void {
    echo $s;
  }
}
C::foo("hello");
```

### MissingPropertyType

Running `vendor/bin/psalter --issues=MissingPropertyType` on

```php
<?php
class A {
    public $foo;
    public $bar;
    public $baz;

    public function __construct()
    {
        if (rand(0, 1)) {
            $this->foo = 5;
        } else {
            $this->foo = "hello";
        }

        $this->bar = "baz";
    }

    public function setBaz() {
        $this->baz = [1, 2, 3];
    }
}
```

gives

```php
<?php
class A {
    /**
     * @var string|int
     */
    public $foo;

    public string $bar;

    /**
     * @var array<int, int>|null
     * @psalm-var non-empty-list<int>|null
     */
    public $baz;

    public function __construct()
    {
        if (rand(0, 1)) {
            $this->foo = 5;
        } else {
            $this->foo = "hello";
        }

        $this->bar = "baz";
    }

    public function setBaz() {
        $this->baz = [1, 2, 3];
    }
}
```

### UndefinedThisPropertyAssignment and UndefinedThisPropertyFetch

Running `vendor/bin/psalter --issues=UndefinedThisPropertyAssignment,UndefinedThisPropertyFetch` on

```php
<?php
class Test {
    function fun1(): void {
        $this->intProps = 123;
        $this->objectProps = new Test();
    }
}
```

gives

```php
<?php
class Test {
    public $intProps;

    public $objectProps;

    function fun1(): void {
        $this->intProps = 123;
        $this->objectProps = new Test();
    }
}
```

and running `vendor/bin/psalter --issues=MissingPropertyType` then gives them types. Properties used in traits and readonly classes, properties a subclass declares, and those of a class that it or a subclass gives `__get()` or `__set()`, are left as they are.

### MismatchingDocblockParamType

Given

```php
<?php
class A {}
class B extends A {}
class C extends A {}
class D {}
```

running `vendor/bin/psalter --issues=MismatchingDocblockParamType` on
```php
<?php
/**
 * @param B|C $first
 * @param D $second
 */
function foo(A $first, A $second) : void {}
```

gives

```php
<?php
/**
 * @param B|C $first
 * @param A $second
 */
function foo(A $first, A $second) : void {}
```

### MismatchingDocblockReturnType

Running `vendor/bin/psalter --issues=MismatchingDocblockReturnType` on
```php
<?php
/**
 * @return int
 */
function foo() : string {
  return "hello";
}
```

gives

```php
<?php
/**
 * @return string
 */
function foo() : string {
  return "hello";
}
```

### LessSpecificReturnType

Running `vendor/bin/psalter --issues=LessSpecificReturnType` on

```php
<?php
function foo() : ?string {
  return "hello";
}
```

gives

```php
<?php
function foo() : string {
  return "hello";
}
```

### PossiblyUndefinedVariable

Running `vendor/bin/psalter --issues=PossiblyUndefinedVariable` on

```php
<?php
function foo()
{
    if (rand(0, 1)) {
      $a = 5;
    }
    echo $a;
}
```

gives

```php
<?php
function foo()
{
    $a = null;
    if (rand(0, 1)) {
      $a = 5;
    }
    echo $a;
}
```


### PossiblyUndefinedGlobalVariable

Running `vendor/bin/psalter --issues=PossiblyUndefinedGlobalVariable` on

```php
<?php
if (rand(0, 1)) {
  $a = 5;
}
echo $a;
```

gives

```php
<?php
$a = null;
if (rand(0, 1)) {
  $a = 5;
}
echo $a;
```

### UnusedMethod

This removes private unused methods.

Running `vendor/bin/psalter --issues=UnusedMethod` on

```php
<?php
class A {
    private function foo() : void {}
}

new A();
```

gives

```php
<?php
class A {

}

new A();
```

### PossiblyUnusedMethod

This removes protected/public unused methods, except constructors.

Running `vendor/bin/psalter --issues=PossiblyUnusedMethod` on

```php
<?php
class A {
    protected function foo() : void {}
    public function bar() : void {}
}

new A();
```

gives

```php
<?php
class A {

}

new A();
```

### UnusedProperty

This removes private unused properties, except properties that are still written.

Running `vendor/bin/psalter --issues=UnusedProperty` on

```php
<?php
class A {
    /** @var string */
    private $foo;
}

new A();
```

gives

```php
<?php
class A {

}

new A();
```

### PossiblyUnusedProperty

This removes protected/public unused properties, except properties that are still written.

Running `vendor/bin/psalter --issues=PossiblyUnusedProperty` on

```php
<?php
class A {
    /** @var string */
    public $foo;

    /** @var string */
    protected $bar;
}

new A();
```

gives

```php
<?php
class A {

}

new A();
```

### UnusedVariable

This removes unused variables.

Running `vendor/bin/psalter --issues=UnusedVariable` on

```php
<?php
function foo(string $s) : void {
    $a = 5;
    $b = 6;
    $c = $b += $a -= intval($s);
    echo "foo";
}
```

gives

```php
<?php
function foo(string $s) : void {
    echo "foo";
}
```

### UnnecessaryVarAnnotation

This removes unused `@var` annotations

Running `vendor/bin/psalter --issues=UnnecessaryVarAnnotation` on

```php
<?php
function foo() : string {
    return "hello";
}

/** @var string */
$a = foo();
```

gives

```php
<?php
function foo() : string {
    return "hello";
}

$a = foo();
```

### UnusedPsalmSuppress

This removes the issues a `@psalm-suppress` annotation suppresses in vain, the annotation once it suppresses none, and
the docblock once it is empty

Running `vendor/bin/psalter --issues=UnusedPsalmSuppress` on

```php
<?php
/** @psalm-suppress MixedAssignment */
$a = 5;

function f(mixed $m): void {
    /**
     * @psalm-suppress MixedAssignment, InvalidArgument
     */
    $b = $m;
    echo (string) $b;
}
```

gives

```php
<?php
$a = 5;

function f(mixed $m): void {
    /**
     * @psalm-suppress MixedAssignment
     */
    $b = $m;
    echo (string) $b;
}
```

### ParamNameMismatch

This aligns child class param names with their parent.

Running `vendor/bin/psalter --issues=ParamNameMismatch` on

```php
<?php

class A {
    public function foo(string $str, bool $b = false) : void {}
}

class AChild extends A {
    public function foo(string $string, bool $b = false) : void {
        echo $string;
    }
}
```

gives

```php
<?php

class A {
    public function foo(string $str, bool $b = false) : void {}
}

class AChild extends A {
    public function foo(string $str, bool $b = false) : void {
        echo $str;
    }
}
```

### LegacySyntax

This replaces `empty` in an array type with `array{}`.

Running `vendor/bin/psalter --issues=LegacySyntax` on

```php
<?php

/**
 * @param list<empty> $ids
 * @return array<string, list<empty>>
 */
function none(array $ids): array {
    return ['a' => $ids];
}
```

gives

```php
<?php

/**
 * @param array{} $ids
 * @return array<string, array{}>
 */
function none(array $ids): array {
    return ['a' => $ids];
}
```

### LooseEqualityComparison

This replaces `==` with `===`, and `!=` and `<>` with `!==`, when they give the same result for every value of the
compared types.

Running `vendor/bin/psalter --issues=LooseEqualityComparison --php-version=8.0` on

```php
<?php

function f(int $i, string $s, string $t, float $f): bool {
    return $i == 0 || $s <> 'abc' || $t == '10' || $f == 1.0;
}
```

gives

```php
<?php

function f(int $i, string $s, string $t, float $f): bool {
    return $i === 0 || $s !== 'abc' || $t == '10' || $f == 1.0;
}
```

By default Psalter trusts docblock types too. PHP doesn't check them, so both operators give the same result only if the
docblocks are right. With `--safe-types` Psalter keeps the comparison if only a docblock rules out a value for which the
result would change:

```php
<?php

final class User {
    public int $id = 0;
    /** @var int */
    public $verified = 0;
}

/**
 * @param int $doc
 * @param int $wide
 */
function g(User $user, string $s, $doc, int|string $wide): void {
    if ($user->id == 1) {}            // becomes $user->id === 1
    if ($user->verified == 1) {}      // stays
    if ($doc == 1) {}                 // stays
    if ($wide == 1) {}                // stays, PHP accepts a string too
    if ((int) $doc == 1) {}           // becomes (int) $doc === 1
    if (is_int($doc) && $doc == 1) {} // becomes $doc === 1
    if (!is_int($doc)) {
        error_log('not an int');
    }
    if ($doc == 1) {}                 // stays, $doc may still not be an int
    if (strlen($s) == 0) {}           // stays, Psalm types strlen() with a docblock
}
```

It still trusts docblocks for the class of an object, some array keys, and the arrays `@param-out` describes:

```php
<?php

final class User {
    public int $id = 0;
}

/**
 * @param User $user
 * @param list<int> $ids
 */
function h($user, array $ids): void {
    if ($user->id == 1) {}    // becomes $user->id === 1, though only the docblock says that $user is a User
    foreach ($ids as $key => $id) {
        if ($key == 0) {}     // stays
    }
    foreach (array_keys($ids) as $key) {
        if ($key == 0) {}     // becomes $key === 0, though only the docblock says that $ids is a list
    }
}
```
