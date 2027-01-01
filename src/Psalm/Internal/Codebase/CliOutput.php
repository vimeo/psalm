<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Issue\CliOnlyCall;
use Psalm\Issue\CliOnlyInstancesUnguarded;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TaintKind;

use function array_fill_keys;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function in_array;
use function is_string;
use function strtolower;

/**
 * What the code that only runs from the command line prints goes to a terminal, not to an HTML response: in the
 * function-likes with `@psalm-cli-only`, the methods of the classes with it, the code a PHP_SAPI check guards, and
 * the closures in their bodies, what echo, print, die, exit, printf(), vprintf(), var_dump(), debug_zval_dump(), and
 * print_r() and var_export() not returning it print isn't an HTML sink, nor what an unpacked array gives them. They
 * stay sinks of the other taints (secrets), and the values stay tainted elsewhere. Such code is only called from code
 * only running from the command line too.
 *
 * The instances of a class with `@psalm-cli-only-instances` only exist in command-line processes: its constructor and
 * the method unserialize() calls start with a PHP_SAPI check (checkInstanceGuard()). The code that can only run with
 * one (its instance methods, and the function-likes with a parameter requiring one) runs from the command line too,
 * and so does the code calling it.
 *
 * @internal
 */
final class CliOutput
{
    /** The taints that aren't reported for what such code prints */
    public const HTML_TAINTS = TaintKind::INPUT_HTML | TaintKind::INPUT_HAS_QUOTES;

    /** The taints that are sinks of what echo, print and exit print */
    private const PRINTED_TAINTS = self::HTML_TAINTS | TaintKind::USER_SECRET | TaintKind::SYSTEM_SECRET;

    /**
     * The attribute of the arguments of a call printing them: true in code only running from the command line, the id
     * of the method the call is in if only the whole code base tells (see addPrintSink()), else false
     */
    public const PRINTED_ATTRIBUTE = 'cliOutputPrinted';

    /**
     * The builtin functions printing their arguments => the offset of the argument making them return it instead
     */
    private const PRINTING_FUNCTIONS = [
        'printf' => null,
        'vprintf' => null,
        'var_dump' => null,
        'debug_zval_dump' => null,
        'print_r' => 1,
        'var_export' => 1,
    ];

    /** The SAPIs running scripts from the command line */
    private const CLI_SAPIS = ['cli', 'phpdbg'];

    /**
     * The methods running on an object of a class with `@psalm-cli-only-instances` that no guard checked yet: each of
     * them has to start with the guard (see checkInstanceGuard())
     */
    private const INSTANCE_GUARDS = ['__construct', '__unserialize', '__wakeup'];

    /**
     * Whether the code being analyzed only runs from the command line: that of a function-like with `@psalm-cli-only`
     * or requiring an instance of a class with `@psalm-cli-only-instances`, of a method of a class with the former, of
     * an instance method of a class with the latter, the top-level code of a file a plugin marked (or included from
     * such code), the functions and classes only loaded from the command line (see isCliOnlyLoaded()), the code a
     * PHP_SAPI or php_sapi_name() check guards, or a closure or an anonymous class in them
     */
    public static function isInCliOnlyCode(StatementsAnalyzer $statements_analyzer, Context $context): bool
    {
        if (self::isNarrowedToCli($context) || $context->in_cli_only_class) {
            return true;
        }

        $codebase = $statements_analyzer->codebase;
        $source = $statements_analyzer->getSource();

        // a closure runs in the process of the code creating it
        while ($source instanceof ClosureAnalyzer) {
            $closure_storage = $source->getFunctionLikeStorage($statements_analyzer);
            if (($closure_storage->flags & FunctionLikeStorage::CLI_ONLY) !== 0 || self::requiresCliOnlyInstance($codebase, $closure_storage)) {
                return true;
            }

            $source = $source->getSource();
            if ($source instanceof StatementsAnalyzer) {
                $source = $source->getSource();
            }
        }

        if ($source instanceof FileAnalyzer || $source instanceof NamespaceAnalyzer) {
            return $statements_analyzer->getFileAnalyzer()->cli_only;
        }

        if (!$source instanceof FunctionLikeAnalyzer) {
            return false;
        }

        $storage = $source->getFunctionLikeStorage($statements_analyzer);
        if (($storage->flags & FunctionLikeStorage::CLI_ONLY) !== 0 || self::requiresCliOnlyInstance($codebase, $storage)) {
            return true;
        }

        if (!$source instanceof MethodAnalyzer) {
            return $storage instanceof FunctionStorage && ($storage->flags & FunctionLikeStorage::CLI_ONLY_LOADED) !== 0;
        }

        $class = $context->self; // For a trait method, this is the class that uses the trait.
        return $class !== null
            && $codebase->classlike_storage_provider->has($class)
            && self::isMethodOfCliOnlyClass($codebase, $storage, $class);
    }

