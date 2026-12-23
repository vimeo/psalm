<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Fetch;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClosureAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\NativeClassTaintAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\Statements\GlobalAnalyzer;
use Psalm\Internal\Analyzer\Statements\UnsetAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Issue\DeprecatedSyntax;
use Psalm\Issue\ImpureGlobalVariable;
use Psalm\Issue\ImpureVariable;
use Psalm\Issue\InvalidScope;
use Psalm\Issue\PossiblyUndefinedGlobalVariable;
use Psalm\Issue\PossiblyUndefinedVariable;
use Psalm\Issue\UndefinedGlobalVariable;
use Psalm\Issue\UndefinedVariable;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Union;

use function in_array;
use function is_string;

/**
 * @internal
 */
final class VariableFetchAnalyzer
{
    /** Declares the aliases of the recursive types of PHP (see stubs/RecursiveTypes.phpstub) */
    public const RECURSIVE_TYPES = 'Psalm\RecursiveTypes';

    private const SUPER_GLOBALS = [
        '$GLOBALS' => true,
        '$_SERVER' => true,
        '$_GET' => true,
        '$_POST' => true,
        '$_FILES' => true,
        '$_COOKIE' => true,
        '$_SESSION' => true,
        '$_REQUEST' => true,
        '$_ENV' => true,
        '$http_response_header' => true,
    ];

