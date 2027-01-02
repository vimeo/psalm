<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Override;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\PhpVisitor\ReadVariablesVisitor;
use Psalm\Internal\PhpVisitor\SharedVariableVisitor;
use Psalm\Internal\PhpVisitor\ShortClosureVisitor;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scope\FinallyScope;
use Psalm\Internal\Scope\ReboundClosureScope;
use Psalm\Internal\Type\CallableTemplates;
use Psalm\Internal\Type\Comparator\CallableTypeComparator;
use Psalm\Internal\TypeVisitor\CapturedValueVisitor;
use Psalm\Internal\TypeVisitor\ContainsTypeVariableVisitor;
use Psalm\Internal\TypeVisitor\KeyOfListReleaser;
use Psalm\Issue\DuplicateParam;
use Psalm\Issue\ImpureByReferenceAssignment;
use Psalm\Issue\PossiblyUndefinedVariable;
use Psalm\Issue\UndefinedVariable;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\UnserializeMemoryUsageSuppressionTrait;
use Psalm\Type;
use Psalm\Type\Atomic\DependentType;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFalse;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralClassString;
use Psalm\Type\Atomic\TLiteralFloat;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonEmptyArray;
use Psalm\Type\Atomic\TNonEmptyMixed;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTrue;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_diff;
use function count;
use function in_array;
use function is_string;
use function ltrim;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function spl_object_id;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strspn;
use function strtolower;
use function substr;

/**
 * @internal
 * @extends FunctionLikeAnalyzer<PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction>
 */
final class ClosureAnalyzer extends FunctionLikeAnalyzer
{
    use UnserializeMemoryUsageSuppressionTrait;

    /**
     * @param PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction $function
     * @param ?string $bound_this_class class `$this` is bound to by `@param-closure-this` at the call site
     */
    public function __construct(
        PhpParser\Node\FunctionLike $function,
        SourceAnalyzer $source,
        private readonly ?string $bound_this_class = null,
    ) {
        $codebase = $source->getCodebase();

        $function_id = strtolower($source->getFilePath())
            . ':' . $function->getLine()
            . ':' . (int)$function->getAttribute('startFilePos')
            . ':-:closure';

        $this->closure_id = $function_id;

        $storage = $codebase->getClosureStorage($source->getFilePath(), $function_id);

        parent::__construct($function, $source, $storage);
    }

    /** @var non-empty-lowercase-string */
    private readonly string $closure_id;

    /**
     * Set on the initializer closure passed to `ReflectionClass::newLazyGhost()` or `resetAsLazyGhost()`
     */
    public const LAZY_GHOST_INITIALIZER_ATTRIBUTE = 'psalm-lazy-ghost-initializer';

    /**
     * The parameter of a lazy ghost initializer that holds the object it initializes, whose
     * constructor the initializer may call
     *
     * @psalm-capabilities read-props
     */
    public function getInitializedObjectParam(): ?string
    {
        if (!$this->function->getAttribute(self::LAZY_GHOST_INITIALIZER_ATTRIBUTE)) {
            return null;
        }

        $param = $this->function->params[0]->var ?? null;

        return $param instanceof PhpParser\Node\Expr\Variable && is_string($param->name) ? $param->name : null;
    }

    /**
     * @psalm-mutation-free
     */
    #[Override]
    public function getMutationNodeId(): string
    {
        return CodeUseGraph::functionLikeNode($this->closure_id);
    }

    /**
     * The variables captured by reference that the closure body writes.
     *
     * @var array<string, true>
     */
    public array $captured_by_ref_writes = [];

    /**
     * The type of this closure, which `Closure::getCurrent()` returns in its body
     */
    public ?TClosure $closure_type = null;

    /**
     * The types of the variables captured by reference, and of their offsets and properties, where a call of the
     * closure ends: where the body returns, throws an exception it may not catch or calls what never returns, after
     * the finally blocks it leaves through.
     *
     * @var array<string, list<Union>>
     */
    public array $captured_by_ref_types_at_return = [];

    /**
     * What the variables captured by reference hold at each place where a call of the closure ends through a finally
     * block not analysed yet, by the object id of the scope of that block
     *
     * @var array<int, list<array<string, Union>>>
     */
    private array $types_at_exits_through_finally = [];

    /**
     * The variables captured by reference whose literals the closure body sees widened (and their offsets and
     * properties), with the types they have in the enclosing scope: what the code after the closure is made of, as the
     * body may leave them untouched.
     *
     * @var array<string, Union>
     */
    public array $captured_by_ref_enclosing_types = [];

    /**
     * Records what the variables captured by reference hold where a call of the closure the statements are in ends.
     * Through a finally block, the ones the block assigns hold what it leaves: see addCapturedByRefTypesAfterFinally()
     */
    public static function addCapturedByRefTypesAtExit(StatementsAnalyzer $statements_analyzer, Context $context): void
    {
        $closure = $statements_analyzer->getSource();

        if (!$closure instanceof self || !$context->captured_by_ref) {
            return;
        }

        $types = [];

        foreach ($context->vars_in_scope as $var_id => $type) {
            if (isset($context->captured_by_ref[substr($var_id, 0, strcspn($var_id, '[-'))])) {
                $types[$var_id] = $type;
            }
        }

        $closure->addTypesAtExit($types, $context->finally_scope, $statements_analyzer->codebase);
    }

    /**
     * @param array<string, Union> $types
     */
    private function addTypesAtExit(array $types, ?FinallyScope $finally_scope, Codebase $codebase): void
    {
        if ($finally_scope === null) {
            foreach ($types as $var_id => $type) {
                $this->captured_by_ref_types_at_return[$var_id][] = $type;
            }

            return;
        }

        $this->types_at_exits_through_finally[spl_object_id($finally_scope)][] = $types;

        foreach ($types as $var_id => $type) {
            if (isset($finally_scope->vars_in_scope[$var_id])) {
                // the finally block runs with what they hold here
                $finally_scope->vars_in_scope[$var_id] = Type::combineUnionTypes(
                    $finally_scope->vars_in_scope[$var_id],
                    $type,
                    $codebase,
                );
            }
        }
    }

    /**
     * Once a finally block is analysed, records what the variables captured by reference hold where a call of the
     * closure ends through it: what they held where the call left for the block, which also runs from places that
     * do not end the call, and for the ones the block assigns, what it leaves
     */
    public static function addCapturedByRefTypesAfterFinally(
        StatementsAnalyzer $statements_analyzer,
        FinallyScope $finally_scope,
        Context $finally_context,
    ): void {
        $closure = $statements_analyzer->getSource();

        if (!$closure instanceof self) {
            return;
        }

        $types_at_exits = $closure->types_at_exits_through_finally[spl_object_id($finally_scope)] ?? [];
        unset($closure->types_at_exits_through_finally[spl_object_id($finally_scope)]);

        if ($types_at_exits === []) {
            return;
        }

        $assigned_root_var_ids = [];

        foreach ($finally_context->assigned_var_ids + $finally_context->possibly_assigned_var_ids as $var_id => $_) {
            $assigned_root_var_ids[substr($var_id, 0, strcspn($var_id, '[-'))] = true;
        }

        $types_after_finally = [];

        foreach ($finally_context->vars_in_scope as $var_id => $type) {
            $root_var_id = substr($var_id, 0, strcspn($var_id, '[-'));

            if (isset($assigned_root_var_ids[$root_var_id], $finally_context->captured_by_ref[$root_var_id])) {
                $types_after_finally[$var_id] = $type;
            }
        }

        foreach ($types_at_exits as $types) {
            foreach ($types as $var_id => $_) {
                if (isset($assigned_root_var_ids[substr($var_id, 0, strcspn($var_id, '[-'))])) {
                    unset($types[$var_id]);
                }
            }

            $closure->addTypesAtExit(
                $types + $types_after_finally,
                $finally_context->finally_scope,
                $statements_analyzer->codebase,
            );
        }
    }

