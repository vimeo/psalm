<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call\Method;

use Exception;
use PDOException;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\InheritedMethodTaints;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\FunctionCallReturnTypeFetcher;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ReturnTypeVariables;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CombinedFlowGraph;
use Psalm\Internal\Codebase\ConditionalTaintSinks;
use Psalm\Internal\Codebase\ConditionalTaintSources;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\Methods;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\Codebase\VariableUseGraph;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeVariableTracker;
use Psalm\Internal\TypeVisitor\CallerStaticResolver;
use Psalm\Internal\TypeVisitor\StaticConstantClassSetter;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

use function array_any;
use function array_values;
use function count;
use function in_array;
use function strtolower;

/**
 * @psalm-import-type CallSpecializedOverride from TaintFlowGraph
 * @internal
 */
final class MethodCallReturnTypeFetcher
{
    /**
     * An intersection with a final class can only be that class
     *
     * @psalm-capabilities read-props
     */
    public static function isFinalReceiver(Codebase $codebase, ?Atomic $static_type): bool
    {
        if (!$static_type instanceof TNamedObject) {
            return false;
        }

        return array_any(
            [$static_type, ...$static_type->extra_types],
            static fn(Atomic $receiver_part): bool => $receiver_part instanceof TNamedObject
                && $codebase->classlike_storage_provider->has($receiver_part->value)
                && $codebase->classlike_storage_provider->get($receiver_part->value)->final,
        );
    }

    /**
     * Whether `static` in the signature of a method called on the receiver is the receiver's own class: the receiver
     * isn't late static itself (`$e`, unlike `$this`), or it can only be its final class. A receiver that isn't a
     * named object (a template) binds it only when the called class is final, which the callers check on its storage
     *
     * @psalm-capabilities read-props
     */
    public static function bindsStaticToReceiverClass(Codebase $codebase, ?Atomic $static_type): bool
    {
        return $static_type instanceof TNamedObject
            && (!$static_type->is_static || self::isFinalReceiver($codebase, $static_type));
    }

    /**
     * What `static` stands for in a static method called on $receiver: the method has no instance, so it is the class
     * of the receiver without its type arguments (`$b::make()` and `$b->make()` with `Box<DateTime> $b` are `Box`)
     *
     * @psalm-pure
     */
    public static function getStaticMethodReceiver(TNamedObject $receiver): TNamedObject
    {
        $extra_types = [];
        foreach ($receiver->extra_types as $key => $member) {
            if ($member instanceof TNamedObject) {
                $member = self::getStaticMethodReceiver($member);
                $key = $member->getKey();
            }

            $extra_types[$key] = $member;
        }

        if (!$receiver instanceof TGenericObject) {
            return $receiver->setIntersectionTypes($extra_types);
        }

        return (new TNamedObject(
            $receiver->value,
            $receiver->is_static,
            false,
            $extra_types,
            $receiver->from_docblock,
        ))->setIsStatic($receiver->is_static, $receiver->is_static_resolved);
    }

