<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\ComplicatedExpressionException;
use Psalm\FileSource;
use Psalm\Internal\Algebra;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CalledOverridesResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallProhibitionAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ParamPropertyMutationResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\UnionReceiverAssertions;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Clause;
use Psalm\Internal\Codebase\AssertionsFromInheritanceResolver;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateLowerBoundInference;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Issue\ArgumentTypeCoercion;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\InvalidScalarArgument;
use Psalm\Issue\MixedArgumentTypeCoercion;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\Issue\RedundantCondition;
use Psalm\Issue\RedundantConditionGivenDocblockType;
use Psalm\Issue\TypeDoesNotContainType;
use Psalm\Issue\UndefinedFunction;
use Psalm\Issue\WrongCaseFunction;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\BinaryOp\VirtualIdentical;
use Psalm\Node\Expr\VirtualConstFetch;
use Psalm\Node\VirtualIdentifier;
use Psalm\Node\VirtualName;
use Psalm\Plugin\EventHandler\Event\AfterMethodCallAnalysisEvent;
use Psalm\StatementsSource;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsLooselyEqual;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\Possibilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\Scalar;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Reconciler;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_column;
use function array_count_values;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_first;
use function array_keys;
use function array_map;
use function array_merge;
use function array_pop;
use function array_reverse;
use function array_shift;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function preg_match;
use function preg_replace;
use function spl_object_id;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strtolower;
use function substr;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
abstract class CallAnalyzer
{
    /** Set on the instance call a static call is analysed as, to the static call */
    public const FORWARDED_STATIC_CALL_ATTRIBUTE = 'psalmForwardedStaticCall';

    /**
     * Set on the instance call a static call through a `@mixin` is analysed as, to the class using the mixin (with its
     * template params), whose return type provider types the call first
     */
    public const STATIC_MIXIN_HOST_ATTRIBUTE = 'psalmStaticMixinHost';

    /**
     * Set on the instance call a static call through a generic `@mixin` is analysed as, to the class the static call
     * names and the mixin it found the method on
     */
    public const STATIC_MIXIN_ATTRIBUTE = 'psalmStaticMixin';

