<?php // phpcs:ignoreFile

return [
  'added' => [
    'json_validate' => [
      0 => 'bool',
      'json' => 'string',
      'depth=' => 'int<1, max>',
      'flags=' => 'int',
    ],
  ],
  'changed' => [
    'datefmt_set_timezone' => [
      'old' => [
        0 => 'false|null',
        'formatter' => 'IntlDateFormatter',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'IntlDateFormatter',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
    ],
    'dateinterval::createfromdatestring' => [
      'old' => [
        0 => 'DateInterval|false',
        'datetime' => 'string',
      ],
      'new' => [
        0 => 'DateInterval',
        'datetime' => 'string',
      ],
    ],
    'datetime::modify' => [
      'old' => [
        0 => 'false|static',
        'modifier' => 'string',
      ],
      'new' => [
        0 => 'static',
        'modifier' => 'string',
      ],
    ],
    'gc_status' => [
      'old' => [
        0 => 'array{collected: int, roots: int, runs: int, threshold: int}',
      ],
      'new' => [
        0 => 'array{application_time: float, buffer_size: int, collected: int, collector_time: float, destructor_time: float, free_time: float, full: bool, protected: bool, roots: int, running: bool, runs: int, threshold: int}',
      ],
    ],
    'imagerotate' => [
      'old' => [
        0 => 'GdImage|false',
        'image' => 'GdImage',
        'angle' => 'float',
        'background_color' => 'int',
        'ignore_transparent=' => 'bool',
      ],
      'new' => [
        0 => 'GdImage|false',
        'image' => 'GdImage',
        'angle' => 'float',
        'background_color' => 'int',
      ],
    ],
    'imap_clearflag_full' => [
      'old' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'imap' => 'IMAP\\Connection',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
    ],
    'imap_close' => [
      'old' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'imap' => 'IMAP\\Connection',
        'flags=' => 'int',
      ],
    ],
    'imap_delete' => [
      'old' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'imap' => 'IMAP\\Connection',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_expunge' => [
      'old' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
      ],
      'new' => [
        0 => 'true',
        'imap' => 'IMAP\\Connection',
      ],
    ],
    'imap_gc' => [
      'old' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'true',
        'imap' => 'IMAP\\Connection',
        'flags' => 'int',
      ],
    ],
    'imap_setflag_full' => [
      'old' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'imap' => 'IMAP\\Connection',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
    ],
    'imap_undelete' => [
      'old' => [
        0 => 'bool',
        'imap' => 'IMAP\\Connection',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'imap' => 'IMAP\\Connection',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
    ],
    'intlbreakiterator::settext' => [
      'old' => [
        0 => 'bool|null',
        'text' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'intlcal_clear' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'field=' => 'int|null',
      ],
      'new' => [
        0 => 'true',
        'calendar' => 'IntlCalendar',
        'field=' => 'int|null',
      ],
    ],
    'intlcal_set' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'calendar' => 'IntlCalendar',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
    ],
    'intlcal_set_first_day_of_week' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'dayOfWeek' => 'int',
      ],
      'new' => [
        0 => 'true',
        'calendar' => 'IntlCalendar',
        'dayOfWeek' => 'int',
      ],
    ],
    'intlcal_set_lenient' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'lenient' => 'bool',
      ],
      'new' => [
        0 => 'true',
        'calendar' => 'IntlCalendar',
        'lenient' => 'bool',
      ],
    ],
    'intlchar::enumcharnames' => [
      'old' => [
        0 => 'bool|null',
        'start' => 'int|string',
        'end' => 'int|string',
        'callback' => 'callable[impure](int, int, int):void',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'start' => 'int|string',
        'end' => 'int|string',
        'callback' => 'callable[impure](int, int, int):void',
        'type=' => 'int',
      ],
    ],
    'intlcodepointbreakiterator::settext' => [
      'old' => [
        0 => 'bool|null',
        'text' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'intldateformatter::settimezone' => [
      'old' => [
        0 => 'false|null',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
      'new' => [
        0 => 'bool',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
    ],
    'intlrulebasedbreakiterator::settext' => [
      'old' => [
        0 => 'bool|null',
        'text' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'text' => 'string',
      ],
    ],
    'mt_srand' => [
      'old' => [
        0 => 'void',
        'seed=' => 'int',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'seed=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'natcasesort' => [
      'old' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'natsort' => [
      'old' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'odbc_autocommit' => [
      'old' => [
        0 => 'bool|int',
        'odbc' => 'resource',
        'enable=' => 'bool',
      ],
      'new' => [
        0 => 'bool|int',
        'odbc' => 'resource',
        'enable=' => 'bool|null',
      ],
    ],
    'pg_close' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'PgSql\\Connection|null',
      ],
      'new' => [
        0 => 'true',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'pg_fetch_result' => [
      'old' => [
        0 => 'false|null|string',
        'result' => 'PgSql\\Result',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
      'new' => [
        0 => 'false|null|string',
        'result' => 'PgSql\\Result',
        'row' => 'int|null|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_field_is_null' => [
      'old' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int|null|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_field_is_null\'1' => [
      'old' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int',
        'field' => 'int|string',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int|null',
        'field' => 'int|string',
      ],
    ],
    'pg_field_prtlen' => [
      'old' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int|null|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_field_prtlen\'1' => [
      'old' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int',
        'field' => 'int|string',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'PgSql\\Result',
        'row' => 'int|null',
        'field' => 'int|string',
      ],
    ],
    'pg_trace' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'mode=' => 'string',
        'connection=' => 'PgSql\\Connection|null',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'mode=' => 'string',
        'connection=' => 'PgSql\\Connection|null',
        'trace_mode=' => 'int',
      ],
    ],
    'pg_untrace' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'PgSql\\Connection|null',
      ],
      'new' => [
        0 => 'true',
        'connection=' => 'PgSql\\Connection|null',
      ],
    ],
    'posix_getrlimit' => [
      'old' => [
        0 => 'array{\'hard core\': string, \'hard cpu\': string, \'hard data\': string, \'hard filesize\': string, \'hard maxproc\': int, \'hard memlock\': int, \'hard openfiles\': int, \'hard rss\': string, \'hard stack\': string, \'hard totalmem\': string, \'soft core\': string, \'soft cpu\': string, \'soft data\': string, \'soft filesize\': string, \'soft maxproc\': int, \'soft memlock\': int, \'soft openfiles\': int, \'soft rss\': string, \'soft stack\': int, \'soft totalmem\': string}|false',
      ],
      'new' => [
        0 => 'array{\'hard core\': string, \'hard cpu\': string, \'hard data\': string, \'hard filesize\': string, \'hard maxproc\': int, \'hard memlock\': int, \'hard openfiles\': int, \'hard rss\': string, \'hard stack\': string, \'hard totalmem\': string, \'soft core\': string, \'soft cpu\': string, \'soft data\': string, \'soft filesize\': string, \'soft maxproc\': int, \'soft memlock\': int, \'soft openfiles\': int, \'soft rss\': string, \'soft stack\': int, \'soft totalmem\': string}|false',
        'resource=' => 'int|null',
      ],
    ],
    'reflectionclass::getstaticproperties' => [
      'old' => [
        0 => 'array<string, ReflectionProperty>|null',
      ],
      'new' => [
        0 => 'array<string, ReflectionProperty>',
      ],
    ],
    'reflectionobject::getstaticproperties' => [
      'old' => [
        0 => 'array<array-key, ReflectionProperty>|null',
      ],
      'new' => [
        0 => 'array<array-key, ReflectionProperty>',
      ],
    ],
    'rsort' => [
      'old' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'session_set_save_handler' => [
      'old' => [
        0 => 'bool',
        'open' => 'callable[impure](string, string):bool',
        'close=' => 'callable[impure]():bool',
        'read=' => 'callable[impure](string):(false|string)',
        'write=' => 'callable[impure](string, string):bool',
        'destroy=' => 'callable[impure](string):bool',
        'gc=' => 'callable[impure](int):(bool|int)',
        'create_sid=' => 'callable[impure]():string',
        'validate_sid=' => 'callable[impure](string):bool',
        'update_timestamp=' => 'callable[impure](string, string):bool',
      ],
      'new' => [
        0 => 'bool',
        'open' => 'callable[impure](string, string):bool',
        'close=' => 'callable[impure]():bool',
        'read=' => 'callable[impure](string):(false|string)',
        'write=' => 'callable[impure](string, string):bool',
        'destroy=' => 'callable[impure](string):bool',
        'gc=' => 'callable[impure](int):(bool|int)',
        'create_sid=' => 'callable[impure]():string|null',
        'validate_sid=' => 'callable[impure](string):bool|null',
        'update_timestamp=' => 'callable[impure](string, string):bool|null',
      ],
    ],
    'snmp_set_quick_print' => [
      'old' => [
        0 => 'bool',
        'enable' => 'bool',
      ],
      'new' => [
        0 => 'true',
        'enable' => 'bool',
      ],
    ],
    'srand' => [
      'old' => [
        0 => 'void',
        'seed=' => 'int',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'seed=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'strrchr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
      ],
    ],
    'xml_parser_get_option' => [
      'old' => [
        0 => 'int|string',
        'parser' => 'XMLParser',
        'option' => 'int',
      ],
      'new' => [
        0 => 'bool|int|string',
        'parser' => 'XMLParser',
        'option' => 'int',
      ],
    ],
  ],
  'removed' => [],
];