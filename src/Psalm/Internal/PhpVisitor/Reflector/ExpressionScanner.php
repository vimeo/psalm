<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\DocComment;
use Psalm\Exception\FileIncludeException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ParamPropertyMutationResolver;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\IncludeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\PhpVisitor\FuncGetArgsVisitor;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\ExtensionStubSymbols;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\UnresolvedConstant\InferredType;
use Psalm\Internal\Scanner\UnresolvedConstant\UnresolvedTernary;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;

use function array_any;
use function array_change_key_case;
use function array_unshift;
use function assert;
use function count;
use function defined;
use function explode;
use function implode;
use function in_array;
use function is_numeric;
use function is_string;
use function ltrim;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class ExpressionScanner
{
    /**
     * Marks the define() calls that only run when the constant isn't defined yet (see markDefaultDefines())
     */
    private const DEFAULT_DEFINE_ATTRIBUTE = 'psalmDefaultDefine';

    /**
     * Marks the define() calls $node runs only when the constant they define isn't defined yet, which give the
     * constant a default value: `if (!defined('X')) { define('X', 1); }`, `defined('X') || define('X', 1)` and
     * `!defined('X') && define('X', 1)`, also with `or` and `and`
     */
    public static function markDefaultDefines(PhpParser\Node $node): void
    {
        if ($node instanceof PhpParser\Node\Stmt\If_) {
            // a branch is taken where the conditions before it are false: `else` after `if (defined('X'))` too
            $undefined_before = [];

            foreach ([$node, ...$node->elseifs] as $branch) {
                self::markDefaultDefinesOfBranch(
                    $branch->stmts,
                    [...$undefined_before, ...self::getUndefinedConstantNames($branch->cond)],
                );

                $undefined_before = [...$undefined_before, ...self::getConstantNamesUndefinedWhenFalse($branch->cond)];
            }

            if ($node->else !== null) {
                self::markDefaultDefinesOfBranch($node->else->stmts, $undefined_before);
            }
        } elseif ($node instanceof PhpParser\Node\Expr\BinaryOp
            && $node->right instanceof PhpParser\Node\Expr\FuncCall
        ) {
            if ($node instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
                || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
            ) {
                $defined_name = self::getConstantNameOfCall($node->left, 'defined');

                if ($defined_name !== null) {
                    self::markDefaultDefine($node->right, [$defined_name]);
                }
            } elseif ($node instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
                || $node instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
            ) {
                self::markDefaultDefine($node->right, self::getUndefinedConstantNames($node->left));
            }
        }
    }

    /**
     * The type of the values another definition of a constant given $type by default may give it: a string keeps
     * whether it may be empty or falsy
     *
     * @psalm-pure
     */
    private static function widenDefaultValue(Union $type): Union
    {
        $atomics = [];

        foreach ($type->getAtomicTypes() as $key => $atomic) {
            if ($atomic instanceof TLiteralString && !$atomic instanceof TLiteralClassString) {
                $atomic = $atomic->value === ''
                    ? new TString()
                    : ($atomic->value === '0' ? new TNonEmptyString() : new TNonFalsyString());
                $key = $atomic->getKey();
            }

            $atomics[$key] = $atomic;
        }

        return ClosureAnalyzer::widenLiterals($type->setTypes($atomics));
    }

    /**
     * @param list<string> $names
     */
    private static function markDefaultDefine(PhpParser\Node\Expr $expr, array $names): void
    {
        if (in_array(self::getConstantNameOfCall($expr, 'define'), $names, true)) {
            $expr->setAttribute(self::DEFAULT_DEFINE_ATTRIBUTE, true);
        }
    }

    /**
     * The constants $cond is only true for when they aren't defined
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getUndefinedConstantNames(PhpParser\Node\Expr $cond): array
    {
        if ($cond instanceof PhpParser\Node\Expr\BooleanNot) {
            $name = self::getConstantNameOfCall($cond->expr, 'defined');

            return $name === null ? [] : [$name];
        }

        if ($cond instanceof PhpParser\Node\Expr\BinaryOp\BooleanAnd
            || $cond instanceof PhpParser\Node\Expr\BinaryOp\LogicalAnd
        ) {
            return [...self::getUndefinedConstantNames($cond->left), ...self::getUndefinedConstantNames($cond->right)];
        }

        return [];
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param list<string> $undefined_names
     */
    private static function markDefaultDefinesOfBranch(array $stmts, array $undefined_names): void
    {
        if ($undefined_names === []) {
            return;
        }

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Expression) {
                self::markDefaultDefine($stmt->expr, $undefined_names);
            }
        }
    }

    /**
     * The constants that are not defined where $cond is false: `defined('X')`, `defined('X') || defined('Y')`
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getConstantNamesUndefinedWhenFalse(PhpParser\Node\Expr $cond): array
    {
        if ($cond instanceof PhpParser\Node\Expr\BinaryOp\BooleanOr
            || $cond instanceof PhpParser\Node\Expr\BinaryOp\LogicalOr
        ) {
            return [
                ...self::getConstantNamesUndefinedWhenFalse($cond->left),
                ...self::getConstantNamesUndefinedWhenFalse($cond->right),
            ];
        }

        $name = self::getConstantNameOfCall($cond, 'defined');

        return $name === null ? [] : [$name];
    }

    /**
     * The constant whose name $expr gives to $function: `defined('X')`, `define('X', 1)`
     *
     * @param 'define'|'defined' $function
     * @psalm-capabilities read-props
     */
    private static function getConstantNameOfCall(PhpParser\Node\Expr $expr, string $function): ?string
    {
        if ($expr instanceof PhpParser\Node\Expr\FuncCall
            && $expr->name instanceof PhpParser\Node\Name
            && $expr->name->toLowerString() === $function
            && !$expr->isFirstClassCallable()
            && isset($expr->getArgs()[0])
            && $expr->getArgs()[0]->value instanceof PhpParser\Node\Scalar\String_
        ) {
            return $expr->getArgs()[0]->value->value;
        }

        return null;
    }

    public static function scan(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        PhpParser\Node\Expr $node,
        ?FunctionLikeStorage $functionlike_storage,
        bool $skip_if_descendants,
        ?PhpParser\Comment\Doc $statement_doc_comment,
    ): void {
        if ($functionlike_storage && $node instanceof PhpParser\Node\Expr\CallLike) {
            $callee_ids = self::getCalleeIds($codebase, $node, $aliases, $functionlike_storage);

            if (!$node instanceof PhpParser\Node\Expr\New_) {
                foreach ($callee_ids as $callee_id) {
                    $functionlike_storage->called_function_like_ids[$callee_id] = true;
                }

                if ($functionlike_storage instanceof MethodStorage) {
                    self::recordVirtualCall($node, $functionlike_storage);
                }
            }

            self::scanObjectHandOffs($node, $aliases, $functionlike_storage);

            if ($functionlike_storage->params
                || ($functionlike_storage instanceof FunctionStorage && $functionlike_storage->captured_vars)
                || $functionlike_storage instanceof MethodStorage
            ) {
                self::scanParamCalls($codebase, $node, $aliases, $functionlike_storage, $callee_ids);
            }
        }

        if ($node instanceof PhpParser\Node\Expr\Include_ && !$skip_if_descendants) {
            self::visitInclude(
                $codebase,
                $file_storage,
                $node,
                $file_scanner->will_analyze,
            );
        } elseif ($node instanceof PhpParser\Node\Expr\Yield_ || $node instanceof PhpParser\Node\Expr\YieldFrom) {
            if ($functionlike_storage) {
                $functionlike_storage->has_yield = true;
            }
        } elseif ($node instanceof PhpParser\Node\Expr\Cast\Object_) {
            $codebase->scanner->queueClassLikeForScanning('stdClass', false, false);
            $file_storage->referenced_classlikes['stdclass'] = 'stdClass';
        } elseif (($node instanceof PhpParser\Node\Expr\New_
                || $node instanceof PhpParser\Node\Expr\Instanceof_
                || $node instanceof PhpParser\Node\Expr\StaticPropertyFetch
                || $node instanceof PhpParser\Node\Expr\ClassConstFetch
                || $node instanceof PhpParser\Node\Expr\StaticCall)
            && $node->class instanceof PhpParser\Node\Name
        ) {
            $fq_classlike_name = ClassLikeAnalyzer::getFQCLNFromNameObject($node->class, $aliases);

            $fq_classlike_name_lc = strtolower($fq_classlike_name);

            if (!in_array($fq_classlike_name_lc, ['self', 'static', 'parent'], true)) {
                $codebase->scanner->queueClassLikeForScanning(
                    $fq_classlike_name,
                    false,
                    !($node instanceof PhpParser\Node\Expr\ClassConstFetch)
                        || !($node->name instanceof PhpParser\Node\Identifier)
                        || strtolower($node->name->name) !== 'class',
                );
                $file_storage->referenced_classlikes[$fq_classlike_name_lc] = $fq_classlike_name;
            }
        } elseif ($node instanceof PhpParser\Node\Expr\FuncCall && $node->name instanceof PhpParser\Node\Name) {
            $function_id = $node->name->toLowerString();

            foreach (self::getFunctionIds($node->name, $aliases) as $id) {
                self::addReferencedExtensions($file_storage, ExtensionStubSymbols::getExtensions($id));
            }

            if (InternalCallMapHandler::inCallMap($function_id)) {
                self::registerClassMapFunctionCall(
                    $codebase,
                    $file_storage,
                    $file_scanner,
                    $aliases,
                    $function_id,
                    $node,
                    $functionlike_storage,
                    $skip_if_descendants,
                    $statement_doc_comment,
                );
            }
        } elseif ($node instanceof PhpParser\Node\Expr\ConstFetch) {
            foreach (self::getFunctionIds($node->name, $aliases, true) as $id) {
                self::addReferencedExtensions($file_storage, ExtensionStubSymbols::getExtensions($id));
            }
        } elseif ($node instanceof PhpParser\Node\Scalar\String_) {
            self::addReferencedExtensions($file_storage, ExtensionStubSymbols::getExtensionsOfString($node->value));
        }
    }

    /**
     * The closures, callables and variables that $node may call besides the function-like it names: the expression it
     * calls and its arguments, unless a builtin only reads them (see getCallables())
     *
     * @return list<
     *     PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction|PhpParser\Node\Expr\Variable
     *     |PhpParser\Node\Expr\MethodCall
     * >
     */
    public static function getCallbacks(PhpParser\Node\Expr\CallLike $node, Aliases $aliases): array
    {
        $callbacks = $node instanceof PhpParser\Node\Expr\FuncCall && $node->name instanceof PhpParser\Node\Expr
            ? self::getCallables($node->name)
            : [];

        foreach ($node->getArgs() as $offset => $arg) {
            $callables = $arg->unpack ? [] : self::getCallables($arg->value);

            if ($callables === []) {
                continue;
            }

            if ($node instanceof PhpParser\Node\Expr\FuncCall && $node->name instanceof PhpParser\Node\Name) {
                foreach (self::getFunctionIds($node->name, $aliases) as $function_id) {
                    $params = InternalCallMapHandler::getCallablesFromCallMap($function_id)[0]->params ?? [];
                    $param = ArgumentsAnalyzer::getParamOfArg($params, $arg, $offset);

                    if (ArgumentsAnalyzer::isBuiltinOnlyReadingCallable($function_id, $param)) {
                        continue 2;
                    }
                }
            }

            $callbacks = [...$callbacks, ...$callables];
        }

        return $callbacks;
    }

    /**
     * What calling $node may call: closures, variables, and for `[$object, 'method']` and `$object->method(...)` the
     * call of the method, without arguments. `foo(...)` and `Foo::method(...)` are recorded as the calls they name.
     *
     * @return list<
     *     PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction|PhpParser\Node\Expr\Variable
     *     |PhpParser\Node\Expr\MethodCall
     * >
     */
    public static function getCallables(PhpParser\Node\Expr $node): array
    {
        if ($node instanceof PhpParser\Node\Expr\Ternary) {
            return [...self::getCallables($node->if ?? $node->cond), ...self::getCallables($node->else)];
        }

        if ($node instanceof PhpParser\Node\Expr\Closure
            || $node instanceof PhpParser\Node\Expr\ArrowFunction
            || $node instanceof PhpParser\Node\Expr\Variable
        ) {
            return [$node];
        }

        if ($node instanceof PhpParser\Node\Expr\MethodCall) {
            return $node->isFirstClassCallable()
                ? [new PhpParser\Node\Expr\MethodCall($node->var, $node->name)]
                : [];
        }

        if (!$node instanceof PhpParser\Node\Expr\Array_ || count($node->items) !== 2) {
            return [];
        }

        $object = $node->items[0]->value ?? null;
        $method_name = $node->items[1]->value ?? null;

        return $object !== null
            && $node->items[0]->key === null
            && $node->items[1]->key === null
            && $method_name instanceof PhpParser\Node\Scalar\String_
            && preg_match('/^\w+$/D', $method_name->value) === 1
                ? [new PhpParser\Node\Expr\MethodCall($object, $method_name->value)]
                : [];
    }

    /**
     * Records that the function-like of $storage may make $call through a callable it passes to a call. A method of
     * `$this` is not added to the function-likes a method calls: nothing tells the callable runs before it returns.
     */
    public static function scanCallOfCallable(
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $call,
        Aliases $aliases,
        FunctionLikeStorage $storage,
    ): void {
        if (!$storage instanceof MethodStorage
            || !$call->var instanceof PhpParser\Node\Expr\Variable
            || $call->var->name !== 'this'
        ) {
            self::scanParamCalls(
                $codebase,
                $call,
                $aliases,
                $storage,
                self::getCalleeIds($codebase, $call, $aliases, $storage),
            );

            return;
        }

        self::recordVirtualCall($call, $storage);

        foreach (self::getCalleeIds($codebase, $call, $aliases, $storage) as $callee_id) {
            self::addParamCall($storage, ['this', $callee_id, null, null]);
        }
    }

    /**
     * Records a call of MethodStorage::$virtual_calls
     */
    private static function recordVirtualCall(PhpParser\Node\Expr\CallLike $node, MethodStorage $storage): void
    {
        $is_virtual = match (true) {
            $node instanceof PhpParser\Node\Expr\MethodCall,
            $node instanceof PhpParser\Node\Expr\NullsafeMethodCall
                => $node->var instanceof PhpParser\Node\Expr\Variable && $node->var->name === 'this',
            $node instanceof PhpParser\Node\Expr\StaticCall
                => $node->class instanceof PhpParser\Node\Name && $node->class->toLowerString() === 'static',
            default => false,
        };

        if ($is_virtual && $node->name instanceof PhpParser\Node\Identifier) {
            $storage->virtual_calls[$node->name->toLowerString()] = true;
        }
    }

    /**
     * Adds what the body of a closure writes of the globals and of the variables it captures, itself or through the
     * calls it passes them to, to what the function-like it is written in writes of them
     */
    public static function addWritesOfClosure(FunctionStorage $closure_storage, FunctionLikeStorage $storage): void
    {
        $storage->global_variables += $closure_storage->global_variables;

        if ($storage instanceof MethodStorage || $storage instanceof FunctionStorage) {
            foreach ($closure_storage->static_property_mutations ?? [] as $id => $writes_property) {
                $storage->static_property_mutations[$id] = $writes_property
                    || ($storage->static_property_mutations[$id] ?? false);
            }
        }

        foreach ($closure_storage->called_function_like_ids as $callee_id => $_) {
            // in a method, the method called may be one of `$this`, whose writes of its properties would be taken for
            // done when the method returns: the closure may run later
            if (!$storage instanceof MethodStorage || !str_contains($callee_id, '::')) {
                $storage->called_function_like_ids[$callee_id] = true;
            }
        }

        $shared_vars = [];

        foreach ($closure_storage->captured_vars as $name => $_) {
            if (($name === 'this' && $storage instanceof MethodStorage)
                || self::isParamOrCapture($storage, $name)
            ) {
                $shared_vars[$name] = true;
            }
        }

        foreach ($shared_vars as $var_name => $_) {
            foreach ($closure_storage->param_property_mutations[$var_name] ?? [] as $name => $writes_property) {
                $storage->param_property_mutations[$var_name][$name] = $writes_property
                    || ($storage->param_property_mutations[$var_name][$name] ?? false);
            }
        }

        $receivers = array_change_key_case($shared_vars);

        foreach ($closure_storage->param_calls as [$var_name, $callee_id, $arg, $property]) {
            if (!isset($shared_vars[$var_name])) {
                continue;
            }

            if (str_starts_with($callee_id, '$')) {
                [$receiver_name, $method_name] = explode('::', substr($callee_id, 1), 2) + [1 => ''];

                // the parameters of the closure mean nothing outside of it
                if (!isset($receivers[$receiver_name])) {
                    continue;
                }

                if ($receiver_name === 'this' && $storage instanceof MethodStorage) {
                    $callee_id = strtolower($storage->defining_fqcln . '::' . $method_name);
                    $storage->virtual_calls[strtolower($method_name)] = true;
                }
            }

            self::addParamCall($storage, [$var_name, $callee_id, $arg, $property]);
        }
    }

    /**
     * @param array{string, lowercase-string, int|string|null, array{string, bool}|null} $param_call
     */
    private static function addParamCall(FunctionLikeStorage $storage, array $param_call): void
    {
        if (!in_array($param_call, $storage->param_calls, true)) {
            $storage->param_calls[] = $param_call;
        }
    }

    /**
     * @param list<string> $extensions
     */
    private static function addReferencedExtensions(FileStorage $file_storage, array $extensions): void
    {
        foreach ($extensions as $extension) {
            $file_storage->referenced_extensions[$extension] = true;
        }
    }

    /**
     * The calls are told apart by the names of their methods: the type of what a method is called on is not known yet.
     */
    private static function scanObjectHandOffs(
        PhpParser\Node\Expr\CallLike $node,
        Aliases $aliases,
        FunctionLikeStorage $functionlike_storage,
    ): void {
        if ($node instanceof PhpParser\Node\Expr\StaticCall) {
            $is_hand_off = $node->class instanceof PhpParser\Node\Name
                && $node->name instanceof PhpParser\Node\Identifier
                && $node->name->toLowerString() === 'suspend'
                && strtolower(ClassLikeAnalyzer::getFQCLNFromNameObject($node->class, $aliases)) === 'fiber';
        } elseif ($node instanceof PhpParser\Node\Expr\MethodCall
            || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall
        ) {
            $is_hand_off = $node->name instanceof PhpParser\Node\Identifier
                && in_array($node->name->toLowerString(), ['send', 'throw', 'start', 'resume'], true);
        } else {
            return;
        }

        if (!$is_hand_off || $node->isFirstClassCallable() || $node->getArgs() === []) {
            return;
        }

        $functionlike_storage->hands_over_objects = true;

        $variables = (new PhpParser\NodeFinder())->findInstanceOf(
            $node->getArgs(),
            PhpParser\Node\Expr\Variable::class,
        );

        foreach ($variables as $variable) {
            if (!array_any(
                $functionlike_storage->params,
                static fn(FunctionLikeParameter $param): bool => $param->name === $variable->name,
            )) {
                $functionlike_storage->hands_over_this = true;
            }
        }
    }

    /**
     * The ids of the function-likes a call names: a function, a static method or the constructor of a class, or a
     * method of `$this`. Builtin functions are left out, unless they change the objects they are given: the
     * others write no global and no property of their arguments.
     *
     * @return list<lowercase-string>
     * @psalm-capabilities read-props|read-globals|write-globals
     */
    private static function getCalleeIds(
        Codebase $codebase,
        PhpParser\Node\Expr\CallLike $node,
        Aliases $aliases,
        FunctionLikeStorage $storage,
    ): array {
        if ($node instanceof PhpParser\Node\Expr\FuncCall && $node->name instanceof PhpParser\Node\Name) {
            $function_ids = [];

            foreach (self::getFunctionIds($node->name, $aliases) as $function_id) {
                if (!InternalCallMapHandler::inCallMap($function_id)
                    || ParamPropertyMutationResolver::isBuiltinWritingItsArguments($function_id)
                    || isset(GlobalAnalyzer::FUNCTIONS_RUNNING_HANDLERS[$function_id])
                ) {
                    $function_ids[] = $function_id;
                }
            }

            return $function_ids;
        }

        if (($node instanceof PhpParser\Node\Expr\StaticCall || $node instanceof PhpParser\Node\Expr\New_)
            && $node->class instanceof PhpParser\Node\Name
        ) {
            if ($node instanceof PhpParser\Node\Expr\New_) {
                $method_name = '__construct';
            } elseif ($node->name instanceof PhpParser\Node\Identifier) {
                $method_name = $node->name->name;
            } else {
                return [];
            }

            return self::getMethodIds(self::getClassName($codebase, $node->class, $aliases, $storage), $method_name);
        }

        if (($node instanceof PhpParser\Node\Expr\MethodCall
                || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall)
            && $node->var instanceof PhpParser\Node\Expr\Variable
            && $node->var->name === 'this'
            && $node->name instanceof PhpParser\Node\Identifier
            && $storage instanceof MethodStorage
        ) {
            return self::getMethodIds($storage->defining_fqcln, $node->name->name);
        }

        return [];
    }

    /**
     * @return list<lowercase-string>
     * @psalm-pure
     */
    private static function getMethodIds(?string $fq_class_name, string $method_name): array
    {
        return $fq_class_name === null || $fq_class_name === ''
            ? []
            : [strtolower($fq_class_name . '::' . $method_name)];
    }

    /**
     * The parent class of the class declaring the method or closure of $storage, as its scan recorded it
     *
     * @psalm-capabilities read-props
     */
    private static function getParentClass(Codebase $codebase, MethodStorage|FunctionStorage $storage): ?string
    {
        if ($storage->defining_fqcln === null
            || $storage->defining_fqcln === ''
            || !$codebase->classlike_storage_provider->has($storage->defining_fqcln)
        ) {
            return null;
        }

        return $codebase->classlike_storage_provider->get($storage->defining_fqcln)->parent_class;
    }

    /**
     * Records the calls the function-like of $storage passes its parameters, captured variables and, of a method,
     * `$this`, or properties of those to, or calls methods of them with (see FunctionLikeStorage::$param_calls)
     *
     * @param list<lowercase-string> $callee_ids the ids of getCalleeIds()
     */
    private static function scanParamCalls(
        Codebase $codebase,
        PhpParser\Node\Expr\CallLike $node,
        Aliases $aliases,
        FunctionLikeStorage $storage,
        array $callee_ids,
    ): void {
        // `$param->method(...)` only makes a callable
        if ($node->isFirstClassCallable()) {
            return;
        }

        [$receiver, $method] = match (true) {
            $node instanceof PhpParser\Node\Expr\MethodCall,
            $node instanceof PhpParser\Node\Expr\NullsafeMethodCall => [$node->var, $node->name],
            $node instanceof PhpParser\Node\Expr\StaticCall => [$node->class, $node->name],
            default => [null, null],
        };

        if ($receiver instanceof PhpParser\Node\Expr\Variable
            && is_string($receiver->name)
            && ($receiver->name !== 'this' || !$storage instanceof MethodStorage)
            && $method instanceof PhpParser\Node\Identifier
        ) {
            if (!self::isParamOrCapture($storage, $receiver->name)) {
                return;
            }

            $callee_ids = [strtolower('$' . $receiver->name . '::' . $method->name)];

            // a static method of the class of a parameter has no `$this`: only its arguments may be written
            if (!$node instanceof PhpParser\Node\Expr\StaticCall) {
                $storage->param_calls[] = [$receiver->name, $callee_ids[0], null, null];
            }
        } else {
            $callee_ids = self::getReceiverCalleeIds($codebase, $node, $aliases, $storage) ?: $callee_ids;

            if ($callee_ids === []) {
                return;
            }

            // `parent::method()`, or any other instance method called by the name of its class, runs on `$this`
            if ($node instanceof PhpParser\Node\Expr\StaticCall
                && $storage instanceof FunctionStorage
                && isset($storage->captured_vars['this'])
            ) {
                foreach ($callee_ids as $callee_id) {
                    $storage->param_calls[] = ['this', $callee_id, null, null];
                }
            }
        }

        foreach ($node->getArgs() as $offset => $arg) {
            // only named arguments can follow an unpacked one
            if ($arg->unpack) {
                continue;
            }

            $var = $arg->value;
            $path = [];
            $passes_property = true;

            // the property a by-reference parameter would write, or the first one whose items it would
            while ($var instanceof PhpParser\Node\Expr\ArrayDimFetch
                || $var instanceof PhpParser\Node\Expr\PropertyFetch
            ) {
                if ($var instanceof PhpParser\Node\Expr\PropertyFetch
                    && $var->name instanceof PhpParser\Node\Identifier
                ) {
                    array_unshift($path, $var->name->name);
                } else {
                    $path = [];
                    $passes_property = false;
                }

                $var = $var->var;
            }

            if ($var instanceof PhpParser\Node\Expr\StaticPropertyFetch
                && ($storage instanceof MethodStorage || $storage instanceof FunctionStorage)
            ) {
                $static_property_id = self::getWrittenStaticPropertyId($var);

                if ($static_property_id === null) {
                    continue;
                }

                $var_name = '::';
                $property = [$static_property_id, $var === $arg->value];
            } elseif ($var instanceof PhpParser\Node\Expr\Variable
                && is_string($var->name)
                && ($path || $var === $arg->value)
                && (($var->name === 'this' && $storage instanceof MethodStorage)
                    || self::isParamOrCapture($storage, $var->name))
            ) {
                $var_name = $var->name;
                $property = $path !== [] ? [implode('->', $path), $passes_property] : null;
            } else {
                continue;
            }

            foreach ($callee_ids as $callee_id) {
                $storage->param_calls[] = [$var_name, $callee_id, $arg->name->name ?? $offset, $property];
            }
        }
    }

    /**
     * The class a name in a `new` or a static call stands for, `self`, `static` and `parent` resolved in the method
     *
     * @psalm-capabilities read-props
     */
    private static function getClassName(
        Codebase $codebase,
        PhpParser\Node\Name $name,
        Aliases $aliases,
        FunctionLikeStorage $storage,
    ): ?string {
        $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameObject($name, $aliases);

        return match (strtolower($fq_class_name)) {
            'self', 'static' => $storage instanceof MethodStorage || $storage instanceof FunctionStorage
                ? $storage->defining_fqcln
                : null,
            'parent' => $storage instanceof MethodStorage || $storage instanceof FunctionStorage
                ? self::getParentClass($codebase, $storage)
                : null,
            default => $fq_class_name,
        };
    }

    /**
     * The ids of the methods a call on a property of `$this` (`$this->property::method`, the property resolved where
     * the call is analysed) or on a new object names
     *
     * @return list<lowercase-string>
     * @psalm-capabilities read-props
     */
    private static function getReceiverCalleeIds(
        Codebase $codebase,
        PhpParser\Node\Expr\CallLike $node,
        Aliases $aliases,
        FunctionLikeStorage $storage,
    ): array {
        if (!($node instanceof PhpParser\Node\Expr\MethodCall
                || $node instanceof PhpParser\Node\Expr\NullsafeMethodCall)
            || !$node->name instanceof PhpParser\Node\Identifier
        ) {
            return [];
        }

        $receiver = $node->var;

        if ($receiver instanceof PhpParser\Node\Expr\PropertyFetch
            && $receiver->var instanceof PhpParser\Node\Expr\Variable
            && $receiver->var->name === 'this'
            && $receiver->name instanceof PhpParser\Node\Identifier
            && $storage instanceof MethodStorage
        ) {
            return [strtolower('$this->' . $receiver->name->name . '::' . $node->name->name)];
        }

        if ($receiver instanceof PhpParser\Node\Expr\New_ && $receiver->class instanceof PhpParser\Node\Name) {
            return self::getMethodIds(
                self::getClassName($codebase, $receiver->class, $aliases, $storage),
                $node->name->name,
            );
        }

        return [];
    }

    /**
     * The id of a static property in MethodStorage::$static_property_mutations
     *
     * @psalm-capabilities read-props
     */
    public static function getWrittenStaticPropertyId(PhpParser\Node\Expr\StaticPropertyFetch $node): ?string
    {
        if (!$node->class instanceof PhpParser\Node\Name || !$node->name instanceof PhpParser\Node\Identifier) {
            return null;
        }

        $class_name = $node->class->getFirst();

        $written_class = $node->class->isUnqualified()
            && in_array(strtolower($class_name), ['self', 'static', 'parent'], true)
            ? strtolower($class_name)
            : strtolower($node->class->getAttribute('resolvedName') ?? $class_name);

        return $written_class . '::$' . $node->name->name;
    }

    /**
     * What a builtin function writes of the arguments of its call: those it takes by reference, or an item of those it
     * leaves an array
     *
     * @return list<PhpParser\Node\Expr>
     */
    public static function getArgumentsWrittenByBuiltin(
        PhpParser\Node\Expr\FuncCall $node,
        PhpParser\Node\Name $name,
        Aliases $aliases,
    ): array {
        $written = [];

        foreach (self::getFunctionIds($name, $aliases) as $function_id) {
            // these only move the internal pointer of the array, or read it
            if (in_array($function_id, ['reset', 'end', 'next', 'prev', 'each', 'extract'], true)) {
                continue;
            }

            foreach ($node->getArgs() as $offset => $arg) {
                if ($arg->unpack) {
                    continue;
                }

                $writes_variable = null;

                foreach (InternalCallMapHandler::getCallablesFromCallMap($function_id) ?? [] as $callable) {
                    $callable_writes_variable = ParamPropertyMutationResolver::writesArgumentByReference(
                        $callable->params ?? [],
                        $arg->name->name ?? $offset,
                    );

                    if ($callable_writes_variable !== null) {
                        $writes_variable = $callable_writes_variable || $writes_variable === true;
                    }
                }

                if ($writes_variable !== null) {
                    $written[] = $writes_variable ? $arg->value : new PhpParser\Node\Expr\ArrayDimFetch($arg->value);
                }
            }
        }

        return $written;
    }

    /**
     * Whether $name is a parameter of the function-like, other than a variadic one, or a variable it captures as a
     * closure
     *
     * @psalm-capabilities read-props
     */
    public static function isParamOrCapture(FunctionLikeStorage $storage, string $name): bool
    {
        if ($storage instanceof FunctionStorage && isset($storage->captured_vars[$name])) {
            return true;
        }

        foreach ($storage->params as $param) {
            if ($param->name === $name && !$param->is_variadic) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ids of the functions the name of a function call may refer to, or of the constants the name of a constant
     * fetch may: one declared in the namespace, or else the global one
     *
     * @return list<lowercase-string>
     * @psalm-capabilities read-props
     */
    public static function getFunctionIds(
        PhpParser\Node\Name $name,
        Aliases $aliases,
        bool $is_constant = false,
    ): array {
        if ($name->isFullyQualified()) {
            return [strtolower($name->toString())];
        }

        $first = strtolower($name->getFirst());
        $namespace_prefix = $aliases->namespace !== null && $aliases->namespace !== ''
            ? $aliases->namespace . '\\'
            : '';

        if ($name->isUnqualified()) {
            $imported = $is_constant
                ? $aliases->constants[$name->toString()] ?? null
                : $aliases->functions[$first] ?? null;
            if ($imported !== null) {
                return [strtolower($imported)];
            }

            return $namespace_prefix === '' ? [$first] : [strtolower($namespace_prefix . $name->toString()), $first];
        }

        if (isset($aliases->uses[$first])) {
            return [strtolower($aliases->uses[$first] . substr($name->toString(), strlen($first)))];
        }

        return [strtolower($namespace_prefix . $name->toString())];
    }

    private static function registerClassMapFunctionCall(
        Codebase $codebase,
        FileStorage $file_storage,
        FileScanner $file_scanner,
        Aliases $aliases,
        string $function_id,
        PhpParser\Node\Expr\FuncCall $node,
        ?FunctionLikeStorage $functionlike_storage,
        bool $skip_if_descendants,
        ?PhpParser\Comment\Doc $statement_doc_comment,
    ): void {
        foreach (InternalCallMapHandler::getCallablesFromCallMap($function_id) ?? [] as $callable) {
            assert($callable->params !== null);

            foreach ($callable->params as $function_param) {
                if ($function_param->type) {
                    /** @psalm-suppress UnusedMethodCall */
                    $function_param->type->queueClassLikesForScanning($codebase, $file_storage);
                }
            }

            if ($callable->return_type && !$callable->return_type->hasMixed()) {
                /** @psalm-suppress UnusedMethodCall */
                $callable->return_type->queueClassLikesForScanning($codebase, $file_storage);
            }
        }

        if ($node->isPartialFunctionApplication()) {
            return;
        }

        $args = ArgumentsAnalyzer::getCallMapArgs($function_id, $node->getArgs());

        if ($function_id === 'define') {
            self::registerDefine(
                $codebase,
                $file_storage,
                $file_scanner,
                $aliases,
                $node,
                $args,
                $functionlike_storage,
                $statement_doc_comment,
            );
        } elseif ($function_id === 'array_map') {
            self::queueClassOfCallback($codebase, $file_storage, $file_scanner, $args[0]->value ?? null);
        } elseif (in_array($function_id, ArgumentsAnalyzer::ARRAY_FILTERLIKE, true)) {
            self::queueClassOfCallback($codebase, $file_storage, $file_scanner, $args[1]->value ?? null);
        } elseif ($function_id === 'is_a' || $function_id === 'is_subclass_of') {
            $class = $args[1]->value ?? null;

            if ($class instanceof PhpParser\Node\Scalar\String_) {
                self::queueClassNamedByString($codebase, $file_storage, $class->value);
            }
        } elseif ($function_id === 'class_alias') {
            $class_name = isset($args[0]) ? AssertionFinder::getLiteralClassName($args[0]->value) : null;
            $alias_name = isset($args[1]) ? AssertionFinder::getLiteralClassName($args[1]->value) : null;

            if ($class_name !== null && $alias_name !== null && !$skip_if_descendants) {
                $codebase->classlikes->addClassAlias($class_name, $alias_name);
                $file_storage->classlike_aliases[$alias_name] = $class_name;

                if ($functionlike_storage !== null) {
                    $file_storage->has_declarations_in_bodies = true;
                }
            }
        } elseif ($functionlike_storage && in_array($function_id, FuncGetArgsVisitor::FUNCTIONS, true)) {
            $functionlike_storage->variadic = true;
        }
    }

    /**
     * Registers the constant a define() call defines, in the function-like of $functionlike_storage if there is one,
     * unless constants are hoisted, or else in the file
     *
     * @param array<int, PhpParser\Node\Arg> $args the arguments by the offset of their parameter
     */
    private static function registerDefine(
        Codebase $codebase,
        FileStorage $file_storage,
        FileScanner $file_scanner,
        Aliases $aliases,
        PhpParser\Node\Expr\FuncCall $node,
        array $args,
        ?FunctionLikeStorage $functionlike_storage,
        ?PhpParser\Comment\Doc $statement_doc_comment,
    ): void {
        if (!isset($args[0], $args[1])) {
            return;
        }

        $value = $args[1]->value;
        $type_provider = new NodeDataProvider();
        $const_name = ConstFetchAnalyzer::getConstName($args[0]->value, $type_provider, $codebase, $aliases);

        if ($const_name === null) {
            return;
        }

        $const_type = SimpleTypeInferer::infer($codebase, $type_provider, $value, $aliases);

        // the constant may have been defined before, with another value, unless it polyfills a native
        // constant, which has the value it is given
        $is_default = $node->getAttribute(self::DEFAULT_DEFINE_ATTRIBUTE) === true
            && !ConstFetchAnalyzer::isNative($const_name);

        if ($const_type !== null && $is_default) {
            $const_type = self::widenDefaultValue($const_type);
        }

        // a value depending on what another file declares, e.g. a constant scanned after this file or in another
        // process, is resolved when it is fetched, as for a `const` statement (see ReflectorVisitor::handleConst()):
        // a class constant whose own value depends on one is mixed until then
        $unresolved = ($const_type === null || $const_type->isMixed()) && !$is_default
            ? ExpressionResolver::getUnresolvedClassConstExpr($value, $aliases, null)
            : null;

        // allow docblocks to override the declared value to make constants in stubs configurable
        $doc_comment = $value->getDocComment();

        if ($doc_comment) {
            $var_comments = CommentAnalyzer::getTypeFromComment(
                $codebase,
                $doc_comment,
                $file_scanner,
                $aliases,
                on_error: CommentAnalyzer::ignoreError(...),
            );
            if (isset($var_comments[0]->type)) {
                $const_type = $var_comments[0]->type;
                $unresolved = null;
            }
        }

        $const_type ??= Type::getMixed();

        $defined_in_file = !$functionlike_storage || Config::getInstance()->hoist_constants;
        $earlier_const_type = $defined_in_file
            ? $file_storage->constants[$const_name] ?? null
            : $functionlike_storage->defined_constants[$const_name] ?? null;

        // defined in several branches, the constant has the value of one of the definitions
        $stored_const_type = Type::combineUnionTypes($earlier_const_type, $const_type);

        $earlier_unresolved = $defined_in_file ? $file_storage->unresolved_constants[$const_name] ?? null : null;

        if (!$defined_in_file) {
            $unresolved = null;
        } elseif ($earlier_const_type !== null && ($unresolved !== null || $earlier_unresolved !== null)) {
            // a condition of type bool makes the ternary the union of the definitions
            $unresolved = new UnresolvedTernary(
                new InferredType(Type::getBool()),
                $earlier_unresolved ?? new InferredType($earlier_const_type),
                $unresolved ?? new InferredType($const_type),
            );
        }

        $deprecated = $defined_in_file
            && $statement_doc_comment !== null
            && isset(DocComment::parsePreservingLength($statement_doc_comment, true)->tags['deprecated']);

        if ($defined_in_file) {
            if ($functionlike_storage !== null) {
                $file_storage->has_declarations_in_bodies = true;
            }

            $file_storage->constants[$const_name] = $stored_const_type;
            $file_storage->declaring_constants[$const_name] = $file_storage->file_path;

            if ($deprecated) {
                $file_storage->deprecated_constants[$const_name] = true;
            }

            if ($unresolved !== null) {
                $file_storage->unresolved_constants[$const_name] = $unresolved;
            }
        } else {
            $functionlike_storage->defined_constants[$const_name] = $stored_const_type;
        }

        $codebase->scanner->registerConstant($file_storage, $const_name, $const_type, $stored_const_type);

        // the constants of a namespace are known in every file, like its classes
        if (($codebase->register_stub_files
            || $codebase->register_autoload_files
            || $codebase->all_constants_global
            || ($defined_in_file && str_contains($const_name, '\\'))
            ) && (!defined($const_name) || !$const_type->isMixed())
        ) {
            $codebase->addGlobalConstantType($const_name, $stored_const_type);

            if ($deprecated) {
                $codebase->addDeprecatedGlobalConstant($const_name);
            }

            // a type known now replaces what an earlier definition left to resolve
            if ($unresolved !== null) {
                $codebase->addUnresolvedGlobalConstant($const_name, $unresolved);
            } else {
                $codebase->removeUnresolvedGlobalConstant($const_name);
            }
        }
    }

    /**
     * Queues the class of the method a callback names for scanning: `'Foo::bar'`, `['Foo', 'bar']`,
     * `Foo::class . '::bar'`
     */
    private static function queueClassOfCallback(
        Codebase $codebase,
        FileStorage $file_storage,
        FileScanner $file_scanner,
        ?PhpParser\Node\Expr $callback,
    ): void {
        if (!$callback instanceof PhpParser\Node\Scalar\String_
            && !$callback instanceof PhpParser\Node\Expr\Array_
            && !$callback instanceof PhpParser\Node\Expr\BinaryOp\Concat
        ) {
            return;
        }

        foreach (CallAnalyzer::getFunctionIdsFromCallableArg($file_scanner, $callback) as $function_id) {
            [$fq_class_name, $method_name] = explode('::', $function_id) + [1 => null];

            if ($method_name !== null
                && !in_array(strtolower($fq_class_name), ['self', 'parent', 'static'], true)
            ) {
                self::queueClassNamedByString($codebase, $file_storage, $fq_class_name);
            }
        }
    }

    private static function queueClassNamedByString(
        Codebase $codebase,
        FileStorage $file_storage,
        string $fq_class_name,
    ): void {
        $fq_class_name = ltrim($fq_class_name, '\\');

        // no class has such a name, and the array key would be an int: is_a($value, '123')
        if ($fq_class_name === '' || is_numeric($fq_class_name)) {
            return;
        }

        $codebase->scanner->queueClassLikeForScanning($fq_class_name);
        $file_storage->referenced_classlikes[strtolower($fq_class_name)] = $fq_class_name;
    }

    public static function visitInclude(
        Codebase $codebase,
        FileStorage $file_storage,
        PhpParser\Node\Expr\Include_ $stmt,
        bool $scan_deep,
    ): void {
        $config = Config::getInstance();

        if (!$config->allow_includes) {
            throw new FileIncludeException(
                'File includes are not allowed per your Psalm config - check the allowFileIncludes flag.',
            );
        }

        foreach (self::getIncludablePathExprs($stmt->expr) as $path_expr) {
            $path_to_file = IncludeAnalyzer::getIncludedFilePath(
                $path_expr,
                null,
                $file_storage->file_path,
                $config,
                scanned_file: $file_storage,
            );

            if ($path_to_file === null || $file_storage->file_path === $path_to_file) {
                continue;
            }

            if (!$codebase->fileExists($path_to_file)) {
                // the include has to be found once the file is there
                $codebase->scanner->doNotCacheCurrentFile();

                continue;
            }

            if ($scan_deep) {
                $codebase->scanner->addFileToDeepScan($path_to_file);
            } else {
                $codebase->scanner->addFileToShallowScan($path_to_file);
            }

            $file_storage->required_file_paths[strtolower($path_to_file)] = $path_to_file;
        }
    }

    /**
     * Each branch of a ternary may be the included path, depending on runtime values
     *
     * @return list<PhpParser\Node\Expr>
     * @psalm-mutation-free
     */
    public static function getIncludablePathExprs(PhpParser\Node\Expr $expr): array
    {
        if ($expr instanceof PhpParser\Node\Expr\Ternary) {
            return [
                ...self::getIncludablePathExprs($expr->if ?? $expr->cond),
                ...self::getIncludablePathExprs($expr->else),
            ];
        }

        return [$expr];
    }
}
