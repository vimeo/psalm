<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use AssertionError;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\FalseOperand;
use Psalm\Issue\ImplicitToStringCast;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\InvalidOperand;
use Psalm\Issue\MixedOperand;
use Psalm\Issue\NullOperand;
use Psalm\Issue\PossiblyFalseOperand;
use Psalm\Issue\PossiblyInvalidOperand;
use Psalm\Issue\PossiblyNullOperand;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TDecimalIntString;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLowercaseNumericString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyLowercaseNumericString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_any;
use function array_values;
use function count;
use function in_array;
use function preg_match;
use function reset;
use function rtrim;
use function str_replace;
use function strlen;
use function strpbrk;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class ConcatAnalyzer
{
    private const MAX_LITERALS = 64;

    /**
     * The taints a value can't have once appended to $prefix, if $prefix is the start of a URL fixing its origin: a
     * network scheme or `//`, a host and the `/`, `?` or `#` ending it. What follows such a prefix can only change the
     * path, the query or the fragment of the URL, never the server it is sent to (`ssrf` taint) or redirects the
     * client to (`redirect` taint). With a network scheme it can't make the URL a local file either (`file` taint),
     * unlike with no scheme. After any other scheme, a stream wrapper (`php://filter/resource=`,
     * `compress.zlib://https://`...), it can still be the URL of any server. In the query or the fragment, it can't be
     * a `..` segment of the path either (`url_path` taint).
     *
     * A path from the root (`/` followed by anything but another `/` or a backslash) is resolved against the server of
     * the base URL it is sent with, or is a local file: what follows it can't choose a server either. After a `/` put
     * before that path, its first segment is a host: a value continuing that segment chooses where a client is
     * redirected to again, so it keeps the shadow of that (see TaintShadows), which one after the host of a URL or the
     * first segment doesn't.
     *
     * After a prefix fixing the scheme of a URL to one that doesn't run code (see StringContext::fixesUrlScheme()), a
     * path, a query or `https:`, what follows can't make it a `javascript:` URL either (`url_scheme` taint).
     *
     * Browsers drop the tabs and line breaks in a URL, so the prefix is read without them: `/\n/` is `//`, the start of
     * a host. A file path keeps them: only a prefix with none fixes a network scheme for it.
     *
     * @psalm-pure
     */
    public static function getTaintsRemovedAfterUrlOrigin(string $prefix): int
    {
        $scheme_removed_taints = StringContext::fixesUrlScheme($prefix) ? TaintKind::INPUT_URL_SCHEME : 0;
        $url_prefix = str_replace(["\t", "\n", "\r"], '', $prefix);
        $file_removed_taints = $url_prefix === $prefix ? TaintKind::INPUT_FILE : 0;
        $prefix = $url_prefix;

        if (preg_match('~^/[^/\\\\]~', $prefix) === 1) {
            $removed_taints = strpbrk(substr($prefix, 1), '/?#') === false
                ? TaintKind::INPUT_SSRF | TaintKind::INPUT_REDIRECT
                : TaintKind::INPUT_SSRF | TaintKind::INPUT_REDIRECT | TaintKind::SHADOW_REDIRECT_HOST;
            $after_origin = $prefix;
        } elseif (preg_match('~^(?:(https?|ftps?):)?//[^/?#]+([/?#].*)~is', $prefix, $matches) === 1) {
            $removed_taints = TaintKind::INPUT_SSRF | TaintKind::INPUT_REDIRECT | TaintKind::SHADOW_REDIRECT_HOST;

            if ($matches[1] !== '') {
                $removed_taints |= $file_removed_taints;
            }

            // from the `/`, `?` or `#` ending the host
            $after_origin = $matches[2];
        } else {
            return $scheme_removed_taints;
        }

        return $scheme_removed_taints | (
            strpbrk($after_origin, '?#') === false
                ? $removed_taints
                : $removed_taints | TaintKind::INPUT_URL_PATH
        );
    }

    /**
     * Whether the left operand of the concatenation is a value in a string literal: a literal leaving a string
     * literal open (`"[@id='" . $id`, not `"[@a='x'" . $id`), followed by a value that isn't built here from other
     * parts, which could hold quotes of their own, and doesn't start with one. A string the concatenation is put after
     * is assumed to leave no literal open, and a value a quote of the code is in the middle of isn't told apart.
     */
    public static function isQuotedOperand(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp\Concat $stmt,
    ): bool {
        $left = $stmt->left;

        if (!$left instanceof PhpParser\Node\Expr\BinaryOp\Concat
            || $left->right instanceof PhpParser\Node\Expr\BinaryOp\Concat
            || $left->right instanceof PhpParser\Node\Scalar\InterpolatedString
            || ($left->right instanceof PhpParser\Node\Expr\FuncCall
                && $left->right->name instanceof PhpParser\Node\Name
                && in_array(
                    strtolower($left->right->name->toString()),
                    ['sprintf', 'vsprintf', 'implode', 'join', 'str_replace', 'strtr', 'substr_replace'],
                    true,
                ))
        ) {
            return false;
        }

        $opening_type = $statements_analyzer->node_data->getType($left->left);
        $value_type = $statements_analyzer->node_data->getType($left->right);

        if (!$opening_type
            || !$opening_type->allStringLiterals()
            || $opening_type->isFromTypeVariable()
            || !$value_type
            || $value_type->allStringLiterals()
        ) {
            return false;
        }

        foreach (self::getLiteralValues($opening_type) as $opening) {
            if (self::getOpenLiteralQuote($opening) === null) {
                return false;
            }
        }

        // a value starting with a quote of its own (`$value = "' or @b=" . $id`) ends the literal
        $start = TaintStore::getKnownStart($statements_analyzer, $left->right);

        return $start === null || strpbrk($start, '\'"') === false;
    }

    /**
     * The quote of the string literal the text leaves open, if any
     *
     * @psalm-pure
     */
    private static function getOpenLiteralQuote(string $text): ?string
    {
        $quote = null;
        $length = strlen($text);

        for ($offset = 0; $offset < $length; $offset++) {
            $character = $text[$offset];

            if ($quote === null && ($character === '\'' || $character === '"')) {
                $quote = $character;
            } elseif ($character === $quote) {
                $quote = null;
            }
        }

        return $quote;
    }

    /**
     * The taints a value can't have once appended to any of $prefixes (see getTaintsRemovedAfterUrlOrigin()): only
     * those every one of them removes
     *
     * @param list<string> $prefixes
     * @psalm-pure
     */
    public static function getTaintsRemovedAfterUrlOrigins(array $prefixes): int
    {
        $removed_taints = null;

        foreach ($prefixes as $prefix) {
            $removed_taints = $removed_taints === null
                ? self::getTaintsRemovedAfterUrlOrigin($prefix)
                : $removed_taints & self::getTaintsRemovedAfterUrlOrigin($prefix);
        }

        return $removed_taints ?? 0;
    }

    /**
     * The literal ints a small bounded int range stands for, so it concatenates like them.
     *
     * @psalm-pure
     */
    private static function expandIntRange(Union $type): Union
    {
        $atomics = [];
        $expanded = false;

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TIntRange
                && $atomic->min_bound !== null
                && $atomic->max_bound !== null
                && $atomic->max_bound - $atomic->min_bound < self::MAX_LITERALS
            ) {
                for ($offset = 0; $offset <= $atomic->max_bound - $atomic->min_bound; $offset++) {
                    $atomics[] = new TLiteralInt($atomic->min_bound + $offset);
                }

                $expanded = true;
            } else {
                $atomics[] = $atomic;
            }
        }

        if (!$expanded) {
            return $type;
        }

        /** @var non-empty-list<Atomic> $atomics */
        return new Union($atomics);
    }

    /**
     * Adds the sinks of position $context (see StringContext) for a value with $parent_nodes at $location, a part of
     * the string being built, which can't carry $removed_taints
     *
     * @param array<string, DataFlowNode> $parent_nodes
     */
    public static function addPositionSinks(
        StatementsAnalyzer $statements_analyzer,
        StringContext $context,
        array $parent_nodes,
        int $removed_taints,
        CodeLocation $location,
    ): void {
        $sink_taints = $context->getSinkTaints() & ~$removed_taints;
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($sink_taints === 0 || $graph === null || $parent_nodes === []) {
            return;
        }

        $sink = DataFlowNode::getForTaint(
            (($sink_taints & TaintKind::INPUT_URL_SCHEME) !== 0 ? 'URL' : 'unquoted value')
                . ' of attribute ' . $context->getAttribute(),
            $location,
            $sink_taints,
        );

        $graph->addSink($sink);

        foreach ($parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $sink, 'arg', 0, $removed_taints, 0, $context->getPositionRestoredTaints());
        }
    }

    /**
     * Adds the sinks of position $context for the value of $expr, already analyzed, a part of the string being built
     */
    public static function addPositionSinksForExpression(
        StatementsAnalyzer $statements_analyzer,
        StringContext $context,
        PhpParser\Node\Expr $expr,
    ): void {
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type === null || $context->getSinkTaints() === 0) {
            return;
        }

        self::addPositionSinks(
            $statements_analyzer,
            $context,
            $type->parent_nodes,
            $type->getTaintsToRemove($statements_analyzer->getCodebase()->getInputTaints()),
            new CodeLocation($statements_analyzer, $expr),
        );
    }

    /**
     * The literal strings $expr, already analyzed, can start with as far as they are known: none if it can start with
     * anything
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public static function getLiteralPrefixes(StatementsAnalyzer $statements_analyzer, PhpParser\Node\Expr $expr): array
    {
        $type = $statements_analyzer->node_data->getType($expr);

        if ($type && $type->allStringLiterals()) {
            return $type->isFromTypeVariable() ? [] : self::getLiteralValues($type);
        }

        // the start of a concatenation or of an interpolated string, recorded when it was analyzed
        return $statements_analyzer->node_data->getLiteralPrefixes($expr) ?? [];
    }

    /**
     * The literal strings $left . $right, both already analyzed, can start with (see getLiteralPrefixes())
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    public static function getConcatLiteralPrefixes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
    ): array {
        $left_type = $statements_analyzer->node_data->getType($left);

        if (!$left_type || !$left_type->allStringLiterals() || $left_type->isFromTypeVariable()) {
            return self::getLiteralPrefixes($statements_analyzer, $left);
        }

        $left_values = self::getLiteralValues($left_type);

        // all of the left side is known: what the right side starts with follows it
        return self::concatLiterals($left_values, self::getLiteralPrefixes($statements_analyzer, $right) ?: [''])
            ?? $left_values;
    }

    /**
     * Each of $prefixes followed by each of $suffixes, null if that's too many strings
     *
     * @param list<string> $prefixes
     * @param list<string> $suffixes
     * @return list<string>|null
     * @psalm-pure
     */
    public static function concatLiterals(array $prefixes, array $suffixes): ?array
    {
        if (count($prefixes) * count($suffixes) > self::MAX_LITERALS) {
            Perf\Collector::cap('concat.literal_combinations');

            return null;
        }

        $strings = [];

        foreach ($prefixes as $prefix) {
            foreach ($suffixes as $suffix) {
                $strings[] = $prefix . $suffix;
            }
        }

        return $strings;
    }

    /**
     * @return list<string>
     * @psalm-pure
     */
    public static function getLiteralValues(Union $type): array
    {
        $values = [];

        foreach ($type->getLiteralStrings() as $literal) {
            $values[] = $literal->value;
        }

        return $values;
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        Context $context,
        ?Union &$result_type = null,
    ): void {
        $left_type = $statements_analyzer->node_data->getType($left);
        $right_type = $statements_analyzer->node_data->getType($right);

        if ($left_type && $right_type) {
            $codebase = $statements_analyzer->getCodebase();

            $left_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $left_type);
            $right_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $right_type);
            $result_type = Type::getString();

            if ($left_type->hasMixed() || $right_type->hasMixed()) {
                $result_type = self::analyzeOperandsWithAMixedOne(
                    $statements_analyzer,
                    $left,
                    $right,
                    $left_type,
                    $right_type,
                    $context,
                ) ?? $result_type;

                return;
            }

            $statements_analyzer->countMixed($context, false);

            self::analyzeOperand($statements_analyzer, $left, $left_type, 'Left', $context);
            self::analyzeOperand($statements_analyzer, $right, $right_type, 'Right', $context);

            // If both types are specific literals, combine them into new literals
            $literal_concat = false;

            $left_literals = self::expandIntRange($left_type);
            $right_literals = self::expandIntRange($right_type);

            if ($left_literals->allSpecificLiterals() && $right_literals->allSpecificLiterals()) {
                $left_type_parts = $left_literals->getAtomicTypes();
                $right_type_parts = $right_literals->getAtomicTypes();
                $combinations = count($left_type_parts) * count($right_type_parts);
                if ($combinations >= self::MAX_LITERALS) {
                    Perf\Collector::cap('concat.literal_combinations');
                }

                if ($combinations < self::MAX_LITERALS) {
                    $literal_concat = true;
                    $result_type_parts = [];
                    $config = Config::getInstance();

                    foreach ($left_type_parts as $left_type_part) {
                        foreach ($right_type_parts as $right_type_part) {
                            $literal = LiteralCast::toString($left_type_part->value)
                                . LiteralCast::toString($right_type_part->value);
                            if (strlen($literal) >= $config->max_string_length) {
                                // Literal too long, use non-literal type instead
                                Perf\Collector::cap('literal_string.length');
                                $literal_concat = false;
                                break 2;
                            }

                            $result_type_parts[] = Type::getAtomicStringFromLiteral($literal);
                        }
                    }

                    if ($literal_concat) {
                        if (count($result_type_parts) === 0) {
                            throw new AssertionError("The number of parts cannot be 0!");
                        }
                        if (count($result_type_parts) !== $combinations) {
                            throw new AssertionError("The number of parts does not match!");
                        }
                        $result_type = new Union($result_type_parts);
                    }
                }
            }

            if (!$literal_concat) {
                $result_type = self::getTypeFromRefinements(self::concatRefinements(
                    $codebase,
                    self::getRefinements($codebase, $left_type),
                    $right_type,
                ));
            }
        } elseif ($left_type || $right_type) {
            /**
             * @var Union $known_operand
             */
            $known_operand = $right_type ?? $left_type;

            $result_type = self::getResultTypeFromKnownOperand(
                $statements_analyzer->getCodebase(),
                $known_operand,
            ) ?? $result_type;
        }

        if ($left_type?->isFromTypeVariable() === true || $right_type?->isFromTypeVariable() === true) {
            $result_type = $result_type?->setFromTypeVariable(true);
        }
    }

    /**
     * The refinements (see StringRefinement) of the strings a value of the type converts to
     */
    public static function getRefinements(Codebase $codebase, Union $type): int
    {
        $type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $type);
        $atomic_types = self::getAtomicTypesOfTemplatesWithABound(array_values($type->getAtomicTypes()));

        // an array-key may be any string, but is contained by a union of int and any kind of string
        if (array_any($atomic_types, static fn(Atomic $atomic): bool => $atomic instanceof TArrayKey)) {
            return 0;
        }

        $numeric_types = [new TNumericString(), new TInt(), new TFloat()];
        $refinements = $type->allLiterals() ? StringRefinement::LITERAL : 0;

        if (UnionTypeComparator::isContainedBy($codebase, $type, new Union($numeric_types))) {
            $refinements |= StringRefinement::NUMERIC | StringRefinement::NON_EMPTY;
        } elseif (UnionTypeComparator::isContainedBy(
            $codebase,
            $type,
            new Union([...$numeric_types, new TNonEmptyString()]),
        )) {
            $refinements |= StringRefinement::NON_EMPTY;
        }

        // an object is truthy even if its __toString() gives "0"
        $has_object = array_any(
            $atomic_types,
            static fn(Atomic $atomic): bool => !$atomic instanceof Scalar,
        );

        // 0, 0.0 and '0' become the falsy '0'
        if (($refinements & StringRefinement::NON_EMPTY) !== 0
            && $type->isAlwaysTruthy()
            && UnionTypeComparator::isContainedBy(
                $codebase,
                $type,
                new Union($has_object ? [new TNonFalsyString()] : [...$numeric_types, new TNonFalsyString()]),
            )
        ) {
            $refinements |= StringRefinement::NON_FALSY;
        }

        // a numeric string or a float may be printed with an `E` (`1E5`, `1.0E+25`) or be `INF` or `NAN`
        if (UnionTypeComparator::isContainedBy($codebase, $type, new Union([
            new TInt(),
            new TDecimalIntString(),
            new TLowercaseNumericString(),
            new TNonFalsyLowercaseNumericString(),
            new TLowercaseString(),
        ]))) {
            $refinements |= StringRefinement::LOWERCASE;
        }

        foreach ($type->getLiteralStrings() as $literal) {
            $refinements &= self::getLiteralRefinements($literal->value) | ~StringRefinement::NUMERIC;
        }

        return $refinements;
    }

    /**
     * The refinements of a literal part, which isn't the start of a number if it ends with a space: `"5 "` is numeric,
     * `"5 1"` is not
     *
     * @psalm-pure
     */
    public static function getLiteralRefinements(string $value): int
    {
        $refinements = StringRefinement::getOfValue($value);

        return rtrim($value) === $value ? $refinements : $refinements & ~StringRefinement::NUMERIC;
    }

    /**
     * The refinements of a string having $left_refinements followed by a value of $right_type, which converts to
     * $right_string_type if that is known
     */
    public static function concatRefinements(
        Codebase $codebase,
        int $left_refinements,
        Union $right_type,
        ?Union $right_string_type = null,
    ): int {
        $right_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $right_type);
        $right_refinements = self::getRefinements($codebase, $right_type);

        if ($right_string_type !== null) {
            $right_refinements |= self::getRefinements($codebase, $right_string_type);
        }

        $refinements = StringRefinement::concat($left_refinements, $right_refinements);

        // a number followed by digits is a number
        if (($left_refinements & StringRefinement::NUMERIC) !== 0
            && UnionTypeComparator::isContainedBy($codebase, $right_type, Type::getListKey())
        ) {
            $refinements |= StringRefinement::NUMERIC;
        }

        return $refinements;
    }

    /**
     * @psalm-pure
     */
    public static function getTypeFromRefinements(int $refinements): Union
    {
        if (($refinements & StringRefinement::LITERAL) !== 0) {
            // Psalm has no type for a literal string that is also non-falsy, lowercase or numeric
            $refinements &= StringRefinement::LITERAL | StringRefinement::NON_EMPTY;
        }

        return new Union([StringRefinement::getType($refinements) ?? new TString()]);
    }

    /**
     * The type of a concatenation with an operand of unknown type: it is no emptier than the known operand
     */
    private static function getResultTypeFromKnownOperand(Codebase $codebase, Union $known_operand): ?Union
    {
        if ($known_operand->isUnionEmpty() || $known_operand->hasMixed()) {
            return null;
        }

        $refinements = StringRefinement::concat(self::getRefinements($codebase, $known_operand), 0);

        return $refinements !== 0 ? self::getTypeFromRefinements($refinements) : null;
    }

    /**
     * Whether a value of the type may be a template whose bound, read through the templates it names, isn't a string
     * or a type that converts to one: neither a concatenation nor an interpolation can tell what it gives
     *
     * @psalm-pure
     */
    public static function hasNonStringTemplateParam(Union $type): bool
    {
        foreach (self::getAtomicTypesOfTemplatesWithABound(array_values($type->getAtomicTypes())) as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam && !$atomic_type->as->isString()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The types of an operand, where a template that a class bounds is read as its bound and the classes it is
     * intersected with (`T of Stringable`, `T&Stringable`): such a value concatenates through __toString()
     *
     * @param list<Atomic> $atomic_types
     * @return list<Atomic>
     * @psalm-pure
     */
    private static function getAtomicTypesOfTemplatesWithABound(array $atomic_types): array
    {
        $result = [];

        foreach ($atomic_types as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam
                && !$atomic_type->as->isString()
                && !$atomic_type->as->hasMixed()
            ) {
                foreach (self::getAtomicTypesOfTemplatesWithABound(
                    CastAnalyzer::getTemplateBoundAtomics($atomic_type),
                ) as $bound_atomic_type) {
                    $result[] = $bound_atomic_type;
                }

                continue;
            }

            $result[] = $atomic_type;
        }

        return $result;
    }

    /**
     * Report a mixed value converted to a string by a concatenation or an interpolation, pointing to where it came from
     */
    public static function reportMixedOperand(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $operand,
        Union $operand_type,
        string $message,
    ): void {
        $statements_analyzer->countMixed($context, true);

        $arg_location = new CodeLocation($statements_analyzer->getSource(), $operand);
        $origin_locations = [];

        if ($statements_analyzer->variable_use_graph) {
            foreach ($operand_type->parent_nodes as $parent_node) {
                $origin_locations = [
                    ...$origin_locations,
                    ...$statements_analyzer->variable_use_graph->getOriginLocations($parent_node),
                ];
            }
        }

        $origin_location = count($origin_locations) === 1 ? reset($origin_locations) : null;

        if ($origin_location && $origin_location->getHash() === $arg_location->getHash()) {
            $origin_location = null;
        }

        IssueBuffer::maybeAdd(
            new MixedOperand($message, $arg_location, $origin_location),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Report the mixed operand of a concatenation and check the other one, returning the type of the result if the
     * other one tells it
     */
    private static function analyzeOperandsWithAMixedOne(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        Union $left_type,
        Union $right_type,
        Context $context,
    ): ?Union {
        [$side, $operand, $operand_type] = $left_type->hasMixed()
            ? ['Left', $left, $left_type]
            : ['Right', $right, $right_type];

        self::reportMixedOperand(
            $statements_analyzer,
            $context,
            $operand,
            $operand_type,
            $side . ' operand cannot be mixed',
        );

        // what the other operand can be concatenated with doesn't depend on the mixed one
        [$other_side, $other_operand, $other_operand_type] = $left_type->hasMixed()
            ? ['Right', $right, $right_type]
            : ['Left', $left, $left_type];

        if (!$other_operand_type->hasMixed()) {
            self::analyzeOperand(
                $statements_analyzer,
                $other_operand,
                $other_operand_type,
                $other_side,
                $context,
            );
        }

        return self::getResultTypeFromKnownOperand($statements_analyzer->getCodebase(), $other_operand_type);
    }

    private static function analyzeOperand(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
        Union $operand_type,
        string $side,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->getCodebase();
        $config = Config::getInstance();

        if ($operand_type->isNull()) {
            IssueBuffer::maybeAdd(
                new NullOperand(
                    'Cannot concatenate with a ' . $operand_type,
                    new CodeLocation($statements_analyzer->getSource(), $operand),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        if ($operand_type->isFalse()) {
            IssueBuffer::maybeAdd(
                new FalseOperand(
                    'Cannot concatenate with a ' . $operand_type,
                    new CodeLocation($statements_analyzer->getSource(), $operand),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        if ($operand_type->isNullable() && !$operand_type->ignore_nullable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyNullOperand(
                    'Cannot concatenate with a possibly null ' . $operand_type,
                    new CodeLocation($statements_analyzer->getSource(), $operand),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($operand_type->isFalsable() && !$operand_type->ignore_falsable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyFalseOperand(
                    'Cannot concatenate with a possibly false ' . $operand_type,
                    new CodeLocation($statements_analyzer->getSource(), $operand),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $operand_type_match = true;
        $operand_concat_safe = true;
        $has_valid_operand = false;
        $comparison_result = new TypeComparisonResult();

        $operand_atomic_types = self::getAtomicTypesOfTemplatesWithABound(
            array_values($operand_type->getAtomicTypes()),
        );

        foreach ($operand_atomic_types as $operand_type_part) {
            if ($operand_type_part instanceof TTypeVariable) {
                // a type variable concatenates, constrained from above to array-key
                $statements_analyzer->type_variable_tracker->addBounds(
                    [],
                    [[$operand_type_part->name, new TemplateBound(Type::getArrayKey())]],
                    new CodeLocation($statements_analyzer->getSource(), $operand),
                );

                $has_valid_operand = true;

                continue;
            }

            if ($operand_type_part instanceof TTemplateParam && !$operand_type_part->as->isString()) {
                IssueBuffer::maybeAdd(
                    new MixedOperand(
                        "$side operand cannot be a non-string template param",
                        new CodeLocation($statements_analyzer->getSource(), $operand),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                return;
            }

            if ($operand_type_part instanceof TNull || $operand_type_part instanceof TFalse) {
                continue;
            }

            $operand_type_part_match = AtomicTypeComparator::isContainedBy(
                $codebase,
                $operand_type_part,
                new TString,
                false,
                false,
                $comparison_result,
            );

            $operand_type_match = $operand_type_match && $operand_type_part_match;

            if (!($operand_type_part instanceof TInt
                || $operand_type_part instanceof TString
                || $operand_type_part instanceof TArrayKey)
            ) {
                $operand_concat_safe = false;
            }

            $has_valid_operand = $has_valid_operand || $operand_type_part_match;

            if ($comparison_result->to_string_cast && $config->strict_binary_operands) {
                IssueBuffer::maybeAdd(
                    new ImplicitToStringCast(
                        "$side side of concat op expects string, '$operand_type' provided with a __toString method",
                        new CodeLocation($statements_analyzer->getSource(), $operand),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            foreach ($operand_atomic_types as $atomic_type) {
                if ($atomic_type instanceof TNamedObject) {
                    $to_string_method_id = new MethodIdentifier(
                        $atomic_type->value,
                        '__tostring',
                    );

                    if ($codebase->methodExists(
                        $to_string_method_id,
                        $context->calling_method_id,
                        $codebase->collect_locations
                            ? new CodeLocation($statements_analyzer->getSource(), $operand)
                            : null,
                        !$context->collect_initializations
                            ? $statements_analyzer
                            : null,
                        $statements_analyzer->getFilePath(),
                    )) {
                        try {
                            $storage = $codebase->methods->getStorage($to_string_method_id);
                        } catch (UnexpectedValueException) {
                            continue;
                        }

                        $var_id = ExpressionIdentifier::getExtendedVarId(
                            $operand,
                            $statements_analyzer->getFQCLN(),
                            $statements_analyzer,
                        );
                        $statements_analyzer->signalMutation(
                            CallPurityResolver::getImplicitCallCapabilities(
                                $statements_analyzer,
                                $codebase,
                                $storage,
                                $codebase->methods->getDeclaringMethodId($to_string_method_id) ?? $to_string_method_id,
                                $atomic_type,
                                $operand,
                            ),
                            $context,
                            'possibly-mutating method '
                                        . $atomic_type->value . '::__toString',
                            ImpureMethodCall::class,
                            $operand,
                            null,
                            false,
                            $var_id === '$this' ? $storage : null,
                        );
                    }
                }
            }
        }

        if (!$operand_type_match
            && (!$comparison_result->scalar_type_match_found
                || (!$operand_concat_safe && $config->strict_binary_operands)
            )
        ) {
            if ($has_valid_operand) {
                IssueBuffer::maybeAdd(
                    new PossiblyInvalidOperand(
                        'Cannot concatenate with a ' . $operand_type,
                        new CodeLocation($statements_analyzer->getSource(), $operand),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            } else {
                IssueBuffer::maybeAdd(
                    new InvalidOperand(
                        'Cannot concatenate with a ' . $operand_type,
                        new CodeLocation($statements_analyzer->getSource(), $operand),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }
}
