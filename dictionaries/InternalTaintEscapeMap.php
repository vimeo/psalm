<?php

declare(strict_types=1);

/**
 * The builtin functions only declared by the call map whose return value can't carry some of the taints of what they
 * are given (see dictionaries/InternalTaintFlowMap.php), as with `@psalm-taint-escape`. The builtins declared by stubs
 * carry `@psalm-taint-escape` annotations in the stubs instead. `~secret_key` escapes every taint but secret_key,
 * `~secret_key|callable` every one but these. Like the complements of the annotations, they never escape
 * hardcoded_secret, nor the parts of secrets written in the code: a hash of a value written in the code is written
 * in the code too.
 *
 * @var array<lowercase-string, non-empty-list<non-empty-string>>
 */
return [
    // letters and digits only, which may be the name of a function
    'base_convert' => ['~secret_key|system_secret|user_secret|callable'],
    'gmp_init' => ['~secret_key|system_secret|user_secret|callable'],
    'gmp_strval' => ['~secret_key|system_secret|user_secret|callable'],
    // a hash can't be read back: what it is computed from can only be guessed, if it is no secret
    'crypt' => ['~secret_key'],
    'hash_hkdf' => ['~secret_key'],
    'hash_hmac_file' => ['~secret_key'],
    'hash_pbkdf2' => ['~secret_key'],
    'openssl_digest' => ['~secret_key'],
    'sodium_crypto_generichash' => ['~secret_key'],
    // the strings it is given are length-prefixed: they can't change which values unserializing it creates
    'serialize' => ['unserialize'],
];
