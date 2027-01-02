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
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\FileSource;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\InstancePropertyFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Perf;
use Psalm\Internal\PrettyPrinter;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Union;

use function addcslashes;
use function array_any;
use function bin2hex;
use function count;
use function implode;
use function in_array;
use function is_string;
use function max;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stripslashes;
use function strlen;
use function strpbrk;
use function strtolower;
use function substr;
use function var_export;

use const PREG_OFFSET_CAPTURE;

/**
 * @internal
 */
final class ExpressionIdentifier
{
    /**
     * What is before an id inside a key: `$v` is not part of `A::$v[0]`, nor `A::$v` of `BA::$v[0]`
     */
    public const ID_START_PATTERN = '(?<![\w\\\\\x80-\xff]|::)';

    /**
     * The characters that separate the parts of an id ({@see Reconciler::breakUpPathIntoParts()})
     */
    private const METHOD_CALL_ARGUMENT_SEPARATORS = "-[]{}()$:,'\"\\";

    private const MAX_LITERAL_PROPERTY_NAMES = 8;

    private const CONTAINED_PREFIX = '#contained (';

    private const CHECKED_PREFIX = '#checked ';

    /**
     * The names of the methods called in a file, as they are written there, by the name in lowercase that ids use and
     * the id of the receiver
     *
     * @var array<string, array<lowercase-string, array<string, string>>>
     */
    private static array $method_names = [];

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

