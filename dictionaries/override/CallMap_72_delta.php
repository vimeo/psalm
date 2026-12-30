<?php // phpcs:ignoreFile

return [
  'added' => [
    'domnamednodemap::count' => [
      0 => 'int',
    ],
    'domnodelist::count' => [
      0 => 'int',
    ],
    'ftp_append' => [
      0 => 'bool',
      'ftp' => 'resource',
      'remote_file' => 'string',
      'local_file' => 'string',
      'mode' => 'int',
    ],
    'hash_hmac_algos' => [
      0 => 'list<string>',
    ],
    'imagebmp' => [
      0 => 'bool',
      'im' => 'resource',
      'to=' => 'null|resource|string',
      'compressed=' => 'int',
    ],
    'imagecreatefrombmp' => [
      0 => 'false|resource',
      'filename' => 'string',
    ],
    'imagegetclip' => [
      0 => 'array<int, int>|false',
      'im' => 'resource',
    ],
    'imageopenpolygon' => [
      0 => 'bool',
      'im' => 'resource',
      'points' => 'array<array-key, mixed>',
      'num_pos' => 'int',
      'col' => 'int',
    ],
    'imageresolution' => [
      0 => 'array<array-key, mixed>|bool',
      'im' => 'resource',
      'res_x=' => 'int',
      'res_y=' => 'int',
    ],
    'imagesetclip' => [
      0 => 'bool',
      'im' => 'resource',
      'x1' => 'int',
      'y1' => 'int',
      'x2' => 'int',
      'y2' => 'int',
    ],
    'inflate_get_read_len' => [
      0 => 'int',
      'resource' => 'resource',
    ],
    'inflate_get_status' => [
      0 => 'int',
      'resource' => 'resource',
    ],
    'ldap_exop' => [
      0 => 'bool|resource',
      'link' => 'resource',
      'reqoid' => 'string',
      'reqdata=' => 'null|string',
      'servercontrols=' => 'array<array-key, mixed>|null',
      '&w retdata=' => 'string',
      '&w retoid=' => 'string',
    ],
    'ldap_exop_passwd' => [
      0 => 'bool|string',
      'link' => 'resource',
      'user' => 'string',
      'oldpw' => 'string',
      'newpw' => 'string',
    ],
    'ldap_exop_whoami' => [
      0 => 'false|string',
      'link' => 'resource',
    ],
    'ldap_parse_exop' => [
      0 => 'bool',
      'link' => 'resource',
      'result' => 'resource',
      '&w retdata' => 'string',
      '&w retoid' => 'string',
    ],
    'mb_chr' => [
      0 => 'false|non-empty-string',
      'cp' => 'int',
      'encoding=' => 'string',
    ],
    'mb_convert_encoding\'1' => [
      0 => 'array<array-key, mixed>',
      'string' => 'array<array-key, mixed>',
      'to_encoding' => 'string',
      'from_encoding=' => 'mixed',
    ],
    'mb_ord' => [
      0 => 'false|int',
      'str' => 'string',
      'encoding=' => 'string',
    ],
    'mb_scrub' => [
      0 => 'string',
      'str' => 'string',
      'encoding=' => 'string',
    ],
    'mongodb\\bson\\document::fromphp' => [
      0 => 'MongoDB\\BSON\\Document',
      'value' => 'array<array-key, mixed>|object',
    ],
    'mongodb\\bson\\document::tophp' => [
      0 => 'array<array-key, mixed>|object',
      'typeMap=' => 'array<array-key, mixed>|null',
    ],
    'mongodb\\bson\\document::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\iterator::key' => [
      0 => 'int|string',
    ],
    'mongodb\\bson\\packedarray::tophp' => [
      0 => 'array<array-key, mixed>|object',
      'typeMap=' => 'array<array-key, mixed>|null',
    ],
    'mongodb\\bson\\packedarray::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\driver\\clientencryption::encryptexpression' => [
      0 => 'object',
      'expr' => 'array<array-key, mixed>|object',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'mongodb\\driver\\clientencryption::rewrapmanydatakey' => [
      0 => 'object',
      'filter' => 'array<array-key, mixed>|object',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'mongodb\\driver\\manager::getencryptedfieldsmap' => [
      0 => 'array<array-key, mixed>|null|object',
    ],
    'oci_register_taf_callback' => [
      0 => 'bool',
      'connection_resource' => 'resource',
      'function_name=' => 'callable[impure]',
    ],
    'oci_unregister_taf_callback' => [
      0 => 'bool',
      'connection_resource' => 'resource',
    ],
    'opcache_compile_file' => [
      0 => 'bool',
      'file' => 'string',
    ],
    'opcache_get_configuration' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'opcache_get_status' => [
      0 => 'array<array-key, mixed>|false',
      'fetch_scripts=' => 'bool',
    ],
    'opcache_invalidate' => [
      0 => 'bool',
      'script' => 'string',
      'force=' => 'bool',
    ],
    'opcache_is_script_cached' => [
      0 => 'bool',
      'script' => 'string',
    ],
    'opcache_reset' => [
      0 => 'bool',
    ],
    'openssl_pkcs7_read' => [
      0 => 'bool',
      'infilename' => 'string',
      '&w certs' => 'array<array-key, mixed>',
    ],
    'reflectionclass::isiterable' => [
      0 => 'bool',
    ],
    'reflectionobject::isiterable' => [
      0 => 'bool',
    ],
    'sapi_windows_vt100_support' => [
      0 => 'bool',
      'stream' => 'resource',
      'enable=' => 'bool',
    ],
    'socket_addrinfo_bind' => [
      0 => 'false|resource',
      'addr' => 'resource',
    ],
    'socket_addrinfo_connect' => [
      0 => 'false|resource',
      'addr' => 'resource',
    ],
    'socket_addrinfo_explain' => [
      0 => 'array<array-key, mixed>',
      'addr' => 'resource',
    ],
    'socket_addrinfo_lookup' => [
      0 => 'array<array-key, resource>',
      'host' => 'string',
      'service=' => 'string',
      'hints=' => 'array<array-key, mixed>',
    ],
    'sodium_add' => [
      0 => 'void',
      '&string_1' => 'string',
      'string_2' => 'string',
    ],
    'sodium_base642bin' => [
      0 => 'string',
      'string_1' => 'string',
      'id' => 'int',
      'string_2=' => 'string',
    ],
    'sodium_bin2base64' => [
      0 => 'string',
      'string' => 'string',
      'id' => 'int',
    ],
    'sodium_bin2hex' => [
      0 => 'string',
      'string' => 'string',
    ],
    'sodium_compare' => [
      0 => 'int',
      'string_1' => 'string',
      'string_2' => 'string',
    ],
    'sodium_crypto_aead_aes256gcm_is_available' => [
      0 => 'bool',
    ],
    'sodium_crypto_aead_chacha20poly1305_decrypt' => [
      0 => 'false|string',
      'string' => 'string',
      'ad' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_aead_chacha20poly1305_encrypt' => [
      0 => 'string',
      'string' => 'string',
      'ad' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_aead_chacha20poly1305_ietf_decrypt' => [
      0 => 'false|string',
      'string' => 'string',
      'ad' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_aead_chacha20poly1305_ietf_encrypt' => [
      0 => 'string',
      'string' => 'string',
      'ad' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_aead_chacha20poly1305_ietf_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_aead_chacha20poly1305_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' => [
      0 => 'false|string',
      'string' => 'string',
      'ad' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' => [
      0 => 'string',
      'string' => 'string',
      'ad' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_aead_xchacha20poly1305_ietf_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_auth' => [
      0 => 'string',
      'string' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_auth_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_auth_verify' => [
      0 => 'bool',
      'signature' => 'string',
      'string' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_box' => [
      0 => 'string',
      'string' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_box_keypair' => [
      0 => 'string',
    ],
    'sodium_crypto_box_keypair_from_secretkey_and_publickey' => [
      0 => 'string',
      'secret_key' => 'string',
      'public_key' => 'string',
    ],
    'sodium_crypto_box_open' => [
      0 => 'false|string',
      'string' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_box_publickey' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_box_publickey_from_secretkey' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_box_seal' => [
      0 => 'string',
      'string' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_box_seal_open' => [
      0 => 'false|string',
      'string' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_box_secretkey' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_box_seed_keypair' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_generichash' => [
      0 => 'string',
      'string' => 'string',
      'key=' => 'string',
      'length=' => 'int',
    ],
    'sodium_crypto_generichash_final' => [
      0 => 'string',
      '&state' => 'string',
      'length=' => 'int',
    ],
    'sodium_crypto_generichash_init' => [
      0 => 'string',
      'key=' => 'string',
      'length=' => 'int',
    ],
    'sodium_crypto_generichash_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_generichash_update' => [
      0 => 'true',
      '&state' => 'string',
      'string' => 'string',
    ],
    'sodium_crypto_kdf_derive_from_key' => [
      0 => 'string',
      'subkey_len' => 'int',
      'subkey_id' => 'int',
      'context' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_kdf_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_kx_client_session_keys' => [
      0 => 'array<int, string>',
      'client_keypair' => 'string',
      'server_key' => 'string',
    ],
    'sodium_crypto_kx_keypair' => [
      0 => 'string',
    ],
    'sodium_crypto_kx_publickey' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_kx_secretkey' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_kx_seed_keypair' => [
      0 => 'string',
      'string' => 'string',
    ],
    'sodium_crypto_kx_server_session_keys' => [
      0 => 'array<int, string>',
      'server_keypair' => 'string',
      'client_key' => 'string',
    ],
    'sodium_crypto_pwhash' => [
      0 => 'string',
      'length' => 'int',
      'password' => 'string',
      'salt' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
      'alg=' => 'int',
    ],
    'sodium_crypto_pwhash_scryptsalsa208sha256' => [
      0 => 'string',
      'length' => 'int',
      'password' => 'string',
      'salt' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
      'alg=' => 'mixed',
    ],
    'sodium_crypto_pwhash_scryptsalsa208sha256_str' => [
      0 => 'string',
      'password' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
    ],
    'sodium_crypto_pwhash_scryptsalsa208sha256_str_verify' => [
      0 => 'bool',
      'hash' => 'string',
      'password' => 'string',
    ],
    'sodium_crypto_pwhash_str' => [
      0 => 'string',
      'password' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
    ],
    'sodium_crypto_pwhash_str_needs_rehash' => [
      0 => 'bool',
      'password' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
    ],
    'sodium_crypto_pwhash_str_verify' => [
      0 => 'bool',
      'hash' => 'string',
      'password' => 'string',
    ],
    'sodium_crypto_scalarmult' => [
      0 => 'string',
      'string_1' => 'string',
      'string_2' => 'string',
    ],
    'sodium_crypto_scalarmult_base' => [
      0 => 'string',
      'string_1' => 'string',
      'string_2' => 'mixed',
    ],
    'sodium_crypto_secretbox' => [
      0 => 'string',
      'string' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_secretbox_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_secretbox_open' => [
      0 => 'false|string',
      'string' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_init_pull' => [
      0 => 'string',
      'string' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_init_push' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_pull' => [
      0 => 'array<array-key, mixed>|false',
      '&r state' => 'string',
      'string' => 'string',
      'string_3=' => 'mixed',
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_push' => [
      0 => 'string',
      '&w state' => 'string',
      'string' => 'string',
      'string_3=' => 'string',
      'long=' => 'int',
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_rekey' => [
      0 => 'void',
      '&w state' => 'string',
    ],
    'sodium_crypto_shorthash' => [
      0 => 'string',
      'string' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_shorthash_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_sign' => [
      0 => 'string',
      'string' => 'string',
      'keypair' => 'string',
    ],
    'sodium_crypto_sign_detached' => [
      0 => 'string',
      'string' => 'string',
      'keypair' => 'string',
    ],
    'sodium_crypto_sign_ed25519_pk_to_curve25519' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_sign_ed25519_sk_to_curve25519' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_sign_keypair' => [
      0 => 'string',
    ],
    'sodium_crypto_sign_keypair_from_secretkey_and_publickey' => [
      0 => 'string',
      'secret_key' => 'string',
      'public_key' => 'string',
    ],
    'sodium_crypto_sign_open' => [
      0 => 'false|string',
      'string' => 'string',
      'keypair' => 'string',
    ],
    'sodium_crypto_sign_publickey' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_sign_publickey_from_secretkey' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_sign_secretkey' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_sign_seed_keypair' => [
      0 => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_sign_verify_detached' => [
      0 => 'bool',
      'signature' => 'string',
      'string' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_stream' => [
      0 => 'string',
      'length' => 'int',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_crypto_stream_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_stream_xor' => [
      0 => 'string',
      'string' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium_hex2bin' => [
      0 => 'string',
      'string_1' => 'string',
      'string_2=' => 'string',
    ],
    'sodium_increment' => [
      0 => 'void',
      '&string' => 'string',
    ],
    'sodium_memcmp' => [
      0 => 'int',
      'string_1' => 'string',
      'string_2' => 'string',
    ],
    'sodium_memzero' => [
      0 => 'void',
      '&w reference' => 'string',
    ],
    'sodium_pad' => [
      0 => 'string',
      'string' => 'string',
      'length' => 'int',
    ],
    'sodium_unpad' => [
      0 => 'string',
      'string' => 'string',
      'length' => 'int',
    ],
    'spl_object_id' => [
      0 => 'int',
      'obj' => 'object',
    ],
    'stream_isatty' => [
      0 => 'bool',
      'stream' => 'resource',
    ],
    'xdebug_info' => [
      0 => 'mixed',
      'category=' => 'string',
    ],
    'ziparchive::count' => [
      0 => 'int',
    ],
    'ziparchive::setencryptionindex' => [
      0 => 'bool',
      'index' => 'int',
      'method' => 'int',
      'password=' => 'string',
    ],
    'ziparchive::setencryptionname' => [
      0 => 'bool',
      'name' => 'string',
      'method' => 'int',
      'password=' => 'string',
    ],
  ],
  'changed' => [
    'arrayiterator::__construct' => [
      'old' => [
        0 => 'void',
        'input=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
        'iterator_class=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'ar_flags=' => 'int',
      ],
    ],
    'bcmod' => [
      'old' => [
        0 => 'numeric-string',
        'left_operand' => 'numeric-string',
        'right_operand' => 'numeric-string',
      ],
      'new' => [
        0 => 'numeric-string',
        'left_operand' => 'numeric-string',
        'right_operand' => 'numeric-string',
        'scale=' => 'int',
      ],
    ],
    'hash_copy' => [
      'old' => [
        0 => 'resource',
        'context' => 'resource',
      ],
      'new' => [
        0 => 'HashContext',
        'context' => 'HashContext',
      ],
    ],
    'hash_final' => [
      'old' => [
        0 => 'non-empty-string',
        'context' => 'resource',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'non-empty-string',
        'context' => 'HashContext',
        'raw_output=' => 'bool',
      ],
    ],
    'hash_init' => [
      'old' => [
        0 => 'resource',
        'algo' => 'string',
        'options=' => 'int',
        'key=' => 'string',
      ],
      'new' => [
        0 => 'HashContext|false',
        'algo' => 'string',
        'options=' => 'int',
        'key=' => 'string',
      ],
    ],
    'hash_update' => [
      'old' => [
        0 => 'bool',
        'context' => 'resource',
        'data' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'context' => 'HashContext',
        'data' => 'string',
      ],
    ],
    'hash_update_file' => [
      'old' => [
        0 => 'bool',
        'context' => 'resource',
        'filename' => 'string',
        'stream_context=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'context' => 'HashContext',
        'filename' => 'string',
        'stream_context=' => 'resource',
      ],
    ],
    'hash_update_stream' => [
      'old' => [
        0 => 'int',
        'context' => 'resource',
        'handle' => 'resource',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'context' => 'HashContext',
        'handle' => 'resource',
        'length=' => 'int',
      ],
    ],
    'json_decode' => [
      'old' => [
        0 => 'mixed',
        'json' => 'string',
        'assoc=' => 'bool',
        'depth=' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'json' => 'string',
        'assoc=' => 'bool|null',
        'depth=' => 'int',
        'options=' => 'int',
      ],
    ],
    'mb_check_encoding' => [
      'old' => [
        0 => 'bool',
        'var=' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'var=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
      ],
    ],
    'mb_decode_numericentity' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'convmap' => 'array<array-key, mixed>',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'convmap' => 'array<array-key, mixed>',
        'encoding=' => 'string',
        'is_hex=' => 'mixed',
      ],
    ],
    'mongodb\\bson\\binary::__construct' => [
      'old' => [
        0 => 'void',
        'data' => 'string',
        'type' => 'int',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
        'type=' => 'int',
      ],
    ],
    'mongodb\\bson\\int64::__construct' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'void',
        'value' => 'int|string',
      ],
    ],
    'mongodb\\bson\\javascript::__construct' => [
      'old' => [
        0 => 'void',
        'javascript' => 'string',
        'scope=' => 'array<array-key, mixed>|null|object',
      ],
      'new' => [
        0 => 'void',
        'code' => 'string',
        'scope=' => 'array<array-key, mixed>|null|object',
      ],
    ],
    'mongodb\\driver\\bulkwrite::delete' => [
      'old' => [
        0 => 'void',
        'query' => 'array<array-key, mixed>|object',
        'deleteOptions=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'void',
        'filter' => 'array<array-key, mixed>|object',
        'deleteOptions=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\bulkwrite::update' => [
      'old' => [
        0 => 'void',
        'query' => 'array<array-key, mixed>|object',
        'newObj' => 'array<array-key, mixed>|object',
        'updateOptions=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'void',
        'filter' => 'array<array-key, mixed>|object',
        'newObj' => 'array<array-key, mixed>|object',
        'updateOptions=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\command::__construct' => [
      'old' => [
        0 => 'void',
        'document' => 'array<array-key, mixed>|object',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'void',
        'document' => 'array<array-key, mixed>|object',
        'commandOptions=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\exception\\runtimeexception::haserrorlabel' => [
      'old' => [
        0 => 'bool',
        'label' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'errorLabel' => 'string',
      ],
    ],
    'mongodb\\driver\\manager::__construct' => [
      'old' => [
        0 => 'void',
        'uri=' => 'null|string',
        'options=' => 'array<array-key, mixed>',
        'driverOptions=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'uri=' => 'null|string',
        'uriOptions=' => 'array<array-key, mixed>|null',
        'driverOptions=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\manager::executebulkwrite' => [
      'old' => [
        0 => 'MongoDB\\Driver\\WriteResult',
        'namespace' => 'string',
        'zbulk' => 'MongoDB\\Driver\\BulkWrite',
        'options=' => 'MongoDB\\Driver\\WriteConcern|array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\WriteResult',
        'namespace' => 'string',
        'bulk' => 'MongoDB\\Driver\\BulkWrite',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\manager::executequery' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'namespace' => 'string',
        'zquery' => 'MongoDB\\Driver\\Query',
        'options=' => 'MongoDB\\Driver\\ReadPreference|array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'namespace' => 'string',
        'query' => 'MongoDB\\Driver\\Query',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\manager::executereadcommand' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\manager::executewritecommand' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\query::__construct' => [
      'old' => [
        0 => 'void',
        'filter' => 'array<array-key, mixed>|object',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'void',
        'filter' => 'array<array-key, mixed>|object',
        'queryOptions=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\server::executebulkwrite' => [
      'old' => [
        0 => 'MongoDB\\Driver\\WriteResult',
        'namespace' => 'string',
        'zbulk' => 'MongoDB\\Driver\\BulkWrite',
        'options=' => 'MongoDB\\Driver\\WriteConcern|array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\WriteResult',
        'namespace' => 'string',
        'bulkWrite' => 'MongoDB\\Driver\\BulkWrite',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\server::executequery' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'namespace' => 'string',
        'zquery' => 'MongoDB\\Driver\\Query',
        'options=' => 'MongoDB\\Driver\\ReadPreference|array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'namespace' => 'string',
        'query' => 'MongoDB\\Driver\\Query',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\server::executereadcommand' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\server::executereadwritecommand' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\server::executewritecommand' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\session::advanceoperationtime' => [
      'old' => [
        0 => 'void',
        'timestamp' => 'MongoDB\\BSON\\TimestampInterface',
      ],
      'new' => [
        0 => 'void',
        'operationTime' => 'MongoDB\\BSON\\TimestampInterface',
      ],
    ],
    'mongodb\\driver\\writeresult::getdeletedcount' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'mongodb\\driver\\writeresult::getinsertedcount' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'mongodb\\driver\\writeresult::getmatchedcount' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'mongodb\\driver\\writeresult::getmodifiedcount' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'mongodb\\driver\\writeresult::getupsertedcount' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'mysqli_get_client_info' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli|null',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'oci_set_call_timeout' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
        'timeout' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'call_timeout' => 'int',
      ],
    ],
    'oci_set_db_operation' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
        'action' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'action' => 'string',
      ],
    ],
    'openssl_pkcs7_verify' => [
      'old' => [
        0 => 'bool|int',
        'filename' => 'string',
        'flags' => 'int',
        'signerscerts=' => 'string',
        'cainfo=' => 'array<array-key, mixed>',
        'extracerts=' => 'string',
        'content=' => 'string',
      ],
      'new' => [
        0 => 'bool|int',
        'filename' => 'string',
        'flags' => 'int',
        'signerscerts=' => 'string',
        'cainfo=' => 'array<array-key, mixed>',
        'extracerts=' => 'string',
        'content=' => 'string',
        'pk7=' => 'string',
      ],
    ],
    'preg_quote' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'delim_char=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'str' => 'string',
        'delim_char=' => 'null|string',
      ],
    ],
    'recursivearrayiterator::__construct' => [
      'old' => [
        0 => 'void',
        'input=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
        'iterator_class=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'ar_flags=' => 'int',
      ],
    ],
    'redis::auth' => [
      'old' => [
        0 => 'bool',
        'auth' => 'array{0?: string, 1?: string, pass?: string, user?: string}|string',
      ],
      'new' => [
        0 => 'bool',
        'credentials' => 'array{0?: string, 1?: string, pass?: string, user?: string}|string',
      ],
    ],
    'redis::bitcount' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'start=' => 'mixed',
        'end=' => 'mixed',
        'bybit=' => 'mixed',
      ],
    ],
    'redis::bitop' => [
      'old' => [
        0 => 'int',
        'operation' => 'string',
        'ret_key' => 'string',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'operation' => 'string',
        'deskey' => 'string',
        'srckey' => 'string',
        '...other_keys=' => 'string',
      ],
    ],
    'redis::bitpos' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'bit' => 'int',
        'start=' => 'int',
        'end=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'bit' => 'int',
        'start=' => 'int',
        'end=' => 'int',
        'bybit=' => 'mixed',
      ],
    ],
    'redis::blpop' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'array<array-key, string>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key_or_keys' => 'array<array-key, string>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
    ],
    'redis::brpop' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'array<array-key, string>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key_or_keys' => 'array<array-key, string>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
    ],
    'redis::client' => [
      'old' => [
        0 => 'mixed',
        'cmd' => 'string',
        '...args=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'opt' => 'string',
        '...args=' => 'string',
      ],
    ],
    'redis::config' => [
      'old' => [
        0 => 'string',
        'cmd' => 'string',
        'key' => 'string',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'operation' => 'string',
        'key_or_settings=' => 'string',
        'value=' => 'string',
      ],
    ],
    'redis::connect' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'retry_interval=' => 'int|null',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'null',
        'retry_interval=' => 'int|null',
        'read_timeout=' => 'float',
        'context=' => 'mixed',
      ],
    ],
    'redis::decr' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'mixed',
      ],
    ],
    'redis::echo' => [
      'old' => [
        0 => 'string',
        'msg' => 'string',
      ],
      'new' => [
        0 => 'string',
        'str' => 'string',
      ],
    ],
    'redis::evalsha' => [
      'old' => [
        0 => 'mixed',
        'script_sha' => 'string',
        'args=' => 'array<array-key, mixed>',
        'num_keys=' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'sha1' => 'string',
        'args=' => 'array<array-key, mixed>',
        'num_keys=' => 'int',
      ],
    ],
    'redis::expire' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'mixed',
      ],
    ],
    'redis::expireat' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'mixed',
      ],
    ],
    'redis::flushall' => [
      'old' => [
        0 => 'bool',
        'async=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'sync=' => 'bool',
      ],
    ],
    'redis::flushdb' => [
      'old' => [
        0 => 'bool',
        'async=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'sync=' => 'bool',
      ],
    ],
    'redis::geoadd' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'lng' => 'float',
        'lat' => 'float',
        'member' => 'string',
        '...other_triples=' => 'float|int|string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'lng' => 'float',
        'lat' => 'float',
        'member' => 'string',
        '...other_triples_and_options=' => 'float|int|string',
      ],
    ],
    'redis::georadius' => [
      'old' => [
        0 => 'array<int, mixed>|int',
        'key' => 'string',
        'lng' => 'float',
        'lan' => 'float',
        'radius' => 'float',
        'unit' => 'float',
        'opts=' => 'array<string, mixed>',
      ],
      'new' => [
        0 => 'array<int, mixed>|int',
        'key' => 'string',
        'lng' => 'float',
        'lat' => 'float',
        'radius' => 'float',
        'unit' => 'float',
        'options=' => 'array<string, mixed>',
      ],
    ],
    'redis::georadiusbymember' => [
      'old' => [
        0 => 'array<int, mixed>|int',
        'key' => 'string',
        'member' => 'string',
        'radius' => 'float',
        'unit' => 'string',
        'opts=' => 'array<string, mixed>',
      ],
      'new' => [
        0 => 'array<int, mixed>|int',
        'key' => 'string',
        'member' => 'string',
        'radius' => 'float',
        'unit' => 'string',
        'options=' => 'array<string, mixed>',
      ],
    ],
    'redis::getbit' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'offset' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'idx' => 'int',
      ],
    ],
    'redis::hdel' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'member' => 'string',
        '...other_members=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'field' => 'string',
        '...other_fields=' => 'string',
      ],
    ],
    'redis::hexists' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'member' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'field' => 'string',
      ],
    ],
    'redis::hincrby' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'member' => 'string',
        'value' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'field' => 'string',
        'value' => 'int',
      ],
    ],
    'redis::hincrbyfloat' => [
      'old' => [
        0 => 'float',
        'key' => 'string',
        'member' => 'string',
        'value' => 'float',
      ],
      'new' => [
        0 => 'float',
        'key' => 'string',
        'field' => 'string',
        'value' => 'float',
      ],
    ],
    'redis::hmget' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'keys' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'fields' => 'array<array-key, mixed>',
      ],
    ],
    'redis::hmset' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'pairs' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'fieldvals' => 'array<array-key, mixed>',
      ],
    ],
    'redis::hscan' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'str_key' => 'string',
        '&i_iterator' => 'int',
        'str_pattern=' => 'string',
        'i_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::hsetnx' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'member' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'field' => 'string',
        'value' => 'string',
      ],
    ],
    'redis::incr' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'mixed',
      ],
    ],
    'redis::info' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        '...sections=' => 'string',
      ],
    ],
    'redis::linsert' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'position' => 'int',
        'pivot' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'pos' => 'int',
        'pivot' => 'string',
        'value' => 'string',
      ],
    ],
    'redis::lpop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
    ],
    'redis::lpush' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        '...elements=' => 'string',
      ],
    ],
    'redis::lrem' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
        'count' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::ltrim' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'start' => 'int',
        'stop' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
      ],
    ],
    'redis::migrate' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port' => 'int',
        'key' => 'array<array-key, string>|string',
        'db' => 'int',
        'timeout' => 'int',
        'copy=' => 'bool',
        'replace=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port' => 'int',
        'key' => 'array<array-key, string>|string',
        'dstdb' => 'int',
        'timeout' => 'int',
        'copy=' => 'bool',
        'replace=' => 'bool',
        'credentials=' => 'mixed',
      ],
    ],
    'redis::move' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'dbindex' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'index' => 'int',
      ],
    ],
    'redis::mset' => [
      'old' => [
        0 => 'bool',
        'pairs' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key_values' => 'array<array-key, mixed>',
      ],
    ],
    'redis::msetnx' => [
      'old' => [
        0 => 'bool',
        'pairs' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key_values' => 'array<array-key, mixed>',
      ],
    ],
    'redis::multi' => [
      'old' => [
        0 => 'Redis',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'Redis',
        'value=' => 'int',
      ],
    ],
    'redis::object' => [
      'old' => [
        0 => 'false|long|string',
        'field' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|long|string',
        'subcommand' => 'string',
        'key' => 'string',
      ],
    ],
    'redis::open' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'retry_interval=' => 'int|null',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'null',
        'retry_interval=' => 'int|null',
        'read_timeout=' => 'float',
        'context=' => 'mixed',
      ],
    ],
    'redis::pconnect' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'string',
        'retry_interval=' => 'int|null',
        'read_timeout=' => 'mixed',
        'context=' => 'mixed',
      ],
    ],
    'redis::pexpire' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'mixed',
      ],
    ],
    'redis::pexpireat' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'mixed',
      ],
    ],
    'redis::pfcount' => [
      'old' => [
        0 => 'int',
        'key' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'int',
        'key_or_keys' => 'array<array-key, mixed>|string',
      ],
    ],
    'redis::pfmerge' => [
      'old' => [
        0 => 'bool',
        'dstkey' => 'string',
        'keys' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'dst' => 'string',
        'srckeys' => 'array<array-key, mixed>',
      ],
    ],
    'redis::ping' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'string',
        'message=' => 'mixed',
      ],
    ],
    'redis::popen' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'string',
        'retry_interval=' => 'int|null',
        'read_timeout=' => 'mixed',
        'context=' => 'mixed',
      ],
    ],
    'redis::psubscribe' => [
      'old' => [
        0 => 'mixed',
        'patterns' => 'array<array-key, mixed>',
        'callback' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'mixed',
        'patterns' => 'array<array-key, mixed>',
        'cb' => 'array<array-key, mixed>|string',
      ],
    ],
    'redis::pubsub' => [
      'old' => [
        0 => 'array<array-key, mixed>|int',
        'cmd' => 'string',
        '...args=' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|int',
        'command' => 'string',
        'arg=' => 'array<array-key, mixed>|string',
      ],
    ],
    'redis::punsubscribe' => [
      'old' => [
        0 => 'mixed',
        'pattern' => 'string',
        '...other_patterns=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'patterns' => 'string',
      ],
    ],
    'redis::rawcommand' => [
      'old' => [
        0 => 'mixed',
        'cmd' => 'string',
        '...args=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'command' => 'string',
        '...args=' => 'mixed',
      ],
    ],
    'redis::rename' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'newkey' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'old_name' => 'string',
        'new_name' => 'string',
      ],
    ],
    'redis::renamenx' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'newkey' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key_src' => 'string',
        'key_dst' => 'string',
      ],
    ],
    'redis::restore' => [
      'old' => [
        0 => 'bool',
        'ttl' => 'int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'ttl' => 'int',
        'value' => 'string',
        'options=' => 'mixed',
      ],
    ],
    'redis::rpop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
    ],
    'redis::rpoplpush' => [
      'old' => [
        0 => 'string',
        'src' => 'string',
        'dst' => 'string',
      ],
      'new' => [
        0 => 'string',
        'srckey' => 'string',
        'dstkey' => 'string',
      ],
    ],
    'redis::rpush' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        '...elements=' => 'string',
      ],
    ],
    'redis::sadd' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
        '...other_values=' => 'string',
      ],
    ],
    'redis::saddarray' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'options' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'values' => 'array<array-key, mixed>',
      ],
    ],
    'redis::scan' => [
      'old' => [
        0 => 'array<int, string>|false',
        '&i_iterator' => 'int|null',
        'str_pattern=' => 'null|string',
        'i_count=' => 'int|null',
      ],
      'new' => [
        0 => 'array<int, string>|false',
        '&iterator' => 'int|null',
        'pattern=' => 'null|string',
        'count=' => 'int|null',
        'type=' => 'mixed',
      ],
    ],
    'redis::script' => [
      'old' => [
        0 => 'mixed',
        'cmd' => 'string',
        '...args=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'command' => 'string',
        '...args=' => 'mixed',
      ],
    ],
    'redis::select' => [
      'old' => [
        0 => 'bool',
        'dbindex' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'db' => 'int',
      ],
    ],
    'redis::set' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'mixed',
        'opts=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'mixed',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'redis::setbit' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'offset' => 'int',
        'value' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'idx' => 'int',
        'value' => 'int',
      ],
    ],
    'redis::setrange' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'offset' => 'int',
        'value' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'index' => 'int',
        'value' => 'int',
      ],
    ],
    'redis::sinterstore' => [
      'old' => [
        0 => 'false|int',
        'dst' => 'string',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
    ],
    'redis::slowlog' => [
      'old' => [
        0 => 'mixed',
        'arg' => 'string',
        'option=' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'length=' => 'int',
      ],
    ],
    'redis::sortasc' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'string',
        'get=' => 'string',
        'start=' => 'int',
        'end=' => 'int',
        'getList=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'string',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'bool',
      ],
    ],
    'redis::sortascalpha' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'start=' => 'int',
        'end=' => 'int',
        'getList=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'bool',
      ],
    ],
    'redis::sortdesc' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'start=' => 'int',
        'end=' => 'int',
        'getList=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'bool',
      ],
    ],
    'redis::sortdescalpha' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'start=' => 'int',
        'end=' => 'int',
        'getList=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'bool',
      ],
    ],
    'redis::spop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
    ],
    'redis::srem' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'member' => 'string',
        '...other_members=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'value' => 'string',
        '...other_values=' => 'string',
      ],
    ],
    'redis::sscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool',
        'str_key' => 'string',
        '&i_iterator' => 'int',
        'str_pattern=' => 'string',
        'i_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::subscribe' => [
      'old' => [
        0 => 'mixed|null',
        'channels' => 'array<array-key, mixed>',
        'callback' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'mixed|null',
        'channels' => 'array<array-key, mixed>',
        'cb' => 'array<array-key, mixed>|string',
      ],
    ],
    'redis::swapdb' => [
      'old' => [
        0 => 'bool',
        'srcdb' => 'int',
        'dstdb' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'src' => 'int',
        'dst' => 'int',
      ],
    ],
    'redis::unsubscribe' => [
      'old' => [
        0 => 'mixed',
        'channel' => 'string',
        '...other_channels=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'channels' => 'string',
      ],
    ],
    'redis::wait' => [
      'old' => [
        0 => 'int',
        'numslaves' => 'int',
        'timeout' => 'int',
      ],
      'new' => [
        0 => 'int',
        'numreplicas' => 'int',
        'timeout' => 'int',
      ],
    ],
    'redis::xack' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_group' => 'string',
        'arr_ids' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
    ],
    'redis::xadd' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_id' => 'string',
        'arr_fields' => 'array<array-key, mixed>',
        'i_maxlen=' => 'mixed',
        'boo_approximate=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'id' => 'string',
        'values' => 'array<array-key, mixed>',
        'maxlen=' => 'mixed',
        'approx=' => 'mixed',
        'nomkstream=' => 'mixed',
      ],
    ],
    'redis::xclaim' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_group' => 'string',
        'str_consumer' => 'string',
        'i_min_idle' => 'mixed',
        'arr_ids' => 'array<array-key, mixed>',
        'arr_opts=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'consumer' => 'string',
        'min_idle' => 'mixed',
        'ids' => 'array<array-key, mixed>',
        'options' => 'array<array-key, mixed>',
      ],
    ],
    'redis::xdel' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'arr_ids' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
    ],
    'redis::xgroup' => [
      'old' => [
        0 => 'mixed',
        'str_operation' => 'string',
        'str_key=' => 'string',
        'str_arg1=' => 'mixed',
        'str_arg2=' => 'mixed',
        'str_arg3=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'key=' => 'string',
        'group=' => 'mixed',
        'id_or_consumer=' => 'mixed',
        'mkstream=' => 'mixed',
        'entries_read=' => 'mixed',
      ],
    ],
    'redis::xinfo' => [
      'old' => [
        0 => 'mixed',
        'str_cmd' => 'string',
        'str_key=' => 'string',
        'str_group=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'arg1=' => 'string',
        'arg2=' => 'string',
        'count=' => 'mixed',
      ],
    ],
    'redis::xpending' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_group' => 'string',
        'str_start=' => 'mixed',
        'str_end=' => 'mixed',
        'i_count=' => 'mixed',
        'str_consumer=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'start=' => 'mixed',
        'end=' => 'mixed',
        'count=' => 'mixed',
        'consumer=' => 'string',
      ],
    ],
    'redis::xrange' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_start' => 'mixed',
        'str_end' => 'mixed',
        'i_count=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'start' => 'mixed',
        'end' => 'mixed',
        'count=' => 'mixed',
      ],
    ],
    'redis::xread' => [
      'old' => [
        0 => 'mixed',
        'arr_streams' => 'array<array-key, mixed>',
        'i_count=' => 'mixed',
        'i_block=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'mixed',
        'block=' => 'mixed',
      ],
    ],
    'redis::xreadgroup' => [
      'old' => [
        0 => 'mixed',
        'str_group' => 'string',
        'str_consumer' => 'string',
        'arr_streams' => 'array<array-key, mixed>',
        'i_count=' => 'mixed',
        'i_block=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'group' => 'string',
        'consumer' => 'string',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'mixed',
        'block=' => 'mixed',
      ],
    ],
    'redis::xrevrange' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_start' => 'mixed',
        'str_end' => 'mixed',
        'i_count=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'end' => 'mixed',
        'start' => 'mixed',
        'count=' => 'mixed',
      ],
    ],
    'redis::xtrim' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'i_maxlen' => 'mixed',
        'boo_approximate=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'threshold' => 'mixed',
        'approx=' => 'mixed',
        'minid=' => 'mixed',
        'limit=' => 'mixed',
      ],
    ],
    'redis::zadd' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'score' => 'float',
        'value' => 'string',
        '...extra_args=' => 'float',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'score_or_options' => 'float',
        '...more_scores_and_mems=' => 'string',
      ],
    ],
    'redis::zcount' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'start' => 'string',
        'end' => 'string',
      ],
    ],
    'redis::zinter' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'keys' => 'string',
        'weights=' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::zinterstore' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
    ],
    'redis::zrange' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'scores=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'options=' => 'bool',
      ],
    ],
    'redis::zrangebylex' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'offset=' => 'int',
        'limit=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'offset=' => 'int',
        'count=' => 'int',
      ],
    ],
    'redis::zremrangebyscore' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'float|string',
        'max' => 'float|string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'start' => 'float|string',
        'end' => 'float|string',
      ],
    ],
    'redis::zrevrangebylex' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
        'offset=' => 'int',
        'limit=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'max' => 'string',
        'min' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
      ],
    ],
    'redis::zrevrangebyscore' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'string',
        'end' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'max' => 'string',
        'min' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'redis::zscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool',
        'str_key' => 'string',
        '&i_iterator' => 'int',
        'str_pattern=' => 'string',
        'i_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::zunion' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'keys' => 'string',
        'weights=' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::zunionstore' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
    ],
    'redisarray::__construct' => [
      'old' => [
        0 => 'void',
        'name_or_hosts' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'name_or_hosts' => 'string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redisarray::_rehash' => [
      'old' => [
        0 => 'mixed',
        'callable=' => 'callable[impure]',
      ],
      'new' => [
        0 => 'mixed',
        'fn=' => 'callable[impure]',
      ],
    ],
    'redisarray::del' => [
      'old' => [
        0 => 'bool',
        'keys' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        '...otherkeys=' => 'string',
      ],
    ],
    'redisarray::flushall' => [
      'old' => [
        0 => 'bool',
        'async=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'redisarray::flushdb' => [
      'old' => [
        0 => 'bool',
        'async=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'redisarray::unlink' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        '...otherkeys=' => 'string',
      ],
    ],
    'rediscluster::__construct' => [
      'old' => [
        0 => 'void',
        'name' => 'null|string',
        'seeds=' => 'array<array-key, string>',
        'timeout=' => 'float',
        'read_timeout=' => 'float',
        'persistent=' => 'bool',
        'auth=' => 'array{0?: string, 1?: string, pass?: string, user?: string}|null|string',
      ],
      'new' => [
        0 => 'void',
        'name' => 'null|string',
        'seeds=' => 'array<array-key, string>',
        'timeout=' => 'float',
        'read_timeout=' => 'float',
        'persistent=' => 'bool',
        'auth=' => 'array{0?: string, 1?: string, pass?: string, user?: string}|null|string',
        'context=' => 'mixed',
      ],
    ],
    'rediscluster::bitcount' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'start=' => 'mixed',
        'end=' => 'mixed',
        'bybit=' => 'mixed',
      ],
    ],
    'rediscluster::bitop' => [
      'old' => [
        0 => 'int',
        'operation' => 'string',
        'ret_key' => 'string',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'operation' => 'string',
        'deskey' => 'string',
        'srckey' => 'string',
        '...otherkeys=' => 'string',
      ],
    ],
    'rediscluster::bitpos' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'bit' => 'int',
        'start=' => 'int',
        'end=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'bit' => 'int',
        'start=' => 'int',
        'end=' => 'int',
        'bybit=' => 'mixed',
      ],
    ],
    'rediscluster::brpoplpush' => [
      'old' => [
        0 => 'false|string',
        'src' => 'string',
        'dst' => 'string',
        'timeout' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'srckey' => 'string',
        'deskey' => 'string',
        'timeout' => 'int',
      ],
    ],
    'rediscluster::client' => [
      'old' => [
        0 => 'mixed',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'arg=' => 'string',
        '...other_args=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'subcommand' => 'string',
        'arg=' => 'mixed',
      ],
    ],
    'rediscluster::cluster' => [
      'old' => [
        0 => 'mixed',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'arg=' => 'string',
        '...other_args=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'command' => 'string',
        '...extra_args=' => 'mixed',
      ],
    ],
    'rediscluster::command' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool',
        '...args=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        '...extra_args=' => 'mixed',
      ],
    ],
    'rediscluster::config' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'arg=' => 'string',
        '...other_args=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'subcommand' => 'string',
        '...extra_args=' => 'string',
      ],
    ],
    'rediscluster::decr' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'mixed',
      ],
    ],
    'rediscluster::echo' => [
      'old' => [
        0 => 'string',
        'msg' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'msg' => 'string',
      ],
    ],
    'rediscluster::exists' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        '...other_keys=' => 'mixed',
      ],
    ],
    'rediscluster::expire' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'mixed',
      ],
    ],
    'rediscluster::expireat' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'mixed',
      ],
    ],
    'rediscluster::geoadd' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'lng' => 'float',
        'lat' => 'float',
        'member' => 'string',
        '...other_triples=' => 'float|string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'lng' => 'float',
        'lat' => 'float',
        'member' => 'string',
        '...other_triples_and_options=' => 'float|string',
      ],
    ],
    'rediscluster::geodist' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'src' => 'string',
        'dst' => 'string',
        'unit=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'src' => 'string',
        'dest' => 'string',
        'unit=' => 'string',
      ],
    ],
    'rediscluster::georadius' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'lng' => 'float',
        'lan' => 'float',
        'radius' => 'float',
        'unit' => 'string',
        'opts=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'lng' => 'float',
        'lat' => 'float',
        'radius' => 'float',
        'unit' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::georadiusbymember' => [
      'old' => [
        0 => 'array<array-key, string>',
        'key' => 'string',
        'member' => 'string',
        'radius' => 'float',
        'unit' => 'string',
        'opts=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, string>',
        'key' => 'string',
        'member' => 'string',
        'radius' => 'float',
        'unit' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::getbit' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'offset' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'value' => 'int',
      ],
    ],
    'rediscluster::hmset' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'pairs' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'key_values' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::hscan' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'str_key' => 'string',
        '&i_iterator' => 'int',
        'str_pattern=' => 'string',
        'i_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::hstrlen' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'member' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'field' => 'string',
      ],
    ],
    'rediscluster::incr' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'mixed',
      ],
    ],
    'rediscluster::info' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'array{0: string, 1: int}|string',
        '...sections=' => 'string',
      ],
    ],
    'rediscluster::linsert' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'position' => 'int',
        'pivot' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'pos' => 'int',
        'pivot' => 'string',
        'value' => 'string',
      ],
    ],
    'rediscluster::lpop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
    ],
    'rediscluster::lpush' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
        '...other_values=' => 'string',
      ],
    ],
    'rediscluster::lrem' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::ltrim' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'start' => 'int',
        'stop' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
      ],
    ],
    'rediscluster::mset' => [
      'old' => [
        0 => 'bool',
        'pairs' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key_values' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::msetnx' => [
      'old' => [
        0 => 'int',
        'pairs' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'int',
        'key_values' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::multi' => [
      'old' => [
        0 => 'Redis',
      ],
      'new' => [
        0 => 'Redis',
        'value=' => 'int',
      ],
    ],
    'rediscluster::object' => [
      'old' => [
        0 => 'false|int|string',
        'field' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|int|string',
        'subcommand' => 'string',
        'key' => 'string',
      ],
    ],
    'rediscluster::pexpire' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'mixed',
      ],
    ],
    'rediscluster::pexpireat' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'mixed',
      ],
    ],
    'rediscluster::pfmerge' => [
      'old' => [
        0 => 'bool',
        'dstkey' => 'string',
        'keys' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'keys' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::ping' => [
      'old' => [
        0 => 'string',
        'key_or_address' => 'array{0: string, 1: int}|string',
      ],
      'new' => [
        0 => 'string',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'message=' => 'mixed',
      ],
    ],
    'rediscluster::psetex' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'expire' => 'int',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'value' => 'string',
      ],
    ],
    'rediscluster::pubsub' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'string',
        'arg=' => 'string',
        '...other_args=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'string',
        '...values=' => 'string',
      ],
    ],
    'rediscluster::rawcommand' => [
      'old' => [
        0 => 'mixed',
        'cmd' => 'array{0: string, 1: int}|string',
        '...args=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'command' => 'string',
        '...args=' => 'mixed',
      ],
    ],
    'rediscluster::rename' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'newkey' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key_src' => 'string',
        'key_dst' => 'string',
      ],
    ],
    'rediscluster::restore' => [
      'old' => [
        0 => 'bool',
        'ttl' => 'int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'value' => 'string',
        'options=' => 'mixed',
      ],
    ],
    'rediscluster::role' => [
      'old' => [
        0 => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'mixed',
      ],
    ],
    'rediscluster::rpop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
    ],
    'rediscluster::rpush' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        '...elements=' => 'string',
      ],
    ],
    'rediscluster::sadd' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'value' => 'string',
        '...other_values=' => 'string',
      ],
    ],
    'rediscluster::saddarray' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'options' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'values' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::scan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        '&i_iterator' => 'int',
        'str_node' => 'array{0: string, 1: int}|string',
        'str_pattern=' => 'string',
        'i_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        '&iterator' => 'int',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::script' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool|string',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'arg=' => 'string',
        '...other_args=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool|string',
        'key_or_address' => 'array{0: string, 1: int}|string',
        '...args=' => 'string',
      ],
    ],
    'rediscluster::set' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'string',
        'opts=' => 'array<array-key, mixed>|int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'string',
        'options=' => 'array<array-key, mixed>|int',
      ],
    ],
    'rediscluster::setbit' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'offset' => 'int',
        'value' => 'bool|int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'offset' => 'int',
        'onoff' => 'bool|int',
      ],
    ],
    'rediscluster::sinterstore' => [
      'old' => [
        0 => 'int',
        'dst' => 'string',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
    ],
    'rediscluster::slowlog' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool|int',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'arg=' => 'string',
        '...other_args=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool|int',
        'key_or_address' => 'array{0: string, 1: int}|string',
        '...args=' => 'string',
      ],
    ],
    'rediscluster::smove' => [
      'old' => [
        0 => 'bool',
        'src' => 'string',
        'dst' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'src' => 'string',
        'dst' => 'string',
        'member' => 'string',
      ],
    ],
    'rediscluster::spop' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
    ],
    'rediscluster::srem' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'value' => 'string',
        '...other_values=' => 'string',
      ],
    ],
    'rediscluster::sscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'str_key' => 'string',
        '&i_iterator' => 'int',
        'str_pattern=' => 'null',
        'i_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'null',
        'count=' => 'int',
      ],
    ],
    'rediscluster::subscribe' => [
      'old' => [
        0 => 'mixed',
        'channels' => 'array<array-key, mixed>',
        'callback' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'channels' => 'array<array-key, mixed>',
        'cb' => 'string',
      ],
    ],
    'rediscluster::time' => [
      'old' => [
        0 => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'mixed',
      ],
    ],
    'rediscluster::xack' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_group' => 'string',
        'arr_ids' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::xadd' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_id' => 'string',
        'arr_fields' => 'array<array-key, mixed>',
        'i_maxlen=' => 'mixed',
        'boo_approximate=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'id' => 'string',
        'values' => 'array<array-key, mixed>',
        'maxlen=' => 'mixed',
        'approx=' => 'mixed',
      ],
    ],
    'rediscluster::xclaim' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_group' => 'string',
        'str_consumer' => 'string',
        'i_min_idle' => 'mixed',
        'arr_ids' => 'array<array-key, mixed>',
        'arr_opts=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'consumer' => 'string',
        'min_iddle' => 'mixed',
        'ids' => 'array<array-key, mixed>',
        'options' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::xdel' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'arr_ids' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::xgroup' => [
      'old' => [
        0 => 'mixed',
        'str_operation' => 'string',
        'str_key=' => 'string',
        'str_arg1=' => 'mixed',
        'str_arg2=' => 'mixed',
        'str_arg3=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'key=' => 'string',
        'group=' => 'mixed',
        'id_or_consumer=' => 'mixed',
        'mkstream=' => 'mixed',
        'entries_read=' => 'mixed',
      ],
    ],
    'rediscluster::xinfo' => [
      'old' => [
        0 => 'mixed',
        'str_cmd' => 'string',
        'str_key=' => 'string',
        'str_group=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'arg1=' => 'string',
        'arg2=' => 'string',
        'count=' => 'mixed',
      ],
    ],
    'rediscluster::xpending' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_group' => 'string',
        'str_start=' => 'mixed',
        'str_end=' => 'mixed',
        'i_count=' => 'mixed',
        'str_consumer=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'start=' => 'mixed',
        'end=' => 'mixed',
        'count=' => 'mixed',
        'consumer=' => 'string',
      ],
    ],
    'rediscluster::xrange' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_start' => 'mixed',
        'str_end' => 'mixed',
        'i_count=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'start' => 'mixed',
        'end' => 'mixed',
        'count=' => 'mixed',
      ],
    ],
    'rediscluster::xread' => [
      'old' => [
        0 => 'mixed',
        'arr_streams' => 'array<array-key, mixed>',
        'i_count=' => 'mixed',
        'i_block=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'mixed',
        'block=' => 'mixed',
      ],
    ],
    'rediscluster::xreadgroup' => [
      'old' => [
        0 => 'mixed',
        'str_group' => 'string',
        'str_consumer' => 'string',
        'arr_streams' => 'array<array-key, mixed>',
        'i_count=' => 'mixed',
        'i_block=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'group' => 'string',
        'consumer' => 'string',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'mixed',
        'block=' => 'mixed',
      ],
    ],
    'rediscluster::xrevrange' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'str_start' => 'mixed',
        'str_end' => 'mixed',
        'i_count=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'start' => 'mixed',
        'end' => 'mixed',
        'count=' => 'mixed',
      ],
    ],
    'rediscluster::xtrim' => [
      'old' => [
        0 => 'mixed',
        'str_key' => 'string',
        'i_maxlen' => 'mixed',
        'boo_approximate=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
        'maxlen' => 'mixed',
        'approx=' => 'mixed',
        'minid=' => 'mixed',
        'limit=' => 'mixed',
      ],
    ],
    'rediscluster::zadd' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'score' => 'float',
        'value' => 'string',
        '...extra_args=' => 'float',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'score_or_options' => 'float',
        '...more_scores_and_mems=' => 'string',
      ],
    ],
    'rediscluster::zcount' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'start' => 'string',
        'end' => 'string',
      ],
    ],
    'rediscluster::zinterstore' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
    ],
    'rediscluster::zrange' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'scores=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'options=' => 'bool',
      ],
    ],
    'rediscluster::zrangebylex' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'offset=' => 'int',
        'limit=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'offset=' => 'int',
        'count=' => 'int',
      ],
    ],
    'rediscluster::zrem' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'member' => 'string',
        '...other_members=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'value' => 'string',
        '...other_values=' => 'string',
      ],
    ],
    'rediscluster::zrevrange' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'scores=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'options=' => 'bool',
      ],
    ],
    'rediscluster::zrevrangebylex' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'offset=' => 'int',
        'limit=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'options=' => 'int',
      ],
    ],
    'rediscluster::zrevrangebyscore' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::zscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'str_key' => 'string',
        '&i_iterator' => 'int',
        'str_pattern=' => 'string',
        'i_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::zunionstore' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
    ],
    'reflectionclass::getmethods' => [
      'old' => [
        0 => 'list<ReflectionMethod>',
        'filter=' => 'int',
      ],
      'new' => [
        0 => 'list<ReflectionMethod>',
        'filter=' => 'int|null',
      ],
    ],
    'reflectionclass::getproperties' => [
      'old' => [
        0 => 'list<ReflectionProperty>',
        'filter=' => 'int',
      ],
      'new' => [
        0 => 'list<ReflectionProperty>',
        'filter=' => 'int|null',
      ],
    ],
    'reflectionobject::getmethods' => [
      'old' => [
        0 => 'array<array-key, ReflectionMethod>',
        'filter=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, ReflectionMethod>',
        'filter=' => 'int|null',
      ],
    ],
    'reflectionobject::getproperties' => [
      'old' => [
        0 => 'array<array-key, ReflectionProperty>',
        'filter=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, ReflectionProperty>',
        'filter=' => 'int|null',
      ],
    ],
    'sqlite3::openblob' => [
      'old' => [
        0 => 'false|resource',
        'table' => 'string',
        'column' => 'string',
        'rowid' => 'int',
        'dbname=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'table' => 'string',
        'column' => 'string',
        'rowid' => 'int',
        'dbname=' => 'string',
        'flags=' => 'int',
      ],
    ],
    'swoole\\connection\\iterator::next' => [
      'old' => [
        0 => 'Connection',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'swoole\\http\\response::header' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
        'value' => 'string',
        'ucwords=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'string',
        'value' => 'string',
        'format=' => 'string',
      ],
    ],
    'swoole\\server::task' => [
      'old' => [
        0 => 'mixed',
        'data' => 'string',
        'worker_id=' => 'int',
        'finish_callback=' => 'callable[impure]|null',
      ],
      'new' => [
        0 => 'mixed',
        'data' => 'string',
        'task_worker_index=' => 'int',
        'finish_callback=' => 'callable[impure]|null',
      ],
    ],
    'swoole\\server::taskwait' => [
      'old' => [
        0 => 'void',
        'data' => 'string',
        'timeout=' => 'float',
        'worker_id=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
        'timeout=' => 'float',
        'task_worker_index=' => 'int',
      ],
    ],
    'swoole\\table::next' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
  ],
  'removed' => [
    'mongodb\\bson\\tophp' => [
      0 => 'array<array-key, mixed>|object',
      'bson' => 'string',
      'typemap=' => 'array<array-key, mixed>',
    ],
    'redis::evaluate' => [
      0 => 'mixed',
      'script' => 'string',
      'args=' => 'array<array-key, mixed>',
      'num_keys=' => 'int',
    ],
    'redis::evaluatesha' => [
      0 => 'mixed',
      'script_sha' => 'string',
      'args=' => 'array<array-key, mixed>',
      'num_keys=' => 'int',
    ],
    'redis::getkeys' => [
      0 => 'array<int, string>',
      'pattern' => 'string',
    ],
    'redis::getmultiple' => [
      0 => 'array<array-key, mixed>',
      'keys' => 'array<array-key, string>',
    ],
    'redis::lget' => [
      0 => 'string',
      'key' => 'string',
      'index' => 'int',
    ],
    'redis::lgetrange' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'redis::listtrim' => [
      0 => 'mixed',
      'key' => 'string',
      'start' => 'int',
      'stop' => 'int',
    ],
    'redis::lremove' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'string',
      'count' => 'int',
    ],
    'redis::lsize' => [
      0 => 'int',
      'key' => 'string',
    ],
    'redis::renamekey' => [
      0 => 'bool',
      'key' => 'string',
      'newkey' => 'string',
    ],
    'redis::scontains' => [
      0 => 'mixed',
      'key' => 'string',
      'value' => 'string',
    ],
    'redis::sendecho' => [
      0 => 'string',
      'msg' => 'string',
    ],
    'redis::settimeout' => [
      0 => 'mixed',
      'key' => 'string',
      'timeout' => 'int',
    ],
    'redis::sgetmembers' => [
      0 => 'mixed',
      'key' => 'string',
    ],
    'redis::sremove' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'redis::ssize' => [
      0 => 'int',
      'key' => 'string',
    ],
    'redis::substr' => [
      0 => 'mixed',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'redis::zdelete' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'redis::zdeleterangebyrank' => [
      0 => 'mixed',
      'key' => 'string',
      'min' => 'int',
      'max' => 'int',
    ],
    'redis::zdeleterangebyscore' => [
      0 => 'mixed',
      'key' => 'string',
      'min' => 'float',
      'max' => 'float',
    ],
    'redis::zremove' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'redis::zremoverangebyscore' => [
      0 => 'int',
      'key' => 'string',
      'min' => 'float|string',
      'max' => 'float|string',
    ],
    'redis::zreverserange' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
      'scores=' => 'bool',
    ],
    'redis::zsize' => [
      0 => 'mixed',
      'key' => 'string',
    ],
    'redisarray::delete' => [
      0 => 'bool',
      'keys' => 'string',
    ],
    'sodium\\add' => [
      0 => 'void',
      '&left' => 'string',
      'right' => 'string',
    ],
    'sodium\\bin2hex' => [
      0 => 'string',
      'binary' => 'string',
    ],
    'sodium\\compare' => [
      0 => 'int',
      'left' => 'string',
      'right' => 'string',
    ],
    'sodium\\crypto_aead_aes256gcm_decrypt' => [
      0 => 'false|string',
      'msg' => 'string',
      'nonce' => 'string',
      'key' => 'string',
      'ad=' => 'string',
    ],
    'sodium\\crypto_aead_aes256gcm_encrypt' => [
      0 => 'string',
      'msg' => 'string',
      'nonce' => 'string',
      'key' => 'string',
      'ad=' => 'string',
    ],
    'sodium\\crypto_aead_aes256gcm_is_available' => [
      0 => 'bool',
    ],
    'sodium\\crypto_aead_chacha20poly1305_decrypt' => [
      0 => 'string',
      'msg' => 'string',
      'nonce' => 'string',
      'key' => 'string',
      'ad=' => 'string',
    ],
    'sodium\\crypto_aead_chacha20poly1305_encrypt' => [
      0 => 'string',
      'msg' => 'string',
      'nonce' => 'string',
      'key' => 'string',
      'ad=' => 'string',
    ],
    'sodium\\crypto_auth' => [
      0 => 'string',
      'msg' => 'string',
      'key' => 'string',
    ],
    'sodium\\crypto_auth_verify' => [
      0 => 'bool',
      'mac' => 'string',
      'msg' => 'string',
      'key' => 'string',
    ],
    'sodium\\crypto_box' => [
      0 => 'string',
      'msg' => 'string',
      'nonce' => 'string',
      'keypair' => 'string',
    ],
    'sodium\\crypto_box_keypair' => [
      0 => 'string',
    ],
    'sodium\\crypto_box_keypair_from_secretkey_and_publickey' => [
      0 => 'string',
      'secretkey' => 'string',
      'publickey' => 'string',
    ],
    'sodium\\crypto_box_open' => [
      0 => 'string',
      'msg' => 'string',
      'nonce' => 'string',
      'keypair' => 'string',
    ],
    'sodium\\crypto_box_publickey' => [
      0 => 'string',
      'keypair' => 'string',
    ],
    'sodium\\crypto_box_publickey_from_secretkey' => [
      0 => 'string',
      'secretkey' => 'string',
    ],
    'sodium\\crypto_box_seal' => [
      0 => 'string',
      'message' => 'string',
      'publickey' => 'string',
    ],
    'sodium\\crypto_box_seal_open' => [
      0 => 'string',
      'encrypted' => 'string',
      'keypair' => 'string',
    ],
    'sodium\\crypto_box_secretkey' => [
      0 => 'string',
      'keypair' => 'string',
    ],
    'sodium\\crypto_box_seed_keypair' => [
      0 => 'string',
      'seed' => 'string',
    ],
    'sodium\\crypto_generichash' => [
      0 => 'string',
      'input' => 'string',
      'key=' => 'string',
      'length=' => 'int',
    ],
    'sodium\\crypto_generichash_final' => [
      0 => 'string',
      'state' => 'string',
      'length=' => 'int',
    ],
    'sodium\\crypto_generichash_init' => [
      0 => 'string',
      'key=' => 'string',
      'length=' => 'int',
    ],
    'sodium\\crypto_generichash_update' => [
      0 => 'bool',
      '&hashState' => 'string',
      'append' => 'string',
    ],
    'sodium\\crypto_kx' => [
      0 => 'string',
      'secretkey' => 'string',
      'publickey' => 'string',
      'client_publickey' => 'string',
      'server_publickey' => 'string',
    ],
    'sodium\\crypto_pwhash' => [
      0 => 'string',
      'out_len' => 'int',
      'passwd' => 'string',
      'salt' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
    ],
    'sodium\\crypto_pwhash_scryptsalsa208sha256' => [
      0 => 'string',
      'out_len' => 'int',
      'passwd' => 'string',
      'salt' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
    ],
    'sodium\\crypto_pwhash_scryptsalsa208sha256_str' => [
      0 => 'string',
      'passwd' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
    ],
    'sodium\\crypto_pwhash_scryptsalsa208sha256_str_verify' => [
      0 => 'bool',
      'hash' => 'string',
      'passwd' => 'string',
    ],
    'sodium\\crypto_pwhash_str' => [
      0 => 'string',
      'passwd' => 'string',
      'opslimit' => 'int',
      'memlimit' => 'int',
    ],
    'sodium\\crypto_pwhash_str_verify' => [
      0 => 'bool',
      'hash' => 'string',
      'passwd' => 'string',
    ],
    'sodium\\crypto_scalarmult' => [
      0 => 'string',
      'ecdhA' => 'string',
      'ecdhB' => 'string',
    ],
    'sodium\\crypto_scalarmult_base' => [
      0 => 'string',
      'sk' => 'string',
    ],
    'sodium\\crypto_secretbox' => [
      0 => 'string',
      'plaintext' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium\\crypto_secretbox_open' => [
      0 => 'string',
      'ciphertext' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium\\crypto_shorthash' => [
      0 => 'string',
      'message' => 'string',
      'key' => 'string',
    ],
    'sodium\\crypto_sign' => [
      0 => 'string',
      'message' => 'string',
      'secretkey' => 'string',
    ],
    'sodium\\crypto_sign_detached' => [
      0 => 'string',
      'message' => 'string',
      'secretkey' => 'string',
    ],
    'sodium\\crypto_sign_ed25519_pk_to_curve25519' => [
      0 => 'string',
      'sign_pk' => 'string',
    ],
    'sodium\\crypto_sign_ed25519_sk_to_curve25519' => [
      0 => 'string',
      'sign_sk' => 'string',
    ],
    'sodium\\crypto_sign_keypair' => [
      0 => 'string',
    ],
    'sodium\\crypto_sign_keypair_from_secretkey_and_publickey' => [
      0 => 'string',
      'secretkey' => 'string',
      'publickey' => 'string',
    ],
    'sodium\\crypto_sign_open' => [
      0 => 'false|string',
      'signed_message' => 'string',
      'publickey' => 'string',
    ],
    'sodium\\crypto_sign_publickey' => [
      0 => 'string',
      'keypair' => 'string',
    ],
    'sodium\\crypto_sign_publickey_from_secretkey' => [
      0 => 'string',
      'secretkey' => 'string',
    ],
    'sodium\\crypto_sign_secretkey' => [
      0 => 'string',
      'keypair' => 'string',
    ],
    'sodium\\crypto_sign_seed_keypair' => [
      0 => 'string',
      'seed' => 'string',
    ],
    'sodium\\crypto_sign_verify_detached' => [
      0 => 'bool',
      'signature' => 'string',
      'msg' => 'string',
      'publickey' => 'string',
    ],
    'sodium\\crypto_stream' => [
      0 => 'string',
      'length' => 'int',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium\\crypto_stream_xor' => [
      0 => 'string',
      'plaintext' => 'string',
      'nonce' => 'string',
      'key' => 'string',
    ],
    'sodium\\hex2bin' => [
      0 => 'string',
      'hex' => 'string',
    ],
    'sodium\\increment' => [
      0 => 'string',
      '&nonce' => 'string',
    ],
    'sodium\\library_version_major' => [
      0 => 'int',
    ],
    'sodium\\library_version_minor' => [
      0 => 'int',
    ],
    'sodium\\memcmp' => [
      0 => 'int',
      'left' => 'string',
      'right' => 'string',
    ],
    'sodium\\memzero' => [
      0 => 'void',
      '&target' => 'string',
    ],
    'sodium\\randombytes_buf' => [
      0 => 'string',
      'length' => 'int',
    ],
    'sodium\\randombytes_random16' => [
      0 => 'int|string',
    ],
    'sodium\\randombytes_uniform' => [
      0 => 'int',
      'upperBoundNonInclusive' => 'int',
    ],
    'sodium\\version_string' => [
      0 => 'string',
    ],
  ],
];