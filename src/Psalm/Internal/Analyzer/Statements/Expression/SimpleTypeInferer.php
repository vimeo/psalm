<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use InvalidArgumentException;
use PhpParser;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\CircularReferenceException;
use Psalm\FileSource;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\LiteralCast;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\StatementsSource;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;
use ReflectionProperty;

use function array_any;
use function count;
use function is_string;
use function strtolower;

use const PHP_INT_MAX;

/**
 * This class takes a statement and return its type by analyzing each part of the statement if necessary
 *
 * @internal
 */
final class SimpleTypeInferer
{
    /**
     * The storages hold the types of constants and default values, and serializing deeper ones can exhaust the stack
     * (#11967)
     */
    private const MAX_ARRAY_NESTING = 128;

    /** How many arrays are being inferred, one in another */
    private static int $array_nesting = 0;

    /**
     * The type {@see self::infer()} gives $stmt or, if none, the type of the constant $stmt fetches
     */
    public static function inferWithConstFallback(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        ?Context $context,
    ): ?Union {
        $type = self::infer(
            $statements_analyzer->getCodebase(),
            $statements_analyzer->node_data,
            $stmt,
            $statements_analyzer->getAliases(),
            $statements_analyzer,
        );

        if ($type === null && $stmt instanceof PhpParser\Node\Expr\ConstFetch) {
            $type = ConstFetchAnalyzer::getConstType($statements_analyzer, $stmt->name->toString(), true, $context);
        }

        return $type;
    }

    /**
     * @param ?array<string, ClassConstantStorage> $existing_class_constants while a file is scanned, the constants
     *        of the class it declares: the constants of other classes, and the global constants that files declare,
     *        are left unresolved then, as the storage of the file is cached for its own contents. Null once the
     *        codebase is scanned.
     */
    public static function infer(
        Codebase $codebase,
        NodeDataProvider $nodes,
        PhpParser\Node\Expr $stmt,
        Aliases $aliases,
        ?FileSource $file_source = null,
        ?array $existing_class_constants = null,
        ?string $fq_classlike_name = null,
        bool $replay_constants = false,
    ): ?Union {
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp) {
            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
                $left = self::infer(
                    $codebase,
                    $nodes,
                    $stmt->left,
                    $aliases,
                    $file_source,
                    $existing_class_constants,
                    $fq_classlike_name,
                    $replay_constants,
                );
                $right = self::infer(
                    $codebase,
                    $nodes,
                    $stmt->right,
                    $aliases,
                    $file_source,
                    $existing_class_constants,
                    $fq_classlike_name,
                    $replay_constants,
                );

                if ($replay_constants && ($left?->isNever() || $right?->isNever())) {
                    return Type::getNever();
                }

                if ($left
                    && $right
                ) {
                    if ($left->isSingleStringLiteral()
                        && $right->isSingleStringLiteral()
                    ) {
                        $result = $left->getSingleStringLiteral()->value . $right->getSingleStringLiteral()->value;

                        return Type::getString($result);
                    }

                    if ($replay_constants && $left->isSingleLiteral() && $right->isSingleLiteral()) {
                        $left_literal = $left->getSingleAtomic();
                        $right_literal = $right->getSingleAtomic();

                        if (($left_literal instanceof TLiteralString
                                || $left_literal instanceof TLiteralInt
                                || $left_literal instanceof TLiteralFloat)
                            && ($right_literal instanceof TLiteralString
                                || $right_literal instanceof TLiteralInt
                                || $right_literal instanceof TLiteralFloat)
                        ) {
                            return Type::getString(
                                LiteralCast::toString($left_literal->value)
                                . LiteralCast::toString($right_literal->value),
                            );
                        }
                    }

                    if ($left->isNonEmptyString()) {
                        return new Union([new TNonEmptyString()]);
                    }

                    if ($right->isNonEmptyString()) {
                        return new Union([new TNonEmptyString()]);
                    }
                }

                return Type::getString();
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
            ) {
                return Type::getBool();
            }

