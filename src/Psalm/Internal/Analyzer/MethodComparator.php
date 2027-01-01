<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeTraverser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\Reflection;
use Psalm\Internal\FileManipulation\FileManipulationBuffer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\PhpVisitor\ParamReplacementVisitor;
use Psalm\Internal\Type\Comparator\LowerBoundProof;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\FunctionPurityTemplateReplacer;
use Psalm\Issue\ConstructorSignatureMismatch;
use Psalm\Issue\DeprecatedMethod;
use Psalm\Issue\ImmutableDependency;
use Psalm\Issue\ImplementedParamTypeMismatch;
use Psalm\Issue\ImplementedReturnTypeMismatch;
use Psalm\Issue\InvalidAttribute;
use Psalm\Issue\LessSpecificImplementedReturnType;
use Psalm\Issue\MethodSignatureMismatch;
use Psalm\Issue\MethodSignatureMustProvideReturnType;
use Psalm\Issue\MismatchingDocblockParamType;
use Psalm\Issue\MismatchingDocblockReturnType;
use Psalm\Issue\MoreSpecificImplementedParamType;
use Psalm\Issue\OverriddenMethodAccess;
use Psalm\Issue\ParamNameMismatch;
use Psalm\Issue\TraitMethodSignatureMismatch;
use Psalm\IssueBuffer;
use Psalm\Storage\AttributeStorage;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\NamedArguments;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TIntRange;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;
use ReflectionClass;
use ReflectionException;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_find;
use function array_intersect_key;
use function array_key_first;
use function array_key_last;
use function array_map;
use function array_values;
use function class_exists;
use function count;
use function implode;
use function in_array;
use function interface_exists;
use function max;
use function preg_match;
use function preg_replace;
use function reset;
use function serialize;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;

/**
 * @internal
 * @psalm-import-type CapabilitySet from Capabilities
 */
final class MethodComparator
{
    /**
     * @param ClassLikeStorage $implementer_class_storage the class using the trait, if the implementer is one
     * @param string[] $suppressed_issues
     */
    private function __construct(
        private readonly Codebase $codebase,
        private readonly ?ClassMethod $stmt,
        private readonly ClassLikeStorage $implementer_classlike_storage,
        private readonly ClassLikeStorage $implementer_class_storage,
        private readonly ClassLikeStorage $guide_classlike_storage,
        private readonly MethodStorage $implementer_method_storage,
        private readonly MethodStorage $guide_method_storage,
        private readonly string $implementer_called_class_name,
        private readonly string $cased_implementer_method_id,
        private readonly string $cased_guide_method_id,
        private readonly CodeLocation $code_location,
        private readonly array $suppressed_issues,
        private readonly bool $prevent_abstract_override,
        private readonly bool $prevent_method_signature_mismatch,
    ) {
    }

