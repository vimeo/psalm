# TaintedTimingComparison

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when code compares the result of a cryptographic function, or another secret, with `===`, `strcmp()`,
`in_array()` or another comparison that stops at the first byte that differs. An attacker who measures how long the
comparison takes learns how much of the secret their input matches. Use `hash_equals()` instead:

```php
<?php // --taint-analysis

$body = (string) file_get_contents('php://input');
$given = (string) $_SERVER['HTTP_X_SIGNATURE'];
$expected = hash_hmac('sha256', $body, (string) getenv('WEBHOOK_KEY'));

if ($expected === $given) {}                     // TaintedTimingComparison
if (strcmp($expected, $given) === 0) {}          // TaintedTimingComparison
if (in_array($given, [$expected], true)) {}      // TaintedTimingComparison
if (hash_equals($expected, $given)) {}           // no issue
if ($expected === 'abc') {}                      // no issue: compared with a literal
```

## Keys and passwords

Psalm reports every comparison of the result of a function that takes a key or a password, such as `hash_hmac()`,
`hash_pbkdf2()`, `hash_hkdf()`, `crypt()`, `password_hash()` or `sodium_crypto_auth()`. Psalm follows the result through
the functions that return it. If the result comes through a property or an argument, Psalm only reports a comparison
with user input:

```php
<?php // --taint-analysis

function check(string $password, string $stored): void {
    if (crypt($password, $stored) === $stored) {}             // TaintedTimingComparison
    if (hash_equals($stored, crypt($password, $stored))) {}   // no issue
    if (password_verify($password, $stored)) {}               // no issue
}
```

## Plain hashes

Psalm reports a comparison of a plain hash, such as `md5()`, `sha1()` or `hash()`, if the hash is compared with user
input, or is a hash of user input. Psalm doesn't report checksums of other data, or algorithms that aren't
cryptographic, such as `crc32b` or `xxh128`. Psalm follows a plain hash through the functions that return it, but not
through properties or arguments:

```php
<?php // --taint-analysis

function login(string $stored): void {
    $given = (string) $_POST['password'];

    if (md5($given) === $stored) {}                     // TaintedTimingComparison
    if (sha1('a') === $given) {}                        // TaintedTimingComparison
    if (md5_file('a.txt') === $stored) {}               // no issue: a checksum
    if (md5($given) === ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) {} // no issue: an ETag
    if (hash('xxh128', $given) === $stored) {}          // no issue: not cryptographic
}

login('5f4dcc3b5aa765d61d8327deb882cf99');

function sign(string $data): string {
    return md5($data . 'key');
}

if (sign('id=1') === (string) $_GET['sign']) {}         // TaintedTimingComparison
```

## Your own secrets

Add the `secret_key` taint to the functions and constants that hold your own secrets, such as tokens. Psalm reports
every comparison of the value they return, or of its hashes. If the value comes through a property or an argument, Psalm
only reports a comparison with user input. Psalm treats the `system_secret` taint the same way:

```php
<?php // --taint-analysis

/** @psalm-taint-source secret_key */
function newToken(): string {
    return bin2hex(random_bytes(16));
}

final class Signer {
    /** @psalm-taint-source secret_key */
    private const SALT = 'MIASfjaspijf0';

    public static function sign(string $data): string {
        return hash('sha256', $data . self::SALT);
    }
}

function check(string $given): void {
    if (newToken() === $given) {}             // TaintedTimingComparison
    if (Signer::sign('id=1') === $given) {}   // TaintedTimingComparison
}
```

If a method returns both secrets and other values, use a
[conditional source](../../security_analysis/custom_taint_sources.md#conditional-sources):

```php
<?php // --taint-analysis

final class Config {
    /** @psalm-taint-source ($key is 'salt' ? 'secret_key' : null) */
    public static function get(string $key): string { return ''; }
}

function check(string $given): void {
    if (hash('sha256', 'id=1' . Config::get('salt')) === $given) {}   // TaintedTimingComparison
    if (hash('sha256', 'id=1' . Config::get('name')) === $given) {}   // no issue
}
```

If a function leaks a parameter through its timing in another way, for example because it looks up a token in a
database, add `@psalm-taint-sink secret_key` for the parameter. Psalm then reports this issue if a call passes a
`secret_key` to it.

## Risk

An attacker who can measure the response time can guess the secret byte by byte. If the secret is a signature, a CSRF
token or an API key, the attacker can then forge the requests it protects.

## Mitigations

- Compare with `hash_equals($secret, $input)`, which doesn't stop at the first byte that differs.
- Check passwords with `password_verify($password, $hash)`.

## Further resources

- [CWE-208](https://cwe.mitre.org/data/definitions/208.html)
- [`hash_equals()`](https://www.php.net/manual/en/function.hash-equals.php)
