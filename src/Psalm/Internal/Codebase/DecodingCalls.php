<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\IntMask;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function array_any;
use function preg_match;
use function strtolower;

use const ENT_QUOTES;

/**
 * The builtin decoders (see DataFlowGraph::DECODED_TAINTS), and their calls that decode less than any call of theirs
 * may, given the types of their arguments: the flags of html_entity_decode(), the encodings of iconv(), ...
 *
 * @internal
 */
final class DecodingCalls
{
    /**
     * The builtins decoding the string they are given, whatever the stub declaring them says of the path it takes,
     * and those decoding a character from the number they are given (chr())
     */
    private const DECODERS = [
        'base64_decode' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'bzdecompress' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'chr' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'convert_uudecode' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'curl_unescape' => DataFlowGraph::DECODING_PATH_TYPE,
        'gmp_export' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'gzdecode' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'gzinflate' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'gzuncompress' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'hex2bin' => DataFlowGraph::HEX_DECODING_PATH_TYPE,
        'html_entity_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'htmlspecialchars_decode' => DataFlowGraph::HTML_DECODING_PATH_TYPE,
        'iconv' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'iconv_mime_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'iconv_mime_decode_headers' => DataFlowGraph::DECODING_PATH_TYPE,
        'idn_to_ascii' => DataFlowGraph::DECODING_PATH_TYPE,
        'idn_to_utf8' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_base64' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'imap_mime_header_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_mutf7_to_utf8' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_qprint' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_rfc822_parse_adrlist' => DataFlowGraph::UNSLASHING_PATH_TYPE,
        'imap_utf7_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_utf8' => DataFlowGraph::DECODING_PATH_TYPE,
        'inflate_add' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'intlchar::chr' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'json_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'mailparse_rfc822_parse_addresses' => DataFlowGraph::UNSLASHING_PATH_TYPE,
        'mb_chr' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'mb_convert_encoding' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'mb_convert_kana' => DataFlowGraph::DECODING_PATH_TYPE,
        'mb_decode_mimeheader' => DataFlowGraph::DECODING_PATH_TYPE,
        'mb_decode_numericentity' => DataFlowGraph::DECODING_PATH_TYPE,
        'mb_parse_str' => DataFlowGraph::DECODING_PATH_TYPE,
        'normalizer::normalize' => DataFlowGraph::DECODING_PATH_TYPE,
        'normalizer_normalize' => DataFlowGraph::DECODING_PATH_TYPE,
        'openssl_open' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'openssl_private_decrypt' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'openssl_public_decrypt' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'pack' => DataFlowGraph::HEX_DECODING_PATH_TYPE,
        'parse_ini_string' => DataFlowGraph::DECODING_PATH_TYPE,
        'parse_str' => DataFlowGraph::DECODING_PATH_TYPE,
        'pg_unescape_bytea' => DataFlowGraph::DECODING_PATH_TYPE,
        'quoted_printable_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'rawurldecode' => DataFlowGraph::DECODING_PATH_TYPE,
        'sapi_windows_cp_conv' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'simplexml_load_string' => DataFlowGraph::DECODING_PATH_TYPE,
        'sodium_base642bin' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'sodium_hex2bin' => DataFlowGraph::HEX_DECODING_PATH_TYPE,
        'stripcslashes' => DataFlowGraph::DECODING_PATH_TYPE,
        'stripslashes' => DataFlowGraph::UNSLASHING_PATH_TYPE,
        'transliterator::transliterate' => DataFlowGraph::DECODING_PATH_TYPE,
        'transliterator_transliterate' => DataFlowGraph::DECODING_PATH_TYPE,
        'uconverter::convert' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'uconverter::transcode' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
        'urldecode' => DataFlowGraph::DECODING_PATH_TYPE,
        'xml_parse_into_struct' => DataFlowGraph::DECODING_PATH_TYPE,
        'yaml_parse' => DataFlowGraph::DECODING_PATH_TYPE,
        'zlib_decode' => DataFlowGraph::BINARY_DECODING_PATH_TYPE,
    ];

    /** The builtins whose text holds nothing of the string they are given until it is decoded */
    private const HARMLESS_ENCODERS = ['bin2hex' => true, 'sodium_bin2hex' => true];

    /** The parameters deciding what a call of these decoders decodes, as the newest PHP version names them */
    private const PARAMS = [
        'html_entity_decode' => ['flags'],
        'htmlspecialchars_decode' => ['flags'],
        'iconv' => ['from_encoding', 'to_encoding'],
        'mb_convert_encoding' => ['from_encoding', 'to_encoding'],
        'pack' => ['format'],
    ];

