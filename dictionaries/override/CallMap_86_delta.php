<?php // phpcs:ignoreFile

return [
  'added' => [
    'stream_last_errors' => [
      0 => 'list<StreamError>',
    ],
  ],
  'changed' => [
    'dateinterval::__set_state' => [
      'old' => [
        0 => 'DateInterval',
        'array' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'static',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'datetimezone::__set_state' => [
      'old' => [
        0 => 'DateTimeZone',
        'array' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'static',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'directoryiterator::key' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'int|string',
      ],
    ],
    'filter_var_array' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|null',
        'array' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>|int',
        'add_empty=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'array' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>|int',
        'add_empty=' => 'bool',
      ],
    ],
    'header_register_callback' => [
      'old' => [
        0 => 'bool',
        'callback' => 'callable[impure]():void',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure]():void',
      ],
    ],
    'intlbreakiterator::getpartsiterator' => [
      'old' => [
        0 => 'IntlPartsIterator',
        'type=' => 'string',
      ],
      'new' => [
        0 => 'IntlPartsIterator',
        'type=' => 'int',
      ],
    ],
    'intlcodepointbreakiterator::getpartsiterator' => [
      'old' => [
        0 => 'IntlPartsIterator',
        'type=' => 'string',
      ],
      'new' => [
        0 => 'IntlPartsIterator',
        'type=' => 'int',
      ],
    ],
    'intlrulebasedbreakiterator::getpartsiterator' => [
      'old' => [
        0 => 'IntlPartsIterator',
        'type=' => 'string',
      ],
      'new' => [
        0 => 'IntlPartsIterator',
        'type=' => 'int',
      ],
    ],
    'ldap_free_result' => [
      'old' => [
        0 => 'bool',
        'result' => 'LDAP\\Result',
      ],
      'new' => [
        0 => 'true',
        'result' => 'LDAP\\Result',
      ],
    ],
    'openssl_decrypt' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'cipher_algo' => 'string',
        'passphrase' => 'string',
        'options=' => 'int',
        'iv=' => 'string',
        'tag=' => 'null|string',
        'aad=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'cipher_algo' => 'string',
        'passphrase' => 'string',
        'options=' => 'int',
        'iv=' => 'string',
        'tag=' => 'null|string',
        'aad=' => 'null|string',
      ],
    ],
    'openssl_encrypt' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'cipher_algo' => 'string',
        'passphrase' => 'string',
        'options=' => 'int',
        'iv=' => 'string',
        '&w tag=' => 'string',
        'aad=' => 'string',
        'tag_length=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'cipher_algo' => 'string',
        'passphrase' => 'string',
        'options=' => 'int',
        'iv=' => 'string',
        '&w tag=' => 'string',
        'aad=' => 'null|string',
        'tag_length=' => 'int',
      ],
    ],
    'openssl_sign' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w signature' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
        'padding=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w signature' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
        'padding=' => 'int',
        'salt_length=' => 'int',
      ],
    ],
    'openssl_verify' => [
      'old' => [
        0 => '-1|0|1|false',
        'data' => 'string',
        'signature' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
        'padding=' => 'int',
      ],
      'new' => [
        0 => '-1|0|1|false',
        'data' => 'string',
        'signature' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
        'padding=' => 'int',
        'salt_length=' => 'int',
      ],
    ],
    'pcntl_signal' => [
      'old' => [
        0 => 'bool',
        'signal' => 'int',
        'handler' => 'callable[impure]():void|callable[impure](int):void|callable[impure](int, array<array-key, mixed>):void|int',
        'restart_syscalls=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'signal' => 'int',
        'handler' => 'callable[impure]():void|callable[impure](int):void|callable[impure](int, array<array-key, mixed>):void|int',
        'restart_syscalls=' => 'bool|null',
      ],
    ],
    'readline_completion_function' => [
      'old' => [
        0 => 'bool',
        'callback' => 'callable[impure](string):array<array-key, string>',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure](string):array<array-key, string>',
      ],
    ],
    'register_tick_function' => [
      'old' => [
        0 => 'bool',
        'callback' => 'callable[impure]():void',
        '...args=' => 'mixed',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure]():void',
        '...args=' => 'mixed',
      ],
    ],
    'socket_addrinfo_lookup' => [
      'old' => [
        0 => 'array<array-key, AddressInfo>|false',
        'host' => 'string',
        'service=' => 'null|string',
        'hints=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, AddressInfo>|false',
        'host' => 'string',
        'service=' => 'null|string',
        'hints=' => 'array<array-key, mixed>',
        '&w error_code=' => 'int|null',
      ],
    ],
    'socket_cmsg_space' => [
      'old' => [
        0 => 'int|null',
        'level' => 'int',
        'type' => 'int',
        'num=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'level' => 'int',
        'type' => 'int',
        'num=' => 'int',
      ],
    ],
    'stream_copy_to_stream' => [
      'old' => [
        0 => 'false|int',
        'from' => 'resource',
        'to' => 'resource',
        'length=' => 'int|null',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'from' => 'resource',
        'to' => 'resource',
        'length=' => 'int|null',
        'offset=' => 'int',
        'context=' => 'mixed',
      ],
    ],
    'stream_is_local' => [
      'old' => [
        0 => 'bool',
        'stream' => 'resource|string',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource|string',
        'context=' => 'mixed',
      ],
    ],
    'stream_select' => [
      'old' => [
        0 => 'false|int',
        '&read' => 'array<array-key, resource>|null',
        '&write' => 'array<array-key, resource>|null',
        '&except' => 'array<array-key, resource>|null',
        'seconds' => 'int|null',
        'microseconds=' => 'int|null',
      ],
      'new' => [
        0 => 'false|int',
        '&read' => 'array<array-key, resource>|null',
        '&write' => 'array<array-key, resource>|null',
        '&except' => 'array<array-key, resource>|null',
        'seconds' => 'int|null',
        'microseconds=' => 'int|null',
        'context=' => 'mixed',
      ],
    ],
    'stream_socket_pair' => [
      'old' => [
        0 => 'false|list{resource, resource}',
        'domain' => 'int',
        'type' => 'int',
        'protocol' => 'int',
      ],
      'new' => [
        0 => 'false|list{resource, resource}',
        'domain' => 'int',
        'type' => 'int',
        'protocol' => 'int',
        'context=' => 'mixed',
      ],
    ],
    'zip_entry_close' => [
      'old' => [
        0 => 'bool',
        'zip_entry' => 'resource',
      ],
      'new' => [
        0 => 'true',
        'zip_entry' => 'resource',
      ],
    ],
  ],
  'removed' => [],
];