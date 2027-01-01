<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use InvalidArgumentException;
use Override;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\Group;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\Codebase\Reflection;
use Psalm\Internal\Codebase\TaintFlowAnnotation;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\Type\Comparator\UnionTypeComparator;
use Psalm\Internal\Type\TypeExpander;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use Psalm\Type;
use Psalm\Type\Atomic\TNamedObject;
use ReflectionException;
use ReflectionFunction;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionType;

use function array_diff_key;
use function class_exists;
use function count;
use function dirname;
use function enum_exists;
use function explode;
use function function_exists;
use function in_array;
use function interface_exists;
use function is_array;
use function is_int;
use function json_encode;
use function method_exists;
use function preg_match;
use function print_r;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcmp;
use function strpos;
use function substr;
use function version_compare;

use const PHP_MAJOR_VERSION;
use const PHP_MINOR_VERSION;
use const PHP_VERSION;
use const PHP_VERSION_ID;

#[Group('callmap')]
final class InternalCallMapHandlerTest extends TestCase
{
    /**
     * Regex patterns for callmap entries that should be skipped.
     *
     * These will not be checked against reflection. This prevents a
     * large ignore list for extension functions have invalid reflection
     * or are not maintained.
     *
     * @var list<non-empty-string>
     */
    private static array $skippedPatterns = [
        '/\'\d$/', // skip alternate signatures
        '/^redis/', // redis extension
        '/^imagick/', // imagick extension
        '/^uopz/', // uopz extension
        '/^memcache[_:]/', // memcache extension
        '/^memcachepool/', // memcache extension
        '/^gnupg/', // gnupg extension
    ];

    /**
     * Specify a function name as value, or a function name as key and
     * an array containing the PHP versions in which to ignore this function as values.
     *
     * @var array<int|string, string|list<string>>
     */
    private static array $ignoredFunctions = [
        'datefmt_create' => ['8.0'],
        'lzf_compress',
        'lzf_decompress',
        'mailparse_msg_extract_part',
        'mailparse_msg_extract_part_file',
        'mailparse_msg_extract_whole_part_file',
        'mailparse_msg_free',
        'mailparse_msg_get_part',
        'mailparse_msg_get_part_data',
        'mailparse_msg_get_structure',
        'mailparse_msg_parse',
        'mailparse_stream_encode',
        'memcached::cas', // memcached 3.2.0 has incorrect reflection
        'memcached::casbykey', // memcached 3.2.0 has incorrect reflection
        'oauth::fetch',
        'oauth::getaccesstoken',
        'oauth::setcapath',
        'oauth::settimeout',
        'oauth::settimestamp',
        'oauthprovider::consumerhandler',
        'oauthprovider::isrequesttokenendpoint',
        'oauthprovider::timestampnoncehandler',
        'oauthprovider::tokenhandler',
        'oci_collection_append',
        'oci_collection_assign',
        'oci_collection_element_assign',
        'oci_collection_element_get',
        'oci_collection_max',
        'oci_collection_size',
        'oci_collection_trim',
        'oci_fetch_object',
        'oci_field_is_null',
        'oci_field_name',
        'oci_field_precision',
        'oci_field_scale',
        'oci_field_size',
        'oci_field_type',
        'oci_field_type_raw',
        'oci_free_collection',
        'oci_free_descriptor',
        'oci_lob_append',
        'oci_lob_eof',
        'oci_lob_erase',
        'oci_lob_export',
        'oci_lob_flush',
        'oci_lob_import',
        'oci_lob_load',
        'oci_lob_read',
        'oci_lob_rewind',
        'oci_lob_save',
        'oci_lob_seek',
        'oci_lob_size',
        'oci_lob_tell',
        'oci_lob_truncate',
        'oci_lob_write',
        'oci_register_taf_callback',
        'oci_result',
        'ocigetbufferinglob',
        'ocisetbufferinglob',
        'sqlsrv_fetch_array',
        'sqlsrv_fetch_object',
        'sqlsrv_get_field',
        'sqlsrv_prepare',
        'sqlsrv_query',
        'sqlsrv_server_info',
        'ssh2_forward_accept',
        'xdiff_file_bdiff',
        'xdiff_file_bdiff_size',
        'xdiff_file_diff',
        'xdiff_file_diff_binary',
        'xdiff_file_merge3',
        'xdiff_file_rabdiff',
        'xdiff_string_bdiff',
        'xdiff_string_bdiff_size',
        'xdiff_string_bpatch',
        'xdiff_string_diff',
        'xdiff_string_diff_binary',
        'xdiff_string_merge3',
        'xdiff_string_patch',
        'xdiff_string_patch_binary',
        'xdiff_string_rabdiff',
    ];

