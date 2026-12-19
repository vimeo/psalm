<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Codebase;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\PurityArguments;
use Psalm\Internal\Type\PurityWildcard;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\OverriddenTemplateReplacer;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_intersect_key;
use function str_starts_with;
use function strtolower;

/**
 * Gives the parameters a method doesn't document the types the methods it overrides document for them, once every
 * class-like is populated: the nearest method documenting each of them, the one documenting the whole signature of a
 * method without a docblock (see Populator), and none when unrelated methods document it differently. A parameter
 * documented with that type without its purity arguments gets them too.
 *
 * A method with a docblock of its own then has what it would have if it repeated, for these parameters, the `@param`,
 * `@param-out` and `@template` tags of the overridden method, and its `@psalm-assert` tags naming these templates
 * (see OverriddenTemplateReplacer).
 *
 * The storage of a trait method is shared by the classes using it: a class gets a copy of it (see
 * Methods::getTraitMethodInClass()).
 *
 * @internal
 */
final class MethodSignatureInheritor
{
    /**
     * @var array<lowercase-string, true>
     */
    private array $visited = [];

    /**
     * The class-likes declaring an overridden method that inherit() has already gone through
     *
     * @var array<string, true>
     */
    private array $inherited_from = [];

    public function __construct(private readonly Codebase $codebase)
    {
    }

    /**
     * Gives back to the methods of a class-like populated again their own signature
     */
    public static function reset(ClassLikeStorage $class_storage): void
    {
        $class_storage->inheriting_trait_methods = [];

        foreach ($class_storage->methods as $storage) {
            self::resetMethod($storage);
        }
    }

    /**
     * Gives back to a method its own signature, as before a stub declares it again
     */
    public static function resetMethod(MethodStorage $storage): void
    {
        $own_signature = $storage->own_signature;

        if ($own_signature === null) {
            return;
        }

        $storage->setParams($own_signature->params);
        $storage->template_types = $own_signature->template_types;
        $storage->template_defaults = $own_signature->template_defaults;
        $storage->purity_from_templates = $own_signature->purity_from_templates;
        $storage->assertions = $own_signature->assertions;
        $storage->if_true_assertions = $own_signature->if_true_assertions;
        $storage->if_false_assertions = $own_signature->if_false_assertions;
        $storage->inherited_return_types = [];
        $storage->own_signature = null;
    }

    public function inherit(ClassLikeStorage $class_storage): void
    {
        $class_name_lc = strtolower($class_storage->name);

        if (isset($this->visited[$class_name_lc])) {
            return;
        }

        $this->visited[$class_name_lc] = true;

        $storage_provider = $this->codebase->classlike_storage_provider;

        foreach ($class_storage->overridden_method_ids as $method_name => $overridden_method_ids) {
            // an overridden method has what it inherits first
            foreach ($overridden_method_ids as $overridden_method_id) {
                $fq_class_name = $overridden_method_id->fq_class_name;

                if (!isset($this->inherited_from[$fq_class_name])) {
                    $this->inherited_from[$fq_class_name] = true;

                    if ($storage_provider->has($fq_class_name)) {
                        $this->inherit($storage_provider->get($fq_class_name));
                    }
                }
            }

            if (isset($class_storage->methods[$method_name])) {
                $this->inheritSignature($class_storage, $method_name, $class_storage->methods[$method_name]);

                continue;
            }

            $declaring_method_id = $class_storage->declaring_method_ids[$method_name] ?? null;
            $appearing_method_id = $class_storage->appearing_method_ids[$method_name] ?? null;

            if ($declaring_method_id !== null
                && $appearing_method_id !== null
                && strtolower($appearing_method_id->fq_class_name) === $class_name_lc
                && $storage_provider->get($declaring_method_id->fq_class_name)->is_trait
                && $this->codebase->methods->hasStorage($declaring_method_id)
            ) {
                $storage = clone $this->codebase->methods->getStorage($declaring_method_id);
                $this->inheritSignature($class_storage, $method_name, $storage);

                if ($storage->own_signature !== null) {
                    $class_storage->inheriting_trait_methods[$method_name] = $storage;
                }
            }
        }
    }

    /**
     * The type with the templates of its `_` purities declared by no function-like, to compare it with the same type
     * of another method
     */
    private function withoutWildcardOwners(Union $type): Union
    {
        $collector = new TemplateTypeCollector();
        $collector->traverse($type);
        $owners = [];

        foreach ($collector->getTemplateTypes() as $template) {
            if (PurityWildcard::isTemplateName($template->param_name)) {
                $owners[$template->param_name][$template->defining_class]
                    = new Union([new TTemplateParam($template->param_name, $template->as, '')]);
            }
        }

        return $owners === []
            ? $type
            : TemplateInferredTypeReplacer::replace($type, new TemplateResult([], $owners), $this->codebase);
    }

