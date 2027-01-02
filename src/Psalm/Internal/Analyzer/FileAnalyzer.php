<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\UnpreparedAnalysisException;
use Psalm\FileManipulation;
use Psalm\Internal\Analyzer\Statements\DeclareAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\IncludeAnalyzer;
use Psalm\Internal\Codebase\Functions;
use Psalm\Internal\Codebase\Reflection;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\ClassReferencesMigrator;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\TypeAlias\LinkableTypeAlias;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Issue\InvalidTypeImport;
use Psalm\Issue\UncaughtThrowInGlobalScope;
use Psalm\Issue\UndefinedDocblockClass;
use Psalm\IssueBuffer;
use Psalm\Node\Stmt\VirtualNop;
use Psalm\NodeTypeProvider;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeFileAnalysisEvent;
use Psalm\Storage\FileStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Union;
use UnexpectedValueException;

use function count;
use function str_starts_with;
use function strtolower;

/**
 * @internal
 * @psalm-consistent-constructor
 */
class FileAnalyzer extends SourceAnalyzer
{
    use CanAlias;
    use HasSuppressedIssues;
    use IncluderState;

    /** What the file has whatever file includes it, see IncluderState */
    private const OWN_STATE = [
        'unsealed' => true,
        'source' => true,
        'project_analyzer' => true,
        'codebase' => true,
        'file_path' => true,
        'file_name' => true,
        'counts_mixed' => true,
        'suppressed_issues' => true,
        'node_data' => true,
        'interface_analyzers_to_analyze' => true,
        'class_analyzers_to_analyze' => true,
        'conditional_class_analyzers' => true,
        'aliased_classes' => true,
        'aliased_classes_flipped' => true,
        'aliased_classes_flipped_replaceable' => true,
        'aliased_functions' => true,
        'aliased_constants' => true,
        'aliases' => true,
        'written_names' => true,
    ];

    private ?string $root_file_path = null;

    private ?string $root_file_name = null;

    /**
     * @var array<string, bool> file => whether it was only required from command-line code
     */
    private array $required_file_paths = [];

    /**
     * @var array<string, bool>
     */
    private array $parent_file_paths = [];

    /**
     * @var array<lowercase-string, InterfaceAnalyzer>
     */
    private array $interface_analyzers_to_analyze = [];

    /**
     * @var array<lowercase-string, ClassAnalyzer>
     */
    private array $class_analyzers_to_analyze = [];

    /**
     * The classes declared in a branch of an `if`, which the statements analyse where the `if` is, in its control
     * flow: only the methods of the file that read their methods (a parent constructor, an inherited body) look them up
     *
     * @var array<lowercase-string, ClassAnalyzer>
     */
    private array $conditional_class_analyzers = [];

    public ?Context $context = null;

    private ?Context $global_context = null;

    /** Whether the types of the expressions are counted: a file including this one leaves that to its own analysis */
    public bool $counts_mixed = true;

    /**
     * The constants a `const` or define() of the file was analysed for, in any branch
     *
     * @var array<string, true>
     */
    public array $analysed_constants = [];

    /**
     * The constants the top-level code of the file declares, null until they are needed
     *
     * @var array<string, true>|null
     */
    public ?array $declared_constants = null;

    public Codebase $codebase;

    /** Whether the top-level code of the file, and the closures in it, only run from the command line */
    public bool $cli_only = false;

    public bool $analysis_stopped = false;

    /** Whether the top-level code of the file included a file that is not analysed, which may have defined any variable */
    public bool $included_unanalyzed_file = false;

    /**
     * The variable-use graph of the code including this file, whose variables the included code reads and writes
     */
    public ?VariableUseGraph $includer_variable_use_graph = null;

    private int $first_statement_offset = -1;

    /** Whether the top-level code of the file always leaves it before its end */
    private bool $end_is_unreachable = false;

    private ?NodeDataProvider $node_data = null;

    private ?Union $return_type = null;

