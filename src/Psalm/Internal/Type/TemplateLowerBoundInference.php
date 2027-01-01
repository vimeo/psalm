<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\TypeTemplateLowerBounds;
use Psalm\Internal\Type\Comparator\LowerBoundProof;
use Psalm\Issue\InvalidArgument;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function count;
use function str_ends_with;
use function str_starts_with;
use function strtolower;

/**
 * How a call or `new` infers the templates that have a lower bound (`@template T super Cat`). The templates of the
 * class are bound before those of the method, whose lower bounds may name them (`@template U super T`).
 *
 * @internal
 */
final class TemplateLowerBoundInference
{
    /**
     * The template result with each template that has a lower bound bound as the call infers it from the arguments so
     * far, for the types the arguments get from the call before it is checked: those they are checked against, a
     * closure's parameters, and what a by-reference parameter is left as. The template result is returned unchanged
     * when no template has a lower bound.
     *
     * @param bool $with_unbound whether a template the arguments gave nothing yet takes its default or lower bound, as
     *     for what a by-reference parameter is left as; else it stands for its bound, which a closure's parameter or
     *     what the argument passes restricts
     * @param array<string, Union> $defaults the defaults such a template takes
     * @param bool $of_callable whether the templates are those of a callable given as an argument. No call checks the
     *     type an invariant parameter pins them to (`Box<int>` for `Box<T>`), so it is joined with the lower bound
     *     too: the callable then doesn't fit.
     */
    public static function preview(
        Codebase $codebase,
        TemplateResult $template_result,
        ?string $method_id,
        bool $with_unbound = false,
        array $defaults = [],
        bool $of_callable = false,
    ): TemplateResult {
        $lower_bounds = self::getLowerBounds($codebase, $template_result, $method_id);

        if ($lower_bounds === []) {
            return $template_result;
        }

        $joined = clone $template_result;

        foreach ($lower_bounds as [$template_name, $defining_id, $lower_bound]) {
            $bounds = $template_result->lower_bounds[$template_name][$defining_id] ?? [];

            if (!$with_unbound && $bounds === []) {
                continue;
            }

            if (isset($defaults[$template_name])
                && TemplateDefaults::isUninferred($template_result, $template_name, $defining_id)
            ) {
                $type = TemplateDefaults::resolve($defaults[$template_name], $joined, $codebase);
            } else {
                $lower_bound = TemplateInferredTypeReplacer::replace($lower_bound, $joined, $codebase);
                $type = self::bind($codebase, $lower_bound, $bounds, false);

                if ($type === null && $of_callable && $bounds !== []) {
                    $type = self::join(
                        $codebase,
                        TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($bounds, $codebase),
                        $lower_bound,
                    );
                }
            }

            if ($type !== null) {
                $joined->lower_bounds[$template_name][$defining_id] = [new TemplateBound($type)];
            }
        }

        return $joined;
    }

    /**
     * Infers the templates of the call that have a lower bound: those of the called function-like, and those of the
     * class for a static call that names it. Those of a new object are bound here for the lower bounds of the
     * constructor's templates only: NewAnalyzer infers them.
     */
    public static function infer(
        StatementsAnalyzer $statements_analyzer,
        TemplateResult $template_result,
        CodeLocation $code_location,
        ?string $function_id,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $lower_bounds = self::getLowerBounds($codebase, $template_result, $function_id);

        if ($lower_bounds === []) {
            return;
        }

        $is_constructor = $function_id !== null && str_ends_with(strtolower($function_id), '::__construct');
        $bindings = $is_constructor ? self::bindConstructed($codebase, $template_result) : $template_result;

        foreach ($lower_bounds as [$template_name, $defining_id, $lower_bound]) {
            if ($is_constructor && !str_starts_with($defining_id, 'fn-')) {
                continue;
            }

            $upper_bound = $template_result->upper_bounds[$template_name][$defining_id] ?? null;
            $type = self::inferTemplate(
                $statements_analyzer,
                TemplateInferredTypeReplacer::replace($lower_bound, $bindings, $codebase),
                $template_result->lower_bounds[$template_name][$defining_id] ?? [],
                $upper_bound === null ? [] : [$upper_bound],
                false,
                $template_name,
                $code_location,
                $function_id,
            );

            if ($type !== null) {
                $bound = [new TemplateBound($type)];
                $template_result->lower_bounds[$template_name][$defining_id] = $bound;
                $bindings->lower_bounds[$template_name][$defining_id] = $bound;
            }
        }

        // a default naming a template the call joined with its lower bound takes the joined type
        foreach ($template_result->template_types as $template_name => $type_map) {
            foreach ($type_map as $defining_id => $_) {
                $bounds = $template_result->lower_bounds[$template_name][$defining_id] ?? [];
                $default = count($bounds) === 1 ? $bounds[0]->default : null;

                if ($default !== null) {
                    $template_result->lower_bounds[$template_name][$defining_id] = [TemplateDefaults::createBound(
                        $default,
                        $template_result,
                        $template_result->template_types,
                        $codebase,
                    )];
                }
            }
        }
    }