    /**
     * Whether a type is another one with the purity arguments of its objects left out
     *
     * @psalm-mutation-free
     */
    private static function isWithoutPurityArgumentsOf(Union $type, Union $other): bool
    {
        return !PurityArguments::hasPurityArguments($type)
            && PurityArguments::hasPurityArguments($other)
            && PurityArguments::getIdWithoutPurityArguments($type)
                === PurityArguments::getIdWithoutPurityArguments($other);
    }

    /**
     * @psalm-pure
     */
    private static function isGeneratedParamTemplate(Union $type): bool
    {
        $atomic = $type->isSingleAtomic() ? $type->getSingleAtomic() : null;

        return $atomic instanceof TTemplateParam && str_starts_with($atomic->param_name, 'TGeneratedFromParam');
    }

    /**
     * @param lowercase-string $method_name
     */
    private function inheritSignature(
        ClassLikeStorage $class_storage,
        string $method_name,
        MethodStorage $storage,
    ): void {
        if ($storage->own_signature !== null) {
            return;
        }

        $methods = $this->codebase->methods;

        // the overridden methods whose docblock documents parameters, the nearest first
        $overridden_method_ids = [];

        foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
            if ($methods->hasStorage($overridden_method_id)
                && $methods->getStorage($overridden_method_id)->has_docblock_param_types
            ) {
                $overridden_method_ids[] = $overridden_method_id;
            }
        }

        // the method that documents the whole signature of the others, as the Populator chose it
        $documenting_method_id = !$storage->has_docblock_param_types
            ? $class_storage->documenting_method_ids[$method_name] ?? null
            : null;

        if ($documenting_method_id !== null && !$methods->hasStorage($documenting_method_id)) {
            $documenting_method_id = null;
        }

        // skips the clone and the work below for a method with nothing to inherit
        if ($overridden_method_ids === []
            && $documenting_method_id === null
            && ($storage->has_docblock_return_type || ($storage->template_types ?? []) === [])
            && !array_any(
                $storage->params,
                static fn(FunctionLikeParameter $param): bool => $param->by_ref
                    && !$param->has_docblock_type
                    && $param->out_type === null,
            )
        ) {
            return;
        }

        if (InternalCallMapHandler::inCallMap((string) new MethodIdentifier($class_storage->name, $method_name))
            && (!$class_storage->stubbed || !$storage->stubbed)
        ) {
            return;
        }

        $own_signature = clone $storage;

        /** @var array<string, OverriddenTemplateReplacer> $replacers */
        $replacers = [];
        $params = $storage->params;

        foreach ($params as $i => $param) {
            if ($param->has_docblock_type && $param->type === null) {
                continue;
            }

            [$documenting_params, $is_from_documenting_method] = $this->getDocumentingParams(
                $i,
                $documenting_method_id,
                $overridden_method_ids,
            );

            $inherited_type = null;
            $inherited_param = null;
            $inherited_method_id = null;

            foreach ($documenting_params as [$method_id, $overridden_param]) {
                $type = $overridden_param->type;

                if ($type === null) {
                    continue 2;
                }

                $type = Methods::localizeType(
                    $this->codebase,
                    $type,
                    $class_storage->name,
                    $this->codebase->classlike_storage_provider->get($method_id->fq_class_name)->name,
                );

                // unrelated ancestors that disagree give no type; the `_` of each is the override's own anyway
                if ($inherited_type !== null
                    && $this->withoutWildcardOwners($inherited_type)->getId()
                        !== $this->withoutWildcardOwners($type)->getId()
                ) {
                    continue 2;
                }

                $inherited_type = $type;
                $inherited_param = $overridden_param;
                $inherited_method_id = $method_id;
            }

            if ($inherited_type === null || $inherited_param === null || $inherited_method_id === null) {
                continue;
            }

            // a parameter documented with the inherited type but its purity arguments (`string|\Stringable` for
            // `string|\Stringable[_]`) keeps them; any other documented type is its own
            if ($param->has_docblock_type && !self::isWithoutPurityArgumentsOf($param->type, $inherited_type)) {
                continue;
            }

            // as FunctionLikeDocblockScanner does: what a template of the method accepts is its bound
            if ($param->signature_type
                && $param->signature_type->isNullable()
                && (!$inherited_type->hasTemplate()
                    || ($methods->getStorage($inherited_method_id)->template_types ?? []) === [])
            ) {
                $inherited_type = $inherited_type->getBuilder()->addType(new TNull)->freeze();
            }

            $signature_type = $param->signature_type
                ? $this->expandSignatureType($param->signature_type, $class_storage->name)
                : null;

            if ($signature_type) {
                $inherited_type = $this->addWidenedNativeTypes(
                    $i,
                    $inherited_type,
                    $signature_type,
                    $is_from_documenting_method,
                    $documenting_params,
                    $overridden_method_ids,
                );

                // a type the native type of the override doesn't contain is not the type of the override's parameter
                // (the documenting method's types are applied as they always were)
                if (!$is_from_documenting_method
                    && !$inherited_type->hasTemplate()
                    && !UnionTypeComparator::isContainedBy($this->codebase, $inherited_type, $signature_type)
                ) {
                    continue;
                }
            }

            $out_type = $param->out_type === null && $inherited_param->out_type !== null
                ? Methods::localizeType(
                    $this->codebase,
                    $inherited_param->out_type,
                    $class_storage->name,
                    $this->codebase->classlike_storage_provider->get($inherited_method_id->fq_class_name)->name,
                )
                : $param->out_type;

            $replacer = $replacers[(string) $inherited_method_id]
                ??= $this->getReplacer($class_storage, $storage, $own_signature, $inherited_method_id);

            $inherited_type = $replacer->replace($inherited_type);
            $out_type = $out_type === $param->out_type || $out_type === null
                ? $out_type
                : $replacer->replace($out_type);

            // the template a conditional return type of the method makes of the parameter (see
            // FunctionLikeDocblockScanner) is bounded by the parameter's type, as it is when the docblock repeats it
            $param_atomic = $param->type?->isSingleAtomic() ? $param->type->getSingleAtomic() : null;

            if ($param_atomic instanceof TTemplateParam
                && isset($own_signature->template_types[$param_atomic->param_name][$param_atomic->defining_class])
            ) {
                $inherited_type = new Union([$param_atomic->replaceAs($inherited_type)]);
            }

            $params[$i] = clone $param;
            $params[$i]->type = $inherited_type;
            $params[$i]->type_location = $param->has_docblock_type
                ? $param->type_location
                : $inherited_param->type_location;
            $params[$i]->has_docblock_type = true;
            $params[$i]->out_type = $out_type;
        }

