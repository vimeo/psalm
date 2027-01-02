<?php

declare(strict_types=1);

namespace Psalm\Internal\Type;

use Closure;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Scanner\TemplateTag;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\TypeVisitor\FromDocblockSetter;
use Psalm\Internal\TypeVisitor\TemplateDefaultFiller;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeScanner;
use Psalm\Issue\InvalidDocblock;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\Union;

use function array_any;
use function array_key_first;
use function array_keys;
use function array_slice;
use function array_values;
use function count;
use function reset;
use function str_starts_with;
use function strtolower;

/**
 * What a template with a default (`@template T of Bound = Default`) stands for when a use of its class leaves it out
 * or a call of its function-like doesn't infer it: the default, with the earlier templates standing for what they are.
 *
 * @internal
 */
final class TemplateDefaults
{
    /**
     * The template slots (`class::template`) whose defaults are being filled in
     *
     * @var array<string, true>
     */
    private static array $filling = [];

    /**
     * A use of a class with a template for its keys and one for its values giving one argument that can't be a key
     * (`Collection<Tag>`) gives the value, as `array<Tag>` does: the key is left to its bound
     */
    public static function readTheOnlyArgumentAsTheValue(
        TGenericObject $type,
        ClassLikeStorage $storage,
        Codebase $codebase,
    ): TGenericObject {
        if (!$type->from_docblock || $type->getProjections() !== []) {
            return $type;
        }

        $type_params = self::readTheOnlyTypeArgumentAsTheValue($type->type_params, $storage, $codebase);

        return $type_params === null
            ? $type
            : $type->setTypeParams($type_params)->setProjections([0 => TypeArgumentProjection::Omitted]);
    }

    /**
     * The arguments written for a class with a template for its keys and one for its values (in a use or in
     * `@extends`), with the key left to its bound when the only type argument can't be a key, or null
     *
     * @param list<Union> $type_params
     * @return non-empty-list<Union>|null
     */
    public static function readTheOnlyTypeArgumentAsTheValue(
        array $type_params,
        ClassLikeStorage $storage,
        Codebase $codebase,
    ): ?array {
        if (PurityArguments::countTypeTemplates($storage) !== 2) {
            return null;
        }

        [$type_args, $purity_args] = PurityArguments::split($type_params);
        $template_types = $storage->template_types ?? [];
        $template_names = array_keys($template_types);

        if (count($type_args) !== 1
            || !isset($template_names[0], $template_names[1])
            || isset($storage->template_defaults[$template_names[1]])
        ) {
            return null;
        }

        $key_bound = reset($template_types[$template_names[0]]);
        $argument = self::withTemplatesAsTheirBounds(
            TypeExpander::expandUnion($codebase, $type_args[0], null, null, null),
        );

        if ($key_bound->isMixed()
            || !UnionTypeComparator::isContainedBy($codebase, $key_bound, Type::getArrayKey())
            // an argument that names what isn't known yet, as a constant of a class not populated yet, may be the key
            || array_any(
                $argument->getAtomicTypes(),
                static fn(Atomic $atomic): bool => $atomic instanceof TClassConstant
                    || $atomic instanceof TTypeAlias
                    || $atomic instanceof TKeyOf
                    || $atomic instanceof TValueOf,
            )
            // a type with a value in common with array-key (key-of<...>, scalar) may be the key
            || Type::intersectUnionTypes($argument, Type::getArrayKey(), $codebase) !== null
        ) {
            return null;
        }

        return [PurityArguments::getOmittedArgument($key_bound), $type_args[0], ...$purity_args];
    }

    /**
     * How many type arguments a use must give: the type templates up to the last one without a default
     *
     * @psalm-mutation-free
     */
    public static function getRequiredTypeTemplateCount(ClassLikeStorage $storage): int
    {
        $type_template_names = array_slice(
            array_keys($storage->template_types ?? []),
            0,
            PurityArguments::countTypeTemplates($storage),
        );

        for ($count = count($type_template_names); $count > 0; $count--) {
            if (!isset($storage->template_defaults[$type_template_names[$count - 1]])) {
                break;
            }
        }

        return $count;
    }

