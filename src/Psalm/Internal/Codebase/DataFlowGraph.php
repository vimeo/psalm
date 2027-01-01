<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\DataFlow\Path;
use Psalm\Type\TaintKind;

use function abs;
use function array_keys;
use function array_map;
use function array_sum;
use function count;
use function ctype_digit;
use function explode;
use function ltrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * @internal
 * @psalm-inheritors CombinedFlowGraph|TaintFlowGraph|VariableUseGraph
 * @psalm-capabilities read-props|write-this-props|write-props|write-refs
 */
abstract class DataFlowGraph
{
    /**
     * The type of the edge from a value to the string a builtin encodes all of it in (json_encode(), serialize(),
     * print_r(), ...): an open array assignment, under no key in particular, that a fetch or conversion of the
     * string takes, as the string holds everything the value holds. The edge from such a string to the value a
     * builtin decodes from it (json_decode(), unserialize(), ...) closes it, so the fetches of the decoded value
     * tell its keys apart again. The decoded value can be an array or an object again: a flow of user input taking
     * such an edge gets back the taints only those can hold (TaintKind::ARRAY_ONLY), which the string's type took
     * away.
     */
    public const SERIALIZATION_PATH_TYPE = 'serialization';
    public const UNSERIALIZATION_PATH_TYPE = 'unserialization';

    /**
     * The same from text whose syntax can hold any character escaped: JSON, YAML, a query string, ...
     */
    public const TEXT_UNSERIALIZATION_PATH_TYPE = 'text-unserialization';

    /**
     * The type of the edge from a string to what a builtin decodes from it (urldecode(), base64_decode(), ...)
     */
    public const DECODING_PATH_TYPE = 'decoding';

    /** The same for what decodes hexadecimal digits, whose text holds nothing of what it encodes (bin2hex()) */
    public const HEX_DECODING_PATH_TYPE = 'hex-decoding';

    /** The same for what only decodes quotes: str_replace('&quot;', '"', ...) */
    public const QUOTE_DECODING_PATH_TYPE = 'quote-decoding';

    /** The same for what only decodes the special characters of HTML: htmlspecialchars_decode() */
    public const HTML_DECODING_PATH_TYPE = 'html-decoding';

    /** The same for what only removes backslashes: stripslashes() */
    public const UNSLASHING_PATH_TYPE = 'unslashing';

    /** The same for the decoders of HTML entities whose flags decode no quotes */
    public const DECODING_WITHOUT_QUOTES_PATH_TYPE = 'decoding-without-quotes';
    public const HTML_DECODING_WITHOUT_QUOTES_PATH_TYPE = 'html-decoding-without-quotes';

    /**
     * What the edges of these types give back to a flow of user input. A string can hold any character encoded, as
     * `%3C`, which the escapes of the string don't see: what is decoded from it has the taints they removed back.
     *
     * A flow of secrets doesn't become user input. Nor does one with no other taint of user input than those any
     * number has (TaintKind::NUMERIC_ONLY): what isn't a number is decoded from no number.
     */
    public const DECODED_TAINTS = [
        self::UNSERIALIZATION_PATH_TYPE => TaintKind::ARRAY_ONLY,
        self::TEXT_UNSERIALIZATION_PATH_TYPE => TaintKind::ALL,
        self::DECODING_PATH_TYPE => TaintKind::ALL ^ TaintKind::ARRAY_ONLY,
        self::HEX_DECODING_PATH_TYPE => TaintKind::ALL ^ TaintKind::ARRAY_ONLY,
        // html_entity_decode() decodes any other character (&#10;)
        self::DECODING_WITHOUT_QUOTES_PATH_TYPE => TaintKind::ALL ^ TaintKind::ARRAY_ONLY ^ TaintKind::INPUT_HAS_QUOTES,
        // < > & " and '
        self::HTML_DECODING_PATH_TYPE => TaintKind::INPUT_HTML
            | TaintKind::INPUT_HTML_ATTRIBUTE
            | TaintKind::INPUT_HAS_QUOTES
            | TaintKind::INPUT_SQL
            | TaintKind::INPUT_SQL_UNQUOTED
            | TaintKind::INPUT_SHELL
            | TaintKind::INPUT_EVAL
            | TaintKind::INPUT_XPATH
            | TaintKind::INPUT_XPATH_LITERAL,
        self::HTML_DECODING_WITHOUT_QUOTES_PATH_TYPE => TaintKind::INPUT_HTML
            | TaintKind::INPUT_HTML_ATTRIBUTE
            | TaintKind::INPUT_XPATH,
        // " and ', but for has_quotes and html_attribute: text with typographic quotes is seldom put in an attribute
        self::QUOTE_DECODING_PATH_TYPE => TaintKind::INPUT_SQL
            | TaintKind::INPUT_SQL_UNQUOTED
            | TaintKind::INPUT_SHELL
            | TaintKind::INPUT_EVAL
            | TaintKind::INPUT_XPATH_LITERAL,
        // it undoes the escapes adding backslashes before quotes
        self::UNSLASHING_PATH_TYPE => TaintKind::INPUT_SQL
            | TaintKind::INPUT_SQL_UNQUOTED
            | TaintKind::INPUT_SHELL
            | TaintKind::INPUT_EVAL,
    ];

