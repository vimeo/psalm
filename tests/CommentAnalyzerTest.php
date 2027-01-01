<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use PhpParser\Comment\Doc;
use Psalm\Aliases;
use Psalm\Codebase;
use Psalm\Exception\DocblockParseException;
use Psalm\Exception\TypeParseTreeException;
use Psalm\Internal\Analyzer\CommentAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\Internal\Scanner\FileScanner;
use Psalm\Internal\Scanner\VarDocblockComment;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;

use function array_map;
use function array_values;

final class CommentAnalyzerTest extends BaseTestCase
{
    private Codebase $codebase;

    #[Override]
    public function setUp(): void
    {
        RuntimeCaches::clearAll();

        $file_provider = new FakeFileProvider();
        $this->codebase = (new ProjectAnalyzer(
            new TestConfig(),
            new Providers(
                $file_provider,
                new FakeParserCacheProvider(),
            ),
        ))->getCodebase();
    }

    public function testDocblockVarDescription(): void
    {
        $doc = '/**
 * @var string Some Description
 */
';
        $php_parser_doc = new Doc($doc);
        $comment_docblock = CommentAnalyzer::getTypeFromComment($this->codebase, $php_parser_doc, new FileScanner('somefile.php', 'somefile.php', false), new Aliases);
        $this->assertSame('Some Description', $comment_docblock[0]->description);
    }

    public function testDocblockVarDescriptionWithVarId(): void
    {
        $doc = '/**
 * @var string $foo Some Description
 */
';
        $php_parser_doc = new Doc($doc);
        $comment_docblock = CommentAnalyzer::getTypeFromComment($this->codebase, $php_parser_doc, new FileScanner('somefile.php', 'somefile.php', false), new Aliases);
        $this->assertSame('Some Description', $comment_docblock[0]->description);
    }

    public function testDocblockVarDescriptionMultiline(): void
    {
        $doc = '/**
 * @var string $foo Some Description
 *                  with a long description.
 */
';
        $php_parser_doc = new Doc($doc);
        $comment_docblock = CommentAnalyzer::getTypeFromComment($this->codebase, $php_parser_doc, new FileScanner('somefile.php', 'somefile.php', false), new Aliases);
        $this->assertSame('Some Description with a long description.', $comment_docblock[0]->description);
    }

    public function testDocblockVarDescriptionMultilineInAClass(): void
    {
        $doc = '/**
     * @var string Some Description
     *             with a long description.
     */';
        $comment_docblock = CommentAnalyzer::getTypeFromComment($this->codebase, new Doc($doc), new FileScanner('somefile.php', 'somefile.php', false), new Aliases);
        $this->assertSame('Some Description with a long description.', $comment_docblock[0]->description);
    }

    public function testDocblockDescription(): void
    {
        $doc = '/**
 * Some Description
 *
 * @var string
 */
';
        $php_parser_doc = new Doc($doc);
        $comment_docblock = CommentAnalyzer::getTypeFromComment($this->codebase, $php_parser_doc, new FileScanner('somefile.php', 'somefile.php', false), new Aliases);
        $this->assertSame('Some Description', $comment_docblock[0]->description);
    }

    public function testDocblockDescriptionWithVarDescription(): void
    {
        $doc = '/**
 * Some Description
 *
 * @var string Use a string
 */
';
        $php_parser_doc = new Doc($doc);
        $comment_docblock = CommentAnalyzer::getTypeFromComment($this->codebase, $php_parser_doc, new FileScanner('somefile.php', 'somefile.php', false), new Aliases);
        $this->assertSame('Use a string', $comment_docblock[0]->description);
    }

    public function testDocblockVarDescriptionAfterSpacedUnion(): void
    {
        $doc = '/**
 * @var string  |  null $foo Some Description
 */
';
        $php_parser_doc = new Doc($doc);
        $comment_docblock = CommentAnalyzer::getTypeFromComment($this->codebase, $php_parser_doc, new FileScanner('somefile.php', 'somefile.php', false), new Aliases);
        $this->assertSame('null|string', $comment_docblock[0]->type?->getId());
        $this->assertSame('$foo', $comment_docblock[0]->var_id);
        $this->assertSame('Some Description', $comment_docblock[0]->description);
    }

