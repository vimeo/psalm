<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNever;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\RecursiveUnion;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_pop;
use function array_reverse;
use function end;
use function explode;
use function in_array;
use function is_array;
use function is_string;
use function spl_object_id;
use function str_contains;
use function substr;

/**
 * Tells whether what a check said of an item of an array (`preg_match('/^[0-9]+$/D', $_GET['a'])`) still holds where the
 * item is read. It does only if nothing that runs from the first mention of the item in the function to the read can
 * write it, whatever Psalm knows of it: only the nodes and the builtin functions listed here can't. In a loop the check
 * isn't in, everything in the loop runs before the read.
 *
 * @internal
 */
final class HeldChecks
{
    /** What runs no code but that of the nodes in it, and writes nothing */
    private const HARMLESS_NODES = [
        Node\Arg::class,
        Node\ArrayItem::class,
        Node\Identifier::class,
        Node\InterpolatedStringPart::class,
        Node\MatchArm::class,
        Node\Name::class,
        Scalar::class,
        Expr\Array_::class,
        Expr\ArrayDimFetch::class,
        Expr\BinaryOp::class,
        Expr\BitwiseNot::class,
        Expr\BooleanNot::class,
        Expr\Cast::class,
        Expr\ConstFetch::class,
        Expr\Empty_::class,
        Expr\ErrorSuppress::class,
        Expr\Exit_::class,
        Expr\Isset_::class,
        Expr\Match_::class,
        Expr\Print_::class,
        Expr\Ternary::class,
        Expr\Throw_::class,
        Expr\UnaryMinus::class,
        Expr\UnaryPlus::class,
        Expr\Variable::class,
        Stmt\Block::class,
        Stmt\Break_::class,
        Stmt\Case_::class,
        Stmt\Continue_::class,
        Stmt\Do_::class,
        Stmt\Echo_::class,
        Stmt\Else_::class,
        Stmt\ElseIf_::class,
        Stmt\Expression::class,
        Stmt\For_::class,
        Stmt\If_::class,
        Stmt\InlineHTML::class,
        Stmt\Nop::class,
        Stmt\Return_::class,
        Stmt\Switch_::class,
        Stmt\While_::class,
    ];

    /** What also writes the variable it holds, or an item of it */
    private const WRITING_NODES = [
        Expr\Assign::class,
        Expr\AssignOp::class,
        Expr\PostDec::class,
        Expr\PostInc::class,
        Expr\PreDec::class,
        Expr\PreInc::class,
        Stmt\Foreach_::class,
    ];

    /** The builtin functions that call no other one, and write no variable but `$matches` */
    private const HARMLESS_FUNCTIONS = [
        'addslashes',
        'array_key_exists',
        'count',
        'ctype_alnum',
        'ctype_alpha',
        'ctype_digit',
        'ctype_xdigit',
        'date',
        'explode',
        'filter_var',
        'htmlentities',
        'htmlspecialchars',
        'implode',
        'in_array',
        'intval',
        'is_array',
        'is_int',
        'is_null',
        'is_numeric',
        'is_string',
        'ltrim',
        'mb_strlen',
        'mb_strtolower',
        'mb_substr',
        'md5',
        'preg_match',
        'preg_match_all',
        'preg_quote',
        'rawurlencode',
        'rtrim',
        'sprintf',
        'str_contains',
        'str_ends_with',
        'str_replace',
        'str_starts_with',
        'strlen',
        'strpbrk',
        'strpos',
        'strtolower',
        'strtoupper',
        'substr',
        'time',
        'trim',
        'ucfirst',
        'urlencode',
    ];

    /** What makes a variable another name of one Psalm doesn't know, or may do so */
    private const REFERENCING_FUNCTIONS = ['assert', 'extract', 'mb_parse_str', 'parse_str'];

    private const REQUEST_VARIABLES = ['_COOKIE', '_ENV', '_FILES', '_GET', '_POST', '_REQUEST', '_SERVER'];

    /** Whether a write of a variable only changes this variable: found when it is first needed */
    private ?bool $has_direct_writes = null;

