# Adding assertions

Psalm has five docblock annotations that allow you to specify that a function verifies facts about variables and properties:

- `@psalm-assert` (used when throwing an exception)
- `@psalm-assert-if-true`/`@psalm-assert-if-false` (used when returning a `bool`)
- `@psalm-if-this-is`/`@psalm-this-out` (used when calling a method)

A list of acceptable assertions [can be found here](assertion_syntax.md).

## Examples

If you have a class that verified its input is an array of strings, you can make that clear to Psalm:

```php
<?php
/** @psalm-assert string[] $arr */
function validateStringArray(array $arr) : void {
    foreach ($arr as $s) {
        if (!is_string($s)) {
          throw new UnexpectedValueException('Invalid value ' . gettype($s));
        }
    }
}
```

This enables you to call the `validateStringArray` function on some data and have Psalm understand that the given data *must* be an array of strings:

```php
<?php
function takesString(string $s) : void {}
function takesInt(int $s) : void {}

function takesArray(array $arr) : void {
    takesInt($arr[0]); // this is fine

    validateStringArray($arr);

    takesInt($arr[0]); // this is an error

    foreach ($arr as $a) {
        takesString($a); // this is fine
    }
}
```

Similarly, `@psalm-assert-if-true` and `@psalm-assert-if-false` will filter input if the function/method returns `true` and `false` respectively:

```php
<?php
class A {
    public function isValid() : bool {
        return (bool) rand(0, 1);
    }
}
class B extends A {
    public function bar() : void {}
}

/**
 * @psalm-assert-if-true B $a
 */
function isValidB(A $a) : bool {
    return $a instanceof B && $a->isValid();
}

/**
 * @psalm-assert-if-false B $a
 */
function isInvalidB(A $a) : bool {
    return !$a instanceof B || !$a->isValid();
}

function takesA(A $a) : void {
    if (isValidB($a)) {
        $a->bar();
    }

    if (isInvalidB($a)) {
        // do something
    } else {
        $a->bar();
    }

    $a->bar(); //error
}
```

Combined, each side gets its own assertions:

```php
<?php
/**
 * @psalm-assert-if-true string $s
 * @psalm-assert-if-true null $i
 * @psalm-assert-if-false null $s
 * @psalm-assert-if-false int $i
 */
function hasString(?string $s, ?int $i): bool {
    return $s !== null;
}

function f(?string $s, ?int $i): int {
    if (hasString($s, $i)) {
        return strlen($s); // $s is string
    }

    return $i; // $i is int
}
```

As well as getting Psalm to understand that the given data must be a certain type, you can also show that a variable must be not null:

```php
<?php
/**
 * @psalm-assert !null $value
 */
function assertNotNull($value): void {
  // Some check that will mean the method will only complete if $value is not null.
}
```

And you can check on null values:

```php
<?php
/**
 * @psalm-assert-if-true null $value
 */
function isNull($value): bool {
  return ($value === null);
}
```

### Asserting empty values

In an assertion, `empty` and `falsy` are the values `empty()` is true for, also inside a union or a generic (elsewhere, `empty` is `never`):

```php
<?php
/** @psalm-assert empty $value */
function isEmpty(mixed $value): void {}

/** @psalm-assert iterable<empty|null> $value */
function allNullOrEmpty(mixed $value): void {}

/** @param list<int|bool> $l */
function f(?string $s, array $l): void {
  isEmpty($s);
  /** @psalm-check-type-exact $s = ''|'0'|null */
  allNullOrEmpty($l);
  /** @psalm-check-type-exact $l = list<0|false> */
}
```

### Asserting that an array key exists

`array-key-exists` asserts that the array in one parameter has the key held by another parameter. The same works with `@psalm-assert-if-true` and `@psalm-assert-if-false` (`!array-key-exists` asserts the opposite):

```php
<?php
/**
 * @psalm-assert array-key-exists $array[$key]
 */
function check(int|string $key, array $array): void {
  if (!array_key_exists($key, $array)) {
    throw new RuntimeException();
  }
}

function f(array $array, int $key): void {
  check(0, $array);
  echo $array[0]; // no PossiblyUndefinedIntArrayOffset
  check($key, $array);
  echo $array[$key]; // no PossiblyUndefinedIntArrayOffset
  check(strtoupper("a"), $array); // asserts nothing: the key is neither a literal nor a variable
}
```

### Asserting the SAPI