    /**
     * What a variable captured by reference, or one of its offsets or properties, holds when a call of the closure
     * starts: the type given, joined with what it held everywhere an earlier call ended. Null for an offset or a
     * property that is not known everywhere a call ends
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getTypeWithTypesAtExits(Union $type, string $var_id, Codebase $codebase): ?Union
    {
        $types_at_exits = $this->captured_by_ref_types_at_return[$var_id] ?? [];
        $root_var_id = substr($var_id, 0, strcspn($var_id, '[-'));

        if (count($types_at_exits) !== count($this->captured_by_ref_types_at_return[$root_var_id] ?? [])) {
            return null;
        }

        return Type::combineUnionTypeArray([$type, ...$types_at_exits], $codebase);
    }

    /**
     * `A::$property::get` when this is the body of a property hook, see ClassAnalyzer::analyzePropertyHooks()
     *
     * @psalm-capabilities read-props
     */
    public function getPropertyHookId(): ?string
    {
        /** @var mixed $hook_id */
        $hook_id = $this->function->getAttribute(ClassAnalyzer::PROPERTY_HOOK_ATTRIBUTE);

        return is_string($hook_id) ? $hook_id : null;
    }

    /**
     * The variable this closure is assigned to and captures by reference, if
     * any: calls through it from the closure body are recursive calls.
     *
     * @psalm-capabilities read-props
     */
    public function getRecursiveVarId(): ?string
    {
        /** @var mixed $var_id */
        $var_id = $this->function->getAttribute('recursive_var_id');

        return is_string($var_id) ? $var_id : null;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getFQCLN(): ?string
    {
        return $this->bound_this_class ?? parent::getFQCLN();
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getParentFQCLN(): ?string
    {
        if ($this->bound_this_class === null) {
            return parent::getParentFQCLN();
        }

        return $this->codebase->classlike_storage_provider->get($this->bound_this_class)->parent_class;
    }

    /** @psalm-mutation-free */
    #[Override]
    public function getTemplateTypeMap(): ?array
    {
        return $this->source->getTemplateTypeMap();
    }

    /**
     * @return non-empty-lowercase-string
     * @psalm-mutation-free
     */
    public function getClosureId(): string
    {
        return $this->closure_id;
    }

    /**
     * The id of the function-like the source's code is in, or '' outside of any: the scope of its variables
     *
     * @psalm-pure
     */
    public static function getScopeId(StatementsSource $source): string
    {
        while ($source instanceof StatementsAnalyzer) {
            $source = $source->getSource();
        }

        return $source instanceof FunctionLikeAnalyzer ? $source->getId() : '';
    }

    /**
     * The ids of the scopes (see getScopeId()) whose variable each name is, for a closure made in the source that
     * captures them by reference: a closure the source is in shares a variable it captured by reference with the
     * scope it was made in
     *
     * @param array<string, bool> $byref_uses
     * @return array<string, non-empty-list<string>>
     * @psalm-capabilities read-props
     */
    public static function getByRefUseScopes(StatementsSource $source, array $byref_uses): array
    {
        $scopes = [];

        foreach ($byref_uses as $use_name => $_) {
            $scope = $source;

            while (true) {
                while ($scope instanceof StatementsAnalyzer) {
                    $scope = $scope->getSource();
                }

                if (!$scope instanceof FunctionLikeAnalyzer) {
                    $scopes[$use_name][] = '';
                    break;
                }

                $scopes[$use_name][] = $scope->getId();
                if (!$scope instanceof self
                    || !$scope->storage instanceof FunctionStorage
                    || !isset($scope->storage->byref_uses[$use_name])
                ) {
                    break;
                }

                $scope = $scope->getSource();
            }
        }

        return $scopes;
    }

    /**
     * The variables of the current scope that calling the analysed callable may write, also recorded for
     * {@see \Psalm\Internal\Algebra\FormulaGenerator}. What a closure captured by reference are variables of the
     * scopes it was made in (see getByRefUseScopes()): elsewhere, a variable of the same name is taken to be one when
     * this scope binds it by reference to a variable outside (`use (&$x)`, `global $x`, a by-reference parameter or
     * foreach value, ...)
     *
     * @return array<string, true>
     */
    public static function analyzeVarIdsWrittenByCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $callable,
    ): array {
        $var_ids = [];
        $scope_id = null;

        foreach ($statements_analyzer->node_data->getType($callable)?->getAtomicTypes() ?? [] as $closure) {
            if (!$closure instanceof TClosure || !$closure->byref_uses) {
                continue;
            }

            $scope_id ??= self::getScopeId($statements_analyzer);

            foreach ($closure->byref_uses as $use_name => $_) {
                $var_id = '$' . $use_name;

                // a closure analysed here records the variables it writes through the references (see
                // FunctionLikeAnalyzer): one it only reads is left as it is by the call
                if (!isset($closure->byref_use_scopes[$use_name])
                    || isset($context->references_to_external_scope[$var_id])
                    || (isset($closure->byref_use_types[$use_name])
                        && in_array($scope_id, $closure->byref_use_scopes[$use_name], true))
                ) {
                    $var_ids[$var_id] = true;
                }
            }
        }

        $statements_analyzer->node_data->setVarIdsWrittenByCall($callable, $var_ids);

        return $var_ids;
    }

    /**
     * After a call of the callable, the variables of analyzeVarIdsWrittenByCall() may hold what a closure leaves in
     * them, whatever this scope assigned to them since the closure was made
     *
     * @param array<string, true> $var_ids
     */
    public static function addTypesWrittenByCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $callable,
        array $var_ids,
    ): void {
        if ($var_ids === []) {
            return;
        }

        $codebase = $statements_analyzer->codebase;
        $types_at_call = $context->vars_in_scope;

        foreach ($statements_analyzer->node_data->getType($callable)?->getAtomicTypes() ?? [] as $closure) {
            if (!$closure instanceof TClosure) {
                continue;
            }

            $holds_creation_types = self::holdsCreationTypes($types_at_call, $closure);

            foreach ($closure->byref_use_types as $use_name => $written_type) {
                $var_id = '$' . $use_name;

                if (isset($var_ids[$var_id], $context->vars_in_scope[$var_id])) {
                    // from these very types, with their literals, the closure leaves what it left where it was created
                    if ($holds_creation_types) {
                        $written_type = $closure->byref_use_creation_types[$use_name]
                            ->setByRef($written_type->by_ref)
                            ->setParentNodes($written_type->parent_nodes);
                    }

                    $new_type = Type::combineUnionTypes(
                        $context->vars_in_scope[$var_id],
                        $written_type,
                        $codebase,
                    );

                    // what depends on its value (`$a[$k]`, `strlen($k)`) is stale once the closure wrote it
                    $context->removeDescendents(
                        $var_id,
                        $context->vars_in_scope[$var_id],
                        $new_type,
                        $statements_analyzer,
                    );

                    $context->releaseKeysBoundToList($var_id);
                    $context->vars_in_scope[$var_id] = $context->assignKeyOfList($var_id, $new_type);
                }
            }
        }
    }

