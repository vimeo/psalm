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
use Psalm\Internal\Analyzer\Statements\Expression\Call\Method\MethodCallPurityAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\NewAnalyzer;
use Psalm\Internal\Analyzer\Statements\ReturnAnalyzer;
use Psalm\Internal\Codebase\DatabaseTaints;
use Psalm\Internal\Codebase\DecodingCalls;
use Psalm\Internal\Codebase\ReceiverPropertyTaints;
use Psalm\Internal\Codebase\TaintFlowAnnotation;
use Psalm\Internal\Codebase\TaintFlowGraph;
use Psalm\Internal\Codebase\TaintStore;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\FunctionDocblockComment;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\ParseTreeCreator;
use Psalm\Internal\Type\PurityArguments;
use Psalm\Internal\Type\PurityWildcard;
use Psalm\Internal\Type\TemplateDefaults;
use Psalm\Internal\Type\TypeAlias;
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
use Psalm\Storage\MethodStorage;
use Psalm\Storage\NamedArguments;
use Psalm\Storage\Possibilities;
use Psalm\Type;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TCapabilities;
use Psalm\Type\Atomic\TConditional;
use Psalm\Type\Atomic\TIterable;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Union;

use function array_any;
use function array_column;
use function array_diff;
use function array_diff_key;
use function array_fill_keys;
use function array_filter;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_string;
use function ltrim;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function substr_replace;
use function trim;

use const PREG_UNMATCHED_AS_NULL;