    /**
     * @param int $from where the item is first mentioned
     * @param int $to where it is read, or where what may run before the read ends: a loop, or the other cases of a
     *                `default`
     * @param bool $is_loop whether the calls that are given what is read may run before it too
     */
    private function __construct(
        private readonly StatementsAnalyzer $statements_analyzer,
        private readonly Expr $read,
        private readonly int $from,
        private readonly int $to,
        private readonly bool $is_loop,
    ) {
    }

    /**
     * @param string $key what is read, as Context::$vars_in_scope names it
     */
    public static function holdAt(Expr $read, string $key, StatementsAnalyzer $statements_analyzer): bool
    {
        $stmts = $statements_analyzer->getOutermostStatements();
        $path = self::getPathTo($stmts, $read);
        $from = $path === null ? null : self::getFirstMention($stmts, $read, $key, $statements_analyzer);

        if ($path === null
            || $from === null
            || self::findInBody($stmts, static fn(Node $node): bool => $node instanceof Stmt\Goto_) !== []
        ) {
            return false;
        }

        // each turn of a loop the check is in may have run what is before the check after it
        foreach (self::findInBody($stmts, self::isLoop(...)) as $loop) {
            if (self::isAt($loop, $from) && !self::holds($loop, $read)) {
                $from = $loop->getStartFilePos();
            }
        }

        $to = $read->getStartFilePos();
        $is_loop = false;

        foreach ($path as $i => $node) {
            if ((self::isLoop($node) && !self::isRepeatedIn($node, $from))
                || (self::isDefaultOf($node, $path[$i + 1] ?? null) && !self::isAt($path[$i + 1], $from))
            ) {
                $to = $node->getEndFilePos() + 1;
                $is_loop = true;

                break;
            }
        }

        return (new self($statements_analyzer, $read, $from, $to, $is_loop))->areHarmless($stmts);
    }

    /**
     * Whether the array holds the keys and the values of its type, whatever code Psalm doesn't follow: a constant, or a
     * local variable that is an array written in the function, only written by name, and only given to functions that
     * don't write it. A docblock may not tell all the keys.
     */
    public static function isKnownArray(string $array_id, StatementsAnalyzer $statements_analyzer): bool
    {
        if (str_contains($array_id, '->') || str_contains($array_id, '::$')) {
            return false;
        }

        if (str_contains($array_id, '::')) {
            return true;
        }

        $name = substr(explode('[', $array_id, 2)[0], 1);
        $stmts = $statements_analyzer->getOutermostStatements();
        $checks = new self($statements_analyzer, new Expr\Variable($name), 0, 0, false);

        $is_named = static fn(Node $node): bool => $node instanceof Expr\Variable && $node->name === $name;
        $is_nested = str_contains($array_id, '[');
        $is_written = false;

        foreach (self::findInBody($stmts, static fn(Node $node): bool => $node instanceof Expr\Assign
            || $node instanceof Stmt\Foreach_
            || $node instanceof Expr\CallLike) as $node) {
            if ($node instanceof Expr\Assign && $is_named($node->var)) {
                if (!self::isArrayLiteral($node->expr, $is_nested)) {
                    return false;
                }

                $is_written = true;
            } elseif ($node instanceof Expr\Assign || $node instanceof Stmt\Foreach_) {
                $target = $node instanceof Expr\Assign ? $node->var : $node->valueVar;
                $targets = $node instanceof Stmt\Foreach_ && $node->keyVar ? [$target, $node->keyVar] : [$target];

                if (!$target instanceof Expr\ArrayDimFetch && self::findInBody($targets, $is_named) !== []) {
                    return false;
                }
            } elseif ($node instanceof Expr\CallLike
                && !$checks->isHarmlessCall($node)
                && !$node->isFirstClassCallable()
                && array_any(
                    $node->getArgs(),
                    static fn(Node\Arg $arg): bool => self::getRootName($arg->value) === $name,
                )
            ) {
                return false;
            }
        }

        return $is_written && $checks->hasDirectWrites();
    }

    /**
     * @param bool $is_nested whether the arrays in it must be literals too
     * @psalm-mutation-free
     */
    private static function isArrayLiteral(Expr $expr, bool $is_nested): bool
    {
        return $expr instanceof Expr\Array_ && array_all(
            $expr->items,
            static fn(?Node\ArrayItem $item): bool => $item !== null
                && !$item->unpack
                && (!$is_nested || $item->value instanceof Scalar || self::isArrayLiteral($item->value, true)),
        );
    }

