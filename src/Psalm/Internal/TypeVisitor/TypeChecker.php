<?php

declare(strict_types=1);

namespace Psalm\Internal\TypeVisitor;

use InvalidArgumentException;
use Override;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Context;
use Psalm\Exception\CircularReferenceException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\ClassLikeNameOptions;
use Psalm\Internal\Analyzer\ExperimentalCodeUse;
use Psalm\Internal\Analyzer\MethodAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\PurityArguments;
use Psalm\Internal\Type\TemplateBound;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateInferredTypeReplacer;
use Psalm\Internal\Type\TemplateResult;
use Psalm\Internal\Type\TypeAlias\ClassTypeAlias;
use Psalm\Internal\Type\TypeArgumentProjection;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Internal\Type\TypeParser;
use Psalm\Issue\DeprecatedClass;
use Psalm\Issue\DeprecatedInterface;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\InvalidTemplateParam;
use Psalm\Issue\MissingTemplateParam;
use Psalm\Issue\ReservedWord;
use Psalm\Issue\TooManyTemplateParams;
use Psalm\Issue\UndefinedConstant;
use Psalm\IssueBuffer;
use Psalm\StatementsSource;
use Psalm\Storage\Capabilities;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\TemplateVariance;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TCallable;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TClosure;
use Psalm\Type\Atomic\TGenericObject;
use Psalm\Type\Atomic\TGlobalConstant;
use Psalm\Type\Atomic\TIndexedAccess;
use Psalm\Type\Atomic\TIntMask;
use Psalm\Type\Atomic\TIntersection;
use Psalm\Type\Atomic\TKeyOf;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TResource;
use Psalm\Type\Atomic\TShapeWithConstantKeys;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Atomic\TTypeAlias;
use Psalm\Type\Atomic\TValueOf;
use Psalm\Type\MutableUnion;
use Psalm\Type\TypeNode;
use Psalm\Type\TypeVisitor;
use Psalm\Type\Union;
use ReflectionProperty;

use function array_any;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_search;
use function array_slice;
use function array_values;
use function count;
use function explode;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function strtolower;

/**
 * @internal
 */
final class TypeChecker extends TypeVisitor
{
    private bool $has_errors = false;

    /**
     * Whether the result of the check holds wherever the type is: not when the type names a class (the check records
     * where it is used, and a deprecated class isn't reported in itself), holds a template with a variance, or is
     * expanded with the class it is in (`self` in a trait is each class using it)
     */
    private bool $context_free = true;

    /**
     * The types this checker marked as checked, by object id, for check() to unmark when the result can't be kept,
     * with the positions each was in: a type it meets again in another position (the bound of a method's template,
     * one type for all its occurrences) is checked again
     *
     * @var array<int, array{Atomic|Union|MutableUnion, ?TemplateVariance, ?TemplateVariance}>
     */
    private array $checked_types = [];

    /**
     * The names that are constants, by object id: those of a union, as e.g. a `class-string` or an intersection only
     * holds classes
     *
     * @var array<int, true>
     */
    private array $constants = [];

    /**
     * In the bound of a method's template, the position a contravariant template is checked in: Hack checks the
     * bound (`@template U of T`) as an input position of the method, wherever the method's template is used.
     * A covariant template is still checked where the method's template is used, as it always was
     */
    private ?TemplateVariance $bound_position = null;

    /**
     * The templates whose bound is being checked: a template named inside its own bound
     * (`Q of Model<Q>`) is declared there without the bound it is declared with
     *
     * @var array<string, TTemplateParam>
     */
    private array $templates_in_their_bound = [];

    /**
     * @param array<string>    $suppressed_issues
     * @param array<string, bool> $phantom_classes
     * @param ?TemplateVariance $position the variance a template must have to be where the type is: covariant for
     *                                    an output position (a method's return type, a property only the class
     *                                    writes), contravariant for an input one (a method's parameter), invariant
     *                                    for one that is both (a writable property). Null where templates are not
     *                                    checked (a constructor's parameters, a private property, what isn't the
     *                                    signature of a member)
     * @param bool $only_contravariant whether only contravariant templates are checked: a covariant one may be in
     *                                 a property's type, and was never checked in `@param-out`, by-ref output and
     *                                 assertion types
     * @param bool $from_overridden_method whether the type is one a method takes from the method it overrides,
     *                                     where its templates are checked
     * @psalm-mutation-free
     */
    public function __construct(
        private readonly StatementsSource $source,
        private readonly CodeLocation $code_location,
        private readonly array $suppressed_issues,
        private readonly array $phantom_classes = [],
        private readonly bool $inferred = true,
        private readonly bool $inherited = false,
        private ?TemplateVariance $position = null,
        private readonly ?Context $context = null,
        private readonly bool $only_contravariant = false,
        private readonly bool $from_overridden_method = false,
    ) {
    }

    /**
     * What the declaration of the type suppresses, and what the class or file it is in does
     *
     * @return array<string>
     */
    private function getSuppressedIssues(): array
    {
        return $this->suppressed_issues + $this->source->getSuppressedIssues();
    }

