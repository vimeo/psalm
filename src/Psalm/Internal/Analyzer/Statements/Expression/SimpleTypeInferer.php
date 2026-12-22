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
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\StatementsSource;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Union;
use ReflectionProperty;

use function count;
use function is_string;
use function strtolower;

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
            $statements_analyzer->codebase,
            $statements_analyzer->node_data,
            $stmt,
            $statements_analyzer->getAliases(),
            $statements_analyzer,
        );

        if ($type === null && $stmt instanceof PhpParser\Node\Expr\ConstFetch) {
            $type = ConstFetchAnalyzer::getFetchedConstType($statements_analyzer, $stmt, $context);
        }

        return $type;
    }

    /**
     * The type of an argument that is not analysed yet, as in a params provider (#8905): what
     * {@see self::inferWithConstFallback()} gives or, if none, the type in scope of the variable it is
     */
    public static function inferArgType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        ?Context $context,
    ): ?Union {
        $type = self::inferWithConstFallback($statements_analyzer, $stmt, $context);

        if ($type !== null || $context === null) {
            return $type;
        }

        $var_id = ExpressionIdentifier::getExtendedVarId($stmt, null, $statements_analyzer);

        return $var_id !== null ? $context->vars_in_scope[$var_id] ?? null : null;
    }

    /**
     * @param   ?array<string, ClassConstantStorage> $existing_class_constants
     */
    public static function infer(
        Codebase $codebase,
        NodeDataProvider $nodes,
        PhpParser\Node\Expr $stmt,
        Aliases $aliases,
        ?FileSource $file_source = null,
        ?array $existing_class_constants = null,
        ?string $fq_classlike_name = null,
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
                );
                $right = self::infer(
                    $codebase,
                    $nodes,
                    $stmt->right,
                    $aliases,
                    $file_source,
                    $existing_class_constants,
                    $fq_classlike_name,
                );

                if ($left
                    && $right
                ) {
                    if ($left->isSingleStringLiteral()
                        && $right->isSingleStringLiteral()
                    ) {
                        $result = $left->getSingleStringLiteral()->value . $right->getSingleStringLiteral()->value;

                        return Type::getString($result);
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
                    ),
                    self::infer(
                        $codebase,
                        $nodes,
                        $stmt->right,
                        $aliases,
                        $file_source,
                        $existing_class_constants,
                        $fq_classlike_name,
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
            );

            if (!$stmt_left_type
                && $file_source instanceof StatementsAnalyzer
                && $stmt->left instanceof PhpParser\Node\Expr\ConstFetch) {
                $stmt_left_type = ConstFetchAnalyzer::getFetchedConstType($file_source, $stmt->left, null);
            }

            $stmt_right_type = self::infer(
                $codebase,
                $nodes,
                $stmt->right,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
            );

            if (!$stmt_right_type
                && $file_source instanceof StatementsAnalyzer
                && $stmt->right instanceof PhpParser\Node\Expr\ConstFetch) {
                $stmt_right_type = ConstFetchAnalyzer::getFetchedConstType($file_source, $stmt->right, null);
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
            );

            if ($stmt_expr_type === null) {
                return null;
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
            );

            return $stmt_expr_type === null ? null : CastAnalyzer::getBoolCastType($stmt_expr_type, true);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Ternary) {
            $cond_type = self::infer(
                $codebase,
                $nodes,
                $stmt->cond,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
            );

            // an unknown condition is left to ConstantTypeResolver, which takes the branch of a literal one and
            // combines both otherwise, once the constants it names are scanned
            if ($cond_type === null) {
                return null;
            }

            // the value of a short ternary is the condition when it is truthy
            $if_type = $cond_type->isAlwaysFalsy() ? null : ($stmt->if === null
                ? self::getTruthyPart($cond_type)
                : self::infer(
                    $codebase,
                    $nodes,
                    $stmt->if,
                    $aliases,
                    $file_source,
                    $existing_class_constants,
                    $fq_classlike_name,
                ));

            if ($cond_type->isAlwaysTruthy()) {
                return $if_type;
            }

            $else_type = self::infer(
                $codebase,
                $nodes,
                $stmt->else,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
            );

            if ($cond_type->isAlwaysFalsy()) {
                return $else_type;
            }

            return $if_type && $else_type ? Type::combineUnionTypes($if_type, $else_type) : null;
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

            // a relative qualified name is resolved against the current namespace, the global constants don't apply
            if (!$stmt->name->isUnqualified() && !$stmt->name->isFullyQualified()) {
                return null;
            }

            // `use const A\SOME;` makes `SOME` the constant of A, not the global one of that name
            if ($stmt->name->isUnqualified() && isset($aliases->constants[$name])) {
                return null;
            }

            // in a namespace, `SOME` is the constant of the namespace where there is one, as PHP resolves it, and only
            // otherwise the global one: it is resolved once every file is scanned, see ConstantTypeResolver
            if ($stmt->name->isUnqualified()
                && ($aliases->namespace ?? '') !== ''
                && self::isNamespaceConstantDeclared($aliases->namespace . '\\' . $name)
            ) {
                $codebase->scanner->addConstantRead($aliases->namespace . '\\' . $name, null);

                return null;
            }

            // a constant depending on classes, e.g. an enum case, is known once they are, see ReflectorVisitor
            $type = $codebase->getUnresolvedGlobalConstant($name) === null
                ? ConstFetchAnalyzer::getGlobalConstType($codebase, $name)
                : null;

            if (!ConstFetchAnalyzer::isProvidedByPhp($name)) {
                $codebase->scanner->addConstantRead($name, $type);
            }

            return $type;
        }

        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst) {
            return self::getMagicConstType($stmt, $aliases);
        }

        if ($stmt instanceof PhpParser\Node\Expr\ClassConstFetch) {
            $class_name = $stmt->class instanceof PhpParser\Node\Name ? $stmt->class->toString() : null;

            if ($stmt->class instanceof PhpParser\Node\Name
                && $stmt->name instanceof PhpParser\Node\Identifier
                && $class_name !== 'static'
                && $class_name !== 'parent'
                && ($class_name !== 'self' || $fq_classlike_name !== null)
            ) {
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
            );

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
                );

                $dim_type = self::infer(
                    $codebase,
                    $nodes,
                    $stmt->dim,
                    $aliases,
                    $file_source,
                    $existing_class_constants,
                    $fq_classlike_name,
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
            $resolved_class_name = $stmt->class->getAttribute('resolvedName');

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
    ): ?Union {
        if (count($stmt->items) === 0) {
            return Type::getEmptyArray();
        }

        $array_creation_info = new ArrayCreationInfo();

        foreach ($stmt->items as $item) {
            $key_type = $item->key === null ? null : self::infer(
                $codebase,
                $nodes,
                $item->key,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
            );

            $value_type = self::infer(
                $codebase,
                $nodes,
                $item->value,
                $aliases,
                $file_source,
                $existing_class_constants,
                $fq_classlike_name,
            );

            // what can't be inferred is left to ConstantTypeResolver
            if ($value_type === null || ($item->key !== null && $key_type === null)) {
                return null;
            }

            if ($item->unpack
                ? !$array_creation_info->addConstantUnpackedArray($value_type)
                : !$array_creation_info->addConstantItem($codebase, $key_type, $value_type)
            ) {
                return null;
            }
        }

        return $array_creation_info->getConstantArrayType();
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
        }

        return false;
    }

    /**
     * What a condition of this type is when it is truthy
     *
     * @psalm-pure
     */
    public static function getTruthyPart(Union $type): ?Union
    {
        $parts = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic->isFalsy() || $atomic instanceof TNull) {
                continue;
            }

            $parts[] = $atomic instanceof TBool ? new TTrue() : $atomic;
        }

        return $parts === [] ? null : new Union($parts);
    }

    /**
     * The type of a magic constant whatever the class or function it is in
     *
     * @psalm-mutation-free
     */
    public static function getMagicConstType(PhpParser\Node\Scalar\MagicConst $stmt, Aliases $aliases): Union
    {
        return match (true) {
            $stmt instanceof PhpParser\Node\Scalar\MagicConst\Dir,
            $stmt instanceof PhpParser\Node\Scalar\MagicConst\File => new Union([new TNonEmptyString()]),
            $stmt instanceof PhpParser\Node\Scalar\MagicConst\Line => Type::getIntRange(1, null),
            $stmt instanceof PhpParser\Node\Scalar\MagicConst\Namespace_ => Type::getString($aliases->namespace ?? ''),
            default => Type::getString(),
        };
    }
}
