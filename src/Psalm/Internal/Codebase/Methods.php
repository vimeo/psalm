<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use InvalidArgumentException;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\SourceAnalyzer;
use Psalm\Internal\Analyzer\Statements\DeclareAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Perf;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileReferenceProvider;
use Psalm\Internal\Provider\MethodCapabilitiesProvider;
use Psalm\Internal\Provider\MethodExistenceProvider;
use Psalm\Internal\Provider\MethodParamsProvider;
use Psalm\Internal\Provider\MethodReturnTypeProvider;
use Psalm\Internal\Provider\MethodVisibilityProvider;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\TypeLocalizer;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TNumericString;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateIndexedAccess;
use Psalm\Type\Atomic\TTemplateKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Atomic\TVoid;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_intersect_key;
use function array_map;
use function array_values;
use function assert;
use function count;
use function explode;
use function filter_var;
use function is_numeric;
use function ksort;
use function reset;
use function strtolower;

use const FILTER_VALIDATE_INT;

/**
 * @internal
 *
 * Handles information about class methods
 */
final class Methods
{
    public MethodReturnTypeProvider $return_type_provider;

    public MethodCapabilitiesProvider $capabilities_provider;

    public MethodParamsProvider $params_provider;

    public MethodExistenceProvider $existence_provider;

    public MethodVisibilityProvider $visibility_provider;

    public function __construct(
        private readonly ClassLikeStorageProvider $classlike_storage_provider,
        public FileReferenceProvider $file_reference_provider,
        private readonly ClassLikes $classlikes,
    ) {
        $this->return_type_provider = new MethodReturnTypeProvider();
        $this->capabilities_provider = new MethodCapabilitiesProvider();
        $this->existence_provider = new MethodExistenceProvider();
        $this->visibility_provider = new MethodVisibilityProvider();
        $this->params_provider = new MethodParamsProvider();
    }

    /**
     * Whether or not a given method exists
     *
     * If you pass true in $is_used argument the method return is considered used
     *
     * @param lowercase-string&non-falsy-string|null $calling_method_id
     */
    public function methodExists(
        Codebase $codebase,
        MethodIdentifier $method_id,
        ?string $calling_method_id = null,
        ?CodeLocation $code_location = null,
        ?StatementsSource $source = null,
        ?string $source_file_path = null,
        bool $use_method_existence_provider = true,
        bool $is_used = false,
        bool $with_pseudo = false,
    ): bool {
        $fq_class_name = $method_id->fq_class_name;
        $method_name = $method_id->method_name;

        if ($use_method_existence_provider && $this->existence_provider->has($fq_class_name)) {
            $method_exists = $this->existence_provider->doesMethodExist(
                $fq_class_name,
                $method_name,
                $source,
                $code_location,
            );

            if ($method_exists !== null) {
                return $method_exists;
            }
        }

        $fq_class_name = $this->classlikes->getUnAliasedNameLc($fq_class_name);

        try {
            $class_storage = $this->classlike_storage_provider->get($fq_class_name);
        } catch (InvalidArgumentException) {
            return false;
        }

        $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;
        if ($declaring_method_id === null && $with_pseudo) {
            $declaring_method_id = $class_storage->declaring_pseudo_method_ids[$method_name] ?? null;
        }

        // the references below are edges of the code use graph
        $record_edges = $codebase->code_use_graph->recordsEdges();

        $source_file_path = $source ? $source->getFilePath() : $source_file_path;

        $calling_class_name = $source ? $source->getFQCLN() : null;

        if (!$calling_class_name && $calling_method_id) {
            $calling_class_name = explode('::', $calling_method_id)[0];
        }

        $calling_context = null;
        if ($record_edges && ($calling_method_id !== null || $calling_class_name !== null)) {
            $calling_context = new Context($calling_class_name);
            $calling_context->calling_method_id = $calling_method_id;
        }

        if ($declaring_method_id !== null) {
            if (!$record_edges) {
                return true;
            }

            $declaring_method_id_lc = strtolower((string) $declaring_method_id);

            if ($calling_method_id === $declaring_method_id_lc) {
                return true;
            }

            $declaring_fq_class_name = strtolower($declaring_method_id->fq_class_name);

            if ($declaring_fq_class_name !== strtolower((string) $calling_class_name)) {
                $codebase->addReferenceToClass(
                    $declaring_fq_class_name,
                    $code_location,
                    $calling_context,
                    $source_file_path,
                );
            }

            $referenced_method_ids = [];

            if ((string) $method_id !== (string) $declaring_method_id
                && $class_storage->user_defined
                && isset($class_storage->inherited_method_sources[$method_name])
            ) {
                $inheriting_storage = $class_storage;
                $visited_classes = [];

                // Every level looks up the called name: a trait alias renames the method only for the class using it.
                while (isset($inheriting_storage->inherited_method_sources[$method_name])) {
                    [$source_fq_class_name, $source_method_name]
                        = explode('::', $inheriting_storage->inherited_method_sources[$method_name])
                        + [1 => $method_name];
                    $inheriting_fq_class_name = strtolower($inheriting_storage->name);
                    $visited_classes[$inheriting_fq_class_name] = true;

                    $referenced_method_ids[$inheriting_fq_class_name . '::' . $source_method_name] = true;
                    $referenced_method_ids[$source_fq_class_name . '::' . $source_method_name] = true;

                    if (isset($visited_classes[$source_fq_class_name])) {
                        break;
                    }

                    try {
                        $inheriting_storage = $this->classlike_storage_provider->get($source_fq_class_name);
                    } catch (InvalidArgumentException) {
                        // a deleted file broke the chain: the called method is still the declaring one
                        $referenced_method_ids[$declaring_method_id_lc] = true;
                        break;
                    }
                }
            } else {
                $referenced_method_ids[$declaring_method_id_lc] = true;
            }

            foreach ($referenced_method_ids as $referenced_method_id => $_) {
                $codebase->addReferenceToFunctionLike(
                    $referenced_method_id,
                    $code_location,
                    $calling_context,
                    $is_used,
                    $source_file_path,
                );
            }

            foreach ($class_storage->class_implements as $fq_interface_name) {
                $interface_method_id_lc = strtolower($fq_interface_name . '::' . $method_name);

                $codebase->addReferenceToFunctionLike(
                    $interface_method_id_lc,
                    $code_location,
                    $calling_context,
                    $is_used,
                    $source_file_path,
                );
            }

            $declaring_method_class = $declaring_method_id->fq_class_name;
            $declaring_method_name = $declaring_method_id->method_name;

            $declaring_class_storage = $this->classlike_storage_provider->get($declaring_method_class);

            if (isset($declaring_class_storage->overridden_method_ids[$declaring_method_name])) {
                $overridden_method_ids = $declaring_class_storage->overridden_method_ids[$declaring_method_name];

                foreach ($overridden_method_ids as $overridden_method_id) {
                    $codebase->addReferenceToFunctionLike(
                        strtolower((string) $overridden_method_id),
                        $code_location,
                        $calling_context,
                        $is_used,
                        $source_file_path,
                    );
                }
            }

            return true;
        }

        if ($source_file_path && $fq_class_name !== strtolower((string) $calling_class_name)) {
            $codebase->addReferenceToClass($fq_class_name, $code_location, $calling_context, $source_file_path);
        }

        if ($class_storage->abstract && isset($class_storage->overridden_method_ids[$method_name])) {
            return true;
        }

        if (self::isInCallMap($this->classlike_storage_provider, $method_id)) {
            return true;
        }

        // a method that doesn't exist is none of the targets a graph recording only some edges records
        if (!$codebase->code_use_graph->record_edges) {
            return false;
        }

        foreach ($class_storage->parent_classes + $class_storage->used_traits as $potential_future_declaring_fqcln) {
            $potential_id = strtolower($potential_future_declaring_fqcln) . '::' . $method_name;

            $codebase->addReferenceToMissingMethod(
                $potential_id,
                $code_location,
                $calling_context,
                $source_file_path,
            );
        }

        $codebase->addReferenceToMissingMethod(
            strtolower((string) $method_id),
            $code_location,
            $calling_context,
            $source_file_path,
        );

        return false;
    }

