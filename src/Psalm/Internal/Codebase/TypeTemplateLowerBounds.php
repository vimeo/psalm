<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Type\Comparator\LowerBoundProof;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TemplateStandinTypeReplacer;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Internal\TypeVisitor\TypeScanner;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\InvalidDocblock;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;

use function array_key_first;
use function reset;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * The lower bounds of the type templates (`@template T super Cat`) of the codebase, keyed by
 * `TTemplateParam::$defining_class` (`fn-…` for a function-like) and the template name, so a comparison that meets a
 * template finds its lower bound wherever the template was declared. The storages hold the lower bounds as declared,
 * by the declaration that wins (a stub over the code it overrides). This index holds them expanded in the scope of
 * their declaration, and is rebuilt each time the codebase is populated.
 *
 * @internal
 */
final class TypeTemplateLowerBounds
{
    /**
     * @var array<string, array<string, Union>>
     */
    private array $bounds = [];

    /**
     * The lower bounds of the functions declared in several files (each conditionally), by function id and declaring
     * file: selectFile() puts those of the declaration a file uses in $bounds
     *
     * @var array<string, array<string, array<string, Union>>>
     */
    private array $bounds_by_file = [];

    /**
     * @psalm-mutation-free
     */
    public function __construct(private readonly Codebase $codebase)
    {
    }

    /**
     * Parses the lower bounds of a declaration's templates, and returns an issue for each one it drops: an empty or
     * invalid one, or one naming a template of the same declaration (`T super U`, `T super T`), which is not
     * supported. A template whose upper bound names a template of the same declaration can't have a lower bound
     * either. A lower bound may name the templates of the scope (a method's class).
     *
     * @param array<string, array{type: string, line_number: int}> $entries
     * @param array<string, non-empty-array<string, Union>> $template_types the templates of the declaration
     * @param array<string, array<string, Union>> $scope_template_types the templates the lower bounds may name
     * @param array<string, TypeAlias> $type_aliases
     * @return array{array<string, Union>, list<InvalidDocblock>}
     */
    public static function parse(
        array $entries,
        array $template_types,
        array $scope_template_types,
        Aliases $aliases,
        array $type_aliases,
        ?string $self_fqcln,
        ?string $parent_fqcln,
        CodeLocation $location,
        string $owner,
        TypeScanner $type_scanner,
    ): array {
        $lower_bounds = [];
        $issues = [];

        foreach ($entries as $template_name => $entry) {
            $type_map = $template_types[$template_name] ?? null;

            if ($type_map === null) {
                continue;
            }

            $entry_location = $location->setCommentLine($entry['line_number']);
            $lower_bound = TemplateDefaults::parseTagType(
                ['lower bound', 'super'],
                $template_name,
                $entry['type'],
                $entry_location,
                $owner,
                $aliases,
                $scope_template_types,
                $type_aliases,
                $self_fqcln,
                $parent_fqcln,
                $type_scanner,
            );

            if ($lower_bound instanceof InvalidDocblock) {
                $issues[] = $lower_bound;

                continue;
            }

            $defining_id = array_key_first($type_map);

            foreach ([$lower_bound, reset($type_map)] as $i => $bound) {
                foreach (TemplateDefaults::getUsedTemplates($bound) as $used_template) {
                    if ($used_template->defining_class === $defining_id) {
                        $issues[] = new InvalidDocblock(
                            ($i === 0
                                ? 'Lower bound of template ' . $template_name
                                : 'Upper bound of template ' . $template_name . ', which has a lower bound,')
                                . ' references template ' . $used_template->param_name
                                . ' of the same declaration, which is not supported, in docblock for ' . $owner,
                            $entry_location,
                        );

                        continue 3;
                    }
                }
            }

            $lower_bounds[$template_name] = $lower_bound->setFromDocblock();
        }

        return [$lower_bounds, $issues];
    }

