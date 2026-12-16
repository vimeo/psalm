# TaintedPii

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when personal data (a value a `@psalm-taint-source pii` gives) is written to a log or to debug output, or
passed to a parameter that stack traces print. Showing it to its owner is fine, so `echo`, `print`, `printf()` and the
response aren't sinks of it:

```php
<?php // --taint-analysis

/** @psalm-taint-source pii */
function customerEmail(): string { return ''; }

$email = customerEmail();
error_log('Login of ' . $email);              // TaintedPii
var_dump($email);                             // TaintedPii
error_log(hash('sha256', $email));            // no issue
echo $email;                                  // no issue
```

Psalm reports personal data passed to `error_log()`, `syslog()`, the message and the context of the methods of
`Psr\Log\LoggerInterface` (and so of Monolog and of your own loggers), Monolog's `Logger::addRecord()`, `var_dump()`,
`debug_zval_dump()`, and `print_r()` and `var_export()` when they print:

```php
<?php // --taint-analysis

use Psr\Log\LoggerInterface;

/** @psalm-taint-source pii */
function customerPhone(): string { return ''; }

/** @psalm-taint-escape pii */
function maskPhone(#[\SensitiveParameter] string $phone): string { return '***' . substr($phone, -2); }

function logLogin(LoggerInterface $logger): void {
    $logger->info('Login of ' . customerPhone());                    // TaintedPii
    $logger->info('Login', ['phone' => customerPhone()]);            // TaintedPii
    $logger->info('Login', ['phone' => maskPhone(customerPhone())]); // no issue
    $summary = print_r(['phone' => customerPhone()], true);          // no issue: print_r() returns it
    $logger->debug($summary);                                        // TaintedPii
}
```

In PHP 8.2 and later, Psalm reports personal data passed to a parameter that isn't marked `#[\SensitiveParameter]`, as
[TaintedStackTrace](TaintedStackTrace.md) does for secrets:

```php
<?php // --taint-analysis

/** @psalm-taint-source pii */
function customerName(): string { return ''; }

function greet(string $name): string { return 'Hello ' . $name; }                              // TaintedPii
function greetSafely(#[\SensitiveParameter] string $name): string { return 'Hello ' . $name; } // no issue

echo greet(customerName());
echo greetSafely(customerName());
```

Psalm follows the values the sources give. An object holding them, like the `Customer` itself, carries none of the
taints of its getters:

```php
<?php // --taint-analysis

use Psr\Log\LoggerInterface;

final class Customer {
    /** @psalm-taint-source pii */
    public function getEmail(): string { return ''; }
}

function logCustomer(LoggerInterface $logger, Customer $customer): void {
    $logger->info('Login', ['email' => $customer->getEmail()]); // TaintedPii
    $logger->info('Login', ['customer' => $customer]);          // no issue
    var_dump($customer);                                        // no issue
}
```

Mark the sources of personal data `@psalm-taint-source pii`: a complement like `@psalm-taint-source ~header` doesn't
give it. Declare the sinks of your own logger with `@psalm-taint-sink log $message`. `log` names what logs must not
get, which may be more than `pii` in a later version, so use `log` for sinks and `pii` for sources. In PHP 8.2 and
later, mark that parameter `#[\SensitiveParameter]` too, or that parameter is also reported.

## Risk

Logs, debug output and stack traces are often kept longer, and read by more people, than the database the personal
data comes from, without its access controls. Whoever reads them gets the data, and privacy laws (GDPR, CCPA) may make
a leak of them a reportable breach.

## Mitigations

- Log an id, or a hash of the value (`hash('sha256', $email)`), instead of the value. A hash of guessable data, like an
  email address, can still be matched: use `hash_hmac()` with a secret key where that matters.
- Mask the value in a function marked `@psalm-taint-escape pii`.
- Mark the parameters that take personal data `#[\SensitiveParameter]`.

## Further resources

- [CWE-359](https://cwe.mitre.org/data/definitions/359.html)
- [CWE-532](https://cwe.mitre.org/data/definitions/532.html)
- [CWE-209](https://cwe.mitre.org/data/definitions/209.html)