    /**
     * A call takes the param types of the `@method` whose return type it takes (see getMethodReturnType()); the
     * method itself still runs, so the rest of each param stays its own
     *
     * @param list<FunctionLikeParameter> $params
     * @return list<FunctionLikeParameter>
     * @psalm-capabilities read-props
     */
    public function withPseudoMethodParamTypes(MethodIdentifier $method_id, array $params): array
    {
        $class_storage = $this->classlike_storage_provider->get(
            $this->classlikes->getUnAliasedName($method_id->fq_class_name),
        );

        $pseudo_method = $class_storage->pseudo_methods[$method_id->method_name] ?? null;

        if (!$pseudo_method || !$this->pseudoMethodWinsOverMethod($method_id, false)) {
            return $params;
        }

        $declaring_class = $this->getDeclaringMethodId($method_id)->fq_class_name ?? $method_id->fq_class_name;
        $declaring_storage = $this->classlike_storage_provider->get($declaring_class);
        $pseudo_class = self::getPseudoMethodDeclaringClass($class_storage, $method_id->method_name, false);

        // the tag refines a method its class inherits or takes from a trait, not one declared next to it or, as an
        // interface gets the tags of its parents, below it
        if ($pseudo_class !== null
            && ($pseudo_class === strtolower($declaring_class)
                || isset($declaring_storage->parent_interfaces[$pseudo_class]))
        ) {
            return $params;
        }

        foreach ($params as $offset => $param) {
            $pseudo_type = $pseudo_method->params[$offset]->type ?? null;

            if ($pseudo_type === null) {
                continue;
            }

            // the call binds the templates of the method that runs, not those of the class declaring the tag
            foreach ($pseudo_type->getTemplateTypes() as $template) {
                if (strtolower($template->defining_class) !== strtolower($declaring_class)) {
                    continue 2;
                }
            }

            $params[$offset] = $param->setType($pseudo_type);
        }

        return $params;
    }

    /**
     * @param  list<PhpParser\Node\Arg> $args
     * @return list<FunctionLikeParameter>
     */
    public function getMethodParams(
        MethodIdentifier $method_id,
        ?StatementsSource $source = null,
        ?array $args = null,
        ?Context $context = null,
        ?CodeLocation $code_location = null,
    ): array {
        $fq_class_name = $method_id->fq_class_name;
        $method_name = $method_id->method_name;

        if ($this->params_provider->has($fq_class_name)) {
            $method_params = $this->params_provider->getMethodParams(
                $fq_class_name,
                $method_name,
                $args,
                $source,
                $context,
                $code_location,
            );

            if ($method_params !== null) {
                return $method_params;
            }
        }

        $declaring_method_id = $this->getDeclaringMethodId($method_id, true);

        $callmap_id = $declaring_method_id ?? $method_id;

        // functions
        if (self::isInCallMap($this->classlike_storage_provider, $callmap_id)) {
            $class_storage = $this->classlike_storage_provider->get($callmap_id->fq_class_name);

            $declaring_method_name = $declaring_method_id->method_name ?? $method_name;

            if (!$class_storage->stubbed || empty($class_storage->methods[$declaring_method_name]->stubbed)) {
                $function_callables = InternalCallMapHandler::getCallablesFromCallMap((string) $callmap_id);

                if ($function_callables === null) {
                    throw new UnexpectedValueException(
                        'Not expecting $function_callables to be null for ' . (string) $callmap_id,
                    );
                }

                if (!$source || $args === null || count($function_callables) === 1) {
                    assert($function_callables[0]->params !== null);

                    return $function_callables[0]->params;
                }

                if ($context && $source instanceof StatementsAnalyzer) {
                    $was_inside_call = $context->inside_call;

                    $context->inside_call = true;

                    foreach ($args as $arg) {
                        ExpressionAnalyzer::analyze(
                            $source,
                            $arg->value,
                            $context,
                        );
                    }

                    $context->inside_call = $was_inside_call;
                }

                $matching_callable = InternalCallMapHandler::getMatchingCallableFromCallMapOptions(
                    $source->getCodebase(),
                    $function_callables,
                    $args,
                    $source->getNodeTypeProvider(),
                );

                assert($matching_callable->params !== null);

                return $matching_callable->params;
            }
        }

        if ($declaring_method_id) {
            $storage = $this->getTraitMethodInClass($method_id) ?? $this->getStorage($declaring_method_id, true);

            return $storage->params;
        }

        throw new UnexpectedValueException('Cannot get method params for ' . (string) $method_id);
    }

    public static function localizeType(
        Codebase $codebase,
        Union $type,
        string $appearing_fq_class_name,
        string $base_fq_class_name,
    ): Union {
        $class_storage = $codebase->classlike_storage_provider->get($appearing_fq_class_name);
        $extends = $class_storage->template_extended_params;

        if ($extends === null || $extends === []) {
            return $type;
        }

        (new TypeLocalizer(
            $extends,
            $base_fq_class_name,
            $codebase,
        ))->traverse($type);

        return $type;
    }