    /**
     * List of function names to ignore only for return type checks.
     *
     * @var array<int|string, string|list<string>>
     */
    private static array $ignoredReturnTypeOnlyFunctions = [];

    /**
     * List of function names to ignore because they cannot be reflected.
     *
     * These could be truly inaccessible, or they could be functions removed in newer PHP versions.
     * Removed functions should be removed from CallMap and added to the appropriate delta.
     *
     * @var array<int|string, string|list<string>>
     */
    private static array $ignoredUnreflectableFunctions = [
        'closure::__invoke',
        'domimplementation::__construct',
        'intliterator::__construct',
        'pdo::cubrid_schema',
        'pdo::pgsqlcopyfromarray',
        'pdo::pgsqlcopyfromfile',
        'pdo::pgsqlcopytoarray',
        'pdo::pgsqlcopytofile',
        'pdo::pgsqlgetnotify',
        'pdo::pgsqlgetpid',
        'pdo::pgsqllobcreate',
        'pdo::pgsqllobopen',
        'pdo::pgsqllobunlink',
        'pdo::sqlitecreateaggregate',
        'pdo::sqlitecreatecollation',
        'pdo::sqlitecreatefunction',
        'simplexmlelement::__get',
        'simplexmlelement::offsetexists',
        'simplexmlelement::offsetget',
        'simplexmlelement::offsetset',
        'simplexmlelement::offsetunset',
        'spldoublylinkedlist::__construct',
        'splheap::__construct',
        'splmaxheap::__construct',
        'splobjectstorage::__construct',
        'splpriorityqueue::__construct',
        'splstack::__construct',
    ];

