<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Attribute;
use InvalidArgumentException;
use Override;
use PhpParser;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\DocComment;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\UnresolvableConstantException;
use Psalm\FileManipulation;
use Psalm\Internal\Algebra\FormulaGenerator;
use Psalm\Internal\Analyzer\FunctionLike\ReturnTypeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLike\ReturnTypeCollector;
use Psalm\Internal\Analyzer\Statements\DeclareAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Assignment\InstancePropertyAssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallPurityResolver;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\CallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\DestructorAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\Expression\SyntaxVersionAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\TypeMismatch\PropertyTypeMismatchReporter;
use Psalm\Internal\Codebase\CliOutput;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\PhpVisitor\ReadVariablesVisitor;
use Psalm\Internal\PhpVisitor\UnknownThrowsCallFinder;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\Internal\Scope\LoopScope;
use Psalm\Internal\Scope\PendingReturn;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\IterationPurity;
use Psalm\Internal\Type\PurityWildcardPaths;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateLowerBoundDeclaration;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\TypeVisitor\GeneratedParamNamer;
use Psalm\Internal\TypeVisitor\KeyOfListReleaser;
use Psalm\Internal\TypeVisitor\MissingTypeArgumentsChecker;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\ImpureFunctionCall;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\InvalidDocblockParamName;
use Psalm\Issue\InvalidOverride;
use Psalm\Issue\InvalidParamDefault;
use Psalm\Issue\InvalidThrow;
use Psalm\Issue\MethodSignatureMismatch;
use Psalm\Issue\MismatchingDocblockParamType;
use Psalm\Issue\MissingAbstractPureAnnotation;
use Psalm\Issue\MissingClosureParamType;
use Psalm\Issue\MissingOverrideAttribute;
use Psalm\Issue\MissingParamType;
use Psalm\Issue\MissingThrowsDocblock;
use Psalm\Issue\ParadoxicalCondition;
use Psalm\Issue\ReferenceConstraintViolation;
use Psalm\Issue\ReservedWord;
use Psalm\Issue\UnresolvableConstant;
use Psalm\Issue\UnusedClosureParam;
use Psalm\Issue\UnusedDocblockParam;
use Psalm\Issue\UnusedParam;
use Psalm\Issue\UnusedThrowsDocblock;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualPropertyFetch;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Stmt\VirtualWhile;
use Psalm\Node\VirtualIdentifier;
use Psalm\Node\VirtualNode;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\PropertyStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_any;
use function array_column;
use function array_diff_key;
use function array_filter;
use function array_find_key;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function end;
use function explode;
use function hash;
use function implode;
use function in_array;
use function is_string;
use function ltrim;
use function max;
use function preg_match;
use function preg_split;
use function reset;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strrpos;
use function strtolower;
use function strval;
use function substr;

use const ARRAY_FILTER_USE_KEY;
use const PHP_INT_MAX;
use const PREG_SPLIT_NO_EMPTY;

/**
 * @internal
 * @template-covariant TFunction as Closure|Function_|ClassMethod|ArrowFunction
 * @psalm-import-type CapabilitySet from Capabilities
 */
abstract class FunctionLikeAnalyzer extends SourceAnalyzer
{
    /** Whether the analysis stopped before the end of the body */
    public bool $analysis_stopped = false;

    /** Whether a part of the body that may run was not analysed */
    public bool $has_unanalyzed_code = true;

    /**
     * The name a class that uses the trait of the method has it under, when that is an alias because the class has
     * another method of its name (`use T { show as doShow; }` beside its own `show()`)
     */
    public ?string $name_in_class = null;

    use HasSuppressedIssues;

    private const MAGIC_METHODS_WITH_REQUIRED_PARAMS = [
        '__call',
        '__callstatic',
        '__get',
        '__set',
        '__isset',
        '__unset',
        '__unserialize',
        '__set_state',
    ];

    protected Codebase $codebase;

    protected bool $is_static = false;

    /**
     * The variables at the returns, null unless the analysis adds the mutations of the body to its context
     *
     * @var ?array<string, Union>
     */
    private ?array $return_vars_in_scope = null;

    /**
     * @var array<string, bool>
     */
    private array $return_vars_possibly_in_scope = [];

    private ?Union $local_return_type = null;

    /**
     * The arrays held by properties that an unset() left with a value their type does not allow: by variable, the
     * property, the declared type, and the unset() and the issues suppressed there
     *
     * @var array<string, array{string, Union, CodeLocation, array<string>}>
     */
    private array $property_unsets = [];

    /**
     * @var array<string, bool>
     */
    protected static array $no_effects_hashes = [];

    public bool $track_mutations = false;

    /** @var CapabilitySet */
    public int $inferred_capabilities = Capabilities::NONE;

    /**
     * The part of $inferred_capabilities a closure needs for something other than reading and
     * writing the variables it captured by reference: a closure literal passed as an argument
     * reads and writes them in the scope calling with it, which already required what writing
     * them needs where it created the closure.
     *
     * @var CapabilitySet
     */
    public int $inferred_capabilities_beyond_captures = Capabilities::NONE;

    /**
     * Whether the mutation being signalled is the closure's reading or writing of a variable it
     * captured by reference.
     */
    public bool $signalling_by_ref_capture = false;

    /** Whether the regular analysis skipped the body because the signature fails its check */
    public bool $body_skipped = false;

    /**
     * The mutations performed by this function-like itself, excluding those of
     * the unannotated callees in $deferred_callees.
     *
     * @var CapabilitySet
     */
    public int $intrinsic_capabilities = Capabilities::NONE;

    /**
     * The unannotated project function-likes called by this function-like
     * (graph node => whether mutations of the callee's own instance are fine),
     * whose levels are only known after analysis.
     *
     * @var array<string, bool>
     */
    public array $deferred_callees = [];

    /**
     * Whether the parameter default values are being analysed: what they do is recorded in
     * $param_default_intrinsic_capabilities and $param_default_callees instead.
     */
    public bool $tracking_param_defaults = false;

    /**
     * The mutations performed by the parameter default values themselves.
     *
     * @var CapabilitySet
     */
    public int $param_default_intrinsic_capabilities = Capabilities::NONE;

    /**
     * The unannotated project function-likes called by the parameter default values.
     *
     * @var array<string, bool>
     */
    public array $param_default_callees = [];

    /**
     * The purity templates of the enclosing scopes this closure called closures of: its purity
     * depends on them, so its type carries them (name => template).
     *
     * @var array<string, TTemplateParam>
     */
    public array $used_purity_templates = [];

    /**
     * Where the parameters of this function-like would take the `_` purity (`Closure[_]`,
     * `Traversable[_]`): what it does by calling the closures, iterating the iterables and calling
     * the methods found there, which the `_` would charge to its callers instead. Its purity is
     * inferred without those, and `--alter` adds the `_` (param name => paths =>
     * true, {@see PurityWildcardPaths}).
     *
     * @var array<string, array<string, true>>
     */
    public array $purity_wildcard_candidates = [];

    /**
     * The purity templates standing for the purity arguments of receivers a parameter's `_` could
     * take, while the purity of a call on them is inferred (marker name => param name and path,
     * {@see PurityWildcardInference}).
     *
     * @var array<string, array{string, string}>
     */
    public array $purity_wildcard_markers = [];

    /**
     * The variables the body may assign, lazily computed (variable name => true), besides the
     * value variables of foreach loops, which are in $foreach_values.
     *
     * @var array<string, true>|null
     */
    private ?array $reassigned_params = null;

    /**
     * What the value variables of the foreach loops of the body iterate over, lazily computed.
     *
     * @var array<string, list<PhpParser\Node\Expr>>|null
     */
    private ?array $foreach_values = null;

    /**
     * The variables the body passes by reference to a call, as its analysis finds them
     *
     * @var array<string, true>
     */
    private array $vars_passed_by_reference = [];

    /**
     * The docblock types of the parameters as written, or their native types, lazily computed.
     *
     * @var array<string, list<string>>|null
     */
    private ?array $param_type_strings = null;

    /**
     * Whether the exceptions of the calls are those their callees declare, by the start and end offsets of where they
     * are merged (see recordCallWithKnownThrows()). A call of several callees is known when all of them are
     *
     * @var array<string, bool>
     */
    private array $calls_with_known_throws = [];

    /**
     * Whether the body may throw what it doesn't collect: a `throw` where MissingThrowsDocblock is suppressed, or an
     * implicit call
     */
    private bool $throws_unknown_exceptions = false;

    /**
     * Whether the signature return type rules out the docblock one, by the class the body is analysed in, lazily
     * computed (see ReturnTypeAnalyzer::isDocblockReturnTypeRejected())
     *
     * @var array<string, bool>
     */
    private array $docblock_return_type_rejected = [];

    /**
     * The parameters whose docblock type has an error, by name: that type, and the one the body has instead
     *
     * @var array<string, array{docblock_type: Union, body_type: Union}>
     */
    private array $rejected_params = [];

    /**
     * Holds param nodes for functions with func_get_args calls
     *
     * @var array<string, DataFlowNode>
     */
    public array $param_nodes = [];

    /**
     * The id the taint nodes of the parameters of the body have (see DataFlowNode::getForMethodArgument())
     */
    public ?string $body_taint_id = null;

    /**
     * @param TFunction $function
     * @psalm-mutation-free
     */
    public function __construct(
        protected Closure|Function_|ClassMethod|ArrowFunction $function,
        SourceAnalyzer $source,
        protected FunctionLikeStorage $storage,
    ) {
        $this->source = $source;
        $this->file_path = $source->getFilePath();
        $this->file_name = $source->getFileName();
        $this->suppressed_issues = $source->getSuppressedIssues();
        $this->codebase = $source->getCodebase();
    }

    /**
     * Puts the constants of the file scope in the one of the body: while it is recorded, only those it names, and the
     * file including it is asked for another one when the body reads it (`constant($name)`)
     */
    private function addConstantsOfFile(Context $context, ?Context $global_context): void
    {
        $names = IncludedBodies::isRecording() ? self::getNamesOfConstants($this->function) : null;
        $body_id = $this->getFilePath() . ':' . $this->function->getStartFilePos();

        $constants = IncludedBodies::ask(
            'constants of ' . $body_id,
            $global_context,
            static fn(?Context $includer): array => $names === null
                ? $includer->constants ?? []
                : array_filter(
                    $includer->constants ?? [],
                    static fn(string $name): bool => self::isNamed($name, $names),
                    ARRAY_FILTER_USE_KEY,
                ),
        );

        foreach ($constants as $const_name => $type) {
            if (!$context->hasVariable($const_name)) {
                $context->vars_in_scope[$const_name] = $type;
            }
        }

        if ($names !== null) {
            // a method followed with the scope of its caller finds what its caller does
            $context->unexpected_constants ??= static fn(string $const_name): ?Union
                => self::isNamed($const_name, $names)
                    ? null
                    : IncludedBodies::ask(
                        'constant ' . $const_name . ' of the file scope',
                        $global_context,
                        static fn(?Context $includer): ?Union => $includer->constants[$const_name] ?? null,
                    );
        }
    }

    /**
     * @param array<string, true> $names without their namespaces
     * @psalm-pure
     */
    private static function isNamed(string $const_name, array $names): bool
    {
        return isset($names[substr($const_name, (int) strrpos('\\' . $const_name, '\\'))]);
    }

    /**
     * The names, without their namespaces, of the constants the function-like fetches or may give to define() or
     * constant(), null if the code it includes may fetch others
     *
     * @return ?array<string, true>
     */
    private static function getNamesOfConstants(PhpParser\Node\FunctionLike $function): ?array
    {
        $names = [];

        foreach ((new NodeFinder())->find($function, static fn(): bool => true) as $node) {
            if ($node instanceof PhpParser\Node\Expr\ConstFetch) {
                $names[$node->name->getLast()] = true;
            } elseif ($node instanceof PhpParser\Node\Scalar\String_) {
                $names[substr($node->value, (int) strrpos('\\' . $node->value, '\\'))] = true;
            } elseif ($node instanceof PhpParser\Node\Expr\Include_ || $node instanceof PhpParser\Node\Expr\Eval_) {
                return null;
            }
        }

        return $names;
    }

