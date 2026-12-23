<?php

declare(strict_types=1);

namespace Psalm\Internal\Provider\AddRemoveTaints;

use Generator;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\BitwiseAnd;
use PhpParser\Node\Expr\BinaryOp\BitwiseOr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\StaticVar;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Global_;
use PhpParser\Node\Stmt\Static_;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Analyzer\TraitAnalyzer;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Type\IntMask;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Union;
use ReflectionClass;

use function array_map;
use function array_values;
use function class_exists;
use function constant;
use function in_array;
use function interface_exists;
use function is_array;
use function is_int;
use function is_string;
use function spl_object_id;
use function strtolower;

/**
 * The bits of the flags of a call, which tell the escapes it does. Only a compile-time constant expression tells them:
 * an int literal, a builtin constant (no code can redefine one), a class constant whose declared value is such an
 * expression, a variable of a function-like only ever assigned such expressions, and `|`, `&` and ternaries of them.
 * Anything else (a property, a parameter, a call) may hold any bits whatever its inferred type, which an assert()
 * compiled out in production, a `@var`, a `@param` with a suppressed or baselined wrong caller or a `$$name` write can
 * make a literal the runtime value doesn't have.
 *
 * So a taint is only removed for the bits a constant expression has, while the taints given back by the bits a value
 * may have go by its inferred type: there, an unknown type gives back more.
 *
 * @internal
 */
final class ConstantFlags
{
    /** The bits of a value that isn't constant: it has none for sure, and may have any */
    private const UNKNOWN = [0, -1];

    /** The builtin functions taking flags, which take all of their arguments by value */
    private const FLAG_FUNCTIONS = [
        'html_entity_decode',
        'htmlentities',
        'htmlspecialchars',
        'htmlspecialchars_decode',
        'json_decode',
        'json_encode',
    ];