    /**
     * Rebuilds the index from the storages, after each population as what the lower bounds name may have changed.
     * `static` stays for the called class, and `self` and `parent` of a trait for the class using it
     * ({@see self::resolveFor()}).
     */
    public function rebuild(): void
    {
        $this->bounds = [];
        $this->bounds_by_file = [];

        foreach (ClassLikeStorageProvider::getAll() as $storage) {
            if ($storage->type_template_lower_bounds !== []) {
                $this->bounds[$storage->name] = $this->expand($storage->type_template_lower_bounds, $storage);
            }

            foreach ($storage->methods as $method_name_lc => $method_storage) {
                if ($method_storage->type_template_lower_bounds !== []) {
                    $this->bounds['fn-' . strtolower($storage->name) . '::' . $method_name_lc]
                        = $this->expand($method_storage->type_template_lower_bounds, $storage);
                }
            }
        }

        $stubbed_functions = $this->codebase->functions->getAllStubbedFunctions();
        $declaration_counts = [];

        foreach (FileStorageProvider::getAll() as $file_path => $file_storage) {
            foreach ($file_storage->functions as $function_id => $function_storage) {
                // a stub's declaration replaces the function's own
                if (($stubbed_functions[$function_id] ?? $function_storage) !== $function_storage) {
                    continue;
                }

                $declaration_counts[$function_id] = ($declaration_counts[$function_id] ?? 0) + 1;

                if ($function_storage->type_template_lower_bounds !== []) {
                    $this->bounds_by_file[$function_id][$file_path]
                        = $this->expand($function_storage->type_template_lower_bounds, null);
                }
            }
        }

        foreach ($this->bounds_by_file as $function_id => $declarations) {
            if ($declaration_counts[$function_id] === 1) {
                $this->bounds['fn-' . $function_id] = reset($declarations);
                unset($this->bounds_by_file[$function_id]);
            }
        }
    }

    /**
     * @param non-empty-array<string, Union> $lower_bounds
     * @return non-empty-array<string, Union>
     */
    private function expand(array $lower_bounds, ?ClassLikeStorage $class_storage): array
    {
        foreach ($lower_bounds as $template_name => $lower_bound) {
            $lower_bounds[$template_name] = TypeExpander::expandUnion(
                $this->codebase,
                $lower_bound,
                $class_storage?->is_trait ? null : $class_storage?->name,
                null,
                $class_storage?->parent_class,
            );
        }

        return $lower_bounds;
    }

    /**
     * Selects the declarations the analysis of a file uses of the functions declared in several files, as
     * Functions::findStorage() does: those of the file, then those of the root file including it
     *
     * @psalm-external-mutation-free
     */
    public function selectFile(FileStorage $file_storage, FileStorage $root_file_storage): void
    {
        foreach ($this->bounds_by_file as $function_id => $declarations) {
            $declaring_file = isset($file_storage->functions[$function_id])
                ? strtolower($file_storage->file_path)
                : $root_file_storage->declaring_function_ids[$function_id] ?? '';

            $this->bounds['fn-' . $function_id] = $declarations[$declaring_file] ?? [];
        }
    }

    /**
     * Reports the lower bounds of a declaration that are no valid types, name a class template where its variance
     * forbids it, or are outside the upper bound or the default of their template
     *
     * @param array<string> $suppressed_issues
     */
    public static function check(
        StatementsSource $source,
        ClassLikeStorage|FunctionLikeStorage $storage,
        ?string $self_class,
        ?string $parent_class,
        string $owner,
        array $suppressed_issues,
    ): void {
        if ($storage->location === null) {
            return;
        }

        $codebase = $source->getCodebase();

        foreach ($storage->type_template_lower_bounds as $template_name => $lower_bound) {
            $type_checker = new TypeChecker(
                $source,
                $storage->location,
                $suppressed_issues,
                [],
                false,
                false,
                $storage instanceof MethodStorage ? TemplateVariance::Covariant : null,
            );

            if (!$type_checker->check($lower_bound)) {
                continue;
            }

            $limits = [
                'bound' => isset($storage->template_types[$template_name])
                    ? reset($storage->template_types[$template_name])
                    : null,
                'default' => $storage->template_defaults[$template_name] ?? null,
            ];
            $lower_bound = TypeExpander::expandUnion($codebase, $lower_bound, $self_class, $self_class, $parent_class);

            foreach ($limits as $kind => $limit) {
                if ($limit === null) {
                    continue;
                }

                $limit = TypeExpander::expandUnion($codebase, $limit, $self_class, $self_class, $parent_class);

                if (!LowerBoundProof::isContainedBy($codebase, $lower_bound, $limit)) {
                    IssueBuffer::maybeAdd(
                        new InvalidDocblock(
                            'The lower bound ' . $lower_bound->getId() . ' of template ' . $template_name
                                . ' is not within its ' . $kind . ' ' . $limit->getId() . ' in docblock for ' . $owner,
                            $storage->location,
                        ),
                        $suppressed_issues,
                    );

                    break;
                }
            }
        }
    }

    /**
     * The lower bound of the template, if it has one
     *
     * @psalm-mutation-free
     */
    public function get(string $defining_id, string $template_name): ?Union
    {
        return $this->bounds[$defining_id][$template_name] ?? null;
    }

    /**
     * The lower bound of a class template as a class with these bindings sees it: `static` in it is that class
     */
    public function getForClass(string $defining_class, string $template_name, ClassLikeStorage $class_storage): ?Union
    {
        $lower_bound = $this->get($defining_class, $template_name);

        return $lower_bound === null ? null : TypeExpander::expandUnion(
            $this->codebase,
            $lower_bound,
            $class_storage->name,
            $class_storage->name,
            $class_storage->parent_class,
            true,
            false,
            $class_storage->final,
        );
    }

