<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\Codebase;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\CallableTemplateNameCollector;
use Psalm\Internal\TypeVisitor\CallableTemplateNumberer;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\CallableTemplateParam;
use Psalm\Type\Union;

use function array_flip;
use function array_intersect_key;
use function assert;
use function count;
use function serialize;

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
     * A key that types share if they differ at most in the names of the templates their callables declare: the id
     * of the type with those templates numbered, and the literal strings an id abbreviates
     */
    public static function getAlphaKey(Codebase $codebase, Union $type): string
    {
        $numberer = new CallableTemplateNumberer($codebase);
        $numberer->traverse($type);

        return serialize([$type->getId(), $numberer->getLiteralStrings()]);
    }

    /**
     * The callable with its templates held rigid, under names that neither callable of the comparison uses: the
     * callable without templates of its own. If the other callable is generic too, the templates that none of the
     * parameters at `$offsets` name stand for their defaults or bounds, as for a call with those arguments,
     * which the other callable's templates are inferred for.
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

        if ($other->templates === null) {
            return $rigid;
        }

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

        return $fixed->lower_bounds ? $rigid->replaceTemplateTypesWithArgTypes($fixed, $codebase) : $rigid;
    }

    /**
     * The closure of a closure literal declaring `@template`, with the templates it declares bound: its type is
     * generic, as `Closure<T>(T): T` is
     *
     * @param TClosure $closure the closure as its storage types it, its templates of the owner the storage gives them
     */
    public static function bind(Codebase $codebase, TClosure $closure, FunctionLikeStorage $storage): TClosure
    {
        $owner = null;
        $templates = [];

        foreach ($storage->template_types ?? [] as $name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                // not the templates of its purity
                if (Capabilities::isPurityType($bound)) {
                    continue;
                }

                $owner = $defining_class;
                $templates[] = new CallableTemplateParam($name, $bound, $storage->template_defaults[$name] ?? null);
            }
        }

        if ($owner === null || $templates === []) {
            return $closure;
        }

        return self::rename($codebase, $closure->setTemplates($templates), [], self::OWNER, $owner)[0];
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
     * else for their bounds. Where the parameters break a bound of the callable, its templates stand for their
     * defaults or bounds, for the comparison of the instance to report the mismatch.
     *
     * @template TCallableType of TCallable|TClosure
     * @param TCallableType $callable
     * @param array<int, FunctionLikeParameter>|null $params by their offsets
     * @return TCallableType
     */
    public static function instantiateFor(
        Codebase $codebase,
        TCallable|TClosure $callable,
        ?array $params,
        ?TemplateResult $template_result = null,
    ): TCallable|TClosure {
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

        $instance = self::instantiate($codebase, $callable, $arg_types) ?? self::instantiate($codebase, $callable, []);
        assert($instance !== null);

        return $instance;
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

        $instance = $opened->replaceTemplateTypesWithArgTypes($inferred, $codebase);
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
            $callable->setTemplates(null)
                ->replaceTemplateTypesWithArgTypes($result, $codebase)
                ->setTemplates($templates ?: null),
            $template_params,
        ];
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
