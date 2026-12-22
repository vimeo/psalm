<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use Psalm\Config;
use Psalm\Context;
use Psalm\FileSource;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Perf;
use Psalm\Internal\PrettyPrinter;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function addcslashes;
use function bin2hex;
use function count;
use function get_class;
use function implode;
use function in_array;
use function is_string;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function str_contains;
use function str_starts_with;
use function stripslashes;
use function strtolower;
use function substr;
use function var_export;

/**
 * @internal
 */
final class ExpressionIdentifier
{
    /**
     * What is before an id inside a key: `$v` is not part of `A::$v[0]`, nor `A::$v` of `BA::$v[0]`
     */
    public const ID_START_PATTERN = '(?<![\w\\\\\x80-\xff]|::)';

    private const MAX_LITERAL_PROPERTY_NAMES = 8;

    private const CONTAINED_PREFIX = '#contained (';

    /**
     * Whether the id is that of a variable, not of an offset, a property or a call
     *
     * @psalm-pure
     */
    public static function isPlainVarId(string $var_id): bool
    {
        return preg_match('/^\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $var_id) === 1;
    }

    /**
     * The string offset of an array variable id, escaped so that a key containing quotes can't be
     * mistaken for the end of the offset
     *
     * @psalm-pure
     */
    public static function quoteOffset(string $value): string
    {
        return '\'' . addcslashes($value, '\'\\') . '\'';
    }

    /**
     * @psalm-pure
     */
    public static function unquoteOffset(string $offset): string
    {
        return stripslashes(substr($offset, 1, -1));
    }

    /**
     * The names a property fetch reads when its name is one of a few string literals (`$o->{$p}`, `$p: 'x'|'y'`)
     *
     * @return list<string>
     * @psalm-pure
     */
    public static function getLiteralPropertyNames(Union $name_type): array
    {
        if (count($name_type->getAtomicTypes()) > self::MAX_LITERAL_PROPERTY_NAMES) {
            Perf\Collector::cap('property_names.literals');

            return [];
        }

        $names = [];

        foreach ($name_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString) {
                return [];
            }

            $names[] = $atomic_type->value;
        }

        return $names;
    }

    public static function getVarId(
        PhpParser\Node\Expr $stmt,
        ?string $this_class_name,
        ?FileSource $source = null,
        ?int &$nesting = null,
    ): ?string {
        if ($stmt instanceof PhpParser\Node\Expr\Variable && is_string($stmt->name)) {
            return '$' . $stmt->name;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ConstFetch && $stmt->name->getParts() === ['PHP_VERSION_ID']) {
            return Context::PHP_VERSION_ID_VAR_ID;
        }

        if (($stmt instanceof PhpParser\Node\Expr\ConstFetch && $stmt->name->getParts() === ['PHP_SAPI'])
            || ($stmt instanceof PhpParser\Node\Expr\FuncCall
                && $stmt->name instanceof PhpParser\Node\Name
                && strtolower($stmt->name->toString()) === 'php_sapi_name'
                && !$stmt->isFirstClassCallable()
                && !$stmt->getArgs())
        ) {
            return Context::PHP_SAPI_VAR_ID;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ConstFetch && $source instanceof StatementsAnalyzer) {
            return ConstFetchAnalyzer::getUndeclaredConstVarId($stmt, $source);
        }

        if ($stmt instanceof PhpParser\Node\Expr\StaticPropertyFetch
            && $stmt->class instanceof PhpParser\Node\Name
            && ($prop_name = self::getStaticPropertyName($stmt, $source)) !== null
        ) {
            if (count($stmt->class->getParts()) === 1
                && in_array(strtolower($stmt->class->toString()), ['self', 'static', 'parent'], true)
            ) {
                $class_name_lc = strtolower($stmt->class->toString());

                $parent_class = $class_name_lc === 'parent' && $source instanceof StatementsAnalyzer
                    ? $source->getParentFQCLN()
                    : null;

                if ($parent_class !== null
                    && $this_class_name !== null
                    && $source instanceof StatementsAnalyzer
                    && Context::getStaticPropertyDeclaringClass(
                        $source->getCodebase(),
                        $parent_class,
                        $prop_name,
                    ) !== Context::getStaticPropertyDeclaringClass(
                        $source->getCodebase(),
                        $this_class_name,
                        $prop_name,
                    )
                ) {
                    // the class redeclares the property of the class it extends: `parent` names another one
                    $fq_class_name = $parent_class;
                } elseif (!$this_class_name || $class_name_lc === 'static') {
                    // `static` may be a subclass redeclaring the property: it is not the property of `self`
                    $fq_class_name = $stmt->class->getFirst();
                } else {
                    $fq_class_name = $this_class_name;
                }
            } else {
                $fq_class_name = $source
                    ? ClassLikeAnalyzer::getFQCLNFromNameObject(
                        $stmt->class,
                        $source->getAliases(),
                    )
                    : implode('\\', $stmt->class->getParts());
            }

            return $fq_class_name . '::$' . $prop_name;
        }

        if ($stmt instanceof PhpParser\Node\Expr\PropertyFetch && $stmt->name instanceof PhpParser\Node\Identifier) {
            $object_id = self::getVarId($stmt->var, $this_class_name, $source);

            if (!$object_id) {
                return null;
            }

            return $object_id . '->' . $stmt->name->name;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch && $nesting !== null) {
            ++$nesting;

            return self::getVarId($stmt->var, $this_class_name, $source, $nesting);
        }

        return null;
    }