    /**
     * Reports the defaults of the templates a callable declares that are outside their bounds, as for `@template`
     */
    private function checkCallableTemplateDefaults(TCallable|TClosure $callable): void
    {
        foreach ($callable->templates ?? [] as $template) {
            if ($template->default === null
                || $template->as->isMixed()
                || UnionTypeComparator::isContainedBy($this->source->getCodebase(), $template->default, $template->as)
            ) {
                continue;
            }

            IssueBuffer::maybeAdd(
                new InvalidDocblock(
                    // the bound and default may use the templates before, which only the callable names
                    'A default of ' . $callable->getId() . ' is not within the bound of its template',
                    $this->code_location,
                ),
                $this->getSuppressedIssues(),
            );
        }
    }

    /**
     * @return self::STOP_TRAVERSAL|self::DONT_TRAVERSE_CHILDREN|null
     */
    #[Override]
    protected function enterNode(TypeNode $type): ?int
    {
        if (!$type instanceof Atomic && !$type instanceof Union && !$type instanceof MutableUnion) {
            return null;
        }

        if ($type->checked
            && (!array_key_exists($id = spl_object_id($type), $this->checked_types)
                || $this->checked_types[$id] === [$type, $this->position, $this->bound_position])
        ) {
            return self::DONT_TRAVERSE_CHILDREN;
        }

        if (($type instanceof TCallable || $type instanceof TClosure) && $type->templates !== null) {
            $this->checkCallableTemplateDefaults($type);
        }

        if (!$type instanceof Atomic) {
            foreach ($type->getAtomicTypes() as $atomic_type) {
                if ($atomic_type instanceof TNamedObject
                    && (ConstFetchAnalyzer::getDocblockConstant($this->source->getCodebase(), $atomic_type) !== null
                        || TypeExpander::getTypesOfDocblockName($this->source->getCodebase(), $atomic_type) !== null)
                ) {
                    $this->constants[spl_object_id($atomic_type)] = true;
                }
            }
        } elseif ($type instanceof TNamedObject) {
            $param_variances = $this->checkNamedObject($type);

            if ($type instanceof TGenericObject && $param_variances !== null) {
                // each type param is checked with its own variance, and the siblings with the outer one
                $outer_position = $this->position;
                $outer_bound_position = $this->bound_position;

                foreach ($type->extra_types as $extra_type) {
                    $this->traverse($extra_type);
                }

                foreach ($type->type_params as $i => $type_param) {
                    // what a `*` holds is the bound of its template, checked where the template is declared
                    if ($type->getProjection($i) === TypeArgumentProjection::Star) {
                        continue;
                    }

                    $this->position = $this->getTypeParamPosition($outer_position, $param_variances[$i]);
                    $this->bound_position = $outer_bound_position === null
                        ? null
                        : $this->getTypeParamPosition($outer_bound_position, $param_variances[$i]);
                    $this->traverse($type_param);
                }

                $this->position = $outer_position;
                $this->bound_position = $outer_bound_position;

                $this->markChecked($type);

                return self::DONT_TRAVERSE_CHILDREN;
            }
        } elseif ($type instanceof TClassConstant) {
            $this->checkScalarClassConstant($type);
        } elseif ($type instanceof TGlobalConstant) {
            $this->checkGlobalConstant($type);
        } elseif ($type instanceof TIntMask) {
            $this->checkIntMaskConstants($type);
        } elseif ($type instanceof TShapeWithConstantKeys) {
            $this->checkShapeConstantKeys($type);

            // its values are checked in the shape it expands to
            return self::DONT_TRAVERSE_CHILDREN;
        } elseif ($type instanceof TTemplateParam) {
            $this->checkTemplateParam($type);

            $this->markChecked($type);

            foreach ($type->extra_types as $extra_type) {
                $this->traverse($extra_type);
            }

            $this->traverseTemplateBound($type->as, $type);

            return self::DONT_TRAVERSE_CHILDREN;
        } elseif ($type instanceof TTemplateParamClass) {
            $this->checkTemplateParam($type);

            if ($type->as_type !== null) {
                $this->markChecked($type);

                $this->traverseTemplateBound($type->as_type, new TTemplateParam(
                    $type->param_name,
                    new Union([$type->as_type]),
                    $type->defining_class,
                ));

                return self::DONT_TRAVERSE_CHILDREN;
            }
        } elseif ($type instanceof TResource) {
            $this->checkResource($type);
        } elseif ($type instanceof TIntersection) {
            $this->checkIntersection($type);
        } elseif ($type instanceof TIndexedAccess) {
            $this->checkIndexedAccess($type);
        } elseif ($type instanceof TKeyOf || $type instanceof TValueOf) {
            $this->checkKeyOrValueOfAlias($type);
        } elseif ($type instanceof TTypeAlias && $type->type_params !== []) {
            $this->checkTypeAliasParams($type);
        }

        $this->markChecked($type);

        return null;
    }

    /**
     * Checks the bound of a template, where $template stands for itself
     *
     * @psalm-external-mutation-free
     */
    private function traverseTemplateBound(Union|TNamedObject $bound, TTemplateParam $template): void
    {
        $outer_bound_position = $this->bound_position;
        $outer_templates = $this->templates_in_their_bound;

        if (str_starts_with($template->defining_class, 'fn-')) {
            $this->bound_position = TemplateVariance::Contravariant;
        }

        // what the type intersects the template with is not in the bound
        $this->templates_in_their_bound[$template->param_name . ':' . $template->defining_class]
            = $template->setIntersectionTypes([]);

        $this->traverse($bound);

        $this->templates_in_their_bound = $outer_templates;
        $this->bound_position = $outer_bound_position;
    }