    /**
     * The scope expressions are read in
     *
     * @param ?string $self the name of the class of `self::`
     * @param ?StatementsAnalyzer $statements_analyzer the analyzer of the code the expressions are in, null for the
     *                                                 value of a constant, which has no variable and no `static::`
     * @psalm-mutation-free
     */
    private function __construct(
        private readonly Codebase $codebase,
        private readonly ?string $self,
        private readonly ?StatementsAnalyzer $statements_analyzer = null,
    ) {
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function inCode(StatementsAnalyzer $statements_analyzer): self
    {
        // self:: is the class of a method only: a closure may be bound to another scope, and the self:: of a trait
        // method is each class using it
        $source = $statements_analyzer->getSource();
        $class = $source instanceof MethodAnalyzer && !$source->getSource() instanceof TraitAnalyzer
            ? $source->getFQCLN()
            : null;

        return new self($statements_analyzer->codebase, $class, $statements_analyzer);
    }

    /**
     * The bits every value of the expression has, and those its values may have
     *
     * @return array{int, int}
     */
    public static function getBits(StatementsAnalyzer $statements_analyzer, Expr $expr): array
    {
        return self::inCode($statements_analyzer)->getExpressionBits($expr, []);
    }

    /**
     * The bits every value of the type of the flags of a call PHP code doesn't make has (see
     * Codebase::addTaintedCall()), and those its values may have: there is no expression to read, only the type the
     * plugin wiring the call gives, an int literal or a union of them telling the bits
     *
     * @return array{int, int}
     * @psalm-pure
     */
    public static function getTypeBits(?Union $type): array
    {
        if ($type === null || !$type->allIntLiterals()) {
            return [0, $type !== null ? IntMask::getPossibleBits($type) ?? -1 : -1];
        }

        $certain = -1;
        $possible = 0;

        foreach ($type->getLiteralInts() as $literal) {
            $certain &= $literal->value;
            $possible |= $literal->value;
        }

        return [$certain, $possible];
    }

    /**
     * @param array<string, true> $visited the class constants and variables being evaluated, against cycles
     * @return array{int, int}
     */
    private function getExpressionBits(Expr $expr, array $visited): array
    {
        if ($expr instanceof Int_) {
            return [$expr->value, $expr->value];
        }

        if ($expr instanceof ConstFetch) {
            return $this->getConstantBits($expr->name, $visited);
        }

        if ($expr instanceof ClassConstFetch) {
            return $this->getClassConstantBits($expr, $visited);
        }

        if ($expr instanceof BitwiseOr || $expr instanceof BitwiseAnd) {
            [$left_certain, $left_possible] = $this->getExpressionBits($expr->left, $visited);
            [$right_certain, $right_possible] = $this->getExpressionBits($expr->right, $visited);

            return $expr instanceof BitwiseOr
                ? [$left_certain | $right_certain, $left_possible | $right_possible]
                : [$left_certain & $right_certain, $left_possible & $right_possible];
        }

        if ($expr instanceof Ternary) {
            // the value is one of the branches: the first one of `?:` is the condition
            [$if_certain, $if_possible] = $this->getExpressionBits($expr->if ?? $expr->cond, $visited);
            [$else_certain, $else_possible] = $this->getExpressionBits($expr->else, $visited);

            return [$if_certain & $else_certain, $if_possible | $else_possible];
        }

        if ($expr instanceof Variable && is_string($expr->name)) {
            return $this->getVariableBits($expr, $expr->name, $visited);
        }

        return self::UNKNOWN;
    }

    /**
     * A variable of a function-like that is only ever written by assignments of constant expressions has the bits
     * all of them have. Its inferred type, an int, tells it is set before it is read.
     *
     * @param array<string, true> $visited
     * @return array{int, int}
     */
    private function getVariableBits(Variable $variable, string $name, array $visited): array
    {
        if ($this->statements_analyzer === null) {
            return self::UNKNOWN;
        }

        $type = $this->statements_analyzer->node_data->getType($variable);
        // a closure and the code around it may have different variables of the same name
        $id = spl_object_id($this->statements_analyzer) . '$' . $name;

        if ($type === null
            || !$type->isInt()
            || $type->possibly_undefined
            || $type->possibly_undefined_from_try
            || isset($visited[$id])
        ) {
            return self::UNKNOWN;
        }

        $assigned = self::getAssignedValues($this->statements_analyzer, $name);

        if ($assigned === null || $assigned === []) {
            return self::UNKNOWN;
        }

        $visited[$id] = true;
        $certain = -1;
        $possible = 0;

        foreach ($assigned as [$value, $analyzer]) {
            [$value_certain, $value_possible] = self::inCode($analyzer)->getExpressionBits($value, $visited);
            $certain &= $value_certain;
            $possible |= $value_possible;
        }

        return [$certain, $possible];
    }

    /**
     * The values the plain assignments of the function-like give the variable, or null if anything else may write
     * it: a parameter, a closure `use` by reference, a reference, a by-reference argument, a loop, `unset()`,
     * `global`, `static`, `catch`, `$$name`, `extract()`, `eval()` or an included file. A closure `use` by value and
     * an arrow function copy the variable of the function-like around them when they are created, so its values are
     * those of that variable too.
     *
     * @return list<array{Expr, StatementsAnalyzer}>|null the values, each with the analyzer of the code it is in
     */
    private static function getAssignedValues(StatementsAnalyzer $statements_analyzer, string $name): ?array
    {
        $source = $statements_analyzer->getSource();

        if (!$source instanceof FunctionLikeAnalyzer) {
            return $source instanceof FileAnalyzer || $source instanceof NamespaceAnalyzer
                ? self::getGlobalAssignedValues($statements_analyzer, $name)
                : null;
        }

        $function = $source->getFunctionLikeNode();

        foreach ($function->getParams() as $param) {
            if ($param->var instanceof Variable && $param->var->name === $name) {
                return null;
            }
        }

        $captured = $function instanceof ArrowFunction;

        if ($function instanceof Closure) {
            foreach ($function->uses as $use) {
                if ($use->var->name === $name) {
                    if ($use->byRef) {
                        return null;
                    }

                    $captured = true;
                }
            }
        }

        $assigned = self::getValuesAssignedIn(
            $statements_analyzer,
            $function instanceof ArrowFunction ? [$function->expr] : $function->getStmts() ?? [],
            $name,
        );

        if ($assigned === null || !$captured) {
            return $assigned;
        }

        $outer = $source->getSource();
        $outer_assigned = $outer instanceof StatementsAnalyzer ? self::getAssignedValues($outer, $name) : null;

        return $outer_assigned === null ? null : [...$assigned, ...$outer_assigned];
    }

    /**
     * The values the plain assignments of the code outside of the function-likes of the file give the variable, or
     * null if anything else may write it: also a function sharing it with `global` or `$GLOBALS`
     *
     * @return list<array{Expr, StatementsAnalyzer}>|null
     */
    private static function getGlobalAssignedValues(StatementsAnalyzer $statements_analyzer, string $name): ?array
    {
        foreach (FileStorageProvider::getAll() as $file_storage) {
            if ($file_storage->has_dynamic_global || isset($file_storage->global_variables[$name])) {
                return null;
            }
        }

        return self::getValuesAssignedIn(
            $statements_analyzer,
            $statements_analyzer->codebase->getStatementsForFile($statements_analyzer->getFilePath()),
            $name,
        );
    }

    /**
     * @param array<Node> $nodes
     * @return list<array{Expr, StatementsAnalyzer}>|null
     */
    private static function getValuesAssignedIn(
        StatementsAnalyzer $statements_analyzer,
        array $nodes,
        string $name,
    ): ?array {
        $assigned = [];

        foreach ($nodes as $node) {
            if (!self::collectAssignedValues($statements_analyzer, $node, $name, $assigned)) {
                return null;
            }
        }

        return $assigned;
    }

    /**
     * @param list<array{Expr, StatementsAnalyzer}> $assigned
     * @return bool false if the node may write the variable otherwise than by a plain assignment
     */
    private static function collectAssignedValues(
        StatementsAnalyzer $statements_analyzer,
        Node $node,
        string $name,
        array &$assigned,
    ): bool {
        if ($node instanceof Closure) {
            foreach ($node->uses as $use) {
                if ($use->byRef && $use->var->name === $name) {
                    return false;
                }
            }

            return true;
        }

        // their variables are their own
        if ($node instanceof FunctionLike || $node instanceof ClassLike) {
            return true;
        }

        if (ExpressionIdentifier::mayWriteAnyVariable($node)) {
            return false;
        }

        if ($node instanceof Assign && $node->var instanceof Variable && $node->var->name === $name) {
            $assigned[] = [$node->expr, $statements_analyzer];

            return self::collectAssignedValues($statements_analyzer, $node->expr, $name, $assigned);
        }

        $targets = match (true) {
            $node instanceof Assign,
            $node instanceof AssignOp,
            $node instanceof PreInc,
            $node instanceof PreDec,
            $node instanceof PostInc,
            $node instanceof PostDec => [$node->var],
            $node instanceof AssignRef => [$node->var, $node->expr],
            $node instanceof Foreach_ => [$node->keyVar, $node->valueVar, $node->byRef ? $node->expr : null],
            $node instanceof Unset_,
            $node instanceof Global_ => $node->vars,
            $node instanceof Static_ => array_map(static fn(StaticVar $var): Variable => $var->var, $node->vars),
            $node instanceof Catch_ => [$node->var],
            $node instanceof ArrayItem && $node->byRef => [$node->value],
            $node instanceof CallLike && !$node->isFirstClassCallable()
                && !self::takesFlagsByValue($statements_analyzer, $node)
                    => array_map(static fn(Arg $arg): Expr => $arg->value, $node->getArgs()),
            default => [],
        };

        foreach ($targets as $target) {
            if ($target !== null && (new NodeFinder())->findFirst(
                $target,
                static fn(Node $found): bool => $found instanceof Variable && $found->name === $name,
            ) !== null) {
                return false;
            }
        }

        foreach ($node->getSubNodeNames() as $sub_node_name) {
            /** @var mixed $sub_node */
            $sub_node = $node->$sub_node_name;

            /** @var mixed $child */
            foreach (is_array($sub_node) ? $sub_node : [$sub_node] as $child) {
                if ($child instanceof Node
                    && !self::collectAssignedValues($statements_analyzer, $child, $name, $assigned)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Whether the call is one of a builtin function that takes its flags, and every other argument, by value
     */
    private static function takesFlagsByValue(StatementsAnalyzer $statements_analyzer, CallLike $call): bool
    {
        if (!$call instanceof FuncCall || !$call->name instanceof Name) {
            return false;
        }

        $function_id = strtolower($call->name->getLast());

        return in_array($function_id, self::FLAG_FUNCTIONS, true)
            && FunctionCallAnalyzer::callsGlobalFunction($statements_analyzer, $call->name, $function_id);
    }

    /**
     * The bits of a constant: a builtin one, which no code can declare again, or one the project declares once, by a
     * statement of a file or namespace. The name resolver leaves an unqualified name in a namespace without
     * `use const` unresolved: it is the constant of the namespace if one is declared, else the global one. A define()
     * whose name psalm doesn't know isn't taken to declare the constant of the namespace: else one in a library would
     * make every builtin flag of a namespace unknown.
     *
     * @param array<string, true> $visited
     * @return array{int, int}
     */
    private function getConstantBits(Name $name, array $visited): array
    {
        $resolved_name = (string) $name->getAttribute('resolvedName');

        if ($resolved_name === '') {
            $namespaced_name = (string) $name->getAttribute('namespacedName');

            if ($namespaced_name === '' || self::countConstantDeclarations($namespaced_name, false) !== 0) {
                return self::UNKNOWN;
            }

            $resolved_name = $name->toString();
        }

        $value = self::getBuiltinConstant($resolved_name);

        if ($value !== null) {
            return [$value, $value];
        }

        $id = 'const ' . CodeUseGraph::constantMemberId($resolved_name);

        if (isset($visited[$id]) || self::countConstantDeclarations($resolved_name) !== 1) {
            return self::UNKNOWN;
        }

        $value = $this->getDeclaredConstantValue($resolved_name);

        if ($value === null) {
            return self::UNKNOWN;
        }

        $visited[$id] = true;

        return (new self($this->codebase, null))->getExpressionBits($value, $visited);
    }

    /**
     * The value of a builtin int constant
     */
    private static function getBuiltinConstant(string $name): ?int
    {
        if (!ConstFetchAnalyzer::isProvidedByPhp($name)) {
            return null;
        }

        // silenced, as reading a deprecated constant emits E_DEPRECATED
        /** @var mixed */
        $value = @constant($name);

        return is_int($value) ? $value : null;
    }

    /**
     * How many `const` statements and define() calls of the code psalm scanned declare the global constant, or null
     * if a define() call may declare a name psalm doesn't know (unless $count_dynamic is false)
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function countConstantDeclarations(string $name, bool $count_dynamic = true): ?int
    {
        $const_id = CodeUseGraph::constantMemberId($name);
        $count = 0;

        foreach (FileStorageProvider::getAll() as $file_storage) {
            if ($count_dynamic && $file_storage->has_dynamic_define) {
                return null;
            }

            $count += $file_storage->declared_constants[$const_id] ?? 0;
        }

        return $count;
    }

    /**
     * The value of the global constant a `const` statement or a define() call declares, as a statement of a file or
     * namespace of the project, not of a stub, that runs (see getStatementsThatRun())
     */
    private function getDeclaredConstantValue(string $name): ?Expr
    {
        $const_id = CodeUseGraph::constantMemberId($name);

        foreach (FileStorageProvider::getAll() as $file_storage) {
            if (!isset($file_storage->declared_constants[$const_id])) {
                continue;
            }

            if ($this->codebase->scanner->isStubFile($file_storage->file_path)) {
                return null;
            }

            foreach ($this->getStatementsThatRun($file_storage->file_path) as $namespace => $declaration) {
                $value = self::getConstantValueOfDeclaration($declaration, $namespace, $const_id);

                if ($value !== null) {
                    return $value;
                }
            }

            return null;
        }

        return null;
    }

    /**
     * The value the statement gives the constant if it is a `const` statement or a call of the builtin define()
     * declaring it
     */
    private static function getConstantValueOfDeclaration(Node $declaration, string $namespace, string $const_id): ?Expr
    {
        if ($declaration instanceof Stmt\Const_) {
            foreach ($declaration->consts as $const) {
                if (CodeUseGraph::constantMemberId($namespace . $const->name->name) === $const_id) {
                    return $const->value;
                }
            }

            return null;
        }

        if (!$declaration instanceof Expression
            || !$declaration->expr instanceof FuncCall
            || !$declaration->expr->name instanceof Name
            || $declaration->expr->isFirstClassCallable()
            || $declaration->expr->name->toLowerString() !== 'define'
        ) {
            return null;
        }

        // an unqualified name in a namespace calls the function of the namespace if it has one
        $namespaced_name = (string) $declaration->expr->name->getAttribute('namespacedName');

        if ($namespaced_name !== '') {
            foreach (FileStorageProvider::getAll() as $file_storage) {
                if (isset($file_storage->declaring_function_ids[strtolower($namespaced_name)])) {
                    return null;
                }
            }
        }

        $args = $declaration->expr->getArgs();
        $constant_name = ArgumentsAnalyzer::getArgByPositionOrName($args, 0, 'constant_name')?->value;

        return $constant_name instanceof String_ && CodeUseGraph::constantMemberId($constant_name->value) === $const_id
            ? ArgumentsAnalyzer::getArgByPositionOrName($args, 1, 'value')?->value
            : null;
    }

    /**
     * The bits of the value declared for the constant, in the scope of its declaration
     *
     * @param array<string, true> $visited
     * @return array{int, int}
     */
    private function getClassConstantBits(ClassConstFetch $fetch, array $visited): array
    {
        if (!$fetch->class instanceof Name
            || !$fetch->name instanceof Identifier
            // class_alias() may give any class any name
            || self::hasDynamicClassAlias()
        ) {
            return self::UNKNOWN;
        }

        $scope = $fetch->class->toLowerString();

        if ($scope === 'self' || $scope === 'static' || $scope === 'parent') {
            $self = $this->self !== null ? $this->getClass($this->self) : null;
            $class = match ($scope) {
                'self' => $self,
                'static' => $this->statements_analyzer !== null ? $self : null,
                'parent' => $self !== null && $self->parent_class !== null
                    ? $this->getClass($self->parent_class)
                    : null,
            };
        } else {
            $class = $this->getNamedClass($fetch->class);
        }

        if ($class === null) {
            return self::UNKNOWN;
        }

        $name = $fetch->name->name;
        $constant = $class->constants[$name] ?? null;
        $id = strtolower($class->name) . '::' . $name;

        if ($constant === null
            || isset($visited[$id])
            // static:: is the class of the call only where no class extending it can redeclare the constant: a
            // natively final class or constant (a class with a docblock @final can have one)
            || ($scope === 'static' && !($class->final && !$class->final_from_docblock) && !$constant->final)
        ) {
            return self::UNKNOWN;
        }

        // the class or interface declaring the constant gives the self:: and parent:: of its value: one a trait
        // declares isn't found, the self:: of its value being the class using it
        $declaring_class = $this->codebase->classlikes->getConstantDeclaringStorage($class, $name);
        $visited[$id] = true;

        foreach ($this->getKnownDeclaration($declaring_class)?->getConstants() ?? [] as $declaration) {
            foreach ($declaration->consts as $const) {
                if ($const->name->name === $name) {
                    return (new self($this->codebase, $declaring_class->name))
                        ->getExpressionBits($const->value, $visited);
                }
            }
        }

        return self::UNKNOWN;
    }

    /**
     * Whether a class_alias() call of the code psalm scanned may give a class a name it doesn't know
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function hasDynamicClassAlias(): bool
    {
        foreach (FileStorageProvider::getAll() as $file_storage) {
            if ($file_storage->has_dynamic_class_alias) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a class_alias() call of the code psalm scanned gives a class the name, whatever the class: one it
     * skips, or that aliases a class it doesn't know, isn't one of its aliases
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function isPossibleClassAlias(string $name): bool
    {
        $name_lc = strtolower($name);

        foreach (FileStorageProvider::getAll() as $file_storage) {
            if (isset($file_storage->possible_class_aliases[$name_lc])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The class of the name, unless it is a name class_alias() gives a class, which may be another one at runtime
     */
    private function getNamedClass(Name $class_name): ?ClassLikeStorage
    {
        $name = $class_name->getAttribute('resolvedName');

        if (!is_string($name)
            || $this->codebase->classlikes->isClassAlias($name)
            || self::isPossibleClassAlias($name)
        ) {
            return null;
        }

        $class = $this->getClass($name);

        return $class !== null && strtolower($class->name) === strtolower($name) ? $class : null;
    }

    /**
     * A class whose declaration psalm knows is the one that runs, and so are those of the classes and interfaces it
     * extends or implements: else, a `parent::` or an inherited constant may be another one at runtime. It is not a
     * trait, whose self:: is the class using it.
     */
    private function getClass(string $name): ?ClassLikeStorage
    {
        $provider = $this->codebase->classlike_storage_provider;

        if (!$provider->has($name)) {
            return null;
        }

        $class = $provider->get($name);

        if ($class->is_trait || $this->getKnownDeclaration($class) === null) {
            return null;
        }

        foreach ([
            ...array_values($class->parent_classes),
            ...array_values($class->class_implements),
            ...array_values($class->parent_interfaces),
        ] as $ancestor) {
            if (!self::isBuiltinClass($ancestor)
                && (!$provider->has($ancestor) || $this->getKnownDeclaration($provider->get($ancestor)) === null)
            ) {
                return null;
            }
        }

        return $class;
    }

    /**
     * The declaration of the class if it is one of the project, not a stub, declared once, by a statement of its file
     * or namespace (not in a condition or a function-like) that runs (see getStatementsThatRun())
     */
    private function getKnownDeclaration(ClassLikeStorage $class): ?ClassLike
    {
        $location = $class->stmt_location;

        if (!$class->user_defined
            || $class->stubbed
            // a duplicate declaration is a visitor issue
            || $class->has_visitor_issues
            || $location === null
        ) {
            return null;
        }

        foreach ($this->getStatementsThatRun($location->file_path) as $declaration) {
            if ($declaration instanceof ClassLike && $declaration->getStartFilePos() === $location->raw_file_start) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * The statements of the file, its namespaces and `declare` blocks that PHP runs when it includes it: those before
     * the first one that may end it. A class after it may not be declared: PHP declares one while compiling the file
     * only if it has no interface or trait and its parent, if any, is already declared, else when the declaration
     * runs. Another declaration may then give its name other constants, so no class after it is known.
     *
     * @return Generator<string, Stmt>
     */
    private function getStatementsThatRun(string $file_path): Generator
    {
        $stmts = $this->codebase->getStatementsForFile($file_path);

        foreach (FileScanner::getTopLevelStatements($stmts) as $namespace => $stmt) {
            if (self::mayEndFile($stmt)) {
                return;
            }

            yield $namespace => $stmt;
        }
    }

    /**
     * Whether the node may end the file: a `return`, `exit`, `throw` or `__halt_compiler()` out of a function-like,
     * also in a condition. Any call may also throw, which isn't taken to end it.
     */
    private static function mayEndFile(Node $node): bool
    {
        if ($node instanceof Stmt\Return_
            || $node instanceof Expr\Exit_
            || $node instanceof Expr\Throw_
            || $node instanceof Stmt\HaltCompiler
        ) {
            return true;
        }

        // their statements don't run as those of the file
        if ($node instanceof FunctionLike || $node instanceof ClassLike) {
            return false;
        }

        foreach ($node->getSubNodeNames() as $sub_node_name) {
            /** @var mixed $sub_node */
            $sub_node = $node->$sub_node_name;

            /** @var mixed $child */
            foreach (is_array($sub_node) ? $sub_node : [$sub_node] as $child) {
                if ($child instanceof Node && self::mayEndFile($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether the class or interface is one of PHP, which no code can declare again
     *
     * @psalm-pure
     */
    private static function isBuiltinClass(string $name): bool
    {
        return (class_exists($name, false) || interface_exists($name, false))
            && (new ReflectionClass($name))->isInternal();
    }
}