    /**
     * The type with each template replaced by its bound: a template may be a key where its bound may be
     *
     * @psalm-pure
     */
    private static function withTemplatesAsTheirBounds(Union $type): Union
    {
        for ($depth = 0; $depth < 8 && $type->hasTemplate(); $depth++) {
            $atomics = [];

            foreach ($type->getAtomicTypes() as $atomic) {
                if ($atomic instanceof TTemplateParam) {
                    $atomics = [...$atomics, ...array_values($atomic->as->getAtomicTypes())];
                } else {
                    $atomics[] = $atomic;
                }
            }

            $type = new Union($atomics);
        }

        return $type;
    }

    /**
     * The type arguments of a use giving only some of them (`Foo<A>`), plus the defaults of the trailing type templates
     * it leaves out, marked as written where the use is ($from_docblock). A use with no type arguments (`Foo`,
     * `Foo[pure]`) stands for the bounds and is left alone.
     *
     * @param list<Union> $type_params
     * @return ($type_params is non-empty-list ? non-empty-list<Union> : list<Union>)
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function fillTypeArguments(
        array $type_params,
        ClassLikeStorage $storage,
        ?Codebase $codebase,
        bool $from_docblock,
    ): array {
        if ($storage->template_defaults === [] || count($type_params) >= count($storage->template_types ?? [])) {
            return $type_params;
        }

        [$type_args, $purity_args] = PurityArguments::split($type_params);

        if ($type_args === []) {
            return $type_params;
        }

        $given = [];
        $i = 0;

        foreach ($storage->template_types ?? [] as $template_name => $type_map) {
            $defining_class = array_key_first($type_map);

            if ($i < count($type_args)) {
                $given[$template_name][$defining_class] = $type_args[$i++];

                continue;
            }

            if (!isset($storage->template_defaults[$template_name])
                || isset($storage->purity_templates[$template_name])
            ) {
                break;
            }

            $type_args[] = $given[$template_name][$defining_class] = self::resolve(
                $storage->template_defaults[$template_name],
                new TemplateResult([], $given),
                $codebase,
            )->setFromDocblock($from_docblock);
            $i++;
        }

        return [...$type_args, ...$purity_args];
    }

    /**
     * {@see self::fillTypeArguments()}, with each default expanded in the scope of its class (see
     * {@see self::fillTypeArgumentsWith()}).
     *
     * @param list<Union> $type_params
     * @return ($type_params is non-empty-list ? non-empty-list<Union> : list<Union>)
     * @psalm-impure
     */
    public static function fillAndExpandTypeArguments(
        array $type_params,
        ClassLikeStorage $storage,
        Codebase $codebase,
        bool $from_docblock,
    ): array {
        return self::fillTypeArgumentsWith(
            $type_params,
            $storage,
            $codebase,
            $from_docblock,
            static fn(Union $default): Union => TypeExpander::expandUnion(
                $codebase,
                $default,
                $storage->name,
                $storage->name,
                $storage->parent_class,
            ),
        );
    }

    /**
     * {@see self::fillTypeArguments()}, with $fill_default filling the generic types in each default. A default that
     * comes back to its own slot (`@template TNext = Node<T>`) leaves that slot and the later ones out of the generated
     * use, for readers to fill when they reach it, so that filling ends.
     *
     * @param list<Union> $type_params
     * @param Closure(Union): Union $fill_default
     * @return ($type_params is non-empty-list ? non-empty-list<Union> : list<Union>)
     * @psalm-impure
     */
    public static function fillTypeArgumentsWith(
        array $type_params,
        ClassLikeStorage $storage,
        ?Codebase $codebase,
        bool $from_docblock,
        Closure $fill_default,
    ): array {
        $filled_type_params = self::fillTypeArguments($type_params, $storage, $codebase, $from_docblock);

        if ($filled_type_params === $type_params) {
            return $type_params;
        }

        [$type_args, $purity_args] = PurityArguments::split($type_params);
        $given_count = count($type_args);
        $filled_type_args = PurityArguments::split($filled_type_params)[0];

        foreach (array_keys($storage->template_types ?? []) as $i => $template_name) {
            if ($i < $given_count) {
                continue;
            }

            if (!isset($filled_type_args[$i])
                || isset(self::$filling[strtolower($storage->name) . '::' . $template_name])
            ) {
                break;
            }

            $default = $filled_type_args[$i];
            $type_args[] = self::inSlot($storage, $template_name, static fn(): Union => $fill_default($default));
        }

        return [...$type_args, ...$purity_args];
    }