    /**
     * @param bool          $add_mutations  whether or not to add mutations to this method
     * @param array<string, Union> $byref_vars
     * @param-out array<string, Union> $byref_vars
     * @return false|null
     * @psalm-suppress PossiblyUnusedReturnValue unused but seems important
     * @psalm-suppress ComplexMethod Unavoidably complex
     */
    public function analyze(
        Context $context,
        NodeDataProvider $type_provider,
        ?Context $global_context = null,
        bool $add_mutations = false,
        array &$byref_vars = [],
    ): ?bool {
        $storage = $this->storage;

        // the variables at the returns of an earlier analysis of the body are not those of this one: it may follow
        // calls the earlier one did not. $context->constructor_exits has those of the constructor being checked
        $this->return_vars_in_scope = $add_mutations && $context->constructor_exits?->constructor !== $storage
            ? []
            : null;
        $this->return_vars_possibly_in_scope = [];

        // the code runs under the strict_types of its own file, which for a trait is not the file of the class
        $context->strict_types = DeclareAnalyzer::declaresStrictTypes($this->codebase, $this->getFilePath());

        $function_stmts = $this->function->getStmts() ?: [];

        if ($this->function instanceof ArrowFunction
            && isset($function_stmts[0])
            && $function_stmts[0] instanceof PhpParser\Node\Stmt\Return_
            && $function_stmts[0]->expr
        ) {
            $function_stmts[0]->setAttributes($function_stmts[0]->expr->getAttributes());
        }

        // no statement can be added before the expression of an arrow function or a property hook
        if ($this->function instanceof ArrowFunction || ($function_stmts[0] ?? null) instanceof VirtualNode) {
            $context->branch_point = 0;
        }

        $this->addConstantsOfFile($context, $global_context);

        $codebase = $this->codebase;
        $project_analyzer = $this->getProjectAnalyzer();

        $docblock_suppressed_issues = $storage->docblock_suppressed_issues;

        IssueBuffer::addUnusedDocblockSuppressions(
            $codebase,
            $storage->location !== null ? $storage->location->file_path : $this->getFilePath(),
            $docblock_suppressed_issues,
        );

        if ($storage->stmt_location !== null) {
            $codebase->taint_flow_graph?->addSuppressions(
                $docblock_suppressed_issues,
                $storage->stmt_location->file_path,
                $storage->stmt_location->raw_file_start,
                $storage->stmt_location->raw_file_end,
            );
        }

        $this->suppressed_issues = $this->getSource()->getSuppressedIssues() + $storage->suppressed_issues;
        if ($this instanceof MethodAnalyzer && $context->self !== null) {
            $this->suppressed_issues += $codebase->classlike_storage_provider->get($context->self)->suppressed_issues;
        }

        foreach ($storage->docblock_issues as $docblock_issue) {
            IssueBuffer::maybeAdd($docblock_issue, $this->getSuppressedIssues());
        }

        $this->checkOverloadsAgainstSignature($storage);

        TemplateDefaults::checkBounds(
            $this,
            $storage->template_types ?? [],
            $storage->template_defaults,
            $storage->template_default_locations,
            $context->self,
            $context->parent,
            ($storage instanceof MethodStorage ? $storage->defining_fqcln . '::' : '') . $storage->cased_name,
            $this->getSuppressedIssues(),
        );

        TemplateLowerBoundDeclaration::check(
            $this,
            $storage,
            $context->self,
            $context->parent,
            ($storage instanceof MethodStorage ? $storage->defining_fqcln . '::' : '') . $storage->cased_name,
            $this->getSuppressedIssues(),
        );

        if (!$context->collect_initializations) {
            $this->checkIntMasksOutsideSignature($storage);
        }

        $function_information = $this->getFunctionInformation(
            $context,
            $codebase,
            $type_provider,
            $storage,
            $add_mutations,
        );

        if ($function_information === null) {
            return null;
        }

        [
            $real_method_id,
            $method_id,
            $appearing_class_storage,
            $hash,
            $cased_method_id,
            $overridden_method_ids,
        ] = $function_information;

        if ($this instanceof MethodAnalyzer && !$context->collect_initializations) {
            $this->checkTaintEscapeWithoutEffect();
        }

        if (($storage instanceof MethodStorage || $storage instanceof FunctionStorage)
            && $storage->is_static
        ) {
            $this->is_static = true;
        }

        $statements_analyzer = new StatementsAnalyzer($this, $type_provider, true);
        $statements_analyzer->collects_initializations = $context->collect_initializations;

        // A method can be analyzed again to collect the properties it initializes, in the context of a
        // class calling or inheriting it (see CallAnalyzer::collectSpecialInformation()): its parameters stay those of
        // every call, so linking its nodes to those of that class there would make any call to it, on any object,
        // reach the properties of that class. Its regular analysis adds its taint paths.
        if ($context->collect_initializations) {
            $statements_analyzer->taint_flow_graph = null;
            $statements_analyzer->data_flow_graph = $statements_analyzer->variable_use_graph;
        }

        $byref_uses = [];
        if ($this instanceof ClosureAnalyzer && $this->function instanceof Closure) {
            foreach ($this->function->uses as $use) {
                if (!is_string($use->var->name)) {
                    continue;
                }

                $use_var_id = '$' . $use->var->name;

                $use_location = new CodeLocation($this, $use);

                $use_assignment = null;

                if ($statements_analyzer->data_flow_graph) {
                    $use_assignment = DataFlowNode::getForAssignment(
                        $use_var_id,
                        $use_location,
                    );

                    $statements_analyzer->data_flow_graph->addNode($use_assignment);

                    if ($statements_analyzer->taint_flow_graph) {
                        TaintStore::recordClosureUse(
                            $statements_analyzer,
                            $statements_analyzer->taint_flow_graph,
                            $context->vars_in_scope[$use_var_id],
                            $use_assignment,
                        );
                    }

                    $context->vars_in_scope[$use_var_id] =
                        $context->vars_in_scope[$use_var_id]->addParentNodes(
                            [$use_assignment->id => $use_assignment],
                        );
                }

                if ($use->byRef) {
                    $byref_uses[$use_var_id] = true;

                    if ($statements_analyzer->data_flow_graph && $use_assignment) {
                        $statements_analyzer->data_flow_graph->addPath(
                            $use_assignment,
                            DataFlowNode::getForClosureUse(),
                            'closure-use',
                        );
                    }
                } else {
                    $statements_analyzer->registerVariable($use_var_id, $use_location, null);
                }
            }

            $statements_analyzer->byref_uses = $byref_uses;
        } elseif ($this instanceof ClosureAnalyzer
            && $this->function instanceof ArrowFunction
            && $this->source instanceof StatementsAnalyzer
        ) {
            $statements_analyzer->included_unanalyzed_file = $this->source->included_unanalyzed_file;

            $param_var_ids = [];

            foreach ($this->function->params as $param) {
                if ($param->var instanceof PhpParser\Node\Expr\Variable && is_string($param->var->name)) {
                    $param_var_ids['$' . $param->var->name] = true;
                }
            }

            // an arrow function reads the variables of the enclosing scope, possibly undefined ones included
            foreach ($context->vars_in_scope as $var_id => $type) {
                if (!isset($param_var_ids[$var_id])
                    && ($type->possibly_undefined || $type->possibly_undefined_from_try)
                    && ($first_appearance = $this->source->getFirstAppearance($var_id))
                ) {
                    $statements_analyzer->registerEnclosingVariable($var_id, $first_appearance);
                }
            }
        }

        if ($storage->template_types !== null && $storage->template_types !== []) {
            foreach ($storage->template_types as $param_name => $_) {
                $fq_classlike_name = Type::getFQCLNFromString(
                    $param_name,
                    $this->getAliases(),
                );

                if ($codebase->classOrInterfaceExists($fq_classlike_name, null, $context)) {
                    IssueBuffer::maybeAdd(
                        new ReservedWord(
                            'Cannot use ' . $param_name . ' as template name since the class already exists',
                            new CodeLocation($this, $this->function),
                            'resource',
                        ),
                        $this->getSuppressedIssues(),
                    );
                }
            }
        }

        $params = $storage->params;

        if ($codebase->alter_code) {
            $this->alterParams($codebase, $storage, $params, $context);
        }

        if ($codebase->methods_to_rename && $this instanceof MethodAnalyzer) {
            $new_method_name = $codebase->methods_to_rename[strtolower((string) $this->getMethodId())] ?? null;

            if ($new_method_name !== null) {
                FileManipulationBuffer::add(
                    $this->getFilePath(),
                    [
                        new FileManipulation(
                            (int) $this->function->name->getAttribute('startFilePos'),
                            (int) $this->function->name->getAttribute('endFilePos') + 1,
                            $new_method_name,
                        ),
                    ],
                );
            }
        }

        if ($storage instanceof MethodStorage
            && $method_id instanceof MethodIdentifier
            && $overridden_method_ids
        ) {
            $params = $codebase->methods->getMethodParams(
                $method_id,
                $this,
            );
        }

        $context->capabilities = Capabilities::forBody($storage->capabilities, $storage->has_mutations_annotation);
        if ($storage instanceof MethodStorage) {
            if (
                // Allow constructors to mutate (override immutability)
                str_ends_with((string) $storage->cased_name, '__construct')

                // ???
                || $storage->mutation_free_assumed
            ) {
                $context->capabilities |= Capabilities::EXTERNAL_MUTATION_FREE;
            }
        }

        $this->checkDeprecatedSignature();

        if ($cased_method_id !== null && !$context->collect_initializations) {
            $this->checkMissingTypeArguments(
                $codebase,
                $storage,
                $params,
                // an inherited constructor and the method of a trait are analyzed for each class that has them
                $storage instanceof MethodStorage && $storage->defining_fqcln !== null
                    ? $storage->defining_fqcln . '::' . (string) $storage->cased_name
                    : $cased_method_id,
            );
        }

        $check_stmts = $this->processParams(
            $statements_analyzer,
            $storage,
            $cased_method_id,
            $params,
            $this->function->params,
            $context,
            ($storage->template_types ?? []) !== [] || ($appearing_class_storage->template_types ?? []) !== [],
        );

        if (!$this->checkGlobalTypes($storage, $context)) {
            $check_stmts = false;
        }

        $classlike_storage = $context->self ? $codebase->classlike_storage_provider->get($context->self) : null;

        // as for the type of a parameter, but the body is analysed anyway: an assertion doesn't change how it is
        foreach ([$storage->assertions, $storage->if_true_assertions, $storage->if_false_assertions] as $assertions) {
            foreach ($assertions as $assertion) {
                foreach ($assertion->rule as $rule) {
                    $atomic_type = $rule->getAtomicType();

                    if ($atomic_type !== null && $storage->location) {
                        // `!number` is `!int|float`, which is reported when the docblock is scanned
                        if (!$rule instanceof IsType
                            && $atomic_type instanceof TNamedObject
                            && count(TypeExpander::getTypesOfDocblockName($codebase, $atomic_type) ?? []) > 1
                        ) {
                            IssueBuffer::maybeAdd(
                                new InvalidDocblock(
                                    'Docblock assertions cannot have a prefix before '
                                        . ($atomic_type->text ?? $atomic_type->value) . ', which is a union',
                                    $storage->location,
                                ),
                                $storage->suppressed_issues + $this->suppressed_issues,
                            );
                        }

                        /** @psalm-suppress UnusedMethodCall This call actually has the side effect of creating issues */
                        TypeExpander::expandUnion(
                            $codebase,
                            new Union([$atomic_type]),
                            $classlike_storage->name ?? null,
                            $classlike_storage->name ?? null,
                            $classlike_storage->parent_class ?? null,
                            true,
                            true,
                        )->setFromDocblock()->check(
                            $this->source,
                            $storage->location,
                            $storage->suppressed_issues + $this->suppressed_issues,
                            [],
                            false,
                        );
                    }
                }
            }
        }

        $this->taintPromotedProperties($statements_analyzer, $context);
        // the context of an arrow function is that of the function-like it is in
        $context->by_ref_param_out_nodes = [];

        // see ArgumentsAnalyzer::getByRefParamOutNodes() and FunctionCallReturnTypeFetcher::taintCallableReturnType()
        if ($this->body_taint_id !== null && $codebase->taint_flow_graph) {
            foreach ($storage->params as $offset => $param) {
                if ($param->by_ref) {
                    $context->by_ref_param_out_nodes['$' . $param->name]
                        = DataFlowNode::getForMethodArgumentOut($this->body_taint_id, $offset, $storage);
                }
            }
        }

        if ($byref_uses && $this instanceof ClosureAnalyzer) {
            $ref_context = clone $context;
            $tmp_var_id = '$__tmp_byref_closure_if__' . (int) $this->function->getAttribute('startFilePos');

            $ref_context->vars_in_scope[$tmp_var_id] = Type::getBool();

            $bounds_before = $statements_analyzer->type_variable_tracker->snapshotBounds();

            $var = new VirtualVariable(
                substr($tmp_var_id, 1),
            );
            $virtual_while = new VirtualWhile(
                $var,
                $function_stmts,
            );
            $virtual_while->setAttribute(LoopScope::CLOSURE_CALLS_ATTRIBUTE, $byref_uses);

            $statements_analyzer->analyze(
                [$virtual_while],
                $ref_context,
            );

            foreach ($byref_uses as $var_id => $_) {
                // unsetting the variable only drops the closure's own reference to it: what the
                // closure wrote through the reference before is not known anymore
                $context->vars_in_scope[$var_id] = self::combineByRefPathTypes(
                    $ref_context->vars_in_scope[$var_id] ?? null,
                    $this->captured_by_ref_types_at_return[$var_id] ?? [],
                    $codebase,
                );
            }

            // so do its offsets and properties: one that a call does not leave known where it ends is not known
            foreach ($context->vars_in_scope as $var_id => $_) {
                $root_var_id = substr($var_id, 0, strcspn($var_id, '[-'));

                if ($root_var_id === $var_id || !isset($byref_uses[$root_var_id])) {
                    continue;
                }

                $type = isset($ref_context->vars_in_scope[$var_id])
                    ? $this->getTypeWithTypesAtExits(
                        Type::combineUnionTypes(
                            $context->vars_in_scope[$var_id],
                            $ref_context->vars_in_scope[$var_id],
                            $codebase,
                        ),
                        $var_id,
                        $codebase,
                    )
                    : null;

                if ($type !== null) {
                    $context->vars_in_scope[$var_id] = $type;
                } else {
                    $context->remove($var_id, false);
                }
            }

            // the body saw the literals of what it captured by reference widened, as the enclosing scope can change
            // them after the closure is created; the code after the closure is made of what that scope held, which
            // a body that does not write it leaves alone
            if ($this->captured_by_ref_enclosing_types) {
                $this->captured_by_ref_types_at_return = [];

                $ref_context = clone $context;
                $ref_context->vars_in_scope[$tmp_var_id] = Type::getBool();

                foreach ($this->captured_by_ref_enclosing_types as $enclosed_var_id => $enclosing_type) {
                    $ref_context->vars_in_scope[$enclosed_var_id] = isset($byref_uses[$enclosed_var_id])
                        ? $enclosing_type->setProperties(['by_ref' => true])
                        : $enclosing_type;
                }

                $edits_before = IssueBuffer::startDiscardedRecording();
                $statements_analyzer->analyze([$virtual_while], $ref_context);
                IssueBuffer::stopDiscardedRecording($edits_before);
            }

            // the analysis of the body below records the bounds of these passes again, with the types they found
            $statements_analyzer->type_variable_tracker->discardBoundsRecordedBetween($bounds_before);

            foreach ($byref_uses as $var_id => $_) {
                $byref_vars[$var_id] = self::combineByRefPathTypes(
                    $ref_context->vars_in_scope[$var_id] ?? null,
                    $this->captured_by_ref_types_at_return[$var_id] ?? [],
                    $codebase,
                );
            }
        }

        foreach ($storage->unused_docblock_parameters as $param_name => $param_location) {
            if ($storage->has_undertyped_native_parameters) {
                IssueBuffer::maybeAdd(
                    new InvalidDocblockParamName(
                        'Incorrect param name $' . $param_name . ' in docblock for ' . $cased_method_id,
                        $param_location,
                    ),
                    $this->getSuppressedIssues(),
                );
            } elseif ($codebase->find_unused_code) {
                 IssueBuffer::maybeAdd(
                     new UnusedDocblockParam(
                         'Docblock parameter $' . $param_name . ' in docblock for ' . $cased_method_id
                         . ' does not have a counterpart in signature parameter list',
                         $param_location,
                     ),
                     $this->getSuppressedIssues(),
                 );
            }
        }

        if ($codebase->store_node_types
            && $storage->signature_return_type
            && $storage->signature_return_type_location
        ) {
            [$start, $end] = $storage->signature_return_type_location->getSelectionBounds();

            $codebase->analyzer->addOffsetReference(
                $this->getFilePath(),
                $start,
                $end,
                $storage->signature_return_type->getId(false),
            );
        }

        if ($storage instanceof MethodStorage && $storage->location && !$storage->allowsNamedArguments()) {
            foreach ($overridden_method_ids as $overridden_method_id) {
                $overridden_storage = $codebase->methods->getStorage($overridden_method_id);
                // a method without parameters can't be passed named arguments
                if ($overridden_storage->params && $overridden_storage->allowsNamedArguments()) {
                    IssueBuffer::maybeAdd(
                        new MethodSignatureMismatch(
                            'Method ' . (string) $method_id . ' should accept named arguments'
                                . ' as ' . (string) $overridden_method_id . ' does',
                            $storage->location,
                        ),
                        $this->getSuppressedIssues(),
                    );
                }
            }
        }

        // the body is analysed whatever is wrong with the type: it does not change the values the body works on
        ReturnTypeAnalyzer::checkReturnType(
            $this->function,
            $project_analyzer,
            $this,
            $storage,
            $context,
        );

        // the type @psalm-self-out gives is checked like a @return type: its classes must exist, and its
        // template and purity arguments must fit their bounds
        if ($storage instanceof MethodStorage && $storage->self_out_type && $storage->self_out_type_location) {
            /** @psalm-suppress UnusedMethodCall This call actually has the side effect of creating issues */
            TypeExpander::expandUnion(
                $codebase,
                $storage->self_out_type,
                $classlike_storage->name ?? null,
                $classlike_storage->name ?? null,
                $classlike_storage->parent_class ?? null,
                true,
                true,
            )->setFromDocblock()->check(
                $this,
                $storage->self_out_type_location,
                $storage->suppressed_issues,
                [],
                false,
                false,
                false,
                $context,
            );
        }

        // what an assertion narrows a value to is handed out, as a return type is (a negated one hands nothing out)
        if ($storage->location !== null) {
            $asserted_types = [];
            $possibilities_list = [
                ...$storage->assertions,
                ...$storage->if_true_assertions,
                ...$storage->if_false_assertions,
            ];

            foreach ($possibilities_list as $possibilities) {
                foreach ($possibilities->rule as $assertion) {
                    if (!$assertion->isNegation() && ($asserted_type = $assertion->getAtomicType()) !== null) {
                        $asserted_types[] = $asserted_type;
                    }
                }
            }

            if ($asserted_types !== []) {
                /** @psalm-suppress UnusedMethodCall This call actually has the side effect of creating issues */
                $this->checkOutputTypeTemplates(
                    (new Union($asserted_types))->setFromDocblock(),
                    $storage->location,
                    $storage,
                    $context,
                );
            }
        }

        // a signature that fails the check skips the body, but what the body initialises still counts:
        // its regular analysis reports the signature
        if (!$check_stmts && !$context->collect_initializations) {
            $this->body_skipped = true;

            $statements_analyzer->skipAll(
                $function_stmts,
                $context,
                'The code from here to the end of the function is not analyzed, as a type of its signature is not'
                    . ' valid',
                $storage->suppressed_issues + $this->getSuppressedIssues(),
            );
            StatementsAnalyzer::markSuppressionsAsUsed(
                $storage->location->file_path ?? $this->getFilePath(),
                $docblock_suppressed_issues + $this->getSuppressedIssues(),
            );

            // the body is not analysed, so its uses of the params are unknown
            if ($storage instanceof MethodStorage
                && $this instanceof MethodAnalyzer
                && $appearing_class_storage
            ) {
                $this->recordMethodParamUses($storage, $appearing_class_storage, $this->getMethodId(), []);
            }

            return false;
        }

        if ($context->collect_initializations) {
            $statements_analyzer->addSuppressedIssues([
                'DocblockTypeContradiction',
                'InvalidReturnStatement',
                'NoValue',
                'ParadoxicalCondition',
                'RedundantCast',
                'RedundantCastGivenDocblockType',
                'RedundantCondition',
                'RedundantConditionGivenDocblockType',
                'RedundantFunctionCall',
                'RedundantFunctionCallGivenDocblockType',
                'TypeDoesNotContainNull',
                'TypeDoesNotContainType',
                'LoopInvalidation',
                'UndefinedInterfaceMethod',
                'UndefinedMethod',
                'PossiblyUndefinedMethod',
            ]);
        } elseif ($cased_method_id !== null && str_ends_with($cased_method_id, '::__destruct')) {
            $statements_analyzer->addSuppressedIssues([
                'InvalidPropertyAssignmentValue',
                'PossiblyNullPropertyAssignmentValue',
            ]);
        }

        $perf_start = Perf\Collector::$enabled ? Perf\Collector::functionStart() : null;

        $this->track_mutations = true;

        if ($this->function instanceof ArrowFunction && (!$storage->return_type || $storage->return_type->isNever())) {
            // ArrowFunction perform a return implicitly so if the return type is never, we have to suppress the error
            // note: the never can only come from phpdoc. PHP will refuse short closures with never in signature
            $statements_analyzer->addSuppressedIssues(['NoValue']);
        }

        $cli_instance_guard = $this->function instanceof ClassMethod
            && $storage instanceof MethodStorage
            && CliOutput::isInstanceGuard($codebase, $storage, $context)
                ? $this->function
                : null;

        $cli_overrides = $this->function instanceof ClassMethod && $storage instanceof MethodStorage
            ? CliOutput::getOverridesOutsideCli($codebase, $storage, $context)
            : [];

        if ($cli_instance_guard !== null || $cli_overrides !== []) {
            $statements_analyzer->cli_instance_guard = $function_stmts[0] ?? null;
        }

        $statements_analyzer->analyze($function_stmts, $context, $global_context);
        $this->analysis_stopped = $statements_analyzer->analysis_stopped;
        $this->has_unanalyzed_code = $statements_analyzer->hasUnanalyzedCode();

        if ($this->analysis_stopped) {
            if ($context->constructor_exits !== null) {
                $context->constructor_exits->analysis_stopped = true;
            }

            // nor is what it writes known
            foreach ($byref_vars as $var_id => $_) {
                $byref_vars[$var_id] = Type::getMixed();
                $context->vars_in_scope[$var_id] = Type::getMixed();
            }
        }

        if ($statements_analyzer->hasUnanalyzedCode()) {
            // those of its class included
            StatementsAnalyzer::markSuppressionsAsUsed(
                $storage->location->file_path ?? $this->getFilePath(),
                $docblock_suppressed_issues + $this->getSuppressedIssues(),
            );
        }

        if ($cli_instance_guard !== null) {
            CliOutput::checkInstanceGuard($statements_analyzer, $cli_instance_guard);
        }

        if ($cli_overrides !== [] && $this->function instanceof ClassMethod) {
            CliOutput::checkGuardedOverride(
                $statements_analyzer,
                $this->function,
                $this->getCorrectlyCasedMethodId($context->self),
                $cli_overrides,
            );
        }

        // the objects created here that are still held when the function-like ends die with it
        $param_ids = [];

        foreach ($this->function->params as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Variable && is_string($param->var->name)) {
                $param_ids['$' . $param->var->name] = true;
            }
        }

        DestructorAnalyzer::chargeDroppedObjects(
            $statements_analyzer,
            $context,
            $function_stmts,
            $param_ids,
        );