    #[DataProvider('providerInvalidDocblockVarType')]
    public function testInvalidDocblockVarTypeKeepsTheParseError(string $type): void
    {
        $doc = '/**
 * @var ' . $type . ' $foo
 */
';
        $php_parser_doc = new Doc($doc);

        try {
            CommentAnalyzer::getTypeFromComment($this->codebase, $php_parser_doc, new FileScanner('somefile.php', 'somefile.php', false), new Aliases);
            $this->fail('Expected a DocblockParseException');
        } catch (DocblockParseException $e) {
            $this->assertInstanceOf(TypeParseTreeException::class, $e->getPrevious());
        }
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string}>
     */
    public static function providerInvalidDocblockVarType(): iterable
    {
        yield 'tokenizer' => ['int|\\'];
        yield 'parser' => ['array<string'];
    }

    /**
     * @param list<string> $expected_types
     */
    #[DataProvider('providerMalformedTag')]
    public function testMalformedTagKeepsTheOthers(string $malformed_tag, array $expected_types): void
    {
        $errors = [];
        $var_comments = CommentAnalyzer::getTypeFromComment(
            $this->codebase,
            new Doc("/**
 * $malformed_tag
 * @deprecated
 * @readonly
 * @psalm-allow-private-mutation
 * @psalm-suppress InvalidReturnType
 * @var int \$a
 */"),
            new FileScanner('somefile.php', 'somefile.php', false),
            new Aliases,
            on_error: static function (DocblockParseException $e) use (&$errors): void {
                $errors[] = $e->getMessage();
            },
        );

        $this->assertCount(1, $errors);
        $this->assertSame(
            $expected_types,
            array_map(static fn(VarDocblockComment $c): ?string => $c->type?->getId(), $var_comments),
        );
        $this->assertTrue($var_comments[0]->deprecated);
        $this->assertTrue($var_comments[0]->readonly);
        $this->assertTrue($var_comments[0]->allow_private_mutation);
        $this->assertSame(['InvalidReturnType'], array_values($var_comments[0]->suppressed_issues));
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerMalformedTag(): iterable
    {
        yield 'unclosedBracket' => ['@var array<int]> $b', ['int']];
        yield 'invalidType' => ['@var array<string $b', ['int']];
        yield 'missingType' => ['@var $b', ['int']];
        yield 'unknownTag' => ['@psalm-foo', ['int']];
        yield 'emptyTaintEscape' => ['@psalm-taint-escape', ['int']];
        yield 'emptyInternal' => ['@psalm-internal', ['int']];
    }

    #[DataProvider('providerVarName')]
    public function testVarName(string $tag, string $expected_type, ?string $expected_name): void
    {
        $var_comments = CommentAnalyzer::getTypeFromComment(
            $this->codebase,
            new Doc('/** ' . $tag . ' */'),
            new FileScanner('somefile.php', 'somefile.php', false),
            new Aliases,
        );

        $this->assertSame($expected_type, $var_comments[0]->type?->getId());
        $this->assertSame($expected_name, $var_comments[0]->var_id);
    }

    /**
     * @psalm-pure
     * @return iterable<string, array{string, string, ?string}>
     */
    public static function providerVarName(): iterable
    {
        yield 'semicolon' => ['@var int $a;', 'int', '$a'];
        yield 'comma' => ['@var int $a, the count', 'int', '$a'];
        yield 'property' => ['@var int $this->a', 'int', '$this->a'];
        yield 'none' => ['@var int', 'int', null];
        yield 'zero' => ['@var 0 $a', '0', '$a'];
    }

    /**
     * @param non-empty-list<string> $expected
     */
    #[DataProvider('providerSplitDocLine')]
    public function testSplitDocLine(string $doc_line, array $expected): void
    {
        $this->assertSame($expected, CommentAnalyzer::splitDocLine($doc_line));

        // the type splits into itself again, as the `@method` parser splits the parts it joins back
        $this->assertSame([$expected[0]], CommentAnalyzer::splitDocLine($expected[0]));
    }

    /**
     * @return iterable<array-key, array{doc_line: string, expected: non-empty-list<string>}>
     * @psalm-pure
     */
    public static function providerSplitDocLine(): iterable
    {
        return [
            'typeWithVar' => [
                'doc_line' =>
                    'TArray $array',
                'expected' => [
                    'TArray',
                    '$array',
                ],
            ],
            'arrayShape' => [
                'doc_line' =>
                    'array{
                     *     a: int,
                     *     b: string,
                     * }',
                'expected' => [
                    'array{
                     *     a: int,
                     *     b: string,
                     * }',
                ],
            ],
            'arrayShapeWithSpace' => [
                'doc_line' =>
                    'array {
                     *     a: int,
                     *     b: string,
                     * }',
                'expected' => [
                    'array {
                     *     a: int,
                     *     b: string,
                     * }',
                ],
            ],
            'arrayShapeWithComments' => [
                'doc_line' =>
                    'array { // Comment
                     *     // Comment
                     *     a: int, // Comment
                     *     // Comment
                     *     b: string, // Comment
                     *     // Comment
                     * }',
                'expected' => [
                    "array {
                     *
                     *     a: int,
                     *
                     *     b: string,
                     *
                     * }",
                ],
            ],
            'arrayShapeWithSlashesInKeys' => [
                'doc_line' =>
                    <<<EOT
                    array {
                    *     // Single quote keys
                    *     array {
                    *         'single_quote_key//1': int, // Comment with ' in it
                    *         'single_quote_key//2': int, // Comment with ' in it
                    *         'single_quote_key\'//\'3': int, // Comment with ' in it
                    *         'single_quote_key"//"4': int, // Comment with ' in it
                    *     },
                    *     // Double quote keys
                    *     array {
                    *         "double_quote_key//1": int, // Comment with " in it
                    *         "double_quote_key//2": int, // Comment with " in it
                    *         "double_quote_key\"//\"3": int, // Comment with " in it
                    *         "double_quote_key'//'4": int, // Comment with " in it
                    *     }
                    * }
                    EOT,
                'expected' => [
                    <<<EOT
                    array {
                    *
                    *     array {
                    *         'single_quote_key//1': int,
                    *         'single_quote_key//2': int,
                    *         'single_quote_key\'//\'3': int,
                    *         'single_quote_key"//"4': int,
                    *     },
                    *
                    *     array {
                    *         "double_quote_key//1": int,
                    *         "double_quote_key//2": int,
                    *         "double_quote_key\"//\"3": int,
                    *         "double_quote_key'//'4": int,
                    *     }
                    * }
                    EOT,
                ],
            ],
            'escapedCharactersInQuotes' => [
                'doc_line' => 'array{\'\\\\\': int, "\\"}": \'\\n\'} $x',
                'expected' => ['array{\'\\\\\': int, "\\"}": \'\\n\'}', '$x'],
            ],
            'unclosedQuote' => [
                'doc_line' => '\'a b\\\' c',
                'expected' => ['\'a b\\\' c'],
            ],
            'unclosedQuoteEndingWithABackslash' => [
                'doc_line' => 'int|"a b\\',
                'expected' => ['int|"a b\\'],
            ],
            'quoteAloneAtTheEnd' => [
                'doc_line' => 'int|"',
                'expected' => ['int|"'],
            ],
            'wordPressHashNotation' => [
                'doc_line' =>
                    'array {
                     *     Output of the process.
                     *',
                'expected' => [
                    'array',
                    '{',
                    'Output',
                    'of',
                    'the',
                    'process.',
                ],
            ],
            'wordPressHashNotationAfterGeneric' => [
                'doc_line' =>
                    'array<string, mixed> {
                     *     Arguments.
                     *',
                'expected' => [
                    'array<string, mixed>',
                    '{',
                    'Arguments.',
                ],
            ],
            'spacedShapeWithVariablesInCallablesAndConditionals' => [
                'doc_line' => 'array { a: ($flag is true ? int : string), cb: callable(int $x): void }',
                'expected' => ['array { a: ($flag is true ? int : string), cb: callable(int $x): void }'],
            ],
            'spacedShapeWithTagsAndVariablesInQuotedKeysAndComments' => [
                'doc_line' =>
                    'array {
                     *     \'user@host\': int,
                     *     "$var": string, // not @type
                     * }',
                'expected' => [
                    'array {
                     *     \'user@host\': int,
                     *     "$var": string,
                     * }',
                ],
            ],
            'func_num_args' => [
                'doc_line' =>
                    '(
                     *     func_num_args() is 1
                     *     ? array{dirname: string, basename: string, extension?: string, filename: string}
                     *     : string
                     * )',
                'expected' => [
                    '(
                     *     func_num_args() is 1
                     *     ? array{dirname: string, basename: string, extension?: string, filename: string}
                     *     : string
                     * )',
                ],
            ],
            'unionWithSpaceBeforePipe' => [
                'doc_line' => 'A |null $x',
                'expected' => ['A |null', '$x'],
            ],
            'unionWithSpacesAroundPipe' => [
                'doc_line' => 'A | null $x the x',
                'expected' => ['A | null', '$x', 'the', 'x'],
            ],
            'unionWithSpaceAfterPipe' => [
                'doc_line' => 'A|  null',
                'expected' => ['A|  null'],
            ],
            'unionWithRunsOfSpacesAroundPipe' => [
                'doc_line' => 'A  |  null get()',
                'expected' => ['A  |  null', 'get()'],
            ],
            'unionContinuedOnTheNextLine' => [
                'doc_line' => "A\n     *     |null \$x",
                'expected' => ["A\n     *     |null", '$x'],
            ],
            'unionWithPipeEndingTheLine' => [
                'doc_line' => "A|\n     *     null \$x",
                'expected' => ["A|\n     *     null", '$x'],
            ],
            'unionWithSpaceInCallableReturnType' => [
                'doc_line' => 'callable(): A |null $x',
                'expected' => ['callable(): A |null', '$x'],
            ],
            'intersectionWithSpaceBeforeAmpersand' => [
                'doc_line' => 'A &B',
                'expected' => ['A &B'],
            ],
            'intersectionWithSpacesAroundAmpersand' => [
                'doc_line' => 'A & B $x',
                'expected' => ['A & B', '$x'],
            ],
            'byReferenceParam' => [
                'doc_line' => 'A &$x',
                'expected' => ['A', '&$x'],
            ],
            'byReferenceVariadicParam' => [
                'doc_line' => 'A &...$x',
                'expected' => ['A', '&...$x'],
            ],
            'byReferenceParamWithSpaceAfterAmpersand' => [
                'doc_line' => 'A & $x',
                'expected' => ['A', '&$x'],
            ],
            'byReferenceVariadicParamWithSpaceAfterAmpersand' => [
                'doc_line' => 'A & ...$x',
                'expected' => ['A', '&...$x'],
            ],
            'byReferenceParamOnTheNextLine' => [
                'doc_line' => "A &\n     *     \$x",
                'expected' => ['A', '&$x'],
            ],
            'byReferenceParamWithAmpersandAfterType' => [
                'doc_line' => 'A& $x',
                'expected' => ['A&', '$x'],
            ],
            'pipeAfterTheTypeJoinsTheNextWord' => [
                'doc_line' => 'int | the count',
                'expected' => ['int | the', 'count'],
            ],
            'genericWithSpaceBeforeArguments' => [
                'doc_line' => 'Foo <int> $x',
                'expected' => ['Foo <int>', '$x'],
            ],
            'genericWithSpaceBeforeNestedArguments' => [
                'doc_line' => 'array <K, Foo <V>> the x',
                'expected' => ['array', '<K,', 'Foo', '<V>>', 'the', 'x'],
            ],
            'genericWithSpaceBeforeNestedArgumentsAndParameter' => [
                'doc_line' => 'array <K, Foo <V>> $x the x',
                'expected' => ['array <K, Foo <V>>', '$x', 'the', 'x'],
            ],
            'genericWithSpaceEndingTheLine' => [
                'doc_line' => 'array <string, B>',
                'expected' => ['array <string, B>'],
            ],
            'genericFollowedByUnion' => [
                'doc_line' => 'Foo <int> | null',
                'expected' => ['Foo <int> | null'],
            ],
            'genericFollowedByVariadicParameter' => [
                'doc_line' => 'Foo <int> ...$x',
                'expected' => ['Foo <int>', '...$x'],
            ],
            'genericFollowedByReferenceParameter' => [
                'doc_line' => 'Foo <int> &$x',
                'expected' => ['Foo <int>', '&$x'],
            ],
            'emptyBracketsWithSpace' => [
                'doc_line' => 'int [] $list',
                'expected' => ['int []', '$list'],
            ],
            'emptyBracketsWithSpaceInside' => [
                'doc_line' => 'int [ ]',
                'expected' => ['int [ ]'],
            ],
            'emptyBracketsFollowedByIntersection' => [
                'doc_line' => 'int [] & Countable',
                'expected' => ['int [] & Countable'],
            ],
            'repeatedEmptyBracketsWithSpace' => [
                'doc_line' => 'int [] [] $list the list',
                'expected' => ['int [] []', '$list', 'the', 'list'],
            ],
            'repeatedEmptyBracketsWithSpaceInside' => [
                'doc_line' => 'int [ ] [ ]',
                'expected' => ['int [ ] [ ]'],
            ],
            'repeatedEmptyBracketsWithSpaceAfterThis' => [
                'doc_line' => '$this [] []',
                'expected' => ['$this [] []'],
            ],
            'repeatedEmptyBracketsFollowedByUnion' => [
                'doc_line' => 'int [] [] |null',
                'expected' => ['int [] [] |null'],
            ],
            'genericWithSpaceFollowedByEmptyBrackets' => [
                'doc_line' => 'Foo <int> [] $x',
                'expected' => ['Foo <int> []', '$x'],
            ],
            'descriptionStartingWithGenericLikeArguments' => [
                'doc_line' => 'Foo <int> the foo',
                'expected' => ['Foo', '<int>', 'the', 'foo'],
            ],
            'descriptionStartingWithEmptyBrackets' => [
                'doc_line' => 'array [] if nothing was found',
                'expected' => ['array', '[]', 'if', 'nothing', 'was', 'found'],
            ],
            'descriptionStartingWithRepeatedEmptyBrackets' => [
                'doc_line' => 'array [] [] if nothing was found',
                'expected' => ['array', '[]', '[]', 'if', 'nothing', 'was', 'found'],
            ],
            'descriptionStartingWithHtmlTag' => [
                'doc_line' => 'string <b>bold</b>',
                'expected' => ['string', '<b>bold</b>'],
            ],
            'descriptionStartingWithHtmlTagAndVariable' => [
                'doc_line' => 'string <code>$value</code> as text',
                'expected' => ['string', '<code>$value</code>', 'as', 'text'],
            ],
            'descriptionStartingWithHtmlTagEndingTheLine' => [
                'doc_line' => "int <p>\n     * The code point.\n     * </p>",
                'expected' => ['int', '<p>', 'The', 'code', 'point.', '</p>'],
            ],
            'descriptionStartingWithUpperCaseHtmlTagEndingTheLine' => [
                'doc_line' => "int|null <P> \n     * The code point.</p>",
                'expected' => ['int|null', '<P>', 'The', 'code', 'point.</p>'],
            ],
            'descriptionStartingWithNestedHtmlTagEndingTheLine' => [
                'doc_line' => "Foo <b>\n     * <b>bold</b>\n     * </b>",
                'expected' => ['Foo', '<b>', '<b>bold</b>', '</b>'],
            ],
            'genericWithSpaceEndingTheLineBeforeHtmlTagOfTheSameName' => [
                'doc_line' => "Box <Code>\n     * Wraps a <code>Code</code> object.",
                'expected' => ['Box <Code>', 'Wraps', 'a', '<code>Code</code>', 'object.'],
            ],
            'genericWithSpaceEndingTheLineBeforeDescription' => [
                'doc_line' => "Foo <T>\n     * the <T> of </p>",
                'expected' => ['Foo <T>', 'the', '<T>', 'of', '</p>'],
            ],
            'genericWithSpaceBeforeParameterAndHtmlDescription' => [
                'doc_line' => 'Foo <b> $x <b>bold</b>',
                'expected' => ['Foo <b>', '$x', '<b>bold</b>'],
            ],
            'genericWithSpaceBeforeUnionAndHtmlDescription' => [
                'doc_line' => "Foo <b> | null\n     * <b>bold</b>",
                'expected' => ['Foo <b> | null', '<b>bold</b>'],
            ],
            'descriptionStartingWithLink' => [
                'doc_line' => 'string <https://example.org>',
                'expected' => ['string', '<https://example.org>'],
            ],
            'descriptionInBracketsAfterType' => [
                'doc_line' => 'int [optional] the count',
                'expected' => ['int', '[optional]', 'the', 'count'],
            ],
            'descriptionInUpperCaseBrackets' => [
                'doc_line' => 'int [MB] the size',
                'expected' => ['int', '[MB]', 'the', 'size'],
            ],
            'descriptionInBracketsAfterEmptyBrackets' => [
                'doc_line' => 'int [] [MB] the size',
                'expected' => ['int', '[]', '[MB]', 'the', 'size'],
            ],
            'descriptionInCapitalizedBrackets' => [
                'doc_line' => 'int [Optional]',
                'expected' => ['int', '[Optional]'],
            ],
            'descriptionInBracketsAfterVariable' => [
                'doc_line' => 'int $a [optional]',
                'expected' => ['int', '$a', '[optional]'],
            ],
            'descriptionStartingWithComparison' => [
                'doc_line' => 'int < 5 means low',
                'expected' => ['int', '<', '5', 'means', 'low'],
            ],
            'descriptionInParenthesesAfterCallable' => [
                'doc_line' => 'callable (PHP 8 only): converts the response',
                'expected' => ['callable', '(PHP', '8', 'only):', 'converts', 'the', 'response'],
            ],
            'descriptionInParenthesesAfterCallableWithoutReturnType' => [
                'doc_line' => 'callable (see the docs)',
                'expected' => ['callable', '(see', 'the', 'docs)'],
            ],
            'callableWithSpaceBeforeParameters' => [
                'doc_line' => 'callable (int):  void $cb',
                'expected' => ['callable (int):  void', '$cb'],
            ],
            'callableWithRunOfSpacesBeforeReturnType' => [
                'doc_line' => 'callable(int):  void $cb',
                'expected' => ['callable(int):  void', '$cb'],
            ],
            'callableWithSpaceBeforeNamedParameters' => [
                'doc_line' => 'Closure (array<int, string> $a, callable (int): void ...$f): void $cb',
                'expected' => ['Closure (array<int, string> $a, callable (int): void ...$f): void', '$cb'],
            ],
            'pureCallableWithSpaceBeforeParameters' => [
                'doc_line' => 'pure-Closure[pure] (int &$a, int=): void $cb',
                'expected' => ['pure-Closure[pure] (int &$a, int=): void', '$cb'],
            ],
            'nullableCallableWithSpaceBeforeParameters' => [
                'doc_line' => '?callable (int): void $cb',
                'expected' => ['?callable (int): void', '$cb'],
            ],
            'callableWithRunOfSpacesBeforeParameters' => [
                'doc_line' => 'callable  (int): void $cb',
                'expected' => ['callable  (int): void', '$cb'],
            ],
            'callableWithRunsOfSpacesAroundTheReturnColon' => [
                'doc_line' => 'callable (int)  :  void $cb',
                'expected' => ['callable (int)  :  void', '$cb'],
            ],
            'templatedClosureWithSpaceBeforeParameters' => [
                'doc_line' => 'Closure<T> (T): T $cb',
                'expected' => ['Closure<T> (T): T', '$cb'],
            ],
            'nullableWithSpace' => [
                'doc_line' => '?  int $x',
                'expected' => ['?  int', '$x'],
            ],
            'classConstantWithSpacesAroundDoubleColon' => [
                'doc_line' => 'Foo :: BAR|null $x the value',
                'expected' => ['Foo :: BAR|null', '$x', 'the', 'value'],
            ],
            'classConstantWildcardWithSpaceAfterDoubleColon' => [
                'doc_line' => 'Foo:: * $x',
                'expected' => ['Foo:: *', '$x'],
            ],
            'descriptionStartingWithDoubleColon' => [
                'doc_line' => 'string  ::1 on IPv6 loopback',
                'expected' => ['string', '::1', 'on', 'IPv6', 'loopback'],
            ],
            'pipeInDescriptionAfterSpacedUnion' => [
                'doc_line' => 'A |null description | more',
                'expected' => ['A |null', 'description', '|', 'more'],
            ],
        ];
    }
}