    /**
     * @param array<string, array<string, Union>> $extends
     * @return non-empty-list<Atomic>
     * @psalm-external-mutation-free
     */
    public static function getExtendedTemplatedTypes(
        TTemplateParam $atomic_type,
        array $extends,
    ): array {
        $extra_added_types = [];

        if (isset($extends[$atomic_type->defining_class][$atomic_type->param_name])) {
            $extended_param = $extends[$atomic_type->defining_class][$atomic_type->param_name];
            // classes that extend each other bind their templates to one another
            unset($extends[$atomic_type->defining_class][$atomic_type->param_name]);

            foreach ($extended_param->getAtomicTypes() as $extended_atomic_type) {
                $extra_added_types = [
                    ...$extra_added_types,
                    ...$extended_atomic_type instanceof TTemplateParam
                        ? self::getExtendedTemplatedTypes($extended_atomic_type, $extends)
                        : [$extended_atomic_type],
                ];
            }

            if ($atomic_type->extra_types !== []) {
                $replacement = TypeCombiner::combine($extra_added_types);

                $extra_added_types = array_map(
                    static fn(Atomic $type): Atomic
                        => self::intersectWithMembersOf($atomic_type, $type, $replacement, $extends),
                    $extra_added_types,
                );
            }
        } else {
            $extra_added_types[] = $atomic_type;
        }

        return $extra_added_types;
    }

    /**
     * $type, one of the types of the $replacement of $template, with what the template is intersected with: `A&M<A>`
     * for `U&M<U>`, with U as A
     *
     * @param array<string, array<string, Union>> $extends
     * @psalm-external-mutation-free
     */
    public static function intersectWithMembersOf(
        TTemplateParam $template,
        Atomic $type,
        Union $replacement,
        array $extends,
    ): Atomic {
        if ($template->extra_types === [] || !Type::isIntersectionType($type)) {
            return $type;
        }

        $members = [];

        foreach ($template->extra_types as $member) {
            if ($member instanceof TTemplateParam) {
                $member_types = self::getExtendedTemplatedTypes($member, $extends);

                if (count($member_types) !== 1 || !Type::isIntersectionType($member_types[0])) {
                    continue;
                }

                $member = $member_types[0];
            } else {
                $bindings = [$template->param_name => [$template->defining_class => $replacement]];

                foreach ((new Union([$member]))->getTemplateTypes() as $nested) {
                    $bindings[$nested->param_name][$nested->defining_class]
                        ??= TypeCombiner::combine(self::getExtendedTemplatedTypes(
                            new TTemplateParam($nested->param_name, $nested->as, $nested->defining_class),
                            $extends,
                        ));
                }

                $member = $member->replaceTemplateTypesWithArgTypes(new TemplateResult([], $bindings), null);
            }

            $members[$member->getKey()] = $member;
        }

        unset($members[$type->getKey(false)]);

        return $type->setIntersectionTypes([...$members, ...$type->extra_types]);
    }

    /**
     * @psalm-mutation-free
     */
    public function isVariadic(MethodIdentifier $method_id): bool
    {
        $declaring_method_id = $this->getDeclaringMethodId($method_id);

        if (!$declaring_method_id) {
            return false;
        }

        return $this->getStorage($declaring_method_id)->variadic;
    }

    /**
     * Whether the `@method` the class has wins over the method the call reaches. One that the class where a method
     * that isn't public appears has too describes the calls that go through `__call()` or `__callStatic()`, while one
     * declared below that class refines the method.
     *
     * @psalm-mutation-free
     */
    public function pseudoMethodWinsOverMethod(MethodIdentifier $method_id, bool $is_static): bool
    {
        $declaring_method_id = $this->getDeclaringMethodId($method_id);
        $appearing_method_id = $this->getAppearingMethodId($method_id);

        if (!$declaring_method_id || !$appearing_method_id) {
            return true;
        }

        $appearing_class_storage = $this->classlike_storage_provider->get($appearing_method_id->fq_class_name);

        // the visibility a `use` adaptation gives to a trait method
        $visibility = $appearing_class_storage->trait_visibility_map[$appearing_method_id->method_name]
            ?? $this->getStorage($declaring_method_id)->visibility;

        if ($visibility === ClassLikeAnalyzer::VISIBILITY_PUBLIC) {
            return true;
        }

        $class_storage = $this->classlike_storage_provider->get(
            $this->classlikes->getUnAliasedName($method_id->fq_class_name),
        );

        return self::getPseudoMethodDeclaringClass($appearing_class_storage, $method_id->method_name, $is_static)
            !== self::getPseudoMethodDeclaringClass($class_storage, $method_id->method_name, $is_static);
    }

    /**
     * @return lowercase-string|null
     * @psalm-capabilities read-props
     */
    private static function getPseudoMethodDeclaringClass(
        ClassLikeStorage $class_storage,
        string $method_name,
        bool $is_static,
    ): ?string {
        if ($is_static
            ? !isset($class_storage->pseudo_static_methods[$method_name])
            : !isset($class_storage->pseudo_methods[$method_name])
        ) {
            return null;
        }

        $declaring_method_id = $is_static
            ? $class_storage->declaring_pseudo_static_method_ids[$method_name] ?? null
            : $class_storage->declaring_pseudo_method_ids[$method_name] ?? null;

        return strtolower($declaring_method_id->fq_class_name ?? $class_storage->name);
    }

