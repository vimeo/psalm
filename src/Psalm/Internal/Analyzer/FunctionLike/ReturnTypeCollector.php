<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\FunctionLike;

use PhpParser;
use PhpParser\NodeTraverser;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ScopeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Block\ForeachAnalyzer;
use Psalm\Internal\PhpVisitor\YieldTypeCollector;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Union;

use function array_map;
use function in_array;
use function is_array;

/**
 * A class for analysing a given method call's effects in relation to $this/self and also looking at return types
 *
 * @internal
 */
final class ReturnTypeCollector
{
    /**
     * Gets the return types from a list of statements
     *
     * @param  array<PhpParser\Node\Stmt> $stmts
     * @param  list<Union>               $yield_types
     * @param  ?bool                     $end_is_reached whether the end of $stmts is reachable, computed if null
     * @return list<Union>               a list of return types
     */
    public static function getReturnTypes(
        Codebase $codebase,
        NodeDataProvider $nodes,
        array $stmts,
        array &$yield_types,
        bool $collapse_types = false,
        bool $collect_yields = true,
        ?bool $end_is_reached = null,
    ): array {
        $return_types = [];

        self::collectReturnTypes($nodes, $stmts, $yield_types, $return_types, $collect_yields);

        // if it's a generator, boil everything down to a single generator return type
        if ($collapse_types && $yield_types) {
            $yield_types = self::processYieldTypes(
                $codebase,
                $return_types,
                $yield_types,
                $end_is_reached ?? in_array(
                    ScopeAnalyzer::ACTION_NONE,
                    ScopeAnalyzer::getControlActions($stmts, $nodes, [], true, true),
                    true,
                ),
            );
        }

        return $return_types;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @param list<Union>                $yield_types
     * @param list<Union>                $return_types
     * @psalm-suppress ComplexMethod to be refactored
     */
    private static function collectReturnTypes(
        NodeDataProvider $nodes,
        array $stmts,
        array &$yield_types,
        array &$return_types,
        bool $collect_yields,
    ): void {
        foreach ($stmts as $stmt) {
            if ($collect_yields) {
                self::collectYieldTypes($stmt, $nodes, $yield_types);
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Return_) {
                if (!$stmt->expr) {
                    $return_types[] = Type::getVoid();
                } elseif ($stmt_type = $nodes->getType($stmt)) {
                    $return_types[] = $stmt_type;
                } elseif ($stmt->expr instanceof PhpParser\Node\Scalar\String_) {
                    $return_types[] = Type::getString();
                } elseif ($stmt->expr instanceof PhpParser\Node\Scalar\Int_) {
                    $return_types[] = Type::getInt();
                } elseif ($stmt->expr instanceof PhpParser\Node\Expr\ConstFetch) {
                    if ((string)$stmt->expr->name === 'true') {
                        $return_types[] = Type::getTrue();
                    } elseif ((string)$stmt->expr->name === 'false') {
                        $return_types[] = Type::getFalse();
                    } elseif ((string)$stmt->expr->name === 'null') {
                        $return_types[] = Type::getNull();
                    }
                } else {
                    $return_types[] = Type::getMixed();
                }

                return;
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Break_
                || $stmt instanceof PhpParser\Node\Stmt\Continue_
            ) {
                return;
            }

            if ($stmt instanceof PhpParser\Node\Stmt\Expression) {
                if ($stmt->expr instanceof PhpParser\Node\Expr\Exit_
                    || $stmt->expr instanceof PhpParser\Node\Expr\Throw_) {
                    $return_types[] = Type::getNever();

                    return;
                }

                if ($stmt->expr instanceof PhpParser\Node\Expr\FuncCall
                    || $stmt->expr instanceof PhpParser\Node\Expr\MethodCall
                    || $stmt->expr instanceof PhpParser\Node\Expr\NullsafeMethodCall
                    || $stmt->expr instanceof PhpParser\Node\Expr\StaticCall) {
                    $stmt_type = $nodes->getType($stmt->expr);

                    if ($stmt_type && $stmt_type->isNever()) {
                        $return_types[] = Type::getNever();

                        return;
                    }

                    // a call that may not return (`void|never`) makes the caller one too, but the code after it runs
                    if ($stmt_type && $stmt_type->explicit_never) {
                        $return_types[] = Type::getNever();
                    }
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\If_) {
                self::collectReturnTypes($nodes, $stmt->stmts, $yield_types, $return_types, $collect_yields);

                foreach ($stmt->elseifs as $elseif) {
                    if ($collect_yields) {
                        self::collectYieldTypes($elseif, $nodes, $yield_types);
                    }

                    self::collectReturnTypes($nodes, $elseif->stmts, $yield_types, $return_types, $collect_yields);
                }

                if ($stmt->else) {
                    self::collectReturnTypes($nodes, $stmt->else->stmts, $yield_types, $return_types, $collect_yields);
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\TryCatch) {
                self::collectReturnTypes($nodes, $stmt->stmts, $yield_types, $return_types, $collect_yields);

                foreach ($stmt->catches as $catch) {
                    self::collectReturnTypes($nodes, $catch->stmts, $yield_types, $return_types, $collect_yields);
                }

                if ($stmt->finally) {
                    self::collectReturnTypes(
                        $nodes,
                        $stmt->finally->stmts,
                        $yield_types,
                        $return_types,
                        $collect_yields,
                    );
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\For_
                || $stmt instanceof PhpParser\Node\Stmt\Foreach_
                || $stmt instanceof PhpParser\Node\Stmt\While_
                || $stmt instanceof PhpParser\Node\Stmt\Do_
                || $stmt instanceof PhpParser\Node\Stmt\Block
            ) {
                self::collectReturnTypes($nodes, $stmt->stmts, $yield_types, $return_types, $collect_yields);
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Switch_) {
                foreach ($stmt->cases as $case) {
                    if ($collect_yields) {
                        self::collectYieldTypes($case, $nodes, $yield_types);
                    }

                    self::collectReturnTypes($nodes, $case->stmts, $yield_types, $return_types, $collect_yields);
                }
            }
        }
    }

    /**
     * @param  list<Union>           $return_types
     * @param  non-empty-list<Union> $yield_types
     * @param  bool                  $end_is_reached whether the generator can end without a return statement
     * @return non-empty-list<Union>
     */
    private static function processYieldTypes(
        Codebase $codebase,
        array $return_types,
        array $yield_types,
        bool $end_is_reached,
    ): array {
        $key_type = null;
        $value_type = null;

        $yield_type = Type::combineUnionTypeArray($yield_types, null);

        foreach ($yield_type->getAtomicTypes() as $type) {
            if ($type instanceof TKeyedArray) {
                $type = $type->getGenericArrayType();
            }

            if ($type instanceof TArray) {
                [$key_type_param, $value_type_param] = $type->type_params;

                $key_type = Type::combineUnionTypes($key_type_param, $key_type);
                $value_type = Type::combineUnionTypes($value_type_param, $value_type);
            } elseif ($type instanceof TIterable
                || $type instanceof TNamedObject
            ) {
                ForeachAnalyzer::getKeyValueParamsForTraversableObject(
                    $type,
                    $codebase,
                    $key_type,
                    $value_type,
                );
            }
        }

        // a generator that ends without a value returns null from getReturn(), one that never ends nothing
        $return_types = array_map(
            static fn(Union $type): Union => $type->isVoid() ? Type::getNull() : $type,
            $return_types,
        );

        if ($end_is_reached) {
            $return_types[] = Type::getNull();
        }

        return [
            new Union([
                new TGenericObject(
                    'Generator',
                    [
                        $key_type ?? Type::getMixed(),
                        $value_type ?? Type::getMixed(),
                        Type::getMixed(),
                        $return_types ? Type::combineUnionTypeArray($return_types, null) : Type::getNever(),
                    ],
                ),
            ]),
        ];
    }

    /**
     * Adds the types yielded by the expressions of a statement, not by the statements nested in it
     *
     * @param list<Union> $yield_types
     */
    private static function collectYieldTypes(
        PhpParser\Node\Stmt $stmt,
        NodeDataProvider $nodes,
        array &$yield_types,
    ): void {
        $exprs = [];

        foreach ($stmt->getSubNodeNames() as $name) {
            /** @var array<PhpParser\Node|null>|PhpParser\Node|scalar|null $sub_nodes */
            $sub_nodes = $stmt->$name;

            foreach (is_array($sub_nodes) ? $sub_nodes : [$sub_nodes] as $sub_node) {
                if ($sub_node instanceof PhpParser\Node && !$sub_node instanceof PhpParser\Node\Stmt) {
                    $exprs[] = $sub_node;
                }
            }
        }

        if (!$exprs) {
            return;
        }

        $collector = new YieldTypeCollector($nodes);
        $traverser = new NodeTraverser();
        $traverser->addVisitor(
            $collector,
        );
        $traverser->traverse($exprs);

        foreach ($collector->getYieldTypes() as $yield_type) {
            $yield_types[] = $yield_type;
        }
    }
}