    /**
     * @return non-falsy-string|null
     */
    public static function getVarId(
        PhpParser\Node\Expr $stmt,
        ?string $this_class_name,
        ?FileSource $source = null,
    ): ?string {
        if ($stmt instanceof PhpParser\Node\Expr\Variable && is_string($stmt->name)) {
            return '$' . $stmt->name;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ConstFetch) {
            return match ($stmt->name->toString()) {
                'PHP_VERSION_ID' => Context::PHP_VERSION_ID_VAR_ID,
                'PHP_SAPI' => Context::PHP_SAPI_VAR_ID,
                default => $source instanceof StatementsAnalyzer
                    ? ConstFetchAnalyzer::getUndeclaredConstVarId($stmt, $source)
                    : null,
            };
        }

        if ($stmt instanceof PhpParser\Node\Expr\FuncCall) {
            return $stmt->name instanceof PhpParser\Node\Name
                && $stmt->args === []
                && ($source instanceof StatementsAnalyzer
                    ? $source->codebase->functions->getCalledFunctionAmong($stmt->name, $source, ['php_sapi_name'])
                    : $stmt->name->toLowerString()) === 'php_sapi_name'
                ? Context::PHP_SAPI_VAR_ID
                : null;
        }

        if ($stmt instanceof PhpParser\Node\Expr\StaticPropertyFetch
            && $stmt->class instanceof PhpParser\Node\Name
            && ($prop_name = self::getStaticPropertyName($stmt, $source)) !== null
        ) {
            $class_name_lc = strtolower($stmt->class->toString());

            if (in_array($class_name_lc, ['self', 'static', 'parent'], true)) {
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
                    ? ClassLikeAnalyzer::getFQCLNFromNameObject($stmt->class, $source->getAliases())
                    : $stmt->class->getAttribute('resolvedName') ?? $stmt->class->toString();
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

    /**
     * @return non-falsy-string|null
     */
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
     * The id of a remembered call has the method in lowercase: issue messages show it as the call writes it
     */
    public static function recordMethodName(string $receiver_id, string $method_name, string $file_path): void
    {
        self::$method_names[$file_path][strtolower($method_name)][$receiver_id] = $method_name;
    }

    /**
     * The id, or a text made of ids, with the methods named as the calls on the same receiver write them, or else as
     * another call does
     */
    public static function nameMethodsAsWritten(string $text, string $file_path): string
    {
        $method_names = self::$method_names[$file_path] ?? [];

        if ($method_names === [] || !str_contains($text, '(')) {
            return $text;
        }

        return (string) preg_replace_callback(
            // skips the literal keys and arguments, not the apostrophe of `string(it's)`
            '/(?<=[\[(]|, )\'(?:[^\'\\\\]|\\\\.)*\'(*SKIP)(*FAIL)|(?<=->)[\w\x80-\xff]++(?=\()/s',
            static function (array $match) use ($method_names, $text): string {
                [$method_name, $offset] = $match[0];
                $receiver = substr($text, 0, max(0, $offset - strlen('->')));

                $written_name = null;
                $matched_length = 0;

                foreach ($method_names[$method_name] ?? [] as $receiver_id => $name) {
                    $written_name ??= $name;

                    // `$b` also ends `A::$b`
                    if (strlen($receiver_id) > $matched_length && str_ends_with($receiver, $receiver_id)) {
                        $written_name = $name;
                        $matched_length = strlen($receiver_id);
                    }
                }

                return $written_name ?? $method_name;
            },
            $text,
            flags: PREG_OFFSET_CAPTURE,
        );
    }

    /**
     * Forgets the names of the methods called in the files analysed so far
     */
    public static function clearMethodNames(): void
    {
        self::$method_names = [];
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
     * The key that is in scope where a check showed that the item $var_id of a variable can't carry some taints, and
     * some others as long as it stays whole (see MatchesPattern): its type is the stamp of the check (see
     * Context::getTaintsRemovedByChecks()). Null for an item of a property or of $GLOBALS, which can change without
     * the variable being written: through another object, a magic getter or a global variable.
     *
     * @psalm-pure
     */
    public static function getCheckedId(string $var_id, int $removed_taints, int $whole_removed_taints): ?string
    {
        if (str_starts_with($var_id, '$GLOBALS[')
            || str_contains($var_id, '->')
            || str_contains($var_id, '::')
        ) {
            return null;
        }

        return self::CHECKED_PREFIX . $removed_taints . ' ' . $whole_removed_taints . ' (' . $var_id . ')';
    }

    /**
     * The taints $checked_id tells $var_id can't carry, and those it can't carry as long as it stays whole. Null when
     * it isn't one of {@see self::getCheckedId()} for $var_id.
     *
     * @return ?array{int, int}
     * @psalm-pure
     */
    public static function getTaintsOfCheckedId(string $checked_id, string $var_id): ?array
    {
        $suffix = ' (' . $var_id . ')';

        if (!str_starts_with($checked_id, self::CHECKED_PREFIX) || !str_ends_with($checked_id, $suffix)) {
            return null;
        }

        $taints = substr($checked_id, strlen(self::CHECKED_PREFIX), -strlen($suffix));

        return preg_match('/^(\d+) (\d+)$/D', $taints, $matches) === 1 ? [(int) $matches[1], (int) $matches[2]] : null;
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

    /**
     * @return non-falsy-string|null
     */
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
            $array_id = self::getExtendedVarId($stmt->var, $this_class_name, $source);

            if ($array_id === null || $stmt->dim === null) {
                return null;
            }

            $offset_id = self::getOffsetId($stmt->dim, $stmt->var, $this_class_name, $source);

            return $offset_id !== null ? $array_id . '[' . $offset_id . ']' : null;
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
                // `static::C` keeps its name: the constant of the called class may differ from the one of `self`
                if ($resolved_name === 'self' && $this_class_name) {
                    $resolved_name = $this_class_name;
                }

                return $resolved_name . '::' . $stmt->name->name;
            }
        }

        if ($stmt instanceof PhpParser\Node\Expr\FuncCall && $stmt->getAttribute('function_call_id') !== null) {
            /** @var non-falsy-string */
            return $stmt->getAttribute('function_call_id');
        }

        if ($stmt instanceof PhpParser\Node\Expr\MethodCall
            && $stmt->name instanceof PhpParser\Node\Identifier
            && !$stmt->isFirstClassCallable()
        ) {
            $config = Config::getInstance();
            $args = $stmt->getArgs();

            // what a call given arguments returns is remembered only when they keep their values
            if (($args === [] && $config->memoize_method_calls) || $stmt->getAttribute('memoizable', false)) {
                $lhs_var_name = self::getExtendedVarId(
                    $stmt->var,
                    $this_class_name,
                    $source,
                );
                $arguments = self::getCallArgumentsId($args, true);

                if (!$lhs_var_name || $arguments === null) {
                    return null;
                }

                return $lhs_var_name . '->' . strtolower($stmt->name->name) . $arguments;
            }
        }

        return self::getVarId($stmt, $this_class_name, $source);
    }

    /**
     * What stands for the offset $dim of $array inside an id, for a read, a write and array_key_exists() alike: the key
     * when it is a known one, or else the expression. Null when the expression may have another value each time.
     */
    public static function getOffsetId(
        PhpParser\Node\Expr $dim,
        PhpParser\Node\Expr $array,
        ?string $this_class_name,
        ?FileSource $source,
    ): ?string {
        if ($dim instanceof PhpParser\Node\Scalar\String_ || $dim instanceof PhpParser\Node\Scalar\Int_) {
            return self::getLiteralOffsetId($dim->value);
        }

        if ($dim instanceof PhpParser\Node\Expr\Variable && is_string($dim->name)) {
            return '$' . $dim->name;
        }

        if ($dim instanceof PhpParser\Node\Expr\PropertyFetch) {
            return $dim->name instanceof PhpParser\Node\Identifier
                ? self::getExtendedVarId($dim, $this_class_name, $source)
                : null;
        }

        if ($dim instanceof PhpParser\Node\Expr\StaticPropertyFetch) {
            return self::getExtendedVarId($dim, $this_class_name, $source);
        }

        $is_class_name = $dim instanceof PhpParser\Node\Expr\ClassConstFetch
            && $dim->name instanceof PhpParser\Node\Identifier
            && $dim->name->toLowerString() === 'class';

        $dim_type = null;

        if ($source instanceof StatementsAnalyzer && !$is_class_name) {
            $dim_type = $source->node_data->getType($dim);

            // the same id before and after the offset is analysed
            if ($dim_type === null && $dim instanceof PhpParser\Node\Expr\ConstFetch) {
                $dim_type = ConstFetchAnalyzer::getFetchedConstType($source, $dim, null);
            }
        }

        if ($dim_type?->isSingleStringLiteral()) {
            return self::getLiteralOffsetId($dim_type->getSingleStringLiteral()->value);
        }

        if ($dim_type?->isSingleIntLiteral()) {
            return (string) $dim_type->getSingleIntLiteral()->value;
        }

        if ($dim instanceof PhpParser\Node\Expr\ConstFetch) {
            return $dim->name->toString();
        }

        if ($dim instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            return self::getIdOfItemOffset($dim, $array, $this_class_name, $source);
        }

        if ($dim instanceof PhpParser\Node\Expr\ClassConstFetch) {
            return self::getExtendedVarId($dim, $this_class_name, $source);
        }

        return self::getArithmeticOffsetKey($dim, $source);
    }

    /**
     * What stands for a literal key inside an id: PHP takes `'5'` as the key `5`
     *
     * @psalm-pure
     */
    public static function getLiteralOffsetId(string|int $key): string
    {
        $int_key = ArrayAnalyzer::getLiteralArrayKeyInt($key);

        return $int_key === false ? self::quoteOffset((string) $key) : (string) $int_key;
    }

    /**
     * The id of the array item $offset that is an offset of $array (`$a[$b['k']]`). Null when it is read from an
     * object, as an ArrayAccess may give another value each time, or from the array it is an offset of, as a write
     * to `$a[$a['k']]` may change the offset itself.
     */
    private static function getIdOfItemOffset(
        PhpParser\Node\Expr\ArrayDimFetch $offset,
        PhpParser\Node\Expr $array,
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

        $offset_id = self::getExtendedVarId($offset, $this_class_name, $source);

        if ($offset_id === null) {
            return null;
        }

        while ($array instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $array = $array->var;
        }

        $root_id = self::getExtendedVarId($array, $this_class_name, $source);

        return $root_id !== null && self::dependsOnVar($offset_id, $root_id) ? null : $offset_id;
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
     *
     * @psalm-pure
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
        ?FileSource $source,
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

        if (!$expr instanceof PhpParser\Node\Expr\BinaryOp) {
            return null;
        }

        $operator = match (true) {
            $expr instanceof PhpParser\Node\Expr\BinaryOp\Plus => '+',
            $expr instanceof PhpParser\Node\Expr\BinaryOp\Minus => '-',
            $expr instanceof PhpParser\Node\Expr\BinaryOp\Mul => '*',
            $expr instanceof PhpParser\Node\Expr\BinaryOp\Div => '/',
            $expr instanceof PhpParser\Node\Expr\BinaryOp\Mod => '%',
            $expr instanceof PhpParser\Node\Expr\BinaryOp\Pow => '**',
            default => null,
        };

        if ($operator === null) {
            return null;
        }

        $left = self::getArithmeticOffsetKey($expr->left, $source);
        $right = self::getArithmeticOffsetKey($expr->right, $source);

        return $left !== null && $right !== null ? '(' . $left . $operator . $right . ')' : null;
    }

    /**
     * The id of a call of a function with only scalar literals and variables as arguments, `strpos($s, 'a')`, or
     * null for any other call. The result of a pure function is the same for the same arguments, so it can be
     * remembered under this id until one of the variables is assigned ({@see self::dependsOnVar()}).
     *
     * @param array<int, FunctionLikeParameter> $function_params
     * @return non-falsy-string|null
     * @psalm-capabilities read-props
     */
    public static function getFunctionCallId(PhpParser\Node\Expr\FuncCall $stmt, array $function_params): ?string
    {
        if (!$stmt->name instanceof PhpParser\Node\Name || $stmt->isFirstClassCallable()) {
            return null;
        }

        $args = $stmt->getArgs();
        $by_param = array_any($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->name !== null);

        if ($by_param) {
            $args = ArgumentsAnalyzer::getArgsByParam($args, $function_params);

            // some are given to no parameter, or to a variadic one, which keeps the name
            if (count($args) !== count($stmt->getArgs())
                || array_any(
                    $args,
                    static fn(PhpParser\Node\Arg $arg, int $offset): bool => $arg->name !== null
                        && $function_params[$offset]->is_variadic,
                )
            ) {
                return null;
            }
        }

        $arguments = self::getCallArgumentsId($args, false, $by_param);

        if ($arguments === null) {
            return null;
        }

        $resolved_name = $stmt->name->getAttribute('resolvedName');

        return strtolower($resolved_name ?? $stmt->name->toString()) . $arguments;
    }

    /**
     * The arguments of a remembered call as its id writes them, `('a', $k)`, or null when one isn't a scalar literal
     * or a variable. The id of a method call is split into the receiver and the call
     * ({@see Reconciler::breakUpPathIntoParts()}), so in one a string can't hold a character that separates parts.
     * Named arguments are allowed only by_param, ordered by the parameter they are given to.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @return non-falsy-string|null
     * @psalm-capabilities read-props
     */
    public static function getCallArgumentsId(array $args, bool $of_method, bool $by_param = false): ?string
    {
        $arguments = [];

        foreach ($args as $offset => $arg) {
            // the default value of a parameter before it isn't known here
            if ($arg->unpack || ($arg->name !== null && !$by_param) || $offset !== count($arguments)) {
                return null;
            }

            $argument = self::getCallArgumentId($arg->value, $of_method);

            if ($argument === null) {
                return null;
            }

            $arguments[] = $argument;
        }

        return '(' . implode(', ', $arguments) . ')';
    }

    /**
     * The arguments of a method call whose result can be remembered, as getCallArgumentsId() writes them, or null when
     * one may hold an object, which can change while its variable keeps it
     *
     * @psalm-capabilities read-props
     */
    public static function getRememberedMethodCallArgumentsId(
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        Codebase $codebase,
    ): ?string {
        if ($stmt->isFirstClassCallable()) {
            return null;
        }

        foreach ($stmt->getArgs() as $arg) {
            if (self::getRememberedMethodCallArgumentId($arg->value, $context, $codebase) === null) {
                return null;
            }
        }

        return self::getCallArgumentsId($stmt->getArgs(), true);
    }

    /**
     * An argument of a method call whose result can be remembered, as getCallArgumentId() writes it
     *
     * @psalm-capabilities read-props
     */
    public static function getRememberedMethodCallArgumentId(
        PhpParser\Node\Expr $value,
        Context $context,
        Codebase $codebase,
    ): ?string {
        if ($value instanceof PhpParser\Node\Expr\Variable && is_string($value->name)) {
            $type = $context->vars_in_scope['$' . $value->name] ?? null;

            if ($type === null || $type->canContainObjectType($codebase)) {
                return null;
            }
        }

        return self::getCallArgumentId($value, true);
    }

    /**
     * A string given to a method call as its id writes it, or null when it holds a character that separates the parts
     * of the id. The exact form of the literal tells `1`, `1.0` and `'1'` apart and keeps any bytes of a string.
     *
     * @psalm-pure
     */
    public static function getMethodCallStringArgumentId(string $value): ?string
    {
        return strpbrk($value, self::METHOD_CALL_ARGUMENT_SEPARATORS) === false ? var_export($value, true) : null;
    }

    /**
     * @psalm-capabilities read-props
     */
    public static function getCallArgumentId(PhpParser\Node\Expr $value, bool $of_method): ?string
    {
        if ($value instanceof PhpParser\Node\Scalar\String_) {
            return $of_method
                ? self::getMethodCallStringArgumentId($value->value)
                : var_export($value->value, true);
        }

        if ($value instanceof PhpParser\Node\Scalar\Int_ || $value instanceof PhpParser\Node\Scalar\Float_) {
            return var_export($value->value, true);
        }

        if ($value instanceof PhpParser\Node\Expr\ConstFetch
            && in_array(strtolower($value->name->toString()), ['true', 'false', 'null'], true)
        ) {
            return strtolower($value->name->toString());
        }

        if ($value instanceof PhpParser\Node\Expr\Variable && is_string($value->name) && $value->name !== 'this') {
            return '$' . $value->name;
        }

        return null;
    }

    /**
     * Whether a key of the types of a context is or holds the remembered result of a method call
     * (`$a->get()`, `$a->get('k')->b`)
     *
     * @psalm-pure
     */
    public static function hasMethodCallResult(string $key): bool
    {
        return str_contains($key, '()') || self::hasMethodCallWithArgumentsResult($key);
    }

    /**
     * Whether a key of the types of a context is or holds the remembered result of a method call given arguments
     * (`$a->get('k')`), which depends on the variables among them as a function call does
     * ({@see self::isFunctionCallId()})
     *
     * @psalm-pure
     */
    public static function hasMethodCallWithArgumentsResult(string $key): bool
    {
        return str_contains($key, '(') && preg_match('/->\w+\([^()]+\)/', $key) === 1;
    }
}
