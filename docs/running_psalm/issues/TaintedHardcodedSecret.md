# TaintedHardcodedSecret

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when a string written in the code is used as a key, a private key or its passphrase, an IV, a nonce or the salt
of a password hash: the key of `openssl_encrypt()`, `sodium_crypto_secretbox()`, `hash_hmac()` or `hash_init()`, the
password `hash_pbkdf2()` derives a key from, the private key of `openssl_sign()` or `sodium_crypto_sign_detached()`, the
IV of `openssl_encrypt()`, the nonce of `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt()`, the salt of `crypt()`,
... Anyone who has the code, or its history, has the key: they can decrypt what it encrypted and sign what they want. An
IV or a nonce written in the code is the same for every message, which leaks what the messages have in common, or with a
stream cipher or GCM all of them.

The IV or nonce given to a decryption (`openssl_decrypt()`, `sodium_crypto_secretbox_open()`,
`sodium_crypto_aead_*_decrypt()`, `sodium_crypto_box_open()`) isn't reported: it comes with the message, often sliced from
it, and one written in the code is reported where the message was encrypted. The key of a decryption is.

```php
<?php // --taint-analysis

$data = (string) $_POST['data'];
$iv = random_bytes(16);
$encrypted = openssl_encrypt($data, 'aes-256-cbc', 'my secret key', 0, $iv);
```

Load keys from the configuration, the environment or a secret store, and generate a new IV or nonce with
`random_bytes()` for each message.

## Constants, wrappers and properties

A constant holding a string is written in the code too. Psalm follows the key through the functions, the methods and the
properties it is given to, and reports it at the call of the cryptographic function:

```php
<?php // --taint-analysis

final class Crypto
{
    private const KEY = 'd41d8cd98f00b204e9800998ecf8427e';

    private string $mac_key;

    public function __construct()
    {
        $this->mac_key = self::KEY;
    }

    public static function encrypt(string $data): string
    {
        return self::encryptWith(self::KEY, $data);
    }

    public function sign(string $data): string
    {
        return hash_hmac('sha256', $data, $this->mac_key); // TaintedHardcodedSecret
    }

    private static function encryptWith(string $key, string $data): string
    {
        $iv = random_bytes(16);

        return $iv . openssl_encrypt($data, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv); // TaintedHardcodedSecret
    }
}
```

## Private keys

A private key written in the code, or its passphrase, is reported where openssl or sodium is given it. A private key
that openssl reads from a file, given as `file://` and the path of the file, isn't written in the code:

```php
<?php // --taint-analysis

final class Signer
{
    private const PRIVATE_KEY = <<<'PEM'
        -----BEGIN EC PRIVATE KEY-----
        MHcCAQEEIBkg4LVWM9nuwNSk3yByxZpYRTBnVJk5oc4C6S3ZfnjAoAoGCCqGSM49
        -----END EC PRIVATE KEY-----
        PEM;

    public static function sign(string $data): string
    {
        openssl_sign($data, $signature, self::PRIVATE_KEY); // TaintedHardcodedSecret
        openssl_sign($data, $signature, 'file://' . __DIR__ . '/private.pem'); // no issue

        return (string) $signature;
    }
}
```

Public keys and certificates aren't secrets: they aren't reported.

## Derived keys

A key a hash computes from a string written in the code is written in the code too: anyone who has the code computes
it the same way.

```php
<?php // --taint-analysis

$data = (string) $_POST['data'];
$mac = hash_hmac('sha256', $data, hash('sha256', 'my secret key', true)); // TaintedHardcodedSecret
```

## Salts

A salt written in the code is the same for every password: the hashes of the same password are the same, and a
table computed once cracks all of them. The salt of `crypt()`, `hash_pbkdf2()`, `openssl_pbkdf2()` and
`sodium_crypto_pwhash()`, and the `salt` option of `password_hash()`, which is deprecated and ignored since PHP 8.0, are
reported:

```php
<?php // --taint-analysis

$password = (string) $_POST['password'];

$hash = crypt($password, '$2y$10$abcdefghijklmnopqrstuv'); // TaintedHardcodedSecret
$key = hash_pbkdf2('sha256', $password, 'my salt', 600000); // TaintedHardcodedSecret
$key = hash_pbkdf2('sha256', $password, random_bytes(16), 600000); // no issue
```

Use `password_hash()` without a salt for passwords, and a salt from `random_bytes()`, stored with the hash, for the
others.

## MACs computed with a plain hash

A plain hash of data joined with a secret (`md5($secret . $data)`) is a MAC: whoever has the secret can sign any data.
Where a plain hash is compared with user input, Psalm reports a string of at least three letters or digits written in
the code in what it is computed from:

```php
<?php // --taint-analysis

function sign(string $path): string {
    return md5('my secret' . $path);
}

$path = (string) $_GET['path'];
$signature = (string) $_GET['signature'];

if (hash_equals(sign($path), $signature)) {} // TaintedHardcodedSecret
if (hash_equals(md5("{$path}|v2"), $signature)) {} // no issue: a separator and a short part
if (hash_equals(md5("amount={$path}"), $signature)) {} // no issue: the name of the field after it
if (hash_equals(md5(sprintf('%s:%d', $path, 1)), $signature)) {} // no issue: a format
if (hash_equals(hash('crc32b', 'my secret' . $path), $signature)) {} // no issue: a checksum
if (str_starts_with(md5('my secret' . $path), $signature)) {} // TaintedTimingComparison: no check of the MAC
if (hash_equals(hash_hmac('sha256', $path, (string) getenv('URL_KEY')), $signature)) {} // no issue
```

The plain hashes are those of `md5()`, `sha1()`, `hash()`, `openssl_digest()` and `sodium_crypto_generichash()`
without a key. Psalm doesn't follow a value stored in a property or a global variable into the data. Use `hash_hmac()`
with a key kept out of the code.

## Default values

The default value of a parameter, of a property or of an option is a key written in the code too, used whenever no other
is given:

```php
<?php // --taint-analysis

final class Signer
{
    private string $key = 'change me';

    /** @param array{key?: string} $options */
    public function __construct(array $options = [])
    {
        $options = array_merge(['key' => 'change me too'], $options);
        $this->key = $options['key'];
    }

    public function sign(string $data): string
    {
        return hash_hmac('sha256', $data, $this->key); // TaintedHardcodedSecret, for each of the two
    }
}
```

## Accepting a string written in the code

Some keys aren't secrets: one that only tells the entries of a cache apart, or the one a specification gives. Return it
from a function escaping `hardcoded_secret`, which accepts this string and no other:

```php
<?php // --taint-analysis

final class CacheKeys
{
    public static function get(string $name): string
    {
        return hash_hmac('sha256', $name, self::getNamespace()); // no issue
    }

    /** @psalm-taint-escape hardcoded_secret */
    private static function getNamespace(): string
    {
        return 'cache entries';
    }
}
```

## Your own functions

Declare the parameters of your functions that take keys with `@psalm-taint-sink hardcoded_secret $key`. It is only needed
where Psalm can't see what the function does with them, such as in a library that isn't analyzed.

## What isn't reported

A value is written in the code only if all of it is. A string joined with a value that may not be, by a concatenation,
an interpolation or a call such as `sprintf()` or `implode()`, isn't reported, nor is a key derived from one that isn't
written in the code:

```php
<?php // --taint-analysis

$env_key = (string) getenv('APP_KEY');
$iv = random_bytes(16);

// no issue: the data and the cipher aren't keys, and the keys aren't all written in the code
openssl_encrypt('data', 'aes-256-cbc', 'base64:' . $env_key, 0, $iv);
openssl_encrypt('data', 'aes-256-cbc', sprintf('%s:%s', 'app', $env_key), 0, $iv);
openssl_encrypt('data', 'aes-256-cbc', "app:$env_key", 0, $iv);
openssl_encrypt('data', 'aes-256-cbc', implode(':', ['app', $env_key]), 0, $iv);
openssl_encrypt('data', 'aes-256-cbc', hash_hkdf('sha256', $env_key, 32, 'encryption'), 0, $iv);
```

Psalm follows the items of an array by their keys. If it doesn't know the key fetched, it only reports an array all
written in the code: in `['locale' => 'en', 'key' => getenv('KEY')][$name]`, `'en'` may well not be the key.

Psalm also misses:

- a string joined from several variables, each holding a string written in the code (`"{$a}{$b}"`)
- a string stored under a key Psalm doesn't know, or pushed (`$keys[] = 'my secret key'`)
- an item of an array of arrays kept in a variable, fetched under two keys Psalm doesn't know (`$keys[$name][$version]`)
- a property whose name Psalm doesn't know (`$this->$name = 'my secret key'`)
- a string given to a closure or a first-class callable kept in a variable (`$sign('my secret key')`)
- what `json_decode()`, `explode()` and other functions returning arrays parse out of a string, unless the item is fetched
  from the call itself
- the value of an enum case kept in a variable (`$key->value`, unlike `Key::Current->value`)
- a constant declared in several files, with a value in each
- a string Psalm finds only after looking at more than 1,000 places, nearest to the key first: the values of
  shared getters, such as those of a cache or a configuration, lead to most of a code base

## Further resources

- [CWE-321](https://cwe.mitre.org/data/definitions/321.html): use of a hard-coded cryptographic key
- [CWE-329](https://cwe.mitre.org/data/definitions/329.html): generation of a predictable IV with CBC mode
- [CWE-760](https://cwe.mitre.org/data/definitions/760.html): use of a one-way hash with a predictable salt
