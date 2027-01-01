<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

use Exception;
use LogicException;
use Override;
use PhpParser;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Codebase;
use Psalm\DocComment;
use Psalm\Exception\CodeException;
use Psalm\FileSource;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\EventDispatcher;
use Psalm\Internal\PhpVisitor\Reflector\AttributeResolver;
use Psalm\Internal\PhpVisitor\Reflector\ClassLikeNodeScanner;
use Psalm\Internal\PhpVisitor\Reflector\ExpressionResolver;
use Psalm\Internal\PhpVisitor\Reflector\ExpressionScanner;
use Psalm\Internal\PhpVisitor\Reflector\FunctionLikeNodeScanner;
use Psalm\Internal\PhpVisitor\Reflector\StringStartScanner;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\DocblockParser;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\PhpStormMetaScanner;
use Psalm\Internal\Type\LegacyEmptyArrayFinder;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\LegacySyntax;
use Psalm\Issue\TaintedInput;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Union;
use SplObjectStorage;
use UnexpectedValueException;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_intersect_key;
use function array_key_last;
use function array_pop;
use function array_replace;
use function array_search;
use function array_slice;
use function array_unshift;
use function count;
use function defined;
use function end;
use function implode;
use function in_array;
use function is_string;
use function max;
use function preg_match;
use function preg_replace;
use function reset;
use function spl_object_id;
use function str_contains;
use function strpos;
use function strtolower;
use function substr;
use function substr_count;
use function trim;

/**
 * @internal
 */
final class ReflectorVisitor extends PhpParser\NodeVisitorAbstract implements FileSource
{
    private const BRANCH_NODES = [
        PhpParser\Node\Stmt\If_::class => true,
        PhpParser\Node\Stmt\ElseIf_::class => true,
        PhpParser\Node\Stmt\Case_::class => true,
        PhpParser\Node\Stmt\Catch_::class => true,
        PhpParser\Node\Stmt\For_::class => true,
        PhpParser\Node\Stmt\Foreach_::class => true,
        PhpParser\Node\Stmt\While_::class => true,
        PhpParser\Node\Stmt\Do_::class => true,
        PhpParser\Node\MatchArm::class => true,
        PhpParser\Node\Expr\Ternary::class => true,
        PhpParser\Node\Expr\BinaryOp\BooleanAnd::class => true,
        PhpParser\Node\Expr\BinaryOp\BooleanOr::class => true,
        PhpParser\Node\Expr\BinaryOp\LogicalAnd::class => true,
        PhpParser\Node\Expr\BinaryOp\LogicalOr::class => true,
        PhpParser\Node\Expr\BinaryOp\Coalesce::class => true,
        PhpParser\Node\Expr\AssignOp\Coalesce::class => true,
    ];

    private Aliases $aliases;

    private readonly string $file_path;

    private readonly bool $scan_deep;

    /**
     * @var list<FunctionLikeNodeScanner>
     */
    private array $functionlike_node_scanners = [];

    /**
     * Branching nodes counted so far, by depth in $functionlike_node_scanners (0 is the file's global code)
     *
     * @var array<int, int>
     */
    private array $branches = [0 => 0];

    private int $max_branches = 0;

    /**
     * @var array<ClassLikeNodeScanner>
     */
    private array $classlike_node_scanners = [];

    /**
     * For each class-like being scanned, the number of function-likes around the innermost named one: a named class
     * has no access to their templates
     *
     * @var list<int>
     */
    private array $hidden_functionlike_counts = [];

    private ?Name $namespace_name = null;

    /**
     * Whether the statements being visited are not scanned, because they do not run at the analysed PHP version or
     * when the dependencies they check for exist
     */
    private bool $skip_if_descendants = false;

    /**
     * The outermost function or class that is not scanned around the node
     */
    private ?PhpParser\Node\Stmt $skipped_declaration = null;

    /**
     * The last expression statement entered: its docblock describes its expression
     */
    private ?PhpParser\Node\Stmt\Expression $expression_statement = null;

    /**
     * The node that ends the skipped statements: entering an elseif or else, or leaving an if. Null when they last
     * until the end of the file, after a `return`.
     */
    private ?PhpParser\Node $skip_until = null;

    /**
     * A function or class declared after a top-level `return`, outside of any statement: PHP declares it when it
     * compiles the file, unless the file declared the class before the `return`
     */
    private ?PhpParser\Node\Stmt $hoisted_declaration = null;

    /**
     * @var array<lowercase-string, true> the classes the file being scanned has declared
     */
    private array $scanned_classlikes = [];

    /**
     * @var list<array{if: PhpParser\Node\Stmt\If_, taken: bool, all_false: bool}> the top-level ifs being visited:
     *      whether the branches after the current one are not reached, and whether every condition before the one
     *      taken is known to be false. The current branch is known to run when both are true.
     */
    private array $if_chains = [];

    /**
     * How many statements that may not run (an `if`, a loop, a `switch` or a `try`) enclose the node
     */
    private int $conditional_depth = 0;

    /**
     * The kind (the declaration keyword) of the classes, interfaces and enums the file has declared so far outside
     * of any statement that may not run, keyed by their lowercase name
     *
     * @var array<lowercase-string, 'class'|'interface'|'enum'>
     */
    private array $declared_classlikes = [];

    /**
     * @var array<string, TypeAlias>
     */
    private array $type_aliases = [];

    /**
     * For each class-like being scanned, the aliases to use again after it: those its refused aliases replace
     *
     * @var list<array<string, TypeAlias>>
     */
    private array $hidden_type_aliases = [];

    /**
     * The class-like entered last, if its scanner rejected it
     */
    private ?PhpParser\Node\Stmt\ClassLike $rejected_classlike = null;

    /**
     * Start offsets of the docblocks checked for legacy syntax, as a docblock can be attached to several nodes
     *
     * @var array<int, true>
     */
    private array $checked_docblocks = [];

    private readonly EventDispatcher $eventDispatcher;

    /** Only the taint analysis reads the string starts (see TaintStore) */
    private readonly bool $scan_string_starts;

    /**
     * The docblocks of closures given by the statement, argument or array item they are in
     *
     * @var SplObjectStorage<PhpParser\Node\FunctionLike, PhpParser\Comment\Doc>
     */
    private readonly SplObjectStorage $closure_doc_comments;

    /**
     * The closures scanned so far, and those passed to a call whose body is not scanned yet (null)
     *
     * @var SplObjectStorage<Expr\Closure|Expr\ArrowFunction, ?FunctionStorage>
     */
    private readonly SplObjectStorage $closure_storages;

    /**
     * The closures and calls of callables (see ExpressionScanner::getCallables()) assigned to the local variables of
     * each function-like being scanned, by its depth, the name of the variable and their object id
     *
     * @var array<int, array<string, array<int, Expr>>>
     */
    private array $callables_of_variables = [];

    /**
     * The $referenced_classlikes, $required_classes, $required_interfaces and $required_file_paths of the file up to
     * the last call of collectReferences()
     *
     * @var array{
     *     array<lowercase-string, string>,
     *     array<lowercase-string, string>,
     *     array<lowercase-string, string>,
     *     array<lowercase-string, string>,
     * }
     */
    private array $references = [[], [], [], []];

    /**
     * @var array<lowercase-string, true>
     */
    private array $references_outside_bodies = [];

    /**
     * $conditional_depth where each function-like being scanned starts, by its depth
     *
     * @var array<int, int>
     */
    private array $functionlike_conditional_depths = [];

