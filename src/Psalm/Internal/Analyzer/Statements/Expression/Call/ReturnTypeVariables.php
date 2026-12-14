<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function count;
use function implode;
use function min;
use function str_starts_with;

/**
 * @internal
 */
final class ReturnTypeVariables
{
    /**
     * A template of the called function-like that its arguments only bind from below may be any wider type: as an
     * invariant type argument of the object it returns (`Collection<R>`), it stays open to widening, as the templates
     * of a `new` do. As for them, an argument that nothing can constrain later is pinned, and so is a template the
     * call also gives out in another type (`Pair<R, list<R>>`, `@param-out R`, `@psalm-self-out self<R>`), which
     * widening would not reach.
     *
     * @param FunctionLikeStorage|MethodIdentifier $callee what declares the parameters
     */
    public static function open(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        FunctionLikeStorage|MethodIdentifier $callee,
        Union $return_type,
        TemplateResult $template_result,
    ): Union {
        $codebase = $statements_analyzer->getCodebase();
        $atomic_types = [];
        $opened = false;

        foreach ($return_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TGenericObject
                && $codebase->classlike_storage_provider->has($atomic_type->value)
            ) {
                $storage = $codebase->classlike_storage_provider->get($atomic_type->value);
                $template_names = array_keys($storage->template_types ?? []);
                $type_params = $atomic_type->type_params;
                $types_of_the_object = $atomic_type->type_params;

                foreach ($atomic_type->extra_types as $extra_type) {
                    $types_of_the_object[] = new Union([$extra_type]);
                }

                foreach ($type_params as $offset => $type_param) {
                    $template = $type_param->isSingleAtomic() ? $type_param->getSingleAtomic() : null;

                    if ($template instanceof TTemplateParam
                        && !$template->extra_types
                        && str_starts_with($template->defining_class, 'fn-')
                        && isset($template_result->lower_bounds[$template->param_name][$template->defining_class])
                        && isset($template_names[$offset])
                        && $storage->getTemplateVariance($offset) === TemplateVariance::Invariant
                        && $atomic_type->getProjection($offset) === null
                        && !self::isPartOfAnother($template, $types_of_the_object)
                        && !isset(
                            NewAnalyzer::getUnconstrainableTemplates($codebase, $storage)[$template_names[$offset]],
                        )
                    ) {
                        $type_variable = self::getTypeVariable(
                            $statements_analyzer,
                            $stmt,
                            $callee,
                            $template,
                            $template_result,
                        );

                        if ($type_variable) {
                            $type_params[$offset] = $type_variable;
                            $opened = true;
                        }
                    }
                }

                $atomic_type = $atomic_type->setTypeParams($type_params);
            }

            $atomic_types[] = $atomic_type;
        }

