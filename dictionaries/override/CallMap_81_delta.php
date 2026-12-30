<?php // phpcs:ignoreFile

return [
  'added' => [
    'fdatasync' => [
      0 => 'bool',
      'stream' => 'resource',
    ],
    'fiber::resume' => [
      0 => 'mixed',
      'value=' => 'mixed|null',
    ],
    'fiber::suspend' => [
      0 => 'mixed',
      'value=' => 'mixed|null',
    ],
    'fsync' => [
      0 => 'bool',
      'stream' => 'resource',
    ],
    'imageavif' => [
      0 => 'bool',
      'image' => 'GdImage',
      'file=' => 'null|resource|string',
      'quality=' => 'int',
      'speed=' => 'int',
    ],
    'reflectionenum::getbackingtype' => [
      0 => 'ReflectionType|null',
    ],
    'reflectionenum::getcases' => [
      0 => 'list<ReflectionEnumUnitCase>',
    ],
    'sodium_crypto_stream_xchacha20' => [
      0 => 'non-empty-string',
      'length' => 'int<1, max>',
      'nonce' => 'non-empty-string',
      'key' => 'non-empty-string',
    ],
    'sodium_crypto_stream_xchacha20_keygen' => [
      0 => 'non-empty-string',
    ],
    'sodium_crypto_stream_xchacha20_xor' => [
      0 => 'string',
      'message' => 'string',
      'nonce' => 'non-empty-string',
      'key' => 'non-empty-string',
    ],
  ],
  'changed' => [
    'appenditerator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'appenditerator::getiteratorindex' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int|null',
      ],
    ],
    'cachingiterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'callbackfilteriterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'ctype_alnum' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_alpha' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_cntrl' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_digit' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_graph' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_lower' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_print' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_punct' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_space' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_upper' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'ctype_xdigit' => [
      'old' => [
        0 => 'bool',
        'text' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'current' => [
      'old' => [
        0 => 'false|mixed',
        'array' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'false|mixed',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'datefmt_create' => [
      'old' => [
        0 => 'IntlDateFormatter|null',
        'locale' => 'null|string',
        'dateType' => 'int',
        'timeType' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlDateFormatter|null',
        'locale' => 'null|string',
        'dateType=' => 'int',
        'timeType=' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
    ],
    'define' => [
      'old' => [
        0 => 'bool',
        'constant_name' => 'string',
        'value' => 'array<array-key, mixed>|null|scalar',
        'case_insensitive=' => 'false',
      ],
      'new' => [
        0 => 'bool',
        'constant_name' => 'string',
        'value' => 'mixed',
        'case_insensitive=' => 'false',
      ],
    ],
    'domdocument::createcomment' => [
      'old' => [
        0 => 'DOMComment|false',
        'data' => 'string',
      ],
      'new' => [
        0 => 'DOMComment',
        'data' => 'string',
      ],
    ],
    'domdocument::createdocumentfragment' => [
      'old' => [
        0 => 'DOMDocumentFragment|false',
      ],
      'new' => [
        0 => 'DOMDocumentFragment',
      ],
    ],
    'domdocument::createtextnode' => [
      'old' => [
        0 => 'DOMText|false',
        'data' => 'string',
      ],
      'new' => [
        0 => 'DOMText',
        'data' => 'string',
      ],
    ],
    'eventhttprequest::gethost' => [
      'old' => [
        0 => 'null|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'eventhttprequest::geturi' => [
      'old' => [
        0 => 'null|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'filteriterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'finfo_buffer' => [
      'old' => [
        0 => 'false|string',
        'finfo' => 'resource',
        'string' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'false|string',
        'finfo' => 'finfo',
        'string' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'finfo_close' => [
      'old' => [
        0 => 'bool',
        'finfo' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'finfo' => 'finfo',
      ],
    ],
    'finfo_file' => [
      'old' => [
        0 => 'false|string',
        'finfo' => 'resource',
        'filename' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'false|string',
        'finfo' => 'finfo',
        'filename' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'finfo_open' => [
      'old' => [
        0 => 'false|resource',
        'flags=' => 'int',
        'magic_database=' => 'null|string',
      ],
      'new' => [
        0 => 'false|finfo',
        'flags=' => 'int',
        'magic_database=' => 'null|string',
      ],
    ],
    'finfo_set_flags' => [
      'old' => [
        0 => 'bool',
        'finfo' => 'resource',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'finfo' => 'finfo',
        'flags' => 'int',
      ],
    ],
    'fputcsv' => [
      'old' => [
        0 => 'false|int',
        'stream' => 'resource',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'stream' => 'resource',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
        'eol=' => 'string',
      ],
    ],
    'ftp_alloc' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'size' => 'int',
        '&w response=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'size' => 'int',
        '&w response=' => 'string',
      ],
    ],
    'ftp_append' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
      ],
    ],
    'ftp_cdup' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
      ],
    ],
    'ftp_chdir' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'directory' => 'string',
      ],
    ],
    'ftp_chmod' => [
      'old' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'permissions' => 'int',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'ftp' => 'FTP\\Connection',
        'permissions' => 'int',
        'filename' => 'string',
      ],
    ],
    'ftp_close' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
      ],
    ],
    'ftp_connect' => [
      'old' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
      ],
      'new' => [
        0 => 'FTP\\Connection|false',
        'hostname' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
      ],
    ],
    'ftp_delete' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'filename' => 'string',
      ],
    ],
    'ftp_exec' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'command' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'command' => 'string',
      ],
    ],
    'ftp_fget' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'stream' => 'resource',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'stream' => 'resource',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_fput' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'stream' => 'resource',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'remote_filename' => 'string',
        'stream' => 'resource',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_get' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'local_filename' => 'string',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'local_filename' => 'string',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_get_option' => [
      'old' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'option' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'ftp' => 'FTP\\Connection',
        'option' => 'int',
      ],
    ],
    'ftp_login' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'username' => 'string',
        'password' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'username' => 'string',
        'password' => 'string',
      ],
    ],
    'ftp_mdtm' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'FTP\\Connection',
        'filename' => 'string',
      ],
    ],
    'ftp_mkdir' => [
      'old' => [
        0 => 'false|string',
        'ftp' => 'resource',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ftp' => 'FTP\\Connection',
        'directory' => 'string',
      ],
    ],
    'ftp_mlsd' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'ftp' => 'resource',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ftp' => 'FTP\\Connection',
        'directory' => 'string',
      ],
    ],
    'ftp_nb_continue' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'FTP\\Connection',
      ],
    ],
    'ftp_nb_fget' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
        'stream' => 'resource',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'FTP\\Connection',
        'stream' => 'resource',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_nb_fput' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'stream' => 'resource',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'FTP\\Connection',
        'remote_filename' => 'string',
        'stream' => 'resource',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_nb_get' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
        'local_filename' => 'string',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'ftp' => 'FTP\\Connection',
        'local_filename' => 'string',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_nb_put' => [
      'old' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'ftp' => 'FTP\\Connection',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_nlist' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'ftp' => 'resource',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ftp' => 'FTP\\Connection',
        'directory' => 'string',
      ],
    ],
    'ftp_pasv' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'enable' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'enable' => 'bool',
      ],
    ],
    'ftp_put' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_pwd' => [
      'old' => [
        0 => 'false|string',
        'ftp' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ftp' => 'FTP\\Connection',
      ],
    ],
    'ftp_quit' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
      ],
    ],
    'ftp_raw' => [
      'old' => [
        0 => 'array<array-key, mixed>|null',
        'ftp' => 'resource',
        'command' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'ftp' => 'FTP\\Connection',
        'command' => 'string',
      ],
    ],
    'ftp_rawlist' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'ftp' => 'resource',
        'directory' => 'string',
        'recursive=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ftp' => 'FTP\\Connection',
        'directory' => 'string',
        'recursive=' => 'bool',
      ],
    ],
    'ftp_rename' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'from' => 'string',
        'to' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'ftp_rmdir' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'directory' => 'string',
      ],
    ],
    'ftp_set_option' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'option' => 'int',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'option' => 'int',
        'value' => 'mixed',
      ],
    ],
    'ftp_site' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'command' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'FTP\\Connection',
        'command' => 'string',
      ],
    ],
    'ftp_size' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'FTP\\Connection',
        'filename' => 'string',
      ],
    ],
    'ftp_ssl_connect' => [
      'old' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
      ],
      'new' => [
        0 => 'FTP\\Connection|false',
        'hostname' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
      ],
    ],
    'ftp_systype' => [
      'old' => [
        0 => 'false|string',
        'ftp' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ftp' => 'FTP\\Connection',
      ],
    ],
    'hash' => [
      'old' => [
        0 => 'non-empty-string',
        'algo' => 'string',
        'data' => 'string',
        'binary=' => 'bool',
      ],
      'new' => [
        0 => 'non-empty-string',
        'algo' => 'string',
        'data' => 'string',
        'binary=' => 'bool',
        'options=' => 'array{secret?: string, seed?: int}',
      ],
    ],
    'hash_file' => [
      'old' => [
        0 => 'false|non-empty-string',
        'algo' => 'string',
        'filename' => 'string',
        'binary=' => 'bool',
      ],
      'new' => [
        0 => 'false|non-empty-string',
        'algo' => 'string',
        'filename' => 'string',
        'binary=' => 'bool',
        'options=' => 'array{secret?: string, seed?: int}',
      ],
    ],
    'hash_init' => [
      'old' => [
        0 => 'HashContext',
        'algo' => 'string',
        'flags=' => 'int',
        'key=' => 'string',
      ],
      'new' => [
        0 => 'HashContext',
        'algo' => 'string',
        'flags=' => 'int',
        'key=' => 'string',
        'options=' => 'array{secret?: string, seed?: int}',
      ],
    ],
    'hash_pbkdf2' => [
      'old' => [
        0 => 'non-empty-string',
        'algo' => 'string',
        'password' => 'string',
        'salt' => 'string',
        'iterations' => 'int',
        'length=' => 'int',
        'binary=' => 'bool',
      ],
      'new' => [
        0 => 'non-empty-string',
        'algo' => 'string',
        'password' => 'string',
        'salt' => 'string',
        'iterations' => 'int',
        'length=' => 'int',
        'binary=' => 'bool',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'imagechar' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
    ],
    'imagecharup' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
    ],
    'imagefontheight' => [
      'old' => [
        0 => 'int',
        'font' => 'int',
      ],
      'new' => [
        0 => 'int',
        'font' => 'GdFont|int',
      ],
    ],
    'imagefontwidth' => [
      'old' => [
        0 => 'int',
        'font' => 'int',
      ],
      'new' => [
        0 => 'int',
        'font' => 'GdFont|int',
      ],
    ],
    'imageloadfont' => [
      'old' => [
        0 => 'false|int',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdFont|false',
        'filename' => 'string',
      ],
    ],
    'imagestring' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
    ],
    'imagestringup' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
    ],
    'imap_append' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'folder' => 'string',
        'message' => 'string',
        'options=' => 'null|string',
        'internal_date=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'folder' => 'string',
        'message' => 'string',
        'options=' => 'null|string',
        'internal_date=' => 'null|string',
      ],
    ],
    'imap_body' => [
      'old' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
    ],
    'imap_bodystruct' => [
      'old' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
        'message_num' => 'int',
        'section' => 'string',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
        'section' => 'string',
      ],
    ],
    'imap_check' => [
      'old' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'IMAP\\Connection',
      ],
    ],
    'imap_clearflag_full' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
    ],
    'imap_close' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'flags=' => 'int',
      ],
    ],
    'imap_create' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
      ],
    ],
    'imap_createmailbox' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
      ],
    ],
    'imap_delete' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_deletemailbox' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
      ],
    ],
    'imap_expunge' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
      ],
    ],
    'imap_fetch_overview' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'sequence' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'sequence' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchbody' => [
      'old' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'section' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
        'section' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchheader' => [
      'old' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchmime' => [
      'old' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'section' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
        'section' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchstructure' => [
      'old' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchtext' => [
      'old' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
    ],
    'imap_gc' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'flags' => 'int',
      ],
    ],
    'imap_get_quota' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'quota_root' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'quota_root' => 'string',
      ],
    ],
    'imap_get_quotaroot' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
      ],
    ],
    'imap_getacl' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
      ],
    ],
    'imap_getmailboxes' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_getsubscribed' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_headerinfo' => [
      'old' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
        'message_num' => 'int',
        'from_length=' => 'int',
        'subject_length=' => 'int',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
        'from_length=' => 'int',
        'subject_length=' => 'int',
      ],
    ],
    'imap_headers' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
      ],
    ],
    'imap_list' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_listmailbox' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_listscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
    ],
    'imap_listsubscribed' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_lsub' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_mail_copy' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'message_nums' => 'string',
        'mailbox' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'message_nums' => 'string',
        'mailbox' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_mail_move' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'message_nums' => 'string',
        'mailbox' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'message_nums' => 'string',
        'mailbox' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_mailboxmsginfo' => [
      'old' => [
        0 => 'stdClass',
        'imap' => 'resource',
      ],
      'new' => [
        0 => 'stdClass',
        'imap' => 'IMAP\\Connection',
      ],
    ],
    'imap_msgno' => [
      'old' => [
        0 => 'int',
        'imap' => 'resource',
        'message_uid' => 'int',
      ],
      'new' => [
        0 => 'int',
        'imap' => 'IMAP\\Connection',
        'message_uid' => 'int',
      ],
    ],
    'imap_num_msg' => [
      'old' => [
        0 => 'false|int',
        'imap' => 'resource',
      ],
      'new' => [
        0 => 'false|int',
        'imap' => 'IMAP\\Connection',
      ],
    ],
    'imap_num_recent' => [
      'old' => [
        0 => 'int',
        'imap' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'imap' => 'IMAP\\Connection',
      ],
    ],
    'imap_open' => [
      'old' => [
        0 => 'false|resource',
        'mailbox' => 'string',
        'user' => 'string',
        'password' => 'string',
        'flags=' => 'int',
        'retries=' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'IMAP\\Connection|false',
        'mailbox' => 'string',
        'user' => 'string',
        'password' => 'string',
        'flags=' => 'int',
        'retries=' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'imap_ping' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
      ],
    ],
    'imap_rename' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'from' => 'string',
        'to' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'imap_renamemailbox' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'from' => 'string',
        'to' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'imap_reopen' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
        'flags=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
        'flags=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'imap_savebody' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'file' => 'resource|string',
        'message_num' => 'int',
        'section=' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'file' => 'resource|string',
        'message_num' => 'int',
        'section=' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_scan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
    ],
    'imap_scanmailbox' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
    ],
    'imap_search' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'criteria' => 'string',
        'flags=' => 'int',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'criteria' => 'string',
        'flags=' => 'int',
        'charset=' => 'string',
      ],
    ],
    'imap_set_quota' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'quota_root' => 'string',
        'mailbox_size' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'quota_root' => 'string',
        'mailbox_size' => 'int',
      ],
    ],
    'imap_setacl' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
        'user_id' => 'string',
        'rights' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
        'user_id' => 'string',
        'rights' => 'string',
      ],
    ],
    'imap_setflag_full' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
    ],
    'imap_sort' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'criteria' => 'int',
        'reverse' => 'bool',
        'flags=' => 'int',
        'search_criteria=' => 'null|string',
        'charset=' => 'null|string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'criteria' => 'int',
        'reverse' => 'bool',
        'flags=' => 'int',
        'search_criteria=' => 'null|string',
        'charset=' => 'null|string',
      ],
    ],
    'imap_status' => [
      'old' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
        'mailbox' => 'string',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
        'flags' => 'int',
      ],
    ],
    'imap_subscribe' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
      ],
    ],
    'imap_thread' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'IMAP\\Connection',
        'flags=' => 'int',
      ],
    ],
    'imap_uid' => [
      'old' => [
        0 => 'false|int',
        'imap' => 'resource',
        'message_num' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'imap' => 'IMAP\\Connection',
        'message_num' => 'int',
      ],
    ],
    'imap_undelete' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_unsubscribe' => [
      'old' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'mailbox' => 'string',
      ],
    ],
    'infiniteiterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'ini_alter' => [
      'old' => [
        0 => 'false|string',
        'option' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'option' => 'string',
        'value' => 'null|scalar',
      ],
    ],
    'ini_set' => [
      'old' => [
        0 => 'false|string',
        'option' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'option' => 'string',
        'value' => 'null|scalar',
      ],
    ],
    'intlbreakiterator::createcharacterinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlbreakiterator::createlineinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlbreakiterator::createsentenceinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlbreakiterator::createtitleinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlbreakiterator::createwordinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlcodepointbreakiterator::createcharacterinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlcodepointbreakiterator::createlineinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlcodepointbreakiterator::createsentenceinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlcodepointbreakiterator::createtitleinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlcodepointbreakiterator::createwordinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intldateformatter::__construct' => [
      'old' => [
        0 => 'void',
        'locale' => 'null|string',
        'dateType' => 'int',
        'timeType' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
      'new' => [
        0 => 'void',
        'locale' => 'null|string',
        'dateType=' => 'int',
        'timeType=' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
    ],
    'intldateformatter::create' => [
      'old' => [
        0 => 'IntlDateFormatter|null',
        'locale' => 'null|string',
        'dateType' => 'int',
        'timeType' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlDateFormatter|null',
        'locale' => 'null|string',
        'dateType=' => 'int',
        'timeType=' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
    ],
    'intlgregoriancalendar::createinstance' => [
      'old' => [
        0 => 'IntlGregorianCalendar|null',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlCalendar|null',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'locale=' => 'null|string',
      ],
    ],
    'intlrulebasedbreakiterator::createcharacterinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlrulebasedbreakiterator::createlineinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlrulebasedbreakiterator::createsentenceinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlrulebasedbreakiterator::createtitleinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'intlrulebasedbreakiterator::createwordinstance' => [
      'old' => [
        0 => 'IntlRuleBasedBreakIterator|null',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlBreakIterator|null',
        'locale=' => 'null|string',
      ],
    ],
    'iteratoriterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'key' => [
      'old' => [
        0 => 'int|null|string',
        'array' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'int|null|string',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_add' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_add_ext' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|false',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_bind' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn=' => 'null|string',
        'password=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn=' => 'null|string',
        'password=' => 'null|string',
      ],
    ],
    'ldap_bind_ext' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn=' => 'null|string',
        'password=' => 'null|string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|false',
        'ldap' => 'LDAP\\Connection',
        'dn=' => 'null|string',
        'password=' => 'null|string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_close' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
      ],
    ],
    'ldap_compare' => [
      'old' => [
        0 => 'bool|int',
        'ldap' => 'resource',
        'dn' => 'string',
        'attribute' => 'string',
        'value' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool|int',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'attribute' => 'string',
        'value' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_connect' => [
      'old' => [
        0 => 'false|resource',
        'uri=' => 'null|string',
        'port=' => 'int',
      ],
      'new' => [
        0 => 'LDAP\\Connection|false',
        'uri=' => 'null|string',
        'port=' => 'int',
      ],
    ],
    'ldap_count_entries' => [
      'old' => [
        0 => 'int',
        'ldap' => 'resource',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'ldap' => 'LDAP\\Connection',
        'result' => 'LDAP\\Result',
      ],
    ],
    'ldap_delete' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_delete_ext' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|false',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_errno' => [
      'old' => [
        0 => 'int',
        'ldap' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'ldap' => 'LDAP\\Connection',
      ],
    ],
    'ldap_error' => [
      'old' => [
        0 => 'string',
        'ldap' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'ldap' => 'LDAP\\Connection',
      ],
    ],
    'ldap_exop' => [
      'old' => [
        0 => 'bool|resource',
        'ldap' => 'resource',
        'request_oid' => 'string',
        'request_data=' => 'null|string',
        'controls=' => 'array<array-key, mixed>|null',
        '&w response_data=' => 'string',
        '&w response_oid=' => 'string',
      ],
      'new' => [
        0 => 'LDAP\\Result|bool',
        'ldap' => 'LDAP\\Connection',
        'request_oid' => 'string',
        'request_data=' => 'null|string',
        'controls=' => 'array<array-key, mixed>|null',
        '&w response_data=' => 'string',
        '&w response_oid=' => 'string',
      ],
    ],
    'ldap_exop_passwd' => [
      'old' => [
        0 => 'bool|string',
        'ldap' => 'resource',
        'user=' => 'string',
        'old_password=' => 'string',
        'new_password=' => 'string',
        '&w controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool|string',
        'ldap' => 'LDAP\\Connection',
        'user=' => 'string',
        'old_password=' => 'string',
        'new_password=' => 'string',
        '&w controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_exop_refresh' => [
      'old' => [
        0 => 'false|int',
        'ldap' => 'resource',
        'dn' => 'string',
        'ttl' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'ttl' => 'int',
      ],
    ],
    'ldap_exop_whoami' => [
      'old' => [
        0 => 'false|string',
        'ldap' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ldap' => 'LDAP\\Connection',
      ],
    ],
    'ldap_first_attribute' => [
      'old' => [
        0 => 'false|string',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
      ],
    ],
    'ldap_first_entry' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'LDAP\\ResultEntry|false',
        'ldap' => 'LDAP\\Connection',
        'result' => 'LDAP\\Result',
      ],
    ],
    'ldap_first_reference' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'LDAP\\ResultEntry|false',
        'ldap' => 'LDAP\\Connection',
        'result' => 'LDAP\\Result',
      ],
    ],
    'ldap_free_result' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'result' => 'LDAP\\Result',
      ],
    ],
    'ldap_get_attributes' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
      ],
    ],
    'ldap_get_dn' => [
      'old' => [
        0 => 'false|string',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
      ],
    ],
    'ldap_get_entries' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'resource',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'LDAP\\Connection',
        'result' => 'LDAP\\Result',
      ],
    ],
    'ldap_get_option' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'option' => 'int',
        '&w value=' => 'array<array-key, mixed>|int|string',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'option' => 'int',
        '&w value=' => 'array<array-key, mixed>|int|string',
      ],
    ],
    'ldap_get_values' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'resource',
        'entry' => 'resource',
        'attribute' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
        'attribute' => 'string',
      ],
    ],
    'ldap_get_values_len' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'resource',
        'entry' => 'resource',
        'attribute' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
        'attribute' => 'string',
      ],
    ],
    'ldap_list' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'array<array-key, mixed>|resource',
        'base' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attributes_only=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|array<array-key, LDAP\\Result>|false',
        'ldap' => 'LDAP\\Connection|array<array-key, LDAP\\Connection>',
        'base' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attributes_only=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_add' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_add_ext' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|false',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_del' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_del_ext' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|false',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_replace' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_replace_ext' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|false',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_modify' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_modify_batch' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'modifications_info' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'modifications_info' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_next_attribute' => [
      'old' => [
        0 => 'false|string',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
      ],
    ],
    'ldap_next_entry' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
      'new' => [
        0 => 'LDAP\\ResultEntry|false',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
      ],
    ],
    'ldap_next_reference' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
      'new' => [
        0 => 'LDAP\\ResultEntry|false',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
      ],
    ],
    'ldap_parse_exop' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'result' => 'resource',
        '&w response_data=' => 'string',
        '&w response_oid=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'result' => 'LDAP\\Result',
        '&w response_data=' => 'string',
        '&w response_oid=' => 'string',
      ],
    ],
    'ldap_parse_reference' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'entry' => 'resource',
        '&w referrals' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'entry' => 'LDAP\\ResultEntry',
        '&w referrals' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_parse_result' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'result' => 'resource',
        '&w error_code' => 'int',
        '&w matched_dn=' => 'string',
        '&w error_message=' => 'string',
        '&w referrals=' => 'array<array-key, mixed>',
        '&w controls=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'result' => 'LDAP\\Result',
        '&w error_code' => 'int',
        '&w matched_dn=' => 'string',
        '&w error_message=' => 'string',
        '&w referrals=' => 'array<array-key, mixed>',
        '&w controls=' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_read' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'array<array-key, mixed>|resource',
        'base' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attributes_only=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|array<array-key, LDAP\\Result>|false',
        'ldap' => 'LDAP\\Connection|array<array-key, LDAP\\Connection>',
        'base' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attributes_only=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_rename' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'new_rdn' => 'string',
        'new_parent' => 'string',
        'delete_old_rdn' => 'bool',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'new_rdn' => 'string',
        'new_parent' => 'string',
        'delete_old_rdn' => 'bool',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_rename_ext' => [
      'old' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'new_rdn' => 'string',
        'new_parent' => 'string',
        'delete_old_rdn' => 'bool',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|false',
        'ldap' => 'LDAP\\Connection',
        'dn' => 'string',
        'new_rdn' => 'string',
        'new_parent' => 'string',
        'delete_old_rdn' => 'bool',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_sasl_bind' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn=' => 'null|string',
        'password=' => 'null|string',
        'mech=' => 'null|string',
        'realm=' => 'null|string',
        'authc_id=' => 'null|string',
        'authz_id=' => 'null|string',
        'props=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'dn=' => 'null|string',
        'password=' => 'null|string',
        'mech=' => 'null|string',
        'realm=' => 'null|string',
        'authc_id=' => 'null|string',
        'authz_id=' => 'null|string',
        'props=' => 'null|string',
      ],
    ],
    'ldap_search' => [
      'old' => [
        0 => 'array<array-key, resource>|false|resource',
        'ldap' => 'array<array-key, resource>|resource',
        'base' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attributes_only=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'controls=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'LDAP\\Result|array<array-key, LDAP\\Result>|false',
        'ldap' => 'LDAP\\Connection|array<array-key, LDAP\\Connection>',
        'base' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attributes_only=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_set_option' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'null|resource',
        'option' => 'int',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection|null',
        'option' => 'int',
        'value' => 'mixed',
      ],
    ],
    'ldap_set_rebind_proc' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
        'callback' => 'callable[impure]|null',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'callback' => 'callable[impure]|null',
      ],
    ],
    'ldap_start_tls' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
      ],
    ],
    'ldap_unbind' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
      ],
    ],
    'limititerator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'locale::getallvariants' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'locale' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'locale' => 'string',
      ],
    ],
    'locale::getkeywords' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'locale' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|null',
        'locale' => 'string',
      ],
    ],
    'locale::getprimarylanguage' => [
      'old' => [
        0 => 'string',
        'locale' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'locale' => 'string',
      ],
    ],
    'locale::getregion' => [
      'old' => [
        0 => 'string',
        'locale' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'locale' => 'string',
      ],
    ],
    'locale::getscript' => [
      'old' => [
        0 => 'string',
        'locale' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'locale' => 'string',
      ],
    ],
    'locale::parselocale' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'locale' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'locale' => 'string',
      ],
    ],
    'messageformatter::create' => [
      'old' => [
        0 => 'MessageFormatter',
        'locale' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'MessageFormatter|null',
        'locale' => 'string',
        'pattern' => 'string',
      ],
    ],
    'mongodb\\driver\\cursor::getid' => [
      'old' => [
        0 => 'MongoDB\\BSON\\Int64',
        'asInt64=' => 'bool',
      ],
      'new' => [
        0 => 'MongoDB\\BSON\\Int64',
      ],
    ],
    'mongodb\\driver\\cursorinterface::getid' => [
      'old' => [
        0 => 'MongoDB\\Driver\\CursorId',
      ],
      'new' => [
        0 => 'MongoDB\\BSON\\Int64',
      ],
    ],
    'mongodb\\driver\\manager::executecommand' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\manager::executequery' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'namespace' => 'string',
        'query' => 'MongoDB\\Driver\\Query',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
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
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\manager::executereadwritecommand' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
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
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\server::executecommand' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\server::executequery' => [
      'old' => [
        0 => 'MongoDB\\Driver\\Cursor',
        'namespace' => 'string',
        'query' => 'MongoDB\\Driver\\Query',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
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
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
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
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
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
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'MongoDB\\Driver\\CursorInterface',
        'db' => 'string',
        'command' => 'MongoDB\\Driver\\Command',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mongodb\\driver\\writeresult::getdeletedcount' => [
      'old' => [
        0 => 'int|null',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'mongodb\\driver\\writeresult::getinsertedcount' => [
      'old' => [
        0 => 'int|null',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'mongodb\\driver\\writeresult::getmatchedcount' => [
      'old' => [
        0 => 'int|null',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'mongodb\\driver\\writeresult::getmodifiedcount' => [
      'old' => [
        0 => 'int|null',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'mongodb\\driver\\writeresult::getupsertedcount' => [
      'old' => [
        0 => 'int|null',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'multipleiterator::current' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
      ],
    ],
    'mysqli::connect' => [
      'old' => [
        0 => 'false|null',
        'hostname=' => 'null|string',
        'username=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'hostname=' => 'null|string',
        'username=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
      ],
    ],
    'mysqli::get_charset' => [
      'old' => [
        0 => 'object',
      ],
      'new' => [
        0 => 'null|object',
      ],
    ],
    'mysqli_execute' => [
      'old' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
        'params=' => 'list<mixed>|null',
      ],
    ],
    'mysqli_fetch_field' => [
      'old' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'result' => 'mysqli_result',
      ],
      'new' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:0, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'result' => 'mysqli_result',
      ],
    ],
    'mysqli_fetch_field_direct' => [
      'old' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'result' => 'mysqli_result',
        'index' => 'int',
      ],
      'new' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:0, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'result' => 'mysqli_result',
        'index' => 'int',
      ],
    ],
    'mysqli_fetch_fields' => [
      'old' => [
        0 => 'list<object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}>',
        'result' => 'mysqli_result',
      ],
      'new' => [
        0 => 'list<object{name:string, orgname:string, table:string, orgtable:string, max_length:0, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}>',
        'result' => 'mysqli_result',
      ],
    ],
    'mysqli_result::fetch_field' => [
      'old' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
      ],
      'new' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:0, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
      ],
    ],
    'mysqli_result::fetch_field_direct' => [
      'old' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'index' => 'int',
      ],
      'new' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:0, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'index' => 'int',
      ],
    ],
    'mysqli_result::fetch_fields' => [
      'old' => [
        0 => 'list<object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}>',
      ],
      'new' => [
        0 => 'list<object{name:string, orgname:string, table:string, orgtable:string, max_length:0, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}>',
      ],
    ],
    'mysqli_stmt::execute' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'params=' => 'list<mixed>|null',
      ],
    ],
    'mysqli_stmt::get_warnings' => [
      'old' => [
        0 => 'object',
      ],
      'new' => [
        0 => 'false|mysqli_warning',
      ],
    ],
    'mysqli_stmt_execute' => [
      'old' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
        'params=' => 'list<mixed>|null',
      ],
    ],
    'next' => [
      'old' => [
        0 => 'mixed',
        '&r array' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'mixed',
        '&r array' => 'array<array-key, mixed>',
      ],
    ],
    'norewinditerator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'ocicollection::getelem' => [
      'old' => [
        0 => 'mixed',
        'index' => 'int',
      ],
      'new' => [
        0 => 'false|float|null|string',
        'index' => 'int',
      ],
    ],
    'odbc_data_source' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'odbc' => 'resource',
        'fetch_type' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|null',
        'odbc' => 'resource',
        'fetch_type' => 'int',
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
        'tag=' => 'string',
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
        'aad=' => 'string',
      ],
    ],
    'outeriterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'pg_affected_rows' => [
      'old' => [
        0 => 'int',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'result' => 'PgSql\\Result',
      ],
    ],
    'pg_cancel_query' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_client_encoding' => [
      'old' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_close' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_connect' => [
      'old' => [
        0 => 'false|resource',
        'connection_string' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'PgSql\\Connection|false',
        'connection_string' => 'string',
        'flags=' => 'int',
      ],
    ],
    'pg_connect_poll' => [
      'old' => [
        0 => 'int',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_connection_busy' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_connection_reset' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_connection_status' => [
      'old' => [
        0 => 'int',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_consume_input' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_convert' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'resource',
        'table_name' => 'string',
        'values' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'values' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'pg_copy_from' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
        'table_name' => 'string',
        'rows' => 'array<array-key, mixed>',
        'separator=' => 'string',
        'null_as=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'rows' => 'array<array-key, mixed>',
        'separator=' => 'string',
        'null_as=' => 'string',
      ],
    ],
    'pg_copy_to' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'resource',
        'table_name' => 'string',
        'separator=' => 'string',
        'null_as=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'separator=' => 'string',
        'null_as=' => 'string',
      ],
    ],
    'pg_dbname' => [
      'old' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_delete' => [
      'old' => [
        0 => 'bool|string',
        'connection' => 'resource',
        'table_name' => 'string',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool|string',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'pg_end_copy' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_escape_bytea' => [
      'old' => [
        0 => 'string',
        'connection' => 'resource',
        'string=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'connection' => 'PgSql\\Connection',
        'string=' => 'string',
      ],
    ],
    'pg_escape_identifier' => [
      'old' => [
        0 => 'false|string',
        'connection' => 'resource',
        'string=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'connection' => 'PgSql\\Connection',
        'string=' => 'string',
      ],
    ],
    'pg_escape_literal' => [
      'old' => [
        0 => 'false|string',
        'connection' => 'resource',
        'string=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'connection' => 'PgSql\\Connection',
        'string=' => 'string',
      ],
    ],
    'pg_escape_string' => [
      'old' => [
        0 => 'string',
        'connection' => 'resource',
        'string=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'connection' => 'PgSql\\Connection',
        'string=' => 'string',
      ],
    ],
    'pg_exec' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'query' => 'string',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'PgSql\\Connection',
        'query' => 'string',
      ],
    ],
    'pg_exec\'1' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'string',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'string',
      ],
    ],
    'pg_execute' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'statement_name' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'PgSql\\Connection',
        'statement_name' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
    ],
    'pg_execute\'1' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'string',
        'statement_name' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'string',
        'statement_name' => 'array<array-key, mixed>',
      ],
    ],
    'pg_fetch_all' => [
      'old' => [
        0 => 'array<array-key, array<array-key, mixed>>',
        'result' => 'resource',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, array<array-key, mixed>>',
        'result' => 'PgSql\\Result',
        'mode=' => 'int',
      ],
    ],
    'pg_fetch_all_columns' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'result' => 'resource',
        'field=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'result' => 'PgSql\\Result',
        'field=' => 'int',
      ],
    ],
    'pg_fetch_array' => [
      'old' => [
        0 => 'array<array-key, null|string>|false',
        'result' => 'resource',
        'row=' => 'int|null',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, null|string>|false',
        'result' => 'PgSql\\Result',
        'row=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'pg_fetch_assoc' => [
      'old' => [
        0 => 'array<string, mixed>|false',
        'result' => 'resource',
        'row=' => 'int|null',
      ],
      'new' => [
        0 => 'array<string, mixed>|false',
        'result' => 'PgSql\\Result',
        'row=' => 'int|null',
      ],
    ],
    'pg_fetch_object' => [
      'old' => [
        0 => 'false|object',
        'result' => 'resource',
        'row=' => 'int|null',
        'class=' => 'string',
        'constructor_args=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|object',
        'result' => 'PgSql\\Result',
        'row=' => 'int|null',
        'class=' => 'string',
        'constructor_args=' => 'array<array-key, mixed>',
      ],
    ],
    'pg_fetch_result' => [
      'old' => [
        0 => 'false|null|string',
        'result' => 'resource',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
      'new' => [
        0 => 'false|null|string',
        'result' => 'PgSql\\Result',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_fetch_result\'1' => [
      'old' => [
        0 => 'false|null|string',
        'result' => 'resource',
        'row' => 'int|null',
        'field' => 'int|string',
      ],
      'new' => [
        0 => 'false|null|string',
        'result' => 'PgSql\\Result',
        'row' => 'int|null',
        'field' => 'int|string',
      ],
    ],
    'pg_fetch_row' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'result' => 'resource',
        'row=' => 'int|null',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'result' => 'PgSql\\Result',
        'row=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'pg_field_is_null' => [
      'old' => [
        0 => 'false|int',
        'result' => 'resource',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_field_is_null\'1' => [
      'old' => [
        0 => 'false|int',
        'result' => 'resource',
        'row' => 'int',
        'field' => 'int|string',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int',
        'field' => 'int|string',
      ],
    ],
    'pg_field_name' => [
      'old' => [
        0 => 'string',
        'result' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'string',
        'result' => 'PgSql\\Result',
        'field' => 'int',
      ],
    ],
    'pg_field_num' => [
      'old' => [
        0 => 'int',
        'result' => 'resource',
        'field' => 'string',
      ],
      'new' => [
        0 => 'int',
        'result' => 'PgSql\\Result',
        'field' => 'string',
      ],
    ],
    'pg_field_prtlen' => [
      'old' => [
        0 => 'false|int',
        'result' => 'resource',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_field_prtlen\'1' => [
      'old' => [
        0 => 'false|int',
        'result' => 'resource',
        'row' => 'int',
        'field' => 'int|string',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int',
        'field' => 'int|string',
      ],
    ],
    'pg_field_size' => [
      'old' => [
        0 => 'int',
        'result' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'int',
        'result' => 'PgSql\\Result',
        'field' => 'int',
      ],
    ],
    'pg_field_table' => [
      'old' => [
        0 => 'false|int|string',
        'result' => 'resource',
        'field' => 'int',
        'oid_only=' => 'bool',
      ],
      'new' => [
        0 => 'false|int|string',
        'result' => 'PgSql\\Result',
        'field' => 'int',
        'oid_only=' => 'bool',
      ],
    ],
    'pg_field_type' => [
      'old' => [
        0 => 'string',
        'result' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'string',
        'result' => 'PgSql\\Result',
        'field' => 'int',
      ],
    ],
    'pg_field_type_oid' => [
      'old' => [
        0 => 'int|string',
        'result' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'result' => 'PgSql\\Result',
        'field' => 'int',
      ],
    ],
    'pg_flush' => [
      'old' => [
        0 => 'bool|int',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'bool|int',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_free_result' => [
      'old' => [
        0 => 'bool',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'result' => 'PgSql\\Result',
      ],
    ],
    'pg_get_notify' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'resource',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'PgSql\\Connection',
        'mode=' => 'int',
      ],
    ],
    'pg_get_pid' => [
      'old' => [
        0 => 'int',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_get_result' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_host' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_insert' => [
      'old' => [
        0 => 'false|resource|string',
        'connection' => 'resource',
        'table_name' => 'string',
        'values' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'PgSql\\Result|false|string',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'values' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'pg_last_error' => [
      'old' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_last_notice' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool|string',
        'connection' => 'resource',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool|string',
        'connection' => 'PgSql\\Connection',
        'mode=' => 'int',
      ],
    ],
    'pg_last_oid' => [
      'old' => [
        0 => 'false|int|string',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'false|int|string',
        'result' => 'PgSql\\Result',
      ],
    ],
    'pg_lo_close' => [
      'old' => [
        0 => 'bool',
        'lob' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'PgSql\\Lob',
      ],
    ],
    'pg_lo_create' => [
      'old' => [
        0 => 'false|int|string',
        'connection=' => 'resource',
        'oid=' => 'int|string',
      ],
      'new' => [
        0 => 'false|int|string',
        'connection=' => 'PgSql\\Connection',
        'oid=' => 'int|string',
      ],
    ],
    'pg_lo_export' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
        'oid=' => 'int|string',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'PgSql\\Connection',
        'oid=' => 'int|string',
        'filename=' => 'string',
      ],
    ],
    'pg_lo_import' => [
      'old' => [
        0 => 'false|int|string',
        'connection' => 'resource',
        'filename=' => 'string',
        'oid=' => 'int|string',
      ],
      'new' => [
        0 => 'false|int|string',
        'connection' => 'PgSql\\Connection',
        'filename=' => 'string',
        'oid=' => 'int|string',
      ],
    ],
    'pg_lo_open' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'oid=' => 'int|string',
        'mode=' => 'string',
      ],
      'new' => [
        0 => 'PgSql\\Lob|false',
        'connection' => 'PgSql\\Connection',
        'oid=' => 'int|string',
        'mode=' => 'string',
      ],
    ],
    'pg_lo_open\'1' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'int|string',
        'oid' => 'string',
      ],
      'new' => [
        0 => 'PgSql\\Lob|false',
        'connection' => 'int|string',
        'oid' => 'string',
      ],
    ],
    'pg_lo_read' => [
      'old' => [
        0 => 'false|string',
        'lob' => 'resource',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'lob' => 'PgSql\\Lob',
        'length=' => 'int',
      ],
    ],
    'pg_lo_read_all' => [
      'old' => [
        0 => 'int',
        'lob' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'lob' => 'PgSql\\Lob',
      ],
    ],
    'pg_lo_seek' => [
      'old' => [
        0 => 'bool',
        'lob' => 'resource',
        'offset' => 'int',
        'whence=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'PgSql\\Lob',
        'offset' => 'int',
        'whence=' => 'int',
      ],
    ],
    'pg_lo_tell' => [
      'old' => [
        0 => 'int',
        'lob' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'lob' => 'PgSql\\Lob',
      ],
    ],
    'pg_lo_truncate' => [
      'old' => [
        0 => 'bool',
        'lob' => 'resource',
        'size' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'PgSql\\Lob',
        'size' => 'int',
      ],
    ],
    'pg_lo_unlink' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
        'oid=' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'PgSql\\Connection',
        'oid=' => 'int|string',
      ],
    ],
    'pg_lo_write' => [
      'old' => [
        0 => 'false|int',
        'lob' => 'resource',
        'data' => 'string',
        'length=' => 'int|null',
      ],
      'new' => [
        0 => 'false|int',
        'lob' => 'PgSql\\Lob',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'pg_meta_data' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'resource',
        'table_name' => 'string',
        'extended=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'extended=' => 'bool',
      ],
    ],
    'pg_num_fields' => [
      'old' => [
        0 => 'int',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'result' => 'PgSql\\Result',
      ],
    ],
    'pg_num_rows' => [
      'old' => [
        0 => 'int',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'result' => 'PgSql\\Result',
      ],
    ],
    'pg_options' => [
      'old' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_parameter_status' => [
      'old' => [
        0 => 'false|string',
        'connection' => 'resource',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'connection' => 'PgSql\\Connection',
        'name=' => 'string',
      ],
    ],
    'pg_pconnect' => [
      'old' => [
        0 => 'false|resource',
        'connection_string' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'PgSql\\Connection|false',
        'connection_string' => 'string',
        'flags=' => 'int',
      ],
    ],
    'pg_ping' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_port' => [
      'old' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_prepare' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'statement_name' => 'string',
        'query' => 'string',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'PgSql\\Connection',
        'statement_name' => 'string',
        'query' => 'string',
      ],
    ],
    'pg_prepare\'1' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'string',
        'statement_name' => 'string',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'string',
        'statement_name' => 'string',
      ],
    ],
    'pg_put_line' => [
      'old' => [
        0 => 'bool',
        'connection' => 'resource',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'PgSql\\Connection',
        'query' => 'string',
      ],
    ],
    'pg_query' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'query' => 'string',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'PgSql\\Connection',
        'query' => 'string',
      ],
    ],
    'pg_query\'1' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'string',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'string',
      ],
    ],
    'pg_query_params' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'query' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'PgSql\\Connection',
        'query' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
    ],
    'pg_query_params\'1' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'string',
        'query' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'PgSql\\Result|false',
        'connection' => 'string',
        'query' => 'array<array-key, mixed>',
      ],
    ],
    'pg_result_error' => [
      'old' => [
        0 => 'false|string',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'result' => 'PgSql\\Result',
      ],
    ],
    'pg_result_error_field' => [
      'old' => [
        0 => 'false|null|string',
        'result' => 'resource',
        'field_code' => 'int',
      ],
      'new' => [
        0 => 'false|null|string',
        'result' => 'PgSql\\Result',
        'field_code' => 'int',
      ],
    ],
    'pg_result_seek' => [
      'old' => [
        0 => 'bool',
        'result' => 'resource',
        'row' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'result' => 'PgSql\\Result',
        'row' => 'int',
      ],
    ],
    'pg_result_status' => [
      'old' => [
        0 => 'int|string',
        'result' => 'resource',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'result' => 'PgSql\\Result',
        'mode=' => 'int',
      ],
    ],
    'pg_select' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|string',
        'connection' => 'resource',
        'table_name' => 'string',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|string',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'mode=' => 'int',
      ],
    ],
    'pg_send_execute' => [
      'old' => [
        0 => 'bool|int',
        'connection' => 'resource',
        'statement_name' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool|int',
        'connection' => 'PgSql\\Connection',
        'statement_name' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
    ],
    'pg_send_prepare' => [
      'old' => [
        0 => 'bool|int',
        'connection' => 'resource',
        'statement_name' => 'string',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool|int',
        'connection' => 'PgSql\\Connection',
        'statement_name' => 'string',
        'query' => 'string',
      ],
    ],
    'pg_send_query' => [
      'old' => [
        0 => 'bool|int',
        'connection' => 'resource',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool|int',
        'connection' => 'PgSql\\Connection',
        'query' => 'string',
      ],
    ],
    'pg_send_query_params' => [
      'old' => [
        0 => 'bool|int',
        'connection' => 'resource',
        'query' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool|int',
        'connection' => 'PgSql\\Connection',
        'query' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
    ],
    'pg_set_client_encoding' => [
      'old' => [
        0 => 'int',
        'connection' => 'resource',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'connection' => 'PgSql\\Connection',
        'encoding=' => 'string',
      ],
    ],
    'pg_set_error_verbosity' => [
      'old' => [
        0 => 'false|int',
        'connection' => 'resource',
        'verbosity=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'connection' => 'PgSql\\Connection',
        'verbosity=' => 'int',
      ],
    ],
    'pg_socket' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_trace' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'mode=' => 'string',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'mode=' => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_transaction_status' => [
      'old' => [
        0 => 'int',
        'connection' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'connection' => 'PgSql\\Connection',
      ],
    ],
    'pg_tty' => [
      'old' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_untrace' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_update' => [
      'old' => [
        0 => 'bool|string',
        'connection' => 'resource',
        'table_name' => 'string',
        'values' => 'array<array-key, mixed>',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool|string',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'values' => 'array<array-key, mixed>',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'pg_version' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'connection=' => 'null|resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'phar::buildfromdirectory' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'directory' => 'string',
        'pattern=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'directory' => 'string',
        'pattern=' => 'string',
      ],
    ],
    'phar::buildfromiterator' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'iterator' => 'Traversable',
        'baseDirectory=' => 'null|string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'iterator' => 'Traversable',
        'baseDirectory=' => 'null|string',
      ],
    ],
    'phardata::buildfromdirectory' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'directory' => 'string',
        'pattern=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'directory' => 'string',
        'pattern=' => 'string',
      ],
    ],
    'phardata::buildfromiterator' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'iterator' => 'Traversable',
        'baseDirectory=' => 'null|string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'iterator' => 'Traversable',
        'baseDirectory=' => 'null|string',
      ],
    ],
    'prev' => [
      'old' => [
        0 => 'mixed',
        '&r array' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'mixed',
        '&r array' => 'array<array-key, mixed>',
      ],
    ],
    'pspell_add_to_personal' => [
      'old' => [
        0 => 'bool',
        'dictionary' => 'int',
        'word' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'PSpell\\Dictionary',
        'word' => 'string',
      ],
    ],
    'pspell_add_to_session' => [
      'old' => [
        0 => 'bool',
        'dictionary' => 'int',
        'word' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'PSpell\\Dictionary',
        'word' => 'string',
      ],
    ],
    'pspell_check' => [
      'old' => [
        0 => 'bool',
        'dictionary' => 'int',
        'word' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'PSpell\\Dictionary',
        'word' => 'string',
      ],
    ],
    'pspell_clear_session' => [
      'old' => [
        0 => 'bool',
        'dictionary' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'PSpell\\Dictionary',
      ],
    ],
    'pspell_config_create' => [
      'old' => [
        0 => 'int',
        'language' => 'string',
        'spelling=' => 'string',
        'jargon=' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'PSpell\\Config',
        'language' => 'string',
        'spelling=' => 'string',
        'jargon=' => 'string',
        'encoding=' => 'string',
      ],
    ],
    'pspell_config_data_dir' => [
      'old' => [
        0 => 'bool',
        'config' => 'int',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'PSpell\\Config',
        'directory' => 'string',
      ],
    ],
    'pspell_config_dict_dir' => [
      'old' => [
        0 => 'bool',
        'config' => 'int',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'PSpell\\Config',
        'directory' => 'string',
      ],
    ],
    'pspell_config_ignore' => [
      'old' => [
        0 => 'bool',
        'config' => 'int',
        'min_length' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'PSpell\\Config',
        'min_length' => 'int',
      ],
    ],
    'pspell_config_mode' => [
      'old' => [
        0 => 'bool',
        'config' => 'int',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'PSpell\\Config',
        'mode' => 'int',
      ],
    ],
    'pspell_config_personal' => [
      'old' => [
        0 => 'bool',
        'config' => 'int',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'PSpell\\Config',
        'filename' => 'string',
      ],
    ],
    'pspell_config_repl' => [
      'old' => [
        0 => 'bool',
        'config' => 'int',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'PSpell\\Config',
        'filename' => 'string',
      ],
    ],
    'pspell_config_runtogether' => [
      'old' => [
        0 => 'bool',
        'config' => 'int',
        'allow' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'PSpell\\Config',
        'allow' => 'bool',
      ],
    ],
    'pspell_config_save_repl' => [
      'old' => [
        0 => 'bool',
        'config' => 'int',
        'save' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'PSpell\\Config',
        'save' => 'bool',
      ],
    ],
    'pspell_new' => [
      'old' => [
        0 => 'false|int',
        'language' => 'string',
        'spelling=' => 'string',
        'jargon=' => 'string',
        'encoding=' => 'string',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'PSpell\\Dictionary|false',
        'language' => 'string',
        'spelling=' => 'string',
        'jargon=' => 'string',
        'encoding=' => 'string',
        'mode=' => 'int',
      ],
    ],
    'pspell_new_config' => [
      'old' => [
        0 => 'false|int',
        'config' => 'int',
      ],
      'new' => [
        0 => 'PSpell\\Dictionary|false',
        'config' => 'PSpell\\Config',
      ],
    ],
    'pspell_new_personal' => [
      'old' => [
        0 => 'false|int',
        'filename' => 'string',
        'language' => 'string',
        'spelling=' => 'string',
        'jargon=' => 'string',
        'encoding=' => 'string',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'PSpell\\Dictionary|false',
        'filename' => 'string',
        'language' => 'string',
        'spelling=' => 'string',
        'jargon=' => 'string',
        'encoding=' => 'string',
        'mode=' => 'int',
      ],
    ],
    'pspell_save_wordlist' => [
      'old' => [
        0 => 'bool',
        'dictionary' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'PSpell\\Dictionary',
      ],
    ],
    'pspell_store_replacement' => [
      'old' => [
        0 => 'bool',
        'dictionary' => 'int',
        'misspelled' => 'string',
        'correct' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'PSpell\\Dictionary',
        'misspelled' => 'string',
        'correct' => 'string',
      ],
    ],
    'pspell_suggest' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'dictionary' => 'int',
        'word' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'dictionary' => 'PSpell\\Dictionary',
        'word' => 'string',
      ],
    ],
    'recursivecachingiterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'recursivecallbackfilteriterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'recursivefilteriterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'recursiveregexiterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'reflectionclass::getstaticproperties' => [
      'old' => [
        0 => 'array<string, ReflectionProperty>',
      ],
      'new' => [
        0 => 'array<string, ReflectionProperty>|null',
      ],
    ],
    'reflectionclass::newinstanceargs' => [
      'old' => [
        0 => 'object',
        'args=' => 'array<int<0, max>|string, mixed>',
      ],
      'new' => [
        0 => 'null|object',
        'args=' => 'array<int<0, max>|string, mixed>',
      ],
    ],
    'reflectionfunction::getclosurescopeclass' => [
      'old' => [
        0 => 'ReflectionClass',
      ],
      'new' => [
        0 => 'ReflectionClass|null',
      ],
    ],
    'reflectionfunction::getclosurethis' => [
      'old' => [
        0 => 'object',
      ],
      'new' => [
        0 => 'null|object',
      ],
    ],
    'reflectionmethod::getclosurescopeclass' => [
      'old' => [
        0 => 'ReflectionClass',
      ],
      'new' => [
        0 => 'ReflectionClass|null',
      ],
    ],
    'reflectionmethod::getclosurethis' => [
      'old' => [
        0 => 'object',
      ],
      'new' => [
        0 => 'null|object',
      ],
    ],
    'reflectionobject::getstaticproperties' => [
      'old' => [
        0 => 'array<array-key, ReflectionProperty>',
      ],
      'new' => [
        0 => 'array<array-key, ReflectionProperty>|null',
      ],
    ],
    'reflectionobject::newinstanceargs' => [
      'old' => [
        0 => 'object',
        'args=' => 'array<int<0, max>|string, mixed>',
      ],
      'new' => [
        0 => 'null|object',
        'args=' => 'array<int<0, max>|string, mixed>',
      ],
    ],
    'regexiterator::getinneriterator' => [
      'old' => [
        0 => 'Iterator',
      ],
      'new' => [
        0 => 'Iterator|null',
      ],
    ],
    'reset' => [
      'old' => [
        0 => 'false|mixed',
        '&r array' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'false|mixed',
        '&r array' => 'array<array-key, mixed>',
      ],
    ],
    'soapclient::__setcookie' => [
      'old' => [
        0 => 'mixed',
        'name' => 'string',
        'value=' => 'null|string',
      ],
      'new' => [
        0 => 'void',
        'name' => 'string',
        'value=' => 'null|string',
      ],
    ],
    'splfileobject::fputcsv' => [
      'old' => [
        0 => 'false|int',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
        'eol=' => 'string',
      ],
    ],
    'splfileobject::fscanf' => [
      'old' => [
        0 => 'array<array-key, mixed>|int',
        'format' => 'string',
        '&...w vars=' => 'float|int|string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|int|null',
        'format' => 'string',
        '&...w vars=' => 'float|int|string',
      ],
    ],
    'spltempfileobject::fputcsv' => [
      'old' => [
        0 => 'false|int',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
        'eol=' => 'string',
      ],
    ],
    'spltempfileobject::fscanf' => [
      'old' => [
        0 => 'array<array-key, mixed>|int',
        'format' => 'string',
        '&...w vars=' => 'float|int|string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|int|null',
        'format' => 'string',
        '&...w vars=' => 'float|int|string',
      ],
    ],
    'stream_select' => [
      'old' => [
        0 => 'false|int',
        '&read' => 'array<array-key, resource>|null',
        '&write' => 'array<array-key, resource>|null',
        '&except' => 'array<array-key, resource>|null',
        'seconds' => 'int|null',
        'microseconds=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        '&read' => 'array<array-key, resource>|null',
        '&write' => 'array<array-key, resource>|null',
        '&except' => 'array<array-key, resource>|null',
        'seconds' => 'int|null',
        'microseconds=' => 'int|null',
      ],
    ],
    'swoole\\http\\response::cookie' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'value=' => 'string',
        'expires=' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
        'samesite=' => 'string',
        'priority=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name_or_object' => 'string',
        'value=' => 'string',
        'expires=' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
        'samesite=' => 'string',
        'priority=' => 'string',
        'partitioned=' => 'bool',
      ],
    ],
    'swoole\\http\\response::rawcookie' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'value=' => 'string',
        'expires=' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
        'samesite=' => 'string',
        'priority=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name_or_object' => 'string',
        'value=' => 'string',
        'expires=' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
        'samesite=' => 'string',
        'priority=' => 'string',
        'partitioned=' => 'bool',
      ],
    ],
    'swoole\\lock::lock' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'operation=' => 'int',
        'timeout=' => 'float',
      ],
    ],
    'swoole\\server::addprocess' => [
      'old' => [
        0 => 'int',
        'process' => 'Swoole\\Process',
      ],
      'new' => [
        0 => 'false|int',
        'process' => 'Swoole\\Process',
      ],
    ],
    'swoole\\server::stop' => [
      'old' => [
        0 => 'bool',
        'workerId=' => 'int',
        'waitEvent=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'workerId=' => 'int',
      ],
    ],
    'swoole_async_set' => [
      'old' => [
        0 => 'void',
        'settings' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'settings' => 'array<array-key, mixed>',
      ],
    ],
    'swoole_client_select' => [
      'old' => [
        0 => 'false|int',
        '&read_array' => 'array<array-key, mixed>',
        '&write_array' => 'array<array-key, mixed>',
        '&error_array' => 'array<array-key, mixed>',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'false|int',
        '&read' => 'array<array-key, mixed>|null',
        '&write' => 'array<array-key, mixed>|null',
        '&except' => 'array<array-key, mixed>|null',
        'timeout=' => 'float|null',
      ],
    ],
    'swoole_select' => [
      'old' => [
        0 => 'false|int',
        '&read_array' => 'array<array-key, mixed>',
        '&write_array' => 'array<array-key, mixed>',
        '&error_array' => 'array<array-key, mixed>',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'false|int',
        '&read' => 'array<array-key, mixed>|null',
        '&write' => 'array<array-key, mixed>|null',
        '&except' => 'array<array-key, mixed>|null',
        'timeout=' => 'float|null',
      ],
    ],
    'xml_parse_into_struct' => [
      'old' => [
        0 => 'int',
        'parser' => 'XMLParser',
        'data' => 'string',
        '&w values' => 'array<array-key, mixed>',
        '&w index=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|int',
        'parser' => 'XMLParser',
        'data' => 'string',
        '&w values' => 'array<array-key, mixed>',
        '&w index=' => 'array<array-key, mixed>',
      ],
    ],
    'xsltprocessor::transformtoxml' => [
      'old' => [
        0 => 'false|string',
        'document' => 'DOMNode|Dom\\Node|SimpleXMLElement',
      ],
      'new' => [
        0 => 'false|null|string',
        'document' => 'DOMNode|Dom\\Node|SimpleXMLElement',
      ],
    ],
  ],
  'removed' => [
    'reflectionmethod::isstatic' => [
      0 => 'bool',
    ],
    'swoole\\coroutine\\mysql::__destruct' => [
      0 => 'ReturnType',
    ],
    'swoole\\coroutine\\mysql::close' => [
      0 => 'ReturnType',
    ],
    'swoole\\coroutine\\mysql::connect' => [
      0 => 'ReturnType',
      'server_config=' => 'array<array-key, mixed>',
    ],
    'swoole\\coroutine\\mysql::getdefer' => [
      0 => 'ReturnType',
    ],
    'swoole\\coroutine\\mysql::query' => [
      0 => 'ReturnType',
      'sql' => 'mixed',
      'timeout=' => 'mixed',
    ],
    'swoole\\coroutine\\mysql::recv' => [
      0 => 'ReturnType',
    ],
    'swoole\\coroutine\\mysql::setdefer' => [
      0 => 'ReturnType',
      'defer=' => 'mixed',
    ],
    'swoole\\lock::__destruct' => [
      0 => 'void',
    ],
    'swoole\\lock::lock_read' => [
      0 => 'bool',
    ],
    'swoole\\lock::trylock' => [
      0 => 'bool',
    ],
    'swoole\\lock::trylock_read' => [
      0 => 'bool',
    ],
  ],
];