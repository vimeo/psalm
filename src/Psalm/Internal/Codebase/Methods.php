<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use InvalidArgumentException;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Analyzer\SourceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ClassTemplateParamCollector;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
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
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\MethodTemplateReplacer;
use Psalm\Internal\TypeVisitor\TypeLocalizer;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateValueOf;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Union;
use UnexpectedValueException;

use function array_pop;
use function assert;
use function count;
use function explode;
use function in_array;
use function reset;
use function strtolower;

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
     * @param lowercase-string|null $calling_method_id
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

        $old_method_id = null;

        $fq_class_name = strtolower($this->classlikes->getUnAliasedName($fq_class_name));

        try {
            $class_storage = $this->classlike_storage_provider->get($fq_class_name);
        } catch (InvalidArgumentException) {
            return false;
        }

        if ($class_storage->is_enum) {
            if ($method_name === 'cases') {
                return true;
            }

            if ($class_storage->enum_type
                && in_array($method_name, ['from', 'tryFrom'], true)
            ) {
                return true;
            }
        }

        $source_file_path = $source ? $source->getFilePath() : $source_file_path;

        $calling_class_name = $source ? $source->getFQCLN() : null;

        if (!$calling_class_name && $calling_method_id) {
            $calling_class_name = explode('::', $calling_method_id)[0];
        }

        $calling_context = null;
        if ($calling_method_id !== null || $calling_class_name !== null) {
            $calling_context = new Context($calling_class_name);
            $calling_context->calling_method_id = $calling_method_id;
        }

        $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;
        if ($declaring_method_id === null && $with_pseudo) {
            $declaring_method_id = $class_storage->declaring_pseudo_method_ids[$method_name] ?? null;
        }
        if ($declaring_method_id !== null) {
            if ($calling_method_id === strtolower((string) $declaring_method_id)) {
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

            if ((string) $method_id !== (string) $declaring_method_id
                && $class_storage->user_defined
                && isset($class_storage->potential_declaring_method_ids[$method_name])
            ) {
                foreach ($class_storage->potential_declaring_method_ids[$method_name] as $potential_id => $_) {
                    $codebase->addReferenceToFunctionLike(
                        strtolower($potential_id),
                        $code_location,
                        $calling_context,
                        $is_used,
                        $source_file_path,
                    );
                }
            } else {
                $codebase->addReferenceToFunctionLike(
                    strtolower((string) $declaring_method_id),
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

        // support checking oldstyle constructors
        if ($method_name === '__construct') {
            $method_name_parts = explode('\\', $fq_class_name);
            $old_constructor_name = array_pop($method_name_parts);
            $old_method_id = $fq_class_name . '::' . $old_constructor_name;
        }

        if (!$class_storage->user_defined
            && (InternalCallMapHandler::inCallMap((string) $method_id)
                || ($old_method_id && InternalCallMapHandler::inCallMap($old_method_id)))
        ) {
            return true;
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
        if (InternalCallMapHandler::inCallMap((string) $callmap_id)) {
            $class_storage = $this->classlike_storage_provider->get($callmap_id->fq_class_name);

            $declaring_method_name = $declaring_method_id->method_name ?? $method_name;

            if (!$class_storage->stubbed || empty($class_storage->methods[$declaring_method_name]->stubbed)) {
                $function_callables = InternalCallMapHandler::getCallablesFromCallMap((string) $callmap_id);

                if ($function_callables === null) {
                    throw new UnexpectedValueException(
                        'Not expecting $function_callables to be null for ' . $callmap_id,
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
                    (string) $callmap_id,
                );

                assert($matching_callable->params !== null);

                return $matching_callable->params;
            }
        }

        if ($declaring_method_id) {
            $storage = $this->getStorage($declaring_method_id, true);

            $params = $storage->params;

            // a trait method appears in the class using it, which holds the docblock it inherits
            $appearing_method_id = $this->classlike_storage_provider->get($declaring_method_id->fq_class_name)->is_trait
                ? $this->getAppearingMethodId($method_id)
                : $this->getAppearingMethodId($declaring_method_id);

            if (!$appearing_method_id) {
                return $params;
            }

            $appearing_fq_class_name = $appearing_method_id->fq_class_name;
            $appearing_method_name = $appearing_method_id->method_name;

            $class_storage = $this->classlike_storage_provider->get($appearing_fq_class_name);

            if (!isset($class_storage->overridden_method_ids[$appearing_method_name])) {
                return $params;
            }

            // a docblock documenting only some of the parameters leaves the other ones to the overridden methods, the
            // nearest one that documents each of them
            $overridden_method_ids = $this->getOverriddenMethodsDocumentingParams(
                $class_storage,
                $appearing_method_name,
            );

            // the method that documents the whole signature of the others, as the Populator chose it
            $documenting_method_id = !$storage->has_docblock_param_types
                ? $class_storage->documenting_method_ids[$appearing_method_name] ?? null
                : null;

            /** @var array<string, MethodIdentifier> $inherited_from */
            $inherited_from = [];

            foreach ($params as $i => $param) {
                if ($param->has_docblock_type) {
                    continue;
                }

                [$documenting_params, $is_from_documenting_method] = $this->getDocumentingParams(
                    $i,
                    $documenting_method_id,
                    $overridden_method_ids,
                );

                $inherited_type = null;
                $type_location = null;

                foreach ($documenting_params as [$method_id, $overridden_param]) {
                    $type = $overridden_param->type;
                    assert($type !== null);

                    if ($source) {
                        $type = self::localizeType(
                            $source->getCodebase(),
                            $type,
                            $appearing_fq_class_name,
                            $this->classlike_storage_provider->get($method_id->fq_class_name)->name,
                        );
                    }

                    // unrelated ancestors that disagree give no type
                    if ($inherited_type !== null && $inherited_type->getId() !== $type->getId()) {
                        $inherited_type = null;
                        break;
                    }

                    $inherited_type = $type;
                    $type_location = $overridden_param->type_location;
                }

                if ($inherited_type === null) {
                    continue;
                }

                if ($param->signature_type && $param->signature_type->isNullable()) {
                    $inherited_type = $inherited_type->getBuilder()->addType(new TNull)->freeze();
                }

                $codebase = $source ? $source->getCodebase() : ProjectAnalyzer::getInstance()->getCodebase();

                $signature_type = $param->signature_type
                    ? $this->expandSignatureType($codebase, $param->signature_type, $appearing_fq_class_name)
                    : null;

                // the docblock of an overridden method only documents what its own native type accepts: what the
                // native type of the override accepts beyond what any of them documents keeps its native type
                if ($signature_type) {
                    // the documenting method's types are compared with the other methods documenting the parameter
                    $covering_params = $documenting_params;

                    if ($is_from_documenting_method) {
                        foreach ($overridden_method_ids as $method_id) {
                            $overridden_param = $this->getStorage($method_id)->params[$i] ?? null;

                            if ($overridden_param !== null
                                && $overridden_param->type
                                && $overridden_param->has_docblock_type
                            ) {
                                $covering_params[$method_id->fq_class_name] ??= [$method_id, $overridden_param];
                            }
                        }
                    }

                    $overridden_signature_types = [];

                    foreach ($covering_params as [$method_id, $overridden_param]) {
                        if ($overridden_param->signature_type === null) {
                            $overridden_signature_types = [];
                            break;
                        }

                        $overridden_signature_types[] = $this->expandSignatureType(
                            $codebase,
                            $overridden_param->signature_type,
                            $method_id->fq_class_name,
                        );
                    }

                    $widened_types = [];

                    if ($overridden_signature_types) {
                        foreach ($signature_type->getAtomicTypes() as $atomic_type) {
                            foreach ($overridden_signature_types as $overridden_signature_type) {
                                if (UnionTypeComparator::isContainedBy(
                                    $codebase,
                                    new Union([$atomic_type]),
                                    $overridden_signature_type,
                                )) {
                                    continue 2;
                                }
                            }

                            $widened_types[] = $atomic_type;
                        }
                    }

                    if ($widened_types) {
                        $inherited_type = Type::combineUnionTypes(
                            $inherited_type,
                            new Union($widened_types),
                            $codebase,
                            false,
                            false,
                        );
                    }
                }

                // a type the native type of the override doesn't contain is not the type of the override's parameter
                // (the documenting method's types are applied as they always were)
                if (!$is_from_documenting_method
                    && $signature_type
                    && !$inherited_type->hasTemplate()
                    && !UnionTypeComparator::isContainedBy($codebase, $inherited_type, $signature_type)
                ) {
                    continue;
                }

                // the template a conditional return type of this method makes of the parameter stays, bounded by
                // the inherited type
                $param_atomic = $param->type?->isSingleAtomic() ? $param->type->getSingleAtomic() : null;
                if ($param_atomic instanceof TTemplateParam
                    && isset($storage->template_types[$param_atomic->param_name][$param_atomic->defining_class])
                ) {
                    $inherited_type = new Union([$param_atomic->replaceAs($inherited_type)]);
                }

                $params[$i] = clone $param;
                $params[$i]->type = $inherited_type;
                $params[$i]->type_location = $type_location;
                $params[$i]->has_docblock_type = true;

                if (!$is_from_documenting_method) {
                    foreach ($documenting_params as [$documenting_param_method_id]) {
                        $inherited_from[(string) $documenting_param_method_id] = $documenting_param_method_id;
                    }
                }
            }

            if ($inherited_from === []) {
                return $params;
            }

            $codebase = $source ? $source->getCodebase() : ProjectAnalyzer::getInstance()->getCodebase();
            $params = $this->replaceRedeclaredTemplates(
                $codebase,
                $params,
                $storage,
                $inherited_from,
                $appearing_fq_class_name,
            );
            $this->setInheritedOutTypes($codebase, $params, $storage, $class_storage, $appearing_method_name);

            return $params;
        }

        throw new UnexpectedValueException('Cannot get method params for ' . $method_id);
    }

    /**
     * The parameters a parameter inherits its type from, by the class declaring them, and whether it is the one of the
     * documenting method
     *
     * @param list<MethodIdentifier> $overridden_method_ids
     * @return array{array<string, array{MethodIdentifier, FunctionLikeParameter}>, bool}
     * @psalm-capabilities read-props
     */
    private function getDocumentingParams(
        int $i,
        ?MethodIdentifier $documenting_method_id,
        array $overridden_method_ids,
    ): array {
        $documenting_params = [];

        // the documenting method if it documents the parameter, else every overridden method that does
        $candidate_lists = $documenting_method_id
            ? [[$documenting_method_id], $overridden_method_ids]
            : [$overridden_method_ids];

        $is_from_documenting_method = false;

        foreach ($candidate_lists as $candidate_ids) {
            $is_from_documenting_method = $documenting_method_id && $candidate_ids === [$documenting_method_id];

            foreach ($candidate_ids as $method_id) {
                $overridden_param = $this->getStorage($method_id)->params[$i] ?? null;

                if ($overridden_param !== null
                    && $overridden_param->type
                    && $overridden_param->has_docblock_type
                ) {
                    $documenting_params[$method_id->fq_class_name] = [$method_id, $overridden_param];
                }
            }

            if ($documenting_params) {
                break;
            }
        }

        // an ancestor of another method documenting the parameter is overridden by that one's docblock
        foreach ($documenting_params as $fq_class_name => $_) {
            foreach ($documenting_params as $other_fq_class_name => $_) {
                if ($other_fq_class_name !== $fq_class_name
                    && $this->isAncestorOf($fq_class_name, $other_fq_class_name)
                ) {
                    unset($documenting_params[$fq_class_name]);
                    break;
                }
            }
        }

        return [$documenting_params, $is_from_documenting_method];
    }

    /**
     * A template the override declares with the name of one of the overridden method is that one in the parameter types
     * it inherits, as if it repeated them, unless it declares it for something else: with a bound that isn't related to
     * the one of the overridden method, or with a parameter whose type isn't the one it has in the overridden method
     *
     * @param list<FunctionLikeParameter> $params
     * @param non-empty-array<string, MethodIdentifier> $inherited_from
     * @return list<FunctionLikeParameter>
     */
    private function replaceRedeclaredTemplates(
        Codebase $codebase,
        array $params,
        MethodStorage $storage,
        array $inherited_from,
        string $appearing_fq_class_name,
    ): array {
        if ($storage->template_types === null || count($inherited_from) > 1) {
            return $params;
        }

        $overridden_method_id = reset($inherited_from);
        $overridden_storage = $this->getStorage($overridden_method_id);
        $overridden_class_name = $this->classlike_storage_provider->get($overridden_method_id->fq_class_name)->name;
        $templates = [];

        foreach ($overridden_storage->template_types ?? [] as $template_name => $overridden_bounds) {
            $bounds = $storage->template_types[$template_name] ?? [];

            foreach ($bounds as $defining_class => $bound) {
                foreach ($overridden_bounds as $overridden_defining_class => $overridden_bound) {
                    $overridden_bound = self::localizeType(
                        $codebase,
                        $overridden_bound,
                        $appearing_fq_class_name,
                        $overridden_class_name,
                    );
                    (new MethodTemplateReplacer($templates))->traverse($overridden_bound);

                    if (UnionTypeComparator::isContainedBy($codebase, $overridden_bound, $bound)) {
                        $templates[$template_name][$overridden_defining_class] = [$defining_class, null];
                    } elseif (UnionTypeComparator::isContainedBy($codebase, $bound, $overridden_bound)) {
                        $templates[$template_name][$overridden_defining_class] = [$defining_class, $bound];
                    }
                }
            }
        }

        if ($templates === []) {
            return $params;
        }

        $replacer = new MethodTemplateReplacer($templates);

        foreach ($storage->params as $i => $param) {
            $overridden_type = $overridden_storage->params[$i]->type ?? null;

            if (!$param->has_docblock_type || $param->type === null) {
                continue;
            }

            if ($overridden_type !== null) {
                $overridden_type = self::localizeType(
                    $codebase,
                    $overridden_type,
                    $appearing_fq_class_name,
                    $overridden_class_name,
                );
                $replacer->traverse($overridden_type);
            }

            if ($overridden_type?->getId() !== $param->type->getId()) {
                foreach ($param->type->getTemplateTypes() as $template_type) {
                    foreach ($templates[$template_type->param_name] ?? [] as [$defining_class]) {
                        if ($defining_class === $template_type->defining_class) {
                            return $params;
                        }
                    }
                }
            }
        }

        foreach ($params as $i => $param) {
            if ($param->type === null || $param === ($storage->params[$i] ?? null)) {
                continue;
            }

            $type = $param->type;
            $replacer->traverse($type);
            $param->type = $type;
        }

        return $params;
    }

    /**
     * What a by-reference parameter of an inherited type holds after the call: nothing says it is of the type of the
     * argument that binds a template of the method (which may be a literal), so it is of the template's bound
     *
     * @param list<FunctionLikeParameter> $params
     */
    private function setInheritedOutTypes(
        Codebase $codebase,
        array $params,
        MethodStorage $storage,
        ClassLikeStorage $class_storage,
        string $method_name,
    ): void {
        foreach ($params as $i => $param) {
            if (!$param->by_ref
                || $param->out_type !== null
                || $param->type === null
                || $param === $storage->params[$i]
                || $param->type->getTemplateTypes() === []
            ) {
                continue;
            }

            [$template_types] = $this->getInheritedTemplates($codebase, $class_storage, $method_name, $storage);

            foreach ($storage->template_types ?? [] as $template_name => $bounds) {
                $template_types[$template_name] = ($template_types[$template_name] ?? []) + $bounds;
            }

            $out_type = $param->type;

            // a bound may name another template of the method
            foreach ($template_types as $_) {
                $out_type = TemplateInferredTypeReplacer::replace(
                    $out_type,
                    new TemplateResult($template_types, $template_types),
                    $codebase,
                );
            }

            $param->out_type = $out_type;
        }
    }

    /**
     * The templates of the overridden methods that the parameter types a method inherits from them may name, and their
     * defaults
     *
     * @return array{array<string, non-empty-array<string, Union>>, array<string, Union>}
     */
    public function getInheritedTemplates(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $method_name,
        MethodStorage $storage,
    ): array {
        $template_types = [];
        $template_defaults = [];

        foreach ($this->getOverriddenMethodsDocumentingParams($class_storage, $method_name) as $overridden_method_id) {
            $overridden_storage = $this->getStorage($overridden_method_id);

            foreach ($storage->params as $i => $param) {
                if ($param->has_docblock_type || !($overridden_storage->params[$i]->has_docblock_type ?? false)) {
                    continue;
                }

                $overridden_class_name
                    = $this->classlike_storage_provider->get($overridden_method_id->fq_class_name)->name;

                foreach ($overridden_storage->template_types ?? [] as $template_name => $bounds) {
                    foreach ($bounds as $defining_class => $bound) {
                        $template_types[$template_name][$defining_class] ??= self::localizeType(
                            $codebase,
                            $bound,
                            $class_storage->name,
                            $overridden_class_name,
                        );
                    }
                }

                $template_defaults += $overridden_storage->template_defaults;

                break;
            }
        }

        return [$template_types, $template_defaults];
    }

    /**
     * A native type with its `self` and `parent` resolved in the class that declares it
     */
    private function expandSignatureType(Codebase $codebase, Union $type, string $fq_class_name): Union
    {
        $class_storage = $this->classlike_storage_provider->get($fq_class_name);

        return TypeExpander::expandUnion(
            $codebase,
            $type,
            $class_storage->name,
            $class_storage->name,
            $class_storage->parent_class,
            false,
        );
    }

    public static function localizeType(
        Codebase $codebase,
        Union $type,
        string $appearing_fq_class_name,
        string $base_fq_class_name,
    ): Union {
        $class_storage = $codebase->classlike_storage_provider->get($appearing_fq_class_name);
        $extends = $class_storage->template_extended_params;

        if (!$extends) {
            return $type;
        }

        (new TypeLocalizer(
            $extends,
            $base_fq_class_name,
        ))->traverse($type);

        return $type;
    }

    /**
     * @param array<string, array<string, Union>> $extends
     * @return list<Atomic>
     * @psalm-pure
     */
    public static function getExtendedTemplatedTypes(
        TTemplateParam $atomic_type,
        array $extends,
    ): array {
        $extra_added_types = [];

        if (isset($extends[$atomic_type->defining_class][$atomic_type->param_name])) {
            $extended_param = $extends[$atomic_type->defining_class][$atomic_type->param_name];

            foreach ($extended_param->getAtomicTypes() as $extended_atomic_type) {
                if ($extended_atomic_type instanceof TTemplateParam) {
                    $extra_added_types = [...$extra_added_types, ...self::getExtendedTemplatedTypes(
                        $extended_atomic_type,
                        $extends,
                    )];
                } else {
                    $extra_added_types[] = $extended_atomic_type;
                }
            }
        } else {
            $extra_added_types[] = $atomic_type;
        }

        return $extra_added_types;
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
            $class_storage = $this->classlike_storage_provider->get($original_fq_class_name);

            if ($class_storage->abstract && isset($class_storage->overridden_method_ids[$original_method_name])) {
                $appearing_method_id = reset($class_storage->overridden_method_ids[$original_method_name]);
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
        ) {
            if ($original_method_name === 'cases') {
                if ($original_class_storage->enum_cases === []) {
                    return Type::getEmptyArray();
                }
                $types = [];

                foreach ($original_class_storage->enum_cases as $case_name => $_) {
                    $types[] = new Union([new TEnumCase($original_fq_class_name, $case_name)]);
                }

                $list = TKeyedArray::make($types, null, null, true);
                return new Union([$list]);
            }
        }

        if ($appearing_fq_class_name === 'BackedEnum'
            && $original_class_storage->is_enum
            && $original_class_storage->enum_type
        ) {
            if (($original_method_name === 'from'
                || $original_method_name === 'tryfrom'
                ) && $source_analyzer
                && isset($args[0])
                && ($first_arg_type = $source_analyzer->getNodeTypeProvider()->getType($args[0]->value))
            ) {
                $arg_atomic_types = [];
                foreach ($first_arg_type->getAtomicTypes() as $arg_atomic_type) {
                    if ($arg_atomic_type instanceof TTemplateValueOf) {
                        $arg_atomic_type = new TValueOf($arg_atomic_type->as);
                    }

                    $arg_atomic_types[] = $arg_atomic_type;
                }
                $first_arg_type = TypeExpander::expandUnion(
                    $codebase,
                    new Union($arg_atomic_types),
                    null,
                    null,
                    null,
                );
                $types = [];
                foreach ($original_class_storage->enum_cases as $case_name => $case_storage) {
                    $case_value = $case_storage->getValue($this->classlikes);

                    if (UnionTypeComparator::isContainedBy(
                        $codebase,
                        // XXX: why TString? Perhaps it should be string|int?
                        new Union([$case_value ?? new TString()]),
                        $first_arg_type,
                    )) {
                        $types[] = new TEnumCase($original_fq_class_name, $case_name);
                    }
                }
                if ($types) {
                    if ($original_method_name === 'tryfrom') {
                        $types[] = new TNull();
                    }
                    return new Union($types);
                }
                return $original_method_name === 'tryfrom' ? Type::getNull() : Type::getNever();
            }
        }

        if (!$appearing_fq_class_storage->user_defined
            && !$appearing_fq_class_storage->stubbed
            && InternalCallMapHandler::inCallMap((string) $appearing_method_id)
        ) {
            if ((string) $appearing_method_id === 'Closure::fromcallable'
                && isset($args[0])
                && $source_analyzer
                && ($first_arg_type = $source_analyzer->getNodeTypeProvider()->getType($args[0]->value))
                && $first_arg_type->isSingleAtomic()
            ) {
                foreach ($first_arg_type->getAtomicTypes() as $atomic_type) {
                    if ($atomic_type instanceof TCallable
                        || $atomic_type instanceof TClosure
                    ) {
                        $callable_type = $atomic_type;

                        return new Union([new TClosure(
                            $callable_type->params,
                            $callable_type->return_type,
                        )]);
                    }

                    if ($atomic_type instanceof TNamedObject
                        && $this->methodExists(
                            $codebase,
                            new MethodIdentifier($atomic_type->value, '__invoke'),
                        )
                    ) {
                        $invokable_storage = $this->getStorage(
                            new MethodIdentifier($atomic_type->value, '__invoke'),
                        );

                        return new Union([new TClosure(
                            $invokable_storage->params,
                            $invokable_storage->return_type,
                        )]);
                    }
                }
            }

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

        $class_storage = $this->classlike_storage_provider->get($appearing_fq_class_name);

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

            // a method that only documents its params says nothing more of the return type than its signature, which
            // the signature of the overriding method already fits
            if ($overridden_storage->return_type
                && ($overridden_storage->has_docblock_return_type || !$candidate_type)
            ) {
                // a docblock `@return null` stands for void, a native `null` return type is a type of its own
                if ($overridden_storage->return_type->isNull()
                    && !$overridden_storage->signature_return_type?->isNull()
                ) {
                    return Type::getVoid();
                }

                if (!$candidate_type || !$source_analyzer) {
                    $self_class = $overridden_method_id->fq_class_name;

                    return $overridden_storage->return_type;
                }

                if ($candidate_type->getId() === $overridden_storage->return_type->getId()) {
                    $self_class = $appearing_fq_class_storage->name;

                    return $candidate_type;
                }

                $overridden_class_storage =
                    $this->classlike_storage_provider->get($overridden_method_id->fq_class_name);

                $overridden_storage_return_type = TypeExpander::expandUnion(
                    $codebase,
                    $overridden_storage->return_type,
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

                    if ($found_generic_params) {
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

                        return $attempted_intersection;
                    }

                    $self_class = $appearing_fq_class_storage->name;

                    return $candidate_type;
                }

                if ($old_contained_by_new) {
                    $self_class = $appearing_fq_class_storage->name;

                    return $candidate_type;
                }

                $self_class = $overridden_method_id->fq_class_name;

                return $overridden_storage_return_type;
            }
        }

        if ($candidate_type) {
            $self_class = $appearing_fq_class_storage->name;

            return $candidate_type;
        }

        if (!isset($class_storage->overridden_method_ids[$appearing_method_name])) {
            return null;
        }

        foreach ($class_storage->overridden_method_ids[$appearing_method_name] as $overridden_method_id) {
            $overridden_storage = $this->getStorage($overridden_method_id);

            if ($overridden_storage->return_type) {
                if ($overridden_storage->return_type->isNull()
                    && !$overridden_storage->signature_return_type?->isNull()
                ) {
                    if ($candidate_type && !$candidate_type->isVoid()) {
                        return null;
                    }

                    $candidate_type = Type::getVoid();
                    continue;
                }

                $fq_overridden_class = $overridden_method_id->fq_class_name;

                $overridden_class_storage =
                    $this->classlike_storage_provider->get($fq_overridden_class);

                $overridden_return_type = $overridden_storage->return_type;

                $self_class = $overridden_class_storage->name;

                if ($candidate_type && $source_analyzer && !$candidate_type->isMixed()) {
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

                        return null;
                    }

                    if ($old_contained_by_new) {
                        continue;
                    }
                }

                $candidate_type = $overridden_return_type;
            }
        }

        return $candidate_type;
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

        $fq_class_storage = $this->classlike_storage_provider->get($method_id->fq_class_name);

        if (!$fq_class_storage->user_defined && InternalCallMapHandler::inCallMap((string) $method_id)) {
            return false;
        }

        return $this->getStorage($method_id)->returns_by_ref;
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public function getMethodReturnTypeLocation(
        MethodIdentifier $method_id,
        ?CodeLocation &$defined_location = null,
    ): ?CodeLocation {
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
                    break;
                }
            }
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
        $fq_class_name = $this->classlikes->getUnAliasedName($method_id->fq_class_name);

        $class_storage = $this->classlike_storage_provider->get($fq_class_name);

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
     * Get the class this method appears in (vs is declared in, which could give a trait
     *
     * @psalm-mutation-free
     */
    public function getAppearingMethodId(
        MethodIdentifier $method_id,
    ): ?MethodIdentifier {
        $fq_class_name = $this->classlikes->getUnAliasedName($method_id->fq_class_name);

        $class_storage = $this->classlike_storage_provider->get($fq_class_name);

        $method_name = $method_id->method_name;

        return $class_storage->appearing_method_ids[$method_name] ?? null;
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

            throw new UnexpectedValueException('$storage should not be null for ' . $method_id);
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
                throw new UnexpectedValueException('$storage should not be null for ' . $method_id);
            }
        }

        $declaring_fq_class_name = $declaring_method_id->fq_class_name;

        return $this->classlike_storage_provider->get($declaring_fq_class_name);
    }

    /** @psalm-mutation-free */
    public function getStorage(MethodIdentifier $method_id, bool $with_pseudo = false): MethodStorage
    {
        try {
            $class_storage = $this->classlike_storage_provider->get($method_id->fq_class_name);
        } catch (InvalidArgumentException $e) {
            throw new UnexpectedValueException($e->getMessage());
        }

        $method_name = $method_id->method_name;
        $method_storage = $class_storage->methods[$method_name] ?? null;
        if ($method_storage === null && $with_pseudo) {
            $method_storage = $class_storage->pseudo_methods[$method_name]
                ?? $class_storage->pseudo_static_methods[$method_name]
                ?? null;
        }

        if ($method_storage === null) {
            throw new UnexpectedValueException(
                '$storage should not be null for ' . $method_id,
            );
        }

        return $method_storage;
    }

    /**
     * The overridden methods whose docblock documents parameters, the nearest first
     *
     * @return list<MethodIdentifier>
     * @psalm-mutation-free
     */
    private function getOverriddenMethodsDocumentingParams(
        ClassLikeStorage $class_storage,
        string $method_name,
    ): array {
        $method_ids = [];

        foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
            if ($this->hasStorage($overridden_method_id)
                && $this->getStorage($overridden_method_id)->has_docblock_param_types
            ) {
                $method_ids[] = $overridden_method_id;
            }
        }

        return $method_ids;
    }

    /**
     * Whether the first class or interface is a parent or an interface of the second
     *
     * @psalm-mutation-free
     */
    private function isAncestorOf(string $ancestor_fq_class_name, string $fq_class_name): bool
    {
        $ancestor_fq_class_name_lc = strtolower($ancestor_fq_class_name);
        $class_storage = $this->classlike_storage_provider->get($fq_class_name);

        return isset($class_storage->parent_classes[$ancestor_fq_class_name_lc])
            || isset($class_storage->parent_interfaces[$ancestor_fq_class_name_lc])
            || isset($class_storage->class_implements[$ancestor_fq_class_name_lc]);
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

        $method_name = $method_id->method_name;

        if (!isset($class_storage->methods[$method_name])) {
            return false;
        }

        return true;
    }
}