    /**
     * @param  list<PhpParser\Node\Arg>|null $args
     */
    public function getMethodReturnType(
        Codebase $codebase,
        MethodIdentifier $method_id,
        ?string &$self_class,
        ?SourceAnalyzer $source_analyzer = null,
        ?array $args = null,
        ?TemplateResult $template_result = null,
    ): ?Union {
        $original_fq_class_name = $method_id->fq_class_name;
        $original_method_name = $method_id->method_name;

        $adjusted_fq_class_name = $this->classlikes->getUnAliasedName($original_fq_class_name);

        if ($adjusted_fq_class_name !== $original_fq_class_name) {
            $original_fq_class_name = strtolower($adjusted_fq_class_name);
        }

        $original_class_storage = $this->classlike_storage_provider->get($original_fq_class_name);

        $declaring_method_id = $this->getDeclaringMethodId($method_id);

        if (isset($original_class_storage->pseudo_methods[$original_method_name])
            && $this->pseudoMethodWinsOverMethod($method_id, false)
        ) {
            return $original_class_storage->pseudo_methods[$original_method_name]->return_type;
        }

        if (!$declaring_method_id) {
            return null;
        }

        $appearing_method_id = $this->getAppearingMethodId($method_id);

        if (!$appearing_method_id) {
            if ($original_class_storage->abstract
                && isset($original_class_storage->overridden_method_ids[$original_method_name])
            ) {
                $appearing_method_id = reset($original_class_storage->overridden_method_ids[$original_method_name]);
                assert($appearing_method_id !== false);
            } else {
                return null;
            }
        }

        $appearing_fq_class_name = $appearing_method_id->fq_class_name;
        $appearing_method_name = $appearing_method_id->method_name;

        $appearing_fq_class_storage = $this->classlike_storage_provider->get($appearing_fq_class_name);

        if ($appearing_fq_class_name === 'UnitEnum'
            && $original_class_storage->is_enum
            && $original_method_name === 'cases'
        ) {
            return self::getTypeOfEnumCases($codebase, $original_class_storage);
        }

        if ($appearing_fq_class_name === 'BackedEnum'
            && $original_class_storage->is_enum
            && $original_class_storage->enum_type
            && ($original_method_name === 'from' || $original_method_name === 'tryfrom')
            && $source_analyzer
            && isset($args[0])
            && !$args[0]->unpack
            && ($first_arg_type = $source_analyzer->getNodeTypeProvider()->getType($args[0]->value))
        ) {
            $types = $this->getEnumCasesOfValue(
                $codebase,
                $original_class_storage,
                $first_arg_type,
                DeclareAnalyzer::declaresStrictTypes($codebase, $source_analyzer->getFilePath()),
            );

            if ($original_method_name === 'tryfrom') {
                $types[] = new TNull();
            }

            return $types !== [] ? new Union($types) : Type::getNever();
        }

        if (!$appearing_fq_class_storage->user_defined
            && !$appearing_fq_class_storage->stubbed
            && InternalCallMapHandler::inCallMap((string) $appearing_method_id)
        ) {
            $callmap_callables = InternalCallMapHandler::getCallablesFromCallMap((string) $appearing_method_id);

            if (!$callmap_callables || $callmap_callables[0]->return_type === null) {
                throw new UnexpectedValueException('Shouldn’t get here');
            }

            $return_type_candidate = $callmap_callables[0]->return_type;

            if ($return_type_candidate->isFalsable()) {
                return $return_type_candidate->setProperties([
                    'ignore_falsable_issues' => true,
                ]);
            }

            return $return_type_candidate;
        }

        $class_storage = $appearing_fq_class_storage;

        $storage = $this->getStorage($declaring_method_id);

        $candidate_type = $storage->return_type;

        if ($candidate_type && $candidate_type->isVoid()) {
            return $candidate_type;
        }

        if (isset($class_storage->documenting_method_ids[$appearing_method_name])) {
            $overridden_method_id = $class_storage->documenting_method_ids[$appearing_method_name];

            // special override to allow inference of Iterator types
            if ($overridden_method_id->fq_class_name === 'Iterator'
                && $storage->return_type
                && $storage->return_type === $storage->signature_return_type
            ) {
                return $storage->return_type;
            }

            $overridden_storage = $this->getStorage($overridden_method_id);
            $overridden_return_type = $storage->inherited_return_types[(string) $overridden_method_id]
                ?? $overridden_storage->return_type;

            // a method that only documents its params says nothing more of the return type than its signature, which
            // the signature of the overriding method already fits
            if ($overridden_return_type
                && ($overridden_storage->has_docblock_return_type || !$candidate_type)
            ) {
                // a docblock `@return null` stands for void, a native `null` return type is a type of its own
                if ($overridden_return_type->isNull()
                    && !$overridden_storage->signature_return_type?->isNull()
                ) {
                    return Type::getVoid();
                }

                if (!$candidate_type || !$source_analyzer) {
                    $self_class = $overridden_method_id->fq_class_name;

                    return $overridden_return_type;
                }

                if ($candidate_type->getId() === $overridden_return_type->getId()) {
                    $self_class = $appearing_fq_class_storage->name;

                    return $candidate_type;
                }

                $overridden_class_storage =
                    $this->classlike_storage_provider->get($overridden_method_id->fq_class_name);

                $overridden_storage_return_type = TypeExpander::expandUnion(
                    $codebase,
                    $overridden_return_type,
                    $overridden_method_id->fq_class_name,
                    $appearing_fq_class_name,
                    $overridden_class_storage->parent_class,
                    true,
                    false,
                    $storage->final,
                );

                $old_contained_by_new = UnionTypeComparator::isContainedBy(
                    $codebase,
                    $candidate_type,
                    $overridden_storage_return_type,
                );

                $overridden_to_candidate_result = new TypeComparisonResult();
                $new_contained_by_old = UnionTypeComparator::isContainedBy(
                    $codebase,
                    $overridden_storage_return_type,
                    $candidate_type,
                    false,
                    false,
                    $overridden_to_candidate_result,
                ) && !$overridden_to_candidate_result->to_string_cast;

                if ((!$old_contained_by_new && !$new_contained_by_old)
                    || ($old_contained_by_new && $new_contained_by_old)
                ) {
                    $found_generic_params = ClassTemplateParamCollector::collect(
                        $codebase,
                        $appearing_fq_class_storage,
                        $appearing_fq_class_storage,
                        $appearing_method_name,
                        null,
                        true,
                    );

                    if ($found_generic_params !== null && $found_generic_params !== []) {
                        $passed_template_result = $template_result;
                        $template_result = new TemplateResult(
                            [],
                            $found_generic_params,
                        );
                        if ($passed_template_result !== null) {
                            $template_result = $template_result->merge($passed_template_result);
                        }

                        $overridden_storage_return_type = TemplateInferredTypeReplacer::replace(
                            $overridden_storage_return_type,
                            $template_result,
                            $codebase,
                        );
                    }

                    if ($candidate_type->getId() === $overridden_storage_return_type->getId()) {
                        $self_class = $appearing_fq_class_storage->name;

                        return $candidate_type;
                    }

                    $attempted_intersection = null;
                    if ($old_contained_by_new) { //implicitly $new_contained_by_old as well
                        try {
                            $attempted_intersection = Type::intersectUnionTypes(
                                $candidate_type,
                                $overridden_storage_return_type,
                                $codebase,
                            );
                        } catch (InvalidArgumentException) {
                            // TODO: fix
                        }
                    } else {
                        $attempted_intersection = Type::intersectUnionTypes(
                            $overridden_storage_return_type,
                            $candidate_type,
                            $codebase,
                        );
                    }

                    if ($attempted_intersection) {
                        $self_class = $overridden_method_id->fq_class_name;

                        // `static` in it is left for the call to bind, to its receiver
                        return $attempted_intersection->setTypes(array_map(
                            static fn(Atomic $atomic): Atomic => $atomic instanceof TNamedObject
                                ? self::unbindStatic($atomic->setIntersectionTypes(array_map(
                                    self::unbindStatic(...),
                                    $atomic->extra_types,
                                )))
                                : $atomic,
                            $attempted_intersection->getAtomicTypes(),
                        ));
                    }

                    $self_class = $appearing_fq_class_storage->name;

                    return $candidate_type;
                }

                if ($old_contained_by_new) {
                    $self_class = $appearing_fq_class_storage->name;

                    return $candidate_type;
                }

                $self_class = $overridden_method_id->fq_class_name;

                // `static` in it is left for the call to bind, to its receiver
                return TypeExpander::expandUnion(
                    $codebase,
                    $overridden_return_type,
                    $overridden_method_id->fq_class_name,
                    null,
                    $overridden_class_storage->parent_class,
                    true,
                    false,
                );
            }
        }

        if ($candidate_type) {
            $self_class = $appearing_fq_class_storage->name;

            return $candidate_type;
        }

        if (!isset($class_storage->overridden_method_ids[$appearing_method_name])) {
            return null;
        }

        $_conflicting_return_types = [];

        return $this->getInheritedReturnType(
            $codebase,
            $class_storage,
            $appearing_method_name,
            $source_analyzer !== null,
            false,
            $self_class,
            $_conflicting_return_types,
        );
    }