    /**
     * @param array<Node> $nodes
     */
    private function areHarmless(array $nodes): bool
    {
        return array_all($nodes, $this->isHarmless(...));
    }

    private function isHarmless(Node $node): bool
    {
        $holds_read = self::holds($node, $this->read);

        if ($node->getEndFilePos() < $this->from
            || ($node->getStartFilePos() >= $this->to && !$holds_read)
            || $node === $this->read
        ) {
            return true;
        }

        // a call or a write that is given what is read runs after the read, unless the loop repeats it
        if ($holds_read && !$this->is_loop) {
            if ($node instanceof Expr\CallLike) {
                return $this->areHarmless($this->getOperands($node));
            }

            // `$a["k"] .= f()` reads the item after the call
            if ($node instanceof Expr\Assign || ($node instanceof Expr\AssignOp && $node->var !== $this->read)) {
                return $this->areHarmless([...self::getOffsets($node->var), $node->expr]);
            }
        }

        // a statement that holds both the check and the read runs nothing by itself
        if ($holds_read && $node->getStartFilePos() < $this->from) {
            return $this->areHarmless($this->getRunChildren($node));
        }

        // it is only declared
        if ($node instanceof Stmt\Function_) {
            return true;
        }

        if ($node instanceof Expr\ArrayDimFetch) {
            return $this->isPlain($node)
                && ($node->dim === null || $this->isHarmless($node->dim))
                && ($node->var instanceof Expr\Variable
                    ? is_string($node->var->name) && $this->isArray($node->var)
                    : $this->isHarmless($node->var));
        }

        if ($node instanceof Expr\Variable) {
            return is_string($node->name) && $this->isPlain($node);
        }

        if ($node instanceof Expr\ClassConstFetch) {
            // another class may have to be loaded
            return $node->class instanceof Node\Name && $node->class->isSpecialClassName();
        }

        if ($node instanceof Expr\FuncCall) {
            return $this->isHarmlessCall($node) && $this->areHarmless($node->getArgs());
        }

        if (self::isOneOf($node, self::WRITING_NODES)) {
            return $this->isHarmlessWrite($node);
        }

        return self::isOneOf($node, self::HARMLESS_NODES)
            && (!$node instanceof Node\Arg || !$node->unpack)
            && $this->areHarmless($this->getRunChildren($node));
    }

    private function isHarmlessWrite(Node $node): bool
    {
        if ($node instanceof Stmt\Foreach_) {
            $targets = $node->keyVar ? [$node->keyVar, $node->valueVar] : [$node->valueVar];
            $others = [$node->expr, ...$node->stmts];
        } elseif ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
            $targets = [$node->var];
            $others = [$node->expr];
        } elseif ($node instanceof Expr\PreInc
            || $node instanceof Expr\PreDec
            || $node instanceof Expr\PostInc
            || $node instanceof Expr\PostDec
        ) {
            $targets = [$node->var];
            $others = [];
        } else {
            return false;
        }