    /**
     * A resolved template default expanded in the scope of its class, with its slot marked as being filled meanwhile
     * ({@see self::fillTypeArgumentsWith()}).
     *
     * @psalm-impure
     */
    public static function expandDefault(
        Codebase $codebase,
        Union $default,
        ClassLikeStorage $storage,
        string $template_name,
    ): Union {
        return self::inSlot(
            $storage,
            $template_name,
            static fn(): Union => TypeExpander::expandUnion(
                $codebase,
                $default,
                $storage->name,
                $storage->name,
                $storage->parent_class,
            ),
        );
    }

    /**
     * @param Closure(): Union $fill
     * @psalm-impure
     */
    private static function inSlot(ClassLikeStorage $storage, string $template_name, Closure $fill): Union
    {
        $slot = strtolower($storage->name) . '::' . $template_name;
        self::$filling[$slot] = true;

        try {
            return $fill();
        } finally {
            unset(self::$filling[$slot]);
        }
    }

    /**
     * What the templates of a class are bound to by a use binding some by name (`@extends Foo<A>`) or none (a class
     * without `@extends`): their defaults and, with $others_to_bound, the others' bounds.
     *
     * @param array<string, Union> $given
     * @return array<string, Union>
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function bindOmitted(
        ClassLikeStorage $storage,
        array $given,
        bool $others_to_bound,
    ): array {
        $bound = [];

        foreach ($storage->template_types ?? [] as $template_name => $type_map) {
            $defining_class = array_key_first($type_map);

            if (!isset($given[$template_name])) {
                if (isset($storage->template_defaults[$template_name])) {
                    $given[$template_name] = self::resolve(
                        $storage->template_defaults[$template_name],
                        new TemplateResult([], $bound),
                        null,
                    );
                } elseif ($others_to_bound) {
                    $given[$template_name] = $type_map[$defining_class];
                } else {
                    continue;
                }
            }

            $bound[$template_name][$defining_class] = $given[$template_name];
        }

        return $given;
    }

    /**
     * Binds the templates the call left to their default ({@see self::isUninferred()}) in declaration order, the order
     * of $template_defaults, so each default sees those before it. Like a constraint fallback, a default is a
     * placeholder that reconciliation does not check.
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function bindUninferred(
        TemplateResult $template_result,
        FunctionLikeStorage $storage,
        Codebase $codebase,
    ): void {
        $template_types = $storage->template_types ?? [];

        foreach ($storage->template_defaults as $template_name => $default) {
            $defining_id = array_key_first($template_types[$template_name] ?? []);

            if ($defining_id === null || !self::isUninferred($template_result, $template_name, $defining_id)) {
                continue;
            }

            $template_result->lower_bounds[$template_name][$defining_id]
                = [self::createBound($default, $template_result, $template_types, $codebase)];
        }
    }

    /**
     * What a template left to its default is bound to: the default with the templates it uses replaced
     *
     * @param array<string, array<string, Union>> $template_types the templates of the call
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function createBound(
        Union $default,
        TemplateResult $template_result,
        array $template_types,
        Codebase $codebase,
    ): TemplateBound {
        // a template the call leaves unbound and without a default is `never` in the return type, so in the default
        $resolving_result = clone $template_result;

        foreach ($template_types as $name => $type_map) {
            foreach ($type_map as $defining_id => $_) {
                if (str_starts_with($defining_id, 'fn-')) {
                    $resolving_result->lower_bounds[$name][$defining_id] ??= [new TemplateBound(Type::getNever())];
                }
            }
        }

        $bound = new TemplateBound(self::resolve($default, $resolving_result, $codebase));
        $bound->from_constraint_fallback = true;
        $bound->default = $default;

        return $bound;
    }

    /**
     * Binds the templates the call left uninferred and without a default to their bound, when the bound uses templates
     * and the call inferred them all (`TKey of key-of<TArr>` with `TArr` taken from an argument or from the receiver).
     * The other uninferred templates keep their bound, or are `never` in the return type if no parameter given or
     * omitted stands for them.
     *
     * @psalm-impure
     */
    public static function bindUninferredToInferredBounds(
        TemplateResult $template_result,
        FunctionLikeStorage $storage,
        Codebase $codebase,
    ): void {
        $pending = [];

        foreach ($storage->template_types ?? [] as $template_name => $type_map) {
            $defining_id = array_key_first($type_map);

            if (isset($storage->template_defaults[$template_name])
                || !self::isUninferred($template_result, $template_name, $defining_id)
            ) {
                continue;
            }

            $collector = new TemplateTypeCollector(true, false);
            $collector->traverseArray($type_map[$defining_id]->getAtomicTypes());
            $used_templates = [];

            foreach ($collector->getTemplateTypes() as $used_template) {
                $used_templates[$used_template->param_name][$used_template->defining_class] = true;
            }

            if ($used_templates !== []) {
                $pending[$template_name] = [$defining_id, $type_map[$defining_id], $used_templates];
            }
        }

        // until no more is bound, as a bound may use a template bound here (`TKey of key-of<TMid>`, `TMid of TArr`)
        do {
            $bound_one = false;

            foreach ($pending as $template_name => [$defining_id, $bound, $used_templates]) {
                foreach ($used_templates as $used_template_name => $used_defining_ids) {
                    foreach ($used_defining_ids as $used_defining_id => $_) {
                        if (self::isUninferred($template_result, $used_template_name, $used_defining_id)) {
                            continue 3;
                        }
                    }
                }

                // expanded, as a bound using this template reads it (`TArr[TKey]` reads the keys of `key-of<TArr>`)
                $inferred_type = TypeExpander::expandUnion(
                    $codebase,
                    TemplateInferredTypeReplacer::replace($bound, $template_result, $codebase),
                    null,
                    null,
                    null,
                );

                unset($pending[$template_name]);

                // a bound that doesn't resolve (`TArr[TKey]` of an array that isn't a shape) is replaced by mixed
                if ($inferred_type->isMixed() && !$bound->isMixed()) {
                    continue;
                }

                $inferred_bound = new TemplateBound($inferred_type);
                $inferred_bound->from_constraint_fallback = true;

                $template_result->lower_bounds[$template_name][$defining_id] = [$inferred_bound];
                $bound_one = true;
            }
        } while ($bound_one && $pending !== []);
    }