    /**
     * The return type a method without its own inherits from the methods it overrides: their
     * intersection or, when they provably have none, their union, with $conflicting_return_types
     * set to the inherited types by method id. Null when they may have one Psalm can't express.
     *
     * @param lowercase-string $method_name
     * @param array<string, Union> $conflicting_return_types
     * @param-out array<string, Union> $conflicting_return_types
     */
    public function getInheritedReturnType(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $method_name,
        bool $intersect,
        bool $docblock_only,
        ?string &$self_class,
        array &$conflicting_return_types,
    ): ?Union {
        $overridden_method_ids = $class_storage->overridden_method_ids[$method_name] ?? [];

        // the types it inherits, with the templates it declares again
        $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;
        $own_inherited_return_types = $declaring_method_id
            ? $this->getStorage($declaring_method_id)->inherited_return_types
            : [];

        $found_generic_params = null;
        $generic_params_collected = false;
        $candidate_type = null;
        $inherited_method_ids = [];
        $inherited_return_types = [];
        $meet_failed = false;

        foreach ($overridden_method_ids as $overridden_method_id) {
            $overridden_storage = $this->getStorage($overridden_method_id);

            if ($overridden_storage->return_type
                && (!$docblock_only || $overridden_storage->has_docblock_return_type)
                && !$this->isRedeclaredByOverriddenMethod($overridden_method_id, $overridden_method_ids)
            ) {
                $overridden_return_type = $own_inherited_return_types[(string) $overridden_method_id]
                    ?? $overridden_storage->return_type;

                if ($class_storage->template_extended_params !== null) {
                    if (!$generic_params_collected) {
                        $found_generic_params = ClassTemplateParamCollector::collect(
                            $codebase,
                            $class_storage,
                            $class_storage,
                            $method_name,
                            null,
                            true,
                        );
                        $generic_params_collected = true;
                    }

                    if ($found_generic_params !== null) {
                        $overridden_return_type = TemplateInferredTypeReplacer::replace(
                            $overridden_return_type,
                            new TemplateResult([], $found_generic_params),
                            $codebase,
                        );
                    }
                }

                $inherited_method_ids[] = $overridden_method_id;
                $inherited_return_types[] = $overridden_return_type;

                if ($meet_failed) {
                    continue;
                }

                if ($overridden_storage->return_type->isNull()
                    && !$overridden_storage->signature_return_type?->isNull()
                ) {
                    if ($candidate_type && !$candidate_type->isVoid()) {
                        $meet_failed = true;
                        continue;
                    }

                    $candidate_type = Type::getVoid();
                    continue;
                }

                $fq_overridden_class = $overridden_method_id->fq_class_name;

                $overridden_class_storage =
                    $this->classlike_storage_provider->get($fq_overridden_class);

                $self_class = $overridden_class_storage->name;

                if ($candidate_type && $intersect && !$candidate_type->isMixed()) {
                    $candidate_to_overridden_result = new TypeComparisonResult();
                    $old_contained_by_new = UnionTypeComparator::isContainedBy(
                        $codebase,
                        $candidate_type,
                        $overridden_return_type,
                        false,
                        false,
                        $candidate_to_overridden_result,
                    ) && !$candidate_to_overridden_result->to_string_cast;

                    $overridden_to_candidate_result = new TypeComparisonResult();
                    $new_contained_by_old = UnionTypeComparator::isContainedBy(
                        $codebase,
                        $overridden_return_type,
                        $candidate_type,
                        false,
                        false,
                        $overridden_to_candidate_result,
                    ) && !$overridden_to_candidate_result->to_string_cast;

                    // a type that is only castable to the other one doesn't win over it
                    if (!$old_contained_by_new && !$new_contained_by_old) {
                        if ($overridden_to_candidate_result->to_string_cast) {
                            continue;
                        }

                        if ($candidate_to_overridden_result->to_string_cast) {
                            $candidate_type = $overridden_return_type;
                            continue;
                        }
                    }

                    if ((!$old_contained_by_new && !$new_contained_by_old)
                        || ($old_contained_by_new && $new_contained_by_old)
                    ) {
                        $attempted_intersection = Type::intersectUnionTypes(
                            $candidate_type,
                            $overridden_return_type,
                            $codebase,
                        );

                        if ($attempted_intersection) {
                            $candidate_type = $attempted_intersection;
                            continue;
                        }

                        $meet_failed = true;
                        continue;
                    }

                    if ($old_contained_by_new) {
                        continue;
                    }
                }

                $candidate_type = $overridden_return_type;
            }
        }

        if ($meet_failed && $inherited_return_types !== []) {
            if (!self::haveDisjointValues($inherited_return_types)) {
                return null;
            }

            foreach ($inherited_method_ids as $i => $inherited_method_id) {
                $conflicting_return_types[$this->getCasedMethodId($inherited_method_id)]
                    = $inherited_return_types[$i];
            }

            ksort($conflicting_return_types);

            return Type::combineUnionTypeArray($inherited_return_types, $codebase);
        }

        return $candidate_type;
    }

    /**
     * Whether no value can be of all the types, because no kind of value (int, string, object...)
     * is held by one of the atomic types of each of them
     *
     * @param list<Union> $types
     * @psalm-pure
     */
    private static function haveDisjointValues(array $types): bool
    {
        $common_kinds = null;

        foreach ($types as $type) {
            $kinds = [];

            foreach ($type->getAtomicTypes() as $atomic_type) {
                $kind = self::getValueKind($atomic_type);

                if ($kind === null) {
                    return false;
                }

                $kinds[$kind] = true;
            }

            $common_kinds = $common_kinds === null ? $kinds : array_intersect_key($common_kinds, $kinds);
        }

        return $common_kinds === [];
    }

    /**
     * The kind of the values of a type, values of different kinds being different; null when the
     * type has values of several kinds or Psalm doesn't know them
     *
     * @psalm-pure
     */
    private static function getValueKind(Atomic $type): ?string
    {
        return match (true) {
            $type instanceof TInt => 'int',
            $type instanceof TFloat => 'float',
            $type instanceof TString => 'string',
            $type instanceof TBool => 'bool',
            $type instanceof TNull,
            $type instanceof TVoid => 'null',
            $type instanceof TArray,
            $type instanceof TKeyedArray => 'array',
            $type instanceof TNamedObject,
            $type instanceof TObject => 'object',
            $type instanceof TResource,
            $type instanceof TClosedResource => 'resource',
            default => null,
        };
    }

