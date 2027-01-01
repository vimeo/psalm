<?php

declare(strict_types=1);

namespace Psalm\Tests\LanguageServer;

use LanguageServerProtocol\Position;
use LanguageServerProtocol\Range;
use LanguageServerProtocol\SignatureInformation;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\Internal\LanguageServer\PHPMarkdownContent;
use Psalm\Internal\LanguageServer\Reference;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\FileReferenceCacheProvider;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\Internal\Provider\ProjectCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use ReflectionProperty;

use function getcwd;

use const DIRECTORY_SEPARATOR;

final class SymbolLookupTest extends TestCase
{
    private Codebase $codebase;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->file_provider = new FakeFileProvider();

        $config = new TestConfig();

        $providers = new Providers(
            $this->file_provider,
            new ParserCacheProvider($config, CacheMode::Memory),
            null,
            null,
            new FileReferenceCacheProvider($config, '', CacheMode::Memory),
            new ProjectCacheProvider(),
        );

        $this->codebase = new Codebase($config, $providers);

        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            $providers,
            null,
            [],
            1,
            1,
            null,
            $this->codebase,
        );

        $this->project_analyzer->setPhpVersion('7.3', 'tests');
        $this->project_analyzer->getCodebase()->store_node_types = true;
    }

    public function testConstantValuesOnHover(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                class A {
                    const ON = true;
                    const OFF = false;
                    const ITEMS = [1, 2];
                }',
        );

        new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');

        $this->analyzeFile('somefile.php', new Context());

        $range = new Range(new Position(1, 1), new Position(1, 1));

        foreach ([
            'ON' => 'public const ON = true;',
            'OFF' => 'public const OFF = false;',
            'ITEMS' => 'public const ITEMS',
        ] as $const => $code) {
            $information = $this->codebase->getMarkupContentForSymbolByReference(
                new Reference('somefile.php', 'B\\A::' . $const, $range),
            );
            $this->assertInstanceOf(PHPMarkdownContent::class, $information);
            $this->assertSame($code, $information->code);
        }
    }

    public function testSimpleSymbolLookup(): void
    {
        $config = $this->codebase->config;
        $config->globals['$my_global'] = 'string';
        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                const APPLE = "🍏";

                class A {
                    /** @var int|null */
                    protected $a;

                    const BANANA = "🍌";

                    public function foo() : void {
                        $a = 1;
                        echo $a;
                    }
                }

                /** @psalm-mutation-free */
                function bar() : int {
                    return 5;
                }

                /** @psalm-pure */
                function baz(int $a) : int {
                    return $a;
                }

                /** @psalm-pure */
                function qux(int $a, int $b) : int {
                    return $a + $b;
                }

                $_SESSION;',
        );

        new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');

        $this->analyzeFile('somefile.php', new Context());

        $range = new Range(new Position(1, 1), new Position(1, 1));

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'B\A::foo()',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame("public function foo(): void", $information->code);
        $this->assertSame("B\A::foo", $information->title);
        $this->assertNull($information->description);

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'B\A::$a',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame('protected int|null $a', $information->code);
        $this->assertSame('B\A::$a', $information->title);
        $this->assertSame('', $information->description);

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'B\bar()',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame('function B\bar(): int', $information->code);
        $this->assertSame('b\bar', $information->title);
        $this->assertNull($information->description);

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'B\A::BANANA',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame('public const BANANA = 🍌;', $information->code);
        $this->assertSame('B\A::BANANA', $information->title);
        $this->assertNull($information->description);

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'B\baz()',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame("function B\baz(\n    int \$a\n): int", $information->code);
        $this->assertSame('b\baz', $information->title);
        $this->assertNull($information->description);

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'B\qux()',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame("function B\qux(\n    int \$a,\n    int \$b\n): int", $information->code);
        $this->assertSame('b\qux', $information->title);
        $this->assertNull($information->description);

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                '$_SESSION',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame("array<non-empty-string, mixed>", $information->code);
        $this->assertSame('$_SESSION', $information->title);
        $this->assertNull($information->description);

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                '$my_global',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame("string", $information->code);
        $this->assertSame('$my_global', $information->title);
        $this->assertNull($information->description);
    }

    public function testSimpleSymbolLookupGlobalConst(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                define("BANANA", "🍌");
                const APPLE = "🍏";',
        );

        new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');

        $range = new Range(new Position(1, 1), new Position(1, 1));

        $this->analyzeFile('somefile.php', new Context());

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'APPLE',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame("const APPLE '🍏'", $information->code);
        $this->assertSame("APPLE", $information->title);
        $this->assertNull($information->description);

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'BANANA',
                $range,
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame("const BANANA '🍌'", $information->code);
        $this->assertSame("BANANA", $information->title);
        $this->assertNull($information->description);
    }

    public function testSymbolLookupOfAPromotedPropertyShowsItsDescription(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                class A {
                    public function __construct(
                        /** Some description */
                        public int $a = 0,
                    ) {}
                }',
        );

        new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');

        $this->analyzeFile('somefile.php', new Context());

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'B\A::$a',
                new Range(new Position(1, 1), new Position(1, 1)),
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame('B\A::$a', $information->title);
        $this->assertSame('Some description', $information->description);
    }

    public function testSimpleSymbolLocation(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                class A {
                    /** @var int|null */
                    protected $a;

                    const BANANA = "nana";

                    public function foo() : void {
                        $a = 1;
                        echo $a;
                    }
                }

                /** @psalm-mutation-free */
                function bar() : int {
                    return 5;
                }',
        );

        new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php');


        $this->analyzeFile('somefile.php', new Context());

        $range = new Range(new Position(1, 1), new Position(1, 1));

        $method_symbol_location = $this->codebase->getSymbolLocationByReference(new Reference(
            'somefile.php',
            'B\A::foo()',
            $range,
        ));

        $this->assertInstanceOf(CodeLocation::class, $method_symbol_location);
        $this->assertSame(10, $method_symbol_location->getLineNumber());
        $this->assertSame(37, $method_symbol_location->getColumn());

        $property_symbol_location = $this->codebase->getSymbolLocationByReference(new Reference(
            'somefile.php',
            'B\A::$a',
            $range,
        ));

        $this->assertInstanceOf(CodeLocation::class, $property_symbol_location);
        $this->assertSame(6, $property_symbol_location->getLineNumber());
        $this->assertSame(31, $property_symbol_location->getColumn());

        $constant_symbol_location = $this->codebase->getSymbolLocationByReference(new Reference(
            'somefile.php',
            'B\A::BANANA',
            $range,
        ));

        $this->assertInstanceOf(CodeLocation::class, $constant_symbol_location);
        $this->assertSame(8, $constant_symbol_location->getLineNumber());
        $this->assertSame(27, $constant_symbol_location->getColumn());

        $function_symbol_location = $this->codebase->getSymbolLocationByReference(new Reference(
            'somefile.php',
            'B\bar()',
            $range,
        ));

        $this->assertInstanceOf(CodeLocation::class, $function_symbol_location);
        $this->assertSame(17, $function_symbol_location->getLineNumber());
        $this->assertSame(26, $function_symbol_location->getColumn());

        $function_symbol_location = $this->codebase->getSymbolLocationByReference(new Reference(
            'somefile.php',
            '257-259',
            $range,
        ));

        $this->assertInstanceOf(CodeLocation::class, $function_symbol_location);
        $this->assertSame(11, $function_symbol_location->getLineNumber());
        $this->assertSame(25, $function_symbol_location->getColumn());
    }

    public function testEveryKindOfClassLikeAndItsMembersAreFound(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                interface I {}
                trait T {}
                enum E: string {
                    case One = "one";
                }
                enum Pure {
                    case One;
                }
                abstract class A {
                    const C = Other::D . "x";
                    /** @var int */
                    public $p = 0;
                }
                class_alias(A::class, "B\Old");
                class Other { const D = "d"; }
                const NAMESPACED = 5;',
        );

        // the file is not analyzed: its constants have no type yet
        $this->codebase->scanFiles();

        $range = new Range(new Position(1, 1), new Position(1, 1));

        foreach ([
            'B\I' => ['interface B\I', 'B\I', 4],
            'B\T' => ['trait B\T', 'B\T', 5],
            'B\E' => ['enum B\E', 'B\E', 6],
            'B\E::One' => ["case One = 'one';", 'B\E::One', 7],
            'B\Pure::One' => ['case One;', 'B\Pure::One', 10],
            'B\A' => ['abstract class B\A', 'B\A', 12],
            'B\A::C' => ['public const C', 'B\A::C', 13],
            'B\Old' => ['abstract class B\A', 'B\A', 12],
            'B\Old::C' => ['public const C', 'B\Old::C', 13],
            'B\Old::$p' => ['public int $p', 'B\Old::$p', 15],
            'B\NAMESPACED' => ['const B\NAMESPACED 5', 'B\NAMESPACED', null],
        ] as $symbol => [$code, $title, $line]) {
            $reference = new Reference('somefile.php', $symbol, $range);

            $information = $this->codebase->getMarkupContentForSymbolByReference($reference);
            $this->assertInstanceOf(PHPMarkdownContent::class, $information, $symbol);
            $this->assertSame($code, $information->code);
            $this->assertSame($title, $information->title);
            $this->assertSame(
                $line,
                $this->codebase->getSymbolLocationByReference($reference)?->getLineNumber(),
                $symbol,
            );
        }

        foreach ([
            'B\A::NOPE',
            'B\Nope::NOPE',
            'B\A::$nope',
            'B\Nope::$nope',
            'B\A::nope()',
            'B\Nope::nope()',
        ] as $symbol) {
            $reference = new Reference('somefile.php', $symbol, $range);
            $this->assertNull($this->codebase->getMarkupContentForSymbolByReference($reference), $symbol);
            $this->assertNull($this->codebase->getSymbolLocationByReference($reference), $symbol);
        }
    }

    public function testSignatureOfABuiltinFunctionHasItsName(): void
    {
        $this->addFile('somefile.php', '<?php');
        $this->codebase->scanFiles();

        foreach ([null, 'somefile.php'] as $file_path) {
            $this->assertSame(
                'ctype_digit(int|string $text)',
                $this->codebase->getSignatureInformation('ctype_digit', $file_path)?->label,
            );
            $this->assertNull($this->codebase->getSignatureInformation('not_a_function', $file_path));
        }
    }

    public function testSymbolLookupOfBuiltinFunctionInUnanalyzedFile(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                ctype_digit("1");',
        );

        // the file is not analyzed in this process, e.g. because its results are cached
        $this->codebase->scanFiles();

        $information = $this->codebase->getMarkupContentForSymbolByReference(
            new Reference(
                'somefile.php',
                'ctype_digit()',
                new Range(new Position(1, 16), new Position(1, 27)),
            ),
        );
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame('ctype_digit', $information->title);
        $this->assertStringContainsString('function ctype_digit(', $information->code);
    }

    public function testSymbolLookupOfCallMapFunctionNotLoaded(): void
    {
        // a function only known from the callmap, e.g. of an extension not loaded in the Psalm process
        $call_map_property = new ReflectionProperty(InternalCallMapHandler::class, 'call_map');
        $call_map = InternalCallMapHandler::getCallMap();
        $call_map_property->setValue(
            null,
            $call_map + ['psalm_not_loaded_function' => ['bool', 'value' => 'string', 'flags=' => 'int']],
        );

        try {
            $this->addFile(
                'somefile.php',
                '<?php
                    psalm_not_loaded_function("1");',
            );

            $this->codebase->scanFiles();
            $this->analyzeFile('somefile.php', new Context());

            $information = $this->codebase->getMarkupContentForSymbolByReference(
                new Reference(
                    'somefile.php',
                    'psalm_not_loaded_function()',
                    new Range(new Position(1, 20), new Position(1, 45)),
                ),
            );
        } finally {
            $call_map_property->setValue(null, $call_map);
        }

        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame('psalm_not_loaded_function', $information->title);
        $this->assertSame(
            "function psalm_not_loaded_function(\n    string \$value,\n    int \$flags\n): bool",
            $information->code,
        );
    }

    public function testSymbolLookupOfFunctionFromIncludedFile(): void
    {
        $included_file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'included.php';
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';

        $this->addFile(
            $included_file_path,
            '<?php
                namespace B;

                /**
                 * Some description
                 */
                function bar(int $a) : int {
                    return $a;
                }',
        );
        $this->addFile(
            $file_path,
            '<?php
                namespace B;

                require_once __DIR__ . "/included.php";

                bar(1);',
        );

        $this->codebase->scanFiles();
        $this->analyzeFile($file_path, new Context());

        $reference = new Reference(
            $file_path,
            'B\bar()',
            new Range(new Position(5, 16), new Position(5, 19)),
        );

        $information = $this->codebase->getMarkupContentForSymbolByReference($reference);
        $this->assertInstanceOf(PHPMarkdownContent::class, $information);
        $this->assertSame("function B\bar(\n    int \$a\n): int", $information->code);
        $this->assertSame('b\bar', $information->title);
        $this->assertSame('Some description', $information->description);

        $location = $this->codebase->getSymbolLocationByReference($reference);
        $this->assertInstanceOf(CodeLocation::class, $location);
        $this->assertSame($included_file_path, $location->file_path);
        $this->assertSame(7, $location->getLineNumber());

        $signature_information = $this->codebase->getSignatureInformation('B\bar', $file_path);
        $this->assertInstanceOf(SignatureInformation::class, $signature_information);
        $this->assertNotNull($signature_information->parameters);
        $this->assertCount(1, $signature_information->parameters);
    }

    public function testSymbolLookupAfterAlteration(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                class A {
                    /** @var int|null */
                    protected $a;

                    public function foo() : voi {
                        $a = 1;
                        $b = $this->a;
                        $c = $b;

                        echo $a;
                    }

                    public function bar() : void {
                        $a = 2;
                        echo $a;
                    }
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $this->codebase->addTemporaryFileChanges(
            'somefile.php',
            '<?php
                namespace B;

                class A {
                    /** @var int|null */
                    protected $a;

                    public function foo() : void {
                        $a = 1;
                        $b = $this->a;
                        $c = $b;

                        echo $a;
                    }

                    public function bar() : void {
                        $a = 2;
                        echo $a;
                    }
                }',
        );

        $this->codebase->reloadFiles($this->project_analyzer, ['somefile.php']);

        $this->codebase->analyzer->analyzeFiles($this->project_analyzer, 1, false);

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(10, 30));

        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('245-246:int|null', $reference->symbol);

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(12, 30));

        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('213-214:1', $reference->symbol);

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(17, 30));

        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('425-426:2', $reference->symbol);
    }

    public function testGetSymbolPositionMissingArg(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                class A {
                    public function foo(int $i) : string {
                        return "hello";
                    }

                    public function bar() : void {
                        $this->foo();
                    }
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(9, 33));

        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('B\A::foo()', $reference->symbol);
    }

    public function testGetSymbolPositionInConditionalType(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {}

                /**
                 * @template T
                 * @param T $x
                 * @return (T is Foo ? int : string)
                 */
                function f($x) {
                    return $x instanceof Foo ? 1 : "";
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        // the first and the last character of `Foo`
        foreach ([33, 35] as $column) {
            $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(6, $column));
            $this->assertInstanceOf(Reference::class, $reference);
            $this->assertSame('Foo', $reference->symbol);
        }
    }

    public function testGetSymbolPositionGlobalVariable(): void
    {
        $this->codebase->reportUnusedVariables();
        $config = $this->codebase->config;
        $config->throw_exception = false;
        $config->globals['$my_global'] = 'string';

        $this->addFile(
            'somefile.php',
            '<?php
                function foo() : void {
                    global $my_global;
                    echo $my_global;
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(2, 31));
        $this->assertInstanceOf(Reference::class, $reference);
        $this->assertSame('$my_global', $reference->symbol);

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(3, 28));
        $this->assertInstanceOf(Reference::class, $reference);
        $this->assertSame('73-82:string', $reference->symbol);
    }

    public function testGetSymbolPositionOfEveryReadOfASuperglobal(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                echo count($_GET);
                echo count($_GET);',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        foreach ([1, 2] as $line) {
            $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position($line, 29));
            $this->assertInstanceOf(Reference::class, $reference);
            $this->assertSame('$_GET', $reference->symbol);
        }
    }

    public function testGetSymbolPositionOfAVariableAfterExtract(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @param array<string, mixed> $vars */
                function f(array $vars): int {
                    extract($vars);
                    $a = 1;
                    return $a;
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $this->assertInstanceOf(
            Reference::class,
            $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(5, 28)),
        );
    }

    public function testGetSymbolPositionNullableArg(): void
    {
        $config =  $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;
                class AClass {
                }
                function B( ?AClass $class ) {
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference =  $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(4, 33));
        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('B\AClass', $reference->symbol);
    }

    public function testGetSymbolPositionStaticReturnType(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;
                class AClass {
                    public function make(): static {
                        return $this;
                    }
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(3, 47));
        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('B\AClass', $reference->symbol);
    }

    public function testGetSymbolPositionStaticCall(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;
                class AClass {
                    public static function make(): void {}

                    public function run(): void {
                        static::make();
                    }
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(6, 27));
        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('B\AClass', $reference->symbol);
    }

    public function testGetSymbolPositionOfAClassWhoseStaticCallResultHasAConstantFetched(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;
                class Product {
                    const C = 1;
                }
                class Factory {
                    public static function make(): Product {
                        return new Product();
                    }
                }
                echo Factory::make()::C;',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(10, 22));
        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('B\Factory', $reference->symbol);
    }

    public function testGetSymbolPositionMethodWrongReturnType(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;
                class AClass {
                    /**
                     * @return Some
                     */
                    protected function get_command() : AClass {
                    }
                }
                ',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(6, 60));
        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('B\AClass', $reference->symbol);
    }

    public function testGetSymbolPositionUseStatement(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;
                use StreamWrapper;
                ',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(2, 25));
        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('StreamWrapper', $reference->symbol);
        $this->assertSame(20, $reference->range->start->character);
        $this->assertSame(33, $reference->range->end->character);
    }

    public function testGetSymbolPositionGroupUseStatement(): void
    {
        $this->addFile(
            'somefile.php',
            <<<'PHP'
                <?php
                namespace A {
                    final class Foo {}
                    final class Bar {}
                }
                namespace B {
                    use A\{Foo, Bar as Baz};
                }
                PHP,
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        foreach ([[12, 'A\Foo', 11, 14], [17, 'A\Bar', 16, 26], [23, 'A\Bar', 16, 26]] as [$character, $symbol, $start, $end]) {
            $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(6, $character));

            $this->assertInstanceOf(Reference::class, $reference);
            $this->assertSame($symbol, $reference->symbol);
            $this->assertSame($start, $reference->range->start->character);
            $this->assertSame($end, $reference->range->end->character);
        }
    }

    public function testGetSymbolPositionRange(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                function foo() : string {
                }

                $active_symbol = foo();',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        // This is focusing the $active_symbol variable, the LSP Range that is
        // returned should also point to the same variable (that's where hover popovers will show)
        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(6, 26));

        $this->assertInstanceOf(Reference::class, $reference);
        $this->assertSame(16, $reference->range->start->character);
        $this->assertSame(30, $reference->range->end->character);
    }

    public function testGetTypeInDocblock(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                class A {
                    /** @var \Exception|null */
                    public $prop;
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference = $this->codebase->getReferenceAtPositionAsReference('somefile.php', new Position(4, 35));

        $this->assertInstanceOf(Reference::class, $reference);

        $this->assertSame('Exception', $reference->symbol);
    }

    /**
     * @return array<int, array{0: Position, 1: ?string, 2: ?int, 3: ?int}>
     * @psalm-pure
     */
    public static function providerGetSignatureHelp(): array
    {
        return [
            [new Position(5, 34), null, null, null],
            [new Position(5, 35), 'B\A::foo', 0, 2],
            [new Position(5, 36), null, null, null],
            [new Position(6, 34), null, null, null],
            [new Position(6, 35), 'B\A::foo', 0, 2],
            [new Position(6, 40), 'B\A::foo', 0, 2],
            [new Position(6, 41), 'B\A::foo', 1, 2],
            [new Position(6, 47), 'B\A::foo', 1, 2],
            [new Position(6, 48), null, null, null],
            [new Position(7, 40), 'B\A::foo', 0, 2],
            [new Position(7, 41), 'B\A::foo', 1, 2],
            [new Position(7, 42), 'B\A::foo', 1, 2],
            [new Position(8, 40), 'B\A::foo', 0, 2],
            [new Position(8, 46), 'B\A::bar', 0, 1],
            [new Position(8, 47), 'B\A::foo', 0, 2],
            [new Position(10, 40), 'B\A::staticfoo', 0, 1],
            // [new Position(12, 28), 'B\foo', 0, 1],
            [new Position(14, 30), 'B\A::__construct', 0, 0],
            [new Position(16, 31), 'strlen', 0, 1],
        ];
    }

    #[DataProvider('providerGetSignatureHelp')]
    public function testGetSignatureHelp(
        Position $position,
        ?string $expected_symbol,
        ?int $expected_argument_number,
        ?int $expected_param_count,
    ): void {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
                namespace B;

                class A {
                    public function foo(string $a, array $b) {
                        $this->foo();
                        $this->foo("Foo", "Bar");
                        $this->foo("Foo", );
                        $this->foo($this->bar());

                        self::staticFoo();

                        foo();

                        new A();

                        strlen();
                    }

                    public function bar(string $a) {}

                    public static function staticFoo(string $a) {}

                    public function __construct() {}
                }

                function foo(string $a) {
                }',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference_location = $this->codebase->getFunctionArgumentAtPosition('somefile.php', $position);

        if ($expected_symbol !== null) {
            $this->assertNotNull($reference_location);
            [$symbol, $argument_number] = $reference_location;
            $this->assertSame($expected_symbol, $symbol);
            $this->assertSame($expected_argument_number, $argument_number);

            $symbol_information = $this->codebase->getSignatureInformation($reference_location[0]);

            if ($expected_param_count === null) {
                $this->assertNull($symbol_information);
            } else {
                $this->assertInstanceOf(SignatureInformation::class, $symbol_information);
                $this->assertNotNull($symbol_information->parameters);
                $this->assertCount($expected_param_count, $symbol_information->parameters);
            }
        } else {
            $this->assertNull($reference_location);
        }
    }

    public function testGetSignatureHelpIncludesParamDescription(): void
    {
        $config = $this->codebase->config;
        $config->throw_exception = false;

        $this->addFile(
            'somefile.php',
            '<?php
            namespace B;
                /**
                 * @param string $a The first param, a.
                 */
                function foo(string $a) {
                }
                foo();',
        );

        $this->codebase->file_provider->openFile('somefile.php');
        $this->codebase->scanFiles();
        $this->analyzeFile('somefile.php', new Context());

        $reference_location = $this->codebase->getFunctionArgumentAtPosition('somefile.php', new Position(7, 20));
        $this->assertNotNull($reference_location);
        $symbol_information = $this->codebase->getSignatureInformation($reference_location[0], 'somefile.php');
        $this->assertInstanceOf(SignatureInformation::class, $symbol_information);
        $this->assertNotNull($symbol_information->parameters);
        $this->assertEquals('The first param, a.', $symbol_information->parameters[0]->documentation);
    }
}
