# TaintedHardcodedSecret

This is a **security issue**, reported by [security analysis](https://psalm.dev/docs/security_analysis/): it flags a potential vulnerability.

Emitted when a string written in the code is used as a key, an IV or a nonce: the key of `openssl_encrypt()`,
`sodium_crypto_secretbox()` or `hash_hmac()`, the password `hash_pbkdf2()` derives a key from, the IV of
`openssl_encrypt()`, the nonce of `sodium_crypto_aead_xchacha20poly1305_ietf_encrypt()`, ... Anyone who has the code, or
its history, has the key: they can decrypt what it encrypted and sign what they want. An IV or a nonce written in the
code is the same for every message, which leaks what the messages have in common, or with a stream cipher or GCM all of
them.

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

## What isn't reported

A value is written in the code only if all of it is. A string joined with a value that may not be, by a concatenation,
an interpolation or a call such as `sprintf()`, isn't reported:

```php
<?php // --taint-analysis

$env_key = (string) getenv('APP_KEY');
$iv = random_bytes(16);

// no issue: the data and the cipher aren't keys, and the keys aren't all written in the code
openssl_encrypt('data', 'aes-256-cbc', 'base64:' . $env_key, 0, $iv);
openssl_encrypt('data', 'aes-256-cbc', sprintf('%s:%s', 'app', $env_key), 0, $iv);
openssl_encrypt('data', 'aes-256-cbc', "app:$env_key", 0, $iv);
openssl_encrypt('data', 'aes-256-cbc', hash_hkdf('sha256', $env_key, 32, 'encryption'), 0, $iv);
```

Psalm doesn't report a key that a hash derives from a string written in the code (`hash('sha256', 'secret')`), the
default value of a property, or strings written in the code that an interpolation of several values (`"{$a}{$b}"`) or a
function taking an array (`implode()`) joins.
