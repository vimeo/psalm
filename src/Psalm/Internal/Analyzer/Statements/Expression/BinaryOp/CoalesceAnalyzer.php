<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\ReturnTypeProvider\ArrayMapReturnTypeProvider;
use Psalm\Node\Expr\BinaryOp\VirtualNotIdentical;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\Expr\VirtualIsset;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\VirtualName;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Reconciler;

use function explode;
use function is_string;
use function preg_replace_callback;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * @internal
 */
final class CoalesceAnalyzer
{
    private const TEMPORARY_VAR_PREFIX = '$<tmp coalesce var>';

    /**
     * The left operands of ?? that are evaluated into a temporary variable, by file and offset: the variable is
     * `$<tmp coalesce var>` followed by the offset, issue messages show the code of the operand instead
     *
     * @var array<string, array<int, PhpParser\Node\Expr>>
     */
    private static array $operands = [];

    /**
     * Set on the offsets of the left side of a `??` that are taken of an offset
     */
    public const COALESCED_OFFSET_ATTRIBUTE = 'coalescedOffset';

    /**
     * Set on the left side of a `??`, which is analyzed as the variable of an isset() but is read
     */
    public const COALESCED_READ_ATTRIBUTE = 'coalescedRead';

    /**
     * Forgets the operands of the files analysed so far, whose statements are not kept
     */
    public static function clearOperands(): void
    {
        self::$operands = [];
    }