    /**
     * The template result of a constructor call with the templates of the new object, and those of its parents it
     * stands for, joined with their lower bounds
     */
    private static function bindConstructed(Codebase $codebase, TemplateResult $template_result): TemplateResult
    {
        $bindings = clone $template_result;
        $class_name = $template_result->constructed_class;

        if ($class_name === null || !$codebase->classlike_storage_provider->has($class_name)) {
            return $bindings;
        }

        $storage = $codebase->classlike_storage_provider->get($class_name);

        foreach ($storage->details?->type_template_lower_bounds ?? [] as $template_name => $_) {
            $lower_bound = $codebase->type_template_lower_bounds->getForClass(
                $storage->name,
                $template_name,
                $storage,
            );

            if ($lower_bound === null) {
                continue;
            }

            $templates = NewAnalyzer::getTemplatesGivenTo(
                $storage->name,
                $template_name,
                $storage->template_extended_params,
            );

            foreach ($templates as [$class, $name]) {
                $type = self::bind($codebase, $lower_bound, $template_result->lower_bounds[$name][$class] ?? [], false);

                if ($type !== null) {
                    $bindings->lower_bounds[$name][$class] = [new TemplateBound($type)];
                }
            }
        }

        return $bindings;
    }

    /**
     * The templates of the call that have a lower bound, those of a class first, and the lower bounds as the call
     * sees them
     *
     * @return list<array{string, string, Union}> the name of the template, what defines it, and its lower bound
     */
    private static function getLowerBounds(
        Codebase $codebase,
        TemplateResult $template_result,
        ?string $method_id,
    ): array {
        if ($codebase->type_template_lower_bounds->isEmpty()) {
            return [];
        }

        $of_class = [];
        $of_function = [];

        foreach ($template_result->template_types as $template_name => $type_map) {
            foreach ($type_map as $defining_id => $_) {
                $lower_bound = $codebase->type_template_lower_bounds->get($defining_id, $template_name);

                if ($lower_bound === null) {
                    continue;
                }

                $entry = [
                    $template_name,
                    $defining_id,
                    TypeTemplateLowerBounds::resolveFor($codebase, $lower_bound, $method_id),
                ];

                if (str_starts_with($defining_id, 'fn-')) {
                    $of_function[] = $entry;
                } else {
                    $of_class[] = $entry;
                }
            }
        }

        return [...$of_class, ...$of_function];
    }