    /**
     * The default with the templates it uses replaced by what they are bound to
     *
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public static function resolve(Union $default, TemplateResult $template_result, ?Codebase $codebase): Union
    {
        if ($template_result->lower_bounds === [] || self::getUsedTemplates($default) === []) {
            return $default;
        }

        return TemplateInferredTypeReplacer::replace($default, $template_result, $codebase);
    }

    /**
     * The templates a default uses, also through `key-of<T>`, `value-of<T>`, `properties-of<T>` and `T[K]`
     *
     * @return list<TTemplateParam>
     * @psalm-pure
     */
    public static function getUsedTemplates(Union $default): array
    {
        $collector = new TemplateTypeCollector(true);
        $collector->traverseArray($default->getAtomicTypes());

        return $collector->getTemplateTypes();
    }

    /**
     * Whether a type argument is the bound of its template with the templates of the class in it: what `Repository`
     * without type arguments is filled with for `T of Comparable<T>`. It is of the bound, whatever T is.
     *
     * @psalm-pure
     */
    public static function isLeftToBound(Union $type_argument, Union $bound): bool
    {
        return $type_argument->getId() === $bound->getId() && $bound->getTemplateTypes() !== [];
    }

    /**
     * Reports the defaults naming undefined classes, as for bounds, and those outside their template's bound, where
     * they are declared. Earlier templates stay templates there, so `@template U of T = T` is within its bound.
     *
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @param array<string, Union> $template_defaults
     * @param array<string, CodeLocation> $locations
     * @param array<string> $suppressed_issues
     */
    public static function checkBounds(
        StatementsSource $source,
        array $template_types,
        array $template_defaults,
        array $locations,
        ?string $self_class,
        ?string $parent_class,
        string $owner,
        array $suppressed_issues,
    ): void {
        $codebase = $source->getCodebase();

        foreach ($locations as $template_name => $location) {
            $bound = reset($template_types[$template_name]);
            $default = $template_defaults[$template_name] ?? null;

            if ($default === null
                || !$default->check($source, $location, $suppressed_issues, [], false)
                || $bound->isMixed()
            ) {
                continue;
            }

            $default = TypeExpander::expandUnion($codebase, $default, $self_class, $self_class, $parent_class);
            $bound = TypeExpander::expandUnion($codebase, $bound, $self_class, $self_class, $parent_class);

            // `T of Comparable<T>` is the bound of the default
            foreach ($bound->getTemplateTypes() as $bound_template) {
                if ($bound_template->param_name === $template_name
                    && isset($template_types[$template_name][$bound_template->defining_class])
                ) {
                    $bound = TemplateInferredTypeReplacer::replace(
                        $bound,
                        new TemplateResult([], [$template_name => [$bound_template->defining_class => $default]]),
                        $codebase,
                    );
                    break;
                }
            }

            if (!UnionTypeComparator::isContainedBy($codebase, $default, $bound)) {
                IssueBuffer::maybeAdd(
                    new InvalidDocblock(
                        'The default ' . $default->getId() . ' of template ' . $template_name
                            . ' is not within its bound ' . $bound->getId() . ' in docblock for ' . $owner,
                        $location,
                    ),
                    $suppressed_issues,
                );
            }
        }
    }