    /**
     * Whether every variable the closure captured by reference still has the type it had once the closure was created
     *
     * @param array<string, Union> $types
     * @psalm-pure
     */
    public static function holdsCreationTypes(array $types, TClosure $closure): bool
    {
        foreach ($closure->byref_use_creation_types as $use_name => $creation_type) {
            if (!isset($types['$' . $use_name]) || $types['$' . $use_name]->getId() !== $creation_type->getId()) {
                return false;
            }
        }

        return $closure->byref_use_creation_types !== [];
    }

    /**
     * Has a closure written as the closure that `Closure::bind()`, `bindTo()` or `call()` rebinds analysed in the
     * class scope they give it, with the `$this` they give it. Only a known class gives the scope: `bind()` and
     * `bindTo()` without one keep the scope the closure was written in.
     *
     * @param ?PhpParser\Node\Expr $scope the new scope, an object or a class name, or null for the class of $new_this
     */
    public static function bindToCall(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $closure,
        PhpParser\Node\Expr $new_this,
        ?PhpParser\Node\Expr $scope,
    ): void {
        if (!$closure instanceof PhpParser\Node\Expr\Closure
            && !$closure instanceof PhpParser\Node\Expr\ArrowFunction
        ) {
            return;
        }

        // a closure analysed again, as in a loop, may no longer be rebound to the same class
        $closure->setAttribute('psalm-closure-rebound', null);

        $this_type = !$closure->static
            ? self::getRebindingClass($statements_analyzer, $context, $new_this, false)
            : null;

        $scope_class = $scope !== null
            ? self::getRebindingClass($statements_analyzer, $context, $scope, true)
            : $this_type;

        $is_enclosing_this = !$closure->static
            && $new_this instanceof PhpParser\Node\Expr\Variable
            && $new_this->name === 'this';

        // rebound to the `$this` and the class it is written in, the closure keeps what is known of its properties
        if ($scope_class === null
            || ($is_enclosing_this
                && $context->self !== null
                && strtolower($scope_class->value) === strtolower($context->self))
        ) {
            return;
        }

        // an object whose class isn't known yet is taken as one of the scope class
        if ($this_type === null
            && !$closure->static
            && !($new_this instanceof PhpParser\Node\Expr\ConstFetch && $new_this->name->toLowerString() === 'null')
        ) {
            $this_type = new TNamedObject($scope_class->value);
        }

        $closure->setAttribute(
            'psalm-closure-rebound',
            new ReboundClosureScope(
                $scope_class->value,
                $this_type,
                $is_enclosing_this,
            ),
        );
    }

    /**
     * The object given to rebind a closure, or of the class name given as its scope, when its class is known before
     * the arguments are analysed
     *
     * @psalm-capabilities read-props
     */
    private static function getRebindingClass(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $expr,
        bool $allow_class_name,
    ): ?TNamedObject {
        $codebase = $statements_analyzer->codebase;

        if ($expr instanceof PhpParser\Node\Expr\Variable && is_string($expr->name)) {
            $type = $context->vars_in_scope['$' . $expr->name] ?? null;

            if ($type === null || !$type->isSingleAtomic()) {
                return null;
            }

            $atomic = $type->getSingleAtomic();

            return $atomic instanceof TNamedObject && $codebase->classlike_storage_provider->has($atomic->value)
                ? $atomic
                : null;
        }

        if ($expr instanceof PhpParser\Node\Expr\New_ && $expr->class instanceof PhpParser\Node\Name) {
            $class_name = ClassLikeAnalyzer::getFQCLNFromNameObject($expr->class, $statements_analyzer->getAliases());
        } elseif ($allow_class_name && $expr instanceof PhpParser\Node\Scalar\String_) {
            $class_name = ltrim($expr->value, '\\');
        } elseif ($allow_class_name
            && $expr instanceof PhpParser\Node\Expr\ClassConstFetch
            && $expr->class instanceof PhpParser\Node\Name
            && $expr->name instanceof PhpParser\Node\Identifier
            && strtolower($expr->name->name) === 'class'
            && !in_array(strtolower($expr->class->toString()), ['self', 'static', 'parent'], true)
        ) {
            $class_name = ClassLikeAnalyzer::getFQCLNFromNameObject($expr->class, $statements_analyzer->getAliases());
        } else {
            return null;
        }

        if (!$codebase->classlike_storage_provider->has($class_name)) {
            return null;
        }

        return new TNamedObject($codebase->classlike_storage_provider->get($class_name)->name);
    }

    /**
     * Type `@param-closure-this` bound `$this` to at this call site, as stamped on the node by
     * {@see \Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer}.
     *
     * Only a single known class binds. A union would leave class scope ambiguous, and a static
     * closure cannot be rebound at all, so both fall back to the usual unbound handling.
     *
     * @param PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction $stmt
     * @psalm-capabilities read-props
     */
    private static function resolveBoundThis(
        Codebase $codebase,
        PhpParser\Node\FunctionLike $stmt,
    ): ?TNamedObject {
        /** @psalm-suppress MixedAssignment attribute values are untyped */
        $bound_this_type = $stmt->getAttribute('psalm-closure-this-type');

        if ($stmt->static
            || !$bound_this_type instanceof Union
            || !$bound_this_type->isSingleAtomic()
        ) {
            return null;
        }

        $bound_atomic = $bound_this_type->getSingleAtomic();

        if (!$bound_atomic instanceof TNamedObject
            || !$codebase->classlike_storage_provider->has($bound_atomic->value)
        ) {
            return null;
        }

        return $bound_atomic;
    }

    /**
     * $type with its literal values widened to their types, for a value another one of its type may replace
     *
     * @psalm-pure
     */
    public static function widenLiterals(Union $type): Union
    {
        if ($type->getRecursiveParts() !== null) {
            return $type;
        }

        $widened = [];
        $changed = false;

        foreach ($type->getAtomicTypes() as $original) {
            $atomic = $original;

            if ($atomic instanceof TLiteralClassString) {
                // a class-string stays one
            } elseif ($atomic instanceof TLiteralInt) {
                $atomic = new TInt($atomic->from_docblock);
            } elseif ($atomic instanceof TLiteralFloat) {
                $atomic = new TFloat($atomic->from_docblock);
            } elseif ($atomic instanceof TLiteralString) {
                $atomic = new TString($atomic->from_docblock);
            } elseif ($atomic instanceof TTrue || $atomic instanceof TFalse) {
                $atomic = new TBool($atomic->from_docblock);
            } elseif ($atomic instanceof TEnumCase) {
                $atomic = new TNamedObject($atomic->value, false, false, [], $atomic->from_docblock);
            } elseif ($atomic instanceof TMixed && $atomic->is_number) {
                $atomic = new TMixed($atomic->from_loop_isset, $atomic->from_docblock);
            } elseif ($atomic instanceof TKeyedArray) {
                $properties = [];
                $properties_changed = false;

                foreach ($atomic->properties as $key => $property) {
                    $properties[$key] = self::widenLiterals($property);
                    $properties_changed = $properties_changed || $properties[$key] !== $property;
                }

                $fallback_params = $atomic->fallback_params;

                if ($fallback_params !== null) {
                    $fallback_value = self::widenLiterals($fallback_params[1]);

                    if ($fallback_value !== $fallback_params[1]) {
                        $fallback_params = [$fallback_params[0], $fallback_value];
                        $properties_changed = true;
                    }
                }

                if ($properties_changed) {
                    $atomic = $atomic->setIsCallable(false)->withItems($properties, $fallback_params);
                }
            } elseif ($atomic instanceof TArray) {
                $atomic = $atomic->setTypeParams([
                    $atomic->type_params[0],
                    self::widenLiterals($atomic->type_params[1]),
                ]);
            }

            $changed = $changed || $atomic !== $original;
            $widened[$atomic->getKey()] = $atomic;
        }

        if (!$changed) {
            return $type;
        }

        $widened_type = $type->setTypes($widened);

        return $type->isFromTypeVariable() ? $widened_type->setFromTypeVariable(true) : $widened_type;
    }