        return $opened ? $return_type->getBuilder()->setTypes($atomic_types)->freeze() : $return_type;
    }

    /**
     * @param array<Union> $types
     * @psalm-pure
     */
    private static function isPartOfAnother(TTemplateParam $template, array $types): bool
    {
        foreach ($types as $type) {
            if ($type->isSingleAtomic() && $type->getSingleAtomic() instanceof TTemplateParam) {
                continue;
            }

            foreach ($type->getTemplateTypes() as $named_template) {
                if ($named_template->param_name === $template->param_name
                    && $named_template->defining_class === $template->defining_class
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function getTypeVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        FunctionLikeStorage|MethodIdentifier $callee,
        TTemplateParam $template,
        TemplateResult $template_result,
    ): ?Union {
        if (Capabilities::isPurityType($template->as)) {
            return null;
        }

        $bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class];

        foreach ($bounds as $bound) {
            // an invariant argument (`Box<R>`) pins the template, and one that didn't bind it says nothing about it
            if ($bound->arg_offset === null
                || $bound->equality_bound_classlike !== null
                || $bound->from_constraint_fallback
            ) {
                return null;
            }
        }

        $codebase = $statements_analyzer->getCodebase();
        $inferred_type = TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($bounds, $codebase);

        if ($inferred_type->hasMixed() || $inferred_type->isNever()) {
            return null;
        }

        $params = $callee instanceof MethodIdentifier
            ? $codebase->methods->getMethodParams($callee, $statements_analyzer)
            : $callee->params;

        $args = $stmt instanceof PhpParser\Node\Expr\CallLike ? $stmt->getArgs() : [];

        // what the callbacks of an unpacked argument take is not known
        foreach ($args as $offset => $arg) {
            if ($arg->unpack && self::isPartOfAnother($template, array_filter(array_map(
                static fn(FunctionLikeParameter $param): ?Union => $param->type,
                array_slice($params, min($offset, count($params) - 1)),
            )))) {
                return null;
            }
        }

        // `class-string<R>` names the type exactly
        if (NewAnalyzer::isTemplateBoundThroughClassString(
            $params,
            [[$template->defining_class, $template->param_name]],
        )) {
            return null;
        }

        $out_types = array_map(static fn(FunctionLikeParameter $param): ?Union => $param->out_type, $params);

        if ($callee instanceof MethodIdentifier) {
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($callee) ?? $callee;

            if ($codebase->methods->hasStorage($declaring_method_id)) {
                $out_types[] = $codebase->methods->getStorage($declaring_method_id)->self_out_type;
            }
        }

        foreach ($out_types as $out_type) {
            foreach ($out_type?->getTemplateTypes() ?? [] as $out_template) {
                if ($out_template->param_name === $template->param_name
                    && $out_template->defining_class === $template->defining_class
                ) {
                    return null;
                }
            }
        }

        $template_result = MethodCallReturnTypeFetcher::withCallerStaticResolved($template_result);
        $arg_bounds = TemplateStandinTypeReplacer::getMostSpecificBounds(
            $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? $bounds,
            $codebase,
        );
        $arg_upper_bound = self::getUpperBound($statements_analyzer, $args, $params, $template, $template_result);
        $constraint = TemplateInferredTypeReplacer::replace($template->as, $template_result, $codebase);

        // the class of the object may accept more than the template does (`Collection<object>` for an `R of Animal`)
        if (!$arg_upper_bound && !$constraint->isMixed() && !$template->as->hasTemplate()) {
            $arg_upper_bound = new TemplateBound($constraint);
        }

        // a call made on each type of a union, or analyzed again in a loop, gives the same variable for the same
        // types: a new one each time would add a type to the union it is called on (`$query = $query->map(...)`)
        $bound_ids = array_map(static fn(TemplateBound $bound): string => $bound->type->getId(), $arg_bounds);
        $key = $stmt->getStartFilePos() . ':' . $stmt->getEndFilePos()
            . ':' . $template->defining_class . ':' . $template->param_name
            . ':' . implode('&', $bound_ids)
            . ':' . ($arg_upper_bound?->type->getId() ?? '') . ':' . $constraint->getId();

        return $statements_analyzer->type_variable_tracker->call_variables[$key] ??= NewAnalyzer::mintTypeVariable(
            $statements_analyzer,
            $stmt,
            $arg_bounds,
            $arg_upper_bound,
            $constraint,
            bound_through_class_string: false,
            from_call: true,
        );
    }

    /**
     * What the arguments let the template take at most. The parameter of a closure was narrowed to what the other
     * arguments bound the template to, which doesn't limit it: `fn(Animal $a)` still takes any `Animal` after a `Dog`.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $params
     */
    private static function getUpperBound(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $params,
        TTemplateParam $template,
        TemplateResult $template_result,
    ): ?TemplateBound {
        $codebase = $statements_analyzer->getCodebase();
        $template_result = clone $template_result;
        $template_result->upper_bounds = [];

        foreach ($args as $offset => $arg) {
            $param_type = ByRefArgumentAnalyzer::getParam($params, $arg, $offset)?->type;
            $arg_type = $statements_analyzer->node_data->getType($arg->value);

            if (!$param_type || !$arg_type) {
                continue;
            }

            $declared_types = [];

            foreach ($arg_type->getAtomicTypes() as $atomic_type) {
                if (($atomic_type instanceof TClosure || $atomic_type instanceof TCallable)
                    && $atomic_type->params !== null
                ) {
                    $atomic_type = $atomic_type->replace(array_map(
                        static fn(FunctionLikeParameter $param): FunctionLikeParameter
                            => $param->type_inferred && $param->signature_type
                                ? $param->setType($param->signature_type)
                                : $param,
                        $atomic_type->params,
                    ), $atomic_type->return_type);
                }

                $declared_types[] = $atomic_type;
            }

            TemplateStandinTypeReplacer::fillTemplateResult(
                $param_type,
                $template_result,
                $codebase,
                $statements_analyzer,
                $arg_type->getBuilder()->setTypes($declared_types)->freeze(),
                $offset,
                replace: false,
            );
        }

        return $template_result->upper_bounds[$template->param_name][$template->defining_class] ?? null;
    }
}
