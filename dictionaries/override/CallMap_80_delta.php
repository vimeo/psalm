<?php // phpcs:ignoreFile

return [
  'added' => [
    'datetime::createfrominterface' => [
      0 => 'static',
      'object' => 'DateTimeInterface',
    ],
    'datetimeimmutable::createfrominterface' => [
      0 => 'static',
      'object' => 'DateTimeInterface',
    ],
    'get_resource_id' => [
      0 => 'int',
      'resource' => 'resource',
    ],
    'phptoken::is' => [
      0 => 'bool',
      'kind' => 'array<array-key, int|string>|int|string',
    ],
    'phptoken::tokenize' => [
      0 => 'list<PhpToken>',
      'code' => 'string',
      'flags=' => 'int',
    ],
    'reflectionclass::getattributes' => [
      0 => 'list<ReflectionAttribute>',
      'name=' => 'null|string',
      'flags=' => 'int',
    ],
    'reflectionclassconstant::getattributes' => [
      0 => 'list<ReflectionAttribute>',
      'name=' => 'null|string',
      'flags=' => 'int',
    ],
    'reflectionfunctionabstract::getattributes' => [
      0 => 'list<ReflectionAttribute>',
      'name=' => 'null|string',
      'flags=' => 'int',
    ],
    'reflectionparameter::getattributes' => [
      0 => 'list<ReflectionAttribute>',
      'name=' => 'null|string',
      'flags=' => 'int',
    ],
    'reflectionproperty::getattributes' => [
      0 => 'list<ReflectionAttribute>',
      'name=' => 'null|string',
      'flags=' => 'int',
    ],
    'reflectionuniontype::gettypes' => [
      0 => 'list<ReflectionNamedType>',
    ],
    'soapheader::__construct' => [
      0 => 'void',
      'namespace' => 'string',
      'name' => 'string',
      'data=' => 'mixed',
      'mustUnderstand=' => 'bool',
      'actor=' => 'null|string',
    ],
    'weakmap::offsetexists' => [
      0 => 'bool',
      'object' => 'object',
    ],
    'weakmap::offsetget' => [
      0 => 'mixed',
      'object' => 'object',
    ],
    'weakmap::offsetset' => [
      0 => 'void',
      'object' => 'object',
      'value' => 'mixed',
    ],
    'weakmap::offsetunset' => [
      0 => 'void',
      'object' => 'object',
    ],
    'ziparchive::registercancelcallback' => [
      0 => 'bool',
      'callback' => 'callable[impure]',
    ],
    'ziparchive::registerprogresscallback' => [
      0 => 'bool',
      'rate' => 'float',
      'callback' => 'callable[impure]',
    ],
    'ziparchive::replacefile' => [
      0 => 'bool',
      'filepath' => 'string',
      'index' => 'int',
      'start=' => 'int',
      'length=' => 'int',
      'flags=' => 'int',
    ],
    'ziparchive::setmtimeindex' => [
      0 => 'bool',
      'index' => 'int',
      'timestamp' => 'int',
      'flags=' => 'int',
    ],
    'ziparchive::setmtimename' => [
      0 => 'bool',
      'name' => 'string',
      'timestamp' => 'int',
      'flags=' => 'int',
    ],
  ],
  'changed' => [
    '_' => [
      'old' => [
        0 => 'string',
        'msgid' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
      ],
    ],
    'abs' => [
      'old' => [
        0 => 'int<0, max>',
        'number' => 'int',
      ],
      'new' => [
        0 => 'int<0, max>',
        'num' => 'int',
      ],
    ],
    'acos' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'acosh' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'addcslashes' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'charlist' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'characters' => 'string',
      ],
    ],
    'addslashes' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'array_change_key_case' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'input' => 'array<array-key, mixed>',
        'case=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        'case=' => 'int',
      ],
    ],
    'array_chunk' => [
      'old' => [
        0 => 'list<array<array-key, array<array-key, mixed>>>',
        'arg' => 'array<array-key, mixed>',
        'size' => 'int',
        'preserve_keys=' => 'bool',
      ],
      'new' => [
        0 => 'list<array<array-key, array<array-key, mixed>>>',
        'array' => 'array<array-key, mixed>',
        'length' => 'int',
        'preserve_keys=' => 'bool',
      ],
    ],
    'array_column' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arg' => 'array<array-key, mixed>',
        'column_key' => 'mixed',
        'index_key=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        'column_key' => 'int|null|string',
        'index_key=' => 'int|null|string',
      ],
    ],
    'array_combine' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'keys' => 'array<array-key, int|string>',
        'values' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'keys' => 'array<array-key, int|string>',
        'values' => 'array<array-key, mixed>',
      ],
    ],
    'array_count_values' => [
      'old' => [
        0 => 'array<array-key, int>',
        'arg' => 'array<array-key, int|string>',
      ],
      'new' => [
        0 => 'array<array-key, int>',
        'array' => 'array<array-key, int|string>',
      ],
    ],
    'array_diff' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_diff_assoc' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_diff_key' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_fill' => [
      'old' => [
        0 => 'array<int, mixed>',
        'start_key' => 'int',
        'num' => 'int',
        'val' => 'mixed',
      ],
      'new' => [
        0 => 'array<int, mixed>',
        'start_index' => 'int',
        'count' => 'int',
        'value' => 'mixed',
      ],
    ],
    'array_fill_keys' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'keys' => 'array<array-key, mixed>',
        'val' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'keys' => 'array<array-key, mixed>',
        'value' => 'mixed',
      ],
    ],
    'array_filter' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arg' => 'array<array-key, mixed>',
        'callback=' => 'callable[impure](mixed, array-key=):mixed',
        'use_keys=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        'callback=' => 'callable[impure](mixed, array-key=):mixed|null',
        'mode=' => 'int',
      ],
    ],
    'array_flip' => [
      'old' => [
        0 => 'array<array-key, int|string>',
        'arg' => 'array<array-key, int|string>',
      ],
      'new' => [
        0 => 'array<array-key, int|string>',
        'array' => 'array<array-key, int|string>',
      ],
    ],
    'array_intersect' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_intersect_assoc' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_intersect_key' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_key_exists' => [
      'old' => [
        0 => 'bool',
        'key' => 'int|string',
        'search' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'int|string',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'array_key_first' => [
      'old' => [
        0 => 'int|null|string',
        'arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'int|null|string',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'array_key_last' => [
      'old' => [
        0 => 'int|null|string',
        'arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'int|null|string',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'array_keys' => [
      'old' => [
        0 => 'list<int|string>',
        'arg' => 'array<array-key, mixed>',
        'search_value=' => 'mixed',
        'strict=' => 'bool',
      ],
      'new' => [
        0 => 'list<int|string>',
        'array' => 'array<array-key, mixed>',
        'filter_value=' => 'mixed',
        'strict=' => 'bool',
      ],
    ],
    'array_map' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'callback' => 'callable[impure]|null',
        '...arrays' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'callback' => 'callable[impure]|null',
        'array' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
    ],
    'array_multisort' => [
      'old' => [
        0 => 'bool',
        '&arr1' => 'array<array-key, mixed>',
        '&sort_order=' => 'array<array-key, mixed>|int',
        '&sort_flags=' => 'array<array-key, mixed>|int',
        '&...arr2=' => 'array<array-key, mixed>|int',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        '&...rest=' => 'array<array-key, mixed>|int',
      ],
    ],
    'array_pad' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arg' => 'array<array-key, mixed>',
        'pad_size' => 'int',
        'pad_value' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        'length' => 'int',
        'value' => 'mixed',
      ],
    ],
    'array_pop' => [
      'old' => [
        0 => 'mixed',
        '&stack' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'array_product' => [
      'old' => [
        0 => 'float|int',
        'arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'float|int',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'array_push' => [
      'old' => [
        0 => 'int',
        '&stack' => 'array<array-key, mixed>',
        '...vars=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        '&array' => 'array<array-key, mixed>',
        '...values=' => 'mixed',
      ],
    ],
    'array_rand' => [
      'old' => [
        0 => 'array<int, int|string>|int|string',
        'arg' => 'non-empty-array<array-key, mixed>',
        'num_req=' => 'int',
      ],
      'new' => [
        0 => 'array<int, int|string>|int|string',
        'array' => 'non-empty-array<array-key, mixed>',
        'num=' => 'int',
      ],
    ],
    'array_reduce' => [
      'old' => [
        0 => 'mixed',
        'arg' => 'array<array-key, mixed>',
        'callback' => 'callable[impure](mixed, mixed):mixed',
        'initial=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure](mixed, mixed):mixed',
        'initial=' => 'mixed',
      ],
    ],
    'array_replace' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        '...replacements=' => 'array<array-key, mixed>',
      ],
    ],
    'array_replace_recursive' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arr1' => 'array<array-key, mixed>',
        '...arrays=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        '...replacements=' => 'array<array-key, mixed>',
      ],
    ],
    'array_reverse' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'input' => 'array<array-key, mixed>',
        'preserve_keys=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        'preserve_keys=' => 'bool',
      ],
    ],
    'array_shift' => [
      'old' => [
        0 => 'mixed|null',
        '&stack' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed|null',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'array_slice' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arg' => 'array<array-key, mixed>',
        'offset' => 'int',
        'length=' => 'int|null',
        'preserve_keys=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        'offset' => 'int',
        'length=' => 'int|null',
        'preserve_keys=' => 'bool',
      ],
    ],
    'array_splice' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        '&arg' => 'array<array-key, mixed>',
        'offset' => 'int',
        'length=' => 'int',
        'replacement=' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        '&array' => 'array<array-key, mixed>',
        'offset' => 'int',
        'length=' => 'int|null',
        'replacement=' => 'array<array-key, mixed>|string',
      ],
    ],
    'array_sum' => [
      'old' => [
        0 => 'float|int',
        'arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'float|int',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'array_unique' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'arg' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'array_unshift' => [
      'old' => [
        0 => 'int',
        '&stack' => 'array<array-key, mixed>',
        '...vars=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        '&array' => 'array<array-key, mixed>',
        '...values=' => 'mixed',
      ],
    ],
    'array_values' => [
      'old' => [
        0 => 'list<mixed>',
        'arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'list<mixed>',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'array_walk' => [
      'old' => [
        0 => 'bool',
        '&input' => 'array<array-key, mixed>',
        'funcname' => 'callable[impure]',
        'userdata=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure]',
        'arg=' => 'mixed',
      ],
    ],
    'array_walk_recursive' => [
      'old' => [
        0 => 'bool',
        '&input' => 'array<array-key, mixed>',
        'funcname' => 'callable[impure]',
        'userdata=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure]',
        'arg=' => 'mixed',
      ],
    ],
    'arrayiterator::asort' => [
      'old' => [
        0 => 'true',
      ],
      'new' => [
        0 => 'true',
        'flags=' => 'int',
      ],
    ],
    'arrayiterator::ksort' => [
      'old' => [
        0 => 'true',
      ],
      'new' => [
        0 => 'true',
        'flags=' => 'int',
      ],
    ],
    'arrayiterator::offsetexists' => [
      'old' => [
        0 => 'bool',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'int|string',
      ],
    ],
    'arrayiterator::offsetget' => [
      'old' => [
        0 => 'mixed',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'int|string',
      ],
    ],
    'arrayiterator::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|null|string',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'key' => 'int|null|string',
        'value' => 'mixed',
      ],
    ],
    'arrayiterator::offsetunset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'int|string',
      ],
    ],
    'arrayiterator::seek' => [
      'old' => [
        0 => 'void',
        'position' => 'int',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'int',
      ],
    ],
    'arrayiterator::uasort' => [
      'old' => [
        0 => 'true',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'arrayiterator::uksort' => [
      'old' => [
        0 => 'true',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'arrayiterator::unserialize' => [
      'old' => [
        0 => 'void',
        'serialized' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'arrayobject::__construct' => [
      'old' => [
        0 => 'void',
        'input=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
        'iterator_class=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'array=' => 'array<array-key, mixed>|object',
        'flags=' => 'int',
        'iteratorClass=' => 'class-string',
      ],
    ],
    'arrayobject::asort' => [
      'old' => [
        0 => 'true',
      ],
      'new' => [
        0 => 'true',
        'flags=' => 'int',
      ],
    ],
    'arrayobject::exchangearray' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'input' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'array' => 'array<array-key, mixed>|object',
      ],
    ],
    'arrayobject::ksort' => [
      'old' => [
        0 => 'true',
      ],
      'new' => [
        0 => 'true',
        'flags=' => 'int',
      ],
    ],
    'arrayobject::offsetexists' => [
      'old' => [
        0 => 'bool',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'int|string',
      ],
    ],
    'arrayobject::offsetget' => [
      'old' => [
        0 => 'mixed|null',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'mixed|null',
        'key' => 'int|string',
      ],
    ],
    'arrayobject::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|null|string',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'key' => 'int|null|string',
        'value' => 'mixed',
      ],
    ],
    'arrayobject::offsetunset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'int|string',
      ],
    ],
    'arrayobject::uasort' => [
      'old' => [
        0 => 'true',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'arrayobject::uksort' => [
      'old' => [
        0 => 'true',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'arrayobject::unserialize' => [
      'old' => [
        0 => 'void',
        'serialized' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'arsort' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
        'sort_flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'asin' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'asinh' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'asort' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
        'sort_flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'assert_options' => [
      'old' => [
        0 => 'false|mixed',
        'what' => 'int',
        'value=' => 'mixed',
      ],
      'new' => [
        0 => 'false|mixed',
        'option' => 'int',
        'value=' => 'mixed',
      ],
    ],
    'atan' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'atanh' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'base64_decode' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'strict=' => 'false',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'strict=' => 'false',
      ],
    ],
    'base64_encode' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'base_convert' => [
      'old' => [
        0 => 'string',
        'number' => 'string',
        'frombase' => 'int',
        'tobase' => 'int',
      ],
      'new' => [
        0 => 'string',
        'num' => 'string',
        'from_base' => 'int',
        'to_base' => 'int',
      ],
    ],
    'bcadd' => [
      'old' => [
        0 => 'numeric-string',
        'left_operand' => 'numeric-string',
        'right_operand' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num1' => 'numeric-string',
        'num2' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bccomp' => [
      'old' => [
        0 => 'int',
        'left_operand' => 'numeric-string',
        'right_operand' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'numeric-string',
        'num2' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bcdiv' => [
      'old' => [
        0 => 'numeric-string',
        'left_operand' => 'numeric-string',
        'right_operand' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num1' => 'numeric-string',
        'num2' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bcmod' => [
      'old' => [
        0 => 'numeric-string',
        'left_operand' => 'numeric-string',
        'right_operand' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num1' => 'numeric-string',
        'num2' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bcmul' => [
      'old' => [
        0 => 'numeric-string',
        'left_operand' => 'numeric-string',
        'right_operand' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num1' => 'numeric-string',
        'num2' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bcpow' => [
      'old' => [
        0 => 'numeric-string',
        'x' => 'numeric-string',
        'y' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num' => 'numeric-string',
        'exponent' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bcpowmod' => [
      'old' => [
        0 => 'false|numeric-string',
        'x' => 'numeric-string',
        'y' => 'numeric-string',
        'mod' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num' => 'numeric-string',
        'exponent' => 'numeric-string',
        'modulus' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bcscale' => [
      'old' => [
        0 => 'int',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'scale=' => 'int|null',
      ],
    ],
    'bcsqrt' => [
      'old' => [
        0 => 'numeric-string',
        'operand' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bcsub' => [
      'old' => [
        0 => 'numeric-string',
        'left_operand' => 'numeric-string',
        'right_operand' => 'numeric-string',
        'scale=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num1' => 'numeric-string',
        'num2' => 'numeric-string',
        'scale=' => 'int|null',
      ],
    ],
    'bin2hex' => [
      'old' => [
        0 => 'string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'bind_textdomain_codeset' => [
      'old' => [
        0 => 'false|string',
        'domain' => 'string',
        'codeset' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'domain' => 'string',
        'codeset' => 'null|string',
      ],
    ],
    'bindec' => [
      'old' => [
        0 => 'float|int',
        'binary_number' => 'string',
      ],
      'new' => [
        0 => 'float|int',
        'binary_string' => 'string',
      ],
    ],
    'bindtextdomain' => [
      'old' => [
        0 => 'false|string',
        'domain_name' => 'string',
        'dir' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'domain' => 'string',
        'directory' => 'null|string',
      ],
    ],
    'boolval' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'bzclose' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'bz' => 'resource',
      ],
    ],
    'bzcompress' => [
      'old' => [
        0 => 'int|string',
        'source' => 'string',
        'blocksize=' => 'int',
        'workfactor=' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'data' => 'string',
        'block_size=' => 'int',
        'work_factor=' => 'int',
      ],
    ],
    'bzdecompress' => [
      'old' => [
        0 => 'false|int|string',
        'source' => 'string',
        'small=' => 'int',
      ],
      'new' => [
        0 => 'false|int|string',
        'data' => 'string',
        'use_less_memory=' => 'bool',
      ],
    ],
    'bzflush' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'bz' => 'resource',
      ],
    ],
    'bzwrite' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'bz' => 'resource',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'cachingiterator::offsetexists' => [
      'old' => [
        0 => 'bool',
        'index' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
      ],
    ],
    'cachingiterator::offsetget' => [
      'old' => [
        0 => 'mixed',
        'index' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'string',
      ],
    ],
    'cachingiterator::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'string',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'key' => 'string',
        'value' => 'mixed',
      ],
    ],
    'cachingiterator::offsetunset' => [
      'old' => [
        0 => 'void',
        'index' => 'string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'string',
      ],
    ],
    'cal_from_jd' => [
      'old' => [
        0 => 'array{abbrevdayname: string, abbrevmonth: string, date: string, day: int, dayname: string, dow: int, month: int, monthname: string, year: int}',
        'jd' => 'int',
        'calendar' => 'int',
      ],
      'new' => [
        0 => 'array{abbrevdayname: string, abbrevmonth: string, date: string, day: int, dayname: string, dow: int, month: int, monthname: string, year: int}',
        'julian_day' => 'int',
        'calendar' => 'int',
      ],
    ],
    'call_user_func' => [
      'old' => [
        0 => 'false|mixed',
        'function_name' => 'callable[impure]',
        '...parameters=' => 'mixed',
      ],
      'new' => [
        0 => 'false|mixed',
        'callback' => 'callable[impure]',
        '...args=' => 'mixed',
      ],
    ],
    'call_user_func_array' => [
      'old' => [
        0 => 'false|mixed',
        'function_name' => 'callable[impure]',
        'parameters' => 'list<mixed>',
      ],
      'new' => [
        0 => 'false|mixed',
        'callback' => 'callable[impure]',
        'args' => 'list<mixed>',
      ],
    ],
    'ceil' => [
      'old' => [
        0 => 'float',
        'number' => 'float|int',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float|int',
      ],
    ],
    'checkdnsrr' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'type=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'hostname' => 'string',
        'type=' => 'string',
      ],
    ],
    'chmod' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'permissions' => 'int',
      ],
    ],
    'chop' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'character_mask=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'characters=' => 'string',
      ],
    ],
    'chunk_split' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'chunklen=' => 'int',
        'ending=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'length=' => 'int',
        'separator=' => 'string',
      ],
    ],
    'class_alias' => [
      'old' => [
        0 => 'bool',
        'user_class_name' => 'string',
        'alias_name' => 'string',
        'autoload=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'class' => 'string',
        'alias' => 'string',
        'autoload=' => 'bool',
      ],
    ],
    'class_exists' => [
      'old' => [
        0 => 'bool',
        'classname' => 'string',
        'autoload=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'class' => 'string',
        'autoload=' => 'bool',
      ],
    ],
    'class_implements' => [
      'old' => [
        0 => 'array<interface-string, interface-string>|false',
        'what' => 'object|string',
        'autoload=' => 'bool',
      ],
      'new' => [
        0 => 'array<interface-string, interface-string>|false',
        'object_or_class' => 'object|string',
        'autoload=' => 'bool',
      ],
    ],
    'class_parents' => [
      'old' => [
        0 => 'array<class-string, class-string>|false',
        'instance' => 'object|string',
        'autoload=' => 'bool',
      ],
      'new' => [
        0 => 'array<class-string, class-string>|false',
        'object_or_class' => 'object|string',
        'autoload=' => 'bool',
      ],
    ],
    'class_uses' => [
      'old' => [
        0 => 'array<trait-string, trait-string>|false',
        'what' => 'object|string',
        'autoload=' => 'bool',
      ],
      'new' => [
        0 => 'array<trait-string, trait-string>|false',
        'object_or_class' => 'object|string',
        'autoload=' => 'bool',
      ],
    ],
    'closure::bind' => [
      'old' => [
        0 => 'Closure[impure]|null',
        'closure' => 'Closure[impure]',
        'newthis' => 'null|object',
        'newscope=' => 'null|object|string',
      ],
      'new' => [
        0 => 'Closure[impure]|null',
        'closure' => 'Closure[impure]',
        'newThis' => 'null|object',
        'newScope=' => 'null|object|string',
      ],
    ],
    'closure::bindto' => [
      'old' => [
        0 => 'Closure[impure]|null',
        'newthis' => 'null|object',
        'newscope=' => 'null|object|string',
      ],
      'new' => [
        0 => 'Closure[impure]|null',
        'newThis' => 'null|object',
        'newScope=' => 'null|object|string',
      ],
    ],
    'closure::call' => [
      'old' => [
        0 => 'mixed',
        'newthis' => 'object',
        '...parameters=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'newThis' => 'object',
        '...args=' => 'mixed',
      ],
    ],
    'closure::fromcallable' => [
      'old' => [
        0 => 'Closure[impure]',
        'callable' => 'callable[impure]',
      ],
      'new' => [
        0 => 'Closure[impure]',
        'callback' => 'callable[impure]',
      ],
    ],
    'collator::__construct' => [
      'old' => [
        0 => 'void',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'void',
        'locale' => 'string',
      ],
    ],
    'collator::asort' => [
      'old' => [
        0 => 'bool',
        '&arr' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'collator::compare' => [
      'old' => [
        0 => 'false|int',
        'arg1' => 'string',
        'arg2' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'collator::create' => [
      'old' => [
        0 => 'Collator|null',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'Collator|null',
        'locale' => 'string',
      ],
    ],
    'collator::getattribute' => [
      'old' => [
        0 => 'false|int',
        'arg1' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'attribute' => 'int',
      ],
    ],
    'collator::getlocale' => [
      'old' => [
        0 => 'false|string',
        'arg1' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'type' => 'int',
      ],
    ],
    'collator::getsortkey' => [
      'old' => [
        0 => 'false|string',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'collator::getstrength' => [
      'old' => [
        0 => 'false|int',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'collator::setattribute' => [
      'old' => [
        0 => 'bool',
        'arg1' => 'int',
        'arg2' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'attribute' => 'int',
        'value' => 'int',
      ],
    ],
    'collator::setstrength' => [
      'old' => [
        0 => 'bool',
        'arg1' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'strength' => 'int',
      ],
    ],
    'collator::sort' => [
      'old' => [
        0 => 'bool',
        '&arr' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'collator::sortwithsortkeys' => [
      'old' => [
        0 => 'bool',
        '&arr' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'collator_asort' => [
      'old' => [
        0 => 'bool',
        'object' => 'collator',
        '&arr' => 'array<array-key, mixed>',
        'sort_flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'collator',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'collator_compare' => [
      'old' => [
        0 => 'false|int',
        'object' => 'collator',
        'arg1' => 'string',
        'arg2' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'object' => 'collator',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'collator_create' => [
      'old' => [
        0 => 'Collator|null',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'Collator|null',
        'locale' => 'string',
      ],
    ],
    'collator_get_attribute' => [
      'old' => [
        0 => 'false|int',
        'object' => 'collator',
        'arg1' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'object' => 'collator',
        'attribute' => 'int',
      ],
    ],
    'collator_get_locale' => [
      'old' => [
        0 => 'false|string',
        'object' => 'collator',
        'arg1' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'object' => 'collator',
        'type' => 'int',
      ],
    ],
    'collator_get_sort_key' => [
      'old' => [
        0 => 'false|string',
        'object' => 'collator',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'object' => 'collator',
        'string' => 'string',
      ],
    ],
    'collator_get_strength' => [
      'old' => [
        0 => 'false|int',
        'object' => 'collator',
      ],
      'new' => [
        0 => 'int',
        'object' => 'collator',
      ],
    ],
    'collator_set_attribute' => [
      'old' => [
        0 => 'bool',
        'object' => 'collator',
        'arg1' => 'int',
        'arg2' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'collator',
        'attribute' => 'int',
        'value' => 'int',
      ],
    ],
    'collator_set_strength' => [
      'old' => [
        0 => 'bool',
        'object' => 'collator',
        'arg1' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'collator',
        'strength' => 'int',
      ],
    ],
    'collator_sort' => [
      'old' => [
        0 => 'bool',
        'object' => 'collator',
        '&arr' => 'array<array-key, mixed>',
        'sort_flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'collator',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'collator_sort_with_sort_keys' => [
      'old' => [
        0 => 'bool',
        'coll' => 'collator',
        '&arr' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'collator',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'com_load_typelib' => [
      'old' => [
        0 => 'bool',
        'typelib_name' => 'string',
        'case_insensitive=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'typelib_name' => 'string',
        'case_insensitive=' => 'true',
      ],
    ],
    'compact' => [
      'old' => [
        0 => 'array<string, mixed>',
        '...var_names' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'array<string, mixed>',
        'var_name' => 'array<array-key, mixed>|string',
        '...var_names=' => 'array<array-key, mixed>|string',
      ],
    ],
    'constant' => [
      'old' => [
        0 => 'mixed',
        'const_name' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'name' => 'string',
      ],
    ],
    'convert_uudecode' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'convert_uuencode' => [
      'old' => [
        0 => 'string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'copy' => [
      'old' => [
        0 => 'bool',
        'source_file' => 'string',
        'destination_file' => 'string',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'from' => 'string',
        'to' => 'string',
        'context=' => 'null|resource',
      ],
    ],
    'cos' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'cosh' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'count' => [
      'old' => [
        0 => 'int<0, max>',
        'var' => 'Countable|SimpleXMLElement|array<array-key, mixed>',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'int<0, max>',
        'value' => 'Countable|array<array-key, mixed>',
        'mode=' => 'int',
      ],
    ],
    'count_chars' => [
      'old' => [
        0 => 'array<int, int>|false',
        'input' => 'string',
        'mode=' => '0|1|2',
      ],
      'new' => [
        0 => 'array<int, int>',
        'string' => 'string',
        'mode=' => '0|1|2',
      ],
    ],
    'count_chars\'1' => [
      'old' => [
        0 => 'false|string',
        'input' => 'string',
        'mode=' => '3|4',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'mode=' => '3|4',
      ],
    ],
    'crc32' => [
      'old' => [
        0 => 'int',
        'str' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string' => 'string',
      ],
    ],
    'crypt' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'salt=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'salt' => 'string',
      ],
    ],
    'curl_close' => [
      'old' => [
        0 => 'void',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_copy_handle' => [
      'old' => [
        0 => 'false|resource',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'CurlHandle|false',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_errno' => [
      'old' => [
        0 => 'int',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_error' => [
      'old' => [
        0 => 'string',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_escape' => [
      'old' => [
        0 => 'false|string',
        'ch' => 'resource',
        'str' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'handle' => 'CurlHandle',
        'string' => 'string',
      ],
    ],
    'curl_exec' => [
      'old' => [
        0 => 'bool|string',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'bool|string',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_file_create' => [
      'old' => [
        0 => 'CURLFile',
        'filename' => 'string',
        'mimetype=' => 'string',
        'postname=' => 'string',
      ],
      'new' => [
        0 => 'CURLFile',
        'filename' => 'string',
        'mime_type=' => 'null|string',
        'posted_filename=' => 'null|string',
      ],
    ],
    'curl_getinfo' => [
      'old' => [
        0 => 'mixed',
        'ch' => 'resource',
        'option=' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'handle' => 'CurlHandle',
        'option=' => 'int|null',
      ],
    ],
    'curl_init' => [
      'old' => [
        0 => 'false|resource',
        'url=' => 'string',
      ],
      'new' => [
        0 => 'CurlHandle|false',
        'url=' => 'null|string',
      ],
    ],
    'curl_multi_add_handle' => [
      'old' => [
        0 => 'int',
        'mh' => 'resource',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'multi_handle' => 'CurlMultiHandle',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_multi_close' => [
      'old' => [
        0 => 'void',
        'mh' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'multi_handle' => 'CurlMultiHandle',
      ],
    ],
    'curl_multi_errno' => [
      'old' => [
        0 => 'false|int',
        'mh' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'multi_handle' => 'CurlMultiHandle',
      ],
    ],
    'curl_multi_exec' => [
      'old' => [
        0 => 'int',
        'mh' => 'resource',
        '&w still_running=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'multi_handle' => 'CurlMultiHandle',
        '&w still_running' => 'int',
      ],
    ],
    'curl_multi_getcontent' => [
      'old' => [
        0 => 'string',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'null|string',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_multi_info_read' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'mh' => 'resource',
        '&w msgs_in_queue=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'multi_handle' => 'CurlMultiHandle',
        '&w queued_messages=' => 'int',
      ],
    ],
    'curl_multi_init' => [
      'old' => [
        0 => 'resource',
      ],
      'new' => [
        0 => 'CurlMultiHandle',
      ],
    ],
    'curl_multi_remove_handle' => [
      'old' => [
        0 => 'int',
        'mh' => 'resource',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'multi_handle' => 'CurlMultiHandle',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_multi_select' => [
      'old' => [
        0 => 'int',
        'mh' => 'resource',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'int',
        'multi_handle' => 'CurlMultiHandle',
        'timeout=' => 'float',
      ],
    ],
    'curl_multi_setopt' => [
      'old' => [
        0 => 'bool',
        'sh' => 'resource',
        'option' => 'int',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'multi_handle' => 'CurlMultiHandle',
        'option' => 'int',
        'value' => 'mixed',
      ],
    ],
    'curl_multi_strerror' => [
      'old' => [
        0 => 'null|string',
        'errornum' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'error_code' => 'int',
      ],
    ],
    'curl_pause' => [
      'old' => [
        0 => 'int',
        'ch' => 'resource',
        'bitmask' => 'int',
      ],
      'new' => [
        0 => 'int',
        'handle' => 'CurlHandle',
        'flags' => 'int',
      ],
    ],
    'curl_reset' => [
      'old' => [
        0 => 'void',
        'ch' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'handle' => 'CurlHandle',
      ],
    ],
    'curl_setopt' => [
      'old' => [
        0 => 'bool',
        'ch' => 'resource',
        'option' => 'int',
        'value' => 'callable[impure]|mixed',
      ],
      'new' => [
        0 => 'bool',
        'handle' => 'CurlHandle',
        'option' => 'int',
        'value' => 'callable[impure]|mixed',
      ],
    ],
    'curl_setopt_array' => [
      'old' => [
        0 => 'bool',
        'ch' => 'resource',
        'options' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'handle' => 'CurlHandle',
        'options' => 'array<array-key, mixed>',
      ],
    ],
    'curl_share_close' => [
      'old' => [
        0 => 'void',
        'sh' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'share_handle' => 'CurlShareHandle',
      ],
    ],
    'curl_share_errno' => [
      'old' => [
        0 => 'false|int',
        'sh' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'share_handle' => 'CurlShareHandle',
      ],
    ],
    'curl_share_init' => [
      'old' => [
        0 => 'resource',
      ],
      'new' => [
        0 => 'CurlShareHandle',
      ],
    ],
    'curl_share_setopt' => [
      'old' => [
        0 => 'bool',
        'sh' => 'resource',
        'option' => 'int',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'share_handle' => 'CurlShareHandle',
        'option' => 'int',
        'value' => 'mixed',
      ],
    ],
    'curl_share_strerror' => [
      'old' => [
        0 => 'null|string',
        'errornum' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'error_code' => 'int',
      ],
    ],
    'curl_strerror' => [
      'old' => [
        0 => 'null|string',
        'errornum' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'error_code' => 'int',
      ],
    ],
    'curl_unescape' => [
      'old' => [
        0 => 'false|string',
        'ch' => 'resource',
        'str' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'handle' => 'CurlHandle',
        'string' => 'string',
      ],
    ],
    'curl_version' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'version=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
      ],
    ],
    'curlfile::__construct' => [
      'old' => [
        0 => 'void',
        'filename' => 'string',
        'mimetype=' => 'string',
        'postname=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'filename' => 'string',
        'mime_type=' => 'null|string',
        'posted_filename=' => 'null|string',
      ],
    ],
    'curlfile::setmimetype' => [
      'old' => [
        0 => 'void',
        'name' => 'string',
      ],
      'new' => [
        0 => 'void',
        'mime_type' => 'string',
      ],
    ],
    'curlfile::setpostfilename' => [
      'old' => [
        0 => 'void',
        'name' => 'string',
      ],
      'new' => [
        0 => 'void',
        'posted_filename' => 'string',
      ],
    ],
    'current' => [
      'old' => [
        0 => 'false|mixed',
        'arg' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'false|mixed',
        'array' => 'array<array-key, mixed>|object',
      ],
    ],
    'date' => [
      'old' => [
        0 => 'string',
        'format' => 'string',
        'timestamp=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'format' => 'string',
        'timestamp=' => 'int|null',
      ],
    ],
    'date_add' => [
      'old' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'interval' => 'DateInterval',
      ],
      'new' => [
        0 => 'DateTime',
        'object' => 'DateTime',
        'interval' => 'DateInterval',
      ],
    ],
    'date_create' => [
      'old' => [
        0 => 'DateTime|false',
        'time=' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
      'new' => [
        0 => 'DateTime|false',
        'datetime=' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
    ],
    'date_create_from_format' => [
      'old' => [
        0 => 'DateTime|false',
        'format' => 'string',
        'time' => 'string',
        'object=' => 'DateTimeZone|null',
      ],
      'new' => [
        0 => 'DateTime|false',
        'format' => 'string',
        'datetime' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
    ],
    'date_create_immutable' => [
      'old' => [
        0 => 'DateTimeImmutable|false',
        'time=' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
      'new' => [
        0 => 'DateTimeImmutable|false',
        'datetime=' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
    ],
    'date_create_immutable_from_format' => [
      'old' => [
        0 => 'DateTimeImmutable|false',
        'format' => 'string',
        'time' => 'string',
        'object=' => 'DateTimeZone|null',
      ],
      'new' => [
        0 => 'DateTimeImmutable|false',
        'format' => 'string',
        'datetime' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
    ],
    'date_date_set' => [
      'old' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'year' => 'int',
        'month' => 'int',
        'day' => 'int',
      ],
      'new' => [
        0 => 'DateTime',
        'object' => 'DateTime',
        'year' => 'int',
        'month' => 'int',
        'day' => 'int',
      ],
    ],
    'date_default_timezone_set' => [
      'old' => [
        0 => 'bool',
        'timezone_identifier' => 'non-empty-string',
      ],
      'new' => [
        0 => 'bool',
        'timezoneId' => 'non-empty-string',
      ],
    ],
    'date_diff' => [
      'old' => [
        0 => 'DateInterval|false',
        'object' => 'DateTimeInterface',
        'object2' => 'DateTimeInterface',
        'absolute=' => 'bool',
      ],
      'new' => [
        0 => 'DateInterval',
        'baseObject' => 'DateTimeInterface',
        'targetObject' => 'DateTimeInterface',
        'absolute=' => 'bool',
      ],
    ],
    'date_format' => [
      'old' => [
        0 => 'false|string',
        'object' => 'DateTimeInterface',
        'format' => 'string',
      ],
      'new' => [
        0 => 'string',
        'object' => 'DateTimeInterface',
        'format' => 'string',
      ],
    ],
    'date_interval_create_from_date_string' => [
      'old' => [
        0 => 'DateInterval|false',
        'time' => 'string',
      ],
      'new' => [
        0 => 'DateInterval|false',
        'datetime' => 'string',
      ],
    ],
    'date_isodate_set' => [
      'old' => [
        0 => 'DateTime',
        'object' => 'DateTime',
        'year' => 'int',
        'week' => 'int',
        'day=' => 'int',
      ],
      'new' => [
        0 => 'DateTime',
        'object' => 'DateTime',
        'year' => 'int',
        'week' => 'int',
        'dayOfWeek=' => 'int',
      ],
    ],
    'date_modify' => [
      'old' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'modify' => 'string',
      ],
      'new' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'modifier' => 'string',
      ],
    ],
    'date_offset_get' => [
      'old' => [
        0 => 'false|int',
        'object' => 'DateTimeInterface',
      ],
      'new' => [
        0 => 'int',
        'object' => 'DateTimeInterface',
      ],
    ],
    'date_parse' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'date' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'datetime' => 'string',
      ],
    ],
    'date_parse_from_format' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'format' => 'string',
        'date' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'format' => 'string',
        'datetime' => 'string',
      ],
    ],
    'date_sub' => [
      'old' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'interval' => 'DateInterval',
      ],
      'new' => [
        0 => 'DateTime',
        'object' => 'DateTime',
        'interval' => 'DateInterval',
      ],
    ],
    'date_sun_info' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'time' => 'int',
        'latitude' => 'float',
        'longitude' => 'float',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'timestamp' => 'int',
        'latitude' => 'float',
        'longitude' => 'float',
      ],
    ],
    'date_sunrise' => [
      'old' => [
        0 => 'false|float|int|string',
        'time' => 'int',
        'format=' => 'int',
        'latitude=' => 'float',
        'longitude=' => 'float',
        'zenith=' => 'float',
        'gmt_offset=' => 'float',
      ],
      'new' => [
        0 => 'false|float|int|string',
        'timestamp' => 'int',
        'returnFormat=' => 'int',
        'latitude=' => 'float|null',
        'longitude=' => 'float|null',
        'zenith=' => 'float|null',
        'utcOffset=' => 'float|null',
      ],
    ],
    'date_sunset' => [
      'old' => [
        0 => 'false|float|int|string',
        'time' => 'int',
        'format=' => 'int',
        'latitude=' => 'float',
        'longitude=' => 'float',
        'zenith=' => 'float',
        'gmt_offset=' => 'float',
      ],
      'new' => [
        0 => 'false|float|int|string',
        'timestamp' => 'int',
        'returnFormat=' => 'int',
        'latitude=' => 'float|null',
        'longitude=' => 'float|null',
        'zenith=' => 'float|null',
        'utcOffset=' => 'float|null',
      ],
    ],
    'date_time_set' => [
      'old' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'hour' => 'int',
        'minute' => 'int',
        'second=' => 'int',
        'microseconds=' => 'int',
      ],
      'new' => [
        0 => 'DateTime',
        'object' => 'DateTime',
        'hour' => 'int',
        'minute' => 'int',
        'second=' => 'int',
        'microsecond=' => 'int',
      ],
    ],
    'date_timestamp_set' => [
      'old' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'unixtimestamp' => 'int',
      ],
      'new' => [
        0 => 'DateTime',
        'object' => 'DateTime',
        'timestamp' => 'int',
      ],
    ],
    'date_timezone_set' => [
      'old' => [
        0 => 'DateTime|false',
        'object' => 'DateTime',
        'timezone' => 'DateTimeZone',
      ],
      'new' => [
        0 => 'DateTime',
        'object' => 'DateTime',
        'timezone' => 'DateTimeZone',
      ],
    ],
    'datefmt_create' => [
      'old' => [
        0 => 'IntlDateFormatter|null',
        'locale' => 'null|string',
        'date_type' => 'int',
        'time_type' => 'int',
        'timezone_str=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'string',
      ],
      'new' => [
        0 => 'IntlDateFormatter|null',
        'locale' => 'null|string',
        'dateType' => 'int',
        'timeType' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
    ],
    'datefmt_format' => [
      'old' => [
        0 => 'false|string',
        'args=' => 'IntlDateFormatter',
        'array=' => 'DateTime|IntlCalendar|array<array-key, mixed>|int',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'IntlDateFormatter',
        'datetime' => 'DateTime|IntlCalendar|array<array-key, mixed>|int',
      ],
    ],
    'datefmt_format_object' => [
      'old' => [
        0 => 'false|string',
        'object' => 'object',
        'format=' => 'mixed',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'false|string',
        'datetime' => 'object',
        'format=' => 'mixed',
        'locale=' => 'null|string',
      ],
    ],
    'datefmt_get_calendar' => [
      'old' => [
        0 => 'false|int',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'false|int',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_get_calendar_object' => [
      'old' => [
        0 => 'IntlCalendar|false|null',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'IntlCalendar|false|null',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_get_datetype' => [
      'old' => [
        0 => 'int',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'int',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_get_error_code' => [
      'old' => [
        0 => 'int',
        'nf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'int',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_get_error_message' => [
      'old' => [
        0 => 'string',
        'coll' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'string',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_get_locale' => [
      'old' => [
        0 => 'false|string',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'IntlDateFormatter',
        'type=' => 'int',
      ],
    ],
    'datefmt_get_pattern' => [
      'old' => [
        0 => 'string',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'string',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_get_timetype' => [
      'old' => [
        0 => 'int',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'int',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_get_timezone' => [
      'old' => [
        0 => 'IntlTimeZone|false',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'IntlTimeZone|false',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_get_timezone_id' => [
      'old' => [
        0 => 'false|string',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_is_lenient' => [
      'old' => [
        0 => 'bool',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'IntlDateFormatter',
      ],
    ],
    'datefmt_localtime' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'formatter' => 'IntlDateFormatter',
        'string' => 'string',
        '&position=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'formatter' => 'IntlDateFormatter',
        'string' => 'string',
        '&offset=' => 'int',
      ],
    ],
    'datefmt_parse' => [
      'old' => [
        0 => 'false|float|int',
        'formatter' => 'IntlDateFormatter',
        'string' => 'string',
        '&position=' => 'int',
      ],
      'new' => [
        0 => 'false|float|int',
        'formatter' => 'IntlDateFormatter',
        'string' => 'string',
        '&offset=' => 'int',
      ],
    ],
    'datefmt_set_calendar' => [
      'old' => [
        0 => 'bool',
        'mf' => 'IntlDateFormatter',
        'calendar' => 'IntlCalendar|int|null',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'IntlDateFormatter',
        'calendar' => 'IntlCalendar|int|null',
      ],
    ],
    'datefmt_set_lenient' => [
      'old' => [
        0 => 'void',
        'mf' => 'IntlDateFormatter',
      ],
      'new' => [
        0 => 'void',
        'formatter' => 'IntlDateFormatter',
        'lenient' => 'bool',
      ],
    ],
    'datefmt_set_pattern' => [
      'old' => [
        0 => 'bool',
        'mf' => 'IntlDateFormatter',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'IntlDateFormatter',
        'pattern' => 'string',
      ],
    ],
    'datefmt_set_timezone' => [
      'old' => [
        0 => 'false|null',
        'mf' => 'IntlDateFormatter',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
      'new' => [
        0 => 'false|null',
        'formatter' => 'IntlDateFormatter',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
    ],
    'dateinterval::__construct' => [
      'old' => [
        0 => 'void',
        'interval_spec' => 'string',
      ],
      'new' => [
        0 => 'void',
        'duration' => 'string',
      ],
    ],
    'dateinterval::createfromdatestring' => [
      'old' => [
        0 => 'DateInterval|false',
        'time' => 'string',
      ],
      'new' => [
        0 => 'DateInterval|false',
        'datetime' => 'string',
      ],
    ],
    'dateperiod::__construct' => [
      'old' => [
        0 => 'void',
        'start' => 'DateTimeInterface',
        'interval' => 'DateInterval',
        'end' => 'int',
      ],
      'new' => [
        0 => 'void',
        'start' => 'DateTimeInterface',
        'interval=' => 'DateInterval',
        'end=' => 'int',
        'options=' => 'int',
      ],
    ],
    'datetime::__construct' => [
      'old' => [
        0 => 'void',
        'time=' => 'string',
        'timezone=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'datetime=' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
    ],
    'datetime::createfromformat' => [
      'old' => [
        0 => 'false|static',
        'format' => 'string',
        'time' => 'string',
        'object=' => 'DateTimeZone|null',
      ],
      'new' => [
        0 => 'false|static',
        'format' => 'string',
        'datetime' => 'string',
        'timezone=' => 'DateTimeZone|null',
      ],
    ],
    'datetime::createfromimmutable' => [
      'old' => [
        0 => 'static',
        'DateTimeImmutable' => 'DateTimeImmutable',
      ],
      'new' => [
        0 => 'static',
        'object' => 'DateTimeImmutable',
      ],
    ],
    'datetime::diff' => [
      'old' => [
        0 => 'DateInterval',
        'object' => 'DateTimeInterface',
        'absolute=' => 'bool',
      ],
      'new' => [
        0 => 'DateInterval',
        'targetObject' => 'DateTimeInterface',
        'absolute=' => 'bool',
      ],
    ],
    'datetime::format' => [
      'old' => [
        0 => 'false|string',
        'format' => 'string',
      ],
      'new' => [
        0 => 'string',
        'format' => 'string',
      ],
    ],
    'datetime::gettimestamp' => [
      'old' => [
        0 => 'false|int',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'datetime::modify' => [
      'old' => [
        0 => 'false|static',
        'modify' => 'string',
      ],
      'new' => [
        0 => 'false|static',
        'modifier' => 'string',
      ],
    ],
    'datetime::setisodate' => [
      'old' => [
        0 => 'static',
        'year' => 'int',
        'week' => 'int',
        'day=' => 'int',
      ],
      'new' => [
        0 => 'static',
        'year' => 'int',
        'week' => 'int',
        'dayOfWeek=' => 'int',
      ],
    ],
    'datetime::settime' => [
      'old' => [
        0 => 'static',
        'hour' => 'int',
        'minute' => 'int',
        'second=' => 'int',
        'microseconds=' => 'int',
      ],
      'new' => [
        0 => 'static',
        'hour' => 'int',
        'minute' => 'int',
        'second=' => 'int',
        'microsecond=' => 'int',
      ],
    ],
    'datetime::settimestamp' => [
      'old' => [
        0 => 'static',
        'unixtimestamp' => 'int',
      ],
      'new' => [
        0 => 'static',
        'timestamp' => 'int',
      ],
    ],
    'datetimeinterface::diff' => [
      'old' => [
        0 => 'DateInterval',
        'object' => 'DateTimeInterface',
        'absolute=' => 'bool',
      ],
      'new' => [
        0 => 'DateInterval',
        'targetObject' => 'DateTimeInterface',
        'absolute=' => 'bool',
      ],
    ],
    'datetimeinterface::gettimestamp' => [
      'old' => [
        0 => 'false|int',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'datetimezone::getoffset' => [
      'old' => [
        0 => 'false|int',
        'object' => 'DateTimeInterface',
      ],
      'new' => [
        0 => 'int',
        'datetime' => 'DateTimeInterface',
      ],
    ],
    'datetimezone::gettransitions' => [
      'old' => [
        0 => 'false|list<array{abbr: string, isdst: bool, offset: int, time: string, ts: int}>',
        'timestamp_begin=' => 'int',
        'timestamp_end=' => 'int',
      ],
      'new' => [
        0 => 'false|list<array{abbr: string, isdst: bool, offset: int, time: string, ts: int}>',
        'timestampBegin=' => 'int',
        'timestampEnd=' => 'int',
      ],
    ],
    'datetimezone::listidentifiers' => [
      'old' => [
        0 => 'false|list<string>',
        'what=' => 'int',
        'country=' => 'null|string',
      ],
      'new' => [
        0 => 'list<string>',
        'timezoneGroup=' => 'int',
        'countryCode=' => 'null|string',
      ],
    ],
    'db2_autocommit' => [
      'old' => [
        0 => '0|1|bool',
        'connection' => 'resource',
        'value=' => '0|1',
      ],
      'new' => [
        0 => '0|1|bool',
        'connection' => 'resource',
        'value=' => '0|1|null',
      ],
    ],
    'db2_fetch_array' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stmt' => 'resource',
        'row_number=' => 'int|null',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'stmt' => 'resource',
        'row_number=' => 'int',
      ],
    ],
    'db2_fetch_assoc' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stmt' => 'resource',
        'row_number=' => 'int|null',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'stmt' => 'resource',
        'row_number=' => 'int',
      ],
    ],
    'db2_fetch_both' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stmt' => 'resource',
        'row_number=' => 'int|null',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'stmt' => 'resource',
        'row_number=' => 'int',
      ],
    ],
    'db2_fetch_object' => [
      'old' => [
        0 => 'false|stdClass',
        'stmt' => 'resource',
        'row_number=' => 'int|null',
      ],
      'new' => [
        0 => 'false|stdClass',
        'stmt' => 'resource',
        'row_number=' => 'int',
      ],
    ],
    'db2_fetch_row' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'resource',
        'row_number=' => 'int|null',
      ],
      'new' => [
        0 => 'bool',
        'stmt' => 'resource',
        'row_number=' => 'int',
      ],
    ],
    'db2_pclose' => [
      'old' => [
        0 => 'bool',
        'resource' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
      ],
    ],
    'dba_close' => [
      'old' => [
        0 => 'void',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'dba' => 'resource',
      ],
    ],
    'dba_delete' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'dba' => 'resource',
      ],
    ],
    'dba_exists' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'dba' => 'resource',
      ],
    ],
    'dba_fetch' => [
      'old' => [
        0 => 'false|string',
        'key' => 'array<array-key, mixed>|string',
        'skip' => 'int',
        'handle=' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'array<array-key, mixed>|string',
        'skip' => 'int',
        'dba=' => 'resource',
      ],
    ],
    'dba_firstkey' => [
      'old' => [
        0 => 'false|string',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'dba' => 'resource',
      ],
    ],
    'dba_insert' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'value' => 'string',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'value' => 'string',
        'dba' => 'resource',
      ],
    ],
    'dba_nextkey' => [
      'old' => [
        0 => 'false|string',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'dba' => 'resource',
      ],
    ],
    'dba_open' => [
      'old' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handlername=' => 'string',
        '...handler_parameters=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'string',
        '...handler_params=' => 'string',
      ],
    ],
    'dba_optimize' => [
      'old' => [
        0 => 'bool',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'dba' => 'resource',
      ],
    ],
    'dba_popen' => [
      'old' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handlername=' => 'string',
        '...handler_parameters=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'path' => 'string',
        'mode' => 'string',
        'handler=' => 'string',
        '...handler_params=' => 'string',
      ],
    ],
    'dba_replace' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'value' => 'string',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|string',
        'value' => 'string',
        'dba' => 'resource',
      ],
    ],
    'dba_sync' => [
      'old' => [
        0 => 'bool',
        'handle' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'dba' => 'resource',
      ],
    ],
    'dcgettext' => [
      'old' => [
        0 => 'string',
        'domain_name' => 'string',
        'msgid' => 'string',
        'category' => 'int',
      ],
      'new' => [
        0 => 'string',
        'domain' => 'string',
        'message' => 'string',
        'category' => 'int',
      ],
    ],
    'dcngettext' => [
      'old' => [
        0 => 'string',
        'domain' => 'string',
        'msgid1' => 'string',
        'msgid2' => 'string',
        'count' => 'int',
        'category' => 'int',
      ],
      'new' => [
        0 => 'string',
        'domain' => 'string',
        'singular' => 'string',
        'plural' => 'string',
        'count' => 'int',
        'category' => 'int',
      ],
    ],
    'decbin' => [
      'old' => [
        0 => 'non-empty-string',
        'decimal_number' => 'int',
      ],
      'new' => [
        0 => 'non-empty-string',
        'num' => 'int',
      ],
    ],
    'dechex' => [
      'old' => [
        0 => 'non-empty-string',
        'decimal_number' => 'int',
      ],
      'new' => [
        0 => 'non-empty-string',
        'num' => 'int',
      ],
    ],
    'decoct' => [
      'old' => [
        0 => 'non-empty-string',
        'decimal_number' => 'int',
      ],
      'new' => [
        0 => 'non-empty-string',
        'num' => 'int',
      ],
    ],
    'deflate_add' => [
      'old' => [
        0 => 'false|string',
        'resource' => 'resource',
        'add' => 'string',
        'flush_behavior=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'context' => 'DeflateContext',
        'data' => 'string',
        'flush_mode=' => 'int',
      ],
    ],
    'deflate_init' => [
      'old' => [
        0 => 'false|resource',
        'encoding' => 'int',
        'level=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'DeflateContext|false',
        'encoding' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'deg2rad' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'dgettext' => [
      'old' => [
        0 => 'string',
        'domain_name' => 'string',
        'msgid' => 'string',
      ],
      'new' => [
        0 => 'string',
        'domain' => 'string',
        'message' => 'string',
      ],
    ],
    'dir' => [
      'old' => [
        0 => 'Directory|false',
        'directory' => 'string',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'Directory|false',
        'directory' => 'string',
        'context=' => 'null|resource',
      ],
    ],
    'directory::close' => [
      'old' => [
        0 => 'void',
        'dir_handle=' => 'resource',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'directory::read' => [
      'old' => [
        0 => 'false|string',
        'dir_handle=' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
      ],
    ],
    'directory::rewind' => [
      'old' => [
        0 => 'void',
        'dir_handle=' => 'resource',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'directoryiterator::__construct' => [
      'old' => [
        0 => 'void',
        'path' => 'string',
      ],
      'new' => [
        0 => 'void',
        'directory' => 'string',
      ],
    ],
    'directoryiterator::getfileinfo' => [
      'old' => [
        0 => 'SplFileInfo',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo',
        'class=' => 'class-string|null',
      ],
    ],
    'directoryiterator::getpathinfo' => [
      'old' => [
        0 => 'SplFileInfo|null',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo|null',
        'class=' => 'class-string|null',
      ],
    ],
    'directoryiterator::openfile' => [
      'old' => [
        0 => 'SplFileObject',
        'open_mode=' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'SplFileObject',
        'mode=' => 'string',
        'useIncludePath=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'directoryiterator::seek' => [
      'old' => [
        0 => 'void',
        'position' => 'int',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'int',
      ],
    ],
    'directoryiterator::setfileclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'directoryiterator::setinfoclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'disk_free_space' => [
      'old' => [
        0 => 'false|float',
        'path' => 'string',
      ],
      'new' => [
        0 => 'false|float',
        'directory' => 'string',
      ],
    ],
    'disk_total_space' => [
      'old' => [
        0 => 'false|float',
        'path' => 'string',
      ],
      'new' => [
        0 => 'false|float',
        'directory' => 'string',
      ],
    ],
    'diskfreespace' => [
      'old' => [
        0 => 'false|float',
        'path' => 'string',
      ],
      'new' => [
        0 => 'false|float',
        'directory' => 'string',
      ],
    ],
    'dngettext' => [
      'old' => [
        0 => 'string',
        'domain' => 'string',
        'msgid1' => 'string',
        'msgid2' => 'string',
        'count' => 'int',
      ],
      'new' => [
        0 => 'string',
        'domain' => 'string',
        'singular' => 'string',
        'plural' => 'string',
        'count' => 'int',
      ],
    ],
    'dns_check_record' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'type=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'hostname' => 'string',
        'type=' => 'string',
      ],
    ],
    'dns_get_mx' => [
      'old' => [
        0 => 'bool',
        'hostname' => 'string',
        '&w mxhosts' => 'array<array-key, mixed>',
        '&w weight=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'hostname' => 'string',
        '&w hosts' => 'array<array-key, mixed>',
        '&w weights=' => 'array<array-key, mixed>',
      ],
    ],
    'dns_get_record' => [
      'old' => [
        0 => 'false|list<array<array-key, mixed>>',
        'hostname' => 'string',
        'type=' => 'int',
        '&w authns=' => 'array<array-key, mixed>|null',
        '&w addtl=' => 'array<array-key, mixed>|null',
        'raw=' => 'bool',
      ],
      'new' => [
        0 => 'false|list<array<array-key, mixed>>',
        'hostname' => 'string',
        'type=' => 'int',
        '&w authoritative_name_servers=' => 'array<array-key, mixed>',
        '&w additional_records=' => 'array<array-key, mixed>',
        'raw=' => 'bool',
      ],
    ],
    'dom_import_simplexml' => [
      'old' => [
        0 => 'DOMElement|null',
        'node' => 'SimpleXMLElement',
      ],
      'new' => [
        0 => 'DOMElement',
        'node' => 'SimpleXMLElement',
      ],
    ],
    'domattr::insertbefore' => [
      'old' => [
        0 => 'DOMNode|false',
        'newChild' => 'DOMNode',
        'refChild=' => 'DOMNode|null',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'node' => 'DOMNode',
        'child=' => 'DOMNode|null',
      ],
    ],
    'domattr::isdefaultnamespace' => [
      'old' => [
        0 => 'bool',
        'namespaceURI' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'namespace' => 'string',
      ],
    ],
    'domattr::issamenode' => [
      'old' => [
        0 => 'bool',
        'other' => 'DOMNode',
      ],
      'new' => [
        0 => 'bool',
        'otherNode' => 'DOMNode',
      ],
    ],
    'domattr::lookupprefix' => [
      'old' => [
        0 => 'null|string',
        'namespaceURI' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'namespace' => 'string',
      ],
    ],
    'domattr::removechild' => [
      'old' => [
        0 => 'DOMNode|false',
        'oldChild' => 'DOMNode',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'child' => 'DOMNode',
      ],
    ],
    'domattr::replacechild' => [
      'old' => [
        0 => 'DOMNode|false',
        'newChild' => 'DOMNode',
        'oldChild' => 'DOMNode',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'node' => 'DOMNode',
        'child' => 'DOMNode',
      ],
    ],
    'domcdatasection::__construct' => [
      'old' => [
        0 => 'void',
        'value' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'domcharacterdata::appenddata' => [
      'old' => [
        0 => 'true',
        'arg' => 'string',
      ],
      'new' => [
        0 => 'true',
        'data' => 'string',
      ],
    ],
    'domcharacterdata::insertdata' => [
      'old' => [
        0 => 'bool',
        'offset' => 'int',
        'arg' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'offset' => 'int',
        'data' => 'string',
      ],
    ],
    'domcharacterdata::replacedata' => [
      'old' => [
        0 => 'bool',
        'offset' => 'int',
        'count' => 'int',
        'arg' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'offset' => 'int',
        'count' => 'int',
        'data' => 'string',
      ],
    ],
    'domcomment::__construct' => [
      'old' => [
        0 => 'void',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data=' => 'string',
      ],
    ],
    'domdocument::createattribute' => [
      'old' => [
        0 => 'DOMAttr|false',
        'name' => 'string',
      ],
      'new' => [
        0 => 'DOMAttr|false',
        'localName' => 'string',
      ],
    ],
    'domdocument::createattributens' => [
      'old' => [
        0 => 'DOMAttr|false',
        'namespaceURI' => 'null|string',
        'qualifiedName' => 'string',
      ],
      'new' => [
        0 => 'DOMAttr|false',
        'namespace' => 'null|string',
        'qualifiedName' => 'string',
      ],
    ],
    'domdocument::createelement' => [
      'old' => [
        0 => 'DOMElement|false',
        'tagName' => 'string',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'DOMElement|false',
        'localName' => 'string',
        'value=' => 'string',
      ],
    ],
    'domdocument::createelementns' => [
      'old' => [
        0 => 'DOMElement|false',
        'namespaceURI' => 'null|string',
        'qualifiedName' => 'string',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'DOMElement|false',
        'namespace' => 'null|string',
        'qualifiedName' => 'string',
        'value=' => 'string',
      ],
    ],
    'domdocument::getelementsbytagname' => [
      'old' => [
        0 => 'DOMNodeList',
        'tagName' => 'string',
      ],
      'new' => [
        0 => 'DOMNodeList',
        'qualifiedName' => 'string',
      ],
    ],
    'domdocument::getelementsbytagnamens' => [
      'old' => [
        0 => 'DOMNodeList',
        'namespaceURI' => 'string',
        'localName' => 'string',
      ],
      'new' => [
        0 => 'DOMNodeList',
        'namespace' => 'null|string',
        'localName' => 'string',
      ],
    ],
    'domdocument::importnode' => [
      'old' => [
        0 => 'DOMNode|false',
        'importedNode' => 'DOMNode',
        'deep=' => 'bool',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'node' => 'DOMNode',
        'deep=' => 'bool',
      ],
    ],
    'domdocument::load' => [
      'old' => [
        0 => 'DOMDocument|bool',
        'source' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'options=' => 'int',
      ],
    ],
    'domdocument::loadhtml' => [
      'old' => [
        0 => 'DOMDocument|bool',
        'source' => 'non-empty-string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'source' => 'non-empty-string',
        'options=' => 'int',
      ],
    ],
    'domdocument::loadhtmlfile' => [
      'old' => [
        0 => 'DOMDocument|bool',
        'source' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'options=' => 'int',
      ],
    ],
    'domdocument::loadxml' => [
      'old' => [
        0 => 'DOMDocument|bool',
        'source' => 'non-empty-string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'source' => 'non-empty-string',
        'options=' => 'int',
      ],
    ],
    'domdocument::save' => [
      'old' => [
        0 => 'false|int',
        'file' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'filename' => 'string',
        'options=' => 'int',
      ],
    ],
    'domdocument::savehtml' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'false|string',
        'node=' => 'DOMNode|null',
      ],
    ],
    'domdocument::savehtmlfile' => [
      'old' => [
        0 => 'false|int',
        'file' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'filename' => 'string',
      ],
    ],
    'domdocument::schemavalidate' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'flags=' => 'int',
      ],
    ],
    'domdocument::schemavalidatesource' => [
      'old' => [
        0 => 'bool',
        'source' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'source' => 'string',
        'flags=' => 'int',
      ],
    ],
    'domelement::__construct' => [
      'old' => [
        0 => 'void',
        'name' => 'string',
        'value=' => 'null|string',
        'uri=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'qualifiedName' => 'string',
        'value=' => 'null|string',
        'namespace=' => 'string',
      ],
    ],
    'domelement::getattribute' => [
      'old' => [
        0 => 'string',
        'name' => 'string',
      ],
      'new' => [
        0 => 'string',
        'qualifiedName' => 'string',
      ],
    ],
    'domelement::getattributenode' => [
      'old' => [
        0 => 'DOMAttr',
        'name' => 'string',
      ],
      'new' => [
        0 => 'DOMAttr',
        'qualifiedName' => 'string',
      ],
    ],
    'domelement::getattributenodens' => [
      'old' => [
        0 => 'DOMAttr',
        'namespaceURI' => 'null|string',
        'localName' => 'string',
      ],
      'new' => [
        0 => 'DOMAttr',
        'namespace' => 'null|string',
        'localName' => 'string',
      ],
    ],
    'domelement::getattributens' => [
      'old' => [
        0 => 'string',
        'namespaceURI' => 'null|string',
        'localName' => 'string',
      ],
      'new' => [
        0 => 'string',
        'namespace' => 'null|string',
        'localName' => 'string',
      ],
    ],
    'domelement::getelementsbytagname' => [
      'old' => [
        0 => 'DOMNodeList',
        'name' => 'string',
      ],
      'new' => [
        0 => 'DOMNodeList',
        'qualifiedName' => 'string',
      ],
    ],
    'domelement::getelementsbytagnamens' => [
      'old' => [
        0 => 'DOMNodeList',
        'namespaceURI' => 'null|string',
        'localName' => 'string',
      ],
      'new' => [
        0 => 'DOMNodeList',
        'namespace' => 'null|string',
        'localName' => 'string',
      ],
    ],
    'domelement::hasattribute' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'qualifiedName' => 'string',
      ],
    ],
    'domelement::hasattributens' => [
      'old' => [
        0 => 'bool',
        'namespaceURI' => 'null|string',
        'localName' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'namespace' => 'null|string',
        'localName' => 'string',
      ],
    ],
    'domelement::removeattribute' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'qualifiedName' => 'string',
      ],
    ],
    'domelement::removeattributenode' => [
      'old' => [
        0 => 'DOMAttr|false',
        'oldAttr' => 'DOMAttr',
      ],
      'new' => [
        0 => 'DOMAttr|false',
        'attr' => 'DOMAttr',
      ],
    ],
    'domelement::removeattributens' => [
      'old' => [
        0 => 'void',
        'namespaceURI' => 'null|string',
        'localName' => 'string',
      ],
      'new' => [
        0 => 'void',
        'namespace' => 'null|string',
        'localName' => 'string',
      ],
    ],
    'domelement::setattribute' => [
      'old' => [
        0 => 'DOMAttr|false',
        'name' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'DOMAttr|false',
        'qualifiedName' => 'string',
        'value' => 'string',
      ],
    ],
    'domelement::setattributenode' => [
      'old' => [
        0 => 'DOMAttr|null',
        'newAttr' => 'DOMAttr',
      ],
      'new' => [
        0 => 'DOMAttr|null',
        'attr' => 'DOMAttr',
      ],
    ],
    'domelement::setattributenodens' => [
      'old' => [
        0 => 'DOMAttr',
        'newAttr' => 'DOMAttr',
      ],
      'new' => [
        0 => 'DOMAttr',
        'attr' => 'DOMAttr',
      ],
    ],
    'domelement::setattributens' => [
      'old' => [
        0 => 'void',
        'namespaceURI' => 'null|string',
        'qualifiedName' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'void',
        'namespace' => 'null|string',
        'qualifiedName' => 'string',
        'value' => 'string',
      ],
    ],
    'domelement::setidattribute' => [
      'old' => [
        0 => 'void',
        'name' => 'string',
        'isId' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'qualifiedName' => 'string',
        'isId' => 'bool',
      ],
    ],
    'domelement::setidattributens' => [
      'old' => [
        0 => 'void',
        'namespaceURI' => 'string',
        'localName' => 'string',
        'isId' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'namespace' => 'string',
        'qualifiedName' => 'string',
        'isId' => 'bool',
      ],
    ],
    'domimplementation::createdocument' => [
      'old' => [
        0 => 'DOMDocument|false',
        'namespaceURI' => 'string',
        'qualifiedName' => 'string',
        'docType=' => 'DOMDocumentType',
      ],
      'new' => [
        0 => 'DOMDocument|false',
        'namespace=' => 'null|string',
        'qualifiedName=' => 'string',
        'doctype=' => 'DOMDocumentType|null',
      ],
    ],
    'domimplementation::createdocumenttype' => [
      'old' => [
        0 => 'DOMDocumentType|false',
        'qualifiedName' => 'string',
        'publicId' => 'string',
        'systemId' => 'string',
      ],
      'new' => [
        0 => 'DOMDocumentType|false',
        'qualifiedName' => 'string',
        'publicId=' => 'string',
        'systemId=' => 'string',
      ],
    ],
    'domimplementation::hasfeature' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'feature' => 'string',
        'version' => 'string',
      ],
    ],
    'domnamednodemap::getnameditem' => [
      'old' => [
        0 => 'DOMNode|null',
        'name' => 'string',
      ],
      'new' => [
        0 => 'DOMNode|null',
        'qualifiedName' => 'string',
      ],
    ],
    'domnamednodemap::getnameditemns' => [
      'old' => [
        0 => 'DOMNode|null',
        'namespaceURI=' => 'null|string',
        'localName=' => 'string',
      ],
      'new' => [
        0 => 'DOMNode|null',
        'namespace' => 'null|string',
        'localName' => 'string',
      ],
    ],
    'domnamednodemap::item' => [
      'old' => [
        0 => 'DOMNode|null',
        'index=' => 'int',
      ],
      'new' => [
        0 => 'DOMNode|null',
        'index' => 'int',
      ],
    ],
    'domnode::appendchild' => [
      'old' => [
        0 => 'DOMNode|false',
        'newChild' => 'DOMNode',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'node' => 'DOMNode',
      ],
    ],
    'domnode::c14n' => [
      'old' => [
        0 => 'false|string',
        'exclusive=' => 'bool',
        'with_comments=' => 'bool',
        'xpath=' => 'array<array-key, mixed>|null',
        'ns_prefixes=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'false|string',
        'exclusive=' => 'bool',
        'withComments=' => 'bool',
        'xpath=' => 'array<array-key, mixed>|null',
        'nsPrefixes=' => 'array<array-key, mixed>|null',
      ],
    ],
    'domnode::c14nfile' => [
      'old' => [
        0 => 'false|int',
        'uri' => 'string',
        'exclusive=' => 'bool',
        'with_comments=' => 'bool',
        'xpath=' => 'array<array-key, mixed>|null',
        'ns_prefixes=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'false|int',
        'uri' => 'string',
        'exclusive=' => 'bool',
        'withComments=' => 'bool',
        'xpath=' => 'array<array-key, mixed>|null',
        'nsPrefixes=' => 'array<array-key, mixed>|null',
      ],
    ],
    'domnode::insertbefore' => [
      'old' => [
        0 => 'DOMNode|false',
        'newChild' => 'DOMNode',
        'refChild=' => 'DOMNode|null',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'node' => 'DOMNode',
        'child=' => 'DOMNode|null',
      ],
    ],
    'domnode::isdefaultnamespace' => [
      'old' => [
        0 => 'bool',
        'namespaceURI' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'namespace' => 'string',
      ],
    ],
    'domnode::issamenode' => [
      'old' => [
        0 => 'bool',
        'other' => 'DOMNode',
      ],
      'new' => [
        0 => 'bool',
        'otherNode' => 'DOMNode',
      ],
    ],
    'domnode::lookupprefix' => [
      'old' => [
        0 => 'null|string',
        'namespaceURI' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'namespace' => 'string',
      ],
    ],
    'domnode::removechild' => [
      'old' => [
        0 => 'DOMNode|false',
        'oldChild' => 'DOMNode',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'child' => 'DOMNode',
      ],
    ],
    'domnode::replacechild' => [
      'old' => [
        0 => 'DOMNode|false',
        'newChild' => 'DOMNode',
        'oldChild' => 'DOMNode',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'node' => 'DOMNode',
        'child' => 'DOMNode',
      ],
    ],
    'domtext::__construct' => [
      'old' => [
        0 => 'void',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data=' => 'string',
      ],
    ],
    'domxpath::evaluate' => [
      'old' => [
        0 => 'mixed',
        'expr' => 'string',
        'context=' => 'DOMNode|null',
        'registerNodeNS=' => 'bool',
      ],
      'new' => [
        0 => 'mixed',
        'expression' => 'string',
        'contextNode=' => 'DOMNode|null',
        'registerNodeNS=' => 'bool',
      ],
    ],
    'domxpath::query' => [
      'old' => [
        0 => 'DOMNodeList|false',
        'expr' => 'string',
        'context=' => 'DOMNode|null',
        'registerNodeNS=' => 'bool',
      ],
      'new' => [
        0 => 'DOMNodeList|false',
        'expression' => 'string',
        'contextNode=' => 'DOMNode|null',
        'registerNodeNS=' => 'bool',
      ],
    ],
    'domxpath::registernamespace' => [
      'old' => [
        0 => 'bool',
        'prefix' => 'string',
        'uri' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'prefix' => 'string',
        'namespace' => 'string',
      ],
    ],
    'domxpath::registerphpfunctions' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'void',
        'restrict=' => 'array<array-key, mixed>|null|string',
      ],
    ],
    'doubleval' => [
      'old' => [
        0 => 'float',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'float',
        'value' => 'mixed',
      ],
    ],
    'easter_date' => [
      'old' => [
        0 => 'int',
        'year=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'year=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'easter_days' => [
      'old' => [
        0 => 'int',
        'year=' => 'int',
        'method=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'year=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'enchant_broker_describe' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'broker' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'broker' => 'EnchantBroker',
      ],
    ],
    'enchant_broker_dict_exists' => [
      'old' => [
        0 => 'bool',
        'broker' => 'resource',
        'tag' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'broker' => 'EnchantBroker',
        'tag' => 'string',
      ],
    ],
    'enchant_broker_free' => [
      'old' => [
        0 => 'bool',
        'broker' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'broker' => 'EnchantBroker',
      ],
    ],
    'enchant_broker_free_dict' => [
      'old' => [
        0 => 'bool',
        'dict' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'EnchantDictionary',
      ],
    ],
    'enchant_broker_get_dict_path' => [
      'old' => [
        0 => 'false|string',
        'broker' => 'resource',
        'name' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'broker' => 'EnchantBroker',
        'type' => 'int',
      ],
    ],
    'enchant_broker_get_error' => [
      'old' => [
        0 => 'false|string',
        'broker' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'broker' => 'EnchantBroker',
      ],
    ],
    'enchant_broker_init' => [
      'old' => [
        0 => 'false|resource',
      ],
      'new' => [
        0 => 'EnchantBroker|false',
      ],
    ],
    'enchant_broker_list_dicts' => [
      'old' => [
        0 => 'array<int, array{lang_tag: string, provider_desc: string, provider_file: string, provider_name: string}>|false',
        'broker' => 'resource',
      ],
      'new' => [
        0 => 'array<int, array{lang_tag: string, provider_desc: string, provider_file: string, provider_name: string}>',
        'broker' => 'EnchantBroker',
      ],
    ],
    'enchant_broker_request_dict' => [
      'old' => [
        0 => 'false|resource',
        'broker' => 'resource',
        'tag' => 'string',
      ],
      'new' => [
        0 => 'EnchantDictionary|false',
        'broker' => 'EnchantBroker',
        'tag' => 'string',
      ],
    ],
    'enchant_broker_request_pwl_dict' => [
      'old' => [
        0 => 'false|resource',
        'broker' => 'resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'EnchantDictionary|false',
        'broker' => 'EnchantBroker',
        'filename' => 'string',
      ],
    ],
    'enchant_broker_set_dict_path' => [
      'old' => [
        0 => 'bool',
        'broker' => 'resource',
        'name' => 'int',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'broker' => 'EnchantBroker',
        'type' => 'int',
        'path' => 'string',
      ],
    ],
    'enchant_broker_set_ordering' => [
      'old' => [
        0 => 'bool',
        'broker' => 'resource',
        'tag' => 'string',
        'ordering' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'broker' => 'EnchantBroker',
        'tag' => 'string',
        'ordering' => 'string',
      ],
    ],
    'enchant_dict_add_to_personal' => [
      'old' => [
        0 => 'void',
        'dict' => 'resource',
        'word' => 'string',
      ],
      'new' => [
        0 => 'void',
        'dictionary' => 'EnchantDictionary',
        'word' => 'string',
      ],
    ],
    'enchant_dict_add_to_session' => [
      'old' => [
        0 => 'void',
        'dict' => 'resource',
        'word' => 'string',
      ],
      'new' => [
        0 => 'void',
        'dictionary' => 'EnchantDictionary',
        'word' => 'string',
      ],
    ],
    'enchant_dict_check' => [
      'old' => [
        0 => 'bool',
        'dict' => 'resource',
        'word' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'EnchantDictionary',
        'word' => 'string',
      ],
    ],
    'enchant_dict_describe' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'dict' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'dictionary' => 'EnchantDictionary',
      ],
    ],
    'enchant_dict_get_error' => [
      'old' => [
        0 => 'false|string',
        'dict' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'dictionary' => 'EnchantDictionary',
      ],
    ],
    'enchant_dict_is_in_session' => [
      'old' => [
        0 => 'bool',
        'dict' => 'resource',
        'word' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'EnchantDictionary',
        'word' => 'string',
      ],
    ],
    'enchant_dict_quick_check' => [
      'old' => [
        0 => 'bool',
        'dict' => 'resource',
        'word' => 'string',
        '&w suggestions=' => 'array<int, string>',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'EnchantDictionary',
        'word' => 'string',
        '&w suggestions=' => 'array<int, string>',
      ],
    ],
    'enchant_dict_store_replacement' => [
      'old' => [
        0 => 'void',
        'dict' => 'resource',
        'mis' => 'string',
        'cor' => 'string',
      ],
      'new' => [
        0 => 'void',
        'dictionary' => 'EnchantDictionary',
        'misspelled' => 'string',
        'correct' => 'string',
      ],
    ],
    'enchant_dict_suggest' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'dict' => 'resource',
        'word' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'dictionary' => 'EnchantDictionary',
        'word' => 'string',
      ],
    ],
    'end' => [
      'old' => [
        0 => 'false|mixed',
        '&r arg' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'false|mixed',
        '&r array' => 'array<array-key, mixed>|object',
      ],
    ],
    'error_log' => [
      'old' => [
        0 => 'bool',
        'message' => 'string',
        'message_type=' => 'int',
        'destination=' => 'string',
        'extra_headers=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'message' => 'string',
        'message_type=' => 'int',
        'destination=' => 'null|string',
        'additional_headers=' => 'null|string',
      ],
    ],
    'error_reporting' => [
      'old' => [
        0 => 'int',
        'new_error_level=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'error_level=' => 'int|null',
      ],
    ],
    'errorexception::__construct' => [
      'old' => [
        0 => 'void',
        'message=' => 'string',
        'code=' => 'int',
        'severity=' => 'int',
        'filename=' => 'string',
        'lineno=' => 'int',
        'previous=' => 'Throwable|null',
      ],
      'new' => [
        0 => 'void',
        'message=' => 'string',
        'code=' => 'int',
        'severity=' => 'int',
        'filename=' => 'null|string',
        'line=' => 'int|null',
        'previous=' => 'Throwable|null',
      ],
    ],
    'evcheck::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evcheck::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evchild::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evchild::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evembed::__construct' => [
      'old' => [
        0 => 'void',
        'other' => 'object',
        'callback=' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'other' => 'EvLoop',
        'callback' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
    ],
    'evembed::createstopped' => [
      'old' => [
        0 => 'EvEmbed',
        'other' => 'object',
        'callback=' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
      'new' => [
        0 => 'EvEmbed',
        'other' => 'EvLoop',
        'callback' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
    ],
    'evembed::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evembed::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evembed::set' => [
      'old' => [
        0 => 'void',
        'other' => 'object',
      ],
      'new' => [
        0 => 'void',
        'other' => 'EvLoop',
      ],
    ],
    'event::set' => [
      'old' => [
        0 => 'bool',
        'base' => 'EventBase',
        'fd' => 'mixed',
        'what=' => 'int',
        'cb=' => 'callable[impure]',
        'arg=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'base' => 'EventBase',
        'fd' => 'mixed',
        'what=' => 'int',
        'cb=' => 'callable[impure]|null',
        'arg=' => 'mixed',
      ],
    ],
    'eventbase::__construct' => [
      'old' => [
        0 => 'void',
        'cfg=' => 'EventConfig',
      ],
      'new' => [
        0 => 'void',
        'cfg=' => 'EventConfig|null',
      ],
    ],
    'eventbase::dispatch' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'eventbuffer::lock' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'void',
        'at_front' => 'bool',
      ],
    ],
    'eventbuffer::pullup' => [
      'old' => [
        0 => 'string',
        'size' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'size' => 'int',
      ],
    ],
    'eventbuffer::readline' => [
      'old' => [
        0 => 'string',
        'eol_style' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'eol_style' => 'int',
      ],
    ],
    'eventbuffer::search' => [
      'old' => [
        0 => 'mixed',
        'what' => 'string',
        'start=' => 'int',
        'end=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'what' => 'string',
        'start=' => 'int',
        'end=' => 'int',
      ],
    ],
    'eventbuffer::searcheol' => [
      'old' => [
        0 => 'mixed',
        'start=' => 'int',
        'eol_style=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'start=' => 'int',
        'eol_style=' => 'int',
      ],
    ],
    'eventbuffer::unlock' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
        'at_front' => 'bool',
      ],
    ],
    'eventbufferevent::__construct' => [
      'old' => [
        0 => 'void',
        'base' => 'EventBase',
        'socket=' => 'mixed',
        'options=' => 'int',
        'readcb=' => 'callable[impure]',
        'writecb=' => 'callable[impure]',
        'eventcb=' => 'callable[impure]',
      ],
      'new' => [
        0 => 'void',
        'base' => 'EventBase',
        'socket=' => 'mixed',
        'options=' => 'int',
        'readcb=' => 'callable[impure]|null',
        'writecb=' => 'callable[impure]|null',
        'eventcb=' => 'callable[impure]|null',
        'arg=' => 'mixed',
      ],
    ],
    'eventbufferevent::connecthost' => [
      'old' => [
        0 => 'bool',
        'dns_base' => 'EventDnsBase',
        'hostname' => 'string',
        'port' => 'int',
        'family=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dns_base' => 'EventDnsBase|null',
        'hostname' => 'string',
        'port' => 'int',
        'family=' => 'int',
      ],
    ],
    'eventbufferevent::read' => [
      'old' => [
        0 => 'string',
        'size' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'size' => 'int',
      ],
    ],
    'eventbufferevent::setcallbacks' => [
      'old' => [
        0 => 'void',
        'readcb' => 'callable[impure]',
        'writecb' => 'callable[impure]',
        'eventcb' => 'callable[impure]',
        'arg=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'readcb' => 'callable[impure]|null',
        'writecb' => 'callable[impure]|null',
        'eventcb' => 'callable[impure]|null',
        'arg=' => 'string',
      ],
    ],
    'eventdnsbase::setsearchndots' => [
      'old' => [
        0 => 'bool',
        'ndots' => 'int',
      ],
      'new' => [
        0 => 'void',
        'ndots' => 'int',
      ],
    ],
    'eventhttp::bind' => [
      'old' => [
        0 => 'void',
        'address' => 'string',
        'port' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'address' => 'string',
        'port' => 'int',
      ],
    ],
    'eventhttp::setcallback' => [
      'old' => [
        0 => 'void',
        'path' => 'string',
        'cb' => 'string',
        'arg=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'path' => 'string',
        'cb' => 'callable[impure]',
        'arg=' => 'string',
      ],
    ],
    'eventhttp::setdefaultcallback' => [
      'old' => [
        0 => 'void',
        'cb' => 'string',
        'arg=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'cb' => 'callable[impure]',
        'arg=' => 'string',
      ],
    ],
    'eventhttpconnection::__construct' => [
      'old' => [
        0 => 'void',
        'base' => 'EventBase',
        'dns_base' => 'EventDnsBase',
        'address' => 'string',
        'port' => 'int',
        'ctx' => 'EventSslContext',
      ],
      'new' => [
        0 => 'void',
        'base' => 'EventBase',
        'dns_base' => 'EventDnsBase|null',
        'address' => 'string',
        'port' => 'int',
        'ctx=' => 'EventSslContext|null',
      ],
    ],
    'eventhttpconnection::makerequest' => [
      'old' => [
        0 => 'bool',
        'req' => 'EventHttpRequest',
        'type' => 'int',
        'uri' => 'string',
      ],
      'new' => [
        0 => 'bool|null',
        'req' => 'EventHttpRequest',
        'type' => 'int',
        'uri' => 'string',
      ],
    ],
    'eventhttpconnection::setmaxbodysize' => [
      'old' => [
        0 => 'void',
        'max_size' => 'string',
      ],
      'new' => [
        0 => 'void',
        'max_size' => 'int',
      ],
    ],
    'eventhttpconnection::setmaxheaderssize' => [
      'old' => [
        0 => 'void',
        'max_size' => 'string',
      ],
      'new' => [
        0 => 'void',
        'max_size' => 'int',
      ],
    ],
    'eventhttprequest::findheader' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
        'type' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'key' => 'string',
        'type' => 'int',
      ],
    ],
    'eventhttprequest::getbufferevent' => [
      'old' => [
        0 => 'EventBufferEvent',
      ],
      'new' => [
        0 => 'EventBufferEvent|null',
      ],
    ],
    'eventhttprequest::getcommand' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'eventhttprequest::getconnection' => [
      'old' => [
        0 => 'EventHttpConnection',
      ],
      'new' => [
        0 => 'EventHttpConnection|null',
      ],
    ],
    'eventhttprequest::gethost' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'eventhttprequest::getoutputheaders' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
      ],
    ],
    'eventhttprequest::geturi' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'eventhttprequest::removeheader' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
        'type' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'type' => 'int',
      ],
    ],
    'eventhttprequest::senderror' => [
      'old' => [
        0 => 'void',
        'error' => 'int',
        'reason=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'error' => 'int',
        'reason=' => 'null|string',
      ],
    ],
    'eventhttprequest::sendreply' => [
      'old' => [
        0 => 'void',
        'code' => 'int',
        'reason' => 'string',
        'buf=' => 'EventBuffer',
      ],
      'new' => [
        0 => 'void',
        'code' => 'int',
        'reason' => 'string',
        'buf=' => 'EventBuffer|null',
      ],
    ],
    'eventlistener::getbase' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'EventBase',
      ],
    ],
    'eventlistener::getsocketname' => [
      'old' => [
        0 => 'bool',
        '&w address' => 'string',
        '&w port=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        '&w address' => 'string',
        '&w port' => 'mixed',
      ],
    ],
    'eventlistener::seterrorcallback' => [
      'old' => [
        0 => 'void',
        'cb' => 'string',
      ],
      'new' => [
        0 => 'void',
        'cb' => 'callable[impure]',
      ],
    ],
    'eventsslcontext::__construct' => [
      'old' => [
        0 => 'void',
        'method' => 'string',
        'options' => 'string',
      ],
      'new' => [
        0 => 'void',
        'method' => 'int',
        'options' => 'array<array-key, mixed>',
      ],
    ],
    'eventutil::getlastsocketerrno' => [
      'old' => [
        0 => 'false|int',
        'socket=' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'socket=' => 'Socket|null',
      ],
    ],
    'eventutil::sslrandpoll' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'evfork::__construct' => [
      'old' => [
        0 => 'void',
        'callback' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'loop' => 'EvLoop',
        'callback' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
    ],
    'evfork::createstopped' => [
      'old' => [
        0 => 'EvFork',
        'callback' => 'callable[impure]',
        'data=' => 'string',
        'priority=' => 'string',
      ],
      'new' => [
        0 => 'EvFork',
        'loop' => 'EvLoop',
        'callback' => 'callable[impure]',
        'data=' => 'string',
        'priority=' => 'int',
      ],
    ],
    'evfork::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evfork::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evidle::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evidle::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evio::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evio::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evloop::periodic' => [
      'old' => [
        0 => 'EvPeriodic',
        'offset' => 'float',
        'interval' => 'float',
        'callback' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
      'new' => [
        0 => 'EvPeriodic',
        'offset' => 'float',
        'interval' => 'float',
        'reschedule_cb' => 'callable[impure]',
        'callback' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
    ],
    'evperiodic::__construct' => [
      'old' => [
        0 => 'void',
        'offset' => 'float',
        'interval' => 'string',
        'reschedule_cb' => 'callable[impure]',
        'callback' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'float',
        'interval' => 'float',
        'reschedule_cb' => 'callable[impure]',
        'callback' => 'callable[impure]',
        'data=' => 'mixed',
        'priority=' => 'int',
      ],
    ],
    'evperiodic::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evperiodic::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evperiodic::set' => [
      'old' => [
        0 => 'void',
        'offset' => 'float',
        'interval' => 'float',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'float',
        'interval' => 'float',
        'reschedule_cb=' => 'mixed',
      ],
    ],
    'evprepare::__construct' => [
      'old' => [
        0 => 'void',
        'callback' => 'string',
        'data=' => 'string',
        'priority=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'callback' => 'string',
        'data=' => 'string',
        'priority=' => 'int',
      ],
    ],
    'evprepare::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evprepare::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evsignal::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evsignal::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evstat::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evstat::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evtimer::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'evtimer::keepalive' => [
      'old' => [
        0 => 'void',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'bool',
      ],
    ],
    'evwatcher::getloop' => [
      'old' => [
        0 => 'EvLoop',
      ],
      'new' => [
        0 => 'EvLoop|null',
      ],
    ],
    'exec' => [
      'old' => [
        0 => 'false|string',
        'command' => 'string',
        '&w output=' => 'array<array-key, mixed>',
        '&w return_value=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'command' => 'string',
        '&w output=' => 'array<array-key, mixed>',
        '&w result_code=' => 'int',
      ],
    ],
    'exif_imagetype' => [
      'old' => [
        0 => 'false|int',
        'imagefile' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'filename' => 'string',
      ],
    ],
    'exif_read_data' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'filename' => 'resource|string',
        'sections_needed=' => 'string',
        'sub_arrays=' => 'bool',
        'read_thumbnail=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'file' => 'resource|string',
        'required_sections=' => 'null|string',
        'as_arrays=' => 'bool',
        'read_thumbnail=' => 'bool',
      ],
    ],
    'exif_thumbnail' => [
      'old' => [
        0 => 'false|string',
        'filename' => 'string',
        '&w width=' => 'int',
        '&w height=' => 'int',
        '&w imagetype=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'file' => 'string',
        '&w width=' => 'int',
        '&w height=' => 'int',
        '&w image_type=' => 'int',
      ],
    ],
    'exp' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'explode' => [
      'old' => [
        0 => 'false|list<string>',
        'separator' => 'string',
        'str' => 'string',
        'limit=' => 'int',
      ],
      'new' => [
        0 => 'list<string>',
        'separator' => 'string',
        'string' => 'string',
        'limit=' => 'int',
      ],
    ],
    'expm1' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'extension_loaded' => [
      'old' => [
        0 => 'bool',
        'extension_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'extension' => 'string',
      ],
    ],
    'extract' => [
      'old' => [
        0 => 'int',
        '&arg' => 'array<array-key, mixed>',
        'extract_type=' => 'int',
        'prefix=' => 'string',
      ],
      'new' => [
        0 => 'int',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'prefix=' => 'string',
      ],
    ],
    'fclose' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
      ],
    ],
    'feof' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
      ],
    ],
    'fflush' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
      ],
    ],
    'fgetc' => [
      'old' => [
        0 => 'false|string',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'stream' => 'resource',
      ],
    ],
    'fgetcsv' => [
      'old' => [
        0 => 'array{0?: null|string, ...<int<0, max>, string>}|false',
        'fp' => 'resource',
        'length=' => 'int',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'array{0?: null|string, ...<int<0, max>, string>}|false',
        'stream' => 'resource',
        'length=' => 'int|null',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'fgets' => [
      'old' => [
        0 => 'false|string',
        'fp' => 'resource',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'stream' => 'resource',
        'length=' => 'int|null',
      ],
    ],
    'file_get_contents' => [
      'old' => [
        0 => 'false|string',
        'filename' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'null|resource',
        'offset=' => 'int',
        'maxlen=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'filename' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'null|resource',
        'offset=' => 'int',
        'length=' => 'int|null',
      ],
    ],
    'filesystemiterator::__construct' => [
      'old' => [
        0 => 'void',
        'path' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'directory' => 'string',
        'flags=' => 'int',
      ],
    ],
    'filesystemiterator::getfileinfo' => [
      'old' => [
        0 => 'SplFileInfo',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo',
        'class=' => 'class-string|null',
      ],
    ],
    'filesystemiterator::getpathinfo' => [
      'old' => [
        0 => 'SplFileInfo|null',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo|null',
        'class=' => 'class-string|null',
      ],
    ],
    'filesystemiterator::openfile' => [
      'old' => [
        0 => 'SplFileObject',
        'open_mode=' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'SplFileObject',
        'mode=' => 'string',
        'useIncludePath=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'filesystemiterator::seek' => [
      'old' => [
        0 => 'void',
        'position' => 'int',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'int',
      ],
    ],
    'filesystemiterator::setfileclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'filesystemiterator::setflags' => [
      'old' => [
        0 => 'void',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'flags' => 'int',
      ],
    ],
    'filesystemiterator::setinfoclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'filter_has_var' => [
      'old' => [
        0 => 'bool',
        'type' => '0|1|2|4|5',
        'variable_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'input_type' => '0|1|2|4|5',
        'var_name' => 'string',
      ],
    ],
    'filter_id' => [
      'old' => [
        0 => 'false|int',
        'filtername' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'name' => 'string',
      ],
    ],
    'filter_input' => [
      'old' => [
        0 => 'false|mixed|null',
        'type' => '0|1|2|4|5',
        'variable_name' => 'string',
        'filter=' => 'int',
        'options=' => 'array<array-key, mixed>|int',
      ],
      'new' => [
        0 => 'false|mixed|null',
        'type' => '0|1|2|4|5',
        'var_name' => 'string',
        'filter=' => 'int',
        'options=' => 'array<array-key, mixed>|int',
      ],
    ],
    'filter_input_array' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|null',
        'type' => '0|1|2|4|5',
        'definition=' => 'array<array-key, mixed>|int',
        'add_empty=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|null',
        'type' => '0|1|2|4|5',
        'options=' => 'array<array-key, mixed>|int',
        'add_empty=' => 'bool',
      ],
    ],
    'filter_var' => [
      'old' => [
        0 => 'false|mixed',
        'variable' => 'mixed',
        'filter=' => 'int',
        'options=' => 'array<array-key, mixed>|int',
      ],
      'new' => [
        0 => 'false|mixed',
        'value' => 'mixed',
        'filter=' => 'int',
        'options=' => 'array<array-key, mixed>|int',
      ],
    ],
    'filter_var_array' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|null',
        'data' => 'array<array-key, mixed>',
        'definition=' => 'array<array-key, mixed>|int',
        'add_empty=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|null',
        'array' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>|int',
        'add_empty=' => 'bool',
      ],
    ],
    'finfo::buffer' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'options=' => 'int',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'finfo::file' => [
      'old' => [
        0 => 'false|string',
        'filename' => 'string',
        'options=' => 'int',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'filename' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'finfo::set_flags' => [
      'old' => [
        0 => 'bool',
        'options' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'flags' => 'int',
      ],
    ],
    'finfo_buffer' => [
      'old' => [
        0 => 'false|string',
        'finfo' => 'resource',
        'string' => 'string',
        'options=' => 'int',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'finfo' => 'resource',
        'string' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'finfo_file' => [
      'old' => [
        0 => 'false|string',
        'finfo' => 'resource',
        'filename' => 'string',
        'options=' => 'int',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'finfo' => 'resource',
        'filename' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'finfo_open' => [
      'old' => [
        0 => 'false|resource',
        'options=' => 'int',
        'arg=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'flags=' => 'int',
        'magic_database=' => 'null|string',
      ],
    ],
    'finfo_set_flags' => [
      'old' => [
        0 => 'bool',
        'finfo' => 'resource',
        'options' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'finfo' => 'resource',
        'flags' => 'int',
      ],
    ],
    'floatval' => [
      'old' => [
        0 => 'float',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'float',
        'value' => 'mixed',
      ],
    ],
    'flock' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
        'operation' => 'int',
        '&w wouldblock=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
        'operation' => 'int',
        '&w would_block=' => 'int',
      ],
    ],
    'floor' => [
      'old' => [
        0 => 'float',
        'number' => 'float|int',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float|int',
      ],
    ],
    'fmod' => [
      'old' => [
        0 => 'float',
        'x' => 'float',
        'y' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num1' => 'float',
        'num2' => 'float',
      ],
    ],
    'forward_static_call' => [
      'old' => [
        0 => 'false|mixed',
        'function_name' => 'callable[impure]',
        '...parameters=' => 'mixed',
      ],
      'new' => [
        0 => 'false|mixed',
        'callback' => 'callable[impure]',
        '...args=' => 'mixed',
      ],
    ],
    'forward_static_call_array' => [
      'old' => [
        0 => 'false|mixed',
        'function_name' => 'callable[impure]',
        'parameters' => 'list<mixed>',
      ],
      'new' => [
        0 => 'false|mixed',
        'callback' => 'callable[impure]',
        'args' => 'list<mixed>',
      ],
    ],
    'fpassthru' => [
      'old' => [
        0 => 'int',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
      ],
    ],
    'fprintf' => [
      'old' => [
        0 => 'int',
        'stream' => 'resource',
        'format' => 'string',
        '...args=' => 'float|int|string',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
        'format' => 'string',
        '...values=' => 'float|int|string',
      ],
    ],
    'fputcsv' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape_char=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'stream' => 'resource',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'fputs' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'stream' => 'resource',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'fread' => [
      'old' => [
        0 => 'false|string',
        'fp' => 'resource',
        'length' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'stream' => 'resource',
        'length' => 'int',
      ],
    ],
    'fscanf' => [
      'old' => [
        0 => 'false|list<mixed>',
        'stream' => 'resource',
        'format' => 'string',
      ],
      'new' => [
        0 => 'false|list<mixed>|null',
        'stream' => 'resource',
        'format' => 'string',
      ],
    ],
    'fseek' => [
      'old' => [
        0 => 'int',
        'fp' => 'resource',
        'offset' => 'int',
        'whence=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
        'offset' => 'int',
        'whence=' => 'int',
      ],
    ],
    'fsockopen' => [
      'old' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        '&w errno=' => 'int',
        '&w errstr=' => 'string',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        '&w error_code=' => 'int',
        '&w error_message=' => 'string',
        'timeout=' => 'float|null',
      ],
    ],
    'fstat' => [
      'old' => [
        0 => 'array{0: int, 10: int, 11: int, 12: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int, 7: int, 8: int, 9: int, atime: int, blksize: int, blocks: int, ctime: int, dev: int, gid: int, ino: int, mode: int, mtime: int, nlink: int, rdev: int, size: int, uid: int}|false',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'array{0: int, 10: int, 11: int, 12: int, 1: int, 2: int, 3: int, 4: int, 5: int, 6: int, 7: int, 8: int, 9: int, atime: int, blksize: int, blocks: int, ctime: int, dev: int, gid: int, ino: int, mode: int, mtime: int, nlink: int, rdev: int, size: int, uid: int}|false',
        'stream' => 'resource',
      ],
    ],
    'ftell' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'false|int',
        'stream' => 'resource',
      ],
    ],
    'ftok' => [
      'old' => [
        0 => 'int',
        'pathname' => 'string',
        'proj' => 'string',
      ],
      'new' => [
        0 => 'int',
        'filename' => 'string',
        'project_id' => 'string',
      ],
    ],
    'ftp_append' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
      ],
    ],
    'ftp_chmod' => [
      'old' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'mode' => 'int',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'permissions' => 'int',
        'filename' => 'string',
      ],
    ],
    'ftp_connect' => [
      'old' => [
        0 => 'false|resource',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
      ],
    ],
    'ftp_delete' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'file' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'filename' => 'string',
      ],
    ],
    'ftp_fget' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'fp' => 'resource',
        'remote_file' => 'string',
        'mode=' => 'int',
        'resumepos=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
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
        'remote_file' => 'string',
        'fp' => 'resource',
        'mode=' => 'int',
        'startpos=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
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
        'local_file' => 'string',
        'remote_file' => 'string',
        'mode=' => 'int',
        'resume_pos=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'local_filename' => 'string',
        'remote_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_nb_fget' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
        'fp' => 'resource',
        'remote_file' => 'string',
        'mode=' => 'int',
        'resumepos=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'resource',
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
        'remote_file' => 'string',
        'fp' => 'resource',
        'mode=' => 'int',
        'startpos=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'stream' => 'resource',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_nb_get' => [
      'old' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'local_file' => 'string',
        'remote_file' => 'string',
        'mode=' => 'int',
        'resume_pos=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'resource',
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
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode=' => 'int',
        'startpos=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_pasv' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'pasv' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'enable' => 'bool',
      ],
    ],
    'ftp_put' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode=' => 'int',
        'startpos=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_filename' => 'string',
        'local_filename' => 'string',
        'mode=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'ftp_rename' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'src' => 'string',
        'dest' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'ftp_site' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'cmd' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'command' => 'string',
      ],
    ],
    'ftp_ssl_connect' => [
      'old' => [
        0 => 'false|resource',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
      ],
    ],
    'ftruncate' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
        'size' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
        'size' => 'int',
      ],
    ],
    'func_get_arg' => [
      'old' => [
        0 => 'false|mixed',
        'arg_num' => 'int',
      ],
      'new' => [
        0 => 'false|mixed',
        'position' => 'int',
      ],
    ],
    'function_exists' => [
      'old' => [
        0 => 'bool',
        'function_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'function' => 'string',
      ],
    ],
    'fwrite' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'stream' => 'resource',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'get_browser' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|object',
        'browser_name=' => 'null|string',
        'return_array=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|object',
        'user_agent=' => 'null|string',
        'return_array=' => 'bool',
      ],
    ],
    'get_cfg_var' => [
      'old' => [
        0 => 'false|string',
        'option_name' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|string',
        'option' => 'string',
      ],
    ],
    'get_class_methods' => [
      'old' => [
        0 => 'list<non-falsy-string>|null',
        'class' => 'mixed',
      ],
      'new' => [
        0 => 'list<non-falsy-string>',
        'object_or_class' => 'class-string|object',
      ],
    ],
    'get_class_vars' => [
      'old' => [
        0 => 'array<non-falsy-string, mixed>',
        'class_name' => 'string',
      ],
      'new' => [
        0 => 'array<non-falsy-string, mixed>',
        'class' => 'string',
      ],
    ],
    'get_extension_funcs' => [
      'old' => [
        0 => 'false|list<callable-string>',
        'extension_name' => 'string',
      ],
      'new' => [
        0 => 'false|list<callable-string>',
        'extension' => 'string',
      ],
    ],
    'get_headers' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'url' => 'string',
        'format=' => 'int',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'url' => 'string',
        'associative=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'get_html_translation_table' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'table=' => 'int',
        'quote_style=' => 'int',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'table=' => 'int',
        'flags=' => 'int',
        'encoding=' => 'string',
      ],
    ],
    'get_object_vars' => [
      'old' => [
        0 => 'array<string, mixed>',
        'obj' => 'object',
      ],
      'new' => [
        0 => 'array<string, mixed>',
        'object' => 'object',
      ],
    ],
    'get_parent_class' => [
      'old' => [
        0 => 'class-string|false',
        'object=' => 'mixed',
      ],
      'new' => [
        0 => 'class-string|false',
        'object_or_class=' => 'class-string|object',
      ],
    ],
    'get_resource_type' => [
      'old' => [
        0 => 'string',
        'res' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'resource' => 'resource',
      ],
    ],
    'get_resources' => [
      'old' => [
        0 => 'array<int, resource>',
        'type=' => 'string',
      ],
      'new' => [
        0 => 'array<int, resource>',
        'type=' => 'null|string',
      ],
    ],
    'getdate' => [
      'old' => [
        0 => 'array{0: int, hours: int<0, 23>, mday: int<1, 31>, minutes: int<0, 59>, mon: int<1, 12>, month: \'April\'|\'August\'|\'December\'|\'February\'|\'January\'|\'July\'|\'June\'|\'March\'|\'May\'|\'November\'|\'October\'|\'September\', seconds: int<0, 59>, wday: int<0, 6>, weekday: \'Friday\'|\'Monday\'|\'Saturday\'|\'Sunday\'|\'Thursday\'|\'Tuesday\'|\'Wednesday\', yday: int<0, 365>, year: int}',
        'timestamp=' => 'int',
      ],
      'new' => [
        0 => 'array{0: int, hours: int<0, 23>, mday: int<1, 31>, minutes: int<0, 59>, mon: int<1, 12>, month: \'April\'|\'August\'|\'December\'|\'February\'|\'January\'|\'July\'|\'June\'|\'March\'|\'May\'|\'November\'|\'October\'|\'September\', seconds: int<0, 59>, wday: int<0, 6>, weekday: \'Friday\'|\'Monday\'|\'Saturday\'|\'Sunday\'|\'Thursday\'|\'Tuesday\'|\'Wednesday\', yday: int<0, 365>, year: int}',
        'timestamp=' => 'int|null',
      ],
    ],
    'getenv' => [
      'old' => [
        0 => 'false|string',
        'varname=' => 'string',
        'local_only=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'name=' => 'null|string',
        'local_only=' => 'bool',
      ],
    ],
    'gethostbyaddr' => [
      'old' => [
        0 => 'false|string',
        'ip_address' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ip' => 'string',
      ],
    ],
    'getimagesize' => [
      'old' => [
        0 => 'array{0: int, 1: int, 2: int, 3: string, bits?: int, channels?: 3|4, mime: string}|false',
        'imagefile' => 'string',
        '&w info=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array{0: int, 1: int, 2: int, 3: string, bits?: int, channels?: 3|4, mime: string}|false',
        'filename' => 'string',
        '&w image_info=' => 'array<array-key, mixed>',
      ],
    ],
    'getimagesizefromstring' => [
      'old' => [
        0 => 'array{0: int, 1: int, 2: int, 3: string, bits?: int, channels?: 3|4, mime: string}|false',
        'imagefile' => 'string',
        '&w info=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array{0: int, 1: int, 2: int, 3: string, bits?: int, channels?: 3|4, mime: string}|false',
        'string' => 'string',
        '&w image_info=' => 'array<array-key, mixed>',
      ],
    ],
    'getmxrr' => [
      'old' => [
        0 => 'bool',
        'hostname' => 'string',
        '&w mxhosts' => 'array<int, string>',
        '&w weight=' => 'array<int, int>',
      ],
      'new' => [
        0 => 'bool',
        'hostname' => 'string',
        '&w hosts' => 'array<int, string>',
        '&w weights=' => 'array<int, int>',
      ],
    ],
    'getopt' => [
      'old' => [
        0 => 'array<string, false|list<false|string>|string>|false',
        'options' => 'string',
        'opts=' => 'array<array-key, mixed>',
        '&w optind=' => 'int',
      ],
      'new' => [
        0 => 'array<string, false|list<false|string>|string>|false',
        'short_options' => 'string',
        'long_options=' => 'array<array-key, mixed>',
        '&w rest_index=' => 'int',
      ],
    ],
    'getprotobyname' => [
      'old' => [
        0 => 'false|int',
        'name' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'protocol' => 'string',
      ],
    ],
    'getprotobynumber' => [
      'old' => [
        0 => 'false|string',
        'proto' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'protocol' => 'int',
      ],
    ],
    'getrusage' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'who=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'mode=' => 'int',
      ],
    ],
    'gettext' => [
      'old' => [
        0 => 'string',
        'msgid' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
      ],
    ],
    'gettimeofday' => [
      'old' => [
        0 => 'array{dsttime: int, minuteswest: int, sec: int, usec: int}',
        'get_as_float=' => 'mixed',
      ],
      'new' => [
        0 => 'array{dsttime: int, minuteswest: int, sec: int, usec: int}',
        'as_float=' => 'bool',
      ],
    ],
    'gettype' => [
      'old' => [
        0 => 'string',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'value' => 'mixed',
      ],
    ],
    'globiterator::__construct' => [
      'old' => [
        0 => 'void',
        'path' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'pattern' => 'string',
        'flags=' => 'int',
      ],
    ],
    'globiterator::getfileinfo' => [
      'old' => [
        0 => 'SplFileInfo',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo',
        'class=' => 'class-string|null',
      ],
    ],
    'globiterator::getpathinfo' => [
      'old' => [
        0 => 'SplFileInfo|null',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo|null',
        'class=' => 'class-string|null',
      ],
    ],
    'globiterator::openfile' => [
      'old' => [
        0 => 'SplFileObject',
        'open_mode=' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'SplFileObject',
        'mode=' => 'string',
        'useIncludePath=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'globiterator::seek' => [
      'old' => [
        0 => 'void',
        'position' => 'int',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'int',
      ],
    ],
    'globiterator::setfileclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'globiterator::setflags' => [
      'old' => [
        0 => 'void',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'flags' => 'int',
      ],
    ],
    'globiterator::setinfoclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'gmdate' => [
      'old' => [
        0 => 'string',
        'format' => 'string',
        'timestamp=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'format' => 'string',
        'timestamp=' => 'int|null',
      ],
    ],
    'gmmktime' => [
      'old' => [
        0 => 'false|int',
        'hour=' => 'int',
        'min=' => 'int',
        'sec=' => 'int',
        'mon=' => 'int',
        'day=' => 'int',
        'year=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'hour' => 'int',
        'minute=' => 'int|null',
        'second=' => 'int|null',
        'month=' => 'int|null',
        'day=' => 'int|null',
        'year=' => 'int|null',
      ],
    ],
    'gmp_abs' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_add' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_and' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_binomial' => [
      'old' => [
        0 => 'GMP|false',
        'a' => 'GMP|int|string',
        'b' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'n' => 'GMP|int|string',
        'k' => 'int',
      ],
    ],
    'gmp_clrbit' => [
      'old' => [
        0 => 'void',
        'a' => 'GMP',
        'index' => 'int',
      ],
      'new' => [
        0 => 'void',
        'num' => 'GMP',
        'index' => 'int',
      ],
    ],
    'gmp_cmp' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_com' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_div' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
        'round=' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
        'rounding_mode=' => 'int',
      ],
    ],
    'gmp_div_q' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
        'round=' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
        'rounding_mode=' => 'int',
      ],
    ],
    'gmp_div_qr' => [
      'old' => [
        0 => 'array{0: GMP, 1: GMP}',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
        'round=' => 'int',
      ],
      'new' => [
        0 => 'array{0: GMP, 1: GMP}',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
        'rounding_mode=' => 'int',
      ],
    ],
    'gmp_div_r' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
        'round=' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
        'rounding_mode=' => 'int',
      ],
    ],
    'gmp_divexact' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_export' => [
      'old' => [
        0 => 'false|string',
        'gmpnumber' => 'GMP|int|string',
        'word_size=' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'num' => 'GMP|int|string',
        'word_size=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'gmp_fact' => [
      'old' => [
        0 => 'GMP',
        'a' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'int',
      ],
    ],
    'gmp_gcd' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_gcdext' => [
      'old' => [
        0 => 'array<string, GMP>',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'array<string, GMP>',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_hamdist' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_import' => [
      'old' => [
        0 => 'GMP|false',
        'data' => 'string',
        'word_size=' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'data' => 'string',
        'word_size=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'gmp_init' => [
      'old' => [
        0 => 'GMP',
        'number' => 'int|string',
        'base=' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'int|string',
        'base=' => 'int',
      ],
    ],
    'gmp_intval' => [
      'old' => [
        0 => 'int',
        'gmpnumber' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'int',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_invert' => [
      'old' => [
        0 => 'GMP|false',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP|false',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_jacobi' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_kronecker' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_lcm' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_legendre' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_mod' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_mul' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_neg' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_nextprime' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_or' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_perfect_power' => [
      'old' => [
        0 => 'bool',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'bool',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_perfect_square' => [
      'old' => [
        0 => 'bool',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'bool',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_popcount' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'int',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_pow' => [
      'old' => [
        0 => 'GMP',
        'base' => 'GMP|int|string',
        'exp' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'GMP|int|string',
        'exponent' => 'int',
      ],
    ],
    'gmp_powm' => [
      'old' => [
        0 => 'GMP',
        'base' => 'GMP|int|string',
        'exp' => 'GMP|int|string',
        'mod' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'GMP|int|string',
        'exponent' => 'GMP|int|string',
        'modulus' => 'GMP|int|string',
      ],
    ],
    'gmp_prob_prime' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
        'reps=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'num' => 'GMP|int|string',
        'repetitions=' => 'int',
      ],
    ],
    'gmp_root' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'nth' => 'int',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'GMP|int|string',
        'nth' => 'int',
      ],
    ],
    'gmp_rootrem' => [
      'old' => [
        0 => 'array{0: GMP, 1: GMP}',
        'a' => 'GMP|int|string',
        'nth' => 'int',
      ],
      'new' => [
        0 => 'array{0: GMP, 1: GMP}',
        'num' => 'GMP|int|string',
        'nth' => 'int',
      ],
    ],
    'gmp_scan0' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
        'start' => 'int',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'GMP|int|string',
        'start' => 'int',
      ],
    ],
    'gmp_scan1' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
        'start' => 'int',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'GMP|int|string',
        'start' => 'int',
      ],
    ],
    'gmp_setbit' => [
      'old' => [
        0 => 'void',
        'a' => 'GMP',
        'index' => 'int',
        'set_clear=' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'num' => 'GMP',
        'index' => 'int',
        'value=' => 'bool',
      ],
    ],
    'gmp_sign' => [
      'old' => [
        0 => 'int',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'int',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_sqrt' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_sqrtrem' => [
      'old' => [
        0 => 'array{0: GMP, 1: GMP}',
        'a' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'array{0: GMP, 1: GMP}',
        'num' => 'GMP|int|string',
      ],
    ],
    'gmp_strval' => [
      'old' => [
        0 => 'numeric-string',
        'gmpnumber' => 'GMP|int|string',
        'base=' => 'int',
      ],
      'new' => [
        0 => 'numeric-string',
        'num' => 'GMP|int|string',
        'base=' => 'int',
      ],
    ],
    'gmp_sub' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmp_testbit' => [
      'old' => [
        0 => 'bool',
        'a' => 'GMP|int|string',
        'index' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'num' => 'GMP|int|string',
        'index' => 'int',
      ],
    ],
    'gmp_xor' => [
      'old' => [
        0 => 'GMP',
        'a' => 'GMP|int|string',
        'b' => 'GMP|int|string',
      ],
      'new' => [
        0 => 'GMP',
        'num1' => 'GMP|int|string',
        'num2' => 'GMP|int|string',
      ],
    ],
    'gmstrftime' => [
      'old' => [
        0 => 'false|string',
        'format' => 'string',
        'timestamp=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'format' => 'string',
        'timestamp=' => 'int|null',
      ],
    ],
    'grapheme_extract' => [
      'old' => [
        0 => 'false|string',
        'arg1' => 'string',
        'arg2' => 'int',
        'arg3=' => 'int',
        'arg4=' => 'int',
        '&w arg5=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'size' => 'int',
        'type=' => 'int',
        'offset=' => 'int',
        '&w next=' => 'int',
      ],
    ],
    'grapheme_stristr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'beforeNeedle=' => 'bool',
      ],
    ],
    'grapheme_strstr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'beforeNeedle=' => 'bool',
      ],
    ],
    'grapheme_substr' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'start' => 'int',
        'length=' => 'int|null',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'offset' => 'int',
        'length=' => 'int|null',
      ],
    ],
    'gzclose' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
      ],
    ],
    'gzdecode' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'max_decoded_len=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'max_length=' => 'int',
      ],
    ],
    'gzeof' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
      ],
    ],
    'gzgetc' => [
      'old' => [
        0 => 'false|string',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'stream' => 'resource',
      ],
    ],
    'gzgets' => [
      'old' => [
        0 => 'false|string',
        'fp' => 'resource',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'stream' => 'resource',
        'length=' => 'int|null',
      ],
    ],
    'gzinflate' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'max_decoded_len=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'max_length=' => 'int',
      ],
    ],
    'gzpassthru' => [
      'old' => [
        0 => 'int',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
      ],
    ],
    'gzputs' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'stream' => 'resource',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'gzread' => [
      'old' => [
        0 => 'false|string',
        'fp' => 'resource',
        'length' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'stream' => 'resource',
        'length' => 'int',
      ],
    ],
    'gzrewind' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
      ],
    ],
    'gzseek' => [
      'old' => [
        0 => 'int',
        'fp' => 'resource',
        'offset' => 'int',
        'whence=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
        'offset' => 'int',
        'whence=' => 'int',
      ],
    ],
    'gztell' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'false|int',
        'stream' => 'resource',
      ],
    ],
    'gzuncompress' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'max_decoded_len=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'max_length=' => 'int',
      ],
    ],
    'gzwrite' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'stream' => 'resource',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'hash' => [
      'old' => [
        0 => 'false|string',
        'algo' => 'string',
        'data' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'non-empty-string',
        'algo' => 'string',
        'data' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'hash_file' => [
      'old' => [
        0 => 'false|non-empty-string',
        'algo' => 'string',
        'filename' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'false|non-empty-string',
        'algo' => 'string',
        'filename' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'hash_final' => [
      'old' => [
        0 => 'non-empty-string',
        'context' => 'HashContext',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'non-empty-string',
        'context' => 'HashContext',
        'binary=' => 'bool',
      ],
    ],
    'hash_hkdf' => [
      'old' => [
        0 => 'false|non-empty-string',
        'ikm' => 'string',
        'algo' => 'string',
        'length=' => 'int',
        'string=' => 'string',
        'salt=' => 'string',
      ],
      'new' => [
        0 => 'non-empty-string',
        'algo' => 'string',
        'key' => 'string',
        'length=' => 'int',
        'info=' => 'string',
        'salt=' => 'string',
      ],
    ],
    'hash_hmac' => [
      'old' => [
        0 => 'false|non-empty-string',
        'algo' => 'string',
        'data' => 'string',
        'key' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'non-empty-string',
        'algo' => 'string',
        'data' => 'string',
        'key' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'hash_hmac_file' => [
      'old' => [
        0 => 'false|non-empty-string',
        'algo' => 'string',
        'filename' => 'string',
        'key' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'false|non-empty-string',
        'algo' => 'string',
        'filename' => 'string',
        'key' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'hash_init' => [
      'old' => [
        0 => 'HashContext|false',
        'algo' => 'string',
        'options=' => 'int',
        'key=' => 'string',
      ],
      'new' => [
        0 => 'HashContext',
        'algo' => 'string',
        'flags=' => 'int',
        'key=' => 'string',
      ],
    ],
    'hash_pbkdf2' => [
      'old' => [
        0 => 'false|non-empty-string',
        'algo' => 'string',
        'password' => 'string',
        'salt' => 'string',
        'iterations' => 'int',
        'length=' => 'int',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'non-empty-string',
        'algo' => 'string',
        'password' => 'string',
        'salt' => 'string',
        'iterations' => 'int',
        'length=' => 'int',
        'binary=' => 'bool',
      ],
    ],
    'hash_update_file' => [
      'old' => [
        0 => 'bool',
        'context' => 'HashContext',
        'filename' => 'string',
        'stream_context=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'context' => 'HashContext',
        'filename' => 'string',
        'stream_context=' => 'null|resource',
      ],
    ],
    'hash_update_stream' => [
      'old' => [
        0 => 'int',
        'context' => 'HashContext',
        'handle' => 'resource',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'context' => 'HashContext',
        'stream' => 'resource',
        'length=' => 'int',
      ],
    ],
    'header' => [
      'old' => [
        0 => 'void',
        'header' => 'string',
        'replace=' => 'bool',
        'http_response_code=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'header' => 'string',
        'replace=' => 'bool',
        'response_code=' => 'int',
      ],
    ],
    'header_remove' => [
      'old' => [
        0 => 'void',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'name=' => 'null|string',
      ],
    ],
    'headers_sent' => [
      'old' => [
        0 => 'bool',
        '&w file=' => 'string',
        '&w line=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        '&w filename=' => 'string',
        '&w line=' => 'int',
      ],
    ],
    'hebrev' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'max_chars_per_line=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'max_chars_per_line=' => 'int',
      ],
    ],
    'hex2bin' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'hexdec' => [
      'old' => [
        0 => 'float|int',
        'hexadecimal_number' => 'string',
      ],
      'new' => [
        0 => 'float|int',
        'hex_string' => 'string',
      ],
    ],
    'highlight_file' => [
      'old' => [
        0 => 'bool|string',
        'file_name' => 'string',
        'return=' => 'bool',
      ],
      'new' => [
        0 => 'bool|string',
        'filename' => 'string',
        'return=' => 'bool',
      ],
    ],
    'hrtime' => [
      'old' => [
        0 => 'array{0: int, 1: int}|false',
        'get_as_number' => 'false',
      ],
      'new' => [
        0 => 'array{0: int, 1: int}|false',
        'as_number=' => 'false',
      ],
    ],
    'html_entity_decode' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'quote_style=' => 'int',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'flags=' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'htmlentities' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'quote_style=' => 'int',
        'encoding=' => 'string',
        'double_encode=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'flags=' => 'int',
        'encoding=' => 'null|string',
        'double_encode=' => 'bool',
      ],
    ],
    'htmlspecialchars' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'quote_style=' => 'int',
        'encoding=' => 'null|string',
        'double_encode=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'flags=' => 'int',
        'encoding=' => 'null|string',
        'double_encode=' => 'bool',
      ],
    ],
    'htmlspecialchars_decode' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'quote_style=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'flags=' => 'int',
      ],
    ],
    'http_build_query' => [
      'old' => [
        0 => 'string',
        'formdata' => 'array<array-key, mixed>|object',
        'prefix=' => 'string',
        'arg_separator=' => 'null|string',
        'enc_type=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'data' => 'array<array-key, mixed>|object',
        'numeric_prefix=' => 'string',
        'arg_separator=' => 'null|string',
        'encoding_type=' => 'int',
      ],
    ],
    'hypot' => [
      'old' => [
        0 => 'float',
        'num1' => 'float',
        'num2' => 'float',
      ],
      'new' => [
        0 => 'float',
        'x' => 'float',
        'y' => 'float',
      ],
    ],
    'iconv' => [
      'old' => [
        0 => 'false|string',
        'in_charset' => 'string',
        'out_charset' => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'from_encoding' => 'string',
        'to_encoding' => 'string',
        'string' => 'string',
      ],
    ],
    'iconv_mime_decode' => [
      'old' => [
        0 => 'false|string',
        'encoded_string' => 'string',
        'mode=' => 'int',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'mode=' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'iconv_mime_decode_headers' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'headers' => 'string',
        'mode=' => 'int',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'headers' => 'string',
        'mode=' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'iconv_mime_encode' => [
      'old' => [
        0 => 'false|string',
        'field_name' => 'string',
        'field_value' => 'string',
        'preference=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'field_name' => 'string',
        'field_value' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'iconv_set_encoding' => [
      'old' => [
        0 => 'bool',
        'type' => 'string',
        'charset' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'type' => 'string',
        'encoding' => 'string',
      ],
    ],
    'iconv_strlen' => [
      'old' => [
        0 => 'false|int<0, max>',
        'str' => 'string',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'false|int<0, max>',
        'string' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'iconv_strpos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'iconv_strrpos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'iconv_substr' => [
      'old' => [
        0 => 'false|string',
        'str' => 'string',
        'offset' => 'int',
        'length=' => 'int',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'offset' => 'int',
        'length=' => 'int|null',
        'encoding=' => 'null|string',
      ],
    ],
    'idate' => [
      'old' => [
        0 => 'false|int',
        'format' => 'string',
        'timestamp=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'format' => 'string',
        'timestamp=' => 'int|null',
      ],
    ],
    'idn_to_ascii' => [
      'old' => [
        0 => 'false|string',
        'domain' => 'string',
        'option=' => 'int',
        'variant=' => 'int',
        '&w idn_info=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'domain' => 'string',
        'flags=' => 'int',
        'variant=' => 'int',
        '&w idna_info=' => 'array<array-key, mixed>',
      ],
    ],
    'idn_to_utf8' => [
      'old' => [
        0 => 'false|string',
        'domain' => 'string',
        'option=' => 'int',
        'variant=' => 'int',
        '&w idn_info=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'domain' => 'string',
        'flags=' => 'int',
        'variant=' => 'int',
        '&w idna_info=' => 'array<array-key, mixed>',
      ],
    ],
    'ignore_user_abort' => [
      'old' => [
        0 => 'int',
        'value=' => 'bool',
      ],
      'new' => [
        0 => 'int',
        'enable=' => 'bool|null',
      ],
    ],
    'image_type_to_extension' => [
      'old' => [
        0 => 'false|string',
        'imagetype' => 'int',
        'include_dot=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'image_type' => 'int',
        'include_dot=' => 'bool',
      ],
    ],
    'image_type_to_mime_type' => [
      'old' => [
        0 => 'string',
        'imagetype' => 'int',
      ],
      'new' => [
        0 => 'string',
        'image_type' => 'int',
      ],
    ],
    'imageaffine' => [
      'old' => [
        0 => 'false|resource',
        'im' => 'resource',
        'affine' => 'array<array-key, mixed>',
        'clip=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'GdImage|false',
        'image' => 'GdImage',
        'affine' => 'array<array-key, mixed>',
        'clip=' => 'array<array-key, mixed>|null',
      ],
    ],
    'imageaffinematrixconcat' => [
      'old' => [
        0 => 'array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}|false',
        'm1' => 'array<array-key, mixed>',
        'm2' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}|false',
        'matrix1' => 'array<array-key, mixed>',
        'matrix2' => 'array<array-key, mixed>',
      ],
    ],
    'imageaffinematrixget' => [
      'old' => [
        0 => 'array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}|false',
        'type' => 'int',
        'options=' => 'array<array-key, mixed>|float',
      ],
      'new' => [
        0 => 'array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float}|false',
        'type' => 'int',
        'options' => 'array<array-key, mixed>|float',
      ],
    ],
    'imagealphablending' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'blend' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
    ],
    'imageantialias' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'on' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
    ],
    'imagearc' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'cx' => 'int',
        'cy' => 'int',
        'w' => 'int',
        'h' => 'int',
        's' => 'int',
        'e' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'center_x' => 'int',
        'center_y' => 'int',
        'width' => 'int',
        'height' => 'int',
        'start_angle' => 'int',
        'end_angle' => 'int',
        'color' => 'int',
      ],
    ],
    'imagebmp' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'compressed=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'file=' => 'null|resource|string',
        'compressed=' => 'bool',
      ],
    ],
    'imagechar' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'c' => 'string',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
    ],
    'imagecharup' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'c' => 'string',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
    ],
    'imagecolorallocate' => [
      'old' => [
        0 => 'false|int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
    ],
    'imagecolorallocatealpha' => [
      'old' => [
        0 => 'false|int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha' => 'int',
      ],
    ],
    'imagecolorat' => [
      'old' => [
        0 => 'false|int',
        'im' => 'resource',
        'x' => 'int',
        'y' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
      ],
    ],
    'imagecolorclosest' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
    ],
    'imagecolorclosestalpha' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha' => 'int',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha' => 'int',
      ],
    ],
    'imagecolorclosesthwb' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
    ],
    'imagecolordeallocate' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'index' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'color' => 'int',
      ],
    ],
    'imagecolorexact' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
    ],
    'imagecolorexactalpha' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha' => 'int',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha' => 'int',
      ],
    ],
    'imagecolormatch' => [
      'old' => [
        0 => 'bool',
        'im1' => 'resource',
        'im2' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'image1' => 'GdImage',
        'image2' => 'GdImage',
      ],
    ],
    'imagecolorresolve' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
      ],
    ],
    'imagecolorresolvealpha' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha' => 'int',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha' => 'int',
      ],
    ],
    'imagecolorset' => [
      'old' => [
        0 => 'false|null',
        'im' => 'resource',
        'color' => 'int',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha=' => 'int',
      ],
      'new' => [
        0 => 'false|null',
        'image' => 'GdImage',
        'color' => 'int',
        'red' => 'int',
        'green' => 'int',
        'blue' => 'int',
        'alpha=' => 'int',
      ],
    ],
    'imagecolorsforindex' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'im' => 'resource',
        'index' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'image' => 'GdImage',
        'color' => 'int',
      ],
    ],
    'imagecolorstotal' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
      ],
    ],
    'imagecolortransparent' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
        'col=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
        'color=' => 'int|null',
      ],
    ],
    'imageconvolution' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'matrix3x3' => 'array<array-key, mixed>',
        'div' => 'float',
        'offset' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'matrix' => 'array<array-key, mixed>',
        'divisor' => 'float',
        'offset' => 'float',
      ],
    ],
    'imagecopy' => [
      'old' => [
        0 => 'bool',
        'dst_im' => 'resource',
        'src_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dst_image' => 'GdImage',
        'src_image' => 'GdImage',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_width' => 'int',
        'src_height' => 'int',
      ],
    ],
    'imagecopymerge' => [
      'old' => [
        0 => 'bool',
        'dst_im' => 'resource',
        'src_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
        'pct' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dst_image' => 'GdImage',
        'src_image' => 'GdImage',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_width' => 'int',
        'src_height' => 'int',
        'pct' => 'int',
      ],
    ],
    'imagecopymergegray' => [
      'old' => [
        0 => 'bool',
        'dst_im' => 'resource',
        'src_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
        'pct' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dst_image' => 'GdImage',
        'src_image' => 'GdImage',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'src_width' => 'int',
        'src_height' => 'int',
        'pct' => 'int',
      ],
    ],
    'imagecopyresampled' => [
      'old' => [
        0 => 'bool',
        'dst_im' => 'resource',
        'src_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'dst_w' => 'int',
        'dst_h' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dst_image' => 'GdImage',
        'src_image' => 'GdImage',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'dst_width' => 'int',
        'dst_height' => 'int',
        'src_width' => 'int',
        'src_height' => 'int',
      ],
    ],
    'imagecopyresized' => [
      'old' => [
        0 => 'bool',
        'dst_im' => 'resource',
        'src_im' => 'resource',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'dst_w' => 'int',
        'dst_h' => 'int',
        'src_w' => 'int',
        'src_h' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dst_image' => 'GdImage',
        'src_image' => 'GdImage',
        'dst_x' => 'int',
        'dst_y' => 'int',
        'src_x' => 'int',
        'src_y' => 'int',
        'dst_width' => 'int',
        'dst_height' => 'int',
        'src_width' => 'int',
        'src_height' => 'int',
      ],
    ],
    'imagecreate' => [
      'old' => [
        0 => 'false|resource',
        'x_size' => 'int',
        'y_size' => 'int',
      ],
      'new' => [
        0 => 'GdImage|false',
        'width' => 'int',
        'height' => 'int',
      ],
    ],
    'imagecreatefrombmp' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefromgd' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefromgd2' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefromgd2part' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
        'srcX' => 'int',
        'srcY' => 'int',
        'width' => 'int',
        'height' => 'int',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
        'x' => 'int',
        'y' => 'int',
        'width' => 'int',
        'height' => 'int',
      ],
    ],
    'imagecreatefromgif' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefromjpeg' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefrompng' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefromstring' => [
      'old' => [
        0 => 'false|resource',
        'image' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'data' => 'string',
      ],
    ],
    'imagecreatefromwbmp' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefromwebp' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefromxbm' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatefromxpm' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'GdImage|false',
        'filename' => 'string',
      ],
    ],
    'imagecreatetruecolor' => [
      'old' => [
        0 => 'false|resource',
        'x_size' => 'int',
        'y_size' => 'int',
      ],
      'new' => [
        0 => 'GdImage|false',
        'width' => 'int',
        'height' => 'int',
      ],
    ],
    'imagecrop' => [
      'old' => [
        0 => 'false|resource',
        'im' => 'resource',
        'rect' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'GdImage|false',
        'image' => 'GdImage',
        'rectangle' => 'array<array-key, mixed>',
      ],
    ],
    'imagecropauto' => [
      'old' => [
        0 => 'false|resource',
        'im' => 'resource',
        'mode=' => 'int',
        'threshold=' => 'float',
        'color=' => 'int',
      ],
      'new' => [
        0 => 'GdImage|false',
        'image' => 'GdImage',
        'mode=' => 'int',
        'threshold=' => 'float',
        'color=' => 'int',
      ],
    ],
    'imagedashedline' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
    ],
    'imagedestroy' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
      ],
    ],
    'imageellipse' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'cx' => 'int',
        'cy' => 'int',
        'w' => 'int',
        'h' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'center_x' => 'int',
        'center_y' => 'int',
        'width' => 'int',
        'height' => 'int',
        'color' => 'int',
      ],
    ],
    'imagefill' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'x' => 'int',
        'y' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'color' => 'int',
      ],
    ],
    'imagefilledarc' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'cx' => 'int',
        'cy' => 'int',
        'w' => 'int',
        'h' => 'int',
        's' => 'int',
        'e' => 'int',
        'col' => 'int',
        'style' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'center_x' => 'int',
        'center_y' => 'int',
        'width' => 'int',
        'height' => 'int',
        'start_angle' => 'int',
        'end_angle' => 'int',
        'color' => 'int',
        'style' => 'int',
      ],
    ],
    'imagefilledellipse' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'cx' => 'int',
        'cy' => 'int',
        'w' => 'int',
        'h' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'center_x' => 'int',
        'center_y' => 'int',
        'width' => 'int',
        'height' => 'int',
        'color' => 'int',
      ],
    ],
    'imagefilledpolygon' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'points' => 'array<array-key, mixed>',
        'num_pos' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'points' => 'array<array-key, mixed>',
        'num_points_or_color' => 'int',
        'color=' => 'int|null',
      ],
    ],
    'imagefilledrectangle' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
    ],
    'imagefilltoborder' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'x' => 'int',
        'y' => 'int',
        'border' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'border_color' => 'int',
        'color' => 'int',
      ],
    ],
    'imagefilter' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filtertype' => 'int',
        'arg1=' => 'array<array-key, mixed>|bool|float|int',
        'arg2=' => 'mixed',
        'arg3=' => 'mixed',
        'arg4=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'filter' => 'int',
        '...args=' => 'array<array-key, mixed>|bool|float|int',
      ],
    ],
    'imageflip' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'mode' => 'int',
      ],
    ],
    'imageftbbox' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'size' => 'float',
        'angle' => 'float',
        'font_file' => 'string',
        'text' => 'string',
        'extrainfo=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'size' => 'float',
        'angle' => 'float',
        'font_filename' => 'string',
        'string' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'imagefttext' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'im' => 'resource',
        'size' => 'float',
        'angle' => 'float',
        'x' => 'int',
        'y' => 'int',
        'col' => 'int',
        'font_file' => 'string',
        'text' => 'string',
        'extrainfo=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'image' => 'GdImage',
        'size' => 'float',
        'angle' => 'float',
        'x' => 'int',
        'y' => 'int',
        'color' => 'int',
        'font_filename' => 'string',
        'text' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'imagegammacorrect' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'inputgamma' => 'float',
        'outputgamma' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'input_gamma' => 'float',
        'output_gamma' => 'float',
      ],
    ],
    'imagegd' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'file=' => 'null|string',
      ],
    ],
    'imagegd2' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'chunk_size=' => 'int',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'file=' => 'null|string',
        'chunk_size=' => 'int',
        'mode=' => 'int',
      ],
    ],
    'imagegetclip' => [
      'old' => [
        0 => 'array<int, int>|false',
        'im' => 'resource',
      ],
      'new' => [
        0 => 'array<int, int>',
        'image' => 'GdImage',
      ],
    ],
    'imagegif' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'file=' => 'null|resource|string',
      ],
    ],
    'imagegrabscreen' => [
      'old' => [
        0 => 'false|resource',
      ],
      'new' => [
        0 => 'GdImage|false',
      ],
    ],
    'imagegrabwindow' => [
      'old' => [
        0 => 'false|resource',
        'window_handle' => 'int',
        'client_area=' => 'int',
      ],
      'new' => [
        0 => 'GdImage|false',
        'handle' => 'int',
        'client_area=' => 'int',
      ],
    ],
    'imageinterlace' => [
      'old' => [
        0 => 'false|int',
        'im' => 'resource',
        'interlace=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'enable=' => 'bool|null',
      ],
    ],
    'imageistruecolor' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
      ],
    ],
    'imagejpeg' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'quality=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'file=' => 'null|resource|string',
        'quality=' => 'int',
      ],
    ],
    'imagelayereffect' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'effect' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'effect' => 'int',
      ],
    ],
    'imageline' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
    ],
    'imageopenpolygon' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'points' => 'array<array-key, mixed>',
        'num_pos' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'points' => 'array<array-key, mixed>',
        'num_points_or_color' => 'int',
        'color=' => 'int|null',
      ],
    ],
    'imagepalettecopy' => [
      'old' => [
        0 => 'void',
        'dst' => 'resource',
        'src' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'dst' => 'GdImage',
        'src' => 'GdImage',
      ],
    ],
    'imagepalettetotruecolor' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
      ],
    ],
    'imagepng' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'quality=' => 'int',
        'filters=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'file=' => 'null|resource|string',
        'quality=' => 'int',
        'filters=' => 'int',
      ],
    ],
    'imagepolygon' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'points' => 'array<array-key, mixed>',
        'num_pos' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'points' => 'array<array-key, mixed>',
        'num_points_or_color' => 'int',
        'color=' => 'int|null',
      ],
    ],
    'imagerectangle' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
    ],
    'imageresolution' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool',
        'im' => 'resource',
        'res_x=' => 'int',
        'res_y=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'image' => 'GdImage',
        'resolution_x=' => 'int|null',
        'resolution_y=' => 'int|null',
      ],
    ],
    'imagerotate' => [
      'old' => [
        0 => 'false|resource',
        'im' => 'resource',
        'angle' => 'float',
        'bgdcolor' => 'int',
        'ignoretransparent=' => 'int',
      ],
      'new' => [
        0 => 'GdImage|false',
        'image' => 'GdImage',
        'angle' => 'float',
        'background_color' => 'int',
        'ignore_transparent=' => 'bool',
      ],
    ],
    'imagesavealpha' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'save' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
    ],
    'imagescale' => [
      'old' => [
        0 => 'false|resource',
        'im' => 'resource',
        'new_width' => 'int',
        'new_height=' => 'int',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'GdImage|false',
        'image' => 'GdImage',
        'width' => 'int',
        'height=' => 'int',
        'mode=' => 'int',
      ],
    ],
    'imagesetbrush' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'brush' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'brush' => 'GdImage',
      ],
    ],
    'imagesetclip' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
      ],
    ],
    'imagesetinterpolation' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'method=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'method=' => 'int',
      ],
    ],
    'imagesetpixel' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'x' => 'int',
        'y' => 'int',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'color' => 'int',
      ],
    ],
    'imagesetstyle' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'styles' => 'non-empty-array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'style' => 'non-empty-array<array-key, mixed>',
      ],
    ],
    'imagesetthickness' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'thickness' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'thickness' => 'int',
      ],
    ],
    'imagesettile' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'tile' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'tile' => 'GdImage',
      ],
    ],
    'imagestring' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'str' => 'string',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
    ],
    'imagestringup' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'str' => 'string',
        'col' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
    ],
    'imagesx' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
      ],
    ],
    'imagesy' => [
      'old' => [
        0 => 'int',
        'im' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'image' => 'GdImage',
      ],
    ],
    'imagetruecolortopalette' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'ditherFlag' => 'bool',
        'colorsWanted' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'dither' => 'bool',
        'num_colors' => 'int',
      ],
    ],
    'imagettfbbox' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'size' => 'float',
        'angle' => 'float',
        'font_file' => 'string',
        'text' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'size' => 'float',
        'angle' => 'float',
        'font_filename' => 'string',
        'string' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'imagettftext' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'im' => 'resource',
        'size' => 'float',
        'angle' => 'float',
        'x' => 'int',
        'y' => 'int',
        'col' => 'int',
        'font_file' => 'string',
        'text' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'image' => 'GdImage',
        'size' => 'float',
        'angle' => 'float',
        'x' => 'int',
        'y' => 'int',
        'color' => 'int',
        'font_filename' => 'string',
        'text' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'imagewbmp' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'foreground=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'file=' => 'null|resource|string',
        'foreground_color=' => 'int|null',
      ],
    ],
    'imagewebp' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'to=' => 'null|resource|string',
        'quality=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'file=' => 'null|resource|string',
        'quality=' => 'int',
      ],
    ],
    'imagexbm' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename' => 'null|string',
        'foreground=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'GdImage',
        'filename' => 'null|string',
        'foreground_color=' => 'int|null',
      ],
    ],
    'imagick::__construct' => [
      'old' => [
        0 => 'void',
        'files=' => 'array<array-key, string>|string',
      ],
      'new' => [
        0 => 'void',
        'files=' => 'array<array-key, string>|null|string',
      ],
    ],
    'imagick::adaptiveresizeimage' => [
      'old' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'bestfit=' => 'bool',
        'legacy=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'bestfit=' => 'bool',
        'legacy=' => 'bool',
      ],
    ],
    'imagick::autogammaimage' => [
      'old' => [
        0 => 'bool',
        'channel=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'channel=' => 'int|null',
      ],
    ],
    'imagick::autolevelimage' => [
      'old' => [
        0 => 'void',
        'channel=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'channel=' => 'int',
      ],
    ],
    'imagick::autoorient' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'void',
      ],
    ],
    'imagick::blackthresholdimage' => [
      'old' => [
        0 => 'bool',
        'threshold_color' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'threshold_color' => 'ImagickPixel|string',
      ],
    ],
    'imagick::blueshiftimage' => [
      'old' => [
        0 => 'void',
        'factor=' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'factor=' => 'float',
      ],
    ],
    'imagick::borderimage' => [
      'old' => [
        0 => 'bool',
        'border_color' => 'mixed',
        'width' => 'int',
        'height' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'border_color' => 'ImagickPixel|string',
        'width' => 'int',
        'height' => 'int',
      ],
    ],
    'imagick::brightnesscontrastimage' => [
      'old' => [
        0 => 'void',
        'brightness' => 'string',
        'contrast' => 'string',
        'channel=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'brightness' => 'float',
        'contrast' => 'float',
        'channel=' => 'int',
      ],
    ],
    'imagick::clampimage' => [
      'old' => [
        0 => 'void',
        'channel=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'channel=' => 'int',
      ],
    ],
    'imagick::clipimagepath' => [
      'old' => [
        0 => 'void',
        'pathname' => 'string',
        'inside' => 'string',
      ],
      'new' => [
        0 => 'void',
        'pathname' => 'string',
        'inside' => 'bool',
      ],
    ],
    'imagick::clutimage' => [
      'old' => [
        0 => 'bool',
        'lookup_table' => 'Imagick',
        'channel=' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'lookup_table' => 'Imagick',
        'channel=' => 'int',
      ],
    ],
    'imagick::colorizeimage' => [
      'old' => [
        0 => 'bool',
        'colorize_color' => 'mixed',
        'opacity_color' => 'mixed',
        'legacy=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'colorize_color' => 'ImagickPixel|string',
        'opacity_color' => 'ImagickPixel|false|string',
        'legacy=' => 'bool|null',
      ],
    ],
    'imagick::colormatriximage' => [
      'old' => [
        0 => 'void',
        'color_matrix' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'color_matrix' => 'array<array-key, mixed>',
      ],
    ],
    'imagick::count' => [
      'old' => [
        0 => 'void',
        'mode=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'mode=' => 'int',
      ],
    ],
    'imagick::deleteimageproperty' => [
      'old' => [
        0 => 'void',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
      ],
    ],
    'imagick::evaluateimages' => [
      'old' => [
        0 => 'bool',
        'evaluate' => 'int',
      ],
      'new' => [
        0 => 'Imagick',
        'evaluate' => 'int',
      ],
    ],
    'imagick::floodfillpaintimage' => [
      'old' => [
        0 => 'bool',
        'fill_color' => 'mixed',
        'fuzz' => 'float',
        'border_color' => 'mixed',
        'x' => 'int',
        'y' => 'int',
        'invert' => 'bool',
        'channel=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'fill_color' => 'ImagickPixel|string',
        'fuzz' => 'float',
        'border_color' => 'ImagickPixel|string',
        'x' => 'int',
        'y' => 'int',
        'invert' => 'bool',
        'channel=' => 'int|null',
      ],
    ],
    'imagick::forwardfouriertransformimage' => [
      'old' => [
        0 => 'void',
        'magnitude' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'magnitude' => 'bool',
      ],
    ],
    'imagick::frameimage' => [
      'old' => [
        0 => 'bool',
        'matte_color' => 'mixed',
        'width' => 'int',
        'height' => 'int',
        'inner_bevel' => 'int',
        'outer_bevel' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'matte_color' => 'ImagickPixel|string',
        'width' => 'int',
        'height' => 'int',
        'inner_bevel' => 'int',
        'outer_bevel' => 'int',
      ],
    ],
    'imagick::getconfigureoptions' => [
      'old' => [
        0 => 'string',
        'pattern=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'pattern=' => 'string',
      ],
    ],
    'imagick::getfont' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'imagick::gethdrienabled' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'imagick::getimagealphachannel' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'imagick::getimageartifact' => [
      'old' => [
        0 => 'string',
        'artifact' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'artifact' => 'string',
      ],
    ],
    'imagick::getimageproperty' => [
      'old' => [
        0 => 'false|string',
        'name' => 'string',
      ],
      'new' => [
        0 => 'string',
        'name' => 'string',
      ],
    ],
    'imagick::getresourcelimit' => [
      'old' => [
        0 => 'int',
        'type' => 'int',
      ],
      'new' => [
        0 => 'float',
        'type' => 'int',
      ],
    ],
    'imagick::identifyformat' => [
      'old' => [
        0 => 'false|string',
        'format' => 'string',
      ],
      'new' => [
        0 => 'string',
        'format' => 'string',
      ],
    ],
    'imagick::inversefouriertransformimage' => [
      'old' => [
        0 => 'void',
        'complement' => 'Imagick',
        'magnitude' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'complement' => 'Imagick',
        'magnitude' => 'bool',
      ],
    ],
    'imagick::key' => [
      'old' => [
        0 => 'int|string',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'imagick::morphology' => [
      'old' => [
        0 => 'void',
        'morphology' => 'int',
        'iterations' => 'int',
        'kernel' => 'ImagickKernel',
        'channel=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'morphology' => 'int',
        'iterations' => 'int',
        'kernel' => 'ImagickKernel',
        'channel=' => 'int',
      ],
    ],
    'imagick::newimage' => [
      'old' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'background_color' => 'mixed',
        'format=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'background_color' => 'ImagickPixel|string',
        'format=' => 'null|string',
      ],
    ],
    'imagick::opaquepaintimage' => [
      'old' => [
        0 => 'bool',
        'target_color' => 'mixed',
        'fill_color' => 'mixed',
        'fuzz' => 'float',
        'invert' => 'bool',
        'channel=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'target_color' => 'ImagickPixel|string',
        'fill_color' => 'ImagickPixel|string',
        'fuzz' => 'float',
        'invert' => 'bool',
        'channel=' => 'int',
      ],
    ],
    'imagick::optimizeimagelayers' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'Imagick',
      ],
    ],
    'imagick::pingimagefile' => [
      'old' => [
        0 => 'bool',
        'filehandle' => 'resource',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filehandle' => 'resource',
        'filename=' => 'null|string',
      ],
    ],
    'imagick::profileimage' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'profile' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'profile' => 'null|string',
      ],
    ],
    'imagick::queryfontmetrics' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'settings' => 'ImagickDraw',
        'text' => 'string',
        'multiline=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'settings' => 'ImagickDraw',
        'text' => 'string',
        'multiline=' => 'bool|null',
      ],
    ],
    'imagick::readimageblob' => [
      'old' => [
        0 => 'bool',
        'image' => 'string',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'image' => 'string',
        'filename=' => 'null|string',
      ],
    ],
    'imagick::readimagefile' => [
      'old' => [
        0 => 'bool',
        'filehandle' => 'resource',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filehandle' => 'resource',
        'filename=' => 'null|string',
      ],
    ],
    'imagick::readimages' => [
      'old' => [
        0 => 'Imagick',
        'filenames' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filenames' => 'array<array-key, mixed>',
      ],
    ],
    'imagick::resizeimage' => [
      'old' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'filter' => 'int',
        'blur' => 'float',
        'bestfit=' => 'bool',
        'legacy=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'filter' => 'int',
        'blur' => 'float',
        'bestfit=' => 'bool',
        'legacy=' => 'bool',
      ],
    ],
    'imagick::rotateimage' => [
      'old' => [
        0 => 'bool',
        'background_color' => 'mixed',
        'degrees' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'background_color' => 'ImagickPixel|string',
        'degrees' => 'float',
      ],
    ],
    'imagick::rotationalblurimage' => [
      'old' => [
        0 => 'void',
        'angle' => 'string',
        'channel=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'angle' => 'float',
        'channel=' => 'int',
      ],
    ],
    'imagick::scaleimage' => [
      'old' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'bestfit=' => 'bool',
        'legacy=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'bestfit=' => 'bool',
        'legacy=' => 'bool',
      ],
    ],
    'imagick::selectiveblurimage' => [
      'old' => [
        0 => 'void',
        'radius' => 'float',
        'sigma' => 'float',
        'threshold' => 'float',
        'channel=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'radius' => 'float',
        'sigma' => 'float',
        'threshold' => 'float',
        'channel=' => 'int',
      ],
    ],
    'imagick::setantialias' => [
      'old' => [
        0 => 'int',
        'antialias' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'antialias' => 'bool',
      ],
    ],
    'imagick::setbackgroundcolor' => [
      'old' => [
        0 => 'bool',
        'background_color' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'background_color' => 'ImagickPixel|string',
      ],
    ],
    'imagick::setimageartifact' => [
      'old' => [
        0 => 'bool',
        'artifact' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'artifact' => 'string',
        'value' => 'null|string',
      ],
    ],
    'imagick::setimagebackgroundcolor' => [
      'old' => [
        0 => 'bool',
        'background_color' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'background_color' => 'ImagickPixel|string',
      ],
    ],
    'imagick::setimageblueprimary' => [
      'old' => [
        0 => 'bool',
        'x' => 'float',
        'y' => 'float',
        'z' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'x' => 'float',
        'y' => 'float',
        'z' => 'float',
      ],
    ],
    'imagick::setimagebordercolor' => [
      'old' => [
        0 => 'bool',
        'border_color' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'border_color' => 'ImagickPixel|string',
      ],
    ],
    'imagick::setimagechannelmask' => [
      'old' => [
        0 => 'mixed',
        'channel' => 'int',
      ],
      'new' => [
        0 => 'int',
        'channel' => 'int',
      ],
    ],
    'imagick::setimagegreenprimary' => [
      'old' => [
        0 => 'bool',
        'x' => 'float',
        'y' => 'float',
        'z' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'x' => 'float',
        'y' => 'float',
        'z' => 'float',
      ],
    ],
    'imagick::setimagemattecolor' => [
      'old' => [
        0 => 'bool',
        'matte_color' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'matte_color' => 'ImagickPixel|string',
      ],
    ],
    'imagick::setimageredprimary' => [
      'old' => [
        0 => 'bool',
        'x' => 'float',
        'y' => 'float',
        'z' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'x' => 'float',
        'y' => 'float',
        'z' => 'float',
      ],
    ],
    'imagick::setimagewhitepoint' => [
      'old' => [
        0 => 'bool',
        'x' => 'float',
        'y' => 'float',
        'z' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'x' => 'float',
        'y' => 'float',
        'z' => 'float',
      ],
    ],
    'imagick::setprogressmonitor' => [
      'old' => [
        0 => 'void',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'callback' => 'callable[impure]',
      ],
    ],
    'imagick::setregistry' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'string',
      ],
    ],
    'imagick::shearimage' => [
      'old' => [
        0 => 'bool',
        'background_color' => 'mixed',
        'x_shear' => 'float',
        'y_shear' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'background_color' => 'ImagickPixel|string',
        'x_shear' => 'float',
        'y_shear' => 'float',
      ],
    ],
    'imagick::similarityimage' => [
      'old' => [
        0 => 'Imagick',
        'image' => 'Imagick',
        '&offset=' => 'array<array-key, mixed>',
        '&similarity=' => 'float',
        'threshold=' => 'float',
        'metric=' => 'int',
      ],
      'new' => [
        0 => 'Imagick',
        'image' => 'Imagick',
        '&offset=' => 'array<array-key, mixed>|null',
        '&similarity=' => 'float|null',
        'threshold=' => 'float',
        'metric=' => 'int',
      ],
    ],
    'imagick::smushimages' => [
      'old' => [
        0 => 'Imagick',
        'stack' => 'string',
        'offset' => 'string',
      ],
      'new' => [
        0 => 'Imagick',
        'stack' => 'bool',
        'offset' => 'int',
      ],
    ],
    'imagick::statisticimage' => [
      'old' => [
        0 => 'void',
        'type' => 'int',
        'width' => 'int',
        'height' => 'int',
        'channel=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'type' => 'int',
        'width' => 'int',
        'height' => 'int',
        'channel=' => 'int',
      ],
    ],
    'imagick::subimagematch' => [
      'old' => [
        0 => 'Imagick',
        'image' => 'Imagick',
        '&w offset=' => 'array<array-key, mixed>',
        '&w similarity=' => 'float',
        'threshold=' => 'mixed',
        'metric=' => 'mixed',
      ],
      'new' => [
        0 => 'Imagick',
        'image' => 'Imagick',
        '&w offset=' => 'array<array-key, mixed>|null',
        '&w similarity=' => 'float|null',
        'threshold=' => 'float',
        'metric=' => 'int',
      ],
    ],
    'imagick::textureimage' => [
      'old' => [
        0 => 'bool',
        'texture' => 'Imagick',
      ],
      'new' => [
        0 => 'Imagick',
        'texture' => 'Imagick',
      ],
    ],
    'imagick::thumbnailimage' => [
      'old' => [
        0 => 'bool',
        'columns' => 'int',
        'rows' => 'int',
        'bestfit=' => 'bool',
        'fill=' => 'bool',
        'legacy=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'columns' => 'int|null',
        'rows' => 'int|null',
        'bestfit=' => 'bool',
        'fill=' => 'bool',
        'legacy=' => 'bool',
      ],
    ],
    'imagick::tintimage' => [
      'old' => [
        0 => 'bool',
        'tint_color' => 'mixed',
        'opacity_color' => 'mixed',
        'legacy=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'tint_color' => 'ImagickPixel|string',
        'opacity_color' => 'ImagickPixel|string',
        'legacy=' => 'bool',
      ],
    ],
    'imagick::transparentpaintimage' => [
      'old' => [
        0 => 'bool',
        'target_color' => 'mixed',
        'alpha' => 'float',
        'fuzz' => 'float',
        'invert' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'target_color' => 'ImagickPixel|string',
        'alpha' => 'float',
        'fuzz' => 'float',
        'invert' => 'bool',
      ],
    ],
    'imagick::whitethresholdimage' => [
      'old' => [
        0 => 'bool',
        'threshold_color' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'threshold_color' => 'ImagickPixel|string',
      ],
    ],
    'imagick::writeimage' => [
      'old' => [
        0 => 'bool',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filename=' => 'null|string',
      ],
    ],
    'imagick::writeimagefile' => [
      'old' => [
        0 => 'bool',
        'filehandle' => 'resource',
        'format=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'filehandle' => 'resource',
        'format=' => 'null|string',
      ],
    ],
    'imagick::writeimagesfile' => [
      'old' => [
        0 => 'bool',
        'filehandle' => 'resource',
        'format=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'filehandle' => 'resource',
        'format=' => 'null|string',
      ],
    ],
    'imagickdraw::getfont' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'imagickdraw::getfontfamily' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'imagickdraw::gettextdirection' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'imagickdraw::resetvectorgraphics' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'imagickdraw::setopacity' => [
      'old' => [
        0 => 'void',
        'opacity' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'opacity' => 'float',
      ],
    ],
    'imagickdraw::setresolution' => [
      'old' => [
        0 => 'void',
        'resolution_x' => 'float',
        'resolution_y' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'resolution_x' => 'float',
        'resolution_y' => 'float',
      ],
    ],
    'imagickdraw::setstrokedasharray' => [
      'old' => [
        0 => 'bool',
        'dashes' => 'list<float|int>',
      ],
      'new' => [
        0 => 'bool',
        'dashes' => 'list<float|int>|null',
      ],
    ],
    'imagickdraw::settextinterlinespacing' => [
      'old' => [
        0 => 'void',
        'spacing' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'spacing' => 'float',
      ],
    ],
    'imagickdraw::settextinterwordspacing' => [
      'old' => [
        0 => 'void',
        'spacing' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'spacing' => 'float',
      ],
    ],
    'imagickdraw::settextkerning' => [
      'old' => [
        0 => 'void',
        'kerning' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'kerning' => 'float',
      ],
    ],
    'imagickkernel::addunitykernel' => [
      'old' => [
        0 => 'void',
        'scale' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'scale' => 'float',
      ],
    ],
    'imagickkernel::frombuiltin' => [
      'old' => [
        0 => 'ImagickKernel',
        'kernel' => 'string',
        'shape' => 'string',
      ],
      'new' => [
        0 => 'ImagickKernel',
        'kernel' => 'int',
        'shape' => 'string',
      ],
    ],
    'imagickkernel::frommatrix' => [
      'old' => [
        0 => 'ImagickKernel',
        'matrix' => 'list<list<float>>',
        'origin=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'ImagickKernel',
        'matrix' => 'list<list<float>>',
        'origin=' => 'array<array-key, mixed>|null',
      ],
    ],
    'imagickkernel::scale' => [
      'old' => [
        0 => 'void',
        'scale' => 'mixed',
        'normalize_kernel=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'scale' => 'float',
        'normalize_kernel=' => 'int|null',
      ],
    ],
    'imagickpixel::__construct' => [
      'old' => [
        0 => 'void',
        'color=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'color=' => 'null|string',
      ],
    ],
    'imagickpixel::ispixelsimilar' => [
      'old' => [
        0 => 'bool',
        'color' => 'ImagickPixel',
        'fuzz' => 'float',
      ],
      'new' => [
        0 => 'bool|null',
        'color' => 'ImagickPixel',
        'fuzz' => 'float',
      ],
    ],
    'imagickpixel::ispixelsimilarquantum' => [
      'old' => [
        0 => 'bool',
        'color' => 'string',
        'fuzz_quantum_range_scaled_by_square_root_of_three' => 'string',
      ],
      'new' => [
        0 => 'bool|null',
        'color' => 'string',
        'fuzz_quantum_range_scaled_by_square_root_of_three' => 'float',
      ],
    ],
    'imagickpixel::issimilar' => [
      'old' => [
        0 => 'bool',
        'color' => 'ImagickPixel',
        'fuzz_quantum_range_scaled_by_square_root_of_three' => 'float',
      ],
      'new' => [
        0 => 'bool|null',
        'color' => 'ImagickPixel',
        'fuzz_quantum_range_scaled_by_square_root_of_three' => 'float',
      ],
    ],
    'imagickpixel::setcolorcount' => [
      'old' => [
        0 => 'void',
        'color_count' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'color_count' => 'int',
      ],
    ],
    'imagickpixel::setcolorvaluequantum' => [
      'old' => [
        0 => 'void',
        'color' => 'int',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'color' => 'int',
        'value' => 'float',
      ],
    ],
    'imagickpixel::setindex' => [
      'old' => [
        0 => 'void',
        'index' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'index' => 'float',
      ],
    ],
    'imagickpixeliterator::getcurrentiteratorrow' => [
      'old' => [
        0 => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
      ],
    ],
    'imagickpixeliterator::getnextiteratorrow' => [
      'old' => [
        0 => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
      ],
    ],
    'imagickpixeliterator::key' => [
      'old' => [
        0 => 'int|string',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'imap_8bit' => [
      'old' => [
        0 => 'false|string',
        'text' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'imap_append' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'folder' => 'string',
        'message' => 'string',
        'options=' => 'string',
        'date=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'folder' => 'string',
        'message' => 'string',
        'options=' => 'null|string',
        'internal_date=' => 'null|string',
      ],
    ],
    'imap_base64' => [
      'old' => [
        0 => 'false|string',
        'text' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'imap_binary' => [
      'old' => [
        0 => 'false|string',
        'text' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'imap_body' => [
      'old' => [
        0 => 'false|string',
        'stream_id' => 'resource',
        'msg_no' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
    ],
    'imap_bodystruct' => [
      'old' => [
        0 => 'false|stdClass',
        'stream_id' => 'resource',
        'msg_no' => 'int',
        'section' => 'string',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
        'message_num' => 'int',
        'section' => 'string',
      ],
    ],
    'imap_check' => [
      'old' => [
        0 => 'false|stdClass',
        'stream_id' => 'resource',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
      ],
    ],
    'imap_clearflag_full' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
    ],
    'imap_close' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'flags=' => 'int',
      ],
    ],
    'imap_create' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
    ],
    'imap_createmailbox' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
    ],
    'imap_delete' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'msg_no' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_deletemailbox' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
    ],
    'imap_expunge' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
      ],
    ],
    'imap_fetch_overview' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'sequence' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'sequence' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchbody' => [
      'old' => [
        0 => 'false|string',
        'stream_id' => 'resource',
        'msg_no' => 'int',
        'section' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'section' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchheader' => [
      'old' => [
        0 => 'false|string',
        'stream_id' => 'resource',
        'msg_no' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchmime' => [
      'old' => [
        0 => 'false|string',
        'stream_id' => 'resource',
        'msg_no' => 'int',
        'section' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'section' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchstructure' => [
      'old' => [
        0 => 'false|stdClass',
        'stream_id' => 'resource',
        'msg_no' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
    ],
    'imap_fetchtext' => [
      'old' => [
        0 => 'false|string',
        'stream_id' => 'resource',
        'msg_no' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'imap' => 'resource',
        'message_num' => 'int',
        'flags=' => 'int',
      ],
    ],
    'imap_gc' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'flags' => 'int',
      ],
    ],
    'imap_get_quota' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'qroot' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'quota_root' => 'string',
      ],
    ],
    'imap_get_quotaroot' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'mbox' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
    ],
    'imap_getacl' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
    ],
    'imap_getmailboxes' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_getsubscribed' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_headerinfo' => [
      'old' => [
        0 => 'false|stdClass',
        'stream_id' => 'resource',
        'msg_no' => 'int',
        'from_length=' => 'int',
        'subject_length=' => 'int',
        'default_host=' => 'null|string',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
        'message_num' => 'int',
        'from_length=' => 'int',
        'subject_length=' => 'int',
      ],
    ],
    'imap_headers' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
      ],
    ],
    'imap_list' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_listmailbox' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_listscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
    ],
    'imap_listsubscribed' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_lsub' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
      ],
    ],
    'imap_mail' => [
      'old' => [
        0 => 'bool',
        'to' => 'string',
        'subject' => 'string',
        'message' => 'string',
        'additional_headers=' => 'string',
        'cc=' => 'string',
        'bcc=' => 'string',
        'rpath=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'to' => 'string',
        'subject' => 'string',
        'message' => 'string',
        'additional_headers=' => 'null|string',
        'cc=' => 'null|string',
        'bcc=' => 'null|string',
        'return_path=' => 'null|string',
      ],
    ],
    'imap_mail_compose' => [
      'old' => [
        0 => 'false|string',
        'envelope' => 'array<array-key, mixed>',
        'body' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'envelope' => 'array<array-key, mixed>',
        'bodies' => 'array<array-key, mixed>',
      ],
    ],
    'imap_mail_copy' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'msglist' => 'string',
        'mailbox' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'message_nums' => 'string',
        'mailbox' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_mail_move' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'sequence' => 'string',
        'mailbox' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'message_nums' => 'string',
        'mailbox' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_mailboxmsginfo' => [
      'old' => [
        0 => 'stdClass',
        'stream_id' => 'resource',
      ],
      'new' => [
        0 => 'stdClass',
        'imap' => 'resource',
      ],
    ],
    'imap_mime_header_decode' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'str' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'string' => 'string',
      ],
    ],
    'imap_msgno' => [
      'old' => [
        0 => 'int',
        'stream_id' => 'resource',
        'unique_msg_id' => 'int',
      ],
      'new' => [
        0 => 'int',
        'imap' => 'resource',
        'message_uid' => 'int',
      ],
    ],
    'imap_mutf7_to_utf8' => [
      'old' => [
        0 => 'false|string',
        'in' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'imap_num_msg' => [
      'old' => [
        0 => 'false|int',
        'stream_id' => 'resource',
      ],
      'new' => [
        0 => 'false|int',
        'imap' => 'resource',
      ],
    ],
    'imap_num_recent' => [
      'old' => [
        0 => 'int',
        'stream_id' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'imap' => 'resource',
      ],
    ],
    'imap_open' => [
      'old' => [
        0 => 'false|resource',
        'mailbox' => 'string',
        'user' => 'string',
        'password' => 'string',
        'options=' => 'int',
        'n_retries=' => 'int',
        'params=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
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
        'stream_id' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
      ],
    ],
    'imap_qprint' => [
      'old' => [
        0 => 'false|string',
        'text' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'imap_rename' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'old_name' => 'string',
        'new_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'imap_renamemailbox' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'old_name' => 'string',
        'new_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'imap_reopen' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'mailbox' => 'string',
        'options=' => 'int',
        'n_retries=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
        'flags=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'imap_rfc822_parse_adrlist' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'address_string' => 'string',
        'default_host' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'string' => 'string',
        'default_hostname' => 'string',
      ],
    ],
    'imap_rfc822_parse_headers' => [
      'old' => [
        0 => 'stdClass',
        'headers' => 'string',
        'default_host=' => 'string',
      ],
      'new' => [
        0 => 'stdClass',
        'headers' => 'string',
        'default_hostname=' => 'string',
      ],
    ],
    'imap_rfc822_write_address' => [
      'old' => [
        0 => 'false|string',
        'mailbox' => 'string',
        'host' => 'string',
        'personal' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'mailbox' => 'string',
        'hostname' => 'string',
        'personal' => 'string',
      ],
    ],
    'imap_savebody' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'file' => 'resource|string',
        'msg_no' => 'int',
        'section=' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'file' => 'resource|string',
        'message_num' => 'int',
        'section=' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_scan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
    ],
    'imap_scanmailbox' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'ref' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'reference' => 'string',
        'pattern' => 'string',
        'content' => 'string',
      ],
    ],
    'imap_search' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'criteria' => 'string',
        'options=' => 'int',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'criteria' => 'string',
        'flags=' => 'int',
        'charset=' => 'string',
      ],
    ],
    'imap_set_quota' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'qroot' => 'string',
        'mailbox_size' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'quota_root' => 'string',
        'mailbox_size' => 'int',
      ],
    ],
    'imap_setacl' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'mailbox' => 'string',
        'id' => 'string',
        'rights' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
        'user_id' => 'string',
        'rights' => 'string',
      ],
    ],
    'imap_setflag_full' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'sequence' => 'string',
        'flag' => 'string',
        'options=' => 'int',
      ],
    ],
    'imap_sort' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'criteria' => 'int',
        'reverse' => 'int',
        'options=' => 'int',
        'search_criteria=' => 'string',
        'charset=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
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
        'stream_id' => 'resource',
        'mailbox' => 'string',
        'options' => 'int',
      ],
      'new' => [
        0 => 'false|stdClass',
        'imap' => 'resource',
        'mailbox' => 'string',
        'flags' => 'int',
      ],
    ],
    'imap_subscribe' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
    ],
    'imap_thread' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'stream_id' => 'resource',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'imap' => 'resource',
        'flags=' => 'int',
      ],
    ],
    'imap_uid' => [
      'old' => [
        0 => 'false|int',
        'stream_id' => 'resource',
        'msg_no' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'imap' => 'resource',
        'message_num' => 'int',
      ],
    ],
    'imap_undelete' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'msg_no' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'message_nums' => 'string',
        'flags=' => 'int',
      ],
    ],
    'imap_unsubscribe' => [
      'old' => [
        0 => 'bool',
        'stream_id' => 'resource',
        'mailbox' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'imap' => 'resource',
        'mailbox' => 'string',
      ],
    ],
    'imap_utf7_decode' => [
      'old' => [
        0 => 'false|string',
        'buf' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'imap_utf7_encode' => [
      'old' => [
        0 => 'string',
        'buf' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'imap_utf8_to_mutf7' => [
      'old' => [
        0 => 'false|string',
        'in' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
      ],
    ],
    'implode' => [
      'old' => [
        0 => 'string',
        'glue' => 'string',
        'pieces' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'string',
        'separator' => 'string',
        'array=' => 'array<array-key, mixed>|null',
      ],
    ],
    'inet_ntop' => [
      'old' => [
        0 => 'false|string',
        'in_addr' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ip' => 'string',
      ],
    ],
    'inet_pton' => [
      'old' => [
        0 => 'false|string',
        'ip_address' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ip' => 'string',
      ],
    ],
    'inflate_add' => [
      'old' => [
        0 => 'false|string',
        'context' => 'resource',
        'encoded_data' => 'string',
        'flush_mode=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'context' => 'InflateContext',
        'data' => 'string',
        'flush_mode=' => 'int',
      ],
    ],
    'inflate_get_read_len' => [
      'old' => [
        0 => 'int',
        'resource' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'context' => 'InflateContext',
      ],
    ],
    'inflate_get_status' => [
      'old' => [
        0 => 'int',
        'resource' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'context' => 'InflateContext',
      ],
    ],
    'inflate_init' => [
      'old' => [
        0 => 'false|resource',
        'encoding' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'InflateContext|false',
        'encoding' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'ini_alter' => [
      'old' => [
        0 => 'false|string',
        'varname' => 'string',
        'newvalue' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'option' => 'string',
        'value' => 'string',
      ],
    ],
    'ini_get' => [
      'old' => [
        0 => 'false|string',
        'varname' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'option' => 'string',
      ],
    ],
    'ini_restore' => [
      'old' => [
        0 => 'void',
        'varname' => 'string',
      ],
      'new' => [
        0 => 'void',
        'option' => 'string',
      ],
    ],
    'ini_set' => [
      'old' => [
        0 => 'false|string',
        'varname' => 'string',
        'newvalue' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'option' => 'string',
        'value' => 'string',
      ],
    ],
    'intdiv' => [
      'old' => [
        0 => 'int',
        'dividend' => 'int',
        'divisor' => 'int',
      ],
      'new' => [
        0 => 'int',
        'num1' => 'int',
        'num2' => 'int',
      ],
    ],
    'interface_exists' => [
      'old' => [
        0 => 'bool',
        'classname' => 'string',
        'autoload=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'interface' => 'string',
        'autoload=' => 'bool',
      ],
    ],
    'intl_error_name' => [
      'old' => [
        0 => 'string',
        'arg1' => 'int',
      ],
      'new' => [
        0 => 'string',
        'errorCode' => 'int',
      ],
    ],
    'intl_is_failure' => [
      'old' => [
        0 => 'bool',
        'arg1' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'errorCode' => 'int',
      ],
    ],
    'intlbreakiterator::getlocale' => [
      'old' => [
        0 => 'false|string',
        'locale_type' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'type' => 'int',
      ],
    ],
    'intlbreakiterator::getpartsiterator' => [
      'old' => [
        0 => 'IntlPartsIterator',
        'key_type=' => 'string',
      ],
      'new' => [
        0 => 'IntlPartsIterator',
        'type=' => 'string',
      ],
    ],
    'intlcal_add' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'field' => 'int',
        'amount' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'field' => 'int',
        'value' => 'int',
      ],
    ],
    'intlcal_after' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'otherCalendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlcal_before' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'otherCalendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlcal_create_instance' => [
      'old' => [
        0 => 'IntlCalendar|null',
        'timeZone=' => 'mixed',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlCalendar|null',
        'timezone=' => 'mixed',
        'locale=' => 'null|string',
      ],
    ],
    'intlcal_equals' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'otherCalendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlcal_field_difference' => [
      'old' => [
        0 => 'false|int',
        'calendar' => 'IntlCalendar',
        'when' => 'float',
        'field' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'calendar' => 'IntlCalendar',
        'timestamp' => 'float',
        'field' => 'int',
      ],
    ],
    'intlcal_from_date_time' => [
      'old' => [
        0 => 'IntlCalendar|null',
        'dateTime' => 'DateTime|string',
      ],
      'new' => [
        0 => 'IntlCalendar|null',
        'datetime' => 'DateTime|string',
        'locale=' => 'null|string',
      ],
    ],
    'intlcal_get_keyword_values_for_locale' => [
      'old' => [
        0 => 'IntlIterator|false',
        'key' => 'string',
        'locale' => 'string',
        'commonlyUsed' => 'bool',
      ],
      'new' => [
        0 => 'IntlIterator|false',
        'keyword' => 'string',
        'locale' => 'string',
        'onlyCommon' => 'bool',
      ],
    ],
    'intlcal_get_locale' => [
      'old' => [
        0 => 'string',
        'calendar' => 'IntlCalendar',
        'localeType' => 'int',
      ],
      'new' => [
        0 => 'string',
        'calendar' => 'IntlCalendar',
        'type' => 'int',
      ],
    ],
    'intlcal_is_equivalent_to' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'otherCalendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlcal_is_weekend' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'date=' => 'float|null',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'timestamp=' => 'float|null',
      ],
    ],
    'intlcal_roll' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'field' => 'int',
        'amountOrUpOrDown=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'field' => 'int',
        'value' => 'mixed',
      ],
    ],
    'intlcal_set' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'fieldOrYear' => 'int',
        'valueOrMonth' => 'int',
        'dayOfMonth=' => 'mixed',
        'hour=' => 'mixed',
        'minute=' => 'mixed',
        'second=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
    ],
    'intlcal_set_lenient' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'isLenient' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'lenient' => 'bool',
      ],
    ],
    'intlcal_set_repeated_wall_time_option' => [
      'old' => [
        0 => 'true',
        'calendar' => 'IntlCalendar',
        'wallTimeOption' => 'int',
      ],
      'new' => [
        0 => 'true',
        'calendar' => 'IntlCalendar',
        'option' => 'int',
      ],
    ],
    'intlcal_set_skipped_wall_time_option' => [
      'old' => [
        0 => 'true',
        'calendar' => 'IntlCalendar',
        'wallTimeOption' => 'int',
      ],
      'new' => [
        0 => 'true',
        'calendar' => 'IntlCalendar',
        'option' => 'int',
      ],
    ],
    'intlcal_set_time' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'date' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'timestamp' => 'float',
      ],
    ],
    'intlcal_set_time_zone' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'timeZone' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'timezone' => 'mixed',
      ],
    ],
    'intlcalendar::add' => [
      'old' => [
        0 => 'bool',
        'field' => 'int',
        'amount' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'field' => 'int',
        'value' => 'int',
      ],
    ],
    'intlcalendar::after' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlcalendar::before' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlcalendar::createinstance' => [
      'old' => [
        0 => 'IntlCalendar|null',
        'timeZone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlCalendar|null',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'locale=' => 'null|string',
      ],
    ],
    'intlcalendar::equals' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlcalendar::fielddifference' => [
      'old' => [
        0 => 'false|int',
        'when' => 'float',
        'field' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'timestamp' => 'float',
        'field' => 'int',
      ],
    ],
    'intlcalendar::fromdatetime' => [
      'old' => [
        0 => 'IntlCalendar|null',
        'dateTime' => 'DateTime|string',
      ],
      'new' => [
        0 => 'IntlCalendar|null',
        'datetime' => 'DateTime|string',
        'locale=' => 'null|string',
      ],
    ],
    'intlcalendar::getkeywordvaluesforlocale' => [
      'old' => [
        0 => 'IntlIterator|false',
        'key' => 'string',
        'locale' => 'string',
        'commonlyUsed' => 'bool',
      ],
      'new' => [
        0 => 'IntlIterator|false',
        'keyword' => 'string',
        'locale' => 'string',
        'onlyCommon' => 'bool',
      ],
    ],
    'intlcalendar::getlocale' => [
      'old' => [
        0 => 'false|string',
        'localeType' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'type' => 'int',
      ],
    ],
    'intlcalendar::isequivalentto' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlcalendar::isweekend' => [
      'old' => [
        0 => 'bool',
        'date=' => 'float|null',
      ],
      'new' => [
        0 => 'bool',
        'timestamp=' => 'float|null',
      ],
    ],
    'intlcalendar::roll' => [
      'old' => [
        0 => 'bool',
        'field' => 'int',
        'amountOrUpOrDown' => 'bool|int',
      ],
      'new' => [
        0 => 'bool',
        'field' => 'int',
        'value' => 'bool|int',
      ],
    ],
    'intlcalendar::set' => [
      'old' => [
        0 => 'bool',
        'fieldOrYear' => 'int',
        'valueOrMonth' => 'int',
        'dayOfMonth=' => 'mixed',
        'hour=' => 'mixed',
        'minute=' => 'mixed',
        'second=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
    ],
    'intlcalendar::setlenient' => [
      'old' => [
        0 => 'true',
        'isLenient' => 'bool',
      ],
      'new' => [
        0 => 'true',
        'lenient' => 'bool',
      ],
    ],
    'intlcalendar::setminimaldaysinfirstweek' => [
      'old' => [
        0 => 'bool',
        'numberOfDays' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'days' => 'int',
      ],
    ],
    'intlcalendar::setrepeatedwalltimeoption' => [
      'old' => [
        0 => 'true',
        'wallTimeOption' => 'int',
      ],
      'new' => [
        0 => 'true',
        'option' => 'int',
      ],
    ],
    'intlcalendar::setskippedwalltimeoption' => [
      'old' => [
        0 => 'true',
        'wallTimeOption' => 'int',
      ],
      'new' => [
        0 => 'true',
        'option' => 'int',
      ],
    ],
    'intlcalendar::settime' => [
      'old' => [
        0 => 'bool',
        'date' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'timestamp' => 'float',
      ],
    ],
    'intlcalendar::settimezone' => [
      'old' => [
        0 => 'bool',
        'timeZone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
      'new' => [
        0 => 'bool',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
    ],
    'intlchar::charfromname' => [
      'old' => [
        0 => 'int|null',
        'characterName' => 'string',
        'nameChoice=' => 'int',
      ],
      'new' => [
        0 => 'int|null',
        'name' => 'string',
        'type=' => 'int',
      ],
    ],
    'intlchar::charname' => [
      'old' => [
        0 => 'null|string',
        'codepoint' => 'int|string',
        'nameChoice=' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'codepoint' => 'int|string',
        'type=' => 'int',
      ],
    ],
    'intlchar::digit' => [
      'old' => [
        0 => 'false|int|null',
        'codepoint' => 'int|string',
        'radix=' => 'int',
      ],
      'new' => [
        0 => 'false|int|null',
        'codepoint' => 'int|string',
        'base=' => 'int',
      ],
    ],
    'intlchar::enumcharnames' => [
      'old' => [
        0 => 'bool|null',
        'start' => 'int|string',
        'limit' => 'int|string',
        'callback' => 'callable[impure](int, int, int):void',
        'nameChoice=' => 'int',
      ],
      'new' => [
        0 => 'bool|null',
        'start' => 'int|string',
        'end' => 'int|string',
        'callback' => 'callable[impure](int, int, int):void',
        'type=' => 'int',
      ],
    ],
    'intlchar::enumchartypes' => [
      'old' => [
        0 => 'void',
        'callback=' => 'callable[impure](int, int, int):void',
      ],
      'new' => [
        0 => 'void',
        'callback' => 'callable[impure](int, int, int):void',
      ],
    ],
    'intlchar::fordigit' => [
      'old' => [
        0 => 'int',
        'digit' => 'int',
        'radix=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'digit' => 'int',
        'base=' => 'int',
      ],
    ],
    'intlchar::getpropertyname' => [
      'old' => [
        0 => 'false|string',
        'property' => 'int',
        'nameChoice=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'property' => 'int',
        'type=' => 'int',
      ],
    ],
    'intlchar::getpropertyvaluename' => [
      'old' => [
        0 => 'false|string',
        'property' => 'int',
        'value' => 'int',
        'nameChoice=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'property' => 'int',
        'value' => 'int',
        'type=' => 'int',
      ],
    ],
    'intlcodepointbreakiterator::getlocale' => [
      'old' => [
        0 => 'false|string',
        'locale_type' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'type' => 'int',
      ],
    ],
    'intlcodepointbreakiterator::getpartsiterator' => [
      'old' => [
        0 => 'IntlPartsIterator',
        'key_type=' => 'string',
      ],
      'new' => [
        0 => 'IntlPartsIterator',
        'type=' => 'string',
      ],
    ],
    'intldateformatter::__construct' => [
      'old' => [
        0 => 'void',
        'locale' => 'null|string',
        'datetype' => 'int|null',
        'timetype' => 'int|null',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
      'new' => [
        0 => 'void',
        'locale' => 'null|string',
        'dateType' => 'int',
        'timeType' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
    ],
    'intldateformatter::create' => [
      'old' => [
        0 => 'IntlDateFormatter|null',
        'locale' => 'null|string',
        'datetype' => 'int|null',
        'timetype' => 'int|null',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlDateFormatter|null',
        'locale' => 'null|string',
        'dateType' => 'int',
        'timeType' => 'int',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'calendar=' => 'IntlCalendar|int|null',
        'pattern=' => 'null|string',
      ],
    ],
    'intldateformatter::format' => [
      'old' => [
        0 => 'false|string',
        'args=' => 'DateTimeInterface|IntlCalendar|array{0?: int, 1?: int, 2?: int, 3?: int, 4?: int, 5?: int, 6?: int, 7?: int, 8?: int, tm_hour?: int, tm_isdst?: int, tm_mday?: int, tm_min?: int, tm_mon?: int, tm_sec?: int, tm_wday?: int, tm_yday?: int, tm_year?: int}|float|int|string',
        'array=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'datetime' => 'DateTimeInterface|IntlCalendar|array{0?: int, 1?: int, 2?: int, 3?: int, 4?: int, 5?: int, 6?: int, 7?: int, 8?: int, tm_hour?: int, tm_isdst?: int, tm_mday?: int, tm_min?: int, tm_mon?: int, tm_sec?: int, tm_wday?: int, tm_yday?: int, tm_year?: int}|float|int|string',
      ],
    ],
    'intldateformatter::formatobject' => [
      'old' => [
        0 => 'false|string',
        'object' => 'DateTime|IntlCalendar',
        'format=' => 'array{0: int, 1: int}|int|null|string',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'false|string',
        'datetime' => 'DateTimeInterface|IntlCalendar',
        'format=' => 'array{0: int, 1: int}|int|null|string',
        'locale=' => 'null|string',
      ],
    ],
    'intldateformatter::getcalendar' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'false|int',
      ],
    ],
    'intldateformatter::getcalendarobject' => [
      'old' => [
        0 => 'IntlCalendar',
      ],
      'new' => [
        0 => 'IntlCalendar|false|null',
      ],
    ],
    'intldateformatter::getdatetype' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'false|int',
      ],
    ],
    'intldateformatter::getlocale' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'type=' => 'int',
      ],
    ],
    'intldateformatter::getpattern' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'false|string',
      ],
    ],
    'intldateformatter::gettimetype' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'false|int',
      ],
    ],
    'intldateformatter::gettimezoneid' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'false|string',
      ],
    ],
    'intldateformatter::localtime' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'string' => 'string',
        '&position=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'string' => 'string',
        '&offset=' => 'int',
      ],
    ],
    'intldateformatter::parse' => [
      'old' => [
        0 => 'float|int',
        'string' => 'string',
        '&position=' => 'int',
      ],
      'new' => [
        0 => 'false|float|int',
        'string' => 'string',
        '&offset=' => 'int',
      ],
    ],
    'intldateformatter::setcalendar' => [
      'old' => [
        0 => 'bool',
        'which' => 'IntlCalendar|int|null',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar|int|null',
      ],
    ],
    'intldateformatter::setlenient' => [
      'old' => [
        0 => 'bool',
        'lenient' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'lenient' => 'bool',
      ],
    ],
    'intldateformatter::settimezone' => [
      'old' => [
        0 => 'false|null',
        'zone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
      'new' => [
        0 => 'false|null',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
    ],
    'intlgregcal_create_instance' => [
      'old' => [
        0 => 'IntlGregorianCalendar|null',
        'timeZoneOrYear=' => 'DateTimeZone|IntlTimeZone|null|string',
        'localeOrMonth=' => 'int|null|string',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
      'new' => [
        0 => 'IntlGregorianCalendar|null',
        'timezoneOrYear=' => 'DateTimeZone|IntlTimeZone|null|string',
        'localeOrMonth=' => 'int|null|string',
        'day=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
    ],
    'intlgregcal_set_gregorian_change' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlGregorianCalendar',
        'date' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlGregorianCalendar',
        'timestamp' => 'float',
      ],
    ],
    'intlgregoriancalendar::add' => [
      'old' => [
        0 => 'bool',
        'field' => 'int',
        'amount' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'field' => 'int',
        'value' => 'int',
      ],
    ],
    'intlgregoriancalendar::after' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlgregoriancalendar::before' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlgregoriancalendar::createinstance' => [
      'old' => [
        0 => 'IntlGregorianCalendar|null',
        'timeZone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlGregorianCalendar|null',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'locale=' => 'null|string',
      ],
    ],
    'intlgregoriancalendar::equals' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlgregoriancalendar::fielddifference' => [
      'old' => [
        0 => 'false|int',
        'when' => 'float',
        'field' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'timestamp' => 'float',
        'field' => 'int',
      ],
    ],
    'intlgregoriancalendar::fromdatetime' => [
      'old' => [
        0 => 'IntlCalendar|null',
        'dateTime' => 'DateTime|string',
      ],
      'new' => [
        0 => 'IntlCalendar|null',
        'datetime' => 'DateTime|string',
        'locale=' => 'null|string',
      ],
    ],
    'intlgregoriancalendar::getkeywordvaluesforlocale' => [
      'old' => [
        0 => 'IntlIterator|false',
        'key' => 'string',
        'locale' => 'string',
        'commonlyUsed' => 'bool',
      ],
      'new' => [
        0 => 'IntlIterator|false',
        'keyword' => 'string',
        'locale' => 'string',
        'onlyCommon' => 'bool',
      ],
    ],
    'intlgregoriancalendar::getlocale' => [
      'old' => [
        0 => 'false|string',
        'localeType' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'type' => 'int',
      ],
    ],
    'intlgregoriancalendar::isequivalentto' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlCalendar',
      ],
    ],
    'intlgregoriancalendar::isweekend' => [
      'old' => [
        0 => 'bool',
        'date=' => 'float|null',
      ],
      'new' => [
        0 => 'bool',
        'timestamp=' => 'float|null',
      ],
    ],
    'intlgregoriancalendar::roll' => [
      'old' => [
        0 => 'bool',
        'field' => 'int',
        'amountOrUpOrDown' => 'bool|int',
      ],
      'new' => [
        0 => 'bool',
        'field' => 'int',
        'value' => 'bool|int',
      ],
    ],
    'intlgregoriancalendar::set' => [
      'old' => [
        0 => 'bool',
        'fieldOrYear' => 'int',
        'valueOrMonth' => 'int',
        'dayOfMonth=' => 'mixed',
        'hour=' => 'mixed',
        'minute=' => 'mixed',
        'second=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'year' => 'int',
        'month' => 'int',
        'dayOfMonth=' => 'int',
        'hour=' => 'int',
        'minute=' => 'int',
        'second=' => 'int',
      ],
    ],
    'intlgregoriancalendar::setgregorianchange' => [
      'old' => [
        0 => 'bool',
        'date' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'timestamp' => 'float',
      ],
    ],
    'intlgregoriancalendar::setlenient' => [
      'old' => [
        0 => 'true',
        'isLenient' => 'bool',
      ],
      'new' => [
        0 => 'true',
        'lenient' => 'bool',
      ],
    ],
    'intlgregoriancalendar::setminimaldaysinfirstweek' => [
      'old' => [
        0 => 'bool',
        'numberOfDays' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'days' => 'int',
      ],
    ],
    'intlgregoriancalendar::setrepeatedwalltimeoption' => [
      'old' => [
        0 => 'true',
        'wallTimeOption' => 'int',
      ],
      'new' => [
        0 => 'true',
        'option' => 'int',
      ],
    ],
    'intlgregoriancalendar::setskippedwalltimeoption' => [
      'old' => [
        0 => 'true',
        'wallTimeOption' => 'int',
      ],
      'new' => [
        0 => 'true',
        'option' => 'int',
      ],
    ],
    'intlgregoriancalendar::settime' => [
      'old' => [
        0 => 'bool',
        'date' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'timestamp' => 'float',
      ],
    ],
    'intlgregoriancalendar::settimezone' => [
      'old' => [
        0 => 'bool',
        'timeZone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
      'new' => [
        0 => 'bool',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
    ],
    'intlrulebasedbreakiterator::__construct' => [
      'old' => [
        0 => 'void',
        'rules' => 'string',
        'areCompiled=' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'rules' => 'string',
        'compiled=' => 'bool',
      ],
    ],
    'intlrulebasedbreakiterator::getlocale' => [
      'old' => [
        0 => 'false|string',
        'locale_type' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'type' => 'int',
      ],
    ],
    'intlrulebasedbreakiterator::getpartsiterator' => [
      'old' => [
        0 => 'IntlPartsIterator',
        'key_type=' => 'string',
      ],
      'new' => [
        0 => 'IntlPartsIterator',
        'type=' => 'string',
      ],
    ],
    'intltimezone::countequivalentids' => [
      'old' => [
        0 => 'false|int',
        'zoneId' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'timezoneId' => 'string',
      ],
    ],
    'intltimezone::createtimezone' => [
      'old' => [
        0 => 'IntlTimeZone|null',
        'zoneId' => 'string',
      ],
      'new' => [
        0 => 'IntlTimeZone|null',
        'timezoneId' => 'string',
      ],
    ],
    'intltimezone::createtimezoneidenumeration' => [
      'old' => [
        0 => 'IntlIterator|false',
        'zoneType' => 'int',
        'region=' => 'null|string',
        'rawOffset=' => 'int|null',
      ],
      'new' => [
        0 => 'IntlIterator|false',
        'type' => 'int',
        'region=' => 'null|string',
        'rawOffset=' => 'int|null',
      ],
    ],
    'intltimezone::fromdatetimezone' => [
      'old' => [
        0 => 'IntlTimeZone|null',
        'zoneId' => 'DateTimeZone',
      ],
      'new' => [
        0 => 'IntlTimeZone|null',
        'timezone' => 'DateTimeZone',
      ],
    ],
    'intltimezone::getcanonicalid' => [
      'old' => [
        0 => 'false|string',
        'zoneId' => 'string',
        '&w isSystemID=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'timezoneId' => 'string',
        '&w isSystemId=' => 'bool',
      ],
    ],
    'intltimezone::getdisplayname' => [
      'old' => [
        0 => 'false|string',
        'isDaylight=' => 'bool',
        'style=' => 'int',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'false|string',
        'dst=' => 'bool',
        'style=' => 'int',
        'locale=' => 'null|string',
      ],
    ],
    'intltimezone::getequivalentid' => [
      'old' => [
        0 => 'false|string',
        'zoneId' => 'string',
        'index' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'timezoneId' => 'string',
        'offset' => 'int',
      ],
    ],
    'intltimezone::getidforwindowsid' => [
      'old' => [
        0 => 'false|string',
        'timezone' => 'string',
        'region=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'timezoneId' => 'string',
        'region=' => 'null|string',
      ],
    ],
    'intltimezone::getoffset' => [
      'old' => [
        0 => 'bool',
        'date' => 'float',
        'local' => 'bool',
        '&w rawOffset' => 'int',
        '&w dstOffset' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'timestamp' => 'float',
        'local' => 'bool',
        '&w rawOffset' => 'int',
        '&w dstOffset' => 'int',
      ],
    ],
    'intltimezone::getregion' => [
      'old' => [
        0 => 'false|string',
        'zoneId' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'timezoneId' => 'string',
      ],
    ],
    'intltimezone::getwindowsid' => [
      'old' => [
        0 => 'false|string',
        'timezone' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'timezoneId' => 'string',
      ],
    ],
    'intltimezone::hassamerules' => [
      'old' => [
        0 => 'bool',
        'otherTimeZone' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'bool',
        'other' => 'IntlTimeZone',
      ],
    ],
    'intltz_count_equivalent_ids' => [
      'old' => [
        0 => 'false|int',
        'zoneId' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'timezoneId' => 'string',
      ],
    ],
    'intltz_create_time_zone' => [
      'old' => [
        0 => 'IntlTimeZone|null',
        'zoneId' => 'string',
      ],
      'new' => [
        0 => 'IntlTimeZone|null',
        'timezoneId' => 'string',
      ],
    ],
    'intltz_from_date_time_zone' => [
      'old' => [
        0 => 'IntlTimeZone|null',
        'dateTimeZone' => 'DateTimeZone',
      ],
      'new' => [
        0 => 'IntlTimeZone|null',
        'timezone' => 'DateTimeZone',
      ],
    ],
    'intltz_get_canonical_id' => [
      'old' => [
        0 => 'false|string',
        'zoneId' => 'string',
        '&w isSystemID=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'timezoneId' => 'string',
        '&w isSystemId=' => 'bool',
      ],
    ],
    'intltz_get_display_name' => [
      'old' => [
        0 => 'false|string',
        'timeZone' => 'IntlTimeZone',
        'isDaylight=' => 'bool',
        'style=' => 'int',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'false|string',
        'timezone' => 'IntlTimeZone',
        'dst=' => 'bool',
        'style=' => 'int',
        'locale=' => 'null|string',
      ],
    ],
    'intltz_get_dst_savings' => [
      'old' => [
        0 => 'int',
        'timeZone' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'int',
        'timezone' => 'IntlTimeZone',
      ],
    ],
    'intltz_get_equivalent_id' => [
      'old' => [
        0 => 'false|string',
        'zoneId' => 'string',
        'index' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'timezoneId' => 'string',
        'offset' => 'int',
      ],
    ],
    'intltz_get_error_code' => [
      'old' => [
        0 => 'int',
        'timeZone' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'int',
        'timezone' => 'IntlTimeZone',
      ],
    ],
    'intltz_get_error_message' => [
      'old' => [
        0 => 'string',
        'timeZone' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'string',
        'timezone' => 'IntlTimeZone',
      ],
    ],
    'intltz_get_id' => [
      'old' => [
        0 => 'string',
        'timeZone' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'string',
        'timezone' => 'IntlTimeZone',
      ],
    ],
    'intltz_get_offset' => [
      'old' => [
        0 => 'bool',
        'timeZone' => 'IntlTimeZone',
        'date' => 'float',
        'local' => 'bool',
        '&w rawOffset' => 'int',
        '&w dstOffset' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'timezone' => 'IntlTimeZone',
        'timestamp' => 'float',
        'local' => 'bool',
        '&w rawOffset' => 'int',
        '&w dstOffset' => 'int',
      ],
    ],
    'intltz_get_raw_offset' => [
      'old' => [
        0 => 'int',
        'timeZone' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'int',
        'timezone' => 'IntlTimeZone',
      ],
    ],
    'intltz_has_same_rules' => [
      'old' => [
        0 => 'bool',
        'timeZone' => 'IntlTimeZone',
        'otherTimeZone=' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'bool',
        'timezone' => 'IntlTimeZone',
        'other' => 'IntlTimeZone',
      ],
    ],
    'intltz_to_date_time_zone' => [
      'old' => [
        0 => 'DateTimeZone|false',
        'timeZone' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'DateTimeZone|false',
        'timezone' => 'IntlTimeZone',
      ],
    ],
    'intltz_use_daylight_time' => [
      'old' => [
        0 => 'bool',
        'timeZone' => 'IntlTimeZone',
      ],
      'new' => [
        0 => 'bool',
        'timezone' => 'IntlTimeZone',
      ],
    ],
    'intval' => [
      'old' => [
        0 => 'int',
        'var' => 'mixed',
        'base=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'value' => 'mixed',
        'base=' => 'int',
      ],
    ],
    'ip2long' => [
      'old' => [
        0 => 'false|int',
        'ip_address' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'ip' => 'string',
      ],
    ],
    'iptcembed' => [
      'old' => [
        0 => 'bool|string',
        'iptcdata' => 'string',
        'jpeg_file_name' => 'string',
        'spool=' => 'int',
      ],
      'new' => [
        0 => 'bool|string',
        'iptc_data' => 'string',
        'filename' => 'string',
        'spool=' => 'int',
      ],
    ],
    'iptcparse' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'iptcdata' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'iptc_block' => 'string',
      ],
    ],
    'is_a' => [
      'old' => [
        0 => 'bool',
        'object' => 'mixed',
        'class_name' => 'string',
        'allow_string=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'object_or_class' => 'mixed',
        'class' => 'string',
        'allow_string=' => 'bool',
      ],
    ],
    'is_array' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_bool' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_callable' => [
      'old' => [
        0 => 'bool',
        'var' => 'callable[impure]|mixed',
        'syntax_only=' => 'bool',
        '&w callable_name=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'callable[impure]|mixed',
        'syntax_only=' => 'bool',
        '&w callable_name=' => 'string',
      ],
    ],
    'is_countable' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_double' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_finite' => [
      'old' => [
        0 => 'bool',
        'val' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'num' => 'float',
      ],
    ],
    'is_float' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_infinite' => [
      'old' => [
        0 => 'bool',
        'val' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'num' => 'float',
      ],
    ],
    'is_int' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_integer' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_iterable' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_long' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_nan' => [
      'old' => [
        0 => 'bool',
        'val' => 'float',
      ],
      'new' => [
        0 => 'bool',
        'num' => 'float',
      ],
    ],
    'is_null' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_object' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_resource' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_string' => [
      'old' => [
        0 => 'bool',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
    ],
    'is_subclass_of' => [
      'old' => [
        0 => 'bool',
        'object' => 'object|string',
        'class_name' => 'class-string',
        'allow_string=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'object_or_class' => 'object|string',
        'class' => 'class-string',
        'allow_string=' => 'bool',
      ],
    ],
    'is_uploaded_file' => [
      'old' => [
        0 => 'bool',
        'path' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
      ],
    ],
    'iterator_apply' => [
      'old' => [
        0 => 'int<0, max>',
        'iterator' => 'Traversable',
        'function' => 'callable[impure](mixed):bool',
        'args=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'int<0, max>',
        'iterator' => 'Traversable',
        'callback' => 'callable[impure](mixed):bool',
        'args=' => 'array<array-key, mixed>|null',
      ],
    ],
    'iterator_to_array' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'iterator' => 'Traversable',
        'use_keys=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'iterator' => 'Traversable',
        'preserve_keys=' => 'bool',
      ],
    ],
    'jddayofweek' => [
      'old' => [
        0 => 'int|string',
        'juliandaycount' => 'int',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'julian_day' => 'int',
        'mode=' => 'int',
      ],
    ],
    'jdmonthname' => [
      'old' => [
        0 => 'string',
        'juliandaycount' => 'int',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'string',
        'julian_day' => 'int',
        'mode' => 'int',
      ],
    ],
    'jdtofrench' => [
      'old' => [
        0 => 'string',
        'juliandaycount' => 'int',
      ],
      'new' => [
        0 => 'string',
        'julian_day' => 'int',
      ],
    ],
    'jdtogregorian' => [
      'old' => [
        0 => 'string',
        'juliandaycount' => 'int',
      ],
      'new' => [
        0 => 'string',
        'julian_day' => 'int',
      ],
    ],
    'jdtojewish' => [
      'old' => [
        0 => 'string',
        'juliandaycount' => 'int',
        'hebrew=' => 'bool',
        'fl=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'julian_day' => 'int',
        'hebrew=' => 'bool',
        'flags=' => 'int',
      ],
    ],
    'jdtojulian' => [
      'old' => [
        0 => 'string',
        'juliandaycount' => 'int',
      ],
      'new' => [
        0 => 'string',
        'julian_day' => 'int',
      ],
    ],
    'jdtounix' => [
      'old' => [
        0 => 'false|int',
        'jday' => 'int',
      ],
      'new' => [
        0 => 'int',
        'julian_day' => 'int',
      ],
    ],
    'join' => [
      'old' => [
        0 => 'string',
        'glue' => 'string',
        'pieces' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'string',
        'separator' => 'string',
        'array=' => 'array<array-key, mixed>|null',
      ],
    ],
    'json_decode' => [
      'old' => [
        0 => 'mixed',
        'json' => 'string',
        'assoc=' => 'bool|null',
        'depth=' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'json' => 'string',
        'associative=' => 'bool|null',
        'depth=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'json_encode' => [
      'old' => [
        0 => 'false|non-empty-string',
        'value' => 'mixed',
        'options=' => 'int',
        'depth=' => 'int',
      ],
      'new' => [
        0 => 'false|non-empty-string',
        'value' => 'mixed',
        'flags=' => 'int',
        'depth=' => 'int',
      ],
    ],
    'key' => [
      'old' => [
        0 => 'int|null|string',
        'arg' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'int|null|string',
        'array' => 'array<array-key, mixed>|object',
      ],
    ],
    'key_exists' => [
      'old' => [
        0 => 'bool',
        'key' => 'int|string',
        'search' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'int|string',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'krsort' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
        'sort_flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'ksort' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
        'sort_flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'lcfirst' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'ldap_add' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_add_ext' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_bind' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'bind_rdn=' => 'null|string',
        'bind_password=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn=' => 'null|string',
        'password=' => 'null|string',
      ],
    ],
    'ldap_bind_ext' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'resource',
        'bind_rdn=' => 'null|string',
        'bind_password=' => 'null|string',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn=' => 'null|string',
        'password=' => 'null|string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_close' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
      ],
    ],
    'ldap_compare' => [
      'old' => [
        0 => 'bool|int',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'attribute' => 'string',
        'value' => 'string',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool|int',
        'ldap' => 'resource',
        'dn' => 'string',
        'attribute' => 'string',
        'value' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_connect' => [
      'old' => [
        0 => 'false|resource',
        'hostname=' => 'null|string',
        'port=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'uri=' => 'null|string',
        'port=' => 'int',
      ],
    ],
    'ldap_count_entries' => [
      'old' => [
        0 => 'int',
        'link_identifier' => 'resource',
        'result_identifier' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'ldap' => 'resource',
        'result' => 'resource',
      ],
    ],
    'ldap_delete' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_delete_ext' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_errno' => [
      'old' => [
        0 => 'int',
        'link_identifier' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'ldap' => 'resource',
      ],
    ],
    'ldap_error' => [
      'old' => [
        0 => 'string',
        'link_identifier' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'ldap' => 'resource',
      ],
    ],
    'ldap_exop' => [
      'old' => [
        0 => 'bool|resource',
        'link' => 'resource',
        'reqoid' => 'string',
        'reqdata=' => 'null|string',
        'servercontrols=' => 'array<array-key, mixed>|null',
        '&w retdata=' => 'string',
        '&w retoid=' => 'string',
      ],
      'new' => [
        0 => 'bool|resource',
        'ldap' => 'resource',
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
        'link' => 'resource',
        'user=' => 'string',
        'oldpw=' => 'string',
        'newpw=' => 'string',
        '&w serverctrls=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool|string',
        'ldap' => 'resource',
        'user=' => 'string',
        'old_password=' => 'string',
        'new_password=' => 'string',
        '&w controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_exop_refresh' => [
      'old' => [
        0 => 'false|int',
        'link' => 'resource',
        'dn' => 'string',
        'ttl' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'ldap' => 'resource',
        'dn' => 'string',
        'ttl' => 'int',
      ],
    ],
    'ldap_exop_whoami' => [
      'old' => [
        0 => 'false|string',
        'link' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ldap' => 'resource',
      ],
    ],
    'ldap_first_attribute' => [
      'old' => [
        0 => 'false|string',
        'link_identifier' => 'resource',
        'result_entry_identifier' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
    ],
    'ldap_first_entry' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'resource',
        'result_identifier' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'result' => 'resource',
      ],
    ],
    'ldap_first_reference' => [
      'old' => [
        0 => 'false|resource',
        'link' => 'resource',
        'result' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'result' => 'resource',
      ],
    ],
    'ldap_free_result' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
      ],
    ],
    'ldap_get_attributes' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'link_identifier' => 'resource',
        'result_entry_identifier' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
    ],
    'ldap_get_dn' => [
      'old' => [
        0 => 'false|string',
        'link_identifier' => 'resource',
        'result_entry_identifier' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
    ],
    'ldap_get_entries' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'link_identifier' => 'resource',
        'result_identifier' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'resource',
        'result' => 'resource',
      ],
    ],
    'ldap_get_option' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'option' => 'int',
        '&w retval' => 'array<array-key, mixed>|int|string',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'option' => 'int',
        '&w value=' => 'array<array-key, mixed>|int|string',
      ],
    ],
    'ldap_get_values' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'link_identifier' => 'resource',
        'result_entry_identifier' => 'resource',
        'attribute' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'resource',
        'entry' => 'resource',
        'attribute' => 'string',
      ],
    ],
    'ldap_get_values_len' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'link_identifier' => 'resource',
        'result_entry_identifier' => 'resource',
        'attribute' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ldap' => 'resource',
        'entry' => 'resource',
        'attribute' => 'string',
      ],
    ],
    'ldap_list' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'array<array-key, mixed>|resource',
        'base_dn' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attrsonly=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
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
    ],
    'ldap_mod_add' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_add_ext' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_del' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_del_ext' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_replace' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_mod_replace_ext' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_modify' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_modify_batch' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'modifications_info' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'dn' => 'string',
        'modifications_info' => 'array<array-key, mixed>',
        'controls=' => 'array<array-key, mixed>|null',
      ],
    ],
    'ldap_next_attribute' => [
      'old' => [
        0 => 'false|string',
        'link_identifier' => 'resource',
        'result_entry_identifier' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
    ],
    'ldap_next_entry' => [
      'old' => [
        0 => 'false|resource',
        'link_identifier' => 'resource',
        'result_identifier' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
    ],
    'ldap_next_reference' => [
      'old' => [
        0 => 'false|resource',
        'link' => 'resource',
        'entry' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
        'entry' => 'resource',
      ],
    ],
    'ldap_parse_exop' => [
      'old' => [
        0 => 'bool',
        'link' => 'resource',
        'result' => 'resource',
        '&w retdata' => 'string',
        '&w retoid' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'result' => 'resource',
        '&w response_data=' => 'string',
        '&w response_oid=' => 'string',
      ],
    ],
    'ldap_parse_reference' => [
      'old' => [
        0 => 'bool',
        'link' => 'resource',
        'entry' => 'resource',
        '&w referrals' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'entry' => 'resource',
        '&w referrals' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_parse_result' => [
      'old' => [
        0 => 'bool',
        'link' => 'resource',
        'result' => 'resource',
        '&w errcode' => 'int',
        '&w matcheddn=' => 'string',
        '&w errmsg=' => 'string',
        '&w referrals=' => 'array<array-key, mixed>',
        '&w serverctrls=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'result' => 'resource',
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
        'link_identifier' => 'array<array-key, mixed>|resource',
        'base_dn' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attrsonly=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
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
    ],
    'ldap_rename' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'newrdn' => 'string',
        'newparent' => 'string',
        'deleteoldrdn' => 'bool',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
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
        'link_identifier' => 'resource',
        'dn' => 'string',
        'newrdn' => 'string',
        'newparent' => 'string',
        'deleteoldrdn' => 'bool',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
        'ldap' => 'resource',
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
        'dn=' => 'string',
        'password=' => 'string',
        'mech=' => 'string',
        'realm=' => 'string',
        'authc_id=' => 'string',
        'authz_id=' => 'string',
        'props=' => 'string',
      ],
      'new' => [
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
    ],
    'ldap_search' => [
      'old' => [
        0 => 'array<array-key, resource>|false|resource',
        'link_identifier' => 'array<array-key, resource>|resource',
        'base_dn' => 'array<array-key, mixed>|string',
        'filter' => 'array<array-key, mixed>|string',
        'attributes=' => 'array<array-key, mixed>',
        'attrsonly=' => 'int',
        'sizelimit=' => 'int',
        'timelimit=' => 'int',
        'deref=' => 'int',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
      'new' => [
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
    ],
    'ldap_set_option' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'null|resource',
        'option' => 'int',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'null|resource',
        'option' => 'int',
        'value' => 'mixed',
      ],
    ],
    'ldap_set_rebind_proc' => [
      'old' => [
        0 => 'bool',
        'link' => 'resource',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
        'callback' => 'callable[impure]|null',
      ],
    ],
    'ldap_start_tls' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
      ],
    ],
    'ldap_unbind' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'resource',
      ],
    ],
    'levenshtein' => [
      'old' => [
        0 => 'int',
        'str1' => 'string',
        'str2' => 'string',
        'cost_ins=' => 'mixed',
        'cost_rep=' => 'mixed',
        'cost_del=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
        'insertion_cost=' => 'int',
        'replacement_cost=' => 'int',
        'deletion_cost=' => 'int',
      ],
    ],
    'libxml_use_internal_errors' => [
      'old' => [
        0 => 'bool',
        'use_errors=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'use_errors=' => 'bool|null',
      ],
    ],
    'limititerator::__construct' => [
      'old' => [
        0 => 'void',
        'iterator' => 'Iterator',
        'offset=' => 'int',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'iterator' => 'Iterator',
        'offset=' => 'int',
        'limit=' => 'int',
      ],
    ],
    'limititerator::seek' => [
      'old' => [
        0 => 'int',
        'position' => 'int',
      ],
      'new' => [
        0 => 'int',
        'offset' => 'int',
      ],
    ],
    'linkinfo' => [
      'old' => [
        0 => 'false|int',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'path' => 'string',
      ],
    ],
    'locale::filtermatches' => [
      'old' => [
        0 => 'bool|null',
        'langtag' => 'string',
        'locale' => 'string',
        'canonicalize=' => 'bool',
      ],
      'new' => [
        0 => 'bool|null',
        'languageTag' => 'string',
        'locale' => 'string',
        'canonicalize=' => 'bool',
      ],
    ],
    'locale::getdisplaylanguage' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale::getdisplayname' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale::getdisplayregion' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale::getdisplayscript' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale::getdisplayvariant' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale::lookup' => [
      'old' => [
        0 => 'null|string',
        'langtag' => 'array<array-key, mixed>',
        'locale' => 'string',
        'canonicalize=' => 'bool',
        'default=' => 'null|string',
      ],
      'new' => [
        0 => 'null|string',
        'languageTag' => 'array<array-key, mixed>',
        'locale' => 'string',
        'canonicalize=' => 'bool',
        'defaultLocale=' => 'null|string',
      ],
    ],
    'locale_accept_from_http' => [
      'old' => [
        0 => 'false|string',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'header' => 'string',
      ],
    ],
    'locale_canonicalize' => [
      'old' => [
        0 => 'null|string',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'locale' => 'string',
      ],
    ],
    'locale_compose' => [
      'old' => [
        0 => 'false|string',
        'arg1' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'subtags' => 'array<array-key, mixed>',
      ],
    ],
    'locale_filter_matches' => [
      'old' => [
        0 => 'bool|null',
        'langtag' => 'string',
        'locale' => 'string',
        'canonicalize=' => 'bool',
      ],
      'new' => [
        0 => 'bool|null',
        'languageTag' => 'string',
        'locale' => 'string',
        'canonicalize=' => 'bool',
      ],
    ],
    'locale_get_all_variants' => [
      'old' => [
        0 => 'array<array-key, mixed>|null',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'locale' => 'string',
      ],
    ],
    'locale_get_display_language' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale_get_display_name' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale_get_display_region' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale_get_display_script' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale_get_display_variant' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'in_locale=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'displayLocale=' => 'null|string',
      ],
    ],
    'locale_get_keywords' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|null',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|null',
        'locale' => 'string',
      ],
    ],
    'locale_get_primary_language' => [
      'old' => [
        0 => 'null|string',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'locale' => 'string',
      ],
    ],
    'locale_get_region' => [
      'old' => [
        0 => 'null|string',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'locale' => 'string',
      ],
    ],
    'locale_get_script' => [
      'old' => [
        0 => 'null|string',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'locale' => 'string',
      ],
    ],
    'locale_lookup' => [
      'old' => [
        0 => 'null|string',
        'langtag' => 'array<array-key, mixed>',
        'locale' => 'string',
        'canonicalize=' => 'bool',
        'def=' => 'null|string',
      ],
      'new' => [
        0 => 'null|string',
        'languageTag' => 'array<array-key, mixed>',
        'locale' => 'string',
        'canonicalize=' => 'bool',
        'defaultLocale=' => 'null|string',
      ],
    ],
    'locale_parse' => [
      'old' => [
        0 => 'array<array-key, mixed>|null',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'locale' => 'string',
      ],
    ],
    'locale_set_default' => [
      'old' => [
        0 => 'bool',
        'arg1' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'locale' => 'string',
      ],
    ],
    'localtime' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'timestamp=' => 'int',
        'associative_array=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'timestamp=' => 'int|null',
        'associative=' => 'bool',
      ],
    ],
    'log' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
        'base=' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
        'base=' => 'float',
      ],
    ],
    'log10' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'log1p' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'long2ip' => [
      'old' => [
        0 => 'string',
        'proper_address' => 'int',
      ],
      'new' => [
        0 => 'string',
        'ip' => 'int',
      ],
    ],
    'ltrim' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'character_mask=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'characters=' => 'string',
      ],
    ],
    'mail' => [
      'old' => [
        0 => 'bool',
        'to' => 'string',
        'subject' => 'string',
        'message' => 'string',
        'additional_headers=' => 'array<array-key, mixed>|string',
        'additional_parameters=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'to' => 'string',
        'subject' => 'string',
        'message' => 'string',
        'additional_headers=' => 'array<array-key, mixed>|string',
        'additional_params=' => 'string',
      ],
    ],
    'mb_check_encoding' => [
      'old' => [
        0 => 'bool',
        'var=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'value=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_chr' => [
      'old' => [
        0 => 'false|non-empty-string',
        'cp' => 'int',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|non-empty-string',
        'codepoint' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_convert_case' => [
      'old' => [
        0 => 'string',
        'sourcestring' => 'string',
        'mode' => 'int',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'mode' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_convert_encoding' => [
      'old' => [
        0 => 'false|string',
        'str' => 'string',
        'to' => 'string',
        'from=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'to_encoding' => 'string',
        'from_encoding=' => 'array<array-key, mixed>|null|string',
      ],
    ],
    'mb_convert_encoding\'1' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'string' => 'array<array-key, mixed>',
        'to_encoding' => 'string',
        'from_encoding=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'string' => 'array<array-key, mixed>',
        'to_encoding' => 'string',
        'from_encoding=' => 'array<array-key, mixed>|null|string',
      ],
    ],
    'mb_convert_kana' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'option=' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'mode=' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_decode_numericentity' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'convmap' => 'array<array-key, mixed>',
        'encoding=' => 'string',
        'is_hex=' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'map' => 'array<array-key, mixed>',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_detect_encoding' => [
      'old' => [
        0 => 'false|string',
        'str' => 'string',
        'encoding_list=' => 'mixed',
        'strict=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'encodings=' => 'array<array-key, mixed>|null|string',
        'strict=' => 'bool',
      ],
    ],
    'mb_detect_order' => [
      'old' => [
        0 => 'bool|list<string>',
        'encoding=' => 'mixed',
      ],
      'new' => [
        0 => 'bool|list<string>',
        'encoding=' => 'array<array-key, mixed>|null|string',
      ],
    ],
    'mb_encode_mimeheader' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'charset=' => 'string',
        'transfer=' => 'string',
        'linefeed=' => 'string',
        'indent=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'charset=' => 'null|string',
        'transfer_encoding=' => 'null|string',
        'newline=' => 'string',
        'indent=' => 'int',
      ],
    ],
    'mb_encode_numericentity' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'convmap' => 'array<array-key, mixed>',
        'encoding=' => 'string',
        'is_hex=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'map' => 'array<array-key, mixed>',
        'encoding=' => 'null|string',
        'hex=' => 'bool',
      ],
    ],
    'mb_encoding_aliases' => [
      'old' => [
        0 => 'false|list<string>',
        'encoding' => 'string',
      ],
      'new' => [
        0 => 'list<string>',
        'encoding' => 'string',
      ],
    ],
    'mb_ereg' => [
      'old' => [
        0 => 'false|int',
        'pattern' => 'string',
        'string' => 'string',
        '&w registers=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'pattern' => 'string',
        'string' => 'string',
        '&w matches=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mb_ereg_match' => [
      'old' => [
        0 => 'bool',
        'pattern' => 'string',
        'string' => 'string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'pattern' => 'string',
        'string' => 'string',
        'options=' => 'null|string',
      ],
    ],
    'mb_ereg_replace' => [
      'old' => [
        0 => 'false|string',
        'pattern' => 'string',
        'replacement' => 'string',
        'string' => 'string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'false|null|string',
        'pattern' => 'string',
        'replacement' => 'string',
        'string' => 'string',
        'options=' => 'null|string',
      ],
    ],
    'mb_ereg_replace_callback' => [
      'old' => [
        0 => 'false|null|string',
        'pattern' => 'string',
        'callback' => 'callable[impure]',
        'string' => 'string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'false|null|string',
        'pattern' => 'string',
        'callback' => 'callable[impure]',
        'string' => 'string',
        'options=' => 'null|string',
      ],
    ],
    'mb_ereg_search' => [
      'old' => [
        0 => 'bool',
        'pattern=' => 'string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'pattern=' => 'null|string',
        'options=' => 'null|string',
      ],
    ],
    'mb_ereg_search_init' => [
      'old' => [
        0 => 'bool',
        'string' => 'string',
        'pattern=' => 'string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'string' => 'string',
        'pattern=' => 'null|string',
        'options=' => 'null|string',
      ],
    ],
    'mb_ereg_search_pos' => [
      'old' => [
        0 => 'array<array-key, int>|false',
        'pattern=' => 'string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, int>|false',
        'pattern=' => 'null|string',
        'options=' => 'null|string',
      ],
    ],
    'mb_ereg_search_regs' => [
      'old' => [
        0 => 'array<array-key, string>|false',
        'pattern=' => 'string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, string>|false',
        'pattern=' => 'null|string',
        'options=' => 'null|string',
      ],
    ],
    'mb_ereg_search_setpos' => [
      'old' => [
        0 => 'bool',
        'position' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'offset' => 'int',
      ],
    ],
    'mb_eregi' => [
      'old' => [
        0 => 'false|int',
        'pattern' => 'string',
        'string' => 'string',
        '&w registers=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'pattern' => 'string',
        'string' => 'string',
        '&w matches=' => 'array<array-key, mixed>|null',
      ],
    ],
    'mb_eregi_replace' => [
      'old' => [
        0 => 'false|string',
        'pattern' => 'string',
        'replacement' => 'string',
        'string' => 'string',
        'option=' => 'string',
      ],
      'new' => [
        0 => 'false|null|string',
        'pattern' => 'string',
        'replacement' => 'string',
        'string' => 'string',
        'options=' => 'null|string',
      ],
    ],
    'mb_http_input' => [
      'old' => [
        0 => 'false|string',
        'type=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|string',
        'type=' => 'null|string',
      ],
    ],
    'mb_http_output' => [
      'old' => [
        0 => 'bool|string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'bool|string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_internal_encoding' => [
      'old' => [
        0 => 'bool|string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'bool|string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_language' => [
      'old' => [
        0 => 'bool|string',
        'language=' => 'string',
      ],
      'new' => [
        0 => 'bool|string',
        'language=' => 'null|string',
      ],
    ],
    'mb_ord' => [
      'old' => [
        0 => 'false|int',
        'str' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'string' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_output_handler' => [
      'old' => [
        0 => 'string',
        'contents' => 'string',
        'status' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'status' => 'int',
      ],
    ],
    'mb_parse_str' => [
      'old' => [
        0 => 'bool',
        'encoded_string' => 'string',
        '&w result=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'string' => 'string',
        '&w result' => 'array<array-key, mixed>',
      ],
    ],
    'mb_regex_encoding' => [
      'old' => [
        0 => 'bool|string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'bool|string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_regex_set_options' => [
      'old' => [
        0 => 'string',
        'options=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'options=' => 'null|string',
      ],
    ],
    'mb_scrub' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_send_mail' => [
      'old' => [
        0 => 'bool',
        'to' => 'string',
        'subject' => 'string',
        'message' => 'string',
        'additional_headers=' => 'array<array-key, mixed>|string',
        'additional_parameters=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'to' => 'string',
        'subject' => 'string',
        'message' => 'string',
        'additional_headers=' => 'array<array-key, mixed>|string',
        'additional_params=' => 'null|string',
      ],
    ],
    'mb_str_split' => [
      'old' => [
        0 => 'false|list<string>',
        'str' => 'string',
        'split_length=' => 'int<1, max>',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'list<string>',
        'string' => 'string',
        'length=' => 'int<1, max>',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strcut' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'start' => 'int',
        'length=' => 'int|null',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'start' => 'int',
        'length=' => 'int|null',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strimwidth' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'start' => 'int',
        'width' => 'int',
        'trimmarker=' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'start' => 'int',
        'width' => 'int',
        'trim_marker=' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_stripos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_stristr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'part=' => 'bool',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strlen' => [
      'old' => [
        0 => 'int<0, max>',
        'str' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'int<0, max>',
        'string' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strpos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strrchr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'part=' => 'bool',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strrichr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'part=' => 'bool',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strripos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strrpos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strstr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'part=' => 'bool',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strtolower' => [
      'old' => [
        0 => 'lowercase-string',
        'sourcestring' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'lowercase-string',
        'string' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strtoupper' => [
      'old' => [
        0 => 'string',
        'sourcestring' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_strwidth' => [
      'old' => [
        0 => 'int',
        'str' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_substitute_character' => [
      'old' => [
        0 => 'bool|int|string',
        'substchar=' => 'mixed',
      ],
      'new' => [
        0 => 'bool|int|string',
        'substitute_character=' => 'int|null|string',
      ],
    ],
    'mb_substr' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'start' => 'int',
        'length=' => 'int|null',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'start' => 'int',
        'length=' => 'int|null',
        'encoding=' => 'null|string',
      ],
    ],
    'mb_substr_count' => [
      'old' => [
        0 => 'int',
        'haystack' => 'string',
        'needle' => 'string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'haystack' => 'string',
        'needle' => 'string',
        'encoding=' => 'null|string',
      ],
    ],
    'md5' => [
      'old' => [
        0 => 'non-falsy-string',
        'str' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'non-falsy-string',
        'string' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'md5_file' => [
      'old' => [
        0 => 'false|non-falsy-string',
        'filename' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'false|non-falsy-string',
        'filename' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'messageformatter::format' => [
      'old' => [
        0 => 'false|string',
        'args' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'values' => 'array<array-key, mixed>',
      ],
    ],
    'messageformatter::formatmessage' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'pattern' => 'string',
        'args' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'pattern' => 'string',
        'values' => 'array<array-key, mixed>',
      ],
    ],
    'messageformatter::parse' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'source' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'string' => 'string',
      ],
    ],
    'messageformatter::parsemessage' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'locale' => 'string',
        'pattern' => 'string',
        'args' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'locale' => 'string',
        'pattern' => 'string',
        'message' => 'string',
      ],
    ],
    'metaphone' => [
      'old' => [
        0 => 'false|string',
        'text' => 'string',
        'phones=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'max_phonemes=' => 'int',
      ],
    ],
    'method_exists' => [
      'old' => [
        0 => 'bool',
        'object' => 'class-string|object',
        'method' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'object_or_class' => 'class-string|object',
        'method' => 'string',
      ],
    ],
    'mhash' => [
      'old' => [
        0 => 'false|string',
        'hash' => 'int',
        'data' => 'string',
        'key=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'algo' => 'int',
        'data' => 'string',
        'key=' => 'null|string',
      ],
    ],
    'mhash_get_block_size' => [
      'old' => [
        0 => 'false|int',
        'hash' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'algo' => 'int',
      ],
    ],
    'mhash_get_hash_name' => [
      'old' => [
        0 => 'false|string',
        'hash' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'algo' => 'int',
      ],
    ],
    'mhash_keygen_s2k' => [
      'old' => [
        0 => 'false|string',
        'hash' => 'int',
        'input_password' => 'string',
        'salt' => 'string',
        'bytes' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'algo' => 'int',
        'password' => 'string',
        'salt' => 'string',
        'length' => 'int',
      ],
    ],
    'microtime' => [
      'old' => [
        0 => 'non-falsy-string',
        'get_as_float=' => 'false',
      ],
      'new' => [
        0 => 'non-falsy-string',
        'as_float=' => 'false',
      ],
    ],
    'mime_content_type' => [
      'old' => [
        0 => 'false|string',
        'string' => 'resource|string',
      ],
      'new' => [
        0 => 'false|string',
        'filename' => 'resource|string',
      ],
    ],
    'mkdir' => [
      'old' => [
        0 => 'bool',
        'pathname' => 'string',
        'mode=' => 'int',
        'recursive=' => 'bool',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'directory' => 'string',
        'permissions=' => 'int',
        'recursive=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'mktime' => [
      'old' => [
        0 => 'false|int',
        'hour=' => 'int',
        'min=' => 'int',
        'sec=' => 'int',
        'mon=' => 'int',
        'day=' => 'int',
        'year=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'hour' => 'int',
        'minute=' => 'int|null',
        'second=' => 'int|null',
        'month=' => 'int|null',
        'day=' => 'int|null',
        'year=' => 'int|null',
      ],
    ],
    'move_uploaded_file' => [
      'old' => [
        0 => 'bool',
        'path' => 'string',
        'new_path' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'msg_get_queue' => [
      'old' => [
        0 => 'false|resource',
        'key' => 'int',
        'perms=' => 'int',
      ],
      'new' => [
        0 => 'SysvMessageQueue|false',
        'key' => 'int',
        'permissions=' => 'int',
      ],
    ],
    'msg_receive' => [
      'old' => [
        0 => 'bool',
        'queue' => 'resource',
        'desiredmsgtype' => 'int',
        '&w msgtype' => 'int',
        'maxsize' => 'int',
        '&w message' => 'mixed',
        'unserialize=' => 'bool',
        'flags=' => 'int',
        '&w errorcode=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'queue' => 'SysvMessageQueue',
        'desired_message_type' => 'int',
        '&w received_message_type' => 'int',
        'max_message_size' => 'int',
        '&w message' => 'mixed',
        'unserialize=' => 'bool',
        'flags=' => 'int',
        '&w error_code=' => 'int',
      ],
    ],
    'msg_remove_queue' => [
      'old' => [
        0 => 'bool',
        'queue' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'queue' => 'SysvMessageQueue',
      ],
    ],
    'msg_send' => [
      'old' => [
        0 => 'bool',
        'queue' => 'resource',
        'msgtype' => 'int',
        'message' => 'mixed',
        'serialize=' => 'bool',
        'blocking=' => 'bool',
        '&w errorcode=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'queue' => 'SysvMessageQueue',
        'message_type' => 'int',
        'message' => 'mixed',
        'serialize=' => 'bool',
        'blocking=' => 'bool',
        '&w error_code=' => 'int',
      ],
    ],
    'msg_set_queue' => [
      'old' => [
        0 => 'bool',
        'queue' => 'resource',
        'data' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'queue' => 'SysvMessageQueue',
        'data' => 'array<array-key, mixed>',
      ],
    ],
    'msg_stat_queue' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'queue' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'queue' => 'SysvMessageQueue',
      ],
    ],
    'msgfmt_format' => [
      'old' => [
        0 => 'false|string',
        'nf' => 'MessageFormatter',
        'args' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'MessageFormatter',
        'values' => 'array<array-key, mixed>',
      ],
    ],
    'msgfmt_format_message' => [
      'old' => [
        0 => 'false|string',
        'locale' => 'string',
        'pattern' => 'string',
        'args' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|string',
        'locale' => 'string',
        'pattern' => 'string',
        'values' => 'array<array-key, mixed>',
      ],
    ],
    'msgfmt_get_error_code' => [
      'old' => [
        0 => 'int',
        'nf' => 'MessageFormatter',
      ],
      'new' => [
        0 => 'int',
        'formatter' => 'MessageFormatter',
      ],
    ],
    'msgfmt_get_error_message' => [
      'old' => [
        0 => 'string',
        'coll' => 'MessageFormatter',
      ],
      'new' => [
        0 => 'string',
        'formatter' => 'MessageFormatter',
      ],
    ],
    'msgfmt_get_locale' => [
      'old' => [
        0 => 'string',
        'mf' => 'MessageFormatter',
      ],
      'new' => [
        0 => 'string',
        'formatter' => 'MessageFormatter',
      ],
    ],
    'msgfmt_get_pattern' => [
      'old' => [
        0 => 'string',
        'mf' => 'MessageFormatter',
      ],
      'new' => [
        0 => 'string',
        'formatter' => 'MessageFormatter',
      ],
    ],
    'msgfmt_parse' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'nf' => 'MessageFormatter',
        'source' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'formatter' => 'MessageFormatter',
        'string' => 'string',
      ],
    ],
    'msgfmt_parse_message' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'locale' => 'string',
        'pattern' => 'string',
        'source' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'locale' => 'string',
        'pattern' => 'string',
        'message' => 'string',
      ],
    ],
    'msgfmt_set_pattern' => [
      'old' => [
        0 => 'bool',
        'mf' => 'MessageFormatter',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'MessageFormatter',
        'pattern' => 'string',
      ],
    ],
    'multipleiterator::__construct' => [
      'old' => [
        0 => 'void',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'void',
        'flags=' => 'int',
      ],
    ],
    'multipleiterator::attachiterator' => [
      'old' => [
        0 => 'void',
        'iterator' => 'Iterator',
        'infos=' => 'int|null|string',
      ],
      'new' => [
        0 => 'void',
        'iterator' => 'Iterator',
        'info=' => 'int|null|string',
      ],
    ],
    'mysqli::__construct' => [
      'old' => [
        0 => 'void',
        'host=' => 'string',
        'user=' => 'string',
        'password=' => 'string',
        'database=' => 'string',
        'port=' => 'int',
        'socket=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'hostname=' => 'null|string',
        'username=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
      ],
    ],
    'mysqli::autocommit' => [
      'old' => [
        0 => 'bool',
        'mode' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'enable' => 'bool',
      ],
    ],
    'mysqli::begin_transaction' => [
      'old' => [
        0 => 'bool',
        'flags=' => 'int',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'flags=' => 'int',
        'name=' => 'null|string',
      ],
    ],
    'mysqli::change_user' => [
      'old' => [
        0 => 'bool',
        'user' => 'string',
        'password' => 'string',
        'database' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'username' => 'string',
        'password' => 'string',
        'database' => 'null|string',
      ],
    ],
    'mysqli::commit' => [
      'old' => [
        0 => 'bool',
        'flags=' => 'int',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'flags=' => 'int',
        'name=' => 'null|string',
      ],
    ],
    'mysqli::connect' => [
      'old' => [
        0 => 'false|null',
        'host=' => 'string',
        'user=' => 'string',
        'password=' => 'string',
        'database=' => 'string',
        'port=' => 'int',
        'socket=' => 'string',
      ],
      'new' => [
        0 => 'false|null',
        'hostname=' => 'null|string',
        'username=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
      ],
    ],
    'mysqli::debug' => [
      'old' => [
        0 => 'true',
        'debug_options' => 'string',
      ],
      'new' => [
        0 => 'true',
        'options' => 'string',
      ],
    ],
    'mysqli::escape_string' => [
      'old' => [
        0 => 'string',
        'string_to_escape' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'mysqli::kill' => [
      'old' => [
        0 => 'bool',
        'connection_id' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'process_id' => 'int',
      ],
    ],
    'mysqli::poll' => [
      'old' => [
        0 => 'false|int',
        '&w read' => 'array<array-key, mixed>|null',
        '&w write' => 'array<array-key, mixed>|null',
        '&w error' => 'array<array-key, mixed>|null',
        'sec' => 'int',
        'usec=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        '&w read' => 'array<array-key, mixed>|null',
        '&w error' => 'array<array-key, mixed>|null',
        '&w reject' => 'array<array-key, mixed>',
        'seconds' => 'int',
        'microseconds=' => 'int',
      ],
    ],
    'mysqli::query' => [
      'old' => [
        0 => 'bool|mysqli_result',
        'query' => 'string',
        'resultmode=' => 'int',
      ],
      'new' => [
        0 => 'bool|mysqli_result',
        'query' => 'string',
        'result_mode=' => 'int',
      ],
    ],
    'mysqli::real_connect' => [
      'old' => [
        0 => 'bool',
        'host=' => 'null|string',
        'user=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'hostname=' => 'null|string',
        'username=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
        'flags=' => 'int',
      ],
    ],
    'mysqli::real_escape_string' => [
      'old' => [
        0 => 'string',
        'string_to_escape' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'mysqli::refresh' => [
      'old' => [
        0 => 'bool',
        'options' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'flags' => 'int',
      ],
    ],
    'mysqli::rollback' => [
      'old' => [
        0 => 'bool',
        'flags=' => 'int',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'flags=' => 'int',
        'name=' => 'null|string',
      ],
    ],
    'mysqli::ssl_set' => [
      'old' => [
        0 => 'true',
        'key' => 'null|string',
        'cert' => 'null|string',
        'certificate_authority' => 'null|string',
        'certificate_authority_path' => 'null|string',
        'cipher' => 'null|string',
      ],
      'new' => [
        0 => 'true',
        'key' => 'null|string',
        'certificate' => 'null|string',
        'ca_certificate' => 'null|string',
        'ca_path' => 'null|string',
        'cipher_algos' => 'null|string',
      ],
    ],
    'mysqli::store_result' => [
      'old' => [
        0 => 'false|mysqli_result',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|mysqli_result',
        'mode=' => 'int',
      ],
    ],
    'mysqli_affected_rows' => [
      'old' => [
        0 => 'int<-1, max>|numeric-string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'int<-1, max>|numeric-string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_autocommit' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'mode' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'enable' => 'bool',
      ],
    ],
    'mysqli_begin_transaction' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'flags=' => 'int',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'flags=' => 'int',
        'name=' => 'null|string',
      ],
    ],
    'mysqli_change_user' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'user' => 'string',
        'password' => 'string',
        'database' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'username' => 'string',
        'password' => 'string',
        'database' => 'null|string',
      ],
    ],
    'mysqli_character_set_name' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_close' => [
      'old' => [
        0 => 'true',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'true',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_commit' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'flags=' => 'int',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'flags=' => 'int',
        'name=' => 'null|string',
      ],
    ],
    'mysqli_connect' => [
      'old' => [
        0 => 'false|mysqli',
        'host=' => 'string',
        'user=' => 'string',
        'password=' => 'string',
        'database=' => 'string',
        'port=' => 'int',
        'socket=' => 'string',
      ],
      'new' => [
        0 => 'false|mysqli',
        'hostname=' => 'null|string',
        'username=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
      ],
    ],
    'mysqli_debug' => [
      'old' => [
        0 => 'true',
        'debug_options' => 'string',
      ],
      'new' => [
        0 => 'true',
        'options' => 'string',
      ],
    ],
    'mysqli_dump_debug_info' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_errno' => [
      'old' => [
        0 => 'int',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'int',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_error' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_error_list' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_escape_string' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli',
        'query' => 'string',
        'resultmode=' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'mysql' => 'mysqli',
        'string' => 'string',
      ],
    ],
    'mysqli_execute' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_fetch_all' => [
      'old' => [
        0 => 'list<array<array-key, float|int|null|string>>',
        'result' => 'mysqli_result',
        'result_type=' => '3',
      ],
      'new' => [
        0 => 'list<array<array-key, float|int|null|string>>',
        'result' => 'mysqli_result',
        'mode=' => '3',
      ],
    ],
    'mysqli_fetch_array' => [
      'old' => [
        0 => 'array<array-key, float|int|null|string>|false|null',
        'result' => 'mysqli_result',
        'result_type=' => '3',
      ],
      'new' => [
        0 => 'array<array-key, float|int|null|string>|false|null',
        'result' => 'mysqli_result',
        'mode=' => '3',
      ],
    ],
    'mysqli_fetch_field_direct' => [
      'old' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'result' => 'mysqli_result',
        'field_nr' => 'int',
      ],
      'new' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'result' => 'mysqli_result',
        'index' => 'int',
      ],
    ],
    'mysqli_fetch_object' => [
      'old' => [
        0 => 'false|null|object',
        'result' => 'mysqli_result',
        'class_name=' => 'string',
        'params=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|null|object',
        'result' => 'mysqli_result',
        'class=' => 'string',
        'constructor_args=' => 'array<array-key, mixed>',
      ],
    ],
    'mysqli_field_count' => [
      'old' => [
        0 => 'int',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'int',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_field_seek' => [
      'old' => [
        0 => 'bool',
        'result' => 'mysqli_result',
        'field_nr' => 'int',
      ],
      'new' => [
        0 => 'true',
        'result' => 'mysqli_result',
        'index' => 'int',
      ],
    ],
    'mysqli_get_charset' => [
      'old' => [
        0 => 'null|object',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'null|object',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_get_client_info' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'string',
        'mysql=' => 'mysqli|null',
      ],
    ],
    'mysqli_get_connection_stats' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_get_host_info' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_get_proto_info' => [
      'old' => [
        0 => 'int',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'int',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_get_server_info' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_get_server_version' => [
      'old' => [
        0 => 'int',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'int',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_get_warnings' => [
      'old' => [
        0 => 'false|mysqli_warning',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'false|mysqli_warning',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_info' => [
      'old' => [
        0 => 'null|string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'null|string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_insert_id' => [
      'old' => [
        0 => 'int|string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'int|string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_kill' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'connection_id' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'process_id' => 'int',
      ],
    ],
    'mysqli_more_results' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_multi_query' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'query=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'query' => 'string',
      ],
    ],
    'mysqli_next_result' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_options' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'option' => 'int',
        'value' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'option' => 'int',
        'value' => 'int|string',
      ],
    ],
    'mysqli_ping' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_poll' => [
      'old' => [
        0 => 'false|int',
        '&w read' => 'array<array-key, mixed>|null',
        '&w write' => 'array<array-key, mixed>|null',
        '&w error' => 'array<array-key, mixed>|null',
        'sec' => 'int',
        'usec=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        '&w read' => 'array<array-key, mixed>|null',
        '&w error' => 'array<array-key, mixed>|null',
        '&w reject' => 'array<array-key, mixed>',
        'seconds' => 'int',
        'microseconds=' => 'int',
      ],
    ],
    'mysqli_prepare' => [
      'old' => [
        0 => 'false|mysqli_stmt',
        'link' => 'mysqli',
        'query' => 'string',
      ],
      'new' => [
        0 => 'false|mysqli_stmt',
        'mysql' => 'mysqli',
        'query' => 'string',
      ],
    ],
    'mysqli_query' => [
      'old' => [
        0 => 'bool|mysqli_result',
        'link' => 'mysqli',
        'query' => 'string',
        'resultmode=' => 'int',
      ],
      'new' => [
        0 => 'bool|mysqli_result',
        'mysql' => 'mysqli',
        'query' => 'string',
        'result_mode=' => 'int',
      ],
    ],
    'mysqli_real_connect' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'host=' => 'null|string',
        'user=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'hostname=' => 'null|string',
        'username=' => 'null|string',
        'password=' => 'null|string',
        'database=' => 'null|string',
        'port=' => 'int|null',
        'socket=' => 'null|string',
        'flags=' => 'int',
      ],
    ],
    'mysqli_real_escape_string' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli',
        'string_to_escape' => 'string',
      ],
      'new' => [
        0 => 'string',
        'mysql' => 'mysqli',
        'string' => 'string',
      ],
    ],
    'mysqli_real_query' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'query=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'query' => 'string',
      ],
    ],
    'mysqli_reap_async_query' => [
      'old' => [
        0 => 'false|mysqli_result',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'false|mysqli_result',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_refresh' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'options' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'flags' => 'int',
      ],
    ],
    'mysqli_release_savepoint' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'name' => 'string',
      ],
    ],
    'mysqli_result::fetch_all' => [
      'old' => [
        0 => 'list<array<array-key, float|int|null|string>>',
        'result_type=' => '3',
      ],
      'new' => [
        0 => 'list<array<array-key, float|int|null|string>>',
        'mode=' => '3',
      ],
    ],
    'mysqli_result::fetch_array' => [
      'old' => [
        0 => 'array<array-key, float|int|null|string>|false|null',
        'result_type=' => '3',
      ],
      'new' => [
        0 => 'array<array-key, float|int|null|string>|false|null',
        'mode=' => '3',
      ],
    ],
    'mysqli_result::fetch_field_direct' => [
      'old' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'field_nr' => 'int',
      ],
      'new' => [
        0 => 'false|object{name:string, orgname:string, table:string, orgtable:string, max_length:int, length:int, charsetnr:int, flags:int, type:int, decimals:int, db:string, def:\'\', catalog:\'def\'}',
        'index' => 'int',
      ],
    ],
    'mysqli_result::fetch_object' => [
      'old' => [
        0 => 'false|null|object',
        'class_name=' => 'string',
        'params=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|null|object',
        'class=' => 'string',
        'constructor_args=' => 'array<array-key, mixed>',
      ],
    ],
    'mysqli_result::field_seek' => [
      'old' => [
        0 => 'bool',
        'field_nr' => 'int',
      ],
      'new' => [
        0 => 'true',
        'index' => 'int',
      ],
    ],
    'mysqli_rollback' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'flags=' => 'int',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'flags=' => 'int',
        'name=' => 'null|string',
      ],
    ],
    'mysqli_savepoint' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'name' => 'string',
      ],
    ],
    'mysqli_select_db' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'database' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'database' => 'string',
      ],
    ],
    'mysqli_set_charset' => [
      'old' => [
        0 => 'bool',
        'link' => 'mysqli',
        'charset' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'charset' => 'string',
      ],
    ],
    'mysqli_set_opt' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'mysql' => 'mysqli',
        'option' => 'int',
        'value' => 'int|string',
      ],
    ],
    'mysqli_sqlstate' => [
      'old' => [
        0 => 'string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_ssl_set' => [
      'old' => [
        0 => 'true',
        'link' => 'mysqli',
        'key' => 'null|string',
        'cert' => 'null|string',
        'certificate_authority' => 'null|string',
        'certificate_authority_path' => 'null|string',
        'cipher' => 'null|string',
      ],
      'new' => [
        0 => 'true',
        'mysql' => 'mysqli',
        'key' => 'null|string',
        'certificate' => 'null|string',
        'ca_certificate' => 'null|string',
        'ca_path' => 'null|string',
        'cipher_algos' => 'null|string',
      ],
    ],
    'mysqli_stat' => [
      'old' => [
        0 => 'false|string',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'false|string',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_stmt::bind_param' => [
      'old' => [
        0 => 'bool',
        'types' => 'string',
        '&...vars' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'types' => 'string',
        '&...vars=' => 'mixed',
      ],
    ],
    'mysqli_stmt::bind_result' => [
      'old' => [
        0 => 'bool',
        '&w var1' => 'mixed',
        '&...w vars' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        '&w var1' => 'mixed',
        '&...w vars=' => 'mixed',
      ],
    ],
    'mysqli_stmt::send_long_data' => [
      'old' => [
        0 => 'bool',
        'param_nr' => 'int',
        'data' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'param_num' => 'int',
        'data' => 'string',
      ],
    ],
    'mysqli_stmt_affected_rows' => [
      'old' => [
        0 => 'int<-1, max>|numeric-string',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'int<-1, max>|numeric-string',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_attr_get' => [
      'old' => [
        0 => 'int',
        'stmt' => 'mysqli_stmt',
        'attribute' => 'int',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'mysqli_stmt',
        'attribute' => 'int',
      ],
    ],
    'mysqli_stmt_attr_set' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
        'attribute' => 'int',
        'value' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
        'attribute' => 'int',
        'value' => 'int',
      ],
    ],
    'mysqli_stmt_bind_param' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
        'types' => 'string',
        '&...vars' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
        'types' => 'string',
        '&...vars=' => 'mixed',
      ],
    ],
    'mysqli_stmt_bind_result' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
        '&w var1' => 'mixed',
        '&...w vars' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
        '&w var1' => 'mixed',
        '&...w vars=' => 'mixed',
      ],
    ],
    'mysqli_stmt_close' => [
      'old' => [
        0 => 'true',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'true',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_data_seek' => [
      'old' => [
        0 => 'void',
        'stmt' => 'mysqli_stmt',
        'offset' => 'int',
      ],
      'new' => [
        0 => 'void',
        'statement' => 'mysqli_stmt',
        'offset' => 'int',
      ],
    ],
    'mysqli_stmt_errno' => [
      'old' => [
        0 => 'int',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_error' => [
      'old' => [
        0 => 'string',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'string',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_error_list' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_execute' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_fetch' => [
      'old' => [
        0 => 'bool|null',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool|null',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_field_count' => [
      'old' => [
        0 => 'int',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_free_result' => [
      'old' => [
        0 => 'void',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'void',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_get_result' => [
      'old' => [
        0 => 'false|mysqli_result',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'false|mysqli_result',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_get_warnings' => [
      'old' => [
        0 => 'object',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'false|mysqli_warning',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_init' => [
      'old' => [
        0 => 'mysqli_stmt',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'mysqli_stmt',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_stmt_insert_id' => [
      'old' => [
        0 => 'mixed',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'int|string',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_more_results' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_next_result' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_num_rows' => [
      'old' => [
        0 => 'int',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_param_count' => [
      'old' => [
        0 => 'int',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_prepare' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
        'query' => 'string',
      ],
    ],
    'mysqli_stmt_reset' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_result_metadata' => [
      'old' => [
        0 => 'false|mysqli_result',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'false|mysqli_result',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_send_long_data' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
        'param_nr' => 'int',
        'data' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
        'param_num' => 'int',
        'data' => 'string',
      ],
    ],
    'mysqli_stmt_sqlstate' => [
      'old' => [
        0 => 'string',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'string',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_stmt_store_result' => [
      'old' => [
        0 => 'bool',
        'stmt' => 'mysqli_stmt',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'mysqli_stmt',
      ],
    ],
    'mysqli_store_result' => [
      'old' => [
        0 => 'false|mysqli_result',
        'link' => 'mysqli',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|mysqli_result',
        'mysql' => 'mysqli',
        'mode=' => 'int',
      ],
    ],
    'mysqli_thread_id' => [
      'old' => [
        0 => 'int',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'int',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_use_result' => [
      'old' => [
        0 => 'false|mysqli_result',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'false|mysqli_result',
        'mysql' => 'mysqli',
      ],
    ],
    'mysqli_warning_count' => [
      'old' => [
        0 => 'int',
        'link' => 'mysqli',
      ],
      'new' => [
        0 => 'int',
        'mysql' => 'mysqli',
      ],
    ],
    'natcasesort' => [
      'old' => [
        0 => 'bool',
        '&arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'natsort' => [
      'old' => [
        0 => 'bool',
        '&arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'next' => [
      'old' => [
        0 => 'mixed',
        '&r arg' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'mixed',
        '&r array' => 'array<array-key, mixed>|object',
      ],
    ],
    'ngettext' => [
      'old' => [
        0 => 'string',
        'msgid1' => 'string',
        'msgid2' => 'string',
        'count' => 'int',
      ],
      'new' => [
        0 => 'string',
        'singular' => 'string',
        'plural' => 'string',
        'count' => 'int',
      ],
    ],
    'nl2br' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'is_xhtml=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'use_xhtml=' => 'bool',
      ],
    ],
    'normalizer::getrawdecomposition' => [
      'old' => [
        0 => 'null|string',
        'input' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'string' => 'string',
        'form=' => 'int',
      ],
    ],
    'normalizer::isnormalized' => [
      'old' => [
        0 => 'bool',
        'input' => 'string',
        'form=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'string' => 'string',
        'form=' => 'int',
      ],
    ],
    'normalizer::normalize' => [
      'old' => [
        0 => 'false|string',
        'input' => 'string',
        'form=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'form=' => 'int',
      ],
    ],
    'normalizer_get_raw_decomposition' => [
      'old' => [
        0 => 'null|string',
        'input' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'string' => 'string',
        'form=' => 'int',
      ],
    ],
    'normalizer_is_normalized' => [
      'old' => [
        0 => 'bool',
        'input' => 'string',
        'form=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'string' => 'string',
        'form=' => 'int',
      ],
    ],
    'normalizer_normalize' => [
      'old' => [
        0 => 'false|string',
        'input' => 'string',
        'form=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'form=' => 'int',
      ],
    ],
    'number_format' => [
      'old' => [
        0 => 'non-empty-string',
        'number' => 'float',
        'num_decimal_places=' => 'int',
        'dec_separator=' => 'mixed',
        'thousands_separator=' => 'mixed',
      ],
      'new' => [
        0 => 'non-empty-string',
        'num' => 'float',
        'decimals=' => 'int',
        'decimal_separator=' => 'null|string',
        'thousands_separator=' => 'null|string',
      ],
    ],
    'numberformatter::__construct' => [
      'old' => [
        0 => 'void',
        'locale' => 'string',
        'style' => 'int',
        'pattern=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'locale' => 'string',
        'style' => 'int',
        'pattern=' => 'null|string',
      ],
    ],
    'numberformatter::create' => [
      'old' => [
        0 => 'NumberFormatter|null',
        'locale' => 'string',
        'style' => 'int',
        'pattern=' => 'string',
      ],
      'new' => [
        0 => 'NumberFormatter|null',
        'locale' => 'string',
        'style' => 'int',
        'pattern=' => 'null|string',
      ],
    ],
    'numberformatter::formatcurrency' => [
      'old' => [
        0 => 'false|string',
        'num' => 'float',
        'currency' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'amount' => 'float',
        'currency' => 'string',
      ],
    ],
    'numberformatter::getattribute' => [
      'old' => [
        0 => 'false|float|int',
        'attr' => 'int',
      ],
      'new' => [
        0 => 'false|float|int',
        'attribute' => 'int',
      ],
    ],
    'numberformatter::getsymbol' => [
      'old' => [
        0 => 'false|string',
        'attr' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'symbol' => 'int',
      ],
    ],
    'numberformatter::gettextattribute' => [
      'old' => [
        0 => 'false|string',
        'attr' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'attribute' => 'int',
      ],
    ],
    'numberformatter::parse' => [
      'old' => [
        0 => 'false|float|int',
        'string' => 'string',
        'type=' => 'int',
        '&position=' => 'int',
      ],
      'new' => [
        0 => 'false|float|int',
        'string' => 'string',
        'type=' => 'int',
        '&offset=' => 'int',
      ],
    ],
    'numberformatter::parsecurrency' => [
      'old' => [
        0 => 'false|float',
        'string' => 'string',
        '&w currency' => 'string',
        '&position=' => 'int',
      ],
      'new' => [
        0 => 'false|float',
        'string' => 'string',
        '&w currency' => 'string',
        '&offset=' => 'int',
      ],
    ],
    'numberformatter::setattribute' => [
      'old' => [
        0 => 'bool',
        'attr' => 'int',
        'value' => 'float|int',
      ],
      'new' => [
        0 => 'bool',
        'attribute' => 'int',
        'value' => 'float|int',
      ],
    ],
    'numberformatter::setsymbol' => [
      'old' => [
        0 => 'bool',
        'attr' => 'int',
        'symbol' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'symbol' => 'int',
        'value' => 'string',
      ],
    ],
    'numberformatter::settextattribute' => [
      'old' => [
        0 => 'bool',
        'attr' => 'int',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'attribute' => 'int',
        'value' => 'string',
      ],
    ],
    'numfmt_create' => [
      'old' => [
        0 => 'NumberFormatter|null',
        'locale' => 'string',
        'style' => 'int',
        'pattern=' => 'string',
      ],
      'new' => [
        0 => 'NumberFormatter|null',
        'locale' => 'string',
        'style' => 'int',
        'pattern=' => 'null|string',
      ],
    ],
    'numfmt_format' => [
      'old' => [
        0 => 'false|string',
        'nf' => 'NumberFormatter',
        'num' => 'float|int',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'NumberFormatter',
        'num' => 'float|int',
        'type=' => 'int',
      ],
    ],
    'numfmt_format_currency' => [
      'old' => [
        0 => 'false|string',
        'nf' => 'NumberFormatter',
        'num' => 'float',
        'currency' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'NumberFormatter',
        'amount' => 'float',
        'currency' => 'string',
      ],
    ],
    'numfmt_get_attribute' => [
      'old' => [
        0 => 'false|float|int',
        'nf' => 'NumberFormatter',
        'attr' => 'int',
      ],
      'new' => [
        0 => 'false|float|int',
        'formatter' => 'NumberFormatter',
        'attribute' => 'int',
      ],
    ],
    'numfmt_get_error_code' => [
      'old' => [
        0 => 'int',
        'nf' => 'NumberFormatter',
      ],
      'new' => [
        0 => 'int',
        'formatter' => 'NumberFormatter',
      ],
    ],
    'numfmt_get_error_message' => [
      'old' => [
        0 => 'string',
        'nf' => 'NumberFormatter',
      ],
      'new' => [
        0 => 'string',
        'formatter' => 'NumberFormatter',
      ],
    ],
    'numfmt_get_locale' => [
      'old' => [
        0 => 'false|string',
        'nf' => 'NumberFormatter',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'NumberFormatter',
        'type=' => 'int',
      ],
    ],
    'numfmt_get_pattern' => [
      'old' => [
        0 => 'false|string',
        'nf' => 'NumberFormatter',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'NumberFormatter',
      ],
    ],
    'numfmt_get_symbol' => [
      'old' => [
        0 => 'false|string',
        'nf' => 'NumberFormatter',
        'attr' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'NumberFormatter',
        'symbol' => 'int',
      ],
    ],
    'numfmt_get_text_attribute' => [
      'old' => [
        0 => 'false|string',
        'nf' => 'NumberFormatter',
        'attr' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'formatter' => 'NumberFormatter',
        'attribute' => 'int',
      ],
    ],
    'numfmt_parse' => [
      'old' => [
        0 => 'false|float|int',
        'formatter' => 'NumberFormatter',
        'string' => 'string',
        'type=' => 'int',
        '&position=' => 'int',
      ],
      'new' => [
        0 => 'false|float|int',
        'formatter' => 'NumberFormatter',
        'string' => 'string',
        'type=' => 'int',
        '&offset=' => 'int',
      ],
    ],
    'numfmt_parse_currency' => [
      'old' => [
        0 => 'false|float',
        'formatter' => 'NumberFormatter',
        'string' => 'string',
        '&w currency' => 'string',
        '&position=' => 'int',
      ],
      'new' => [
        0 => 'false|float',
        'formatter' => 'NumberFormatter',
        'string' => 'string',
        '&w currency' => 'string',
        '&offset=' => 'int',
      ],
    ],
    'numfmt_set_attribute' => [
      'old' => [
        0 => 'bool',
        'nf' => 'NumberFormatter',
        'attr' => 'int',
        'value' => 'float|int',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'NumberFormatter',
        'attribute' => 'int',
        'value' => 'float|int',
      ],
    ],
    'numfmt_set_pattern' => [
      'old' => [
        0 => 'bool',
        'nf' => 'NumberFormatter',
        'pattern' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'NumberFormatter',
        'pattern' => 'string',
      ],
    ],
    'numfmt_set_symbol' => [
      'old' => [
        0 => 'bool',
        'nf' => 'NumberFormatter',
        'attr' => 'int',
        'symbol' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'NumberFormatter',
        'symbol' => 'int',
        'value' => 'string',
      ],
    ],
    'numfmt_set_text_attribute' => [
      'old' => [
        0 => 'bool',
        'nf' => 'NumberFormatter',
        'attr' => 'int',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'formatter' => 'NumberFormatter',
        'attribute' => 'int',
        'value' => 'string',
      ],
    ],
    'ob_implicit_flush' => [
      'old' => [
        0 => 'void',
        'flag=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'enable=' => 'bool',
      ],
    ],
    'ob_start' => [
      'old' => [
        0 => 'bool',
        'user_function=' => 'array<array-key, mixed>|callable[impure]|null|string',
        'chunk_size=' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'callback=' => 'array<array-key, mixed>|callable[impure]|null|string',
        'chunk_size=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'oci_bind_array_by_name' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
        'column_name' => 'string',
        '&variable' => 'array<array-key, mixed>',
        'maximum_array_length' => 'int',
        'maximum_item_length=' => 'int',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'param' => 'string',
        '&var' => 'array<array-key, mixed>',
        'max_array_length' => 'int',
        'max_item_length=' => 'int',
        'type=' => 'int',
      ],
    ],
    'oci_bind_by_name' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
        'column_name' => 'string',
        '&variable' => 'mixed',
        'maximum_length=' => 'int',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'param' => 'string',
        '&var' => 'mixed',
        'max_length=' => 'int',
        'type=' => 'int',
      ],
    ],
    'oci_cancel' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
      ],
    ],
    'oci_close' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
      ],
      'new' => [
        0 => 'bool|null',
        'connection' => 'resource',
      ],
    ],
    'oci_collection_assign' => [
      'old' => [
        0 => 'bool',
        'collection_to' => 'OCICollection',
        'collection_from' => 'OCICollection',
      ],
      'new' => [
        0 => 'bool',
        'to' => 'OCICollection',
        'from' => 'OCICollection',
      ],
    ],
    'oci_collection_element_get' => [
      'old' => [
        0 => 'false|string',
        'collection' => 'OCICollection',
        'index' => 'int',
      ],
      'new' => [
        0 => 'false|float|null|string',
        'collection' => 'OCICollection',
        'index' => 'int',
      ],
    ],
    'oci_collection_max' => [
      'old' => [
        0 => 'false|int',
        'collection' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'collection' => 'OCICollection',
      ],
    ],
    'oci_collection_size' => [
      'old' => [
        0 => 'false|int',
        'collection' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'collection' => 'OCICollection',
      ],
    ],
    'oci_collection_trim' => [
      'old' => [
        0 => 'bool',
        'collection' => 'OCICollection',
        'number' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'collection' => 'OCICollection',
        'num' => 'int',
      ],
    ],
    'oci_commit' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
      ],
    ],
    'oci_connect' => [
      'old' => [
        0 => 'false|resource',
        'username' => 'string',
        'password' => 'string',
        'connection_string=' => 'string',
        'character_set=' => 'string',
        'session_mode=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'username' => 'string',
        'password' => 'string',
        'connection_string=' => 'null|string',
        'encoding=' => 'string',
        'session_mode=' => 'int',
      ],
    ],
    'oci_define_by_name' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
        'column_name' => 'string',
        '&w variable' => 'mixed',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'column' => 'string',
        '&w var' => 'mixed',
        'type=' => 'int',
      ],
    ],
    'oci_error' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'connection_or_statement_resource=' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection_or_statement=' => 'resource',
      ],
    ],
    'oci_execute' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'mode=' => 'int',
      ],
    ],
    'oci_fetch' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
      ],
    ],
    'oci_fetch_all' => [
      'old' => [
        0 => 'false|int',
        'statement_resource' => 'resource',
        '&w output' => 'array<array-key, mixed>',
        'skip=' => 'int',
        'maximum_rows=' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'resource',
        '&w output' => 'array<array-key, mixed>',
        'offset=' => 'int',
        'limit=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'oci_fetch_array' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'statement_resource' => 'resource',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'statement' => 'resource',
        'mode=' => 'int',
      ],
    ],
    'oci_fetch_assoc' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'statement' => 'resource',
      ],
    ],
    'oci_fetch_object' => [
      'old' => [
        0 => 'false|object',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'false|stdClass',
        'statement' => 'resource',
        'mode=' => 'int',
      ],
    ],
    'oci_fetch_row' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'statement' => 'resource',
      ],
    ],
    'oci_field_is_null' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
        'column_number_or_name' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'column' => 'int|string',
      ],
    ],
    'oci_field_name' => [
      'old' => [
        0 => 'false|string',
        'statement_resource' => 'resource',
        'column_number_or_name' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'statement' => 'resource',
        'column' => 'int|string',
      ],
    ],
    'oci_field_precision' => [
      'old' => [
        0 => 'false|int',
        'statement_resource' => 'resource',
        'column_number_or_name' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'column' => 'int|string',
      ],
    ],
    'oci_field_scale' => [
      'old' => [
        0 => 'false|int',
        'statement_resource' => 'resource',
        'column_number_or_name' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'column' => 'int|string',
      ],
    ],
    'oci_field_size' => [
      'old' => [
        0 => 'false|int',
        'statement_resource' => 'resource',
        'column_number_or_name' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'column' => 'int|string',
      ],
    ],
    'oci_field_type' => [
      'old' => [
        0 => 'false|mixed',
        'statement_resource' => 'resource',
        'column_number_or_name' => 'mixed',
      ],
      'new' => [
        0 => 'false|int|string',
        'statement' => 'resource',
        'column' => 'int|string',
      ],
    ],
    'oci_field_type_raw' => [
      'old' => [
        0 => 'false|int',
        'statement_resource' => 'resource',
        'column_number_or_name' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'column' => 'int|string',
      ],
    ],
    'oci_free_collection' => [
      'old' => [
        0 => 'bool',
        'collection' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'collection' => 'OCICollection',
      ],
    ],
    'oci_free_cursor' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
      ],
    ],
    'oci_free_descriptor' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
      ],
    ],
    'oci_free_statement' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
      ],
    ],
    'oci_get_implicit_resultset' => [
      'old' => [
        0 => 'false|resource',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'statement' => 'resource',
      ],
    ],
    'oci_internal_debug' => [
      'old' => [
        0 => 'void',
        'mode' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'onoff' => 'bool',
      ],
    ],
    'oci_lob_append' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor_to' => 'OCILob',
        'lob_descriptor_from' => 'OCILob',
      ],
      'new' => [
        0 => 'bool',
        'to' => 'OCILob',
        'from' => 'OCILob',
      ],
    ],
    'oci_lob_copy' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor_to' => 'OCILob',
        'lob_descriptor_from' => 'OCILob',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'to' => 'OCILob',
        'from' => 'OCILob',
        'length=' => 'int|null',
      ],
    ],
    'oci_lob_eof' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
      ],
    ],
    'oci_lob_erase' => [
      'old' => [
        0 => 'false|int',
        'lob_descriptor' => 'OCILob',
        'offset=' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'lob' => 'OCILob',
        'offset=' => 'int|null',
        'length=' => 'int|null',
      ],
    ],
    'oci_lob_export' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'OCILob',
        'filename' => 'string',
        'start=' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
        'filename' => 'string',
        'offset=' => 'int|null',
        'length=' => 'int|null',
      ],
    ],
    'oci_lob_flush' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'OCILob',
        'flag=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
        'flag=' => 'int',
      ],
    ],
    'oci_lob_import' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'OCILob',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
        'filename' => 'string',
      ],
    ],
    'oci_lob_is_equal' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'OCILob',
        'lob_descriptor_2' => 'OCILob',
      ],
      'new' => [
        0 => 'bool',
        'lob1' => 'OCILob',
        'lob2' => 'OCILob',
      ],
    ],
    'oci_lob_load' => [
      'old' => [
        0 => 'false|string',
        'lob_descriptor' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'lob' => 'OCILob',
      ],
    ],
    'oci_lob_read' => [
      'old' => [
        0 => 'false|string',
        'lob_descriptor' => 'OCILob',
        'length' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'lob' => 'OCILob',
        'length' => 'int',
      ],
    ],
    'oci_lob_rewind' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
      ],
    ],
    'oci_lob_save' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'OCILob',
        'data' => 'string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
        'data' => 'string',
        'offset=' => 'int',
      ],
    ],
    'oci_lob_seek' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'OCILob',
        'offset' => 'int',
        'whence=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
        'offset' => 'int',
        'whence=' => 'int',
      ],
    ],
    'oci_lob_size' => [
      'old' => [
        0 => 'false|int',
        'lob_descriptor' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'lob' => 'OCILob',
      ],
    ],
    'oci_lob_tell' => [
      'old' => [
        0 => 'false|int',
        'lob_descriptor' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'lob' => 'OCILob',
      ],
    ],
    'oci_lob_truncate' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'OCILob',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
        'length=' => 'int',
      ],
    ],
    'oci_lob_write' => [
      'old' => [
        0 => 'false|int',
        'lob_descriptor' => 'OCILob',
        'string' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'lob' => 'OCILob',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'oci_new_collection' => [
      'old' => [
        0 => 'OCICollection|false',
        'connection_resource' => 'resource',
        'type_name' => 'string',
        'schema_name=' => 'string',
      ],
      'new' => [
        0 => 'OCICollection|false',
        'connection' => 'resource',
        'type_name' => 'string',
        'schema=' => 'null|string',
      ],
    ],
    'oci_new_connect' => [
      'old' => [
        0 => 'false|resource',
        'username' => 'string',
        'password' => 'string',
        'connection_string=' => 'string',
        'character_set=' => 'string',
        'session_mode=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'username' => 'string',
        'password' => 'string',
        'connection_string=' => 'null|string',
        'encoding=' => 'string',
        'session_mode=' => 'int',
      ],
    ],
    'oci_new_cursor' => [
      'old' => [
        0 => 'false|resource',
        'connection_resource' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'connection' => 'resource',
      ],
    ],
    'oci_new_descriptor' => [
      'old' => [
        0 => 'OCILob|false',
        'connection_resource' => 'resource',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'OCILob|null',
        'connection' => 'resource',
        'type=' => 'int',
      ],
    ],
    'oci_num_fields' => [
      'old' => [
        0 => 'false|int',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'resource',
      ],
    ],
    'oci_num_rows' => [
      'old' => [
        0 => 'false|int',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
      ],
    ],
    'oci_parse' => [
      'old' => [
        0 => 'false|resource',
        'connection_resource' => 'resource',
        'sql_text' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'sql' => 'string',
      ],
    ],
    'oci_password_change' => [
      'old' => [
        0 => 'bool',
        'connection_resource_or_connection_string' => 'resource',
        'username' => 'string',
        'old_password' => 'string',
        'new_password' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'username' => 'string',
        'old_password' => 'string',
        'new_password' => 'string',
      ],
    ],
    'oci_pconnect' => [
      'old' => [
        0 => 'false|resource',
        'username' => 'string',
        'password' => 'string',
        'connection_string=' => 'string',
        'character_set=' => 'string',
        'session_mode=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'username' => 'string',
        'password' => 'string',
        'connection_string=' => 'null|string',
        'encoding=' => 'string',
        'session_mode=' => 'int',
      ],
    ],
    'oci_register_taf_callback' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'function_name=' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'callback' => 'callable[impure]|null',
      ],
    ],
    'oci_result' => [
      'old' => [
        0 => 'false|mixed',
        'statement_resource' => 'resource',
        'column_number_or_name' => 'mixed',
      ],
      'new' => [
        0 => 'false|mixed',
        'statement' => 'resource',
        'column' => 'int|string',
      ],
    ],
    'oci_rollback' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
      ],
    ],
    'oci_server_version' => [
      'old' => [
        0 => 'false|string',
        'connection_resource' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'connection' => 'resource',
      ],
    ],
    'oci_set_action' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'action' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'action' => 'string',
      ],
    ],
    'oci_set_call_timeout' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'call_timeout' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'timeout' => 'int',
      ],
    ],
    'oci_set_client_identifier' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'client_identifier' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'client_id' => 'string',
      ],
    ],
    'oci_set_client_info' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'client_information' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'client_info' => 'string',
      ],
    ],
    'oci_set_db_operation' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'action' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'action' => 'string',
      ],
    ],
    'oci_set_edition' => [
      'old' => [
        0 => 'bool',
        'edition_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'edition' => 'string',
      ],
    ],
    'oci_set_module_name' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
        'module_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'name' => 'string',
      ],
    ],
    'oci_set_prefetch' => [
      'old' => [
        0 => 'bool',
        'statement_resource' => 'resource',
        'number_of_rows' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'rows' => 'int',
      ],
    ],
    'oci_statement_type' => [
      'old' => [
        0 => 'false|string',
        'statement_resource' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'statement' => 'resource',
      ],
    ],
    'oci_unregister_taf_callback' => [
      'old' => [
        0 => 'bool',
        'connection_resource' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
      ],
    ],
    'ocicollection::append' => [
      'old' => [
        0 => 'bool',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'value' => 'string',
      ],
    ],
    'ocicollection::assignelem' => [
      'old' => [
        0 => 'bool',
        'index' => 'int',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'index' => 'int',
        'value' => 'string',
      ],
    ],
    'ocifetchinto' => [
      'old' => [
        0 => 'bool|int',
        'statement_resource' => 'resource',
        '&w result' => 'array<array-key, mixed>',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        '&w result' => 'array<array-key, mixed>',
        'mode=' => 'int',
      ],
    ],
    'ocigetbufferinglob' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
      ],
    ],
    'ocilob::append' => [
      'old' => [
        0 => 'bool',
        'lob_from' => 'OCILob',
      ],
      'new' => [
        0 => 'bool',
        'from' => 'OCILob',
      ],
    ],
    'ocilob::erase' => [
      'old' => [
        0 => 'false|int',
        'offset=' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'offset=' => 'int|null',
        'length=' => 'int|null',
      ],
    ],
    'ocilob::export' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'start=' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'offset=' => 'int|null',
        'length=' => 'int|null',
      ],
    ],
    'ocilob::savefile' => [
      'old' => [
        0 => 'bool',
        'filename' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
      ],
    ],
    'ocilob::setbuffering' => [
      'old' => [
        0 => 'bool',
        'on_off' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'mode' => 'bool',
      ],
    ],
    'ocilob::write' => [
      'old' => [
        0 => 'false|int',
        'data' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'ocilob::writetemporary' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        'lob_type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        'type=' => 'int',
      ],
    ],
    'ocilob::writetofile' => [
      'old' => [
        0 => 'bool',
        'filename' => 'mixed',
        'start' => 'mixed',
        'length' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'offset=' => 'int|null',
        'length=' => 'int|null',
      ],
    ],
    'ocisetbufferinglob' => [
      'old' => [
        0 => 'bool',
        'lob_descriptor' => 'OCILob',
        'mode' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'OCILob',
        'mode' => 'bool',
      ],
    ],
    'octdec' => [
      'old' => [
        0 => 'float|int',
        'octal_number' => 'string',
      ],
      'new' => [
        0 => 'float|int',
        'octal_string' => 'string',
      ],
    ],
    'odbc_autocommit' => [
      'old' => [
        0 => 'bool|int',
        'connection_id' => 'resource',
        'onoff=' => 'bool',
      ],
      'new' => [
        0 => 'bool|int',
        'odbc' => 'resource',
        'enable=' => 'bool',
      ],
    ],
    'odbc_binmode' => [
      'old' => [
        0 => 'bool',
        'result_id' => 'resource',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'mode' => 'int',
      ],
    ],
    'odbc_close' => [
      'old' => [
        0 => 'void',
        'connection_id' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'odbc' => 'resource',
      ],
    ],
    'odbc_columnprivileges' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
        'column' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
        'column' => 'string',
      ],
    ],
    'odbc_columns' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'qualifier=' => 'null|string',
        'owner=' => 'null|string',
        'table_name=' => 'null|string',
        'column_name=' => 'null|string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'table=' => 'null|string',
        'column=' => 'null|string',
      ],
    ],
    'odbc_commit' => [
      'old' => [
        0 => 'bool',
        'connection_id' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'odbc' => 'resource',
      ],
    ],
    'odbc_cursor' => [
      'old' => [
        0 => 'false|string',
        'result_id' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'statement' => 'resource',
      ],
    ],
    'odbc_data_source' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'connection_id' => 'resource',
        'fetch_type' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'odbc' => 'resource',
        'fetch_type' => 'int',
      ],
    ],
    'odbc_do' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'query' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'query' => 'string',
      ],
    ],
    'odbc_error' => [
      'old' => [
        0 => 'string',
        'connection_id=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'odbc=' => 'resource',
      ],
    ],
    'odbc_errormsg' => [
      'old' => [
        0 => 'string',
        'connection_id=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'odbc=' => 'resource',
      ],
    ],
    'odbc_exec' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'query' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'query' => 'string',
      ],
    ],
    'odbc_execute' => [
      'old' => [
        0 => 'bool',
        'result_id' => 'resource',
        'parameters_array=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'params=' => 'array<array-key, mixed>',
      ],
    ],
    'odbc_fetch_array' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'result' => 'resource',
        'rownumber=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'statement' => 'resource',
        'row=' => 'int',
      ],
    ],
    'odbc_fetch_into' => [
      'old' => [
        0 => 'false|int',
        'result_id' => 'resource',
        '&w result_array' => 'array<array-key, mixed>',
        'rownumber=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        '&w array' => 'array<array-key, mixed>',
        'row=' => 'int',
      ],
    ],
    'odbc_fetch_object' => [
      'old' => [
        0 => 'false|stdClass',
        'result' => 'resource',
        'rownumber=' => 'int',
      ],
      'new' => [
        0 => 'false|stdClass',
        'statement' => 'resource',
        'row=' => 'int',
      ],
    ],
    'odbc_fetch_row' => [
      'old' => [
        0 => 'bool',
        'result_id' => 'resource',
        'row_number=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'row=' => 'int|null',
      ],
    ],
    'odbc_field_len' => [
      'old' => [
        0 => 'false|int',
        'result_id' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'field' => 'int',
      ],
    ],
    'odbc_field_name' => [
      'old' => [
        0 => 'false|string',
        'result_id' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'statement' => 'resource',
        'field' => 'int',
      ],
    ],
    'odbc_field_num' => [
      'old' => [
        0 => 'false|int',
        'result_id' => 'resource',
        'field_name' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'field' => 'string',
      ],
    ],
    'odbc_field_precision' => [
      'old' => [
        0 => 'false|int',
        'result_id' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'field' => 'int',
      ],
    ],
    'odbc_field_scale' => [
      'old' => [
        0 => 'false|int',
        'result_id' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'field' => 'int',
      ],
    ],
    'odbc_field_type' => [
      'old' => [
        0 => 'false|string',
        'result_id' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'statement' => 'resource',
        'field' => 'int',
      ],
    ],
    'odbc_foreignkeys' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'pk_qualifier' => 'null|string',
        'pk_owner' => 'string',
        'pk_table' => 'string',
        'fk_qualifier' => 'string',
        'fk_owner' => 'string',
        'fk_table' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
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
        'result_id' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
      ],
    ],
    'odbc_gettypeinfo' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'data_type=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'data_type=' => 'int',
      ],
    ],
    'odbc_longreadlen' => [
      'old' => [
        0 => 'bool',
        'result_id' => 'resource',
        'length' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
        'length' => 'int',
      ],
    ],
    'odbc_next_result' => [
      'old' => [
        0 => 'bool',
        'result_id' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'statement' => 'resource',
      ],
    ],
    'odbc_num_fields' => [
      'old' => [
        0 => 'int',
        'result_id' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'resource',
      ],
    ],
    'odbc_num_rows' => [
      'old' => [
        0 => 'int',
        'result_id' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'statement' => 'resource',
      ],
    ],
    'odbc_prepare' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'query' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'query' => 'string',
      ],
    ],
    'odbc_primarykeys' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'qualifier' => 'null|string',
        'owner' => 'string',
        'table' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
      ],
    ],
    'odbc_procedurecolumns' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'qualifier=' => 'null|string',
        'owner=' => 'null|string',
        'proc=' => 'null|string',
        'column=' => 'null|string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'procedure=' => 'null|string',
        'column=' => 'null|string',
      ],
    ],
    'odbc_procedures' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'qualifier=' => 'null|string',
        'owner=' => 'null|string',
        'name=' => 'null|string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'procedure=' => 'null|string',
      ],
    ],
    'odbc_result' => [
      'old' => [
        0 => 'bool|null|string',
        'result_id' => 'resource',
        'field' => 'int|string',
      ],
      'new' => [
        0 => 'bool|null|string',
        'statement' => 'resource',
        'field' => 'int|string',
      ],
    ],
    'odbc_result_all' => [
      'old' => [
        0 => 'false|int',
        'result_id' => 'resource',
        'format=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'resource',
        'format=' => 'string',
      ],
    ],
    'odbc_rollback' => [
      'old' => [
        0 => 'bool',
        'connection_id' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'odbc' => 'resource',
      ],
    ],
    'odbc_setoption' => [
      'old' => [
        0 => 'bool',
        'conn_id' => 'resource',
        'which' => 'int',
        'option' => 'int',
        'value' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'odbc' => 'resource',
        'which' => 'int',
        'option' => 'int',
        'value' => 'int',
      ],
    ],
    'odbc_specialcolumns' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'type' => 'int',
        'qualifier' => 'null|string',
        'owner' => 'string',
        'table' => 'string',
        'scope' => 'int',
        'nullable' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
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
        'connection_id' => 'resource',
        'qualifier' => 'null|string',
        'owner' => 'string',
        'name' => 'string',
        'unique' => 'int',
        'accuracy' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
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
        'connection_id' => 'resource',
        'qualifier' => 'null|string',
        'owner' => 'string',
        'name' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog' => 'null|string',
        'schema' => 'string',
        'table' => 'string',
      ],
    ],
    'odbc_tables' => [
      'old' => [
        0 => 'false|resource',
        'connection_id' => 'resource',
        'qualifier=' => 'null|string',
        'owner=' => 'string',
        'name=' => 'string',
        'table_types=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'odbc' => 'resource',
        'catalog=' => 'null|string',
        'schema=' => 'null|string',
        'table=' => 'null|string',
        'types=' => 'null|string',
      ],
    ],
    'opcache_compile_file' => [
      'old' => [
        0 => 'bool',
        'file' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
      ],
    ],
    'opcache_get_status' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'fetch_scripts=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'include_scripts=' => 'bool',
      ],
    ],
    'opcache_invalidate' => [
      'old' => [
        0 => 'bool',
        'script' => 'string',
        'force=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'force=' => 'bool',
      ],
    ],
    'opcache_is_script_cached' => [
      'old' => [
        0 => 'bool',
        'script' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
      ],
    ],
    'opendir' => [
      'old' => [
        0 => 'false|resource',
        'path' => 'string',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'directory' => 'string',
        'context=' => 'null|resource',
      ],
    ],
    'openlog' => [
      'old' => [
        0 => 'true',
        'ident' => 'string',
        'option' => 'int',
        'facility' => 'int',
      ],
      'new' => [
        0 => 'true',
        'prefix' => 'string',
        'flags' => 'int',
        'facility' => 'int',
      ],
    ],
    'openssl_cipher_iv_length' => [
      'old' => [
        0 => 'false|int',
        'method' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'cipher_algo' => 'string',
      ],
    ],
    'openssl_csr_export' => [
      'old' => [
        0 => 'bool',
        'csr' => 'resource|string',
        '&w out' => 'string',
        'notext=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'csr' => 'OpenSSLCertificateSigningRequest|string',
        '&w output' => 'string',
        'no_text=' => 'bool',
      ],
    ],
    'openssl_csr_export_to_file' => [
      'old' => [
        0 => 'bool',
        'csr' => 'resource|string',
        'outfilename' => 'string',
        'notext=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'csr' => 'OpenSSLCertificateSigningRequest|string',
        'output_filename' => 'string',
        'no_text=' => 'bool',
      ],
    ],
    'openssl_csr_get_public_key' => [
      'old' => [
        0 => 'false|resource',
        'csr' => 'resource|string',
        'use_shortnames=' => 'bool',
      ],
      'new' => [
        0 => 'OpenSSLAsymmetricKey|false',
        'csr' => 'OpenSSLCertificateSigningRequest|string',
        'short_names=' => 'bool',
      ],
    ],
    'openssl_csr_get_subject' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'csr' => 'resource|string',
        'use_shortnames=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'csr' => 'OpenSSLCertificateSigningRequest|string',
        'short_names=' => 'bool',
      ],
    ],
    'openssl_csr_new' => [
      'old' => [
        0 => 'false|resource',
        'dn' => 'array<array-key, mixed>',
        '&w privkey' => 'resource',
        'configargs=' => 'array<array-key, mixed>',
        'extraattribs=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'OpenSSLCertificateSigningRequest|false',
        'distinguished_names' => 'array<array-key, mixed>',
        '&w private_key' => 'OpenSSLAsymmetricKey',
        'options=' => 'array<array-key, mixed>|null',
        'extra_attributes=' => 'array<array-key, mixed>|null',
      ],
    ],
    'openssl_csr_sign' => [
      'old' => [
        0 => 'false|resource',
        'csr' => 'resource|string',
        'x509' => 'null|resource|string',
        'priv_key' => 'array<array-key, mixed>|resource|string',
        'days' => 'int',
        'config_args=' => 'array<array-key, mixed>',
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
        'tag=' => 'string',
        'aad=' => 'string',
      ],
    ],
    'openssl_dh_compute_key' => [
      'old' => [
        0 => 'false|string',
        'pub_key' => 'string',
        'dh_key' => 'resource',
      ],
      'new' => [
        0 => 'false|string',
        'public_key' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey',
      ],
    ],
    'openssl_digest' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'method' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'digest_algo' => 'string',
        'binary=' => 'bool',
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
        'aad=' => 'string',
        'tag_length=' => 'int',
      ],
    ],
    'openssl_free_key' => [
      'old' => [
        0 => 'void',
        'key' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'key' => 'OpenSSLAsymmetricKey',
      ],
    ],
    'openssl_get_privatekey' => [
      'old' => [
        0 => 'false|resource',
        'key' => 'string',
        'passphrase=' => 'string',
      ],
      'new' => [
        0 => 'OpenSSLAsymmetricKey|false',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'passphrase=' => 'null|string',
      ],
    ],
    'openssl_get_publickey' => [
      'old' => [
        0 => 'false|resource',
        'cert' => 'resource|string',
      ],
      'new' => [
        0 => 'OpenSSLAsymmetricKey|false',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
      ],
    ],
    'openssl_open' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w opendata' => 'string',
        'ekey' => 'string',
        'privkey' => 'array<array-key, mixed>|resource|string',
        'method=' => 'string',
        'iv=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w output' => 'string',
        'encrypted_key' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'cipher_algo' => 'string',
        'iv=' => 'null|string',
      ],
    ],
    'openssl_pbkdf2' => [
      'old' => [
        0 => 'false|string',
        'password' => 'string',
        'salt' => 'string',
        'key_length' => 'int',
        'iterations' => 'int',
        'digest_algorithm=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'password' => 'string',
        'salt' => 'string',
        'key_length' => 'int',
        'iterations' => 'int',
        'digest_algo=' => 'string',
      ],
    ],
    'openssl_pkcs12_export' => [
      'old' => [
        0 => 'bool',
        'x509' => 'resource|string',
        '&w out' => 'string',
        'priv_key' => 'array<array-key, mixed>|resource|string',
        'pass' => 'string',
        'args=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'certificate' => 'OpenSSLCertificate|string',
        '&w output' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'passphrase' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'openssl_pkcs12_export_to_file' => [
      'old' => [
        0 => 'bool',
        'x509' => 'resource|string',
        'filename' => 'string',
        'priv_key' => 'array<array-key, mixed>|resource|string',
        'pass' => 'string',
        'args=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'certificate' => 'OpenSSLCertificate|string',
        'output_filename' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'passphrase' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'openssl_pkcs12_read' => [
      'old' => [
        0 => 'bool',
        'PKCS12' => 'string',
        '&w certs' => 'array<array-key, mixed>',
        'pass' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'pkcs12' => 'string',
        '&w certificates' => 'array<array-key, mixed>',
        'passphrase' => 'string',
      ],
    ],
    'openssl_pkcs7_decrypt' => [
      'old' => [
        0 => 'bool',
        'infilename' => 'string',
        'outfilename' => 'string',
        'recipcert' => 'resource|string',
        'recipkey=' => 'array<array-key, mixed>|resource|string',
      ],
      'new' => [
        0 => 'bool',
        'input_filename' => 'string',
        'output_filename' => 'string',
        'certificate' => 'OpenSSLCertificate|string',
        'private_key=' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|null|string',
      ],
    ],
    'openssl_pkcs7_encrypt' => [
      'old' => [
        0 => 'bool',
        'infile' => 'string',
        'outfile' => 'string',
        'recipcerts' => 'array<array-key, mixed>|resource|string',
        'headers' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'cipher=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'input_filename' => 'string',
        'output_filename' => 'string',
        'certificate' => 'OpenSSLCertificate|list<OpenSSLCertificate|string>|string',
        'headers' => 'array<array-key, mixed>|null',
        'flags=' => 'int',
        'cipher_algo=' => 'int',
      ],
    ],
    'openssl_pkcs7_read' => [
      'old' => [
        0 => 'bool',
        'infilename' => 'string',
        '&w certs' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w certificates' => 'array<array-key, mixed>',
      ],
    ],
    'openssl_pkcs7_sign' => [
      'old' => [
        0 => 'bool',
        'infile' => 'string',
        'outfile' => 'string',
        'signcert' => 'resource|string',
        'signkey' => 'array<array-key, mixed>|resource|string',
        'headers' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'extracertsfilename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'input_filename' => 'string',
        'output_filename' => 'string',
        'certificate' => 'OpenSSLCertificate|string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'headers' => 'array<array-key, mixed>|null',
        'flags=' => 'int',
        'untrusted_certificates_filename=' => 'null|string',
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
        'pk7=' => 'string',
      ],
      'new' => [
        0 => 'bool|int',
        'input_filename' => 'string',
        'flags' => 'int',
        'signers_certificates_filename=' => 'null|string',
        'ca_info=' => 'array<array-key, mixed>',
        'untrusted_certificates_filename=' => 'null|string',
        'content=' => 'null|string',
        'output_filename=' => 'null|string',
      ],
    ],
    'openssl_pkey_derive' => [
      'old' => [
        0 => 'false|string',
        'peer_pub_key' => 'mixed',
        'priv_key' => 'mixed',
        'keylen=' => 'int|null',
      ],
      'new' => [
        0 => 'false|string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'key_length=' => 'int',
      ],
    ],
    'openssl_pkey_export' => [
      'old' => [
        0 => 'bool',
        'key' => 'resource',
        '&w out' => 'string',
        'passphrase=' => 'null|string',
        'config_args=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        '&w output' => 'string',
        'passphrase=' => 'null|string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'openssl_pkey_export_to_file' => [
      'old' => [
        0 => 'bool',
        'key' => 'array<array-key, mixed>|resource|string',
        'outfilename' => 'string',
        'passphrase=' => 'null|string',
        'config_args=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'output_filename' => 'string',
        'passphrase=' => 'null|string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'openssl_pkey_free' => [
      'old' => [
        0 => 'void',
        'key' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'key' => 'OpenSSLAsymmetricKey',
      ],
    ],
    'openssl_pkey_get_details' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'OpenSSLAsymmetricKey',
      ],
    ],
    'openssl_pkey_get_private' => [
      'old' => [
        0 => 'false|resource',
        'key' => 'string',
        'passphrase=' => 'string',
      ],
      'new' => [
        0 => 'OpenSSLAsymmetricKey|false',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|array<array-key, mixed>|string',
        'passphrase=' => 'null|string',
      ],
    ],
    'openssl_pkey_get_public' => [
      'old' => [
        0 => 'false|resource',
        'cert' => 'resource|string',
      ],
      'new' => [
        0 => 'OpenSSLAsymmetricKey|false',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
      ],
    ],
    'openssl_pkey_new' => [
      'old' => [
        0 => 'false|resource',
        'configargs=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'OpenSSLAsymmetricKey|false',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'openssl_private_decrypt' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w crypted' => 'string',
        'key' => 'array<array-key, mixed>|resource|string',
        'padding=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w decrypted_data' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'padding=' => 'int',
      ],
    ],
    'openssl_private_encrypt' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w crypted' => 'string',
        'key' => 'array<array-key, mixed>|resource|string',
        'padding=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w encrypted_data' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'padding=' => 'int',
      ],
    ],
    'openssl_public_decrypt' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w crypted' => 'string',
        'key' => 'resource|string',
        'padding=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w decrypted_data' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'padding=' => 'int',
      ],
    ],
    'openssl_public_encrypt' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w crypted' => 'string',
        'key' => 'resource|string',
        'padding=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w encrypted_data' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'padding=' => 'int',
      ],
    ],
    'openssl_random_pseudo_bytes' => [
      'old' => [
        0 => 'string',
        'length' => 'int',
        '&w result_is_strong=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'length' => 'int',
        '&w strong_result=' => 'bool',
      ],
    ],
    'openssl_seal' => [
      'old' => [
        0 => 'false|int',
        'data' => 'string',
        '&w sealdata' => 'string',
        '&w ekeys' => 'array<array-key, mixed>',
        'pubkeys' => 'array<array-key, mixed>',
        'method=' => 'string',
        '&w iv=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'data' => 'string',
        '&w sealed_data' => 'string',
        '&w encrypted_keys' => 'array<array-key, mixed>',
        'public_key' => 'list<OpenSSLAsymmetricKey>',
        'cipher_algo' => 'string',
        '&w iv=' => 'string',
      ],
    ],
    'openssl_sign' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w signature' => 'string',
        'key' => 'resource|string',
        'method=' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w signature' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
      ],
    ],
    'openssl_spki_new' => [
      'old' => [
        0 => 'null|string',
        'privkey' => 'resource',
        'challenge' => 'string',
        'algo=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'private_key' => 'OpenSSLAsymmetricKey',
        'challenge' => 'string',
        'digest_algo=' => 'int',
      ],
    ],
    'openssl_verify' => [
      'old' => [
        0 => '-1|0|1',
        'data' => 'string',
        'signature' => 'string',
        'key' => 'resource|string',
        'method=' => 'int|string',
      ],
      'new' => [
        0 => '-1|0|1|false',
        'data' => 'string',
        'signature' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
      ],
    ],
    'openssl_x509_check_private_key' => [
      'old' => [
        0 => 'bool',
        'cert' => 'resource|string',
        'key' => 'array<array-key, mixed>|resource|string',
      ],
      'new' => [
        0 => 'bool',
        'certificate' => 'OpenSSLCertificate|string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
      ],
    ],
    'openssl_x509_checkpurpose' => [
      'old' => [
        0 => 'bool|int',
        'x509cert' => 'resource|string',
        'purpose' => 'int',
        'cainfo=' => 'array<array-key, mixed>',
        'untrustedfile=' => 'string',
      ],
      'new' => [
        0 => 'bool|int',
        'certificate' => 'OpenSSLCertificate|string',
        'purpose' => 'int',
        'ca_info=' => 'array<array-key, mixed>',
        'untrusted_certificates_file=' => 'null|string',
      ],
    ],
    'openssl_x509_export' => [
      'old' => [
        0 => 'bool',
        'x509' => 'resource|string',
        '&w out' => 'string',
        'notext=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'certificate' => 'OpenSSLCertificate|string',
        '&w output' => 'string',
        'no_text=' => 'bool',
      ],
    ],
    'openssl_x509_export_to_file' => [
      'old' => [
        0 => 'bool',
        'x509' => 'resource|string',
        'outfilename' => 'string',
        'notext=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'certificate' => 'OpenSSLCertificate|string',
        'output_filename' => 'string',
        'no_text=' => 'bool',
      ],
    ],
    'openssl_x509_fingerprint' => [
      'old' => [
        0 => 'false|string',
        'x509' => 'resource|string',
        'method=' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'certificate' => 'OpenSSLCertificate|string',
        'digest_algo=' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'openssl_x509_free' => [
      'old' => [
        0 => 'void',
        'x509' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'certificate' => 'OpenSSLCertificate',
      ],
    ],
    'openssl_x509_parse' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'x509' => 'resource|string',
        'shortname=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'certificate' => 'OpenSSLCertificate|string',
        'short_names=' => 'bool',
      ],
    ],
    'openssl_x509_read' => [
      'old' => [
        0 => 'false|resource',
        'cert' => 'resource|string',
      ],
      'new' => [
        0 => 'OpenSSLCertificate|false',
        'certificate' => 'OpenSSLCertificate|string',
      ],
    ],
    'openssl_x509_verify' => [
      'old' => [
        0 => 'int',
        'cert' => 'resource|string',
        'key' => 'array<array-key, mixed>|resource|string',
      ],
      'new' => [
        0 => 'int',
        'certificate' => 'OpenSSLCertificate|string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|array<array-key, mixed>|string',
      ],
    ],
    'pack' => [
      'old' => [
        0 => 'false|string',
        'format' => 'string',
        '...args=' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'format' => 'string',
        '...values=' => 'mixed',
      ],
    ],
    'parse_str' => [
      'old' => [
        0 => 'void',
        'encoded_string' => 'string',
        '&w result=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'void',
        'string' => 'string',
        '&w result' => 'array<array-key, mixed>',
      ],
    ],
    'passthru' => [
      'old' => [
        0 => 'void',
        'command' => 'string',
        '&w return_value=' => 'int',
      ],
      'new' => [
        0 => 'bool|null',
        'command' => 'string',
        '&w result_code=' => 'int',
      ],
    ],
    'password_hash' => [
      'old' => [
        0 => 'false|string',
        'password' => 'string',
        'algo' => 'int|null|string',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'string',
        'password' => 'string',
        'algo' => 'int|null|string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'pathinfo' => [
      'old' => [
        0 => 'array<array-key, mixed>|string',
        'path' => 'string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|string',
        'path' => 'string',
        'flags=' => 'int',
      ],
    ],
    'pclose' => [
      'old' => [
        0 => 'int',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'handle' => 'resource',
      ],
    ],
    'pcntl_async_signals' => [
      'old' => [
        0 => 'bool',
        'on' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'enable=' => 'bool|null',
      ],
    ],
    'pcntl_exec' => [
      'old' => [
        0 => 'false|null',
        'path' => 'string',
        'args=' => 'array<array-key, mixed>',
        'envs=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false',
        'path' => 'string',
        'args=' => 'array<array-key, mixed>',
        'env_vars=' => 'array<array-key, mixed>',
      ],
    ],
    'pcntl_getpriority' => [
      'old' => [
        0 => 'false|int',
        'pid=' => 'int',
        'process_identifier=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'process_id=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'pcntl_setpriority' => [
      'old' => [
        0 => 'bool',
        'priority' => 'int',
        'pid=' => 'int',
        'process_identifier=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'priority' => 'int',
        'process_id=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'pcntl_signal' => [
      'old' => [
        0 => 'bool',
        'signo' => 'int',
        'handler' => 'callable[impure]():void|callable[impure](int):void|callable[impure](int, array<array-key, mixed>):void|int',
        'restart_syscalls=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'signal' => 'int',
        'handler' => 'callable[impure]():void|callable[impure](int):void|callable[impure](int, array<array-key, mixed>):void|int',
        'restart_syscalls=' => 'bool',
      ],
    ],
    'pcntl_signal_get_handler' => [
      'old' => [
        0 => 'int|string',
        'signo' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'signal' => 'int',
      ],
    ],
    'pcntl_sigprocmask' => [
      'old' => [
        0 => 'bool',
        'how' => 'int',
        'set' => 'array<array-key, mixed>',
        '&w oldset=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'mode' => 'int',
        'signals' => 'array<array-key, mixed>',
        '&w old_signals=' => 'array<array-key, mixed>',
      ],
    ],
    'pcntl_sigtimedwait' => [
      'old' => [
        0 => 'false|int',
        'set' => 'array<array-key, mixed>',
        '&w info=' => 'array<array-key, mixed>',
        'seconds=' => 'int',
        'nanoseconds=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'signals' => 'array<array-key, mixed>',
        '&w info=' => 'array<array-key, mixed>',
        'seconds=' => 'int',
        'nanoseconds=' => 'int',
      ],
    ],
    'pcntl_sigwaitinfo' => [
      'old' => [
        0 => 'false|int',
        'set' => 'array<array-key, mixed>',
        '&w info=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|int',
        'signals' => 'array<array-key, mixed>',
        '&w info=' => 'array<array-key, mixed>',
      ],
    ],
    'pcntl_strerror' => [
      'old' => [
        0 => 'string',
        'errno' => 'int',
      ],
      'new' => [
        0 => 'string',
        'error_code' => 'int',
      ],
    ],
    'pcntl_wait' => [
      'old' => [
        0 => 'int',
        '&w status' => 'int',
        'options=' => 'int',
        '&w rusage=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'int',
        '&w status' => 'int',
        'flags=' => 'int',
        '&w resource_usage=' => 'array<array-key, mixed>',
      ],
    ],
    'pcntl_waitpid' => [
      'old' => [
        0 => 'int',
        'pid' => 'int',
        '&w status' => 'int',
        'options=' => 'int',
        '&w rusage=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'int',
        'process_id' => 'int',
        '&w status' => 'int',
        'flags=' => 'int',
        '&w resource_usage=' => 'array<array-key, mixed>',
      ],
    ],
    'pdo::__construct' => [
      'old' => [
        0 => 'void',
        'dsn' => 'string',
        'username=' => 'null|string',
        'passwd=' => 'null|string',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'void',
        'dsn' => 'string',
        'username=' => 'null|string',
        'password=' => 'null|string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'pdo::exec' => [
      'old' => [
        0 => 'false|int',
        'query' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'statement' => 'string',
      ],
    ],
    'pdo::lastinsertid' => [
      'old' => [
        0 => 'false|string',
        'seqname=' => 'null|string',
      ],
      'new' => [
        0 => 'false|string',
        'name=' => 'null|string',
      ],
    ],
    'pdo::pgsqlcopyfromarray' => [
      'old' => [
        0 => 'bool',
        'table_name' => 'string',
        'rows' => 'array<array-key, mixed>',
        'delimiter=' => 'string',
        'null_as=' => 'string',
        'fields=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'tableName' => 'string',
        'rows' => 'array<array-key, mixed>',
        'separator=' => 'string',
        'nullAs=' => 'string',
        'fields=' => 'null|string',
      ],
    ],
    'pdo::pgsqlcopyfromfile' => [
      'old' => [
        0 => 'bool',
        'table_name' => 'string',
        'filename' => 'string',
        'delimiter=' => 'string',
        'null_as=' => 'string',
        'fields=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'tableName' => 'string',
        'filename' => 'string',
        'separator=' => 'string',
        'nullAs=' => 'string',
        'fields=' => 'null|string',
      ],
    ],
    'pdo::pgsqlcopytoarray' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'table_name' => 'string',
        'delimiter=' => 'string',
        'null_as=' => 'string',
        'fields=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'tableName' => 'string',
        'separator=' => 'string',
        'nullAs=' => 'string',
        'fields=' => 'null|string',
      ],
    ],
    'pdo::pgsqlcopytofile' => [
      'old' => [
        0 => 'bool',
        'table_name' => 'string',
        'filename' => 'string',
        'delimiter=' => 'string',
        'null_as=' => 'string',
        'fields=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'tableName' => 'string',
        'filename' => 'string',
        'separator=' => 'string',
        'nullAs=' => 'string',
        'fields=' => 'null|string',
      ],
    ],
    'pdo::prepare' => [
      'old' => [
        0 => 'PDOStatement|false',
        'statement' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'PDOStatement|false',
        'query' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'pdo::query' => [
      'old' => [
        0 => 'PDOStatement|false',
      ],
      'new' => [
        0 => 'PDOStatement|false',
        'query' => 'string',
        'fetchMode=' => 'int|null',
        '...fetchModeArgs=' => 'mixed',
      ],
    ],
    'pdo::quote' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'paramtype=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'type=' => 'int',
      ],
    ],
    'pdostatement::bindcolumn' => [
      'old' => [
        0 => 'bool',
        'column' => 'int|string',
        '&param' => 'mixed',
        'type=' => 'int',
        'maxlen=' => 'int',
        'driverdata=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'column' => 'int|string',
        '&var' => 'mixed',
        'type=' => 'int',
        'maxLength=' => 'int',
        'driverOptions=' => 'mixed',
      ],
    ],
    'pdostatement::bindparam' => [
      'old' => [
        0 => 'bool',
        'paramno' => 'int|string',
        '&param' => 'int|string',
        'type=' => 'int',
        'maxlen=' => 'int',
        'driverdata=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'param' => 'int|string',
        '&var' => 'mixed',
        'type=' => 'int',
        'maxLength=' => 'int',
        'driverOptions=' => 'mixed',
      ],
    ],
    'pdostatement::bindvalue' => [
      'old' => [
        0 => 'bool',
        'paramno' => 'int|string',
        'param' => 'int|string',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'param' => 'int|string',
        'value' => 'mixed',
        'type=' => 'int',
      ],
    ],
    'pdostatement::debugdumpparams' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool|null',
      ],
    ],
    'pdostatement::errorcode' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'pdostatement::execute' => [
      'old' => [
        0 => 'bool',
        'bound_input_params=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'bool',
        'params=' => 'array<array-key, mixed>|null',
      ],
    ],
    'pdostatement::fetch' => [
      'old' => [
        0 => 'mixed',
        'how=' => 'int',
        'orientation=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'mode=' => 'int',
        'cursorOrientation=' => 'int',
        'cursorOffset=' => 'int',
      ],
    ],
    'pdostatement::fetchall' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'how=' => 'int',
        'class_name=' => 'callable[impure]|int|string',
        'ctor_args=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'mode=' => 'int',
        '...args=' => 'mixed',
      ],
    ],
    'pdostatement::fetchcolumn' => [
      'old' => [
        0 => 'null|scalar',
        'column_number=' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'column=' => 'int',
      ],
    ],
    'pdostatement::fetchobject' => [
      'old' => [
        0 => 'false|object',
        'class_name=' => 'class-string|null',
        'ctor_args=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|object',
        'class=' => 'class-string|null',
        'constructorArgs=' => 'array<array-key, mixed>',
      ],
    ],
    'pdostatement::getattribute' => [
      'old' => [
        0 => 'mixed',
        'attribute' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'name' => 'int',
      ],
    ],
    'pdostatement::setfetchmode' => [
      'old' => [
        0 => 'bool',
        'mode' => 'int',
        'params=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'mode' => 'int',
        '...args=' => 'mixed',
      ],
    ],
    'pfsockopen' => [
      'old' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        '&w errno=' => 'int',
        '&w errstr=' => 'string',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'false|resource',
        'hostname' => 'string',
        'port=' => 'int',
        '&w error_code=' => 'int',
        '&w error_message=' => 'string',
        'timeout=' => 'float|null',
      ],
    ],
    'pg_client_encoding' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_close' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_connect' => [
      'old' => [
        0 => 'false|resource',
        'connection_string' => 'string',
        'connect_type=' => 'int',
        'host=' => 'mixed',
        'port=' => 'mixed',
        'options=' => 'mixed',
        'tty=' => 'mixed',
        'database=' => 'mixed',
      ],
      'new' => [
        0 => 'false|resource',
        'connection_string' => 'string',
        'flags=' => 'int',
      ],
    ],
    'pg_connect_poll' => [
      'old' => [
        0 => 'int',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'connection' => 'resource',
      ],
    ],
    'pg_convert' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'db' => 'resource',
        'table' => 'string',
        'values' => 'array<array-key, mixed>',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'resource',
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
        'delimiter=' => 'string',
        'null_as=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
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
        'delimiter=' => 'string',
        'null_as=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'resource',
        'table_name' => 'string',
        'separator=' => 'string',
        'null_as=' => 'string',
      ],
    ],
    'pg_dbname' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_delete' => [
      'old' => [
        0 => 'bool|string',
        'db' => 'resource',
        'table' => 'string',
        'ids' => 'array<array-key, mixed>',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool|string',
        'connection' => 'resource',
        'table_name' => 'string',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'pg_end_copy' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_escape_bytea' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
        'data=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'connection' => 'resource',
        'string=' => 'string',
      ],
    ],
    'pg_escape_identifier' => [
      'old' => [
        0 => 'false|string',
        'connection=' => 'resource',
        'data=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'connection' => 'resource',
        'string=' => 'string',
      ],
    ],
    'pg_escape_literal' => [
      'old' => [
        0 => 'false|string',
        'connection=' => 'resource',
        'data=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'connection' => 'resource',
        'string=' => 'string',
      ],
    ],
    'pg_escape_string' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
        'data=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'connection' => 'resource',
        'string=' => 'string',
      ],
    ],
    'pg_execute' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'stmtname' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'statement_name' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
    ],
    'pg_fetch_all' => [
      'old' => [
        0 => 'array<array-key, array<array-key, mixed>>',
        'result' => 'resource',
        'result_type=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, array<array-key, mixed>>',
        'result' => 'resource',
        'mode=' => 'int',
      ],
    ],
    'pg_fetch_all_columns' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'result' => 'resource',
        'column_number=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'result' => 'resource',
        'field=' => 'int',
      ],
    ],
    'pg_fetch_array' => [
      'old' => [
        0 => 'array<array-key, null|string>|false',
        'result' => 'resource',
        'row=' => 'int|null',
        'result_type=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, null|string>|false',
        'result' => 'resource',
        'row=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'pg_fetch_object' => [
      'old' => [
        0 => 'false|object',
        'result' => 'resource',
        'row=' => 'int|null',
        'class_name=' => 'string',
        'l=' => 'array<array-key, mixed>',
        'ctor_params=' => 'mixed',
      ],
      'new' => [
        0 => 'false|object',
        'result' => 'resource',
        'row=' => 'int|null',
        'class=' => 'string',
        'constructor_args=' => 'array<array-key, mixed>',
      ],
    ],
    'pg_fetch_result' => [
      'old' => [
        0 => 'false|null|string',
        'result' => 'resource',
        'row_number=' => 'int|string',
        'field_name=' => 'mixed',
      ],
      'new' => [
        0 => 'false|null|string',
        'result' => 'resource',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_fetch_row' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'result' => 'resource',
        'row=' => 'int|null',
        'result_type=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'result' => 'resource',
        'row=' => 'int|null',
        'mode=' => 'int',
      ],
    ],
    'pg_field_is_null' => [
      'old' => [
        0 => 'false|int',
        'result' => 'resource',
        'row=' => 'int|string',
        'field_name_or_number=' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'resource',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_field_name' => [
      'old' => [
        0 => 'string',
        'result' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'string',
        'result' => 'resource',
        'field' => 'int',
      ],
    ],
    'pg_field_num' => [
      'old' => [
        0 => 'int',
        'result' => 'resource',
        'field_name' => 'string',
      ],
      'new' => [
        0 => 'int',
        'result' => 'resource',
        'field' => 'string',
      ],
    ],
    'pg_field_prtlen' => [
      'old' => [
        0 => 'false|int',
        'result' => 'resource',
        'row=' => 'int|string',
        'field_name_or_number=' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'result' => 'resource',
        'row' => 'int|string',
        'field=' => 'int|string',
      ],
    ],
    'pg_field_size' => [
      'old' => [
        0 => 'int',
        'result' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'int',
        'result' => 'resource',
        'field' => 'int',
      ],
    ],
    'pg_field_table' => [
      'old' => [
        0 => 'false|int|string',
        'result' => 'resource',
        'field_number' => 'int',
        'oid_only=' => 'bool',
      ],
      'new' => [
        0 => 'false|int|string',
        'result' => 'resource',
        'field' => 'int',
        'oid_only=' => 'bool',
      ],
    ],
    'pg_field_type' => [
      'old' => [
        0 => 'string',
        'result' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'string',
        'result' => 'resource',
        'field' => 'int',
      ],
    ],
    'pg_field_type_oid' => [
      'old' => [
        0 => 'int|string',
        'result' => 'resource',
        'field_number' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'result' => 'resource',
        'field' => 'int',
      ],
    ],
    'pg_get_notify' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'connection=' => 'resource',
        'e=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'resource',
        'mode=' => 'int',
      ],
    ],
    'pg_get_pid' => [
      'old' => [
        0 => 'int',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'connection' => 'resource',
      ],
    ],
    'pg_insert' => [
      'old' => [
        0 => 'false|resource|string',
        'db' => 'resource',
        'table' => 'string',
        'values' => 'array<array-key, mixed>',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'false|resource|string',
        'connection' => 'resource',
        'table_name' => 'string',
        'values' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'pg_last_error' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_last_notice' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool|string',
        'connection' => 'resource',
        'option=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool|string',
        'connection' => 'resource',
        'mode=' => 'int',
      ],
    ],
    'pg_lo_close' => [
      'old' => [
        0 => 'bool',
        'large_object' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'resource',
      ],
    ],
    'pg_lo_create' => [
      'old' => [
        0 => 'false|int|string',
        'connection=' => 'resource',
        'large_object_id=' => 'int|string',
      ],
      'new' => [
        0 => 'false|int|string',
        'connection=' => 'resource',
        'oid=' => 'int|string',
      ],
    ],
    'pg_lo_export' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'resource',
        'objoid=' => 'int|string',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'oid=' => 'int|string',
        'filename=' => 'string',
      ],
    ],
    'pg_lo_import' => [
      'old' => [
        0 => 'false|int|string',
        'connection=' => 'resource',
        'filename=' => 'string',
        'large_object_oid=' => 'int|string',
      ],
      'new' => [
        0 => 'false|int|string',
        'connection' => 'resource',
        'filename=' => 'string',
        'oid=' => 'int|string',
      ],
    ],
    'pg_lo_open' => [
      'old' => [
        0 => 'false|resource',
        'connection=' => 'resource',
        'large_object_oid=' => 'int|string',
        'mode=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'oid=' => 'int|string',
        'mode=' => 'string',
      ],
    ],
    'pg_lo_read' => [
      'old' => [
        0 => 'false|string',
        'large_object' => 'resource',
        'len=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'lob' => 'resource',
        'length=' => 'int',
      ],
    ],
    'pg_lo_read_all' => [
      'old' => [
        0 => 'int',
        'large_object' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'lob' => 'resource',
      ],
    ],
    'pg_lo_seek' => [
      'old' => [
        0 => 'bool',
        'large_object' => 'resource',
        'offset' => 'int',
        'whence=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'resource',
        'offset' => 'int',
        'whence=' => 'int',
      ],
    ],
    'pg_lo_tell' => [
      'old' => [
        0 => 'int',
        'large_object' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'lob' => 'resource',
      ],
    ],
    'pg_lo_truncate' => [
      'old' => [
        0 => 'bool',
        'large_object' => 'resource',
        'size=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'lob' => 'resource',
        'size' => 'int',
      ],
    ],
    'pg_lo_unlink' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'resource',
        'large_object_oid=' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'connection' => 'resource',
        'oid=' => 'int|string',
      ],
    ],
    'pg_lo_write' => [
      'old' => [
        0 => 'false|int',
        'large_object' => 'resource',
        'buf' => 'string',
        'len=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'lob' => 'resource',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'pg_meta_data' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'db' => 'resource',
        'table' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'connection' => 'resource',
        'table_name' => 'string',
        'extended=' => 'bool',
      ],
    ],
    'pg_options' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_parameter_status' => [
      'old' => [
        0 => 'false|string',
        'connection' => 'resource',
        'param_name=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'connection' => 'resource',
        'name=' => 'string',
      ],
    ],
    'pg_pconnect' => [
      'old' => [
        0 => 'false|resource',
        'connection_string' => 'string',
        'host=' => 'int',
        'port=' => 'mixed',
        'options=' => 'mixed',
        'tty=' => 'mixed',
        'database=' => 'mixed',
      ],
      'new' => [
        0 => 'false|resource',
        'connection_string' => 'string',
        'flags=' => 'int',
      ],
    ],
    'pg_ping' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_port' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_prepare' => [
      'old' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'stmtname' => 'string',
        'query' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'connection' => 'resource',
        'statement_name' => 'string',
        'query' => 'string',
      ],
    ],
    'pg_result_error_field' => [
      'old' => [
        0 => 'false|null|string',
        'result' => 'resource',
        'fieldcode' => 'int',
      ],
      'new' => [
        0 => 'false|null|string',
        'result' => 'resource',
        'field_code' => 'int',
      ],
    ],
    'pg_result_seek' => [
      'old' => [
        0 => 'bool',
        'result' => 'resource',
        'offset' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'result' => 'resource',
        'row' => 'int',
      ],
    ],
    'pg_result_status' => [
      'old' => [
        0 => 'int|string',
        'result' => 'resource',
        'result_type=' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'result' => 'resource',
        'mode=' => 'int',
      ],
    ],
    'pg_select' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|string',
        'db' => 'resource',
        'table' => 'string',
        'ids' => 'array<array-key, mixed>',
        'options=' => 'int',
        'result_type=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|string',
        'connection' => 'resource',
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
        'stmtname' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool|int',
        'connection' => 'resource',
        'statement_name' => 'string',
        'params' => 'array<array-key, mixed>',
      ],
    ],
    'pg_send_prepare' => [
      'old' => [
        0 => 'bool|int',
        'connection' => 'resource',
        'stmtname' => 'string',
        'query' => 'string',
      ],
      'new' => [
        0 => 'bool|int',
        'connection' => 'resource',
        'statement_name' => 'string',
        'query' => 'string',
      ],
    ],
    'pg_set_client_encoding' => [
      'old' => [
        0 => 'int',
        'connection=' => 'resource',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'connection' => 'resource',
        'encoding=' => 'string',
      ],
    ],
    'pg_set_error_verbosity' => [
      'old' => [
        0 => 'false|int',
        'connection=' => 'resource',
        'verbosity=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'connection' => 'resource',
        'verbosity=' => 'int',
      ],
    ],
    'pg_trace' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'mode=' => 'string',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'mode=' => 'string',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_tty' => [
      'old' => [
        0 => 'string',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'string',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_unescape_bytea' => [
      'old' => [
        0 => 'string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'pg_untrace' => [
      'old' => [
        0 => 'bool',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'connection=' => 'null|resource',
      ],
    ],
    'pg_update' => [
      'old' => [
        0 => 'bool|string',
        'db' => 'resource',
        'table' => 'string',
        'fields' => 'array<array-key, mixed>',
        'ids' => 'array<array-key, mixed>',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'bool|string',
        'connection' => 'resource',
        'table_name' => 'string',
        'values' => 'array<array-key, mixed>',
        'conditions' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'pg_version' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'connection=' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'connection=' => 'null|resource',
      ],
    ],
    'phar::addemptydir' => [
      'old' => [
        0 => 'void',
        'dirname=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'directory' => 'string',
      ],
    ],
    'phar::addfile' => [
      'old' => [
        0 => 'void',
        'filename' => 'string',
        'localname=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'filename' => 'string',
        'localName=' => 'null|string',
      ],
    ],
    'phar::addfromstring' => [
      'old' => [
        0 => 'void',
        'localname' => 'string',
        'contents=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'localName' => 'string',
        'contents' => 'string',
      ],
    ],
    'phar::buildfromdirectory' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'base_dir' => 'string',
        'regex=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'directory' => 'string',
        'pattern=' => 'string',
      ],
    ],
    'phar::buildfromiterator' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'iterator' => 'Traversable',
        'base_directory=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'iterator' => 'Traversable',
        'baseDirectory=' => 'null|string',
      ],
    ],
    'phar::cancompress' => [
      'old' => [
        0 => 'bool',
        'method=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'compression=' => 'int',
      ],
    ],
    'phar::compress' => [
      'old' => [
        0 => 'Phar|null',
        'compression_type' => 'int',
        'file_ext=' => 'string',
      ],
      'new' => [
        0 => 'Phar|null',
        'compression' => 'int',
        'extension=' => 'null|string',
      ],
    ],
    'phar::compressfiles' => [
      'old' => [
        0 => 'void',
        'compression_type' => 'int',
      ],
      'new' => [
        0 => 'void',
        'compression' => 'int',
      ],
    ],
    'phar::converttodata' => [
      'old' => [
        0 => 'PharData|null',
        'format=' => 'int',
        'compression_type=' => 'int',
        'file_ext=' => 'string',
      ],
      'new' => [
        0 => 'PharData|null',
        'format=' => 'int|null',
        'compression=' => 'int|null',
        'extension=' => 'null|string',
      ],
    ],
    'phar::converttoexecutable' => [
      'old' => [
        0 => 'Phar|null',
        'format=' => 'int',
        'compression_type=' => 'int',
        'file_ext=' => 'string',
      ],
      'new' => [
        0 => 'Phar|null',
        'format=' => 'int|null',
        'compression=' => 'int|null',
        'extension=' => 'null|string',
      ],
    ],
    'phar::copy' => [
      'old' => [
        0 => 'bool',
        'newfile' => 'string',
        'oldfile' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'phar::count' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'mode=' => 'int',
      ],
    ],
    'phar::createdefaultstub' => [
      'old' => [
        0 => 'string',
        'index=' => 'string',
        'webindex=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'index=' => 'null|string',
        'webIndex=' => 'null|string',
      ],
    ],
    'phar::decompress' => [
      'old' => [
        0 => 'Phar|null',
        'file_ext=' => 'string',
      ],
      'new' => [
        0 => 'Phar|null',
        'extension=' => 'null|string',
      ],
    ],
    'phar::delete' => [
      'old' => [
        0 => 'bool',
        'entry' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'localName' => 'string',
      ],
    ],
    'phar::extractto' => [
      'old' => [
        0 => 'bool',
        'pathto' => 'string',
        'files=' => 'array<array-key, mixed>|null|string',
        'overwrite=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'directory' => 'string',
        'files=' => 'array<array-key, mixed>|null|string',
        'overwrite=' => 'bool',
      ],
    ],
    'phar::isfileformat' => [
      'old' => [
        0 => 'bool',
        'fileformat' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'format' => 'int',
      ],
    ],
    'phar::mount' => [
      'old' => [
        0 => 'void',
        'inphar' => 'string',
        'externalfile' => 'string',
      ],
      'new' => [
        0 => 'void',
        'pharPath' => 'string',
        'externalPath' => 'string',
      ],
    ],
    'phar::mungserver' => [
      'old' => [
        0 => 'void',
        'munglist' => 'list<string>',
      ],
      'new' => [
        0 => 'void',
        'variables' => 'list<string>',
      ],
    ],
    'phar::offsetexists' => [
      'old' => [
        0 => 'bool',
        'entry' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'localName' => 'string',
      ],
    ],
    'phar::offsetget' => [
      'old' => [
        0 => 'PharFileInfo',
        'entry' => 'string',
      ],
      'new' => [
        0 => 'PharFileInfo',
        'localName' => 'string',
      ],
    ],
    'phar::offsetset' => [
      'old' => [
        0 => 'void',
        'entry' => 'string',
        'value' => 'resource|string',
      ],
      'new' => [
        0 => 'void',
        'localName' => 'string',
        'value' => 'resource|string',
      ],
    ],
    'phar::offsetunset' => [
      'old' => [
        0 => 'void',
        'entry' => 'string',
      ],
      'new' => [
        0 => 'void',
        'localName' => 'string',
      ],
    ],
    'phar::running' => [
      'old' => [
        0 => 'string',
        'retphar=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'returnPhar=' => 'bool',
      ],
    ],
    'phar::setdefaultstub' => [
      'old' => [
        0 => 'bool',
        'index=' => 'null|string',
        'webindex=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'index=' => 'null|string',
        'webIndex=' => 'null|string',
      ],
    ],
    'phar::setsignaturealgorithm' => [
      'old' => [
        0 => 'void',
        'algorithm' => 'int',
        'privatekey=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'algo' => 'int',
        'privateKey=' => 'null|string',
      ],
    ],
    'phar::setstub' => [
      'old' => [
        0 => 'bool',
        'newstub' => 'string',
        'maxlen=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'stub' => 'string',
        'length=' => 'int',
      ],
    ],
    'phar::unlinkarchive' => [
      'old' => [
        0 => 'bool',
        'archive' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
      ],
    ],
    'phar::webphar' => [
      'old' => [
        0 => 'void',
        'alias=' => 'null|string',
        'index=' => 'null|string',
        'f404=' => 'string',
        'mimetypes=' => 'array<array-key, mixed>',
        'rewrites=' => 'callable[impure]',
      ],
      'new' => [
        0 => 'void',
        'alias=' => 'null|string',
        'index=' => 'null|string',
        'fileNotFoundScript=' => 'null|string',
        'mimeTypes=' => 'array<array-key, mixed>',
        'rewrite=' => 'callable[impure]|null',
      ],
    ],
    'phardata::__construct' => [
      'old' => [
        0 => 'void',
        'filename' => 'string',
        'flags=' => 'int',
        'alias=' => 'null|string',
        'fileformat=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'filename' => 'string',
        'flags=' => 'int',
        'alias=' => 'null|string',
        'format=' => 'int',
      ],
    ],
    'phardata::addemptydir' => [
      'old' => [
        0 => 'void',
        'dirname=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'directory' => 'string',
      ],
    ],
    'phardata::addfile' => [
      'old' => [
        0 => 'void',
        'filename' => 'string',
        'localname=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'filename' => 'string',
        'localName=' => 'null|string',
      ],
    ],
    'phardata::addfromstring' => [
      'old' => [
        0 => 'void',
        'localname' => 'string',
        'contents=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'localName' => 'string',
        'contents' => 'string',
      ],
    ],
    'phardata::buildfromdirectory' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'base_dir' => 'string',
        'regex=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'directory' => 'string',
        'pattern=' => 'string',
      ],
    ],
    'phardata::buildfromiterator' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'iterator' => 'Traversable',
        'base_directory=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'iterator' => 'Traversable',
        'baseDirectory=' => 'null|string',
      ],
    ],
    'phardata::compress' => [
      'old' => [
        0 => 'PharData|null',
        'compression_type' => 'int',
        'file_ext=' => 'string',
      ],
      'new' => [
        0 => 'PharData|null',
        'compression' => 'int',
        'extension=' => 'null|string',
      ],
    ],
    'phardata::compressfiles' => [
      'old' => [
        0 => 'void',
        'compression_type' => 'int',
      ],
      'new' => [
        0 => 'void',
        'compression' => 'int',
      ],
    ],
    'phardata::converttodata' => [
      'old' => [
        0 => 'PharData|null',
        'format=' => 'int',
        'compression_type=' => 'int',
        'file_ext=' => 'string',
      ],
      'new' => [
        0 => 'PharData|null',
        'format=' => 'int|null',
        'compression=' => 'int|null',
        'extension=' => 'null|string',
      ],
    ],
    'phardata::converttoexecutable' => [
      'old' => [
        0 => 'Phar|null',
        'format=' => 'int',
        'compression_type=' => 'int',
        'file_ext=' => 'string',
      ],
      'new' => [
        0 => 'Phar|null',
        'format=' => 'int|null',
        'compression=' => 'int|null',
        'extension=' => 'null|string',
      ],
    ],
    'phardata::copy' => [
      'old' => [
        0 => 'bool',
        'newfile' => 'string',
        'oldfile' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'from' => 'string',
        'to' => 'string',
      ],
    ],
    'phardata::decompress' => [
      'old' => [
        0 => 'PharData|null',
        'file_ext=' => 'string',
      ],
      'new' => [
        0 => 'PharData|null',
        'extension=' => 'null|string',
      ],
    ],
    'phardata::delete' => [
      'old' => [
        0 => 'bool',
        'entry' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'localName' => 'string',
      ],
    ],
    'phardata::extractto' => [
      'old' => [
        0 => 'bool',
        'pathto' => 'string',
        'files=' => 'array<array-key, mixed>|null|string',
        'overwrite=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'directory' => 'string',
        'files=' => 'array<array-key, mixed>|null|string',
        'overwrite=' => 'bool',
      ],
    ],
    'phardata::offsetexists' => [
      'old' => [
        0 => 'bool',
        'entry' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'localName' => 'string',
      ],
    ],
    'phardata::offsetget' => [
      'old' => [
        0 => 'PharFileInfo',
        'entry' => 'string',
      ],
      'new' => [
        0 => 'PharFileInfo',
        'localName' => 'string',
      ],
    ],
    'phardata::offsetset' => [
      'old' => [
        0 => 'void',
        'entry' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'void',
        'localName' => 'string',
        'value' => 'string',
      ],
    ],
    'phardata::offsetunset' => [
      'old' => [
        0 => 'void',
        'entry' => 'string',
      ],
      'new' => [
        0 => 'void',
        'localName' => 'string',
      ],
    ],
    'phardata::setdefaultstub' => [
      'old' => [
        0 => 'bool',
        'index=' => 'null|string',
        'webindex=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'index=' => 'null|string',
        'webIndex=' => 'null|string',
      ],
    ],
    'phardata::setsignaturealgorithm' => [
      'old' => [
        0 => 'void',
        'algorithm' => 'int',
        'privatekey=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'algo' => 'int',
        'privateKey=' => 'null|string',
      ],
    ],
    'phardata::setstub' => [
      'old' => [
        0 => 'bool',
        'newstub' => 'string',
        'maxlen=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'stub' => 'string',
        'length=' => 'int',
      ],
    ],
    'pharfileinfo::compress' => [
      'old' => [
        0 => 'bool',
        'compression_type' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'compression' => 'int',
      ],
    ],
    'pharfileinfo::iscompressed' => [
      'old' => [
        0 => 'bool',
        'compression_type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'compression=' => 'int|null',
      ],
    ],
    'php_strip_whitespace' => [
      'old' => [
        0 => 'string',
        'file_name' => 'string',
      ],
      'new' => [
        0 => 'string',
        'filename' => 'string',
      ],
    ],
    'phpcredits' => [
      'old' => [
        0 => 'true',
        'flag=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'flags=' => 'int',
      ],
    ],
    'phpinfo' => [
      'old' => [
        0 => 'true',
        'what=' => 'int',
      ],
      'new' => [
        0 => 'true',
        'flags=' => 'int',
      ],
    ],
    'phpversion' => [
      'old' => [
        0 => 'false|string',
        'extension=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'extension=' => 'null|string',
      ],
    ],
    'pos' => [
      'old' => [
        0 => 'mixed',
        'arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'posix_access' => [
      'old' => [
        0 => 'bool',
        'file' => 'string',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'flags=' => 'int',
      ],
    ],
    'posix_getgrgid' => [
      'old' => [
        0 => 'array{gid: int, members: list<string>, name: string, passwd: string}|false',
        'gid' => 'int',
      ],
      'new' => [
        0 => 'array{gid: int, members: list<string>, name: string, passwd: string}|false',
        'group_id' => 'int',
      ],
    ],
    'posix_getpgid' => [
      'old' => [
        0 => 'false|int',
        'pid' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'process_id' => 'int',
      ],
    ],
    'posix_getpwuid' => [
      'old' => [
        0 => 'array{dir: string, gecos: string, gid: int, name: string, passwd: string, shell: string, uid: int}|false',
        'uid' => 'int',
      ],
      'new' => [
        0 => 'array{dir: string, gecos: string, gid: int, name: string, passwd: string, shell: string, uid: int}|false',
        'user_id' => 'int',
      ],
    ],
    'posix_getsid' => [
      'old' => [
        0 => 'false|int',
        'pid' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'process_id' => 'int',
      ],
    ],
    'posix_initgroups' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'base_group_id' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'username' => 'string',
        'group_id' => 'int',
      ],
    ],
    'posix_isatty' => [
      'old' => [
        0 => 'bool',
        'fd' => 'int|resource',
      ],
      'new' => [
        0 => 'bool',
        'file_descriptor' => 'int|resource',
      ],
    ],
    'posix_kill' => [
      'old' => [
        0 => 'bool',
        'pid' => 'int',
        'sig' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'process_id' => 'int',
        'signal' => 'int',
      ],
    ],
    'posix_mkfifo' => [
      'old' => [
        0 => 'bool',
        'pathname' => 'string',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'permissions' => 'int',
      ],
    ],
    'posix_mknod' => [
      'old' => [
        0 => 'bool',
        'pathname' => 'string',
        'mode' => 'int',
        'major=' => 'int',
        'minor=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'flags' => 'int',
        'major=' => 'int',
        'minor=' => 'int',
      ],
    ],
    'posix_setegid' => [
      'old' => [
        0 => 'bool',
        'gid' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'group_id' => 'int',
      ],
    ],
    'posix_seteuid' => [
      'old' => [
        0 => 'bool',
        'uid' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'user_id' => 'int',
      ],
    ],
    'posix_setgid' => [
      'old' => [
        0 => 'bool',
        'gid' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'group_id' => 'int',
      ],
    ],
    'posix_setpgid' => [
      'old' => [
        0 => 'bool',
        'pid' => 'int',
        'pgid' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'process_id' => 'int',
        'process_group_id' => 'int',
      ],
    ],
    'posix_setrlimit' => [
      'old' => [
        0 => 'bool',
        'resource' => 'int',
        'softlimit' => 'int',
        'hardlimit' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'resource' => 'int',
        'soft_limit' => 'int',
        'hard_limit' => 'int',
      ],
    ],
    'posix_setuid' => [
      'old' => [
        0 => 'bool',
        'uid' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'user_id' => 'int',
      ],
    ],
    'posix_strerror' => [
      'old' => [
        0 => 'string',
        'errno' => 'int',
      ],
      'new' => [
        0 => 'string',
        'error_code' => 'int',
      ],
    ],
    'posix_ttyname' => [
      'old' => [
        0 => 'false|string',
        'fd' => 'int|resource',
      ],
      'new' => [
        0 => 'false|string',
        'file_descriptor' => 'int|resource',
      ],
    ],
    'pow' => [
      'old' => [
        0 => 'float|int',
        'base' => 'float|int',
        'exponent' => 'float|int',
      ],
      'new' => [
        0 => 'float|int',
        'num' => 'float|int',
        'exponent' => 'float|int',
      ],
    ],
    'preg_filter' => [
      'old' => [
        0 => 'array<array-key, string>|null|string',
        'regex' => 'array<array-key, string>|string',
        'replace' => 'array<array-key, string>|string',
        'subject' => 'array<array-key, string>|string',
        'limit=' => 'int',
        '&w count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, string>|null|string',
        'pattern' => 'array<array-key, string>|string',
        'replacement' => 'array<array-key, string>|string',
        'subject' => 'array<array-key, string>|string',
        'limit=' => 'int',
        '&w count=' => 'int',
      ],
    ],
    'preg_grep' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'regex' => 'string',
        'input' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'pattern' => 'string',
        'array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'preg_match' => [
      'old' => [
        0 => '0|1|false',
        'pattern' => 'string',
        'subject' => 'string',
        '&w subpatterns=' => 'array<array-key, string>',
        'flags=' => '0',
        'offset=' => 'int',
      ],
      'new' => [
        0 => '0|1|false',
        'pattern' => 'string',
        'subject' => 'string',
        '&w matches=' => 'array<array-key, string>',
        'flags=' => '0',
        'offset=' => 'int',
      ],
    ],
    'preg_match_all' => [
      'old' => [
        0 => 'false|int<0, max>',
        'pattern' => 'string',
        'subject' => 'string',
        '&w subpatterns=' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int<0, max>',
        'pattern' => 'string',
        'subject' => 'string',
        '&w matches=' => 'array<array-key, mixed>',
        'flags=' => 'int',
        'offset=' => 'int',
      ],
    ],
    'preg_quote' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'delim_char=' => 'null|string',
      ],
      'new' => [
        0 => 'string',
        'str' => 'string',
        'delimiter=' => 'null|string',
      ],
    ],
    'preg_replace' => [
      'old' => [
        0 => 'array<array-key, string>|null|string',
        'regex' => 'array<array-key, mixed>|string',
        'replace' => 'array<array-key, mixed>|string',
        'subject' => 'array<array-key, mixed>|string',
        'limit=' => 'int',
        '&w count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, string>|null|string',
        'pattern' => 'array<array-key, mixed>|string',
        'replacement' => 'array<array-key, mixed>|string',
        'subject' => 'array<array-key, mixed>|string',
        'limit=' => 'int',
        '&w count=' => 'int',
      ],
    ],
    'preg_replace_callback' => [
      'old' => [
        0 => 'null|string',
        'regex' => 'array<array-key, mixed>|string',
        'callback' => 'callable[impure](array<array-key, string>):string',
        'subject' => 'string',
        'limit=' => 'int',
        '&w count=' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'pattern' => 'array<array-key, mixed>|string',
        'callback' => 'callable[impure](array<array-key, string>):string',
        'subject' => 'string',
        'limit=' => 'int',
        '&w count=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'preg_split' => [
      'old' => [
        0 => 'false|list<string>',
        'pattern' => 'string',
        'subject' => 'string',
        'limit=' => 'int',
        'flags=' => 'null',
      ],
      'new' => [
        0 => 'false|list<string>',
        'pattern' => 'string',
        'subject' => 'string',
        'limit=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'prev' => [
      'old' => [
        0 => 'mixed',
        '&r arg' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'mixed',
        '&r array' => 'array<array-key, mixed>|object',
      ],
    ],
    'print_r' => [
      'old' => [
        0 => 'string',
        'var' => 'mixed',
        'return=' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'value' => 'mixed',
        'return=' => 'bool',
      ],
    ],
    'printf' => [
      'old' => [
        0 => 'int<0, max>',
        'format' => 'string',
        '...args=' => 'float|int|string',
      ],
      'new' => [
        0 => 'int<0, max>',
        'format' => 'string',
        '...values=' => 'float|int|string',
      ],
    ],
    'proc_get_status' => [
      'old' => [
        0 => 'array{command: string, exitcode: int, pid: int, running: bool, signaled: bool, stopped: bool, stopsig: int, termsig: int}|false',
        'process' => 'resource',
      ],
      'new' => [
        0 => 'array{command: string, exitcode: int, pid: int, running: bool, signaled: bool, stopped: bool, stopsig: int, termsig: int}',
        'process' => 'resource',
      ],
    ],
    'proc_open' => [
      'old' => [
        0 => 'false|resource',
        'command' => 'array<array-key, mixed>|string',
        'descriptorspec' => 'array<array-key, mixed>',
        '&w pipes' => 'array<array-key, resource>',
        'cwd=' => 'null|string',
        'env=' => 'array<array-key, mixed>|null',
        'other_options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'false|resource',
        'command' => 'array<array-key, mixed>|string',
        'descriptor_spec' => 'array<array-key, mixed>',
        '&w pipes' => 'array<array-key, resource>',
        'cwd=' => 'null|string',
        'env_vars=' => 'array<array-key, mixed>|null',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'property_exists' => [
      'old' => [
        0 => 'bool',
        'object_or_class' => 'object|string',
        'property_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'object_or_class' => 'object|string',
        'property' => 'string',
      ],
    ],
    'pspell_add_to_personal' => [
      'old' => [
        0 => 'bool',
        'pspell' => 'int',
        'word' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'int',
        'word' => 'string',
      ],
    ],
    'pspell_add_to_session' => [
      'old' => [
        0 => 'bool',
        'pspell' => 'int',
        'word' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'int',
        'word' => 'string',
      ],
    ],
    'pspell_check' => [
      'old' => [
        0 => 'bool',
        'pspell' => 'int',
        'word' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'int',
        'word' => 'string',
      ],
    ],
    'pspell_clear_session' => [
      'old' => [
        0 => 'bool',
        'pspell' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'int',
      ],
    ],
    'pspell_config_data_dir' => [
      'old' => [
        0 => 'bool',
        'conf' => 'int',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'int',
        'directory' => 'string',
      ],
    ],
    'pspell_config_dict_dir' => [
      'old' => [
        0 => 'bool',
        'conf' => 'int',
        'directory' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'int',
        'directory' => 'string',
      ],
    ],
    'pspell_config_ignore' => [
      'old' => [
        0 => 'bool',
        'conf' => 'int',
        'ignore' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'int',
        'min_length' => 'int',
      ],
    ],
    'pspell_config_mode' => [
      'old' => [
        0 => 'bool',
        'conf' => 'int',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'int',
        'mode' => 'int',
      ],
    ],
    'pspell_config_personal' => [
      'old' => [
        0 => 'bool',
        'conf' => 'int',
        'personal' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'int',
        'filename' => 'string',
      ],
    ],
    'pspell_config_repl' => [
      'old' => [
        0 => 'bool',
        'conf' => 'int',
        'repl' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'int',
        'filename' => 'string',
      ],
    ],
    'pspell_config_runtogether' => [
      'old' => [
        0 => 'bool',
        'conf' => 'int',
        'runtogether' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'int',
        'allow' => 'bool',
      ],
    ],
    'pspell_config_save_repl' => [
      'old' => [
        0 => 'bool',
        'conf' => 'int',
        'save' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'config' => 'int',
        'save' => 'bool',
      ],
    ],
    'pspell_new_personal' => [
      'old' => [
        0 => 'false|int',
        'personal' => 'string',
        'language' => 'string',
        'spelling=' => 'string',
        'jargon=' => 'string',
        'encoding=' => 'string',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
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
        'pspell' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'int',
      ],
    ],
    'pspell_store_replacement' => [
      'old' => [
        0 => 'bool',
        'pspell' => 'int',
        'misspell' => 'string',
        'correct' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dictionary' => 'int',
        'misspelled' => 'string',
        'correct' => 'string',
      ],
    ],
    'pspell_suggest' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'pspell' => 'int',
        'word' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'dictionary' => 'int',
        'word' => 'string',
      ],
    ],
    'putenv' => [
      'old' => [
        0 => 'bool',
        'setting' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'assignment' => 'string',
      ],
    ],
    'quoted_printable_decode' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'quoted_printable_encode' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'quotemeta' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'rad2deg' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'range' => [
      'old' => [
        0 => 'non-empty-array<array-key, mixed>',
        'low' => 'float|int|string',
        'high' => 'float|int|string',
        'step=' => 'float|int<1, max>',
      ],
      'new' => [
        0 => 'non-empty-array<array-key, mixed>',
        'start' => 'float|int|string',
        'end' => 'float|int|string',
        'step=' => 'float|int<1, max>',
      ],
    ],
    'rawurldecode' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'rawurlencode' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'readfile' => [
      'old' => [
        0 => 'false|int',
        'filename' => 'string',
        'flags=' => 'bool',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'false|int',
        'filename' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'readline_completion_function' => [
      'old' => [
        0 => 'bool',
        'funcname' => 'callable[impure](string):array<array-key, string>',
      ],
      'new' => [
        0 => 'bool',
        'callback' => 'callable[impure](string):array<array-key, string>',
      ],
    ],
    'readline_info' => [
      'old' => [
        0 => 'mixed',
        'varname=' => 'string',
        'newvalue=' => 'bool|int|string',
      ],
      'new' => [
        0 => 'mixed',
        'var_name=' => 'null|string',
        'value=' => 'bool|int|null|string',
      ],
    ],
    'readline_read_history' => [
      'old' => [
        0 => 'bool',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filename=' => 'null|string',
      ],
    ],
    'readline_write_history' => [
      'old' => [
        0 => 'bool',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filename=' => 'null|string',
      ],
    ],
    'readlink' => [
      'old' => [
        0 => 'false|non-falsy-string',
        'filename' => 'string',
      ],
      'new' => [
        0 => 'false|non-falsy-string',
        'path' => 'string',
      ],
    ],
    'recursivearrayiterator::asort' => [
      'old' => [
        0 => 'true',
      ],
      'new' => [
        0 => 'true',
        'flags=' => 'int',
      ],
    ],
    'recursivearrayiterator::ksort' => [
      'old' => [
        0 => 'true',
      ],
      'new' => [
        0 => 'true',
        'flags=' => 'int',
      ],
    ],
    'recursivearrayiterator::offsetexists' => [
      'old' => [
        0 => 'bool',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'int|string',
      ],
    ],
    'recursivearrayiterator::offsetget' => [
      'old' => [
        0 => 'mixed',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'mixed',
        'key' => 'int|string',
      ],
    ],
    'recursivearrayiterator::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|null|string',
        'newval' => 'string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'int|null|string',
        'value' => 'string',
      ],
    ],
    'recursivearrayiterator::offsetunset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'int|string',
      ],
    ],
    'recursivearrayiterator::seek' => [
      'old' => [
        0 => 'void',
        'position' => 'int',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'int',
      ],
    ],
    'recursivearrayiterator::uasort' => [
      'old' => [
        0 => 'true',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'recursivearrayiterator::uksort' => [
      'old' => [
        0 => 'true',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'recursivearrayiterator::unserialize' => [
      'old' => [
        0 => 'void',
        'serialized' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'recursivecachingiterator::offsetexists' => [
      'old' => [
        0 => 'bool',
        'index' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
      ],
    ],
    'recursivecachingiterator::offsetget' => [
      'old' => [
        0 => 'string',
        'index' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key' => 'string',
      ],
    ],
    'recursivecachingiterator::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'string',
        'newval' => 'string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'string',
        'value' => 'string',
      ],
    ],
    'recursivecachingiterator::offsetunset' => [
      'old' => [
        0 => 'void',
        'index' => 'string',
      ],
      'new' => [
        0 => 'void',
        'key' => 'string',
      ],
    ],
    'recursivedirectoryiterator::__construct' => [
      'old' => [
        0 => 'void',
        'path' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'directory' => 'string',
        'flags=' => 'int',
      ],
    ],
    'recursivedirectoryiterator::getfileinfo' => [
      'old' => [
        0 => 'SplFileInfo',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo',
        'class=' => 'class-string|null',
      ],
    ],
    'recursivedirectoryiterator::getpathinfo' => [
      'old' => [
        0 => 'SplFileInfo|null',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo|null',
        'class=' => 'class-string|null',
      ],
    ],
    'recursivedirectoryiterator::haschildren' => [
      'old' => [
        0 => 'bool',
        'allow_links=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'allowLinks=' => 'bool',
      ],
    ],
    'recursivedirectoryiterator::openfile' => [
      'old' => [
        0 => 'SplFileObject',
        'open_mode=' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'SplFileObject',
        'mode=' => 'string',
        'useIncludePath=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'recursivedirectoryiterator::seek' => [
      'old' => [
        0 => 'void',
        'position' => 'int',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'int',
      ],
    ],
    'recursivedirectoryiterator::setfileclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'recursivedirectoryiterator::setflags' => [
      'old' => [
        0 => 'void',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'flags' => 'int',
      ],
    ],
    'recursivedirectoryiterator::setinfoclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'recursiveiteratoriterator::getsubiterator' => [
      'old' => [
        0 => 'RecursiveIterator|null',
        'level=' => 'int',
      ],
      'new' => [
        0 => 'RecursiveIterator|null',
        'level=' => 'int|null',
      ],
    ],
    'recursiveiteratoriterator::setmaxdepth' => [
      'old' => [
        0 => 'void',
        'max_depth=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'maxDepth=' => 'int',
      ],
    ],
    'recursiveregexiterator::__construct' => [
      'old' => [
        0 => 'void',
        'iterator' => 'RecursiveIterator',
        'regex' => 'string',
        'mode=' => 'int',
        'flags=' => 'int',
        'preg_flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'iterator' => 'RecursiveIterator',
        'pattern' => 'string',
        'mode=' => 'int',
        'flags=' => 'int',
        'pregFlags=' => 'int',
      ],
    ],
    'recursiveregexiterator::setpregflags' => [
      'old' => [
        0 => 'void',
        'preg_flags' => 'int',
      ],
      'new' => [
        0 => 'void',
        'pregFlags' => 'int',
      ],
    ],
    'recursivetreeiterator::__construct' => [
      'old' => [
        0 => 'void',
        'iterator' => 'IteratorAggregate|RecursiveIterator',
        'flags=' => 'int',
        'caching_it_flags=' => 'int',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'iterator' => 'IteratorAggregate|RecursiveIterator',
        'flags=' => 'int',
        'cachingIteratorFlags=' => 'int',
        'mode=' => 'int',
      ],
    ],
    'recursivetreeiterator::getsubiterator' => [
      'old' => [
        0 => 'RecursiveIterator|null',
        'level=' => 'int',
      ],
      'new' => [
        0 => 'RecursiveIterator|null',
        'level=' => 'int|null',
      ],
    ],
    'recursivetreeiterator::setmaxdepth' => [
      'old' => [
        0 => 'void',
        'max_depth=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'maxDepth=' => 'int',
      ],
    ],
    'redis::_prefix' => [
      'old' => [
        0 => 'string',
        'key' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'key' => 'string',
      ],
    ],
    'redis::bitcount' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'start=' => 'mixed',
        'end=' => 'mixed',
        'bybit=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'start=' => 'int',
        'end=' => 'int',
        'bybit=' => 'bool',
      ],
    ],
    'redis::bitpos' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'bit' => 'int',
        'start=' => 'int',
        'end=' => 'int',
        'bybit=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'bit' => 'bool',
        'start=' => 'int',
        'end=' => 'int',
        'bybit=' => 'bool',
      ],
    ],
    'redis::blpop' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key_or_keys' => 'array<array-key, string>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'key_or_keys' => 'array<array-key, string>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
    ],
    'redis::brpop' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key_or_keys' => 'array<array-key, string>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'key_or_keys' => 'array<array-key, string>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
    ],
    'redis::config' => [
      'old' => [
        0 => 'string',
        'operation' => 'string',
        'key_or_settings=' => 'string',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'operation' => 'string',
        'key_or_settings=' => 'null|string',
        'value=' => 'null|string',
      ],
    ],
    'redis::connect' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'null',
        'retry_interval=' => 'int|null',
        'read_timeout=' => 'float',
        'context=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'null',
        'retry_interval=' => 'int',
        'read_timeout=' => 'float',
        'context=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::decr' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'int',
      ],
    ],
    'redis::expire' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'null|string',
      ],
    ],
    'redis::expireat' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'null|string',
      ],
    ],
    'redis::flushall' => [
      'old' => [
        0 => 'bool',
        'sync=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'sync=' => 'bool|null',
      ],
    ],
    'redis::flushdb' => [
      'old' => [
        0 => 'bool',
        'sync=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'sync=' => 'bool|null',
      ],
    ],
    'redis::geodist' => [
      'old' => [
        0 => 'float',
        'key' => 'string',
        'src' => 'string',
        'dst' => 'string',
        'unit=' => 'string',
      ],
      'new' => [
        0 => 'float',
        'key' => 'string',
        'src' => 'string',
        'dst' => 'string',
        'unit=' => 'null|string',
      ],
    ],
    'redis::georadius' => [
      'old' => [
        0 => 'array<int, mixed>|int',
        'key' => 'string',
        'lng' => 'float',
        'lat' => 'float',
        'radius' => 'float',
        'unit' => 'float',
        'options=' => 'array<string, mixed>',
      ],
      'new' => [
        0 => 'array<int, mixed>|int',
        'key' => 'string',
        'lng' => 'float',
        'lat' => 'float',
        'radius' => 'float',
        'unit' => 'string',
        'options=' => 'array<string, mixed>',
      ],
    ],
    'redis::getdbnum' => [
      'old' => [
        0 => 'false|int',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'redis::gethost' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'redis::getpersistentid' => [
      'old' => [
        0 => 'false|null|string',
      ],
      'new' => [
        0 => 'null|string',
      ],
    ],
    'redis::getport' => [
      'old' => [
        0 => 'false|int',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'redis::getrange' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
      ],
    ],
    'redis::getreadtimeout' => [
      'old' => [
        0 => 'false|float',
      ],
      'new' => [
        0 => 'float',
      ],
    ],
    'redis::hscan' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        '&iterator' => 'int|null',
        'pattern=' => 'null|string',
        'count=' => 'int',
      ],
    ],
    'redis::incr' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'int',
      ],
    ],
    'redis::linsert' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'pos' => 'int',
        'pivot' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'pos' => 'string',
        'pivot' => 'string',
        'value' => 'string',
      ],
    ],
    'redis::lpop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::ltrim' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
      ],
    ],
    'redis::object' => [
      'old' => [
        0 => 'false|long|string',
        'subcommand' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|int|string',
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
        'persistent_id=' => 'null',
        'retry_interval=' => 'int|null',
        'read_timeout=' => 'float',
        'context=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'null',
        'retry_interval=' => 'int',
        'read_timeout=' => 'float',
        'context=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::pconnect' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'string',
        'retry_interval=' => 'int|null',
        'read_timeout=' => 'mixed',
        'context=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'null|string',
        'retry_interval=' => 'int',
        'read_timeout=' => 'float',
        'context=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::pexpire' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'null|string',
      ],
    ],
    'redis::pexpireat' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'null|string',
      ],
    ],
    'redis::pfadd' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'elements' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'elements' => 'array<array-key, mixed>',
      ],
    ],
    'redis::ping' => [
      'old' => [
        0 => 'string',
        'message=' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'message=' => 'null|string',
      ],
    ],
    'redis::popen' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'string',
        'retry_interval=' => 'int|null',
        'read_timeout=' => 'mixed',
        'context=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'persistent_id=' => 'null|string',
        'retry_interval=' => 'int',
        'read_timeout=' => 'float',
        'context=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::psubscribe' => [
      'old' => [
        0 => 'mixed',
        'patterns' => 'array<array-key, mixed>',
        'cb' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'bool',
        'patterns' => 'array<array-key, mixed>',
        'cb' => 'callable[impure]',
      ],
    ],
    'redis::punsubscribe' => [
      'old' => [
        0 => 'mixed',
        'patterns' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'patterns' => 'array<array-key, mixed>',
      ],
    ],
    'redis::restore' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'ttl' => 'int',
        'value' => 'string',
        'options=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'ttl' => 'int',
        'value' => 'string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::rpop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::saddarray' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'values' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'values' => 'array<array-key, mixed>',
      ],
    ],
    'redis::scan' => [
      'old' => [
        0 => 'array<int, string>|false',
        '&iterator' => 'int|null',
        'pattern=' => 'null|string',
        'count=' => 'int|null',
        'type=' => 'mixed',
      ],
      'new' => [
        0 => 'array<int, string>|false',
        '&iterator' => 'int|null',
        'pattern=' => 'null|string',
        'count=' => 'int',
        'type=' => 'null|string',
      ],
    ],
    'redis::setbit' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'idx' => 'int',
        'value' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'idx' => 'int',
        'value' => 'bool',
      ],
    ],
    'redis::setrange' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'index' => 'int',
        'value' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'index' => 'int',
        'value' => 'string',
      ],
    ],
    'redis::slaveof' => [
      'old' => [
        0 => 'bool',
        'host=' => 'string',
        'port=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'host=' => 'null|string',
        'port=' => 'int',
      ],
    ],
    'redis::sort' => [
      'old' => [
        0 => 'array<array-key, mixed>|int',
        'key' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|int',
        'key' => 'string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::sortasc' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'string',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'null|string',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'null|string',
      ],
    ],
    'redis::sortascalpha' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'null|string',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'null|string',
      ],
    ],
    'redis::sortdesc' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'null|string',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'null|string',
      ],
    ],
    'redis::sortdescalpha' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'mixed',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'pattern=' => 'null|string',
        'get=' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
        'store=' => 'null|string',
      ],
    ],
    'redis::spop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::sscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        '&iterator' => 'int|null',
        'pattern=' => 'null|string',
        'count=' => 'int',
      ],
    ],
    'redis::subscribe' => [
      'old' => [
        0 => 'mixed|null',
        'channels' => 'array<array-key, mixed>',
        'cb' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'bool',
        'channels' => 'array<array-key, mixed>',
        'cb' => 'callable[impure]',
      ],
    ],
    'redis::unsubscribe' => [
      'old' => [
        0 => 'mixed',
        'channels' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'channels' => 'array<array-key, mixed>',
      ],
    ],
    'redis::watch' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
    ],
    'redis::xack' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'group' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
    ],
    'redis::xadd' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'id' => 'string',
        'values' => 'array<array-key, mixed>',
        'maxlen=' => 'mixed',
        'approx=' => 'mixed',
        'nomkstream=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'id' => 'string',
        'values' => 'array<array-key, mixed>',
        'maxlen=' => 'int',
        'approx=' => 'bool',
        'nomkstream=' => 'bool',
      ],
    ],
    'redis::xclaim' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'consumer' => 'string',
        'min_idle' => 'mixed',
        'ids' => 'array<array-key, mixed>',
        'options' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'key' => 'string',
        'group' => 'string',
        'consumer' => 'string',
        'min_idle' => 'int',
        'ids' => 'array<array-key, mixed>',
        'options' => 'array<array-key, mixed>',
      ],
    ],
    'redis::xdel' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
    ],
    'redis::xgroup' => [
      'old' => [
        0 => 'mixed',
        'operation' => 'string',
        'key=' => 'string',
        'group=' => 'mixed',
        'id_or_consumer=' => 'mixed',
        'mkstream=' => 'mixed',
        'entries_read=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'key=' => 'null|string',
        'group=' => 'null|string',
        'id_or_consumer=' => 'null|string',
        'mkstream=' => 'bool',
        'entries_read=' => 'int',
      ],
    ],
    'redis::xinfo' => [
      'old' => [
        0 => 'mixed',
        'operation' => 'string',
        'arg1=' => 'string',
        'arg2=' => 'string',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'arg1=' => 'null|string',
        'arg2=' => 'null|string',
        'count=' => 'int',
      ],
    ],
    'redis::xpending' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'start=' => 'mixed',
        'end=' => 'mixed',
        'count=' => 'mixed',
        'consumer=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'group' => 'string',
        'start=' => 'null|string',
        'end=' => 'null|string',
        'count=' => 'int',
        'consumer=' => 'null|string',
      ],
    ],
    'redis::xrange' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'start' => 'mixed',
        'end' => 'mixed',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'key' => 'string',
        'start' => 'string',
        'end' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::xread' => [
      'old' => [
        0 => 'mixed',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'mixed',
        'block=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'int',
        'block=' => 'int',
      ],
    ],
    'redis::xreadgroup' => [
      'old' => [
        0 => 'mixed',
        'group' => 'string',
        'consumer' => 'string',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'mixed',
        'block=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'group' => 'string',
        'consumer' => 'string',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'int',
        'block=' => 'int',
      ],
    ],
    'redis::xrevrange' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'end' => 'mixed',
        'start' => 'mixed',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
        'key' => 'string',
        'end' => 'string',
        'start' => 'string',
        'count=' => 'int',
      ],
    ],
    'redis::xtrim' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'threshold' => 'mixed',
        'approx=' => 'mixed',
        'minid=' => 'mixed',
        'limit=' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'threshold' => 'string',
        'approx=' => 'bool',
        'minid=' => 'bool',
        'limit=' => 'int',
      ],
    ],
    'redis::zinter' => [
      'old' => [
        0 => 'int',
        'keys' => 'string',
        'weights=' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::zinterstore' => [
      'old' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'null|string',
      ],
    ],
    'redis::zrange' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'options=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'options=' => 'bool|null',
      ],
    ],
    'redis::zrangebylex' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'offset=' => 'int',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
      ],
    ],
    'redis::zrangebyscore' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int|string',
        'end' => 'int|string',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'string',
        'end' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'redis::zremrangebyscore' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'start' => 'float|string',
        'end' => 'float|string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'start' => 'string',
        'end' => 'string',
      ],
    ],
    'redis::zscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|bool',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        '&iterator' => 'int|null',
        'pattern=' => 'null|string',
        'count=' => 'int',
      ],
    ],
    'redis::zunion' => [
      'old' => [
        0 => 'int',
        'keys' => 'string',
        'weights=' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'redis::zunionstore' => [
      'old' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'null|string',
      ],
    ],
    'redisarray::_function' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'bool|callable[impure]',
      ],
    ],
    'redisarray::_rehash' => [
      'old' => [
        0 => 'mixed',
        'fn=' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool|null',
        'fn=' => 'callable[impure]|null',
      ],
    ],
    'redisarray::_target' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'key' => 'string',
      ],
    ],
    'redisarray::exec' => [
      'old' => [
        0 => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
      ],
    ],
    'redisarray::keys' => [
      'old' => [
        0 => 'array<int, string>',
        'pattern' => 'mixed',
      ],
      'new' => [
        0 => 'array<int, string>',
        'pattern' => 'string',
      ],
    ],
    'redisarray::multi' => [
      'old' => [
        0 => 'RedisArray',
        'host' => 'string',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'RedisArray',
        'host' => 'string',
        'mode=' => 'int|null',
      ],
    ],
    'redisarray::ping' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool',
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
        'context=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'name' => 'null|string',
        'seeds=' => 'array<array-key, string>|null',
        'timeout=' => 'float',
        'read_timeout=' => 'float',
        'persistent=' => 'bool',
        'auth=' => 'array{0?: string, 1?: string, pass?: string, user?: string}|null|string',
        'context=' => 'array<array-key, mixed>|null',
      ],
    ],
    'rediscluster::_prefix' => [
      'old' => [
        0 => 'string',
        'key' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'key' => 'string',
      ],
    ],
    'rediscluster::bitcount' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'start=' => 'mixed',
        'end=' => 'mixed',
        'bybit=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'start=' => 'int',
        'end=' => 'int',
        'bybit=' => 'bool',
      ],
    ],
    'rediscluster::bitpos' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'bit' => 'int',
        'start=' => 'int',
        'end=' => 'int',
        'bybit=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'bit' => 'bool',
        'start=' => 'int',
        'end=' => 'int',
        'bybit=' => 'bool',
      ],
    ],
    'rediscluster::blpop' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'array<array-key, mixed>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'key' => 'array<array-key, mixed>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
    ],
    'rediscluster::brpop' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'array<array-key, mixed>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null',
        'key' => 'array<array-key, mixed>',
        'timeout_or_key' => 'int',
        '...extra_args=' => 'mixed',
      ],
    ],
    'rediscluster::client' => [
      'old' => [
        0 => 'mixed',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'subcommand' => 'string',
        'arg=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|bool|string',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'subcommand' => 'string',
        'arg=' => 'null|string',
      ],
    ],
    'rediscluster::decr' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'int',
      ],
    ],
    'rediscluster::exec' => [
      'old' => [
        0 => 'array<array-key, mixed>|null',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
      ],
    ],
    'rediscluster::expire' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'null|string',
      ],
    ],
    'rediscluster::expireat' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'null|string',
      ],
    ],
    'rediscluster::geodist' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'src' => 'string',
        'dest' => 'string',
        'unit=' => 'string',
      ],
      'new' => [
        0 => 'RedisCluster|false|float',
        'key' => 'string',
        'src' => 'string',
        'dest' => 'string',
        'unit=' => 'null|string',
      ],
    ],
    'rediscluster::hdel' => [
      'old' => [
        0 => 'false|int',
        'key' => 'string',
        'member' => 'string',
        '...other_members=' => 'array<array-key, string>',
      ],
      'new' => [
        0 => 'false|int',
        'key' => 'string',
        'member' => 'string',
        '...other_members=' => 'string',
      ],
    ],
    'rediscluster::hscan' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        '&iterator' => 'int|null',
        'pattern=' => 'null|string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::incr' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'by=' => 'int',
      ],
    ],
    'rediscluster::lget' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'index' => 'int',
      ],
      'new' => [
        0 => 'RedisCluster|bool|string',
        'key' => 'string',
        'index' => 'int',
      ],
    ],
    'rediscluster::linsert' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'pos' => 'int',
        'pivot' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'pos' => 'string',
        'pivot' => 'string',
        'value' => 'string',
      ],
    ],
    'rediscluster::lpop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::ltrim' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
      ],
      'new' => [
        0 => 'RedisCluster|bool',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
      ],
    ],
    'rediscluster::msetnx' => [
      'old' => [
        0 => 'int',
        'key_values' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'RedisCluster|array<array-key, mixed>|false',
        'key_values' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::multi' => [
      'old' => [
        0 => 'Redis',
        'value=' => 'int',
      ],
      'new' => [
        0 => 'RedisCluster|bool',
        'value=' => 'int',
      ],
    ],
    'rediscluster::pexpire' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'mode=' => 'null|string',
      ],
    ],
    'rediscluster::pexpireat' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timestamp' => 'int',
        'mode=' => 'null|string',
      ],
    ],
    'rediscluster::ping' => [
      'old' => [
        0 => 'string',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'message=' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'message=' => 'null|string',
      ],
    ],
    'rediscluster::psubscribe' => [
      'old' => [
        0 => 'mixed',
        'patterns' => 'array<array-key, mixed>',
        'callback' => 'string',
      ],
      'new' => [
        0 => 'void',
        'patterns' => 'array<array-key, mixed>',
        'callback' => 'callable[impure]',
      ],
    ],
    'rediscluster::restore' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'value' => 'string',
        'options=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'timeout' => 'int',
        'value' => 'string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'rediscluster::role' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'array<array-key, mixed>|string',
      ],
    ],
    'rediscluster::rpop' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'key' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::scan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        '&iterator' => 'int',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        '&iterator' => 'int|null',
        'key_or_address' => 'array{0: string, 1: int}|string',
        'pattern=' => 'null|string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::setbit' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'offset' => 'int',
        'onoff' => 'bool|int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'offset' => 'int',
        'onoff' => 'bool',
      ],
    ],
    'rediscluster::setrange' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
        'offset' => 'int',
        'value' => 'string',
      ],
      'new' => [
        0 => 'RedisCluster|false|int',
        'key' => 'string',
        'offset' => 'int',
        'value' => 'string',
      ],
    ],
    'rediscluster::sort' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'rediscluster::spop' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'key' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::sscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'null',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        '&iterator' => 'int|null',
        'pattern=' => 'null',
        'count=' => 'int',
      ],
    ],
    'rediscluster::subscribe' => [
      'old' => [
        0 => 'mixed',
        'channels' => 'array<array-key, mixed>',
        'cb' => 'string',
      ],
      'new' => [
        0 => 'void',
        'channels' => 'array<array-key, mixed>',
        'cb' => 'callable[impure]',
      ],
    ],
    'rediscluster::time' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key_or_address' => 'array<array-key, mixed>|string',
      ],
    ],
    'rediscluster::watch' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
      'new' => [
        0 => 'RedisCluster|bool',
        'key' => 'string',
        '...other_keys=' => 'string',
      ],
    ],
    'rediscluster::xack' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'RedisCluster|false|int',
        'key' => 'string',
        'group' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::xadd' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'id' => 'string',
        'values' => 'array<array-key, mixed>',
        'maxlen=' => 'mixed',
        'approx=' => 'mixed',
      ],
      'new' => [
        0 => 'RedisCluster|false|string',
        'key' => 'string',
        'id' => 'string',
        'values' => 'array<array-key, mixed>',
        'maxlen=' => 'int',
        'approx=' => 'bool',
      ],
    ],
    'rediscluster::xclaim' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'consumer' => 'string',
        'min_iddle' => 'mixed',
        'ids' => 'array<array-key, mixed>',
        'options' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'RedisCluster|array<array-key, mixed>|false|string',
        'key' => 'string',
        'group' => 'string',
        'consumer' => 'string',
        'min_iddle' => 'int',
        'ids' => 'array<array-key, mixed>',
        'options' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::xdel' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'RedisCluster|false|int',
        'key' => 'string',
        'ids' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::xgroup' => [
      'old' => [
        0 => 'mixed',
        'operation' => 'string',
        'key=' => 'string',
        'group=' => 'mixed',
        'id_or_consumer=' => 'mixed',
        'mkstream=' => 'mixed',
        'entries_read=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'key=' => 'null|string',
        'group=' => 'null|string',
        'id_or_consumer=' => 'null|string',
        'mkstream=' => 'bool',
        'entries_read=' => 'int',
      ],
    ],
    'rediscluster::xinfo' => [
      'old' => [
        0 => 'mixed',
        'operation' => 'string',
        'arg1=' => 'string',
        'arg2=' => 'string',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'operation' => 'string',
        'arg1=' => 'null|string',
        'arg2=' => 'null|string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::xpending' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'group' => 'string',
        'start=' => 'mixed',
        'end=' => 'mixed',
        'count=' => 'mixed',
        'consumer=' => 'string',
      ],
      'new' => [
        0 => 'RedisCluster|array<array-key, mixed>|false',
        'key' => 'string',
        'group' => 'string',
        'start=' => 'null|string',
        'end=' => 'null|string',
        'count=' => 'int',
        'consumer=' => 'null|string',
      ],
    ],
    'rediscluster::xrange' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'start' => 'mixed',
        'end' => 'mixed',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'RedisCluster|array<array-key, mixed>|bool',
        'key' => 'string',
        'start' => 'string',
        'end' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::xread' => [
      'old' => [
        0 => 'mixed',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'mixed',
        'block=' => 'mixed',
      ],
      'new' => [
        0 => 'RedisCluster|array<array-key, mixed>|bool',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'int',
        'block=' => 'int',
      ],
    ],
    'rediscluster::xreadgroup' => [
      'old' => [
        0 => 'mixed',
        'group' => 'string',
        'consumer' => 'string',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'mixed',
        'block=' => 'mixed',
      ],
      'new' => [
        0 => 'RedisCluster|array<array-key, mixed>|bool',
        'group' => 'string',
        'consumer' => 'string',
        'streams' => 'array<array-key, mixed>',
        'count=' => 'int',
        'block=' => 'int',
      ],
    ],
    'rediscluster::xrevrange' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'start' => 'mixed',
        'end' => 'mixed',
        'count=' => 'mixed',
      ],
      'new' => [
        0 => 'RedisCluster|array<array-key, mixed>|bool',
        'key' => 'string',
        'start' => 'string',
        'end' => 'string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::xtrim' => [
      'old' => [
        0 => 'mixed',
        'key' => 'string',
        'maxlen' => 'mixed',
        'approx=' => 'mixed',
        'minid=' => 'mixed',
        'limit=' => 'mixed',
      ],
      'new' => [
        0 => 'RedisCluster|false|int',
        'key' => 'string',
        'maxlen' => 'int',
        'approx=' => 'bool',
        'minid=' => 'bool',
        'limit=' => 'int',
      ],
    ],
    'rediscluster::zinterstore' => [
      'old' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'null|string',
      ],
    ],
    'rediscluster::zlexcount' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
      ],
    ],
    'rediscluster::zrange' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'options=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'start' => 'int',
        'end' => 'int',
        'options=' => 'bool|null',
      ],
    ],
    'rediscluster::zrangebylex' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'offset=' => 'int',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
        'offset=' => 'int',
        'count=' => 'int',
      ],
    ],
    'rediscluster::zrangebyscore' => [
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
        'start' => 'string',
        'end' => 'string',
        'options=' => 'array<array-key, mixed>',
      ],
    ],
    'rediscluster::zremrangebylex' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
      ],
      'new' => [
        0 => 'RedisCluster|false|int',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
      ],
    ],
    'rediscluster::zremrangebyrank' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
      ],
    ],
    'rediscluster::zremrangebyscore' => [
      'old' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'float|string',
        'max' => 'float|string',
      ],
      'new' => [
        0 => 'int',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
      ],
    ],
    'rediscluster::zrevrange' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'options=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'rediscluster::zrevrangebylex' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'rediscluster::zrevrangebyscore' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'int',
        'max' => 'int',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'key' => 'string',
        'min' => 'string',
        'max' => 'string',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'rediscluster::zscan' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        '&iterator' => 'int',
        'pattern=' => 'string',
        'count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'key' => 'string',
        '&iterator' => 'int|null',
        'pattern=' => 'null|string',
        'count=' => 'int',
      ],
    ],
    'rediscluster::zunionstore' => [
      'old' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'string',
      ],
      'new' => [
        0 => 'int',
        'dst' => 'string',
        'keys' => 'array<array-key, mixed>',
        'weights=' => 'array<array-key, mixed>|null',
        'aggregate=' => 'null|string',
      ],
    ],
    'reflectionclass::__construct' => [
      'old' => [
        0 => 'void',
        'argument' => 'class-string|object',
      ],
      'new' => [
        0 => 'void',
        'objectOrClass' => 'class-string|object',
      ],
    ],
    'reflectionclass::getconstants' => [
      'old' => [
        0 => 'array<string, mixed>',
      ],
      'new' => [
        0 => 'array<string, mixed>',
        'filter=' => 'int|null',
      ],
    ],
    'reflectionclass::getreflectionconstants' => [
      'old' => [
        0 => 'list<ReflectionClassConstant>',
      ],
      'new' => [
        0 => 'list<ReflectionClassConstant>',
        'filter=' => 'int|null',
      ],
    ],
    'reflectionclass::newinstance' => [
      'old' => [
        0 => 'object',
        'args' => 'mixed',
      ],
      'new' => [
        0 => 'object',
        '...args=' => 'mixed',
      ],
    ],
    'reflectionclass::newinstanceargs' => [
      'old' => [
        0 => 'object',
        'args=' => 'list<mixed>',
      ],
      'new' => [
        0 => 'object',
        'args=' => 'array<int<0, max>|string, mixed>',
      ],
    ],
    'reflectionclassconstant::__construct' => [
      'old' => [
        0 => 'void',
        'class' => 'class-string|object',
        'name' => 'string',
      ],
      'new' => [
        0 => 'void',
        'class' => 'class-string|object',
        'constant' => 'string',
      ],
    ],
    'reflectionfunction::__construct' => [
      'old' => [
        0 => 'void',
        'name' => 'Closure[impure]|callable-string',
      ],
      'new' => [
        0 => 'void',
        'function' => 'Closure[impure]|callable-string',
      ],
    ],
    'reflectionmethod::__construct' => [
      'old' => [
        0 => 'void',
        'class_or_method' => 'class-string|object',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'objectOrMethod' => 'class-string|object',
        'method=' => 'null|string',
      ],
    ],
    'reflectionmethod::getclosure' => [
      'old' => [
        0 => 'Closure[impure]|null',
        'object=' => 'object',
      ],
      'new' => [
        0 => 'Closure[impure]',
        'object=' => 'null|object',
      ],
    ],
    'reflectionmethod::invoke' => [
      'old' => [
        0 => 'mixed',
        'object' => 'null|object',
        'args' => 'mixed',
      ],
      'new' => [
        0 => 'mixed',
        'object' => 'null|object',
        '...args=' => 'mixed',
      ],
    ],
    'reflectionmethod::setaccessible' => [
      'old' => [
        0 => 'void',
        'value' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'accessible' => 'bool',
      ],
    ],
    'reflectionobject::__construct' => [
      'old' => [
        0 => 'void',
        'argument' => 'object',
      ],
      'new' => [
        0 => 'void',
        'object' => 'object',
      ],
    ],
    'reflectionobject::getconstants' => [
      'old' => [
        0 => 'array<string, mixed>',
      ],
      'new' => [
        0 => 'array<string, mixed>',
        'filter=' => 'int|null',
      ],
    ],
    'reflectionobject::getreflectionconstants' => [
      'old' => [
        0 => 'list<ReflectionClassConstant>',
      ],
      'new' => [
        0 => 'list<ReflectionClassConstant>',
        'filter=' => 'int|null',
      ],
    ],
    'reflectionobject::newinstance' => [
      'old' => [
        0 => 'object',
        'args' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'object',
        '...args=' => 'array<array-key, mixed>',
      ],
    ],
    'reflectionobject::newinstanceargs' => [
      'old' => [
        0 => 'object',
        'args=' => 'list<mixed>',
      ],
      'new' => [
        0 => 'object',
        'args=' => 'array<int<0, max>|string, mixed>',
      ],
    ],
    'reflectionparameter::__construct' => [
      'old' => [
        0 => 'void',
        'function' => 'array<array-key, mixed>|object|string',
        'parameter' => 'int|string',
      ],
      'new' => [
        0 => 'void',
        'function' => 'array<array-key, mixed>|object|string',
        'param' => 'int|string',
      ],
    ],
    'reflectionproperty::__construct' => [
      'old' => [
        0 => 'void',
        'class' => 'class-string|object',
        'name' => 'string',
      ],
      'new' => [
        0 => 'void',
        'class' => 'class-string|object',
        'property' => 'string',
      ],
    ],
    'reflectionproperty::getvalue' => [
      'old' => [
        0 => 'mixed',
        'object=' => 'object',
      ],
      'new' => [
        0 => 'mixed',
        'object=' => 'null|object',
      ],
    ],
    'reflectionproperty::isinitialized' => [
      'old' => [
        0 => 'bool',
        'object=' => 'object',
      ],
      'new' => [
        0 => 'bool',
        'object=' => 'null|object',
      ],
    ],
    'reflectionproperty::setaccessible' => [
      'old' => [
        0 => 'void',
        'visible' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'accessible' => 'bool',
      ],
    ],
    'reflectionproperty::setvalue' => [
      'old' => [
        0 => 'void',
        'object' => 'null|object',
        'value=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'objectOrValue' => 'null|object',
        'value=' => 'mixed',
      ],
    ],
    'regexiterator::__construct' => [
      'old' => [
        0 => 'void',
        'iterator' => 'Iterator',
        'regex' => 'string',
        'mode=' => 'int',
        'flags=' => 'int',
        'preg_flags=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'iterator' => 'Iterator',
        'pattern' => 'string',
        'mode=' => 'int',
        'flags=' => 'int',
        'pregFlags=' => 'int',
      ],
    ],
    'regexiterator::setpregflags' => [
      'old' => [
        0 => 'void',
        'preg_flags' => 'int',
      ],
      'new' => [
        0 => 'void',
        'pregFlags' => 'int',
      ],
    ],
    'register_shutdown_function' => [
      'old' => [
        0 => 'void',
        'function_name' => 'callable[impure]',
        '...parameters=' => 'mixed',
      ],
      'new' => [
        0 => 'bool|null',
        'callback' => 'callable[impure]',
        '...args=' => 'mixed',
      ],
    ],
    'register_tick_function' => [
      'old' => [
        0 => 'bool',
        'function_name' => 'callable[impure]():void',
        '...parameters=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'callback' => 'callable[impure]():void',
        '...args=' => 'mixed',
      ],
    ],
    'rename' => [
      'old' => [
        0 => 'bool',
        'old_name' => 'string',
        'new_name' => 'string',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'from' => 'string',
        'to' => 'string',
        'context=' => 'null|resource',
      ],
    ],
    'reset' => [
      'old' => [
        0 => 'false|mixed',
        '&r arg' => 'array<array-key, mixed>|object',
      ],
      'new' => [
        0 => 'false|mixed',
        '&r array' => 'array<array-key, mixed>|object',
      ],
    ],
    'resourcebundle::__construct' => [
      'old' => [
        0 => 'void',
        'locale' => 'null|string',
        'bundlename' => 'null|string',
        'fallback=' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'locale' => 'null|string',
        'bundle' => 'null|string',
        'fallback=' => 'bool',
      ],
    ],
    'resourcebundle::create' => [
      'old' => [
        0 => 'ResourceBundle|null',
        'locale' => 'null|string',
        'bundlename' => 'null|string',
        'fallback=' => 'bool',
      ],
      'new' => [
        0 => 'ResourceBundle|null',
        'locale' => 'null|string',
        'bundle' => 'null|string',
        'fallback=' => 'bool',
      ],
    ],
    'resourcebundle::getlocales' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'bundlename' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'bundle' => 'string',
      ],
    ],
    'resourcebundle_create' => [
      'old' => [
        0 => 'ResourceBundle|null',
        'locale' => 'null|string',
        'bundlename' => 'null|string',
        'fallback=' => 'bool',
      ],
      'new' => [
        0 => 'ResourceBundle|null',
        'locale' => 'null|string',
        'bundle' => 'null|string',
        'fallback=' => 'bool',
      ],
    ],
    'resourcebundle_locales' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'bundlename' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'bundle' => 'string',
      ],
    ],
    'rewind' => [
      'old' => [
        0 => 'bool',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
      ],
    ],
    'rmdir' => [
      'old' => [
        0 => 'bool',
        'dirname' => 'string',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'bool',
        'directory' => 'string',
        'context=' => 'null|resource',
      ],
    ],
    'round' => [
      'old' => [
        0 => 'float',
        'number' => 'float|int',
        'precision=' => 'int',
        'mode=' => 'int<1, 4>',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float|int',
        'precision=' => 'int',
        'mode=' => 'int<1, 4>',
      ],
    ],
    'rsort' => [
      'old' => [
        0 => 'bool',
        '&arg' => 'array<array-key, mixed>',
        'sort_flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'rtrim' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'character_mask=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'characters=' => 'string',
      ],
    ],
    'sapi_windows_vt100_support' => [
      'old' => [
        0 => 'bool',
        'stream' => 'resource',
        'enable=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
        'enable=' => 'bool|null',
      ],
    ],
    'scandir' => [
      'old' => [
        0 => 'false|list<string>',
        'dir' => 'string',
        'sorting_order=' => 'int',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|list<string>',
        'directory' => 'string',
        'sorting_order=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'seekableiterator::seek' => [
      'old' => [
        0 => 'void',
        'position' => 'int',
      ],
      'new' => [
        0 => 'void',
        'offset' => 'int',
      ],
    ],
    'sem_acquire' => [
      'old' => [
        0 => 'bool',
        'sem_identifier' => 'resource',
        'nowait=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'semaphore' => 'SysvSemaphore',
        'non_blocking=' => 'bool',
      ],
    ],
    'sem_get' => [
      'old' => [
        0 => 'false|resource',
        'key' => 'int',
        'max_acquire=' => 'int',
        'perm=' => 'int',
        'auto_release=' => 'bool',
      ],
      'new' => [
        0 => 'SysvSemaphore|false',
        'key' => 'int',
        'max_acquire=' => 'int',
        'permissions=' => 'int',
        'auto_release=' => 'bool',
      ],
    ],
    'sem_release' => [
      'old' => [
        0 => 'bool',
        'sem_identifier' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'semaphore' => 'SysvSemaphore',
      ],
    ],
    'sem_remove' => [
      'old' => [
        0 => 'bool',
        'sem_identifier' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'semaphore' => 'SysvSemaphore',
      ],
    ],
    'serializable::unserialize' => [
      'old' => [
        0 => 'void',
        'serialized' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'serialize' => [
      'old' => [
        0 => 'non-empty-string',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'non-empty-string',
        'value' => 'mixed',
      ],
    ],
    'session_cache_expire' => [
      'old' => [
        0 => 'false|int',
        'new_cache_expire=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'value=' => 'int|null',
      ],
    ],
    'session_cache_limiter' => [
      'old' => [
        0 => 'false|string',
        'cache_limiter=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'value=' => 'null|string',
      ],
    ],
    'session_id' => [
      'old' => [
        0 => 'false|string',
        'id=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'id=' => 'null|string',
      ],
    ],
    'session_module_name' => [
      'old' => [
        0 => 'false|string',
        'module=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'module=' => 'null|string',
      ],
    ],
    'session_name' => [
      'old' => [
        0 => 'false|string',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'name=' => 'null|string',
      ],
    ],
    'session_save_path' => [
      'old' => [
        0 => 'false|string',
        'path=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'path=' => 'null|string',
      ],
    ],
    'session_set_cookie_params' => [
      'old' => [
        0 => 'bool',
        'lifetime_or_options' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'lifetime_or_options' => 'int',
        'path=' => 'null|string',
        'domain=' => 'null|string',
        'secure=' => 'bool|null',
        'httponly=' => 'bool|null',
      ],
    ],
    'sessionhandler::destroy' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'id' => 'string',
      ],
    ],
    'sessionhandler::gc' => [
      'old' => [
        0 => 'false|int',
        'maxlifetime' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'max_lifetime' => 'int',
      ],
    ],
    'sessionhandler::open' => [
      'old' => [
        0 => 'bool',
        'save_path' => 'string',
        'session_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'path' => 'string',
        'name' => 'string',
      ],
    ],
    'sessionhandler::read' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'id' => 'string',
      ],
    ],
    'sessionhandler::write' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'val' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'id' => 'string',
        'data' => 'string',
      ],
    ],
    'sessionhandlerinterface::destroy' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'id' => 'string',
      ],
    ],
    'sessionhandlerinterface::gc' => [
      'old' => [
        0 => 'false|int',
        'maxlifetime' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'max_lifetime' => 'int',
      ],
    ],
    'sessionhandlerinterface::open' => [
      'old' => [
        0 => 'bool',
        'save_path' => 'string',
        'session_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'path' => 'string',
        'name' => 'string',
      ],
    ],
    'sessionhandlerinterface::read' => [
      'old' => [
        0 => 'false|string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'id' => 'string',
      ],
    ],
    'sessionhandlerinterface::write' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'val' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'id' => 'string',
        'data' => 'string',
      ],
    ],
    'sessionupdatetimestamphandlerinterface::updatetimestamp' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
        'val' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'id' => 'string',
        'data' => 'string',
      ],
    ],
    'sessionupdatetimestamphandlerinterface::validateid' => [
      'old' => [
        0 => 'bool',
        'key' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'id' => 'string',
      ],
    ],
    'set_error_handler' => [
      'old' => [
        0 => 'callable[impure](int, string, string=, int=, array<array-key, mixed>=):bool|null',
        'error_handler' => 'callable[impure](int, string, string=, int=, array<array-key, mixed>=):mixed|null',
        'error_types=' => 'int',
      ],
      'new' => [
        0 => 'callable[impure](int, string, string, int):bool|null',
        'callback' => 'callable[impure](int, string, string, int):mixed|null',
        'error_levels=' => 'int',
      ],
    ],
    'set_exception_handler' => [
      'old' => [
        0 => 'callable[impure](Throwable):void|null',
        'exception_handler' => 'callable[impure](Throwable):void|null',
      ],
      'new' => [
        0 => 'callable[impure](Throwable):void|null',
        'callback' => 'callable[impure](Throwable):void|null',
      ],
    ],
    'set_file_buffer' => [
      'old' => [
        0 => 'int',
        'fp' => 'resource',
        'buffer' => 'int',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
        'size' => 'int',
      ],
    ],
    'set_include_path' => [
      'old' => [
        0 => 'false|string',
        'new_include_path' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'include_path' => 'string',
      ],
    ],
    'setlocale' => [
      'old' => [
        0 => 'false|string',
        'category' => 'int',
        '...locales' => '0|null|string',
      ],
      'new' => [
        0 => 'false|string',
        'category' => 'int',
        'locales' => '0|null|string',
        '...rest=' => 'string',
      ],
    ],
    'sha1' => [
      'old' => [
        0 => 'non-falsy-string',
        'str' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'non-falsy-string',
        'string' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'sha1_file' => [
      'old' => [
        0 => 'false|string',
        'filename' => 'string',
        'raw_output=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'filename' => 'string',
        'binary=' => 'bool',
      ],
    ],
    'shell_exec' => [
      'old' => [
        0 => 'false|null|string',
        'cmd' => 'string',
      ],
      'new' => [
        0 => 'false|null|string',
        'command' => 'string',
      ],
    ],
    'shm_attach' => [
      'old' => [
        0 => 'false|resource',
        'key' => 'int',
        'memsize=' => 'int',
        'perm=' => 'int',
      ],
      'new' => [
        0 => 'SysvSharedMemory|false',
        'key' => 'int',
        'size=' => 'int|null',
        'permissions=' => 'int',
      ],
    ],
    'shm_detach' => [
      'old' => [
        0 => 'bool',
        'shm_identifier' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'shm' => 'SysvSharedMemory',
      ],
    ],
    'shm_get_var' => [
      'old' => [
        0 => 'mixed',
        'id' => 'resource',
        'variable_key' => 'int',
      ],
      'new' => [
        0 => 'mixed',
        'shm' => 'SysvSharedMemory',
        'key' => 'int',
      ],
    ],
    'shm_has_var' => [
      'old' => [
        0 => 'bool',
        'id' => 'resource',
        'variable_key' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'shm' => 'SysvSharedMemory',
        'key' => 'int',
      ],
    ],
    'shm_put_var' => [
      'old' => [
        0 => 'bool',
        'shm_identifier' => 'resource',
        'variable_key' => 'int',
        'variable' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'shm' => 'SysvSharedMemory',
        'key' => 'int',
        'value' => 'mixed',
      ],
    ],
    'shm_remove' => [
      'old' => [
        0 => 'bool',
        'shm_identifier' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'shm' => 'SysvSharedMemory',
      ],
    ],
    'shm_remove_var' => [
      'old' => [
        0 => 'bool',
        'id' => 'resource',
        'variable_key' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'shm' => 'SysvSharedMemory',
        'key' => 'int',
      ],
    ],
    'shmop_close' => [
      'old' => [
        0 => 'void',
        'shmid' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'shmop' => 'Shmop',
      ],
    ],
    'shmop_delete' => [
      'old' => [
        0 => 'bool',
        'shmid' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'shmop' => 'Shmop',
      ],
    ],
    'shmop_open' => [
      'old' => [
        0 => 'false|resource',
        'key' => 'int',
        'flags' => 'string',
        'mode' => 'int',
        'size' => 'int',
      ],
      'new' => [
        0 => 'Shmop|false',
        'key' => 'int',
        'mode' => 'string',
        'permissions' => 'int',
        'size' => 'int',
      ],
    ],
    'shmop_read' => [
      'old' => [
        0 => 'false|string',
        'shmid' => 'resource',
        'start' => 'int',
        'count' => 'int',
      ],
      'new' => [
        0 => 'string',
        'shmop' => 'Shmop',
        'offset' => 'int',
        'size' => 'int',
      ],
    ],
    'shmop_size' => [
      'old' => [
        0 => 'int',
        'shmid' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'shmop' => 'Shmop',
      ],
    ],
    'shmop_write' => [
      'old' => [
        0 => 'false|int',
        'shmid' => 'resource',
        'data' => 'string',
        'offset' => 'int',
      ],
      'new' => [
        0 => 'int',
        'shmop' => 'Shmop',
        'data' => 'string',
        'offset' => 'int',
      ],
    ],
    'show_source' => [
      'old' => [
        0 => 'bool|string',
        'file_name' => 'string',
        'return=' => 'bool',
      ],
      'new' => [
        0 => 'bool|string',
        'filename' => 'string',
        'return=' => 'bool',
      ],
    ],
    'shuffle' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
      ],
    ],
    'similar_text' => [
      'old' => [
        0 => 'int',
        'str1' => 'string',
        'str2' => 'string',
        '&w percent=' => 'float',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
        '&w percent=' => 'float',
      ],
    ],
    'simplexml_load_file' => [
      'old' => [
        0 => 'SimpleXMLElement|false',
        'filename' => 'string',
        'class_name=' => 'null|string',
        'options=' => 'int',
        'ns=' => 'string',
        'is_prefix=' => 'bool',
      ],
      'new' => [
        0 => 'SimpleXMLElement|false',
        'filename' => 'string',
        'class_name=' => 'null|string',
        'options=' => 'int',
        'namespace_or_prefix=' => 'string',
        'is_prefix=' => 'bool',
      ],
    ],
    'simplexml_load_string' => [
      'old' => [
        0 => 'SimpleXMLElement|false',
        'data' => 'string',
        'class_name=' => 'null|string',
        'options=' => 'int',
        'ns=' => 'string',
        'is_prefix=' => 'bool',
      ],
      'new' => [
        0 => 'SimpleXMLElement|false',
        'data' => 'string',
        'class_name=' => 'null|string',
        'options=' => 'int',
        'namespace_or_prefix=' => 'string',
        'is_prefix=' => 'bool',
      ],
    ],
    'simplexmlelement::__construct' => [
      'old' => [
        0 => 'void',
        'data' => 'string',
        'options=' => 'int',
        'data_is_url=' => 'bool',
        'ns=' => 'string',
        'is_prefix=' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
        'options=' => 'int',
        'dataIsURL=' => 'bool',
        'namespaceOrPrefix=' => 'string',
        'isPrefix=' => 'bool',
      ],
    ],
    'simplexmlelement::addattribute' => [
      'old' => [
        0 => 'void',
        'name' => 'string',
        'value=' => 'string',
        'ns=' => 'null|string',
      ],
      'new' => [
        0 => 'void',
        'qualifiedName' => 'string',
        'value' => 'string',
        'namespace=' => 'null|string',
      ],
    ],
    'simplexmlelement::addchild' => [
      'old' => [
        0 => 'SimpleXMLElement|null',
        'name' => 'string',
        'value=' => 'null|string',
        'ns=' => 'null|string',
      ],
      'new' => [
        0 => 'SimpleXMLElement|null',
        'qualifiedName' => 'string',
        'value=' => 'null|string',
        'namespace=' => 'null|string',
      ],
    ],
    'simplexmlelement::asxml' => [
      'old' => [
        0 => 'bool|string',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool|string',
        'filename=' => 'null|string',
      ],
    ],
    'simplexmlelement::attributes' => [
      'old' => [
        0 => 'SimpleXMLElement|null',
        'ns=' => 'null|string',
        'is_prefix=' => 'bool',
      ],
      'new' => [
        0 => 'SimpleXMLElement|null',
        'namespaceOrPrefix=' => 'null|string',
        'isPrefix=' => 'bool',
      ],
    ],
    'simplexmlelement::children' => [
      'old' => [
        0 => 'SimpleXMLElement|null',
        'ns=' => 'null|string',
        'is_prefix=' => 'bool',
      ],
      'new' => [
        0 => 'SimpleXMLElement|null',
        'namespaceOrPrefix=' => 'null|string',
        'isPrefix=' => 'bool',
      ],
    ],
    'simplexmlelement::getdocnamespaces' => [
      'old' => [
        0 => 'array<string, string>|false',
        'recursve=' => 'bool',
        'from_root=' => 'bool',
      ],
      'new' => [
        0 => 'array<string, string>|false',
        'recursive=' => 'bool',
        'fromRoot=' => 'bool',
      ],
    ],
    'simplexmlelement::getnamespaces' => [
      'old' => [
        0 => 'array<string, string>',
        'recursve=' => 'bool',
      ],
      'new' => [
        0 => 'array<string, string>',
        'recursive=' => 'bool',
      ],
    ],
    'simplexmlelement::registerxpathnamespace' => [
      'old' => [
        0 => 'bool',
        'prefix' => 'string',
        'ns' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'prefix' => 'string',
        'namespace' => 'string',
      ],
    ],
    'simplexmlelement::savexml' => [
      'old' => [
        0 => 'bool|string',
        'filename=' => 'string',
      ],
      'new' => [
        0 => 'bool|string',
        'filename=' => 'null|string',
      ],
    ],
    'simplexmlelement::xpath' => [
      'old' => [
        0 => 'array<array-key, SimpleXMLElement>|false|null',
        'path' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, SimpleXMLElement>|false|null',
        'expression' => 'string',
      ],
    ],
    'sin' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'sinh' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'sizeof' => [
      'old' => [
        0 => 'int<0, max>',
        'var' => 'Countable|SimpleXMLElement|array<array-key, mixed>',
        'mode=' => 'int',
      ],
      'new' => [
        0 => 'int<0, max>',
        'value' => 'Countable|array<array-key, mixed>',
        'mode=' => 'int',
      ],
    ],
    'sleep' => [
      'old' => [
        0 => 'false|int',
        'seconds' => 'int<0, max>',
      ],
      'new' => [
        0 => 'int',
        'seconds' => 'int<0, max>',
      ],
    ],
    'snmp2_get' => [
      'old' => [
        0 => 'false|string',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp2_getnext' => [
      'old' => [
        0 => 'false|string',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp2_real_walk' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp2_set' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'type' => 'array<array-key, mixed>|string',
        'value' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'type' => 'array<array-key, mixed>|string',
        'value' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp2_walk' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp3_get' => [
      'old' => [
        0 => 'false|string',
        'host' => 'string',
        'sec_name' => 'string',
        'sec_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'priv_protocol' => 'string',
        'priv_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'hostname' => 'string',
        'security_name' => 'string',
        'security_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'privacy_protocol' => 'string',
        'privacy_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp3_getnext' => [
      'old' => [
        0 => 'false|string',
        'host' => 'string',
        'sec_name' => 'string',
        'sec_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'priv_protocol' => 'string',
        'priv_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'hostname' => 'string',
        'security_name' => 'string',
        'security_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'privacy_protocol' => 'string',
        'privacy_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp3_real_walk' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'host' => 'string',
        'sec_name' => 'string',
        'sec_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'priv_protocol' => 'string',
        'priv_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'hostname' => 'string',
        'security_name' => 'string',
        'security_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'privacy_protocol' => 'string',
        'privacy_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp3_set' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'sec_name' => 'string',
        'sec_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'priv_protocol' => 'string',
        'priv_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'type' => 'array<array-key, mixed>|string',
        'value' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'hostname' => 'string',
        'security_name' => 'string',
        'security_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'privacy_protocol' => 'string',
        'privacy_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'type' => 'array<array-key, mixed>|string',
        'value' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp3_walk' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'host' => 'string',
        'sec_name' => 'string',
        'sec_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'priv_protocol' => 'string',
        'priv_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'hostname' => 'string',
        'security_name' => 'string',
        'security_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'privacy_protocol' => 'string',
        'privacy_passphrase' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp::__construct' => [
      'old' => [
        0 => 'void',
        'version' => 'int',
        'host' => 'string',
        'community' => 'string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'version' => 'int',
        'hostname' => 'string',
        'community' => 'string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmp::get' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|string',
        'object_id' => 'array<array-key, mixed>|string',
        'use_orignames=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|string',
        'objectId' => 'array<array-key, mixed>|string',
        'preserveKeys=' => 'bool',
      ],
    ],
    'snmp::getnext' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|string',
        'object_id' => 'array<array-key, mixed>|string',
        'use_orignames=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|string',
        'objectId' => 'array<array-key, mixed>|string',
      ],
    ],
    'snmp::set' => [
      'old' => [
        0 => 'bool',
        'object_id' => 'array<array-key, mixed>|string',
        'type' => 'array<array-key, mixed>|string',
        'value' => 'array<array-key, mixed>|string',
      ],
      'new' => [
        0 => 'bool',
        'objectId' => 'array<array-key, mixed>|string',
        'type' => 'array<array-key, mixed>|string',
        'value' => 'array<array-key, mixed>|string',
      ],
    ],
    'snmp::setsecurity' => [
      'old' => [
        0 => 'bool',
        'sec_level' => 'string',
        'auth_protocol' => 'string',
        'auth_passphrase' => 'string',
        'priv_protocol' => 'string',
        'priv_passphrase' => 'string',
        'contextName' => 'string',
        'contextEngineID' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'securityLevel' => 'string',
        'authProtocol=' => 'string',
        'authPassphrase=' => 'string',
        'privacyProtocol=' => 'string',
        'privacyPassphrase=' => 'string',
        'contextName=' => 'string',
        'contextEngineId=' => 'string',
      ],
    ],
    'snmp::walk' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'object_id' => 'array<array-key, mixed>|string',
        'suffix_keys' => 'bool',
        'max_repetitions' => 'int',
        'non_repeaters' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'objectId' => 'array<array-key, mixed>|string',
        'suffixAsKey=' => 'bool',
        'maxRepetitions=' => 'int',
        'nonRepeaters=' => 'int',
      ],
    ],
    'snmp_get_quick_print' => [
      'old' => [
        0 => 'bool',
        'd' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'snmp_set_enum_print' => [
      'old' => [
        0 => 'true',
        'enum_print' => 'bool',
      ],
      'new' => [
        0 => 'true',
        'enable' => 'bool',
      ],
    ],
    'snmp_set_oid_numeric_print' => [
      'old' => [
        0 => 'true',
        'oid_format' => 'int',
      ],
      'new' => [
        0 => 'true',
        'format' => 'int',
      ],
    ],
    'snmp_set_oid_output_format' => [
      'old' => [
        0 => 'true',
        'oid_format' => 'int',
      ],
      'new' => [
        0 => 'true',
        'format' => 'int',
      ],
    ],
    'snmp_set_quick_print' => [
      'old' => [
        0 => 'bool',
        'quick_print' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'enable' => 'bool',
      ],
    ],
    'snmpget' => [
      'old' => [
        0 => 'false|string',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmpgetnext' => [
      'old' => [
        0 => 'false|string',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmprealwalk' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmpset' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'type' => 'array<array-key, string>|string',
        'value' => 'array<array-key, string>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'type' => 'array<array-key, string>|string',
        'value' => 'array<array-key, string>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmpwalk' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'snmpwalkoid' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'host' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'hostname' => 'string',
        'community' => 'string',
        'object_id' => 'array<array-key, mixed>|string',
        'timeout=' => 'int',
        'retries=' => 'int',
      ],
    ],
    'soapclient::__call' => [
      'old' => [
        0 => 'mixed',
        'function_name' => 'string',
        'arguments' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'name' => 'string',
        'args' => 'array<array-key, mixed>',
      ],
    ],
    'soapclient::__dorequest' => [
      'old' => [
        0 => 'null|string',
        'request' => 'string',
        'location' => 'string',
        'action' => 'string',
        'version' => 'int',
        'one_way=' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'request' => 'string',
        'location' => 'string',
        'action' => 'string',
        'version' => 'int',
        'oneWay=' => 'bool',
      ],
    ],
    'soapclient::__setcookie' => [
      'old' => [
        0 => 'mixed',
        'name' => 'string',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'mixed',
        'name' => 'string',
        'value=' => 'null|string',
      ],
    ],
    'soapclient::__setlocation' => [
      'old' => [
        0 => 'null|string',
        'new_location=' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'location=' => 'null|string',
      ],
    ],
    'soapclient::__setsoapheaders' => [
      'old' => [
        0 => 'bool',
        'soapheaders=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'headers=' => 'mixed',
      ],
    ],
    'soapclient::__soapcall' => [
      'old' => [
        0 => 'mixed',
        'function_name' => 'string',
        'arguments' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>',
        'input_headers=' => 'SoapHeader|array<array-key, mixed>',
        '&w output_headers=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'mixed',
        'name' => 'string',
        'args' => 'array<array-key, mixed>',
        'options=' => 'array<array-key, mixed>|null',
        'inputHeaders=' => 'SoapHeader|array<array-key, mixed>',
        '&w outputHeaders=' => 'array<array-key, mixed>',
      ],
    ],
    'soapfault::__construct' => [
      'old' => [
        0 => 'void',
        'message=' => 'array<array-key, mixed>|null|string',
        'code=' => 'array<array-key, mixed>|null|string',
        'previous=' => 'null|string',
      ],
      'new' => [
        0 => 'void',
        'code' => 'array<array-key, mixed>|null|string',
        'string' => 'string',
        'actor=' => 'null|string',
        'details=' => 'mixed|null',
        'name=' => 'null|string',
        'headerFault=' => 'mixed|null',
      ],
    ],
    'soapserver::addsoapheader' => [
      'old' => [
        0 => 'void',
        'object' => 'SoapHeader',
      ],
      'new' => [
        0 => 'void',
        'header' => 'SoapHeader',
      ],
    ],
    'soapserver::handle' => [
      'old' => [
        0 => 'void',
        'soap_request=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'request=' => 'null|string',
      ],
    ],
    'soapserver::setclass' => [
      'old' => [
        0 => 'void',
        'class_name' => 'string',
        '...args=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'class' => 'string',
        '...args=' => 'mixed',
      ],
    ],
    'socket_accept' => [
      'old' => [
        0 => 'false|resource',
        'socket' => 'resource',
      ],
      'new' => [
        0 => 'Socket|false',
        'socket' => 'Socket',
      ],
    ],
    'socket_addrinfo_bind' => [
      'old' => [
        0 => 'false|resource',
        'addr' => 'resource',
      ],
      'new' => [
        0 => 'Socket|false',
        'address' => 'AddressInfo',
      ],
    ],
    'socket_addrinfo_connect' => [
      'old' => [
        0 => 'false|resource',
        'addr' => 'resource',
      ],
      'new' => [
        0 => 'Socket|false',
        'address' => 'AddressInfo',
      ],
    ],
    'socket_addrinfo_explain' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'addr' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'address' => 'AddressInfo',
      ],
    ],
    'socket_addrinfo_lookup' => [
      'old' => [
        0 => 'array<array-key, resource>',
        'host' => 'string',
        'service=' => 'string',
        'hints=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, AddressInfo>|false',
        'host' => 'string',
        'service=' => 'null|string',
        'hints=' => 'array<array-key, mixed>',
      ],
    ],
    'socket_bind' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        'addr' => 'string',
        'port=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
        'address' => 'string',
        'port=' => 'int',
      ],
    ],
    'socket_clear_error' => [
      'old' => [
        0 => 'void',
        'socket=' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'socket=' => 'Socket|null',
      ],
    ],
    'socket_close' => [
      'old' => [
        0 => 'void',
        'socket' => 'resource',
      ],
      'new' => [
        0 => 'void',
        'socket' => 'Socket',
      ],
    ],
    'socket_cmsg_space' => [
      'old' => [
        0 => 'int|null',
        'level' => 'int',
        'type' => 'int',
      ],
      'new' => [
        0 => 'int|null',
        'level' => 'int',
        'type' => 'int',
        'num=' => 'int',
      ],
    ],
    'socket_connect' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        'addr' => 'string',
        'port=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
        'address' => 'string',
        'port=' => 'int|null',
      ],
    ],
    'socket_create' => [
      'old' => [
        0 => 'false|resource',
        'domain' => 'int',
        'type' => 'int',
        'protocol' => 'int',
      ],
      'new' => [
        0 => 'Socket|false',
        'domain' => 'int',
        'type' => 'int',
        'protocol' => 'int',
      ],
    ],
    'socket_create_listen' => [
      'old' => [
        0 => 'false|resource',
        'port' => 'int',
        'backlog=' => 'int',
      ],
      'new' => [
        0 => 'Socket|false',
        'port' => 'int',
        'backlog=' => 'int',
      ],
    ],
    'socket_create_pair' => [
      'old' => [
        0 => 'bool',
        'domain' => 'int',
        'type' => 'int',
        'protocol' => 'int',
        '&w fd' => 'array<array-key, resource>',
      ],
      'new' => [
        0 => 'bool',
        'domain' => 'int',
        'type' => 'int',
        'protocol' => 'int',
        '&w pair' => 'array<array-key, Socket>',
      ],
    ],
    'socket_export_stream' => [
      'old' => [
        0 => 'false|resource',
        'socket' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'socket' => 'Socket',
      ],
    ],
    'socket_get_option' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|int',
        'socket' => 'resource',
        'level' => 'int',
        'optname' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|int',
        'socket' => 'Socket',
        'level' => 'int',
        'option' => 'int',
      ],
    ],
    'socket_get_status' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'stream' => 'resource',
      ],
    ],
    'socket_getopt' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|int',
        'socket' => 'resource',
        'level' => 'int',
        'optname' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|int',
        'socket' => 'Socket',
        'level' => 'int',
        'option' => 'int',
      ],
    ],
    'socket_getpeername' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        '&w addr' => 'string',
        '&w port=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
        '&w address' => 'string',
        '&w port=' => 'int',
      ],
    ],
    'socket_getsockname' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        '&w addr' => 'string',
        '&w port=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
        '&w address' => 'string',
        '&w port=' => 'int',
      ],
    ],
    'socket_import_stream' => [
      'old' => [
        0 => 'false|resource',
        'stream' => 'resource',
      ],
      'new' => [
        0 => 'Socket|false',
        'stream' => 'resource',
      ],
    ],
    'socket_last_error' => [
      'old' => [
        0 => 'int',
        'socket=' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'socket=' => 'Socket|null',
      ],
    ],
    'socket_listen' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        'backlog=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
        'backlog=' => 'int',
      ],
    ],
    'socket_read' => [
      'old' => [
        0 => 'false|string',
        'socket' => 'resource',
        'length' => 'int',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'socket' => 'Socket',
        'length' => 'int',
        'mode=' => 'int',
      ],
    ],
    'socket_recv' => [
      'old' => [
        0 => 'false|int',
        'socket' => 'resource',
        '&w buf' => 'string',
        'len' => 'int',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'socket' => 'Socket',
        '&w data' => 'string',
        'length' => 'int',
        'flags' => 'int',
      ],
    ],
    'socket_recvfrom' => [
      'old' => [
        0 => 'false|int',
        'socket' => 'resource',
        '&w buf' => 'string',
        'len' => 'int',
        'flags' => 'int',
        '&w name' => 'string',
        '&w port=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'socket' => 'Socket',
        '&w data' => 'string',
        'length' => 'int',
        'flags' => 'int',
        '&w address' => 'string',
        '&w port=' => 'int',
      ],
    ],
    'socket_recvmsg' => [
      'old' => [
        0 => 'false|int',
        'socket' => 'resource',
        '&w msghdr' => 'array<array-key, mixed>',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'socket' => 'Socket',
        '&w message' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'socket_select' => [
      'old' => [
        0 => 'false|int',
        '&read_fds' => 'array<array-key, resource>|null',
        '&write_fds' => 'array<array-key, resource>|null',
        '&except_fds' => 'array<array-key, resource>|null',
        'tv_sec' => 'int|null',
        'tv_usec=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        '&read' => 'array<array-key, Socket>|null',
        '&write' => 'array<array-key, Socket>|null',
        '&except' => 'array<array-key, Socket>|null',
        'seconds' => 'int|null',
        'microseconds=' => 'int',
      ],
    ],
    'socket_send' => [
      'old' => [
        0 => 'false|int',
        'socket' => 'resource',
        'buf' => 'string',
        'len' => 'int',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'socket' => 'Socket',
        'data' => 'string',
        'length' => 'int',
        'flags' => 'int',
      ],
    ],
    'socket_sendmsg' => [
      'old' => [
        0 => 'false|int',
        'socket' => 'resource',
        'msghdr' => 'array<array-key, mixed>',
        'flags' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'socket' => 'Socket',
        'message' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'socket_sendto' => [
      'old' => [
        0 => 'false|int',
        'socket' => 'resource',
        'buf' => 'string',
        'len' => 'int',
        'flags' => 'int',
        'addr' => 'string',
        'port=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'socket' => 'Socket',
        'data' => 'string',
        'length' => 'int',
        'flags' => 'int',
        'address' => 'string',
        'port=' => 'int|null',
      ],
    ],
    'socket_set_block' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
      ],
    ],
    'socket_set_blocking' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        'mode' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
        'enable' => 'bool',
      ],
    ],
    'socket_set_nonblock' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
      ],
    ],
    'socket_set_option' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        'level' => 'int',
        'optname' => 'int',
        'optval' => 'array<array-key, mixed>|int|string',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
        'level' => 'int',
        'option' => 'int',
        'value' => 'array<array-key, mixed>|int|string',
      ],
    ],
    'socket_setopt' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        'level' => 'int',
        'optname' => 'int',
        'optval' => 'array<array-key, mixed>|int|string',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
        'level' => 'int',
        'option' => 'int',
        'value' => 'array<array-key, mixed>|int|string',
      ],
    ],
    'socket_shutdown' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        'how=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'socket' => 'Socket',
        'mode=' => 'int',
      ],
    ],
    'socket_strerror' => [
      'old' => [
        0 => 'string',
        'errno' => 'int',
      ],
      'new' => [
        0 => 'string',
        'error_code' => 'int',
      ],
    ],
    'socket_write' => [
      'old' => [
        0 => 'false|int',
        'socket' => 'resource',
        'buf' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'socket' => 'Socket',
        'data' => 'string',
        'length=' => 'int|null',
      ],
    ],
    'socket_wsaprotocol_info_export' => [
      'old' => [
        0 => 'false|string',
        'socket' => 'resource',
        'process_id' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'socket' => 'Socket',
        'process_id' => 'int',
      ],
    ],
    'socket_wsaprotocol_info_import' => [
      'old' => [
        0 => 'false|resource',
        'info_id' => 'string',
      ],
      'new' => [
        0 => 'Socket|false',
        'info_id' => 'string',
      ],
    ],
    'sodium_add' => [
      'old' => [
        0 => 'void',
        '&string_1' => 'string',
        'string_2' => 'string',
      ],
      'new' => [
        0 => 'void',
        '&string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'sodium_base642bin' => [
      'old' => [
        0 => 'string',
        'string_1' => 'string',
        'id' => 'int',
        'string_2=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'id' => 'int',
        'ignore=' => 'string',
      ],
    ],
    'sodium_compare' => [
      'old' => [
        0 => 'int',
        'string_1' => 'string',
        'string_2' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'sodium_crypto_aead_chacha20poly1305_decrypt' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'ad' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ciphertext' => 'string',
        'additional_data' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_aead_chacha20poly1305_encrypt' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'ad' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'additional_data' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_aead_chacha20poly1305_ietf_decrypt' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'ad' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ciphertext' => 'string',
        'additional_data' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_aead_chacha20poly1305_ietf_encrypt' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'ad' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'additional_data' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_aead_xchacha20poly1305_ietf_decrypt' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'ad' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ciphertext' => 'string',
        'additional_data' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_aead_xchacha20poly1305_ietf_encrypt' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'ad' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'additional_data' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_auth' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_auth_verify' => [
      'old' => [
        0 => 'bool',
        'signature' => 'string',
        'string' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'mac' => 'string',
        'message' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_box' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'nonce' => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_box_open' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ciphertext' => 'string',
        'nonce' => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_box_publickey' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_box_publickey_from_secretkey' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'secret_key' => 'string',
      ],
    ],
    'sodium_crypto_box_seal' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'public_key' => 'string',
      ],
    ],
    'sodium_crypto_box_seal_open' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ciphertext' => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_box_secretkey' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_box_seed_keypair' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'seed' => 'string',
      ],
    ],
    'sodium_crypto_generichash' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'key=' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'key=' => 'string',
        'length=' => 'int',
      ],
    ],
    'sodium_crypto_generichash_update' => [
      'old' => [
        0 => 'true',
        '&state' => 'string',
        'string' => 'string',
      ],
      'new' => [
        0 => 'true',
        '&state' => 'string',
        'message' => 'string',
      ],
    ],
    'sodium_crypto_kdf_derive_from_key' => [
      'old' => [
        0 => 'string',
        'subkey_len' => 'int',
        'subkey_id' => 'int',
        'context' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'subkey_length' => 'int',
        'subkey_id' => 'int',
        'context' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_kx_client_session_keys' => [
      'old' => [
        0 => 'array<int, string>',
        'client_keypair' => 'string',
        'server_key' => 'string',
      ],
      'new' => [
        0 => 'array<int, string>',
        'client_key_pair' => 'string',
        'server_key' => 'string',
      ],
    ],
    'sodium_crypto_kx_publickey' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_kx_secretkey' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_kx_seed_keypair' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
      ],
      'new' => [
        0 => 'string',
        'seed' => 'string',
      ],
    ],
    'sodium_crypto_kx_server_session_keys' => [
      'old' => [
        0 => 'array<int, string>',
        'server_keypair' => 'string',
        'client_key' => 'string',
      ],
      'new' => [
        0 => 'array<int, string>',
        'server_key_pair' => 'string',
        'client_key' => 'string',
      ],
    ],
    'sodium_crypto_pwhash' => [
      'old' => [
        0 => 'string',
        'length' => 'int',
        'password' => 'string',
        'salt' => 'string',
        'opslimit' => 'int',
        'memlimit' => 'int',
        'alg=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'length' => 'int',
        'password' => 'string',
        'salt' => 'string',
        'opslimit' => 'int',
        'memlimit' => 'int',
        'algo=' => 'int',
      ],
    ],
    'sodium_crypto_pwhash_scryptsalsa208sha256' => [
      'old' => [
        0 => 'string',
        'length' => 'int',
        'password' => 'string',
        'salt' => 'string',
        'opslimit' => 'int',
        'memlimit' => 'int',
        'alg=' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'length' => 'int',
        'password' => 'string',
        'salt' => 'string',
        'opslimit' => 'int',
        'memlimit' => 'int',
      ],
    ],
    'sodium_crypto_scalarmult' => [
      'old' => [
        0 => 'string',
        'string_1' => 'string',
        'string_2' => 'string',
      ],
      'new' => [
        0 => 'string',
        'n' => 'string',
        'p' => 'string',
      ],
    ],
    'sodium_crypto_scalarmult_base' => [
      'old' => [
        0 => 'string',
        'string_1' => 'string',
        'string_2' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'secret_key' => 'string',
      ],
    ],
    'sodium_crypto_secretbox' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_secretbox_open' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'ciphertext' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_init_pull' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'header' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_pull' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        '&r state' => 'string',
        'string' => 'string',
        'string_3=' => 'mixed',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        '&r state' => 'string',
        'ciphertext' => 'string',
        'additional_data=' => 'string',
      ],
    ],
    'sodium_crypto_secretstream_xchacha20poly1305_push' => [
      'old' => [
        0 => 'string',
        '&w state' => 'string',
        'string' => 'string',
        'string_3=' => 'string',
        'long=' => 'int',
      ],
      'new' => [
        0 => 'string',
        '&w state' => 'string',
        'message' => 'string',
        'additional_data=' => 'string',
        'tag=' => 'int',
      ],
    ],
    'sodium_crypto_shorthash' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_crypto_sign' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'keypair' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'secret_key' => 'string',
      ],
    ],
    'sodium_crypto_sign_detached' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'keypair' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'secret_key' => 'string',
      ],
    ],
    'sodium_crypto_sign_ed25519_pk_to_curve25519' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'public_key' => 'string',
      ],
    ],
    'sodium_crypto_sign_ed25519_sk_to_curve25519' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'secret_key' => 'string',
      ],
    ],
    'sodium_crypto_sign_open' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'keypair' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'signed_message' => 'string',
        'public_key' => 'string',
      ],
    ],
    'sodium_crypto_sign_publickey' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_sign_publickey_from_secretkey' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'secret_key' => 'string',
      ],
    ],
    'sodium_crypto_sign_secretkey' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'key_pair' => 'string',
      ],
    ],
    'sodium_crypto_sign_seed_keypair' => [
      'old' => [
        0 => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'seed' => 'string',
      ],
    ],
    'sodium_crypto_sign_verify_detached' => [
      'old' => [
        0 => 'bool',
        'signature' => 'string',
        'string' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'signature' => 'string',
        'message' => 'string',
        'public_key' => 'string',
      ],
    ],
    'sodium_crypto_stream_xor' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
      'new' => [
        0 => 'string',
        'message' => 'string',
        'nonce' => 'string',
        'key' => 'string',
      ],
    ],
    'sodium_hex2bin' => [
      'old' => [
        0 => 'string',
        'string_1' => 'string',
        'string_2=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'ignore=' => 'string',
      ],
    ],
    'sodium_memcmp' => [
      'old' => [
        0 => 'int',
        'string_1' => 'string',
        'string_2' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'sodium_memzero' => [
      'old' => [
        0 => 'void',
        '&w reference' => 'string',
      ],
      'new' => [
        0 => 'void',
        '&w string' => 'string',
      ],
    ],
    'sodium_pad' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'length' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'block_size' => 'int',
      ],
    ],
    'sodium_unpad' => [
      'old' => [
        0 => 'string',
        'string' => 'string',
        'length' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'block_size' => 'int',
      ],
    ],
    'sort' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
        'sort_flags=' => 'int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'flags=' => 'int',
      ],
    ],
    'soundex' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'spl_autoload' => [
      'old' => [
        0 => 'void',
        'class_name' => 'string',
        'file_extensions=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'class' => 'string',
        'file_extensions=' => 'null|string',
      ],
    ],
    'spl_autoload_call' => [
      'old' => [
        0 => 'void',
        'class_name' => 'string',
      ],
      'new' => [
        0 => 'void',
        'class' => 'string',
      ],
    ],
    'spl_autoload_extensions' => [
      'old' => [
        0 => 'string',
        'file_extensions=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'file_extensions=' => 'null|string',
      ],
    ],
    'spl_autoload_functions' => [
      'old' => [
        0 => 'false|list<callable[impure](string):void>',
      ],
      'new' => [
        0 => 'list<callable[impure](string):void>',
      ],
    ],
    'spl_autoload_register' => [
      'old' => [
        0 => 'bool',
        'autoload_function=' => 'callable[impure](string):void',
        'throw=' => 'bool',
        'prepend=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'callback=' => 'callable[impure](string):void|null',
        'throw=' => 'bool',
        'prepend=' => 'bool',
      ],
    ],
    'spl_autoload_unregister' => [
      'old' => [
        0 => 'bool',
        'autoload_function' => 'callable[impure](string):void',
      ],
      'new' => [
        0 => 'bool',
        'callback' => 'callable[impure](string):void',
      ],
    ],
    'spl_object_hash' => [
      'old' => [
        0 => 'non-falsy-string',
        'obj' => 'object',
      ],
      'new' => [
        0 => 'non-falsy-string',
        'object' => 'object',
      ],
    ],
    'spl_object_id' => [
      'old' => [
        0 => 'int',
        'obj' => 'object',
      ],
      'new' => [
        0 => 'int',
        'object' => 'object',
      ],
    ],
    'spldoublylinkedlist::add' => [
      'old' => [
        0 => 'void',
        'index' => 'int',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'index' => 'int',
        'value' => 'mixed',
      ],
    ],
    'spldoublylinkedlist::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|null',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'index' => 'int|null',
        'value' => 'mixed',
      ],
    ],
    'spldoublylinkedlist::unserialize' => [
      'old' => [
        0 => 'void',
        'serialized' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'splfileinfo::__construct' => [
      'old' => [
        0 => 'void',
        'file_name' => 'string',
      ],
      'new' => [
        0 => 'void',
        'filename' => 'string',
      ],
    ],
    'splfileinfo::getfileinfo' => [
      'old' => [
        0 => 'SplFileInfo',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo',
        'class=' => 'class-string|null',
      ],
    ],
    'splfileinfo::getpathinfo' => [
      'old' => [
        0 => 'SplFileInfo|null',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo|null',
        'class=' => 'class-string|null',
      ],
    ],
    'splfileinfo::openfile' => [
      'old' => [
        0 => 'SplFileObject',
        'open_mode=' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'SplFileObject',
        'mode=' => 'string',
        'useIncludePath=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'splfileinfo::setfileclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'splfileinfo::setinfoclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'splfileobject::__construct' => [
      'old' => [
        0 => 'void',
        'file_name' => 'string',
        'open_mode=' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'null|resource',
      ],
      'new' => [
        0 => 'void',
        'filename' => 'string',
        'mode=' => 'string',
        'useIncludePath=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'splfileobject::fgetcsv' => [
      'old' => [
        0 => 'array{0?: null|string, ...<int<0, max>, string>}|false',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'array{0?: null|string, ...<int<0, max>, string>}|false',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'splfileobject::fgets' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'splfileobject::flock' => [
      'old' => [
        0 => 'bool',
        'operation' => 'int',
        '&w wouldblock=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'operation' => 'int',
        '&w wouldBlock=' => 'int',
      ],
    ],
    'splfileobject::fputcsv' => [
      'old' => [
        0 => 'false|int',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'splfileobject::fseek' => [
      'old' => [
        0 => 'int',
        'pos' => 'int',
        'whence=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'offset' => 'int',
        'whence=' => 'int',
      ],
    ],
    'splfileobject::fwrite' => [
      'old' => [
        0 => 'false|int',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'data' => 'string',
        'length=' => 'int',
      ],
    ],
    'splfileobject::getcurrentline' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'splfileobject::getfileinfo' => [
      'old' => [
        0 => 'SplFileInfo',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo',
        'class=' => 'class-string|null',
      ],
    ],
    'splfileobject::getpathinfo' => [
      'old' => [
        0 => 'SplFileInfo|null',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo|null',
        'class=' => 'class-string|null',
      ],
    ],
    'splfileobject::openfile' => [
      'old' => [
        0 => 'SplFileObject',
        'open_mode=' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'SplFileObject',
        'mode=' => 'string',
        'useIncludePath=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'splfileobject::seek' => [
      'old' => [
        0 => 'void',
        'line_pos' => 'int',
      ],
      'new' => [
        0 => 'void',
        'line' => 'int',
      ],
    ],
    'splfileobject::setcsvcontrol' => [
      'old' => [
        0 => 'void',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'splfileobject::setfileclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'splfileobject::setinfoclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'splfileobject::setmaxlinelen' => [
      'old' => [
        0 => 'void',
        'max_len' => 'int',
      ],
      'new' => [
        0 => 'void',
        'maxLength' => 'int',
      ],
    ],
    'splfixedarray::fromarray' => [
      'old' => [
        0 => 'SplFixedArray',
        'array' => 'array<array-key, mixed>',
        'save_indexes=' => 'bool',
      ],
      'new' => [
        0 => 'SplFixedArray',
        'array' => 'array<array-key, mixed>',
        'preserveKeys=' => 'bool',
      ],
    ],
    'splfixedarray::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'int',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'index' => 'int',
        'value' => 'mixed',
      ],
    ],
    'splfixedarray::setsize' => [
      'old' => [
        0 => 'bool',
        'value' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'size' => 'int',
      ],
    ],
    'splheap::compare' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'value1' => 'mixed',
        'value2' => 'mixed',
      ],
    ],
    'splobjectstorage::addall' => [
      'old' => [
        0 => 'int',
        'object' => 'SplObjectStorage',
      ],
      'new' => [
        0 => 'int',
        'storage' => 'SplObjectStorage',
      ],
    ],
    'splobjectstorage::attach' => [
      'old' => [
        0 => 'void',
        'object' => 'object',
        'data=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'object' => 'object',
        'info=' => 'mixed',
      ],
    ],
    'splobjectstorage::count' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'mode=' => 'int',
      ],
    ],
    'splobjectstorage::offsetset' => [
      'old' => [
        0 => 'void',
        'object' => 'object',
        'data=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'object' => 'object',
        'info=' => 'mixed',
      ],
    ],
    'splobjectstorage::removeall' => [
      'old' => [
        0 => 'int',
        'object' => 'SplObjectStorage',
      ],
      'new' => [
        0 => 'int',
        'storage' => 'SplObjectStorage',
      ],
    ],
    'splobjectstorage::removeallexcept' => [
      'old' => [
        0 => 'int',
        'object' => 'SplObjectStorage',
      ],
      'new' => [
        0 => 'int',
        'storage' => 'SplObjectStorage',
      ],
    ],
    'splobjectstorage::unserialize' => [
      'old' => [
        0 => 'void',
        'serialized' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'splpriorityqueue::compare' => [
      'old' => [
        0 => 'int',
        'value1' => 'mixed',
        'value2' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        'priority1' => 'mixed',
        'priority2' => 'mixed',
      ],
    ],
    'splqueue::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|null',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'index' => 'int|null',
        'value' => 'mixed',
      ],
    ],
    'splqueue::unserialize' => [
      'old' => [
        0 => 'void',
        'serialized' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'splstack::add' => [
      'old' => [
        0 => 'void',
        'index' => 'int',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'index' => 'int',
        'value' => 'mixed',
      ],
    ],
    'splstack::offsetset' => [
      'old' => [
        0 => 'void',
        'index' => 'int|null',
        'newval' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'index' => 'int|null',
        'value' => 'mixed',
      ],
    ],
    'splstack::unserialize' => [
      'old' => [
        0 => 'void',
        'serialized' => 'string',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
      ],
    ],
    'spltempfileobject::__construct' => [
      'old' => [
        0 => 'void',
        'max_memory=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'maxMemory=' => 'int',
      ],
    ],
    'spltempfileobject::fgetcsv' => [
      'old' => [
        0 => 'array{0?: null|string, ...<int<0, max>, string>}|false',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'array{0?: null|string, ...<int<0, max>, string>}|false',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'spltempfileobject::flock' => [
      'old' => [
        0 => 'bool',
        'operation' => 'int',
        '&w wouldblock=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'operation' => 'int',
        '&w wouldBlock=' => 'int',
      ],
    ],
    'spltempfileobject::fputcsv' => [
      'old' => [
        0 => 'false|int',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'fields' => 'array<array-key, Stringable|null|scalar>',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'spltempfileobject::fseek' => [
      'old' => [
        0 => 'int',
        'pos' => 'int',
        'whence=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'offset' => 'int',
        'whence=' => 'int',
      ],
    ],
    'spltempfileobject::fwrite' => [
      'old' => [
        0 => 'false|int',
        'str' => 'string',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'data' => 'string',
        'length=' => 'int',
      ],
    ],
    'spltempfileobject::getfileinfo' => [
      'old' => [
        0 => 'SplFileInfo',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo',
        'class=' => 'class-string|null',
      ],
    ],
    'spltempfileobject::getpathinfo' => [
      'old' => [
        0 => 'SplFileInfo|null',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'SplFileInfo|null',
        'class=' => 'class-string|null',
      ],
    ],
    'spltempfileobject::openfile' => [
      'old' => [
        0 => 'SplTempFileObject',
        'open_mode=' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'SplTempFileObject',
        'mode=' => 'string',
        'useIncludePath=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'spltempfileobject::seek' => [
      'old' => [
        0 => 'void',
        'line_pos' => 'int',
      ],
      'new' => [
        0 => 'void',
        'line' => 'int',
      ],
    ],
    'spltempfileobject::setcsvcontrol' => [
      'old' => [
        0 => 'void',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'spltempfileobject::setfileclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'spltempfileobject::setinfoclass' => [
      'old' => [
        0 => 'void',
        'class_name=' => 'class-string',
      ],
      'new' => [
        0 => 'void',
        'class=' => 'class-string',
      ],
    ],
    'spltempfileobject::setmaxlinelen' => [
      'old' => [
        0 => 'void',
        'max_len' => 'int',
      ],
      'new' => [
        0 => 'void',
        'maxLength' => 'int',
      ],
    ],
    'spoofchecker::areconfusable' => [
      'old' => [
        0 => 'bool',
        's1' => 'string',
        's2' => 'string',
        '&w error=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'string1' => 'string',
        'string2' => 'string',
        '&w errorCode=' => 'int',
      ],
    ],
    'spoofchecker::issuspicious' => [
      'old' => [
        0 => 'bool',
        'text' => 'string',
        '&w error=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'string' => 'string',
        '&w errorCode=' => 'int',
      ],
    ],
    'spoofchecker::setallowedlocales' => [
      'old' => [
        0 => 'void',
        'locale_list' => 'string',
      ],
      'new' => [
        0 => 'void',
        'locales' => 'string',
      ],
    ],
    'sprintf' => [
      'old' => [
        0 => 'string',
        'format' => 'string',
        '...args=' => 'float|int|string',
      ],
      'new' => [
        0 => 'string',
        'format' => 'string',
        '...values=' => 'float|int|string',
      ],
    ],
    'sqlite3::__construct' => [
      'old' => [
        0 => 'void',
        'filename' => 'string',
        'flags=' => 'int',
        'encryption_key=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'filename' => 'string',
        'flags=' => 'int',
        'encryptionKey=' => 'string',
      ],
    ],
    'sqlite3::busytimeout' => [
      'old' => [
        0 => 'bool',
        'ms' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'milliseconds' => 'int',
      ],
    ],
    'sqlite3::createaggregate' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'step_callback' => 'callable[impure]',
        'final_callback' => 'callable[impure]',
        'argument_count=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'stepCallback' => 'callable[impure]',
        'finalCallback' => 'callable[impure]',
        'argCount=' => 'int',
      ],
    ],
    'sqlite3::createfunction' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'callback' => 'callable[impure]',
        'argument_count=' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'callback' => 'callable[impure]',
        'argCount=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'sqlite3::enableexceptions' => [
      'old' => [
        0 => 'bool',
        'enableExceptions=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'enable=' => 'bool',
      ],
    ],
    'sqlite3::escapestring' => [
      'old' => [
        0 => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'sqlite3::loadextension' => [
      'old' => [
        0 => 'bool',
        'shared_library' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
      ],
    ],
    'sqlite3::open' => [
      'old' => [
        0 => 'void',
        'filename' => 'string',
        'flags=' => 'int',
        'encryption_key=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'filename' => 'string',
        'flags=' => 'int',
        'encryptionKey=' => 'string',
      ],
    ],
    'sqlite3::openblob' => [
      'old' => [
        0 => 'false|resource',
        'table' => 'string',
        'column' => 'string',
        'rowid' => 'int',
        'dbname=' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'table' => 'string',
        'column' => 'string',
        'rowid' => 'int',
        'database=' => 'string',
        'flags=' => 'int',
      ],
    ],
    'sqlite3::querysingle' => [
      'old' => [
        0 => 'array<array-key, mixed>|null|scalar',
        'query' => 'string',
        'entire_row=' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|null|scalar',
        'query' => 'string',
        'entireRow=' => 'bool',
      ],
    ],
    'sqlite3result::columnname' => [
      'old' => [
        0 => 'false|string',
        'column_number' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'column' => 'int',
      ],
    ],
    'sqlite3result::columntype' => [
      'old' => [
        0 => 'false|int',
        'column_number' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'column' => 'int',
      ],
    ],
    'sqlite3stmt::__construct' => [
      'old' => [
        0 => 'void',
        'sqlite3' => 'sqlite3',
      ],
      'new' => [
        0 => 'void',
        'sqlite3' => 'sqlite3',
        'query' => 'string',
      ],
    ],
    'sqlite3stmt::bindparam' => [
      'old' => [
        0 => 'bool',
        'param_number' => 'int|string',
        '&param' => 'int|string',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'param' => 'int|string',
        '&var' => 'mixed',
        'type=' => 'int',
      ],
    ],
    'sqlite3stmt::bindvalue' => [
      'old' => [
        0 => 'bool',
        'param_number' => 'int|string',
        'param' => 'int|string',
        'type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'param' => 'int|string',
        'value' => 'mixed',
        'type=' => 'int',
      ],
    ],
    'sqlite3stmt::getsql' => [
      'old' => [
        0 => 'false|string',
        'expanded=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'expand=' => 'bool',
      ],
    ],
    'sqrt' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'sscanf' => [
      'old' => [
        0 => 'int|list<float|int|null|string>|null',
        'str' => 'string',
        'format' => 'string',
        '&...w vars=' => 'float|int|null|string',
      ],
      'new' => [
        0 => 'int|list<float|int|null|string>|null',
        'string' => 'string',
        'format' => 'string',
        '&...w vars=' => 'float|int|null|string',
      ],
    ],
    'str_getcsv' => [
      'old' => [
        0 => 'non-empty-list<null|string>',
        'string' => 'string',
        'delimiter=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
      'new' => [
        0 => 'non-empty-list<null|string>',
        'string' => 'string',
        'separator=' => 'string',
        'enclosure=' => 'string',
        'escape=' => 'string',
      ],
    ],
    'str_ireplace' => [
      'old' => [
        0 => 'string',
        'search' => 'string',
        'replace' => 'string',
        'subject' => 'string',
        '&w replace_count=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'search' => 'string',
        'replace' => 'string',
        'subject' => 'string',
        '&w count=' => 'int',
      ],
    ],
    'str_pad' => [
      'old' => [
        0 => 'string',
        'input' => 'string',
        'pad_length' => 'int',
        'pad_string=' => 'string',
        'pad_type=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'length' => 'int',
        'pad_string=' => 'string',
        'pad_type=' => 'int',
      ],
    ],
    'str_repeat' => [
      'old' => [
        0 => 'string',
        'input' => 'string',
        'mult' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'times' => 'int',
      ],
    ],
    'str_replace' => [
      'old' => [
        0 => 'string',
        'search' => 'string',
        'replace' => 'string',
        'subject' => 'string',
        '&w replace_count=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'search' => 'string',
        'replace' => 'string',
        'subject' => 'string',
        '&w count=' => 'int',
      ],
    ],
    'str_rot13' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'str_shuffle' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'str_split' => [
      'old' => [
        0 => 'non-empty-list<string>',
        'str' => 'string',
        'split_length=' => 'int<1, max>',
      ],
      'new' => [
        0 => 'non-empty-list<string>',
        'string' => 'string',
        'length=' => 'int<1, max>',
      ],
    ],
    'str_word_count' => [
      'old' => [
        0 => 'array<int, string>|int',
        'str' => 'string',
        'format=' => 'int',
        'charlist=' => 'string',
      ],
      'new' => [
        0 => 'array<int, string>|int',
        'string' => 'string',
        'format=' => 'int',
        'characters=' => 'null|string',
      ],
    ],
    'strcasecmp' => [
      'old' => [
        0 => 'int',
        'str1' => 'string',
        'str2' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'strchr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'int|string',
        'part=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
      ],
    ],
    'strcmp' => [
      'old' => [
        0 => 'int',
        'str1' => 'string',
        'str2' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'strcoll' => [
      'old' => [
        0 => 'int',
        'str1' => 'string',
        'str2' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'strcspn' => [
      'old' => [
        0 => 'int',
        'str' => 'string',
        'mask' => 'string',
        'start=' => 'int',
        'len=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'string' => 'string',
        'characters' => 'string',
        'offset=' => 'int',
        'length=' => 'int|null',
      ],
    ],
    'stream_context_create' => [
      'old' => [
        0 => 'resource',
        'options=' => 'array<array-key, mixed>',
        'params=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'resource',
        'options=' => 'array<array-key, mixed>|null',
        'params=' => 'array<array-key, mixed>|null',
      ],
    ],
    'stream_context_get_default' => [
      'old' => [
        0 => 'resource',
        'options=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'resource',
        'options=' => 'array<array-key, mixed>|null',
      ],
    ],
    'stream_context_get_params' => [
      'old' => [
        0 => 'array{notification: string, options: array<array-key, mixed>}',
        'stream_or_context' => 'resource',
      ],
      'new' => [
        0 => 'array{notification: string, options: array<array-key, mixed>}',
        'context' => 'resource',
      ],
    ],
    'stream_context_set_option' => [
      'old' => [
        0 => 'bool',
        'stream_or_context' => 'mixed',
        'wrappername' => 'string',
        'optionname=' => 'string',
        'value=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'context' => 'mixed',
        'wrapper_or_options' => 'string',
        'option_name=' => 'null|string',
        'value=' => 'mixed',
      ],
    ],
    'stream_context_set_params' => [
      'old' => [
        0 => 'bool',
        'stream_or_context' => 'resource',
        'options' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'context' => 'resource',
        'params' => 'array<array-key, mixed>',
      ],
    ],
    'stream_copy_to_stream' => [
      'old' => [
        0 => 'false|int',
        'source' => 'resource',
        'dest' => 'resource',
        'maxlen=' => 'int',
        'pos=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'from' => 'resource',
        'to' => 'resource',
        'length=' => 'int|null',
        'offset=' => 'int',
      ],
    ],
    'stream_filter_append' => [
      'old' => [
        0 => 'false|resource',
        'stream' => 'resource',
        'filtername' => 'string',
        'read_write=' => 'int',
        'filterparams=' => 'mixed',
      ],
      'new' => [
        0 => 'false|resource',
        'stream' => 'resource',
        'filter_name' => 'string',
        'mode=' => 'int',
        'params=' => 'mixed',
      ],
    ],
    'stream_filter_prepend' => [
      'old' => [
        0 => 'false|resource',
        'stream' => 'resource',
        'filtername' => 'string',
        'read_write=' => 'int',
        'filterparams=' => 'mixed',
      ],
      'new' => [
        0 => 'false|resource',
        'stream' => 'resource',
        'filter_name' => 'string',
        'mode=' => 'int',
        'params=' => 'mixed',
      ],
    ],
    'stream_filter_register' => [
      'old' => [
        0 => 'bool',
        'filtername' => 'string',
        'classname' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'filter_name' => 'string',
        'class' => 'string',
      ],
    ],
    'stream_get_contents' => [
      'old' => [
        0 => 'false|string',
        'source' => 'resource',
        'maxlen=' => 'int',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'stream' => 'resource',
        'length=' => 'int|null',
        'offset=' => 'int',
      ],
    ],
    'stream_get_line' => [
      'old' => [
        0 => 'false|string',
        'stream' => 'resource',
        'maxlen' => 'int',
        'ending=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'stream' => 'resource',
        'length' => 'int',
        'ending=' => 'string',
      ],
    ],
    'stream_get_meta_data' => [
      'old' => [
        0 => 'array{base64?: bool, blocked?: bool, charset?: string, crypto?: array{cipher_bits: int, cipher_name: string, cipher_version: string, protocol: string}, eof?: bool, mediatype?: string, mode: string, seekable: bool, stream_type: string, timed_out?: bool, unread_bytes: int, uri?: string, wrapper_data?: mixed, wrapper_type?: string}',
        'fp' => 'resource',
      ],
      'new' => [
        0 => 'array{base64?: bool, blocked?: bool, charset?: string, crypto?: array{cipher_bits: int, cipher_name: string, cipher_version: string, protocol: string}, eof?: bool, mediatype?: string, mode: string, seekable: bool, stream_type: string, timed_out?: bool, unread_bytes: int, uri?: string, wrapper_data?: mixed, wrapper_type?: string}',
        'stream' => 'resource',
      ],
    ],
    'stream_register_wrapper' => [
      'old' => [
        0 => 'bool',
        'protocol' => 'string',
        'classname' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'protocol' => 'string',
        'class' => 'string',
        'flags=' => 'int',
      ],
    ],
    'stream_select' => [
      'old' => [
        0 => 'false|int',
        '&read_streams' => 'array<array-key, resource>|null',
        '&write_streams' => 'array<array-key, resource>|null',
        '&except_streams' => 'array<array-key, resource>|null',
        'tv_sec' => 'int|null',
        'tv_usec=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        '&read' => 'array<array-key, resource>|null',
        '&write' => 'array<array-key, resource>|null',
        '&except' => 'array<array-key, resource>|null',
        'seconds' => 'int|null',
        'microseconds=' => 'int',
      ],
    ],
    'stream_set_blocking' => [
      'old' => [
        0 => 'bool',
        'socket' => 'resource',
        'mode' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
        'enable' => 'bool',
      ],
    ],
    'stream_set_chunk_size' => [
      'old' => [
        0 => 'false|int',
        'fp' => 'resource',
        'chunk_size' => 'int',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
        'size' => 'int',
      ],
    ],
    'stream_set_read_buffer' => [
      'old' => [
        0 => 'int',
        'fp' => 'resource',
        'buffer' => 'int',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
        'size' => 'int',
      ],
    ],
    'stream_set_write_buffer' => [
      'old' => [
        0 => 'int',
        'fp' => 'resource',
        'buffer' => 'int',
      ],
      'new' => [
        0 => 'int',
        'stream' => 'resource',
        'size' => 'int',
      ],
    ],
    'stream_socket_accept' => [
      'old' => [
        0 => 'false|resource',
        'serverstream' => 'resource',
        'timeout=' => 'float',
        '&w peername=' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'socket' => 'resource',
        'timeout=' => 'float|null',
        '&w peer_name=' => 'string',
      ],
    ],
    'stream_socket_client' => [
      'old' => [
        0 => 'false|resource',
        'remoteaddress' => 'string',
        '&w errcode=' => 'int',
        '&w errstring=' => 'string',
        'timeout=' => 'float',
        'flags=' => 'int',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'address' => 'string',
        '&w error_code=' => 'int',
        '&w error_message=' => 'string',
        'timeout=' => 'float|null',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'stream_socket_enable_crypto' => [
      'old' => [
        0 => 'bool|int',
        'stream' => 'resource',
        'enable' => 'bool',
        'cryptokind=' => 'int|null',
        'sessionstream=' => 'resource',
      ],
      'new' => [
        0 => 'bool|int',
        'stream' => 'resource',
        'enable' => 'bool',
        'crypto_method=' => 'int|null',
        'session_stream=' => 'null|resource',
      ],
    ],
    'stream_socket_get_name' => [
      'old' => [
        0 => 'false|string',
        'stream' => 'resource',
        'want_peer' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'socket' => 'resource',
        'remote' => 'bool',
      ],
    ],
    'stream_socket_recvfrom' => [
      'old' => [
        0 => 'false|string',
        'stream' => 'resource',
        'amount' => 'int',
        'flags=' => 'int',
        '&w remote_addr=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'socket' => 'resource',
        'length' => 'int',
        'flags=' => 'int',
        '&w address=' => 'string',
      ],
    ],
    'stream_socket_sendto' => [
      'old' => [
        0 => 'false|int',
        'stream' => 'resource',
        'data' => 'string',
        'flags=' => 'int',
        'target_addr=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'socket' => 'resource',
        'data' => 'string',
        'flags=' => 'int',
        'address=' => 'string',
      ],
    ],
    'stream_socket_server' => [
      'old' => [
        0 => 'false|resource',
        'localaddress' => 'string',
        '&w errcode=' => 'int',
        '&w errstring=' => 'string',
        'flags=' => 'int',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'address' => 'string',
        '&w error_code=' => 'int',
        '&w error_message=' => 'string',
        'flags=' => 'int',
        'context=' => 'null|resource',
      ],
    ],
    'stream_socket_shutdown' => [
      'old' => [
        0 => 'bool',
        'stream' => 'resource',
        'how' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'stream' => 'resource',
        'mode' => 'int',
      ],
    ],
    'stream_wrapper_register' => [
      'old' => [
        0 => 'bool',
        'protocol' => 'string',
        'classname' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'protocol' => 'string',
        'class' => 'string',
        'flags=' => 'int',
      ],
    ],
    'strftime' => [
      'old' => [
        0 => 'false|string',
        'format' => 'string',
        'timestamp=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'format' => 'string',
        'timestamp=' => 'int|null',
      ],
    ],
    'strip_tags' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'allowable_tags=' => 'list<non-empty-string>|string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'allowed_tags=' => 'list<non-empty-string>|null|string',
      ],
    ],
    'stripcslashes' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'stripos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'int|string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
      ],
    ],
    'stripslashes' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'stristr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'int|string',
        'part=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
      ],
    ],
    'strlen' => [
      'old' => [
        0 => 'int<0, max>',
        'str' => 'string',
      ],
      'new' => [
        0 => 'int<0, max>',
        'string' => 'string',
      ],
    ],
    'strnatcasecmp' => [
      'old' => [
        0 => 'int',
        's1' => 'string',
        's2' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'strnatcmp' => [
      'old' => [
        0 => 'int',
        's1' => 'string',
        's2' => 'string',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
      ],
    ],
    'strncasecmp' => [
      'old' => [
        0 => 'int',
        'str1' => 'string',
        'str2' => 'string',
        'len' => 'int',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
        'length' => 'int',
      ],
    ],
    'strncmp' => [
      'old' => [
        0 => 'int',
        'str1' => 'string',
        'str2' => 'string',
        'len' => 'int',
      ],
      'new' => [
        0 => 'int',
        'string1' => 'string',
        'string2' => 'string',
        'length' => 'int',
      ],
    ],
    'strpbrk' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'char_list' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'characters' => 'string',
      ],
    ],
    'strpos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'int|string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
      ],
    ],
    'strrchr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'int|string',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
      ],
    ],
    'strrev' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'strripos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'int|string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
      ],
    ],
    'strrpos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'int|string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
      ],
    ],
    'strspn' => [
      'old' => [
        0 => 'int',
        'str' => 'string',
        'mask' => 'string',
        'start=' => 'int',
        'len=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'string' => 'string',
        'characters' => 'string',
        'offset=' => 'int',
        'length=' => 'int|null',
      ],
    ],
    'strstr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'int|string',
        'part=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'before_needle=' => 'bool',
      ],
    ],
    'strtok' => [
      'old' => [
        0 => 'false|non-empty-string',
        'str' => 'string',
        'token=' => 'string',
      ],
      'new' => [
        0 => 'false|non-empty-string',
        'string' => 'string',
        'token=' => 'null|string',
      ],
    ],
    'strtolower' => [
      'old' => [
        0 => 'lowercase-string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'lowercase-string',
        'string' => 'string',
      ],
    ],
    'strtotime' => [
      'old' => [
        0 => 'false|int',
        'time' => 'string',
        'now=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'datetime' => 'string',
        'baseTimestamp=' => 'int|null',
      ],
    ],
    'strtoupper' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'strtr' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'from' => 'string',
        'to=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'from' => 'string',
        'to=' => 'null|string',
      ],
    ],
    'strval' => [
      'old' => [
        0 => 'string',
        'var' => 'mixed',
      ],
      'new' => [
        0 => 'string',
        'value' => 'mixed',
      ],
    ],
    'substr' => [
      'old' => [
        0 => 'false|string',
        'str' => 'string',
        'start' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'offset' => 'int',
        'length=' => 'int|null',
      ],
    ],
    'substr_compare' => [
      'old' => [
        0 => 'false|int',
        'main_str' => 'string',
        'str' => 'string',
        'offset' => 'int',
        'length=' => 'int',
        'case_sensitivity=' => 'bool',
      ],
      'new' => [
        0 => 'int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset' => 'int',
        'length=' => 'int|null',
        'case_insensitive=' => 'bool',
      ],
    ],
    'substr_count' => [
      'old' => [
        0 => 'int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'length=' => 'int|null',
      ],
    ],
    'substr_replace' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'replace' => 'array<array-key, string>|string',
        'start' => 'array<array-key, int>|int',
        'length=' => 'array<array-key, int>|int',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'replace' => 'array<array-key, string>|string',
        'offset' => 'array<array-key, int>|int',
        'length=' => 'array<array-key, int>|int|null',
      ],
    ],
    'substr_replace\'1' => [
      'old' => [
        0 => 'array<array-key, string>',
        'string' => 'array<array-key, string>',
        'replace' => 'array<array-key, string>|string',
        'offset' => 'array<array-key, int>|int',
        'length=' => 'array<array-key, int>|int',
      ],
      'new' => [
        0 => 'array<array-key, string>',
        'string' => 'array<array-key, string>',
        'replace' => 'array<array-key, string>|string',
        'offset' => 'array<array-key, int>|int',
        'length=' => 'array<array-key, int>|int|null',
      ],
    ],
    'swoole\\atomic::cmpset' => [
      'old' => [
        0 => 'int',
        'cmp_value' => 'int',
        'new_value' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'cmp_value' => 'int',
        'new_value' => 'int',
      ],
    ],
    'swoole\\atomic::set' => [
      'old' => [
        0 => 'int',
        'value' => 'int',
      ],
      'new' => [
        0 => 'void',
        'value' => 'int',
      ],
    ],
    'swoole\\client::connect' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'int',
        'sock_flag=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'sock_flag=' => 'int',
      ],
    ],
    'swoole\\client::recv' => [
      'old' => [
        0 => 'void',
        'size=' => 'string',
        'flag=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'size=' => 'int',
        'flag=' => 'int',
      ],
    ],
    'swoole\\client::send' => [
      'old' => [
        0 => 'false|int',
        'data' => 'string',
        'flag=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'data' => 'string',
        'flag=' => 'int',
      ],
    ],
    'swoole\\client::sendfile' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
      ],
    ],
    'swoole\\client::set' => [
      'old' => [
        0 => 'void',
        'settings' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'settings' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\coroutine::create' => [
      'old' => [
        0 => 'ReturnType',
        'func' => 'callable[impure]',
        '...params=' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'func' => 'callable[impure]',
        '...param=' => 'mixed',
      ],
    ],
    'swoole\\coroutine::getuid' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'int',
      ],
    ],
    'swoole\\coroutine::resume' => [
      'old' => [
        0 => 'ReturnType',
        'cid' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'cid' => 'int',
      ],
    ],
    'swoole\\coroutine::suspend' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\coroutine\\client::close' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\coroutine\\client::connect' => [
      'old' => [
        0 => 'ReturnType',
        'host' => 'mixed',
        'port=' => 'mixed',
        'timeout=' => 'mixed',
        'sock_flag=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'host' => 'string',
        'port=' => 'int',
        'timeout=' => 'float',
        'sock_flag=' => 'int',
      ],
    ],
    'swoole\\coroutine\\client::getpeername' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
      ],
    ],
    'swoole\\coroutine\\client::getsockname' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
      ],
    ],
    'swoole\\coroutine\\client::isconnected' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\coroutine\\client::recv' => [
      'old' => [
        0 => 'ReturnType',
        'timeout=' => 'mixed',
      ],
      'new' => [
        0 => 'false|string',
        'timeout=' => 'float',
      ],
    ],
    'swoole\\coroutine\\client::send' => [
      'old' => [
        0 => 'ReturnType',
        'data' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'data' => 'string',
        'timeout=' => 'float',
      ],
    ],
    'swoole\\coroutine\\client::sendfile' => [
      'old' => [
        0 => 'ReturnType',
        'filename' => 'mixed',
        'offset=' => 'mixed',
        'length=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
      ],
    ],
    'swoole\\coroutine\\client::sendto' => [
      'old' => [
        0 => 'ReturnType',
        'address' => 'mixed',
        'port' => 'mixed',
        'data' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'address' => 'string',
        'port' => 'int',
        'data' => 'string',
      ],
    ],
    'swoole\\coroutine\\client::set' => [
      'old' => [
        0 => 'ReturnType',
        'settings' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'settings' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\coroutine\\http\\client::addfile' => [
      'old' => [
        0 => 'ReturnType',
        'path' => 'mixed',
        'name' => 'mixed',
        'type=' => 'mixed',
        'filename=' => 'mixed',
        'offset=' => 'mixed',
        'length=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'path' => 'string',
        'name' => 'string',
        'type=' => 'null|string',
        'filename=' => 'null|string',
        'offset=' => 'int',
        'length=' => 'int',
      ],
    ],
    'swoole\\coroutine\\http\\client::close' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\coroutine\\http\\client::execute' => [
      'old' => [
        0 => 'ReturnType',
        'path' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'path' => 'string',
      ],
    ],
    'swoole\\coroutine\\http\\client::get' => [
      'old' => [
        0 => 'ReturnType',
        'path' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'path' => 'string',
      ],
    ],
    'swoole\\coroutine\\http\\client::getdefer' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\coroutine\\http\\client::post' => [
      'old' => [
        0 => 'ReturnType',
        'path' => 'mixed',
        'data' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'path' => 'string',
        'data' => 'mixed',
      ],
    ],
    'swoole\\coroutine\\http\\client::recv' => [
      'old' => [
        0 => 'ReturnType',
        'timeout=' => 'mixed',
      ],
      'new' => [
        0 => 'Swoole\\WebSocket\\Frame|bool',
        'timeout=' => 'float',
      ],
    ],
    'swoole\\coroutine\\http\\client::set' => [
      'old' => [
        0 => 'ReturnType',
        'settings' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'settings' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\coroutine\\http\\client::setcookies' => [
      'old' => [
        0 => 'ReturnType',
        'cookies' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'cookies' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\coroutine\\http\\client::setdata' => [
      'old' => [
        0 => 'ReturnType',
        'data' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'array<array-key, mixed>|string',
      ],
    ],
    'swoole\\coroutine\\http\\client::setdefer' => [
      'old' => [
        0 => 'ReturnType',
        'defer=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'defer=' => 'bool',
      ],
    ],
    'swoole\\coroutine\\http\\client::setheaders' => [
      'old' => [
        0 => 'ReturnType',
        'headers' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'headers' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\coroutine\\http\\client::setmethod' => [
      'old' => [
        0 => 'ReturnType',
        'method' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'method' => 'string',
      ],
    ],
    'swoole\\event::add' => [
      'old' => [
        0 => 'bool',
        'fd' => 'int',
        'read_callback' => 'callable[impure]|null',
        'write_callback=' => 'callable[impure]|null',
        'events=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'fd' => 'int',
        'read_callback=' => 'callable[impure]|null',
        'write_callback=' => 'callable[impure]|null',
        'events=' => 'int',
      ],
    ],
    'swoole\\event::defer' => [
      'old' => [
        0 => 'void',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'callback' => 'callable[impure]',
      ],
    ],
    'swoole\\event::set' => [
      'old' => [
        0 => 'bool',
        'fd' => 'int',
        'read_callback=' => 'callable[impure]|null',
        'write_callback=' => 'callable[impure]|null',
        'events=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'fd' => 'int',
        'read_callback=' => 'callable[impure]|null',
        'write_callback=' => 'callable[impure]|null',
        'events=' => 'int',
      ],
    ],
    'swoole\\event::write' => [
      'old' => [
        0 => 'void',
        'fd' => 'string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'fd' => 'string',
        'data' => 'string',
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
        'samesite=' => 'mixed',
        'priority=' => 'mixed',
      ],
      'new' => [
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
    ],
    'swoole\\http\\response::end' => [
      'old' => [
        0 => 'void',
        'content=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'content=' => 'null|string',
      ],
    ],
    'swoole\\http\\response::header' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
        'value' => 'string',
        'format=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'string',
        'format=' => 'bool',
      ],
    ],
    'swoole\\http\\response::initheader' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'bool',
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
        'samesite=' => 'mixed',
        'priority=' => 'mixed',
      ],
      'new' => [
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
    ],
    'swoole\\http\\response::sendfile' => [
      'old' => [
        0 => 'ReturnType',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
      ],
    ],
    'swoole\\http\\response::status' => [
      'old' => [
        0 => 'ReturnType',
        'http_code' => 'string',
        'reason=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'http_code' => 'int',
        'reason=' => 'string',
      ],
    ],
    'swoole\\http\\response::write' => [
      'old' => [
        0 => 'void',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'content' => 'string',
      ],
    ],
    'swoole\\http\\server::on' => [
      'old' => [
        0 => 'void',
        'event_name' => 'string',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'event_name' => 'string',
        'callback' => 'callable[impure]',
      ],
    ],
    'swoole\\http\\server::start' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\lock::lock' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\lock::lock_read' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\lock::trylock' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\lock::trylock_read' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\lock::unlock' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\process::alarm' => [
      'old' => [
        0 => 'void',
        'usec' => 'int',
        'type=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'usec' => 'int',
        'type=' => 'int',
      ],
    ],
    'swoole\\process::close' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
        'which=' => 'int',
      ],
    ],
    'swoole\\process::daemon' => [
      'old' => [
        0 => 'void',
        'nochdir=' => 'bool',
        'noclose=' => 'bool',
        'pipes=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'nochdir=' => 'bool',
        'noclose=' => 'bool',
        'pipes=' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\process::exec' => [
      'old' => [
        0 => 'ReturnType',
        'exec_file' => 'string',
        'args' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'exec_file' => 'string',
        'args' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\process::exit' => [
      'old' => [
        0 => 'void',
        'exit_code=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'exit_code=' => 'int',
      ],
    ],
    'swoole\\process::freequeue' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\process::kill' => [
      'old' => [
        0 => 'void',
        'pid' => 'int',
        'signal_no=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'pid' => 'int',
        'signal_no=' => 'int',
      ],
    ],
    'swoole\\process::name' => [
      'old' => [
        0 => 'void',
        'process_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'process_name' => 'string',
      ],
    ],
    'swoole\\process::pop' => [
      'old' => [
        0 => 'mixed',
        'size=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'size=' => 'int',
      ],
    ],
    'swoole\\process::signal' => [
      'old' => [
        0 => 'void',
        'signal_no' => 'string',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'signal_no' => 'int',
        'callback=' => 'callable[impure]|null',
      ],
    ],
    'swoole\\process::start' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool|int',
      ],
    ],
    'swoole\\process::usequeue' => [
      'old' => [
        0 => 'bool',
        'key=' => 'int',
        'mode=' => 'int',
        'capacity=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'key=' => 'int',
        'mode=' => 'int',
        'capacity=' => 'int',
      ],
    ],
    'swoole\\redis\\server::format' => [
      'old' => [
        0 => 'ReturnType',
        'type' => 'string',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'type' => 'int',
        'value=' => 'string',
      ],
    ],
    'swoole\\redis\\server::sethandler' => [
      'old' => [
        0 => 'ReturnType',
        'command' => 'string',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'command' => 'string',
        'callback' => 'callable[impure]',
      ],
    ],
    'swoole\\redis\\server::start' => [
      'old' => [
        0 => 'ReturnType',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\server::addlistener' => [
      'old' => [
        0 => 'void',
        'host' => 'string',
        'port' => 'int',
        'sock_type' => 'string',
      ],
      'new' => [
        0 => 'Swoole\\Server\\Port|false',
        'host' => 'string',
        'port' => 'int',
        'sock_type' => 'int',
      ],
    ],
    'swoole\\server::addprocess' => [
      'old' => [
        0 => 'bool',
        'process' => 'swoole_process',
      ],
      'new' => [
        0 => 'int',
        'process' => 'Swoole\\Process',
      ],
    ],
    'swoole\\server::connection_info' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'fd' => 'int',
        'reactor_id=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'fd' => 'int',
        'reactor_id=' => 'int',
        'ignoreError=' => 'bool',
      ],
    ],
    'swoole\\server::connection_list' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'start_fd' => 'int',
        'find_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'start_fd=' => 'int',
        'find_count=' => 'int',
      ],
    ],
    'swoole\\server::finish' => [
      'old' => [
        0 => 'void',
        'data' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
      ],
    ],
    'swoole\\server::getclientinfo' => [
      'old' => [
        0 => 'ReturnType',
        'fd' => 'int',
        'reactor_id=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'fd' => 'int',
        'reactor_id=' => 'int',
        'ignoreError=' => 'bool',
      ],
    ],
    'swoole\\server::getclientlist' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'start_fd' => 'int',
        'find_count=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'start_fd=' => 'int',
        'find_count=' => 'int',
      ],
    ],
    'swoole\\server::heartbeat' => [
      'old' => [
        0 => 'mixed',
        'reactor_id' => 'bool',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'ifCloseConnection=' => 'bool',
      ],
    ],
    'swoole\\server::listen' => [
      'old' => [
        0 => 'bool',
        'host' => 'string',
        'port' => 'int',
        'sock_type' => 'string',
      ],
      'new' => [
        0 => 'Swoole\\Server\\Port|false',
        'host' => 'string',
        'port' => 'int',
        'sock_type' => 'int',
      ],
    ],
    'swoole\\server::on' => [
      'old' => [
        0 => 'void',
        'event_name' => 'string',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'event_name' => 'string',
        'callback' => 'callable[impure]',
      ],
    ],
    'swoole\\server::pause' => [
      'old' => [
        0 => 'void',
        'fd' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'fd' => 'int',
      ],
    ],
    'swoole\\server::protect' => [
      'old' => [
        0 => 'void',
        'fd' => 'int',
        'is_protected=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'fd' => 'int',
        'is_protected=' => 'bool',
      ],
    ],
    'swoole\\server::reload' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'only_reload_taskworker=' => 'bool',
      ],
    ],
    'swoole\\server::resume' => [
      'old' => [
        0 => 'void',
        'fd' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'fd' => 'int',
      ],
    ],
    'swoole\\server::send' => [
      'old' => [
        0 => 'bool',
        'fd' => 'int',
        'send_data' => 'string',
        'server_socket=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'fd' => 'int',
        'send_data' => 'string',
        'serverSocket=' => 'int',
      ],
    ],
    'swoole\\server::sendfile' => [
      'old' => [
        0 => 'bool',
        'conn_fd' => 'int',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'conn_fd' => 'int',
        'filename' => 'string',
        'offset=' => 'int',
        'length=' => 'int',
      ],
    ],
    'swoole\\server::sendmessage' => [
      'old' => [
        0 => 'bool',
        'message' => 'int',
        'dst_worker_id' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'message' => 'int',
        'dst_worker_id' => 'int',
      ],
    ],
    'swoole\\server::sendto' => [
      'old' => [
        0 => 'bool',
        'ip' => 'string',
        'port' => 'int',
        'send_data' => 'string',
        'server_socket=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'ip' => 'string',
        'port' => 'int',
        'send_data' => 'string',
        'server_socket=' => 'int',
      ],
    ],
    'swoole\\server::set' => [
      'old' => [
        0 => 'ReturnType',
        'settings' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'settings' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\server::shutdown' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\server::start' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\server::stop' => [
      'old' => [
        0 => 'bool',
        'worker_id=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'workerId=' => 'int',
        'waitEvent=' => 'bool',
      ],
    ],
    'swoole\\server::task' => [
      'old' => [
        0 => 'mixed',
        'data' => 'string',
        'task_worker_index=' => 'int',
        'finish_callback=' => 'callable[impure]|null',
      ],
      'new' => [
        0 => 'false|int',
        'data' => 'string',
        'taskWorkerIndex=' => 'int',
        'finishCallback=' => 'callable[impure]|null',
      ],
    ],
    'swoole\\server::taskwait' => [
      'old' => [
        0 => 'void',
        'data' => 'string',
        'timeout=' => 'float',
        'task_worker_index=' => 'int',
      ],
      'new' => [
        0 => 'void',
        'data' => 'string',
        'timeout=' => 'float',
        'taskWorkerIndex=' => 'int',
      ],
    ],
    'swoole\\server::taskwaitmulti' => [
      'old' => [
        0 => 'void',
        'tasks' => 'array<array-key, mixed>',
        'timeout=' => 'float',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'tasks' => 'array<array-key, mixed>',
        'timeout=' => 'float',
      ],
    ],
    'swoole\\server\\port::on' => [
      'old' => [
        0 => 'ReturnType',
        'event_name' => 'string',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'event_name' => 'string',
        'callback' => 'callable[impure]',
      ],
    ],
    'swoole\\table::column' => [
      'old' => [
        0 => 'ReturnType',
        'name' => 'string',
        'type' => 'string',
        'size=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'type' => 'int',
        'size=' => 'int',
      ],
    ],
    'swoole\\table::create' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\table::decr' => [
      'old' => [
        0 => 'false|float|int',
        'key' => 'string',
        'column' => 'string',
        'decrby=' => 'int',
      ],
      'new' => [
        0 => 'float|int',
        'key' => 'string',
        'column' => 'string',
        'incrby=' => 'int',
      ],
    ],
    'swoole\\table::del' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
      ],
    ],
    'swoole\\table::destroy' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'bool',
      ],
    ],
    'swoole\\table::get' => [
      'old' => [
        0 => 'array<array-key, mixed>|false|float|int|string',
        'key' => 'string',
        'field=' => 'string',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false|float|int|string',
        'key' => 'string',
        'field=' => 'null|string',
      ],
    ],
    'swoole\\table::incr' => [
      'old' => [
        0 => 'false|float|int',
        'key' => 'string',
        'column' => 'string',
        'incrby=' => 'int',
      ],
      'new' => [
        0 => 'float|int',
        'key' => 'string',
        'column' => 'string',
        'incrby=' => 'int',
      ],
    ],
    'swoole\\table::set' => [
      'old' => [
        0 => 'void',
        'key' => 'string',
        'value' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'key' => 'string',
        'value' => 'array<array-key, mixed>',
      ],
    ],
    'swoole\\timer::after' => [
      'old' => [
        0 => 'void',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        '...params=' => 'mixed',
      ],
      'new' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        '...params=' => 'mixed',
      ],
    ],
    'swoole\\timer::clear' => [
      'old' => [
        0 => 'void',
        'timer_id' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'timer_id' => 'int',
      ],
    ],
    'swoole\\timer::tick' => [
      'old' => [
        0 => 'void',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        '...params=' => 'string',
      ],
      'new' => [
        0 => 'false|int',
        'ms' => 'int',
        'callback' => 'callable[impure]',
        '...params=' => 'string',
      ],
    ],
    'swoole\\websocket\\server::on' => [
      'old' => [
        0 => 'ReturnType',
        'event_name' => 'string',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'bool',
        'event_name' => 'string',
        'callback' => 'callable[impure]',
      ],
    ],
    'swoole\\websocket\\server::pack' => [
      'old' => [
        0 => 'binary',
        'data' => 'string',
        'opcode=' => 'string',
        'flags=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'data' => 'string',
        'opcode=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'swoole\\websocket\\server::push' => [
      'old' => [
        0 => 'void',
        'fd' => 'string',
        'data' => 'string',
        'opcode=' => 'string',
        'flags=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'fd' => 'int',
        'data' => 'string',
        'opcode=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'swoole\\websocket\\server::unpack' => [
      'old' => [
        0 => 'false|string',
        'data' => 'binary',
      ],
      'new' => [
        0 => 'Swoole\\WebSocket\\Frame',
        'data' => 'string',
      ],
    ],
    'swoole_event_add' => [
      'old' => [
        0 => 'false|int',
        'fd' => 'int',
        'read_callback' => 'callable[impure]|null',
        'write_callback=' => 'callable[impure]|null',
        'events=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'fd' => 'int',
        'read_callback=' => 'callable[impure]|null',
        'write_callback=' => 'callable[impure]|null',
        'events=' => 'int',
      ],
    ],
    'swoole_set_process_name' => [
      'old' => [
        0 => 'void',
        'process_name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'process_name' => 'string',
      ],
    ],
    'system' => [
      'old' => [
        0 => 'false|string',
        'command' => 'string',
        '&w return_value=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'command' => 'string',
        '&w result_code=' => 'int',
      ],
    ],
    'tan' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'tanh' => [
      'old' => [
        0 => 'float',
        'number' => 'float',
      ],
      'new' => [
        0 => 'float',
        'num' => 'float',
      ],
    ],
    'tempnam' => [
      'old' => [
        0 => 'false|string',
        'dir' => 'string',
        'prefix' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'directory' => 'string',
        'prefix' => 'string',
      ],
    ],
    'tidy::__construct' => [
      'old' => [
        0 => 'void',
        'filename=' => 'string',
        'config_file=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
        'use_include_path=' => 'bool',
      ],
      'new' => [
        0 => 'void',
        'filename=' => 'null|string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
        'useIncludePath=' => 'bool',
      ],
    ],
    'tidy::getoptdoc' => [
      'old' => [
        0 => 'false|string',
        'optname' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'option' => 'string',
      ],
    ],
    'tidy::parsefile' => [
      'old' => [
        0 => 'bool',
        'file' => 'string',
        'config_options=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
        'use_include_path=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
        'useIncludePath=' => 'bool',
      ],
    ],
    'tidy::parsestring' => [
      'old' => [
        0 => 'bool',
        'input' => 'string',
        'config_options=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'string' => 'string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
      ],
    ],
    'tidy::repairfile' => [
      'old' => [
        0 => 'false|string',
        'filename' => 'string',
        'config_file=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
        'use_include_path=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'filename' => 'string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
        'useIncludePath=' => 'bool',
      ],
    ],
    'tidy::repairstring' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'config_file=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
      ],
    ],
    'tidy_access_count' => [
      'old' => [
        0 => 'int',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'int',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_clean_repair' => [
      'old' => [
        0 => 'bool',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'bool',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_config_count' => [
      'old' => [
        0 => 'int',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'int',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_diagnose' => [
      'old' => [
        0 => 'bool',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'bool',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_error_count' => [
      'old' => [
        0 => 'int',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'int',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_get_config' => [
      'old' => [
        0 => 'array<array-key, mixed>',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_get_error_buffer' => [
      'old' => [
        0 => 'false|string',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'false|string',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_get_head' => [
      'old' => [
        0 => 'null|tidyNode',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'null|tidyNode',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_get_html' => [
      'old' => [
        0 => 'null|tidyNode',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'null|tidyNode',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_get_html_ver' => [
      'old' => [
        0 => 'int',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'int',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_get_opt_doc' => [
      'old' => [
        0 => 'false|string',
        'resource' => 'tidy',
        'optname' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'tidy' => 'tidy',
        'option' => 'string',
      ],
    ],
    'tidy_get_output' => [
      'old' => [
        0 => 'string',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'string',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_get_root' => [
      'old' => [
        0 => 'null|tidyNode',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'null|tidyNode',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_get_status' => [
      'old' => [
        0 => 'int',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'int',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_getopt' => [
      'old' => [
        0 => 'bool|int|string',
        'object' => 'tidy',
        'option' => 'string',
      ],
      'new' => [
        0 => 'bool|int|string',
        'tidy' => 'tidy',
        'option' => 'string',
      ],
    ],
    'tidy_is_xhtml' => [
      'old' => [
        0 => 'bool',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'bool',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_is_xml' => [
      'old' => [
        0 => 'bool',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'bool',
        'tidy' => 'tidy',
      ],
    ],
    'tidy_parse_file' => [
      'old' => [
        0 => 'false|tidy',
        'file' => 'string',
        'config_options=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
        'use_include_path=' => 'bool',
      ],
      'new' => [
        0 => 'false|tidy',
        'filename' => 'string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
        'useIncludePath=' => 'bool',
      ],
    ],
    'tidy_parse_string' => [
      'old' => [
        0 => 'false|tidy',
        'input' => 'string',
        'config_options=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|tidy',
        'string' => 'string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
      ],
    ],
    'tidy_repair_file' => [
      'old' => [
        0 => 'false|string',
        'filename' => 'string',
        'config_file=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
        'use_include_path=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'filename' => 'string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
        'useIncludePath=' => 'bool',
      ],
    ],
    'tidy_repair_string' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'config_file=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'config=' => 'array<array-key, mixed>|null|string',
        'encoding=' => 'null|string',
      ],
    ],
    'tidy_warning_count' => [
      'old' => [
        0 => 'int',
        'object' => 'tidy',
      ],
      'new' => [
        0 => 'int',
        'tidy' => 'tidy',
      ],
    ],
    'timezone_identifiers_list' => [
      'old' => [
        0 => 'false|list<string>',
        'what=' => 'int',
        'country=' => 'null|string',
      ],
      'new' => [
        0 => 'list<string>',
        'timezoneGroup=' => 'int',
        'countryCode=' => 'null|string',
      ],
    ],
    'timezone_name_from_abbr' => [
      'old' => [
        0 => 'false|string',
        'abbr' => 'string',
        'gmtoffset=' => 'int',
        'isdst=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'abbr' => 'string',
        'utcOffset=' => 'int',
        'isDST=' => 'int',
      ],
    ],
    'timezone_offset_get' => [
      'old' => [
        0 => 'false|int',
        'object' => 'DateTimeZone',
        'datetime' => 'DateTimeInterface',
      ],
      'new' => [
        0 => 'int',
        'object' => 'DateTimeZone',
        'datetime' => 'DateTimeInterface',
      ],
    ],
    'timezone_transitions_get' => [
      'old' => [
        0 => 'false|list<array{abbr: string, isdst: bool, offset: int, time: string, ts: int}>',
        'object' => 'DateTimeZone',
        'timestamp_begin=' => 'int',
        'timestamp_end=' => 'int',
      ],
      'new' => [
        0 => 'false|list<array{abbr: string, isdst: bool, offset: int, time: string, ts: int}>',
        'object' => 'DateTimeZone',
        'timestampBegin=' => 'int',
        'timestampEnd=' => 'int',
      ],
    ],
    'token_get_all' => [
      'old' => [
        0 => 'list<array{0: int, 1: string, 2: int}|string>',
        'source' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'list<array{0: int, 1: string, 2: int}|string>',
        'code' => 'string',
        'flags=' => 'int',
      ],
    ],
    'token_name' => [
      'old' => [
        0 => 'string',
        'token' => 'int',
      ],
      'new' => [
        0 => 'string',
        'id' => 'int',
      ],
    ],
    'touch' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'time=' => 'int',
        'atime=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'mtime=' => 'int|null',
        'atime=' => 'int|null',
      ],
    ],
    'trait_exists' => [
      'old' => [
        0 => 'bool',
        'traitname' => 'string',
        'autoload=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'trait' => 'string',
        'autoload=' => 'bool',
      ],
    ],
    'transliterator::transliterate' => [
      'old' => [
        0 => 'false|string',
        'subject' => 'string',
        'start=' => 'int',
        'end=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'start=' => 'int',
        'end=' => 'int',
      ],
    ],
    'transliterator_create_inverse' => [
      'old' => [
        0 => 'Transliterator|null',
        'orig_trans' => 'Transliterator',
      ],
      'new' => [
        0 => 'Transliterator|null',
        'transliterator' => 'Transliterator',
      ],
    ],
    'transliterator_get_error_code' => [
      'old' => [
        0 => 'int',
        'trans' => 'Transliterator',
      ],
      'new' => [
        0 => 'int',
        'transliterator' => 'Transliterator',
      ],
    ],
    'transliterator_get_error_message' => [
      'old' => [
        0 => 'string',
        'trans' => 'Transliterator',
      ],
      'new' => [
        0 => 'string',
        'transliterator' => 'Transliterator',
      ],
    ],
    'transliterator_transliterate' => [
      'old' => [
        0 => 'false|string',
        'trans' => 'Transliterator|string',
        'subject' => 'string',
        'start=' => 'int',
        'end=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'transliterator' => 'Transliterator|string',
        'string' => 'string',
        'start=' => 'int',
        'end=' => 'int',
      ],
    ],
    'trigger_error' => [
      'old' => [
        0 => 'bool',
        'message' => 'string',
        'error_type=' => '256|512|1024|16384',
      ],
      'new' => [
        0 => 'bool',
        'message' => 'string',
        'error_level=' => '256|512|1024|16384',
      ],
    ],
    'trim' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'character_mask=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'characters=' => 'string',
      ],
    ],
    'uasort' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'ucfirst' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'uconverter::reasontext' => [
      'old' => [
        0 => 'string',
        'reason=' => 'int',
      ],
      'new' => [
        0 => 'string',
        'reason' => 'int',
      ],
    ],
    'ucwords' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'delimiters=' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'separators=' => 'string',
      ],
    ],
    'uksort' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'umask' => [
      'old' => [
        0 => 'int',
        'mask=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'mask=' => 'int|null',
      ],
    ],
    'unixtojd' => [
      'old' => [
        0 => 'false|int',
        'timestamp=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'timestamp=' => 'int|null',
      ],
    ],
    'unpack' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'format' => 'string',
        'input' => 'string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'format' => 'string',
        'string' => 'string',
        'offset=' => 'int',
      ],
    ],
    'unregister_tick_function' => [
      'old' => [
        0 => 'void',
        'function_name' => 'callable[impure]',
      ],
      'new' => [
        0 => 'void',
        'callback' => 'callable[impure]',
      ],
    ],
    'unserialize' => [
      'old' => [
        0 => 'mixed',
        'variable_representation' => 'string',
        'allowed_classes=' => 'array{allowed_classes?: array<array-key, class-string>|bool, max_depth?: int}',
      ],
      'new' => [
        0 => 'mixed',
        'data' => 'string',
        'options=' => 'array{allowed_classes?: array<array-key, class-string>|bool, max_depth?: int}',
      ],
    ],
    'urldecode' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'urlencode' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'use_soap_error_handler' => [
      'old' => [
        0 => 'bool',
        'handler=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'enable=' => 'bool',
      ],
    ],
    'user_error' => [
      'old' => [
        0 => 'bool',
        'message' => 'string',
        'error_type=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'message' => 'string',
        'error_level=' => 'int',
      ],
    ],
    'usleep' => [
      'old' => [
        0 => 'void',
        'micro_seconds' => 'int<0, max>',
      ],
      'new' => [
        0 => 'void',
        'microseconds' => 'int<0, max>',
      ],
    ],
    'usort' => [
      'old' => [
        0 => 'true',
        '&arg' => 'array<array-key, mixed>',
        'cmp_function' => 'callable[impure](mixed, mixed):int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        'callback' => 'callable[impure](mixed, mixed):int',
      ],
    ],
    'utf8_decode' => [
      'old' => [
        0 => 'string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'utf8_encode' => [
      'old' => [
        0 => 'string',
        'data' => 'string',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
      ],
    ],
    'var_dump' => [
      'old' => [
        0 => 'void',
        '...vars' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'value' => 'mixed',
        '...values=' => 'mixed',
      ],
    ],
    'var_export' => [
      'old' => [
        0 => 'null|string',
        'var' => 'mixed',
        'return=' => 'bool',
      ],
      'new' => [
        0 => 'null|string',
        'value' => 'mixed',
        'return=' => 'bool',
      ],
    ],
    'version_compare' => [
      'old' => [
        0 => 'bool',
        'ver1' => 'string',
        'ver2' => 'string',
        'oper' => '\'!=\'|\'<\'|\'<=\'|\'<>\'|\'=\'|\'==\'|\'>\'|\'>=\'|\'eq\'|\'ge\'|\'gt\'|\'le\'|\'lt\'|\'ne\'',
      ],
      'new' => [
        0 => 'bool',
        'version1' => 'string',
        'version2' => 'string',
        'operator' => '\'!=\'|\'<\'|\'<=\'|\'<>\'|\'=\'|\'==\'|\'>\'|\'>=\'|\'eq\'|\'ge\'|\'gt\'|\'le\'|\'lt\'|\'ne\'|null',
      ],
    ],
    'vfprintf' => [
      'old' => [
        0 => 'int<0, max>',
        'stream' => 'resource',
        'format' => 'string',
        'args' => 'array<array-key, float|int|string>',
      ],
      'new' => [
        0 => 'int<0, max>',
        'stream' => 'resource',
        'format' => 'string',
        'values' => 'array<array-key, float|int|string>',
      ],
    ],
    'vprintf' => [
      'old' => [
        0 => 'int<0, max>',
        'format' => 'string',
        'args' => 'array<array-key, float|int|string>',
      ],
      'new' => [
        0 => 'int<0, max>',
        'format' => 'string',
        'values' => 'array<array-key, float|int|string>',
      ],
    ],
    'vsprintf' => [
      'old' => [
        0 => 'string',
        'format' => 'string',
        'args' => 'array<array-key, float|int|string>',
      ],
      'new' => [
        0 => 'string',
        'format' => 'string',
        'values' => 'array<array-key, float|int|string>',
      ],
    ],
    'wordwrap' => [
      'old' => [
        0 => 'string',
        'str' => 'string',
        'width=' => 'int',
        'break=' => 'string',
        'cut=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'string' => 'string',
        'width=' => 'int',
        'break=' => 'string',
        'cut_long_words=' => 'bool',
      ],
    ],
    'xml_error_string' => [
      'old' => [
        0 => 'null|string',
        'code' => 'int',
      ],
      'new' => [
        0 => 'null|string',
        'error_code' => 'int',
      ],
    ],
    'xml_get_current_byte_index' => [
      'old' => [
        0 => 'false|int',
        'parser' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'parser' => 'XMLParser',
      ],
    ],
    'xml_get_current_column_number' => [
      'old' => [
        0 => 'false|int',
        'parser' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'parser' => 'XMLParser',
      ],
    ],
    'xml_get_current_line_number' => [
      'old' => [
        0 => 'false|int',
        'parser' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'parser' => 'XMLParser',
      ],
    ],
    'xml_get_error_code' => [
      'old' => [
        0 => 'false|int',
        'parser' => 'resource',
      ],
      'new' => [
        0 => 'int',
        'parser' => 'XMLParser',
      ],
    ],
    'xml_parse' => [
      'old' => [
        0 => 'int',
        'parser' => 'resource',
        'data' => 'string',
        'isfinal=' => 'bool',
      ],
      'new' => [
        0 => 'int',
        'parser' => 'XMLParser',
        'data' => 'string',
        'is_final=' => 'bool',
      ],
    ],
    'xml_parse_into_struct' => [
      'old' => [
        0 => 'false|int',
        'parser' => 'resource',
        'data' => 'string',
        '&w values' => 'array<array-key, mixed>',
        '&w index=' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'int',
        'parser' => 'XMLParser',
        'data' => 'string',
        '&w values' => 'array<array-key, mixed>',
        '&w index=' => 'array<array-key, mixed>',
      ],
    ],
    'xml_parser_create' => [
      'old' => [
        0 => 'false|resource',
        'encoding=' => 'string',
      ],
      'new' => [
        0 => 'XMLParser',
        'encoding=' => 'null|string',
      ],
    ],
    'xml_parser_create_ns' => [
      'old' => [
        0 => 'false|resource',
        'encoding=' => 'string',
        'sep=' => 'string',
      ],
      'new' => [
        0 => 'XMLParser',
        'encoding=' => 'null|string',
        'separator=' => 'string',
      ],
    ],
    'xml_parser_free' => [
      'old' => [
        0 => 'bool',
        'parser' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'parser' => 'XMLParser',
      ],
    ],
    'xml_parser_get_option' => [
      'old' => [
        0 => 'int|string',
        'parser' => 'resource',
        'option' => 'int',
      ],
      'new' => [
        0 => 'int|string',
        'parser' => 'XMLParser',
        'option' => 'int',
      ],
    ],
    'xml_parser_set_option' => [
      'old' => [
        0 => 'bool',
        'parser' => 'resource',
        'option' => 'int',
        'value' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'parser' => 'XMLParser',
        'option' => 'int',
        'value' => 'mixed',
      ],
    ],
    'xml_set_character_data_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'hdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
    ],
    'xml_set_default_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'hdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
    ],
    'xml_set_element_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'shdl' => 'callable[impure]',
        'ehdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'start_handler' => 'callable[impure]',
        'end_handler' => 'callable[impure]',
      ],
    ],
    'xml_set_end_namespace_decl_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'hdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
    ],
    'xml_set_external_entity_ref_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'hdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
    ],
    'xml_set_notation_decl_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'hdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
    ],
    'xml_set_object' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'obj' => 'object',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'object' => 'object',
      ],
    ],
    'xml_set_processing_instruction_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'hdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
    ],
    'xml_set_start_namespace_decl_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'hdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
    ],
    'xml_set_unparsed_entity_decl_handler' => [
      'old' => [
        0 => 'true',
        'parser' => 'resource',
        'hdl' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'parser' => 'XMLParser',
        'handler' => 'callable[impure]',
      ],
    ],
    'xmlreader::expand' => [
      'old' => [
        0 => 'DOMNode|false',
        'basenode=' => 'DOMNode|null',
      ],
      'new' => [
        0 => 'DOMNode|false',
        'baseNode=' => 'DOMNode|null',
      ],
    ],
    'xmlreader::getattributens' => [
      'old' => [
        0 => 'null|string',
        'name' => 'string',
        'namespaceURI' => 'string',
      ],
      'new' => [
        0 => 'null|string',
        'name' => 'string',
        'namespace' => 'string',
      ],
    ],
    'xmlreader::movetoattributens' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'namespaceURI' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'namespace' => 'string',
      ],
    ],
    'xmlreader::next' => [
      'old' => [
        0 => 'bool',
        'localname=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name=' => 'null|string',
      ],
    ],
    'xmlreader::open' => [
      'old' => [
        0 => 'XmlReader|bool',
        'URI' => 'string',
        'encoding=' => 'null|string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'XmlReader|bool',
        'uri' => 'string',
        'encoding=' => 'null|string',
        'flags=' => 'int',
      ],
    ],
    'xmlreader::xml' => [
      'old' => [
        0 => 'XMLReader|bool',
        'source' => 'string',
        'encoding=' => 'null|string',
        'options=' => 'int',
      ],
      'new' => [
        0 => 'XMLReader|bool',
        'source' => 'string',
        'encoding=' => 'null|string',
        'flags=' => 'int',
      ],
    ],
    'xmlwriter::flush' => [
      'old' => [
        0 => 'false|int|string',
        'empty=' => 'bool',
      ],
      'new' => [
        0 => 'int|string',
        'empty=' => 'bool',
      ],
    ],
    'xmlwriter::setindent' => [
      'old' => [
        0 => 'bool',
        'indent' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'enable' => 'bool',
      ],
    ],
    'xmlwriter::setindentstring' => [
      'old' => [
        0 => 'bool',
        'indentString' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'indentation' => 'string',
      ],
    ],
    'xmlwriter::startattributens' => [
      'old' => [
        0 => 'bool',
        'prefix' => 'string',
        'name' => 'string',
        'uri' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'prefix' => 'null|string',
        'name' => 'string',
        'namespace' => 'null|string',
      ],
    ],
    'xmlwriter::startdtdentity' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'isparam' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'isParam' => 'bool',
      ],
    ],
    'xmlwriter::startelementns' => [
      'old' => [
        0 => 'bool',
        'prefix' => 'null|string',
        'name' => 'string',
        'uri' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'prefix' => 'null|string',
        'name' => 'string',
        'namespace' => 'null|string',
      ],
    ],
    'xmlwriter::writeattributens' => [
      'old' => [
        0 => 'bool',
        'prefix' => 'string',
        'name' => 'string',
        'uri' => 'null|string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'prefix' => 'null|string',
        'name' => 'string',
        'namespace' => 'null|string',
        'value' => 'string',
      ],
    ],
    'xmlwriter::writedtd' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'publicId=' => 'null|string',
        'systemId=' => 'null|string',
        'subset=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'publicId=' => 'null|string',
        'systemId=' => 'null|string',
        'content=' => 'null|string',
      ],
    ],
    'xmlwriter::writedtdentity' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'content' => 'string',
        'isParam=' => 'bool',
        'publicId=' => 'null|string',
        'systemId=' => 'null|string',
        'notationData=' => 'null|string',
      ],
    ],
    'xmlwriter::writeelementns' => [
      'old' => [
        0 => 'bool',
        'prefix' => 'null|string',
        'name' => 'string',
        'uri' => 'null|string',
        'content=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'prefix' => 'null|string',
        'name' => 'string',
        'namespace' => 'null|string',
        'content=' => 'null|string',
      ],
    ],
    'xmlwriter_end_attribute' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_cdata' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_comment' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_document' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_dtd' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_dtd_attlist' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_dtd_element' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_dtd_entity' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_element' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_end_pi' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_flush' => [
      'old' => [
        0 => 'false|int|string',
        'xmlwriter' => 'resource',
        'empty=' => 'bool',
      ],
      'new' => [
        0 => 'int|string',
        'writer' => 'XMLWriter',
        'empty=' => 'bool',
      ],
    ],
    'xmlwriter_full_end_element' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_open_memory' => [
      'old' => [
        0 => 'false|resource',
      ],
      'new' => [
        0 => 'XMLWriter|false',
      ],
    ],
    'xmlwriter_open_uri' => [
      'old' => [
        0 => 'false|resource',
        'uri' => 'string',
      ],
      'new' => [
        0 => 'XMLWriter|false',
        'uri' => 'string',
      ],
    ],
    'xmlwriter_output_memory' => [
      'old' => [
        0 => 'string',
        'xmlwriter' => 'resource',
        'flush=' => 'bool',
      ],
      'new' => [
        0 => 'string',
        'writer' => 'XMLWriter',
        'flush=' => 'bool',
      ],
    ],
    'xmlwriter_set_indent' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'indent' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'enable' => 'bool',
      ],
    ],
    'xmlwriter_set_indent_string' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'indentString' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'indentation' => 'string',
      ],
    ],
    'xmlwriter_start_attribute' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
      ],
    ],
    'xmlwriter_start_attribute_ns' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'prefix' => 'string',
        'name' => 'string',
        'uri' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'prefix' => 'null|string',
        'name' => 'string',
        'namespace' => 'null|string',
      ],
    ],
    'xmlwriter_start_cdata' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_start_comment' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
      ],
    ],
    'xmlwriter_start_document' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'version=' => 'null|string',
        'encoding=' => 'null|string',
        'standalone=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'version=' => 'null|string',
        'encoding=' => 'null|string',
        'standalone=' => 'null|string',
      ],
    ],
    'xmlwriter_start_dtd' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'qualifiedName' => 'string',
        'publicId=' => 'null|string',
        'systemId=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'qualifiedName' => 'string',
        'publicId=' => 'null|string',
        'systemId=' => 'null|string',
      ],
    ],
    'xmlwriter_start_dtd_attlist' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
      ],
    ],
    'xmlwriter_start_dtd_element' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'qualifiedName' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'qualifiedName' => 'string',
      ],
    ],
    'xmlwriter_start_dtd_entity' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
        'isparam' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
        'isParam' => 'bool',
      ],
    ],
    'xmlwriter_start_element' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
      ],
    ],
    'xmlwriter_start_element_ns' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'prefix' => 'null|string',
        'name' => 'string',
        'uri' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'prefix' => 'null|string',
        'name' => 'string',
        'namespace' => 'null|string',
      ],
    ],
    'xmlwriter_start_pi' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'target' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'target' => 'string',
      ],
    ],
    'xmlwriter_text' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'content' => 'string',
      ],
    ],
    'xmlwriter_write_attribute' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
        'value' => 'string',
      ],
    ],
    'xmlwriter_write_attribute_ns' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'prefix' => 'string',
        'name' => 'string',
        'uri' => 'null|string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'prefix' => 'null|string',
        'name' => 'string',
        'namespace' => 'null|string',
        'value' => 'string',
      ],
    ],
    'xmlwriter_write_cdata' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'content' => 'string',
      ],
    ],
    'xmlwriter_write_comment' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'content' => 'string',
      ],
    ],
    'xmlwriter_write_dtd' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
        'publicId=' => 'null|string',
        'systemId=' => 'null|string',
        'subset=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
        'publicId=' => 'null|string',
        'systemId=' => 'null|string',
        'content=' => 'null|string',
      ],
    ],
    'xmlwriter_write_dtd_attlist' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
        'content' => 'string',
      ],
    ],
    'xmlwriter_write_dtd_element' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
        'content' => 'string',
      ],
    ],
    'xmlwriter_write_dtd_entity' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
        'content' => 'string',
        'isParam=' => 'bool',
        'publicId=' => 'null|string',
        'systemId=' => 'null|string',
        'notationData=' => 'null|string',
      ],
    ],
    'xmlwriter_write_element' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'name' => 'string',
        'content=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'name' => 'string',
        'content=' => 'null|string',
      ],
    ],
    'xmlwriter_write_element_ns' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'prefix' => 'null|string',
        'name' => 'string',
        'uri' => 'string',
        'content=' => 'null|string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'prefix' => 'null|string',
        'name' => 'string',
        'namespace' => 'null|string',
        'content=' => 'null|string',
      ],
    ],
    'xmlwriter_write_pi' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'target' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'target' => 'string',
        'content' => 'string',
      ],
    ],
    'xmlwriter_write_raw' => [
      'old' => [
        0 => 'bool',
        'xmlwriter' => 'resource',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'writer' => 'XMLWriter',
        'content' => 'string',
      ],
    ],
    'xsltprocessor::importstylesheet' => [
      'old' => [
        0 => 'bool',
        'doc' => 'object',
      ],
      'new' => [
        0 => 'bool',
        'stylesheet' => 'object',
      ],
    ],
    'xsltprocessor::registerphpfunctions' => [
      'old' => [
        0 => 'void',
        'restrict=' => 'array<array-key, mixed>|null|string',
      ],
      'new' => [
        0 => 'void',
        'functions=' => 'array<array-key, mixed>|null|string',
      ],
    ],
    'xsltprocessor::setparameter' => [
      'old' => [
        0 => 'bool',
        'namespace' => 'string',
        'name' => 'string',
        'value=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'namespace' => 'string',
        'name' => 'string',
        'value=' => 'null|string',
      ],
    ],
    'xsltprocessor::setsecurityprefs' => [
      'old' => [
        0 => 'int',
        'securityPrefs' => 'int',
      ],
      'new' => [
        0 => 'int',
        'preferences' => 'int',
      ],
    ],
    'xsltprocessor::transformtodoc' => [
      'old' => [
        0 => 'DOMDocument|false',
        'doc' => 'DOMNode|Dom\\Node|SimpleXMLElement',
      ],
      'new' => [
        0 => 'DOMDocument|false',
        'document' => 'DOMNode|Dom\\Node|SimpleXMLElement',
        'returnClass=' => 'null|string',
      ],
    ],
    'xsltprocessor::transformtouri' => [
      'old' => [
        0 => 'int',
        'doc' => 'DOMNode|Dom\\Node|SimpleXMLElement',
        'uri' => 'string',
      ],
      'new' => [
        0 => 'int',
        'document' => 'DOMNode|Dom\\Node|SimpleXMLElement',
        'uri' => 'string',
      ],
    ],
    'xsltprocessor::transformtoxml' => [
      'old' => [
        0 => 'false|string',
        'doc' => 'DOMNode|Dom\\Node|SimpleXMLElement',
      ],
      'new' => [
        0 => 'false|string',
        'document' => 'DOMNode|Dom\\Node|SimpleXMLElement',
      ],
    ],
    'zip_entry_close' => [
      'old' => [
        0 => 'bool',
        'zip_ent' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'zip_entry' => 'resource',
      ],
    ],
    'ziparchive::addemptydir' => [
      'old' => [
        0 => 'bool',
        'dirname' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'dirname' => 'string',
        'flags=' => 'int',
      ],
    ],
    'ziparchive::addfile' => [
      'old' => [
        0 => 'bool',
        'filepath' => 'string',
        'entryname=' => 'string',
        'start=' => 'int',
        'length=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'filepath' => 'string',
        'entryname=' => 'string',
        'start=' => 'int',
        'length=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'ziparchive::addfromstring' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'content' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'content' => 'string',
        'flags=' => 'int',
      ],
    ],
    'ziparchive::getfromname' => [
      'old' => [
        0 => 'false|string',
        'entryname' => 'string',
        'len=' => 'int',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'name' => 'string',
        'len=' => 'int',
        'flags=' => 'int',
      ],
    ],
    'ziparchive::getstatusstring' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'string',
      ],
    ],
    'ziparchive::getstream' => [
      'old' => [
        0 => 'false|resource',
        'entryname' => 'string',
      ],
      'new' => [
        0 => 'false|resource',
        'name' => 'string',
      ],
    ],
    'ziparchive::locatename' => [
      'old' => [
        0 => 'false|int',
        'filename' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'name' => 'string',
        'flags=' => 'int',
      ],
    ],
    'ziparchive::setencryptionindex' => [
      'old' => [
        0 => 'bool',
        'index' => 'int',
        'method' => 'int',
        'password=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'index' => 'int',
        'method' => 'int',
        'password=' => 'null|string',
      ],
    ],
    'ziparchive::setencryptionname' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'method' => 'int',
        'password=' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'method' => 'int',
        'password=' => 'null|string',
      ],
    ],
    'ziparchive::statname' => [
      'old' => [
        0 => 'array<array-key, mixed>|false',
        'filename' => 'string',
        'flags=' => 'int',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|false',
        'name' => 'string',
        'flags=' => 'int',
      ],
    ],
    'zlib_decode' => [
      'old' => [
        0 => 'false|string',
        'data' => 'string',
        'max_decoded_len=' => 'int',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'max_length=' => 'int',
      ],
    ],
  ],
  'removed' => [
    'argumentcounterror::__clone' => [
      0 => 'void',
    ],
    'arithmeticerror::__clone' => [
      0 => 'void',
    ],
    'badfunctioncallexception::__clone' => [
      0 => 'void',
    ],
    'badmethodcallexception::__clone' => [
      0 => 'void',
    ],
    'closedgeneratorexception::__clone' => [
      0 => 'void',
    ],
    'convert_cyr_string' => [
      0 => 'string',
      'str' => 'string',
      'from' => 'string',
      'to' => 'string',
    ],
    'create_function' => [
      0 => 'string',
      'args' => 'string',
      'code' => 'string',
    ],
    'domainexception::__clone' => [
      0 => 'void',
    ],
    'each' => [
      0 => 'array{0: int|string, 1: mixed, key: int|string, value: mixed}',
      '&r arr' => 'array<array-key, mixed>',
    ],
    'errorexception::__clone' => [
      0 => 'void',
    ],
    'eventbufferevent::sslfilter' => [
      0 => 'EventBufferEvent',
      'unused' => 'EventBase',
      'underlying' => 'EventBufferEvent',
      'ctx' => 'EventSslContext',
      'state' => 'int',
      'options=' => 'int',
    ],
    'ezmlm_hash' => [
      0 => 'int',
      'addr' => 'string',
    ],
    'fgetss' => [
      0 => 'false|string',
      'fp' => 'resource',
      'length=' => 'int',
      'allowable_tags=' => 'string',
    ],
    'get_magic_quotes_gpc' => [
      0 => 'false|int',
    ],
    'get_magic_quotes_runtime' => [
      0 => 'false|int',
    ],
    'gmp_random' => [
      0 => 'GMP',
      'limiter=' => 'int',
    ],
    'gzgetss' => [
      0 => 'false|string',
      'fp' => 'resource',
      'length=' => 'int',
      'allowable_tags=' => 'string',
    ],
    'hebrevc' => [
      0 => 'string',
      'str' => 'string',
      'max_chars_per_line=' => 'int',
    ],
    'image2wbmp' => [
      0 => 'bool',
      'im' => 'resource',
      'filename=' => 'null|string',
      'foreground=' => 'int',
    ],
    'intlexception::__clone' => [
      0 => 'void',
    ],
    'invalidargumentexception::__clone' => [
      0 => 'void',
    ],
    'is_real' => [
      0 => 'bool',
      'var' => 'mixed',
    ],
    'jpeg2wbmp' => [
      0 => 'bool',
      'f_org' => 'string',
      'f_dest' => 'string',
      'd_height' => 'int',
      'd_width' => 'int',
      'd_threshold' => 'int',
    ],
    'jsonexception::__clone' => [
      0 => 'void',
    ],
    'ldap_control_paged_result' => [
      0 => 'bool',
      'link' => 'resource',
      'pagesize' => 'int',
      'iscritical=' => 'bool',
      'cookie=' => 'string',
    ],
    'ldap_control_paged_result_response' => [
      0 => 'bool',
      'link' => 'resource',
      'result' => 'resource',
      '&w cookie=' => 'string',
      '&w estimated=' => 'int',
    ],
    'ldap_sort' => [
      0 => 'bool',
      'link' => 'resource',
      'result' => 'resource',
      'sortfilter' => 'string',
    ],
    'lengthexception::__clone' => [
      0 => 'void',
    ],
    'logicexception::__clone' => [
      0 => 'void',
    ],
    'money_format' => [
      0 => 'string',
      'format' => 'string',
      'value' => 'float',
    ],
    'mongodb\\bson\\binary::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\dbpointer::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\decimal128::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\document::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\int64::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\javascript::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\maxkey::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\minkey::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\objectid::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\packedarray::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\regex::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\symbol::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\timestamp::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\undefined::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\bson\\utcdatetime::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\driver\\cursorid::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\driver\\readconcern::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\driver\\readpreference::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\driver\\serverapi::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'mongodb\\driver\\writeconcern::unserialize' => [
      0 => 'void',
      'serialized' => 'string',
    ],
    'number_format\'1' => [
      0 => 'string',
      'num' => 'float',
      'decimals' => 'int',
      'decimal_separator' => 'null|string',
      'thousands_separator' => 'null|string',
    ],
    'outofboundsexception::__clone' => [
      0 => 'void',
    ],
    'outofrangeexception::__clone' => [
      0 => 'void',
    ],
    'overflowexception::__clone' => [
      0 => 'void',
    ],
    'parseerror::__clone' => [
      0 => 'void',
    ],
    'pdostatement::setfetchmode\'1' => [
      0 => 'bool',
      'fetch_column' => 'int',
      'colno' => 'int',
    ],
    'pdostatement::setfetchmode\'2' => [
      0 => 'bool',
      'fetch_class' => 'int',
      'classname' => 'string',
      'ctorargs' => 'array<array-key, mixed>',
    ],
    'pdostatement::setfetchmode\'3' => [
      0 => 'bool',
      'fetch_into' => 'int',
      'object' => 'object',
    ],
    'png2wbmp' => [
      0 => 'bool',
      'f_org' => 'string',
      'f_dest' => 'string',
      'd_height' => 'int',
      'd_width' => 'int',
      'd_threshold' => 'int',
    ],
    'rangeexception::__clone' => [
      0 => 'void',
    ],
    'read_exif_data' => [
      0 => 'array<array-key, mixed>',
      'filename' => 'string',
      'sections_needed=' => 'string',
      'sub_arrays=' => 'bool',
      'read_thumbnail=' => 'bool',
    ],
    'reflection::export' => [
      0 => 'null|string',
      'reflector' => 'reflector',
      'return=' => 'bool',
    ],
    'reflectionclass::export' => [
      0 => 'null|string',
      'argument' => 'object|string',
      'return=' => 'bool',
    ],
    'reflectionclassconstant::export' => [
      0 => 'string',
      'class' => 'mixed',
      'name' => 'string',
      'return=' => 'bool',
    ],
    'reflectionextension::export' => [
      0 => 'null|string',
      'name' => 'string',
      'return=' => 'bool',
    ],
    'reflectionfunction::export' => [
      0 => 'null|string',
      'name' => 'string',
      'return=' => 'bool',
    ],
    'reflectionmethod::export' => [
      0 => 'null|string',
      'class' => 'string',
      'name' => 'string',
      'return=' => 'bool',
    ],
    'reflectionnamedtype::__clone' => [
      0 => 'void',
    ],
    'reflectionobject::__clone' => [
      0 => 'void',
    ],
    'reflectionobject::export' => [
      0 => 'null|string',
      'argument' => 'object',
      'return=' => 'bool',
    ],
    'reflectionparameter::export' => [
      0 => 'null|string',
      'function' => 'string',
      'parameter' => 'string',
      'return=' => 'bool',
    ],
    'reflectionproperty::export' => [
      0 => 'null|string',
      'class' => 'mixed',
      'name' => 'string',
      'return=' => 'bool',
    ],
    'reflectiontype::isbuiltin' => [
      0 => 'bool',
    ],
    'reflectionzendextension::export' => [
      0 => 'null|string',
      'name' => 'string',
      'return=' => 'bool',
    ],
    'restore_include_path' => [
      0 => 'void',
    ],
    'runtimeexception::__clone' => [
      0 => 'void',
    ],
    'simplexmliterator::current' => [
      0 => 'SimpleXMLIterator|null',
    ],
    'simplexmliterator::getchildren' => [
      0 => 'SimpleXMLIterator|null',
    ],
    'simplexmliterator::haschildren' => [
      0 => 'bool',
    ],
    'simplexmliterator::key' => [
      0 => 'false|string',
    ],
    'simplexmliterator::next' => [
      0 => 'void',
    ],
    'simplexmliterator::rewind' => [
      0 => 'void',
    ],
    'simplexmliterator::valid' => [
      0 => 'bool',
    ],
    'soapclient::soapclient' => [
      0 => 'object',
      'wsdl' => 'mixed',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'soapfault::__clone' => [
      0 => 'void',
    ],
    'soapfault::soapfault' => [
      0 => 'object',
      'faultcode' => 'string',
      'faultstring' => 'string',
      'faultactor=' => 'null|string',
      'detail=' => 'mixed|null',
      'faultname=' => 'null|string',
      'headerfault=' => 'mixed|null',
    ],
    'soapheader::soapheader' => [
      0 => 'object',
      'namespace' => 'string',
      'name' => 'string',
      'data=' => 'mixed',
      'mustunderstand=' => 'bool',
      'actor=' => 'string',
    ],
    'soapparam::soapparam' => [
      0 => 'object',
      'data' => 'mixed',
      'name' => 'string',
    ],
    'soapserver::soapserver' => [
      0 => 'object',
      'wsdl' => 'null|string',
      'options=' => 'array<array-key, mixed>',
    ],
    'soapvar::soapvar' => [
      0 => 'object',
      'data' => 'mixed',
      'encoding' => 'int',
      'type_name=' => 'null|string',
      'type_namespace=' => 'null|string',
      'node_name=' => 'null|string',
      'node_namespace=' => 'null|string',
    ],
    'splfileobject::fgetss' => [
      0 => 'false|string',
      'allowable_tags=' => 'string',
    ],
    'splfixedarray::key' => [
      0 => 'int',
    ],
    'splfixedarray::next' => [
      0 => 'void',
    ],
    'splfixedarray::rewind' => [
      0 => 'void',
    ],
    'splfixedarray::valid' => [
      0 => 'bool',
    ],
    'spltempfileobject::fgetss' => [
      0 => 'string',
      'allowable_tags=' => 'string',
    ],
    'swoole\\http\\request::__destruct' => [
      0 => 'void',
    ],
    'swoole\\http\\response::__destruct' => [
      0 => 'void',
    ],
    'swoole\\server::after' => [
      0 => 'ReturnType',
      'ms' => 'int',
      'callback' => 'callable[impure]',
    ],
    'swoole\\server::defer' => [
      0 => 'void',
      'callback' => 'callable[impure]',
    ],
    'swoole\\server::tick' => [
      0 => 'void',
      'ms' => 'int',
      'callback' => 'callable[impure]',
    ],
    'typeerror::__clone' => [
      0 => 'void',
    ],
    'underflowexception::__clone' => [
      0 => 'void',
    ],
    'unexpectedvalueexception::__clone' => [
      0 => 'void',
    ],
    'xmlrpc_decode' => [
      0 => 'mixed',
      'value' => 'string',
      'encoding=' => 'string',
    ],
    'xmlrpc_decode_request' => [
      0 => 'array<array-key, mixed>|null',
      'xml' => 'string',
      '&w method' => 'string',
      'encoding=' => 'string',
    ],
    'xmlrpc_encode' => [
      0 => 'string',
      'value' => 'mixed',
    ],
    'xmlrpc_encode_request' => [
      0 => 'string',
      'method' => 'string',
      'params' => 'mixed',
      'output_options=' => 'array<array-key, mixed>',
    ],
    'xmlrpc_get_type' => [
      0 => 'string',
      'value' => 'mixed',
    ],
    'xmlrpc_is_fault' => [
      0 => 'bool',
      'arg' => 'array<array-key, mixed>',
    ],
    'xmlrpc_parse_method_descriptions' => [
      0 => 'array<array-key, mixed>',
      'xml' => 'string',
    ],
    'xmlrpc_server_add_introspection_data' => [
      0 => 'int',
      'server' => 'resource',
      'desc' => 'array<array-key, mixed>',
    ],
    'xmlrpc_server_call_method' => [
      0 => 'string',
      'server' => 'resource',
      'xml' => 'string',
      'user_data' => 'mixed',
      'output_options=' => 'array<array-key, mixed>',
    ],
    'xmlrpc_server_create' => [
      0 => 'resource',
    ],
    'xmlrpc_server_destroy' => [
      0 => 'int',
      'server' => 'resource',
    ],
    'xmlrpc_server_register_introspection_callback' => [
      0 => 'bool',
      'server' => 'resource',
      'function' => 'string',
    ],
    'xmlrpc_server_register_method' => [
      0 => 'bool',
      'server' => 'resource',
      'method_name' => 'string',
      'function' => 'string',
    ],
    'xmlrpc_set_type' => [
      0 => 'bool',
      '&value' => 'DateTime|string',
      'type' => 'string',
    ],
  ],
];