    /**
     * @param bool $array_assignment whether an item of the variable is being written
     * @param bool $assigned_to_reference This is set to true when the expression being analyzed
     *                                    here is being assigned to another variable by reference.
     */
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        Context $context,
        bool $array_assignment = false,
        bool $assigned_to_reference = false,
    ): bool {
        if ($stmt->name === 'this') {
            return self::analyzeThis($statements_analyzer, $stmt, $context);
        }

        if (!is_string($stmt->name)) {
            return self::analyzeVariableVariable($statements_analyzer, $stmt, $stmt->name, $context);
        }

        $var_name = '$' . $stmt->name;

        if (self::isSuperGlobal($var_name)) {
            self::analyzeSuperGlobal($statements_analyzer, $stmt, $var_name, $context, $array_assignment);
        } elseif ($context->hasVariable($var_name)) {
            self::analyzeVariableInScope(
                $statements_analyzer,
                $stmt,
                $var_name,
                $context,
                $array_assignment,
                $assigned_to_reference,
            );
        } elseif (!$context->check_variables) {
            // extract() or the including scope may have defined it
            $type = self::getUndefinedType($statements_analyzer, $stmt, $var_name, $context);
            $context->vars_in_scope[$var_name] = $type;
            $context->vars_possibly_in_scope[$var_name] = true;
            $statements_analyzer->node_data->setType($stmt, $type);
        } elseif (isset($context->vars_possibly_in_scope[$var_name])
            && ($first_appearance = $statements_analyzer->getFirstAppearance($var_name))
        ) {
            if (!$context->inside_isset && !$context->inside_unset) {
                self::analyzePossiblyUndefinedVariable(
                    $statements_analyzer,
                    $stmt,
                    $var_name,
                    $context,
                    $first_appearance,
                );
            }
        } elseif ($array_assignment || $assigned_to_reference) {
            self::createVariable($statements_analyzer, $stmt, $var_name, $context, $assigned_to_reference);
        } elseif (!$context->inside_isset || $statements_analyzer->getSource() instanceof FunctionLikeAnalyzer) {
            self::analyzeUndefinedVariable($statements_analyzer, $stmt, $var_name, $context);
        }

        return true;
    }

    private static function analyzeThis(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        Context $context,
    ): bool {
        if ($statements_analyzer->isStatic()) {
            return !IssueBuffer::acceptsOrRecords(
                new InvalidScope(
                    'Invalid reference to $this in a static context',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            ) || $context->inside_isset;
        }

        if (!isset($context->vars_in_scope['$this'])) {
            if (IssueBuffer::acceptsOrRecords(
                new InvalidScope(
                    'Invalid reference to $this in a non-class context',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            )) {
                // `isset($this)` is a bool whatever the scope is
                return $context->inside_isset;
            }

            $context->vars_in_scope['$this'] = Type::getMixed();
            $context->vars_possibly_in_scope['$this'] = true;

            return true;
        }

        $this_type = $context->vars_in_scope['$this'];
        $statements_analyzer->node_data->setType(
            $stmt,
            self::addSharedContainerNodes($statements_analyzer, $stmt, $this_type),
        );

        if ($statements_analyzer->codebase->store_node_types && !$context->collect_initializations) {
            $statements_analyzer->codebase->analyzer->addNodeType(
                $statements_analyzer->getFilePath(),
                $stmt,
                $this_type->getId(),
            );
        }

        // using `$this` needs a capability over its properties: reading or writing them
        $statements_analyzer->signalMutation(
            ($context->capabilities & Capabilities::WRITE_THIS_PROPS) !== 0
                ? Capabilities::NONE
                : Capabilities::READ_PROPS,
            $context,
            '$this',
            ImpureVariable::class,
            $stmt,
            Capabilities::READ_PROPS,
        );

        return true;
    }

    /**
     * `$$name` and `${expression}`
     */
    private static function analyzeVariableVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        PhpParser\Node\Expr $name,
        Context $context,
    ): bool {
        $statements_analyzer->signalMutation(
            Capabilities::READ_PROPS,
            $context,
            'unknown variable',
            ImpureVariable::class,
            $stmt,
        );

        $was_inside_general_use = $context->inside_general_use;
        $context->inside_general_use = true;
        // the name is read even in an isset() or an unset()
        $was_inside_isset = $context->inside_isset;
        $context->inside_isset = false;
        $was_inside_unset = $context->inside_unset;
        $context->inside_unset = false;
        $expr_result = ExpressionAnalyzer::analyze($statements_analyzer, $name, $context);
        $context->inside_unset = $was_inside_unset;
        $context->inside_isset = $was_inside_isset;
        $context->inside_general_use = $was_inside_general_use;

        // any variable assigned so far may be the one fetched
        $statements_analyzer->markVariablesInScopeUsed($context);

        if (!$context->check_variables) {
            $statements_analyzer->node_data->setType($stmt, Type::getMixed());
        }

        return $expr_result;
    }

    /**
     * A superglobal is always defined, and what it holds is tainted whether the other variables are known or not
     */
    private static function analyzeSuperGlobal(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
        bool $array_assignment,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if ($var_name === '$http_response_header') {
            IssueBuffer::maybeAdd(
                new DeprecatedSyntax(
                    PhpDeprecations::getDeprecatedSinceMessage(
                        'The $http_response_header variable',
                        8_05_00,
                        'http_get_last_response_headers()',
                    ),
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $statements_analyzer->signalMutation(
            Capabilities::READ_GLOBALS,
            $context,
            "superglobal $var_name",
            ImpureGlobalVariable::class,
            $stmt,
        );

        $type = $context->vars_in_scope[$var_name] ?? null;

        if ($type === null) {
            $type = self::getGlobalType($var_name, $codebase->analysis_php_version_id);
        } elseif ($type->possibly_undefined) {
            // assigned on some paths only: the others leave it the type it has by default
            $type = Type::combineUnionTypes(
                $type->setPossiblyUndefined(false),
                self::getGlobalType($var_name, $codebase->analysis_php_version_id),
                $codebase,
            );
        }

        $type = self::taintVariable($statements_analyzer, $context, $var_name, $type, $stmt);

        $context->vars_in_scope[$var_name] = $type;
        $context->vars_possibly_in_scope[$var_name] = true;

        $read_type = self::taintGlobals($statements_analyzer, $var_name, $type, $array_assignment);

        // the value that is read is defined (an isset() asks about it)
        if (!$context->inside_isset && self::isReadAsSetSuperGlobal($var_name)) {
            $read_type = $read_type->setPossiblyUndefined(false);
        }

        $statements_analyzer->node_data->setType($stmt, $read_type);

        if ($codebase->store_node_types) {
            $codebase->analyzer->addNodeReference($statements_analyzer->getFilePath(), $stmt, $var_name);
        }
    }

    private static function analyzeVariableInScope(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
        bool $array_assignment,
        bool $assigned_to_reference,
    ): void {
        if (isset($context->captured_by_ref[$var_name])) {
            self::signalReadOfCapturedByRef($statements_analyzer, $stmt, $var_name, $context);
        }

        if ($var_name === '$argv') {
            self::taintArgv($statements_analyzer, $context, $stmt);
        }

        $type = $context->vars_in_scope[$var_name];
        $type = self::taintVariable($statements_analyzer, $context, $var_name, $type, $stmt);
        $type = self::addDataFlowToVariable($statements_analyzer, $stmt, $var_name, $type, $context);

        $context->vars_in_scope[$var_name] = $type;
        $read_type = self::getReadType($type, $context, $array_assignment);
        $statements_analyzer->node_data->setType(
            $stmt,
            self::addSharedContainerNodes($statements_analyzer, $stmt, $read_type),
        );

        if ($context->check_variables
            && !$context->inside_isset
            // assigning it by reference or an item to it defines it
            && !$assigned_to_reference
            && !$array_assignment
        ) {
            if ($type->possibly_undefined_from_try) {
                // unset($x) accepts an undefined variable, unset($x[0]) reads it
                if (!$context->inside_unset || $stmt->getAttribute(UnsetAnalyzer::TARGET_ATTRIBUTE) !== true) {
                    IssueBuffer::maybeAdd(
                        self::getPossiblyUndefinedIssue(
                            $statements_analyzer,
                            $stmt,
                            $var_name,
                            $context,
                            ' defined in try block',
                        ),
                        $statements_analyzer->getSuppressedIssues(),
                    );
                }
            } elseif ($type->possibly_undefined && !$context->inside_unset) {
                // a variable some branches or a loop's previous iterations define
                self::reportPossiblyUndefined(
                    $statements_analyzer,
                    $stmt,
                    $var_name,
                    $context,
                    $statements_analyzer->getFirstAppearance($var_name),
                );
            }
        }

        $codebase = $statements_analyzer->codebase;

        if ($codebase->store_node_types && !$context->collect_initializations) {
            $codebase->analyzer->addNodeType($statements_analyzer->getFilePath(), $stmt, $type->getId());

            $first_appearance = $statements_analyzer->getFirstAppearance($var_name);

            if ($first_appearance) {
                self::addReferenceToFirstAppearance($statements_analyzer, $stmt, $first_appearance, $type->getId());
            }
        }
    }

    /**
     * `use (&$x)`: the enclosing scope may change it between calls, so reading it is reading state, like a property; a
     * recursive closure reading itself is not
     */
    private static function signalReadOfCapturedByRef(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
    ): void {
        $source = $statements_analyzer->getSource();
        $closure = $source instanceof ClosureAnalyzer ? $source : null;

        if ($closure?->getRecursiveVarId() === $var_name) {
            return;
        }

        if ($closure) {
            $closure->signalling_by_ref_capture = true;
        }

        $statements_analyzer->signalMutation(
            Capabilities::READ_PROPS,
            $context,
            'variable ' . $var_name . ' captured by reference',
            ImpureVariable::class,
            $stmt,
        );

        if ($closure) {
            $closure->signalling_by_ref_capture = false;
        }
    }

    /**
     * A builtin container the variable holds may be written elsewhere (see
     * NativeClassTaintAnalyzer::getSharedContainerNodes()): reading it as a whole reads that too
     */
    private static function addSharedContainerNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        Union $type,
    ): Union {
        $shared_nodes = NativeClassTaintAnalyzer::getSharedContainerNodes($statements_analyzer, $stmt, $type);

        return $shared_nodes === [] ? $type : $type->addParentNodes($shared_nodes);
    }

    /**
     * The value that is read is defined, whatever the variable is (an isset() asks about the variable)
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getReadType(Union $type, Context $context, bool $array_assignment): Union
    {
        if ($context->inside_isset) {
            return $type;
        }

        if (!$context->check_variables && $type->possibly_undefined) {
            // where the variable isn't assigned, it holds a value from elsewhere (extract(), the including scope),
            // so it can be anything
            return Type::getMixed()->setParentNodes($type->parent_nodes);
        }

        if (!$type->hasMixed()) {
            if ($array_assignment) {
                if ($type->possibly_undefined || $type->possibly_undefined_from_try) {
                    // where it isn't defined, the item written creates the array
                    return Type::combineUnionTypes($type->setPossiblyUndefined(false, false), Type::getEmptyArray());
                }
            } elseif ($type->possibly_undefined && !$type->possibly_undefined_from_try && !$type->isNullable()) {
                // reading an undefined variable gives null
                return $type->setPossiblyUndefined(false)->getBuilder()->addType(new TNull())->freeze();
            }
        }

        return $type->setPossiblyUndefined(false);
    }

    /**
     * A variable assigned on some path, that isn't in scope anymore
     */
    private static function analyzePossiblyUndefinedVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
        CodeLocation $first_appearance,
    ): void {
        self::reportPossiblyUndefined($statements_analyzer, $stmt, $var_name, $context, $first_appearance);

        if ($statements_analyzer->codebase->store_node_types && !$context->collect_initializations) {
            self::addReferenceToFirstAppearance($statements_analyzer, $stmt, $first_appearance, 'mixed');
        }

        $type = self::addDataFlowToVariable($statements_analyzer, $stmt, $var_name, Type::getMixed(), $context);

        $statements_analyzer->node_data->setType(
            $stmt,
            GlobalAnalyzer::taintGlobalRead($statements_analyzer, $context, $var_name, $type),
        );

        $statements_analyzer->registerPossiblyUndefinedVariable($var_name, $stmt);
    }

    /**
     * Writing an item to an undefined variable creates the array, and assigning it by reference to another variable
     * initializes it as null
     */
    private static function createVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
        bool $assigned_to_reference,
    ): void {
        $type = $assigned_to_reference ? Type::getNull() : Type::getEmptyArray();

        $context->vars_in_scope[$var_name] = $type;
        $context->vars_possibly_in_scope[$var_name] = true;

        // it might have been defined first in another if/else branch
        if (!$statements_analyzer->hasVariable($var_name)) {
            $statements_analyzer->registerVariable(
                $var_name,
                new CodeLocation($statements_analyzer, $stmt),
                $context->branch_point,
            );
        }

        $type = self::taintVariable($statements_analyzer, $context, $var_name, $type, $stmt);
        $statements_analyzer->node_data->setType($stmt, $type);

        if ($assigned_to_reference) {
            // Since this variable was created by being assigned to as a reference (ie for
            // `$a = &$b` this variable is $b), we need to analyze it as an assignment to null.
            AssignmentAnalyzer::analyze($statements_analyzer, $stmt, null, $type, $context, null);
        }
    }

    private static function analyzeUndefinedVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
    ): void {
        $location = new CodeLocation($statements_analyzer, $stmt);

        IssueBuffer::maybeAdd(
            $context->is_global
                ? new UndefinedGlobalVariable(
                    'Cannot find referenced variable ' . $var_name . ' in global scope',
                    $location,
                    $var_name,
                )
                : new UndefinedVariable('Cannot find referenced variable ' . $var_name, $location),
            $statements_analyzer->getSuppressedIssues(),
        );

        $statements_analyzer->node_data->setType(
            $stmt,
            self::getUndefinedType($statements_analyzer, $stmt, $var_name, $context),
        );
    }

    /**
     * The type of a variable nothing assigned so far: mixed, with the taints of what other code may store in it
     */
    private static function getUndefinedType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
    ): Union {
        return GlobalAnalyzer::taintGlobalRead(
            $statements_analyzer,
            $context,
            $var_name,
            self::taintVariable($statements_analyzer, $context, $var_name, Type::getMixed(), $stmt),
        );
    }

    /**
     * Reports the read of a variable that isn't always assigned, or has Psalter initialize the variable
     *
     * @param CodeLocation|null $first_appearance null for a variable extract() defines
     */
    private static function reportPossiblyUndefined(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
        ?CodeLocation $first_appearance,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $branch_point = $statements_analyzer->getBranchPoint($var_name);
        $issue = self::getPossiblyUndefinedIssue(
            $statements_analyzer,
            $stmt,
            $var_name,
            $context,
            $first_appearance ? ', first seen on line ' . $first_appearance->getLineNumber() : '',
        );

        if (!$codebase->shouldFixIssue($issue, $statements_analyzer->getSuppressedIssues())) {
            IssueBuffer::maybeAdd($issue, $statements_analyzer->getSuppressedIssues(), (bool) $branch_point);
        } elseif ($branch_point !== null) {
            $statements_analyzer->addVariableInitialization($var_name, $branch_point);
        }
    }

    private static function getPossiblyUndefinedIssue(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Context $context,
        string $origin,
    ): PossiblyUndefinedGlobalVariable|PossiblyUndefinedVariable {
        $location = new CodeLocation($statements_analyzer, $stmt);

        return $context->is_global
            ? new PossiblyUndefinedGlobalVariable(
                'Possibly undefined global variable ' . $var_name . $origin,
                $location,
                $var_name,
            )
            : new PossiblyUndefinedVariable('Possibly undefined variable ' . $var_name . $origin, $location);
    }

    private static function addReferenceToFirstAppearance(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        CodeLocation $first_appearance,
        string $type_id,
    ): void {
        $statements_analyzer->codebase->analyzer->addNodeReference(
            $statements_analyzer->getFilePath(),
            $stmt,
            $first_appearance->raw_file_start . '-' . $first_appearance->raw_file_end . ':' . $type_id,
        );
    }

    /**
     * @return Union $type, with the parent nodes the variable has now
     */
    private static function addDataFlowToVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Variable $stmt,
        string $var_name,
        Union $type,
        Context $context,
    ): Union {
        if (!$statements_analyzer->data_flow_graph) {
            return $type;
        }

        if ($context->inside_call || $context->inside_return) {
            $path_type = 'use-inside-call';
        } elseif ($context->inside_conditional) {
            $path_type = 'use-inside-conditional';
        } elseif ($context->inside_isset) {
            $path_type = 'use-inside-isset';
        } elseif ($context->inside_general_use || $context->inside_throw) {
            $path_type = 'variable-use';
        } else {
            return $type;
        }

        if (!$type->parent_nodes) {
            $assignment_location = new CodeLocation($statements_analyzer, $stmt);
            $assignment_node = DataFlowNode::getForAssignment($var_name, $assignment_location);

            // Analysing taints, the new node hides from the taint graph the parent nodes nested in
            // the value, which carry its taint: lead them to it.
            $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

            if ($taint_flow_graph
                && $taint_flow_graph->addPathsFromNestedParentNodes(
                    $assignment_node,
                    $type,
                    $assignment_location,
                )
            ) {
                $taint_flow_graph->addNode($assignment_node);
            }

            $type = $type->setParentNodes([$assignment_node->id => $assignment_node]);
        }

        foreach ($type->parent_nodes as $parent_node) {
            $statements_analyzer->data_flow_graph->addPath(
                $parent_node,
                DataFlowNode::getForVariableUse(),
                $path_type,
            );
        }

        return $type;
    }

    /**
     * The arguments of a CLI script taint the $argv of the file scope, where $expr reads or captures it
     */
    public static function taintArgv(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
    ): void {
        if ($context->is_global
            && isset($context->vars_in_scope['$argv'])
            && ($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
        ) {
            $argv_source = self::getArgvTaintSource($statements_analyzer, $graph, $expr);
            $context->vars_in_scope['$argv'] = $context->vars_in_scope['$argv']->addParentNodes([
                $argv_source->id => $argv_source,
            ]);
        }
    }

    /**
     * The arguments of a CLI script are its user's input, and PHP builds $argv from the query string with
     * register_argc_argv (see also ServerVariableTaints).
     */
    public static function getArgvTaintSource(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $graph,
        PhpParser\Node\Expr $expr,
    ): DataFlowNode {
        $taint_source = DataFlowNode::getForTaint(
            '$argv',
            new CodeLocation($statements_analyzer, $expr),
            $statements_analyzer->codebase->getInputTaints(),
        );
        $graph->addSource($taint_source);

        return $taint_source;
    }

    private static function taintVariable(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        string $var_name,
        Union $type,
        PhpParser\Node\Expr\Variable $stmt,
    ): Union {
        if (!$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return $type;
        }

        $codebase = $statements_analyzer->codebase;

        // Add superglobal server taint sources
        if ($var_name === '$_GET'
            || $var_name === '$_POST'
            || $var_name === '$_COOKIE'
            || $var_name === '$_REQUEST'
            || $var_name === '$_ENV'
        ) {
            $taints = $codebase->getInputTaints();
        } else {
            $taints = 0;
        }

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);
        $taints |= $added_taints;
        $taints &= ~$removed_taints;

        if ($taints === 0) {
            if ($var_name === '$_FILES') {
                return self::taintFiles(
                    $graph,
                    new CodeLocation($statements_analyzer, $stmt),
                    $type,
                    $codebase->getInputTaints(),
                );
            }

            return $type;
        }

        $taint_source = DataFlowNode::getForTaint(
            $var_name,
            new CodeLocation($statements_analyzer, $stmt),
            $taints,
        );
        $graph->addSource($taint_source);

        // a superglobal read starts a flow of its own, any other variable keeps where its value came from
        return self::isSuperGlobal($var_name)
            ? $type->setParentNodes([$taint_source->id => $taint_source])
            : $type->addParentNodes([$taint_source->id => $taint_source]);
    }

    /**
     * $GLOBALS holds what the whole program writes to the global variables (see GlobalAnalyzer::getGlobalNode()).
     * The variable in scope doesn't, and neither does $GLOBALS assigned to: reading a global by its name gets
     * what is written to that name only (see ArrayFetchAnalyzer::taintArrayFetch()). $_SESSION holds what the
     * whole program stores in it (see GlobalAnalyzer::getSessionNode()) besides what the variable in scope does.
     */
    private static function taintGlobals(
        StatementsAnalyzer $statements_analyzer,
        string $var_name,
        Union $type,
        bool $array_assignment,
    ): Union {
        if (($var_name !== '$GLOBALS' && $var_name !== '$_SESSION')
            || $array_assignment
            || !($graph = $statements_analyzer->getTaintFlowGraphWithSuppressed())
        ) {
            return $type;
        }

        if ($var_name === '$_SESSION') {
            $session_node = GlobalAnalyzer::getSessionNode($graph);

            return $type->addParentNodes([$session_node->id => $session_node]);
        }

        $globals_node = DataFlowNode::getForGlobals();
        $graph->addNode($globals_node);

        return $type->addParentNodes([$globals_node->id => $globals_node]);
    }

    /**
     * The client chooses the names of the files it uploads, `$_FILES[...]['name']`, unlike the entries of an
     * uploaded file the server writes (see also ArrayFetchAnalyzer::taintSuperGlobalFetch()).
     *
     * @param int $input_taints the taints of user input (see Codebase::getInputTaints())
     */
    private static function taintFiles(
        TaintFlowGraph $graph,
        CodeLocation $taint_location,
        Union $type,
        int $input_taints,
    ): Union {
        $taint_source = DataFlowNode::getForTaint('$_FILES[][\'name\']', $taint_location, $input_taints);
        $name_node = DataFlowNode::getForAssignment('$_FILES[] name', $taint_location);
        $files_node = DataFlowNode::getForAssignment('$_FILES', $taint_location);

        $graph->addSource($taint_source);
        $graph->addNode($name_node);
        $graph->addNode($files_node);
        $graph->addPath($taint_source, $name_node, 'arrayvalue-assignment-\'name\'');
        $graph->addPath($name_node, $files_node, 'arrayvalue-assignment');

        return $type->setParentNodes([$files_node->id => $files_node]);
    }

    /**
     * Whether the superglobal is taken as set wherever it is used: all of them but $http_response_header, which
     * only exists after a network request
     *
     * @psalm-pure
     */
    public static function isReadAsSetSuperGlobal(string $var_id): bool
    {
        return $var_id !== '$http_response_header' && self::isSuperGlobal($var_id);
    }

    /**
     * @psalm-pure
     */
    public static function isSuperGlobal(string $var_id): bool
    {
        return isset(self::SUPER_GLOBALS[$var_id]);
    }

    /** @var array<key-of<self::SUPER_GLOBALS>|'$_FILES full path'|'$argv'|'$argc', Union> */
    private static array $globalCache = [];

    public static function getGlobalType(string $var_id, int $codebase_analysis_php_version_id): Union
    {
        $config = Config::getInstance();

        if (isset($config->globals[$var_id])) {
            return Type::parseString($config->globals[$var_id]);
        }

        if (!self::$globalCache) {
            foreach (self::SUPER_GLOBALS as $v => $_) {
                self::$globalCache[$v] = self::getGlobalTypeInner($v);
            }
            self::$globalCache['$_FILES full path'] = self::getGlobalTypeInner(
                '$_FILES',
                true,
            );
            self::$globalCache['$argv'] = self::getGlobalTypeInner('$argv');
            self::$globalCache['$argc'] = self::getGlobalTypeInner('$argc');
        }

        if ($codebase_analysis_php_version_id >= 8_01_00 && $var_id === '$_FILES') {
            $var_id = '$_FILES full path';
        }

        return self::$globalCache[$var_id] ?? Type::getMixed();
    }

    /**
     * A type stubs/RecursiveTypes.phpstub names
     *
     * @param 'RequestInput'|'UploadedSizes'|'UploadedErrors' $alias_name
     * @psalm-pure
     */
    private static function getRecursiveType(string $alias_name): Union
    {
        return Union::makeRecursive([
            (new TTypeAlias(self::RECURSIVE_TYPES, $alias_name))->setFromDocblock(false),
        ]);
    }

    /**
     * @param key-of<self::SUPER_GLOBALS>|'$argv'|'$argc' $var_id
     */
    private static function getGlobalTypeInner(string $var_id, bool $files_full_path = false): Union
    {
        if ($var_id === '$argv') {
            // only in CLI, null otherwise
            // use TNull explicitly instead of this
            // as it will cause weird errors due to ignore_nullable_issues true
            // e.g. InvalidPropertyAssignmentValue
            // $this->argv 'list<string>' cannot be assigned type 'non-empty-list<string>'
            return new Union([
                Type::getNonEmptyListAtomic(Type::getString()),
                new TNull(),
            ], [
                'ignore_nullable_issues' => true,
            ]);
        }

        if ($var_id === '$argc') {
            // only in CLI, null otherwise
            return new Union([
                new TIntRange(1, null),
                new TNull(),
            ], [
                'ignore_nullable_issues' => true,
            ]);
        }

        if ($var_id === '$http_response_header') {
            // $http_response_header exists only in the local scope after a successful network request
            return new Union([
                Type::getNonEmptyListAtomic(Type::getNonFalsyString()),
            ], [
                'possibly_undefined' => true,
            ]);
        }

        if ($var_id === '$GLOBALS') {
            return new Union([
                new TNonEmptyArray([
                    Type::getNonEmptyString(),
                    Type::getMixed(),
                ]),
            ]);
        }

        if (in_array($var_id, ['$_GET', '$_POST', '$_COOKIE', '$_REQUEST'], true)) {
            return new Union([
                new TArray([
                    new Union([new TNonEmptyString(), new TInt()]),
                    self::getRecursiveType('RequestInput'),
                ]),
            ]);
        }

        if ($var_id === '$_ENV') {
            // only the environment, which may set any name to ''
            return new Union([TKeyedArray::make(
                [
                    'HOME'      => new Union([new TString()], ['possibly_undefined' => true]),
                    'PATH'      => new Union([new TString()], ['possibly_undefined' => true]),
                    'USER'      => new Union([new TString()], ['possibly_undefined' => true]),
                    // phpunit
                    'APP_DEBUG' => new Union([new TBool(), new TString()], ['possibly_undefined' => true]),
                    'APP_ENV'   => new Union([new TString()], ['possibly_undefined' => true]),
                ],
                null,
                [Type::getNonEmptyString(), Type::getString()],
            )]);
        }

        if ($var_id === '$_SERVER') {
            $string_helper = new Union([new TString()], ['possibly_undefined' => true]);
            $non_empty_string_helper = new Union([new TNonEmptyString()], ['possibly_undefined' => true]);

            $argv_helper = new Union([
                Type::getNonEmptyListAtomic(Type::getString()),
            ], ['possibly_undefined' => true]);

            $positive_int_helper = new Union([
                new TIntRange(1, null),
            ], ['possibly_undefined' => true]);

            $request_time_float_helper = new Union([
                new TFloat(),
            ], ['possibly_undefined' => true]);

            $bool_string_helper = new Union([new TBool(), new TString()], ['possibly_undefined' => true]);

            $arr = [
                // https://www.php.net/manual/en/reserved.variables.server.php
                'PHP_SELF'             => $non_empty_string_helper,
                'GATEWAY_INTERFACE'    => $non_empty_string_helper,
                'SERVER_ADDR'          => $non_empty_string_helper,
                'SERVER_NAME'          => $non_empty_string_helper,
                'SERVER_SOFTWARE'      => $non_empty_string_helper,
                'SERVER_PROTOCOL'      => $non_empty_string_helper,
                'REQUEST_METHOD'       => $non_empty_string_helper,
                'REQUEST_TIME'         => $positive_int_helper,
                'REQUEST_TIME_FLOAT'   => $request_time_float_helper,
                'QUERY_STRING'         => $string_helper,
                // empty in CLI
                'DOCUMENT_ROOT'        => $string_helper,
                // the headers are the client's, and an empty value is allowed: `curl -H 'Referer;'`
                'HTTP_ACCEPT'          => $string_helper,
                'HTTP_ACCEPT_CHARSET'  => $string_helper,
                'HTTP_ACCEPT_ENCODING' => $string_helper,
                'HTTP_ACCEPT_LANGUAGE' => $string_helper,
                'HTTP_CONNECTION'      => $string_helper,
                'HTTP_HOST'            => $string_helper,
                'HTTP_REFERER'         => $string_helper,
                'HTTP_USER_AGENT'      => $string_helper,
                'HTTPS'                => $string_helper,
                'REMOTE_ADDR'          => $non_empty_string_helper,
                'REMOTE_HOST'          => $non_empty_string_helper,
                'REMOTE_PORT'          => $string_helper,
                'REMOTE_USER'          => $non_empty_string_helper,
                'REDIRECT_REMOTE_USER' => $non_empty_string_helper,
                // empty for `php -r` and code read from stdin
                'SCRIPT_FILENAME'      => $string_helper,
                'SERVER_ADMIN'         => $non_empty_string_helper,
                'SERVER_PORT'          => $non_empty_string_helper,
                'SERVER_SIGNATURE'     => $non_empty_string_helper,
                // empty for `php -r` and code read from stdin
                'PATH_TRANSLATED'      => $string_helper,
                'SCRIPT_NAME'          => $non_empty_string_helper,
                'REQUEST_URI'          => $non_empty_string_helper,
                'PHP_AUTH_DIGEST'      => $non_empty_string_helper,
                'PHP_AUTH_USER'        => $string_helper,
                'PHP_AUTH_PW'          => $string_helper,
                'AUTH_TYPE'            => $non_empty_string_helper,
                'PATH_INFO'            => $non_empty_string_helper,
                'ORIG_PATH_INFO'       => $non_empty_string_helper,
                // misc from RFC not included above already http://www.faqs.org/rfcs/rfc3875.html
                'CONTENT_LENGTH'       => $string_helper,
                'CONTENT_TYPE'         => $string_helper,
                // common, misc stuff
                'FCGI_ROLE'            => $non_empty_string_helper,
                'HOME'                 => $string_helper,
                'HTTP_CACHE_CONTROL'   => $string_helper,
                'HTTP_COOKIE'          => $string_helper,
                'HTTP_PRIORITY'        => $string_helper,
                'PATH'                 => $string_helper,
                'REDIRECT_STATUS'      => $non_empty_string_helper,
                'REQUEST_SCHEME'       => $non_empty_string_helper,
                'USER'                 => $string_helper,
                // common, misc headers
                'HTTP_UPGRADE_INSECURE_REQUESTS' => $string_helper,
                'HTTP_X_FORWARDED_PROTO'         => $string_helper,
                'HTTP_CLIENT_IP'                 => $string_helper,
                'HTTP_X_REAL_IP'                 => $string_helper,
                'HTTP_X_FORWARDED_FOR'           => $string_helper,
                'HTTP_CF_CONNECTING_IP'          => $string_helper,
                'HTTP_CF_IPCOUNTRY'              => $string_helper,
                'HTTP_CF_VISITOR'                => $string_helper,
                'HTTP_CDN_LOOP'                  => $string_helper,
                // common, misc browser headers
                'HTTP_DNT'                => $string_helper,
                'HTTP_SEC_FETCH_DEST'     => $string_helper,
                'HTTP_SEC_FETCH_USER'     => $string_helper,
                'HTTP_SEC_FETCH_MODE'     => $string_helper,
                'HTTP_SEC_FETCH_SITE'     => $string_helper,
                'HTTP_SEC_CH_UA_PLATFORM' => $string_helper,
                'HTTP_SEC_CH_UA_MOBILE'   => $string_helper,
                'HTTP_SEC_CH_UA'          => $string_helper,
                // phpunit
                'APP_DEBUG' => $bool_string_helper,
                'APP_ENV'   => $string_helper,
                'argv'      => $argv_helper,
                'argc'      => $positive_int_helper,
            ];

            $detailed_type = TKeyedArray::make(
                $arr,
                null,
                [Type::getNonEmptyString(), Type::getString()],
            );

            return new Union([$detailed_type]);
        }

        if ($var_id === '$_FILES') {
            // each is an array, of the same shape, for a field whose name ends with [] or [key]
            $strings = self::getRecursiveType('RequestInput');
            $values = [
                'name' => $strings,
                'type' => $strings,
                'tmp_name' => $strings,
                'size' => self::getRecursiveType('UploadedSizes'),
                'error' => self::getRecursiveType('UploadedErrors'),
            ];

            if ($files_full_path) {
                $values['full_path'] = $strings;
            }

            $type = new Union([TKeyedArray::make($values)]);
            $parent = new TArray([Type::getArrayKey(), $type]);

            return new Union([$parent]);
        }

        // $var_id === $_SESSION

        // keys must be string
        return new Union([
            new TArray([
                Type::getNonEmptyString(),
                Type::getMixed(),
            ]),
        ], ['possibly_undefined' => true]);
    }
}
