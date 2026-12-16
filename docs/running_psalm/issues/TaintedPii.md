# TaintedPii

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when personal data (a value a `@psalm-taint-source pii` gives) is written to a log or to debug output. Showing
it to its owner is fine, so `echo`, `print`, `printf()` and the response aren't sinks of it:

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
function maskPhone(string $phone): string { return '***' . substr($phone, -2); }

function logLogin(LoggerInterface $logger): void {
    $logger->info('Login of ' . customerPhone());                    // TaintedPii
    $logger->info('Login', ['phone' => customerPhone()]);            // TaintedPii
    $logger->info('Login', ['phone' => maskPhone(customerPhone())]); // no issue
    $summary = print_r(['phone' => customerPhone()], true);          // no issue: print_r() returns it
    $logger->debug($summary);                                        // TaintedPii
}
```

Only a source naming `pii` gives it: a complement like `@psalm-taint-source ~header` doesn't. To declare a sink of
your own logger, use `@psalm-taint-sink log $message`: `log` names what logs must not get, `pii`.

## Risk

Logs and debug output are often kept longer, and read by more people, than the database the personal data comes from,
without its access controls. Whoever reads them gets the data, and privacy laws (GDPR, CCPA) may make a leak of them a
reportable breach.

## Mitigations

- Log an id, or a hash of the value (`hash('sha256', $email)`), instead of the value. A hash of guessable data, like an
  email address, can still be matched: use `hash_hmac()` with a secret key where that matters.
- Mask the value in a function marked `@psalm-taint-escape pii`.

## Further resources

- [CWE-359](https://cwe.mitre.org/data/definitions/359.html)
- [CWE-532](https://cwe.mitre.org/data/definitions/532.html)
