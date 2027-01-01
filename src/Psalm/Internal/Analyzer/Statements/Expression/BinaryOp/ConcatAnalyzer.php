<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CastAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\StringContext;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Perf;
use Psalm\Internal\Type\AtomicParts;
use Psalm\Internal\Type\Comparator\AtomicTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\StringRefinement;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\FalseOperand;
use Psalm\Issue\ImplicitToStringCast;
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
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseNumericString;
use Psalm\Type\Atomic\TLowercaseString;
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

use function array_any;
use function array_values;
use function count;
use function preg_match;
use function rtrim;
use function str_replace;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpbrk;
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
     * literal open followed by a value (see isQuotedValue())
     */
    public static function isQuotedOperand(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp\Concat $stmt,
    ): bool {
        $left = $stmt->left;

        if (!$left instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            return false;
        }

        $opening_type = $statements_analyzer->node_data->getType($left->left);

        return $opening_type
            && $opening_type->allStringLiterals()
            && !$opening_type->isFromTypeVariable()
            && self::isQuotedValue($statements_analyzer, self::getLiteralValues($opening_type), $left->right);
    }

    /**
     * Whether $value, already analyzed, is in a string literal that all of $openings, the literal strings that can be
     * before it, leave open (`"[@id='" . $id`, not `"[@a='x'" . $id`). A value built here from other parts could hold
     * quotes of their own, or start with one. A value a quote of the code is in the middle of isn't told apart.
     *
     * @param list<string> $openings
     */
    public static function isQuotedValue(
        StatementsAnalyzer $statements_analyzer,
        array $openings,
        PhpParser\Node\Expr $value,
    ): bool {
        if ($value instanceof PhpParser\Node\Expr\BinaryOp\Concat
            || $value instanceof PhpParser\Node\Scalar\InterpolatedString
            || ($value instanceof PhpParser\Node\Expr\FuncCall
                && $value->name instanceof PhpParser\Node\Name
                && $statements_analyzer->codebase->functions->getCalledFunctionAmong(
                    $value->name,
                    $statements_analyzer,
                    ['sprintf', 'vsprintf', 'implode', 'join', 'str_replace', 'strtr', 'substr_replace'],
                ) !== null)
        ) {
            return false;
        }

        $value_type = $statements_analyzer->node_data->getType($value);

        if (!$value_type || $value_type->allStringLiterals()) {
            return false;
        }

        foreach ($openings as $opening) {
            if (self::getOpenLiteralQuote($opening) === null) {
                return false;
            }
        }

        // a value starting with a quote of its own (`$value = "' or @b=" . $id`) ends the literal
        $start = TaintStore::getKnownStart($statements_analyzer, $value);

        return $start === null || strpbrk($start, '\'"') === false;
    }

    /**
     * The quote of the XPath string literal the text leaves open, if any. The first quote of the text may end a literal
     * opened before it (`"' and @b="`, `"-x' and @b="`): it only opens one after an operator, a parenthesis or a
     * bracket, or at the start of the text, and if what follows it can't be what follows a literal.
     *
     * @psalm-pure
     */
    private static function getOpenLiteralQuote(string $text): ?string
    {
        $offset = strcspn($text, '\'"');
        $before = rtrim(substr($text, 0, $offset));
        $after = substr($text, $offset + 1);

        // no literal is open before the start of a query
        if ((!str_starts_with($text, '//')
                && preg_match('~^(?:\s*[)\]]|\s+(?:and|or|div|mod)\b)~', $after) === 1)
            || ($before === ''
                ? preg_match('~^(?:\s*[=<>!|+*,]|\s+-|(?:and|or)\b)~', $after) === 1
                : preg_match('~(?:[=<>(\[,+*-]|(?:^|[\s)\]])(?:and|or|div|mod))$~', $before) !== 1)
        ) {
            return null;
        }

        $quote = null;
        $length = strlen($text);

        for (; $offset < $length; $offset++) {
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
     * Whether $right, appended to $left, only adds values encoded by urlencode() or rawurlencode() to a query:
     * `$url . '?q=' . urlencode($value)`. Whatever $url is, such a value can't change the server or the file: it has no
     * `/`, `\` or `:`. Encoding leaves `..` as it is though, and a `?` is a character as any other in a file path: after
     * `'?q=/'`, the value may be a path segment of its own.
     */
    public static function isEncodedQuery(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
    ): bool {
        $after_query = StringContext::getForExpression($statements_analyzer, $left)->isAfterQuery();

        while ($right instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            if (!$right->right instanceof PhpParser\Node\Scalar\String_
                && !self::isEncodedQueryValue($statements_analyzer, $right->left, $right->right, $after_query)
            ) {
                return false;
            }

            $right = $right->left;
        }

        return $right instanceof PhpParser\Node\Scalar\String_
            || self::isEncodedQueryValue($statements_analyzer, $left, $right, $after_query);
    }

    private static function isEncodedQueryValue(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $value,
        bool $after_query,
    ): bool {
        if (!$value instanceof PhpParser\Node\Expr\FuncCall
            || !$value->name instanceof PhpParser\Node\Name
            || $value->isFirstClassCallable()
            || $statements_analyzer->codebase->functions->getCalledFunctionAmong(
                $value->name,
                $statements_analyzer,
                ['urlencode', 'rawurlencode'],
            ) === null
            || (!$after_query
                && !StringContext::getForExpression($statements_analyzer, $left)->isAfterQuery())
        ) {
            return false;
        }

        $text = $left instanceof PhpParser\Node\Expr\BinaryOp\Concat ? $left->right : $left;

        if ($text instanceof PhpParser\Node\Scalar\InterpolatedString) {
            $text = $text->parts[count($text->parts) - 1];
        }

        // the segment has started, with something else than dots; `zip://a.zip#` is followed by a path too
        return ($text instanceof PhpParser\Node\Scalar\String_
                || $text instanceof PhpParser\Node\InterpolatedStringPart)
            && preg_match('~[^./\\\\#\s][^/\\\\#]*$~D', $text->value) === 1;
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
     * Adds the sinks of the positions $contexts (see StringContext) for a value with $parent_nodes at $location, put
     * in each of them in the string being built, which can't carry $removed_taints
     *
     * @param list<StringContext> $contexts
     * @param array<string, DataFlowNode> $parent_nodes
     */
    public static function addPositionSinks(
        StatementsAnalyzer $statements_analyzer,
        array $contexts,
        array $parent_nodes,
        int $removed_taints,
        CodeLocation $location,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null || $parent_nodes === []) {
            return;
        }

        $sink_taints = 0;
        $restored_taints = 0;
        $attribute = '';

        // one sink for all the positions, named after the first one with a URL if any, so none is reported twice
        foreach ($contexts as $context) {
            $context_taints = $context->getSinkTaints() & ~$removed_taints;

            if ($context_taints === 0) {
                continue;
            }

            if ($sink_taints === 0 || ($context_taints & ~$sink_taints & TaintKind::INPUT_URL_SCHEME) !== 0) {
                $attribute = $context->getAttribute();
            }

            $sink_taints |= $context_taints;

            // an unquoted value has no scheme to restore
            if (($context_taints & TaintKind::INPUT_URL_SCHEME) !== 0) {
                $restored_taints |= $context->getPositionRestoredTaints();
            }
        }

        if ($sink_taints === 0) {
            return;
        }

        $sink = DataFlowNode::getForTaint(
            (($sink_taints & TaintKind::INPUT_URL_SCHEME) !== 0 ? 'URL' : 'unquoted value')
                . ' of attribute ' . $attribute,
            $location,
            $sink_taints,
        );

        $graph->addSink($sink);

        foreach ($parent_nodes as $parent_node) {
            $graph->addPath($parent_node, $sink, 'arg', 0, $removed_taints, 0, $restored_taints);
        }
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

    /**
     * Checks both operands, already analyzed, and returns the type of the result, or null if neither tells it
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $left,
        PhpParser\Node\Expr $right,
        Context $context,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;
        $left_type = $statements_analyzer->node_data->getType($left);
        $right_type = $statements_analyzer->node_data->getType($right);

        if ($left_type && $right_type) {
            $left_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $left_type);
            $right_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $right_type);

            if ($left_type->hasMixed() || $right_type->hasMixed()) {
                return self::analyzeOperandsWithAMixedOne(
                    $statements_analyzer,
                    $left,
                    $right,
                    $left_type,
                    $right_type,
                    $context,
                );
            }

            $statements_analyzer->countMixed($context, false);

            self::analyzeOperand($statements_analyzer, $left, $left_type, 'Left', $context);
            self::analyzeOperand($statements_analyzer, $right, $right_type, 'Right', $context);

            $result_type = self::concatSpecificLiterals($left_type, $right_type)
                ?? self::getTypeFromRefinements(self::concatRefinements(
                    $codebase,
                    self::getRefinements($codebase, $left_type),
                    $right_type,
                ));
        } else {
            $known_operand = $right_type ?? $left_type;
            $result_type = $known_operand ? self::getResultTypeFromKnownOperand($codebase, $known_operand) : null;
        }

        if ($left_type?->isFromTypeVariable() === true || $right_type?->isFromTypeVariable() === true) {
            $result_type = $result_type?->setFromTypeVariable(true);
        }

        return $result_type;
    }

    /**
     * The literals two operands made only of specific literals (or small int ranges) give, null for other operands or
     * if the literals are too many or too long
     */
    private static function concatSpecificLiterals(Union $left_type, Union $right_type): ?Union
    {
        $left_type = self::expandIntRange($left_type);

        if (!$left_type->allSpecificLiterals()) {
            return null;
        }

        $right_type = self::expandIntRange($right_type);

        if (!$right_type->allSpecificLiterals()) {
            return null;
        }

        $left_parts = $left_type->getAtomicTypes();
        $right_parts = $right_type->getAtomicTypes();

        if (count($left_parts) * count($right_parts) >= self::MAX_LITERALS) {
            Perf\Collector::cap('concat.literal_combinations');

            return null;
        }

        $max_string_length = Config::getInstance()->max_string_length;
        $result_parts = [];

        foreach ($left_parts as $left_part) {
            foreach ($right_parts as $right_part) {
                $literal = LiteralCast::toString($left_part->value) . LiteralCast::toString($right_part->value);

                if (strlen($literal) >= $max_string_length) {
                    Perf\Collector::cap('literal_string.length');

                    return null;
                }

                $result_parts[] = Type::getAtomicStringFromLiteral($literal);
            }
        }

        return new Union($result_parts);
    }

    /**
     * The refinements (see StringRefinement) of the strings a value of the type converts to
     */
    public static function getRefinements(Codebase $codebase, Union $type): int
    {
        $scalar_refinements = self::getScalarRefinements($type);

        if ($scalar_refinements !== null) {
            return $scalar_refinements;
        }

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
     * The refinements (see getRefinements()) of a type made only of ints, floats and strings made of refinements, which
     * need no comparison of types, or null for another type
     *
     * @psalm-pure
     */
    private static function getScalarRefinements(Union $type): ?int
    {
        if ($type->possibly_undefined || $type->possibly_undefined_from_try) {
            return null;
        }

        $shared_refinements = null;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $refinements = match (true) {
                $atomic_type instanceof TLiteralString,
                $atomic_type instanceof TLiteralInt => self::getLiteralRefinements((string) $atomic_type->value),
                $atomic_type instanceof TString => StringRefinement::get($atomic_type),
                $atomic_type instanceof TIntRange,
                $atomic_type::class === TInt::class
                    => StringRefinement::NON_EMPTY | StringRefinement::NUMERIC | StringRefinement::LOWERCASE
                        | ($atomic_type->isTruthy() ? StringRefinement::NON_FALSY : 0),
                $atomic_type::class === TFloat::class => StringRefinement::NON_EMPTY | StringRefinement::NUMERIC,
                default => null,
            };

            if ($refinements === null) {
                return null;
            }

            $shared_refinements = $shared_refinements === null ? $refinements : $shared_refinements & $refinements;
        }

        return $shared_refinements;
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
            // Psalm has no type for a literal string that is also lowercase or numeric
            $refinements &= StringRefinement::LITERAL | StringRefinement::NON_EMPTY | StringRefinement::NON_FALSY;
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
        return array_any(
            self::getAtomicTypesOfTemplatesWithABound(array_values($type->getAtomicTypes())),
            static fn(Atomic $atomic_type): bool => $atomic_type instanceof TTemplateParam
                && !$atomic_type->as->isString(),
        );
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

        $arg_location = new CodeLocation($statements_analyzer, $operand);

        IssueBuffer::maybeAdd(
            new MixedOperand(
                $message,
                $arg_location,
                $statements_analyzer->variable_use_graph?->getOriginLocation($operand_type, $arg_location),
            ),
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
        $left_operand = ['Left', $left, $left_type];
        $right_operand = ['Right', $right, $right_type];

        [[$side, $operand, $operand_type], [$other_side, $other_operand, $other_operand_type]] = $left_type->hasMixed()
            ? [$left_operand, $right_operand]
            : [$right_operand, $left_operand];

        self::reportMixedOperand(
            $statements_analyzer,
            $context,
            $operand,
            $operand_type,
            $side . ' operand cannot be mixed',
        );

        // what the other operand can be concatenated with doesn't depend on the mixed one
        if (!$other_operand_type->hasMixed()) {
            self::analyzeOperand(
                $statements_analyzer,
                $other_operand,
                $other_operand_type,
                $other_side,
                $context,
            );
        }

        return self::getResultTypeFromKnownOperand($statements_analyzer->codebase, $other_operand_type);
    }

    private static function analyzeOperand(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
        Union $operand_type,
        string $side,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $config = Config::getInstance();

        if ($operand_type->isNull()) {
            IssueBuffer::maybeAdd(
                new NullOperand(
                    'Cannot concatenate with a ' . $operand_type,
                    new CodeLocation($statements_analyzer, $operand),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        if ($operand_type->isFalse()) {
            IssueBuffer::maybeAdd(
                new FalseOperand(
                    'Cannot concatenate with a ' . $operand_type,
                    new CodeLocation($statements_analyzer, $operand),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        if ($operand_type->isNullable() && !$operand_type->ignore_nullable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyNullOperand(
                    'Cannot concatenate with a possibly null ' . $operand_type,
                    new CodeLocation($statements_analyzer, $operand),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if ($operand_type->isFalsable() && !$operand_type->ignore_falsable_issues) {
            IssueBuffer::maybeAdd(
                new PossiblyFalseOperand(
                    'Cannot concatenate with a possibly false ' . $operand_type,
                    new CodeLocation($statements_analyzer, $operand),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $has_valid_type = false;
        $has_invalid_type = false;

        // a callable is concatenated as the string it may be, not as the array or the object
        $operand_atomic_types = AtomicParts::splitCallables(self::getAtomicTypesOfTemplatesWithABound(
            array_values($operand_type->getAtomicTypes()),
        ));

        foreach ($operand_atomic_types as $operand_type_part) {
            if ($operand_type_part instanceof TTypeVariable) {
                // a type variable concatenates, constrained from above to array-key
                $statements_analyzer->type_variable_tracker->addBounds(
                    [],
                    [[$operand_type_part->name, new TemplateBound(Type::getArrayKey())]],
                    new CodeLocation($statements_analyzer, $operand),
                );

                $has_valid_type = true;

                continue;
            }

            if ($operand_type_part instanceof TTemplateParam && !$operand_type_part->as->isString()) {
                IssueBuffer::maybeAdd(
                    new MixedOperand(
                        "$side operand cannot be a non-string template param",
                        new CodeLocation($statements_analyzer, $operand),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                return;
            }

            if ($operand_type_part instanceof TNull || $operand_type_part instanceof TFalse) {
                continue;
            }

            if ($operand_type_part instanceof TString
                || $operand_type_part instanceof TInt
                || $operand_type_part instanceof TArrayKey
            ) {
                $has_valid_type = true;

                continue;
            }

            $comparison_result = new TypeComparisonResult();

            if (AtomicTypeComparator::isContainedBy(
                $codebase,
                $operand_type_part,
                new TString(),
                false,
                false,
                $comparison_result,
            ) || ($comparison_result->scalar_type_match_found && !$config->strict_binary_operands)) {
                $has_valid_type = true;
            } else {
                $has_invalid_type = true;
            }

            if ($comparison_result->to_string_cast && $config->strict_binary_operands) {
                IssueBuffer::maybeAdd(
                    new ImplicitToStringCast(
                        "$side side of concat op expects string, '$operand_type' provided with a __toString method",
                        new CodeLocation($statements_analyzer, $operand),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            foreach (CastAnalyzer::getStringConvertedObjects([$operand_type_part]) as $object_type) {
                MethodCallPurityAnalyzer::signalImplicitToStringCall(
                    $statements_analyzer,
                    $context,
                    $operand,
                    $object_type,
                    $operand,
                );
            }
        }

        if ($has_invalid_type) {
            $message = 'Cannot concatenate with a ' . $operand_type;
            $location = new CodeLocation($statements_analyzer, $operand);

            IssueBuffer::maybeAdd(
                $has_valid_type
                    ? new PossiblyInvalidOperand($message, $location)
                    : new InvalidOperand($message, $location),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }
}
