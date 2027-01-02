<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\SourceAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\CallableTemplateNameCollector;
use Psalm\Internal\TypeVisitor\CallableTemplateNumberer;
use Psalm\Internal\TypeVisitor\ContainsTemplateExpressionVisitor;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeVariableResolver;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\CallableTemplateParam;
use Psalm\Type\Union;

use function array_flip;
use function array_intersect_key;
use function count;
use function in_array;
use function str_starts_with;

/**
 * The templates a callable type declares itself (`Closure<T>(T): T`).
 *
 * In the callable declaring them they are template params of the names written and of one owner, which no function
 * has. A callable in the signature that declares a template of the same name hides it. Opening a callable makes
 * its templates those of another owner, for the template machinery to infer at a call, or to hold rigid in a
 * comparison.
 *
 * @internal
 */
final class CallableTemplates
{
    /** The owner of the templates of callable types, in the callable declaring them */
    public const OWNER = 'fn-callable';

    /** The owner of the templates of a callable opened to be called */
    public const OPEN_OWNER = 'fn-callable-open';

    /** The owner of the templates of a callable held rigid: each stands for any type its bound allows */
    public const RIGID_OWNER = 'fn-callable-rigid';

    /** The owner of a template of a callable type around one being parsed that declares a template of its name */
    public const HIDDEN_OWNER = 'fn-callable-hidden';

    /**
     * Whether a template of this owner is a template of a callable type, rigid or not
     *
     * @psalm-pure
     */
    public static function isOwner(string $defining_class): bool
    {
        return $defining_class === self::OWNER
            || $defining_class === self::OPEN_OWNER
            || $defining_class === self::RIGID_OWNER
            || $defining_class === self::HIDDEN_OWNER;
    }

    /**
     * Makes the templates the callable declares templates of `$owner`, under `$names` if given
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param array<string, string> $names the new names of the templates renamed, by their names
     * @return array{TCallableType, list<TTemplateParam>, list<?Union>} the callable without templates of its own,
     *     its templates and their defaults
     */
    public static function open(
        ?Codebase $codebase,
        TCallable|TClosure $callable,
        string $owner,
        array $names = [],
    ): array {
        [$renamed, $template_params] = self::rename($codebase, $callable, $names, $owner);
        $defaults = [];

        foreach ($renamed->templates ?? [] as $template) {
            $defaults[] = $template->default;
        }

        return [$renamed->setTemplates(null), $template_params, $defaults];
    }

    /**
     * The callable that a substitution into its signature or the bounds of its templates gave, under names for
     * its templates that no template of the scope around it has, nor a class its signature names: a template its
     * signature gets from that scope is not one of its own. A callable just parsed can only share a name with a
     * class (`Closure<T>(T): \T`), which would print the same.
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param TCallableType $original the callable before the substitution
     * @return TCallableType
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function distinct(
        ?Codebase $codebase,
        TCallable|TClosure $callable,
        TCallable|TClosure $original,
        bool $parsed = false,
    ): TCallable|TClosure {
        if ($callable->templates === null) {
            return $callable;
        }

        [$used, $callable_template_names, $class_names] = CallableTemplateNameCollector::collect([$callable]);
        $clashing = $parsed ? $class_names : $used;
        $names = [];

        foreach ($callable->templates as $template) {
            if (isset($clashing[$template->name])) {
                $names[$template->name] = $template->name;
            }
        }

        // the occurrences of a template whose bound the substitution changed take the new bound
        if ($names === [] && $callable->templates === $original->templates) {
            return $callable;
        }

        $used += $callable_template_names;

        foreach ($callable->templates as $template) {
            $used[$template->name] = true;
        }

        foreach ($names as $name => $_) {
            $names[$name] = $unused = self::getUnusedName($name, $used);
            $used[$unused] = true;
        }

        return self::rename($codebase, $callable, $names, self::OWNER)[0];
    }

    /**
     * The callable with the templates of the scope that the bounds and defaults of its templates use replaced by
     * what `$template_result` inferred of them: a call checks an argument for it once its arguments before
     * inferred them
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @return TCallableType
     */
    public static function withInferredBounds(
        Codebase $codebase,
        TCallable|TClosure $callable,
        TemplateResult $template_result,
    ): TCallable|TClosure {
        $inferred = new TemplateResult([], []);
        $inferred->lower_bounds = $template_result->lower_bounds;
        $templates = [];

        foreach ($callable->templates ?? [] as $template) {
            $templates[] = $template->replace(
                TemplateInferredTypeReplacer::replace($template->as, $inferred, $codebase),
                $template->default
                    ? TemplateInferredTypeReplacer::replace($template->default, $inferred, $codebase)
                    : null,
            );
        }

        return $templates === [] || $templates === $callable->templates
            ? $callable
            : self::distinct($codebase, $callable->setTemplates($templates), $callable);
    }

