<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer\Statements\Expression\Call;

use PhpParser;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\AssertionFinder;
use Psalm\Internal\Analyzer\Statements\Expression\AssignmentAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\ArithmeticOpAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\BinaryOp\GuardedClasses;
use Psalm\Internal\Analyzer\Statements\Expression\ClassConstAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ArrayFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\Fetch\ConstFetchAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\IncludeAnalyzer;
use Psalm\Internal\Analyzer\Statements\Expression\TimingComparisonAnalyzer;
use Psalm\Internal\Analyzer\Statements\ExpressionAnalyzer;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Codebase\PhpDeprecations;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Type\Comparator\TypeComparisonResult;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeCombiner;
use Psalm\Issue\DeprecatedFunction;
use Psalm\Issue\ForbiddenCode;
use Psalm\Issue\PossibleRawObjectIteration;
use Psalm\Issue\RawObjectIteration;
use Psalm\Issue\RedundantFunctionCall;
use Psalm\Issue\RedundantFunctionCallGivenDocblockType;
use Psalm\Issue\ReservedWord;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualArray;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\Scalar\VirtualString;
use Psalm\Node\VirtualArrayItem;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TBool;
use Psalm\Type\Atomic\TClassString;
use Psalm\Type\Atomic\TClosedResource;
use Psalm\Type\Atomic\TDependentGetClass;
use Psalm\Type\Atomic\TDependentGetDebugType;
use Psalm\Type\Atomic\TDependentGetType;
use Psalm\Type\Atomic\TEnumCase;
use Psalm\Type\Atomic\TFloat;
use Psalm\Type\Atomic\TInt;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TLowercaseString;
use Psalm\Type\Atomic\TMixed;
use Psalm\Type\Atomic\TNamedObject;
use Psalm\Type\Atomic\TNonFalsyString;
use Psalm\Type\Atomic\TNull;
use Psalm\Type\Atomic\TObject;
use Psalm\Type\Atomic\TString;
use Psalm\Type\Atomic\TTemplateParam;
use Psalm\Type\Atomic\TTemplateParamClass;
use Psalm\Type\Reconciler;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_map;
use function array_pop;
use function array_values;
use function count;
use function explode;
use function extension_loaded;
use function in_array;
use function is_string;
use function ltrim;
use function preg_match;
use function preg_split;
use function str_starts_with;
use function stripos;
use function strlen;
use function strpbrk;
use function strpos;
use function strtolower;
use function substr;
use function substr_count;

use const EXTR_OVERWRITE;
use const EXTR_SKIP;
use const E_USER_ERROR;
use const PREG_SPLIT_NO_EMPTY;

/**
 * @internal
 */
final class NamedFunctionCallHandler
{
    /** the stream filters whose parameters can't be an object */
    private const ARRAY_PARAMETER_FILTERS = ['zlib.deflate', 'zlib.inflate', 'bzip2.compress', 'bzip2.decompress'];

    /**
     * the functions that write $http_response_header in the calling scope when they open an http URL, by the position
     * of their parameter naming it
     */
    private const URL_POSITIONS = [
        'copy' => 0,
        'file' => 0,
        'file_get_contents' => 0,
        'fopen' => 0,
        'get_headers' => 0,
        'get_meta_tags' => 0,
        'getimagesize' => 0,
        'hash_file' => 1,
        'hash_hmac_file' => 1,
        'md5_file' => 0,
        'readfile' => 0,
        'sha1_file' => 0,
        'simplexml_load_file' => 0,
    ];

    /** the number of filters a php://filter URL can chain without the filter.max_filter_count context option */
    private const MAX_FILTERS = 16;

    /** the pgsql functions using the last connection, by the number of arguments they then take */
    private const PGSQL_LAST_CONNECTION_ARGUMENTS = [
        'pg_client_encoding' => 0, 'pg_clientencoding' => 0, 'pg_close' => 0, 'pg_dbname' => 0, 'pg_end_copy' => 0,
        'pg_errormessage' => 0, 'pg_host' => 0, 'pg_last_error' => 0, 'pg_lo_create' => 0, 'pg_locreate' => 0,
        'pg_options' => 0, 'pg_ping' => 0, 'pg_port' => 0, 'pg_tty' => 0, 'pg_untrace' => 0, 'pg_version' => 0,
        'pg_escape_bytea' => 1, 'pg_escape_identifier' => 1, 'pg_escape_literal' => 1, 'pg_escape_string' => 1,
        'pg_exec' => 1, 'pg_query' => 1, 'pg_lo_unlink' => 1, 'pg_lounlink' => 1, 'pg_parameter_status' => 1,
        'pg_put_line' => 1, 'pg_set_client_encoding' => 1, 'pg_setclientencoding' => 1, 'pg_set_error_verbosity' => 1,
        'pg_execute' => 2, 'pg_lo_export' => 2, 'pg_loexport' => 2, 'pg_lo_open' => 2, 'pg_loopen' => 2,
        'pg_prepare' => 2, 'pg_query_params' => 2,
    ];

    /** the mbstring functions, by the positions of their parameters naming encodings, whatever their name */
    private const MB_ENCODING_POSITIONS = [
        'mb_internal_encoding' => [0],
        'mb_http_output' => [0],
        'mb_detect_order' => [0],
        'mb_preferred_mime_name' => [0],
        'mb_str_split' => [2],
        'mb_strlen' => [1],
        'mb_strpos' => [3],
        'mb_strrpos' => [3],
        'mb_stripos' => [3],
        'mb_strripos' => [3],
        'mb_strstr' => [3],
        'mb_strrchr' => [3],
        'mb_stristr' => [3],
        'mb_strrichr' => [3],
        'mb_substr_count' => [2],
        'mb_substr' => [3],
        'mb_strcut' => [3],
        'mb_strwidth' => [1],
        'mb_strimwidth' => [4],
        'mb_convert_encoding' => [1, 2],
        'mb_convert_case' => [2],
        'mb_strtoupper' => [1],
        'mb_strtolower' => [1],
        'mb_ucfirst' => [1],
        'mb_lcfirst' => [1],
        'mb_trim' => [2],
        'mb_ltrim' => [2],
        'mb_rtrim' => [2],
        'mb_detect_encoding' => [1],
        'mb_encoding_aliases' => [0],
        'mb_encode_mimeheader' => [1],
        'mb_convert_kana' => [2],
        'mb_convert_variables' => [0, 1],
        'mb_encode_numericentity' => [2],
        'mb_decode_numericentity' => [2],
        'mb_check_encoding' => [1],
        'mb_scrub' => [1],
        'mb_ord' => [1],
        'mb_chr' => [1],
        'mb_str_pad' => [4],
        'mb_regex_encoding' => [0],
    ];

    /** the functions reading CSV, by the position of their escape parameter */
    private const CSV_ESCAPE_POSITIONS = ['fgetcsv' => 4, 'fputcsv' => 4, 'str_getcsv' => 3];

