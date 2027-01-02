<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Fetch;

use PhpParser;
use PhpParser\NodeFinder;
use Psalm\Aliases;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Exception\CircularReferenceException;
use Psalm\Internal\Analyzer\ClassLikeAnalyzer;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IncludedBodies;
use Psalm\Internal\Analyzer\NamespaceAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Call\ArgumentsAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\SimpleTypeInferer;
use Psalm\Internal\Analyzer\Statements\Expression\SyntaxVersionAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\Codebase\ConstantTypeResolver;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Incremental\ReadRecorder;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Internal\Scanner\ExtensionStubSymbols;
use Psalm\Internal\Scanner\UnresolvedConstantComponent;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Issue\DeprecatedConstant;
use Psalm\Issue\ForbiddenCode;
use Psalm\Issue\ReservedWord;
use Psalm\Issue\UndefinedConstant;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TClassConstant;
use Psalm\Type\Atomic\TGlobalConstant;
use Psalm\Type\Atomic\TLiteralInt;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Union;
use WeakMap;

use function array_diff_key;
use function array_fill_keys;
use function array_key_exists;
use function array_keys;
use function count;
use function dirname;
use function get_defined_constants;
use function in_array;
use function preg_match;
use function preg_quote;
use function spl_object_id;
use function str_contains;
use function str_replace;
use function strrpos;
use function strtolower;
use function substr;

/**
 * @internal
 */
final class ConstFetchAnalyzer
{
    /** The constants of the standard streams, which only the command line has */
    private const STREAMS = ['STDIN' => true, 'STDOUT' => true, 'STDERR' => true];

    /** @var ?array<string, int> */
    private static ?array $constant_introductions = null;

    /** @var ?array<string, true> */
    private static ?array $native_constant_names = null;

    /** @var ?WeakMap<ClassLikeStorage, list<PhpParser\Node\Stmt>> */
    private static ?WeakMap $initialized_members = null;