    /**
     * Parses the defaults of a declaration's templates in declaration order, with their locations and the issues
     * dropping the unusable ones: empty, invalid, or using a template of the declaration declared after it (which
     * rules out cycles). Purity templates take no type default, but a default may use them wherever they are declared.
     *
     * @param list<TemplateTag> $templates
     * @param array<string, array<string, Union>> $template_types the templates of the declaration
     * @param array<string, array<string, Union>> $scope_template_types the templates the defaults may use
     * @param array<string, true> $purity_templates
     * @param array<string, TypeAlias> $type_aliases
     * @return array{array<string, Union>, array<string, CodeLocation>, list<InvalidDocblock>}
     */
    public static function parseDefaults(
        array $templates,
        array $template_types,
        array $scope_template_types,
        array $purity_templates,
        Aliases $aliases,
        array $type_aliases,
        ?string $self_fqcln,
        ?string $parent_fqcln,
        CodeLocation $location,
        string $owner,
        TypeScanner $type_scanner,
    ): array {
        $defaults = [];
        $locations = [];
        $issues = [];
        $declared = [];

        foreach ($templates as $template) {
            $template_name = $template->name;
            $type_map = $template_types[$template_name] ?? null;

            if ($type_map === null) {
                continue;
            }

            $declared_before = $declared;
            $declared[$template_name] = true;

            if ($template->default === null || isset($purity_templates[$template_name])) {
                continue;
            }

            $default_location = $location->setCommentLine($template->line_number);
            $default = self::parseTagType(
                ['default', '='],
                $template_name,
                $template->default,
                $default_location,
                $owner,
                $aliases,
                $scope_template_types,
                $type_aliases,
                $self_fqcln,
                $parent_fqcln,
                $type_scanner,
            );

            if ($default instanceof InvalidDocblock) {
                $issues[] = $default;

                continue;
            }

            foreach (self::getUsedTemplates($default) as $used_template) {
                if ($used_template->defining_class === array_key_first($type_map)
                    && !isset($declared_before[$used_template->param_name])
                    && !isset($purity_templates[$used_template->param_name])
                ) {
                    $issues[] = new InvalidDocblock(
                        'The default of template ' . $template_name . ' uses template '
                            . $used_template->param_name . ', which is not declared before it, in docblock for '
                            . $owner,
                        $default_location,
                    );

                    continue 2;
                }
            }

            $defaults[$template_name] = $default;
            $locations[$template_name] = $default_location;
        }

        return [$defaults, $locations, $issues];
    }