    /**
     * Whether another of the overridden methods overrides the method and declares a return type
     *
     * @param array<string, MethodIdentifier> $overridden_method_ids
     * @psalm-capabilities read-props
     */
    private function isRedeclaredByOverriddenMethod(
        MethodIdentifier $method_id,
        array $overridden_method_ids,
    ): bool {
        foreach ($overridden_method_ids as $other_method_id) {
            if ($other_method_id !== $method_id
                && $this->getStorage($other_method_id)->return_type
                && isset($this->classlike_storage_provider->get($other_method_id->fq_class_name)
                    ->overridden_method_ids[$method_id->method_name][$method_id->fq_class_name])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * What cases() returns
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function getTypeOfEnumCases(Codebase $codebase, ClassLikeStorage $enum_storage): Union
    {
        if ($enum_storage->enum_cases === []) {
            return Type::getEmptyArray();
        }

        // like an array literal, a list instead of a shape past maxShapedArraySize
        if (count($enum_storage->enum_cases) > $codebase->config->max_shaped_array_size) {
            Perf\Collector::cap('shaped_array.size');

            return Type::getNonEmptyList(new Union([new TNamedObject($enum_storage->name)]));
        }

        $types = [];

        foreach ($enum_storage->enum_cases as $case_name => $_) {
            $types[] = new Union([new TEnumCase($enum_storage->name, $case_name)]);
        }

        return new Union([TKeyedArray::make($types, null, null, true)]);
    }

    /**
     * The cases from() and tryFrom() can return for a value of the type
     *
     * @return list<Atomic>
     */
    private function getEnumCasesOfValue(
        Codebase $codebase,
        ClassLikeStorage $enum_storage,
        Union $value_type,
        bool $strict_types,
    ): array {
        $value_type = TypeExpander::expandUnion(
            $codebase,
            new Union(self::getAtomicTypesWithoutTemplates($value_type)),
            null,
            null,
            null,
        );

        if (!$strict_types) {
            $value_type = new Union(array_map(
                static fn(Atomic $type): Atomic => self::coerceToEnumValue($type, $enum_storage->enum_type === 'int'),
                array_values($value_type->getAtomicTypes()),
            ));
        }

        // two cases never have the same value: a case whose value isn't known is not the one of a literal
        // that another case has
        $case_values = [];
        $literal_case_values = [];
        foreach ($enum_storage->enum_cases as $case_name => $case_storage) {
            $case_value = $case_storage->getValueType($this->classlikes);
            $case_values[$case_name] = $case_value;

            if ($case_value instanceof TLiteralInt || $case_value instanceof TLiteralString) {
                $literal_case_values[$case_value->value] = true;
            }
        }

        $is_a_literal_case_value = true;
        foreach ($value_type->getAtomicTypes() as $atomic_type) {
            if (!($atomic_type instanceof TLiteralInt || $atomic_type instanceof TLiteralString)
                || !isset($literal_case_values[$atomic_type->value])
            ) {
                $is_a_literal_case_value = false;
                break;
            }
        }

        $types = [];

        foreach ($case_values as $case_name => $case_value) {
            $case_value_type = new Union([$case_value instanceof TMixed ? new TString() : $case_value]);

            $is_case_value_literal = $case_value instanceof TLiteralInt
                || $case_value instanceof TLiteralString
                || $case_value instanceof TMixed;

            // a value whose content isn't known is kept when the argument can be it
            if ($is_case_value_literal
                ? UnionTypeComparator::isContainedBy($codebase, $case_value_type, $value_type)
                : !$is_a_literal_case_value
                    && UnionTypeComparator::canExpressionTypesBeIdentical($codebase, $value_type, $case_value_type)
            ) {
                $types[] = new TEnumCase($enum_storage->name, $case_name);
            }
        }

        // several cases that are every case are the enum itself, which each use of the result then analyses
        // once, not once per case
        return count($types) > 1 && count($types) === count($enum_storage->enum_cases)
            ? [new TNamedObject($enum_storage->name)]
            : $types;
    }

    /**
     * @return non-empty-list<Atomic>
     * @psalm-pure
     */
    private static function getAtomicTypesWithoutTemplates(Union $type): array
    {
        $atomic_types = [];

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateIndexedAccess) {
                $atomic_type = $atomic_type->getValueOf() ?? $atomic_type;
            }

            if ($atomic_type instanceof TTemplateParam) {
                $atomic_types = [...$atomic_types, ...self::getAtomicTypesWithoutTemplates($atomic_type->as)];
            } elseif ($atomic_type instanceof TTemplateKeyOf) {
                $atomic_types[] = new TKeyOf($atomic_type->as);
            } elseif ($atomic_type instanceof TTemplateValueOf) {
                $atomic_types[] = new TValueOf($atomic_type->as);
            } else {
                $atomic_types[] = $atomic_type;
            }
        }

        return $atomic_types;
    }

    /**
     * What from() and tryFrom() look for when strict_types is off: PHP converts the argument to the type of the enum
     */
    private static function coerceToEnumValue(Atomic $type, bool $is_int_enum): Atomic
    {
        if ($is_int_enum) {
            if ($type instanceof TNull) {
                return new TLiteralInt(0);
            }

            if ($type instanceof TLiteralString) {
                $int = filter_var($type->value, FILTER_VALIDATE_INT);

                if ($int !== false) {
                    return new TLiteralInt($int);
                }

                // `1.0` is converted too, a string that isn't numeric throws
                return is_numeric($type->value) ? new TInt() : $type;
            }

            return $type instanceof TString || $type instanceof TFloat || $type instanceof TBool
                ? new TInt()
                : $type;
        }

        return match (true) {
            $type instanceof TNull => Type::getAtomicStringFromLiteral(''),
            $type instanceof TLiteralInt => Type::getAtomicStringFromLiteral((string) $type->value),
            $type instanceof TInt => new TNumericString(),
            $type instanceof TFloat, $type instanceof TBool, $type instanceof TNamedObject => new TString(),
            default => $type,
        };
    }

    /**
     * Whether the call map describes the method: a class of the project named like a builtin one (of an extension not
     * loaded) declares its own methods
     *
     * @psalm-capabilities read-props|write-this-props
     */
    public static function isInCallMap(
        ClassLikeStorageProvider $classlike_storage_provider,
        MethodIdentifier $method_id,
    ): bool {
        return InternalCallMapHandler::inCallMap((string) $method_id)
            && !($classlike_storage_provider->has($method_id->fq_class_name)
                && $classlike_storage_provider->get($method_id->fq_class_name)->user_defined);
    }

    /**
     * @psalm-external-mutation-free
     */
    public function getMethodReturnsByRef(MethodIdentifier $method_id): bool
    {
        $method_id = $this->getDeclaringMethodId($method_id);

        if (!$method_id) {
            return false;
        }

        if (self::isInCallMap($this->classlike_storage_provider, $method_id)) {
            return false;
        }

        return $this->getStorage($method_id)->returns_by_ref;
    }

    /**
     * @param-out ?MethodStorage $location_storage the storage of the method whose return type is at the location
     *                                              returned, or at the one set in $defined_location
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getMethodReturnTypeLocation(
        MethodIdentifier $method_id,
        ?CodeLocation &$defined_location = null,
        ?MethodStorage &$location_storage = null,
    ): ?CodeLocation {
        $location_storage = null;
        $method_id = $this->getDeclaringMethodId($method_id);

        if ($method_id === null) {
            return null;
        }

        $storage = $this->getStorage($method_id);

        // if function exists in stubs and in analyzed code
        // use the return type location of the analyzed code instead of the stubbed location
        if ($storage->stubbed) {
            return null;
        }

        if (!$storage->return_type_location) {
            $overridden_method_ids = $this->getOverriddenMethodIds($method_id);

            foreach ($overridden_method_ids as $overridden_method_id) {
                $overridden_storage = $this->getStorage($overridden_method_id);

                if ($overridden_storage->return_type_location && !$overridden_storage->stubbed) {
                    $defined_location = $overridden_storage->return_type_location;
                    $location_storage = $overridden_storage;
                    break;
                }
            }
        } else {
            $location_storage = $storage;
        }

        return $storage->return_type_location;
    }

    /**
     * @param lowercase-string $method_name_lc
     * @param lowercase-string $declaring_method_name_lc
     */
    public function setDeclaringMethodId(
        string $fq_class_name,
        string $method_name_lc,
        string $declaring_fq_class_name,
        string $declaring_method_name_lc,
    ): void {
        $class_storage = $this->classlike_storage_provider->get($fq_class_name);

        $class_storage->declaring_method_ids[$method_name_lc] = new MethodIdentifier(
            $declaring_fq_class_name,
            $declaring_method_name_lc,
        );
    }

    /**
     * @param lowercase-string $method_name_lc
     * @param lowercase-string $appearing_method_name_lc
     */
    public function setAppearingMethodId(
        string $fq_class_name,
        string $method_name_lc,
        string $appearing_fq_class_name,
        string $appearing_method_name_lc,
    ): void {
        $class_storage = $this->classlike_storage_provider->get($fq_class_name);

        $class_storage->appearing_method_ids[$method_name_lc] = new MethodIdentifier(
            $appearing_fq_class_name,
            $appearing_method_name_lc,
        );
    }

    /**
     * A recursive call is no reference to the method, but its result is used when it goes anywhere other than
     * into the method's own return value.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addUseOfRecursiveCallResult(
        Codebase $codebase,
        MethodIdentifier $method_id,
        Context $context,
        ?CodeLocation $code_location,
        string $file_path,
    ): void {
        // in a return, a call, a condition or an isset() only computes the return value
        if ($context->calling_method_id === null
            || !($context->inside_assignment
                || $context->inside_throw
                || (!$context->inside_return
                    && ($context->inside_call
                        || $context->inside_general_use
                        || $context->inside_conditional
                        || $context->inside_isset)))
        ) {
            return;
        }

        $declaring_method_id = $this->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null
            || $context->calling_method_id !== strtolower((string) $declaring_method_id)
        ) {
            return;
        }

        $codebase->addReferenceToFunctionLike(
            $context->calling_method_id,
            $code_location,
            $context,
            true,
            $file_path,
        );
    }

    /** @psalm-mutation-free */
    public function getDeclaringMethodId(
        MethodIdentifier $method_id,
        bool $with_pseudo = false,
    ): ?MethodIdentifier {
        $class_storage = $this->classlikes->getStorageFor($method_id->fq_class_name)
            ?? throw new InvalidArgumentException('Could not get class storage for ' . $method_id->fq_class_name);

        $method_name = $method_id->method_name;

        if (isset($class_storage->declaring_method_ids[$method_name])) {
            return $class_storage->declaring_method_ids[$method_name];
        }

        if ($class_storage->abstract && isset($class_storage->overridden_method_ids[$method_name])) {
            assert(!empty($class_storage->overridden_method_ids[$method_name]));

            return reset($class_storage->overridden_method_ids[$method_name]);
        }

        if ($with_pseudo && isset($class_storage->declaring_pseudo_method_ids[$method_name])) {
            return $class_storage->declaring_pseudo_method_ids[$method_name];
        }

        return null;
    }

    /**
     * Whether `$method_name` is private to the class the code is in and `$class_name` is a subclass of it: PHP runs
     * that method on an object of the subclass, even if the subclass has a method of the same name
     *
     * @psalm-mutation-free
     */
    public function isPrivateMethodOfScope(string $class_name, string $method_name, ?string $scope_class): bool
    {
        if ($scope_class === null
            || $class_name === $scope_class
            || !$this->classlike_storage_provider->has($class_name)
            || !isset($this->classlike_storage_provider->get($class_name)->parent_classes[strtolower($scope_class)])
        ) {
            return false;
        }

        $method_name_lc = strtolower($method_name);
        $scope_storage = $this->classlike_storage_provider->get($scope_class);
        $appearing_method_id = $scope_storage->appearing_method_ids[$method_name_lc] ?? null;
        $declaring_method_id = $scope_storage->declaring_method_ids[$method_name_lc] ?? null;

        if ($appearing_method_id === null
            || $declaring_method_id === null
            || strtolower($appearing_method_id->fq_class_name) !== strtolower($scope_class)
        ) {
            return false;
        }

        $visibility = $scope_storage->trait_visibility_map[$method_name_lc]
            ?? $this->classlike_storage_provider->get($declaring_method_id->fq_class_name)
                ->methods[$declaring_method_id->method_name]->visibility
            ?? null;

        return $visibility === ClassLikeAnalyzer::VISIBILITY_PRIVATE;
    }

    /**
     * The method a call from `$scope_class` runs: one private to that class wins over the method of a subclass, but
     * for a static call only if the subclass does not declare the method
     *
     * @param lowercase-string $method_name_lc
     * @psalm-mutation-free
     */
    public function getCalledMethodId(
        string $class_name,
        string $method_name_lc,
        ?string $scope_class,
        bool $is_static_call,
    ): MethodIdentifier {
        $method_id = new MethodIdentifier($class_name, $method_name_lc);

        if ($scope_class === null || !$this->isPrivateMethodOfScope($class_name, $method_name_lc, $scope_class)) {
            return $method_id;
        }

        if ($is_static_call
            && strtolower($this->getAppearingMethodId($method_id)->fq_class_name ?? '') !== strtolower($scope_class)
        ) {
            return $method_id;
        }

        return new MethodIdentifier($scope_class, $method_name_lc);
    }

    /**
     * Get the class this method appears in (vs is declared in, which could give a trait
     *
     * @psalm-mutation-free
     */
    public function getAppearingMethodId(
        MethodIdentifier $method_id,
    ): ?MethodIdentifier {
        $class_storage = $this->classlikes->getStorageFor($method_id->fq_class_name)
            ?? throw new InvalidArgumentException('Could not get class storage for ' . $method_id->fq_class_name);

        $method_name = $method_id->method_name;

        return $class_storage->appearing_method_ids[$method_name] ?? null;
    }

    /**
     * The class `parent` names in the signature of a method: in a trait, the parent of the class using it
     *
     * @psalm-mutation-free
     */
    public function getParentClassInSignature(MethodIdentifier $method_id): ?string
    {
        $declaring_method_id = $this->getDeclaringMethodId($method_id) ?? $method_id;
        $class_storage = $this->classlike_storage_provider->get(
            $this->classlikes->getUnAliasedName($declaring_method_id->fq_class_name),
        );

        if ($class_storage->is_trait) {
            $appearing_method_id = $this->getAppearingMethodId($method_id);

            if ($appearing_method_id !== null) {
                $class_storage = $this->classlike_storage_provider->get($appearing_method_id->fq_class_name);
            }
        }

        return $class_storage->parent_class;
    }

    /**
     * @return array<string, MethodIdentifier>
     * @psalm-mutation-free
     */
    public function getOverriddenMethodIds(MethodIdentifier $method_id): array
    {
        $class_storage = $this->classlike_storage_provider->get($method_id->fq_class_name);
        $method_name = $method_id->method_name;

        return $class_storage->overridden_method_ids[$method_name] ?? [];
    }

    /**
     * The name $method_id calls its method by, cased as its class declares it, or as the trait alias naming it does
     *
     * @psalm-mutation-free
     */
    public function getCasedMethodName(MethodIdentifier $method_id): string
    {
        $declaring_method_id = $this->getDeclaringMethodId($method_id);

        if ($declaring_method_id !== null) {
            $cased_name = (string) $this->getStorage($declaring_method_id)->cased_name;

            if (strtolower($cased_name) === $method_id->method_name) {
                return $cased_name;
            }
        }

        $appearing_method_id = $this->getAppearingMethodId($method_id);

        if ($appearing_method_id !== null) {
            $appearing_class_storage = $this->classlike_storage_provider->get($appearing_method_id->fq_class_name);

            foreach ($appearing_class_storage->trait_alias_map_cased as $alias => $_) {
                if (strtolower($alias) === $method_id->method_name) {
                    return $alias;
                }
            }
        }

        return $method_id->method_name;
    }

    /**
     * @psalm-mutation-free
     */
    public function getCasedMethodId(MethodIdentifier $original_method_id): string
    {
        $method_id = $this->getDeclaringMethodId($original_method_id);

        if ($method_id === null) {
            return (string) $original_method_id;
        }

        $fq_class_name = $method_id->fq_class_name;
        $new_method_name = $method_id->method_name;

        $old_fq_class_name = $original_method_id->fq_class_name;
        $old_method_name = $original_method_id->method_name;

        $storage = $this->getStorage($method_id);

        if ($old_method_name === $new_method_name
            && strtolower($old_fq_class_name) !== $old_fq_class_name
        ) {
            return $old_fq_class_name . '::' . $storage->cased_name;
        }

        return $fq_class_name . '::' . $storage->cased_name;
    }

    /**
     * @psalm-external-mutation-free
     */
    public function getUserMethodStorage(MethodIdentifier $method_id): ?MethodStorage
    {
        $declaring_method_id = $this->getDeclaringMethodId($method_id, true);

        if (!$declaring_method_id) {
            if (InternalCallMapHandler::inCallMap((string) $method_id)) {
                return null;
            }

            throw new UnexpectedValueException('$storage should not be null for ' . (string) $method_id);
        }

        $storage = $this->getStorage($declaring_method_id, true);

        if (!$storage->location) {
            return null;
        }

        return $storage;
    }

    public function getClassLikeStorageForMethod(MethodIdentifier $method_id): ClassLikeStorage
    {
        $fq_class_name = $method_id->fq_class_name;
        $method_name = $method_id->method_name;

        if ($this->existence_provider->has($fq_class_name)) {
            if ($this->existence_provider->doesMethodExist(
                $fq_class_name,
                $method_name,
                null,
                null,
            )) {
                return $this->classlike_storage_provider->get($fq_class_name);
            }
        }

        $declaring_method_id = $this->getDeclaringMethodId($method_id);

        if ($declaring_method_id === null) {
            if (InternalCallMapHandler::inCallMap((string) $method_id)) {
                $declaring_method_id = $method_id;
            } else {
                throw new UnexpectedValueException('$storage should not be null for ' . (string) $method_id);
            }
        }

        $declaring_fq_class_name = $declaring_method_id->fq_class_name;

        return $this->classlike_storage_provider->get($declaring_fq_class_name);
    }

    /** @psalm-mutation-free */
    public function getStorage(MethodIdentifier $method_id, bool $with_pseudo = false): MethodStorage
    {
        /** @psalm-suppress ImpureStaticProperty Used only for caching */
        $class_storage = ClassLikeStorageProvider::$storage[strtolower($method_id->fq_class_name)]
            ?? throw new UnexpectedValueException('Could not get class storage for ' . $method_id->fq_class_name);

        $method_name = $method_id->method_name;
        $method_storage = $class_storage->methods[$method_name] ?? null;
        if ($method_storage === null && $with_pseudo) {
            $method_storage = $class_storage->pseudo_methods[$method_name]
                ?? $class_storage->pseudo_static_methods[$method_name]
                ?? null;
        }

        if ($method_storage === null) {
            throw new UnexpectedValueException(
                '$storage should not be null for ' . (string) $method_id,
            );
        }

        return $method_storage;
    }

    /**
     * The copy of a trait method that a class using the trait has, when it takes parameter types from the methods it
     * overrides in the class (see MethodSignatureInheritor)
     *
     * @psalm-mutation-free
     */
    public function getTraitMethodInClass(MethodIdentifier $method_id): ?MethodStorage
    {
        $appearing_method_id = $this->getAppearingMethodId($method_id);

        if ($appearing_method_id === null) {
            return null;
        }

        return $this->classlike_storage_provider->get($appearing_method_id->fq_class_name)
            ->inheriting_trait_methods[$appearing_method_id->method_name] ?? null;
    }

    /**
     * @template T of Atomic
     * @param T $type
     * @return T
     * @psalm-pure
     */
    private static function unbindStatic(Atomic $type): Atomic
    {
        return $type instanceof TNamedObject && $type->is_static
            ? $type->setIsStatic(true, false)
            : $type;
    }

    /**
     * @psalm-capabilities read-props
     */
    public function hasStorage(MethodIdentifier $method_id): bool
    {
        try {
            $class_storage = $this->classlike_storage_provider->get($method_id->fq_class_name);
        } catch (InvalidArgumentException) {
            return false;
        }

        return isset($class_storage->methods[$method_id->method_name]);
    }
}