    /**
     * @psalm-mutation-free
     */
    public function isEmpty(): bool
    {
        return $this->bounds === [] && $this->bounds_by_file === [];
    }

    /**
     * Hack's rule, how a call or `new` infers a template with a lower bound: the lower bound is one more type the
     * template takes, so the template is the join of the lower bound and what the arguments give it (`keep(1)` is
     * `1|Cat`), or the lower bound alone when they give nothing. The join keeps both unless one contains the other (an
     * int is no float, a `list<int>` no `list<float>`). The type an invariant argument pins the template to (`Box<T>`
     * given a `Box<int>`), and each type restricting it from above, must contain the lower bound instead: reported at
     * the call.
     *
     * @param list<TemplateBound> $bounds what the call gives the template
     * @param list<TemplateBound> $upper_bounds what restricts it from above
     * @return ?Union what the call infers for the template, null to leave it to its bounds: those of a pinned
     *     template, or its default when it applies
     */
    public static function infer(
        StatementsAnalyzer $statements_analyzer,
        Union $lower_bound,
        array $bounds,
        array $upper_bounds,
        bool $default_applies,
        string $template_name,
        CodeLocation $code_location,
        ?string $function_id,
    ): ?Union {
        foreach ($bounds as $bound) {
            if ($bound->equality_bound_classlike !== null) {
                $upper_bounds[] = $bound;
            }
        }

        foreach ($upper_bounds as $upper_bound) {
            if (!self::checkUpperBound(
                $statements_analyzer,
                $upper_bound->type,
                $template_name,
                $lower_bound,
                $code_location,
                $function_id,
            )) {
                return null;
            }
        }

        return self::bind($statements_analyzer->getCodebase(), $lower_bound, $bounds, $default_applies);
    }

    /**
     * What a call infers for a template with a lower bound by Hack's rule, without the checks of
     * {@see self::infer()}: the join of the lower bound and what the arguments give the template, else the lower
     * bound, else (null) the bounds the template is left to: the type an invariant argument pins it to, or its default
     * when it applies
     *
     * @param list<TemplateBound> $bounds what the call gives the template
     */
    public static function bind(Codebase $codebase, Union $lower_bound, array $bounds, bool $default_applies): ?Union
    {
        $argument_bounds = [];

        foreach ($bounds as $bound) {
            if ($bound->equality_bound_classlike !== null) {
                return null;
            }

            if ($bound->from_default) {
                // the default contains the lower bound, as checked where it is declared
                $default_applies = true;
            } elseif (!$bound->from_constraint_fallback || !$bound->from_template_free_argument) {
                // a bare `callable` given for a `callable(): T` may give any type the upper bound allows
                $argument_bounds[] = $bound;
            }
        }

        if ($argument_bounds === []) {
            return $default_applies ? null : $lower_bound;
        }

        return self::join(
            $codebase,
            TemplateStandinTypeReplacer::getMostSpecificTypeFromBounds($argument_bounds, $codebase),
            $lower_bound,
        );
    }

    /**
     * The lower bound as a call of a method sees it: `static` is the called class, and `self` and `parent` of a trait
     * are those of the class using it
     */
    public static function resolveFor(Codebase $codebase, Union $lower_bound, ?string $method_id): Union
    {
        if ($method_id === null || !str_contains($method_id, '::')) {
            return $lower_bound;
        }

        $method_id = MethodIdentifier::wrap($method_id);
        $appearing_method_id = $codebase->methods->getAppearingMethodId($method_id) ?? $method_id;

        if (!$codebase->classlike_storage_provider->has($method_id->fq_class_name)
            || !$codebase->classlike_storage_provider->has($appearing_method_id->fq_class_name)
        ) {
            return $lower_bound;
        }

        $self_storage = $codebase->classlike_storage_provider->get($appearing_method_id->fq_class_name);

        return TypeExpander::expandUnion(
            $codebase,
            $lower_bound,
            $self_storage->name,
            $codebase->classlike_storage_provider->get($method_id->fq_class_name)->name,
            $self_storage->parent_class,
        );
    }