        // a `@param-out` of a parameter whose type no overridden method documents
        foreach ($params as $i => $param) {
            if (!$param->by_ref || $param->has_docblock_type || $param->out_type !== null) {
                continue;
            }

            $out_types = [];

            foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $id) {
                $overridden_out_type = $methods->hasStorage($id)
                    ? $methods->getStorage($id)->params[$i]->out_type ?? null
                    : null;

                if ($overridden_out_type !== null) {
                    $out_types[$id->fq_class_name] = [$id, $overridden_out_type];
                }
            }

            foreach ($out_types as $fq_class_name => $_) {
                foreach ($out_types as $other_fq_class_name => $_) {
                    if ($other_fq_class_name !== $fq_class_name
                        && $this->isAncestorOf($fq_class_name, $other_fq_class_name)
                    ) {
                        unset($out_types[$fq_class_name]);
                        break;
                    }
                }
            }

            $inherited_out_type = null;
            $inherited_method_id = null;

            foreach ($out_types as [$id, $out_type]) {
                $out_type = Methods::localizeType(
                    $this->codebase,
                    $out_type,
                    $class_storage->name,
                    $this->codebase->classlike_storage_provider->get($id->fq_class_name)->name,
                );

                // unrelated ancestors that disagree give no type
                if ($inherited_out_type !== null && $inherited_out_type->getId() !== $out_type->getId()) {
                    continue 2;
                }

                $inherited_out_type = $out_type;
                $inherited_method_id = $id;
            }

