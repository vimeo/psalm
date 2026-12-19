<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use Override;
use PhpParser;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOpAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayOffsetFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\ArraySpread;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayValue;
use Psalm\Internal\Scanner\UnresolvedConstant\ClassConstant;
use Psalm\Internal\Scanner\UnresolvedConstant\Constant;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumNameFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumValueFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\KeyValuePair;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Internal\Scanner\UnresolvedConstant\TooDeepExpression;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedAdditionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseAnd;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseOr;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseXor;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedComparison;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedConcatOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedDivisionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedExpression;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedMultiplicationOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedShiftLeft;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedShiftRight;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedSubtractionOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedTernary;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Storage\ClassConstantStorage;
use Psalm\Type;
use ReflectionClass;
use ReflectionFunction;

use function array_merge;
use function array_values;
use function assert;
use function class_exists;
use function count;
use function defined;
use function enum_exists;
use function explode;
use function file_get_contents;
use function function_exists;
use function get_defined_constants;
use function in_array;
use function interface_exists;
use function is_array;
use function ltrim;
use function realpath;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function token_get_all;

use const T_CLASS;
use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_DOUBLE_COLON;
use const T_ENUM;
use const T_INTERFACE;
use const T_NEW;
use const T_STRING;
use const T_TRAIT;
use const T_WHITESPACE;

/**
 * @internal
 */
final class ExpressionResolver
{
    /**
     * The kind of symbol each existence check guards
     */
    private const EXISTS_FUNCTION_KINDS = [
        'class_exists' => 'class',
        'interface_exists' => 'interface',
        'enum_exists' => 'enum',
    ];

    /**
     * While a file is scanned, the value of an expression reading a constant whose value is not known yet is left as
     * it is written, to be inferred when it is read: the storage of the file is cached for its own contents, and the
     * file declaring the constant may not be scanned yet. Those are the global constants that files declare (PHP
     * defines the others), and the class constants of another class, or of the class being scanned not inferred so
     * far.
     *
     * @param ?array<string, ClassConstantStorage> $known_constants the constants of the class being scanned so far;
     *        null where the class constants an expression reads are left to their own resolution
     */
    public static function getUnresolvedExpression(
        PhpParser\Node\Expr $expr,
        Aliases $aliases,
        ?string $fq_classlike_name,
        ?string $parent_fq_class_name,
        ?array $known_constants,
    ): ?UnresolvedExpression {
        $config = Config::getInstance();

        $reads_unknown_constant = (new NodeFinder())->findFirst(
            $expr,
            static function (PhpParser\Node $node) use ($config, $aliases, $fq_classlike_name, $known_constants): bool {
                if ($node instanceof PhpParser\Node\Expr\ConstFetch) {
                    $name = ltrim($node->name->toString(), '\\');

                    return !in_array(strtolower($name), ['true', 'false', 'null'], true)
                        && !$config->isConstantOfPhp($name);
                }

                if ($known_constants === null
                    || !$node instanceof PhpParser\Node\Expr\ClassConstFetch
                    || !$node->class instanceof PhpParser\Node\Name
                    || !$node->name instanceof PhpParser\Node\Identifier
                    || strtolower($node->name->name) === 'class'
                ) {
                    return false;
                }

                $is_own = $node->class->getParts() === ['self']
                    || ($fq_classlike_name !== null
                        && !$node->class->isSpecialClassName()
                        && strtolower(ClassLikeAnalyzer::getFQCLNFromNameObject($node->class, $aliases))
                            === strtolower($fq_classlike_name));

                return !$is_own || ($known_constants[$node->name->name]->type ?? null) === null;
            },
        );

        if ($reads_unknown_constant === null
            // the storage would hold the expression, which nests too deep to serialize
            || StatementsProvider::isNestedDeeperThan([$expr], self::MAX_NESTING)
        ) {
            return null;
        }

        $visitor = new class ($aliases) extends NodeVisitorAbstract {
            public function __construct(private readonly Aliases $aliases)
            {
            }

            #[Override]
            public function enterNode(PhpParser\Node $node): PhpParser\Node
            {
                $node = clone $node;
                $node->setAttributes([]);

                // the expression is inferred without the aliases of its file
                if (($node instanceof PhpParser\Node\Expr\ClassConstFetch || $node instanceof PhpParser\Node\Expr\New_)
                    && $node->class instanceof PhpParser\Node\Name
                    && !$node->class->isSpecialClassName()
                ) {
                    $node->class = new PhpParser\Node\Name\FullyQualified(
                        ClassLikeAnalyzer::getFQCLNFromNameObject($node->class, $this->aliases),
                    );
                }

                // an unqualified name that `use const` doesn't import is resolved in the namespace, then globally
                if ($node instanceof PhpParser\Node\Expr\ConstFetch && !$node->name->isFullyQualified()) {
                    $name = $node->name->toString();

                    if ($node->name instanceof PhpParser\Node\Name\Relative) {
                        // `namespace\SOME` names a constant of the current namespace, and `use const` doesn't apply
                        $node->name = new PhpParser\Node\Name\FullyQualified(
                            Type::getFQCLNFromString($node->name->toCodeString(), $this->aliases),
                        );
                    } elseif (isset($this->aliases->constants[$name])) {
                        $node->name = new PhpParser\Node\Name\FullyQualified($this->aliases->constants[$name]);
                    } elseif ($node->name->isQualified()) {
                        $node->name = new PhpParser\Node\Name\FullyQualified(
                            Type::getFQCLNFromString($name, $this->aliases),
                        );
                    }
                }

                return $node;
            }
        };

        $traverser = new NodeTraverser($visitor);
        $stripped_expr = $traverser->traverse([$expr])[0] ?? null;
        assert($stripped_expr instanceof PhpParser\Node\Expr);

        return new UnresolvedExpression(
            $stripped_expr,
            $aliases->namespace,
            $fq_classlike_name,
            self::getUnresolvedClassConstExpr($expr, $aliases, $fq_classlike_name, $parent_fq_class_name),
        );
    }