    public function __construct(
        private readonly Codebase $codebase,
        private readonly FileScanner $file_scanner,
        private readonly FileStorage $file_storage,
    ) {
        $this->file_path = $file_scanner->file_path;
        $this->scan_deep = $file_scanner->will_analyze;
        $this->aliases = new Aliases();
        $this->file_storage->aliases = $this->aliases;
        $this->eventDispatcher = $this->codebase->config->eventDispatcher;
        $this->scan_string_starts = $this->codebase->mayRunTaintAnalysis();
        $this->closure_doc_comments = new SplObjectStorage();
        $this->closure_storages = new SplObjectStorage();
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        // a name declares, writes and calls nothing
        if (($node instanceof Name || $node instanceof PhpParser\Node\Identifier) && $node->getComments() === []) {
            return null;
        }

        if (self::mayNotRun($node)) {
            $this->conditional_depth++;
        }

        ExpressionScanner::markDefaultDefines($node);

        if ($node instanceof PhpParser\Node\Stmt\Expression) {
            $this->expression_statement = $node;
        }

        if ($node === $this->skip_until) {
            $this->skip_if_descendants = false;
            $this->skip_until = null;
        } elseif ($this->isHoistedAfterReturn($node)) {
            $this->skip_if_descendants = false;
            $this->hoisted_declaration = $node;
        }

        // the analysis doesn't go through the declarations in skipped code either
        if ($this->scan_deep && $this->skipped_declaration === null && isset(self::BRANCH_NODES[$node::class])) {
            $depth = count($this->functionlike_node_scanners);
            $this->branches[$depth] = ($this->branches[$depth] ?? 0) + 1;
        }

        foreach ($node->getComments() as $comment) {
            if ($comment instanceof PhpParser\Comment\Doc) {
                if ($this->scan_deep) {
                    $this->reportLegacyEmptyArrays($comment);
                }

                if (!$node instanceof PhpParser\Node\Stmt\ClassLike) {
                    $this->addTypeAliasesOfDocblock($comment, $node);
                }
            }
        }

        if ($node instanceof Expr && !$node instanceof PhpParser\Node\FunctionLike) {
            if ($this->scan_string_starts && !$this->classlike_node_scanners && $node instanceof Expr\CallLike) {
                StringStartScanner::scanCall($node, $this->file_storage, $this->aliases);
            }

            ExpressionScanner::scan(
                $this->codebase,
                $this->file_scanner,
                $this->file_storage,
                $this->aliases,
                $node,
                $this->getFunctionLikeStorage(),
                $this->skip_if_descendants,
                $this->expression_statement?->expr === $node ? $this->expression_statement->getDocComment() : null,
            );
        } elseif ($node instanceof PhpParser\Node\Stmt\Namespace_) {
            $this->handleNamespace($node);
        } elseif ($node instanceof PhpParser\Node\Stmt\Use_ || $node instanceof PhpParser\Node\Stmt\GroupUse) {
            $this->handleUse($node);
        } elseif ($node instanceof PhpParser\Node\Stmt\Declare_) {
            foreach ($node->declares as $declaration) {
                if ((string) $declaration->key === 'strict_types'
                    && $declaration->value instanceof PhpParser\Node\Scalar\Int_
                    && $declaration->value->value === 1
                ) {
                    $this->file_storage->strict_types = true;
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\ClassLike) {
            if ($this->isSkippedDeclaration($node)) {
                $this->skipped_declaration ??= $node;

                return null;
            }

            if (!$this->enterClassLike($node)) {
                $this->rejected_classlike = $node;

                return self::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\TryCatch) {
            foreach ($node->catches as $catch) {
                foreach ($catch->types as $catch_type) {
                    $catch_fqcln = ClassLikeAnalyzer::getFQCLNFromNameObject($catch_type, $this->aliases);

                    if (!in_array(strtolower($catch_fqcln), ['self', 'static', 'parent'], true)) {
                        $this->codebase->scanner->queueClassLikeForScanning($catch_fqcln);
                        $this->file_storage->referenced_classlikes[strtolower($catch_fqcln)] = $catch_fqcln;
                    }
                }
            }
        } elseif ($node instanceof PhpParser\Node\FunctionLike) {
            if ($this->isSkippedDeclaration($node)) {
                if ($node instanceof PhpParser\Node\Stmt\Function_) {
                    $this->skipped_declaration ??= $node;
                }

                return null;
            }

            $this->enterFunctionLike($node);

            if (!$this->scan_deep) {
                return self::DONT_TRAVERSE_CHILDREN;
            }

            if (count($this->functionlike_node_scanners) === 1) {
                $this->collectReferences(false);
            } elseif ($node instanceof PhpParser\Node\Stmt\Function_) {
                $this->file_storage->has_declarations_in_bodies = true;
            }
        } elseif (($closure = self::getDirectClosure($node)) !== null) {
            // the closure is scanned when it is reached: the target of an assignment belongs to the enclosing
            // function-like
            $this->addDocblockOfClosure($node, $closure);

            return null;
        } elseif ($node instanceof PhpParser\Node\Stmt\Global_) {
            $this->handleGlobal($node);
        } elseif ($node instanceof PhpParser\Node\Stmt\TraitUse) {
            if ($this->skipped_declaration !== null) {
                return null;
            }

            if (!$this->classlike_node_scanners) {
                throw new LogicException('$this->classlike_node_scanners should not be empty');
            }

            end($this->classlike_node_scanners)->handleTraitUse($node);
        } elseif ($node instanceof PhpParser\Node\Stmt\Const_) {
            $this->handleConst($node);
        } elseif (!$this->skip_if_descendants
            && ($node instanceof PhpParser\Node\Stmt\If_
                || $node instanceof PhpParser\Node\Stmt\ElseIf_
                || $node instanceof PhpParser\Node\Stmt\Else_)
        ) {
            $this->handleBranch($node);
        }

        if ($doc_comment = $node->getDocComment()) {
            $this->queueClassLikesOfDocblock($doc_comment);
        }

        if (ExpressionIdentifier::isVarWrite($node)) {
            $this->recordWrite($node->var);
        } elseif ($node instanceof PhpParser\Node\Stmt\Foreach_) {
            if ($node->keyVar !== null) {
                $this->recordWrite($node->keyVar);
            }

            $this->recordWrite($node->valueVar);
        } elseif ($node instanceof PhpParser\Node\Stmt\Unset_) {
            foreach ($node->vars as $var) {
                // unsetting a whole property of `$this` leaves it uninitialized: it is not assigned
                if ($var instanceof PhpParser\Node\Expr\ArrayDimFetch
                    || ($var instanceof PhpParser\Node\Expr\PropertyFetch
                        && !$var->var instanceof PhpParser\Node\Expr\Variable)
                ) {
                    $this->recordWrite($var);
                }
            }
        }

        $this->recordWritesByReference($node);
        $this->recordExternalEffects($node);
        $this->recordCallbacks($node);

        return null;
    }

    /**
     * Whether $node is declared although the file returned before it (see $hoisted_declaration)
     *
     * @psalm-assert-if-true PhpParser\Node\Stmt $node
     * @psalm-capabilities read-props
     */
    private function isHoistedAfterReturn(PhpParser\Node $node): bool
    {
        return $this->skip_if_descendants
            && $this->skip_until === null
            && $this->conditional_depth === 0
            && !$this->functionlike_node_scanners
            && !$this->classlike_node_scanners
            && ($node instanceof PhpParser\Node\Stmt\Function_
                || ($node instanceof PhpParser\Node\Stmt\ClassLike
                    && $node->name !== null
                    && !isset($this->scanned_classlikes[
                        strtolower(Type::getFQCLNFromString($node->name->name, $this->aliases))
                    ])));
    }

    /**
     * Whether $node is not scanned, as it is in skipped code. The analysis still goes through that code: it needs the
     * closures and the anonymous classes written there, but not the named functions and classes, nor their members.
     *
     * @psalm-mutation-free
     */
    private function isSkippedDeclaration(PhpParser\Node\FunctionLike|PhpParser\Node\Stmt\ClassLike $node): bool
    {
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            return false;
        }

        if ($node instanceof PhpParser\Node\Stmt\Function_
            || ($node instanceof PhpParser\Node\Stmt\ClassLike && $node->name !== null)
        ) {
            return $this->skip_if_descendants;
        }

        return $this->skipped_declaration !== null;
    }

    private function addTypeAliasesOfDocblock(PhpParser\Comment\Doc $comment, PhpParser\Node $node): void
    {
        $report = function (Exception $e) use ($node): void {
            $this->file_storage->docblock_issues[] = new InvalidDocblock(
                $e->getMessage(),
                new CodeLocation($this->file_scanner, $node, null, true),
            );
        };

        $this->type_aliases = ClassLikeNodeScanner::addTypeAliases(
            $this->type_aliases,
            ClassLikeNodeScanner::getTypeAliasesFromComment(
                $comment,
                $this->aliases,
                $this->type_aliases,
                null,
                $report,
            ),
        );
    }

    /**
     * @return bool false if the class-like is rejected, e.g. because it is declared already
     */
    private function enterClassLike(PhpParser\Node\Stmt\ClassLike $node): bool
    {
        $classlike_node_scanner = new ClassLikeNodeScanner(
            $this->codebase,
            $this->file_storage,
            $this->file_scanner,
            $this->aliases,
            $this->namespace_name,
        );

        if ($classlike_node_scanner->start($node) === false) {
            return false;
        }

        $storage = $classlike_node_scanner->storage;

        if ($node->name !== null && $this->functionlike_node_scanners) {
            $this->file_storage->has_declarations_in_bodies = true;
        }

        if ($storage) {
            $name_lc = strtolower($storage->name);
            $this->scanned_classlikes[$name_lc] = true;

            if ($this->conditional_depth === 0
                && !$this->functionlike_node_scanners
                && !$this->classlike_node_scanners
                && !$node instanceof PhpParser\Node\Stmt\Trait_
            ) {
                $this->declared_classlikes[$name_lc] = match (true) {
                    $node instanceof PhpParser\Node\Stmt\Interface_ => 'interface',
                    $node instanceof PhpParser\Node\Stmt\Enum_ => 'enum',
                    default => 'class',
                };
            }
        }

        $this->classlike_node_scanners[] = $classlike_node_scanner;
        $this->hidden_functionlike_counts[] = $node->name
            ? count($this->functionlike_node_scanners)
            : $this->getHiddenFunctionLikeCount();

        $this->hidden_type_aliases[] = array_intersect_key(
            $this->type_aliases,
            array_filter($classlike_node_scanner->type_aliases, ClassLikeNodeScanner::isRefusedTypeAlias(...)),
        );
        $this->type_aliases = [...$this->type_aliases, ...$classlike_node_scanner->type_aliases];

        if ($storage) {
            $this->file_storage->classlike_type_aliases[strtolower($storage->name)]
                = $classlike_node_scanner->type_aliases;
        }

        return true;
    }

    private function enterFunctionLike(PhpParser\Node\FunctionLike $node): void
    {
        $classlike_storage = $this->classlike_node_scanners ? end($this->classlike_node_scanners)->storage : null;

        $functionlike_node_scanner = new FunctionLikeNodeScanner(
            $this->codebase,
            $this->file_scanner,
            $this->file_storage,
            $this->aliases,
            $this->type_aliases,
            $classlike_storage,
            // a named function is declared globally, whatever function-like it is written in
            $node instanceof PhpParser\Node\Stmt\Function_ ? [] : $this->getVisibleFunctionLikeTemplates(),
        );

        $functionlike_node_scanner->start($node, false, $this->closure_doc_comments[$node] ?? null);
        $functionlike_node_scanner->addInternalTaintSinks();
        $functionlike_node_scanner->applyTrivialConstructorCapabilities($node);

        $this->functionlike_node_scanners[] = $functionlike_node_scanner;
        $this->branches[count($this->functionlike_node_scanners)] = 0;
        $this->functionlike_conditional_depths[count($this->functionlike_node_scanners)] = $this->conditional_depth;

        $this->initWritesOnlyThisProperties($node, $functionlike_node_scanner->storage);

        if ($classlike_storage
            && $this->codebase->analysis_php_version_id >= 8_00_00
            && $node instanceof PhpParser\Node\Stmt\ClassMethod
            && strtolower($node->name->name) === '__tostring'
            && strtolower($classlike_storage->name) !== 'stringable'
        ) {
            if ($classlike_storage->is_interface) {
                $classlike_storage->parent_interfaces['stringable'] = 'Stringable';
            } else {
                $classlike_storage->class_implements['stringable'] = 'Stringable';
            }

            $this->codebase->scanner->queueClassLikeForScanning('Stringable');
        }
    }

    /**
     * Assumes that a method or closure only writes properties of `$this`, until a statement of its body says otherwise:
     * see recordExternalEffects(), which only sees the body when it is scanned deep
     */
    private function initWritesOnlyThisProperties(
        PhpParser\Node\FunctionLike $node,
        ?FunctionLikeStorage $storage,
    ): void {
        if ($node instanceof PhpParser\Node\Stmt\ClassMethod && $storage instanceof MethodStorage) {
            // the body of a stub is not what runs, and the caller may write through a reference the method returns
            $may_write_only_this = $node->stmts !== null && !$storage->stubbed && !$storage->returns_by_ref;
        } elseif (($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction)
            && $storage instanceof FunctionStorage
        ) {
            $may_write_only_this = !$node->byRef
                && !($node instanceof Expr\Closure && array_any(
                    $node->uses,
                    static fn(PhpParser\Node\ClosureUse $use): bool => $use->byRef,
                ));
        } else {
            return;
        }

        // an assignment to a variable captured or taken by reference writes the caller's variable
        $storage->writes_only_this_properties = $this->scan_deep
            && $may_write_only_this
            && !array_any($storage->params, static fn(FunctionLikeParameter $param): bool => $param->by_ref);
    }

    /**
     * The closure that is the expression of a statement, assigned by it or not, an argument or an array item
     *
     * @psalm-capabilities read-props
     */
    private static function getDirectClosure(PhpParser\Node $node): Expr\Closure|Expr\ArrowFunction|null
    {
        if ($node instanceof PhpParser\Node\Stmt\Expression) {
            $expr = $node->expr instanceof Expr\Assign ? $node->expr->expr : $node->expr;
        } elseif ($node instanceof PhpParser\Node\Arg || $node instanceof PhpParser\Node\ArrayItem) {
            $expr = $node->value;
        } else {
            return null;
        }

        return $expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction ? $expr : null;
    }

    /**
     * @param PhpParser\Node $node the statement, argument or array item $closure is in
     */
    private function addDocblockOfClosure(PhpParser\Node $node, Expr\Closure|Expr\ArrowFunction $closure): void
    {
        $doc_comment = $node->getDocComment();

        if ($doc_comment === null) {
            return;
        }

        if ($node instanceof PhpParser\Node\Stmt\Expression) {
            $this->queueClassLikesOfDocblock($doc_comment);

            // the docblock of `$f = function () {}` describes the closure, unless it types the assigned variable
            if ($node->expr instanceof Expr\Assign && preg_match('/@(?:psalm-)?var\b/', $doc_comment->getText())) {
                return;
            }
        }

        $this->closure_doc_comments[$closure] = $doc_comment;
    }

    private function handleGlobal(PhpParser\Node\Stmt\Global_ $node): void
    {
        $storage = $this->getFunctionLikeStorage();

        if ($storage === null) {
            return;
        }

        foreach ($node->vars as $var) {
            if (!$var instanceof Expr\Variable
                || !is_string($var->name)
                || $var->name === 'argv'
                || $var->name === 'argc'
            ) {
                continue;
            }

            $var_id = '$' . $var->name;

            $storage->global_variables[$var_id] = true;

            if (isset($this->codebase->config->globals[$var_id])) {
                $var_type = Type::parseString($this->codebase->config->globals[$var_id]);
                /** @psalm-suppress UnusedMethodCall */
                $var_type->queueClassLikesForScanning($this->codebase, $this->file_storage);
            }
        }
    }

    private function handleConst(PhpParser\Node\Stmt\Const_ $node): void
    {
        $var_type = null;

        // a docblock type overrides the declared value to make stub constants configurable
        $doc_comment = $node->getDocComment();
        if ($doc_comment && $this->codebase->register_stub_files) {
            // only check the first @var comment
            $var_type = CommentAnalyzer::getTypeFromComment(
                $this->codebase,
                $doc_comment,
                $this->file_scanner,
                $this->aliases,
                on_error: CommentAnalyzer::ignoreError(...),
            )[0]->type;
        }

        $deprecated = $doc_comment !== null
            && isset(DocComment::parsePreservingLength($doc_comment, true)->tags['deprecated']);
        foreach ($node->attrGroups as $attr_group) {
            foreach ($attr_group->attrs as $attr) {
                $deprecated = $deprecated || AttributeResolver::isDeprecation(
                    ClassLikeAnalyzer::getFQCLNFromNameObject($attr->name, $this->aliases),
                );
            }
        }

        foreach ($node->consts as $const) {
            $const_type = $var_type ?? SimpleTypeInferer::infer(
                $this->codebase,
                new NodeDataProvider(),
                $const->value,
                $this->aliases,
            );

            // a value depending on classes not known yet, e.g. an enum case, is resolved when it is fetched
            $unresolved = $const_type === null
                ? ExpressionResolver::getUnresolvedClassConstExpr($const->value, $this->aliases, null)
                : null;

            $const_type ??= Type::getMixed();

            // the imports of classes don't apply to the name of a constant
            $fq_const_name = ($this->aliases->namespace ?? '') !== ''
                ? $this->aliases->namespace . '\\' . $const->name->name
                : $const->name->name;

            // the constants of a namespace are known in every file, like its classes
            if (($this->codebase->register_stub_files
                || $this->codebase->register_autoload_files
                || $this->codebase->all_constants_global
                || str_contains($fq_const_name, '\\')
                ) && (!defined($fq_const_name) || !$const_type->isMixed())
            ) {
                $this->codebase->addGlobalConstantType($fq_const_name, $const_type);

                if ($deprecated) {
                    $this->codebase->addDeprecatedGlobalConstant($fq_const_name);
                }

                if ($unresolved !== null) {
                    $this->codebase->addUnresolvedGlobalConstant($fq_const_name, $unresolved);
                }
            }

            $this->codebase->scanner->registerConstant(
                $this->file_storage,
                $fq_const_name,
                $const_type,
                $const_type,
            );
            $this->file_storage->constants[$fq_const_name] = $const_type;
            $this->file_storage->declaring_constants[$fq_const_name] = $this->file_path;

            if ($deprecated) {
                $this->file_storage->deprecated_constants[$fq_const_name] = true;
            }

            if ($unresolved !== null) {
                $this->file_storage->unresolved_constants[$fq_const_name] = $unresolved;
            }
        }
    }

    /**
     * Enters a branch of a top-level if
     */
    private function handleBranch(
        PhpParser\Node\Stmt\If_|PhpParser\Node\Stmt\ElseIf_|PhpParser\Node\Stmt\Else_ $node,
    ): void {
        if ($node instanceof PhpParser\Node\Stmt\If_) {
            if ($this->functionlike_node_scanners) {
                return;
            }

            $this->if_chains[] = ['if' => $node, 'taken' => false, 'all_false' => true];

            $this->enterBranch($node->cond, $node->elseifs[0] ?? $node->else ?? $node);

            if ($node->cond instanceof Expr\ConstFetch && $node->cond->name->toLowerString() === 'false') {
                $this->addNeverDeclaredClassLikes($node->stmts);
            }

            return;
        }

        // the innermost top-level if, or null; an if in a function-like is not one
        $if = $this->if_chains ? end($this->if_chains)['if'] : null;

        if ($if === null) {
            return;
        }

        if ($node instanceof PhpParser\Node\Stmt\Else_) {
            if ($if->else === $node) {
                $this->enterBranch(null, $node);
            }

            return;
        }

        $offset = array_search($node, $if->elseifs, true);

        if ($offset !== false) {
            $this->enterBranch($node->cond, $if->elseifs[$offset + 1] ?? $if->else ?? $if);
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    private function getFunctionLikeStorage(): ?FunctionLikeStorage
    {
        return $this->functionlike_node_scanners ? end($this->functionlike_node_scanners)->storage : null;
    }

    /**
     * A call may run the closures and callables it is given, so what they write may be written by the function-like
     * making the call
     */
    private function recordCallbacks(PhpParser\Node $node): void
    {
        if (!$this->functionlike_node_scanners
            || !$node instanceof Expr\CallLike
            || $node->isFirstClassCallable()
        ) {
            return;
        }

        foreach (ExpressionScanner::getCallbacks($node, $this->aliases) as $callback) {
            foreach ($this->getAssignedCallables($callback) as $callable) {
                $this->recordCallback($callable);
            }
        }
    }

    /**
     * Records the closures and callables a variable may hold once the assignment $node has been scanned. One that may
     * not run, in a branch or a loop, or that is part of another expression, leaves what the variable held before.
     */
    private function recordCallablesOfVariable(PhpParser\Node $node): void
    {
        $assignment = $node instanceof PhpParser\Node\Stmt\Expression ? $node->expr : $node;

        if (!$this->functionlike_node_scanners
            || !$assignment instanceof Expr\Assign
            || !$assignment->var instanceof Expr\Variable
            || !is_string($assignment->var->name)
        ) {
            return;
        }

        $depth = count($this->functionlike_node_scanners);
        $callables = [];

        foreach (ExpressionScanner::getCallables($assignment->expr) as $callable) {
            $callables = [...$callables, ...$this->getAssignedCallables($callable)];
        }

        if ($node !== $assignment) {
            if ($this->conditional_depth !== ($this->functionlike_conditional_depths[$depth] ?? null)) {
                return;
            }

            unset($this->callables_of_variables[$depth][$assignment->var->name]);
        }

        foreach ($callables as $callable) {
            $this->callables_of_variables[$depth][$assignment->var->name][spl_object_id($callable)] = $callable;
        }
    }

    /**
     * The closures and callables assigned to a variable of the function-like being scanned, or to the one it captures;
     * any other expression itself
     *
     * @return array<int, Expr>
     * @psalm-mutation-free
     */
    private function getAssignedCallables(Expr $variable): array
    {
        if (!$variable instanceof Expr\Variable) {
            return [$variable];
        }

        if (!is_string($variable->name)) {
            return [];
        }

        for ($depth = count($this->functionlike_node_scanners); $depth > 0; $depth--) {
            if (isset($this->callables_of_variables[$depth][$variable->name])) {
                return $this->callables_of_variables[$depth][$variable->name];
            }

            $storage = $this->functionlike_node_scanners[$depth - 1]->storage;

            if (!$storage instanceof FunctionStorage || !isset($storage->captured_vars[$variable->name])) {
                break;
            }
        }

        return [];
    }

    private function recordCallback(Expr $callable): void
    {
        $storage = $this->getFunctionLikeStorage();

        if ($storage === null) {
            return;
        }

        if ($callable instanceof Expr\MethodCall) {
            ExpressionScanner::scanCallOfCallable($this->codebase, $callable, $this->aliases, $storage);
        } elseif ($callable instanceof Expr\Closure || $callable instanceof Expr\ArrowFunction) {
            $closure_storage = $this->closure_storages[$callable] ?? null;

            if ($closure_storage !== null) {
                ExpressionScanner::addWritesOfClosure($closure_storage, $storage);
            } else {
                $this->closure_storages[$callable] = null;
            }
        }
    }

    /**
     * Queues the classes named by the `@var` and `@psalm-scope-this` tags of a docblock for scanning
     */
    private function queueClassLikesOfDocblock(PhpParser\Comment\Doc $doc_comment): void
    {
        $text = $doc_comment->getText();
        $var_comments = [];

        // without these tags, there is no type to read nor taint to register
        if (str_contains($text, 'var') || str_contains($text, 'taint-escape')) {
            $classlike_storage = $this->classlike_node_scanners ? end($this->classlike_node_scanners)->storage : null;

            $var_comments = CommentAnalyzer::getTypeFromComment(
                $this->codebase,
                $doc_comment,
                $this->file_scanner,
                $this->aliases,
                ($classlike_storage->template_types ?? []) + $this->getVisibleFunctionLikeTemplates(),
                $this->type_aliases,
                CommentAnalyzer::ignoreError(...),
            );
        }

        foreach ($var_comments as $var_comment) {
            if (!$var_comment->type) {
                continue;
            }

            $var_type = $var_comment->type;
            /** @psalm-suppress UnusedMethodCall */
            $var_type->queueClassLikesForScanning($this->codebase, $this->file_storage);
        }

        // the class of `@psalm-scope-this` is needed to analyse the code it scopes, as the class of a `@var` is
        if (str_contains($text, '@psalm-scope-this')) {
            $scope_this = DocComment::parsePreservingLength($doc_comment, true)->tags['psalm-scope-this'] ?? [];
            $scope_class = $scope_this !== [] ? trim(reset($scope_this)) : '';
            $scope_fqcn = $scope_class !== '' ? Type::getFQCLNFromString($scope_class, $this->aliases) : '';

            if ($scope_fqcn !== '') {
                $this->codebase->scanner->queueClassLikeForScanning($scope_fqcn, false, false);
                $this->file_storage->referenced_classlikes[strtolower($scope_fqcn)] = $scope_fqcn;
            }
        }
    }

    private function reportLegacyEmptyArrays(PhpParser\Comment\Doc $comment): void
    {
        $docblock_start = $comment->getStartFilePos();

        if (isset($this->checked_docblocks[$docblock_start])) {
            return;
        }

        $this->checked_docblocks[$docblock_start] = true;
        $docblock = $comment->getText();
        $found = LegacyEmptyArrayFinder::find($docblock);

        if ($found === []) {
            return;
        }

        $suppressed_issues = $this->getSuppressedIssuesAround($comment);

        foreach ($found as [$start, $end]) {
            $type = (string) preg_replace('/\s*\n[\s*]*/', ' ', substr($docblock, $start, $end - $start));

            $this->file_storage->legacy_syntax_issues[] = [
                new LegacySyntax(
                    $type . ' is legacy syntax for the empty array, write array{}: empty changes meaning in Psalm 8',
                    new DocblockTypeLocation(
                        $this->file_scanner,
                        $docblock_start + $start,
                        $docblock_start + $end,
                        $comment->getStartLine() + substr_count($docblock, "\n", 0, $start),
                    ),
                    'array{}',
                ),
                $suppressed_issues,
            ];
        }
    }

    /**
     * The issues suppressed by $comment and by the function-likes and the class-like it is in
     *
     * @return array<array-key, string>
     */
    private function getSuppressedIssuesAround(PhpParser\Comment\Doc $comment): array
    {
        $suppressed_issues = DocblockParser::getSuppressedIssues(
            DocComment::parsePreservingLength($comment, true)->tags['psalm-suppress'] ?? [],
        );

        foreach ($this->functionlike_node_scanners as $functionlike_node_scanner) {
            $suppressed_issues += $functionlike_node_scanner->storage->suppressed_issues ?? [];
        }

        if ($this->classlike_node_scanners) {
            $suppressed_issues += end($this->classlike_node_scanners)->storage->suppressed_issues ?? [];
        }

        return $suppressed_issues;
    }

    /**
     * @psalm-mutation-free
     */
    private function getHiddenFunctionLikeCount(): int
    {
        return $this->hidden_functionlike_counts
            ? $this->hidden_functionlike_counts[array_key_last($this->hidden_functionlike_counts)]
            : 0;
    }

    /**
     * @return array<string, non-empty-array<string, Union>> the templates of the function-likes that can be used at
     *     this point: those inside the innermost named class and named function
     * @psalm-mutation-free
     */
    private function getVisibleFunctionLikeTemplates(): array
    {
        $hidden_count = $this->getHiddenFunctionLikeCount();

        for ($offset = count($this->functionlike_node_scanners) - 1; $offset > $hidden_count; $offset--) {
            $storage = $this->functionlike_node_scanners[$offset]->storage;

            if ($storage instanceof FunctionStorage && $storage->cased_name !== null) {
                $hidden_count = $offset;
                break;
            }
        }

        $template_types = [];

        foreach (array_slice($this->functionlike_node_scanners, $hidden_count) as $functionlike_node_scanner) {
            $template_types += $functionlike_node_scanner->storage->template_types ?? [];
        }

        return $template_types;
    }

    /**
     * Clears MethodStorage::$writes_only_this_properties of the method being scanned when $node may change
     * something else than a property of `$this` or a local variable: a call (except building the exception thrown,
     * when the method catches nothing), a write to anything else, a reference, the iteration of an object (in a
     * `foreach` or a spread) or a clone. What only reading may run (a hook or `__get` of another object,
     * `__toString`) or releasing an object (`__destruct`) is not considered, as everywhere else.
     */
    private function recordExternalEffects(PhpParser\Node $node): void
    {
        $storage = $this->getFunctionLikeStorage();

        if (!($storage instanceof MethodStorage || $storage instanceof FunctionStorage)
            || !$storage->writes_only_this_properties
        ) {
            return;
        }

        if ($node instanceof PhpParser\Node\Expr\Throw_ && $node->expr instanceof PhpParser\Node\Expr\New_) {
            $node->expr->setAttribute('thrownExceptionConstruction', true);

            return;
        }

        // a closure may call the methods of `$this` and named functions, see FunctionStorage::$this_method_calls
        if ($storage instanceof FunctionStorage) {
            if ($node instanceof PhpParser\Node\Expr\MethodCall
                && $node->var instanceof PhpParser\Node\Expr\Variable
                && $node->var->name === 'this'
                && $node->name instanceof PhpParser\Node\Identifier
            ) {
                $storage->this_method_calls[strtolower($node->name->name)] = true;

                return;
            }

            // except those that call the callable they are given, or may write a property through a reference
            if ($node instanceof PhpParser\Node\Expr\FuncCall
                && $node->name instanceof Name
                && !in_array(
                    strtolower($node->name->getLast()),
                    ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array'],
                    true,
                )
                && !self::passesStateOutsideItself($node)
            ) {
                return;
            }
        }

        if (ExpressionIdentifier::isVarWrite($node) && !$node instanceof PhpParser\Node\Expr\AssignRef) {
            $target = $node->var;
            $writes_outside = !($target instanceof PhpParser\Node\Expr\Variable
                    && is_string($target->name)
                    && $target->name !== 'this'
                    && $target->name !== 'GLOBALS')
                && !($target instanceof PhpParser\Node\Expr\PropertyFetch
                    && $target->var instanceof PhpParser\Node\Expr\Variable
                    && $target->var->name === 'this'
                    && $target->name instanceof PhpParser\Node\Identifier);
        } else {
            $writes_outside = $node instanceof PhpParser\Node\Expr\New_
                ? !$node->getAttribute('thrownExceptionConstruction', false)
                : $node instanceof PhpParser\Node\Expr\CallLike
                || $node instanceof PhpParser\Node\Expr\AssignRef
                || $node instanceof PhpParser\Node\Expr\Clone_
                || $node instanceof PhpParser\Node\Expr\Include_
                || $node instanceof PhpParser\Node\Expr\Eval_
                || $node instanceof PhpParser\Node\Expr\ShellExec
                || $node instanceof PhpParser\Node\Expr\Yield_
                || $node instanceof PhpParser\Node\Expr\YieldFrom
                || $node instanceof PhpParser\Node\Stmt\Foreach_
                || ($node instanceof PhpParser\Node\ArrayItem && $node->unpack)
                || $node instanceof PhpParser\Node\Stmt\TryCatch
                || $node instanceof PhpParser\Node\Stmt\Global_
                || $node instanceof PhpParser\Node\Stmt\Unset_
                || ($node instanceof PhpParser\Node\Expr\Variable && !is_string($node->name));
        }

        if ($writes_outside) {
            $storage->writes_only_this_properties = false;
        }
    }

    /**
     * Whether a call passes a property, a static property, a global or an item of those, which a by-reference
     * parameter would write
     *
     * @psalm-capabilities read-props
     */
    private static function passesStateOutsideItself(PhpParser\Node\Expr\FuncCall $node): bool
    {
        foreach ($node->getRawArgs() as $arg) {
            if (!$arg instanceof PhpParser\Node\Arg) {
                continue;
            }

            $value = $arg->value;

            while ($value instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                $value = $value->var;
            }

            if ($value instanceof PhpParser\Node\Expr\PropertyFetch
                || $value instanceof PhpParser\Node\Expr\NullsafePropertyFetch
                || $value instanceof PhpParser\Node\Expr\StaticPropertyFetch
                || ($value instanceof PhpParser\Node\Expr\Variable && $value->name === 'GLOBALS')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records the properties and the globals that $node binds to a reference, or passes to a builtin function that
     * writes them. Those passed to other function-likes are in FunctionLikeStorage::$param_calls: their parameters are
     * not known yet.
     */
    private function recordWritesByReference(PhpParser\Node $node): void
    {
        $targets = [];

        if ($node instanceof PhpParser\Node\Expr\AssignRef) {
            $bound = $node->var;

            while ($bound instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                $bound = $bound->var;
            }

            // a property bound to another one only shares its value: what is written through it later is not followed
            if ($bound instanceof PhpParser\Node\Expr\Variable) {
                $targets[] = $node->expr;
            }
        } elseif ($node instanceof PhpParser\Node\ArrayItem && $node->byRef) {
            $targets[] = $node->value;
        } elseif (($node instanceof PhpParser\Node\Stmt\Foreach_
                && ($node->byRef || FormulaGenerator::bindsItemByReference($node->valueVar)))
            || ($node instanceof PhpParser\Node\Expr\Assign && FormulaGenerator::bindsItemByReference($node->var))
        ) {
            $targets[] = new PhpParser\Node\Expr\ArrayDimFetch($node->expr);
        } elseif ($node instanceof PhpParser\Node\Expr\FuncCall
            && $node->name instanceof Name
            && !$node->isFirstClassCallable()
            && self::passesStateOutsideItself($node)
        ) {
            $targets = ExpressionScanner::getArgumentsWrittenByBuiltin($node, $node->name, $this->aliases);
        }

        foreach ($targets as $target) {
            $this->recordWrite($target);
        }
    }

    /**
     * Records the property or the global, or those of a destructuring, that the function-like being scanned writes
     */
    private function recordWrite(PhpParser\Node\Expr $target): void
    {
        $storage = $this->getFunctionLikeStorage();

        if ($storage === null) {
            return;
        }

        if ($target instanceof PhpParser\Node\Expr\List_ || $target instanceof PhpParser\Node\Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->recordWrite($item->value);
                }
            }

            return;
        }

        self::recordThisPropertyMutation($target, $storage);
        self::recordStaticPropertyMutation($target, $storage);
        self::recordGlobalWrite($target, $storage);
    }

    /**
     * Records that the function-like being scanned writes a global through `$GLOBALS['name']`, or an item of what it
     * holds (see FunctionLikeStorage::$global_variables)
     */
    private static function recordGlobalWrite(PhpParser\Node\Expr $target, FunctionLikeStorage $storage): void
    {
        while ($target instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            if ($target->var instanceof PhpParser\Node\Expr\Variable
                && $target->var->name === 'GLOBALS'
                && $target->dim instanceof PhpParser\Node\Scalar\String_
                && $target->dim->value !== 'argv'
                && $target->dim->value !== 'argc'
            ) {
                $storage->global_variables['$' . $target->dim->value] = true;
            }

            $target = $target->var;
        }
    }

    /**
     * Records that the method being scanned writes `$this->property` (see MethodStorage::$this_property_mutations),
     * or only items or properties of what it holds (see MethodStorage::$this_property_item_mutations), and that the
     * function-like being scanned writes a property of an object a parameter or a captured variable holds (see
     * FunctionLikeStorage::$param_property_mutations)
     */
    private static function recordThisPropertyMutation(
        PhpParser\Node\Expr $target,
        FunctionLikeStorage $storage,
    ): void {
        // the properties written under the property of `$this`, down to the first item written
        $path = [];
        $writes_last = true;

        while ($target instanceof PhpParser\Node\Expr\ArrayDimFetch
            || ($target instanceof PhpParser\Node\Expr\PropertyFetch
                && !$target->var instanceof PhpParser\Node\Expr\Variable)
        ) {
            if ($target instanceof PhpParser\Node\Expr\PropertyFetch
                && $target->name instanceof PhpParser\Node\Identifier
            ) {
                array_unshift($path, $target->name->name);
            } else {
                $path = [];
                $writes_last = false;
            }

            $target = $target->var;
        }

        if (!$target instanceof PhpParser\Node\Expr\PropertyFetch
            || !$target->var instanceof PhpParser\Node\Expr\Variable
            || !is_string($target->var->name)
            || !$target->name instanceof PhpParser\Node\Identifier
        ) {
            return;
        }

        $name = $target->name->name;
        $writes_property = !$path && $writes_last;

        $var_name = $target->var->name;

        if (ExpressionScanner::isParamOrCapture($storage, $var_name)) {
            $storage->param_property_mutations[$var_name][$name] = $writes_property
                || ($storage->param_property_mutations[$var_name][$name] ?? false);
        }

        if ($var_name !== 'this') {
            return;
        }

        if ($storage instanceof FunctionStorage && $storage->writes_only_this_properties && $writes_property) {
            $storage->this_property_mutations[$name] = true;

            return;
        }

        if (!$storage instanceof MethodStorage) {
            return;
        }

        $storage->this_property_mutations[$name] = $writes_property
            || ($storage->this_property_mutations[$name] ?? false);

        if (!$writes_property) {
            $sub_path = implode('->', $path);
            $storage->this_property_item_mutations[$name][$sub_path] = $writes_last
                || ($storage->this_property_item_mutations[$name][$sub_path] ?? false);
        }
    }

    /**
     * Records how a function-like names a static property it writes
     * (`self`, `static`, `parent` or the lowercase class), so a call forgets what is known of it
     */
    private static function recordStaticPropertyMutation(
        PhpParser\Node\Expr $target,
        FunctionLikeStorage $storage,
    ): void {
        $writes_property = true;

        while ($target instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $target = $target->var;
            $writes_property = false;
        }

        $static_property_id = $target instanceof PhpParser\Node\Expr\StaticPropertyFetch
            ? ExpressionScanner::getWrittenStaticPropertyId($target)
            : null;

        if ($static_property_id !== null
            && ($storage instanceof MethodStorage || $storage instanceof FunctionStorage)
        ) {
            $storage->static_property_mutations[$static_property_id] = $writes_property
                || ($storage->static_property_mutations[$static_property_id] ?? false);
        }
    }

    private function handleNamespace(PhpParser\Node\Stmt\Namespace_ $node): void
    {
        $this->file_storage->aliases = $this->aliases;

        $this->namespace_name = $node->name;

        $this->aliases = new Aliases(
            $node->name ? $node->name->toString() : '',
            $this->aliases->uses,
            $this->aliases->functions,
            $this->aliases->constants,
            $this->aliases->uses_flipped,
            $this->aliases->functions_flipped,
            $this->aliases->constants_flipped,
        );

        $this->file_storage->namespace_aliases[(int) $node->getAttribute('startFilePos')] = $this->aliases;

        if ($node->stmts) {
            $this->aliases->namespace_first_stmt_start = (int) $node->stmts[0]->getAttribute('startFilePos');
        }
    }

    private function handleUse(PhpParser\Node\Stmt\Use_|PhpParser\Node\Stmt\GroupUse $node): void
    {
        $use_prefix = $node instanceof PhpParser\Node\Stmt\GroupUse ? $node->prefix->toString() . '\\' : '';

        foreach ($node->uses as $use) {
            $use_path = $use_prefix . $use->name->toString();
            $use_alias = $use->alias->name ?? $use->name->getLast();

            switch ($use->type !== PhpParser\Node\Stmt\Use_::TYPE_UNKNOWN ? $use->type : $node->type) {
                case PhpParser\Node\Stmt\Use_::TYPE_FUNCTION:
                    $this->aliases->functions[strtolower($use_alias)] = $use_path;
                    $this->aliases->functions_flipped[strtolower($use_path)] = $use_alias;
                    break;

                case PhpParser\Node\Stmt\Use_::TYPE_CONSTANT:
                    $this->aliases->constants[$use_alias] = $use_path;
                    $this->aliases->constants_flipped[$use_path] = $use_alias;
                    break;

                case PhpParser\Node\Stmt\Use_::TYPE_NORMAL:
                    $this->aliases->uses[strtolower($use_alias)] = $use_path;
                    $this->aliases->uses_flipped[strtolower($use_path)] = $use_alias;
                    break;
            }
        }

        if (!$this->aliases->uses_start) {
            $this->aliases->uses_start = (int) $node->getAttribute('startFilePos');
        }

        $this->aliases->uses_end = (int) $node->getAttribute('endFilePos') + 1;
    }

    /**
     * @psalm-pure
     */
    private static function mayNotRun(PhpParser\Node $node): bool
    {
        return $node instanceof PhpParser\Node\Stmt\If_
            || $node instanceof PhpParser\Node\Stmt\While_
            || $node instanceof PhpParser\Node\Stmt\Do_
            || $node instanceof PhpParser\Node\Stmt\For_
            || $node instanceof PhpParser\Node\Stmt\Foreach_
            || $node instanceof PhpParser\Node\Stmt\Switch_
            || $node instanceof PhpParser\Node\Stmt\TryCatch;
    }

    /**
     * @return null
     */
    #[Override]
    public function leaveNode(PhpParser\Node $node)
    {
        if ($node instanceof Name || $node instanceof PhpParser\Node\Identifier) {
            return null;
        }

        if (self::mayNotRun($node)) {
            $this->conditional_depth--;
        }

        $this->recordCallablesOfVariable($node);

        if ($node instanceof PhpParser\Node\Stmt\Namespace_) {
            $this->leaveNamespace($node);
        } elseif ($node instanceof PhpParser\Node\Stmt\ClassLike) {
            if ($node === $this->rejected_classlike) {
                $this->rejected_classlike = null;
            } elseif (!$this->isSkippedDeclaration($node)) {
                $this->leaveClassLike($node);
            }
        } elseif ($node instanceof PhpParser\Node\FunctionLike) {
            if (!$this->isSkippedDeclaration($node)) {
                if ($this->scan_deep && count($this->functionlike_node_scanners) === 1) {
                    $this->collectReferences(true);
                }

                $this->leaveFunctionLike($node);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\If_) {
            if ($node === $this->skip_until) {
                $this->skip_if_descendants = false;
                $this->skip_until = null;
            }

            $if_chain = end($this->if_chains);

            if ($if_chain !== false && $if_chain['if'] === $node) {
                array_pop($this->if_chains);
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Return_
            && !$this->skip_if_descendants
            && !$this->functionlike_node_scanners
            && $this->conditional_depth === count(array_filter(
                $this->if_chains,
                static fn(array $if_chain): bool => $if_chain['taken'] && $if_chain['all_false'],
            ))
        ) {
            // the rest of the file does not run, once the returned expression has been scanned
            $this->skip_if_descendants = true;
        }

        if ($node === $this->skipped_declaration) {
            $this->skipped_declaration = null;
        }

        if ($node === $this->hoisted_declaration) {
            $this->skip_if_descendants = true;
            $this->hoisted_declaration = null;
        }

        return null;
    }

    private function leaveNamespace(PhpParser\Node\Stmt\Namespace_ $node): void
    {
        if (!$this->file_storage->aliases) {
            throw new UnexpectedValueException('File storage liases should not be null');
        }

        $this->aliases = $this->file_storage->aliases;

        if ($this->codebase->register_stub_files
            && $node->name
            && $node->name->getParts() === ['PHPSTORM_META']
        ) {
            foreach ($node->stmts as $meta_stmt) {
                if ($meta_stmt instanceof PhpParser\Node\Stmt\Expression
                    && $meta_stmt->expr instanceof PhpParser\Node\Expr\FuncCall
                    && $meta_stmt->expr->name instanceof Name
                    && $meta_stmt->expr->name->getParts() === ['override']
                ) {
                    PhpStormMetaScanner::handleOverride($meta_stmt->expr->getArgs(), $this->codebase);
                }
            }
        }
    }

    private function leaveClassLike(PhpParser\Node\Stmt\ClassLike $node): void
    {
        if (!$this->classlike_node_scanners) {
            throw new UnexpectedValueException('$this->classlike_node_scanners cannot be empty');
        }

        $classlike_node_scanner = array_pop($this->classlike_node_scanners);
        array_pop($this->hidden_functionlike_counts);
        $this->type_aliases = ClassLikeNodeScanner::addTypeAliases(
            array_pop($this->hidden_type_aliases) ?? [],
            $this->type_aliases,
        );

        $classlike_storage = $classlike_node_scanner->finish($node);

        if ($this->scan_string_starts) {
            StringStartScanner::scan($node, $classlike_storage, $this->aliases);
        }

        if ($classlike_storage->has_visitor_issues) {
            $this->file_storage->has_visitor_issues = true;
        }

        $event = new AfterClassLikeVisitEvent(
            $node,
            $classlike_storage,
            $this,
            $this->codebase,
            [],
        );

        $this->codebase->scanner->setFileVisitedByPlugins($this->file_storage);
        try {
            $this->eventDispatcher->dispatchAfterClassLikeVisit($event);
        } finally {
            $this->codebase->scanner->setFileVisitedByPlugins(null);
        }

        // A stub file is scanned on every run (see FileScanner::scan()), and its class-likes complete the storage
        // reflection or earlier stubs built, which the cache key doesn't cover: their cached storage is never used
        if (!$this->file_storage->has_visitor_issues
            && !($this->codebase->register_stub_files && $this->codebase->scanner->isStubFile($this->file_path))
            && $this->codebase->scanner->isCurrentFileCacheable()
        ) {
            $this->codebase->cacheClassLikeStorage($classlike_storage, $this->file_path);
        }
    }

    private function leaveFunctionLike(PhpParser\Node\FunctionLike $node): void
    {
        if (!$this->functionlike_node_scanners) {
            throw new UnexpectedValueException(
                'There should be function storages for line ' . $this->file_path . ':' . $node->getStartLine(),
            );
        }

        $depth = count($this->functionlike_node_scanners);
        $this->max_branches = max($this->max_branches, $this->branches[$depth] ?? 0);
        unset($this->branches[$depth], $this->callables_of_variables[$depth]);
        $storage = array_pop($this->functionlike_node_scanners)->storage;

        if ($storage === null) {
            return;
        }

        if (($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction)
            && $storage instanceof FunctionStorage
        ) {
            $is_callback = $this->closure_storages->offsetExists($node);
            $this->closure_storages[$node] = $storage;

            if ($is_callback) {
                $this->recordCallback($node);
            }
        }

        foreach ($storage->docblock_issues as $docblock_issue) {
            if (strpos($docblock_issue->code_location->file_path, 'CoreGenericFunctions.phpstub')
                || strpos($docblock_issue->code_location->file_path, 'CoreGenericClasses.phpstub')
                || strpos($this->file_path, 'CoreGenericIterators.phpstub')
            ) {
                $e = reset($storage->docblock_issues);

                $message = $e instanceof TaintedInput
                    ? $e->getJourneyMessage()
                    : $e->message;

                throw new CodeException(
                    'Error with core stub file docblocks: '
                        . $e::getIssueType()
                        . ' - ' . $e->getShortLocationWithPrevious()
                        . ':' . $e->code_location->getColumn()
                        . ' - ' . $message,
                );
            }
        }

        if ($storage->has_visitor_issues) {
            $this->file_storage->has_visitor_issues = true;
        }

        if ($this->scan_string_starts
            && $node instanceof PhpParser\Node\Stmt\Function_
            && $storage instanceof FunctionStorage
        ) {
            StringStartScanner::scanFunction($node, $storage, $this->aliases);
        }
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts the statements under an `if (false)`
     */
    private function addNeverDeclaredClassLikes(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\ClassLike && $stmt->name !== null) {
                $fq_classlike_name = Type::getFQCLNFromString($stmt->name->name, $this->aliases);
                $fq_classlike_name_lc = strtolower($fq_classlike_name);

                $this->codebase->classlikes->addNeverDeclaredClassLike($fq_classlike_name_lc);
                $this->file_storage->never_declared_classlikes[$fq_classlike_name_lc] = true;
                $this->codebase->scanner->addRuntimeAliasOfNeverDeclaredClassLike(
                    $this->file_storage->file_path,
                    $fq_classlike_name,
                );
            }
        }
    }

    /**
     * Enters a branch of the innermost top-level if, or its else without a condition, skipping it until
     * $next_branch if it does not run
     */
    private function enterBranch(?Expr $cond, PhpParser\Node $next_branch): void
    {
        $if_chain = array_pop($this->if_chains);

        if ($if_chain === null) {
            throw new LogicException('An if should be being visited');
        }

        if ($if_chain['taken']) {
            $this->skip_if_descendants = true;
            $this->skip_until = $if_chain['if'];
        } else {
            $enter = $cond === null ? true : ExpressionResolver::enterConditional(
                $this->codebase,
                $this->file_path,
                $cond,
                $this->declared_classlikes,
            );

            if ($enter === false) {
                $this->skip_if_descendants = true;
                $this->skip_until = $next_branch;
            } elseif ($enter === true) {
                $if_chain['taken'] = true;
            } else {
                $if_chain['all_false'] = false;
            }
        }

        $this->if_chains[] = $if_chain;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFilePath(): string
    {
        return $this->file_path;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFileName(): string
    {
        return $this->file_scanner->getFileName();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRootFilePath(): string
    {
        return $this->file_scanner->getRootFilePath();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRootFileName(): string
    {
        return $this->file_scanner->getRootFileName();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getAliases(): Aliases
    {
        return $this->aliases;
    }

    /**
     * @phpcsSuppress SlevomatCodingStandard.TypeHints.ReturnTypeHint.MissingAnyTypeHint
     */
    #[Override]
    public function afterTraverse(array $nodes)
    {
        $this->file_storage->type_aliases = $this->type_aliases;
        $this->file_storage->max_function_branches = max($this->max_branches, ...$this->branches);

        $this->collectReferences(false);

        [
            $this->file_storage->referenced_classlikes,
            $this->file_storage->required_classes,
            $this->file_storage->required_interfaces,
            $this->file_storage->required_file_paths,
        ] = $this->references;
        $this->file_storage->references_of_bodies = array_diff_key(
            array_replace(...$this->references),
            $this->references_outside_bodies,
        );

        return null;
    }

    /**
     * Moves the references found since the last call out of the storage of the file, to tell those of the bodies of
     * function-likes from the others
     *
     * @param bool $in_body whether the body of a function-like gives them
     */
    private function collectReferences(bool $in_body): void
    {
        $found_references = [
            $this->file_storage->referenced_classlikes,
            $this->file_storage->required_classes,
            $this->file_storage->required_interfaces,
            $this->file_storage->required_file_paths,
        ];

        foreach ($found_references as $i => $references) {
            foreach ($references as $key => $name) {
                $this->references[$i][$key] = $name;

                if (!$in_body) {
                    $this->references_outside_bodies[$key] = true;
                }
            }
        }

        $this->file_storage->referenced_classlikes = [];
        $this->file_storage->required_classes = [];
        $this->file_storage->required_interfaces = [];
        $this->file_storage->required_file_paths = [];
    }
}