    /**
     * The name of `A::$name`, of `A::${'name'}`, or of `A::$$name` once `$name` is analysed
     *
     * @psalm-capabilities read-props
     */
    private static function getStaticPropertyName(
        PhpParser\Node\Expr\StaticPropertyFetch $stmt,
        ?FileSource $source,
    ): ?string {
        if ($stmt->name instanceof PhpParser\Node\Identifier) {
            return $stmt->name->name;
        }

        if ($stmt->name instanceof PhpParser\Node\Scalar\String_) {
            $name = $stmt->name->value;
        } else {
            $name = $source instanceof StatementsAnalyzer
                ? InstancePropertyFetchAnalyzer::getPropertyName($source, $stmt)
                : null;
        }

        return $name !== null && self::isLiteralPropertyNameOfVarId($name) ? $name : null;
    }

    public static function getRootVarId(
        PhpParser\Node\Expr $stmt,
        ?string $this_class_name,
        ?FileSource $source = null,
    ): ?string {
        if ($stmt instanceof PhpParser\Node\Expr\Variable
            || $stmt instanceof PhpParser\Node\Expr\StaticPropertyFetch
        ) {
            return self::getVarId($stmt, $this_class_name, $source);
        }

        if ($stmt instanceof PhpParser\Node\Expr\PropertyFetch && $stmt->name instanceof PhpParser\Node\Identifier) {
            $property_root = self::getRootVarId($stmt->var, $this_class_name, $source);

            if ($property_root) {
                return $property_root . '->' . $stmt->name->name;
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            return self::getRootVarId($stmt->var, $this_class_name, $source);
        }

        return null;
    }

    /**
     * What the messages call the object: its variable id, or else its code on one line
     */
    public static function getNameForMessage(?string $var_id, PhpParser\Node\Expr $expr): string
    {
        return $var_id ?? (string) preg_replace(
            '/\s+/',
            ' ',
            PrettyPrinter::printExpr($expr),
        );
    }

    /**
     * Whether `$o->{'name'}` can have the id `$o->name`: a name like `a[0]` or `a->b` would make the id of
     * another expression
     *
     * @psalm-pure
     */
    public static function isLiteralPropertyNameOfVarId(string $name): bool
    {
        return preg_match('/^[\w\x80-\xff.-]+$/D', $name) === 1;
    }

    /**
     * The key that is in scope where isset() or property_exists() found the undeclared property $property_var_id:
     * unlike the property itself, which a read or a write puts in scope too. Its type is the stamp of the check
     * (see Context::hasFoundProperty()).
     *
     * @psalm-pure
     */
    public static function getFoundPropertyId(string $property_var_id): string
    {
        return '#found ' . $property_var_id;
    }

    /**
     * The comparand (see IsIdentical) of what `str_contains($haystack, $needle)` asserts of `$haystack`: the needle
     * it contains. Null when the needle can't be told apart from another one.
     */
    public static function getContainedComparand(
        PhpParser\Node\Expr $needle,
        ?string $this_class_name,
        StatementsAnalyzer $source,
    ): ?string {
        $needle_type = $source->node_data->getType($needle);

        // an object may be cast to another string each time
        if ($needle_type === null
            || (!$needle_type->isString() && !$needle instanceof PhpParser\Node\Expr\ClassConstFetch)
        ) {
            return null;
        }

        // in hexadecimal, so that no character of it is taken for a part of an id
        $needle_id = $needle_type->isSingleStringLiteral()
            ? bin2hex($needle_type->getSingleStringLiteral()->value)
            : self::getExtendedVarId($needle, $this_class_name, $source);

        return $needle_id !== null ? self::CONTAINED_PREFIX . $needle_id . ')' : null;
    }

    /**
     * The key that is in scope where $haystack_id was found to contain a needle: its type is the stamp of the check
     * (see Context::containsNeedle()). Null when $comparand is not one of {@see self::getContainedComparand()}.
     *
     * @psalm-pure
     */
    public static function getContainedId(string $haystack_id, string $comparand): ?string
    {
        return str_starts_with($comparand, self::CONTAINED_PREFIX) ? $comparand . '(' . $haystack_id . ')' : null;
    }

    /**
     * The variable that has the value of `$a = $b`, `$a ??= $b`, `$a += $b`, `++$a` or `--$a` afterwards, or the
     * expression itself
     *
     * @psalm-capabilities read-props
     */
    public static function getVariableHoldingValue(PhpParser\Node\Expr $expr): PhpParser\Node\Expr
    {
        while ($expr instanceof PhpParser\Node\Expr\Assign
            || $expr instanceof PhpParser\Node\Expr\AssignRef
            || $expr instanceof PhpParser\Node\Expr\AssignOp
            || $expr instanceof PhpParser\Node\Expr\PreInc
            || $expr instanceof PhpParser\Node\Expr\PreDec
        ) {
            $expr = $expr->var;
        }

        return $expr;
    }

    public static function getExtendedVarId(
        PhpParser\Node\Expr $stmt,
        ?string $this_class_name,
        ?FileSource $source = null,
    ): ?string {
        if ($stmt instanceof PhpParser\Node\Expr\Variable && is_string($stmt->name)) {
            return '$' . $stmt->name;
        }

        // the value of `$a ??= $b`, `$a += $b`, `++$a` and `--$a` is the value `$a` has afterwards
        if ($stmt instanceof PhpParser\Node\Expr\Assign
            || $stmt instanceof PhpParser\Node\Expr\AssignRef
            || $stmt instanceof PhpParser\Node\Expr\AssignOp
            || $stmt instanceof PhpParser\Node\Expr\PreInc
            || $stmt instanceof PhpParser\Node\Expr\PreDec
        ) {
            return self::getExtendedVarId($stmt->var, $this_class_name, $source);
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $root_var_id = self::getExtendedVarId($stmt->var, $this_class_name, $source);

            if ($root_var_id) {
                $offset = null;

                if ($stmt->dim instanceof PhpParser\Node\Scalar\String_
                    || $stmt->dim instanceof PhpParser\Node\Scalar\Int_
                ) {
                    $string_to_int = ArrayAnalyzer::getLiteralArrayKeyInt($stmt->dim->value);
                    $offset = $string_to_int === false
                        ? self::quoteOffset((string) $stmt->dim->value)
                        : (int) $stmt->dim->value;
                } elseif ($stmt->dim instanceof PhpParser\Node\Expr\Variable
                    && is_string($stmt->dim->name)
                ) {
                    $offset = '$' . $stmt->dim->name;
                } elseif ($stmt->dim instanceof PhpParser\Node\Expr\ConstFetch) {
                    $offset = implode('\\', $stmt->dim->name->getParts());
                } elseif ($stmt->dim instanceof PhpParser\Node\Expr\PropertyFetch) {
                    $object_id = self::getExtendedVarId($stmt->dim->var, $this_class_name, $source);

                    if ($object_id && $stmt->dim->name instanceof PhpParser\Node\Identifier) {
                        $offset = $object_id . '->' . $stmt->dim->name;
                    }
                } elseif ($stmt->dim instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
                    $offset = self::getExtendedVarId($stmt->dim, $this_class_name, $source);
                } elseif ($stmt->dim instanceof PhpParser\Node\Expr\ClassConstFetch
                    && $stmt->dim->name instanceof PhpParser\Node\Identifier
                    && $stmt->dim->class instanceof PhpParser\Node\Name
                    && $stmt->dim->class->toString() === 'static'
                ) {
                    $offset = 'static::' . $stmt->dim->name;
                } elseif ($stmt->dim
                    && $source instanceof StatementsAnalyzer
                    && ($stmt_dim_type = $source->node_data->getType($stmt->dim))
                    && (!$stmt->dim instanceof PhpParser\Node\Expr\ClassConstFetch
                        || !$stmt->dim->name instanceof PhpParser\Node\Identifier
                        || $stmt->dim->name->toLowerString() !== 'class'
                    )
                ) {
                    if ($stmt_dim_type->isSingleStringLiteral()) {
                        $string_to_int = ArrayAnalyzer::getLiteralArrayKeyInt(
                            $stmt_dim_type->getSingleStringLiteral()->value,
                        );

                        $offset = $string_to_int === false
                            ? self::quoteOffset($stmt_dim_type->getSingleStringLiteral()->value)
                            : (int) $stmt_dim_type->getSingleStringLiteral()->value;
                    } elseif ($stmt_dim_type->isSingleIntLiteral()) {
                        $offset = $stmt_dim_type->getSingleIntLiteral()->value;
                    } else {
                        $offset = $stmt->dim instanceof PhpParser\Node\Expr\ArrayDimFetch
                            ? self::getIdOfItemOffset($stmt, $stmt->dim, $this_class_name, $source)
                            : self::getArithmeticOffsetKey($stmt->dim, $source);
                    }
                } elseif ($stmt->dim instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                    $offset = self::getIdOfItemOffset($stmt, $stmt->dim, $this_class_name, $source);
                } elseif ($stmt->dim instanceof PhpParser\Node\Expr\BinaryOp
                    || $stmt->dim instanceof PhpParser\Node\Expr\UnaryMinus
                    || $stmt->dim instanceof PhpParser\Node\Expr\UnaryPlus
                    || $stmt->dim instanceof PhpParser\Node\Expr\Cast
                ) {
                    $offset = self::getArithmeticOffsetKey($stmt->dim, $source);
                } elseif ($stmt->dim instanceof PhpParser\Node\Expr\ClassConstFetch
                    && $stmt->dim->name instanceof PhpParser\Node\Identifier
                ) {
                    $resolved_name = $stmt->dim->class->getAttribute('resolvedName');

                    if ($resolved_name) {
                        $offset = $resolved_name . '::' . $stmt->dim->name;
                    }
                }

                return $offset !== null ? $root_var_id . '[' . $offset . ']' : null;
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\PropertyFetch) {
            $object_id = self::getExtendedVarId($stmt->var, $this_class_name, $source);

            if (!$object_id) {
                return null;
            }

            if ($stmt->name instanceof PhpParser\Node\Identifier) {
                return $object_id . '->' . $stmt->name->name;
            }

            $stmt_name_type = $source instanceof StatementsAnalyzer
                ? $source->node_data->getType($stmt->name)
                : null;

            if ($stmt_name_type === null) {
                return null;
            }

            if ($stmt_name_type->isSingleStringLiteral()
                && self::isLiteralPropertyNameOfVarId($stmt_name_type->getSingleStringLiteral()->value)
            ) {
                return $object_id . '->' . $stmt_name_type->getSingleStringLiteral()->value;
            }

            // like `$a[$k]`, a property named by a variable that holds one of a few literals is `$o->{$p}`
            if ($stmt->name instanceof PhpParser\Node\Expr\Variable
                && is_string($stmt->name->name)
                && self::getLiteralPropertyNames($stmt_name_type) !== []
            ) {
                return $object_id . '->{$' . $stmt->name->name . '}';
            }

            return null;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ClassConstFetch
            && $stmt->name instanceof PhpParser\Node\Identifier
        ) {
            $resolved_name = $stmt->class->getAttribute('resolvedName');

            if ($resolved_name) {
                if ($resolved_name === 'static') {
                    // the constant of the called class, which may differ from the one of `self`
                    return 'static::' . $stmt->name->name;
                }

                if ($resolved_name === 'self' && $this_class_name) {
                    $resolved_name = $this_class_name;
                }

                return $resolved_name . '::' . $stmt->name->name;
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\FuncCall && $stmt->getAttribute('memoizable', false)) {
            return self::getFunctionCallId($stmt);
        }

        if ($stmt instanceof PhpParser\Node\Expr\MethodCall
            && $stmt->name instanceof PhpParser\Node\Identifier
            && !$stmt->isFirstClassCallable()
            && !$stmt->getArgs()
        ) {
            $config = Config::getInstance();

            if ($config->memoize_method_calls || $stmt->getAttribute('memoizable', false)) {
                $lhs_var_name = self::getExtendedVarId(
                    $stmt->var,
                    $this_class_name,
                    $source,
                );

                if (!$lhs_var_name) {
                    return null;
                }

                return $lhs_var_name . '->' . strtolower($stmt->name->name) . '()';
            }
        }

        return self::getVarId($stmt, $this_class_name, $source);
    }

    /**
     * The id of the array item $offset that $stmt has as its offset (`$a[$b['k']]`). Null when it is read from an
     * object, as an ArrayAccess may give another value each time, or from the array it is an offset of, as a write
     * to `$a[$a['k']]` may change the offset itself.
     */
    public static function getIdOfItemOffset(
        PhpParser\Node\Expr\ArrayDimFetch $stmt,
        PhpParser\Node\Expr\ArrayDimFetch $offset,
        ?string $this_class_name,
        ?FileSource $source,
    ): ?string {
        if ($source instanceof StatementsAnalyzer) {
            for ($item = $offset; $item instanceof PhpParser\Node\Expr\ArrayDimFetch; $item = $item->var) {
                if ($source->node_data->getType($item->var)?->hasObjectType()) {
                    return null;
                }
            }
        }

        $root = $stmt->var;

        while ($root instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $root = $root->var;
        }

        $root_id = self::getExtendedVarId($root, $this_class_name, $source);
        $offset_id = self::getExtendedVarId($offset, $this_class_name, $source);

        return $root_id !== null && $offset_id !== null && self::dependsOnVar($offset_id, $root_id)
            ? null
            : $offset_id;
    }

    /**
     * Whether $node writes what its `var` holds (an assignment, by reference included, or an increment or decrement)
     *
     * @psalm-assert-if-true Assign|AssignOp|AssignRef|PreInc|PreDec|PostInc|PostDec $node
     * @psalm-pure
     */
    public static function isVarWrite(PhpParser\Node $node): bool
    {
        return $node instanceof Assign
            || $node instanceof AssignOp
            || $node instanceof AssignRef
            || $node instanceof PreInc
            || $node instanceof PreDec
            || $node instanceof PostInc
            || $node instanceof PostDec;
    }

    /**
     * Whether $node may write variables of its scope without naming them: `$$name`, `include`, `eval()`, `extract()`,
     * and before PHP 8 `parse_str()` and `mb_parse_str()` without a result
     *
     * @psalm-capabilities read-props
     */
    public static function mayWriteAnyVariable(PhpParser\Node $node): bool
    {
        if ($node instanceof PhpParser\Node\Expr\Variable) {
            return !is_string($node->name);
        }

        if (!$node instanceof PhpParser\Node\Expr\FuncCall) {
            return $node instanceof PhpParser\Node\Expr\Include_ || $node instanceof PhpParser\Node\Expr\Eval_;
        }

        // these functions can't be called dynamically
        if (!$node->name instanceof PhpParser\Node\Name || $node->isFirstClassCallable()) {
            return false;
        }

        $function_id = strtolower($node->name->name);

        return $function_id === 'extract'
            || (($function_id === 'parse_str' || $function_id === 'mb_parse_str') && count($node->getArgs()) < 2);
    }

    /**
     * Whether a key of the types of a context is an id made by {@see self::getFunctionCallId()}
     *
     * @psalm-pure
     */
    public static function isFunctionCallId(string $key): bool
    {
        return preg_match('/^[\w\\\\]+\\(.*\\)$/s', $key) === 1;
    }

    /**
     * What stands for the value of an expression without an id, or for a call known by its name: a key starting with
     * `*` is no variable
     */
    public static function getPositionId(PhpParser\Node $node): string
    {
        return '*' . (int) $node->getAttribute('startFilePos') . ':' . (int) $node->getAttribute('endFilePos');
    }

    /**
     * Whether $key names $var_id in an offset, a property name or the arguments of a remembered call (`$a[$v]`,
     * `$o->{$v}`, `f($v)`), or is an item or property of it (`$v[0]`, `$v->p`): what is known about $key is stale
     * once $var_id is assigned
     *
     * @psalm-pure
     */
    public static function dependsOnVar(string $key, string $var_id): bool
    {
        // the characters that can directly follow a variable inside a key: the brackets
        // and operators of property/offset access, and the arithmetic operators of an
        // expression offset (`$arr[($i+1)]`, see getArithmeticOffsetKey())
        return str_contains($key, $var_id)
            && $key !== $var_id
            && preg_match('/' . self::ID_START_PATTERN . preg_quote($var_id, '/') . '[\]\[\-},)+*\/%]/', $key) === 1;
    }

    /**
     * A canonical key for an arithmetic or int-cast offset expression, parenthesizing
     * every operation so distinct expressions can never share a key: `$i + 1` becomes
     * `($i+1)`, `($i + 1) * 2` becomes `(($i+1)*2)`, and `(int) $b` becomes `((int)$b)`.
     * Supports `(int)` casts only when every atomic of the operand type is `int`, `bool`,
     * or `null` (so mutable values such as arrays, objects, or strings cannot change the
     * cast result without reassigning the variable). `(string)` casts are not tracked
     * because they produce string keys, while only casts producing an integer key are
     * supported here. `(float)` and `(bool)` casts are excluded because float and bool
     * offsets are reported as `InvalidArrayOffset`, and tracking them would hide that
     * issue on reads inside a narrowed branch.
     * Null when the expression is not a supported arithmetic/cast expression over variables
     * and integer literals: keys of impure or unsupported expressions cannot be tracked
     * soundly, so they keep no id, as before. Float literals are untracked because their
     * lossy string representation can make distinct offsets share a key.
     *
     * @psalm-capabilities read-props
     */
    public static function getArithmeticOffsetKey(
        PhpParser\Node\Expr $expr,
        ?FileSource $source = null,
    ): ?string {
        if ($expr instanceof PhpParser\Node\Scalar\Int_) {
            return (string) $expr->value;
        }

        if ($expr instanceof PhpParser\Node\Expr\Variable && is_string($expr->name)) {
            return '$' . $expr->name;
        }

        if ($expr instanceof PhpParser\Node\Expr\UnaryMinus
            || $expr instanceof PhpParser\Node\Expr\UnaryPlus
        ) {
            $inner = self::getArithmeticOffsetKey($expr->expr, $source);

            if ($inner === null) {
                return null;
            }

            $sign = $expr instanceof PhpParser\Node\Expr\UnaryMinus ? '-' : '+';

            return '(' . $sign . $inner . ')';
        }

        if ($expr instanceof PhpParser\Node\Expr\Cast\Int_) {
            if (!$source instanceof StatementsAnalyzer) {
                return null;
            }

            $operand_type = $source->node_data->getType($expr->expr);

            if ($operand_type === null) {
                return null;
            }

            foreach ($operand_type->getAtomicTypes() as $atomic_type) {
                if (!$atomic_type instanceof TInt
                    && !$atomic_type instanceof TBool
                    && !$atomic_type instanceof TNull
                ) {
                    return null;
                }
            }

            $inner = self::getArithmeticOffsetKey($expr->expr, $source);

            if ($inner === null) {
                return null;
            }

            return '((int)' . $inner . ')';
        }

        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\Plus
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Minus
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Mul
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Div
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Mod
            || $expr instanceof PhpParser\Node\Expr\BinaryOp\Pow
        ) {
            $left = self::getArithmeticOffsetKey($expr->left, $source);
            $right = self::getArithmeticOffsetKey($expr->right, $source);

            if ($left === null || $right === null) {
                return null;
            }

            $operators = [
                PhpParser\Node\Expr\BinaryOp\Plus::class => '+',
                PhpParser\Node\Expr\BinaryOp\Minus::class => '-',
                PhpParser\Node\Expr\BinaryOp\Mul::class => '*',
                PhpParser\Node\Expr\BinaryOp\Div::class => '/',
                PhpParser\Node\Expr\BinaryOp\Mod::class => '%',
                PhpParser\Node\Expr\BinaryOp\Pow::class => '**',
            ];

            return '(' . $left . $operators[get_class($expr)] . $right . ')';
        }

        return null;
    }

    /**
     * The id of a call of a function with only scalar literals and variables as arguments, `strpos($s, 'a')`, or
     * null for any other call. The result of a pure function is the same for the same arguments, so it can be
     * remembered under this id until one of the variables is assigned ({@see self::dependsOnVar()}).
     */
    public static function getFunctionCallId(PhpParser\Node\Expr\FuncCall $stmt): ?string
    {
        if (!$stmt->name instanceof PhpParser\Node\Name || $stmt->isFirstClassCallable()) {
            return null;
        }

        $arguments = [];

        foreach ($stmt->getArgs() as $arg) {
            if ($arg->unpack || $arg->name !== null) {
                return null;
            }

            $value = $arg->value;

            if ($value instanceof PhpParser\Node\Scalar\String_
                || $value instanceof PhpParser\Node\Scalar\Int_
                || $value instanceof PhpParser\Node\Scalar\Float_
            ) {
                // the exact form of the literal tells `1`, `1.0` and `'1'` apart and keeps any bytes of a string
                $arguments[] = var_export($value->value, true);
            } elseif ($value instanceof PhpParser\Node\Expr\ConstFetch
                && in_array(strtolower($value->name->toString()), ['true', 'false', 'null'], true)
            ) {
                $arguments[] = strtolower($value->name->toString());
            } elseif ($value instanceof PhpParser\Node\Expr\Variable && is_string($value->name)) {
                $arguments[] = '$' . $value->name;
            } else {
                return null;
            }
        }

        $resolved_name = $stmt->name->getAttribute('resolvedName');

        return strtolower($resolved_name ?? $stmt->name->toString()) . '(' . implode(', ', $arguments) . ')';
    }
}
