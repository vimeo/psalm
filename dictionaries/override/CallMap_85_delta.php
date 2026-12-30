<?php // phpcs:ignoreFile

return [
  'added' => [
    'curl_multi_get_handles' => [
      0 => 'list<CurlHandle>',
      'multi_handle' => 'CurlMultiHandle',
    ],
  ],
  'changed' => [
    'array_multisort' => [
      'old' => [
        0 => 'bool',
        '&array' => 'array<array-key, mixed>',
        '&...rest=' => 'array<array-key, mixed>|int',
      ],
      'new' => [
        0 => 'true',
        '&array' => 'array<array-key, mixed>',
        '&...rest=' => 'array<array-key, mixed>|int',
      ],
    ],
    'error_get_last' => [
      'old' => [
        0 => 'array{file: string, line: int, message: string, type: int}|null',
      ],
      'new' => [
        0 => 'array{file: string, line: int, message: string, trace?: list<array{args?: list<mixed>, class?: class-string, file?: string, function: string, line?: int, object?: object, type?: string}>, type: int}|null',
      ],
    ],
    'finfo_close' => [
      'old' => [
        0 => 'bool',
        'finfo' => 'finfo',
      ],
      'new' => [
        0 => 'true',
        'finfo' => 'finfo',
      ],
    ],
    'grapheme_stripos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'locale=' => 'string',
      ],
    ],
    'grapheme_stristr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'beforeNeedle=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'beforeNeedle=' => 'bool',
        'locale=' => 'string',
      ],
    ],
    'grapheme_strpos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'locale=' => 'string',
      ],
    ],
    'grapheme_strripos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'locale=' => 'string',
      ],
    ],
    'grapheme_strrpos' => [
      'old' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'haystack' => 'string',
        'needle' => 'string',
        'offset=' => 'int',
        'locale=' => 'string',
      ],
    ],
    'grapheme_strstr' => [
      'old' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'beforeNeedle=' => 'bool',
      ],
      'new' => [
        0 => 'false|string',
        'haystack' => 'string',
        'needle' => 'string',
        'beforeNeedle=' => 'bool',
        'locale=' => 'string',
      ],
    ],
    'grapheme_substr' => [
      'old' => [
        0 => 'false|string',
        'string' => 'string',
        'offset' => 'int',
        'length=' => 'int|null',
      ],
      'new' => [
        0 => 'false|string',
        'string' => 'string',
        'offset' => 'int',
        'length=' => 'int|null',
        'locale=' => 'string',
      ],
    ],
    'gzfile' => [
      'old' => [
        0 => 'false|list<string>',
        'filename' => 'string',
        'use_include_path=' => 'int',
      ],
      'new' => [
        0 => 'false|list<string>',
        'filename' => 'string',
        'use_include_path=' => 'bool',
      ],
    ],
    'gzopen' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
        'mode' => 'string',
        'use_include_path=' => 'int',
      ],
      'new' => [
        0 => 'false|resource',
        'filename' => 'string',
        'mode' => 'string',
        'use_include_path=' => 'bool',
      ],
    ],
    'imagealphablending' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
    ],
    'imageantialias' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
    ],
    'imagearc' => [
      'old' => [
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
      'new' => [
        0 => 'true',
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
    'imagechar' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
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
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'char' => 'string',
        'color' => 'int',
      ],
    ],
    'imagecolordeallocate' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'color' => 'int',
      ],
    ],
    'imagecolormatch' => [
      'old' => [
        0 => 'bool',
        'image1' => 'GdImage',
        'image2' => 'GdImage',
      ],
      'new' => [
        0 => 'true',
        'image1' => 'GdImage',
        'image2' => 'GdImage',
      ],
    ],
    'imagecopy' => [
      'old' => [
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
      'new' => [
        0 => 'true',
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
      'new' => [
        0 => 'true',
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
      'new' => [
        0 => 'true',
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
      'new' => [
        0 => 'true',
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
      'new' => [
        0 => 'true',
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
    'imagedashedline' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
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
        'image' => 'GdImage',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
      ],
    ],
    'imageellipse' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'center_x' => 'int',
        'center_y' => 'int',
        'width' => 'int',
        'height' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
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
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'color' => 'int',
      ],
    ],
    'imagefilledarc' => [
      'old' => [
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
      'new' => [
        0 => 'true',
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
        'image' => 'GdImage',
        'center_x' => 'int',
        'center_y' => 'int',
        'width' => 'int',
        'height' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'center_x' => 'int',
        'center_y' => 'int',
        'width' => 'int',
        'height' => 'int',
        'color' => 'int',
      ],
    ],
    'imagefilledrectangle' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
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
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'border_color' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'border_color' => 'int',
        'color' => 'int',
      ],
    ],
    'imageflip' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'mode' => 'int',
      ],
    ],
    'imagegammacorrect' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'input_gamma' => 'float',
        'output_gamma' => 'float',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'input_gamma' => 'float',
        'output_gamma' => 'float',
      ],
    ],
    'imagelayereffect' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'effect' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'effect' => 'int',
      ],
    ],
    'imageline' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
    ],
    'imagerectangle' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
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
        'image' => 'GdImage',
        'resolution_x=' => 'int|null',
        'resolution_y=' => 'int|null',
      ],
      'new' => [
        0 => 'array<array-key, mixed>|true',
        'image' => 'GdImage',
        'resolution_x=' => 'int|null',
        'resolution_y=' => 'int|null',
      ],
    ],
    'imagesavealpha' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'enable' => 'bool',
      ],
    ],
    'imagesetbrush' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'brush' => 'GdImage',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'brush' => 'GdImage',
      ],
    ],
    'imagesetclip' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'x1' => 'int',
        'y1' => 'int',
        'x2' => 'int',
        'y2' => 'int',
      ],
    ],
    'imagesetpixel' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'x' => 'int',
        'y' => 'int',
        'color' => 'int',
      ],
    ],
    'imagesetthickness' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'thickness' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'thickness' => 'int',
      ],
    ],
    'imagesettile' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'tile' => 'GdImage',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'tile' => 'GdImage',
      ],
    ],
    'imagestring' => [
      'old' => [
        0 => 'bool',
        'image' => 'GdImage',
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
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
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
      'new' => [
        0 => 'true',
        'image' => 'GdImage',
        'font' => 'GdFont|int',
        'x' => 'int',
        'y' => 'int',
        'string' => 'string',
        'color' => 'int',
      ],
    ],
    'intlcal_create_instance' => [
      'old' => [
        0 => 'IntlCalendar|null',
        'timezone=' => 'mixed',
        'locale=' => 'null|string',
      ],
      'new' => [
        0 => 'IntlCalendar|null',
        'timezone=' => 'DateTimeZone|IntlTimeZone|null|string',
        'locale=' => 'null|string',
      ],
    ],
    'intlcal_set_time_zone' => [
      'old' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'timezone' => 'mixed',
      ],
      'new' => [
        0 => 'bool',
        'calendar' => 'IntlCalendar',
        'timezone' => 'DateTimeZone|IntlTimeZone|null|string',
      ],
    ],
    'intltimezone::createenumeration' => [
      'old' => [
        0 => 'IntlIterator|false',
        'countryOrRawOffset=' => 'IntlTimeZone|float|int|null|string',
      ],
      'new' => [
        0 => 'IntlIterator|false',
        'countryOrRawOffset=' => 'int|null|string',
      ],
    ],
    'intltz_create_enumeration' => [
      'old' => [
        0 => 'IntlIterator|false',
        'countryOrRawOffset=' => 'IntlTimeZone|float|int|null|string',
      ],
      'new' => [
        0 => 'IntlIterator|false',
        'countryOrRawOffset=' => 'int|null|string',
      ],
    ],
    'ldap_get_option' => [
      'old' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection',
        'option' => 'int',
        '&w value=' => 'array<array-key, mixed>|int|string',
      ],
      'new' => [
        0 => 'bool',
        'ldap' => 'LDAP\\Connection|null',
        'option' => 'int',
        '&w value=' => 'array<array-key, mixed>|int|string',
      ],
    ],
    'libxml_set_external_entity_loader' => [
      'old' => [
        0 => 'bool',
        'resolver_function' => 'callable[impure](string, string, array{directory: null|string, extSubSystem: null|string, extSubURI: null|string, intSubName: null|string}):(null|resource|string)|null',
      ],
      'new' => [
        0 => 'true',
        'resolver_function' => 'callable[impure](string, string, array{directory: null|string, extSubSystem: null|string, extSubURI: null|string, intSubName: null|string}):(null|resource|string)|null',
      ],
    ],
    'openssl_private_decrypt' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w decrypted_data' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'padding=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w decrypted_data' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'padding=' => 'int',
        'digest_algo=' => 'null|string',
      ],
    ],
    'openssl_public_encrypt' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w encrypted_data' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'padding=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w encrypted_data' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'padding=' => 'int',
        'digest_algo=' => 'null|string',
      ],
    ],
    'openssl_sign' => [
      'old' => [
        0 => 'bool',
        'data' => 'string',
        '&w signature' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
      ],
      'new' => [
        0 => 'bool',
        'data' => 'string',
        '&w signature' => 'string',
        'private_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
        'padding=' => 'int',
      ],
    ],
    'openssl_verify' => [
      'old' => [
        0 => '-1|0|1|false',
        'data' => 'string',
        'signature' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
      ],
      'new' => [
        0 => '-1|0|1|false',
        'data' => 'string',
        'signature' => 'string',
        'public_key' => 'OpenSSLAsymmetricKey|OpenSSLCertificate|list{OpenSSLAsymmetricKey|OpenSSLCertificate|string, string}|string',
        'algorithm=' => 'int|string',
        'padding=' => 'int',
      ],
    ],
    'readgzfile' => [
      'old' => [
        0 => 'false|int',
        'filename' => 'string',
        'use_include_path=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'filename' => 'string',
        'use_include_path=' => 'bool',
      ],
    ],
    'readline_add_history' => [
      'old' => [
        0 => 'bool',
        'prompt' => 'string',
      ],
      'new' => [
        0 => 'true',
        'prompt' => 'string',
      ],
    ],
    'readline_callback_handler_install' => [
      'old' => [
        0 => 'bool',
        'prompt' => 'string',
        'callback' => 'callable[impure]',
      ],
      'new' => [
        0 => 'true',
        'prompt' => 'string',
        'callback' => 'callable[impure]',
      ],
    ],
    'readline_clear_history' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'true',
      ],
    ],
    'shm_detach' => [
      'old' => [
        0 => 'bool',
        'shm' => 'SysvSharedMemory',
      ],
      'new' => [
        0 => 'true',
        'shm' => 'SysvSharedMemory',
      ],
    ],
    'soapclient::__dorequest' => [
      'old' => [
        0 => 'null|string',
        'request' => 'string',
        'location' => 'string',
        'action' => 'string',
        'version' => 'int',
        'oneWay=' => 'bool',
      ],
      'new' => [
        0 => 'null|string',
        'request' => 'string',
        'location' => 'string',
        'action' => 'string',
        'version' => 'int',
        'oneWay=' => 'bool',
        'uriParserClass=' => 'null|string',
      ],
    ],
    'soapfault::__construct' => [
      'old' => [
        0 => 'void',
        'code' => 'array<array-key, mixed>|null|string',
        'string' => 'string',
        'actor=' => 'null|string',
        'details=' => 'mixed|null',
        'name=' => 'null|string',
        'headerFault=' => 'mixed|null',
      ],
      'new' => [
        0 => 'void',
        'code' => 'array<array-key, mixed>|null|string',
        'string' => 'string',
        'actor=' => 'null|string',
        'details=' => 'mixed|null',
        'name=' => 'null|string',
        'headerFault=' => 'mixed|null',
        'lang=' => 'string',
      ],
    ],
    'soapserver::fault' => [
      'old' => [
        0 => 'void',
        'code' => 'string',
        'string' => 'string',
        'actor=' => 'string',
        'details=' => 'string',
        'name=' => 'string',
      ],
      'new' => [
        0 => 'void',
        'code' => 'string',
        'string' => 'string',
        'actor=' => 'string',
        'details=' => 'string',
        'name=' => 'string',
        'lang=' => 'string',
      ],
    ],
    'splfileobject::fwrite' => [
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
    'spltempfileobject::fwrite' => [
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
  ],
  'removed' => [
    'amqpbasicproperties::getappid' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::getclusterid' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::getcontentencoding' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::getcontenttype' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::getcorrelationid' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::getdeliverymode' => [
      0 => 'int',
    ],
    'amqpbasicproperties::getexpiration' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::getheaders' => [
      0 => 'array<array-key, mixed>',
    ],
    'amqpbasicproperties::getmessageid' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::getpriority' => [
      0 => 'int',
    ],
    'amqpbasicproperties::getreplyto' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::gettimestamp' => [
      0 => 'int|null',
    ],
    'amqpbasicproperties::gettype' => [
      0 => 'null|string',
    ],
    'amqpbasicproperties::getuserid' => [
      0 => 'null|string',
    ],
    'amqpchannel::basicrecover' => [
      0 => 'void',
      'requeue=' => 'bool',
    ],
    'amqpchannel::committransaction' => [
      0 => 'void',
    ],
    'amqpchannel::getchannelid' => [
      0 => 'int',
    ],
    'amqpchannel::getconnection' => [
      0 => 'AMQPConnection',
    ],
    'amqpchannel::getconsumers' => [
      0 => 'array<array-key, AMQPQueue>',
    ],
    'amqpchannel::getprefetchcount' => [
      0 => 'int',
    ],
    'amqpchannel::getprefetchsize' => [
      0 => 'int',
    ],
    'amqpchannel::isconnected' => [
      0 => 'bool',
    ],
    'amqpchannel::qos' => [
      0 => 'void',
      'size' => 'int',
      'count' => 'int',
      'global=' => 'bool',
    ],
    'amqpchannel::rollbacktransaction' => [
      0 => 'void',
    ],
    'amqpchannel::setconfirmcallback' => [
      0 => 'void',
      'ackCallback' => 'callable[impure]|null',
      'nackCallback=' => 'callable[impure]|null',
    ],
    'amqpchannel::setprefetchcount' => [
      0 => 'void',
      'count' => 'int',
    ],
    'amqpchannel::setprefetchsize' => [
      0 => 'void',
      'size' => 'int',
    ],
    'amqpchannel::setreturncallback' => [
      0 => 'void',
      'returnCallback' => 'callable[impure]|null',
    ],
    'amqpchannel::starttransaction' => [
      0 => 'void',
    ],
    'amqpchannel::waitforbasicreturn' => [
      0 => 'void',
      'timeout=' => 'float',
    ],
    'amqpchannel::waitforconfirm' => [
      0 => 'void',
      'timeout=' => 'float',
    ],
    'amqpconnection::connect' => [
      0 => 'void',
    ],
    'amqpconnection::disconnect' => [
      0 => 'void',
    ],
    'amqpconnection::getcacert' => [
      0 => 'null|string',
    ],
    'amqpconnection::getcert' => [
      0 => 'null|string',
    ],
    'amqpconnection::getheartbeatinterval' => [
      0 => 'int',
    ],
    'amqpconnection::gethost' => [
      0 => 'string',
    ],
    'amqpconnection::getkey' => [
      0 => 'null|string',
    ],
    'amqpconnection::getlogin' => [
      0 => 'string',
    ],
    'amqpconnection::getmaxchannels' => [
      0 => 'int',
    ],
    'amqpconnection::getmaxframesize' => [
      0 => 'int',
    ],
    'amqpconnection::getpassword' => [
      0 => 'string',
    ],
    'amqpconnection::getport' => [
      0 => 'int',
    ],
    'amqpconnection::getreadtimeout' => [
      0 => 'float',
    ],
    'amqpconnection::gettimeout' => [
      0 => 'float',
    ],
    'amqpconnection::getusedchannels' => [
      0 => 'int',
    ],
    'amqpconnection::getverify' => [
      0 => 'bool',
    ],
    'amqpconnection::getvhost' => [
      0 => 'string',
    ],
    'amqpconnection::getwritetimeout' => [
      0 => 'float',
    ],
    'amqpconnection::isconnected' => [
      0 => 'bool',
    ],
    'amqpconnection::ispersistent' => [
      0 => 'bool',
    ],
    'amqpconnection::pconnect' => [
      0 => 'void',
    ],
    'amqpconnection::pdisconnect' => [
      0 => 'void',
    ],
    'amqpconnection::preconnect' => [
      0 => 'void',
    ],
    'amqpconnection::reconnect' => [
      0 => 'void',
    ],
    'amqpconnection::setcacert' => [
      0 => 'void',
      'cacert' => 'null|string',
    ],
    'amqpconnection::setcert' => [
      0 => 'void',
      'cert' => 'null|string',
    ],
    'amqpconnection::sethost' => [
      0 => 'void',
      'host' => 'string',
    ],
    'amqpconnection::setkey' => [
      0 => 'void',
      'key' => 'null|string',
    ],
    'amqpconnection::setlogin' => [
      0 => 'void',
      'login' => 'string',
    ],
    'amqpconnection::setpassword' => [
      0 => 'void',
      'password' => 'string',
    ],
    'amqpconnection::setport' => [
      0 => 'void',
      'port' => 'int',
    ],
    'amqpconnection::setreadtimeout' => [
      0 => 'void',
      'timeout' => 'float',
    ],
    'amqpconnection::settimeout' => [
      0 => 'void',
      'timeout' => 'float',
    ],
    'amqpconnection::setverify' => [
      0 => 'void',
      'verify' => 'bool',
    ],
    'amqpconnection::setvhost' => [
      0 => 'void',
      'vhost' => 'string',
    ],
    'amqpconnection::setwritetimeout' => [
      0 => 'void',
      'timeout' => 'float',
    ],
    'amqpdecimal::getexponent' => [
      0 => 'int',
    ],
    'amqpdecimal::getsignificand' => [
      0 => 'int',
    ],
    'amqpenvelope::getappid' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getbody' => [
      0 => 'string',
    ],
    'amqpenvelope::getclusterid' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getconsumertag' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getcontentencoding' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getcontenttype' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getcorrelationid' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getdeliverymode' => [
      0 => 'int',
    ],
    'amqpenvelope::getdeliverytag' => [
      0 => 'int|null',
    ],
    'amqpenvelope::getexchangename' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getexpiration' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getheader' => [
      0 => 'false|string',
      'headerName' => 'string',
    ],
    'amqpenvelope::getheaders' => [
      0 => 'array<array-key, mixed>',
    ],
    'amqpenvelope::getmessageid' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getpriority' => [
      0 => 'int',
    ],
    'amqpenvelope::getreplyto' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getroutingkey' => [
      0 => 'string',
    ],
    'amqpenvelope::gettimestamp' => [
      0 => 'int|null',
    ],
    'amqpenvelope::gettype' => [
      0 => 'null|string',
    ],
    'amqpenvelope::getuserid' => [
      0 => 'null|string',
    ],
    'amqpenvelope::hasheader' => [
      0 => 'bool',
      'headerName' => 'string',
    ],
    'amqpenvelope::isredelivery' => [
      0 => 'bool',
    ],
    'amqpexchange::bind' => [
      0 => 'void',
      'exchangeName' => 'string',
      'routingKey=' => 'null|string',
      'arguments=' => 'array<array-key, mixed>',
    ],
    'amqpexchange::declareexchange' => [
      0 => 'void',
    ],
    'amqpexchange::delete' => [
      0 => 'void',
      'exchangeName=' => 'null|string',
      'flags=' => 'int|null',
    ],
    'amqpexchange::getargument' => [
      0 => 'false|int|string',
      'argumentName' => 'string',
    ],
    'amqpexchange::getarguments' => [
      0 => 'array<array-key, mixed>',
    ],
    'amqpexchange::getchannel' => [
      0 => 'AMQPChannel',
    ],
    'amqpexchange::getconnection' => [
      0 => 'AMQPConnection',
    ],
    'amqpexchange::getflags' => [
      0 => 'int',
    ],
    'amqpexchange::getname' => [
      0 => 'null|string',
    ],
    'amqpexchange::gettype' => [
      0 => 'null|string',
    ],
    'amqpexchange::hasargument' => [
      0 => 'bool',
      'argumentName' => 'string',
    ],
    'amqpexchange::publish' => [
      0 => 'void',
      'message' => 'string',
      'routingKey=' => 'null|string',
      'flags=' => 'int|null',
      'headers=' => 'array<array-key, mixed>',
    ],
    'amqpexchange::setargument' => [
      0 => 'void',
      'argumentName' => 'string',
      'argumentValue' => 'int|string',
    ],
    'amqpexchange::setarguments' => [
      0 => 'void',
      'arguments' => 'array<array-key, mixed>',
    ],
    'amqpexchange::setflags' => [
      0 => 'void',
      'flags' => 'int|null',
    ],
    'amqpexchange::setname' => [
      0 => 'void',
      'exchangeName' => 'null|string',
    ],
    'amqpexchange::settype' => [
      0 => 'void',
      'exchangeType' => 'null|string',
    ],
    'amqpexchange::unbind' => [
      0 => 'void',
      'exchangeName' => 'string',
      'routingKey=' => 'null|string',
      'arguments=' => 'array<array-key, mixed>',
    ],
    'amqpqueue::ack' => [
      0 => 'void',
      'deliveryTag' => 'int',
      'flags=' => 'int|null',
    ],
    'amqpqueue::bind' => [
      0 => 'void',
      'exchangeName' => 'string',
      'routingKey=' => 'null|string',
      'arguments=' => 'array<array-key, mixed>',
    ],
    'amqpqueue::cancel' => [
      0 => 'void',
      'consumerTag=' => 'string',
    ],
    'amqpqueue::consume' => [
      0 => 'void',
      'callback=' => 'callable[impure]|null',
      'flags=' => 'int|null',
      'consumerTag=' => 'null|string',
    ],
    'amqpqueue::declarequeue' => [
      0 => 'int',
    ],
    'amqpqueue::delete' => [
      0 => 'int',
      'flags=' => 'int|null',
    ],
    'amqpqueue::get' => [
      0 => 'AMQPEnvelope|null',
      'flags=' => 'int|null',
    ],
    'amqpqueue::getargument' => [
      0 => 'false|int|string',
      'argumentName' => 'string',
    ],
    'amqpqueue::getarguments' => [
      0 => 'array<array-key, mixed>',
    ],
    'amqpqueue::getchannel' => [
      0 => 'AMQPChannel',
    ],
    'amqpqueue::getconnection' => [
      0 => 'AMQPConnection',
    ],
    'amqpqueue::getconsumertag' => [
      0 => 'null|string',
    ],
    'amqpqueue::getflags' => [
      0 => 'int',
    ],
    'amqpqueue::getname' => [
      0 => 'null|string',
    ],
    'amqpqueue::hasargument' => [
      0 => 'bool',
      'argumentName' => 'string',
    ],
    'amqpqueue::nack' => [
      0 => 'void',
      'deliveryTag' => 'int',
      'flags=' => 'int|null',
    ],
    'amqpqueue::purge' => [
      0 => 'int',
    ],
    'amqpqueue::reject' => [
      0 => 'void',
      'deliveryTag' => 'int',
      'flags=' => 'int|null',
    ],
    'amqpqueue::setargument' => [
      0 => 'void',
      'argumentName' => 'string',
      'argumentValue' => 'mixed',
    ],
    'amqpqueue::setarguments' => [
      0 => 'void',
      'arguments' => 'array<array-key, mixed>',
    ],
    'amqpqueue::setflags' => [
      0 => 'void',
      'flags' => 'int|null',
    ],
    'amqpqueue::setname' => [
      0 => 'void',
      'name' => 'string',
    ],
    'amqpqueue::unbind' => [
      0 => 'void',
      'exchangeName' => 'string',
      'routingKey=' => 'null|string',
      'arguments=' => 'array<array-key, mixed>',
    ],
    'amqptimestamp::__construct' => [
      0 => 'void',
      'timestamp' => 'float',
    ],
    'amqptimestamp::__tostring' => [
      0 => 'string',
    ],
    'amqptimestamp::gettimestamp' => [
      0 => 'float',
    ],
    'grpc\\call::__construct' => [
      0 => 'void',
      'channel' => 'Grpc\\Channel',
      'method' => 'string',
      'deadline' => 'Grpc\\Timeval',
      'host_override=' => 'mixed',
    ],
    'grpc\\call::getpeer' => [
      0 => 'string',
    ],
    'grpc\\call::setcredentials' => [
      0 => 'int',
      'credentials' => 'Grpc\\CallCredentials',
    ],
    'grpc\\call::startbatch' => [
      0 => 'object',
      'ops' => 'array<array-key, mixed>',
    ],
    'grpc\\callcredentials::createcomposite' => [
      0 => 'Grpc\\CallCredentials',
      'creds1' => 'Grpc\\CallCredentials',
      'creds2' => 'Grpc\\CallCredentials',
    ],
    'grpc\\callcredentials::createfromplugin' => [
      0 => 'Grpc\\CallCredentials',
      'callback' => 'Closure[impure]',
    ],
    'grpc\\channel::__construct' => [
      0 => 'void',
      'target' => 'string',
      'args' => 'array<array-key, mixed>',
    ],
    'grpc\\channel::getconnectivitystate' => [
      0 => 'int',
      'try_to_connect=' => 'bool',
    ],
    'grpc\\channel::gettarget' => [
      0 => 'string',
    ],
    'grpc\\channel::watchconnectivitystate' => [
      0 => 'bool',
      'last_state' => 'int',
      'deadline' => 'Grpc\\Timeval',
    ],
    'grpc\\channelcredentials::createcomposite' => [
      0 => 'Grpc\\ChannelCredentials',
      'channel_creds' => 'Grpc\\ChannelCredentials',
      'call_creds' => 'Grpc\\CallCredentials',
    ],
    'grpc\\channelcredentials::createdefault' => [
      0 => 'Grpc\\ChannelCredentials',
    ],
    'grpc\\channelcredentials::createinsecure' => [
      0 => 'null',
    ],
    'grpc\\channelcredentials::createssl' => [
      0 => 'Grpc\\ChannelCredentials',
      'pem_root_certs=' => 'string',
      'pem_private_key=' => 'string',
      'pem_cert_chain=' => 'string',
    ],
    'grpc\\channelcredentials::setdefaultrootspem' => [
      0 => 'mixed',
      'pem_roots' => 'string',
    ],
    'grpc\\server::__construct' => [
      0 => 'void',
      'args=' => 'array<array-key, mixed>',
    ],
    'grpc\\server::addhttp2port' => [
      0 => 'bool',
      'addr' => 'string',
    ],
    'grpc\\server::addsecurehttp2port' => [
      0 => 'bool',
      'addr' => 'string',
      'server_creds' => 'Grpc\\ServerCredentials',
    ],
    'grpc\\servercredentials::createssl' => [
      0 => 'object',
      'pem_root_certs' => 'string',
      'pem_private_key' => 'string',
      'pem_cert_chain' => 'string',
    ],
    'grpc\\timeval::__construct' => [
      0 => 'void',
      'microseconds' => 'int',
    ],
    'grpc\\timeval::add' => [
      0 => 'Grpc\\Timeval',
      'timeval' => 'Grpc\\Timeval',
    ],
    'grpc\\timeval::compare' => [
      0 => 'int',
      'a_timeval' => 'Grpc\\Timeval',
      'b_timeval' => 'Grpc\\Timeval',
    ],
    'grpc\\timeval::inffuture' => [
      0 => 'Grpc\\Timeval',
    ],
    'grpc\\timeval::infpast' => [
      0 => 'Grpc\\Timeval',
    ],
    'grpc\\timeval::now' => [
      0 => 'Grpc\\Timeval',
    ],
    'grpc\\timeval::similar' => [
      0 => 'bool',
      'a_timeval' => 'Grpc\\Timeval',
      'b_timeval' => 'Grpc\\Timeval',
      'threshold_timeval' => 'Grpc\\Timeval',
    ],
    'grpc\\timeval::subtract' => [
      0 => 'Grpc\\Timeval',
      'timeval' => 'Grpc\\Timeval',
    ],
    'grpc\\timeval::zero' => [
      0 => 'Grpc\\Timeval',
    ],
    'igbinary_serialize' => [
      0 => 'false|string',
      'value' => 'mixed',
    ],
    'igbinary_unserialize' => [
      0 => 'mixed',
      'str' => 'string',
    ],
    'imagick::__construct' => [
      0 => 'void',
      'files=' => 'array<array-key, string>|null|string',
    ],
    'imagick::__tostring' => [
      0 => 'string',
    ],
    'imagick::adaptiveblurimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'channel=' => 'int',
    ],
    'imagick::adaptiveresizeimage' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
      'bestfit=' => 'bool',
      'legacy=' => 'bool',
    ],
    'imagick::adaptivesharpenimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'channel=' => 'int',
    ],
    'imagick::adaptivethresholdimage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'offset' => 'int',
    ],
    'imagick::addimage' => [
      0 => 'bool',
      'image' => 'Imagick',
    ],
    'imagick::addnoiseimage' => [
      0 => 'bool',
      'noise' => 'int',
      'channel=' => 'int',
    ],
    'imagick::affinetransformimage' => [
      0 => 'bool',
      'settings' => 'ImagickDraw',
    ],
    'imagick::animateimages' => [
      0 => 'bool',
      'x_server' => 'string',
    ],
    'imagick::annotateimage' => [
      0 => 'bool',
      'settings' => 'ImagickDraw',
      'x' => 'float',
      'y' => 'float',
      'angle' => 'float',
      'text' => 'string',
    ],
    'imagick::appendimages' => [
      0 => 'Imagick',
      'stack' => 'bool',
    ],
    'imagick::autogammaimage' => [
      0 => 'void',
      'channel=' => 'int|null',
    ],
    'imagick::autolevelimage' => [
      0 => 'bool',
      'channel=' => 'int',
    ],
    'imagick::autoorient' => [
      0 => 'void',
    ],
    'imagick::averageimages' => [
      0 => 'Imagick',
    ],
    'imagick::blackthresholdimage' => [
      0 => 'bool',
      'threshold_color' => 'ImagickPixel|string',
    ],
    'imagick::blueshiftimage' => [
      0 => 'bool',
      'factor=' => 'float',
    ],
    'imagick::blurimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'channel=' => 'int',
    ],
    'imagick::borderimage' => [
      0 => 'bool',
      'border_color' => 'ImagickPixel|string',
      'width' => 'int',
      'height' => 'int',
    ],
    'imagick::brightnesscontrastimage' => [
      0 => 'bool',
      'brightness' => 'float',
      'contrast' => 'float',
      'channel=' => 'int',
    ],
    'imagick::charcoalimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
    ],
    'imagick::chopimage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::clampimage' => [
      0 => 'bool',
      'channel=' => 'int',
    ],
    'imagick::clear' => [
      0 => 'bool',
    ],
    'imagick::clipimage' => [
      0 => 'bool',
    ],
    'imagick::clipimagepath' => [
      0 => 'void',
      'pathname' => 'string',
      'inside' => 'bool',
    ],
    'imagick::clippathimage' => [
      0 => 'bool',
      'pathname' => 'string',
      'inside' => 'bool',
    ],
    'imagick::clone' => [
      0 => 'Imagick',
    ],
    'imagick::clutimage' => [
      0 => 'bool',
      'lookup_table' => 'Imagick',
      'channel=' => 'int',
    ],
    'imagick::coalesceimages' => [
      0 => 'Imagick',
    ],
    'imagick::colorizeimage' => [
      0 => 'bool',
      'colorize_color' => 'ImagickPixel|string',
      'opacity_color' => 'ImagickPixel|false|string',
      'legacy=' => 'bool|null',
    ],
    'imagick::colormatriximage' => [
      0 => 'bool',
      'color_matrix' => 'array<array-key, mixed>',
    ],
    'imagick::combineimages' => [
      0 => 'Imagick',
      'colorspace' => 'int',
    ],
    'imagick::commentimage' => [
      0 => 'bool',
      'comment' => 'string',
    ],
    'imagick::compareimagechannels' => [
      0 => 'list{Imagick, float}',
      'reference' => 'Imagick',
      'channel' => 'int',
      'metric' => 'int',
    ],
    'imagick::compareimagelayers' => [
      0 => 'Imagick',
      'metric' => 'int',
    ],
    'imagick::compareimages' => [
      0 => 'list{Imagick, float}',
      'reference' => 'Imagick',
      'metric' => 'int',
    ],
    'imagick::compositeimage' => [
      0 => 'bool',
      'composite_image' => 'Imagick',
      'composite' => 'int',
      'x' => 'int',
      'y' => 'int',
      'channel=' => 'int',
    ],
    'imagick::compositeimagegravity' => [
      0 => 'bool',
      'image' => 'Imagick',
      'composite_constant' => 'int',
      'gravity' => 'int',
    ],
    'imagick::contrastimage' => [
      0 => 'bool',
      'sharpen' => 'bool',
    ],
    'imagick::contraststretchimage' => [
      0 => 'bool',
      'black_point' => 'float',
      'white_point' => 'float',
      'channel=' => 'int',
    ],
    'imagick::convolveimage' => [
      0 => 'bool',
      'kernel' => 'ImagickKernel',
      'channel=' => 'int',
    ],
    'imagick::count' => [
      0 => 'int',
      'mode=' => 'int',
    ],
    'imagick::cropimage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::cropthumbnailimage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'legacy=' => 'bool',
    ],
    'imagick::current' => [
      0 => 'Imagick',
    ],
    'imagick::cyclecolormapimage' => [
      0 => 'bool',
      'displace' => 'int',
    ],
    'imagick::decipherimage' => [
      0 => 'bool',
      'passphrase' => 'string',
    ],
    'imagick::deconstructimages' => [
      0 => 'Imagick',
    ],
    'imagick::deleteimageartifact' => [
      0 => 'bool',
      'artifact' => 'string',
    ],
    'imagick::deleteimageproperty' => [
      0 => 'bool',
      'name' => 'string',
    ],
    'imagick::deskewimage' => [
      0 => 'bool',
      'threshold' => 'float',
    ],
    'imagick::despeckleimage' => [
      0 => 'bool',
    ],
    'imagick::destroy' => [
      0 => 'bool',
    ],
    'imagick::displayimage' => [
      0 => 'bool',
      'servername' => 'string',
    ],
    'imagick::displayimages' => [
      0 => 'bool',
      'servername' => 'string',
    ],
    'imagick::distortimage' => [
      0 => 'bool',
      'distortion' => 'int',
      'arguments' => 'array<array-key, mixed>',
      'bestfit' => 'bool',
    ],
    'imagick::drawimage' => [
      0 => 'bool',
      'drawing' => 'ImagickDraw',
    ],
    'imagick::edgeimage' => [
      0 => 'bool',
      'radius' => 'float',
    ],
    'imagick::embossimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
    ],
    'imagick::encipherimage' => [
      0 => 'bool',
      'passphrase' => 'string',
    ],
    'imagick::enhanceimage' => [
      0 => 'bool',
    ],
    'imagick::equalizeimage' => [
      0 => 'bool',
    ],
    'imagick::evaluateimage' => [
      0 => 'bool',
      'evaluate' => 'int',
      'constant' => 'float',
      'channel=' => 'int',
    ],
    'imagick::evaluateimages' => [
      0 => 'Imagick',
      'evaluate' => 'int',
    ],
    'imagick::exportimagepixels' => [
      0 => 'list<int>',
      'x' => 'int',
      'y' => 'int',
      'width' => 'int',
      'height' => 'int',
      'map' => 'string',
      'pixelstorage' => 'int',
    ],
    'imagick::extentimage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::flattenimages' => [
      0 => 'Imagick',
    ],
    'imagick::flipimage' => [
      0 => 'bool',
    ],
    'imagick::floodfillpaintimage' => [
      0 => 'bool',
      'fill_color' => 'ImagickPixel|string',
      'fuzz' => 'float',
      'border_color' => 'ImagickPixel|string',
      'x' => 'int',
      'y' => 'int',
      'invert' => 'bool',
      'channel=' => 'int|null',
    ],
    'imagick::flopimage' => [
      0 => 'bool',
    ],
    'imagick::forwardfouriertransformimage' => [
      0 => 'bool',
      'magnitude' => 'bool',
    ],
    'imagick::frameimage' => [
      0 => 'bool',
      'matte_color' => 'ImagickPixel|string',
      'width' => 'int',
      'height' => 'int',
      'inner_bevel' => 'int',
      'outer_bevel' => 'int',
    ],
    'imagick::functionimage' => [
      0 => 'bool',
      'function' => 'int',
      'parameters' => 'array<array-key, mixed>',
      'channel=' => 'int',
    ],
    'imagick::fximage' => [
      0 => 'Imagick',
      'expression' => 'string',
      'channel=' => 'int',
    ],
    'imagick::gammaimage' => [
      0 => 'bool',
      'gamma' => 'float',
      'channel=' => 'int',
    ],
    'imagick::gaussianblurimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'channel=' => 'int',
    ],
    'imagick::getcolorspace' => [
      0 => 'int',
    ],
    'imagick::getcompression' => [
      0 => 'int',
    ],
    'imagick::getcompressionquality' => [
      0 => 'int',
    ],
    'imagick::getconfigureoptions' => [
      0 => 'array<array-key, mixed>',
      'pattern=' => 'string',
    ],
    'imagick::getcopyright' => [
      0 => 'string',
    ],
    'imagick::getfeatures' => [
      0 => 'string',
    ],
    'imagick::getfilename' => [
      0 => 'string',
    ],
    'imagick::getfont' => [
      0 => 'string',
    ],
    'imagick::getformat' => [
      0 => 'string',
    ],
    'imagick::getgravity' => [
      0 => 'int',
    ],
    'imagick::gethdrienabled' => [
      0 => 'bool',
    ],
    'imagick::gethomeurl' => [
      0 => 'string',
    ],
    'imagick::getimage' => [
      0 => 'Imagick',
    ],
    'imagick::getimagealphachannel' => [
      0 => 'bool',
    ],
    'imagick::getimageartifact' => [
      0 => 'null|string',
      'artifact' => 'string',
    ],
    'imagick::getimagebackgroundcolor' => [
      0 => 'ImagickPixel',
    ],
    'imagick::getimageblob' => [
      0 => 'string',
    ],
    'imagick::getimageblueprimary' => [
      0 => 'array{x: float, y: float}',
    ],
    'imagick::getimagebordercolor' => [
      0 => 'ImagickPixel',
    ],
    'imagick::getimagechanneldepth' => [
      0 => 'int',
      'channel' => 'int',
    ],
    'imagick::getimagechanneldistortion' => [
      0 => 'float',
      'reference' => 'Imagick',
      'channel' => 'int',
      'metric' => 'int',
    ],
    'imagick::getimagechanneldistortions' => [
      0 => 'float',
      'reference_image' => 'Imagick',
      'metric' => 'int',
      'channel=' => 'int',
    ],
    'imagick::getimagechannelkurtosis' => [
      0 => 'array{kurtosis: float, skewness: float}',
      'channel=' => 'int',
    ],
    'imagick::getimagechannelmean' => [
      0 => 'array{mean: float, standardDeviation: float}',
      'channel' => 'int',
    ],
    'imagick::getimagechannelrange' => [
      0 => 'array{maxima: float, minima: float}',
      'channel' => 'int',
    ],
    'imagick::getimagechannelstatistics' => [
      0 => 'array<int, array{depth: int, maxima: float, mean: float, minima: float, standardDeviation: float}>',
    ],
    'imagick::getimagecolormapcolor' => [
      0 => 'ImagickPixel',
      'index' => 'int',
    ],
    'imagick::getimagecolors' => [
      0 => 'int',
    ],
    'imagick::getimagecolorspace' => [
      0 => 'int',
    ],
    'imagick::getimagecompose' => [
      0 => 'int',
    ],
    'imagick::getimagecompression' => [
      0 => 'int',
    ],
    'imagick::getimagecompressionquality' => [
      0 => 'int',
    ],
    'imagick::getimagedelay' => [
      0 => 'int',
    ],
    'imagick::getimagedepth' => [
      0 => 'int',
    ],
    'imagick::getimagedispose' => [
      0 => 'int',
    ],
    'imagick::getimagedistortion' => [
      0 => 'float',
      'reference' => 'Imagick',
      'metric' => 'int',
    ],
    'imagick::getimagefilename' => [
      0 => 'string',
    ],
    'imagick::getimageformat' => [
      0 => 'string',
    ],
    'imagick::getimagegamma' => [
      0 => 'float',
    ],
    'imagick::getimagegeometry' => [
      0 => 'array{height: int, width: int}',
    ],
    'imagick::getimagegravity' => [
      0 => 'int',
    ],
    'imagick::getimagegreenprimary' => [
      0 => 'array{x: float, y: float}',
    ],
    'imagick::getimageheight' => [
      0 => 'int',
    ],
    'imagick::getimagehistogram' => [
      0 => 'list<ImagickPixel>',
    ],
    'imagick::getimageindex' => [
      0 => 'int',
    ],
    'imagick::getimageinterlacescheme' => [
      0 => 'int',
    ],
    'imagick::getimageinterpolatemethod' => [
      0 => 'int',
    ],
    'imagick::getimageiterations' => [
      0 => 'int',
    ],
    'imagick::getimagelength' => [
      0 => 'int',
    ],
    'imagick::getimagemimetype' => [
      0 => 'string',
    ],
    'imagick::getimageorientation' => [
      0 => 'int',
    ],
    'imagick::getimagepage' => [
      0 => 'array{height: int, width: int, x: int, y: int}',
    ],
    'imagick::getimagepixelcolor' => [
      0 => 'ImagickPixel',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::getimageprofile' => [
      0 => 'string',
      'name' => 'string',
    ],
    'imagick::getimageprofiles' => [
      0 => 'array<array-key, mixed>',
      'pattern=' => 'string',
      'include_values=' => 'bool',
    ],
    'imagick::getimageproperties' => [
      0 => 'array<int|string, string>',
      'pattern=' => 'string',
      'include_values=' => 'bool',
    ],
    'imagick::getimageproperty' => [
      0 => 'string',
      'name' => 'string',
    ],
    'imagick::getimageredprimary' => [
      0 => 'array{x: float, y: float}',
    ],
    'imagick::getimageregion' => [
      0 => 'Imagick',
      'width' => 'int',
      'height' => 'int',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::getimagerenderingintent' => [
      0 => 'int',
    ],
    'imagick::getimageresolution' => [
      0 => 'array{x: float, y: float}',
    ],
    'imagick::getimagesblob' => [
      0 => 'string',
    ],
    'imagick::getimagescene' => [
      0 => 'int',
    ],
    'imagick::getimagesignature' => [
      0 => 'string',
    ],
    'imagick::getimagesize' => [
      0 => 'int',
    ],
    'imagick::getimagetickspersecond' => [
      0 => 'int',
    ],
    'imagick::getimagetotalinkdensity' => [
      0 => 'float',
    ],
    'imagick::getimagetype' => [
      0 => 'int',
    ],
    'imagick::getimageunits' => [
      0 => 'int',
    ],
    'imagick::getimagevirtualpixelmethod' => [
      0 => 'int',
    ],
    'imagick::getimagewhitepoint' => [
      0 => 'array{x: float, y: float}',
    ],
    'imagick::getimagewidth' => [
      0 => 'int',
    ],
    'imagick::getinterlacescheme' => [
      0 => 'int',
    ],
    'imagick::getiteratorindex' => [
      0 => 'int',
    ],
    'imagick::getnumberimages' => [
      0 => 'int',
    ],
    'imagick::getoption' => [
      0 => 'string',
      'key' => 'string',
    ],
    'imagick::getpackagename' => [
      0 => 'string',
    ],
    'imagick::getpage' => [
      0 => 'array{height: int, width: int, x: int, y: int}',
    ],
    'imagick::getpixeliterator' => [
      0 => 'ImagickPixelIterator',
    ],
    'imagick::getpixelregioniterator' => [
      0 => 'ImagickPixelIterator',
      'x' => 'int',
      'y' => 'int',
      'columns' => 'int',
      'rows' => 'int',
    ],
    'imagick::getpointsize' => [
      0 => 'float',
    ],
    'imagick::getquantum' => [
      0 => 'int',
    ],
    'imagick::getquantumdepth' => [
      0 => 'array{quantumDepthLong: int, quantumDepthString: string}',
    ],
    'imagick::getquantumrange' => [
      0 => 'array{quantumRangeLong: int, quantumRangeString: string}',
    ],
    'imagick::getregistry' => [
      0 => 'false|string',
      'key' => 'string',
    ],
    'imagick::getreleasedate' => [
      0 => 'string',
    ],
    'imagick::getresource' => [
      0 => 'int',
      'type' => 'int',
    ],
    'imagick::getresourcelimit' => [
      0 => 'float',
      'type' => 'int',
    ],
    'imagick::getsamplingfactors' => [
      0 => 'array<array-key, mixed>',
    ],
    'imagick::getsize' => [
      0 => 'array{columns: int, rows: int}',
    ],
    'imagick::getsizeoffset' => [
      0 => 'int',
    ],
    'imagick::getversion' => [
      0 => 'array{versionNumber: int, versionString: string}',
    ],
    'imagick::haldclutimage' => [
      0 => 'bool',
      'clut' => 'Imagick',
      'channel=' => 'int',
    ],
    'imagick::hasnextimage' => [
      0 => 'bool',
    ],
    'imagick::haspreviousimage' => [
      0 => 'bool',
    ],
    'imagick::identifyformat' => [
      0 => 'string',
      'format' => 'string',
    ],
    'imagick::identifyimage' => [
      0 => 'array<string, mixed>',
      'append_raw_output=' => 'bool',
    ],
    'imagick::identifyimagetype' => [
      0 => 'int',
    ],
    'imagick::implodeimage' => [
      0 => 'bool',
      'radius' => 'float',
    ],
    'imagick::importimagepixels' => [
      0 => 'bool',
      'x' => 'int',
      'y' => 'int',
      'width' => 'int',
      'height' => 'int',
      'map' => 'string',
      'pixelstorage' => 'int',
      'pixels' => 'list<int>',
    ],
    'imagick::inversefouriertransformimage' => [
      0 => 'bool',
      'complement' => 'Imagick',
      'magnitude' => 'bool',
    ],
    'imagick::key' => [
      0 => 'int',
    ],
    'imagick::labelimage' => [
      0 => 'bool',
      'label' => 'string',
    ],
    'imagick::levelimage' => [
      0 => 'bool',
      'black_point' => 'float',
      'gamma' => 'float',
      'white_point' => 'float',
      'channel=' => 'int',
    ],
    'imagick::linearstretchimage' => [
      0 => 'bool',
      'black_point' => 'float',
      'white_point' => 'float',
    ],
    'imagick::liquidrescaleimage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'delta_x' => 'float',
      'rigidity' => 'float',
    ],
    'imagick::listregistry' => [
      0 => 'array<array-key, mixed>',
    ],
    'imagick::localcontrastimage' => [
      0 => 'bool',
      'radius' => 'float',
      'strength' => 'float',
    ],
    'imagick::magnifyimage' => [
      0 => 'bool',
    ],
    'imagick::mergeimagelayers' => [
      0 => 'Imagick',
      'layermethod' => 'int',
    ],
    'imagick::minifyimage' => [
      0 => 'bool',
    ],
    'imagick::modulateimage' => [
      0 => 'bool',
      'brightness' => 'float',
      'saturation' => 'float',
      'hue' => 'float',
    ],
    'imagick::montageimage' => [
      0 => 'Imagick',
      'settings' => 'ImagickDraw',
      'tile_geometry' => 'string',
      'thumbnail_geometry' => 'string',
      'monatgemode' => 'int',
      'frame' => 'string',
    ],
    'imagick::morphimages' => [
      0 => 'Imagick',
      'number_frames' => 'int',
    ],
    'imagick::morphology' => [
      0 => 'bool',
      'morphology' => 'int',
      'iterations' => 'int',
      'kernel' => 'ImagickKernel',
      'channel=' => 'int',
    ],
    'imagick::motionblurimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'angle' => 'float',
      'channel=' => 'int',
    ],
    'imagick::negateimage' => [
      0 => 'bool',
      'gray' => 'bool',
      'channel=' => 'int',
    ],
    'imagick::newimage' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
      'background_color' => 'ImagickPixel|string',
      'format=' => 'null|string',
    ],
    'imagick::newpseudoimage' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
      'pseudo_format' => 'string',
    ],
    'imagick::next' => [
      0 => 'void',
    ],
    'imagick::nextimage' => [
      0 => 'bool',
    ],
    'imagick::normalizeimage' => [
      0 => 'bool',
      'channel=' => 'int',
    ],
    'imagick::oilpaintimage' => [
      0 => 'bool',
      'radius' => 'float',
    ],
    'imagick::opaquepaintimage' => [
      0 => 'bool',
      'target_color' => 'ImagickPixel|string',
      'fill_color' => 'ImagickPixel|string',
      'fuzz' => 'float',
      'invert' => 'bool',
      'channel=' => 'int',
    ],
    'imagick::optimizeimagelayers' => [
      0 => 'Imagick',
    ],
    'imagick::pingimage' => [
      0 => 'bool',
      'filename' => 'string',
    ],
    'imagick::pingimageblob' => [
      0 => 'bool',
      'image' => 'string',
    ],
    'imagick::pingimagefile' => [
      0 => 'bool',
      'filehandle' => 'resource',
      'filename=' => 'null|string',
    ],
    'imagick::polaroidimage' => [
      0 => 'bool',
      'settings' => 'ImagickDraw',
      'angle' => 'float',
    ],
    'imagick::posterizeimage' => [
      0 => 'bool',
      'levels' => 'int',
      'dither' => 'bool',
    ],
    'imagick::previewimages' => [
      0 => 'bool',
      'preview' => 'int',
    ],
    'imagick::previousimage' => [
      0 => 'bool',
    ],
    'imagick::profileimage' => [
      0 => 'bool',
      'name' => 'string',
      'profile' => 'null|string',
    ],
    'imagick::quantizeimage' => [
      0 => 'bool',
      'number_colors' => 'int',
      'colorspace' => 'int',
      'tree_depth' => 'int',
      'dither' => 'bool',
      'measure_error' => 'bool',
    ],
    'imagick::quantizeimages' => [
      0 => 'bool',
      'number_colors' => 'int',
      'colorspace' => 'int',
      'tree_depth' => 'int',
      'dither' => 'bool',
      'measure_error' => 'bool',
    ],
    'imagick::queryfontmetrics' => [
      0 => 'array<array-key, mixed>',
      'settings' => 'ImagickDraw',
      'text' => 'string',
      'multiline=' => 'bool|null',
    ],
    'imagick::queryfonts' => [
      0 => 'array<array-key, mixed>',
      'pattern=' => 'string',
    ],
    'imagick::queryformats' => [
      0 => 'list<string>',
      'pattern=' => 'string',
    ],
    'imagick::raiseimage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'x' => 'int',
      'y' => 'int',
      'raise' => 'bool',
    ],
    'imagick::randomthresholdimage' => [
      0 => 'bool',
      'low' => 'float',
      'high' => 'float',
      'channel=' => 'int',
    ],
    'imagick::readimage' => [
      0 => 'bool',
      'filename' => 'string',
    ],
    'imagick::readimageblob' => [
      0 => 'bool',
      'image' => 'string',
      'filename=' => 'null|string',
    ],
    'imagick::readimagefile' => [
      0 => 'bool',
      'filehandle' => 'resource',
      'filename=' => 'null|string',
    ],
    'imagick::readimages' => [
      0 => 'bool',
      'filenames' => 'array<array-key, mixed>',
    ],
    'imagick::remapimage' => [
      0 => 'bool',
      'replacement' => 'Imagick',
      'dither_method' => 'int',
    ],
    'imagick::removeimage' => [
      0 => 'bool',
    ],
    'imagick::removeimageprofile' => [
      0 => 'string',
      'name' => 'string',
    ],
    'imagick::resampleimage' => [
      0 => 'bool',
      'x_resolution' => 'float',
      'y_resolution' => 'float',
      'filter' => 'int',
      'blur' => 'float',
    ],
    'imagick::resetimagepage' => [
      0 => 'bool',
      'page' => 'string',
    ],
    'imagick::resizeimage' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
      'filter' => 'int',
      'blur' => 'float',
      'bestfit=' => 'bool',
      'legacy=' => 'bool',
    ],
    'imagick::rewind' => [
      0 => 'void',
    ],
    'imagick::rollimage' => [
      0 => 'bool',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::rotateimage' => [
      0 => 'bool',
      'background_color' => 'ImagickPixel|string',
      'degrees' => 'float',
    ],
    'imagick::rotationalblurimage' => [
      0 => 'bool',
      'angle' => 'float',
      'channel=' => 'int',
    ],
    'imagick::roundcorners' => [
      0 => 'bool',
      'x_rounding' => 'float',
      'y_rounding' => 'float',
      'stroke_width=' => 'float',
      'displace=' => 'float',
      'size_correction=' => 'float',
    ],
    'imagick::sampleimage' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
    ],
    'imagick::scaleimage' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
      'bestfit=' => 'bool',
      'legacy=' => 'bool',
    ],
    'imagick::segmentimage' => [
      0 => 'bool',
      'colorspace' => 'int',
      'cluster_threshold' => 'float',
      'smooth_threshold' => 'float',
      'verbose=' => 'bool',
    ],
    'imagick::selectiveblurimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'threshold' => 'float',
      'channel=' => 'int',
    ],
    'imagick::separateimagechannel' => [
      0 => 'bool',
      'channel' => 'int',
    ],
    'imagick::sepiatoneimage' => [
      0 => 'bool',
      'threshold' => 'float',
    ],
    'imagick::setantialias' => [
      0 => 'void',
      'antialias' => 'bool',
    ],
    'imagick::setbackgroundcolor' => [
      0 => 'bool',
      'background_color' => 'ImagickPixel|string',
    ],
    'imagick::setcolorspace' => [
      0 => 'bool',
      'colorspace' => 'int',
    ],
    'imagick::setcompression' => [
      0 => 'bool',
      'compression' => 'int',
    ],
    'imagick::setcompressionquality' => [
      0 => 'bool',
      'quality' => 'int',
    ],
    'imagick::setfilename' => [
      0 => 'bool',
      'filename' => 'string',
    ],
    'imagick::setfirstiterator' => [
      0 => 'bool',
    ],
    'imagick::setfont' => [
      0 => 'bool',
      'font' => 'string',
    ],
    'imagick::setformat' => [
      0 => 'bool',
      'format' => 'string',
    ],
    'imagick::setgravity' => [
      0 => 'bool',
      'gravity' => 'int',
    ],
    'imagick::setimage' => [
      0 => 'bool',
      'image' => 'Imagick',
    ],
    'imagick::setimagealpha' => [
      0 => 'bool',
      'alpha' => 'float',
    ],
    'imagick::setimagealphachannel' => [
      0 => 'bool',
      'alphachannel' => 'int',
    ],
    'imagick::setimageartifact' => [
      0 => 'bool',
      'artifact' => 'string',
      'value' => 'null|string',
    ],
    'imagick::setimagebackgroundcolor' => [
      0 => 'bool',
      'background_color' => 'ImagickPixel|string',
    ],
    'imagick::setimageblueprimary' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
      'z' => 'float',
    ],
    'imagick::setimagebordercolor' => [
      0 => 'bool',
      'border_color' => 'ImagickPixel|string',
    ],
    'imagick::setimagechanneldepth' => [
      0 => 'bool',
      'channel' => 'int',
      'depth' => 'int',
    ],
    'imagick::setimagechannelmask' => [
      0 => 'int',
      'channel' => 'int',
    ],
    'imagick::setimagecolormapcolor' => [
      0 => 'bool',
      'index' => 'int',
      'color' => 'ImagickPixel',
    ],
    'imagick::setimagecolorspace' => [
      0 => 'bool',
      'colorspace' => 'int',
    ],
    'imagick::setimagecompose' => [
      0 => 'bool',
      'compose' => 'int',
    ],
    'imagick::setimagecompression' => [
      0 => 'bool',
      'compression' => 'int',
    ],
    'imagick::setimagecompressionquality' => [
      0 => 'bool',
      'quality' => 'int',
    ],
    'imagick::setimagedelay' => [
      0 => 'bool',
      'delay' => 'int',
    ],
    'imagick::setimagedepth' => [
      0 => 'bool',
      'depth' => 'int',
    ],
    'imagick::setimagedispose' => [
      0 => 'bool',
      'dispose' => 'int',
    ],
    'imagick::setimageextent' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
    ],
    'imagick::setimagefilename' => [
      0 => 'bool',
      'filename' => 'string',
    ],
    'imagick::setimageformat' => [
      0 => 'bool',
      'format' => 'string',
    ],
    'imagick::setimagegamma' => [
      0 => 'bool',
      'gamma' => 'float',
    ],
    'imagick::setimagegravity' => [
      0 => 'bool',
      'gravity' => 'int',
    ],
    'imagick::setimagegreenprimary' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
      'z' => 'float',
    ],
    'imagick::setimageindex' => [
      0 => 'bool',
      'index' => 'int',
    ],
    'imagick::setimageinterlacescheme' => [
      0 => 'bool',
      'interlace' => 'int',
    ],
    'imagick::setimageinterpolatemethod' => [
      0 => 'bool',
      'method' => 'int',
    ],
    'imagick::setimageiterations' => [
      0 => 'bool',
      'iterations' => 'int',
    ],
    'imagick::setimagematte' => [
      0 => 'bool',
      'matte' => 'bool',
    ],
    'imagick::setimagemattecolor' => [
      0 => 'bool',
      'matte_color' => 'ImagickPixel|string',
    ],
    'imagick::setimageorientation' => [
      0 => 'bool',
      'orientation' => 'int',
    ],
    'imagick::setimagepage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::setimageprofile' => [
      0 => 'bool',
      'name' => 'string',
      'profile' => 'string',
    ],
    'imagick::setimageproperty' => [
      0 => 'bool',
      'name' => 'string',
      'value' => 'string',
    ],
    'imagick::setimageredprimary' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
      'z' => 'float',
    ],
    'imagick::setimagerenderingintent' => [
      0 => 'bool',
      'rendering_intent' => 'int',
    ],
    'imagick::setimageresolution' => [
      0 => 'bool',
      'x_resolution' => 'float',
      'y_resolution' => 'float',
    ],
    'imagick::setimagescene' => [
      0 => 'bool',
      'scene' => 'int',
    ],
    'imagick::setimagetickspersecond' => [
      0 => 'bool',
      'ticks_per_second' => 'int',
    ],
    'imagick::setimagetype' => [
      0 => 'bool',
      'image_type' => 'int',
    ],
    'imagick::setimageunits' => [
      0 => 'bool',
      'units' => 'int',
    ],
    'imagick::setimagevirtualpixelmethod' => [
      0 => 'bool',
      'method' => 'int',
    ],
    'imagick::setimagewhitepoint' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
      'z' => 'float',
    ],
    'imagick::setinterlacescheme' => [
      0 => 'bool',
      'interlace' => 'int',
    ],
    'imagick::setiteratorindex' => [
      0 => 'bool',
      'index' => 'int',
    ],
    'imagick::setlastiterator' => [
      0 => 'bool',
    ],
    'imagick::setoption' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'string',
    ],
    'imagick::setpage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::setpointsize' => [
      0 => 'bool',
      'point_size' => 'float',
    ],
    'imagick::setprogressmonitor' => [
      0 => 'bool',
      'callback' => 'callable[impure]',
    ],
    'imagick::setregistry' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'string',
    ],
    'imagick::setresolution' => [
      0 => 'bool',
      'x_resolution' => 'float',
      'y_resolution' => 'float',
    ],
    'imagick::setresourcelimit' => [
      0 => 'bool',
      'type' => 'int',
      'limit' => 'int',
    ],
    'imagick::setsamplingfactors' => [
      0 => 'bool',
      'factors' => 'list<string>',
    ],
    'imagick::setsize' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
    ],
    'imagick::setsizeoffset' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
      'offset' => 'int',
    ],
    'imagick::settype' => [
      0 => 'bool',
      'imgtype' => 'int',
    ],
    'imagick::shadeimage' => [
      0 => 'bool',
      'gray' => 'bool',
      'azimuth' => 'float',
      'elevation' => 'float',
    ],
    'imagick::shadowimage' => [
      0 => 'bool',
      'opacity' => 'float',
      'sigma' => 'float',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::sharpenimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'channel=' => 'int',
    ],
    'imagick::shaveimage' => [
      0 => 'bool',
      'columns' => 'int',
      'rows' => 'int',
    ],
    'imagick::shearimage' => [
      0 => 'bool',
      'background_color' => 'ImagickPixel|string',
      'x_shear' => 'float',
      'y_shear' => 'float',
    ],
    'imagick::sigmoidalcontrastimage' => [
      0 => 'bool',
      'sharpen' => 'bool',
      'alpha' => 'float',
      'beta' => 'float',
      'channel=' => 'int',
    ],
    'imagick::similarityimage' => [
      0 => 'Imagick',
      'image' => 'Imagick',
      '&offset=' => 'array<array-key, mixed>',
      '&similarity=' => 'float',
      'threshold=' => 'float',
      'metric=' => 'int',
    ],
    'imagick::sketchimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'angle' => 'float',
    ],
    'imagick::smushimages' => [
      0 => 'Imagick',
      'stack' => 'bool',
      'offset' => 'int',
    ],
    'imagick::solarizeimage' => [
      0 => 'bool',
      'threshold' => 'int',
    ],
    'imagick::sparsecolorimage' => [
      0 => 'bool',
      'sparsecolormethod' => 'int',
      'arguments' => 'array<array-key, mixed>',
      'channel=' => 'int',
    ],
    'imagick::spliceimage' => [
      0 => 'bool',
      'width' => 'int',
      'height' => 'int',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::spreadimage' => [
      0 => 'bool',
      'radius' => 'float',
    ],
    'imagick::statisticimage' => [
      0 => 'bool',
      'type' => 'int',
      'width' => 'int',
      'height' => 'int',
      'channel=' => 'int',
    ],
    'imagick::steganoimage' => [
      0 => 'Imagick',
      'watermark' => 'Imagick',
      'offset' => 'int',
    ],
    'imagick::stereoimage' => [
      0 => 'bool',
      'offset_image' => 'Imagick',
    ],
    'imagick::stripimage' => [
      0 => 'bool',
    ],
    'imagick::subimagematch' => [
      0 => 'Imagick',
      'image' => 'Imagick',
      '&w offset=' => 'array<array-key, mixed>',
      '&w similarity=' => 'float',
      'threshold=' => 'float',
      'metric=' => 'int',
    ],
    'imagick::swirlimage' => [
      0 => 'bool',
      'degrees' => 'float',
    ],
    'imagick::textureimage' => [
      0 => 'Imagick',
      'texture' => 'Imagick',
    ],
    'imagick::thresholdimage' => [
      0 => 'bool',
      'threshold' => 'float',
      'channel=' => 'int',
    ],
    'imagick::thumbnailimage' => [
      0 => 'bool',
      'columns' => 'int|null',
      'rows' => 'int|null',
      'bestfit=' => 'bool',
      'fill=' => 'bool',
      'legacy=' => 'bool',
    ],
    'imagick::tintimage' => [
      0 => 'bool',
      'tint_color' => 'ImagickPixel|string',
      'opacity_color' => 'ImagickPixel|string',
      'legacy=' => 'bool',
    ],
    'imagick::transformimagecolorspace' => [
      0 => 'bool',
      'colorspace' => 'int',
    ],
    'imagick::transparentpaintimage' => [
      0 => 'bool',
      'target_color' => 'ImagickPixel|string',
      'alpha' => 'float',
      'fuzz' => 'float',
      'invert' => 'bool',
    ],
    'imagick::transposeimage' => [
      0 => 'bool',
    ],
    'imagick::transverseimage' => [
      0 => 'bool',
    ],
    'imagick::trimimage' => [
      0 => 'bool',
      'fuzz' => 'float',
    ],
    'imagick::uniqueimagecolors' => [
      0 => 'bool',
    ],
    'imagick::unsharpmaskimage' => [
      0 => 'bool',
      'radius' => 'float',
      'sigma' => 'float',
      'amount' => 'float',
      'threshold' => 'float',
      'channel=' => 'int',
    ],
    'imagick::valid' => [
      0 => 'bool',
    ],
    'imagick::vignetteimage' => [
      0 => 'bool',
      'black_point' => 'float',
      'white_point' => 'float',
      'x' => 'int',
      'y' => 'int',
    ],
    'imagick::waveimage' => [
      0 => 'bool',
      'amplitude' => 'float',
      'length' => 'float',
    ],
    'imagick::whitethresholdimage' => [
      0 => 'bool',
      'threshold_color' => 'ImagickPixel|string',
    ],
    'imagick::writeimage' => [
      0 => 'bool',
      'filename=' => 'null|string',
    ],
    'imagick::writeimagefile' => [
      0 => 'bool',
      'filehandle' => 'resource',
      'format=' => 'null|string',
    ],
    'imagick::writeimages' => [
      0 => 'bool',
      'filename' => 'string',
      'adjoin' => 'bool',
    ],
    'imagick::writeimagesfile' => [
      0 => 'bool',
      'filehandle' => 'resource',
      'format=' => 'null|string',
    ],
    'imagickdraw::affine' => [
      0 => 'bool',
      'affine' => 'array<string, float>',
    ],
    'imagickdraw::annotation' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
      'text' => 'string',
    ],
    'imagickdraw::arc' => [
      0 => 'bool',
      'start_x' => 'float',
      'start_y' => 'float',
      'end_x' => 'float',
      'end_y' => 'float',
      'start_angle' => 'float',
      'end_angle' => 'float',
    ],
    'imagickdraw::bezier' => [
      0 => 'bool',
      'coordinates' => 'list<array{x: float, y: float}>',
    ],
    'imagickdraw::circle' => [
      0 => 'bool',
      'origin_x' => 'float',
      'origin_y' => 'float',
      'perimeter_x' => 'float',
      'perimeter_y' => 'float',
    ],
    'imagickdraw::clear' => [
      0 => 'bool',
    ],
    'imagickdraw::clone' => [
      0 => 'ImagickDraw',
    ],
    'imagickdraw::color' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
      'paint' => 'int',
    ],
    'imagickdraw::comment' => [
      0 => 'bool',
      'comment' => 'string',
    ],
    'imagickdraw::composite' => [
      0 => 'bool',
      'composite' => 'int',
      'x' => 'float',
      'y' => 'float',
      'width' => 'float',
      'height' => 'float',
      'image' => 'Imagick',
    ],
    'imagickdraw::destroy' => [
      0 => 'bool',
    ],
    'imagickdraw::ellipse' => [
      0 => 'bool',
      'origin_x' => 'float',
      'origin_y' => 'float',
      'radius_x' => 'float',
      'radius_y' => 'float',
      'angle_start' => 'float',
      'angle_end' => 'float',
    ],
    'imagickdraw::getbordercolor' => [
      0 => 'ImagickPixel',
    ],
    'imagickdraw::getclippath' => [
      0 => 'false|string',
    ],
    'imagickdraw::getcliprule' => [
      0 => 'int',
    ],
    'imagickdraw::getclipunits' => [
      0 => 'int',
    ],
    'imagickdraw::getdensity' => [
      0 => 'null|string',
    ],
    'imagickdraw::getfillcolor' => [
      0 => 'ImagickPixel',
    ],
    'imagickdraw::getfillopacity' => [
      0 => 'float',
    ],
    'imagickdraw::getfillrule' => [
      0 => 'int',
    ],
    'imagickdraw::getfont' => [
      0 => 'string',
    ],
    'imagickdraw::getfontfamily' => [
      0 => 'string',
    ],
    'imagickdraw::getfontresolution' => [
      0 => 'array<array-key, mixed>',
    ],
    'imagickdraw::getfontsize' => [
      0 => 'float',
    ],
    'imagickdraw::getfontstretch' => [
      0 => 'int',
    ],
    'imagickdraw::getfontstyle' => [
      0 => 'int',
    ],
    'imagickdraw::getfontweight' => [
      0 => 'int',
    ],
    'imagickdraw::getgravity' => [
      0 => 'int',
    ],
    'imagickdraw::getopacity' => [
      0 => 'float',
    ],
    'imagickdraw::getstrokeantialias' => [
      0 => 'bool',
    ],
    'imagickdraw::getstrokecolor' => [
      0 => 'ImagickPixel',
    ],
    'imagickdraw::getstrokedasharray' => [
      0 => 'array<array-key, mixed>',
    ],
    'imagickdraw::getstrokedashoffset' => [
      0 => 'float',
    ],
    'imagickdraw::getstrokelinecap' => [
      0 => 'int',
    ],
    'imagickdraw::getstrokelinejoin' => [
      0 => 'int',
    ],
    'imagickdraw::getstrokemiterlimit' => [
      0 => 'int',
    ],
    'imagickdraw::getstrokeopacity' => [
      0 => 'float',
    ],
    'imagickdraw::getstrokewidth' => [
      0 => 'float',
    ],
    'imagickdraw::gettextalignment' => [
      0 => 'int',
    ],
    'imagickdraw::gettextantialias' => [
      0 => 'bool',
    ],
    'imagickdraw::gettextdecoration' => [
      0 => 'int',
    ],
    'imagickdraw::gettextdirection' => [
      0 => 'int',
    ],
    'imagickdraw::gettextencoding' => [
      0 => 'false|string',
    ],
    'imagickdraw::gettextinterlinespacing' => [
      0 => 'float',
    ],
    'imagickdraw::gettextinterwordspacing' => [
      0 => 'float',
    ],
    'imagickdraw::gettextkerning' => [
      0 => 'float',
    ],
    'imagickdraw::gettextundercolor' => [
      0 => 'ImagickPixel',
    ],
    'imagickdraw::getvectorgraphics' => [
      0 => 'string',
    ],
    'imagickdraw::line' => [
      0 => 'bool',
      'start_x' => 'float',
      'start_y' => 'float',
      'end_x' => 'float',
      'end_y' => 'float',
    ],
    'imagickdraw::pathclose' => [
      0 => 'bool',
    ],
    'imagickdraw::pathcurvetoabsolute' => [
      0 => 'bool',
      'x1' => 'float',
      'y1' => 'float',
      'x2' => 'float',
      'y2' => 'float',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathcurvetoquadraticbezierabsolute' => [
      0 => 'bool',
      'x1' => 'float',
      'y1' => 'float',
      'x_end' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathcurvetoquadraticbezierrelative' => [
      0 => 'bool',
      'x1' => 'float',
      'y1' => 'float',
      'x_end' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathcurvetoquadraticbeziersmoothabsolute' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathcurvetoquadraticbeziersmoothrelative' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathcurvetorelative' => [
      0 => 'bool',
      'x1' => 'float',
      'y1' => 'float',
      'x2' => 'float',
      'y2' => 'float',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathcurvetosmoothabsolute' => [
      0 => 'bool',
      'x2' => 'float',
      'y2' => 'float',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathcurvetosmoothrelative' => [
      0 => 'bool',
      'x2' => 'float',
      'y2' => 'float',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathellipticarcabsolute' => [
      0 => 'bool',
      'rx' => 'float',
      'ry' => 'float',
      'x_axis_rotation' => 'float',
      'large_arc' => 'bool',
      'sweep' => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathellipticarcrelative' => [
      0 => 'bool',
      'rx' => 'float',
      'ry' => 'float',
      'x_axis_rotation' => 'float',
      'large_arc' => 'bool',
      'sweep' => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathfinish' => [
      0 => 'bool',
    ],
    'imagickdraw::pathlinetoabsolute' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathlinetohorizontalabsolute' => [
      0 => 'bool',
      'x' => 'float',
    ],
    'imagickdraw::pathlinetohorizontalrelative' => [
      0 => 'bool',
      'x' => 'float',
    ],
    'imagickdraw::pathlinetorelative' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathlinetoverticalabsolute' => [
      0 => 'bool',
      'y' => 'float',
    ],
    'imagickdraw::pathlinetoverticalrelative' => [
      0 => 'bool',
      'y' => 'float',
    ],
    'imagickdraw::pathmovetoabsolute' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathmovetorelative' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::pathstart' => [
      0 => 'bool',
    ],
    'imagickdraw::point' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::polygon' => [
      0 => 'bool',
      'coordinates' => 'list<array{x: float, y: float}>',
    ],
    'imagickdraw::polyline' => [
      0 => 'bool',
      'coordinates' => 'list<array{x: float, y: float}>',
    ],
    'imagickdraw::pop' => [
      0 => 'bool',
    ],
    'imagickdraw::popclippath' => [
      0 => 'bool',
    ],
    'imagickdraw::popdefs' => [
      0 => 'bool',
    ],
    'imagickdraw::poppattern' => [
      0 => 'bool',
    ],
    'imagickdraw::push' => [
      0 => 'bool',
    ],
    'imagickdraw::pushclippath' => [
      0 => 'bool',
      'clip_mask_id' => 'string',
    ],
    'imagickdraw::pushdefs' => [
      0 => 'bool',
    ],
    'imagickdraw::pushpattern' => [
      0 => 'bool',
      'pattern_id' => 'string',
      'x' => 'float',
      'y' => 'float',
      'width' => 'float',
      'height' => 'float',
    ],
    'imagickdraw::rectangle' => [
      0 => 'bool',
      'top_left_x' => 'float',
      'top_left_y' => 'float',
      'bottom_right_x' => 'float',
      'bottom_right_y' => 'float',
    ],
    'imagickdraw::render' => [
      0 => 'bool',
    ],
    'imagickdraw::resetvectorgraphics' => [
      0 => 'bool',
    ],
    'imagickdraw::rotate' => [
      0 => 'bool',
      'degrees' => 'float',
    ],
    'imagickdraw::roundrectangle' => [
      0 => 'bool',
      'top_left_x' => 'float',
      'top_left_y' => 'float',
      'bottom_right_x' => 'float',
      'bottom_right_y' => 'float',
      'rounding_x' => 'float',
      'rounding_y' => 'float',
    ],
    'imagickdraw::scale' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::setbordercolor' => [
      0 => 'bool',
      'color' => 'ImagickPixel|string',
    ],
    'imagickdraw::setclippath' => [
      0 => 'bool',
      'clip_mask' => 'string',
    ],
    'imagickdraw::setcliprule' => [
      0 => 'bool',
      'fillrule' => 'int',
    ],
    'imagickdraw::setclipunits' => [
      0 => 'bool',
      'pathunits' => 'int',
    ],
    'imagickdraw::setdensity' => [
      0 => 'bool',
      'density' => 'string',
    ],
    'imagickdraw::setfillalpha' => [
      0 => 'bool',
      'alpha' => 'float',
    ],
    'imagickdraw::setfillcolor' => [
      0 => 'bool',
      'fill_color' => 'ImagickPixel|string',
    ],
    'imagickdraw::setfillopacity' => [
      0 => 'bool',
      'opacity' => 'float',
    ],
    'imagickdraw::setfillpatternurl' => [
      0 => 'bool',
      'fill_url' => 'string',
    ],
    'imagickdraw::setfillrule' => [
      0 => 'bool',
      'fillrule' => 'int',
    ],
    'imagickdraw::setfont' => [
      0 => 'bool',
      'font_name' => 'string',
    ],
    'imagickdraw::setfontfamily' => [
      0 => 'bool',
      'font_family' => 'string',
    ],
    'imagickdraw::setfontresolution' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickdraw::setfontsize' => [
      0 => 'bool',
      'point_size' => 'float',
    ],
    'imagickdraw::setfontstretch' => [
      0 => 'bool',
      'stretch' => 'int',
    ],
    'imagickdraw::setfontstyle' => [
      0 => 'bool',
      'style' => 'int',
    ],
    'imagickdraw::setfontweight' => [
      0 => 'bool',
      'weight' => 'int',
    ],
    'imagickdraw::setgravity' => [
      0 => 'bool',
      'gravity' => 'int',
    ],
    'imagickdraw::setopacity' => [
      0 => 'bool',
      'opacity' => 'float',
    ],
    'imagickdraw::setresolution' => [
      0 => 'bool',
      'resolution_x' => 'float',
      'resolution_y' => 'float',
    ],
    'imagickdraw::setstrokealpha' => [
      0 => 'bool',
      'alpha' => 'float',
    ],
    'imagickdraw::setstrokeantialias' => [
      0 => 'bool',
      'enabled' => 'bool',
    ],
    'imagickdraw::setstrokecolor' => [
      0 => 'bool',
      'color' => 'ImagickPixel|string',
    ],
    'imagickdraw::setstrokedasharray' => [
      0 => 'bool',
      'dashes' => 'list<float|int>|null',
    ],
    'imagickdraw::setstrokedashoffset' => [
      0 => 'bool',
      'dash_offset' => 'float',
    ],
    'imagickdraw::setstrokelinecap' => [
      0 => 'bool',
      'linecap' => 'int',
    ],
    'imagickdraw::setstrokelinejoin' => [
      0 => 'bool',
      'linejoin' => 'int',
    ],
    'imagickdraw::setstrokemiterlimit' => [
      0 => 'bool',
      'miterlimit' => 'int',
    ],
    'imagickdraw::setstrokeopacity' => [
      0 => 'bool',
      'opacity' => 'float',
    ],
    'imagickdraw::setstrokepatternurl' => [
      0 => 'bool',
      'stroke_url' => 'string',
    ],
    'imagickdraw::setstrokewidth' => [
      0 => 'bool',
      'width' => 'float',
    ],
    'imagickdraw::settextalignment' => [
      0 => 'bool',
      'align' => 'int',
    ],
    'imagickdraw::settextantialias' => [
      0 => 'bool',
      'antialias' => 'bool',
    ],
    'imagickdraw::settextdecoration' => [
      0 => 'bool',
      'decoration' => 'int',
    ],
    'imagickdraw::settextdirection' => [
      0 => 'bool',
      'direction' => 'int',
    ],
    'imagickdraw::settextencoding' => [
      0 => 'bool',
      'encoding' => 'string',
    ],
    'imagickdraw::settextinterlinespacing' => [
      0 => 'bool',
      'spacing' => 'float',
    ],
    'imagickdraw::settextinterwordspacing' => [
      0 => 'bool',
      'spacing' => 'float',
    ],
    'imagickdraw::settextkerning' => [
      0 => 'bool',
      'kerning' => 'float',
    ],
    'imagickdraw::settextundercolor' => [
      0 => 'bool',
      'under_color' => 'ImagickPixel|string',
    ],
    'imagickdraw::setvectorgraphics' => [
      0 => 'bool',
      'xml' => 'string',
    ],
    'imagickdraw::setviewbox' => [
      0 => 'bool',
      'left_x' => 'int',
      'top_y' => 'int',
      'right_x' => 'int',
      'bottom_y' => 'int',
    ],
    'imagickdraw::skewx' => [
      0 => 'bool',
      'degrees' => 'float',
    ],
    'imagickdraw::skewy' => [
      0 => 'bool',
      'degrees' => 'float',
    ],
    'imagickdraw::translate' => [
      0 => 'bool',
      'x' => 'float',
      'y' => 'float',
    ],
    'imagickkernel::addkernel' => [
      0 => 'void',
      'kernel' => 'ImagickKernel',
    ],
    'imagickkernel::addunitykernel' => [
      0 => 'void',
      'scale' => 'float',
    ],
    'imagickkernel::frombuiltin' => [
      0 => 'ImagickKernel',
      'kernel' => 'int',
      'shape' => 'string',
    ],
    'imagickkernel::frommatrix' => [
      0 => 'ImagickKernel',
      'matrix' => 'list<list<float>>',
      'origin=' => 'array<array-key, mixed>|null',
    ],
    'imagickkernel::getmatrix' => [
      0 => 'list<list<false|float>>',
    ],
    'imagickkernel::scale' => [
      0 => 'void',
      'scale' => 'float',
      'normalize_kernel=' => 'int|null',
    ],
    'imagickkernel::separate' => [
      0 => 'array<array-key, ImagickKernel>',
    ],
    'imagickpixel::__construct' => [
      0 => 'void',
      'color=' => 'null|string',
    ],
    'imagickpixel::clear' => [
      0 => 'bool',
    ],
    'imagickpixel::destroy' => [
      0 => 'bool',
    ],
    'imagickpixel::getcolor' => [
      0 => 'array{a: float|int, b: float|int, g: float|int, r: float|int}',
      'normalized=' => '0|1|2',
    ],
    'imagickpixel::getcolorasstring' => [
      0 => 'string',
    ],
    'imagickpixel::getcolorcount' => [
      0 => 'int',
    ],
    'imagickpixel::getcolorvalue' => [
      0 => 'float',
      'color' => 'int',
    ],
    'imagickpixel::gethsl' => [
      0 => 'array{hue: float, luminosity: float, saturation: float}',
    ],
    'imagickpixel::getindex' => [
      0 => 'int',
    ],
    'imagickpixel::ispixelsimilar' => [
      0 => 'bool|null',
      'color' => 'ImagickPixel',
      'fuzz' => 'float',
    ],
    'imagickpixel::ispixelsimilarquantum' => [
      0 => 'bool|null',
      'color' => 'string',
      'fuzz_quantum_range_scaled_by_square_root_of_three' => 'float',
    ],
    'imagickpixel::issimilar' => [
      0 => 'bool|null',
      'color' => 'ImagickPixel',
      'fuzz_quantum_range_scaled_by_square_root_of_three' => 'float',
    ],
    'imagickpixel::setcolor' => [
      0 => 'bool',
      'color' => 'string',
    ],
    'imagickpixel::setcolorcount' => [
      0 => 'bool',
      'color_count' => 'int',
    ],
    'imagickpixel::setcolorfrompixel' => [
      0 => 'bool',
      'pixel' => 'ImagickPixel',
    ],
    'imagickpixel::setcolorvalue' => [
      0 => 'bool',
      'color' => 'int',
      'value' => 'float',
    ],
    'imagickpixel::setcolorvaluequantum' => [
      0 => 'bool',
      'color' => 'int',
      'value' => 'float',
    ],
    'imagickpixel::sethsl' => [
      0 => 'bool',
      'hue' => 'float',
      'saturation' => 'float',
      'luminosity' => 'float',
    ],
    'imagickpixel::setindex' => [
      0 => 'bool',
      'index' => 'float',
    ],
    'imagickpixeliterator::clear' => [
      0 => 'bool',
    ],
    'imagickpixeliterator::destroy' => [
      0 => 'bool',
    ],
    'imagickpixeliterator::getcurrentiteratorrow' => [
      0 => 'array<array-key, mixed>|null',
    ],
    'imagickpixeliterator::getiteratorrow' => [
      0 => 'int',
    ],
    'imagickpixeliterator::getnextiteratorrow' => [
      0 => 'array<array-key, mixed>|null',
    ],
    'imagickpixeliterator::getpreviousiteratorrow' => [
      0 => 'array<array-key, mixed>',
    ],
    'imagickpixeliterator::key' => [
      0 => 'int',
    ],
    'imagickpixeliterator::newpixeliterator' => [
      0 => 'bool',
      'imagick' => 'Imagick',
    ],
    'imagickpixeliterator::newpixelregioniterator' => [
      0 => 'bool',
      'imagick' => 'Imagick',
      'x' => 'int',
      'y' => 'int',
      'columns' => 'int',
      'rows' => 'int',
    ],
    'imagickpixeliterator::next' => [
      0 => 'void',
    ],
    'imagickpixeliterator::resetiterator' => [
      0 => 'bool',
    ],
    'imagickpixeliterator::rewind' => [
      0 => 'void',
    ],
    'imagickpixeliterator::setiteratorfirstrow' => [
      0 => 'bool',
    ],
    'imagickpixeliterator::setiteratorlastrow' => [
      0 => 'bool',
    ],
    'imagickpixeliterator::setiteratorrow' => [
      0 => 'bool',
      'row' => 'int',
    ],
    'imagickpixeliterator::synciterator' => [
      0 => 'bool',
    ],
    'imagickpixeliterator::valid' => [
      0 => 'bool',
    ],
    'memcached::__construct' => [
      0 => 'void',
      'persistent_id=' => 'null|string',
      'callback=' => 'callable[impure]|null',
      'connection_str=' => 'null|string',
    ],
    'memcached::add' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'mixed',
      'expiration=' => 'int',
    ],
    'memcached::addbykey' => [
      0 => 'bool',
      'server_key' => 'string',
      'key' => 'string',
      'value' => 'mixed',
      'expiration=' => 'int',
    ],
    'memcached::addserver' => [
      0 => 'bool',
      'host' => 'string',
      'port' => 'int',
      'weight=' => 'int',
    ],
    'memcached::addservers' => [
      0 => 'bool',
      'servers' => 'array<array-key, mixed>',
    ],
    'memcached::append' => [
      0 => 'bool|null',
      'key' => 'string',
      'value' => 'string',
    ],
    'memcached::appendbykey' => [
      0 => 'bool|null',
      'server_key' => 'string',
      'key' => 'string',
      'value' => 'string',
    ],
    'memcached::cas' => [
      0 => 'bool',
      'cas_token' => 'float|int|string',
      'key' => 'string',
      'value' => 'mixed',
      'expiration=' => 'int',
    ],
    'memcached::casbykey' => [
      0 => 'bool',
      'cas_token' => 'float|int|string',
      'server_key' => 'string',
      'key' => 'string',
      'value' => 'mixed',
      'expiration=' => 'int',
    ],
    'memcached::decrement' => [
      0 => 'false|int',
      'key' => 'string',
      'offset=' => 'int',
      'initial_value=' => 'int',
      'expiry=' => 'int',
    ],
    'memcached::decrementbykey' => [
      0 => 'false|int',
      'server_key' => 'string',
      'key' => 'string',
      'offset=' => 'int',
      'initial_value=' => 'int',
      'expiry=' => 'int',
    ],
    'memcached::delete' => [
      0 => 'bool',
      'key' => 'string',
      'time=' => 'int',
    ],
    'memcached::deletebykey' => [
      0 => 'bool',
      'server_key' => 'string',
      'key' => 'string',
      'time=' => 'int',
    ],
    'memcached::deletemulti' => [
      0 => 'array<array-key, mixed>',
      'keys' => 'array<array-key, mixed>',
      'time=' => 'int',
    ],
    'memcached::deletemultibykey' => [
      0 => 'array<array-key, mixed>',
      'server_key' => 'string',
      'keys' => 'array<array-key, mixed>',
      'time=' => 'int',
    ],
    'memcached::fetch' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'memcached::fetchall' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'memcached::flush' => [
      0 => 'bool',
      'delay=' => 'int',
    ],
    'memcached::flushbuffers' => [
      0 => 'bool',
    ],
    'memcached::get' => [
      0 => 'false|mixed',
      'key' => 'string',
      'cache_cb=' => 'callable[impure]|null',
      'get_flags=' => 'int',
    ],
    'memcached::getallkeys' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'memcached::getbykey' => [
      0 => 'false|mixed',
      'server_key' => 'string',
      'key' => 'string',
      'cache_cb=' => 'callable[impure]|null',
      'get_flags=' => 'int',
    ],
    'memcached::getdelayed' => [
      0 => 'bool',
      'keys' => 'array<array-key, mixed>',
      'with_cas=' => 'bool',
      'value_cb=' => 'callable[impure]|null',
    ],
    'memcached::getdelayedbykey' => [
      0 => 'bool',
      'server_key' => 'string',
      'keys' => 'array<array-key, mixed>',
      'with_cas=' => 'bool',
      'value_cb=' => 'callable[impure]|null',
    ],
    'memcached::getlastdisconnectedserver' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'memcached::getlasterrorcode' => [
      0 => 'int',
    ],
    'memcached::getlasterrorerrno' => [
      0 => 'int',
    ],
    'memcached::getlasterrormessage' => [
      0 => 'string',
    ],
    'memcached::getmulti' => [
      0 => 'array<array-key, mixed>|false',
      'keys' => 'array<array-key, mixed>',
      'get_flags=' => 'int',
    ],
    'memcached::getmultibykey' => [
      0 => 'array<array-key, mixed>|false',
      'server_key' => 'string',
      'keys' => 'array<array-key, mixed>',
      'get_flags=' => 'int',
    ],
    'memcached::getoption' => [
      0 => 'false|mixed',
      'option' => 'int',
    ],
    'memcached::getresultcode' => [
      0 => 'int',
    ],
    'memcached::getresultmessage' => [
      0 => 'string',
    ],
    'memcached::getserverbykey' => [
      0 => 'array<array-key, mixed>|false',
      'server_key' => 'string',
    ],
    'memcached::getserverlist' => [
      0 => 'array<array-key, mixed>',
    ],
    'memcached::getstats' => [
      0 => 'array<string, array<string, int|string>|false>|false',
      'type=' => 'null|string',
    ],
    'memcached::getversion' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'memcached::increment' => [
      0 => 'false|int',
      'key' => 'string',
      'offset=' => 'int',
      'initial_value=' => 'int',
      'expiry=' => 'int',
    ],
    'memcached::incrementbykey' => [
      0 => 'false|int',
      'server_key' => 'string',
      'key' => 'string',
      'offset=' => 'int',
      'initial_value=' => 'int',
      'expiry=' => 'int',
    ],
    'memcached::ispersistent' => [
      0 => 'bool',
    ],
    'memcached::ispristine' => [
      0 => 'bool',
    ],
    'memcached::prepend' => [
      0 => 'bool|null',
      'key' => 'string',
      'value' => 'string',
    ],
    'memcached::prependbykey' => [
      0 => 'bool|null',
      'server_key' => 'string',
      'key' => 'string',
      'value' => 'string',
    ],
    'memcached::quit' => [
      0 => 'bool',
    ],
    'memcached::replace' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'mixed',
      'expiration=' => 'int',
    ],
    'memcached::replacebykey' => [
      0 => 'bool',
      'server_key' => 'string',
      'key' => 'string',
      'value' => 'mixed',
      'expiration=' => 'int',
    ],
    'memcached::resetserverlist' => [
      0 => 'bool',
    ],
    'memcached::set' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'mixed',
      'expiration=' => 'int',
    ],
    'memcached::setbucket' => [
      0 => 'bool',
      'host_map' => 'array<array-key, mixed>',
      'forward_map' => 'array<array-key, mixed>|null',
      'replicas' => 'int',
    ],
    'memcached::setbykey' => [
      0 => 'bool',
      'server_key' => 'string',
      'key' => 'string',
      'value' => 'mixed',
      'expiration=' => 'int',
    ],
    'memcached::setencodingkey' => [
      0 => 'bool',
      'key' => 'string',
    ],
    'memcached::setmulti' => [
      0 => 'bool',
      'items' => 'array<array-key, mixed>',
      'expiration=' => 'int',
    ],
    'memcached::setmultibykey' => [
      0 => 'bool',
      'server_key' => 'string',
      'items' => 'array<array-key, mixed>',
      'expiration=' => 'int',
    ],
    'memcached::setoption' => [
      0 => 'bool',
      'option' => 'int',
      'value' => 'mixed',
    ],
    'memcached::setoptions' => [
      0 => 'bool',
      'options' => 'array<array-key, mixed>',
    ],
    'memcached::setsaslauthdata' => [
      0 => 'bool',
      'username' => 'string',
      'password' => 'string',
    ],
    'memcached::touch' => [
      0 => 'bool',
      'key' => 'string',
      'expiration=' => 'int',
    ],
    'memcached::touchbykey' => [
      0 => 'bool',
      'server_key' => 'string',
      'key' => 'string',
      'expiration=' => 'int',
    ],
    'redis::__destruct' => [
      0 => 'void',
    ],
    'redis::_prefix' => [
      0 => 'string',
      'key' => 'string',
    ],
    'redis::_unserialize' => [
      0 => 'mixed',
      'value' => 'string',
    ],
    'redis::append' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'string',
    ],
    'redis::auth' => [
      0 => 'bool',
      'credentials' => 'array{0?: string, 1?: string, pass?: string, user?: string}|string',
    ],
    'redis::bgrewriteaof' => [
      0 => 'bool',
    ],
    'redis::bgsave' => [
      0 => 'bool',
    ],
    'redis::bitcount' => [
      0 => 'int',
      'key' => 'string',
      'start=' => 'int',
      'end=' => 'int',
      'bybit=' => 'bool',
    ],
    'redis::bitop' => [
      0 => 'int',
      'operation' => 'string',
      'deskey' => 'string',
      'srckey' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::bitpos' => [
      0 => 'int',
      'key' => 'string',
      'bit' => 'bool',
      'start=' => 'int',
      'end=' => 'int',
      'bybit=' => 'bool',
    ],
    'redis::blpop' => [
      0 => 'array<array-key, mixed>|null',
      'key_or_keys' => 'array<array-key, string>',
      'timeout_or_key' => 'int',
      '...extra_args=' => 'mixed',
    ],
    'redis::brpop' => [
      0 => 'array<array-key, mixed>|null',
      'key_or_keys' => 'array<array-key, string>',
      'timeout_or_key' => 'int',
      '...extra_args=' => 'mixed',
    ],
    'redis::brpoplpush' => [
      0 => 'false|string',
      'src' => 'string',
      'dst' => 'string',
      'timeout' => 'int',
    ],
    'redis::clearlasterror' => [
      0 => 'bool',
    ],
    'redis::client' => [
      0 => 'mixed',
      'opt' => 'string',
      '...args=' => 'string',
    ],
    'redis::close' => [
      0 => 'bool',
    ],
    'redis::config' => [
      0 => 'string',
      'operation' => 'string',
      'key_or_settings=' => 'null|string',
      'value=' => 'null|string',
    ],
    'redis::connect' => [
      0 => 'bool',
      'host' => 'string',
      'port=' => 'int',
      'timeout=' => 'float',
      'persistent_id=' => 'null',
      'retry_interval=' => 'int',
      'read_timeout=' => 'float',
      'context=' => 'array<array-key, mixed>|null',
    ],
    'redis::dbsize' => [
      0 => 'int',
    ],
    'redis::decr' => [
      0 => 'int',
      'key' => 'string',
      'by=' => 'int',
    ],
    'redis::decrby' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'int',
    ],
    'redis::del' => [
      0 => 'int',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::delete' => [
      0 => 'int',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::dump' => [
      0 => 'false|string',
      'key' => 'string',
    ],
    'redis::echo' => [
      0 => 'string',
      'str' => 'string',
    ],
    'redis::evalsha' => [
      0 => 'mixed',
      'sha1' => 'string',
      'args=' => 'array<array-key, mixed>',
      'num_keys=' => 'int',
    ],
    'redis::exec' => [
      0 => 'array<array-key, mixed>',
    ],
    'redis::exists' => [
      0 => 'int',
      'key' => 'array<array-key, string>|string',
      '...other_keys=' => 'mixed',
    ],
    'redis::expire' => [
      0 => 'bool',
      'key' => 'string',
      'timeout' => 'int',
      'mode=' => 'null|string',
    ],
    'redis::expireat' => [
      0 => 'bool',
      'key' => 'string',
      'timestamp' => 'int',
      'mode=' => 'null|string',
    ],
    'redis::flushall' => [
      0 => 'bool',
      'sync=' => 'bool|null',
    ],
    'redis::flushdb' => [
      0 => 'bool',
      'sync=' => 'bool|null',
    ],
    'redis::geoadd' => [
      0 => 'int',
      'key' => 'string',
      'lng' => 'float',
      'lat' => 'float',
      'member' => 'string',
      '...other_triples_and_options=' => 'float|int|string',
    ],
    'redis::geodist' => [
      0 => 'float',
      'key' => 'string',
      'src' => 'string',
      'dst' => 'string',
      'unit=' => 'null|string',
    ],
    'redis::geohash' => [
      0 => 'array<int, string>',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'redis::geopos' => [
      0 => 'array<int, array{0: string, 1: string}>',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'redis::georadius' => [
      0 => 'array<int, mixed>|int',
      'key' => 'string',
      'lng' => 'float',
      'lat' => 'float',
      'radius' => 'float',
      'unit' => 'string',
      'options=' => 'array<string, mixed>',
    ],
    'redis::georadiusbymember' => [
      0 => 'array<int, mixed>|int',
      'key' => 'string',
      'member' => 'string',
      'radius' => 'float',
      'unit' => 'string',
      'options=' => 'array<string, mixed>',
    ],
    'redis::get' => [
      0 => 'false|string',
      'key' => 'string',
    ],
    'redis::getauth' => [
      0 => 'false|null|string',
    ],
    'redis::getbit' => [
      0 => 'int',
      'key' => 'string',
      'idx' => 'int',
    ],
    'redis::getdbnum' => [
      0 => 'int',
    ],
    'redis::gethost' => [
      0 => 'string',
    ],
    'redis::getlasterror' => [
      0 => 'null|string',
    ],
    'redis::getmode' => [
      0 => 'int',
    ],
    'redis::getoption' => [
      0 => 'int',
      'option' => 'int',
    ],
    'redis::getpersistentid' => [
      0 => 'null|string',
    ],
    'redis::getport' => [
      0 => 'int',
    ],
    'redis::getrange' => [
      0 => 'false|string',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'redis::getreadtimeout' => [
      0 => 'float',
    ],
    'redis::getset' => [
      0 => 'string',
      'key' => 'string',
      'value' => 'string',
    ],
    'redis::gettimeout' => [
      0 => 'false|float',
    ],
    'redis::hdel' => [
      0 => 'false|int',
      'key' => 'string',
      'field' => 'string',
      '...other_fields=' => 'string',
    ],
    'redis::hexists' => [
      0 => 'bool',
      'key' => 'string',
      'field' => 'string',
    ],
    'redis::hget' => [
      0 => 'false|string',
      'key' => 'string',
      'member' => 'string',
    ],
    'redis::hgetall' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
    ],
    'redis::hincrby' => [
      0 => 'int',
      'key' => 'string',
      'field' => 'string',
      'value' => 'int',
    ],
    'redis::hincrbyfloat' => [
      0 => 'float',
      'key' => 'string',
      'field' => 'string',
      'value' => 'float',
    ],
    'redis::hkeys' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
    ],
    'redis::hlen' => [
      0 => 'false|int',
      'key' => 'string',
    ],
    'redis::hmget' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'fields' => 'array<array-key, mixed>',
    ],
    'redis::hmset' => [
      0 => 'bool',
      'key' => 'string',
      'fieldvals' => 'array<array-key, mixed>',
    ],
    'redis::hscan' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      '&iterator' => 'int|null',
      'pattern=' => 'null|string',
      'count=' => 'int',
    ],
    'redis::hset' => [
      0 => 'false|int',
      'key' => 'string',
      '...fields_and_vals=' => 'string',
    ],
    'redis::hsetnx' => [
      0 => 'bool',
      'key' => 'string',
      'field' => 'string',
      'value' => 'string',
    ],
    'redis::hvals' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
    ],
    'redis::incr' => [
      0 => 'int',
      'key' => 'string',
      'by=' => 'int',
    ],
    'redis::incrby' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'int',
    ],
    'redis::incrbyfloat' => [
      0 => 'float',
      'key' => 'string',
      'value' => 'float',
    ],
    'redis::info' => [
      0 => 'array<array-key, mixed>',
      '...sections=' => 'string',
    ],
    'redis::isconnected' => [
      0 => 'bool',
    ],
    'redis::keys' => [
      0 => 'array<int, string>',
      'pattern' => 'string',
    ],
    'redis::lastsave' => [
      0 => 'int',
    ],
    'redis::lindex' => [
      0 => 'false|string',
      'key' => 'string',
      'index' => 'int',
    ],
    'redis::linsert' => [
      0 => 'int',
      'key' => 'string',
      'pos' => 'string',
      'pivot' => 'string',
      'value' => 'string',
    ],
    'redis::llen' => [
      0 => 'false|int',
      'key' => 'string',
    ],
    'redis::lpop' => [
      0 => 'false|string',
      'key' => 'string',
      'count=' => 'int',
    ],
    'redis::lpush' => [
      0 => 'false|int',
      'key' => 'string',
      '...elements=' => 'string',
    ],
    'redis::lpushx' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
    ],
    'redis::lrange' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'redis::lrem' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
      'count=' => 'int',
    ],
    'redis::lset' => [
      0 => 'bool',
      'key' => 'string',
      'index' => 'int',
      'value' => 'string',
    ],
    'redis::ltrim' => [
      0 => 'bool',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'redis::mget' => [
      0 => 'array<array-key, mixed>',
      'keys' => 'array<array-key, string>',
    ],
    'redis::migrate' => [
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
    'redis::move' => [
      0 => 'bool',
      'key' => 'string',
      'index' => 'int',
    ],
    'redis::mset' => [
      0 => 'bool',
      'key_values' => 'array<array-key, mixed>',
    ],
    'redis::msetnx' => [
      0 => 'bool',
      'key_values' => 'array<array-key, mixed>',
    ],
    'redis::multi' => [
      0 => 'Redis',
      'value=' => 'int',
    ],
    'redis::object' => [
      0 => 'false|int|string',
      'subcommand' => 'string',
      'key' => 'string',
    ],
    'redis::open' => [
      0 => 'bool',
      'host' => 'string',
      'port=' => 'int',
      'timeout=' => 'float',
      'persistent_id=' => 'null',
      'retry_interval=' => 'int',
      'read_timeout=' => 'float',
      'context=' => 'array<array-key, mixed>|null',
    ],
    'redis::pconnect' => [
      0 => 'bool',
      'host' => 'string',
      'port=' => 'int',
      'timeout=' => 'float',
      'persistent_id=' => 'null|string',
      'retry_interval=' => 'int',
      'read_timeout=' => 'float',
      'context=' => 'array<array-key, mixed>|null',
    ],
    'redis::persist' => [
      0 => 'bool',
      'key' => 'string',
    ],
    'redis::pexpire' => [
      0 => 'bool',
      'key' => 'string',
      'timeout' => 'int',
      'mode=' => 'null|string',
    ],
    'redis::pexpireat' => [
      0 => 'bool',
      'key' => 'string',
      'timestamp' => 'int',
      'mode=' => 'null|string',
    ],
    'redis::pfadd' => [
      0 => 'int',
      'key' => 'string',
      'elements' => 'array<array-key, mixed>',
    ],
    'redis::pfcount' => [
      0 => 'int',
      'key_or_keys' => 'array<array-key, mixed>|string',
    ],
    'redis::pfmerge' => [
      0 => 'bool',
      'dst' => 'string',
      'srckeys' => 'array<array-key, mixed>',
    ],
    'redis::ping' => [
      0 => 'string',
      'message=' => 'null|string',
    ],
    'redis::pipeline' => [
      0 => 'Redis',
    ],
    'redis::popen' => [
      0 => 'bool',
      'host' => 'string',
      'port=' => 'int',
      'timeout=' => 'float',
      'persistent_id=' => 'null|string',
      'retry_interval=' => 'int',
      'read_timeout=' => 'float',
      'context=' => 'array<array-key, mixed>|null',
    ],
    'redis::psetex' => [
      0 => 'bool',
      'key' => 'string',
      'expire' => 'int',
      'value' => 'string',
    ],
    'redis::psubscribe' => [
      0 => 'bool',
      'patterns' => 'array<array-key, mixed>',
      'cb' => 'callable[impure]',
    ],
    'redis::pttl' => [
      0 => 'false|int',
      'key' => 'string',
    ],
    'redis::publish' => [
      0 => 'int',
      'channel' => 'string',
      'message' => 'string',
    ],
    'redis::pubsub' => [
      0 => 'array<array-key, mixed>|int',
      'command' => 'string',
      'arg=' => 'array<array-key, mixed>|string',
    ],
    'redis::punsubscribe' => [
      0 => 'array<array-key, mixed>|bool',
      'patterns' => 'array<array-key, mixed>',
    ],
    'redis::randomkey' => [
      0 => 'string',
    ],
    'redis::rawcommand' => [
      0 => 'mixed',
      'command' => 'string',
      '...args=' => 'mixed',
    ],
    'redis::rename' => [
      0 => 'bool',
      'old_name' => 'string',
      'new_name' => 'string',
    ],
    'redis::renamenx' => [
      0 => 'bool',
      'key_src' => 'string',
      'key_dst' => 'string',
    ],
    'redis::restore' => [
      0 => 'bool',
      'key' => 'string',
      'ttl' => 'int',
      'value' => 'string',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'redis::role' => [
      0 => 'array<array-key, mixed>',
    ],
    'redis::rpop' => [
      0 => 'false|string',
      'key' => 'string',
      'count=' => 'int',
    ],
    'redis::rpoplpush' => [
      0 => 'string',
      'srckey' => 'string',
      'dstkey' => 'string',
    ],
    'redis::rpush' => [
      0 => 'false|int',
      'key' => 'string',
      '...elements=' => 'string',
    ],
    'redis::rpushx' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
    ],
    'redis::sadd' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
      '...other_values=' => 'string',
    ],
    'redis::saddarray' => [
      0 => 'int',
      'key' => 'string',
      'values' => 'array<array-key, mixed>',
    ],
    'redis::save' => [
      0 => 'bool',
    ],
    'redis::scan' => [
      0 => 'array<int, string>|false',
      '&iterator' => 'int|null',
      'pattern=' => 'null|string',
      'count=' => 'int',
      'type=' => 'null|string',
    ],
    'redis::scard' => [
      0 => 'int',
      'key' => 'string',
    ],
    'redis::script' => [
      0 => 'mixed',
      'command' => 'string',
      '...args=' => 'mixed',
    ],
    'redis::sdiff' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::sdiffstore' => [
      0 => 'false|int',
      'dst' => 'string',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::select' => [
      0 => 'bool',
      'db' => 'int',
    ],
    'redis::set' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'mixed',
      'options=' => 'array<array-key, mixed>',
    ],
    'redis::setbit' => [
      0 => 'int',
      'key' => 'string',
      'idx' => 'int',
      'value' => 'bool',
    ],
    'redis::setex' => [
      0 => 'bool',
      'key' => 'string',
      'expire' => 'int',
      'value' => 'string',
    ],
    'redis::setnx' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'string',
    ],
    'redis::setoption' => [
      0 => 'bool',
      'option' => 'int',
      'value' => 'mixed',
    ],
    'redis::setrange' => [
      0 => 'int',
      'key' => 'string',
      'index' => 'int',
      'value' => 'string',
    ],
    'redis::sinter' => [
      0 => 'array<array-key, mixed>|false',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::sinterstore' => [
      0 => 'false|int',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::sismember' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'string',
    ],
    'redis::slaveof' => [
      0 => 'bool',
      'host=' => 'null|string',
      'port=' => 'int',
    ],
    'redis::slowlog' => [
      0 => 'mixed',
      'operation' => 'string',
      'length=' => 'int',
    ],
    'redis::smembers' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
    ],
    'redis::smove' => [
      0 => 'bool',
      'src' => 'string',
      'dst' => 'string',
      'value' => 'string',
    ],
    'redis::sort' => [
      0 => 'array<array-key, mixed>|int',
      'key' => 'string',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'redis::sortasc' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'pattern=' => 'null|string',
      'get=' => 'string',
      'offset=' => 'int',
      'count=' => 'int',
      'store=' => 'null|string',
    ],
    'redis::sortascalpha' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'pattern=' => 'null|string',
      'get=' => 'string',
      'offset=' => 'int',
      'count=' => 'int',
      'store=' => 'null|string',
    ],
    'redis::sortdesc' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'pattern=' => 'null|string',
      'get=' => 'string',
      'offset=' => 'int',
      'count=' => 'int',
      'store=' => 'null|string',
    ],
    'redis::sortdescalpha' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'pattern=' => 'null|string',
      'get=' => 'string',
      'offset=' => 'int',
      'count=' => 'int',
      'store=' => 'null|string',
    ],
    'redis::spop' => [
      0 => 'false|string',
      'key' => 'string',
      'count=' => 'int',
    ],
    'redis::srandmember' => [
      0 => 'array<array-key, mixed>|false|string',
      'key' => 'string',
      'count=' => 'int',
    ],
    'redis::srem' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'string',
      '...other_values=' => 'string',
    ],
    'redis::sscan' => [
      0 => 'array<array-key, mixed>|false',
      'key' => 'string',
      '&iterator' => 'int|null',
      'pattern=' => 'null|string',
      'count=' => 'int',
    ],
    'redis::strlen' => [
      0 => 'int',
      'key' => 'string',
    ],
    'redis::subscribe' => [
      0 => 'bool',
      'channels' => 'array<array-key, mixed>',
      'cb' => 'callable[impure]',
    ],
    'redis::sunion' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::sunionstore' => [
      0 => 'int',
      'dst' => 'string',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::swapdb' => [
      0 => 'bool',
      'src' => 'int',
      'dst' => 'int',
    ],
    'redis::time' => [
      0 => 'array<array-key, mixed>',
    ],
    'redis::ttl' => [
      0 => 'false|int',
      'key' => 'string',
    ],
    'redis::type' => [
      0 => 'int',
      'key' => 'string',
    ],
    'redis::unlink' => [
      0 => 'int',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::unsubscribe' => [
      0 => 'array<array-key, mixed>|bool',
      'channels' => 'array<array-key, mixed>',
    ],
    'redis::wait' => [
      0 => 'int',
      'numreplicas' => 'int',
      'timeout' => 'int',
    ],
    'redis::watch' => [
      0 => 'bool',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'redis::xack' => [
      0 => 'false|int',
      'key' => 'string',
      'group' => 'string',
      'ids' => 'array<array-key, mixed>',
    ],
    'redis::xadd' => [
      0 => 'false|string',
      'key' => 'string',
      'id' => 'string',
      'values' => 'array<array-key, mixed>',
      'maxlen=' => 'int',
      'approx=' => 'bool',
      'nomkstream=' => 'bool',
    ],
    'redis::xclaim' => [
      0 => 'array<array-key, mixed>|bool',
      'key' => 'string',
      'group' => 'string',
      'consumer' => 'string',
      'min_idle' => 'int',
      'ids' => 'array<array-key, mixed>',
      'options' => 'array<array-key, mixed>',
    ],
    'redis::xdel' => [
      0 => 'false|int',
      'key' => 'string',
      'ids' => 'array<array-key, mixed>',
    ],
    'redis::xgroup' => [
      0 => 'mixed',
      'operation' => 'string',
      'key=' => 'null|string',
      'group=' => 'null|string',
      'id_or_consumer=' => 'null|string',
      'mkstream=' => 'bool',
      'entries_read=' => 'int',
    ],
    'redis::xinfo' => [
      0 => 'mixed',
      'operation' => 'string',
      'arg1=' => 'null|string',
      'arg2=' => 'null|string',
      'count=' => 'int',
    ],
    'redis::xpending' => [
      0 => 'array<array-key, mixed>|false',
      'key' => 'string',
      'group' => 'string',
      'start=' => 'null|string',
      'end=' => 'null|string',
      'count=' => 'int',
      'consumer=' => 'null|string',
    ],
    'redis::xrange' => [
      0 => 'array<array-key, mixed>|bool',
      'key' => 'string',
      'start' => 'string',
      'end' => 'string',
      'count=' => 'int',
    ],
    'redis::xread' => [
      0 => 'array<array-key, mixed>|bool',
      'streams' => 'array<array-key, mixed>',
      'count=' => 'int',
      'block=' => 'int',
    ],
    'redis::xreadgroup' => [
      0 => 'array<array-key, mixed>|bool',
      'group' => 'string',
      'consumer' => 'string',
      'streams' => 'array<array-key, mixed>',
      'count=' => 'int',
      'block=' => 'int',
    ],
    'redis::xrevrange' => [
      0 => 'array<array-key, mixed>|bool',
      'key' => 'string',
      'end' => 'string',
      'start' => 'string',
      'count=' => 'int',
    ],
    'redis::xtrim' => [
      0 => 'false|int',
      'key' => 'string',
      'threshold' => 'string',
      'approx=' => 'bool',
      'minid=' => 'bool',
      'limit=' => 'int',
    ],
    'redis::zadd' => [
      0 => 'int',
      'key' => 'string',
      'score_or_options' => 'float',
      '...more_scores_and_mems=' => 'string',
    ],
    'redis::zcard' => [
      0 => 'int',
      'key' => 'string',
    ],
    'redis::zcount' => [
      0 => 'int',
      'key' => 'string',
      'start' => 'string',
      'end' => 'string',
    ],
    'redis::zincrby' => [
      0 => 'float',
      'key' => 'string',
      'value' => 'float',
      'member' => 'string',
    ],
    'redis::zinter' => [
      0 => 'array<array-key, mixed>|false',
      'keys' => 'array<array-key, mixed>',
      'weights=' => 'array<array-key, mixed>|null',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'redis::zinterstore' => [
      0 => 'int',
      'dst' => 'string',
      'keys' => 'array<array-key, mixed>',
      'weights=' => 'array<array-key, mixed>|null',
      'aggregate=' => 'null|string',
    ],
    'redis::zlexcount' => [
      0 => 'int',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
    ],
    'redis::zrange' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
      'options=' => 'bool|null',
    ],
    'redis::zrangebylex' => [
      0 => 'array<array-key, mixed>|false',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
      'offset=' => 'int',
      'count=' => 'int',
    ],
    'redis::zrangebyscore' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'string',
      'end' => 'string',
      'options=' => 'array<array-key, mixed>',
    ],
    'redis::zrank' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
    ],
    'redis::zrem' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'redis::zremrangebylex' => [
      0 => 'int',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
    ],
    'redis::zremrangebyrank' => [
      0 => 'int',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'redis::zremrangebyscore' => [
      0 => 'int',
      'key' => 'string',
      'start' => 'string',
      'end' => 'string',
    ],
    'redis::zrevrange' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
      'scores=' => 'bool',
    ],
    'redis::zrevrangebylex' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'max' => 'string',
      'min' => 'string',
      'offset=' => 'int',
      'count=' => 'int',
    ],
    'redis::zrevrangebyscore' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'max' => 'string',
      'min' => 'string',
      'options=' => 'array<array-key, mixed>',
    ],
    'redis::zrevrank' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
    ],
    'redis::zscan' => [
      0 => 'array<array-key, mixed>|false',
      'key' => 'string',
      '&iterator' => 'int|null',
      'pattern=' => 'null|string',
      'count=' => 'int',
    ],
    'redis::zscore' => [
      0 => 'false|float',
      'key' => 'string',
      'member' => 'string',
    ],
    'redis::zunion' => [
      0 => 'array<array-key, mixed>|false',
      'keys' => 'array<array-key, mixed>',
      'weights=' => 'array<array-key, mixed>|null',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'redis::zunionstore' => [
      0 => 'int',
      'dst' => 'string',
      'keys' => 'array<array-key, mixed>',
      'weights=' => 'array<array-key, mixed>|null',
      'aggregate=' => 'null|string',
    ],
    'redisarray::__call' => [
      0 => 'mixed',
      'function_name' => 'string',
      'arguments' => 'array<array-key, mixed>',
    ],
    'redisarray::__construct' => [
      0 => 'void',
      'name_or_hosts' => 'string',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'redisarray::_function' => [
      0 => 'bool|callable[impure]',
    ],
    'redisarray::_hosts' => [
      0 => 'array<array-key, mixed>',
    ],
    'redisarray::_rehash' => [
      0 => 'bool|null',
      'fn=' => 'callable[impure]|null',
    ],
    'redisarray::_target' => [
      0 => 'null|string',
      'key' => 'string',
    ],
    'redisarray::del' => [
      0 => 'bool',
      'key' => 'string',
      '...otherkeys=' => 'string',
    ],
    'redisarray::exec' => [
      0 => 'array<array-key, mixed>|null',
    ],
    'redisarray::flushall' => [
      0 => 'bool',
    ],
    'redisarray::flushdb' => [
      0 => 'bool',
    ],
    'redisarray::info' => [
      0 => 'array<array-key, mixed>',
    ],
    'redisarray::keys' => [
      0 => 'array<int, string>',
      'pattern' => 'string',
    ],
    'redisarray::mget' => [
      0 => 'array<array-key, mixed>',
      'keys' => 'array<array-key, string>',
    ],
    'redisarray::mset' => [
      0 => 'bool',
      'pairs' => 'array<array-key, mixed>',
    ],
    'redisarray::multi' => [
      0 => 'RedisArray',
      'host' => 'string',
      'mode=' => 'int|null',
    ],
    'redisarray::ping' => [
      0 => 'array<array-key, mixed>|bool',
    ],
    'redisarray::save' => [
      0 => 'bool',
    ],
    'redisarray::unlink' => [
      0 => 'int',
      'key' => 'string',
      '...otherkeys=' => 'string',
    ],
    'rediscluster::__construct' => [
      0 => 'void',
      'name' => 'null|string',
      'seeds=' => 'array<array-key, string>|null',
      'timeout=' => 'float',
      'read_timeout=' => 'float',
      'persistent=' => 'bool',
      'auth=' => 'array{0?: string, 1?: string, pass?: string, user?: string}|null|string',
      'context=' => 'array<array-key, mixed>|null',
    ],
    'rediscluster::_masters' => [
      0 => 'array<array-key, mixed>',
    ],
    'rediscluster::_prefix' => [
      0 => 'string',
      'key' => 'string',
    ],
    'rediscluster::_unserialize' => [
      0 => 'mixed',
      'value' => 'string',
    ],
    'rediscluster::append' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'string',
    ],
    'rediscluster::bgrewriteaof' => [
      0 => 'bool',
      'key_or_address' => 'array{0: string, 1: int}|string',
    ],
    'rediscluster::bgsave' => [
      0 => 'bool',
      'key_or_address' => 'array{0: string, 1: int}|string',
    ],
    'rediscluster::bitcount' => [
      0 => 'int',
      'key' => 'string',
      'start=' => 'int',
      'end=' => 'int',
      'bybit=' => 'bool',
    ],
    'rediscluster::bitop' => [
      0 => 'int',
      'operation' => 'string',
      'deskey' => 'string',
      'srckey' => 'string',
      '...otherkeys=' => 'string',
    ],
    'rediscluster::bitpos' => [
      0 => 'int',
      'key' => 'string',
      'bit' => 'bool',
      'start=' => 'int',
      'end=' => 'int',
      'bybit=' => 'bool',
    ],
    'rediscluster::blpop' => [
      0 => 'array<array-key, mixed>|null',
      'key' => 'array<array-key, mixed>',
      'timeout_or_key' => 'int',
      '...extra_args=' => 'mixed',
    ],
    'rediscluster::brpop' => [
      0 => 'array<array-key, mixed>|null',
      'key' => 'array<array-key, mixed>',
      'timeout_or_key' => 'int',
      '...extra_args=' => 'mixed',
    ],
    'rediscluster::brpoplpush' => [
      0 => 'false|string',
      'srckey' => 'string',
      'deskey' => 'string',
      'timeout' => 'int',
    ],
    'rediscluster::clearlasterror' => [
      0 => 'bool',
    ],
    'rediscluster::client' => [
      0 => 'array<array-key, mixed>|bool|string',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'subcommand' => 'string',
      'arg=' => 'null|string',
    ],
    'rediscluster::cluster' => [
      0 => 'mixed',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'command' => 'string',
      '...extra_args=' => 'mixed',
    ],
    'rediscluster::command' => [
      0 => 'array<array-key, mixed>|bool',
      '...extra_args=' => 'mixed',
    ],
    'rediscluster::config' => [
      0 => 'array<array-key, mixed>|bool',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'subcommand' => 'string',
      '...extra_args=' => 'string',
    ],
    'rediscluster::dbsize' => [
      0 => 'int',
      'key_or_address' => 'array{0: string, 1: int}|string',
    ],
    'rediscluster::decr' => [
      0 => 'int',
      'key' => 'string',
      'by=' => 'int',
    ],
    'rediscluster::decrby' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'int',
    ],
    'rediscluster::del' => [
      0 => 'int',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::dump' => [
      0 => 'false|string',
      'key' => 'string',
    ],
    'rediscluster::echo' => [
      0 => 'string',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'msg' => 'string',
    ],
    'rediscluster::evalsha' => [
      0 => 'mixed',
      'script_sha' => 'string',
      'args=' => 'array<array-key, mixed>',
      'num_keys=' => 'int',
    ],
    'rediscluster::exec' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'rediscluster::exists' => [
      0 => 'bool',
      'key' => 'string',
      '...other_keys=' => 'mixed',
    ],
    'rediscluster::expire' => [
      0 => 'bool',
      'key' => 'string',
      'timeout' => 'int',
      'mode=' => 'null|string',
    ],
    'rediscluster::expireat' => [
      0 => 'bool',
      'key' => 'string',
      'timestamp' => 'int',
      'mode=' => 'null|string',
    ],
    'rediscluster::flushall' => [
      0 => 'bool',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'async=' => 'bool',
    ],
    'rediscluster::flushdb' => [
      0 => 'bool',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'async=' => 'bool',
    ],
    'rediscluster::geoadd' => [
      0 => 'int',
      'key' => 'string',
      'lng' => 'float',
      'lat' => 'float',
      'member' => 'string',
      '...other_triples_and_options=' => 'float|string',
    ],
    'rediscluster::geodist' => [
      0 => 'RedisCluster|false|float',
      'key' => 'string',
      'src' => 'string',
      'dest' => 'string',
      'unit=' => 'null|string',
    ],
    'rediscluster::geohash' => [
      0 => 'array<int, string>',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'rediscluster::geopos' => [
      0 => 'array<int, array{0: string, 1: string}>',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'rediscluster::georadius' => [
      0 => 'mixed',
      'key' => 'string',
      'lng' => 'float',
      'lat' => 'float',
      'radius' => 'float',
      'unit' => 'string',
      'options=' => 'array<array-key, mixed>',
    ],
    'rediscluster::georadiusbymember' => [
      0 => 'array<array-key, string>',
      'key' => 'string',
      'member' => 'string',
      'radius' => 'float',
      'unit' => 'string',
      'options=' => 'array<array-key, mixed>',
    ],
    'rediscluster::get' => [
      0 => 'false|string',
      'key' => 'string',
    ],
    'rediscluster::getbit' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'int',
    ],
    'rediscluster::getlasterror' => [
      0 => 'null|string',
    ],
    'rediscluster::getmode' => [
      0 => 'int',
    ],
    'rediscluster::getoption' => [
      0 => 'int',
      'option' => 'int',
    ],
    'rediscluster::getrange' => [
      0 => 'string',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'rediscluster::getset' => [
      0 => 'string',
      'key' => 'string',
      'value' => 'string',
    ],
    'rediscluster::hdel' => [
      0 => 'false|int',
      'key' => 'string',
      'member' => 'string',
      '...other_members=' => 'string',
    ],
    'rediscluster::hexists' => [
      0 => 'bool',
      'key' => 'string',
      'member' => 'string',
    ],
    'rediscluster::hget' => [
      0 => 'false|string',
      'key' => 'string',
      'member' => 'string',
    ],
    'rediscluster::hgetall' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
    ],
    'rediscluster::hincrby' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
      'value' => 'int',
    ],
    'rediscluster::hincrbyfloat' => [
      0 => 'float',
      'key' => 'string',
      'member' => 'string',
      'value' => 'float',
    ],
    'rediscluster::hkeys' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
    ],
    'rediscluster::hlen' => [
      0 => 'false|int',
      'key' => 'string',
    ],
    'rediscluster::hmget' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'keys' => 'array<array-key, mixed>',
    ],
    'rediscluster::hmset' => [
      0 => 'bool',
      'key' => 'string',
      'key_values' => 'array<array-key, mixed>',
    ],
    'rediscluster::hscan' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      '&iterator' => 'int|null',
      'pattern=' => 'null|string',
      'count=' => 'int',
    ],
    'rediscluster::hset' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
      'value' => 'string',
    ],
    'rediscluster::hsetnx' => [
      0 => 'bool',
      'key' => 'string',
      'member' => 'string',
      'value' => 'string',
    ],
    'rediscluster::hstrlen' => [
      0 => 'int',
      'key' => 'string',
      'field' => 'string',
    ],
    'rediscluster::hvals' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
    ],
    'rediscluster::incr' => [
      0 => 'int',
      'key' => 'string',
      'by=' => 'int',
    ],
    'rediscluster::incrby' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'int',
    ],
    'rediscluster::incrbyfloat' => [
      0 => 'float',
      'key' => 'string',
      'value' => 'float',
    ],
    'rediscluster::info' => [
      0 => 'array<array-key, mixed>',
      'key_or_address' => 'array{0: string, 1: int}|string',
      '...sections=' => 'string',
    ],
    'rediscluster::keys' => [
      0 => 'array<array-key, mixed>',
      'pattern' => 'string',
    ],
    'rediscluster::lastsave' => [
      0 => 'int',
      'key_or_address' => 'array{0: string, 1: int}|string',
    ],
    'rediscluster::lget' => [
      0 => 'RedisCluster|bool|string',
      'key' => 'string',
      'index' => 'int',
    ],
    'rediscluster::lindex' => [
      0 => 'false|string',
      'key' => 'string',
      'index' => 'int',
    ],
    'rediscluster::linsert' => [
      0 => 'int',
      'key' => 'string',
      'pos' => 'string',
      'pivot' => 'string',
      'value' => 'string',
    ],
    'rediscluster::llen' => [
      0 => 'int',
      'key' => 'string',
    ],
    'rediscluster::lpop' => [
      0 => 'false|string',
      'key' => 'string',
      'count=' => 'int',
    ],
    'rediscluster::lpush' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
      '...other_values=' => 'string',
    ],
    'rediscluster::lpushx' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
    ],
    'rediscluster::lrange' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'rediscluster::lrem' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
      'count=' => 'int',
    ],
    'rediscluster::lset' => [
      0 => 'bool',
      'key' => 'string',
      'index' => 'int',
      'value' => 'string',
    ],
    'rediscluster::ltrim' => [
      0 => 'RedisCluster|bool',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
    ],
    'rediscluster::mget' => [
      0 => 'array<array-key, mixed>',
      'keys' => 'array<array-key, mixed>',
    ],
    'rediscluster::mset' => [
      0 => 'bool',
      'key_values' => 'array<array-key, mixed>',
    ],
    'rediscluster::msetnx' => [
      0 => 'RedisCluster|array<array-key, mixed>|false',
      'key_values' => 'array<array-key, mixed>',
    ],
    'rediscluster::multi' => [
      0 => 'RedisCluster|bool',
      'value=' => 'int',
    ],
    'rediscluster::object' => [
      0 => 'false|int|string',
      'subcommand' => 'string',
      'key' => 'string',
    ],
    'rediscluster::persist' => [
      0 => 'bool',
      'key' => 'string',
    ],
    'rediscluster::pexpire' => [
      0 => 'bool',
      'key' => 'string',
      'timeout' => 'int',
      'mode=' => 'null|string',
    ],
    'rediscluster::pexpireat' => [
      0 => 'bool',
      'key' => 'string',
      'timestamp' => 'int',
      'mode=' => 'null|string',
    ],
    'rediscluster::pfadd' => [
      0 => 'bool',
      'key' => 'string',
      'elements' => 'array<array-key, mixed>',
    ],
    'rediscluster::pfcount' => [
      0 => 'int',
      'key' => 'string',
    ],
    'rediscluster::pfmerge' => [
      0 => 'bool',
      'key' => 'string',
      'keys' => 'array<array-key, mixed>',
    ],
    'rediscluster::ping' => [
      0 => 'string',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'message=' => 'null|string',
    ],
    'rediscluster::psetex' => [
      0 => 'bool',
      'key' => 'string',
      'timeout' => 'int',
      'value' => 'string',
    ],
    'rediscluster::psubscribe' => [
      0 => 'void',
      'patterns' => 'array<array-key, mixed>',
      'callback' => 'callable[impure]',
    ],
    'rediscluster::pttl' => [
      0 => 'int',
      'key' => 'string',
    ],
    'rediscluster::publish' => [
      0 => 'int',
      'channel' => 'string',
      'message' => 'string',
    ],
    'rediscluster::pubsub' => [
      0 => 'array<array-key, mixed>',
      'key_or_address' => 'string',
      '...values=' => 'string',
    ],
    'rediscluster::randomkey' => [
      0 => 'string',
      'key_or_address' => 'array{0: string, 1: int}|string',
    ],
    'rediscluster::rawcommand' => [
      0 => 'mixed',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'command' => 'string',
      '...args=' => 'mixed',
    ],
    'rediscluster::rename' => [
      0 => 'bool',
      'key_src' => 'string',
      'key_dst' => 'string',
    ],
    'rediscluster::renamenx' => [
      0 => 'bool',
      'key' => 'string',
      'newkey' => 'string',
    ],
    'rediscluster::restore' => [
      0 => 'bool',
      'key' => 'string',
      'timeout' => 'int',
      'value' => 'string',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'rediscluster::role' => [
      0 => 'array<array-key, mixed>',
      'key_or_address' => 'array<array-key, mixed>|string',
    ],
    'rediscluster::rpop' => [
      0 => 'false|string',
      'key' => 'string',
      'count=' => 'int',
    ],
    'rediscluster::rpoplpush' => [
      0 => 'false|string',
      'src' => 'string',
      'dst' => 'string',
    ],
    'rediscluster::rpush' => [
      0 => 'false|int',
      'key' => 'string',
      '...elements=' => 'string',
    ],
    'rediscluster::rpushx' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
    ],
    'rediscluster::sadd' => [
      0 => 'false|int',
      'key' => 'string',
      'value' => 'string',
      '...other_values=' => 'string',
    ],
    'rediscluster::saddarray' => [
      0 => 'false|int',
      'key' => 'string',
      'values' => 'array<array-key, mixed>',
    ],
    'rediscluster::save' => [
      0 => 'bool',
      'key_or_address' => 'array{0: string, 1: int}|string',
    ],
    'rediscluster::scan' => [
      0 => 'array<array-key, mixed>|false',
      '&iterator' => 'int|null',
      'key_or_address' => 'array{0: string, 1: int}|string',
      'pattern=' => 'null|string',
      'count=' => 'int',
    ],
    'rediscluster::scard' => [
      0 => 'int',
      'key' => 'string',
    ],
    'rediscluster::script' => [
      0 => 'array<array-key, mixed>|bool|string',
      'key_or_address' => 'array{0: string, 1: int}|string',
      '...args=' => 'string',
    ],
    'rediscluster::sdiff' => [
      0 => 'list<string>',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::sdiffstore' => [
      0 => 'int',
      'dst' => 'string',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::set' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'string',
      'options=' => 'array<array-key, mixed>|int',
    ],
    'rediscluster::setbit' => [
      0 => 'int',
      'key' => 'string',
      'offset' => 'int',
      'onoff' => 'bool',
    ],
    'rediscluster::setex' => [
      0 => 'bool',
      'key' => 'string',
      'expire' => 'int',
      'value' => 'string',
    ],
    'rediscluster::setnx' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'string',
    ],
    'rediscluster::setoption' => [
      0 => 'bool',
      'option' => 'int',
      'value' => 'int|string',
    ],
    'rediscluster::setrange' => [
      0 => 'RedisCluster|false|int',
      'key' => 'string',
      'offset' => 'int',
      'value' => 'string',
    ],
    'rediscluster::sinter' => [
      0 => 'list<string>',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::sinterstore' => [
      0 => 'int',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::sismember' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'string',
    ],
    'rediscluster::slowlog' => [
      0 => 'array<array-key, mixed>|bool|int',
      'key_or_address' => 'array{0: string, 1: int}|string',
      '...args=' => 'string',
    ],
    'rediscluster::smembers' => [
      0 => 'list<string>',
      'key' => 'string',
    ],
    'rediscluster::smove' => [
      0 => 'bool',
      'src' => 'string',
      'dst' => 'string',
      'member' => 'string',
    ],
    'rediscluster::sort' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'rediscluster::spop' => [
      0 => 'string',
      'key' => 'string',
      'count=' => 'int',
    ],
    'rediscluster::srandmember' => [
      0 => 'array<array-key, mixed>|string',
      'key' => 'string',
      'count=' => 'int',
    ],
    'rediscluster::srem' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'string',
      '...other_values=' => 'string',
    ],
    'rediscluster::sscan' => [
      0 => 'array<array-key, mixed>|false',
      'key' => 'string',
      '&iterator' => 'int|null',
      'pattern=' => 'null',
      'count=' => 'int',
    ],
    'rediscluster::strlen' => [
      0 => 'int',
      'key' => 'string',
    ],
    'rediscluster::subscribe' => [
      0 => 'void',
      'channels' => 'array<array-key, mixed>',
      'cb' => 'callable[impure]',
    ],
    'rediscluster::sunion' => [
      0 => 'list<string>',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::sunionstore' => [
      0 => 'int',
      'dst' => 'string',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::time' => [
      0 => 'array<array-key, mixed>',
      'key_or_address' => 'array<array-key, mixed>|string',
    ],
    'rediscluster::ttl' => [
      0 => 'int',
      'key' => 'string',
    ],
    'rediscluster::type' => [
      0 => 'int',
      'key' => 'string',
    ],
    'rediscluster::unlink' => [
      0 => 'int',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::watch' => [
      0 => 'RedisCluster|bool',
      'key' => 'string',
      '...other_keys=' => 'string',
    ],
    'rediscluster::xack' => [
      0 => 'RedisCluster|false|int',
      'key' => 'string',
      'group' => 'string',
      'ids' => 'array<array-key, mixed>',
    ],
    'rediscluster::xadd' => [
      0 => 'RedisCluster|false|string',
      'key' => 'string',
      'id' => 'string',
      'values' => 'array<array-key, mixed>',
      'maxlen=' => 'int',
      'approx=' => 'bool',
    ],
    'rediscluster::xclaim' => [
      0 => 'RedisCluster|array<array-key, mixed>|false|string',
      'key' => 'string',
      'group' => 'string',
      'consumer' => 'string',
      'min_iddle' => 'int',
      'ids' => 'array<array-key, mixed>',
      'options' => 'array<array-key, mixed>',
    ],
    'rediscluster::xdel' => [
      0 => 'RedisCluster|false|int',
      'key' => 'string',
      'ids' => 'array<array-key, mixed>',
    ],
    'rediscluster::xgroup' => [
      0 => 'mixed',
      'operation' => 'string',
      'key=' => 'null|string',
      'group=' => 'null|string',
      'id_or_consumer=' => 'null|string',
      'mkstream=' => 'bool',
      'entries_read=' => 'int',
    ],
    'rediscluster::xinfo' => [
      0 => 'mixed',
      'operation' => 'string',
      'arg1=' => 'null|string',
      'arg2=' => 'null|string',
      'count=' => 'int',
    ],
    'rediscluster::xpending' => [
      0 => 'RedisCluster|array<array-key, mixed>|false',
      'key' => 'string',
      'group' => 'string',
      'start=' => 'null|string',
      'end=' => 'null|string',
      'count=' => 'int',
      'consumer=' => 'null|string',
    ],
    'rediscluster::xrange' => [
      0 => 'RedisCluster|array<array-key, mixed>|bool',
      'key' => 'string',
      'start' => 'string',
      'end' => 'string',
      'count=' => 'int',
    ],
    'rediscluster::xread' => [
      0 => 'RedisCluster|array<array-key, mixed>|bool',
      'streams' => 'array<array-key, mixed>',
      'count=' => 'int',
      'block=' => 'int',
    ],
    'rediscluster::xreadgroup' => [
      0 => 'RedisCluster|array<array-key, mixed>|bool',
      'group' => 'string',
      'consumer' => 'string',
      'streams' => 'array<array-key, mixed>',
      'count=' => 'int',
      'block=' => 'int',
    ],
    'rediscluster::xrevrange' => [
      0 => 'RedisCluster|array<array-key, mixed>|bool',
      'key' => 'string',
      'start' => 'string',
      'end' => 'string',
      'count=' => 'int',
    ],
    'rediscluster::xtrim' => [
      0 => 'RedisCluster|false|int',
      'key' => 'string',
      'maxlen' => 'int',
      'approx=' => 'bool',
      'minid=' => 'bool',
      'limit=' => 'int',
    ],
    'rediscluster::zadd' => [
      0 => 'int',
      'key' => 'string',
      'score_or_options' => 'float',
      '...more_scores_and_mems=' => 'string',
    ],
    'rediscluster::zcard' => [
      0 => 'int',
      'key' => 'string',
    ],
    'rediscluster::zcount' => [
      0 => 'int',
      'key' => 'string',
      'start' => 'string',
      'end' => 'string',
    ],
    'rediscluster::zincrby' => [
      0 => 'float',
      'key' => 'string',
      'value' => 'float',
      'member' => 'string',
    ],
    'rediscluster::zinterstore' => [
      0 => 'int',
      'dst' => 'string',
      'keys' => 'array<array-key, mixed>',
      'weights=' => 'array<array-key, mixed>|null',
      'aggregate=' => 'null|string',
    ],
    'rediscluster::zlexcount' => [
      0 => 'int',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
    ],
    'rediscluster::zrange' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'int',
      'end' => 'int',
      'options=' => 'bool|null',
    ],
    'rediscluster::zrangebylex' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
      'offset=' => 'int',
      'count=' => 'int',
    ],
    'rediscluster::zrangebyscore' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'start' => 'string',
      'end' => 'string',
      'options=' => 'array<array-key, mixed>',
    ],
    'rediscluster::zrank' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
    ],
    'rediscluster::zrem' => [
      0 => 'int',
      'key' => 'string',
      'value' => 'string',
      '...other_values=' => 'string',
    ],
    'rediscluster::zremrangebylex' => [
      0 => 'RedisCluster|false|int',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
    ],
    'rediscluster::zremrangebyrank' => [
      0 => 'int',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
    ],
    'rediscluster::zremrangebyscore' => [
      0 => 'int',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
    ],
    'rediscluster::zrevrange' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'rediscluster::zrevrangebylex' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'rediscluster::zrevrangebyscore' => [
      0 => 'array<array-key, mixed>',
      'key' => 'string',
      'min' => 'string',
      'max' => 'string',
      'options=' => 'array<array-key, mixed>|null',
    ],
    'rediscluster::zrevrank' => [
      0 => 'int',
      'key' => 'string',
      'member' => 'string',
    ],
    'rediscluster::zscan' => [
      0 => 'array<array-key, mixed>|false',
      'key' => 'string',
      '&iterator' => 'int|null',
      'pattern=' => 'null|string',
      'count=' => 'int',
    ],
    'rediscluster::zscore' => [
      0 => 'float',
      'key' => 'string',
      'member' => 'string',
    ],
    'rediscluster::zunionstore' => [
      0 => 'int',
      'dst' => 'string',
      'keys' => 'array<array-key, mixed>',
      'weights=' => 'array<array-key, mixed>|null',
      'aggregate=' => 'null|string',
    ],
    'swoole\\atomic::add' => [
      0 => 'int',
      'add_value=' => 'int',
    ],
    'swoole\\atomic::cmpset' => [
      0 => 'bool',
      'cmp_value' => 'int',
      'new_value' => 'int',
    ],
    'swoole\\atomic::get' => [
      0 => 'int',
    ],
    'swoole\\atomic::set' => [
      0 => 'void',
      'value' => 'int',
    ],
    'swoole\\atomic::sub' => [
      0 => 'int',
      'sub_value=' => 'int',
    ],
    'swoole\\client::__destruct' => [
      0 => 'void',
    ],
    'swoole\\client::close' => [
      0 => 'bool',
      'force=' => 'bool',
    ],
    'swoole\\client::connect' => [
      0 => 'bool',
      'host' => 'string',
      'port=' => 'int',
      'timeout=' => 'float',
      'sock_flag=' => 'int',
    ],
    'swoole\\client::getpeername' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'swoole\\client::getsockname' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'swoole\\client::isconnected' => [
      0 => 'bool',
    ],
    'swoole\\client::recv' => [
      0 => 'false|string',
      'size=' => 'int',
      'flag=' => 'int',
    ],
    'swoole\\client::send' => [
      0 => 'false|int',
      'data' => 'string',
      'flag=' => 'int',
    ],
    'swoole\\client::sendfile' => [
      0 => 'bool',
      'filename' => 'string',
      'offset=' => 'int',
      'length=' => 'int',
    ],
    'swoole\\client::sendto' => [
      0 => 'bool',
      'ip' => 'string',
      'port' => 'int',
      'data' => 'string',
    ],
    'swoole\\client::set' => [
      0 => 'bool',
      'settings' => 'array<array-key, mixed>',
    ],
    'swoole\\connection\\iterator::count' => [
      0 => 'int',
    ],
    'swoole\\connection\\iterator::current' => [
      0 => 'Connection',
    ],
    'swoole\\connection\\iterator::key' => [
      0 => 'int',
    ],
    'swoole\\connection\\iterator::next' => [
      0 => 'void',
    ],
    'swoole\\connection\\iterator::offsetexists' => [
      0 => 'bool',
      'fd' => 'int',
    ],
    'swoole\\connection\\iterator::offsetget' => [
      0 => 'Connection',
      'fd' => 'string',
    ],
    'swoole\\connection\\iterator::offsetset' => [
      0 => 'void',
      'fd' => 'int',
      'value' => 'mixed',
    ],
    'swoole\\connection\\iterator::offsetunset' => [
      0 => 'void',
      'fd' => 'int',
    ],
    'swoole\\connection\\iterator::rewind' => [
      0 => 'void',
    ],
    'swoole\\connection\\iterator::valid' => [
      0 => 'bool',
    ],
    'swoole\\coroutine::create' => [
      0 => 'false|int',
      'func' => 'callable[impure]',
      '...param=' => 'mixed',
    ],
    'swoole\\coroutine::getuid' => [
      0 => 'int',
    ],
    'swoole\\coroutine::resume' => [
      0 => 'bool',
      'cid' => 'int',
    ],
    'swoole\\coroutine::suspend' => [
      0 => 'bool',
    ],
    'swoole\\coroutine\\client::__destruct' => [
      0 => 'ReturnType',
    ],
    'swoole\\coroutine\\client::close' => [
      0 => 'bool',
    ],
    'swoole\\coroutine\\client::connect' => [
      0 => 'bool',
      'host' => 'string',
      'port=' => 'int',
      'timeout=' => 'float',
      'sock_flag=' => 'int',
    ],
    'swoole\\coroutine\\client::getpeername' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'swoole\\coroutine\\client::getsockname' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'swoole\\coroutine\\client::isconnected' => [
      0 => 'bool',
    ],
    'swoole\\coroutine\\client::recv' => [
      0 => 'false|string',
      'timeout=' => 'float',
    ],
    'swoole\\coroutine\\client::send' => [
      0 => 'false|int',
      'data' => 'string',
      'timeout=' => 'float',
    ],
    'swoole\\coroutine\\client::sendfile' => [
      0 => 'bool',
      'filename' => 'string',
      'offset=' => 'int',
      'length=' => 'int',
    ],
    'swoole\\coroutine\\client::sendto' => [
      0 => 'bool',
      'address' => 'string',
      'port' => 'int',
      'data' => 'string',
    ],
    'swoole\\coroutine\\client::set' => [
      0 => 'bool',
      'settings' => 'array<array-key, mixed>',
    ],
    'swoole\\coroutine\\http\\client::__destruct' => [
      0 => 'ReturnType',
    ],
    'swoole\\coroutine\\http\\client::addfile' => [
      0 => 'bool',
      'path' => 'string',
      'name' => 'string',
      'type=' => 'null|string',
      'filename=' => 'null|string',
      'offset=' => 'int',
      'length=' => 'int',
    ],
    'swoole\\coroutine\\http\\client::close' => [
      0 => 'bool',
    ],
    'swoole\\coroutine\\http\\client::execute' => [
      0 => 'bool',
      'path' => 'string',
    ],
    'swoole\\coroutine\\http\\client::get' => [
      0 => 'bool',
      'path' => 'string',
    ],
    'swoole\\coroutine\\http\\client::getdefer' => [
      0 => 'bool',
    ],
    'swoole\\coroutine\\http\\client::post' => [
      0 => 'bool',
      'path' => 'string',
      'data' => 'mixed',
    ],
    'swoole\\coroutine\\http\\client::recv' => [
      0 => 'Swoole\\WebSocket\\Frame|bool',
      'timeout=' => 'float',
    ],
    'swoole\\coroutine\\http\\client::set' => [
      0 => 'bool',
      'settings' => 'array<array-key, mixed>',
    ],
    'swoole\\coroutine\\http\\client::setcookies' => [
      0 => 'bool',
      'cookies' => 'array<array-key, mixed>',
    ],
    'swoole\\coroutine\\http\\client::setdata' => [
      0 => 'bool',
      'data' => 'array<array-key, mixed>|string',
      'length=' => 'int|null',
    ],
    'swoole\\coroutine\\http\\client::setdefer' => [
      0 => 'bool',
      'defer=' => 'bool',
    ],
    'swoole\\coroutine\\http\\client::setheaders' => [
      0 => 'bool',
      'headers' => 'array<array-key, mixed>',
    ],
    'swoole\\coroutine\\http\\client::setmethod' => [
      0 => 'bool',
      'method' => 'string',
    ],
    'swoole\\event::add' => [
      0 => 'false|int',
      'fd' => 'int',
      'read_callback=' => 'callable[impure]|null',
      'write_callback=' => 'callable[impure]|null',
      'events=' => 'int',
    ],
    'swoole\\event::defer' => [
      0 => 'bool',
      'callback' => 'callable[impure]',
    ],
    'swoole\\event::del' => [
      0 => 'bool',
      'fd' => 'string',
    ],
    'swoole\\event::exit' => [
      0 => 'void',
    ],
    'swoole\\event::set' => [
      0 => 'bool',
      'fd' => 'int',
      'read_callback=' => 'callable[impure]|null',
      'write_callback=' => 'callable[impure]|null',
      'events=' => 'int',
    ],
    'swoole\\event::wait' => [
      0 => 'void',
    ],
    'swoole\\event::write' => [
      0 => 'bool',
      'fd' => 'string',
      'data' => 'string',
    ],
    'swoole\\http\\request::rawcontent' => [
      0 => 'false|string',
    ],
    'swoole\\http\\response::cookie' => [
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
    'swoole\\http\\response::end' => [
      0 => 'bool',
      'content=' => 'null|string',
    ],
    'swoole\\http\\response::header' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'string',
      'format=' => 'bool',
    ],
    'swoole\\http\\response::initheader' => [
      0 => 'bool',
    ],
    'swoole\\http\\response::rawcookie' => [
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
    'swoole\\http\\response::sendfile' => [
      0 => 'bool',
      'filename' => 'string',
      'offset=' => 'int',
      'length=' => 'int',
      'delete_file=' => 'bool',
    ],
    'swoole\\http\\response::status' => [
      0 => 'bool',
      'http_code' => 'int',
      'reason=' => 'string',
    ],
    'swoole\\http\\response::write' => [
      0 => 'bool',
      'content' => 'string',
    ],
    'swoole\\http\\server::on' => [
      0 => 'bool',
      'event_name' => 'string',
      'callback' => 'callable[impure]',
    ],
    'swoole\\http\\server::start' => [
      0 => 'bool',
    ],
    'swoole\\lock::lock' => [
      0 => 'bool',
      'operation=' => 'int',
      'timeout=' => 'float',
    ],
    'swoole\\lock::unlock' => [
      0 => 'bool',
    ],
    'swoole\\process::__destruct' => [
      0 => 'void',
    ],
    'swoole\\process::alarm' => [
      0 => 'bool',
      'usec' => 'int',
      'type=' => 'int',
    ],
    'swoole\\process::close' => [
      0 => 'bool',
      'which=' => 'int',
    ],
    'swoole\\process::daemon' => [
      0 => 'bool',
      'nochdir=' => 'bool',
      'noclose=' => 'bool',
      'pipes=' => 'array<array-key, mixed>',
    ],
    'swoole\\process::exec' => [
      0 => 'bool',
      'exec_file' => 'string',
      'args' => 'array<array-key, mixed>',
    ],
    'swoole\\process::exit' => [
      0 => 'void',
      'exit_code=' => 'int',
    ],
    'swoole\\process::freequeue' => [
      0 => 'bool',
    ],
    'swoole\\process::kill' => [
      0 => 'bool',
      'pid' => 'int',
      'signal_no=' => 'int',
    ],
    'swoole\\process::name' => [
      0 => 'bool',
      'process_name' => 'string',
    ],
    'swoole\\process::pop' => [
      0 => 'false|string',
      'size=' => 'int',
    ],
    'swoole\\process::push' => [
      0 => 'bool',
      'data' => 'string',
    ],
    'swoole\\process::read' => [
      0 => 'false|string',
      'size=' => 'int',
    ],
    'swoole\\process::signal' => [
      0 => 'bool',
      'signal_no' => 'int',
      'callback=' => 'callable[impure]|null',
    ],
    'swoole\\process::start' => [
      0 => 'bool|int',
    ],
    'swoole\\process::statqueue' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'swoole\\process::usequeue' => [
      0 => 'bool',
      'key=' => 'int',
      'mode=' => 'int',
      'capacity=' => 'int',
    ],
    'swoole\\process::wait' => [
      0 => 'array<array-key, mixed>|false',
      'blocking=' => 'bool',
    ],
    'swoole\\process::write' => [
      0 => 'false|int',
      'data' => 'string',
    ],
    'swoole\\redis\\server::format' => [
      0 => 'false|string',
      'type' => 'int',
      'value=' => 'string',
    ],
    'swoole\\redis\\server::sethandler' => [
      0 => 'bool',
      'command' => 'string',
      'callback' => 'callable[impure]',
    ],
    'swoole\\redis\\server::start' => [
      0 => 'bool',
    ],
    'swoole\\server::addlistener' => [
      0 => 'Swoole\\Server\\Port|false',
      'host' => 'string',
      'port' => 'int',
      'sock_type' => 'int',
    ],
    'swoole\\server::addprocess' => [
      0 => 'false|int',
      'process' => 'Swoole\\Process',
    ],
    'swoole\\server::bind' => [
      0 => 'bool',
      'fd' => 'int',
      'uid' => 'int',
    ],
    'swoole\\server::close' => [
      0 => 'bool',
      'fd' => 'int',
      'reset=' => 'bool',
    ],
    'swoole\\server::confirm' => [
      0 => 'bool',
      'fd' => 'int',
    ],
    'swoole\\server::connection_info' => [
      0 => 'array<array-key, mixed>|false',
      'fd' => 'int',
      'reactor_id=' => 'int',
      'ignoreError=' => 'bool',
    ],
    'swoole\\server::connection_list' => [
      0 => 'array<array-key, mixed>|false',
      'start_fd=' => 'int',
      'find_count=' => 'int',
    ],
    'swoole\\server::exist' => [
      0 => 'bool',
      'fd' => 'int',
    ],
    'swoole\\server::finish' => [
      0 => 'bool',
      'data' => 'string',
    ],
    'swoole\\server::getclientinfo' => [
      0 => 'array<array-key, mixed>|false',
      'fd' => 'int',
      'reactor_id=' => 'int',
      'ignoreError=' => 'bool',
    ],
    'swoole\\server::getclientlist' => [
      0 => 'array<array-key, mixed>|false',
      'start_fd=' => 'int',
      'find_count=' => 'int',
    ],
    'swoole\\server::getlasterror' => [
      0 => 'int',
    ],
    'swoole\\server::heartbeat' => [
      0 => 'array<array-key, mixed>|false',
      'ifCloseConnection=' => 'bool',
    ],
    'swoole\\server::listen' => [
      0 => 'Swoole\\Server\\Port|false',
      'host' => 'string',
      'port' => 'int',
      'sock_type' => 'int',
    ],
    'swoole\\server::on' => [
      0 => 'bool',
      'event_name' => 'string',
      'callback' => 'callable[impure]',
    ],
    'swoole\\server::pause' => [
      0 => 'bool',
      'fd' => 'int',
    ],
    'swoole\\server::protect' => [
      0 => 'bool',
      'fd' => 'int',
      'is_protected=' => 'bool',
    ],
    'swoole\\server::reload' => [
      0 => 'bool',
      'only_reload_taskworker=' => 'bool',
    ],
    'swoole\\server::resume' => [
      0 => 'bool',
      'fd' => 'int',
    ],
    'swoole\\server::send' => [
      0 => 'bool',
      'fd' => 'int',
      'send_data' => 'string',
      'serverSocket=' => 'int',
    ],
    'swoole\\server::sendfile' => [
      0 => 'bool',
      'conn_fd' => 'int',
      'filename' => 'string',
      'offset=' => 'int',
      'length=' => 'int',
      'delete_file=' => 'bool',
    ],
    'swoole\\server::sendmessage' => [
      0 => 'bool',
      'message' => 'int',
      'dst_worker_id' => 'int',
    ],
    'swoole\\server::sendto' => [
      0 => 'bool',
      'ip' => 'string',
      'port' => 'int',
      'send_data' => 'string',
      'server_socket=' => 'int',
    ],
    'swoole\\server::sendwait' => [
      0 => 'bool',
      'conn_fd' => 'int',
      'send_data' => 'string',
    ],
    'swoole\\server::set' => [
      0 => 'bool',
      'settings' => 'array<array-key, mixed>',
    ],
    'swoole\\server::shutdown' => [
      0 => 'bool',
    ],
    'swoole\\server::start' => [
      0 => 'bool',
    ],
    'swoole\\server::stats' => [
      0 => 'array<array-key, mixed>',
    ],
    'swoole\\server::stop' => [
      0 => 'bool',
      'workerId=' => 'int',
    ],
    'swoole\\server::task' => [
      0 => 'false|int',
      'data' => 'string',
      'taskWorkerIndex=' => 'int',
      'finishCallback=' => 'callable[impure]|null',
    ],
    'swoole\\server::taskwait' => [
      0 => 'void',
      'data' => 'string',
      'timeout=' => 'float',
      'taskWorkerIndex=' => 'int',
    ],
    'swoole\\server::taskwaitmulti' => [
      0 => 'array<array-key, mixed>|false',
      'tasks' => 'array<array-key, mixed>',
      'timeout=' => 'float',
    ],
    'swoole\\server\\port::__destruct' => [
      0 => 'void',
    ],
    'swoole\\server\\port::on' => [
      0 => 'bool',
      'event_name' => 'string',
      'callback' => 'callable[impure]',
    ],
    'swoole\\server\\port::set' => [
      0 => 'bool',
      'settings' => 'array<array-key, mixed>',
    ],
    'swoole\\table::column' => [
      0 => 'bool',
      'name' => 'string',
      'type' => 'int',
      'size=' => 'int',
    ],
    'swoole\\table::count' => [
      0 => 'int',
      'mode=' => 'int',
    ],
    'swoole\\table::create' => [
      0 => 'bool',
    ],
    'swoole\\table::current' => [
      0 => 'array<array-key, mixed>',
    ],
    'swoole\\table::decr' => [
      0 => 'false|float|int',
      'key' => 'string',
      'column' => 'string',
      'incrby=' => 'int',
    ],
    'swoole\\table::del' => [
      0 => 'bool',
      'key' => 'string',
    ],
    'swoole\\table::destroy' => [
      0 => 'bool',
    ],
    'swoole\\table::exist' => [
      0 => 'bool',
      'key' => 'string',
    ],
    'swoole\\table::get' => [
      0 => 'array<array-key, mixed>|false|float|int|string',
      'key' => 'string',
      'field=' => 'null|string',
    ],
    'swoole\\table::incr' => [
      0 => 'false|float|int',
      'key' => 'string',
      'column' => 'string',
      'incrby=' => 'int',
    ],
    'swoole\\table::key' => [
      0 => 'string',
    ],
    'swoole\\table::next' => [
      0 => 'void',
    ],
    'swoole\\table::rewind' => [
      0 => 'void',
    ],
    'swoole\\table::set' => [
      0 => 'bool',
      'key' => 'string',
      'value' => 'array<array-key, mixed>',
    ],
    'swoole\\table::valid' => [
      0 => 'bool',
    ],
    'swoole\\timer::after' => [
      0 => 'false|int',
      'ms' => 'int',
      'callback' => 'callable[impure]',
      '...params=' => 'mixed',
    ],
    'swoole\\timer::clear' => [
      0 => 'bool',
      'timer_id' => 'int',
    ],
    'swoole\\timer::exists' => [
      0 => 'bool',
      'timer_id' => 'int',
    ],
    'swoole\\timer::tick' => [
      0 => 'false|int',
      'ms' => 'int',
      'callback' => 'callable[impure]',
      '...params=' => 'string',
    ],
    'swoole\\websocket\\server::exist' => [
      0 => 'bool',
      'fd' => 'int',
    ],
    'swoole\\websocket\\server::on' => [
      0 => 'bool',
      'event_name' => 'string',
      'callback' => 'callable[impure]',
    ],
    'swoole\\websocket\\server::pack' => [
      0 => 'string',
      'data' => 'string',
      'opcode=' => 'int',
      'flags=' => 'int',
    ],
    'swoole\\websocket\\server::push' => [
      0 => 'bool',
      'fd' => 'int',
      'data' => 'string',
      'opcode=' => 'int',
      'flags=' => 'int',
    ],
    'swoole\\websocket\\server::unpack' => [
      0 => 'Swoole\\WebSocket\\Frame|false',
      'data' => 'string',
    ],
    'swoole_async_set' => [
      0 => 'bool',
      'settings' => 'array<array-key, mixed>',
    ],
    'swoole_client_select' => [
      0 => 'false|int',
      '&read' => 'array<array-key, mixed>|null',
      '&write' => 'array<array-key, mixed>|null',
      '&except' => 'array<array-key, mixed>|null',
      'timeout=' => 'float|null',
    ],
    'swoole_cpu_num' => [
      0 => 'int',
    ],
    'swoole_errno' => [
      0 => 'int',
    ],
    'swoole_event_add' => [
      0 => 'false|int',
      'fd' => 'int',
      'read_callback=' => 'callable[impure]|null',
      'write_callback=' => 'callable[impure]|null',
      'events=' => 'int',
    ],
    'swoole_event_defer' => [
      0 => 'bool',
      'callback' => 'callable[impure]',
    ],
    'swoole_event_del' => [
      0 => 'bool',
      'fd' => 'int',
    ],
    'swoole_event_exit' => [
      0 => 'void',
    ],
    'swoole_event_set' => [
      0 => 'bool',
      'fd' => 'int',
      'read_callback=' => 'callable[impure]|null',
      'write_callback=' => 'callable[impure]|null',
      'events=' => 'int',
    ],
    'swoole_event_wait' => [
      0 => 'void',
    ],
    'swoole_event_write' => [
      0 => 'bool',
      'fd' => 'int',
      'data' => 'string',
    ],
    'swoole_get_local_ip' => [
      0 => 'array<array-key, mixed>',
      'family=' => 'int',
    ],
    'swoole_last_error' => [
      0 => 'int',
    ],
    'swoole_select' => [
      0 => 'false|int',
      '&read' => 'array<array-key, mixed>|null',
      '&write' => 'array<array-key, mixed>|null',
      '&except' => 'array<array-key, mixed>|null',
      'timeout=' => 'float|null',
    ],
    'swoole_set_process_name' => [
      0 => 'bool',
      'process_name' => 'string',
    ],
    'swoole_strerror' => [
      0 => 'string',
      'errno' => 'int',
      'error_type=' => 'int',
    ],
    'swoole_timer_after' => [
      0 => 'false|int',
      'ms' => 'int',
      'callback' => 'callable[impure]',
      '...params=' => 'mixed',
    ],
    'swoole_timer_exists' => [
      0 => 'bool',
      'timer_id' => 'int',
    ],
    'swoole_timer_tick' => [
      0 => 'false|int',
      'ms' => 'int',
      'callback' => 'callable[impure]',
      '...params=' => 'mixed',
    ],
    'swoole_version' => [
      0 => 'string',
    ],
    'zmqcontext::__construct' => [
      0 => 'void',
      'io_threads=' => 'int',
      'persistent=' => 'bool',
    ],
    'zmqcontext::getopt' => [
      0 => 'int|string',
      'option' => 'string',
    ],
    'zmqcontext::getsocket' => [
      0 => 'ZMQSocket',
      'type' => 'int',
      'dsn' => 'string',
      'on_new_socket=' => 'callable[impure]',
    ],
    'zmqcontext::ispersistent' => [
      0 => 'bool',
    ],
    'zmqcontext::setopt' => [
      0 => 'ZMQContext',
      'option' => 'int',
      'value' => 'mixed',
    ],
    'zmqdevice::getidletimeout' => [
      0 => 'ZMQDevice',
    ],
    'zmqdevice::gettimertimeout' => [
      0 => 'ZMQDevice',
    ],
    'zmqdevice::run' => [
      0 => 'void',
    ],
    'zmqdevice::setidlecallback' => [
      0 => 'ZMQDevice',
      'idle_callback' => 'callable[impure]',
      'timeout' => 'int',
      'user_data=' => 'mixed',
    ],
    'zmqdevice::setidletimeout' => [
      0 => 'ZMQDevice',
      'timeout' => 'int',
    ],
    'zmqdevice::settimercallback' => [
      0 => 'ZMQDevice',
      'idle_callback' => 'callable[impure]',
      'timeout' => 'int',
      'user_data=' => 'mixed',
    ],
    'zmqdevice::settimertimeout' => [
      0 => 'ZMQDevice',
      'timeout' => 'int',
    ],
    'zmqpoll::add' => [
      0 => 'string',
      'entry' => 'mixed',
      'type' => 'int',
    ],
    'zmqpoll::clear' => [
      0 => 'ZMQPoll',
    ],
    'zmqpoll::count' => [
      0 => 'int',
    ],
    'zmqpoll::getlasterrors' => [
      0 => 'array<array-key, mixed>',
    ],
    'zmqpoll::poll' => [
      0 => 'int',
      '&w readable' => 'array<array-key, mixed>',
      '&w writable' => 'array<array-key, mixed>',
      'timeout=' => 'int',
    ],
    'zmqpoll::remove' => [
      0 => 'bool',
      'remove' => 'mixed',
    ],
    'zmqsocket::__construct' => [
      0 => 'void',
      'ZMQContext' => 'ZMQContext',
      'type' => 'int',
      'persistent_id=' => 'string',
      'on_new_socket=' => 'callable[impure]',
    ],
    'zmqsocket::bind' => [
      0 => 'ZMQSocket',
      'dsn' => 'string',
      'force=' => 'bool',
    ],
    'zmqsocket::connect' => [
      0 => 'ZMQSocket',
      'dsn' => 'string',
      'force=' => 'bool',
    ],
    'zmqsocket::disconnect' => [
      0 => 'ZMQSocket',
      'dsn' => 'string',
    ],
    'zmqsocket::getendpoints' => [
      0 => 'array<array-key, mixed>',
    ],
    'zmqsocket::getpersistentid' => [
      0 => 'null|string',
    ],
    'zmqsocket::getsockettype' => [
      0 => 'int',
    ],
    'zmqsocket::getsockopt' => [
      0 => 'int|string',
      'key' => 'string',
    ],
    'zmqsocket::ispersistent' => [
      0 => 'bool',
    ],
    'zmqsocket::recv' => [
      0 => 'string',
      'mode=' => 'int',
    ],
    'zmqsocket::recvmulti' => [
      0 => 'array<array-key, string>',
      'mode=' => 'int',
    ],
    'zmqsocket::send' => [
      0 => 'ZMQSocket',
      'message' => 'array<array-key, mixed>',
      'mode=' => 'int',
    ],
    'zmqsocket::sendmulti' => [
      0 => 'ZMQSocket',
      'message' => 'array<array-key, mixed>',
      'mode=' => 'int',
    ],
    'zmqsocket::setsockopt' => [
      0 => 'ZMQSocket',
      'key' => 'int',
      'value' => 'mixed',
    ],
    'zmqsocket::unbind' => [
      0 => 'ZMQSocket',
      'dsn' => 'string',
    ],
    'zookeeper::addauth' => [
      0 => 'bool',
      'scheme' => 'string',
      'cert' => 'string',
      'completion_cb=' => 'callable[impure]',
    ],
    'zookeeper::close' => [
      0 => 'void',
    ],
    'zookeeper::connect' => [
      0 => 'void',
      'host' => 'string',
      'watcher_cb=' => 'callable[impure]',
      'recv_timeout=' => 'int',
    ],
    'zookeeper::create' => [
      0 => 'string',
      'path' => 'string',
      'value=' => 'string',
      'acl=' => 'array<array-key, mixed>',
      'flags=' => 'int',
    ],
    'zookeeper::delete' => [
      0 => 'bool',
      'path' => 'string',
      'version=' => 'int',
    ],
    'zookeeper::exists' => [
      0 => 'bool',
      'path' => 'string',
      'watcher_cb=' => 'callable[impure]',
    ],
    'zookeeper::get' => [
      0 => 'string',
      'path' => 'string',
      'watcher_cb=' => 'callable[impure]',
      '&stat_info=' => 'array<array-key, mixed>',
      'max_size=' => 'int',
    ],
    'zookeeper::getacl' => [
      0 => 'array<array-key, mixed>',
      'path' => 'string',
    ],
    'zookeeper::getchildren' => [
      0 => 'array<array-key, mixed>|false',
      'path' => 'string',
      'watcher_cb=' => 'callable[impure]',
    ],
    'zookeeper::getclientid' => [
      0 => 'int',
    ],
    'zookeeper::getconfig' => [
      0 => 'ZookeeperConfig',
    ],
    'zookeeper::getrecvtimeout' => [
      0 => 'int',
    ],
    'zookeeper::getstate' => [
      0 => 'int',
    ],
    'zookeeper::isrecoverable' => [
      0 => 'bool',
    ],
    'zookeeper::set' => [
      0 => 'bool',
      'path' => 'string',
      'value=' => 'string',
      'version=' => 'int',
      '&stat_info=' => 'array<array-key, mixed>',
    ],
    'zookeeper::setacl' => [
      0 => 'bool',
      'path' => 'string',
      'version' => 'int',
      'acl' => 'array<array-key, mixed>',
    ],
    'zookeeper::setdebuglevel' => [
      0 => 'bool',
      'level' => 'int',
    ],
    'zookeeper::setdeterministicconnorder' => [
      0 => 'bool',
      'trueOrFalse' => 'bool',
    ],
    'zookeeper::setlogstream' => [
      0 => 'bool',
      'stream' => 'resource',
    ],
    'zookeeper::setwatcher' => [
      0 => 'bool',
      'watcher_cb' => 'callable[impure]',
    ],
    'zookeeper_dispatch' => [
      0 => 'void',
    ],
    'zookeeperconfig::add' => [
      0 => 'void',
      'members' => 'string',
      'version=' => 'int',
      '&stat_info=' => 'array<array-key, mixed>',
    ],
    'zookeeperconfig::get' => [
      0 => 'string',
      'watcher_cb=' => 'callable[impure]',
      '&stat_info=' => 'array<array-key, mixed>',
    ],
    'zookeeperconfig::remove' => [
      0 => 'void',
      'members' => 'string',
      'version=' => 'int',
      '&stat_info=' => 'array<array-key, mixed>',
    ],
    'zookeeperconfig::set' => [
      0 => 'void',
      'members' => 'string',
      'version=' => 'int',
      '&stat_info=' => 'array<array-key, mixed>',
    ],
  ],
];