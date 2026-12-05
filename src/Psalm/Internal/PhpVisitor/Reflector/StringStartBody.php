<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Expr\YieldFrom;
use PhpParser\Node\Expr\Yield_;
use PhpParser\Node\Scalar\MagicConst;
use PhpParser\Node\Stmt\Return_;

/**
 * The nodes of the statements of a function-like that StringStartScanner reads, in the order of the statements
 *
 * @internal
 */
final class StringStartBody
{
    /** @var list<Assign> */
    public array $assigns = [];

    /** @var list<Variable> */
    public array $variables = [];

    /** The returns, those of the closures, functions and classes declared in the statements included */
    public int $return_count = 0;

    /**
     * The returns and yields, not those of the closures, functions and classes declared in the statements
     *
     * @var list<Return_|Yield_|YieldFrom>
     */
    public array $own_exits = [];

    /**
     * The magic constants, not those of the closures, functions and classes declared in the statements
     *
     * @var list<MagicConst>
     */
    public array $own_magic_constants = [];
}