    /**
     * @psalm-mutation-free
     */
    public function __construct(
        public ProjectAnalyzer $project_analyzer,
        protected string $file_path,
        protected string $file_name,
    ) {
        $this->source = $this;
        $this->codebase = $project_analyzer->getCodebase();
        $this->refreshAliases();
    }

    public function analyze(
        ?Context $file_context = null,
        ?Context $global_context = null,
    ): void {
        $codebase = $this->project_analyzer->getCodebase();

        $file_storage = $codebase->file_storage_provider->get($this->file_path);

        if (!$file_storage->deep_scan && !$codebase->server_mode) {
            throw new UnpreparedAnalysisException('File ' . $this->file_path . ' has not been properly scanned');
        }

        foreach ($file_storage->scan_issues as $scan_issue) {
            IssueBuffer::maybeAdd($scan_issue);
        }

        if ($file_storage->has_visitor_issues) {
            $this->analysis_stopped = true;

            return;
        }

        $this->context = $file_context ?? $this->context ?? new Context();
        $this->global_context = $global_context;
        $files_included_before = $this->context->included_files;

        // the statements of a namespace are analysed before the declare statement that precedes it
        if (DeclareAnalyzer::declaresStrictTypes($codebase, $this->file_path)) {
            $this->context->strict_types = true;
        }

        // an included file runs in the scope of the code including it, a function-like or the global scope
        if (!$this->parent_file_paths) {
            NamespaceAnalyzer::startFile();
            IncludeAnalyzer::startFile();
            $this->context->is_global = true;
            $this->context->defineGlobals();
            $this->context->collect_exceptions = $codebase->config->check_for_throws_in_global_scope;
        }

        try {
            $stmts = $codebase->getStatementsForFile($this->file_path);
        } catch (PhpParser\Error) {
            return;
        }

        $event = new BeforeFileAnalysisEvent($this, $this->context, $file_storage, $codebase, $stmts, $this->cli_only);
        $codebase->config->eventDispatcher->dispatchBeforeFileAnalysis($event);
        $this->cli_only = $event->isFileCliOnly();

        if ($codebase->alter_code) {
            foreach ($stmts as $stmt) {
                if (!$stmt instanceof PhpParser\Node\Stmt\Declare_) {
                    $this->first_statement_offset = (int) $stmt->getAttribute('startFilePos');
                    break;
                }
            }
        }

        $taint_flow_graph = $codebase->taint_flow_graph;
        $outer_paths = $taint_flow_graph?->startFile($this->file_path);

        $this->node_data = new NodeDataProvider();

        $leftover_stmts = $this->populateCheckers($stmts);

        if ($codebase->class_transforms) {
            ClassReferencesMigrator::migrate($codebase, $this, $stmts);
        }

        // statements outside a namespace (a shebang line) come before it, so its return or exit doesn't affect them
        $this->context->has_returned = false;

        foreach ($file_storage->docblock_issues as $docblock_issue) {
            IssueBuffer::maybeAdd($docblock_issue);
        }

        $this->reportLegacySyntax($file_storage);

        // if there are any leftover statements, evaluate them,
        // in turn causing the classes/interfaces be evaluated
        if ($leftover_stmts !== []) {
            $this->analyzeTopLevelStatements($this, $leftover_stmts);
        }

        if ($this->parent_file_paths && !$this->analysis_stopped && $this->end_is_unreachable) {
            $returned_types = self::getReturnedTypes($stmts, $this->node_data);

            if ($returned_types !== []) {
                $this->return_type = Type::combineUnionTypeArray($returned_types, $codebase);
            }
        }

        // the files included after a return in a branch may not be
        if ($this->parent_file_paths
            && $this->context->included_files !== $files_included_before
            && self::mayReturnInABranch($stmts)
        ) {
            $this->context->included_files = $files_included_before;
        }

        // check any leftover interfaces not already evaluated
        foreach ($this->interface_analyzers_to_analyze as $interface_analyzer) {
            $interface_analyzer->analyze($this->context);
        }

        // check any leftover classes not already evaluated

        foreach ($this->class_analyzers_to_analyze as $class_analyzer) {
            $class_analyzer->analyze(null, $this->context);
        }

        // what an included file throws may be caught by the code including it, which reports it otherwise
        if (!$this->parent_file_paths) {
            $this->reportUncaughtThrows($this->context);
        }

        $this->checkTypeImports($file_storage, $this->context);

        $event = new AfterFileAnalysisEvent($this, $this->context, $file_storage, $codebase, $stmts);
        $codebase->config->eventDispatcher->dispatchAfterFileAnalysis($event);

        $taint_flow_graph?->endAnalysis($outer_paths);

        $this->clearClassLikeAnalyzers();
    }

