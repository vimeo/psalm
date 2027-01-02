<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayOffsetFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\ArraySpread;
use Psalm\Internal\Scanner\UnresolvedConstant\ArrayValue;
use Psalm\Internal\Scanner\UnresolvedConstant\ClassConstant;
use Psalm\Internal\Scanner\UnresolvedConstant\Constant;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumNameFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\EnumValueFetch;
use Psalm\Internal\Scanner\UnresolvedConstant\InferredType;
use Psalm\Internal\Scanner\UnresolvedConstant\KeyValuePair;
use Psalm\Internal\Scanner\UnresolvedConstant\ScalarValue;
use Psalm\Internal\Scanner\UnresolvedConstant\TooDeepExpression;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBinaryOp;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedBitwiseNot;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedTernary;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Storage\FileStorage;
use ReflectionClass;
use ReflectionFunction;

use function class_exists;
use function count;
use function defined;
use function enum_exists;
use function explode;
use function file_get_contents;
use function function_exists;
use function in_array;
use function intdiv;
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
use function version_compare;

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
     * The storages hold the resolved expressions, and serializing deeper ones can exhaust the stack (#11967)
     */
    public const MAX_NESTING = 256;

    /** How many calls of getUnresolvedClassConstExpr() are running, one in another */
    private static int $nesting = 0;

    /**
     * A constant expression is resolved where it is read: the file declaring it depends on the classes whose
     * constants it reads
     */
    public static function registerConstantExpressionDependencies(
        Expr $expr,
        Aliases $aliases,
        FileStorage $file_storage,
    ): void {
        if (self::hasNoSubExpression($expr)) {
            return;
        }

        foreach ((new NodeFinder())->findInstanceOf($expr, Expr\ClassConstFetch::class) as $fetch) {
            if (!$fetch->class instanceof PhpParser\Node\Name
                || $fetch->class->isSpecialClassName()
                || ($fetch->name instanceof PhpParser\Node\Identifier && strtolower($fetch->name->name) === 'class')
            ) {
                continue;
            }

            $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameObject($fetch->class, $aliases);
            $file_storage->classlikes_used_in_declarations[strtolower($fq_class_name)] = $fq_class_name;
        }
    }

    /**
     * Most defaults and constant values are a literal or a constant, which a search of the expression can skip
     *
     * @psalm-pure
     */
    public static function hasNoSubExpression(Expr $expr): bool
    {
        return ($expr instanceof PhpParser\Node\Scalar && !$expr instanceof PhpParser\Node\Scalar\InterpolatedString)
            || $expr instanceof ConstFetch;
    }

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
        $resolve = static fn(Expr $expr): ?UnresolvedConstantComponent => self::getUnresolvedClassConstExpr(
            $expr,
            $aliases,
            $fq_classlike_name,
            $parent_fq_class_name,
        );

        if ($stmt instanceof Expr\BinaryOp) {
            $left = $resolve($stmt->left);
            $right = $resolve($stmt->right);

            if (!$left || !$right) {
                return null;
            }

            // `$a && $b` is `$a ? (bool) $b : false`, and `$a || $b` is `$a ? true : (bool) $b`
            if ($stmt instanceof Expr\BinaryOp\BooleanAnd || $stmt instanceof Expr\BinaryOp\LogicalAnd) {
                return new UnresolvedTernary($left, self::castToBool($right), new ScalarValue(false));
            }

            if ($stmt instanceof Expr\BinaryOp\BooleanOr || $stmt instanceof Expr\BinaryOp\LogicalOr) {
                return new UnresolvedTernary($left, new ScalarValue(true), self::castToBool($right));
            }

            return new UnresolvedBinaryOp($left, $right, $stmt::class);
        }

        if ($stmt instanceof Expr\Ternary) {
            $cond = $resolve($stmt->cond);
            $if = $stmt->if ? $resolve($stmt->if) : null;
            $else = $resolve($stmt->else);

            return $cond && $else && ($if || !$stmt->if) ? new UnresolvedTernary($cond, $if, $else) : null;
        }

        if ($stmt instanceof ConstFetch) {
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

            [$fq_const_name, $fallback_const_name] = ConstFetchAnalyzer::resolveName($stmt->name, $aliases);

            return new Constant(
                $fallback_const_name ?? $fq_const_name,
                $fallback_const_name === null,
                $aliases->namespace ?? '',
            );
        }

        if ($stmt instanceof PhpParser\Node\Scalar\MagicConst) {
            return new InferredType(SimpleTypeInferer::getMagicConstType($stmt, $aliases));
        }

        if ($stmt instanceof Expr\ArrayDimFetch && $stmt->dim) {
            $array = $resolve($stmt->var);
            $offset = $resolve($stmt->dim);

            return $array && $offset ? new ArrayOffsetFetch($array, $offset) : null;
        }

        if ($stmt instanceof Expr\ClassConstFetch
            && $stmt->class instanceof PhpParser\Node\Name
            && $stmt->name instanceof PhpParser\Node\Identifier
        ) {
            $const_fq_class_name = self::resolveClassName(
                $stmt->class,
                $aliases,
                $fq_classlike_name,
                $parent_fq_class_name,
            );

            return $const_fq_class_name === null
                ? null
                : new ClassConstant($const_fq_class_name, $stmt->name->name, $stmt->class->toString() === 'self');
        }

        if ($stmt instanceof PhpParser\Node\Scalar\String_
            || $stmt instanceof PhpParser\Node\Scalar\Int_
            || $stmt instanceof PhpParser\Node\Scalar\Float_
        ) {
            return new ScalarValue($stmt->value);
        }

        if ($stmt instanceof Expr\UnaryPlus
            || $stmt instanceof Expr\UnaryMinus
            || $stmt instanceof Expr\BitwiseNot
            || $stmt instanceof Expr\BooleanNot
        ) {
            $operand = $resolve($stmt->expr);

            if (!$operand) {
                return null;
            }

            return match (true) {
                $stmt instanceof Expr\UnaryPlus
                    => new UnresolvedBinaryOp(new ScalarValue(0), $operand, Expr\BinaryOp\Plus::class),
                $stmt instanceof Expr\UnaryMinus
                    => new UnresolvedBinaryOp(new ScalarValue(0), $operand, Expr\BinaryOp\Minus::class),
                $stmt instanceof Expr\BitwiseNot => new UnresolvedBitwiseNot($operand),
                default => new UnresolvedTernary($operand, new ScalarValue(false), new ScalarValue(true)),
            };
        }

        if ($stmt instanceof Expr\Array_) {
            $items = [];

            foreach ($stmt->items as $item) {
                $key = $item->key ? $resolve($item->key) : null;
                $value = $resolve($item->value);

                if (!$value || ($item->key && !$key)) {
                    return null;
                }

                $items[] = $item->unpack ? new ArraySpread($value) : new KeyValuePair($key, $value);
            }

            return new ArrayValue($items);
        }

        if ($stmt instanceof Expr\PropertyFetch
            && $stmt->var instanceof Expr\ClassConstFetch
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

            return $stmt->name->name === 'value'
                ? new EnumValueFetch($enum_fq_class_name, $stmt->var->name->name)
                : new EnumNameFetch($enum_fq_class_name, $stmt->var->name->name);
        }

        return null;
    }

    /**
     * The expression of a trait constant as the class using the trait evaluates it
     *
     * @psalm-pure
     */
    public static function replaceSelf(
        UnresolvedConstantComponent $c,
        string $fq_class_name,
    ): UnresolvedConstantComponent {
        if ($c instanceof ArrayValue) {
            $entries = [];

            foreach ($c->entries as $entry) {
                $entries[] = $entry instanceof ArraySpread
                    ? new ArraySpread(self::replaceSelf($entry->array, $fq_class_name))
                    : new KeyValuePair(
                        $entry->key ? self::replaceSelf($entry->key, $fq_class_name) : null,
                        self::replaceSelf($entry->value, $fq_class_name),
                    );
            }

            return new ArrayValue($entries);
        }

        return match (true) {
            $c instanceof ClassConstant && $c->is_self => new ClassConstant($fq_class_name, $c->name, true),
            $c instanceof ArrayOffsetFetch => new ArrayOffsetFetch(
                self::replaceSelf($c->array, $fq_class_name),
                self::replaceSelf($c->offset, $fq_class_name),
            ),
            $c instanceof UnresolvedBinaryOp => new UnresolvedBinaryOp(
                self::replaceSelf($c->left, $fq_class_name),
                self::replaceSelf($c->right, $fq_class_name),
                $c->operator,
            ),
            $c instanceof UnresolvedBitwiseNot => new UnresolvedBitwiseNot(
                self::replaceSelf($c->operand, $fq_class_name),
            ),
            $c instanceof UnresolvedTernary => new UnresolvedTernary(
                self::replaceSelf($c->cond, $fq_class_name),
                $c->if ? self::replaceSelf($c->if, $fq_class_name) : null,
                self::replaceSelf($c->else, $fq_class_name),
            ),
            default => $c,
        };
    }

    /** @psalm-pure */
    private static function castToBool(UnresolvedConstantComponent $component): UnresolvedTernary
    {
        return new UnresolvedTernary($component, new ScalarValue(true), new ScalarValue(false));
    }

    /**
     * The class the name stands for, null when it is not known before the analysis
     *
     * @psalm-capabilities read-props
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

            // as PHP does: the right side may check a class that keeps the file out of the cache
            if ($enter_conditional_left === false) {
                return false;
            }

            $enter_conditional_right = self::enterConditional(
                $codebase,
                $file_path,
                $expr->right,
                $declared_classlikes,
            );

            if ($enter_conditional_right === false) {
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

            if ($enter_conditional_left === true) {
                return true;
            }

            $enter_conditional_right = self::enterConditional(
                $codebase,
                $file_path,
                $expr->right,
                $declared_classlikes,
            );

            if ($enter_conditional_right === true) {
                return true;
            }

            return $enter_conditional_left === false && $enter_conditional_right === false ? false : null;
        }

        if ($expr instanceof Expr\BinaryOp) {
            $php_version_id = $codebase->analysis_php_version_id;

            if ($expr->right instanceof Int_) {
                if (self::isPhpVersionId($expr->left)) {
                    return self::compareIntegers($expr, $php_version_id, $expr->right->value);
                }
                if ($expr->left instanceof Expr\FuncCall) {
                    return self::evaluateVersionCompare($php_version_id, $expr->left, $expr, $expr->right->value);
                }
            }

            if ($expr->left instanceof Int_) {
                if (self::isPhpVersionId($expr->right)) {
                    return self::compareIntegers($expr, $expr->left->value, $php_version_id);
                }
                if ($expr->right instanceof Expr\FuncCall) {
                    return self::evaluateVersionCompare($php_version_id, $expr->right, $expr, $expr->left->value);
                }
            }

            return null;
        }

        if (!$expr instanceof PhpParser\Node\Expr\FuncCall) {
            return null;
        }

        return self::functionEvaluatesToTrue($codebase, $file_path, $expr, $declared_classlikes);
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isPhpVersionId(Expr $expr): bool
    {
        return $expr instanceof ConstFetch && $expr->name->getParts() === ['PHP_VERSION_ID'];
    }

    /**
     * @psalm-pure
     */
    private static function compareIntegers(Expr\BinaryOp $expr, int $left, int $right): ?bool
    {
        return match (true) {
            $expr instanceof Expr\BinaryOp\GreaterOrEqual => $left >= $right,
            $expr instanceof Expr\BinaryOp\Greater => $left > $right,
            $expr instanceof Expr\BinaryOp\SmallerOrEqual => $left <= $right,
            $expr instanceof Expr\BinaryOp\Smaller => $left < $right,
            default => null,
        };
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
        if (!$function->name instanceof PhpParser\Node\Name || $function->isFirstClassCallable()) {
            return null;
        }

        if (strtolower(self::getImportedName($function->name)) === 'version_compare') {
            return self::evaluateVersionCompare($codebase->analysis_php_version_id, $function);
        }

        $function_name = $function->name->toLowerString();

        $kind = self::EXISTS_FUNCTION_KINDS[$function_name] ?? null;

        if ($kind === null && $function_name !== 'function_exists' && $function_name !== 'defined') {
            return null;
        }

        $arg = $function->getArgs()[0]->value ?? null;

        if ($arg === null) {
            return null;
        }

        if ($kind !== null) {
            $class_name = AssertionFinder::getLiteralClassName($arg);

            if ($class_name === null) {
                return false;
            }

            // declared by the file itself before the check, whatever the check guards
            $declared_kind = $declared_classlikes[strtolower($class_name)] ?? null;

            return $declared_kind !== null
                ? self::isOfKind($declared_kind, $kind)
                : self::isDefinedElsewhere($codebase, $class_name, $file_path, $kind);
        }

        if ($function_name === 'defined') {
            $class_constant = self::getClassConstantOfDefined($arg);

            if ($class_constant !== null) {
                return self::isClassConstantDefinedElsewhere(
                    $codebase,
                    $class_constant[0],
                    $class_constant[1],
                    $file_path,
                );
            }

            return $arg instanceof PhpParser\Node\Scalar\String_
                ? ConstFetchAnalyzer::isProvidedByPhp(ltrim($arg->value, '\\'))
                : null;
        }

        if (!$arg instanceof PhpParser\Node\Scalar\String_ || !function_exists($arg->value)) {
            return null;
        }

        $reflection_function = new ReflectionFunction($arg->value);

        if (!$reflection_function->isInternal()) {
            $defining_file = (string) $reflection_function->getFileName();

            // the autoloader loaded the function of a package: a file of the project may no longer declare its own once
            // it is edited, and a stub describes the function it guards
            return !$codebase->register_stub_files
                && $defining_file !== $file_path
                && isset($codebase->config->getPredefinedFunctions()[strtolower($reflection_function->getName())])
                && $codebase->config->isLibraryFile($defining_file);
        }

        // a native function the runtime has but the analysed PHP version does not, as
        // guarded by the polyfill of it
        return InternalCallMapHandler::getIntroducingPhpVersionId($reflection_function->getName()) === null;
    }

    /**
     * Fold the guard only if its result holds across the minor release.
     *
     * @psalm-capabilities read-props
     */
    private static function evaluateVersionCompare(
        int $php_version_id,
        Expr\FuncCall $function,
        ?Expr\BinaryOp $comparison = null,
        int $literal = 0,
    ): ?bool {
        if (!$function->name instanceof PhpParser\Node\Name
            || strtolower(self::getImportedName($function->name)) !== 'version_compare'
            || $function->isFirstClassCallable()
            || $function->isPartialFunctionApplication()
        ) {
            return null;
        }

        $args = $function->getArgs();
        if (count($args) === 2) {
            if ($comparison === null) {
                return null;
            }
        } elseif (count($args) !== 3 || $comparison !== null) {
            return null;
        }

        foreach ($args as $arg) {
            if ($arg->name !== null || $arg->unpack) {
                return null;
            }
        }

        $operator = $args[2]->value ?? null;
        if ($comparison === null
            && (!$operator instanceof PhpParser\Node\Scalar\String_
                || !in_array($operator->value, ['>=', 'ge', '>', 'gt', '<=', 'le', '<', 'lt'], true))
        ) {
            return null;
        }

        [$left, $right] = [$args[0]->value, $args[1]->value];
        if ($right instanceof PhpParser\Node\Scalar\String_ && self::isPhpVersion($left)) {
            $target = $right->value;
            $version_on_left = true;
        } elseif ($left instanceof PhpParser\Node\Scalar\String_ && self::isPhpVersion($right)) {
            $target = $left->value;
            $version_on_left = false;
        } else {
            return null;
        }

        $minor = intdiv($php_version_id, 10_000) . '.' . (intdiv($php_version_id, 100) % 100);
        $result = null;
        foreach ([$minor . '.0', $minor . '.99'] as $version) {
            [$first, $second] = $version_on_left ? [$version, $target] : [$target, $version];
            if ($comparison !== null) {
                $order = version_compare($first, $second);
                $at_patch = $comparison->left === $function
                    ? self::compareIntegers($comparison, $order, $literal)
                    : self::compareIntegers($comparison, $literal, $order);
            } else {
                $at_patch = version_compare($first, $second, $operator->value);
            }

            if ($at_patch === null || ($result !== null && $at_patch !== $result)) {
                return null;
            }
            $result = $at_patch;
        }

        return $result;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function isPhpVersion(Expr $expr): bool
    {
        return ($expr instanceof ConstFetch && self::getImportedName($expr->name) === 'PHP_VERSION')
            || ($expr instanceof Expr\FuncCall
                && $expr->name instanceof PhpParser\Node\Name
                && strtolower(self::getImportedName($expr->name)) === 'phpversion'
                && $expr->args === []);
    }

    /**
     * The name a `use function` or `use const` gives, otherwise the name as written
     *
     * @psalm-pure
     */
    private static function getImportedName(PhpParser\Node\Name $name): string
    {
        return $name->getAttribute('resolvedName') ?? $name->toString();
    }

    /**
     * Whether the existence check of the kind is true for a declaration: class_exists() is also true for enums, but
     * not for interfaces and traits
     *
     * @param 'class'|'interface'|'trait'|'enum' $declared_kind
     * @param 'class'|'interface'|'enum' $kind
     * @psalm-pure
     */
    private static function isOfKind(string $declared_kind, string $kind): bool
    {
        return $declared_kind === $kind || ($kind === 'class' && $declared_kind === 'enum');
    }

    /**
     * The class-like and the name of the class constant a `defined()` argument names: `'Foo::BAR'`,
     * `Foo::class . '::BAR'`
     *
     * @return array{string, string}|null
     * @psalm-capabilities read-props
     */
    private static function getClassConstantOfDefined(PhpParser\Node\Expr $arg): ?array
    {
        if ($arg instanceof PhpParser\Node\Scalar\String_) {
            $parts = explode('::', $arg->value);

            return count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '' ? [$parts[0], $parts[1]] : null;
        }

        if ($arg instanceof PhpParser\Node\Expr\BinaryOp\Concat
            && $arg->left instanceof PhpParser\Node\Expr\ClassConstFetch
            && ($class_name = AssertionFinder::getLiteralClassName($arg->left)) !== null
            && $arg->right instanceof PhpParser\Node\Scalar\String_
            && str_starts_with($arg->right->value, '::')
            && strlen($arg->right->value) > 2
        ) {
            return [$class_name, substr($arg->right->value, 2)];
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

        if ((class_exists($name, false) || interface_exists($name, false))
            && (new ReflectionClass($name))->isInternal()
        ) {
            return defined($name . '::' . $constant_name);
        }

        $codebase->scanner->doNotCacheCurrentFile();

        $defining_file = self::getComposerFilePath($codebase, $name);

        if ($defining_file === $file_path) {
            return self::isClassConstantDeclaredEarlierInTheFile($codebase, $name, $constant_name, $file_path);
        }

        return $defining_file !== null
            ? self::fileDeclaresClassConstant($codebase, $defining_file, $name, $constant_name)
            : null;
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

    /**
     * @psalm-capabilities read-props
     */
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
        string $name,
        string $file_path,
        string $kind,
    ): bool {
        if ($kind === 'interface'
            ? interface_exists($name, false)
            : ($kind === 'enum' ? enum_exists($name, false) : class_exists($name, false))
        ) {
            $defining_file = (new ReflectionClass($name))->getFileName();
            $is_defined = true;
        } else {
            $defining_file = self::getComposerFilePath($codebase, $name);
            $is_defined = $defining_file !== null && self::fileDeclaresKind($defining_file, $name, $kind);
        }

        // another file may declare the class by the next run, unless it is a native one, which has no file
        if ($defining_file !== false) {
            $codebase->scanner->doNotCacheCurrentFile();
        }

        if (!$is_defined || $defining_file === $file_path) {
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

        $previous = null;
        $keyword = null;

        foreach (token_get_all($contents) as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            if ($keyword !== null) {
                if (is_array($token) && $token[0] === T_STRING && strtolower($token[1]) === $short_name) {
                    return self::isOfKind($keyword, $kind);
                }

                $keyword = null;
            }

            // `Foo::class` and `new class` are not declarations
            if (is_array($token)
                && isset($declaration_tokens[$token[0]])
                && $previous !== T_DOUBLE_COLON
                && $previous !== T_NEW
            ) {
                $keyword = $declaration_tokens[$token[0]];
            }

            $previous = is_array($token) ? $token[0] : null;
        }

        return true;
    }
}