    /**
     * @psalm-external-mutation-free
     */
    #[Override]
    public function traverse(TypeNode $node): bool
    {
        if (!$node instanceof FunctionLikeParameter) {
            return parent::traverse($node);
        }

        // a callable's parameter types are in the opposite position
        $outer_position = $this->position;
        $outer_bound_position = $this->bound_position;
        $this->position = self::getOppositePosition($outer_position);
        $this->bound_position = self::getOppositePosition($outer_bound_position);

        $result = parent::traverse($node);

        $this->position = $outer_position;
        $this->bound_position = $outer_bound_position;

        return $result;
    }

    /**
     * Variance composes: a covariant type param is in the position of the type, a contravariant one in the
     * opposite position, and an invariant one in both an input and an output position. In a method's signature
     * that holds wherever the type is.
     *
     * @psalm-capabilities read-props
     */
    private function getTypeParamPosition(
        ?TemplateVariance $outer_position,
        TemplateVariance $variance,
    ): ?TemplateVariance {
        return match ($variance) {
            TemplateVariance::Covariant => $outer_position,
            TemplateVariance::Contravariant => self::getOppositePosition($outer_position),
            TemplateVariance::Invariant => $outer_position !== null
                || ($this->source instanceof MethodAnalyzer
                    && $this->source->getMethodName() !== '__construct'
                    && !$this->from_overridden_method)
                    ? TemplateVariance::Invariant
                    : null,
        };
    }

    /**
     * @psalm-pure
     */
    private static function getOppositePosition(?TemplateVariance $position): ?TemplateVariance
    {
        return match ($position) {
            TemplateVariance::Covariant => TemplateVariance::Contravariant,
            TemplateVariance::Contravariant => TemplateVariance::Covariant,
            default => $position,
        };
    }

    /**
     * Checks the type, and marks it and the types in it as checked only if that raised no issue (a suppressed one
     * included) and holds wherever the type is, so that checking it again elsewhere reports the same issues
     *
     * @return bool whether the type has no errors
     * @psalm-external-mutation-free
     */
    public function check(Union|MutableUnion|Atomic $type): bool
    {
        $issue_count = IssueBuffer::getAcceptedIssueCount();

        $this->traverse($type);

        if ($this->context_free && IssueBuffer::getAcceptedIssueCount() === $issue_count) {
            return true;
        }

        foreach ($this->checked_types as [$checked_type]) {
            /** @psalm-suppress InaccessibleProperty, ImpurePropertyAssignment `checked` only memoises the check */
            $checked_type->checked = false;
        }

        return !$this->has_errors;
    }

    private function markChecked(Atomic|Union|MutableUnion $type): void
    {
        // in server mode, the types outlive the analysis of the file: the classes in them can be deleted, and each
        // analysis records their references
        if ($this->source->getCodebase()->server_mode) {
            return;
        }

        /** @psalm-suppress InaccessibleProperty Doesn't affect anything else */
        $type->checked = true;
        $this->checked_types[spl_object_id($type)] = [$type, $this->position, $this->bound_position];
    }

