<?php // phpcs:ignoreFile

return [
  'added' => [
    'ini_parse_quantity' => [
      0 => 'int',
      'shorthand' => 'non-empty-string',
    ],
    'libxml_get_external_entity_loader' => [
      0 => 'callable[impure](string, string, array{directory: null|string, extSubSystem: null|string, extSubURI: null|string, intSubName: null|string}):(null|resource|string)|null',
    ],
    'mysqli::execute_query' => [
      0 => 'bool|mysqli_result',
      'query' => 'non-empty-string',
      'params=' => 'list<mixed>|null',
    ],
    'mysqli_execute_query' => [
      0 => 'bool|mysqli_result',
      'mysql' => 'mysqli',
      'query' => 'non-empty-string',
      'params=' => 'list<mixed>|null',
    ],
    'openssl_cipher_key_length' => [
      0 => 'false|int<1, max>',
      'cipher_algo' => 'non-empty-string',
    ],
    'sodium_crypto_stream_xchacha20_xor_ic' => [
      0 => 'string',
      'message' => 'string',
      'nonce' => 'non-empty-string',
      'counter' => 'int',
      'key' => 'non-empty-string',
    ],
    'ziparchive::getstreamindex' => [
      0 => 'false|resource',
      'index' => 'int',
      'flags=' => 'int',
    ],
    'ziparchive::getstreamname' => [
      0 => 'false|resource',
      'name' => 'string',
      'flags=' => 'int',
    ],
  ],
  'changed' => [
    'array_walk' => [
      'old' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure]',
        'arg=' => 'mixed',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure]',
        'arg=' => 'mixed',
      ],
    ],
    'array_walk_recursive' => [
      'old' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure]',
        'arg=' => 'mixed',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure]',
        'arg=' => 'mixed',
      ],
    ],
    'dba_fetch' => [
      'old' => [
        0 => 'false|string',
        'key' => 'array<array-key, mixed>|string',
        'skip' => 'int',
        'dba=' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'array<array-key, mixed>|string',
        'dba' => 'resource',
        'skip=' => 'int',
      ],
    ],
    'dba_fetch\'1' => [
      'old' => [
        0 => 'false|string',
        'key' => 'array<array-key, mixed>|string',
        'skip' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'array<array-key, mixed>|string',
        'dba' => 'resource',
      ],
    ],
    'dba_open' => [
      'old' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'string',
        '...handler_params=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'null|string',
        'permission=' => 'int',
        'map_size=' => 'int',
        'flags=' => 'int|null',
      ],
    ],
    'dba_popen' => [
      'old' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'string',
        '...handler_params=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'null|string',
        'permission=' => 'int',
        'map_size=' => 'int',
        'flags=' => 'int|null',
      ],
    ],
    'ds\\sequence::filter' => [
      'old' => [
        0 => 'Ds\\Sequence',
        'callback=' => 'callable[impure]|null',
      ],
      'new' => [
        0 => 'Ds\\Sequence',
        'callback=' => 'callable[impure]',
      ],
    ],
    'ds\\sequence::sort' => [
      'old' => [
        0 => 'void',
        'comparator=' => 'callable[impure]|null',
      ],
      'new' => [
        0 => 'void',
        'comparator=' => 'callable[impure]',
      ],
    ],
    'iterator_count' => [
      'old' => [
        0 => 'int<0, max>',
        'iterator' => 'Traversable',
      ],
      'new' => [
        0 => 'int<0, max>',
        'iterator' => 'Traversable|array<array-key, mixed>',
      ],
    ],
    'iterator_to_array' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'iterator' => 'Traversable',
        'preserve_keys=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'iterator' => 'Traversable|array<array-key, mixed>',
        'preserve_keys=' => 'bool',
      ],
    ],
    'mb_get_info' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|int|string',
        'type=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|int|null|string',
        'type=' => 'string',
      ],
    ],
    'passthru' => [
      'old' => [
        0 => 'bool|null',
        'command' => 'string',
        '&w result_code=' => 'int',
      ],
      'new' => [
        0 => 'false|null',
        'command' => 'string',
        '&w result_code=' => 'int',
      ],
    ],
    'register_shutdown_function' => [
      'old' => [
        0 => 'bool|null',
        'callback' => 'callable[impure]',
        '...args=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'callback' => 'callable[impure]',
        '...args=' => 'mixed',
      ],
    ],
    'str_split' => [
      'old' => [
        0 => 'non-empty-list<string>',
        'string' => 'string',
        'length=' => 'int<1, max>',
      ],
      'new' => [
        0 => 'list<non-empty-string>',
        'string' => 'string',
        'length=' => 'int<1, max>',
      ],
    ],
    'strnatcasecmp' => [
      'old' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
      'new' => [
        0 => 'int<-1, 1>',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'strnatcmp' => [
      'old' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
      'new' => [
        0 => 'int<-1, 1>',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'strncasecmp' => [
      'old' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
        'length' => 'int',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
        'length' => 'int<0, max>',
      ],
    ],
    'strncmp' => [
      'old' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
        'length' => 'int',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
        'length' => 'int<0, max>',
      ],
    ],
    'swoole\\coroutine\\http\\client::setdata' => [
      'old' => [
        0 => 'bool',
        'data' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'array<array-key, mixed>|string',
        'length=' => 'int|null',
      ],
    ],
    'swoole\\http\\response::sendfile' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
        'delete_file=' => 'bool',
      ],
    ],
    'swoole\\server::sendfile' => [
      'old' => [
        0 => 'bool',
        'conn_fd' => 'int',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'conn_fd' => 'int',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
        'delete_file=' => 'bool',
      ],
    ],
    'swoole\\server\\port::set' => [
      'old' => [
        0 => 'void',
        'settings' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'settings' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\table::count' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'mode=' => 'int',
      ],
    ],
    'swoole\\table::decr' => [
      'old' => [
        0 => 'float|int',
        'key' => 'string',
        'column' => 'string',
        'incrby=' => 'int',
      ],
      'new' => [
        0 => 'false|float|int',
        'key' => 'string',
        'column' => 'string',
        'incrby=' => 'int',
      ],
    ],
    'swoole\\table::incr' => [
      'old' => [
        0 => 'float|int',
        'key' => 'string',
        'column' => 'string',
        'incrby=' => 'int',
      ],
      'new' => [
        0 => 'false|float|int',
        'key' => 'string',
        'column' => 'string',
        'incrby=' => 'int',
      ],
    ],
    'swoole\\websocket\\server::unpack' => [
      'old' => [
        0 => 'Swoole\\WebSocket\\Frame',
        'data' => 'string',
      ],
      'new' => [
        0 => 'Swoole\\WebSocket\\Frame|false',
        'data' => 'string',
      ],
    ],
    'swoole_get_local_ip' => [
      'old' => [
        0 => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'family=' => 'int',
      ],
    ],
    'swoole_timer_after' => [
      'old' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        '...params=' => 'mixed',
      ],
    ],
    'swoole_timer_tick' => [
      'old' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        '...params=' => 'mixed',
      ],
    ],
  ],
  'removed' => [
    'ds\\deque::allocate' => [
      0 => 'void',
      'capacity' => 'int',
    ],
    'ds\\deque::apply' => [
      0 => 'void',
      'callback' => 'callable[impure]',
    ],
    'ds\\deque::clear' => [
      0 => 'void',
    ],
    'ds\\deque::get' => [
      0 => 'void',
      'index' => 'int',
    ],
    'ds\\deque::insert' => [
      0 => 'void',
      'index' => 'int',
      '...values=' => 'mixed',
    ],
    'ds\\deque::jsonserialize' => [
      0 => 'array<array-key, mixed>',
    ],
    'ds\\deque::push' => [
      0 => 'void',
      '...values=' => 'mixed',
    ],
    'ds\\deque::reverse' => [
      0 => 'void',
    ],
    'ds\\deque::rotate' => [
      0 => 'void',
      'rotations' => 'int',
    ],
    'ds\\deque::set' => [
      0 => 'void',
      'index' => 'int',
      'value' => 'mixed',
    ],
    'ds\\deque::sort' => [
      0 => 'void',
      'comparator=' => 'callable[impure]|null',
    ],
    'ds\\deque::sum' => [
      0 => 'float|int',
    ],
    'ds\\deque::unshift' => [
      0 => 'void',
      '...values=' => 'mixed',
    ],
    'ds\\priorityqueue::allocate' => [
      0 => 'void',
      'capacity' => 'int',
    ],
    'ds\\priorityqueue::clear' => [
      0 => 'void',
    ],
    'ds\\priorityqueue::jsonserialize' => [
      0 => 'array<array-key, mixed>',
    ],
    'ds\\priorityqueue::push' => [
      0 => 'void',
      'value' => 'mixed',
      'priority' => 'int',
    ],
    'ds\\queue::allocate' => [
      0 => 'void',
      'capacity' => 'int',
    ],
    'ds\\queue::clear' => [
      0 => 'void',
    ],
    'ds\\queue::jsonserialize' => [
      0 => 'array<array-key, mixed>',
    ],
    'ds\\queue::push' => [
      0 => 'void',
      '...values=' => 'mixed',
    ],
    'ds\\stack::allocate' => [
      0 => 'void',
      'capacity' => 'int',
    ],
    'ds\\stack::clear' => [
      0 => 'void',
    ],
    'ds\\stack::jsonserialize' => [
      0 => 'array<array-key, mixed>',
    ],
    'ds\\stack::push' => [
      0 => 'void',
      '...values=' => 'mixed',
    ],
    'ds\\vector::allocate' => [
      0 => 'void',
      'capacity' => 'int',
    ],
    'ds\\vector::apply' => [
      0 => 'void',
      'callback' => 'callable[impure]',
    ],
    'ds\\vector::clear' => [
      0 => 'void',
    ],
    'ds\\vector::insert' => [
      0 => 'void',
      'index' => 'int',
      '...values=' => 'mixed',
    ],
    'ds\\vector::jsonserialize' => [
      0 => 'array<array-key, mixed>',
    ],
    'ds\\vector::push' => [
      0 => 'void',
      '...values=' => 'mixed',
    ],
    'ds\\vector::reverse' => [
      0 => 'void',
    ],
    'ds\\vector::rotate' => [
      0 => 'void',
      'rotations' => 'int',
    ],
    'ds\\vector::set' => [
      0 => 'void',
      'index' => 'int',
      'value' => 'mixed',
    ],
    'ds\\vector::sort' => [
      0 => 'void',
      'comparator=' => 'callable[impure]|null',
    ],
    'ds\\vector::sum' => [
      0 => 'float|int',
    ],
    'ds\\vector::unshift' => [
      0 => 'void',
      '...values=' => 'mixed',
    ],
  ],
];