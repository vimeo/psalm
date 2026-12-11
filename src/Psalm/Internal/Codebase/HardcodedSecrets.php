<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function count;
use function mb_strimwidth;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function str_starts_with;
use function strtolower;

/**
 * The values written in the code (TaintKind::HARDCODED_SECRET): a string literal, or a constant holding one, is a
 * source, and the key, IV and nonce parameters of the cryptographic builtins are sinks (see
 * dictionaries/InternalTaintSinkMap.php). A value is written in the code only if all of it is: what a concatenation,
 * an interpolation or a call joins it with must be a literal too, or the result isn't (see removedFromJoined()).
 *
 * A string starting with `file://` is the path of the file openssl reads a key from, not a key: it isn't a source, and
 * what follows it isn't written in the code (see removedAfter()).
 *
 * A literal of at least MIN_PART_LETTERS letters or digits is also a part of a secret (HARDCODED_SECRET_PART), which
 * joining it with other values keeps: the key of a MAC computed with a plain hash (`md5(SECRET . $data)`). It is
 * reported where the hash is compared with user input (see TaintFlowGraph::findKeyOfMac()). The name of a field put
 * right before its value (`:shp_contract=` in `"{$sum}:shp_contract={$contract}"`) isn't one (see FIELD_LABEL), and
 * neither is the data of a MAC whose key isn't (see MAC_DATA_PARAMS).
 *
 * The literals are many, the sinks few: their flows are resolved on their own (see
 * TaintFlowGraph::connectSinksAndSources()).
 *
 * @internal
 */
final class HardcodedSecrets
{
    /** The taints of the values written in the code */
    public const TAINTS = TaintKind::HARDCODED_SECRET | TaintKind::HARDCODED_SECRET_PART;

    private const FILE_SCHEME = 'file://';

    /** The attribute of a literal followed by a value joined with it (see markFollowedLiteral()) */
    private const FOLLOWED_ATTRIBUTE = 'followedByJoinedValue';

    /**
     * The letters and digits a literal needs to be a part of a secret: fewer are a separator, a delimiter or a short
     * prefix (`|`, `, `, `id`, `v2`) joined into most of what is hashed, while a key, even a poor one, has more (zoon's
     * photo proxy path signed its paths with `md5('asd' . $path)`). The specifiers of a format (`%s`, `%05.2f`) are
     * not counted.
     */
    private const MIN_PART_LETTERS = 3;

    private const FORMAT_SPECIFIER = '%(?:\d+\$)?[-+ 0\'#]*(?:\*|\d+)?(?:\.(?:\*|\d+))?[bcdeEfFgGhHosuxX%]';

    /**
     * The name of a field and its `=`, labelling the value put right after it in the data hashed: where nothing but the
     * start of the literal or a character base64 doesn't use is before it (see BASE64_KEY_END)
     */
    private const FIELD_LABEL = '(?<![A-Za-z0-9+\/])[\p{L}_][\p{L}\p{N}_.\-\[\]]*=';

    /**
     * What the end of a key encoded in base64 (padded with one `=`) can look like rather than a field's label: at least
     * 11 letters and digits, with an upper case letter or a digit, padded to a multiple of 4
     */
    private const BASE64_KEY_END = '/\A(?=.*[A-Z0-9])(?:[A-Za-z0-9]{4})*[A-Za-z0-9]{11}=\z/';

    /**
     * The keyed hashes => the offset of the parameter taking the data: the parts of secrets in the data don't key the
     * MAC, so what it returns holds none of them (`hash_hmac('sha256', 'payment', $key)`)
     */
    private const MAC_DATA_PARAMS = [
        'hash_hmac' => 1,
    ];

