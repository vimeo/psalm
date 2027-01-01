<?php

declare(strict_types=1);

namespace Psalm\Internal\PhpVisitor\Reflector;

use PhpParser;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\CodeLocation\DocblockTypeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\InvalidMethodOverrideException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\ReturnsThisAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\ExpressionIdentifier;
use Psalm\Internal\Analyzer\Statements\ReturnAnalyzer;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Codebase\DecodingCalls;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowAnnotation;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\FunctionDocblockComment;
use Psalm\Internal\Scanner\TemplateTag;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\ParseTreeCreator;
use Psalm\Internal\Type\PurityWildcard;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TemplateLowerBoundDeclaration;
use Psalm\Internal\Type\TypeAlias;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\TypeVisitor\FromDocblockSetter;
use Psalm\Internal\TypeVisitor\TypeScanner;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\PossiblyInvalidDocblockTag;
use Psalm\Storage\Assertion;
use Psalm\Storage\Assertion\ArrayKeyDoesNotExist;
use Psalm\Storage\Assertion\ArrayKeyExists;
use Psalm\Storage\Assertion\Empty_;
use Psalm\Storage\Assertion\Falsy;
use Psalm\Storage\Assertion\IsIdentical;
use Psalm\Storage\Assertion\IsLooselyEqual;
use Psalm\Storage\Assertion\IsNotIdentical;
use Psalm\Storage\Assertion\IsNotLooselyEqual;
use Psalm\Storage\Assertion\IsNotType;
use Psalm\Storage\Assertion\IsType;
use Psalm\Storage\Assertion\NonEmpty;
use Psalm\Storage\Assertion\Truthy;
use Psalm\Storage\Capabilities;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FileStorage;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Storage\FunctionStorage;
use Psalm\Storage\MethodStorage;
use Psalm\Storage\NamedArguments;
use Psalm\Storage\Possibilities;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_column;
use function array_diff;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_find;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function ltrim;
use function min;
use function preg_match;
use function preg_quote;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function substr_replace;
use function trim;

use const PREG_UNMATCHED_AS_NULL;

/**
 * @internal
 * @psalm-import-type VariableTag from FunctionDocblockComment
 */
final class FunctionLikeDocblockScanner
{
    /**
     * The tokens of a conditional return type that a generated int template stands for
     */
    private const SPECIAL_RETURN_TEMPLATES = [
        'func_num_args()' => 'TFunctionArgCount',
        'PHP_MAJOR_VERSION' => 'TPhpMajorVersion',
        'PHP_VERSION_ID' => 'TPhpVersionId',
    ];

    /**
     * @param array<string, non-empty-array<string, Union>> $template_types the templates in scope
     * @param array<string, TypeAlias> $type_aliases
     */
    private static function scanThrows(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $scope_storage,
        FunctionLikeStorage $storage,
        FunctionDocblockComment $docblock_info,
        array $template_types,
        string $cased_function_id,
    ): void {
        if ($docblock_info->throws === []) {
            $storage->setThrown('throw_templates', []);

            return;
        }

        $templates_by_bound = [];
        $declared_classes = [];

        $classlike_storage = ($storage instanceof MethodStorage || $storage instanceof FunctionStorage)
                && $storage->defining_fqcln !== null
            ? $codebase->classlikes->getStorageFor($storage->defining_fqcln)
            : null;

        // which class they are in a trait depends on the class using it
        $relative_classes = $classlike_storage !== null && ($classlike_storage->flags & ClassLikeStorage::IS_TRAIT) === 0
            ? [
                'self' => $classlike_storage->name,
                'static' => $classlike_storage->name,
                'parent' => $classlike_storage->parent_class,
            ]
            : [];

        foreach ($docblock_info->throws as [$throw, $offset, $line]) {
            $throw_location = new DocblockTypeLocation(
                $file_scanner,
                $offset,
                $offset + strlen($throw),
                $line,
            );

            try {
                $throw_names = self::getThrownNames(
                    self::getTypeTokens(
                        // `@throws Foo()` means the class
                        str_replace('()', '', CommentAnalyzer::sanitizeDocblockType($throw)),
                        $aliases,
                        $template_types,
                        $type_aliases,
                        $scope_storage,
                    ),
                );
            } catch (TypeParseTreeException $e) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    $throw_location,
                );

                continue;
            }

            // as an array key, the `404` of `@throws 404 Not Found` would become an int
            $number = array_find(
                array_merge(...$throw_names),
                static fn(string $name): bool => preg_match('/^-?\d/', $name) === 1,
            );