    /**
     * The key of an array value assigned under any integer key (see keysMayBeEqual()), as the columns of a row
     * whose positions aren't known
     */
    public const INTEGER_KEY = '#';

    private const INT_KEY_FROM_PREFIX = '#>=';

    /**
     * The start of the type of an edge replacing the value under a literal key of an array, followed by that key: it
     * leaves out what was assigned under it
     */
    public const OVERWRITE_PREFIX = 'arrayvalue-overwrite-';

    /**
     * The key of an array value assigned under any key but the integers < $min (see keysMayBeEqual())
     *
     * @psalm-pure
     */
    public static function getIntKeyFrom(int $min): string
    {
        return self::INT_KEY_FROM_PREFIX . $min;
    }

    /** @var array<string, array<string, Path>> */
    protected array $forward_edges = [];

    /**
     * The paths of the edges, by their fields: a path is immutable, so the edges with the same fields share one. The
     * graph of a large code base has hundreds of thousands of edges, with a few thousand distinct paths.
     *
     * @var array<string, Path>
     */
    private array $paths = [];

    /** @var array<string, array<int, Path>> the paths without taints, by type and length: most edges have one of them */
    private array $plain_paths = [];

    /** The taints the paths made (see getPath()) add, with those of the graphs merged into this one (see addPathsOf()) */
    private int $added_taints = 0;

    /**
     * The sets of taints the paths made that add none remove, as $added_taints
     *
     * @var array<int, true>
     */
    private array $removals = [];

    abstract public function addNode(DataFlowNode $node): void;

    /**
     * A path removing $removed_taints, and $position_removed_taints by where the value is in a string, which keeps
     * their shadows, and giving back the taints of the shadows in $restored_taints (see TaintShadows)
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addPath(
        DataFlowNode $from,
        DataFlowNode $to,
        string $path_type,
        int $added_taints = 0,
        int $removed_taints = 0,
        int $position_removed_taints = 0,
        int $restored_taints = 0,
    ): void {
        $from_id = $from->id;
        $to_id = $to->id;

        if ($from_id === $to_id) {
            return;
        }

        $length = 0;

        if ($from->code_location
            && $to->code_location
            && $from->code_location->file_path === $to->code_location->file_path
        ) {
            $to_line = $to->code_location->getRawLineNumber();
            $from_line = $from->code_location->getRawLineNumber();
            $length = abs($to_line - $from_line);
        }

        $this->forward_edges[$from_id][$to_id] = $this->getPath(
            $path_type,
            $length,
            $added_taints | TaintShadows::of($added_taints),
            $removed_taints | TaintShadows::of($removed_taints) | $position_removed_taints,
            $restored_taints,
        );
    }

    /**
     * The path of this graph with these fields
     *
     * @psalm-external-mutation-free
     */
    protected function getPath(
        string $type,
        int $length,
        int $added_taints = 0,
        int $removed_taints = 0,
        int $restored_taints = 0,
    ): Path {
        if (($added_taints | $removed_taints | $restored_taints) === 0) {
            $this->removals[0] = true;

            return $this->plain_paths[$type][$length] ??= new Path($type, $length);
        }

        $key = "$type\0$length\0$added_taints\0$removed_taints\0$restored_taints";

        $path = $this->paths[$key] ?? null;

        if ($path === null) {
            $path = $this->paths[$key] = new Path($type, $length, $added_taints, $removed_taints, $restored_taints);
            $this->added_taints |= $added_taints;

            if ($added_taints === 0) {
                $this->removals[$removed_taints] = true;
            }
        }

        return $path;
    }

