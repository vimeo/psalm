<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use DateInterval;
use DateTimeImmutable;
use Exception;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallProhibitionAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodVisibilityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\GlobalStateAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ObjectHandOffAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnusedAssignmentRemover;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CliOutput;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\Codebase\ConditionalTaintSinks;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateLowerBoundInference;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableBounds;
use Psalm\Internal\TypeVisitor\ContainsStaticVisitor;
use Psalm\Issue\AbstractInstantiation;
use Psalm\Issue\ImpureMethodCall;
use Psalm\Issue\InterfaceInstantiation;
use Psalm\Issue\InternalClass;
use Psalm\Issue\InternalMethod;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\InvalidStringClass;
use Psalm\Issue\MixedMethodCall;
use Psalm\Issue\ParseError;
use Psalm\Issue\PossiblyInvalidArgument;
use Psalm\Issue\TooManyArguments;
use Psalm\Issue\UndefinedClass;
use Psalm\Issue\UnsafeGenericInstantiation;
use Psalm\Issue\UnsafeInstantiation;
use Psalm\Issue\UnusedMethodCall;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TAnonymousClassInstance;
use Psalm\Type\Atomic\TArrayKey;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TEmptyScalar;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TObjectWithProperties;
use Psalm\Type\Atomic\TScalar;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Atomic\TUnknownClassString;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_find_key;
use function array_key_first;
use function array_keys;
use function array_merge;
use function array_pop;
use function array_push;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function ltrim;
use function max;
use function reset;
use function strtolower;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class NewAnalyzer extends CallAnalyzer
{
    /**
     * The template, and each parent template the class gives it to (`@extends Parent<T, T>`), by the class that
     * declares it: `[class, template]`
     *
     * @param array<string, array<string, Union>>|null $template_extended_params
     * @return non-empty-list<array{string, string}>
     * @psalm-pure
     */
    public static function getTemplatesGivenTo(
        string $fq_class_name,
        string $template_name,
        ?array $template_extended_params,
    ): array {
        $templates = [[$fq_class_name, $template_name]];

        foreach ($template_extended_params ?? [] as $extended_class_name => $type_map) {
            foreach ($type_map as $extended_template_name => $extended_type) {
                foreach ($extended_type->getAtomicTypes() as $atomic_type) {
                    if ($atomic_type instanceof TTemplateParam
                        && $atomic_type->param_name === $template_name
                        && $atomic_type->defining_class === $fq_class_name
                    ) {
                        $templates = [...$templates, ...self::getTemplatesGivenTo(
                            $extended_class_name,
                            $extended_template_name,
                            $template_extended_params,
                        )];

                        break;
                    }
                }
            }
        }

        return $templates;
    }

    /**
     * The bounds the constructor arguments put on the given templates: a template of the class and each parent
     * template the class gives it to (`@extends Parent<T, T>`), which an inherited constructor binds.
     *
     * @template TBound
     * @param list<array{string, string}> $templates `[class, template]`, see getTemplatesGivenTo()
     * @param array<string, array<string, TBound>> $bounds
     * @return list<TBound>
     * @psalm-pure
     */
    private static function getTemplateBounds(array $templates, array $bounds): array
    {
        $found_bounds = [];

        foreach ($templates as [$class, $name]) {
            if (isset($bounds[$name][$class])) {
                $found_bounds[] = $bounds[$name][$class];
            }
        }

        return $found_bounds;
    }

    /**
     * The lower bounds of the given templates. When the class gives a template to several parent templates, the bounds
     * of an argument that says nothing about its own are left out: `new Twin(1, [])` is a `Twin<1>` for
     * `@extends Pair<T, T>`, whatever `list<B>` takes.
     *
     * @param list<array{string, string}> $templates `[class, template]`, see getTemplatesGivenTo()
     * @param array<string, array<string, non-empty-list<TemplateBound>>> $lower_bounds
     * @return list<TemplateBound>
     * @psalm-mutation-free
     */
    private static function getArgumentBounds(
        array $templates,
        array $lower_bounds,
        ?MethodStorage $constructor_storage,
    ): array {
        $bounds_by_template = self::getTemplateBounds($templates, $lower_bounds);
        $informative_bounds = [];

        if (count($bounds_by_template) > 1) {
            foreach ($templates as [$class, $name]) {
                // a `B|null` takes `null` whatever `B` is
                $null_says_nothing = array_all(
                    $constructor_storage->params ?? [],
                    static fn(FunctionLikeParameter $param): bool => $param->type === null
                        || $param->type->isNullable()
                        || !$param->type->hasType($name . ':' . $class),
                );

                foreach ($lower_bounds[$name][$class] ?? [] as $bound) {
                    if (!$bound->from_constraint_fallback
                        && !($null_says_nothing && $bound->appearance_depth === 1 && $bound->type->isNull())
                    ) {
                        $informative_bounds[] = $bound;
                    }
                }
            }
        }

        return $informative_bounds ?: array_merge(...$bounds_by_template);
    }

    /**
     * A template the class gives to a parent inside another type (`@extends Parent<list<T>>`) is bound by the
     * arguments of a constructor the class doesn't declare as it is by those of one it declares: through the
     * parameter types with the parent templates replaced by what the class gives them.
     */
    private static function addBoundsOfTemplatesGivenInsideExtendedTypes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        ClassLikeStorage $storage,
        MethodStorage $method_storage,
        TemplateResult $template_result,
        string $fq_class_name,
    ): void {
        if ($storage->template_types === null) {
            return;
        }

        $extended_result = new TemplateResult([], []);

        foreach ($storage->template_extended_params ?? [] as $extended_class_name => $type_map) {
            foreach ($type_map as $extended_template_name => $extended_type) {
                if ($extended_type->getTemplateTypes() !== []
                    && !($extended_type->isSingleAtomic()
                        && $extended_type->getSingleAtomic() instanceof TTemplateParam)
                ) {
                    $extended_result->lower_bounds[$extended_template_name][$extended_class_name]
                        = [new TemplateBound($extended_type)];
                }
            }
        }

        if ($extended_result->lower_bounds === []) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $read_result = new TemplateResult($storage->template_types, []);

        foreach ($stmt->getArgs() as $argument_offset => $arg) {
            $arg_type = $statements_analyzer->node_data->getType($arg->value);

            if (!$arg_type) {
                continue;
            }

            foreach (ArgumentsAnalyzer::getTypesPassedToParams(
                $statements_analyzer,
                $stmt->getArgs(),
                $method_storage->params,
                $argument_offset,
                $arg_type,
            ) as [$declared_type, $passed_type, $by_ref]) {
                $param_type = TemplateInferredTypeReplacer::replace($declared_type, $extended_result, $codebase);

                if ($param_type->getId() === $declared_type->getId()) {
                    continue;
                }

                // a template in a param of a callable is only read without replacing it
                foreach ([true, false] as $replace) {
                    TemplateStandinTypeReplacer::fillTemplateResult(
                        $param_type,
                        $read_result,
                        $codebase,
                        $statements_analyzer,
                        $passed_type,
                        $argument_offset,
                        replace: $replace,
                        by_ref: $by_ref,
                    );
                }
            }
        }

        foreach (array_keys($storage->template_types) as $template_name) {
            if (isset($template_result->lower_bounds[$template_name][$fq_class_name])
                || isset($template_result->upper_bounds[$template_name][$fq_class_name])
            ) {
                continue;
            }

            $lower_bounds = $read_result->lower_bounds[$template_name][$fq_class_name] ?? null;
            $upper_bound = $read_result->upper_bounds[$template_name][$fq_class_name] ?? null;

            if ($upper_bound !== null) {
                $template_result->upper_bounds[$template_name][$fq_class_name] = $upper_bound;
            }

            // the parameter of a callable that takes the template gives the type the template is, as an argument does
            $lower_bounds ??= $upper_bound !== null ? [new TemplateBound($upper_bound->type)] : null;

            if ($lower_bounds === null) {
                continue;
            }

            // the template is also given to a parent template bare (`@extends Parent<list<T>, T>`): what the
            // arguments bound that to is a bound of it too
            foreach (self::getTemplateBounds(
                self::getTemplatesGivenTo($fq_class_name, $template_name, $storage->template_extended_params),
                $template_result->lower_bounds,
            ) as $parent_bounds) {
                $lower_bounds = [...$lower_bounds, ...$parent_bounds];
            }

            $template_result->lower_bounds[$template_name][$fq_class_name] = $lower_bounds;
        }
    }

    /**
     * The node attribute holding the capabilities a `new` or static call required from its caller,
     * used to decide whether the callee may have changed refined properties or statics.
     */
    public const CALLEE_CAPABILITIES_ATTRIBUTE = 'callee_capabilities';

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
        ?TemplateResult $template_result = null,
    ): bool {
        $may_have_effect = true;

        $result = self::analyzeNew($statements_analyzer, $stmt, $context, $template_result, $may_have_effect);

        UnusedAssignmentRemover::markCall($statements_analyzer, $context, $stmt, $may_have_effect);

        return $result;
    }

    /**
     * @param bool $may_have_effect set to false once the constructor is known to change nothing but the new object
     */
    private static function analyzeNew(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
        ?TemplateResult $template_result,
        bool &$may_have_effect,
    ): bool {
        $fq_class_name = null;

        $codebase = $statements_analyzer->codebase;
        $config = $codebase->config;

        // collected by analyzeConstructorPurity(); a constructor nothing describes may do anything
        $stmt->setAttribute(self::CALLEE_CAPABILITIES_ATTRIBUTE, null);

        $can_extend = false;

        $from_static = false;

        if ($stmt->isFirstClassCallable()) {
            IssueBuffer::maybeAdd(new ParseError(
                'First-class callables cannot be used in new',
                new CodeLocation($statements_analyzer, $stmt),
            ));
            return false;
        }

        if ($stmt->class instanceof PhpParser\Node\Name) {
            if (!in_array(strtolower($stmt->class->toString()), ['self', 'static', 'parent'], true)) {
                $fq_class_name = $codebase->classlikes->getUnAliasedName(
                    ClassLikeAnalyzer::getFQCLNFromNameReference($statements_analyzer, $stmt->class, $context),
                );
            } elseif ($context->self !== null) {
                $class_storage = $codebase->classlike_storage_provider->get($context->self);

                switch ($stmt->class->getFirst()) {
                    case 'self':
                        $fq_class_name = $class_storage->name;
                        break;

                    case 'parent':
                        // the context of a closure has no parent
                        $fq_class_name = $class_storage->parent_class !== null
                            ? $codebase->classlikes->getUnAliasedName($class_storage->parent_class)
                            : null;
                        break;

                    case 'static':
                        // @todo maybe we can do better here
                        $fq_class_name = $class_storage->name;

                        if (!$class_storage->final) {
                            $can_extend = true;
                            $from_static = true;
                        }

                        break;
                }
            }

            if ($codebase->store_node_types
                && $fq_class_name
                && !$context->collect_initializations
            ) {
                $codebase->analyzer->addNodeReference(
                    $statements_analyzer->getFilePath(),
                    $stmt->class,
                    $codebase->classlikes->classExists($fq_class_name, null, $context)
                        ? $fq_class_name
                        : '*'
                            . ($stmt->class instanceof PhpParser\Node\Name\FullyQualified
                                ? '\\'
                                : $statements_analyzer->getNamespace() . '-')
                            . $stmt->class->toString(),
                );
            }
        } elseif ($stmt->class instanceof PhpParser\Node\Stmt\Class_) {
            $statements_analyzer->analyze([$stmt->class], $context);
            $fq_class_name = ClassAnalyzer::getAnonymousClassName(
                $stmt->class,
                $statements_analyzer->getAliases(),
                $statements_analyzer->getFilePath(),
            );
        } else {
            $fq_class_name = self::analyzeConstructorExpression(
                $statements_analyzer,
                $context,
                $stmt,
                $stmt->class,
                $can_extend,
            );
        }

        if ($fq_class_name !== null) {
            if ($codebase->alter_code
                && $stmt->class instanceof PhpParser\Node\Name
                && !in_array($stmt->class->toString(), ['parent', 'static'], true)
            ) {
                $codebase->classlikes->handleClassLikeReferenceInMigration(
                    $codebase,
                    $statements_analyzer,
                    $stmt->class,
                    $fq_class_name,
                    $context,
                );
            }

            if ($stmt->class instanceof PhpParser\Node\Name) {
                ConstFetchAnalyzer::checkClassDeclaredLater(
                    $statements_analyzer,
                    $context,
                    $stmt,
                    $fq_class_name,
                    null,
                );
            }

            if ($context->check_classes) {
                if ($context->isPhantomClass($fq_class_name)) {
                    ArgumentsAnalyzer::analyze(
                        $statements_analyzer,
                        $stmt->getArgs(),
                        null,
                        null,
                        $context,
                    );

                    return true;
                }

                if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                    $statements_analyzer,
                    $fq_class_name,
                    new CodeLocation($statements_analyzer, $stmt->class),
                    $context,
                    $statements_analyzer->getSuppressedIssues(),
                    new ClassLikeNameOptions(context: $context, required_at_runtime: true),
                ) === false) {
                    ArgumentsAnalyzer::analyze(
                        $statements_analyzer,
                        $stmt->getArgs(),
                        null,
                        null,
                        $context,
                    );

                    return false;
                }

                if ($codebase->interfaceExists($fq_class_name, null, $context)) {
                    IssueBuffer::maybeAdd(
                        new InterfaceInstantiation(
                            'Interface ' . $fq_class_name . ' cannot be instantiated',
                            new CodeLocation($statements_analyzer, $stmt->class),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                    return true;
                }
            }

            if ($stmt->class instanceof PhpParser\Node\Stmt\Class_) {
                $extends = $stmt->class->extends
                    ? ClassLikeAnalyzer::getFQCLNFromNameObject(
                        $stmt->class->extends,
                        $statements_analyzer->getAliases(),
                    )
                    : null;
                $result_atomic_type = new TAnonymousClassInstance($fq_class_name, false, $extends);
            } else {
                //if the class is a Name, it can't represent a child
                $definite_class = $stmt->class instanceof PhpParser\Node\Name;
                $class_type = $definite_class ? null : $statements_analyzer->node_data->getType($stmt->class);
                $class_string = $class_type?->isSingleAtomic() ? $class_type->getSingleAtomic() : null;
                $result_atomic_type = $class_string instanceof TTemplateParamClass
                    ? $class_string->getTemplateParam()
                    : new TNamedObject($fq_class_name, $from_static, $definite_class);
            }

            $statements_analyzer->node_data->setType(
                $stmt,
                new Union([$result_atomic_type]),
            );

            if ($codebase->classlikes->classExists($fq_class_name, null, $context)) {
                self::analyzeNamedConstructor(
                    $statements_analyzer,
                    $codebase,
                    $stmt,
                    $context,
                    $fq_class_name,
                    $from_static,
                    $can_extend,
                    $template_result,
                    $may_have_effect,
                );

                self::checkUnusedThrowable($statements_analyzer, $codebase, $stmt, $context, $fq_class_name);
            } else {
                ArgumentsAnalyzer::analyze(
                    $statements_analyzer,
                    $stmt->getArgs(),
                    null,
                    null,
                    $context,
                );

                if ($codebase->classlikes->enumExists($fq_class_name, null, $context)) {
                    IssueBuffer::maybeAdd(
                        new UndefinedClass(
                            'Enums cannot be instantiated',
                            new CodeLocation($statements_analyzer, $stmt),
                            $fq_class_name,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }
        }

        if (!$config->remember_property_assignments_after_call && !$context->collect_initializations) {
            // a constructor that cannot write properties or globals leaves every refinement in place
            $context->removeMutableObjectVars(
                false,
                self::getCalleeCapabilities($stmt) ?? Capabilities::ALL,
            );
        }

        return true;
    }

    /**
     * An exception that is created but never thrown, returned or otherwise used is a mistake
     * (a missing `throw`), whatever its constructor does: it is reported like the unused return
     * value of a pure call.
     */
    private static function checkUnusedThrowable(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
        string $fq_class_name,
    ): void {
        if (!$codebase->reportsUselessCode()
            || $context->collect_initializations
            || $context->insideUse()
            || $context->inside_unset
            || !$codebase->classImplements($fq_class_name, 'Throwable')
        ) {
            return;
        }

        $method_id = new MethodIdentifier($fq_class_name, '__construct');

        $class_description = $stmt->class instanceof PhpParser\Node\Stmt\Class_
            ? 'anonymous ' . ($stmt->class->extends ? $stmt->class->extends->toString() : 'class')
            : $fq_class_name;

        IssueBuffer::maybeAdd(
            new UnusedMethodCall(
                'The ' . $class_description . ' instance created here is never thrown or used',
                new CodeLocation($statements_analyzer, $stmt),
                (string) $method_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The constructors the implemented interfaces declare: PHP checks the one of every child class against them
     *
     * @return list<MethodStorage>
     * @psalm-capabilities read-props
     */
    private static function getInterfaceConstructors(Codebase $codebase, ClassLikeStorage $storage): array
    {
        $constructors = [];

        foreach ($storage->class_implements as $interface_lc => $_) {
            if ($codebase->classlike_storage_provider->has($interface_lc)) {
                $interface_storage = $codebase->classlike_storage_provider->get($interface_lc);

                if (isset($interface_storage->methods['__construct'])) {
                    $constructors[] = $interface_storage->methods['__construct'];
                }
            }
        }

        return $constructors;
    }

    /**
     * Whether the child classes accept the arguments: the constructor is a marked one, or the arguments fit the
     * constructor of an implemented interface. A child may rename the parameters, so named arguments don't fit.
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function childConstructorsAcceptArgs(
        StatementsAnalyzer $statements_analyzer,
        ClassLikeStorage $storage,
        array $args,
    ): bool {
        $codebase = $statements_analyzer->codebase;

        // a final class has no children
        if ($storage->preserve_constructor_signature || $storage->final) {
            return true;
        }

        foreach (self::getInterfaceConstructors($codebase, $storage) as $constructor) {
            $params = $constructor->params;

            // a child constructor may require every parameter of the interface one
            if (count($args) < ($constructor->required_param_count ?? count($params))) {
                continue;
            }

            foreach ($args as $offset => $arg) {
                $param = ArgumentsAnalyzer::getParamOfArg($params, $arg, $offset);
                $arg_type = $statements_analyzer->node_data->getType($arg->value);

                if ($arg->name
                    || $arg->unpack
                    || !$param
                    || !$arg_type
                    || ($param->type && !UnionTypeComparator::isContainedBy($codebase, $arg_type, $param->type))
                ) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }

    private static function checkNewStatic(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\New_ $stmt,
        ClassLikeStorage $storage,
        string $fq_class_name,
        bool $args_analyzed,
    ): void {
        // whether the arguments fit an interface's constructor is only known once they are analysed
        if ($args_analyzed !== (!$storage->preserve_constructor_signature
            && self::getInterfaceConstructors($codebase, $storage) !== [])
        ) {
            return;
        }

        if (!self::childConstructorsAcceptArgs($statements_analyzer, $storage, $stmt->getArgs())) {
            IssueBuffer::maybeAdd(
                new UnsafeInstantiation(
                    'Cannot safely instantiate class ' . $fq_class_name . ' with "new static" as'
                    . ' its constructor might change in child classes',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        } elseif (self::hasTemplatesInferredByConstructor($codebase, $storage)
            && !$storage->enforce_template_inheritance
        ) {
            $source = $statements_analyzer->getSource();

            if ($source instanceof FunctionLikeAnalyzer) {
                $function_storage = $source->getFunctionLikeStorage($statements_analyzer);

                if ($function_storage->return_type
                    && (new ContainsStaticVisitor())->isIn($function_storage->return_type)
                ) {
                    IssueBuffer::maybeAdd(
                        new UnsafeGenericInstantiation(
                            'Cannot safely instantiate generic class ' . $fq_class_name
                                . ' with "new static" as'
                                . ' its generic parameters may be constrained in child classes.',
                            new CodeLocation($statements_analyzer, $stmt),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            }
        }
    }

    /**
     * The `@psalm-overload` of the constructor that the arguments select, null when it has none or the arguments
     * are only accepted by the constructor's own signature
     */
    private static function getConstructorOverload(
        StatementsAnalyzer $statements_analyzer,
        MethodIdentifier $method_id,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
    ): ?MethodStorage {
        $codebase = $statements_analyzer->codebase;
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
        $declaring_storage = $declaring_method_id ? $codebase->methods->getStorage($declaring_method_id) : null;
        $overloads = $declaring_storage ? $declaring_storage->overloads : [];

        return $overloads !== []
            ? OverloadSelector::selectOrReal(
                $statements_analyzer,
                $codebase,
                $stmt->getArgs(),
                $context,
                $overloads,
                $declaring_storage,
            )
            : null;
    }

    /**
     * Reports the instantiation of a class deprecated, internal to other code, or only running from the command line
     */
    private static function checkInstantiationProhibitions(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\New_ $stmt,
        ClassLikeStorage $storage,
        string $fq_class_name,
    ): void {
        ClassLikeAnalyzer::checkClassReferenceProhibitions(
            $statements_analyzer,
            $context,
            $storage,
            $fq_class_name,
            $stmt->class,
            new CodeLocation($statements_analyzer, $stmt),
        );

        CliOutput::checkInstantiation($statements_analyzer, $context, $storage, $stmt);

        $constructor_id = new MethodIdentifier($fq_class_name, '__construct');

        if ($statements_analyzer->codebase->methodExists($constructor_id)) {
            MethodCallProhibitionAnalyzer::checkDeprecated(
                $statements_analyzer,
                $constructor_id,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
            );
            MethodCallProhibitionAnalyzer::checkForbidden(
                $statements_analyzer,
                $constructor_id,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * What the constructor leaves in the context: the globals and the properties of its arguments it writes, the
     * constant a reflection of one reads, then what it asserts
     */
    private static function applyConstructorEffects(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
        MethodIdentifier $method_id,
        TemplateResult $template_result,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;
        $method_storage = $codebase->methods->getStorage($declaring_method_id);

        GlobalAnalyzer::readGlobalsWrittenBy($statements_analyzer, $context, $method_storage, $stmt->getArgs());

        CallAnalyzer::forgetArgumentPropertiesWrittenByCallee(
            $statements_analyzer,
            $context,
            $method_storage,
            $stmt->getArgs(),
        );

        self::addReflectedConstant($statements_analyzer, $context, $stmt->getArgs(), $declaring_method_id);

        if (!$method_storage->assertions || !$stmt->class instanceof PhpParser\Node\Name) {
            return;
        }

        $args = $stmt->getArgs();

        // `new static` keeps the caller's, any other `new` instantiates the class it names
        $is_new_static = strtolower($stmt->class->toString()) === 'static';

        // `self` in a constructor of a trait is the class using the trait, where it appears
        $self_class = ($codebase->methods->getAppearingMethodId($method_id) ?? $declaring_method_id)->fq_class_name;

        self::applyAssertionsToContext(
            $stmt->class,
            null,
            self::resolveStaticPropertyAssertionClasses(
                self::getAssertionsOnArgs(
                    self::markUnknownClasses($method_storage->assertions, $template_result, $stmt, $method_storage),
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
                $is_new_static ? 'static' : $method_id->fq_class_name,
            ),
            $args,
            $template_result,
            $context,
            $statements_analyzer,
            new TNamedObject(
                $method_id->fq_class_name,
                $is_new_static && !$codebase->classlike_storage_provider->get($method_id->fq_class_name)->final,
            ),
            $self_class,
        );
    }

    /**
     * Marks as used the constructors that `new static()` or `new $class()` may run for the children of the class,
     * see ClassLikes::rebuildStructuralEdges()
     */
    private static function addReferenceToChildConstructors(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\New_ $stmt,
        string $fq_class_name,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $codebase->code_use_graph->addReference(
            CodeUseGraph::childConstructorNode($codebase->classlikes->getUnAliasedNameLc($fq_class_name)),
            $context,
            $codebase->collect_locations ? new CodeLocation($statements_analyzer, $stmt) : null,
            CodeUseGraph::EDGE_USE,
            $statements_analyzer->getFilePath(),
        );
    }

    private static function analyzeNamedConstructor(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
        string $fq_class_name,
        bool $from_static,
        bool $can_extend,
        ?TemplateResult $template_result,
        bool &$may_have_effect,
    ): void {
        $storage = $codebase->classlike_storage_provider->get($fq_class_name);

        if ($from_static) {
            self::checkNewStatic($statements_analyzer, $codebase, $stmt, $storage, $fq_class_name, false);
            self::addReferenceToChildConstructors($statements_analyzer, $context, $stmt, $fq_class_name);
        }

        // if we're not calling this constructor via new static()
        if ($storage->abstract && !$can_extend) {
            if (IssueBuffer::acceptsOrRecords(
                new AbstractInstantiation(
                    'Unable to instantiate an abstract class ' . $fq_class_name,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            )) {
                return;
            }
        }

        self::checkInstantiationProhibitions($statements_analyzer, $context, $stmt, $storage, $fq_class_name);

        $method_id = new MethodIdentifier($fq_class_name, '__construct');

        // whether the constructor, if any, can't keep a reference to the new object (see analyzeConstructorPurity())
        $keeps_no_reference = true;
        $method_storage = null;

        if ($codebase->methodExists(
            $method_id,
            $context->calling_method_id,
            $codebase->collect_locations ? new CodeLocation($statements_analyzer, $stmt) : null,
            $statements_analyzer,
            $statements_analyzer->getFilePath(),
        )) {
            // a constructor added to a pre-existing class (GMP::__construct() in PHP 8.2) carries its own `@since`;
            // one inheriting the `@since` of its class is already reported with the class
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);
            if ($declaring_method_id
                && $codebase->methods->getStorage($declaring_method_id)->since_php_version_id !== null
            ) {
                MethodAnalyzer::checkMethodAvailability(
                    $codebase,
                    $declaring_method_id,
                    new CodeLocation($statements_analyzer, $stmt),
                    $statements_analyzer->getSuppressedIssues(),
                    false,
                    $context,
                );
            }

            if ($codebase->store_node_types
                && !$context->collect_initializations
            ) {
                ArgumentMapPopulator::recordArgumentPositions(
                    $statements_analyzer,
                    $stmt,
                    $codebase,
                    (string)$method_id,
                );
            }

            $template_result ??= new TemplateResult([], []);
            $template_result->constructed_class = $storage->name;

            if (!self::isStaticOfTraitUser($statements_analyzer, $context, $fq_class_name)) {
                $template_result->static_class_type = $fq_class_name;
                $template_result->static_class_is_final = $storage->final;
            }

            $args_analyzed = self::checkMethodArgs(
                $method_id,
                $stmt->getArgs(),
                $template_result,
                $context,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer,
                false,
                self::getConstructorOverload($statements_analyzer, $method_id, $stmt, $context),
            ) !== false;

            if ($from_static) {
                self::checkNewStatic($statements_analyzer, $codebase, $stmt, $storage, $fq_class_name, true);
            }

            if (!$args_analyzed) {
                return;
            }

            if (MethodVisibilityAnalyzer::analyze(
                $method_id,
                $context,
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
            ) === false) {
                return;
            }

            $keeps_no_reference = false;

            if ($declaring_method_id) {
                $method_storage = $codebase->methods->getStorage($declaring_method_id);

                if (!$can_extend) {
                    self::checkLiteralDateArgument(
                        $statements_analyzer,
                        $codebase,
                        $stmt->getArgs(),
                        $declaring_method_id,
                    );
                }

                $caller_identifier = $statements_analyzer->getFullyQualifiedFunctionMethodOrNamespaceName() ?? '';
                if (strtolower($declaring_method_id->fq_class_name) !== strtolower($context->self ?? '')
                    && !NamespaceAnalyzer::isWithinAny($caller_identifier, $method_storage->internal)
                ) {
                    IssueBuffer::maybeAdd(
                        new InternalMethod(
                            'Constructor ' . $codebase->methods->getCasedMethodId($declaring_method_id)
                                . ' is internal to ' . InternalClass::listToPhrase($method_storage->internal)
                                . ' but called from ' . ($caller_identifier ?: 'root namespace'),
                            new CodeLocation($statements_analyzer, $stmt),
                            (string) $method_id,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $keeps_no_reference = self::analyzeConstructorPurity(
                    $statements_analyzer,
                    $codebase,
                    $context,
                    $stmt,
                    $declaring_method_id,
                    $method_storage,
                    $template_result,
                    $fq_class_name,
                    $can_extend,
                );

                self::applyConstructorEffects(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $method_id,
                    $template_result,
                );
            }

            if ($storage->template_types !== null && $storage->template_types !== []) {
                self::setGenericType(
                    $statements_analyzer,
                    $stmt,
                    $context,
                    $storage,
                    $fq_class_name,
                    $from_static,
                    $method_storage,
                    $declaring_method_id,
                    $method_id,
                    $template_result,
                );
            }
        } else {
            self::analyzeConstructorlessNew(
                $statements_analyzer,
                $stmt,
                $context,
                $storage,
                $fq_class_name,
                $from_static,
                $method_id,
            );
        }

        $is_external_mutation_free = $storage->isExternalMutationFree();

        if ($is_external_mutation_free
            && $codebase->alter_code
            && ($method_storage === null || !UnusedAssignmentRemover::isCalledForAnEffect(
                $codebase,
                $method_storage,
                $storage,
                $stmt->getArgs(),
            ))
        ) {
            $may_have_effect = false;
        }

        // Nothing else holds the new object when its class contract says so, or when the constructor run can't
        // keep a reference to it. That of a child class may run instead when the class may be extended
        // (`new static`, `new $class_string`).
        if ($is_external_mutation_free || ($keeps_no_reference && !$can_extend)) {
            $stmt_type = $statements_analyzer->node_data->getType($stmt);

            if ($stmt_type) {
                $stmt_type = $stmt_type->setProperties([
                    'reference_free' => true,
                ]);
                $statements_analyzer->node_data->setType($stmt, $stmt_type);
            }
        }

        self::taintNewObject($statements_analyzer, $stmt, $method_id, $fq_class_name, $storage, $context);
    }

    /**
     * The constant or enum case a reflection of one reads, or any of the class when its name is not known
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function addReflectedConstant(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $args,
        MethodIdentifier $declaring_method_id,
    ): void {
        if (!in_array(
            strtolower($declaring_method_id->fq_class_name),
            ['reflectionclassconstant', 'reflectionenumunitcase', 'reflectionenumbackedcase'],
            true,
        )) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $class_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'class')?->value;
        $name_arg = ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'constant')?->value;
        $class_type = $class_arg !== null ? $statements_analyzer->node_data->getType($class_arg) : null;
        $name_type = $name_arg !== null ? $statements_analyzer->node_data->getType($name_arg) : null;
        $const_name = $name_type !== null && $name_type->isSingleStringLiteral()
            ? $name_type->getSingleStringLiteral()->value
            : null;

        foreach ($class_type?->getAtomicTypes() ?? [] as $atomic) {
            $fq_class_name = match (true) {
                $atomic instanceof TLiteralClassString => $atomic->value,
                $atomic instanceof TClassString => $atomic->as_type?->value,
                $atomic instanceof TNamedObject => $atomic->value,
                default => null,
            };

            if ($fq_class_name === null) {
                continue;
            }

            if ($const_name !== null && $name_arg !== null && $atomic instanceof TLiteralClassString) {
                $codebase->addReferenceToClassConstant(
                    strtolower($codebase->classlikes->getUnAliasedName($fq_class_name)),
                    $const_name,
                    new CodeLocation($statements_analyzer, $name_arg),
                    $context,
                );
            } else {
                // a child class of it may have the constant
                ClassConstAnalyzer::addFetchOfAnyConstant($statements_analyzer, $context, $fq_class_name, null);
            }
        }
    }

    /**
     * The date and time constructors parse a literal string while the code is analysed: report one they throw for
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function checkLiteralDateArgument(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        array $args,
        MethodIdentifier $declaring_method_id,
    ): void {
        $param_name = match (strtolower($declaring_method_id->fq_class_name)) {
            'datetime', 'datetimeimmutable' => 'datetime',
            'dateinterval' => 'duration',
            default => null,
        };

        if ($param_name === null) {
            return;
        }

        $arg_value = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, $param_name)?->value;
        $arg_type = $arg_value !== null ? $statements_analyzer->node_data->getType($arg_value) : null;

        if ($arg_value === null || $arg_type === null) {
            return;
        }

        $failures = [];

        foreach ($arg_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TLiteralString) {
                return;
            }

            try {
                $parsed = $param_name === 'duration'
                    ? new DateInterval($atomic_type->value)
                    : new DateTimeImmutable($atomic_type->value);
                unset($parsed);
            } catch (Exception $e) {
                $failures[] = "'" . $atomic_type->value . "': " . $e->getMessage();
            }
        }

        if ($failures === []) {
            return;
        }

        $message = 'Argument 1 of ' . $codebase->methods->getCasedMethodId($declaring_method_id)
            . ' throws for ' . $failures[0];
        $code_location = new CodeLocation($statements_analyzer, $arg_value);
        $method_id = (string) $declaring_method_id;

        // as the other issues of the argument, it follows the `@psalm-suppress` of the argument's docblock
        $argument_suppressed_issues = ExpressionAnalyzer::$has_argument_docblocks
            ? ExpressionAnalyzer::addDocblockSuppressions($statements_analyzer, $arg_value)
            : [];

        IssueBuffer::maybeAdd(
            count($failures) === count($arg_type->getAtomicTypes())
                ? new InvalidArgument($message, $code_location, $method_id)
                : new PossiblyInvalidArgument($message, $code_location, $method_id),
            $statements_analyzer->getSuppressedIssues(),
        );

        $statements_analyzer->removeSuppressedIssues($argument_suppressed_issues);
    }

    /**
     * The type variable a template of a constructed class, or of a called
     * function-like, is carried as: the bounds the arguments inferred are its
     * lower bounds, and the template's declared constraint and what the
     * arguments bound it by from above (a callback's parameter, a contravariant
     * argument's type) its upper bounds.
     *
     * @param non-empty-list<TemplateBound> $arg_bounds
     * @param bool $bound_through_class_string whether an argument binds the template through a
     *     `class-string<T>` position
     * @param bool $from_call whether the template is one of a called function-like
     */
    public static function mintTypeVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        array $arg_bounds,
        ?TemplateBound $arg_upper_bound,
        Union $constraint,
        bool $bound_through_class_string,
        bool $from_call = false,
    ): Union {
        $new_location = new CodeLocation($statements_analyzer, $stmt);

        $lower_bounds = [];

        foreach ($arg_bounds as $arg_bound) {
            // the appearance depth is normalized: the inference is
            // lifted onto the variable itself, where it competes with
            // the (depth-0) bounds later code records
            $lower_bound = new TemplateBound(
                $arg_bound->type,
                0,
                $arg_bound->arg_offset,
                $arg_bound->equality_bound_classlike,
                $new_location,
            );
            $lower_bound->from_constraint_fallback = $arg_bound->from_constraint_fallback;
            $lower_bound->suppressed_issues = $statements_analyzer->getSuppressedIssues();

            $lower_bounds[] = $lower_bound;
        }

        $upper_bounds = [new TemplateBound($constraint, 0, null, null, $new_location)];

        // `Holder<T>` built from a `Sink<int>` (`@param Sink<T>`) may only ever take ints
        if ($arg_upper_bound !== null) {
            $upper_bound = new TemplateBound(
                $arg_upper_bound->type,
                0,
                $arg_upper_bound->arg_offset,
                null,
                $new_location,
            );
            $upper_bound->from_constructor_argument = $from_call || !$arg_upper_bound->from_union_part;

            $upper_bounds[] = $upper_bound;
        }

        // A constructor argument that binds this template through a
        // `class-string<T>` position names the type exactly
        // (`new ReflectionClass(Foo::class)` reflects Foo, nothing
        // wider): the inferred bounds pin the variable's upper bounds
        // too, so a later conflicting use fails reconciliation.
        if ($bound_through_class_string) {
            foreach ($lower_bounds as $lower_bound) {
                $upper_bound = new TemplateBound(
                    $lower_bound->type,
                    0,
                    $lower_bound->arg_offset,
                    null,
                    $new_location,
                );
                $upper_bound->from_constructor_argument = true;

                $upper_bounds[] = $upper_bound;
            }
        }

        $type_variable_bounds = new TypeVariableBounds($lower_bounds, $upper_bounds, $from_call);

        $type_variable_name = $statements_analyzer->type_variable_tracker->addVariable($type_variable_bounds);

        return new Union([new TTypeVariable($type_variable_name, $type_variable_bounds)]);
    }

    /**
     * The new object takes its taints from what its constructor returns and leaves in it, and from what its
     * `@psalm-flow` annotations say its arguments flow into.
     */
    private static function taintNewObject(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        MethodIdentifier $method_id,
        string $fq_class_name,
        ClassLikeStorage $storage,
        Context $context,
    ): void {
        $stmt_type = $statements_analyzer->node_data->getType($stmt);

        if (!$statements_analyzer->taint_flow_graph
            || $statements_analyzer->codebase->config->suppressesIssueType(
                $statements_analyzer->getSuppressedIssues(),
                'TaintedInput',
            )
            || !$stmt_type
        ) {
            return;
        }

        $codebase = $statements_analyzer->codebase;

        $code_location = new CodeLocation($statements_analyzer, $stmt);

        $method_storage = null;

        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

        if ($declaring_method_id) {
            $method_storage = $codebase->methods->getStorage($declaring_method_id);
        }

        // an inherited constructor analyzed for the class of the object (see InheritedMethodTaints) returns into a node
        // of its own
        $body_suffix = $method_storage && $declaring_method_id && (string) $declaring_method_id !== (string) $method_id
            ? InheritedMethodTaints::getBodySuffix($statements_analyzer, $fq_class_name, $declaring_method_id)
            : null;

        // the node the body of the constructor returns into, wherever it is declared (see
        // FunctionLikeAnalyzer::getBodyMethodId())
        $cased_constructor_id = $declaring_method_id
            ? FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $method_id)
            : $fq_class_name . '::__construct';

        if (!$method_storage) {
            $method_source = DataFlowNode::getForCallableReturn(
                $fq_class_name . '::__construct',
                $storage->isExternalMutationFree() ? $code_location : null,
            );
        } else {
            $method_source = InheritedMethodTaints::withMethodSuffix(
                $declaring_method_id ?? $method_id,
                $body_suffix,
                static fn(): DataFlowNode => DataFlowNode::getForMethodReturn(
                    $cased_constructor_id,
                    $method_storage,
                    $storage->isExternalMutationFree() || $method_storage->specialize_call ? $code_location : null,
                ),
            );
        }

        $statements_analyzer->taint_flow_graph->addNode($method_source);

        if ($method_storage && $method_storage->return_source_params !== []) {
            self::taintUsingConstructorFlows($statements_analyzer, $stmt, $method_storage, $method_source, $context);
        }

        if ($method_storage) {
            ConditionalTaintSinks::taintCall(
                $statements_analyzer,
                $statements_analyzer->taint_flow_graph,
                $method_storage,
                $stmt->getArgs(),
                $cased_constructor_id,
                $code_location,
            );
        }

        $parent_nodes = [$method_source->id => $method_source];

        // the object is what the constructor leaves in it (see FunctionLikeAnalyzer)
        $constructor_location = $method_storage !== null && $method_storage->specialize_call
            ? $method_storage->location
            : null;
        if ($constructor_location) {
            $this_out_node = InheritedMethodTaints::withMethodSuffix(
                $declaring_method_id ?? $method_id,
                $body_suffix,
                static fn(): DataFlowNode => DataFlowNode::getForAssignment(
                    '$this out of ' . $cased_constructor_id,
                    $constructor_location,
                    $method_source->specialization_key,
                ),
            );

            $statements_analyzer->taint_flow_graph->addNode($this_out_node);
            $parent_nodes[$this_out_node->id] = $this_out_node;
        }

        $stmt_type = OutputStreamTaintAnalyzer::taintOpenedStream(
            $statements_analyzer,
            $fq_class_name . '::__construct',
            $stmt->getArgs(),
            $stmt_type->setParentNodes($parent_nodes),
            $code_location,
        );
        FunctionCallReturnTypeFetcher::taintPhpInputSource(
            $statements_analyzer,
            $stmt,
            (string) ($declaring_method_id ?? $method_id),
            $stmt_type,
            $context,
        );

        // what the constructor's `@psalm-flow` annotations say the callables given to it return into the new object,
        // and what it stores and reads in keyed stores, as for the calls of other methods
        if ($method_storage) {
            $specialization_location = TaintFlowGraph::isCallSpecialized(
                $statements_analyzer->taint_flow_graph,
                $codebase,
                $method_storage,
                $code_location,
            ) ? $code_location : null;

            FunctionCallReturnTypeFetcher::taintUsingCallableFlows(
                $codebase,
                $method_storage,
                $statements_analyzer->taint_flow_graph,
                $cased_constructor_id,
                $method_id,
                $specialization_location,
                $method_source,
                $method_storage->removed_taints,
            );

            $stmt_type = TaintStore::taintCall(
                $statements_analyzer,
                $statements_analyzer->taint_flow_graph,
                $method_storage,
                $stmt->getArgs(),
                $code_location,
                $stmt_type,
                $cased_constructor_id,
                $method_id,
                $specialization_location,
            );
        }

        $stmt_type = DatabaseTaints::taintCall(
            $statements_analyzer,
            $statements_analyzer->taint_flow_graph,
            DatabaseTaints::getSpecs((string) ($declaring_method_id ?? $method_id), $method_storage),
            $method_storage,
            $stmt->getArgs(),
            $code_location,
            $stmt_type,
            $context,
        );

        // what the constructor's `@psalm-flow` annotations say it sets to the properties of the new object
        if ($method_storage) {
            $stmt_type = ReceiverPropertyTaints::taintConstruction(
                $statements_analyzer,
                $statements_analyzer->taint_flow_graph,
                $method_storage,
                $stmt->getArgs(),
                $fq_class_name,
                $code_location,
                $stmt_type,
            );
        }

        $statements_analyzer->node_data->setType($stmt, $stmt_type);
    }

    /**
     * What the constructor's `@psalm-flow` annotations say the arguments of this call flow into the new object. The
     * arguments' own nodes are used: the constructor's argument nodes are only this call's when the call is
     * specialized, and the new object's node may be this call's (an external-mutation-free class) even when it isn't.
     */
    private static function taintUsingConstructorFlows(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        MethodStorage $method_storage,
        DataFlowNode $method_source,
        Context $context,
    ): void {
        $graph = $statements_analyzer->taint_flow_graph;

        if (!$graph) {
            return;
        }

        $args = $stmt->getArgs();
        $first_unpacked_index = array_find_key($args, static fn(PhpParser\Node\Arg $arg): bool => $arg->unpack);
        $has_several_path_types = count(array_unique($method_storage->return_source_params)) > 1;

        foreach ($method_storage->return_source_params as $param_offset => $path_type) {
            $flow_node = $method_source;

            // two nodes have one path, and the same value may be given to parameters with other paths
            if ($has_several_path_types) {
                $flow_node = DataFlowNode::getForAssignment(
                    '$' . $method_storage->params[$param_offset]->name,
                    new CodeLocation($statements_analyzer, $stmt),
                );
                $graph->addNode($flow_node);
                $graph->addPath($flow_node, $method_source, $path_type);
                $path_type = '=';
            }

            $arg_indices = FunctionCallReturnTypeFetcher::callableArgIndices(
                $method_storage->params,
                $args,
                $param_offset,
            );

            foreach ($arg_indices as $arg_index) {
                $arg = $args[$arg_index];
                $arg_type = $statements_analyzer->node_data->getType($arg->value);

                // how many parameters an argument unpacked before it fills isn't known
                if ($arg_type && $arg_index === $first_unpacked_index) {
                    $arg_type = ArgumentAnalyzer::getUnpackedArgumentElement(
                        $statements_analyzer,
                        $arg->value,
                        $arg_type,
                        $method_storage->params[$param_offset],
                        max(0, $param_offset - $arg_index),
                        $context,
                    );
                }

                if (!$arg_type) {
                    continue;
                }

                foreach ($arg_type->parent_nodes as $parent_node) {
                    $graph->addPath(
                        $parent_node,
                        $flow_node,
                        $path_type,
                        $method_storage->added_taints,
                        $method_storage->removed_taints,
                        0,
                        FunctionCallReturnTypeFetcher::getRestoredTaints(
                            ($method_storage->defining_fqcln ?? '') . '::__construct',
                            $args,
                        ),
                    );
                }
            }
        }
    }

    /**
     * The capabilities recorded in the CALLEE_CAPABILITIES_ATTRIBUTE of a `new` or static call,
     * null when none were.
     *
     * @return CapabilitySet|null
     * @psalm-pure
     */
    public static function getCalleeCapabilities(PhpParser\Node $stmt): ?int
    {
        $capabilities = $stmt->getAttribute(self::CALLEE_CAPABILITIES_ATTRIBUTE);

        if (!is_int($capabilities) || $capabilities < Capabilities::NONE || $capabilities > Capabilities::ALL) {
            return null;
        }

        return $capabilities;
    }

    /**
     * What calling a constructor costs: its capabilities (with those of the closures its purity
     * templates are bound to), less what it does to the new object, with its by-reference
     * parameters costing what the arguments passed to them are.
     *
     * Returns whether the constructor can't keep a reference to the new object: it can only store `$this`
     * by writing another object, global state or a by-reference parameter.
     */
    private static function analyzeConstructorPurity(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        Context $context,
        PhpParser\Node\Expr\New_ $stmt,
        MethodIdentifier $declaring_method_id,
        MethodStorage $method_storage,
        ?TemplateResult $template_result,
        string $fq_class_name,
        bool $can_extend,
    ): bool {
        $cased_method_id = 'constructor ' . $codebase->methods->getCasedMethodId($declaring_method_id);

        // the constructor only mutates the new object: what it does to it is fine
        $template_capabilities = CallPurityResolver::getCallCapabilities(
            $statements_analyzer,
            $codebase,
            $method_storage,
            Capabilities::NONE,
            $template_result,
            self::getConstructorClassTemplateParams($codebase, $context, $method_storage, $fq_class_name),
            args: $stmt->getArgs(),
        );
        // a trivial constructor (see FunctionLikeNodeScanner::applyTrivialConstructorCapabilities()) runs the hooks a
        // class extending its own redeclares its properties with, which may do anything
        $own_capabilities = self::runsPropertyHooks(
            $codebase,
            $method_storage,
            $declaring_method_id,
            $fq_class_name,
            $can_extend,
        )
            ? Capabilities::ALL
            : CallPurityResolver::getOwnCapabilities($codebase, $method_storage, $template_result);
        $resolved_capabilities = $template_capabilities
            | ($own_capabilities & ~(Capabilities::READ_PROPS | Capabilities::WRITE_THIS_PROPS));

        // what it writes to the new object after handing it over
        $hands_over_this = ObjectHandOffAnalyzer::handsOverThis($statements_analyzer, $method_storage);

        if ($hands_over_this && ($own_capabilities & Capabilities::WRITE_THIS_PROPS) !== 0) {
            $resolved_capabilities |= Capabilities::WRITE_PROPS;
        }

        $args = $stmt->getArgs();

        $constructor_capabilities = ByRefArgumentAnalyzer::adjustCapabilities(
            $statements_analyzer,
            $context,
            $resolved_capabilities,
            $method_storage->params,
            $args,
            $own_capabilities === Capabilities::ALL,
        );

        // `new $class` may construct one of several classes
        self::addCalleeCapabilities($stmt, $constructor_capabilities);

        $statements_analyzer->signalMutation(
            $constructor_capabilities,
            $context,
            $cased_method_id,
            ImpureMethodCall::class,
            $stmt,
            null,
            false,
            $method_storage,
            true,
        );

        // the constructor's level does not include what its purity templates are bound to here
        if ($template_capabilities !== Capabilities::NONE) {
            $statements_analyzer->signalMutationOnlyInferred($template_capabilities);
        }

        // the constructor may have stored global state in the new object: what it reads, not
        // what it writes through its by-reference arguments
        if (($resolved_capabilities & Capabilities::READ_GLOBALS) !== 0) {
            $stmt->setAttribute(GlobalStateAnalyzer::ATTRIBUTE, true);
        }

        GlobalStateAnalyzer::checkArguments(
            $statements_analyzer,
            $context,
            $args,
            $method_storage->params,
            $constructor_capabilities,
            ImpureMethodCall::class,
            $cased_method_id,
        );

        ObjectHandOffAnalyzer::analyzeCall($statements_analyzer, $context, $method_storage, $args);

        return !$hands_over_this && ($resolved_capabilities
            & (Capabilities::WRITE_PROPS | Capabilities::WRITE_GLOBALS | Capabilities::WRITE_REFS)) === 0;
    }

    /**
     * Whether the constructor of $method_storage, made write-this-props for only assigning properties (see
     * FunctionLikeNodeScanner::applyTrivialConstructorCapabilities()), may run property hooks when it constructs an
     * object of $fq_class_name: that class, or one between it and the class declaring the constructor, redeclares
     * one of those properties with a hook. When the class may be extended (`new static`, `new $class`), a class
     * extending it may do that too.
     *
     * @psalm-mutation-free
     */
    private static function runsPropertyHooks(
        Codebase $codebase,
        MethodStorage $method_storage,
        MethodIdentifier $declaring_method_id,
        string $fq_class_name,
        bool $can_extend,
    ): bool {
        if ($method_storage->trivial_constructor_properties === null
            || $method_storage->trivial_constructor_properties === []
        ) {
            return false;
        }

        if ($can_extend) {
            return true;
        }

        if (strtolower($fq_class_name) === $declaring_method_id->fq_class_name
            || !$codebase->classlike_storage_provider->has($fq_class_name)
        ) {
            return false;
        }

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        foreach ($method_storage->trivial_constructor_properties as $property_name) {
            $declaring_class = $class_storage->declaring_property_ids[$property_name] ?? null;

            if ($declaring_class === null
                || strtolower($declaring_class) === $declaring_method_id->fq_class_name
                || !$codebase->classlike_storage_provider->has($declaring_class)
            ) {
                continue;
            }

            $property_storage = $codebase->classlike_storage_provider->get($declaring_class)
                ->properties[$property_name] ?? null;

            if ($property_storage === null
                || $property_storage->hook_get !== null
                || $property_storage->hook_set !== null
            ) {
                return true;
            }
        }

        return false;
    }

    public static function addCalleeCapabilities(
        PhpParser\Node\Expr\New_|PhpParser\Node\Expr\StaticCall $stmt,
        int $capabilities,
    ): void {
        $stmt->setAttribute(
            self::CALLEE_CAPABILITIES_ATTRIBUTE,
            (self::getCalleeCapabilities($stmt) ?? Capabilities::NONE) | $capabilities,
        );
    }

    /**
     * `new $class` calls the constructor of the class $class stands for, which may be anything when the class is not
     * known.
     *
     * @param bool $can_extend whether $class may stand for a class extending it
     */
    private static function checkDynamicConstructorPurity(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\New_ $stmt,
        ?string $fq_class_name,
        bool $can_extend,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($fq_class_name !== null
            && $codebase->classlikes->classOrInterfaceOrEnumExists($fq_class_name)
        ) {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId(
                new MethodIdentifier($fq_class_name, '__construct'),
            );

            // no constructor: nothing is run
            if ($declaring_method_id !== null) {
                self::analyzeConstructorPurity(
                    $statements_analyzer,
                    $codebase,
                    $context,
                    $stmt,
                    $declaring_method_id,
                    $codebase->methods->getStorage($declaring_method_id),
                    null,
                    $fq_class_name,
                    $can_extend && !$codebase->classlike_storage_provider->get($fq_class_name)->final,
                );
            }

            return;
        }

        self::addCalleeCapabilities($stmt, Capabilities::ALL);

        $statements_analyzer->signalMutation(
            Capabilities::ALL,
            $context,
            'the constructor of an unknown class',
            ImpureMethodCall::class,
            $stmt,
        );
    }

    /**
     * Analyses the class expression of `new $class`. Returns the class whose constructor is run, or null after
     * analysing the whole `new` when it isn't known exactly.
     *
     * @param-out bool $can_extend whether the class may be one extending the returned one
     */
    private static function analyzeConstructorExpression(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\New_ $stmt,
        PhpParser\Node\Expr $stmt_class,
        bool &$can_extend,
    ): ?string {
        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;
        ExpressionAnalyzer::analyze($statements_analyzer, $stmt_class, $context);
        $context->inside_general_use = $was_inside_general_use;

        $stmt_class_type = $statements_analyzer->node_data->getType($stmt_class);

        if ($stmt_class_type?->isSingleStringLiteral()) {
            $class_string = $stmt_class_type->getSingleStringLiteral();

            if (!$class_string instanceof TLiteralClassString) {
                self::checkStringNamesClass($statements_analyzer, $stmt, $class_string);
            }

            // A class string is always fully qualified, so "\Foo" and "Foo" name the same class
            $class_name = ltrim($class_string->value, '\\');

            // an empty string names no class
            if ($class_name !== '') {
                return $statements_analyzer->codebase->classlikes->getUnAliasedName($class_name);
            }
        }

        if ($stmt_class_type !== null && $stmt_class_type->parent_nodes !== []) {
            $statements_analyzer->addValueSink(
                $stmt,
                $context,
                $stmt_class_type,
                DataFlowNode::getForCallableArg(
                    'dynamic-instantiation',
                    'variable-call',
                    0,
                    new CodeLocation($statements_analyzer, $stmt_class),
                    TaintKind::INPUT_CALLABLE,
                ),
                'call',
            );
        }

        $class_string_class = $stmt_class_type
            ? self::getClassOfClassString($statements_analyzer->codebase, $context, $stmt_class_type)
            : null;

        if ($class_string_class !== null) {
            $can_extend = !$statements_analyzer->codebase->classlike_storage_provider->get($class_string_class)->final;

            return $class_string_class;
        }

        if (ArgumentsAnalyzer::analyze(
            $statements_analyzer,
            $stmt->getArgs(),
            null,
            null,
            $context,
        ) === false || !$stmt_class_type) {
            return null;
        }

        $new_type = self::getNewType($statements_analyzer, $context, $stmt, $stmt_class_type);

        if ($new_type) {
            $statements_analyzer->node_data->setType($stmt, $new_type);
        }

        return null;
    }

    /**
     * The class of a class-string<A>, or of a class-string<T> with T of A, whose constructor is the one of A, because
     * child classes can't change it. A T of several classes has several constructors.
     */
    private static function getClassOfClassString(
        Codebase $codebase,
        Context $context,
        Union $stmt_class_type,
    ): ?string {
        if (!$stmt_class_type->isSingleAtomic()) {
            return null;
        }

        $class_string = $stmt_class_type->getSingleAtomic();

        if (!$class_string instanceof TClassString
            || ($class_string instanceof TTemplateParamClass && $class_string->getEffectiveUnionBound() !== null)
            || !$class_string->as_type
            || $class_string->as_type->is_static
            || $class_string->as_type->extra_types
            || !$codebase->classlikes->classExists($class_string->as_type->value, null, $context)
        ) {
            return null;
        }

        $storage = $codebase->classlike_storage_provider->get($class_string->as_type->value);

        // the template arguments of the constructor call would replace the ones of the class-string
        return ($storage->preserve_constructor_signature || $storage->final) && $storage->template_types === null
            ? $class_string->as_type->value
            : null;
    }

    /**
     * The string that an `array-key` or a `scalar` used as a class can be, any other type as it is
     *
     * @psalm-pure
     */
    public static function getStringPart(Atomic $class_type): Atomic
    {
        return $class_type instanceof TArrayKey
            || ($class_type instanceof TScalar && !$class_type instanceof TEmptyScalar)
            ? new TString()
            : $class_type;
    }

    public static function checkStringNamesClass(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_|PhpParser\Node\Expr\StaticCall $stmt,
        TString $string,
    ): void {
        if (!$statements_analyzer->codebase->config->allow_string_standin_for_class
            || $string instanceof TNumericString
        ) {
            IssueBuffer::maybeAdd(
                new InvalidStringClass(
                    'String cannot be used as a class',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * `new $class` and `new $object` are as unsafe as `new static` when a child class may change the constructor
     */
    private static function checkDynamicInstantiationIsSafe(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\New_ $stmt,
        Atomic $class_type,
        string $fq_class_name,
        bool &$unsafe_instantiation_reported,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($unsafe_instantiation_reported
            || !$codebase->classlikes->classExists($fq_class_name, null, $context)
        ) {
            return;
        }

        $storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $is_object = $class_type instanceof TNamedObject;

        // the object of an internal class is mostly one just created (`$o = new stdClass; new $o`)
        if ((!$storage->user_defined && ($is_object || $class_type instanceof TDependentGetClass))
            || self::childConstructorsAcceptArgs($statements_analyzer, $storage, $stmt->getArgs())
        ) {
            return;
        }

        $unsafe_instantiation_reported = true;

        IssueBuffer::maybeAdd(
            new UnsafeInstantiation(
                'Cannot safely instantiate class ' . $fq_class_name
                . ' with "new ' . ($is_object ? '$object' : '$class_name') . '" as'
                . ' its constructor might change in child classes',
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * What `new $class` constructs for one of the types of $class, null when that can't be instantiated
     *
     * @psalm-pure
     */
    private static function getConstructedAtomic(Atomic $class_type): ?Atomic
    {
        if ($class_type instanceof TTemplateParamClass) {
            return $class_type->getTemplateParam();
        }

        if ($class_type instanceof TUnknownClassString) {
            return $class_type->as_unknown_type ?? new TObject();
        }

        if ($class_type instanceof TClassString) {
            return $class_type->as_type ?? new TObject();
        }

        if ($class_type instanceof TLiteralClassString) {
            return new TNamedObject(ltrim($class_type->value, '\\'));
        }

        if ($class_type instanceof TDependentGetClass) {
            $object_type = $class_type->as_type->isSingleAtomic() ? $class_type->as_type->getSingleAtomic() : null;

            return $object_type instanceof TNamedObject ? new TNamedObject($object_type->value) : new TObject();
        }

        if ($class_type instanceof TNamedObject || $class_type instanceof TTemplateParam) {
            $extra_types = $class_type->getIntersectionTypes();

            // The original object's properties say nothing about the new instance.
            foreach ($extra_types as $key => $extra_type) {
                if ($extra_type instanceof TObjectWithProperties) {
                    if ($extra_type->methods === []) {
                        unset($extra_types[$key]);
                    } else {
                        $extra_types[$key] = $extra_type->setProperties([])->setNarrowedFrom([]);
                    }
                }
            }

            return $class_type->setIntersectionTypes($extra_types);
        }

        return $class_type instanceof TString || $class_type instanceof TMixed || $class_type instanceof TObject
            ? new TObject()
            : null;
    }

    /**
     * The type of a `new $class` whose class isn't known exactly, after checking the constructor of each class it may
     * be. The arguments are analysed before.
     */
    private static function getNewType(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\New_ $stmt,
        Union $stmt_class_type,
        bool &$unsafe_instantiation_reported = false,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;
        $new_types = [];

        $stmt_class_type = TypeExpander::expandTemplateKeyOfAndValueOf($codebase, $stmt_class_type);

        foreach ($stmt_class_type->getAtomicTypes() as $class_type) {
            $class_type = self::getStringPart($class_type);

            if ($class_type instanceof TObjectWithProperties) {
                $class_type = $class_type->getIntersectionWithClassFirst(allow_template: true) ?? $class_type;
            }

            $constructed_type = self::getConstructedAtomic($class_type);

            if ($class_type instanceof TTemplateParam && $constructed_type instanceof TTemplateParam) {
                $as = self::getNewType(
                    $statements_analyzer,
                    $context,
                    $stmt,
                    $class_type->as,
                    $unsafe_instantiation_reported,
                );
                if ($as) {
                    $new_types[] = new Union([$constructed_type->replaceAs($as)]);
                }
                continue;
            }

            if ($constructed_type === null) {
                if ($class_type instanceof TNever) {
                    ExpressionAnalyzer::reportNoValue($statements_analyzer, $stmt_class_type, $stmt, 'class name');
                } elseif (!($class_type instanceof TFalse && $stmt_class_type->ignore_falsable_issues)
                    && !($class_type instanceof TNull && $stmt_class_type->ignore_nullable_issues)
                ) {
                    IssueBuffer::maybeAdd(
                        new UndefinedClass(
                            'Type ' . $class_type->getId() . ' cannot be called as a class',
                            new CodeLocation($statements_analyzer, $stmt),
                            $class_type->getId(),
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }

                $new_types[] = Type::getObject();
                continue;
            }

            $new_types[] = new Union([$constructed_type]);

            $fq_class_names = [];

            if ($class_type instanceof TTemplateParamClass) {
                $bound_objects = $class_type->getBoundNamedObjects();
                if ($bound_objects !== null) {
                    foreach ($bound_objects as $bound_object) {
                        $fq_class_names[] = $bound_object->value;
                    }
                }
            } elseif ($constructed_type instanceof TNamedObject) {
                $fq_class_names[] = $constructed_type->value;
            }

            // no class extends these
            $can_extend = !$class_type instanceof TLiteralClassString
                && !$class_type instanceof TAnonymousClassInstance;

            if ($fq_class_names !== []) {
                foreach ($fq_class_names as $fq_class_name) {
                    // marks the constructor as used
                    $codebase->methodExists(
                        new MethodIdentifier($fq_class_name, '__construct'),
                        $context->calling_method_id,
                        $codebase->collect_locations ? new CodeLocation($statements_analyzer, $stmt) : null,
                        $statements_analyzer,
                        $statements_analyzer->getFilePath(),
                    );

                    if ($can_extend) {
                        self::addReferenceToChildConstructors($statements_analyzer, $context, $stmt, $fq_class_name);
                        self::checkDynamicInstantiationIsSafe(
                            $statements_analyzer,
                            $context,
                            $stmt,
                            $class_type,
                            $fq_class_name,
                            $unsafe_instantiation_reported,
                        );
                    }

                    self::checkDynamicConstructorPurity(
                        $statements_analyzer,
                        $context,
                        $stmt,
                        $fq_class_name,
                        $can_extend,
                    );
                }

                continue;
            }

            self::checkDynamicConstructorPurity(
                $statements_analyzer,
                $context,
                $stmt,
                null,
                $can_extend,
            );

            if ($class_type instanceof TString
                && !$class_type instanceof TClassString
                && !$class_type instanceof TDependentGetClass
            ) {
                self::checkStringNamesClass($statements_analyzer, $stmt, $class_type);
            } else {
                IssueBuffer::maybeAdd(
                    new MixedMethodCall(
                        'Cannot call constructor on an unknown class',
                        new CodeLocation($statements_analyzer, $stmt),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        return $new_types !== [] ? Type::combineUnionTypeArray($new_types, $codebase) : null;
    }

    /**
     * Whether a parameter binds one of the given templates through a `class-string<T>`
     * (`T::class`) position, which names the template's type exactly
     * rather than providing a value of it.
     *
     * @param list<FunctionLikeParameter> $params
     * @param list<array{string, string}> $templates `[class, template]`, see getTemplatesGivenTo()
     * @psalm-mutation-free
     */
    public static function isTemplateBoundThroughClassString(
        array $params,
        array $templates,
    ): bool {
        foreach ($params as $param) {
            if (!$param->type) {
                continue;
            }

            foreach ($param->type->getAtomicTypes() as $param_atomic_type) {
                if ($param_atomic_type instanceof TTemplateParamClass
                    && in_array([$param_atomic_type->defining_class, $param_atomic_type->param_name], $templates, true)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether one of the given templates is bound through an invariant argument (`Box<T>`) by an object whose type
     * argument is inferred (TypeArgumentProjection::Inferred) and that the caller also knows elsewhere: widening the
     * template would not reach the type it is known by there. A `new` or a call given directly is known nowhere else.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param list<FunctionLikeParameter> $params
     * @param list<array{string, string}> $templates `[class, template]`, see getTemplatesGivenTo()
     * @psalm-capabilities read-props
     */
    public static function isTemplateBoundThroughKnownObject(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $params,
        array $templates,
    ): bool {
        foreach ($args as $offset => $arg) {
            if ($arg->value instanceof PhpParser\Node\Expr\CallLike
                || !array_any(
                    $statements_analyzer->node_data->getType($arg->value)?->getAtomicTypes() ?? [],
                    static fn(Atomic $type): bool => $type instanceof TGenericObject
                        && in_array(TypeArgumentProjection::Inferred, $type->getProjections(), true),
                )
            ) {
                continue;
            }

            $param_type = ArgumentsAnalyzer::getParamOfArg($params, $arg, $offset)?->type;

            foreach ($param_type?->getAtomicTypes() ?? [] as $param_atomic_type) {
                if ($param_atomic_type instanceof TGenericObject
                    && self::isNamedInInvariantArgument(
                        $statements_analyzer->codebase,
                        $param_atomic_type,
                        $templates,
                    )
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array{string, string}> $templates `[class, template]`, see getTemplatesGivenTo()
     * @psalm-capabilities read-props
     */
    private static function isNamedInInvariantArgument(Codebase $codebase, TGenericObject $type, array $templates): bool
    {
        if (!$codebase->classlike_storage_provider->has($type->value)) {
            return false;
        }

        $storage = $codebase->classlike_storage_provider->get($type->value);

        foreach ($type->type_params as $offset => $type_param) {
            if ($storage->getTemplateVariance($offset) !== TemplateVariance::Invariant
                || $type->getProjection($offset) === TypeArgumentProjection::Covariant
            ) {
                continue;
            }

            foreach ($type_param->getTemplateTypes() as $template) {
                if (in_array([$template->defining_class, $template->param_name], $templates, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The type of `new` when the constructor says what it constructs: through `@psalm-this-out`, or
     * through a `@return` naming the class (`Store[pure]<TValue>`), whose class templates are bound
     * to what the plain type of `new` has. A subclass inheriting a constructor with a `@return`, or
     * `new static` from a class that may have some, gets the plain type instead.
     *
     * @param list<Union> $generic_param_types
     */
    private static function getSelfOutType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        ClassLikeStorage $storage,
        string $fq_class_name,
        bool $from_static,
        ?MethodStorage $method_storage,
        ?MethodIdentifier $declaring_method_id,
        MethodIdentifier $method_id,
        TemplateResult $template_result,
        array $generic_param_types,
    ): ?Union {
        $codebase = $statements_analyzer->codebase;

        if ($method_storage && $method_storage->self_out_type) {
            $self_out_candidate = $method_storage->self_out_type;

            if ($template_result->lower_bounds) {
                $self_out_candidate = TypeExpander::expandUnion(
                    $codebase,
                    $self_out_candidate,
                    $fq_class_name,
                    null,
                    $storage->parent_class,
                    true,
                    false,
                    false,
                    true,
                );
            }
        } elseif ($method_storage
            && $declaring_method_id
            && (!$from_static || $storage->final)
            && strtolower($declaring_method_id->fq_class_name) === strtolower($fq_class_name)
            && $method_storage->return_type
            && self::isConstructedType($method_storage->return_type)
        ) {
            $self_out_candidate = $method_storage->return_type;
            $bound_template_result = new TemplateResult($template_result->template_types, []);
            $bound_template_result->lower_bounds = $template_result->lower_bounds;
            $offset = 0;

            foreach ($storage->template_types ?? [] as $template_name => $_) {
                $bound_template_result->lower_bounds[$template_name][$fq_class_name] = [
                    new TemplateBound($generic_param_types[$offset]),
                ];
                $offset++;
            }

            $bound_template_result->static_class_type = $template_result->static_class_type;
            $bound_template_result->self_class = $template_result->self_class;
            $template_result = $bound_template_result;
        } else {
            return null;
        }

        $self_out_candidate = MethodCallReturnTypeFetcher::replaceTemplateTypes(
            $self_out_candidate,
            $template_result,
            $method_id,
            count($stmt->getArgs()),
            $codebase,
        );

        $self_out_candidate = TypeExpander::expandUnion(
            $codebase,
            $self_out_candidate,
            $fq_class_name,
            $fq_class_name,
            $storage->parent_class,
            true,
            false,
            false,
            true,
        );

        $statements_analyzer->node_data->setType($stmt, $self_out_candidate);

        return $self_out_candidate;
    }

    /**
     * The types a constructor's @return may give the object it constructs, through its conditional
     * branches: an object type, which the docblock scanner checks names the class itself.
     *
     * @return list<Atomic>
     * @psalm-pure
     */
    public static function getConstructedAtomics(Union $type): array
    {
        $atomics = [];

        foreach ($type->getAtomicTypes() as $atomic) {
            $atomics = $atomic instanceof TConditional
                ? [
                    ...$atomics,
                    ...self::getConstructedAtomics($atomic->if_type),
                    ...self::getConstructedAtomics($atomic->else_type),
                ]
                : [...$atomics, $atomic];
        }

        return $atomics;
    }

    /**
     * Whether a constructor's @return gives the type of the object it constructs, and is not a
     * `@return void` or similar.
     *
     * @psalm-pure
     */
    private static function isConstructedType(Union $type): bool
    {
        return array_all(
            self::getConstructedAtomics($type),
            static fn(Atomic $atomic): bool => $atomic instanceof TNamedObject,
        );
    }

    /**
     * Returns the set of class templates with no public channel that can constrain
     * them: a template named anywhere in a public non-constructor method parameter
     * or a public writable property type is one that later code can still
     * constrain, anything else can only have been fixed at the construction site. So
     * what the constructor arguments gave it is pinned eagerly rather than minted as
     * a type variable; an invariant template they gave nothing still gets one, see
     * getUninferredTemplateParam(). A contravariant template is always in the set:
     * what later code gives the object never narrows it.
     *
     * Any appearance in such a parameter constrains the variable, whichever way the
     * position points, so `getTemplateTypes()` finding it in *any* nested position is
     * correct — it is not an over-count. A value position (`set(T $item)`) records a
     * lower bound that widens the type argument; a callable-parameter position
     * (`each(callable(T): mixed)`) records an upper bound (`T <: the callback's
     * parameter`). The upper bound is a real constraint, not a no-op: on an otherwise
     * unbound construction it is what resolves the variable (to the callback's
     * parameter type rather than `mixed`, matching Hack — see the
     * `unboundTemplateSolvesToClosureParam` test), and it conflicts with a lower
     * bound recorded elsewhere when the two cannot hold together (see
     * `constructorBoundThenClosureParamConflict`). Pinning such a template eagerly
     * instead would lose both behaviours, so every appearance must mint a variable.
     *
     * The set is only ever over-approximated per construction site: the channel may
     * never be exercised (the method is not called), in which case the variable
     * simply reconciles to its construction-site bound — which is why a variable that
     * survives into an expression must be resolved through its bounds by consumers
     * (array access, property reads, method returns) rather than assumed pinned.
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public static function getUnconstrainableTemplates(Codebase $codebase, ClassLikeStorage $storage): array
    {
        $unconstrainable = [];

        foreach ($storage->template_types ?? [] as $template_name => $_) {
            $unconstrainable[$template_name] = true;
        }

        // the members the class inherits constrain its templates through what it passes to the parent's
        foreach ($storage->declaring_method_ids as $method_name => $declaring_method_id) {
            if ($unconstrainable === []) {
                break;
            }

            if ($method_name === '__construct') {
                continue;
            }

            try {
                $method_storage = $codebase->methods->getStorage($declaring_method_id);
            } catch (UnexpectedValueException) {
                continue;
            }

            if (($storage->trait_visibility_map[$method_name] ?? $method_storage->visibility)
                !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
            ) {
                continue;
            }

            // an implementation that doesn't document its parameters has those of the methods it overrides
            $method_params = [$method_storage->params];

            foreach ($storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
                try {
                    $method_params[] = $codebase->methods->getStorage($overridden_method_id)->params;
                } catch (UnexpectedValueException) {
                    continue;
                }
            }

            foreach ($method_params as $params) {
                foreach ($params as $param) {
                    if ($param->type) {
                        $unconstrainable = array_diff_key(
                            $unconstrainable,
                            self::getMentionedClassTemplates($param->type, $storage),
                        );
                    }
                }
            }
        }

        foreach ($storage->declaring_property_ids as $property_name => $declaring_class) {
            if ($unconstrainable === []) {
                break;
            }

            $property_storage = $codebase->classlike_storage_provider->get($declaring_class)
                ->properties[$property_name] ?? null;

            // A `readonly` property cannot be assigned after construction unless it is
            // `public(set)` and not promoted, so it is not a channel through which the template can be constrained.
            if ($property_storage === null
                || $property_storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
                || ($property_storage->readonly
                    && (!$property_storage->readonly_public_set || $property_storage->is_promoted))
            ) {
                continue;
            }

            if ($property_storage->type) {
                $unconstrainable = array_diff_key(
                    $unconstrainable,
                    self::getMentionedClassTemplates($property_storage->type, $storage),
                );
            }
        }

        // a purity template is what the object was constructed with: what its methods cost is
        // charged when they are called, so it cannot be widened by what happens afterwards
        foreach ($storage->template_types ?? [] as $template_name => $bounds) {
            foreach ($bounds as $bound) {
                if (Capabilities::isPurityType($bound)) {
                    $unconstrainable[$template_name] = true;
                }
            }
        }

        // a contravariant template only takes values: nothing later code gives the object narrows it, so it is
        // what the constructor makes it, or else its default or constraint
        $template_offset = 0;

        foreach ($storage->template_types ?? [] as $template_name => $_) {
            if (isset($storage->template_contravariants[$template_offset++])) {
                $unconstrainable[$template_name] = true;
            }
        }

        return $unconstrainable;
    }

    /**
     * The templates of the class $type mentions, directly or through a template of a parent class, interface or trait
     * the class passes them to (not a template of a method, whatever its name)
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    public static function getMentionedClassTemplates(Union $type, ClassLikeStorage $storage): array
    {
        $mentioned = [];
        $class_lc = strtolower($storage->name);
        $seen = [];
        $pending = $type->getTemplateTypes();

        // a template of an ancestor may be passed on through the templates of the classes in between
        while ($pending) {
            $template_type = array_pop($pending);

            $defining_class_lc = strtolower($template_type->defining_class);

            if ($defining_class_lc === $class_lc) {
                $mentioned[$template_type->param_name] = true;

                continue;
            }

            $seen_key = $defining_class_lc . '::' . $template_type->param_name;

            if (isset($seen[$seen_key])) {
                continue;
            }

            $seen[$seen_key] = true;

            $extended_type = $storage->template_extended_params[$template_type->defining_class]
                [$template_type->param_name] ?? null;

            if ($extended_type) {
                array_push($pending, ...$extended_type->getTemplateTypes());
            }
        }

        return $mentioned;
    }

    /**
     * The templates of the class the parameters of its constructor mention, which the arguments
     * of a `new` bind.
     *
     * @return array<string, true>
     * @psalm-mutation-free
     */
    private static function getConstructorParamTemplates(Codebase $codebase, ClassLikeStorage $storage): array
    {
        $constructor_id = $storage->declaring_method_ids['__construct'] ?? null;

        if ($constructor_id === null) {
            return [];
        }

        $templates = [];

        foreach ($codebase->methods->getStorage($constructor_id)->params as $param) {
            foreach ($param->type?->getTemplateTypes() ?? [] as $template_type) {
                if (isset($storage->template_types[$template_type->param_name])) {
                    $templates[$template_type->param_name] = true;
                }
            }
        }

        return $templates;
    }

    /**
     * Whether `new static()` may infer a template of the class differently from what a child class
     * binds it to: a type template, or a purity template the constructor's parameters take (a
     * `Closure[C]` argument), as the others are only bound by the classes extending it.
     *
     * @psalm-mutation-free
     */
    private static function hasTemplatesInferredByConstructor(Codebase $codebase, ClassLikeStorage $storage): bool
    {
        foreach ($storage->template_types ?? [] as $template_name => $_) {
            if (!isset($storage->purity_templates[$template_name])) {
                return true;
            }
        }

        return self::getConstructorParamTemplates($codebase, $storage) !== [];
    }

    /**
     * The type of a template the constructor arguments bound: a type variable, which later code may still widen within
     * the constraint, as PHP has no constructor type arguments (as Hack's `new Foo<_>()`), or else the given type.
     *
     * A `mixed` argument binds the template to `mixed`, which no later bound can narrow, while a type variable would
     * hide the template from reads (`class-string<T>` returns, `self<T&X>` assertions, the constraint clamp on later
     * calls): the plain parameter is kept, as for an explicit `Foo<mixed>`. So is that of a template only the
     * constructor names, see getInferredProjections().
     *
     * @param non-empty-array<string, Union> $base_type the constraint of the template, by its class
     * @param bool $unconstrainable whether nothing can constrain the template later, see getUnconstrainableTemplates()
     * @param non-empty-list<TemplateBound> $lower_bounds what the arguments bound the template, or the parent templates
     *     it is given to, by
     * @param list<array{string, string}> $templates `[class, template]`, see getTemplatesGivenTo()
     */
    private static function getTypeVariableOfBoundTemplate(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        TemplateResult $template_result,
        ?MethodStorage $method_storage,
        array $base_type,
        bool $unconstrainable,
        array $lower_bounds,
        ?TemplateBound $upper_bound,
        array $templates,
    ): Union {
        $codebase = $statements_analyzer->codebase;
        $generic_param_type = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($lower_bounds, $codebase);

        if ($generic_param_type->hasMixed() || $unconstrainable) {
            return $generic_param_type;
        }

        // later bounds widen the type variable, so an argument binds it to its deepest bounds, even never ones: `[]`
        // for `array<K, V>|V` leaves V open, as for `array<K, V>`. The constraint has the other templates it names
        // (`TIterator as Traversable<TKey, TValue>`) resolved
        return self::mintTypeVariable(
            $statements_analyzer,
            $stmt,
            TemplateStandinTypeReplacer::getMostSpecificBounds($lower_bounds, true),
            $upper_bound,
            TemplateInferredTypeReplacer::replace(array_values($base_type)[0], $template_result, $codebase),
            $method_storage !== null && self::isTemplateBoundThroughClassString($method_storage->params, $templates),
        );
    }

    /**
     * The type arguments of the new object: what the constructor arguments bound each template to, directly or
     * through a parent template, or else what the unbound template stands for.
     *
     * @param array<string, true> $unconstrainable_templates
     * @return list<Union>
     */
    private static function getGenericParamTypes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
        ClassLikeStorage $storage,
        TemplateResult $template_result,
        string $fq_class_name,
        ?MethodStorage $method_storage,
        array $unconstrainable_templates,
    ): array {
        $codebase = $statements_analyzer->codebase;

        if ($method_storage) {
            self::addBoundsOfTemplatesGivenInsideExtendedTypes(
                $statements_analyzer,
                $stmt,
                $storage,
                $method_storage,
                $template_result,
                $fq_class_name,
            );
        }

        $inferred_lower_bounds = self::getInferredLowerBounds($template_result);
        $generic_param_types = [];

        foreach ($storage->template_types ?? [] as $template_name => $base_type) {
            // a type template only takes bounds from arguments that said something about it, as an argument that
            // says nothing (`null` for `(callable(): T)|null`) leaves the template out
            $lower_bounds = isset($storage->purity_templates[$template_name])
                ? $template_result->lower_bounds
                : $inferred_lower_bounds;

            $templates = self::getTemplatesGivenTo(
                $fq_class_name,
                $template_name,
                $storage->template_extended_params,
            );
            $generic_param_type = null;

            $type_lower_bound = $codebase->type_template_lower_bounds->getForClass(
                array_key_first($base_type),
                $template_name,
                $storage,
            );

            // what the object is created with, also through a parent template an inherited constructor takes
            // (`new Holder(1)` is a `Holder<1|Cat>`)
            if ($type_lower_bound !== null) {
                $type = TemplateLowerBoundInference::inferTemplate(
                    $statements_analyzer,
                    $type_lower_bound,
                    self::getArgumentBounds($templates, $lower_bounds, $method_storage),
                    self::getTemplateBounds($templates, $template_result->upper_bounds),
                    isset($storage->template_defaults[$template_name], $unconstrainable_templates[$template_name]),
                    $template_name,
                    new CodeLocation($statements_analyzer, $stmt),
                    $fq_class_name . '::__construct',
                );

                if ($type !== null && !isset($storage->template_contravariants[count($generic_param_types)])) {
                    $lower_bounds[$template_name][$fq_class_name] = [new TemplateBound($type)];
                }
            }

            if (isset($storage->template_contravariants[count($generic_param_types)])) {
                // a contravariant template is the most general type the arguments allow: what all of them let it
                // take, the type an invariant argument pins it to (`Box<T>`) and the parameter of each callback, or
                // else what it stands for unbound. A value it takes doesn't narrow it
                $equality_bounds = [];

                foreach (self::getTemplateBounds(
                    $templates,
                    $template_result->lower_bounds,
                ) as $template_lower_bounds) {
                    foreach ($template_lower_bounds as $lower_bound) {
                        if ($lower_bound->equality_bound_classlike !== null) {
                            $equality_bounds[] = $lower_bound;
                        }
                    }
                }

                if ($equality_bounds !== []) {
                    $generic_param_type = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds(
                        $equality_bounds,
                        $codebase,
                    );
                }

                foreach (self::getTemplateBounds($templates, $template_result->upper_bounds) as $upper_bound) {
                    $generic_param_type = $generic_param_type === null
                        ? $upper_bound->type
                        : Type::intersectUnionTypes($generic_param_type, $upper_bound->type, $codebase)
                            ?? Type::getNever();
                }
            } else {
                // a template an inherited constructor binds is open to the same widening as when the class declares
                // the constructor. One the class gives to parent templates the arguments didn't bind, like a purity
                // template given to that of a parent (`@extends Parent[P]`), is resolved like that of a class
                // extending nothing
                $bound_templates = isset($lower_bounds[$template_name][$fq_class_name])
                    ? [[$fq_class_name, $template_name]]
                    : $templates;
                $arg_bounds = self::getArgumentBounds($bound_templates, $lower_bounds, $method_storage);

                if ($arg_bounds !== []) {
                    // the arguments were only checked against the templates of the parents one by one
                    if (!isset($storage->purity_templates[$template_name])
                        && count(self::getTemplateBounds($templates, $lower_bounds)) > 1
                        && self::getTemplateBounds($templates, $template_result->conflicting_templates) === []
                    ) {
                        $joined_result = new TemplateResult([], []);
                        $joined_result->lower_bounds[$template_name][$fq_class_name] = $arg_bounds;

                        self::checkTemplateResult(
                            $statements_analyzer,
                            $joined_result,
                            new CodeLocation($statements_analyzer, $stmt),
                            strtolower($fq_class_name) . '::__construct',
                            $context,
                        );
                    }

                    $generic_param_type = self::getTypeVariableOfBoundTemplate(
                        $statements_analyzer,
                        $stmt,
                        $template_result,
                        $method_storage,
                        $base_type,
                        isset($unconstrainable_templates[$template_name]),
                        $arg_bounds,
                        self::getTemplateBounds($bound_templates, $template_result->upper_bounds)[0] ?? null,
                        $templates,
                    );
                }
            }

            $generic_param_type ??= self::getUninferredTemplateParam(
                $statements_analyzer,
                $stmt,
                $storage,
                $template_name,
                $base_type,
                $generic_param_types,
                $unconstrainable_templates,
            );

            $generic_param_types[] = $generic_param_type->setProperties([
                'had_template' => true,
            ]);
        }

        return $generic_param_types;
    }

    /**
     * Sets the type of the `new` of a generic class, unless its constructor has a `@psalm-self-out` type
     */
    private static function setGenericType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
        ClassLikeStorage $storage,
        string $fq_class_name,
        bool $from_static,
        ?MethodStorage $method_storage,
        ?MethodIdentifier $declaring_method_id,
        MethodIdentifier $method_id,
        TemplateResult $template_result,
    ): void {
        $unconstrainable_templates = self::getUnconstrainableTemplates($statements_analyzer->codebase, $storage);
        $generic_param_types = self::getGenericParamTypes(
            $statements_analyzer,
            $stmt,
            $context,
            $storage,
            $template_result,
            $fq_class_name,
            $method_storage,
            $unconstrainable_templates,
        );

        $self_out_candidate = self::getSelfOutType(
            $statements_analyzer,
            $stmt,
            $storage,
            $fq_class_name,
            $from_static,
            $method_storage,
            $declaring_method_id,
            $method_id,
            $template_result,
            $generic_param_types,
        );

        // XXX: what if we need both?
        if ($generic_param_types !== [] && !$self_out_candidate) {
            $type = new TGenericObject($fq_class_name, $generic_param_types, false, $from_static);

            $statements_analyzer->node_data->setType($stmt, new Union([$type->setProjections(
                self::getInferredProjections(
                    $statements_analyzer,
                    $stmt,
                    $storage,
                    $method_storage,
                    $template_result,
                    $unconstrainable_templates,
                ),
            )]));
        }
    }

    /**
     * The type arguments of a new object that stay open to widening without a type variable: nothing can constrain the
     * template later, and the constructor arguments only gave values for it.
     *
     * @param array<string, true> $unconstrainable_templates
     * @return array<int, TypeArgumentProjection>
     * @psalm-capabilities read-props
     */
    private static function getInferredProjections(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        ClassLikeStorage $storage,
        ?MethodStorage $method_storage,
        TemplateResult $template_result,
        array $unconstrainable_templates,
    ): array {
        $params = $method_storage->params ?? [];
        $projections = [];

        foreach (array_keys($storage->template_types ?? []) as $offset => $template_name) {
            $templates = self::getTemplatesGivenTo(
                $storage->name,
                $template_name,
                $storage->template_extended_params,
            );
            $lower_bounds = array_merge(...self::getTemplateBounds($templates, $template_result->lower_bounds));

            if ($lower_bounds !== []
                && isset($unconstrainable_templates[$template_name])
                && !isset($storage->purity_templates[$template_name])
                && $storage->getTemplateVariance($offset) === TemplateVariance::Invariant
                && array_all($lower_bounds, static fn(TemplateBound $bound): bool => $bound->isFromValue())
                && self::getTemplateBounds($templates, $template_result->upper_bounds) === []
                && !self::isTemplateBoundThroughClassString($params, $templates)
                && !self::isTemplateBoundThroughKnownObject($statements_analyzer, $stmt->getArgs(), $params, $templates)
            ) {
                $projections[$offset] = TypeArgumentProjection::Inferred;
            }
        }

        return $projections;
    }

    /**
     * A `new` on a class without a constructor: nothing binds the templates of a generic one, as with a
     * constructor without parameters.
     */
    private static function analyzeConstructorlessNew(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        Context $context,
        ClassLikeStorage $storage,
        string $fq_class_name,
        bool $from_static,
        MethodIdentifier $method_id,
    ): void {
        ArgumentsAnalyzer::analyze($statements_analyzer, $stmt->getArgs(), null, null, $context);

        if (ArgumentsAnalyzer::getLeastArgCount($stmt->getArgs(), $statements_analyzer->node_data) > 0) {
            IssueBuffer::maybeAdd(
                new TooManyArguments(
                    'Class ' . $fq_class_name . ' has no __construct, but arguments were passed',
                    new CodeLocation($statements_analyzer, $stmt),
                    $fq_class_name . '::__construct',
                ),
                $statements_analyzer->getSuppressedIssues(),
            );

            return;
        }

        self::setGenericType(
            $statements_analyzer,
            $stmt,
            $context,
            $storage,
            $fq_class_name,
            $from_static,
            null,
            null,
            $method_id,
            new TemplateResult([], []),
        );
    }

    /**
     * The lower bounds of the template result, without those of the templates the arguments said nothing about
     * ({@see TemplateDefaults::isUninferred()}).
     *
     * @return array<string, array<string, non-empty-list<TemplateBound>>>
     * @psalm-mutation-free
     */
    private static function getInferredLowerBounds(TemplateResult $template_result): array
    {
        $inferred_lower_bounds = [];

        foreach ($template_result->lower_bounds as $template_name => $type_map) {
            foreach ($type_map as $defining_class => $lower_bounds) {
                if (!TemplateDefaults::isUninferred($template_result, $template_name, $defining_class)) {
                    $inferred_lower_bounds[$template_name][$defining_class] = $lower_bounds;
                }
            }
        }

        return $inferred_lower_bounds;
    }

    /**
     * What a template the constructor arguments did not bind stands for. Later code may still constrain it (Hack's
     * `new Foo<_>()`), if only by requiring a type of the object (a declared `Foo<int>`), so it gets a type variable
     * bounded above by its constraint and reconciled once the enclosing function-like is analyzed. If no member of
     * the class can constrain it, see getUnconstrainableTemplates(), it is instead a type template's default, with
     * the earlier templates bound as in the new object, or else `never` for a covariant template (a subtype of every
     * instantiation), or else the constraint of a contravariant or purity template.
     *
     * @param non-empty-array<string, Union> $type_map the constraint of the template, by its class
     * @param list<Union> $generic_param_types those of the templates before it
     * @param array<string, true> $unconstrainable_templates computed once for the `new` expression
     */
    private static function getUninferredTemplateParam(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\New_ $stmt,
        ClassLikeStorage $storage,
        string $template_name,
        array $type_map,
        array $generic_param_types,
        array $unconstrainable_templates,
    ): Union {
        $constraint = reset($type_map);
        $default = $storage->template_defaults[$template_name] ?? null;

        if ($default !== null
            && !isset($storage->purity_templates[$template_name])
            && isset($unconstrainable_templates[$template_name])
        ) {
            $bound = [];

            foreach ($storage->template_types ?? [] as $name => $earlier_type_map) {
                if (!isset($generic_param_types[count($bound)])) {
                    break;
                }

                $bound[$name][array_key_first($earlier_type_map)] = $generic_param_types[count($bound)];
            }

            $codebase = $statements_analyzer->codebase;

            return TemplateDefaults::expandDefault(
                $codebase,
                TemplateDefaults::resolve($default, new TemplateResult([], $bound), $codebase),
                $storage,
                $template_name,
            );
        }

        // the constraint may name the other templates of the class (`TIterator as Iterator<TKey, TValue>`): the
        // earlier ones stand for what they are bound to in the new object, the others for their constraints
        $named_templates = [];
        $template_offset = 0;

        foreach ($storage->template_types ?? [] as $name => $other_type_map) {
            $named_templates[$name][array_key_first($other_type_map)]
                = $generic_param_types[$template_offset++] ?? reset($other_type_map);
        }

        foreach ($constraint->getTemplateTypes() as $named_template) {
            if ($named_template->param_name === $template_name
                && $named_template->defining_class === array_key_first($type_map)
            ) {
                $own_constraint = $constraint;
                break;
            }
        }

        $constraint = TemplateInferredTypeReplacer::replace(
            $constraint,
            new TemplateResult([], $named_templates),
            $statements_analyzer->codebase,
        );

        if (isset($unconstrainable_templates[$template_name])) {
            $variance = $storage->getTemplateVariance(count($generic_param_types));

            if (isset($storage->purity_templates[$template_name]) || $variance === TemplateVariance::Contravariant) {
                return $constraint;
            }

            // what nothing can constrain later is, for a covariant template, a subtype of every instantiation
            if ($variance === TemplateVariance::Covariant) {
                return Type::getNever();
            }
        }

        $type_variable_bounds = new TypeVariableBounds();
        $type_variable_name = $statements_analyzer->type_variable_tracker->addVariable($type_variable_bounds);
        $type_variable = new Union([new TTypeVariable($type_variable_name, $type_variable_bounds)]);

        // a constraint naming its own template (`T of Comparable<T>`) bounds the variable by itself
        if (isset($own_constraint)) {
            $named_templates[$template_name] = [array_key_first($type_map) => $type_variable];

            $constraint = TemplateInferredTypeReplacer::replace(
                $own_constraint,
                new TemplateResult([], $named_templates),
                $statements_analyzer->codebase,
            );
        }

        $type_variable_bounds->upper_bounds = [
            new TemplateBound($constraint, 0, null, null, new CodeLocation($statements_analyzer, $stmt)),
        ];

        return $type_variable;
    }

    /**
     * What the class purity templates a constructor's purity comes from are bound to for the class
     * instantiated, when its arguments do not bind them: what the class binds them to, their default
     * or upper bound for a class that does not, and, for `new self()` and `new static()` in a class
     * that does not, the templates themselves, which the class may be instantiated with any value
     * of (and which the methods inheriting their purity from them may use).
     *
     * @return array<string, array<string, Union>>
     */
    private static function getConstructorClassTemplateParams(
        Codebase $codebase,
        Context $context,
        MethodStorage $method_storage,
        string $fq_class_name,
    ): array {
        $defining_class = $method_storage->defining_fqcln;

        if ($method_storage->purity_from_templates === []
            || $defining_class === null
            || !$codebase->classlike_storage_provider->has($fq_class_name)
        ) {
            return [];
        }

        $defining_storage = $codebase->classlike_storage_provider->get($defining_class);
        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $bound_by_arguments = self::getConstructorParamTemplates($codebase, $defining_storage);
        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $defining_storage,
            $class_storage,
            '__construct',
            new TNamedObject($fq_class_name),
        ) ?? [];

        foreach ($method_storage->purity_from_templates as $template_name) {
            $bound = $defining_storage->template_types[$template_name][$defining_class] ?? null;

            if ($bound === null || isset($bound_by_arguments[$template_name])) {
                unset($class_template_params[$template_name]);
            } elseif (!isset($class_storage->template_extended_params[$defining_class][$template_name])) {
                $class_template_params[$template_name] = [
                    $defining_class => $fq_class_name === $context->self
                        ? new Union([new TTemplateParam($template_name, $bound, $defining_class)])
                        : $defining_storage->template_defaults[$template_name] ?? $bound,
                ];
            }
        }

        return $class_template_params;
    }
}
