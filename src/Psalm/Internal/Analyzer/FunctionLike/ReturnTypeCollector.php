<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\FunctionLike;

use PhpParser;
use PhpParser\NodeTraverser;
use Psalm\Codebase;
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
 * the ones the analysis did not get to: they never run, unless the analysis stopped before them.
 *
 * @internal
 */
final class ReturnTypeCollector
{
    /**
     * The types of the return statements, and a never for each statement that ends the function without returning
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param bool $analysis_stopped whether the analysis of the function stopped before its end
     * @return list<Union>
     */
    public static function getReturnTypes(NodeDataProvider $nodes, array $stmts, bool $analysis_stopped): array
    {
        $return_types = [];
        $has_unreached_return = false;

        self::collectReturnTypes($nodes, $stmts, $analysis_stopped, $return_types, $has_unreached_return);

        return $return_types === [] && $has_unreached_return ? [Type::getNever()] : $return_types;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param list<Union>                $return_types
     */
    private static function collectReturnTypes(
        NodeDataProvider $nodes,
        array $stmts,
        bool $analysis_stopped,
        array &$return_types,
        bool &$has_unreached_return,
    ): void {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Return_) {
                $return_type = $nodes->getType($stmt);

                if ($return_type !== null) {
                    $return_types[] = $return_type;
                } elseif ($analysis_stopped) {
                    $return_types[] = $stmt->expr ? Type::getMixed() : Type::getVoid();
                } else {
                    $has_unreached_return = true;
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Expression) {
                $expr_type = $nodes->getType($stmt->expr);

                // a call that may not return (`void|never`) makes the caller one too
                if ($expr_type?->isNever()
                    || ($expr_type?->explicit_never && $stmt->expr instanceof PhpParser\Node\Expr\CallLike)
                ) {
                    $return_types[] = Type::getNever();
                }
            } else {
                self::collectReturnTypes(
                    $nodes,
                    StatementsAnalyzer::getNestedStatements($stmt),
                    $analysis_stopped,
                    $return_types,
                    $has_unreached_return,
                );
            }
        }
    }

    /**
     * What calling a generator function returns
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param list<Union> $return_types what getReturnTypes() gives for $stmts
     * @param bool $end_is_reached whether the generator can end without a return statement
     * @param bool $analysis_stopped whether the analysis of the function stopped before its end
     */
    public static function getGeneratorType(
        Codebase $codebase,
        NodeDataProvider $nodes,
        array $stmts,
        array $return_types,
        bool $end_is_reached,
        bool $analysis_stopped,
    ): Union {
        $collector = new YieldTypeCollector($nodes, $analysis_stopped);
        (new NodeTraverser($collector))->traverse($stmts);
        $yield_types = $collector->getYieldTypes();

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
        $unknown_type = $yield_types ? Type::getMixed() : Type::getNever();

        return new Union([
            new TGenericObject(
                'Generator',
                [
                    $key_type ?? $unknown_type,
                    $value_type ?? $unknown_type,
                    Type::getMixed(),
                    $return_types ? Type::combineUnionTypeArray($return_types, null) : Type::getNever(),
                ],
            ),
        ]);
    }
}