    /**
     * Hack's rule, how a call or `new` infers a template with a lower bound: the lower bound is one more type the
     * template takes, so the template is the join of the lower bound and what the arguments give it (`keep(1)` is
     * `1|Cat`), or the lower bound alone when they give nothing. The join keeps both unless one contains the other (an
     * int is no float, a `list<int>` no `list<float>`). The type an invariant argument pins the template to (`Box<T>`
     * given a `Box<int>`), and each type restricting it from above, must contain the lower bound instead: reported at
     * the call.
     *
     * @param list<TemplateBound> $bounds what the call gives the template
     * @param list<TemplateBound> $upper_bounds what restricts it from above
     * @return ?Union what the call infers for the template, null to leave it to its bounds: those of a pinned
     *     template, or its default when it applies
     */
    public static function inferTemplate(
        StatementsAnalyzer $statements_analyzer,
        Union $lower_bound,
        array $bounds,
        array $upper_bounds,
        bool $default_applies,
        string $template_name,
        CodeLocation $code_location,
        ?string $function_id,
    ): ?Union {
        foreach ($bounds as $bound) {
            if ($bound->equality_bound_classlike !== null) {
                $upper_bounds[] = $bound;
            }
        }

        foreach ($upper_bounds as $upper_bound) {
            if (!self::checkUpperBound(
                $statements_analyzer,
                $upper_bound->type,
                $template_name,
                $lower_bound,
                $code_location,
                $function_id,
            )) {
                return null;
            }
        }

        return self::bind($statements_analyzer->getCodebase(), $lower_bound, $bounds, $default_applies);
    }

    /**
     * What a call infers for a template with a lower bound by Hack's rule, without the checks of
     * {@see self::inferTemplate()}: the join of the lower bound and what the arguments give the template, else the
     * lower bound, else (null) the bounds the template is left to: the type an invariant argument pins it to, or its
     * default when it applies
     *
     * @param list<TemplateBound> $bounds what the call gives the template
     */
    private static function bind(Codebase $codebase, Union $lower_bound, array $bounds, bool $default_applies): ?Union
    {
        $argument_bounds = [];

        foreach ($bounds as $bound) {
            if ($bound->equality_bound_classlike !== null) {
                return null;
            }

            if ($bound->default !== null) {
                // the default contains the lower bound, as checked where it is declared
                $default_applies = true;
            } elseif (!$bound->from_constraint_fallback || !$bound->from_template_free_argument) {
                // a bare `callable` given for a `callable(): T` may give any type the upper bound allows
                $argument_bounds[] = $bound;
            }
        }

        if ($argument_bounds === []) {
            return $default_applies ? null : $lower_bound;
        }

        return self::join(
            $codebase,
            TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($argument_bounds, $codebase),
            $lower_bound,
        );
    }

    /**
     * The join of what the arguments give a template and its lower bound: both, unless one contains the other
     */
    private static function join(Codebase $codebase, Union $inferred, Union $lower_bound): Union
    {
        if (LowerBoundProof::isContainedBy($codebase, $inferred, $lower_bound)) {
            return $lower_bound;
        }

        if (LowerBoundProof::isContainedBy($codebase, $lower_bound, $inferred)) {
            return $inferred;
        }

        return Type::combineUnionTypes($inferred, $lower_bound, $codebase);
    }

    /**
     * A type restricting a template from above must contain its lower bound. If the upper bound is a type variable (a
     * `Box` created without type arguments), the lower bound is added to its lower bounds: the callee may write such a
     * value to it.
     */
    private static function checkUpperBound(
        StatementsAnalyzer $statements_analyzer,
        Union $upper_bound,
        string $template_name,
        Union $lower_bound,
        CodeLocation $code_location,
        ?string $function_id,
    ): bool {
        $type_variable_bounds = [];

        foreach ($upper_bound->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTypeVariable) {
                $type_variable_bounds[] = [$atomic_type->name, new TemplateBound($lower_bound)];
            }
        }

        if ($type_variable_bounds !== []) {
            $statements_analyzer->type_variable_tracker->addBounds(
                $type_variable_bounds,
                [],
                $code_location,
                $statements_analyzer->getSuppressedIssues(),
            );

            return true;
        }

        if (LowerBoundProof::isContainedBy($statements_analyzer->getCodebase(), $lower_bound, $upper_bound)) {
            return true;
        }

        IssueBuffer::maybeAdd(
            new InvalidArgument(
                'Incompatible types found for ' . $template_name . ' (' . $upper_bound->getId()
                    . ' does not contain its lower bound ' . $lower_bound->getId() . ')',
                $code_location,
                $function_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return false;
    }
}
