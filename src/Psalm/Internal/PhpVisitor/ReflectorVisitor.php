<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor;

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
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\FileSource;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\EventDispatcher;
use Psalm\Internal\PhpVisitor\Reflector\ClassLikeNodeScanner;
use Psalm\Internal\PhpVisitor\Reflector\ExpressionResolver;
use Psalm\Internal\PhpVisitor\Reflector\ExpressionScanner;
use Psalm\Internal\PhpVisitor\Reflector\FunctionLikeNodeScanner;
use Psalm\Internal\PhpVisitor\Reflector\StringStartScanner;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\PhpStormMetaScanner;
use Psalm\Internal\Type\LegacyEmptyArrayFinder;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Internal\Type\TypeParser;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\LegacySyntax;
use Psalm\Issue\TaintedInput;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use SplObjectStorage;
use UnexpectedValueException;

use function array_filter;
use function array_key_last;
use function array_pop;
use function array_slice;
use function array_unshift;
use function count;
use function defined;
use function end;
use function explode;
use function implode;
use function in_array;
use function is_string;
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
    private Aliases $aliases;

    private readonly string $file_path;

    private readonly bool $scan_deep;

    /**
     * @var list<FunctionLikeNodeScanner>
     */
    private array $functionlike_node_scanners = [];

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
     * The expression of the statement being visited, with the docblock of the statement
     *
     * @var array{PhpParser\Node\Expr, PhpParser\Comment\Doc}|null
     */
    private ?array $documented_expression = null;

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
     * @var list<array{if: PhpParser\Node\Stmt\If_, taken: bool, all_false: bool, certain: bool}> the top-level ifs
     *      being visited: whether the branches after the current one are not reached, whether every condition so
     *      far is known to be false, and whether the current branch is known to run
     */
    private array $if_chains = [];

    /**
     * How many of the statements counted by $conditional_depth are ifs whose branch being visited is known to run
     */
    private int $running_branch_depth = 0;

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
     * @var array<int, bool>
     */
    private array $bad_classes = [];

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
     * @var SplObjectStorage<PhpParser\Node\FunctionLike, ?PhpParser\Comment\Doc>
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
        $this->aliases = $this->file_storage->aliases = new Aliases();
        $this->eventDispatcher = $this->codebase->config->eventDispatcher;
        $this->scan_string_starts = $this->codebase->mayRunTaintAnalysis();
        $this->closure_doc_comments = new SplObjectStorage();
        $this->closure_storages = new SplObjectStorage();
    }

    #[Override]
    public function enterNode(PhpParser\Node $node): ?int
    {
        if (self::mayNotRun($node)) {
            $this->conditional_depth++;
        }

        ExpressionScanner::markDefaultDefines($node);

        if ($node instanceof PhpParser\Node\Stmt\Expression) {
            $doc_comment = $node->getDocComment();
            $this->documented_expression = $doc_comment !== null ? [$node->expr, $doc_comment] : null;
        }

        if ($node === $this->skip_until && !$node instanceof PhpParser\Node\Stmt\If_) {
            $this->skip_if_descendants = false;
            $this->skip_until = null;
        } elseif (($node instanceof PhpParser\Node\Stmt\Function_
                || ($node instanceof PhpParser\Node\Stmt\ClassLike
                    && $node->name !== null
                    && !isset($this->scanned_classlikes[
                        strtolower(Type::getFQCLNFromString($node->name->name, $this->aliases))
                    ])))
            && $this->skip_if_descendants
            && $this->skip_until === null
            && $this->conditional_depth === 0
            && !$this->functionlike_node_scanners
            && !$this->classlike_node_scanners
        ) {
            $this->skip_if_descendants = false;
            $this->hoisted_declaration = $node;
        }

        $comments = $node->getComments();

        foreach ($comments as $comment) {
            if ($comment instanceof PhpParser\Comment\Doc && $this->scan_deep) {
                $this->reportLegacyEmptyArrays($comment);
            }

            if ($comment instanceof PhpParser\Comment\Doc && !$node instanceof PhpParser\Node\Stmt\ClassLike) {
                try {
                    $type_aliases = ClassLikeNodeScanner::getTypeAliasesFromComment(
                        $comment,
                        $this->aliases,
                        $this->type_aliases,
                        null,
                    );

                    foreach ($type_aliases as $type_alias) {
                        // finds issues, if there are any
                        TypeParser::parseTokens($type_alias->replacement_tokens);
                    }

                    $this->type_aliases += $type_aliases;
                } catch (DocblockParseException | TypeParseTreeException $e) {
                    $this->file_storage->docblock_issues[] = new InvalidDocblock(
                        $e->getMessage(),
                        new CodeLocation($this->file_scanner, $node, null, true),
                    );
                }
            }
        }

        if ($node instanceof PhpParser\Node\Stmt\Namespace_) {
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
            if ($this->skip_if_descendants) {
                return null;
            }

            $classlike_node_scanner = new ClassLikeNodeScanner(
                $this->codebase,
                $this->file_storage,
                $this->file_scanner,
                $this->aliases,
                $this->namespace_name,
            );

            if ($classlike_node_scanner->start($node) === false) {
                $this->bad_classes[spl_object_id($node)] = true;
                return self::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }

            $this->classlike_node_scanners[] = $classlike_node_scanner;
            $this->hidden_functionlike_counts[] = $node->name
                ? count($this->functionlike_node_scanners)
                : ($this->hidden_functionlike_counts
                    ? $this->hidden_functionlike_counts[array_key_last($this->hidden_functionlike_counts)]
                    : 0);

            if ($classlike_node_scanner->storage) {
                $this->scanned_classlikes[strtolower($classlike_node_scanner->storage->name)] = true;
            }

            if ($this->conditional_depth === 0
                && !$this->functionlike_node_scanners
                && count($this->classlike_node_scanners) === 1
                && $classlike_node_scanner->storage
                && !$node instanceof PhpParser\Node\Stmt\Trait_
            ) {
                $this->declared_classlikes[strtolower($classlike_node_scanner->storage->name)] = match (true) {
                    $node instanceof PhpParser\Node\Stmt\Interface_ => 'interface',
                    $node instanceof PhpParser\Node\Stmt\Enum_ => 'enum',
                    default => 'class',
                };
            }

            $this->type_aliases = [...$this->type_aliases, ...$classlike_node_scanner->type_aliases];

            foreach ($classlike_node_scanner->type_aliases as $type_alias) {
                // a recursive alias of the class itself is no import, and has no line
                if ($type_alias instanceof LinkableTypeAlias && $type_alias->line_number !== 0) {
                    $this->file_storage->type_imports[] = $type_alias;
                }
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
        } elseif ($node instanceof PhpParser\Node\FunctionLike
                  || $node instanceof PhpParser\Node\Stmt\Expression
                     && ($node->expr instanceof PhpParser\Node\Expr\ArrowFunction
                         || $node->expr instanceof PhpParser\Node\Expr\Closure
                         || ($node->expr instanceof PhpParser\Node\Expr\Assign
                             && ($node->expr->expr instanceof PhpParser\Node\Expr\ArrowFunction
                                 || $node->expr->expr instanceof PhpParser\Node\Expr\Closure)))
                  || $node instanceof PhpParser\Node\Arg
                     && ($node->value instanceof PhpParser\Node\Expr\ArrowFunction
                         || $node->value instanceof PhpParser\Node\Expr\Closure)
                  || $node instanceof PhpParser\Node\ArrayItem
                     && ($node->value instanceof PhpParser\Node\Expr\ArrowFunction
                         || $node->value instanceof PhpParser\Node\Expr\Closure)
         ) {
            $doc_comment = null;
            if ($node instanceof PhpParser\Node\Stmt\Function_
                || $node instanceof PhpParser\Node\Stmt\ClassMethod
            ) {
                if ($this->skip_if_descendants) {
                    return null;
                }
            } elseif ($node instanceof PhpParser\Node\Stmt\Expression) {
                $doc_comment = $node->getDocComment();

                if ($node->expr instanceof PhpParser\Node\Expr\Assign) {
                    // the docblock of `$f = function () {}` describes the closure,
                    // unless it types the assigned variable
                    if ($doc_comment !== null && preg_match('/@(?:psalm-)?var\b/', $doc_comment->getText())) {
                        $doc_comment = null;
                    }

                    /** @var PhpParser\Node\FunctionLike */
                    $closure = $node->expr->expr;
                } else {
                    /** @var PhpParser\Node\FunctionLike */
                    $closure = $node->expr;
                }

                // the closure is scanned when it is reached: the target of the assignment belongs to the enclosing
                // function-like
                $this->closure_doc_comments->offsetSet($closure, $doc_comment);

                if ($statement_doc_comment = $node->getDocComment()) {
                    $this->queueClassLikesOfDocblock($statement_doc_comment);
                }

                return null;
            } elseif ($node instanceof PhpParser\Node\Arg || $node instanceof PhpParser\Node\ArrayItem) {
                /** @var PhpParser\Node\FunctionLike */
                $closure = $node->value;
                $this->closure_doc_comments->offsetSet($closure, $node->getDocComment());

                return null;
            } elseif ($this->closure_doc_comments->offsetExists($node)) {
                $doc_comment = $this->closure_doc_comments->offsetGet($node);
            }

            $classlike_storage = null;

            if ($this->classlike_node_scanners) {
                $classlike_node_scanner = end($this->classlike_node_scanners);
                $classlike_storage = $classlike_node_scanner->storage;
            }

            $functionlike_types = [];

            // a named function is declared globally, whatever function-like it is written in
            if (!$node instanceof PhpParser\Node\Stmt\Function_) {
                foreach ($this->getVisibleFunctionLikeNodeScanners() as $functionlike_node_scanner) {
                    $functionlike_storage = $functionlike_node_scanner->storage;
                    $functionlike_types += $functionlike_storage->template_types ?? [];
                }
            }

            $functionlike_node_scanner = new FunctionLikeNodeScanner(
                $this->codebase,
                $this->file_scanner,
                $this->file_storage,
                $this->aliases,
                $this->type_aliases,
                $classlike_storage,
                $functionlike_types,
            );

            $functionlike_node_scanner->start($node, false, $doc_comment);
            $functionlike_node_scanner->addInternalTaintSinks();
            $functionlike_node_scanner->applyTrivialConstructorCapabilities($node);

            $this->functionlike_node_scanners[] = $functionlike_node_scanner;
            $this->functionlike_conditional_depths[count($this->functionlike_node_scanners)]
                = $this->conditional_depth;

            if ($node instanceof PhpParser\Node\Stmt\ClassMethod
                && $functionlike_node_scanner->storage instanceof MethodStorage
            ) {
                $method_storage = $functionlike_node_scanner->storage;

                // until a statement of the body says otherwise, see recordExternalEffects(), which only sees the
                // body when it is scanned deep; the body of a stub is not what runs, and the caller may write
                // through a reference the method returns
                $method_storage->writes_only_this_properties = $node->stmts !== null
                    && $this->scan_deep
                    && !$method_storage->stubbed
                    && !$method_storage->returns_by_ref;

                foreach ($method_storage->params as $param) {
                    // an assignment to it writes the caller's variable
                    if ($param->by_ref) {
                        $method_storage->writes_only_this_properties = false;
                    }
                }
            } elseif (($node instanceof PhpParser\Node\Expr\Closure
                    || $node instanceof PhpParser\Node\Expr\ArrowFunction)
                && $functionlike_node_scanner->storage instanceof FunctionStorage
            ) {
                $closure_storage = $functionlike_node_scanner->storage;

                // an assignment to a variable captured or taken by reference writes the caller's variable
                $closure_storage->writes_only_this_properties = $this->scan_deep
                    && !$node->byRef
                    && !($node instanceof PhpParser\Node\Expr\Closure && array_filter(
                        $node->uses,
                        static fn(PhpParser\Node\ClosureUse $use): bool => $use->byRef,
                    ));

                foreach ($closure_storage->params as $param) {
                    if ($param->by_ref) {
                        $closure_storage->writes_only_this_properties = false;
                    }
                }
            }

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

            if (!$this->scan_deep) {
                return self::DONT_TRAVERSE_CHILDREN;
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Global_) {
            $functionlike_node_scanner = end($this->functionlike_node_scanners);

            if ($functionlike_node_scanner && $functionlike_node_scanner->storage) {
                foreach ($node->vars as $var) {
                    if ($var instanceof PhpParser\Node\Expr\Variable) {
                        if (is_string($var->name) && $var->name !== 'argv' && $var->name !== 'argc') {
                            $var_id = '$' . $var->name;

                            $functionlike_node_scanner->storage->global_variables[$var_id] = true;

                            if (isset($this->codebase->config->globals[$var_id])) {
                                $var_type = Type::parseString($this->codebase->config->globals[$var_id]);
                                /** @psalm-suppress UnusedMethodCall */
                                $var_type->queueClassLikesForScanning($this->codebase, $this->file_storage);
                            }
                        }
                    }
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\TraitUse) {
            if ($this->skip_if_descendants) {
                return null;
            }

            if (!$this->classlike_node_scanners) {
                throw new LogicException('$this->classlike_node_scanners should not be empty');
            }

            $classlike_node_scanner = end($this->classlike_node_scanners);

            $classlike_node_scanner->handleTraitUse($node);
        } elseif ($node instanceof PhpParser\Node\Stmt\Const_) {
            $var_type = null;

            // a docblock type overrides the declared value to make stub constants configurable
            $doc_comment = $node->getDocComment();
            if ($doc_comment && $this->codebase->register_stub_files) {
                try {
                    foreach (CommentAnalyzer::getTypeFromComment(
                        $this->codebase,
                        $doc_comment,
                        $this->file_scanner,
                        $this->aliases,
                    ) as $var_comment) {
                        // only check the first @var comment
                        $var_type = $var_comment->type;
                        break;
                    }
                } catch (DocblockParseException) {
                    // do nothing
                }
            }

            $deprecated = $doc_comment !== null
                && isset(DocComment::parsePreservingLength($doc_comment, true)->tags['deprecated']);
            foreach ($node->attrGroups as $attr_group) {
                foreach ($attr_group->attrs as $attr) {
                    $attr_name = $attr->name instanceof PhpParser\Node\Name\FullyQualified
                        ? $attr->name->toString()
                        : Type::getFQCLNFromString($attr->name->toCodeString(), $this->aliases);
                    $deprecated = $deprecated
                        || $attr_name === 'Deprecated'
                        || $attr_name === 'Psalm\\Deprecated'
                        || $attr_name === 'JetBrains\\PhpStorm\\Deprecated';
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

                $fq_const_name = Type::getFQCLNFromString($const->name->name, $this->aliases);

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
        } elseif ($node instanceof PhpParser\Node\Stmt\If_ && !$this->skip_if_descendants) {
            if (!$this->functionlike_node_scanners) {
                $this->if_chains[] = ['if' => $node, 'taken' => false, 'all_false' => true, 'certain' => false];

                $this->enterBranch($node->cond, $node->elseifs[0] ?? $node->else ?? $node);

                if ($node->cond instanceof Expr\ConstFetch && $node->cond->name->toLowerString() === 'false') {
                    $this->addNeverDeclaredClassLikes($node->stmts);
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\ElseIf_ && !$this->skip_if_descendants) {
            $if_chain = end($this->if_chains);

            if ($if_chain !== false) {
                $found = false;
                $next_branch = null;

                foreach ($if_chain['if']->elseifs as $elseif) {
                    if ($found) {
                        $next_branch = $elseif;
                        break;
                    }

                    $found = $elseif === $node;
                }

                if ($found) {
                    $this->enterBranch($node->cond, $next_branch ?? $if_chain['if']->else ?? $if_chain['if']);
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Else_ && !$this->skip_if_descendants) {
            $if_chain = end($this->if_chains);

            if ($if_chain !== false && $if_chain['if']->else === $node) {
                $this->enterBranch(null, $node);
            }
        } elseif ($node instanceof Expr) {
            $functionlike_storage = null;

            if ($this->functionlike_node_scanners) {
                $functionlike_node_scanner = end($this->functionlike_node_scanners);
                $functionlike_storage = $functionlike_node_scanner->storage;
            }

            ExpressionScanner::scan(
                $this->codebase,
                $this->file_scanner,
                $this->file_storage,
                $this->aliases,
                $node,
                $functionlike_storage,
                $this->skip_if_descendants,
                $this->documented_expression !== null && $this->documented_expression[0] === $node
                    ? $this->documented_expression[1]
                    : null,
            );
        }

        if ($comments !== [] && ($doc_comment = $node->getDocComment())) {
            $this->queueClassLikesOfDocblock($doc_comment);
        }

        if (ExpressionIdentifier::isVarWrite($node)) {
            $this->recordThisPropertyMutation($node->var);
            $this->recordStaticPropertyMutation($node->var);
        }

        if ($node instanceof PhpParser\Node\Stmt\Foreach_) {
            if ($node->keyVar !== null) {
                $this->recordThisPropertyMutation($node->keyVar);
                $this->recordStaticPropertyMutation($node->keyVar);
            }

            $this->recordThisPropertyMutation($node->valueVar);
            $this->recordStaticPropertyMutation($node->valueVar);
        }

        $this->recordPropertiesWrittenByReference($node);

        if ($node instanceof PhpParser\Node\Stmt\Unset_) {
            foreach ($node->vars as $var) {
                // unsetting a whole property of `$this` leaves it uninitialized: it is not assigned
                if ($var instanceof PhpParser\Node\Expr\ArrayDimFetch) {
                    $this->recordThisPropertyMutation($var);
                    $this->recordStaticPropertyMutation($var);
                } elseif ($var instanceof PhpParser\Node\Expr\PropertyFetch
                    && !$var->var instanceof PhpParser\Node\Expr\Variable
                ) {
                    $this->recordThisPropertyMutation($var);
                }
            }
        }

        $this->recordExternalEffects($node);
        $this->recordCallbacks($node);

        return null;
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
        $functionlike_node_scanner = end($this->functionlike_node_scanners);
        $storage = $functionlike_node_scanner ? $functionlike_node_scanner->storage : null;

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
        $var_comments = [];

        $template_types = [];

        if ($this->classlike_node_scanners) {
            $classlike_node_scanner = end($this->classlike_node_scanners);
            $classlike_storage = $classlike_node_scanner->storage;
            $template_types = $classlike_storage->template_types ?? [];
        }

        foreach ($this->getVisibleFunctionLikeNodeScanners() as $functionlike_node_scanner) {
            $functionlike_storage = $functionlike_node_scanner->storage;
            $template_types += $functionlike_storage->template_types ?? [];
        }

        try {
            $var_comments = CommentAnalyzer::getTypeFromComment(
                $this->codebase,
                $doc_comment,
                $this->file_scanner,
                $this->aliases,
                $template_types,
                $this->type_aliases,
            );
        } catch (DocblockParseException) {
            // do nothing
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
        if (str_contains($doc_comment->getText(), '@psalm-scope-this')) {
            try {
                $scope_this = DocComment::parsePreservingLength($doc_comment, true)->tags['psalm-scope-this'] ?? [];
            } catch (DocblockParseException) {
                $scope_this = [];
            }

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

        if (!$found) {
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
        $suppressed_issues = [];

        try {
            $suppress_entries = DocComment::parsePreservingLength($comment, true)->tags['psalm-suppress'] ?? [];
        } catch (DocblockParseException) {
            $suppress_entries = [];
        }

        foreach ($suppress_entries as $offset => $suppress_entry) {
            foreach (DocComment::parseSuppressList($suppress_entry) as $issue_offset => $suppressed_issue) {
                $suppressed_issues[$issue_offset + $offset] = $suppressed_issue;
            }
        }

        foreach ($this->functionlike_node_scanners as $functionlike_node_scanner) {
            $suppressed_issues += $functionlike_node_scanner->storage->suppressed_issues ?? [];
        }

        if ($this->classlike_node_scanners) {
            $suppressed_issues += end($this->classlike_node_scanners)->storage->suppressed_issues ?? [];
        }

        return $suppressed_issues;
    }

    /**
     * @return array<FunctionLikeNodeScanner> the function-likes whose templates can be used at this point: those
     *     inside the innermost named class and named function
     * @psalm-mutation-free
     */
    private function getVisibleFunctionLikeNodeScanners(): array
    {
        $hidden_count = $this->hidden_functionlike_counts
            ? $this->hidden_functionlike_counts[array_key_last($this->hidden_functionlike_counts)]
            : 0;

        for ($offset = count($this->functionlike_node_scanners) - 1; $offset > $hidden_count; $offset--) {
            $storage = $this->functionlike_node_scanners[$offset]->storage;

            if ($storage instanceof FunctionStorage && $storage->cased_name !== null) {
                $hidden_count = $offset;
                break;
            }
        }

        return array_slice($this->functionlike_node_scanners, $hidden_count);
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
        if (!$this->functionlike_node_scanners) {
            return;
        }

        $storage = end($this->functionlike_node_scanners)->storage;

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

        if ($node instanceof PhpParser\Node\Expr\Assign
            || $node instanceof PhpParser\Node\Expr\AssignOp
            || $node instanceof PhpParser\Node\Expr\PreInc
            || $node instanceof PhpParser\Node\Expr\PreDec
            || $node instanceof PhpParser\Node\Expr\PostInc
            || $node instanceof PhpParser\Node\Expr\PostDec
        ) {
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
     * Records the properties that $node binds to a reference, or passes to a builtin function that writes them. Those
     * passed to other function-likes are in FunctionLikeStorage::$param_calls: their parameters are not known yet.
     */
    private function recordPropertiesWrittenByReference(PhpParser\Node $node): void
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
                && ($node->byRef || self::bindsItemsByReference($node->valueVar)))
            || ($node instanceof PhpParser\Node\Expr\Assign && self::bindsItemsByReference($node->var))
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
            $this->recordThisPropertyMutation($target);
            $this->recordStaticPropertyMutation($target);
        }
    }

    /**
     * Whether a destructuring binds an item to a reference: `[&$a]`, `[[$a, &$b]]`
     *
     * @psalm-capabilities read-props
     */
    private static function bindsItemsByReference(PhpParser\Node\Expr $target): bool
    {
        if (!$target instanceof PhpParser\Node\Expr\List_ && !$target instanceof PhpParser\Node\Expr\Array_) {
            return false;
        }

        foreach ($target->items as $item) {
            if ($item !== null && ($item->byRef || self::bindsItemsByReference($item->value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Records that the method being scanned writes `$this->property` (see MethodStorage::$this_property_mutations),
     * or only items or properties of what it holds (see MethodStorage::$this_property_item_mutations), and that the
     * function-like being scanned writes a property of an object a parameter or a captured variable holds (see
     * FunctionLikeStorage::$param_property_mutations)
     */
    private function recordThisPropertyMutation(PhpParser\Node\Expr $target): void
    {
        if (!$this->functionlike_node_scanners) {
            return;
        }

        if ($target instanceof PhpParser\Node\Expr\List_ || $target instanceof PhpParser\Node\Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->recordThisPropertyMutation($item->value);
                }
            }

            return;
        }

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

        $storage = end($this->functionlike_node_scanners)->storage;

        if ($storage === null
            || !$target instanceof PhpParser\Node\Expr\PropertyFetch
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
     * Records that the method being scanned writes a static property, by the way the method names it
     * (`self`, `static`, `parent` or the lowercase class), so a call of the method forgets what is known of it
     */
    private function recordStaticPropertyMutation(PhpParser\Node\Expr $target): void
    {
        if (!$this->functionlike_node_scanners) {
            return;
        }

        if ($target instanceof PhpParser\Node\Expr\List_ || $target instanceof PhpParser\Node\Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->recordStaticPropertyMutation($item->value);
                }
            }

            return;
        }

        $writes_property = true;

        while ($target instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            $target = $target->var;
            $writes_property = false;
        }

        $functionlike_storage = end($this->functionlike_node_scanners)->storage;

        $static_property_id = $target instanceof PhpParser\Node\Expr\StaticPropertyFetch
            ? ExpressionScanner::getWrittenStaticPropertyId($target)
            : null;

        if ($static_property_id !== null && $functionlike_storage instanceof MethodStorage) {
            $functionlike_storage->static_property_mutations[$static_property_id] = $writes_property
                || ($functionlike_storage->static_property_mutations[$static_property_id] ?? false);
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
        if (self::mayNotRun($node)) {
            $this->conditional_depth--;
        }

        $this->recordCallablesOfVariable($node);

        if ($node instanceof PhpParser\Node\Stmt\Namespace_) {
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
        } elseif ($node instanceof PhpParser\Node\Stmt\ClassLike) {
            if ($this->skip_if_descendants) {
                return null;
            }

            if (isset($this->bad_classes[spl_object_id($node)])) {
                return null;
            }

            if (!$this->classlike_node_scanners) {
                throw new UnexpectedValueException('$this->classlike_node_scanners cannot be empty');
            }

            $classlike_node_scanner = array_pop($this->classlike_node_scanners);
            array_pop($this->hidden_functionlike_counts);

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
        } elseif ($node instanceof PhpParser\Node\FunctionLike) {
            if ($this->skip_if_descendants) {
                return null;
            }

            if (!$this->functionlike_node_scanners) {
                if ($this->file_storage->has_visitor_issues) {
                    return null;
                }

                throw new UnexpectedValueException(
                    'There should be function storages for line ' . $this->file_path . ':' . $node->getStartLine(),
                );
            }

            unset($this->callables_of_variables[count($this->functionlike_node_scanners)]);
            $functionlike_node_scanner = array_pop($this->functionlike_node_scanners);

            if (($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction)
                && $functionlike_node_scanner->storage instanceof FunctionStorage
            ) {
                $is_callback = $this->closure_storages->offsetExists($node);
                $this->closure_storages[$node] = $functionlike_node_scanner->storage;

                if ($is_callback) {
                    $this->recordCallback($node);
                }
            }

            if ($functionlike_node_scanner->storage) {
                foreach ($functionlike_node_scanner->storage->docblock_issues as $docblock_issue) {
                    if (strpos($docblock_issue->code_location->file_path, 'CoreGenericFunctions.phpstub')
                        || strpos($docblock_issue->code_location->file_path, 'CoreGenericClasses.phpstub')
                        || strpos($this->file_path, 'CoreGenericIterators.phpstub')
                    ) {
                        $e = reset($functionlike_node_scanner->storage->docblock_issues);

                        $fqcn_parts = explode('\\', $e::class);
                        $issue_type = array_pop($fqcn_parts);

                        $message = $e instanceof TaintedInput
                            ? $e->getJourneyMessage()
                            : $e->message;

                        throw new CodeException(
                            'Error with core stub file docblocks: '
                                . $issue_type
                                . ' - ' . $e->getShortLocationWithPrevious()
                                . ':' . $e->code_location->getColumn()
                                . ' - ' . $message,
                        );
                    }
                }

                if ($functionlike_node_scanner->storage->has_visitor_issues) {
                    $this->file_storage->has_visitor_issues = true;
                }

                if ($this->scan_string_starts
                    && $node instanceof PhpParser\Node\Stmt\Function_
                    && $functionlike_node_scanner->storage instanceof FunctionStorage
                ) {
                    StringStartScanner::scanFunction($node, $functionlike_node_scanner->storage, $this->aliases);
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\If_) {
            if ($node === $this->skip_until) {
                $this->skip_if_descendants = false;
                $this->skip_until = null;
            }

            $if_chain = end($this->if_chains);

            if ($if_chain !== false && $if_chain['if'] === $node) {
                array_pop($this->if_chains);

                if ($if_chain['certain']) {
                    $this->running_branch_depth--;
                }
            }
        } elseif ($node instanceof PhpParser\Node\Stmt\Return_
            && !$this->skip_if_descendants
            && !$this->functionlike_node_scanners
            && $this->conditional_depth === $this->running_branch_depth
        ) {
            // the rest of the file does not run, once the returned expression has been scanned
            $this->skip_if_descendants = true;
        }

        if ($node === $this->hoisted_declaration) {
            $this->skip_if_descendants = true;
            $this->hoisted_declaration = null;
        }

        return null;
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts the statements under an `if (false)`
     */
    private function addNeverDeclaredClassLikes(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\ClassLike && $stmt->name !== null) {
                $fq_classlike_name_lc = strtolower(Type::getFQCLNFromString($stmt->name->name, $this->aliases));

                $this->codebase->classlikes->addNeverDeclaredClassLike($fq_classlike_name_lc);
                $this->file_storage->never_declared_classlikes[$fq_classlike_name_lc] = true;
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

                if ($if_chain['all_false']) {
                    $if_chain['certain'] = true;
                    $this->running_branch_depth++;
                }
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

        return null;
    }
}