    private static Codebase $codebase;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                new FakeFileProvider(),
                new FakeParserCacheProvider(),
            ),
        );
        self::$codebase = $project_analyzer->getCodebase();
    }

    public function testIgnoresAreSortedAndUnique(): void
    {
        $previousFunction = "";
        foreach (self::$ignoredFunctions as $key => $value) {
            /** @var string */
            $function = is_int($key) ? $value : $key;

            $diff = strcmp($function, $previousFunction);
            $this->assertGreaterThan(0, $diff, "'{$function}' should come before '{$previousFunction}' in InternalCallMapHandlerTest::\$ignoredFunctions");

            $previousFunction = $function;
        }
    }

    public function testGetcallmapReturnsAValidCallmap(): void
    {
        $callMap = InternalCallMapHandler::getCallMap();
        self::assertArrayKeysAreStrings($callMap, "Returned CallMap has non-string keys");
        self::assertArrayValuesAreArrays($callMap, "Returned CallMap has non-array values");
        foreach ($callMap as $function => $signature) {
            self::assertArrayKeysAreZeroOrString(array_diff_key($signature, [-1 => true, -2 => true]), "Function " . $function . " in returned CallMap has invalid keys");
            self::assertArrayValuesAreStrings($signature, "Function " . $function . " in returned CallMap has non-string values");
            if (isset($signature[-2])) {
                self::assertContains($signature[-2], ['tentative', 'none'], $function);
                if ($signature[-2] === 'tentative') {
                    self::assertArrayHasKey(-1, $signature, $function);
                } else {
                    self::assertArrayNotHasKey(-1, $signature, $function);
                }
            }
            foreach (array_diff_key($signature, [-2 => true]) as $type) {
                self::assertStringIsParsableType($type, "Function " . $function . " in returned CallMap contains invalid type declaration " . $type);
            }
        }
    }

    public function testCallableTaintFlowsNameParametersOfTheirBuiltins(): void
    {
        /** @var array<lowercase-string, non-empty-list<non-empty-string>> $flows */
        $flows = require dirname(__DIR__, 3) . '/dictionaries/InternalTaintCallableFlowMap.php';

        foreach ($flows as $function_id => $annotations) {
            $callables = InternalCallMapHandler::getCallablesFromCallMap($function_id);
            $this->assertNotNull($callables, $function_id);

            // the parameters of all its variants: a flow naming one a variant lacks is skipped for it
            $names = [];
            foreach ($callables as $callable) {
                foreach ($callable->params ?? [] as $param) {
                    $names[] = $param->name;
                }
            }

            foreach ($annotations as $annotation) {
                $flow = TaintFlowAnnotation::parse($annotation);
                $this->assertInstanceOf(TaintFlowAnnotation::class, $flow, $function_id . ': ' . $annotation);

                foreach ($flow->getParamNames() as $name) {
                    $this->assertContains($name, $names, $function_id . ': ' . $annotation);
                }
            }
        }
    }

    /**
     * Without the extension, which has no stub, no code can name the class
     */
    public function testXsltProcessorTransformsAnyDocumentObject(): void
    {
        /** @var array<string, array<string, array<string>>> $call_maps */
        $call_maps = [
            '7.0' => require dirname(__DIR__, 3) . '/dictionaries/CallMap_70.php',
            '8.0' => require dirname(__DIR__, 3) . '/dictionaries/CallMap_80.php',
            '8.5' => require dirname(__DIR__, 3) . '/dictionaries/CallMap_85.php',
        ];

        foreach ($call_maps as $version => $call_map) {
            foreach (['transformtodoc', 'transformtouri', 'transformtoxml'] as $method) {
                $signature = $call_map['xsltprocessor::' . $method];
                $document = $signature['document'] ?? $signature['doc'] ?? null;

                $this->assertSame('DOMNode|Dom\\Node|SimpleXMLElement', $document, "$method with PHP $version");
            }
        }
    }

    /**
     * Without the extension, which has no stub, no code can name the class
     */
    public function testMethodsOfFinfoTakeANullContextSincePhp80(): void
    {
        /** @var array<string, array<string, array<string>>> $call_maps */
        $call_maps = [
            'resource' => require dirname(__DIR__, 3) . '/dictionaries/CallMap_74.php',
            'null|resource' => require dirname(__DIR__, 3) . '/dictionaries/CallMap_80.php',
        ];

        foreach ($call_maps as $context => $call_map) {
            $this->assertSame($context, $call_map['finfo::buffer']['context='] ?? null);
            $this->assertSame($context, $call_map['finfo::file']['context='] ?? null);
        }
    }

    public function testGetCallablesFromCallmapRemovesRwPrefixFromParameterNames(): void
    {
        $entries = InternalCallMapHandler::getCallablesFromCallMap('collator_sort'); // has &rw_array parameter as second parameter
        $this->assertNotNull($entries);
        $collator_sort_entry = $entries[0];
        $this->assertIsArray($collator_sort_entry->params);
        $this->assertArrayHasKey(1, $collator_sort_entry->params);
        $this->assertSame('arr', $collator_sort_entry->params[1]->name);
    }

    /**
     * A named argument may be given to any signature of a builtin
     */
    public function testEverySignatureNamesItsParametersAsPhpDoes(): void
    {
        $this->project_analyzer->setPhpVersion(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'tests');
        $checked = 0;

        foreach (InternalCallMapHandler::getCallMap() as $key => $_) {
            if (!str_ends_with($key, "'1") || preg_match('/^redis/', $key)) {
                continue;
            }

            $function_id = substr($key, 0, -2);

            [$name, $method] = [...explode('::', $function_id), null];

            if ($method !== null && class_exists($name) && method_exists($name, $method)) {
                $function = new ReflectionMethod($name, $method);
            } elseif ($method === null && function_exists($name)) {
                $function = new ReflectionFunction($name);
            } else {
                // of an extension that isn't loaded
                continue;
            }

            $php_params = $function->getParameters();

            foreach (InternalCallMapHandler::getCallablesFromCallMap($function_id) ?? [] as $signature => $callable) {
                foreach ($callable->params ?? [] as $offset => $param) {
                    if (!isset($php_params[$offset]) || $php_params[$offset]->isVariadic()) {
                        break;
                    }

                    $this->assertSame(
                        $php_params[$offset]->getName(),
                        $param->name,
                        "Parameter $offset of signature $signature of $function_id",
                    );
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(0, $checked);
    }

    public function testSignatureReturnTypesAreSeparateFromAnalysisTypes(): void
    {
        $project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(new FakeFileProvider(), new FakeParserCacheProvider()),
        );
        $project_analyzer->setPhpVersion('8.1', 'tests');

        /** @var array<string, array<int|string, string>> $disk_map */
        $disk_map = require dirname(__DIR__, 3) . '/dictionaries/CallMap_81.php';
        self::assertArrayNotHasKey(0, $disk_map['jsonserializable::jsonserialize']);
        self::assertArrayHasKey(-1, $disk_map['jsonserializable::jsonserialize']);
        self::assertSame('mixed', $disk_map['jsonserializable::jsonserialize'][-1]);
        self::assertArrayHasKey(0, $disk_map['strlen']);
        self::assertSame('int<0, max>', $disk_map['strlen'][0]);
        unset($disk_map);
        $loaded_map = InternalCallMapHandler::getCallMap();
        self::assertArrayNotHasKey(0, $loaded_map['jsonserializable::jsonserialize']);
        unset($loaded_map);

        self::assertNull(InternalCallMapHandler::getSignatureReturnType('AMQPValue::toAmqpValue'));
        self::assertSame('mixed', InternalCallMapHandler::getSignatureReturnType('JsonSerializable::jsonSerialize')?->getId());
        self::assertSame('int', InternalCallMapHandler::getSignatureReturnType('strlen')?->getId());
        self::assertSame(
            'mixed',
            InternalCallMapHandler::getSignatureReturnType("max'1")?->getId(),
        );
        self::assertNull(InternalCallMapHandler::getSignatureReturnType('not_a_builtin'));
        $json_callables = InternalCallMapHandler::getCallablesFromCallMap('JsonSerializable::jsonSerialize');
        self::assertNotNull($json_callables);
        self::assertSame('mixed', $json_callables[0]->return_type?->getId());
        $callables = InternalCallMapHandler::getCallablesFromCallMap('strlen');
        self::assertNotNull($callables);
        self::assertSame('int<0, max>', $callables[0]->return_type?->getId());
        $params = $callables[0]->params;
        self::assertNotNull($params);
        self::assertArrayHasKey(0, $params);
        self::assertCount(1, $params);
        self::assertSame('string', $params[0]->name);

        $project_analyzer->setPhpVersion('8.0', 'tests');
        self::assertNull(InternalCallMapHandler::getSignatureReturnType('JsonSerializable::jsonSerialize'));
    }

    public function testBundledExtensionNativeReturnMetadata(): void
    {
        $project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(new FakeFileProvider(), new FakeParserCacheProvider()),
        );

        foreach (['7.0', '7.1', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6'] as $version) {
            $project_analyzer->setPhpVersion($version, 'tests');
            foreach (['SNMP::getErrno', 'tidy::getStatus', 'XSLTProcessor::getSecurityPrefs'] as $method) {
                self::assertSame(
                    $version >= '8.1' ? 'int' : null,
                    InternalCallMapHandler::getSignatureReturnType($method)?->getId(),
                    $version . ': ' . $method,
                );
            }
            self::assertSame(
                $version >= '8.1' ? 'false|float|int|null|string' : null,
                InternalCallMapHandler::getSignatureReturnType('mysqli_result::fetch_column')?->getId(),
                $version,
            );
            self::assertSame(
                $version >= '8.1' ? 'bool|mysqli_result' : null,
                InternalCallMapHandler::getSignatureReturnType('mysqli::query')?->getId(),
                $version,
            );
            self::assertNull(InternalCallMapHandler::getSignatureReturnType('mysqli::__construct'), $version);
        }
    }

    public function testGetCallablesFromCallmapRemovesWPrefixFromParameterNames(): void
    {
        $entries = InternalCallMapHandler::getCallablesFromCallMap('curl_multi_exec'); // has &w_still_running parameter as second parameter
        $this->assertNotNull($entries);
        $curl_multi_exec_entry = $entries[0];
        $this->assertIsArray($curl_multi_exec_entry->params);
        $this->assertArrayHasKey(1, $curl_multi_exec_entry->params);
        $this->assertSame('still_running', $curl_multi_exec_entry->params[1]->name);
    }

    public function testGetCallablesFromCallmapFollowsTheAnalysedPhpVersion(): void
    {
        $project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(new FakeFileProvider(), new FakeParserCacheProvider()),
        );

        $project_analyzer->setPhpVersion('8.0', 'tests');
        $php80_entries = InternalCallMapHandler::getCallablesFromCallMap('date_format');
        $project_analyzer->setPhpVersion('7.4', 'tests');
        $php74_entries = InternalCallMapHandler::getCallablesFromCallMap('date_format');

        $this->assertNotNull($php80_entries);
        $this->assertNotNull($php74_entries);
        $this->assertSame('string', $php80_entries[0]->return_type?->getId());
        $this->assertSame('false|string', $php74_entries[0]->return_type?->getId());
    }

    public function testCallmapFollowsThePhpVersionSwitchedBack(): void
    {
        $project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(new FakeFileProvider(), new FakeParserCacheProvider()),
        );

        foreach (['8.0', '7.4', '8.0', '7.4'] as $php_version) {
            $project_analyzer->setPhpVersion($php_version, 'tests');
            $call_map = InternalCallMapHandler::getCallMap();

            // added in PHP 8.0
            self::assertSame($php_version === '8.0', isset($call_map['str_contains']), $php_version);
        }
    }

    public function testCallmapIsKeptForAnotherPatchOfTheAnalysedPhpVersion(): void
    {
        $project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(new FakeFileProvider(), new FakeParserCacheProvider()),
        );
        $codebase = $project_analyzer->getCodebase();

        $codebase->analysis_php_version_id = 8_00_00;
        $entries = InternalCallMapHandler::getCallablesFromCallMap('date_format');
        $this->assertNotNull($entries);

        $codebase->analysis_php_version_id = 8_00_30;
        // the same TCallable instances: the callables were not cleared
        $this->assertSame($entries, InternalCallMapHandler::getCallablesFromCallMap('date_format'));
    }

    public function testPhpredisAuthParamsAcceptAclCredentials(): void
    {
        $project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers(new FakeFileProvider(), new FakeParserCacheProvider()),
        );
        $codebase = $project_analyzer->getCodebase();

        $credentials = [
            'string',
            'list{string}',
            'list{string, string}',
            'array{pass: string}',
            'array{user: string, pass: string}',
        ];

        foreach (['7.0', '7.1', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6'] as $version) {
            $project_analyzer->setPhpVersion($version, 'tests');
            $auth_params = InternalCallMapHandler::getCallablesFromCallMap('Redis::auth')[0]->params ?? [];
            $cluster_params = InternalCallMapHandler::getCallablesFromCallMap('RedisCluster::__construct')[0]->params
                ?? [];

            foreach ([...$credentials, 'null'] as $type) {
                if ($type !== 'null') {
                    self::assertTrue(
                        UnionTypeComparator::isContainedBy(
                            $codebase,
                            Type::parseString($type),
                            $auth_params[0]->type ?? Type::getNever(),
                        ),
                        "$version: Redis::auth accepts $type",
                    );
                }
                self::assertTrue(
                    UnionTypeComparator::isContainedBy(
                        $codebase,
                        Type::parseString($type),
                        $cluster_params[5]->type ?? Type::getNever(),
                    ),
                    "$version: RedisCluster::__construct accepts the $type auth",
                );
            }
        }
    }

    public function testSqlite3ResultColumnNameMayReturnFalse(): void
    {
        foreach (['7.0', '7.4', '8.0', '8.5', '8.6'] as $php_version) {
            $this->project_analyzer->setPhpVersion($php_version, 'tests');
            $entry = InternalCallMapHandler::getCallMap()['sqlite3result::columnname'];
            $this->assertSame('false|string', $entry[0] ?? $entry[-1], "PHP $php_version");
        }
    }

    /**
     * @return iterable<string, array{string, array<int|string, string>}>
     */
    public static function callMapEntryProvider(): iterable
    {
        /**
         * This call is needed since InternalCallMapHandler uses the singleton that is initialized by it.
         **/
        new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                new FakeFileProvider(),
                new FakeParserCacheProvider(),
            ),
        );
        $callMap = InternalCallMapHandler::getCallMap();
        foreach ($callMap as $function => $entry) {
            foreach (static::$skippedPatterns as $skipPattern) {
                if (preg_match($skipPattern, $function)) {
                    continue 2;
                }
            }

            // Skip functions with alternate signatures
            if (isset($callMap["$function'1"])) {
                continue;
            }

            $classNameEnd = strpos($function, '::');
            if ($classNameEnd !== false) {
                $className = substr($function, 0, $classNameEnd);
                if (!class_exists($className, false)) {
                    continue;
                }
            } elseif (!function_exists($function)) {
                continue;
            }

            yield "$function: " . (string) json_encode($entry) => [$function, $entry];
        }
    }

    /**
     * @psalm-capabilities read-globals
     */
    private function isIgnored(string $functionName): bool
    {
        if (in_array($functionName, self::$ignoredFunctions, true)) {
            return true;
        }

        if (isset(self::$ignoredFunctions[$functionName])
            && is_array(self::$ignoredFunctions[$functionName])
            && in_array(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, self::$ignoredFunctions[$functionName], true)) {
            return true;
        }

        return false;
    }

    /**
     * @psalm-capabilities read-globals
     */
    private function isReturnTypeOnlyIgnored(string $functionName): bool
    {
        if (in_array($functionName, static::$ignoredReturnTypeOnlyFunctions, true)) {
            return true;
        }

        if (isset(self::$ignoredReturnTypeOnlyFunctions[$functionName])
            && is_array(self::$ignoredReturnTypeOnlyFunctions[$functionName])
            && in_array(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, self::$ignoredReturnTypeOnlyFunctions[$functionName], true)) {
            return true;
        }

        return false;
    }

    /**
     * @psalm-capabilities read-globals
     */
    private function isUnreflectableIgnored(string $functionName): bool
    {
        if (in_array($functionName, static::$ignoredUnreflectableFunctions, true)) {
            return true;
        }

        if (isset(self::$ignoredUnreflectableFunctions[$functionName])
            && is_array(self::$ignoredUnreflectableFunctions[$functionName])
            && in_array(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, self::$ignoredUnreflectableFunctions[$functionName], true)) {
            return true;
        }

        return false;
    }

    /**
     * @psalm-param string $functionName
     * @param array<int|string, string> $callMapEntry
     */
    #[Depends('testIgnoresAreSortedAndUnique')]
    #[Depends('testGetcallmapReturnsAValidCallmap')]
    #[DataProvider('callMapEntryProvider')]
    #[CoversNothing]
    public function testIgnoredFunctionsStillFail(string $functionName, array $callMapEntry): void
    {
        $functionIgnored = $this->isIgnored($functionName);
        $unreflectableIgnored = $this->isUnreflectableIgnored($functionName);
        if (!$functionIgnored && !$this->isReturnTypeOnlyIgnored($functionName) && !$unreflectableIgnored) {
            // Dummy assertion to mark it as passed
            $this->assertTrue(true);
            return;
        }

        $function = $this->getReflectionFunction($functionName);
        if ($unreflectableIgnored && $function !== null) {
            $this->fail("Remove '{$functionName}' from InternalCallMapHandlerTest::\$ignoredUnreflectableFunctions");
        } elseif ($function === null) {
            $this->assertTrue(true);
            return;
        }

        $entryReturnType = $callMapEntry[0] ?? $callMapEntry[-1];
        unset($callMapEntry[0], $callMapEntry[-1], $callMapEntry[-2]);

        if ($functionIgnored) {
            try {
                /** @var array<string, string> $callMapEntry */
                $this->assertEntryParameters($function, $callMapEntry);
                $this->assertEntryReturnType($function, $entryReturnType);
            } catch (AssertionFailedError) {
                $this->assertTrue(true);
                return;
            }
            $this->fail("Remove '{$functionName}' from InternalCallMapHandlerTest::\$ignoredFunctions");
        }

        try {
            $this->assertEntryReturnType($function, $entryReturnType);
        } catch (AssertionFailedError) {
            $this->assertTrue(true);
            return;
        }
        $this->fail("Remove '{$functionName}' from InternalCallMapHandlerTest::\$ignoredReturnTypeOnlyFunctions");
    }

    /**
     * This function will test functions that are in the callmap AND currently defined
     *
     * @psalm-param string $functionName
     * @param array<int|string, string> $callMapEntry
     */
    #[Depends('testGetcallmapReturnsAValidCallmap')]
    #[Depends('testIgnoresAreSortedAndUnique')]
    #[DataProvider('callMapEntryProvider')]
    #[CoversNothing]
    public function testCallMapCompliesWithReflection(string $functionName, array $callMapEntry): void
    {
        if ($this->isIgnored($functionName)) {
            $this->markTestSkipped("Function $functionName is ignored in config");
        }

        $function = $this->getReflectionFunction($functionName);
        if ($function === null) {
            if (!$this->isUnreflectableIgnored($functionName)) {
                $this->fail('Unable to reflect method. Add name to $ignoredUnreflectableFunctions if exists in latest PHP version.');
            }
            return;
        }

        $entryReturnType = $callMapEntry[0] ?? $callMapEntry[-1];
        unset($callMapEntry[0], $callMapEntry[-1], $callMapEntry[-2]);

        /** @var array<string, string> $callMapEntry */
        $this->assertEntryParameters($function, $callMapEntry);

        if (!$this->isReturnTypeOnlyIgnored($functionName)) {
            $this->assertEntryReturnType($function, $entryReturnType);
        }
    }

    /**
     * Returns the correct reflection type for function or method name.
     */
    private function getReflectionFunction(string $functionName): ?ReflectionFunctionAbstract
    {
        try {
            if (str_contains($functionName, '::')) {
                if (PHP_VERSION_ID < 8_03_00) {
                    return new ReflectionMethod($functionName);
                }

                return ReflectionMethod::createFromMethodName($functionName);
            }

            /** @var callable-string $functionName */
            return new ReflectionFunction($functionName);
        } catch (ReflectionException) {
            return null;
        }
    }

    /**
     * @param array<string, string> $entryParameters
     */
    private function assertEntryParameters(ReflectionFunctionAbstract $function, array $entryParameters): void
    {
        /**
         * Parse the parameter names from the map.
         *
         * @var array<string, array{byRef: bool, refMode: 'rw'|'w'|'r', variadic: bool, optional: bool, type: string}>
         */
        $normalizedEntries = [];

        foreach ($entryParameters as $key => $entry) {
            $normalizedKey = $key;
            /**
             * @var array{byRef: bool, refMode: 'rw'|'w'|'r', variadic: bool, optional: bool, type: string} $normalizedEntry
             */
            $normalizedEntry = [
                'variadic' => false,
                'byRef' => false,
                'optional' => false,
                'type' => $entry,
            ];

            do {
                if (str_starts_with($normalizedKey, '...')) {
                    $normalizedEntry['variadic'] = true;
                    $normalizedKey = substr($normalizedKey, 3);
                    continue;
                }

                if (str_starts_with($normalizedKey, '&')) {
                    $normalizedEntry['byRef'] = true;
                    $normalizedKey = substr($normalizedKey, 1);
                    continue;
                }
                break;
            } while (true);

            // Read the reference mode
            if ($normalizedEntry['byRef']) {
                $parts = explode(' ', $normalizedKey, 2);
                if (count($parts) === 2) {
                    if (!in_array($parts[0], ['rw', 'w', 'r'], true)) {
                        throw new InvalidArgumentException('Invalid refMode: '.$parts[0]);
                    }
                    $normalizedEntry['refMode'] = $parts[0];
                    $normalizedKey = $parts[1];
                } else {
                    $normalizedEntry['refMode'] = 'rw';
                }
            }

            // Strip prefixes.
            if (substr($normalizedKey, -1, 1) === "=") {
                $normalizedEntry['optional'] = true;
                $normalizedKey = substr($normalizedKey, 0, -1);
            }

            //$this->assertTrue($this->hasParameter($function, $normalizedKey), "Calmap has extra param entry {$normalizedKey}");

            $normalizedEntry['name'] = $normalizedKey;
            $normalizedEntries[$normalizedKey] = $normalizedEntry;
        }

        foreach ($function->getParameters() as $parameter) {
            $this->assertArrayHasKey($parameter->getName(), $normalizedEntries, "Callmap is missing entry for param {$parameter->getName()} in {$function->getName()}: " . print_r($normalizedEntries, true));
            $this->assertParameter($normalizedEntries[$parameter->getName()], $parameter);
        }
    }

    /* Used by above assert
    private function hasParameter(ReflectionFunctionAbstract $function, string $name): bool
    {
        foreach ($function->getParameters() as $parameter)
        {
            if ($parameter->getName() === $name) {
                return true;
            }
        }

        return false;
    }
    */

    /**
     * @param array{byRef: bool, name?: string, refMode: 'rw'|'w'|'r', variadic: bool, optional: bool, type: string} $normalizedEntry
     */
    private function assertParameter(array $normalizedEntry, ReflectionParameter $param): void
    {
        $name = $param->getName();
        $this->assertSame($param->isOptional(), $normalizedEntry['optional'], "Expected param '{$name}' to " . ($param->isOptional() ? "be" : "not be") . " optional");
        $this->assertSame($param->isVariadic(), $normalizedEntry['variadic'], "Expected param '{$name}' to " . ($param->isVariadic() ? "be" : "not be") . " variadic");
        $this->assertSame($param->isPassedByReference(), $normalizedEntry['byRef'], "Expected param '{$name}' to " . ($param->isPassedByReference() ? "be" : "not be") . " by reference");

        $expectedType = $param->getType();

        if (isset($expectedType) && !empty($normalizedEntry['type'])) {
            $this->assertTypeValidity($expectedType, $normalizedEntry['type'], "Param '{$name}'");
        }
    }

    public function assertEntryReturnType(ReflectionFunctionAbstract $function, string $entryReturnType): void
    {
        if (version_compare(PHP_VERSION, '8.1.0', '>=')) {
            $expectedType = $function->hasTentativeReturnType() ? $function->getTentativeReturnType() : $function->getReturnType();
        } else {
            $expectedType = $function->getReturnType();
        }

        $this->assertNotEmpty($entryReturnType, 'CallMap entry has empty return type');
        if ($expectedType !== null) {
            $this->assertTypeValidity(
                $expectedType,
                $entryReturnType,
                'Return',
                $function instanceof ReflectionMethod ? $function->class : null,
            );
        }
    }

    /**
     * @psalm-pure
     */
    private static function hasStatic(Type\Union $type): bool
    {
        foreach ($type->getAtomicTypes() as $atomic_type) {
            if ($atomic_type instanceof TNamedObject && $atomic_type->value === 'static') {
                return true;
            }
        }

        return false;
    }

    /**
     * Since string equality is too strict, we do some extra checking here
     */
    private function assertTypeValidity(
        ReflectionType $reflected,
        string $specified,
        string $msgPrefix,
        ?string $className = null,
    ): void {
        $expectedType = Reflection::getPsalmTypeFromReflectionType($reflected);
        $callMapType = Type::parseString($specified);

        // `static` of a method is the class it is reflected in, or one extending it: it fits a reflected type that
        // names the class
        if ($className !== null && self::hasStatic($callMapType) && !self::hasStatic($expectedType)) {
            $callMapType = TypeExpander::expandUnion(self::$codebase, $callMapType, $className, $className, null);
        }

        try {
            $this->assertTrue(UnionTypeComparator::isContainedBy(self::$codebase, $callMapType, $expectedType, false, false, null, false, false), "{$msgPrefix} type '{$specified}' is not contained by reflected type '{$reflected}'");
        } catch (InvalidArgumentException $e) {
            if (preg_match('/^Could not get class storage for (.*)$/', $e->getMessage(), $matches)
                && !class_exists($matches[1])
                && !interface_exists($matches[1])
                && !enum_exists($matches[1])
            ) {
                $this->fail("Class used in CallMap does not exist: {$matches[1]}");
            }
        }

        // Mixed permits narrower analysis types, including non-nullable ones.
        if (!$expectedType->hasMixed()) {
            $this->assertSame($expectedType->isNullable(), $callMapType->isNullable(), "{$msgPrefix} type '{$specified}' missing null from reflected type '{$reflected}'");
            //$this->assertSame($expectedType->hasBool(), $callMapType->hasBool(), "{$msgPrefix} type '{$specified}' missing bool from reflected type '{$reflected}'");
            $this->assertSame($expectedType->hasArray(), $callMapType->hasArray(), "{$msgPrefix} type '{$specified}' missing array from reflected type '{$reflected}'");
            $this->assertSame($expectedType->hasInt(), $callMapType->hasInt(), "{$msgPrefix} type '{$specified}' missing int from reflected type '{$reflected}'");
            $this->assertSame($expectedType->hasFloat(), $callMapType->hasFloat(), "{$msgPrefix} type '{$specified}' missing float from reflected type '{$reflected}'");
        }
    }
}
