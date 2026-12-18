<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeExpander;
use Psalm\IssueBuffer;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function count;

/**
 * @internal
 */
final class OverloadSelector
{
    /**
     * The first of the overloads (`@method` of one name, `@psalm-overload`) whose parameters accept the arguments of
     * the call; when none does, the last declared, which reports the issues
     *
     * @template T of FunctionLikeStorage
     * @param list<PhpParser\Node\Arg> $args
     * @param non-empty-list<T> $overloads
     * @return T
     */
    public static function select(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        array $args,
        Context $context,
        array $overloads,
    ): FunctionLikeStorage {
        return self::selectOrReal($statements_analyzer, $codebase, $args, $context, $overloads, null)
            ?? $overloads[count($overloads) - 1];
    }

    /**
     * Like select(), but when no overload accepts the arguments while the real signature does (`int|string`
     * against an `(int)` and a `(string)` overload, the real one taking `int|string`), null: the call is the real one
     *
     * @template T of FunctionLikeStorage
     * @param list<PhpParser\Node\Arg> $args
     * @param non-empty-list<T> $overloads
     * @return ?T
     */
    public static function selectOrReal(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        array $args,
        Context $context,
        array $overloads,
        ?FunctionLikeStorage $real,
        string|TNamedObject|null $static_class_type = null,
        bool $static_class_is_final = false,
    ): ?FunctionLikeStorage {
        $arg_types = self::getArgTypes($statements_analyzer, $args, $context);

        // `static` of an overload may be a subclass: an object of the class itself is only a coercion in a declared
        // method, so it counts as accepted only when no overload accepts the arguments strictly
        foreach ([false, true] as $relax_static) {
            foreach ($overloads as $overload) {
                if (self::overloadAcceptsArgs(
                    $codebase,
                    $overload,
                    $args,
                    $arg_types,
                    $relax_static,
                    $static_class_type,
                    $static_class_is_final,
                )) {
                    return $overload;
                }
            }

            if ($real !== null && self::overloadAcceptsArgs(
                $codebase,
                $real,
                $args,
                $arg_types,
                $relax_static,
                $static_class_type,
                $static_class_is_final,
            )) {
                return null;
            }
        }

        return $overloads[count($overloads) - 1];
    }

    /**
     * The types of the arguments, from a trial analysis that leaves the context, the node types and the issues alone.
     * An argument that is itself a call with overloads is selected in the trial and again in the real analysis, so
     * the cost doubles with each level of such nesting (about 2 s more at 14 levels)
     *
     * @param list<PhpParser\Node\Arg> $args
     * @return list<?Union>
     */
    private static function getArgTypes(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        Context $context,
    ): array {
        $trial_context = clone $context;
        $trial_context->inside_call = true;

        $statements_analyzer->node_data->startTrial();
        IssueBuffer::startRecording();

        $types = [];

        try {
            foreach ($args as $arg) {
                ExpressionAnalyzer::analyze($statements_analyzer, $arg->value, $trial_context);
                $types[] = $statements_analyzer->node_data->getType($arg->value);
            }
        } finally {
            IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();
            $statements_analyzer->node_data->rollbackTrial();
        }

        return $types;
    }

    /**
     * Whether the parameter type accepts the argument type, a template of the parameter standing for its bound
     * and, with $relax_static, `static` for its class
     */
    private static function isAccepted(
        Codebase $codebase,
        Union $arg_type,
        Union $param_type,
        bool $relax_static,
        string|TNamedObject|null $static_class_type = null,
        bool $static_class_is_final = false,
    ): bool {
        if ($static_class_type !== null) {
            $param_type = TypeExpander::expandStatic(
                $codebase,
                $param_type,
                $static_class_type,
                $static_class_is_final,
            );
        }

        $atomic_types = [];

        foreach ($param_type->getAtomicTypes() as $param_atomic_type) {
            if ($param_atomic_type instanceof TTemplateParam) {
                foreach ($param_atomic_type->as->getAtomicTypes() as $bound_atomic_type) {
                    $atomic_types[] = $bound_atomic_type;
                }
            } elseif ($relax_static && $param_atomic_type instanceof TNamedObject && $param_atomic_type->is_static) {
                $atomic_types[] = $param_atomic_type->setIsStatic(false);
            } else {
                $atomic_types[] = $param_atomic_type;
            }
        }

        return UnionTypeComparator::isContainedBy($codebase, $arg_type, new Union($atomic_types));
    }

