<?php // phpcs:ignoreFile

return [
  'added' => [
    'array_key_first' => [
      0 => 'int|null|string',
      'arg' => 'array<array-key, mixed>',
    ],
    'array_key_last' => [
      0 => 'int|null|string',
      'arg' => 'array<array-key, mixed>',
    ],
    'datetime::createfromimmutable' => [
      0 => 'static',
      'DateTimeImmutable' => 'DateTimeImmutable',
    ],
    'fpm_get_status' => [
      0 => 'array<array-key, mixed>|false',
    ],
    'gc_status' => [
      0 => 'array{collected: int, roots: int, runs: int, threshold: int}',
    ],
    'gmp_binomial' => [
      0 => 'GMP|false',
      'a' => 'GMP|int|string',
      'b' => 'int',
    ],
    'gmp_kronecker' => [
      0 => 'int',
      'a' => 'GMP|int|string',
      'b' => 'GMP|int|string',
    ],
    'gmp_lcm' => [
      0 => 'GMP',
      'a' => 'GMP|int|string',
      'b' => 'GMP|int|string',
    ],
    'gmp_perfect_power' => [
      0 => 'bool',
      'a' => 'GMP|int|string',
    ],
    'hrtime' => [
      0 => 'array{0: int, 1: int}|false',
      'get_as_number' => 'false',
    ],
    'hrtime\'1' => [
      0 => 'false|float|int',
      'as_number=' => 'true',
    ],
    'is_countable' => [
      0 => 'bool',
      'var' => 'mixed',
    ],
    'jsonexception::__clone' => [
      0 => 'void',
    ],
    'jsonexception::__construct' => [
      0 => 'void',
      'message=' => 'string',
      'code=' => 'int',
      'previous=' => 'Throwable|null',
    ],
    'jsonexception::__tostring' => [
      0 => 'string',
    ],
    'jsonexception::__wakeup' => [
      0 => 'void',
    ],
    'jsonexception::getcode' => [
      0 => 'int',
    ],
    'jsonexception::getfile' => [
      0 => 'string',
    ],
    'jsonexception::getline' => [
      0 => 'int',
    ],
    'jsonexception::getmessage' => [
      0 => 'string',
    ],
    'jsonexception::getprevious' => [
      0 => 'Throwable|null',
    ],
    'jsonexception::gettrace' => [
      0 => 'list<array{args?: array<array-key, mixed>, class?: class-string, file?: string, function: string, line?: int, type?: \'->\'|\'::\'}>',
    ],
    'jsonexception::gettraceasstring' => [
      0 => 'string',
    ],
    'ldap_add_ext' => [
      0 => 'false|resource',
      'link_identifier' => 'resource',
      'dn' => 'string',
      'entry' => 'array<array-key, mixed>',
      'servercontrols=' => 'array<array-key, mixed>',
    ],
    'ldap_bind_ext' => [
      0 => 'false|resource',
      'link_identifier' => 'resource',
      'bind_rdn=' => 'null|string',
      'bind_password=' => 'null|string',
      'servercontrols=' => 'array<array-key, mixed>',
    ],
    'ldap_delete_ext' => [
      0 => 'false|resource',
      'link_identifier' => 'resource',
      'dn' => 'string',
      'servercontrols=' => 'array<array-key, mixed>',
    ],
    'ldap_exop_refresh' => [
      0 => 'false|int',
      'link' => 'resource',
      'dn' => 'string',
      'ttl' => 'int',
    ],
    'ldap_mod_add_ext' => [
      0 => 'false|resource',
      'link_identifier' => 'resource',
      'dn' => 'string',
      'entry' => 'array<array-key, mixed>',
      'servercontrols=' => 'array<array-key, mixed>',
    ],
    'ldap_mod_del_ext' => [
      0 => 'false|resource',
      'link_identifier' => 'resource',
      'dn' => 'string',
      'entry' => 'array<array-key, mixed>',
      'servercontrols=' => 'array<array-key, mixed>',
    ],
    'ldap_mod_replace_ext' => [
      0 => 'false|resource',
      'link_identifier' => 'resource',
      'dn' => 'string',
      'entry' => 'array<array-key, mixed>',
      'servercontrols=' => 'array<array-key, mixed>',
    ],
    'ldap_rename_ext' => [
      0 => 'false|resource',
      'link_identifier' => 'resource',
      'dn' => 'string',
      'newrdn' => 'string',
      'newparent' => 'string',
      'deleteoldrdn' => 'bool',
      'servercontrols=' => 'array<array-key, mixed>',
    ],
    'net_get_interfaces' => [
      0 => 'array<string, array<string, mixed>>|false',
    ],
    'normalizer::getrawdecomposition' => [
      0 => 'null|string',
      'input' => 'string',
    ],
    'normalizer_get_raw_decomposition' => [
      0 => 'null|string',
      'input' => 'string',
    ],
    'openssl_pkey_derive' => [
      0 => 'false|string',
      'peer_pub_key' => 'mixed',
      'priv_key' => 'mixed',
      'keylen=' => 'int|null',
    ],
    'readline_list_history' => [
      0 => 'array<array-key, mixed>',
    ],
    'session_set_cookie_params\'1' => [
      0 => 'bool',
      'lifetime_or_options' => 'array{domain?: null|string, httponly?: bool|null, lifetime?: int|null, path?: null|string, samesite?: null|string, secure?: bool|null}',
    ],
    'setcookie\'1' => [
      0 => 'bool',
      'name' => 'string',
      'value=' => 'string',
      'expires_or_options=' => 'array<array-key, mixed>',
    ],
    'setrawcookie\'1' => [
      0 => 'bool',
      'name' => 'string',
      'value=' => 'string',
      'expires_or_options=' => 'array<array-key, mixed>',
    ],
    'socket_wsaprotocol_info_export' => [
      0 => 'false|string',
      'socket' => 'resource',
      'process_id' => 'int',
    ],
    'socket_wsaprotocol_info_import' => [
      0 => 'false|resource',
      'info_id' => 'string',
    ],
    'socket_wsaprotocol_info_release' => [
      0 => 'bool',
      'info_id' => 'string',
    ],
    'splpriorityqueue::iscorrupted' => [
      0 => 'bool',
    ],
    'spoofchecker::setrestrictionlevel' => [
      0 => 'void',
      'level' => 'int',
    ],
  ],
  'changed' => [
    'array_push' => [
      'old' => [
        0 => 'int',
        '&stack' => 'array<array-key, mixed>',
        '...vars' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        '&stack' => 'array<array-key, mixed>',
        '...vars=' => 'mixed',
      ],
    ],
    'array_unshift' => [
      'old' => [
        0 => 'int',
        '&stack' => 'array<array-key, mixed>',
        '...vars' => 'mixed',
      ],
      'new' => [
        0 => 'int',
        '&stack' => 'array<array-key, mixed>',
        '...vars=' => 'mixed',
      ],
    ],
    'bcscale' => [
      'old' => [
        0 => 'int',
        'scale' => 'int',
      ],
      'new' => [
        0 => 'int',
        'scale=' => 'int',
      ],
    ],
    'copy' => [
      'old' => [
        0 => 'bool',
        'source_file' => 'string',
        'destination_file' => 'string',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'source_file' => 'string',
        'destination_file' => 'string',
        'context=' => 'null|resource',
      ],
    ],
    'dateinterval::__set_state' => [
      'old' => [
        0 => 'DateInterval',
      ],
      'new' => [
        0 => 'DateInterval',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'datetimezone::__set_state' => [
      'old' => [
        0 => 'DateTimeZone',
      ],
      'new' => [
        0 => 'DateTimeZone',
        'array' => 'array<array-key, mixed>',
      ],
    ],
    'define' => [
      'old' => [
        0 => 'bool',
        'constant_name' => 'string',
        'value' => 'array<array-key, mixed>|null|scalar',
        'case_insensitive=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'constant_name' => 'string',
        'value' => 'array<array-key, mixed>|null|scalar',
        'case_insensitive=' => 'false',
      ],
    ],
    'fopen' => [
      'old' => [
        0 => 'false|resource',
        'filename' => 'string',
        'mode' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'false|resource',
        'filename' => 'string',
        'mode' => 'string',
        'use_include_path=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'ftp_append' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode=' => 'int',
      ],
    ],
    'ftp_fget' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'fp' => 'resource',
        'remote_file' => 'string',
        'mode' => 'int',
        'resumepos=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'fp' => 'resource',
        'remote_file' => 'string',
        'mode=' => 'int',
        'resumepos=' => 'int',
      ],
    ],
    'ftp_fput' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'fp' => 'resource',
        'mode' => 'int',
        'startpos=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'fp' => 'resource',
        'mode=' => 'int',
        'startpos=' => 'int',
      ],
    ],
    'ftp_get' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'local_file' => 'string',
        'remote_file' => 'string',
        'mode' => 'int',
        'resume_pos=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'local_file' => 'string',
        'remote_file' => 'string',
        'mode=' => 'int',
        'resume_pos=' => 'int',
      ],
    ],
    'ftp_nb_fget' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
        'fp' => 'resource',
        'remote_file' => 'string',
        'mode' => 'int',
        'resumepos=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'resource',
        'fp' => 'resource',
        'remote_file' => 'string',
        'mode=' => 'int',
        'resumepos=' => 'int',
      ],
    ],
    'ftp_nb_fput' => [
      'old' => [
        0 => 'int',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'fp' => 'resource',
        'mode' => 'int',
        'startpos=' => 'int',
      ],
      'new' => [
        0 => 'int',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'fp' => 'resource',
        'mode=' => 'int',
        'startpos=' => 'int',
      ],
    ],
    'ftp_nb_get' => [
      'old' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'local_file' => 'string',
        'remote_file' => 'string',
        'mode' => 'int',
        'resume_pos=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'local_file' => 'string',
        'remote_file' => 'string',
        'mode=' => 'int',
        'resume_pos=' => 'int',
      ],
    ],
    'ftp_nb_put' => [
      'old' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode' => 'int',
        'startpos=' => 'int',
      ],
      'new' => [
        0 => 'false|int',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode=' => 'int',
        'startpos=' => 'int',
      ],
    ],
    'ftp_put' => [
      'old' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode' => 'int',
        'startpos=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'ftp' => 'resource',
        'remote_file' => 'string',
        'local_file' => 'string',
        'mode=' => 'int',
        'startpos=' => 'int',
      ],
    ],
    'image2wbmp' => [
      'old' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|string',
        'threshold=' => 'int',
      ],
      'new' => [
        0 => 'bool',
        'im' => 'resource',
        'filename=' => 'null|string',
        'foreground=' => 'int',
      ],
    ],
    'ldap_add' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_compare' => [
      'old' => [
        0 => 'bool|int',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'attribute' => 'string',
        'value' => 'string',
      ],
      'new' => [
        0 => 'bool|int',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'attribute' => 'string',
        'value' => 'string',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_delete' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
      ],
      'new' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_exop_passwd' => [
      'old' => [
        0 => 'bool|string',
        'link' => 'resource',
        'user' => 'string',
        'oldpw' => 'string',
        'newpw' => 'string',
      ],
      'new' => [
        0 => 'bool|string',
        'link' => 'resource',
        'user=' => 'string',
        'oldpw=' => 'string',
        'newpw=' => 'string',
        '&w serverctrls=' => 'array<array-key, mixed>',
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
      ],
      'new' => [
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
    ],
    'ldap_mod_add' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_mod_del' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_mod_replace' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_modify' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'entry' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
      ],
    ],
    'ldap_modify_batch' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'modifications_info' => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'modifications_info' => 'array<array-key, mixed>',
        'servercontrols=' => 'array<array-key, mixed>',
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
      ],
      'new' => [
        0 => 'bool',
        'link' => 'resource',
        'result' => 'resource',
        '&w errcode' => 'int',
        '&w matcheddn=' => 'string',
        '&w errmsg=' => 'string',
        '&w referrals=' => 'array<array-key, mixed>',
        '&w serverctrls=' => 'array<array-key, mixed>',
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
      ],
      'new' => [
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
    ],
    'ldap_rename' => [
      'old' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'newrdn' => 'string',
        'newparent' => 'string',
        'deleteoldrdn' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'link_identifier' => 'resource',
        'dn' => 'string',
        'newrdn' => 'string',
        'newparent' => 'string',
        'deleteoldrdn' => 'bool',
        'servercontrols=' => 'array<array-key, mixed>',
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
      ],
      'new' => [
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
    ],
    'mkdir' => [
      'old' => [
        0 => 'bool',
        'pathname' => 'string',
        'mode=' => 'int',
        'recursive=' => 'bool',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'pathname' => 'string',
        'mode=' => 'int',
        'recursive=' => 'bool',
        'context=' => 'null|resource',
      ],
    ],
    'recursivetreeiterator::setpostfix' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'void',
        'postfix' => 'string',
      ],
    ],
    'rename' => [
      'old' => [
        0 => 'bool',
        'old_name' => 'string',
        'new_name' => 'string',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'old_name' => 'string',
        'new_name' => 'string',
        'context=' => 'null|resource',
      ],
    ],
    'rmdir' => [
      'old' => [
        0 => 'bool',
        'dirname' => 'string',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'dirname' => 'string',
        'context=' => 'null|resource',
      ],
    ],
    'session_get_cookie_params' => [
      'old' => [
        0 => 'array{domain: null|string, httponly: bool|null, lifetime: int|null, path: null|string, secure: bool|null}',
      ],
      'new' => [
        0 => 'array{domain: null|string, httponly: bool|null, lifetime: int|null, path: null|string, samesite: null|string, secure: bool|null}',
      ],
    ],
    'session_set_cookie_params' => [
      'old' => [
        0 => 'bool',
        'lifetime' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'lifetime_or_options' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
      ],
    ],
    'setcookie' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'value=' => 'string',
        'expires=' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'value=' => 'string',
        'expires_or_options=' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
      ],
    ],
    'setrawcookie' => [
      'old' => [
        0 => 'bool',
        'name' => 'string',
        'value=' => 'string',
        'expires=' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'name' => 'string',
        'value=' => 'string',
        'expires_or_options=' => 'int',
        'path=' => 'string',
        'domain=' => 'string',
        'secure=' => 'bool',
        'httponly=' => 'bool',
      ],
    ],
    'soapserver::setclass' => [
      'old' => [
        0 => 'void',
        'class_name' => 'string',
        'args=' => 'mixed',
      ],
      'new' => [
        0 => 'void',
        'class_name' => 'string',
        '...args=' => 'mixed',
      ],
    ],
    'tidy::__construct' => [
      'old' => [
        0 => 'void',
      ],
      'new' => [
        0 => 'void',
        'filename=' => 'string',
        'config_file=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
        'use_include_path=' => 'bool',
      ],
    ],
    'tidy::getopt' => [
      'old' => [
        0 => 'bool|int|string',
      ],
      'new' => [
        0 => 'bool|int|string',
        'option' => 'string',
      ],
    ],
    'tidy::getoptdoc' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'false|string',
        'optname' => 'string',
      ],
    ],
    'tidy::parsefile' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'file' => 'string',
        'config_options=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
        'use_include_path=' => 'bool',
      ],
    ],
    'tidy::parsestring' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'input' => 'string',
        'config_options=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
      ],
    ],
    'tidy::repairfile' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'false|string',
        'filename' => 'string',
        'config_file=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
        'use_include_path=' => 'bool',
      ],
    ],
    'tidy::repairstring' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'false|string',
        'data' => 'string',
        'config_file=' => 'array<array-key, mixed>|string',
        'encoding=' => 'string',
      ],
    ],
    'tidy_access_count' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'object' => 'tidy',
      ],
    ],
    'tidy_clean_repair' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'tidy',
      ],
    ],
    'tidy_config_count' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'object' => 'tidy',
      ],
    ],
    'tidy_diagnose' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'tidy',
      ],
    ],
    'tidy_error_count' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'object' => 'tidy',
      ],
    ],
    'tidy_get_config' => [
      'old' => [
        0 => 'array<array-key, mixed>',
      ],
      'new' => [
        0 => 'array<array-key, mixed>',
        'object' => 'tidy',
      ],
    ],
    'tidy_get_error_buffer' => [
      'old' => [
        0 => 'false|string',
      ],
      'new' => [
        0 => 'false|string',
        'object' => 'tidy',
      ],
    ],
    'tidy_get_html_ver' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'object' => 'tidy',
      ],
    ],
    'tidy_get_output' => [
      'old' => [
        0 => 'string',
      ],
      'new' => [
        0 => 'string',
        'object' => 'tidy',
      ],
    ],
    'tidy_get_status' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'object' => 'tidy',
      ],
    ],
    'tidy_is_xhtml' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'tidy',
      ],
    ],
    'tidy_is_xml' => [
      'old' => [
        0 => 'bool',
      ],
      'new' => [
        0 => 'bool',
        'object' => 'tidy',
      ],
    ],
    'tidy_warning_count' => [
      'old' => [
        0 => 'int',
      ],
      'new' => [
        0 => 'int',
        'object' => 'tidy',
      ],
    ],
    'unlink' => [
      'old' => [
        0 => 'bool',
        'filename' => 'string',
        'context=' => 'resource',
      ],
      'new' => [
        0 => 'bool',
        'filename' => 'string',
        'context=' => 'null|resource',
      ],
    ],
  ],
  'removed' => [],
];