    /**
     * The type of a variable that is null or an empty array when a closure that tests or uses it captures it by
     * reference, joined with the types it may be given before the closure is called: those types stay exact when
     * literals are widened, yet say nothing about what the shared variable may hold then.
     */
    private static function addTypesWrittenToSharedVariable(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Closure $stmt,
        string $var_name,
        Union $type,
        Context $context,
    ): Union {
        // elsewhere, not knowing what the variable is given would only hide what is known of it
        $is_tested = SharedVariableVisitor::isTested($stmt, $var_name);

        $first_use = $is_tested || !$type->isNull() ? null : SharedVariableVisitor::getFirstUse($stmt, $var_name);

        if (!$is_tested && $first_use === null) {
            return $type;
        }

        $scope = $statements_analyzer;
        $function = $scope->getSource();

        // a closure that captured the variable by reference shares it with the scope it was made in
        while ($function instanceof self
            && $function->storage instanceof FunctionStorage
            && isset($function->storage->byref_uses[$var_name])
            && $function->source instanceof StatementsAnalyzer
        ) {
            $scope = $function->source;
            $function = $scope->getSource();
        }

        $writes = SharedVariableVisitor::getWrites(
            $function instanceof FunctionLikeAnalyzer
                ? $function->function->getStmts() ?? []
                : $scope->getOutermostStatements(),
            $var_name,
            $stmt,
        );

        if ($writes === []) {
            return $type;
        }

        // its body is analysed with what it writes, which an unknown value would hide
        $closure_fills_it = false;
        $null_at_capture = $type->isNull();

        foreach (SharedVariableVisitor::getWrites($stmt->stmts, $var_name, $stmt) as $write) {
            $written_type = self::getWrittenType($statements_analyzer, $write, $var_name, $context);
            $leaves_it_as_captured = $null_at_capture ? $written_type->isNull() : $written_type->isEmptyArray();
            // a call may fill it for the use that follows, or that is what it is given (`preg_match($r, $s, $x['k'])`)
            $counts = !SharedVariableVisitor::isPossibleWrite($write)
                || ($first_use !== null && $write->getStartFilePos() < $first_use);

            if ($counts && !$leaves_it_as_captured) {
                $closure_fills_it = true;
                break;
            }
        }

        $may_be_written = false;

        foreach ($writes as $write) {
            if (SharedVariableVisitor::isPossibleWrite($write)) {
                $may_be_written = true;
                continue;
            }

            $written_type = self::getWrittenType($statements_analyzer, $write, $var_name, $context);

            $is_unknown = $written_type->isMixed()
                || ($first_use !== null && SharedVariableVisitor::writesAnOffset($write, $var_name));

            if (!$closure_fills_it || !$is_unknown) {
                $type = Type::combineUnionTypes($type, $written_type, $statements_analyzer->codebase);
            }
        }

        // a call may take it by reference, which only matters when nothing else writes it and the closure tests it
        return $may_be_written && $is_tested && !$closure_fills_it && ($type->isNull() || $type->isEmptyArray())
            ? Type::getMixed()
            : $type;
    }

