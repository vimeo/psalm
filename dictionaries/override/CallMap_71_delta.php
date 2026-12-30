<?php // phpcs:ignoreFile

return [
  'added' => [
    'argumentcounterror::__clone' => [
      0 => 'void',
    ],
    'argumentcounterror::__construct' => [
      0 => 'void',
      'message=' => 'string',
      'code=' => 'int',
      'previous=' => 'Throwable|null',
    ],
    'argumentcounterror::__tostring' => [
      0 => 'string',
    ],
    'argumentcounterror::__wakeup' => [
      0 => 'void',
    ],
    'argumentcounterror::getcode' => [
      0 => 'int',
    ],
    'argumentcounterror::getfile' => [
      0 => 'string',
    ],
    'argumentcounterror::getline' => [
      0 => 'int',
    ],
    'argumentcounterror::getmessage' => [
      0 => 'string',
    ],
    'argumentcounterror::getprevious' => [
      0 => 'Throwable|null',
    ],
    'argumentcounterror::gettrace' => [
      0 => 'list<array{args?: array<array-key, mixed>, class?: class-string, file?: string, function: string, line?: int, type?: \'->\'|\'::\'}>',
    ],
    'argumentcounterror::gettraceasstring' => [
      0 => 'string',
    ],
    'chroot' => [
      0 => 'bool',
      'directory' => 'string',
    ],
    'closure::fromcallable' => [
      0 => 'Closure[impure]',
      'callable' => 'callable[impure]',
    ],
    'curl_multi_errno' => [
      0 => 'false|int',
      'mh' => 'resource',
    ],
    'curl_share_errno' => [
      0 => 'false|int',
      'sh' => 'resource',
    ],
    'curl_share_strerror' => [
      0 => 'null|string',
      'errornum' => 'int',
    ],
    'getenv\'1' => [
      0 => 'array<string, string>',
    ],
    'hash_hkdf' => [
      0 => 'false|non-empty-string',
      'ikm' => 'string',
      'algo' => 'string',
      'length=' => 'int',
      'string=' => 'string',
      'salt=' => 'string',
    ],
    'intltimezone::getidforwindowsid' => [
      0 => 'false|string',
      'timezone' => 'string',
      'region=' => 'string',
    ],
    'intltimezone::getwindowsid' => [
      0 => 'false|string',
      'timezone' => 'string',
    ],
    'is_iterable' => [
      0 => 'bool',
      'var' => 'mixed',
    ],
    'mongodb\\driver\\manager::addsubscriber' => [
      0 => 'void',
      'subscriber' => 'MongoDB\\Driver\\Monitoring\\Subscriber',
    ],
    'mongodb\\driver\\manager::removesubscriber' => [
      0 => 'void',
      'subscriber' => 'MongoDB\\Driver\\Monitoring\\Subscriber',
    ],
    'mongodb\\driver\\monitoring\\commandfailedevent::getserviceid' => [
      0 => 'MongoDB\\BSON\\ObjectId|null',
    ],
    'mongodb\\driver\\monitoring\\commandstartedevent::getserviceid' => [
      0 => 'MongoDB\\BSON\\ObjectId|null',
    ],
    'mongodb\\driver\\monitoring\\commandsucceededevent::getserviceid' => [
      0 => 'MongoDB\\BSON\\ObjectId|null',
    ],
    'mongodb\\driver\\serverapi::bsonserialize' => [
      0 => 'stdClass',
    ],
    'mongodb\\driver\\serverapi::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'openssl_get_curve_names' => [
      0 => 'list<string>',
    ],
    'pcntl_async_signals' => [
      0 => 'bool',
      'on' => 'bool',
    ],
    'pcntl_signal_get_handler' => [
      0 => 'int|string',
      'signo' => 'int',
    ],
    'reflectionclass::getreflectionconstant' => [
      0 => 'ReflectionClassConstant|false',
      'name' => 'string',
    ],
    'reflectionclass::getreflectionconstants' => [
      0 => 'list<ReflectionClassConstant>',
    ],
    'reflectionclassconstant::__construct' => [
      0 => 'void',
      'class' => 'class-string|object',
      'name' => 'string',
    ],
    'reflectionclassconstant::__tostring' => [
      0 => 'string',
    ],
    'reflectionclassconstant::export' => [
      0 => 'string',
      'class' => 'mixed',
      'name' => 'string',
      'return=' => 'bool',
    ],
    'reflectionclassconstant::getdeclaringclass' => [
      0 => 'ReflectionClass',
    ],
    'reflectionclassconstant::getdoccomment' => [
      0 => 'false|string',
    ],
    'reflectionclassconstant::getmodifiers' => [
      0 => 'int',
    ],
    'reflectionclassconstant::getname' => [
      0 => 'string',
    ],
    'reflectionclassconstant::getvalue' => [
      0 => 'array<array-key, scalar>|null|scalar',
    ],
    'reflectionclassconstant::isprivate' => [
      0 => 'bool',
    ],
    'reflectionclassconstant::isprotected' => [
      0 => 'bool',
    ],
    'reflectionclassconstant::ispublic' => [
      0 => 'bool',
    ],
    'reflectionnamedtype::__clone' => [
      0 => 'void',
    ],
    'reflectionnamedtype::__tostring' => [
      0 => 'string',
    ],
    'reflectionnamedtype::allowsnull' => [
      0 => 'bool',
    ],
    'reflectionnamedtype::getname' => [
      0 => 'string',
    ],
    'reflectionnamedtype::isbuiltin' => [
      0 => 'bool',
    ],
    'reflectionobject::getreflectionconstant' => [
      0 => 'ReflectionClassConstant|false',
      'name' => 'string',
    ],
    'reflectionobject::getreflectionconstants' => [
      0 => 'list<ReflectionClassConstant>',
    ],
    'sapi_windows_cp_conv' => [
      0 => 'null|string',
      'in_codepage' => 'int|string',
      'out_codepage' => 'int|string',
      'subject' => 'string',
    ],
    'sapi_windows_cp_get' => [
      0 => 'int',
      'kind=' => 'string',
    ],
    'sapi_windows_cp_is_utf8' => [
      0 => 'bool',
    ],
    'sapi_windows_cp_set' => [
      0 => 'bool',
      'codepage' => 'int',
    ],
    'session_create_id' => [
      0 => 'false|string',
      'prefix=' => 'string',
    ],
    'session_gc' => [
      0 => 'false|int',
    ],
  ],
  'changed' => [
    'array_merge' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_merge_recursive' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_replace' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_replace_recursive' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'arrayiterator::__construct' => [
      'old' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'ar_flags=' => 'int',
        'iterator_class=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'input=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
        'iterator_class=' => 'mixed',
      ],
    ],
    'arrayobject::__construct' => [
      'old' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'ar_flags=' => 'int',
        'iterator_class=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'input=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
        'iterator_class=' => 'class-string',
      ],
    ],
    'bzcompress' => [
      'old' => [
        0 => 'int|string',
        'source' => 'string',
        'blocksize' => 'int',
        'workfactor=' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'source' => 'string',
        'blocksize=' => 'int',
        'workfactor=' => 'int',
      ],
    ],
    'date_create' => [
      'old' => [
        0 => 'DateTime|false',
        'time=' => 'string',
        'object=' => 'DateTimeZone|null',
      ],
      'new' => [
        0 => 'DateTime|false',
        'time=' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
    ],
    'date_create_immutable' => [
      'old' => [
        0 => 'DateTimeImmutable|false',
        'time=' => 'string',
        'object=' => 'DateTimeZone|null',
      ],
      'new' => [
        0 => 'DateTimeImmutable|false',
        'time=' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
    ],
    'date_time_set' => [
      'old' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'hour' => 'int',
        'minute' => 'int',
        'second=' => 'int',
      ],
      'new' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'hour' => 'int',
        'minute' => 'int',
        'second=' => 'int',
        'microseconds=' => 'int',
      ],
    ],
    'datetime::__construct' => [
      'old' => [
        0 => 'void',
        'time=' => 'string',
        'object=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'time=' => 'string',
        'timezone=' => 'mixed',
      ],
    ],
    'datetime::settime' => [
      'old' => [
        0 => 'static',
        'hour' => 'int',
        'minute' => 'int',
        'second=' => 'int',
      ],
      'new' => [
        0 => 'static',
        'hour' => 'int',
        'minute' => 'int',
        'second=' => 'int',
        'microseconds=' => 'int',
      ],
    ],
    'datetimezone::listidentifiers' => [
      'old' => [
        0 => 'false|list<string>',
        'what=' => 'int',
        'country=' => 'string',
      ],
      'new' => [
        0 => 'false|list<string>',
        'what=' => 'int',
        'country=' => 'null|string',
      ],
    ],
    'fsockopen' => [
      'old' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port' => 'int',
        '&w errno=' => 'int',
        '&w errstr=' => 'string',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        '&w errno=' => 'int',
        '&w errstr=' => 'string',
        'timeout=' => 'float',
      ],
    ],
    'get_defined_functions' => [
      'old' => [
        0 => 'array{internal: list<callable-string>, user: list<callable-string>}',
      ],
      'new' => [
        0 => 'array{internal: list<callable-string>, user: list<callable-string>}',
        'exclude_disabled=' => 'bool',
      ],
    ],
    'get_headers' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'url' => 'string',
        'format=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'url' => 'string',
        'format=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'getenv' => [
      'old' => [
        0 => 'false|string',
        'varname' => 'string',
        'local_only=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'varname=' => 'string',
        'local_only=' => 'bool',
      ],
    ],
    'getopt' => [
      'old' => [
        0 => 'array<string, false|list<false|string>|string>|false',
        'options' => 'string',
        'opts=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<string, false|list<false|string>|string>|false',
        'options' => 'string',
        'opts=' => 'array<array-key, mixed>',
        '&w optind=' => 'int',
      ],
    ],
    'hash_update_file' => [
      'old' => [
        0 => 'bool',
        'context' => 'resource',
        'filename' => 'string',
        'context_3=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'context' => 'resource',
        'filename' => 'string',
        'stream_context=' => 'resource',
      ],
    ],
    'imagegd' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|resource|string',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
      ],
    ],
    'imagegd2' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|resource|string',
        'chunk_size=' => 'int',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'chunk_size=' => 'int',
        'type=' => 'int',
      ],
    ],
    'imagegif' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|resource|string',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
      ],
    ],
    'imagejpeg' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|resource|string',
        'quality=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'quality=' => 'int',
      ],
    ],
    'imagepng' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|resource|string',
        'quality=' => 'int',
        'filters=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'quality=' => 'int',
        'filters=' => 'int',
      ],
    ],
    'imagesetinterpolation' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'method' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'method=' => 'int',
      ],
    ],
    'imagewbmp' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|resource|string',
        'foreground=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'foreground=' => 'int',
      ],
    ],
    'imagewebp' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|resource|string',
        'quality=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'quality=' => 'int',
      ],
    ],
    'intldateformatter::format' => [
      'old' => [
        0 => 'false|string',
        'args=' => 'DateTime|IntlCalendar|array{0?: int, 1?: int, 2?: int, 3?: int, 4?: int, 5?: int, 6?: int, 7?: int, 8?: int, tm_hour?: int, tm_isdst?: int, tm_mday?: int, tm_min?: int, tm_mon?: int, tm_sec?: int, tm_wday?: int, tm_yday?: int, tm_year?: int}|float|int|string',
        'array=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'args=' => 'DateTimeInterface|IntlCalendar|array{0?: int, 1?: int, 2?: int, 3?: int, 4?: int, 5?: int, 6?: int, 7?: int, 8?: int, tm_hour?: int, tm_isdst?: int, tm_mday?: int, tm_min?: int, tm_mon?: int, tm_sec?: int, tm_wday?: int, tm_yday?: int, tm_year?: int}|float|int|string',
        'array=' => 'mixed',
      ],
    ],
    'mongodb\\driver\\manager::selectserver' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Server',
        'readPreference' => 'MongoDB\\Driver\\ReadPreference',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\Server',
        'readPreference=' => 'MongoDB\\Driver\\ReadPreference|null',
      ],
    ],
    'mt_srand' => [
      'old' => [
        0 => 'void',
        'seed=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'seed=' => 'int',
        'mode=' => 'int',
      ],
    ],
    'mysqli::query' => [
      'old' => [
        0 => 'bool|mysqli_result',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool|mysqli_result',
        'query' => 'string',
        'resultmode=' => 'int',
      ],
    ],
    'mysqli_escape_string' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli',
        'query' => 'string',
      ],
      'new' => [
        0 => 'string',
        'link' => 'mysqli',
        'query' => 'string',
        'resultmode=' => 'mixed',
      ],
    ],
    'mysqli_multi_query' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'link' => 'mysqli',
        'query=' => 'string',
      ],
    ],
    'mysqli_query' => [
      'old' => [
        0 => 'bool|mysqli_result',
        'link' => 'mysqli',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool|mysqli_result',
        'link' => 'mysqli',
        'query' => 'string',
        'resultmode=' => 'int',
      ],
    ],
    'mysqli_real_query' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'link' => 'mysqli',
        'query=' => 'string',
      ],
    ],
    'openssl_csr_get_public_key' => [
      'old' => [
        0 => 'false|resource',
        'csr' => 'resource|string',
      ],
      'new' => [
        0 => 'false|resource',
        'csr' => 'resource|string',
        'use_shortnames=' => 'bool',
      ],
    ],
    'openssl_csr_get_subject' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'csr' => 'resource|string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'csr' => 'resource|string',
        'use_shortnames=' => 'bool',
      ],
    ],
    'openssl_decrypt' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'method' => 'string',
        'password' => 'string',
        'options=' => 'int',
        'iv=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'method' => 'string',
        'password' => 'string',
        'options=' => 'int',
        'iv=' => 'string',
        'tag=' => 'string',
        'aad=' => 'string',
      ],
    ],
    'openssl_encrypt' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'method' => 'string',
        'password' => 'string',
        'options=' => 'int',
        'iv=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'method' => 'string',
        'password' => 'string',
        'options=' => 'int',
        'iv=' => 'string',
        '&w tag=' => 'string',
        'aad=' => 'string',
        'tag_length=' => 'int',
      ],
    ],
    'openssl_pkcs12_export' => [
      'old' => [
        0 => 'bool',
        'x509' => 'resource|string',
        '&w out' => 'string',
        'priv_key' => 'array<array-key, mixed>|resource|string',
        'pass' => 'string',
        'args' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'x509' => 'resource|string',
        '&w out' => 'string',
        'priv_key' => 'array<array-key, mixed>|resource|string',
        'pass' => 'string',
        'args=' => 'array<array-key, mixed>',
      ],
    ],
    'openssl_x509_checkpurpose' => [
      'old' => [
        0 => 'bool|int',
        'x509cert' => 'resource|string',
        'purpose' => 'int',
        'cainfo' => 'array<array-key, mixed>',
        'untrustedfile=' => 'string',
      ],
      'new' => [
        0 => 'bool|int',
        'x509cert' => 'resource|string',
        'purpose' => 'int',
        'cainfo=' => 'array<array-key, mixed>',
        'untrustedfile=' => 'string',
      ],
    ],
    'openssl_x509_parse' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'x509' => 'resource|string',
        'shortname' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'x509' => 'resource|string',
        'shortname=' => 'bool',
      ],
    ],
    'pdo::sqlitecreatefunction' => [
      'old' => [
        0 => 'bool',
        'function_name' => 'string',
        'callback' => 'callable[impure]',
        'num_args=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'function_name' => 'string',
        'callback' => 'callable[impure]',
        'num_args=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'pfsockopen' => [
      'old' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port' => 'int',
        '&w errno=' => 'int',
        '&w errstr=' => 'string',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        '&w errno=' => 'int',
        '&w errstr=' => 'string',
        'timeout=' => 'float',
      ],
    ],
    'pg_fetch_all' => [
      'old' => [
        0 => 'array<array-key, array<array-key, mixed>>',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, array<array-key, mixed>>',
        'result' => 'resource',
        'result_type=' => 'int',
      ],
    ],
    'pg_last_notice' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool|string',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool|string',
        'connection' => 'resource',
        'option=' => 'int',
      ],
    ],
    'pg_select' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|string',
        'db' => 'resource',
        'table' => 'string',
        'ids' => 'array<array-key, mixed>',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|string',
        'db' => 'resource',
        'table' => 'string',
        'ids' => 'array<array-key, mixed>',
        'options=' => 'int',
        'result_type=' => 'int',
      ],
    ],
    'recursivearrayiterator::__construct' => [
      'old' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'ar_flags=' => 'int',
        'iterator_class=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'input=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
        'iterator_class=' => 'mixed',
      ],
    ],
    'sessionhandler::gc' => [
      'old' => [
        0 => 'bool',
        'maxlifetime' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'maxlifetime' => 'int',
      ],
    ],
    'sqlite3::createfunction' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'callback' => 'callable[impure]',
        'argument_count=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'callback' => 'callable[impure]',
        'argument_count=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'srand' => [
      'old' => [
        0 => 'void',
        'seed=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'seed=' => 'int',
        'mode=' => 'int',
      ],
    ],
    'strpbrk' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'char_list=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'char_list' => 'string',
      ],
    ],
    'strtok' => [
      'old' => [
        0 => 'false|non-empty-string',
        'str' => 'string',
        'token' => 'string',
      ],
      'new' => [
        0 => 'false|non-empty-string',
        'str' => 'string',
        'token=' => 'string',
      ],
    ],
    'swoole\\coroutine\\mysql::connect' => [
      'old' => [
        0 => 'ReturnType',
        'server_config' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'ReturnType',
        'server_config=' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\http\\response::cookie' => [
      'old' => [
        0 => 'string',
        'name' => 'string',
        'value=' => 'string',
        'expires=' => 'string',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'string',
        'httponly=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'name' => 'string',
        'value=' => 'string',
        'expires=' => 'string',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'string',
        'httponly=' => 'string',
        'samesite=' => 'mixed',
        'priority=' => 'mixed',
      ],
    ],
    'swoole\\http\\response::rawcookie' => [
      'old' => [
        0 => 'ReturnType',
        'name' => 'string',
        'value=' => 'string',
        'expires=' => 'string',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'string',
        'httponly=' => 'string',
      ],
      'new' => [
        0 => 'ReturnType',
        'name' => 'string',
        'value=' => 'string',
        'expires=' => 'string',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'string',
        'httponly=' => 'string',
        'samesite=' => 'mixed',
        'priority=' => 'mixed',
      ],
    ],
    'swoole\\process::daemon' => [
      'old' => [
        0 => 'void',
        'nochdir=' => 'bool',
        'noclose=' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'nochdir=' => 'bool',
        'noclose=' => 'bool',
        'pipes=' => 'mixed',
      ],
    ],
    'swoole\\server::after' => [
      'old' => [
        0 => 'ReturnType',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        'param=' => 'string',
      ],
      'new' => [
        0 => 'ReturnType',
        'ms' => 'int',
        'callback' => 'callable[impure]',
      ],
    ],
    'swoole\\websocket\\server::pack' => [
      'old' => [
        0 => 'binary',
        'data' => 'string',
        'opcode=' => 'string',
        'finish=' => 'string',
        'mask=' => 'string',
      ],
      'new' => [
        0 => 'binary',
        'data' => 'string',
        'opcode=' => 'string',
        'flags=' => 'string',
      ],
    ],
    'swoole\\websocket\\server::push' => [
      'old' => [
        0 => 'void',
        'fd' => 'string',
        'data' => 'string',
        'opcode=' => 'string',
        'finish=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'fd' => 'string',
        'data' => 'string',
        'opcode=' => 'string',
        'flags=' => 'string',
      ],
    ],
    'swoole_timer_after' => [
      'old' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        '...params=' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
      ],
    ],
    'swoole_timer_tick' => [
      'old' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        '...params=' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
      ],
    ],
    'timezone_identifiers_list' => [
      'old' => [
        0 => 'false|list<string>',
        'what=' => 'int',
        'country=' => 'string',
      ],
      'new' => [
        0 => 'false|list<string>',
        'what=' => 'int',
        'country=' => 'null|string',
      ],
    ],
    'unpack' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'format' => 'string',
        'input' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'format' => 'string',
        'input' => 'string',
        'offset=' => 'int',
      ],
    ],
    'xml_set_object' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        '&obj' => 'object',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'resource',
        'obj' => 'object',
      ],
    ],
  ],
  'removed' => [
    'swoole\\buffer::__destruct' => [
      0 => 'void',
    ],
    'swoole\\buffer::__tostring' => [
      0 => 'string',
    ],
    'swoole\\buffer::append' => [
      0 => 'int',
      'data' => 'string',
    ],
    'swoole\\buffer::clear' => [
      0 => 'void',
    ],
    'swoole\\buffer::expand' => [
      0 => 'int',
      'size' => 'int',
    ],
    'swoole\\buffer::read' => [
      0 => 'string',
      'offset' => 'int',
      'length' => 'int',
    ],
    'swoole\\buffer::recycle' => [
      0 => 'void',
    ],
    'swoole\\buffer::substr' => [
      0 => 'string',
      'offset' => 'int',
      'length=' => 'int',
      'remove=' => 'bool',
    ],
    'swoole\\buffer::write' => [
      0 => 'void',
      'offset' => 'int',
      'data' => 'string',
    ],
    'swoole\\client::on' => [
      0 => 'void',
      'event_name' => 'string',
      'callback' => 'callable[impure]',
    ],
    'swoole\\client::pause' => [
      0 => 'void',
    ],
    'swoole\\client::pipe' => [
      0 => 'void',
      'dst_socket' => 'string',
    ],
    'swoole\\client::resume' => [
      0 => 'void',
    ],
    'swoole\\client::sleep' => [
      0 => 'void',
    ],
    'swoole\\client::wakeup' => [
      0 => 'void',
    ],
    'swoole\\serialize::pack' => [
      0 => 'ReturnType',
      'data' => 'string',
      'flag=' => 'int',
    ],
    'swoole\\serialize::unpack' => [
      0 => 'ReturnType',
      'string' => 'string',
      'flag=' => 'string',
    ],
  ],
];