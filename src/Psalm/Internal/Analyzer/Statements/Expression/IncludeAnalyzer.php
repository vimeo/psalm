<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression;

use AssertionError;
use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\FileIncludeException;
use Psalm\Exception\UnpreparedAnalysisException;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\VariableFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CliOutput;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Issue\MissingFile;
use Psalm\Issue\UnresolvableInclude;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualInclude;
use Psalm\Node\Expr\VirtualTernary;
use Psalm\Plugin\EventHandler\Event\AddRemoveTaintsEvent;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use Symfony\Component\Filesystem\Path;

use function array_map;
use function constant;
use function defined;
use function dirname;
use function explode;
use function file_exists;
use function get_include_path;
use function get_included_files;
use function implode;
use function in_array;
use function is_string;
use function preg_last_error_msg;
use function preg_match;
use function preg_replace;
use function preg_split;
use function realpath;
use function str_repeat;
use function str_replace;
use function substr;

use const DIRECTORY_SEPARATOR;
use const PATH_SEPARATOR;
use const PHP_EOL;

/**
 * @internal
 */
final class IncludeAnalyzer
{
    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Include_ $stmt,
        Context $context,
        ?Context $global_context = null,
    ): bool {
        $codebase = $statements_analyzer->getCodebase();
        $config = $codebase->config;

        if (!$config->allow_includes) {
            throw new FileIncludeException(
                'File includes are not allowed per your Psalm config - check the allowFileIncludes flag.',
            );
        }

        if ($stmt->expr instanceof PhpParser\Node\Expr\Ternary) {
            return self::analyzeTernary($statements_analyzer, $stmt, $stmt->expr, $context);
        }

        $was_inside_call = $context->inside_call;

        $context->inside_call = true;

        if (ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context) === false) {
            $context->inside_call = $was_inside_call;

            return false;
        }

        $context->inside_call = $was_inside_call;

        $stmt_expr_type = $statements_analyzer->node_data->getType($stmt->expr);

        if ($stmt->expr instanceof PhpParser\Node\Scalar\String_
            || ($stmt_expr_type && $stmt_expr_type->isSingleStringLiteral())
        ) {
            if ($stmt->expr instanceof PhpParser\Node\Scalar\String_) {
                $path_to_file = $stmt->expr->value;
            } else {
                $path_to_file = $stmt_expr_type->getSingleStringLiteral()->value;
            }

            $path_to_file = str_replace('/', DIRECTORY_SEPARATOR, $path_to_file);

            // attempts to resolve using get_include_path dirs
            $include_path = self::resolveIncludePath($path_to_file, dirname($statements_analyzer->getFilePath()));
            $path_to_file = $include_path ?: $path_to_file;

            if (Path::isRelative($path_to_file)) {
                $path_to_file = $config->base_dir . DIRECTORY_SEPARATOR . $path_to_file;
            }
        } else {
            $path_to_file = self::getPathTo(
                $stmt->expr,
                $statements_analyzer->node_data,
                $statements_analyzer,
                $statements_analyzer->getFileName(),
                $config,
            );
        }

        if ($stmt_expr_type
            && $statements_analyzer->taint_flow_graph
            && $stmt_expr_type->parent_nodes
            && !$config->suppressesIssueType($statements_analyzer->getSuppressedIssues(), 'TaintedInput')
        ) {
            $arg_location = new CodeLocation($statements_analyzer->getSource(), $stmt->expr);

            $include_param_sink = DataFlowNode::getForCallableArg(
                'builtin',
                'include',
                0,
                $arg_location,
                TaintKind::INPUT_INCLUDE,
            );

            $statements_analyzer->taint_flow_graph->addSink($include_param_sink);

            $codebase = $statements_analyzer->getCodebase();
            $event = new AddRemoveTaintsEvent($stmt, $context, $statements_analyzer, $codebase);

            $added_taints = $codebase->config->eventDispatcher->dispatchAddTaints($event);
            $removed_taints = $codebase->config->eventDispatcher->dispatchRemoveTaints($event);

            $taints = $added_taints & ~$removed_taints;
            if ($taints !== 0) {
                $taint_source = $include_param_sink->setTaints($taints);
                $statements_analyzer->taint_flow_graph->addSource($taint_source);
            }

            foreach ($stmt_expr_type->parent_nodes as $parent_node) {
                $statements_analyzer->taint_flow_graph->addPath(
                    $parent_node,
                    $include_param_sink,
                    'arg',
                    $added_taints,
                    $removed_taints,
                );
            }
        }

        if ($path_to_file) {
            $path_to_file = self::normalizeFilePath($path_to_file);

            // if the file is already included, we can't check much more
            if (in_array(realpath($path_to_file), get_included_files(), true)) {
                return true;
            }

            $current_file_analyzer = $statements_analyzer->getFileAnalyzer();

            if ($current_file_analyzer->project_analyzer->fileExists($path_to_file)
                && !$current_file_analyzer->project_analyzer->isDirectory($path_to_file)) {
                if ($config->ignore_include_side_effects) {
                    return true;
                }

                // the included code runs in the process of the code including it
                $cli_only = CliOutput::isInCliOnlyCode($statements_analyzer, $context);

                // a file outside of the analyzed ones
                if (!$codebase->file_storage_provider->has($path_to_file) || $config->mustBeIgnored($path_to_file)) {
                    self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context, $codebase);

                    return true;
                }

                if ($statements_analyzer->hasParentFilePath($path_to_file)
                    || (
                        $statements_analyzer->hasAlreadyRequiredFilePath($path_to_file)
                        && (
                            !$codebase->file_storage_provider->get($path_to_file)->has_extra_statements
                            ||
                            (
                                $config->respect_include_once
                                &&
                                in_array($stmt->type, [
                                    PhpParser\Node\Expr\Include_::TYPE_INCLUDE_ONCE,
                                    PhpParser\Node\Expr\Include_::TYPE_REQUIRE_ONCE,
                                ], true)
                                // its top-level code analyzed as command-line code may run outside of it from here
                                && ($cli_only || !$current_file_analyzer->isRequiredOnlyFromCliOnlyCode($path_to_file))
                            )
                        )
                    )
                ) {
                    return true;
                }

                $current_file_analyzer->addRequiredFilePath($path_to_file, $cli_only);

                $file_name = $config->shortenFileName($path_to_file);

                $nesting = $statements_analyzer->getRequireNesting() + 1;
                $current_file_analyzer->project_analyzer->progress->debug(
                    str_repeat('  ', $nesting) . 'checking ' . $file_name . PHP_EOL,
                );

                $include_file_analyzer = new FileAnalyzer(
                    $current_file_analyzer->project_analyzer,
                    $path_to_file,
                    $file_name,
                );

                $include_file_analyzer->setRootFilePath(
                    $current_file_analyzer->getRootFilePath(),
                    $current_file_analyzer->getRootFileName(),
                );

                $include_file_analyzer->cli_only = $cli_only;
                $include_file_analyzer->includer_variable_use_graph = $statements_analyzer->variable_use_graph;

                $include_file_analyzer->addParentFilePath($current_file_analyzer->getFilePath());
                $include_file_analyzer->addRequiredFilePath($current_file_analyzer->getFilePath());

                foreach ($current_file_analyzer->getRequiredFilePaths() as $required_file_path => $from_cli_only_code) {
                    $include_file_analyzer->addRequiredFilePath($required_file_path, $from_cli_only_code);
                }

                foreach ($current_file_analyzer->getParentFilePaths() as $parent_file_path) {
                    $include_file_analyzer->addParentFilePath($parent_file_path);
                }

                $this_type = $context->vars_in_scope['$this'] ?? null;

                // strict_types applies per file: the included file has the one it declares, not the includer's
                $includer_strict_types = $context->strict_types;
                $context->strict_types = false;

                try {
                    $include_file_analyzer->analyze(
                        $context,
                        $global_context,
                    );

                    if ($include_file_analyzer->analysis_stopped) {
                        // the code that isn't analysed may define any variable
                        $context->check_variables = false;
                    }

                    // the included code can't make `$this` another object: what it checks about it narrows the type
                    // (`$this instanceof Child`), anything else is not what `$this` is
                    if ($this_type !== null
                        && isset($context->vars_in_scope['$this'])
                        && !UnionTypeComparator::isContainedBy(
                            $codebase,
                            $context->vars_in_scope['$this'],
                            new Union(array_map(
                                static fn(Atomic $atomic): Atomic => $atomic instanceof TNamedObject
                                    ? $atomic->setIsStatic(false)
                                    : $atomic,
                                $this_type->getAtomicTypes(),
                            )),
                        )
                    ) {
                        $context->vars_in_scope['$this'] = $this_type;
                    }
                } catch (UnpreparedAnalysisException) {
                    if ($config->skip_checks_on_unresolvable_includes) {
                        $context->check_classes = false;
                        $context->check_variables = false;
                        $context->check_functions = false;
                    }
                }

                $context->strict_types = $includer_strict_types;

                $included_return_type = $include_file_analyzer->getReturnType();

                if ($included_return_type) {
                    $statements_analyzer->node_data->setType($stmt, $included_return_type);
                }

                $context->has_returned = false;

                foreach ($include_file_analyzer->getRequiredFilePaths() as $required_file_path => $from_cli_only_code) {
                    $current_file_analyzer->addRequiredFilePath($required_file_path, $from_cli_only_code);
                }

                $include_file_analyzer->clearSourceBeforeDestruction();

                return true;
            }

            if (isset($context->phantom_files[$path_to_file])) {
                self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context, $codebase);

                return true;
            }

            $var_id = ExpressionIdentifier::getExtendedVarId($stmt->expr, null)
                ?? self::getConstantPhantomFileId($stmt->expr);
            if ($var_id && isset($context->phantom_files[$var_id])) {
                self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context, $codebase);

                return true;
            }

            $source = $statements_analyzer->getSource();

            IssueBuffer::maybeAdd(
                new MissingFile(
                    'Cannot find file ' . $path_to_file . ' to include',
                    new CodeLocation($source, $stmt),
                ),
                $source->getSuppressedIssues(),
            );
        } else {
            $var_id = ExpressionIdentifier::getExtendedVarId($stmt->expr, null)
                ?? self::getConstantPhantomFileId($stmt->expr);

            if (!$var_id || !isset($context->phantom_files[$var_id])) {
                $source = $statements_analyzer->getSource();

                IssueBuffer::maybeAdd(
                    new UnresolvableInclude(
                        'Cannot resolve the given expression to a file path',
                        new CodeLocation($source, $stmt),
                    ),
                    $source->getSuppressedIssues(),
                );
            }
        }

        if ($config->skip_checks_on_unresolvable_includes) {
            $context->check_classes = false;
            $context->check_variables = false;
            $context->check_functions = false;
        }

        self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context, $codebase);

        return true;
    }

    /**
     * A file that is not analyzed may read every variable of the scope including it, and fill the arrays it has empty:
     * reading their items gives values Psalm doesn't know, while appending to them still builds on the empty array. A
     * superglobal can only be put back to its usual type.
     */
    private static function markScopeSeenByUnanalyzedFile(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Include_ $stmt,
        Context $context,
        Codebase $codebase,
    ): void {
        $statements_analyzer->markVariablesInScopeUsed($context);

        foreach ($context->vars_in_scope as $var_id => $type) {
            if (!$type->isEmptyArray()) {
                continue;
            }

            $filled_type = VariableFetchAnalyzer::isSuperGlobal($var_id)
                ? VariableFetchAnalyzer::getGlobalType($var_id, $codebase->analysis_php_version_id)
                    ->setParentNodes($type->parent_nodes)
                : $type->setProperties(['possibly_filled_by_include' => true]);

            $context->removeDescendents($var_id, $type, $filled_type);
            $context->vars_in_scope[$var_id] = $filled_type;
            $context->assigned_var_ids[$var_id] = (int) $stmt->getAttribute('startFilePos');
            $context->possibly_assigned_var_ids[$var_id] = true;
        }
    }

    /**
     * `include $c ? $a : $b` includes the file of one branch, as `$c ? include $a : include $b` does
     */
    private static function analyzeTernary(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Include_ $stmt,
        PhpParser\Node\Expr\Ternary $path_expr,
        Context $context,
    ): bool {
        // `$c ?: $b` includes $c when it is truthy
        $if_path_expr = $path_expr->if ?? $path_expr->cond;

        $ternary = new VirtualTernary(
            $path_expr->cond,
            new VirtualInclude($if_path_expr, $stmt->type, $if_path_expr->getAttributes()),
            new VirtualInclude($path_expr->else, $stmt->type, $path_expr->else->getAttributes()),
            $path_expr->getAttributes(),
        );

        $was_inside_call = $context->inside_call;

        $context->inside_call = true;

        $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $context);

        $context->inside_call = $was_inside_call;

        $ternary_type = $statements_analyzer->node_data->getType($ternary);

        if ($ternary_type) {
            $statements_analyzer->node_data->setType($stmt, $ternary_type);
        }

        return $analyzed;
    }

    /**
     * The path an include expression resolves to, as far as it can be known statically.
     *
     * `$GLOBALS['name']` is resolved with the value the global has in Psalm itself: like the arguments
     * Psalm was run with (see CliUtils::chosenByOperator()), it comes from the person running Psalm, who
     * means Psalm to read the files it names, so it isn't third-party input.
     *
     * @psalm-suppress MixedAssignment
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape include
     * @psalm-taint-escape callable
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    public static function getPathTo(
        PhpParser\Node\Expr $stmt,
        ?NodeDataProvider $type_provider,
        ?StatementsAnalyzer $statements_analyzer,
        string $file_name,
        Config $config,
    ): ?string {
        if (Path::isRelative($file_name)) {
            $file_name = $config->base_dir . DIRECTORY_SEPARATOR . $file_name;
        }

        if ($stmt instanceof PhpParser\Node\Scalar\String_) {
            if (DIRECTORY_SEPARATOR !== '/') {
                return str_replace('/', DIRECTORY_SEPARATOR, $stmt->value);
            }
            return $stmt->value;
        }

        $stmt_type = $type_provider ? $type_provider->getType($stmt) : null;

        if ($stmt_type && $stmt_type->isSingleStringLiteral()) {
            if (DIRECTORY_SEPARATOR !== '/') {
                return str_replace(
                    '/',
                    DIRECTORY_SEPARATOR,
                    $stmt_type->getSingleStringLiteral()->value,
                );
            }

            return $stmt_type->getSingleStringLiteral()->value;
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            if ($stmt->var instanceof PhpParser\Node\Expr\Variable
                && $stmt->var->name === 'GLOBALS'
                && $stmt->dim instanceof PhpParser\Node\Scalar\String_
            ) {
                if (isset($GLOBALS[$stmt->dim->value]) && is_string($GLOBALS[$stmt->dim->value])) {
                    /** @var string */
                    return $GLOBALS[$stmt->dim->value];
                }
            }
        } elseif ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $left_string = self::getPathTo($stmt->left, $type_provider, $statements_analyzer, $file_name, $config);
            $right_string = self::getPathTo($stmt->right, $type_provider, $statements_analyzer, $file_name, $config);

            if ($left_string && $right_string) {
                return $left_string . $right_string;
            }
        } elseif ($stmt instanceof PhpParser\Node\Expr\FuncCall &&
            $stmt->name instanceof PhpParser\Node\Name &&
            $stmt->name->getParts() === ['dirname']
        ) {
            $args = $stmt->getArgs();
            if ($args) {
                $dir_level = 1;

                if (isset($args[1])) {
                    if ($args[1]->value instanceof PhpParser\Node\Scalar\Int_) {
                        $dir_level = $args[1]->value->value;
                    } else {
                        if ($statements_analyzer) {
                            $t = $statements_analyzer->node_data->getType($args[1]->value);
                            if ($t && $t->isSingleIntLiteral()) {
                                $dir_level = $t->getSingleIntLiteral()->value;
                            } else {
                                return null;
                            }
                        } else {
                            return null;
                        }
                    }
                }

                $evaled_path = self::getPathTo(
                    $args[0]->value,
                    $type_provider,
                    $statements_analyzer,
                    $file_name,
                    $config,
                );

                if (!$evaled_path) {
                    return null;
                }

                if ($dir_level < 1) {
                    return null;
                }

                return dirname($evaled_path, $dir_level);
            }
        } elseif ($stmt instanceof PhpParser\Node\Expr\ConstFetch) {
            $const_name = implode('', $stmt->name->getParts());

            if (defined($const_name)) {
                // silenced, as reading a deprecated constant (ASSERT_ACTIVE) emits E_DEPRECATED
                $constant_value = @constant($const_name);

                if (is_string($constant_value)) {
                    return $constant_value;
                }
            }
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Dir) {
            return dirname($file_name);
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\File) {
            return $file_name;
        }

        return null;
    }

    public static function resolveIncludePath(string $file_name, string $current_directory): ?string
    {
        if (!$current_directory) {
            return $file_name;
        }

        if ((substr($file_name, 0, 2) === '.' . DIRECTORY_SEPARATOR)
            || (substr($file_name, 0, 3) === '..' . DIRECTORY_SEPARATOR)
        ) {
            $file = $current_directory . DIRECTORY_SEPARATOR . $file_name;

            if (file_exists($file)) {
                return $file;
            }

            return null;
        }

        $paths = PATH_SEPARATOR === ':'
            ? preg_split('#(?<!phar):#', get_include_path())
            : explode(PATH_SEPARATOR, get_include_path());

        if ($paths === false) {
            throw new AssertionError(preg_last_error_msg());
        }
        foreach ($paths as $prefix) {
            $ds = substr($prefix, -1) === DIRECTORY_SEPARATOR ? '' : DIRECTORY_SEPARATOR;

            if ($prefix === '.') {
                $prefix = $current_directory;
            }

            $file = $prefix . $ds . $file_name;

            if (file_exists($file)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * @psalm-pure
     */
    public static function normalizeFilePath(string $path_to_file): string
    {
        // replace all \ with / for normalization
        $path_to_file = str_replace('\\', '/', $path_to_file);
        $path_to_file = str_replace('/./', '/', $path_to_file);

        // first remove unnecessary / duplicates
        $path_to_file = (string) preg_replace('/\/[\/]+/', '/', $path_to_file);

        $reduce_pattern = '/\/[^\/]+\/\.\.\//';

        while (preg_match($reduce_pattern, $path_to_file)) {
            $path_to_file = (string) preg_replace($reduce_pattern, '/', $path_to_file, 1);
        }

        if (DIRECTORY_SEPARATOR !== '/') {
            $path_to_file = str_replace('/', DIRECTORY_SEPARATOR, $path_to_file);
        }

        return $path_to_file;
    }

    /**
     * The id under which a file named by a constant that file_exists() or is_file() checked is remembered
     *
     * @psalm-capabilities read-props
     */
    public static function getConstantPhantomFileId(PhpParser\Node\Expr $expr): ?string
    {
        return $expr instanceof PhpParser\Node\Expr\ConstFetch
            ? 'const ' . $expr->name->toString()
            : null;
    }
}