    /**
     * $type, the type of $stmt, a string literal or the fetch of a constant, with a source if it is a string written in
     * the code
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function addSource(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Union $type,
        string $label,
        bool $is_followed = false,
    ): Union {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        // a literal longer than max_string_length, such as a PEM key, has no literal type, but is written in the code
        $value = $stmt instanceof PhpParser\Node\Scalar\String_ ? $stmt->value : self::getLiteralValue($type);

        if ($graph === null
            || $value === null
            || $value === ''
            || str_starts_with($value, self::FILE_SCHEME)
        ) {
            return $type;
        }

        $taints = TaintKind::HARDCODED_SECRET
            | (self::isPart($value, $is_followed) ? TaintKind::HARDCODED_SECRET_PART : 0);

        $source = DataFlowNode::getForTaint(
            $label,
            new CodeLocation($statements_analyzer->getSource(), $stmt),
            $taints,
        );

        // the source of a constant declared as one is at the same place, under the same id: it takes both taints
        $declared_source = $type->parent_nodes[$source->id] ?? null;
        if ($declared_source !== null) {
            $source = $source->setTaints($declared_source->taints | $taints);
        } else {
            $statements_analyzer->variable_use_graph?->addTaintOnlySource($source);
        }

        $graph->addSource($source);

        return $type->addParentNodes([$source->id => $source]);
    }

    /**
     * The sources of the literal parts of an interpolated string that are parts of secrets (`"{$path}:secret"`): the
     * string isn't written in the code, so only HARDCODED_SECRET_PART
     *
     * @return array<string, DataFlowNode>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function addPartSources(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Scalar\InterpolatedString $stmt,
        bool $is_followed,
    ): array {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        $sources = [];

        $last_offset = count($stmt->parts) - 1;

        foreach ($graph === null ? [] : $stmt->parts as $offset => $part) {
            if (!$part instanceof PhpParser\Node\InterpolatedStringPart
                || !self::isPart(
                    $part->value,
                    // the parts in between are followed by the values interpolated
                    $offset < $last_offset || $is_followed,
                )
            ) {
                continue;
            }

            $source = DataFlowNode::getForTaint(
                self::getLiteralLabel($part->value),
                new CodeLocation($statements_analyzer->getSource(), $part),
                TaintKind::HARDCODED_SECRET_PART,
            );

            $statements_analyzer->variable_use_graph?->addTaintOnlySource($source);
            $graph?->addSource($source);

            $sources[$source->id] = $source;
        }

        return $sources;
    }

    /**
     * Marks the literal a concatenation puts its right operand right after, the last of its left operand $left, as
     * followed by a value joined with it (see FIELD_LABEL)
     */
    public static function markFollowedLiteral(PhpParser\Node\Expr $left): void
    {
        while ($left instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $left = $left->right;
        }

        if ($left instanceof PhpParser\Node\Scalar\String_
            || $left instanceof PhpParser\Node\Scalar\InterpolatedString
        ) {
            $left->setAttribute(self::FOLLOWED_ATTRIBUTE, true);
        }
    }

    /**
     * Whether a literal is followed by a value joined with it (see markFollowedLiteral())
     */
    public static function isFollowedLiteral(PhpParser\Node\Expr $stmt): bool
    {
        return $stmt->getAttribute(self::FOLLOWED_ATTRIBUTE) === true;
    }

    /**
     * $removed_taints, the taints to remove from the flows of the arguments of a call to $function_id by the offsets of
     * their parameters, with those of the data of a MAC (see MAC_DATA_PARAMS)
     *
     * @param array<int, int> $removed_taints
     * @return array<int, int>
     * @psalm-pure
     */
    public static function withRemovedFromMacData(string $function_id, array $removed_taints): array
    {
        $data_offset = self::MAC_DATA_PARAMS[strtolower($function_id)] ?? null;

        if ($data_offset !== null) {
            $removed_taints[$data_offset] = ($removed_taints[$data_offset] ?? 0) | TaintKind::HARDCODED_SECRET_PART;
        }

        return $removed_taints;
    }

