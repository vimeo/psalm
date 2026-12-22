<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\IntMask;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Union;

use function array_any;
use function array_values;
use function in_array;
use function preg_match;
use function str_contains;
use function str_split;
use function strpbrk;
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
     * The builtins decoding the string they are given, whatever the stub declaring them says of the path it takes
     */
    private const DECODERS = [
        'base64_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'bzdecompress' => DataFlowGraph::DECODING_PATH_TYPE,
        'convert_uudecode' => DataFlowGraph::DECODING_PATH_TYPE,
        'curl_unescape' => DataFlowGraph::DECODING_PATH_TYPE,
        'gzdecode' => DataFlowGraph::DECODING_PATH_TYPE,
        'gzinflate' => DataFlowGraph::DECODING_PATH_TYPE,
        'gzuncompress' => DataFlowGraph::DECODING_PATH_TYPE,
        'hex2bin' => DataFlowGraph::HEX_DECODING_PATH_TYPE,
        'html_entity_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'htmlspecialchars_decode' => DataFlowGraph::HTML_DECODING_PATH_TYPE,
        'iconv' => DataFlowGraph::DECODING_PATH_TYPE,
        'iconv_mime_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'iconv_mime_decode_headers' => DataFlowGraph::DECODING_PATH_TYPE,
        'idn_to_ascii' => DataFlowGraph::DECODING_PATH_TYPE,
        'idn_to_utf8' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_base64' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_mime_header_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_mutf7_to_utf8' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_qprint' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_rfc822_parse_adrlist' => DataFlowGraph::UNSLASHING_PATH_TYPE,
        'imap_utf7_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'imap_utf8' => DataFlowGraph::DECODING_PATH_TYPE,
        'inflate_add' => DataFlowGraph::DECODING_PATH_TYPE,
        'json_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'mailparse_rfc822_parse_addresses' => DataFlowGraph::UNSLASHING_PATH_TYPE,
        'mb_convert_encoding' => DataFlowGraph::DECODING_PATH_TYPE,
        'mb_convert_kana' => DataFlowGraph::DECODING_PATH_TYPE,
        'mb_decode_mimeheader' => DataFlowGraph::DECODING_PATH_TYPE,
        'mb_decode_numericentity' => DataFlowGraph::DECODING_PATH_TYPE,
        'mb_parse_str' => DataFlowGraph::DECODING_PATH_TYPE,
        'normalizer::normalize' => DataFlowGraph::DECODING_PATH_TYPE,
        'normalizer_normalize' => DataFlowGraph::DECODING_PATH_TYPE,
        'openssl_open' => DataFlowGraph::DECODING_PATH_TYPE,
        'openssl_private_decrypt' => DataFlowGraph::DECODING_PATH_TYPE,
        'openssl_public_decrypt' => DataFlowGraph::DECODING_PATH_TYPE,
        'pack' => DataFlowGraph::HEX_DECODING_PATH_TYPE,
        'parse_ini_string' => DataFlowGraph::DECODING_PATH_TYPE,
        'parse_str' => DataFlowGraph::DECODING_PATH_TYPE,
        'pg_unescape_bytea' => DataFlowGraph::DECODING_PATH_TYPE,
        'quoted_printable_decode' => DataFlowGraph::DECODING_PATH_TYPE,
        'rawurldecode' => DataFlowGraph::DECODING_PATH_TYPE,
        'sapi_windows_cp_conv' => DataFlowGraph::DECODING_PATH_TYPE,
        'simplexml_load_string' => DataFlowGraph::DECODING_PATH_TYPE,
        'sodium_base642bin' => DataFlowGraph::DECODING_PATH_TYPE,
        'sodium_hex2bin' => DataFlowGraph::HEX_DECODING_PATH_TYPE,
        'stripcslashes' => DataFlowGraph::DECODING_PATH_TYPE,
        'stripslashes' => DataFlowGraph::UNSLASHING_PATH_TYPE,
        'transliterator::transliterate' => DataFlowGraph::DECODING_PATH_TYPE,
        'transliterator_transliterate' => DataFlowGraph::DECODING_PATH_TYPE,
        'uconverter::convert' => DataFlowGraph::DECODING_PATH_TYPE,
        'uconverter::transcode' => DataFlowGraph::DECODING_PATH_TYPE,
        'urldecode' => DataFlowGraph::DECODING_PATH_TYPE,
        'xml_parse_into_struct' => DataFlowGraph::DECODING_PATH_TYPE,
        'yaml_parse' => DataFlowGraph::DECODING_PATH_TYPE,
        'zlib_decode' => DataFlowGraph::DECODING_PATH_TYPE,
    ];

    /**
     * The encoders each decoder undoes. They also encode the character their encodings start with (`&`, `%`, ...), so
     * the decoder finds no other encoded character in what they return.
     */
    private const ENCODERS = [
        'base64_decode' => ['base64_encode'],
        'html_entity_decode' => ['htmlentities', 'htmlspecialchars'],
        'htmlspecialchars_decode' => ['htmlentities', 'htmlspecialchars'],
        'rawurldecode' => ['rawurlencode', 'urlencode'],
        'stripslashes' => ['addslashes'],
        'urldecode' => ['rawurlencode', 'urlencode'],
    ];

    /** The builtins whose text holds nothing of the string they are given until it is decoded */
    private const HARMLESS_ENCODERS = ['bin2hex' => true, 'sodium_bin2hex' => true];

    /** The parameters deciding what a call of these decoders decodes, as the newest PHP version names them */
    private const PARAMS = [
        'html_entity_decode' => ['flags'],
        'htmlspecialchars_decode' => ['flags'],
        'iconv' => ['from_encoding', 'to_encoding'],
        'mb_convert_encoding' => ['from_encoding', 'to_encoding'],
        'mb_ereg_replace' => ['pattern', 'replacement'],
        'mb_eregi_replace' => ['pattern', 'replacement'],
        'pack' => ['format'],
        'preg_filter' => ['pattern', 'replacement'],
        'preg_replace' => ['pattern', 'replacement'],
        'str_ireplace' => ['search', 'replace'],
        'str_replace' => ['search', 'replace'],
    ];

    /** The special characters, as escapes and encodings write them */
    private const ENCODED_CHARACTERS = [
        '<' => '~&lt;|&#0*60;|&#x0*3c;|%3c|x3c|u003c~i',
        '>' => '~&gt;|&#0*62;|&#x0*3e;|%3e|x3e|u003e~i',
        '"' => '~&quot;|&#0*34;|&#x0*22;|%22|x22|u0022|\\\\"|""~i',
        "'" => "~&apos;|&#0*39;|&#x0*27;|%27|x27|u0027|\\\\'|''~i",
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
     * The call of an encoder a call undoes, with the id of the encoder: `htmlspecialchars($s)` for
     * `htmlspecialchars_decode(htmlspecialchars($s))`, which gives `$s` back
     *
     * @param array<int, Arg> $args
     * @return array{non-empty-lowercase-string, FuncCall}|null
     */
    public static function getUndoneEncoding(
        StatementsAnalyzer $statements_analyzer,
        string $function_id,
        array $args,
    ): ?array {
        $function_id = strtolower($function_id);
        $encoding = isset(self::ENCODERS[$function_id])
            ? ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'string')?->value
            : null;

        if (!$encoding instanceof FuncCall || !$encoding->name instanceof Name || $encoding->isFirstClassCallable()) {
            return null;
        }

        $encoder_id = strtolower($encoding->name->getLast());
        $encoder_args = $encoding->getArgs();

        if (!in_array($encoder_id, self::ENCODERS[$function_id], true)
            || !FunctionCallAnalyzer::callsGlobalFunction($statements_analyzer, $encoding->name, $encoder_id)
            || array_any($encoder_args, static fn(Arg $arg): bool => $arg->unpack)
        ) {
            return null;
        }

        // without double_encode, htmlspecialchars() leaves the `&lt;` of the string as it is
        $double_encode = ArgumentsAnalyzer::getArgByPositionOrName($encoder_args, 3, 'double_encode')?->value;

        if ($double_encode !== null
            && (!$double_encode instanceof ConstFetch || strtolower($double_encode->name->toString()) !== 'true')
        ) {
            return null;
        }

        return [$encoder_id, $encoding];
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
        $function_id = strtolower($function_id);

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

        if ($function_id === 'str_replace' || $function_id === 'str_ireplace') {
            return self::getReplacementPathType($types['search'] ?? null, $types['replace'] ?? null);
        }

        if (isset(self::PARAMS[$function_id]) && isset($types['pattern'])) {
            return self::getReplacementPathType($types['pattern'], $types['replacement'] ?? null, true);
        }

        if ($function_id === 'pack') {
            $patterns = ['format' => '~^(?:[aAZxX@](?:\*|\d*))*$~D'];
        } elseif ($function_id === 'iconv' || $function_id === 'mb_convert_encoding') {
            $patterns = [
                'from_encoding' => '~^(?:' . self::ASCII_SUPERSET . ')$~iD',
                'to_encoding' => '~^(?:' . self::ASCII_SUPERSET . ')(?://ignore)?$~iD',
            ];
        } else {
            return null;
        }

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

    /**
     * The type of the path of the string a call replaces texts in: it decodes what is replaced by the special character
     * it encodes (`str_replace('&lt;', '<', $html)`), and any text without one replaced by a special character alone
     *
     * @psalm-pure
     */
    private static function getReplacementPathType(?Union $search, ?Union $replace, bool $is_regex = false): ?string
    {
        $path_type = null;

        foreach (self::getReplacements($search, $replace) as [$searched, $replacement]) {
            $path_type = self::combine($path_type, self::getDecodedPathType($searched, $replacement, $is_regex));
        }

        return $path_type;
    }

    /**
     * The type of the path of a string in which a text, or what a regex matches, is replaced by another, if that gives
     * a special character that wasn't there
     *
     * @psalm-pure
     */
    private static function getDecodedPathType(string $searched, string $replacement, bool $is_regex = false): ?string
    {
        // a regex may match anything but if it is only special characters, or a class of them
        $matches_special_character = $is_regex
            ? preg_match('~^[^\w\s]?\[?[<>"\']+\]?\+?(?:[^\w\s][a-z]*)?$~iD', $searched) === 1
            : strpbrk($searched, '<>"\'') !== false;
        $path_type = null;

        foreach (self::ENCODED_CHARACTERS as $character => $encoded) {
            if (str_contains($replacement, $character)
                && (preg_match($encoded, $searched) === 1
                    || ($replacement === $character && !$matches_special_character))
            ) {
                $path_type = self::combine($path_type, self::getCharacterPathType($character));
            }
        }

        return $path_type;
    }

    /**
     * @psalm-pure
     */
    private static function getCharacterPathType(string $character): string
    {
        return $character === '<' || $character === '>'
            ? DataFlowGraph::HTML_DECODING_PATH_TYPE
            : DataFlowGraph::QUOTE_DECODING_PATH_TYPE;
    }

    /**
     * The type of the path that gives back what both do
     *
     * @psalm-pure
     */
    private static function combine(?string $a, ?string $b): ?string
    {
        return $a === DataFlowGraph::HTML_DECODING_PATH_TYPE || $b === null ? $a : $b;
    }

    /**
     * The literal texts replaced, each with a literal text it is replaced by: those of arrays at the same position
     *
     * @return list<array{string, string}>
     * @psalm-pure
     */
    private static function getReplacements(?Union $search, ?Union $replace): array
    {
        $replacements = [];
        $all_replacement_texts = self::getLiteralTexts($replace);
        $replaces_by_position = $replace !== null && $replace->isArray();

        foreach (self::getLiteralTexts($search) as $position => $searched_texts) {
            $replacement_texts = $all_replacement_texts[$replaces_by_position ? $position : 0] ?? [];

            foreach ($searched_texts as $searched) {
                foreach ($replacement_texts as $replacement) {
                    $replacements[] = [$searched, $replacement];
                }
            }
        }

        return $replacements;
    }

    /**
     * The literal strings of a type, or of each of the elements of an array shape
     *
     * @return array<int<0, max>, list<string>>
     * @psalm-pure
     */
    private static function getLiteralTexts(?Union $type): array
    {
        $texts = [[]];

        foreach ($type?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TLiteralString) {
                $texts[0][] = $atomic->value;
            } elseif ($atomic instanceof TKeyedArray) {
                foreach (array_values($atomic->properties) as $position => $property) {
                    foreach ($property->getLiteralStrings() as $literal) {
                        $texts[$position][] = $literal->value;
                    }

                    $texts[$position] ??= [];
                }
            }
        }

        return $texts;
    }

    /**
     * The type of the path of the string given to strtr(), by the types of its other arguments
     *
     * @psalm-pure
     */
    public static function getTranslationPathType(?Union $from, ?Union $to): ?string
    {
        $path_type = null;

        foreach ($from?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                foreach ($atomic->properties as $searched => $replacement) {
                    foreach ($replacement->getLiteralStrings() as $literal) {
                        $path_type = self::combine(
                            $path_type,
                            self::getDecodedPathType((string) $searched, $literal->value),
                        );
                    }
                }
            } elseif ($atomic instanceof TLiteralString) {
                // each character by the one at its position
                foreach ($to?->getLiteralStrings() ?? [] as $literal) {
                    foreach (str_split($atomic->value) as $position => $character) {
                        $path_type = self::combine(
                            $path_type,
                            self::getDecodedPathType($character, $literal->value[$position] ?? ''),
                        );
                    }
                }
            }
        }

        return $path_type;
    }
}