    /**
     * The return type of a method with its templates bound and its `static` resolved to the receiver
     *
     * @param TNamedObject|TTemplateParam|null $static_type
     */
    private static function bindReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Union $return_type,
        TemplateResult $template_result,
        MethodIdentifier $method_id,
        ?FunctionLikeStorage $overload,
        ?string $self_fq_class_name,
        ?Atomic $static_type,
        ?string $parent_class,
        bool $final_receiver,
    ): Union {
        $codebase = $statements_analyzer->codebase;

        if ($template_result->lower_bounds) {
            // the other `static` stay as they are until the templates are bound
            if ($static_type instanceof TNamedObject && $static_type->definite_class && !$static_type->is_static) {
                (new StaticConstantClassSetter($static_type->value))->traverse($return_type);
            }

            $return_type = TypeExpander::expandUnion(
                $codebase,
                $return_type,
                $method_id->fq_class_name,
                null,
                $parent_class,
                true,
                false,
                $final_receiver,
                true,
            );
        }

        return TypeExpander::expandUnion(
            $codebase,
            self::getCallReturnType(
                $statements_analyzer,
                $stmt,
                $return_type,
                $template_result,
                $method_id,
                $overload,
            ),
            $self_fq_class_name,
            $static_type,
            $parent_class,
            true,
            false,
            $final_receiver,
            true,
        );
    }

    /**
     * @param  TNamedObject|TTemplateParam|null  $static_type
     * @param list<PhpParser\Node\Arg> $args
     * @param ?non-empty-list<Union> $premixin_type_params the template params of the class of `$premixin_method_id`
     */
    public static function fetch(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        ?MethodIdentifier $declaring_method_id,
        MethodIdentifier $premixin_method_id,
        string $cased_method_id,
        Atomic $lhs_type_part,
        ?Atomic $static_type,
        array $args,
        TemplateResult $template_result,
        ?FunctionLikeStorage $overload = null,
        ?array $premixin_type_params = null,
    ): Union {
        $class_storage = $codebase->methods->getClassLikeStorageForMethod($method_id);
        $method_storage = ($class_storage->methods[$method_id->method_name] ?? null);
        $parent_class = $codebase->methods->getParentClassInSignature($method_id);
        $final_receiver = self::bindsStaticToReceiverClass($codebase, $static_type);

        if ($static_type instanceof TNamedObject && $method_storage !== null && $method_storage->is_static) {
            $static_type = self::getStaticMethodReceiver($static_type);
        }

        if ($stmt->isFirstClassCallable()) {
            return self::getClosureOfCall(
                $statements_analyzer,
                $stmt,
                $context,
                $method_id,
                $method_storage,
                $static_type,
                $template_result,
                $parent_class,
                $final_receiver,
            );
        }

        $return_type = self::getReturnTypeOfProvider(
            $statements_analyzer,
            $stmt,
            $context,
            $premixin_method_id,
            $premixin_type_params,
        );

        if (!$return_type) {
            // the code of an exception is an int, unless a provider of its class says otherwise: through a `@mixin`,
            // also a provider of the mixin or of the class declaring the method
            $get_code_is_an_int = self::isGetCodeOfIntCode($codebase, $method_id, $static_type);

            if ($get_code_is_an_int && $premixin_method_id === $method_id) {
                return Type::getInt();
            }

            $return_type = self::getReturnTypeOfMixinOrDeclaringClass(
                $statements_analyzer,
                $stmt,
                $context,
                $method_id,
                $declaring_method_id,
                $premixin_method_id,
                $lhs_type_part,
            );

            if (!$return_type && $get_code_is_an_int) {
                return Type::getInt();
            }
        }

        if (!$return_type) {
            $call_map_id = (string) ($declaring_method_id ?? $method_id);
            $method_name = $method_id->method_name;

            // Enum factories and cases() need value-dependent resolution, not the interface's generic static type.
            if (Methods::isInCallMap($codebase->classlike_storage_provider, $declaring_method_id ?? $method_id)
                && !(in_array($method_name, ['cases', 'from', 'tryfrom'], true)
                    && $codebase->classlike_storage_provider->get($method_id->fq_class_name)->is_enum)
            ) {
                $return_type = self::getReturnTypeOfBuiltin(
                    $statements_analyzer,
                    $stmt,
                    $method_id,
                    $call_map_id,
                    $template_result->lower_bounds || $class_storage->stubbed ? $method_storage?->return_type : null,
                    $static_type,
                    $template_result,
                    $parent_class,
                    $final_receiver,
                );
            } else {
                $self_fq_class_name = $method_id->fq_class_name;

                $return_type = $codebase->methods->getMethodReturnType(
                    $codebase,
                    $method_id,
                    $self_fq_class_name,
                    $statements_analyzer,
                    $args,
                    $template_result,
                );

                $return_type = $overload->return_type ?? $return_type;

                if ($return_type) {
                    $return_type = self::bindReturnType(
                        $statements_analyzer,
                        $stmt,
                        $return_type,
                        $template_result,
                        $method_id,
                        $overload,
                        $self_fq_class_name,
                        $static_type,
                        $parent_class,
                        $final_receiver,
                    );

                    self::checkExternallyDefinedReturnType(
                        $statements_analyzer,
                        $stmt,
                        $context,
                        $method_id,
                        $return_type,
                    );
                } else {
                    $return_type = $method_name === '__tostring' ? Type::getString() : Type::getMixed();
                }
            }

            $return_type = TypeVariableTracker::resolveTypeVariables($return_type, $codebase);
        }

        $return_type = self::getCasesOfAnInstance($declaring_method_id ?? $method_id, $return_type);

        return self::taintReturnType(
            $statements_analyzer,
            $stmt,
            $context,
            $method_id,
            $declaring_method_id,
            $cased_method_id,
            $args,
            $template_result,
            $return_type,
        );
    }

    /**
     * The return type of a `cases()` called on an instance: an enum with an instance has a case, so it isn't empty
     *
     * @psalm-capabilities read-props
     */
    public static function getCasesOfAnInstance(MethodIdentifier $declaring_method_id, Union $return_type): Union
    {
        if ($declaring_method_id->method_name !== 'cases'
            || !in_array(strtolower($declaring_method_id->fq_class_name), ['unitenum', 'backedenum'], true)
        ) {
            return $return_type;
        }

        $types = [];

        foreach ($return_type->getAtomicTypes() as $atomic) {
            $types[] = $atomic instanceof TKeyedArray && $atomic->is_list ? $atomic->setNonEmpty() : $atomic;
        }

        return $return_type->setTypes($types);
    }

    /**
     * The closure a first-class callable of a method gives (`$object->method(...)`)
     *
     * @param  TNamedObject|TTemplateParam|null  $static_type
     */
    private static function getClosureOfCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        ?MethodStorage $method_storage,
        ?Atomic $static_type,
        TemplateResult $template_result,
        ?string $parent_class,
        bool $final_receiver,
    ): Union {
        if (!$method_storage) {
            return Type::getClosure();
        }

        $codebase = $statements_analyzer->codebase;

        [$closure, $method_template_types] = self::getInheritedClosure(
            $codebase,
            $method_id,
            $method_storage,
            $statements_analyzer,
        );

        $closure_type = self::getFirstClassCallableType(
            $codebase,
            $stmt,
            $closure,
            $template_result,
            $method_template_types,
            $codebase->methods->getAppearingMethodId($method_id)->fq_class_name ?? $method_id->fq_class_name,
            $static_type,
            $parent_class,
            $final_receiver,
            true,
        );

        // the closure holds the object, whose `$this` its call takes
        // (see FunctionCallReturnTypeFetcher::taintCallableReceiver())
        if ($method_storage->specialize_call
            && !$method_storage->is_static
            && $statements_analyzer->getTaintFlowGraphWithSuppressed()
        ) {
            $closure_type = $closure_type->setParentNodes(
                self::getReceiverParentNodes($statements_analyzer, $stmt->var, $context),
            );
        }

        return $closure_type;
    }

    /**
     * The return type of a builtin method, from its stub ($stubbed_return_type) or else from the call map
     *
     * @param  TNamedObject|TTemplateParam|null  $static_type
     */
    private static function getReturnTypeOfBuiltin(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        MethodIdentifier $method_id,
        string $call_map_id,
        ?Union $stubbed_return_type,
        ?Atomic $static_type,
        TemplateResult $template_result,
        ?string $parent_class,
        bool $final_receiver,
    ): Union {
        $return_type = $stubbed_return_type
            ? self::getCallReturnType(
                $statements_analyzer,
                $stmt,
                $stubbed_return_type,
                $template_result,
                $method_id,
            )
            : InternalCallMapHandler::getCallablesFromCallMap($call_map_id)[0]->return_type ?? null;

        if ($return_type === null) {
            throw new UnexpectedValueException('Shouldn’t get here');
        }

        if ($return_type->isFalsable()) {
            $return_type = $return_type->setProperties(['ignore_falsable_issues' => true]);
        }

        return TypeExpander::expandUnion(
            $statements_analyzer->codebase,
            $return_type,
            $method_id->fq_class_name,
            $static_type,
            $parent_class,
            true,
            false,
            $final_receiver,
            true,
        );
    }

    /**
     * The return type a return type provider of the class of the method gives, if there is one
     *
     * @param ?non-empty-list<Union> $type_params
     */
    public static function getReturnTypeOfProvider(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        ?array $type_params,
    ): ?Union {
        $return_type_provider = $statements_analyzer->codebase->methods->return_type_provider;

        if (!$return_type_provider->has($method_id->fq_class_name)) {
            return null;
        }

        return $return_type_provider->getReturnType(
            $statements_analyzer,
            $method_id->fq_class_name,
            $method_id->method_name,
            $stmt,
            $context,
            new CodeLocation($statements_analyzer, $stmt->name),
            $type_params,
        );
    }

    /**
     * Whether the receiver is an intersection with a PDOException or one of its children
     *
     * @psalm-capabilities read-props
     */
    private static function isIntersectedWithPdoException(Codebase $codebase, ?Atomic $static_type): bool
    {
        if (!$static_type instanceof TNamedObject || !$static_type->extra_types) {
            return false;
        }

        return array_any(
            [$static_type, ...$static_type->getIntersectionTypes()],
            static fn(Atomic $part): bool => $part instanceof TNamedObject
                && (strtolower($part->value) === strtolower(PDOException::class)
                    || ($codebase->classlike_storage_provider->has($part->value)
                        && $codebase->classExtends($part->value, PDOException::class))),
        );
    }

    /**
     * Whether the call is of getCode() on exceptions with an int code: those of `Exception` and `RuntimeException`
     * themselves, of `PDOException` and its children, and of an intersection with one of them, can have another
     *
     * @psalm-capabilities read-props
     */
    private static function isGetCodeOfIntCode(
        Codebase $codebase,
        MethodIdentifier $method_id,
        ?Atomic $static_type,
    ): bool {
        $fq_class_name = $method_id->fq_class_name;

        return $method_id->method_name === 'getcode'
            && $fq_class_name !== Exception::class
            && $fq_class_name !== RuntimeException::class
            && $fq_class_name !== PDOException::class
            && (
                $codebase->classImplements($fq_class_name, Throwable::class)
                || $codebase->interfaceExtends($fq_class_name, Throwable::class)
            )
            && !$codebase->classExtends($fq_class_name, PDOException::class)
            && !self::isIntersectedWithPdoException($codebase, $static_type);
    }

    /**
     * What the provider of the mixin the method was found on gives the call, or else the provider of the class
     * declaring the method
     */
    private static function getReturnTypeOfMixinOrDeclaringClass(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        ?MethodIdentifier $declaring_method_id,
        MethodIdentifier $premixin_method_id,
        Atomic $lhs_type_part,
    ): ?Union {
        $return_type_provider = $statements_analyzer->codebase->methods->return_type_provider;
        $fq_class_name = $method_id->fq_class_name;
        $type_params = $lhs_type_part instanceof TGenericObject ? $lhs_type_part->type_params : null;

        $fq_class_name_lc = strtolower($fq_class_name);

        // a mixin that declares the method is left to the provider of the declaring class
        if ($fq_class_name_lc !== strtolower($premixin_method_id->fq_class_name)
            && $fq_class_name_lc !== strtolower($declaring_method_id->fq_class_name ?? '')
        ) {
            $return_type_candidate = self::getReturnTypeOfProvider(
                $statements_analyzer,
                $stmt,
                $context,
                $method_id,
                $type_params,
            );

            if ($return_type_candidate) {
                return $return_type_candidate;
            }
        }

        if (!$declaring_method_id
            || $declaring_method_id === $method_id
            || !$return_type_provider->has($declaring_method_id->fq_class_name)
        ) {
            return null;
        }

        return $return_type_provider->getReturnType(
            $statements_analyzer,
            $declaring_method_id->fq_class_name,
            $declaring_method_id->method_name,
            $stmt,
            $context,
            new CodeLocation($statements_analyzer, $stmt->name),
            $type_params,
            $fq_class_name,
            $method_id->method_name,
        );
    }

    /**
     * What a call gives, whichever way its return type was found: a plugin supplying the type of a call doesn't
     * make it lose the taints its method declares.
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function taintReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        ?MethodIdentifier $declaring_method_id,
        string $cased_method_id,
        array $args,
        TemplateResult $template_result,
        Union $return_type_candidate,
    ): Union {
        $result_added_taints = 0;
        $result_removed_taints = 0;
        $call_added_taints = 0;
        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        // the event of taintMethodCallResult() is about the receiver; this one is about the call
        if ($taint_flow_graph) {
            [$result_added_taints, $result_removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);

            $codebase = $statements_analyzer->codebase;
            if ($codebase->config->eventDispatcher->hasCallTaintsHandlers()) {
                [$call_added_taints, $call_removed_taints] = $codebase->config->eventDispatcher->getCallTaints(
                    $codebase,
                    $cased_method_id,
                    null,
                    null,
                    new CodeLocation($statements_analyzer, $stmt),
                );
                $result_added_taints |= $call_added_taints;
                $result_removed_taints |= $call_removed_taints;
            }
        }

        self::taintMethodCallResult(
            $statements_analyzer,
            $return_type_candidate,
            $stmt->name,
            $stmt->var,
            $args,
            $method_id,
            $declaring_method_id,
            $cased_method_id,
            $context,
            $template_result,
            $result_added_taints,
            $result_removed_taints,
            $call_added_taints,
        );

        // a builtin method that only the call map describes, such as one the stub of its extension leaves out when
        // the extension isn't loaded, has no storage for taintMethodCallResult() to read from
        if ($declaring_method_id === null && $taint_flow_graph) {
            $return_type_candidate = DatabaseTaints::taintCall(
                $statements_analyzer,
                $taint_flow_graph,
                DatabaseTaints::getSpecs((string) $method_id, null),
                null,
                $args,
                new CodeLocation($statements_analyzer, $stmt->name),
                $return_type_candidate,
                $context,
                $stmt->var,
            );
        }

        // what is sent to a generator becomes the value of its yield expressions (what it gives back, see
        // YieldAnalyzer::taintGenerator(), flows as dictionaries/InternalTaintObjectFlowMap.php says)
        if ($taint_flow_graph
            && isset($args[0])
            && strtolower((string) $declaring_method_id) === 'generator::send'
            && ($var_type = $statements_analyzer->node_data->getType($stmt->var))
            && $var_type->parent_nodes
            && ($sent_type = $statements_analyzer->node_data->getType($args[0]->value))
        ) {
            $sent_node = DataFlowNode::getForAssignment(
                'sent to the generator',
                new CodeLocation($statements_analyzer, $args[0]->value),
            );

            if ($sent_type->parent_nodes === []) {
                $taint_flow_graph->addLiteralGeneratorSend($sent_node, $var_type->parent_nodes);
            } else {
                $taint_flow_graph->addNode($sent_node);

                foreach ($sent_type->parent_nodes as $parent_node) {
                    $taint_flow_graph->addPath($parent_node, $sent_node, 'arg');
                }

                $taint_flow_graph->addGeneratorSend($sent_node, $var_type->parent_nodes);
            }
        }

        return NativeClassTaintAnalyzer::taint(
            $statements_analyzer,
            $stmt,
            $context,
            $method_id,
            $args,
            $return_type_candidate,
        );
    }

    /**
     * What a plugin that supplied the return type of a call gave its result flows on through what the method removes
     * from its return, on a node of this call's own: the return node of the method may be shared with the other calls
     *
     * @param array<string, DataFlowNode> $provided_parent_nodes
     */
    public static function addProvidedParentNodes(
        TaintFlowGraph|CombinedFlowGraph|VariableUseGraph $graph,
        Union $return_type,
        array $provided_parent_nodes,
        MethodIdentifier $method_id,
        CodeLocation $node_location,
        int $added_taints,
        int $removed_taints,
    ): Union {
        if (!$provided_parent_nodes) {
            return $return_type;
        }

        $provided_node = DataFlowNode::getForAssignment((string) $method_id . '-provided', $node_location);

        $graph->addNode($provided_node);

        foreach ($provided_parent_nodes as $parent_node) {
            $graph->addPath(
                $parent_node,
                $provided_node,
                '=',
                $added_taints,
                $removed_taints,
            );
        }

        return $return_type->addParentNodes([$provided_node->id => $provided_node]);
    }

    /**
     * Adds the sources a call of the method returns into $method_call_node: its own, and those of the methods it
     * implements or overrides. A method implementing or overriding a source is one too, unless it says what it returns
     * itself or opts out with `@psalm-taint-source none`. Its own `@psalm-taint-add` and `@psalm-taint-escape` apply
     * to the source.
     */
    public static function taintUsingStorage(
        Codebase $codebase,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        TaintFlowGraph $graph,
        DataFlowNode $method_call_node,
    ): void {
        $input_taints = $codebase->getInputTaints();

        FunctionCallReturnTypeFetcher::taintUsingStorage($method_storage, $graph, $method_call_node, $input_taints);

        $source_storages = self::getInheritedSources($codebase, $method_id, $method_storage);

        if ($source_storages === []) {
            return;
        }

        $removed_taints = $method_storage->removed_taints
            | ($method_storage->signature_return_type?->getTaintsToRemove($input_taints) ?? 0);
        $inherited_taints = 0;

        foreach ($source_storages as $source_storage) {
            $inherited_taints |= $source_storage->taint_source_types;

            FunctionCallReturnTypeFetcher::addReturnKeySources(
                $source_storage,
                $graph,
                $method_call_node,
                $removed_taints,
            );
        }

        // adds to the taints of the source added above for the node
        $taints = $inherited_taints === 0
            ? 0
            : ($inherited_taints | $method_storage->added_taints) & ~$removed_taints;

        if ($taints !== 0) {
            $graph->addSource($method_call_node->setTaints($taints));
        }
    }

    /**
     * @psalm-mutation-free
     */
    private static function isSource(FunctionLikeStorage $method_storage): bool
    {
        return $method_storage->taint_source_types !== 0
            || $method_storage->taint_source_keys !== []
            || $method_storage->conditional_taint_sources !== [];
    }

    /**
     * The storages of the sources (`@psalm-taint-source`) that $method_id implements or overrides, through the methods
     * that don't say it themselves: none if it is a source of its own, or opts out with `@psalm-taint-source none`
     *
     * @return list<MethodStorage>
     * @psalm-capabilities read-props
     */
    public static function getInheritedSources(
        Codebase $codebase,
        MethodIdentifier $method_id,
        FunctionLikeStorage $method_storage,
    ): array {
        return self::isSource($method_storage) || $method_storage->no_taint_source
            ? []
            : self::getOverriddenSources($codebase, $method_id, []);
    }

    /**
     * A method with a `@psalm-taint-source` of its own, or `none`, hides the sources of the methods it overrides.
     *
     * @param array<string, true> $visited
     * @return list<MethodStorage>
     * @psalm-capabilities read-props
     */
    private static function getOverriddenSources(
        Codebase $codebase,
        MethodIdentifier $method_id,
        array $visited,
    ): array {
        if (!$codebase->classlike_storage_provider->has($method_id->fq_class_name)) {
            return [];
        }

        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);
        $overridden_method_ids = $class_storage->overridden_method_ids[$method_id->method_name] ?? [];

        if ($overridden_method_ids === []) {
            return [];
        }

        $visited[(string) $method_id] = true;
        $visited = self::hideOverriddenSources($codebase, $overridden_method_ids, $visited);
        $storages = [];

        foreach ($overridden_method_ids as $overridden_method_id) {
            if (isset($visited[(string) $overridden_method_id])
                || !$codebase->methods->hasStorage($overridden_method_id)
            ) {
                continue;
            }

            $overridden_storage = $codebase->methods->getStorage($overridden_method_id);

            $storages = self::isSource($overridden_storage)
                ? [...$storages, $overridden_storage]
                : [...$storages, ...self::getOverriddenSources($codebase, $overridden_method_id, $visited)];
        }

        return $storages;
    }

    /**
     * Marks visited the methods overridden by those that say what they return themselves, whose sources they hide, and
     * the ones of these with `@psalm-taint-source none`. The overridden methods of an ancestor are listed with the ones
     * of its descendants, so they are skipped before any of them is read.
     *
     * @param array<string, MethodIdentifier> $overridden_method_ids
     * @param array<string, true> $visited
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private static function hideOverriddenSources(
        Codebase $codebase,
        array $overridden_method_ids,
        array $visited,
    ): array {
        foreach ($overridden_method_ids as $overridden_method_id) {
            if (!$codebase->methods->hasStorage($overridden_method_id)) {
                continue;
            }

            $overridden_storage = $codebase->methods->getStorage($overridden_method_id);

            if ($overridden_storage->no_taint_source) {
                $visited[(string) $overridden_method_id] = true;
            } elseif (!self::isSource($overridden_storage)) {
                continue;
            }

            $overridden_class = $overridden_method_id->fq_class_name;

            if ($codebase->classlike_storage_provider->has($overridden_class)) {
                $hidden_method_ids = $codebase->classlike_storage_provider->get($overridden_class)
                    ->overridden_method_ids[$overridden_method_id->method_name] ?? [];

                foreach ($hidden_method_ids as $hidden_method_id) {
                    $visited[(string) $hidden_method_id] = true;
                }
            }
        }

        return $visited;
    }

    /**
     * The node the body of the method, declared by the class or the one it inherits it from, takes `$this` from, for a
     * call specialized by $specialization_key
     */
    public static function getThisInNode(
        StatementsAnalyzer $statements_analyzer,
        MethodIdentifier $method_id,
        MethodIdentifier $declaring_method_id,
        CodeLocation $method_location,
        string $specialization_key,
    ): DataFlowNode {
        $codebase = $statements_analyzer->codebase;
        $body_method_id = FunctionLikeAnalyzer::getBodyMethodId($codebase, $method_id);

        // the body of an inherited method analyzed for the class of the object (see InheritedMethodTaints)
        $body_suffix = (string) $body_method_id === (string) $method_id
            ? null
            : InheritedMethodTaints::getBodySuffix(
                $statements_analyzer,
                $method_id->fq_class_name,
                $declaring_method_id,
            );

        return InheritedMethodTaints::withMethodSuffix(
            $declaring_method_id,
            $body_suffix,
            static fn(): DataFlowNode => DataFlowNode::getForAssignment(
                '$this in ' . (string) $body_method_id,
                $method_location,
                $specialization_key,
            ),
        );
    }

    /**
     * The parent nodes of the object a method is called on
     *
     * @return array<string, DataFlowNode>
     */
    public static function getReceiverParentNodes(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr $var_expr,
        Context $context,
    ): array {
        $var_id = ExpressionIdentifier::getExtendedVarId($var_expr, null, $statements_analyzer);

        return (($var_id !== null && isset($context->vars_in_scope[$var_id])
            ? $context->vars_in_scope[$var_id]
            : $statements_analyzer->node_data->getType($var_expr))->parent_nodes ?? []);
    }

    /**
     * @param list<PhpParser\Node\Arg> $args
     */
    public static function taintMethodCallResult(
        StatementsAnalyzer $statements_analyzer,
        Union &$return_type_candidate,
        PhpParser\Node $name_expr,
        PhpParser\Node\Expr $var_expr,
        array $args,
        MethodIdentifier $method_id,
        ?MethodIdentifier $declaring_method_id,
        string $cased_method_id,
        Context $context,
        ?TemplateResult $template_result = null,
        int $result_added_taints = 0,
        int $result_removed_taints = 0,
        int $result_source_taints = 0,
    ): void {
        if (!($graph = $statements_analyzer->getDataFlowGraphWithSuppressed())
            || !$declaring_method_id
        ) {
            return;
        }
        $taint_flow_graph = $statements_analyzer->getTaintFlowGraphWithSuppressed();

        $provided_parent_nodes = $return_type_candidate->parent_nodes;

        $codebase = $statements_analyzer->codebase;

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($var_expr, $context);

        $method_storage = $codebase->methods->getStorage(
            $declaring_method_id,
        );

        $node_location = new CodeLocation($statements_analyzer, $name_expr);

        // the nodes of the body of the method are keyed by the class it is analyzed as one of, which for a method
        // of a trait is the class using it
        $body_method_id = FunctionLikeAnalyzer::getBodyMethodId($codebase, $method_id);
        $cased_body_method_id = $body_method_id->fq_class_name . '::' . $method_storage->cased_name;

        // only taint analysis follows the receiver: the variable-use graph doesn't need it
        $var_id = $taint_flow_graph
            ? ExpressionIdentifier::getExtendedVarId($var_expr, null, $statements_analyzer)
            : null;

        $specialization_location = $taint_flow_graph
            && TaintFlowGraph::isCallSpecialized($taint_flow_graph, $codebase, $method_storage, $node_location)
            ? $node_location
            : null;

        // what the object holds before the call, which a specialized call may replace in the context below
        $receiver_parent_nodes = $taint_flow_graph
            ? self::getReceiverParentNodes($statements_analyzer, $var_expr, $context)
            : [];

        // the body of an inherited method analyzed for the class of the object (see InheritedMethodTaints)
        $is_declaring = (string) $body_method_id === (string) $method_id;
        $body_suffix = $is_declaring
            ? null
            : InheritedMethodTaints::getBodySuffix(
                $statements_analyzer,
                $method_id->fq_class_name,
                $declaring_method_id,
            );

        // only unspecialized calls take the body's own return node: it would connect every specialized call's result
        // to the taint returned by any call
        $method_call_node = DataFlowNode::getForMethodReturn(
            $cased_method_id,
            $method_storage,
            $specialization_location,
        );

        // the receiver is only tracked through calls explicitly specialized: see FunctionLikeAnalyzer
        if ($taint_flow_graph && $specialization_location && $method_storage->specialize_call) {
            self::taintSpecializedReceiver(
                $statements_analyzer,
                $graph,
                $taint_flow_graph,
                $context,
                $var_expr,
                $var_id,
                $method_id,
                $declaring_method_id,
                $method_storage,
                $body_method_id->fq_class_name,
                $cased_body_method_id,
                $body_suffix,
                $specialization_location,
                $added_taints,
                $removed_taints,
            );
        }

        // the nodes of specialized calls stay out of the variable-use graph
        $call_graph = $taint_flow_graph && $specialization_location ? $taint_flow_graph : $graph;
        $call_graph->addNode($method_call_node);

        if (!$is_declaring) {
            $declaring_method_call_node = InheritedMethodTaints::withMethodSuffix(
                $declaring_method_id,
                $body_suffix,
                static fn(): DataFlowNode => DataFlowNode::getForMethodReturn(
                    $cased_body_method_id,
                    $method_storage,
                    $specialization_location,
                ),
            );

            $call_graph->addNode($declaring_method_call_node);
            $call_graph->addPath($declaring_method_call_node, $method_call_node, 'parent');
        }

        $return_type_candidate = $return_type_candidate->setParentNodes([
            $method_call_node->id => $method_call_node,
        ]);

        $return_type_candidate = self::addProvidedParentNodes(
            $graph,
            $return_type_candidate,
            $provided_parent_nodes,
            $method_id,
            $node_location,
            $method_storage->added_taints,
            $method_storage->removed_taints,
        );

        $conditionally_removed_taints = $template_result
            ? FunctionCallReturnTypeFetcher::getConditionallyRemovedTaints(
                $codebase,
                $method_storage,
                $template_result,
                $args,
            )
            : 0;

        if ($conditionally_removed_taints) {
            $escaped_node = FunctionCallReturnTypeFetcher::addEscapedCallNode(
                $graph,
                $taint_flow_graph,
                (string) $method_id,
                $node_location,
                $return_type_candidate->parent_nodes,
                0,
                $conditionally_removed_taints,
                0,
            );

            $return_type_candidate = $return_type_candidate->setParentNodes([$escaped_node->id => $escaped_node]);
        }

        if (!$taint_flow_graph) {
            return;
        }

        // `@psalm-flow ($this) -> return`: what the method returns holds what the object it is called on holds
        if ($method_storage->return_source_this !== null) {
            // what the native return type cannot hold, since PHP enforces it
            $type_removed_taints = $method_storage->signature_return_type?->getTaintsToRemove(
                $codebase->getInputTaints(),
            ) ?? 0;

            foreach ($receiver_parent_nodes as $parent_node) {
                $taint_flow_graph->addPath(
                    $parent_node,
                    $method_call_node,
                    $method_storage->return_source_this,
                    $method_storage->added_taints,
                    $method_storage->removed_taints | $type_removed_taints,
                );
            }
        }

        // `@psalm-flow ($this) -> $callback()`: the callables given to the method get the object it is called on
        if ($method_storage->callable_param_argument_this_sources !== []) {
            $receiver_node = DataFlowNode::getForCallReceiver(
                $cased_body_method_id,
                $specialization_location,
            );
            $taint_flow_graph->addNode($receiver_node);

            foreach ($receiver_parent_nodes as $parent_node) {
                $taint_flow_graph->addPath($parent_node, $receiver_node, '=');
            }
        }

        $dispatch_node = self::getReturnDispatchNode(
            $statements_analyzer,
            $taint_flow_graph,
            $method_id,
            $method_storage,
            $node_location,
            $args,
            $receiver_parent_nodes,
        );

        if ($dispatch_node) {
            $return_type_candidate = $return_type_candidate->addParentNodes([$dispatch_node->id => $dispatch_node]);
        }

        FunctionCallReturnTypeFetcher::taintUsingFlows(
            $method_storage,
            $taint_flow_graph,
            (string) $method_id,
            $args,
            $specialization_location,
            $method_call_node,
            $codebase->getInputTaints(),
            $method_storage->removed_taints,
        );

        FunctionCallReturnTypeFetcher::taintUsingCallableFlows(
            $codebase,
            $method_storage,
            $taint_flow_graph,
            $cased_method_id,
            $method_id,
            $specialization_location,
            $method_call_node,
            $method_storage->removed_taints,
        );

        self::taintUsingStorage($codebase, $method_id, $method_storage, $taint_flow_graph, $method_call_node);

        $return_type_candidate = TaintStore::taintCall(
            $statements_analyzer,
            $taint_flow_graph,
            $method_storage,
            $args,
            $node_location,
            $return_type_candidate,
            $cased_method_id,
            $method_id,
            $specialization_location,
        );

        $return_type_candidate = DatabaseTaints::taintCall(
            $statements_analyzer,
            $taint_flow_graph,
            DatabaseTaints::getSpecs((string) $declaring_method_id, $method_storage),
            $method_storage,
            $args,
            $node_location,
            $return_type_candidate,
            $context,
            $var_expr,
        );

        $return_type_candidate = FunctionCallReturnTypeFetcher::taintDeclaredEffects(
            $statements_analyzer,
            $taint_flow_graph,
            $method_storage,
            $args,
            $cased_method_id,
            $method_id,
            $node_location,
            $specialization_location,
            $return_type_candidate,
        );

        $return_type_candidate = ReceiverPropertyTaints::taintCall(
            $statements_analyzer,
            $taint_flow_graph,
            $method_storage,
            $args,
            $method_id->fq_class_name,
            $receiver_parent_nodes,
            $var_id,
            $context,
            $node_location,
            $return_type_candidate,
        );

        $added_taints |= $result_added_taints;
        $removed_taints |= $result_removed_taints;

        // what the plugins add to and remove from the result of this call, on a node of its own: the nodes the
        // result comes from may be shared with the other calls, the last call deciding for all
        if ($added_taints !== 0 || $removed_taints !== 0) {
            $call_result_node = DataFlowNode::getForAssignment($cased_method_id, $node_location);

            $graph->addNode($call_result_node);

            foreach ($return_type_candidate->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $call_result_node, '=', $added_taints, $removed_taints);
            }

            $return_type_candidate = $return_type_candidate->setParentNodes([
                $call_result_node->id => $call_result_node,
            ]);

            // what a handler adds to the call is there whatever the call is given
            $result_source_taints &= ~$removed_taints;
            if ($result_source_taints !== 0) {
                $taint_flow_graph->addSource($call_result_node->setTaints($result_source_taints));
            }
        }
    }

    /**
     * Takes the object a specialized call is made on through the body of the method: into its `$this`, and from what
     * the method leaves in it back to the variable holding it, if any
     */
    private static function taintSpecializedReceiver(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph|CombinedFlowGraph|VariableUseGraph $graph,
        TaintFlowGraph $taint_flow_graph,
        Context $context,
        PhpParser\Node\Expr $var_expr,
        ?string $var_id,
        MethodIdentifier $method_id,
        MethodIdentifier $declaring_method_id,
        MethodStorage $method_storage,
        string $body_class,
        string $cased_body_method_id,
        ?string $body_suffix,
        CodeLocation $call_location,
        int $added_taints,
        int $removed_taints,
    ): void {
        // a receiver without a variable, like `(new A())->m()`, enters the body through its own type
        $receiver_type = $var_id !== null
            ? $context->vars_in_scope[$var_id] ?? null
            : $statements_analyzer->node_data->getType($var_expr);

        if ($receiver_type === null) {
            return;
        }

        $var_node = $var_id !== null
            ? DataFlowNode::getForAssignment($var_id, new CodeLocation($statements_analyzer, $var_expr))
            : null;

        $method_location = $method_storage->location;

        if ($method_location) {
            // This call is specialized by its own location, whatever specializations the receiver's nodes carry: the
            // parent of a receiver without a variable, like `(new A())->m()`, is the specialized
            // `$this out of A::__construct` of the `new`. Keyed by that, the return node would be a specialization the
            // call's body never exits into.
            $specialization_key = DataFlowNode::getSpecializationKey($call_location);

            // the body of the method, declared by this class or the one it inherits it from, takes `$this` from this
            // node: this call enters it with its own specialization, like the arguments do, so that what it returns is
            // this object's and not every object's
            $this_in_node = self::getThisInNode(
                $statements_analyzer,
                $method_id,
                $declaring_method_id,
                $method_location,
                $specialization_key,
            );

            $taint_flow_graph->addNode($this_in_node);

            foreach ($receiver_type->parent_nodes as $parent_node) {
                $taint_flow_graph->addPath($parent_node, $this_in_node, '=', $added_taints, $removed_taints);
            }

            // what the method leaves in the object, which isn't what it returns
            if ($var_node !== null) {
                $taint_flow_graph->addNode($var_node);

                $this_out_node = InheritedMethodTaints::withMethodSuffix(
                    $declaring_method_id,
                    $body_suffix,
                    static fn(): DataFlowNode => DataFlowNode::getForAssignment(
                        '$this out of ' . $cased_body_method_id,
                        $method_location,
                        $specialization_key,
                    ),
                );

                $taint_flow_graph->addNode($this_out_node);
                $taint_flow_graph->addPath(
                    $this_out_node,
                    $var_node,
                    'method-call-' . $method_id->method_name,
                    $added_taints,
                    $removed_taints,
                );

                // a method whose body isn't analysed, a stubbed one or one of a class out of the project files, has no
                // body to take `$this` through: the object keeps what it has. The body of a trait's method is analysed
                // for each class using it, wherever the trait is declared.
                $body_class_location = $statements_analyzer->codebase->classlike_storage_provider
                    ->get($body_class)
                    ->stmt_location;

                if ($method_storage->stubbed
                    || $body_class_location === null
                    || !$statements_analyzer->codebase->config->isInProjectDirs($body_class_location->file_path)
                ) {
                    $taint_flow_graph->addPath($this_in_node, $this_out_node, '$this');
                }
            }
        }

        if ($var_id === null || $var_node === null) {
            return;
        }

        // `($x = new A())->m()` doesn't read `$x`, so its later reads are what use the assignment
        if ($var_expr instanceof PhpParser\Node\Expr\Assign || $var_expr instanceof PhpParser\Node\Expr\AssignRef) {
            $graph->addNode($var_node);

            foreach ($receiver_type->parent_nodes as $parent_node) {
                $graph->addPath($parent_node, $var_node, '=', 0, TaintKind::ALL);
            }
        }

        $context->vars_in_scope[$var_id] = $receiver_type->setParentNodes([$var_node->id => $var_node]);
    }

    /**
     * The node of what a virtual call of a method at $call_location gets from the methods that may run instead, those
     * of the classes extending the class it is called on, or null if there are none.
     *
     * That can't be the return node of the method: the calls on the classes inheriting it go there too, and they
     * can't run the methods of the others. The methods are linked to a dispatch node (see
     * DataFlowNode::getForReturnDispatch()) shared by the virtual calls of the method on the class, once, so that
     * the number of calls doesn't multiply its paths. Each call takes it through a node of its own, so that what is
     * added to the result of a call doesn't go to the others.
     *
     * The overrides specialized by call don't go through it: shared by the calls, it would give each what the others
     * give them. Each call enters them with a specialization of its own, keyed by its location, as their other calls
     * do: the object of the call, from $receiver_parent_nodes, as their `$this`, and its arguments (see
     * ArgumentAnalyzer::getDispatchRoutes()), whose taints only reach what that call returns.
     *
     * Neither do those removing taints depending on their arguments (`@psalm-taint-escape ($raw is true ? null :
     * "html")`): what they return goes to each call without what the arguments of that call have them remove.
     *
     * @param list<PhpParser\Node\Arg> $args
     * @param array<string, DataFlowNode> $receiver_parent_nodes
     */
    public static function getReturnDispatchNode(
        StatementsAnalyzer $statements_analyzer,
        TaintFlowGraph $taint_flow_graph,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        CodeLocation $call_location,
        array $args,
        array $receiver_parent_nodes = [],
    ): ?DataFlowNode {
        // a constructor is called on the class it constructs, a private method is not overridden
        if ($method_id->method_name === '__construct'
            || $method_storage->final
            || $method_storage->visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE
        ) {
            return null;
        }

        $codebase = $statements_analyzer->codebase;
        $class_storage = $codebase->classlike_storage_provider->get($method_id->fq_class_name);

        if ($class_storage->dependent_classlikes === []) {
            return null;
        }

        $cased_method_id = $class_storage->name . '::' . $codebase->methods->getCasedMethodName($method_id);
        $dispatch_node = DataFlowNode::getForReturnDispatch($cased_method_id);

        if ($taint_flow_graph->isEmptyDispatch($dispatch_node)) {
            return null;
        }

        $overrides = $taint_flow_graph->getCallSpecializedDispatch($dispatch_node)
            // all the virtual calls go through what the first one adds
            ?? InheritedMethodTaints::outsideOfBodies(static fn(): ?array => self::addReturnDispatch(
                $codebase,
                $taint_flow_graph,
                $dispatch_node,
                $class_storage->dependent_classlikes,
                $method_id,
            ));

        if ($overrides === null) {
            return null;
        }

        $call_node = DataFlowNode::getForAssignment($dispatch_node->label, $call_location);

        $taint_flow_graph->addNode($call_node);

        if ($taint_flow_graph->hasNode($dispatch_node)) {
            $taint_flow_graph->addPath($dispatch_node, $call_node, 'dispatch');
        }

        $call_specialization_key = DataFlowNode::getSpecializationKey($call_location);

        foreach ($overrides as $override) {
            $dependent_storage = $override['storage'];
            $is_specialized = self::isDispatchSpecialized($dependent_storage);
            $return_node = $is_specialized
                ? DataFlowNode::getForMethodReturn(
                    $override['cased_body_method_id'],
                    $dependent_storage,
                    $call_location,
                )
                : InheritedMethodTaints::outsideOfBodies(static fn(): DataFlowNode => self::getSharedReturnNode(
                    $codebase,
                    $taint_flow_graph,
                    $override['cased_body_method_id'],
                    $dependent_storage,
                ));

            $taint_flow_graph->addNode($return_node);
            $taint_flow_graph->addPath(
                $return_node,
                $call_node,
                'dispatch',
                0,
                self::getTaintsRemovedByOverride($statements_analyzer, $dependent_storage, $args),
            );

            // The body takes `$this` from a node (see FunctionLikeAnalyzer), the one of this call's specialization:
            // without what the plugins add to and remove from this call, which apply to its result on a node of its
            // own
            if (!$is_specialized
                || $receiver_parent_nodes === []
                || $method_storage->is_static
                || $dependent_storage->location === null
            ) {
                continue;
            }

            $this_node = DataFlowNode::getForAssignment(
                '$this in ' . $override['body_method_id'],
                $dependent_storage->location,
                $call_specialization_key,
            );

            $taint_flow_graph->addNode($this_node);

            foreach ($receiver_parent_nodes as $parent_node) {
                $taint_flow_graph->addPath($parent_node, $this_node, '=');
            }
        }

        return $call_node;
    }

    /**
     * Whether each virtual call enters the override with a specialization of its own (see getReturnDispatchNode())
     *
     * @psalm-mutation-free
     */
    private static function isDispatchSpecialized(MethodStorage $override_storage): bool
    {
        return $override_storage->specialize_call && $override_storage->location !== null;
    }

    /**
     * The taints the override removes from what it returns to a virtual call given $args
     *
     * @param list<PhpParser\Node\Arg> $args
     */
    private static function getTaintsRemovedByOverride(
        StatementsAnalyzer $statements_analyzer,
        MethodStorage $override_storage,
        array $args,
    ): int {
        if ($override_storage->conditionally_removed_taints === []) {
            return 0;
        }

        return FunctionCallReturnTypeFetcher::getConditionallyRemovedTaints(
            $statements_analyzer->codebase,
            $override_storage,
            ConditionalTaintSinks::getTemplateResult(
                $override_storage,
                ConditionalTaintSources::getTypesByParam($statements_analyzer, $override_storage, $args),
            ),
            $args,
        );
    }

    /**
     * The return node of an override that the virtual calls share
     */
    private static function getSharedReturnNode(
        Codebase $codebase,
        TaintFlowGraph $taint_flow_graph,
        string $cased_body_method_id,
        MethodStorage $override_storage,
    ): DataFlowNode {
        // What the body of a method specialized speculatively returns leaves its return node through the
        // specializations of the node, and only when the node has no path of its own: the dispatch is then one more
        // call site of it, keyed by the location of the method
        $specialization_location = $override_storage->location !== null
            && TaintFlowGraph::isCallSpecialized(
                $taint_flow_graph,
                $codebase,
                $override_storage,
                $override_storage->location,
            ) ? $override_storage->location : null;

        return DataFlowNode::getForMethodReturn($cased_body_method_id, $override_storage, $specialization_location);
    }

    /**
     * Links the return nodes of the methods that may run instead of $method_id to $dispatch_node, once, and returns
     * those each call links itself, specialized by call or removing taints depending on its arguments (see
     * getReturnDispatchNode()), or null if no other method may run.
     *
     * @param array<lowercase-string, bool> $dependent_classlikes
     * @return list<CallSpecializedOverride>|null
     */
    private static function addReturnDispatch(
        Codebase $codebase,
        TaintFlowGraph $taint_flow_graph,
        DataFlowNode $dispatch_node,
        array $dependent_classlikes,
        MethodIdentifier $method_id,
    ): ?array {
        $return_nodes = [];
        $overrides_by_call = [];
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);

        foreach ($dependent_classlikes as $dependent_classlike_lc => $_) {
            $dependent_method_id = new MethodIdentifier($dependent_classlike_lc, $method_id->method_name);

            // the method the objects of the class run, which it may inherit from a class not extending this one
            $dependent_appearing_method_id = $codebase->methods->getAppearingMethodId($dependent_method_id);
            $dependent_declaring_method_id = $codebase->methods->getDeclaringMethodId($dependent_method_id);

            if ($dependent_appearing_method_id === null
                || $dependent_declaring_method_id === null
                || (string) $dependent_appearing_method_id === (string) $appearing_method_id
            ) {
                continue;
            }

            $dependent_storage = $codebase->methods->getStorage($dependent_declaring_method_id);

            // the body of a method of a trait is analyzed as one of each class using it
            $cased_body_method_id = FunctionLikeAnalyzer::getCasedBodyMethodId($codebase, $dependent_method_id);

            if (self::isDispatchSpecialized($dependent_storage)
                || $dependent_storage->conditionally_removed_taints !== []
            ) {
                $overrides_by_call[$cased_body_method_id] = [
                    'cased_body_method_id' => $cased_body_method_id,
                    'body_method_id' => (string) FunctionLikeAnalyzer::getBodyMethodId(
                        $codebase,
                        $dependent_method_id,
                    ),
                    'storage' => $dependent_storage,
                    'offsets' => [],
                    'variadic_offset' => null,
                ];

                continue;
            }

            $return_node = self::getSharedReturnNode(
                $codebase,
                $taint_flow_graph,
                $cased_body_method_id,
                $dependent_storage,
            );

            $return_nodes[$return_node->id] = $return_node;
        }

        $overrides_by_call = array_values($overrides_by_call);

        // no other method may run: the classes extending this one inherit the method
        if ($return_nodes === [] && $overrides_by_call === []) {
            $taint_flow_graph->addEmptyDispatch($dispatch_node);

            return null;
        }

        $taint_flow_graph->addCallSpecializedDispatch($dispatch_node, $overrides_by_call);

        if ($return_nodes !== []) {
            $taint_flow_graph->addNode($dispatch_node);

            foreach ($return_nodes as $return_node) {
                $taint_flow_graph->addNode($return_node);
                $taint_flow_graph->addPath($return_node, $dispatch_node, 'dispatch');
            }
        }

        return $overrides_by_call;
    }

    /**
     * The node attribute set on a first-class callable given as the callback of array_map(), which binds the templates
     * of its method itself: they then stay in its closure. Other calls bind them through the inferred template result.
     */
    public const CALL_ARGUMENT_ATTRIBUTE = 'first_class_callable_argument';

    /**
     * The closure of a method for a first-class callable. A method without a return type of its own inherits the type
     * of the parent that documents it (the one a call of the method uses), with the templates that type refers to;
     * its parameters are those of a call, the method's own with the parent's docblock types.
     *
     * @return array{TClosure, array<string, non-empty-array<string, Union>>} the closure and its method templates
     */
    public static function getInheritedClosure(
        Codebase $codebase,
        MethodIdentifier $method_id,
        MethodStorage $method_storage,
        StatementsAnalyzer $statements_analyzer,
    ): array {
        $params = $codebase->methods->getMethodParams($method_id);
        $callable_id = strtolower((string) ($codebase->methods->getDeclaringMethodId($method_id) ?? $method_id));

        // a signature return type without a docblock one inherits the docblock return type of the parent, as a
        // call does
        if ($method_storage->return_type !== null && $method_storage->has_docblock_return_type) {
            $return_type = $method_storage->return_type;
            $template_types = $method_storage->template_types;
        } else {
            $self_class = null;
            $return_type = $codebase->methods->getMethodReturnType(
                $codebase,
                $method_id,
                $self_class,
                $statements_analyzer,
            );

            $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id);
            $documenting_method_id = $appearing_method_id !== null
                ? $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name)
                    ->documenting_method_ids[$appearing_method_id->method_name] ?? null
                : null;
            $template_types = ($documenting_method_id !== null
                ? $codebase->methods->getStorage($documenting_method_id)->template_types
                : null) ?? $method_storage->template_types;
        }

        return [
            new TClosure($params, $return_type, $method_storage->capabilities, callable_id: $callable_id),
            $template_types ?? [],
        ];
    }

    /**
     * The closure of a first-class callable of a method, typed as a call of the method on the same receiver: with its
     * template bounds (those of the class, from the receiver) and `static`. The method's own templates left unbound
     * stand for their bounds, as a function's do in its closure, unless the call it is an argument of may bind them.
     *
     * @param array<string, non-empty-array<string, Union>> $method_template_types
     */
    public static function getFirstClassCallableType(
        Codebase $codebase,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall|null $stmt,
        TClosure $closure,
        TemplateResult $template_result,
        array $method_template_types,
        ?string $self_class,
        string|TNamedObject|TTemplateParam|null $static_class_type,
        ?string $parent_class,
        bool $final,
        bool $expand_generic = false,
        bool $keep_method_templates = false,
    ): Union {
        $keep_method_templates = $keep_method_templates
            || $stmt?->getAttribute(self::CALL_ARGUMENT_ATTRIBUTE) === true;
        $bounds_result = new TemplateResult([], []);
        $bounds_result->lower_bounds = $template_result->lower_bounds;
        $bounds_result->markStarBindings($template_result->star_bindings, $template_result->star_input_bounds);

        // in the order they are declared in, as a bound may be another template of the method (`@template B of A`)
        foreach ($method_template_types as $template_name => $bounds) {
            foreach ($bounds as $defining_class => $bound) {
                if (isset($template_result->lower_bounds[$template_name][$defining_class])) {
                    continue;
                }

                if ($bounds_result->lower_bounds) {
                    $bound = TemplateInferredTypeReplacer::replace($bound, $bounds_result, $codebase);
                }

                // array_map() binds a template it keeps without its lower bound: one that has one stands for its bound
                $bounds_result->lower_bounds[$template_name][$defining_class] = [new TemplateBound(
                    $keep_method_templates
                        && $codebase->type_template_lower_bounds->get($defining_class, $template_name) === null
                        ? new Union([new TTemplateParam($template_name, $bound, $defining_class)])
                        : $bound,
                )];
            }
        }

        $closure_type = new Union([$closure]);

        if ($bounds_result->lower_bounds) {
            $closure_type = TemplateInferredTypeReplacer::replace(
                TypeExpander::expandUnion($codebase, $closure_type, null, null, null),
                $bounds_result,
                $codebase,
            );

            // a template bound to mixed gives way to its as-type, which may be another template of the method
            for ($i = $keep_method_templates ? 0 : count($method_template_types); $i > 0; $i--) {
                $replaced = TemplateInferredTypeReplacer::replace($closure_type, $bounds_result, $codebase);

                if ($replaced->getId() === $closure_type->getId()) {
                    break;
                }

                $closure_type = $replaced;
            }
        }

        return TypeExpander::expandUnion(
            $codebase,
            $closure_type,
            $self_class,
            $static_class_type,
            $parent_class,
            true,
            false,
            $final,
            $expand_generic,
        );
    }

    /**
     * Checks a return type declared outside the project dirs, which isn't checked where it's declared, reporting its
     * issues at one call only
     */
    public static function checkExternallyDefinedReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\MethodCall|PhpParser\Node\Expr\StaticCall $stmt,
        Context $context,
        MethodIdentifier $method_id,
        Union $return_type,
    ): void {
        $codebase = $statements_analyzer->codebase;

        $secondary_return_type_location = null;
        $location_storage = null;

        $return_type_location = $codebase->methods->getMethodReturnTypeLocation(
            $method_id,
            $secondary_return_type_location,
            $location_storage,
        );

        if ($secondary_return_type_location) {
            $return_type_location = $secondary_return_type_location;
        }

        if (!$return_type_location || $codebase->config->isInProjectDirs($return_type_location->file_path)) {
            return;
        }

        $issue_group = IssueBuffer::setIssueGroup(
            $return_type_location->file_path . ':' . $return_type_location->raw_file_start,
        );
        // the caller can't fix the return type, so the issues say where it is written, naming the method it belongs to
        // and not the one called: that would report the issue once per class inheriting it
        $issue_note = IssueBuffer::setIssueNote(
            static fn(): string => 'the return type of '
                . ($location_storage?->defining_fqcln !== null && $location_storage->cased_name !== null
                    ? $location_storage->defining_fqcln . '::' . $location_storage->cased_name
                    : $codebase->methods->getCasedMethodId($method_id))
                . '(), declared in ' . $return_type_location->getShortSummary(),
        );

        try {
            /** @psalm-suppress UnusedMethodCall Actually generates issues */
            $return_type->check(
                $statements_analyzer,
                new CodeLocation($statements_analyzer, $stmt),
                $statements_analyzer->getSuppressedIssues(),
                $context->phantom_classes,
                true,
                false,
                false,
                $context,
            );
        } finally {
            IssueBuffer::setIssueGroup($issue_group);
            IssueBuffer::setIssueNote($issue_note);
        }
    }

    /**
     * The value of `func_num_args()` in the method for a call
     *
     * @psalm-capabilities read-props
     */
    public static function getPassedArgCount(
        Codebase $codebase,
        PhpParser\Node\Expr\CallLike $call,
        MethodIdentifier $method_id,
    ): int {
        if ($call->isFirstClassCallable()) {
            return 0;
        }

        $args = $call->getArgs();
        $declaring_method_id = $codebase->methods->getDeclaringMethodId($method_id) ?? $method_id;
        $params = $codebase->methods->hasStorage($declaring_method_id)
            ? $codebase->methods->getStorage($declaring_method_id)->params
            : null;

        return ($params !== null ? FunctionCallAnalyzer::getFuncNumArgs($args, $params) : null) ?? count($args);
    }

    /**
     * The return type of a called method with its templates replaced by what the call binds them to
     *
     * @param ?string $static_class the class `static` stands for, if not the one of $method_id: `parent::of()` is
     *                              looked up in the parent class, for an object of the caller's
     */
    public static function getCallReturnType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\CallLike $stmt,
        Union $return_type_candidate,
        TemplateResult $template_result,
        MethodIdentifier $method_id,
        ?FunctionLikeStorage $overload = null,
        ?ClassLikeStorage $static_call_class_storage = null,
        ?string $static_class = null,
    ): Union {
        return self::replaceTemplateTypes(
            ReturnTypeVariables::open(
                $statements_analyzer,
                $stmt,
                $overload ?? $method_id,
                $return_type_candidate,
                $template_result,
                $static_class ?? $method_id->fq_class_name,
            ),
            $template_result,
            $method_id,
            // only read to bind the templates
            $template_result->template_types
                ? self::getPassedArgCount($statements_analyzer->codebase, $stmt, $method_id)
                : 0,
            $statements_analyzer->codebase,
            $static_call_class_storage,
        );
    }

    /**
     * @param ?ClassLikeStorage $static_call_class_storage the class a static call is made on: the templates of the
     *                                                     called method's class are bound too, to what the class
     *                                                     extends them with
     */
    public static function replaceTemplateTypes(
        Union $return_type_candidate,
        TemplateResult $template_result,
        MethodIdentifier $method_id,
        int $arg_count,
        Codebase $codebase,
        ?ClassLikeStorage $static_call_class_storage = null,
    ): Union {
        if ($template_result->template_types) {
            $bindable_template_types = $return_type_candidate->getTemplateTypes();

            foreach ($bindable_template_types as $template_type) {
                // the template of a class-string-map belongs to the type, not to the call
                if (($static_call_class_storage !== null
                        || $template_type->defining_class !== $method_id->fq_class_name)
                    && $template_type->defining_class !== 'class-string-map'
                    && !isset(
                        $template_result->lower_bounds
                            [$template_type->param_name]
                            [$template_type->defining_class],
                    )
                ) {
                    $template_result->lower_bounds[$template_type->param_name] = self::getUnboundTemplateLowerBound(
                        $template_type,
                        $method_id,
                        $arg_count,
                        $codebase,
                        $static_call_class_storage,
                    );
                }
            }
        }

        if ($template_result->lower_bounds) {
            $return_type_candidate = TypeExpander::expandUnion(
                $codebase,
                $return_type_candidate,
                null,
                null,
                null,
            );

            $return_type_candidate = TemplateInferredTypeReplacer::replace(
                $return_type_candidate,
                self::withCallerStaticResolved($template_result),
                $codebase,
            );
        }

        return $return_type_candidate;
    }

    /**
     * The bounds the arguments give, with the caller's `static` resolved: expanding the return type with the class
     * the call is made on leaves it alone
     */
    public static function withCallerStaticResolved(TemplateResult $template_result): TemplateResult
    {
        $resolved_template_result = null;

        foreach ($template_result->lower_bounds as $template_name => $bounds_by_class) {
            foreach ($bounds_by_class as $defining_class => $bounds) {
                $resolved_bounds = [];
                $changed = false;

                foreach ($bounds as $bound) {
                    $resolved_type = $bound->type;

                    if ($bound->arg_offset !== null) {
                        (new CallerStaticResolver())->traverse($resolved_type);
                    }

                    if ($resolved_type !== $bound->type) {
                        $bound = clone $bound;
                        $bound->type = $resolved_type;
                        $changed = true;
                    }

                    $resolved_bounds[] = $bound;
                }

                if ($changed) {
                    $resolved_template_result ??= clone $template_result;
                    $resolved_template_result->lower_bounds[$template_name][$defining_class] = $resolved_bounds;
                }
            }
        }

        return $resolved_template_result ?? $template_result;
    }

    /**
     * @return non-empty-array<string, non-empty-list<TemplateBound>>
     * @psalm-mutation-free
     */
    private static function getUnboundTemplateLowerBound(
        TTemplateParam $template_type,
        MethodIdentifier $method_id,
        int $arg_count,
        Codebase $codebase,
        ?ClassLikeStorage $static_call_class_storage,
    ): array {
        $bound = match ($template_type->param_name) {
            'TFunctionArgCount' => Type::getInt(false, $arg_count),
            'TPhpMajorVersion' => Type::getInt(false, $codebase->getMajorAnalysisPhpVersion()),
            'TPhpVersionId' => Type::getInt(false, $codebase->analysis_php_version_id),
            default => null,
        };

        if ($bound !== null) {
            return ['fn-' . $method_id->method_name => [new TemplateBound($bound)]];
        }

        return [
            $template_type->defining_class => [
                new TemplateBound(
                    $static_call_class_storage->template_extended_params
                        [$template_type->defining_class][$template_type->param_name]
                    ?? Type::getNever(),
                ),
            ],
        ];
    }
}
