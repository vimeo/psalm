<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use PhpParser\Comment\Doc;
use PhpParser\Node\Scalar\String_;
use Psalm\CodeLocation;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\PhpVisitor\Reflector\FunctionLikeDocblockParser;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\Internal\Scanner\TemplateTag;
use Psalm\Issue\InvalidDocblock;
use Psalm\Issue\MissingDocblockType;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;

use function array_column;
use function array_map;

final class FunctionLikeDocblockParserTest extends BaseTestCase
{
    public string $test_cased_function_id = 'hello_world';

    public CodeLocation $test_code_location;

    #[Override]
    public function setUp(): void
    {
        RuntimeCaches::clearAll();

        $file_provider = new FakeFileProvider();

        $providers = new Providers(
            $file_provider,
            new FakeParserCacheProvider(),
        );

        $test_config = new TestConfig();

        $project_analyzer = new ProjectAnalyzer(
            $test_config,
            $providers,
        );

        $file_analyzer = new FileAnalyzer($project_analyzer, 'none/none.php', 'none.php');

        $stmt = new String_('randomString');
        $this->test_code_location = new CodeLocation($file_analyzer, $stmt);
    }

    public function testDocblockDescription(): void
    {
        $doc = '/**
 * Some Description
 *
 * @param string $bli
 * @param int $bla
 *
 * @throws \Exception
 *
 * @return bool
 */
';
        $php_parser_doc = new Doc($doc);
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            $php_parser_doc,
            $this->test_code_location,
            $this->test_cased_function_id,
        );

