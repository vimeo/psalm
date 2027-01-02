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
use Psalm\Internal\Analyzer\IncludedBodies;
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
use Psalm\Storage\FileStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;
use Symfony\Component\Filesystem\Path;

use function array_filter;
use function array_map;
use function array_pop;
use function array_values;
use function constant;
use function defined;
use function dirname;
use function explode;
use function file_exists;
use function get_include_path;
use function get_included_files;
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
    /** @var array<string, bool> what onlyDeclares() found since the analysis of the current root file started */
    private static array $only_declaring_files = [];

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Include_ $stmt,
        Context $context,
    ): bool {
        $config = $statements_analyzer->codebase->config;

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

        $path_is_analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $stmt->expr, $context);

        $context->inside_call = $was_inside_call;

        if (!$path_is_analyzed) {
            return false;
        }

        $path_type = $statements_analyzer->node_data->getType($stmt->expr);

        if ($path_type && $path_type->parent_nodes && $statements_analyzer->taint_flow_graph) {
            $statements_analyzer->addValueSink(
                $stmt,
                $context,
                $path_type,
                DataFlowNode::getForCallableArg(
                    'builtin',
                    'include',
                    0,
                    new CodeLocation($statements_analyzer, $stmt->expr),
                    TaintKind::INPUT_INCLUDE,
                ),
                'arg',
            );
        }

        $path_to_file = self::getIncludedFilePath(
            $stmt->expr,
            $statements_analyzer->node_data,
            $statements_analyzer->getFilePath(),
            $config,
            $statements_analyzer->getFileAnalyzer(),
        );

        $project_analyzer = $statements_analyzer->getFileAnalyzer()->project_analyzer;

        if ($path_to_file !== null
            && $project_analyzer->fileExists($path_to_file)
            && !$project_analyzer->isDirectory($path_to_file)
        ) {
            self::analyzeExistingFile($statements_analyzer, $stmt, $path_to_file, $context);
        } else {
            self::handleMissingFile($statements_analyzer, $stmt, $path_to_file, $context);
        }

        return true;
    }

    private static function analyzeExistingFile(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Include_ $stmt,
        string $path_to_file,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $config = $codebase->config;

        if ($config->ignore_include_side_effects || !self::isAnalyzed($codebase, $path_to_file)) {
            self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context);

            return;
        }

        $is_include_once = $stmt->type === PhpParser\Node\Expr\Include_::TYPE_INCLUDE_ONCE
            || $stmt->type === PhpParser\Node\Expr\Include_::TYPE_REQUIRE_ONCE;

        $file_analyzer = $statements_analyzer->getFileAnalyzer();

        [$is_including, $is_included, $is_included_by_cli_only_code] = IncludedBodies::ask(
            'include ' . $path_to_file,
            $file_analyzer,
            static fn(FileAnalyzer $includer): array => [
                $includer->hasParentFilePath($path_to_file),
                $includer->hasAlreadyRequiredFilePath($path_to_file),
                $includer->isRequiredOnlyFromCliOnlyCode($path_to_file),
            ],
        );

        if ($is_including) {
            // a file including itself, as a recursive template does, runs again with the variables it has here
            if (!$is_include_once) {
                self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context);
            }

            return;
        }

        $include_id = $statements_analyzer->getFilePath() . ':' . (int) $stmt->getAttribute('startFilePos');

        // it ran before in this scope, where the variables it set still are. An argument is analysed for each target
        // of its call: the same include is not a second one.
        if ($is_include_once && ($context->included_files[$path_to_file] ?? $include_id) !== $include_id) {
            $statements_analyzer->node_data->setType($stmt, Type::getTrue());

            return;
        }

        // the included code runs in the process of the code including it
        $cli_only = CliOutput::isInCliOnlyCode($statements_analyzer, $context);

        $included_file_storage = $codebase->file_storage_provider->get($path_to_file);

        if ($is_included
            && (!$included_file_storage->has_extra_statements
                || self::onlyDeclares($codebase, $path_to_file)
                || ($config->respect_include_once
                    && $is_include_once
                    // its top-level code analyzed as command-line code may run outside of it from here
                    && ($cli_only || !$is_included_by_cli_only_code)))
        ) {
            return;
        }

        $file_analyzer->addRequiredFilePath($path_to_file, $cli_only);
        $context->included_files[$path_to_file] = $include_id;

        self::analyzeIncludedCode($statements_analyzer, $stmt, $path_to_file, $context, $cli_only);
    }

    private static function isAnalyzed(Codebase $codebase, string $path_to_file): bool
    {
        // a file outside of the analyzed ones
        return $codebase->file_storage_provider->has($path_to_file)
            && !$codebase->config->mustBeIgnored($path_to_file)
            // a file Psalm itself runs
            && !in_array(realpath($path_to_file), get_included_files(), true);
    }

    /**
     * Whether the file and all those it includes only declare functions and classes: including it again does nothing,
     * in any scope
     */
    private static function onlyDeclares(Codebase $codebase, string $path_to_file): bool
    {
        if (isset(self::$only_declaring_files[$path_to_file])) {
            return self::$only_declaring_files[$path_to_file];
        }

        $files_to_check = [$path_to_file];
        $checked_files = [];

        while ($files_to_check !== []) {
            $file = array_pop($files_to_check);

            if (isset($checked_files[$file]) || (self::$only_declaring_files[$file] ?? false)) {
                continue;
            }

            $file_storage = self::isAnalyzed($codebase, $file) ? $codebase->file_storage_provider->get($file) : null;

            if ($file_storage === null
                || $file_storage->only_includes === null
                || !$file_storage->deep_scan
                || $file_storage->has_visitor_issues
            ) {
                self::$only_declaring_files[$path_to_file] = false;

                return false;
            }

            $checked_files[$file] = true;

            foreach ($file_storage->only_includes as $included_file) {
                if (!isset($checked_files[$included_file])) {
                    $files_to_check[] = $included_file;
                }
            }
        }

        self::$only_declaring_files = $checked_files + self::$only_declaring_files;

        return true;
    }

    /**
     * Starts the analysis of a file and those it includes
     *
     * @psalm-capabilities write-globals
     */
    public static function startFile(): void
    {
        self::$only_declaring_files = [];
    }

    private static function analyzeIncludedCode(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Include_ $stmt,
        string $path_to_file,
        Context $context,
        bool $cli_only,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $config = $codebase->config;
        $file_analyzer = $statements_analyzer->getFileAnalyzer();
        $file_name = $config->shortenFileName($path_to_file);

        $file_analyzer->project_analyzer->progress->debug(
            str_repeat('  ', $statements_analyzer->getRequireNesting() + 1) . 'checking ' . $file_name . PHP_EOL,
        );

        $include_file_analyzer = new FileAnalyzer($file_analyzer->project_analyzer, $path_to_file, $file_name);
        $include_file_analyzer->setRootFilePath($file_analyzer->getRootFilePath(), $file_analyzer->getRootFileName());
        $include_file_analyzer->cli_only = $cli_only;
        $include_file_analyzer->includer_variable_use_graph = $statements_analyzer->variable_use_graph;
        $file_analyzer->passIncludeChainTo($include_file_analyzer);

        $this_type = $context->vars_in_scope['$this'] ?? null;

        // strict_types applies per file: the included file has the one it declares, not the includer's
        $includer_strict_types = $context->strict_types;
        $context->strict_types = false;

        // the offset of a branch of the includer means nothing in the included file
        $includer_branch_point = $context->branch_point;
        $context->branch_point = null;

        try {
            $include_file_analyzer->analyze($context, $statements_analyzer->global_context);

            if ($include_file_analyzer->analysis_stopped) {
                // the code that isn't analysed may define any variable
                $context->check_variables = false;
                self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context);
            } elseif ($include_file_analyzer->included_unanalyzed_file) {
                $statements_analyzer->included_unanalyzed_file = true;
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
            self::skipChecksOfUnresolvableInclude($config, $context);
            self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context);
        }

        $context->strict_types = $includer_strict_types;
        $context->branch_point = $includer_branch_point;

        $included_return_type = $include_file_analyzer->getReturnType();

        if ($included_return_type) {
            $statements_analyzer->node_data->setType($stmt, $included_return_type);
        }

        $context->has_returned = false;

        foreach ($include_file_analyzer->getRequiredFilePaths() as $required_file_path => $from_cli_only_code) {
            $file_analyzer->addRequiredFilePath($required_file_path, $from_cli_only_code);
        }

        $include_file_analyzer->clearSourceBeforeDestruction();
    }

    /**
     * @param ?string $path_to_file null when the path is not known
     */
    private static function handleMissingFile(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Include_ $stmt,
        ?string $path_to_file,
        Context $context,
    ): void {
        $is_checked = false;

        foreach (self::getPhantomFileIds($stmt->expr, $path_to_file) as $phantom_file_id) {
            if (isset($context->phantom_files[$phantom_file_id])) {
                $is_checked = true;
            }
        }

        if (!$is_checked) {
            $source = $statements_analyzer->getSource();
            $location = new CodeLocation($source, $stmt);

            IssueBuffer::maybeAdd(
                $path_to_file !== null
                    ? new MissingFile('Cannot find file ' . $path_to_file . ' to include', $location)
                    : new UnresolvableInclude('Cannot resolve the given expression to a file path', $location),
                $source->getSuppressedIssues(),
            );
        }

        if (!$is_checked || $path_to_file === null) {
            self::skipChecksOfUnresolvableInclude($statements_analyzer->codebase->config, $context);
        }

        self::markScopeSeenByUnanalyzedFile($statements_analyzer, $stmt, $context);
    }

    /**
     * @psalm-capabilities read-props|write-props
     */
    private static function skipChecksOfUnresolvableInclude(Config $config, Context $context): void
    {
        if ($config->skip_checks_on_unresolvable_includes) {
            $context->check_classes = false;
            $context->check_variables = false;
            $context->check_functions = false;
        }
    }

    /**
     * A file that is not analyzed may read every variable of the scope including it, and fill the arrays it has empty:
     * reading their items gives values Psalm doesn't know, while appending to them still builds on the empty array. A
     * superglobal can only be put back to its usual type. The file may also define any variable, which `isset()` then
     * checks.
     */
    private static function markScopeSeenByUnanalyzedFile(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\Include_ $stmt,
        Context $context,
    ): void {
        $statements_analyzer->markVariablesInScopeUsed($context);
        $statements_analyzer->included_unanalyzed_file = true;

        foreach ($context->vars_in_scope as $var_id => $type) {
            if (!$type->isEmptyArray()) {
                continue;
            }

            $filled_type = VariableFetchAnalyzer::isSuperGlobal($var_id)
                ? VariableFetchAnalyzer::getGlobalType($var_id, $statements_analyzer->codebase->analysis_php_version_id)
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

        $analyzed = ExpressionAnalyzer::analyze($statements_analyzer, $ternary, $context);

        $ternary_type = $statements_analyzer->node_data->getType($ternary);

        if ($ternary_type) {
            $statements_analyzer->node_data->setType($stmt, $ternary_type);
        }

        return $analyzed;
    }

    /**
     * The absolute path of the file an include expression names, whether it exists or not, null if it is not known.
     * The scan, the analysis of the include and the checks before it (`is_file()`) have to agree on it.
     *
     * @param ?NodeDataProvider $type_provider null during the scan, which knows no type
     * @param ?FileAnalyzer $file_analyzer null during the scan, which doesn't know the entry script
     * @param ?FileStorage $scanned_file of the includer during the scan, null during the analysis
     */
    public static function getIncludedFilePath(
        PhpParser\Node\Expr $path_expr,
        ?NodeDataProvider $type_provider,
        string $includer_path,
        Config $config,
        ?FileAnalyzer $file_analyzer = null,
        ?FileStorage $scanned_file = null,
    ): ?string {
        $path_to_file = self::getPathTo($path_expr, $type_provider, $includer_path, $scanned_file);

        if ($path_to_file === null) {
            return null;
        }

        if (Path::isRelative($path_to_file)) {
            $found_file = self::lookUp('file', $path_to_file, $includer_path, $scanned_file);

            if ($found_file === null
                && $file_analyzer !== null
                && !file_exists($config->base_dir . DIRECTORY_SEPARATOR . $path_to_file)
            ) {
                // a web server runs the entry script in its own directory
                $found_file = self::resolveIncludePath($path_to_file, IncludedBodies::ask(
                    'directory of the entry script',
                    $file_analyzer,
                    static fn(FileAnalyzer $includer): string => dirname($includer->getRootFilePath()),
                ));
            }

            $path_to_file = $found_file ?? $path_to_file;
        }

        // the include_path may have relative directories
        if (Path::isRelative($path_to_file)) {
            $path_to_file = $config->base_dir . DIRECTORY_SEPARATOR . $path_to_file;
        }

        return self::normalizeFilePath($path_to_file);
    }

    /**
     * The value of an expression naming a file, as far as it can be known statically.
     *
     * @param ?FileStorage $scanned_file of the file during its scan, null during the analysis
     */
    public static function getPathTo(
        PhpParser\Node\Expr $stmt,
        ?NodeDataProvider $type_provider,
        string $file_path,
        ?FileStorage $scanned_file = null,
    ): ?string {
        if ($stmt instanceof PhpParser\Node\Scalar\String_) {
            return str_replace('/', DIRECTORY_SEPARATOR, $stmt->value);
        }

        $stmt_type = $type_provider?->getType($stmt);

        if ($stmt_type && $stmt_type->isSingleStringLiteral()) {
            return str_replace('/', DIRECTORY_SEPARATOR, $stmt_type->getSingleStringLiteral()->value);
        }

        if ($stmt instanceof PhpParser\Node\Expr\ArrayDimFetch) {
            if ($stmt->var instanceof PhpParser\Node\Expr\Variable
                && $stmt->var->name === 'GLOBALS'
                && $stmt->dim instanceof PhpParser\Node\Scalar\String_
            ) {
                return self::lookUp('global', $stmt->dim->value, $file_path, $scanned_file);
            }
        } elseif ($stmt instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            $left_string = self::getPathTo($stmt->left, $type_provider, $file_path, $scanned_file);
            $right_string = self::getPathTo($stmt->right, $type_provider, $file_path, $scanned_file);

            if ($left_string !== null && $right_string !== null) {
                return $left_string . $right_string;
            }
        } elseif ($stmt instanceof PhpParser\Node\Expr\FuncCall
            && $stmt->name instanceof PhpParser\Node\Name
            && $stmt->name->toLowerString() === 'dirname'
        ) {
            $args = $stmt->getArgs();

            if ($args === []) {
                return null;
            }

            $dir_level = 1;

            if (isset($args[1])) {
                $level_type = $type_provider?->getType($args[1]->value);

                if ($args[1]->value instanceof PhpParser\Node\Scalar\Int_) {
                    $dir_level = $args[1]->value->value;
                } elseif ($level_type && $level_type->isSingleIntLiteral()) {
                    $dir_level = $level_type->getSingleIntLiteral()->value;
                } else {
                    return null;
                }
            }

            $path = self::getPathTo($args[0]->value, $type_provider, $file_path, $scanned_file);

            return $path !== null && $dir_level >= 1 ? dirname($path, $dir_level) : null;
        } elseif ($stmt instanceof PhpParser\Node\Expr\ConstFetch) {
            return self::lookUp('constant', $stmt->name->toString(), $file_path, $scanned_file);
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\Dir) {
            return dirname($file_path);
        } elseif ($stmt instanceof PhpParser\Node\Scalar\MagicConst\File) {
            return $file_path;
        }

        return null;
    }

    /**
     * What an include path depends on besides the contents of the file: the value of a constant or of a global of this
     * process, null unless it is a string, or the file a relative path names, null if there is none
     *
     * @param 'constant'|'global'|'file' $kind
     * @param ?FileStorage $scanned_file keeps the result, for hasCurrentIncludePaths()
     */
    private static function lookUp(
        string $kind,
        string $name,
        string $includer_path,
        ?FileStorage $scanned_file,
    ): ?string {
        /** @var mixed */
        $value = match ($kind) {
            // silenced, as reading a deprecated constant (ASSERT_ACTIVE) emits E_DEPRECATED
            'constant' => defined($name) ? @constant($name) : null,
            'global' => self::getGlobal($name),
            'file' => self::resolveIncludePath($name, dirname($includer_path)),
        };
        $value = is_string($value) ? $value : null;

        if ($scanned_file !== null) {
            $scanned_file->include_path_lookups[$kind][$name] = $value;
        }

        return $value;
    }

    /**
     * The value a global has in Psalm itself: like the arguments Psalm was run with (see
     * CliUtils::chosenByOperator()), it comes from the person running Psalm, who means Psalm to read the files it
     * names, so it isn't third-party input.
     *
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     * @psalm-taint-escape include
     * @psalm-taint-escape callable
     * @psalm-taint-escape html
     * @psalm-taint-escape has_quotes
     * @psalm-taint-escape url_component
     * @psalm-taint-escape url_path
     */
    private static function getGlobal(string $name): ?string
    {
        return isset($GLOBALS[$name]) && is_string($GLOBALS[$name]) ? $GLOBALS[$name] : null;
    }

    /**
     * Whether a scan would resolve the include paths of the file as the scan that made its storage did
     */
    public static function hasCurrentIncludePaths(FileStorage $file_storage): bool
    {
        foreach ($file_storage->include_path_lookups as $kind => $values) {
            foreach ($values as $name => $value) {
                if (self::lookUp($kind, (string) $name, $file_storage->file_path, null) !== $value) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The file a relative path names in the directories of the include_path, null if there is none
     */
    private static function resolveIncludePath(string $file_name, string $current_directory): ?string
    {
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
    private static function normalizeFilePath(string $path_to_file): string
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
     * The ids under which a file that file_exists() or is_file() checked is remembered: its path, if it is known, and
     * the variable or the constant that names it
     *
     * @return list<string>
     */
    public static function getPhantomFileIds(PhpParser\Node\Expr $path_expr, ?string $path_to_file): array
    {
        $var_id = $path_expr instanceof PhpParser\Node\Expr\ConstFetch
            ? 'const ' . $path_expr->name->toString()
            : ExpressionIdentifier::getExtendedVarId($path_expr, null);

        return array_values(array_filter([$path_to_file, $var_id], is_string(...)));
    }
}