    /**
     * The encodings whose bytes below 0x80 are the ASCII characters and nothing else, whatever is before them.
     * Converting a string between them keeps its ASCII characters as they are, unless iconv() transliterates it.
     */
    private const ASCII_SUPERSET = '(?:us-)?ascii|utf-?8|(?:windows-|cp)125\d|iso-?8859-\d+|koi8-[ru]';

    /**
     * Whether $function_id encodes the string it is given as text that can't do any harm
     *
     * @psalm-pure
     */
    public static function isHarmlessEncoder(string $function_id): bool
    {
        return isset(self::HARMLESS_ENCODERS[strtolower($function_id)]);
    }

    /**
     * The type of the path of a string given to $function_id, declared as $path_type
     *
     * @psalm-pure
     */
    public static function getDeclaredPathType(string $function_id, string $path_type): string
    {
        return match (isset(self::DECODERS[strtolower($function_id)]) ? $path_type : null) {
            'arg' => self::DECODERS[strtolower($function_id)],
            DataFlowGraph::UNSERIALIZATION_PATH_TYPE => DataFlowGraph::TEXT_UNSERIALIZATION_PATH_TYPE,
            default => $path_type,
        };
    }

    /**
     * The type of the path of the decoded argument of a call, if not the one of any call of $function_id
     *
     * @param array<int, Arg> $args
     * @param array<int, FunctionLikeParameter> $params
     */
    public static function getPathType(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
        array $params,
    ): ?string {
        if (!isset(self::PARAMS[$function_id])
            || array_any($args, static fn(Arg $arg): bool => $arg->unpack)
        ) {
            return null;
        }

        $types = [];
        foreach (self::PARAMS[$function_id] as $name) {
            $analysed_name = InternalCallMapHandler::getAnalysedParamName($function_id, $name, $params);
            $arg = $analysed_name === null
                ? null
                : ArgumentsAnalyzer::getArgForParam($args, $params, $analysed_name);

            if ($arg !== null) {
                $types[$name] = $statements_analyzer->node_data->getType($arg->value);
            }
        }

        return self::getPathTypeFromTypes($function_id, $types);
    }

    /**
     * @param array<string, ?Union> $types the types of the arguments given, by parameter
     * @psalm-pure
     */
    public static function getPathTypeFromTypes(string $function_id, array $types): ?string
    {
        if ($function_id === 'html_entity_decode' || $function_id === 'htmlspecialchars_decode') {
            // without flags, both quotes are decoded from PHP 8.1 on, and " before
            $bits = isset($types['flags']) ? IntMask::getPossibleBits($types['flags']) : null;

            if ($bits === null || ($bits & ENT_QUOTES) !== 0) {
                return null;
            }

            return $function_id === 'html_entity_decode'
                ? DataFlowGraph::DECODING_WITHOUT_QUOTES_PATH_TYPE
                : DataFlowGraph::HTML_DECODING_WITHOUT_QUOTES_PATH_TYPE;
        }

        if ($function_id === 'pack') {
            // what only packs strings as they are, or hexadecimal digits
            $formats = isset($types['format']) && $types['format']->allStringLiterals()
                ? $types['format']->getLiteralStrings()
                : [];

            if ($formats === [] || array_any(
                $formats,
                static fn(TLiteralString $format): bool
                    => !preg_match('~^(?:[aAZxX@hH](?:\*|\d*))*$~D', $format->value),
            )) {
                return null;
            }

            return array_any(
                $formats,
                static fn(TLiteralString $format): bool => preg_match('~[hH]~', $format->value) === 1,
            )
                ? DataFlowGraph::BINARY_DECODING_PATH_TYPE
                : 'arg';
        }

        if ($function_id !== 'iconv' && $function_id !== 'mb_convert_encoding') {
            return null;
        }

        $patterns = [
            'from_encoding' => '~^(?:' . self::ASCII_SUPERSET . ')$~iD',
            'to_encoding' => '~^(?:' . self::ASCII_SUPERSET . ')(?://ignore)?$~iD',
        ];

        foreach ($patterns as $name => $pattern) {
            if (!isset($types[$name]) || !$types[$name]->allStringLiterals()) {
                return null;
            }

            foreach ($types[$name]->getLiteralStrings() as $literal) {
                if (!preg_match($pattern, $literal->value)) {
                    return null;
                }
            }
        }

        return 'arg';
    }
}