            if ($number !== null) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    '@throws expects a class, ' . $number . ' given, in docblock for ' . $cased_function_id,
                    $throw_location,
                );

                continue;
            }

            // the null of `?A` and `A|null` can't be thrown
            foreach (array_filter($throw_names, static fn(array $names): bool => !in_array('null', $names, true))
                ?: $throw_names as $intersected_names
            ) {
                // a template stands for the classes of its bound, each thrown on its own
                if (count($intersected_names) === 1 && isset($template_types[$intersected_names[0]])) {
                    foreach ($template_types[$intersected_names[0]] as $defining_entity => $bound) {
                        foreach (self::getClassesOfThrownTemplateBound($bound) as $exception_fqcln) {
                            $storage->ownThrown()->throws[$exception_fqcln] = true;
                            $storage->ownThrown()->throw_locations[$exception_fqcln] = $throw_location;
                            $storage->ownThrown()->throws_alone[$exception_fqcln] = true;
                            $templates_by_bound[$exception_fqcln][] = [$intersected_names[0], $defining_entity];
                        }
                    }

                    continue;
                }

                // an exception of an intersection type (`A&B`) is thrown as each of its types
                $throw_group = [];

                foreach ($intersected_names as $throw_class) {
                    if (isset($template_types[$throw_class])) {
                        $exception_fqclns = [];

                        foreach ($template_types[$throw_class] as $bound) {
                            $exception_fqclns = [
                                ...$exception_fqclns,
                                ...self::getClassesOfThrownTemplateBound($bound),
                            ];
                        }
                    } elseif (in_array(strtolower($throw_class), ['self', 'static', 'parent'], true)) {
                        $throw_class = strtolower($throw_class);
                        $exception_fqclns = [$relative_classes[$throw_class] ?? $throw_class];
                    } else {
                        $exception_fqclns = [$throw_class];
                    }

                    foreach ($exception_fqclns as $exception_fqcln) {
                        $throw_group[] = $exception_fqcln;
                        $declared_classes[$exception_fqcln] = true;

                        $codebase->scanner->queueClassLikeForScanning($exception_fqcln);
                        $file_storage->referenced_classlikes[strtolower($exception_fqcln)] = $exception_fqcln;
                        $storage->ownThrown()->throws[$exception_fqcln] = true;
                        $storage->ownThrown()->throw_locations[$exception_fqcln] = $throw_location;
                    }
                }

                if (count($throw_group) === 1) {
                    $storage->ownThrown()->throws_alone[$throw_group[0]] = true;
                } else {
                    foreach ($throw_group as $exception_fqcln) {
                        $storage->ownThrown()->throw_intersections[$exception_fqcln][] = array_values(
                            array_diff($throw_group, [$exception_fqcln]),
                        );
                    }
                }
            }
        }

        // a class also declared otherwise is thrown whatever the templates are bound to
        $storage->setThrown('throw_templates', array_diff_key($templates_by_bound, $declared_classes));
    }

    /**
     * The names of the classes and templates of a thrown type, one list per intersection type of its union, without
     * their type arguments, which are not tracked for thrown exceptions
     *
     * @param list<array{0: string, 1: int, 2?: string, 3?: string, 4?: string}> $tokens
     * @return list<non-empty-list<string>>
     * @psalm-external-mutation-free
     */
    private static function getThrownNames(array $tokens, int &$offset = 0, bool $in_parentheses = false): array
    {
        $union = [];
        // the intersection types of the part of the union being read
        $groups = [[]];
        $name = '';
        $generic_depth = 0;

        for ($count = count($tokens); $offset <= $count; ++$offset) {
            $token = $tokens[$offset][0] ?? ')';

            if ($token === '<') {
                ++$generic_depth;
            } elseif ($token === '>') {
                --$generic_depth;
            } elseif ($generic_depth > 0 && $offset < $count) {
                continue;
            } elseif ($token === '(') {
                ++$offset;
                $groups = self::intersectThrownNames($groups, self::getThrownNames($tokens, $offset, true));
                // an unclosed parenthesis ends with the type
                $offset = min($offset, $count - 1);
            } elseif ($token === '|' || $token === '&' || $token === ')') {
                if ($name !== '') {
                    $groups = self::intersectThrownNames($groups, [[$name]]);
                    $name = '';
                }

                if ($token !== '&') {
                    $union = [...$union, ...array_values(array_filter($groups))];
                    $groups = [[]];
                }

                if ($token === ')' && $in_parentheses) {
                    break;
                }
            } elseif ($token !== '?') {
                $written_name = strtolower($tokens[$offset][2] ?? $token);
                $name .= in_array($written_name, ['self', 'static', 'parent'], true) ? $written_name : $token;
            }
        }

        return $union;
    }

    /**
     * `(A|B)&C` is `(A&C)|(B&C)`
     *
     * @param non-empty-list<list<string>> $groups
     * @param list<non-empty-list<string>> $other_groups
     * @return non-empty-list<list<string>>
     * @psalm-pure
     */
    private static function intersectThrownNames(array $groups, array $other_groups): array
    {
        $intersections = [];

        foreach ($groups as $group) {
            foreach ($other_groups as $other_group) {
                $intersections[] = [...$group, ...$other_group];
            }
        }

        return $intersections ?: $groups;
    }

    /**
     * The classes a thrown template stands for when it isn't bound: those of its bound, or Throwable
     *
     * @return non-empty-list<string>
     * @psalm-pure
     */
    private static function getClassesOfThrownTemplateBound(Union $bound): array
    {
        $classes = [];

        foreach ($bound->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TTemplateParam) {
                $classes = [...$classes, ...self::getClassesOfThrownTemplateBound($atomic->as)];
            } elseif ($atomic instanceof TNamedObject) {
                $classes[] = $atomic->value;
            }
        }

        return $classes ?: ['Throwable'];
    }

    private static function applyInternalAndNamedArgumentTags(
        FunctionDocblockComment $docblock_info,
        FunctionLikeStorage $storage,
        Aliases $aliases,
        ?ClassLikeStorage $classlike_storage,
        Config $config,
    ): void {
        if (count($docblock_info->psalm_internal) !== 0) {
            $storage->internal = $docblock_info->psalm_internal;
        } elseif ($docblock_info->internal && $aliases->namespace) {
            $storage->internal = [NamespaceAnalyzer::getNameSpaceRoot($aliases->namespace)];
        }

        // a tag on the method replaces the one on its class
        if ($docblock_info->named_arguments !== null) {
            $storage->setDetail('named_arguments', $docblock_info->named_arguments);
        }

        // the tags that make parameter names part of the API apply to internal code too
        if (($storage->internal || ($classlike_storage && $classlike_storage->internal))
            && !$config->allow_internal_named_arg_calls
            && $storage->details?->named_arguments === null
        ) {
            $storage->setDetail('named_arguments', NamedArguments::NOT_ALLOWED);
        }
    }

    /**
     * @param array<string, non-empty-array<string, Union>> $existing_function_template_types
     * @param array<string, TypeAlias> $type_aliases
     */
    public static function addDocblockInfo(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        array $existing_function_template_types,
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        FunctionDocblockComment $docblock_info,
        CodeLocation $location,
        bool $is_functionlike_override,
        bool $fake_method,
        string $cased_function_id,
    ): void {
        $storage->setDetail('docblock_issues', [...($storage->details?->docblock_issues ?? []), ...$docblock_info->docblock_issues]);
        $file_storage->scan_issues = [...$file_storage->scan_issues, ...$docblock_info->scan_issues];

        self::handleUnexpectedTags($docblock_info, $storage, $stmt, $file_scanner, $cased_function_id);

        $config = Config::getInstance();

        if ($docblock_info->deprecated) {
            $storage->deprecated = true;
        }

        self::applyInternalAndNamedArgumentTags($docblock_info, $storage, $aliases, $classlike_storage, $config);

        if ($docblock_info->variadic) {
            $storage->setFlag(FunctionLikeStorage::VARIADIC, true);
        }

        $storage->setDetail('purity_from_templates', $docblock_info->purity_from_templates);
        $storage->setFlag(FunctionLikeStorage::CLI_ONLY, $docblock_info->cli_only);

        self::addIgnoredReturnIssues($codebase, $docblock_info, $storage, $file_storage);

        if ($docblock_info->stub_override && !$is_functionlike_override) {
            throw new InvalidMethodOverrideException(
                'Method ' . $cased_function_id . ' is marked as stub override,'
                . ' but no original counterpart found',
            );
        }

        $storage->setDetail('suppressed_issues', $docblock_info->suppressed_issues);
        $storage->setDetail('docblock_suppressed_issues', $docblock_info->suppressed_issues);

        if (!$config->use_docblock_types) {
            self::applyCapabilities(
                $aliases,
                $type_aliases,
                $classlike_storage,
                $storage,
                $docblock_info,
                $location,
                $cased_function_id,
            );

            self::scanThrows(
                $codebase,
                $file_scanner,
                $file_storage,
                $aliases,
                $type_aliases,
                $classlike_storage,
                $storage,
                $docblock_info,
                $existing_function_template_types + ($classlike_storage->template_types ?? []),
                $cased_function_id,
            );

            return;
        }

        if ($storage instanceof MethodStorage && $docblock_info->inheritdoc) {
            $storage->setFlag(FunctionLikeStorage::INHERITDOC, true);
        }

        $function_template_types = $existing_function_template_types;
        $class_template_types = $classlike_storage ? ($classlike_storage->template_types ?: []) : [];

        if ($docblock_info->templates) {
            // a closure declaring templates still sees those of the function-like it is in, and declares none of
            // their names; a named function or a method declares its own
            $outer_template_types = $stmt instanceof PhpParser\Node\Expr\Closure
                || $stmt instanceof PhpParser\Node\Expr\ArrowFunction
                ? $existing_function_template_types
                : [];
            $function_template_types = self::handleTemplates(
                $storage,
                $docblock_info,
                $aliases,
                $outer_template_types + $class_template_types,
                $type_aliases,
                $location,
                $cased_function_id,
                $codebase,
                $file_storage,
                $classlike_storage,
            );

            foreach ($docblock_info->purity_templates as $purity_template) {
                foreach ($storage->template_types[$purity_template] ?? [] as $bound) {
                    if (!Capabilities::isPurityType($bound)) {
                        $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                            'The bound of the purity template ' . $purity_template . ' must be a set of'
                            . ' capabilities (e.g. write-props|io), ' . $bound->getId() . ' given, in docblock for '
                            . $cased_function_id,
                            $location,
                        );
                    }
                }
            }
        }

        $template_types = $function_template_types + $class_template_types;

        // after the templates, as a thrown exception may be a template of the function-like
        self::scanThrows(
            $codebase,
            $file_scanner,
            $file_storage,
            $aliases,
            $type_aliases,
            $classlike_storage,
            $storage,
            $docblock_info,
            ($storage->template_types ?? []) + $existing_function_template_types + $class_template_types,
            $cased_function_id,
        );

        self::handleAssertions(
            $docblock_info,
            $storage,
            $codebase,
            $file_storage,
            $aliases,
            $location,
            $template_types,
            $type_aliases,
            $classlike_storage,
        );

        foreach ($docblock_info->globals as $global) {
            try {
                $global_type = self::parseType(
                    $global['type'],
                    $aliases,
                    $template_types,
                    $type_aliases,
                    $classlike_storage,
                    from_docblock: true,
                );
                $storage->ownDetails()->global_types[$global['name']] = $global_type;
                /** @psalm-suppress UnusedMethodCall */
                $global_type->queueClassLikesForScanning($codebase, $file_storage, $template_types);
                $storage->ownDetails()->global_type_locations[$global['name']] = new DocblockTypeLocation(
                    $file_scanner,
                    $global['start'],
                    $global['end'],
                    $global['line_number'],
                );
            } catch (TypeParseTreeException $e) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    $location,
                );
            }
        }

        if ($docblock_info->params) {
            self::improveParamsFromDocblock(
                $codebase,
                $file_scanner,
                $file_storage,
                $aliases,
                $type_aliases,
                $classlike_storage,
                $storage,
                $template_types,
                $docblock_info->params,
                $stmt,
                $fake_method,
            );
        }

        if ($storage instanceof MethodStorage) {
            $storage->setFlag(FunctionLikeStorage::HAS_DOCBLOCK_PARAM_TYPES, array_any(
                $storage->params,
                static fn(FunctionLikeParameter $p): bool => $p->type !== null && ($p->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) !== 0,
            ));
        }

        $template_types = self::handleOutAndThisTags(
            $docblock_info,
            $aliases,
            $template_types,
            $type_aliases,
            $cased_function_id,
            $file_scanner,
            $stmt,
            $location,
            $storage,
            $codebase,
            $file_storage,
            $classlike_storage,
        );

        self::addTaintAnnotations(
            $codebase,
            $file_storage,
            $aliases,
            $type_aliases,
            $classlike_storage,
            $template_types,
            $storage,
            $docblock_info,
            $location,
            $cased_function_id,
        );

        // conditional capabilities depend on the templates and the documented types of the parameters
        self::applyCapabilities(
            $aliases,
            $type_aliases,
            $classlike_storage,
            $storage,
            $docblock_info,
            $location,
            $cased_function_id,
        );

        if ($classlike_storage !== null) {
            self::applyPurityTemplateLowerBounds($classlike_storage, $storage);
        }

        self::checkPurityTemplates($classlike_storage, $storage, $location, $cased_function_id);

        if ($docblock_info->return_type !== null) {
            self::handleReturn(
                $codebase,
                $docblock_info,
                $docblock_info->return_type,
                $fake_method,
                $file_scanner,
                $storage,
                $stmt,
                $location,
                $aliases,
                $template_types,
                $type_aliases,
                $classlike_storage,
                $cased_function_id,
                $file_storage,
            );

            self::addAssertionsOfConditionalReturnType($storage, $docblock_info);
        }

        if ($docblock_info->description) {
            $storage->description = $docblock_info->description;
        }

        $storage->setFlag(FunctionLikeStorage::PUBLIC_API, $docblock_info->public_api);
    }

    /**
     * A class purity template with a lower bound (`@psalm-purity-template write-props <= C`)
     * always requires at least that much, so a method depending on it may use those capabilities
     * unconditionally: they become fixed capabilities of the method, which callers pay anyway
     * as part of the template.
     */
    public static function applyPurityTemplateLowerBounds(
        ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
    ): void {
        foreach ($storage->details?->purity_from_templates ?? [] as $purity_template) {
            if (isset($classlike_storage->details?->template_lower_bounds[$purity_template])
                && !isset($storage->template_types[$purity_template])
            ) {
                $storage->capabilities |= $classlike_storage->details?->template_lower_bounds[$purity_template];
            }
        }
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $template_types
     */
    private static function addTaintAnnotations(
        Codebase $codebase,
        FileStorage $file_storage,
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        array $template_types,
        FunctionLikeStorage $storage,
        FunctionDocblockComment $docblock_info,
        CodeLocation $location,
        string $cased_function_id,
    ): void {
        $param_names = [];
        foreach ($storage->params as $param_storage) {
            $param_names[$param_storage->name] = $param_storage;
        }

        $invalid_annotations = self::addTaintSinkParams($docblock_info, $param_names);

        foreach ($docblock_info->taint_source_params as $taint_source_param) {
            $param_storage = $param_names[substr($taint_source_param['name'], 1)] ?? null;

            if ($param_storage === null) {
                $invalid_annotations[] = '@psalm-taint-source names ' . $taint_source_param['name']
                    . ', which is not a parameter';
            } else {
                $param_storage->setDetail('taint_source_types', ($param_storage->details?->taint_source_types ?? 0) | $taint_source_param['taint']);
            }
        }

        // merge taints from doc block to storage, enforce uniqueness and having consecutive index keys
        $storage->setTaint('taint_source_types', ($storage->taints?->taint_source_types ?? 0) | $docblock_info->taint_source_types);
        $storage->setFlag(FunctionLikeStorage::NO_TAINT_SOURCE, ($storage->flags & FunctionLikeStorage::NO_TAINT_SOURCE) !== 0 || $docblock_info->no_taint_source);
        $storage->setTaint('taint_source_keys', [...($storage->taints?->taint_source_keys ?? []), ...$docblock_info->taint_source_keys]);

        foreach ($docblock_info->added_taints as $taint) {
            $t = FunctionLikeDocblockParser::registerTaint($codebase, $taint, $location, $file_storage->scan_issues);
            if ($t !== null) {
                $storage->setTaint('added_taints', ($storage->taints?->added_taints ?? 0) | $t);
            }
        }

        foreach ($docblock_info->removed_taints as $removed_taint) {
            $t = FunctionLikeDocblockParser::registerTaint(
                $codebase,
                $removed_taint,
                $location,
                $file_storage->scan_issues,
                true,
            );
            if ($t !== null) {
                $storage->setTaint('removed_taints', ($storage->taints?->removed_taints ?? 0) | TaintFlowGraph::withSecretKeys($t));
            }
        }
        $invalid_annotations = [
            ...$invalid_annotations,
            ...self::handleTaintConditionals(
                $codebase,
                $docblock_info,
                $aliases,
                $template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
                $file_storage,
                $location,
            ),
        ];

        $flows = array_map(TaintFlowAnnotation::parse(...), $docblock_info->flows);
        self::handleTaintFlow($flows, $storage, $aliases, $classlike_storage);

        $invalid_annotations = [
            ...$invalid_annotations,
            ...DatabaseTaints::addAnnotations($storage, $docblock_info->database_calls),
        ];

        foreach ($docblock_info->assert_untainted_params as $untainted_assert_param) {
            $param_storage = $param_names[substr($untainted_assert_param, 1)] ?? null;

            if ($param_storage === null) {
                $invalid_annotations[] = '@psalm-assert-untainted names ' . $untainted_assert_param
                    . ', which is not a parameter';
            } else {
                $param_storage->setFlag(FunctionLikeParameter::ASSERT_UNTAINTED, true);
            }
        }

        $has_this = $storage instanceof MethodStorage && ($storage->flags & FunctionLikeStorage::IS_STATIC) === 0;
        $write_targets = [];
        foreach ($flows as $flow) {
            if (is_string($flow)) {
                $invalid_annotations[] = $flow;
                continue;
            }

            $invalid_flow = self::getInvalidFlow($flow, $param_names, $has_this);
            if ($invalid_flow !== null) {
                $invalid_annotations[] = $invalid_flow;
            } elseif ($flow->kind === TaintFlowAnnotation::PROPERTY_WRITE) {
                $write_targets[$flow->into_return ? 'return' : 'this'] = true;
            }
        }

        // the writes of a method set either the object or the copy of it the method returns
        if (count($write_targets) > 1) {
            $invalid_annotations[] = '@psalm-flow sets properties of both $this and the copy of it returned';
        }

        foreach ($invalid_annotations as $invalid_annotation) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                $invalid_annotation . ' in docblock for ' . $cased_function_id,
                $location,
            );
        }
    }

    /**
     * @param array<string, FunctionLikeParameter> $param_names
     * @return list<string> the invalid annotations
     */
    private static function addTaintSinkParams(
        FunctionDocblockComment $docblock_info,
        array $param_names,
    ): array {
        $invalid_annotations = [];

        foreach ($docblock_info->taint_sink_params as $taint_sink_param) {
            $param_name = substr($taint_sink_param['name'], 1);
            $values_only = str_ends_with($param_name, '[*]');
            $key = null;

            if ($values_only) {
                $param_name = substr($param_name, 0, -3);
            } elseif (preg_match(
                '/^(\w+)\[(?:\'([^\']*)\'|"([^"]*)"|(-?\d+))\]$/',
                $param_name,
                $matches,
                PREG_UNMATCHED_AS_NULL,
            ) === 1) {
                $param_name = $matches[1] ?? $param_name;
                $key = $matches[2] ?? $matches[3] ?? $matches[4] ?? null;
            }

            $param_storage = $param_names[$param_name] ?? null;

            if ($param_storage === null) {
                $invalid_annotations[] = '@psalm-taint-sink names ' . $taint_sink_param['name']
                    . ', which is not a parameter';

                continue;
            }

            $param_storage->setFlag(FunctionLikeParameter::DECLARES_SINKS, true);

            if ($values_only) {
                $param_storage->setDetail('value_sinks', ($param_storage->details?->value_sinks ?? 0) | $taint_sink_param['taint']);
            } elseif ($key !== null) {
                if ($taint_sink_param['taint'] !== 0) {
                    $param_storage->ownDetails()->key_sinks[$key] = ($param_storage->details?->key_sinks[$key] ?? 0)
                        | $taint_sink_param['taint'];
                }
            } else {
                $param_storage->setDetail('sinks', ($param_storage->details?->sinks ?? 0) | $taint_sink_param['taint']);
            }
        }

        return $invalid_annotations;
    }

    private static function checkPurityTemplates(
        ?ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        CodeLocation $location,
        string $cased_function_id,
    ): void {
        foreach ($storage->details?->purity_from_templates ?? [] as $purity_template) {
            $bounds = $storage->template_types[$purity_template]
                ?? ($classlike_storage->template_types[$purity_template] ?? null);

            if ($bounds === null || array_any(
                $bounds,
                static fn(Union $bound): bool => !Capabilities::isPurityType($bound) && !$bound->hasCallableType(),
            )) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    '@psalm-purity-from-template ' . $purity_template . ' must name a template declared with'
                    . ' @psalm-purity-template, or a template bound to a closure or callable type, in '
                    . $cased_function_id,
                    $location,
                );
            }
        }
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     */
    private static function applyCapabilities(
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        FunctionDocblockComment $docblock_info,
        CodeLocation $location,
        string $cased_function_id,
    ): void {
        $deferred_capabilities = self::resolveCapabilitiesExpressions(
            $aliases,
            $type_aliases,
            $classlike_storage,
            $storage,
            $docblock_info,
            $location,
            $cased_function_id,
        );

        if ($storage instanceof MethodStorage
            && ($storage->flags & FunctionLikeStorage::MUTATION_FREE_ASSUMED) !== 0
            && $docblock_info->has_mutations_annotation
        ) {
            // a getter is assumed mutation-free from its shape alone: an explicit annotation replaces
            // that assumption instead of being narrowed by it
            $storage->capabilities = Capabilities::ALL;
            $storage->setFlag(FunctionLikeStorage::MUTATION_FREE_ASSUMED, false);
        }

        if ($deferred_capabilities !== []) {
            // imported type aliases: the populator applies them to $storage->capabilities
            $storage->setDetail('capabilities_type', CapabilitiesExpressionResolver::deferred(
                $docblock_info->capabilities,
                $deferred_capabilities,
            ));
        } else {
            $storage->capabilities = $docblock_info->capabilities & $storage->capabilities;
        }

        if ($storage instanceof MethodStorage
            && Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $docblock_info->capabilities)
        ) {
            // If we explicitly marked this as mutation free, it's not inferred anymore.
            $storage->setFlag(FunctionLikeStorage::MUTATION_FREE_ASSUMED, false);
        }

        $storage->setFlag(FunctionLikeStorage::HAS_MUTATIONS_ANNOTATION, $docblock_info->has_mutations_annotation);

        if ($docblock_info->capabilities === Capabilities::NONE
            || $docblock_info->specialize_call
        ) {
            $storage->setFlag(FunctionLikeStorage::SPECIALIZE_CALL, true);
        }

        $storage->setFlag(FunctionLikeStorage::RETURNS_FRESH, $docblock_info->returns_fresh);
    }

    /**
     * Adds the `@psalm-capabilities` values that aren't plain lists of capabilities to $docblock_info: purity types,
     * and conditionals (see getConditionalCapabilities()), which $storage keeps too. Returns those naming imported
     * type aliases, which the populator resolves.
     *
     * @param array<string, TypeAlias> $type_aliases
     * @return list<Union>
     */
    private static function resolveCapabilitiesExpressions(
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        FunctionDocblockComment $docblock_info,
        CodeLocation $location,
        string $cased_function_id,
    ): array {
        $deferred_capabilities = [];
        $conditional_capabilities = [];

        foreach ($docblock_info->capabilities_expressions as $capabilities_expression) {
            try {
                if (str_starts_with($capabilities_expression, '(')) {
                    $conditional_capabilities[] = self::getConditionalCapabilities(
                        $capabilities_expression,
                        $aliases,
                        $type_aliases,
                        $storage,
                        $classlike_storage,
                        $cased_function_id,
                    );

                    continue;
                }

                $resolved = CapabilitiesExpressionResolver::resolve(
                    $capabilities_expression,
                    $aliases,
                    $classlike_storage->template_types ?? [],
                    $type_aliases,
                    $classlike_storage?->name,
                );

                if ($resolved instanceof Union) {
                    $deferred_capabilities[] = $resolved;
                } else {
                    $docblock_info->capabilities |= $resolved;
                }
            } catch (TypeParseTreeException $e) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    'Invalid @psalm-capabilities tag: ' . $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    $location,
                );
            }
        }

        if ($conditional_capabilities !== []) {
            // a call requires the branches its arguments select, the body may do what any branch allows
            $storage->setDetail('unconditional_capabilities', $docblock_info->capabilities);
            $storage->setDetail('conditional_capabilities', $conditional_capabilities);

            foreach ($conditional_capabilities as $conditional) {
                $docblock_info->capabilities |= Capabilities::fromType($conditional);
            }
        }

        $docblock_info->capabilities_expressions = [];

        return $deferred_capabilities;
    }

    /**
     * A conditional `@psalm-capabilities` value, over the parameters of the function-like: `($id is null ? io : pure)`
     *
     * @param array<string, TypeAlias> $type_aliases
     * @throws TypeParseTreeException
     */
    private static function getConditionalCapabilities(
        string $expression,
        Aliases $aliases,
        array $type_aliases,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $classlike_storage,
        string $cased_function_id,
    ): Union {
        [$type] = self::parseConditionalType(
            $expression,
            $aliases,
            ($storage->template_types ?? []) + ($classlike_storage->template_types ?? []),
            $type_aliases,
            $storage,
            $classlike_storage,
            $cased_function_id,
        );

        if (!$type->isSingleAtomic()
            || !$type->getSingleAtomic() instanceof TConditional
            || !Capabilities::isPurityType($type)
        ) {
            throw new TypeParseTreeException(
                '@psalm-capabilities ' . $expression . ' is no conditional over parameters,'
                    . ' like ($param is null ? io : pure)',
            );
        }

        return $type;
    }

    /**
     * @param array<string, array<string, Union>> $template_types
     * @param array<string, TypeAlias> $type_aliases
     * @throws TypeParseTreeException
     */
    private static function parseType(
        string $type,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        bool $from_docblock = false,
        bool $allow_assertions = false,
        bool $allow_purity_wildcard = false,
    ): Union {
        return TypeParser::parseTokens(
            self::getTypeTokens($type, $aliases, $template_types, $type_aliases, $classlike_storage, $allow_assertions),
            null,
            $template_types,
            $type_aliases,
            $from_docblock,
            $allow_purity_wildcard,
        );
    }

    /**
     * @param array<string, array<string, Union>> $template_types
     * @param array<string, TypeAlias> $type_aliases
     * @return list<array{0: string, 1: int, 2?: string, 3?: string, 4?: string}>
     * @throws TypeParseTreeException
     * @psalm-external-mutation-free
     */
    private static function getTypeTokens(
        string $type,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        bool $allow_assertions = false,
    ): array {
        // which class `self` and `parent` are in a trait depends on the class using it
        if ((($classlike_storage?->flags ?? 0) & ClassLikeStorage::IS_TRAIT) !== 0) {
            $classlike_storage = null;
        }

        return TypeTokenizer::getFullyQualifiedTokens(
            $type,
            $aliases,
            $template_types,
            $type_aliases,
            $classlike_storage?->name,
            $classlike_storage?->parent_class,
            $allow_assertions,
        );
    }

    /**
     * Parses a type that may be a conditional over the parameters of the function-like: a parameter it names is
     * replaced with a generated template, which types the parameter from then on
     *
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @param array<string, TypeAlias> $type_aliases
     * @return array{
     *     Union,
     *     array<string, non-empty-array<string, Union>>,
     *     list<array{0: string, 1: int, 2?: string, 3?: string, 4?: string}>
     * } the type, the templates in scope with the generated ones, and the tokens of the type
     * @throws TypeParseTreeException
     */
    private static function parseConditionalType(
        string $type,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $classlike_storage,
        string $cased_function_id,
        bool $from_docblock = false,
    ): array {
        $tokens = self::getTypeTokens($type, $aliases, $template_types, $type_aliases, $classlike_storage);
        $template_function_id = 'fn-' . strtolower($cased_function_id);

        foreach ($tokens as $i => [$token_body]) {
            // the name of a parameter of a callable type and the key of a shape are no references to a parameter of
            // the function
            if (str_starts_with($token_body, '$')
                && !ParseTreeCreator::isCallableParamName($tokens, $i)
                && !TypeTokenizer::isShapeKey($tokens, $i)
                && ($param_offset = $storage->getParamOffset(substr($token_body, 1))) !== null
            ) {
                $param_storage = $storage->params[$param_offset];
                $template_name = 'TGeneratedFromParam' . $param_offset;
                $param_atomic = $param_storage->type?->isSingleAtomic()
                    ? $param_storage->type->getSingleAtomic()
                    : null;

                // a stub re-scanning the method replaces its params, so the generated template of the
                // first scan only holds while the param is still typed with it
                if (!isset($storage->template_types[$template_name])
                    || !$param_atomic instanceof TTemplateParam
                    || $param_atomic->param_name !== $template_name
                ) {
                    $template_as_type = $param_storage->type ?: Type::getMixed();
                    $storage->template_types[$template_name] = [$template_function_id => $template_as_type];

                    // a check of the param against its docblock type is still one against the docblock
                    $param_storage->type = new Union([
                        new TTemplateParam($template_name, $template_as_type, $template_function_id),
                    ], ['from_docblock' => $template_as_type->from_docblock]);
                }

                // spaces are allowed before $foo in get(string $foo) magic method
                // definitions, but we want to remove them in this instance
                if (isset($tokens[$i - 1]) && str_starts_with($tokens[$i - 1][0], ' ')) {
                    unset($tokens[$i - 1]);
                }
            } elseif (isset(self::SPECIAL_RETURN_TEMPLATES[$token_body])) {
                $template_name = self::SPECIAL_RETURN_TEMPLATES[$token_body];
                $storage->template_types[$template_name] = [
                    'fn-' . strtolower($storage->cased_name ?? '') => Type::getInt(),
                ];
            } else {
                continue;
            }

            $template_types[$template_name] = $storage->template_types[$template_name];
            $tokens[$i][0] = $template_name;
        }

        $tokens = array_values($tokens);

        return [
            TypeParser::parseTokens($tokens, null, $template_types, $type_aliases, $from_docblock),
            $template_types,
            $tokens,
        ];
    }

    /**
     * @param array<string, array<string, Union>> $template_types
     * @param array<string, TypeAlias> $type_aliases
     * @return non-empty-list<Assertion>|null
     */
    private static function getAssertionParts(
        Codebase $codebase,
        FileStorage $file_storage,
        Aliases $aliases,
        CodeLocation $location,
        FunctionLikeStorage $storage,
        string $assertion_type,
        array $template_types,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
    ): ?array {
        $is_negation = false;
        $is_loose_equality = false;
        $is_strict_equality = false;

        if (str_starts_with($assertion_type, '!')) {
            $is_negation = true;
            $assertion_type = substr($assertion_type, 1);
        }

        if (str_starts_with($assertion_type, '~')) {
            $is_loose_equality = true;
            $assertion_type = substr($assertion_type, 1);
        }

        if (str_starts_with($assertion_type, '=')) {
            $is_strict_equality = true;
            $assertion_type = substr($assertion_type, 1);
        }

        if ($assertion_type === 'array-key-exists') {
            return [$is_negation ? new ArrayKeyDoesNotExist() : new ArrayKeyExists()];
        }

        if ($assertion_type === 'falsy') {
            return [$is_negation ? new Truthy() : new Falsy()];
        }

        if ($assertion_type === 'truthy') {
            return [$is_negation ? new Falsy() : new Truthy()];
        }

        if ($assertion_type === 'empty') {
            return [$is_negation ? new NonEmpty() : new Empty_()];
        }

        try {
            $namespaced_type = self::parseType(
                $assertion_type,
                $aliases,
                $template_types,
                $type_aliases,
                $classlike_storage,
                allow_assertions: true,
            );
        } catch (TypeParseTreeException $e) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                'Invalid @psalm-assert union type: ' . $e->getMessage(),
                $location,
            );

            return null;
        }

        if (($is_negation || $is_loose_equality || $is_strict_equality)
            && count($namespaced_type->getAtomicTypes()) > 1
        ) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                'Docblock assertions cannot contain | characters together with a prefix',
                $location,
            );

            return null;
        }

        /** @psalm-suppress UnusedMethodCall */
        $namespaced_type->queueClassLikesForScanning($codebase, $file_storage, $template_types);

        $assertion_type_parts = [];

        // an equality assertion holds one way: `=5` where the call returns true doesn't make it something else than 5
        // where it returns false
        foreach ($namespaced_type->getAtomicTypes() as $namespaced_type_part) {
            if ($is_negation) {
                if ($is_strict_equality) {
                    $assertion_type_parts[] = new IsNotIdentical($namespaced_type_part, is_negatable: false);
                } elseif ($is_loose_equality) {
                    $assertion_type_parts[] = new IsNotLooselyEqual($namespaced_type_part, is_negatable: false);
                } else {
                    $assertion_type_parts[] = new IsNotType($namespaced_type_part);
                }
            } else {
                if ($is_strict_equality) {
                    $assertion_type_parts[] = new IsIdentical($namespaced_type_part, is_negatable: false);
                } elseif ($is_loose_equality) {
                    $assertion_type_parts[] = new IsLooselyEqual($namespaced_type_part, is_negatable: false);
                } else {
                    $assertion_type_parts[] = new IsType($namespaced_type_part);
                }
            }
        }

        return $assertion_type_parts;
    }

    /**
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @param array<string, TypeAlias> $type_aliases
     * @param list<VariableTag> $docblock_params
     */
    private static function improveParamsFromDocblock(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        array &$template_types,
        array $docblock_params,
        PhpParser\Node\FunctionLike $function,
        bool $fake_method,
    ): void {
        $base = $classlike_storage ? $classlike_storage->name . '::' : '';

        $cased_method_id = $base . $storage->cased_name;

        $unused_docblock_params = [];

        foreach ($docblock_params as $docblock_param) {
            $param_name = $docblock_param['name'];
            $docblock_param_variadic = false;

            if (str_starts_with($param_name, '...')) {
                $docblock_param_variadic = true;
                $param_name = substr($param_name, 3);
            }

            $param_name = substr($param_name, 1);

            $param_offset = $storage->getParamOffset($param_name);
            $storage_param = $param_offset !== null ? $storage->params[$param_offset] : null;

            if (!$fake_method) {
                $docblock_type_location = new DocblockTypeLocation(
                    $file_scanner,
                    $docblock_param['start'],
                    $docblock_param['end'],
                    $docblock_param['line_number'],
                );
            } else {
                $docblock_type_location = new CodeLocation(
                    $file_scanner,
                    $function,
                    null,
                    false,
                    CodeLocation::FUNCTION_PHPDOC_METHOD,
                    null,
                );
            }

            if ($storage_param === null) {
                $param_location = new CodeLocation(
                    $file_scanner,
                    $function,
                    null,
                    true,
                    CodeLocation::FUNCTION_PARAM_VAR,
                    '$' . $param_name,
                    $docblock_param['line_number'],
                );

                $unused_docblock_params[$param_name] = $param_location;

                if (!$docblock_param_variadic || $storage->params || $file_scanner->will_analyze) {
                    continue;
                }

                $storage_param = new FunctionLikeParameter($param_name, false, is_optional: false, is_variadic: true);
                $storage_param->setFlag(FunctionLikeParameter::IS_DOCBLOCK_ONLY, true);

                $storage->addParam($storage_param);
            }

            try {
                $new_param_type = self::parseType(
                    $docblock_param['type'],
                    $aliases,
                    $template_types,
                    $type_aliases,
                    $classlike_storage,
                    from_docblock: true,
                    allow_purity_wildcard: true,
                );
            } catch (TypeParseTreeException $e) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    $e->getMessage() . ' in docblock for ' . $cased_method_id,
                    $docblock_type_location,
                );

                continue;
            }

            if (PurityWildcard::contains($new_param_type)) {
                // `Closure[_]`, at any depth (`array<Closure[_](): int>`): the function-like
                // inherits its purity from this parameter, through a purity template of its own
                $wildcard_template = PurityWildcard::templateName($param_name);
                $defining_id = 'fn-' . strtolower($cased_method_id);
                $wildcard_bound = new Union([new TCapabilities(Capabilities::ALL)]);

                $storage->template_types[$wildcard_template] = [$defining_id => $wildcard_bound];
                $template_types[$wildcard_template] = [$defining_id => $wildcard_bound];

                if (!in_array($wildcard_template, $storage->details?->purity_from_templates ?? [], true)) {
                    $storage->ownDetails()->purity_from_templates[] = $wildcard_template;
                }

                $new_param_type = PurityWildcard::bind($new_param_type, $wildcard_template, $defining_id);
            }

            $storage_param->setFlag(FunctionLikeParameter::HAS_DOCBLOCK_TYPE, true);

            /** @psalm-suppress UnusedMethodCall */
            $new_param_type->queueClassLikesForScanning(
                $codebase,
                $file_storage,
                $storage->template_types ?: [],
            );

            // a tag replaces the type of the previous one
            $storage_param->setDetail('int_keyed_docblock_type', null);

            // `@param T[] $x` of `...$x` is the type of $x. `T|T[]` and `T[]|null` are the type of each argument,
            // unless the native type refuses an array
            $other_types = array_diff_key($new_param_type->getAtomicTypes(), ['array' => true]);
            $native_type = $storage_param->signature_type;

            if (!$docblock_param_variadic
                && ($storage_param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0
                && $new_param_type->hasArray()
                && ($other_types === []
                    || ($native_type !== null
                        && !$native_type->hasMixed()
                        && !$native_type->hasArray()
                        && !$native_type->hasIterable()))
            ) {
                /**
                 * @var TArray|TKeyedArray
                 */
                $array_type = $new_param_type->getArray();

                if ($array_type instanceof TKeyedArray) {
                    $key_type = $array_type->getGenericKeyType();
                    $new_param_type = $array_type->getGenericValueType();
                } else {
                    [$key_type, $new_param_type] = $array_type->type_params;
                }

                if (array_all(
                    $key_type->getAtomicTypes(),
                    static fn(Atomic $atomic_key_type): bool => $atomic_key_type instanceof TInt,
                )) {
                    $storage_param->setDetail('int_keyed_docblock_type', $array_type->getId());
                }

                if ($other_types !== []) {
                    $new_param_type = TypeCombiner::combineDeclared([
                        ...array_values($new_param_type->getAtomicTypes()),
                        ...array_values($other_types),
                    ]);
                }
            }

            if (isset($docblock_param['description'])) {
                $storage_param->description = $docblock_param['description'];
            }

            if (!$storage_param->type
                || $storage_param->type->hasMixed()
                || ($storage->template_types && $new_param_type->getTemplateTypes() !== [])
            ) {
                if (($storage_param->flags & FunctionLikeParameter::IS_NULLABLE) !== 0
                    && !UnionTypeComparator::allowsNull($new_param_type)
                    && !$new_param_type->hasTemplate()
                ) {
                    $new_param_type = $new_param_type->getBuilder()->addType(new TNull())->freeze();
                }

                $config = Config::getInstance();

                if ($config->add_param_default_to_docblock_type
                    && $storage_param->default_type instanceof Union
                    && !$storage_param->default_type->hasMixed()
                    && (!$storage_param->type || !$storage_param->type->hasMixed())
                ) {
                    $new_param_type = Type::combineUnionTypes($new_param_type, $storage_param->default_type)
                        ->setTypes(TypeCombiner::combineDeclared([
                            ...array_values($new_param_type->getAtomicTypes()),
                            ...array_values($storage_param->default_type->getAtomicTypes()),
                        ])->getAtomicTypes());
                }

                // a part the native type has too is declared by the signature, not only by the docblock
                if ($storage_param->type && !$storage_param->type->hasMixed()) {
                    $native_atomic_types = $storage_param->type->getAtomicTypes();

                    foreach ($new_param_type->getAtomicTypes() as $key => $type) {
                        if (isset($native_atomic_types[$key])) {
                            /** @psalm-suppress InaccessibleProperty We just created this type */
                            $type->from_docblock = false;
                        }
                    }
                }

                $storage_param->type = $new_param_type;
                $storage_param->type_location = $docblock_type_location;
                continue;
            }

            $native_array = $storage_param->type->getAtomicTypes()['array'] ?? null;
            $docblock_array = $new_param_type->getAtomicTypes()['array'] ?? null;

            if ($native_array instanceof TArray
                && $docblock_array instanceof TArray
                && $docblock_array->type_params[0]->hasArrayKey()
            ) {
                /** @psalm-suppress InaccessibleProperty We just created this type */
                $docblock_array->type_params[0]->from_docblock = false;
            }

            $new_param_type = TypeHintResolver::markNativeParts($storage_param->type, $new_param_type);

            if (($storage_param->flags & FunctionLikeParameter::IS_NULLABLE) !== 0 && !UnionTypeComparator::allowsNull($new_param_type)) {
                $new_param_type = $new_param_type->getBuilder()->addType(new TNull())->freeze();
            }

            $storage_param->type = $new_param_type;
            $storage_param->type_location = $docblock_type_location;
        }

        $storage->setFlag(FunctionLikeStorage::HAS_UNDERTYPED_NATIVE_PARAMETERS, array_any(
            $storage->params,
            static fn(FunctionLikeParameter $p): bool => ($p->flags & FunctionLikeParameter::HAS_DOCBLOCK_TYPE) === 0 && (!$p->type || $p->type->hasArray()),
        ));
        $storage->setDetail('unused_docblock_parameters', $unused_docblock_params);
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $template_types
     */
    private static function handleReturn(
        Codebase $codebase,
        FunctionDocblockComment $docblock_info,
        string $docblock_return_type,
        bool $fake_method,
        FileScanner $file_scanner,
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        CodeLocation $location,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        string $cased_function_id,
        FileStorage $file_storage,
    ): void {
        if (!$fake_method
            && $docblock_info->return_type_line_number
            && $docblock_info->return_type_start
            && $docblock_info->return_type_end
        ) {
            $storage->return_type_location = new DocblockTypeLocation(
                $file_scanner,
                $docblock_info->return_type_start,
                $docblock_info->return_type_end,
                $docblock_info->return_type_line_number,
            );
        } else {
            $storage->return_type_location = new CodeLocation(
                $file_scanner,
                $stmt,
                null,
                false,
                !$fake_method
                    ? CodeLocation::FUNCTION_PHPDOC_RETURN_TYPE
                    : CodeLocation::FUNCTION_PHPDOC_METHOD,
                $docblock_info->return_type,
                $docblock_info->return_type_line_number && !$fake_method
                    ? $docblock_info->return_type_line_number
                    : null,
            );
        }

        try {
            [$storage->return_type, $template_types, $tokens] = self::parseConditionalType(
                $docblock_return_type,
                $aliases,
                $template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
                from_docblock: true,
            );

            if ($storage instanceof MethodStorage) {
                $storage->setFlag(FunctionLikeStorage::HAS_DOCBLOCK_RETURN_TYPE, true);

                // the type of `$this` is `static`, but the annotation also promises the receiver itself
                if ($docblock_return_type === '$this' && ($storage->flags & FunctionLikeStorage::IS_STATIC) === 0) {
                    $storage->setFlag(FunctionLikeStorage::RETURNS_THIS, true);
                }

                // a docblock declaring the result replaces the one of an earlier declaration, as in a stub
                $storage->setMethodDetail('this_member_return_type', $docblock_return_type !== '$this'
                    && !$fake_method
                    && ($storage->flags & FunctionLikeStorage::IS_STATIC) === 0
                    && str_contains($docblock_return_type, '$this')
                    && TypeParser::hasThisUnionMember($tokens)
                        ? $docblock_return_type
                        : null);

                $storage->setMethodDetail('conditional_this_return_type', null);
                $storage->setMethodDetail('conditional_this_docblock_return_type', null);

                if (!$fake_method
                    && ($storage->flags & FunctionLikeStorage::IS_STATIC) === 0
                    && $storage->return_type->isSingleAtomic()
                    && $storage->return_type->getSingleAtomic() instanceof TConditional
                    && array_any($tokens, static fn(array $token): bool => $token[0] === '$this')
                ) {
                    $receiver_template = ReturnsThisAnalyzer::RECEIVER_TEMPLATE;
                    $conditional_this_return_type = TypeParser::parseTokens(
                        array_map(
                            static function (array $token) use ($receiver_template): array {
                                if ($token[0] === '$this') {
                                    $token[0] = $receiver_template;
                                }

                                return $token;
                            },
                            $tokens,
                        ),
                        null,
                        $template_types + [$receiver_template => [$receiver_template => Type::getObject()]],
                        $type_aliases,
                        true,
                    );

                    if (ReturnAnalyzer::hasThisBranch($conditional_this_return_type)) {
                        $storage->setMethodDetail('conditional_this_return_type', $conditional_this_return_type);
                        $storage->setMethodDetail('conditional_this_docblock_return_type', $docblock_return_type);
                    }
                }
            }

            if ($storage->signature_return_type) {
                $storage->return_type = TypeHintResolver::markNativeParts(
                    $storage->signature_return_type,
                    $storage->return_type,
                );

                // if the signature type contains null, we add null into the final return type too
                if ($storage->signature_return_type->isNullable()
                    && !$storage->return_type->isNullable()
                    && !$storage->return_type->hasTemplate()
                    && !$storage->return_type->hasConditional()
                ) {
                    //don't add null to final type if signature type don't match the docblock type
                    // however, we can't check for the types that depend on class-likes (which may not be scanned yet)
                    // at this point (#6931), so we'll assume it's ok
                    if (self::dependsOnClassLikes($storage->return_type, $storage->signature_return_type)
                        || UnionTypeComparator::isContainedBy(
                            $codebase,
                            $storage->return_type,
                            $storage->signature_return_type,
                        )
                    ) {
                        $storage->return_type = $storage->return_type->getBuilder()->addType(new TNull())->freeze();
                    }
                }
            }

            // the @return of a constructor gives the type of the object it constructs, so it may only
            // name the class itself (with its template and purity arguments)
            if ($storage instanceof MethodStorage
                && $classlike_storage
                && ($classlike_storage->flags & ClassLikeStorage::IS_TRAIT) === 0
                && strtolower((string) $storage->cased_name) === '__construct'
            ) {
                foreach (NewAnalyzer::getConstructedAtomics($storage->return_type) as $atomic) {
                    $constructed_names = [strtolower($classlike_storage->name), 'self', 'static'];

                    if ($atomic instanceof TNamedObject
                        && !in_array(strtolower($atomic->value), $constructed_names, true)
                    ) {
                        $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                            'The @return of ' . $cased_function_id . ' must be the type of the object it constructs, '
                            . $classlike_storage->name . ', not ' . $atomic->getId(),
                            $location,
                        );
                        $storage->return_type = null;

                        return;
                    }
                }
            }

            /** @psalm-suppress UnusedMethodCall */
            $storage->return_type->queueClassLikesForScanning($codebase, $file_storage);
        } catch (TypeParseTreeException $e) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                $e->getMessage() . ' in docblock for ' . $cased_function_id,
                $location,
            );
        }

        self::addIgnoredReturnIssues($codebase, $docblock_info, $storage, $file_storage);

        if ($stmt->returnsByRef() && $storage->return_type) {
            /** @psalm-suppress InaccessibleProperty We just created this type */
            $storage->return_type->by_ref = true;
        }

        $storage->return_type_description = $docblock_info->return_type_description;
    }

    /**
     * Applies `@psalm-ignore-nullable-return` and `@psalm-ignore-falsable-return`
     */
    private static function addIgnoredReturnIssues(
        Codebase $codebase,
        FunctionDocblockComment $docblock_info,
        FunctionLikeStorage $storage,
        FileStorage $file_storage,
    ): void {
        if ($storage->return_type === null) {
            return;
        }

        $ignored_issues = [];

        // we make sure we only add ignore flag for internal stubs if the config is set to true
        if ($docblock_info->ignore_nullable_return
            && ($codebase->config->ignore_internal_nullable_issues
                || !in_array($file_storage->file_path, $codebase->config->internal_stubs, true))
        ) {
            $ignored_issues['ignore_nullable_issues'] = true;
        }

        if ($docblock_info->ignore_falsable_return
            && ($codebase->config->ignore_internal_falsable_issues
                || !in_array($file_storage->file_path, $codebase->config->internal_stubs, true))
        ) {
            $ignored_issues['ignore_falsable_issues'] = true;
        }

        // a copy: a stubbed method or a property hook may share this instance with other declarations
        $return_type = $storage->return_type->setProperties($ignored_issues);

        // the same instance tells that no docblock declares the return type
        if ($storage->signature_return_type === $storage->return_type) {
            $storage->signature_return_type = $return_type;
        }

        $storage->return_type = $return_type;
    }

    /**
     * Whether comparing a docblock type with a signature type takes the storage of class-likes (or the constants of
     * files), which may not be scanned yet: the types in an array or an iterable don't, as any of them is contained
     * by those of a signature type, but the keys of an array have to be array keys.
     *
     * @psalm-pure
     */
    private static function dependsOnClassLikes(Union $type, Union $signature_type): bool
    {
        if ($type->hasObjectType()) {
            return true;
        }

        foreach ($type->getAtomicTypes() as $atomic_type) {
            if (TypeParser::hasUnresolvedReference($atomic_type)) {
                return true;
            }

            // Traversable, compared with the class of the signature
            if ($atomic_type instanceof TIterable && $signature_type->hasObjectType()) {
                return true;
            }

            if (!$atomic_type instanceof TArray && !$atomic_type instanceof TKeyedArray) {
                continue;
            }

            // the method of a class, or not
            if ($signature_type->getCallableTypes() !== []) {
                return true;
            }

            $key_type = $atomic_type instanceof TArray
                ? $atomic_type->type_params[0]
                : $atomic_type->fallback_params[0] ?? null;

            if ($key_type !== null && self::dependsOnClassLikes($key_type, $signature_type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<TaintFlowAnnotation|string> $flows
     */
    private static function handleTaintFlow(
        array $flows,
        FunctionLikeStorage $storage,
        Aliases $aliases,
        ?ClassLikeStorage $classlike_storage,
    ): void {
        foreach ($flows as $flow) {
            // a malformed one is reported by addTaintAnnotations()
            if (is_string($flow)) {
                continue;
            }

            if ($flow->isOfProperty()) {
                // one of a function-like without `$this` is reported by addTaintAnnotations()
                if ($storage instanceof MethodStorage && ($storage->flags & FunctionLikeStorage::IS_STATIC) === 0) {
                    ReceiverPropertyTaints::addFlow($storage, $flow);
                }
            } elseif ($flow->kind === TaintFlowAnnotation::STORE_WRITE
                || $flow->kind === TaintFlowAnnotation::STORE_READ
            ) {
                TaintStore::addFlow($storage, $flow, $aliases, $classlike_storage?->name);
            } elseif ($flow->kind === TaintFlowAnnotation::RETURN) {
                foreach ($flow->sources as $source_param) {
                    if ($source_param === 'this') {
                        $storage->setTaint('return_source_this', $flow->path_type);
                        continue;
                    }

                    // what the callable given to the parameter returns
                    $returns = str_ends_with($source_param, '()');
                    $source_offset = $storage->getParamOffset($returns ? substr($source_param, 0, -2) : $source_param);

                    if ($source_offset === null) {
                        continue;
                    }

                    if ($returns) {
                        $storage->ownTaints()->return_source_callable_params[$source_offset] = $flow->path_type;
                    } else {
                        $storage->ownTaints()->return_source_params[$source_offset] = DecodingCalls::getDeclaredPathType(
                            ($classlike_storage ? $classlike_storage->name . '::' : '') . $storage->cased_name,
                            $flow->path_type,
                        );
                    }
                }
            } elseif ($flow->kind === TaintFlowAnnotation::CALLABLE_ARGUMENTS) {
                $callable_offset = $flow->callable_param !== null
                    ? $storage->getParamOffset($flow->callable_param)
                    : null;

                if ($callable_offset === null) {
                    continue;
                }

                foreach ($flow->sources as $source_param) {
                    // the object the method is called on
                    if ($source_param === 'this') {
                        $storage->ownTaints()->callable_param_argument_this_sources[$callable_offset] = $flow->path_type;

                        continue;
                    }

                    // what the callables given to the parameter return
                    $returns = str_ends_with($source_param, '()');
                    $source_offset = $storage->getParamOffset($returns ? substr($source_param, 0, -2) : $source_param);

                    if ($source_offset === null) {
                        continue;
                    }

                    if ($returns) {
                        $storage->ownTaints()->callable_param_argument_callable_sources[$callable_offset][$source_offset]
                            = $flow->path_type;
                    } else {
                        $storage->ownTaints()->callable_param_argument_sources[$callable_offset][$source_offset] = $flow->path_type;
                    }
                }
            } elseif ($flow->proxy_function !== null) {
                $call_params = [];
                foreach ($flow->sources as $source_param) {
                    $source_offset = $storage->getParamOffset($source_param);

                    if ($source_offset !== null) {
                        $call_params[] = $source_offset;
                    }
                }

                $storage->ownDetails()->proxy_calls[] = [
                    'fqn' => $flow->proxy_function,
                    'params' => $call_params,
                    'return' => $flow->proxy_returns,
                ];
            }
        }
    }

    /**
     * Adds the conditional types of `@psalm-taint-escape (...)` and `@psalm-taint-sink (...) $param` to $storage, and
     * returns what is wrong with the annotations
     *
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @return list<string>
     */
    private static function handleTaintConditionals(
        Codebase $codebase,
        FunctionDocblockComment $docblock_info,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $classlike_storage,
        string $cased_function_id,
        FileStorage $file_storage,
        CodeLocation $location,
    ): array {
        $invalid = [];
        $parse = static fn(string $conditional, string $what): ?Union => self::parseTaintConditional(
            $codebase,
            $aliases,
            $conditional,
            $what,
            $template_types,
            $type_aliases,
            $storage,
            $classlike_storage,
            $cased_function_id,
            $file_storage,
            $location,
        );

        foreach ($docblock_info->conditionally_removed_taints as $removed_taint) {
            $conditional = $parse($removed_taint, 'Escaped taint');

            if ($conditional !== null) {
                $storage->ownTaints()->conditionally_removed_taints[] = $conditional;
            }
        }

        foreach ($docblock_info->conditional_taint_sources as $source) {
            $conditional = $parse($source, 'The taint of a source');

            if ($conditional !== null) {
                $storage->ownTaints()->conditional_taint_sources[] = $conditional;
            }
        }

        foreach ($docblock_info->conditional_taint_sink_params as $sink_param) {
            $sink_offset = $storage->getParamOffset(substr($sink_param['name'], 1));

            if ($sink_offset === null) {
                $invalid[] = '@psalm-taint-sink names ' . $sink_param['name']
                    . ', which is not a parameter';

                continue;
            }

            $conditional = $parse($sink_param['type'], 'The taint of a sink');

            if ($conditional !== null) {
                $storage->params[$sink_offset]->setFlag(FunctionLikeParameter::DECLARES_SINKS, true);
                $storage->ownTaints()->conditional_taint_sinks[] = ['param' => $sink_offset, 'type' => $conditional];
            }
        }

        return $invalid;
    }

    /**
     * The conditional type of the taints of `@psalm-taint-escape (...)` or `@psalm-taint-sink (...) $param`, whose
     * parameters it names become templates the calls resolve, or null when it isn't one (reported)
     *
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $template_types
     */
    private static function parseTaintConditional(
        Codebase $codebase,
        Aliases $aliases,
        string $conditional,
        string $what,
        array $template_types,
        array $type_aliases,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $classlike_storage,
        string $cased_function_id,
        FileStorage $file_storage,
        CodeLocation $location,
    ): ?Union {
        try {
            [$type] = self::parseConditionalType(
                $conditional,
                $aliases,
                $template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
            );

            /** @psalm-suppress UnusedMethodCall */
            $type->queueClassLikesForScanning($codebase, $file_storage);

            if (!$type->getSingleAtomic() instanceof TConditional) {
                throw new TypeParseTreeException($what . ' must be a conditional');
            }

            return $type;
        } catch (TypeParseTreeException $e) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                $e->getMessage() . ' in docblock for ' . $cased_function_id,
                $location,
            );

            return null;
        }
    }

    /**
     * What is wrong with the `@psalm-flow` annotation $flow: it names a parameter (`$name`) that isn't one of
     * $param_names, or a property of `$this` in a function-like without it
     *
     * @param array<string, FunctionLikeParameter> $param_names
     * @return non-empty-string|null
     * @psalm-pure
     */
    private static function getInvalidFlow(
        TaintFlowAnnotation $flow,
        array $param_names,
        bool $has_this,
    ): ?string {
        if (!$has_this && $flow->isOfProperty()) {
            return '@psalm-flow names a property of $this, which only a method that is not static has';
        }

        if (!$has_this && in_array('this', $flow->sources, true)) {
            return '@psalm-flow names $this, which only a method that is not static has';
        }

        foreach ($flow->getParamNames() as $name) {
            if ($name !== 'this' && !isset($param_names[$name])) {
                return '@psalm-flow names $' . $name . ', which is not a parameter';
            }
        }

        return null;
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $template_types
     */
    private static function handleAssertions(
        FunctionDocblockComment $docblock_info,
        FunctionLikeStorage $storage,
        Codebase $codebase,
        FileStorage $file_storage,
        Aliases $aliases,
        CodeLocation $location,
        array $template_types,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
    ): void {
        $get_assertions =
            /**
             * @param array<int, array{type: string, param_name: string}> $docblock_assertions
             * @return list<Possibilities>
             */
            static fn(array $docblock_assertions): array => self::getAssertions(
                $docblock_assertions,
                $codebase,
                $file_storage,
                $aliases,
                $location,
                $storage,
                $template_types,
                $type_aliases,
                $classlike_storage,
            );

        if ($docblock_info->assertions) {
            $storage->setDetail('assertions', $get_assertions($docblock_info->assertions));
        }

        if ($docblock_info->if_true_assertions) {
            $storage->setDetail('if_true_assertions', $get_assertions($docblock_info->if_true_assertions));
        }

        if ($docblock_info->if_false_assertions) {
            $storage->setDetail('if_false_assertions', $get_assertions($docblock_info->if_false_assertions));
        }
    }

    /**
     * A return type `($value is int ? true : false)` asserts what `@psalm-assert-if-true int $value` does, and
     * `($value is int ? void : never)` what `@psalm-assert int $value` does, unless the docblock asserts on $value
     */
    private static function addAssertionsOfConditionalReturnType(
        FunctionLikeStorage $storage,
        FunctionDocblockComment $docblock_info,
    ): void {
        $conditional = $storage->return_type?->isSingleAtomic() ? $storage->return_type->getSingleAtomic() : null;

        if (!$conditional instanceof TConditional
            || $conditional->subject_type !== null
            || !str_starts_with($conditional->param_name, 'TGeneratedFromParam')
        ) {
            return;
        }

        $offset = (int) substr($conditional->param_name, strlen('TGeneratedFromParam'));
        $param = $storage->params[$offset] ?? null;

        // what the function does to a reference, or how arguments are collected, is not what the condition is on
        if ($param === null || ($param->flags & FunctionLikeParameter::BY_REF) !== 0 || ($param->flags & FunctionLikeParameter::IS_VARIADIC) !== 0) {
            return;
        }

        // those inferred from the body of an assert*() function are replaced by the ones the docblock writes
        $docblock_assertions = $docblock_info->assertions !== [] ? ($storage->details?->assertions ?? []) : [];

        foreach ([$docblock_assertions, $storage->details?->if_true_assertions ?? [], $storage->details?->if_false_assertions ?? []] as $rules) {
            foreach ($rules as $rule) {
                if ($rule->var_id === $offset || str_starts_with((string) $rule->var_id, $offset . ':')) {
                    return;
                }
            }
        }

        $is_types = [];
        $is_not_types = [];

        foreach ($conditional->conditional_type->getAtomicTypes() as $atomic) {
            $is_types[] = new IsType($atomic);
            $is_not_types[] = new Possibilities($offset, [new IsNotType($atomic)]);
        }

        if ($conditional->if_type->isTrue() && $conditional->else_type->isFalse()) {
            $storage->ownDetails()->if_true_assertions[] = new Possibilities($offset, $is_types);
            $storage->setDetail('if_false_assertions', [...($storage->details?->if_false_assertions ?? []), ...$is_not_types]);
        } elseif ($conditional->if_type->isFalse() && $conditional->else_type->isTrue()) {
            $storage->setDetail('if_true_assertions', [...($storage->details?->if_true_assertions ?? []), ...$is_not_types]);
            $storage->ownDetails()->if_false_assertions[] = new Possibilities($offset, $is_types);
        } elseif ($conditional->if_type->isVoid() && $conditional->else_type->isNever()) {
            $storage->ownDetails()->assertions[] = new Possibilities($offset, $is_types);
        } elseif ($conditional->if_type->isNever() && $conditional->else_type->isVoid()) {
            $storage->setDetail('assertions', [...($storage->details?->assertions ?? []), ...$is_not_types]);
        }
    }

    /**
     * @param array<int, array{type: string, param_name: string}> $docblock_assertions
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @param array<string, TypeAlias> $type_aliases
     * @return list<Possibilities>
     */
    private static function getAssertions(
        array $docblock_assertions,
        Codebase $codebase,
        FileStorage $file_storage,
        Aliases $aliases,
        CodeLocation $location,
        FunctionLikeStorage $storage,
        array $template_types,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
    ): array {
        $assertions = [];

        foreach ($docblock_assertions as $assertion) {
            // only a call on `$this` given arguments is supported: another one is reported where it is applied
            if (str_ends_with($assertion['param_name'], ')')
                && !str_ends_with($assertion['param_name'], '()')
                && preg_match('/^\$?this->/', $assertion['param_name']) === 1
            ) {
                $call_target = self::getCallTargetWithArgumentOffsets($storage, $location, $assertion['param_name']);

                if ($call_target === null) {
                    continue;
                }

                $assertion['param_name'] = $call_target;
            }

            $assertion_type_parts = self::getAssertionParts(
                $codebase,
                $file_storage,
                $aliases,
                $location,
                $storage,
                $assertion['type'],
                $template_types,
                $type_aliases,
                $classlike_storage,
            );

            if (!$assertion_type_parts) {
                continue;
            }

            if ($assertion['param_name'] === FunctionLikeDocblockParser::PHP_SAPI_ASSERTION_TARGET) {
                $assertions[] = new Possibilities(Context::PHP_SAPI_VAR_ID, $assertion_type_parts);
                continue;
            }

            $offset_target = self::getArrayOffsetTarget($storage, $location, $assertion['param_name']);

            if ($offset_target !== null) {
                $assertions[] = new Possibilities($offset_target, $assertion_type_parts);
                continue;
            }

            foreach ($storage->params as $i => $param) {
                if ($param->name === $assertion['param_name']) {
                    $assertions[] = new Possibilities($i, $assertion_type_parts);
                    continue 2;
                }

                if (str_starts_with($assertion['param_name'], $param->name.'->')) {
                    $assertions[] = new Possibilities(
                        substr_replace($assertion['param_name'], (string) $i, 0, strlen($param->name)),
                        $assertion_type_parts,
                    );
                    continue 2;
                }

                if (self::isOffsetOfParameter($param, $assertion['param_name'])) {
                    $assertions[] = new Possibilities($i . ':' . $assertion['param_name'], $assertion_type_parts);
                    continue 2;
                }
            }

            $assertions[] = new Possibilities(
                (!str_contains($assertion['param_name'], '$') ? '$' : '') . $assertion['param_name'],
                $assertion_type_parts,
            );
        }

        return $assertions;
    }

    /**
     * The target `$this->get($key, 'a')` of an assertion on what a method returns for some arguments, with `#<offset>`
     * in place of each parameter among them, so a call can put its arguments there
     * ({@see CallAnalyzer::getAssertionWithArguments()}), and each literal written as the id of a call writes it
     */
    private static function getCallTargetWithArgumentOffsets(
        FunctionLikeStorage $storage,
        CodeLocation $location,
        string $target,
    ): ?string {
        $call_start = (int) strrpos($target, '(');
        $arguments = [];

        foreach (explode(',', substr($target, $call_start + 1, -1)) as $argument) {
            $argument = trim($argument);

            if (preg_match('/^\$(\w+)$/', $argument, $matches) === 1
                && ($offset = $storage->getParamOffset($matches[1])) !== null
            ) {
                $arguments[] = '#' . $offset;
            } elseif (preg_match('/^\d+$/', $argument) === 1) {
                $arguments[] = (string) (int) $argument;
            } elseif (preg_match('/^([\'"])(.*)\1$/s', $argument, $matches) === 1
                && ($string_id = ExpressionIdentifier::getMethodCallStringArgumentId($matches[2])) !== null
            ) {
                $arguments[] = $string_id;
            } elseif (in_array(strtolower($argument), ['true', 'false', 'null'], true)) {
                $arguments[] = strtolower($argument);
            } else {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    'Assertion on $' . $target . ' needs each argument to be a parameter or a literal',
                    $location,
                );

                return null;
            }
        }

        return substr($target, 0, $call_start) . '(' . implode(', ', $arguments) . ')';
    }

    /**
     * An assertion on a literal offset of a parameter. A variadic parameter's offsets are the collected arguments, and
     * an offset given by a variable is handled by {@see getArrayOffsetTarget()}.
     *
     * @psalm-mutation-free
     */
    private static function isOffsetOfParameter(FunctionLikeParameter $param, string $target): bool
    {
        return ($param->flags & FunctionLikeParameter::IS_VARIADIC) === 0
            && str_starts_with($target, $param->name . '[')
            && !str_contains($target, '[$');
    }

    /**
     * The target `$array[$key]` of an assertion on the offset of a parameter that another parameter holds, as
     * `<index of $array>:<name of $array>[<index of $key>:<name of $key>]`, so a call can pass them by name
     */
    private static function getArrayOffsetTarget(
        FunctionLikeStorage $storage,
        CodeLocation $location,
        string $param_name,
    ): ?string {
        if (preg_match('/^(\w+)\[\$(\w+)\]$/', $param_name, $matches) !== 1) {
            return null;
        }

        $array_index = $storage->getParamOffset($matches[1]);
        $key_index = $storage->getParamOffset($matches[2]);

        if ($array_index === null || $key_index === null) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                'Assertion on ' . $param_name . ' needs both of its variables to be parameters',
                $location,
            );

            return null;
        }

        return $array_index . ':' . $matches[1] . '[' . $key_index . ':' . $matches[2] . ']';
    }

    /**
     * Handles `@param-out`, `@param-closure-this`, `@psalm-self-out` and `@psalm-if-this-is`.
     *
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @return array<string, non-empty-array<string, Union>>
     */
    private static function handleOutAndThisTags(
        FunctionDocblockComment $docblock_info,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        string $cased_function_id,
        FileScanner $file_scanner,
        PhpParser\Node\FunctionLike $stmt,
        CodeLocation $location,
        FunctionLikeStorage $storage,
        Codebase $codebase,
        FileStorage $file_storage,
        ?ClassLikeStorage $classlike_storage,
    ): array {
        foreach ([
            [$docblock_info->params_out, false],
            [$docblock_info->params_closure_this, true],
        ] as [$docblock_params, $is_closure_this]) {
            foreach ($docblock_params as $docblock_param) {
                self::handleParamTag(
                    $docblock_param,
                    $aliases,
                    $template_types,
                    $type_aliases,
                    $cased_function_id,
                    $location,
                    $storage,
                    $codebase,
                    $file_storage,
                    $classlike_storage,
                    $is_closure_this,
                );
            }
        }

        if (!$storage instanceof MethodStorage) {
            return $template_types;
        }

        if ($docblock_info->self_out) {
            try {
                [$storage->ownMethodDetails()->self_out_type, $template_types] = self::parseConditionalType(
                    $docblock_info->self_out['type'],
                    $aliases,
                    $template_types,
                    $type_aliases,
                    $storage,
                    $classlike_storage,
                    $cased_function_id,
                );

                /** @psalm-suppress UnusedMethodCall */
                $storage->method_details?->self_out_type->queueClassLikesForScanning(
                    $codebase,
                    $file_storage,
                    $storage->template_types ?? [],
                );

                $storage->ownMethodDetails()->self_out_type_location = new CodeLocation(
                    $file_scanner,
                    $stmt,
                    null,
                    true,
                    null,
                    null,
                    $docblock_info->self_out['line_number'],
                );
            } catch (TypeParseTreeException $e) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    $location,
                );
            }
        }

        if ($docblock_info->if_this_is !== null) {
            try {
                $storage->setMethodDetail('if_this_is_type', self::parseType(
                    $docblock_info->if_this_is,
                    $aliases,
                    $template_types,
                    $type_aliases,
                    $classlike_storage,
                ));

                /** @psalm-suppress UnusedMethodCall */
                $storage->method_details?->if_this_is_type->queueClassLikesForScanning(
                    $codebase,
                    $file_storage,
                    $storage->template_types ?? [],
                );
            } catch (TypeParseTreeException $e) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    $location,
                );
            }
        }

        return $template_types;
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @param VariableTag $docblock_param
     */
    private static function handleParamTag(
        array $docblock_param,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        string $cased_function_id,
        CodeLocation $location,
        FunctionLikeStorage $storage,
        Codebase $codebase,
        FileStorage $file_storage,
        ?ClassLikeStorage $classlike_storage,
        bool $is_closure_this,
    ): void {
        try {
            $param_type = self::parseType(
                $docblock_param['type'],
                $aliases,
                $template_types,
                $type_aliases,
                $classlike_storage,
            );
        } catch (TypeParseTreeException $e) {
            $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                $e->getMessage() . ' in docblock for ' . $cased_function_id,
                $location,
            );

            return;
        }

        /** @psalm-suppress UnusedMethodCall */
        $param_type->queueClassLikesForScanning(
            $codebase,
            $file_storage,
            $storage->template_types ?? [],
        );

        $param_offset = $storage->getParamOffset(substr($docblock_param['name'], 1));

        if ($param_offset === null) {
            return;
        }

        if ($is_closure_this) {
            $storage->params[$param_offset]->setDetail('closure_this_type', $param_type);
        } else {
            $storage->params[$param_offset]->setDetail('out_type', $param_type);
        }
    }

    /**
     * @param array<string, non-empty-array<string, Union>> $template_types the ones declared around the function-like
     * @param array<string, TypeAlias> $type_aliases
     * @return array<string, non-empty-array<string, Union>>
     */
    private static function handleTemplates(
        FunctionLikeStorage $storage,
        FunctionDocblockComment $docblock_info,
        Aliases $aliases,
        array $template_types,
        array $type_aliases,
        CodeLocation $location,
        string $cased_function_id,
        Codebase $codebase,
        FileStorage $file_storage,
        ?ClassLikeStorage $classlike_storage,
    ): array {
        $storage->template_types = [];

        $defining_id = 'fn-' . strtolower($cased_function_id);

        // several files may declare the function, each conditionally and with a lower bound of its own
        if ($storage instanceof FunctionStorage
            && !str_ends_with($cased_function_id, ':closure')
            && array_any(
                $docblock_info->templates,
                static fn(TemplateTag $template): bool => $template->lower_bound !== null,
            )
        ) {
            $defining_id .= '@' . $codebase->config->shortenFileName($file_storage->file_path);
        }

        $template_names = array_column($docblock_info->templates, 'name');
        // a bound may name a template declared after it
        $declared_template_types = array_fill_keys($template_names, [$defining_id => Type::getMixed()]);
        $dependent_bounds = [];

        foreach ($docblock_info->templates as $template) {
            $template_name = $template->name;
            $template_type = Type::getMixed();

            if ($template->upper_bound !== null) {
                if (trim($template->upper_bound) === '') {
                    $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                        'Template ' . $template_name . ' missing as type',
                        $location,
                    );
                } else {
                    try {
                        $type_string = ClassLikeDocblockParser::getTagType($template->upper_bound);
                        $other_templates = array_map(
                            preg_quote(...),
                            array_diff($template_names, [$template_name]),
                        );

                        if ($other_templates !== []
                            && preg_match('/\\b(?:' . implode('|', $other_templates) . ')\\b/', $type_string)
                        ) {
                            $dependent_bounds[$template_name] = $type_string;
                        }

                        $template_type = FromDocblockSetter::markResources(self::parseType(
                            $type_string,
                            $aliases,
                            $storage->template_types + $template_types + $declared_template_types,
                            $type_aliases,
                            $classlike_storage,
                        ));
                    } catch (DocblockParseException | TypeParseTreeException $e) {
                        $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                            'Template ' . $template_name . ' has invalid as type - ' . $e->getMessage(),
                            $location,
                        );
                    }
                }
            }

            if (isset($template_types[$template_name])) {
                $storage->ownDetails()->docblock_issues[] = new InvalidDocblock(
                    'Duplicate template param ' . $template_name . ' in docblock for '
                    . $cased_function_id,
                    $location,
                );
            } else {
                $storage->template_types[$template_name] = [$defining_id => $template_type];
            }
        }

        $storage->template_types = self::boundTemplatesBySignature(
            $storage->template_types,
            $storage->params,
            $storage->signature_return_type,
            $docblock_info,
            $defining_id,
        );

        $storage->template_types = self::boundTemplatesByClassStrings(
            $storage->template_types,
            $docblock_info->params,
            $defining_id,
        );

        // a bound read another template before that template's own bound was final
        for ($pass = count($dependent_bounds); $pass > 0; $pass--) {
            $settled = true;

            foreach ($dependent_bounds as $template_name => $type_string) {
                if (!isset($storage->template_types[$template_name])) {
                    continue;
                }

                try {
                    $bound = FromDocblockSetter::markResources(self::parseType(
                        $type_string,
                        $aliases,
                        $storage->template_types + $template_types,
                        $type_aliases,
                        $classlike_storage,
                    ));
                } catch (TypeParseTreeException) {
                    continue;
                }

                if ($bound->getId() !== $storage->template_types[$template_name][$defining_id]->getId()) {
                    $storage->template_types[$template_name][$defining_id] = $bound;
                    $settled = false;
                }
            }

            if ($settled) {
                break;
            }
        }

        [$template_defaults, $template_default_locations, $default_issues]
            = TemplateDefaults::parseDefaults(
                $docblock_info->templates,
                $storage->template_types,
                $storage->template_types + $template_types,
                array_fill_keys($docblock_info->purity_templates, true),
                $aliases,
                $type_aliases,
                $classlike_storage && ($classlike_storage->flags & ClassLikeStorage::IS_TRAIT) === 0 ? $classlike_storage->name : null,
                $classlike_storage?->parent_class,
                $location,
                $cased_function_id,
                new TypeScanner($codebase->scanner, $file_storage, $storage->template_types),
            );
        $storage->setDetail('template_defaults', $template_defaults);
        $storage->setDetail('template_default_locations', $template_default_locations);
        $storage->setDetail('docblock_issues', [...($storage->details?->docblock_issues ?? []), ...$default_issues]);

        // a stub declaring the templates of a function-like it overrides replaces their lower bounds too
        [$lower_bounds, $lower_bound_issues] = TemplateLowerBoundDeclaration::parse(
            $docblock_info->templates,
            $storage->template_types,
            $storage->template_types + $template_types,
            $aliases,
            $type_aliases,
            $classlike_storage && ($classlike_storage->flags & ClassLikeStorage::IS_TRAIT) === 0 ? $classlike_storage->name : null,
            $classlike_storage?->parent_class,
            $location,
            $cased_function_id,
            new TypeScanner($codebase->scanner, $file_storage, $storage->template_types),
        );
        $storage->setDetail('type_template_lower_bounds', $lower_bounds);
        $storage->setDetail('docblock_issues', [...($storage->details?->docblock_issues ?? []), ...$lower_bound_issues]);

        return array_merge($template_types, $storage->template_types);
    }

    /**
     * A template a parameter is the class-string of can only be an object. A `class-string<T>|null` or a
     * `list<class-string<T>>` doesn't say so, as null and an empty list leave the template to the other parameters
     *
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @param list<VariableTag> $docblock_params
     * @return array<string, non-empty-array<string, Union>>
     * @psalm-pure
     */
    private static function boundTemplatesByClassStrings(
        array $template_types,
        array $docblock_params,
        string $defining_id,
    ): array {
        foreach ($docblock_params as $docblock_param) {
            if (preg_match('/^(?:class|interface|enum)-string<\s*([^\s<>]+)\s*>$/', $docblock_param['type'], $matches)
                && ($template_types[$matches[1]][$defining_id] ?? null)?->isMixed()
            ) {
                $template_types[$matches[1]][$defining_id] = Type::getObject();
            }
        }

        return $template_types;
    }

    /**
     * A template without bound nor default can only hold values of the native type of the parameters it types,
     * when it types them alone and they share one native type, and a value it returns has the native return type
     *
     * @psalm-capabilities read-props
     * @param array<string, non-empty-array<string, Union>> $template_types
     * @param list<FunctionLikeParameter> $params
     * @return array<string, non-empty-array<string, Union>>
     */
    private static function boundTemplatesBySignature(
        array $template_types,
        array $params,
        ?Union $signature_return_type,
        FunctionDocblockComment $docblock_info,
        string $defining_id,
    ): array {
        $signature_params = [];

        foreach ($params as $param) {
            $signature_params[$param->name] = $param;
        }

        $return_bound = $docblock_info->return_type !== null
            && $signature_return_type !== null
            && !$signature_return_type->by_ref
            && !$signature_return_type->isVoid()
            && !$signature_return_type->isNever()
            && !$signature_return_type->isMixed()
            // the class `static` stands for depends on the call
            && !$signature_return_type->hasStaticObject()
            ? $signature_return_type
            : null;

        foreach ($docblock_info->templates as $template) {
            $template_name = $template->name;

            if ($template->default !== null
                || !isset($template_types[$template_name][$defining_id])
                || !$template_types[$template_name][$defining_id]->isVanillaMixed()
            ) {
                continue;
            }

            $template_regex = '/(?<![\w\\\\$-])' . preg_quote($template_name, '/') . '(?![\w\\\\-])/';
            $bound = null;

            foreach ($docblock_info->params as $docblock_param) {
                if (!preg_match($template_regex, $docblock_param['type'])) {
                    continue;
                }

                $param = $signature_params[ltrim($docblock_param['name'], '.$')] ?? null;

                if (trim($docblock_param['type']) !== $template_name
                    || $param === null
                    || $param->signature_type === null
                    || ($bound !== null && $bound->getId() !== $param->signature_type->getId())
                ) {
                    $bound = null;
                    break;
                }

                $bound = $param->signature_type;
            }

            if ($bound === null
                && $return_bound !== null
                && trim((string) $docblock_info->return_type) === $template_name
            ) {
                $bound = $return_bound;
            }

            if ($bound !== null && !$bound->isMixed()) {
                $template_types[$template_name][$defining_id] = $bound;
            }
        }

        return $template_types;
    }

    private static function handleUnexpectedTags(
        FunctionDocblockComment $docblock_info,
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        FileScanner $file_scanner,
        string $cased_function_id,
    ): void {
        foreach ($docblock_info->unexpected_tags as $tag => $details) {
            foreach ($details['lines'] as $line) {
                $tag_location = new CodeLocation(
                    $file_scanner,
                    $stmt,
                    null,
                    true,
                    null,
                    null,
                    $line,
                );

                $message = 'Docblock tag @' . $tag . ' is not recognized in the function docblock '
                    . 'for ' . $cased_function_id;

                if (isset($details['suggested_replacement'])) {
                    $message .= ', did you mean to use @' . $details['suggested_replacement'] . '?';
                }

                $storage->ownDetails()->docblock_issues[] = new PossiblyInvalidDocblockTag($message, $tag_location);
            }
        }
    }
}
