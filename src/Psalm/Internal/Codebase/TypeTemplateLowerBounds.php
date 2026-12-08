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
use Psalm\Internal\TypeVisitor\NamedObjectCollector;
use Psalm\Internal\TypeVisitor\TemplateTypeCollector;
use Psalm\Internal\TypeVisitor\TypeChecker;
use Psalm\Internal\TypeVisitor\TypeScanner;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\InvalidArgument;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\InvalidTemplateParam;
use Psalm\Issue\UndefinedConstant;
use Psalm\Issue\UndefinedDocblockClass;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTypeVariable;
use Psalm\Type\Union;
use ReflectionProperty;

use function array_key_first;
use function array_keys;
use function array_search;
use function in_array;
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
 * their declaration, without the invalid ones, and is rebuilt each time the codebase is populated.
 *
 * @internal
 */
final class TypeTemplateLowerBounds
{
    /**
     * The valid lower bounds, expanded
     *
     * @var array<string, array<string, Union>>
     */
    private array $bounds = [];

    /**
     * The issue of each invalid lower bound, reported where the analysis meets its declaration
     *
     * @var array<string, array<string, CodeIssue>>
     */
    private array $issues = [];

    /**
     * The valid lower bounds and the issues of the invalid ones of a function declared in several files (each
     * conditionally), by the file declaring it: the analysis of a file reads those of the declaration the file uses,
     * as Functions::getStorage() does
     *
     * @var array<string, array<string, array{0?: array<string, Union>, 1?: array<string, CodeIssue>}>>
     */
    private array $file_declarations = [];

    /**
     * The file declaring each function for the file analysed
     *
     * @var array<string, string>
     */
    private array $declaring_files = [];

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
     * Rebuilds the index from the storages once the codebase is populated, again after each population as what the
     * lower bounds name may have changed. Each lower bound is expanded in the scope of its declaration; an invalid one
     * is left out, and its issue kept for the analysis to report.
     */
    public function rebuild(): void
    {
        $this->bounds = [];
        $this->issues = [];
        $this->file_declarations = [];
        // each declaration with lower bounds: its storage, its name, the class (or trait) declaring it, the file
        // declaring it for a function declared in several files, and whether a stub declares it
        $declarations = [];

        foreach (ClassLikeStorageProvider::getAll() as $storage) {
            if ($storage->type_template_lower_bounds !== []) {
                $declarations[] = [$storage->name, $storage, $storage->name, $storage, null, $storage->stubbed];
            }

            foreach ($storage->methods as $method_name_lc => $method_storage) {
                if ($method_storage->type_template_lower_bounds !== []) {
                    $declarations[] = [
                        'fn-' . strtolower($storage->name) . '::' . $method_name_lc,
                        $method_storage,
                        $storage->name . '::' . $method_storage->cased_name,
                        $storage,
                        null,
                        $method_storage->stubbed,
                    ];
                }
            }
        }

        $stubbed_functions = $this->codebase->functions->getAllStubbedFunctions();
        $function_declarations = [];
        // how many files declare each function (conditionally), with lower bounds or not
        $declaration_counts = [];

        foreach (FileStorageProvider::getAll() as $file_path => $file_storage) {
            foreach ($file_storage->functions as $function_id => $function_storage) {
                $stub = $stubbed_functions[$function_id] ?? null;

                // a stub's declaration replaces the function's own
                if ($stub !== null && $stub !== $function_storage) {
                    continue;
                }

                $declaration_counts[$function_id] = ($declaration_counts[$function_id] ?? 0) + 1;

                if ($function_storage->type_template_lower_bounds !== []) {
                    $function_declarations[$function_id][$file_path] = [
                        $function_storage,
                        // a function of a file the analysis doesn't meet, as one of a stub, is not validated
                        !$this->codebase->config->isInProjectDirs($file_storage->file_path),
                    ];
                }
            }
        }

        foreach ($function_declarations as $function_id => $storages) {
            foreach ($storages as $file_path => [$function_storage, $stubbed]) {
                $declarations[] = [
                    'fn-' . $function_id,
                    $function_storage,
                    $function_storage->cased_name ?? $function_id,
                    null,
                    $declaration_counts[$function_id] > 1 ? $file_path : null,
                    $stubbed,
                ];
            }
        }

        // all the lower bounds first, as validating one compares it with the others; `static` stays for the called
        // class, `self` and `parent` in a trait for the class using it (see self::resolveFor())
        foreach ($declarations as [$defining_id, $storage, , $class_storage, $file_path]) {
            $self_class = $class_storage?->is_trait ? null : $class_storage?->name;

            foreach ($storage->type_template_lower_bounds as $template_name => $lower_bound) {
                $expanded = TypeExpander::expandUnion(
                    $this->codebase,
                    $lower_bound,
                    $self_class,
                    null,
                    $class_storage?->parent_class,
                );

                if ($file_path === null) {
                    $this->bounds[$defining_id][$template_name] = $expanded;
                } else {
                    $this->file_declarations[$defining_id][$file_path][0][$template_name] = $expanded;
                }
            }
        }

        foreach ($declarations as [$defining_id, $storage, $owner, $class_storage, $file_path, $stubbed]) {
            // a stub's lower bounds are kept as they are, as its upper bounds and defaults are
            if ($stubbed) {
                continue;
            }

            $self_class = $class_storage?->is_trait ? null : $class_storage?->name;
            $expand = fn(Union $type): Union => TypeExpander::expandUnion(
                $this->codebase,
                $type,
                $self_class,
                $self_class,
                $class_storage?->parent_class,
            );

            foreach ($storage->type_template_lower_bounds as $template_name => $lower_bound) {
                $upper_bound = $storage->template_types[$template_name][$defining_id] ?? null;
                $default = $storage->template_defaults[$template_name] ?? null;
                $issue = $upper_bound === null || $storage->location === null
                    ? null
                    : $this->getIssue(
                        $expand($lower_bound),
                        $expand($upper_bound),
                        $default === null ? null : $expand($default),
                        $class_storage,
                        !$storage instanceof ClassLikeStorage,
                        $template_name,
                        $owner,
                        $storage->location,
                    );

                if ($issue === null) {
                    continue;
                }

                if ($file_path === null) {
                    unset($this->bounds[$defining_id][$template_name]);
                    $this->issues[$defining_id][$template_name] = $issue;
                } else {
                    unset($this->file_declarations[$defining_id][$file_path][0][$template_name]);
                    $this->file_declarations[$defining_id][$file_path][1][$template_name] = $issue;
                }
            }
        }
    }

