# WeakCipher

This is a **security issue**: it flags a potential vulnerability.

Emitted when `openssl_encrypt()` or `openssl_decrypt()` use a cipher with a key or a block too small (DES, triple DES, RC2, RC4, Blowfish, CAST5, IDEA) or the ECB mode.

```php
<?php

function encrypt(string $data, string $key): string {
    return (string) openssl_encrypt($data, 'des-ecb', $key); // WeakCipher
}

openssl_encrypt('data', 'aes-256-ecb', 'key'); // WeakCipher: ECB encrypts equal blocks the same way
openssl_encrypt('data', 'aes-256-gcm', 'key', 0, random_bytes(12), $tag); // no issue
```

The value of any case of an enum is not reported when one of its cases is a strong cipher:

```php
<?php

enum Cipher: string {
    case Des = 'des-ede3-cbc';
    case Aes = 'aes-256-cbc';
}

function encrypt(string $data, string $key, string $iv, Cipher $cipher): string {
    return (string) openssl_encrypt($data, $cipher->value, $key, 0, $iv); // no issue
}

openssl_encrypt('data', Cipher::Des->value, 'key', 0, '12345678'); // WeakCipher
```

## How to fix

Use an authenticated cipher such as `aes-256-gcm` or `chacha20-poly1305`, or `sodium_crypto_secretbox()`.

## Further resources

- [CWE-327](https://cwe.mitre.org/data/definitions/327.html)
