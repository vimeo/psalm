<?php // phpcs:ignoreFile

return [
  'added' => [
    'array_find_key' => [
      0 => 'array-key|null',
      'array' => 'array<array-key, mixed>',
      'callback' => 'callable[impure]',
    ],
    'reflectionproperty::gethooks' => [
      0 => 'array{get?: ReflectionMethod, set?: ReflectionMethod}',
    ],
    'sodium_crypto_aead_aes256gcm_keygen' => [
      0 => 'non-empty-string',
    ],
  ],
  'changed' => [
    'bind_textdomain_codeset' => [
      'old' => [
        0 => 'false|string',
        'domain' => 'string',
        'codeset' => 'null|string',
      ],
      'new' => [
        0 => 'false|string',
        'domain' => 'string',
        'codeset=' => 'null|string',
      ],
    ],
    'bindtextdomain' => [
      'old' => [
        0 => 'false|string',
        'domain' => 'string',
        'directory' => 'null|string',
      ],
      'new' => [
        0 => 'false|string',
        'domain' => 'string',
        'directory=' => 'null|string',
      ],
    ],
    'collator::setstrength' => [
      'old' => [
        0 => 'bool',
        'strength' => 'int',
      ],
      'new' => [
        0 => 'true',
        'strength' => 'int',
      ],
    ],
    'collator_set_strength' => [
      'old' => [
        0 => 'bool',
        'object' => 'collator',
        'strength' => 'int',
      ],
      'new' => [
        0 => 'true',
        'object' => 'collator',
        'strength' => 'int',
      ],
    ],
    'dba_close' => [
      'old' => [
        0 => 'void',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'dba_delete' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'dba_exists' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'dba_firstkey' => [
      'old' => [
        0 => 'false|string',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'dba_insert' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'value' => 'string',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'value' => 'string',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'dba_nextkey' => [
      'old' => [
        0 => 'false|string',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'dba_open' => [
      'old' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'null|string',
        'permission=' => 'int',
        'map_size=' => 'int',
        'flags=' => 'int|null',
      ],
      'new' => [
        0 => 'Dba\\Connection|false',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'null|string',
        'permission=' => 'int',
        'map_size=' => 'int',
        'flags=' => 'int|null',
      ],
    ],
    'dba_optimize' => [
      'old' => [
        0 => 'bool',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'dba_popen' => [
      'old' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'null|string',
        'permission=' => 'int',
        'map_size=' => 'int',
        'flags=' => 'int|null',
      ],
      'new' => [
        0 => 'Dba\\Connection|false',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'null|string',
        'permission=' => 'int',
        'map_size=' => 'int',
        'flags=' => 'int|null',
      ],
    ],
    'dba_replace' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'value' => 'string',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'value' => 'string',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'dba_sync' => [
      'old' => [
        0 => 'bool',
        'dba' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'dba' => 'Dba\\Connection',
      ],
    ],
    'domdocument::registernodeclass' => [
      'old' => [
        0 => 'bool',
        'baseClass' => 'string',
        'extendedClass' => 'null|string',
      ],
      'new' => [
        0 => 'true',
        'baseClass' => 'string',
        'extendedClass' => 'null|string',
      ],
    ],
    'domimplementation::createdocument' => [
      'old' => [
        0 => 'DOMDocument|false',
        'namespace=' => 'null|string',
        'qualifiedName=' => 'string',
        'doctype=' => 'DOMDocumentType|null',
      ],
      'new' => [
        0 => 'DOMDocument',
        'namespace=' => 'null|string',
        'qualifiedName=' => 'string',
        'doctype=' => 'DOMDocumentType|null',
      ],
    ],
    'finfo::set_flags' => [
      'old' => [
        0 => 'bool',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'true',
        'flags' => 'int',
      ],
    ],
    'finfo_set_flags' => [
      'old' => [
        0 => 'bool',
        'finfo' => 'finfo',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'true',
        'finfo' => 'finfo',
        'flags' => 'int',
      ],
    ],
    'hash_update' => [
      'old' => [
        0 => 'bool',
        'context' => 'HashContext',
        'data' => 'string',
      ],
      'new' => [
        0 => 'true',
        'context' => 'HashContext',
        'data' => 'string',
      ],
    ],
    'highlight_string' => [
      'old' => [
        0 => 'bool|string',
        'string' => 'string',
        'return=' => 'bool',
      ],
      'new' => [
        0 => 'string|true',
        'string' => 'string',
        'return=' => 'bool',
      ],
    ],
    'idn_to_ascii' => [
      'old' => [
        0 => 'false|string',
        'domain' => 'string',
        'flags=' => 'int',
        'variant=' => 'int',
        '&w idna_info=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'domain' => 'non-empty-string',
        'flags=' => 'int',
        'variant=' => 'int',
        '&w idna_info=' => 'array<array-key, mixed>',
      ],
    ],
    'idn_to_utf8' => [
      'old' => [
        0 => 'false|string',
        'domain' => 'string',
        'flags=' => 'int',
        'variant=' => 'int',
        '&w idna_info=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'domain' => 'non-empty-string',
        'flags=' => 'int',
        'variant=' => 'int',
        '&w idna_info=' => 'array<array-key, mixed>',
      ],
    ],
    'imagick::similarityimage' => [
      'old' => [
        0 => 'Imagick',
        'image' => 'Imagick',
        '&offset=' => 'array<array-key, mixed>|null',
        '&similarity=' => 'float|null',
        'threshold=' => 'float',
        'metric=' => 'int',
      ],
      'new' => [
        0 => 'Imagick',
        'image' => 'Imagick',
        '&offset=' => 'array<array-key, mixed>',
        '&similarity=' => 'float',
        'threshold=' => 'float',
        'metric=' => 'int',
      ],
    ],
    'imagick::subimagematch' => [
      'old' => [
        0 => 'Imagick',
        'image' => 'Imagick',
        '&w offset=' => 'array<array-key, mixed>|null',
        '&w similarity=' => 'float|null',
        'threshold=' => 'float',
        'metric=' => 'int',
      ],
      'new' => [
        0 => 'Imagick',
        'image' => 'Imagick',
        '&w offset=' => 'array<array-key, mixed>',
        '&w similarity=' => 'float',
        'threshold=' => 'float',
        'metric=' => 'int',
      ],
    ],
    'intlcalendar::clear' => [
      'old' => [
        0 => 'bool',
        'field=' => 'int|null',
      ],
      'new' => [
        0 => 'true',
        'field=' => 'int|null',
      ],
    ],
    'intlcalendar::set' => [
      'old' => [
        0 => 'bool',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
    ],
    'intlcalendar::setfirstdayofweek' => [
      'old' => [
        0 => 'bool',
        'dayOfWeek' => 'int',
      ],
      'new' => [
        0 => 'true',
        'dayOfWeek' => 'int',
      ],
    ],
    'intlcalendar::setminimaldaysinfirstweek' => [
      'old' => [
        0 => 'bool',
        'days' => 'int',
      ],
      'new' => [
        0 => 'true',
        'days' => 'int',
      ],
    ],
    'intlgregoriancalendar::clear' => [
      'old' => [
        0 => 'bool',
        'field=' => 'int|null',
      ],
      'new' => [
        0 => 'true',
        'field=' => 'int|null',
      ],
    ],
    'intlgregoriancalendar::set' => [
      'old' => [
        0 => 'bool',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
    ],
    'intlgregoriancalendar::setfirstdayofweek' => [
      'old' => [
        0 => 'bool',
        'dayOfWeek' => 'int',
      ],
      'new' => [
        0 => 'true',
        'dayOfWeek' => 'int',
      ],
    ],
    'intlgregoriancalendar::setminimaldaysinfirstweek' => [
      'old' => [
        0 => 'bool',
        'days' => 'int',
      ],
      'new' => [
        0 => 'true',
        'days' => 'int',
      ],
    ],
    'locale::setdefault' => [
      'old' => [
        0 => 'bool',
        'locale' => 'string',
      ],
      'new' => [
        0 => 'true',
        'locale' => 'string',
      ],
    ],
    'locale_set_default' => [
      'old' => [
        0 => 'bool',
        'locale' => 'string',
      ],
      'new' => [
        0 => 'true',
        'locale' => 'string',
      ],
    ],
    'mysqli_report' => [
      'old' => [
        0 => 'bool',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'true',
        'flags' => 'int',
      ],
    ],
    'odbc_autocommit' => [
      'old' => [
        0 => 'bool|int',
        'odbc' => 'resource',
        'enable=' => 'bool|null',
      ],
      'new' => [
        0 => 'bool|int',
        'odbc' => 'Odbc\\Connection',
        'enable=' => 'bool|null',
      ],
    ],
    'odbc_binmode' => [
      'old' => [
        0 => 'bool',
        'statement' => 'resource',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'true',
        'statement' => 'Odbc\\Result',
        'mode' => 'int',
      ],
    ],
    'odbc_close' => [
      'old' => [
        0 => 'void',
        'odbc' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'odbc' => 'Odbc\\Connection',
      ],
    ],
    'odbc_columnprivileges' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
        'column' => 'string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
        'column' => 'string',
      ],
    ],
    'odbc_columns' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'table=' => 'null|string',
        'column=' => 'null|string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'table=' => 'null|string',
        'column=' => 'null|string',
      ],
    ],
    'odbc_commit' => [
      'old' => [
        0 => 'bool',
        'odbc' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'odbc' => 'Odbc\\Connection',
      ],
    ],
    'odbc_connect' => [
      'old' => [
        0 => 'false|resource',
        'dsn' => 'string',
        'user' => 'string',
        'password' => 'string',
        'cursor_option=' => 'int',
      ],
      'new' => [
        0 => 'Odbc\\Connection|false',
        'dsn' => 'string',
        'user=' => 'null|string',
        'password=' => 'null|string',
        'cursor_option=' => 'int',
      ],
    ],
    'odbc_cursor' => [
      'old' => [
        0 => 'false|string',
        'statement' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'statement' => 'Odbc\\Result',
      ],
    ],
    'odbc_data_source' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|null',
        'odbc' => 'resource',
        'fetch_type' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|null',
        'odbc' => 'Odbc\\Connection',
        'fetch_type' => 'int',
      ],
    ],
    'odbc_do' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'query' => 'string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'query' => 'string',
      ],
    ],
    'odbc_error' => [
      'old' => [
        0 => 'string',
        'odbc=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'odbc=' => 'Odbc\\Connection|null',
      ],
    ],
    'odbc_errormsg' => [
      'old' => [
        0 => 'string',
        'odbc=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'odbc=' => 'Odbc\\Connection|null',
      ],
    ],
    'odbc_exec' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'query' => 'string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'query' => 'string',
      ],
    ],
    'odbc_execute' => [
      'old' => [
        0 => 'bool',
        'statement' => 'resource',
        'params=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'Odbc\\Result',
        'params=' => 'array<array-key, mixed>',
      ],
    ],
    'odbc_fetch_array' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'statement' => 'resource',
        'row=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'statement' => 'Odbc\\Result',
        'row=' => 'int|null',
      ],
    ],
    'odbc_fetch_into' => [
      'old' => [
        0 => 'false|int',
        'statement' => 'resource',
        '&w array' => 'array<array-key, mixed>',
        'row=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'Odbc\\Result',
        '&w array' => 'array<array-key, mixed>',
        'row=' => 'int|null',
      ],
    ],
    'odbc_fetch_object' => [
      'old' => [
        0 => 'false|stdClass',
        'statement' => 'resource',
        'row=' => 'int',
      ],
      'new' => [
        0 => 'false|stdClass',
        'statement' => 'Odbc\\Result',
        'row=' => 'int|null',
      ],
    ],
    'odbc_fetch_row' => [
      'old' => [
        0 => 'bool',
        'statement' => 'resource',
        'row=' => 'int|null',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'Odbc\\Result',
        'row=' => 'int|null',
      ],
    ],
    'odbc_field_len' => [
      'old' => [
        0 => 'false|int',
        'statement' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'Odbc\\Result',
        'field' => 'int',
      ],
    ],
    'odbc_field_name' => [
      'old' => [
        0 => 'false|string',
        'statement' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'statement' => 'Odbc\\Result',
        'field' => 'int',
      ],
    ],
    'odbc_field_num' => [
      'old' => [
        0 => 'false|int',
        'statement' => 'resource',
        'field' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'Odbc\\Result',
        'field' => 'string',
      ],
    ],
    'odbc_field_precision' => [
      'old' => [
        0 => 'false|int',
        'statement' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'Odbc\\Result',
        'field' => 'int',
      ],
    ],
    'odbc_field_scale' => [
      'old' => [
        0 => 'false|int',
        'statement' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'Odbc\\Result',
        'field' => 'int',
      ],
    ],
    'odbc_field_type' => [
      'old' => [
        0 => 'false|string',
        'statement' => 'resource',
        'field' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'statement' => 'Odbc\\Result',
        'field' => 'int',
      ],
    ],
    'odbc_foreignkeys' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'pk_catalog' => 'null|string',
        'pk_schema' => 'string',
        'pk_table' => 'string',
        'fk_catalog' => 'string',
        'fk_schema' => 'string',
        'fk_table' => 'string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'pk_catalog' => 'null|string',
        'pk_schema' => 'string',
        'pk_table' => 'string',
        'fk_catalog' => 'string',
        'fk_schema' => 'string',
        'fk_table' => 'string',
      ],
    ],
    'odbc_free_result' => [
      'old' => [
        0 => 'bool',
        'statement' => 'resource',
      ],
      'new' => [
        0 => 'true',
        'statement' => 'Odbc\\Result',
      ],
    ],
    'odbc_gettypeinfo' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'data_type=' => 'int',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'data_type=' => 'int',
      ],
    ],
    'odbc_longreadlen' => [
      'old' => [
        0 => 'bool',
        'statement' => 'resource',
        'length' => 'int',
      ],
      'new' => [
        0 => 'true',
        'statement' => 'Odbc\\Result',
        'length' => 'int',
      ],
    ],
    'odbc_next_result' => [
      'old' => [
        0 => 'bool',
        'statement' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'Odbc\\Result',
      ],
    ],
    'odbc_num_fields' => [
      'old' => [
        0 => 'int',
        'statement' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'Odbc\\Result',
      ],
    ],
    'odbc_num_rows' => [
      'old' => [
        0 => 'int',
        'statement' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'Odbc\\Result',
      ],
    ],
    'odbc_pconnect' => [
      'old' => [
        0 => 'false|resource',
        'dsn' => 'string',
        'user' => 'string',
        'password' => 'string',
        'cursor_option=' => 'int',
      ],
      'new' => [
        0 => 'Odbc\\Connection|false',
        'dsn' => 'string',
        'user=' => 'null|string',
        'password=' => 'null|string',
        'cursor_option=' => 'int',
      ],
    ],
    'odbc_prepare' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'query' => 'string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'query' => 'string',
      ],
    ],
    'odbc_primarykeys' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
      ],
    ],
    'odbc_procedurecolumns' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'procedure=' => 'null|string',
        'column=' => 'null|string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'procedure=' => 'null|string',
        'column=' => 'null|string',
      ],
    ],
    'odbc_procedures' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'procedure=' => 'null|string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'procedure=' => 'null|string',
      ],
    ],
    'odbc_result' => [
      'old' => [
        0 => 'bool|null|string',
        'statement' => 'resource',
        'field' => 'int|string',
      ],
      'new' => [
        0 => 'bool|null|string',
        'statement' => 'Odbc\\Result',
        'field' => 'int|string',
      ],
    ],
    'odbc_result_all' => [
      'old' => [
        0 => 'false|int',
        'statement' => 'resource',
        'format=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'Odbc\\Result',
        'format=' => 'string',
      ],
    ],
    'odbc_rollback' => [
      'old' => [
        0 => 'bool',
        'odbc' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'odbc' => 'Odbc\\Connection',
      ],
    ],
    'odbc_setoption' => [
      'old' => [
        0 => 'bool',
        'odbc' => 'resource',
        'which' => 'int',
        'option' => 'int',
        'value' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'odbc' => 'Odbc\\Connection|Odbc\\Result',
        'which' => 'int',
        'option' => 'int',
        'value' => 'int',
      ],
    ],
    'odbc_specialcolumns' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'type' => 'int',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
        'scope' => 'int',
        'nullable' => 'int',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'type' => 'int',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
        'scope' => 'int',
        'nullable' => 'int',
      ],
    ],
    'odbc_statistics' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
        'unique' => 'int',
        'accuracy' => 'int',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
        'unique' => 'int',
        'accuracy' => 'int',
      ],
    ],
    'odbc_tableprivileges' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
      ],
    ],
    'odbc_tables' => [
      'old' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'table=' => 'null|string',
        'types=' => 'null|string',
      ],
      'new' => [
        0 => 'Odbc\\Result|false',
        'odbc' => 'Odbc\\Connection',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'table=' => 'null|string',
        'types=' => 'null|string',
      ],
    ],
    'openssl_csr_sign' => [
      'old' => [
        0 => 'OpenSSLCertificate|false',
        'csr' => 'OpenSSLCertificateSigningRequest|string',
        'ca_certificate' => 'OpenSSLCertificate|null|string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'days' => 'int',
        'options=' => 'array<array-key, mixed>|null',
        'serial=' => 'int',
      ],
      'new' => [
        0 => 'OpenSSLCertificate|false',
        'csr' => 'OpenSSLCertificateSigningRequest|string',
        'ca_certificate' => 'OpenSSLCertificate|null|string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'days' => 'int',
        'options=' => 'array<array-key, mixed>|null',
        'serial=' => 'int',
        'serial_hex=' => 'null|string',
      ],
    ],
    'pdostatement::setfetchmode' => [
      'old' => [
        0 => 'bool',
        'mode' => 'int',
        '...args=' => 'mixed',
      ],
      'new' => [
        0 => 'true',
        'mode' => 'int',
        '...args=' => 'mixed',
      ],
    ],
    'pg_select' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|string',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|string',
        'connection' => 'PgSql\\Connection',
        'table_name' => 'string',
        'conditions=' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'mode=' => 'int',
      ],
    ],
    'phar::copy' => [
      'old' => [
        0 => 'bool',
        'from' => 'string',
        'to' => 'string',
      ],
      'new' => [
        0 => 'true',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'phar::decompressfiles' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'phar::delete' => [
      'old' => [
        0 => 'bool',
        'localName' => 'string',
      ],
      'new' => [
        0 => 'true',
        'localName' => 'string',
      ],
    ],
    'phar::delmetadata' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'phar::setalias' => [
      'old' => [
        0 => 'bool',
        'alias' => 'string',
      ],
      'new' => [
        0 => 'true',
        'alias' => 'string',
      ],
    ],
    'phar::setdefaultstub' => [
      'old' => [
        0 => 'bool',
        'index=' => 'null|string',
        'webIndex=' => 'null|string',
      ],
      'new' => [
        0 => 'true',
        'index=' => 'null|string',
        'webIndex=' => 'null|string',
      ],
    ],
    'phar::setstub' => [
      'old' => [
        0 => 'bool',
        'stub' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'stub' => 'string',
        'length=' => 'int',
      ],
    ],
    'phar::unlinkarchive' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'true',
        'filename' => 'string',
      ],
    ],
    'phardata::copy' => [
      'old' => [
        0 => 'bool',
        'from' => 'string',
        'to' => 'string',
      ],
      'new' => [
        0 => 'true',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'phardata::decompressfiles' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'phardata::delete' => [
      'old' => [
        0 => 'bool',
        'localName' => 'string',
      ],
      'new' => [
        0 => 'true',
        'localName' => 'string',
      ],
    ],
    'phardata::delmetadata' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'phardata::setstub' => [
      'old' => [
        0 => 'bool',
        'stub' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'stub' => 'string',
        'length=' => 'int',
      ],
    ],
    'pharfileinfo::compress' => [
      'old' => [
        0 => 'bool',
        'compression' => 'int',
      ],
      'new' => [
        0 => 'true',
        'compression' => 'int',
      ],
    ],
    'pharfileinfo::decompress' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'pharfileinfo::delmetadata' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'resourcebundle::get' => [
      'old' => [
        0 => 'mixed',
        'index' => 'int|string',
        'fallback=' => 'bool',
      ],
      'new' => [
        0 => 'ResourceBundle|array<array-key, mixed>|int|null|string',
        'index' => 'int|string',
        'fallback=' => 'bool',
      ],
    ],
    'resourcebundle_get' => [
      'old' => [
        0 => 'mixed|null',
        'bundle' => 'ResourceBundle',
        'index' => 'int|string',
        'fallback=' => 'bool',
      ],
      'new' => [
        0 => 'ResourceBundle|array<array-key, mixed>|int|null|string',
        'bundle' => 'ResourceBundle',
        'index' => 'int|string',
        'fallback=' => 'bool',
      ],
    ],
    'round' => [
      'old' => [
        0 => 'float',
        'num' => 'float|int',
        'precision=' => 'int',
        'mode=' => 'int<1, 4>',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float|int',
        'precision=' => 'int',
        'mode=' => 'RoundingMode|int<1, 4>',
      ],
    ],
    'splfixedarray::setsize' => [
      'old' => [
        0 => 'bool',
        'size' => 'int',
      ],
      'new' => [
        0 => 'true',
        'size' => 'int',
      ],
    ],
    'splheap::insert' => [
      'old' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'true',
        'value' => 'mixed',
      ],
    ],
    'splpriorityqueue::insert' => [
      'old' => [
        0 => 'bool',
        'value' => 'mixed',
        'priority' => 'mixed',
      ],
      'new' => [
        0 => 'true',
        'value' => 'mixed',
        'priority' => 'mixed',
      ],
    ],
    'splpriorityqueue::recoverfromcorruption' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'sqlite3result::finalize' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'sqlite3stmt::close' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'stream_bucket_append' => [
      'old' => [
        0 => 'void',
        'brigade' => 'resource',
        'bucket' => 'object',
      ],
      'new' => [
        0 => 'void',
        'brigade' => 'resource',
        'bucket' => 'StreamBucket',
      ],
    ],
    'stream_bucket_make_writeable' => [
      'old' => [
        0 => 'null|object',
        'brigade' => 'resource',
      ],
      'new' => [
        0 => 'StreamBucket|null',
        'brigade' => 'resource',
      ],
    ],
    'stream_bucket_new' => [
      'old' => [
        0 => 'object',
        'stream' => 'resource',
        'buffer' => 'string',
      ],
      'new' => [
        0 => 'StreamBucket',
        'stream' => 'resource',
        'buffer' => 'string',
      ],
    ],
    'stream_bucket_prepend' => [
      'old' => [
        0 => 'void',
        'brigade' => 'resource',
        'bucket' => 'object',
      ],
      'new' => [
        0 => 'void',
        'brigade' => 'resource',
        'bucket' => 'StreamBucket',
      ],
    ],
    'stream_context_set_option' => [
      'old' => [
        0 => 'bool',
        'context' => 'mixed',
        'wrapper_or_options' => 'string',
        'option_name=' => 'null|string',
        'value=' => 'mixed',
      ],
      'new' => [
        0 => 'true',
        'context' => 'mixed',
        'wrapper_or_options' => 'string',
        'option_name=' => 'null|string',
        'value=' => 'mixed',
      ],
    ],
    'stream_context_set_params' => [
      'old' => [
        0 => 'bool',
        'context' => 'resource',
        'params' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'true',
        'context' => 'resource',
        'params' => 'array<array-key, mixed>',
      ],
    ],
    'textdomain' => [
      'old' => [
        0 => 'string',
        'domain' => 'null|string',
      ],
      'new' => [
        0 => 'string',
        'domain=' => 'null|string',
      ],
    ],
    'trigger_error' => [
      'old' => [
        0 => 'bool',
        'message' => 'string',
        'error_level=' => '256|512|1024|16384',
      ],
      'new' => [
        0 => 'true',
        'message' => 'string',
        'error_level=' => '256|512|1024|16384',
      ],
    ],
    'user_error' => [
      'old' => [
        0 => 'bool',
        'message' => 'string',
        'error_level=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'message' => 'string',
        'error_level=' => 'int',
      ],
    ],
    'xml_set_character_data_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]|null',
      ],
    ],
    'xml_set_default_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]|null',
      ],
    ],
    'xml_set_element_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'start_handler' => 'callable[impure]',
        'end_handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'start_handler' => 'callable[impure]|null',
        'end_handler' => 'callable[impure]|null',
      ],
    ],
    'xml_set_end_namespace_decl_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]|null',
      ],
    ],
    'xml_set_external_entity_ref_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]|null',
      ],
    ],
    'xml_set_notation_decl_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]|null',
      ],
    ],
    'xml_set_processing_instruction_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]|null',
      ],
    ],
    'xml_set_start_namespace_decl_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]|null',
      ],
    ],
    'xml_set_unparsed_entity_decl_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]|null',
      ],
    ],
    'xmlreader::close' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'xsltprocessor::setprofiling' => [
      'old' => [
        0 => 'bool',
        'filename' => 'null|string',
      ],
      'new' => [
        0 => 'true',
        'filename' => 'null|string',
      ],
    ],
  ],
  'removed' => [],
];