    /**
     * The names of the templates and type aliases a docblock written in the source sees
     *
     * @return array<string, true>
     */
    public static function getScopeNames(Codebase $codebase, SourceAnalyzer $source): array
    {
        $names = [];
        $file_path = $source->getFilePath();
        $fq_class_name = $source->getFQCLN();
        $aliased_classes = $source->getAliasedClassesFlipped();

        while (!$source instanceof FileAnalyzer) {
            foreach ($source->getTemplateTypeMap() ?? [] as $name => $_) {
                $names[$name] = true;
            }

            $parent = $source->getSource();

            if (!$parent instanceof SourceAnalyzer) {
                break;
            }

            $source = $parent;
        }

        foreach ($codebase->file_storage_provider->get($file_path)->type_aliases as $name => $_) {
            $names[$name] = true;
        }

        foreach ($aliased_classes as $alias) {
            $names[$alias] = true;
        }

        if ($fq_class_name !== null && $codebase->classlike_storage_provider->has($fq_class_name)) {
            foreach ($codebase->classlike_storage_provider->get($fq_class_name)->type_aliases as $name => $_) {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param array<string, mixed> $names
     * @return TCallableType
     */
    public static function renameAway(
        Codebase $codebase,
        TCallable|TClosure $callable,
        array $names,
        Aliases $aliases,
    ): TCallable|TClosure {
        $renames = [];

        foreach ($callable->templates ?? [] as $template) {
            if (isset($names[$template->name])) {
                $renames[$template->name] = $template->name;
            }
        }

        if ($renames === []) {
            return $callable;
        }

        // nor the name of a class it uses, as a docblock of a namespace or importing it writes the class
        [$used, $callable_template_names, , $short_class_names] = CallableTemplateNameCollector::collect([$callable]);
        $used += $callable_template_names + $short_class_names;

        foreach ($names as $name => $_) {
            $used[$name] = true;
        }

        foreach ($renames as $name => $_) {
            // a template can't have the name of a class
            do {
                $renames[$name] = $unused = self::getUnusedName($name, $used);
                $used[$unused] = true;
            } while (self::isClassName($codebase, $unused, $aliases));
        }

        return self::rename($codebase, $callable, $renames, self::OWNER)[0];
    }

    /**
     * Whether a docblock of the namespace and imports of the aliases reads the name as a class
     */
    public static function isClassName(Codebase $codebase, string $name, Aliases $aliases): bool
    {
        return $codebase->classlikes->classOrInterfaceOrEnumExists(Type::getFQCLNFromString($name, $aliases));
    }

    /**
     * Whether types holding generic callables differ at most in the names of the templates those declare: their
     * ids are the same once the templates are numbered, and as an id abbreviates a long literal, they contain each
     * other
     */
    public static function areAlphaEquivalent(Codebase $codebase, Union $type, Union $other_type): bool
    {
        $numbered_type = $type;
        $numberer = new CallableTemplateNumberer($codebase);
        $numberer->traverse($numbered_type);

        if (!$numberer->hasNumbered()) {
            return false;
        }

        $numbered_other_type = $other_type;
        (new CallableTemplateNumberer($codebase))->traverse($numbered_other_type);

        return $numbered_type->getId() === $numbered_other_type->getId()
            && UnionTypeComparator::isContainedBy($codebase, $type, $other_type)
            && UnionTypeComparator::isContainedBy($codebase, $other_type, $type);
    }

    /**
     * The callable with its templates held rigid, under names that neither callable of the comparison uses: the
     * callable without templates of its own. The templates that none of the parameters at `$offsets` name stand
     * for their defaults or bounds, as for a call with those arguments.
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param list<int>|null $offsets the parameters a call passes, all if null
     * @return TCallableType
     */
    public static function rigid(
        Codebase $codebase,
        TCallable|TClosure $callable,
        TCallable|TClosure $other,
        ?array $offsets = null,
    ): TCallable|TClosure {
        if ($callable->templates === null) {
            return $callable;
        }

        // a rigid template of a comparison around this one keeps its name
        [$used] = CallableTemplateNameCollector::collect([$callable, $other]);
        $names = [];

        foreach ($callable->templates as $template) {
            $names[$template->name] = $unused = self::getUnusedName($template->name, $used);
            $used[$unused] = true;
        }

        [$rigid, $template_params, $defaults] = self::open($codebase, $callable, self::RIGID_OWNER, $names);

        // `key-of<T>` and `value-of<T>` name no template a call can infer
        $named = [];
        $collector = new TemplateTypeCollector();
        $params = $offsets === null
            ? $rigid->params ?? []
            : array_intersect_key($rigid->params ?? [], array_flip($offsets));

        if ($params) {
            $collector->traverseArray($params);
        }

        foreach ($collector->getTemplateTypes() as $template_type) {
            if ($template_type->defining_class === self::RIGID_OWNER) {
                $named[$template_type->param_name] = true;
            }
        }

        $fixed = new TemplateResult([], []);

        foreach ($template_params as $offset => $template_param) {
            if (!isset($named[$template_param->param_name])) {
                $fixed->lower_bounds[$template_param->param_name][self::RIGID_OWNER] = [new TemplateBound(
                    TemplateInferredTypeReplacer::replace(
                        $defaults[$offset] ?? $template_param->as,
                        $fixed,
                        $codebase,
                    ),
                )];
            }
        }

        return $fixed->lower_bounds
            ? self::expand($codebase, $rigid->replaceTemplateTypesWithArgTypes($fixed, $codebase))
            : $rigid;
    }

    /**
     * The closure of a closure literal declaring `@template`, with the templates it declares bound: its type is
     * generic, as `Closure<T>(T): T` is. A template with a lower bound (`@template T super Cat`) stands for its bound
     * instead, as a call of the closure doesn't infer it.
     *
     * @param TClosure $closure the closure as its storage types it, its templates of the owner the storage gives them
     */
    public static function bind(Codebase $codebase, TClosure $closure, FunctionLikeStorage $storage): TClosure
    {
        $owner = null;
        $templates = [];
        [$closure, $template_types, $erased] = self::eraseLowerBounded(
            $codebase,
            $closure,
            $storage->template_types ?? [],
        );

        foreach ($template_types as $name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                // not the templates of its purity, nor those generated for a conditional return type, which the
                // closure type has resolved
                if (Capabilities::isPurityType($bound) || str_starts_with($name, 'TGeneratedFromParam')) {
                    continue;
                }

                $default = $storage->template_defaults[$name] ?? null;

                if ($default !== null && $erased !== null) {
                    $default = TemplateInferredTypeReplacer::replace($default, $erased, $codebase);
                }

                $owner = $defining_class;
                $templates[] = new CallableTemplateParam($name, $bound, $default);
            }
        }

        if ($owner === null || $templates === []) {
            return $closure;
        }

        return self::rename($codebase, $closure->setTemplates($templates), [], self::OWNER, $owner)[0];
    }

    /**
     * The closure of a function: generic, as `Closure<T>(T): T` is, if the function
     * declares templates its signature can keep, else with the bounds of those templates
     *
     * @param TClosure $closure the closure with the bounds of the templates
     */
    public static function bindFunctionTemplates(
        Codebase $codebase,
        TClosure $closure,
        ?FunctionLikeStorage $storage,
    ): TClosure {
        if ($storage === null || $storage->template_types === null || $storage->template_types === []) {
            return $closure;
        }

        foreach ($storage->template_types as $template_name => $bounds) {
            foreach ($bounds as $bound) {
                // the templates of its purity, and those a call gives a value of its own
                if (Capabilities::isPurityType($bound)
                    || str_starts_with($template_name, 'TGeneratedFromParam')
                    || in_array($template_name, ['TFunctionArgCount', 'TPhpMajorVersion', 'TPhpVersionId'], true)
                ) {
                    return $closure;
                }
            }
        }

        $expand = static fn(Union $type): Union => TypeExpander::expandUnion(
            $codebase,
            $type,
            null,
            null,
            null,
            true,
            true,
        );
        $params = [];
        $types = [];

        foreach ($storage->params as $param) {
            if ($param->type) {
                $types[] = $type = $expand($param->type);
                $param = $param->setType($type);
            }

            $params[] = $param;
        }

        $return_type = $storage->return_type ? $expand($storage->return_type) : null;

        if ($return_type) {
            $types[] = $return_type;
        }

        // a type computed from the templates, as a conditional one, keeps the bounds
        if ((new ContainsTemplateExpressionVisitor())->isInAny($types)) {
            return $closure;
        }

        return self::bind(
            $codebase,
            new TClosure($params, $return_type, $closure->purity, callable_id: $closure->callable_id),
            $storage,
        );
    }

    /**
     * The closure of the function or method a callable names, with the templates it declares bound: generic, as
     * `Closure<T>(T): T` is, as no argument binds them where the closure is created
     */
    public static function bindCallableTemplates(
        Codebase $codebase,
        TClosure $closure,
        SourceAnalyzer $source,
    ): TClosure {
        if ($closure->templates !== null || $closure->callable_id === null) {
            return $closure;
        }

        if (MethodIdentifier::isValidMethodIdReference($closure->callable_id)) {
            $method_id = MethodIdentifier::wrap($closure->callable_id);

            return $codebase->methods->hasStorage($method_id)
                ? self::bind($codebase, $closure, $codebase->methods->getStorage($method_id))
                : $closure;
        }

        // the call map types a builtin without a stub, not with the templates of its storage
        return self::bindFunctionTemplates(
            $codebase,
            $closure,
            InternalCallMapHandler::inCallMap($closure->callable_id)
                && !$codebase->functions->hasStubbedFunction($closure->callable_id)
                ? null
                : $codebase->functions->findStorage($source, $closure->callable_id),
        );
    }

    /**
     * The closure of a function-like without the templates that have a lower bound: each stands for its upper bound, as
     * a call of the closure doesn't infer it. The others stay, with it replaced in their bounds.
     *
     * @template TCallableType as TCallable|TClosure
     * @param TCallableType $callable
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @return array{TCallableType, array<string, non-empty-array<string, Union>>, ?TemplateResult} the closure, the
     *     templates that stay, and what the others were replaced by
     */
    public static function eraseLowerBounded(
        Codebase $codebase,
        TCallable|TClosure $callable,
        array $template_types,
    ): array {
        $erased = null;

        foreach ($template_types as $name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                if ($codebase->type_template_lower_bounds->get($defining_class, $name) !== null) {
                    $erased ??= new TemplateResult([], []);
                    $erased->lower_bounds[$name][$defining_class] = [new TemplateBound($bound)];
                    unset($template_types[$name]);
                }
            }
        }

        if ($erased === null) {
            return [$callable, $template_types, null];
        }

        foreach ($template_types as $name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                $template_types[$name][$defining_class]
                    = TemplateInferredTypeReplacer::replace($bound, $erased, $codebase);
            }
        }

        return [self::replace($codebase, $callable, $erased), $template_types, $erased];
    }

