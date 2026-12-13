<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_keys;
use function str_starts_with;

/**
 * @internal
 */
final class ReturnTypeVariables
{
    /**
     * A template of the called function-like that its arguments only bind from below may be any wider type: in an
     * invariant type argument of the object it returns (`Collection<R>`), it stays open to widening, as the templates
     * of a `new` do. As for them, an argument that nothing can constrain later is pinned.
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
        $type_variables = [];
        $atomic_types = [];
        $opened = false;

        foreach ($return_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TGenericObject
                && $codebase->classlike_storage_provider->has($atomic_type->value)
            ) {
                $storage = $codebase->classlike_storage_provider->get($atomic_type->value);
                $template_names = array_keys($storage->template_types ?? []);
                $type_params = [];

                foreach ($atomic_type->type_params as $offset => $type_param) {
                    if ($storage->getTemplateVariance($offset) === TemplateVariance::Invariant
                        && $atomic_type->getProjection($offset) === null
                        && isset($template_names[$offset])
                        && ($templates = $type_param->getTemplateTypes())
                        && !isset(
                            NewAnalyzer::getUnconstrainableTemplates($codebase, $storage)[$template_names[$offset]],
                        )
                    ) {
                        $param_variables = [];

                        foreach ($templates as $template) {
                            $type_variable = $type_variables[$template->param_name][$template->defining_class]
                                ??= self::getTypeVariable(
                                    $statements_analyzer,
                                    $stmt,
                                    $callee,
                                    $template,
                                    $template_result,
                                ) ?? false;

                            if ($type_variable) {
                                $param_variables[$template->param_name][$template->defining_class] = $type_variable;
                            }
                        }

                        if ($param_variables) {
                            $type_param = TemplateInferredTypeReplacer::replace(
                                $type_param,
                                new TemplateResult([], $param_variables),
                                $codebase,
                            );
                            $opened = true;
                        }
                    }

                    $type_params[] = $type_param;
                }

                $atomic_type = $atomic_type->setTypeParams($type_params);
            }

            $atomic_types[] = $atomic_type;
        }

        return $opened ? $return_type->getBuilder()->setTypes($atomic_types)->freeze() : $return_type;
    }

    private static function getTypeVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        FunctionLikeStorage|MethodIdentifier $callee,
        TTemplateParam $template,
        TemplateResult $template_result,
    ): ?Union {
        $bounds = $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? [];

        if (!$bounds
            || !str_starts_with($template->defining_class, 'fn-')
            || Capabilities::isPurityType($template->as)
        ) {
            return null;
        }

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

        // `class-string<R>` names the type exactly
        if (NewAnalyzer::isTemplateBoundThroughClassString($params, $template->param_name)) {
            return null;
        }

        $template_result = MethodCallReturnTypeFetcher::withCallerStaticResolved($template_result);

        return NewAnalyzer::mintTypeVariable(
            $statements_analyzer,
            $stmt,
            TemplateStandinTypeReplacer::getMostSpecificBounds(
                $template_result->lower_bounds[$template->param_name][$template->defining_class] ?? $bounds,
                $codebase,
            ),
            $template_result->upper_bounds[$template->param_name][$template->defining_class] ?? null,
            TemplateInferredTypeReplacer::replace($template->as, $template_result, $codebase),
            false,
        );
    }
}
