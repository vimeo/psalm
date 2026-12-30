<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\FunctionLike;

use PhpParser;
use PhpParser\NodeTraverser;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\PhpVisitor\YieldTypeCollector;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

/**
 * Finds what the analysed body of a function returns and yields. The return and yield expressions without a type are
 * the ones the analysis did not get to: they never run, unless a part of the body could not be analysed.
 *
 * @internal
 */
final class ReturnTypeCollector
{
    /**
     * The types of the return statements, and a never for each statement that ends the function without returning
     *
     * psalm/plugin-phpunit calls it too, with the codebase first.
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param list<Union> $yield_types gets a type for each yield
     * @param bool $has_unanalyzed_code whether a return or yield without a type may run
     * @return list<Union>
     */
    public static function getReturnTypes(
        Codebase $_codebase,
        NodeDataProvider $nodes,
        array $stmts,
        array &$yield_types,
        bool $collect_yields = true,
        bool $has_unanalyzed_code = true,
    ): array {
        if ($collect_yields) {
            $collector = new YieldTypeCollector($nodes, $has_unanalyzed_code);
            (new NodeTraverser($collector))->traverse($stmts);
            $yield_types = [...$yield_types, ...$collector->getYieldTypes()];
        }

        $return_types = [];
        $has_unreached_return = false;

        self::collectReturnTypes($nodes, $stmts, $has_unanalyzed_code, $return_types, $has_unreached_return);

        return $return_types === [] && $has_unreached_return ? [Type::getNever()] : $return_types;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param list<Union>                $return_types
     */
    private static function collectReturnTypes(
        NodeDataProvider $nodes,
        array $stmts,
        bool $has_unanalyzed_code,
        array &$return_types,
        bool &$has_unreached_return,
    ): void {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Return_) {
                $return_type = $nodes->getType($stmt)
                    ?? ($has_unanalyzed_code ? self::getUnanalyzedReturnType($stmt) : null);

                if ($return_type !== null) {
                    $return_types[] = $return_type;
                } else {
                    $has_unreached_return = true;
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Expression) {
                $expr_type = $nodes->getType($stmt->expr);

                $never_returns = $expr_type !== null
                    ? ScopeAnalyzer::neverReturns($expr_type)
                    : $has_unanalyzed_code
                        && ($stmt->expr instanceof PhpParser\Node\Expr\Exit_
                            || $stmt->expr instanceof PhpParser\Node\Expr\Throw_);

                // a call that may not return (`void|never`) makes the caller one too
                if ($never_returns
                    || ((($expr_type?->flags ?? 0) & Union::EXPLICIT_NEVER) !== 0 && $stmt->expr instanceof PhpParser\Node\Expr\CallLike)
                ) {
                    $return_types[] = Type::getNever();
                }
            } else {
                self::collectReturnTypes(
                    $nodes,
                    StatementsAnalyzer::getNestedStatements($stmt),
                    $has_unanalyzed_code,
                    $return_types,
                    $has_unreached_return,
                );
            }
        }
    }

    private static function getUnanalyzedReturnType(PhpParser\Node\Stmt\Return_ $stmt): Union
    {
        return match (true) {
            $stmt->expr === null => Type::getVoid(),
            $stmt->expr instanceof PhpParser\Node\Scalar\String_ => Type::getString(),
            $stmt->expr instanceof PhpParser\Node\Scalar\Int_ => Type::getInt(),
            $stmt->expr instanceof PhpParser\Node\Expr\ConstFetch => match ($stmt->expr->name->toLowerString()) {
                'true' => Type::getTrue(),
                'false' => Type::getFalse(),
                'null' => Type::getNull(),
                default => Type::getMixed(),
            },
            default => Type::getMixed(),
        };
    }

    /**
     * What calling a generator function returns
     *
     * @param list<Union> $return_types
     * @param list<Union> $yield_types
     * @param bool $end_is_reached whether the generator can end without a return statement
     */
    public static function getGeneratorType(
        Codebase $codebase,
        array $return_types,
        array $yield_types,
        bool $end_is_reached,
    ): Union {
        $key_type = null;
        $value_type = null;

        foreach ($yield_types ? Type::combineUnionTypeArray($yield_types, null)->getAtomicTypes() : [] as $type) {
            if ($type instanceof TKeyedArray) {
                $type = $type->getGenericArrayType();
            }

            if ($type instanceof TArray) {
                [$key_type_param, $value_type_param] = $type->type_params;
            } elseif ($type instanceof TIterable || $type instanceof TNamedObject) {
                [$key_type_param, $value_type_param] = $codebase->getKeyValueParamsForTraversableObject($type);
            } else {
                continue;
            }

            $key_type = Type::combineUnionTypes($key_type_param, $key_type);
            $value_type = Type::combineUnionTypes($value_type_param, $value_type);
        }

        // a generator that ends without a value returns null from getReturn(), one that never ends nothing
        foreach ($return_types as $i => $return_type) {
            if ($return_type->isVoid()) {
                $return_types[$i] = Type::getNull();
            }
        }

        if ($end_is_reached) {
            $return_types[] = Type::getNull();
        }

        // `return; yield;` makes a generator that yields nothing
        $unknown_type = $yield_types !== [] ? Type::getMixed() : Type::getNever();

        return new Union([
            new TGenericObject(
                'Generator',
                [
                    $key_type ?? $unknown_type,
                    $value_type ?? $unknown_type,
                    Type::getMixed(),
                    $return_types !== [] ? Type::combineUnionTypeArray($return_types, null) : Type::getNever(),
                ],
            ),
        ]);
    }
}