    /**
     * Selects the declarations of the functions the file uses, for its analysis
     *
     * @psalm-external-mutation-free
     */
    public function selectFile(FileStorage $file_storage): void
    {
        $this->declaring_files = $this->file_declarations === [] ? [] : $file_storage->declaring_function_ids;
    }

    /**
     * Reports the invalid lower bounds of a declaration the analysis meets
     *
     * @param array<string, non-empty-array<string, Union>> $template_types the templates of the declaration
     * @param array<string> $suppressed_issues
     */
    public function report(array $template_types, array $suppressed_issues): void
    {
        foreach ($template_types as $template_name => $type_map) {
            $defining_id = array_key_first($type_map);
            $issue = $this->issues[$defining_id][$template_name]
                ?? $this->getFileDeclaration($defining_id)[1][$template_name]
                ?? null;

            if ($issue !== null) {
                IssueBuffer::maybeAdd($issue, $suppressed_issues);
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
        return $this->bounds[$defining_id][$template_name]
            ?? $this->getFileDeclaration($defining_id)[0][$template_name]
            ?? null;
    }

    /**
     * The lower bounds and issues of the declaration the file analysed uses of a function declared in several files
     *
     * @return array{0?: array<string, Union>, 1?: array<string, CodeIssue>}
     * @psalm-mutation-free
     */
    private function getFileDeclaration(string $defining_id): array
    {
        if (!isset($this->file_declarations[$defining_id])) {
            return [];
        }

        $declaring_file = $this->declaring_files[substr($defining_id, 3)] ?? null;

        return $declaring_file === null ? [] : $this->file_declarations[$defining_id][$declaring_file] ?? [];
    }

    /**
     * @psalm-mutation-free
     */
    public function isEmpty(): bool
    {
        return $this->bounds === [] && $this->file_declarations === [];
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

            if (!$bound->from_constraint_fallback) {
                $argument_bounds[] = $bound;
            } elseif ($bound->from_default) {
                // the default contains the lower bound, as checked where it is declared
                $default_applies = true;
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
     * The lower bound a template of a call is declared with, if the template is one of a function-like
     *
     * @psalm-mutation-free
     */
    public static function getLowerBound(Codebase $codebase, string $defining_id, string $template_name): ?Union
    {
        return str_starts_with($defining_id, 'fn-')
            ? $codebase->type_template_lower_bounds->get($defining_id, $template_name)
            : null;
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
        if ($compared_type instanceof TNamedObject && $compared_type->is_static) {
            $class_name = $compared_type->value;
        } elseif (str_starts_with($defining_id, 'fn-') && MethodIdentifier::isValidMethodIdReference($defining_id)) {
            $class_name = MethodIdentifier::wrap(substr($defining_id, 3))->fq_class_name;
        } else {
            return $lower_bound;
        }

        if (!$codebase->classlike_storage_provider->has($class_name)) {
            return $lower_bound;
        }

        $class_storage = $codebase->classlike_storage_provider->get($class_name);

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
     * The template result with each template of the called function-like that has a lower bound bound as the call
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
                $lower_bound = self::getLowerBound($codebase, $defining_id, $template_name);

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

    /**
     * Returns the issue for an invalid lower bound, or null. A lower bound is invalid if it names an undefined class
     * at any depth (in a trait, `self`, `static` and `parent` stand for the class using it), if it names a class
     * template at a position its variance forbids, if a type argument in it is invalid as in any other type, or if it
     * is not within the upper bound or the default. The top level of the lower bound of a method template is a
     * covariant position; a class template nested deeper must be invariant.
     */
    private function getIssue(
        Union $lower_bound,
        Union $upper_bound,
        ?Union $default,
        ?ClassLikeStorage $class_storage,
        bool $is_method,
        string $template_name,
        string $owner,
        CodeLocation $location,
    ): ?CodeIssue {
        $named_objects = new NamedObjectCollector();
        $named_objects->traverse($lower_bound);

        foreach ($named_objects->getNamedObjects() as $named_object) {
            if (!($class_storage?->is_trait
                    && in_array(strtolower($named_object->value), ['self', 'static', 'parent'], true))
                && !$this->codebase->classlikes->classOrInterfaceOrEnumExists($named_object->value)
            ) {
                return new UndefinedDocblockClass(
                    'Docblock-defined class, interface or enum named ' . $named_object->value . ' does not exist',
                    $location,
                    $named_object->value,
                );
            }
        }

        foreach ($named_objects->getClassConstants() as $class_constant) {
            if (!str_contains($class_constant->const_name, '*')
                && $this->codebase->classlikes->classOrInterfaceOrEnumExists($class_constant->fq_classlike_name)
                && $this->codebase->classlikes->getClassConstantType(
                    $class_constant->fq_classlike_name,
                    $class_constant->const_name,
                    ReflectionProperty::IS_PRIVATE,
                ) === null
            ) {
                return new UndefinedConstant(
                    'Constant ' . $class_constant->fq_classlike_name . '::' . $class_constant->const_name
                        . ' is not defined',
                    $location,
                );
            }
        }

        // `key-of<E>` names E too
        $nested_templates = new TemplateTypeCollector(true);
        $used_templates = [];

        foreach ($lower_bound->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TTemplateParam) {
                $used_templates[] = [$atomic_type, TemplateVariance::Covariant];
            } else {
                $nested_templates->traverse($atomic_type);
            }
        }

        foreach ($nested_templates->getTemplateTypes() as $used_template) {
            $used_templates[] = [$used_template, TemplateVariance::Invariant];
        }

        $class_template_names = array_keys($class_storage->template_types ?? []);

        foreach ($used_templates as [$used_template, $allowed_variance]) {
            $offset = $is_method && $used_template->defining_class === $class_storage?->name
                ? array_search($used_template->param_name, $class_template_names, true)
                : false;
            $variance = $offset === false ? null : $class_storage?->getTemplateVariance($offset);

            if ($variance !== null && $variance !== TemplateVariance::Invariant && $variance !== $allowed_variance) {
                return new InvalidTemplateParam(
                    'Template param ' . $used_template->param_name . ' of ' . $used_template->defining_class
                        . ' is marked ' . strtolower($variance->name) . ' and cannot be used in the lower bound of'
                        . ' template ' . $template_name . ' of ' . $owner,
                    $location,
                );
            }
        }

        foreach ($named_objects->getNamedObjects() as $named_object) {
            $type_argument_issue = $named_object instanceof TGenericObject
                && $this->codebase->classlike_storage_provider->has($named_object->value)
                ? TypeChecker::getTypeArgumentIssues(
                    $this->codebase,
                    $named_object,
                    $this->codebase->classlike_storage_provider->get($named_object->value),
                    $location,
                )[0] ?? null
                : null;

            if ($type_argument_issue !== null) {
                return $type_argument_issue;
            }
        }

        if (!$upper_bound->isMixed() && !LowerBoundProof::isContainedBy($this->codebase, $lower_bound, $upper_bound)) {
            return new InvalidDocblock(
                'The lower bound ' . $lower_bound->getId() . ' of template ' . $template_name
                    . ' is not within its bound ' . $upper_bound->getId() . ' in docblock for ' . $owner,
                $location,
            );
        }

        if ($default !== null && !LowerBoundProof::isContainedBy($this->codebase, $lower_bound, $default)) {
            return new InvalidDocblock(
                'The default ' . $default->getId() . ' of template ' . $template_name
                    . ' is not a supertype of its lower bound ' . $lower_bound->getId() . ' in docblock for ' . $owner,
                $location,
            );
        }

        return null;
    }
}