/**
 * @internal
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
     */
    private static function scanThrows(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        FunctionLikeStorage $storage,
        FunctionDocblockComment $docblock_info,
        array $template_types,
    ): void {
        $templates_by_bound = [];
        $declared_classes = [];

        foreach ($docblock_info->throws as [$throw, $offset, $line]) {
            $throw_location = new DocblockTypeLocation(
                $file_scanner,
                $offset,
                $offset + strlen($throw),
                $line,
            );

            // Template parameters are not tracked for thrown exceptions,
            // so `@throws Foo<Bar>` is treated like `@throws Foo`
            $throw_classes = CommentAnalyzer::sanitizeDocblockType($throw);
            $throw_classes = preg_replace('/<(?:[^<>]++|(?R))*+>/', '', $throw_classes) ?? $throw_classes;
            // the parentheses of `(A&B)|C` only group: `&` binds tighter than `|`
            $throw_classes = str_replace(['(', ')'], '', $throw_classes);

            foreach (explode('|', $throw_classes) as $throw_union_part) {
                $throw_union_part = trim($throw_union_part);

                // a template stands for the classes of its bound, each thrown on its own
                if (isset($template_types[$throw_union_part])) {
                    foreach ($template_types[$throw_union_part] as $defining_entity => $bound) {
                        foreach (self::getClassesOfThrownTemplateBound($bound) as $exception_fqcln) {
                            $storage->throws[$exception_fqcln] = true;
                            $storage->throw_locations[$exception_fqcln] = $throw_location;
                            $storage->throws_alone[$exception_fqcln] = true;
                            $templates_by_bound[$exception_fqcln][] = [$throw_union_part, $defining_entity];
                        }
                    }

                    continue;
                }

                // an exception of an intersection type (`A&B`) is thrown as each of its types
                $throw_group = [];

                foreach (explode('&', $throw_union_part) as $throw_class) {
                    $throw_class = trim($throw_class);

                    if ($throw_class === '') {
                        continue;
                    }

                    if (isset($template_types[$throw_class])) {
                        $exception_fqclns = [];

                        foreach ($template_types[$throw_class] as $bound) {
                            $exception_fqclns = [
                                ...$exception_fqclns,
                                ...self::getClassesOfThrownTemplateBound($bound),
                            ];
                        }
                    } elseif ($throw_class !== 'self' && $throw_class !== 'static' && $throw_class !== 'parent') {
                        $exception_fqclns = [Type::getFQCLNFromString($throw_class, $aliases)];
                    } else {
                        $exception_fqclns = [$throw_class];
                    }

                    foreach ($exception_fqclns as $exception_fqcln) {
                        $throw_group[] = $exception_fqcln;
                        $declared_classes[$exception_fqcln] = true;

                        $codebase->scanner->queueClassLikeForScanning($exception_fqcln);
                        $file_storage->referenced_classlikes[strtolower($exception_fqcln)] = $exception_fqcln;
                        $storage->throws[$exception_fqcln] = true;
                        $storage->throw_locations[$exception_fqcln] = $throw_location;
                    }
                }

                if (count($throw_group) === 1) {
                    $storage->throws_alone[$throw_group[0]] = true;
                }

                if (count($throw_group) > 1) {
                    foreach ($throw_group as $exception_fqcln) {
                        $storage->throw_intersections[$exception_fqcln][] = array_values(
                            array_diff($throw_group, [$exception_fqcln]),
                        );
                    }
                }
            }
        }

        // a class also declared otherwise is thrown whatever the templates are bound to
        $storage->throw_templates = array_diff_key($templates_by_bound, $declared_classes);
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
            $storage->named_arguments = $docblock_info->named_arguments;
        }

        // the tags that make parameter names part of the API apply to internal code too
        if (($storage->internal || ($classlike_storage && $classlike_storage->internal))
            && !$config->allow_internal_named_arg_calls
            && $storage->named_arguments === null
        ) {
            $storage->named_arguments = NamedArguments::NOT_ALLOWED;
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
        bool $is_functionlike_override,
        bool $fake_method,
        string $cased_function_id,
    ): void {
        $storage->docblock_issues = [...$storage->docblock_issues, ...$docblock_info->docblock_issues];
        $file_storage->scan_issues = [...$file_storage->scan_issues, ...$docblock_info->scan_issues];

        self::handleUnexpectedTags($docblock_info, $storage, $stmt, $file_scanner, $cased_function_id);

        $config = Config::getInstance();

        if ($docblock_info->deprecated) {
            $storage->deprecated = true;
        }

        self::applyInternalAndNamedArgumentTags($docblock_info, $storage, $aliases, $classlike_storage, $config);

        if ($docblock_info->variadic) {
            $storage->variadic = true;
        }

        $storage->purity_from_templates = $docblock_info->purity_from_templates;
        $storage->cli_only = $docblock_info->cli_only;

        self::addIgnoredReturnIssues($codebase, $docblock_info, $storage, $file_storage);

        if ($docblock_info->stub_override && !$is_functionlike_override) {
            throw new InvalidMethodOverrideException(
                'Method ' . $cased_function_id . ' is marked as stub override,'
                . ' but no original counterpart found',
            );
        }

        $storage->suppressed_issues = $docblock_info->suppressed_issues;
        $storage->docblock_suppressed_issues = $docblock_info->suppressed_issues;

        if (!$config->use_docblock_types) {
            self::applyCapabilities(
                $file_scanner,
                $aliases,
                $type_aliases,
                $classlike_storage,
                $storage,
                $stmt,
                $docblock_info,
                $cased_function_id,
            );

            self::scanThrows(
                $codebase,
                $file_scanner,
                $file_storage,
                $aliases,
                $storage,
                $docblock_info,
                $existing_function_template_types + ($classlike_storage->template_types ?? []),
            );

            return;
        }

        if ($storage instanceof MethodStorage && $docblock_info->inheritdoc) {
            $storage->inheritdoc = true;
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
            $function_template_types = array_merge($outer_template_types, self::handleTemplates(
                $storage,
                $docblock_info,
                $aliases,
                $outer_template_types + $class_template_types,
                $type_aliases,
                $file_scanner,
                $stmt,
                $cased_function_id,
                $codebase,
                $file_storage,
                $classlike_storage,
            ));

            foreach ($docblock_info->purity_templates as $purity_template) {
                foreach ($storage->template_types[$purity_template] ?? [] as $bound) {
                    if (!Capabilities::isPurityType($bound)) {
                        $storage->docblock_issues[] = new InvalidDocblock(
                            'The bound of the purity template ' . $purity_template . ' must be a set of'
                            . ' capabilities (e.g. write-props|io), ' . $bound->getId() . ' given, in docblock for '
                            . $cased_function_id,
                            new CodeLocation($file_scanner, $stmt, null, true),
                        );
                    }
                }
            }
        }

        // after the templates, as a thrown exception may be a template of the function-like
        self::scanThrows(
            $codebase,
            $file_scanner,
            $file_storage,
            $aliases,
            $storage,
            $docblock_info,
            ($storage->template_types ?? []) + $existing_function_template_types + $class_template_types,
        );

        self::handleAssertions(
            $docblock_info,
            $storage,
            $codebase,
            $file_scanner,
            $file_storage,
            $aliases,
            $stmt,
            $class_template_types,
            $function_template_types,
            $type_aliases,
            $classlike_storage,
        );

        foreach ($docblock_info->globals as $global) {
            try {
                $global_type = TypeParser::parseTokens(
                    TypeTokenizer::getFullyQualifiedTokens(
                        $global['type'],
                        $aliases,
                        $function_template_types + $class_template_types,
                        $type_aliases,
                        $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->name : null,
                    ),
                    null,
                    $function_template_types + $class_template_types,
                    $type_aliases,
                    true,
                );
                $storage->global_types[$global['name']] = $global_type;
                /** @psalm-suppress UnusedMethodCall */
                $global_type->queueClassLikesForScanning(
                    $codebase,
                    $file_storage,
                    $function_template_types + $class_template_types,
                );
                $storage->global_type_locations[$global['name']] = new DocblockTypeLocation(
                    $file_scanner,
                    $global['start'],
                    $global['end'],
                    $global['line_number'],
                );
            } catch (TypeParseTreeException $e) {
                $storage->docblock_issues[] = new InvalidDocblock(
                    $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    new CodeLocation($file_scanner, $stmt, null, true),
                );

                continue;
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
                $function_template_types,
                $class_template_types,
                $docblock_info->params,
                $stmt,
                $fake_method,
                $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->name : null,
            );
        }

        if ($storage instanceof MethodStorage) {
            $storage->has_docblock_param_types = array_any(
                $storage->params,
                static fn(FunctionLikeParameter $p): bool => $p->type !== null && $p->has_docblock_type,
            );
        }

        $function_template_types = self::handleOutAndThisTags(
            $docblock_info,
            $aliases,
            $function_template_types,
            $class_template_types,
            $type_aliases,
            $cased_function_id,
            $file_scanner,
            $stmt,
            $storage,
            $codebase,
            $file_storage,
            $classlike_storage,
        );

        self::addTaintAnnotations(
            $codebase,
            $file_scanner,
            $file_storage,
            $aliases,
            $type_aliases,
            $classlike_storage,
            $function_template_types,
            $class_template_types,
            $storage,
            $stmt,
            $docblock_info,
            $cased_function_id,
        );

        // conditional capabilities depend on the templates and the documented types of the parameters
        self::applyCapabilities(
            $file_scanner,
            $aliases,
            $type_aliases,
            $classlike_storage,
            $storage,
            $stmt,
            $docblock_info,
            $cased_function_id,
        );

        if ($classlike_storage !== null) {
            self::applyPurityTemplateLowerBounds($classlike_storage, $storage);
        }

        self::checkPurityTemplates(
            $file_scanner,
            $classlike_storage,
            $storage,
            $stmt,
            $cased_function_id,
        );

        if ($docblock_info->return_type !== null) {
            self::handleReturn(
                $codebase,
                $docblock_info,
                $docblock_info->return_type,
                $fake_method,
                $file_scanner,
                $storage,
                $stmt,
                $aliases,
                $function_template_types,
                $class_template_types,
                $type_aliases,
                $classlike_storage,
                $cased_function_id,
                $file_storage,
            );
        }

        if ($docblock_info->description) {
            $storage->description = $docblock_info->description;
        }

        $storage->public_api = $docblock_info->public_api;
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
        foreach ($storage->purity_from_templates as $purity_template) {
            if (isset($classlike_storage->template_lower_bounds[$purity_template])
                && !isset($storage->template_types[$purity_template])
            ) {
                $storage->capabilities |= $classlike_storage->template_lower_bounds[$purity_template];
            }
        }
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $function_template_types
     * @param array<string, non-empty-array<string, Union>> $class_template_types
     */
    private static function addTaintAnnotations(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        array $function_template_types,
        array $class_template_types,
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        FunctionDocblockComment $docblock_info,
        string $cased_function_id,
    ): void {
        $param_names = [];
        foreach ($storage->params as $param_storage) {
            $param_names[$param_storage->name] = $param_storage;
        }

        $invalid_annotations = self::addTaintSinkParams($docblock_info, $storage, $param_names);

        foreach ($docblock_info->taint_source_params as $taint_source_param) {
            $param_storage = $param_names[substr($taint_source_param['name'], 1)] ?? null;

            if ($param_storage === null) {
                $invalid_annotations[] = '@psalm-taint-source names ' . $taint_source_param['name']
                    . ', which is not a parameter';
            } else {
                $param_storage->taint_source_types |= $taint_source_param['taint'];
            }
        }

        // merge taints from doc block to storage, enforce uniqueness and having consecutive index keys
        $storage->taint_source_types |= $docblock_info->taint_source_types;
        $storage->no_taint_source = $storage->no_taint_source || $docblock_info->no_taint_source;
        $storage->taint_source_keys = [...$storage->taint_source_keys, ...$docblock_info->taint_source_keys];
        $location = new CodeLocation($file_scanner, $stmt, null, true);

        foreach ($docblock_info->added_taints as $taint) {
            $t = FunctionLikeDocblockParser::registerTaint($codebase, $taint, $location, $file_storage->scan_issues);
            if ($t !== null) {
                $storage->added_taints |= $t;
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
                $storage->removed_taints |= TaintFlowGraph::withSecretKeys($t);
            }
        }
        $invalid_annotations = [
            ...$invalid_annotations,
            ...self::handleTaintConditionals(
                $codebase,
                $stmt,
                $docblock_info,
                $aliases,
                $function_template_types,
                $class_template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
                $file_storage,
                $file_scanner,
            ),
        ];

        self::handleTaintFlow($docblock_info, $storage, $aliases, $classlike_storage);

        $invalid_annotations = [
            ...$invalid_annotations,
            ...DatabaseTaints::addAnnotations($storage, $docblock_info->database_calls),
        ];

        foreach ($docblock_info->assert_untainted_params as $untainted_assert_param) {
            $param_name = substr($untainted_assert_param['name'], 1);

            if (!isset($param_names[$param_name])) {
                $invalid_annotations[] = '@psalm-assert-untainted names ' . $untainted_assert_param['name']
                    . ', which is not a parameter';
            }

            foreach ($storage->params as $param_storage) {
                if ($param_storage->name === $param_name) {
                    $param_storage->assert_untainted = true;
                }
            }
        }

        $has_this = $storage instanceof MethodStorage && !$storage->is_static;
        $write_targets = [];
        foreach ($docblock_info->flows as $flow) {
            $invalid_flow = self::getInvalidFlow($flow, $param_names, $has_this);
            if ($invalid_flow !== null) {
                $invalid_annotations[] = $invalid_flow;
                continue;
            }

            $parsed_flow = TaintFlowAnnotation::parse($flow);
            if (!is_string($parsed_flow) && $parsed_flow->kind === TaintFlowAnnotation::PROPERTY_WRITE) {
                $write_targets[$parsed_flow->into_return ? 'return' : 'this'] = true;
            }
        }

        // the writes of a method set either the object or the copy of it the method returns
        if (count($write_targets) > 1) {
            $invalid_annotations[] = '@psalm-flow sets properties of both $this and the copy of it returned';
        }

        foreach ($invalid_annotations as $invalid_annotation) {
            $storage->docblock_issues[] = new InvalidDocblock(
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
        FunctionLikeStorage $storage,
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

            if (!isset($param_names[$param_name])) {
                $invalid_annotations[] = '@psalm-taint-sink names ' . $taint_sink_param['name']
                    . ', which is not a parameter';
            }

            foreach ($storage->params as $param_storage) {
                if ($param_storage->name !== $param_name) {
                    continue;
                }

                $param_storage->declares_sinks = true;

                if ($values_only) {
                    $param_storage->value_sinks |= $taint_sink_param['taint'];
                } elseif ($key !== null) {
                    if ($taint_sink_param['taint'] !== 0) {
                        $param_storage->key_sinks[$key] = ($param_storage->key_sinks[$key] ?? 0)
                            | $taint_sink_param['taint'];
                    }
                } else {
                    $param_storage->sinks |= $taint_sink_param['taint'];
                }
            }
        }

        return $invalid_annotations;
    }

    private static function checkPurityTemplates(
        FileScanner $file_scanner,
        ?ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        string $cased_function_id,
    ): void {
        foreach ($storage->purity_from_templates as $purity_template) {
            $bounds = $storage->template_types[$purity_template]
                ?? ($classlike_storage->template_types[$purity_template] ?? null);

            $is_purity_source = $bounds !== null;

            foreach ($bounds ?? [] as $bound) {
                if (!Capabilities::isPurityType($bound) && !$bound->hasCallableType()) {
                    $is_purity_source = false;
                }
            }

            if (!$is_purity_source) {
                $storage->docblock_issues[] = new InvalidDocblock(
                    '@psalm-purity-from-template ' . $purity_template . ' must name a template declared with'
                    . ' @psalm-purity-template, or a template bound to a closure or callable type, in '
                    . $cased_function_id,
                    new CodeLocation($file_scanner, $stmt, null, true),
                );
            }
        }
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     */
    private static function applyCapabilities(
        FileScanner $file_scanner,
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        FunctionDocblockComment $docblock_info,
        string $cased_function_id,
    ): void {
        $deferred_capabilities = self::resolveCapabilitiesExpressions(
            $file_scanner,
            $aliases,
            $type_aliases,
            $classlike_storage,
            $storage,
            $stmt,
            $docblock_info,
            $cased_function_id,
        );

        if ($storage instanceof MethodStorage
            && $storage->mutation_free_assumed
            && $docblock_info->has_mutations_annotation
        ) {
            // a getter is assumed mutation-free from its shape alone: an explicit annotation replaces
            // that assumption instead of being narrowed by it
            $storage->capabilities = Capabilities::ALL;
            $storage->mutation_free_assumed = false;
        }

        if ($deferred_capabilities !== []) {
            // imported type aliases: the populator applies them to $storage->capabilities
            $storage->capabilities_type = CapabilitiesExpressionResolver::deferred(
                $docblock_info->capabilities,
                $deferred_capabilities,
            );
        } else {
            $storage->capabilities = $docblock_info->capabilities & $storage->capabilities;
        }

        if ($storage instanceof MethodStorage
            && Capabilities::allowsAnyOf(Capabilities::MUTATION_FREE, $docblock_info->capabilities)
        ) {
            // If we explicitly marked this as mutation free, it's not inferred anymore.
            $storage->mutation_free_assumed = false;
        }

        $storage->has_mutations_annotation = $docblock_info->has_mutations_annotation;

        if ($docblock_info->capabilities === Capabilities::NONE
            || $docblock_info->specialize_call
        ) {
            $storage->specialize_call = true;
        }

        $storage->returns_fresh = $docblock_info->returns_fresh;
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
        FileScanner $file_scanner,
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        FunctionDocblockComment $docblock_info,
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
                $storage->docblock_issues[] = new InvalidDocblock(
                    'Invalid @psalm-capabilities tag: ' . $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    new CodeLocation($file_scanner, $stmt, null, true),
                );
            }
        }

        if ($conditional_capabilities !== []) {
            // a call requires the branches its arguments select, the body may do what any branch allows
            $storage->unconditional_capabilities = $docblock_info->capabilities;
            $storage->conditional_capabilities = $conditional_capabilities;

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
        $class_template_types = $classlike_storage->template_types ?? [];

        [$fixed_type_tokens, $function_template_types] = self::getConditionalSanitizedTypeTokens(
            $expression,
            $aliases,
            ($storage->template_types ?? []) + $class_template_types,
            $type_aliases,
            $storage,
            $classlike_storage,
            $cased_function_id,
            $storage->template_types ?? [],
        );

        $type = TypeParser::parseTokens(
            array_values($fixed_type_tokens),
            null,
            $function_template_types + $class_template_types,
            $type_aliases,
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
     * @param  array<string, array<string, Union>> $template_types
     * @param  array<string, TypeAlias>|null   $type_aliases
     * @param  array<string, non-empty-array<string, Union>> $function_template_types
     * @return array{
     *     array<int, array{0: string, 1: int, 2?: string, 3?: string}>,
     *     array<string, non-empty-array<string, Union>>
     * }
     */
    private static function getConditionalSanitizedTypeTokens(
        string $docblock_return_type,
        Aliases $aliases,
        array $template_types,
        ?array $type_aliases,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $classlike_storage,
        string $cased_function_id,
        array $function_template_types,
    ): array {
        $fixed_type_tokens = TypeTokenizer::getFullyQualifiedTokens(
            $docblock_return_type,
            $aliases,
            $template_types,
            $type_aliases,
            $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->name : null,
            $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->parent_class : null,
        );

        $param_type_mapping = [];
        $template_function_id = 'fn-' . strtolower($cased_function_id);

        // This checks for param references in the return type tokens
        // If found, the param is replaced with a generated template param
        foreach ($fixed_type_tokens as $i => $type_token) {
            $token_body = $type_token[0];

            // the name of a parameter of a callable type and the key of a shape are no references to a parameter of
            // the function
            if (str_starts_with($token_body, '$')
                && !ParseTreeCreator::isCallableParamName($fixed_type_tokens, $i)
                && !ParseTreeCreator::isShapeKeyAt($fixed_type_tokens, $i)
            ) {
                foreach ($storage->params as $j => $param_storage) {
                    if ('$' . $param_storage->name === $token_body) {
                        if (!isset($param_type_mapping[$token_body])) {
                            $template_name = 'TGeneratedFromParam' . $j;
                            $param_atomic = $param_storage->type?->isSingleAtomic()
                                ? $param_storage->type->getSingleAtomic()
                                : null;
                            // a stub re-scanning the method replaces its params, so the generated template of the
                            // first scan only holds while the param is still typed with it
                            if (isset($storage->template_types[$template_name])
                                && $param_atomic instanceof TTemplateParam
                                && $param_atomic->param_name === $template_name
                            ) {
                                $function_template_types[$template_name]
                                    = $storage->template_types[$template_name];
                                $param_type_mapping[$token_body] = $template_name;
                            } else {
                                $template_as_type = $param_storage->type ?: Type::getMixed();

                                $storage->template_types[$template_name] = [
                                    $template_function_id => $template_as_type,
                                ];

                                $function_template_types[$template_name]
                                    = $storage->template_types[$template_name];

                                $param_type_mapping[$token_body] = $template_name;

                                // a check of the param against its docblock type is still one against the docblock
                                $param_storage->type = new Union([
                                    new TTemplateParam(
                                        $template_name,
                                        $template_as_type,
                                        $template_function_id,
                                    ),
                                ], ['from_docblock' => $template_as_type->from_docblock]);
                            }
                        }

                        // spaces are allowed before $foo in get(string $foo) magic method
                        // definitions, but we want to remove them in this instance
                        if ($i > 0
                            && isset($fixed_type_tokens[$i - 1])
                            && str_starts_with($fixed_type_tokens[$i - 1][0], ' ')
                        ) {
                            unset($fixed_type_tokens[$i - 1]);
                        }

                        $fixed_type_tokens[$i][0] = $param_type_mapping[$token_body];

                        continue 2;
                    }
                }
            }

            if (isset(self::SPECIAL_RETURN_TEMPLATES[$token_body])) {
                $template_name = self::SPECIAL_RETURN_TEMPLATES[$token_body];

                $storage->template_types[$template_name] = [
                    'fn-' . strtolower($storage->cased_name ?? '') => Type::getInt(),
                ];

                $function_template_types[$template_name]
                    = $storage->template_types[$template_name];

                $fixed_type_tokens[$i][0] = $template_name;
            }
        }

        return [$fixed_type_tokens, $function_template_types];
    }

    /**
     * @param array<string, array<string, Union>> $class_template_types
     * @param array<string, array<string, Union>> $function_template_types
     * @param array<string, TypeAlias> $type_aliases
     * @return non-empty-list<Assertion>|null
     */
    private static function getAssertionParts(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        PhpParser\Node\FunctionLike $stmt,
        FunctionLikeStorage $storage,
        string $assertion_type,
        array $class_template_types,
        array $function_template_types,
        array $type_aliases,
        ?string $self_fqcln,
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

        $template_types = $function_template_types + $class_template_types;

        try {
            $namespaced_type = TypeParser::parseTokens(
                TypeTokenizer::getFullyQualifiedTokens(
                    $assertion_type,
                    $aliases,
                    $template_types,
                    $type_aliases,
                    $self_fqcln,
                    null,
                    true,
                ),
                null,
                $template_types,
                $type_aliases,
            );
        } catch (TypeParseTreeException $e) {
            $storage->docblock_issues[] = new InvalidDocblock(
                'Invalid @psalm-assert union type: ' . $e->getMessage(),
                new CodeLocation($file_scanner, $stmt, null, true),
            );

            return null;
        }

        if (($is_negation || $is_loose_equality || $is_strict_equality)
            && count($namespaced_type->getAtomicTypes()) > 1
        ) {
            $storage->docblock_issues[] = new InvalidDocblock(
                'Docblock assertions cannot contain | characters together with a prefix',
                new CodeLocation($file_scanner, $stmt, null, true),
            );

            return null;
        }

        /** @psalm-suppress UnusedMethodCall */
        $namespaced_type->queueClassLikesForScanning(
            $codebase,
            $file_storage,
            $function_template_types + $class_template_types,
        );

        $assertion_type_parts = [];

        foreach ($namespaced_type->getAtomicTypes() as $namespaced_type_part) {
            if ($is_negation) {
                if ($is_strict_equality) {
                    $assertion_type_parts[] = new IsNotIdentical($namespaced_type_part);
                } elseif ($is_loose_equality) {
                    $assertion_type_parts[] = new IsNotLooselyEqual($namespaced_type_part);
                } else {
                    $assertion_type_parts[] = new IsNotType($namespaced_type_part);
                }
            } else {
                if ($is_strict_equality) {
                    $assertion_type_parts[] = new IsIdentical($namespaced_type_part);
                } elseif ($is_loose_equality) {
                    $assertion_type_parts[] = new IsLooselyEqual($namespaced_type_part);
                } else {
                    $assertion_type_parts[] = new IsType($namespaced_type_part);
                }
            }
        }

        return $assertion_type_parts;
    }

    /**
     * @param array<string, array<string, Union>> $class_template_types
     * @param array<string, non-empty-array<string, Union>> $function_template_types
     * @param array<string, TypeAlias> $type_aliases
     * @param array<
     *     int,
     *     array{
     *         type:string,
     *         name:string,
     *         line_number:int,
     *         start:int,
     *         end:int,
     *         description?:string
     *     }
     * > $docblock_params
     */
    private static function improveParamsFromDocblock(
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
        FunctionLikeStorage $storage,
        array &$function_template_types,
        array $class_template_types,
        array $docblock_params,
        PhpParser\Node\FunctionLike $function,
        bool $fake_method,
        ?string $fq_classlike_name,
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

            $storage_param = null;

            foreach ($storage->params as $function_signature_param) {
                if ($function_signature_param->name === $param_name) {
                    $storage_param = $function_signature_param;
                    break;
                }
            }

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

                $storage_param = new FunctionLikeParameter(
                    $param_name,
                    false,
                    null,
                    null,
                    null,
                    null,
                    false,
                    false,
                    true,
                    null,
                );

                $storage->addParam($storage_param);
            }

            try {
                $new_param_type = TypeParser::parseTokens(
                    TypeTokenizer::getFullyQualifiedTokens(
                        $docblock_param['type'],
                        $aliases,
                        $function_template_types + $class_template_types,
                        $type_aliases,
                        $fq_classlike_name,
                    ),
                    null,
                    $function_template_types + $class_template_types,
                    $type_aliases,
                    true,
                    true,
                );
            } catch (TypeParseTreeException $e) {
                $storage->docblock_issues[] = new InvalidDocblock(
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
                $function_template_types[$wildcard_template] = [$defining_id => $wildcard_bound];

                if (!in_array($wildcard_template, $storage->purity_from_templates, true)) {
                    $storage->purity_from_templates[] = $wildcard_template;
                }

                $new_param_type = PurityWildcard::bind($new_param_type, $wildcard_template, $defining_id);
            }

            $storage_param->has_docblock_type = true;

            /** @psalm-suppress UnusedMethodCall */
            $new_param_type->queueClassLikesForScanning(
                $codebase,
                $file_storage,
                $storage->template_types ?: [],
            );

            if ($storage->template_types) {
                foreach ($storage->template_types as $t => $type_map) {
                    foreach ($type_map as $obj => $type) {
                        if ($type->isMixed() && $docblock_param['type'] === 'class-string<' . $t . '>') {
                            $storage->template_types[$t][$obj] = Type::getObject();

                            if (isset($function_template_types[$t])) {
                                $function_template_types[$t][$obj] = $storage->template_types[$t][$obj];
                            }
                        }
                    }
                }
            }

            if (!$docblock_param_variadic && $storage_param->is_variadic && $new_param_type->hasArray()) {
                /**
                 * @var TArray|TKeyedArray
                 */
                $array_type = $new_param_type->getArray();

                if ($array_type instanceof TKeyedArray) {
                    $new_param_type = $array_type->getGenericValueType();
                } else {
                    $new_param_type = $array_type->type_params[1];
                }
            }

            $existing_param_type_nullable = $storage_param->is_nullable;

            if (isset($docblock_param['description'])) {
                $storage_param->description = $docblock_param['description'];
            }

            if (!$storage_param->type
                || $storage_param->type->hasMixed()
                || ($storage->template_types && $new_param_type->getTemplateTypes() !== [])
            ) {
                if ($existing_param_type_nullable
                    && !$new_param_type->isNullable()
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
                    $new_param_type = Type::combineUnionTypes($new_param_type, $storage_param->default_type);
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

                    if (self::addsOnlyPurityArguments($new_param_type, $storage_param->type)) {
                        self::setFromSignature($new_param_type);
                    }
                }

                $storage_param->type = $new_param_type;
                $storage_param->type_location = $docblock_type_location;
                continue;
            }

            $storage_param_atomic_types = $storage_param->type->getAtomicTypes();

            $all_typehint_types_match = true;

            foreach ($new_param_type->getAtomicTypes() as $key => $type) {
                if (isset($storage_param_atomic_types[$key])) {
                    /** @psalm-suppress InaccessibleProperty We just created this type */
                    $type->from_docblock = false;

                    if ($storage_param_atomic_types[$key] instanceof TArray
                        && $type instanceof TArray
                        && $type->type_params[0]->hasArrayKey()
                    ) {
                        /** @psalm-suppress InaccessibleProperty We just created this type */
                        $type->type_params[0]->from_docblock = false;
                    }
                } else {
                    $all_typehint_types_match = false;
                }
            }

            if ($all_typehint_types_match) {
                /** @psalm-suppress InaccessibleProperty We just created this type */
                $new_param_type->from_docblock = false;
            } elseif (self::addsOnlyPurityArguments($new_param_type, $storage_param->type)) {
                self::setFromSignature($new_param_type);
            }

            // what a shape or list adds to a native `array` is the docblock's (see Reconciler)
            if (isset($storage_param_atomic_types['array'])
                && $storage_param_atomic_types['array'] instanceof TArray
                && ($docblock_array = $new_param_type->getAtomicTypes()['array'] ?? null) instanceof TKeyedArray
            ) {
                $new_param_type = $new_param_type->getBuilder()
                    ->addType($docblock_array->setRefinesNativeArray(true))
                    ->freeze();
            }

            if ($existing_param_type_nullable && !$new_param_type->isNullable()) {
                $new_param_type = $new_param_type->getBuilder()->addType(new TNull())->freeze();
            }

            $storage_param->type = $new_param_type;
            $storage_param->type_location = $docblock_type_location;
        }

        $params_without_docblock_type = array_filter(
            $storage->params,
            static fn(FunctionLikeParameter $p): bool => !$p->has_docblock_type && (!$p->type || $p->type->hasArray()),
        );

        $storage->has_undertyped_native_parameters = $params_without_docblock_type !== [];
        $storage->unused_docblock_parameters = $unused_docblock_params;
    }

    /**
     * Whether a docblock type is the native one with purity arguments (`Stringable[_]` for `Stringable`), which no
     * check at runtime tells apart: the type is the signature's
     *
     * @psalm-mutation-free
     */
    private static function addsOnlyPurityArguments(Union $docblock_type, Union $native_type): bool
    {
        return $docblock_type->getId() !== $native_type->getId()
            && PurityArguments::getIdWithoutPurityArguments($docblock_type)
                === PurityArguments::getIdWithoutPurityArguments($native_type);
    }

    private static function setFromSignature(Union $type): void
    {
        /** @psalm-suppress InaccessibleProperty We just created this type */
        $type->from_docblock = false;

        foreach ($type->getAtomicTypes() as $atomic) {
            /** @psalm-suppress InaccessibleProperty We just created this type */
            $atomic->from_docblock = false;
        }
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $function_template_types
     * @param array<string, non-empty-array<string, Union>> $class_template_types
     */
    private static function handleReturn(
        Codebase $codebase,
        FunctionDocblockComment $docblock_info,
        string $docblock_return_type,
        bool $fake_method,
        FileScanner $file_scanner,
        FunctionLikeStorage $storage,
        PhpParser\Node\FunctionLike $stmt,
        Aliases $aliases,
        array $function_template_types,
        array $class_template_types,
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
            [$fixed_type_tokens, $function_template_types] = self::getConditionalSanitizedTypeTokens(
                $docblock_return_type,
                $aliases,
                $function_template_types + $class_template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
                $function_template_types,
            );

            $storage->return_type = TypeParser::parseTokens(
                array_values($fixed_type_tokens),
                null,
                $function_template_types + $class_template_types,
                $type_aliases,
                true,
            );

            if ($storage instanceof MethodStorage) {
                $storage->has_docblock_return_type = true;

                // the type of `$this` is `static`, but the annotation also promises the receiver itself
                if ($docblock_return_type === '$this' && !$fake_method && !$storage->is_static) {
                    $storage->returns_this = true;
                }

                // a docblock declaring the result replaces the one of an earlier declaration, as in a stub
                $storage->this_member_return_type = $docblock_return_type !== '$this'
                    && !$fake_method
                    && !$storage->is_static
                    && str_contains($docblock_return_type, '$this')
                    && TypeParser::hasThisUnionMember(array_values($fixed_type_tokens))
                        ? $docblock_return_type
                        : null;

                $storage->conditional_this_return_type = null;
                $storage->conditional_this_docblock_return_type = null;

                if (!$fake_method
                    && !$storage->is_static
                    && $storage->return_type->isSingleAtomic()
                    && $storage->return_type->getSingleAtomic() instanceof TConditional
                    && array_any($fixed_type_tokens, static fn(array $token): bool => $token[0] === '$this')
                ) {
                    $receiver_template = MethodCallPurityAnalyzer::RECEIVER_TEMPLATE;
                    $conditional_this_return_type = TypeParser::parseTokens(
                        array_map(
                            static function (array $token) use ($receiver_template): array {
                                if ($token[0] === '$this') {
                                    $token[0] = $receiver_template;
                                }

                                return $token;
                            },
                            array_values($fixed_type_tokens),
                        ),
                        null,
                        $function_template_types + $class_template_types
                            + [$receiver_template => [$receiver_template => Type::getObject()]],
                        $type_aliases,
                        true,
                    );

                    if (ReturnAnalyzer::hasThisBranch($conditional_this_return_type)) {
                        $storage->conditional_this_return_type = $conditional_this_return_type;
                        $storage->conditional_this_docblock_return_type = $docblock_return_type;
                    }
                }
            }

            if ($storage->signature_return_type) {
                $all_typehint_types_match = true;
                $signature_return_atomic_types = $storage->signature_return_type->getAtomicTypes();

                foreach ($storage->return_type->getAtomicTypes() as $key => $type) {
                    if (isset($signature_return_atomic_types[$key])) {
                        /** @psalm-suppress InaccessibleProperty We just created this atomic type */
                        $type->from_docblock = false;
                    } else {
                        $all_typehint_types_match = false;
                    }
                }

                if ($all_typehint_types_match) {
                    /** @psalm-suppress InaccessibleProperty We just created this type */
                    $storage->return_type->from_docblock = false;

                    if ($storage instanceof MethodStorage) {
                        $storage->has_docblock_return_type = true;
                    }
                }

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
                && !$classlike_storage->is_trait
                && strtolower((string) $storage->cased_name) === '__construct'
            ) {
                foreach (NewAnalyzer::getConstructedAtomics($storage->return_type) as $atomic) {
                    $constructed_names = [strtolower($classlike_storage->name), 'self', 'static'];

                    if ($atomic instanceof TNamedObject
                        && !in_array(strtolower($atomic->value), $constructed_names, true)
                    ) {
                        $storage->docblock_issues[] = new InvalidDocblock(
                            'The @return of ' . $cased_function_id . ' must be the type of the object it constructs, '
                            . $classlike_storage->name . ', not ' . $atomic->getId(),
                            new CodeLocation($file_scanner, $stmt, null, true),
                        );
                        $storage->return_type = null;

                        return;
                    }
                }
            }

            /** @psalm-suppress UnusedMethodCall */
            $storage->return_type->queueClassLikesForScanning($codebase, $file_storage);
        } catch (TypeParseTreeException $e) {
            $storage->docblock_issues[] = new InvalidDocblock(
                $e->getMessage() . ' in docblock for ' . $cased_function_id,
                new CodeLocation($file_scanner, $stmt, null, true),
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

    private static function handleTaintFlow(
        FunctionDocblockComment $docblock_info,
        FunctionLikeStorage $storage,
        Aliases $aliases,
        ?ClassLikeStorage $classlike_storage,
    ): void {
        foreach ($docblock_info->flows as $flow_annotation) {
            // a malformed one is reported by handleTaintAnnotations()
            $flow = TaintFlowAnnotation::parse($flow_annotation);
            if (is_string($flow)) {
                continue;
            }

            if ($flow->isOfProperty()) {
                // one of a function-like without `$this` is reported by handleTaintAnnotations()
                if ($storage instanceof MethodStorage && !$storage->is_static) {
                    ReceiverPropertyTaints::addFlow($storage, $flow);
                }
            } elseif ($flow->kind === TaintFlowAnnotation::STORE_WRITE
                || $flow->kind === TaintFlowAnnotation::STORE_READ
            ) {
                TaintStore::addFlow($storage, $flow, $aliases, $classlike_storage?->name);
            } elseif ($flow->kind === TaintFlowAnnotation::RETURN) {
                foreach ($flow->sources as $source_param) {
                    if ($source_param === 'this') {
                        $storage->return_source_this = $flow->path_type;
                        continue;
                    }

                    // what the callable given to the parameter returns
                    if (str_ends_with($source_param, '()')) {
                        $source_param = substr($source_param, 0, -2);

                        foreach ($storage->params as $i => $param_storage) {
                            if ($param_storage->name === $source_param) {
                                $storage->return_source_callable_params[$i] = $flow->path_type;
                            }
                        }

                        continue;
                    }

                    foreach ($storage->params as $i => $param_storage) {
                        if ($param_storage->name === $source_param) {
                            $storage->return_source_params[$i] = DecodingCalls::getDeclaredPathType(
                                ($classlike_storage ? $classlike_storage->name . '::' : '') . $storage->cased_name,
                                $flow->path_type,
                            );
                        }
                    }
                }
            } elseif ($flow->kind === TaintFlowAnnotation::CALLABLE_ARGUMENTS) {
                foreach ($storage->params as $callable_offset => $callable_param_storage) {
                    if ($callable_param_storage->name !== $flow->callable_param) {
                        continue;
                    }

                    foreach ($flow->sources as $source_param) {
                        // the object the method is called on
                        if ($source_param === 'this') {
                            $storage->callable_param_argument_this_sources[$callable_offset] = $flow->path_type;

                            continue;
                        }

                        // what the callables given to the parameter return
                        $returns = str_ends_with($source_param, '()');
                        $source_param = $returns ? substr($source_param, 0, -2) : $source_param;

                        foreach ($storage->params as $i => $param_storage) {
                            if ($param_storage->name !== $source_param) {
                                continue;
                            }

                            if ($returns) {
                                $storage->callable_param_argument_callable_sources[$callable_offset][$i]
                                    = $flow->path_type;
                            } else {
                                $storage->callable_param_argument_sources[$callable_offset][$i] = $flow->path_type;
                            }
                        }
                    }
                }
            } elseif ($flow->proxy_function !== null) {
                $call_params = [];
                foreach ($flow->sources as $source_param) {
                    foreach ($storage->params as $i => $param_storage) {
                        if ($param_storage->name === $source_param) {
                            $call_params[] = $i;
                        }
                    }
                }

                $storage->proxy_calls ??= [];
                $storage->proxy_calls[] = [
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
     * @param array<string, non-empty-array<string, Union>> $function_template_types
     * @param array<string, non-empty-array<string, Union>> $class_template_types
     * @return list<string>
     */
    private static function handleTaintConditionals(
        Codebase $codebase,
        PhpParser\Node\FunctionLike $stmt,
        FunctionDocblockComment $docblock_info,
        Aliases $aliases,
        array $function_template_types,
        array $class_template_types,
        array $type_aliases,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $classlike_storage,
        string $cased_function_id,
        FileStorage $file_storage,
        FileScanner $file_scanner,
    ): array {
        $invalid = [];

        foreach ($docblock_info->conditionally_removed_taints as $removed_taint) {
            $conditional = self::parseTaintConditional(
                $codebase,
                $stmt,
                $aliases,
                $removed_taint,
                'Escaped taint',
                $function_template_types,
                $class_template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
                $file_storage,
                $file_scanner,
            );

            if ($conditional !== null) {
                $storage->conditionally_removed_taints[] = $conditional;
            }
        }

        foreach ($docblock_info->conditional_taint_sources as $source) {
            $conditional = self::parseTaintConditional(
                $codebase,
                $stmt,
                $aliases,
                $source,
                'The taint of a source',
                $function_template_types,
                $class_template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
                $file_storage,
                $file_scanner,
            );

            if ($conditional !== null) {
                $storage->conditional_taint_sources[] = $conditional;
            }
        }

        foreach ($docblock_info->conditional_taint_sink_params as $sink_param) {
            $sink_offset = null;
            foreach ($storage->params as $i => $param_storage) {
                if ('$' . $param_storage->name === $sink_param['name']) {
                    $sink_offset = $i;
                }
            }

            if ($sink_offset === null) {
                $invalid[] = '@psalm-taint-sink names ' . $sink_param['name']
                    . ', which is not a parameter';

                continue;
            }

            $conditional = self::parseTaintConditional(
                $codebase,
                $stmt,
                $aliases,
                $sink_param['type'],
                'The taint of a sink',
                $function_template_types,
                $class_template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
                $file_storage,
                $file_scanner,
            );

            if ($conditional !== null) {
                $storage->params[$sink_offset]->declares_sinks = true;
                $storage->conditional_taint_sinks[] = ['param' => $sink_offset, 'type' => $conditional];
            }
        }

        return $invalid;
    }

    /**
     * The conditional type of the taints of `@psalm-taint-escape (...)` or `@psalm-taint-sink (...) $param`, whose
     * parameters it names become templates the calls resolve, or null when it isn't one (reported)
     *
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $function_template_types
     * @param array<string, non-empty-array<string, Union>> $class_template_types
     */
    private static function parseTaintConditional(
        Codebase $codebase,
        PhpParser\Node\FunctionLike $stmt,
        Aliases $aliases,
        string $conditional,
        string $what,
        array $function_template_types,
        array $class_template_types,
        array $type_aliases,
        FunctionLikeStorage $storage,
        ?ClassLikeStorage $classlike_storage,
        string $cased_function_id,
        FileStorage $file_storage,
        FileScanner $file_scanner,
    ): ?Union {
        try {
            [$fixed_type_tokens, $function_template_types] = self::getConditionalSanitizedTypeTokens(
                $conditional,
                $aliases,
                $function_template_types + $class_template_types,
                $type_aliases,
                $storage,
                $classlike_storage,
                $cased_function_id,
                $function_template_types,
            );

            $type = TypeParser::parseTokens(
                array_values($fixed_type_tokens),
                null,
                $function_template_types + $class_template_types,
                $type_aliases,
            );

            /** @psalm-suppress UnusedMethodCall */
            $type->queueClassLikesForScanning($codebase, $file_storage);

            if (!$type->getSingleAtomic() instanceof TConditional) {
                throw new TypeParseTreeException($what . ' must be a conditional');
            }

            return $type;
        } catch (TypeParseTreeException $e) {
            $storage->docblock_issues[] = new InvalidDocblock(
                $e->getMessage() . ' in docblock for ' . $cased_function_id,
                new CodeLocation($file_scanner, $stmt, null, true),
            );

            return null;
        }
    }

    /**
     * What is wrong with the `@psalm-flow` annotation $flow: it is malformed (see TaintFlowAnnotation), it names a
     * parameter (`$name`) that isn't one of $param_names, or a property of `$this` in a function-like without it
     *
     * @param array<string, FunctionLikeParameter> $param_names
     * @return non-empty-string|null
     * @psalm-pure
     */
    private static function getInvalidFlow(string $flow, array $param_names, bool $has_this): ?string
    {
        $parsed_flow = TaintFlowAnnotation::parse($flow);
        if (is_string($parsed_flow)) {
            return $parsed_flow;
        }

        if (!$has_this && $parsed_flow->isOfProperty()) {
            return '@psalm-flow names a property of $this, which only a method that is not static has';
        }

        if (!$has_this && in_array('this', $parsed_flow->sources, true)) {
            return '@psalm-flow names $this, which only a method that is not static has';
        }

        foreach ($parsed_flow->getParamNames() as $name) {
            if ($name !== 'this' && !isset($param_names[$name])) {
                return '@psalm-flow names $' . $name . ', which is not a parameter';
            }
        }

        return null;
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $function_template_types
     * @param array<string, non-empty-array<string, Union>> $class_template_types
     */
    private static function handleAssertions(
        FunctionDocblockComment $docblock_info,
        FunctionLikeStorage $storage,
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        PhpParser\Node\FunctionLike $stmt,
        array $class_template_types,
        array $function_template_types,
        array $type_aliases,
        ?ClassLikeStorage $classlike_storage,
    ): void {
        $self_fqcln = $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->name : null;
        $get_assertions =
            /**
             * @param array<int, array{type: string, param_name: string}> $docblock_assertions
             * @return list<Possibilities>
             */
            static fn(array $docblock_assertions): array => self::getAssertions(
                $docblock_assertions,
                $codebase,
                $file_scanner,
                $file_storage,
                $aliases,
                $stmt,
                $storage,
                $class_template_types,
                $function_template_types,
                $type_aliases,
                $self_fqcln,
            );

        if ($docblock_info->assertions) {
            $storage->assertions = $get_assertions($docblock_info->assertions);
        }

        if ($docblock_info->if_true_assertions) {
            $storage->if_true_assertions = $get_assertions($docblock_info->if_true_assertions);
        }

        if ($docblock_info->if_false_assertions) {
            $storage->if_false_assertions = $get_assertions($docblock_info->if_false_assertions);
        }
    }

    /**
     * @param array<int, array{type: string, param_name: string}> $docblock_assertions
     * @param array<string, non-empty-array<string, Union>> $class_template_types
     * @param array<string, non-empty-array<string, Union>> $function_template_types
     * @param array<string, TypeAlias> $type_aliases
     * @return list<Possibilities>
     */
    private static function getAssertions(
        array $docblock_assertions,
        Codebase $codebase,
        FileScanner $file_scanner,
        FileStorage $file_storage,
        Aliases $aliases,
        PhpParser\Node\FunctionLike $stmt,
        FunctionLikeStorage $storage,
        array $class_template_types,
        array $function_template_types,
        array $type_aliases,
        ?string $self_fqcln,
    ): array {
        $assertions = [];

        foreach ($docblock_assertions as $assertion) {
            $assertion_type_parts = self::getAssertionParts(
                $codebase,
                $file_scanner,
                $file_storage,
                $aliases,
                $stmt,
                $storage,
                $assertion['type'],
                $class_template_types,
                $function_template_types,
                $type_aliases,
                $self_fqcln,
            );

            if (!$assertion_type_parts) {
                continue;
            }

            if ($assertion['param_name'] === FunctionLikeDocblockParser::PHP_SAPI_ASSERTION_TARGET) {
                $assertions[] = new Possibilities(Context::PHP_SAPI_VAR_ID, $assertion_type_parts);
                continue;
            }

            $offset_target = self::getArrayOffsetTarget($storage, $file_scanner, $stmt, $assertion['param_name']);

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
     * An assertion on a literal offset of a parameter. A variadic parameter's offsets are the collected arguments, and
     * an offset given by a variable is handled by {@see getArrayOffsetTarget()}.
     *
     * @psalm-mutation-free
     */
    private static function isOffsetOfParameter(FunctionLikeParameter $param, string $target): bool
    {
        return !$param->is_variadic
            && str_starts_with($target, $param->name . '[')
            && !str_contains($target, '[$');
    }

    /**
     * The target `$array[$key]` of an assertion on the offset of a parameter that another parameter holds, as
     * `<index of $array>:<name of $array>[<index of $key>:<name of $key>]`, so a call can pass them by name
     */
    private static function getArrayOffsetTarget(
        FunctionLikeStorage $storage,
        FileScanner $file_scanner,
        PhpParser\Node\FunctionLike $stmt,
        string $param_name,
    ): ?string {
        if (preg_match('/^(\w+)\[\$(\w+)\]$/', $param_name, $matches) !== 1 || !isset($matches[1], $matches[2])) {
            return null;
        }

        $array_index = null;
        $key_index = null;

        foreach ($storage->params as $i => $param) {
            if ($param->name === $matches[1]) {
                $array_index = $i;
            }

            if ($param->name === $matches[2]) {
                $key_index = $i;
            }
        }

        if ($array_index === null || $key_index === null) {
            $storage->docblock_issues[] = new InvalidDocblock(
                'Assertion on ' . $param_name . ' needs both of its variables to be parameters',
                new CodeLocation($file_scanner, $stmt, null, true),
            );

            return null;
        }

        return $array_index . ':' . $matches[1] . '[' . $key_index . ':' . $matches[2] . ']';
    }

    /**
     * Handles `@param-out`, `@param-closure-this`, `@psalm-self-out` and `@psalm-if-this-is`.
     *
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, non-empty-array<string, Union>> $function_template_types
     * @param array<string, non-empty-array<string, Union>> $class_template_types
     * @return array<string, non-empty-array<string, Union>>
     */
    private static function handleOutAndThisTags(
        FunctionDocblockComment $docblock_info,
        Aliases $aliases,
        array $function_template_types,
        array $class_template_types,
        array $type_aliases,
        string $cased_function_id,
        FileScanner $file_scanner,
        PhpParser\Node\FunctionLike $stmt,
        FunctionLikeStorage $storage,
        Codebase $codebase,
        FileStorage $file_storage,
        ?ClassLikeStorage $classlike_storage,
    ): array {
        foreach ($docblock_info->params_out as $docblock_param_out) {
            self::handleParamTag(
                $docblock_param_out,
                $aliases,
                $function_template_types,
                $class_template_types,
                $type_aliases,
                $cased_function_id,
                $file_scanner,
                $stmt,
                $storage,
                $codebase,
                $file_storage,
                $classlike_storage,
            );
        }

        foreach ($docblock_info->params_closure_this as $docblock_param_closure_this) {
            self::handleParamTag(
                $docblock_param_closure_this,
                $aliases,
                $function_template_types,
                $class_template_types,
                $type_aliases,
                $cased_function_id,
                $file_scanner,
                $stmt,
                $storage,
                $codebase,
                $file_storage,
                $classlike_storage,
                true,
            );
        }

        if (!$storage instanceof MethodStorage) {
            return $function_template_types;
        }

        if ($docblock_info->self_out) {
            try {
                [$fixed_type_tokens, $function_template_types] = self::getConditionalSanitizedTypeTokens(
                    $docblock_info->self_out['type'],
                    $aliases,
                    $function_template_types + $class_template_types,
                    $type_aliases,
                    $storage,
                    $classlike_storage,
                    $cased_function_id,
                    $function_template_types,
                );

                $storage->self_out_type = TypeParser::parseTokens(
                    array_values($fixed_type_tokens),
                    null,
                    $function_template_types + $class_template_types,
                    $type_aliases,
                );

                $storage->self_out_type_location = new CodeLocation(
                    $file_scanner,
                    $stmt,
                    null,
                    true,
                    null,
                    null,
                    $docblock_info->self_out['line_number'],
                );
            } catch (TypeParseTreeException $e) {
                $storage->docblock_issues[] = new InvalidDocblock(
                    $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    new CodeLocation($file_scanner, $stmt, null, true),
                );
            }
        }

        if ($docblock_info->if_this_is) {
            try {
                $storage->if_this_is_type = TypeParser::parseTokens(
                    TypeTokenizer::getFullyQualifiedTokens(
                        $docblock_info->if_this_is['type'],
                        $aliases,
                        $function_template_types + $class_template_types,
                        $type_aliases,
                        $classlike_storage ? $classlike_storage->name : null,
                    ),
                    null,
                    $function_template_types + $class_template_types,
                    $type_aliases,
                );
            } catch (TypeParseTreeException $e) {
                $storage->docblock_issues[] = new InvalidDocblock(
                    $e->getMessage() . ' in docblock for ' . $cased_function_id,
                    new CodeLocation($file_scanner, $stmt, null, true),
                );
            }
        }

        return $function_template_types;
    }

    /**
     * @param array<string, TypeAlias> $type_aliases
     * @param array<string, array<string, Union>> $function_template_types
     * @param array<string, non-empty-array<string, Union>> $class_template_types
     * @param array{name:string, type:string, line_number: int} $docblock_param
     */
    private static function handleParamTag(
        array $docblock_param,
        Aliases $aliases,
        array $function_template_types,
        array $class_template_types,
        array $type_aliases,
        string $cased_function_id,
        FileScanner $file_scanner,
        PhpParser\Node\FunctionLike $stmt,
        FunctionLikeStorage $storage,
        Codebase $codebase,
        FileStorage $file_storage,
        ?ClassLikeStorage $classlike_storage,
        bool $is_closure_this = false,
    ): void {
        $template_types = $function_template_types + $class_template_types;

        try {
            $param_type = TypeParser::parseTokens(
                TypeTokenizer::getFullyQualifiedTokens(
                    $docblock_param['type'],
                    $aliases,
                    $template_types,
                    $type_aliases,
                    $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->name : null,
                    $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->parent_class : null,
                ),
                null,
                $template_types,
                $type_aliases,
            );
        } catch (TypeParseTreeException $e) {
            $storage->docblock_issues[] = new InvalidDocblock(
                $e->getMessage() . ' in docblock for ' . $cased_function_id,
                new CodeLocation($file_scanner, $stmt, null, true),
            );

            return;
        }

        /** @psalm-suppress UnusedMethodCall */
        $param_type->queueClassLikesForScanning(
            $codebase,
            $file_storage,
            $storage->template_types ?? [],
        );

        $param_name = substr($docblock_param['name'], 1);

        foreach ($storage->params as $param_storage) {
            if ($param_storage->name !== $param_name) {
                continue;
            }

            if ($is_closure_this) {
                $param_storage->closure_this_type = $param_type;
            } else {
                $param_storage->out_type = $param_type;
            }
        }
    }


    /**
     * @param ?array<string, non-empty-array<string, Union>> $template_types
     * @param array<string, TypeAlias> $type_aliases
     * @return array<string, non-empty-array<string, Union>>
     */
    private static function handleTemplates(
        FunctionLikeStorage $storage,
        FunctionDocblockComment $docblock_info,
        Aliases $aliases,
        ?array $template_types,
        array $type_aliases,
        FileScanner $file_scanner,
        PhpParser\Node\FunctionLike $stmt,
        string $cased_function_id,
        Codebase $codebase,
        FileStorage $file_storage,
        ?ClassLikeStorage $classlike_storage,
    ): array {
        $storage->template_types = [];

        // a bound may name a template declared after it
        $declared_template_types = [];

        foreach ($docblock_info->templates as $template_map) {
            $declared_template_types[$template_map[0]] = ['fn-' . strtolower($cased_function_id) => Type::getMixed()];
        }

        $dependent_bounds = [];

        foreach ($docblock_info->templates as $template_map) {
            $template_name = $template_map[0];

            if ($template_map[1] !== null && $template_map[2] !== null) {
                if (trim($template_map[2])) {
                    $type_string = $template_map[2];
                    try {
                        $type_string = CommentAnalyzer::splitDocLine($type_string)[0];
                    } catch (DocblockParseException $e) {
                        throw new DocblockParseException($type_string . ' is not a valid type: '.$e->getMessage());
                    }
                    $type_string = CommentAnalyzer::sanitizeDocblockType($type_string);

                    $other_templates = array_map(
                        preg_quote(...),
                        array_diff(array_column($docblock_info->templates, 0), [$template_name]),
                    );

                    if ($other_templates !== []
                        && preg_match('/\\b(?:' . implode('|', $other_templates) . ')\\b/', $type_string)
                    ) {
                        $dependent_bounds[$template_name] = $type_string;
                    }

                    try {
                        $template_type = TypeParser::parseTokens(
                            TypeTokenizer::getFullyQualifiedTokens(
                                $type_string,
                                $aliases,
                                $storage->template_types + ($template_types ?: []) + $declared_template_types,
                                $type_aliases,
                                $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->name : null,
                            ),
                            null,
                            $storage->template_types + ($template_types ?: []) + $declared_template_types,
                            $type_aliases,
                        );
                        $template_type = FromDocblockSetter::markResources($template_type);
                    } catch (TypeParseTreeException $e) {
                        $storage->docblock_issues[] = new InvalidDocblock(
                            'Template ' . $template_name . ' has invalid as type - ' . $e->getMessage(),
                            new CodeLocation($file_scanner, $stmt, null, true),
                        );

                        $template_type = Type::getMixed();
                    }
                } else {
                    $storage->docblock_issues[] = new InvalidDocblock(
                        'Template ' . $template_name . ' missing as type',
                        new CodeLocation($file_scanner, $stmt, null, true),
                    );

                    $template_type = Type::getMixed();
                }
            } else {
                $template_type = Type::getMixed();
            }

            if (isset($template_types[$template_name])) {
                $storage->docblock_issues[] = new InvalidDocblock(
                    'Duplicate template param ' . $template_name . ' in docblock for '
                    . $cased_function_id,
                    new CodeLocation($file_scanner, $stmt, null, true),
                );
            } else {
                $storage->template_types[$template_name] = [
                    'fn-' . strtolower($cased_function_id) => $template_type,
                ];
            }
        }

        $storage->template_types = self::boundTemplatesBySignature(
            $storage->template_types,
            $storage->params,
            $storage->signature_return_type,
            $docblock_info,
            'fn-' . strtolower($cased_function_id),
        );

        // a bound read another template before that template's own bound was final
        for ($pass = count($dependent_bounds); $pass > 0; $pass--) {
            $settled = true;

            foreach ($dependent_bounds as $template_name => $type_string) {
                if (!isset($storage->template_types[$template_name])) {
                    continue;
                }

                $known_template_types = $storage->template_types + ($template_types ?? []);

                try {
                    $bound = TypeParser::parseTokens(
                        TypeTokenizer::getFullyQualifiedTokens(
                            $type_string,
                            $aliases,
                            $known_template_types,
                            $type_aliases,
                            $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->name : null,
                        ),
                        null,
                        $known_template_types,
                        $type_aliases,
                    );
                } catch (TypeParseTreeException) {
                    continue;
                }

                $bound = FromDocblockSetter::markResources($bound);

                $defining_id = 'fn-' . strtolower($cased_function_id);

                if ($bound->getId() !== $storage->template_types[$template_name][$defining_id]->getId()) {
                    $storage->template_types[$template_name][$defining_id] = $bound;
                    $settled = false;
                }
            }

            if ($settled) {
                break;
            }
        }

        [$storage->template_defaults, $storage->template_default_locations, $default_issues]
            = TemplateDefaults::parseDefaults(
                $docblock_info->template_defaults,
                $storage->template_types,
                $storage->template_types + ($template_types ?? []),
                array_fill_keys($docblock_info->purity_templates, true),
                $aliases,
                $type_aliases,
                $classlike_storage && !$classlike_storage->is_trait ? $classlike_storage->name : null,
                $classlike_storage?->parent_class,
                new CodeLocation($file_scanner, $stmt, null, true),
                $cased_function_id,
                new TypeScanner($codebase->scanner, $file_storage, $storage->template_types),
            );
        $storage->docblock_issues = [...$storage->docblock_issues, ...$default_issues];

        return array_merge($template_types ?: [], $storage->template_types);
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

        foreach ($template_types as $template_name => $bounds) {
            if (!isset($bounds[$defining_id])
                || !$bounds[$defining_id]->isVanillaMixed()
                || isset($docblock_info->template_defaults[$template_name])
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

                $storage->docblock_issues[] = new PossiblyInvalidDocblockTag($message, $tag_location);
            }
        }
    }
}