    /**
     * Whether the arguments, placed on the parameters by position and by name, fit the overload: each parameter
     * gets at most one argument of an accepted type, and every required one gets one. An unpacked list of known
     * length gives as many arguments, and the arguments from another unpacked one on can't be placed, so they are
     * left out.
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param list<?Union> $arg_types
     */
    private static function overloadAcceptsArgs(
        Codebase $codebase,
        FunctionLikeStorage $overload,
        array $args,
        array $arg_types,
        bool $relax_static,
        string|TNamedObject|null $static_class_type = null,
        bool $static_class_is_final = false,
    ): bool {
        $params = $overload->params;
        $last_offset = count($params) - 1;
        $variadic = $last_offset >= 0 && $params[$last_offset]->is_variadic;

        $bound = [];
        $has_unpack = false;
        $position = 0;

        foreach ($args as $offset => $arg) {
            if ($arg->unpack) {
                $values = $arg_types[$offset] !== null
                    ? ArgumentsAnalyzer::getUnpackedValues($codebase, $arg_types[$offset])
                    : null;

                if ($values === null
                    || array_any($values, static fn(Union $value): bool => $value->possibly_undefined)
                ) {
                    $has_unpack = true;
                    break;
                }

                foreach ($values as $value) {
                    if (isset($params[$position])) {
                        $param_offset = $position;
                    } elseif ($variadic) {
                        $param_offset = $last_offset;
                    } else {
                        return false;
                    }

                    ++$position;
                    $bound[$param_offset] = true;
                    $param_type = $params[$param_offset]->type;

                    if ($param_type
                        && !self::isAccepted(
                            $codebase,
                            $value,
                            $param_type,
                            $relax_static,
                            $static_class_type,
                            $static_class_is_final,
                        )
                    ) {
                        return false;
                    }
                }

                continue;
            }

            if ($arg->name) {
                $param_offset = null;

                foreach ($params as $candidate_offset => $candidate) {
                    if ($candidate->name === $arg->name->name && !$candidate->is_variadic) {
                        $param_offset = $candidate_offset;
                        break;
                    }
                }

                if ($param_offset === null) {
                    if (!$variadic) {
                        return false;
                    }

                    // a name that no parameter has is collected by the variadic one, which types it
                    $param_type = $params[$last_offset]->type;

                    if ($param_type && $arg_types[$offset]
                        && !self::isAccepted(
                            $codebase,
                            $arg_types[$offset],
                            $param_type,
                            $relax_static,
                            $static_class_type,
                            $static_class_is_final,
                        )
                    ) {
                        return false;
                    }

                    continue;
                }

                if (isset($bound[$param_offset])) {
                    return false;
                }
            } elseif (isset($params[$position])) {
                $param_offset = $position++;
            } elseif ($variadic) {
                $param_offset = $last_offset;
                ++$position;
            } else {
                return false;
            }

            $bound[$param_offset] = true;
            $param_type = $params[$param_offset]->type;

            if ($param_type && $arg_types[$offset]
                && !self::isAccepted(
                    $codebase,
                    $arg_types[$offset],
                    $param_type,
                    $relax_static,
                    $static_class_type,
                    $static_class_is_final,
                )
            ) {
                return false;
            }
        }

        if (!$has_unpack) {
            for ($required = 0; $required < $overload->required_param_count; $required++) {
                if (!isset($bound[$required])) {
                    return false;
                }
            }
        }

        return true;
    }
}