    /** @param FunctionLikeAnalyzer<*> $source */
    public static function collectSpecialInformation(
        FunctionLikeAnalyzer $source,
        string $method_name,
        Context $context,
        bool $only_reads = false,
    ): void {
        if (!$context->collect_initializations
            || $context->self === null
            || $source->getMethodName() === $method_name
        ) {
            return;
        }

        $fq_class_name = (string)$source->getFQCLN();

        $codebase = $source->getCodebase();

        // code of a trait is analysed as part of each class using it
        $in_trait_of_self = $source->getSource() instanceof TraitAnalyzer
            && isset($codebase->classlike_storage_provider->get($context->self)->used_traits[
                strtolower($fq_class_name)
            ]);

        if ($context->self === $fq_class_name
            || $codebase->classlikes->classExtends($context->self, $fq_class_name)
            || $in_trait_of_self
        ) {
            $method_name_lc = strtolower($method_name);
            $method_id = new MethodIdentifier($fq_class_name, $method_name_lc);

            $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
            $source_appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

            foreach (($context->vars_in_scope['$this'] ?? null)?->getAtomicTypes() ?? [] as $atomic_type) {
                if (!$atomic_type instanceof TNamedObject) {
                    continue;
                }

                foreach ([$atomic_type, ...$atomic_type->extra_types] as $class_type) {
                    if (!$class_type instanceof TNamedObject) {
                        continue;
                    }

                    $method_id = $codebase->methods->getCalledMethodId(
                        $class_type->value,
                        $method_name_lc,
                        $in_trait_of_self ? $context->self : $fq_class_name,
                        false,
                    );
                    $declaring_method_id_in_class = $codebase->methods->getDeclaringMethodId($method_id);

                    if ($declaring_method_id_in_class) {
                        $declaring_method_id = $declaring_method_id_in_class;
                        break 2;
                    }
                }
            }

            if (!$declaring_method_id) {
                // can happen for __call
                return;
            }

            if (isset($context->initialized_methods[(string) $declaring_method_id])) {
                return;
            }

            $context->initialized_methods[(string) $declaring_method_id] = true;

            $method_storage = $codebase->methods->getStorage($declaring_method_id);

            $class_analyzer = $source->getSource();

            // nothing can override a method of a final class, also one it takes from a trait (a parent's method is
            // followed with the parent's own rules)
            $appearing_in_self = $codebase->methods->getAppearingMethodId(
                new MethodIdentifier($context->self, $method_name_lc),
            );
            $is_final = $method_storage->final
                || ($appearing_in_self !== null
                    && strtolower($appearing_in_self->fq_class_name) === strtolower($context->self)
                    && $codebase->classlike_storage_provider->get($context->self)->final);

            $visibility = $method_storage->visibility;

            if ($method_name !== $declaring_method_id->method_name) {
                $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

                if ($appearing_method_id) {
                    $appearing_class_storage = $codebase->classlike_storage_provider->get(
                        $appearing_method_id->fq_class_name,
                    );

                    if (isset($appearing_class_storage->trait_final_map[$method_name_lc])) {
                        $is_final = true;
                    }

                    // a trait method can be made private by the alias that is called
                    $visibility = $appearing_class_storage->trait_visibility_map[$method_name_lc] ?? $visibility;
                }
            }

            // a call from trait code is followed into private and final methods only: following every public chain
            // of a trait (Eloquent's attribute methods) multiplies the analysis time
            $collects_initializations = ($context->collect_nonprivate_initializations && !$in_trait_of_self)
                || $visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
                || $is_final;

            if (!$collects_initializations || $only_reads) {
                if ($context->reads_of_unset_properties?->mayGetNewOnesFrom($declaring_method_id, $context) !== true) {
                    return;
                }

                // what the method sets doesn't count, as a child class may override it, but what it reads does
                $context = clone $context;
                $context->collect_nonprivate_initializations = true;
            }

            if ($class_analyzer instanceof ClassLikeAnalyzer && !$method_storage->is_static) {
                $local_vars_in_scope = [];

                foreach ($context->vars_in_scope as $var_id => $type) {
                    if (str_starts_with($var_id, '$this->')) {
                        if ($type->initialized) {
                            // removing a property may have removed those it is an alias of
                            $local_vars_in_scope[$var_id] = $type;

                            $context->remove($var_id, false);
                        }
                    } else {
                        // what the followed method learns about `$this` holds only inside it
                        $local_vars_in_scope[$var_id] = $type;
                    }
                }

                $local_vars_possibly_in_scope = $context->vars_possibly_in_scope;

                // the followed method starts without the conditions of its caller (see ClassLikeAnalyzer)
                $local_clauses = $context->clauses;

                $old_calling_method_id = $context->calling_method_id;

                // the class whose code has the method: the class using the trait that declares it, or the ancestor
                // the method appears in, as the class analyzer of the source only knows its own methods and traits
                $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id)
                    ?? $source_appearing_method_id;
                $method_class_name = $appearing_method_id !== null
                    ? $appearing_method_id->fq_class_name
                    : $declaring_method_id->fq_class_name;

                if ($method_class_name === $source->getFQCLN()) {
                    $class_analyzer->getMethodMutations($method_name_lc, $context);
                } else {
                    $project_analyzer = $source->getFileAnalyzer()->project_analyzer;
                    $old_self = $context->self;
                    $context->self = $method_class_name;
                    $project_analyzer->getMethodMutations(
                        new MethodIdentifier($method_class_name, $method_name_lc),
                        $context,
                        $source->getRootFilePath(),
                        $source->getRootFileName(),
                        $source->getFileAnalyzer(),
                    );
                    $context->self = $old_self;
                }

                $context->calling_method_id = $old_calling_method_id;

                // the properties the method initialized are assigned by the call (a finally block hands them to the
                // returns of the constructor it runs for)
                foreach ($context->vars_in_scope as $var => $type) {
                    if (str_starts_with($var, '$this->') && $type->initialized && !isset($local_vars_in_scope[$var])) {
                        $context->assigned_var_ids[$var] ??= 0;
                    }
                }

                foreach ($local_vars_in_scope as $var => $type) {
                    $context->vars_in_scope[$var] = $type;
                }

                $context->clauses = $local_clauses;

                foreach ($local_vars_possibly_in_scope as $var => $_) {
                    $context->vars_possibly_in_scope[$var] = true;
                }
            }
        }
    }

    /**
     * Whether $source is code of a trait: it is analyzed once for each class using the trait, which share its closures
     * (and the param types the hints of closure arguments write in them)
     */
    public static function isInTrait(StatementsSource $source): bool
    {
        while (!$source instanceof ClassLikeAnalyzer && ($parent_source = $source->getSource()) !== $source) {
            $source = $parent_source;
        }

        return $source instanceof TraitAnalyzer;
    }

    /**
     * Whether `static` of a call is the class using the trait the call is in, or its parent (`$this`, `self`, `static`,
     * `parent`), which differs for each class using it: such a call doesn't resolve `static` in the hints of closure
     * arguments
     */
    public static function isStaticOfTraitUser(
        StatementsSource $source,
        Context $context,
        string $static_class,
        bool $is_static = false,
    ): bool {
        $static_class = strtolower($static_class);

        return ($is_static
                || $static_class === strtolower((string) $context->self)
                || $static_class === strtolower((string) $context->parent))
            && self::isInTrait($source);
    }

    /**
     * Forgets what is known of the properties of the arguments that the callee writes, itself or through the calls it
     * passes them to (see ParamPropertyMutationResolver)
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param CapabilitySet|null $capabilities those of $function_storage if null
     * @param ?string $called_class the class a method is called on
     */
    public static function forgetArgumentPropertiesWrittenByCallee(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        FunctionLikeStorage $function_storage,
        array $args,
        ?int $capabilities = null,
        ?string $called_class = null,
    ): void {
        if ((($capabilities ?? $function_storage->capabilities) & Capabilities::WRITE_PROPS) !== 0) {
            foreach ($args as $arg) {
                $arg_var_id = ExpressionIdentifier::getExtendedVarId(
                    $arg->value,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                );

                if ($arg_var_id !== null) {
                    // the callee may unset a property of the object: what isset() or property_exists() found of it
                    $context->forgetFoundProperty($arg_var_id . '->{}');
                }
            }
        }

        $param_property_mutations = ParamPropertyMutationResolver::getParamPropertyMutations(
            $statements_analyzer,
            $function_storage,
            $called_class,
        );

        if ($param_property_mutations === []) {
            return;
        }

        foreach ($args as $offset => $arg) {
            // only named arguments can follow an unpacked one
            if ($arg->unpack) {
                continue;
            }

            $param = ArgumentsAnalyzer::getParamOfArg($function_storage->params, $arg, $offset);
            $mutations = $param === null ? null : $param_property_mutations[$param->name] ?? null;

            if ($mutations === null) {
                continue;
            }

            $arg_var_id = ExpressionIdentifier::getExtendedVarId(
                $arg->value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($arg_var_id === null) {
                continue;
            }

            self::forgetWrittenProperties($statements_analyzer, $context, $arg_var_id, $mutations);
        }
    }

    /**
     * The items of an array that are references share their value with the variable they were bound to, so the callee
     * that gets the array may write that variable
     */
    public static function forgetVarsBoundByReferenceInto(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $arg,
    ): void {
        if ($context->references_in_scope === [] && $context->references_possibly_bound_to === []) {
            return;
        }

        $arg_id = ExpressionIdentifier::getExtendedVarId($arg, $statements_analyzer->getFQCLN(), $statements_analyzer);

        if ($arg_id === null) {
            return;
        }

        $item_prefix = $arg_id . '[';
        $bound_ids = [];

        foreach ($context->references_in_scope as $item_id => $referenced_id) {
            if (str_starts_with($item_id, $item_prefix)) {
                $bound_ids[$referenced_id] = true;
            }

            // the variable was bound to the item: `$e = &$context['k']`
            if (str_starts_with($referenced_id, $item_prefix)) {
                $bound_ids[$item_id] = true;
            }
        }

        foreach ($context->references_possibly_bound_to as $item_id => $referenced_ids) {
            if (str_starts_with($item_id, $item_prefix)) {
                $bound_ids += $referenced_ids;
            }
        }

        foreach ($bound_ids as $bound_id => $_) {
            if (!isset($context->vars_in_scope[$bound_id])) {
                continue;
            }

            $bound_type = $context->vars_in_scope[$bound_id];

            $context->removeDescendents($bound_id, $bound_type, null, $statements_analyzer);
            $context->vars_in_scope[$bound_id] = $bound_type->isArray() ? Type::getArray() : Type::getMixed();
        }
    }

    /**
     * Forgets what the methods of the objects a builtin function changes returned
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function forgetArgumentsWrittenByBuiltin(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $function_id,
        array $args,
    ): void {
        if (!ParamPropertyMutationResolver::isBuiltinWritingItsArguments($function_id)) {
            return;
        }

        foreach ($args as $arg) {
            $arg_var_id = ExpressionIdentifier::getExtendedVarId(
                $arg->value,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );

            if ($arg_var_id !== null) {
                $context->forgetMethodResultsDependingOn(
                    $arg_var_id . '->' . ParamPropertyMutationResolver::UNKNOWN_PROPERTY,
                );
            }
        }
    }

    /**
     * Forgets what is known of the properties that calling what $callable may be writes: those of the objects held by
     * the variables a closure captured, and of the object of a method (`[$object, 'method']`, `$object->method(...)`)
     */
    public static function forgetPropertiesWrittenByCallable(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $callable,
    ): void {
        foreach ($statements_analyzer->node_data->getType($callable)?->getAtomicTypes() ?? [] as $closure) {
            if ($closure instanceof TKeyedArray
                || ($closure instanceof TClosure && !str_ends_with($closure->callable_id ?? '', ':-:closure'))
            ) {
                self::forgetPropertiesWrittenByCallableMethod($statements_analyzer, $context, $callable, $closure);
                continue;
            }

            if (!$closure instanceof TClosure || $closure->callable_id === null) {
                continue;
            }

            $callable_storage = ObjectHandOffAnalyzer::getCallableStorage($statements_analyzer, $closure->callable_id);

            if ($callable_storage instanceof FunctionStorage) {
                self::forgetStaticPropertiesWrittenByFunctionLike(
                    $statements_analyzer,
                    $context,
                    $callable_storage,
                    null,
                );
            }

            // a closure declared in another file captured none of the variables of this one
            $storage = $statements_analyzer->codebase->file_storage_provider
                ->get($statements_analyzer->getFilePath())
                ->functions[$closure->callable_id] ?? null;

            if ($storage === null || !$storage->captured_vars) {
                continue;
            }

            if (($storage->capabilities & Capabilities::WRITE_PROPS) !== 0) {
                foreach ($storage->captured_vars as $var_name => $_) {
                    // the closure may unset a property of the object, itself or through what it passes it to: any
                    // closure can reach `$this`, which says nothing of what it does to it
                    if ($var_name !== 'this') {
                        $context->forgetFoundProperty('$' . $var_name . '->{}');
                    }
                }
            }

            $written = ParamPropertyMutationResolver::getCapturedPropertyMutations(
                $statements_analyzer,
                $storage,
                $context,
            );

            foreach ($written as $var_name => $mutations) {
                // a property the constructor initialised stays initialised
                if ($var_name === 'this' && $context->collect_initializations) {
                    continue;
                }

                self::forgetWrittenProperties($statements_analyzer, $context, '$' . $var_name, $mutations);
            }
        }
    }

    /**
     * The object of the method is the one $callable names. Of a callable held by a variable, only its class is known:
     * it may be `$this`.
     */
    private static function forgetPropertiesWrittenByCallableMethod(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $callable,
        TKeyedArray|TClosure $callable_type,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $callable_id = $callable_type instanceof TKeyedArray
            ? (string) CallableTypeComparator::getCallableMethodIdFromTKeyedArray($callable_type, $codebase)
            : $callable_type->callable_id ?? '';

        $storage = ObjectHandOffAnalyzer::getCallableStorage($statements_analyzer, $callable_id);

        if (!$storage instanceof MethodStorage) {
            if ($storage instanceof FunctionStorage) {
                self::forgetStaticPropertiesWrittenByFunctionLike(
                    $statements_analyzer,
                    $context,
                    $storage,
                    null,
                );
            }

            return;
        }

        $method_id = MethodIdentifier::wrap($callable_id);

        self::forgetStaticPropertiesWrittenByFunctionLike(
            $statements_analyzer,
            $context,
            $storage,
            $method_id,
        );

        self::forgetStaticPropertiesWrittenByOverrides(
            $statements_analyzer,
            $context,
            $storage,
            $method_id->fq_class_name,
        );

        if ($callable instanceof PhpParser\Node\Expr\MethodCall) {
            $object = $callable->var;
        } elseif ($callable instanceof PhpParser\Node\Expr\Array_) {
            $object = $callable->items[0]->value ?? null;
        } else {
            $object = null;
        }

        if ($object !== null) {
            $object_id = ExpressionIdentifier::getExtendedVarId(
                $object,
                $statements_analyzer->getFQCLN(),
                $statements_analyzer,
            );
        } else {
            $class_name = MethodIdentifier::wrap($callable_id)->fq_class_name;
            $object_id = isset($context->vars_in_scope['$this'])
                && $context->self !== null
                && (strtolower($context->self) === strtolower($class_name)
                    || $codebase->classExtendsOrImplements($context->self, $class_name))
                    ? '$this'
                    : null;
        }

        // a property the constructor initialised stays initialised
        if ($object_id === null || ($object_id === '$this' && $context->collect_initializations)) {
            return;
        }

        self::forgetWrittenProperties(
            $statements_analyzer,
            $context,
            $object_id,
            ParamPropertyMutationResolver::getReceiverPropertyMutations(
                $statements_analyzer,
                $storage,
                $codebase->classlike_storage_provider->has($method_id->fq_class_name)
                    ? $codebase->classlike_storage_provider->get($method_id->fq_class_name)
                    : null,
            ),
        );
    }

    /**
     * Forgets what is known of the static properties that the overrides of the class a method is called on write (see
     * CalledOverridesResolver)
     */
    public static function forgetStaticPropertiesWrittenByOverrides(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        MethodStorage $storage,
        string $class_name,
    ): void {
        foreach (CalledOverridesResolver::getOverrides(
            $statements_analyzer->codebase,
            $storage,
            $class_name,
        ) as $method_name => $override) {
            self::forgetStaticPropertiesWrittenDirectlyByFunctionLike(
                $statements_analyzer,
                $context,
                $override,
                new MethodIdentifier($class_name, $method_name),
            );
        }
    }

    /**
     * Forgets what is known of the static properties a function-like writes, itself or through the function-likes
     * it calls
     */
    public static function forgetStaticPropertiesWrittenByFunctionLike(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        MethodStorage|FunctionStorage $storage,
        ?MethodIdentifier $method_id,
    ): void {
        self::forgetStaticPropertiesWrittenDirectlyByFunctionLike(
            $statements_analyzer,
            $context,
            $storage,
            $method_id,
        );

        // the static writes of the methods a method calls are merged into its storage when the codebase is populated;
        // those of a closure or function are only reached through the calls its scan recorded
        if (!$storage instanceof FunctionStorage || !$storage->called_function_like_ids) {
            return;
        }

        $callees = GlobalAnalyzer::getFunctionLikesCalledBy($statements_analyzer, $storage);

        foreach ($callees as $function_like_id => $callee_storage) {
            if (!$callee_storage instanceof MethodStorage && !$callee_storage instanceof FunctionStorage) {
                continue;
            }

            self::forgetStaticPropertiesWrittenDirectlyByFunctionLike(
                $statements_analyzer,
                $context,
                $callee_storage,
                $callee_storage instanceof MethodStorage && str_contains($function_like_id, '::')
                    ? MethodIdentifier::wrap($function_like_id)
                    : null,
            );
        }
    }

    /**
     * Forgets what is known of the static properties the body of a function-like writes, without those of the
     * function-likes it calls that are not already merged into its storage
     */
    private static function forgetStaticPropertiesWrittenDirectlyByFunctionLike(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        MethodStorage|FunctionStorage $storage,
        ?MethodIdentifier $method_id,
    ): void {
        $mutations = ParamPropertyMutationResolver::getStaticPropertyMutations($statements_analyzer, $storage);

        if ($mutations === []) {
            return;
        }

        if ($method_id !== null) {
            $called_class = $method_id->fq_class_name;
            $appearing_class = $statements_analyzer->codebase->methods->getAppearingMethodId($method_id)
                ->fq_class_name ?? $called_class;
        } elseif ($storage instanceof FunctionStorage && $storage->defining_fqcln !== null) {
            $called_class = $context->self ?? $storage->defining_fqcln;
            $appearing_class = $context->self !== null
                && $statements_analyzer->codebase->classlikes->traitExists($storage->defining_fqcln)
                ? $context->self
                : $storage->defining_fqcln;
        } elseif ($storage instanceof MethodStorage && $storage->defining_fqcln !== null) {
            $called_class = $storage->defining_fqcln;
            $appearing_class = $called_class;
        } else {
            $called_class = $context->self ?? '';
            $appearing_class = $called_class;
        }

        $context->resetMutatedStaticProperties(
            $mutations,
            $called_class,
            $appearing_class,
            $statements_analyzer->codebase,
        );
    }

    /**
     * @param array<string, bool> $mutations the properties of $var_id written, as in
     *                                       FunctionLikeStorage::$param_property_mutations
     */
    private static function forgetWrittenProperties(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_id,
        array $mutations,
    ): void {
        foreach ($mutations as $name => $writes_property) {
            $property_id = $var_id . '->' . $name;

            if ($name === ParamPropertyMutationResolver::UNKNOWN_PROPERTY) {
                // a builtin changes what the methods return, not the properties user code declares
                $context->forgetMethodResultsDependingOn($property_id);

                if (isset($context->vars_in_scope[$var_id])) {
                    $context->vars_in_scope[$var_id] = self::unsealCreationShape($context->vars_in_scope[$var_id]);
                    self::updateEnclosingCreationShapes($statements_analyzer->codebase, $context, $var_id);
                }

                continue;
            }

            if ($writes_property) {
                $context->forgetAssignedProperty($property_id);
            } else {
                $context->forgetPropertyOfHeldObject($property_id);

                // which properties of the object it holds were written is not recorded
                if (isset($context->vars_in_scope[$property_id])) {
                    $held_type = $context->vars_in_scope[$property_id];

                    foreach ($held_type->getAtomicTypes() as $atomic) {
                        if ($atomic instanceof TObjectWithProperties) {
                            foreach ($atomic->properties as $held_name => $_) {
                                $held_type = self::replacePropertyInCreationShape(
                                    $statements_analyzer->codebase,
                                    $held_type,
                                    (string) $held_name,
                                );
                            }
                        }
                    }

                    $context->vars_in_scope[$property_id] = $held_type;
                }
            }

            if (isset($context->vars_in_scope[$var_id])) {
                $written_name = explode('->', $name, 2)[0];
                $context->vars_in_scope[$var_id] = self::replacePropertyInCreationShape(
                    $statements_analyzer->codebase,
                    self::unsealCreationShape($context->vars_in_scope[$var_id], $written_name),
                    $written_name,
                );
                self::updateEnclosingCreationShapes($statements_analyzer->codebase, $context, $var_id);
            }

            $context->forgetMethodResultsDependingOn($property_id);

            if ($context->inside_conditional) {
                $context->assigned_var_ids[$property_id] ??= 0;
            }
        }
    }

    /**
     * The type with what the property holds forgotten in the object shapes that a write changes, replaced by the type
     * written when it is known: a shape of an object of a class that takes any property, as `(object) [...]` gives,
     * which records what the object held when it was created, and a shape whose property is unset, or may be unset
     * (`a?: int`) when the type written is known, which a write sets
     *
     * @psalm-mutation-free
     */
    public static function replacePropertyInCreationShape(
        Codebase $codebase,
        Union $object_type,
        string $name,
        ?Union $written_type = null,
    ): Union {
        $atomic_types = [];
        $changed = false;

        foreach ($object_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TObjectWithProperties && isset($atomic->properties[$name])) {
                if (self::mayBeUnset($atomic->properties[$name], $written_type)
                    || self::isCreationShape($codebase, $atomic, $name)
                ) {
                    $properties = $atomic->properties;
                    $properties[$name] = $written_type ?? Type::getMixed();
                    $atomic = $atomic->setProperties($properties);
                    $changed = true;
                }
            } elseif ($atomic instanceof TNamedObject && $atomic->extra_types !== []) {
                $extra_types = $atomic->extra_types;

                foreach ($extra_types as $key => $extra_type) {
                    if ($extra_type instanceof TObjectWithProperties
                        && isset($extra_type->properties[$name])
                        && self::mayBeUnset($extra_type->properties[$name], $written_type)
                    ) {
                        $properties = $extra_type->properties;
                        $properties[$name] = $written_type ?? Type::getMixed();
                        $extra_types[$key] = $extra_type->setProperties($properties);
                        $changed = true;
                    }
                }

                $atomic = $atomic->setIntersectionTypes($extra_types);
            }

            $atomic_types[] = $atomic;
        }

        return $changed ? $object_type->setTypes($atomic_types) : $object_type;
    }

    /**
     * The type with the sealed shapes (of objects of a class that takes any property) no longer sealed when they don't
     * hold $name: a write Psalm doesn't see added it (or any property, when $name is null)
     *
     * @psalm-mutation-free
     */
    public static function unsealCreationShape(Union $object_type, ?string $name = null): Union
    {
        $atomic_types = [];
        $changed = false;

        foreach ($object_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TObjectWithProperties
                && $atomic->is_sealed
                && ($name === null || !isset($atomic->properties[$name]))
            ) {
                $atomic = $atomic->setSealed(false);
                $changed = true;
            }

            $atomic_types[] = $atomic;
        }

        return $changed ? $object_type->setTypes($atomic_types) : $object_type;
    }

    /**
     * The type once a value is written under a name Psalm doesn't know (`$o->$name = ...`): the shapes of objects of a
     * class that takes any property aren't sealed, and each property of $names (any, when it is empty) may hold it
     *
     * @param list<string> $names
     * @psalm-capabilities read-props|write-this-props
     */
    public static function addWriteUnderOtherNameToCreationShape(
        Codebase $codebase,
        Union $object_type,
        array $names,
        Union $written_type,
    ): Union {
        $atomic_types = [];
        $changed = false;

        foreach ($object_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TObjectWithProperties && self::isCreationShape($codebase, $atomic, null)) {
                $properties = $atomic->properties;

                foreach ($names ?: array_keys($properties) as $name) {
                    if (isset($properties[$name])) {
                        $properties[$name] = Type::combineUnionTypes($properties[$name], $written_type, $codebase);
                    }
                }

                $atomic = $atomic->setProperties($properties)->setSealed(false);
                $changed = true;
            }

            $atomic_types[] = $atomic;
        }

        return $changed ? $object_type->setTypes($atomic_types) : $object_type;
    }

    /**
     * The type once a property whose name isn't known is unset: each property the shapes of objects of a class that
     * takes any property list may be gone
     *
     * @psalm-mutation-free
     */
    public static function makeCreationShapePropertiesOptional(Codebase $codebase, Union $object_type): Union
    {
        $atomic_types = [];
        $changed = false;

        foreach ($object_type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TObjectWithProperties && self::isCreationShape($codebase, $atomic, null)) {
                $properties = $atomic->properties;

                foreach ($properties as $name => $property_type) {
                    if (!$property_type->possibly_undefined
                        && self::isCreationShape($codebase, $atomic, (string) $name)
                    ) {
                        $properties[$name] = $property_type->setPossiblyUndefined(true);
                        $changed = true;
                    }
                }

                $atomic = $atomic->setProperties($properties);
            }

            $atomic_types[] = $atomic;
        }

        return $changed ? $object_type->setTypes($atomic_types) : $object_type;
    }

    /**
     * Once the object $var_id names changed, the shapes of the objects that hold it record its new type: `$o->child`
     * is a property of `$o`
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function updateEnclosingCreationShapes(Codebase $codebase, Context $context, string $var_id): void
    {
        while (($separator = strrpos($var_id, '->')) !== false && isset($context->vars_in_scope[$var_id])) {
            $holder_id = substr($var_id, 0, $separator);

            if (!isset($context->vars_in_scope[$holder_id])) {
                return;
            }

            $holder_type = self::replacePropertyInCreationShape(
                $codebase,
                $context->vars_in_scope[$holder_id],
                substr($var_id, $separator + 2),
                $context->vars_in_scope[$var_id],
            );

            if ($holder_type === $context->vars_in_scope[$holder_id]) {
                return;
            }

            $context->vars_in_scope[$holder_id] = $holder_type;
            $var_id = $holder_id;
        }
    }

    /**
     * Whether the shape is of an object of a class that takes any property (of $name, when it is given)
     *
     * @psalm-mutation-free
     */
    public static function isCreationShape(Codebase $codebase, TObjectWithProperties $shape, ?string $name): bool
    {
        return array_any(
            $shape->getIntersectionTypes(),
            static fn(Atomic $type): bool => $type instanceof TNamedObject
                && $codebase->classlikes->isUniversalObjectCrate($type->value, $name),
        );
    }

    /**
     * Whether a write sets the property: an unset one, or one that may be unset when the type written is known (a call
     * may not write `a?: int`)
     *
     * @psalm-pure
     */
    private static function mayBeUnset(Union $property_type, ?Union $written_type): bool
    {
        return $property_type->isNever() || ($written_type !== null && $property_type->possibly_undefined);
    }

    /**
     * @param  list<PhpParser\Node\Arg>   $args
     * @param  list<MethodIdentifier> $intersection_method_ids the method as the other members of an intersection
     *                                                         receiver declare it
     * @param  ?ClassLikeStorage $called_class_storage the class the method is called on, null if `$method_id` has it
     */
    public static function checkMethodArgs(
        ?MethodIdentifier $method_id,
        array $args,
        TemplateResult $template_result,
        Context $context,
        CodeLocation $code_location,
        StatementsAnalyzer $statements_analyzer,
        bool $static_is_called_class = false,
        ?FunctionLikeStorage $overload = null,
        array $intersection_method_ids = [],
        ?ClassLikeStorage $called_class_storage = null,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        if (!$method_id) {
            return ArgumentsAnalyzer::analyze(
                $statements_analyzer,
                $args,
                null,
                null,
                $context,
                $template_result,
            ) !== false;
        }

        $method_params = $overload !== null ? [] : $codebase->methods->withPseudoMethodParamTypes(
            $method_id,
            $codebase->methods->getMethodParams(
                $method_id,
                $statements_analyzer,
                $args,
                $context,
                $code_location,
            ),
        );

        $fq_class_name = $method_id->fq_class_name;
        $method_name = $method_id->method_name;

        $fq_class_name = $codebase->classlikes->getUnAliasedNameLc($fq_class_name);

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        $method_storage = null;

        if (isset($class_storage->declaring_method_ids[$method_name])) {
            $declaring_method_id = $class_storage->declaring_method_ids[$method_name];

            $declaring_fq_class_name = $declaring_method_id->fq_class_name;

            if ($declaring_fq_class_name !== $fq_class_name) {
                $declaring_class_storage = $codebase->classlike_storage_provider->get($declaring_fq_class_name);
            } else {
                $declaring_class_storage = $class_storage;
            }

            // the copy of a trait method that takes parameter types in the class (see MethodSignatureInheritor)
            $method_storage = $codebase->methods->getTraitMethodInClass($method_id)
                ?? $codebase->methods->getStorage($declaring_method_id);

            $template_result->self_class = ($class_storage->appearing_method_ids[$method_name]
                ?? $declaring_method_id)->fq_class_name;

            // the class using a trait holds the docblock its method inherits
            $documenting_class_storage = $declaring_class_storage->is_trait ? $class_storage : $declaring_class_storage;

            if ($declaring_class_storage->user_defined
                && !$method_storage->has_docblock_param_types
                && isset($documenting_class_storage->documenting_method_ids[$method_name])
            ) {
                $documenting_method_id = $documenting_class_storage->documenting_method_ids[$method_name];

                $documenting_method_storage = $codebase->methods->getStorage($documenting_method_id);

                // the inherited parameter types refer to the templates of the documenting method, bound by the call
                // (by the arguments and by the defaults of the params not passed); the method keeps its own storage
                // otherwise (its taint sinks, named arguments)
                if ($documenting_method_storage->template_types !== null
                    && $documenting_method_storage->template_types !== []
                ) {
                    $template_result->template_types += $template_result->bindReceiverTemplatesInBounds(
                        $documenting_method_storage->template_types,
                        $codebase,
                    );

                    $method_storage = clone $method_storage;
                    $method_storage->template_types = $documenting_method_storage->template_types;
                    $method_storage->template_defaults = $documenting_method_storage->template_defaults;
                }
            }

            if (!$context->isSuppressingExceptions($statements_analyzer)) {
                $context->mergeFunctionExceptions(
                    $method_storage,
                    $code_location,
                    $statements_analyzer->codebase,
                );
            }
        }

        // one storage per call, as for functions: the parameters and the return type of the overload, the sinks,
        // `@param-out` and the rest of what the real parameters declare
        if ($overload !== null) {
            $method_storage = $method_storage?->withOverload($overload);
            $method_params = $method_storage->params ?? $overload->params;
        }

        if (ArgumentsAnalyzer::analyze(
            $statements_analyzer,
            $args,
            $method_params,
            (string) $method_id,
            $context,
            $template_result,
        ) === false) {
            return false;
        }

        if (!$class_storage->user_defined) {
            MethodCallProhibitionAnalyzer::checkDeprecatedArguments(
                $statements_analyzer,
                $class_storage->declaring_method_ids[$method_name] ?? $method_id,
                $args,
                $code_location,
            );
        }

        if ($intersection_method_ids !== []) {
            $method_params = self::widenIntersectionParams(
                $codebase,
                $statements_analyzer,
                $method_params,
                $intersection_method_ids,
                $args,
                $context,
                $code_location,
            );
        }

        ArgumentsAnalyzer::checkArgumentsMatch(
            $statements_analyzer,
            $args,
            $method_id,
            $method_params,
            $method_storage,
            $class_storage,
            $template_result,
            $code_location,
            $context,
            $static_is_called_class,
            $called_class_storage,
        );

        if ($template_result->template_types) {
            self::checkTemplateResult(
                $statements_analyzer,
                $template_result,
                $code_location,
                strtolower((string) $method_id),
                $context,
            );
        }

        if ($method_storage !== null) {
            self::bindThrownTemplates(
                $statements_analyzer,
                $context,
                $method_storage,
                $code_location,
                $template_result,
                $codebase,
            );
        }

        return true;
    }

    /**
     * A call throws what it binds the templates its callee declares as thrown to (`@throws E`), not their bound
     */
    public static function bindThrownTemplates(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        FunctionLikeStorage $storage,
        CodeLocation $code_location,
        TemplateResult $template_result,
        Codebase $codebase,
    ): void {
        if ($context->possibly_thrown_exceptions === []) {
            return;
        }

        $hash = $code_location->getHash();

        $throw_templates = $storage->throw_templates;

        foreach ($storage->inherited_throw_templates as $bound_class => $templates) {
            $throw_templates[$bound_class] = [...($throw_templates[$bound_class] ?? []), ...$templates];
        }

        foreach ($throw_templates as $bound_class => $templates) {
            $bound_class = $codebase->classlikes->getUnAliasedName($bound_class);

            if (!isset($context->possibly_thrown_exceptions[$bound_class][$hash])) {
                continue;
            }

            $thrown_classes = [];

            foreach ($templates as [$template_name, $defining_entity]) {
                $lower_bounds = $template_result->lower_bounds[$template_name][$defining_entity] ?? null;
                $template_classes = $lower_bounds !== null
                    ? self::getThrownClasses(
                        TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($lower_bounds, $codebase),
                    )
                    : null;

                if ($template_classes === null) {
                    continue 2;
                }

                $thrown_classes = [...$thrown_classes, ...$template_classes];
            }

            unset($context->possibly_thrown_exceptions[$bound_class][$hash]);

            if ($context->possibly_thrown_exceptions[$bound_class] === []) {
                unset($context->possibly_thrown_exceptions[$bound_class]);
            }

            foreach ($thrown_classes as [$thrown_class, $thrown_templates]) {
                $context->possibly_thrown_exceptions[$thrown_class][$hash] = $code_location;

                foreach ($thrown_templates as [$template_name, $defining_entity]) {
                    $statements_analyzer->markThrownAsTemplate($hash, $thrown_class, $template_name, $defining_entity);
                }
            }
        }
    }

    /**
     * The classes of the exceptions of the given type, those of the bound of a template included, each with the
     * templates met on the way to it; null when it isn't only objects of classes
     *
     * @param list<array{string, string}> $templates the templates the type is the bound of
     * @return list<array{string, list<array{string, string}>}>|null
     * @psalm-pure
     */
    private static function getThrownClasses(Union $type, array $templates = []): ?array
    {
        $classes = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTemplateParam) {
                $bound = self::getThrownClasses(
                    $atomic->as,
                    [...$templates, [$atomic->param_name, $atomic->defining_class]],
                );

                if ($bound === null) {
                    return null;
                }

                $classes = [...$classes, ...$bound];
            } elseif ($atomic instanceof TNamedObject) {
                $classes[] = [$atomic->value, $templates];
            } else {
                return null;
            }
        }

        return $classes;
    }

    /**
     * An object of an intersection type implements the method of every member, so an argument may fit any of their
     * declarations: a parameter whose own declaration doesn't accept its argument takes the argument's type when each
     * of its parts fits one of the declarations
     *
     * @param  list<FunctionLikeParameter> $method_params
     * @param  list<MethodIdentifier> $intersection_method_ids
     * @param  list<PhpParser\Node\Arg> $args
     * @return list<FunctionLikeParameter>
     */
    private static function widenIntersectionParams(
        Codebase $codebase,
        StatementsAnalyzer $statements_analyzer,
        array $method_params,
        array $intersection_method_ids,
        array $args,
        Context $context,
        CodeLocation $code_location,
    ): array {
        $declared_params = [];

        foreach ($intersection_method_ids as $other_method_id) {
            $other_class_storage = $codebase->classlike_storage_provider->get($other_method_id->fq_class_name);

            $declared_params[] = [
                $other_class_storage,
                $codebase->methods->getMethodParams(
                    $other_method_id,
                    $statements_analyzer,
                    $args,
                    $context,
                    $code_location,
                ),
            ];
        }

        $param_offsets = [];

        foreach ($args as $argument_offset => $arg) {
            if ($arg->unpack) {
                continue;
            }

            $param_offset = ArgumentsAnalyzer::getParamOffsetOfArg($method_params, $arg, $argument_offset);

            if ($param_offset !== null) {
                $param_offsets[$argument_offset] = $param_offset;
            }
        }

        // a parameter several arguments go to (a named argument repeating a positional one) keeps its declared type
        $argument_counts = array_count_values($param_offsets);

        foreach ($param_offsets as $argument_offset => $i) {
            $arg = $args[$argument_offset];
            $param = $method_params[$i];
            $arg_type = $statements_analyzer->node_data->getType($arg->value);

            if ($argument_counts[$i] > 1
                || $param->type === null
                || $param->by_ref
                || $param->is_variadic
                || $param->type->hasTemplate()
                || $arg_type === null
                || $arg_type->hasMixed()
                || $arg_type->hasTemplate()
                || UnionTypeComparator::isContainedBy($codebase, $arg_type, $param->type)
            ) {
                continue;
            }

            $declared_types = [$param->type];

            foreach ($declared_params as [$other_class_storage, $other_params]) {
                // the other declaration may name its parameters in another order
                $other_param = ArgumentsAnalyzer::getParamOfArg($other_params, $arg, $argument_offset);

                if ($other_param === null
                    || $other_param->by_ref
                    || $other_param->is_variadic
                    || $other_param->type?->hasTemplate()
                ) {
                    continue;
                }

                $declared_types[] = $other_param->type
                    ? TypeExpander::expandUnion(
                        $codebase,
                        $other_param->type,
                        $other_class_storage->name,
                        $other_class_storage->name,
                        $other_class_storage->parent_class,
                    )
                    : Type::getMixed();
            }

            foreach ($arg_type->getAtomicTypes() as $arg_atomic_type) {
                $arg_part_type = new Union([$arg_atomic_type]);

                if (!array_any(
                    $declared_types,
                    static fn(Union $declared_type): bool => UnionTypeComparator::isContainedBy(
                        $codebase,
                        $arg_part_type,
                        $declared_type,
                    ),
                )) {
                    continue 2;
                }
            }

            $param = clone $param;
            $param->type = $arg_type;
            $param->signature_type = null;
            $method_params[$i] = $param;
        }

        // the method accepts the arguments each declaration does: a parameter another declaration makes optional, or
        // doesn't have, may be left out
        foreach ($method_params as $i => $param) {
            if ($param->is_optional) {
                continue;
            }

            foreach ($declared_params as [, $other_params]) {
                $other_param = $other_params[$i] ?? null;

                if ($other_param === null || $other_param->is_optional || $other_param->is_variadic) {
                    $param = clone $param;
                    $param->is_optional = true;
                    $method_params[$i] = $param;

                    break;
                }
            }
        }

        return $method_params;
    }

    /**
     * This gets all the template params (and their types) that we think
     * we'll need to know about
     *
     * @return array<string, array<string, Union>>
     * @param array<string, non-empty-array<string, Union>> $existing_template_types
     * @param array<string, array<string, Union>> $class_template_params
     */
    public static function getTemplateTypesForCall(
        Codebase $codebase,
        ?ClassLikeStorage $declaring_class_storage,
        ?string $appearing_class_name,
        ?ClassLikeStorage $calling_class_storage,
        array $existing_template_types = [],
        array $class_template_params = [],
    ): array {
        $template_types = $existing_template_types;

        if ($declaring_class_storage) {
            if ($calling_class_storage
                && $declaring_class_storage !== $calling_class_storage
                && $calling_class_storage->template_extended_params !== null
                && $calling_class_storage->template_extended_params !== []
            ) {
                $extended_params = $calling_class_storage->template_extended_params[$declaring_class_storage->name]
                    ?? [];

                foreach ($extended_params as $template_name => $type) {
                    $output_type = null;

                    foreach ($type->getAtomicTypes() as $atomic_type) {
                        if ($atomic_type instanceof TTemplateParam) {
                            $output_type_candidate = self::getGenericParamForOffset(
                                $atomic_type->defining_class,
                                $atomic_type->param_name,
                                $calling_class_storage->template_extended_params,
                                $class_template_params + $template_types,
                                // not bound yet, by the arguments of a `new`
                                $atomic_type->as,
                            );
                        } else {
                            // the templates of the calling class in it are what the receiver bound them to, or
                            // else what they stand for
                            $output_type_candidate = new Union([$atomic_type]);
                            $receiver_result = new TemplateResult([], []);

                            foreach ($output_type_candidate->getTemplateTypes() as $template_type) {
                                $receiver_result->lower_bounds[$template_type->param_name]
                                    [$template_type->defining_class] = [new TemplateBound(
                                        self::getGenericParamForOffset(
                                            $template_type->defining_class,
                                            $template_type->param_name,
                                            $calling_class_storage->template_extended_params,
                                            $class_template_params + $template_types
                                                + [$template_type->param_name => [
                                                    $template_type->defining_class => $template_type->as,
                                                ]],
                                        ),
                                    )];
                            }

                            if ($receiver_result->lower_bounds !== []) {
                                $output_type_candidate = TemplateInferredTypeReplacer::replace(
                                    $output_type_candidate,
                                    $receiver_result,
                                    $codebase,
                                );
                            }
                        }

                        $output_type = Type::combineUnionTypes(
                            $output_type_candidate,
                            $output_type,
                        );
                    }

                    $template_types[$template_name][$declaring_class_storage->name] = $output_type;
                }
            } elseif ($declaring_class_storage->template_types !== null
                && $declaring_class_storage->template_types !== []
            ) {
                foreach ($declaring_class_storage->template_types as $template_name => $type_map) {
                    foreach ($type_map as $key => $type) {
                        $template_types[$template_name][$key]
                            = $class_template_params[$template_name][$key] ?? $type;
                    }
                }
            }
        }

        foreach ($template_types as $key => $type_map) {
            foreach ($type_map as $class => $type) {
                $template_types[$key][$class] = TypeExpander::expandUnion(
                    $codebase,
                    $type,
                    $appearing_class_name,
                    $calling_class_storage->name ?? null,
                    null,
                    true,
                    false,
                    $calling_class_storage->final ?? false,
                );
            }
        }

        return $template_types;
    }

    /**
     * @param array<string, array<string, Union>>  $template_extended_params
     * @param array<string, array<string, Union>>  $found_generic_params
     * @psalm-pure
     */
    public static function getGenericParamForOffset(
        string $fq_class_name,
        string $template_name,
        array $template_extended_params,
        array $found_generic_params,
        ?Union $default = null,
    ): Union {
        if (isset($found_generic_params[$template_name][$fq_class_name])) {
            return $found_generic_params[$template_name][$fq_class_name];
        }

        foreach ($template_extended_params as $extended_class_name => $type_map) {
            foreach ($type_map as $extended_template_name => $extended_type) {
                foreach ($extended_type->getAtomicTypes() as $extended_atomic_type) {
                    if ($extended_atomic_type instanceof TTemplateParam
                        && $extended_atomic_type->param_name === $template_name
                        && $extended_atomic_type->defining_class === $fq_class_name
                    ) {
                        return self::getGenericParamForOffset(
                            $extended_class_name,
                            $extended_template_name,
                            $template_extended_params,
                            $found_generic_params,
                            $default,
                        );
                    }
                }
            }
        }

        return $default ?? Type::getMixed();
    }

    /**
     * The functions and methods the name or pair written in the call names, none for any other expression
     *
     * @param ?Context $context resolves the variable of an `[$object, 'method']` argument that is not analysed yet,
     *                          as in a params provider
     * @return list<non-empty-string>
     * @psalm-capabilities read-props
     */
    public static function getFunctionIdsFromCallableArg(
        FileSource $file_source,
        PhpParser\Node\Expr $callable_arg,
        ?Context $context = null,
    ): array {
        if ($callable_arg instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            if ($callable_arg->left instanceof PhpParser\Node\Expr\ClassConstFetch
                && $callable_arg->left->class instanceof Name
                && $callable_arg->left->name instanceof Identifier
                && strtolower($callable_arg->left->name->name) === 'class'
                && $callable_arg->right instanceof PhpParser\Node\Scalar\String_
                && preg_match('/^::[A-Za-z0-9_]+$/D', $callable_arg->right->value)
            ) {
                $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameObject(
                    $callable_arg->left->class,
                    $file_source->getAliases(),
                );

                $r = $fq_class_name . $callable_arg->right->value;
                assert($r !== '');
                return [$r];
            }

            return [];
        }

        if ($callable_arg instanceof PhpParser\Node\Scalar\String_) {
            return self::getFunctionIdsFromString($callable_arg->value);
        }

        if (!$callable_arg instanceof PhpParser\Node\Expr\Array_ || count($callable_arg->items) !== 2) {
            return [];
        }

        if ($callable_arg->items[0]->key || $callable_arg->items[1]->key) {
            return [];
        }

        $class_arg = $callable_arg->items[0]->value;
        $method_name_arg = $callable_arg->items[1]->value;

        if (!$method_name_arg instanceof PhpParser\Node\Scalar\String_
            || !self::canNameMethod($method_name_arg->value)
        ) {
            return [];
        }

        if ($class_arg instanceof PhpParser\Node\Scalar\String_) {
            $class_name = (string) preg_replace('/^\\\/', '', $class_arg->value, 1);

            return $class_name === '' ? [] : [$class_name . '::' . $method_name_arg->value];
        }

        if ($class_arg instanceof PhpParser\Node\Expr\ClassConstFetch
            && $class_arg->name instanceof Identifier
            && strtolower($class_arg->name->name) === 'class'
            && $class_arg->class instanceof Name
        ) {
            $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameObject(
                $class_arg->class,
                $file_source->getAliases(),
            );

            return [$fq_class_name . '::' . $method_name_arg->value];
        }

        $class_arg_type = $file_source instanceof StatementsAnalyzer
            ? $file_source->node_data->getType($class_arg)
            : null;

        if (!$class_arg_type
            && $context
            && $class_arg instanceof PhpParser\Node\Expr\Variable
            && is_string($class_arg->name)
        ) {
            $class_arg_type = $context->vars_in_scope['$' . $class_arg->name] ?? null;
        }

        if (!$class_arg_type) {
            return [];
        }

        return self::getMethodIdsFromObjectType($class_arg_type, $method_name_arg->value);
    }

    /**
     * The functions and methods a callable names, written in the call or held by what is given to it, as a variable
     *
     * @return list<non-empty-string>
     */
    public static function getFunctionIdsFromCallable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $callable,
        Union $callable_type,
    ): array {
        $function_ids = self::getFunctionIdsFromCallableArg($statements_analyzer, $callable);

        if ($function_ids !== []) {
            return $function_ids;
        }

        $function_ids = self::getFunctionIdsFromCallableType($callable_type);

        foreach ($function_ids as $function_id) {
            $class_name = explode('::', $function_id)[0];

            // a class only a string names isn't scanned: it may exist
            if ($class_name !== $function_id
                && $function_id[0] !== '$'
                && !in_array(strtolower($class_name), ['self', 'static', 'parent'], true)
                && !$statements_analyzer->codebase->classlikes->classOrInterfaceOrEnumExists($class_name)
            ) {
                return [];
            }
        }

        return $function_ids;
    }

    /**
     * The functions and methods a value of the type names (`'f'`, `[$object, 'method']`): none when one of the
     * callables it may be isn't known
     *
     * @return list<non-empty-string>
     * @psalm-pure
     */
    private static function getFunctionIdsFromCallableType(Union $callable_type): array
    {
        $function_ids = [];

        foreach ($callable_type->getAtomicTypes() as $atomic_type) {
            $atomic_ids = match (true) {
                $atomic_type instanceof TLiteralString => self::getFunctionIdsFromString($atomic_type->value),
                $atomic_type instanceof TKeyedArray => self::getMethodIdsFromPair($atomic_type),
                default => [],
            };

            if ($atomic_ids === []) {
                return [];
            }

            $function_ids = [...$function_ids, ...$atomic_ids];
        }

        return $function_ids;
    }

    /**
     * @return list<non-empty-string>
     * @psalm-pure
     */
    private static function getMethodIdsFromPair(TKeyedArray $pair): array
    {
        $class_type = $pair->properties[0] ?? null;
        $method_name_type = $pair->properties[1] ?? null;

        if ($class_type === null
            || $method_name_type === null
            || count($pair->properties) !== 2
            || $pair->fallback_params !== null
            || $class_type->possibly_undefined
            || $method_name_type->possibly_undefined
            || !$method_name_type->allStringLiterals()
            // `[$a, 'x']|[$b, 'y']` is one pair, which doesn't tell the method of each object
            || (!$class_type->isSingleAtomic() && !$method_name_type->isSingleAtomic())
        ) {
            return [];
        }

        $method_ids = [];

        foreach ($method_name_type->getLiteralStrings() as $method_name) {
            if (!self::canNameMethod($method_name->value)) {
                return [];
            }

            foreach ($class_type->getAtomicTypes() as $class_atomic_type) {
                // a pair without an object is no callable
                if ($class_atomic_type instanceof TNull) {
                    continue;
                }

                if ($class_atomic_type instanceof TLiteralString) {
                    $class_name = (string) preg_replace('/^\\\/', '', $class_atomic_type->value, 1);
                    $atomic_ids = $class_name === '' ? [] : [$class_name . '::' . $method_name->value];
                } else {
                    $atomic_ids = self::getMethodIdsFromObjectType(
                        new Union(
                            $class_atomic_type instanceof TTemplateParam
                                ? CastAnalyzer::getTemplateBoundAtomics($class_atomic_type)
                                : [$class_atomic_type],
                        ),
                        $method_name->value,
                    );
                }

                if ($atomic_ids === []) {
                    return [];
                }

                $method_ids = [...$method_ids, ...$atomic_ids];
            }
        }

        return $method_ids;
    }

    /**
     * @return list<non-empty-string>
     * @psalm-pure
     */
    private static function getFunctionIdsFromString(string $callable): array
    {
        $potential_id = (string) preg_replace('/^\\\/', '', $callable, 1);

        return $potential_id !== ''
            && preg_match('/^[A-Za-z0-9_]+(\\\[A-Za-z0-9_]+)*(::[A-Za-z0-9_]+)?$/', $potential_id)
            ? [$potential_id]
            : [];
    }

    /**
     * No identifier holds an empty name, and the ids are split on `::` and `&`
     *
     * @psalm-pure
     */
    private static function canNameMethod(string $name): bool
    {
        return !preg_match('/^$|::|&/D', $name);
    }

    /**
     * @return list<non-empty-string>
     */
    public static function getFunctionIdsFromFirstClassCallable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\CallLike $callable,
    ): array {
        if ($callable instanceof PhpParser\Node\Expr\FuncCall) {
            if (!$callable->name instanceof Name) {
                return [];
            }

            return [
                $statements_analyzer->codebase->functions->getCalledFunctionName($callable->name, $statements_analyzer),
            ];
        }

        if ($callable instanceof PhpParser\Node\Expr\StaticCall) {
            if (!$callable->class instanceof Name || !$callable->name instanceof Identifier) {
                return [];
            }

            $fq_class_name = ClassLikeAnalyzer::getFQCLNFromNameObject(
                $callable->class,
                $statements_analyzer->getAliases(),
            );

            return [$fq_class_name . '::' . $callable->name->name];
        }

        if ($callable instanceof PhpParser\Node\Expr\MethodCall
            && $callable->name instanceof Identifier
            && ($object_type = $statements_analyzer->node_data->getType($callable->var))
        ) {
            return self::getMethodIdsFromObjectType($object_type, $callable->name->name);
        }

        return [];
    }

    /**
     * @return list<non-empty-string>
     * @psalm-pure
     */
    private static function getMethodIdsFromObjectType(Union $object_type, string $method_name): array
    {
        $method_ids = [];

        foreach ($object_type->getAtomicTypes() as $type_part) {
            if ($type_part instanceof TNamedObject) {
                // the method method_exists() asserts on an object is none the class declares
                foreach ($type_part->extra_types as $extra_type) {
                    if ($extra_type instanceof TObjectWithProperties
                        && isset($extra_type->methods[strtolower($method_name)])
                    ) {
                        continue 2;
                    }
                }

                $method_id = $type_part->value . '::' . $method_name;

                foreach (CallableTypeComparator::getIntersectionClassNames($type_part->extra_types) as $class_name) {
                    $method_id .= '&' . $class_name . '::' . $method_name;
                }

                $method_ids[] = '$' . $method_id;
            }
        }

        return $method_ids;
    }

    /**
     * @psalm-pure
     */
    private static function getUnqualifiedFunctionName(string $function_id): string
    {
        $separator_position = strrpos($function_id, '\\');

        return $separator_position === false ? $function_id : substr($function_id, $separator_position + 1);
    }

    /**
     * Reports a function that is called with another casing than the one it is declared with
     *
     * @param string $written_name the name of the call, qualified or not
     */
    public static function checkFunctionNameCase(
        StatementsAnalyzer $statements_analyzer,
        FunctionStorage $function_storage,
        string $written_name,
        CodeLocation $code_location,
        string $function_id,
    ): void {
        if ($function_storage->cased_name === null) {
            return;
        }

        if ($function_storage->cased_name === $written_name) {
            return;
        }

        $declared_name = self::getUnqualifiedFunctionName($function_storage->cased_name);
        $written_name = self::getUnqualifiedFunctionName($written_name);

        if ($declared_name !== $written_name) {
            IssueBuffer::maybeAdd(
                new WrongCaseFunction(
                    'Function ' . $written_name . ' is declared as ' . $declared_name . ' and has wrong casing',
                    $code_location,
                    $function_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * @param  non-empty-string     $function_id
     * @param  bool                 $can_be_in_root_scope if true, the function can be shortened to the root version
     */
    public static function checkFunctionExists(
        StatementsAnalyzer $statements_analyzer,
        string &$function_id,
        CodeLocation $code_location,
        bool $can_be_in_root_scope,
        ?Context $context = null,
    ): bool {
        $cased_function_id = $function_id;
        $function_id = strtolower($function_id);

        $codebase = $statements_analyzer->codebase;

        if (!$codebase->functions->functionExists($statements_analyzer, $function_id)) {
            /** @var non-empty-lowercase-string */
            $root_function_id = (string) preg_replace('/.*\\\/', '', $function_id);

            if ($can_be_in_root_scope
                && $function_id !== $root_function_id
                && $codebase->functions->functionExists($statements_analyzer, $root_function_id)
            ) {
                $function_id = $root_function_id;
            } elseif ($context !== null
                && (isset($context->phantom_functions[$function_id])
                    || ($can_be_in_root_scope && isset($context->phantom_functions[$root_function_id])))
            ) {
                return false;
            } else {
                IssueBuffer::maybeAdd(
                    new UndefinedFunction(
                        'Function ' . $cased_function_id . ' does not exist'
                            .', consider enabling the allFunctionsGlobal config option if scanning legacy codebases',
                        $code_location,
                        $function_id,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                return false;
            }
        }

        // The function is known to Psalm (its stubbed signature is always loaded so analysis is
        // unaffected), but a native function introduced in a later PHP version is undefined when
        // analysing an older version without a polyfill. The issue is reported without treating
        // the call as unknown, so its stubbed signature is still used for the rest of analysis.
        $function_storage = $codebase->functions->findStorage($statements_analyzer, $function_id);

        if ($function_storage === null) {
            return true;
        }

        self::checkFunctionNameCase(
            $statements_analyzer,
            $function_storage,
            $cased_function_id,
            $code_location,
            $function_id,
        );

        $since_php_version_id = $function_storage->since_php_version_id;

        // A native function (from a stub or the runtime's reflection) with no `@since` is dated by
        // the versioned callmaps. A polyfill declared in PHP code makes it available.
        $is_native = $function_storage->location === null
            || $codebase->scanner->isStubFile($function_storage->location->file_path);

        if ($since_php_version_id === null && $is_native) {
            $since_php_version_id = InternalCallMapHandler::getIntroducingPhpVersionId($function_id);
        }

        if ($since_php_version_id !== null
            && $is_native
            && ($codebase->getGuardedPhpVersionId($context) ?? $codebase->analysis_php_version_id)
                < $since_php_version_id
            && !$codebase->functions->isDeclaredInCode($function_id, $codebase->scanner)
        ) {
            IssueBuffer::maybeAdd(
                new UndefinedFunction(
                    'Function ' . $cased_function_id . ' '
                        . $codebase->getUnavailableSymbolMessageSuffix($since_php_version_id),
                    $code_location,
                    $function_id,
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        return true;
    }

    /**
     * The assertions on a parameter with its offset replaced by the offset of the argument given for it, which differs
     * when arguments are named. Assertions on a parameter no argument is given for, or whose argument is in an unpacked
     * array, are dropped. An assertion on what a method returns for some of the arguments gets them in place of the
     * parameters ({@see self::getAssertionWithArguments()}).
     *
     * An assertion on a scalar parameter of an internal function doesn't narrow an argument that may be `mixed` in
     * coercive mode: PHP converts a scalar or a Stringable object to the type of the parameter, so the argument keeps
     * its own type (an `SplFileInfo` passed to `is_link()` is no `non-empty-string`).
     *
     * @param array<Possibilities> $assertions
     * @param list<PhpParser\Node\Arg> $args
     * @return list<Possibilities>
     * @psalm-capabilities read-props|write-this-props
     */
    public static function getAssertionsOnArgs(
        array $assertions,
        FunctionLikeStorage $storage,
        array $args,
        NodeDataProvider $node_data,
        bool $strict_types,
        Context $context,
        Codebase $codebase,
    ): array {
        if (!$strict_types && self::isInCallMap($storage)) {
            $assertions = array_filter(
                $assertions,
                static fn(Possibilities $assertion): bool
                    => !self::isOnAMixedArgumentOfAScalarParameter($assertion, $storage, $args, $node_data),
            );
        }

        $arg_offsets = [];
        $has_named_arg = false;
        $has_unpacked_arg = false;

        foreach ($args as $arg_offset => $arg) {
            $has_unpacked_arg = $has_unpacked_arg || $arg->unpack;

            if ($arg->name === null) {
                if (!$has_unpacked_arg) {
                    $arg_offsets[$arg_offset] ??= $arg_offset;
                }

                continue;
            }

            $has_named_arg = true;

            $param_offset = $storage->getParamOffset($arg->name->name);

            if ($param_offset !== null) {
                $arg_offsets[$param_offset] ??= $arg_offset;
            }
        }

        if (!$has_named_arg && !$has_unpacked_arg) {
            return self::getAssertionsWithArguments(
                array_values($assertions),
                $args,
                $arg_offsets,
                $context,
                $codebase,
            );
        }

        $assertions_on_args = [];

        foreach ($assertions as $assertion) {
            if (is_int($assertion->var_id)) {
                if (isset($arg_offsets[$assertion->var_id])) {
                    $assertions_on_args[] = new Possibilities($arg_offsets[$assertion->var_id], $assertion->rule);
                }
            } elseif (preg_match('/^(\d+)(->.+)$/', $assertion->var_id, $matches) === 1
                && isset($matches[1], $matches[2])
            ) {
                // `1->name` is a property of the argument passed for the parameter at position 1, `1->get()` a method
                if (isset($arg_offsets[(int) $matches[1]])) {
                    $assertions_on_args[] = new Possibilities(
                        $arg_offsets[(int) $matches[1]] . $matches[2],
                        $assertion->rule,
                    );
                }
            } else {
                $assertions_on_args[] = $assertion;
            }
        }

        return self::getAssertionsWithArguments($assertions_on_args, $args, $arg_offsets, $context, $codebase);
    }

    /**
     * @psalm-capabilities read-props|write-this-props
     */
    private static function isInCallMap(FunctionLikeStorage $storage): bool
    {
        $name = $storage->cased_name;

        if ($name === null) {
            return false;
        }

        if (!$storage instanceof MethodStorage) {
            return InternalCallMapHandler::inCallMap($name);
        }

        // a method of the project (with a location, not stubbed) declares its own signature, even named like a builtin
        return $storage->defining_fqcln !== null
            && ($storage->location === null || $storage->stubbed)
            && InternalCallMapHandler::inCallMap($storage->defining_fqcln . '::' . $name);
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    private static function isOnAMixedArgumentOfAScalarParameter(
        Possibilities $assertion,
        FunctionLikeStorage $storage,
        array $args,
        NodeDataProvider $node_data,
    ): bool {
        if (!is_int($assertion->var_id) || !isset($storage->params[$assertion->var_id])) {
            return false;
        }

        $param = $storage->params[$assertion->var_id];

        if ($param->type === null || $param->is_variadic) {
            return false;
        }

        foreach ($param->type->getAtomicTypes() as $atomic_type) {
            // a template is as scalar as its bound
            $bound_types = $atomic_type instanceof TTemplateParam ? $atomic_type->as->getAtomicTypes() : [$atomic_type];

            foreach ($bound_types as $bound_type) {
                if (!$bound_type instanceof Scalar) {
                    return false;
                }
            }
        }

        $arg = ArgumentsAnalyzer::getArgByPositionOrName(
            $args,
            $assertion->var_id,
            $param->name,
            stop_at_unpack: false,
        );
        $arg_type = $arg ? $node_data->getType($arg->value) : null;

        return $arg_type !== null && $arg_type->hasMixed();
    }

    /**
     * The assertions of a call minus those on `$this` and its properties, for a call with no object to assert them on
     *
     * @template TKey of array-key
     * @param array<TKey, Possibilities> $possibilities
     * @return array<TKey, Possibilities>
     * @psalm-capabilities read-props
     */
    private static function removeThisAssertions(array $possibilities): array
    {
        return array_filter(
            $possibilities,
            static fn(Possibilities $assertion): bool => !is_string($assertion->var_id)
                || ($assertion->var_id !== '$this' && !str_starts_with($assertion->var_id, '$this->')),
        );
    }

    /**
     * Records on a call of several targets the assertions all of them make, and apart from them those only some
     * targets make: the side they are on doesn't fail as a whole where the call has the other result
     *
     * @param list<array<int, Possibilities>> $targets_if_true_assertions
     * @param list<array<int, Possibilities>> $targets_if_false_assertions
     */
    public static function setCommonAssertions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        array $targets_if_true_assertions,
        array $targets_if_false_assertions,
    ): void {
        $node_data = $statements_analyzer->node_data;
        $codebase = $statements_analyzer->codebase;

        if (!$targets_if_true_assertions || !$targets_if_false_assertions) {
            // an earlier analysis of the call may have had several targets
            $node_data->setAssertionsOfSomeTargets($stmt, [], []);

            return;
        }

        $if_true_assertions = self::getCommonAssertions($targets_if_true_assertions);
        $if_false_assertions = self::getCommonAssertions($targets_if_false_assertions);

        $node_data->setIfTrueAssertions($stmt, [
            ...$if_true_assertions,
            ...self::getUnionAssertions($targets_if_true_assertions, $if_true_assertions, $codebase),
        ]);
        $node_data->setIfFalseAssertions($stmt, [
            ...$if_false_assertions,
            ...self::getUnionAssertions($targets_if_false_assertions, $if_false_assertions, $codebase),
        ]);
        $node_data->setAssertionsOfSomeTargets(
            $stmt,
            self::getAssertionsOfSomeTargets($if_true_assertions, $targets_if_true_assertions),
            self::getAssertionsOfSomeTargets($if_false_assertions, $targets_if_false_assertions),
        );
    }

    /**
     * @param list<Possibilities> $common_assertions
     * @param list<array<int, Possibilities>> $targets_assertions
     * @return list<Possibilities>
     * @psalm-capabilities read-props
     */
    private static function getAssertionsOfSomeTargets(array $common_assertions, array $targets_assertions): array
    {
        $common_ids = [];

        foreach ($common_assertions as $possibilities) {
            $common_ids[self::getPossibilitiesId($possibilities)] = true;
        }

        $assertions_of_some_targets = [];

        foreach ($targets_assertions as $assertions) {
            foreach ($assertions as $possibilities) {
                if (!isset($common_ids[self::getPossibilitiesId($possibilities)])) {
                    $assertions_of_some_targets[] = $possibilities;
                }
            }
        }

        return $assertions_of_some_targets;
    }

    /**
     * For each variable every target asserts a type of in its own way, one assertion of any of those types. The rules
     * are equality ones, as a call having had this result doesn't make the same call on another receiver redundant.
     *
     * @param non-empty-list<array<int, Possibilities>> $targets_assertions
     * @param list<Possibilities> $common_assertions
     * @return list<Possibilities>
     */
    private static function getUnionAssertions(
        array $targets_assertions,
        array $common_assertions,
        Codebase $codebase,
    ): array {
        $targets_rules = [];

        foreach ($targets_assertions as $assertions) {
            $clauses = [];

            foreach (self::getAssertionsOfSomeTargets($common_assertions, [$assertions]) as $possibilities) {
                $rules = [];

                foreach ($possibilities->rule as $rule) {
                    if (!$rule instanceof IsType || self::isOfUnknownType($rule)) {
                        continue 2;
                    }

                    $rules[] = new IsIdentical($rule->type);
                }

                $clauses[$possibilities->var_id][] = $rules;
            }

            $target_rules = [];

            foreach ($clauses as $var_id => $var_clauses) {
                $target_rules[$var_id] = self::narrowestClause($var_clauses, $codebase);
            }

            $targets_rules[] = $target_rules;
        }

        $union_assertions = [];

        foreach (array_intersect_key(...$targets_rules) as $var_id => $_) {
            $union_assertions[] = new Possibilities($var_id, array_merge(...array_column($targets_rules, $var_id)));
        }

        return $union_assertions;
    }

    /**
     * The one clause of a target that asserts several of a variable, as separate clauses can't be united with those
     * of the other targets: the narrowest of them, else the intersection of object types, else the last one. Other
     * types aren't intersected, as intersectUnionTypes() leaves out a pair of atomic types whose intersection it
     * can't express, in unions and in type arguments, excluding values every tag allows.
     *
     * @param non-empty-list<list<IsIdentical>> $clauses
     * @return list<IsIdentical>
     */
    private static function narrowestClause(array $clauses, Codebase $codebase): array
    {
        $last = $clauses[count($clauses) - 1];

        if (count($clauses) === 1) {
            return $last;
        }

        $types = [];

        foreach ($clauses as $rules) {
            $atomic_types = array_map(static fn(IsIdentical $rule): Atomic => $rule->type, $rules);

            if ($atomic_types === []) {
                return $last;
            }

            // class constants and the like compare to nothing until resolved
            $types[] = TypeExpander::expandUnion($codebase, new Union($atomic_types), null, null, null);
        }

        // any clause holds on its own, so a wrong answer only costs precision; the last one is tried first
        foreach (array_reverse($types, true) as $offset => $type) {
            if (array_all($types, static function (Union $other) use ($codebase, $type): bool {
                $comparison = new TypeComparisonResult();

                // a value converted to be accepted, `int` to `float` or `Stringable` to `string`, is not contained
                return UnionTypeComparator::isContainedBy(
                    $codebase,
                    $type,
                    $other,
                    union_comparison_result: $comparison,
                    allow_float_int_equality: false,
                ) && $comparison->to_string_cast !== true;
            })) {
                return $clauses[$offset];
            }
        }

        $intersection = null;

        foreach ($types as $type) {
            if (!$type->isSingleAtomic() || $type->getSingleAtomic()::class !== TNamedObject::class) {
                return $last;
            }

            $intersection = Type::intersectUnionTypes($intersection, $type, $codebase);

            if ($intersection === null) {
                return $last;
            }
        }

        return array_values(array_map(
            static fn(Atomic $type): IsIdentical => new IsIdentical($type),
            $intersection->getAtomicTypes(),
        ));
    }

    /**
     * The assertions made by every possible target of a call, each as the target that says the least makes it: `=T`
     * or the `T` of a `Handler<*>` says less than `T`
     *
     * @param non-empty-list<array<int, Possibilities>> $targets_assertions
     * @return list<Possibilities>
     * @psalm-capabilities read-props
     */
    private static function getCommonAssertions(array $targets_assertions): array
    {
        $common = array_values(array_shift($targets_assertions));

        foreach ($targets_assertions as $assertions) {
            $assertions_by_id = [];

            foreach ($assertions as $possibilities) {
                $assertions_by_id[self::getPossibilitiesId($possibilities)] = $possibilities;
            }

            $still_common = [];

            foreach ($common as $possibilities) {
                $other_possibilities = $assertions_by_id[self::getPossibilitiesId($possibilities)] ?? null;

                if ($other_possibilities === null) {
                    continue;
                }

                $rules = [];

                foreach ($possibilities->rule as $offset => $rule) {
                    $other_rule = $other_possibilities->rule[$offset] ?? $rule;
                    $rules[] = $other_rule->hasEquality() && !self::isOfUnknownType($rule) ? $other_rule : $rule;
                }

                $still_common[] = new Possibilities($possibilities->var_id, $rules);
            }

            $common = $still_common;
        }

        return $common;
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getPossibilitiesId(Possibilities $possibilities): string
    {
        return $possibilities->var_id . ':' . implode('|', array_map(
            static fn(Assertion $rule): string => (string) match (true) {
                $rule instanceof IsType, $rule instanceof IsIdentical => new IsType($rule->type),
                $rule instanceof IsNotType, $rule instanceof IsNotIdentical => new IsNotType($rule->type),
                default => $rule,
            },
            $possibilities->rule,
        ));
    }

    /**
     * @psalm-pure
     */
    private static function isOfUnknownType(Assertion $rule): bool
    {
        return ($rule instanceof IsType || $rule instanceof IsNotType) && $rule->comparand !== null;
    }

    /**
     * `self` written in the assertions of a method of a trait, at any depth of the types, is the class using the trait
     *
     * @psalm-capabilities read-props
     */
    private static function resolveTraitSelf(Possibilities $possibilities, string $self_class): Possibilities
    {
        $rules = [];

        foreach ($possibilities->rule as $rule) {
            $atomic_type = $rule->getAtomicType();

            if ($atomic_type === null) {
                $rules[] = $rule;

                continue;
            }

            $union = (new Union([$atomic_type]))->replaceClassLike('self', $self_class);

            foreach ($union->getAtomicTypes() as $resolved_atomic_type) {
                $rules[] = $rule->setAtomicType($resolved_atomic_type);
            }
        }

        return new Possibilities($possibilities->var_id, $rules);
    }

    /**
     * An assertion on a static property of `self`, `parent` or `static` is about the property of the class they name
     * in the called method, and also about that property named through `self::` of the caller or through the class
     * the call names, when it is the same property. Those the caller cannot name are dropped.
     *
     * @param array<Possibilities> $assertions
     * @param ?string $self_class the class `self` is in the called method, null for a function
     * @param ?string $static_class the class `static` is in the called method, `static` when the call forwards the
     *                              caller's, null when unknown
     * @param ?string $called_class the class the call names, or the class of the object it is made on
     * @return list<Possibilities>
     * @psalm-capabilities read-props
     */
    public static function resolveStaticPropertyAssertionClasses(
        array $assertions,
        Codebase $codebase,
        Context $context,
        ?string $self_class,
        ?string $static_class,
        ?string $called_class = null,
    ): array {
        $resolved_assertions = [];

        foreach ($assertions as $assertion) {
            if (!is_string($assertion->var_id)
                || !preg_match('/^(self|parent|static)::\$(\w+)(.*)$/is', $assertion->var_id, $matches)
            ) {
                $resolved_assertions[] = $assertion;

                continue;
            }

            [, $class_keyword, $property_name, $rest] = $matches;

            $class = match (strtolower($class_keyword)) {
                'self' => $self_class,
                'parent' => $self_class !== null
                    ? $codebase->classlikes->getStorageFor($self_class)?->parent_class
                    : null,
                default => $static_class,
            };

            if ($class === null) {
                continue;
            }

            if ($class === 'static') {
                $resolved_assertions[] = new Possibilities('static::$' . $property_name . $rest, $assertion->rule);

                continue;
            }

            $class_storage = $codebase->classlikes->getStorageFor($class);

            if ($class_storage === null) {
                continue;
            }

            $asserted_classes = [$class_storage->name => true];

            foreach ([$context->self, $called_class] as $alias_class) {
                $alias_storage = $alias_class !== null ? $codebase->classlikes->getStorageFor($alias_class) : null;

                if ($alias_storage !== null
                    && isset($class_storage->appearing_property_ids[$property_name])
                    && ($alias_storage->appearing_property_ids[$property_name] ?? null)
                        === $class_storage->appearing_property_ids[$property_name]
                ) {
                    $asserted_classes[$alias_storage->name] = true;
                }
            }

            foreach ($asserted_classes as $asserted_class => $_) {
                $resolved_assertions[] = new Possibilities(
                    $asserted_class . '::$' . $property_name . $rest,
                    $assertion->rule,
                );
            }
        }

        return $resolved_assertions;
    }

    /**
     * Lets the AfterMethodCallAnalysis handlers see the call, and returns the return type they leave
     */
    public static function dispatchAfterMethodCallAnalysis(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        MethodIdentifier $method_id,
        Context $context,
        ?Union $return_type_candidate,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;
        $event_dispatcher = $codebase->config->eventDispatcher;

        if (!$event_dispatcher->hasAfterMethodCallAnalysisHandlers()) {
            return $return_type_candidate;
        }

        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($appearing_method_id !== null && $declaring_method_id !== null) {
            /** @var PhpParser\Node\Expr\StaticCall|null $written_stmt set by AtomicStaticCallAnalyzer */
            $written_stmt = $stmt->getAttribute(self::FORWARDED_STATIC_CALL_ATTRIBUTE);

            $event = new AfterMethodCallAnalysisEvent(
                $written_stmt ?? $stmt,
                (string) $method_id,
                (string) $appearing_method_id,
                (string) $declaring_method_id,
                $context,
                $statements_analyzer,
                $codebase,
                [],
                $return_type_candidate,
            );

            $event_dispatcher->dispatchAfterMethodCallAnalysis($event);
            FileManipulationBuffer::add($statements_analyzer->getFilePath(), $event->getFileReplacements());
            $return_type_candidate = $event->getReturnTypeCandidate();
        }

        return $return_type_candidate;
    }

    /**
     * Applies the assertions of the called method to the context, and records its conditional ones on the call
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param non-falsy-string|null $this_var_id the variable `$this` of the called method is, if any
     * @param ?string $static_class the class `static` is in the called method, `static` when the call forwards the
     *                              caller's, null when unknown
     * @param TNamedObject|TTemplateParam|null $static_type what `static` is in the types of the assertions
     * @param string|TNamedObject|TTemplateParam|null $context_static_type the same, for the assertions applied to the
     *                                                                     context, any subclass of it for a class name
     */
    public static function applyMethodAssertions(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        Identifier $stmt_name,
        array $args,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        ClassLikeStorage $class_storage,
        TemplateResult $template_result,
        Context $context,
        string $fq_class_name,
        ?string $this_var_id,
        ?string $static_class,
        TNamedObject|TTemplateParam|null $static_type,
        string|TNamedObject|TTemplateParam|null $context_static_type,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $assertions_by_kind = AssertionsFromInheritanceResolver::resolve($codebase, $method_storage, $class_storage);

        if ($assertions_by_kind === [[], [], []]) {
            return;
        }

        [$assertions, $if_true_assertions, $if_false_assertions] = array_map(
            /** @param array<int, Possibilities> $kind_assertions */
            static fn(array $kind_assertions): array => self::markUnknownClasses(
                self::markUnknownTypeArguments($kind_assertions, $template_result, $class_storage, $codebase, $stmt),
                $template_result,
                $stmt,
                $method_storage,
            ),
            $assertions_by_kind,
        );

        // `self` in the assertions of a method of a trait is the class using the trait, where it appears
        $trait_self_class = $codebase->methods->getAppearingMethodId($method_id)->fq_class_name
            ?? $class_storage->name;

        if ($assertions) {
            $var_assertions = self::resolveStaticPropertyAssertionClasses(
                self::getAssertionsOnArgs(
                    $assertions,
                    $method_storage,
                    $args,
                    $statements_analyzer->node_data,
                    $context->strict_types,
                    $context,
                    $codebase,
                ),
                $codebase,
                $context,
                $trait_self_class,
                $static_class,
                $fq_class_name,
            );

            $apply_assertions = static function (Context $context) use (
                $stmt_name,
                $this_var_id,
                $var_assertions,
                $args,
                $template_result,
                $statements_analyzer,
                $context_static_type,
                $trait_self_class,
            ): void {
                self::applyAssertionsToContext(
                    $stmt_name,
                    $this_var_id,
                    $var_assertions,
                    $args,
                    $template_result,
                    $context,
                    $statements_analyzer,
                    $context_static_type,
                    $trait_self_class,
                );
            };

            $union_receiver_assertions = UnionReceiverAssertions::forCall($stmt, $context);

            if ($union_receiver_assertions !== null) {
                $union_receiver_assertions->apply($context, $apply_assertions);
            } else {
                $apply_assertions($context);
            }
        }

        self::setConditionalAssertions(
            $stmt,
            $if_true_assertions,
            $if_false_assertions,
            $method_storage,
            $args,
            $template_result,
            $this_var_id,
            $static_type,
            $trait_self_class,
            $static_class,
            $fq_class_name,
            $context,
            $statements_analyzer,
        );
    }

    /**
     * The assertions with the types naming a template that the receiver binds to an unknown type argument
     * (`Handler<*>`, `Handler<covariant Node>`) marked as such: the bound that replaces the template holds for a value
     * of the unknown type, but not being of that type doesn't exclude the bound.
     *
     * The object the method is called on, and what it declares with the same template, are of the same unknown type,
     * so that the negation holds for them: a `T|null` property that is not a `T` is null.
     *
     * @param array<int, Possibilities> $assertions
     * @return array<int, Possibilities>
     */
    private static function markUnknownTypeArguments(
        array $assertions,
        TemplateResult $template_result,
        ClassLikeStorage $class_storage,
        Codebase $codebase,
        PhpParser\Node\Expr\CallLike $stmt,
    ): array {
        if ($template_result->star_bindings === []) {
            return $assertions;
        }

        // two calls don't check the same type: their assertions are not each other's negation
        $call_id = ExpressionIdentifier::getPositionId($stmt);

        foreach ($assertions as $offset => $possibilities) {
            if ($possibilities->var_id === '$this') {
                continue;
            }

            $member_type = self::getAssertedMemberType($possibilities->var_id, $class_storage, $codebase);
            $member_templates = $member_type !== null ? self::getTemplateIds($member_type, $class_storage) : [];
            $rules = [];

            foreach ($possibilities->rule as $rule) {
                if (($rule instanceof IsType || $rule instanceof IsIdentical)
                    && array_diff_key(
                        self::getTemplateIds(new Union([$rule->type]), $class_storage, $template_result),
                        $member_templates,
                    ) !== []
                ) {
                    $rules[] = new IsType($rule->type, $call_id);
                } elseif (($rule instanceof IsNotType || $rule instanceof IsNotIdentical)
                    && array_diff_key(
                        // not being of a type wider than X, as the `T` of a `contravariant X` is, is not being of X
                        self::getTemplateIds(new Union([$rule->type]), $class_storage, $template_result, false),
                        $member_templates,
                    ) !== []
                ) {
                    $rules[] = new IsNotType($rule->type, $call_id);
                } else {
                    $rules[] = $rule;
                }
            }

            $assertions[$offset] = new Possibilities($possibilities->var_id, $rules);
        }

        return $assertions;
    }

    /**
     * The assertions with the types naming a template that a class-string argument binds to an unknown class within
     * its bound (the `T` of a `class-string<T>` parameter given a `class-string<Node>`) marked as such: the object
     * may be a `Node` without being of that class, as for `$object instanceof $class`.
     *
     * @param array<int, Possibilities> $assertions
     * @return array<int, Possibilities>
     */
    public static function markUnknownClasses(
        array $assertions,
        TemplateResult $template_result,
        PhpParser\Node\Expr\CallLike $stmt,
        FunctionLikeStorage $storage,
    ): array {
        if ($template_result->unknown_class_bindings === []) {
            return $assertions;
        }

        $call_id = ExpressionIdentifier::getPositionId($stmt);

        foreach ($assertions as $offset => $possibilities) {
            $rules = [];

            foreach ($possibilities->rule as $rule) {
                if (($rule instanceof IsType || $rule instanceof IsNotType)
                    && $rule->comparand === null
                    && self::namesUnknownClass($rule->type, $template_result, $possibilities->var_id, $stmt, $storage)
                ) {
                    $rules[] = $rule instanceof IsType
                        ? new IsType($rule->type, $call_id)
                        : new IsNotType($rule->type, $call_id);
                } else {
                    $rules[] = $rule;
                }
            }

            $assertions[$offset] = new Possibilities($possibilities->var_id, $rules);
        }

        return $assertions;
    }

    /**
     * @param int|string $var_id what the type is asserted on: the class of that variable is known for it
     */
    private static function namesUnknownClass(
        Atomic $type,
        TemplateResult $template_result,
        int|string $var_id,
        PhpParser\Node\Expr\CallLike $stmt,
        FunctionLikeStorage $storage,
    ): bool {
        // a template bounded by a marked one may still be known: `U` of `@template U of T` bound by an argument
        $collector = new TemplateTypeCollector(true, false);
        $collector->traverseArray([$type]);

        foreach ($collector->getTemplateTypes() as $template) {
            $unknown_class = $template_result->unknown_class_bindings[$template->param_name][$template->defining_class]
                ?? null;

            if ($unknown_class === true
                || ($unknown_class !== null && $unknown_class !== self::getAssertedVarId($var_id, $stmt, $storage))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The variable a call asserts something on: the object it is called on, or the argument given to a parameter
     */
    private static function getAssertedVarId(
        int|string $var_id,
        PhpParser\Node\Expr\CallLike $stmt,
        FunctionLikeStorage $storage,
    ): ?string {
        if ($var_id === '$this') {
            return $stmt instanceof PhpParser\Node\Expr\MethodCall
                ? ExpressionIdentifier::getExtendedVarId($stmt->var, null)
                : null;
        }

        if (!is_int($var_id) || $stmt->isFirstClassCallable()) {
            return null;
        }

        $arg = TaintStore::getArgsByParam($storage, $stmt->getArgs())[$var_id][0] ?? null;

        return $arg !== null ? ExpressionIdentifier::getExtendedVarId($arg->value, null) : null;
    }

    /**
     * The templates a type names. Those of a class that the called class extends are replaced by the ones of the type
     * they stand for: `U` is `T` in a `Child<T>` that extends `Base<list<T>>`.
     *
     * @param ?TemplateResult $unknown_in only those that this result binds to an unknown type argument
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getTemplateIds(
        Union $type,
        ClassLikeStorage $class_storage,
        ?TemplateResult $unknown_in = null,
        bool $with_contravariant = true,
    ): array {
        $collector = new TemplateTypeCollector(true);
        $collector->traverseArray($type->getAtomicTypes());
        $templates = [];

        foreach ($collector->getTemplateTypes() as $template) {
            if ($unknown_in === null || $unknown_in->isBoundToUnknownType($template, $with_contravariant)) {
                $templates[] = $template;
            }
        }

        $ids = [];
        $seen = [];

        while ($templates !== []) {
            $template = array_pop($templates);
            $id = $template->param_name . ':' . $template->defining_class;

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $extended_type = $template->defining_class !== $class_storage->name
                ? $class_storage->template_extended_params[$template->defining_class][$template->param_name] ?? null
                : null;

            if ($extended_type === null) {
                $ids[$id] = true;
                continue;
            }

            $collector = new TemplateTypeCollector(true);
            $collector->traverseArray($extended_type->getAtomicTypes());
            $templates = [...$templates, ...$collector->getTemplateTypes()];
        }

        return $ids;
    }

    /**
     * The declared type of the property or of the method of the called object an assertion is on (`$this->value`,
     * `$this->get()`), null if it is on anything else
     */
    private static function getAssertedMemberType(
        int|string $var_id,
        ClassLikeStorage $class_storage,
        Codebase $codebase,
    ): ?Union {
        if (!is_string($var_id) || !str_starts_with($var_id, '$this->')) {
            return null;
        }

        $member = substr($var_id, strlen('$this->'));

        if (str_ends_with($member, ')')) {
            $self_class = $class_storage->name;

            return $codebase->methods->getMethodReturnType(
                $codebase,
                new MethodIdentifier($class_storage->name, strtolower(substr($member, 0, (int) strpos($member, '(')))),
                $self_class,
            );
        }

        $declaring_class = $class_storage->declaring_property_ids[$member] ?? null;

        return $declaring_class !== null
            ? $codebase->properties->getStorage($declaring_class . '::$' . $member)->type
            : $class_storage->pseudo_property_get_types['$' . $member] ?? null;
    }

    /**
     * Records what a method call asserts when it returns true and when it returns false
     *
     * @param array<int, Possibilities> $if_true_assertions
     * @param array<int, Possibilities> $if_false_assertions
     * @param list<PhpParser\Node\Arg> $args
     * @param non-falsy-string|null $this_var_id the object the method is called on, null when the call has none
     * @param ?string $static_class the class `static` is in the called method, as for
     *                              resolveStaticPropertyAssertionClasses()
     */
    private static function setConditionalAssertions(
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        array $if_true_assertions,
        array $if_false_assertions,
        MethodStorage $method_storage,
        array $args,
        TemplateResult $template_result,
        ?string $this_var_id,
        TNamedObject|TTemplateParam|null $static_type,
        string $self_class,
        ?string $static_class,
        string $called_class,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
    ): void {
        $codebase = $statements_analyzer->codebase;

        foreach ([true, false] as $if_true) {
            $assertions = $if_true ? $if_true_assertions : $if_false_assertions;

            if ($this_var_id === null) {
                $assertions = self::removeThisAssertions($assertions);
            }

            if ($assertions === []) {
                continue;
            }

            $assertions = array_map(
                static fn(Possibilities $assertion): Possibilities => self::resolveTraitSelf(
                    $assertion->getUntemplatedCopy($template_result, $this_var_id, $codebase, $static_type),
                    $self_class,
                ),
                self::resolveStaticPropertyAssertionClasses(
                    self::getAssertionsOnArgs(
                        $assertions,
                        $method_storage,
                        $args,
                        $statements_analyzer->node_data,
                        $context->strict_types,
                        $context,
                        $codebase,
                    ),
                    $codebase,
                    $context,
                    $self_class,
                    $static_class,
                    $called_class,
                ),
            );

            if ($if_true) {
                $statements_analyzer->node_data->setIfTrueAssertions($stmt, $assertions);
            } else {
                $statements_analyzer->node_data->setIfFalseAssertions($stmt, $assertions);
            }
        }
    }

    /**
     * @param list<Possibilities> $assertions
     * @param list<PhpParser\Node\Arg> $args
     * @param array<int, int> $arg_offsets the offset of the argument given for each parameter
     * @return list<Possibilities>
     * @psalm-capabilities read-props
     */
    private static function getAssertionsWithArguments(
        array $assertions,
        array $args,
        array $arg_offsets,
        Context $context,
        Codebase $codebase,
    ): array {
        $assertions_with_arguments = [];

        foreach ($assertions as $assertion) {
            $assertion = self::getAssertionWithArguments($assertion, $args, $arg_offsets, $context, $codebase);

            if ($assertion !== null) {
                $assertions_with_arguments[] = $assertion;
            }
        }

        return $assertions_with_arguments;
    }

    /**
     * An assertion on what a method returns for some arguments (`$this->get(#0)`, see
     * FunctionLikeDocblockScanner::getCallTargetWithArgumentOffsets()) with the arguments of the call in place of the
     * parameters, or null when one of them can't stand in the id of the call
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param array<int, int> $arg_offsets the offset of the argument given for each parameter
     * @psalm-capabilities read-props
     */
    private static function getAssertionWithArguments(
        Possibilities $assertion,
        array $args,
        array $arg_offsets,
        Context $context,
        Codebase $codebase,
    ): ?Possibilities {
        $var_id = $assertion->var_id;

        if (!is_string($var_id) || !str_contains($var_id, '#') || !str_ends_with($var_id, ')')) {
            return $assertion;
        }

        $call_start = (int) strrpos($var_id, '(');
        $arguments = [];

        // the arguments of the call are literals without a comma or parameter offsets
        foreach (explode(', ', substr($var_id, $call_start + 1, -1)) as $argument) {
            if (str_starts_with($argument, '#')) {
                $arg = $args[$arg_offsets[(int) substr($argument, 1)] ?? -1] ?? null;
                $argument = $arg === null || $arg->unpack
                    ? null
                    : ExpressionIdentifier::getRememberedMethodCallArgumentId($arg->value, $context, $codebase);

                if ($argument === null) {
                    return null;
                }
            }

            $arguments[] = $argument;
        }

        return new Possibilities(
            substr($var_id, 0, $call_start) . '(' . implode(', ', $arguments) . ')',
            $assertion->rule,
        );
    }

    /**
     * Reports an assertion no value of the asserted type can pass
     *
     * @param Identifier|Name $expr
     */
    private static function reportImpossibleAssertion(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\NodeAbstract $expr,
        Union $assertion_type,
        Union $asserted_type,
    ): void {
        IssueBuffer::maybeAdd(
            new TypeDoesNotContainType(
                $asserted_type->getId() . ' is not contained by ' . $assertion_type->getId(),
                new CodeLocation($statements_analyzer, $expr),
                $asserted_type->getId() . ' ' . $assertion_type->getId(),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * What the rules of an assertion, at least one of which holds, say of $asserted_type at a call: none when one of
     * them says nothing
     *
     * @param Identifier|Name $expr
     * @param list<Assertion> $rules
     * @param ?Union $asserted_type the type of the variable the assertion is about, null if it is not in scope
     * @param string|TNamedObject|TTemplateParam|null $static_class_type as for applyAssertionsToContext()
     * @return list<Assertion>
     */
    private static function getRulesAtCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\NodeAbstract $expr,
        array $rules,
        ?Union $asserted_type,
        TemplateResult $template_result,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $self_class,
    ): array {
        $codebase = $statements_analyzer->codebase;
        $static_type = is_string($static_class_type) ? new TNamedObject($static_class_type) : $static_class_type;
        // a given type is `static` as is: late static only when it already is
        $is_static_final = $static_class_type instanceof TNamedObject && !$static_class_type->is_static;
        $rules_at_call = [];

        foreach ($rules as $rule) {
            $written_type = $rule->getAtomicType();

            if ($written_type === null) {
                $rules_at_call[] = $rule;
                continue;
            }

            $assertion_type = TypeVariableResolver::resolveAsserted(
                TemplateInferredTypeReplacer::replace(new Union([$written_type]), $template_result, $codebase),
                $codebase,
            );

            if ($assertion_type === null) {
                return [];
            }

            // `static::NAME` is one unknown value of its type where a subclass may override the constant
            $is_unknown_value = TypeExpander::hasLateStaticConstant(
                $codebase,
                $assertion_type,
                $self_class,
                $static_type,
                $is_static_final,
            );

            if ($is_unknown_value && $rule->isNegation()) {
                return [];
            }

            // key-of<A::B>, value-of<A::B> and A::B* stand for the literals they name
            $assertion_type = TypeExpander::expandUnion(
                $codebase,
                $assertion_type,
                $self_class,
                $static_type,
                null,
                true,
                false,
                $is_static_final,
            );

            // what is not of an unknown type is not known either
            if (TypeExpander::isOfUnknownAlias($codebase, [$written_type], $assertion_type)) {
                return [];
            }

            if ($rule instanceof IsType
                && ($is_unknown_value || !$assertion_type->isSingleAtomic())
                && $asserted_type !== null
                && !UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $assertion_type, $asserted_type)
            ) {
                self::reportImpossibleAssertion($statements_analyzer, $expr, $assertion_type, $asserted_type);
            }

            if ($assertion_type->isSingleAtomic()) {
                $atomic_type = $assertion_type->getSingleAtomic();

                if ($written_type instanceof TTemplateParam
                    && $written_type->as->getId() === $atomic_type->getId()
                ) {
                    // a value of the bound of a template may not be of the type the template stands for, and any value
                    // is `mixed`
                    if (!$rule instanceof IsType || $atomic_type::class === TMixed::class) {
                        return [];
                    }

                    // the template may stand for a type within its bound, so being of it isn't redundant
                    $rule = new IsType(
                        $atomic_type,
                        $rule->comparand
                            ?? ExpressionIdentifier::getPositionId($expr) . ':' . $written_type->param_name,
                    );
                }

                if ($is_unknown_value && $rule instanceof IsType) {
                    // one value of the type, so asserting it isn't redundant for a value of the type
                    $rule = new IsIdentical($written_type);
                }

                $rules_at_call[] = self::getRuleOfType($rule, $written_type, $atomic_type, $expr);
            } elseif ($rule instanceof IsType) {
                // being of a union is being of one of its types, as for a union written out
                // in the docblock, whether or not the variable is in scope yet
                foreach ($assertion_type->getAtomicTypes() as $atomic_type) {
                    $rules_at_call[] = new IsType($atomic_type);
                }
            } elseif ($rule instanceof IsIdentical && $asserted_type !== null) {
                $intersection = Type::intersectUnionTypes($assertion_type, $asserted_type, $codebase);

                if ($intersection === null) {
                    self::reportImpossibleAssertion($statements_analyzer, $expr, $assertion_type, $asserted_type);
                    $intersection = Type::getNever();
                } elseif ($intersection->getId(true) === $asserted_type->getId(true)) {
                    return [];
                }

                foreach ($intersection->getAtomicTypes() as $atomic_type) {
                    $rules_at_call[] = $rule->setAtomicType($atomic_type);
                }
            } else {
                // negations and loose assertions with union types are ignored
                return [];
            }
        }

        return $rules_at_call;
    }

    /**
     * @param Identifier|Name $expr
     * @param  Possibilities[] $var_assertions
     * @param  list<PhpParser\Node\Arg> $args
     * @param string|TNamedObject|TTemplateParam|null $static_class_type what `static` is in the types of the
     *                                                                   assertions, any subclass of it for a
     *                                                                   class name
     */
    public static function applyAssertionsToContext(
        PhpParser\NodeAbstract $expr,
        ?string $thisName,
        array $var_assertions,
        array $args,
        TemplateResult $template_result,
        Context $context,
        StatementsAnalyzer $statements_analyzer,
        string|TNamedObject|TTemplateParam|null $static_class_type = null,
        ?string $self_class = null,
    ): void {
        $type_assertions = [];
        $assert_clauses = [];

        foreach ($var_assertions as $var_possibilities) {
            $var_id = $var_possibilities->var_id;
            $assertion_var_id = null;

            if (is_int($var_id)) {
                if (!isset($args[$var_id])) {
                    continue;
                }

                $assertion_var_id = ExpressionIdentifier::getExtendedVarId(
                    $args[$var_id]->value,
                    $context->self,
                    $statements_analyzer,
                );

                if ($assertion_var_id === null && count($var_possibilities->rule) === 1) {
                    $assert_clauses = [...$assert_clauses, ...self::getClausesOfRule(
                        $var_possibilities->rule[0],
                        $args[$var_id]->value,
                        $context->self,
                        $statements_analyzer,
                    )];
                }
            } elseif ($var_id === '$this' || str_starts_with($var_id, '$this->')) {
                // `$this` is the object the method is called on, never the caller's: without one, as for `new`,
                // there's nothing to assert
                $assertion_var_id = $thisName !== null ? $thisName . substr($var_id, 5) : null;
            } elseif (str_contains($var_id, '::$') || $var_id === Context::PHP_SAPI_VAR_ID) {
                // allow assertions to bring external static props into scope; a guard asserting the SAPI narrows it
                // like an inline check, so e.g. the code after it is CLI code
                $assertion_var_id = $var_id;
            } elseif (AssertionFinder::isArrayOffsetAssertionId($var_id)) {
                $assertion_var_id = AssertionFinder::getArrayOffsetVarId(
                    $var_id,
                    $args,
                    $context->self,
                    $statements_analyzer,
                );
            } elseif (isset($context->vars_in_scope[$var_id])) {
                $assertion_var_id = $var_id;
            } elseif (AssertionFinder::splitArgumentOffsetVarId($var_id) !== null) {
                $assertion_var_id = AssertionFinder::getArgumentOffsetVarId(
                    $var_id,
                    $args,
                    $context->self,
                    $statements_analyzer,
                );
            } elseif (str_contains($var_id, '->')) {
                $assertion_var_id = AssertionFinder::getAssertedArgumentPropertyVarId(
                    $expr,
                    $args,
                    $context->self,
                    $statements_analyzer,
                    $var_id,
                );
            }

            if ($assertion_var_id === null) {
                continue;
            }

            $rules = self::getRulesAtCall(
                $statements_analyzer,
                $expr,
                $var_possibilities->rule,
                $context->vars_in_scope[$assertion_var_id] ?? null,
                $template_result,
                $static_class_type,
                $self_class,
            );

            if ($rules !== []) {
                $type_assertions[$assertion_var_id][] = $rules;
            }
        }

        if ($assert_clauses !== []) {
            $truths = Algebra::getTruthsFromFormula(
                Algebra::simplifyCNF([...$context->clauses, ...$assert_clauses]),
            );

            foreach ($truths as $var_id => $var_truths) {
                $type_assertions[$var_id] = [...$type_assertions[$var_id] ?? [], ...$var_truths];
            }
        }

        if ($type_assertions !== []) {
            $template_type_map = [];
            $changed_var_ids = [];

            IssueBuffer::startRecording();

            // while in an and, we allow scope to boil over to support
            // statements of the form if ($x && $x->foo())
            [$op_vars_in_scope, $op_references_in_scope] = Reconciler::reconcileKeyedTypes(
                $type_assertions,
                $type_assertions,
                $context->vars_in_scope,
                $context->references_in_scope,
                $changed_var_ids,
                array_fill_keys(array_keys($type_assertions), true),
                $statements_analyzer,
                $template_type_map,
                $context->inside_loop,
                new CodeLocation($statements_analyzer->getSource(), $expr),
            );

            $recorded_issues = IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();

            $changes_a_type = array_any(
                array_keys($type_assertions),
                static fn(string $var_id): bool => !isset($context->vars_in_scope[$var_id])
                    || !isset($op_vars_in_scope[$var_id])
                    || $op_vars_in_scope[$var_id]->getId(true) !== $context->vars_in_scope[$var_id]->getId(true),
            );

            foreach ($recorded_issues as $recorded_issue) {
                // a call is only redundant if every assertion it makes is
                if ($changes_a_type
                    && ($recorded_issue instanceof RedundantCondition
                        || $recorded_issue instanceof RedundantConditionGivenDocblockType)
                ) {
                    continue;
                }

                IssueBuffer::bubbleUp($recorded_issue);
            }

            foreach ($changed_var_ids as $var_id => $_) {
                if (isset($op_vars_in_scope[$var_id])) {
                    if (isset($context->vars_in_scope[$var_id]) && $context->vars_in_scope[$var_id]->hasMixed()) {
                        $statements_analyzer->removeMixedAssignments($context, $var_id);
                    }

                    // a never keeps telling whether only a docblock rules the value out
                    if (!$op_vars_in_scope[$var_id]->isNever()
                        || !$op_vars_in_scope[$var_id]->kind_from_docblock
                    ) {
                        $op_vars_in_scope[$var_id] = $op_vars_in_scope[$var_id]->setFromDocblock(true);
                    }
                }
            }

            $context->vars_in_scope = $op_vars_in_scope;
            $context->references_in_scope = $op_references_in_scope;
        }
    }

    /**
     * What an assertion says of an argument that isn't a variable, as `assert($a && $b)`
     *
     * @return list<Clause>
     */
    private static function getClausesOfRule(
        Assertion $rule,
        PhpParser\Node\Expr $arg_value,
        ?string $self_class,
        StatementsAnalyzer $statements_analyzer,
    ): array {
        $arg_id = spl_object_id($arg_value);
        $get_formula =
            /** @return list<Clause> */
            static fn(PhpParser\Node\Expr $conditional): array => FormulaGenerator::getFormula(
                $arg_id,
                $arg_id,
                $conditional,
                $self_class,
                $statements_analyzer,
                $statements_analyzer->codebase,
            );

        if ($rule instanceof Truthy) {
            return $get_formula($arg_value);
        }

        if ($rule instanceof Falsy) {
            try {
                return FormulaGenerator::getNegatedFormula(
                    $get_formula($arg_value),
                    $arg_value,
                    $arg_id,
                    $self_class,
                    $statements_analyzer,
                    $statements_analyzer->codebase,
                );
            } catch (ComplicatedExpressionException) {
                return [];
            }
        }

        if ($rule instanceof IsType && $rule->type instanceof TTrue) {
            return $get_formula(new VirtualIdentical($arg_value, new VirtualConstFetch(new VirtualName('true'))));
        }

        return [];
    }

    /**
     * The rule of an assertion for the type its written type stands for
     *
     * @psalm-pure
     */
    private static function getRuleOfType(
        Assertion $rule,
        Atomic $written_type,
        Atomic $type,
        PhpParser\NodeAbstract $expr,
    ): Assertion {
        if ($written_type instanceof TTemplateParam
            && ($rule instanceof IsIdentical
                || $rule instanceof IsNotIdentical
                || $rule instanceof IsLooselyEqual
                || $rule instanceof IsNotLooselyEqual)
        ) {
            // =T and !=T compare with one value of the type T stands for, not with all of them
            return new ($rule::class)(
                $type,
                AssertionFinder::getComparand(
                    $type,
                    ExpressionIdentifier::getPositionId($expr) . ':' . $written_type->param_name,
                ),
            );
        }

        return $rule->setAtomicType($type);
    }

    /**
     * This method looks for problems with a generated TemplateResult.
     *
     * The TemplateResult object contains upper bounds and lower bounds for each template param.
     *
     * Those upper bounds represent a series of constraints like
     *
     * Lower bound:
     * T >: X (the type param T matches X, or is a supertype of X)
     * Upper bound:
     * T <: Y (the type param T matches Y, or is a subtype of Y)
     * Equality (currently represented as an upper bound with a special flag)
     * T = Z  (the template T must match Z)
     *
     * This method attempts to reconcile those constraints.
     *
     * Valid constraints:
     *
     * T <: int|float, T >: int --- implies T is an int
     * T = int --- implies T is an int
     *
     * Invalid constraints:
     *
     * T <: int|string, T >: string|float --- implies T <: int and T >: float, which is impossible
     * T = int, T = string --- implies T is a string _and_ and int, which is impossible
     */
    public static function checkTemplateResult(
        StatementsAnalyzer $statements_analyzer,
        TemplateResult $template_result,
        CodeLocation $code_location,
        ?string $function_id,
        Context $context,
    ): void {
        TemplateLowerBoundInference::infer($statements_analyzer, $template_result, $code_location, $function_id);

        if ($template_result->lower_bounds && $template_result->upper_bounds) {
            foreach ($template_result->upper_bounds as $template_name => $defining_map) {
                foreach ($defining_map as $defining_id => $upper_bound) {
                    if (isset($template_result->lower_bounds[$template_name][$defining_id])) {
                        $lower_bound_type = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                            $template_result->lower_bounds[$template_name][$defining_id],
                            $statements_analyzer->codebase,
                        );

                        $upper_bound_type = $upper_bound->type;

                        $union_comparison_result = new TypeComparisonResult();

                        if (count($template_result->upper_bounds_unintersectable_types) > 1) {
                            [$lower_bound_type, $upper_bound_type]
                                = $template_result->upper_bounds_unintersectable_types;
                        }

                        $is_contained_by = UnionTypeComparator::isContainedBy(
                            $statements_analyzer->codebase,
                            $lower_bound_type,
                            $upper_bound_type,
                            false,
                            false,
                            $union_comparison_result,
                        );

                        $source = $statements_analyzer->getSource();

                        if (!$is_contained_by && $source instanceof FunctionLikeAnalyzer) {
                            // a callable of a trait method takes, and the value given for its template is, what the
                            // `@use` of the class gives the template
                            $storage = $source->getFunctionLikeStorage($statements_analyzer);
                            $bound_upper_bound_type = FunctionLikeAnalyzer::bindTraitTemplatesToUse(
                                $statements_analyzer->codebase,
                                $storage,
                                $context,
                                $upper_bound_type,
                            );
                            $bound_lower_bound_type = FunctionLikeAnalyzer::bindTraitTemplatesToUse(
                                $statements_analyzer->codebase,
                                $storage,
                                $context,
                                $lower_bound_type,
                            );

                            if ($bound_upper_bound_type !== $upper_bound_type
                                || $bound_lower_bound_type !== $lower_bound_type
                            ) {
                                $upper_bound_type = $bound_upper_bound_type;
                                $lower_bound_type = $bound_lower_bound_type;
                                $union_comparison_result = new TypeComparisonResult();
                                $is_contained_by = UnionTypeComparator::isContainedBy(
                                    $statements_analyzer->codebase,
                                    $lower_bound_type,
                                    $upper_bound_type,
                                    false,
                                    false,
                                    $union_comparison_result,
                                );
                            }
                        }

                        if ($is_contained_by
                            && ($union_comparison_result->type_variable_lower_bounds
                                || $union_comparison_result->type_variable_upper_bounds)
                        ) {
                            // the lower bound is a type variable (a class template
                            // minted at a construction site): the containment held
                            // by recording a bound on it, which reconciles against
                            // the construction-site inference once the function-like
                            // has been analyzed — as a requirement of this call
                            foreach ($union_comparison_result->type_variable_upper_bounds as [$_, $variable_bound]) {
                                $variable_bound->from_argument_requirement = true;
                            }

                            $statements_analyzer->type_variable_tracker->addBounds(
                                $union_comparison_result->type_variable_lower_bounds,
                                $union_comparison_result->type_variable_upper_bounds,
                                $code_location,
                                $statements_analyzer->getSuppressedIssues(),
                            );
                        }

                        // elements that may be mixed say nothing about the type the callback takes, as for
                        // array_map(), whose callback is not checked against them either
                        if ($is_contained_by
                            || ($function_id === 'array_reduce' && $lower_bound_type->hasMixed())
                        ) {
                            continue;
                        }

                        $message = 'Type ' . $lower_bound_type->getId() . ' should be a subtype of '
                            . $upper_bound_type->getId();

                        IssueBuffer::maybeAdd(
                            match (true) {
                                $union_comparison_result->type_coerced
                                    && $union_comparison_result->type_coerced_from_mixed
                                    => new MixedArgumentTypeCoercion($message, $code_location, $function_id),
                                $union_comparison_result->type_coerced === true
                                    => new ArgumentTypeCoercion($message, $code_location, $function_id),
                                $union_comparison_result->scalar_type_match_found === true
                                    => new InvalidScalarArgument($message, $code_location, $function_id),
                                // some of the values may be of the type the callback takes
                                UnionTypeComparator::canBeContainedBy(
                                    $statements_analyzer->codebase,
                                    $lower_bound_type,
                                    $upper_bound_type,
                                    true,
                                    true,
                                    coerced_parts_match: true,
                                ) => new PossiblyInvalidArgument($message, $code_location, $function_id),
                                default => new InvalidArgument($message, $code_location, $function_id),
                            },
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    } else {
                        $template_result->lower_bounds[$template_name][$defining_id] = [
                            new TemplateBound(
                                $upper_bound->type,
                            ),
                        ];
                    }
                }
            }
        }

        // Attempt to identify invalid lower bounds
        foreach ($template_result->lower_bounds as $template_name => $lower_bounds_by_class) {
            foreach ($lower_bounds_by_class as $defining_id => $lower_bounds) {
                if (count($lower_bounds) > 1) {
                    $bounds_with_equality = array_filter(
                        $lower_bounds,
                        static fn($lower_bound): bool => (bool)$lower_bound->equality_bound_classlike,
                    );

                    if ($bounds_with_equality === []) {
                        continue;
                    }

                    // type variables of different instantiations that stand for the same type are one type
                    $resolved_types = array_map(
                        static fn(TemplateBound $bound): Union => TypeVariableTracker::resolveTypeVariables(
                            $bound->type,
                            $statements_analyzer->codebase,
                        ),
                        $bounds_with_equality,
                    );

                    $are_compatible = self::areEqualityBoundsCompatible(
                        $statements_analyzer->codebase,
                        $bounds_with_equality,
                        array_map(
                            static fn(Union $type): Union => TypeVariableResolver::resolveCallResults(
                                $type,
                                $statements_analyzer->codebase,
                            ),
                            $resolved_types,
                        ),
                    );

                    $equality_types = array_unique(
                        array_map(
                            static fn(Union $type): string => TypeVariableResolver::resolveForMessage(
                                $type,
                                $statements_analyzer->codebase,
                            )->getId(),
                            $resolved_types,
                        ),
                    );

                    if (!$are_compatible) {
                        $template_result->conflicting_templates[$template_name][$defining_id] = true;

                        IssueBuffer::maybeAdd(
                            new InvalidArgument(
                                'Incompatible types found for ' . $template_name . ' (must have only one of ' .
                                implode(', ', $equality_types) . ')',
                                $code_location,
                                $function_id,
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    } else {
                        foreach ($lower_bounds as $lower_bound) {
                            if ($lower_bound->equality_bound_classlike !== null
                                || $lower_bound->from_replaceable_value
                            ) {
                                continue;
                            }

                            foreach ($bounds_with_equality as $bound_with_equality) {
                                $comparison_result = new TypeComparisonResult();

                                if (!UnionTypeComparator::isContainedBy(
                                    $statements_analyzer->codebase,
                                    $lower_bound->type,
                                    $bound_with_equality->type,
                                    union_comparison_result: $comparison_result,
                                )) {
                                    $template_result->conflicting_templates[$template_name][$defining_id] = true;

                                    IssueBuffer::maybeAdd(
                                        new InvalidArgument(
                                            'Incompatible types found for ' . $template_name . ' (' .
                                            $lower_bound->type->getId() . ' is not in ' .
                                            implode(', ', $equality_types) . ')',
                                            $code_location,
                                            $function_id,
                                        ),
                                        $statements_analyzer->getSuppressedIssues(),
                                    );

                                    continue 2;
                                }

                                // the function may add the value to each `Coll<`_0>` a call returned
                                if (self::isVariableOfCallResult($bound_with_equality->type)) {
                                    $statements_analyzer->type_variable_tracker->addBounds(
                                        $comparison_result->type_variable_lower_bounds,
                                        [],
                                        $code_location,
                                        $statements_analyzer->getSuppressedIssues(),
                                    );
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * Whether the invariant type arguments bound to a template can be the same type. Those of declared types have to be
     * the same one, but the variable of the result of a call can be widened.
     *
     * @param non-empty-array<int, TemplateBound> $bounds
     * @param non-empty-array<int, Union> $types what the bounds stand for, by the key of the bound
     */
    private static function areEqualityBoundsCompatible(Codebase $codebase, array $bounds, array $types): bool
    {
        while ($bounds) {
            $key = array_key_first($bounds);
            $bound = $bounds[$key];
            $is_open = self::isVariableOfCallResult($bound->type);
            unset($bounds[$key]);

            foreach ($bounds as $other_key => $other_bound) {
                if ($types[$key]->getId() === $types[$other_key]->getId()) {
                    continue;
                }

                $is_other_open = self::isVariableOfCallResult($other_bound->type);

                // the combiner merges the generic objects of one key: `Coll<int>|Coll<5>` is a `Coll<int>`
                if (($is_open || $is_other_open)
                    && (($is_open && $is_other_open) || $bound->arg_offset === $other_bound->arg_offset)
                    && TGenericObject::getTypeParamKey($types[$key])
                        === TGenericObject::getTypeParamKey($types[$other_key])
                ) {
                    continue;
                }

                if ($is_open !== $is_other_open
                    && UnionTypeComparator::isContainedBy(
                        $codebase,
                        $types[$is_open ? $key : $other_key],
                        $types[$is_open ? $other_key : $key],
                    )
                ) {
                    continue;
                }

                return false;
            }
        }

        return true;
    }

    /**
     * @psalm-mutation-free
     */
    private static function isVariableOfCallResult(Union $type): bool
    {
        if (!$type->isSingleAtomic()) {
            return false;
        }

        $variable = $type->getSingleAtomic();

        return $variable instanceof TTypeVariable && $variable->bounds?->from_call === true;
    }

    /**
     * The methods a call names with an expression (`$object->$name()`, `A::$name()`) whose value is one of known
     * strings, as the names a call of each of them would have; null when the name isn't such an expression. An empty
     * string, which no identifier can hold, stays the expression.
     *
     * @return non-empty-list<Identifier|PhpParser\Node\Expr>|null
     */
    public static function getLiteralMethodNames(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
    ): ?array {
        if (!$stmt->name instanceof PhpParser\Node\Expr) {
            return null;
        }

        $name_type = $statements_analyzer->node_data->getType($stmt->name);

        if (!$name_type) {
            return null;
        }

        $names = [];

        foreach ($name_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TLiteralString) {
                return null;
            }

            $names[] = $atomic->value === ''
                ? $stmt->name
                : new VirtualIdentifier($atomic->value, $stmt->name->getAttributes());
        }

        return $names;
    }

    /**
     * The value naming the method of a call (`$object->$name()`, `A::$name()`) chooses the code it runs, like the name
     * of `$name()` or the method of `[$object, $name]()`.
     */
    public static function addMethodNameSink(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        PhpParser\Node\Expr $name,
        Context $context,
    ): void {
        $name_type = $statements_analyzer->node_data->getType($name);

        if (!$statements_analyzer->taint_flow_graph
            || $name_type === null
            || $name_type->parent_nodes === []
            || !self::canBeMethodName($name_type)
        ) {
            return;
        }

        $statements_analyzer->addValueSink(
            $stmt,
            $context,
            $name_type,
            DataFlowNode::getForCallableArg(
                'dynamic-method-call',
                'variable-method-call',
                0,
                new CodeLocation($statements_analyzer, $name),
                TaintKind::INPUT_CALLABLE,
            ),
            'call',
        );
    }

    /**
     * PHP throws before the call for a method name that is not a string, objects with `__toString()` included.
     *
     * @psalm-pure
     */
    private static function canBeMethodName(Union $name_type): bool
    {
        foreach ($name_type->getAtomicTypes() as $atomic) {
            if (!$atomic instanceof TArray
                && !$atomic instanceof TKeyedArray
                && !$atomic instanceof TNamedObject
                && !$atomic instanceof TObject
                && !$atomic instanceof TNull
                && !$atomic instanceof TBool
                && !$atomic instanceof TInt
                && !$atomic instanceof TFloat
            ) {
                return true;
            }
        }

        return false;
    }
}