        if ($statements_analyzer->owns_type_variable_tracker) {
            $statements_analyzer->type_variable_tracker->reconcile(
                $storage->location ?? new CodeLocation($this, $this->function),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        if (!$this->function instanceof VirtualNode
            && !$context->collect_initializations
        ) {
            $this->recordMutations($type_provider, $function_stmts, $context);
        }

        if ($perf_start !== null) {
            // the id of a method of an anonymous class names the file, and so does the path of the record
            Perf\Collector::functionEnd(
                $this->getFilePath(),
                $this->getFileName(),
                $this->function->getLine(),
                $appearing_class_storage?->anonymous === true
                    ? '{anonymous-class}::' . ($storage->cased_name ?? '')
                    : $cased_method_id ?? '{closure}',
                $context->collect_initializations,
                $perf_start,
            );
        }

        // a method without a body (abstract, interface) assigns nothing to its by-reference parameters
        $body_stmts = $this->function->getStmts();

        if (!$this->analysis_stopped
            && $body_stmts !== null
            && ($this->property_unsets !== []
                || self::hasByRefParam($this->getFunctionLikeStorage($statements_analyzer)))
            && ScopeAnalyzer::getControlActions($body_stmts, null, []) !== [ScopeAnalyzer::ACTION_END]
        ) {
            $this->examineParamTypes($statements_analyzer, $context, $codebase);
            $this->examineUnsetProperties($statements_analyzer, $context);
        }

        foreach ($params as $function_param) {
            // only complain if there's no type defined by a parent type
            if (!$function_param->type
                && $function_param->location
            ) {
                if ($this instanceof ClosureAnalyzer && $this->getPropertyHookId() !== null) {
                    // the property says what an untyped `$value` is
                    continue;
                }

                if ($this->function instanceof Closure
                    || $this->function instanceof ArrowFunction
                ) {
                    IssueBuffer::maybeAdd(
                        new MissingClosureParamType(
                            'Parameter $' . $function_param->name . ' has no provided type',
                            $function_param->location,
                        ),
                        $storage->suppressed_issues + $this->getSuppressedIssues(),
                    );
                } else {
                    IssueBuffer::maybeAdd(
                        new MissingParamType(
                            'Parameter $' . $function_param->name . ' has no provided type',
                            $function_param->location,
                        ),
                        $storage->suppressed_issues + $this->getSuppressedIssues(),
                    );
                }
            }
        }

        if ($this->function instanceof Closure
            || $this->function instanceof ArrowFunction
        ) {
            $this->setClosureType(
                $this->function,
                $statements_analyzer,
                $type_provider,
                $function_stmts,
                $context,
                $global_context,
                $byref_vars,
            );
        }

        if ($codebase->collect_references
            && !$context->collect_initializations
            && $codebase->find_unused_variables
        ) {
            $this->checkParamReferences(
                $statements_analyzer,
                $storage,
                $appearing_class_storage,
                $context,
            );
        }

        $this->checkThrowsTags($statements_analyzer, $storage, $context);
        $this->checkUncaughtThrows($statements_analyzer, $storage, $context);
        $this->checkUnusedThrows($statements_analyzer, $storage, $context);

        if ($codebase->taint_flow_graph
            && $this->function instanceof ClassMethod
            && $cased_method_id
            && $storage->specialize_call
            && $storage->location
            && isset($context->vars_in_scope['$this'])
            && $context->vars_in_scope['$this']->parent_nodes
        ) {
            // what the method leaves in the object, apart from what it returns: see MethodCallReturnTypeFetcher
            $this_out_node = DataFlowNode::getForAssignment('$this out of ' . $cased_method_id, $storage->location);

            $codebase->taint_flow_graph->addNode($this_out_node);

            foreach ($context->vars_in_scope['$this']->parent_nodes as $parent_node) {
                $codebase->taint_flow_graph->addPath(
                    $parent_node,
                    $this_out_node,
                    '$this',
                );
            }
        }

        // what the end of the function-like leaves in its by-reference parameters (see ReturnAnalyzer
        // for what each return leaves)
        self::taintByRefParamsOut($codebase, $context);

        if ($cased_method_id !== null
            && $this instanceof MethodAnalyzer
            && $context->self !== null
            && $overridden_method_ids
        ) {
            self::taintOverriddenByRefParamsOut(
                $codebase,
                $storage,
                $cased_method_id,
                $context->self,
                $overridden_method_ids,
            );
        }

        // Class methods are analyzed deferred, therefor it's required to
        // add taint sources additionally on analyze not only on call
        if ($codebase->taint_flow_graph
            && $this->function instanceof ClassMethod
            && $cased_method_id) {
            $method_source = DataFlowNode::getForMethodReturn(
                $cased_method_id,
                $storage,
            );

            FunctionCallReturnTypeFetcher::taintUsingStorage(
                $storage,
                $codebase->taint_flow_graph,
                $method_source,
                $codebase->getInputTaints(),
            );
        }

        if ($add_mutations) {
            if ($this->return_vars_in_scope !== null) {
                // the end may not be reached, e.g. after a `throw`
                $context->vars_in_scope = $context->has_returned && $this->mayReturn()
                    ? $this->return_vars_in_scope
                    : TypeAnalyzer::combineKeyedTypes($context->vars_in_scope, $this->return_vars_in_scope);
            }

            $context->vars_possibly_in_scope = [
                ...$context->vars_possibly_in_scope,
                ...$this->return_vars_possibly_in_scope,
            ];

            foreach ($context->vars_in_scope as $var => $_) {
                if (!str_starts_with($var, '$this->') && $var !== '$this') {
                    $context->removePossibleReference($var);
                }
            }

            foreach ($context->vars_possibly_in_scope as $var => $_) {
                if (!str_starts_with($var, '$this->') && $var !== '$this') {
                    unset($context->vars_possibly_in_scope[$var]);
                }
            }

            if ($hash
                && $real_method_id
                && $this instanceof MethodAnalyzer
                && !$context->collect_initializations
            ) {
                $new_hash = hash('xxh3', (string) $real_method_id . '::' . $context->getScopeSummary());

                if ($new_hash === $hash) {
                    self::$no_effects_hashes[$hash] = true;
                }
            }
        }

        if ($codebase->config->eventDispatcher->after_functionlike_checks !== []) {
            $event = new AfterFunctionLikeAnalysisEvent(
                $this->function,
                $storage,
                $this,
                $codebase,
                [],
                $type_provider,
                $context,
            );

            $stopped = $codebase->config->eventDispatcher->dispatchAfterFunctionLikeAnalysis($event) === false;
            FileManipulationBuffer::add($this->getFilePath(), $event->getFileReplacements());

            if ($stopped) {
                return false;
            }
        }

        $t = $storage instanceof MethodStorage
            || ($this instanceof ClosureAnalyzer && $this->getPropertyHookId() !== null)
            ? Attribute::TARGET_METHOD
            : Attribute::TARGET_FUNCTION;
        AttributesAnalyzer::analyze(
            $this,
            $context,
            $storage,
            $this->function->attrGroups,
            $t,
            $storage->suppressed_issues + $this->getSuppressedIssues(),
        );

        return null;
    }

    /**
     * Whether PHP calls the method on an object nothing else has yet
     *
     * @psalm-mutation-free
     */
    private static function fillsNewObject(Codebase $codebase, string $method_name_lc, ?string $class_name): bool
    {
        return in_array($method_name_lc, ['__construct', '__unserialize', '__wakeup', '__clone'], true)
            || ($method_name_lc === 'unserialize'
                && $class_name !== null
                && isset($codebase->classlikes->getStorageFor($class_name)->class_implements['serializable']));
    }

    /**
     * Records what the body does to the state around it, to resolve the purity of the function-like after the analysis
     *
     * @param array<PhpParser\Node\Stmt> $function_stmts
     */
    private function recordMutations(
        NodeDataProvider $type_provider,
        array $function_stmts,
        Context $context,
    ): void {
        $storage = $this->storage;
        $codebase = $this->codebase;
        $project_analyzer = $this->getProjectAnalyzer();

        if ($storage instanceof MethodStorage
            && $storage->has_mutations_annotation
            && !Capabilities::allowsAnyOf(
                $storage->containing_class_capabilities
                    | (self::fillsNewObject($codebase, strtolower((string) $storage->cased_name), $context->self)
                        ? Capabilities::WRITE_THIS_PROPS | Capabilities::WRITE_REFS
                        : Capabilities::NONE),
                $storage->capabilities,
            )
        ) {
            IssueBuffer::maybeAdd(
                new ImpureFunctionCall(
                    $storage->cased_name . ' is marked @'
                        . Capabilities::toFunctionAnnotation($storage->capabilities)
                        . ' but its containing class allows fewer capabilities'
                    .', @'.Capabilities::toClassAnnotation($storage->containing_class_capabilities),
                    $storage->location,
                ),
                $storage->suppressed_issues,
            );
        }

        $may_only_read_globals = Capabilities::allowsAnyOf(Capabilities::READ_GLOBALS, $context->capabilities);

        if (!$this->function instanceof Closure
            && !$this->function instanceof ArrowFunction
            && !(
                $storage->throw_locations
                || $storage->throws
            )
            // its effects may be those of the closures it is given
            && $storage->purity_from_templates === []
            // otherwise what follows adds nothing
            && ($may_only_read_globals
                || ($this->intrinsic_capabilities & Capabilities::MUTATION_FREE) !== Capabilities::MUTATION_FREE)
            && $this->returnsNothing($type_provider, $function_stmts)
        ) {
            // a function that may neither read state nor have an effect (no write, no
            // by-reference write, no IO) and returns nothing is useless: not pure by intent
            $this->signalMutationOnlyInferred(Capabilities::MUTATION_FREE);

            if ($may_only_read_globals) {
                IssueBuffer::maybeAdd(
                    new ImpureFunctionCall(
                        'pure functions cannot have void return type'
                        . ' (at least one non-empty return statement or @throws annotation is required)',
                        new CodeLocation($this, $this->function),
                    ),
                    $this->getSuppressedIssues(),
                );
            }
        }

        if ($this->function->getStmts() === null) {
            if ($project_analyzer->suggestsPurityAnnotations()
                && !$storage->has_mutations_annotation
                && $storage->location
                // the contract of its class already says what every implementation may do
                && !($storage instanceof MethodStorage
                    && $storage->defining_fqcln !== null
                    && $codebase->classlike_storage_provider->get($storage->defining_fqcln)
                        ->has_mutations_annotation)
            ) {
                IssueBuffer::maybeAdd(
                    new MissingAbstractPureAnnotation(
                        $storage->cased_name . ' could be marked with one of @psalm-pure,'
                        . ' @psalm-capabilities or @psalm-impure '
                        . $project_analyzer->getPuritySuggestionReason(),
                        $storage->location,
                    ),
                    $storage->suppressed_issues,
                );
            }
        } elseif ($storage->location
            && ($project_analyzer->suggestsPurityAnnotations() || $codebase->taint_flow_graph !== null)
            && ($node_id = $this->getMutationNodeId()) !== null
        ) {
            // the final level depends on the callees' levels: resolved after analysis, which reports
            // MissingPureAnnotation and queues the fix (see MutationLevelResolver), and which taint
            // analysis reads to specialize the calls of unannotated functions
            $codebase->code_use_graph->addMutationInfo($node_id, [
                // the calls of an unannotated overridden method may run any of its overrides,
                // which could do anything: annotating it would restrict them
                'intrinsic' => ($storage instanceof MethodStorage
                    && $storage->overridden_somewhere
                    && !$storage->has_mutations_annotation
                        ? Capabilities::ALL
                        : $this->intrinsic_capabilities)
                    | $this->getPurityTemplateLowerBounds($codebase, $storage),
                'allowed' => $storage->capabilities,
                'callees' => $this->deferred_callees,
                'default_intrinsic' => $this->param_default_intrinsic_capabilities,
                'default_callees' => $this->param_default_callees,
                'location' => $storage->location,
                'cased_name' => $storage->cased_name ?? '{closure}',
                'suppressed_issues' => $storage->suppressed_issues,
                'class' => $storage instanceof MethodStorage ? $storage->defining_fqcln : null,
                'start' => (int) $this->function->getAttribute('startFilePos'),
                'fresh' => true,
                // inline callbacks are not worth annotating, closures assigned to a variable are;
                // an explicit `@psalm-impure` is a deliberate choice (e.g. a hook overrides may use
                // freely), not a missing annotation, and so is the explicit annotation of an
                // overridden method: it is what its overrides may do, not what its own body does
                'report' => (!($this->function instanceof Closure || $this->function instanceof ArrowFunction)
                        || $this->function->getAttribute('assigned_var_id') !== null)
                    && !($storage->has_mutations_annotation
                        && ($storage->capabilities === Capabilities::ALL
                            || ($storage instanceof MethodStorage && $storage->overridden_somewhere))),
            ] + ($project_analyzer->suggestsPurityAnnotations()
                ? [
                    'wildcards' => array_map(
                        static fn(array $paths): array => array_keys($paths),
                        $this->purity_wildcard_candidates,
                    ),
                ]
                : []));
        }
    }

    /**
     * @param array<PhpParser\Node\Stmt> $function_stmts
     */
    private function returnsNothing(NodeDataProvider $type_provider, array $function_stmts): bool
    {
        if ($this->function->getStmts() === null) {
            return $this->storage->return_type !== null && $this->storage->return_type->isVoid();
        }

        // a generator returns the generator, whatever its own return statements return
        if ($this->storage->has_yield) {
            return false;
        }

        $yield_types = [];
        $inferred_return_types = ReturnTypeCollector::getReturnTypes(
            $this->codebase,
            $type_provider,
            $function_stmts,
            $yield_types,
            false,
            $this->has_unanalyzed_code,
        );

        if ($inferred_return_types === []) {
            return true;
        }

        $inferred_return = Type::combineUnionTypeArray($inferred_return_types, $this->codebase);

        // a call that may not return (`void|never`) leaves it as void as a throw does
        return $inferred_return->isVoid() && !$inferred_return->explicit_never;
    }

    /**
     * Gives the closure the type its body shows: what it returns, does and leaves in the variables it captured by
     * reference
     *
     * @param array<PhpParser\Node\Stmt> $function_stmts
     * @param array<string, Union> $byref_vars
     */
    private function setClosureType(
        Closure|ArrowFunction $function,
        StatementsAnalyzer $statements_analyzer,
        NodeDataProvider $type_provider,
        array $function_stmts,
        Context $context,
        ?Context $global_context,
        array $byref_vars,
    ): void {
        $storage = $this->storage;
        $codebase = $this->codebase;

        $closure_declared_return_type = ClassAnalyzer::localizeClosureReturnType(
            $codebase,
            $storage->return_type,
            $context,
            $this,
        );

        $this->verifyReturnType(
            $function_stmts,
            $statements_analyzer,
            $closure_declared_return_type,
            $context->self ?? $this->source->getFQCLN(),
            $storage->return_type_location,
            $context->has_returned,
            $global_context && ($global_context->inside_call || $global_context->inside_return),
        );

        $closure_yield_types = [];

        $closure_return_types = ReturnTypeCollector::getReturnTypes(
            $codebase,
            $type_provider,
            $function_stmts,
            $closure_yield_types,
            $storage->has_yield,
            $this->has_unanalyzed_code,
        );

        $end_is_reached = in_array(
            ScopeAnalyzer::ACTION_NONE,
            ScopeAnalyzer::getControlActions($function_stmts, $type_provider, [], true, true),
            true,
        );

        if ($storage->has_yield) {
            $closure_return_type = ReturnTypeCollector::getGeneratorType(
                $codebase,
                $closure_return_types,
                $closure_yield_types,
                $end_is_reached,
            );
        } else {
            if (!$storage->return_type) {
                $closure_return_types = ReturnTypeAnalyzer::addImplicitNullReturn(
                    $closure_return_types,
                    $context->has_returned,
                    $end_is_reached,
                );
            }

            $closure_return_types = ReturnTypeAnalyzer::addImplicitVoidReturn(
                $closure_return_types,
                $context->has_returned,
                $end_is_reached,
            );

            $closure_return_type = match (true) {
                $closure_return_types !== [] => Type::combineUnionTypeArray($closure_return_types, $codebase),
                $context->has_returned => Type::getNever(),
                default => Type::getVoid(),
            };
        }

        // the keys and counts of lists the closure returns are bound to its own variables
        (new KeyOfListReleaser(null))->traverse($closure_return_type);

        if ($function_type = $statements_analyzer->node_data->getType($function)) {
            /**
             * @var TClosure
             */
            $closure_atomic = $function_type->getSingleAtomic();

            $new_closure_return_type = $closure_atomic->return_type;
            if (($storage->return_type === $storage->signature_return_type)
                && (!$storage->return_type
                    || $storage->return_type->hasMixed()
                    || UnionTypeComparator::isContainedBy(
                        $codebase,
                        $closure_return_type,
                        $storage->return_type,
                    ))
            ) {
                $new_closure_return_type = $closure_return_type;
            } elseif ($storage->return_type
                && !$storage->return_type_location
                && $closure_return_type->isNullable()
                && !UnionTypeComparator::isContainedBy($codebase, Type::getNull(), $storage->return_type)
            ) {
                // a return type taken from the callable the closure is returned as lets it return null like a
                // declared one, but the callable does not: keep what the closure returns, to be checked there
                $new_closure_return_type = $closure_return_type;
            }

            // the closure's purity: what its body does, plus the purity templates of the
            // enclosing scopes it relies on
            $closure_purity = self::getClosurePurity($this->inferred_capabilities, $this->used_purity_templates);

            // consuming the generator a generator closure returns runs its body; the generator
            // is a new one at every call
            if ($storage->has_yield && $new_closure_return_type !== null) {
                $new_closure_return_type = IterationPurity::bindGenerators(
                    $new_closure_return_type,
                    self::getClosurePurity(
                        $this->inferred_capabilities & ~Capabilities::READ_PROPS,
                        $this->used_purity_templates,
                    ),
                )->setProperties(['reference_free' => true]);
            }

            $function->setAttribute(
                CallPurityResolver::ARGUMENT_PURITY_ATTRIBUTE,
                self::getClosurePurity(
                    $this->inferred_capabilities_beyond_captures,
                    $this->used_purity_templates,
                ),
            );

            // what a call of the closure leaves in the variables it writes through the references: what they hold
            // where it returns
            $byref_use_types = [];
            $byref_use_creation_types = [];

            if ($this instanceof ClosureAnalyzer) {
                // what is known of an offset or property of a capture can change while the capture keeps its type
                if (!array_diff_key($this->captured_by_ref_enclosing_types, $byref_vars)) {
                    foreach ($byref_vars as $var_id => $creation_type) {
                        $byref_use_creation_types[substr($var_id, 1)] = CallableTemplates::atOwnBounds(
                            $codebase,
                            $creation_type,
                            $storage,
                        );
                    }
                }

                foreach ($this->captured_by_ref_writes as $var_id => $_) {
                    if (isset($byref_vars[$var_id])) {
                        $byref_use_types[substr($var_id, 1)] = CallableTemplates::atOwnBounds(
                            $codebase,
                            self::combineByRefPathTypes(
                                $context->has_returned ? null : $context->vars_in_scope[$var_id] ?? null,
                                $this->captured_by_ref_types_at_return[$var_id] ?? [],
                                $codebase,
                            ),
                            $storage,
                        );
                    }
                }
            }

            // what the body returns comes from the variables captured by reference as they are here, which a
            // call may find changed: every other consumer of the type gets the declared type
            $body_return_type = null;

            if ($this instanceof ClosureAnalyzer
                && $byref_vars
                && $storage->return_type
                && !$storage->has_yield
                && $closure_atomic->return_type
                && $new_closure_return_type !== $closure_atomic->return_type
                && $function instanceof PhpParser\Node\Expr\Closure
                && ReadVariablesVisitor::collect($function->stmts)->mayReadAny($byref_vars)
            ) {
                $body_return_type = $new_closure_return_type;
                $new_closure_return_type = CallableTemplates::atOwnBounds(
                    $codebase,
                    $closure_atomic->return_type,
                    $storage,
                );

                // the flow of the returned value stays with the type consumers see
                if ($body_return_type !== null && $body_return_type->parent_nodes !== []) {
                    $new_closure_return_type = $new_closure_return_type->setParentNodes(
                        $body_return_type->parent_nodes,
                    );
                }
            }

            // a closure is a fresh object: its enclosing scope may call it freely
            $statements_analyzer->node_data->setType(
                $function,
                new Union([
                    CallableTemplates::bind($this->codebase, new TClosure(
                        $closure_atomic->params,
                        $new_closure_return_type,
                        $closure_purity,
                        $closure_atomic->byref_uses,
                        $closure_atomic->extra_types,
                        $closure_atomic->from_docblock,
                        $closure_atomic->callable_id,
                        $closure_atomic->byref_use_scopes,
                        $byref_use_types,
                        $byref_use_creation_types,
                        body_return_type: $body_return_type,
                    ), $storage),
                ], ['reference_free' => true]),
            );
        }
    }

    /**
     * Checks the classes of the `@throws` tags
     */
    private function checkThrowsTags(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        Context $context,
    ): void {
        $codebase = $this->codebase;
        $reported_throw_groups = [];

        foreach ($storage->throws as $declared_exception => $_) {
            $expected_exception = self::resolveThrownClass($declared_exception, $context);
            $throw_location = $storage->throw_locations[$declared_exception] ?? null;

            if ($throw_location !== null) {
                if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                    $statements_analyzer,
                    $expected_exception,
                    $throw_location,
                    $context,
                    $statements_analyzer->getSuppressedIssues(),
                    new ClassLikeNameOptions(
                        false,
                        false,
                        true,
                        true,
                        true,
                    ),
                )) {
                    $input_type = new Union([new TNamedObject($expected_exception)]);
                    $container_type = new Union([new TNamedObject('Exception'), new TNamedObject('Throwable')]);

                    // each intersection type (`A&B`) the class is part of has to be a throwable
                    $thrown_types = [$expected_exception => $input_type];

                    foreach ($storage->throw_intersections[$declared_exception] ?? [] as $intersected_exceptions) {
                        $intersected_exceptions = array_map(
                            static fn(string $class): string => self::resolveThrownClass($class, $context),
                            $intersected_exceptions,
                        );
                        $intersected_types = [];

                        foreach ($intersected_exceptions as $intersected_exception) {
                            $intersected_type = new TNamedObject($intersected_exception);
                            $intersected_types[$intersected_type->getKey()] = $intersected_type;
                        }

                        $thrown_types[implode('&', [$expected_exception, ...$intersected_exceptions])] = new Union([
                            new TNamedObject($expected_exception, false, false, $intersected_types),
                        ]);
                    }

                    if (isset($storage->throw_intersections[$declared_exception])
                        && !isset($storage->throws_alone[$declared_exception])
                    ) {
                        unset($thrown_types[$expected_exception]);
                    }

                    foreach ($thrown_types as $thrown_name => $thrown_type) {
                        if (UnionTypeComparator::isContainedBy($codebase, $thrown_type, $container_type)) {
                            continue;
                        }

                        // a parent that does not exist may well be a Throwable
                        if ($codebase->classlikes->mayBeUnknownThrowable($thrown_type->getSingleAtomic())) {
                            continue;
                        }

                        // a group is reported once, not for each of its classes
                        $group_members = explode('&', $thrown_name);
                        sort($group_members);
                        $group_key = implode('&', $group_members);

                        if (isset($reported_throw_groups[$group_key])) {
                            continue;
                        }

                        $reported_throw_groups[$group_key] = true;

                        IssueBuffer::maybeAdd(
                            new InvalidThrow(
                                'Class supplied for @throws ' . $thrown_name
                                    . ' does not implement Throwable',
                                $throw_location,
                                $expected_exception,
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }

                    // `self`, a template or a type alias stays right when the class it stands for is renamed
                    if ($codebase->alter_code
                        && !preg_match(
                            '/(?<![\w\\\\])(?:self|static|parent)(?![\w\\\\])/i',
                            $throw_location->getSelectedText(),
                        )
                        && $this->namesClass($throw_location->getSelectedText(), $expected_exception)
                    ) {
                        $codebase->classlikes->handleDocblockTypeInMigration(
                            $codebase,
                            $this,
                            $input_type,
                            $throw_location,
                            $context->calling_method_id,
                        );
                    }
                }
            }
        }
    }

    /**
     * The class a `@throws` tag names: `self`, `static` and `parent` in a trait depend on the class using it
     *
     * @psalm-capabilities read-props
     */
    private static function resolveThrownClass(string $class_name, Context $context): string
    {
        return match ($class_name) {
            'self', 'static' => $context->self ?? $class_name,
            'parent' => $context->parent ?? $class_name,
            default => $class_name,
        };
    }

    /**
     * Whether a docblock type written in this file has the name of the class, qualified or imported
     *
     * @psalm-capabilities read-props
     */
    private function namesClass(string $docblock_type, string $fq_class_name): bool
    {
        $aliases = $this->getAliases();
        $names = preg_split('/[^\w\\\\]+/', $docblock_type, -1, PREG_SPLIT_NO_EMPTY);

        return $names !== false && array_any(
            $names,
            static fn(string $name): bool
                => strtolower(Type::getFQCLNFromString($name, $aliases)) === strtolower($fq_class_name),
        );
    }

    /**
     * Reports what the body throws without a `@throws` tag for it, and adds the tag with `--alter`
     */
    private function checkUncaughtThrows(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        Context $context,
    ): void {
        $codebase = $this->codebase;
        $project_analyzer = $this->getProjectAnalyzer();
        $fix_missing_throws = $codebase->alter_code
            && isset($project_analyzer->getIssuesToFix()['MissingThrowsDocblock']);
        $missing_throws_docblock_errors = [];
        $class_storage = $context->self !== null
            ? $codebase->classlike_storage_provider->get($context->self)
            : null;
        foreach ($statements_analyzer->getUncaughtThrows($context) as $possibly_thrown_exception => $codelocations) {
            $is_expected = false;
            $declaring_templates = [];

            foreach ($storage->throws as $expected_exception => $_) {
                $expected_class = $codebase->classlikes->getUnAliasedName(
                    self::resolveThrownClass($expected_exception, $context),
                );

                if ($expected_class === $possibly_thrown_exception
                    || (
                        $codebase->classOrInterfaceExists($possibly_thrown_exception, null, $context)
                        && (
                            $codebase->interfaceExtends($possibly_thrown_exception, $expected_class)
                            || $codebase->classExtendsOrImplements($possibly_thrown_exception, $expected_class)
                        )
                    )
                ) {
                    // `@throws E` covers what is thrown as an `E`, not any class of its bound
                    $expected_templates = [
                        ...($storage->throw_templates[$expected_exception] ?? []),
                        ...($storage->inherited_throw_templates[$expected_exception] ?? []),
                    ];

                    if ($expected_templates !== []) {
                        $declaring_templates = [...$declaring_templates, ...$expected_templates];

                        // a template of a parent class bound by `@extends Base<X>` is what `X` is
                        $inherited_templates = $storage->inherited_throw_templates[$expected_exception] ?? [];

                        foreach ($inherited_templates as [$template_name, $defining_entity]) {
                            $bound_type = $class_storage->template_extended_params[$defining_entity][$template_name]
                                ?? null;

                            foreach ($bound_type?->getAtomicTypes() ?? [] as $bound_atomic) {
                                if ($bound_atomic instanceof TTemplateParam) {
                                    $declaring_templates[] = [$bound_atomic->param_name, $bound_atomic->defining_class];
                                } elseif ($bound_atomic instanceof TNamedObject
                                    && TypeExpander::isOrExtends(
                                        $codebase,
                                        $possibly_thrown_exception,
                                        $bound_atomic->value,
                                    )
                                ) {
                                    $is_expected = true;
                                    break 3;
                                }
                            }
                        }

                        continue;
                    }

                    $is_expected = true;
                    break;
                }
            }

            if (!$is_expected && $declaring_templates !== []) {
                $codelocations = array_filter(
                    $codelocations,
                    static fn(CodeLocation $codelocation): bool
                        => !$statements_analyzer->isThrownAsTemplate(
                            $codelocation->getHash(),
                            $possibly_thrown_exception,
                            $declaring_templates,
                        ),
                );
                $is_expected = $codelocations === [];
            }

            if (!$is_expected) {
                $add_to_docblock = false;
                foreach ($codelocations as $codelocation) {
                    // issues are suppressed in ThrowAnalyzer, CallAnalyzer, etc.
                    $issue = new MissingThrowsDocblock(
                        $possibly_thrown_exception . ' is thrown but not caught - please either catch'
                        . ' or add a @throws annotation',
                        $codelocation,
                        $possibly_thrown_exception,
                    );

                    IssueBuffer::maybeAdd(
                        $issue,
                        $this->getSuppressedIssues(),
                        true,
                    );

                    if ($fix_missing_throws
                        && !$add_to_docblock
                        && !IssueBuffer::isSuppressed($issue, $this->getSuppressedIssues())
                    ) {
                        $add_to_docblock = true;
                    }
                }

                if ($add_to_docblock) {
                    $missing_docblock_exception = new TNamedObject($possibly_thrown_exception);
                    $missing_throws_docblock_errors[] = $missing_docblock_exception->toNamespacedString(
                        $this->source->getNamespace(),
                        $this->source->getAliasedClassesFlipped(),
                        $this->source->getFQCLN(),
                        true,
                    );
                }
            }
        }

        if ($missing_throws_docblock_errors !== []
            && !$this->function instanceof VirtualNode
        ) {
            $manipulator = FunctionDocblockManipulator::getForFunction(
                $project_analyzer,
                $this->source->getFilePath(),
                $this->function,
            );
            $manipulator->addThrowsDocblock($missing_throws_docblock_errors);
        }
    }

    /**
     * Notes whether the exceptions of a call, which were merged, are those its callee declares
     */
    public static function recordCallWithKnownThrows(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $callee_storage,
        CodeLocation $code_location,
    ): void {
        $source = $statements_analyzer->getSource();

        if (!$source instanceof self || !$statements_analyzer->codebase->config->check_for_throws_docblock) {
            return;
        }

        $key = $code_location->raw_file_start . ':' . $code_location->raw_file_end;

        // another callee of the same call may have unknown exceptions
        $source->calls_with_known_throws[$key] = ($source->calls_with_known_throws[$key] ?? true)
            && self::declaresAllThrows($statements_analyzer->codebase, $callee_storage);
    }

    /**
     * Notes that the body may throw exceptions it doesn't collect
     */
    public static function markUnknownThrows(StatementsAnalyzer $statements_analyzer): void
    {
        $source = $statements_analyzer->getSource();

        if ($source instanceof self) {
            $source->throws_unknown_exceptions = true;
        }
    }

    /**
     * Whether a callee declares all it may throw: it declares `@throws`, or a missing one is reported where it is
     */
    public static function declaresAllThrows(Codebase $codebase, FunctionLikeStorage $callee_storage): bool
    {
        if ($callee_storage->throws !== []) {
            return true;
        }

        // the constructor of a builtin exception or error throws nothing
        if ($callee_storage instanceof MethodStorage
            && $callee_storage->cased_name !== null
            && strtolower($callee_storage->cased_name) === '__construct'
            && $callee_storage->defining_fqcln !== null
            && $codebase->classlike_storage_provider->get($callee_storage->defining_fqcln)->user_defined === false
            && $codebase->classImplements($callee_storage->defining_fqcln, 'Throwable')
        ) {
            return true;
        }

        if ($callee_storage->location === null
            || !$codebase->config->reportIssueInFile('MissingThrowsDocblock', $callee_storage->location->file_path)
            || in_array('MissingThrowsDocblock', $callee_storage->suppressed_issues, true)
        ) {
            return false;
        }

        if (!$callee_storage instanceof MethodStorage || $callee_storage->defining_fqcln === null) {
            return true;
        }

        $class_storage = $codebase->classlike_storage_provider->get($callee_storage->defining_fqcln);

        return !in_array('MissingThrowsDocblock', $class_storage->suppressed_issues, true);
    }

    /**
     * Reports a `@throws` class the body can't throw, unless the method can be overridden or the body calls something
     * whose exceptions are unknown
     */
    private function checkUnusedThrows(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        Context $context,
    ): void {
        $codebase = $this->codebase;

        if ($storage->throws === []
            || !$context->collect_exceptions
            || $this->analysis_stopped
            || $this->throws_unknown_exceptions
            || !$codebase->config->check_for_throws_docblock
            || $this->mayBeOverridden($storage)
            || $this->callsWithUnknownThrows($statements_analyzer)
        ) {
            return;
        }

        $thrown_classes = array_keys($context->possibly_thrown_exceptions);
        // a callee need not declare what the config ignores
        $ignored_descendants = $statements_analyzer->resolveExceptionNames(
            $codebase->config->ignored_exceptions_and_descendants,
        );
        $ignored_classes = $statements_analyzer->resolveExceptionNames($codebase->config->ignored_exceptions)
            + $ignored_descendants;

        foreach ($storage->throws as $documented_exception => $_) {
            $location = $storage->throw_locations[$documented_exception] ?? null;

            if ($location === null
                || isset($storage->throw_templates[$documented_exception])
                || isset($storage->inherited_throw_templates[$documented_exception])
                || isset($storage->throw_intersections[$documented_exception])
            ) {
                continue;
            }

            $documented_class = $codebase->classlikes->getUnAliasedName(
                self::resolveThrownClass($documented_exception, $context),
            );

            // what isn't known to be a Throwable is reported as an InvalidThrow, or has an ancestor that is unknown
            if (!$codebase->classOrInterfaceExists($documented_class)
                || !self::isKnownThrowable($codebase, $documented_class)
            ) {
                continue;
            }

            foreach ($ignored_classes as $ignored_class => $_) {
                if ($codebase->classOrInterfaceExists($ignored_class)
                    && (TypeExpander::isOrExtends($codebase, $ignored_class, $documented_class)
                        || (isset($ignored_descendants[$ignored_class])
                            && TypeExpander::isOrExtends($codebase, $documented_class, $ignored_class)))
                ) {
                    continue 2;
                }
            }

            foreach ($thrown_classes as $thrown_class) {
                // a value thrown as a parent class may be the documented one
                if (strtolower($thrown_class) === strtolower($documented_class)
                    || !$codebase->classOrInterfaceExists($thrown_class)
                    || TypeExpander::isOrExtends($codebase, $thrown_class, $documented_class)
                    || TypeExpander::isOrExtends($codebase, $documented_class, $thrown_class)
                ) {
                    continue 2;
                }
            }

            IssueBuffer::maybeAdd(
                new UnusedThrowsDocblock(
                    $documented_class . ' is declared as thrown, but nothing in the body throws it',
                    $location,
                    $documented_class,
                ),
                $this->getSuppressedIssues(),
            );
        }
    }

    /**
     * @psalm-pure
     */
    private static function isKnownThrowable(Codebase $codebase, string $class): bool
    {
        try {
            return TypeExpander::isOrExtends($codebase, $class, 'Throwable');
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Whether a method overriding this one may throw what it declares, which makes the declaration a contract
     *
     * @psalm-mutation-free
     */
    private function mayBeOverridden(FunctionLikeStorage $storage): bool
    {
        if (!$storage instanceof MethodStorage) {
            return false;
        }

        if ($storage->abstract
            || ($storage->visibility !== ClassLikeAnalyzer::VISIBILITY_PRIVATE
                && !$storage->final
                && !$storage->final_from_docblock)
        ) {
            $class_storage = $storage->defining_fqcln !== null
                ? $this->codebase->classlike_storage_provider->get($storage->defining_fqcln)
                : null;

            return $storage->abstract
                || $class_storage === null
                || $class_storage->is_trait
                || $class_storage->is_interface
                || !($class_storage->final || $class_storage->final_from_docblock || $class_storage->is_enum);
        }

        return false;
    }

    /**
     * Whether the body calls something whose exceptions are not those its callee declares, or includes a file
     */
    private function callsWithUnknownThrows(StatementsAnalyzer $statements_analyzer): bool
    {
        $visitor = new UnknownThrowsCallFinder(
            $this->calls_with_known_throws,
            $this->codebase,
            $this->getAliases(),
            $statements_analyzer->node_data,
        );
        (new NodeTraverser($visitor))->traverse($this->function->getStmts() ?? []);

        return $visitor->found;
    }

    private function checkParamReferences(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $class_storage,
        Context $context,
    ): void {
        // after `eval`, `extract` or an include the uses of the params are unknown, as they are when the analysis
        // stopped (at a missing class) before it saw them all
        $unused_params = $context->check_variables && !$this->analysis_stopped
            ? $this->detectUnusedParameters($statements_analyzer, $storage, $context)
            : [];

        if (!$storage instanceof MethodStorage
            || !$storage->cased_name
            || $storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
        ) {
            // only the last parameters can be left out: one before a used parameter is required
            for ($position = count($storage->params) - 1; isset($unused_params[$position]); --$position) {
                $message = 'Param ' . $storage->params[$position]->name . ' is never referenced in this method';

                if (!$this instanceof ClosureAnalyzer) {
                    IssueBuffer::maybeAdd(
                        new UnusedParam($message, $unused_params[$position]),
                        $this->getSuppressedIssues(),
                    );
                } elseif ($this->getPropertyHookId() === null) {
                    // a hook cannot leave its parameter out
                    IssueBuffer::maybeAdd(
                        new UnusedClosureParam($message, $unused_params[$position]),
                        $this->getSuppressedIssues(),
                    );
                }
            }
        } elseif ($this instanceof MethodAnalyzer && $class_storage) {
            $this->recordMethodParamUses($storage, $class_storage, $this->getMethodId(), $unused_params);
        }
    }

    /**
     * @param array<int, mixed> $unused_params
     */
    private function recordMethodParamUses(
        MethodStorage $storage,
        ClassLikeStorage $class_storage,
        MethodIdentifier $method_id,
        array $unused_params,
    ): void {
        $codebase = $this->codebase;

        if ($storage->cased_name === null || $storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE) {
            return;
        }

        $method_id_lc = strtolower((string) $method_id);
        $used_method_ids = [$method_id_lc];

        // a trait method the class has under an alias overrides the methods of that name
        $method_name_lc = strtolower($this->name_in_class ?? $storage->cased_name);

        foreach ($class_storage->overridden_method_ids[$method_name_lc] ?? [] as $parent_method_id) {
            $used_method_ids[] = strtolower((string) $parent_method_id);
        }

        foreach ($storage->params as $i => $_) {
            if (isset($unused_params[$i])) {
                continue;
            }

            foreach ($used_method_ids as $used_method_id) {
                $codebase->file_reference_provider->addMethodParamUse(
                    $used_method_id,
                    $i,
                    $method_id_lc,
                    $this->getFilePath(),
                );
            }
        }
    }

    /**
     * The values the by-reference parameters of a function-like hold where it returns, with $context,
     * flow into what the variables passed to them hold after the call (see
     * ArgumentsAnalyzer::handlePossiblyMatchingByRefParam()).
     */
    public static function taintByRefParamsOut(Codebase $codebase, Context $context): void
    {
        foreach ($context->by_ref_param_out_nodes as $var_id => $_) {
            self::taintByRefParamOut($codebase, $context, $var_id);
        }
    }

    /**
     * The by-reference parameter $var_id stops referencing the variable passed to it (unset(), =&, global,
     * static, ...): that variable keeps what the parameter holds now. Also the case for a variable bound to
     * a global. What it was bound to no longer limits what it may hold.
     */
    public static function unbindByRefParam(Codebase $codebase, Context $context, string $var_id): void
    {
        unset(
            $context->bound_globals[$var_id],
            $context->byref_constraints[$var_id],
        );
        $context->releaseReferencesOf($var_id);

        if (isset($context->by_ref_param_out_nodes[$var_id])) {
            self::taintByRefParamOut($codebase, $context, $var_id);

            unset($context->by_ref_param_out_nodes[$var_id]);
        }
    }

    private static function taintByRefParamOut(Codebase $codebase, Context $context, string $var_id): void
    {
        if (!$codebase->taint_flow_graph
            || !isset($context->by_ref_param_out_nodes[$var_id])
            || !isset($context->vars_in_scope[$var_id])
        ) {
            return;
        }

        $out_node = $context->by_ref_param_out_nodes[$var_id];

        $codebase->taint_flow_graph->addNode($out_node);

        foreach ($context->vars_in_scope[$var_id]->parent_nodes as $parent_node) {
            $codebase->taint_flow_graph->addPath($parent_node, $out_node, 'param-out');
        }
    }

    /**
     * The id of the method whose body a call of $method_id runs, as the nodes of that body are keyed: the
     * body of a method of a trait is analyzed as one of each class using it, by its name in the trait.
     *
     * @psalm-capabilities read-props
     */
    public static function getBodyMethodId(Codebase $codebase, MethodIdentifier $method_id): MethodIdentifier
    {
        return self::getBodyMethodIdOfDeclaring(
            $codebase,
            $method_id,
            $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id,
        );
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getBodyMethodIdOfDeclaring(
        Codebase $codebase,
        MethodIdentifier $method_id,
        MethodIdentifier $declaring_method_id,
    ): MethodIdentifier {
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

        // the method appears in the class declaring it, as any method but one of a trait, or is not known
        if ($appearing_method_id === null
            || $appearing_method_id->fq_class_name === $declaring_method_id->fq_class_name
        ) {
            return $declaring_method_id;
        }

        $body_method_id = new MethodIdentifier(
            $appearing_method_id->fq_class_name,
            $declaring_method_id->method_name,
        );

        if ((string) $codebase->methods->getDeclaringMethodId($body_method_id) === (string) $declaring_method_id) {
            return $body_method_id;
        }

        // a class using a trait method under an alias only, as it has another method of the same name, analyses the
        // body of the trait method as its first alias (see ClassAnalyzer::analyzeClassMethod())
        $alias = self::getAliasOfTraitMethod(
            $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name),
            $declaring_method_id,
        );

        return $alias !== null
            ? new MethodIdentifier($appearing_method_id->fq_class_name, strtolower($alias))
            : $declaring_method_id;
    }

    /**
     * The first name, cased as the `use` gives it, of a method of the class that is the trait method
     * $trait_method_id under an alias, when the class has another method of the trait method's name
     *
     * @psalm-mutation-free
     */
    public static function getAliasOfTraitMethod(
        ClassLikeStorage $class_storage,
        MethodIdentifier $trait_method_id,
    ): ?string {
        foreach ($class_storage->declaring_method_ids as $method_name_lc => $declaring_method_id) {
            if ($method_name_lc === $trait_method_id->method_name
                || strtolower((string) $declaring_method_id) !== strtolower((string) $trait_method_id)
                || !self::hasMethodOfItsOwn($class_storage, $method_name_lc)
            ) {
                continue;
            }

            foreach ($class_storage->trait_alias_map_cased as $alias => $_) {
                if (strtolower($alias) === $method_name_lc) {
                    return $alias;
                }
            }

            return $method_name_lc;
        }

        return null;
    }

    /**
     * The cased id of the method whose body a call of $method_id runs (see getBodyMethodId()), which keys the
     * nodes of its parameters, its by-reference parameters (see DataFlowNode::getForMethodArgumentOut()), its
     * return and the `$this` it takes and leaves.
     *
     * @psalm-capabilities read-props
     */
    public static function getCasedBodyMethodId(Codebase $codebase, MethodIdentifier $method_id): string
    {
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;
        $body_method_id = self::getBodyMethodIdOfDeclaring($codebase, $method_id, $declaring_method_id);

        $name = $body_method_id->method_name === $declaring_method_id->method_name
            ? $codebase->methods->getStorage($declaring_method_id)->cased_name
            : self::getAliasOfTraitMethod(
                $codebase->classlike_storage_provider->get($body_method_id->fq_class_name),
                $declaring_method_id,
            );

        return $body_method_id->fq_class_name . '::' . ($name ?? $body_method_id->method_name);
    }

    /**
     * A call of a method a method overrides may run it: what it leaves in its by-reference parameters is
     * left to that call too.
     *
     * When the calls of the method are specialized, its by-reference parameter out nodes are the exits of
     * its body, which only lead to its call sites through their specializations (see
     * TaintFlowGraph::connectSinksAndSources()): an edge of their own would cut its calls off from them.
     * The calls of the overridden method are then linked to as a call of its own, specialized at the
     * location of the method, which the flows a specialized call of it brings into its body don't exit
     * through.
     *
     * @param array<string, MethodIdentifier> $overridden_method_ids
     */
    private static function taintOverriddenByRefParamsOut(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        string $cased_method_id,
        string $fq_class_name,
        array $overridden_method_ids,
    ): void {
        if (!$codebase->taint_flow_graph || !self::hasByRefParam($storage)) {
            return;
        }

        $overridden_method_ids = array_map(strval(...), $overridden_method_ids);
        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

        // the name of the method in the class, which is an alias for a trait method the class also declares
        $method_name_lc = strtolower(substr($cased_method_id, (int) strrpos($cased_method_id, '::') + 2));

        // the classes a method overridden is called through (see getCasedBodyMethodId())
        foreach ($class_storage->parent_classes + $class_storage->class_implements as $ancestor) {
            $ancestor_method_id = new MethodIdentifier($ancestor, $method_name_lc);
            $declaring_method_id = $codebase->methods->getDeclaringMethodId($ancestor_method_id);

            if ($declaring_method_id === null
                || !in_array((string) $declaring_method_id, $overridden_method_ids, true)
            ) {
                continue;
            }

            self::linkByRefParamsOut(
                $codebase,
                $codebase->taint_flow_graph,
                $storage,
                $cased_method_id,
                $codebase->methods->getStorage($declaring_method_id),
                self::getCasedBodyMethodId($codebase, $ancestor_method_id),
            );
        }
    }

    /**
     * As taintOverriddenByRefParamsOut(), for what the analysis of the body of a method doesn't know it implements or
     * overrides: the methods of the interfaces of a class inheriting it, and those of the alias a class using its trait
     * gives it.
     */
    public static function taintByRefParamsOutOfInheritedMethods(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
    ): void {
        if (!$codebase->taint_flow_graph) {
            return;
        }

        $overridden_methods = [];

        foreach ($class_storage->class_implements as $interface) {
            $interface_storage = $codebase->classlikes->getStorageFor($interface);
            $overridden_methods[$interface] = array_keys($interface_storage->methods ?? []);
        }

        if ($class_storage->trait_alias_map !== []) {
            foreach ($class_storage->parent_classes as $parent_class) {
                $overridden_methods[$parent_class] = array_keys($class_storage->trait_alias_map);
            }
        }

        foreach ($overridden_methods as $ancestor => $method_names) {
            foreach ($method_names as $method_name) {
                $ancestor_method_id = new MethodIdentifier($ancestor, $method_name);
                $overridden_method_id = $codebase->methods->getDeclaringMethodId($ancestor_method_id);

                if ($overridden_method_id === null
                    // the analysis of a method the class declares links it
                    || isset($class_storage->methods[$method_name])
                    || !isset($class_storage->overridden_method_ids[$method_name][$overridden_method_id->fq_class_name])
                ) {
                    continue;
                }

                $overridden_storage = $codebase->methods->getStorage($overridden_method_id);
                $method_id = new MethodIdentifier($class_storage->name, $method_name);
                $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id);

                if ($declaring_method_id === null
                    || !self::hasByRefParam($overridden_storage)
                ) {
                    continue;
                }

                self::linkByRefParamsOut(
                    $codebase,
                    $codebase->taint_flow_graph,
                    $codebase->methods->getStorage($declaring_method_id),
                    self::getCasedBodyMethodId($codebase, $method_id),
                    $overridden_storage,
                    self::getCasedBodyMethodId($codebase, $ancestor_method_id),
                );
            }
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function hasByRefParam(FunctionLikeStorage $storage): bool
    {
        return array_any($storage->params, static fn(FunctionLikeParameter $param): bool => $param->by_ref);
    }

    private static function linkByRefParamsOut(
        Codebase $codebase,
        TaintFlowGraph $graph,
        FunctionLikeStorage $storage,
        string $cased_method_id,
        FunctionLikeStorage $overridden_storage,
        string $overridden_cased_method_id,
    ): void {
        // specialized like the by-reference parameter out nodes of its calls (see
        // ArgumentsAnalyzer::getByRefParamOutNodes())
        $specialization_location = $storage->specialize_call
            || TaintFlowGraph::getSpeculativelySpecializedCallee($codebase, $storage) !== null
                ? $storage->location
                : null;

        foreach ($storage->params as $offset => $param) {
            if (!$param->by_ref
                || !isset($overridden_storage->params[$offset])
                || !$overridden_storage->params[$offset]->by_ref
            ) {
                continue;
            }

            $out_node = DataFlowNode::getForMethodArgumentOut(
                $cased_method_id,
                $offset,
                $storage,
                $specialization_location,
            );
            $overridden_out_node = DataFlowNode::getForMethodArgumentOut(
                $overridden_cased_method_id,
                $offset,
                $overridden_storage,
            );

            $graph->addNode($out_node);
            $graph->addNode($overridden_out_node);
            $graph->addPath($out_node, $overridden_out_node, 'param-out');
        }
    }

    /**
     * @param array<string> $suppressed_issues
     */
    private function checkParamDefault(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        FunctionLikeParameter $function_param,
        PhpParser\Node\Expr $default,
        Union $param_type,
        ?string $cased_method_id,
        int $offset,
        array $suppressed_issues,
    ): void {
        $this->analyzeParamDefault($statements_analyzer, $default, $context, $function_param);

        $default_type = $statements_analyzer->node_data->getType($default);
        $type_location = $function_param->type_location;

        if (!$default_type || !$type_location) {
            return;
        }

        // the type inferred for a closure's parameter from the callable expected of it is what the call passes,
        // which may be narrower than what the closure declares: its default value is checked against the latter
        $default_param_type = $function_param->type_inferred && $function_param->signature_type
            ? $function_param->signature_type
            : $param_type;

        if (!$default_type->hasMixed()
            && !self::acceptsDefault(
                $statements_analyzer->codebase,
                $default_type,
                $default_param_type,
                !$default instanceof New_,
            )
        ) {
            IssueBuffer::maybeAdd(
                new InvalidParamDefault(
                    'Default value type ' . $default_type->getId() . ' for argument ' . ($offset + 1)
                        . ' of method ' . $cased_method_id
                        . ' does not match the given type ' . $default_param_type->getId(),
                    $type_location,
                ),
                $suppressed_issues,
            );
        }

        $signature_type = $function_param->signature_type;
        $message = null;

        if ($signature_type && $signature_type->getCallableTypes()) {
            // a default is a constant expression: only a native callable type forbids everything but null, a
            // docblock one does not stop PHP from accepting a string or an array as the default
            if (!$default_type->isNull() && $signature_type->isSingleAndMaybeNullable()) {
                $message = 'Default value type for ' . $param_type->getId() . ' argument ' . ($offset + 1)
                    . ' of method ' . $cased_method_id
                    . ' can only be null, ' . $default_type->getId() . ' specified';
            }
        } elseif ($param_type->isSingleAndMaybeNullable()
            && $param_type->getCallableTypes()
            && $default_type->isSingleStringLiteral()
            && $default_type->getSingleStringLiteral()->value !== ''
            && !self::namesExistingCallable($statements_analyzer, $default_type->getSingleStringLiteral()->value)
        ) {
            // the string of a docblock callable has to name a function or a static method that exists, as it does
            // for an argument
            $message = 'Default value ' . $default_type->getId() . ' for argument ' . ($offset + 1)
                . ' of method ' . $cased_method_id . ' does not name a function or a static method that exists';
        }

        if ($message !== null) {
            IssueBuffer::maybeAdd(
                new InvalidParamDefault($message, $type_location),
                $suppressed_issues,
            );
        }
    }

    private static function namesExistingCallable(StatementsAnalyzer $statements_analyzer, string $callable): bool
    {
        $codebase = $statements_analyzer->codebase;
        $callable = ltrim($callable, '\\');

        $parts = explode('::', $callable, 2);

        if (count($parts) === 2) {
            [$class_name, $method_name] = $parts;

            return $class_name !== ''
                && $method_name !== ''
                && $codebase->classOrInterfaceOrEnumExists($class_name)
                && $codebase->methodExists(new MethodIdentifier($class_name, strtolower($method_name)));
        }

        return $callable !== '' && $codebase->functions->functionExists($statements_analyzer, strtolower($callable));
    }

    /**
     * Whether a parameter of this type may have a default value of that one, which the bound of a template accepts
     */
    public static function acceptsDefault(
        Codebase $codebase,
        Union $default_type,
        Union $param_type,
        bool $allow_interface_equality = true,
    ): bool {
        return ($default_type->isNull() && self::hasTemplateWithoutBound($param_type))
            || UnionTypeComparator::isContainedBy(
                $codebase,
                $default_type,
                $param_type,
                false,
                false,
                null,
                $allow_interface_equality,
            );
    }

    /**
     * A template without a bound may be given null as a parameter's default value (#2431), although null is not
     * contained by it elsewhere: the caller may pick a type without null
     *
     * @psalm-pure
     */
    private static function hasTemplateWithoutBound(Union $param_type): bool
    {
        foreach ($param_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam && $atomic_type->as->isMixed()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Analyses a parameter default value. Like in Hack, a default value is evaluated with no
     * capabilities, or with the globals when the function-like may write them, whatever the
     * function-like may otherwise do. Function-likes without a purity annotation are not
     * restricted, so `new` in the defaults of unannotated code stays free.
     */
    private function analyzeParamDefault(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $default,
        Context $context,
        FunctionLikeParameter $param,
    ): void {
        SyntaxVersionAnalyzer::analyzeInitializer(
            $statements_analyzer,
            [$default],
            $statements_analyzer->getSuppressedIssues(),
        );

        $capabilities = $context->capabilities;
        $track_mutations = $this->track_mutations;

        $context->capabilities = self::getParamDefaultCapabilities($capabilities);
        $context->inside_param_default = true;
        // what the default values do is recorded separately: an annotation of the function-like
        // must allow them to do it (see MutationLevelResolver)
        $this->track_mutations = true;
        $this->tracking_param_defaults = true;

        ExpressionAnalyzer::analyze($statements_analyzer, $default, $context);

        $this->tracking_param_defaults = false;
        $this->track_mutations = $track_mutations;
        $context->inside_param_default = false;
        $context->capabilities = $capabilities;

        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph !== null && $param->location !== null) {
            $param_node = DataFlowNode::getForAssignment('$' . $param->name, $param->location);

            foreach ($statements_analyzer->node_data->getType($default)->parent_nodes ?? [] as $parent_node) {
                $graph->addPath($parent_node, $param_node, '=');
            }
        }
    }

    /**
     * The capabilities the parameter default values of a function-like with $capabilities may use.
     *
     * @param CapabilitySet $capabilities
     * @return CapabilitySet
     * @psalm-pure
     */
    public static function getParamDefaultCapabilities(int $capabilities): int
    {
        if ($capabilities === Capabilities::ALL) {
            return Capabilities::ALL;
        }

        return ($capabilities & Capabilities::WRITE_GLOBALS) !== 0
            ? $capabilities & (Capabilities::READ_GLOBALS | Capabilities::WRITE_GLOBALS)
            : Capabilities::NONE;
    }

    /**
     * Checks the classes of the `@global` types, like those of the `@param` types
     *
     * @psalm-capabilities read-props
     */
    private function checkGlobalTypes(FunctionLikeStorage $storage, Context $context): bool
    {
        $is_valid = true;

        foreach ($storage->global_types as $var_name => $global_type) {
            if (isset($storage->global_type_locations[$var_name])
                && $global_type->check(
                    $this,
                    $storage->global_type_locations[$var_name],
                    $storage->suppressed_issues,
                    [],
                    false,
                    false,
                    false,
                    $context,
                ) === false
            ) {
                $is_valid = false;
            }
        }

        return $is_valid;
    }

    /**
     * Checks the int masks of the template bounds and the `@param-out` types the function-like declares itself
     */
    private function checkIntMasksOutsideSignature(FunctionLikeStorage $storage): void
    {
        if ($storage->location === null) {
            return;
        }

        $suppressed_issues = $storage->suppressed_issues + $this->getSuppressedIssues();
        $declared = $storage instanceof MethodStorage ? $storage->own_signature ?? $storage : $storage;

        $used_templates = $declared->return_type?->getTemplateTypes() ?? [];

        foreach ($declared->params as $param) {
            $used_templates = [...$used_templates, ...($param->type?->getTemplateTypes() ?? [])];

            if ($param->out_type !== null) {
                $used_templates = [...$used_templates, ...$param->out_type->getTemplateTypes()];
                $location = $param->type_location ?? $param->location ?? $storage->location;
                TypeChecker::checkIntMasks($param->out_type, $this, $location, $suppressed_issues);
            }
        }

        // the bound of a template the signature uses is checked there
        $used_templates = array_column($used_templates, 'param_name', 'param_name');

        foreach (array_diff_key($declared->template_types ?? [], $used_templates) as $bounds) {
            TypeChecker::checkIntMasks(reset($bounds), $this, $storage->location, $suppressed_issues);
        }
    }

    /**
     * A promoted constructor parameter is assigned to its property: what the constructor is given flows into it,
     * as with `$this->name = $name`.
     */
    private function taintPromotedProperties(StatementsAnalyzer $statements_analyzer, Context $context): void
    {
        if (!$statements_analyzer->codebase->taint_flow_graph
            || !$this->function instanceof ClassMethod
            || $this->function->name->toLowerString() !== '__construct'
            || !isset($context->vars_in_scope['$this'])
        ) {
            return;
        }

        foreach ($this->function->params as $param) {
            $var = $param->var;
            if (!$param->isPromoted() || !$var instanceof PhpParser\Node\Expr\Variable || !is_string($var->name)) {
                continue;
            }

            $name = $var->name;
            if (!isset($context->vars_in_scope['$' . $name])) {
                continue;
            }

            $attributes = $param->getAttributes();
            InstancePropertyAssignmentAnalyzer::analyze(
                $statements_analyzer,
                new VirtualPropertyFetch(
                    new VirtualVariable('this', $attributes),
                    new VirtualIdentifier($name, $attributes),
                    ['promoted_parameter' => true] + $attributes,
                ),
                $name,
                new VirtualVariable($name, $var->getAttributes()),
                // the property has the docblock type too
                $this->rejected_params[$name]['docblock_type'] ?? $context->vars_in_scope['$' . $name],
                $context,
            );
        }
    }

    /**
     * An `@psalm-overload` is a way to call the function, so what it declares has to be what the function accepts
     * and returns: each parameter is the real one at its position (arguments reach that one at run time, by position
     * and by name), its type fits that one and every other a variadic covers, and its return type fits the declared one
     */
    private function checkOverloadsAgainstSignature(FunctionLikeStorage $storage): void
    {
        if ($storage->overloads === []) {
            return;
        }

        $codebase = $this->codebase;
        $location = new CodeLocation($this, $this->function, null, true);
        $function_name = $storage->cased_name ?? $this->getId();

        $last_real_param = $storage->params === [] ? null : $storage->params[count($storage->params) - 1];
        $real_variadic = $last_real_param !== null && $last_real_param->is_variadic ? $last_real_param : null;

        foreach ($storage->overloads as $overload) {
            foreach ($overload->params as $position => $param) {
                $real_param = $storage->params[$position] ?? $real_variadic;

                if ($real_param === null) {
                    IssueBuffer::maybeAdd(
                        new InvalidDocblock(
                            'Parameter $' . $param->name . ' of an @psalm-overload of ' . $function_name
                                . ' is not a parameter of its signature',
                            $location,
                        ),
                        $this->getSuppressedIssues(),
                    );

                    continue;
                }

                if (!$param->is_variadic && !$real_param->is_variadic && $param->name !== $real_param->name) {
                    IssueBuffer::maybeAdd(
                        new InvalidDocblock(
                            'Parameter $' . $param->name . ' of an @psalm-overload of ' . $function_name
                                . ' is at the position of $' . $real_param->name . ' in its signature',
                            $location,
                        ),
                        $this->getSuppressedIssues(),
                    );

                    continue;
                }

                $covered_params = $param->is_variadic
                    ? (array_slice($storage->params, $position) ?: [$real_param])
                    : [$real_param];

                if ($param->is_optional || $param->is_variadic) {
                    foreach ($covered_params as $covered_param) {
                        if (!$covered_param->is_optional && !$covered_param->is_variadic) {
                            IssueBuffer::maybeAdd(
                                new InvalidDocblock(
                                    'Parameter $' . $param->name . ' of an @psalm-overload of ' . $function_name
                                        . ' is optional, but $' . $covered_param->name
                                        . ' is required in its signature',
                                    $location,
                                ),
                                $this->getSuppressedIssues(),
                            );

                            break;
                        }
                    }
                }

                foreach ($covered_params as $covered_param) {
                    if (self::isOverloadTypeOutsideOfTheSignature($codebase, $param->type, $covered_param->type)) {
                        IssueBuffer::maybeAdd(
                            new InvalidDocblock(
                                'The type ' . $param->type?->getId() . ' of parameter $' . $param->name
                                    . ' of an @psalm-overload of ' . $function_name
                                    . ' is not accepted by its signature, which declares '
                                    . $covered_param->type?->getId(),
                                $location,
                            ),
                            $this->getSuppressedIssues(),
                        );

                        break;
                    }
                }
            }

            $last_overload_param = $overload->params === [] ? null : $overload->params[count($overload->params) - 1];

            if ($last_overload_param === null || !$last_overload_param->is_variadic) {
                foreach (array_slice($storage->params, count($overload->params)) as $omitted_param) {
                    if (!$omitted_param->is_optional && !$omitted_param->is_variadic) {
                        IssueBuffer::maybeAdd(
                            new InvalidDocblock(
                                'An @psalm-overload of ' . $function_name . ' leaves out $' . $omitted_param->name
                                    . ', which is required in its signature',
                                $location,
                            ),
                            $this->getSuppressedIssues(),
                        );

                        break;
                    }
                }
            }

            if (self::isOverloadTypeOutsideOfTheSignature($codebase, $overload->return_type, $storage->return_type)) {
                IssueBuffer::maybeAdd(
                    new InvalidDocblock(
                        'The return type ' . $overload->return_type?->getId() . ' of an @psalm-overload of '
                            . $function_name . ' is not contained by the declared one, '
                            . $storage->return_type?->getId(),
                        $location,
                    ),
                    $this->getSuppressedIssues(),
                );
            }
        }
    }

    /**
     * `self` and `static` stand for the class a call is made on, so what an overload says of them is not compared
     *
     * @psalm-pure
     */
    private static function isSelfOrStatic(Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject
                && ($atomic_type->is_static || in_array(strtolower($atomic_type->value), ['self', 'static'], true))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the type an overload declares is not contained by the one of the signature: only decided for types
     * without templates, which the overload may bind differently
     */
    private static function isOverloadTypeOutsideOfTheSignature(
        Codebase $codebase,
        ?Union $overload_type,
        ?Union $signature_type,
    ): bool {
        return $overload_type !== null
            && $signature_type !== null
            && !self::isSelfOrStatic($overload_type)
            && !self::isSelfOrStatic($signature_type)
            && !$overload_type->hasTemplate()
            && !$signature_type->hasTemplate()
            && $overload_type->getTemplateTypes() === []
            && $signature_type->getTemplateTypes() === []
            && !UnionTypeComparator::isContainedBy($codebase, $overload_type, $signature_type);
    }

    /**
     * Checks a type a method hands out other than as its return type (`@param-out`, a by-ref parameter, what an
     * assertion narrows to) for the contravariant templates of its class. Covariant ones were never checked there.
     * The body is analysed whatever is wrong with the type, as for a return type.
     *
     * @psalm-capabilities read-props
     */
    private function checkOutputTypeTemplates(
        Union $type,
        CodeLocation $location,
        FunctionLikeStorage $storage,
        Context $context,
    ): void {
        if (!$storage instanceof MethodStorage
            || $storage->defining_fqcln === null
            || !$this->function instanceof ClassMethod
            || strtolower($this->function->name->name) === '__construct'
            || $this->codebase->classlike_storage_provider->get($storage->defining_fqcln)->template_contravariants
                === null
        ) {
            return;
        }

        (new TypeChecker(
            $this,
            $location,
            $storage->suppressed_issues,
            [],
            false,
            false,
            TemplateVariance::Covariant,
            $context,
            true,
        ))->check($type);
    }

    /**
     * The type of a param as the body is analyzed with it: the templates of a method of an ancestor whose properties
     * are collected for a subclass (an inherited constructor) are those of the class as the subclass binds them, as
     * for the calls on `$this` in its body, and the templates of the trait of a trait method are those of the class
     * its `@use` gives them. `$checked_type` is the type before the trait templates are replaced.
     */
    private static function localizeParamType(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        Context $context,
        ?Atomic $this_object,
        Union $param_type,
        ?Union &$checked_type,
    ): Union {
        if ($context->collect_initializations
            && $this_object instanceof TNamedObject
            && $context->self !== null
            && strtolower($this_object->value) !== strtolower($context->self)
            && $codebase->classlike_storage_provider->has($context->self)
            && $codebase->classlike_storage_provider->has($this_object->value)
        ) {
            $found_generic_params = ClassTemplateParamCollector::collect(
                $codebase,
                $codebase->classlike_storage_provider->get($context->self),
                $codebase->classlike_storage_provider->get($this_object->value),
                null,
                $this_object,
                true,
            );

            if ($found_generic_params !== null && $found_generic_params !== []) {
                // `key-of<T>`, `value-of<T>` and `properties-of<T>` can only be expanded once T is replaced
                $param_type = TypeExpander::expandUnion(
                    $codebase,
                    TemplateInferredTypeReplacer::replace(
                        $param_type,
                        new TemplateResult([], $found_generic_params),
                        $codebase,
                    ),
                    null,
                    null,
                    null,
                );
            }
        }

        $checked_type = $param_type;

        return self::localizeTraitTemplates($codebase, $storage, $context, $param_type);
    }

    /**
     * The type with the templates of the trait declaring the method replaced by the templates of the class the
     * method is analyzed in, where its `@use` gives them those
     */
    private static function localizeTraitTemplates(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        Context $context,
        Union $type,
    ): Union {
        $trait_template_params = self::collectTraitTemplateParams($codebase, $storage, $context, true);

        if ($trait_template_params === null) {
            return $type;
        }

        [, $class_template_params] = $trait_template_params;

        // only what the class binds to its own templates: under a concrete type the body stays one of the trait,
        // which may branch on its template whatever a class gives it
        foreach ($class_template_params as $template_name => $type_map) {
            foreach ($type_map as $defining_class => $bound_type) {
                if (!$bound_type->hasTemplate()) {
                    unset($class_template_params[$template_name][$defining_class]);
                }
            }
        }

        $class_template_params = array_filter($class_template_params);

        if ($class_template_params === []) {
            return $type;
        }

        return TemplateInferredTypeReplacer::replace(
            $type,
            new TemplateResult([], $class_template_params),
            $codebase,
        );
    }

    /**
     * The declaring trait of the method analyzed in the class `$context->self`, and the types that class gives the
     * templates of the trait, if the method is one of a trait with templates
     *
     * @return array{ClassLikeStorage, array<string, non-empty-array<string, Union>>}|null
     */
    private static function collectTraitTemplateParams(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        Context $context,
        bool $self_call,
    ): ?array {
        if (!$storage instanceof MethodStorage
            || $storage->defining_fqcln === null
            || $storage->cased_name === null
            || $context->self === null
            || strtolower($storage->defining_fqcln) === strtolower($context->self)
        ) {
            return null;
        }

        $declaring_storage = $codebase->classlike_storage_provider->get($storage->defining_fqcln);

        if (!$declaring_storage->is_trait || $declaring_storage->template_types === null) {
            return null;
        }

        $class_template_params = ClassTemplateParamCollector::collect(
            $codebase,
            $declaring_storage,
            $codebase->classlike_storage_provider->get($context->self),
            strtolower($storage->cased_name),
            null,
            $self_call,
        );

        return $class_template_params === null ? null : [$declaring_storage, $class_template_params];
    }

    /**
     * A closure has the templates of the method it is written in
     *
     * @psalm-capabilities read-props
     */
    private static function getStorageOfTheMethodOfAClosure(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        Context $context,
    ): FunctionLikeStorage {
        if ($storage instanceof MethodStorage
            || $context->calling_method_id === null
            || !str_contains($context->calling_method_id, '::')
        ) {
            return $storage;
        }

        $enclosing_method_id = $codebase->methods->getDeclaringMethodId(
            MethodIdentifier::wrap($context->calling_method_id),
        );

        return $enclosing_method_id !== null ? $codebase->methods->getStorage($enclosing_method_id) : $storage;
    }

    /**
     * A trait method is analyzed as a method of the class using the trait, where the templates of the trait
     * are the types given to `@use`: an argument of such a template type fits the parameter of a call the
     * concrete type fits.
     */
    public static function bindTraitTemplatesToUse(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        Context $context,
        Union $type,
    ): Union {
        $storage = self::getStorageOfTheMethodOfAClosure($codebase, $storage, $context);

        $trait_template_params = self::collectTraitTemplateParams($codebase, $storage, $context, false);

        if ($trait_template_params === null) {
            return $type;
        }

        [$declaring_storage, $class_template_params] = $trait_template_params;

        // a template narrowed by a check (`T as string` after `is_string($x)`) is not the type it is bound to
        $bound_atomic_types = [];
        $narrowed_atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam
                && isset($declaring_storage->template_types[$atomic_type->param_name][$atomic_type->defining_class])
                && !$atomic_type->as->equals(
                    $declaring_storage->template_types[$atomic_type->param_name][$atomic_type->defining_class],
                    false,
                    false,
                    false,
                )
            ) {
                $narrowed_atomic_types[] = $atomic_type;
            } else {
                $bound_atomic_types[] = $atomic_type;
            }
        }

        if ($bound_atomic_types === []) {
            return $type;
        }

        $bound_type = TemplateStandinTypeReplacer::replace(
            $narrowed_atomic_types === [] ? $type : $type->setTypes($bound_atomic_types),
            new TemplateResult($class_template_params, []),
            $codebase,
            null,
            null,
            null,
            $context->self,
        );

        return $narrowed_atomic_types === []
            ? $bound_type
            : Type::combineUnionTypes($bound_type, new Union($narrowed_atomic_types), $codebase);
    }

    /**
     * Reports the parameters and the by-reference void returns PHP deprecates, whatever PHP version is analysed
     */
    private function checkDeprecatedSignature(): void
    {
        $function = $this->function;

        if ($function->byRef
            && $function->returnType instanceof PhpParser\Node\Identifier
            && $function->returnType->toLowerString() === 'void'
        ) {
            $this->reportDeprecatedSyntax(
                PhpDeprecations::getDeprecatedSinceMessage(
                    'Returning by reference from a void function',
                    8_01_00,
                    null,
                ),
                $function->returnType,
            );
        }

        $last_required_param = null;

        foreach ($function->params as $param) {
            if ($param->default === null && !$param->variadic) {
                $last_required_param = $param;
            }
        }

        $before_required = $last_required_param !== null;

        foreach ($function->params as $param) {
            if ($param === $last_required_param) {
                $before_required = false;
            }

            if ($param->default === null || !$param->var instanceof PhpParser\Node\Expr\Variable) {
                continue;
            }

            $name = '$' . (is_string($param->var->name) ? $param->var->name : '');
            $null_default = $param->default instanceof PhpParser\Node\Expr\ConstFetch
                && $param->default->name->toLowerString() === 'null';

            // a promoted parameter can't be implicitly nullable at all
            if ($null_default && $param->type !== null && $param->flags === 0 && !self::typeAllowsNull($param->type)) {
                $this->reportDeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage(
                        'Making the type of ' . $name . ' nullable with its null default',
                        8_04_00,
                        null,
                    ) . ', declare the type nullable',
                    $param->type,
                );
            }

            if ($before_required
                && $last_required_param !== null
                && $last_required_param->var instanceof PhpParser\Node\Expr\Variable
            ) {
                $this->reportDeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage(
                        'Declaring the optional parameter ' . $name . ' before the required parameter $'
                            . (is_string($last_required_param->var->name) ? $last_required_param->var->name : ''),
                        // PHP 8.0 to 8.3 accepted a typed parameter whose default is null
                        $null_default && $param->type !== null ? 8_04_00 : 8_00_00,
                        null,
                    ) . ', remove its default',
                    $param,
                );
            }
        }
    }

    /**
     * Stack traces print the arguments of a parameter unless its declaration is marked `#[\SensitiveParameter]`
     * (PHP 8.2 and later), so a secret or personal data mustn't reach one. They don't print default values: the sink
     * only takes the arguments.
     *
     * @param non-empty-list<DataFlowNode> $arguments the nodes of what the calls give the parameter
     */
    private static function addStackTraceSink(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeParameter $param,
        string $function_id,
        int $offset,
        array $arguments,
    ): void {
        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph === null
            || $param->location === null
            || $statements_analyzer->codebase->analysis_php_version_id < 8_02_00
            || array_any(
                $param->attributes,
                static fn(AttributeStorage $attribute): bool
                    => strtolower($attribute->fq_class_name) === 'sensitiveparameter',
            )
        ) {
            return;
        }

        $sink = DataFlowNode::getForStackTrace(
            $function_id,
            $offset,
            $param->location,
            TaintFlowGraph::STACK_TRACE_TAINTS,
        );
        $graph->addStackTraceSink($sink, $arguments);
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function typeAllowsNull(
        PhpParser\Node\ComplexType|PhpParser\Node\Identifier|PhpParser\Node\Name $type,
    ): bool {
        if ($type instanceof PhpParser\Node\NullableType) {
            return true;
        }

        $types = $type instanceof PhpParser\Node\UnionType ? $type->types : [$type];

        foreach ($types as $atomic_type) {
            if ($atomic_type instanceof PhpParser\Node\Identifier
                && in_array($atomic_type->toLowerString(), ['null', 'mixed'], true)
            ) {
                return true;
            }
        }

        return false;
    }

    private function reportDeprecatedSyntax(string $message, PhpParser\Node $node): void
    {
        IssueBuffer::maybeAdd(
            new DeprecatedSyntax($message, new CodeLocation($this, $node)),
            $this->getSuppressedIssues(),
        );
    }

    /**
     * A type taken from an overridden method is checked where it is written
     *
     * @param list<FunctionLikeParameter> $params
     */
    private function checkMissingTypeArguments(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        array $params,
        string $name,
    ): void {
        $own_params = ($storage instanceof MethodStorage ? $storage->own_signature?->params : null) ?? $storage->params;

        foreach ($params as $offset => $param) {
            $own_param = $own_params[$offset] ?? null;

            if ($param->type === null
                || $param->type_location === null
                || $own_param === null
                || ($param->has_docblock_type && !$own_param->has_docblock_type)
            ) {
                continue;
            }

            $param_atomic = $param->type->isSingleAtomic() ? $param->type->getSingleAtomic() : null;

            MissingTypeArgumentsChecker::check(
                $codebase,
                // a parameter a conditional return type names has a template, whose bound is the declared type
                $param_atomic instanceof TTemplateParam
                    && str_starts_with($param_atomic->param_name, 'TGeneratedFromParam')
                        ? $param_atomic->as
                        : $param->type,
                '$' . $param->name . ' of ' . $name,
                $param->type_location,
                $this->getSuppressedIssues()
                    + (self::getPromotedProperty($codebase, $storage, $param)->suppressed_issues ?? []),
            );
        }

        if ($storage->return_type !== null
            && $storage->return_type_location !== null
            && !($storage instanceof MethodStorage && $storage->inherited_return_type)
        ) {
            MissingTypeArgumentsChecker::check(
                $codebase,
                $storage->return_type,
                'what ' . $name . ' returns',
                $storage->return_type_location,
                $this->getSuppressedIssues(),
            );
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    private static function getPromotedProperty(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        FunctionLikeParameter $param,
    ): ?PropertyStorage {
        return $param->promoted_property && $storage instanceof MethodStorage && $storage->defining_fqcln !== null
            ? $codebase->classlike_storage_provider->get($storage->defining_fqcln)->properties[$param->name] ?? null
            : null;
    }

    /**
     * @return array<string, DataFlowNode> the node of the parameter, by its id
     */
    private function addParamToDataFlow(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        FunctionLikeParameter $function_param,
        int $offset,
    ): array {
        if ($statements_analyzer->data_flow_graph === null || $function_param->location === null) {
            return [];
        }

        $param_assignment = DataFlowNode::getForAssignment(
            '$' . $function_param->name,
            $function_param->location,
        );

        $statements_analyzer->data_flow_graph->addNode($param_assignment);

        if (!$function_param->is_variadic && ArgumentAnalyzer::mayTakeObjectsAndOthers($function_param)) {
            $statements_analyzer->taint_flow_graph?->addObjectParameter($param_assignment);
        }

        // the arguments a closure is called with through a variable flow into its parameters, see
        // FunctionCallReturnTypeFetcher::taintCallableReturnType()
        $param_method_id = $this->body_taint_id;

        if ($param_method_id !== null) {
            $type_source = DataFlowNode::getForMethodArgument(
                $param_method_id,
                $offset,
                $storage,
                null,
            );

            $removed_taints = $function_param->signature_type?->getTaintsToRemove($this->codebase->getInputTaints())
                ?? 0;

            $statements_analyzer->data_flow_graph->addPath(
                $type_source,
                $param_assignment,
                'param',
                0,
                $removed_taints,
            );

            $arguments = [$type_source];

            // the arguments after the first, see ArgumentAnalyzer::addVariadicArgumentPath()
            if ($function_param->is_variadic) {
                $variadic_source = DataFlowNode::getForVariadicArguments($type_source);
                $arguments[] = $variadic_source;

                $statements_analyzer->data_flow_graph->addPath(
                    $variadic_source,
                    $param_assignment,
                    'param',
                    0,
                    $removed_taints,
                );
            }

            self::addStackTraceSink(
                $statements_analyzer,
                $function_param,
                $param_method_id,
                $offset,
                $arguments,
            );

            // what the body gets in a parameter with `@psalm-taint-source` is a source, not the arguments of
            // the calls; without a body, nothing gets it
            $source_taints = $function_param->taint_source_types & ~$removed_taints;
            if ($source_taints !== 0 && $this->function->getStmts() !== null) {
                $statements_analyzer->getTaintFlowGraphWithSuppressed()?->addSource(
                    $param_assignment->setTaints($source_taints),
                );
            }
        }

        if ($storage->variadic) {
            $this->param_nodes += [$param_assignment->id => $param_assignment];
        }

        return [$param_assignment->id => $param_assignment];
    }

    /**
     * @param list<FunctionLikeParameter> $params
     * @param list<Param> $param_stmts
     */
    private function processParams(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        ?string $cased_method_id,
        array $params,
        array $param_stmts,
        Context $context,
        bool $has_template_types,
    ): bool {
        $check_stmts = true;
        $codebase = $statements_analyzer->codebase;
        $project_analyzer = $statements_analyzer->getProjectAnalyzer();

        $this->body_taint_id = $cased_method_id
            ?? ($this instanceof ClosureAnalyzer ? $this->getClosureId() : null);

        // what the function-like declares itself, without the types it takes from the methods it overrides
        $own_params = ($storage instanceof MethodStorage ? $storage->own_signature?->params : null) ?? $storage->params;

        foreach ($params as $offset => $function_param) {
            $function_param_id = '$' . $function_param->name;
            $signature_type = $function_param->signature_type;
            $signature_type_location = $function_param->signature_type_location;

            // the property type a promoted parameter inherits is checked where it is written, the native type here
            $promoted_property = self::getPromotedProperty($codebase, $storage, $function_param);
            $inherited_type = $promoted_property->inherited_type ?? false;

            // what the docblock of a promoted property suppresses is suppressed for its type
            $type_suppressed_issues = $storage->suppressed_issues + ($promoted_property->suppressed_issues ?? []);

            // a docblock type inherited from an overridden method keeps the native types the override adds, which
            // are checked where the override declares them
            $inherits_docblock_type = $function_param->has_docblock_type
                && isset($own_params[$offset])
                && !$own_params[$offset]->has_docblock_type;

            if ($codebase->store_node_types
                && $signature_type
                && $signature_type_location
                && $signature_type->hasObjectType()
            ) {
                $referenced_type = $signature_type;
                if ($referenced_type->isNullable()) {
                    $referenced_type = $referenced_type->getBuilder();
                    $referenced_type->removeType('null');
                    $referenced_type = $referenced_type->freeze();
                }
                [$start, $end] = $signature_type_location->getSelectionBounds();
                $codebase->analyzer->addOffsetReference(
                    $this->getFilePath(),
                    $start,
                    $end,
                    $referenced_type->getId(false),
                );
            }

            // a parameter without a docblock type has the native type, which there is nothing to compare with
            if (!$function_param->has_docblock_type && $function_param->type === $signature_type) {
                $signature_type = null;
            }

            if ($signature_type) {
                $signature_type = TypeExpander::expandUnion(
                    $codebase,
                    $signature_type,
                    $context->self,
                    $context->self,
                    $this->getParentFQCLN(),
                );
            }

            $parent_nodes = $this->addParamToDataFlow(
                $statements_analyzer,
                $storage,
                $function_param,
                $offset,
            );

            $is_docblock_type_rejected = false;

            if ($function_param->type) {
                $param_type = $function_param->type;

                if ($function_param->type_location && !$inherited_type) {
                    TypeChecker::checkDeferredIntersections(
                        $param_type,
                        $this,
                        $function_param->type_location,
                        $type_suppressed_issues,
                        $context,
                    );
                }

                // `static` is what `$this` is, with the templates of the class, and the class itself in a final one
                $this_type = $context->vars_in_scope['$this'] ?? null;
                $this_object = $this_type !== null && $this_type->isSingleAtomic()
                    ? $this_type->getSingleAtomic()
                    : null;

                try {
                    $param_type = TypeExpander::expandUnion(
                        $codebase,
                        $param_type,
                        $context->self,
                        $this_object instanceof TNamedObject ? $this_object : $context->self,
                        $this->getParentFQCLN(),
                        true,
                        $param_type->hasConditional(),
                        ($this_object instanceof TNamedObject && !$this_object->is_static)
                            || ($context->self !== null
                                && $codebase->classlike_storage_provider->has($context->self)
                                && $codebase->classlike_storage_provider->get($context->self)->final),
                        true,
                        false,
                        true,
                    );
                } catch (UnresolvableConstantException $e) {
                    if ($function_param->type_location !== null && !$inherited_type) {
                        IssueBuffer::maybeAdd(
                            new UnresolvableConstant(
                                "Could not resolve constant {$e->class_name}::{$e->const_name}",
                                $function_param->type_location,
                            ),
                            $type_suppressed_issues,
                        );
                    }
                }

                $param_type = self::localizeParamType(
                    $codebase,
                    $storage,
                    $context,
                    $this_object,
                    $param_type,
                    $checked_type,
                );

                if ($inherits_docblock_type && $signature_type) {
                    $checked_types = array_diff_key($param_type->getAtomicTypes(), $signature_type->getAtomicTypes());
                    $checked_type = $checked_types !== [] ? new Union($checked_types) : null;
                }

                if ($function_param->type_location && !$inherited_type) {
                    $own_param = $own_params[$offset] ?? null;

                    // a type the parameter takes from the overridden method is checked there, for its templates and
                    // deprecated classes
                    if ($checked_type
                        && !$checked_type->checked
                        && !(new TypeChecker(
                            $this,
                            $function_param->type_location,
                            $type_suppressed_issues,
                            [],
                            false,
                            $function_param->type !== $own_param?->type,
                            $this->function instanceof ClassMethod
                                && strtolower($this->function->name->name) !== '__construct'
                                && $function_param === $own_param
                                    ? TemplateVariance::Contravariant
                                    : null,
                            $context,
                            false,
                            $function_param !== $own_param,
                        ))->check($checked_type)
                    ) {
                        // a native type with the same classes is not checked again below
                        if ($function_param->type_location !== $function_param->signature_type_location
                            && $function_param->type->getId() !== $function_param->signature_type?->getId()
                        ) {
                            $is_docblock_type_rejected = true;
                        } else {
                            $check_stmts = false;
                        }
                    }

                    // the method's own `@param-out` is checked here even if the type it takes is the overridden
                    // method's, which checks only what it declares
                    $output_type = $function_param->out_type?->setFromDocblock()
                        ?? ($function_param->by_ref && $function_param === $own_param ? $param_type : null);

                    if ($output_type !== null && $own_param !== null) {
                        /** @psalm-suppress UnusedMethodCall This call actually has the side effect of creating issues */
                        $this->checkOutputTypeTemplates(
                            $output_type,
                            $function_param === $own_param
                                ? $function_param->type_location
                                : $own_param->location ?? $function_param->type_location,
                            $storage,
                            $context,
                        );
                    }
                }

                $param_type = $param_type->addParentNodes($parent_nodes);

                $param_type = TypeParser::narrowIntersectedTemplates($param_type, $codebase);
            } else {
                $param_type = new Union([new TMixed()], [
                    'by_ref' => $function_param->by_ref,
                    'parent_nodes' => $parent_nodes,
                ]);
            }

            $body_type = $param_type;

            // the body gets what PHP enforces
            if ($is_docblock_type_rejected) {
                $body_type = ($signature_type ?? Type::getMixed())->setParentNodes($param_type->parent_nodes);
                $this->rejected_params[$function_param->name] = [
                    'docblock_type' => $param_type,
                    'body_type' => $body_type,
                ];
            }

            $var_type = $body_type;

            if ($function_param->is_variadic) {
                $var_type = new Union([
                    $storage->allowsNamedArguments()
                        ? new TArray([self::getVariadicKeyType($storage), $body_type])
                        : Type::getListAtomic($body_type),
                ], [
                    'by_ref' => $function_param->by_ref,
                    'parent_nodes' => $parent_nodes,
                ]);
            }

            $context->vars_in_scope[$function_param_id] = $var_type;
            $context->vars_possibly_in_scope[$function_param_id] = true;

            if ($function_param->by_ref) {
                $context->vars_in_scope[$function_param_id] =
                    $context->vars_in_scope[$function_param_id]->setProperties(['by_ref' => true]);
                $context->references_to_external_scope[$function_param_id] = true;
            }

            $parser_param = $this->function->getParams()[$offset] ?? null;

            if ($function_param->location) {
                $statements_analyzer->registerVariable(
                    $function_param_id,
                    $function_param->location,
                    null,
                );
            }

            if (!$function_param->type_location || !$function_param->location) {
                if ($parser_param && $parser_param->default) {
                    $this->analyzeParamDefault($statements_analyzer, $parser_param->default, $context, $function_param);
                }

                continue;
            }

            if ($signature_type && !$inherited_type) {
                $union_comparison_result = new TypeComparisonResult();

                if (!UnionTypeComparator::isContainedBy(
                    $codebase,
                    $param_type,
                    $signature_type,
                    false,
                    false,
                    $union_comparison_result,
                ) && !$union_comparison_result->type_coerced_from_mixed
                ) {
                    if ($codebase->shouldFixIssueType(
                        'MismatchingDocblockParamType',
                        $this->getFilePath(),
                        $type_suppressed_issues,
                    )) {
                        $this->addOrUpdateParamType($project_analyzer, $function_param->name, $signature_type, true);

                        continue;
                    }

                    IssueBuffer::maybeAdd(
                        new MismatchingDocblockParamType(
                            'Parameter ' . $function_param_id . ' has wrong type \'' . $param_type->getId() .
                                '\', should be \'' . $signature_type->getId() . '\'',
                            $function_param->type_location,
                        ),
                        $type_suppressed_issues,
                        true,
                    );

                    if ($signature_type->check(
                        $this,
                        $signature_type_location ?? $function_param->type_location,
                        $type_suppressed_issues,
                        [],
                        false,
                    ) === false) {
                        $check_stmts = false;
                    }

                    continue;
                }
            }

            // an argument passed by name has its name as key
            if ($function_param->int_keyed_docblock_type !== null
                && $storage->allowsNamedArguments()
                && $codebase->analysis_php_version_id >= 8_00_00
            ) {
                $named_arguments_type = new Union([new TArray([self::getVariadicKeyType($storage), $param_type])]);

                if ($codebase->shouldFixIssueType(
                    'MismatchingDocblockParamType',
                    $this->getFilePath(),
                    $type_suppressed_issues,
                )) {
                    $this->addOrUpdateParamType(
                        $project_analyzer,
                        $function_param->name,
                        $named_arguments_type,
                        true,
                        true,
                    );

                    continue;
                }

                IssueBuffer::maybeAdd(
                    new MismatchingDocblockParamType(
                        'Parameter ' . $function_param_id . ' has wrong type \''
                            . $function_param->int_keyed_docblock_type . '\', should be \''
                            . $named_arguments_type->getId() . '\'',
                        $function_param->type_location,
                    ),
                    $type_suppressed_issues,
                    true,
                );
            }

            if ($parser_param && $parser_param->default) {
                $this->checkParamDefault(
                    $statements_analyzer,
                    $context,
                    $function_param,
                    $parser_param->default,
                    $param_type,
                    $cased_method_id,
                    $offset,
                    $type_suppressed_issues,
                );
            }

            if (!$has_template_types && !$inherited_type && ($param_type->isVoid() || $param_type->isNever())) {
                IssueBuffer::maybeAdd(
                    new ParadoxicalCondition(
                        'Parameter cannot be ' . ($param_type->isVoid() ? 'void' : 'never'),
                        $function_param->type_location,
                    ),
                    $this->suppressed_issues + $type_suppressed_issues,
                );
            }

            if (($inherited_type
                    || $inherits_docblock_type
                    || ($function_param->type_location !== $function_param->signature_type_location
                        && $function_param->type?->getId() !== $function_param->signature_type?->getId()))
                && $function_param->signature_type_location
                && $function_param->signature_type
            ) {
                // only the classes: the docblock type replaces the native one everywhere else
                $signature_classes = array_filter(
                    $function_param->signature_type->getAtomicTypes(),
                    static fn(Atomic $atomic): bool => $atomic instanceof TNamedObject
                        && !ClassLikeAnalyzer::isReservedClassName($atomic->value, $codebase),
                );

                if ($signature_classes && (new Union($signature_classes))->check(
                    $this->source,
                    $function_param->signature_type_location,
                    $this->suppressed_issues + $type_suppressed_issues,
                    [],
                    false,
                ) === false) {
                    $check_stmts = false;
                }
            }

            if ($function_param->by_ref) {
                // register by ref params as having been used, to avoid false positives
                // @todo change the assignment analysis *just* for byref params
                // so that we don't have to do this
                $context->hasVariable('$' . $function_param->name);
            }
        }

        if (count($param_stmts) === count($params)) {
            foreach ($params as $offset => $function_param) {
                AttributesAnalyzer::analyze(
                    $this,
                    $context,
                    $function_param,
                    $param_stmts[$offset]->attrGroups,
                    Attribute::TARGET_PARAMETER
                        | ($function_param->promoted_property ? Attribute::TARGET_PROPERTY : 0),
                    $storage->suppressed_issues + $this->getSuppressedIssues(),
                );
            }
        }

        return $check_stmts;
    }

    /**
     * A variadic parameter gets arguments passed by position only when the parameters before it are passed by
     * position too, which `@arguments-by-name` and `@optional-arguments-by-name` may forbid
     */
    private static function getVariadicKeyType(FunctionLikeStorage $storage): Union
    {
        foreach ($storage->params as $param) {
            if ($storage->requiresNamedArgument($param)) {
                return Type::getString();
            }
        }

        return Type::getArrayKey();
    }

    /**
     * @param FunctionLikeParameter[] $params
     */
    private function alterParams(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        array $params,
        Context $context,
    ): void {
        foreach ($this->function->params as $param) {
            $codebase->classlikes->handleNativeTypeInMigration($codebase, $this, $param->type, $context);
        }

        $codebase->classlikes->handleNativeTypeInMigration($codebase, $this, $this->function->returnType, $context);

        $codebase->classlikes->handleTemplatesInMigration(
            $codebase,
            $this,
            $this->function->getDocComment(),
            $context->calling_method_id,
        );

        if ($storage->return_type
            && $storage->return_type_location
            && $storage->return_type_location !== $storage->signature_return_type_location
        ) {
            $this->migrateDocblockType(
                $codebase,
                $storage,
                $storage->return_type,
                $storage->return_type_location,
                $context,
            );
        }

        foreach ($params as $function_param) {
            if ($function_param->type
                && $function_param->type_location
                && $function_param->type_location !== $function_param->signature_type_location
                && $function_param->type_location->file_path === $this->getFilePath()
            ) {
                $this->migrateDocblockType(
                    $codebase,
                    $storage,
                    $function_param->type,
                    $function_param->type_location,
                    $context,
                );
            }
        }
    }

    private function migrateDocblockType(
        Codebase $codebase,
        FunctionLikeStorage $storage,
        Union $type,
        CodeLocation $location,
        Context $context,
    ): void {
        $type = TypeExpander::expandUnion(
            $codebase,
            $type,
            $context->self,
            'static',
            $this->getParentFQCLN(),
            false,
        );

        (new GeneratedParamNamer($storage->params))->traverse($type);

        $codebase->classlikes->handleDocblockTypeInMigration(
            $codebase,
            $this,
            $type,
            $location,
            $context->calling_method_id,
        );
    }

    /**
     * @param array<PhpParser\Node\Stmt> $function_stmts
     */
    public function verifyReturnType(
        array $function_stmts,
        StatementsAnalyzer $statements_analyzer,
        ?Union $return_type = null,
        ?string $fq_class_name = null,
        ?CodeLocation $return_type_location = null,
        bool $did_explicitly_return = false,
        bool $closure_inside_call = false,
    ): void {
        ReturnTypeAnalyzer::verifyReturnType(
            $this->function,
            $function_stmts,
            $statements_analyzer,
            $statements_analyzer->node_data,
            $this,
            $return_type,
            $fq_class_name,
            $fq_class_name,
            $return_type_location,
            [],
            $did_explicitly_return,
            $closure_inside_call,
        );
    }

    public function addOrUpdateParamType(
        ProjectAnalyzer $project_analyzer,
        string $param_name,
        Union $inferred_return_type,
        bool $docblock_only = false,
        bool $is_all_arguments_type = false,
    ): void {
        $codebase = $project_analyzer->getCodebase();
        $inferred_return_type = TemplateInferredTypeReplacer::getWritableType($inferred_return_type, $codebase);

        if ($inferred_return_type === null) {
            return;
        }

        $is_final = true;
        $fqcln = $this->source->getFQCLN();

        if ($fqcln !== null && $this instanceof MethodAnalyzer) {
            $class_storage = $codebase->classlike_storage_provider->get($fqcln);
            $is_final = $this->function->isFinal() || $class_storage->final;
        }

        $allow_native_type = !$docblock_only
            && $codebase->analysis_php_version_id >= 7_00_00
            && ($codebase->allow_backwards_incompatible_changes || $is_final);

        $php_type = $allow_native_type
            ? $inferred_return_type->toPhpString(
                $this->source->getNamespace(),
                $this->source->getAliasedClassesFlipped(),
                $fqcln,
                $codebase->analysis_php_version_id,
            )
            : null;

        if ($php_type !== null && ReturnTypeAnalyzer::namesMissingClass(
            $codebase,
            ReturnTypeAnalyzer::getNativeType($codebase, $inferred_return_type, $fqcln),
        )) {
            $php_type = null;
        }

        // `static` is not written as the type of a param
        if ($this instanceof MethodAnalyzer
            && $php_type !== null
            && $php_type !== 'static'
            && !self::canDeclareNativeParamType(
                $codebase,
                $this->getMethodId(),
                $param_name,
                ReturnTypeAnalyzer::getNativeType($codebase, $inferred_return_type, $fqcln),
            )
        ) {
            return;
        }

        $manipulator = FunctionDocblockManipulator::getForFunction(
            $project_analyzer,
            $this->source->getFilePath(),
            $this->function,
        );

        $manipulator->setParamType(
            $param_name,
            $php_type,
            $inferred_return_type->toNamespacedString(
                $this->source->getNamespace(),
                $this->source->getAliasedClassesFlipped(),
                $this->source->getFQCLN(),
                false,
            ),
            $inferred_return_type->toNamespacedString(
                $this->source->getNamespace(),
                $this->source->getAliasedClassesFlipped(),
                $this->source->getFQCLN(),
                true,
            ),
            $inferred_return_type->canBeFullyExpressedInPhp($codebase->analysis_php_version_id),
            $is_all_arguments_type,
        );
    }

    /**
     * Whether PHP accepts $type as the native type of the param, given those of the methods that the method overrides,
     * in every class having it, and of its overrides. A param and the one it overrides never both get a type in the
     * same run: the overridden one has none yet, which only `mixed` satisfies.
     */
    private static function canDeclareNativeParamType(
        Codebase $codebase,
        MethodIdentifier $method_id,
        string $param_name,
        Union $type,
    ): bool {
        $method_name = $method_id->method_name;
        $method_id_lc = strtolower((string) $method_id);
        $offset = array_find_key(
            $codebase->methods->getStorage($method_id)->params,
            static fn(FunctionLikeParameter $param): bool => $param->name === $param_name,
        );

        if ($offset === null) {
            return true;
        }

        foreach ($codebase->classlike_storage_provider->getAllWithMethod($method_name) as $class_storage) {
            $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;

            if ($declaring_method_id === null) {
                continue;
            }

            $has_method = strtolower((string) $declaring_method_id) === $method_id_lc;

            foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
                // an abstract class overrides the interface method it has with itself
                if ($has_method !== (strtolower((string) $overridden_method_id) === $method_id_lc)
                    && !MethodComparator::canDeclareParamType(
                        $codebase,
                        $class_storage,
                        $overridden_method_id,
                        $declaring_method_id,
                        $method_id,
                        $offset,
                        $type,
                    )
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Adds return types for the given function. A finally block runs before the function-like is left: what it
     * changes is added to these variables once it was analyzed.
     *
     * @psalm-capabilities read-props|write-this-props|write-props
     */
    public function addReturnTypes(Context $context): void
    {
        if ($this->return_vars_in_scope === null) {
            return;
        }

        if ($context->finally_scope !== null) {
            $context->finally_scope->returns[] = new PendingReturn(
                $this,
                null,
                $context->vars_in_scope,
                $context->vars_possibly_in_scope,
            );

            return;
        }

        $this->addReturnVars($context->vars_in_scope, $context->vars_possibly_in_scope);
    }

    /**
     * Whether a `return` is reached in the body, once it was analysed with $add_mutations
     *
     * @psalm-mutation-free
     */
    public function mayReturn(): bool
    {
        return $this->return_vars_in_scope !== null && $this->return_vars_in_scope !== [];
    }

    /**
     * @param array<string, Union> $vars_in_scope
     * @param array<string, bool> $vars_possibly_in_scope
     * @psalm-external-mutation-free
     */
    public function addReturnVars(array $vars_in_scope, array $vars_possibly_in_scope): void
    {
        $this->return_vars_in_scope = TypeAnalyzer::combineKeyedTypes(
            $vars_in_scope,
            $this->return_vars_in_scope ?? [],
        );
        $this->return_vars_possibly_in_scope += $vars_possibly_in_scope;
    }

    public function examineParamTypes(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Codebase $codebase,
        ?PhpParser\Node $stmt = null,
    ): void {
        $storage = $this->getFunctionLikeStorage($statements_analyzer);

        foreach ($storage->params as $i => $param) {
            if ($param->by_ref && isset($context->vars_in_scope['$' . $param->name]) && !$param->is_variadic) {
                $actual_type = $context->vars_in_scope['$' . $param->name];
                $param_out_type = $param->out_type
                    ?: $this->rejected_params[$param->name]['body_type'] ?? $param->type;

                if ($param_out_type && !$actual_type->hasMixed() && $param->location) {
                    // as the parameter's own type, e.g. with the class constants of an int-mask resolved
                    $param_out_type = TypeExpander::expandUnion(
                        $codebase,
                        $param_out_type,
                        $context->self,
                        $context->self,
                        $this->getParentFQCLN(),
                        final: $context->self !== null
                            && $codebase->classlike_storage_provider->has($context->self)
                            && $codebase->classlike_storage_provider->get($context->self)->final,
                    );

                    if (!UnionTypeComparator::isContainedBy(
                        $codebase,
                        $actual_type,
                        $param_out_type,
                        $actual_type->ignore_nullable_issues,
                        $actual_type->ignore_falsable_issues,
                    )
                        && !$this->isMixedParamOnlyNarrowed($statements_analyzer, $storage, $i, $stmt)
                    ) {
                        IssueBuffer::maybeAdd(
                            new ReferenceConstraintViolation(
                                'Variable ' . '$' . $param->name . ' is limited to values of type '
                                    . $param_out_type->getId()
                                    . ' because it is passed by reference, '
                                    . $actual_type->getId() . ' type found. Use @param-out to specify '
                                    . 'a different output type',
                                $stmt
                                    ? new CodeLocation($this, $stmt)
                                    : $param->location,
                            ),
                            $statements_analyzer->getSuppressedIssues(),
                        );
                    }
                }
            }
        }
    }

    /**
     * @param string $var_id the property, or the array it holds, an element is removed from
     * @param array<string> $suppressed_issues
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function recordPropertyUnset(
        string $var_id,
        string $property_id,
        Union $declared_type,
        CodeLocation $location,
        array $suppressed_issues,
    ): void {
        $this->property_unsets[$var_id] = [$property_id, $declared_type, $location, $suppressed_issues];
    }

    /**
     * @psalm-capabilities write-this-props
     */
    public function forgetPropertyUnset(string $var_id): void
    {
        unset($this->property_unsets[$var_id]);
    }

    /**
     * Reports the properties an unset() of an element left, where the function-like returns with $context, with a
     * value their type does not allow
     */
    public function examineUnsetProperties(StatementsAnalyzer $statements_analyzer, Context $context): void
    {
        foreach ($this->property_unsets as $var_id => [$property_id, $declared_type, $location, $suppressed_issues]) {
            $type = $context->vars_in_scope[$var_id] ?? null;

            // a property not in scope may have been written by a call since
            if ($type === null || $type->hasMixed()) {
                continue;
            }

            $comparison = new TypeComparisonResult();
            $fits = UnionTypeComparator::isContainedBy(
                $this->codebase,
                $type,
                $declared_type,
                true,
                true,
                $comparison,
            );

            $added_suppressions = array_diff_key($suppressed_issues, $statements_analyzer->getSuppressedIssues());
            $statements_analyzer->addSuppressedIssues($added_suppressions);

            (new PropertyTypeMismatchReporter(
                $statements_analyzer,
                $type,
                $declared_type,
                $location,
                $var_id,
                $property_id,
                $context->strict_types,
            ))->reportComparison($fits, $comparison);

            $statements_analyzer->removeSuppressedIssues($added_suppressions);
        }
    }

    /**
     * Whether a mixed parameter that inherits its `@param-out` is not written before $stmt (or the end of the body).
     * The out type isn't checked against a mixed value, and a test that narrows the value doesn't write it.
     */
    private function isMixedParamOnlyNarrowed(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        int $param_offset,
        ?PhpParser\Node $stmt,
    ): bool {
        $param = $storage->params[$param_offset];

        return $storage instanceof MethodStorage
            && $storage->own_signature !== null
            && $param->out_type !== null
            && $storage->own_signature->params[$param_offset]->out_type === null
            && ($param->type === null || $param->type->hasMixed())
            && !$this->mayWriteVariable($statements_analyzer, '$' . $param->name, $stmt);
    }

    private function mayWriteVariable(
        StatementsAnalyzer $statements_analyzer,
        string $var_id,
        ?PhpParser\Node $before_stmt,
    ): bool {
        $stmts = $this->function->getStmts() ?? [];
        $start = $before_stmt?->getStartFilePos() ?? PHP_INT_MAX;
        $end = $before_stmt?->getEndFilePos() ?? PHP_INT_MAX;

        // the previous iterations of a loop run before the statement too
        foreach ((new NodeFinder())->find(
            $stmts,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\For_
                || $node instanceof PhpParser\Node\Stmt\Foreach_
                || $node instanceof PhpParser\Node\Stmt\While_
                || $node instanceof PhpParser\Node\Stmt\Do_,
        ) as $loop) {
            if ($loop->getStartFilePos() <= $start && $loop->getEndFilePos() >= $start) {
                $end = max($end, $loop->getEndFilePos());
            }
        }

        $node_data = $statements_analyzer->node_data;
        $leaving_stmts = self::getStmtsLeavingBefore($stmts, $start, $node_data);

        foreach (FormulaGenerator::getWrittenExprs($stmts, false, $node_data) as $target) {
            if ($target instanceof PhpParser\Node\Expr
                && $target->getStartFilePos() <= $end
                && ExpressionIdentifier::getRootVarId($target, $this->source->getFQCLN()) === $var_id
                && !array_any(
                    $leaving_stmts,
                    static fn(PhpParser\Node\Stmt $stmt): bool => self::containsPosition(
                        $stmt,
                        $target->getStartFilePos(),
                    ),
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The statements of the branches that always leave the function, but for the one $position is in
     *
     * @param array<PhpParser\Node\Stmt> $stmts
     * @return list<PhpParser\Node\Stmt>
     */
    private static function getStmtsLeavingBefore(array $stmts, int $position, NodeDataProvider $node_data): array
    {
        $finder = new NodeFinder();
        $tries = $finder->findInstanceOf($stmts, PhpParser\Node\Stmt\TryCatch::class);
        $leaving_stmts = [];

        foreach ($finder->find(
            $stmts,
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\If_
                || $node instanceof PhpParser\Node\Stmt\ElseIf_
                || $node instanceof PhpParser\Node\Stmt\Else_
                || $node instanceof PhpParser\Node\Stmt\Case_,
        ) as $branch) {
            if (($branch instanceof PhpParser\Node\Stmt\If_
                    || $branch instanceof PhpParser\Node\Stmt\ElseIf_
                    || $branch instanceof PhpParser\Node\Stmt\Else_
                    || $branch instanceof PhpParser\Node\Stmt\Case_)
                && ScopeAnalyzer::getControlActions($branch->stmts, $node_data, []) === [ScopeAnalyzer::ACTION_END]
                && !array_any(
                    $branch->stmts,
                    static fn(PhpParser\Node\Stmt $stmt): bool => self::containsPosition($stmt, $position),
                )
                // what a try throws may be caught, and its finally runs after a return
                && !array_any(
                    $tries,
                    static fn(PhpParser\Node $try): bool => self::containsPosition($try, $branch->getStartFilePos()),
                )
            ) {
                $leaving_stmts = [...$leaving_stmts, ...$branch->stmts];
            }
        }

        return $leaving_stmts;
    }

    /**
     * @psalm-pure
     */
    private static function containsPosition(PhpParser\Node $node, int $position): bool
    {
        return $node->getStartFilePos() <= $position && $node->getEndFilePos() >= $position;
    }

    /**
     * @psalm-mutation-free
     */
    public function getMethodName(): ?string
    {
        if ($this->function instanceof ClassMethod) {
            return (string)$this->function->name;
        }

        return null;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function getCorrectlyCasedMethodId(?string $context_self = null): string
    {
        if ($this->function instanceof ClassMethod) {
            $function_name = $context_self !== null && $this->name_in_class !== null
                ? $this->name_in_class
                : (string)$this->function->name;

            return ($context_self ?: $this->source->getFQCLN()) . '::' . $function_name;
        }

        if ($this->function instanceof Function_) {
            $namespace = $this->source->getNamespace();

            return ($namespace ? $namespace . '\\' : '') . (string) $this->function->name;
        }

        if (!$this instanceof ClosureAnalyzer) {
            throw new UnexpectedValueException('This is weird');
        }

        return $this->getPropertyHookId() ?? $this->getClosureId();
    }

    /**
     * Whether the body may give the parameter another value than the argument: by assigning,
     * incrementing or unsetting it, iterating into it, or capturing it by reference. A call taking it
     * by reference counts once its analysis got to it.
     */
    public function isParamReassigned(string $param_name): bool
    {
        $this->findAssignments();

        return isset($this->reassigned_params[$param_name])
            || isset($this->foreach_values[$param_name])
            || isset($this->vars_passed_by_reference[$param_name]);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function markPassedByReference(string $var_name): void
    {
        $this->vars_passed_by_reference[$var_name] = true;
    }

    /**
     * What a variable of the body holds an element of, if it is only ever assigned as the value
     * variable of one foreach loop (`foreach ($fs as $f)`).
     */
    public function getForeachSource(string $var_name): ?PhpParser\Node\Expr
    {
        $this->findAssignments();

        $sources = $this->foreach_values[$var_name] ?? [];

        return count($sources) === 1 && !isset($this->reassigned_params[$var_name]) ? $sources[0] : null;
    }

    public function isDocblockReturnTypeRejected(FunctionLikeStorage $storage, ?string $self_class): bool
    {
        return $this->docblock_return_type_rejected[$self_class ?? '']
            ??= ReturnTypeAnalyzer::isDocblockReturnTypeRejected(
                $this->codebase,
                $storage,
                $self_class,
                $this instanceof ClosureAnalyzer,
            );
    }

    /**
     * The types of a parameter as written in the docblock (every `@param`, `@psalm-param` and
     * `@phpstan-param` of it), or its native type if it has none there.
     *
     * @return list<string>
     */
    public function getParamTypeStrings(string $param_name): array
    {
        if ($this->param_type_strings === null) {
            $this->param_type_strings = [];

            $doc_comment = $this->function->getDocComment();

            if ($doc_comment !== null) {
                $parsed_docblock = DocComment::parsePreservingLength($doc_comment, true);

                foreach (['psalm-param', 'phpstan-param', 'param'] as $tag) {
                    foreach ($parsed_docblock->tags[$tag] ?? [] as $param_block) {
                        try {
                            $doc_parts = CommentAnalyzer::splitDocLine($param_block);
                        } catch (DocblockParseException) {
                            continue;
                        }

                        if (isset($doc_parts[1])
                            && preg_match('/^(?:\.\.\.)?&?\$(\w+)/', $doc_parts[1], $matches)
                            && isset($matches[1])
                        ) {
                            $this->param_type_strings[$matches[1]][] = $doc_parts[0];
                        }
                    }
                }
            }

            foreach ($this->function->getParams() as $param) {
                if ($param->var instanceof PhpParser\Node\Expr\Variable
                    && is_string($param->var->name)
                    && !isset($this->param_type_strings[$param->var->name])
                    && $param->type !== null
                    && ($native_type = PurityWildcardPaths::getNativeTypeString($param->type)) !== null
                ) {
                    $this->param_type_strings[$param->var->name] = [$native_type];
                }
            }
        }

        return $this->param_type_strings[$param_name] ?? [];
    }

    private function findAssignments(): void
    {
        if ($this->reassigned_params !== null) {
            return;
        }

        $this->reassigned_params = [];
        $this->foreach_values = [];

        $finder = new NodeFinder();

        $targets = [];

        foreach ($finder->find(
            $this->function->getStmts() ?? [],
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Expr\Assign
                || $node instanceof PhpParser\Node\Expr\AssignRef
                || $node instanceof PhpParser\Node\Expr\AssignOp
                || $node instanceof PhpParser\Node\Stmt\Foreach_
                || $node instanceof PhpParser\Node\Stmt\Unset_
                || $node instanceof PhpParser\Node\Expr\PreInc
                || $node instanceof PhpParser\Node\Expr\PreDec
                || $node instanceof PhpParser\Node\Expr\PostInc
                || $node instanceof PhpParser\Node\Expr\PostDec
                || ($node instanceof PhpParser\Node\ClosureUse && $node->byRef),
        ) as $node) {
            if ($node instanceof PhpParser\Node\Stmt\Foreach_) {
                if ($node->valueVar instanceof PhpParser\Node\Expr\Variable
                    && is_string($node->valueVar->name)
                    && !$node->byRef
                ) {
                    $this->foreach_values[$node->valueVar->name][] = $node->expr;
                } else {
                    // by reference, the loop may also change what it iterates over
                    $targets[] = $node->valueVar;

                    if ($node->byRef) {
                        $targets[] = $node->expr;
                    }
                }

                if ($node->keyVar !== null) {
                    $targets[] = $node->keyVar;
                }
            } elseif ($node instanceof PhpParser\Node\Stmt\Unset_) {
                $targets = [...$targets, ...$node->vars];
            } elseif ($node instanceof PhpParser\Node\Expr\Assign
                || $node instanceof PhpParser\Node\Expr\AssignRef
                || $node instanceof PhpParser\Node\Expr\AssignOp
                || $node instanceof PhpParser\Node\Expr\PreInc
                || $node instanceof PhpParser\Node\Expr\PreDec
                || $node instanceof PhpParser\Node\Expr\PostInc
                || $node instanceof PhpParser\Node\Expr\PostDec
                || $node instanceof PhpParser\Node\ClosureUse
            ) {
                $targets[] = $node->var;

                // writing the reference writes the variable it refers into, not the keys it names
                if ($node instanceof PhpParser\Node\Expr\AssignRef) {
                    $targets[] = $node->expr;
                }
            }
        }

        foreach ($targets as $target) {
            $this->markWrittenVariables($target);
        }
    }

    /**
     * Writing into an offset or a property changes the variable they are of, not the ones naming them
     * (`$a[$k] = 1` doesn't change `$k`)
     */
    private function markWrittenVariables(PhpParser\Node\Expr $target): void
    {
        while ($target instanceof PhpParser\Node\Expr\ArrayDimFetch
            || $target instanceof PhpParser\Node\Expr\PropertyFetch
        ) {
            $target = $target->var;
        }

        if ($target instanceof PhpParser\Node\Expr\List_ || $target instanceof PhpParser\Node\Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->markWrittenVariables($item->value);
                }
            }

            return;
        }

        if ($target instanceof PhpParser\Node\Expr\Variable && is_string($target->name)) {
            $this->reassigned_params[$target->name] = true;

            return;
        }

        // `$$name = ...` or `$class::$property = ...`
        foreach ((new NodeFinder())->findInstanceOf($target, PhpParser\Node\Expr\Variable::class) as $variable) {
            if (is_string($variable->name)) {
                $this->reassigned_params[$variable->name] = true;
            }
        }
    }

    /**
     * The storage this analyzer was created with (the one of the function-like being analysed).
     *
     * @psalm-mutation-free
     */
    public function getStorage(): FunctionLikeStorage
    {
        return $this->storage;
    }

    /**
     * The node of the function-like being analysed
     *
     * @return TFunction
     * @psalm-mutation-free
     */
    public function getFunctionLikeNode(): Closure|Function_|ClassMethod|ArrowFunction
    {
        return $this->function;
    }

    /**
     * A purity made of capabilities and purity templates, where no capabilities (`pure`) are left
     * out of a union with templates: `P|pure` is just `P`.
     *
     * @param CapabilitySet $capabilities
     * @param array<string, TTemplateParam> $templates
     * @psalm-pure
     */
    private static function getClosurePurity(int $capabilities, array $templates): Union
    {
        if ($capabilities === Capabilities::NONE && $templates !== []) {
            return new Union(array_values($templates));
        }

        return new Union([new TCapabilities($capabilities), ...array_values($templates)]);
    }

    public function getFunctionLikeStorage(?StatementsAnalyzer $statements_analyzer = null): FunctionLikeStorage
    {
        if ($this instanceof MethodAnalyzer) {
            return $this->storage;
        }

        if ($this instanceof FunctionAnalyzer) {
            $function_id = $this->getFunctionId();
        } elseif ($this instanceof ClosureAnalyzer) {
            $function_id = $this->getClosureId();
        } else {
            throw new UnexpectedValueException('This is weird');
        }

        return $this->codebase->functions->getStorage($statements_analyzer, $function_id);
    }

    /**
     * @return non-empty-string
     * @psalm-capabilities read-props
     */
    public function getId(): string
    {
        if ($this instanceof MethodAnalyzer) {
            return (string) $this->getMethodId();
        }

        if ($this instanceof FunctionAnalyzer) {
            return $this->getFunctionId();
        }

        if ($this instanceof ClosureAnalyzer) {
            return $this->getClosureId();
        }

        throw new UnexpectedValueException('This is weird');
    }

    /**
     * The lower bounds of the class purity templates the method inherits its purity from: it
     * declares them as its own capabilities (see FunctionLikeDocblockScanner::applyPurityTemplateLowerBounds)
     * and its callers pay them anyway, so no stricter annotation can be suggested without them.
     *
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    private function getPurityTemplateLowerBounds(Codebase $codebase, FunctionLikeStorage $storage): int
    {
        if (!$storage instanceof MethodStorage
            || $storage->defining_fqcln === null
            || $storage->purity_from_templates === []
        ) {
            return Capabilities::NONE;
        }

        $lower_bounds = $codebase->classlike_storage_provider->get($storage->defining_fqcln)->template_lower_bounds;
        $capabilities = Capabilities::NONE;

        foreach ($storage->purity_from_templates as $purity_template) {
            if (isset($lower_bounds[$purity_template]) && !isset($storage->template_types[$purity_template])) {
                $capabilities |= $lower_bounds[$purity_template];
            }
        }

        return $capabilities;
    }

    /**
     * The graph node used to resolve the mutation level of this function-like.
     *
     * @psalm-mutation-free
     */
    public function getMutationNodeId(): ?string
    {
        return CodeUseGraph::functionLikeNodeForStorage($this->storage);
    }

    /**
     * @psalm-mutation-free
     * @return array<string, array<string, Union>>|null
     */
    #[Override]
    public function getTemplateTypeMap(): ?array
    {
        if ($this->source instanceof ClassLikeAnalyzer) {
            return ($this->source->getTemplateTypeMap() ?: [])
                + ($this->storage->template_types ?: []);
        }

        return $this->storage->template_types;
    }

    #[Override]
    public function isStatic(): bool
    {
        return $this->is_static;
    }

    /**
     * @psalm-mutation-free
     */
    public function isArrowFunction(): bool
    {
        return $this->function instanceof ArrowFunction;
    }

    #[Override]
    public function getCodebase(): Codebase
    {
        return $this->codebase;
    }

    /**
     * @psalm-capabilities write-globals
     */
    public static function clearCache(): void
    {
        self::$no_effects_hashes = [];
    }

    public function getLocalReturnType(Union $storage_return_type, bool $final = false, ?string $self = null): Union
    {
        if ($this->local_return_type) {
            return $this->local_return_type;
        }

        $self ??= $this->getFQCLN();

        $this->local_return_type = TypeExpander::expandUnion(
            $this->codebase,
            $storage_return_type,
            $self,
            $self,
            $this->getParentFQCLN(),
            true,
            true,
            $final,
        );

        return $this->local_return_type;
    }

    /**
     * @return array{
     *        MethodIdentifier|null,
     *        MethodIdentifier|null,
     *        ClassLikeStorage|null,
     *        ?string,
     *        ?string,
     *        array<string, MethodIdentifier>
     * }|null
     */
    private function getFunctionInformation(
        Context $context,
        Codebase $codebase,
        NodeDataProvider $type_provider,
        FunctionLikeStorage $storage,
        bool $add_mutations,
    ): ?array {
        $real_method_id = null;
        $method_id = null;

        $cased_method_id = null;
        $hash = null;
        $appearing_class_storage = null;
        $overridden_method_ids = [];

        if ($this instanceof MethodAnalyzer) {
            if (!$storage instanceof MethodStorage) {
                throw new UnexpectedValueException('$storage must be MethodStorage');
            }

            $real_method_id = $this->getMethodId();

            $method_id = $this->getMethodId($context->self);

            $classlike_storage_provider = $codebase->classlike_storage_provider;

            $fq_class_name = (string)$context->self;
            $appearing_class_storage = $classlike_storage_provider->get($fq_class_name);

            if ($add_mutations) {
                if (!$context->collect_initializations) {
                    $hash = hash('xxh3', (string) $real_method_id . '::' . $context->getScopeSummary());

                    // if we know that the function has no effects on vars, we don't bother rechecking
                    if (isset(self::$no_effects_hashes[$hash])) {
                        return null;
                    }
                }
            } elseif ($context->self !== null) {
                $this_object_type = ClassAnalyzer::getThisObjectType(
                    $appearing_class_storage,
                    $context->self,
                    !$storage->final,
                );

                $props = [];
                if ($storage->isMutationFree()
                    && !$storage->mutation_free_assumed
                ) {
                    $props = ['reference_free' => true];
                    if ($this->function->name->name !== '__construct') {
                        $props['allow_mutations'] = false;
                    }
                }

                if ($codebase->taint_flow_graph
                    && $storage->specialize_call
                    && $storage->location
                ) {
                    $new_parent_node = DataFlowNode::getForAssignment(
                        '$this in ' . (string) $method_id,
                        $storage->location,
                    );

                    $codebase->taint_flow_graph->addNode($new_parent_node);
                    $props['parent_nodes'] = [$new_parent_node->id => $new_parent_node];
                }

                if ($this->storage instanceof MethodStorage && $this->storage->if_this_is_type) {
                    $if_this_is_type = TypeExpander::expandUnion(
                        $codebase,
                        $this->storage->if_this_is_type,
                        $context->self,
                        $context->self,
                        $this->getParentFQCLN(),
                    );

                    $template_result = new TemplateResult($this->getTemplateTypeMap() ?? [], []);

                    TemplateStandinTypeReplacer::fillTemplateResult(
                        new Union([$this_object_type]),
                        $template_result,
                        $codebase,
                        null,
                        $if_this_is_type,
                    );

                    foreach ($context->vars_in_scope as $var_name => &$var_type) {
                        if (str_starts_with($var_name, '$this->')) {
                            $var_type = TemplateInferredTypeReplacer::replace($var_type, $template_result, $codebase);
                        }
                    }

                    // still the late static `$this`, narrowed
                    $this_types = [];
                    foreach ($if_this_is_type->getAtomicTypes() as $this_type) {
                        $this_types[] = $this_type instanceof TNamedObject
                            ? $this_type->setIsStatic(!$storage->final, true)
                            : $this_type;
                    }

                    $context->vars_in_scope['$this'] = $if_this_is_type
                        ->setTypes($this_types)
                        ->setProperties($props);
                } else {
                    $context->vars_in_scope['$this'] = new Union([$this_object_type], $props);
                }

                $context->vars_possibly_in_scope['$this'] = true;
            }

            if ($appearing_class_storage->has_visitor_issues) {
                return null;
            }

            $cased_method_id = $fq_class_name . '::' . ($this->name_in_class ?? $storage->cased_name);

            $overridden_method_ids = $codebase->methods->getOverriddenMethodIds($method_id);

            $codeLocation = new CodeLocation(
                $this,
                $this->function,
                null,
                true,
            );

            $has_override_attribute = array_any(
                $storage->attributes,
                static fn(AttributeStorage $attribute): bool => $attribute->fq_class_name === 'Override',
            );

            if ($has_override_attribute
                && (!$overridden_method_ids || $storage->cased_name === '__construct')
            ) {
                IssueBuffer::maybeAdd(
                    new InvalidOverride(
                        'Method ' . $storage->cased_name . ' does not match any parent method',
                        $codeLocation,
                    ),
                    $this->getSuppressedIssues(),
                );
            }

            if (!$has_override_attribute
                && $codebase->config->ensure_override_attribute
                && $overridden_method_ids
                && ($storage->defining_fqcln === null
                    || !$codebase->classlike_storage_provider->get($storage->defining_fqcln)->is_trait
                ) && $storage->cased_name !== '__construct'
                && ($storage->cased_name !== '__toString'
                    || isset($appearing_class_storage->direct_class_interfaces['stringable']))
            ) {
                IssueBuffer::maybeAdd(
                    new MissingOverrideAttribute(
                        'Method ' . $cased_method_id . ' should have the "Override" attribute',
                        $codeLocation,
                    ),
                    $this->getSuppressedIssues(),
                    true,
                );

                if ($storage->stmt_location !== null
                    && $codebase->shouldFixIssueType(
                        'MissingOverrideAttribute',
                        $this->getFilePath(),
                        $this->getSuppressedIssues(),
                    )
                ) {
                    $idx = $storage->stmt_location->getSelectionBounds()[0];
                    FileManipulationBuffer::add($storage->stmt_location->file_path, [
                        new FileManipulation($idx, $idx, "#[\\Override]\n", true),
                    ]);
                }
            }

            if (!$context->collect_initializations) {
                $this->compareWithOverriddenMethods(
                    $codebase,
                    $storage,
                    $method_id,
                    $real_method_id,
                    $codeLocation,
                    count($overridden_method_ids) === 1 ? $this->function : null,
                );

                // the body of a trait method is analysed once, under one of the names the class gives it
                foreach (self::getOtherNamesOfTraitMethod($codebase, $method_id, $real_method_id) as $alias_id) {
                    $this->compareWithOverriddenMethods($codebase, $storage, $alias_id, $real_method_id, $codeLocation);
                }

                $this->compareWithParentPseudoMethod(
                    $codebase,
                    $storage,
                    $classlike_storage_provider->get($fq_class_name),
                    $codeLocation,
                );
            }

            MethodAnalyzer::checkMethodSignatureMustOmitReturnType(
                $storage,
                $codeLocation,
                $this->getSuppressedIssues(),
                StatementsProvider::getPhpVersionIdOfFile($codebase, $this->getFilePath()),
            );
            MethodAnalyzer::checkDeprecatedMagicMethodSignature($storage, $codeLocation, $this->getSuppressedIssues());
            MethodAnalyzer::checkSoftDeprecatedMagicMethod(
                $storage,
                $appearing_class_storage,
                $codeLocation,
                $this->getSuppressedIssues(),
            );

            if ($appearing_class_storage->is_enum) {
                MethodAnalyzer::checkForbiddenEnumMethod(
                    $storage,
                    $appearing_class_storage,
                    $codebase->analysis_php_version_id,
                    $this->getSuppressedIssues(),
                );
            }

            if (!$context->calling_method_id || !$context->collect_initializations) {
                $context->calling_method_id = strtolower((string)$method_id);
            }
        } elseif ($this instanceof FunctionAnalyzer) {
            $function_name = $this->function->name->name;

            $name_message = PhpDeprecations::getFunctionNameMessage($function_name);

            if ($name_message !== null) {
                IssueBuffer::maybeAdd(
                    new ReservedWord($name_message, new CodeLocation($this, $this->function->name), $function_name),
                    $this->getSuppressedIssues(),
                );
            }
            $cased_method_id = $this->getCorrectlyCasedMethodId();
            $context->calling_function_id = strtolower($cased_method_id);
        } elseif ($this instanceof ClosureAnalyzer) {
            if ($storage->return_type) {
                $closure_return_type = TypeExpander::expandUnion(
                    $codebase,
                    $storage->return_type,
                    $context->self,
                    $context->self,
                    $this->getParentFQCLN(),
                );
            } else {
                $closure_return_type = Type::getMixed();
            }

            // `self` in the signature is the class the closure is written in (the using class, in a trait), wherever
            // the closure is called from, and in a trait `static` (that a call there leaves in the types it gives the
            // parameters, see CallAnalyzer::isStaticOfTraitUser()) the class of its `$this`
            $closure_params = [];
            $static_class = $context->self !== null && CallAnalyzer::isInTrait($this) ? $context->self : null;
            $static_is_final = $static_class !== null
                && $codebase->classlike_storage_provider->has($static_class)
                && $codebase->classlike_storage_provider->get($static_class)->final;

            foreach ($storage->params as $param) {
                // the next analysis of the closure, e.g. in the next pass of a loop, infers the types of the
                // parameters in the storage again, which must not change the type given here
                $param = clone $param;
                $closure_params[] = $param->type
                    ? $param->setType(TypeExpander::expandUnion(
                        $codebase,
                        $param->type,
                        $context->self,
                        $static_class,
                        $this->getParentFQCLN(),
                        final: $static_is_final,
                    ))
                    : $param;
            }

            // a closure type has no templates: those generated for the parameters that conditional types are about
            $generated_templates = array_filter(
                $storage->template_types ?? [],
                static fn(string $template_name): bool => str_starts_with($template_name, 'TGeneratedFromParam'),
                ARRAY_FILTER_USE_KEY,
            );

            if ($generated_templates !== []) {
                $template_result = new TemplateResult([], $generated_templates);
                $closure_return_type = TemplateInferredTypeReplacer::replace(
                    $closure_return_type,
                    $template_result,
                    $codebase,
                );
                $closure_params = array_map(
                    static fn(FunctionLikeParameter $param): FunctionLikeParameter => $param->type !== null
                        ? $param->setType(
                            TemplateInferredTypeReplacer::replace($param->type, $template_result, $codebase),
                        )
                        : $param,
                    $closure_params,
                );
            }

            $byref_uses = $storage instanceof FunctionStorage ? $storage->byref_uses : [];

            $closure_type = CallableTemplates::bind($this->codebase, new TClosure(
                $closure_params,
                $closure_return_type,
                $storage->capabilities,
                $byref_uses,
                callable_id: $this->getClosureId(),
                byref_use_scopes: ClosureAnalyzer::getByRefUseScopes($this->source, $byref_uses),
            ), $storage);
            $this->closure_type = $closure_type;

            $type_provider->setType(
                $this->function,
                new Union([
                    $closure_type,
                ], ['reference_free' => true]),
            );
        } else {
            throw new UnexpectedValueException('Impossible');
        }

        return [
            $real_method_id,
            $method_id,
            $appearing_class_storage,
            $hash,
            $cased_method_id,
            $overridden_method_ids,
        ];
    }

    /**
     * The type of a variable captured by reference after the closure, from its type at the end of the body and at
     * each return: the closure leaves through its returns, so where it also has no end, nothing else is possible
     *
     * @param list<Union> $types_at_return
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function combineByRefPathTypes(?Union $end_type, array $types_at_return, Codebase $codebase): Union
    {
        if ($types_at_return === []) {
            return $end_type ?? Type::getMixed();
        }

        $path_types = $end_type !== null ? [$end_type, ...$types_at_return] : $types_at_return;

        // a path on which the closure left the variable as it was (mixed in the closure) makes it mixed
        foreach ($path_types as $path_type) {
            if ($path_type->isMixed()) {
                return Type::getMixed();
            }
        }

        return Type::combineUnionTypeArray($path_types, $codebase);
    }

    /**
     * The abstract constructor that binds every constructor below it, even when a parent implements it,
     * unless an interface declares it first: ClassAnalyzer compares with that one
     *
     * @psalm-capabilities read-props
     * @return array<string, MethodIdentifier>
     */
    private static function getFirstAbstractConstructor(Codebase $codebase, string $fq_class_name): array
    {
        $constructor_id = null;
        $interfaces = [];

        // the closest parent comes first
        foreach ($codebase->classlike_storage_provider->get($fq_class_name)->parent_classes as $parent_class) {
            if (!$codebase->classlike_storage_provider->has($parent_class)) {
                continue;
            }

            $parent_storage = $codebase->classlike_storage_provider->get($parent_class);
            $parent_constructor_id = $parent_storage->declaring_method_ids['__construct'] ?? null;

            if ($parent_constructor_id !== null && $codebase->methods->getStorage($parent_constructor_id)->abstract) {
                $constructor_id = $parent_constructor_id;
                $interfaces = $parent_storage->class_implements;
            }
        }

        if ($constructor_id === null) {
            return [];
        }

        foreach ($interfaces as $interface) {
            if ($codebase->classlike_storage_provider->has($interface)
                && isset($codebase->classlike_storage_provider->get($interface)->methods['__construct'])
            ) {
                return [];
            }
        }

        return [$constructor_id->fq_class_name => $constructor_id];
    }

    /**
     * Compares the method, as the one the class has under the name of $method_id, with those of that name it overrides
     *
     * @param MethodIdentifier $real_method_id The method of the class or trait declaring it
     */
    private function compareWithOverriddenMethods(
        Codebase $codebase,
        MethodStorage $storage,
        MethodIdentifier $method_id,
        MethodIdentifier $real_method_id,
        CodeLocation $code_location,
        ?ClassMethod $stmt = null,
    ): void {
        $classlike_storage_provider = $codebase->classlike_storage_provider;
        $overridden_method_ids = $codebase->methods->getOverriddenMethodIds($method_id);

        if ($method_id->method_name === '__construct') {
            $overridden_method_ids += self::getFirstAbstractConstructor($codebase, $method_id->fq_class_name);
        }

        foreach ($overridden_method_ids as $overridden_method_id) {
            $parent_method_storage = $codebase->methods->getStorage($overridden_method_id);
            $parent_storage = $classlike_storage_provider->get($overridden_method_id->fq_class_name);

            if ($method_id->method_name === '__construct'
                && !$parent_storage->preserve_constructor_signature
                && !$parent_method_storage->abstract
                && !$parent_method_storage->final
            ) {
                continue;
            }

            $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id) ?? $method_id;
            $appearing_class_storage = $classlike_storage_provider->get($appearing_method_id->fq_class_name);

            // we've already checked this in the class checker
            if (isset($appearing_class_storage->class_implements[strtolower($overridden_method_id->fq_class_name)])) {
                continue;
            }

            MethodComparator::compare(
                $codebase,
                $stmt,
                $classlike_storage_provider->get($real_method_id->fq_class_name),
                $parent_storage,
                $storage,
                $parent_method_storage,
                $method_id->fq_class_name,
                $appearing_class_storage->trait_visibility_map[$appearing_method_id->method_name]
                    ?? $storage->visibility,
                $code_location,
                $storage->suppressed_issues,
            );
        }
    }

    /**
     * The names, other than the one of $method_id, the class has the trait method $trait_method_id under and overrides
     * a method with
     *
     * @return list<MethodIdentifier>
     * @psalm-capabilities read-props
     */
    private static function getOtherNamesOfTraitMethod(
        Codebase $codebase,
        MethodIdentifier $method_id,
        MethodIdentifier $trait_method_id,
    ): array {
        if (!$codebase->classlike_storage_provider->get($trait_method_id->fq_class_name)->is_trait) {
            return [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);
        $names = [];

        foreach ($class_storage->overridden_method_ids as $method_name_lc => $_) {
            $declaring_method_id = $class_storage->declaring_method_ids[$method_name_lc] ?? null;

            if ($method_name_lc !== $method_id->method_name
                && $declaring_method_id?->method_name === $trait_method_id->method_name
                && strtolower($declaring_method_id->fq_class_name) === strtolower($trait_method_id->fq_class_name)
                && self::hasMethodOfItsOwn($class_storage, $method_name_lc)
            ) {
                $names[] = new MethodIdentifier($class_storage->name, $method_name_lc);
            }
        }

        return $names;
    }

    /**
     * Whether the class has the method by itself or from a trait it uses, not from its parent
     *
     * @param lowercase-string $method_name_lc
     * @psalm-mutation-free
     */
    private static function hasMethodOfItsOwn(ClassLikeStorage $class_storage, string $method_name_lc): bool
    {
        $appearing_method_id = $class_storage->appearing_method_ids[$method_name_lc] ?? null;

        return $appearing_method_id !== null
            && strtolower($appearing_method_id->fq_class_name) === strtolower($class_storage->name);
    }

    /**
     * A public method of a class overrides the `@method` of that name its parent has, which describes what the
     * parent's `__call` or `__callStatic` takes and gives: it is compared with it as with a method the parent declares
     */
    private function compareWithParentPseudoMethod(
        Codebase $codebase,
        MethodStorage $storage,
        ClassLikeStorage $class_storage,
        CodeLocation $code_location,
    ): void {
        $method_name = strtolower($this->name_in_class ?? $storage->cased_name ?? '');
        $parent_storage = $class_storage->parent_class !== null
            ? $codebase->classlikes->getStorageFor($class_storage->parent_class)
            : null;

        if ($parent_storage === null
            || ($class_storage->trait_visibility_map[$method_name] ?? $storage->visibility)
                !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
        ) {
            return;
        }

        [$pseudo_methods, $declaring_pseudo_method_ids] = $storage->is_static
            ? [$parent_storage->pseudo_static_methods, $parent_storage->declaring_pseudo_static_method_ids]
            : [$parent_storage->pseudo_methods, $parent_storage->declaring_pseudo_method_ids];

        // without the magic method, the `@method` describes no call the parent takes
        if (!isset($pseudo_methods[$method_name])
            || !isset($parent_storage->declaring_method_ids[$storage->is_static ? '__callstatic' : '__call'])
        ) {
            return;
        }

        MethodComparator::compare(
            $codebase,
            $this->function instanceof ClassMethod ? $this->function : null,
            $class_storage,
            $codebase->classlike_storage_provider->get(
                ($declaring_pseudo_method_ids[$method_name] ?? null)->fq_class_name ?? $parent_storage->name,
            ),
            $storage,
            $pseudo_methods[$method_name],
            $class_storage->name,
            ClassLikeAnalyzer::VISIBILITY_PUBLIC,
            $code_location,
            $storage->suppressed_issues,
            // a `@method` is neither abstract nor final
            false,
            // a `@method` has no native signature
            false,
        );
    }

    /**
     * @return array<int,CodeLocation>
     * @psalm-capabilities read-props
     */
    private function detectUnusedParameters(
        StatementsAnalyzer $statements_analyzer,
        FunctionLikeStorage $storage,
        Context $context,
    ): array {
        $codebase = $statements_analyzer->codebase;

        $unused_params = [];

        foreach ($statements_analyzer->getUnusedVarLocations() as [$var_name, $original_location]) {
            $position = $storage->getParamOffset(substr($var_name, 1));

            if ($position === null) {
                continue;
            }

            if ($this->isIgnoredForUnusedParam($var_name)) {
                continue;
            }

            if ($storage->params[$position]->promoted_property) {
                continue;
            }

            $did_match_param = false;

            foreach ($this->function->params as $param) {
                if ($param->var->getAttribute('endFilePos') === $original_location->raw_file_end) {
                    $did_match_param = true;
                    break;
                }
            }

            if (!$did_match_param) {
                continue;
            }

            $assignment_node = DataFlowNode::getForAssignment($var_name, $original_location);

            if ($statements_analyzer->variable_use_graph?->isVariableUsed($assignment_node)) {
                continue;
            }

            if (!$storage instanceof MethodStorage
                || !$storage->cased_name
                || $storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
            ) {
                $unused_params[$position] = $original_location;
                continue;
            }

            $fq_class_name = (string)$context->self;

            $class_storage = $codebase->classlike_storage_provider->get($fq_class_name);

            $method_name_lc = strtolower($storage->cased_name);

            // PHP requires these magic methods to take exactly the parameters they declare
            if ($storage->abstract || in_array($method_name_lc, self::MAGIC_METHODS_WITH_REQUIRED_PARAMS, true)) {
                continue;
            }

            if (isset($class_storage->overridden_method_ids[$method_name_lc])) {
                $parent_method_id = end($class_storage->overridden_method_ids[$method_name_lc]);

                if ($parent_method_id) {
                    $parent_method_storage = $codebase->methods->getStorage($parent_method_id);

                    // if the parent method has a param at that position and isn't abstract
                    if (!$parent_method_storage->abstract
                        && isset($parent_method_storage->params[$position])
                    ) {
                        continue;
                    }
                }
            }

            $unused_params[$position] = $original_location;
        }

        return $unused_params;
    }

    /**
     * @psalm-pure
     */
    private function isIgnoredForUnusedParam(string $var_name): bool
    {
        return str_starts_with($var_name, '$_') || (str_starts_with($var_name, '$unused') && $var_name !== '$unused');
    }
}