    /**
     * the functions deprecated when called with more than ('>') or exactly ('===') this number of arguments,
     * by what is deprecated, since when, its replacement and what to append to the message
     *
     * @var array<lowercase-string, array{'>'|'===', int, string, int, ?string, string}>
     */
    private const DEPRECATED_CALL_SHAPES = [
        'mb_check_encoding' => ['===', 0, 'Calling mb_check_encoding() without arguments', 8_01_00, null, ''],
        'mysqli_get_client_info' => [
            '>', 0, 'Passing a connection to mysqli_get_client_info()', 8_01_00, null, ', leave it out',
        ],
        'imagepolygon' => ['>', 3, 'The num_points argument of imagepolygon()', 8_01_00, null, ', leave it out'],
        'imageopenpolygon' => [
            '>', 3, 'The num_points argument of imageopenpolygon()', 8_01_00, null, ', leave it out',
        ],
        'imagefilledpolygon' => [
            '>', 3, 'The num_points argument of imagefilledpolygon()', 8_01_00, null, ', leave it out',
        ],
        'get_class' => [
            '===', 0, 'Calling get_class() without arguments', 8_03_00, 'self::class or static::class', '',
        ],
        'get_parent_class' => [
            '===', 0, 'Calling get_parent_class() without arguments', 8_03_00, 'get_parent_class($this)', '',
        ],
        'ldap_connect' => [
            '>', 1, 'Calling ldap_connect() with more than one argument', 8_03_00, null, ', pass an LDAP URI',
        ],
        'pg_fetch_result' => [
            '===', 2, 'Calling pg_fetch_result() with two arguments', 8_04_00, null, ', pass null as the row',
        ],
        'pg_field_prtlen' => [
            '===', 2, 'Calling pg_field_prtlen() with two arguments', 8_04_00, null, ', pass null as the row',
        ],
        'pg_field_is_null' => [
            '===', 2, 'Calling pg_field_is_null() with two arguments', 8_04_00, null, ', pass null as the row',
        ],
        'intlcal_set' => [
            '>', 3, 'Calling intlcal_set() with more than three arguments', 8_04_00,
            'IntlCalendar::setDate() or IntlCalendar::setDateTime()', '',
        ],
        'intlgregcal_create_instance' => [
            '>', 2, 'Calling intlgregcal_create_instance() with more than two arguments', 8_04_00,
            'IntlGregorianCalendar::createFromDate() or IntlGregorianCalendar::createFromDateTime()', '',
        ],
        'ldap_exop' => ['>', 4, 'Calling ldap_exop() with more than four arguments', 8_04_00, 'ldap_exop_sync()', ''],
        'mysqli_store_result' => [
            '>', 1, 'The mode argument of mysqli_store_result()', 8_04_00, null, ', leave it out',
        ],
        'stream_context_set_option' => [
            '===', 2, 'Calling stream_context_set_option() with an array of options', 8_04_00,
            'stream_context_set_options()', '',
        ],
        'openssl_pkey_derive' => [
            '>', 2, 'The key_length argument of openssl_pkey_derive()', 8_05_00, null, ', leave it out',
        ],
        'finfo_buffer' => ['>', 3, 'The context argument of finfo_buffer()', 8_05_00, null, ', leave it out'],
        'define' => ['>', 2, 'The case_insensitive argument of define()', 8_06_00, null, ', leave it out'],
    ];