    /**
     * @param  string[]         $suppressed_issues
     */
    public static function compare(
        Codebase $codebase,
        ?ClassMethod $stmt,
        ClassLikeStorage $implementer_classlike_storage,
        ClassLikeStorage $guide_classlike_storage,
        MethodStorage $implementer_method_storage,
        MethodStorage $guide_method_storage,
        string $implementer_called_class_name,
        int $implementer_visibility,
        CodeLocation $code_location,
        array $suppressed_issues,
        bool $prevent_abstract_override = true,
        bool $prevent_method_signature_mismatch = true,
    ): void {
        $guide_method_name_lc = strtolower($guide_method_storage->cased_name ?? '');

        $implementer_method_id = new MethodIdentifier(
            $implementer_classlike_storage->name,
            $guide_method_name_lc,
        );

        $implementer_declaring_method_id = $codebase->methods->getDeclaringMethodId(
            $implementer_method_id,
        );

        $cased_implementer_method_id = $implementer_classlike_storage->name . '::'
            . $implementer_method_storage->cased_name;

        $cased_guide_method_id = $guide_classlike_storage->name . '::' . $guide_method_storage->cased_name;

        $codebase->methods->file_reference_provider->addMethodDependencyToClassMember(
            strtolower((string)($implementer_declaring_method_id ?? $implementer_method_id)),
            strtolower($cased_guide_method_id),
        );

        if (self::isIntroducedLater($codebase, $guide_classlike_storage, $guide_method_name_lc)) {
            return;
        }

        $suppressed_issues += $implementer_classlike_storage->details?->suppressed_issues ?? [];

        // the class that takes the method from a trait overrides the deprecated method too, and its bindings apply
        $implementer_class_storage = ($implementer_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
            && $codebase->classlike_storage_provider->has($implementer_called_class_name)
            ? $codebase->classlike_storage_provider->get($implementer_called_class_name)
            : $implementer_classlike_storage;

        (new self(
            $codebase,
            $stmt,
            $implementer_classlike_storage,
            $implementer_class_storage,
            $guide_classlike_storage,
            $implementer_method_storage,
            $guide_method_storage,
            $implementer_called_class_name,
            $cased_implementer_method_id,
            $cased_guide_method_id,
            $code_location,
            $suppressed_issues,
            $prevent_abstract_override,
            $prevent_method_signature_mismatch,
        ))->compareMethods($guide_method_name_lc, $implementer_visibility);
    }

    /**
     * @param lowercase-string $guide_method_name_lc
     */
    private function compareMethods(string $guide_method_name_lc, int $implementer_visibility): void
    {
        // a method that has to be implemented is not a choice of the class implementing it
        if ($this->guide_method_storage->deprecated
            && ($this->guide_method_storage->flags & FunctionLikeStorage::ABSTRACT) === 0
            && ($this->guide_classlike_storage->flags & ClassLikeStorage::IS_INTERFACE) === 0
            && !$this->implementer_method_storage->deprecated
            && ($this->implementer_classlike_storage->flags & ClassLikeStorage::DEPRECATED) === 0
            && ($this->implementer_class_storage->flags & ClassLikeStorage::DEPRECATED) === 0
            && $this->guide_method_storage->cased_name !== '__construct'
            && $this->isClosestOverriddenMethod()
        ) {
            IssueBuffer::maybeAdd(
                new DeprecatedMethod(
                    'Method ' . $this->cased_implementer_method_id . ' overrides the deprecated method '
                        . $this->cased_guide_method_id,
                    $this->code_location,
                    strtolower($this->cased_guide_method_id),
                ),
                $this->suppressed_issues + ($this->implementer_class_storage->details?->suppressed_issues ?? []),
            );
        }

        $this->checkForObviousMethodMismatches($implementer_visibility);

        $this->checkCapabilities();

        if ($this->prevent_method_signature_mismatch
            && ($this->implementer_method_storage->details?->type_template_lower_bounds ?? []) !== []
            && ($this->guide_method_storage->template_types ?? []) !== []
        ) {
            $this->compareTemplateLowerBounds();
        }

        [$guide_signature_return_type, $guide_has_tentative_return_type] = self::getSignatureReturnType(
            $this->guide_classlike_storage,
            $this->guide_method_storage,
        );

        $return_type_will_change = self::getReturnTypeWillChange($this->implementer_method_storage);
        $ignore_tentative_return_type = $guide_has_tentative_return_type && $return_type_will_change !== null;

        if ($guide_signature_return_type && $this->prevent_method_signature_mismatch
            && !$ignore_tentative_return_type
            && (($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
                || $this->implementer_method_storage->signature_return_type)
        ) {
            $this->compareMethodSignatureReturnTypes($guide_signature_return_type);
        }

        if ($this->prevent_method_signature_mismatch
            && ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0
            && ($this->implementer_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
            // PHP 8 supplies string for declared __toString methods, but not trait methods aliased to it.
            && ($this->codebase->analysis_php_version_id < 8_00_00
                || strtolower($this->implementer_method_storage->cased_name ?? '') !== '__tostring')
            && $guide_signature_return_type
            && !$this->implementer_method_storage->signature_return_type
            && !$ignore_tentative_return_type
        ) {
            IssueBuffer::maybeAdd(
                new MethodSignatureMustProvideReturnType(
                    'Method ' . $this->cased_implementer_method_id . ' must have a return type signature',
                    $this->implementer_method_storage->location ?: $this->code_location,
                ),
                $this->suppressed_issues,
            );
        }

        // only the tentative return type of a native method can be silenced by the attribute
        if ($return_type_will_change !== null
            && $this->prevent_method_signature_mismatch
            && ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
            && $guide_signature_return_type
            && !array_any(
                $this->implementer_classlike_storage->overridden_method_ids[$guide_method_name_lc] ?? [],
                // the attribute is needed when the method breaks the tentative return type of a native method
                function (MethodIdentifier $overridden_id): bool {
                    if (($this->codebase->classlike_storage_provider->get($overridden_id->fq_class_name)->flags & ClassLikeStorage::USER_DEFINED) !== 0
                        || InternalCallMapHandler::getReturnTypeKind((string) $overridden_id) !== 'tentative'
                    ) {
                        return false;
                    }

                    $native_return_type = InternalCallMapHandler::getSignatureReturnType((string) $overridden_id);

                    return $native_return_type === null
                        || !$this->implementer_method_storage->signature_return_type
                        || !UnionTypeComparator::isContainedBy(
                            $this->codebase,
                            $this->implementer_method_storage->signature_return_type,
                            $native_return_type,
                        );
                },
            )
        ) {
            IssueBuffer::maybeAdd(
                new InvalidAttribute(
                    'ReturnTypeWillChange has no effect on ' . $this->cased_implementer_method_id
                        . ', which overrides a method that is not native',
                    $return_type_will_change->location,
                ),
                $this->suppressed_issues,
            );
        }
        // a trait method takes the docblock of the parent method per using class (see Populator), not per storage
        $inherits_return_type = $this->implementer_method_storage->inherited_return_type
            || (($this->implementer_method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE) === 0
                && isset($this->codebase->classlike_storage_provider->get($this->implementer_called_class_name)
                    ->documenting_method_ids[$guide_method_name_lc]));

        // an inherited docblock refines a native return type, but cannot replace one it does not overlap
        // (see Methods::getMethodReturnType())
        if ($this->guide_method_storage->return_type
            && $this->implementer_method_storage->return_type
            && (!$inherits_return_type || $this->implementer_method_storage->signature_return_type)
            && ($this->guide_method_storage->signature_return_type !== $this->guide_method_storage->return_type
                || $this->implementer_method_storage->signature_return_type
                    !== $this->implementer_method_storage->return_type)
            && ($this->implementer_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
            && (($this->guide_classlike_storage->flags & ClassLikeStorage::STUBBED) === 0 || $this->guide_classlike_storage->template_types)
        ) {
            $this->compareMethodDocblockReturnTypes(
                $this->guide_method_storage->return_type,
                $this->implementer_method_storage->return_type,
                $inherits_return_type,
            );
        }

        $this->compareParams();
    }

    private function compareParams(): void
    {
        // a variadic parameter that only the docblock of a library method describes does not constrain an override
        $guide_params = array_values(array_filter(
            self::getComparedParams($this->guide_method_storage),
            static fn(FunctionLikeParameter $param): bool => ($param->flags & FunctionLikeParameter::IS_DOCBLOCK_ONLY) === 0,
        ));
        $implementer_params = self::getComparedParams($this->implementer_method_storage);

        foreach ($guide_params as $i => $guide_param) {
            if (!isset($implementer_params[$i])) {
                // a variadic parameter takes every argument after the ones before it, so it has to accept
                // each of the parameters of the guide that it covers
                $variadic_index = array_key_last($implementer_params);

                if ($variadic_index !== null && ($implementer_params[$variadic_index]->flags & FunctionLikeParameter::IS_VARIADIC) !== 0) {
                    $this->compareMethodParams($guide_param, $implementer_params[$variadic_index], $variadic_index, $i);

                    continue;
                }

                if (!$this->prevent_abstract_override
                    && $i >= $this->guide_method_storage->required_param_count
                    && ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0
                ) {
                    continue;
                }

                IssueBuffer::maybeAdd(
                    new MethodSignatureMismatch(
                        'Method ' . $this->cased_implementer_method_id . ' has fewer parameters than parent method ' .
                            $this->cased_guide_method_id,
                        $this->code_location,
                    ),
                    $this->suppressed_issues,
                );

                return;
            }

            $this->compareMethodParams(
                $this->getDocumentedGuideParam($guide_param, $i),
                $implementer_params[$i],
                $i,
                $i,
            );
        }

        if ($this->prevent_method_signature_mismatch) {
            $this->compareWithVariadicGuideParam($guide_params, $implementer_params);
        }

        if ((($this->guide_classlike_storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0
             || ($this->guide_classlike_storage->flags & ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE) !== 0
             || ($this->guide_method_storage->flags & FunctionLikeStorage::ABSTRACT) !== 0
             || $this->guide_method_storage->cased_name !== '__construct'
             || $this->implementer_method_storage->cased_name !== '__construct')
            && $this->implementer_method_storage->required_param_count
                > $this->guide_method_storage->required_param_count
        ) {
            IssueBuffer::maybeAdd(
                $this->createSignatureMismatch(
                    'Method ' . $this->cased_implementer_method_id . ' has more required parameters than parent method '
                        . $this->cased_guide_method_id,
                    $this->code_location,
                ),
                $this->suppressed_issues,
            );
        }
    }

    /**
     * A variadic parameter takes any number of arguments, so an override has to take them too, with the same type
     *
     * @param  list<FunctionLikeParameter> $guide_params
     * @param  list<FunctionLikeParameter> $implementer_params
     */
    private function compareWithVariadicGuideParam(array $guide_params, array $implementer_params): void
    {
        $variadic_offset = array_key_last($guide_params);

        // a stub may give a variadic parameter to a native method that has none
        if ($variadic_offset === null
            || ($guide_params[$variadic_offset]->flags & FunctionLikeParameter::IS_VARIADIC) === 0
            || ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0
            || ($this->guide_classlike_storage->flags & ClassLikeStorage::STUBBED) !== 0
        ) {
            return;
        }

        foreach ($implementer_params as $i => $implementer_param) {
            if ($i > $variadic_offset) {
                $this->compareMethodParams($guide_params[$variadic_offset], $implementer_param, $i, $variadic_offset);
            }
        }

        // a required parameter in place of the variadic one is reported as such
        if ($this->implementer_method_storage->required_param_count <= $this->guide_method_storage->required_param_count
            && !array_any($implementer_params, static fn(FunctionLikeParameter $param): bool => ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0)
        ) {
            IssueBuffer::maybeAdd(
                $this->createSignatureOrTraitMismatch(
                    'Method ' . $this->cased_implementer_method_id . ' must have a variadic parameter, as '
                        . $this->cased_guide_method_id . ' does',
                    $this->code_location,
                ),
                $this->suppressed_issues,
            );
        }
    }

    /** @psalm-mutation-free */
    private function createSignatureMismatch(
        string $message,
        CodeLocation $location,
    ): MethodSignatureMismatch|ConstructorSignatureMismatch {
        return $this->implementer_method_storage->cased_name === '__construct'
            ? new ConstructorSignatureMismatch($message, $location)
            : new MethodSignatureMismatch($message, $location);
    }

    /**
     * Before version 8.0, PHP does not compare the abstract method of a trait with the one of the class using it
     *
     * @psalm-mutation-free
     */
    private function createSignatureOrTraitMismatch(
        string $message,
        CodeLocation $location,
    ): MethodSignatureMismatch|ConstructorSignatureMismatch|TraitMethodSignatureMismatch {
        return $this->codebase->analysis_php_version_id < 8_00_00
            && (($this->guide_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0) !== (($this->implementer_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0)
            && in_array($this->guide_classlike_storage->name, $this->implementer_classlike_storage->used_traits, true)
            && $this->implementer_method_storage->defining_fqcln === $this->implementer_classlike_storage->name
            && (($this->implementer_method_storage->flags & FunctionLikeStorage::ABSTRACT) !== 0 || ($this->guide_method_storage->flags & FunctionLikeStorage::ABSTRACT) !== 0)
            ? new TraitMethodSignatureMismatch($message, $location)
            : $this->createSignatureMismatch($message, $location);
    }

    /**
     * Where the mismatch of a parameter is reported: at the parameter, unless it is outside of the project
     *
     * @psalm-mutation-free
     */
    private function getParamLocation(FunctionLikeParameter $implementer_param): CodeLocation
    {
        return $implementer_param->location
            && $this->codebase->config->isInProjectDirs($implementer_param->location->file_path)
            ? $implementer_param->location
            : $this->code_location;
    }

    /**
     * Whether the method is the one the parent of the class has, not one that parent overrides itself
     *
     * @psalm-capabilities read-props
     */
    private function isClosestOverriddenMethod(): bool
    {
        $parent_class = $this->codebase->classlike_storage_provider->has($this->implementer_called_class_name)
            ? $this->codebase->classlike_storage_provider->get($this->implementer_called_class_name)->parent_class
            : null;

        if ($parent_class === null || $this->guide_method_storage->cased_name === null) {
            return false;
        }

        $parent_method_id = $this->codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($parent_class, strtolower($this->guide_method_storage->cased_name)),
        );

        return $parent_method_id !== null
            && $this->codebase->methods->hasStorage($parent_method_id)
            && $this->codebase->methods->getStorage($parent_method_id) === $this->guide_method_storage;
    }

    /**
     * An override may lower or drop the lower bound of a method template (`@template U super Cat`), but not raise it
     * or add one: it must take each type the parent method's template may be. The templates of the two methods
     * correspond by position; one the parent method lacks is not compared. The lower bounds may name the templates of
     * the classes declaring the methods, which the class compared (one using a trait, or inheriting the method) binds.
     */
    private function compareTemplateLowerBounds(): void
    {
        $codebase = $this->codebase;
        $called_class_storage = $codebase->classlike_storage_provider->get($this->implementer_called_class_name);
        $method_id = new MethodIdentifier(
            $called_class_storage->name,
            strtolower((string) $this->implementer_method_storage->cased_name),
        );
        // `self` and `parent` of a trait are those of the class using it, `static<...>` has the type arguments of the
        // class declaring it
        $bind = static function (
            ClassLikeStorage $class_storage,
            Union $type,
        ) use (
            $codebase,
            $called_class_storage,
            $method_id,
        ): Union {
            self::transformTemplates(
                $codebase,
                $called_class_storage,
                $class_storage->name,
                $type,
                $called_class_storage->name,
                $called_class_storage->name,
                ($called_class_storage->flags & ClassLikeStorage::FINAL) !== 0,
            );

            if (($class_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0) {
                $class_storage = $codebase->classlike_storage_provider->get(
                    $codebase->methods->getAppearingMethodId($method_id)->fq_class_name
                        ?? $called_class_storage->name,
                );
            }

            return TypeExpander::expandUnion(
                $codebase,
                $type,
                $class_storage->name,
                $called_class_storage->name,
                $class_storage->parent_class,
                true,
                false,
                ($called_class_storage->flags & ClassLikeStorage::FINAL) !== 0,
            );
        };
        // the templates written in the docblocks, not those a conditional return type generates, by position
        $guide_templates = [];

        foreach ($this->guide_method_storage->template_types ?? [] as $template_name => $_) {
            if (!str_starts_with($template_name, 'TGeneratedFromParam')) {
                $guide_templates[] = $template_name;
            }
        }

        $offset = 0;

        foreach ($this->implementer_method_storage->template_types ?? [] as $template_name => $type_map) {
            if (str_starts_with($template_name, 'TGeneratedFromParam')) {
                continue;
            }

            $guide_template = $guide_templates[$offset++] ?? null;
            $lower_bound = $codebase->type_template_lower_bounds->get(array_key_first($type_map), $template_name);

            if ($lower_bound === null || $guide_template === null) {
                continue;
            }

            $lower_bound = $bind($this->implementer_classlike_storage, $lower_bound);
            $guide_lower_bound = $codebase->type_template_lower_bounds->get(
                array_key_first($this->guide_method_storage->template_types[$guide_template] ?? []) ?? '',
                $guide_template,
            );

            if ($guide_lower_bound !== null) {
                $guide_lower_bound = $bind($this->guide_classlike_storage, $guide_lower_bound);

                if (LowerBoundProof::isContainedBy($codebase, $lower_bound, $guide_lower_bound)) {
                    continue;
                }
            }

            IssueBuffer::maybeAdd(
                new MethodSignatureMismatch(
                    'Template ' . $template_name . ' of method ' . $this->cased_implementer_method_id
                        . ' has the lower bound ' . $lower_bound->getId() . ', '
                        . ($guide_lower_bound === null
                            ? 'but the corresponding template of parent method ' . $this->cased_guide_method_id
                                . ' has no lower bound'
                            : 'which is not within the lower bound ' . $guide_lower_bound->getId()
                                . ' of the corresponding template of parent method ' . $this->cased_guide_method_id),
                    $this->code_location,
                ),
                $this->suppressed_issues + ($called_class_storage->details?->suppressed_issues ?? []),
            );
        }
    }

    /**
     * A `@method` the direct parent (each direct parent interface) also has was compared there, or isn't analyzed
     * there, so here it's only compared with the methods that parent neither declares nor overrides
     */
    public static function comparePseudoMethods(Codebase $codebase, ClassLikeStorage $class_storage): void
    {
        if (!($class_storage->magic?->pseudo_methods ?? []) && !($class_storage->magic?->pseudo_static_methods ?? [])) {
            return;
        }

        $parent_storages = [];

        foreach (($class_storage->flags & ClassLikeStorage::IS_INTERFACE) !== 0
            ? $class_storage->details?->direct_interface_parents ?? []
            : array_filter([$class_storage->parent_class]) as $parent_name) {
            // a parent that doesn't exist has no storage, and is reported as undefined elsewhere
            $parent_storage = $codebase->classlikes->getStorageFor($parent_name);

            if ($parent_storage) {
                $parent_storages[] = $parent_storage;
            }
        }

        foreach ($class_storage->magic?->pseudo_methods ?? [] as $pseudo_method_name => $pseudo_method_storage) {
            self::comparePseudoMethod(
                $codebase,
                $class_storage,
                $parent_storages,
                $pseudo_method_name,
                $pseudo_method_storage,
                false,
            );
        }

        foreach ($class_storage->magic?->pseudo_static_methods ?? [] as $pseudo_method_name => $pseudo_method_storage) {
            self::comparePseudoMethod(
                $codebase,
                $class_storage,
                $parent_storages,
                $pseudo_method_name,
                $pseudo_method_storage,
                true,
            );
        }
    }

    /**
     * @param list<ClassLikeStorage> $parent_storages
     * @param lowercase-string $pseudo_method_name
     */
    private static function comparePseudoMethod(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        array $parent_storages,
        string $pseudo_method_name,
        MethodStorage $pseudo_method_storage,
        bool $is_static,
    ): void {
        $fq_class_name = $class_storage->name;

        $overridden_method_ids = $codebase->methods->getOverriddenMethodIds(
            new MethodIdentifier($fq_class_name, $pseudo_method_name),
        );

        $declaring_class = self::getDeclaringPseudoMethodClass($class_storage, $pseudo_method_name, $is_static);

        foreach ($parent_storages as $parent_storage) {
            if ($declaring_class !== null
                && $declaring_class === self::getDeclaringPseudoMethodClass(
                    $parent_storage,
                    $pseudo_method_name,
                    $is_static,
                )
            ) {
                $parent_own_method_id = self::getOwnMethodId($parent_storage, $pseudo_method_name);

                $overridden_method_ids = array_diff_key(
                    $overridden_method_ids,
                    $parent_storage->overridden_method_ids[$pseudo_method_name] ?? [],
                    $parent_own_method_id ? [$parent_own_method_id->fq_class_name => true] : [],
                );
            }
        }

        $own_method_id = self::getOwnMethodId($class_storage, $pseudo_method_name);

        if ($own_method_id) {
            $overridden_method_ids[$own_method_id->fq_class_name] = $own_method_id;
        }

        if ($pseudo_method_name !== '__construct'
            && $pseudo_method_storage->location
        ) {
            foreach ($overridden_method_ids as $overridden_method_id) {
                $parent_method_storage = $codebase->methods->getStorage($overridden_method_id);

                $overridden_fq_class_name = $overridden_method_id->fq_class_name;

                $parent_storage = $codebase->classlike_storage_provider->get($overridden_fq_class_name);

                // a call from outside reaches `__call` or `__callStatic` instead of a method that isn't public
                $visibility_storage = $overridden_method_id === $own_method_id ? $class_storage : $parent_storage;

                if (($visibility_storage->details?->trait_visibility_map[$overridden_method_id->method_name]
                        ?? $parent_method_storage->visibility) !== ClassLikeAnalyzer::VISIBILITY_PUBLIC
                ) {
                    continue;
                }

                self::compare(
                    $codebase,
                    null,
                    $class_storage,
                    $parent_storage,
                    $pseudo_method_storage,
                    $parent_method_storage,
                    $fq_class_name,
                    $pseudo_method_storage->visibility,
                    $class_storage->location ?: $pseudo_method_storage->location,
                    $class_storage->details?->suppressed_issues ?? [],
                    true,
                    false,
                );
            }
        }
    }

    /**
     * The method the class itself has, be it declared in it or in a trait it uses
     *
     * @param lowercase-string $method_name
     * @psalm-capabilities read-props
     */
    private static function getOwnMethodId(ClassLikeStorage $storage, string $method_name): ?MethodIdentifier
    {
        $appearing_method_id = $storage->appearing_method_ids[$method_name] ?? null;

        return $appearing_method_id !== null
            && strtolower($appearing_method_id->fq_class_name) === strtolower($storage->name)
            ? $storage->declaring_method_ids[$method_name] ?? null
            : null;
    }

    /**
     * @param lowercase-string $method_name
     * @psalm-capabilities read-props
     */
    private static function getDeclaringPseudoMethodClass(
        ClassLikeStorage $storage,
        string $method_name,
        bool $is_static,
    ): ?string {
        return ($is_static
            ? $storage->magic?->declaring_pseudo_static_method_ids ?? []
            : $storage->magic?->declaring_pseudo_method_ids ?? [])[$method_name]->fq_class_name ?? null;
    }

    private function checkForObviousMethodMismatches(int $implementer_visibility): void
    {
        if ($implementer_visibility > $this->guide_method_storage->visibility
            && (($this->guide_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) === 0
                || self::isTraitMethodVisibilityChecked(
                    $this->codebase,
                    $this->codebase->classlike_storage_provider->get($this->implementer_called_class_name),
                    $this->guide_classlike_storage,
                    strtolower($this->guide_method_storage->cased_name ?? ''),
                    strtolower($this->implementer_method_storage->cased_name ?? ''),
                ))
        ) {
            IssueBuffer::maybeAdd(
                new OverriddenMethodAccess(
                    'Method ' . $this->cased_implementer_method_id . ' has different access level than '
                        . $this->cased_guide_method_id,
                    $this->code_location,
                ),
                $this->suppressed_issues,
            );
        }

        if (($this->guide_method_storage->flags & FunctionLikeStorage::FINAL) !== 0
            && $this->prevent_method_signature_mismatch
            && $this->prevent_abstract_override
        ) {
            IssueBuffer::maybeAdd(
                new MethodSignatureMismatch(
                    'Method ' . $this->cased_guide_method_id . ' is declared final and cannot be overridden',
                    $this->code_location,
                ),
                ($this->guide_method_storage->flags & FunctionLikeStorage::FINAL_FROM_DOCBLOCK) !== 0 ?
                    $this->suppressed_issues :
                    [],
            );
        }

        if ($this->prevent_method_signature_mismatch
            && (($this->guide_method_storage->flags & FunctionLikeStorage::IS_STATIC) !== 0) !== (($this->implementer_method_storage->flags & FunctionLikeStorage::IS_STATIC) !== 0)
        ) {
            IssueBuffer::maybeAdd(
                $this->createSignatureOrTraitMismatch(
                    'Method ' . $this->cased_implementer_method_id . ' must'
                        . (($this->guide_method_storage->flags & FunctionLikeStorage::IS_STATIC) !== 0 ? '' : ' not') . ' be static, as '
                        . $this->cased_guide_method_id . ' is' . (($this->guide_method_storage->flags & FunctionLikeStorage::IS_STATIC) !== 0 ? '' : ' not'),
                    $this->code_location,
                ),
                $this->suppressed_issues,
            );
        }

        if ($this->prevent_abstract_override
            && ($this->guide_method_storage->flags & FunctionLikeStorage::ABSTRACT) === 0
            && ($this->implementer_method_storage->flags & FunctionLikeStorage::ABSTRACT) !== 0
            && ($this->guide_classlike_storage->flags & ClassLikeStorage::IS_INTERFACE) === 0
        ) {
            IssueBuffer::maybeAdd(
                new MethodSignatureMismatch(
                    'Method ' . $this->cased_implementer_method_id . ' cannot be abstract when inherited method '
                        . $this->cased_guide_method_id . ' is non-abstract',
                    $this->code_location,
                ),
                $this->suppressed_issues,
            );
        }

        // a `@method` can't say it returns by reference
        if ($this->prevent_method_signature_mismatch
            && ($this->guide_method_storage->flags & FunctionLikeStorage::RETURNS_BY_REF) !== 0
            && ($this->implementer_method_storage->flags & FunctionLikeStorage::RETURNS_BY_REF) === 0
        ) {
            IssueBuffer::maybeAdd(
                new MethodSignatureMismatch(
                    'Method ' . $this->cased_implementer_method_id . ' must return by-reference',
                    $this->code_location,
                ),
                $this->suppressed_issues,
            );
        }

        // the callers of the overridden method take what it returns to be fresh
        if (($this->guide_method_storage->flags & FunctionLikeStorage::RETURNS_FRESH) !== 0 && ($this->implementer_method_storage->flags & FunctionLikeStorage::RETURNS_FRESH) === 0) {
            IssueBuffer::maybeAdd(
                new MethodSignatureMismatch(
                    'Method ' . $this->cased_implementer_method_id . ' must declare @psalm-return-fresh, as '
                        . $this->cased_guide_method_id . ' does',
                    $this->code_location,
                ),
                $this->suppressed_issues,
            );
        }
    }

    /**
     * Whether PHP compares the visibility of a method of a trait with that of the method a class has in its place.
     * It does if the parent of the class has the method of the trait. Before PHP 8.5, it also does if the class takes
     * its method from a trait it lists after that one.
     *
     * @param lowercase-string $trait_method_name
     * @param lowercase-string $implementer_method_name
     * @psalm-capabilities read-props
     */
    private static function isTraitMethodVisibilityChecked(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $trait_storage,
        string $trait_method_name,
        string $implementer_method_name,
    ): bool {
        $storage_provider = $codebase->classlike_storage_provider;
        $parent_class = $class_storage->parent_class;

        if ($parent_class !== null
            && $storage_provider->has($parent_class)
            && ($storage_provider->get($parent_class)->declaring_method_ids[$implementer_method_name] ?? null)
                ?->fq_class_name === $trait_storage->name
        ) {
            return true;
        }

        if ($codebase->analysis_php_version_id >= 8_05_00) {
            return false;
        }

        $declaring_method_id = $class_storage->declaring_method_ids[$trait_method_name] ?? null;

        if ($declaring_method_id === null) {
            return false;
        }

        $excluded_traits = $class_storage->details?->trait_excluded_methods[$trait_method_name] ?? [];
        $is_trait_listed = false;

        foreach ($class_storage->used_traits as $used_trait_lc => $_) {
            if (isset($excluded_traits[$used_trait_lc]) || !$storage_provider->has($used_trait_lc)) {
                continue;
            }

            $used_trait_storage = $storage_provider->get($used_trait_lc);
            $used_trait_method_ids = $used_trait_storage->declaring_method_ids;

            if (($used_trait_method_ids[$trait_method_name] ?? null)?->fq_class_name === $trait_storage->name) {
                $is_trait_listed = true;
            } elseif (($used_trait_method_ids[$declaring_method_id->method_name] ?? null)?->fq_class_name
                === $declaring_method_id->fq_class_name
            ) {
                return $is_trait_listed || self::isTraitMethodVisibilityChecked(
                    $codebase,
                    $used_trait_storage,
                    $trait_storage,
                    $trait_method_name,
                    $implementer_method_name,
                );
            }
        }

        return false;
    }

    /**
     * An override may need fewer capabilities than the overridden method, never more
     */
    private function checkCapabilities(): void
    {
        if (!$this->prevent_method_signature_mismatch || ($this->guide_method_storage->flags & FunctionLikeStorage::MUTATION_FREE_ASSUMED) !== 0) {
            return;
        }

        // an override may need fewer capabilities than the overridden method, never more. For a
        // method with `@psalm-purity-from-template`, the capabilities it needs unconditionally
        // must fit those the overridden method needs unconditionally (a caller passing pure
        // closures gets a call as pure as the overridden method promises), and the worst case
        // over the templates must fit the overridden method's worst case.
        $guide_capabilities = $this->guide_method_storage->capabilities;
        $implementer_capabilities = $this->implementer_method_storage->capabilities;

        // an override without a purity annotation is not taken to need write-refs unless it takes a parameter by
        // reference: its callers hand it no reference otherwise
        $unannotated_mask = ($this->implementer_method_storage->flags & FunctionLikeStorage::HAS_MUTATIONS_ANNOTATION) === 0
            && $implementer_capabilities === Capabilities::ALL
            && !array_any(
                $this->implementer_method_storage->params,
                static fn(FunctionLikeParameter $param): bool => ($param->flags & FunctionLikeParameter::BY_REF) !== 0,
            )
            ? ~Capabilities::WRITE_REFS
            : ~Capabilities::NONE;

        $implementer_capabilities &= $unannotated_mask;

        $guide_capabilities |= $this->getBoundCapabilities();

        $for_some_arguments = '';

        if (($this->guide_method_storage->details?->conditional_capabilities ?? []) !== []
            && Capabilities::allowsAnyOf($guide_capabilities, $implementer_capabilities)
        ) {
            $conditional_guide_capabilities = $this->getConditionalGuideCapabilities(
                $guide_capabilities & ~$this->guide_method_storage->capabilities,
            );

            if (!Capabilities::allowsAnyOf($conditional_guide_capabilities, $implementer_capabilities)) {
                $guide_capabilities = $conditional_guide_capabilities;
                $for_some_arguments = ' for some arguments';
            }
        }

        if (Capabilities::allowsAnyOf($guide_capabilities, $implementer_capabilities)) {
            $guide_capabilities = $this->guide_method_storage->getWorstCaseCapabilities(
                $this->guide_classlike_storage->template_types ?? [],
            );
            $implementer_capabilities = $this->implementer_method_storage->getWorstCaseCapabilities(
                $this->implementer_classlike_storage->template_types ?? [],
            ) & $unannotated_mask;
        }

        if (!Capabilities::allowsAnyOf($guide_capabilities, $implementer_capabilities)) {
            IssueBuffer::maybeAdd(
                new ImmutableDependency(
                    $this->cased_guide_method_id . ' is ' . Capabilities::toString($guide_capabilities)
                        . $for_some_arguments . ', but '
                        . $this->implementer_classlike_storage->name . '::'
                        . ($this->guide_method_storage->cased_name ?: '')
                        . ' additionally requires '
                        . Capabilities::toString($implementer_capabilities | ~$unannotated_mask, $guide_capabilities),
                    $this->code_location,
                    $this->guide_classlike_storage->name,
                ),
                $this->suppressed_issues,
            );
        }
    }

    /**
     * What an override of a method with conditional capabilities may need for any arguments: the least the overridden
     * method needs, plus the branches of its conditionals that the override has too, under the same condition
     *
     * @param CapabilitySet $bound_capabilities
     * @return CapabilitySet
     */
    private function getConditionalGuideCapabilities(int $bound_capabilities): int
    {
        $unconditional = $bound_capabilities | ($this->guide_method_storage->details?->unconditional_capabilities ?? Capabilities::ALL);
        $guide_conditionals = [];

        $bound_templates = $this->implementer_class_storage
            ->template_extended_params[$this->guide_classlike_storage->name] ?? [];

        foreach ($this->guide_method_storage->details?->conditional_capabilities ?? [] as $conditional) {
            $conditional = self::decideClassTemplateConditions(
                $this->codebase,
                $conditional,
                $this->guide_classlike_storage->name,
                $bound_templates,
            );
            $guide_conditionals[] = $conditional;
            $unconditional |= self::getLeastCapabilities($conditional);
        }

        if (!Capabilities::allowsAnyOf($unconditional, $this->implementer_method_storage->details?->unconditional_capabilities ?? Capabilities::ALL)) {
            return $unconditional;
        }

        foreach ($this->implementer_method_storage->details?->conditional_capabilities ?? [] as $implementer_conditional) {
            if (!array_any(
                $guide_conditionals,
                fn(Union $guide_conditional): bool => $this->conditionalFits(
                    $implementer_conditional,
                    $guide_conditional,
                    $bound_templates,
                    $unconditional,
                ),
            )) {
                return $unconditional;
            }
        }

        return ($this->implementer_method_storage->details?->conditional_capabilities ?? []) === []
            ? $unconditional
            : $unconditional | $this->guide_method_storage->capabilities;
    }

    /**
     * @param array<string, Union> $bound_templates
     * @param CapabilitySet $unconditional
     */
    private function conditionalFits(Union $implementer, Union $guide, array $bound_templates, int $unconditional): bool
    {
        $implementer_conditional = self::getConditional($implementer);
        $guide_conditional = self::getConditional($guide);

        if ($implementer_conditional !== null
            && $guide_conditional !== null
            && ($subject = self::getConditionalSubject($implementer_conditional, $this->implementer_method_storage, []))
                !== null
            && $subject
                === self::getConditionalSubject($guide_conditional, $this->guide_method_storage, $bound_templates)
        ) {
            $fits = fn(Union $implementer_branch, Union $guide_branch): bool => $this->conditionalFits(
                $implementer_branch,
                $guide_branch,
                $bound_templates,
                $unconditional,
            );
            $implementer_condition = $implementer_conditional->conditional_type;
            $guide_condition = $guide_conditional->conditional_type;
            $is_same = $implementer_condition->getId() === $guide_condition->getId();

            // the arguments in the if branch of the overridden method are all in that of the override
            $is_wider = $is_same
                || UnionTypeComparator::isContainedBy($this->codebase, $guide_condition, $implementer_condition);
            // those in the else branch are all in that of the override
            $is_narrower = $is_same
                || UnionTypeComparator::isContainedBy($this->codebase, $implementer_condition, $guide_condition);

            return $fits($implementer_conditional->if_type, $guide_conditional->if_type)
                && $fits($implementer_conditional->else_type, $guide_conditional->else_type)
                && ($is_wider || $fits($implementer_conditional->else_type, $guide_conditional->if_type))
                && ($is_narrower || $fits($implementer_conditional->if_type, $guide_conditional->else_type));
        }

        return Capabilities::allowsAnyOf(
            $unconditional | self::getLeastCapabilities($guide),
            Capabilities::fromType($implementer),
        );
    }

    /**
     * The branches that the class of the override selects by binding the class templates of the overridden method
     *
     * @param array<string, Union> $bound_templates
     */
    private static function decideClassTemplateConditions(
        Codebase $codebase,
        Union $type,
        string $guide_class_name,
        array $bound_templates,
    ): Union {
        $conditional = self::getConditional($type);

        if ($conditional === null) {
            return $type;
        }

        $branches = [
            self::decideClassTemplateConditions(
                $codebase,
                $conditional->if_type,
                $guide_class_name,
                $bound_templates,
            ),
            self::decideClassTemplateConditions(
                $codebase,
                $conditional->else_type,
                $guide_class_name,
                $bound_templates,
            ),
        ];

        $bound_template = $conditional->defining_class === $guide_class_name
            ? $bound_templates[$conditional->param_name] ?? null
            : null;

        if ($bound_template !== null && !$bound_template->hasTemplateOrStatic()) {
            $decided = TemplateInferredTypeReplacer::replace(
                new Union([$conditional->setTypes(
                    $conditional->as_type,
                    $conditional->conditional_type,
                    Type::getTrue(),
                    Type::getFalse(),
                )]),
                new TemplateResult([], [$conditional->param_name => [$guide_class_name => $bound_template]]),
                $codebase,
            );

            if ($decided->isTrue()) {
                return $branches[0];
            }

            if ($decided->isFalse()) {
                return $branches[1];
            }
        }

        return new Union([$conditional->setTypes(
            $conditional->as_type,
            $conditional->conditional_type,
            ...$branches,
        )]);
    }

    /** @psalm-pure */
    private static function getConditional(Union $type): ?TConditional
    {
        $conditional = $type->isSingleAtomic() ? $type->getSingleAtomic() : null;

        return $conditional instanceof TConditional && $conditional->subject_type === null ? $conditional : null;
    }

    /**
     * What a condition is about, the same for the methods whose conditions are about the same arguments: null when
     * unknown
     *
     * @param array<string, Union> $bound_templates
     */
    private static function getConditionalSubject(
        TConditional $conditional,
        MethodStorage $method_storage,
        array $bound_templates,
    ): ?string {
        if (!isset($method_storage->template_types[$conditional->param_name][$conditional->defining_class])) {
            $bound_template = ($bound_templates[$conditional->param_name] ?? null)?->getAtomicTypes() ?? [];
            $bound_template = count($bound_template) === 1 ? reset($bound_template) : null;

            return $bound_template instanceof TTemplateParam
                ? $bound_template->param_name . ':' . $bound_template->defining_class
                : $conditional->param_name . ':' . $conditional->defining_class;
        }

        $subject = [];

        foreach ($method_storage->params as $offset => $param) {
            if (array_any(
                $param->type?->getTemplateTypes() ?? [],
                static fn(TTemplateParam $template_type): bool
                    => $template_type->param_name === $conditional->param_name
                        && $template_type->defining_class === $conditional->defining_class,
            )) {
                $subject[] = $offset
                    . ($param->type?->isSingleAtomic() === true
                        && $param->type->getSingleAtomic() instanceof TTemplateParam
                        ? ''
                        : ' in ' . ($param->type?->getId() ?? ''))
                    . (($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 ? '...' : '')
                    // the argument of a call leaving it out
                    . ($param->default_type instanceof Union
                        ? '=' . $param->default_type->getId()
                        : ($param->default_type !== null ? '=' . serialize($param->default_type) : ''));
            }
        }

        return $subject === [] ? null : implode(',', $subject);
    }

    /**
     * What a purity type requires whatever its conditions select
     *
     * @return CapabilitySet
     * @psalm-pure
     */
    private static function getLeastCapabilities(Union $type): int
    {
        $capabilities = Capabilities::NONE;

        foreach ($type->getAtomicTypes() as $atomic_type) {
            $capabilities |= $atomic_type instanceof TConditional
                ? self::getLeastCapabilities($atomic_type->if_type)
                    & self::getLeastCapabilities($atomic_type->else_type)
                : Capabilities::fromType(new Union([$atomic_type]));
        }

        return $capabilities;
    }

    /**
     * What the class-level purity templates the overridden method depends on are bound to in the class of the
     * override: a template the class binds (`@extends Doer[io]`) is part of what the overridden method needs
     * unconditionally there. One it forwards to a purity template of its own (`@extends Doer[P]`) is still open: it
     * will be bound by each `new`, maybe to nothing, so only its lower bound can be relied upon, and an override may
     * use the rest only through `@psalm-purity-from-template P`, like Hack's abstract context constants.
     *
     * @return CapabilitySet
     * @psalm-capabilities read-props
     */
    private function getBoundCapabilities(): int
    {
        $capabilities = Capabilities::NONE;

        foreach ($this->guide_method_storage->details?->purity_from_templates ?? [] as $template_name) {
            if (!isset($this->guide_classlike_storage->template_types[$template_name])) {
                continue;
            }

            $bound_type = $this->implementer_class_storage
                ->template_extended_params[$this->guide_classlike_storage->name][$template_name] ?? null;

            if ($bound_type === null) {
                continue;
            }

            foreach ($bound_type->getAtomicTypes() as $bound_atomic) {
                // the extended params chain the templates: Iterator's may be that of an abstract parent, which the
                // class binds in turn
                while ($bound_atomic instanceof TTemplateParam
                    && $bound_atomic->defining_class !== $this->implementer_class_storage->name
                ) {
                    $next_type = $this->implementer_class_storage
                        ->template_extended_params[$bound_atomic->defining_class][$bound_atomic->param_name] ?? null;

                    if ($next_type === null || !$next_type->isSingleAtomic()) {
                        break;
                    }

                    $bound_atomic = $next_type->getSingleAtomic();
                }

                if ($bound_atomic instanceof TTemplateParam
                    && $this->codebase->classlike_storage_provider->has($bound_atomic->defining_class)
                ) {
                    $capabilities |= $this->codebase->classlike_storage_provider
                        ->get($bound_atomic->defining_class)
                        ->details?->template_lower_bounds[$bound_atomic->param_name] ?? Capabilities::NONE;
                } else {
                    $capabilities |= Capabilities::fromType(new Union([$bound_atomic]));
                }
            }
        }

        return $capabilities;
    }

    private function compareMethodParams(
        FunctionLikeParameter $guide_param,
        FunctionLikeParameter $implementer_param,
        int $i,
        int $guide_offset,
    ): void {
        // ignore errors from stubbed/out of project files
        $config = $this->codebase->config;
        if (($this->implementer_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0
            && (!$implementer_param->location
                || !$config->isInProjectDirs(
                    $implementer_param->location->file_path,
                )
            )) {
            return;
        }

        if ($this->prevent_method_signature_mismatch) {
            $guide_has_signature_params = self::hasSignatureParamTypes(
                $this->guide_classlike_storage,
                $this->cased_guide_method_id,
            );

            if (!$guide_has_signature_params
                && $guide_param->type) {
                $implementer_param_type = $implementer_param->signature_type;

                $guide_param_signature_type = $guide_param->type;

                $or_null_guide_param_signature_type = $guide_param->signature_type
                    ? $guide_param->signature_type->getBuilder()
                    : null;

                if ($or_null_guide_param_signature_type) {
                    $or_null_guide_param_signature_type->addType(new TNull);
                }

                if ($this->cased_guide_method_id === 'Serializable::unserialize') {
                    $guide_param_signature_type = null;
                    $or_null_guide_param_signature_type = null;
                }

                if (!$guide_param->type->hasMixed()
                    && !$guide_param->type->from_docblock
                    && ($implementer_param_type || $guide_param_signature_type)
                ) {
                    if ($implementer_param_type
                        && (!$guide_param_signature_type
                            || strtolower($implementer_param_type->getId())
                                !== strtolower($guide_param_signature_type->getId()))
                        && (!$or_null_guide_param_signature_type
                            || strtolower($implementer_param_type->getId())
                                !== strtolower($or_null_guide_param_signature_type->getId()))
                        // a param may take more than the overridden method's one, from PHP 7.4 on
                        && (!$guide_param_signature_type
                            || $this->codebase->analysis_php_version_id < 7_04_00
                            || !UnionTypeComparator::isContainedBy(
                                $this->codebase,
                                $guide_param_signature_type,
                                $implementer_param_type,
                                false,
                                false,
                                null,
                                false,
                                false,
                            ))
                    ) {
                        $message = 'Argument ' . ($i + 1) . ' of '
                            . $this->cased_implementer_method_id . ' has wrong type \''
                            . $implementer_param_type->getId() . '\', expecting \''
                            . $guide_param_signature_type?->getId() . '\' as defined by '
                            . $this->cased_guide_method_id;

                        IssueBuffer::maybeAdd(
                            $this->createSignatureMismatch(
                                $message,
                                $this->getParamLocation($implementer_param),
                            ),
                            $this->suppressed_issues,
                        );

                        return;
                    }
                }
            }

            // a variadic parameter takes the arguments that follow it by position, whatever their names
            if ($guide_param->name !== $implementer_param->name
                && ($implementer_param->flags & FunctionLikeParameter::IS_VARIADIC) === 0
                && ($this->implementer_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
                && $implementer_param->location
                && self::isParamNameBinding(
                    $config,
                    $this->guide_classlike_storage,
                    $this->guide_method_storage,
                    $guide_param,
                )
                && $config->isInProjectDirs(
                    $implementer_param->location->file_path,
                )
                && !$this->isNamedAsInAnotherOverriddenMethod($i, $implementer_param->name)
            ) {
                // even if it's just a single arg, it needs to be renamed in case it's called with a single named arg
                if ($this->codebase->alter_code) {
                    if ($this->stmt
                        && $this->codebase->shouldFixIssueType(
                            'ParamNameMismatch',
                            $implementer_param->location->file_path,
                            $this->suppressed_issues,
                        )
                    ) {
                        $param_replacer = new ParamReplacementVisitor(
                            $implementer_param->name,
                            $guide_param->name,
                        );

                        $traverser = new NodeTraverser();
                        $traverser->addVisitor($param_replacer);
                        $traverser->traverse([$this->stmt]);

                        if ($replacements = $param_replacer->getReplacements()) {
                            FileManipulationBuffer::add(
                                $implementer_param->location->file_path,
                                $replacements,
                            );
                        }
                    }
                } else {
                    IssueBuffer::maybeAdd(
                        new ParamNameMismatch(
                            'Argument ' . ($i + 1) . ' of ' . $this->cased_implementer_method_id . ' has wrong name $'
                                . $implementer_param->name . ', expecting $'
                                . $guide_param->name . ' as defined by '
                                . $this->cased_guide_method_id,
                            $implementer_param->location,
                        ),
                        $this->suppressed_issues,
                    );
                }
            }

            if ($guide_has_signature_params
                && $implementer_param->signature_type
                && $guide_param->signature_type
            ) {
                $this->compareMethodSignatureParams(
                    $i,
                    $guide_param,
                    $implementer_param,
                    $implementer_param->signature_type,
                );
            }
        }

        if ($this->prevent_method_signature_mismatch
            && ($this->implementer_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
            && ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0
            && $implementer_param->signature_type
            && ($native_guide_param_type = self::getNativeParamType(
                $this->codebase,
                $this->guide_classlike_storage->name,
                (string) $this->guide_method_storage->cased_name,
                $guide_offset,
            )) !== null
            && !UnionTypeComparator::isContainedBy(
                $this->codebase,
                $native_guide_param_type,
                $implementer_param->signature_type,
            )
        ) {
            IssueBuffer::maybeAdd(
                new MethodSignatureMismatch(
                    'Argument ' . ($i + 1) . ' of '
                        . $this->cased_implementer_method_id . ' has wrong type \''
                        . $implementer_param->signature_type->getId() . '\', expecting \''
                        . $native_guide_param_type->getId() . '\' as defined by '
                        . $this->cased_guide_method_id,
                    $this->getParamLocation($implementer_param),
                ),
                $this->suppressed_issues,
            );

            return;
        }

        if ($implementer_param->type
            && $guide_param->type
            && $implementer_param->type->getId() !== $guide_param->type->getId()
        ) {
            $this->compareMethodDocblockParams($i, $guide_param->type, $implementer_param->type);
        }

        // a param that PHP code declares without a type takes anything (a stub may only leave the type out), so a
        // type on the overriding param is a fatal error
        if ($this->prevent_method_signature_mismatch
            && $implementer_param->signature_type
            && !$guide_param->signature_type
            && ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
            && ($this->guide_classlike_storage->flags & ClassLikeStorage::STUBBED) === 0
        ) {
            $this->compareMethodSignatureParams(
                $i,
                $guide_param,
                $implementer_param,
                $implementer_param->signature_type,
            );
        }

        if ((($implementer_param->flags & FunctionLikeParameter::BY_REF) !== 0) !== (($guide_param->flags & FunctionLikeParameter::BY_REF) !== 0)) {
            IssueBuffer::maybeAdd(
                new MethodSignatureMismatch(
                    'Argument ' . ($i + 1) . ' of ' . $this->cased_implementer_method_id . ' is' .
                        (($implementer_param->flags & FunctionLikeParameter::BY_REF) !== 0 ? '' : ' not') . ' passed by reference, but argument ' .
                        ($i + 1) . ' of ' . $this->cased_guide_method_id . ' is' . (($guide_param->flags & FunctionLikeParameter::BY_REF) !== 0 ? '' : ' not'),
                    $this->getParamLocation($implementer_param),
                ),
                $this->suppressed_issues,
            );
        }
    }

    /**
     * The native type of a parameter of a builtin method, which an overriding method may only widen: PHP reports a
     * fatal error for a narrower one. It is the type of the PHP that runs Psalm, so it is only read when the analysed
     * PHP is 8.0 or newer, where the builtin methods are typed alike.
     */
    private static function getNativeParamType(
        Codebase $codebase,
        string $class_name,
        string $method_name,
        int $param_offset,
    ): ?Union {
        // an internal class is always loaded: don't autoload (and so run) project code
        if ($codebase->analysis_php_version_id < 8_00_00
            || (!class_exists($class_name, false) && !interface_exists($class_name, false))
        ) {
            return null;
        }

        try {
            $class = new ReflectionClass($class_name);

            if (!$class->isInternal()) {
                return null;
            }

            $params = $class->getMethod($method_name)->getParameters();
        } catch (ReflectionException) {
            return null;
        }

        if (!isset($params[$param_offset])) {
            return null;
        }

        $native_type = $params[$param_offset]->getType();

        // an untyped parameter takes anything
        if ($native_type === null) {
            return Type::getMixed();
        }

        if (preg_match('/\b(self|static|parent)\b/i', (string) $native_type)) {
            return null;
        }

        try {
            return Reflection::getPsalmTypeFromReflectionType($native_type);
        } catch (TypeParseTreeException) {
            return null;
        }
    }

    /**
     * Whether the param types of a method are the ones it declares, and not callmap or reflection types: a stub
     * declares real signatures, except for the methods the callmap describes
     *
     * @psalm-external-mutation-free
     */
    private static function hasSignatureParamTypes(ClassLikeStorage $classlike_storage, string $cased_method_id): bool
    {
        return ($classlike_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0
            || (($classlike_storage->flags & ClassLikeStorage::STUBBED) !== 0 && !InternalCallMapHandler::inCallMap($cased_method_id));
    }

    /**
     * The parameters of a method as another one is compared with: those of a method without a docblock have the types
     * it declares, whatever it inherits
     *
     * @return list<FunctionLikeParameter>
     * @psalm-mutation-free
     */
    private static function getComparedParams(MethodStorage $method_storage): array
    {
        return $method_storage->method_details?->own_signature === null
            || ($method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_PARAM_TYPES) !== 0
            || ($method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE) !== 0
            ? $method_storage->params
            : $method_storage->method_details?->own_signature->params;
    }

    /**
     * A method with no docblock of its own is documented by the one it inherits it from (see Populator), and a
     * method overriding it is compared with the param type of that docblock
     */
    private function getDocumentedGuideParam(FunctionLikeParameter $guide_param, int $i): FunctionLikeParameter
    {
        if (($this->guide_method_storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_PARAM_TYPES) !== 0) {
            return $guide_param;
        }

        $documenting_method_id = $this->guide_classlike_storage->documenting_method_ids[
            strtolower($this->guide_method_storage->cased_name ?? '')
        ] ?? null;

        if ($documenting_method_id === null
            || strtolower($documenting_method_id->fq_class_name) === strtolower($this->guide_classlike_storage->name)
        ) {
            return $guide_param;
        }

        $documenting_param = $this->codebase->methods->getStorage($documenting_method_id)->params[$i] ?? null;

        // its templates are the ones of the class it is declared in; a type that is only the native one of the
        // inherited method documents nothing, and a docblock type broader than the native type of the method
        // itself does not widen what overriding methods may declare
        if ($documenting_param === null
            || $documenting_param->type === null
            || ($documenting_param->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) === 0
            || $documenting_param->type->hasTemplate()
            || ($guide_param->type !== null
                && !self::isContainedWithoutStringCast($this->codebase, $documenting_param->type, $guide_param->type))
        ) {
            return $guide_param;
        }

        return $guide_param->setType($documenting_param->type);
    }

    private function compareMethodSignatureParams(
        int $i,
        FunctionLikeParameter $guide_param,
        FunctionLikeParameter $implementer_param,
        Union $implementer_param_signature_type,
    ): void {
        [$guide_param_signature_type, $implementer_param_signature_type] = self::expandSignatureParamTypes(
            $this->codebase,
            $this->guide_classlike_storage,
            $this->implementer_classlike_storage,
            $this->implementer_class_storage,
            $this->guide_method_storage,
            $this->implementer_method_storage,
            $guide_param->signature_type,
            $implementer_param_signature_type,
        );

        if (!self::isSignatureParamTypeAccepted(
            $this->codebase,
            $guide_param_signature_type,
            $implementer_param_signature_type,
            unknown_classes_may_fit: true,
        )) {
            $message = 'Argument ' . ($i + 1) . ' of '
                . $this->cased_implementer_method_id
                . ' has wrong type \''
                . self::getNativeTypeId($this->codebase, $implementer_param_signature_type) . '\', expecting \''
                . ($guide_param_signature_type
                    ? self::getNativeTypeId($this->codebase, $guide_param_signature_type)
                    : 'mixed')
                . '\' as defined by '
                . $this->cased_guide_method_id;

            IssueBuffer::maybeAdd(
                $this->createSignatureOrTraitMismatch(
                    $message,
                    $this->getParamLocation($implementer_param),
                ),
                $this->suppressed_issues,
            );
        }
    }

    /**
     * The native types of a param, null for none, with their `self` and `parent` resolved
     *
     * @return array{?Union, Union}
     */
    private static function expandSignatureParamTypes(
        Codebase $codebase,
        ClassLikeStorage $guide_classlike_storage,
        ClassLikeStorage $implementer_classlike_storage,
        ClassLikeStorage $implementer_class_storage,
        MethodStorage $guide_method_storage,
        MethodStorage $implementer_method_storage,
        ?Union $guide_param_signature_type,
        Union $implementer_param_signature_type,
    ): array {
        $guide_self_storage = self::getGuideSelfStorage(
            $codebase,
            $guide_classlike_storage,
            $guide_method_storage,
            $implementer_class_storage,
            $implementer_method_storage,
        );

        $guide_param_signature_type = $guide_param_signature_type
            ? TypeExpander::expandUnion(
                $codebase,
                $guide_param_signature_type,
                $guide_self_storage->name,
                $guide_self_storage->name,
                $guide_self_storage->parent_class,
            )
            : null;

        $implementer_self_storage = self::getSelfStorage(
            $codebase,
            $implementer_classlike_storage,
            $implementer_class_storage,
        );
        $implementer_param_signature_type = TypeExpander::expandUnion(
            $codebase,
            $implementer_param_signature_type,
            $implementer_self_storage->name,
            $implementer_self_storage->name,
            $implementer_self_storage->parent_class,
        );

        return [$guide_param_signature_type, $implementer_param_signature_type];
    }

    private static function isSignatureParamTypeAccepted(
        Codebase $codebase,
        ?Union $guide_param_signature_type,
        Union $implementer_param_signature_type,
        bool $unknown_classes_may_fit = false,
    ): bool {
        // a param without a type takes anything
        return $guide_param_signature_type === null
            ? $implementer_param_signature_type->isMixed()
            : self::isNativeTypeContainedBy(
                $codebase,
                $guide_param_signature_type,
                $implementer_param_signature_type,
                $unknown_classes_may_fit,
            );
    }

    /**
     * Whether PHP accepts $type as the native type of the param at $offset of $method_id, which is either
     * $guide_method_id or the $implementer_method_id that overrides it in $class_storage
     */
    public static function canDeclareParamType(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        MethodIdentifier $guide_method_id,
        MethodIdentifier $implementer_method_id,
        MethodIdentifier $method_id,
        int $offset,
        Union $type,
    ): bool {
        $guide_classlike_storage = $codebase->classlike_storage_provider->get($guide_method_id->fq_class_name);
        $guide_method_storage = $codebase->methods->getStorage($guide_method_id);
        $implementer_method_storage = $codebase->methods->getStorage($implementer_method_id);
        $is_guide = strtolower((string) $guide_method_id) === strtolower((string) $method_id);
        $guide_params = $guide_method_storage->params;
        $implementer_params = $implementer_method_storage->params;

        for ($i = $offset, $count = max(count($guide_params), count($implementer_params)); $i < $count; $i++) {
            $guide_offset = self::getParamOffset($guide_params, $i);
            $implementer_offset = self::getParamOffset($implementer_params, $i);

            if ($guide_offset === null
                || $implementer_offset === null
                || ($is_guide ? $guide_offset : $implementer_offset) !== $offset
            ) {
                break;
            }

            $implementer_type = $is_guide ? $implementer_params[$implementer_offset]->signature_type : $type;

            if ($implementer_type === null) {
                // an override may leave the type out from PHP 7.2 on
                if ($codebase->analysis_php_version_id < 7_02_00) {
                    return false;
                }

                continue;
            }

            [$guide_type, $implementer_type] = self::expandSignatureParamTypes(
                $codebase,
                $guide_classlike_storage,
                $codebase->classlike_storage_provider->get($implementer_method_id->fq_class_name),
                $class_storage,
                $guide_method_storage,
                $implementer_method_storage,
                $is_guide ? $type : self::getSignatureParamType(
                    $codebase,
                    $guide_classlike_storage,
                    $guide_method_storage,
                    $guide_offset,
                ),
                $implementer_type,
            );

            if (!self::isSignatureParamTypeAccepted($codebase, $guide_type, $implementer_type)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The offset of the param that takes the argument at $offset, which may be a variadic one before it
     *
     * @param list<FunctionLikeParameter> $params
     * @psalm-mutation-free
     */
    private static function getParamOffset(array $params, int $offset): ?int
    {
        if (isset($params[$offset])) {
            return $offset;
        }

        $last_offset = array_key_last($params);

        return $last_offset !== null && ($params[$last_offset]->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 ? $last_offset : null;
    }

    private static function getSignatureParamType(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        MethodStorage $method_storage,
        int $offset,
    ): ?Union {
        if (($class_storage->flags & ClassLikeStorage::USER_DEFINED) !== 0) {
            return $method_storage->params[$offset]->signature_type;
        }

        $native_type = self::getNativeParamType(
            $codebase,
            $class_storage->name,
            (string) $method_storage->cased_name,
            $offset,
        );

        if ($native_type !== null) {
            return $native_type;
        }

        return self::hasSignatureParamTypes($class_storage, $class_storage->name . '::' . $method_storage->cased_name)
            ? $method_storage->params[$offset]->signature_type
            : null;
    }

    private function compareMethodDocblockParams(int $i, Union $guide_param_type, Union $implementer_param_type): void
    {
        $implementer_self_storage = self::getSelfStorage(
            $this->codebase,
            $this->implementer_classlike_storage,
            $this->implementer_class_storage,
        );
        $implementer_method_storage_param_type = TypeExpander::expandUnion(
            $this->codebase,
            $implementer_param_type,
            $implementer_self_storage->name,
            $this->implementer_called_class_name,
            $implementer_self_storage->parent_class,
        );

        $guide_self_storage = self::getGuideSelfStorage(
            $this->codebase,
            $this->guide_classlike_storage,
            $this->guide_method_storage,
            $this->implementer_class_storage,
            $this->implementer_method_storage,
        );

        $guide_method_storage_param_type = TypeExpander::expandUnion(
            $this->codebase,
            $guide_param_type,
            $guide_self_storage->name,
            $guide_self_storage->name,
            $guide_self_storage->parent_class,
        );

        $guide_class_name = $this->guide_classlike_storage->name;

        if (($this->implementer_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0) {
            self::transformTemplates(
                $this->codebase,
                $this->implementer_class_storage,
                $this->implementer_classlike_storage->name,
                $implementer_method_storage_param_type,
                $this->implementer_called_class_name,
                $this->implementer_called_class_name,
            );

            // the templates of the guide are what the class using the trait binds them to (`@implements Setter<int>`)
            self::transformTemplates(
                $this->codebase,
                $this->implementer_class_storage,
                $guide_class_name,
                $guide_method_storage_param_type,
                $this->implementer_called_class_name,
                $this->implementer_called_class_name,
            );
        }

        $implementer_method_storage_param_type = self::replaceFunctionTemplatesWithBounds(
            $implementer_method_storage_param_type,
        );
        $guide_method_storage_param_type = self::replaceFunctionTemplatesWithBounds(
            $guide_method_storage_param_type,
        );

        self::transformTemplates(
            $this->codebase,
            $this->implementer_classlike_storage,
            $guide_class_name,
            $guide_method_storage_param_type,
            $this->implementer_classlike_storage->name,
            $this->implementer_called_class_name,
        );

        $this->mapTemplatesOfTheCalledClass(
            $guide_method_storage_param_type,
            $implementer_method_storage_param_type,
        );

        $comparison_result = new TypeComparisonResult();

        if ((UnionTypeComparator::isContainedBy(
            $this->codebase,
            $guide_method_storage_param_type,
            $implementer_method_storage_param_type,
            ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0,
            ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0,
            $comparison_result,
        ) && !$comparison_result->to_string_cast) || self::mayFitThroughUnknownClasses(
            $this->codebase,
            $guide_method_storage_param_type,
            $implementer_method_storage_param_type,
        )) {
            return;
        }

        $is_coerced = $comparison_result->type_coerced && !$comparison_result->to_string_cast;

        if ($is_coerced
            && ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0
            && !self::isBoolOrIntRangeNarrowed(
                $this->codebase,
                $guide_method_storage_param_type,
                $implementer_method_storage_param_type,
            )
        ) {
            return;
        }

        $argument = 'Argument ' . ($i + 1) . ' of ' . $this->cased_implementer_method_id;
        $implementer_type_id = $implementer_method_storage_param_type->getId();
        $guide_type_id = $guide_method_storage_param_type->getId();
        $location = $this->implementer_method_storage->params[$i]->location ?: $this->code_location;

        if ($is_coerced || UnionTypeComparator::isContainedBy(
            $this->codebase,
            $implementer_method_storage_param_type,
            $guide_method_storage_param_type,
            ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0,
            ($this->guide_classlike_storage->flags & ClassLikeStorage::USER_DEFINED) === 0,
        )) {
            $issue = new MoreSpecificImplementedParamType(
                $argument . ' has the more specific type \'' . $implementer_type_id . '\', expecting \''
                    . $guide_type_id . '\' as defined by ' . $this->cased_guide_method_id,
                $location,
            );
        } elseif ($guide_class_name === $this->implementer_called_class_name) {
            $issue = new MismatchingDocblockParamType(
                $argument . ' has wrong type \'' . $implementer_type_id . '\' in @method annotation, expecting \''
                    . $guide_type_id . '\'',
                $location,
            );
        } else {
            $issue = new ImplementedParamTypeMismatch(
                $argument . ' has wrong type \'' . $implementer_type_id . '\', expecting \''
                    . $guide_type_id . '\' as defined by ' . $this->cased_guide_method_id,
                $location,
            );
        }

        IssueBuffer::maybeAdd($issue, $this->suppressed_issues);
    }

    /**
     * Whether the method takes only some values of a `bool` or an int range that the builtin method it overrides takes
     */
    private static function isBoolOrIntRangeNarrowed(
        Codebase $codebase,
        Union $guide_type,
        Union $implementer_type,
    ): bool {
        return array_any(
            $guide_type->getAtomicTypes(),
            static fn(Atomic $part): bool => ($part::class === TBool::class || $part instanceof TIntRange)
                && !UnionTypeComparator::isContainedBy($codebase, new Union([$part]), $implementer_type),
        );
    }

    /**
     * The class that `self` and `parent` are about in a method of $declaring: for a trait, the class using it, which
     * is $class or a parent of it
     *
     * @psalm-capabilities read-props
     */
    public static function getSelfStorage(
        Codebase $codebase,
        ClassLikeStorage $declaring,
        ClassLikeStorage $class,
    ): ClassLikeStorage {
        if (($declaring->flags & ClassLikeStorage::IS_TRAIT) === 0) {
            return $declaring;
        }

        $class_using_trait = self::getClassUsingTrait($codebase, $class, $declaring);

        return $class_using_trait === null
            ? $class
            : $codebase->classlike_storage_provider->get($class_using_trait);
    }

    /**
     * The class that `self` and `parent` are about in a method that one of $class overrides: when a trait gives it a
     * body, $class overrides the one its parent takes from the trait, even if $class uses that trait too
     *
     * @psalm-capabilities read-props
     */
    private static function getGuideSelfStorage(
        Codebase $codebase,
        ClassLikeStorage $guide_classlike_storage,
        MethodStorage $guide_method_storage,
        ClassLikeStorage $class,
        MethodStorage $implementer_method_storage,
    ): ClassLikeStorage {
        $parent_storage = $class->parent_class !== null
            && ($guide_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
            && ($guide_method_storage->flags & FunctionLikeStorage::ABSTRACT) === 0
            // a `@method` may also describe the method its own class takes from the trait
            && !in_array($implementer_method_storage, $class->magic?->pseudo_methods ?? [], true)
            && !in_array($implementer_method_storage, $class->magic?->pseudo_static_methods ?? [], true)
            ? $codebase->classlikes->getStorageFor($class->parent_class)
            : null;

        return self::getSelfStorage($codebase, $guide_classlike_storage, $parent_storage ?? $class);
    }

    /**
     * The class, $implementer or a parent of it, that takes the methods of $guide from it, if $guide is a trait:
     * the `self` of such a method is that class, not the trait.
     *
     * @psalm-capabilities read-props
     */
    private static function getClassUsingTrait(
        Codebase $codebase,
        ClassLikeStorage $implementer,
        ClassLikeStorage $guide,
    ): ?string {
        if (($guide->flags & ClassLikeStorage::IS_TRAIT) === 0) {
            return null;
        }

        if (self::usesTrait($codebase, $implementer, $guide->name)) {
            return $implementer->name;
        }

        foreach ($implementer->parent_classes as $parent_class) {
            $parent_storage = $codebase->classlikes->getStorageFor($parent_class);

            if ($parent_storage !== null && self::usesTrait($codebase, $parent_storage, $guide->name)) {
                return $parent_storage->name;
            }
        }

        return null;
    }

    /**
     * Whether the class uses the trait, be it through another trait
     *
     * @psalm-capabilities read-props
     */
    private static function usesTrait(Codebase $codebase, ClassLikeStorage $storage, string $trait_name): bool
    {
        $used_traits = $storage->used_traits;
        $seen_traits = [];

        while ($used_traits) {
            $seen_traits += $used_traits;
            $nested_traits = [];

            foreach ($used_traits as $used_trait) {
                $used_trait_storage = $codebase->classlikes->getStorageFor($used_trait);

                if ($used_trait_storage?->name === $trait_name) {
                    return true;
                }

                $nested_traits += $used_trait_storage->used_traits ?? [];
            }

            $used_traits = array_diff_key($nested_traits, $seen_traits);
        }

        return false;
    }

    private function compareMethodSignatureReturnTypes(Union $guide_signature_return_type): void
    {
        if (!self::isSignatureReturnTypeContainedBy(
            $this->codebase,
            $this->guide_classlike_storage,
            $this->guide_method_storage,
            $this->implementer_classlike_storage,
            $this->implementer_class_storage,
            $this->implementer_method_storage,
            $guide_signature_return_type,
            $this->implementer_method_storage->signature_return_type,
            $this->implementer_called_class_name,
            unknown_classes_may_fit: true,
        )) {
            // the types as declared, where `static` and `self` are not resolved yet
            $guide_declared_return_type = self::getNativeTypeId($this->codebase, $guide_signature_return_type);
            $message = $this->implementer_method_storage->signature_return_type === null
                ? 'Method ' . $this->cased_implementer_method_id . ' has no return type, but inherited method '
                    . $this->cased_guide_method_id . ' declares \'' . $guide_declared_return_type . '\''
                : 'Method ' . $this->cased_implementer_method_id . ' with return type \''
                    . self::getNativeTypeId($this->codebase, $this->implementer_method_storage->signature_return_type)
                    . '\' is different to return type \'' . $guide_declared_return_type
                    . '\' of inherited method ' . $this->cased_guide_method_id;

            IssueBuffer::maybeAdd(
                $this->createSignatureOrTraitMismatch($message, $this->code_location),
                $this->suppressed_issues,
            );
        }
    }

    /**
     * Whether PHP accepts the method, as a method of $class_storage overriding $guide_method_id, with the native
     * return type $return_type (null for none). A tentative return type counts, unless the method has
     * #[ReturnTypeWillChange].
     */
    public static function canDeclareReturnType(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        ClassLikeStorage $declaring_class_storage,
        MethodStorage $method_storage,
        ?Union $return_type,
        MethodIdentifier $guide_method_id,
    ): bool {
        $guide_classlike_storage = $codebase->classlike_storage_provider->get($guide_method_id->fq_class_name);
        $guide_method_storage = $codebase->methods->getStorage($guide_method_id);

        if (self::isIntroducedLater($codebase, $guide_classlike_storage, $guide_method_id->method_name)) {
            return true;
        }

        [$guide_return_type, $is_tentative] = self::getSignatureReturnType(
            $guide_classlike_storage,
            $guide_method_storage,
        );

        return $guide_return_type === null
            || ($is_tentative && self::getReturnTypeWillChange($method_storage) !== null)
            || self::isSignatureReturnTypeContainedBy(
                $codebase,
                $guide_classlike_storage,
                $guide_method_storage,
                $declaring_class_storage,
                $class_storage,
                $method_storage,
                $guide_return_type,
                $return_type,
                $class_storage->name,
            );
    }

    /**
     * Whether a native method is only in later PHP versions than the analysed one, for which it sets no contract
     *
     * @param lowercase-string $method_name_lc
     */
    private static function isIntroducedLater(
        Codebase $codebase,
        ClassLikeStorage $class_storage,
        string $method_name_lc,
    ): bool {
        $since_php_version_id = MethodAnalyzer::getMethodSincePhpVersionId(
            $codebase,
            new MethodIdentifier($class_storage->name, $method_name_lc),
        );

        return $since_php_version_id !== null && $since_php_version_id > $codebase->analysis_php_version_id;
    }

    /**
     * @return array{?Union, bool} the native return type, and whether it is tentative
     */
    private static function getSignatureReturnType(
        ClassLikeStorage $class_storage,
        MethodStorage $method_storage,
    ): array {
        if (($class_storage->flags & ClassLikeStorage::USER_DEFINED) === 0) {
            $cased_method_id = $class_storage->name . '::' . $method_storage->cased_name;
            $kind = InternalCallMapHandler::getReturnTypeKind($cased_method_id);
            // A known absence takes precedence over a stub; an unreflected API can still use its stub contract.
            if ($kind !== null) {
                return [InternalCallMapHandler::getSignatureReturnType($cased_method_id), $kind === 'tentative'];
            }
        }

        return [$method_storage->signature_return_type, ($method_storage->flags & FunctionLikeStorage::HAS_TENTATIVE_RETURN_TYPE) !== 0];
    }

    /**
     * @psalm-mutation-free
     */
    private static function getReturnTypeWillChange(MethodStorage $method_storage): ?AttributeStorage
    {
        return array_find(
            $method_storage->details?->attributes ?? [],
            static fn(AttributeStorage $s): bool => $s->fq_class_name === 'ReturnTypeWillChange',
        );
    }

    /**
     * Whether PHP accepts the native return type of a method where the one it overrides declares
     * $guide_signature_return_type
     */
    public static function isSignatureReturnTypeContainedBy(
        Codebase $codebase,
        ClassLikeStorage $guide_classlike_storage,
        MethodStorage $guide_method_storage,
        ClassLikeStorage $implementer_classlike_storage,
        ClassLikeStorage $implementer_class_storage,
        MethodStorage $implementer_method_storage,
        Union $guide_signature_return_type,
        ?Union $implementer_signature_return_type,
        string $implementer_called_class_name,
        bool $unknown_classes_may_fit = false,
    ): bool {
        // no return type never satisfies a declared one, not even `mixed`
        if ($implementer_signature_return_type === null) {
            return false;
        }

        // PHP 8.5 allows a final class to satisfy a `static` return type with `self`
        // or its own class name. Earlier versions reject that substitution.
        $resolve_static_to_final_class = $codebase->analysis_php_version_id >= 8_05_00
            && ($implementer_classlike_storage->flags & ClassLikeStorage::FINAL) !== 0
            && ($implementer_classlike_storage->flags & ClassLikeStorage::FINAL_FROM_DOCBLOCK) === 0;

        $guide_self_storage = self::getGuideSelfStorage(
            $codebase,
            $guide_classlike_storage,
            $guide_method_storage,
            $implementer_class_storage,
            $implementer_method_storage,
        );
        $implementer_self_storage = self::getSelfStorage(
            $codebase,
            $implementer_classlike_storage,
            $implementer_class_storage,
        );

        $guide_signature_return_type = TypeExpander::expandUnion(
            $codebase,
            $guide_signature_return_type,
            $guide_self_storage->name,
            ($guide_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
                || ($guide_classlike_storage->flags & ClassLikeStorage::FINAL) !== 0
                || $resolve_static_to_final_class
                ? $implementer_class_storage->name
                : $guide_classlike_storage->name,
            $guide_self_storage->parent_class,
            true,
            true,
            $resolve_static_to_final_class,
        );

        $implementer_signature_return_type = TypeExpander::expandUnion(
            $codebase,
            $implementer_signature_return_type,
            $implementer_self_storage->name,
            // an inherited method returns `static` of the class it is called on
            new TNamedObject($implementer_called_class_name),
            $implementer_self_storage->parent_class,
        );

        return self::isNativeTypeContainedBy(
            $codebase,
            $implementer_signature_return_type,
            $guide_signature_return_type,
            $unknown_classes_may_fit,
        )
            // `void` is no value, which `mixed` does not say
            && (!$implementer_signature_return_type->isVoid() || $guide_signature_return_type->isVoid());
    }

    /**
     * A conditional on a param of the implementation is read for the values the guide's param takes: only its if
     * branch when they all fit the condition, only its else branch when none does (an implementation widening
     * `class-string<T>` to `string` returns something else for the strings the guide never takes)
     */
    private function readConditionalsForTheGuideParams(Union $return_type): Union
    {
        $atomic_types = [];
        $changed = false;

        foreach ($return_type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TConditional
                && str_starts_with($atomic_type->param_name, 'TGeneratedFromParam')
                && ($guide_param_type = $this->guide_method_storage->params[
                    (int) substr($atomic_type->param_name, strlen('TGeneratedFromParam'))
                ]->type ?? null) !== null
            ) {
                $guide_values = TypeExpander::expandUnion(
                    $this->codebase,
                    $guide_param_type,
                    null,
                    null,
                    null,
                    expand_templates: true,
                );
                $condition = TypeExpander::expandUnion(
                    $this->codebase,
                    $atomic_type->conditional_type,
                    null,
                    null,
                    null,
                    expand_templates: true,
                );

                if (UnionTypeComparator::isContainedBy($this->codebase, $guide_values, $condition)) {
                    $atomic_types = [...$atomic_types, ...array_values($atomic_type->if_type->getAtomicTypes())];
                    $changed = true;

                    continue;
                }

                if (!UnionTypeComparator::canBeContainedBy(
                    $this->codebase,
                    $guide_values,
                    $condition,
                    coerced_parts_match: true,
                )) {
                    $atomic_types = [...$atomic_types, ...array_values($atomic_type->else_type->getAtomicTypes())];
                    $changed = true;

                    continue;
                }
            }

            $atomic_types[] = $atomic_type;
        }

        return $changed ? TypeCombiner::combine($atomic_types, $this->codebase) : $return_type;
    }

    private function compareMethodDocblockReturnTypes(
        Union $guide_return_type,
        Union $implementer_return_type,
        bool $inherits_return_type,
    ): void {
        $guide_self_storage = self::getGuideSelfStorage(
            $this->codebase,
            $this->guide_classlike_storage,
            $this->guide_method_storage,
            $this->implementer_class_storage,
            $this->implementer_method_storage,
        );
        $implementer_self_storage = self::getSelfStorage(
            $this->codebase,
            $this->implementer_classlike_storage,
            $this->implementer_class_storage,
        );

        $implementer_method_storage_return_type = TypeExpander::expandUnion(
            $this->codebase,
            $this->readConditionalsForTheGuideParams($implementer_return_type),
            $implementer_self_storage->name,
            $this->implementer_called_class_name,
            $implementer_self_storage->parent_class,
            true,
            // a conditional is compared by its branches, as the guide's is
            true,
            ($this->implementer_classlike_storage->flags & ClassLikeStorage::FINAL) !== 0,
        );

        $guide_method_storage_return_type = TypeExpander::expandUnion(
            $this->codebase,
            $guide_return_type,
            $guide_self_storage->name,
            ($this->guide_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
                || ($this->implementer_method_storage->flags & FunctionLikeStorage::FINAL) !== 0
                ? $this->implementer_called_class_name
                : $this->guide_classlike_storage->name,
            $guide_self_storage->parent_class,
            true,
            true,
            ($this->implementer_classlike_storage->flags & ClassLikeStorage::FINAL) !== 0,
        );

        $guide_class_name = $this->guide_classlike_storage->name;

        $self_class = ($this->implementer_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
            ? $this->implementer_called_class_name
            : $this->implementer_classlike_storage->name;

        self::transformTemplates(
            $this->codebase,
            $this->implementer_classlike_storage,
            $guide_class_name,
            $guide_method_storage_return_type,
            $self_class,
            $this->implementer_called_class_name,
            ($this->implementer_classlike_storage->flags & ClassLikeStorage::FINAL) !== 0,
        );

        if ($this->implementer_method_storage->defining_fqcln !== null) {
            self::transformTemplates(
                $this->codebase,
                $this->implementer_classlike_storage,
                $this->implementer_method_storage->defining_fqcln,
                $implementer_method_storage_return_type,
                $self_class,
                $this->implementer_called_class_name,
                ($this->implementer_classlike_storage->flags & ClassLikeStorage::FINAL) !== 0,
            );
        }

        $this->mapTemplatesOfTheCalledClass(
            $guide_method_storage_return_type,
            $implementer_method_storage_return_type,
        );

        if (($this->implementer_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0) {
            self::transformTemplates(
                $this->codebase,
                $this->implementer_class_storage,
                $this->implementer_classlike_storage->name,
                $implementer_method_storage_return_type,
                $this->implementer_called_class_name,
                $this->implementer_called_class_name,
                ($this->implementer_class_storage->flags & ClassLikeStorage::FINAL) !== 0,
            );

            self::transformTemplates(
                $this->codebase,
                $this->implementer_class_storage,
                $guide_class_name,
                $guide_method_storage_return_type,
                $this->implementer_called_class_name,
                $this->implementer_called_class_name,
                ($this->implementer_class_storage->flags & ClassLikeStorage::FINAL) !== 0,
            );
        }

        // treat void as null when comparing against docblock implementer
        if ($implementer_method_storage_return_type->isVoid()) {
            $implementer_method_storage_return_type = Type::getNull();
        }

        if ($guide_method_storage_return_type->isVoid()) {
            $guide_method_storage_return_type = Type::getNull();
        }

        $comparison_result = new TypeComparisonResult();

        if ((UnionTypeComparator::isContainedBy(
            $this->codebase,
            $implementer_method_storage_return_type,
            $guide_method_storage_return_type,
            union_comparison_result: $comparison_result,
        ) && !$comparison_result->to_string_cast) || self::mayFitThroughUnknownClasses(
            $this->codebase,
            $implementer_method_storage_return_type,
            $guide_method_storage_return_type,
        )) {
            return;
        }

        $is_coerced = $comparison_result->type_coerced && !$comparison_result->to_string_cast;

        // an inherited type only has to overlap; the types also do where the intersection can't be built
        // (callable-array, a constant wildcard), but an object castable to string does not overlap a string
        if ($inherits_return_type
            && ($is_coerced
                || self::isContainedWithoutStringCast(
                    $this->codebase,
                    $guide_method_storage_return_type,
                    $implementer_method_storage_return_type,
                )
                || Type::intersectUnionTypes(
                    $implementer_method_storage_return_type,
                    $guide_method_storage_return_type,
                    $this->codebase,
                ))
        ) {
            return;
        }

        $inherited = 'The inherited return type \'' . $guide_method_storage_return_type->getId()
            . '\' for ' . $this->cased_guide_method_id;
        $implementer_type_id = $implementer_method_storage_return_type->getId();
        $location = $this->implementer_method_storage->return_type_location ?: $this->code_location;

        // is the declared return type more specific than the inferred one?
        if ($is_coerced) {
            $issue = new LessSpecificImplementedReturnType(
                $inherited . ' is more specific than the implemented return type for '
                    . $this->cased_implementer_method_id . ' \'' . $implementer_type_id . '\'',
                $location,
            );
        } elseif ($guide_class_name === $this->implementer_called_class_name) {
            $issue = new MismatchingDocblockReturnType(
                $inherited . ' is different to the corresponding @method annotation \'' . $implementer_type_id . '\'',
                $location,
            );
        } else {
            $issue = new ImplementedReturnTypeMismatch(
                $inherited . ' is different to the implemented return type for '
                    . $this->cased_implementer_method_id . ' \'' . $implementer_type_id . '\'',
                $location,
            );
        }

        IssueBuffer::maybeAdd($issue, $this->suppressed_issues);
    }

    /**
     * A type of a signature as it is declared (`array|string`, `static`), class names without a leading backslash, or
     * else its id
     *
     * @psalm-mutation-free
     */
    private static function getNativeTypeId(Codebase $codebase, Union $type): string
    {
        // `static` is stored as the class it is bound to, which the user didn't write
        $declared_type = new Union(array_map(
            static fn(Atomic $atomic): Atomic => $atomic instanceof TNamedObject && $atomic->is_static
                ? new TNamedObject('static')
                : $atomic,
            $type->getAtomicTypes(),
        ));

        $php_string = $declared_type->toPhpString(null, [], null, $codebase->analysis_php_version_id);

        return $php_string === null
            ? $type->getId()
            : (string) preg_replace('/(^|[|&(?])\\\\/', '$1', $php_string);
    }

    /**
     * PHP only accepts a native `callable` where `callable` or `mixed` is declared, not where each of its forms is
     * (`string|array|object`). Before PHP 7.4, the types have to be the same.
     */
    private static function isNativeTypeContainedBy(
        Codebase $codebase,
        Union $input,
        Union $container,
        bool $unknown_classes_may_fit = false,
    ): bool {
        if ($codebase->analysis_php_version_id < 7_04_00) {
            return UnionTypeComparator::isContainedByInPhp($input, $container);
        }

        return (!$input->getCallableTypes() || $container->getCallableTypes() || $container->hasMixed())
            && (self::isContainedWithoutStringCast($codebase, $input, $container, false)
                || ($unknown_classes_may_fit && self::mayFitThroughUnknownClasses($codebase, $input, $container)));
    }

    /**
     * Whether the input fits if its classes that Psalm doesn't know, or that have a parent it doesn't know, extend one
     * of the container: they are reported where they are named
     */
    private static function mayFitThroughUnknownClasses(Codebase $codebase, Union $input, Union $container): bool
    {
        $input_types = $input->getAtomicTypes();
        $other_types = array_filter(
            $input_types,
            static fn(Atomic $input_type): bool => !array_any(
                $container->getAtomicTypes(),
                static fn(Atomic $container_type): bool => self::mayExtendThroughUnknownClass(
                    $codebase,
                    $input_type,
                    $container_type,
                ),
            ),
        );

        return $other_types === []
            || (count($other_types) < count($input_types)
                && self::isContainedWithoutStringCast($codebase, new Union($other_types), $container, false));
    }

    /**
     * @psalm-mutation-free
     */
    private static function mayExtendThroughUnknownClass(Codebase $codebase, Atomic $child, Atomic $parent): bool
    {
        if (!$child instanceof TNamedObject
            || $child->extra_types !== []
            || !($parent instanceof TIterable || ($parent instanceof TNamedObject && !$parent->is_static))
            || $parent->extra_types !== []
        ) {
            return false;
        }

        $child_name_lc = $codebase->classlikes->getUnAliasedNameLc($child->value);
        $parent_name = $parent instanceof TIterable ? 'Traversable' : $parent->value;
        $parent_name_lc = $codebase->classlikes->getUnAliasedNameLc($parent_name);
        $child_storage = $codebase->classlikes->getStorageFor($child->value);
        $parent_storage = $codebase->classlikes->getStorageFor($parent_name);

        $unknown_classes = $child_storage === null ? [$child_name_lc => true] : $child_storage->details?->invalid_dependencies ?? [];

        if ($parent_storage === null) {
            return $unknown_classes !== [] && $child_name_lc !== $parent_name_lc;
        }

        // it implements it: only the type params differ
        if (isset($child_storage->class_implements[$parent_name_lc])
            || isset($child_storage->parent_interfaces[$parent_name_lc])
        ) {
            return false;
        }

        // an unknown interface doesn't bring a parent class
        if ($child_storage !== null && ($parent_storage->flags & ClassLikeStorage::IS_INTERFACE) === 0) {
            $unknown_classes = array_intersect_key($unknown_classes, $child_storage->parent_classes);
        }

        // an unknown class that the parent extends too doesn't extend it
        return ($parent_storage->flags & ClassLikeStorage::FINAL) === 0
            && array_diff_key($unknown_classes, $parent_storage->details?->invalid_dependencies ?? []) !== [];
    }

    /**
     * An object with `__toString()` is not a string: it only passes as one where PHP casts it, which a return
     * value or an argument of an overriding method does not get under strict_types
     */
    private static function isContainedWithoutStringCast(
        Codebase $codebase,
        Union $input,
        Union $container,
        bool $allow_float_int_equality = true,
    ): bool {
        $comparison_result = new TypeComparisonResult();

        return UnionTypeComparator::isContainedBy(
            $codebase,
            $input,
            $container,
            union_comparison_result: $comparison_result,
            allow_float_int_equality: $allow_float_int_equality,
        ) && !$comparison_result->to_string_cast;
    }

    /**
     * The type with the templates of the method, including its purity templates at any depth
     * (`Closure[_](): int`, `list<Closure[P](): int>`, `Traversable[_]<int, int>`), replaced by
     * their bounds: the method accepts whatever they may be bound to.
     */
    private static function replaceFunctionTemplatesWithBounds(Union $type): Union
    {
        $builder = $type->getBuilder();

        foreach ($builder->getAtomicTypes() as $k => $t) {
            if ($t instanceof TTemplateParam
                && str_starts_with($t->defining_class, 'fn-')
            ) {
                $builder->removeType($k);

                // a bound may be another template of the method
                foreach (self::replaceFunctionTemplatesWithBounds($t->as)->getAtomicTypes() as $as_t) {
                    $builder->addType($as_t);
                }
            }
        }

        $type = $builder->freeze();

        (new FunctionPurityTemplateReplacer())->traverse($type);

        return $type;
    }

    /**
     * A class that gets the method from a parent and the interface from elsewhere knows the templates of both
     */
    private function mapTemplatesOfTheCalledClass(Union &$guide_type, Union &$implementer_type): void
    {
        if (($this->implementer_classlike_storage->flags & ClassLikeStorage::IS_TRAIT) !== 0
            || $this->implementer_method_storage->defining_fqcln === null
            || strtolower($this->implementer_called_class_name)
                === strtolower($this->implementer_classlike_storage->name)
        ) {
            return;
        }

        // the declaring class implements the interface itself: it was checked in its own context
        if ($this->codebase->classExtendsOrImplements(
            $this->implementer_method_storage->defining_fqcln,
            $this->guide_classlike_storage->name,
        )) {
            return;
        }

        $called_class_storage = $this->codebase->classlike_storage_provider->get($this->implementer_called_class_name);

        self::transformTemplates(
            $this->codebase,
            $called_class_storage,
            $this->guide_classlike_storage->name,
            $guide_type,
            $this->implementer_called_class_name,
            $this->implementer_called_class_name,
            ($called_class_storage->flags & ClassLikeStorage::FINAL) !== 0,
        );

        // the guide's templates may be the ones of the class declaring the method by now
        self::transformTemplates(
            $this->codebase,
            $called_class_storage,
            $this->implementer_method_storage->defining_fqcln,
            $guide_type,
            $this->implementer_called_class_name,
            $this->implementer_called_class_name,
            ($called_class_storage->flags & ClassLikeStorage::FINAL) !== 0,
        );
        self::transformTemplates(
            $this->codebase,
            $called_class_storage,
            $this->implementer_method_storage->defining_fqcln,
            $implementer_type,
            $this->implementer_called_class_name,
            $this->implementer_called_class_name,
            ($called_class_storage->flags & ClassLikeStorage::FINAL) !== 0,
        );
    }

    /**
     * Replaces the templates of a class by the types the binding class, which extends it, gives them
     */
    private static function transformTemplates(
        Codebase $codebase,
        ClassLikeStorage $binding_class_storage,
        string $base_class_name,
        Union &$templated_type,
        string $self_class,
        string $static_class,
        bool $final = false,
    ): void {
        $map = $binding_class_storage->template_extended_params[$base_class_name] ?? null;

        if ($map === null) {
            return;
        }

        $template_types = [];

        foreach ($map as $key => $mapped_type) {
            foreach ($mapped_type->getTemplateTypes() as $mapped_atomic_type) {
                if ($mapped_atomic_type->defining_class !== $base_class_name) {
                    self::transformTemplates(
                        $codebase,
                        $binding_class_storage,
                        $mapped_atomic_type->defining_class,
                        $mapped_type,
                        $self_class,
                        $static_class,
                        $final,
                    );
                }
            }

            // a type argument such as `@implements ArrayAccess<int, static>` belongs to the implementer
            $template_types[$key][$base_class_name] = TypeExpander::expandUnion(
                $codebase,
                $mapped_type,
                $self_class,
                $static_class,
                $binding_class_storage->parent_class,
                true,
                false,
                $final,
            );
        }

        // `key-of<T>`, `value-of<T>` and `properties-of<T>` can only be expanded once T is replaced
        $templated_type = TypeExpander::expandUnion(
            $codebase,
            TemplateInferredTypeReplacer::replace(
                $templated_type,
                new TemplateResult([], $template_types),
                $codebase,
            ),
            null,
            null,
            null,
        );
    }

    /**
     * Whether another method the implementer overrides names the parameter as the implementer does: the methods it
     * overrides disagree, and no name fits them all
     *
     * @psalm-capabilities read-props
     */
    private function isNamedAsInAnotherOverriddenMethod(int $offset, string $name): bool
    {
        if ($this->implementer_method_storage->cased_name === null) {
            return false;
        }

        $method_name = strtolower($this->implementer_method_storage->cased_name);

        $called_class_storage = $this->codebase->classlike_storage_provider->get($this->implementer_called_class_name);

        // a class may take the method from a trait or a parent, and the interfaces from elsewhere
        $overridden_method_ids = ($this->implementer_classlike_storage->overridden_method_ids[$method_name] ?? [])
            + ($called_class_storage->overridden_method_ids[$method_name] ?? []);

        foreach ($overridden_method_ids as $overridden_method_id) {
            if (!$this->codebase->methods->hasStorage($overridden_method_id)) {
                continue;
            }

            $overridden_storage = $this->codebase->methods->getStorage($overridden_method_id);

            // the called class overrides the method it takes from a trait or a parent
            if ($overridden_storage === $this->implementer_method_storage) {
                continue;
            }

            $overridden_param = $overridden_storage->params[$offset] ?? null;

            if ($overridden_param !== null
                && $overridden_param->name === $name
                && self::isParamNameBinding(
                    $this->codebase->config,
                    $this->codebase->classlike_storage_provider->get($overridden_method_id->fq_class_name),
                    $overridden_storage,
                    $overridden_param,
                )
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an override has to keep the name of this parameter, as it can be passed by name
     *
     * @psalm-capabilities read-props
     */
    private static function isParamNameBinding(
        Config $config,
        ClassLikeStorage $guide_classlike_storage,
        MethodStorage $guide_method_storage,
        FunctionLikeParameter $guide_param,
    ): bool {
        return ($guide_param->flags & FunctionLikeParameter::IS_VARIADIC) === 0
            && $guide_method_storage->allowsNamedArguments()
            && $guide_method_storage->cased_name
            && (!str_starts_with($guide_method_storage->cased_name, '__')
                || (($guide_classlike_storage->flags & ClassLikeStorage::PRESERVE_CONSTRUCTOR_SIGNATURE) !== 0
                    && $guide_method_storage->cased_name === '__construct'))
            && ($config->allow_named_arg_calls
                || ($guide_classlike_storage->location
                    && !$config->isInProjectDirs($guide_classlike_storage->location->file_path))
                || $guide_method_storage->details?->named_arguments === NamedArguments::STABLE
                || $guide_method_storage->requiresNamedArgument($guide_param));
    }
}