    /**
     * Whether the annotations of the class make the method, which may be one of a trait it uses, only run from the
     * command line
     *
     * @psalm-capabilities read-props
     */
    public static function isMethodOfCliOnlyClass(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        string $fq_class_name,
    ): bool {
        return ($codebase->classlike_storage_provider->get($fq_class_name)->flags & ClassLikeStorage::CLI_ONLY) !== 0
            || self::runsOnCliOnlyInstance($codebase, $storage, $fq_class_name);
    }

    /**
     * Adds the sink of what echo, print or exit prints. In the code of a method that isn't known to only run from the
     * command line, it is only known once the whole code base is analyzed whether its HTML taints are sinks: the
     * private methods only the code doing so calls only run from it too (see getCliOnlyMethods()).
     */
    public static function addPrintSink(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        TaintFlowGraph $graph,
        string $printer,
        int $offset,
        CodeLocation $location,
    ): void {
        $cli_only = self::isInCliOnlyCode($statements_analyzer, $context);
        $sink = DataFlowNode::getForCallableArg(
            'builtin',
            $printer,
            $offset,
            $location,
            self::PRINTED_TAINTS & ~($cli_only ? self::HTML_TAINTS : 0),
        );
        $graph->addSink($sink);

        if (!$cli_only
            && $context->calling_method_id !== null
            && $statements_analyzer->codebase->code_use_graph->recordsEdges()
        ) {
            $graph->addCliOutputSink($sink->id, $context->calling_method_id);
        }
    }

