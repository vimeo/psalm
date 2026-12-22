<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\BinaryOp;

use Error;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\NullsafeAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Node\Expr\VirtualIsset;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Storage\Assertion\IsIsset;
use Psalm\Type;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function explode;
use function is_string;
use function preg_replace;
use function preg_replace_callback;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function substr;

/**
 * @internal
 */
final class CoalesceAnalyzer
{
    private const TEMPORARY_VAR_PREFIX = '$<tmp coalesce var>';

    /**
     * The code of the left operands of ?? that are not variables, by file and offset: the temporary variable of such
     * an operand is `$<tmp coalesce var>` followed by the offset, issue messages show the code instead
     *
     * @var array<string, array<int, string>>
     */
    private static array $operand_names = [];

    /**
     * Set on the offsets of the left side of a `??` that are taken of an offset
     */
    public const COALESCED_OFFSET_ATTRIBUTE = 'coalescedOffset';

    /**
     * The code of the operand on one line; the pretty printer has no method for the nodes Psalm makes up (a partial
     * application), which are named by the operand's position only
     */
    private static function printOperand(PhpParser\Node\Expr $operand): string
    {
        try {
            return (string) preg_replace(
                '/\s+/',
                ' ',
                (new PhpParser\PrettyPrinter\Standard())->prettyPrintExpr($operand),
            );
        } catch (Error) {
            return 'left operand of ??';
        }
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
        if ($item->dim instanceof PhpParser\Node\Scalar\String_ || $item->dim instanceof PhpParser\Node\Scalar\Int_) {
            $key = $item->dim->value;
        } else {
            return false;
        }

        $array_id = ExpressionIdentifier::getExtendedVarId(
            $item->var,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );

        $array_type = $array_id !== null ? $context->vars_in_scope[$array_id] ?? null : null;

        foreach ($array_type?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TKeyedArray && isset($atomic->properties[$key])) {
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

            return $name === null ? null : self::nameTraitOfMembers($name, $code_location);
        }

        $offset = (int) substr($var_id, strlen(self::TEMPORARY_VAR_PREFIX));

        return self::$operand_names[$code_location->file_path][$offset] ?? $var_id;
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
                $member = $match[0] ?? '';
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

            if ($storage->is_trait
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

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\BinaryOp\Coalesce $stmt,
        Context $context,
    ): bool {
        $left_expr = $stmt->left;

        // where an earlier assertion left an item of an array in scope as mixed (`$v['ca']` after the false
        // `isset($v['ca']['tls'])`), the isset() clause of the left side is dropped for it, so its offsets are read as
        // ones of a mixed value: they are no mixed access, as when the item isn't tracked. An offset of a mixed
        // variable still is, as are those of an item assigned a mixed value in the same block or under a literal key of
        // an array of known shape, and the offsets `??=` writes
        $chain = $left_expr->getAttribute('coalesceAssignmentTarget') === true ? null : $left_expr;

        while ($chain instanceof PhpParser\Node\Expr\ArrayDimFetch
            && $chain->var instanceof PhpParser\Node\Expr\ArrayDimFetch
        ) {
            $item_id = ExpressionIdentifier::getExtendedVarId(
                $chain->var,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($item_id !== null
                && !isset($context->assigned_var_ids[$item_id])
                && ($context->vars_in_scope[$item_id] ?? null)?->isMixed()
                && !self::isKeyOfItsArray($chain->var, $statements_analyzer, $context)
            ) {
                $chain->setAttribute(self::COALESCED_OFFSET_ATTRIBUTE, true);
            }

            $chain = $chain->var;
        }

        $root_expr = $left_expr;

        while ($root_expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $root_expr instanceof PhpParser\Node\Expr\PropertyFetch
        ) {
            $root_expr = $root_expr->var;
        }

        // isset() only takes a variable, or an item or a property of one, of a static property or of a constant: any
        // other expression (a call, a constant itself, a literal, an operation, an assignment, ...) is evaluated once
        // into a temporary variable
        $has_call_root = !$root_expr instanceof PhpParser\Node\Expr\Variable
            && !$root_expr instanceof PhpParser\Node\Expr\StaticPropertyFetch
            && !(($root_expr instanceof PhpParser\Node\Expr\ClassConstFetch
                    || $root_expr instanceof PhpParser\Node\Expr\ConstFetch)
                && $root_expr !== $left_expr);

        $has_untracked_offset = !$has_call_root
            && $left_expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            && ExpressionIdentifier::getExtendedVarId(
                $left_expr,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            ) === null;

        // `??=` creates the offsets it reads: a missing one is not a value isset() could narrow
        $is_offset_assignment = $left_expr instanceof PhpParser\Node\Expr\ArrayDimFetch
            && $left_expr->getAttribute('coalesceAssignmentTarget') === true;

        if ($has_call_root || $has_untracked_offset || $is_offset_assignment) {
            // the offset makes it unique; issue messages show the code of the operand ({@see self::getDisplayName()})
            $left_offset = (int) $left_expr->getAttribute('startFilePos');
            $left_var_id = self::TEMPORARY_VAR_PREFIX . $left_offset;
            self::$operand_names[$statements_analyzer->getFilePath()][$left_offset] = self::printOperand($left_expr);

            // the left operand is evaluated unconditionally, so what it assigns (and the clauses and the types of
            // properties and offsets that an assignment drops) belongs to the real context
            $was_inside_isset = $context->inside_isset;
            $was_inside_general_use = $context->inside_general_use;
            // `??` gives isset semantics only to the fetch chain above the root, a nullsafe fetch included, and to the
            // variable a nullsafe call at the root is made on (`$a?->b() ?? 1` doesn't warn when `$a` is undefined)
            $fetch_root = $left_expr;

            while ($fetch_root instanceof PhpParser\Node\Expr\ArrayDimFetch
                || $fetch_root instanceof PhpParser\Node\Expr\PropertyFetch
                || $fetch_root instanceof PhpParser\Node\Expr\NullsafePropertyFetch
            ) {
                $fetch_root = $fetch_root->var;
            }

            $has_fetch_chain = $fetch_root !== $left_expr;
            NullsafeAnalyzer::markIssetChain($left_expr);
            $context->inside_isset = $was_inside_isset
                || $has_fetch_chain
                || ($fetch_root instanceof PhpParser\Node\Expr\NullsafeMethodCall
                    && $fetch_root->var instanceof PhpParser\Node\Expr\Variable
                    && is_string($fetch_root->var->name));
            // the value of the left operand decides which side is taken
            $context->inside_general_use = true;

            ExpressionAnalyzer::analyze($statements_analyzer, $left_expr, $context);

            $context->inside_isset = $was_inside_isset;
            $context->inside_general_use = $was_inside_general_use;

            if ($has_fetch_chain) {
                $condition_type = $statements_analyzer->node_data->getType($left_expr);
                if ($condition_type) {
                    $condition_type = $condition_type->setPossiblyUndefined(true);
                } else {
                    $condition_type = new Union([new TMixed()], ['possibly_undefined' => true]);
                }
            } else {
                $condition_type = $statements_analyzer->node_data->getType($left_expr) ?? Type::getMixed();
            }

            $context->vars_in_scope[$left_var_id] = $condition_type;

            $left_expr = new VirtualVariable(
                substr($left_var_id, 1),
                $left_expr->getAttributes(),
            );
        }

        $left_operand_var_id = ExpressionIdentifier::getExtendedVarId(
            $left_expr,
            $statements_analyzer->getFQCLN(),
            $statements_analyzer,
        );
        // a property may be uninitialized whatever its type says
        $left_operand_type = $left_operand_var_id !== null && strpbrk($left_operand_var_id, '->:') === false
            ? $context->vars_in_scope[$left_operand_var_id] ?? null
            : null;

        $ternary = new VirtualTernary(
            new VirtualIsset(
                [$left_expr],
                $stmt->left->getAttributes(),
            ),
            $left_expr,
            $stmt->right,
            $stmt->getAttributes(),
        );

        // the right operand is read normally even in isset mode: `($a ?? $b->c)->d ?? 1` warns for a null `$b`
        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = false;

        ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $context);

        $context->inside_isset = $was_inside_isset;

        $ternary_type = $statements_analyzer->node_data->getType($ternary) ?? Type::getMixed();

        // the left side is only the result when it isn't null, even when isset() can't narrow it (ArrayAccess)
        $left_type = $statements_analyzer->node_data->getType($left_expr);
        $right_type = $statements_analyzer->node_data->getType($stmt->right);
        if ($left_type && $right_type && $left_type->isNullable() && !$left_type->isNull()) {
            $left_not_null = $left_type->getBuilder();
            $left_not_null->removeType('null');
            $ternary_type = Type::combineUnionTypes($left_not_null->freeze(), $right_type);
        }

        // a left side known to be set and not null is the result: the right side is never evaluated
        if ($left_type
            && $left_operand_type
            && !$left_operand_type->possibly_undefined
            && !$left_operand_type->possibly_undefined_from_try
            && !$left_operand_type->possibly_missing_offset
            && !Reconciler::mayHoldNull($left_operand_type)
        ) {
            $ternary_type = $left_type;
        }

        $statements_analyzer->node_data->setType($stmt, $ternary_type);

        // `$a ?? throw …` ends unless $a is set, so it is set afterwards
        if ($stmt->right instanceof PhpParser\Node\Expr\Throw_) {
            $coalesced_var_id = ExpressionIdentifier::getExtendedVarId(
                $stmt->left,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($coalesced_var_id !== null && isset($context->vars_in_scope[$coalesced_var_id])) {
                $changed_var_ids = [];

                [$context->vars_in_scope, $context->references_in_scope] = Reconciler::reconcileKeyedTypes(
                    [$coalesced_var_id => [[new IsIsset()]]],
                    [],
                    $context->vars_in_scope,
                    $context->references_in_scope,
                    $changed_var_ids,
                    [],
                    $statements_analyzer,
                    [],
                    $context->inside_loop,
                );

                foreach ($changed_var_ids as $changed_var_id => $_) {
                    // narrowed, not written: the enclosing scopes keep their clauses about it
                    $context->clauses = Context::filterClauses(
                        $changed_var_id,
                        $context->clauses,
                        value_changed: false,
                    );
                }
            }
        }

        return true;
    }
}