    /**
     * A type out of the function-like of the storage: a template it declares stands for its bound, as a variable
     * it writes through a reference holds that out of a call
     */
    public static function atOwnBounds(Codebase $codebase, Union $type, FunctionLikeStorage $storage): Union
    {
        $bounds_result = new TemplateResult([], []);

        foreach ($storage->template_types ?? [] as $name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                $bounds_result->lower_bounds[$name][$defining_class] = [new TemplateBound($bound)];
            }
        }

        // a bound may be another template of the function-like (`@template U of T`)
        foreach ($bounds_result->lower_bounds as $_) {
            $type = TemplateInferredTypeReplacer::replace($type, $bounds_result, $codebase);
        }

        return $type;
    }

    /**
     * The callable as a caller knowing nothing of its templates calls it: each stands for its bound
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @return TCallableType
     */
    public static function atBounds(Codebase $codebase, TCallable|TClosure $callable): TCallable|TClosure
    {
        return $callable->templates === null
            ? $callable
            : self::instantiate($codebase, $callable, [], false) ?? $callable;
    }

    /**
     * The instance of a generic callable that a callable of the given parameters calls: its templates are
     * inferred from the parameters, in which the templates of $template_result stand for what it inferred of them,
     * else for their bounds. Null where the parameters break a bound of the callable: it can't be called so.
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param array<int, FunctionLikeParameter>|null $params by their offsets
     * @return TCallableType|null
     */
    public static function instantiateFor(
        Codebase $codebase,
        TCallable|TClosure $callable,
        ?array $params,
        ?TemplateResult $template_result = null,
    ): TCallable|TClosure|null {
        $bounds_result = null;

        if ($template_result && $template_result->template_types) {
            $bounds_result = new TemplateResult([], []);
            $bounds_result->lower_bounds = $template_result->lower_bounds;

            foreach ($template_result->template_types as $template_name => $bounds) {
                foreach ($bounds as $defining_class => $bound) {
                    $bounds_result->lower_bounds[$template_name][$defining_class] ??= [new TemplateBound($bound)];
                }
            }
        }

        $arg_types = [];

        foreach ($params ?? [] as $offset => $param) {
            if ($param->type) {
                $arg_types[$offset] = $bounds_result
                    ? TemplateInferredTypeReplacer::replace($param->type, $bounds_result, $codebase)
                    : $param->type;
            }
        }

        return self::instantiate($codebase, $callable, $arg_types);
    }

    /**
     * The callable that a call with arguments of the given types calls: its templates inferred from the
     * arguments, else their defaults, else their bounds. Null if an inferred type is outside a bound.
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param array<int, ?Union> $arg_types by the offset of the parameter
     * @param bool $use_defaults whether a template no argument infers stands for its default, not its bound
     * @return TCallableType|null
     */
    public static function instantiate(
        Codebase $codebase,
        TCallable|TClosure $callable,
        array $arg_types,
        bool $use_defaults = true,
    ): TCallable|TClosure|null {
        [$opened, $template_params, $defaults] = self::open($codebase, $callable, self::OPEN_OWNER);

        $template_types = [];

        foreach ($template_params as $template_param) {
            $template_types[$template_param->param_name][self::OPEN_OWNER] = $template_param->as;
        }

        $template_result = new TemplateResult($template_types, []);

        foreach ($arg_types as $offset => $arg_type) {
            // a value read out of a construction (`` `_0 ``), as a callback's parameter receives it, is what it holds;
            // a construction given keeps its type variables
            if ($arg_type !== null) {
                $arg_types[$offset] = $arg_type = TypeVariableResolver::resolveTopLevel($arg_type, $codebase);
            }

            $param = self::getParamAt($opened->params ?? [], $offset);

            if ($param === null || $param->type === null || $arg_type === null) {
                continue;
            }

            TemplateStandinTypeReplacer::fillTemplateResult(
                $param->type,
                $template_result,
                $codebase,
                null,
                $arg_type,
                $offset,
            );
        }

        $inferred = new TemplateResult([], []);

        foreach ($template_params as $offset => $template_param) {
            $lower_bounds = $template_result->lower_bounds[$template_param->param_name][self::OPEN_OWNER] ?? null;

            if ($lower_bounds !== null) {
                $type = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($lower_bounds, $codebase);

                if (!UnionTypeComparator::isContainedBy(
                    $codebase,
                    $type,
                    TemplateInferredTypeReplacer::replace($template_param->as, $inferred, $codebase),
                )) {
                    return null;
                }
            } else {
                $type = TemplateInferredTypeReplacer::replace(
                    $use_defaults ? $defaults[$offset] ?? $template_param->as : $template_param->as,
                    $inferred,
                    $codebase,
                );
            }

            $inferred->lower_bounds[$template_param->param_name][self::OPEN_OWNER] = [new TemplateBound($type)];
        }

        $instance = self::expand($codebase, self::replace($codebase, $opened, $inferred));
        // an argument the inference left out of a bound is no argument of the instance
        foreach ($arg_types as $offset => $arg_type) {
            $param = self::getParamAt($instance->params ?? [], $offset);

            if ($arg_type !== null
                && $param?->type !== null
                && !UnionTypeComparator::isContainedBy($codebase, $arg_type, $param->type)
            ) {
                return null;
            }
        }

        return $instance;
    }

    /**
     * The callable with the types of its signature expanded: `key-of<T>` of the type inferred for `T` is its keys
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @return TCallableType
     */
    private static function expand(Codebase $codebase, TCallable|TClosure $callable): TCallable|TClosure
    {
        $params = null;

        foreach ($callable->params ?? [] as $param) {
            $params[] = $param->type
                ? $param->setType(TypeExpander::expandUnion($codebase, $param->type, null, null, null))
                : $param;
        }

        return $callable->replace(
            $params ?? $callable->params,
            $callable->return_type
                ? TypeExpander::expandUnion($codebase, $callable->return_type, null, null, null)
                : null,
        );
    }

    /**
     * The parameter that takes the argument at `$offset`: past the parameters written, a variadic last one
     *
     * @param list<FunctionLikeParameter> $params
     * @psalm-capabilities read-props
     */
    public static function getParamAt(array $params, int $offset): ?FunctionLikeParameter
    {
        $last_param = $params[count($params) - 1] ?? null;

        return $params[$offset] ?? ($last_param?->is_variadic ? $last_param : null);
    }

    /**
     * The callable with the templates it declares renamed by `$names` and made templates of `$owner`, and those
     * templates. An occurrence of a template takes the bound of its declaration. Those of a closure literal are of
     * the owner `$from_owner` its storage gives them.
     *
     * The templates are substituted as any are, so a callable in the signature that declares a template of the same
     * name hides it ({@see TemplateInferredTypeReplacer::replace()}).
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param array<string, string> $names the new names, by the names renamed
     * @return array{TCallableType, list<TTemplateParam>}
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function rename(
        ?Codebase $codebase,
        TCallable|TClosure $callable,
        array $names,
        string $owner,
        string $from_owner = self::OWNER,
    ): array {
        $result = new TemplateResult([], []);
        $templates = [];
        $template_params = [];

        // a bound or default may use the templates declared before it
        foreach ($callable->templates ?? [] as $template) {
            $as = TemplateInferredTypeReplacer::replace($template->as, $result, $codebase);
            $template_param = new TTemplateParam(
                $names[$template->name] ?? $template->name,
                $as,
                $owner,
                [],
                $callable->from_docblock,
            );
            $result->lower_bounds[$template->name][$from_owner] = [new TemplateBound(new Union([$template_param]))];
            $templates[] = new CallableTemplateParam(
                $template_param->param_name,
                $as,
                $template->default
                    ? TemplateInferredTypeReplacer::replace($template->default, $result, $codebase)
                    : null,
            );
            $template_params[] = $template_param;
        }

        return [
            self::replace($codebase, $callable->setTemplates(null), $result)->setTemplates($templates ?: null),
            $template_params,
        ];
    }

    /**
     * The callable with the templates of the result replaced, also in the types it writes to references, which its
     * caller reads
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @return TCallableType
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    private static function replace(
        ?Codebase $codebase,
        TCallable|TClosure $callable,
        TemplateResult $result,
    ): TCallable|TClosure {
        $callable = $callable->replaceTemplateTypesWithArgTypes($result, $codebase);
        $params = null;

        foreach ($callable->params ?? [] as $param) {
            $params[] = $param->out_type
                ? $param->setOutType(TemplateInferredTypeReplacer::replace($param->out_type, $result, $codebase))
                : $param;
        }

        return $params === null ? $callable : $callable->replace($params, $callable->return_type);
    }

    /**
     * @param array<string, true> $used
     * @psalm-pure
     */
    private static function getUnusedName(string $name, array $used): string
    {
        $unused = $name;

        for ($i = 2; isset($used[$unused]); $i++) {
            $unused = $name . $i;
        }

        return $unused;
    }
}
