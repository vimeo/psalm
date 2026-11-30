# TaintedTimingComparison

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when code compares a secret with user input using `==`, `===`, `!=`, `!==`, `strcmp()`, `strcasecmp()`,
`strncmp()`, `strncasecmp()` or `substr_compare()`. These stop at the first byte that differs. An attacker who measures
how long the comparison takes learns how much of the secret their input matches.

```php
<?php // --taint-analysis

/** @psalm-taint-source secret_key */
function newToken(): string {
    return bin2hex(random_bytes(16));
}

$_SESSION['csrf'] = newToken();

function check(string $given): bool {
    $expected = (string) $_SESSION['csrf'];

    $expected === $given;                     // TaintedTimingComparison
    strcmp($expected, $given) === 0;          // TaintedTimingComparison
    hash_equals($expected, $given);           // no issue
    return hash('sha256', $given) === hash('sha256', $expected); // no issue: a hash of user input isn't user input
}

check((string) $_POST['csrf']);
```

A value is a secret if it has the `secret_key` or `system_secret` taint:

```php
<?php // --taint-analysis

final class Signer {
    /** @psalm-taint-source secret_key */
    private const SALT = 'MIASfjaspijf0';

    public static function sign(string $data): string {
        return hash('sha256', $data . self::SALT);
    }
}

/** @psalm-taint-source system_secret */
function apiKey(): string { return ''; }

$given = (string) $_GET['sign'];

Signer::sign('id=1') === $given;                       // TaintedTimingComparison
hash_hmac('sha256', 'id=1', apiKey()) === $given;      // no issue: hash_hmac() only keeps secret_key
apiKey() === $given;                                   // TaintedTimingComparison
```

`md5()`, `sha1()`, `hash()`, `hash_hmac()`, `hash_hkdf()`, `hash_pbkdf2()` and `crypt()` keep the `secret_key`
taint. `bin2hex()` and `base64_encode()` keep both taints.

If a method returns both secrets and other values, use a
[conditional source](../../security_analysis/custom_taint_sources.md#conditional-sources):

```php
<?php // --taint-analysis

final class Config {
    /** @psalm-taint-source ($key is 'salt' ? 'secret_key' : null) */
    public static function get(string $key): string { return ''; }
}

$given = (string) $_GET['hash'];

hash('sha256', 'id=1' . Config::get('salt')) === $given; // TaintedTimingComparison
hash('sha256', 'id=1' . Config::get('name')) === $given; // no issue
```

If a function leaks a parameter through its timing in another way, for example because it looks up a token in a
database, add `@psalm-taint-sink secret_key` for the parameter. Psalm then reports this issue if a call passes a
`secret_key` to it.

## Risk

An attacker who can measure the response time can guess the secret byte by byte. If the secret is a signature, a CSRF
token or an API key, the attacker can then forge the requests it protects.

## Mitigations

- Compare with `hash_equals($secret, $input)`, which doesn't stop at the first byte that differs.
- Hash both values and compare the hashes, so that the code compares neither the secret nor the input.

## Further resources

- [CWE-208](https://cwe.mitre.org/data/definitions/208.html)
- [`hash_equals()`](https://www.php.net/manual/en/function.hash-equals.php)