    /**
     * Whether a method of the analyzed code is known to only run from the command line, by an annotation of its own or
     * of its class
     *
     * @psalm-capabilities read-props
     */
    public static function declaresCliOnlyMethods(Codebase $codebase): bool
    {
        foreach ($codebase->classlike_storage_provider->getAll() as $class_storage) {
            if (($class_storage->flags & ClassLikeStorage::USER_DEFINED) === 0) {
                continue;
            }

            if (($class_storage->flags & ClassLikeStorage::CLI_ONLY) !== 0 || ($class_storage->flags & ClassLikeStorage::CLI_ONLY_INSTANCES) !== 0) {
                return true;
            }

            foreach ($class_storage->methods as $method_storage) {
                if (($method_storage->flags & FunctionLikeStorage::CLI_ONLY) !== 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The methods of $method_ids that only run from the command line: private methods the code use graph only reaches
     * through the methods known to only run from it. Any other code, a call with a dynamic name in it included, can't
     * reach them.
     *
     * @param array<string, true> $method_ids
     * @return array<lowercase-string, true> the method ids
     * @psalm-capabilities read-props
     */
    public static function getCliOnlyMethods(Codebase $codebase, array $method_ids): array
    {
        [$cli_only, $private] = self::getMethodNodes($codebase);

        $private_methods = array_filter($private);
        if ($cli_only === [] || array_intersect_key(array_flip($private_methods), $method_ids) === []) {
            return [];
        }

        $methods = [];
        // a call with a dynamic name only matters to the walk when it may call a private method: any other method is
        // an entry point of its own
        $reached = $codebase->code_use_graph->getOnlyReachableThrough(
            $cli_only,
            static fn(string $node_id): bool => !array_key_exists($node_id, $private),
            $codebase->classlikes->getPotentialDynamicMethodCalls(
                $codebase->analyzer->getMixedMemberNames(),
                $private_methods,
            ),
        );
        foreach ($reached as $node_id => $_) {
            $method_id = $private[$node_id] ?? null;
            if ($method_id !== null && isset($method_ids[$method_id])) {
                $methods[$method_id] = true;
            }
        }

        return $methods;
    }

    /**
     * The nodes of the private methods (and of their returns), the edges to which are all getCliOnlyMethods() reads of
     * the code use graph: any other node it walks through is an entry point of its own
     *
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    public static function getPrivateMethodNodes(Codebase $codebase): array
    {
        return array_fill_keys(array_keys(self::getMethodNodes($codebase)[1]), true);
    }

    /**
     * The nodes of the methods known to only run from the command line, and those of the private methods (and of their
     * returns, which don't stand for a method of their own)
     *
     * @return array{array<string, true>, array<string, lowercase-string|null>}
     * @psalm-capabilities read-props
     */
    private static function getMethodNodes(Codebase $codebase): array
    {
        $cli_only = [];
        $private = [];
        foreach ($codebase->classlike_storage_provider->getAll() as $class_storage) {
            if (($class_storage->flags & ClassLikeStorage::USER_DEFINED) === 0) {
                continue;
            }

            foreach ($class_storage->appearing_method_ids as $method_name => $appearing_method_id) {
                $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;
                if ($declaring_method_id === null
                    || strtolower($appearing_method_id->fq_class_name) !== strtolower($class_storage->name)
                    || !$codebase->classlike_storage_provider->has($declaring_method_id->fq_class_name)
                ) {
                    continue;
                }

                $method_storage = $codebase->classlike_storage_provider->get($declaring_method_id->fq_class_name)
                    ->methods[$declaring_method_id->method_name] ?? null;
                if ($method_storage === null) {
                    continue;
                }

                $method_id = strtolower($class_storage->name . '::' . $method_name);
                if (($class_storage->flags & ClassLikeStorage::CLI_ONLY) !== 0
                    || ($method_storage->flags & FunctionLikeStorage::CLI_ONLY) !== 0
                    || self::requiresCliOnlyInstance($codebase, $method_storage)
                    || self::runsOnCliOnlyInstance($codebase, $method_storage, $class_storage->name)
                ) {
                    $cli_only[CodeUseGraph::functionLikeNode($method_id)] = true;
                } elseif (($class_storage->details?->trait_visibility_map[$method_name] ?? $method_storage->visibility)
                    === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                ) {
                    $private[CodeUseGraph::functionLikeNode($method_id)] = $method_id;
                    // using the return value calls the method: only the method itself tells if it runs elsewhere
                    $private[CodeUseGraph::functionLikeReturnNode($method_id)] = null;
                }
            }
        }

        return [$cli_only, $private];
    }

    /**
     * Whether a PHP_SAPI or php_sapi_name() check, or a function or method asserting PHP_SAPI, narrowed the SAPI to the
     * command line
     *
     * @psalm-capabilities read-props
     */
    public static function isNarrowedToCli(Context $context): bool
    {
        $sapi_type = $context->vars_in_scope[Context::PHP_SAPI_VAR_ID] ?? null;
        if ($sapi_type === null) {
            return false;
        }

        foreach ($sapi_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString || !in_array($atomic->value, self::CLI_SAPIS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the instances of the class, or of a class it extends, only exist in command-line processes
     * (`@psalm-cli-only-instances`)
     *
     * @psalm-capabilities read-props
     */
    public static function hasCliOnlyInstances(Codebase $codebase, string $fq_class_name): bool
    {
        $provider = $codebase->classlike_storage_provider;
        if (!$provider->has($fq_class_name)) {
            return false;
        }

        $storage = $provider->get($fq_class_name);
        if (($storage->flags & ClassLikeStorage::CLI_ONLY_INSTANCES) !== 0) {
            return true;
        }

        foreach ($storage->parent_classes as $parent_class) {
            if ($provider->has($parent_class) && ($provider->get($parent_class)->flags & ClassLikeStorage::CLI_ONLY_INSTANCES) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether only command-line processes load the class-like: a plugin says so of it, or of a class or an interface it
     * extends or implements, without which PHP can't declare it. A trait it uses says nothing: code that may run
     * outside of the command line using a trait of a test suite is no reason to trust that code.
     *
     * @psalm-capabilities read-props
     */
    public static function isCliOnlyLoaded(Codebase $codebase, string $fq_class_name): bool
    {
        $provider = $codebase->classlike_storage_provider;
        if (!$provider->has($fq_class_name)) {
            return false;
        }

        $storage = $provider->get($fq_class_name);
        if (($storage->flags & ClassLikeStorage::CLI_ONLY_LOADED) !== 0) {
            return true;
        }

        foreach ([$storage->parent_classes, $storage->class_implements, $storage->parent_interfaces] as $ancestors) {
            foreach ($ancestors as $ancestor) {
                if ($provider->has($ancestor) && ($provider->get($ancestor)->flags & ClassLikeStorage::CLI_ONLY_LOADED) !== 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the function-like only runs with an instance of a class with `@psalm-cli-only-instances`: the native type
     * of one of its parameters requires one (alone or in an intersection), and the parameter has no default, isn't
     * nullable and isn't variadic. Without one, PHP throws a TypeError before the body runs, however it is called. A
     * docblock type proves nothing: PHP doesn't check it.
     *
     * @psalm-capabilities read-props
     */
    public static function requiresCliOnlyInstance(Codebase $codebase, FunctionLikeStorage $storage): bool
    {
        foreach ($storage->params as $param) {
            if (($param->flags & FunctionLikeParameter::IS_OPTIONAL) !== 0
                || ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0
                || $param->signature_type === null
                || !$param->signature_type->isSingleAtomic()
            ) {
                continue;
            }

            $atomic = $param->signature_type->getSingleAtomic();
            if (!$atomic instanceof TNamedObject) {
                continue;
            }

            foreach ([$atomic, ...$atomic->extra_types] as $part) {
                if ($part instanceof TNamedObject && self::hasCliOnlyInstances($codebase, $part->value)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the method runs on an instance of the class, which has `@psalm-cli-only-instances`, as `$this`: it isn't
     * static, and it isn't one of the methods guarding the instances (the constructor, `__unserialize()` and
     * `__wakeup()`), which run on an object not checked yet
     *
     * @psalm-capabilities read-props
     */
    private static function runsOnCliOnlyInstance(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        string $fq_class_name,
    ): bool {
        return $storage instanceof MethodStorage
            && ($storage->flags & FunctionLikeStorage::IS_STATIC) === 0
            && $storage->cased_name !== null
            && !in_array(strtolower($storage->cased_name), self::INSTANCE_GUARDS, true)
            && self::hasCliOnlyInstances($codebase, $fq_class_name);
    }

    /**
     * Marks the arguments of a call of a builtin function printing them (see PRINTED_ATTRIBUTE). The mark is written
     * on every analysis of the call: the nodes of a trait method are analyzed once for each class using it, and only
     * some of them may be command-line code.
     *
     * @param array<array-key, Arg> $args
     */
    public static function markPrintedArgs(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ?string $function_id,
        array $args,
    ): void {
        if ($function_id === null
            || !array_key_exists($function_id, self::PRINTING_FUNCTIONS)
            || !$statements_analyzer->taint_flow_graph
        ) {
            return;
        }

        $return_offset = self::PRINTING_FUNCTIONS[$function_id];
        $printed = true;
        if ($return_offset !== null) {
            foreach ($args as $offset => $arg) {
                if ($offset === $return_offset && !$arg->unpack) {
                    // what it returns may go anywhere: only a literal false makes it print
                    $return_type = $statements_analyzer->node_data->getType($arg->value);
                    $printed = $return_type !== null && $return_type->isFalse();
                } elseif ($offset <= $return_offset && $arg->unpack) {
                    // the unpacked array may hold the argument making it return what it prints
                    $printed = false;
                }
            }
        }

        if ($printed && !self::isInCliOnlyCode($statements_analyzer, $context)) {
            $printed = $statements_analyzer->codebase->code_use_graph->recordsEdges()
                ? $context->calling_method_id ?? false
                : false;
        }

        // an unpacked array holds arguments it prints: else, it holds the one making it return them
        foreach ($args as $offset => $arg) {
            if ($offset !== $return_offset && $arg->name === null) {
                $arg->value->setAttribute(self::PRINTED_ATTRIBUTE, $printed);
            }
        }
    }

    /**
     * Whether the method only runs from the command line: it has `@psalm-cli-only`, or the class it appears in does
     *
     * @psalm-capabilities read-props
     */
    public static function isCliOnlyMethod(Codebase $codebase, MethodIdentifier $method_id): bool
    {
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        if ($declaring_method_id === null) {
            return false;
        }

        if (($codebase->methods->getStorage($declaring_method_id)->flags & FunctionLikeStorage::CLI_ONLY) !== 0) {
            return true;
        }

        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

        return $appearing_method_id !== null
            && $codebase->classlike_storage_provider->has($appearing_method_id->fq_class_name)
            && ($codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name)->flags & ClassLikeStorage::CLI_ONLY) !== 0;
    }

    /**
     * Reports the call of a method only running from the command line from code that may not. Calling it with an
     * instance of a class with `@psalm-cli-only-instances` (its receiver or a parameter requiring one) is fine: the
     * caller holds one, so it runs from the command line too.
     */
    public static function checkMethodCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        MethodIdentifier $method_id,
        CodeLocation $code_location,
    ): void {
        $codebase = $statements_analyzer->codebase;
        if (!self::isCliOnlyMethod($codebase, $method_id)) {
            return;
        }

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        if ($declaring_method_id === null) {
            return;
        }

        $storage = $codebase->methods->getStorage($declaring_method_id);
        if (self::requiresCliOnlyInstance($codebase, $storage)
            || self::runsOnCliOnlyInstance($codebase, $storage, $method_id->fq_class_name)
        ) {
            return;
        }

        self::checkCall(
            $statements_analyzer,
            $context,
            'method ' . $codebase->methods->getCasedMethodId($method_id) . '()',
            $code_location,
        );
    }

    /**
     * Reports the instantiation of a class only running from the command line, or with such a constructor, from code
     * that may not
     */
    public static function checkInstantiation(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        ClassLikeStorage $storage,
        New_ $stmt,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $constructor_id = new MethodIdentifier($storage->name, '__construct');

        $declaring_constructor_id = $codebase->methods->getDeclaringMethodId($constructor_id);
        if ($declaring_constructor_id !== null
            && self::requiresCliOnlyInstance($codebase, $codebase->methods->getStorage($declaring_constructor_id))
        ) {
            // the code creating it passes an instance of a class with `@psalm-cli-only-instances`
            return;
        }

        if (($storage->flags & ClassLikeStorage::CLI_ONLY) !== 0) {
            $callee = 'class ' . $storage->name;
        } elseif (self::isCliOnlyMethod($codebase, $constructor_id)) {
            $callee = 'method ' . $codebase->methods->getCasedMethodId($constructor_id) . '()';
        } else {
            return;
        }

        self::checkCall($statements_analyzer, $context, $callee, new CodeLocation($statements_analyzer, $stmt));
    }

    /**
     * Reports the call of code only running from the command line from code that may not
     *
     * @param string $callee what is called, as written in the issue: `function f()`, `method A::f()`, `class A`
     */
    public static function checkCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $callee,
        CodeLocation $code_location,
    ): void {
        if ($context->collect_initializations
            || self::isInCliOnlyCode($statements_analyzer, $context)
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new CliOnlyCall(
                'The ' . $callee . ' only runs from the command line (@psalm-cli-only), but this code may run'
                    . ' outside of it: mark it @psalm-cli-only too, or check that PHP_SAPI === \'cli\' first',
                $code_location,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The methods the method overrides or implements that may run outside of the command line, when it only runs from
     * it: a call of one of them can run it, and checkMethodCall() only sees the method a call names. It has to start
     * with a check that it runs from the command line then (see checkGuardedOverride()). Methods only running on an
     * instance of a class with `@psalm-cli-only-instances`, or requiring one, need none: their callers hold one.
     * Neither do those of a class that only exists in command-line processes: no other code can run them. Neither do
     * the methods of traits: a trait is no type to call them through, and its own calls are analysed in the class using
     * it, where they reach this method.
     *
     * @return list<MethodIdentifier>
     * @psalm-capabilities read-props
     */
    public static function getOverridesOutsideCli(Codebase $codebase, MethodStorage $storage, Context $context): array
    {
        if ($context->in_cli_only_class
            || $context->self === null
            || $storage->cased_name === null
            || !$codebase->classlike_storage_provider->has($context->self)
        ) {
            return [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($context->self);
        $method_name = strtolower($storage->cased_name);
        if (!isset($class_storage->overridden_method_ids[$method_name])
            || !self::isCliOnlyMethod($codebase, new MethodIdentifier($class_storage->name, $method_name))
            || self::requiresCliOnlyInstance($codebase, $storage)
            || self::runsOnCliOnlyInstance($codebase, $storage, $class_storage->name)
        ) {
            return [];
        }

        $overrides = [];
        foreach ($class_storage->overridden_method_ids[$method_name] as $overridden_method_id) {
            $overridden_storage = $codebase->methods->getStorage($overridden_method_id);
            if (($codebase->classlike_storage_provider->get($overridden_method_id->fq_class_name)->flags & ClassLikeStorage::IS_TRAIT) === 0
                && !self::isCliOnlyMethod($codebase, $overridden_method_id)
                && !self::requiresCliOnlyInstance($codebase, $overridden_storage)
                && !self::runsOnCliOnlyInstance($codebase, $overridden_storage, $overridden_method_id->fq_class_name)
            ) {
                $overrides[] = $overridden_method_id;
            }
        }

        return $overrides;
    }

    /**
     * Reports a method only running from the command line that overrides methods that may not (see
     * getOverridesOutsideCli()) without starting with a check that it runs from the command line: its first statement
     * has to throw, or leave the SAPI narrowed to the command line, like `if (PHP_SAPI !== 'cli') { throw ...; }`
     *
     * @param non-empty-list<MethodIdentifier> $overrides
     */
    public static function checkGuardedOverride(
        StatementsAnalyzer $statements_analyzer,
        ClassMethod $method,
        string $cased_method_id,
        array $overrides,
    ): void {
        $guard = $method->stmts[0] ?? null;
        if ($guard !== null
            && (($guard instanceof Expression && $guard->expr instanceof Throw_)
                || $statements_analyzer->cli_instance_guarded)
        ) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        foreach ($overrides as $overridden_method_id) {
            IssueBuffer::maybeAdd(
                new CliOnlyCall(
                    'The method ' . $cased_method_id . '() only runs from the command line (@psalm-cli-only), but'
                        . ' overrides ' . $codebase->methods->getCasedMethodId($overridden_method_id) . '(), whose'
                        . ' calls may run it outside of it: mark that one @psalm-cli-only too, or start this one with'
                        . ' a check that it runs from the command line, like if (PHP_SAPI !== \'cli\') { throw ...; }',
                    new CodeLocation($statements_analyzer, $method->name),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Reports a class with `@psalm-cli-only-instances` whose instances could exist outside of the command line. The
     * guards are the constructor and the method unserialize() calls (`__unserialize()`, or `__wakeup()` without it),
     * which checkInstanceGuard() checks: the class has to declare them, and be final, or a subclass could add a
     * constructor or an `__unserialize()` of its own. It can't implement Serializable, whose unserialize() runs on an
     * object created without the constructor and before `__wakeup()`.
     *
     * @param array<string> $suppressed_issues
     */
    public static function checkCliOnlyInstancesClass(
        ClassLikeStorage $storage,
        array $suppressed_issues,
    ): void {
        if (($storage->flags & ClassLikeStorage::CLI_ONLY_INSTANCES) === 0) {
            return;
        }

        $problems = [];

        if (($storage->flags & ClassLikeStorage::FINAL) === 0) {
            $problems[] = 'it isn\'t final, so a subclass could add a constructor or an __unserialize() without'
                . ' a guard';
        }

        if (isset($storage->class_implements['serializable'])) {
            $problems[] = 'it implements Serializable, whose unserialize() runs on an object no guard checked';
        }

        if (!self::declaresMethod($storage, '__construct')) {
            $problems[] = 'it doesn\'t declare a constructor';
        }

        $unserialize_method = isset($storage->declaring_method_ids['__wakeup'])
            && !isset($storage->declaring_method_ids['__unserialize'])
            ? '__wakeup'
            : '__unserialize';
        if (!self::declaresMethod($storage, $unserialize_method)) {
            $problems[] = 'it doesn\'t declare ' . $unserialize_method . '(), which unserialize() calls instead of'
                . ' the constructor';
        }

        $location = $storage->location ?? $storage->stmt_location;
        if ($location === null) {
            return;
        }

        foreach ($problems as $problem) {
            IssueBuffer::maybeAdd(
                new CliOnlyInstancesUnguarded(
                    'The instances of ' . $storage->name . ' may exist outside of the command line'
                        . ' (@psalm-cli-only-instances): ' . $problem,
                    $location,
                ),
                $suppressed_issues,
            );
        }
    }

    /**
     * Whether the method guards the instances of a class with `@psalm-cli-only-instances` (see checkInstanceGuard()):
     * the class's constructor, or the method unserialize() calls
     *
     * @psalm-capabilities read-props
     */
    public static function isInstanceGuard(Codebase $codebase, MethodStorage $storage, Context $context): bool
    {
        if ($context->collect_initializations
            || $context->self === null
            || $storage->cased_name === null
            || !$codebase->classlike_storage_provider->has($context->self)
        ) {
            return false;
        }

        $class_storage = $codebase->classlike_storage_provider->get($context->self);
        $method_name = strtolower($storage->cased_name);

        return ($class_storage->flags & ClassLikeStorage::CLI_ONLY_INSTANCES) !== 0
            && in_array($method_name, self::INSTANCE_GUARDS, true)
            && ($method_name !== '__wakeup' || !isset($class_storage->declaring_method_ids['__unserialize']));
    }

    /**
     * Reports a guard of the instances of a class with `@psalm-cli-only-instances` (see isInstanceGuard()) that doesn't
     * start with the guard: its first statement has to throw, or leave the SAPI narrowed to the command line, like
     * `if (PHP_SAPI !== 'cli') { throw ...; }` or a call of a function asserting `'cli' PHP_SAPI`, without using the
     * object (`$this`, a closure binding it, a call through `self::`, `static::` or `parent::`). A promoted constructor
     * property can't have hooks, which run before the body.
     */
    public static function checkInstanceGuard(StatementsAnalyzer $statements_analyzer, ClassMethod $method): void
    {
        $guard = $method->stmts[0] ?? null;

        if ($guard === null) {
            $problem = 'it is empty';
        } elseif (!($guard instanceof Expression && $guard->expr instanceof Throw_)
            && !$statements_analyzer->cli_instance_guarded
        ) {
            $problem = 'its first statement doesn\'t check that PHP_SAPI is \'cli\'';
        } elseif (self::usesThis($guard)) {
            $problem = 'its first statement uses $this before the check';
        } else {
            $problem = null;
            foreach ($method->params as $param) {
                if ($param->hooks !== []) {
                    $problem = 'the hooks of its promoted property $'
                        . ($param->var instanceof Variable && is_string($param->var->name) ? $param->var->name : '')
                        . ' run before the check';
                    break;
                }
            }
        }

        if ($problem === null) {
            return;
        }

        IssueBuffer::maybeAdd(
            new CliOnlyInstancesUnguarded(
                'The method ' . $method->name->name . '() of a class with @psalm-cli-only-instances has to start'
                    . ' with a check that it runs from the command line, like if (PHP_SAPI !== \'cli\')'
                    . ' { throw ...; }, before using $this: ' . $problem,
                new CodeLocation($statements_analyzer, $method->name),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Whether the method appears in the class: declared in it, or in a trait it uses
     *
     * @psalm-mutation-free
     */
    private static function declaresMethod(ClassLikeStorage $storage, string $method_name): bool
    {
        return isset($storage->appearing_method_ids[$method_name])
            && strtolower($storage->appearing_method_ids[$method_name]->fq_class_name) === strtolower($storage->name);
    }

    /**
     * Whether the statement may use the object of the method it starts
     */
    private static function usesThis(Stmt $stmt): bool
    {
        return (new NodeFinder())->findFirst(
            $stmt,
            static fn(Node $node): bool => ($node instanceof Variable
                    && (!is_string($node->name) || $node->name === 'this'))
                || ($node instanceof StaticCall
                    && $node->class instanceof Name
                    && in_array($node->class->toLowerString(), ['self', 'static', 'parent'], true))
                || (($node instanceof Closure || $node instanceof ArrowFunction) && !$node->static),
        ) !== null;
    }
}
