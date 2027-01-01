<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpToken;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Issue\LooseEqualityComparison;
use Psalm\IssueBuffer;
use Psalm\Node\VirtualNode;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_all;
use function count;
use function in_array;
use function is_numeric;
use function rtrim;
use function strlen;
use function strtolower;
use function substr;

use const T_IS_EQUAL;
use const T_IS_NOT_EQUAL;

/**
 * Reports the `==`, `!=` and `<>` written in the code, and makes Psalter replace the ones `===` and `!==` give the
 * same result as, for every value of the compared types
 *
 * @internal
 */
final class LooseEqualityAnalyzer
{
    private const INT = 1;
    private const BOOL = 2;
    private const NULL = 4;
    /** A literal string that is neither empty nor numeric */
    private const WORD = 8;
    private const EMPTY_STRING = 16;
    private const STRING = 32;
    private const OBJECT = 64;
    private const ENUM = 128;
    /** An object of a class whose instances `==` compares by value */
    private const OBJECT_COMPARED_BY_VALUE = 256;
    private const OTHER = 512;

    /**
     * The kinds `==` compares each kind with the way `===` does. Two strings are compared as numbers only when both
     * are numeric, null is equal to an object or a non-empty string only when it is null, and an enum case is its only
     * instance. No float: an int is accepted where a docblock asks for a float, and stays an int.
     */
    private const STRICT_WITH = [
        self::INT => self::INT,
        self::BOOL => self::BOOL,
        self::NULL => self::NULL | self::WORD | self::OBJECT | self::ENUM | self::OBJECT_COMPARED_BY_VALUE,
        self::WORD => self::WORD | self::EMPTY_STRING | self::STRING | self::NULL,
        self::EMPTY_STRING => self::WORD | self::EMPTY_STRING | self::STRING,
        self::STRING => self::WORD | self::EMPTY_STRING,
        self::OBJECT => self::NULL,
        self::ENUM => self::ENUM | self::NULL,
        self::OBJECT_COMPARED_BY_VALUE => self::NULL,
        self::OTHER => 0,
    ];

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp\Equal|PhpParser\Node\Expr\BinaryOp\NotEqual $stmt,
        ?Union $left_type,
        ?Union $right_type,
    ): void {
        if ($stmt instanceof VirtualNode) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $file_path = $statements_analyzer->getFilePath();
        $is_fixing = $codebase->alter_code && isset($codebase->issues_to_fix['LooseEqualityComparison']);

        if (!$is_fixing
            && !$codebase->config->reportIssueInFile('LooseEqualityComparison', $file_path)
            && !$codebase->config->eventDispatcher->hasBeforeAddIssueHandlers()
        ) {
            return;
        }

        $left_kinds = self::getOperandKinds($statements_analyzer, $stmt->left, $left_type);
        $right_kinds = self::getOperandKinds($statements_analyzer, $stmt->right, $right_type);
        $is_compared_by_value = ($left_kinds & self::OBJECT_COMPARED_BY_VALUE)
            && ($right_kinds & self::OBJECT_COMPARED_BY_VALUE)
            && (($left_kinds | $right_kinds) & ~(self::OBJECT_COMPARED_BY_VALUE | self::NULL)) === 0;

        if ($is_compared_by_value && !$is_fixing) {
            return;
        }

        $is_strict = !$is_compared_by_value
            && self::compareStrictly(
                $left_kinds,
                $right_kinds,
                $codebase->analysis_php_version_id >= 8_00_00,
            )
            && (ProjectAnalyzer::getInstance()->replace_loose_comparisons_of_docblock_types
                || (!self::isGivenByDocblock($stmt->left, $left_type, $left_kinds)
                    && !self::isGivenByDocblock($stmt->right, $right_type, $right_kinds)));
        $suppressed_issues = $statements_analyzer->getSuppressedIssues();

        // the parser doesn't tell `<>` from `!=`
        $operator = $is_fixing || $stmt instanceof PhpParser\Node\Expr\BinaryOp\NotEqual
            ? self::findOperator($codebase->getFileContents($file_path), $stmt)
            : null;

        if ($is_fixing && $operator !== null) {
            $replacement = new FileManipulation(
                $operator[0],
                $operator[0] + strlen($operator[1]),
                $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal ? '===' : '!==',
            );

            // an analysis that suppresses the issue, or doesn't report it, still keeps the others from replacing an
            // operator it needs
            if (!$is_strict) {
                FileManipulationBuffer::veto($file_path, $replacement);
            } elseif ($codebase->shouldFixIssueType('LooseEqualityComparison', $file_path, $suppressed_issues)
                && $statements_analyzer->isEveryAnalysisOfItsCode()
            ) {
                FileManipulationBuffer::add($file_path, [$replacement]);
            }
        }

        if ($is_compared_by_value) {
            return;
        }

        $sigil = $operator[1] ?? $stmt->getOperatorSigil();
        $strict_sigil = $stmt instanceof PhpParser\Node\Expr\BinaryOp\Equal ? '===' : '!==';
        $objects = self::OBJECT | self::OBJECT_COMPARED_BY_VALUE;

        // the classes using a trait may give its operands other kinds, and their reports are merged in any order
        $issue = new LooseEqualityComparison(
            ($left_kinds & $objects)
                && ($right_kinds & $objects)
                && (($left_kinds | $right_kinds) & ~($objects | self::NULL)) === 0
                && !$statements_analyzer->isInTrait()
                ? $sigil . ' compares the properties of the objects: use ' . $strict_sigil
                    . ', or list their class in <classesComparedByValue>'
                : $sigil . ' uses loose comparison; use ' . $strict_sigil . ' for strict comparison',
            new CodeLocation($statements_analyzer, $stmt),
        );
        // one report for the location, whichever analysis of it adds the issue first
        $issue->dupe_key = $sigil;

        IssueBuffer::maybeAdd($issue, $suppressed_issues, $is_strict);
    }

    /**
     * Whether the value may be of another kind if a docblock is wrong: PHP guarantees the kind a cast gives, but not
     * the literals a docblock lists
     *
     * @psalm-pure
     */
    private static function isGivenByDocblock(PhpParser\Node\Expr $operand, ?Union $type, int $kinds): bool
    {
        $cast_kind = match (true) {
            $operand instanceof PhpParser\Node\Expr\Cast\Int_ => self::INT,
            $operand instanceof PhpParser\Node\Expr\Cast\Bool_ => self::BOOL,
            $operand instanceof PhpParser\Node\Expr\Cast\String_ => self::STRING,
            default => null,
        };

        return $kinds !== $cast_kind && $type !== null && ($type->hasFlag(Union::FROM_DOCBLOCK) || $type->hasFlag(Union::KIND_FROM_DOCBLOCK));
    }

    /**
     * @psalm-pure
     */
    private static function compareStrictly(int $left_kinds, int $right_kinds, bool $is_php_8): bool
    {
        // before PHP 8, `0 == 'abc'` is true, and a key of an array<string, …> may be an int
        if (!$is_php_8 && (($left_kinds | $right_kinds) & self::STRING)) {
            return false;
        }

        return array_all(
            self::STRICT_WITH,
            static fn(int $strict_with, int $kind): bool => !(($left_kinds & $kind) && ($right_kinds & ~$strict_with)),
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getOperandKinds(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
        ?Union $type,
    ): int {
        if ($type === null) {
            return self::OTHER;
        }

        $kinds = self::getKinds($statements_analyzer->codebase, $type);

        if ($type->hasFlag(Union::POSSIBLY_UNDEFINED)
            || $type->hasFlag(Union::POSSIBLY_UNDEFINED_FROM_TRY)
            || self::mayReadMissingOffset($statements_analyzer, $operand)
        ) {
            $kinds |= self::NULL;
        }

        return $kinds;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getKinds(Codebase $codebase, Union $type): int
    {
        $kinds = 0;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $kinds |= match (true) {
                $atomic_type instanceof TInt => self::INT,
                $atomic_type instanceof TBool => self::BOOL,
                $atomic_type instanceof TNull => self::NULL,
                $atomic_type instanceof TLiteralString => $atomic_type->value === ''
                    ? self::EMPTY_STRING
                    // a numeric string followed by whitespace is numeric since PHP 8.0
                    : (is_numeric(rtrim($atomic_type->value, " \t\n\r\v\f")) ? self::STRING : self::WORD),
                $atomic_type instanceof TString => self::STRING,
                $atomic_type instanceof TNamedObject => self::getObjectKind($codebase, $atomic_type),
                $atomic_type instanceof TObject => self::OBJECT,
                $atomic_type instanceof TTemplateParam => self::getKinds($codebase, $atomic_type->as),
                default => self::OTHER,
            };
        }

        return $kinds;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getObjectKind(Codebase $codebase, TNamedObject $object): int
    {
        $kind = self::OBJECT;

        foreach ([$object, ...$object->extra_types] as $intersected_type) {
            if (!$intersected_type instanceof TNamedObject) {
                continue;
            }

            $class_name_lc = strtolower($intersected_type->value);
            $classes_compared_by_value = $codebase->config->getClassesComparedByValue();

            // a class the config lists may be one Psalm doesn't know, of an extension or a library it doesn't scan
            if (in_array($class_name_lc, $classes_compared_by_value, true)) {
                return self::OBJECT_COMPARED_BY_VALUE;
            }

            if (!$codebase->classlike_storage_provider->has($class_name_lc)) {
                continue;
            }

            $storage = $codebase->classlike_storage_provider->get($class_name_lc);

            foreach ($classes_compared_by_value as $class_compared_by_value) {
                if (isset($storage->parent_classes[$class_compared_by_value])
                    || isset($storage->class_implements[$class_compared_by_value])
                    || isset($storage->parent_interfaces[$class_compared_by_value])
                ) {
                    return self::OBJECT_COMPARED_BY_VALUE;
                }
            }

            if ($storage->is_enum) {
                $kind = self::ENUM;
            }
        }

        return $kind;
    }

    /**
     * Reading an offset an array doesn't have gives null, and so does reading a property of that null
     *
     * @psalm-capabilities read-props
     */
    private static function mayReadMissingOffset(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
    ): bool {
        if ($operand instanceof PhpParser\Node\Expr\ErrorSuppress) {
            return true;
        }

        if ($operand instanceof PhpParser\Node\Expr\PropertyFetch) {
            return self::mayReadMissingOffset($statements_analyzer, $operand->var);
        }

        if (!$operand instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            return false;
        }

        $array_type = $statements_analyzer->node_data->getType($operand->var);
        $offset_type = $operand->dim ? $statements_analyzer->node_data->getType($operand->dim) : null;

        if ($array_type === null || $offset_type === null) {
            return true;
        }

        if ($offset_type->isSingleStringLiteral()) {
            $offset = $offset_type->getSingleStringLiteral()->value;
        } elseif ($offset_type->isSingleIntLiteral()) {
            $offset = $offset_type->getSingleIntLiteral()->value;
        } else {
            return true;
        }

        foreach ($array_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TKeyedArray
                || !isset($atomic_type->properties[$offset])
                || $atomic_type->properties[$offset]->hasFlag(Union::POSSIBLY_UNDEFINED)
            ) {
                return true;
            }
        }

        return self::mayReadMissingOffset($statements_analyzer, $operand->var);
    }

    /**
     * The position and the text of the operator, which is between the operands along with whitespace, comments and
     * parentheses
     *
     * @return array{int, string}|null
     */
    private static function findOperator(
        string $file_contents,
        PhpParser\Node\Expr\BinaryOp\Equal|PhpParser\Node\Expr\BinaryOp\NotEqual $stmt,
    ): ?array {
        $gap_start = $stmt->left->getEndFilePos() + 1;
        $gap_end = $stmt->right->getStartFilePos();

        if ($gap_start <= 0 || $gap_end <= $gap_start) {
            return null;
        }

        $operators = [];

        foreach (PhpToken::tokenize('<?php ' . substr($file_contents, $gap_start, $gap_end - $gap_start)) as $token) {
            if ($token->id === T_IS_EQUAL || $token->id === T_IS_NOT_EQUAL) {
                $operators[] = $token;
            }
        }

        if (count($operators) !== 1) {
            return null;
        }

        return [$gap_start + $operators[0]->pos - strlen('<?php '), $operators[0]->text];
    }
}