            if (BinaryOpAnalyzer::isComparison($stmt) || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Spaceship) {
                return BinaryOpAnalyzer::getComparisonType(
                    $stmt::class,
                    self::infer(
                        $codebase,
                        $nodes,
                        $stmt->left,
                        $aliases,
                        $file_source,
                        $existing_class_constants,
                        $fq_classlike_name,
                        $replay_constants,
                    ),
                    self::infer(
                        $codebase,
                        $nodes,
                        $stmt->right,
                        $aliases,
                        $file_source,
                        $existing_class_constants,
                        $fq_classlike_name,
                        $replay_constants,
                    ),
                    $codebase->analysis_php_version_id,
                );
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Coalesce) {
                return null;
            }

            $stmt_left_type = self::infer(
                $codebase,
                $nodes,
                $stmt->left,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            );

            if (!$stmt_left_type
                && $file_source instanceof StatementsAnalyzer
                && $stmt->left instanceof PhpParser\Node\Expr\ConstFetch) {
                $stmt_left_type = ConstFetchAnalyzer::getConstType(
                    $file_source,
                    $stmt->left->name->toString(),
                    true,
                    null,
                );
            }

            $stmt_right_type = self::infer(
                $codebase,
                $nodes,
                $stmt->right,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            );

            if (!$stmt_right_type
                && $file_source instanceof StatementsAnalyzer
                && $stmt->right instanceof PhpParser\Node\Expr\ConstFetch) {
                $stmt_right_type = ConstFetchAnalyzer::getConstType(
                    $file_source,
                    $stmt->right->name->toString(),
                    true,
                    null,
                );
            }

            if ($replay_constants && ($stmt_left_type?->isNever() || $stmt_right_type?->isNever())) {
                return Type::getNever();
            }

            if (!$stmt_left_type || !$stmt_right_type) {
                return null;
            }

            $nodes->setType(
                $stmt->left,
                $stmt_left_type,
            );