    /**
     * @param lowercase-string $function_id
     */
    public static function handle(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        PhpParser\Node\Name $function_name,
        string $function_id,
        Context $context,
    ): void {
        self::checkForbiddenFunction($statements_analyzer, $stmt, $function_id);
        self::checkDeprecatedArguments($statements_analyzer, $stmt, $function_id);

        if (in_array($function_id, ['get_class', 'gettype', 'get_debug_type'], true)) {
            self::handleDependentTypeFunction(
                $statements_analyzer,
                $stmt,
                $real_stmt,
                $function_id,
                $context,
            );

            return;
        }

        TimingComparisonAnalyzer::analyzeFunctionCall($statements_analyzer, $stmt, $function_id, $stmt->getArgs());

        $args = ArgumentsAnalyzer::getCallMapArgs($function_id, $stmt->getArgs());
        $first_arg = $args[0] ?? null;

        if (in_array($function_id, ['function_exists', 'method_exists', 'is_callable'], true)) {
            $context->phantom_functions += GuardedClasses::getCheckedFunctions(
                $statements_analyzer,
                $function_id,
                $args,
            );

            return;
        }

        if ($function_id === 'class_alias') {
            $alias_name = isset($args[1]) ? AssertionFinder::getLiteralClassName($args[1]->value) : null;
            $alias_name_parts = explode('\\', (string) $alias_name);
            $alias_message = PhpDeprecations::getClassLikeNameMessage('an alias', array_pop($alias_name_parts), false);

            if ($alias_message !== null) {
                IssueBuffer::maybeAdd(
                    new ReservedWord(
                        $alias_message,
                        new CodeLocation($statements_analyzer, $stmt),
                        (string) $alias_name,
                    ),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        if (in_array($function_id, ['class_alias', 'class_exists', 'interface_exists', 'enum_exists'], true)) {
            self::handleClassLikeDeclarationCheck($codebase, $args, $function_id, $context);

            return;
        }

        if (in_array($function_id, ['is_file', 'file_exists'], true) && $first_arg) {
            self::handleFileCheck($statements_analyzer, $codebase, $first_arg, $context);

            return;
        }

        if ($function_id === 'extension_loaded') {
            if ($first_arg
                && $first_arg->value instanceof PhpParser\Node\Scalar\String_
                && !@extension_loaded($first_arg->value->value)
            ) {
                $context->check_classes = false;
            }

            return;
        }

        if ($function_id === 'defined') {
            if ($first_arg !== null) {
                self::addReferencesToClassConstants($statements_analyzer, $first_arg, $context);
            }

            self::handleDefined($statements_analyzer, $codebase, $first_arg, $context);

            return;
        }

        if ($function_id === 'extract') {
            AssignmentAnalyzer::markAllCapturedByRefWritten($statements_analyzer, $context);
            self::handleExtract($statements_analyzer, $codebase, $stmt, $context);
            return;
        }

        if (($function_id === 'parse_str' || $function_id === 'mb_parse_str') && count($stmt->getArgs()) < 2) {
            AssignmentAnalyzer::markAllCapturedByRefWritten($statements_analyzer, $context);
        }

        $response_header_type = $context->vars_in_scope['$http_response_header'] ?? null;
        if ($response_header_type !== null
            && isset(self::URL_POSITIONS[$function_id])
            && self::mayNameAnHttpUrl($statements_analyzer, $args[self::URL_POSITIONS[$function_id]] ?? null)
        ) {
            $new_type = Type::combineUnionTypes(
                $response_header_type,
                new Union([Type::getNonEmptyListAtomic(Type::getNonFalsyString())]),
                $codebase,
            );
            $context->removeDescendents('$http_response_header', $response_header_type, $new_type);
            $context->vars_in_scope['$http_response_header'] = $new_type;
            $context->assigned_var_ids['$http_response_header'] = (int) $stmt->getAttribute('startFilePos');
        }

        if ($function_id === 'compact') {
            self::handleCompact($statements_analyzer, $stmt, $context);

            return;
        }

        if ($function_id === 'session_unset') {
            $context->remove('$_SESSION');
            $context->vars_in_scope['$_SESSION'] = Type::getEmptyArray();
            $context->vars_possibly_in_scope['$_SESSION'] = true;

            return;
        }

        if ($function_id === 'get_defined_vars') {
            $statements_analyzer->markVariablesInScopeUsed($context);
        }

        if ($function_id === 'func_get_args') {
            $source = $statements_analyzer->getSource();

            if ($source instanceof FunctionLikeAnalyzer) {
                if ($statements_analyzer->data_flow_graph) {
                    foreach ($source->param_nodes as $param_node) {
                        $statements_analyzer->data_flow_graph->addPath(
                            $param_node,
                            DataFlowNode::getForVariableUse(),
                            'variable-use',
                        );
                    }
                }
            }
        }

        if ($function_id === 'define') {
            self::handleDefine($statements_analyzer, $stmt, $args, $context);

            return;
        }

        if ($function_id === 'constant') {
            if (!$first_arg) {
                $context->check_consts = false;

                return;
            }

            self::addReferencesToClassConstants($statements_analyzer, $first_arg, $context);

            $fq_const_name = self::getNamedConstant($statements_analyzer, $first_arg);
            $const_type = $fq_const_name === null
                ? null
                : ConstFetchAnalyzer::getConstType($statements_analyzer, $fq_const_name, $context);

            if ($const_type) {
                $statements_analyzer->node_data->setType($real_stmt, $const_type);
            }

            return;
        }

        if ($first_arg
            && str_starts_with($function_id, 'is_')
            && $function_id !== 'is_a'
            && !$context->inside_negation
            && !$context->inside_assert
        ) {
            $stmt_assertions = $statements_analyzer->node_data->getAssertions($stmt);

            $anded_assertions = $stmt_assertions ?? AssertionFinder::processFunctionCall(
                $stmt,
                $context->self,
                $statements_analyzer,
                $codebase,
            );

            $changed_vars = [];

            foreach ($anded_assertions as $assertions) {
                $referenced_var_ids = array_map(
                    static fn(array $_): bool => true,
                    $assertions,
                );

                Reconciler::reconcileKeyedTypes(
                    $assertions,
                    $assertions,
                    $context->vars_in_scope,
                    $context->references_in_scope,
                    $changed_vars,
                    $referenced_var_ids,
                    $statements_analyzer,
                    [],
                    $context->inside_loop,
                    new CodeLocation($statements_analyzer, $stmt),
                );
            }

            return;
        }

        // the flags of ksort() can order the keys another way than a list does
        if ($first_arg && ($function_id === 'array_values' || ($function_id === 'ksort' && !isset($args[1])))) {
            $first_arg_type = $statements_analyzer->node_data->getType($first_arg->value);

            if ($first_arg_type
                && UnionTypeComparator::isContainedBy(
                    $codebase,
                    $first_arg_type,
                    Type::getList(),
                )
                // array_values() makes the next append use the key after the last item, whatever unset() removed
                && ($function_id !== 'array_values'
                    || array_all(
                        $first_arg_type->getAtomicTypes(),
                        static fn(Atomic $type): bool => (!$type instanceof TArray && !$type instanceof TKeyedArray)
                            || $type->next_key === null,
                    ))
            ) {
                self::reportRedundantCall(
                    $statements_analyzer,
                    $function_name,
                    $first_arg_type,
                    "The call to $function_id is unnecessary, $first_arg_type is already a list",
                    "The call to $function_id is unnecessary given the list docblock type $first_arg_type",
                );
            }
        }

        if ($first_arg && $function_id === 'strtolower') {
            $first_arg_type = $statements_analyzer->node_data->getType($first_arg->value);
            $comparison_result = new TypeComparisonResult();

            if ($first_arg_type
                && UnionTypeComparator::isContainedBy(
                    $codebase,
                    $first_arg_type,
                    new Union([new TLowercaseString()]),
                    false,
                    false,
                    $comparison_result,
                )
                && !$comparison_result->to_string_cast
            ) {
                self::reportRedundantCall(
                    $statements_analyzer,
                    $function_name,
                    $first_arg_type,
                    'The call to strtolower is unnecessary',
                    'The call to strtolower is unnecessary given the docblock type',
                );
            }
        }

        if ($first_arg
            && ($function_id === 'array_walk'
                || $function_id === 'array_walk_recursive'
            )
        ) {
            $first_arg_type = $statements_analyzer->node_data->getType($first_arg->value);

            if ($first_arg_type && $first_arg_type->hasObjectType()) {
                self::reportDeprecatedObjectArgument(
                    $statements_analyzer,
                    $stmt,
                    $function_id,
                    'the array argument of ' . $function_id . '()',
                );

                $message = 'Possibly undesired iteration over object properties';
                $location = new CodeLocation($statements_analyzer, $function_name);

                IssueBuffer::maybeAdd(
                    $first_arg_type->isSingleAtomic()
                        ? new RawObjectIteration($message, $location)
                        : new PossibleRawObjectIteration($message, $location),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }

        if ($first_arg
            && $function_id === 'is_a'
            // assertion reconsiler already emits relevant (but different) issues
            && !$context->inside_conditional
        ) {
            $first_arg_type = $statements_analyzer->node_data->getType($first_arg->value);

            if ($first_arg_type && $first_arg_type->isString()) {
                $third_arg_type = isset($args[2])
                    ? $statements_analyzer->node_data->getType($args[2]->value)
                    : Type::getFalse();

                if ($third_arg_type?->isFalse()) {
                    $message = 'Call to is_a always return false when first argument is string '
                        . 'unless third argument is true';

                    self::reportRedundantCall(
                        $statements_analyzer,
                        $function_name,
                        $first_arg_type,
                        $message,
                        $message,
                    );
                }
            }
        }
    }

    /** @psalm-capabilities read-props */
    private static function mayNameAnHttpUrl(StatementsAnalyzer $statements_analyzer, ?PhpParser\Node\Arg $arg): bool
    {
        $type = $arg ? $statements_analyzer->node_data->getType($arg->value) : null;

        if ($type !== null && $type->allStringLiterals()) {
            return array_any(
                $type->getLiteralStrings(),
                static fn(TLiteralString $literal): bool => preg_match('#https?://#i', $literal->value) === 1,
            );
        }

        $start = $arg ? ArrayFetchAnalyzer::getLiteralStart($statements_analyzer, $arg->value) : null;

        return $start === null
            || preg_match('#https?://|^php://filter|^compress\.#i', $start) === 1
            // too short to tell
            || array_any(
                ['http://', 'https://', 'php://filter', 'compress.'],
                static fn(string $url_start): bool => stripos($url_start, $start) === 0,
            );
    }

    /**
     * The file is_file() or file_exists() checks can be included after it
     */
    private static function handleFileCheck(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Arg $first_arg,
        Context $context,
    ): void {
        $path_to_file = IncludeAnalyzer::getIncludedFilePath(
            $first_arg->value,
            $statements_analyzer->node_data,
            $statements_analyzer->getFilePath(),
            $codebase->config,
        );

        foreach (IncludeAnalyzer::getPhantomFileIds($first_arg->value, $path_to_file) as $phantom_file_id) {
            $context->phantom_files[$phantom_file_id] = true;

            if ($context->inside_negation) {
                $context->negated_phantom_files[$phantom_file_id] = true;
            } else {
                unset($context->negated_phantom_files[$phantom_file_id]);
            }
        }
    }

    /**
     * The constant defined() checks can be read after it
     */
    private static function handleDefined(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        ?PhpParser\Node\Arg $first_arg,
        Context $context,
    ): void {
        $fq_const_name = self::getNamedConstant($statements_analyzer, $first_arg);

        if ($fq_const_name === null) {
            $context->check_consts = false;

            return;
        }

        $const_type = ConstFetchAnalyzer::getConstType($statements_analyzer, $fq_const_name, $context);

        if (!$const_type) {
            ConstFetchAnalyzer::setConstType(
                $statements_analyzer,
                $fq_const_name,
                Type::getMixed(),
                $context,
            );

            // `if (!defined('X')) { exit; }` defines X for the code after it, but says nothing
            // about the other constants
            if (!$context->inside_negation) {
                $context->check_consts = false;
            }
        } elseif (!$context->hasVariable($fq_const_name)) {
            // a known constant has its type in this context only, so that the clause of the check narrows it and is
            // settled as for an unknown one: setConstType() would count a constant the file declares further down as
            // declared for the whole file
            $context->vars_in_scope[$fq_const_name] = $const_type;
            $context->constants[$fq_const_name] = $const_type;
        }
    }

    /**
     * Types a compact() of known names as the array it stands for, and marks the variables another one may read as used
     */
    private static function handleCompact(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        Context $context,
    ): void {
        $new_items = [];

        foreach ($stmt->getArgs() as $arg) {
            $arg_type = $statements_analyzer->node_data->getType($arg->value);

            if (!$arg_type || !$arg_type->isSingleStringLiteral()) {
                $statements_analyzer->markVariablesInScopeUsed(
                    $context,
                    self::getCompactedVarIds($statements_analyzer, $stmt),
                );

                return;
            }

            $var_name = $arg_type->getSingleStringLiteral()->value;

            $new_items[] = new VirtualArrayItem(
                new VirtualVariable($var_name, $arg->value->getAttributes()),
                new VirtualString($var_name, $arg->value->getAttributes()),
                false,
                $arg->getAttributes(),
            );
        }

        $arr = new VirtualArray($new_items, $stmt->getAttributes());

        ExpressionAnalyzer::analyze($statements_analyzer, $arr, $context);

        $arr_type = $statements_analyzer->node_data->getType($arr);

        if ($arr_type) {
            $statements_analyzer->node_data->setType($stmt, $arr_type);
        }
    }

    /**
     * @param array<int, PhpParser\Node\Arg> $args the arguments by the position of their parameter
     */
    private static function handleDefine(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        array $args,
        Context $context,
    ): void {
        if (!isset($args[0])) {
            $context->check_consts = false;

            return;
        }

        $fq_const_name = ConstFetchAnalyzer::getConstName(
            $args[0]->value,
            $statements_analyzer->node_data,
            $statements_analyzer->codebase,
            $statements_analyzer->getAliases(),
        );

        if ($fq_const_name === null) {
            return;
        }

        ConstFetchAnalyzer::checkDeprecatedName(
            $statements_analyzer,
            $fq_const_name,
            new CodeLocation($statements_analyzer, $stmt),
        );

        if (isset($args[1])) {
            ConstFetchAnalyzer::setConstType(
                $statements_analyzer,
                $fq_const_name,
                $statements_analyzer->node_data->getType($args[1]->value) ?? Type::getMixed(),
                $context,
            );

            $codebase = $statements_analyzer->codebase;
            if (ConstFetchAnalyzer::getIntroducingPhpVersionId($codebase, $fq_const_name) !== null) {
                $var_id = Context::PHP_CONSTANT_VAR_ID_PREFIX . $fq_const_name;
                $context->vars_in_scope[$var_id] = Type::getTrue();
                $context->assigned_var_ids[$var_id] = (int) $stmt->getAttribute('startFilePos');
            }
        }
    }

    /**
     * Reports a call, or a first-class callable, of a function that Psalm or `<forbiddenFunctions>` forbids
     *
     * @param lowercase-string $function_id
     */
    public static function checkForbiddenFunction(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
    ): void {
        if ($function_id === 'var_dump' || $function_id === 'shell_exec') {
            IssueBuffer::maybeAdd(
                new ForbiddenCode('Unsafe ' . $function_id, new CodeLocation($statements_analyzer, $stmt)),
                $statements_analyzer->getSuppressedIssues(),
            );
        }

        $config = $statements_analyzer->codebase->config;

        // the calls a switch case is compared with aren't in the code
        if (isset($config->forbidden_functions[$function_id]) && !$stmt->getAttribute('switchCaseCondition')) {
            IssueBuffer::maybeAdd(
                new ForbiddenCode(
                    $config->forbidden_function_messages[$function_id]
                        ?? 'You have forbidden the use of ' . $function_id,
                    new CodeLocation($statements_analyzer, $stmt),
                ),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * The class constants and enum cases that constant() or defined() may name: those its argument names, or those of
     * the class its argument starts with, as in `'Foo::P_' . $name`, `"{$class}::{$name}"` or
     * `Foo::class . '::' . $name`
     */
    private static function addReferencesToClassConstants(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Arg $name_arg,
        Context $context,
    ): void {
        $codebase = $statements_analyzer->codebase;
        $location = new CodeLocation($statements_analyzer, $name_arg->value);
        $name_type = $statements_analyzer->node_data->getType($name_arg->value);

        if ($name_type !== null && $name_type->allStringLiterals()) {
            foreach ($name_type->getAtomicTypes() as $atomic) {
                $name_parts = $atomic instanceof TLiteralString ? explode('::', $atomic->value, 2) : [];

                if (!isset($name_parts[1])) {
                    continue;
                }

                $fq_class_name = self::getNamedClass($name_parts[0], $context);

                if ($fq_class_name !== null) {
                    $class_lc = strtolower($codebase->classlikes->getUnAliasedName($fq_class_name));
                    $codebase->addReferenceToClass($class_lc, $location, $context);
                    $codebase->addReferenceToClassConstant($class_lc, $name_parts[1], $location, $context);
                }
            }

            return;
        }

        $fq_class_name = null;
        $prefix = '';

        foreach (self::getStringParts($name_arg->value) as $offset => $part) {
            $part_type = $part instanceof PhpParser\Node\InterpolatedStringPart
                ? null
                : $statements_analyzer->node_data->getType($part);
            $literal = $part_type !== null && $part_type->isSingleStringLiteral()
                ? $part_type->getSingleStringLiteral()->value
                : null;

            if ($part instanceof PhpParser\Node\InterpolatedStringPart) {
                $prefix .= $part->value;
            } elseif ($literal !== null) {
                $prefix .= $literal;
            } elseif ($offset === 0
                && $part_type !== null
                && $part_type->isSingleAtomic()
                && ($class = $part_type->getSingleAtomic()) instanceof TClassString
                && $class->as_type !== null
            ) {
                // `$class . '::' . $name`
                $fq_class_name = $class->as_type->value;
            } else {
                break;
            }
        }

        if ($fq_class_name !== null) {
            $fq_class_name = str_starts_with($prefix, '::') ? $fq_class_name : null;
        } elseif (($separator = strpos($prefix, '::')) !== false) {
            $fq_class_name = self::getNamedClass(substr($prefix, 0, $separator), $context);
        }

        if ($fq_class_name !== null) {
            $codebase->addReferenceToClass(
                strtolower($codebase->classlikes->getUnAliasedName($fq_class_name)),
                $location,
                $context,
            );
        }

        ClassConstAnalyzer::addFetchOfAnyConstant($statements_analyzer, $context, $fq_class_name, null);
    }

    /**
     * The operands of a concatenation and the parts of an interpolated string, from the left
     *
     * @return list<PhpParser\Node\Expr|PhpParser\Node\InterpolatedStringPart>
     * @psalm-mutation-free
     */
    private static function getStringParts(PhpParser\Node\Expr $expr): array
    {
        if ($expr instanceof PhpParser\Node\Expr\BinaryOp\Concat) {
            return [...self::getStringParts($expr->left), ...self::getStringParts($expr->right)];
        }

        if ($expr instanceof PhpParser\Node\Scalar\InterpolatedString) {
            return $expr->parts;
        }

        return [$expr];
    }

    /**
     * The class a constant name such as `self::ONE` starts with
     *
     * @psalm-mutation-free
     */
    private static function getNamedClass(string $class_name, Context $context): ?string
    {
        return match (strtolower($class_name)) {
            'self', 'static' => $context->self,
            'parent' => $context->parent,
            '' => null,
            default => ltrim($class_name, '\\'),
        };
    }

    /**
     * The constant a call of defined() or constant() names, null when it isn't known: unlike define(), they accept a
     * leading backslash
     */
    private static function getNamedConstant(
        StatementsAnalyzer $statements_analyzer,
        ?PhpParser\Node\Arg $name_arg,
    ): ?string {
        if ($name_arg === null) {
            return null;
        }

        $const_name = ConstFetchAnalyzer::getConstName(
            $name_arg->value,
            $statements_analyzer->node_data,
            $statements_analyzer->codebase,
            $statements_analyzer->getAliases(),
        );

        return $const_name === null ? null : ltrim($const_name, '\\');
    }

    /**
     * Reports a call that has no effect given the type of its first argument
     */
    private static function reportRedundantCall(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Name $function_name,
        Union $first_arg_type,
        string $message,
        string $docblock_message,
    ): void {
        $location = new CodeLocation($statements_analyzer, $function_name);

        IssueBuffer::maybeAdd(
            $first_arg_type->from_docblock || $first_arg_type->kind_from_docblock
                ? new RedundantFunctionCallGivenDocblockType($docblock_message, $location)
                : new RedundantFunctionCall($message, $location),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * The flag given to extract() when it is EXTR_OVERWRITE or EXTR_SKIP, false otherwise.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @psalm-capabilities read-props
     */
    private static function getExtractFlag(StatementsAnalyzer $statements_analyzer, array $args): int|false
    {
        if (!isset($args[1])) {
            return EXTR_OVERWRITE;
        }

        $flags_type = $statements_analyzer->node_data->getType($args[1]->value);

        if (!$flags_type || !$flags_type->isSingleIntLiteral()) {
            return false;
        }

        // @todo add support for other flags
        return match ($flags_type->getSingleIntLiteral()->value) {
            EXTR_SKIP => EXTR_SKIP,
            EXTR_OVERWRITE => EXTR_OVERWRITE,
            default => false,
        };
    }

    /**
     * The sealed array given to extract() when the analysis knows the variable extract() assigns for each of its
     * keys, null otherwise.
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param array<int, FunctionLikeParameter> $function_params the parameters of extract()
     * @psalm-capabilities read-props
     */
    public static function getExtractedArray(
        StatementsAnalyzer $statements_analyzer,
        array $args,
        array $function_params,
    ): ?TKeyedArray {
        $args = ArgumentsAnalyzer::getArgsByParam($args, $function_params);

        if (!isset($args[0])
            || $args[0]->unpack
            || self::getExtractFlag($statements_analyzer, $args) === false
            || !($array_type = $statements_analyzer->node_data->getType($args[0]->value))
            || !$array_type->isSingleAtomic()
        ) {
            return null;
        }

        $array_atomic = $array_type->getSingleAtomic();

        return $array_atomic instanceof TKeyedArray && $array_atomic->fallback_params === null
            ? $array_atomic
            : null;
    }

    private static function handleExtract(
        StatementsAnalyzer $statements_analyzer,
        Codebase $codebase,
        PhpParser\Node\Expr\FuncCall $stmt,
        Context $context,
    ): void {
        $args = ArgumentsAnalyzer::getCallMapArgs('extract', $stmt->getArgs());
        $flag_value = self::getExtractFlag($statements_analyzer, $args);

        $validated_var_ids = [];
        if ($flag_value !== false
            && isset($args[0])
            && !$args[0]->unpack
            && ($array_type_union = $statements_analyzer->node_data->getType($args[0]->value))
            && $array_type_union->isSingleAtomic()
            && ($array_type = $array_type_union->getSingleAtomic()) instanceof TKeyedArray
        ) {
            foreach ($array_type->properties as $key => $type) {
                // extract() leaves out the keys that can't name a variable
                if (preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/D', (string) $key) !== 1) {
                    continue;
                }

                $var_id = '$' . $key;
                $validated_var_ids[] = $var_id;

                // the variable gets what the array holds under its key
                $key_type = Type::getString((string) $key);
                ArrayFetchAnalyzer::taintArrayFetch(
                    $statements_analyzer,
                    $args[0]->value,
                    $var_id,
                    $type,
                    $key_type,
                    null,
                    $array_type_union,
                );

                $existing_type = $context->vars_in_scope[$var_id] ?? null;

                if ($existing_type === null) {
                    if ($type->possibly_undefined) {
                        $context->possibly_assigned_var_ids[$var_id] = true;
                    }
                } elseif ($flag_value === EXTR_SKIP) {
                    if (!$existing_type->possibly_undefined && !$existing_type->possibly_undefined_from_try) {
                        continue;
                    }

                    // it is skipped where it is set, extracted where it is not
                    $type = Type::combineUnionTypes(
                        $existing_type->setPossiblyUndefined(false, false),
                        $type,
                        $codebase,
                    );
                } elseif ($type->possibly_undefined) {
                    $type = Type::combineUnionTypes(
                        $existing_type,
                        $type,
                        $codebase,
                        false,
                        true,
                        TypeCombiner::LITERAL_LIMIT,
                        false,
                    );
                }

                if ($existing_type !== null) {
                    $context->removeDescendents($var_id, $existing_type, $type, $statements_analyzer);
                }

                $context->vars_in_scope[$var_id] = $type;
                $context->assigned_var_ids[$var_id] = (int) $stmt->getAttribute('startFilePos');
            }

            if ($array_type->fallback_params === null) {
                return;
            }
        }

        $context->check_variables = false;

        if ($flag_value === EXTR_SKIP) {
            return;
        }

        foreach ($context->vars_in_scope as $var_id => $_) {
            // only variables: no constant, call, item, property or static property
            if ($var_id === '$this'
                || !str_starts_with($var_id, '$')
                || strpbrk($var_id, '[>:(') !== false
                || in_array($var_id, $validated_var_ids, true)
            ) {
                continue;
            }

            $mixed_type = new Union([new TMixed()], [
                'parent_nodes' => $context->vars_in_scope[$var_id]->parent_nodes,
            ]);

            $context->removeDescendents($var_id, $context->vars_in_scope[$var_id], $mixed_type);
            $context->vars_in_scope[$var_id] = $mixed_type;
            $context->assigned_var_ids[$var_id] = (int) $stmt->getAttribute('startFilePos');
            $context->possibly_assigned_var_ids[$var_id] = true;
        }
    }

    /**
     * The variables a call of `compact()` may read, by id (`$x`), null when it may read any
     *
     * @return array<string, true>|null
     * @psalm-capabilities read-props
     */
    private static function getCompactedVarIds(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
    ): ?array {
        $names = [];

        foreach ($stmt->getArgs() as $arg) {
            $names[] = $statements_analyzer->node_data->getType($arg->value);
        }

        $var_ids = [];

        // each is a name, or an array of names, that may be nested
        while ($names) {
            foreach (array_pop($names)?->getAtomicTypes() ?? [null] as $atomic_type) {
                if ($atomic_type instanceof TLiteralString) {
                    $var_ids['$' . $atomic_type->value] = true;
                } elseif ($atomic_type instanceof TKeyedArray && $atomic_type->fallback_params === null) {
                    $names = [...$names, ...array_values($atomic_type->properties)];
                } else {
                    return null;
                }
            }
        }

        return $var_ids;
    }

    private static function handleDependentTypeFunction(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        PhpParser\Node\Expr\FuncCall $real_stmt,
        string $function_id,
        Context $context,
    ): void {
        $first_arg = $stmt->getArgs()[0] ?? null;

        if ($first_arg) {
            $var = $first_arg->value;

            if ($var instanceof PhpParser\Node\Expr\Variable
                && is_string($var->name)
            ) {
                $var_id = '$' . $var->name;

                if (isset($context->vars_in_scope[$var_id])) {
                    if (!$context->vars_in_scope[$var_id]->hasTemplate()) {
                        if ($function_id === 'get_class') {
                            $class_type = $context->vars_in_scope[$var_id]->hasMixed()
                                ? Type::getObject()
                                : $context->vars_in_scope[$var_id];

                            // the class of an enum case is the enum
                            $class_type_builder = null;
                            foreach ($class_type->getAtomicTypes() as $key => $class_atomic_type) {
                                if ($class_atomic_type instanceof TEnumCase) {
                                    $class_type_builder ??= $class_type->getBuilder();
                                    $class_type_builder->removeType($key);
                                    $class_type_builder->addType(new TNamedObject($class_atomic_type->value));
                                }
                            }

                            $atomic_type = new TDependentGetClass(
                                $var_id,
                                $class_type_builder?->freeze() ?? $class_type,
                            );
                        } elseif ($function_id === 'gettype') {
                            $atomic_type = new TDependentGetType($var_id);
                        } else {
                            $atomic_type = new TDependentGetDebugType($var_id);
                        }

                        Context::addVarWithTypeRead($var_id);
                        $statements_analyzer->node_data->setType($real_stmt, new Union([$atomic_type]));

                        return;
                    }
                }
            }

            if (($var_type = $statements_analyzer->node_data->getType($var))
                && ($function_id === 'get_class'
                    || $function_id === 'get_debug_type'
                )
            ) {
                $class_string_types = [];

                foreach ($var_type->getAtomicTypes() as $class_type) {
                    $bound = $class_type instanceof TTemplateParam && $class_type->as->isSingleAtomic()
                        ? $class_type->as->getSingleAtomic()
                        : $class_type;

                    if ($class_type instanceof TTemplateParam
                        && ($bound instanceof TObject || $bound instanceof TNamedObject)
                    ) {
                        $class_string_types[] = new TTemplateParamClass(
                            $class_type->param_name,
                            $bound instanceof TNamedObject ? $bound->value : 'object',
                            $bound instanceof TNamedObject ? $bound : null,
                            $class_type->defining_class,
                        );
                    } elseif ($bound instanceof TNamedObject) {
                        $class_string_types[] = new TClassString($bound->value, $bound);
                    } elseif ($function_id === 'get_class') {
                        $class_string_types[] = new TClassString();
                    } else {
                        $class_string_types[] = match (true) {
                            $bound instanceof TInt => Type::getAtomicStringFromLiteral('int'),
                            $bound instanceof TString => Type::getAtomicStringFromLiteral('string'),
                            $bound instanceof TFloat => Type::getAtomicStringFromLiteral('float'),
                            $bound instanceof TBool => Type::getAtomicStringFromLiteral('bool'),
                            $bound instanceof TClosedResource => Type::getAtomicStringFromLiteral('resource (closed)'),
                            $bound instanceof TNull => Type::getAtomicStringFromLiteral('null'),
                            default => new TNonFalsyString(),
                        };
                    }
                }

                $statements_analyzer->node_data->setType($real_stmt, new Union($class_string_types));
            }
        } elseif ($function_id === 'get_class'
            && ($get_class_name = $statements_analyzer->getFQCLN())
        ) {
            $statements_analyzer->node_data->setType(
                $real_stmt,
                new Union([
                    new TClassString(
                        $get_class_name,
                        new TNamedObject($get_class_name),
                    ),
                ]),
            );
        }
    }

    /**
     * A class_alias() declares its alias, a class_exists(), interface_exists() or enum_exists() of a missing class
     * makes it a phantom class
     *
     * @param array<int, PhpParser\Node\Arg> $args
     * @param 'class_alias'|'class_exists'|'interface_exists'|'enum_exists' $function_id
     */
    private static function handleClassLikeDeclarationCheck(
        Codebase $codebase,
        array $args,
        string $function_id,
        Context $context,
    ): void {
        $class_name = isset($args[0]) ? AssertionFinder::getLiteralClassName($args[0]->value) : null;

        if ($class_name === null) {
            return;
        }

        if ($function_id === 'class_alias') {
            // the alias is declared from here on, whatever was checked about it before, unless the class it aliases
            // may not exist: then class_alias() fails
            $alias_arg = $args[1] ?? null;

            if (($codebase->classlikes->classOrInterfaceOrEnumExists($class_name, null, $context)
                    || $codebase->classlikes->traitExists($class_name, null, $context))
                && $alias_arg
                && $alias_arg->value instanceof PhpParser\Node\Scalar\String_
            ) {
                $context->phantom_classes[strtolower(ltrim($alias_arg->value->value, '\\'))] = true;
            }

            return;
        }

        $exists = match ($function_id) {
            'class_exists' => $codebase->classlikes->classExists($class_name, null, $context),
            'interface_exists' => $codebase->classlikes->interfaceExists($class_name, null, $context),
            'enum_exists' => $codebase->classlikes->enumExists($class_name, null, $context),
        };

        if (!$exists) {
            $context->addPhantomClass(strtolower($class_name));
        }
    }

    /**
     * Reports the arguments of builtin functions that PHP deprecates, whatever PHP version is analysed
     *
     * @param lowercase-string $function_id
     */
    private static function checkDeprecatedArguments(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
    ): void {
        $types = [];
        $names = [];

        foreach ($stmt->getArgs() as $arg) {
            if ($arg->unpack) {
                return;
            }

            if ($arg->name !== null) {
                $names[$arg->name->toLowerString()] = true;
            } elseif ($names === []) {
                $types[] = $statements_analyzer->node_data->getType($arg->value);
            }
        }

        $message = null;

        if (isset(self::CSV_ESCAPE_POSITIONS[$function_id])
            && !isset($names['escape'])
            && count($types) <= self::CSV_ESCAPE_POSITIONS[$function_id]
        ) {
            $message = PhpDeprecations::getDeprecatedSinceMessage(
                'Relying on the default escape argument of ' . $function_id . '()',
                8_04_00,
                null,
            ) . ', pass it explicitly';
        }

        // the checks below need the position of every argument
        $positional_function_id = $names === [] ? $function_id : '';

        if (isset(self::PGSQL_LAST_CONNECTION_ARGUMENTS[$positional_function_id])
            && count($types) === self::PGSQL_LAST_CONNECTION_ARGUMENTS[$positional_function_id]
        ) {
            $message = PhpDeprecations::getDeprecatedSinceMessage(
                'Calling ' . $function_id . '() without a connection',
                8_01_00,
                null,
            ) . ', pass the connection as the first argument';
        }

        if (isset(self::MB_ENCODING_POSITIONS[$positional_function_id])) {
            self::checkDeprecatedEncodings($statements_analyzer, $stmt, $positional_function_id, $types);
        }

        $message ??= self::getDeprecatedCallShapeMessage($positional_function_id, $types)
            ?? self::getDeprecatedArgumentMessage($statements_analyzer, $stmt, $positional_function_id, $types);

        if ($message !== null) {
            IssueBuffer::maybeAdd(
                new DeprecatedFunction($message, new CodeLocation($statements_analyzer, $stmt), $function_id),
                $statements_analyzer->getSuppressedIssues(),
            );
        }
    }

    /**
     * Why calling the builtin $function_id with these arguments is deprecated, given how many there are
     *
     * @param list<?Union> $types the types of the arguments
     * @psalm-pure
     */
    private static function getDeprecatedCallShapeMessage(
        string $function_id,
        array $types,
    ): ?string {
        if (isset(self::DEPRECATED_CALL_SHAPES[$function_id])) {
            [$operator, $count, $subject, $since, $replacement, $suffix] = self::DEPRECATED_CALL_SHAPES[$function_id];

            if ($operator === '>' ? count($types) > $count : count($types) === $count) {
                return PhpDeprecations::getDeprecatedSinceMessage($subject, $since, $replacement) . $suffix;
            }

            return null;
        }

        switch ($function_id) {
            case 'dba_fetch':
                if (count($types) === 3 && ($types[1] ?? null)?->isInt()) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Passing the connection as the third argument of dba_fetch()',
                        8_03_00,
                        null,
                    ) . ', pass it second and skip third';
                }

                return null;

            case 'readdir':
            case 'rewinddir':
            case 'closedir':
                if ($types === [] || $types[0]?->isNull() === true) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Calling ' . $function_id . '() without a directory handle',
                        8_05_00,
                        null,
                    ) . ', pass the handle opendir() returned';
                }

                return null;
        }

        return null;
    }

    /**
     * Why passing these arguments to the builtin $function_id is deprecated, given their values
     *
     * @param list<?Union> $types the types of the arguments
     */
    private static function getDeprecatedArgumentMessage(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        array $types,
    ): ?string {
        switch ($function_id) {
            case 'ini_set':
            case 'ini_alter':
                if (isset($types[0]) && $types[0]->isSingleStringLiteral()) {
                    return PhpDeprecations::getIniSettingMessage($types[0]->getSingleStringLiteral()->value);
                }

                return null;

            case 'mb_strimwidth':
                if (self::isNegativeInt($types[2] ?? null)) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'A negative width argument of mb_strimwidth()',
                        8_03_00,
                        null,
                    );
                }

                return null;

            case 'trigger_error':
            case 'user_error':
                if (self::isIntLiteral($types[1] ?? null, E_USER_ERROR)) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Calling ' . $function_id . '() with E_USER_ERROR',
                        8_04_00,
                        null,
                    ) . ', throw an exception or call exit()';
                }

                return null;

            case 'dba_key_split':
                if (($types[0] ?? null)?->isNull() || ($types[0] ?? null)?->isFalse()) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Passing null or false to dba_key_split()',
                        8_04_00,
                        null,
                    );
                }

                return null;

            case 'chr':
                if (self::isIntOutside($types[0] ?? null, 0, 255)) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Passing an integer outside of 0..255 to chr()',
                        8_05_00,
                        null,
                    );
                }

