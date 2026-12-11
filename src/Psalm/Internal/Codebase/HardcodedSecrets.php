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

use function mb_strimwidth;
use function preg_match_all;
use function preg_replace;
use function str_starts_with;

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
 * reported where the hash is compared with user input (see TaintFlowGraph::connectTimingComparisons()).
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

    /**
     * The letters and digits a literal needs to be a part of a secret: fewer are a separator, a delimiter or a short
     * prefix (`|`, `, `, `id`, `v2`) joined into most of what is hashed, while a key, even a poor one, has more (zoon's
     * photo proxy path signed its paths with `md5('asd' . $path)`). The specifiers of a format (`%s`, `%05.2f`) are
     * not counted.
     */
    private const MIN_PART_LETTERS = 3;

    private const FORMAT_SPECIFIER = '/%(?:\d+\$)?[-+ 0\'#]*(?:\*|\d+)?(?:\.(?:\*|\d+))?[bcdeEfFgGhHosuxX%]/';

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

        $taints = TaintKind::HARDCODED_SECRET | (self::isPart($value) ? TaintKind::HARDCODED_SECRET_PART : 0);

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
    ): array {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();
        $sources = [];

        foreach ($graph === null ? [] : $stmt->parts as $part) {
            if (!$part instanceof PhpParser\Node\InterpolatedStringPart || !self::isPart($part->value)) {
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
     * Whether a literal has the letters or digits of a part of a secret (see MIN_PART_LETTERS)
     *
     * @psalm-pure
     */
    private static function isPart(string $value): bool
    {
        return preg_match_all('/[\p{L}\p{N}]/u', (string) preg_replace(self::FORMAT_SPECIFIER, '', $value))
            >= self::MIN_PART_LETTERS;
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