    /**
     * The taints a path of this graph may add: none adds others, since an edge has a path made by getPath()
     *
     * @psalm-mutation-free
     */
    protected function getAddedTaints(): int
    {
        return $this->added_taints;
    }

    /**
     * The sets of taints a path of this graph adding none may remove, as getAddedTaints()
     *
     * @return array<int, true>
     * @psalm-mutation-free
     */
    protected function getRemovals(): array
    {
        return $this->removals;
    }

    /**
     * Adds the taints the paths of the graph $other add and remove (see getAddedTaints()), as its edges are merged
     * into this one
     *
     * @psalm-external-mutation-free
     */
    protected function addPathsOf(self $other): void
    {
        $this->added_taints |= $other->added_taints;
        $this->removals += $other->removals;
    }

    /**
     * @param array<string> $previous_path_types
     * @psalm-pure
     */
    protected static function shouldIgnoreFetch(
        string $path_type,
        string $expression_type,
        array $previous_path_types,
    ): bool {
        // arraykey-fetch requires a matching arraykey-assignment at the same level
        // otherwise the tainting is not valid
        if (str_starts_with($path_type, $expression_type . '-fetch-')
            || ($path_type === 'arraykey-fetch' && $expression_type === 'arrayvalue')
        ) {
            $el = strlen($expression_type);
            $fetch_nesting = 0;

            for ($x = count($previous_path_types)-1; $x >= 0; $x--) {
                $previous_path_type = $previous_path_types[$x];
                if ($previous_path_type === self::SERIALIZATION_PATH_TYPE && $expression_type !== 'property') {
                    if ($fetch_nesting === 0) {
                        // a fetch from a string holding all of the value
                        return false;
                    }

                    $fetch_nesting--;

                    continue;
                }

                if ($previous_path_type === $expression_type . '-assignment') {
                    if ($fetch_nesting === 0) {
                        // a value assigned under any key: the keys of the array don't hold it
                        return $path_type === 'arraykey-fetch';
                    }

                    $fetch_nesting--;
                }

                if (str_starts_with($previous_path_type, $expression_type . '-fetch')) {
                    $fetch_nesting++;
                }

                if (str_starts_with($previous_path_type, $expression_type . '-assignment-')) {
                    if ($fetch_nesting > 0) {
                        $fetch_nesting--;
                        continue;
                    }

                    return !self::keysMayBeEqual(substr($previous_path_type, $el + 12), substr($path_type, $el + 7));
                }
            }
        }

        return false;
    }

    /**
     * Whether the array key or property assigned by an edge of type $expression_type . '-assignment-' .
     * $assigned_key and the one fetched by an edge of type $expression_type . '-fetch-' . $fetched_key can be
     * the same.
     *
     * An array key known exactly is quoted ('k'), one whose start only is known is quoted and followed by a star
     * ('k'*: any key starting with k), and one known but for its case is lowercase, quoted and followed by a tilde
     * ('k'~: k, K, ...). INTEGER_KEY is any integer key. A property name is bare. An array key fetch fetches the
     * key ''.
     *
     * @psalm-pure
     */
    public static function keysMayBeEqual(string $assigned_key, string $fetched_key): bool
    {
        $assigned_caseless = self::getCaselessKey($assigned_key);
        $fetched_caseless = self::getCaselessKey($fetched_key);

        if ($assigned_caseless !== null || $fetched_caseless !== null) {
            return self::keysMayBeEqual(
                $assigned_caseless ?? strtolower($assigned_key),
                $fetched_caseless ?? strtolower($fetched_key),
            );
        }

        if (str_starts_with($assigned_key, self::INT_KEY_FROM_PREFIX)) {
            $value = self::getKeyValue($fetched_key);

            return $fetched_key !== ''
                && ((string) (int) $value !== $value
                    || (int) $value >= (int) substr($assigned_key, strlen(self::INT_KEY_FROM_PREFIX)));
        }

        if ($assigned_key === self::INTEGER_KEY || $fetched_key === self::INTEGER_KEY) {
            $other = $assigned_key === self::INTEGER_KEY ? $fetched_key : $assigned_key;
            $prefix = self::getKeyPrefix($other);
            $digits = ltrim($prefix ?? self::getKeyValue($other), '-');

            return $other === self::INTEGER_KEY || ($prefix !== null && $digits === '') || ctype_digit($digits);
        }

        $assigned_prefix = self::getKeyPrefix($assigned_key);
        $fetched_prefix = self::getKeyPrefix($fetched_key);

        if ($assigned_prefix === null && $fetched_prefix === null) {
            return $assigned_key === $fetched_key;
        }

        if ($assigned_prefix === null) {
            return str_starts_with(self::getKeyValue($assigned_key), $fetched_prefix);
        }

        if ($fetched_prefix === null) {
            return str_starts_with(self::getKeyValue($fetched_key), $assigned_prefix);
        }

        return str_starts_with($assigned_prefix, $fetched_prefix) || str_starts_with($fetched_prefix, $assigned_prefix);
    }

