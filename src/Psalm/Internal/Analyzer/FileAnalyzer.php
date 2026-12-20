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
use Psalm\Internal\Codebase\Functions;
use Psalm\Internal\Codebase\Reflection;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\TypeAliasCollector;
use Psalm\Issue\InvalidTypeImport;
use Psalm\Issue\UncaughtThrowInGlobalScope;
use Psalm\Issue\UndefinedDocblockClass;
use Psalm\IssueBuffer;
use Psalm\Node\Stmt\VirtualNop;
use Psalm\NodeTypeProvider;
use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\BeforeFileAnalysisEvent;
use Psalm\Type;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_keys;
use function array_map;
use function array_pop;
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
     * @var array<string, array<lowercase-string, string>>
     */
    private array $namespace_aliased_classes_flipped = [];

    /**
     * @var array<string, array<string, string>>
     */
    private array $namespace_aliased_classes_flipped_replaceable = [];

    /**
     * @var array<lowercase-string, InterfaceAnalyzer>
     */
    public array $interface_analyzers_to_analyze = [];

    /**
     * @var array<lowercase-string, ClassAnalyzer>
     */
    public array $class_analyzers_to_analyze = [];

    /**
     * The classes declared in a branch of an `if`, which the statements analyse where the `if` is, in its control
     * flow: only the methods of the file that read their methods (a parent constructor, an inherited body) look them up
     *
     * @var array<lowercase-string, ClassAnalyzer>
     */
    public array $conditional_class_analyzers = [];

    public ?Context $context = null;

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

    /**
     * The variable-use graph of the code including this file, whose variables the included code reads and writes
     */
    public ?VariableUseGraph $includer_variable_use_graph = null;

    private int $first_statement_offset = -1;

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
            return;
        }

        if ($file_context) {
            $this->context = $file_context;
        }

        if (!$this->context) {
            $this->context = new Context();
        }

        // the statements of a namespace are analysed before the declare statement that precedes it
        if (DeclareAnalyzer::declaresStrictTypes($codebase, $this->file_path)) {
            $this->context->strict_types = true;
        }

        // a file included from a function-like is in its scope, not the global one
        if (!$this->parent_file_paths) {
            $this->context->is_global = true;
        }
        $this->context->defineGlobals();
        $this->context->collect_exceptions = $codebase->config->check_for_throws_in_global_scope;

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

        $leftover_stmts = $this->populateCheckers($stmts);

        // statements outside a namespace (a shebang line) come before it, so its return or exit doesn't affect them
        $this->context->has_returned = false;

        $this->node_data = new NodeDataProvider();
        $statements_analyzer = new StatementsAnalyzer($this, $this->node_data, true);

        foreach ($file_storage->docblock_issues as $docblock_issue) {
            IssueBuffer::maybeAdd($docblock_issue);
        }

        $fix_legacy_syntax = $codebase->alter_code && isset($this->project_analyzer->getIssuesToFix()['LegacySyntax']);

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

        // if there are any leftover statements, evaluate them,
        // in turn causing the classes/interfaces be evaluated
        if ($leftover_stmts) {
            $this->analysis_stopped = $statements_analyzer->analyze(
                $leftover_stmts,
                $this->context,
                $global_context,
            ) === false;

            if ($statements_analyzer->owns_type_variable_tracker) {
                $statements_analyzer->type_variable_tracker->reconcile(
                    $this->codebase,
                    new CodeLocation($this, $leftover_stmts[0]),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            foreach ($leftover_stmts as $leftover_stmt) {
                if ($leftover_stmt instanceof PhpParser\Node\Stmt\Return_) {
                    if ($leftover_stmt->expr) {
                        $this->return_type =
                            $statements_analyzer->node_data->getType($leftover_stmt->expr) ?? Type::getMixed();
                    } else {
                        $this->return_type = Type::getVoid();
                    }

                    break;
                }
            }
        }

        // check any leftover interfaces not already evaluated
        foreach ($this->interface_analyzers_to_analyze as $interface_analyzer) {
            $interface_analyzer->analyze($this->context);
        }

        // check any leftover classes not already evaluated

        foreach ($this->class_analyzers_to_analyze as $class_analyzer) {
            $class_analyzer->analyze(null, $this->context);
        }

        if ($codebase->config->check_for_throws_in_global_scope) {
            $uncaught_throws = $statements_analyzer->getUncaughtThrows($this->context);
            foreach ($uncaught_throws as $possibly_thrown_exception => $codelocations) {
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

        // validate type imports
        foreach ($file_storage->type_imports as $alias) {
            $location = new DocblockTypeLocation(
                $this->getSource(),
                $alias->start_offset,
                $alias->end_offset,
                $alias->line_number,
            );
            $fq_source_classlike = $alias->declaring_fq_classlike_name;
            $is_source_classlike_valid = ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                $this->getSource(),
                $fq_source_classlike,
                $location,
                $file_context,
                $this->suppressed_issues,
                new ClassLikeNameOptions(
                    true,
                    true,
                    true,
                    true,
                    true,
                ),
            );

            if ($is_source_classlike_valid === false) {
                continue;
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
                        $this->suppressed_issues,
                    );
                }

                continue;
            }

            if ($alias->as_fq_classlike_name !== null
                && $codebase->classlikes->classOrInterfaceOrEnumExists($alias->as_fq_classlike_name)
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidTypeImport(
                        'Type alias ' . $alias->alias_name
                        . ' imported from ' . $fq_source_classlike
                        . ' is named like the class ' . $alias->as_fq_classlike_name
                        . ', use `as` to rename it',
                        $location,
                    ),
                );
            }

            $referenced_class_storage = $codebase->classlike_storage_provider->get($source_classlike);
            if (!isset($referenced_class_storage->type_aliases[$alias->alias_name])) {
                IssueBuffer::maybeAdd(
                    new InvalidTypeImport(
                        'Type alias ' . $alias->alias_name
                        . ' imported from ' . $fq_source_classlike
                        . ' is not defined on the source class',
                        $location,
                    ),
                );
            } elseif (self::isCircularTypeAlias($codebase, $source_classlike, $alias->alias_name)) {
                IssueBuffer::maybeAdd(
                    new InvalidTypeImport(
                        'Type alias ' . $alias->alias_name
                        . ' imported from ' . $fq_source_classlike
                        . ' is circular',
                        $location,
                    ),
                );
            }
        }

        $event = new AfterFileAnalysisEvent($this, $this->context, $file_storage, $codebase, $stmts);
        $codebase->config->eventDispatcher->dispatchAfterFileAnalysis($event);

        $this->class_analyzers_to_analyze = [];
        $this->interface_analyzers_to_analyze = [];
        $this->conditional_class_analyzers = [];
    }

    /**
     * Whether a class type alias contains itself through the aliases its type imports
     *
     * @psalm-mutation-free
     */
    private static function isCircularTypeAlias(
        Codebase $codebase,
        string $fq_classlike_name,
        string $alias_name,
    ): bool {
        $alias_id = strtolower($fq_classlike_name) . '::' . $alias_name;
        $to_visit = [[$fq_classlike_name, $alias_name]];
        $visited = [];

        while ($to_visit) {
            [$declaring_classlike, $name] = array_pop($to_visit);

            $storage = $codebase->classlikes->getStorageFor($declaring_classlike);
            $replacement_atomic_types = $storage?->type_aliases[$name]->replacement_atomic_types ?? [];

            if ($replacement_atomic_types === []) {
                continue;
            }

            $collector = new TypeAliasCollector();
            $collector->traverseArray($replacement_atomic_types);

            foreach ($collector->getTypeAliases() as $imported_alias) {
                $imported_classlike = $codebase->classlikes->getUnAliasedName(
                    $imported_alias->declaring_fq_classlike_name,
                );
                $imported_id = strtolower($imported_classlike) . '::' . $imported_alias->alias_name;

                if ($imported_id === $alias_id) {
                    return true;
                }

                if (!isset($visited[$imported_id])) {
                    $visited[$imported_id] = true;
                    $to_visit[] = [$imported_classlike, $imported_alias->alias_name];
                }
            }
        }

        return false;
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
                $this->populateClassLikeAnalyzers($stmt);
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Namespace_) {
                $namespace_name = $stmt->name ? $stmt->name->toString() : '';

                $namespace_analyzer = new NamespaceAnalyzer($stmt, $this);
                $namespace_analyzer->collectAnalyzableInformation($analyze_namespace_statements);

                $this->namespace_aliased_classes_flipped[$namespace_name] =
                    $namespace_analyzer->getAliasedClassesFlipped();
                $this->namespace_aliased_classes_flipped_replaceable[$namespace_name] =
                    $namespace_analyzer->getAliasedClassesFlippedReplaceable();
            } elseif ($stmt instanceof PhpParser\Node\Stmt\Use_ || $stmt instanceof PhpParser\Node\Stmt\GroupUse) {
                if ($stmt instanceof PhpParser\Node\Stmt\Use_) {
                    $this->visitUse($stmt);
                } else {
                    $this->visitGroupUse($stmt);
                }

                // the docblock before a `use` documents the file (`@var` of the variables it is included into)
                if ($stmt->getDocComment() !== null) {
                    $leftover_stmts[] = new VirtualNop($stmt->getAttributes());
                }
            } else {
                foreach (self::getClassLikesDeclaredInBlocks($stmt) as $conditional_stmt) {
                    $this->populateClassLikeAnalyzers($conditional_stmt, true);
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
        $blocks = [];

        if ($stmt instanceof PhpParser\Node\Stmt\If_) {
            $blocks = [$stmt->stmts, ...array_map(
                static fn(PhpParser\Node\Stmt\ElseIf_ $elseif): array => $elseif->stmts,
                $stmt->elseifs,
            )];

            if ($stmt->else) {
                $blocks[] = $stmt->else->stmts;
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\TryCatch) {
            $blocks = [$stmt->stmts, ...array_map(
                static fn(PhpParser\Node\Stmt\Catch_ $catch): array => $catch->stmts,
                $stmt->catches,
            )];

            if ($stmt->finally) {
                $blocks[] = $stmt->finally->stmts;
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Switch_) {
            $blocks = array_map(
                static fn(PhpParser\Node\Stmt\Case_ $case): array => $case->stmts,
                $stmt->cases,
            );
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Block
            || $stmt instanceof PhpParser\Node\Stmt\While_
            || $stmt instanceof PhpParser\Node\Stmt\Do_
            || $stmt instanceof PhpParser\Node\Stmt\For_
            || $stmt instanceof PhpParser\Node\Stmt\Foreach_
        ) {
            $blocks = [$stmt->stmts];
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Declare_ && $stmt->stmts !== null) {
            $blocks = [$stmt->stmts];
        }

        $class_likes = [];

        foreach ($blocks as $block) {
            foreach ($block as $block_stmt) {
                if ($block_stmt instanceof PhpParser\Node\Stmt\ClassLike) {
                    $class_likes[] = $block_stmt;
                } else {
                    $class_likes = [...$class_likes, ...self::getClassLikesDeclaredInBlocks($block_stmt)];
                }
            }
        }

        return $class_likes;
    }

    /**
     * @param bool $conditional whether the class-like is declared in a block, e.g. a branch of an `if`
     */
    private function populateClassLikeAnalyzers(PhpParser\Node\Stmt\ClassLike $stmt, bool $conditional = false): void
    {
        if ($stmt instanceof PhpParser\Node\Stmt\Class_ || $stmt instanceof PhpParser\Node\Stmt\Enum_) {
            if (!$stmt->name) {
                return;
            }

            // this can happen when stubbing
            if (!$this->codebase->classExists($stmt->name->name)
                && !$this->codebase->classlikes->enumExists($stmt->name->name)
            ) {
                return;
            }

            if (!$this->isStorageDeclaration($stmt, $stmt->name->name)) {
                return;
            }

            $class_analyzer = new ClassAnalyzer($stmt, $this, $stmt->name->name);

            $fq_class_name = $class_analyzer->getFQCLN();

            if ($conditional) {
                $this->conditional_class_analyzers[strtolower($fq_class_name)] = $class_analyzer;
            } else {
                $this->class_analyzers_to_analyze[strtolower($fq_class_name)] = $class_analyzer;
            }
        } elseif ($stmt instanceof PhpParser\Node\Stmt\Interface_) {
            if (!$stmt->name || $conditional) {
                return;
            }

            // this can happen when stubbing
            if (!$this->codebase->interfaceExists($stmt->name->name)
                || !$this->isStorageDeclaration($stmt, $stmt->name->name)
            ) {
                return;
            }

            $class_analyzer = new InterfaceAnalyzer($stmt, $this, $stmt->name->name);

            $fq_class_name = $class_analyzer->getFQCLN();

            $this->interface_analyzers_to_analyze[strtolower($fq_class_name)] = $class_analyzer;
        }
    }

    private function isStorageDeclaration(PhpParser\Node\Stmt\ClassLike $stmt, string $fq_class_name): bool
    {
        return ClassLikeAnalyzer::isStorageDeclaration(
            $this->codebase->classlike_storage_provider->get($fq_class_name),
            $stmt,
            $this->file_path,
        );
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addNamespacedClassAnalyzer(string $fq_class_name, ClassAnalyzer $class_analyzer): void
    {
        $this->class_analyzers_to_analyze[strtolower($fq_class_name)] = $class_analyzer;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addNamespacedInterfaceAnalyzer(string $fq_class_name, InterfaceAnalyzer $interface_analyzer): void
    {
        $this->interface_analyzers_to_analyze[strtolower($fq_class_name)] = $interface_analyzer;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function addConditionalClassAnalyzer(string $fq_class_name, ClassAnalyzer $class_analyzer): void
    {
        $this->conditional_class_analyzers[strtolower($fq_class_name)] = $class_analyzer;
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
     * @psalm-mutation-free
     * @return array<lowercase-string, string>
     */
    #[Override]
    public function getAliasedClassesFlipped(?string $namespace_name = null): array
    {
        if ($namespace_name && isset($this->namespace_aliased_classes_flipped[$namespace_name])) {
            return $this->namespace_aliased_classes_flipped[$namespace_name];
        }

        return $this->aliased_classes_flipped;
    }

    /**
     * @psalm-mutation-free
     * @return array<string, string>
     */
    #[Override]
    public function getAliasedClassesFlippedReplaceable(?string $namespace_name = null): array
    {
        if ($namespace_name && isset($this->namespace_aliased_classes_flipped_replaceable[$namespace_name])) {
            return $this->namespace_aliased_classes_flipped_replaceable[$namespace_name];
        }

        return $this->aliased_classes_flipped_replaceable;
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
     * @psalm-external-mutation-free
     */
    public function addParentFilePath(string $file_path): void
    {
        $this->parent_file_paths[$file_path] = true;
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

    /**
     * @psalm-mutation-free
     * @return list<string>
     */
    public function getParentFilePaths(): array
    {
        return array_keys($this->parent_file_paths);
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
