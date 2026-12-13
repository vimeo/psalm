<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\TestCase;
use Psalm\Internal\Codebase\ImpureFunctionsList;
use Psalm\Storage\Capabilities;

use function dirname;
use function in_array;
use function preg_match;

final class ImpureFunctionsListTest extends TestCase
{
    /** The functions of the extensions PHP ships, or did */
    private const PREFIXES = 'collator|curl|date|datefmt|db2|dba|deflate|enchant|finfo|ftp|imap|inflate|intlcal'
        . '|intlgregcal|ldap|mb|msg|msgfmt|mysqli|numfmt|ob|oci|odbc|openssl|pg|pspell|sem|session|shm|shmop'
        . '|snmp|snmp2|snmp3|socket|stream|xml|xmlwriter';

    /** What functions with side effects are called */
    private const VERBS = 'set|add|put|insert|replace|delete|remove|rename|append|send|execute|exec|query|commit'
        . '|rollback|autocommit|connect|close|free|clear|reset|flush|fetch|seek|start|end|store|save|register'
        . '|acquire|release|write|text|next';

    /** The functions with such a name that only compute their result */
    private const WITHOUT_SIDE_EFFECTS = [
        'imap_rfc822_write_address',
        'intlcal_is_set',
        // it only prepares the connection, the first operation opens it
        'ldap_connect',
        // they return another object, the one they are given stays as it is
        'ldap_next_entry',
        'ldap_next_reference',
        'mb_ereg_replace',
        'mb_ereg_replace_callback',
        'mb_eregi_replace',
        // they read what the connection or the result already holds
        'mysqli_character_set_name',
        'mysqli_connect_errno',
        'mysqli_connect_error',
        'mysqli_fetch_field_direct',
        'mysqli_fetch_fields',
        'mysqli_fetch_lengths',
        'mysqli_insert_id',
        'mysqli_stmt_insert_id',
        'numfmt_get_text_attribute',
        // not in PHP since 5.3
        'mysqli_embedded_server_start',
        'mysqli_master_query',
        'mysqli_rpl_query_type',
        'mysqli_slave_query',
        // pecl/session_pgsql
        'session_pgsql_add_error',
        'session_pgsql_reset',
        'session_pgsql_set_field',
        // not in PHP since 5.4
        'session_register',
    ];

    public function testFunctionsNamedAfterASideEffectAreListed(): void
    {
        /** @var array<string, array<int|string, string>> $call_map */
        $call_map = require dirname(__DIR__) . '/dictionaries/CallMap_86.php';
        $missing = [];

        foreach ($call_map as $function_id => $signature) {
            if (preg_match('/^(?:' . self::PREFIXES . ')_(?:\w+_)?(?:' . self::VERBS . ')(?:_\w+)?$/', $function_id)
                // what returns void is impure without being listed
                && ($signature[0] ?? $signature[-1] ?? $signature[-2]) !== 'void'
                && !in_array($function_id, self::WITHOUT_SIDE_EFFECTS, true)
                && ImpureFunctionsList::getCapabilities($function_id) === Capabilities::NONE
            ) {
                $missing[] = $function_id;
            }
        }

        $this->assertSame([], $missing);
    }
}