    /**
     * The keys one of which a fetch of the key $fetched_key is of: one of a few literals has them quoted and separated
     * by '|' (see ArrayFetchAnalyzer::getFetchedKeys())
     *
     * @return non-empty-list<string>
     * @psalm-pure
     */
    public static function getFetchedKeys(string $fetched_key): array
    {
        if (!str_starts_with($fetched_key, "'") || !str_contains($fetched_key, "'|'")) {
            return [$fetched_key];
        }

        // without the first and the last quotes, as '|' is also the key |
        return array_map(
            static fn(string $key): string => "'" . $key . "'",
            explode("'|'", substr($fetched_key, 1, -1)),
        );
    }

    /**
     * Whether a fetch of the key $fetched_key (see getFetchedKeys()) may take what was assigned under $assigned_key
     * (see keysMayBeEqual())
     *
     * @psalm-pure
     */
    public static function fetchMayTake(string $assigned_key, string $fetched_key): bool
    {
        foreach (self::getFetchedKeys($fetched_key) as $key) {
            if (self::keysMayBeEqual($assigned_key, $key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the key of a path type is equal to that key only (see keysMayBeEqual())
     *
     * @psalm-pure
     */
    public static function isKnownExactly(string $key): bool
    {
        return $key !== self::INTEGER_KEY
            && !str_starts_with($key, self::INT_KEY_FROM_PREFIX)
            && self::getKeyPrefix($key) === null
            && self::getCaselessKey($key) === null;
    }

    /**
     * The key, quoted, of a path type whose key is known but for its case (see keysMayBeEqual())
     *
     * @psalm-pure
     */
    private static function getCaselessKey(string $key): ?string
    {
        return strlen($key) > 2 && str_starts_with($key, "'") && str_ends_with($key, "'~") ? substr($key, 0, -1) : null;
    }

    /**
     * The start of the array key of a path type whose key only that is known (see keysMayBeEqual())
     *
     * @psalm-pure
     */
    private static function getKeyPrefix(string $key): ?string
    {
        return strlen($key) > 3 && str_starts_with($key, "'") && str_ends_with($key, "'*")
            ? substr($key, 1, -2)
            : null;
    }

    /**
     * The array key or property name of a path type whose key is known exactly (see keysMayBeEqual())
     *
     * @psalm-pure
     */
    private static function getKeyValue(string $key): string
    {
        return strlen($key) > 1 && str_starts_with($key, "'") && str_ends_with($key, "'")
            ? substr($key, 1, -1)
            : $key;
    }

    /**
     * @return array{int, int, int, float}
     * @psalm-mutation-free
     */
    public function getEdgeStats(): array
    {
        $lengths = 0;

        $destination_counts = [];
        $origin_counts = [];

        foreach ($this->forward_edges as $from_id => $destinations) {
            foreach ($destinations as $to_id => $path) {
                if ($path->length === 0) {
                    continue;
                }

                $lengths += $path->length;

                $destination_counts[$to_id] ??= 0;

                $destination_counts[$to_id]++;

                $origin_counts[$from_id] = true;
            }
        }

        $count = array_sum($destination_counts);

        if (!$count) {
            return [0, 0, 0, 0.0];
        }

        $mean = $lengths / $count;

        return [$count, count($origin_counts), count($destination_counts), $mean];
    }

    /**
     * @psalm-return list<list<string>>
     * @psalm-mutation-free
     */
    public function summarizeEdges(): array
    {
        $edges = [];

        foreach ($this->forward_edges as $source => $destinations) {
            $edges[] = [$source, ...array_keys($destinations)];
        }

        return $edges;
    }
}