    /**
     * The lower bound of a template of a method as the method's body sees it: `static` is the class of `$this`, and
     * `self` and `parent` of a trait are those of the class using it. The class is that of a `$this` compared with
     * it, else the class declaring the method.
     */
    public static function resolveInBody(
        Codebase $codebase,
        Union $lower_bound,
        string $defining_id,
        Atomic $compared_type,
    ): Union {
        if (!str_starts_with($defining_id, 'fn-')) {
            $class_name = $defining_id;
        } elseif (MethodIdentifier::isValidMethodIdReference($defining_id)) {
            $class_name = MethodIdentifier::wrap(substr($defining_id, 3))->fq_class_name;
        } else {
            return $lower_bound;
        }

        if (!$codebase->classlike_storage_provider->has($class_name)) {
            return $lower_bound;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class_name);

        // another class may type an object `static` too, which only a trait can't tell from the class using it
        if ($compared_type instanceof TNamedObject
            && $compared_type->is_static
            && $codebase->classlike_storage_provider->has($compared_type->value)
        ) {
            $compared_storage = $codebase->classlike_storage_provider->get($compared_type->value);

            if ($class_storage->is_trait
                || isset($compared_storage->parent_classes[strtolower($class_storage->name)])
            ) {
                $class_storage = $compared_storage;
            }
        }

        return $class_storage->is_trait ? $lower_bound : TypeExpander::expandUnion(
            $codebase,
            $lower_bound,
            $class_storage->name,
            $class_storage->name,
            $class_storage->parent_class,
            true,
            false,
            $class_storage->final,
        );
    }

    /**
     * The join of what the arguments give a template and its lower bound: both, unless one contains the other
     */
    public static function join(Codebase $codebase, Union $inferred, Union $lower_bound): Union
    {
        if (LowerBoundProof::isContainedBy($codebase, $inferred, $lower_bound)) {
            return $lower_bound;
        }

        if (LowerBoundProof::isContainedBy($codebase, $lower_bound, $inferred)) {
            return $inferred;
        }

        return Type::combineUnionTypes($inferred, $lower_bound, $codebase);
    }

    /**
     * The template result with each template the call infers that has a lower bound bound as the call
     * infers it from the arguments so far ({@see self::bind()}), for the types the arguments get from the call before
     * it is checked: those they are checked against, a closure's parameters, and what a by-reference parameter is
     * left as. The template result is returned unchanged when no template has a lower bound.
     *
     * @param bool $with_unbound whether a template the arguments gave nothing yet takes its lower bound, as for what a
     *     by-reference parameter is left as; else it stands for its bound, which a closure's parameter or what
     *     the argument passes restricts
     */
    public static function withLowerBounds(
        Codebase $codebase,
        TemplateResult $template_result,
        ?string $method_id,
        bool $with_unbound = false,
    ): TemplateResult {
        if ($codebase->type_template_lower_bounds->isEmpty()) {
            return $template_result;
        }

        $joined = null;

        foreach ($template_result->template_types as $template_name => $type_map) {
            foreach ($type_map as $defining_id => $_) {
                $lower_bound = $codebase->type_template_lower_bounds->get($defining_id, $template_name);

                if ($lower_bound === null
                    || (!$with_unbound && !isset($template_result->lower_bounds[$template_name][$defining_id]))
                ) {
                    continue;
                }

                $type = self::bind(
                    $codebase,
                    TemplateInferredTypeReplacer::replace(
                        self::resolveFor($codebase, $lower_bound, $method_id),
                        $template_result,
                        $codebase,
                    ),
                    $template_result->lower_bounds[$template_name][$defining_id] ?? [],
                    false,
                );

                if ($type !== null) {
                    $joined ??= clone $template_result;
                    $joined->lower_bounds[$template_name][$defining_id] = [new TemplateBound($type)];
                }
            }
        }

        return $joined ?? $template_result;
    }

    /**
     * A type restricting a template from above must contain its lower bound. If the upper bound is a type variable (a
     * `Box` created without type arguments), the lower bound is added to its lower bounds: the callee may write such a
     * value to it.
     */
    private static function checkUpperBound(
        StatementsAnalyzer $statements_analyzer,
        Union $upper_bound,
        string $template_name,
        Union $lower_bound,
        CodeLocation $code_location,
        ?string $function_id,
    ): bool {
        $type_variable_bounds = [];

        foreach ($upper_bound->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTypeVariable) {
                $type_variable_bounds[] = [$atomic_type->name, new TemplateBound($lower_bound)];
            }
        }

        if ($type_variable_bounds !== []) {
            $statements_analyzer->type_variable_tracker->addBounds(
                $type_variable_bounds,
                [],
                $code_location,
                $statements_analyzer->getSuppressedIssues(),
            );

            return true;
        }

        if (LowerBoundProof::isContainedBy($statements_analyzer->getCodebase(), $lower_bound, $upper_bound)) {
            return true;
        }

        IssueBuffer::maybeAdd(
            new InvalidArgument(
                'Incompatible types found for ' . $template_name . ' (' . $upper_bound->getId()
                    . ' does not contain its lower bound ' . $lower_bound->getId() . ')',
                $code_location,
                $function_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );

        return false;
    }
}