        $this->assertSame('Some Description', $function_docblock->description);
    }

    public function testDocblockParamDescription(): void
    {
        $doc = '/**
 * Some Description
 *
 * @param string $bli The BLI tag to iterate over.
 * @param int $bla    The blah tags
 *                    that has a very long multiline description.
 *
 * @throws \Exception
 *
 * @return bool
 */
';
        $php_parser_doc = new Doc($doc);
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            $php_parser_doc,
            $this->test_code_location,
            $this->test_cased_function_id,
        );

        $this->assertTrue(isset($function_docblock->params[0]['description']));
        $this->assertSame('The BLI tag to iterate over.', $function_docblock->params[0]['description']);

        $this->assertTrue(isset($function_docblock->params[1]['description']));
        $this->assertSame('The blah tags that has a very long multiline description.', $function_docblock->params[1]['description']);
    }

    public function testDocblockParamDescriptionAfterSpacedUnion(): void
    {
        $doc = '/**
 * @param string  |  null $bli The BLI | or not.
 * @param string & $out The out.
 * @param string &
 *     $next The next.
 * @return string |null The result.
 */
';
        $php_parser_doc = new Doc($doc);
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            $php_parser_doc,
            $this->test_code_location,
            $this->test_cased_function_id,
        );

        $this->assertSame('string | null', $function_docblock->params[0]['type'] ?? null);
        $this->assertSame('The BLI | or not.', $function_docblock->params[0]['description'] ?? null);
        $this->assertSame('$out', $function_docblock->params[1]['name'] ?? null);
        $this->assertSame('The out.', $function_docblock->params[1]['description'] ?? null);
        $this->assertSame('$next', $function_docblock->params[2]['name'] ?? null);
        $this->assertSame('The next.', $function_docblock->params[2]['description'] ?? null);
        $this->assertSame('string |null', $function_docblock->return_type);
        $this->assertSame('The result.', $function_docblock->return_type_description);
    }

    public function testDocblockParamDescriptionInAClass(): void
    {
        $doc = '/**
     * @param array{
     *     a: int, // the first
     *     b: string
     * } $shape The shape
     *            of the row.
     */';
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            new Doc($doc),
            $this->test_code_location,
            $this->test_cased_function_id,
        );

        $this->assertSame('The shape of the row.', $function_docblock->params[0]['description'] ?? null);
    }

    /**
     * @param class-string $issue_class
     * @param non-empty-string $message
     */
    #[DataProvider('providerMalformedTag')]
    public function testMalformedTagLeavesTheOtherTags(string $tag, string $issue_class, string $message): void
    {
        $doc = '/**
 * ' . $tag . '
 * @param list<int> $a
 * @return list<string>
 * @throws \Exception
 * @psalm-assert int $b
 */';
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            new Doc($doc),
            $this->test_code_location,
            $this->test_cased_function_id,
        );

        $this->assertCount(1, $function_docblock->docblock_issues);
        $this->assertInstanceOf($issue_class, $function_docblock->docblock_issues[0]);
        $this->assertStringStartsWith($message, $function_docblock->docblock_issues[0]->message);
        $this->assertStringEndsWith(' in docblock for hello_world', $function_docblock->docblock_issues[0]->message);

        $this->assertSame(['$a'], array_column($function_docblock->params, 'name'));
        $this->assertSame('list<string>', $function_docblock->return_type);
        $this->assertSame(['\Exception'], array_column($function_docblock->throws, 0));
        $this->assertSame([['type' => 'int', 'param_name' => 'b']], $function_docblock->assertions);
    }

    /**
     * @return iterable<string, array{string, class-string, non-empty-string}>
     * @psalm-pure
     */
    public static function providerMalformedTag(): iterable
    {
        yield 'paramWithoutType' => ["@param\n *     \$p", MissingDocblockType::class, 'Misplaced variable'];
        yield 'paramWithUnclosedBracket' => ['@param array<int]> $p', InvalidDocblock::class, 'Invalid string'];
        yield 'paramOut' => ['@param-out array<int]> $p', InvalidDocblock::class, 'Invalid string'];
        yield 'paramClosureThis' => ['@param-closure-this array<int]> $p', InvalidDocblock::class, 'Invalid string'];
        yield 'global' => ['@global array<int]> $p', InvalidDocblock::class, 'Invalid string'];
        yield 'selfOut' => ['@psalm-self-out self<int]>', InvalidDocblock::class, 'Invalid string'];
        yield 'ifThisIs' => ['@psalm-if-this-is self<int]>', InvalidDocblock::class, 'Invalid string'];
        yield 'throws' => ['@throws', MissingDocblockType::class, 'Unexpectedly empty @throws'];
        yield 'assert' => ['@psalm-assert int', MissingDocblockType::class, 'Misplaced variable'];
        yield 'assertIfTrue' => ['@psalm-assert-if-true int', MissingDocblockType::class, 'Misplaced variable'];
        yield 'taintSink' => ['@psalm-taint-sink (int]) $p', InvalidDocblock::class, 'Invalid string'];
        yield 'taintSource' => ['@psalm-taint-source (int])', InvalidDocblock::class, 'Invalid string'];
        yield 'taintEscape' => ['@psalm-taint-escape (int])', InvalidDocblock::class, 'Invalid string'];
        yield 'internal' => ['@psalm-internal', InvalidDocblock::class, 'psalm-internal annotation used without'];
        yield 'namedArguments' => [
            "@no-named-arguments\n * @arguments-by-name",
            InvalidDocblock::class,
            '@no-named-arguments and @arguments-by-name cannot be used together',
        ];
    }

    public function testMalformedReturnLeavesTheOtherTags(): void
    {
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            new Doc('/**
 * @param list<int> $a
 * @return $a
 */'),
            $this->test_code_location,
            $this->test_cased_function_id,
        );

        $this->assertCount(1, $function_docblock->docblock_issues);
        $this->assertInstanceOf(MissingDocblockType::class, $function_docblock->docblock_issues[0]);
        $this->assertNull($function_docblock->return_type);
        $this->assertSame(['$a'], array_column($function_docblock->params, 'name'));
    }

    public function testPreferPsalmPrefixedAnnotationsOverPhpstanOnes(): void
    {
        $doc = '/**
 * @psalm-template T of string
 * @phpstan-template T of int
 */
';
        $php_parser_doc = new Doc($doc);
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            $php_parser_doc,
            $this->test_code_location,
            $this->test_cased_function_id,
        );
        $this->assertSame([['T', 'string', null, 0]], self::getTemplates($function_docblock->templates));
    }

    public function testTemplateDefaults(): void
    {
        $doc = <<<'DOC'
            /**
             * @psalm-template T of string = 'a'
             * @phpstan-template T = int
             * @template U of callable(int=): void = callable(int=): void
             * @template V
             * @template W of 'b\'=c'
             * @template X of "d\"=e" = "d\"=e"
             * @template Y of int =
             */
            DOC;
        $php_parser_doc = new Doc($doc, 20);
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            $php_parser_doc,
            $this->test_code_location,
            $this->test_cased_function_id,
        );
        $this->assertSame(
            [
                ['T', 'string', '\'a\'', 21],
                ['U', 'callable(int=): void', 'callable(int=): void', 23],
                ['V', null, null, 24],
                ['W', '\'b\\\'=c\'', null, 25],
                ['X', '"d\\"=e"', '"d\\"=e"', 26],
                ['Y', 'int', '', 27],
            ],
            self::getTemplates($function_docblock->templates),
        );
    }

    public function testTemplateBoundAndDefaultKeepTheSpacesOfAQuotedLiteral(): void
    {
        $doc = <<<'DOC'
            /**
             * @template T of 'a  b'|'c' = 'a  b'
             */
            DOC;
        $php_parser_doc = new Doc($doc, 20);
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            $php_parser_doc,
            $this->test_code_location,
            $this->test_cased_function_id,
        );
        $this->assertSame(
            [['T', '\'a  b\'|\'c\'', '\'a  b\'', 21]],
            self::getTemplates($function_docblock->templates),
        );
    }

    /**
     * @param list<TemplateTag> $templates
     * @return list<array{string, ?string, ?string, int}> the name, upper bound, default and line of each
     * @psalm-pure
     */
    private static function getTemplates(array $templates): array
    {
        return array_map(
            static fn(TemplateTag $template): array
                => [$template->name, $template->upper_bound, $template->default, $template->line_number],
            $templates,
        );
    }

    public function testReturnsUnexpectedTags(): void
    {
        $doc = '/**
 * @psalm-import-type abcd
 * @var int $p
 * @psalm-consistent-constructor
 */
';
        $php_parser_doc = new Doc($doc, 0);
        $function_docblock = FunctionLikeDocblockParser::parse(
            ProjectAnalyzer::getInstance()->getCodebase(),
            $php_parser_doc,
            $this->test_code_location,
            $this->test_cased_function_id,
        );
        $this->assertEquals(
            [
                'psalm-import-type' => ['lines' => [1]],
                'var' => ['lines' => [2], 'suggested_replacement' => 'param'],
                'psalm-consistent-constructor' => [
                    'lines' => [3],
                    'suggested_replacement' => 'psalm-consistent-constructor on a class level',
                ],
            ],
            $function_docblock->unexpected_tags,
        );
    }
}