        return array_all($targets, $this->isHarmlessTarget(...)) && $this->areHarmless($others);
    }

    private function isHarmlessTarget(Expr $target): bool
    {
        // an item of the same array may be a reference to the one that is read
        if ($target instanceof Expr\ArrayDimFetch && self::getRootName($target) === self::getRootName($this->read)) {
            return false;
        }

        while ($target instanceof Expr\ArrayDimFetch) {
            if (($target->dim !== null && !$this->isHarmless($target->dim)) || !$this->isArray($target->var)) {
                return false;
            }

            $target = $target->var;
        }

        return $target instanceof Expr\Variable && is_string($target->name) && $this->hasDirectWrites();
    }

    /**
     * Whether a write of a variable of the function only changes this variable: none may be a reference to another one,
     * as those of a file, which other files and functions share, or those a function Psalm doesn't follow may bind
     */
    private function hasDirectWrites(): bool
    {
        if ($this->has_direct_writes !== null) {
            return $this->has_direct_writes;
        }

        $source = $this->statements_analyzer->getSource();

        return $this->has_direct_writes = $source instanceof FunctionLikeAnalyzer
            && $this->statements_analyzer->byref_uses === []
            && !array_any(
                $source->getFunctionLikeStorage($this->statements_analyzer)->params,
                static fn($param): bool => $param->by_ref,
            )
            && self::findInBody(
                $this->statements_analyzer->getOutermostStatements(),
                fn(Node $node): bool => $node instanceof Expr\AssignRef
                    || ($node instanceof Stmt\Foreach_ && $node->byRef)
                    || ($node instanceof Node\ArrayItem && $node->byRef)
                    || ($node instanceof Node\ClosureUse && $node->byRef)
                    || $node instanceof Stmt\Global_
                    || $node instanceof Stmt\Static_
                    || $node instanceof Stmt\Goto_
                    || $node instanceof Expr\Include_
                    || $node instanceof Expr\Eval_
                    || $node instanceof Expr\Yield_
                    || $node instanceof Expr\YieldFrom
                    || ($node instanceof Expr\Variable && (!is_string($node->name) || $node->name === 'GLOBALS'))
                    || ($node instanceof Expr\FuncCall
                        && $this->isCallToOneOf($node, self::REFERENCING_FUNCTIONS)),
            ) === [];
    }

    private function isHarmlessCall(Expr\CallLike $call): bool
    {
        if (!$call instanceof Expr\FuncCall
            || $call->isFirstClassCallable()
            || !$this->isCallToOneOf($call, self::HARMLESS_FUNCTIONS)
        ) {
            return false;
        }

        $args = $call->getArgs();

        if (array_any($args, static fn(Node\Arg $arg): bool => $arg->unpack || $arg->name !== null)) {
            return false;
        }

        // FILTER_CALLBACK calls a function
        if ($this->isCallToOneOf($call, ['filter_var'])) {
            return !isset($args[1])
                || ($args[1]->value instanceof Expr\ConstFetch
                    && $args[1]->value->name->getLast() !== 'FILTER_CALLBACK');
        }

        return !isset($args[2])
            || !$this->isCallToOneOf($call, ['preg_match', 'preg_match_all'])
            || $this->isHarmlessTarget($args[2]->value);
    }

    /**
     * @param list<lowercase-string> $functions
     */
    private function isCallToOneOf(Expr\FuncCall $call, array $functions): bool
    {
        return $call->name instanceof Node\Name
            && $this->statements_analyzer->codebase->functions->getCalledFunctionAmong(
                $call->name,
                $this->statements_analyzer,
                $functions,
            ) !== null;
    }

    /**
     * Whether no code runs when the value is used: that of `__toString()` does for an object, or one in an array. A node
     * that isn't analyzed yet, further in a loop, has no type.
     */
    private function isPlain(Expr $expr): bool
    {
        // what a request gives holds no object, though its type is mixed
        if (in_array(self::getRootName($expr), self::REQUEST_VARIABLES, true)) {
            return true;
        }

        $type = $this->statements_analyzer->node_data->getType($expr);

        return $type !== null && self::holdsNoObject($type);
    }

    /**
     * Whether no code runs when an item of it is read or written: that of `offsetGet()` does for an object
     */
    private function isArray(Expr $expr): bool
    {
        if (in_array(self::getRootName($expr), self::REQUEST_VARIABLES, true)) {
            return true;
        }

        $type = $this->statements_analyzer->node_data->getType($expr);

        return $type !== null && self::isNoObject($type);
    }

    /**
     * @param array<string, true> $seen the recursive types it is in, by id
     * @psalm-mutation-free
     */
    private static function holdsNoObject(Union $type, array $seen = []): bool
    {
        if ($type instanceof RecursiveUnion) {
            $id = $type->getId();

            if (isset($seen[$id])) {
                return true;
            }

            $seen[$id] = true;
        }

        return self::isNoObject($type) && array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => match (true) {
                $atomic instanceof TArray => self::holdsNoObject($atomic->type_params[1], $seen),
                $atomic instanceof TKeyedArray => self::holdsNoObject($atomic->getGenericValueType(), $seen),
                default => true,
            },
        );
    }

    /**
     * @psalm-mutation-free
     */
    public static function isNoObject(Union $type): bool
    {
        return array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof Atomic\Scalar
                || $atomic instanceof TArray
                || $atomic instanceof TKeyedArray
                || $atomic instanceof TNull
                || $atomic instanceof TVoid
                || $atomic instanceof TNever
                || $atomic instanceof TResource,
        );
    }

    /**
     * What a call that is given what is read evaluates before: its arguments, and the object whose method is called,
     * which is no value code is run for
     *
     * @return list<Node>
     */
    private function getOperands(Expr\CallLike $call): array
    {
        $operands = $call->isFirstClassCallable() ? [] : $call->getArgs();
        $object = $call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall ? $call->var : null;

        while ($object instanceof Expr\PropertyFetch
            && $object->name instanceof Node\Identifier
            && $this->hasNoMagicGet($object->var)
        ) {
            $object = $object->var;
        }

        if ($object !== null && !($object instanceof Expr\Variable && is_string($object->name))) {
            $operands[] = $object;
        }

        if ($call instanceof Expr\FuncCall && $call->name instanceof Expr) {
            $operands[] = $call->name;
        }

        return $operands;
    }

    private function hasNoMagicGet(Expr $object): bool
    {
        $type = $this->statements_analyzer->node_data->getType($object);
        $codebase = $this->statements_analyzer->codebase;

        return $type !== null && array_all(
            $type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TNamedObject
                && !$codebase->methodExists($atomic->value . '::__get'),
        );
    }

    /**
     * What the node runs, but for a branch that ends the function without the read: it can't come before the read
     *
     * @return list<Node>
     */
    private function getRunChildren(Node $node): array
    {
        if (!$node instanceof Stmt\If_ && !$node instanceof Stmt\ElseIf_ && !$node instanceof Stmt\Else_) {
            return self::getChildren($node);
        }

        $stmts = $node->stmts;
        $last = end($stmts);
        $ends_function = $last instanceof Stmt\Return_
            || ($last instanceof Stmt\Expression
                && ($last->expr instanceof Expr\Throw_ || $last->expr instanceof Expr\Exit_));

        if (!$ends_function
            || array_any($stmts, fn(Node $stmt): bool => self::holds($stmt, $this->read))
            || self::findInBody(
                $stmts,
                static fn(Node $stmt): bool => $stmt instanceof Stmt\Break_ || $stmt instanceof Stmt\Continue_,
            ) !== []
        ) {
            return self::getChildren($node);
        }

        return [
            ...($node instanceof Stmt\Else_ ? [] : [$node->cond]),
            ...($node instanceof Stmt\If_ ? $node->elseifs : []),
            ...($node instanceof Stmt\If_ && $node->else !== null ? [$node->else] : []),
        ];
    }

    /**
     * What is evaluated to find what is written: the offsets of `$a[f()][$b]`, or what holds the property
     *
     * @return list<Expr>
     */
    private static function getOffsets(Expr $target): array
    {
        $offsets = [];

        while ($target instanceof Expr\ArrayDimFetch) {
            if ($target->dim !== null) {
                $offsets[] = $target->dim;
            }

            $target = $target->var;
        }

        if ($target instanceof Expr\PropertyFetch && $target->name instanceof Node\Identifier) {
            $target = $target->var;
        }

        return $target instanceof Expr\Variable && is_string($target->name) ? $offsets : [...$offsets, $target];
    }

    /**
     * Where the function first mentions the item: the check is there, or after. isset() says nothing of the taints of
     * its operand, nor does an assignment of the value to another variable.
     *
     * @param array<Stmt> $stmts
     */
    private static function getFirstMention(
        array $stmts,
        Expr $read,
        string $key,
        StatementsAnalyzer $statements_analyzer,
    ): ?int {
        $ignored = [];
        $from = null;

        foreach (self::findInBody($stmts, static fn(Node $node): bool => $node instanceof Expr\ArrayDimFetch
            || $node instanceof Expr\Isset_
            || $node instanceof Expr\Assign) as $node) {
            if ($node instanceof Expr\Isset_) {
                foreach ($node->vars as $var) {
                    $ignored[spl_object_id($var)] = true;
                }
            } elseif ($node instanceof Expr\Assign) {
                $ignored[spl_object_id($node->expr)] = true;
            } elseif ($node instanceof Expr\ArrayDimFetch
                && !isset($ignored[spl_object_id($node)])
                && $node->getStartFilePos() < ($from ?? $read->getStartFilePos())
                && ExpressionIdentifier::getExtendedVarId(
                    $node,
                    $statements_analyzer->getFQCLN(),
                    $statements_analyzer,
                ) === $key
            ) {
                $from = $node->getStartFilePos();
            }
        }

        return $from;
    }

    /**
     * The nodes holding $target, the outermost one first; null if it isn't in the statements
     *
     * @param array<Node> $nodes
     * @return list<Node>|null
     */
    private static function getPathTo(array $nodes, Node $target): ?array
    {
        $path = [];

        while (true) {
            $holder = null;

            foreach ($nodes as $node) {
                if ($node === $target) {
                    return $path;
                }

                if (self::holds($node, $target)) {
                    $holder = $node;

                    break;
                }
            }

            if ($holder === null || $holder instanceof Node\FunctionLike || $holder instanceof Stmt\ClassLike) {
                return null;
            }

            $path[] = $holder;
            $nodes = self::getChildren($holder);
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function holds(Node $node, Node $other): bool
    {
        return $node->getStartFilePos() <= $other->getStartFilePos()
            && $node->getEndFilePos() >= $other->getEndFilePos();
    }

    /**
     * @psalm-mutation-free
     */
    private static function isLoop(Node $node): bool
    {
        return $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_
            || $node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_;
    }

    /**
     * @psalm-mutation-free
     */
    private static function isAt(Node $node, int $position): bool
    {
        return $node->getStartFilePos() <= $position && $node->getEndFilePos() >= $position;
    }

    /**
     * Whether $case is the `default` of the switch or match, which runs after the conditions of all the cases
     *
     * @psalm-mutation-free
     * @psalm-assert-if-true Node $case
     */
    private static function isDefaultOf(Node $node, ?Node $case): bool
    {
        return ($node instanceof Stmt\Switch_ && $case instanceof Stmt\Case_ && $case->cond === null)
            || ($node instanceof Expr\Match_ && $case instanceof Node\MatchArm && $case->conds === null);
    }

    /**
     * Whether each turn of the loop runs what is at $position again
     */
    private static function isRepeatedIn(Node $loop, int $position): bool
    {
        $repeated = match (true) {
            $loop instanceof Stmt\While_, $loop instanceof Stmt\Do_ => [$loop->cond, ...$loop->stmts],
            $loop instanceof Stmt\For_ => $loop->stmts,
            $loop instanceof Stmt\Foreach_ => $loop->stmts,
            default => [],
        };

        return array_any($repeated, static fn(Node $node): bool => self::isAt($node, $position));
    }

    /**
     * The nodes of the function, without those of the functions and classes declared in it
     *
     * @param array<Node> $nodes
     * @param callable(Node): bool $filter
     * @return list<Node>
     */
    private static function findInBody(array $nodes, callable $filter): array
    {
        $found = [];
        $stack = array_reverse($nodes);

        while ($stack !== []) {
            $node = array_pop($stack);

            if ($filter($node)) {
                $found[] = $node;
            }

            if ($node instanceof Expr\Closure) {
                // what it captures is a part of the function
                $children = $node->uses;
            } elseif ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                $children = [];
            } else {
                $children = self::getChildren($node);
            }

            foreach (array_reverse($children) as $child) {
                $stack[] = $child;
            }
        }

        return $found;
    }

    /**
     * @return list<Node>
     */
    private static function getChildren(Node $node): array
    {
        $children = [];

        foreach ($node->getSubNodeNames() as $name) {
            /** @var mixed $child */
            $child = $node->$name;

            foreach (is_array($child) ? $child : [$child] as $item) {
                if ($item instanceof Node) {
                    $children[] = $item;
                }
            }
        }

        return $children;
    }

    /**
     * @param list<class-string<Node>> $classes
     * @psalm-pure
     */
    private static function isOneOf(Node $node, array $classes): bool
    {
        return array_any($classes, static fn(string $class): bool => $node instanceof $class);
    }

    /**
     * @psalm-mutation-free
     */
    private static function getRootName(Expr $expr): ?string
    {
        while ($expr instanceof Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }

        return $expr instanceof Expr\Variable && is_string($expr->name) ? $expr->name : null;
    }
}