    /**
     * Whether a literal has the letters or digits of a part of a secret (see MIN_PART_LETTERS), without the specifiers
     * of a format and the labels of the values put at them, or after the literal if $is_followed (see FIELD_LABEL)
     *
     * @psalm-pure
     */
    private static function isPart(string $value, bool $is_followed): bool
    {
        $value = (string) preg_replace_callback(
            '/' . self::FIELD_LABEL . '(?=' . self::FORMAT_SPECIFIER . ($is_followed ? '|\z' : '') . ')/u',
            static function (array $matches): string {
                $label = $matches[0] ?? '';

                return preg_match(self::BASE64_KEY_END, $label) === 1 ? $label : '';
            },
            $value,
        );

        $value = (string) preg_replace('/' . self::FORMAT_SPECIFIER . '/', '', $value);

        return preg_match_all('/[\p{L}\p{N}]/u', $value) >= self::MIN_PART_LETTERS;
    }

    /**
     * The label of the source of a string literal
     *
     * @psalm-pure
     */
    public static function getLiteralLabel(string $value): string
    {
        return "'" . mb_strimwidth($value, 0, 32, '...') . "'";
    }

    /**
     * The taints to remove from the flow of one of the values joined into one: a value written in the code joined with
     * one that may not be isn't written in the code
     *
     * @param list<?Union> $other_types the types of the other values joined
     * @psalm-pure
     */
    public static function removedFromJoined(array $other_types): int
    {
        foreach ($other_types as $other_type) {
            if ($other_type === null || !$other_type->allLiterals() || $other_type->isFromTypeVariable()) {
                return TaintKind::HARDCODED_SECRET;
            }
        }

        return 0;
    }

    /**
     * The taints to remove from the flows of the arguments at the keys of $arg_types, which a call joins into one
     * value, with the values of the arrays among them (see removedFromJoined())
     *
     * @param array<int, ?Union> $arg_types
     * @return array<int, int>
     * @psalm-pure
     */
    public static function removedFromJoinedArgs(array $arg_types): array
    {
        $removed = [];

        foreach ($arg_types as $offset => $arg_type) {
            $other_types = [];

            foreach ($arg_types as $other_offset => $other_type) {
                if ($other_offset !== $offset) {
                    $other_types[] = $other_type;
                }
            }

            $removed[$offset] = ($other_types === [] ? 0 : self::removedFromJoined($other_types))
                | self::removedFromJoinedValues($arg_type);
        }

        return $removed;
    }

    /**
     * The taints to remove from the flow of an argument whose values a call may join (`implode()`, `vsprintf()`): an
     * array holding a value that may not be written in the code
     *
     * @psalm-pure
     */
    private static function removedFromJoinedValues(?Union $type): int
    {
        if ($type === null) {
            return 0;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TKeyedArray) {
                foreach ($atomic->properties as $property_type) {
                    if (!$property_type->allLiterals() || $property_type->isFromTypeVariable()) {
                        return TaintKind::HARDCODED_SECRET;
                    }
                }

                if ($atomic->fallback_params !== null) {
                    return TaintKind::HARDCODED_SECRET;
                }
            } elseif ($atomic instanceof TArray) {
                return TaintKind::HARDCODED_SECRET;
            }
        }

        return 0;
    }

    /**
     * The taints to remove from the flow of a value put after one of $prefixes, the literal strings what is before it
     * can start with (see ConcatAnalyzer::getLiteralPrefixes()): after `file://`, it is a part of the path of a file,
     * not of a key
     *
     * @param list<string> $prefixes
     * @psalm-pure
     */
    public static function removedAfter(array $prefixes): int
    {
        if ($prefixes === []) {
            return 0;
        }

        foreach ($prefixes as $prefix) {
            if (!str_starts_with($prefix, self::FILE_SCHEME)) {
                return 0;
            }
        }

        return self::TAINTS;
    }

    /**
     * @psalm-pure
     */
    private static function getLiteralValue(Union $type): ?string
    {
        if (!$type->isSingleAtomic() || $type->isFromTypeVariable()) {
            return null;
        }

        $atomic = $type->getSingleAtomic();

        // a class name is written in the code, but isn't a secret anyone would use
        return $atomic instanceof TLiteralString && !$atomic instanceof TLiteralClassString
            ? $atomic->value
            : null;
    }
}