    /**
     * @return list<TemplateVariance>|null the variance of each type param of a generic object, null if its type
     *                                     params weren't checked
     */
    private function checkNamedObject(TNamedObject $atomic): ?array
    {
        $this->context_free = false;

        $codebase = $this->source->getCodebase();

        if ($this->code_location instanceof DocblockTypeLocation
            && $codebase->store_node_types
            && $atomic->offset_start !== null
            && $atomic->offset_end !== null
        ) {
            $codebase->analyzer->addOffsetReference(
                $this->source->getFilePath(),
                $this->code_location->raw_file_start + $atomic->offset_start,
                $this->code_location->raw_file_start + $atomic->offset_end,
                $atomic->value,
            );
        }

        if ($this->context?->calling_method_id !== null
            && $atomic->text !== null
        ) {
            $codebase->addReferenceToClass(
                strtolower($atomic->value),
                $this->code_location,
                $this->context,
            );
            // the type was written using an import alias: re-analyse if the import changes
            $codebase->addReferenceToUseAlias(
                explode('\\', $atomic->text, 2)[0],
                $this->source->getFilePath(),
                $this->context,
            );
        }

        if (isset($this->constants[spl_object_id($atomic)])) {
            return null;
        }

        if (!isset($this->phantom_classes[strtolower($atomic->value)])) {
            if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
                $this->source,
                $atomic->value,
                $this->code_location,
                $this->context,
                $this->getSuppressedIssues(),
                new ClassLikeNameOptions($this->inferred, false, true, true, $atomic->from_docblock),
            ) === false) {
                $this->has_errors = true;
                return null;
            }
        }

        $fq_class_name = $atomic->value;

        if (!$this->inherited && $atomic->text !== null && $atomic->text !== '') {
            $written_name = Type::getFQCLNFromString($atomic->text, $this->source->getAliases());

            // a type inherited from another file may be written there with a name that means another class here
            if ($codebase->classlikes->isDeprecatedAlias($written_name)
                && $codebase->classlikes->getUnAliasedName($written_name)
                    === $codebase->classlikes->getUnAliasedName($atomic->value)
            ) {
                $fq_class_name = $written_name;
            }
        }

        $fq_class_name_lc = strtolower($fq_class_name);

        if (!$this->inherited
            && $codebase->classlike_storage_provider->has($fq_class_name_lc)
            && $this->source->getFQCLN() !== $fq_class_name
            // a method of a trait is checked as a method of the class that uses it
            && $this->context?->self !== $fq_class_name
        ) {
            $class_storage = $codebase->classlike_storage_provider->get($fq_class_name_lc);

            if ($class_storage->deprecated) {
                if ($class_storage->is_interface) {
                    IssueBuffer::maybeAdd(
                        new DeprecatedInterface(
                            'Interface ' . $fq_class_name . ' is marked as deprecated',
                            $this->code_location,
                            $fq_class_name,
                        ),
                        $this->getSuppressedIssues(),
                    );
                } else {
                    IssueBuffer::maybeAdd(
                        new DeprecatedClass(
                            'Class ' . $fq_class_name . ' is marked as deprecated',
                            $this->code_location,
                            $fq_class_name,
                        ),
                        $this->getSuppressedIssues(),
                    );
                }
            }

            ExperimentalCodeUse::checkClass(
                $this->source,
                $this->context?->self,
                $class_storage,
                $this->code_location,
                $this->getSuppressedIssues(),
            );
        }

        if ($atomic instanceof TGenericObject) {
            return $this->checkGenericParams($atomic);
        }

        return null;
    }

    /**
     * Reports type arguments that a `@psalm-type Name<T of bound> = ...` has no template for, or that are not within
     * the bound of their template, as for the templates of a class
     */
    private function checkTypeAliasParams(TTypeAlias $atomic): void
    {
        $codebase = $this->source->getCodebase();
        $atomic = TypeExpander::getDeclaredAlias($codebase, $atomic);
        $declaring_class = $codebase->classlikes->getUnAliasedName($atomic->declaring_fq_classlike_name);

        if (!$codebase->classlike_storage_provider->has($declaring_class)) {
            return;
        }

        $declaring_storage = $codebase->classlike_storage_provider->get($declaring_class);
        $type_alias = $declaring_storage->type_aliases[$atomic->alias_name] ?? null;

        // still an import: classes import it from each other, which is reported on the import
        if ($type_alias === null || $type_alias->import !== null) {
            return;
        }

        if (count($atomic->type_params) > count($type_alias->template_params)) {
            IssueBuffer::maybeAdd(
                new TooManyTemplateParams(
                    'Type alias ' . $atomic->alias_name . ' has too many template params, expecting '
                        . count($type_alias->template_params),
                    $this->code_location,
                ),
                $this->getSuppressedIssues(),
            );

            return;
        }

        $defining_class = ClassTypeAlias::getTemplateDefiningClass($declaring_storage->name, $atomic->alias_name);
        [$fq_class_name, $is_final] = $this->getStaticClass();
        $given_types = [];
        $i = 0;

        // a bound may use the templates before it
        foreach ($type_alias->template_params as $template_param => $bound) {
            $type_param = $atomic->type_params[$i++] ?? null;

            if ($type_param === null) {
                break;
            }

            $bound = TemplateInferredTypeReplacer::replace($bound, new TemplateResult([], $given_types), $codebase);
            $expanded_type_param = TypeExpander::expandUnion(
                $codebase,
                $type_param,
                $declaring_storage->name,
                $fq_class_name,
                null,
                final: $is_final,
            );
            $given_types[$template_param] = [$defining_class => $expanded_type_param];

            if (!UnionTypeComparator::isContainedBy(
                $codebase,
                $expanded_type_param,
                TypeExpander::expandUnion(
                    $codebase,
                    $bound,
                    $declaring_storage->name,
                    $fq_class_name,
                    null,
                    final: $is_final,
                ),
            )) {
                IssueBuffer::maybeAdd(
                    new InvalidTemplateParam(
                        'Template param ' . $template_param . ' of type alias ' . $atomic->alias_name
                            . ' expects type ' . $bound->getId() . ', type ' . $type_param->getId() . ' given',
                        $this->code_location,
                    ),
                    $this->getSuppressedIssues(),
                );
            }
        }
    }

    /**
     * The class that `static` stands for in the checked type, and whether it is final, so that `static` is that class
     *
     * @return array{?string, bool}
     */
    private function getStaticClass(): array
    {
        $fq_class_name = $this->source->getFQCLN();

        return [
            $fq_class_name,
            $fq_class_name !== null
                && $this->source->getCodebase()->classlikes->getStorageFor($fq_class_name)?->final === true,
        ];
    }

    /**
     * @return list<TemplateVariance>|null the variance of each type param, null for an unknown class
     */
    private function checkGenericParams(TGenericObject $atomic): ?array
    {
        $codebase = $this->source->getCodebase();

        try {
            $class_storage = $codebase->classlike_storage_provider->get(strtolower($atomic->value));
        } catch (InvalidArgumentException) {
            return null;
        }

        $expected_type_params = $class_storage->template_types ?: [];

        // an argument left to its bound is not written: a class without any (`Foo`) gives none of them
        $omitted_count = count(array_filter(
            $atomic->getProjections(),
            static fn(TypeArgumentProjection $projection): bool => $projection === TypeArgumentProjection::Omitted,
        ));
        $template_param_count = count($atomic->type_params) - $omitted_count;
        [$type_args, $purity_args] = PurityArguments::split($atomic->type_params);
        $type_template_count = PurityArguments::countTypeTemplates($class_storage);
        $purity_template_count = count($expected_type_params) - $type_template_count;

        // trailing templates with a default need not be given, and a purity argument is not a type argument
        if (count($type_args) > $omitted_count
            && ($class_storage->getRequiredTemplateParamCount() > $template_param_count
                || TemplateDefaults::getRequiredTypeTemplateCount($class_storage) > count($type_args) - $omitted_count)
        ) {
            IssueBuffer::maybeAdd(
                new MissingTemplateParam(
                    $atomic->value . ' has missing template params, expecting '
                        . TemplateDefaults::getExpectedParamCount($class_storage),
                    $this->code_location,
                ),
                $this->getSuppressedIssues(),
            );
        } elseif (count($type_args) > $type_template_count) {
            IssueBuffer::maybeAdd(
                new TooManyTemplateParams(
                    $atomic->getId(). ' has too many template params, expecting ' . $type_template_count,
                    $this->code_location,
                ),
                $this->getSuppressedIssues(),
            );
        } elseif (count($purity_args) > $purity_template_count) {
            IssueBuffer::maybeAdd(
                new TooManyTemplateParams(
                    $atomic->getId(). ' has too many purity params, expecting ' . $purity_template_count,
                    $this->code_location,
                ),
                $this->getSuppressedIssues(),
            );
        }

        $written_atomic = $atomic;
        $atomic = TemplateDefaults::readTheOnlyArgumentAsTheValue($atomic, $class_storage, $codebase);

        $template_names = PurityArguments::getTemplateNames($atomic->type_params, $class_storage);
        $template_offsets = array_flip(array_keys($expected_type_params));
        $template_result = new TemplateResult($expected_type_params, []);

        // the bounds of type templates may use purity templates, which come after them
        foreach ($atomic->type_params as $i => $type_param) {
            $expected_template_name = $template_names[$i] ?? null;

            if ($expected_template_name === null || !Capabilities::isPurityType($type_param)) {
                continue;
            }

            foreach ($expected_type_params[$expected_template_name] as $defining_class => $expected_type_param) {
                if (Capabilities::isPurityType($expected_type_param)) {
                    $template_result->lower_bounds[$expected_template_name][$defining_class][]
                        = new TemplateBound($type_param);
                }
            }
        }

        // an omitted purity template takes its default, also in the bounds of the type templates
        foreach (array_diff_key($template_offsets, array_flip($template_names)) as $expected_template_name => $_) {
            $default = $class_storage->template_defaults[$expected_template_name] ?? null;

            if ($default === null || !Capabilities::isPurityType($default)) {
                continue;
            }

            foreach ($expected_type_params[$expected_template_name] as $defining_class => $_) {
                $template_result->lower_bounds[$expected_template_name][$defining_class][]
                    = new TemplateBound($default);
            }
        }
      
        // a bound may name the template itself (`T of Comparable<T>`) or one after it
        $written_types = [];

        foreach ($atomic->type_params as $i => $type_param) {
            if (isset($template_names[$i]) && $atomic->getProjection($i) !== TypeArgumentProjection::Star) {
                foreach ($expected_type_params[$template_names[$i]] as $defining_class => $_) {
                    $written_types[$template_names[$i]][$defining_class] = $type_param;
                }
            }
        }

        [$fq_class_name, $is_final] = $this->getStaticClass();

        $param_variances = [];
        foreach ($atomic->type_params as $i => $type_param) {
            $expected_template_name = $template_names[$i] ?? null;
            $declared_variance = $expected_template_name === null
                ? TemplateVariance::Invariant
                : $class_storage->getTemplateVariance($template_offsets[$expected_template_name]);
            // a `covariant` or `contravariant` argument is in that position, whatever the template is declared as
            $variance = match ($atomic->getProjection($i)) {
                TypeArgumentProjection::Covariant => TemplateVariance::Covariant,
                TypeArgumentProjection::Contravariant => TemplateVariance::Contravariant,
                default => $declared_variance,
            };

            if ($variance !== $declared_variance && $declared_variance !== TemplateVariance::Invariant) {
                IssueBuffer::maybeAdd(
                    new InvalidTemplateParam(
                        'The ' . strtolower($variance->name) . ' argument of ' . $atomic->getId()
                            . ' conflicts with template param ' . ($expected_template_name ?? $i)
                            . ' of ' . $class_storage->name . ', which is ' . strtolower($declared_variance->name),
                        $this->code_location,
                    ),
                    $this->getSuppressedIssues(),
                );
            }

            $param_variances[] = $variance;

            if ($expected_template_name !== null) {
                foreach ($expected_type_params[$expected_template_name] as $defining_class => $expected_type_param) {
                    // a bare class name is filled in with the bounds, which may name each other
                    if ($atomic->getProjection($i) === TypeArgumentProjection::Omitted
                        || TemplateDefaults::isLeftToBound($type_param, $expected_type_param)
                    ) {
                        continue;
                    }

                    $bound_result = new TemplateResult($expected_type_params, $written_types);
                    $bound_result->lower_bounds = [...$bound_result->lower_bounds, ...$template_result->lower_bounds];

                    $expected_type_param = TemplateInferredTypeReplacer::replace(
                        TypeExpander::expandUnion(
                            $codebase,
                            $expected_type_param,
                            $defining_class,
                            $defining_class,
                            null,
                            final: $codebase->classlikes->getStorageFor($defining_class)?->final === true,
                        ),
                        $bound_result,
                        $codebase,
                    );

                    // `*` fits any bound, and stands for the bound in those of the other templates
                    if ($atomic->getProjection($i) === TypeArgumentProjection::Star) {
                        $template_result->lower_bounds[$expected_template_name][$defining_class][]
                            = new TemplateBound($expected_type_param);

                        continue;
                    }

                    $type_param = TypeExpander::expandUnion(
                        $codebase,
                        $type_param,
                        $defining_class,
                        $fq_class_name,
                        null,
                        final: $is_final,
                    );

                    // a template inside its own bound is the template with that bound
                    $self_template = $type_param->isSingleAtomic() ? $type_param->getSingleAtomic() : null;

                    if ($self_template instanceof TTemplateParam) {
                        $self_template_key = $self_template->param_name . ':' . $self_template->defining_class;

                        if (isset($this->templates_in_their_bound[$self_template_key])) {
                            $type_param = new Union([
                                $this->templates_in_their_bound[$self_template_key]
                                    ->setIntersectionTypes($self_template->extra_types),
                            ]);
                        }
                    }

                    $problem = ClassLikeAnalyzer::getTemplateBoundProblem(
                        $codebase,
                        $class_storage,
                        $expected_template_name,
                        $defining_class,
                        $class_storage,
                        $expected_type_param,
                        $type_param,
                    );

                    if ($problem !== null) {
                        IssueBuffer::maybeAdd(
                            new InvalidTemplateParam(
                                'Extended template param ' . $expected_template_name . ' of ' . $atomic->getId()
                                    . $problem . $type_param->getId() . ' given',
                                $this->code_location,
                            ),
                            $this->getSuppressedIssues(),
                        );
                    } else {
                        $template_result->lower_bounds[$expected_template_name][$defining_class][]
                            = new TemplateBound($type_param);
                    }
                }
            }
        }

        // the key left to its bound is not written
        return $atomic === $written_atomic ? $param_variances : array_slice($param_variances, 1);
    }

    private function checkScalarClassConstant(TClassConstant $atomic): void
    {
        $is_relative = $atomic->fq_classlike_name === 'self' || $atomic->fq_classlike_name === 'static';
        // in a trait, the context's self is the class using it
        $fq_classlike_name = match (true) {
            $is_relative => $this->context->self ?? $this->source->getFQCLN(),
            $atomic->fq_classlike_name === 'parent' => $this->source->getParentFQCLN(),
            default => $atomic->fq_classlike_name,
        };

        if (!$fq_classlike_name) {
            return;
        }

        // the constants of a trait are the ones of the class using it, which the trait does not know
        if ($is_relative
            && $this->source->getCodebase()->classlike_storage_provider->get($fq_classlike_name)->is_trait
        ) {
            return;
        }

        if (ClassLikeAnalyzer::checkFullyQualifiedClassLikeName(
            $this->source,
            $fq_classlike_name,
            $this->code_location,
            $this->context,
            $this->getSuppressedIssues(),
            new ClassLikeNameOptions($this->inferred, false, true, true, $atomic->from_docblock),
        ) === false
        ) {
            $this->has_errors = true;
            return;
        }

        $classlikes = $this->source->getCodebase()->classlikes;
        $class_storage = $classlikes->getStorageFor($fq_classlike_name);

        // a missing class that an existence check vouches for, or whose issue is suppressed
        if ($class_storage === null) {
            return;
        }

        $is_wildcard = str_contains($atomic->const_name, '*');

        // the constants of `static::TYPE_*` may be those of the subclasses
        if ($is_wildcard
            && ($atomic->from_static || $atomic->fq_classlike_name === 'static')
            && !$class_storage->final
        ) {
            return;
        }

        try {
            $class_constant_type = $classlikes->getClassConstantType(
                $fq_classlike_name,
                $atomic->const_name,
                ReflectionProperty::IS_PRIVATE,
            );
        } catch (CircularReferenceException) {
            // the constant is defined, and the circular reference is reported where it is declared
            return;
        }

        if ($class_constant_type === null) {
            IssueBuffer::maybeAdd(
                new UndefinedConstant(
                    $is_wildcard
                        ? 'No constant matches ' . $fq_classlike_name . '::' . $atomic->const_name
                        : 'Constant ' . $fq_classlike_name . '::' . $atomic->const_name . ' is not defined',
                    $this->code_location,
                ),
                $this->getSuppressedIssues(),
            );
        }
    }

    /**
     * An imported type alias is only known once the class is populated, so what the parser accepted of it is
     * checked here, as it is for a type the parser could resolve itself
     */
    private function checkKeyOrValueOfAlias(TKeyOf|TValueOf $atomic): void
    {
        if (!$atomic->type->hasTypeAlias()) {
            return;
        }

        $codebase = $this->source->getCodebase();
        $expanded_type = TypeExpander::expandUnion($codebase, $atomic->type, null, null, null);

        if (TypeExpander::isOfUnknownAlias($codebase, $atomic->type->getAtomicTypes(), $expanded_type)) {
            return;
        }

        if ($atomic instanceof TKeyOf
            ? TKeyOf::isViableTemplateType($expanded_type)
            : TValueOf::isViableTemplateType($expanded_type)
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new InvalidDocblock(
                'Untemplated ' . ($atomic instanceof TKeyOf ? 'key-of' : 'value-of') . ' param '
                    . $expanded_type->getId(false) . ' should be an array',
                $this->code_location,
            ),
            $this->getSuppressedIssues(),
        );

        $this->has_errors = true;
    }

    /**
     * A constant of an `int-mask<...>` that is resolved with the codebase (see TypeParser) must be an int, as one
     * that is resolved when the type is parsed
     */
    private function checkIntMaskConstants(TIntMask $atomic): void
    {
        $codebase = $this->source->getCodebase();

        foreach ($atomic->values as $value) {
            if (!$value instanceof TGlobalConstant) {
                continue;
            }

            foreach (ConstFetchAnalyzer::getTypesOfGlobalConstant($codebase, $value) as $const_type) {
                if (!$const_type->isInt()) {
                    $this->has_errors = true;

                    IssueBuffer::maybeAdd(
                        new InvalidDocblock(
                            'int-mask types must all be integer values',
                            $this->code_location,
                        ),
                        $this->getSuppressedIssues(),
                    );

                    return;
                }
            }
        }
    }

    /**
     * A class constant that is a key of a shape must be a single int or string, and the keys must differ
     */
    private function checkShapeConstantKeys(TShapeWithConstantKeys $atomic): void
    {
        $self_class = $this->context->self ?? $this->source->getFQCLN();
        $seen_keys = [];

        foreach (array_keys($atomic->properties) as $key) {
            if (isset($atomic->constant_keys[$key])) {
                $constant = $atomic->constant_keys[$key];
                $this->checkScalarClassConstant($constant);

                $key = TypeExpander::getShapeConstantKey(TypeExpander::expandAtomic(
                    $this->source->getCodebase(),
                    $constant,
                    $self_class,
                    $self_class,
                    $this->source->getParentFQCLN(),
                ));

                if ($key === null) {
                    continue;
                }

                if ($key === false) {
                    $this->reportInvalidShapeKey(
                        'Class constant ' . $constant->getId() . ' must be a single int or string literal '
                            . 'to be a shape key',
                    );

                    return;
                }
            }

            if (isset($seen_keys[$key])) {
                $this->reportInvalidShapeKey('Duplicate key ' . $key . ' detected');

                return;
            }

            $seen_keys[$key] = true;
        }
    }

    private function reportInvalidShapeKey(string $message): void
    {
        $this->has_errors = true;

        IssueBuffer::maybeAdd(new InvalidDocblock($message, $this->code_location), $this->getSuppressedIssues());
    }

    private function checkGlobalConstant(TGlobalConstant $atomic): void
    {
        if (ConstFetchAnalyzer::getTypesOfGlobalConstant($this->source->getCodebase(), $atomic) !== []) {
            return;
        }

        $this->has_errors = true;

        IssueBuffer::maybeAdd(
            new UndefinedConstant(
                'No constant matches ' . ($atomic->fallback_const_name ?? $atomic->const_name),
                $this->code_location,
            ),
            $this->getSuppressedIssues(),
        );
    }

    private function checkTemplateParam(TTemplateParam|TTemplateParamClass $atomic): void
    {
        if (str_starts_with($atomic->defining_class, 'fn-')
            || $atomic->defining_class === 'class-string-map'
        ) {
            return;
        }

        $codebase = $this->source->getCodebase();

        if (!$codebase->classlike_storage_provider->has($atomic->defining_class)) {
            return;
        }

        $class_storage = $codebase->classlike_storage_provider->get($atomic->defining_class);

        $template_offset = $class_storage->template_types !== null && $class_storage->template_types !== []
            ? array_search($atomic->param_name, array_keys($class_storage->template_types), true)
            : false;

        if ($template_offset === false) {
            return;
        }

        $variance = $class_storage->getTemplateVariance($template_offset);

        if ($variance === TemplateVariance::Invariant) {
            return;
        }

        // whether the template may be here depends on the position, so the result doesn't hold for the same type
        // elsewhere: the bound of a method's template is one type for all of the method's params and its return type
        $this->context_free = false;

        $position = $variance === TemplateVariance::Contravariant && $this->bound_position !== null
            ? $this->bound_position
            : $this->position;

        if ($this->position === null || $variance === $position) {
            return;
        }

        if ($variance === TemplateVariance::Covariant) {
            if ($this->only_contravariant) {
                return;
            }

            $method_storage = $this->source instanceof MethodAnalyzer
                ? $this->source->getFunctionLikeStorage()
                : null;

            // a method that changes nothing may take a covariant template
            if ($method_storage instanceof MethodStorage
                && $method_storage->isMutationFree()
                && !$method_storage->mutation_free_assumed
            ) {
                return;
            }
        }

        IssueBuffer::maybeAdd(
            new InvalidTemplateParam(
                'Template param ' . $atomic->param_name . ' of ' . $atomic->defining_class . ' is marked '
                    . ($variance === TemplateVariance::Covariant ? 'covariant' : 'contravariant')
                    . ' and cannot be used here',
                $this->code_location,
            ),
            $this->getSuppressedIssues(),
        );
    }

    /**
     * Checks the intersections, offset accesses and class constant keys of shapes of a declared type that were
     * deferred until the class constants and type aliases they refer to are known, and the number of type arguments
     * of its type aliases: expanding the type replaces them, so that checking the expanded type doesn't check them
     *
     * @param array<string> $suppressed_issues
     * @psalm-capabilities read-props
     */
    public static function checkDeferredIntersections(
        Union $type,
        StatementsSource $source,
        CodeLocation $code_location,
        array $suppressed_issues,
        ?Context $context = null,
    ): void {
        $collector = new DeferredIntersectionCollector();
        $collector->traverseArray($type->getAtomicTypes());

        foreach ($collector->getIntersections() as $intersection) {
            (new self($source, $code_location, $suppressed_issues, [], false, false, null, $context))
                ->check($intersection);
        }
    }

    /**
     * Checks the constants of the `int-mask<...>`s of a type that is not checked otherwise
     *
     * @param array<string> $suppressed_issues
     */
    public static function checkIntMasks(
        Union $type,
        StatementsSource $source,
        CodeLocation $code_location,
        array $suppressed_issues,
    ): void {
        $self = $source->getFQCLN();
        $type = TypeExpander::expandUnion($source->getCodebase(), $type, $self, $self, $source->getParentFQCLN());

        $collector = new class extends TypeVisitor {
            /** @var list<TIntMask> */
            public array $int_masks = [];

            /**
             * @psalm-external-mutation-free
             */
            #[Override]
            protected function enterNode(TypeNode $type): ?int
            {
                if ($type instanceof TIntMask) {
                    $this->int_masks[] = $type;
                }

                return null;
            }
        };
        $collector->traverse($type);

        foreach ($collector->int_masks as $int_mask) {
            (new self($source, $code_location, $suppressed_issues, [], false))->check($int_mask);
        }
    }

    /**
     * Reports an intersection deferred until the class constants and type aliases it refers to are known, when
     * Psalm has no type for it or no value has all of its types, as for one Psalm intersects when parsing it
     */
    private function checkIntersection(TIntersection $atomic): void
    {
        $this->context_free = false;

        $codebase = $this->source->getCodebase();
        $self_class = $this->context->self ?? $this->source->getFQCLN();

        $types = [];

        foreach ($atomic->types as $type) {
            $type = TypeExpander::expandUnion(
                $codebase,
                $type,
                $self_class,
                $self_class,
                $this->source->getParentFQCLN(),
            );

            if (array_any($type->getAtomicTypes(), TypeParser::hasUnresolvedReference(...))) {
                // an undefined class constant or type alias, reported on its own
                return;
            }

            $types[] = $type;
        }

        try {
            $atomic_types = TypeParser::intersectTypes(
                array_map(static fn(Union $type): array => array_values($type->getAtomicTypes()), $types),
                $codebase,
                $atomic->from_docblock,
            );
        } catch (TypeParseTreeException $e) {
            IssueBuffer::maybeAdd(
                new InvalidDocblock($e->getMessage(), $this->code_location),
                $this->getSuppressedIssues(),
            );

            return;
        }

        if ($atomic_types === []) {
            IssueBuffer::maybeAdd(
                new InvalidDocblock('No value has all the types of the intersection', $this->code_location),
                $this->getSuppressedIssues(),
            );
        }
    }

    /**
     * Reports an offset that the type before the brackets has nothing at, when neither depends on a template: with
     * one, what the type gives at the offset is known for each call
     */
    private function checkIndexedAccess(TIndexedAccess $atomic): void
    {
        $this->context_free = false;

        $codebase = $this->source->getCodebase();
        $self_class = $this->context->self ?? $this->source->getFQCLN();
        $parent_class = $this->source->getParentFQCLN();

        $expand = static fn(Union $type): Union
            => TypeExpander::expandUnion($codebase, $type, $self_class, $self_class, $parent_class);
        $array_type = $expand($atomic->array_type);
        $offset = $expand($atomic->offset);

        // an undefined class constant or type alias is reported on its own
        if ($array_type->hasMixed()
            || TypeExpander::getKnownIndexedAccessType($array_type, $offset, $codebase) !== null
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new InvalidDocblock(
                $array_type->getId() . ' has no offset ' . $offset->getId(),
                $this->code_location,
            ),
            $this->getSuppressedIssues(),
        );
    }

    private function checkResource(TResource $atomic): void
    {
        if (!$atomic->from_docblock) {
            IssueBuffer::maybeAdd(
                new ReservedWord(
                    '\'resource\' is a reserved word',
                    $this->code_location,
                    'resource',
                ),
                $this->getSuppressedIssues(),
            );
        }
    }
}