`PHP_SAPI` (or `php_sapi_name()`) can be the target of an assertion, so a function guarding the SAPI works like the
check in it. Code after `requireCli()`, or inside `if (isCli())`, runs from the command line: it can call
[`@psalm-cli-only`](../running_psalm/issues/CliOnlyCall.md) code, and what it prints
[isn't HTML](../security_analysis/index.md#command-line-code):

```php
<?php
/**
 * @psalm-assert 'cli' PHP_SAPI
 */
function requireCli(): void {
  if (PHP_SAPI !== 'cli') {
    throw new LogicException('Run it from the command line');
  }
}

/**
 * @psalm-assert-if-true 'cli' PHP_SAPI
 */
function isCli(): bool {
  return PHP_SAPI === 'cli';
}
```

### Asserting with a conditional return type

A [conditional return type](type_syntax/conditional_types.md) on a parameter asserts its condition, as `@psalm-assert-if-true` and `@psalm-assert-if-false` do for `true : false`, and `@psalm-assert` for `void : never`, unless the docblock asserts on that parameter:

```php
<?php
/** @return ($value is int ? true : false) */
function isInt(mixed $value): bool {
  return is_int($value);
}

/** @return ($value is string ? void : never) */
function assertString(mixed $value): void {
  if (!is_string($value)) {
    throw new InvalidArgumentException('not a string');
  }
}

function f(int|string $a, mixed $b): void {
  if (isInt($a)) {
    /** @psalm-check-type-exact $a = int */
  } else {
    /** @psalm-check-type-exact $a = string */
  }
  assertString($b);
  /** @psalm-check-type-exact $b = string */
}
```

### Asserting return values of methods

You can also use the `@psalm-assert-if-true` and `@psalm-assert-if-false` annotations to assert return values of
methods inside classes. As you can see, Psalm even allows you to specify multiple annotations in the same DocBlock:

```php
<?php
/**
 * @psalm-immutable
 */
class Result {
    /**
     * @var ?Exception
     */
    private $exception;

    /**
     * @psalm-assert-if-true Exception $this->exception
     * @psalm-assert-if-true Exception $this->getException()
     */
    public function hasException(): bool {
        return $this->exception !== null;
    }

    public function getException(): ?Exception {
        return $this->exception;
    }

    public function foo(): string {
        if( $this->hasException() ) {
            // Psalm now knows that $this->exception is an instance of Exception
            return $this->exception->getMessage();
        }

        return "";
    }
}

$result = new Result;

if( $result->hasException() ) {
    // Psalm now knows that $result->getException() will return an instance of Exception
    echo $result->getException()->getMessage();
}
```

The assertion on `$this->getException()` only holds because Psalm knows `getException()` doesn't change the object, here because the class is annotated as [immutable](https://psalm.dev/docs/annotating_code/supported_annotations/#psalm-immutable). A final class, or a getter annotated `@psalm-capabilities read-props`, works too. Otherwise, enable [method call memoization](https://psalm.dev/docs/running_psalm/configuration/#memoizemethodcallresults) in the config file.

An assertion can be about what a method returns for some arguments. They are parameters of the asserting method or
literals, and the assertion holds for calls given the same values:

```php
<?php
final class Translations {
    /** @param array<string, string> $translations */
    public function __construct(private array $translations) {}

    /** @psalm-capabilities read-props */
    public function get(string $locale): ?string {
        return $this->translations[$locale] ?? null;
    }

    /**
     * @psalm-capabilities read-props
     * @psalm-assert-if-true !null $this->get($locale)
     */
    public function has(string $locale): bool {
        return isset($this->translations[$locale]);
    }
}

function greet(Translations $translations, string $locale): string {
    if ($translations->has($locale)) {
        return $translations->get($locale); // string
    }

    return $translations->get('en') ?? 'Hello'; // ?string
}
```


You can use `@psalm-this-out` to change the template arguments of a method after a method call, to reflect changes to the object's internal state.  
You can also make assertions on the object's template arguments using `@psalm-if-this-is`.  


```php
<?php

/**
 * @template T
 */
class a {
    /**
     * @var list<T>
     */
    private array $data;
    /**
     * @param T $data
     */
    public function __construct($data) {
        $this->data = [$data];
    }
    /**
     * @template NewT
     * 
     * @param NewT $data
     * 
     * @psalm-this-out self<T|NewT>
     * 
     * @return void
     */
    public function addData($data) {
        /** @var self<T|NewT> $this */
        $this->data []= $data;
    }
    /**
     * @template NewT
     * 
     * @param NewT $data
     * 
     * @psalm-this-out self<NewT>
     * 
     * @return void
     */
    public function setData($data) {
        /** @var self<NewT> $this */
        $this->data = [$data];
    }
    /**
     * @psalm-if-this-is a<int>
     */
    public function test(): void {
    }
}

$i = new a(123);
// OK - $i is a<123>
$i->test();

$i->addData(321);
// OK - $i is a<123|321>
$i->test();

$i->setData("test");
// IfThisIsMismatch - Class is not a<int> as required by psalm-if-this-is
$i->test();
```

`@psalm-this-out` (and its aliases `@psalm-self-out`, `@phpstan-self-out` and `@phpstan-this-out`) also accepts a conditional type keyed off one of the method's parameters, e.g. `@phpstan-this-out ($key is null ? static<TKey|int, TValue> : $this)`. The branch is resolved from the argument passed at each call site, so a call that omits `$key` (or passes `null`) infers a different resulting type than one that passes a concrete value. `@psalm-if-this-is` does not support this form, since its condition must be known before the call's arguments are analyzed.