            $nodes->setType(
                $stmt->right,
                $stmt_right_type,
            );

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Plus
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Minus
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Mod
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Mul
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\Pow
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr
                || $stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd
            ) {
                ArithmeticOpAnalyzer::analyze(
                    $file_source instanceof StatementsSource ? $file_source : null,
                    $nodes,
                    $stmt->left,
                    $stmt->right,
                    $stmt,
                    $result_type,
                );

                if ($result_type) {
                    return $result_type;
                }

                return null;
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Div
                && ($stmt_left_type->hasInt() || $stmt_left_type->hasFloat())
                && ($stmt_right_type->hasInt() || $stmt_right_type->hasFloat())
            ) {
                if ($replay_constants && $stmt_left_type->isSingleLiteral() && $stmt_right_type->isSingleLiteral()) {
                    $left = $stmt_left_type->getSingleAtomic();
                    $right = $stmt_right_type->getSingleAtomic();

                    if (($left instanceof TLiteralFloat || $left instanceof TLiteralInt)
                        && ($right instanceof TLiteralFloat || $right instanceof TLiteralInt)
                    ) {
                        return ArithmeticOpAnalyzer::arithmeticOperation($stmt, $left->value, $right->value, true);
                    }
                }

                return Type::combineUnionTypes(Type::getFloat(), Type::getInt());
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\BitwiseNot) {
            $stmt_expr_type = self::infer(
                $codebase,
                $nodes,
                $stmt->expr,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            );

            if ($stmt_expr_type === null || ($replay_constants && $stmt_expr_type->isNever())) {
                return $stmt_expr_type;
            }

            $invalidTypes = $stmt_expr_type->getBuilder();
            $invalidTypes->removeType('string');
            $invalidTypes->removeType('int');
            $invalidTypes->removeType('float');

            if (!$invalidTypes->isUnionEmpty()) {
                return null;
            }

            $types = [];
            if ($stmt_expr_type->hasString()) {
                $types[] = Type::getString();
            }
            if ($stmt_expr_type->hasInt() || $stmt_expr_type->hasFloat()) {
                $types[] = Type::getInt();
            }

            return $types ? Type::combineUnionTypeArray($types, null) : null;
        }

        if ($stmt instanceof PhpParser\Node\Expr\BooleanNot) {
            $stmt_expr_type = self::infer(
                $codebase,
                $nodes,
                $stmt->expr,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            );

            if ($stmt_expr_type === null || ($replay_constants && $stmt_expr_type->isNever())) {
                return $stmt_expr_type;
            }

            return CastAnalyzer::getBoolCastType($stmt_expr_type, true);
        }

        if ($stmt instanceof PhpParser\Node\Expr\ConstFetch) {
            $name = $stmt->name->toString();
            $name_lowercase = strtolower($name);
            if ($name_lowercase === 'false') {
                return Type::getFalse();
            }

            if ($name_lowercase === 'true') {
                return Type::getTrue();
            }

            if ($name_lowercase === 'null') {
                return Type::getNull();
            }

            if ($name === '__NAMESPACE__') {
                return Type::getString($aliases->namespace);
            }

            // an expression replayed has its names written as they resolve, but for the namespace of an unqualified one
            if (!$replay_constants) {
                // a relative qualified name is resolved against the current namespace, the global constants don't apply
                if (!$stmt->name->isUnqualified() && !$stmt->name->isFullyQualified()) {
                    return null;
                }

                // `use const A\SOME;` makes `SOME` the constant of A, not the global one of that name
                if ($stmt->name->isUnqualified() && isset($aliases->constants[$name])) {
                    return null;
                }

                // in a namespace, `SOME` is the constant of the namespace where there is one, as PHP resolves it, and
                // only otherwise the global one: it is resolved once every file is scanned, see ConstantTypeResolver
                if ($stmt->name->isUnqualified()
                    && ($aliases->namespace ?? '') !== ''
                    && self::isNamespaceConstantDeclared($aliases->namespace . '\\' . $name)
                ) {
                    return null;
                }
            }

            // while a file is scanned, only PHP's own constants are known, unless a file gives one a value resolved
            // later: those that files declare are read once every file is scanned, see ConstantTypeResolver
            if ($existing_class_constants !== null) {
                return $codebase->config->isConstantOfPhp($name)
                    && $codebase->getUnresolvedGlobalConstant($name) === null
                    ? ConstFetchAnalyzer::getGlobalConstType($codebase, $name, $name)
                    : null;
            }

            if (!$replay_constants && !$codebase->scanner->is_scanning) {
                // a constant depending on classes, e.g. an enum case, is known once they are, see ReflectorVisitor
                return $codebase->getUnresolvedGlobalConstant($name) === null
                    ? ConstFetchAnalyzer::getGlobalConstType($codebase, $name, $name)
                    : null;
            }

            // the constant the name refers to where it is written
            $const_name = $stmt->name->toString();

            if (!$replay_constants) {
                $names = [$name];
            } elseif ($stmt->name instanceof PhpParser\Node\Name\FullyQualified) {
                $names = [$const_name];
            } elseif ($stmt->name->isUnqualified() && $aliases->namespace !== null && $aliases->namespace !== '') {
                $names = [$aliases->namespace . '\\' . $const_name, $const_name];
            } else {
                $names = [Type::getFQCLNFromString($const_name, $aliases)];
            }

            try {
                return ConstantTypeResolver::resolveGlobalConstant(
                    $codebase,
                    $names,
                    $file_source instanceof StatementsAnalyzer ? $file_source : null,
                );
            } catch (CircularReferenceException) {
                return null;
            }
        }

        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Dir
            || $stmt instanceof PhpParser\Node\Scalar\MagicConst\File
        ) {
            return new Union([new TNonEmptyString()]);
        }

        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Line) {
            return Type::getIntRange(1, null);
        }

        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Class_
            || $stmt instanceof PhpParser\Node\Scalar\MagicConst\Method
            || $stmt instanceof PhpParser\Node\Scalar\MagicConst\Trait_
            || $stmt instanceof PhpParser\Node\Scalar\MagicConst\Function_
        ) {
            return Type::getString();
        }

        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Namespace_) {
            return Type::getString($aliases->namespace);
        }

        if ($stmt instanceof PhpParser\Node\Expr\ClassConstFetch) {
            $class_name = $stmt->class instanceof PhpParser\Node\Name ? $stmt->class->toString() : null;

            if ($stmt->class instanceof PhpParser\Node\Name
                && $stmt->name instanceof PhpParser\Node\Identifier
                && $class_name !== 'static'
                && $class_name !== 'parent'
                && ($class_name !== 'self' || $fq_classlike_name !== null)
            ) {
                if (isset($existing_class_constants[$stmt->name->name])
                    && $existing_class_constants[$stmt->name->name]->type
                ) {
                    if ($class_name === 'self') {
                        return $existing_class_constants[$stmt->name->name]->type;
                    }
                }

                if ($class_name === 'self') {
                    $const_fq_class_name = $fq_classlike_name;
                } else {
                    $const_fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameObject(
                        $stmt->class,
                        $aliases,
                    );
                }

                if ($fq_classlike_name !== null
                    && strtolower($const_fq_class_name) === strtolower($fq_classlike_name)
                    && isset($existing_class_constants[$stmt->name->name])
                    && $existing_class_constants[$stmt->name->name]->type
                ) {
                    return $existing_class_constants[$stmt->name->name]->type;
                }

                if (strtolower($stmt->name->name) === 'class') {
                    return Type::getLiteralClassString($const_fq_class_name, true);
                }

                if ($existing_class_constants === null
                    || $existing_class_constants === []
                    && $file_source !== null
                ) {
                    try {
                        $foreign_class_constant = $codebase->classlikes->getClassConstantType(
                            $const_fq_class_name,
                            $stmt->name->name,
                            ReflectionProperty::IS_PRIVATE,
                            $file_source instanceof StatementsAnalyzer ? $file_source : null,
                        );

                        if ($foreign_class_constant) {
                            return $foreign_class_constant;
                        }

                        return null;
                    } catch (InvalidArgumentException | CircularReferenceException) {
                        return null;
                    }
                }
            }

            if ($stmt->name instanceof PhpParser\Node\Identifier && strtolower($stmt->name->name) === 'class') {
                return Type::getClassString();
            }

            return null;
        }

        if ($stmt instanceof PhpParser\Node\Scalar\String_) {
            return Type::getString($stmt->value);
        }

        if ($stmt instanceof PhpParser\Node\Scalar\Int_) {
            return Type::getInt(false, $stmt->value);
        }

        if ($stmt instanceof PhpParser\Node\Scalar\Float_) {
            return Type::getFloat($stmt->value);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Array_) {
            if (self::$array_nesting === self::MAX_ARRAY_NESTING) {
                return Type::getArray();
            }

            self::$array_nesting++;

            try {
                return self::inferArrayType(
                    $codebase,
                    $nodes,
                    $stmt,
                    $aliases,
                    $file_source,
                    $existing_class_constants,
                    $fq_classlike_name,
                    $replay_constants,
                );
            } finally {
                self::$array_nesting--;
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Int_) {
            return Type::getInt();
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Double) {
            return Type::getFloat();
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Bool_) {
            return CastAnalyzer::getBoolCastType(self::infer(
                $codebase,
                $nodes,
                $stmt->expr,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            ));
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\String_) {
            return Type::getString();
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Object_) {
            $operand_type = self::infer(
                $codebase,
                $nodes,
                $stmt->expr,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            );

            if ($replay_constants && $operand_type?->isNever()) {
                return $operand_type;
            }

            return $operand_type ? CastAnalyzer::getObjectCastType($operand_type) : Type::getObject();
        }

        if ($stmt instanceof PhpParser\Node\Expr\Cast\Array_) {
            return Type::getArray();
        }

        if ($stmt instanceof PhpParser\Node\Expr\UnaryMinus || $stmt instanceof PhpParser\Node\Expr\UnaryPlus) {
            $type_to_invert = self::infer(
                $codebase,
                $nodes,
                $stmt->expr,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            );

            if (!$type_to_invert) {
                return null;
            }

            if ($type_to_invert->isMixed()) {
                return Type::getMixed();
            }

            $new_types = [];
            $may_overflow = false;
            foreach ($type_to_invert->getAtomicTypes() as $type_part) {
                UnaryPlusMinusAnalyzer::addResultTypes(
                    $type_part,
                    $stmt instanceof PhpParser\Node\Expr\UnaryMinus,
                    $may_overflow,
                    $new_types,
                );
            }

            // as in UnaryPlusMinusAnalyzer, an operand that may be a float from an overflow stays one
            return new Union(
                $new_types,
                ['from_calculation' => $type_to_invert->from_calculation || $may_overflow],
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            if ($stmt->var instanceof PhpParser\Node\Expr\ClassConstFetch
                && $stmt->dim
            ) {
                $array_type = self::infer(
                    $codebase,
                    $nodes,
                    $stmt->var,
                    $aliases,
                    $file_source,
                    $existing_class_constants,
                    $fq_classlike_name,
                    $replay_constants,
                );

                $dim_type = self::infer(
                    $codebase,
                    $nodes,
                    $stmt->dim,
                    $aliases,
                    $file_source,
                    $existing_class_constants,
                    $fq_classlike_name,
                    $replay_constants,
                );

                if ($array_type !== null && $dim_type !== null) {
                    if ($dim_type->isSingleStringLiteral()) {
                        $dim_value = $dim_type->getSingleStringLiteral()->value;
                    } elseif ($dim_type->isSingleIntLiteral()) {
                        $dim_value = $dim_type->getSingleIntLiteral()->value;
                    } else {
                        return null;
                    }

                    foreach ($array_type->getAtomicTypes() as $array_atomic_type) {
                        if ($array_atomic_type instanceof TKeyedArray) {
                            return $array_atomic_type->properties[$dim_value] ?? null;
                        }
                    }
                }
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\New_) {
            // an expression the scanner left unresolved has no attributes: its class names are qualified instead
            // (ExpressionResolver), and `self`, `static` and `parent` are kept, as the name resolver keeps them
            $resolved_class_name = $stmt->class instanceof PhpParser\Node\Name
                && ($stmt->class instanceof PhpParser\Node\Name\FullyQualified || $stmt->class->isSpecialClassName())
                ? $stmt->class->toString()
                : $stmt->class->getAttribute('resolvedName');

            if (!is_string($resolved_class_name)) {
                return null;
            }

            return new Union([
                new Type\Atomic\TNamedObject($resolved_class_name),
            ]);
        }

        return null;
    }

    /**
     * @param   ?array<string, ClassConstantStorage> $existing_class_constants
     */
    private static function inferArrayType(
        Codebase $codebase,
        NodeDataProvider $nodes,
        PhpParser\Node\Expr\Array_ $stmt,
        Aliases $aliases,
        ?FileSource $file_source = null,
        ?array $existing_class_constants = null,
        ?string $fq_classlike_name = null,
        bool $replay_constants = false,
    ): ?Union {
        if (count($stmt->items) === 0) {
            return Type::getEmptyArray();
        }

        $array_creation_info = new ArrayCreationInfo();

        foreach ($stmt->items as $item) {
            if (!self::handleArrayItem(
                $codebase,
                $nodes,
                $array_creation_info,
                $item,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            )) {
                return null;
            }
        }

        $item_key_type = null;
        if ($array_creation_info->item_key_atomic_types) {
            $item_key_type = TypeCombiner::combine(
                $array_creation_info->item_key_atomic_types,
            );
        }

        $item_value_type = null;
        if ($array_creation_info->item_value_atomic_types) {
            $item_value_type = TypeCombiner::combine(
                $array_creation_info->item_value_atomic_types,
            );
        }

        // if this array looks like an object-like array, let's return that instead
        if ($item_value_type
            && $item_key_type
            && ($item_key_type->hasString() || $item_key_type->hasInt())
            && $array_creation_info->can_create_objectlike
            && $array_creation_info->property_types
        ) {
            $objectlike = TKeyedArray::make(
                $array_creation_info->property_types,
                $array_creation_info->class_strings,
                null,
                $array_creation_info->all_list,
            );
            return new Union([$objectlike]);
        }

        if (!$item_key_type || !$item_value_type) {
            return null;
        }

        if ($array_creation_info->all_list) {
            return $array_creation_info->can_be_empty
                ? Type::getList($item_value_type)
                : Type::getNonEmptyList($item_value_type);
        }

        $array_args = [$item_key_type, $item_value_type];

        return new Union([
            $array_creation_info->can_be_empty ? new TArray($array_args) : new TNonEmptyArray($array_args),
        ]);
    }

    /**
     * @param   ?array<string, ClassConstantStorage> $existing_class_constants
     */
    private static function handleArrayItem(
        Codebase $codebase,
        NodeDataProvider $nodes,
        ArrayCreationInfo $array_creation_info,
        PhpParser\Node\ArrayItem $item,
        Aliases $aliases,
        ?FileSource $file_source = null,
        ?array $existing_class_constants = null,
        ?string $fq_classlike_name = null,
        bool $replay_constants = false,
    ): bool {
        if ($item->unpack) {
            $unpacked_array_type = self::infer(
                $codebase,
                $nodes,
                $item->value,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            );

            if (!$unpacked_array_type) {
                return false;
            }

            return self::handleUnpackedArray($array_creation_info, $unpacked_array_type);
        }

        $array_creation_info->can_be_empty = false;

        $single_item_key_type = null;
        $item_is_list_item = false;
        $item_key_value = null;

        if ($item->key) {
            $single_item_key_type = self::infer(
                $codebase,
                $nodes,
                $item->key,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
                $replay_constants,
            );

            if ($single_item_key_type) {
                $key_type = $single_item_key_type;
                if ($key_type->isNull()) {
                    $key_type = Type::getString('');
                }
                if ($item->key instanceof PhpParser\Node\Scalar\String_
                    && ArrayAnalyzer::getLiteralArrayKeyInt($item->key->value) !== false
                ) {
                    $key_type = Type::getInt(false, (int) $item->key->value);
                }

                $array_creation_info->addItemKeyTypes($key_type);

                if ($key_type->isSingleStringLiteral()) {
                    $item_key_literal_type = $key_type->getSingleStringLiteral();
                    $string_to_int = ArrayAnalyzer::getLiteralArrayKeyInt($item_key_literal_type->value);
                    $item_key_value = $string_to_int === false ? $item_key_literal_type->value : $string_to_int;

                    if (is_string($item_key_value) && $item_key_literal_type instanceof TLiteralClassString) {
                        $array_creation_info->class_strings[$item_key_value] = true;
                    }
                } elseif ($key_type->isSingleIntLiteral()) {
                    $item_key_value = $key_type->getSingleIntLiteral()->value;

                    $item_is_list_item = $array_creation_info->addExplicitIntKey(
                        $item_key_value,
                        $codebase->analysis_php_version_id >= 8_00_00,
                    );
                } elseif (array_any(
                    $key_type->getAtomicTypes(),
                    static fn(Atomic $atomic): bool => !$atomic instanceof TLiteralString
                        || ArrayAnalyzer::getLiteralArrayKeyInt($atomic->value) !== false,
                )) {
                    // a key of unknown value may be an int, which moves the next int key to an unknown one
                    $array_creation_info->int_offset_known = false;
                    $array_creation_info->int_offset_bounded = false;
                }
            }
        } else {
            if ($array_creation_info->int_offset === PHP_INT_MAX) {
                return false;
            }
            $item_is_list_item = true;
            $array_creation_info->int_key_seen = true;
            if ($array_creation_info->int_offset_known) {
                $item_key_value = ++$array_creation_info->int_offset;
                $array_creation_info->item_key_atomic_types[] = new TLiteralInt($item_key_value);
            } else {
                // appended after an unpacked array of unknown length, so at an unknown index
                $array_creation_info->item_key_atomic_types[] = $array_creation_info->getAppendedIntKeyType();
            }
        }

        $single_item_value_type = self::infer(
            $codebase,
            $nodes,
            $item->value,
            $aliases,
            $file_source,
            $existing_class_constants,
            $fq_classlike_name,
            $replay_constants,
        );

        if (!$single_item_value_type) {
            return false;
        }

        $config = $codebase->config;

        $array_creation_info->all_list = $array_creation_info->all_list && $item_is_list_item;

        if ($item->key instanceof PhpParser\Node\Scalar\String_
            || $item->key instanceof PhpParser\Node\Scalar\Int_
            || !$item->key
        ) {
            if ($item_key_value !== null
                && count($array_creation_info->property_types) <= $config->max_shaped_array_size
            ) {
                $array_creation_info->property_types[$item_key_value] = $single_item_value_type;
            } else {
                if ($item_key_value !== null && $array_creation_info->can_create_objectlike) {
                    Perf\Collector::cap('shaped_array.size');
                }

                $array_creation_info->can_create_objectlike = false;
            }
        } else {
            $dim_type = $single_item_key_type;

            if (!$dim_type) {
                return false;
            }

            if (count($dim_type->getAtomicTypes()) > 1
                || $dim_type->hasMixed()
                || count($array_creation_info->property_types) > $config->max_shaped_array_size
            ) {
                if ($array_creation_info->can_create_objectlike
                    && count($array_creation_info->property_types) > $config->max_shaped_array_size
                ) {
                    Perf\Collector::cap('shaped_array.size');
                }

                $array_creation_info->can_create_objectlike = false;
            } else {
                $atomic_type = $dim_type->getSingleAtomic();

                if ($atomic_type instanceof TLiteralInt
                    || $atomic_type instanceof TLiteralString
                ) {
                    if ($atomic_type instanceof TLiteralClassString) {
                        $array_creation_info->class_strings[$atomic_type->value] = true;
                    }

                    $array_creation_info->property_types[$atomic_type->value] = $single_item_value_type;
                } else {
                    $array_creation_info->can_create_objectlike = false;
                }
            }
        }

        $array_creation_info->addItemValueTypes($single_item_value_type);

        return true;
    }

    private static function handleUnpackedArray(
        ArrayCreationInfo $array_creation_info,
        Union $unpacked_array_type,
    ): bool {
        $all_non_empty = true;

        foreach ($unpacked_array_type->getAtomicTypes() as $unpacked_atomic_type) {
            if ($unpacked_atomic_type instanceof TKeyedArray) {
                if (!$unpacked_atomic_type->isNonEmpty()) {
                    $all_non_empty = false;
                }

                [$shape_int_offsets_unknown, $combined_int_value] = $array_creation_info->int_offset_known
                    ? ArrayAnalyzer::getUnpackedShapeIntKeyInfo($unpacked_atomic_type)
                    : [false, null];

                foreach ($unpacked_atomic_type->properties as $key => $property_value) {
                    if (is_string($key)) {
                        $new_offset = $key;
                        $array_creation_info->item_key_atomic_types[] = Type::getAtomicStringFromLiteral($new_offset);
                        $array_creation_info->all_list = false;
                        $array_creation_info->addItemValueTypes($property_value);
                    } else {
                        if ($array_creation_info->int_offset === PHP_INT_MAX) {
                            return false;
                        }
                        $array_creation_info->int_key_seen = true;

                        // an optional item may be missing, or a non-list shape's int keys may have unknown order and
                        // count, so the length is unknown
                        if ($property_value->possibly_undefined || $shape_int_offsets_unknown) {
                            $array_creation_info->int_offset_known = false;
                            $array_creation_info->can_create_objectlike = false;
                        }

                        if (!$array_creation_info->int_offset_known) {
                            $array_creation_info->item_key_atomic_types[] =
                                $array_creation_info->getAppendedIntKeyType();
                            $array_creation_info->addItemValueTypes($property_value);
                            continue;
                        }

                        $new_offset = ++$array_creation_info->int_offset;
                        $array_creation_info->item_key_atomic_types[] = new TLiteralInt($new_offset);
                        $array_creation_info->addItemValueTypes($property_value);
                        $property_value = $combined_int_value ?? $property_value;
                    }

                    $array_creation_info->array_keys[$new_offset] = true;
                    $array_creation_info->property_types[$new_offset] = $property_value;
                }
                if ($unpacked_atomic_type->fallback_params !== null
                    && !$unpacked_atomic_type->fallback_params[0]->isNever()
                ) {
                    $array_creation_info->can_create_objectlike = false;

                    if ($unpacked_atomic_type->fallback_params[0]->hasString()) {
                        $array_creation_info->item_key_atomic_types[] = new TString();
                        $array_creation_info->all_list = false;
                    }

                    if (ArrayAnalyzer::canHoldAnInt($unpacked_atomic_type->fallback_params[0])) {
                        $array_creation_info->item_key_atomic_types[] = new TInt();
                        $array_creation_info->int_offset_known = false;
                        $array_creation_info->int_key_seen = true;
                    }

                    $array_creation_info->addItemValueTypes($unpacked_atomic_type->fallback_params[1]);
                }
            } elseif ($unpacked_atomic_type instanceof TArray) {
                if (!$unpacked_atomic_type instanceof TNonEmptyArray) {
                    $all_non_empty = false;
                }
                if ($unpacked_atomic_type->isEmptyArray()) {
                    continue;
                }
                $array_creation_info->can_create_objectlike = false;

                if ($unpacked_atomic_type->type_params[0]->hasString()) {
                    $array_creation_info->item_key_atomic_types[] = new TString();
                    $array_creation_info->all_list = false;
                }

                if ($unpacked_atomic_type->type_params[0]->hasInt()) {
                    $array_creation_info->item_key_atomic_types[] = new TInt();
                    $array_creation_info->int_offset_known = false;
                    $array_creation_info->int_key_seen = true;
                }

                if (isset($unpacked_atomic_type->type_params[1])) {
                    $array_creation_info->addItemValueTypes($unpacked_atomic_type->type_params[1]);
                } else {
                    $array_creation_info->item_value_atomic_types[] = new TMixed();
                }
            }
        }

        if ($all_non_empty) {
            $array_creation_info->can_be_empty = false;
        }

        return true;
    }

    /**
     * Whether a scanned file declares the namespaced constant
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function isNamespaceConstantDeclared(string $fq_const_name): bool
    {
        foreach (FileStorageProvider::getAll() as $file_storage) {
            if (isset($file_storage->constants[$fq_const_name])
                || isset($file_storage->unresolved_constants[$fq_const_name])
            ) {
                return true;
            }

            foreach ($file_storage->unresolved_defined_constants as [$defined_name]) {
                if ($defined_name === $fq_const_name) {
                    return true;
                }
            }
        }

        return false;
    }
}
