<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\ContainsClassLikeVisitor;
use Psalm\Internal\TypeVisitor\OverriddenTemplateReplacer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Type;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_filter;
use function array_intersect_key;
use function array_key_last;
use function array_map;
use function array_slice;
use function str_starts_with;
use function strtolower;

/**
 * Gives the parameters a method doesn't document the types the methods it overrides document for them, once every
 * class-like is populated: the nearest method documenting each of them, the one documenting the whole signature of a
 * method without a docblock (see Populator), and none when unrelated methods document it differently.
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
        $class_storage->setDetail('inheriting_trait_methods', []);

        foreach ($class_storage->methods as $storage) {
            self::resetMethod($storage);
        }
    }

    /**
     * Gives back to a method its own signature, as before a stub declares it again
     */
    public static function resetMethod(MethodStorage $storage): void
    {
        $own_signature = $storage->method_details?->own_signature;

        if ($own_signature === null) {
            return;
        }

        $storage->setParams($own_signature->params);
        $storage->template_types = $own_signature->template_types;
        $storage->setDetail('template_defaults', $own_signature->details?->template_defaults ?? []);
        $storage->setDetail('assertions', $own_signature->details?->assertions ?? []);
        $storage->setDetail('if_true_assertions', $own_signature->details?->if_true_assertions ?? []);
        $storage->setDetail('if_false_assertions', $own_signature->details?->if_false_assertions ?? []);
        $storage->setMethodDetail('inherited_return_types', []);
        $storage->setMethodDetail('own_signature', null);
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
                && ($storage_provider->get($declaring_method_id->fq_class_name)->flags & ClassLikeStorage::IS_TRAIT) !== 0
                && $this->codebase->methods->hasStorage($declaring_method_id)
            ) {
                $storage = clone $this->codebase->methods->getStorage($declaring_method_id);
                $this->inheritSignature($class_storage, $method_name, $storage);

                if ($storage->method_details?->own_signature !== null) {
                    $class_storage->ownDetails()->inheriting_trait_methods[$method_name] = $storage;
                }
            }
        }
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
        if ($storage->method_details?->own_signature !== null) {
            return;
        }

        $methods = $this->codebase->methods;

        // the overridden methods whose docblock documents parameters, the nearest first
        $overridden_method_ids = [];

        foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $overridden_method_id) {
            if ($methods->hasStorage($overridden_method_id)
                && ($methods->getStorage($overridden_method_id)->flags & FunctionLikeStorage::HAS_DOCBLOCK_PARAM_TYPES) !== 0
            ) {
                $overridden_method_ids[] = $overridden_method_id;
            }
        }

        // the method that documents the whole signature of the others, as the Populator chose it
        $documenting_method_id = ($storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_PARAM_TYPES) === 0
            ? $class_storage->documenting_method_ids[$method_name] ?? null
            : null;

        if ($documenting_method_id !== null && !$methods->hasStorage($documenting_method_id)) {
            $documenting_method_id = null;
        }

        // skips the clone and the work below for a method with nothing to inherit
        if ($overridden_method_ids === []
            && $documenting_method_id === null
            && (($storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE) !== 0 || ($storage->template_types ?? []) === [])
            && !array_any(
                $storage->params,
                static fn(FunctionLikeParameter $param): bool => ($param->flags & FunctionLikeParameter::BY_REF) !== 0
                    && ($param->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) === 0
                    && $param->details?->out_type === null,
            )
        ) {
            return;
        }

        if (($class_storage->flags & ClassLikeStorage::USER_DEFINED) === 0
            && InternalCallMapHandler::inCallMap((string) new MethodIdentifier($class_storage->name, $method_name))
            && (($class_storage->flags & ClassLikeStorage::STUBBED) === 0 || ($storage->flags & FunctionLikeStorage::STUBBED) === 0)
        ) {
            return;
        }

        $own_signature = clone $storage;

        /** @var array<string, OverriddenTemplateReplacer> $replacers */
        $replacers = [];
        $params = $storage->params;

        foreach ($params as $i => $param) {
            if (($param->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) !== 0) {
                continue;
            }

            $inherited = $this->getInheritedType(
                $class_storage,
                $param,
                $i,
                $documenting_method_id,
                $overridden_method_ids,
            );

            if ($inherited !== null) {
                [$method_id, $inherited_type, $type_location] = $inherited;

                $replacer = $replacers[(string) $method_id]
                    ??= $this->getReplacer($class_storage, $storage, $own_signature, $method_id);
                $inherited_type = $this->addDefaultType($replacer->replace($inherited_type), $param);

                // the template a conditional return type of the method makes of the parameter (see
                // FunctionLikeDocblockScanner) is bounded by the parameter's type, as it is when the docblock
                // repeats it
                $param_atomic = $param->type?->isSingleAtomic() ? $param->type->getSingleAtomic() : null;

                if ($param_atomic instanceof TTemplateParam
                    && isset($own_signature->template_types[$param_atomic->param_name][$param_atomic->defining_class])
                ) {
                    $inherited_type = new Union([$param_atomic->replaceAs($inherited_type)]);
                }

                $params[$i] = clone $param;
                $params[$i]->type = $inherited_type;
                $params[$i]->type_location = $type_location;
                $params[$i]->setFlag(FunctionLikeParameter::HAS_DOCBLOCK_TYPE, true);
            }

            $inherited_out = ($param->flags & FunctionLikeParameter::BY_REF) !== 0 && $param->details?->out_type === null
                ? $this->getInheritedOutType($class_storage, $method_name, $param, $i)
                : null;

            if ($inherited_out !== null) {
                [$method_id, $out_type] = $inherited_out;

                $replacer = $replacers[(string) $method_id]
                    ??= $this->getReplacer($class_storage, $storage, $own_signature, $method_id);

                $params[$i] = clone $params[$i];
                $params[$i]->setDetail('out_type', $replacer->replace($out_type));
            }
        }

        // the return types it inherits have the templates it declares with the same names
        $inherited_return_types = [];

        foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $id) {
            $overridden_storage = $methods->hasStorage($id) ? $methods->getStorage($id) : null;

            if (($storage->flags & FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE) === 0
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

        $storage->setMethodDetail('own_signature', $own_signature);
        $storage->setMethodDetail('inherited_return_types', $inherited_return_types);
        $storage->setParams($params);

        // the assertions naming the templates it takes, as the ones it doesn't declare are taken anyway (see
        // AssertionsFromInheritanceResolver)
        foreach ($replacers as $replacer) {
            $storage->setDetail('assertions', $replacer->addAssertions($storage->details?->assertions ?? [], 'assertions'));
            $storage->setDetail('if_true_assertions', $replacer->addAssertions($storage->details?->if_true_assertions ?? [], 'if_true_assertions'));
            $storage->setDetail('if_false_assertions', $replacer->addAssertions($storage->details?->if_false_assertions ?? [], 'if_false_assertions'));
        }
    }

    /**
     * The type the overridden methods document for a parameter, with what the override accepts beyond it, the method
     * it comes from and its location
     *
     * @param list<MethodIdentifier> $overridden_method_ids
     * @return array{MethodIdentifier, Union, ?CodeLocation}|null
     */
    private function getInheritedType(
        ClassLikeStorage $class_storage,
        FunctionLikeParameter $param,
        int $i,
        ?MethodIdentifier $documenting_method_id,
        array $overridden_method_ids,
    ): ?array {
        // the documenting method if it documents the parameter, else every overridden method that does
        $documenting_params = $documenting_method_id !== null
            ? $this->getDocumentingParams($param, $i, [$documenting_method_id])
            : [];
        $is_from_documenting_method = $documenting_params !== [];

        if (!$is_from_documenting_method) {
            // an ancestor of another method documenting the parameter is overridden by that one's docblock
            $documenting_params = $this->withoutAncestors(
                $this->getDocumentingParams($param, $i, $overridden_method_ids),
            );
        }

        $types = [];

        foreach ($documenting_params as [$method_id, , $type]) {
            if ($type === null) {
                return null;
            }

            $types[] = [$method_id, $type];
        }

        $inherited = $this->getCommonType($class_storage, $types);

        if ($inherited === null) {
            return null;
        }

        [$inherited_method_id, $inherited_type] = $inherited;

        if ($param->signature_type) {
            // as FunctionLikeDocblockScanner does: what a template of the method accepts is its bound
            if ($param->signature_type->isNullable()
                && (!$inherited_type->hasTemplate()
                    || ($this->codebase->methods->getStorage($inherited_method_id)->template_types ?? []) === [])
            ) {
                $inherited_type = $inherited_type->getBuilder()->addType(new TNull)->freeze();
            }

            $signature_type = $this->expandSignatureType($param->signature_type, $class_storage->name);

            $inherited_type = $this->addWidenedNativeTypes(
                $inherited_type,
                $signature_type,
                // the documenting method's types are compared with the other methods documenting the parameter
                $is_from_documenting_method
                    ? $documenting_params + array_filter(
                        $this->getDocumentingParams($param, $i, $overridden_method_ids),
                        static fn(array $documenting_param): bool => ($documenting_param[1]->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) !== 0,
                    )
                    : $documenting_params,
            );

            // a type the native type of the override doesn't contain is not the type of the override's parameter
            // (the documenting method's types are applied as they always were)
            if (!$is_from_documenting_method
                && !$inherited_type->hasTemplate()
                && !UnionTypeComparator::isContainedBy($this->codebase, $inherited_type, $signature_type)
            ) {
                return null;
            }
        }

        return [
            $inherited_method_id,
            $inherited_type,
            $documenting_params[$inherited_method_id->fq_class_name][1]->type_location,
        ];
    }

    /**
     * The `@param-out` type the overridden methods give to a parameter, and the method it comes from
     *
     * @param lowercase-string $method_name
     * @return array{MethodIdentifier, Union}|null
     */
    private function getInheritedOutType(
        ClassLikeStorage $class_storage,
        string $method_name,
        FunctionLikeParameter $param,
        int $i,
    ): ?array {
        $methods = $this->codebase->methods;
        $documented = [];

        foreach ($class_storage->overridden_method_ids[$method_name] ?? [] as $method_id) {
            $replaced_params = $methods->hasStorage($method_id)
                ? self::getReplacedParams($methods->getStorage($method_id), $param, $i)
                : [];

            // a method that documents the parameter without a `@param-out` doesn't take the one of its ancestors
            if (array_any(
                $replaced_params,
                static fn(FunctionLikeParameter $replaced_param): bool => ($replaced_param->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) !== 0
                    || $replaced_param->details?->out_type !== null,
            )) {
                $documented[$method_id->fq_class_name] = [
                    $method_id,
                    self::getSharedType(array_map(
                        static fn(FunctionLikeParameter $replaced_param): ?Union => $replaced_param->details?->out_type,
                        $replaced_params,
                    )),
                ];
            }
        }

        $out_types = [];

        foreach ($this->withoutAncestors($documented) as [$method_id, $out_type]) {
            if ($out_type !== null) {
                $out_types[] = [$method_id, $out_type];
            }
        }

        return $this->getCommonType($class_storage, $out_types);
    }

    /**
     * The type that overridden methods all give to a parameter, as seen from the overriding class, and the last of
     * them: unrelated ancestors that disagree give no type
     *
     * @param list<array{MethodIdentifier, Union}> $types
     * @return array{MethodIdentifier, Union}|null
     */
    private function getCommonType(ClassLikeStorage $class_storage, array $types): ?array
    {
        $common = null;

        foreach ($types as [$method_id, $type]) {
            $type = Methods::localizeType(
                $this->codebase,
                $type,
                $class_storage->name,
                $this->codebase->classlike_storage_provider->get($method_id->fq_class_name)->name,
            );

            if ($common !== null && $common[1]->getId() !== $type->getId()) {
                return null;
            }

            $common = [$method_id, $type];
        }

        return $common;
    }

    /**
     * The parameters of an overridden method that take the arguments of a parameter of the override: a variadic
     * parameter replaces all those left
     *
     * @return list<FunctionLikeParameter>
     * @psalm-mutation-free
     */
    private static function getReplacedParams(
        MethodStorage $overridden_storage,
        FunctionLikeParameter $param,
        int $i,
    ): array {
        $overridden_params = $overridden_storage->params;

        if (isset($overridden_params[$i])) {
            return array_slice($overridden_params, $i, ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0 ? null : 1);
        }

        $last_param = $overridden_params[array_key_last($overridden_params) ?? 0] ?? null;

        return (($last_param?->flags ?? 0) & FunctionLikeParameter::IS_VARIADIC) !== 0 ? [$last_param] : [];
    }

    /**
     * The type of the parameters a parameter of the override replaces, null when they have different ones
     *
     * @param list<?Union> $types
     * @psalm-pure
     */
    private static function getSharedType(array $types): ?Union
    {
        $shared_type = $types[0] ?? null;

        return array_any($types, static fn(?Union $type): bool => $type?->getId() !== $shared_type?->getId())
            ? null
            : $shared_type;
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
     * The parameters of overridden methods that document the type of a parameter, by the class declaring them, with
     * that type: null when a variadic parameter replaces parameters of different types, unless the first one names a
     * template of the method, which only an argument can bind in the inherited return type
     *
     * @param list<MethodIdentifier> $overridden_method_ids
     * @return array<string, array{MethodIdentifier, FunctionLikeParameter, ?Union}>
     * @psalm-capabilities read-props
     */
    private function getDocumentingParams(FunctionLikeParameter $param, int $i, array $overridden_method_ids): array
    {
        $documenting_params = [];

        foreach ($overridden_method_ids as $method_id) {
            $overridden_storage = $this->codebase->methods->getStorage($method_id);
            $replaced_params = self::getReplacedParams($overridden_storage, $param, $i);
            $first_param = $replaced_params[0] ?? null;

            // the template a conditional return type makes of the parameter documents it as well
            if ($first_param !== null && array_any(
                $replaced_params,
                static fn(FunctionLikeParameter $replaced_param): bool => $replaced_param->type !== null
                    && (($replaced_param->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) !== 0 || self::isGeneratedParamTemplate($replaced_param->type)),
            )) {
                $type = $first_param->type;
                $binds_template = array_any(
                    $type?->getTemplateTypes() ?? [],
                    static fn(TTemplateParam $template): bool
                        => isset($overridden_storage->template_types[$template->param_name][$template->defining_class]),
                );

                $documenting_params[$method_id->fq_class_name] = [
                    $method_id,
                    $first_param,
                    $binds_template ? $type : self::getSharedType(array_map(
                        static fn(FunctionLikeParameter $replaced_param): ?Union => $replaced_param->type,
                        $replaced_params,
                    )),
                ];
            }
        }

        return $documenting_params;
    }

    /**
     * The entries of the classes that aren't an ancestor of the class of another entry
     *
     * @template T
     * @param array<string, T> $by_class
     * @return array<string, T>
     * @psalm-capabilities read-props
     */
    private function withoutAncestors(array $by_class): array
    {
        $kept = $by_class;

        foreach ($by_class as $fq_class_name => $_) {
            foreach ($by_class as $other_fq_class_name => $_) {
                if ($other_fq_class_name !== $fq_class_name
                    && $this->isAncestorOf($fq_class_name, $other_fq_class_name)
                ) {
                    unset($kept[$fq_class_name]);
                    break;
                }
            }
        }

        return $kept;
    }

    /**
     * The docblock of an overridden method only documents what its own native type accepts: what the native type of
     * the override accepts beyond what any of them documents keeps its native type
     *
     * @param array<string, array{MethodIdentifier, FunctionLikeParameter, ?Union}> $documenting_params
     */
    private function addWidenedNativeTypes(
        Union $inherited_type,
        Union $signature_type,
        array $documenting_params,
    ): Union {
        $overridden_signature_types = [];

        foreach ($documenting_params as [$method_id, $overridden_param]) {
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

        return $widened_types !== []
            ? Type::combineUnionTypes($inherited_type, new Union($widened_types), $this->codebase, false, false)
            : $inherited_type;
    }

    /**
     * The override also accepts its default value, which the overridden methods don't have to document
     */
    private function addDefaultType(Union $inherited_type, FunctionLikeParameter $param): Union
    {
        try {
            $default_type = $param->resolveDefaultType($this->codebase->classlikes, null);
        } catch (CircularReferenceException) {
            return $inherited_type;
        }

        return $default_type === null
            || $default_type->hasMixed()
            // the scanner doesn't infer the type arguments of a `new`
            || (new ContainsClassLikeVisitor())->isIn($default_type)
            || FunctionLikeAnalyzer::acceptsDefault($this->codebase, $default_type, $inherited_type)
                ? $inherited_type
                : Type::combineUnionTypes($inherited_type, $default_type, $this->codebase);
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