    /**
     * @param array<PhpParser\Node\Stmt> $stmts
     * @psalm-capabilities read-props
     */
    private static function mayReturnInABranch(array $stmts, bool $in_branch = false): bool
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Return_) {
                if ($in_branch) {
                    return true;
                }
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Namespace_) {
                if (self::mayReturnInABranch($stmt->stmts)) {
                    return true;
                }
            } elseif (self::mayReturnInABranch(StatementsAnalyzer::getNestedStatements($stmt), true)) {
                return true;
            }
        }

        return false;
    }

    private function reportLegacySyntax(FileStorage $file_storage): void
    {
        $fix_legacy_syntax = $this->codebase->alter_code
            && isset($this->project_analyzer->getIssuesToFix()['LegacySyntax']);

        foreach ($file_storage->legacy_syntax_issues as [$legacy_syntax, $suppressed_issues]) {
            if (!$fix_legacy_syntax) {
                IssueBuffer::maybeAdd($legacy_syntax, $suppressed_issues, true);
            } elseif (!IssueBuffer::isSuppressedInList($legacy_syntax, $suppressed_issues)) {
                FileManipulationBuffer::add($this->file_path, [new FileManipulation(
                    $legacy_syntax->code_location->raw_file_start,
                    $legacy_syntax->code_location->raw_file_end,
                    $legacy_syntax->replacement,
                )]);
            }
        }
    }

    /**
     * Analyses the statements outside the functions and the classes, of the file or of one of its namespaces
     *
     * @param non-empty-list<PhpParser\Node\Stmt> $stmts
     */
    public function analyzeTopLevelStatements(self|NamespaceAnalyzer $source, array $stmts): void
    {
        if ($this->context === null || $this->node_data === null) {
            throw new UnexpectedValueException('The file should be under analysis');
        }

        $statements_analyzer = new StatementsAnalyzer($source, $this->node_data, true);

        if ($statements_analyzer->analyze($stmts, $this->context, $this->global_context) === false) {
            $this->analysis_stopped = true;
        }

        if ($statements_analyzer->included_unanalyzed_file) {
            $this->included_unanalyzed_file = true;
        }

        if ($this->context->has_returned) {
            $this->end_is_unreachable = true;
        }

        if ($statements_analyzer->owns_type_variable_tracker) {
            $statements_analyzer->type_variable_tracker->reconcile(
                new CodeLocation($source, $stmts[0]),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * The types of the `return` statements of the file that can be reached
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @return list<Union>
     * @psalm-capabilities read-props
     */
    private static function getReturnedTypes(array $stmts, NodeDataProvider $node_data): array
    {
        $types = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Return_) {
                $type = $node_data->getType($stmt);

                if ($type !== null) {
                    $types[] = $type->isVoid() ? Type::getNull() : $type;
                }
            } else {
                $nested_stmts = match (true) {
                    $stmt instanceof PhpParser\Node\Stmt\Namespace_ => $stmt->stmts,
                    // a `finally` that always leaves discards what the other blocks return
                    $stmt instanceof PhpParser\Node\Stmt\TryCatch
                        && $stmt->finally !== null
                        && ScopeAnalyzer::leavesScope(
                            ScopeAnalyzer::getControlActions($stmt->finally->stmts, $node_data, []),
                        ) => $stmt->finally->stmts,
                    default => StatementsAnalyzer::getNestedStatements($stmt),
                };

                $types = [...$types, ...self::getReturnedTypes($nested_stmts, $node_data)];
            }
        }

        return $types;
    }

    private function reportUncaughtThrows(Context $context): void
    {
        $statements_analyzer = new StatementsAnalyzer($this, new NodeDataProvider(), true);

        foreach ($statements_analyzer->getUncaughtThrows($context) as $possibly_thrown_exception => $codelocations) {
            foreach ($codelocations as $codelocation) {
                // issues are suppressed in ThrowAnalyzer, CallAnalyzer, etc.
                IssueBuffer::maybeAdd(
                    new UncaughtThrowInGlobalScope(
                        $possibly_thrown_exception . ' is thrown but not caught in global scope',
                        $codelocation,
                    ),
                );
            }
        }
    }

    private function checkTypeImports(FileStorage $file_storage, Context $context): void
    {
        $classlike_storage_provider = $this->codebase->classlike_storage_provider;

        foreach ($file_storage->type_imports as $fq_classlike_name => $aliases) {
            $suppressed_issues = $this->suppressed_issues;

            if ($classlike_storage_provider->has($fq_classlike_name)) {
                $suppressed_issues += $classlike_storage_provider->get($fq_classlike_name)->suppressed_issues;
            }

            foreach ($aliases as $alias) {
                $this->checkTypeImport($alias, $context, $suppressed_issues);
            }
        }
    }

    /**
     * @param array<string> $suppressed_issues
     */
    private function checkTypeImport(LinkableTypeAlias $alias, Context $context, array $suppressed_issues): void
    {
        $codebase = $this->codebase;
        $fq_source_classlike = $alias->declaring_fq_classlike_name;
        $location = new DocblockTypeLocation(
            $this,
            $alias->start_offset,
            $alias->end_offset,
            $alias->line_number,
        );

        $is_source_classlike_valid = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
            $this,
            $fq_source_classlike,
            $location,
            $context,
            $suppressed_issues,
            new ClassLikeNameOptions(
                true,
                true,
                true,
                true,
                true,
            ),
        );

        if ($is_source_classlike_valid === false) {
            return;
        }

        $source_classlike = $codebase->classlikes->getUnAliasedName($fq_source_classlike);

        if (!$codebase->classlike_storage_provider->has($source_classlike)) {
            // `self`, `callable`… are valid names for the check, but not classes to import from
            if ($is_source_classlike_valid) {
                IssueBuffer::maybeAdd(
                    new UndefinedDocblockClass(
                        'Docblock-defined class, interface or enum named ' . $fq_source_classlike
                        . ' does not exist',
                        $location,
                        $fq_source_classlike,
                    ),
                    $suppressed_issues,
                );
            }

            return;
        }

        $imported_alias = 'Type alias ' . $alias->alias_name . ' imported from ' . $fq_source_classlike;

        if ($alias->as_fq_classlike_name !== null
            && $codebase->classlikes->classOrInterfaceOrEnumExists($alias->as_fq_classlike_name)
        ) {
            IssueBuffer::maybeAdd(
                new InvalidTypeImport(
                    $imported_alias . ' is named like the class ' . $alias->as_fq_classlike_name
                    . ', use `as` to rename it',
                    $location,
                ),
                $suppressed_issues,
            );
        }

        $declared = TypeExpander::getDeclaredAlias(
            $codebase,
            new TTypeAlias($source_classlike, $alias->alias_name),
        );
        $declaring_class = $codebase->classlikes->getUnAliasedName($declared->declaring_fq_classlike_name);

        if (TypeExpander::getClassTypeAlias($codebase, $declared) === null) {
            IssueBuffer::maybeAdd(
                new InvalidTypeImport($imported_alias . ' is not defined on the source class', $location),
                $suppressed_issues,
            );
        } elseif (TypeExpander::isCircularTypeAlias($codebase, $declaring_class, $declared->alias_name, true)) {
            IssueBuffer::maybeAdd(
                new InvalidTypeImport($imported_alias . ' is circular', $location),
                $suppressed_issues,
            );
        }
    }

    /**
     * @psalm-external-mutation-free
     */
    public function clearClassLikeAnalyzers(): void
    {
        $this->class_analyzers_to_analyze = [];
        $this->interface_analyzers_to_analyze = [];
        $this->conditional_class_analyzers = [];
    }

    /**
     * @param  array<int, PhpParser\Node\Stmt>  $stmts
     * @param  bool $analyze_namespace_statements false when the file is loaded for another file's analysis: the
     *              statements outside the classes of its namespaces are then left to the file's own analysis, as
     *              the statements outside a namespace, which are returned, are
     * @return list<PhpParser\Node\Stmt>
     */
    public function populateCheckers(array $stmts, bool $analyze_namespace_statements = true): array
    {
        $leftover_stmts = [];

        foreach ($stmts as $stmt) {
            if ($stmt instanceof PhpParser\Node\Stmt\Trait_) {
                $leftover_stmts[] = $stmt;
            } elseif ($stmt instanceof PhpParser\Node\Stmt\ClassLike) {
                $this->addClassLikeAnalyzer($stmt, $this);
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Namespace_) {
                // PhpStorm reads this namespace, whose functions don't exist, and PHP never runs it. The names in it
                // are still changed with the ones of the code.
                if ($stmt->name?->toString() === 'PHPSTORM_META' && !$this->codebase->alter_code) {
                    continue;
                }

                (new NamespaceAnalyzer($stmt, $this))->collectAnalyzableInformation($analyze_namespace_statements);
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Use_ || $stmt instanceof PhpParser\Node\Stmt\GroupUse) {
                $this->visitUse($stmt, $stmts);

                // the docblock before a `use` documents the file (`@var` of the variables it is included into)
                if ($stmt->getDocComment() !== null) {
                    $leftover_stmts[] = new VirtualNop($stmt->getAttributes());
                }
            } else {
                foreach (self::getClassLikesDeclaredInBlocks($stmt) as $conditional_stmt) {
                    $this->addClassLikeAnalyzer($conditional_stmt, $this, true);
                }

                $leftover_stmts[] = $stmt;
            }
        }

        return $leftover_stmts;
    }

    /**
     * The class-likes declared in the blocks of a statement (the branches of an `if`, a `try`, a loop, a `declare`,
     * ...), at any depth
     *
     * @return list<PhpParser\Node\Stmt\ClassLike>
     * @psalm-capabilities read-props
     */
    public static function getClassLikesDeclaredInBlocks(PhpParser\Node\Stmt $stmt): array
    {
        $class_likes = [];

        foreach (StatementsAnalyzer::getNestedStatements($stmt) as $nested_stmt) {
            if ($nested_stmt instanceof PhpParser\Node\Stmt\ClassLike) {
                $class_likes[] = $nested_stmt;
            } else {
                $class_likes = [...$class_likes, ...self::getClassLikesDeclaredInBlocks($nested_stmt)];
            }
        }

        return $class_likes;
    }

    /**
     * Keeps the analyzer of a class, an enum or an interface for the analysis of the file. The scanner skips the
     * declarations in a branch of an `if` it knows is not taken, so the class-like may have no storage, or the storage
     * of another declaration: it is then left out.
     *
     * @param self|NamespaceAnalyzer $source what declares the class-like: the file, or one of its namespaces
     * @param bool $conditional whether the class-like is declared in a block, e.g. a branch of an `if`
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function addClassLikeAnalyzer(
        PhpParser\Node\Stmt\ClassLike $stmt,
        self|NamespaceAnalyzer $source,
        bool $conditional = false,
    ): void {
        if (!$stmt->name) {
            return;
        }

        $fq_class_name = $source instanceof self
            ? $stmt->name->name
            : Type::getFQCLNFromString($stmt->name->name, $source->getAliases());
        $fq_class_name_lc = strtolower($fq_class_name);
        $classlike_storage_provider = $this->codebase->classlike_storage_provider;

        if (!$classlike_storage_provider->has($fq_class_name_lc)
            || !ClassLikeAnalyzer::isStorageDeclaration(
                $classlike_storage_provider->get($fq_class_name_lc),
                $stmt,
                $this->file_path,
            )
        ) {
            return;
        }

        if ($stmt instanceof PhpParser\Node\Stmt\Class_ || $stmt instanceof PhpParser\Node\Stmt\Enum_) {
            $class_analyzer = new ClassAnalyzer($stmt, $source, $fq_class_name);

            if ($conditional) {
                $this->conditional_class_analyzers[$fq_class_name_lc] = $class_analyzer;
            } else {
                $this->class_analyzers_to_analyze[$fq_class_name_lc] = $class_analyzer;
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Interface_ && !$conditional) {
            $this->interface_analyzers_to_analyze[$fq_class_name_lc]
                = new InterfaceAnalyzer($stmt, $source, $fq_class_name);
        }
    }

    /**
     * The analyzer of a class the file declares, in an `if` or not
     *
     * @psalm-mutation-free
     */
    public function getClassAnalyzer(string $fq_class_name_lc): ?ClassAnalyzer
    {
        return $this->class_analyzers_to_analyze[$fq_class_name_lc]
            ?? $this->conditional_class_analyzers[$fq_class_name_lc]
            ?? null;
    }

    public function getMethodMutations(
        MethodIdentifier $method_id,
        Context $this_context,
        bool $from_project_analyzer = false,
    ): void {
        $fq_class_name = $method_id->fq_class_name;
        $method_name = $method_id->method_name;
        $fq_class_name_lc = strtolower($fq_class_name);

        $class_analyzer_to_examine = $this->getClassAnalyzer($fq_class_name_lc);

        if ($class_analyzer_to_examine === null) {
            if (!$from_project_analyzer) {
                $this->project_analyzer->getMethodMutations(
                    $method_id,
                    $this_context,
                    $this->getRootFilePath(),
                    $this->getRootFileName(),
                    $this,
                );
            }

            return;
        }

        $call_context = new Context($this_context->self);
        $call_context->collect_initializations = $this_context->collect_initializations;
        $call_context->collect_nonprivate_initializations = $this_context->collect_nonprivate_initializations;
        $call_context->initialized_methods = $this_context->initialized_methods;
        $call_context->include_location = $this_context->include_location;
        $call_context->calling_method_id = $this_context->calling_method_id;
        $call_context->analysed_closures = $this_context->analysed_closures;
        $call_context->reads_of_unset_properties = $this_context->reads_of_unset_properties;

        foreach ($this_context->vars_possibly_in_scope as $var => $_) {
            if (str_starts_with($var, '$this->')) {
                $call_context->vars_possibly_in_scope[$var] = true;
            }
        }

        foreach ($this_context->vars_in_scope as $var => $type) {
            if (str_starts_with($var, '$this->')) {
                $call_context->vars_in_scope[$var] = $type;
            }
        }

        if (!isset($this_context->vars_in_scope['$this'])) {
            throw new UnexpectedValueException('Should exist');
        }

        $call_context->vars_in_scope['$this'] = $this_context->vars_in_scope['$this'];

        $class_analyzer_to_examine->getMethodMutations($method_name, $call_context);

        $this_context->has_returned = $this_context->has_returned || $call_context->has_returned;

        foreach ($call_context->vars_possibly_in_scope as $var => $_) {
            $this_context->vars_possibly_in_scope[$var] = true;
        }

        foreach ($call_context->vars_in_scope as $var => $type) {
            $this_context->vars_in_scope[$var] = $type;
        }
    }

    /**
     * @psalm-mutation-free
     */
    public function getFunctionLikeAnalyzer(MethodIdentifier $method_id): ?MethodAnalyzer
    {
        $fq_class_name = $method_id->fq_class_name;
        $method_name = $method_id->method_name;

        $fq_class_name_lc = strtolower($fq_class_name);

        return $this->getClassAnalyzer($fq_class_name_lc)?->getFunctionLikeAnalyzer($method_name);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getNamespace(): ?string
    {
        return null;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|write-globals
     */
    public static function clearCache(): void
    {
        TypeTokenizer::clearCache();
        Reflection::clearCache();
        Functions::clearCache();
        IssueBuffer::clearCache();
        FileManipulationBuffer::clearCache();
        FunctionLikeAnalyzer::clearCache();
        IncludedBodies::clearCache();
        ClassLikeStorageProvider::deleteAll();
        FileStorageProvider::deleteAll();
        FileReferenceProvider::clearCache();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRootFileName(): string
    {
        return $this->root_file_name ?: $this->file_name;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRootFilePath(): string
    {
        return $this->root_file_path ?: $this->file_path;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function setRootFilePath(string $file_path, string $file_name): void
    {
        $this->root_file_name = $file_name;
        $this->root_file_path = $file_path;
        $this->counts_mixed = $file_path === $this->file_path;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addRequiredFilePath(string $file_path, bool $from_cli_only_code = false): void
    {
        $this->required_file_paths[$file_path] = $from_cli_only_code
            && ($this->required_file_paths[$file_path] ?? true);
    }

    /**
     * The files this one is analysed from, for a file analysed because of a call from this one
     */
    public function passIncludeChainTo(self $other): void
    {
        $other->parent_file_paths[$this->file_path] = true;

        foreach ($this->parent_file_paths as $parent_file_path => $_) {
            $other->parent_file_paths[$parent_file_path] = true;
        }

        foreach ($this->required_file_paths as $required_file_path => $from_cli_only_code) {
            $other->addRequiredFilePath($required_file_path, $from_cli_only_code);
        }
    }

    /** @psalm-mutation-free */
    #[Override]
    public function hasParentFilePath(string $file_path): bool
    {
        return $this->file_path === $file_path || isset($this->parent_file_paths[$file_path]);
    }

    /** @psalm-mutation-free */
    #[Override]
    public function hasAlreadyRequiredFilePath(string $file_path): bool
    {
        return isset($this->required_file_paths[$file_path]);
    }

    /**
     * Whether the file was only required from command-line code, so its code was analyzed as such
     *
     * @psalm-mutation-free
     */
    public function isRequiredOnlyFromCliOnlyCode(string $file_path): bool
    {
        return $this->required_file_paths[$file_path] ?? false;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, bool> file => whether it was only required from command-line code
     */
    public function getRequiredFilePaths(): array
    {
        return $this->required_file_paths;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getRequireNesting(): int
    {
        return count($this->parent_file_paths);
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getFQCLN(): ?string
    {
        return null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getParentFQCLN(): ?string
    {
        return null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function getClassName(): ?string
    {
        return null;
    }

    /**
     * @return array<string, array<string, Union>>|null
     * @psalm-pure
     */
    #[Override]
    public function getTemplateTypeMap(): ?array
    {
        return null;
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public function isStatic(): bool
    {
        return false;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getFileAnalyzer(): FileAnalyzer
    {
        return $this;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getProjectAnalyzer(): ProjectAnalyzer
    {
        return $this->project_analyzer;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }

    /** @psalm-mutation-free */
    public function getFirstStatementOffset(): int
    {
        return $this->first_statement_offset;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getNodeTypeProvider(): NodeTypeProvider
    {
        if (!$this->node_data) {
            throw new UnexpectedValueException('There should be a node type provider');
        }

        return $this->node_data;
    }

    /** @psalm-mutation-free */
    public function getReturnType(): ?Union
    {
        return $this->return_type;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function clearSourceBeforeDestruction(): void
    {
        unset($this->source);
    }
}
