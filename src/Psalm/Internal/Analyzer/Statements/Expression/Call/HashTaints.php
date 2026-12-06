<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function in_array;
use function preg_match;
use function strtolower;

use const HASH_HMAC;

/**
 * What the builtin hash functions return must not be compared in a time that depends on it: what a key or a password
 * goes into, whatever it is compared with, and a plain hash with user input, or if it is one of user input (see
 * TaintFlowGraph::addHash()).
 *
 * @internal
 */
final class HashTaints
{
    private const SECRET_FUNCTIONS = [
        'crypt',
        'hash_hkdf',
        'hash_hmac',
        'hash_hmac_file',
        'hash_pbkdf2',
        'openssl_pbkdf2',
        'password_hash',
        'sodium_crypto_auth',
        'sodium_crypto_kdf_derive_from_key',
        'sodium_crypto_onetimeauth',
        'sodium_crypto_pwhash',
        'sodium_crypto_pwhash_str',
        'sodium_crypto_shorthash',
    ];

    /**
     * The functions computing plain hashes => the offset and name of the parameter taking the data, and of the one
     * naming the algorithm
     */
    private const PLAIN_HASH_FUNCTIONS = [
        'hash' => [[1, 'data'], [0, 'algo']],
        'hash_file' => [null, [0, 'algo']],
        'hash_final' => [null, null],
        'md5' => [[0, 'string'], null],
        'md5_file' => [null, null],
        'openssl_digest' => [[0, 'data'], null],
        'sha1' => [[0, 'string'], null],
        'sha1_file' => [null, null],
        'sodium_crypto_generichash' => [[0, 'message'], null],
    ];

    /** The algorithms of hash() that are not cryptographic */
    private const CHECKSUM_ALGORITHMS = '/^(adler|crc|fnv|joaat|murmur|xxh)/i';

    public static function taintCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        Union $type,
    ): Union {
        $function_id = strtolower($function_id);
        $is_secret = in_array($function_id, self::SECRET_FUNCTIONS, true);

        if (!$is_secret && !isset(self::PLAIN_HASH_FUNCTIONS[$function_id]) && $function_id !== 'hash_init') {
            return $type;
        }

        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        if ($graph === null) {
            return $type;
        }

        $args = $stmt->getArgs();
        $is_secret = $is_secret || self::hasKey($statements_analyzer, $function_id, $args);

        if (!$is_secret && $function_id === 'hash_init') {
            return $type;
        }

        [$data_param, $algorithm_param] = self::PLAIN_HASH_FUNCTIONS[$function_id] ?? [null, null];

        if ($algorithm_param !== null && self::isChecksum($statements_analyzer, $args, $algorithm_param)) {
            return $type;
        }

        $location = new CodeLocation($statements_analyzer->getSource(), $stmt);

        $result = DataFlowNode::getForAssignment($function_id . ' result', $location);
        $graph->addNode($result);

        $data_type = $data_param === null || $is_secret
            ? null
            : self::getArgType($statements_analyzer, $args, $data_param);

        $graph->addHash(
            $result,
            $function_id,
            $is_secret,
            $data_type ? DataFlowNode::getForAssignment($function_id . ' data', $location) : null,
            $data_type->parent_nodes ?? [],
        );

        return $type->addParentNodes([$result->id => $result]);
    }

    /**
     * Whether the hash of a function taking an optional key is computed with one
     *
     * @param list<PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    private static function hasKey(StatementsAnalyzer $statements_analyzer, string $function_id, array $args): bool
    {
        if ($function_id === 'sodium_crypto_generichash') {
            $key_type = self::getArgType($statements_analyzer, $args, [1, 'key']);

            return $key_type !== null
                && !($key_type->isSingleStringLiteral() && $key_type->getSingleStringLiteral()->value === '');
        }

        if ($function_id === 'hash_init') {
            $flags_type = self::getArgType($statements_analyzer, $args, [1, 'flags']);

            return $flags_type !== null
                && (!$flags_type->isSingleIntLiteral()
                    || ($flags_type->getSingleIntLiteral()->value & HASH_HMAC) !== 0);
        }

        return false;
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     * @param array{int, string} $param
     * @psalm-capabilities read-props
     */
    private static function isChecksum(StatementsAnalyzer $statements_analyzer, array $args, array $param): bool
    {
        $type = self::getArgType($statements_analyzer, $args, $param);

        if ($type === null) {
            return false;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString || preg_match(self::CHECKSUM_ALGORITHMS, $atomic->value) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     * @param array{int, string} $param its offset and name
     * @psalm-capabilities read-props
     */
    private static function getArgType(StatementsAnalyzer $statements_analyzer, array $args, array $param): ?Union
    {
        foreach ($args as $i => $arg) {
            if ($arg->unpack) {
                return null;
            }

            if ($arg->name !== null ? $arg->name->name === $param[1] : $i === $param[0]) {
                return $statements_analyzer->node_data->getType($arg->value);
            }
        }

        return null;
    }
}