                return null;

            case 'ord':
                if (isset($types[0])
                    && $types[0]->isSingleStringLiteral()
                    && strlen($types[0]->getSingleStringLiteral()->value) !== 1
                ) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Passing a string that is not one byte to ord()',
                        8_05_00,
                        null,
                    );
                }

                return null;

            case 'pow':
                if (isset($types[0], $types[1])) {
                    ArithmeticOpAnalyzer::checkZeroToNegativePower($statements_analyzer, $types[0], $types[1], $stmt);
                }

                return null;

            case 'spl_autoload_unregister':
                if (isset($types[0])
                    && $types[0]->isSingleStringLiteral()
                    && strtolower($types[0]->getSingleStringLiteral()->value) === 'spl_autoload_call'
                ) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Unregistering spl_autoload_call() to unregister every autoloader',
                        8_05_00,
                        null,
                    ) . ', unregister each of spl_autoload_functions()';
                }

                return null;

            case 'http_build_query':
                if (($types[0] ?? null)?->hasObjectType() === true) {
                    self::reportDeprecatedObjectArgument(
                        $statements_analyzer,
                        $stmt,
                        $function_id,
                        'the data argument of http_build_query()',
                    );
                }

                return null;

            case 'deflate_init':
            case 'inflate_init':
                if (($types[1] ?? null)?->hasObjectType() === true) {
                    self::reportDeprecatedObjectArgument(
                        $statements_analyzer,
                        $stmt,
                        $function_id,
                        'the options argument of ' . $function_id . '()',
                    );
                }

                return null;

            case 'mb_convert_variables':
                for ($position = 2, $count = count($types); $position < $count; $position++) {
                    if ($types[$position]?->hasObjectType() === true) {
                        self::reportDeprecatedObjectArgument(
                            $statements_analyzer,
                            $stmt,
                            $function_id,
                            'the vars argument of mb_convert_variables()',
                        );

                        return null;
                    }
                }

                return null;

            case 'stream_filter_append':
            case 'stream_filter_prepend':
                if (($types[3] ?? null)?->hasObjectType() === true
                    && self::isAnyOf($types[1] ?? null, self::ARRAY_PARAMETER_FILTERS)
                ) {
                    self::reportDeprecatedObjectArgument(
                        $statements_analyzer,
                        $stmt,
                        $function_id,
                        'the parameters of the zlib and bzip2 stream filters',
                    );
                }

                return null;

            case 'is_a':
            case 'is_subclass_of':
                $allow_string = $types[2] ?? null;
                $allows_strings = $allow_string === null
                    ? $function_id === 'is_subclass_of'
                    : !$allow_string->isFalse();

                if (!$allows_strings && self::canBeString($types[0] ?? null)) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Calling ' . $function_id . '() with a class name when allow_string is false',
                        8_06_00,
                        null,
                    ) . ', check class_exists() first and pass true for allow_string';
                }

                return null;

            case 'session_set_save_handler':
                if (count($types) > 2) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'Passing the session handler callables to session_set_save_handler()',
                        8_04_00,
                        null,
                    ) . ', pass an object implementing SessionHandlerInterface';
                }

                if (self::lacksSessionIdMethods($statements_analyzer, $types[0] ?? null)) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'A session handler without the create_sid() and validateId() methods',
                        8_06_00,
                        null,
                    ) . ', implement SessionIdInterface and SessionUpdateTimestampHandlerInterface';
                }

                return null;

            case 'fopen':
            case 'file_get_contents':
            case 'file_put_contents':
            case 'file':
            case 'readfile':
            case 'copy':
                // the path, or both paths of copy(), can be a php://filter URL
                if (self::chainsTooManyFilters($types[0] ?? null)
                    || ($function_id === 'copy' && self::chainsTooManyFilters($types[1] ?? null))
                ) {
                    return PhpDeprecations::getDeprecatedSinceMessage(
                        'A php://filter URL chaining more than ' . self::MAX_FILTERS . ' filters',
                        8_06_00,
                        null,
                    ) . ', append them with stream_filter_append() or raise the filter.max_filter_count context option';
                }

                return null;
        }

        return null;
    }

    /**
     * Reports the encodings mbstring deprecates, given to its function $function_id. An argument that can be another
     * encoding too, such as the value of any case of an enum, isn't reported.
     *
     * @param list<?Union> $types the types of the arguments
     */
    private static function checkDeprecatedEncodings(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        array $types,
    ): void {
        foreach (self::MB_ENCODING_POSITIONS[$function_id] ?? [] as $position) {
            $type = $types[$position] ?? null;

            if ($type === null || !$type->allStringLiterals()) {
                continue;
            }

            $messages = [];

            foreach ($type->getLiteralStrings() as $literal) {
                $is_deprecated = false;

                // from_encoding and encodings can list several, separated by commas
                foreach (explode(',', $literal->value) as $encoding) {
                    $message = PhpDeprecations::getMbEncodingMessage($encoding);

                    if ($message !== null) {
                        $is_deprecated = true;
                        $messages[] = $message;
                    }
                }

                if (!$is_deprecated) {
                    continue 2;
                }
            }

            foreach ($messages as $message) {
                IssueBuffer::maybeAdd(
                    new DeprecatedFunction($message, new CodeLocation($statements_analyzer, $stmt), $function_id),
                    $statements_analyzer->getSuppressedIssues(),
                );
            }
        }
    }

    private static function reportDeprecatedObjectArgument(
        StatementsAnalyzer $statements_analyzer,
        PhpParser\Node\Expr\FuncCall $stmt,
        string $function_id,
        string $argument,
    ): void {
        IssueBuffer::maybeAdd(
            new DeprecatedFunction(
                PhpDeprecations::getDeprecatedSinceMessage(
                    'Passing an object as ' . $argument,
                    8_06_00,
                    'get_object_vars()',
                ),
                new CodeLocation($statements_analyzer, $stmt),
                $function_id,
            ),
            $statements_analyzer->getSuppressedIssues(),
        );
    }

    /**
     * @psalm-pure
     */
    private static function isNegativeInt(?Union $type): bool
    {
        return $type !== null && $type->isSingleIntLiteral() && $type->getSingleIntLiteral()->value < 0;
    }

    /**
     * @psalm-pure
     */
    private static function isIntLiteral(?Union $type, int $value): bool
    {
        return $type !== null && $type->isSingleIntLiteral() && $type->getSingleIntLiteral()->value === $value;
    }

    /**
     * @psalm-pure
     */
    private static function isIntOutside(?Union $type, int $min, int $max): bool
    {
        if ($type === null || !$type->isSingleIntLiteral()) {
            return false;
        }

        $value = $type->getSingleIntLiteral()->value;

        return $value < $min || $value > $max;
    }

    /**
     * @psalm-pure
     */
    private static function canBeString(?Union $type): bool
    {
        foreach ($type?->getAtomicTypes() ?? [] as $atomic) {
            if ($atomic instanceof TString) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $type is one of the literal strings $values
     *
     * @param list<string> $values
     * @psalm-pure
     */
    private static function isAnyOf(?Union $type, array $values): bool
    {
        if ($type === null || !$type->allStringLiterals()) {
            return false;
        }

        foreach ($type->getLiteralStrings() as $literal) {
            if (!in_array(strtolower($literal->value), $values, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether $type is an object of a class that doesn't have both create_sid() and validateId(): SessionHandler has
     * both as of PHP 8.6
     */
    private static function lacksSessionIdMethods(StatementsAnalyzer $statements_analyzer, ?Union $type): bool
    {
        if ($type === null || !$type->isSingleAtomic()) {
            return false;
        }

        $object = $type->getSingleAtomic();

        if (!$object instanceof TNamedObject || $object->extra_types !== []) {
            return false;
        }

        $codebase = $statements_analyzer->codebase;

        return $codebase->classlikes->classExists($object->value)
            && !$codebase->classlikes->interfaceExists($object->value)
            && strtolower($object->value) !== 'sessionhandler'
            && !$codebase->classExtends($object->value, 'SessionHandler')
            && (!$codebase->methodExists($object->value . '::create_sid')
                || !$codebase->methodExists($object->value . '::validateid'));
    }

    /**
     * Whether $type is a php://filter URL chaining more filters than PHP allows by default
     *
     * @psalm-pure
     */
    private static function chainsTooManyFilters(?Union $type): bool
    {
        if ($type === null || !$type->isSingleStringLiteral()) {
            return false;
        }

        $url = $type->getSingleStringLiteral()->value;

        if (!str_starts_with(strtolower($url), 'php://filter/')
            || !preg_match('~^php://filter/(.*)/resource=~is', $url, $matches)
        ) {
            return false;
        }

        $filters = 0;

        $parts = preg_split('~/~', $matches[1], -1, PREG_SPLIT_NO_EMPTY);

        // `read=a|b`, `write=c`, or filters for both
        foreach ($parts === false ? [] : $parts as $part) {
            $filters += substr_count($part, '|') + 1;
        }

        return $filters > self::MAX_FILTERS;
    }
}
