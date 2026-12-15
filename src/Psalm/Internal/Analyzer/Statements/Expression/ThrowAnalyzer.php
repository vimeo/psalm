<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Scope\TryScope;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\InvalidThrow;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_pop;
use function strtolower;

/**
 * @internal
 */
final class ThrowAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Throw_ $stmt,
        Context $context,
    ): bool {
        $context->inside_throw = true;
        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
            $context->has_returned = true;
            return false;
        }
        $context->inside_throw = false;
        $context->has_returned = true;

        $thrown_type = $statements_analyzer->node_data->getType($stmt->expr);

        // an exception a catch of a closure may not take ends the call like a return (see ReturnAnalyzer)
        if (!self::addThrowToTries($statements_analyzer->getCodebase(), $context, $thrown_type)) {
            ClosureAnalyzer::addCapturedByRefTypesAtExit($statements_analyzer, $context);
        }

        if ($context->finally_scope) {
            foreach ($context->vars_in_scope as $var_id => $type) {
                if (isset($context->finally_scope->vars_in_scope[$var_id])) {
                    $context->finally_scope->vars_in_scope[$var_id] = Type::combineUnionTypes(
                        $context->finally_scope->vars_in_scope[$var_id],
                        $type,
                        $statements_analyzer->getCodebase(),
                    );
                } else {
                    $context->finally_scope->vars_in_scope[$var_id] = $type->setPossiblyUndefined(true, true);
                }
            }
        }

        if ($context->check_classes
            && ($throw_type = $statements_analyzer->node_data->getType($stmt->expr))
            && !$throw_type->hasMixed()
        ) {
            $exception_type = new Union([new TNamedObject('Exception'), new TNamedObject('Throwable')]);

            $file_analyzer = $statements_analyzer->getFileAnalyzer();
            $codebase = $statements_analyzer->getCodebase();

            foreach ($throw_type->getAtomicTypes() as $throw_type_part) {
                // a class that does not exist is reported where it is named, and may well be a Throwable
                if ($throw_type_part instanceof TNamedObject
                    && !$codebase->classlikes->classOrInterfaceOrEnumExists($throw_type_part->value, null, $context)
                ) {
                    continue;
                }

                $throw_type_candidate = new Union([$throw_type_part]);

                if (!UnionTypeComparator::isContainedBy($codebase, $throw_type_candidate, $exception_type)) {
                    if (IssueBuffer::accepts(
                        new InvalidThrow(
                            'Cannot throw ' . $throw_type_part
                                . ' as it does not extend Exception or implement Throwable',
                            new CodeLocation($file_analyzer, $stmt),
                            (string) $throw_type_part,
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    )) {
                        return false;
                    }
                } elseif (!$context->isSuppressingExceptions($statements_analyzer)) {
                    $codelocation = new CodeLocation($file_analyzer, $stmt);
                    $hash = $codelocation->getHash();
                    $throw_atomic_types = [];

                    foreach ($throw_type->getAtomicTypes() as $throw_atomic_type) {
                        $throw_atomic_types[] = [$throw_atomic_type, []];
                    }

                    // a value of a template type is thrown as what its bound is
                    while (($throw_atomic = array_pop($throw_atomic_types)) !== null) {
                        [$throw_atomic_type, $templates] = $throw_atomic;

                        if ($throw_atomic_type instanceof TTemplateParam) {
                            $templates[] = [$throw_atomic_type->param_name, $throw_atomic_type->defining_class];

                            foreach ($throw_atomic_type->as->getAtomicTypes() as $bound_atomic_type) {
                                $throw_atomic_types[] = [$bound_atomic_type, $templates];
                            }
                        } elseif ($throw_atomic_type instanceof TNamedObject) {
                            $context->possibly_thrown_exceptions[$throw_atomic_type->value][$hash] = $codelocation;

                            foreach ($templates as [$template_name, $defining_entity]) {
                                $statements_analyzer->markThrownAsTemplate(
                                    $hash,
                                    $throw_atomic_type->value,
                                    $template_name,
                                    $defining_entity,
                                );
                            }
                        }
                    }
                }
            }
        }

        $statements_analyzer->node_data->setType($stmt, Type::getNever());

        return true;
    }

    /**
     * A branch that throws never joins the rest of the try body, but the catches that can take the exception, and the
     * code after the try where they go on, can still see what it assigned
     *
     * @param ?Union $thrown_type null when it is not known, as for a call that never returns
     * @return bool whether the catches take every exception of the thrown type
     */
    public static function addThrowToTries(Codebase $codebase, Context $context, ?Union $thrown_type): bool
    {
        $context->try_scope?->addChanges($context->parent_remove_vars);

        $catch_classes = [];
        $left_try_scopes = [];
        $var_ids_changed_before_catch = [];

        // an exception the catches of a try may not take reaches the ones around it
        for ($try_scope = $context->try_scope; $try_scope !== null; $try_scope = $try_scope->outer) {
            $var_ids_changed_before_catch += $try_scope->var_ids_changed_before_catch;

            if (!array_any(
                $try_scope->catch_classes,
                static fn(string $catch_class): bool => self::mayBeCaughtBy($codebase, $thrown_type, $catch_class),
            )) {
                $left_try_scopes[] = $try_scope;
                continue;
            }

            $context_before = $try_scope->context_before;
            $changed_vars_in_scope = [];

            foreach ($context->vars_in_scope as $var_id => $type) {
                if (!isset($context_before->vars_in_scope[$var_id])
                    || isset($var_ids_changed_before_catch[$var_id])
                    || ($context->parent_remove_vars[$var_id] ?? null)
                        !== ($context_before->parent_remove_vars[$var_id] ?? null)
                ) {
                    $changed_vars_in_scope[$var_id] = $type;
                }
            }

            $try_scope->throws[] = [
                'type' => $thrown_type,
                'vars_in_scope' => $changed_vars_in_scope,
                'references_in_scope' => $context->references_in_scope,
                'left_try_scopes' => $left_try_scopes,
            ];
            $left_try_scopes[] = $try_scope;

            $catch_classes = [...$catch_classes, ...$try_scope->catch_classes];

            if (self::isAlwaysCaught($codebase, $catch_classes, $thrown_type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a catch of one of the classes takes every exception of the thrown type
     *
     * @param list<string> $catch_classes
     */
    public static function isAlwaysCaught(Codebase $codebase, array $catch_classes, ?Union $thrown_type): bool
    {
        if (TryScope::areCatchingEveryException($catch_classes)) {
            return true;
        }

        if ($thrown_type === null) {
            return false;
        }

        foreach ($thrown_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject || !$codebase->classOrInterfaceExists($atomic_type->value)) {
                return false;
            }

            $thrown_class = $atomic_type->value;

            if (!array_any(
                $catch_classes,
                static fn(string $catch_class): bool => strtolower($thrown_class) === $catch_class
                    || ($codebase->classOrInterfaceExists($catch_class)
                        && $codebase->classExtendsOrImplements($thrown_class, $catch_class)),
            )) {
                return false;
            }
        }

        return true;
    }

    public static function mayBeCaughtBy(Codebase $codebase, ?Union $thrown_type, string $catch_class): bool
    {
        if ($thrown_type === null || !$codebase->classOrInterfaceExists($catch_class)) {
            return true;
        }

        foreach ($thrown_type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject
                || !$codebase->classOrInterfaceExists($atomic_type->value)
                || strtolower($atomic_type->value) === $catch_class
                || $codebase->classExtendsOrImplements($atomic_type->value, $catch_class)
                // a thrown supertype may be an instance of the caught class
                || $codebase->classExtendsOrImplements($catch_class, $atomic_type->value)
            ) {
                return true;
            }
        }

        return false;
    }
}