    /**
     * The storages hold the resolved expressions, and serializing deeper ones can exhaust the stack (#11967)
     */
    public const MAX_NESTING = 256;

    /** How many calls of getUnresolvedClassConstExpr() are running, one in another */
    private static int $nesting = 0;

    /**
     * @return UnresolvedConstantComponent|null null if the expression can't be expressed
     */
    public static function getUnresolvedClassConstExpr(
        PhpParser\Node\Expr $stmt,
        Aliases $aliases,
        ?string $fq_classlike_name,
        ?string $parent_fq_class_name = null,
    ): ?UnresolvedConstantComponent {
        if (self::$nesting === self::MAX_NESTING) {
            return new TooDeepExpression();
        }

        self::$nesting++;

        try {
            return self::resolveConstExpr($stmt, $aliases, $fq_classlike_name, $parent_fq_class_name);
        } finally {
            self::$nesting--;
        }
    }

    private static function resolveConstExpr(
        PhpParser\Node\Expr $stmt,
        Aliases $aliases,
        ?string $fq_classlike_name,
        ?string $parent_fq_class_name,
    ): ?UnresolvedConstantComponent {
        if ($stmt instanceof PhpParser\Node\Expr\BinaryOp) {
            $left = self::getUnresolvedClassConstExpr(
                $stmt->left,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            $right = self::getUnresolvedClassConstExpr(
                $stmt->right,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            if (!$left || !$right) {
                return null;
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Plus) {
                return new UnresolvedAdditionOp($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Minus) {
                return new UnresolvedSubtractionOp($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Mul) {
                return new UnresolvedMultiplicationOp($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Div) {
                return new UnresolvedDivisionOp($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
                return new UnresolvedConcatOp($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseOr) {
                return new UnresolvedBitwiseOr($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseXor) {
                return new UnresolvedBitwiseXor($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\BitwiseAnd) {
                return new UnresolvedBitwiseAnd($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\ShiftLeft) {
                return new UnresolvedShiftLeft($left, $right);
            }

            if ($stmt instanceof PhpParser\Node\Expr\BinaryOp\ShiftRight) {
                return new UnresolvedShiftRight($left, $right);
            }

            if (BinaryOpAnalyzer::isComparison($stmt)) {
                return new UnresolvedComparison($left, $right, $stmt::class);
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\Ternary) {
            $cond = self::getUnresolvedClassConstExpr(
                $stmt->cond,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            $if = null;

            if ($stmt->if) {
                $if = self::getUnresolvedClassConstExpr(
                    $stmt->if,
                    $aliases,
                    $fq_classlike_name,
                    $parent_fq_class_name,
                );

                if ($if === null) {
                    $if = false;
                }
            }

            $else = self::getUnresolvedClassConstExpr(
                $stmt->else,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            if ($cond && $else && $if !== false) {
                return new UnresolvedTernary($cond, $if, $else);
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\ConstFetch) {
            $name_lc = $stmt->name->toLowerString();
            if ($name_lc === 'false') {
                return new ScalarValue(false);
            }

            if ($name_lc === 'true') {
                return new ScalarValue(true);
            }

            if ($name_lc === 'null') {
                return new ScalarValue(null);
            }

            if ($name_lc === '__namespace__') {
                return new ScalarValue($aliases->namespace);
            }

            // `use const A\SOME;` makes the unqualified `SOME` the constant of A, whatever PHP constant it shadows
            if ($stmt->name->isUnqualified() && isset($aliases->constants[$stmt->name->getFirst()])) {
                return new Constant($aliases->constants[$stmt->name->getFirst()], true, $aliases->namespace ?? '');
            }

            // `namespace\SOME` names a constant of the current namespace, and `use const` doesn't apply to it
            if ($stmt->name instanceof PhpParser\Node\Name\Relative) {
                return new Constant(
                    Type::getFQCLNFromString($stmt->name->toCodeString(), $aliases),
                    true,
                    $aliases->namespace ?? '',
                );
            }

            // a qualified name is resolved with the imports of the file declaring it, as PHP does
            if ($stmt->name->isQualified()) {
                return new Constant(
                    Type::getFQCLNFromString($stmt->name->toString(), $aliases),
                    true,
                    $aliases->namespace ?? '',
                );
            }

            return new Constant(
                $stmt->name->toString(),
                $stmt->name instanceof PhpParser\Node\Name\FullyQualified,
                $aliases->namespace ?? '',
            );
        }

        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Namespace_) {
            return new ScalarValue($aliases->namespace);
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch && $stmt->dim) {
            $left = self::getUnresolvedClassConstExpr(
                $stmt->var,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            $right = self::getUnresolvedClassConstExpr(
                $stmt->dim,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            if ($left && $right) {
                return new ArrayOffsetFetch($left, $right);
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\ClassConstFetch) {
            if ($stmt->class instanceof PhpParser\Node\Name
                && $stmt->name instanceof PhpParser\Node\Identifier
            ) {
                $const_fq_class_name = self::resolveClassName(
                    $stmt->class,
                    $aliases,
                    $fq_classlike_name,
                    $parent_fq_class_name,
                );

                if ($const_fq_class_name === null) {
                    return null;
                }

                return new ClassConstant($const_fq_class_name, $stmt->name->name);
            }

            return null;
        }

        if ($stmt instanceof PhpParser\Node\Scalar\String_
            || $stmt instanceof PhpParser\Node\Scalar\Int_
            || $stmt instanceof PhpParser\Node\Scalar\Float_
        ) {
            return new ScalarValue($stmt->value);
        }

        if ($stmt instanceof PhpParser\Node\Expr\UnaryPlus) {
            $right = self::getUnresolvedClassConstExpr(
                $stmt->expr,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            if (!$right) {
                return null;
            }

            return new UnresolvedAdditionOp(
                new ScalarValue(0),
                $right,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\UnaryMinus) {
            $right = self::getUnresolvedClassConstExpr(
                $stmt->expr,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            if (!$right) {
                return null;
            }

            return new UnresolvedSubtractionOp(
                new ScalarValue(0),
                $right,
            );
        }

        if ($stmt instanceof PhpParser\Node\Expr\Array_) {
            $items = [];

            foreach ($stmt->items as $item) {
                if ($item->key) {
                    $item_key_type = self::getUnresolvedClassConstExpr(
                        $item->key,
                        $aliases,
                        $fq_classlike_name,
                        $parent_fq_class_name,
                    );

                    if (!$item_key_type) {
                        return null;
                    }
                } else {
                    $item_key_type = null;
                }

                $item_value_type = self::getUnresolvedClassConstExpr(
                    $item->value,
                    $aliases,
                    $fq_classlike_name,
                    $parent_fq_class_name,
                );

                if (!$item_value_type) {
                    return null;
                }

                if ($item->unpack) {
                    $items[] = new ArraySpread($item_value_type);
                } else {
                    $items[] = new KeyValuePair($item_key_type, $item_value_type);
                }
            }

            return new ArrayValue($items);
        }

        if ($stmt instanceof PhpParser\Node\Expr\PropertyFetch
            && $stmt->var instanceof PhpParser\Node\Expr\ClassConstFetch
            && $stmt->var->class instanceof PhpParser\Node\Name
            && $stmt->var->name instanceof PhpParser\Node\Identifier
            && $stmt->name instanceof PhpParser\Node\Identifier
            && in_array($stmt->name->name, ['name', 'value'], true)
        ) {
            $enum_fq_class_name = self::resolveClassName(
                $stmt->var->class,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            if ($enum_fq_class_name === null) {
                return null;
            }

            if ($stmt->name->name === 'value') {
                return new EnumValueFetch($enum_fq_class_name, $stmt->var->name->name);
            } else /*if ($stmt->name->name === 'name')*/ {
                return new EnumNameFetch($enum_fq_class_name, $stmt->var->name->name);
            }
        }

        return null;
    }

    /**
     * The class the name stands for, null when it is not known before the analysis
     */
    private static function resolveClassName(
        PhpParser\Node\Name $name,
        Aliases $aliases,
        ?string $fq_classlike_name,
        ?string $parent_fq_class_name,
    ): ?string {
        return match ($name->toString()) {
            'static' => null,
            'self' => $fq_classlike_name,
            'parent' => $parent_fq_class_name,
            default => ClassLikeAnalyzer::getFQCLNFromNameObject($name, $aliases),
        };
    }

    /**
     * @param array<lowercase-string, 'class'|'interface'|'enum'> $declared_classlikes what the file being scanned
     *      has declared before the condition, outside of any statement that may not run
     */
    public static function enterConditional(
        Codebase $codebase,
        string $file_path,
        PhpParser\Node\Expr $expr,
        array $declared_classlikes = [],
    ): ?bool {
        if ($expr instanceof PhpParser\Node\Expr\BooleanNot) {
            $enter_negated = self::enterConditional($codebase, $file_path, $expr->expr, $declared_classlikes);

            return $enter_negated === null ? null : !$enter_negated;
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            $enter_conditional_left = self::enterConditional(
                $codebase,
                $file_path,
                $expr->left,
                $declared_classlikes,
            );
            $enter_conditional_right = self::enterConditional(
                $codebase,
                $file_path,
                $expr->right,
                $declared_classlikes,
            );

            if ($enter_conditional_left === false || $enter_conditional_right === false) {
                return false;
            }

            return $enter_conditional_left === true && $enter_conditional_right === true ? true : null;
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            $enter_conditional_left = self::enterConditional(
                $codebase,
                $file_path,
                $expr->left,
                $declared_classlikes,
            );
            $enter_conditional_right = self::enterConditional(
                $codebase,
                $file_path,
                $expr->right,
                $declared_classlikes,
            );

            if ($enter_conditional_left === true || $enter_conditional_right === true) {
                return true;
            }

            return $enter_conditional_left === false && $enter_conditional_right === false ? false : null;
        }

        if ((
                $expr instanceof PhpParser\Node\Expr\BinaryOp\GreaterOrEqual
                || $expr instanceof PhpParser\Node\Expr\BinaryOp\Greater
                || $expr instanceof PhpParser\Node\Expr\BinaryOp\SmallerOrEqual
                || $expr instanceof PhpParser\Node\Expr\BinaryOp\Smaller
            ) && (
                (
                    $expr->left instanceof PhpParser\Node\Expr\ConstFetch
                    && $expr->left->name->getParts() === ['PHP_VERSION_ID']
                    && $expr->right instanceof PhpParser\Node\Scalar\Int_
                ) || (
                    $expr->right instanceof PhpParser\Node\Expr\ConstFetch
                    && $expr->right->name->getParts() === ['PHP_VERSION_ID']
                    && $expr->left instanceof PhpParser\Node\Scalar\Int_
                )
            )
        ) {
            $php_version_id = $codebase->analysis_php_version_id;
            $evaluator = new ConstExprEvaluator(static function (Expr $expr) use ($php_version_id) {
                if ($expr instanceof ConstFetch && $expr->name->getParts() === ['PHP_VERSION_ID']) {
                    return $php_version_id;
                }
                throw new ConstExprEvaluationException('unexpected');
            });
            try {
                return (bool) $evaluator->evaluateSilently($expr);
            } catch (ConstExprEvaluationException) {
                return null;
            }
        }

        if (!$expr instanceof PhpParser\Node\Expr\FuncCall) {
            return null;
        }

        return self::functionEvaluatesToTrue($codebase, $file_path, $expr, $declared_classlikes);
    }

    /**
     * @param array<lowercase-string, 'class'|'interface'|'enum'> $declared_classlikes
     */
    private static function functionEvaluatesToTrue(
        Codebase $codebase,
        string $file_path,
        PhpParser\Node\Expr\FuncCall $function,
        array $declared_classlikes,
    ): ?bool {
        if (!$function->name instanceof PhpParser\Node\Name) {
            return null;
        }

        if ($function->name->getParts() === ['function_exists']
            && isset($function->getArgs()[0])
            && $function->getArgs()[0]->value instanceof PhpParser\Node\Scalar\String_
            && function_exists($function->getArgs()[0]->value->value)
        ) {
            $reflection_function = new ReflectionFunction($function->getArgs()[0]->value->value);

            if ($reflection_function->isInternal()) {
                // a native function the runtime has but the analysed PHP version does not, as
                // guarded by the polyfill of it
                return InternalCallMapHandler::getIntroducingPhpVersionId($reflection_function->getName()) === null;
            }

            return false;
        }

        $kind = self::EXISTS_FUNCTION_KINDS[$function->name->toString()] ?? null;

        if ($kind !== null && isset($function->getArgs()[0])) {
            $string_value = null;

            if ($function->getArgs()[0]->value instanceof PhpParser\Node\Scalar\String_) {
                $string_value = $function->getArgs()[0]->value->value;
            } elseif ($function->getArgs()[0]->value instanceof PhpParser\Node\Expr\ClassConstFetch
                && $function->getArgs()[0]->value->class instanceof PhpParser\Node\Name
                && $function->getArgs()[0]->value->name instanceof PhpParser\Node\Identifier
                && strtolower($function->getArgs()[0]->value->name->name) === 'class'
            ) {
                $string_value = (string) $function->getArgs()[0]->value->class->getAttribute('resolvedName');
            }

            // declared by the file itself before the check, whatever the check guards
            $declared_kind = $declared_classlikes[strtolower(ltrim((string) $string_value, '\\'))] ?? null;

            if ($declared_kind !== null) {
                // class_exists() is also true for enums, but not for interfaces
                return $declared_kind === $kind || ($kind === 'class' && $declared_kind === 'enum');
            }

            return self::isDefinedElsewhere($codebase, $string_value, $file_path, $kind);
        }

        if ($function->name->getParts() === ['defined']
            && isset($function->getArgs()[0])
            && ($class_constant = self::getClassConstantOfDefined($function->getArgs()[0]->value)) !== null
        ) {
            return self::isClassConstantDefinedElsewhere(
                $codebase,
                $class_constant[0],
                $class_constant[1],
                $file_path,
            );
        }

        if ($function->name->getParts() === ['defined']
            && isset($function->getArgs()[0])
            && $function->getArgs()[0]->value instanceof PhpParser\Node\Scalar\String_
        ) {
            $predefined_constants = get_defined_constants(true);
            if (isset($predefined_constants['user'])) {
                unset($predefined_constants['user']);
            }
            $predefined_constants = array_merge(...array_values($predefined_constants));

            return isset($predefined_constants[$function->getArgs()[0]->value->value]);
        }

        return null;
    }

    /**
     * The class-like and the name of the class constant a `defined()` argument names: `'Foo::BAR'`,
     * `Foo::class . '::BAR'`
     *
     * @return array{string, string}|null
     */
    private static function getClassConstantOfDefined(PhpParser\Node\Expr $arg): ?array
    {
        if ($arg instanceof PhpParser\Node\Scalar\String_) {
            $parts = explode('::', $arg->value);

            return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? [$parts[0], $parts[1]] : null;
        }

        if ($arg instanceof PhpParser\Node\Expr\BinaryOp\Concat
            && $arg->left instanceof PhpParser\Node\Expr\ClassConstFetch
            && $arg->left->class instanceof PhpParser\Node\Name
            && $arg->left->name instanceof PhpParser\Node\Identifier
            && strtolower($arg->left->name->name) === 'class'
            && $arg->right instanceof PhpParser\Node\Scalar\String_
            && str_starts_with($arg->right->value, '::')
            && strlen($arg->right->value) > 2
        ) {
            return [(string) $arg->left->class->getAttribute('resolvedName'), substr($arg->right->value, 2)];
        }

        return null;
    }

    /**
     * Whether a class-like declared outside the scanned file has the constant or enum case: what PHP says of a native
     * one, and for one Composer finds a file for, whether the file declares it in the class-like; unknown where the
     * class-like may inherit it. A class Psalm's own process loaded from a library may be another version of it than
     * the project's, so it is not asked.
     */
    private static function isClassConstantDefinedElsewhere(
        Codebase $codebase,
        string $name,
        string $constant_name,
        string $file_path,
    ): ?bool {
        $name = ltrim($name, '\\');

        if ($name === '') {
            return null;
        }

        if ((class_exists($name, false) || interface_exists($name, false) || enum_exists($name, false))
            && (new ReflectionClass($name))->isInternal()
        ) {
            return defined($name . '::' . $constant_name);
        }

        $defining_file = self::getComposerFilePath($codebase, $name);

        if ($defining_file === null) {
            return null;
        }

        if ($defining_file === $file_path) {
            return self::isClassConstantDeclaredEarlierInTheFile($codebase, $name, $constant_name, $file_path);
        }

        return self::fileDeclaresClassConstant($codebase, $defining_file, $name, $constant_name);
    }

    /**
     * For a class-like of the scanned file, whether its declaration already scanned (above the guard) has the constant
     * or enum case: unknown when it comes later, as the guard may be the one around it, or when it may inherit it
     *
     * @psalm-capabilities read-props
     */
    private static function isClassConstantDeclaredEarlierInTheFile(
        Codebase $codebase,
        string $name,
        string $constant_name,
        string $file_path,
    ): ?bool {
        if (!$codebase->classlike_storage_provider->has($name)) {
            return null;
        }

        $storage = $codebase->classlike_storage_provider->get($name);

        if ($storage->location === null || $storage->location->file_path !== $file_path) {
            return null;
        }

        if (isset($storage->constants[$constant_name]) || isset($storage->enum_cases[$constant_name])) {
            return true;
        }

        return $storage->parent_class !== null
            || $storage->direct_class_interfaces
            || $storage->direct_interface_parents
            || $storage->used_traits
            ? null
            : false;
    }

    /**
     * Whether the declarations of the class-like in the file declare the constant or enum case: null when the file has
     * no such declaration, when its declarations disagree, or when one extends, implements or uses another that may
     * declare it
     */
    private static function fileDeclaresClassConstant(
        Codebase $codebase,
        string $file_path,
        string $name,
        string $constant_name,
    ): ?bool {
        $contents = @file_get_contents($file_path);

        if ($contents === false) {
            return null;
        }

        $stmts = StatementsProvider::parseStatements($contents, $codebase->analysis_php_version_id);

        $node_finder = new PhpParser\NodeFinder();
        $declares = null;

        foreach ($stmts as $stmt) {
            $namespace = '';

            if ($stmt instanceof Stmt\Namespace_) {
                $namespace = $stmt->name !== null ? $stmt->name->toString() . '\\' : '';
                $namespace_stmts = $stmt->stmts;
            } else {
                $namespace_stmts = [$stmt];
            }

            foreach ($node_finder->findInstanceOf($namespace_stmts, Stmt\ClassLike::class) as $class_like) {
                if ($class_like->name === null
                    || strtolower($namespace . $class_like->name->name) !== strtolower($name)
                ) {
                    continue;
                }

                $declaration_declares = self::classLikeDeclaresClassConstant($class_like, $constant_name);

                if ($declaration_declares === null || ($declares !== null && $declares !== $declaration_declares)) {
                    return null;
                }

                $declares = $declaration_declares;
            }
        }

        return $declares;
    }

    private static function classLikeDeclaresClassConstant(
        Stmt\ClassLike $class_like,
        string $constant_name,
    ): ?bool {
        foreach ($class_like->stmts as $class_stmt) {
            if ($class_stmt instanceof Stmt\ClassConst) {
                foreach ($class_stmt->consts as $const) {
                    if ($const->name->name === $constant_name) {
                        return true;
                    }
                }
            } elseif ($class_stmt instanceof Stmt\EnumCase && $class_stmt->name->name === $constant_name) {
                return true;
            }
        }

        $may_inherit = $class_like->getTraitUses() !== []
            || ($class_like instanceof Stmt\Class_
                && ($class_like->extends !== null || $class_like->implements !== []))
            || ($class_like instanceof Stmt\Interface_ && $class_like->extends !== [])
            || ($class_like instanceof Stmt\Enum_ && $class_like->implements !== []);

        return $may_inherit ? null : false;
    }

    /**
     * Whether the class, interface or enum is defined by something other than the file being scanned: a symbol
     * Psalm's own process has loaded, or one Composer finds a file for that declares it with the guarded kind.
     * The autoloader is never run, as it would execute the analyzed code (and any `exit` of it).
     *
     * @param 'class'|'interface'|'enum' $kind
     */
    private static function isDefinedElsewhere(
        Codebase $codebase,
        ?string $name,
        string $file_path,
        string $kind,
    ): bool {
        $name = $name === null ? '' : ltrim($name, '\\');

        if ($name === '') {
            return false;
        }

        // class_exists() is also true for enums, but not for interfaces and traits
        if ($kind === 'interface'
            ? interface_exists($name, false)
            : ($kind === 'enum' ? enum_exists($name, false) : class_exists($name, false))
        ) {
            $defining_file = (new ReflectionClass($name))->getFileName();
        } else {
            $defining_file = self::getComposerFilePath($codebase, $name);

            if ($defining_file === null || !self::fileDeclaresKind($defining_file, $name, $kind)) {
                return false;
            }
        }

        if ($defining_file === $file_path) {
            return false;
        }

        $codebase->scanner->queueClassLikeForScanning($name);

        return true;
    }

    /**
     * Composer's path of the file of a class-like, comparable with the path of the scanned file (a PSR-4 lookup gives
     * `vendor/composer/../../src/Foo.php`)
     */
    private static function getComposerFilePath(Codebase $codebase, string $name): ?string
    {
        $file_path = $codebase->config->getComposerFilePathForClassLike($name);

        if ($file_path === false) {
            return null;
        }

        $real_path = realpath($file_path);

        return $real_path !== false ? $real_path : $file_path;
    }

    /**
     * Composer's class map only says which file defines a name, so the declaration keyword is read from the file.
     * A file whose declaration can't be found is taken to match.
     *
     * @param 'class'|'interface'|'enum' $kind
     */
    private static function fileDeclaresKind(string $file_path, string $name, string $kind): bool
    {
        $contents = @file_get_contents($file_path);

        if ($contents === false) {
            return true;
        }

        $short_name = strtolower(($pos = strrpos($name, '\\')) === false ? $name : substr($name, $pos + 1));

        $declaration_tokens = [T_CLASS => 'class', T_INTERFACE => 'interface', T_TRAIT => 'trait', T_ENUM => 'enum'];

        $declared = null;
        $previous = null;
        $keyword = null;

        foreach (token_get_all($contents) as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            if ($keyword !== null) {
                if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === $short_name) {
                    $declared = $keyword;
                    break;
                }

                $keyword = null;
            }

            // `Foo::class` and `new class` are not declarations
            if (is_array($token)
                && isset($declaration_tokens[$token[0]])
                && !($previous !== null && ($previous === T_DOUBLE_COLON || $previous === T_NEW))
            ) {
                $keyword = $declaration_tokens[$token[0]];
            }

            $previous = is_array($token) ? $token[0] : null;
        }

        if ($declared === null) {
            return true;
        }

        return $kind === 'class' ? ($declared === 'class' || $declared === 'enum') : $declared === $kind;
    }
}