            if ($inherited_out_type !== null && $inherited_method_id !== null) {
                $replacer = $replacers[(string) $inherited_method_id]
                    ??= $this->getReplacer($class_storage, $storage, $own_signature, $inherited_method_id);

                $params[$i] = clone $param;
                $params[$i]->out_type = $replacer->replace($inherited_out_type);
            }
        }

        // the return types it inherits have the templates it declares with the same names
        $inherited_return_types = [];

        foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $id) {
            $overridden_storage = $methods->hasStorage($id) ? $methods->getStorage($id) : null;

            if (!$storage->has_docblock_return_type
                && $overridden_storage?->return_type !== null
                && array_intersect_key(
                    $own_signature->template_types ?? [],
                    $overridden_storage->template_types ?? [],
                ) !== []
            ) {
                $replacer = $replacers[(string) $id]
                    ?? $this->getReplacer($class_storage, $storage, $own_signature, $id);
                $inherited_return_types[(string) $id] = $replacer->replace($overridden_storage->return_type);
            }
        }

        if ($params === $storage->params && $inherited_return_types === []) {
            return;
        }

        $storage->own_signature = $own_signature;
        $storage->inherited_return_types = $inherited_return_types;
        $storage->setParams($params);

        // the assertions naming the templates it takes, as the ones it doesn't declare are taken anyway (see
        // AssertionsFromInheritanceResolver)
        foreach ($replacers as $replacer) {
            $storage->assertions = $replacer->addAssertions($storage->assertions, 'assertions');
            $storage->if_true_assertions = $replacer->addAssertions($storage->if_true_assertions, 'if_true_assertions');
            $storage->if_false_assertions
                = $replacer->addAssertions($storage->if_false_assertions, 'if_false_assertions');
        }
    }

    /**
     * @psalm-capabilities read-props
     */
    private function getReplacer(
        ClassLikeStorage $class_storage,
        MethodStorage $storage,
        MethodStorage $own_signature,
        MethodIdentifier $overridden_method_id,
    ): OverriddenTemplateReplacer {
        return new OverriddenTemplateReplacer(
            $this->codebase,
            $class_storage->name,
            $storage,
            $own_signature,
            $this->codebase->methods->getStorage($overridden_method_id),
            $this->codebase->classlike_storage_provider->get($overridden_method_id->fq_class_name)->name,
        );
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
        $is_from_documenting_method = false;

        // the documenting method if it documents the parameter, else every overridden method that does
        $candidate_lists = $documenting_method_id
            ? [[$documenting_method_id], $overridden_method_ids]
            : [$overridden_method_ids];

        foreach ($candidate_lists as $candidate_ids) {
            $is_from_documenting_method = $documenting_method_id && $candidate_ids === [$documenting_method_id];

            foreach ($candidate_ids as $method_id) {
                $overridden_param = $this->codebase->methods->getStorage($method_id)->params[$i] ?? null;

                // the template a conditional return type makes of the parameter documents it as well
                if ($overridden_param !== null
                    && $overridden_param->type
                    && ($overridden_param->has_docblock_type || self::isGeneratedParamTemplate($overridden_param->type))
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
     * The docblock of an overridden method only documents what its own native type accepts: what the native type of
     * the override accepts beyond what any of them documents keeps its native type
     *
     * @param array<string, array{MethodIdentifier, FunctionLikeParameter}> $documenting_params
     * @param list<MethodIdentifier> $overridden_method_ids
     */
    private function addWidenedNativeTypes(
        int $i,
        Union $inherited_type,
        Union $signature_type,
        bool $is_from_documenting_method,
        array $documenting_params,
        array $overridden_method_ids,
    ): Union {
        // the documenting method's types are compared with the other methods documenting the parameter
        $covering_params = $documenting_params;

        if ($is_from_documenting_method) {
            foreach ($overridden_method_ids as $method_id) {
                $overridden_param = $this->codebase->methods->getStorage($method_id)->params[$i] ?? null;

                if ($overridden_param !== null && $overridden_param->type && $overridden_param->has_docblock_type) {
                    $covering_params[$method_id->fq_class_name] ??= [$method_id, $overridden_param];
                }
            }
        }

        $overridden_signature_types = [];

        foreach ($covering_params as [$method_id, $overridden_param]) {
            if ($overridden_param->signature_type === null) {
                return $inherited_type;
            }

            $overridden_signature_types[] = $this->expandSignatureType(
                $overridden_param->signature_type,
                $method_id->fq_class_name,
            );
        }

        $widened_types = [];

        foreach ($signature_type->getAtomicTypes() as $atomic_type) {
            if (!array_any(
                $overridden_signature_types,
                fn(Union $overridden_signature_type): bool => UnionTypeComparator::isContainedBy(
                    $this->codebase,
                    new Union([$atomic_type]),
                    $overridden_signature_type,
                ),
            )) {
                $widened_types[] = $atomic_type;
            }
        }

        return $widened_types
            ? Type::combineUnionTypes($inherited_type, new Union($widened_types), $this->codebase, false, false)
            : $inherited_type;
    }

    /**
     * A native type with its `self` and `parent` resolved in the class that declares it
     */
    private function expandSignatureType(Union $type, string $fq_class_name): Union
    {
        $class_storage = $this->codebase->classlike_storage_provider->get($fq_class_name);

        return TypeExpander::expandUnion(
            $this->codebase,
            $type,
            $class_storage->name,
            $class_storage->name,
            $class_storage->parent_class,
            false,
        );
    }

    /**
     * Whether the first class or interface is a parent or an interface of the second
     *
     * @psalm-capabilities read-props
     */
    private function isAncestorOf(string $ancestor_fq_class_name, string $fq_class_name): bool
    {
        $ancestor_fq_class_name_lc = strtolower($ancestor_fq_class_name);
        $class_storage = $this->codebase->classlike_storage_provider->get($fq_class_name);

        return isset($class_storage->parent_classes[$ancestor_fq_class_name_lc])
            || isset($class_storage->parent_interfaces[$ancestor_fq_class_name_lc])
            || isset($class_storage->class_implements[$ancestor_fq_class_name_lc]);
    }
}
