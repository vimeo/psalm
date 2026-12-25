# TaintedPii

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when personal data is written to a log or to debug output. Personal data (`pii`) is what a function marked
`@psalm-taint-source pii` returns, and only a source that names `pii` gives it:

```php
<?php // --taint-analysis

use Psr\Log\LoggerInterface;

final class Customer {
    /** @psalm-taint-source pii */
    public function getEmail(): string { return ''; }

    /** @psalm-taint-source ~header */
    public function getPhone(): string { return ''; }
}

function logLogin(LoggerInterface $logger, Customer $customer): void {
    $email = $customer->getEmail();

    error_log('Login of ' . $email);             // TaintedPii
    syslog(LOG_INFO, $email);                    // TaintedPii
    $logger->info('Login of ' . $email);         // TaintedPii
    $logger->info('Login', ['email' => $email]); // TaintedPii
    var_dump($email);                            // TaintedPii
    $dump = print_r($email, true);               // no issue: print_r() returns the dump
    $logger->debug($dump);                       // TaintedPii

    error_log(hash('sha256', $email));           // no issue: a hash removes pii
    echo $email;                                 // no issue: showing it to its owner is fine
    printf('<b>%s</b>', $email);                 // no issue
    error_log($customer->getPhone());            // no issue: a complement doesn't give pii
    var_dump($customer);                         // no issue: an object carries none of the taints of its getters
}
```

`error_log()`, `syslog()`, `trigger_error()` and `user_error()` are sinks of their message, not of their other
arguments, and `openlog()` of the ident it puts at the start of every line. `print_r()` and `var_export()` when they
print, `debug_zval_dump()`, Symfony's `dump()` and `dd()`, and Monolog's `Logger::addRecord()` are sinks too. So is
every method of `Psr\Log\LoggerInterface`, in every class that implements it.

In PHP 8.2 and later, Psalm reports personal data passed to a parameter that isn't marked `#[\SensitiveParameter]`,
because stack traces print its arguments. It checks the functions, methods and closures of your code, not builtin
functions. Mark the parameter your own logger writes both `@psalm-taint-sink log` and `#[\SensitiveParameter]`:

```php
<?php // --taint-analysis

/** @psalm-taint-source pii */
function customerName(): string { return ''; }

function greet(string $name): void {}                              // TaintedPii
function greetSafely(#[\SensitiveParameter] string $name): void {} // no issue
greet(customerName());
greetSafely(customerName());
strlen(customerName());                                            // no issue: a builtin function

/** @psalm-taint-sink log $message */
function audit(#[\SensitiveParameter] string $message): void {}    // TaintedPii: a log sink
audit(customerName());

/** @psalm-taint-escape pii */
function mask(#[\SensitiveParameter] string $name): string { return $name[0] . '***'; }
error_log(mask(customerName()));                                   // no issue
```

Use `pii` in sources and `log` in sinks: `log` names what logs must not get, which may be more than `pii` in a later
version. Secrets have their own issues: [TaintedUserSecret](TaintedUserSecret.md),
[TaintedSystemSecret](TaintedSystemSecret.md) and [TaintedStackTrace](TaintedStackTrace.md).

## Risk

Logs, debug output and stack traces are kept longer and read by more people than the database the personal data comes
from. Privacy laws (GDPR, CCPA) may make a leak of them a reportable breach.

## Mitigations

- Log an id or a hash of the value (`hash('sha256', $email)`) instead of the value. A hash of guessable data, like an
  email address, can still be matched: use `hash_hmac()` with a secret key where that matters.
- Mask the value in a function marked `@psalm-taint-escape pii`.
- Mark the parameters that take personal data `#[\SensitiveParameter]`.

## Further resources

- [CWE-359](https://cwe.mitre.org/data/definitions/359.html)
- [CWE-532](https://cwe.mitre.org/data/definitions/532.html)
- [CWE-209](https://cwe.mitre.org/data/definitions/209.html)
