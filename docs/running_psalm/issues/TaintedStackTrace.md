# TaintedStackTrace

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when a secret (`user_secret`, `system_secret` or `secret_key`) is passed to a parameter that isn't marked
`#[\SensitiveParameter]`. Stack traces, logs and error reports print the arguments of such a parameter, so they print
the secret too. Psalm reports this issue in PHP 8.2 and later, which have the attribute:

```php
<?php // --taint-analysis

/** @psalm-taint-source user_secret */
function password(): string { return ''; }

function login(string $user, string $password): void {}                               // TaintedStackTrace
function loginSafely(string $user, #[\SensitiveParameter] string $password): void {}  // no issue

login('alice', password());
loginSafely('alice', password());
```

Personal data (`pii`) passed to such a parameter is reported as [TaintedPii](TaintedPii.md).

Psalm reports the parameters of the functions, methods and closures of your code. It doesn't report the parameters of
builtin functions, or a default value that a call doesn't pass:

```php
<?php // --taint-analysis

/** @psalm-taint-source system_secret */
function apiKey(): string { return ''; }

final class Client {
    /** @psalm-taint-source secret_key */
    private const SALT = 'a';

    public function __construct(
        private string $url,
        private string $key,                        // TaintedStackTrace
        #[\SensitiveParameter] private string $token,
        private string $salt = self::SALT,          // no issue: the default value isn't printed
    ) {}
}

new Client('https://example.com', apiKey(), apiKey());
hash_hmac('sha256', 'data', apiKey());              // no issue: a builtin function
```

Each declaration of a method has its own attribute. A call runs one of them, and its stack trace prints the arguments
of that one:

```php
<?php // --taint-analysis

/** @psalm-taint-source user_secret */
function password(): string { return ''; }

interface Authenticator {
    public function authenticate(#[\SensitiveParameter] string $password): void;
}

final class Ldap implements Authenticator {
    #[\Override]
    public function authenticate(string $password): void {}       // TaintedStackTrace
}

function check(Authenticator $authenticator): void {
    $authenticator->authenticate(password());
}
```

## Risk

An exception thrown inside the function, or a warning that prints a backtrace, writes the secret to the logs, to an
error tracker or to the error page.

## Mitigations

- Mark the parameter `#[\SensitiveParameter]`: stack traces then print a `SensitiveParameterValue` object instead of
  the value.

## Further resources

- [CWE-209](https://cwe.mitre.org/data/definitions/209.html)
- [CWE-532](https://cwe.mitre.org/data/definitions/532.html)
- [`SensitiveParameter`](https://www.php.net/manual/en/class.sensitiveparameter.php)