    /**
     * What the node leaves in the variable it writes, as far as it can be told before the node is analysed
     */
    private static function getWrittenType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node $write,
        string $var_name,
        Context $context,
    ): Union {
        if (SharedVariableVisitor::writesAnOffset($write, $var_name)) {
            return new Union([new TNonEmptyArray([Type::getArrayKey(), Type::getMixed()])]);
        }

        if ((!$write instanceof PhpParser\Node\Expr\Assign && !$write instanceof PhpParser\Node\Expr\AssignOp\Coalesce)
            || !$write->var instanceof PhpParser\Node\Expr\Variable
        ) {
            return Type::getMixed();
        }

        if ($write->expr instanceof PhpParser\Node\Expr\Closure
            || $write->expr instanceof PhpParser\Node\Expr\ArrowFunction
        ) {
            return new Union([new TNamedObject('Closure')]);
        }

        // `new self` is not resolved
        if ($write->expr instanceof PhpParser\Node\Expr\New_
            && $write->expr->class instanceof PhpParser\Node\Name
            && $write->expr->class->isSpecialClassName()
        ) {
            return Type::getMixed();
        }

        return SimpleTypeInferer::infer(
            $statements_analyzer->codebase,
            new NodeDataProvider(),
            $write->expr,
            $statements_analyzer->getAliases(),
            fq_classlike_name: $context->self,
        ) ?? Type::getMixed();
    }

    /**
     * `use ($a)` binds `$a` in the closure, to null when it is undefined
     *
     * @psalm-pure
     */
    private static function getBoundUseType(Union $type): Union
    {
        if (!$type->possibly_undefined && !$type->possibly_undefined_from_try) {
            return $type;
        }

        $type = $type->setPossiblyUndefined(false, false);

        if ($type->isNullable()) {
            return $type;
        }

        foreach ($type->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TNonEmptyMixed) {
                return $type->getBuilder()
                    ->addType(new TMixed($atomic->from_loop_isset, $atomic->from_docblock))
                    ->freeze();
            }

            if ($atomic instanceof TMixed) {
                return $type;
            }
        }

        return $type->getBuilder()->addType(new TNull())->freeze();
    }

    /**
     * Whether the id has a variable in an offset that the closure doesn't capture (`$a[$k]` with `use ($a)`): a
     * variable of that name in the closure is another one
     *
     * @param array<PhpParser\Node\ClosureUse> $uses
     * @psalm-capabilities read-props
     */
    private static function usesUncapturedVar(string $var_id, array $uses): bool
    {
        // a quoted key (`$a['$k']`) has no variable, and `A::$k` is a static property
        $unquoted_var_id = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/s", '', $var_id);
        preg_match_all('/(?<!:)\$\w+/', $unquoted_var_id, $matches);

        $captured_var_ids = ['$this'];

        foreach ($uses as $use) {
            if (is_string($use->var->name)) {
                $captured_var_ids[] = '$' . $use->var->name;
            }
        }

        return array_diff($matches[0] ?? [], $captured_var_ids) !== [];
    }

    /**
     * The type of a variable captured by a closure, as seen in its body. The value is shared with
     * the enclosing scope, so an object the enclosing scope created is not fresh in the closure:
     * the closure may be called more than once, and writing that object writes state that outlives
     * the call. Only the enclosing scope and the closure hold it, though, so it is state of the
     * closure, as the objects a class instance creates are its own. The same holds for the objects
     * in a captured array, for a capture by reference, and for a closure capturing state of the
     * closure it is created in.
     */
    private static function getCapturedType(Union $type): Union
    {
        (new CapturedValueVisitor())->traverse($type);
        // the closure may run once the list has changed
        (new KeyOfListReleaser(null))->traverse($type);

        return $type;
    }

    /**
     * The function-likes whose bodies a closure is created in (see TaintFlowGraph::addClosure())
     *
     * @return list<string>
     * @psalm-capabilities read-props
     */
    private static function getCreators(StatementsAnalyzer $statements_analyzer): array
    {
        $creators = [];
        $source = $statements_analyzer->getSource();

        while ($source instanceof FunctionLikeAnalyzer) {
            if ($source->body_taint_id !== null) {
                $creators[] = (string) DataFlowNode::getFunctionLikeOfArgument(
                    DataFlowNode::getForMethodArgument($source->body_taint_id, 0, $source->getStorage())->id,
                );
            }

            $source = $source instanceof ClosureAnalyzer ? $source->getSource() : null;

            if ($source instanceof StatementsAnalyzer) {
                $source = $source->getSource();
            }
        }

        return $creators;
    }

    /**
     * Records the nodes of the parameters of a closure and their sinks, for the calls that don't know which closure
     * they call (see TaintFlowGraph::addClosureParams())
     */
    private static function addParamsToGraph(
        TaintFlowGraph $graph,
        DataFlowNode $closure_node,
        self $closure_analyzer,
    ): void {
        $storage = $closure_analyzer->storage;
        $params = [];

        foreach ($storage->params as $offset => $param) {
            if ($param->location === null) {
                continue;
            }

            $param_node = DataFlowNode::getForMethodArgument($closure_analyzer->closure_id, $offset, $storage);
            $graph->addNode($param_node);
            FunctionCallReturnTypeFetcher::addParamSinks($graph, $param, $param_node);
            $params[$offset] = [$param_node->id, $param->name, $param->is_variadic];
        }

        if ($params !== []) {
            $graph->addClosureParams($closure_node, $params);
        }
    }

    /**
     * Drops parameter types and templates inferred from an earlier call, leaving what the closure declares.
     *
     * @psalm-capabilities read-props|write-props
     */
    public static function resetInferredParamTypes(FunctionLikeStorage $closure_storage): void
    {
        foreach ($closure_storage->params as $param_storage) {
            if ($param_storage->type_inferred) {
                $param_storage->type = $param_storage->signature_type;
                $param_storage->type_inferred = false;
            }
        }

        if ($closure_storage->template_types_inferred) {
            $closure_storage->template_types = null;
            $closure_storage->template_defaults = [];
            $closure_storage->template_types_inferred = false;
        }
    }

    /**
     * Trait closures share one storage across every class that uses the trait: drop parameter types
     * and templates inferred while analyzing another using class before analyzing closures in this range again.
     */
    public static function resetInferredParamTypesInRange(
        Codebase $codebase,
        string $file_path,
        int $start,
        int $end,
    ): void {
        if ($start < 0 || $end < $start || !$codebase->file_storage_provider->has($file_path)) {
            return;
        }

        $file_storage = $codebase->file_storage_provider->get($file_path);

        foreach ($file_storage->functions as $closure_id => $closure_storage) {
            if (str_ends_with($closure_id, ':-:closure')
                && $closure_storage->stmt_location !== null
                && $closure_storage->stmt_location->raw_file_start >= $start
                && $closure_storage->stmt_location->raw_file_end <= $end
            ) {
                self::resetInferredParamTypes($closure_storage);
            }
        }
    }

    /**
     * @param PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction $stmt
     */
    public static function analyzeExpression(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\FunctionLike $stmt,
        Context $context,
    ): bool {
        if ($stmt instanceof PhpParser\Node\Expr\Closure) {
            self::analyzeClosureUses($statements_analyzer, $stmt, $context);
        }

        /** @psalm-suppress MixedAssignment attribute values are untyped */
        $rebound = $stmt->getAttribute('psalm-closure-rebound');

        if ($rebound instanceof ReboundClosureScope) {
            $bound_this = $rebound->this_type;
            $bound_class = $rebound->scope;
        } else {
            $bound_this = self::resolveBoundThis($statements_analyzer->codebase, $stmt);
            $bound_class = $bound_this?->value;
        }

        $closure_analyzer = new ClosureAnalyzer($stmt, $statements_analyzer, $bound_class);

        $context->reads_of_unset_properties?->addThoseOfClosure($statements_analyzer, $stmt, $context);

        // Apart from what it captures, a closure sees the properties as they are declared, or what a readonly one
        // holds where the closure is made: the pass that collects initialisations would analyse it as the regular
        // analysis of the method did. The type of an argument depends on the call, which gives its parameters their
        // types.
        $analysed_closures = $stmt instanceof PhpParser\Node\Expr\Closure
            && $stmt->uses === []
            && !$context->inside_call
                ? $context->analysed_closures
                : null;

        if ($context->collect_initializations
            && isset($analysed_closures->types[$closure_analyzer->closure_id])
        ) {
            $statements_analyzer->node_data->setType(
                $stmt,
                $analysed_closures->types[$closure_analyzer->closure_id],
            );

            return true;
        }

        $use_context = new Context($bound_class ?? $context->self);

        if ($bound_this !== null) {
            $use_context->vars_in_scope['$this'] = new Union([$bound_this]);

            if ($rebound instanceof ReboundClosureScope
                && $rebound->is_enclosing_this
                && isset($context->vars_in_scope['$this'])
            ) {
                self::addReadonlyPropertyTypes(
                    $statements_analyzer->codebase,
                    $context->vars_in_scope['$this'],
                    $context->vars_in_scope,
                    $use_context,
                );
            }
        } elseif (!$rebound instanceof ReboundClosureScope) {
            $closure_analyzer->bindEnclosingThis($statements_analyzer, $context, $use_context);
        }

        if ($stmt instanceof PhpParser\Node\Expr\Closure) {
            $closure_analyzer->captureUses($statements_analyzer, $stmt, $context, $use_context);
        } else {
            self::captureReadVariables($statements_analyzer, $stmt, $context, $use_context);
        }

        self::forgetVarsNotCaptured($use_context);

        self::inheritEnvironment($context, $use_context);

        $use_context->calling_method_id = $context->calling_method_id;
        $use_context->calling_function_id = $context->calling_function_id;

        $byref_vars = [];
        $code_use_graph = $statements_analyzer->codebase->code_use_graph;
        $code_use_graph->enterEscapingCode();
        try {
            $closure_analyzer->analyze($use_context, $statements_analyzer->node_data, $context, false, $byref_vars);
        } finally {
            $code_use_graph->leaveEscapingCode();
        }

        $storage = $closure_analyzer->getFunctionLikeStorage($statements_analyzer);

        foreach ($byref_vars as $key => $value) {
            $value = CallableTemplates::atOwnBounds($statements_analyzer->codebase, $value, $storage);

            // the variable is shared with the closure, but is still this scope's own unless it
            // was a reference already
            $context->vars_in_scope[$key] = $value->setByRef($context->vars_in_scope[$key]->by_ref ?? false);

            // the closure may change it whenever it is called, if it writes it
            if (isset($closure_analyzer->captured_by_ref_writes[$key])) {
                $context->removeVarFromConflictingClauses($key, $context->vars_in_scope[$key], $statements_analyzer);
            }
        }

        $closure_analyzer->signalByRefWrites($statements_analyzer, $stmt, $context, $use_context);

        // creating a closure is not an effect: its capabilities are carried by its type and are
        // required where it is called or passed. Only the purity inference of the enclosing
        // function-like still follows the closure's final level, as if it were called.
        $statements_analyzer->signalMutationOnlyInferred(
            Capabilities::NONE,
            $closure_analyzer->storage,
            false,
            $closure_analyzer->getMutationNodeId(),
        );

        $closure_type = $statements_analyzer->node_data->getType($stmt) ?? Type::getClosure();

        // the names of type variables only mean something in the analysis that made them
        if ($analysed_closures !== null
            && !$context->collect_initializations
            && !(new ContainsTypeVariableVisitor())->isIn($closure_type)
        ) {
            $analysed_closures->types[$closure_analyzer->closure_id] = $closure_type;
        }

        $graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        if ($graph !== null) {
            $closure_node = self::addClosureToGraph($graph, $statements_analyzer, $stmt, $closure_analyzer);
            $closure_type = $closure_type->addParentNodes([$closure_node->id => $closure_node]);
        }

        $statements_analyzer->node_data->setType($stmt, $closure_type);

        return true;
    }

    /**
     * Gives the closure the `$this` of the scope it is made in, and what is known of the properties when it is called
     */
    private function bindEnclosingThis(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        Context $use_context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $enclosing_this_type = $context->vars_in_scope['$this'] ?? null;

        // in a static closure, `$this` is an InvalidScope: where it is suppressed, `$this` keeps its type
        if (!$statements_analyzer->isStatic()) {
            if ($enclosing_this_type !== null) {
                $use_context->vars_in_scope['$this'] = self::getCapturedType($enclosing_this_type);
            } elseif ($context->self) {
                // as in a method, `$this` of a property hook has the templates of the class
                $use_context->vars_in_scope['$this'] = new Union([ClassAnalyzer::getThisObjectType(
                    $codebase->classlike_storage_provider->get($context->self),
                    $context->self,
                    true,
                )]);
            }
        }

        // in a static method or closure, where `$this` has no type, a suppressed InvalidScope still reads the declared
        // types
        $takes_this_properties = !$this->function->static || $statements_analyzer->isStatic();

        $this_property_types = [];

        if ($takes_this_properties) {
            foreach ($context->vars_in_scope as $var_id => $type) {
                if (str_starts_with($var_id, '$this->')) {
                    $this_property_types[$var_id] = $type;
                    $use_context->vars_in_scope[$var_id] = $type;
                }
            }

            foreach ($context->vars_possibly_in_scope as $var_id => $_) {
                if (str_starts_with($var_id, '$this->')) {
                    $use_context->vars_possibly_in_scope[$var_id] = true;
                }
            }
        }

        if ($context->self !== null && $codebase->classlike_storage_provider->has($context->self)) {
            ClassAnalyzer::addContextProperties(
                $statements_analyzer,
                $codebase->classlike_storage_provider->get($context->self),
                $use_context,
                $context->self,
                $statements_analyzer->getParentFQCLN(),
                false,
                $takes_this_properties,
            );
        }

        if ($enclosing_this_type === null) {
            return;
        }

        self::addReadonlyPropertyTypes($codebase, $enclosing_this_type, $this_property_types, $use_context);
    }

    /**
     * A readonly property holds in the closure what it held where the closure is made, the others what they are
     * declared as. One that is not initialized there (`!isset($this->a)`) may be when the closure is called.
     *
     * @param array<string, Union> $types the types where the closure is made, by variable id
     */
    private static function addReadonlyPropertyTypes(
        Codebase $codebase,
        Union $enclosing_this_type,
        array $types,
        Context $use_context,
    ): void {
        foreach ($types as $var_id => $type) {
            if (str_starts_with($var_id, '$this->')
                && !$type->isNever()
                && self::isReadonlyPropertyOf($codebase, $enclosing_this_type, substr($var_id, strlen('$this->')))
            ) {
                $use_context->vars_in_scope[$var_id] = self::getCapturedType($type);
            }
        }
    }

    /**
     * Gives the closure the variables of its `use`, and what is known of their offsets and properties
     */
    private function captureUses(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Closure $stmt,
        Context $context,
        Context $use_context,
    ): void {
        foreach ($stmt->uses as $use) {
            if (!is_string($use->var->name)) {
                continue;
            }

            $use_var_id = '$' . $use->var->name;

            if ($use_var_id === '$argv') {
                VariableFetchAnalyzer::taintArgv($statements_analyzer, $context, $use->var);
            }

            if ($context->hasVariable($use_var_id)) {
                $captured_type = $context->vars_in_scope[$use_var_id];
                self::addClosureUsePaths($statements_analyzer, $captured_type);
                $captured_type = self::getCapturedType(self::getBoundUseType($captured_type));
            } else {
                $captured_type = Type::getMixed();
            }

            if ($use->byRef) {
                $use_context->vars_in_scope[$use_var_id] = $this->widenCapturedByRef(
                    $use_var_id,
                    $captured_type,
                    $captured_type->isNull() || $captured_type->isEmptyArray()
                        ? self::addTypesWrittenToSharedVariable(
                            $statements_analyzer,
                            $stmt,
                            $use->var->name,
                            $captured_type,
                            $context,
                        )
                        : $captured_type,
                )->setByRef(true);

                $use_context->references_to_external_scope[$use_var_id] = true;

                if (isset($context->bound_globals[$use_var_id])) {
                    $use_context->bound_globals[$use_var_id] = $context->bound_globals[$use_var_id];
                }

                // shared with the enclosing scope, plus what that scope needs to write it
                $use_context->captured_by_ref[$use_var_id]
                    = AssignmentAnalyzer::getExternalWriteCapabilities($context, $use_var_id);
            } else {
                $use_context->vars_in_scope[$use_var_id] = $captured_type;
            }

            $use_context->vars_possibly_in_scope[$use_var_id] = true;

            $use_var_prefix_length = strlen($use_var_id);

            foreach ($context->vars_in_scope as $var_id => $type) {
                if (str_starts_with($var_id, $use_var_id)
                    && strspn($var_id, '[-', $use_var_prefix_length, 1) === 1
                    && !self::usesUncapturedVar($var_id, $stmt->uses)
                ) {
                    $captured_type = self::getCapturedType($type);
                    $use_context->vars_in_scope[$var_id] = $use->byRef
                        ? $this->widenCapturedByRef($var_id, $captured_type, $captured_type)
                        : $captured_type;
                    $use_context->vars_possibly_in_scope[$var_id] = true;
                }
            }
        }
    }

    /**
     * The type the closure sees for a variable captured by reference, or for one of its offsets or properties: the
     * enclosing scope can change it after the closure is created, so the value it held at that point says nothing
     * about the value the closure sees
     *
     * @param Union $type $captured_type, joined with what else the variable is known to be given
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function widenCapturedByRef(string $var_id, Union $captured_type, Union $type): Union
    {
        $type = self::widenLiterals($type);

        if ($type->getId() !== $captured_type->getId()) {
            $this->captured_by_ref_enclosing_types[$var_id] = $captured_type;
        }

        return $type;
    }

    /**
     * Gives an arrow function the variables of the enclosing scope it reads, and what is known of their offsets and
     * properties
     */
    private static function captureReadVariables(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ArrowFunction $stmt,
        Context $context,
        Context $use_context,
    ): void {
        $param_var_ids = self::getParamVarIds($stmt);

        foreach (ShortClosureVisitor::getCapturedVariables($stmt) as $use_var_id => $_) {
            $use_context->vars_possibly_in_scope[$use_var_id] = true;

            if (!$context->hasVariable($use_var_id)) {
                // `extract()` may have defined it
                if (!$context->check_variables && !VariableFetchAnalyzer::isSuperGlobal($use_var_id)) {
                    $use_context->vars_in_scope[$use_var_id] = Type::getMixed();
                }

                continue;
            }

            if ($use_var_id === '$argv') {
                VariableFetchAnalyzer::taintArgv($statements_analyzer, $context, $stmt);
            }

            $use_type = $context->vars_in_scope[$use_var_id];
            $use_context->vars_in_scope[$use_var_id] = self::getCapturedType($use_type);
            self::addClosureUsePaths($statements_analyzer, $use_type);

            $property_prefix = $use_var_id . '->';
            $offset_prefix = $use_var_id . '[';

            // what is known of a readonly property holds in the closure, unless it is not initialized yet; a deeper
            // path goes through a value that may change. The offsets of an array hold too, the closure has its own
            // copy.
            foreach ($context->vars_in_scope as $var_id => $type) {
                if ((str_starts_with($var_id, $property_prefix)
                        && !$type->isNever()
                        && self::isReadonlyPropertyOf(
                            $statements_analyzer->codebase,
                            $use_type,
                            substr($var_id, strlen($property_prefix)),
                        ))
                    || (str_starts_with($var_id, $offset_prefix)
                        && self::isOffsetOfArray($context, $use_var_id, $var_id, $param_var_ids))
                ) {
                    $use_context->vars_in_scope[$var_id] = self::getCapturedType($type);
                    $use_context->vars_possibly_in_scope[$var_id] = true;
                }
            }
        }
    }

    /**
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function getParamVarIds(PhpParser\Node\Expr\Closure|PhpParser\Node\Expr\ArrowFunction $stmt): array
    {
        $param_var_ids = [];

        foreach ($stmt->params as $param) {
            if ($param->var instanceof PhpParser\Node\Expr\Variable && is_string($param->var->name)) {
                $param_var_ids['$' . $param->var->name] = true;
            }
        }

        return $param_var_ids;
    }

    /**
     * The closure uses the value of a variable of the enclosing scope
     */
    private static function addClosureUsePaths(StatementsAnalyzer $statements_analyzer, Union $type): void
    {
        if (!$statements_analyzer->data_flow_graph) {
            return;
        }

        foreach ($type->parent_nodes as $parent_node) {
            $statements_analyzer->data_flow_graph->addPath(
                $parent_node,
                DataFlowNode::getForClosureUse(),
                'closure-use',
            );
        }
    }

    /**
     * With `$type = gettype($a)` captured, the `$a` of the closure is another variable unless it is captured by value
     */
    private static function forgetVarsNotCaptured(Context $use_context): void
    {
        foreach ($use_context->vars_in_scope as $var_id => $type) {
            foreach ($type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof DependentType
                    && (!isset($use_context->vars_in_scope[$atomic_type->getVarId()])
                        || isset($use_context->captured_by_ref[$atomic_type->getVarId()]))
                ) {
                    $type = Context::getTypeIndependentOf($type, $atomic_type->getVarId(), true);
                    $use_context->vars_in_scope[$var_id] = $type;
                }
            }
        }
    }

    /**
     * A closure runs on the PHP version and in the SAPI of the code creating it, with the extensions, the classes and
     * the functions that code checked by name and the constants it defined
     */
    private static function inheritEnvironment(Context $context, Context $use_context): void
    {
        $use_context->in_cli_only_class = $context->in_cli_only_class;

        foreach ([
            Context::PHP_VERSION_ID_VAR_ID,
            Context::PHP_SAPI_VAR_ID,
        ] as $var_id) {
            if (isset($context->vars_in_scope[$var_id])) {
                $use_context->vars_in_scope[$var_id] = $context->vars_in_scope[$var_id];
            }
        }

        foreach ($context->vars_in_scope as $var_id => $type) {
            if (Context::isSymbolCheckVarId($var_id)) {
                $use_context->vars_in_scope[$var_id] = $type;
            }
        }

        $use_context->phantom_classes = $context->phantom_classes;
        $use_context->phantom_functions = $context->phantom_functions;
    }

    /**
     * The closure writes variables it shares with the scope it is made in: when such a variable is itself shared with
     * somewhere else, that scope is what lets the closure write there
     */
    private function signalByRefWrites(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        Context $context,
        Context $use_context,
    ): void {
        foreach ($this->captured_by_ref_writes as $var_id => $_) {
            $required = $use_context->captured_by_ref[$var_id] ?? Capabilities::NONE;

            if ($required === Capabilities::NONE) {
                continue;
            }

            // in an enclosing closure, writing a variable that closure captured by reference too
            $enclosing_closure = $statements_analyzer->getSource();
            $enclosing_closure = $enclosing_closure instanceof self && isset($context->captured_by_ref[$var_id])
                ? $enclosing_closure
                : null;

            if ($enclosing_closure !== null) {
                $enclosing_closure->signalling_by_ref_capture = true;
                $enclosing_closure->captured_by_ref_writes[$var_id] = true;
            }

            $statements_analyzer->signalMutation(
                $required,
                $context,
                'variable ' . $var_id . ' captured by reference, written by the closure,',
                ImpureByReferenceAssignment::class,
                $stmt,
            );

            if ($enclosing_closure !== null) {
                $enclosing_closure->signalling_by_ref_capture = false;
            }
        }
    }

    /**
     * The closure holds what calling it gives, for the calls that don't know which closure they call, e.g. of one a
     * function-like returns (see FunctionCallAnalyzer::taintCallOfUnknownCallable()). That isn't what is called: the
     * code of the closure isn't user input.
     */
    private static function addClosureToGraph(
        TaintFlowGraph $graph,
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $stmt,
        self $closure_analyzer,
    ): DataFlowNode {
        $closure_return_node = DataFlowNode::getForMethodReturn(
            $closure_analyzer->closure_id,
            $closure_analyzer->storage,
        );
        $closure_node = DataFlowNode::getForAssignment('closure', new CodeLocation($statements_analyzer, $stmt));
        $graph->addNode($closure_return_node);
        $graph->addNode($closure_node);
        $graph->addClosure($closure_node, self::getCreators($statements_analyzer));
        self::addParamsToGraph($graph, $closure_node, $closure_analyzer);
        $statements_analyzer->variable_use_graph?->addTaintOnlySource($closure_node);
        $graph->addPath($closure_return_node, $closure_node, 'closure', 0, TaintKind::INPUT_CALLABLE);

        return $closure_node;
    }

    /**
     * The closures `$c(...)` and `Closure::fromCallable($c)` make of a callable value, each calling its function or
     * method, and the data flow nodes of what a call of them takes from the value: the object of a method, or the
     * value itself when the target of the callable isn't known. Only the value was chosen by the client, not the
     * closure, so a call of it is no callable sink.
     *
     * @return array{list<TClosure>, array<string, DataFlowNode>}|null null when a type of the value isn't callable,
     *                                                                  unless those are skipped
     */
    public static function getClosuresOfCallable(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr $stmt,
        Union $input_type,
        bool $skip_uncallable,
    ): ?array {
        $codebase = $statements_analyzer->getCodebase();
        $closure_types = [];
        $parent_nodes = [];

        foreach ($input_type->getAtomicTypes() as $atomic_type) {
            // the closure of a method holds its object, whose `$this` its call takes
            // (see FunctionCallReturnTypeFetcher::taintCallableReceiver())
            $parent_nodes += match (true) {
                $atomic_type instanceof TNamedObject, $atomic_type instanceof TCallable => $input_type->parent_nodes,
                $atomic_type instanceof TKeyedArray => $atomic_type->properties[0]->parent_nodes ?? [],
                default => [],
            };

            if ($atomic_type instanceof TClosure) {
                $closure_types[] = $atomic_type;

                continue;
            }

            $candidate_callable = CallableTypeComparator::getCallableFromAtomic(
                $codebase,
                $atomic_type,
                null,
                $statements_analyzer,
                $context,
                true,
            );

            if ($candidate_callable) {
                $closure_types[] = new TClosure(
                    $candidate_callable->params,
                    $candidate_callable->return_type,
                    $candidate_callable->purity,
                    callable_id: $candidate_callable->callable_id,
                    templates: $candidate_callable->templates,
                );
            } elseif (!$skip_uncallable) {
                return null;
            }
        }

        if ($parent_nodes === [] || $statements_analyzer->data_flow_graph === null) {
            return [$closure_types, []];
        }

        $closure_node = DataFlowNode::getForAssignment(
            'closure-of-callable',
            new CodeLocation($statements_analyzer, $stmt),
        );
        $statements_analyzer->data_flow_graph->addNode($closure_node);

        foreach ($parent_nodes as $parent_node) {
            $statements_analyzer->data_flow_graph->addPath(
                $parent_node,
                $closure_node,
                'closure-of-callable',
                0,
                TaintKind::INPUT_CALLABLE,
            );
        }

        return [$closure_types, [$closure_node->id => $closure_node]];
    }

    /**
     * Whether every class the type can be has the readonly property of that name
     *
     * @psalm-capabilities read-props
     */
    private static function isReadonlyPropertyOf(Codebase $codebase, Union $type, string $property_name): bool
    {
        if (!preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $property_name)) {
            return false;
        }

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (!$atomic_type instanceof TNamedObject) {
                return false;
            }

            if (!$codebase->classlike_storage_provider->has($atomic_type->value)) {
                return false;
            }

            $property_storage = $codebase->properties->findStorage($atomic_type->value . '::$' . $property_name);

            // a private method of the class may still write it
            if ($property_storage === null
                || !$property_storage->readonly
                || $property_storage->allow_private_mutation
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the path only goes through arrays the closure copies, with keys that are literals or variables no
     * parameter hides
     *
     * @param array<string, true> $param_var_ids
     * @psalm-capabilities read-props
     */
    private static function isOffsetOfArray(
        Context $context,
        string $array_var_id,
        string $var_id,
        array $param_var_ids,
    ): bool {
        // read when the closure is called
        if (VariableFetchAnalyzer::isSuperGlobal($array_var_id)) {
            return false;
        }

        while ($array_var_id !== $var_id) {
            if (!isset($context->vars_in_scope[$array_var_id])
                || !$context->vars_in_scope[$array_var_id]->isArray()
                || !preg_match(
                    '/^\[(\'(?:[^\'\\\\]|\\\\.)*\'|-?\d+|\$\w+)\]/s',
                    substr($var_id, strlen($array_var_id)),
                    $matches,
                )
                || isset($param_var_ids[$matches[1]])
            ) {
                return false;
            }

            $array_var_id .= $matches[0];

            // the copy of an array shares the items bound by reference
            if (isset($context->references_in_scope[$array_var_id])
                || ($context->referenced_counts[$array_var_id] ?? 0) !== 0
            ) {
                return false;
            }
        }

        return true;
    }

    private static function analyzeClosureUses(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Closure $stmt,
        Context $context,
    ): void {
        $param_var_ids = self::getParamVarIds($stmt);
        $read_variables = null;

        foreach ($stmt->uses as $use) {
            if (!is_string($use->var->name)) {
                continue;
            }

            $use_var_id = '$' . $use->var->name;

            if (isset($param_var_ids[$use_var_id])) {
                IssueBuffer::maybeAdd(
                    new DuplicateParam(
                        'Closure use duplicates param name ' . $use_var_id,
                        new CodeLocation($statements_analyzer, $use->var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }

            // capturing by reference defines the variable (as null) in the enclosing scope
            if ($use->byRef) {
                $read_variables ??= ReadVariablesVisitor::collect($stmt->stmts);

                $statements_analyzer->markCapturedByReference(
                    $use_var_id,
                    $read_variables->mayReadAny([$use_var_id => true]),
                );

                continue;
            }

            if ($context->hasVariable($use_var_id)) {
                self::checkPossiblyUndefinedUse(
                    $statements_analyzer,
                    $use,
                    $use_var_id,
                    $context->vars_in_scope[$use_var_id],
                );

                continue;
            }

            if ($use_var_id === '$argv' || $use_var_id === '$argc') {
                continue;
            }

            $first_appearance = isset($context->vars_possibly_in_scope[$use_var_id]) || !$context->check_variables
                ? $statements_analyzer->getFirstAppearance($use_var_id)
                : null;

            if ($first_appearance) {
                IssueBuffer::maybeAdd(
                    new PossiblyUndefinedVariable(
                        'Possibly undefined variable ' . $use_var_id . ', first seen on line ' .
                            $first_appearance->getLineNumber(),
                        new CodeLocation($statements_analyzer, $use->var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );

                // the closure reads what the enclosing scope assigned to the variable on some path
                if ($statements_analyzer->data_flow_graph) {
                    foreach ($statements_analyzer->getUnusedVarLocations() as [$var_id, $original_location]) {
                        if ($var_id === $use_var_id) {
                            $statements_analyzer->data_flow_graph->addPath(
                                DataFlowNode::getForAssignment($var_id, $original_location),
                                DataFlowNode::getForClosureUse(),
                                'closure-use',
                            );
                        }
                    }
                }
            } elseif ($context->check_variables) {
                IssueBuffer::maybeAdd(
                    new UndefinedVariable(
                        'Cannot find referenced variable ' . $use_var_id,
                        new CodeLocation($statements_analyzer, $use->var),
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    private static function checkPossiblyUndefinedUse(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\ClosureUse $use,
        string $use_var_id,
        Union $use_type,
    ): void {
        if ($use_type->possibly_undefined_from_try) {
            $origin = ' defined in try block';
        } elseif ($use_type->possibly_undefined) {
            // extract() defines variables without a first appearance
            $first_appearance = $statements_analyzer->getFirstAppearance($use_var_id);
            $origin = $first_appearance ? ', first seen on line ' . $first_appearance->getLineNumber() : '';
        } else {
            return;
        }

        IssueBuffer::maybeAdd(
            new PossiblyUndefinedVariable(
                'Possibly undefined variable ' . $use_var_id . $origin,
                new CodeLocation($statements_analyzer, $use->var),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }
}