    public static function analyze(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ConstFetch $stmt,
        Context $context,
    ): void {
        [$fq_const_name, $fallback_const_name] = self::resolveName($stmt->name, $statements_analyzer->getAliases());

        $literal_type = match (strtolower($fallback_const_name ?? $fq_const_name)) {
            'null' => Type::getNull(),
            'false' => Type::getFalse(),
            'true' => Type::getTrue(),
            default => null,
        };

        if ($literal_type !== null) {
            $statements_analyzer->node_data->setType($stmt, $literal_type);

            return;
        }

        $codebase = $statements_analyzer->codebase;

        // the constant PHP reads: the global one when the namespace has none of an unqualified name
        $const_name = $fq_const_name;
        $const_type = self::getConstType($statements_analyzer, $fq_const_name, $context);

        if ($const_type === null && $fallback_const_name !== null) {
            $const_name = $fallback_const_name;
            $const_type = self::getConstType($statements_analyzer, $fallback_const_name, $context);
        }

        $declared_name = self::getDeclaredName($codebase, $const_name);

        if (isset($codebase->config->forbidden_constants[$const_name])
            || isset($codebase->config->forbidden_constants[$declared_name])
        ) {
            IssueBuffer::maybeAdd(
                new ForbiddenCode(
                    'You have forbidden the use of ' . $const_name,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $const_name = $declared_name;

        if ($const_type !== null && $const_name === 'PHP_VERSION_ID') {
            // narrowed by a PHP_VERSION_ID comparison guarding this branch
            $const_type = $context->vars_in_scope[Context::PHP_VERSION_ID_VAR_ID] ?? $const_type;
        } elseif ($const_type !== null && $const_name === 'STDIN') {
            $const_type = self::taintStdin($statements_analyzer, $stmt, $context, $const_type);
        }

        if ($codebase->store_node_types) {
            $codebase->analyzer->addNodeReference(
                $statements_analyzer->getFilePath(),
                $stmt,
                $const_type
                    ? $const_name
                    : '*' . ($stmt->name->isFullyQualified() || $stmt->name->isRelative()
                        ? '\\' . $fq_const_name
                        : $statements_analyzer->getNamespace() . '-' . $stmt->name->toString()),
            );
        }

        $reference_location = $codebase->collect_locations
            ? new CodeLocation($statements_analyzer, $stmt)
            : null;
        $codebase->addReferenceToConstant(
            $const_name,
            $reference_location,
            $context,
            $statements_analyzer->getFilePath(),
        );

        // a namespaced constant added later shadows the global one an unqualified fetch uses now
        if ($const_name !== $fq_const_name) {
            $codebase->addReferenceToConstant(
                $fq_const_name,
                $reference_location,
                $context,
                $statements_analyzer->getFilePath(),
            );
        }

        // a native constant newer than the PHP Psalm runs on is unknown to it, but not undefined
        $is_dated_native = self::getIntroduction($const_name) !== null;

        if ($const_type) {
            self::checkDeprecated($statements_analyzer, $stmt, $const_name);
        }

        if ($const_type || $is_dated_native) {
            self::checkAvailability($statements_analyzer, $stmt, $context, $const_name, $fq_const_name);
        }

        if ($const_type) {
            self::checkDeclaredLater($statements_analyzer, $context, $stmt, $stmt);
            $statements_analyzer->node_data->setType($stmt, $const_type);
        } elseif ($is_dated_native) {
            $statements_analyzer->node_data->setType($stmt, Type::getMixed());
        } elseif ($context->check_consts) {
            IssueBuffer::maybeAdd(
                new UndefinedConstant(
                    'Const ' . ($stmt->name->isRelative() ? $fq_const_name : $stmt->name->toString())
                        . ' is not defined'
                        . ', consider enabling the allConstantsGlobal config option if scanning legacy codebases',
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * The constant a name reads and, for an unqualified name of a namespace, the global constant it reads when the
     * namespace has none of that name. The imports of classes only apply to the first part of a qualified name.
     *
     * @return array{string, ?string}
     * @psalm-capabilities read-props
     */
    public static function resolveName(PhpParser\Node\Name $name, Aliases $aliases): array
    {
        if (!$name->isUnqualified()) {
            return [Type::getFQCLNFromString($name->toCodeString(), $aliases), null];
        }

        $const_name = $name->toString();

        if (isset($aliases->constants[$const_name])) {
            return [$aliases->constants[$const_name], null];
        }

        $namespace = (string) $aliases->namespace;

        return $namespace === '' ? [$const_name, null] : [$namespace . '\\' . $const_name, $const_name];
    }

    /**
     * Reports a constant that top-level code uses before the flow reaches the `const` or define() of the file that
     * declares it, which throws in PHP
     */
    public static function checkDeclaredLater(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node\Expr\ConstFetch $fetch,
        PhpParser\Node $location_node,
        ?Aliases $aliases = null,
        string $needed_by = '',
    ): void {
        $codebase = $statements_analyzer->codebase;
        $declared = self::getDeclaredConstants($statements_analyzer, $context);

        if ($declared === []) {
            return;
        }

        $analysed = $statements_analyzer->getFileAnalyzer()->analysed_constants;
        [$fq_name, $global_name] = self::resolveName(
            $fetch->name,
            $aliases ?? $statements_analyzer->getAliases(),
        );
        $const_id = CodeUseGraph::constantMemberId($fq_name);

        if (isset($analysed[$const_id])) {
            return;
        }

        // an unqualified name falls back to the global constant while the namespace has none
        if ($global_name !== null) {
            $global_const_id = CodeUseGraph::constantMemberId($global_name);

            if (isset($analysed[$global_const_id])) {
                return;
            }

            if (!isset($declared[$const_id])) {
                // only one the file declares matters
                if (!isset($declared[$global_const_id])
                    || self::isDeclaredInCode($codebase, self::getDeclaredName($codebase, $fq_name))
                ) {
                    return;
                }

                $fq_name = $global_name;
                $const_id = $global_const_id;
            } elseif (!isset($declared[$global_const_id])
                && (self::getGlobalConstType($codebase, $global_name)
                    || self::isDeclaredInCode($codebase, $global_name))
            ) {
                return;
            }
        }

        // a declaration on some path only (a define() in a branch) counts, as it does for the rest of the analysis
        if (!isset($declared[$const_id])
            || self::isInContext($context, $fq_name)
            || self::isDeclaredElsewhere($codebase, $statements_analyzer->getFilePath(), $fq_name)
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new UndefinedConstant(
                'Const ' . $fq_name . ' is used before its declaration'
                    . ($needed_by !== '' ? ', by ' . $needed_by : ''),
                new CodeLocation($statements_analyzer, $location_node),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * Whether the context has the constant, e.g. from a defined() that may write its namespace in another case
     */
    private static function isInContext(Context $context, string $const_name): bool
    {
        if ($context->hasVariable($const_name)) {
            return true;
        }

        $const_id = CodeUseGraph::constantMemberId($const_name);

        foreach ($context->constants as $known_const_name => $_) {
            if (CodeUseGraph::constantMemberId($known_const_name) === $const_id) {
                return $context->hasVariable($known_const_name);
            }
        }

        return false;
    }

    /**
     * Counts the constants a loop of top-level code define()s as declared in all of the loop, as an iteration may
     * read what an earlier one declared
     *
     * @param array<PhpParser\Node> $loop_nodes
     */
    public static function declareLoopConstants(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        array $loop_nodes,
    ): void {
        if (!self::getDeclaredConstants($statements_analyzer, $context)) {
            return;
        }

        $finder = new NodeFinder();
        $deferred_calls = [];

        // an iteration doesn't run the calls of the functions it only declares
        foreach ($finder->findInstanceOf($loop_nodes, PhpParser\Node\FunctionLike::class) as $function) {
            foreach ($finder->findInstanceOf([$function], PhpParser\Node\Expr\FuncCall::class) as $call) {
                $deferred_calls[spl_object_id($call)] = true;
            }
        }

        foreach ($finder->findInstanceOf($loop_nodes, PhpParser\Node\Expr\FuncCall::class) as $call) {
            if (isset($deferred_calls[spl_object_id($call)])
                || !$call->name instanceof PhpParser\Node\Name
                || $call->name->toLowerString() !== 'define'
                || $call->isPartialFunctionApplication()
            ) {
                continue;
            }

            $args = ArgumentsAnalyzer::getCallMapArgs('define', $call->getArgs());

            if (!isset($args[0], $args[1])) {
                continue;
            }

            $const_name = self::getConstName(
                $args[0]->value,
                $statements_analyzer->node_data,
                $statements_analyzer->codebase,
                $statements_analyzer->getAliases(),
            );

            if ($const_name !== null) {
                $const_id = CodeUseGraph::constantMemberId($const_name);
                $statements_analyzer->getFileAnalyzer()->analysed_constants[$const_id] = true;
            }
        }
    }

    /**
     * Reports a constant declared further down the file that top-level code needs through the initializers of a
     * class it makes PHP evaluate (`new B`, `B::$b`: those of all its constants and property defaults, `B::C`: that
     * of C, or of every case and constant of an enum)
     */
    public static function checkClassDeclaredLater(
        StatementsAnalyzer $statements_analyzer,
        Context $context,
        PhpParser\Node $stmt,
        string $fq_class_name,
        ?string $const_name,
    ): void {
        $codebase = $statements_analyzer->codebase;

        if (!self::getDeclaredConstants($statements_analyzer, $context)
            || !$codebase->classlike_storage_provider->has($fq_class_name)
        ) {
            return;
        }

        $storage = $codebase->classlike_storage_provider->get($fq_class_name);
        $location = $storage->stmt_location;

        // a class of a stub needs no constant of the analysed code
        if (!$storage->user_defined || !$location) {
            return;
        }

        $const_name = $storage->is_enum ? null : $const_name;
        $initializers = [];

        foreach (self::getInitializedMembers($codebase, $storage, $location) as $class_stmt) {
            if ($class_stmt instanceof PhpParser\Node\Stmt\ClassConst) {
                foreach ($class_stmt->consts as $const) {
                    if ($const_name === null || $const->name->name === $const_name) {
                        $initializers[] = $const->value;
                    }
                }
            } elseif ($class_stmt instanceof PhpParser\Node\Stmt\EnumCase && $class_stmt->expr) {
                $initializers[] = $class_stmt->expr;
            } elseif ($class_stmt instanceof PhpParser\Node\Stmt\Property && $const_name === null) {
                foreach ($class_stmt->props as $prop) {
                    if ($prop->default) {
                        $initializers[] = $prop->default;
                    }
                }
            } elseif ($stmt instanceof PhpParser\Node\Expr\New_
                && $class_stmt instanceof PhpParser\Node\Stmt\ClassMethod
                && $class_stmt->name->toLowerString() === '__construct'
            ) {
                // the defaults of the constructor's parameters the call leaves out
                foreach ($class_stmt->params as $offset => $param) {
                    if ($param->default && !self::isPassed($stmt, $param, $offset)) {
                        $initializers[] = $param->default;
                    }
                }
            }
        }

        // the names in the initializers are those of the class's file: its namespace and its `use const`
        $aliases = $storage->aliases ?? new Aliases();
        $fetches = (new NodeFinder())->findInstanceOf($initializers, PhpParser\Node\Expr\ConstFetch::class);

        foreach ($fetches as $fetch) {
            self::checkDeclaredLater($statements_analyzer, $context, $fetch, $stmt, $aliases, "class $storage->name");
        }
    }

    /**
     * Whether a `new` gives a value to a parameter of the constructor
     *
     * @psalm-capabilities read-props
     */
    private static function isPassed(PhpParser\Node\Expr\New_ $stmt, PhpParser\Node\Param $param, int $offset): bool
    {
        foreach ($stmt->args as $arg_offset => $arg) {
            if (!$arg instanceof PhpParser\Node\Arg || $arg->unpack) {
                return true;
            }

            if ($arg->name
                ? $param->var instanceof PhpParser\Node\Expr\Variable && $arg->name->name === $param->var->name
                : $arg_offset === $offset
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The constants, enum cases, properties and constructor (without its body) of a class, found once per class:
     * finding the class in the statements of its file costs much more than checking them, at each of its uses
     *
     * @return list<PhpParser\Node\Stmt>
     */
    private static function getInitializedMembers(
        Codebase $codebase,
        ClassLikeStorage $storage,
        CodeLocation $location,
    ): array {
        self::$initialized_members ??= new WeakMap();
        $memoized = self::$initialized_members[$storage] ?? null;

        if ($memoized !== null) {
            ReadRecorder::contents($location->file_path);

            return $memoized;
        }

        $class = (new NodeFinder())->findFirst(
            $codebase->getStatementsForFile($location->file_path),
            static fn(PhpParser\Node $node): bool => $node instanceof PhpParser\Node\Stmt\ClassLike
                && $node->getStartFilePos() === $location->raw_file_start,
        );
        $members = [];

        foreach ($class instanceof PhpParser\Node\Stmt\ClassLike ? $class->stmts : [] as $class_stmt) {
            if ($class_stmt instanceof PhpParser\Node\Stmt\ClassMethod) {
                if ($class_stmt->name->toLowerString() !== '__construct') {
                    continue;
                }

                // the cache would otherwise keep the body alive
                $class_stmt = clone $class_stmt;
                $class_stmt->stmts = null;
            } elseif (!$class_stmt instanceof PhpParser\Node\Stmt\ClassConst
                && !$class_stmt instanceof PhpParser\Node\Stmt\EnumCase
                && !$class_stmt instanceof PhpParser\Node\Stmt\Property
            ) {
                continue;
            }

            $members[] = $class_stmt;
        }

        return self::$initialized_members[$storage] = $members;
    }

    /**
     * The constants the top-level code of the file declares (a define() in a function declares nothing until the
     * function is called), when the code is top-level code whose constants are checked and not hoisted: none once the
     * analysis has gone past all of them
     *
     * @return array<string, true>
     */
    private static function getDeclaredConstants(StatementsAnalyzer $statements_analyzer, Context $context): array
    {
        $source = $statements_analyzer->getSource();
        $codebase = $statements_analyzer->codebase;

        if (!$context->check_consts
            || $codebase->config->hoist_constants
            || (!$source instanceof FileAnalyzer && !$source instanceof NamespaceAnalyzer)
        ) {
            return [];
        }

        $file_analyzer = $statements_analyzer->getFileAnalyzer();

        if ($file_analyzer->declared_constants === null) {
            $file_storage = $codebase->file_storage_provider->get($statements_analyzer->getFilePath());
            $file_analyzer->declared_constants = [];

            foreach ($file_storage->constants as $const_name => $_) {
                $file_analyzer->declared_constants[CodeUseGraph::constantMemberId($const_name)] = true;
            }
        }

        // counted first: the comparison is then only made towards the end of the declarations
        if ($file_analyzer->declared_constants !== []
            && count($file_analyzer->analysed_constants) >= count($file_analyzer->declared_constants)
            && array_diff_key($file_analyzer->declared_constants, $file_analyzer->analysed_constants) === []
        ) {
            $file_analyzer->declared_constants = [];
        }

        return $file_analyzer->declared_constants;
    }

    /**
     * Whether the constant also exists outside the file: a native one (the file then only polyfills it), or one a
     * stub or another file declares
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private static function isDeclaredElsewhere(Codebase $codebase, string $file_path, string $const_name): bool
    {
        if (array_key_exists($const_name, $codebase->config->getPredefinedConstants())) {
            return true;
        }

        // the storages are keyed by the lowercase path
        $file_path = strtolower($file_path);
        $const_id = CodeUseGraph::constantMemberId($const_name);

        foreach (FileStorageProvider::getAll() as $other_file_path => $file_storage) {
            if ($other_file_path === $file_path) {
                continue;
            }

            foreach ($file_storage->constants as $other_const_name => $_) {
                if (CodeUseGraph::constantMemberId($other_const_name) === $const_id) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Reports a native constant introduced after the analysed PHP version, unless code guards it or
     * declares it (a polyfill)
     */
    private static function checkAvailability(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ConstFetch $stmt,
        Context $context,
        string $const_name,
        string $fq_const_name,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $since_php_version_id = self::getIntroducingPhpVersionId($codebase, $const_name);

        if ($since_php_version_id === null
            || ($codebase->getGuardedPhpVersionId($context) ?? $codebase->analysis_php_version_id)
                >= $since_php_version_id
            || self::isDeclaredInCode($codebase, $fq_const_name)
            || self::isDeclaredInCode($codebase, $const_name)
        ) {
            return;
        }

        $is_defined = $context->vars_in_scope[Context::PHP_CONSTANT_VAR_ID_PREFIX . $const_name] ?? null;

        // a loop or a `try` may not have reached the define()
        if ($is_defined?->isTrue() === true
            && !$is_defined->possibly_undefined
            && !$is_defined->possibly_undefined_from_try
        ) {
            return;
        }

        IssueBuffer::maybeAdd(
            new UndefinedConstant(
                'Constant ' . $const_name . ' ' . $codebase->getUnavailableSymbolMessageSuffix($since_php_version_id),
                new CodeLocation($statements_analyzer, $stmt),
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The PHP version that introduced a native global constant after the analysed one, or null when
     * the analysed version has it or it can't be dated (see bin/stubs/gen_constant_introductions.php)
     */
    public static function getIntroducingPhpVersionId(Codebase $codebase, string $const_name): ?int
    {
        $since_php_version_id = self::getIntroduction($const_name);

        return $since_php_version_id !== null && $since_php_version_id > $codebase->analysis_php_version_id
            ? $since_php_version_id
            : null;
    }

    /**
     * Whether the constant is a native global one, of the PHP Psalm runs on, of another version or of an extension
     * Psalm has stubs for: not one the code Psalm loaded defines, like the files the project autoloads
     */
    public static function isNative(string $const_name): bool
    {
        return self::isProvidedByPhp($const_name)
            || self::getIntroduction($const_name) !== null
            || ExtensionStubSymbols::getExtensions(strtolower($const_name)) !== [];
    }

    /**
     * Whether the PHP Psalm runs on, or one of its loaded extensions, has the constant: no analysed code can define it
     */
    public static function isProvidedByPhp(string $const_name): bool
    {
        if (self::$native_constant_names === null) {
            self::$native_constant_names = [];

            foreach (get_defined_constants(true) as $extension => $constants) {
                if ($extension !== 'user') {
                    self::$native_constant_names += array_fill_keys(array_keys($constants), true);
                }
            }
        }

        return isset(self::$native_constant_names[$const_name]);
    }

    /**
     * The PHP version that introduced a native global constant, if it is dated
     */
    private static function getIntroduction(string $const_name): ?int
    {
        if (self::$constant_introductions === null) {
            /** @var array<string, int> */
            $introductions = require dirname(__DIR__, 7) . '/dictionaries/ConstantIntroductions.php';
            self::$constant_introductions = $introductions;
        }

        return self::$constant_introductions[$const_name] ?? null;
    }

    /**
     * Whether scanned PHP code (a project or autoloaded file, not a stub) declares the constant, as a polyfill does
     *
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    public static function isDeclaredInCode(Codebase $codebase, string $const_name): bool
    {
        foreach (FileStorageProvider::getAll() as $file_path => $file_storage) {
            if (isset($file_storage->constants[$const_name]) && !$codebase->scanner->isStubFile($file_path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The STDIN stream (php://stdin) yields user-controlled data, so reading from it
     * is treated as a taint source.
     */
    private static function taintStdin(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ConstFetch $stmt,
        Context $context,
        Union $type,
    ): Union {
        if (!$graph = $statements_analyzer->getTaintFlowGraphWithSuppressed()) {
            return $type;
        }

        [$added_taints, $removed_taints] = $statements_analyzer->getHandlerTaints($stmt, $context);

        $taints = ($statements_analyzer->codebase->getInputTaints() | $added_taints) & ~$removed_taints;

        if ($taints === 0) {
            return $type;
        }

        $location = new CodeLocation($statements_analyzer, $stmt);

        $source = DataFlowNode::getForTaint('STDIN', $location, $taints);
        $graph->addSource($source);

        return $type->setParentNodes([$source->id => $source]);
    }

    public static function getGlobalConstType(
        Codebase $codebase,
        string $const_name,
    ): ?Union {
        if (isset(self::STREAMS[$const_name])) {
            return Type::getResource();
        }

        // defined once a session starts: empty, or the session name and id when the id isn't in a cookie
        if ($const_name === 'SID') {
            return Type::getString();
        }

        $stubbed_const_type = $codebase->getStubbedConstantType($const_name);

        if ($stubbed_const_type) {
            return $stubbed_const_type;
        }

        $predefined_constants = $codebase->config->getPredefinedConstants();

        if (array_key_exists($const_name, $predefined_constants)) {
            switch ($const_name) {
                case 'DIRECTORY_SEPARATOR':
                case 'PATH_SEPARATOR':
                case 'PHP_EOL':
                    return Type::getSingleLetter();

                case 'DEFAULT_INCLUDE_PATH':
                case 'GD_VERSION':
                case 'GMP_MPIR_VERSION':
                case 'GMP_VERSION':
                case 'ICONV_IMPL':
                case 'ICONV_VERSION':
                case 'INTL_ICU_DATA_VERSION':
                case 'INTL_ICU_VERSION':
                case 'LIBENCHANT_VERSION':
                case 'LIBEXSLT_DOTTED_VERSION':
                case 'LIBXML_DOTTED_VERSION':
                case 'LIBXML_LOADED_VERSION':
                case 'LIBXSLT_DOTTED_VERSION':
                case 'MB_ONIGURUMA_VERSION':
                case 'ODBC_TYPE':
                case 'OPENSSL_VERSION_TEXT':
                case 'PASSWORD_ARGON2_PROVIDER':
                case 'PCRE_VERSION':
                case 'PGSQL_LIBPQ_VERSION':
                case 'PGSQL_LIBPQ_VERSION_STR':
                case 'PHP_BUILD_DATE':
                case 'PHP_SAPI':
                case 'PHP_SHLIB_SUFFIX':
                case 'PHP_VERSION':
                case 'READLINE_LIB':
                case 'SODIUM_LIBRARY_VERSION':
                case 'XML_SAX_IMPL':
                case 'ZEND_VM_KIND':
                case 'ZLIB_VERSION':
                    return Type::getNonEmptyString();

                case 'PHP_BINARY':
                    return new Union([new TString(is_php_binary: true)]);

                case 'GD_EXTRA_VERSION':
                case 'PEAR_EXTENSION_DIR':
                case 'PEAR_INSTALL_DIR':
                case 'PHP_BINDIR':
                case 'PHP_BUILD_PROVIDER':
                case 'PHP_CONFIG_FILE_PATH':
                case 'PHP_CONFIG_FILE_SCAN_DIR':
                case 'PHP_DATADIR':
                case 'PHP_EXTENSION_DIR':
                case 'PHP_EXTRA_VERSION':
                case 'PHP_LIBDIR':
                case 'PHP_LOCALSTATEDIR':
                case 'PHP_MANDIR':
                case 'PHP_OS':
                case 'PHP_PREFIX':
                case 'PHP_SBINDIR':
                case 'PHP_SYSCONFDIR':
                    return Type::getString();

                case 'PHP_OS_FAMILY':
                    $families = [
                        TLiteralString::make('BSD'),
                        TLiteralString::make('Darwin'),
                        TLiteralString::make('Linux'),
                        TLiteralString::make('Solaris'),
                        TLiteralString::make('Unknown'),
                        TLiteralString::make('Windows'),
                    ];

                    if ($codebase->analysis_php_version_id >= 8_06_00) {
                        $families[] = TLiteralString::make('AIX');
                    }

                    return new Union($families);

                // ints before PHP 7.4, strings since
                case 'PASSWORD_DEFAULT':
                case 'PASSWORD_BCRYPT':
                    if ($codebase->analysis_php_version_id < 7_04_00) {
                        return new Union([new TLiteralInt(1)]);
                    }
                    break;

                case 'PASSWORD_ARGON2I':
                    if ($codebase->analysis_php_version_id < 7_04_00) {
                        return new Union([new TLiteralInt(2)]);
                    }
                    break;

                case 'PASSWORD_ARGON2ID':
                    if ($codebase->analysis_php_version_id < 7_04_00) {
                        return new Union([new TLiteralInt(3)]);
                    }
                    break;

                case 'PHP_MAJOR_VERSION':
                case 'PHP_MINOR_VERSION':
                case 'PHP_RELEASE_VERSION':
                case 'PHP_FLOAT_DIG':
                    return Type::getInt();

                // 32 or 64 bit
                case 'PHP_INT_MIN':
                    return Type::getIntRange(null, -2_147_483_648);

                case 'PHP_INT_MAX':
                    return Type::getIntRange(2_147_483_647, null);

                case 'PHP_INT_SIZE':
                    return new Union([new TLiteralInt(4), new TLiteralInt(8)]);

                case 'PHP_DEBUG':
                case 'PHP_ZTS':
                    return $codebase->analysis_php_version_id >= 8_04_00
                        ? Type::getBool()
                        : Type::getIntRange(0, 1);

                case 'GD_BUNDLED':
                    return Type::getIntRange(0, 1);

                case 'MYSQLI_IS_MARIADB':
                case 'PCRE_JIT_SUPPORT':
                case 'ZEND_DEBUG_BUILD':
                case 'ZEND_THREAD_SAFE':
                    return Type::getBool();

                case 'GD_MAJOR_VERSION':
                case 'GD_MINOR_VERSION':
                case 'GD_RELEASE_VERSION':
                case 'PCRE_VERSION_MAJOR':
                case 'PCRE_VERSION_MINOR':
                case 'PHP_WINDOWS_VERSION_BUILD':
                case 'PHP_WINDOWS_VERSION_MAJOR':
                case 'PHP_WINDOWS_VERSION_MINOR':
                case 'PHP_WINDOWS_VERSION_PLATFORM':
                case 'PHP_WINDOWS_VERSION_PRODUCTTYPE':
                case 'PHP_WINDOWS_VERSION_SP_MAJOR':
                case 'PHP_WINDOWS_VERSION_SP_MINOR':
                case 'PHP_WINDOWS_VERSION_SUITEMASK':
                case 'SODIUM_LIBRARY_MAJOR_VERSION':
                case 'SODIUM_LIBRARY_MINOR_VERSION':
                    return Type::getIntRange(0, null);

                case 'CURLVERSION_NOW':
                case 'LIBEXSLT_VERSION':
                case 'LIBXML_VERSION':
                case 'LIBXSLT_VERSION':
                case 'OPENSSL_VERSION_NUMBER':
                case 'PHP_FD_SETSIZE':
                case 'PHP_MAXPATHLEN':
                case 'PHP_VERSION_ID':
                case 'ZLIB_VERNUM':
                    return Type::getIntRange(1, null);

                case 'PHP_FLOAT_EPSILON':
                case 'PHP_FLOAT_MAX':
                case 'PHP_FLOAT_MIN':
                    return Type::getFloat();
            }

            return ClassLikeAnalyzer::getTypeFromValue($predefined_constants[$const_name]);
        }

        return null;
    }

    /**
     * The global constant a name written as a docblock type is, or null if it is the name of a class or of nothing
     */
    public static function getDocblockConstant(Codebase $codebase, TNamedObject $type): ?TGlobalConstant
    {
        // only a name written in a docblock has an offset: the name of a type hint or of a `new` is a class
        if ($type->offset_start === null) {
            return null;
        }

        $const_names = self::getGlobalConstNames($codebase);
        $const_name = $type->imported_constant ?? $type->value;
        ReadRecorder::constantName($const_name);

        if ($type->text !== null) {
            ReadRecorder::constantName($type->text);
        }

        $const_name = self::getDeclaredName($codebase, $const_name);

        if (!isset($const_names[$const_name])) {
            // an unqualified name of a namespace falls back to the global constant, as in PHP
            if ($type->imported_constant !== null
                || $type->text === null
                || !isset($const_names[$type->text])
                || str_contains($type->text, '\\')
            ) {
                return null;
            }

            $const_name = $type->text;
        }

        if ($type::class !== TNamedObject::class
            || $type->is_static
            || $type->extra_types
            || $codebase->classOrInterfaceOrEnumExists($type->value)
        ) {
            return null;
        }

        return new TGlobalConstant($const_name, null, $type->from_docblock);
    }

    /**
     * Whether a type is a constant, or a name like `Integer` that no class has, which TypeExpander replaces by the
     * type of its value
     */
    public static function isConstantType(Codebase $codebase, Atomic $type): bool
    {
        return $type instanceof TClassConstant
            || $type instanceof TGlobalConstant
            || ($type instanceof TNamedObject
                && (self::getDocblockConstant($codebase, $type) !== null
                    || TypeExpander::getTypesOfDocblockName($codebase, $type) !== null));
    }

    /**
     * The name the declaration of a constant gives it, whose namespace may be in another case than in $const_name, or
     * $const_name if there is no declaration
     */
    public static function getDeclaredName(Codebase $codebase, string $const_name): string
    {
        if (!str_contains($const_name, '\\')) {
            return $const_name;
        }

        ReadRecorder::constantName($const_name);
        $const_names = self::getGlobalConstNames($codebase);

        return $const_names[$const_name]
            ?? $const_names[CodeUseGraph::constantMemberId($const_name)]
            ?? $const_name;
    }

    /**
     * @return array<string, string>
     */
    public static function getGlobalConstNames(Codebase $codebase): array
    {
        if ($codebase->global_constant_names !== null) {
            return $codebase->global_constant_names;
        }

        // the callers record the names they look for
        $is_recording = ReadRecorder::$enabled;
        ReadRecorder::$enabled = false;
        $const_names = [];
        $names_by_id = [];
        $declarations = [$codebase->getAllStubbedConstants(), $codebase->config->getPredefinedConstants()];

        foreach ($codebase->file_storage_provider->getAll() as $file_storage) {
            $declarations[] = $file_storage->constants;
        }

        foreach ($declarations as $constants) {
            foreach ($constants as $const_name => $_) {
                $const_names[$const_name] = $const_name;

                // define('\Foo\BAR', 1) keeps the first backslash in the name, which no fetch can read
                if (str_contains($const_name, '\\') && $const_name[0] !== '\\') {
                    $names_by_id[CodeUseGraph::constantMemberId($const_name)] ??= $const_name;
                }
            }
        }

        ReadRecorder::$enabled = $is_recording;

        return $codebase->global_constant_names = $const_names + $names_by_id;
    }

    /**
     * The types of the global constants whose names match a wildcard (`PHP_URL_*`), by name
     *
     * @return array<string, Union>
     */
    public static function getGlobalConstTypesByWildcard(Codebase $codebase, string $pattern): array
    {
        if (ReadRecorder::$enabled) {
            // the next file has to read the classes these constants name too
            return self::findGlobalConstTypesByWildcard($codebase, $pattern);
        }

        return $codebase->global_constant_types_by_wildcard[$pattern]
            ??= self::findGlobalConstTypesByWildcard($codebase, $pattern);
    }

    /**
     * The types of the global constants a type names, by name: those of its namespace, or else the global ones
     *
     * @return array<string, Union>
     */
    public static function getTypesOfGlobalConstant(Codebase $codebase, TGlobalConstant $constant): array
    {
        $types = self::getGlobalConstTypesByWildcard($codebase, $constant->const_name);

        return $types === [] && $constant->fallback_const_name !== null
            ? self::getGlobalConstTypesByWildcard($codebase, $constant->fallback_const_name)
            : $types;
    }

    /**
     * @return array<string, Union>
     */
    private static function findGlobalConstTypesByWildcard(Codebase $codebase, string $pattern): array
    {
        [$namespace_name, $short_pattern] = self::splitName($pattern);
        // the wildcard stays within the namespace of the pattern, whose case PHP ignores
        $regex = '/^'
            . ($namespace_name !== '' ? '(?i:' . preg_quote($namespace_name . '\\', '/') . ')' : '')
            . str_replace('\\*', '[^\\\\]*', preg_quote($short_pattern, '/'))
            . '$/';
        $types = [];

        foreach ($codebase->file_storage_provider->getAll() as $file_storage) {
            foreach ($file_storage->constants as $const_name => $const_type) {
                if (preg_match($regex, $const_name) === 1) {
                    $types[$const_name] = isset($file_storage->unresolved_constants[$const_name])
                        ? self::resolveConstType($codebase, $file_storage->unresolved_constants[$const_name])
                        : $const_type;
                }
            }
        }

        foreach ($codebase->getAllStubbedConstants() as $const_name => $const_type) {
            if (!isset($types[$const_name]) && preg_match($regex, $const_name) === 1) {
                $unresolved = $codebase->getUnresolvedGlobalConstant($const_name);

                $types[$const_name] = $unresolved !== null
                    ? self::resolveConstType($codebase, $unresolved)
                    : $const_type;
            }
        }

        foreach ($codebase->config->getPredefinedConstants() as $const_name => $_) {
            if (!isset($types[$const_name]) && preg_match($regex, $const_name) === 1) {
                $types[$const_name] = self::getGlobalConstType($codebase, $const_name) ?? Type::getMixed();
            }
        }

        return $types;
    }

    /**
     * The type of the constant a fetch reads
     */
    public static function getFetchedConstType(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ConstFetch $stmt,
        ?Context $context,
    ): ?Union {
        [$fq_const_name, $fallback_const_name] = self::resolveName($stmt->name, $statements_analyzer->getAliases());

        return self::getConstType($statements_analyzer, $fq_const_name, $context)
            ?? ($fallback_const_name !== null
                ? self::getConstType($statements_analyzer, $fallback_const_name, $context)
                : null);
    }

    /**
     * The type of the constant of that very name, without the fallback of a namespace to the global constants
     */
    public static function getConstType(
        StatementsAnalyzer $statements_analyzer,
        string $const_name,
        ?Context $context,
    ): ?Union {
        // whatever a polyfill defines, whose fopen() may fail
        if (isset(self::STREAMS[$const_name])) {
            return Type::getResource();
        }

        [$namespace_name, $short_const_name] = self::splitName($const_name);
        [$analysed_type, $type_in_any_file] = IncludedBodies::ask(
            'analysed constant ' . $const_name,
            $statements_analyzer->getFileAnalyzer(),
            static fn(FileAnalyzer $_): array => [
                NamespaceAnalyzer::getConstantsForNamespace($namespace_name)[$short_const_name] ?? null,
                NamespaceAnalyzer::getConstantOfAnyFile($namespace_name, $short_const_name),
            ],
        );

        if ($analysed_type !== null) {
            return $analysed_type;
        }

        if ($context && $context->hasVariable($const_name)) {
            return $context->vars_in_scope[$const_name];
        }

        $codebase = $statements_analyzer->codebase;
        $declared_name = self::getDeclaredName($codebase, $const_name);

        if ($declared_name !== $const_name) {
            return self::getConstType($statements_analyzer, $declared_name, $context);
        }

        if ($context?->unexpected_constants !== null) {
            $unexpected_type = ($context->unexpected_constants)($const_name);

            if ($unexpected_type !== null) {
                return $unexpected_type;
            }
        }

        $declaration = self::getDeclaration($statements_analyzer, $const_name);
        $unresolved = $declaration
            ? $declaration['unresolved']
            : $codebase->getUnresolvedGlobalConstant($const_name);

        if ($unresolved !== null) {
            return self::resolveConstType($codebase, $unresolved, $statements_analyzer);
        }

        return $declaration
            ? $declaration['type']
            // only for a constant the scan doesn't know, e.g. by a name in a variable: else the type would depend on
            // which file is analysed first
            : self::getGlobalConstType($codebase, $const_name)
                ?? $type_in_any_file;
    }

    /**
     * What declares a constant in the files that the analysed file or the root file includes.
     *
     * The constants of the file of the code are known as when the file is analysed itself, also when the root file
     * doesn't include it (a method followed into its class's file).
     *
     * @return ?array{type: Union, unresolved: ?UnresolvedConstantComponent, is_deprecated: bool}
     */
    private static function getDeclaration(StatementsAnalyzer $statements_analyzer, string $const_name): ?array
    {
        $file_storage_provider = $statements_analyzer->codebase->file_storage_provider;
        $checked_file_path = $statements_analyzer->getFilePath();

        return IncludedBodies::ask(
            'constant ' . $const_name . ' of ' . $checked_file_path,
            $statements_analyzer->getFileAnalyzer(),
            static function (FileAnalyzer $includer) use (
                $file_storage_provider,
                $checked_file_path,
                $const_name,
            ): ?array {
                foreach ([$includer->getRootFilePath(), $checked_file_path] as $file_path) {
                    $file_path = $file_storage_provider->get($file_path)->declaring_constants[$const_name] ?? null;

                    $file_storage = $file_path !== null ? $file_storage_provider->find($file_path) : null;

                    // the declaring file may have been scanned again without the constant, or deleted
                    if (isset($file_storage->constants[$const_name])) {
                        return [
                            'type' => $file_storage->constants[$const_name],
                            'unresolved' => $file_storage->unresolved_constants[$const_name] ?? null,
                            'is_deprecated' => isset($file_storage->deprecated_constants[$const_name]),
                        ];
                    }
                }

                return null;
            },
        );
    }

    /**
     * The namespace and the short name of a constant
     *
     * @return array{string, string}
     * @psalm-pure
     */
    private static function splitName(string $const_name): array
    {
        $separator = strrpos($const_name, '\\');

        return $separator === false
            ? ['', $const_name]
            : [substr($const_name, 0, $separator), substr($const_name, $separator + 1)];
    }

    /**
     * Reports a constant that PHP, or its declaration with @deprecated or #[\Deprecated], deprecates
     */
    private static function checkDeprecated(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\ConstFetch $stmt,
        string $const_name,
    ): void {
        $message = PhpDeprecations::getConstantMessage($const_name);

        if ($message === null) {
            $is_deprecated = self::getDeclaration($statements_analyzer, $const_name)['is_deprecated']
                ?? $statements_analyzer->codebase->isDeprecatedGlobalConstant($const_name);

            if (!$is_deprecated) {
                return;
            }

            $message = 'Constant ' . $const_name . ' is deprecated';
        }

        IssueBuffer::maybeAdd(
            new DeprecatedConstant($message, new CodeLocation($statements_analyzer, $stmt)),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The id under which `defined()` records a constant without a declaration, so that a check of it
     * (`defined('X') && is_string(X)`) narrows it; declared constants have their own type and no id
     *
     * @return non-falsy-string|null
     */
    public static function getUndeclaredConstVarId(
        PhpParser\Node\Expr\ConstFetch $stmt,
        StatementsAnalyzer $statements_analyzer,
    ): ?string {
        if (!$stmt->name->isUnqualified() && !$stmt->name->isFullyQualified()) {
            return null;
        }

        /** @var non-falsy-string $const_name PHP has no name '0' */
        $const_name = $stmt->name->toString();

        if (in_array(strtolower($const_name), ['true', 'false', 'null'], true)
            || self::getFetchedConstType($statements_analyzer, $stmt, null) !== null
        ) {
            return null;
        }

        return $const_name;
    }

    /**
     * @psalm-pure
     */
    public static function isConstVarId(string $var_id): bool
    {
        return $var_id !== Context::PHP_VERSION_ID_VAR_ID
            && $var_id !== Context::PHP_SYMBOL_GUARD_VAR_ID
            && $var_id !== Context::PHP_SAPI_VAR_ID
            && preg_match('/^[a-zA-Z_\x80-\xff][\w\x80-\xff]*(\\\\[a-zA-Z_\x80-\xff][\w\x80-\xff]*)*$/', $var_id) === 1;
    }

    /**
     * The type of the value of a constant depending on classes, e.g. an enum case, known once they are
     */
    private static function resolveConstType(
        Codebase $codebase,
        UnresolvedConstantComponent $value,
        ?StatementsAnalyzer $statements_analyzer = null,
    ): Union {
        try {
            return ConstantTypeResolver::resolveUnion($codebase->classlikes, $value, $statements_analyzer);
        } catch (CircularReferenceException) {
            // reported where the class constant it refers to is declared
            return Type::getMixed();
        }
    }

    public static function setConstType(
        StatementsAnalyzer $statements_analyzer,
        string $const_name,
        Union $const_type,
        Context $context,
    ): void {
        $context->vars_in_scope[$const_name] = $const_type;
        $context->constants[$const_name] = $const_type;

        $source = $statements_analyzer->getSource();

        // as a `const` or define() of top-level code runs: one in a function runs only once it is called
        if ($source instanceof FileAnalyzer || $source instanceof NamespaceAnalyzer) {
            $const_id = CodeUseGraph::constantMemberId($const_name);
            $statements_analyzer->getFileAnalyzer()->analysed_constants[$const_id] = true;
        }

        if ($source instanceof NamespaceAnalyzer) {
            // define() takes the fully qualified name, the namespace of the code doesn't apply to it
            [$namespace_name, $short_const_name] = self::splitName($const_name);

            if (strtolower($namespace_name) === strtolower($source->getNamespace())) {
                $source->setConstType($short_const_name, $const_type);
            }
        }
    }

    public static function getConstName(
        PhpParser\Node\Expr $first_arg_value,
        NodeDataProvider $type_provider,
        Codebase $codebase,
        Aliases $aliases,
    ): ?string {
        $const_name = null;

        if ($first_arg_value instanceof PhpParser\Node\Scalar\String_) {
            $const_name = $first_arg_value->value;
        } elseif ($first_arg_type = $type_provider->getType($first_arg_value)) {
            if ($first_arg_type->isSingleStringLiteral()) {
                $const_name = $first_arg_type->getSingleStringLiteral()->value;
            }
        } else {
            $simple_type = SimpleTypeInferer::infer($codebase, $type_provider, $first_arg_value, $aliases);

            if ($simple_type && $simple_type->isSingleStringLiteral()) {
                $const_name = $simple_type->getSingleStringLiteral()->value;
            }
        }

        // define() accepts any string, but only a name a constant fetch can spell is tracked: the context keeps
        // constants with its variables, where `''`, `'0'` or `'a->b'` would not be read as a constant
        return $const_name !== null && self::isTrackedConstName($const_name) ? $const_name : null;
    }

    /**
     * Whether a constant fetch can spell the name given to define()
     *
     * @psalm-pure
     */
    public static function isTrackedConstName(string $const_name): bool
    {
        return preg_match(
            '/^\\\\?[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(?:\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*$/D',
            $const_name,
        ) === 1;
    }

    public static function analyzeConstAssignment(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Stmt\Const_ $stmt,
        Context $context,
    ): void {
        foreach ($stmt->consts as $const) {
            self::checkDeprecatedName(
                $statements_analyzer,
                $const->name->name,
                new CodeLocation($statements_analyzer, $const->name),
            );

            SyntaxVersionAnalyzer::analyzeInitializer(
                $statements_analyzer,
                [$const->value],
                $statements_analyzer->getSuppressedIssues(),
            );

            ExpressionAnalyzer::analyze($statements_analyzer, $const->value, $context);

            self::setDeclaredConstType(
                $statements_analyzer,
                $const->name->name,
                $statements_analyzer->node_data->getType($const->value) ?? Type::getMixed(),
                $context,
            );
        }
    }

    /**
     * Sets the type of a constant declared with `const` in the current namespace
     */
    public static function setDeclaredConstType(
        StatementsAnalyzer $statements_analyzer,
        string $const_name,
        Union $const_type,
        Context $context,
    ): void {
        $namespace = $statements_analyzer->getNamespace();

        // the context is shared by the namespaces of a file, so it knows the constant by its fully qualified name
        $fq_const_name = $namespace !== null && $namespace !== ''
            ? $namespace . '\\' . $const_name
            : $const_name;

        self::setConstType($statements_analyzer, $fq_const_name, $const_type, $context);
    }

    /**
     * Reports a constant, declared with `const` or define(), whose name PHP deprecates
     */
    public static function checkDeprecatedName(
        StatementsAnalyzer $statements_analyzer,
        string $const_name,
        CodeLocation $code_location,
    ): void {
        [, $name] = self::splitName($const_name);
        $message = PhpDeprecations::getConstantNameMessage($name);

        if ($message !== null) {
            IssueBuffer::maybeAdd(
                new ReservedWord($message, $code_location, $name),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }
}