    /**
     * Whether the array an item is taken of has its key, as after an assignment to it in an earlier block: an assertion
     * about an offset of the item leaves the array as it was
     */
    private static function isKeyOfItsArray(
        PhpParser\Node\Expr\ArrayDimFetch $item,
        StatementsAnalyzer $statements_analyzer,
        Context $context,
    ): bool {
        if (!$item->dim instanceof PhpParser\Node\Scalar\String_ && !$item->dim instanceof PhpParser\Node\Scalar\Int_) {
            return false;
        }

        $array_id = ExpressionIdentifier::getExtendedVarId(
            $item->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $array_type = $array_id !== null ? $context->vars_in_scope[$array_id] ?? null : null;

        foreach ($array_type?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TKeyedArray && isset($atomic->properties[$item->dim->value])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The name of a variable as issue messages show it: the temporary variable of a left operand that is not a
     * variable is shown as the code of the operand, and that of the receiver of a nullsafe operator as the code of the
     * receiver. The code of a trait shows the trait as the class of the members it declares, so that the issue is
     * the same for each class using it.
     *
     * @return ($var_id is null ? null : string)
     */
    public static function getDisplayName(?string $var_id, CodeLocation $code_location): ?string
    {
        if ($var_id === null || !str_starts_with($var_id, self::TEMPORARY_VAR_PREFIX)) {
            $name = NullsafeAnalyzer::getDisplayName($var_id, $code_location->file_path);

            return $name === null ? null : self::nameTraitOfMembers(
                ArrayMapReturnTypeProvider::getDisplayName($name, $code_location->file_path),
                $code_location,
            );
        }

        $offset = (int) substr($var_id, strlen(self::TEMPORARY_VAR_PREFIX));

        $operand = self::$operands[$code_location->file_path][$offset] ?? null;

        return $operand === null ? $var_id : ExpressionIdentifier::getNameForMessage(null, $operand);
    }

    /**
     * In the code of a trait, `self` is the class using it: names the trait instead for the members it declares
     *
     * @psalm-capabilities read-props
     */
    private static function nameTraitOfMembers(string $name, CodeLocation $code_location): string
    {
        if (!str_contains($name, '::')) {
            return $name;
        }

        return (string) preg_replace_callback(
            // skips the literal keys
            '/\'(?:[^\'\\\\]|\\\\.)*\'(*SKIP)(*FAIL)'
                . '|(?<![\w\\\\$])[a-z_\x80-\xff][\w\\\\\x80-\xff]*::\$?[\w\x80-\xff]+/i',
            static function (array $match) use ($code_location): string {
                $member = $match[0];
                [$class_name, $member_name] = explode('::', $member, 2) + ['', ''];
                $trait_name = self::getTraitDeclaring($class_name, $member_name, $code_location);

                return $trait_name === null ? $member : $trait_name . '::' . $member_name;
            },
            $name,
        );
    }

    /**
     * The trait the location is in, if it declares the member and the class uses it, directly or through another trait
     *
     * @psalm-capabilities read-props
     */
    private static function getTraitDeclaring(
        string $class_name,
        string $member_name,
        CodeLocation $code_location,
    ): ?string {
        $codebase = ProjectAnalyzer::getInstance()->getCodebase();

        if (!$codebase->classlike_storage_provider->has($class_name)) {
            return null;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class_name);

        foreach (ClassAnalyzer::getWithUsedTraits($codebase, $class_storage) as $storage) {
            $location = $storage->stmt_location;

            if (($storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
                && $location !== null
                && $location->file_path === $code_location->file_path
                && $location->raw_file_start <= $code_location->raw_file_start
                && $location->raw_file_end >= $code_location->raw_file_end
            ) {
                $is_declared = str_starts_with($member_name, '$')
                    ? isset($storage->declaring_property_ids[substr($member_name, 1)])
                    : isset($storage->constants[$member_name]);

                return $is_declared ? $storage->name : null;
            }
        }

        return null;
    }

    /**
     * Where an earlier assertion left an item of an array in scope as mixed (`$v['ca']` after the false
     * `isset($v['ca']['tls'])`), the isset() clause of the left side is dropped for it, so its offsets are read as
     * ones of a mixed value: they are no mixed access, as when the item isn't tracked. An offset of a mixed variable
     * still is, as are those of an item assigned a mixed value in the same block or under a literal key of an array of
     * known shape, and the offsets `??=` writes.
     */
    private static function markOffsetsOfAssertedItems(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
        Context $context,
    ): void {
        if ($operand->getAttribute('coalesceAssignmentTarget') === true) {
            return;
        }

        while ($operand instanceof PhpParser\Node\Expr\ArrayDimFetch
            && $operand->var instanceof PhpParser\Node\Expr\ArrayDimFetch
        ) {
            $item_id = ExpressionIdentifier::getExtendedVarId(
                $operand->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            $is_of_asserted_item = $item_id !== null
                && !isset($context->assigned_var_ids[$item_id])
                && ($context->vars_in_scope[$item_id] ?? null)?->isMixed()
                && !self::isKeyOfItsArray($operand->var, $statements_analyzer, $context);

            // an earlier analysis of the node, as for another class using the trait, may have found otherwise
            if ($operand->getAttribute(self::COALESCED_OFFSET_ATTRIBUTE, false) !== $is_of_asserted_item) {
                $operand->setAttribute(self::COALESCED_OFFSET_ATTRIBUTE, $is_of_asserted_item);
            }

            $operand = $operand->var;
        }
    }

    /**
     * Whether isset() can take the operand as it stands. It only takes a variable, or an item or a property of one, of
     * a static property or of a constant: any other expression (a call, a constant itself, a literal, an operation, an
     * assignment, ...) is evaluated once into a temporary variable.
     */
    private static function isCheckedInPlace(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
    ): bool {
        $root = $operand;

        while ($root instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $root instanceof PhpParser\Node\Expr\PropertyFetch
        ) {
            $root = $root->var;
        }

        $is_place = $root instanceof PhpParser\Node\Expr\Variable
            || $root instanceof PhpParser\Node\Expr\StaticPropertyFetch
            || ($root !== $operand
                && ($root instanceof PhpParser\Node\Expr\ClassConstFetch
                    || $root instanceof PhpParser\Node\Expr\ConstFetch));

        if (!$is_place) {
            return false;
        }

        // `??=` creates the offsets it reads: a missing one is not a value isset() could narrow
        return !$operand instanceof PhpParser\Node\Expr\ArrayDimFetch
            || ($operand->getAttribute('coalesceAssignmentTarget') !== true
                && ExpressionIdentifier::getExtendedVarId(
                    $operand,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ) !== null);
    }

    /**
     * What the chain of properties and items, nullsafe fetches included, is read from
     *
     * @psalm-capabilities read-props
     */
    private static function getFetchRoot(PhpParser\Node\Expr $operand): PhpParser\Node\Expr
    {
        while ($operand instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $operand instanceof PhpParser\Node\Expr\PropertyFetch
            || $operand instanceof PhpParser\Node\Expr\NullsafePropertyFetch
        ) {
            $operand = $operand->var;
        }

        return $operand;
    }

    /**
     * Evaluates the operand into a temporary variable, whose offset makes it unique. Issue messages show the code of
     * the operand ({@see self::getDisplayName()}).
     */
    private static function evaluateIntoTemporaryVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
        Context $context,
    ): VirtualVariable {
        $offset = (int) $operand->getAttribute('startFilePos');
        $var_id = self::TEMPORARY_VAR_PREFIX . $offset;
        self::$operands[$statements_analyzer->getFilePath()][$offset] = $operand;

        // the operand is evaluated unconditionally, so what it assigns (and the clauses and the types of properties and
        // offsets that an assignment drops) belongs to the real context
        $was_inside_isset = $context->inside_isset;
        $was_inside_general_use = $context->inside_general_use;
        // `??` gives isset semantics only to the fetch chain above the root, and to the variable a nullsafe call at the
        // root is made on (`$a?->b() ?? 1` doesn't warn when `$a` is undefined)
        $fetch_root = self::getFetchRoot($operand);
        $has_fetch_chain = $fetch_root !== $operand;
        NullsafeAnalyzer::markIssetChain($operand);
        $context->inside_isset = $was_inside_isset
            || $has_fetch_chain
            || ($fetch_root instanceof PhpParser\Node\Expr\NullsafeMethodCall
                && $fetch_root->var instanceof PhpParser\Node\Expr\Variable
                && is_string($fetch_root->var->name));
        // the value of the left operand decides which side is taken
        $context->inside_general_use = true;

        ExpressionAnalyzer::analyze($statements_analyzer, $operand, $context);

        $context->inside_isset = $was_inside_isset;
        $context->inside_general_use = $was_inside_general_use;

        $type = $statements_analyzer->node_data->getType($operand) ?? Type::getMixed();

        $context->vars_in_scope[$var_id] = match (true) {
            // A synthetic isset on a known-null temporary would report a redundant condition. `??=` keeps the null,
            // as it reports the offset as never set.
            $has_fetch_chain && $type->isNull() && $operand->getAttribute('coalesceAssignmentTarget') !== true
                => Type::getMixed()->setPossiblyUndefined(true),
            $has_fetch_chain => $type->setPossiblyUndefined(true),
            // what a void function gives is null
            $type->isVoid() => Type::getNull(),
            default => $type,
        };

        return new VirtualVariable(substr($var_id, 1), $operand->getAttributes());
    }

    /**
     * Whether the variable, or the item of one, is known to be set and not null. A property may be uninitialized
     * whatever its type says, and one read in a key may have changed since the item was read.
     */
    private static function isAlwaysSet(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
        Context $context,
    ): bool {
        $root = $operand;

        while ($root instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $root = $root->var;
        }

        if (!$root instanceof PhpParser\Node\Expr\Variable
            || (new PhpParser\NodeFinder())->findFirst(
                $operand,
                static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\PropertyFetch
                    || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch,
            ) !== null
        ) {
            return false;
        }

        $var_id = ExpressionIdentifier::getExtendedVarId(
            $operand,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        $type = $var_id !== null ? $context->vars_in_scope[$var_id] ?? null : null;

        return $type !== null
            && !$type->possibly_undefined
            && !$type->possibly_undefined_from_try
            && !$type->possibly_missing_offset
            && !Reconciler::mayHoldNull($type);
    }

    /**
     * Narrows what the operand reads (`$a` for `($a = f())` and for `$a?->b()`) to where its value is set and not null
     */
    private static function narrowToSet(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $operand,
        Context $context,
    ): void {
        $attributes = $operand->getAttributes();
        $condition = self::getFetchRoot($operand) !== $operand
            ? new VirtualIsset([$operand], $attributes)
            : new VirtualNotIdentical(
                $operand,
                new VirtualConstFetch(new VirtualName('null'), $attributes),
                $attributes,
            );
        $condition_id = spl_object_id($condition);

        // without the codebase, the comparison isn't reported as redundant: the `??` already is
        $clauses = FormulaGenerator::getFormula(
            $condition_id,
            $condition_id,
            $condition,
            $context->self,
            $statements_analyzer,
        );

        foreach (OrAnalyzer::applyClauses($statements_analyzer, $context, $clauses) as $changed_var_id => $_) {
            // narrowed, not written: the enclosing scopes keep their clauses about it
            $context->clauses = Context::filterClauses($changed_var_id, $context->clauses, value_changed: false);
        }
    }

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp\Coalesce $stmt,
        Context $context,
    ): bool {
        self::markOffsetsOfAssertedItems($statements_analyzer, $stmt->left, $context);
        $stmt->left->setAttribute(self::COALESCED_READ_ATTRIBUTE, true);

        $left_expr = self::isCheckedInPlace($statements_analyzer, $stmt->left)
            ? $stmt->left
            : self::evaluateIntoTemporaryVariable($statements_analyzer, $stmt->left, $context);

        $is_left_always_set = self::isAlwaysSet($statements_analyzer, $left_expr, $context);

        // Keep the isset fetch type separate from the narrowed true-branch expression.
        $if_expr = clone $left_expr;
        $ternary = new VirtualTernary(
            new VirtualIsset(
                [$left_expr],
                $stmt->left->getAttributes(),
            ),
            $if_expr,
            $stmt->right,
            $stmt->getAttributes(),
        );

        // the right operand is read normally even in isset mode: `($a ?? $b->c)->d ?? 1` warns for a null `$b`
        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = false;

        ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $context);

        $context->inside_isset = $was_inside_isset;

        $right_type = $statements_analyzer->node_data->getType($stmt->right);
        // a fetch that isset() finds null (a missing key of a sealed shape) is never set: the right side is the result
        $is_null_fetch = self::getFetchRoot($stmt->left) !== $stmt->left
            && ($statements_analyzer->node_data->getType($stmt->left)?->isNull() ?? false);
        $left_type = $statements_analyzer->node_data->getType($if_expr);

        if ($is_null_fetch && $right_type) {
            $type = $right_type;
        } elseif ($left_type && $is_left_always_set) {
            // the right side is never evaluated
            $type = $left_type;
        } elseif ($left_type && $right_type && $left_type->isNullable() && !$left_type->isNull()) {
            // the left side is only the result when it isn't null, even when isset() can't narrow it (ArrayAccess)
            $left_not_null = $left_type->getBuilder();
            $left_not_null->removeType('null');
            $type = Type::combineUnionTypes($left_not_null->freeze(), $right_type);
        } else {
            $type = $statements_analyzer->node_data->getType($ternary) ?? Type::getMixed();
        }

        // AssertionFinder reads the type the ternary narrowed the operand to from the operand itself
        if ($left_type !== null) {
            $statements_analyzer->node_data->setType($left_expr, $left_type);
        }

        $statements_analyzer->node_data->setType($stmt, $type);

        // `f() ?? throw …` ends unless f() gave a value; the ternary only narrowed the temporary variable
        if ($left_expr !== $stmt->left && $right_type?->isNever()) {
            self::narrowToSet($statements_analyzer, $stmt->left, $context);
        }

        return true;
    }
}
