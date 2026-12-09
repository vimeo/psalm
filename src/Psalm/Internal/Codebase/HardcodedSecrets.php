<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function count;
use function mb_strimwidth;

/**
 * The values written in the code (TaintKind::HARDCODED_SECRET): a string literal, or a constant holding one, is a
 * source, and the key, IV and nonce parameters of the cryptographic builtins are sinks (see
 * dictionaries/InternalTaintSinkMap.php). A value is written in the code only if all of it is: what a concatenation,
 * an interpolation or a call joins it with must be a literal too, or the result isn't (see removedFromJoined()).
 *
 * The literals are many, the sinks few: the resolution only follows these flows towards the sinks (see
 * TaintFlowResolution::computeHardcodedSecretReachable()).
 *
 * @internal
 */
final class HardcodedSecrets
{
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

        if ($graph === null || !self::isLiteralString($type)) {
            return $type;
        }

        $source = DataFlowNode::getForTaint(
            $label,
            new CodeLocation($statements_analyzer->getSource(), $stmt),
            TaintKind::HARDCODED_SECRET,
        );

        // the source of a constant declared as one is at the same place, under the same id: it takes both taints
        $declared_source = $type->parent_nodes[$source->id] ?? null;
        if ($declared_source !== null) {
            $source = $source->setTaints($declared_source->taints | TaintKind::HARDCODED_SECRET);
        }

        $graph->addSource($source);

        return $type->addParentNodes([$source->id => $source]);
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
     * @psalm-mutation-free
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
     * value (see removedFromJoined())
     *
     * @param array<int, ?Union> $arg_types
     * @return array<int, int>
     * @psalm-mutation-free
     */
    public static function removedFromJoinedArgs(array $arg_types): array
    {
        $removed = [];

        if (count($arg_types) < 2) {
            return $removed;
        }

        foreach ($arg_types as $offset => $_) {
            $other_types = [];

            foreach ($arg_types as $other_offset => $other_type) {
                if ($other_offset !== $offset) {
                    $other_types[] = $other_type;
                }
            }

            $removed[$offset] = self::removedFromJoined($other_types);
        }

        return $removed;
    }

    /**
     * @psalm-mutation-free
     */
    private static function isLiteralString(Union $type): bool
    {
        if (!$type->isSingle() || $type->isFromTypeVariable()) {
            return false;
        }

        $atomic = $type->getSingleAtomic();

        // a class name is written in the code, but isn't a secret anyone would use
        return $atomic instanceof TLiteralString
            && !$atomic instanceof TLiteralClassString
            && $atomic->value !== '';
    }
}