    /**
     * Parses a type written in a template tag (a default, or a lower bound) and scans the classes it names, or gives
     * the issue of an empty or invalid one
     *
     * @param array{string, string} $what what the type is, and the keyword before it
     * @param array<string, array<string, Union>> $scope_template_types the templates the type may use
     * @param array<string, TypeAlias> $type_aliases
     */
    public static function parseTagType(
        array $what,
        string $template_name,
        string $type,
        CodeLocation $location,
        string $owner,
        Aliases $aliases,
        array $scope_template_types,
        array $type_aliases,
        ?string $self_fqcln,
        ?string $parent_fqcln,
        TypeScanner $type_scanner,
    ): Union|InvalidDocblock {
        if ($type === '') {
            return new InvalidDocblock(
                'Missing ' . $what[0] . ' after ' . $what[1] . ' for template ' . $template_name . ' in docblock for '
                    . $owner,
                $location,
            );
        }

        try {
            $parsed_type = TypeParser::parseTokens(
                TypeTokenizer::getFullyQualifiedTokens(
                    CommentAnalyzer::sanitizeDocblockType($type),
                    $aliases,
                    $scope_template_types,
                    $type_aliases,
                    $self_fqcln,
                    $parent_fqcln,
                ),
                null,
                $scope_template_types,
                $type_aliases,
            );
        } catch (TypeParseTreeException $e) {
            return new InvalidDocblock(
                'Invalid ' . $what[0] . ' of template ' . $template_name . ': ' . $e->getMessage() . ' in docblock for '
                    . $owner,
                $location,
            );
        }

        $parsed_type = FromDocblockSetter::markResources($parsed_type);

        $type_scanner->traverseArray($parsed_type->getAtomicTypes());

        return $parsed_type;
    }

    /**
     * Whether the arguments of a call or `new` leave a template unbound, or to its default: no upper bound, and no
     * lower bound but stand-ins for arguments saying nothing about it
     * ({@see TemplateBound::$from_template_free_argument}).
     *
     * @psalm-mutation-free
     */
    public static function isUninferred(
        TemplateResult $template_result,
        string $template_name,
        string $defining_id,
    ): bool {
        if (isset($template_result->upper_bounds[$template_name][$defining_id])) {
            return false;
        }

        foreach ($template_result->lower_bounds[$template_name][$defining_id] ?? [] as $lower_bound) {
            if (!$lower_bound->from_template_free_argument) {
                return false;
            }
        }

        return true;
    }

    /**
     * The type with the defaults left out of its generic types filled in at any depth, for the readers of stored types
     * that don't expand them.
     *
     * @psalm-impure
     */
    public static function fillNested(
        Union $type,
        ClassLikeStorageProvider $classlike_storage_provider,
        ?Codebase $codebase,
    ): Union {
        (new TemplateDefaultFiller($classlike_storage_provider, $codebase))->traverse($type);

        return $type;
    }

    /**
     * How many type arguments a use of the class must give, worded for MissingTemplateParam: "at least N" when
     * trailing templates with a default may be left out.
     *
     * @psalm-mutation-free
     */
    public static function getExpectedParamCount(ClassLikeStorage $storage): string
    {
        $param_count = PurityArguments::countTypeTemplates($storage);
        $required_param_count = $storage->getRequiredTemplateParamCount();

        return $required_param_count < $param_count
            ? 'at least ' . $required_param_count
            : (string) $param_count;
    }
}
